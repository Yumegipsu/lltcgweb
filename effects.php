<?php
/**
 * Love Live! Official Card Game — card ability resolution.
 *
 * Included by api.php. Card skills are stored in cards.json as structured "abilities"
 * (trigger + type + params). resolveAbilityEffect dispatches on type; set-specific
 * handlers live in *_effects.php modules. actionResolvePrompt (src/Game/PromptResolver.php)
 * completes interactive prompts; prompt enrichment and optional-discard resolution (src/Game/PromptEnrichment.php); actionActivateAbility (src/Game/ActivateAbility.php)
 * handles [Activated] costs on stage Members. Live Start phase (src/Game/LiveStartEffects.php)
 * runs mandatory/optional live_start abilities before Performance. Live Score breakdown
 * and HUD (src/Game/LiveScoreBonus.php) aggregates continuous score bonuses.
 *
 * Hooks tie into turn flow: on_enter, live_start, continuous, live_success, on_leave_stage,
 * yell reveal auto-effects, and Live modifier state (bonus hearts, blade, score).
 */

require_once __DIR__ . '/subunits.php';
require_once __DIR__ . '/src/Game/PromptLifecycle.php';
require_once __DIR__ . '/src/Game/ZoneMovement.php';
require_once __DIR__ . '/src/Game/LiveModifiers.php';
require_once __DIR__ . '/src/Game/SeededRng.php';
require_once __DIR__ . '/src/Game/TourStageRule.php';
require_once __DIR__ . '/nijigasaki_effects.php';
require_once __DIR__ . '/hs_bp6_effects.php';
require_once __DIR__ . '/hs_pb1_effects.php';
require_once __DIR__ . '/hs_cl1_effects.php';
require_once __DIR__ . '/n_bp5_effects.php';
require_once __DIR__ . '/s_bp5_effects.php';
require_once __DIR__ . '/s_bp6_effects.php';
require_once __DIR__ . '/s_sd1_effects.php';
require_once __DIR__ . '/sp_bp2_effects.php';
require_once __DIR__ . '/sp_bp5_effects.php';
require_once __DIR__ . '/pl_muse_pb2_effects.php';
require_once __DIR__ . '/pl_s_pb2_effects.php';
require_once __DIR__ . '/play_stats.php';
require_once __DIR__ . '/pl_muse_gap_effects.php';
require_once __DIR__ . '/pl_sp_sd2_effects.php';
require_once __DIR__ . '/pr_vol9_effects.php';
require_once __DIR__ . '/batch99_effects.php';
require_once __DIR__ . '/bp7_effects.php';
require_once __DIR__ . '/bp8_effects.php';
require_once __DIR__ . '/src/Game/LiveScoreBonus.php';
require_once __DIR__ . '/src/Game/AbilityResolver.php';
require_once __DIR__ . '/src/Game/LiveStartEffects.php';
require_once __DIR__ . '/src/Game/PromptEnrichment.php';
require_once __DIR__ . '/src/Game/PromptResolver.php';
require_once __DIR__ . '/src/Game/ActivateAbility.php';

function cardHasAbilities(array $card): bool {
    return !empty($card['abilities']) && is_array($card['abilities']);
}

/** ASCII / fullwidth ＋ variants for rarity suffixes (P+ vs P＋, R+ vs R＋). */
if (!function_exists('tcgCardNoLookupKeys')) {
    function tcgCardNoLookupKeys(string $cardNo): array {
        $cardNo = trim($cardNo);
        if ($cardNo === '') {
            return [];
        }
        $ascii = str_replace('＋', '+', $cardNo);
        $fullwidth = str_replace('+', '＋', $ascii);
        return array_values(array_unique([$cardNo, $ascii, $fullwidth]));
    }
}

/** Lazy card catalog for hydrating runtime copies missing abilities / group / cost. */
function tcgCardsCatalogMap(): array {
    static $map = null;
    if ($map === null) {
        $map = [];
        $path = __DIR__ . '/cards.json';
        if (is_file($path)) {
            $data = json_decode(file_get_contents($path), true);
            foreach ($data['cards'] ?? [] as $c) {
                $no = $c['card_no'] ?? '';
                if ($no === '') {
                    continue;
                }
                // Index + and ＋ forms so deck/import ASCII suffixes still hydrate.
                foreach (tcgCardNoLookupKeys($no) as $key) {
                    $map[$key] = $c;
                }
            }
        }
    }
    return $map;
}

function tcgCatalogCardByNo(string $cardNo): ?array {
    $map = tcgCardsCatalogMap();
    foreach (tcgCardNoLookupKeys($cardNo) as $key) {
        if (isset($map[$key])) {
            return $map[$key];
        }
    }
    return null;
}

/**
 * Skills grafted onto one card copy (Live Tour): "tour_grafts" is a list of {ability: {...}}. Each
 * ability is kept at the end of the copy's abilities, marked "tour_graft", exactly once, so calling
 * this again (or after the catalog sync) changes nothing.
 */
function tcgApplyCardGrafts(array &$card): void {
    $abilities = [];
    foreach (is_array($card['abilities'] ?? null) ? $card['abilities'] : [] as $ab) {
        if (is_array($ab) && empty($ab['tour_graft'])) {
            $abilities[] = $ab;
        }
    }
    foreach (is_array($card['tour_grafts'] ?? null) ? $card['tour_grafts'] : [] as $graft) {
        $ab = is_array($graft) ? ($graft['ability'] ?? null) : null;
        if (is_array($ab) && is_string($ab['trigger'] ?? null) && is_string($ab['type'] ?? null)) {
            $abilities[] = ['tour_graft' => true] + $ab;
        }
    }
    $card['abilities'] = $abilities;
}

function mergeCardCatalogFields(array &$card): void {
    $no = $card['card_no'] ?? '';
    if ($no === '') {
        return;
    }
    $base = tcgCatalogCardByNo($no);
    if (!$base) {
        return;
    }
    // Oracle sync: skill text and structured abilities always follow cards.json so
    // in-progress games pick up fixes without forcing a new match — including removals.
    foreach (['abilities', 'text', 'text_jp', 'text_es', 'text_ko'] as $oracleKey) {
        if (!array_key_exists($oracleKey, $base)) {
            continue;
        }
        $card[$oracleKey] = $base[$oracleKey];
    }
    // A skill grafted onto this copy (Live Tour) is not in the catalog: put it back after the sync.
    if (!empty($card['tour_grafts'])) {
        tcgApplyCardGrafts($card);
    }
    foreach (['group', 'cost', 'card_type', 'card_type_en', 'name', 'name_en', 'subunit', 'image'] as $key) {
        if (empty($card[$key]) && !empty($base[$key])) {
            $card[$key] = $base[$key];
        }
    }
    // Replay baselines store deck cards as id + card_no. Printed Blade is not a
    // runtime bonus — fill it only when the copy never had the field (#280).
    if (!array_key_exists('blade', $card) && array_key_exists('blade', $base)) {
        $card['blade'] = $base['blade'];
    }
    // Catalog may still omit subunit on older μ's prints — infer from character name (#230).
    if (empty($card['subunit']) && function_exists('inferMemberSubunitFromName')) {
        $inferred = inferMemberSubunitFromName($card);
        if ($inferred !== '') {
            $card['subunit'] = $inferred;
        }
    }
    if (empty($card['blade_hearts']) && !empty($base['blade_hearts'])) {
        $card['blade_hearts'] = $base['blade_hearts'];
    }
    foreach (['special_heart', 'yell_draw_icon', 'yell_score_icon', 'score'] as $key) {
        if (!isset($card[$key]) && isset($base[$key]) && $base[$key] !== '' && $base[$key] !== []) {
            $card[$key] = $base[$key];
        }
    }
    // Empty required_hearts arrays are treated as missing — runtime lives often
    // store [] after stripping and would otherwise skip catalog hearts (#66).
    $reqMissing = !isset($card['required_hearts'])
        || (is_array($card['required_hearts']) && $card['required_hearts'] === []);
    if ($reqMissing && !empty($base['required_hearts']) && is_array($base['required_hearts'])) {
        $card['required_hearts'] = $base['required_hearts'];
    }
    if (empty($card['hearts']) && !empty($base['hearts']) && is_array($base['hearts'])) {
        $card['hearts'] = $base['hearts'];
    }
}

/** Hydrate yell-reveal copies so Live blade hearts / icons match the catalog. */
function mergeYellCardCatalogFields(array &$card): void {
    mergeCardCatalogFields($card);
}

/** Inactive Energy that would flip when a leaving Member's baton-to-WR skill resolves. */
function countActivatableEnergyInZone(array $p, int $max): int {
    $n = 0;
    foreach ($p['energy_zone'] ?? [] as $e) {
        if ($n >= $max) {
            break;
        }
        if (!($e['active'] ?? false)) {
            $n++;
        }
    }
    return $n;
}

/** Energy from leave-stage baton skills on the Member being replaced (Kaho SD / pb2-009 Nico). */
function estimateBatonWrEnergyActivation(array $leaving, array $incoming, array $p): int {
    mergeCardCatalogFields($leaving);
    mergeCardCatalogFields($incoming);
    foreach (getAbilitiesByTrigger($leaving, 'on_leave_stage') as $ab) {
        $type = $ab['type'] ?? '';
        if ($type !== 'activate_if_baton_to_wr'
            && $type !== 'auto_on_leave_stage_if_baton_min_cost_energy') {
            continue;
        }
        if (!isMemberCard($incoming)) {
            continue;
        }
        $group = $ab['group'] ?? '';
        if ($group !== '') {
            if ($type === 'auto_on_leave_stage_if_baton_min_cost_energy') {
                if (!cardMatchesGroup($incoming, $group, 'member')) {
                    continue;
                }
            } elseif (!cardInGroup($incoming, $group)) {
                continue;
            }
        }
        $defaultMin = $type === 'auto_on_leave_stage_if_baton_min_cost_energy' ? 15 : 10;
        if (intval($incoming['cost'] ?? 0) < intval($ab['min_baton_cost'] ?? $defaultMin)) {
            continue;
        }
        $want = intval($ab['count'] ?? $ab['energy'] ?? 2);
        return min($want, countActivatableEnergyInZone($p, $want));
    }
    return 0;
}

function getAbilitiesByTrigger(array $card, string $trigger): array {
    if (!cardHasAbilities($card)) return [];
    $abs = array_values(array_filter($card['abilities'], function ($a) use ($trigger) {
        $t = $a['trigger'] ?? '';
        if ($t === $trigger) return true;
        if ($trigger === 'on_enter' && $t === 'on_enter_or_live_start') return true;
        if ($trigger === 'live_start' && $t === 'on_enter_or_live_start') return true;
        if ($trigger === 'on_enter' && $t === 'on_enter_or_auto') return true;
        if ($trigger === 'auto' && $t === 'on_enter_or_auto') return true;
        return false;
    }));
    if (isMemberCard($card)) {
        $abs = array_merge($abs, spBp2InheritedAbilitiesForTrigger($card, $trigger));
        if (function_exists('bp8InheritedAbilitiesForTrigger')) {
            $abs = array_merge($abs, bp8InheritedAbilitiesForTrigger($card, $trigger));
        }
    }
    return $abs;
}

function stageHasMemberMinCost(array $p, int $minCost): bool {
    foreach ($p['stage'] as $m) {
        if ($m && intval($m['cost'] ?? 0) >= $minCost) return true;
    }
    return false;
}

function eitherStageHasMemberMinCost(array $state, int $minCost): bool {
    foreach (['p1', 'p2'] as $id) {
        if (stageHasMemberMinCost($state['players'][$id], $minCost)) {
            return true;
        }
    }
    return false;
}

function countYellLiveCards(array $yellCards): int {
    return count(array_filter($yellCards, 'isLiveTypeCard'));
}

function liveCardCannotSuccess(array $card): bool {
    foreach ($card['abilities'] ?? [] as $ab) {
        if (($ab['trigger'] ?? '') === 'continuous' && ($ab['type'] ?? '') === 'cannot_success_live') {
            return true;
        }
    }
    return false;
}

/**
 * True when an attempted Live has an explicit "Yell hearts count as any color" skill.
 * ALL-blade reminder copy on Lives is global rules (resolveAllBladeHeartColor), not a card skill.
 */
function liveCardsGrantYellHeartsWildcard(array $liveCards): bool {
    foreach ($liveCards as $lc) {
        foreach ($lc['abilities'] ?? [] as $ab) {
            if (($ab['type'] ?? '') === 'yell_hearts_wildcard') {
                return true;
            }
        }
    }
    return false;
}

function waitFirstGroupMember(array &$p, string $group, array $state): bool {
    foreach ($p['stage'] as &$mbr) {
        if ($mbr && cardInGroup($mbr, $group)) {
            waitMember($mbr, $state);
            unset($mbr);
            return true;
        }
    }
    unset($mbr);
    return false;
}

function stageHasGroupMember(array $p, string $group): bool {
    foreach ($p['stage'] as $mbr) {
        if ($mbr && cardInGroup($mbr, $group)) return true;
    }
    return false;
}

function playerHasCannotLiveIfSoloStage(array $state, string $pid): bool {
    $p = $state['players'][$pid] ?? [];
    if (countStageMembers($p) !== 1) {
        return false;
    }
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        foreach ($mbr['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'cannot_live_if_solo_stage') {
                return true;
            }
        }
    }
    return false;
}

function stageHasNamedMember(array $p, array $names): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        $label = $mbr['name_en'] ?? $mbr['name'] ?? '';
        foreach ($names as $n) {
            if ($label === $n || str_contains($label, $n)) {
                return true;
            }
        }
    }
    return false;
}

function stageHasAllNamePairs(array $p, array $pairs): bool {
    foreach ($pairs as $pair) {
        if (!stageHasNamedMember($p, $pair)) {
            return false;
        }
    }
    return true;
}

function memberMatchesNames(array $mbr, array $names): bool {
    $label = $mbr['name_en'] ?? $mbr['name'] ?? '';
    foreach ($names as $n) {
        if ($label === $n || str_contains($label, $n)) {
            return true;
        }
    }
    return false;
}

function applyNamedMemberBladeBonus(array &$state, string $pid, array $grants): int {
    $applied = 0;
    foreach ($grants as $grant) {
        $names = $grant['names'] ?? [];
        $amount = intval($grant['amount'] ?? 1);
        $max = intval($grant['max'] ?? 1);
        $hearts = $grant['hearts'] ?? [];
        $count = 0;
        foreach ($state['players'][$pid]['stage'] as &$mbr) {
            if (!$mbr || $count >= $max) {
                continue;
            }
            if (!memberMatchesNames($mbr, $names)) {
                continue;
            }
            if ($amount > 0) {
                $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $amount;
            }
            // Tiny Stars (PL!SP-bp1-024): same grant also adds until-Live hearts (#200).
            if (!empty($hearts) && is_array($hearts)) {
                addBonusHeartsToMember($mbr, $hearts);
            }
            $count++;
            $applied++;
        }
        unset($mbr);
    }
    return $applied;
}

function countDistinctGroupStageWr(array $p, string $group, string $filter = 'member'): int {
    $names = [];
    foreach (array_merge($p['stage'] ?? [], $p['waiting_room'] ?? []) as $c) {
        if (!$c) continue;
        if (!cardMatchesGroup($c, $group, $filter)) continue;
        $label = $c['name_en'] ?? $c['name'] ?? '';
        if ($label !== '') {
            $names[$label] = true;
        }
    }
    return count($names);
}

function countEnteredMovedSubunitThisTurn(array $p, string $subunit, int $turn = 0): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (!cardMatchesSubunit($mbr, $subunit)) continue;
        $entered = !empty($mbr['entered_this_turn'])
            || ($turn > 0 && intval($mbr['entered_turn'] ?? 0) === $turn);
        if ($entered || !empty($mbr['moved_this_turn'])) {
            $n++;
        }
    }
    return $n;
}

function formationRotatePlayerStage(array &$stage): void {
    $center = $stage['center'] ?? null;
    $left = $stage['left'] ?? null;
    $right = $stage['right'] ?? null;
    $stage['center'] = $right;
    $stage['left'] = $center;
    $stage['right'] = $left;
    foreach ($stage as &$mbr) {
        if ($mbr) {
            $mbr['moved_this_turn'] = true;
        }
    }
    unset($mbr);
}

function allEnergyActive(array $p): bool {
    $zone = $p['energy_zone'] ?? [];
    if (empty($zone)) return false;
    foreach ($zone as $e) {
        if (!($e['active'] ?? false)) return false;
    }
    return true;
}

function putEnergyFromDeckInWait(array &$p, ?array &$state = null, ?string $pid = null): bool {
    if (empty($p['energy_deck'])) return false;
    $e = array_shift($p['energy_deck']);
    $e['active'] = false;
    $p['energy_zone'][] = $e;
    if ($state !== null && $pid !== null) {
        $state = resolveEnergyPlacedAbilities($state, $pid);
        $state = spBp5OnEnergyPlaced($state, $pid);
    }
    return true;
}

/** Put 1 Energy from the Energy deck into Energy storage in Active state. */
function putEnergyFromDeckInActive(array &$p, ?array &$state = null, ?string $pid = null): bool {
    if (empty($p['energy_deck'])) {
        return false;
    }
    if (defined('ENERGY_ZONE_MAX') && count($p['energy_zone'] ?? []) >= ENERGY_ZONE_MAX) {
        return false;
    }
    $e = array_shift($p['energy_deck']);
    $e['active'] = true;
    $p['energy_zone'][] = $e;
    if ($state !== null && $pid !== null) {
        $state = resolveEnergyPlacedAbilities($state, $pid);
        $state = spBp5OnEnergyPlaced($state, $pid);
    }
    return true;
}

/** Put 1 Energy from the Energy zone back into the Energy deck (face-down / inactive). */
function returnOneEnergyFromZoneToDeck(array &$p): bool {
    if (empty($p['energy_zone'])) {
        return false;
    }
    $e = array_pop($p['energy_zone']);
    $e['active'] = false;
    $p['energy_deck'][] = $e;
    return true;
}

function countEnergyInZone(array $p): int {
    return count($p['energy_zone'] ?? []);
}

function countCombinedEnergy(array $state): int {
    return countEnergyInZone($state['players']['p1'] ?? [])
        + countEnergyInZone($state['players']['p2'] ?? []);
}

function countOppWaitMembers(array $state, string $opp): int {
    $n = 0;
    foreach ($state['players'][$opp]['stage'] ?? [] as $mbr) {
        if ($mbr && memberIsInWait($mbr)) {
            $n++;
        }
    }
    return $n;
}

function liveCardScoreForJudge(array $card): int {
    mergeCardCatalogFields($card);
    return intval($card['score'] ?? 0) + intval($card['live_score_bonus'] ?? 0);
}

/** Score this copy gained for good in the Live Tour. Part of the card, unlike a bonus for one Live. */
function liveCardTourScore(array $card): int {
    $n = 0;
    foreach (is_array($card['tour_mods'] ?? null) ? $card['tour_mods'] : [] as $mod) {
        if (is_array($mod) && ($mod['type'] ?? '') === 'score') {
            $n += intval($mod['value'] ?? 0);
        }
    }
    return $n;
}

/** Printed Live score (元々のスコア) — ignores Live Start / judge bumps on `score`. */
function liveCardPrintedScore(array $card): int {
    $tour = liveCardTourScore($card);
    if ($tour > 0) {
        // Always from the catalog: a stored _printed_score may have been taken without the change (#413).
        $base = tcgCatalogCardByNo((string)($card['card_no'] ?? ''));
        if ($base !== null) {
            return intval($base['score'] ?? 0) + $tour;
        }
    }
    if (isset($card['_printed_score'])) {
        return intval($card['_printed_score']);
    }
    $no = $card['card_no'] ?? '';
    if ($no !== '') {
        $base = tcgCatalogCardByNo($no);
        if ($base !== null && array_key_exists('score', $base)) {
            return intval($base['score'] ?? 0);
        }
    }
    return intval($card['score'] ?? 0);
}

/**
 * Score used while a Live is not being performed (WR / hand / deck).
 * Live Start bonuses stay on `score` after the Live; those must not apply here
 * (e.g. Shizuku bp5-003 paying Energy equal to a WR Live's score).
 */
function liveCardCharacteristicScore(array $card): int {
    return liveCardPrintedScore($card);
}

/** Strip Live-performance score / heart modifiers so reused Lives use printed stats. */
function liveCardRestorePrintedScore(array $card): array {
    if (($card['card_type'] ?? '') !== 'ライブ' && ($card['card_type_en'] ?? '') !== 'Live') {
        return $card;
    }
    $printed = liveCardPrintedScore($card);
    $card['_printed_score'] = $printed;
    $card['score'] = $printed;
    // EMOTION (#174) and similar Live Start bumps must not survive into WR/hand —
    // otherwise the next attempt stacks hearts_increase_* on leftover modifiers.
    unset(
        $card['live_score_bonus'],
        $card['_effect_score_bonus'],
        $card['hearts_increase'],
        $card['hearts_increase_gray'],
        $card['hearts_reduction'],
        $card['hearts_reduction_gray'],
        $card['hearts_color_reduction'],
        $card['hearts_color_increase']
    );
    return $card;
}

/**
 * Clear Live Start / Yell score bumps when Lives leave storage for the Waiting Room
 * (issue #155 — Solitude Rain reused from WR kept a prior Live Start bonus).
 *
 * @param list<mixed> $cards
 * @return list<mixed>
 */
function liveCardsRestorePrintedScores(array $cards): array {
    $out = [];
    foreach ($cards as $c) {
        $out[] = is_array($c) ? liveCardRestorePrintedScore($c) : $c;
    }
    return $out;
}

/** Official member heart colors for Solitude Rain-style distinct-color scoring. */
function officialDistinctMemberHeartColors(): array {
    return ['pink', 'green', 'blue', 'red', 'yellow', 'purple'];
}

function sumLiveZoneCardScores(array $zone): int {
    $sum = 0;
    foreach ($zone as $c) {
        if ($c) {
            $sum += liveCardScoreForJudge($c);
        }
    }
    return $sum;
}

function yellScoreIconsForPlayer(array $state, string $pid): int {
    $key = '_last_yell_score_icons_' . $pid;
    if (array_key_exists($key, $state)) {
        return intval($state[$key]);
    }
    return intval($state['_last_yell_score_icons'] ?? 0);
}

/** Track peak Yell-card count / Live score for mission milestones (persisted on room state). */
function missionNotePeakScore(array &$state, string $pid, string $metric, int $value): void {
    if ($pid !== 'p1' && $pid !== 'p2') {
        return;
    }
    if ($value <= 0) {
        return;
    }
    if (!isset($state['_mission_peaks']) || !is_array($state['_mission_peaks'])) {
        $state['_mission_peaks'] = [];
    }
    if (!isset($state['_mission_peaks'][$pid]) || !is_array($state['_mission_peaks'][$pid])) {
        $state['_mission_peaks'][$pid] = [];
    }
    $cur = intval($state['_mission_peaks'][$pid][$metric] ?? 0);
    if ($value > $cur) {
        $state['_mission_peaks'][$pid][$metric] = $value;
    }
}

/**
 * @return array{p1?: array{yell?: int, live?: int}, p2?: array{yell?: int, live?: int}}
 */
function missionPeaksExport(array $state): array {
    $peaks = $state['_mission_peaks'] ?? null;
    if (!is_array($peaks)) {
        return [];
    }
    $out = [];
    foreach (['p1', 'p2'] as $pid) {
        $row = $peaks[$pid] ?? null;
        if (!is_array($row)) {
            continue;
        }
        $slice = [];
        $yell = intval($row['yell'] ?? 0);
        $live = intval($row['live'] ?? 0);
        if ($yell > 0) {
            $slice['yell'] = $yell;
        }
        if ($live > 0) {
            $slice['live'] = $live;
        }
        if ($slice !== []) {
            $out[$pid] = $slice;
        }
    }
    return $out;
}

/** Yell Live cards revealed for this player (per-pid; shared key is last performer only). */
function yellLiveCountForPlayer(array $state, string $pid): int {
    $key = '_last_yell_live_count_' . $pid;
    if (array_key_exists($key, $state)) {
        return intval($state[$key]);
    }
    return intval($state['_last_yell_live_count'] ?? 0);
}

function stageSlotBlocksAdditionalEnterThisTurn(?array $occupant, array $state): bool {
    if (!$occupant || empty($occupant['blocks_slot_entries'])) {
        return false;
    }
    return intval($occupant['entered_turn'] ?? 0) === intval($state['turn'] ?? 1);
}

function getLiveTotalScore(array $state, string $pid): int {
    $p = $state['players'][$pid] ?? [];
    $zone = $p['live_zone'] ?? [];
    if (empty($zone)) {
        return 0;
    }
    return sumLiveZoneCardScores($zone) + getLiveScoreBonus($state, $pid);
}

function countDistinctWrLives(array $p, string $group): int {
    $names = [];
    foreach ($p['waiting_room'] ?? [] as $c) {
        if (($c['card_type'] ?? '') !== 'ライブ') {
            continue;
        }
        if ($group !== '' && !cardInGroup($c, $group)) {
            continue;
        }
        $label = $c['name_en'] ?? $c['name'] ?? '';
        if ($label !== '') {
            $names[$label] = true;
        }
    }
    return count($names);
}

function countNamedSuccessLives(array $p, string $name): int {
    $name = trim((string) $name);
    if ($name === '') {
        return 0;
    }
    $n = 0;
    foreach ($p['success_lives'] ?? [] as $c) {
        if (!$c) {
            continue;
        }
        // Success Live storage only — never Waiting Room / Live zone / hand copies.
        $label = trim((string) ($c['name_en'] ?? $c['name'] ?? ''));
        if ($label === $name || ($label !== '' && str_contains($label, $name))) {
            $n++;
        }
    }
    return $n;
}

function stageFullGroupMembersMinCost(array $p, string $group, int $minCost): bool {
    $slots = ['left', 'center', 'right'];
    $total = 0;
    foreach ($slots as $slot) {
        $mbr = $p['stage'][$slot] ?? null;
        if (!$mbr || !cardInGroup($mbr, $group)) {
            return false;
        }
        $total += intval($mbr['cost'] ?? 0);
    }
    return $total >= $minCost;
}

function yellMembersHaveAllHeartColors(array $cards): bool {
    $found = [];
    foreach ($cards as $c) {
        if (($c['card_type'] ?? '') !== 'メンバー') {
            continue;
        }
        foreach ($c['hearts'] ?? [] as $hg) {
            $color = $hg['color'] ?? '';
            if ($color !== '') {
                $found[$color] = true;
            }
        }
    }
    foreach (['pink', 'red', 'yellow', 'green', 'purple', 'blue'] as $need) {
        if (empty($found[$need])) {
            return false;
        }
    }
    return true;
}

function resolveAutoOnWaitAbilities(array $state, string $pid, array $member): array {
    foreach ($member['abilities'] ?? [] as $idx => $ab) {
        if (($ab['trigger'] ?? '') !== 'auto') {
            continue;
        }
        if (($ab['type'] ?? '') !== 'on_self_wait_draw_discard') {
            continue;
        }
        if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) {
            continue;
        }
        $phase = $state['phase'] ?? '';
        if (!in_array($phase, ['main_first', 'main_second'], true)) {
            continue;
        }
        $p = &$state['players'][$pid];
        $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
        $name = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — [$name] drew $drawn (Active → Wait).");
        markAbilityUsed($member, $idx);
        foreach ($p['stage'] as $slot => $mbr) {
            if ($mbr && ($mbr['instance_id'] ?? '') === ($member['instance_id'] ?? '')) {
                $p['stage'][$slot] = $member;
                break;
            }
        }
        if (intval($ab['discard'] ?? 0) > 0 && !empty($p['hand'])) {
            return startEffectDiscardHandPrompt(
                $state,
                $pid,
                $name,
                intval($ab['discard'] ?? 1)
            );
        }
    }
    return resolveAutoOnAllyWaitAbilities($state, $pid, $member);
}

/**
 * Collect Stage Members that just entered Wait this flush (still flagged), in
 * stable left→center→right order. Used so simultaneous Waits can offer a pick (#197).
 *
 * @return list<array{slot:string,member:array}>
 */
function listNewlyWaitedStageMembers(array $p, string $group = ''): array {
    $out = [];
    foreach (['left', 'center', 'right'] as $slot) {
        $mbr = $p['stage'][$slot] ?? null;
        if (!$mbr || empty($mbr['_was_active_before_wait'])) {
            continue;
        }
        if ($mbr['active'] ?? true) {
            continue;
        }
        if ($group !== '' && !cardInGroup($mbr, $group)) {
            continue;
        }
        $out[] = ['slot' => $slot, 'member' => $mbr];
    }
    return $out;
}

/**
 * NSD02 Shioriko-style: when an ally Wait happens, other Stage Members may optionally
 * discard to Activate that Waited Member and grant Blade until Live ends.
 */
function resolveAutoOnAllyWaitAbilities(array $state, string $pid, array $waitedMember): array {
    if (!empty($state['pending_prompt'])) {
        return $state;
    }
    $waitedId = (string)($waitedMember['instance_id'] ?? '');
    $waitedGroup = (string)($waitedMember['group'] ?? '');
    if ($waitedId === '') {
        return $state;
    }
    $p = &$state['players'][$pid];
    foreach (['left', 'center', 'right'] as $slot) {
        $ally = $p['stage'][$slot] ?? null;
        if (!$ally) {
            continue;
        }
        if (($ally['instance_id'] ?? '') === $waitedId) {
            continue;
        }
        foreach ($ally['abilities'] ?? [] as $idx => $ab) {
            if (($ab['trigger'] ?? '') !== 'auto') {
                continue;
            }
            if (($ab['type'] ?? '') !== 'auto_on_ally_wait_activate_blade') {
                continue;
            }
            if (!empty($ab['once_per_turn']) && isAbilityUsed($ally, $idx)) {
                continue;
            }
            $needGroup = (string)($ab['group'] ?? '');
            if ($needGroup !== '' && $waitedGroup !== $needGroup) {
                continue;
            }
            $name = $ally['name_en'] ?? $ally['name'] ?? 'Member';
            $discardNeed = intval($ab['optional_discard'] ?? 0);
            // Simultaneous Waits: other newly Waited allies still carry the flush flag.
            $simultaneous = listNewlyWaitedStageMembers($p, $needGroup);
            $waitedChoices = [];
            $seenIds = [$waitedId => true];
            $waitedChoices[] = [
                'instance_id' => $waitedId,
                'slot' => findMemberSlot($p, $waitedId) ?: '',
                'name' => $waitedMember['name_en'] ?? $waitedMember['name'] ?? 'Member',
                'name_en' => $waitedMember['name_en'] ?? $waitedMember['name'] ?? 'Member',
            ];
            foreach ($simultaneous as $row) {
                $m = $row['member'];
                $iid = (string)($m['instance_id'] ?? '');
                if ($iid === '' || isset($seenIds[$iid])) {
                    continue;
                }
                $seenIds[$iid] = true;
                $waitedChoices[] = [
                    'instance_id' => $iid,
                    'slot' => $row['slot'],
                    'name' => $m['name_en'] ?? $m['name'] ?? 'Member',
                    'name_en' => $m['name_en'] ?? $m['name'] ?? 'Member',
                ];
            }
            if ($discardNeed > 0) {
                if (empty($p['hand'])) {
                    continue;
                }
                $amt = intval($ab['amount'] ?? 2);
                $multi = count($waitedChoices) > 1;
                $state['pending_prompt'] = [
                    'type'              => 'auto_on_ally_wait_activate_blade',
                    'owner'             => $pid,
                    'responder'         => $pid,
                    'source_id'         => $ally['instance_id'] ?? '',
                    'source_slot'       => $slot,
                    'source_name'       => $name,
                    'waited_id'         => $multi ? '' : $waitedId,
                    'waited_candidates' => $waitedChoices,
                    'ability_index'     => $idx,
                    'amount'            => $amt,
                    'discard_count'     => $discardNeed,
                    'step'              => $multi ? 'pick_waited' : '',
                    'prompt'            => $multi
                        ? "Choose which Waited Member to activate (+$amt Blade until this Live ends), or skip."
                        : ("Put $discardNeed card(s) from your hand into the Waiting Room: activate "
                            . ($waitedChoices[0]['name_en'] ?? 'the Waited Member')
                            . " and grant +$amt Blade until this Live ends?"),
                    'choices'           => $multi ? [] : ['yes', 'no'],
                    'choice_labels'     => $multi ? [] : ['Yes — Discard', 'No — Skip'],
                    'ability'           => $ab,
                ];
                if ($multi) {
                    $state['pending_prompt']['candidates'] = $waitedChoices;
                }
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] optional Auto (ally Wait).");
                return $state;
            }
            // No discard cost — apply immediately (single or first of simultaneous).
            $targetId = $waitedId;
            if (count($waitedChoices) > 1) {
                // Still need a pick even without discard — open a minimal choose prompt.
                $state['pending_prompt'] = [
                    'type'              => 'auto_on_ally_wait_activate_blade',
                    'owner'             => $pid,
                    'responder'         => $pid,
                    'source_id'         => $ally['instance_id'] ?? '',
                    'source_slot'       => $slot,
                    'source_name'       => $name,
                    'waited_id'         => '',
                    'waited_candidates' => $waitedChoices,
                    'candidates'        => $waitedChoices,
                    'ability_index'     => $idx,
                    'amount'            => intval($ab['amount'] ?? 2),
                    'discard_count'     => 0,
                    'step'              => 'pick_waited',
                    'prompt'            => 'Choose which Waited Member to activate (+'
                        . intval($ab['amount'] ?? 2) . ' Blade until this Live ends), or skip.',
                    'ability'           => $ab,
                ];
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] optional Auto (ally Wait).");
                return $state;
            }
            markAbilityUsed($p['stage'][$slot], $idx);
            $amt = intval($ab['amount'] ?? 2);
            foreach (['left', 'center', 'right'] as $wSlot) {
                if (empty($p['stage'][$wSlot])
                    || ($p['stage'][$wSlot]['instance_id'] ?? '') !== $targetId) {
                    continue;
                }
                $wMbr = &$p['stage'][$wSlot];
                clearMemberWait($wMbr);
                $wMbr['live_blade_bonus'] = intval($wMbr['live_blade_bonus'] ?? 0) + $amt;
                if (cardInGroup($ally, 'Nijigasaki') || cardInGroup($ab, 'Nijigasaki')) {
                    $p['_niji_turn_flags']['activated_wait_member'] = true;
                }
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . $name . '] activated ' .
                    ($wMbr['name_en'] ?? $wMbr['name'] ?? 'Member') .
                    " and granted +$amt Blade (ally Wait Auto).");
                unset($wMbr);
                break;
            }
            return $state;
        }
    }
    return $state;
}

function flushAutoOnWaitAbilities(array $state): array {
    $phase = $state['phase'] ?? '';
    // Main phases always; live phases allowed when Wait can occur mid-Live.
    $livePhases = [
        'live_start_effects', 'live_performance_first', 'live_performance_second',
        'live_join', 'live_judge', 'live_success_effects',
    ];
    if (!in_array($phase, ['main_first', 'main_second'], true)
        && !in_array($phase, $livePhases, true)
        && !str_starts_with((string)$phase, 'live_')) {
        return $state;
    }
    foreach (['p1', 'p2'] as $pid) {
        $p = &$state['players'][$pid];
        // Stable slot order — JSON key order can put `right` first and silently
        // prefer that Waited Member for once-per-turn Autos (#197).
        foreach (['left', 'center', 'right'] as $slot) {
            $mbr = &$p['stage'][$slot];
            if (!$mbr || empty($mbr['_was_active_before_wait'])) {
                unset($mbr);
                continue;
            }
            unset($mbr['_was_active_before_wait']);
            if ($mbr['active'] ?? true) {
                unset($mbr);
                continue;
            }
            $state = resolveAutoOnWaitAbilities($state, $pid, $mbr);
            if (function_exists('prVol9ResolveAutoOnEitherStageWaitBlade')) {
                $state = prVol9ResolveAutoOnEitherStageWaitBlade($state, $pid, $mbr);
            }
            $p['stage'][$slot] = $mbr;
            unset($mbr);
            if (!empty($state['pending_prompt'])) {
                unset($p);
                return $state;
            }
        }
        unset($p);
    }
    return $state;
}

function resolveAutoYellAbilities(array $state, string $pid, array $yellCards): array {
    if (empty($yellCards) || !empty($state['pending_prompt'])) {
        return $state;
    }
    $hasLive = countYellLiveCards($yellCards) > 0;
    $myCount = count($yellCards);
    $opp = ($pid === 'p1') ? 'p2' : 'p1';
    $oppCount = count($state['players'][$opp]['_pending_yell_wr'] ?? $state['players'][$opp]['yell_cards'] ?? []);
    // Stage abilities that open a prompt (Dia PL!S-cl1-004) run after the others so they cannot cut the pass short.
    $deferredYellWaits = [];

    foreach (array_keys($state['players'][$pid]['stage'] ?? []) as $slot) {
        $member = $state['players'][$pid]['stage'][$slot] ?? null;
        if (!$member) continue;
        foreach ($member['abilities'] ?? [] as $idx => $ab) {
            // Re-read after prior state reassignments so once_per_turn sticks.
            $member = $state['players'][$pid]['stage'][$slot] ?? null;
            if (!$member) break;
            if (($ab['trigger'] ?? '') !== 'auto') continue;
            if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) continue;
            $type = $ab['type'] ?? '';
            $mName = $member['name_en'] ?? $member['name'] ?? 'Member';

            if ($type === 'auto_yell_live_heart' || $type === 'auto_yell_live_blade') {
                $group = $ab['group'] ?? '';
                $needScore = !empty($ab['requires_score']);
                $matched = false;
                foreach ($yellCards as $yc) {
                    if (!isLiveTypeCard($yc)) {
                        continue;
                    }
                    if ($group !== '' && !cardInGroup($yc, $group)) {
                        continue;
                    }
                    if ($needScore
                        && cardYellScoreIconCount($yc) < 1
                        && liveCardPrintedScore($yc) < 1) {
                        continue;
                    }
                    $matched = true;
                    break;
                }
                // Legacy: no group/score filters → any Live revealed.
                if (!$matched && $group === '' && !$needScore && $hasLive) {
                    $matched = true;
                }
                if ($matched) {
                    if ($type === 'auto_yell_live_blade') {
                        $amt = intval($ab['amount'] ?? 1);
                        $state = applyModifierEffect($state, $pid, [
                            'type'   => 'blade_bonus',
                            'amount' => $amt,
                        ], $member);
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                        $state = addLog($state, $state['players'][$pid]['name'] .
                            " — [$mName] gained +$amt Blade until Live ends (Yell revealed Score Live).");
                    } else {
                        $color = $ab['heart_color'] ?? 'green';
                        $count = intval($ab['heart_count'] ?? 1);
                        $state = initLiveModifiers($state);
                        for ($i = 0; $i < $count; $i++) {
                            $state['live_modifiers'][$pid]['bonus_hearts'][] = $color;
                        }
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                        $state = addLog($state, $state['players'][$pid]['name'] .
                            " — [$mName] gained $count " . ucfirst($color) . " heart(s) from Yell (Live revealed).");
                    }
                }
            } elseif ($type === 'auto_yell_draw_if_hand_max' && $hasLive
                && count($state['players'][$pid]['hand'] ?? []) <= intval($ab['max_hand'] ?? 7)) {
                $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
                markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] drew $drawn (Yell revealed Live, hand ≤" . intval($ab['max_hand'] ?? 7) . ').');
            } elseif ($type === 'auto_yell_draw_if_fewer_cards' && $myCount < $oppCount) {
                $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
                markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] drew $drawn (fewer Yell cards than opponent).");
            } elseif ($type === 'auto_yell_no_live_retry' && !$hasLive && $myCount >= 1) {
                $maxBlade = intval($ab['max_blade_hearts'] ?? 99);
                $bladeCnt = 0;
                foreach ($yellCards as $yc) {
                    if (!empty($yc['blade_hearts'])) {
                        $bladeCnt++;
                    }
                }
                if ($bladeCnt > $maxBlade) continue;
                markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                $state = queueYellRetryOffer($state, $pid, $slot, $idx, $ab, $mName);
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] optional Yell retry (no Live revealed).");
            } elseif ($type === 'auto_yell_no_blade_heart' && !yellCardsHaveBladeHeart($yellCards)) {
                addBonusHeartsToModifier($state, $pid, $ab['hearts'] ?? []);
                markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] gained bonus heart(s) from Yell (no Blade hearts revealed).");
            } elseif ($type === 'auto_yell_mill_extra_yell') {
                $state = hsResolveHasunosoraEffect($state, $pid, $member, $ab, [
                    'yell_cards'     => $yellCards,
                    'member_slot'    => $slot,
                    'ability_index'  => $idx,
                ]);
                if (!empty($state['pending_prompt'])) {
                    // Must mark on the returned state — never a stale foreach reference.
                    if (isset($state['players'][$pid]['stage'][$slot])) {
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                    }
                    return $state;
                }
            } elseif ($type === 'auto_yell_wr_members_extra_yell') {
                $state = sBp6ResolveEffect($state, $pid, $member, $ab, ['yell_cards' => $yellCards]);
                if (!empty($state['pending_prompt'])) {
                    if (isset($state['players'][$pid]['stage'][$slot])) {
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                    }
                    return $state;
                }
                if (isset($state['players'][$pid]['stage'][$slot])) {
                    markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                }
            } elseif ($type === 'auto_yell_extra_per_score_icon_group') {
                // Umi PL!-pb2-004: +1 Yell per μ's Score-icon card in this Yell reveal (#219).
                $group = $ab['group'] ?? "μ's";
                $extra = 0;
                foreach ($yellCards as $yc) {
                    if (!is_array($yc)) {
                        continue;
                    }
                    mergeYellCardCatalogFields($yc);
                    if ($group !== '' && !cardMatchesGroup($yc, $group, '')) {
                        continue;
                    }
                    $hasIcon = function_exists('plMusePb2CardHasScoreIcon')
                        ? plMusePb2CardHasScoreIcon($yc)
                        : (!empty($yc['yell_score_icon'])
                            || ($yc['special_heart'] ?? '') === 'icon_score.png');
                    if (!$hasIcon && cardYellScoreIconCount($yc) < 1) {
                        continue;
                    }
                    $extra++;
                }
                if ($extra > 0 && function_exists('executeExtraYellDraws')) {
                    if (isset($state['players'][$pid]['stage'][$slot])) {
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                    }
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] +$extra Yell for Score-icon $group card(s) revealed.");
                    $state = executeExtraYellDraws($state, $pid, $extra, $mName);
                    if (!empty($state['pending_prompt'])) {
                        return $state;
                    }
                }
            } elseif ($type === 'auto_yell_distinct_blade_heart_milestones') {
                $state = nBp5ResolveEffect($state, $pid, $member, $ab, ['yell_cards' => $yellCards]);
                if (isset($state['players'][$pid]['stage'][$slot])) {
                    markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                }
            } elseif ($type === 'auto_yell_hearts_per_yell_live') {
                $state = sSd1ResolveAutoYell($state, $pid, $member, $slot, $idx, $ab, $yellCards);
            } elseif ($type === 'auto_yell_blade_if_group_count') {
                $cnt = count(array_filter(
                    $yellCards,
                    fn($c) => ($c['card_type'] ?? '') === 'メンバー'
                        && cardMatchesGroup($c, $ab['group'] ?? '', 'member')
                ));
                if ($cnt >= intval($ab['min_count'] ?? 3)) {
                    $state = applyModifierEffect($state, $pid, [
                        'type'   => 'blade_bonus',
                        'amount' => intval($ab['amount'] ?? 1),
                    ]);
                    if (isset($state['players'][$pid]['stage'][$slot])) {
                        markAbilityUsed($state['players'][$pid]['stage'][$slot], $idx);
                    }
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] gained +" . intval($ab['amount'] ?? 1) . ' Blade until Live ends (Yell).');
                }
            } elseif ($type === 'auto_yell_hearts_if_group_member_count') {
                $resolved = batch99ResolveAutoYell($state, $pid, $yellCards, $ab, $member, $idx, $slot);
                if ($resolved !== null) {
                    $state = $resolved;
                }
            } elseif ($type === 'auto_yell_wait_opp_if_yell_lives') {
                if (!empty($ab['center_only']) && $slot !== 'center') {
                    continue;
                }
                $deferredYellWaits[] = ['slot' => (string)$slot, 'idx' => intval($idx)];
            }
        }
    }

    foreach ($deferredYellWaits as $d) {
        $state = resolveYellLivesWaitOppAuto($state, $pid, $d['slot'], $d['idx'], $yellCards);
        if (!empty($state['pending_prompt'])) {
            // The Wait pick parks the Yell pass; Live-zone autos still resolve once it finishes.
            $state['_auto_yell_resume'] = ['pid' => $pid, 'li' => -1, 'idx' => -1];
            return $state;
        }
    }

    unset($state['_auto_yell_resume']);
    return resolveAutoYellLiveZoneAbilities($state, $pid, $yellCards);
}

/**
 * Dia Kurosawa PL!S-cl1-004: [Automatic] [Center] [Once per turn] When you Yell, if 2+ Live cards were revealed,
 * put 1 opponent Stage Member with 4 or fewer printed hearts into Wait.
 */
function resolveYellLivesWaitOppAuto(array $state, string $pid, string $slot, int $abilityIndex, array $yellCards): array {
    $member = $state['players'][$pid]['stage'][$slot] ?? null;
    if (!$member || !is_array($member)) {
        return $state;
    }
    $ab = $member['abilities'][$abilityIndex] ?? null;
    if (!is_array($ab) || ($ab['type'] ?? '') !== 'auto_yell_wait_opp_if_yell_lives') {
        return $state;
    }
    if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $abilityIndex)) {
        return $state;
    }
    $need = intval($ab['min_yell_lives'] ?? 2);
    if (countYellLiveCards($yellCards) < $need) {
        return $state;
    }
    $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
    markAbilityUsed($state['players'][$pid]['stage'][$slot], $abilityIndex);
    $state = addLog($state, $state['players'][$pid]['name'] .
        " — [$mName] Yell revealed $need+ Live cards — Wait an opponent Member.");
    return beginWaitOpponentStagePick(
        $state,
        $pid,
        $mName,
        [
            'max_original_hearts' => intval($ab['max_printed_hearts'] ?? 4),
            'pick_count' => 1,
        ],
        (string)($member['instance_id'] ?? ''),
        false
    );
}

/**
 * Auto "When you Yell" abilities on Live cards in the Live zone, in zone order.
 * A prompt (e.g. PSYCHIC FIRE's Wait pick) ends the pass; the position is stored so
 * the remaining Live cards still resolve once that prompt chain finishes
 * (resumeAutoYellLiveZoneAbilities) — two copies of a card each get their own trigger.
 *
 * @param int|string $afterLi  skip Live zone slots before this one (resume)
 * @param int        $afterIdx skip abilities up to this index in $afterLi (resume)
 */
function resolveAutoYellLiveZoneAbilities(
    array $state,
    string $pid,
    array $yellCards,
    int|string $afterLi = -1,
    int $afterIdx = -1
): array {
    $liveZone = $state['players'][$pid]['live_zone'] ?? [];
    foreach (array_keys($liveZone) as $li) {
        if ($afterLi !== -1 && $li < $afterLi) {
            continue;
        }
        $live = $state['players'][$pid]['live_zone'][$li] ?? null;
        if (!$live || !isLiveTypeCard($live)) {
            continue;
        }
        mergeCardCatalogFields($live);
        $state['players'][$pid]['live_zone'][$li] = $live;
        foreach ($live['abilities'] ?? [] as $idx => $ab) {
            if ($afterLi !== -1 && $li === $afterLi && $idx <= $afterIdx) {
                continue;
            }
            $live = $state['players'][$pid]['live_zone'][$li] ?? null;
            if (!$live) break;
            if (($ab['trigger'] ?? '') !== 'auto') {
                continue;
            }
            if (!empty($ab['once_per_turn']) && isAbilityUsed($live, $idx)) {
                continue;
            }
            $type = $ab['type'] ?? '';
            if ($type === 'auto_yell_mill_extra_yell') {
                $state = hsResolveHasunosoraEffect($state, $pid, $live, $ab, [
                    'yell_cards'      => $yellCards,
                    'live_zone_index' => $li,
                    'ability_index'   => $idx,
                ]);
                if (!empty($state['pending_prompt'])) {
                    if (isset($state['players'][$pid]['live_zone'][$li])) {
                        markAbilityUsed($state['players'][$pid]['live_zone'][$li], $idx);
                    }
                    $state['_auto_yell_resume'] = ['pid' => $pid, 'li' => $li, 'idx' => $idx];
                    return $state;
                }
                continue;
            }
            if ($type === 'auto_yell_wr_members_extra_yell') {
                // MIRAI TICKET PL!S-bp6-021-L (#316): a Live card's own "When you Yell" offer — it used to be handled
                // only for Stage Members, so the prompt never appeared.
                $state = sBp6ResolveEffect($state, $pid, $live, $ab, ['yell_cards' => $yellCards]);
                if (isset($state['players'][$pid]['live_zone'][$li])) {
                    markAbilityUsed($state['players'][$pid]['live_zone'][$li], $idx);
                }
                if (!empty($state['pending_prompt'])) {
                    $state['_auto_yell_resume'] = ['pid' => $pid, 'li' => $li, 'idx' => $idx];
                    return $state;
                }
                continue;
            }
            if ($type === 'auto_yell_wait_opp_if_named_members_and_center') {
                // PSYCHIC FIRE PL!-pb2-042 (#220): after this player's Yell only
                // (per-performer Live Start → Yell), Wait an opp Member if names + Center BiBi.
                $state = resolvePsychicFireAutoYellWait(
                    $state,
                    $pid,
                    $live,
                    $li,
                    $idx,
                    $ab,
                    $yellCards
                );
                if (!empty($state['pending_prompt'])) {
                    $state['_auto_yell_resume'] = ['pid' => $pid, 'li' => $li, 'idx' => $idx];
                    return $state;
                }
            }
        }
    }

    return $state;
}

/**
 * After the prompt chain from a Live-zone auto Yell ability finishes, resolve the
 * Live cards that come after it (e.g. a second PSYCHIC FIRE).
 *
 * @param array{pid?:string,li?:int|string,idx?:int} $resume
 */
function resumeAutoYellLiveZoneAbilities(array $state, string $pid, array $resume): array {
    unset($state['_auto_yell_resume']);
    $yellCards = function_exists('currentPlayerYellCards')
        ? currentPlayerYellCards($state, $pid)
        : ($state['players'][$pid]['yell_cards'] ?? []);
    if (empty($yellCards)) {
        return $state;
    }
    return resolveAutoYellLiveZoneAbilities(
        $state,
        $pid,
        $yellCards,
        $resume['li'] ?? -1,
        intval($resume['idx'] ?? -1)
    );
}

/**
 * PSYCHIC FIRE (PL!-pb2-042): Yell revealed Nico+Maki+Eli Members and Center BiBi ≥11
 * → pick opp Stage Member with ≤N printed hearts into Wait.
 */
function resolvePsychicFireAutoYellWait(
    array $state,
    string $pid,
    array $live,
    int|string $liveZoneIndex,
    int $abilityIndex,
    array $ab,
    array $yellCards
): array {
    $names = $ab['names'] ?? ['Nico Yazawa', 'Maki Nishikino', 'Eli Ayase'];
    if (!yellRevealHasAllNamedMembers($yellCards, $names)) {
        return $state;
    }
    $center = $state['players'][$pid]['stage']['center'] ?? null;
    if (!$center || !isMemberCard($center)) {
        return $state;
    }
    $needSub = (string)($ab['center_subunit'] ?? 'BiBi');
    if ($needSub !== ''
        && strcasecmp((string)($center['subunit'] ?? ''), $needSub) !== 0) {
        return $state;
    }
    if (intval($center['cost'] ?? 0) < intval($ab['center_min_cost'] ?? 11)) {
        return $state;
    }
    $srcName = $live['name_en'] ?? $live['name'] ?? 'PSYCHIC FIRE';
    $srcId = (string)($live['instance_id'] ?? '');
    if (isset($state['players'][$pid]['live_zone'][$liveZoneIndex])) {
        markAbilityUsed($state['players'][$pid]['live_zone'][$liveZoneIndex], $abilityIndex);
    }
    $state = addLog($state, $state['players'][$pid]['name'] .
        " — [$srcName] Yell revealed Nico/Maki/Eli with Center BiBi — Wait an opponent Member.");
    return beginWaitOpponentStagePick(
        $state,
        $pid,
        $srcName,
        [
            'max_original_hearts' => intval($ab['max_printed_hearts'] ?? 4),
            'pick_count' => 1,
        ],
        $srcId,
        false
    );
}

/** True when yell reveal includes a Member matching each required name (EN/JP). */
function yellRevealHasAllNamedMembers(array $yellCards, array $names): bool {
    if ($names === []) {
        return false;
    }
    $found = [];
    foreach ($names as $n) {
        $found[(string)$n] = false;
    }
    foreach ($yellCards as $yc) {
        if (!is_array($yc) || !isMemberCard($yc)) {
            continue;
        }
        mergeYellCardCatalogFields($yc);
        foreach ($names as $n) {
            $key = (string)$n;
            if (!empty($found[$key])) {
                continue;
            }
            if (cardMatchesNames($yc, [$key])) {
                $found[$key] = true;
            }
        }
    }
    return !in_array(false, $found, true);
}

function allStackedEnergyIdsOnStage(array $p): array {
    $ids = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) {
            continue;
        }
        foreach (memberStackedEnergyIds($mbr) as $id) {
            if ($id !== '') {
                $ids[] = $id;
            }
        }
    }
    return array_values(array_unique($ids));
}

/** Move legacy stacked_energy_ids (still in zone) onto member.stacked_energy. */
function normalizeLegacyStackedEnergyZoneRefs(array &$p, array &$member): void {
    if (!empty($member['stacked_energy'])) {
        unset($member['stacked_energy_ids']);
        return;
    }
    $ids = array_values(array_filter($member['stacked_energy_ids'] ?? []));
    if (empty($ids)) {
        return;
    }
    $idSet = array_flip($ids);
    $stack = [];
    $p['energy_zone'] = array_values(array_filter(
        $p['energy_zone'],
        function ($e) use (&$stack, $idSet) {
            $id = $e['instance_id'] ?? '';
            if ($id !== '' && isset($idSet[$id])) {
                $e['active'] = false;
                $stack[] = $e;
                return false;
            }
            return true;
        }
    ));
    if (!empty($stack)) {
        $member['stacked_energy'] = $stack;
    }
    unset($member['stacked_energy_ids']);
}

function memberStackedEnergyIds(array $member): array {
    $ids = [];
    foreach ($member['stacked_energy'] ?? [] as $e) {
        $id = $e['instance_id'] ?? '';
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    if (!empty($ids)) {
        return $ids;
    }
    return array_values(array_filter($member['stacked_energy_ids'] ?? []));
}

function countMemberStackedEnergy(array $p, array &$member): int {
    return count(getMemberStackedEnergyCards($p, $member));
}

function getMemberStackedEnergyCards(array $p, array &$member): array {
    normalizeLegacyStackedEnergyZoneRefs($p, $member);
    return $member['stacked_energy'] ?? [];
}

function attachStackedEnergyCardsToMember(array &$member, array $cards): void {
    $cards = array_values(array_filter($cards));
    if (empty($cards)) {
        return;
    }
    if (!isset($member['stacked_energy'])) {
        $member['stacked_energy'] = [];
    }
    foreach ($cards as $e) {
        $e['active'] = false;
        $member['stacked_energy'][] = $e;
    }
    unset($member['stacked_energy_ids']);
}

/** @deprecated Baton carry-over — prefer attachStackedEnergyCardsToMember with card objects. */
function attachPaidEnergyToMember(array &$member, array $paidIds): void {
    $paidIds = array_values(array_filter($paidIds));
    if (empty($paidIds)) {
        return;
    }
    foreach ($paidIds as $id) {
        $member['stacked_energy_ids'][] = $id;
    }
    $member['stacked_energy_ids'] = array_values(array_unique($member['stacked_energy_ids'] ?? []));
    unset($member['stacked_energy']);
}

function takeActiveEnergyFromZone(array &$p, int $count): array {
    if ($count <= 0) {
        return [];
    }
    $taken = [];
    $zone = &$p['energy_zone'];
    for ($i = 0; $i < count($zone) && count($taken) < $count; ) {
        if (!($zone[$i]['active'] ?? false)) {
            $i++;
            continue;
        }
        $card = $zone[$i];
        array_splice($zone, $i, 1);
        $card['active'] = false;
        $taken[] = $card;
    }
    return $taken;
}

/**
 * Move Energy from the Energy Zone under a Member.
 * Prefers unused (active) chips, then used; optional $preferIds for player choice (#90).
 */
function takeEnergyFromZoneForStack(array &$p, int $count, array $preferIds = []): array {
    if ($count <= 0) {
        return [];
    }
    $taken = [];
    $zone = &$p['energy_zone'];
    $preferIds = array_values(array_filter($preferIds, fn($id) => is_string($id) && $id !== ''));

    $takeAt = static function (array &$zone, int $i) use (&$taken): void {
        $card = $zone[$i];
        array_splice($zone, $i, 1);
        $card['active'] = false;
        $taken[] = $card;
    };

    if (!empty($preferIds)) {
        foreach ($preferIds as $wantId) {
            if (count($taken) >= $count) {
                break;
            }
            foreach ($zone as $i => $e) {
                if (($e['instance_id'] ?? '') === $wantId) {
                    $takeAt($zone, $i);
                    break;
                }
            }
        }
        return $taken;
    }

    // Pass 1: unused (active) Energy.
    for ($i = 0; $i < count($zone) && count($taken) < $count; ) {
        if (!($zone[$i]['active'] ?? false)) {
            $i++;
            continue;
        }
        $takeAt($zone, $i);
    }
    // Pass 2: used Energy still in the zone (#90).
    for ($i = 0; $i < count($zone) && count($taken) < $count; ) {
        $takeAt($zone, $i);
    }
    return $taken;
}

/** Energy Zone cards ordered unused-first for stack-under picks. */
function energyZoneStackCandidates(array $p): array {
    $active = [];
    $used = [];
    foreach ($p['energy_zone'] ?? [] as $e) {
        if (!is_array($e)) {
            continue;
        }
        if ($e['active'] ?? false) {
            $active[] = $e;
        } else {
            $used[] = $e;
        }
    }
    return array_merge($active, $used);
}

function returnMemberStackedEnergyToDeck(array &$p, array &$member, int $count): int {
    if ($count <= 0) {
        return 0;
    }
    normalizeLegacyStackedEnergyZoneRefs($p, $member);
    $stack = $member['stacked_energy'] ?? [];
    if (empty($stack)) {
        return 0;
    }
    $take = min($count, count($stack));
    $returned = array_splice($stack, 0, $take);
    if (empty($stack)) {
        unset($member['stacked_energy']);
    } else {
        $member['stacked_energy'] = $stack;
    }
    unset($member['stacked_energy_ids']);
    if (!empty($returned)) {
        foreach ($returned as &$e) {
            $e['active'] = false;
        }
        unset($e);
        $p['energy_deck'] = array_merge($p['energy_deck'], $returned);
    }
    return $take;
}

function countGroupMembersOnStage(array $p, string $group, string $filter = 'member'): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (!cardMatchesGroup($mbr, $group, $filter)) continue;
        $n++;
    }
    return $n;
}

function countStageWaitMembers(array $p): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if ($mbr && !($mbr['active'] ?? true)) $n++;
    }
    return $n;
}

function cardHasPrintedHearts(array $card): bool {
    mergeYellCardCatalogFields($card);
    foreach ($card['hearts'] ?? [] as $hg) {
        if (intval($hg['count'] ?? 0) > 0) return true;
    }
    return false;
}

/**
 * True when a card prints ALL blade (icon_b_all / blade_hearts "all").
 * Does not treat ALL2 / colored blades as ALL blade.
 */
function cardHasAllBladeHeart(array $card): bool {
    mergeYellCardCatalogFields($card);
    foreach ($card['blade_hearts'] ?? [] as $bh) {
        if (is_string($bh)) {
            $t = strtolower(trim($bh));
            if ($t === 'all' || $t === 'all1' || $t === 'b_all') {
                return true;
            }
            continue;
        }
        if (!is_array($bh)) {
            continue;
        }
        $t = strtolower(trim((string)($bh['type'] ?? $bh['color'] ?? '')));
        if ($t === 'all' || $t === 'all1' || $t === 'b_all') {
            return true;
        }
    }
    return false;
}

/** @param list<array<string,mixed>> $yellCards */
function yellCardsHaveAllBlade(array $yellCards): bool {
    hydrateYellCardsForPerformance($yellCards);
    foreach ($yellCards as $yc) {
        if (cardHasAllBladeHeart($yc)) {
            return true;
        }
    }
    return false;
}

/** Hydrate yell-reveal rows before draw/score icon counts or heart checks. */
function hydrateYellCardsForPerformance(array &$yellCards): void {
    foreach ($yellCards as &$yc) {
        mergeYellCardCatalogFields($yc);
    }
    unset($yc);
}

/**
 * Live Start "yelled Blade Hearts become {color}" (VIVID WORLD).
 * Draw and score icons stay. A double-colorless blade is two hearts, so it
 * becomes two of the target color. Printed blade_hearts on the card are left
 * alone — callers pass a heart-check copy.
 *
 * @param list<string|array<string,mixed>> $bladeHearts
 * @return list<string|array<string,mixed>>
 */
function recolorYellBladeHeartsForLive(array $bladeHearts, string $color): array {
    $color = strtolower(trim($color));
    if ($color === '' || $color === 'draw' || $color === 'score') {
        return $bladeHearts;
    }
    $out = [];
    foreach ($bladeHearts as $bh) {
        $type = is_string($bh) ? $bh : (string) ($bh['type'] ?? $bh['color'] ?? '');
        $type = strtolower(trim($type));
        // Official wording on every recolor Live / Rin (PL!-bp8-005, PL!N-bp4-025, PL!SP-bp4-023): the five
        // other colors and ALL become {color}. Gray (colorless, incl. double gray all2), orange (PL!-bp8-023),
        // draw and score icons are not listed and stay as they are (#349).
        static $recolorable = [
            'pink' => true, 'red' => true, 'yellow' => true, 'green' => true, 'blue' => true, 'purple' => true,
            'b_heart01' => true, 'b_heart02' => true, 'b_heart03' => true, 'b_heart04' => true, 'b_heart05' => true,
            'b_heart06' => true, 'heart01' => true, 'heart02' => true, 'heart03' => true, 'heart04' => true,
            'heart05' => true, 'heart06' => true, 'all' => true, 'all1' => true, 'b_all' => true,
        ];
        $out[] = isset($recolorable[$type]) ? $color : $bh;
    }
    return $out;
}

/**
 * Legacy continuous path (Love U my friends used to misuse printed hearts).
 * Kept for any remaining continuous live_score_if_yell_has_hearts entries.
 */
function applyLiveScoreIfYellHasHeartsInZone(array &$zone, array $yellCards): void {
    hydrateYellCardsForPerformance($yellCards);
    $yellHasPrintedHearts = false;
    foreach ($yellCards as $yc) {
        if (cardHasPrintedHearts($yc)) {
            $yellHasPrintedHearts = true;
            break;
        }
    }
    if (!$yellHasPrintedHearts) {
        return;
    }
    foreach ($zone as &$lc) {
        if (!$lc || !isLiveTypeCard($lc)) {
            continue;
        }
        mergeCardCatalogFields($lc);
        foreach ($lc['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') {
                continue;
            }
            if (($ab['type'] ?? '') !== 'live_score_if_yell_has_hearts') {
                continue;
            }
            $amt = intval($ab['amount'] ?? 1);
            if (!isset($lc['_printed_score'])) {
                $lc['_printed_score'] = liveCardPrintedScore($lc);
            }
            $lc['_effect_score_bonus'] = intval($lc['_effect_score_bonus'] ?? 0) + $amt;
            $lc['score'] = intval($lc['score'] ?? 0) + $amt;
        }
    }
    unset($lc);
}

function stageMembersWithStackedEnergy(array $p): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if (countMemberStackedEnergy($p, $mbr) <= 0) continue;
        $out[] = ['slot' => $slot, 'member' => $mbr];
    }
    return $out;
}

function addBonusHeartsToMember(array &$member, array $heartsSpec, int $mult = 1): void {
    if (!isset($member['bonus_hearts'])) $member['bonus_hearts'] = [];
    foreach ($heartsSpec as $hg) {
        $color = $hg['color'] ?? 'any';
        $cnt = intval($hg['count'] ?? 1) * $mult;
        for ($i = 0; $i < $cnt; $i++) {
            $member['bonus_hearts'][] = $color;
        }
    }
}

function detachStackedEnergyForBatonTransfer(array &$member, ?array &$p = null): array {
    if ($p !== null) {
        normalizeLegacyStackedEnergyZoneRefs($p, $member);
    }
    $cards = $member['stacked_energy'] ?? [];
    unset($member['stacked_energy_ids'], $member['stacked_energy']);
    return $cards;
}

function returnStackedEnergyOnLeave(array &$p, array &$member): int {
    normalizeLegacyStackedEnergyZoneRefs($p, $member);
    $stack = $member['stacked_energy'] ?? [];
    if (empty($stack)) {
        unset($member['stacked_energy'], $member['stacked_energy_ids']);
        return 0;
    }
    if (!isset($p['energy_deck']) || !is_array($p['energy_deck'])) {
        $p['energy_deck'] = [];
    }
    $returned = 0;
    foreach ($stack as $e) {
        unset($e['active'], $e['skip_activate_next_turn']);
        $p['energy_deck'][] = $e;
        $returned++;
    }
    unset($member['stacked_energy'], $member['stacked_energy_ids']);
    return $returned;
}

function revealDeckTopLiveScore(array &$state, string $pid, array $source, int $amount): array {
    $p = &$state['players'][$pid];
    $name = $source['name_en'] ?? $source['name'] ?? 'Card';
    refreshMainDeckFromWaitingRoom($state, $pid);
    if (empty($p['main_deck'])) return $state;
    $top = array_shift($p['main_deck']);
    $isLive = ($top['card_type'] ?? '') === 'ライブ';
    $p['waiting_room'][] = $top;
    if ($isLive) {
        bumpLiveCardScore($state, $pid, $source['instance_id'] ?? '', $amount);
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $name . "] revealed Live; score +$amount.");
    } else {
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $name . '] revealed top of deck (not a Live card).');
    }
    refreshMainDeckFromWaitingRoom($state, $pid);
    return $state;
}

function lookRevealFilter(array &$p, int $look, string $filter, int $pick, string $group = '', string $nameContains = ''): int {
    $top = array_splice($p['main_deck'], 0, min($look, count($p['main_deck'])));
    $picked = 0;
    $pickedCards = [];
    $rest = [];
    foreach ($top as $c) {
        $label = $c['name_en'] ?? $c['name'] ?? '';
        $nameOk = $nameContains === '' || str_contains($label, $nameContains);
        if ($picked < $pick && $nameOk && cardMatchesGroup($c, $group, $filter)) {
            $p['hand'][] = $c;
            $pickedCards[] = $c;
            $picked++;
        } else {
            $rest[] = $c;
        }
    }
    if (!empty($rest)) {
        $p['waiting_room'] = array_merge($p['waiting_room'], $rest);
    }
    $p['_look_reveal_picked'] = $pickedCards;
    return $picked;
}

function lookRevealGroup(array &$p, int $look, string $group, string $filter, int $pick): int {
    $top = array_splice($p['main_deck'], 0, min($look, count($p['main_deck'])));
    $picked = 0;
    $pickedCards = [];
    $rest = [];
    foreach ($top as $c) {
        if ($picked < $pick && cardMatchesGroup($c, $group, $filter)) {
            $p['hand'][] = $c;
            $pickedCards[] = $c;
            $picked++;
        } else {
            $rest[] = $c;
        }
    }
    if (!empty($rest)) {
        $p['waiting_room'] = array_merge($p['waiting_room'], $rest);
    }
    $p['_look_reveal_picked'] = $pickedCards;
    return $picked;
}

/**
 * Face-up skill reveal: opponent popup + log. The revealing player does not get the overlay.
 * Use for card text that says Reveal — not for private Look-at-deck piles.
 */
function queuePublicSkillReveal(
    array $state,
    string $pid,
    array $cards,
    string $sourceName,
    string $from = 'deck'
): array {
    $cards = array_values(array_filter($cards, static fn($c) => is_array($c) && $c));
    if ($cards === []) {
        return $state;
    }
    $fromPhrase = match ($from) {
        'hand' => 'from hand',
        'waiting_room' => 'from the Waiting Room',
        'deck_to_wr' => 'from deck',
        default => 'from deck',
    };
    $names = implode(', ', array_map('cardDisplayName', $cards));
    $anims = [];
    foreach ($cards as $c) {
        $iid = (string)($c['instance_id'] ?? '');
        if ($iid === '') {
            continue;
        }
        $zoneFrom = match ($from) {
            'hand' => 'hand',
            'waiting_room' => 'waiting_room',
            'deck_to_wr' => 'main_deck',
            default => 'main_deck',
        };
        $zoneTo = match ($from) {
            'hand' => 'hand',
            'deck_to_wr' => 'waiting_room',
            default => 'hand',
        };
        $anims[] = animSpec($iid, $zoneFrom, $zoneTo, $pid, [
            'reveal' => true,
            'card' => cardPromptSummary($c),
        ]);
    }
    $state['skill_reveals'] = [
        'seq' => intval($state['seq'] ?? 0),
        'turn' => intval($state['turn'] ?? 0),
        'pid' => $pid,
        'from' => $from,
        'source_name' => $sourceName,
        'cards' => array_map('cardPromptSummary', $cards),
    ];
    return addLog(
        $state,
        $state['players'][$pid]['name'] . " — [$sourceName] revealed $names $fromPhrase.",
        'effect',
        $anims
    );
}

function pendingPromptIsPrivateLook(array $prompt): bool {
    $type = (string)($prompt['type'] ?? '');
    return in_array($type, [
        'pick_looked_deck_hand',
        'look_top_optional_wr',
        'look_deck_top_arrange',
        'look_top_optional_bottom',
        'look_top_arrange_rest_wr',
        'look_top_arrange_rest_bottom',
        'look_deck_bottom_optional_deck_position',
        'surveil2_mus_ability_choice',
        'look_top_optional_deck_bottom',
        'look_top_arrange_rest_deck_bottom',
    ], true);
}

function cardMatchesLookPick(array $card, array $cfg): bool {
    // Yoshiko-style: Member hearts / Live required-hearts thresholds (optional reveal).
    if (isset($cfg['min_member_hearts']) || isset($cfg['min_live_required'])) {
        return cardMeetsHeartThreshold(
            $card,
            intval($cfg['min_member_hearts'] ?? 0),
            intval($cfg['min_live_required'] ?? 0),
            (string)($cfg['heart_color'] ?? '')
        );
    }
    $nameContains = $cfg['name_contains'] ?? '';
    $label = $card['name_en'] ?? $card['name'] ?? '';
    if ($nameContains !== '' && !str_contains($label, $nameContains)) {
        return false;
    }
    if (!empty($cfg['min_cost']) && intval($card['cost'] ?? 0) < intval($cfg['min_cost'])) {
        return false;
    }
    if (isset($cfg['max_cost']) && intval($card['cost'] ?? 0) > intval($cfg['max_cost'])) {
        return false;
    }
    $heartColors = $cfg['heart_colors'] ?? [];
    if (empty($heartColors) && !empty($cfg['heart_color'])) {
        $heartColors = [(string)$cfg['heart_color']];
    }
    if (!empty($heartColors)) {
        $hasHeart = false;
        foreach ($heartColors as $c) {
            if (memberHasHeartColor($card, (string)$c)) {
                $hasHeart = true;
                break;
            }
        }
        if (!$hasHeart) {
            return false;
        }
    }
    // Hanayo PL!-pb2-008 uses min_required_hearts_total; Superstar Keke uses min_required_hearts.
    $minReqHearts = intval($cfg['min_required_hearts'] ?? $cfg['min_required_hearts_total'] ?? 0);
    if (($cfg['filter'] ?? '') === 'live' && $minReqHearts > 0) {
        if (liveRequiredHeartCount($card) < $minReqHearts) {
            return false;
        }
    }
    $needHeart = (string)($cfg['required_heart_color'] ?? '');
    if ($needHeart !== '') {
        if (!isLiveTypeCard($card) || liveRequiredHeartColorCount($card, $needHeart) <= 0) {
            return false;
        }
    }
    if (!empty($cfg['no_blade_heart']) && !empty($card['blade_hearts'])) {
        return false;
    }
    $subunit = $cfg['subunit'] ?? '';
    if ($subunit !== '' && !cardMatchesSubunit($card, $subunit)) {
        return false;
    }
    $names = $cfg['names'] ?? [];
    if (!empty($names) && !cardMatchesNames($card, $names)) {
        return false;
    }
    // Mei bp5-007 etc.: reveal by group name — Energy / no-group cards are not eligible.
    if (!empty($cfg['distinct_groups']) && ($card['group'] ?? '') === '') {
        return false;
    }
    return cardMatchesGroup($card, $cfg['group'] ?? '', $cfg['filter'] ?? '');
}

function lookPickIsOptional(array $cfg): bool {
    if (array_key_exists('optional_pick', $cfg)) {
        return !empty($cfg['optional_pick']);
    }
    if (isset($cfg['min_member_hearts']) || isset($cfg['min_live_required'])) {
        return true;
    }
    $filter = $cfg['filter'] ?? '';
    $group = $cfg['group'] ?? '';
    $subunit = $cfg['subunit'] ?? '';
    return $filter !== '' || $group !== '' || $subunit !== '';
}

/** Minimum main-deck cards needed for a discard-then effect to be worth doing (0 = no deck requirement). */
function optionalThenDeckLookMin(array $then): int {
    $type = $then['type'] ?? '';
    if (in_array($type, ['look_reveal_filter', 'look_reveal_group', 'look_reveal_named', 'look_reveal_heart_threshold', 'look_reveal_group_bladeless', 'look_reveal_distinct_groups'], true)) {
        return max(1, intval($then['look'] ?? 1));
    }
    if ($type === 'look_reveal_live_score_plus') {
        return 1;
    }
    if ($type === 'mill_then_add_wr_group') {
        return max(1, intval($then['mill'] ?? 1));
    }
    // energy_wait_from_deck pulls from energy_deck — handled in optionalDiscardThenViable.
    return 0;
}

/** True when optional discard's follow-up can still look/mill at least one deck card. */
function optionalDiscardThenViable(array $p, array $then): bool {
    if (($then['type'] ?? '') === 'energy_wait_from_deck') {
        $need = max(1, intval($then['count'] ?? 1));
        return count($p['energy_deck'] ?? []) >= $need;
    }
    $need = optionalThenDeckLookMin($then);
    if ($need <= 0) {
        return true;
    }
    $deck = count($p['main_deck'] ?? []);
    if ($deck >= 1) {
        return true;
    }
    // Empty deck would immediately refresh from Waiting Room before the look.
    return count($p['waiting_room'] ?? []) >= 1;
}

/**
 * Opponent Stage Members a wait-opp-by-cost/blade/hearts effect can still hit.
 *
 * @return list<array>
 */
function listWaitOpponentStageTargets(array $state, string $owner, array $effect): array {
    $opp = ($owner === 'p1') ? 'p2' : 'p1';
    $oppStage = $state['players'][$opp]['stage'] ?? [];
    if (!is_array($oppStage) || $oppStage === []) {
        return [];
    }
    $activeOnly = !empty($effect['active_only']);
    if (array_key_exists('max_original_blade', $effect) || isset($effect['max_original_blades'])) {
        $maxBlade = intval($effect['max_original_blade'] ?? $effect['max_original_blades'] ?? 2);
        return listOppStageMembersByMaxOriginalBlade($state, $opp, $maxBlade, $activeOnly);
    }
    if (isset($effect['max_original_hearts'])) {
        $maxHearts = intval($effect['max_original_hearts']);
        return listOppStageMembersByMaxOriginalHearts($state, $opp, $maxHearts, $activeOnly);
    }
    $defaultMax = (($effect['type'] ?? '') === 'optional_wait_self_wait_opp') ? 4 : 9;
    $maxCost = intval($effect['max_cost'] ?? $defaultMax);
    return listOppStageMembersByMaxCost($state, $opp, $maxCost, $activeOnly);
}

function waitOpponentStageEffectHasTargets(array $state, string $owner, array $effect): bool {
    return listWaitOpponentStageTargets($state, $owner, $effect) !== [];
}

/** True when a nested then-effect can still do something (or is not target-gated). */
function optionalThenEffectViable(array $state, string $pid, array $effect): bool {
    $type = (string)($effect['type'] ?? '');
    if ($type === '') {
        return true;
    }
    if ($type === 'wait_opponent_stage_max_cost'
        || $type === 'wait_opponent_max_cost_skip_next_activate') {
        return waitOpponentStageEffectHasTargets($state, $pid, $effect);
    }
    if ($type === 'wait_opp_max_original_blade_if_stage_group') {
        $p = $state['players'][$pid] ?? [];
        if (!stageAllMembersInGroup($p, $effect['group'] ?? '')) {
            return false;
        }
        return waitOpponentStageEffectHasTargets($state, $pid, $effect);
    }
    if ($type === 'player_choice') {
        foreach ($effect['choices'] ?? [] as $choice) {
            $child = is_array($choice) ? ($choice['effect'] ?? []) : [];
            if (!is_array($child)) {
                $child = [];
            }
            if (optionalThenEffectViable($state, $pid, $child)) {
                return true;
            }
        }
        return false;
    }
    return true;
}

function filterPlayerChoiceViableChoices(array $state, string $pid, array $ab): array {
    $out = [];
    foreach ($ab['choices'] ?? [] as $key => $choice) {
        $child = is_array($choice) ? ($choice['effect'] ?? []) : [];
        if (!is_array($child)) {
            $child = [];
        }
        if (optionalThenEffectViable($state, $pid, $child)) {
            $out[$key] = $choice;
        }
    }
    return $out;
}

function optionalAbilityEnergyCost(array $ab): int {
    $type = (string)($ab['type'] ?? '');
    $cost = intval($ab['energy_cost'] ?? 0);
    if (in_array($type, [
        'optional_pay_energy',
        'optional_pay_energy_on_enter',
        'optional_pay_energy_if_baton',
        'optional_pay_energy_live_success',
        'optional_pay_energy_add_from_wr',
    ], true)) {
        $cost = max($cost, intval($ab['cost'] ?? 0));
    }
    return $cost;
}

function optionalAbilityHasAffordableEnergy(array $p, array $ab): bool {
    $cost = optionalAbilityEnergyCost($ab);
    if ($cost <= 0) {
        return true;
    }
    return countActiveEnergyInZone($p) >= $cost;
}

function optionalDiscardPromptHandViable(array $p, array $ab): bool {
    $need = max(0, intval($ab['discard'] ?? 1));
    if ($need <= 0) {
        return true;
    }
    $filter = (string)($ab['filter'] ?? '');
    $group = (string)($ab['group'] ?? '');
    $n = 0;
    foreach ($p['hand'] ?? [] as $hc) {
        if (!$hc) {
            continue;
        }
        if ($filter === 'live' && !isLiveTypeCard($hc)) {
            continue;
        }
        if ($filter === 'member' && !isMemberCard($hc)) {
            continue;
        }
        // "Put 1 μ's card from your hand…": only cards of that group can pay it.
        if ($group !== '' && ($ab['type'] ?? '') === 'optional_discard_prompt' && !cardInGroup($hc, $group)) {
            continue;
        }
        $n++;
    }
    return $n >= $need;
}

/**
 * "Put N cards from hand into the Waiting Room: add 1 <filter> card from your Waiting Room to your hand" is only
 * worth offering when a card could be added afterwards: one already in the Waiting Room, or a hand card that
 * matches (it lands in the Waiting Room as the cost and can be taken back).
 */
function optionalDiscardAddFromWrViable(array $p, array $ab, array $then): bool {
    $cfg = wrPickCfgFromAbility($then);
    if (isset($then['min_score'])) {
        $cfg['min_score'] = intval($then['min_score']);
    }
    if (isset($then['min_live_score'])) {
        $cfg['min_live_score'] = intval($then['min_live_score']);
    }
    if (!empty(wrCandidatesMatching($p, $cfg))) {
        return true;
    }
    $filter = (string)($ab['filter'] ?? '');
    foreach ($p['hand'] ?? [] as $hc) {
        if (!is_array($hc)) {
            continue;
        }
        if ($filter === 'live' && !isLiveTypeCard($hc)) {
            continue;
        }
        if ($filter === 'member' && !isMemberCard($hc)) {
            continue;
        }
        $probe = $p;
        $probe['waiting_room'][] = $hc;
        if (!empty(wrCandidatesMatching($probe, $cfg))) {
            return true;
        }
    }
    return false;
}

/** True when a copied / granted ability should skip its printed cost (#372 free_cost). */
function abilityTriggerIsFree(array $ab, array $ctx = []): bool {
    return !empty($ab['free_cost']) || !empty($ctx['free_cost']);
}

/**
 * True when an optional cost ability should be offered: the player can pay,
 * and at least one follow-up can still resolve (e.g. a legal opp Wait target,
 * or a player_choice branch such as Draw when Wait has none).
 */
function optionalCostAbilityShouldOpen(array $state, string $pid, array $ab): bool {
    $p = $state['players'][$pid] ?? [];
    $type = (string)($ab['type'] ?? '');
    $free = abilityTriggerIsFree($ab);
    if (!$free && !optionalAbilityHasAffordableEnergy($p, $ab)) {
        return false;
    }
    if ($type === 'optional_discard_prompt') {
        // free_cost waives the hand discard; still require a legal then effect.
        if (!$free && !optionalDiscardPromptHandViable($p, $ab)) {
            return false;
        }
        $then = $ab['then'] ?? [];
        if (!is_array($then)) {
            $then = [];
        }
        if (!optionalDiscardThenViable($p, $then)) {
            return false;
        }
        if (($then['type'] ?? '') === 'add_from_wr' && !optionalDiscardAddFromWrViable($p, $ab, $then)) {
            return false;
        }
        return optionalThenEffectViable($state, $pid, $then);
    }
    if ($type === 'optional_wait_self_wait_opp') {
        return waitOpponentStageEffectHasTargets($state, $pid, $ab);
    }
    if (in_array($type, ['optional_pay_energy', 'optional_pay_energy_on_enter'], true)) {
        $then = $ab['then'] ?? [];
        if (is_array($then) && ($then['type'] ?? '') !== '') {
            return optionalThenEffectViable($state, $pid, $then);
        }
        return true;
    }
    return true;
}

function applyLookPickHand(array &$p, array $looked, array $pickIds): array {
    $pickSet = array_flip(array_values(array_filter($pickIds)));
    $rest = [];
    foreach ($looked as $c) {
        $id = (string)($c['instance_id'] ?? $c['id'] ?? '');
        if ($id !== '' && isset($pickSet[$id])) {
            $p['hand'][] = $c;
            unset($pickSet[$id]);
        } else {
            $rest[] = $c;
        }
    }
    return $rest;
}

function beginLookRevealPick(array $state, string $pid, string $name, array &$p, array $cfg): array {
    $look = intval($cfg['look'] ?? 5);
    $pickCount = max(1, intval($cfg['pick'] ?? 1));
    $optional = lookPickIsOptional($cfg);

    refreshMainDeckFromWaitingRoom($state, $pid);
    $top = array_splice($p['main_deck'], 0, min($look, count($p['main_deck'])));
    if (empty($top)) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] looked at deck top; no cards.");
    }
    if (empty($p['main_deck'])) {
        refreshMainDeckFromWaitingRoom($state, $pid);
    }

    $eligible = array_values(array_filter($top, fn($c) => cardMatchesLookPick($c, $cfg)));

    // Always open the pick, even with one candidate (player input / immersion).

    $eligibleIds = array_values(array_filter(array_map(
        fn($c) => $c['instance_id'] ?? '',
        $eligible
    )));
    // Always show the looked cards — even with zero matches — so the player can confirm
    // before they go to the Waiting Room (optional skip when nothing is eligible).
    if (empty($eligible)) {
        $optional = true;
    }
    $destMode = $cfg['destination'] ?? 'hand';
    if (empty($eligible)) {
        $promptText = 'No matching cards among these. Confirm to put them into the Waiting Room.';
    } elseif ($destMode === 'hand_or_stage') {
        $promptText = $optional
            ? 'Choose 1 Member to add to your hand or play to an empty Stage area (or skip).'
            : 'Choose 1 Member to add to your hand or play to an empty Stage area.';
    } elseif (!empty($cfg['distinct_groups'])) {
        $promptText = $optional
            ? "Choose up to $pickCount card(s) with different group names to add to your hand (or skip)."
            : "Choose up to $pickCount card(s) with different group names to add to your hand.";
    } else {
        $promptText = $optional
            ? ($pickCount === 1
                ? 'Choose 1 card to add to your hand (or skip).'
                : "Choose up to $pickCount card(s) to add to your hand (or skip).")
            : ($pickCount === 1
                ? 'Choose 1 card to add to your hand.'
                : "Choose $pickCount card(s) to add to your hand.");
    }

    $state['surveil_stash'] = $top;
    $state['pending_prompt'] = [
        'type'         => 'pick_looked_deck_hand',
        'owner'        => $pid,
        'responder'    => $pid,
        'source_name'  => $name,
        'candidates'   => array_map('cardPromptSummary', $top),
        'eligible_ids' => $eligibleIds,
        'pick_count'   => $pickCount,
        'optional'     => $optional,
        'prompt'       => $promptText,
        'ability'      => $cfg,
    ];
    $logSuffix = empty($eligible)
        ? ' card(s); none eligible (confirm).'
        : ' card(s) (choose).';
    return addLog($state, $state['players'][$pid]['name'] .
        ' — [' . $name . '] looked at ' . count($top) . $logSuffix);
}

function memberHeartCount(array $member): int {
    $n = 0;
    foreach ($member['hearts'] ?? [] as $hg) {
        $n += intval($hg['count'] ?? 1);
    }
    return $n;
}

function memberHeartColorCount(array $member, string $color): int {
    if ($color === '') {
        return memberHeartCount($member);
    }
    $n = 0;
    foreach ($member['hearts'] ?? [] as $hg) {
        if (($hg['color'] ?? '') === $color) {
            $n += intval($hg['count'] ?? 1);
        }
    }
    return $n;
}

function liveRequiredHeartColorCount(array $live, string $color): int {
    if ($color === '') {
        return liveRequiredHeartCount($live);
    }
    $n = 0;
    foreach ($live['required_hearts'] ?? $live['hearts'] ?? [] as $hg) {
        if (($hg['color'] ?? '') === $color) {
            $n += intval($hg['count'] ?? 1);
        }
    }
    return $n;
}

/**
 * `bonus_hearts` entries are either a color string ("purple") or {color, count} (Keke Tang PL!SP-bp7 grants 2 at once).
 * Every reader must go through these so a {color,count} entry never reaches an array key or a string compare.
 */
function bonusHeartEntryColor(mixed $bh): string {
    return is_array($bh) ? (string)($bh['color'] ?? '') : (string)$bh;
}

function bonusHeartEntryCount(mixed $bh): int {
    return is_array($bh) ? max(1, intval($bh['count'] ?? 1)) : 1;
}

/** Number of bonus hearts of $color (any color when ''), counting {color,count} entries by their count. */
function memberBonusHeartCount(array $member, string $color = ''): int {
    $n = 0;
    foreach ($member['bonus_hearts'] ?? [] as $bh) {
        $c = bonusHeartEntryColor($bh);
        if ($c === '' || $c === 'draw') {
            continue;
        }
        if ($color === '' || $c === $color) {
            $n += bonusHeartEntryCount($bh);
        }
    }
    return $n;
}

function memberContinuousHeartCount(array $member, array $state, string $pid): int {
    $n = 0;
    foreach ($member['bonus_hearts'] ?? [] as $bh) {
        if (is_array($bh)) {
            $n += max(1, intval($bh['count'] ?? 1));
        } else {
            $n += 1;
        }
    }
    foreach ($member['abilities'] ?? [] as $ab) {
        if (($ab['trigger'] ?? '') !== 'continuous') continue;
        if (($ab['type'] ?? '') === 'heart_if_opp_wait_min') {
            $opp = ($pid === 'p1') ? 'p2' : 'p1';
            if (countOppWaitMembers($state, $opp) >= intval($ab['min_count'] ?? 2)) {
                $n += intval($ab['count'] ?? 1);
            }
        }
        if (($ab['type'] ?? '') === 'heart_per_opp_wait') {
            $opp = ($pid === 'p1') ? 'p2' : 'p1';
            $n += countOppWaitMembers($state, $opp) * intval($ab['amount'] ?? 1);
        }
    }
    return $n;
}

function getContinuousWildHearts(array $state, string $pid): int {
    $n = 0;
    foreach ($state['players'][$pid]['stage'] ?? [] as $member) {
        if (!$member) continue;
        foreach ($member['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') continue;
            if (($ab['type'] ?? '') === 'wild_heart_blade_if_distinct_costs') {
                if (countDistinctCostsOnStage($state['players'][$pid])
                    >= intval($ab['min_count'] ?? 3)) {
                    $n += intval($ab['hearts'][0]['count'] ?? 1);
                }
            }
        }
    }
    return $n;
}

/** Hearts on stage members grouped by color for UI summaries. */
/** Hearts revealed on Yell cards (sideways blade hearts only) as color counts. */
function aggregateYellHeartsByColor(array $yellCards): array {
    $flat = [];
    foreach ($yellCards as $c) {
        foreach ($c['blade_hearts'] ?? [] as $bh) {
            // Expand all2 / heart07 into two wild hearts (same as getHeartIconsFromBladeHeart).
            // Leaving "all2" as its own key made the stage HUD show two gray chips
            // (any + all2) that both use heart00.png.
            if (function_exists('getHeartIconsFromBladeHeart')) {
                foreach (getHeartIconsFromBladeHeart($bh) as $color) {
                    $flat[] = normalizeHeartColor((string)$color);
                }
                continue;
            }
            if (is_string($bh)) {
                if ($bh === 'draw' || $bh === 'score') {
                    continue;
                }
                $type = $bh;
            } elseif (($bh['type'] ?? '') === 'draw' || ($bh['type'] ?? '') === 'score') {
                continue;
            } else {
                $type = (string)($bh['color'] ?? $bh['type'] ?? 'any');
            }
            $typeLower = strtolower(trim($type));
            if (in_array($typeLower, ['all2', 'all_2', 'b_heart07', 'heart07'], true)) {
                $flat[] = 'any';
                $flat[] = 'any';
            } else {
                $flat[] = normalizeHeartColor($type);
            }
        }
    }
    $map = [];
    foreach ($flat as $color) {
        $map[$color] = ($map[$color] ?? 0) + 1;
    }
    ksort($map);
    $out = [];
    foreach ($map as $color => $count) {
        $out[] = ['color' => $color, 'count' => $count];
    }
    return $out;
}

function mergeHeartColorCounts(array $a, array $b): array {
    $map = [];
    foreach (array_merge($a, $b) as $hg) {
        $color = normalizeHeartColor((string)($hg['color'] ?? 'any'));
        $map[$color] = ($map[$color] ?? 0) + max(1, intval($hg['count'] ?? 1));
    }
    ksort($map);
    $out = [];
    foreach ($map as $color => $count) {
        $out[] = ['color' => $color, 'count' => $count];
    }
    return $out;
}

/**
 * Flat heart colors a Stage Member contributes until Live ends.
 * - replaced_hearts: printed hearts become that color (same counts) — Lanzhu / Kasumi-style.
 * - bonus_hearts: extra member-scoped hearts for this Live.
 * - hearts_treat_as: force all contributed hearts to one color.
 */
function memberPerformanceHeartsFlat(array $member): array {
    $treatAs = $member['hearts_treat_as'] ?? null;
    $replaceColor = null;
    if (!empty($member['replaced_hearts']) && is_array($member['replaced_hearts'])) {
        $replaceColor = normalizeHeartColor((string)($member['replaced_hearts'][0] ?? ''));
        if ($replaceColor === '') {
            $replaceColor = null;
        }
    }
    $out = [];
    // N-bp7-003 copies the hearts of the card it put underneath for this Live.
    $printed = (!empty($member['bp7_hearts_override']) && is_array($member['bp7_hearts_override']))
        ? $member['bp7_hearts_override']
        : ($member['hearts'] ?? []);
    foreach ($printed as $hg) {
        $color = $replaceColor ?? normalizeHeartColor((string)($hg['color'] ?? 'any'));
        if ($treatAs) {
            $color = normalizeHeartColor((string)$treatAs);
        }
        $n = max(1, intval($hg['count'] ?? 1));
        for ($i = 0; $i < $n; $i++) {
            $out[] = $color;
        }
    }
    foreach ($member['bonus_hearts'] ?? [] as $bh) {
        if (is_array($bh)) {
            $color = normalizeHeartColor((string)($bh['color'] ?? 'any'));
            $n = max(1, intval($bh['count'] ?? 1));
        } else {
            $color = normalizeHeartColor((string)$bh);
            $n = 1;
        }
        if ($treatAs) {
            $color = normalizeHeartColor((string)$treatAs);
        }
        for ($i = 0; $i < $n; $i++) {
            $out[] = $color;
        }
    }
    // PL!N-bp8-026 Solitude Rain: some colors on this Member become another color until the Live ends.
    if (!empty($member['bp8_heart_recolor']) && is_array($member['bp8_heart_recolor'])) {
        foreach ($out as $i => $c) {
            if (isset($member['bp8_heart_recolor'][$c])) {
                $out[$i] = normalizeHeartColor((string)$member['bp8_heart_recolor'][$c]);
            }
        }
    }
    return $out;
}

function aggregateStageHeartsByColor(?array $stage): array {
    $map = [];
    if (!$stage) {
        return [];
    }
    foreach ($stage as $member) {
        if (!$member) {
            continue;
        }
        foreach (memberPerformanceHeartsFlat($member) as $color) {
            $map[$color] = ($map[$color] ?? 0) + 1;
        }
    }
    ksort($map);
    $out = [];
    foreach ($map as $color => $count) {
        $out[] = ['color' => $color, 'count' => $count];
    }
    return $out;
}

/** Total Yell (Blade) from active stage members — mirrors performance draw count. */
function computeYellBladeTotal(array $state, string $pid): int {
    if (empty($state['players'][$pid])) {
        return 0;
    }
    $total = 0;
    foreach ($state['players'][$pid]['stage'] ?? [] as $slot => $member) {
        if (!$member || !memberContributesBladeToYell($member)) {
            continue;
        }
        $total += getMemberBlade($member, $state, $pid, (string)$slot);
        if (!empty($member['hearts_as_blade_color'])) {
            $total += memberHeartCount($member);
        }
    }
    // Player-wide Stage Blade (blade_bonus) applies once. Per-Member Live gains,
    // including Ai♡Scream! both_stages_blade, are already in getMemberBlade.
    $state = initLiveModifiers($state);
    $total += getStageBladeBonus($state, $pid);
    return $total;
}

/**
 * Cards revealed for Yell: Blade − reveal reductions + extra reveal modifiers
 * (e.g. Bokutachi PL!-pb2-039 Live Start +10, #248).
 */
function computeYellRevealCount(array $state, string $pid): int {
    $totalBlade = computeYellBladeTotal($state, $pid);
    $state = initLiveModifiers($state);
    $yellReduction = intval($state['live_modifiers'][$pid]['yell_reveal_reduction'] ?? 0);
    $extraYell = intval($state['live_modifiers'][$pid]['extra_yell_reveal'] ?? 0);
    $n = max(0, $totalBlade - $yellReduction + $extraYell);
    // Live Tour: the player's deck bonus, and a Stage Rule that holds for both seats.
    return $n > 0 ? $n + tourYellBonus($state, $pid) + tourRuleYellBonus($state) : 0;
}

/** Live Tour deck bonus: more Yell cards for the player (p1) on the first turns. Without Blades there is no Yell. */
function tourYellBonus(array $state, string $pid): int {
    $b = $state['tour']['yell_bonus'] ?? null;
    if ($pid !== 'p1' || !is_array($b) || intval($state['turn'] ?? 1) > intval($b['until'] ?? 0)) {
        return 0;
    }
    return max(0, intval($b['n'] ?? 0));
}

function liveRequiredHeartCount(array $live): int {
    $n = 0;
    foreach ($live['required_hearts'] ?? $live['hearts'] ?? [] as $hg) {
        $n += intval($hg['count'] ?? 1);
    }
    return $n;
}

/**
 * Sum hearts on Stage Members of a group.
 * Color checks use performance hearts (treat_as / replaced / bonus / bp7 override)
 * so Live Start order like Tokimeki → Torikoriko sees effective greens (#214).
 * When $state + $pid are provided, [Always] continuous hearts are included too.
 */
function sumGroupStageHearts(
    array $p,
    string $group,
    string $color = '',
    ?array $state = null,
    ?string $pid = null
): int {
    $n = 0;
    $want = $color === '' ? '' : normalizeHeartColor($color);
    foreach ($p['stage'] as $slot => $m) {
        if (!$m || !cardInGroup($m, $group)) {
            continue;
        }
        if ($want === '') {
            $n += count(memberPerformanceHeartsFlat($m));
            continue;
        }
        if ($state !== null && $pid !== null) {
            $n += stageMemberHeartColorCount($state, $pid, $m, (string)$slot, $want);
            continue;
        }
        foreach (memberPerformanceHeartsFlat($m) as $c) {
            if (normalizeHeartColor((string)$c) === $want) {
                $n++;
            }
        }
    }
    return $n;
}

function cardMeetsHeartThreshold(array $c, int $minMemberHearts, int $minLiveRequired, string $heartColor = ''): bool {
    if (($c['card_type'] ?? '') === 'メンバー') {
        return ($heartColor === ''
            ? memberHeartCount($c)
            : memberHeartColorCount($c, $heartColor)) >= $minMemberHearts;
    }
    if (($c['card_type'] ?? '') === 'ライブ') {
        return ($heartColor === ''
            ? liveRequiredHeartCount($c)
            : liveRequiredHeartColorCount($c, $heartColor)) >= $minLiveRequired;
    }
    return false;
}

function cardHasLiveStartAbility(array $card): bool {
    foreach ($card['abilities'] ?? [] as $ab) {
        $t = $ab['trigger'] ?? '';
        if ($t === 'live_start' || $t === 'on_enter_or_live_start') {
            return true;
        }
    }
    return false;
}

function listWrMemberEnterAbilities(array $member): array {
    $choices = [];
    foreach ($member['abilities'] ?? [] as $idx => $ab) {
        if (($ab['trigger'] ?? '') !== 'on_enter') {
            continue;
        }
        $choices[] = ['index' => $idx, 'ability' => $ab];
    }
    return $choices;
}

function countCombinedSuccessLives(array $state): int {
    return count($state['players']['p1']['success_lives'] ?? [])
        + count($state['players']['p2']['success_lives'] ?? []);
}

function stageHasGroupMemberMinHearts(array $p, string $group, int $minHearts): bool {
    foreach ($p['stage'] as $m) {
        if (!$m || !cardInGroup($m, $group)) continue;
        if (memberHeartCount($m) >= $minHearts) return true;
    }
    return false;
}

function stageHasGroupMemberMinBlades(
    array $p,
    string $group,
    int $minBlades,
    ?array $state = null,
    ?string $pid = null
): bool {
    foreach ($p['stage'] as $slot => $m) {
        if (!$m || !cardMatchesGroup($m, $group, 'member')) continue;
        // Official blade-icon checks use current Blade (grants / Always), not printed only.
        if ($state !== null && $pid !== null) {
            $blade = getMemberBlade($m, $state, $pid, is_string($slot) ? $slot : '');
        } else {
            $blade = intval($m['blade'] ?? 0);
        }
        if ($blade >= $minBlades) return true;
    }
    return false;
}

function positionChangeOffCenter(array &$p, string $instanceId): bool {
    if (($p['stage']['center']['instance_id'] ?? '') !== $instanceId) return false;
    $member = $p['stage']['center'];
    foreach (['left', 'right'] as $toSlot) {
        $other = $p['stage'][$toSlot];
        $p['stage'][$toSlot] = $member;
        $p['stage']['center'] = $other;
        return true;
    }
    return false;
}

function waitOpponentActiveMembers(array &$state, string $oppId, int $count, ?string $effectSourcePid = null): int {
    $waited = 0;
    foreach ($state['players'][$oppId]['stage'] as $slot => &$mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        $snap = memberSnapshot($mbr);
        waitMember($mbr, $state);
        if ($effectSourcePid) {
            $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
        }
        $waited++;
        if ($waited >= $count) break;
    }
    unset($mbr);
    return $waited;
}

/** Yell score icons / yell-Live counts only apply during the current Performance round. */
function isLiveScoreYellContext(array $state): bool {
    if (function_exists('isInPerformancePhase') && isInPerformancePhase($state)) {
        return true;
    }
    if (in_array($state['phase'] ?? '', [
        'live_performance_first',
        'live_performance_second',
        'live_success_effects',
        'live_judge',
    ], true)) {
        return true;
    }
    // Main-phase carryover: judge bonuses still apply until the next Performance begins.
    if (in_array($state['phase'] ?? '', [
        'main_first', 'main_second', 'active_first', 'active_second',
    ], true)) {
        return !empty($state['_live_round_success_snapshot'])
            || !empty($state['_yell_reveal_snapshot'])
            || !empty($state['_yell_blade_snapshot']);
    }
    return false;
}

/**
 * Strawberry Trapper etc.: opponent succeeded a Live this Performance/turn and currently
 * has no surplus Hearts (including after Kowareyasuki strips surplus mid–Live Success).
 *
 * Requires a real Live-round success — not merely individual cards that paid hearts on a
 * failed multi-Live attempt (`live_perf_success` can list those card ids).
 */
function opponentSucceededLiveWithoutCurrentExcess(array $state, string $opp): bool {
    $succeeded = !empty($state['live_round_success'][$opp])
        || !empty($state['players'][$opp]['succeeded_live_this_turn']);
    if (!$succeeded) {
        return false;
    }
    if (array_key_exists($opp, $state['_live_excess_hearts'] ?? [])) {
        return intval($state['_live_excess_hearts'][$opp]) === 0;
    }
    return !empty($state['_live_success_no_excess'][$opp]);
}

/**
 * Live Success types that read the opponent's Live outcome / surplus this Performance.
 * When the opponent has not finished their Live attempt yet (first performer), these must
 * wait — otherwise Kowareyasuki/Strawberry Trapper no-op before surplus exists (4DA0F8).
 */
function liveSuccessAbilityDependsOnOpponentLiveOutcome(array $ab): bool {
    $type = (string)($ab['type'] ?? '');
    return in_array($type, [
        'live_success_opp_lose_surplus_score',
        'score_if_group_stage_hearts_opp_no_excess',
    ], true);
}

/** True once this seat's Live Show has recorded live_round_success for the Performance. */
function opponentLiveAttemptResolvedThisPerformance(array $state, string $opp): bool {
    return array_key_exists($opp, $state['live_round_success'] ?? []);
}

/**
 * Queue a Live Success ability until the opponent's Live attempt resolves this Performance.
 *
 * @param array<string, mixed> $ctx
 */
function queueDeferredLiveSuccessAbility(
    array $state,
    string $pid,
    array $source,
    array $ab,
    array $ctx
): array {
    $state['_deferred_live_success'] = $state['_deferred_live_success'] ?? [];
    $state['_deferred_live_success'][] = [
        'pid' => $pid,
        'source_id' => (string)($source['instance_id'] ?? ''),
        'ability' => $ab,
        'ctx' => $ctx,
    ];
    return $state;
}

/**
 * Resolve Live Success abilities that were waiting on the opponent's Live outcome.
 * Call after a seat's live_round_success / surplus is written (success or fail).
 */
function flushDeferredLiveSuccessAbilities(array $state): array {
    $queue = $state['_deferred_live_success'] ?? [];
    if (!is_array($queue) || $queue === []) {
        unset($state['_deferred_live_success']);
        return $state;
    }
    unset($state['_deferred_live_success']);
    $n = count($queue);
    for ($i = 0; $i < $n; $i++) {
        $item = $queue[$i];
        if (!is_array($item)) {
            continue;
        }
        $pid = (string)($item['pid'] ?? '');
        $sourceId = (string)($item['source_id'] ?? '');
        $ab = $item['ability'] ?? null;
        $ctx = is_array($item['ctx'] ?? null) ? $item['ctx'] : [];
        if ($pid === '' || $sourceId === '' || !is_array($ab)) {
            continue;
        }
        $source = null;
        foreach ($state['players'][$pid]['live_zone'] ?? [] as $lc) {
            if ($lc && ($lc['instance_id'] ?? '') === $sourceId) {
                $source = $lc;
                break;
            }
        }
        if ($source === null) {
            foreach (['left', 'center', 'right'] as $slot) {
                $m = $state['players'][$pid]['stage'][$slot] ?? null;
                if ($m && ($m['instance_id'] ?? '') === $sourceId) {
                    $source = $m;
                    break;
                }
            }
        }
        if ($source === null) {
            continue;
        }
        $opp = ($pid === 'p1') ? 'p2' : 'p1';
        if (liveSuccessAbilityDependsOnOpponentLiveOutcome($ab)
            && !opponentLiveAttemptResolvedThisPerformance($state, $opp)
        ) {
            $state = queueDeferredLiveSuccessAbility($state, $pid, $source, $ab, $ctx);
            continue;
        }
        $state = resolveAbilityEffect($state, $pid, $source, $ab, $ctx);
        if (!empty($state['pending_prompt'])) {
            $state['_deferred_live_success'] = array_merge(
                $state['_deferred_live_success'] ?? [],
                array_slice($queue, $i + 1)
            );
            return $state;
        }
    }
    return $state;
}

function bumpLiveCardScore(array &$state, string $pid, string $instanceId, int $amount): bool {
    if ($instanceId === '' || $amount === 0) {
        return false;
    }
    foreach ($state['players'][$pid]['live_zone'] as &$lc) {
        if ($lc && ($lc['instance_id'] ?? '') === $instanceId) {
            // Hydrate printed score before bumping — unset score must not become 0+N.
            mergeCardCatalogFields($lc);
            if (!isset($lc['_printed_score'])) {
                $lc['_printed_score'] = liveCardPrintedScore($lc);
            }
            // Track non-continuous bumps so spBp2RefreshLiveZoneScores cannot wipe them
            // (issue #107 Distortion / other Live Start +score skills).
            $lc['_effect_score_bonus'] = intval($lc['_effect_score_bonus'] ?? 0) + $amount;
            $lc['score'] = intval($lc['score'] ?? 0) + $amount;
            unset($lc);
            return true;
        }
    }
    unset($lc);
    return false;
}

function reduceHeartRequirements(array $required, int $reduce): array {
    if ($reduce <= 0) return $required;
    $req = array_map(fn($h) => [
        'color' => $h['color'] ?? 'any',
        'count' => intval($h['count'] ?? 1),
    ], $required);
    while ($reduce > 0 && !empty($req)) {
        $i = count($req) - 1;
        $c = $req[$i]['count'];
        if ($c <= $reduce) {
            $reduce -= $c;
            array_pop($req);
        } else {
            $req[$i]['count'] = $c - $reduce;
            $reduce = 0;
        }
    }
    return array_values($req);
}

/**
 * Gray / any / wild / all are the same wildcard heart bucket on Live cards.
 * Catalog data mixes "gray" and "any"; Live Start reductions often store "any".
 */
function normalizeRequiredHeartColor(string $color): string {
    $c = strtolower(trim($color));
    return in_array($c, ['any', 'wild', 'gray', 'all', ''], true) ? 'any' : $c;
}

function heartRequirementColorsMatch(string $reqColor, string $targetColor): bool {
    return normalizeRequiredHeartColor($reqColor) === normalizeRequiredHeartColor($targetColor);
}

function reduceHeartRequirementsByColor(array $required, string $color, int $reduce): array {
    if ($reduce <= 0) return $required;
    $req = array_map(fn($h) => [
        'color' => $h['color'] ?? 'any',
        'count' => intval($h['count'] ?? 1),
    ], $required);
    foreach ($req as &$h) {
        if ($reduce <= 0) break;
        if (!heartRequirementColorsMatch((string)($h['color'] ?? ''), $color)) continue;
        $take = min($h['count'], $reduce);
        $h['count'] -= $take;
        $reduce -= $take;
    }
    unset($h);
    return array_values(array_filter($req, fn($h) => ($h['count'] ?? 0) > 0));
}

function increaseHeartRequirementsByColor(array $required, string $color, int $amount): array {
    if ($amount <= 0) {
        return $required;
    }
    $req = array_map(fn($h) => [
        'color' => $h['color'] ?? 'any',
        'count' => intval($h['count'] ?? 1),
    ], $required);
    foreach ($req as &$h) {
        if (heartRequirementColorsMatch((string)($h['color'] ?? ''), $color)) {
            $h['count'] += $amount;
            unset($h);
            return $req;
        }
    }
    unset($h);
    $req[] = ['color' => normalizeRequiredHeartColor($color), 'count' => $amount];
    return $req;
}

function applyLiveHeartReductions(array $required, array $liveCard): array {
    $req = $required;
    $generic = intval($liveCard['hearts_reduction'] ?? 0);
    if ($generic > 0) {
        $req = reduceHeartRequirements($req, $generic);
    }
    // Legacy Niji path stored gray reductions separately from hearts_color_reduction.
    $grayOnly = intval($liveCard['hearts_reduction_gray'] ?? 0);
    if ($grayOnly > 0) {
        $req = reduceHeartRequirementsByColor($req, 'any', $grayOnly);
    }
    foreach ($liveCard['hearts_color_reduction'] ?? [] as $color => $n) {
        $req = reduceHeartRequirementsByColor($req, $color, intval($n));
    }
    // PL!-bp8-001 Honoka continuous gray reduction (refreshed at Live Start / heart check).
    $bp8Cont = intval($liveCard['bp8_cont_reduction'] ?? 0);
    if ($bp8Cont > 0) {
        $req = reduceHeartRequirementsByColor($req, 'any', $bp8Cont);
    }
    foreach ($liveCard['hearts_color_increase'] ?? [] as $color => $n) {
        $req = increaseHeartRequirementsByColor($req, (string)$color, intval($n));
    }
    // EMOTION (etc.): Live Start score_per_named_success_live stores gray/any increases
    // on hearts_increase_gray / hearts_increase — must affect heart checks + HUD (#97).
    $grayInc = intval($liveCard['hearts_increase_gray'] ?? 0);
    if ($grayInc > 0) {
        $req = increaseHeartRequirementsByColor($req, 'any', $grayInc);
    }
    $genericInc = intval($liveCard['hearts_increase'] ?? 0);
    if ($genericInc > 0) {
        $req = increaseHeartRequirementsByColor($req, 'any', $genericInc);
    }
    return $req;
}

function bumpLiveCardColorReduction(array &$state, string $pid, string $instanceId, string $color, int $amount): void {
    foreach ($state['players'][$pid]['live_zone'] as &$lc) {
        if ($lc && ($lc['instance_id'] ?? '') === $instanceId) {
            if (!isset($lc['hearts_color_reduction']) || !is_array($lc['hearts_color_reduction'])) {
                $lc['hearts_color_reduction'] = [];
            }
            $lc['hearts_color_reduction'][$color] = intval($lc['hearts_color_reduction'][$color] ?? 0) + $amount;
            unset($lc);
            return;
        }
    }
    unset($lc);
}

/**
 * Live reprints sometimes omit subunit while another printing of the same song
 * has it (Nightingale Love Song L vs SRL). "-" is an explicit non-subunit.
 */
function catalogLiveSubunitFromSiblingPrints(array $card): string {
    if (!isLiveTypeCard($card)) {
        return '';
    }
    static $byName = null;
    if ($byName === null) {
        $byName = [];
        foreach (tcgCardsCatalogMap() as $c) {
            if (!is_array($c) || !isLiveTypeCard($c)) {
                continue;
            }
            $sub = trim((string)($c['subunit'] ?? ''));
            if ($sub === '' || $sub === '-') {
                continue;
            }
            foreach (['name_en', 'name'] as $key) {
                $name = trim((string)($c[$key] ?? ''));
                if ($name === '') {
                    continue;
                }
                if (!isset($byName[$name])) {
                    $byName[$name] = $sub;
                } elseif ($byName[$name] !== $sub) {
                    $byName[$name] = '';
                }
            }
        }
    }
    $names = [
        trim((string)($card['name_en'] ?? '')),
        trim((string)($card['name'] ?? '')),
    ];
    $no = (string)($card['card_no'] ?? '');
    if ($no !== '') {
        $base = tcgCatalogCardByNo($no);
        if (is_array($base)) {
            $names[] = trim((string)($base['name_en'] ?? ''));
            $names[] = trim((string)($base['name'] ?? ''));
        }
    }
    foreach ($names as $name) {
        if ($name !== '' && !empty($byName[$name])) {
            return $byName[$name];
        }
    }
    return '';
}

function cardEffectiveSubunits(array $card): array {
    mergeCardCatalogFields($card);
    $subs = [];
    if (!empty($card['subunit']) && trim((string)$card['subunit']) !== '-') {
        $subs[] = $card['subunit'];
    }
    foreach ($card['abilities'] ?? [] as $ab) {
        if (($ab['trigger'] ?? '') !== 'continuous') continue;
        if (($ab['type'] ?? '') !== 'treat_as_subunits') continue;
        foreach ($ab['subunits'] ?? [] as $s) {
            if ($s !== '') $subs[] = $s;
        }
    }
    // Older μ's prints often omit subunit in cards.json (#230).
    if ($subs === [] && function_exists('inferMemberSubunitFromName')) {
        $inferred = inferMemberSubunitFromName($card);
        if ($inferred !== '') {
            $subs[] = $inferred;
        }
    }
    // Same Live, other printing already classified (PL!-bp4-024-L ← SRL).
    if ($subs === [] && isLiveTypeCard($card)) {
        $inherited = catalogLiveSubunitFromSiblingPrints($card);
        if ($inherited !== '') {
            $subs[] = $inherited;
        }
    }
    return array_values(array_unique($subs));
}

function cardMatchesSubunit(array $card, string $subunit): bool {
    if ($subunit === '') return true;
    foreach (cardEffectiveSubunits($card) as $s) {
        if (subunitNamesMatch($s, $subunit)) return true;
    }
    return false;
}

function countWrSubunitFilter(array $p, string $subunit, string $filter = 'live'): int {
    $n = 0;
    foreach ($p['waiting_room'] ?? [] as $c) {
        if (!is_array($c)) continue;
        mergeCardCatalogFields($c);
        if (!cardMatchesSubunit($c, $subunit)) continue;
        if ($filter !== '' && !cardMatchesGroup($c, '', $filter)) continue;
        $n++;
    }
    return $n;
}

function countDistinctNamedGroupOnStage(array $p, string $group, string $filter = 'member'): int {
    $optionSets = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) {
            continue;
        }
        if (!cardMatchesGroup($mbr, $group, $filter)) {
            continue;
        }
        $opts = memberDistinctNameOptions($mbr);
        if (!empty($opts)) {
            $optionSets[] = $opts;
        }
    }
    return maxAssignedDistinctMemberNames($optionSets);
}

/**
 * Name identities a Member may count as for "differently named" checks.
 * Multi-name cards ("A & B & C") may be treated as any one component name (#72).
 *
 * @return list<string>
 */
function memberDistinctNameOptions(array $mbr): array {
    $label = trim((string)($mbr['name_en'] ?? $mbr['name'] ?? ''));
    if ($label === '') {
        return [];
    }
    if (function_exists('tcgSplitIdolNames')) {
        return array_values(array_unique(tcgSplitIdolNames($label)));
    }
    $parts = preg_split('/\s*[&＆]\s*/u', $label) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim((string)$part);
        if ($part !== '') {
            $out[$part] = true;
        }
    }
    return array_keys($out) ?: [$label];
}

/**
 * Max number of Stage Members that can simultaneously hold pairwise-distinct
 * name identities, given each Member's option set (from memberDistinctNameOptions).
 *
 * @param list<list<string>> $optionSets
 */
function maxAssignedDistinctMemberNames(array $optionSets): int {
    $n = count($optionSets);
    if ($n === 0) {
        return 0;
    }
    $best = 0;
    $dfs = function (int $i, array $used) use (&$dfs, &$best, $optionSets, $n): void {
        if ($i >= $n) {
            $best = max($best, count($used));
            return;
        }
        // Skip this Member (not chosen among the distinct set).
        $dfs($i + 1, $used);
        foreach ($optionSets[$i] as $name) {
            $name = (string)$name;
            if ($name === '' || isset($used[$name])) {
                continue;
            }
            $used[$name] = true;
            $dfs($i + 1, $used);
            unset($used[$name]);
        }
    };
    $dfs(0, []);
    return $best;
}

function countDistinctCostsOnStage(array $p): int {
    $costs = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        $costs[intval($mbr['cost'] ?? 0)] = true;
    }
    return count($costs);
}

function countDistinctNamesAndCostsOnStage(array $p): int {
    $keys = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        $name = $mbr['name_en'] ?? $mbr['name'] ?? '';
        $keys[$name . '|' . intval($mbr['cost'] ?? 0)] = true;
    }
    return count($keys);
}

function countStageGroupMinCost(array $p, string $group, int $minCost, ?array $state = null, ?string $pid = null): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr || !cardInGroup($mbr, $group)) continue;
        $cost = ($state !== null && $pid !== null)
            ? getEffectiveStageMemberCost($state, $pid, $mbr)
            : intval($mbr['cost'] ?? 0);
        if ($cost >= $minCost) $n++;
    }
    return $n;
}

function countDistinctSubunitsOnStage(array $p, string $requireGroup = ''): int {
    $subs = [];
    $hasRequiredGroup = $requireGroup === '';
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if ($requireGroup !== '' && cardInGroup($mbr, $requireGroup)) {
            $hasRequiredGroup = true;
        }
        foreach (cardEffectiveSubunits($mbr) as $su) {
            if ($su !== '') {
                $subs[$su] = true;
            }
        }
    }
    if ($requireGroup !== '' && !$hasRequiredGroup) return 0;
    return count($subs);
}

function stageHasSubunitMinCost(array $p, string $subunit, int $minCost): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr || !cardMatchesSubunit($mbr, $subunit)) continue;
        if (intval($mbr['cost'] ?? 0) >= $minCost) return true;
    }
    return false;
}

function handHasSubunitCard(array $p, string $subunit): bool {
    foreach ($p['hand'] ?? [] as $c) {
        if (cardMatchesSubunit($c, $subunit)) return true;
    }
    return false;
}

function wrLiveNameContainsNeedle(string $wrName, string $needle): bool {
    return $needle !== '' && str_contains($wrName, $needle);
}

function addWrLiveNameSuperset(array &$p, string $needle): int {
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['card_type'] ?? '') !== 'ライブ') continue;
        $label = $c['name_en'] ?? $c['name'] ?? '';
        if (wrLiveNameContainsNeedle($label, $needle)) {
            $p['hand'][] = $c;
            array_splice($p['waiting_room'], $i, 1);
            return 1;
        }
    }
    return 0;
}

function getEffectiveMemberCost(array $member): int {
    if (array_key_exists('live_cost_override', $member)
        && $member['live_cost_override'] !== null
        && $member['live_cost_override'] !== '') {
        return max(0, intval($member['live_cost_override']));
    }
    return intval($member['cost'] ?? 0) + intval($member['live_cost_bonus'] ?? 0);
}

/**
 * Count other matching-group Live cards in storage.
 * Member bluffs leave storage before Live Start (official 8.3.4 / #145) but zone-count
 * skills such as Hanamusubi must still ignore any leftover non-Live cards.
 */
function countOtherLiveZoneGroup(array $p, string $group, string $excludeId = ''): int {
    $n = 0;
    foreach ($p['live_zone'] ?? [] as $lc) {
        if (!$lc) continue;
        if ($excludeId !== '' && ($lc['instance_id'] ?? '') === $excludeId) continue;
        if (!isLiveTypeCard($lc)) continue;
        if (cardInGroup($lc, $group)) $n++;
    }
    return $n;
}

function countBatonEnteredGroupThisTurn(array $p, string $group, int $turn): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (!cardInGroup($mbr, $group)) continue;
        if (!($mbr['entered_via_baton'] ?? false)) continue;
        if (intval($mbr['entered_turn'] ?? 0) !== $turn) continue;
        $n++;
    }
    return $n;
}

function groupMemberEnteredThisTurn(array $p, string $group, int $turn): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (!cardInGroup($mbr, $group)) continue;
        if (intval($mbr['entered_turn'] ?? 0) === $turn) return true;
    }
    return false;
}

function stageMemberEnteredThisTurn(?array $member, array $state): bool {
    if (!$member) return false;
    return intval($member['entered_turn'] ?? 0) === intval($state['turn'] ?? 1);
}

function stageNamedSlotsMatch(array $p, array $slots): bool {
    foreach ($slots as $slot => $names) {
        $mbr = $p['stage'][$slot] ?? null;
        if (!$mbr || !cardMatchesNames($mbr, $names)) return false;
    }
    return true;
}

function liveZoneCardIsPreplaced(array $card): bool {
    return !empty($card['preplaced_live_zone']);
}

function addLiveFromWrToZone(array &$p, array $cfg, string $preferId = ''): int {
    if (liveZoneCount($p['live_zone'] ?? []) >= 3) return 0;
    $picked = null;
    $rest = [];
    $preferId = trim($preferId);
    foreach ($p['waiting_room'] as $c) {
        $iid = (string)($c['instance_id'] ?? '');
        $match = cardMatchesWrPick($c, $cfg);
        if (!$picked && $match && ($preferId === '' || $iid === $preferId)) {
            $picked = $c;
            continue;
        }
        $rest[] = $c;
    }
    if (!$picked) {
        return 0;
    }
    $slot = liveZoneFirstEmptySlot($p['live_zone'] ?? []);
    if ($slot < 0) {
        return 0;
    }
    $p['waiting_room'] = $rest;
    // PL!N-bp8-030 Stay: placed from the WR into Live storage → Required Hearts −3 gray.
    if (function_exists('bp8OnLiveFromWrToZone')) {
        $picked = bp8OnLiveFromWrToZone($picked);
    }
    $picked['revealed'] = true;
    $picked['preplaced_live_zone'] = true;
    $picked['live_slot'] = $slot;
    $p['live_zone'][] = $picked;
    return 1;
}

/**
 * DIVE! (PL!N-bp4-026-L) — Main Phase: when this Live is added from WR to hand,
 * optionally put a named Live from hand face-up into Live storage (cap −N next set).
 */
function notifyCardsAddedFromWrToHand(array $state, string $pid, array $cards): array {
    if (empty($cards) || !empty($state['pending_prompt'])) {
        return $state;
    }
    if (!in_array($state['phase'] ?? '', ['main_first', 'main_second'], true)
        || ($state['active_player'] ?? '') !== $pid) {
        return $state;
    }
    $p = &$state['players'][$pid];
    if (liveZoneCount($p['live_zone'] ?? []) >= 3) {
        return $state;
    }
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        if (function_exists('mergeCardCatalogFields')) {
            mergeCardCatalogFields($card);
        }
        foreach ($card['abilities'] ?? [] as $abIdx => $ab) {
            if (($ab['trigger'] ?? '') !== 'auto') {
                continue;
            }
            if (($ab['type'] ?? '') !== 'optional_named_live_zone_from_wr_on_hand') {
                continue;
            }
            $liveName = (string)($ab['name'] ?? ($card['name_en'] ?? $card['name'] ?? ''));
            $candidates = [];
            foreach ($p['hand'] as $c) {
                if (($c['card_type'] ?? '') !== 'ライブ') {
                    continue;
                }
                if ($liveName !== '' && !cardMatchesNames($c, [$liveName])) {
                    continue;
                }
                $candidates[] = $c;
            }
            if (empty($candidates)) {
                continue;
            }
            $srcName = $card['name_en'] ?? $card['name'] ?? 'Live';
            $penalty = max(1, intval($ab['cap_penalty'] ?? 1));
            $prompt = [
                'type'          => 'optional_named_live_zone_from_hand',
                'step'          => 'confirm',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $card['instance_id'] ?? '',
                'source_name'   => $srcName,
                'ability_index' => $abIdx,
                'ability'       => $ab,
                'candidates'    => array_map('cardPromptSummary', $candidates),
                'prompt'        => 'Put 1 Live card named "' . $liveName .
                    '" from your hand face-up into Live storage? (Next Live Set place-cap −' .
                    $penalty . ')',
                'choices'       => ['yes', 'no'],
                'choice_labels' => ['Yes', 'No — Skip'],
            ];
            $state['pending_prompt'] = function_exists('enrichSelfActivationPrompt')
                ? enrichSelfActivationPrompt($state, $prompt)
                : $prompt;
            return $state;
        }
    }
    unset($p);
    return $state;
}

/** Place a named Live from hand face-up into Live storage; apply next-set place-cap penalty. */
function placeNamedLiveFromHandFaceUp(
    array $state,
    string $pid,
    string $cardId,
    array $ab
): array {
    $p = &$state['players'][$pid];
    $liveName = (string)($ab['name'] ?? '');
    $idx = null;
    $card = null;
    foreach ($p['hand'] as $i => $c) {
        if (($c['instance_id'] ?? '') !== $cardId) {
            continue;
        }
        if (($c['card_type'] ?? '') !== 'ライブ') {
            throw new Exception('Choose a Live card from your hand');
        }
        if ($liveName !== '' && !cardMatchesNames($c, [$liveName])) {
            throw new Exception('Choose a Live card named "' . $liveName . '"');
        }
        $idx = $i;
        $card = $c;
        break;
    }
    if ($card === null) {
        throw new Exception('Choose a matching Live card from your hand');
    }
    if (liveZoneCount($p['live_zone'] ?? []) >= 3) {
        throw new Exception('Live storage is full');
    }
    $slot = liveZoneFirstEmptySlot($p['live_zone'] ?? []);
    if ($slot < 0) {
        throw new Exception('Live storage is full');
    }
    array_splice($p['hand'], $idx, 1);
    $card['revealed'] = true;
    $card['preplaced_live_zone'] = true;
    $card['live_slot'] = $slot;
    $p['live_zone'][] = $card;
    $penalty = intval($ab['cap_penalty'] ?? $ab['next_live_set_cap_penalty'] ?? 0);
    if ($penalty > 0) {
        $p['live_set_cap_penalty'] = intval($p['live_set_cap_penalty'] ?? 0) + $penalty;
    }
    $srcName = $card['name_en'] ?? $card['name'] ?? 'Live';
    $state = addLog(
        $state,
        $state['players'][$pid]['name'] .
        " — [$srcName] placed face-up into Live storage" .
        ($penalty > 0 ? " (next Live Set place-cap −$penalty)" : '') . '.'
    );
    return notifyLiveCardPlacedFaceUp($state, $pid, $card);
}

/**
 * When a Live is placed face-up in storage — DIVE! grants +Blade to 1 group Member.
 */
function notifyLiveCardPlacedFaceUp(array $state, string $pid, array $card): array {
    if (!empty($state['pending_prompt'])) {
        return $state;
    }
    if (function_exists('mergeCardCatalogFields')) {
        mergeCardCatalogFields($card);
    }
    foreach ($card['abilities'] ?? [] as $abIdx => $ab) {
        if (($ab['trigger'] ?? '') !== 'auto') {
            continue;
        }
        if (($ab['type'] ?? '') !== 'member_blade_on_live_zone_faceup') {
            continue;
        }
        $group = (string)($ab['group'] ?? 'Nijigasaki');
        $amount = intval($ab['amount'] ?? 2);
        $members = [];
        foreach ($state['players'][$pid]['stage'] as $slot => $mbr) {
            if (!$mbr) {
                continue;
            }
            if ($group !== '' && !cardInGroup($mbr, $group)) {
                continue;
            }
            $members[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
        $srcName = $card['name_en'] ?? $card['name'] ?? 'Live';
        if (empty($members)) {
            return addLog($state, $state['players'][$pid]['name'] .
                " — [$srcName] no $group Members on Stage for Blade.");
        }
        // Always open the pick, even with one candidate (player input / immersion).
        $state['pending_prompt'] = [
            'type'          => 'pick_group_member_blade_faceup',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $card['instance_id'] ?? '',
            'source_name'   => $srcName,
            'ability'       => $ab,
            'ability_index' => $abIdx,
            'candidates'    => $members,
            'blade_amount'  => $amount,
            'group'         => $group,
            'prompt'        => "Choose 1 $group Member to gain +$amount Blade until Live ends.",
        ];
        return $state;
    }
    return $state;
}

/** Hime PL!HS-bp2-018 — WR Live stays face-up; next LIVE Set place-cap −N. */
function applyPayEnergyAddLiveZoneFromWr(
    array $state,
    string $pid,
    array $member,
    string $slot,
    int $abilityIdx,
    array $ab,
    string $preferId = ''
): array {
    $p = &$state['players'][$pid];
    $cfg = [
        'group' => $ab['group'] ?? '',
        'filter' => $ab['filter'] ?? 'live',
    ];
    if (isset($ab['max_live_score'])) {
        $cfg['max_live_score'] = intval($ab['max_live_score']);
    }
    $beforeIds = array_column($p['live_zone'] ?? [], 'instance_id');
    $added = addLiveFromWrToZone($p, $cfg, $preferId);
    if ($added < 1) {
        throw new Exception('No matching Live card in Waiting Room or Live storage is full');
    }
    $penalty = intval($ab['next_live_set_cap_penalty'] ?? 0);
    if ($penalty > 0) {
        $p['live_set_cap_penalty'] = intval($p['live_set_cap_penalty'] ?? 0) + $penalty;
    }
    if (!empty($ab['once_per_turn'])) {
        markAbilityUsed($member, $abilityIdx);
    }
    $p['stage'][$slot] = $member;
    $cost = intval($ab['cost'] ?? 0);
    $state = addLog(
        $state,
        $state['players'][$pid]['name'] .
        ' — [' . ($member['name_en'] ?? $member['name']) . "] paid $cost Energy; placed Live card from Waiting Room into storage face-up."
    );
    $placed = null;
    $preferId = trim($preferId);
    foreach ($p['live_zone'] ?? [] as $lc) {
        $iid = (string)($lc['instance_id'] ?? '');
        if ($preferId !== '' && $iid === $preferId) {
            $placed = $lc;
            break;
        }
        if ($iid !== '' && !in_array($iid, $beforeIds, true)) {
            $placed = $lc;
        }
    }
    if ($placed) {
        $state = notifyLiveCardPlacedFaceUp($state, $pid, $placed);
    }
    return $state;
}

function findActivatedAbilitySource(array &$p, string $instanceId): ?array {
    foreach ($p['stage'] as $slot => $m) {
        if ($m && ($m['instance_id'] ?? '') === $instanceId) {
            return ['card' => $m, 'slot' => $slot, 'zone' => 'stage'];
        }
    }
    foreach ($p['hand'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId) {
            return ['card' => $c, 'hand_index' => $i, 'zone' => 'hand'];
        }
    }
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId) {
            return ['card' => $c, 'wr_index' => $i, 'zone' => 'waiting_room'];
        }
    }
    return null;
}

function countLiveZoneGroup(array $liveZone, string $group): int {
    return count(array_filter(
        $liveZone,
        fn($c) => $c && isLiveTypeCard($c) && cardInGroup($c, $group)
    ));
}

function countBothStagesMembers(array $state): int {
    $n = 0;
    foreach (['p1', 'p2'] as $id) {
        foreach ($state['players'][$id]['stage'] as $m) {
            if ($m) $n++;
        }
    }
    return $n;
}

function countStageHearts(array $p): int {
    $n = 0;
    foreach ($p['stage'] as $m) {
        if (!$m) continue;
        foreach ($m['hearts'] ?? [] as $hg) {
            $n += intval($hg['count'] ?? 1);
        }
        $n += memberBonusHeartCount($m);
    }
    return $n;
}

function totalStageBlade(array $p): int {
    $n = 0;
    foreach ($p['stage'] as $m) {
        if ($m && ($m['active'] ?? true)) {
            $n += intval($m['blade'] ?? 0);
        }
    }
    return $n;
}

function memberBladeBonusStageCandidates(array $state, string $pid, array $effect): array {
    $group = $effect['group'] ?? '';
    $excludeId = (string)($effect['exclude_source_id'] ?? '');
    $slotFilter = $effect['slot'] ?? '';
    $candidates = [];
    foreach ($state['players'][$pid]['stage'] ?? [] as $slot => $mbr) {
        if (!$mbr) {
            continue;
        }
        if ($group !== '' && !cardInGroup($mbr, $group)) {
            continue;
        }
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) {
            continue;
        }
        if ($slotFilter !== '' && $slot !== $slotFilter) {
            continue;
        }
        $candidates[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $candidates;
}

function applyMemberBladeBonusToSlots(array &$state, string $pid, array $effect, array $slots): int {
    $amount = intval($effect['amount'] ?? 0);
    $group = $effect['group'] ?? '';
    $excludeId = (string)($effect['exclude_source_id'] ?? '');
    $applied = 0;
    $seen = [];
    foreach ($slots as $slot) {
        $slot = (string)$slot;
        if ($slot === '' || isset($seen[$slot])) {
            continue;
        }
        $seen[$slot] = true;
        $mbr = &$state['players'][$pid]['stage'][$slot];
        if (!$mbr) {
            unset($mbr);
            continue;
        }
        if ($group !== '' && !cardInGroup($mbr, $group)) {
            unset($mbr);
            continue;
        }
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) {
            unset($mbr);
            continue;
        }
        $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $amount;
        if (!empty($effect['hearts'])) {
            addBonusHeartsToMember($mbr, $effect['hearts'], 1);
        }
        $applied++;
        unset($mbr);
    }
    return $applied;
}

function applyMemberBladeBonus(array &$state, string $pid, array $effect): int {
    $amount = intval($effect['amount'] ?? 0);
    $max = intval($effect['max_members'] ?? 1);
    $group = $effect['group'] ?? '';
    $excludeId = $effect['exclude_source_id'] ?? '';
    $slotFilter = $effect['slot'] ?? '';
    $applied = 0;
    foreach ($state['players'][$pid]['stage'] as $slot => &$mbr) {
        if (!$mbr || $applied >= $max) continue;
        if ($group !== '' && !cardInGroup($mbr, $group)) continue;
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) continue;
        if ($slotFilter !== '' && $slot !== $slotFilter) continue;
        $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $amount;
        if (!empty($effect['hearts'])) {
            addBonusHeartsToMember($mbr, $effect['hearts'], 1);
        }
        $applied++;
    }
    unset($mbr);
    return $applied;
}

/**
 * Apply member_blade_bonus, or open a Stage pick when the player must choose targets.
 * Sets $applied to the number granted, or null when a pick prompt was opened.
 */
function applyOrPromptMemberBladeBonus(
    array $state,
    string $pid,
    array $effect,
    array $meta = [],
    ?int &$applied = null
): array {
    $max = max(0, intval($effect['max_members'] ?? 1));
    if ($max <= 0) {
        $applied = 0;
        return $state;
    }
    $candidates = memberBladeBonusStageCandidates($state, $pid, $effect);
    if (empty($candidates)) {
        $applied = 0;
        return $state;
    }
    // Enough (or fewer) eligible Members than the grant count — no choice needed.
    if (count($candidates) <= $max) {
        $applied = applyMemberBladeBonus($state, $pid, $effect);
        return $state;
    }
    $amt = intval($effect['amount'] ?? 0);
    $srcName = $meta['source_name'] ?? 'Card';
    $promptText = $max === 1
        ? "Choose 1 Stage Member to gain +{$amt} Blade until this Live ends."
        : "Choose {$max} Stage Members to gain +{$amt} Blade until this Live ends.";
    // Overwrite any prompt being resolved (e.g. optional_discard_prompt → then pick).
    $state['pending_prompt'] = array_merge([
        'type'         => 'pick_member_blade_bonus',
        'owner'        => $pid,
        'responder'    => $pid,
        'source_name'  => $srcName,
        'candidates'   => $candidates,
        'pick_count'   => $max,
        'blade_amount' => $amt,
        'prompt'       => $promptText,
        'ability'      => $effect,
    ], $meta);
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    $applied = null;
    return $state;
}

function resolvePickMemberBladeBonusPrompt(
    array $state,
    string $owner,
    array $prompt,
    string $choice,
    array $data
): ?array {
    if (($prompt['type'] ?? '') !== 'pick_member_blade_bonus') {
        return null;
    }
    $effect = $prompt['ability'] ?? [];
    $max = max(1, intval($prompt['pick_count'] ?? ($effect['max_members'] ?? 1)));
    $slots = [];
    if (!empty($data['slots']) && is_array($data['slots'])) {
        $slots = array_values(array_filter(array_map('strval', $data['slots'])));
    } elseif (($data['slot'] ?? '') !== '') {
        $slots = [(string)$data['slot']];
    } elseif ($choice !== '' && $choice !== 'skip' && $choice !== 'cancel') {
        $slots = [$choice];
    }
    if (count($slots) !== $max) {
        throw new Exception($max === 1
            ? 'Choose a Member on Stage'
            : "Choose exactly {$max} Members on Stage");
    }
    $allowed = [];
    foreach ($prompt['candidates'] ?? [] as $c) {
        if (!empty($c['slot'])) {
            $allowed[(string)$c['slot']] = true;
        }
    }
    foreach ($slots as $slot) {
        if (!isset($allowed[$slot])) {
            throw new Exception('Invalid Stage Member');
        }
    }
    $n = applyMemberBladeBonusToSlots($state, $owner, $effect, $slots);
    $amt = intval($prompt['blade_amount'] ?? ($effect['amount'] ?? 0));
    $state = addLog($state, $state['players'][$owner]['name'] .
        ' — [' . ($prompt['source_name'] ?? 'Card') . "] $n Member(s) gained +{$amt} Blade until Live ends.");
    unset($state['pending_prompt']);
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    return finishAfterBranchChoicePrompt($state, $prompt);
}

function applyCenterGroupBladeBonus(array &$state, string $pid, string $group, int $amount): bool {
    $mbr = $state['players'][$pid]['stage']['center'] ?? null;
    if (!$mbr || !cardInGroup($mbr, $group)) return false;
    $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $amount;
    $state['players'][$pid]['stage']['center'] = $mbr;
    return true;
}

function applyOtherMemberHeartBonus(array &$state, string $pid, string $excludeId, string $color, int $max = 1): int {
    $applied = 0;
    foreach ($state['players'][$pid]['stage'] as &$mbr) {
        if (!$mbr || ($mbr['instance_id'] ?? '') === $excludeId) continue;
        if (!isset($mbr['bonus_hearts'])) $mbr['bonus_hearts'] = [];
        $mbr['bonus_hearts'][] = $color;
        $applied++;
        if ($applied >= $max) break;
    }
    unset($mbr);
    return $applied;
}

function stageAllMembersInGroup(array $p, string $group): bool {
    $found = false;
    foreach ($p['stage'] as $m) {
        if (!$m) continue;
        $found = true;
        if (!cardInGroup($m, $group)) return false;
    }
    return $found;
}

function stageAllMembersInSubunit(array $p, string $subunit): bool {
    $found = false;
    foreach ($p['stage'] as $m) {
        if (!$m) continue;
        $found = true;
        if (!cardMatchesSubunit($m, $subunit)) return false;
    }
    return $found;
}

function cardMatchesRevealFilter(array $card, array $cfg): bool {
    $filter = $cfg['filter'] ?? '';
    if ($filter === 'live') {
        return ($card['card_type'] ?? '') === 'ライブ';
    }
    if ($filter === 'member') {
        return ($card['card_type'] ?? '') === 'メンバー'
            && intval($card['cost'] ?? 0) >= intval($cfg['min_cost'] ?? 0);
    }
    return cardMatchesGroup($card, '', $filter);
}

function revealFromDeckUntil(array &$p, array $cfg, ?array &$state = null, ?string $pid = null): ?array {
    $revealed = [];
    $found = null;
    while (true) {
        if (empty($p['main_deck'])) {
            if ($state === null || $pid === null || refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        if (empty($p['main_deck'])) {
            break;
        }
        $c = array_shift($p['main_deck']);
        $revealed[] = $c;
        if (cardMatchesRevealFilter($c, $cfg)) {
            $found = $c;
            break;
        }
    }
    foreach ($revealed as $c) {
        if ($found && ($c['instance_id'] ?? '') === ($found['instance_id'] ?? '')) {
            $p['hand'][] = $c;
        } else {
            $p['waiting_room'][] = $c;
        }
    }
    $p['_deck_until_revealed'] = $revealed;
    return $found;
}

function getSuccessLiveCenterBladeBonus(array $state, string $pid, array $member, string $slot): int {
    if ($slot !== 'center') return 0;
    $bonus = 0;
    foreach ($state['players'][$pid]['success_lives'] ?? [] as $sl) {
        foreach ($sl['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') continue;
            if (($ab['type'] ?? '') === 'center_group_blade_while_in_success') {
                if (cardInGroup($member, ($ab['group'] ?? 'μ\'s'))) {
                    $bonus += intval($ab['amount'] ?? 1);
                }
            }
        }
    }
    return $bonus;
}

function grantHeartToFirstGroupMember(array &$state, string $pid, string $group, string $color): bool {
    foreach ($state['players'][$pid]['stage'] as &$mbr) {
        if ($mbr && cardInGroup($mbr, $group)) {
            if (!isset($mbr['bonus_hearts'])) $mbr['bonus_hearts'] = [];
            $mbr['bonus_hearts'][] = $color;
            unset($mbr);
            return true;
        }
    }
    unset($mbr);
    return false;
}

function sumStageMemberCost(array $p, ?array $state = null, ?string $pid = null): int {
    $n = 0;
    foreach ($p['stage'] as $m) {
        if (!$m) continue;
        if ($state !== null && $pid !== null) {
            $n += getEffectiveStageMemberCost($state, $pid, $m);
        } else {
            $n += intval($m['cost'] ?? 0);
        }
    }
    return $n;
}

/**
 * Non-stacking +score from a Success Live whose Always text adds score while
 * the Stage holds exactly N members of one group (Arashi no Naka no Koi Dakara).
 * That +1 is part of the card's score in Success Live for "sum of scores" checks.
 */
function successZoneExactStageScoreBonus(array $p): int {
    foreach ($p['success_lives'] ?? [] as $c) {
        if (!$c || !is_array($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        foreach ($c['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') {
                continue;
            }
            if (($ab['type'] ?? '') !== 'live_score_if_exactly_group_members_on_stage') {
                continue;
            }
            $whileIn = $ab['while_in'] ?? ['live_zone', 'success_lives'];
            if (!in_array('success_lives', $whileIn, true)) {
                continue;
            }
            $onStage = array_values(array_filter($p['stage'] ?? [], static fn($m) => !empty($m)));
            $group = (string) ($ab['group'] ?? '');
            $ok = count($onStage) === intval($ab['exact_count'] ?? 2);
            foreach ($onStage as $m) {
                if (!cardInGroup($m, $group)) {
                    $ok = false;
                }
            }
            if ($ok) {
                return intval($ab['amount'] ?? 1);
            }
        }
    }
    return 0;
}

function sumSuccessLiveScores(array $p, ?array $state = null, ?string $pid = null): int {
    $sum = 0;
    foreach ($p['success_lives'] ?? [] as $c) {
        if (!$c || !is_array($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        $score = intval($c['score'] ?? 0);
        if ($state !== null && $pid !== null) {
            foreach ($c['abilities'] ?? [] as $ab) {
                if (($ab['trigger'] ?? '') !== 'continuous') continue;
                if (($ab['type'] ?? '') === 'success_self_score_bonus') {
                    $hasGroup = false;
                    foreach ($state['players'][$pid]['stage'] as $m) {
                        if ($m && cardInGroup($m, ($ab['group'] ?? 'μ\'s'))) {
                            $hasGroup = true;
                            break;
                        }
                    }
                    if ($hasGroup) $score += intval($ab['amount'] ?? 0);
                }
            }
        }
        $sum += $score;
    }
    // PL!-bp8-013 Umi: card effects reading this total see +2 while the zone has a card.
    return $sum + successZoneExactStageScoreBonus($p) + bp8SuccessSumBonus($p);
}

function liveZoneHasPlainLive(array $liveZone): bool {
    foreach ($liveZone as $c) {
        if (!$c || ($c['card_type'] ?? '') !== 'ライブ') continue;
        $hasLiveStart = false;
        $hasLiveSuccess = false;
        foreach ($c['abilities'] ?? [] as $ab) {
            $t = $ab['trigger'] ?? '';
            if ($t === 'live_start' || $t === 'on_enter_or_live_start') $hasLiveStart = true;
            if ($t === 'live_success') $hasLiveSuccess = true;
        }
        if (!$hasLiveStart && !$hasLiveSuccess) return true;
    }
    return false;
}

function appendContinuousHeartsFromSpec(array &$hearts, array $spec): void {
    foreach ($spec as $h) {
        for ($i = 0; $i < intval($h['count'] ?? 1); $i++) {
            $hearts[] = normalizeHeartColor((string)($h['color'] ?? 'any'));
        }
    }
}

/** Per-member continuous hearts for Performance (UI animation + pool). */
function collectContinuousPerformanceHeartGrants(array $state, string $pid): array {
    $grants = [];
    // Waiting rooms (friend code) have p2=null until join — never warn into JSON bodies.
    if (empty($state['players'][$pid]) || !is_array($state['players'][$pid])) {
        return [];
    }
    $stage = $state['players'][$pid]['stage'] ?? [];
    if (!is_array($stage)) {
        return [];
    }
    foreach ($stage as $slot => $member) {
        if (!$member) {
            continue;
        }
        $memberHearts = [];
        foreach ($member['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') {
                continue;
            }
            if (($ab['type'] ?? '') === 'hearts_if_plain_live_in_zone') {
                if (liveZoneHasPlainLive($state['players'][$pid]['live_zone'])) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'hearts_if_combined_energy') {
                if (countCombinedEnergy($state) >= intval($ab['min_total'] ?? 15)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'hearts_if_live_zone_six_colors') {
                $required = $ab['colors'] ?? ['pink', 'red', 'yellow', 'green', 'blue', 'purple'];
                $found = [];
                foreach ($state['players'][$pid]['live_zone'] ?? [] as $lc) {
                    if (!$lc || ($lc['card_type'] ?? '') !== 'ライブ') {
                        continue;
                    }
                    foreach ($lc['required_hearts'] ?? $lc['hearts'] ?? [] as $h) {
                        $found[$h['color'] ?? ''] = true;
                    }
                }
                $ok = true;
                foreach ($required as $col) {
                    if (empty($found[$col])) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'hearts_if_center_highest_cost') {
                if (centerMemberHasHighestCost($state['players'][$pid], $member, $slot, $state, $pid)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'hearts_if_min_energy') {
                if (countEnergyInZone($state['players'][$pid]) >= intval($ab['min_energy'] ?? 10)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'hearts_if_more_energy_than_opp') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (countEnergyInZone($state['players'][$pid])
                    > countEnergyInZone($state['players'][$opp])) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts'] ?? []);
                }
            }
            if (($ab['type'] ?? '') === 'blade_if_either_stage_cost_min' && !empty($ab['hearts'])) {
                $minCost = intval($ab['min_cost'] ?? 13);
                $ok = !empty($ab['self_only'])
                    ? stageHasMemberMinCost($state['players'][$pid], $minCost)
                    : eitherStageHasMemberMinCost($state, $minCost);
                if ($ok) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts']);
                }
            }
            if (($ab['type'] ?? '') === 'heart_per_opp_wait') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                $color = $ab['color'] ?? 'any';
                $n = countOppWaitMembers($state, $opp) * intval($ab['amount'] ?? 1);
                for ($i = 0; $i < $n; $i++) {
                    $memberHearts[] = $color;
                }
            }
            if (($ab['type'] ?? '') === 'heart_if_opp_wait_min') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (countOppWaitMembers($state, $opp) >= intval($ab['min_count'] ?? 2)) {
                    $color = normalizeHeartColor((string)($ab['color'] ?? 'any'));
                    for ($i = 0; $i < intval($ab['count'] ?? 1); $i++) {
                        $memberHearts[] = $color;
                    }
                }
            }
            $memberHearts = plMuseGapApplyContinuousHearts($state, $pid, $member, $ab, $memberHearts);
            if (function_exists('prVol9ApplyContinuousHearts')) {
                $memberHearts = prVol9ApplyContinuousHearts($state, $pid, $member, $ab, $memberHearts);
            }
            $memberHearts = spBp2ApplyContinuousHearts($state, $pid, $member, $ab, $memberHearts);
            $memberHearts = bp7ApplyContinuousHearts($state, $pid, $member, (string)$slot, $ab, $memberHearts);
            $memberHearts = bp8ApplyContinuousHearts($state, $pid, $member, (string)$slot, $ab, $memberHearts);
            if (($ab['type'] ?? '') === 'blade_if_exact_stage_members' && !empty($ab['hearts'])) {
                if (countStageMembers($state['players'][$pid]) === intval($ab['count'] ?? 2)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts']);
                }
            }
            if (($ab['type'] ?? '') === 'blade_bonus_if_combined_stage_members' && !empty($ab['hearts'])) {
                if (plSpSd2CountCombinedStageMembers($state) >= intval($ab['min_count'] ?? 6)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts']);
                }
            }
            if (($ab['type'] ?? '') === 'blade_if_live_zone_group_live' && !empty($ab['hearts'])) {
                $grp = $ab['group'] ?? 'Nijigasaki';
                if (nijiCountLiveZoneCards($state['players'][$pid]) >= intval($ab['min_count'] ?? 3)
                    && nijiLiveZoneHasGroupLive($state['players'][$pid], $grp)) {
                    appendContinuousHeartsFromSpec($memberHearts, $ab['hearts']);
                }
            }
        }
        // Full-member scanners — must run once per Member, not once per ability
        // (Tomari BP5 etc. have 3 continuous_hearts_in_slot lines; #89 tripled hearts).
        $memberHearts = spBp5ApplyContinuousHearts($state, $pid, $member, (string)$slot, $memberHearts);
        $memberHearts = batch99ApplyContinuousHearts($state, $pid, $member, (string)$slot, $memberHearts);
        // PL!N-bp8-005 Ai: Red heart aura on Nijigasaki allies and on every opposing Member.
        $memberHearts = bp8ApplyHeartAuras($state, $pid, $member, $memberHearts);
        foreach (hsPb1ApplyContinuousPurpleHeart($member, $state, $pid) as $color) {
            $memberHearts[] = normalizeHeartColor((string)$color);
        }
        // PL!N-bp8-026 Solitude Rain: Always hearts on this Member also become the recolor (#365).
        if (!empty($member['bp8_heart_recolor']) && is_array($member['bp8_heart_recolor'])) {
            foreach ($memberHearts as $hi => $c) {
                $c = normalizeHeartColor((string)$c);
                if (isset($member['bp8_heart_recolor'][$c])) {
                    $memberHearts[$hi] = normalizeHeartColor((string)$member['bp8_heart_recolor'][$c]);
                }
            }
        }
        if (empty($memberHearts)) {
            continue;
        }
        $grants[] = [
            'instance_id' => $member['instance_id'] ?? '',
            'slot'        => (string)$slot,
            'who'         => stageMemberWhoLabel($member, (string)$slot),
            'hearts'      => $memberHearts,
        ];
    }
    return $grants;
}

/**
 * Printed + bonus + [Always] hearts of one color on a Stage Member.
 * Live Start checks (CHASE!) must match the Performance HUD, not printed hearts only.
 */
/** Printed hearts, member bonus hearts, and Always hearts on this Member. */
function stageMemberTotalHeartCount(array $state, string $pid, array $member, string $slot): int {
    $n = count(memberPerformanceHeartsFlat($member));
    $iid = (string)($member['instance_id'] ?? '');
    foreach (collectContinuousPerformanceHeartGrants($state, $pid) as $grant) {
        if ($iid !== '' && (string)($grant['instance_id'] ?? '') !== $iid) {
            continue;
        }
        if ($iid === '' && (string)($grant['slot'] ?? '') !== (string)$slot) {
            continue;
        }
        $n += count($grant['hearts'] ?? []);
    }
    return $n;
}

function stageMemberHeartColorCount(array $state, string $pid, array $member, string $slot, string $color): int {
    $color = normalizeHeartColor($color);
    $n = 0;
    foreach (memberPerformanceHeartsFlat($member) as $c) {
        if (normalizeHeartColor((string)$c) === $color) {
            $n++;
        }
    }
    $iid = (string)($member['instance_id'] ?? '');
    foreach (collectContinuousPerformanceHeartGrants($state, $pid) as $grant) {
        if ($iid !== '' && (string)($grant['instance_id'] ?? '') !== $iid) {
            continue;
        }
        if ($iid === '' && (string)($grant['slot'] ?? '') !== (string)$slot) {
            continue;
        }
        foreach ($grant['hearts'] ?? [] as $c) {
            if (normalizeHeartColor((string)$c) === $color) {
                $n++;
            }
        }
    }
    return $n;
}

function aggregateFlatHeartColors(array $hearts): array {
    $map = [];
    foreach ($hearts as $color) {
        $key = normalizeHeartColor((string)($color ?? 'any'));
        $map[$key] = ($map[$key] ?? 0) + 1;
    }
    ksort($map);
    $out = [];
    foreach ($map as $color => $count) {
        $out[] = ['color' => $color, 'count' => $count];
    }
    return $out;
}

function getContinuousPerformanceHearts(array $state, string $pid): array {
    $hearts = [];
    foreach (collectContinuousPerformanceHeartGrants($state, $pid) as $grant) {
        $hearts = array_merge($hearts, $grant['hearts']);
    }
    return $hearts;
}

// ─────────────────────────────────────────────
// [Live Success] abilities (after a successful Performance)
// ─────────────────────────────────────────────

function liveSuccessResolvedKey(string $scope, string $pid, string $instanceId, int $abilityIndex): string {
    return $scope . ':' . $pid . ':' . $instanceId . ':' . $abilityIndex;
}

function isLiveSuccessAbilityResolved(
    array $state,
    string $scope,
    string $pid,
    string $instanceId,
    int $abilityIndex
): bool {
    $key = liveSuccessResolvedKey($scope, $pid, $instanceId, $abilityIndex);
    return !empty(($state['live_success_resolved'] ?? [])[$key]);
}

function markLiveSuccessAbilityResolved(
    array $state,
    string $scope,
    string $pid,
    string $instanceId,
    int $abilityIndex
): array {
    if ($instanceId === '') {
        return $state;
    }
    $key = liveSuccessResolvedKey($scope, $pid, $instanceId, $abilityIndex);
    $resolved = $state['live_success_resolved'] ?? [];
    $resolved[$key] = true;
    $state['live_success_resolved'] = $resolved;
    return $state;
}

function clearLiveSuccessResumeState(array $state, ?string $pid = null): array {
    unset($state['_live_success_ctx'], $state['_live_success_resume'], $state['live_success_resolved']);
    if ($pid !== null && isset($state['live_success_spbp2_done'][$pid])) {
        unset($state['live_success_spbp2_done'][$pid]);
        if (empty($state['live_success_spbp2_done'])) {
            unset($state['live_success_spbp2_done']);
        }
    }
    return $state;
}

/**
 * Rebuild success Live cards from the resume context (zone order preserved by ids).
 *
 * @return list<array>
 */
function liveSuccessCardsFromCtx(array $state, array $ctx): array {
    $pid = (string)($ctx['pid'] ?? '');
    $ids = array_values($ctx['success_ids'] ?? []);
    if ($pid === '' || empty($ids)) {
        return [];
    }
    $byId = [];
    foreach ($state['players'][$pid]['live_zone'] ?? [] as $c) {
        if (!$c) {
            continue;
        }
        $iid = (string)($c['instance_id'] ?? '');
        if ($iid !== '') {
            $byId[$iid] = $c;
        }
    }
    $out = [];
    foreach ($ids as $id) {
        $id = (string)$id;
        if ($id === '' || !isset($byId[$id])) {
            continue;
        }
        $card = $byId[$id];
        mergeCardCatalogFields($card);
        $out[] = $card;
    }
    return $out;
}

/**
 * Live / Stage sources that still have unresolved [Live Success] work.
 *
 * @param list<array> $successCards
 * @return list<array> prompt candidate summaries with zone (+ slot for Members)
 */
function collectLiveSuccessOrderSources(array $state, string $pid, array $successCards): array {
    $sources = [];
    foreach ($successCards as $lc) {
        if (!$lc) {
            continue;
        }
        mergeCardCatalogFields($lc);
        $iid = (string)($lc['instance_id'] ?? '');
        if ($iid === '') {
            continue;
        }
        $pending = false;
        foreach ($lc['granted_live_success_effects'] ?? [] as $gIdx => $eff) {
            if (($eff['type'] ?? '') !== 'draw_cards') {
                continue;
            }
            if (!isLiveSuccessAbilityResolved($state, 'granted', $pid, $iid, intval($gIdx))) {
                $pending = true;
                break;
            }
        }
        if (!$pending) {
            foreach ($lc['abilities'] ?? [] as $abIdx => $ab) {
                if (($ab['trigger'] ?? '') !== 'live_success') {
                    continue;
                }
                if (!isLiveSuccessAbilityResolved($state, 'live', $pid, $iid, intval($abIdx))) {
                    $pending = true;
                    break;
                }
            }
        }
        if ($pending) {
            $sources[] = array_merge(cardPromptSummary($lc), ['zone' => 'live']);
        }
    }
    foreach (['left', 'center', 'right'] as $slot) {
        $member = $state['players'][$pid]['stage'][$slot] ?? null;
        if (!$member) {
            continue;
        }
        mergeCardCatalogFields($member);
        $iid = (string)($member['instance_id'] ?? '');
        if ($iid === '') {
            continue;
        }
        $abilities = spBp2MemberLiveSuccessAbilities($member);
        if (empty($abilities)) {
            continue;
        }
        $pending = false;
        foreach ($abilities as $abIdx => $ab) {
            if (!isLiveSuccessAbilityResolved($state, 'member', $pid, $iid, intval($abIdx))) {
                $pending = true;
                break;
            }
        }
        if ($pending) {
            $sources[] = array_merge(cardPromptSummary($member), [
                'zone' => 'stage',
                'slot' => $slot,
            ]);
        }
    }
    return $sources;
}

/**
 * After a Live Success prompt resolves, continue remaining Live / Stage Member
 * [Live Success] abilities for the same Performance (#71).
 */
function resumeLiveSuccessEffectPhase(array $state): array {
    $ctx = $state['_live_success_ctx'] ?? null;
    if (!is_array($ctx) || ($ctx['pid'] ?? '') === '') {
        return clearLiveSuccessResumeState($state);
    }
    $pid = (string)$ctx['pid'];
    $successCards = liveSuccessCardsFromCtx($state, $ctx);
    $yellCards = $state['players'][$pid]['_pending_yell_wr'] ?? [];
    return resolveLiveSuccessAbilitiesBody(
        $state,
        $pid,
        $successCards,
        intval($ctx['excess_hearts'] ?? 0),
        is_array($ctx['excess_colors'] ?? null) ? $ctx['excess_colors'] : [],
        is_array($yellCards) ? $yellCards : []
    );
}

function resolveLiveSuccessAbilities(
    array $state,
    string $pid,
    array $successCards,
    int $excessHearts,
    array $excessColors = [],
    array $yellCards = []
): array {
    // Fresh Performance entry — drop any leftover resume markers.
    $state = clearLiveSuccessResumeState($state, $pid);
    $successIds = [];
    foreach ($successCards as $lc) {
        if (!$lc) {
            continue;
        }
        mergeCardCatalogFields($lc);
        $iid = (string)($lc['instance_id'] ?? '');
        if ($iid !== '') {
            $successIds[] = $iid;
        }
    }
    $state['_live_success_ctx'] = [
        'pid'            => $pid,
        'success_ids'    => $successIds,
        'excess_hearts'  => $excessHearts,
        'excess_colors'  => $excessColors,
    ];
    return resolveLiveSuccessAbilitiesBody(
        $state,
        $pid,
        $successCards,
        $excessHearts,
        $excessColors,
        $yellCards
    );
}

/**
 * Resolve one Live Success source (Live card or Stage Member) until done or a prompt opens.
 *
 * @return array{0: array, 1: bool} [state, paused_on_prompt]
 */
function resolveLiveSuccessSourceAbilities(
    array $state,
    string $pid,
    array $source,
    string $zone,
    int $excessHearts,
    array $excessColors,
    array $yellCards
): array {
    mergeCardCatalogFields($source);
    $iid = (string)($source['instance_id'] ?? '');
    if ($iid === '') {
        return [$state, false];
    }
    if ($zone === 'live') {
        foreach ($source['granted_live_success_effects'] ?? [] as $gIdx => $eff) {
            if (($eff['type'] ?? '') !== 'draw_cards') {
                continue;
            }
            if (isLiveSuccessAbilityResolved($state, 'granted', $pid, $iid, intval($gIdx))) {
                continue;
            }
            $state = markLiveSuccessAbilityResolved($state, 'granted', $pid, $iid, intval($gIdx));
            $drawn = drawCardsForPlayer($state, $pid, intval($eff['draw'] ?? 1));
            if ($drawn > 0) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . ($source['name_en'] ?? $source['name'] ?? 'Live') .
                    "] drew $drawn (granted Live Success).");
            }
            if (!empty($state['pending_prompt'])) {
                return [$state, true];
            }
        }
        $pendingAbs = [];
        foreach ($source['abilities'] ?? [] as $abIdx => $ab) {
            if (($ab['trigger'] ?? '') !== 'live_success') {
                continue;
            }
            if (isLiveSuccessAbilityResolved($state, 'live', $pid, $iid, intval($abIdx))) {
                continue;
            }
            $pendingAbs[] = [intval($abIdx), $ab];
        }
        if (empty($pendingAbs)) {
            return [$state, false];
        }
        $state = logAbilityChain($state, $pid, $source, 'live_success');
        foreach ($pendingAbs as [$abIdx, $ab]) {
            $state = markLiveSuccessAbilityResolved($state, 'live', $pid, $iid, $abIdx);
            $ctx = [
                'excess_hearts'       => $excessHearts,
                'excess_heart_colors' => $excessColors,
                'phase'               => 'live_success',
                'yell_cards'          => $yellCards,
                'ability_index'       => $abIdx,
            ];
            $opp = ($pid === 'p1') ? 'p2' : 'p1';
            if (liveSuccessAbilityDependsOnOpponentLiveOutcome($ab)
                && !opponentLiveAttemptResolvedThisPerformance($state, $opp)
            ) {
                $state = queueDeferredLiveSuccessAbility($state, $pid, $source, $ab, $ctx);
                continue;
            }
            $state = resolveAbilityEffect($state, $pid, $source, $ab, $ctx);
            if (!empty($state['pending_prompt'])) {
                return [$state, true];
            }
        }
        return [$state, false];
    }

    $abilities = spBp2MemberLiveSuccessAbilities($source);
    $pendingAbs = [];
    foreach ($abilities as $abIdx => $ab) {
        if (isLiveSuccessAbilityResolved($state, 'member', $pid, $iid, intval($abIdx))) {
            continue;
        }
        $pendingAbs[] = [intval($abIdx), $ab];
    }
    if (empty($pendingAbs)) {
        return [$state, false];
    }
    $state = logAbilityChain($state, $pid, $source, 'live_success');
    foreach ($pendingAbs as [$abIdx, $ab]) {
        $state = markLiveSuccessAbilityResolved($state, 'member', $pid, $iid, $abIdx);
        $ctx = [
            'excess_hearts'       => $excessHearts,
            'excess_heart_colors' => $excessColors,
            'phase'               => 'live_success',
            'yell_cards'          => $yellCards,
            'ability_index'       => $abIdx,
        ];
        $opp = ($pid === 'p1') ? 'p2' : 'p1';
        if (liveSuccessAbilityDependsOnOpponentLiveOutcome($ab)
            && !opponentLiveAttemptResolvedThisPerformance($state, $opp)
        ) {
            $state = queueDeferredLiveSuccessAbility($state, $pid, $source, $ab, $ctx);
            continue;
        }
        $state = resolveAbilityEffect($state, $pid, $source, $ab, $ctx);
        $state = nBp5NotifyMemberAbilityResolved($state, $pid, $source, 'live_success');
        if (!empty($state['pending_prompt'])) {
            return [$state, true];
        }
    }
    return [$state, false];
}

function resolveLiveSuccessAbilitiesBody(
    array $state,
    string $pid,
    array $successCards,
    int $excessHearts,
    array $excessColors,
    array $yellCards
): array {
    if (!empty($successCards)) {
        $state['players'][$pid]['succeeded_live_this_turn'] = true;
    }

    $ctx = is_array($state['_live_success_ctx'] ?? null) ? $state['_live_success_ctx'] : [];
    $orderIds = $ctx['order_ids'] ?? null;
    if (!is_array($orderIds)) {
        $sources = collectLiveSuccessOrderSources($state, $pid, $successCards);
        // Already mid-resume (Order was shown / abilities started) but order_ids was
        // lost — never reopen Order of Activation (#165). Use default L→R order.
        $alreadyResuming = !empty($state['_live_success_resume'])
            || !empty($state['live_success_resolved']);
        if (count($sources) > 1 && !$alreadyResuming) {
            $state['pending_prompt'] = [
                'type'          => 'live_success_order_sources',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_name'   => 'Live Success',
                'prompt'        => 'Choose the order to activate Live Success abilities (first → last).',
                'candidates'    => $sources,
                'pick_count'    => count($sources),
                'order_all'     => true,
            ];
            $state['_live_success_resume'] = true;
            $state['phase'] = 'live_success_effects';
            if (empty($state['_performance_continue'])) {
                $state['_performance_continue'] = $pid;
            }
            $state['seq'] = intval($state['seq'] ?? 0) + 1;
            return $state;
        }
        $orderIds = array_values(array_map(
            static fn(array $s): string => (string)($s['instance_id'] ?? ''),
            $sources
        ));
        $ctx['order_ids'] = $orderIds;
        $state['_live_success_ctx'] = $ctx;
    }

    $byId = [];
    foreach ($successCards as $lc) {
        if (!$lc) {
            continue;
        }
        mergeCardCatalogFields($lc);
        $iid = (string)($lc['instance_id'] ?? '');
        if ($iid !== '') {
            $byId[$iid] = ['card' => $lc, 'zone' => 'live'];
        }
    }
    foreach (['left', 'center', 'right'] as $slot) {
        $member = $state['players'][$pid]['stage'][$slot] ?? null;
        if (!$member) {
            continue;
        }
        mergeCardCatalogFields($member);
        $iid = (string)($member['instance_id'] ?? '');
        if ($iid !== '') {
            $byId[$iid] = ['card' => $member, 'zone' => 'stage', 'slot' => $slot];
        }
    }

    foreach ($orderIds as $rawId) {
        $iid = (string)$rawId;
        if ($iid === '' || !isset($byId[$iid])) {
            continue;
        }
        $entry = $byId[$iid];
        // Refresh Stage Member from current state (prior abilities may have mutated it).
        if (($entry['zone'] ?? '') === 'stage') {
            $slot = (string)($entry['slot'] ?? '');
            if ($slot !== '' && isset($state['players'][$pid]['stage'][$slot])) {
                $entry['card'] = $state['players'][$pid]['stage'][$slot];
            }
        } else {
            foreach ($state['players'][$pid]['live_zone'] ?? [] as $lc) {
                if ($lc && ($lc['instance_id'] ?? '') === $iid) {
                    $entry['card'] = $lc;
                    break;
                }
            }
        }
        [$state, $paused] = resolveLiveSuccessSourceAbilities(
            $state,
            $pid,
            $entry['card'],
            (string)($entry['zone'] ?? 'live'),
            $excessHearts,
            $excessColors,
            $yellCards
        );
        if ($paused) {
            $state['_live_success_resume'] = true;
            return $state;
        }
    }

    if (empty($state['live_success_spbp2_done'][$pid])) {
        $state = spBp2OnLiveSuccess($state, $pid);
        if (!empty($state['pending_prompt'])) {
            $state['_live_success_resume'] = true;
            return $state;
        }
        $done = $state['live_success_spbp2_done'] ?? [];
        $done[$pid] = true;
        $state['live_success_spbp2_done'] = $done;
    }
    return clearLiveSuccessResumeState($state, $pid);
}

function flushPendingYellToWr(array $state, string $pid): array {
    $p = &$state['players'][$pid];
    $pending = $p['_pending_yell_wr'] ?? [];
    if (!empty($pending)) {
        $p['waiting_room'] = array_merge($p['waiting_room'], $pending);
        unset($p['_pending_yell_wr']);
        // Yell cards left the deck into the Yell resolution area first — not
        // "from your deck into the Waiting Room". Mia (#326) must not fire here.
    }
    return $state;
}

function finishLiveSuccessEffects(array $state): array {
    if (!empty($state['pending_prompt'])) {
        $state['phase'] = 'live_success_effects';
        // Keep a continue marker so clearing this prompt always resumes (#71 softlock).
        if (empty($state['_performance_continue'])) {
            $owner = $state['pending_prompt']['owner']
                ?? $state['pending_prompt']['responder']
                ?? ($state['_live_success_ctx']['pid'] ?? null);
            if (is_string($owner) && $owner !== '') {
                $state['_performance_continue'] = $owner;
            }
        }
        return $state;
    }
    // Resume remaining Live Success abilities interrupted by a prompt (#71).
    if (!empty($state['_live_success_ctx'])) {
        $state = resumeLiveSuccessEffectPhase($state);
        if (!empty($state['pending_prompt'])) {
            $state['phase'] = 'live_success_effects';
            if (empty($state['_performance_continue'])) {
                $owner = $state['_live_success_ctx']['pid']
                    ?? $state['pending_prompt']['responder']
                    ?? null;
                if (is_string($owner) && $owner !== '') {
                    $state['_performance_continue'] = $owner;
                }
            }
            return $state;
        }
    }
    $pid = $state['_performance_continue']
        ?? ($state['_live_success_ctx']['pid'] ?? null);
    // Never leave live_success_effects with no prompt — that shows the banner with
    // nothing for the player to click (requires manual refresh).
    if (!$pid && ($state['phase'] ?? '') === 'live_success_effects') {
        $pid = $state['active_player'] ?? $state['first_player'] ?? null;
    }
    if ($pid && empty($GLOBALS['TUT_PERF_MANUAL_PHASES'])) {
        $state = flushPendingYellToWr($state, $pid);
        if (!empty($state['pending_prompt'])) {
            // A pending prompt from earlier in this finish must park until resolved.
            $state['phase'] = 'live_success_effects';
            $state['_performance_continue'] = $pid;
            return $state;
        }
        unset($state['_performance_continue']);
        $state = clearLiveSuccessResumeState($state, $pid);
        if (!empty($state['_perf_yell_both_done'])) {
            $resolved = $state['_perf_hearts_resolved'] ?? [];
            $resolved[$pid] = true;
            $state['_perf_hearts_resolved'] = $resolved;
            return finishYellRetryAndHearts($state);
        }
        $state = continuePerformancePhase($state, $pid);
    } elseif (
        empty($GLOBALS['TUT_PERF_MANUAL_PHASES'])
        && ($state['phase'] ?? '') === 'live_success_effects'
    ) {
        // Last-resort heal: no continue pid — go to judge rather than softlock.
        // Skip under TUT_PERF_MANUAL_PHASES so unit tests / tutorial do not advance the turn.
        $state = clearLiveSuccessResumeState($state);
        unset($state['_performance_continue']);
        $state = queueLiveShowOutcomes($state);
    }
    return $state;
}

function cardMatchesNames(array $card, array $names): bool {
    $labels = array_values(array_unique(array_filter([
        (string)($card['name_en'] ?? ''),
        (string)($card['name'] ?? ''),
    ], static fn($s) => $s !== '')));
    if ($labels === []) {
        return false;
    }
    foreach ($names as $n) {
        $n = (string)$n;
        if ($n === '') {
            continue;
        }
        foreach ($labels as $label) {
            if ($label === $n || str_contains($label, $n)) {
                return true;
            }
            if (str_contains($label, '&') || str_contains($label, '＆')) {
                foreach (preg_split('/[&＆]/u', $label) as $part) {
                    if (trim($part) === $n) {
                        return true;
                    }
                }
            }
        }
    }
    return false;
}

/** Hand Members legal for optional_pay/play_hand_member (names or group + max_cost). */
function handMembersMatchingPlayAbility(array $p, array $ab): array {
    $names = $ab['names'] ?? [];
    // any_group: any Member (Maki PR-015 / Kinako SP-PR-020). Default group stays Nijigasaki
    // for older abilities that omit an explicit group key.
    $anyGroup = !empty($ab['any_group']);
    $group = $ab['group'] ?? 'Nijigasaki';
    $maxCost = intval($ab['max_cost'] ?? 4);
    $out = [];
    foreach ($p['hand'] ?? [] as $c) {
        if (($c['card_type'] ?? '') !== 'メンバー') {
            continue;
        }
        if (intval($c['cost'] ?? 0) > $maxCost) {
            continue;
        }
        if (!empty($names)) {
            if (!cardMatchesNames($c, $names)) {
                continue;
            }
        } elseif (!$anyGroup && !cardInGroup($c, $group)) {
            continue;
        }
        $out[] = $c;
    }
    return $out;
}

function getEffectiveHandCost(array $state, string $pid, array $card): int {
    $base = intval($card['cost'] ?? 0);
    $p = $state['players'][$pid] ?? [];
    if (!cardHasAbilities($card)) {
        $base = sBp5ApplyHandCostReduction($state, $pid, $card, $base);
        $base = plMuseGapApplyHandCostReduction($state, $pid, $card, $base);
        return spBp5ApplyHandCostReduction($state, $pid, $card, $base);
    }
    $base = hsApplyHandCostPerStageSubunit($card, $p);
    $hand = $state['players'][$pid]['hand'] ?? [];
    $others = count(array_filter($hand, fn($c) => ($c['instance_id'] ?? '') !== ($card['instance_id'] ?? '')));
    foreach ($card['abilities'] as $ab) {
        if (($ab['trigger'] ?? '') === 'continuous' && ($ab['type'] ?? '') === 'hand_cost_reduction') {
            $base = max(0, $base - $others * intval($ab['per_other_card'] ?? 1));
        }
        if (($ab['trigger'] ?? '') === 'continuous'
            && ($ab['type'] ?? '') === 'hand_cost_reduction_if_success_subunit') {
            if (successZoneHasSubunit($p, $ab['subunit'] ?? '')) {
                $base = max(0, $base - intval($ab['amount'] ?? 0));
            }
        }
        if (($ab['trigger'] ?? '') === 'continuous'
            && ($ab['type'] ?? '') === 'hand_cost_reduction_if_wait_group') {
            $group = $ab['group'] ?? 'Nijigasaki';
            foreach ($p['stage'] as $w) {
                if (!$w || !cardInGroup($w, $group)) {
                    continue;
                }
                // Wait Members use in_wait (active=false is also set); prefer the Wait flag.
                if (memberIsInWait($w) || !($w['active'] ?? true)) {
                    $base = max(0, $base - intval($ab['amount'] ?? 2));
                    break;
                }
            }
        }
    }
    $base = sBp5ApplyHandCostReduction($state, $pid, $card, $base);
    $base = plMuseGapApplyHandCostReduction($state, $pid, $card, $base);
    if (function_exists('plMusePb2ApplyHandCostReduction')) {
        $base = plMusePb2ApplyHandCostReduction($state, $pid, $card, $base);
    }
    if (function_exists('plSPb2ApplyHandCostReduction')) {
        $base = plSPb2ApplyHandCostReduction($state, $pid, $card, $base);
    }
    $base = bp8ApplyHandCost($state, $pid, $card, $base);
    return spBp5ApplyHandCostReduction($state, $pid, $card, $base);
}

function memberBlocksBaton(array $member): bool {
    if (!cardHasAbilities($member)) return false;
    foreach ($member['abilities'] as $ab) {
        if (($ab['trigger'] ?? '') === 'continuous' && ($ab['type'] ?? '') === 'no_baton') {
            return true;
        }
    }
    return false;
}

function subunitNamesMatch(string $a, string $b): bool {
    if ($a === '' || $b === '') return false;
    if ($a === $b) return true;
    $norm = static fn(string $s): string => str_replace('！', '!', trim($s));
    if ($norm($a) === $norm($b)) return true;
    // JP / EN aliases (e.g. スリーズブーケ ↔ Cerise Bouquet)
    return subunitDisplayEn($a) !== ''
        && subunitDisplayEn($a) === subunitDisplayEn($b);
}

function memberBatonFromLowerCostSubunit(array $member, string $subunit): bool {
    // Empty subunit = any lower-cost Baton source (Nozomi bp5-007). Non-empty still
    // requires the replaced Member's subunit to match (Cerise / Dollchestra / etc.).
    if ($subunit !== '') {
        $fromSub = $member['baton_from_subunit'] ?? '';
        if (!subunitNamesMatch($fromSub, $subunit)) {
            return false;
        }
    }
    $fromCost = intval($member['baton_from_cost'] ?? -1);
    $selfCost = intval($member['cost'] ?? 0);
    return $fromCost >= 0 && $fromCost < $selfCost;
}

function cardNameKey(array $card): string {
    return $card['name_en'] ?? $card['name'] ?? '';
}

function stageMembersMatchingName(array $p, string $nameKey): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if (!$mbr || $nameKey === '') continue;
        if (cardNameKey($mbr) === $nameKey) {
            $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
    }
    return $out;
}

function applyNamedMemberHeartsBlade(array &$state, string $pid, string $memberId, array $effect): bool {
    foreach ($state['players'][$pid]['stage'] as &$mbr) {
        if (!$mbr || ($mbr['instance_id'] ?? '') !== $memberId) continue;
        foreach ($effect['hearts'] ?? [] as $spec) {
            $color = is_array($spec) ? ($spec['color'] ?? 'green') : $spec;
            $cnt = is_array($spec) ? intval($spec['count'] ?? 1) : 1;
            if (!isset($mbr['bonus_hearts'])) $mbr['bonus_hearts'] = [];
            for ($i = 0; $i < $cnt; $i++) {
                $mbr['bonus_hearts'][] = $color;
            }
        }
        $blade = intval($effect['blade'] ?? 0);
        if ($blade > 0) {
            $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $blade;
        }
        unset($mbr);
        return true;
    }
    unset($mbr);
    return false;
}

function takeDiscardedHandCards(array &$p, array $ids, ?array &$notifyState = null, ?string $notifyPid = null): array {
    return discardHandCardsByIds($p, $ids, $notifyState, $notifyPid);
}

function stageMemberWhoLabel(array $member, string $slot = ''): string {
    $name = $member['name_en'] ?? $member['name'] ?? 'Member';
    if ($slot !== '') {
        return ucfirst($slot) . ' · ' . $name;
    }
    return $name;
}

// liveScoreBonusEntry … getLiveScoreBonus — see src/Game/LiveScoreBonus.php

function getEffectiveStageMemberCost(array $state, string $pid, array $member): int {
    // Absolute Live-temp cost (Aurora Kosuzu copy, etc.) replaces printed + bonuses.
    if (array_key_exists('live_cost_override', $member)
        && $member['live_cost_override'] !== null
        && $member['live_cost_override'] !== '') {
        return max(0, intval($member['live_cost_override']));
    }
    $base = intval($member['cost'] ?? 0);
    $base += intval($member['live_cost_bonus'] ?? 0);
    $p = $state['players'][$pid] ?? [];
    foreach ($member['abilities'] ?? [] as $ab) {
        if (($ab['trigger'] ?? '') !== 'continuous') continue;
        if (($ab['type'] ?? '') === 'self_stage_cost_bonus') {
            if (sumSuccessLiveScores($p) >= intval($ab['min_success_score_sum'] ?? 0)) {
                $base += intval($ab['amount'] ?? 0);
            }
        }
        if (($ab['type'] ?? '') === 'self_stage_cost_per_success') {
            $base += count($p['success_lives'] ?? []) * intval($ab['amount'] ?? 1);
        }
        if (($ab['type'] ?? '') === 'cost_bonus_if_min_energy') {
            if (countEnergyInZone($p) >= intval($ab['min_energy'] ?? 10)) {
                $base += intval($ab['amount'] ?? 0);
            }
        }
        if (($ab['type'] ?? '') === 'cost_blade_per_stacked_max') {
            $stacked = min(
                count($member['stacked_members'] ?? []),
                intval($ab['max_stacked'] ?? 3)
            );
            $base += $stacked * intval($ab['cost_plus_per'] ?? 4);
        }
    }
    $base = bp7ApplyContinuousMemberCost($state, $pid, $member, $base);
    $base = bp8ApplyContinuousMemberCost($state, $pid, $member, $base);
    return spBp2ApplyContinuousMemberCost($member, $base);
}

function getMemberBlade(array $member, array $state, string $pid, string $slot = ''): int {
    $blade = isset($member['printed_blade_override'])
        ? intval($member['printed_blade_override'])
        : intval($member['blade'] ?? 0);
    // Continuous “printed Blade becomes N while …” (e.g. PL!HS-PR-044-PR) replaces
    // the printed base before Always / Live bonuses stack.
    if (!isset($member['printed_blade_override']) && cardHasAbilities($member)) {
        foreach ($member['abilities'] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') {
                continue;
            }
            if (($ab['type'] ?? '') !== 'set_printed_blade_if_stage_min_cost') {
                continue;
            }
            if (stageHasMemberMinCost(
                $state['players'][$pid] ?? [],
                intval($ab['min_cost'] ?? 13)
            )) {
                $blade = intval($ab['blade'] ?? 3);
            }
        }
    }
    $lm = $state['live_modifiers'][$pid] ?? [];
    $div = intval($lm['blade_per_hand_divisor'] ?? 0);
    if ($div > 0) {
        $handCount = count($state['players'][$pid]['hand'] ?? []);
        $blade += intdiv($handCount, $div) * intval($lm['blade_per_hand_amount'] ?? 1);
    }
    $blade += bp7ApplyBladeAuras($state, $pid, $member, $slot);
    if (cardHasAbilities($member)) {
        foreach ($member['abilities'] as $ab) {
            if (($ab['trigger'] ?? '') === 'continuous' && ($ab['type'] ?? '') === 'blade_per_opp_wait') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                foreach ($state['players'][$opp]['stage'] as $mbr) {
                    if ($mbr && !($mbr['active'] ?? true)) {
                        $blade += intval($ab['amount'] ?? 1);
                    }
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_per_success_lives') {
                $blade += count($state['players'][$pid]['success_lives'] ?? [])
                    * intval($ab['amount'] ?? 1);
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_higher_cost_on_stage') {
                if (stageHasHigherCostMember(
                    $state['players'][$pid],
                    $member,
                    $member['instance_id'] ?? '',
                    $state,
                    $pid
                )) {
                    $blade += intval($ab['amount'] ?? 0);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_per_other_subunit') {
                $blade += countOtherSubunitOnStage(
                    $state['players'][$pid],
                    $ab['subunit'] ?? '',
                    $member['instance_id'] ?? ''
                ) * intval($ab['amount'] ?? 1);
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_other_subunit') {
                // Waited Members are still on Stage for "another Member on Stage" Always.
                if (countOtherSubunitOnStage(
                    $state['players'][$pid],
                    $ab['subunit'] ?? '',
                    $member['instance_id'] ?? ''
                ) > 0) {
                    $blade += intval($ab['amount'] ?? 0);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous' && ($ab['type'] ?? '') === 'blade_if_success_score_higher') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (sumSuccessLiveScores($state['players'][$pid], $state, $pid) >
                    sumSuccessLiveScores($state['players'][$opp], $state, $opp)) {
                    $blade += intval($ab['amount'] ?? 2);
                }
            }
            if (plMuseGapIsEffectType($ab['type'] ?? '')) {
                $blade = plMuseGapApplyContinuousBlade($blade, $member, $state, $pid, $ab);
            }
            if (function_exists('plMusePb2IsEffectType') && plMusePb2IsEffectType($ab['type'] ?? '')) {
                $blade = plMusePb2ApplyContinuousBlade($blade, $member, $state, $pid, $ab);
            }
            if (function_exists('plSPb2ApplyContinuousBlade')) {
                $blade = plSPb2ApplyContinuousBlade($blade, $member, $state, $pid, $ab, $slot);
            }
            if (plSpSd2IsEffectType($ab['type'] ?? '')) {
                $blade = plSpSd2ApplyContinuousBlade($blade, $member, $state, $pid, $ab);
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_no_self_success_opp_has') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (empty($state['players'][$pid]['success_lives'])
                    && count($state['players'][$opp]['success_lives'] ?? [])
                        >= intval($ab['min_opp_success'] ?? 1)) {
                    $blade += intval($ab['amount'] ?? 3);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_exact_stage_members') {
                if (countStageMembers($state['players'][$pid]) === intval($ab['count'] ?? 2)) {
                    $blade += intval($ab['amount'] ?? 1);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_exact_energy') {
                if (countEnergyInZone($state['players'][$pid] ?? []) === intval($ab['exact_energy'] ?? 7)) {
                    $blade += intval($ab['amount'] ?? 2);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_min_energy') {
                if (countEnergyInZone($state['players'][$pid] ?? []) >= intval($ab['min_energy'] ?? 10)) {
                    $blade += intval($ab['amount'] ?? 3);
                }
            }
            if (($ab['type'] ?? '') === 'blade_if_either_stage_cost_min' && empty($ab['hearts'])) {
                $minCost = intval($ab['min_cost'] ?? 13);
                $ok = !empty($ab['self_only'])
                    ? stageHasMemberMinCost($state['players'][$pid], $minCost)
                    : eitherStageHasMemberMinCost($state, $minCost);
                if ($ok) {
                    $blade += intval($ab['amount'] ?? 3);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_opp_more_energy') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (countEnergyInZone($state['players'][$opp])
                    > countEnergyInZone($state['players'][$pid])) {
                    $blade += intval($ab['amount'] ?? 3);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_combined_success_count') {
                if (countCombinedSuccessLives($state) >= intval($ab['min_count'] ?? 3)) {
                    $blade += intval($ab['amount'] ?? 3);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_stage_cost_lower_than_opp') {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (sumStageMemberCost($state['players'][$pid], $state, $pid)
                    < sumStageMemberCost($state['players'][$opp], $state, $opp)) {
                    $blade += intval($ab['amount'] ?? 1);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_more_energy_than_opp'
                && empty($ab['hearts'])) {
                $opp = ($pid === 'p1') ? 'p2' : 'p1';
                if (countEnergyInZone($state['players'][$pid])
                    > countEnergyInZone($state['players'][$opp])) {
                    $blade += intval($ab['amount'] ?? 1);
                }
            }
            $blade += sBp6ApplyContinuousBlade($state, $pid, $member, $ab);
            $blade += bp7ApplyContinuousBlade($state, $pid, $member, $slot, $ab);
            $blade += bp8ApplyContinuousBlade($state, $pid, $member, $slot, $ab);
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_if_moved_in_slot') {
                $needSlot = $ab['slot'] ?? '';
                if ($needSlot !== '' && $slot === $needSlot
                    && !empty($member['moved_this_turn'])) {
                    $blade += intval($ab['amount'] ?? 1);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_center') {
                if ($slot === 'center' || findMemberSlot($state['players'][$pid], $member['instance_id'] ?? '') === 'center') {
                    $blade += intval($ab['amount'] ?? 0);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'continuous_blade_in_slot') {
                $needSlot = $ab['slot'] ?? '';
                if ($needSlot !== ''
                    && ($slot === $needSlot
                        || findMemberSlot($state['players'][$pid], $member['instance_id'] ?? '') === $needSlot)) {
                    $blade += intval($ab['amount'] ?? 0);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_bonus_if_named_on_stage') {
                if (stageHasNamedMember($state['players'][$pid], $ab['names'] ?? [])) {
                    $blade += intval($ab['amount'] ?? 0);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'wild_heart_blade_if_distinct_costs') {
                if (countDistinctCostsOnStage($state['players'][$pid])
                    >= intval($ab['min_count'] ?? 3)) {
                    $blade += intval($ab['blade'] ?? 1);
                }
            }
            if (($ab['trigger'] ?? '') === 'continuous'
                && ($ab['type'] ?? '') === 'blade_per_stage_excl_subunit') {
                foreach ($state['players'][$pid]['stage'] as $sm) {
                    if (!$sm) continue;
                    if (($sm['subunit'] ?? '') === ($ab['exclude_subunit'] ?? '')) continue;
                    if (intval($sm['cost'] ?? 0) >= intval($ab['min_cost'] ?? 4)) {
                        $blade += intval($ab['amount'] ?? 2);
                    }
                }
            }
            $blade = nijiApplyContinuousBlade($member, $ab, $state, $pid, $slot, $blade);
        }
    }
    if ($slot !== '') {
        $blade += getSuccessLiveCenterBladeBonus($state, $pid, $member, $slot);
    }
    $blade = hsApplySoloStageBlade($member, $state, $pid, $blade);
    $blade = hsPb1ApplyContinuousBlade($member, $state, $pid, $slot, $blade);
    $blade += intval($member['live_blade_bonus'] ?? 0);
    // Until-Live stage group blade auras (Rin PL!-pb2-005 grant_stage_group_blade_if_success_score_icon).
    foreach ($lm['stage_group_blade'] ?? [] as $aura) {
        if (!is_array($aura)) {
            continue;
        }
        $grp = (string)($aura['group'] ?? '');
        if ($grp !== '' && function_exists('cardMatchesGroup')
            && !cardMatchesGroup($member, $grp, 'member')) {
            continue;
        }
        $blade += intval($aura['blade'] ?? 1);
    }
    // Ai♡Scream! otherwise: every Member on both Stages gains Blade until Live ends.
    $blade += getBothStagesBladeBonus($state);
    return $blade;
}

function abilityUsedKey(string $instanceId, int|string $idx): string {
    return $instanceId . ':' . $idx;
}

/**
 * Normalize ability indices for once-per-turn bookkeeping.
 * Ren-style inherited Activated keys are strings like "inherit:{stackedId}:{srcIdx}";
 * casting those with intval() collapses them to 0 and breaks once_per_turn.
 */
function abilityMarkKey(mixed $idx): int|string {
    if (is_string($idx) && str_starts_with($idx, 'inherit:')) {
        return $idx;
    }
    return intval($idx);
}

function isAbilityUsed(array $member, int|string $idx): bool {
    $used = $member['abilities_used'] ?? [];
    return !empty($used[abilityUsedKey($member['instance_id'] ?? '', abilityMarkKey($idx))]);
}

function markAbilityUsed(array &$member, int|string $idx): void {
    if (!isset($member['abilities_used'])) $member['abilities_used'] = [];
    $member['abilities_used'][abilityUsedKey($member['instance_id'] ?? '', abilityMarkKey($idx))] = true;
}

/** Reset per-turn Auto counters (e.g. max_uses_per_turn on stage Members). */
function clearMemberPerTurnAutoUses(array &$member): void {
    foreach (array_keys($member) as $key) {
        if (str_starts_with((string)$key, '_auto_uses_')) {
            unset($member[$key]);
        }
    }
}

function memberIsInWait(array $member): bool {
    return !empty($member['in_wait']);
}

/** Stood / not rested for unrelated reasons (Wait uses active=false but is handled separately). */
function memberIsActiveForGame(array $member): bool {
    return $member['active'] ?? true;
}

/** Wait only blocks blade contribution to Yell — not hearts, skills, or baton. */
function memberContributesBladeToYell(array $member): bool {
    if (memberIsInWait($member)) {
        return false;
    }
    return $member['active'] ?? true;
}

function clearMemberWait(array &$member): void {
    unset(
        $member['in_wait'],
        $member['waited_turn'],
        $member['waited_active_player'],
        $member['_was_active_before_wait']
    );
    $member['active'] = true;
}

/** Effect "Activate this Member" — clears Wait (not just active=true). */
function activateMemberFully(array &$member): void {
    clearMemberWait($member);
}

/**
 * "Put this Member into Wait" is a cost. Already in Wait cannot pay it.
 * Returns false when the member was already in Wait and was not changed.
 */
function tryPutMemberIntoWait(array &$member, array $state): bool {
    if (memberIsInWait($member)) {
        return false;
    }
    waitMember($member, $state);
    return true;
}

function waitMember(array &$member, array $state): void {
    if (memberIsInWait($member)) {
        return;
    }
    $member['_was_active_before_wait'] = $member['active'] ?? true;
    $member['in_wait'] = true;
    $member['waited_turn'] = intval($state['turn'] ?? 1);
    $member['waited_active_player'] = (string)($state['active_player'] ?? '');
    $member['active'] = false;
    // PL!N-bp7-022: only waits that happen during the Live Phase should prompt.
    $phase = (string)($state['phase'] ?? '');
    if (str_contains($phase, 'live') || str_contains($phase, 'performance')) {
        $member['_ally_wait_pending'] = true;
    }
}

function memberSnapshot(array $member): array {
    $snap = $member;
    $snap['active'] = true;
    return $snap;
}

function abilitySlotAllowed(array $ab, array $ctx, array $p, array $source): bool {
    if (empty($ab['center_only'])) {
        return true;
    }
    $slot = $ctx['slot'] ?? findMemberSlot($p, $source['instance_id'] ?? '');
    return $slot === 'center';
}

function grantMemberLiveScoreBonus(array &$state, string $pid, string $memberInstanceId, int $amount): void {
    foreach ($state['players'][$pid]['stage'] as &$mbr) {
        if ($mbr && ($mbr['instance_id'] ?? '') === $memberInstanceId) {
            $mbr['live_score_bonus'] = intval($mbr['live_score_bonus'] ?? 0) + $amount;
            unset($mbr);
            return;
        }
    }
    unset($mbr);
}

function resolveAutomaticOpponentWaitEffects(
    array $state,
    string $sourcePid,
    array $waitedMember,
    ?array $effectSourceCard = null
): array {
    if (!($waitedMember['active'] ?? true)) {
        return $state;
    }
    $cost = intval($waitedMember['cost'] ?? 0);
    $p = &$state['players'][$sourcePid];
    foreach ($p['stage'] as $slot => &$member) {
        if (!$member) continue;
        foreach ($member['abilities'] ?? [] as $idx => $ab) {
            $trigger = (string)($ab['trigger'] ?? '');
            // Catalog uses "auto"; some older rows used "automatic".
            if ($trigger !== 'automatic' && $trigger !== 'auto') continue;
            if (($ab['type'] ?? '') !== 'draw_on_opp_wait_by_effect') continue;
            if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) continue;
            if ($cost > intval($ab['max_opp_cost'] ?? 4)) continue;
            markAbilityUsed($member, $idx);
            $p['stage'][$slot] = $member;
            $drawn = drawCardsForPlayer($state, $sourcePid, intval($ab['draw'] ?? 1));
            $state = addLog($state, $state['players'][$sourcePid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . "] drew $drawn (opponent active Member put into Wait by your effect).");
            break;
        }
    }
    unset($member);

    // PL!-pb2-015 Angelic Angel Maki etc. — queue while Wait pick prompt may still be open (#251).
    if (function_exists('plMusePb2QueueOppWaitAuto')) {
        $srcCard = $effectSourceCard;
        if (!$srcCard) {
            $pr = $state['pending_prompt'] ?? [];
            $iid = is_array($pr)
                ? (string)($pr['source_instance_id'] ?? $pr['source_id'] ?? '')
                : '';
            if ($iid !== '' && function_exists('findSourceCard')) {
                $found = findSourceCard($state, $sourcePid, $iid);
                if (is_array($found)) {
                    $srcCard = $found;
                }
            }
            if (!$srcCard && !empty($state['_wait_effect_source']) && is_array($state['_wait_effect_source'])) {
                $srcCard = $state['_wait_effect_source'];
            }
            if (!$srcCard && !empty($state['_mod_source']) && is_array($state['_mod_source'])) {
                $srcCard = $state['_mod_source'];
            }
        }
        plMusePb2QueueOppWaitAuto($state, $sourcePid, $srcCard);
        if (empty($state['pending_prompt']) && function_exists('plMusePb2FlushPendingOppWaitAutos')) {
            $state = plMusePb2FlushPendingOppWaitAutos($state);
        }
    }
    return $state;
}

function waitOpponentMemberAtSlot(
    array &$state,
    string $oppId,
    string $slot,
    ?string $effectSourcePid = null
): bool {
    $mbr = &$state['players'][$oppId]['stage'][$slot];
    if (!$mbr || memberIsInWait($mbr)) {
        return false;
    }
    if ($effectSourcePid !== null && bp7ProtectedFromOppWait($state, $oppId, $mbr)) {
        unset($mbr);
        return false;
    }
    $snap = memberSnapshot($mbr);
    waitMember($mbr, $state);
    unset($mbr);
    if ($effectSourcePid) {
        $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
    }
    $state = bp7ResolveAutoOnAllyWait($state, $oppId, $snap);
    return true;
}

function listSubunitStageMembers(array $p, string $subunit): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if ($mbr && cardMatchesSubunit($mbr, $subunit)) {
            $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
    }
    return $out;
}

function listGroupStageMembers(array $p, string $group): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if ($mbr && cardInGroup($mbr, $group)) {
            $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
    }
    return $out;
}

function listGroupStageMembersNotWaiting(array $p, string $group): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if (!$mbr || !cardInGroup($mbr, $group)) {
            continue;
        }
        if (memberIsInWait($mbr)) {
            continue;
        }
        $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $out;
}

/** Active (not Wait) Members of $group on Stage, excluding $excludeId (Emma etc.). */
function listOtherGroupStageMembersNotWaiting(array $p, string $group, string $excludeId = ''): array {
    $out = [];
    foreach (listGroupStageMembersNotWaiting($p, $group) as $row) {
        if ($excludeId !== '' && ($row['instance_id'] ?? '') === $excludeId) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

function listActiveStageMembers(array $p): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if ($mbr && ($mbr['active'] ?? true)) {
            $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
    }
    return $out;
}

function countRequiredHearts(array $card): int {
    $hearts = $card['required_hearts'] ?? $card['hearts'] ?? [];
    $n = 0;
    foreach ($hearts as $h) {
        $n += intval($h['count'] ?? 0);
    }
    return $n;
}

function countRequiredHeartsOfColor(array $card, string $color): int {
    $n = 0;
    foreach ($card['required_hearts'] ?? $card['hearts'] ?? [] as $hg) {
        $c = $hg['color'] ?? '';
        if ($c === $color) {
            $n += intval($hg['count'] ?? 0);
        }
    }
    return $n;
}

function activateMembersForPlayer(array &$p, int $max, string $group = ''): int {
    $n = 0;
    foreach ($p['stage'] as &$mbr) {
        if ($n >= $max) break;
        if (!$mbr) continue;
        if ($group !== '' && !cardInGroup($mbr, $group)) continue;
        // Wait only blocks printed Blade contribution — "Activate" clears Wait.
        if (memberIsInWait($mbr)) {
            clearMemberWait($mbr);
            $n++;
            if (!empty($p['_effect_source_is_niji'])) {
                $p['_niji_turn_flags']['activated_wait_member'] = true;
            }
            continue;
        }
        if (memberIsActiveForGame($mbr)) continue;
        $mbr['active'] = true;
        $n++;
    }
    unset($mbr);
    return $n;
}

/** Stage Members that can be activated (Wait or inactive), optionally filtered by group. */
function listActivatableStageMembers(array $p, string $group = ''): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if ($group !== '' && !cardInGroup($mbr, $group)) continue;
        if (memberIsInWait($mbr) || !memberIsActiveForGame($mbr)) {
            $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
        }
    }
    return $out;
}

function activateStageMemberByInstanceId(array &$p, string $instanceId): int {
    if ($instanceId === '') {
        return 0;
    }
    foreach ($p['stage'] as &$mbr) {
        if (!$mbr || ($mbr['instance_id'] ?? '') !== $instanceId) {
            continue;
        }
        if (memberIsInWait($mbr)) {
            clearMemberWait($mbr);
            if (!empty($p['_effect_source_is_niji'])) {
                $p['_niji_turn_flags']['activated_wait_member'] = true;
            }
            unset($mbr);
            return 1;
        }
        if (!memberIsActiveForGame($mbr)) {
            $mbr['active'] = true;
            unset($mbr);
            return 1;
        }
        unset($mbr);
        return 0;
    }
    unset($mbr);
    return 0;
}

function waitOpponentStageByCost(
    array &$state,
    string $oppId,
    int $maxCost,
    ?int $pickCount = null,
    ?string $effectSourcePid = null,
    bool $activeOnly = false
): int {
    $waited = 0;
    $bp7Waited = [];
    foreach ($state['players'][$oppId]['stage'] as &$mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (intval($mbr['cost'] ?? 0) > $maxCost) continue;
        if ($effectSourcePid !== null && bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        if ($pickCount !== null && $waited >= $pickCount) break;
        $snap = memberSnapshot($mbr);
        waitMember($mbr, $state);
        if ($effectSourcePid) {
            $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
        }
        $bp7Waited[] = $snap;
        $waited++;
    }
    unset($mbr);
    foreach ($bp7Waited as $snap) {
        $state = bp7ResolveAutoOnAllyWait($state, $oppId, $snap);
    }
    return $waited;
}

function memberBladeIconCount(array $member): int {
    // `blade` is the card's printed Blade count. `blade_hearts` only records
    // which heart color each Blade produces and must not be used as the count.
    if (array_key_exists('blade', $member)) {
        return intval($member['blade']);
    }
    // Compatibility for legacy/compact card snapshots that omitted `blade`.
    return count($member['blade_hearts'] ?? []);
}

function findMemberSlot(array $p, string $instanceId): string {
    foreach ($p['stage'] as $slot => $mbr) {
        if ($mbr && ($mbr['instance_id'] ?? '') === $instanceId) {
            return $slot;
        }
    }
    return '';
}

function isMemberCard(array $card): bool {
    $type = $card['card_type'] ?? '';
    $typeEn = $card['card_type_en'] ?? '';
    return $type === 'メンバー' || $typeEn === 'Member';
}

function isLiveTypeCard(array $card): bool {
    $type = $card['card_type'] ?? '';
    $typeEn = $card['card_type_en'] ?? '';
    return $type === 'ライブ' || $typeEn === 'Live';
}

function isLiveStorageEligible(array $card): bool {
    return isLiveTypeCard($card) || isMemberCard($card);
}

function memberInstanceOnStage(array $p, string $instanceId): bool {
    if ($instanceId === '') {
        return false;
    }
    return findMemberSlot($p, $instanceId) !== '';
}

function findLiveStartSourceCard(array $state, string $pid, string $instanceId): ?array {
    $p = $state['players'][$pid] ?? [];
    foreach ($p['stage'] as $member) {
        if ($member && ($member['instance_id'] ?? '') === $instanceId && isMemberCard($member)) {
            return $member;
        }
    }
    foreach ($p['live_zone'] ?? [] as $live) {
        if ($live && ($live['instance_id'] ?? '') === $instanceId && isLiveTypeCard($live)) {
            return $live;
        }
    }
    return null;
}

function countStageSubunitMembers(array $p, string $subunit): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if ($mbr && cardMatchesSubunit($mbr, $subunit)) {
            $n++;
        }
    }
    return $n;
}

function stageHasOtherSubunitMember(array $p, string $subunit, string $excludeId): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr || ($mbr['instance_id'] ?? '') === $excludeId) continue;
        if (cardMatchesSubunit($mbr, $subunit)) return true;
    }
    return false;
}

function stageHasWaitMember(array $state, string $pid): bool {
    foreach ($state['players'][$pid]['stage'] as $mbr) {
        if ($mbr && memberIsInWait($mbr)) return true;
    }
    return false;
}

function waitOpponentStageByMaxBlade(
    array &$state,
    string $oppId,
    int $maxBlade,
    ?int $pickCount = null,
    ?string $effectSourcePid = null,
    bool $activeOnly = false
): int {
    $waited = 0;
    $bp7Waited = [];
    foreach ($state['players'][$oppId]['stage'] as &$mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (memberBladeIconCount($mbr) > $maxBlade) continue;
        if ($effectSourcePid !== null && bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        if ($pickCount !== null && $waited >= $pickCount) break;
        $snap = memberSnapshot($mbr);
        waitMember($mbr, $state);
        if ($effectSourcePid) {
            $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
        }
        $bp7Waited[] = $snap;
        $waited++;
    }
    unset($mbr);
    foreach ($bp7Waited as $snap) {
        $state = bp7ResolveAutoOnAllyWait($state, $oppId, $snap);
    }
    return $waited;
}

function putWrCardOnDeckTop(array &$p, string $instanceId): bool {
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId) {
            array_splice($p['waiting_room'], $i, 1);
            array_unshift($p['main_deck'], $c);
            return true;
        }
    }
    return false;
}

function putHandLiveOnDeckBottom(array &$p, string $instanceId): ?array {
    foreach ($p['hand'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId && ($c['card_type'] ?? '') === 'ライブ') {
            $card = $c;
            array_splice($p['hand'], $i, 1);
            $p['main_deck'][] = $card;
            return $card;
        }
    }
    return null;
}

function putWrLiveOnDeckBottom(array &$p, string $instanceId): ?array {
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId && isLiveTypeCard($c)) {
            $card = $c;
            array_splice($p['waiting_room'], $i, 1);
            $p['main_deck'][] = $card;
            return $card;
        }
    }
    return null;
}

function putWrMemberOnDeckTop(array &$p, string $instanceId): ?array {
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['instance_id'] ?? '') === $instanceId && ($c['card_type'] ?? '') === 'メンバー') {
            $card = $c;
            array_splice($p['waiting_room'], $i, 1);
            array_unshift($p['main_deck'], $card);
            return $card;
        }
    }
    return null;
}

function listStageMemberChoices(array $p, string $group = '', string $excludeId = ''): array {
    $out = [];
    foreach ($p['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) continue;
        if ($group !== '' && !cardInGroup($mbr, $group)) continue;
        $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $out;
}

function listOppStageMembersByMaxCost(array $state, string $oppId, int $maxCost, bool $activeOnly = false): array {
    $out = [];
    foreach ($state['players'][$oppId]['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if ($activeOnly && memberIsInWait($mbr)) continue;
        if (intval($mbr['cost'] ?? 0) > $maxCost) continue;
        if (bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $out;
}

function listOppStageMembersByMaxOriginalBlade(
    array $state,
    string $oppId,
    int $maxBlade,
    bool $activeOnly = false
): array {
    $out = [];
    foreach ($state['players'][$oppId]['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (intval($mbr['blade'] ?? 0) > $maxBlade) continue;
        if (bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $out;
}

/** Drop wait-pick candidates that belong to $subunit ("… Member that is not DOLLCHESTRA"). */
function waitPickFilterExcludedSubunit(array $members, array $state, string $oppId, string $subunit): array {
    if ($subunit === '') {
        return $members;
    }
    $out = [];
    foreach ($members as $cand) {
        $mbr = $state['players'][$oppId]['stage'][$cand['slot'] ?? ''] ?? null;
        if (is_array($mbr) && cardMatchesSubunit($mbr, $subunit)) {
            continue;
        }
        $out[] = $cand;
    }
    return array_values($out);
}

function listOppStageMembersByMaxOriginalHearts(
    array $state,
    string $oppId,
    int $maxHearts,
    bool $activeOnly = false
): array {
    $out = [];
    foreach ($state['players'][$oppId]['stage'] as $slot => $mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (memberHeartCount($mbr) > $maxHearts) continue;
        if (bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        $out[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
    }
    return $out;
}

function takeWrMemberExactCost(array &$p, string $group, int $exactCost): ?array {
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['card_type'] ?? '') !== 'メンバー') continue;
        if ($group !== '' && !cardInGroup($c, $group)) continue;
        if (intval($c['cost'] ?? 0) !== $exactCost) continue;
        $member = $c;
        array_splice($p['waiting_room'], $i, 1);
        return $member;
    }
    return null;
}

function waitSwapHasValidTarget(array $p, string $group, int $bonus, string $excludeSlot): bool {
    foreach ($p['stage'] as $s => $mbr) {
        if (!$mbr || $s === $excludeSlot) continue;
        if ($group !== '' && !cardInGroup($mbr, $group)) continue;
        $targetCost = intval($mbr['cost'] ?? 0) + $bonus;
        foreach ($p['waiting_room'] as $c) {
            if (($c['card_type'] ?? '') === 'メンバー'
                && cardInGroup($c, $group)
                && intval($c['cost'] ?? 0) === $targetCost) {
                return true;
            }
        }
    }
    return false;
}

function countDistinctNamedSubunit(array $p, string $subunit): int {
    $names = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr || !cardMatchesSubunit($mbr, $subunit)) continue;
        $n = $mbr['name_en'] ?? $mbr['name'] ?? '';
        $names[$n] = true;
    }
    return count($names);
}

/**
 * Other Stage members of $subunit whose name differs from $source.
 * This member and same-name copies do not count. Each other body counts.
 */
function countOtherDifferentNameSubunitMembers(array $p, string $subunit, array $source): int {
    if ($subunit === '') {
        return 0;
    }
    $selfId = (string)($source['instance_id'] ?? '');
    $selfName = cardNameKey($source);
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr || !is_array($mbr)) {
            continue;
        }
        if ($selfId !== '' && (string)($mbr['instance_id'] ?? '') === $selfId) {
            continue;
        }
        if (!cardMatchesSubunit($mbr, $subunit)) {
            continue;
        }
        $name = cardNameKey($mbr);
        if ($selfName !== '' && $name === $selfName) {
            continue;
        }
        $n++;
    }
    return $n;
}

/** Count Stage Members matching a subunit (not distinct names). */
function countSubunitMembersOnStage(array $p, string $subunit): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if ($mbr && cardMatchesSubunit($mbr, $subunit)) {
            $n++;
        }
    }
    return $n;
}

function stageFullDistinctGroupMembers(array $p, string $group, string $filter = 'member'): bool {
    $names = [];
    foreach (['left', 'center', 'right'] as $slot) {
        $mbr = $p['stage'][$slot] ?? null;
        if (!$mbr) return false;
        if (!cardMatchesGroup($mbr, $group, $filter)) return false;
        $n = $mbr['name_en'] ?? $mbr['name'] ?? '';
        if ($n === '' || isset($names[$n])) return false;
        $names[$n] = true;
    }
    return count($names) === 3;
}

function stageHasOtherMember(array $p, string $excludeId): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (($mbr['instance_id'] ?? '') === $excludeId) continue;
        return true;
    }
    return false;
}

function stageIsFull(array $p): bool {
    foreach (['left', 'center', 'right'] as $slot) {
        if (empty($p['stage'][$slot])) return false;
    }
    return true;
}

/**
 * Stage Member cost for "higher cost" comparisons. With $state/$pid this is the effective
 * cost (printed + Live-temp bonuses such as Kosuzu's +6, #264); without them, printed cost.
 */
function stageCostForComparison(array $member, ?array $state, ?string $pid): int {
    if ($state !== null && $pid !== null) {
        return getEffectiveStageMemberCost($state, $pid, $member);
    }
    return intval($member['cost'] ?? 0);
}

function stageHasHigherCostMember(array $p, array $self, string $excludeId = '', ?array $state = null, ?string $pid = null): bool {
    $selfCost = stageCostForComparison($self, $state, $pid);
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) continue;
        if (stageCostForComparison($mbr, $state, $pid) > $selfCost) return true;
    }
    return false;
}

function centerMemberHasHighestCost(array $p, array $member, string $slot, ?array $state = null, ?string $pid = null): bool {
    if ($slot !== 'center') return false;
    $cost = stageCostForComparison($member, $state, $pid);
    foreach ($p['stage'] as $s => $mbr) {
        if (!$mbr || $s === $slot) continue;
        if (stageCostForComparison($mbr, $state, $pid) > $cost) return false;
    }
    return true;
}

function memberLiveStartAbilitiesNegated(array $member): bool {
    return !empty($member['live_start_negated']);
}

function yellCardsHaveBladeHeart(array $yellCards): bool {
    foreach ($yellCards as $yc) {
        if (!empty($yc['blade_hearts'])) return true;
    }
    return false;
}

function countDistinctNamedOnStage(array $p, array $names): int {
    // Match via cardMatchesNames so JP ability names (Bubble Rise #245) hit
    // name_en Stage Members and vice versa — not name_en-only string compare.
    $found = [];
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) {
            continue;
        }
        foreach ($names as $n) {
            $n = (string)$n;
            if ($n === '') {
                continue;
            }
            if (cardMatchesNames($mbr, [$n])) {
                $found[$n] = true;
            }
        }
    }
    return count($found);
}

/**
 * Queue an area-move auto pass to run after the current pending_prompt clears.
 * Used so a Wait pick (bp4 Tomari) does not drop a Center-leave choose (pb2 Tomari) (#160).
 *
 * @param array{pid?:string,iid?:string,from?:string,skip_bp2?:bool} $item
 */
function queueDeferredAutoAreaMove(array &$state, array $item): void {
    $iid = (string)($item['iid'] ?? '');
    $pid = (string)($item['pid'] ?? '');
    if ($iid === '' || $pid === '') {
        return;
    }
    if (!isset($state['_deferred_area_move_abilities']) || !is_array($state['_deferred_area_move_abilities'])) {
        $state['_deferred_area_move_abilities'] = [];
    }
    foreach ($state['_deferred_area_move_abilities'] as $existing) {
        if (!is_array($existing)) {
            continue;
        }
        if (($existing['pid'] ?? '') === $pid
            && ($existing['iid'] ?? '') === $iid
            && (($existing['from'] ?? '') === ($item['from'] ?? ''))
            && !empty($existing['skip_bp2']) === !empty($item['skip_bp2'])) {
            return;
        }
    }
    $state['_deferred_area_move_abilities'][] = [
        'pid' => $pid,
        'iid' => $iid,
        'from' => (string)($item['from'] ?? ''),
        'skip_bp2' => !empty($item['skip_bp2']),
    ];
}

/** Resolve queued area-move autos after a prompt finishes (see finishPromptEffects). */
function flushDeferredAutoAreaMoves(array $state): array {
    while (empty($state['pending_prompt'])
        && !empty($state['_deferred_area_move_abilities'])
        && is_array($state['_deferred_area_move_abilities'])) {
        $item = array_shift($state['_deferred_area_move_abilities']);
        if ($state['_deferred_area_move_abilities'] === []) {
            unset($state['_deferred_area_move_abilities']);
        }
        if (!is_array($item)) {
            continue;
        }
        $pid = (string)($item['pid'] ?? '');
        $iid = (string)($item['iid'] ?? '');
        $from = (string)($item['from'] ?? '');
        if ($pid === '' || $iid === '') {
            continue;
        }
        if (!empty($item['skip_bp2'])) {
            $state = resolveAreaMoveEnterAutos($state, $pid, $iid, $from);
        } else {
            $state = resolveAutoAreaMoveAbilities($state, $pid, $iid, $from);
        }
    }
    return $state;
}

/**
 * Resolve area-move autos now, or queue if a prompt is already pending.
 * Swap paths must use this for the second Member so Wait picks do not skip Center-leave (#160).
 */
function resolveOrDeferAutoAreaMoveAbilities(
    array $state,
    string $pid,
    string $memberInstanceId,
    string $fromSlot = ''
): array {
    if ($memberInstanceId === '') {
        return $state;
    }
    if (!empty($state['pending_prompt'])) {
        queueDeferredAutoAreaMove($state, [
            'pid' => $pid,
            'iid' => $memberInstanceId,
            'from' => $fromSlot,
            'skip_bp2' => false,
        ]);
        return $state;
    }
    return resolveAutoAreaMoveAbilities($state, $pid, $memberInstanceId, $fromSlot);
}

/**
 * On-enter / auto Wait (and sibling) effects for a Member that already moved.
 * BP2 Center-move observer hooks are handled separately in resolveAutoAreaMoveAbilities.
 */
function resolveAreaMoveEnterAutos(
    array $state,
    string $pid,
    string $memberInstanceId,
    string $fromSlot = ''
): array {
    $p = &$state['players'][$pid];
    foreach ($p['stage'] as $slot => &$member) {
        if (!$member || ($member['instance_id'] ?? '') !== $memberInstanceId) {
            continue;
        }
        $member['moved_this_turn'] = true;
        spBp2ApplyMovedByGroupEffect($member, $state);
        foreach ($member['abilities'] ?? [] as $idx => $ab) {
            $trigger = $ab['trigger'] ?? '';
            $type = $ab['type'] ?? '';
            if ($trigger === 'on_enter_or_auto'
                && ($type === 'wait_opp_max_original_hearts' || $type === 'wait_opp_max_original_blade')) {
                $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                $p['stage'][$slot] = $member;
                $pickAb = $ab;
                if ($type === 'wait_opp_max_original_blade') {
                    $pickAb = array_merge($ab, [
                        'max_original_blade' => intval(
                            $ab['max_original_blade'] ?? $ab['max_original_blades'] ?? 3
                        ),
                        'pick_count' => intval($ab['pick_count'] ?? 1),
                    ]);
                    unset($pickAb['max_original_hearts']);
                } else {
                    $pickAb = array_merge($ab, [
                        'max_original_hearts' => intval($ab['max_original_hearts'] ?? 3),
                        'pick_count' => intval($ab['pick_count'] ?? 1),
                    ]);
                }
                return beginWaitOpponentStagePick(
                    $state,
                    $pid,
                    $mName,
                    $pickAb,
                    $memberInstanceId,
                    ($state['phase'] ?? '') === 'live_start_effects'
                );
            }
            if ($trigger !== 'auto') {
                continue;
            }
            if ($type === 'auto_area_move_energy_wait') {
                if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) {
                    continue;
                }
                if (putEnergyFromDeckInWait($p, $state, $pid)) {
                    markAbilityUsed($member, $idx);
                    $p['stage'][$slot] = $member;
                    $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] put 1 Energy into Wait (area move).");
                }
                continue;
            }
            if ($type === 'auto_area_move_wr_live') {
                if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) {
                    continue;
                }
                $cfg = wrPickCfgFromAbility($ab);
                $cfg['filter'] = 'live';
                if (!isset($cfg['max_live_score'])) {
                    $cfg['max_live_score'] = intval($ab['max_live_score'] ?? 3);
                }
                $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                $added = addFromWaitingRoomWithChoice(
                    $state,
                    $pid,
                    $member,
                    $ab,
                    ['slot' => $slot, 'ability_index' => $idx],
                    $cfg,
                    1
                );
                if ($added === null) {
                    $p['stage'][$slot] = $member;
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] choose a Live card from Waiting Room (area move).");
                    return $state;
                }
                if ($added > 0) {
                    if (!empty($ab['once_per_turn'])) {
                        markAbilityUsed($member, $idx);
                    }
                    $p['stage'][$slot] = $member;
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] added 1 Live card from Waiting Room (area move).");
                }
                continue;
            }
            if ($type === 'blade_if_entered_or_moved') {
                if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) {
                    continue;
                }
                // Tomari / Kanon / Keke / Sumire (SD2): "this card gains 1 <color> heart", not a Blade (#307).
                if (!empty($ab['heart_color'])) {
                    addBonusHeartsToMember($member, [['color' => (string)$ab['heart_color'], 'count' => 1]]);
                    if (!empty($ab['once_per_turn'])) {
                        markAbilityUsed($member, $idx);
                    }
                    $p['stage'][$slot] = $member;
                    $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        " — [$mName] gained 1 " . ucfirst((string)$ab['heart_color']) . ' heart (moved).');
                    continue;
                }
                $state = applyModifierEffect($state, $pid, [
                    'type'   => 'blade_bonus',
                    'amount' => intval($ab['amount'] ?? 1),
                ], $member);
                if (!empty($ab['once_per_turn'])) {
                    markAbilityUsed($member, $idx);
                }
                $p['stage'][$slot] = $member;
                $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] gained +" . intval($ab['amount'] ?? 1) . ' Blade (moved).');
                continue;
            }
            $state = sBp5ResolveAutoAreaMove($state, $pid, $member, $slot, $idx, $ab);
            $state = spBp5OnAutoAreaMove($state, $pid, $member, $idx, $ab);
            if ($type === 'auto_area_move_draw') {
                $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
                $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] drew $drawn (area move).");
            }
        }
        $p['stage'][$slot] = $member;
        break;
    }
    unset($member);
    return $state;
}

function resolveAutoAreaMoveAbilities(array $state, string $pid, string $memberInstanceId, string $fromSlot = ''): array {
    $p = &$state['players'][$pid];
    if ($fromSlot === '') {
        $fromSlot = findMemberSlot($p, $memberInstanceId) ?? '';
    }
    foreach ($p['stage'] as $slot => &$member) {
        if (!$member || ($member['instance_id'] ?? '') !== $memberInstanceId) {
            continue;
        }
        $member['moved_this_turn'] = true;
        spBp2ApplyMovedByGroupEffect($member, $state);
        $toSlot = findMemberSlot($p, $memberInstanceId) ?? $slot;
        $fromSlotEffective = $fromSlot !== '' ? $fromSlot : ($member['moved_from_slot'] ?? $toSlot);
        unset($member['moved_from_slot']);
        $p['stage'][$toSlot] = $member;
        // PL!SP-bp7-008 Shiki: activate when moving while in Wait. Was only wired into
        // BP7-specific Position/Formation helpers, so general swaps/position-change
        // never fired the Auto (#161).
        if ($fromSlotEffective !== '' && $fromSlotEffective !== $toSlot
            && function_exists('bp7ResolveAutoOnAreaMove')) {
            $state = bp7ResolveAutoOnAreaMove($state, $pid, [
                ['id' => $memberInstanceId, 'slot' => $toSlot],
            ]);
        }
        // Center-move observers (pb2 Tomari choose) before Wait picks (bp4 Tomari).
        // Early Wait return used to skip spBp2OnMemberAreaMove entirely (#160).
        $state = spBp2OnMemberAreaMove($state, $pid, $memberInstanceId, $fromSlotEffective, $toSlot);
        if (!empty($state['pending_prompt'])) {
            queueDeferredAutoAreaMove($state, [
                'pid' => $pid,
                'iid' => $memberInstanceId,
                'from' => $fromSlotEffective,
                'skip_bp2' => true,
            ]);
            spBp2ClearEffectAreaMove($state);
            return $state;
        }
        $state = resolveAreaMoveEnterAutos($state, $pid, $memberInstanceId, $fromSlotEffective);
        break;
    }
    unset($member);
    spBp2ClearEffectAreaMove($state);
    return $state;
}

function resolveEnergyPlacedAbilities(array $state, string $pid): array {
    foreach ($state['players'][$pid]['stage'] as $member) {
        if (!$member) continue;
        foreach ($member['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') !== 'continuous') continue;
            if (($ab['type'] ?? '') !== 'hearts_on_energy_placed') continue;
            addBonusHeartsToModifier($state, $pid, $ab['hearts'] ?? []);
            $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$mName] gained bonus hearts (Energy placed).");
        }
    }
    return $state;
}

function putWrGroupMemberToEmptyStage(array &$p, string $group, int $maxCost, int $turn = 1): ?array {
    foreach (['left', 'center', 'right'] as $slot) {
        if (!empty($p['stage'][$slot])) continue;
        foreach ($p['waiting_room'] as $i => $c) {
            if (!cardMatchesWrPick($c, ['group' => $group, 'filter' => 'member', 'max_cost' => $maxCost])) {
                continue;
            }
            $member = $c;
            array_splice($p['waiting_room'], $i, 1);
            clearMemberWait($member);
            $member['entered_turn'] = $turn;
            $p['stage'][$slot] = $member;
            return ['member' => $member, 'slot' => $slot];
        }
    }
    return null;
}

function countDistinctYellMembers(array $yellCards, string $group = ''): int {
    $names = [];
    foreach ($yellCards as $c) {
        if (($c['card_type'] ?? '') !== 'メンバー') continue;
        if ($group !== '' && !cardInGroup($c, $group)) continue;
        $label = $c['name_en'] ?? $c['name'] ?? '';
        if ($label !== '') $names[$label] = true;
    }
    return count($names);
}

function memberBladeHeartCount(array $member): int {
    $n = 0;
    foreach ($member['blade_hearts'] ?? [] as $bh) {
        $type = is_string($bh) ? $bh : ($bh['type'] ?? $bh['color'] ?? '');
        $type = strtolower(trim((string)$type));
        if (in_array($type, ['all2', 'all_2', 'b_heart07', 'heart07'], true)) {
            $n += 2;
        } elseif ($type !== '' && $type !== 'draw' && $type !== 'score') {
            $n += 1;
        }
    }
    return $n;
}

function applyOnEnterSideEffect(
    array $state,
    string $pid,
    array &$p,
    string $name,
    array $ab,
    string $slot
): array {
    $slots = $ab['slots'] ?? [];
    if (!empty($slots) && !in_array($slot, $slots, true)) {
        return $state;
    }
    $effect = $ab['effect'] ?? [];
    if (empty($effect)) return $state;
    return resolveAbilityEffect($state, $pid, ['name_en' => $name, 'name' => $name], $effect, [
        'slot'  => $slot,
        'phase' => 'on_enter',
    ]);
}

function countOtherSubunitOnStage(array $p, string $subunit, string $excludeId = ''): int {
    $n = 0;
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if ($excludeId !== '' && ($mbr['instance_id'] ?? '') === $excludeId) continue;
        // Use cardMatchesSubunit — catalog mixes half-width ! and full-width ！
        // on Mira-Cra Park! (Megumi bp2-006 Always would otherwise never count).
        if (cardMatchesSubunit($mbr, $subunit)) $n++;
    }
    return $n;
}

const CARD_SPECIAL_HEART_DRAW = 'icon_draw.png';
const CARD_SPECIAL_HEART_SCORE = 'icon_score.png';

/** Draw icon on a Yell-revealed card (blade heart and/or printed yell draw icon). */
function cardYellDrawIconCount(array $card): int {
    $n = 0;
    foreach ($card['blade_hearts'] ?? [] as $bh) {
        if (is_string($bh) && $bh === 'draw') {
            $n++;
            continue;
        }
        if (is_array($bh) && ($bh['type'] ?? '') === 'draw') {
            $n += max(1, intval($bh['count'] ?? 1));
        }
    }
    if (!empty($card['yell_draw_icon']) || ($card['special_heart'] ?? '') === CARD_SPECIAL_HEART_DRAW) {
        $n++;
    }
    return $n;
}

/** Score icon on a Yell-revealed card (blade heart and/or printed yell score icon). */
function cardYellScoreIconCount(array $card): int {
    $n = 0;
    foreach ($card['blade_hearts'] ?? [] as $bh) {
        if (is_string($bh) && $bh === 'score') {
            $n++;
            continue;
        }
        if (is_array($bh) && ($bh['type'] ?? '') === 'score') {
            $n += max(1, intval($bh['count'] ?? 1));
        }
    }
    if (!empty($card['yell_score_icon']) || ($card['special_heart'] ?? '') === CARD_SPECIAL_HEART_SCORE) {
        $n++;
    }
    return $n;
}

function countYellScoreIcons(array $yellCards): int {
    $n = 0;
    foreach ($yellCards as $yc) {
        $n += cardYellScoreIconCount($yc);
    }
    return $n;
}

function countYellDrawIcons(array $yellCards): int {
    $n = 0;
    foreach ($yellCards as $yc) {
        $n += cardYellDrawIconCount($yc);
    }
    return $n;
}

function successZoneHasSubunit(array $p, string $subunit): bool {
    foreach ($p['success_lives'] ?? [] as $c) {
        if (cardMatchesSubunit($c, $subunit)) return true;
    }
    return false;
}

function lookRevealSubunit(array &$p, int $look, string $subunit): int {
    $top = array_splice($p['main_deck'], 0, min($look, count($p['main_deck'])));
    $picked = 0;
    foreach ($top as $c) {
        if ($picked < 1 && cardMatchesSubunit($c, $subunit)) {
            $p['hand'][] = $c;
            $picked++;
        } else {
            $p['waiting_room'][] = $c;
        }
    }
    return $picked;
}

function activateSubunitMembers(array &$p, string $subunit, int $max): int {
    $n = 0;
    foreach ($p['stage'] as &$mbr) {
        if ($n >= $max) break;
        if (!$mbr || !cardMatchesSubunit($mbr, $subunit)) continue;
        if (memberIsInWait($mbr)) {
            clearMemberWait($mbr);
            $n++;
            continue;
        }
        if ($mbr['active'] ?? true) continue;
        $mbr['active'] = true;
        $n++;
    }
    unset($mbr);
    return $n;
}

function activateMembersByEffect(array &$state, array &$p, int $max, string $group = ''): int {
    if (!empty($state['block_effect_member_activate'])) {
        return 0;
    }
    return activateMembersForPlayer($p, $max, $group);
}

function waitOpponentStageByOriginalHearts(
    array &$state,
    string $oppId,
    int $maxHearts,
    ?int $pickCount = null,
    ?string $effectSourcePid = null,
    bool $activeOnly = false
): int {
    $waited = 0;
    foreach ($state['players'][$oppId]['stage'] as &$mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (memberHeartCount($mbr) > $maxHearts) continue;
        if ($pickCount !== null && $waited >= $pickCount) break;
        $snap = memberSnapshot($mbr);
        waitMember($mbr, $state);
        if ($effectSourcePid) {
            $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
        }
        $waited++;
    }
    unset($mbr);
    return $waited;
}

function waitOpponentStageByOriginalBlades(
    array &$state,
    string $oppId,
    int $maxBlades,
    ?int $pickCount = null,
    ?string $effectSourcePid = null,
    bool $activeOnly = false
): int {
    $waited = 0;
    $bp7Waited = [];
    foreach ($state['players'][$oppId]['stage'] as &$mbr) {
        if (!$mbr) continue;
        if (memberIsInWait($mbr)) continue;
        if ($activeOnly && !memberIsActiveForGame($mbr)) continue;
        if (intval($mbr['blade'] ?? 0) > $maxBlades) continue;
        if ($effectSourcePid !== null && bp7ProtectedFromOppWait($state, $oppId, $mbr)) continue;
        if ($pickCount !== null && $waited >= $pickCount) break;
        $snap = memberSnapshot($mbr);
        waitMember($mbr, $state);
        if ($effectSourcePid) {
            $state = resolveAutomaticOpponentWaitEffects($state, $effectSourcePid, $snap);
        }
        $bp7Waited[] = $snap;
        $waited++;
    }
    unset($mbr);
    foreach ($bp7Waited as $snap) {
        $state = bp7ResolveAutoOnAllyWait($state, $oppId, $snap);
    }
    return $waited;
}

function countStageMembers(array $p): int {
    return count(array_filter($p['stage'] ?? [], fn($m) => (bool)$m));
}

/**
 * Position Change 1 Member into another area (swap if occupied). Does not Activate.
 */
function applyStagePositionChange(array $state, string $pid, string $fromSlot, string $toSlot, array $effectSource = []): array {
    $slots = ['left', 'center', 'right'];
    if (!in_array($fromSlot, $slots, true) || !in_array($toSlot, $slots, true) || $fromSlot === $toSlot) {
        throw new Exception('Choose a different Stage area');
    }
    $p = &$state['players'][$pid];
    $mover = $p['stage'][$fromSlot] ?? null;
    if (!$mover) {
        throw new Exception('Choose a Member to Position Change');
    }
    if ($effectSource !== [] && function_exists('spBp2MarkEffectAreaMove')) {
        spBp2MarkEffectAreaMove($state, $effectSource);
    }
    $other = $p['stage'][$toSlot] ?? null;
    $mover['moved_this_turn'] = true;
    $mover['moved_from_slot'] = $fromSlot;
    $p['stage'][$toSlot] = $mover;
    $p['stage'][$fromSlot] = $other;
    if ($other) {
        $other['moved_this_turn'] = true;
        $other['moved_from_slot'] = $toSlot;
        $p['stage'][$fromSlot] = $other;
        $state = resolveOrDeferAutoAreaMoveAbilities($state, $pid, $other['instance_id'] ?? '', $toSlot);
    }
    $state = resolveOrDeferAutoAreaMoveAbilities($state, $pid, $mover['instance_id'] ?? '', $fromSlot);
    if ($effectSource !== [] && function_exists('spBp2ClearEffectAreaMove')) {
        spBp2ClearEffectAreaMove($state);
    }
    return $state;
}

/**
 * Every group a card counts as: its printed group plus extra_groups. Three-in-one crossover Members
 * (LL-bpN-001, e.g. Ayumu & Kanon & Kaho) belong to the group of each character on the card (#311).
 *
 * @return list<string>
 */
function cardGroupList($card): array {
    if (!is_array($card)) {
        return [];
    }
    $g = (string)($card['group'] ?? '');
    $list = $g !== '' ? [$g] : [];
    $extra = $card['extra_groups'] ?? null;
    if ($extra === null) {
        $no = (string)($card['card_no'] ?? '');
        // Cards in a game may be stubs without the catalog field; only crossover prints carry extra groups.
        if ($no !== '' && str_starts_with($no, 'LL-bp') && function_exists('tcgCatalogCardByNo')) {
            $base = tcgCatalogCardByNo($no);
            $extra = is_array($base) ? ($base['extra_groups'] ?? null) : null;
        }
    }
    if (is_array($extra)) {
        foreach ($extra as $x) {
            if (is_string($x) && $x !== '' && !in_array($x, $list, true)) {
                $list[] = $x;
            }
        }
    }
    return $list;
}

/** True when the card counts as a member of $group ('' = the card has no group at all). */
function cardInGroup($card, $group): bool {
    $group = (string)$group;
    $printed = is_array($card) ? (string)($card['group'] ?? '') : '';
    if ($group === '') {
        return $printed === '';
    }
    if ($printed === $group) {
        return true;
    }
    return in_array($group, cardGroupList($card), true);
}

function cardMatchesGroup(array $card, string $group, string $filter = ''): bool {
    if ($group !== '' && !cardInGroup($card, $group)) return false;
    if ($filter === 'member') return isMemberCard($card);
    if ($filter === 'live') return isLiveTypeCard($card);
    return true;
}

function groupPromptLabel(string $group): string {
    return match ($group) {
        'Sunshine'   => 'Aqours',
        'Superstar'  => 'Liella!',
        'Hasunosora' => 'Hasunosora',
        'Nijigasaki' => 'Nijigasaki',
        default      => $group !== '' ? $group : 'matching',
    };
}

function countOptionalNamedDiscardMatches(array $p, array $ab, string $sourceId): int {
    $names = $ab['names'] ?? [];
    $n = 0;
    foreach ($p['hand'] ?? [] as $c) {
        if (cardMatchesNames($c, $names)
            || (($ab['include_self'] ?? false) && ($c['instance_id'] ?? '') === $sourceId)) {
            $n++;
        }
    }
    return $n;
}

function cardMatchesWrPick(array $card, array $cfg): bool {
    $subunit = $cfg['subunit'] ?? '';
    if ($subunit !== '' && !cardMatchesSubunit($card, $subunit)) return false;
    $group = $cfg['group'] ?? '';
    $filter = $cfg['filter'] ?? '';
    if ($filter === '') {
        return $subunit !== '' || cardMatchesGroup($card, $group, '');
    }
    if (!cardMatchesGroup($card, $group, $filter)) return false;
    if (!empty($cfg['blade_heart_color'])
        && !cardHasBladeHeartColor($card, (string)$cfg['blade_heart_color'])) {
        return false;
    }
    if (!empty($cfg['heart_color'])
        && !memberHasHeartColor($card, (string)$cfg['heart_color'])) {
        return false;
    }
    $heartColors = $cfg['heart_colors'] ?? [];
    if (!empty($heartColors) && is_array($heartColors)) {
        $ok = false;
        foreach ($heartColors as $hc) {
            if (memberHasHeartColor($card, (string)$hc)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return false;
        }
    }
    if (!empty($cfg['require_score_icon']) && cardYellScoreIconCount($card) < 1) {
        return false;
    }
    if (($filter === 'member' || ($card['card_type'] ?? '') === 'メンバー')
        && isset($cfg['max_cost'])) {
        return intval($card['cost'] ?? 0) <= intval($cfg['max_cost']);
    }
    if (($filter === 'member' || ($card['card_type'] ?? '') === 'メンバー')
        && isset($cfg['min_cost'])) {
        return intval($card['cost'] ?? 0) >= intval($cfg['min_cost']);
    }
    if (($filter === 'live' || ($card['card_type'] ?? '') === 'ライブ')
        && isset($cfg['max_live_score'])) {
        return liveCardCharacteristicScore($card) <= intval($cfg['max_live_score']);
    }
    if (($filter === 'live' || ($card['card_type'] ?? '') === 'ライブ')
        && isset($cfg['min_live_score'])) {
        return liveCardCharacteristicScore($card) >= intval($cfg['min_live_score']);
    }
    if (isset($cfg['min_required_hearts'])
        && ($filter === 'live' || ($card['card_type'] ?? '') === 'ライブ')) {
        $min = intval($cfg['min_required_hearts']);
        $color = (string)($cfg['min_required_heart_color'] ?? '');
        if ($color !== '') {
            return countRequiredHeartsOfColor($card, $color) >= $min;
        }
        return countRequiredHearts($card) >= $min;
    }
    if (isset($cfg['min_score']) && ($filter === 'live' || ($card['card_type'] ?? '') === 'ライブ')) {
        return liveCardCharacteristicScore($card) >= intval($cfg['min_score']);
    }
    return true;
}

function filterYellPoolForAbility(array $pool, array $ab): array {
    return array_values(array_filter($pool, fn($c) => cardMatchesYellPick($c, $ab)));
}

function cardMatchesYellPick(array $card, array $cfg): bool {
    $subunit = $cfg['subunit'] ?? '';
    if ($subunit !== '' && !cardMatchesSubunit($card, $subunit)) return false;
    $filter = $cfg['filter'] ?? 'member';
    if ($filter === 'any') {
        return true;
    }
    if ($filter === 'member_or_live') {
        if (($card['card_type'] ?? '') === 'メンバー') {
            return intval($card['cost'] ?? 0) <= intval($cfg['max_member_cost'] ?? 99);
        }
        if (($card['card_type'] ?? '') === 'ライブ') {
            return liveCardCharacteristicScore($card) <= intval($cfg['max_live_score'] ?? 99);
        }
        return false;
    }
    if (!cardMatchesGroup($card, $cfg['group'] ?? '', $filter)) return false;
    if ($filter === 'member' || ($card['card_type'] ?? '') === 'メンバー') {
        // Fusion Crust etc. encode the cap as max_member_cost; also honor max_cost (#241).
        $maxCost = null;
        if (isset($cfg['max_member_cost'])) {
            $maxCost = intval($cfg['max_member_cost']);
        } elseif (isset($cfg['max_cost'])) {
            $maxCost = intval($cfg['max_cost']);
        }
        if ($maxCost !== null && intval($card['cost'] ?? 0) > $maxCost) {
            return false;
        }
        if (isset($cfg['min_cost']) && intval($card['cost'] ?? 0) < intval($cfg['min_cost'])) {
            return false;
        }
    }
    return true;
}

/** Blade heart icons are stored as plain colors ("yellow") or {type|color: …} entries. */
function cardHasBladeHeartColor(array $card, string $color): bool {
    if ($color === '') {
        return true;
    }
    foreach ($card['blade_hearts'] ?? [] as $bh) {
        if (is_string($bh)) {
            if ($bh === $color || $bh === 'all') return true;
            continue;
        }
        if (is_array($bh)) {
            $c = (string)($bh['color'] ?? $bh['type'] ?? '');
            if ($c === $color || $c === 'all') return true;
        }
    }
    return false;
}

function memberHasHeartColor(array $card, string $color): bool {
    if (($card['card_type'] ?? '') !== 'メンバー') return false;
    foreach ($card['hearts'] ?? [] as $h) {
        $c = $h['color'] ?? '';
        if ($c === $color || $c === 'any') return true;
    }
    return false;
}

function memberHasAnyHeart(array $card): bool {
    if (($card['card_type'] ?? '') !== 'メンバー') return false;
    foreach ($card['hearts'] ?? [] as $h) {
        if (($h['color'] ?? '') !== '') return true;
    }
    return false;
}

function countStageGroupMembers(array $p, string $group): int {
    $n = 0;
    foreach ($p['stage'] ?? [] as $mbr) {
        if ($mbr && cardInGroup($mbr, $group)) {
            $n++;
        }
    }
    return $n;
}

function wrHasLiveNameContains(array $p, string $needle): bool {
    foreach ($p['waiting_room'] ?? [] as $c) {
        if (($c['card_type'] ?? '') !== 'ライブ') continue;
        $label = $c['name_en'] ?? $c['name'] ?? '';
        if ($needle !== '' && str_contains($label, $needle)) {
            return true;
        }
    }
    return false;
}

function cardNameMatchesList(array $card, array $names): bool {
    $label = $card['name_en'] ?? $card['name'] ?? '';
    foreach ($names as $n) {
        if ($n !== '' && ($label === $n || str_contains($label, $n))) {
            return true;
        }
    }
    return false;
}

function countPrintedMemberHearts(array $member): int {
    $n = 0;
    foreach ($member['hearts'] ?? [] as $h) {
        $n += intval($h['count'] ?? 1);
    }
    return $n;
}

function countTotalMemberHearts(array $member): int {
    return countPrintedMemberHearts($member) + memberBonusHeartCount($member);
}

function stageHasMemberWithExtraHearts(array $p): bool {
    foreach ($p['stage'] as $mbr) {
        if (!$mbr) continue;
        if (countTotalMemberHearts($mbr) > countPrintedMemberHearts($mbr)) return true;
    }
    return false;
}

function validateSameGroupDiscard(array $p, array $ids, int $need): bool {
    if (count($ids) !== $need) return false;
    $groups = [];
    foreach ($p['hand'] as $c) {
        if (!in_array($c['instance_id'] ?? '', $ids, true)) continue;
        $g = $c['group'] ?? '';
        if ($g === '') return false;
        $groups[$g] = ($groups[$g] ?? 0) + 1;
    }
    if (array_sum($groups) !== $need) return false;
    foreach ($groups as $count) {
        if ($count === $need) return true;
    }
    return false;
}

function countWrGroup(array $p, string $group): int {
    return count(array_filter(
        $p['waiting_room'] ?? [],
        fn($c) => cardInGroup($c, $group)
    ));
}

function listWrMembersByMaxCost(array $p, int $maxCost): array {
    return array_values(array_filter(
        $p['waiting_room'] ?? [],
        fn($c) => ($c['card_type'] ?? '') === 'メンバー' && intval($c['cost'] ?? 0) <= $maxCost
    ));
}

function listEmptyStageSlots(array $p): array {
    $slots = [];
    foreach (['left', 'center', 'right'] as $slot) {
        if (empty($p['stage'][$slot])) {
            $slots[] = $slot;
        }
    }
    return $slots;
}

/** Place a chosen WR Member into an empty Stage area in Wait (and optionally block further entries). */
function putChosenWrMemberToEmptyStageWait(
    array &$p,
    string $cardId,
    string $slot,
    array $state,
    bool $blockSlotEntries = true
): ?array {
    if ($slot === '' || !empty($p['stage'][$slot])) {
        return null;
    }
    foreach ($p['waiting_room'] as $i => $c) {
        if (($c['instance_id'] ?? '') !== $cardId) {
            continue;
        }
        if (($c['card_type'] ?? '') !== 'メンバー') {
            return null;
        }
        $member = $c;
        array_splice($p['waiting_room'], $i, 1);
        waitMember($member, $state);
        $member['entered_turn'] = intval($state['turn'] ?? 1);
        $member['entered_from_wr'] = true;
        unset($member['entered_from_hand'], $member['entered_via_baton']);
        if ($blockSlotEntries) {
            $member['blocks_slot_entries'] = true;
        }
        $p['stage'][$slot] = $member;
        return ['member' => $member, 'slot' => $slot];
    }
    return null;
}

function putWrMemberToEmptyStageWait(array &$p, int $maxCost, ?array $state = null): ?array {
    $emptySlots = listEmptyStageSlots($p);
    $eligible = listWrMembersByMaxCost($p, $maxCost);
    if (empty($emptySlots) || empty($eligible)) {
        return null;
    }
    $state = $state ?? ['turn' => 1];
    return putChosenWrMemberToEmptyStageWait(
        $p,
        (string)($eligible[0]['instance_id'] ?? ''),
        $emptySlots[0],
        $state,
        true
    );
}

function activateSubunitFromWait(
    array &$p,
    string $subunit,
    ?array &$state = null,
    ?string $pid = null,
    ?array $effectSource = null
): int {
    $n = 0;
    foreach ($p['stage'] as &$mbr) {
        if (!$mbr || !cardMatchesSubunit($mbr, $subunit)) {
            continue;
        }
        if (!memberIsInWait($mbr)) {
            continue;
        }
        if ($state !== null && $pid !== null && function_exists('plMusePb2ActivateFromWait')) {
            if (plMusePb2ActivateFromWait($state, $pid, $mbr, $effectSource)) {
                $n++;
            }
        } else {
            clearMemberWait($mbr);
            $n++;
        }
    }
    unset($mbr);
    return $n;
}

function addFromWaitingRoomFiltered(array &$p, string $group, string $filter, int $count, ?int $maxCost = null, array $extra = []): int {
    $picked = [];
    $rest = [];
    $cfg = array_merge(['group' => $group, 'filter' => $filter], $extra);
    if ($maxCost !== null) {
        $cfg['max_cost'] = $maxCost;
    }
    foreach ($p['waiting_room'] as $c) {
        if (count($picked) < $count && cardMatchesWrPick($c, $cfg)) {
            $picked[] = $c;
        } else {
            $rest[] = $c;
        }
    }
    if (empty($picked)) return 0;
    $p['waiting_room'] = $rest;
    // Safety net for Lives that retained Live Start bumps in WR (#155).
    $p['hand'] = array_merge($p['hand'], liveCardsRestorePrintedScores($picked));
    return count($picked);
}

function hydrateWrCardForPick(array &$card): void {
    mergeCardCatalogFields($card);
}

function hasWrLiveWithMinHearts(array $p, int $minHearts, string $color = ''): bool {
    foreach ($p['waiting_room'] ?? [] as $c) {
        if (($c['card_type'] ?? '') !== 'ライブ') {
            continue;
        }
        if ($color !== '') {
            if (countRequiredHeartsOfColor($c, $color) >= $minHearts) {
                return true;
            }
        } elseif (countRequiredHearts($c) >= $minHearts) {
            return true;
        }
    }
    return false;
}

function activatedAbilityRequiresStageSlot(array $ab): bool {
    $type = $ab['type'] ?? '';
    if (!empty($ab['center_only'])) {
        return true;
    }
    static $types = [
        'leave_stage_add_from_wr',
        'leave_play_named_from_hand_stack_energy',
        'wait_self_only',
        'wait_self_activate_energy',
        'wait_self_discard_add_wr_live',
        'wait_self_add_wr',
        'wait_self_choose_heart',
        'wait_self_discard_draw',
        'wait_self_draw_discard',
        'wait_self_draw_discard_activate',
        'wait_self_draw_discard_if_stage_names',
        'wait_self_discard_reveal_until',
        'wait_self_energy_wait',
        'wait_pick_member_grant_live_score',
        'activated_swap_area_member',
        'pay_leave_stage_play_wr_member',
        'reveal_live_opp_discard_or_blade',
        'shuffle_named_from_waiting',
        'pay_energy_opp_pick_hand_reveal',
        'activated_pay_discard_add_wr_live',
        'hand_discard_for_stage_blade',
        'wait_self_only',
    ];
    if (in_array($type, $types, true)) {
        return true;
    }
    foreach (['wait_self_', 'leave_stage', 'leave_play', 'activated_swap', 'pay_leave_stage'] as $prefix) {
        if (str_starts_with($type, $prefix)) {
            return true;
        }
    }
    return false;
}

function listWrMemberActivatableAbilities(array $p, array $member): array {
    $choices = [];
    foreach ($member['abilities'] ?? [] as $idx => $ab) {
        if (($ab['trigger'] ?? '') !== 'activated') {
            continue;
        }
        if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $idx)) {
            continue;
        }
        if (empty($ab['from_wr_only']) && activatedAbilityRequiresStageSlot($ab)) {
            continue;
        }
        if (activatedAbilityWrBlockReason($p, $ab) !== null) {
            continue;
        }
        $choices[] = ['index' => $idx, 'ability' => $ab];
    }
    return $choices;
}

function activatedAbilityWrBlockReason(array $p, array $ab): ?string {
    $type = $ab['type'] ?? '';
    switch ($type) {
        case 'shuffle_named_from_waiting':
            $names = $ab['names'] ?? [];
            foreach ($p['waiting_room'] ?? [] as $c) {
                if (($c['card_type'] ?? '') === 'メンバー' && cardMatchesNames($c, $names)) {
                    return null;
                }
            }
            return 'no matching Members in Waiting Room.';

        case 'discard_hand_add_live_from_wr':
            if (!empty($ab['group'])) {
                $need = max(1, intval($ab['count'] ?? 1));
                $cfg = ['group' => $ab['group'] ?? '', 'filter' => $ab['filter'] ?? 'live'];
                if (wrPickMatchCount($p, $cfg, $need) >= $need) {
                    return null;
                }
                return 'no matching Live card in Waiting Room.';
            }
            if (hasWrLiveWithMinHearts(
                $p,
                intval($ab['min_required_hearts'] ?? 3),
                (string)($ab['min_required_heart_color'] ?? '')
            )) {
                return null;
            }
            return 'no matching Live card in Waiting Room.';

        case 'discard_add_from_wr':
            $need = max(1, intval($ab['count'] ?? 1));
            $cfg = [
                'group'  => $ab['group'] ?? '',
                'filter' => $ab['filter'] ?? 'member',
            ];
            if (wrPickMatchCount($p, $cfg, $need) >= $need) {
                return null;
            }
            $filter = $cfg['filter'] ?? 'member';
            if ($filter === 'live') {
                return 'no matching Live card in Waiting Room.';
            }
            return 'no matching card in Waiting Room.';

        case 'discard_cost_add_live_subunit':
        case 'wait_self_discard_add_wr_live':
        case 'activated_pay_discard_add_wr_live':
        case 'optional_stack_energy_add_wr_live':
            $need = max(1, intval($ab['count'] ?? 1));
            $cfg = [
                'group'  => $ab['group'] ?? ($type === 'activated_pay_discard_add_wr_live' || $type === 'optional_stack_energy_add_wr_live' ? 'Nijigasaki' : ''),
                'filter' => $ab['filter'] ?? 'live',
            ];
            if ($type === 'optional_stack_energy_add_wr_live') {
                $cfg['group'] = $ab['group'] ?? 'Nijigasaki';
            }
            if (wrPickMatchCount($p, $cfg, $need) >= $need) {
                return null;
            }
            return 'no matching Live card in Waiting Room.';

        case 'activated_discard_add_wr_scored_live':
            $cfg = [
                'group'     => $ab['group'] ?? 'Sunshine',
                'filter'    => 'live',
                'min_score' => intval($ab['min_score'] ?? 1),
            ];
            if (wrPickMatchCount($p, $cfg, 1) >= 1) {
                return null;
            }
            return 'no scored Live card in Waiting Room.';

        case 'wait_self_add_wr':
            $need = max(1, intval($ab['count'] ?? 1));
            $cfg = ['group' => $ab['group'] ?? '', 'filter' => $ab['filter'] ?? ''];
            if (($cfg['filter'] ?? '') === '' && ($cfg['group'] ?? '') === '') {
                if (count($p['waiting_room'] ?? []) >= $need) {
                    return null;
                }
            } elseif (wrPickMatchCount($p, $cfg, $need) >= $need) {
                return null;
            }
            return 'no matching card in Waiting Room.';

        case 'activated_wait_printemps_live_from_wr': {
            $subunit = (string)($ab['subunit'] ?? 'Printemps');
            foreach ($p['waiting_room'] ?? [] as $c) {
                if ($c && isLiveTypeCard($c) && cardMatchesSubunit($c, $subunit)) {
                    return null;
                }
            }
            return 'no Printemps Live card in Waiting Room.';
        }

        case 'leave_stage_add_from_wr':
            $cfg = wrPickCfgForLeaveStageAbility($ab);
            if (wrPickMatchCount($p, $cfg, 1) >= 1) {
                return null;
            }
            return 'no matching card in Waiting Room.';

        case 'leave_stage_add_live_activate_per_success_group':
            $cfg = [
                'group' => $ab['group'] ?? "μ's",
                'filter' => $ab['filter'] ?? 'live',
            ];
            if (wrPickMatchCount($p, $cfg, 1) >= 1) {
                return null;
            }
            return 'no matching Live card in Waiting Room.';

        case 'pay_energy_add_from_wr':
            $need = max(1, intval($ab['count'] ?? 1));
            $cfg = ['group' => $ab['group'] ?? '', 'filter' => $ab['filter'] ?? 'member'];
            if (isset($ab['max_cost'])) {
                $cfg['max_cost'] = intval($ab['max_cost']);
            }
            if (isset($ab['max_live_score'])) {
                $cfg['max_live_score'] = intval($ab['max_live_score']);
            }
            if (wrPickMatchCount($p, $cfg, $need) >= $need) {
                return null;
            }
            return 'no matching card in Waiting Room.';

        case 'pay_energy_add_live_zone_from_wr':
            if (liveZoneCount($p['live_zone'] ?? []) >= 3) {
                return 'Live storage is full.';
            }
            $cfg = ['group' => $ab['group'] ?? '', 'filter' => $ab['filter'] ?? 'live'];
            if (isset($ab['max_live_score'])) {
                $cfg['max_live_score'] = intval($ab['max_live_score']);
            }
            if (wrPickMatchCount($p, $cfg, 1) >= 1) {
                return null;
            }
            return 'no matching Live card in Waiting Room.';

        case 'pay_energy_play_wr_empty':
            $hasEmpty = false;
            foreach (['left', 'center', 'right'] as $targetSlot) {
                if (empty($p['stage'][$targetSlot])) {
                    $hasEmpty = true;
                    break;
                }
            }
            if (!$hasEmpty) {
                return 'no empty Stage area.';
            }
            foreach (['left', 'center', 'right'] as $targetSlot) {
                if (!empty($p['stage'][$targetSlot])) {
                    continue;
                }
                foreach ($p['waiting_room'] ?? [] as $c) {
                    if (cardMatchesWrPick($c, [
                        'filter'   => 'member',
                        'max_cost' => intval($ab['max_cost'] ?? 2),
                        'group'    => $ab['group'] ?? '',
                        'subunit'  => $ab['subunit'] ?? '',
                    ])) {
                        return null;
                    }
                }
            }
            return 'no matching Member in Waiting Room.';

        case 'pay_leave_stage_play_wr_member':
        case 'activated_leave_play_wr_same_slot':
            $cfg = [
                'filter'  => 'member',
                'group'   => $ab['group'] ?? '',
                'subunit' => $ab['subunit'] ?? '',
            ];
            if (isset($ab['max_cost'])) {
                $cfg['max_cost'] = intval($ab['max_cost']);
            }
            if (wrPickMatchCount($p, $cfg, 1) >= 1) {
                return null;
            }
            return 'no matching Member in Waiting Room.';

        case 'leave_play_named_from_hand_stack_energy':
            $names = $ab['names'] ?? [];
            $maxCost = intval($ab['max_cost'] ?? 13);
            foreach ($p['hand'] ?? [] as $c) {
                if (($c['card_type'] ?? '') !== 'メンバー') {
                    continue;
                }
                if (intval($c['cost'] ?? 0) > $maxCost) {
                    continue;
                }
                if (cardMatchesNames($c, $names)) {
                    return null;
                }
            }
            return 'no matching Member in hand.';

        // You Watanabe PL!S-bp7-005 — needs hand cards + another On Enter ally (#321).
        case 'activated_discard_trigger_on_enter_self_and_other': {
            $need = max(1, intval($ab['discard'] ?? 2));
            if (count($p['hand'] ?? []) < $need) {
                return "not enough cards in hand (need $need).";
            }
            $group = $ab['group'] ?? '';
            $withEnter = 0;
            foreach ($p['stage'] ?? [] as $mbr) {
                if (!$mbr) {
                    continue;
                }
                if ($group !== '' && !cardMatchesGroup($mbr, $group, 'member')) {
                    continue;
                }
                if (!empty(getAbilitiesByTrigger($mbr, 'on_enter'))) {
                    $withEnter++;
                }
            }
            if ($withEnter < 2) {
                return 'no other eligible Member with an [On Enter] ability.';
            }
            return null;
        }

        default:
            return null;
    }
}

function fizzleActivatedAbilityNoWr(array $state, string $pid, array $member, string $detail): array {
    $name = $member['name_en'] ?? $member['name'] ?? 'Member';
    $state = addLog($state, $state['players'][$pid]['name'] .
        ' — [' . $name . '] ' . $detail);
    $state['seq']++;
    return $state;
}

function takeWrMemberToStageSlot(array &$p, array $cfg, string $slot, string $preferInstanceId = ''): ?array {
    $pickIdx = null;
    $pickCard = null;
    foreach ($p['waiting_room'] as $i => $c) {
        if (!cardMatchesWrPick($c, array_merge($cfg, ['filter' => 'member']))) {
            continue;
        }
        if ($preferInstanceId !== '' && ($c['instance_id'] ?? '') !== $preferInstanceId) {
            continue;
        }
        $pickIdx = $i;
        $pickCard = $c;
        break;
    }
    // If a preferred id was requested but missing/invalid, do not silently take another card.
    if ($preferInstanceId !== '' && $pickCard === null) {
        return null;
    }
    if ($pickCard === null) {
        foreach ($p['waiting_room'] as $i => $c) {
            if (!cardMatchesWrPick($c, array_merge($cfg, ['filter' => 'member']))) {
                continue;
            }
            $pickIdx = $i;
            $pickCard = $c;
            break;
        }
    }
    if ($pickCard === null || $pickIdx === null) {
        return null;
    }
    $member = $pickCard;
    array_splice($p['waiting_room'], $pickIdx, 1);
    mergeCardCatalogFields($member);
    // Appearing via skill is not Wait — clear in_wait (active=true alone is not enough).
    clearMemberWait($member);
    $member['entered_turn'] = intval($member['entered_turn'] ?? 0);
    $p['stage'][$slot] = $member;
    return $member;
}

function autoDiscardFromHand(array &$p, int $count): int {
    $n = 0;
    while ($n < $count && !empty($p['hand'])) {
        $p['waiting_room'][] = array_shift($p['hand']);
        $n++;
    }
    return $n;
}

function cardDisplayName(array $card): string {
    return $card['name_en'] ?? $card['name'] ?? 'a card';
}

function cardLogArticle(array $card): string {
    $type = $card['card_type'] ?? '';
    if ($type === 'ライブ') {
        return 'a Live card';
    }
    if ($type === 'メンバー') {
        return 'a Member card';
    }
    if ($type === 'エネルギー') {
        return 'an Energy card';
    }
    return 'a card';
}

function effectLogDrewDetail(array $card): array {
    // Owner sees the card name; opponent must not learn type (hand is private).
    return [
        'drew ' . cardDisplayName($card) . '.',
        'drew a card.',
    ];
}

function effectLogPutWrDetail(array $card): array {
    return [
        'put ' . cardDisplayName($card) . ' into the Waiting Room.',
        'put ' . cardLogArticle($card) . ' into the Waiting Room.',
    ];
}

function redactEffectDetailForOpponent(string $detail): string {
    $rules = [
        '/\bdrew [^.]+\./' => 'drew a card.',
        '/\bput [^.]+ into the Waiting Room\./' => 'put a card into the Waiting Room.',
        // Reveal is public: do not redact card names from "revealed …" log lines.
        '/\badded [^.]+ from Waiting Room to hand\./' => 'added a card from Waiting Room to hand.',
        '/\badded [^.]+ on top of deck\./' => 'added a card on top of deck.',
        '/\bdiscarded [^.]+\./' => 'discarded a card.',
    ];
    foreach ($rules as $pattern => $replacement) {
        $detail = preg_replace($pattern, $replacement, $detail);
    }
    return $detail;
}

function logEffectDraw(array $state, string $pid, string $sourceName, array $card, array $anim = []): array {
    [$detail, $detailPublic] = effectLogDrewDetail($card);
    return logEffectStep($state, $pid, $sourceName, $detail, $anim, $detailPublic);
}

function logEffectPutWr(array $state, string $pid, string $sourceName, array $card, array $anim = []): array {
    [$detail, $detailPublic] = effectLogPutWrDetail($card);
    return logEffectStep($state, $pid, $sourceName, $detail, $anim, $detailPublic);
}

function addEffectLog(
    array $state,
    string $pid,
    string $sourceName,
    string $detailPrivate,
    ?string $detailPublic = null,
    array $anim = []
): array {
    $prefix = $state['players'][$pid]['name'] . ' — [' . $sourceName . '] ';
    if ($detailPublic === null) {
        $detailPublic = redactEffectDetailForOpponent($detailPrivate);
    }
    $opts = [];
    if ($detailPublic !== $detailPrivate) {
        $opts = ['owner' => $pid, 'msg_public' => $prefix . $detailPublic];
    }
    return addLog($state, $prefix . $detailPrivate, 'effect', $anim, $opts);
}

function playerChoiceLabelText(array $choice): string {
    $label = trim($choice['label'] ?? '');
    $effect = $choice['effect'] ?? [];
    $type = $effect['type'] ?? '';
    if ($type === 'draw_and_discard') {
        $draw = intval($effect['draw'] ?? 1);
        $discard = intval($effect['discard'] ?? 1);
        return 'Draw ' . $draw . ' card' . ($draw === 1 ? '' : 's') .
            ' and put ' . $discard . ' card' . ($discard === 1 ? '' : 's') .
            ' from your hand into the Waiting Room.';
    }
    if ($type === 'wait_opponent_stage_max_cost') {
        $max = intval($effect['max_cost'] ?? 2);
        $pick = isset($effect['pick_count']) ? intval($effect['pick_count']) : null;
        if ($pick === 1) {
            return 'Put 1 opponent Stage Member with cost ' . $max . ' or less into Wait.';
        }
        return 'Put all opponent Stage Members with cost ' . $max . ' or less into Wait.';
    }
    if ($type === 'look_top_optional_wr') {
        $who = ($effect['target'] ?? '') === 'opponent' ? "opponent's" : 'your';
        return 'Look at the top card of ' . $who .
            ' deck. You may put it into the Waiting Room.';
    }
    if ($type === 'look_deck_top_arrange') {
        $look = intval($effect['look'] ?? 2);
        $who = ($effect['target'] ?? '') === 'opponent' ? "opponent's" : 'your';
        return 'Look at the top ' . $look . ' card' . ($look === 1 ? '' : 's') . ' of ' . $who .
            ' deck. Put any number on top in any order; send the rest to the Waiting Room.';
    }
    if ($type === 'activate_one_member') {
        return 'Activate 1 Member on your Stage.';
    }
    if ($type === 'activate_energy') {
        $count = intval($effect['count'] ?? 1);
        return 'Activate ' . $count . ' Energy.';
    }
    return $label !== '' ? $label : 'Choose this option';
}

function buildPlayerChoicePromptFields(array $ab): array {
    $labels = [];
    foreach ($ab['choices'] ?? [] as $choice) {
        $labels[] = playerChoiceLabelText(is_array($choice) ? $choice : []);
    }
    $prompt = trim($ab['prompt'] ?? '');
    if ($prompt === '' || $prompt === 'Choose an effect:') {
        $prompt = 'Choose one:';
    }
    return ['prompt' => $prompt, 'choice_labels' => $labels];
}

function buildOpponentTextAnswerPromptFields(array $ab): array {
    return [
        'prompt'        => trim($ab['prompt'] ?? 'What do you like?'),
        'outcome_hints' => opponentTextAnswerOutcomeHints($ab),
    ];
}

function opponentTextAnswerOutcomeHints(array $ab): array {
    $promptKey = trim($ab['prompt'] ?? '');
    if ($promptKey === 'What do you like?') {
        return [
            'Chocolate mint, strawberry flavor, or cookies & cream → each player puts 1 card from hand into the Waiting Room.',
            '"You" → each player draws 1 card.',
            'Anything else → all Stage Members gain +1 Blade until this Live ends.',
        ];
    }
    $hints = [];
    foreach ($ab['choices'] ?? [] as $key => $choice) {
        $label = playerChoiceLabelText(is_array($choice) ? $choice : []);
        if ($key === 'other') {
            $hints[] = 'Anything else → ' . $label;
        } else {
            $hints[] = $label;
        }
    }
    return $hints;
}

function normalizeAnswerText(string $raw): string {
    $s = mb_strtolower(trim($raw), 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}\s&]/u', ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return trim($s);
}

function classifyAiScreamAnswer(string $raw): string {
    $s = normalizeAnswerText($raw);
    if ($s === '' && trim($raw) === '') {
        return 'other';
    }

    if (preg_match('/^(あなた|きみ|君|アナタ)/u', trim($raw))) {
        return 'you';
    }
    if (preg_match('/^(you|u|yu|youu|yuo|yoo|anata|kimi)$/u', $s)) {
        return 'you';
    }
    if (mb_strlen($s) <= 16 && preg_match('/\byou\b/u', $s)) {
        return 'you';
    }

    if (preg_match('/チョコミント|ストロベリー|クッキー/u', $raw)) {
        return 'choco_mint';
    }

    $flavorNeedles = [
        'chocominto', 'chocomint', 'choco mint', 'chocolate mint', 'mint choco', 'mint chocolate',
        'chocmint', 'choc mint', 'cho co mint', 'chocolatemint',
        'strawberry', 'straw berry', 'strawberry flavor', 'strawberry flavour',
        'ichigo', 'cookies and cream', 'cookie and cream', 'cookies n cream', 'cookies cream',
        'cookie cream', 'cookies & cream', 'oreo',
    ];
    foreach ($flavorNeedles as $needle) {
        if ($needle !== '' && mb_strpos($s, $needle) !== false) {
            return 'choco_mint';
        }
    }

    return 'other';
}

function classifyOpponentTextAnswer(array $ab, string $raw): string {
    $prompt = trim($ab['prompt'] ?? '');
    if ($prompt === 'What do you like?') {
        return classifyAiScreamAnswer($raw);
    }
    $batch99 = batch99ClassifyTextAnswer($ab, $raw);
    if ($batch99 !== null) {
        return $batch99;
    }
    return 'other';
}

function opponentTextAnswerOutcomeLabel(array $choiceEntry): string {
    $effect = is_array($choiceEntry) ? ($choiceEntry['effect'] ?? []) : [];
    $type = $effect['type'] ?? '';
    if ($type === 'both_discard_hand') {
        return 'each player puts 1 card from hand into the Waiting Room';
    }
    if ($type === 'both_draw') {
        return 'each player draws 1 card';
    }
    if ($type === 'both_stages_blade_bonus') {
        $amt = intval($effect['amount'] ?? 1);
        return 'all Stage Members gain +' . $amt . ' Blade until this Live ends';
    }
    return playerChoiceLabelText(is_array($choiceEntry) ? $choiceEntry : []);
}

function logOpponentMembersWaitedOutcome(
    array $state,
    string $ownerPid,
    string $srcName,
    int $waited,
    int $maxCost,
    string $mode = 'cost'
): array {
    $prefix = $state['players'][$ownerPid]['name'] . ' — [' . $srcName . '] ';
    $thresh = match ($mode) {
        'blade' => 'original Blade ≤' . $maxCost,
        'hearts' => 'printed hearts ≤' . $maxCost,
        default => 'cost ≤' . $maxCost,
    };
    if ($waited > 0) {
        return addLog($state, $prefix . "put $waited opponent Stage Member" .
            ($waited === 1 ? '' : 's') . " into Wait ($thresh).");
    }
    return addLog($state, $prefix .
        "no opponent Stage Members matched ($thresh); none put into Wait.");
}

function applyDrawThenDiscard(
    array $state,
    string $pid,
    array &$p,
    string $name,
    int $draw,
    int $discard,
    array $extra = []
): array {
    $drawnCards = drawCardInstances($p, $draw);
    foreach ($drawnCards as $c) {
        $state = logEffectDraw($state, $pid, $name, $c,
            [animSpec($c['instance_id'], 'main_deck', 'hand', $pid)]);
    }
    if ($draw > 0 && empty($drawnCards)) {
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — [$name] could not draw (deck empty).");
    }
    if ($discard > 0 && !empty($p['hand'])) {
        return startEffectDiscardHandPrompt($state, $pid, $name, $discard, '', $extra);
    }
    if ($discard > 0 && empty($p['hand'])) {
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — [$name] drew " . count($drawnCards) . ' but had no cards in hand to discard.');
    }
    return $state;
}

function applyChoiceEffect(array $state, string $owner, array &$ownerP, array $effect, array $prompt): array {
    $srcName = $prompt['source_name'] ?? 'Member';
    $type = $effect['type'] ?? '';

    if ($type === 'both_discard_hand') {
        $discarded = ['p1' => 0, 'p2' => 0];
        $emptyHand = [];
        foreach (['p1', 'p2'] as $id) {
            $pl = &$state['players'][$id];
            if (!empty($pl['hand'])) {
                $c = array_shift($pl['hand']);
                $pl['waiting_room'][] = $c;
                $discarded[$id]++;
                $state = logEffectPutWr($state, $id, 'Live Start', $c,
                    [animSpec($c['instance_id'], 'hand', 'waiting_room', $id)]);
            } else {
                $emptyHand[] = $state['players'][$id]['name'];
            }
        }
        unset($pl);
        $total = $discarded['p1'] + $discarded['p2'];
        $srcTag = $srcName !== 'Member' ? "[$srcName] " : '';
        if ($total > 0) {
            $state = addLog($state, $srcTag . 'Both players put ' . $total . ' card' .
                ($total === 1 ? '' : 's') . ' from hand into the Waiting Room (' .
                $state['players']['p1']['name'] . ': ' . $discarded['p1'] . ', ' .
                $state['players']['p2']['name'] . ': ' . $discarded['p2'] . ').');
        } else {
            $state = addLog($state, $srcTag . 'Neither player had cards in hand to put into the Waiting Room.');
        }
        if (!empty($emptyHand)) {
            $names = implode(' and ', $emptyHand);
            $state = addLog($state, $srcTag . $names .
                (count($emptyHand) === 1 ? ' had no card in hand to discard.' : ' had no cards in hand to discard.'));
        }
        return $state;
    }
    if ($type === 'both_draw') {
        $drawn = ['p1' => 0, 'p2' => 0];
        foreach (['p1', 'p2'] as $id) {
            $drawnCards = drawCardInstances($state['players'][$id], intval($effect['count'] ?? 1));
            $drawn[$id] = count($drawnCards);
            foreach ($drawnCards as $c) {
                $state = logEffectDraw($state, $id, 'Live Start', $c,
                    [animSpec($c['instance_id'], 'main_deck', 'hand', $id)]);
            }
        }
        $total = $drawn['p1'] + $drawn['p2'];
        $srcTag = $srcName !== 'Member' ? "[$srcName] " : '';
        if ($total > 0) {
            $state = addLog($state, $srcTag . 'Both players drew (' .
                $state['players']['p1']['name'] . ': ' . $drawn['p1'] . ', ' .
                $state['players']['p2']['name'] . ': ' . $drawn['p2'] . ').');
        } else {
            $state = addLog($state, $srcTag . 'Neither player could draw (deck empty).');
        }
        return $state;
    }
    if ($type === 'both_stages_blade_bonus') {
        $state = applyModifierEffect($state, $owner, $effect);
        return addLog($state, 'Both players\' Stage Members gain +' .
            intval($effect['amount'] ?? 1) . ' Blade until this Live ends.');
    }
    if ($type === 'draw_and_discard') {
        return applyDrawThenDiscard(
            $state,
            $owner,
            $ownerP,
            $srcName,
            intval($effect['draw'] ?? 1),
            intval($effect['discard'] ?? 1)
        );
    }
    if ($type === 'wait_opponent_stage_max_cost') {
        return beginWaitOpponentStagePick(
            $state,
            $owner,
            $srcName,
            $effect,
            $prompt['source_id'] ?? '',
            ($state['phase'] ?? '') === 'live_start_effects' || !empty($prompt['live_start'])
        );
    }
    if ($type === 'look_top_optional_wr') {
        $target = ($effect['target'] ?? '') === 'opponent'
            ? (($owner === 'p1') ? 'p2' : 'p1')
            : $owner;
        $pl = &$state['players'][$target];
        if (empty($pl['main_deck'])) {
            return addLog($state, $state['players'][$owner]['name'] .
                ' — [' . $srcName . '] looked at deck top (empty).');
        }
        $top = $pl['main_deck'][0];
        $label = cardDisplayName($top);
        $summary = cardPromptSummary($top);
        $state['pending_prompt'] = [
            'type'          => 'look_top_optional_wr',
            'owner'         => $owner,
            'responder'     => $owner,
            'target'        => $target,
            'source_name'   => $srcName,
            'top_card'      => $summary,
            // prompt-look-cards UI reads looked_cards / look_cards (not top_card) (#258).
            'looked_cards'  => [$summary],
            'prompt'        => "Looked at $label on top of " .
                ($target === $owner ? 'your' : "opponent's") .
                ' deck. Put it into the Waiting Room?',
            'choices'       => ['yes', 'no'],
            'choice_labels' => ['Yes — Put in WR', 'No — Leave on top'],
        ];
        $state = addLog($state, $state['players'][$owner]['name'] .
            " — [$srcName] looked at deck top ($label).");
        return $state;
    }
    if ($type === 'look_deck_top_arrange') {
        $target = ($effect['target'] ?? '') === 'opponent'
            ? (($owner === 'p1') ? 'p2' : 'p1')
            : $owner;
        $pl = &$state['players'][$target];
        $look = intval($effect['look'] ?? 2);
        $top = array_splice($pl['main_deck'], 0, min($look, count($pl['main_deck'])));
        if (empty($top)) {
            return addLog($state, $state['players'][$owner]['name'] .
                ' — [' . $srcName . '] looked at deck top (empty).');
        }
        return startSurveilArrangePrompt($state, $owner, $srcName, $top, [
            'target' => $target,
        ]);
    }
    if ($type !== '') {
        $sourceId = $prompt['source_id'] ?? '';
        $source = ($sourceId !== '')
            ? (findLiveStartSourceCard($state, $owner, $sourceId)
                ?? findSourceCard($state, $owner, $sourceId))
            : null;
        if (!$source) {
            $source = ['name_en' => $srcName, 'name' => $srcName];
            if ($sourceId !== '') {
                $source['instance_id'] = $sourceId;
            }
        }
        $phase = ($state['phase'] ?? '') === 'live_start_effects' ? 'live_start' : 'choice';
        return resolveAbilityEffect($state, $owner, $source, $effect, ['phase' => $phase]);
    }
    return $state;
}

function animSpec(string $iid, string $from, string $to, string $pid, array $extra = []): array {
    return array_merge([
        'iid'  => $iid,
        'from' => $from,
        'to'   => $to,
        'pid'  => $pid,
    ], $extra);
}

function liveZoneSlotOf(array $card, int $fallbackIndex = 0): int {
    if (isset($card['live_slot']) && $card['live_slot'] >= 0 && $card['live_slot'] <= 2) {
        return intval($card['live_slot']);
    }
    return max(0, min(2, $fallbackIndex));
}

function countLiveCardsInZone(array $zone): int {
    return count(array_filter($zone, fn($c) => $c && isLiveTypeCard($c)));
}

function liveZoneCount(array $zone): int {
    $n = 0;
    foreach ($zone as $c) {
        if (!empty($c['instance_id'])) {
            $n++;
        }
    }
    return $n;
}

function liveZoneOccupiedSlots(array $zone): array {
    $used = [];
    foreach ($zone as $i => $c) {
        if (empty($c['instance_id'])) {
            continue;
        }
        $used[liveZoneSlotOf($c, $i)] = true;
    }
    return $used;
}

function liveZoneSlotIsEmpty(array $zone, int $slot): bool {
    if ($slot < 0 || $slot > 2) {
        return false;
    }
    $used = liveZoneOccupiedSlots($zone);
    return empty($used[$slot]);
}

function liveZoneFirstEmptySlot(array $zone): int {
    $used = liveZoneOccupiedSlots($zone);
    for ($s = 0; $s < 3; $s++) {
        if (empty($used[$s])) {
            return $s;
        }
    }
    return -1;
}

function liveZoneDiscardAnims(array $zone, string $pid): array {
    $anims = [];
    foreach ($zone as $li => $c) {
        if (empty($c['instance_id'])) {
            continue;
        }
        $anims[] = animSpec($c['instance_id'], 'live', 'waiting_room', $pid, [
            'from_index' => liveZoneSlotOf($c, $li),
        ]);
    }
    return $anims;
}

function logEffectStep(
    array $state,
    string $pid,
    string $sourceName,
    string $detail,
    array $anim = [],
    ?string $detailPublic = null
): array {
    $prefix = $state['players'][$pid]['name'] . ' — [' . $sourceName . '] ';
    if ($detailPublic === null) {
        $detailPublic = redactEffectDetailForOpponent($detail);
    }
    $opts = [];
    if ($detailPublic !== $detail) {
        $opts = ['owner' => $pid, 'msg_public' => $prefix . $detailPublic];
    }
    return addLog($state, $prefix . $detail, 'effect', $anim, $opts);
}

function resolveOnLeaveStageAbilities(array $state, string $pid, array &$member, array $ctx = []): array {
    $p = &$state['players'][$pid];
    mergeCardCatalogFields($member);
    $returned = returnStackedEnergyOnLeave($p, $member);
    if ($returned > 0) {
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — $returned Energy under [$mName] returned to the Energy deck.");
    }
    // BP07 authors its leave triggers as `trigger: auto`, so they are not in on_leave_stage.
    $state = bp7ResolveOnLeaveAbilities($state, $pid, $member, $ctx);
    $abilities = getAbilitiesByTrigger($member, 'on_leave_stage');
    if (empty($abilities)) {
        return $state;
    }
    $state = logAbilityChain($state, $pid, $member, 'on_leave_stage');
    foreach ($abilities as $ab) {
        $state = resolveAbilityEffect($state, $pid, $member, $ab, array_merge(['phase' => 'on_leave_stage'], $ctx));
        if (!empty($state['pending_prompt'])) {
            break;
        }
    }
    return $state;
}

// applyModifierEffect — see src/Game/LiveModifiers.php

// resumeLiveStartEffectPhase — see src/Game/LiveStartEffects.php

function beginWaitOpponentStagePick(
    array $state,
    string $owner,
    string $srcName,
    array $effect,
    string $sourceId = '',
    bool $liveStart = false
): array {
    $opp = ($owner === 'p1') ? 'p2' : 'p1';
    // Remember the effect source Member/Live so opp-Wait autos (AA Maki) can
    // verify subunit after the pick prompt clears (#251).
    if ($sourceId !== '' && function_exists('findSourceCard')) {
        $srcCard = findSourceCard($state, $owner, $sourceId);
        if (is_array($srcCard)) {
            $state['_wait_effect_source'] = $srcCard;
        }
    }
    $byBlade = array_key_exists('max_original_blade', $effect)
        || array_key_exists('max_original_blades', $effect);
    $byHearts = array_key_exists('max_original_hearts', $effect);
    $maxCost = intval($effect['max_cost'] ?? 9);
    $maxBlade = intval($effect['max_original_blade'] ?? $effect['max_original_blades'] ?? 2);
    $maxHearts = intval($effect['max_original_hearts'] ?? 3);
    $pickCount = isset($effect['pick_count']) ? intval($effect['pick_count']) : null;
    $activeOnly = !empty($effect['active_only']);
    // "Your opponent puts … into Wait" → opponent picks which of their Members.
    // Default "Put 1 opponent Stage Member … into Wait" → effect controller picks.
    $oppChooses = !empty($effect['opp_chooses']);
    if ($byBlade) {
        $members = listOppStageMembersByMaxOriginalBlade($state, $opp, $maxBlade, $activeOnly);
        $thresholdLabel = "original Blade ≤$maxBlade";
        $logMode = 'blade';
        $logMax = $maxBlade;
    } elseif ($byHearts) {
        $members = listOppStageMembersByMaxOriginalHearts($state, $opp, $maxHearts, $activeOnly);
        $thresholdLabel = "printed hearts ≤$maxHearts";
        $logMode = 'hearts';
        $logMax = $maxHearts;
    } else {
        $members = listOppStageMembersByMaxCost($state, $opp, $maxCost, $activeOnly);
        $thresholdLabel = "cost ≤$maxCost";
        $logMode = 'cost';
        $logMax = $maxCost;
    }
    $excludeSubunit = (string)($effect['exclude_subunit'] ?? '');
    if ($excludeSubunit !== '') {
        $members = waitPickFilterExcludedSubunit($members, $state, $opp, $excludeSubunit);
    }
    $showThreshold = ($byBlade && $maxBlade < 99)
        || ($byHearts && $maxHearts < 99)
        || (!$byBlade && !$byHearts && $maxCost < 99);
    if (empty($members)) {
        $state = logOpponentMembersWaitedOutcome(
            $state,
            $owner,
            $srcName,
            0,
            $logMax,
            $logMode
        );
        return finishAfterBranchChoicePrompt($state, [
            'live_start' => $liveStart,
            'source_id' => $sourceId,
            'source_name' => $srcName,
        ]);
    }
    // No pick_count = wait all matching (legacy / "put all … into Wait").
    if ($pickCount === null) {
        if ($byBlade) {
            $waited = waitOpponentStageByOriginalBlades($state, $opp, $maxBlade, null, $owner, $activeOnly);
        } elseif ($byHearts) {
            $waited = waitOpponentStageByOriginalHearts($state, $opp, $maxHearts, null, $owner, $activeOnly);
        } else {
            $waited = waitOpponentStageByCost($state, $opp, $maxCost, null, $owner, $activeOnly);
        }
        $state = logOpponentMembersWaitedOutcome(
            $state,
            $owner,
            $srcName,
            $waited,
            $logMax,
            $logMode
        );
        return finishAfterBranchChoicePrompt($state, [
            'live_start' => $liveStart,
            'source_id' => $sourceId,
            'source_name' => $srcName,
        ]);
    }
    $pickCount = max(1, $pickCount);
    // Exactly one legal target → auto-resolve (including "up to N" picks like Eli / Izumi).
    // Always open the pick, even with one candidate (player input / immersion).
    if ($oppChooses) {
        if ($pickCount > 1) {
            $prompt = $activeOnly
                ? "Choose up to $pickCount active Member(s) on your Stage to put into Wait."
                : "Choose up to $pickCount Member(s) on your Stage to put into Wait.";
            if ($showThreshold) {
                $prompt = $activeOnly
                    ? "Choose up to $pickCount active Member(s) on your Stage with $thresholdLabel to put into Wait."
                    : "Choose up to $pickCount Member(s) on your Stage with $thresholdLabel to put into Wait.";
            }
        } else {
            $prompt = $activeOnly
                ? 'Choose 1 active Member on your Stage to put into Wait.'
                : 'Choose 1 Member on your Stage to put into Wait.';
            if ($showThreshold) {
                $prompt = $activeOnly
                    ? "Choose 1 active Member on your Stage with $thresholdLabel to put into Wait."
                    : "Choose 1 Member on your Stage with $thresholdLabel to put into Wait.";
            }
        }
        $responder = $opp;
    } elseif ($pickCount > 1) {
        $prompt = $activeOnly
            ? "Choose up to $pickCount active opponent Stage Member(s)"
            : "Choose up to $pickCount opponent Stage Member(s)";
        if ($showThreshold) {
            $prompt .= " ($thresholdLabel)";
        }
        $prompt .= ' to put into Wait.';
        $responder = $owner;
    } else {
        $upToOne = !empty($effect['up_to']);
        if ($activeOnly) {
            $prompt = $upToOne
                ? 'Choose up to 1 active opponent Stage Member'
                : 'Choose 1 active opponent Stage Member';
        } else {
            $prompt = $upToOne
                ? 'Choose up to 1 opponent Stage Member'
                : 'Choose 1 opponent Stage Member';
        }
        if ($showThreshold) {
            $prompt .= " ($thresholdLabel)";
        }
        $prompt .= ' to put into Wait.';
        $responder = $owner;
    }
    $state['pending_prompt'] = [
        'type'          => 'wait_opponent_stage_pick',
        'step'          => 'pick_opp_wait',
        'owner'         => $owner,
        'responder'     => $responder,
        'opp'           => $opp,
        'opp_chooses'   => $oppChooses,
        'source_id'     => $sourceId,
        'source_instance_id' => $sourceId,
        'source_name'   => $srcName,
        'live_start'    => $liveStart,
        'prompt'        => $prompt,
        'candidates'    => $members,
        'max_cost'      => ($byBlade || $byHearts) ? 99 : $maxCost,
        'max_original_blade' => $byBlade ? $maxBlade : null,
        'max_original_hearts' => $byHearts ? $maxHearts : null,
        'pick_count'    => $pickCount,
        'up_to'         => $pickCount > 1 || !empty($effect['up_to']),
        'ability'       => $effect,
    ];
    $state['seq']++;
    return $state;
}

function abilityTriggerLabel(string $trigger): string {
    return match ($trigger) {
        'on_enter'               => 'On Enter',
        'on_enter_or_live_start' => 'On Enter / Live Start',
        'live_start'             => 'Live Start',
        'live_success'           => 'Live Success',
        'on_leave_stage'         => 'Leave Stage',
        'activated'              => 'Activated',
        'continuous'             => 'Always',
        default                  => ucfirst(str_replace('_', ' ', $trigger)),
    };
}

function logAbilityChain(array $state, string $pid, array $source, string $trigger): array {
    $name = $source['name_en'] ?? $source['name'] ?? 'Card';
    return addLog(
        $state,
        $state['players'][$pid]['name'] . ' — [' . $name . '] ' . abilityTriggerLabel($trigger) . ':',
        'effect'
    );
}

// markMemberDualEnterLiveStartFired, shouldSkipDualEnterLiveStartAtLiveStart — see src/Game/LiveStartEffects.php

function resolveOnEnterAbilities(array $state, string $pid, array $member, string $slot = ''): array {
    notifyMemberEnteredStage($state, $pid, $member);
    // Stage copies often carry stale/stripped ability IR from older decks — sync from catalog
    // before On Enter (Live Start already does this; skipping here left Kanan discard without draw).
    mergeCardCatalogFields($member);
    $oracleKeys = ['abilities', 'text', 'text_jp', 'text_es', 'text_ko', 'card_no'];
    $iid = (string)($member['instance_id'] ?? '');
    if ($slot !== '' && isset($state['players'][$pid]['stage'][$slot])) {
        foreach ($oracleKeys as $k) {
            if (array_key_exists($k, $member)) {
                $state['players'][$pid]['stage'][$slot][$k] = $member[$k];
            }
        }
        $member = $state['players'][$pid]['stage'][$slot];
    } elseif ($iid !== '') {
        foreach (['left', 'center', 'right'] as $s) {
            $m = $state['players'][$pid]['stage'][$s] ?? null;
            if (!$m || ($m['instance_id'] ?? '') !== $iid) {
                continue;
            }
            foreach ($oracleKeys as $k) {
                if (array_key_exists($k, $member)) {
                    $state['players'][$pid]['stage'][$s][$k] = $member[$k];
                }
            }
            $member = $state['players'][$pid]['stage'][$s];
            $slot = $s;
            break;
        }
    }
    $abilities = getAbilitiesByTrigger($member, 'on_enter');
    $state = continueOnEnterAbilityList($state, $pid, $member, $slot, $abilities, true);
    // Auto-on-other-enter must run for every Stage enter, even when the entering Member
    // has no On Enter abilities (e.g. SD Kaho with only Automatic/on-leave text).
    $state = hsResolveAutoOnOtherMemberEnter($state, $pid, $member);
    $state = hsPb1ExtendAutoOnOtherMemberEnter($state, $pid, $member);
    $state = bp7ResolveOnEnterAutos($state, $pid, $member);
    // "When a Member enters your Stage" listeners (Ai cost-10 draw, enter counts, …) must run
    // for every entry — Waiting Room / deck / effect placements too, not only hand plays (#330).
    return nijiOnMemberEntered($state, $pid, $member);
}

/**
 * Resolve a list of On Enter abilities in order. When one opens a prompt, stash the
 * rest on _resume_on_enter_abilities so finishPromptEffects can continue (#256).
 */
function continueOnEnterAbilityList(
    array $state,
    string $pid,
    array $member,
    string $slot,
    array $abilities,
    bool $logChain = false
): array {
    if (empty($abilities)) {
        return $state;
    }
    if ($logChain) {
        $state = logAbilityChain($state, $pid, $member, 'on_enter');
    }
    $list = array_values($abilities);
    for ($i = 0, $n = count($list); $i < $n; $i++) {
        $state = resolveAbilityEffect($state, $pid, $member, $list[$i], [
            'slot'  => $slot,
            'phase' => 'on_enter',
        ]);
        if (!empty($state['pending_prompt'])) {
            $left = array_slice($list, $i + 1);
            if ($left !== []) {
                $state['_resume_on_enter_abilities'] = [
                    'pid' => $pid,
                    'entered_id' => (string)($member['instance_id'] ?? ''),
                    'slot' => $slot,
                    'remaining' => $left,
                ];
            }
            break;
        }
    }
    return $state;
}

/** Drain remaining On Enter abilities interrupted by an earlier prompt (#256). */
function resumeOnEnterAbilityList(array $state): array {
    if (!empty($state['pending_prompt']) || empty($state['_resume_on_enter_abilities'])) {
        return $state;
    }
    $r = $state['_resume_on_enter_abilities'];
    unset($state['_resume_on_enter_abilities']);
    $pid = (string)($r['pid'] ?? '');
    $enteredId = (string)($r['entered_id'] ?? '');
    $slot = (string)($r['slot'] ?? '');
    $remaining = array_values($r['remaining'] ?? []);
    if ($pid === '' || $enteredId === '' || $remaining === []) {
        return $state;
    }
    $member = null;
    if ($slot !== '' && isset($state['players'][$pid]['stage'][$slot])
        && (($state['players'][$pid]['stage'][$slot]['instance_id'] ?? '') === $enteredId)) {
        $member = $state['players'][$pid]['stage'][$slot];
    } else {
        foreach (['left', 'center', 'right'] as $s) {
            $mbr = $state['players'][$pid]['stage'][$s] ?? null;
            if ($mbr && ($mbr['instance_id'] ?? '') === $enteredId) {
                $member = $mbr;
                $slot = $s;
                break;
            }
        }
    }
    if ($member === null) {
        return $state;
    }
    return continueOnEnterAbilityList($state, $pid, $member, $slot, $remaining, false);
}

// resolveLiveStartAbilities, isQueuedOptionalLiveStart — see src/Game/LiveStartEffects.php

function findSourceCard(array $state, string $pid, string $instanceId): ?array {
    $p = $state['players'][$pid];
    foreach ($p['stage'] as $m) {
        if ($m && ($m['instance_id'] ?? '') === $instanceId) return $m;
    }
    foreach ($p['live_zone'] as $c) {
        if ($c && ($c['instance_id'] ?? '') === $instanceId) return $c;
    }
    return null;
}

function yellPromptCandidateIds(array $prompt): array {
    return array_values(array_filter(array_map(
        fn($c) => $c['instance_id'] ?? '',
        $prompt['candidates'] ?? []
    )));
}

/** Remove one card from _pending_yell_wr; validates against prompt candidates when set. */
function takeFromPendingYellPool(
    array &$ownerP,
    string $cardId,
    array $prompt,
    ?array $state = null,
    ?string $owner = null
): ?array {
    $eligibleIds = yellPromptCandidateIds($prompt);
    if ($cardId === '' && count($eligibleIds) === 1) {
        $cardId = $eligibleIds[0];
    }
    if ($cardId === '') {
        return null;
    }
    if (!empty($eligibleIds) && !in_array($cardId, $eligibleIds, true)) {
        return null;
    }

    $searchPools = [];
    if (!empty($ownerP['_pending_yell_wr'])) {
        $searchPools[] = $ownerP['_pending_yell_wr'];
    }
    if ($state !== null && $owner !== null) {
        if (!empty($state['_last_yell_cards'])) {
            $searchPools[] = $state['_last_yell_cards'];
        }
        if (!empty($state['yell_reveal'][$owner])) {
            $searchPools[] = $state['yell_reveal'][$owner];
        }
        if (!empty($ownerP['yell_cards'])) {
            $searchPools[] = $ownerP['yell_cards'];
        }
    }

    $picked = null;
    foreach ($searchPools as $pool) {
        foreach ($pool as $c) {
            if (($c['instance_id'] ?? '') === $cardId) {
                $picked = $c;
                break 2;
            }
        }
    }
    if (!$picked) {
        foreach ($ownerP['waiting_room'] ?? [] as $c) {
            if (($c['instance_id'] ?? '') === $cardId) {
                $picked = $c;
                break;
            }
        }
    }
    if ($picked) {
        $ownerP['waiting_room'] = array_values(array_filter(
            $ownerP['waiting_room'] ?? [],
            static fn($c) => ($c['instance_id'] ?? '') !== $cardId
        ));
        $ownerP['yell_cards'] = array_values(array_filter(
            $ownerP['yell_cards'] ?? [],
            static fn($c) => ($c['instance_id'] ?? '') !== $cardId
        ));
    }
    if (!$picked) {
        foreach ($prompt['candidates'] ?? [] as $c) {
            if (($c['instance_id'] ?? '') === $cardId) {
                $picked = $c;
                mergeYellCardCatalogFields($picked);
                break;
            }
        }
    }
    if (!$picked) {
        return null;
    }

    $rest = [];
    foreach ($ownerP['_pending_yell_wr'] ?? [] as $c) {
        if (($c['instance_id'] ?? '') !== $cardId) {
            $rest[] = $c;
        }
    }
    $ownerP['_pending_yell_wr'] = $rest;
    return $picked;
}

function cardPromptSummary(array $c): array {
    $summary = [
        'instance_id' => $c['instance_id'] ?? '',
        'name_en'     => $c['name_en'] ?? $c['name'] ?? 'Card',
        'card_no'     => $c['card_no'] ?? '',
        'image'       => $c['image'] ?? '',
        'card_type'   => $c['card_type'] ?? '',
        'card_type_en'=> $c['card_type_en'] ?? '',
    ];
    if (array_key_exists('cost', $c)) {
        $summary['cost'] = $c['cost'];
    }
    if (array_key_exists('group', $c)) {
        $summary['group'] = $c['group'];
    }
    if (array_key_exists('blade', $c)) {
        $summary['blade'] = $c['blade'];
    }
    if (array_key_exists('score', $c) || array_key_exists('_printed_score', $c)) {
        $isLive = ($c['card_type'] ?? '') === 'ライブ' || ($c['card_type_en'] ?? '') === 'Live';
        $summary['score'] = $isLive ? liveCardCharacteristicScore($c) : intval($c['score'] ?? 0);
    }
    if (!empty($c['subunit'])) {
        $summary['subunit'] = $c['subunit'];
    }
    // CPU / client WR filters need subunit on summaries (e.g. Sayaka DOLLCHESTRA pick).
    if (function_exists('cardEffectiveSubunits')) {
        $subs = cardEffectiveSubunits($c);
        if (!empty($subs)) {
            $summary['subunits'] = array_values($subs);
        }
    } elseif (!empty($c['subunits']) && is_array($c['subunits'])) {
        $summary['subunits'] = array_values($c['subunits']);
    }
    return $summary;
}

// collectOptionalLiveStartAbilities, liveStartOptionalPromptText, buildOptionalLiveStartPrompt — see src/Game/LiveStartEffects.php

// buildInternalOptionalDiscardConfirmPrompt, enrichSelfActivationPrompt, enrichAbilityContextPrompt — see src/Game/PromptEnrichment.php


function applySurveilArrangement(array &$p, array $lookedCards, array $topIds, array $wrIds): void {
    $byId = [];
    foreach ($lookedCards as $c) {
        $byId[$c['instance_id'] ?? ''] = $c;
    }
    $top = [];
    foreach ($topIds as $id) {
        if (isset($byId[$id])) {
            $top[] = $byId[$id];
            unset($byId[$id]);
        }
    }
    foreach ($wrIds as $id) {
        if (isset($byId[$id])) {
            $p['waiting_room'][] = $byId[$id];
            unset($byId[$id]);
        }
    }
    foreach ($byId as $c) {
        $p['waiting_room'][] = $c;
    }
    if (!empty($top)) {
        $p['main_deck'] = array_merge($top, $p['main_deck']);
    }
}

// finishLiveStartEffects — see src/Game/LiveStartEffects.php

// resolveAbilityEffect — see src/Game/AbilityResolver.php

// actionActivateAbility — see src/Game/ActivateAbility.php


function persistActivatedMemberAfterUse(array &$p, array $member, ?string $slot, string $zone, ?int $wrIndex): void {
    if ($zone === 'waiting_room' && $wrIndex !== null && isset($p['waiting_room'][$wrIndex])) {
        $p['waiting_room'][$wrIndex] = $member;
        return;
    }
    if ($zone === 'stage' && $slot !== null && $slot !== '') {
        $p['stage'][$slot] = $member;
    }
}

function beginWaitSubunitOppActiveChain(array $state, string $owner, array $prompt): array {
    $ability = $prompt['ability'] ?? [];
    $sourceId = $prompt['source_id'] ?? '';
    $ownerP = &$state['players'][$owner];
    if (!empty($ability['center_only']) && findMemberSlot($ownerP, $sourceId) !== 'center') {
        unset($state['pending_prompt']);
        return addLog($state, $state['players'][$owner]['name'] .
            ' — [' . ($prompt['source_name'] ?? 'Member') . '] skipped (must be in Center).');
    }
    $subunit = $ability['subunit'] ?? '';
    $members = listSubunitStageMembers($ownerP, $subunit);
    if (empty($members)) {
        unset($state['pending_prompt']);
        return addLog($state, $state['players'][$owner]['name'] .
            ' — [' . ($prompt['source_name'] ?? 'Member') . "] no $subunit Members on Stage.");
    }
    $state['pending_prompt'] = [
        'type'          => 'wait_subunit_member_pick',
        'owner'         => $owner,
        'responder'     => $owner,
        'source_id'     => $sourceId,
        'source_name'   => $prompt['source_name'] ?? 'Member',
        'subunit'       => $subunit,
        'max_members'   => intval($ability['max_members'] ?? 1),
        'min_members'   => 1,
        'stage_members' => $members,
        'prompt'        => 'Choose 1 ' . $subunit . ' Member to put into Wait.',
        'ability'       => $ability,
    ];
    return $state;
}

// isOptionalPromptType, isMandatorySkillPrompt, buildTimeoutPromptResolution, actionAntiSoftlockSkipPrompt — see src/Game/PromptEnrichment.php


// resolveOptionalDiscardPromptChoice — see src/Game/PromptEnrichment.php


// actionResolvePrompt — see src/Game/PromptResolver.php


// actionLiveStartChoice, beginLiveStartEffectPhase — see src/Game/LiveStartEffects.php


