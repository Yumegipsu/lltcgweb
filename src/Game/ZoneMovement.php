<?php
/**
 * Card zone movement helpers extracted from effects.php.
 */

function drawCardInstances(array &$p, int $count): array {
    $drawn = [];
    for ($i = 0; $i < $count; $i++) {
        if (empty($p['main_deck'])) {
            break;
        }
        $c = array_shift($p['main_deck']);
        $p['hand'][] = $c;
        $drawn[] = $c;
    }
    return $drawn;
}

function discardHandCardsByIds(array &$p, array $ids, ?array &$notifyState = null, ?string $notifyPid = null): array {
    $moved = [];
    $idSet = array_flip($ids);
    $p['hand'] = array_values(array_filter($p['hand'], function ($c) use ($idSet, &$moved, &$p) {
        $iid = $c['instance_id'] ?? '';
        if (isset($idSet[$iid])) {
            $p['waiting_room'][] = $c;
            $moved[] = $c;
            return false;
        }
        return true;
    }));
    if (!empty($moved) && $notifyState !== null && $notifyPid !== null) {
        if (function_exists('hsPb1NotifyHandDiscard')) {
            hsPb1NotifyHandDiscard($notifyState, $notifyPid);
        }
        if (function_exists('spBp5NotifyCardsToWr')) {
            $notifyState = spBp5NotifyCardsToWr($notifyState, $notifyPid, $moved);
        }
    }
    return $moved;
}

function discardFromHandByIds(array &$p, array $ids, ?array &$notifyState = null, ?string $notifyPid = null): int {
    return count(discardHandCardsByIds($p, $ids, $notifyState, $notifyPid));
}

/** Append cards to WR and fire main-phase auto hooks (Ren Hazuki bp5-005, etc.). */
/**
 * Wait / rested state belongs to a Member on the Stage. A card that leaves the Stage must not carry it
 * into the Waiting Room, hand or deck, or it would enter the Stage again already in Wait (#276).
 */
function stripStageWaitState(array $card): array {
    if (($card['card_type'] ?? '') !== 'メンバー') {
        return $card;
    }
    if (isset($card['in_wait']) || array_key_exists('active', $card)) {
        unset($card['in_wait'], $card['waited_turn'], $card['waited_active_player'], $card['_was_active_before_wait'], $card['_ally_wait_pending']);
        unset($card['active']);
    }
    // Rule 4.1.4: a card that leaves the Member area is a new card, so its [Once per turn]
    // usage does not follow it (#356: Ceras put into WR and replayed by Izumi bp8-008 triggers again).
    unset($card['abilities_used']);
    // Hearts this Member gained until the Live ends do not follow it off the Stage (#400).
    unset($card['bonus_hearts']);
    if (function_exists('clearMemberPerTurnAutoUses')) {
        clearMemberPerTurnAutoUses($card);
    }
    return $card;
}

function appendCardsToWaitingRoom(array &$state, string $pid, array $cards): array {
    if (empty($cards)) {
        return $state;
    }
    $p = &$state['players'][$pid];
    $dumped = 0;
    foreach ($cards as $c) {
        if (!is_array($c)) {
            continue;
        }
        $under = function_exists('bp7TakeStackedMembersFromHost')
            ? bp7TakeStackedMembersFromHost($c)
            : [];
        unset($c['stacked_members']);
        $p['waiting_room'][] = stripStageWaitState($c);
        foreach ($under as $sm) {
            if (!is_array($sm)) {
                continue;
            }
            $p['waiting_room'][] = stripStageWaitState($sm);
            $dumped++;
        }
    }
    if ($dumped > 0) {
        $state = addLog($state, ($p['name'] ?? 'Player') .
            " — $dumped Member card(s) under a leaving Member went to the Waiting Room.");
    }
    if (function_exists('spBp5NotifyCardsToWr')) {
        $state = spBp5NotifyCardsToWr($state, $pid, $cards);
    }
    // Cards just entered WR with an empty deck — refresh immediately.
    refreshMainDeckFromWaitingRoom($state, $pid);
    return $state;
}

/** Deck → Waiting Room (look/mill rest). Fires Mia-style “milled from deck” autos. */
function appendDeckCardsToWaitingRoom(array &$state, string $pid, array $cards): array {
    if ($cards === []) {
        return $state;
    }
    $p = &$state['players'][$pid];
    if (!isset($p['waiting_room']) || !is_array($p['waiting_room'])) {
        $p['waiting_room'] = [];
    }
    foreach ($cards as $c) {
        if (is_array($c)) {
            $p['waiting_room'][] = $c;
        }
    }
    if (function_exists('spBp5NotifyCardsToWr')) {
        $state = spBp5NotifyCardsToWr($state, $pid, $cards);
    }
    if (function_exists('bp7ResolveAutoSelfMilled')) {
        $state = bp7ResolveAutoSelfMilled($state, $pid, $cards);
    }
    return $state;
}

/** Shuffle all Waiting Room cards into main deck when the deck is empty (deck refresh). */
function refreshMainDeckFromWaitingRoom(array &$state, string $pid): int {
    $p = &$state['players'][$pid];
    if (!empty($state['_suppress_deck_refresh'])) {
        return 0;
    }
    if (!empty($p['main_deck'])) {
        return 0;
    }
    $wr = $p['waiting_room'] ?? [];
    if (empty($wr)) {
        return 0;
    }
    // Do not shuffle away cards a player is mid-picking from Waiting Room
    // (e.g. mill→WR Live pick opened with an empty deck; post-action refresh
    // would otherwise leave the UI showing stale candidates that are no longer in WR).
    if (deckRefreshBlockedByPendingWrPrompt($state, $pid)) {
        return 0;
    }
    $count = count($wr);
    $p['main_deck'] = $wr;
    $p['waiting_room'] = [];
    shuffle($p['main_deck']);
    $p['_deck_refreshed_turn'] = intval($state['turn'] ?? 0);
    // PL!N-bp8-011 Mia: [Automatic] when your deck is refreshed (queued until no prompt is open).
    if (function_exists('bp8NotifyDeckRefreshed')) {
        bp8NotifyDeckRefreshed($state, $pid);
    }
    $name = $p['name'] ?? 'Player';
    $state = addLog(
        $state,
        "$name — Deck refresh: shuffled $count card(s) from Waiting Room into a new deck.",
        'action'
    );
    return $count;
}

/**
 * True when a pending prompt is selecting cards from this player's Waiting Room.
 * Deck refresh for that seat must wait until the pick resolves.
 */
function deckRefreshBlockedByPendingWrPrompt(array $state, string $pid): bool {
    $pr = $state['pending_prompt'] ?? null;
    if (!is_array($pr) || empty($pr['candidates']) || !is_array($pr['candidates'])) {
        return false;
    }
    $owner = (string)($pr['owner'] ?? '');
    $responder = (string)($pr['responder'] ?? '');
    if ($owner !== $pid && $responder !== $pid) {
        return false;
    }
    $type = (string)($pr['type'] ?? '');
    $step = (string)($pr['step'] ?? '');
    if (isset($pr['wr_pick_cfg'])) {
        return true;
    }
    if (str_contains($type, 'wr') || str_contains($step, 'wr')) {
        return true;
    }
    return in_array($type, [
        'pick_wr_to_hand',
        'pick_wr_leave_stage_add',
        'shuffle_named_from_waiting_pick',
        'optional_discard_mill_add_wr_subunit_live',
        'hsbp6_pick_wr_live_and_member',
    ], true) || in_array($step, ['pick_live', 'pick_member', 'pick_wr'], true);
}

/**
 * Official rule action: the moment a main deck is empty and Waiting Room has cards,
 * shuffle WR into a new deck. Call after any removal from main_deck (and after those
 * cards land in their destination zone when relevant).
 */
function refreshEmptyMainDecks(array &$state): array {
    foreach (['p1', 'p2'] as $pid) {
        if (!isset($state['players'][$pid])) {
            continue;
        }
        refreshMainDeckFromWaitingRoom($state, $pid);
    }
    return $state;
}

/** Draw from main deck to hand, refreshing from Waiting Room when the deck runs out. */
function drawCardsForPlayer(array &$state, string $pid, int $count): int {
    $p = &$state['players'][$pid];
    $drawn = 0;
    for ($i = 0; $i < $count; $i++) {
        if (empty($p['main_deck'])) {
            if (refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        if (empty($p['main_deck'])) {
            break;
        }
        $p['hand'][] = array_shift($p['main_deck']);
        $drawn++;
        // Refresh as soon as the deck hits 0 — do not wait for a later draw/Live Set.
        if (empty($p['main_deck'])) {
            refreshMainDeckFromWaitingRoom($state, $pid);
        }
    }
    return $drawn;
}

/** Draw to hand with per-card effect log + deck→hand animation (for draw-then-pick prompts). */
function drawCardsForPlayerWithEffectLog(
    array &$state,
    string $pid,
    string $sourceName,
    int $count
): array {
    $p = &$state['players'][$pid];
    $drawnCards = [];
    for ($i = 0; $i < $count; $i++) {
        if (empty($p['main_deck'])) {
            if (refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        if (empty($p['main_deck'])) {
            break;
        }
        $c = array_shift($p['main_deck']);
        $p['hand'][] = $c;
        $drawnCards[] = $c;
        $state = logEffectDraw($state, $pid, $sourceName, $c,
            [animSpec($c['instance_id'], 'main_deck', 'hand', $pid)]);
        if (empty($p['main_deck'])) {
            refreshMainDeckFromWaitingRoom($state, $pid);
        }
    }
    return $drawnCards;
}

/** Draw from main deck (not to hand), refreshing from Waiting Room when empty. */
function drawMainDeckCards(array &$state, string $pid, int $count): array {
    $p = &$state['players'][$pid];
    $drawn = [];
    for ($i = 0; $i < $count; $i++) {
        if (empty($p['main_deck'])) {
            if (refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        if (empty($p['main_deck'])) {
            break;
        }
        $drawn[] = array_shift($p['main_deck']);
        if (empty($p['main_deck'])) {
            refreshMainDeckFromWaitingRoom($state, $pid);
        }
    }
    return $drawn;
}

/** Take cards from the top of main deck (mills, reveals), refreshing when empty. */
function takeFromMainDeckTop(array &$state, string $pid, int $count): array {
    if ($count <= 0) {
        return [];
    }
    $p = &$state['players'][$pid];
    $taken = [];
    while (count($taken) < $count) {
        if (empty($p['main_deck'])) {
            if (refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        $need = $count - count($taken);
        $batch = array_splice($p['main_deck'], 0, min($need, count($p['main_deck'])));
        if (empty($batch)) {
            break;
        }
        $taken = array_merge($taken, $batch);
        // Mid-mill refresh uses WR as it currently stands; cards still in $taken
        // are not in WR yet (caller places them). After the caller merges milled
        // cards into WR, refreshEmptyMainDecks / appendCardsToWaitingRoom covers
        // a final empty-deck state that includes those cards.
        if (empty($p['main_deck']) && count($taken) < $count) {
            refreshMainDeckFromWaitingRoom($state, $pid);
        }
    }
    return $taken;
}

/**
 * Take cards from the bottom of main deck ("bottom N cards", bottom Yell).
 * Returned order is bottom-most first, matching how card text reads them.
 */
function takeFromMainDeckBottom(array &$state, string $pid, int $count): array {
    if ($count <= 0) {
        return [];
    }
    $p = &$state['players'][$pid];
    $taken = [];
    while (count($taken) < $count) {
        if (empty($p['main_deck'])) {
            if (refreshMainDeckFromWaitingRoom($state, $pid) <= 0) {
                break;
            }
        }
        $need = $count - count($taken);
        $have = count($p['main_deck']);
        $batch = array_splice($p['main_deck'], max(0, $have - min($need, $have)));
        if (empty($batch)) {
            break;
        }
        $taken = array_merge($taken, array_reverse($batch));
        if (empty($p['main_deck']) && count($taken) < $count) {
            refreshMainDeckFromWaitingRoom($state, $pid);
        }
    }
    return $taken;
}

/** Put cards on the bottom of the main deck in the given order (first listed ends up highest). */
function putCardsOnMainDeckBottom(array &$state, string $pid, array $cards): int {
    if (empty($cards)) {
        return 0;
    }
    $p = &$state['players'][$pid];
    $n = 0;
    foreach ($cards as $c) {
        if (!is_array($c)) {
            continue;
        }
        $p['main_deck'][] = $c;
        $n++;
    }
    return $n;
}

/**
 * Yell draws come off the deck top by default. PL!S-bp7-022 flips the whole seat to
 * draw from the bottom while it is on Stage, so every Yell path routes through here.
 */
function drawYellDeckCards(array &$state, string $pid, int $count): array {
    if ($count <= 0) {
        return [];
    }
    if (function_exists('bp7YellFromDeckBottom') && bp7YellFromDeckBottom($state, $pid)) {
        return takeFromMainDeckBottom($state, $pid, $count);
    }
    return drawMainDeckCards($state, $pid, $count);
}

function activateEnergyForPlayer(array &$p, int $max): int {
    $n = 0;
    foreach ($p['energy_zone'] as &$e) {
        if ($n >= $max) break;
        if (!($e['active'] ?? false)) {
            $e['active'] = true;
            $n++;
        }
    }
    unset($e);
    // Cara Tesoro / similar: track Wait Energy activated via a Nijigasaki card effect.
    if ($n > 0 && !empty($p['_effect_source_is_niji'])) {
        $p['_niji_turn_flags']['activated_wait_energy'] = true;
    }
    return $n;
}

function countActiveEnergyInZone(array $p): int {
    return count(array_filter($p['energy_zone'] ?? [], fn($e) => $e['active'] ?? false));
}

function affordableEnergyForBatonPlay(array $p, ?array $occupant, ?array $incoming = null): int {
    return countActiveEnergyInZone($p);
}

function computeMemberPlayCostWithBaton(array $state, string $pid, array $card, ?array $occupant): int {
    $cost = getEffectiveHandCost($state, $pid, $card);
    if ($occupant) {
        // PL!-bp8-003 Kotori: a Waiting μ's Member Baton Touched by a μ's Member reduces by its cost + 1.
        $extra = function_exists('bp8BatonExtraReduction') ? bp8BatonExtraReduction($state, $pid, $card, $occupant) : 0;
        $cost = max(0, $cost - getEffectiveStageMemberCost($state, $pid, $occupant) - $extra);
    }
    return $cost;
}

function payEnergyCost(array &$p, int $cost, array $preferIds = []): bool {
    return count(payEnergyCostIds($p, $cost, $preferIds)) >= $cost;
}

function payEnergyCostIds(array &$p, int $cost, array $preferIds = []): array {
    if ($cost <= 0) {
        return [];
    }
    $paidIds = [];
    $preferIds = array_values(array_filter($preferIds));
    if (!empty($preferIds)) {
        foreach ($p['energy_zone'] as &$e) {
            if (count($paidIds) >= $cost) {
                break;
            }
            $id = $e['instance_id'] ?? '';
            if ($id !== '' && in_array($id, $preferIds, true) && ($e['active'] ?? false)) {
                $e['active'] = false;
                $paidIds[] = $id;
            }
        }
        unset($e);
    }
    if (count($paidIds) < $cost) {
        foreach ($p['energy_zone'] as &$e) {
            if (count($paidIds) >= $cost) {
                break;
            }
            $id = $e['instance_id'] ?? '';
            if ($id !== '' && ($e['active'] ?? false)) {
                $e['active'] = false;
                $paidIds[] = $id;
            }
        }
        unset($e);
    }
    if (count($paidIds) < $cost) {
        return [];
    }
    return $paidIds;
}

/**
 * Zones that count as Waiting Room for picks during Live Success.
 * Yell cards are already in the Waiting Room by the rules, but stay in
 * _pending_yell_wr until Live Success finishes so Yell-specific effects
 * can still find them (#260).
 *
 * @return list<string>
 */
function waitingRoomPickZones(): array {
    return ['waiting_room', '_pending_yell_wr'];
}

function wrPickMatchCount(array $p, array $cfg, int $need = 1): int {
    $count = 0;
    foreach (waitingRoomPickZones() as $zone) {
        foreach ($p[$zone] ?? [] as &$c) {
            if (!is_array($c)) {
                continue;
            }
            hydrateWrCardForPick($c);
            if (cardMatchesWrPick($c, $cfg)) {
                $count++;
                if ($count >= $need) {
                    unset($c);
                    return $count;
                }
            }
        }
        unset($c);
    }
    return $count;
}

function wrCandidatesMatching(array $p, array $cfg): array {
    $out = [];
    foreach (waitingRoomPickZones() as $zone) {
        foreach ($p[$zone] ?? [] as &$c) {
            if (!is_array($c)) {
                continue;
            }
            hydrateWrCardForPick($c);
            if (cardMatchesWrPick($c, $cfg)) {
                $out[] = $c;
            }
        }
        unset($c);
    }
    return $out;
}

/**
 * Remove chosen cards from Waiting Room or the unflushed Yell pile (#260).
 *
 * @param list<string> $ids
 * @return list<array>
 */
function takeWaitingRoomPickCards(array &$p, array $ids, array $cfg): array {
    $picked = [];
    $seen = [];
    foreach (waitingRoomPickZones() as $zone) {
        if (!isset($p[$zone]) || !is_array($p[$zone])) {
            continue;
        }
        $rest = [];
        foreach ($p[$zone] as $c) {
            if (!is_array($c)) {
                $rest[] = $c;
                continue;
            }
            $cid = (string)($c['instance_id'] ?? '');
            if ($cid !== '' && in_array($cid, $ids, true)) {
                if (isset($seen[$cid])) {
                    throw new Exception('Duplicate Waiting Room card selected');
                }
                hydrateWrCardForPick($c);
                if (!cardMatchesWrPick($c, $cfg)) {
                    throw new Exception('Invalid Waiting Room card');
                }
                $picked[] = $c;
                $seen[$cid] = true;
            } else {
                $rest[] = $c;
            }
        }
        $p[$zone] = array_values($rest);
    }
    return $picked;
}

function wrPickCfgFromAbility(array $ab): array {
    $type = $ab['type'] ?? '';
    $liveDefaultTypes = [
        'activated_pay_discard_add_wr_live',
        'activated_discard_add_wr_scored_live',
        'wait_self_discard_add_wr_live',
        'mandatory_wait_self_add_wr_live',
        'pay_energy_add_live_zone_from_wr',
        'discard_cost_add_live_subunit',
        'auto_area_move_wr_live',
    ];
    $defaultFilter = in_array($type, $liveDefaultTypes, true) ? 'live' : 'member';
    // Explicit empty filter ("") means any card type — do not coerce with ?? to member.
    $hasFilterKey = array_key_exists('filter', $ab);
    $cfg = [
        'group' => $ab['group'] ?? '',
        'filter' => $hasFilterKey ? (string)($ab['filter'] ?? '') : $defaultFilter,
    ];
    if (!empty($ab['subunit'])) {
        $cfg['subunit'] = (string)$ab['subunit'];
    }
    if (!empty($ab['subunits']) && is_array($ab['subunits'])) {
        $cfg['subunits'] = array_values(array_filter(array_map('strval', $ab['subunits'])));
    }
    if (isset($ab['max_cost'])) {
        $cfg['max_cost'] = intval($ab['max_cost']);
    }
    if (isset($ab['max_live_score'])) {
        $cfg['max_live_score'] = intval($ab['max_live_score']);
    }
    if (isset($ab['min_score'])) {
        $cfg['min_score'] = intval($ab['min_score']);
    }
    if (isset($ab['min_required_hearts'])) {
        $cfg['min_required_hearts'] = intval($ab['min_required_hearts']);
    }
    if (!empty($ab['min_required_heart_color'])) {
        $cfg['min_required_heart_color'] = (string)$ab['min_required_heart_color'];
    }
    if (!empty($ab['blade_heart_color'])) {
        $cfg['blade_heart_color'] = (string)$ab['blade_heart_color'];
    }
    if (!empty($ab['heart_color'])) {
        $cfg['heart_color'] = (string)$ab['heart_color'];
    }
    if (!empty($ab['heart_colors']) && is_array($ab['heart_colors'])) {
        $cfg['heart_colors'] = array_values(array_filter(array_map('strval', $ab['heart_colors'])));
    }
    if (!empty($ab['require_score_icon'])) {
        $cfg['require_score_icon'] = true;
    }
    return $cfg;
}

/** leave_stage_add_from_wr defaults to Live when filter omitted; other WR picks default to Member. */
function wrPickCfgForLeaveStageAbility(array $ab): array {
    $cfg = wrPickCfgFromAbility($ab);
    if (($ab['type'] ?? '') === 'leave_stage_add_from_wr' && !isset($ab['filter'])) {
        $cfg['filter'] = 'live';
    }
    return $cfg;
}

function wrPickFilterLabel(string $filter): string {
    if ($filter === 'live') {
        return 'Live';
    }
    if ($filter === 'member') {
        return 'Member';
    }
    return 'card';
}
