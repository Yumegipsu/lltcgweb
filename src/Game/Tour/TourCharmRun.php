<?php
/**
 * Live Tour — what the charm of a run does outside a match: at the start of the run and of each
 * map, on the map, at stops, and when a match result is applied (TourRun.php calls in here).
 * The table and the account arithmetic are in TourCharms.php; the match itself is in
 * TourMatchSetup.php (how the room is built) and TourCharmMatch.php (charms used during a match).
 *
 * Everything a charm draws at random comes from the run's code (streams "charm:..."), so the same
 * run with the same charm and the same choices always goes the same way.
 */

/** Items a run can carry (Guitar charm: one more at its top level). */
function tourRunItemMax(array $run): int {
    return TOUR_ITEM_MAX + tourCharmP($run, 'kanon', 'bag');
}

/** A run earns bond and charm wins only for an account, and never when started from a code. */
function tourCharmEarns(array $run): bool {
    return trim((string)($run['uid'] ?? '')) !== '' && empty($run['from_code']);
}

/** Note what the charm just did outside a match, for the client to say once ("n" tells a new one). */
function tourCharmPop(array &$run, array $what): void {
    if (!is_array($run['charm_st'] ?? null)) {
        $run['charm_st'] = [];
    }
    $run['charm_st']['pop'] = intval($run['charm_st']['pop'] ?? 0) + 1;
    $run['charm_pop'] = $what + ['n' => $run['charm_st']['pop']];
}

/**
 * Random deck cards gain a change for the rest of the Tour (kept in "charm_mods", apart from the
 * changes the player buys, so they do not use up a card's limit).
 *
 * @param string $type "blade" | "heart" | "any"
 * @return array<int,string> the card numbers changed
 */
function tourCharmGrow(array &$run, string $stream, int $count, string $type): array {
    $seed = (string)($run['seed'] ?? '');
    $cardMap = tourCardMap();
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    $pool = [];
    foreach ($main as $idx => $no) {
        $card = $cardMap[$no] ?? null;
        if ($type === 'any' ? ($card !== null) : tourCardIsMember($card)) {
            $pool[] = $idx;
        }
    }
    $colors = tourRunHeartColors($run);
    $c = 0;
    $out = [];
    for ($n = 0; $n < $count && $pool; $n++) {
        $at = tcgRngDraw($seed, $stream, $c, count($pool));
        $idx = $pool[$at];
        array_splice($pool, $at, 1);
        $card = $cardMap[$main[$idx]];
        $kind = $type;
        if ($type === 'any') {
            $kinds = tourCardIsMember($card)
                ? (intval($card['cost'] ?? 0) >= 2 ? ['blade', 'heart', 'discount'] : ['blade', 'heart'])
                : ['score'];
            $kind = $kinds[tcgRngDraw($seed, $stream, $c, count($kinds))];
        }
        $color = '';
        if ($kind === 'heart') {
            // A colour the Member already prints where it has one, else one the deck's Lives ask for.
            $own = [];
            foreach (is_array($card['hearts'] ?? null) ? $card['hearts'] : [] as $h) {
                if (is_array($h) && intval($h['count'] ?? 0) > 0 && in_array((string)($h['color'] ?? ''), TOUR_MOD_HEART_COLORS, true)) {
                    $own[] = (string)$h['color'];
                }
            }
            $from = $own ?: ($colors ?: TOUR_MOD_HEART_COLORS);
            $color = (string)$from[tcgRngDraw($seed, $stream, $c, count($from))];
        }
        $run['charm_mods'][] = ['index' => $idx, 'no' => $main[$idx], 'type' => $kind, 'value' => 1, 'color' => $color, 'leg' => tourRunLeg($run), 'charm' => true];
        $out[] = $main[$idx];
    }
    return $out;
}

/** A run begins: what its charm gives once, then what it gives at the start of a map. */
function tourCharmRunStart(array &$run): void {
    if (tourCharm($run) === null) {
        return;
    }
    $run['mod_rerolls'] = max(0, intval($run['mod_rerolls'] ?? 0)) + tourCharmP($run, 'rina', 'n');
    if (tourCharmP($run, 'ginko', 'start') > 0) {
        $relic = (string)(tourRunRelicDraw($run, 'charm:relic', 1)[0] ?? '');
        if ($relic !== '') {
            tourRunGiveRelic($run, $relic);
        }
    }
    tourCharmMapStart($run, true);
}

/**
 * Between maps the run may carry another charm ($new = ['id' => ..., 'lv' => n], or null for none).
 * What a charm does when a Tour starts does not happen again; what it did to the run stays.
 */
function tourCharmSwap(array &$run, ?array $new): void {
    $old = tourCharm($run);
    $oldId = $old !== null ? $old['id'] : '';
    $newId = (string)($new['id'] ?? '');
    if ($newId === $oldId || ($newId !== '' && !isset(TOUR_CHARMS[$newId]))) {
        return;
    }
    // Diving Mask / Megaphone: the Stamina maximum follows the charm carried.
    $stamina = static fn(string $id): int => ($id === 'kanan' ? 1 : 0) - ($id === 'setsuna' ? 1 : 0);
    $delta = $stamina($newId) - $stamina($oldId);
    if ($delta !== 0) {
        $run['stamina_max'] = max(1, intval($run['stamina_max'] ?? TOUR_STAMINA) + $delta);
        $run['stamina'] = max(1, min(intval($run['stamina'] ?? 1), intval($run['stamina_max'])));
    }
    $run['charm'] = $newId === '' ? null : ['id' => $newId, 'lv' => max(1, min(count(TOUR_CHARM_LV_NEED), intval($new['lv'] ?? 1)))];
}

/** A map begins (also the first). */
function tourCharmMapStart(array &$run, bool $first = false): void {
    $c = tourCharm($run);
    if ($c === null) {
        return;
    }
    $leg = tourRunLeg($run);
    if (!is_array($run['charm_st'] ?? null)) {
        $run['charm_st'] = [];
    }
    // Teacup: Medals spent when the map began. Battery: fully charged.
    $run['charm_st']['spent0'] = intval($run['wallet']['spent'] ?? 0);
    $run['charm_st']['charge'] = 0;
    $seed = (string)($run['seed'] ?? '');
    if ($c['id'] === 'yoshiko') {
        $curse = tourRunCurseDraw($run, 'charm:curse:' . $leg);
        if ($curse !== '' && tourRunGiveCurse($run, $curse)) {
            tourCharmPop($run, ['curse' => $curse]);
        }
    } elseif ($c['id'] === 'kanon' && ($first || tourCharmP($run, 'kanon', 'maps') > 0)) {
        $ids = array_keys(TOUR_PLAN_ITEMS);
        $n = 0;
        $item = (string)$ids[tcgRngDraw($seed, 'charm:item:' . $leg, $n, count($ids))];
        if (tourRunGiveItem($run, $item)) {
            tourCharmPop($run, ['item' => $item]);
        }
    } elseif ($c['id'] === 'shiki') {
        try {
            $changed = tourCharmGrow($run, 'charm:mut:' . $leg, tourCharmP($run, 'shiki', 'n'), 'any');
            if ($changed) {
                tourCharmPop($run, ['changed' => $changed]);
            }
        } catch (Throwable $e) {
            // A change that cannot be made is simply not made.
        }
    }
}

/** The run steps onto a stop of kind $kind. Hibiscus: every stop that is not a match pays. */
function tourCharmOnVisit(array &$run, string $kind): void {
    $medals = tourCharmP($run, 'mao', 'medals');
    if ($medals > 0 && $kind !== '' && !tourPlanIsMatchKind($kind)) {
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $medals;
        tourCharmPop($run, ['medals' => $medals]);
    }
}

/** A rest stop is used. Returns the Tour Medals the charm adds to it (already in the wallet). */
function tourCharmOnRest(array &$run): int {
    if (tourCharmLv($run, 'rurino') > 0) {
        $run['charm_st']['charge'] = 0;
    }
    $medals = tourCharmP($run, 'hanayo', 'medals');
    if ($medals > 0) {
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $medals;
    }
    return $medals;
}

/** Sailor Cap: the lanes of row $stop the run cannot reach by a path but may step onto for one use. */
function tourCharmFreeLanes(array $run, int $stop): array {
    $layers = $run['plan']['layers'] ?? [];
    if (tourCharmLv($run, 'you') <= 0 || tourCharmUses($run)[1] <= 0 || $stop <= 0 || !isset($layers[$stop]) || $stop >= count($layers) - 1) {
        return [];
    }
    return array_values(array_diff(array_map('intval', array_keys($layers[$stop])), tourRunOptions($run, $stop)));
}

/** Coins a won match gives this run, from what its node pays (Camera charm). */
function tourCharmCoinsFor(array $run, int $base): int {
    if ($base <= 0) {
        return 0;
    }
    return (int)round($base * (100 + tourCharmP($run, 'megumi', 'pct')) / 100);
}

/** What the player can do with the charm right now, outside a match. */
function tourCharmCanView(array $run): array {
    $stop = intval($run['stop'] ?? 0);
    $ready = tourRunIsActive($run) && ($run['stage'] ?? '') === 'ready' && empty($run['room']);
    $kind = (string)($run['plan']['stops'][$stop]['kind'] ?? '');
    $skip = $ready && !tourRunRetryOpen($run) && tourCharmLv($run, 'kanata') > 0 && tourCharmUses($run)[1] > 0
        && tourPlanIsMatchKind($kind) && $stop < tourRunLastStop($run);
    $out = ['skip' => $skip];
    // Second Charm Pocket (permanent upgrade): the spare charm, and whether it can be taken up now.
    $spare = tourMetaSpare($run);
    if ($spare !== null) {
        $out['spare'] = $spare;
        $out['switch'] = tourRunIsActive($run) && !empty($run['rest_switch']) && empty($run['room']);
    }
    return $out;
}

/** Bond this run has earned so far, per idol (empty when the run earns none). */
function tourCharmBondView(array $run): array {
    return tourCharmEarns($run) ? tourCharmRunDelta($run)['bond'] : [];
}

/**
 * What a finished room tells about the match, for the charms: Lives each seat won in it (without
 * its head start), who stood on the player's Stage when a Live was won, surplus Hearts, and what
 * the charm did in the room.
 */
function tourCharmRoomStats(array $room): array {
    $t = is_array($room['tour'] ?? null) ? $room['tour'] : [];
    $p1 = count(is_array($room['players']['p1']['success_lives'] ?? null) ? $room['players']['p1']['success_lives'] : []);
    $p2 = count(is_array($room['players']['p2']['success_lives'] ?? null) ? $room['players']['p2']['success_lives'] : []);
    $bond = [];
    foreach (is_array($t['bond'] ?? null) ? $t['bond'] : [] as $name => $n) {
        foreach (tourCharmIdolsOfName((string)$name) as $id) {
            $bond[$id] = ($bond[$id] ?? 0) + max(0, intval($n));
        }
    }
    $swaps = [];
    foreach (is_array($t['charm']['swaps'] ?? null) ? $t['charm']['swaps'] : [] as $sw) {
        if (is_array($sw) && ($sw['give'] ?? '') !== '' && ($sw['take'] ?? '') !== '') {
            $swaps[] = ['give' => (string)$sw['give'], 'take' => (string)$sw['take']];
        }
    }
    return [
        'p1_total' => $p1,
        'p2_total' => $p2,
        'p1_lives' => max(0, $p1 - intval($t['head']['p1'] ?? 0)),
        'p2_lives' => max(0, $p2 - intval($t['head']['p2'] ?? 0)),
        'bond' => $bond,
        'surplus' => max(0, intval($t['surplus'] ?? 0)),
        'used' => max(0, intval($t['charm']['used'] ?? 0)),
        'swaps' => $swaps,
    ];
}

/** Take what the room tells into the run: bond, uses spent in the match, a card taken from the opponent. */
function tourCharmTakeStats(array &$run, array $stats, string $kind, int $stop): void {
    if (!$stats) {
        return;
    }
    if (tourCharmEarns($run) && $kind !== 'encore') {
        foreach (is_array($stats['bond'] ?? null) ? $stats['bond'] : [] as $id => $n) {
            if (isset(TOUR_CHARMS[$id]) && intval($n) > 0) {
                $run['bond'][$id] = intval($run['bond'][$id] ?? 0) + intval($n);
            }
        }
    }
    $c = tourCharm($run);
    if ($c === null) {
        return;
    }
    // Charms counted per map are spent for good once the match has ended.
    if (intval($stats['used'] ?? 0) > 0 && tourCharmP($run, $c['id'], 'uses') > 0) {
        tourCharmSpend($run, intval($stats['used']));
    }
    if ($c['id'] !== 'shizuku') {
        return;
    }
    // Stage Mask: the card given is gone from the deck, the card taken is in it for the rest of the Tour.
    foreach (is_array($stats['swaps'] ?? null) ? $stats['swaps'] : [] as $sw) {
        $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
        $giveKey = tcgCardNoLookupKeys((string)$sw['give'])[0];
        $takeId = tcgDeckCopyIdentity((string)$sw['take']);
        $at = null;
        $copies = 0;
        foreach ($main as $idx => $no) {
            if ($at === null && tcgCardNoLookupKeys($no)[0] === $giveKey) {
                $at = $idx;
            }
            if (tcgDeckCopyIdentity($no) === $takeId) {
                $copies++;
            }
        }
        // A deck never holds a fifth copy: then the trade lasts for the match only.
        if ($at === null || $copies >= 4 || !isset(tourCardMap()[(string)$sw['take']])) {
            continue;
        }
        $main[$at] = (string)$sw['take'];
        $run['deck']['main'] = $main;
        $run['swaps'][] = ['stop' => $stop, 'in' => (string)$sw['take'], 'out' => (string)$sw['give'], 'index' => $at];
        foreach (['mods', 'charm_mods'] as $key) {
            $run[$key] = array_values(array_filter(
                is_array($run[$key] ?? null) ? $run[$key] : [],
                static fn($m): bool => is_array($m) && intval($m['index'] ?? -1) !== $at
            ));
        }
        if (tourCharmP($run, 'shizuku', 'blade') > 0) {
            $run['charm_mods'][] = ['index' => $at, 'no' => (string)$sw['take'], 'type' => 'blade', 'value' => 1, 'color' => '', 'leg' => tourRunLeg($run), 'charm' => true];
        }
    }
}

/** Matches won before this one (a match slept through is not one). */
function tourCharmWinsIn(array $results): int {
    $n = 0;
    foreach ($results as $res) {
        if (is_array($res) && !empty($res['won']) && empty($res['skipped'])) {
            $n++;
        }
    }
    return $n;
}

/**
 * Tour Medals the charm adds to a won match, beyond what the node pays. Adds to $charm what it did.
 *
 * @param array $before the run's results before this one
 */
function tourCharmWinMedals(array $run, array $before, array $result, array $stats, array &$charm): int {
    $c = tourCharm($run);
    if ($c === null) {
        return 0;
    }
    $extra = 0;
    $note = '';
    switch ($c['id']) {
        case 'eli':
            if (isset($stats['p2_lives']) && intval($stats['p2_lives']) === 0) {
                $extra = tourCharmP($run, 'eli', 'medals');
                $note = 'shutout';
            }
            break;
        case 'rin':
            $turns = intval($result['turns'] ?? 0);
            if ($turns > 0 && $turns <= tourCharmP($run, 'rin', 'turn')) {
                $extra = tourCharmP($run, 'rin', 'medals');
                $note = 'fast';
            }
            break;
        case 'ayumu':
            $extra = tourCharmWinsIn($before) * tourCharmP($run, 'ayumu', 'n');
            $note = 'steps';
            break;
        case 'hime':
            $streak = 0;
            for ($i = count($before) - 1; $i >= 0 && !empty($before[$i]['won']); $i--) {
                $streak++;
            }
            $extra = min(5, $streak) * tourCharmP($run, 'hime', 'n');
            $note = 'streak';
            break;
    }
    $sub = tourCharmSub($run);
    if ($sub !== null && $sub['t'] === 'medals') {
        foreach (is_array($stats['bond'] ?? null) ? $stats['bond'] : [] as $id => $lives) {
            if (intval($lives) > 0 && (TOUR_CHARM_SUB[$id]['unit'] ?? '') === $sub['unit']) {
                $extra += $sub['medals'];
                $note = 'unit';
                break;
            }
        }
    }
    if ($extra > 0) {
        $charm['medals'] += $extra;
        $charm['notes'][] = $note;
    }
    return max(0, $extra);
}

/** After a won match: charms that grow the deck or give Stamina back. */
function tourCharmAfterWin(array &$run, array $before, string $kind, array &$charm): void {
    $c = tourCharm($run);
    if ($c === null) {
        return;
    }
    $wins = tourCharmWinsIn($before) + 1;
    $max = intval($run['stamina_max'] ?? TOUR_STAMINA);
    if ($c['id'] === 'kaho' && $wins % max(1, tourCharmP($run, 'kaho', 'n')) === 0) {
        try {
            if (tourCharmGrow($run, 'charm:bloom:' . $wins, 1, 'heart')) {
                $charm['notes'][] = 'grow';
            }
        } catch (Throwable $e) {
            // Nothing to grow.
        }
    } elseif ($c['id'] === 'emma' && $wins % max(1, tourCharmP($run, 'emma', 'n')) === 0 && intval($run['stamina'] ?? 0) < $max) {
        $run['stamina'] = intval($run['stamina'] ?? 0) + 1;
        $charm['stamina'] += 1;
        $charm['notes'][] = 'heal';
    } elseif ($c['id'] === 'margarete' && $kind === 'elite' && tourCharmP($run, 'margarete', 'stamina') > 0 && intval($run['stamina'] ?? 0) < $max) {
        $run['stamina'] = intval($run['stamina'] ?? 0) + 1;
        $charm['stamina'] += 1;
        $charm['notes'][] = 'heal';
    }
}

/** The map is cleared: Tour Medals the charm pays for that (the caller adds them to the wallet). */
function tourCharmMapClear(array $run, array &$charm): int {
    $c = tourCharm($run);
    if ($c === null) {
        return 0;
    }
    $leg = tourRunLeg($run);
    $extra = 0;
    $note = '';
    switch ($c['id']) {
        case 'sarah':
            $lost = false;
            foreach (is_array($run['results'] ?? null) ? $run['results'] : [] as $res) {
                $lost = $lost || (is_array($res) && intval($res['leg'] ?? 0) === $leg && empty($res['won']));
            }
            if (!$lost) {
                $extra = tourCharmP($run, 'sarah', 'medals');
                $note = 'flawless';
            }
            break;
        case 'kozue':
            if (intval($run['wallet']['spent'] ?? 0) === intval($run['charm_st']['spent0'] ?? 0)) {
                $extra = tourCharmP($run, 'kozue', 'medals');
                $note = 'thrift';
            }
            break;
        case 'natsumi':
            $extra = min(tourCharmP($run, 'natsumi', 'cap'), (int)round(tourRunWallet($run) * tourCharmP($run, 'natsumi', 'pct') / 100));
            $note = 'interest';
            break;
        case 'tomari':
            $extra = max(0, intval($run['stamina'] ?? 0)) * tourCharmP($run, 'tomari', 'n');
            $note = 'spare';
            break;
    }
    if ($extra > 0) {
        $charm['medals'] += $extra;
        $charm['notes'][] = $note;
    }
    return max(0, $extra);
}

/** Tangerine: more cards to choose from after a won match (added to the stop's offer once). */
function tourCharmExtendOffer(array &$run, int $stop): void {
    $n = tourCharmP($run, 'chika', 'n');
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if ($n <= 0 || !is_array($offer) || !$offer || !empty($run['plan']['stops'][$stop]['offer_more'])) {
        return;
    }
    try {
        $offered = [];
        $shape = [];
        foreach ($offer as $no) {
            $offered[tcgDeckCopyIdentity((string)$no)] = true;
        }
        for ($i = 0; $i < $n; $i++) {
            $shape[] = 'M';
        }
        $band = tourCharmP($run, 'chika', 'top') > 0 ? [0.0, 0.2] : [0.0, 1.0];
        $more = tourPlanOffer(
            (string)($run['seed'] ?? ''), 'charm:offer:' . tourRunLeg($run) . ':' . $stop,
            tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)), (string)($run['starter'] ?? ''), tourCardMap(), $shape, $band, $offered
        );
        $run['plan']['stops'][$stop]['offer'] = array_values(array_merge(array_map('strval', $offer), $more));
        $run['plan']['stops'][$stop]['offer_more'] = count($more);
    } catch (Throwable $e) {
        // The planned offer stands.
    }
}

/** Stamina a lost match costs (1 unless the charm says otherwise). Adds to $charm what it did. */
function tourCharmLossCost(array &$run, string $kind, bool $isLast, array $stats, array &$charm): int {
    $c = tourCharm($run);
    if ($c === null) {
        return 1;
    }
    if ($c['id'] === 'izumi' && $kind === 'encore') {
        $charm['notes'][] = 'encore';
        return 0;
    }
    if ($c['id'] === 'ruby' && intval($stats['p1_total'] ?? -1) === 2 && tourCharmUses($run)[1] > 0) {
        tourCharmSpend($run);
        $medals = tourCharmP($run, 'ruby', 'medals');
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $medals;
        $charm['medals'] += $medals;
        $charm['notes'][] = 'close';
        return 0;
    }
    if ($c['id'] === 'lanzhu' && $kind === 'boss') {
        $charm['notes'][] = 'double';
        return 2;
    }
    return 1;
}

/** After a lost match: Milk Bottle grows the deck. */
function tourCharmAfterLoss(array &$run, array &$charm): void {
    $n = tourCharmP($run, 'kinako', 'n');
    if ($n <= 0) {
        return;
    }
    try {
        if (tourCharmGrow($run, 'charm:milk:' . count($run['results'] ?? []), $n, 'blade')) {
            $charm['notes'][] = 'grow';
        }
    } catch (Throwable $e) {
        // Nothing to grow.
    }
}

/** Pink Ribbon: Tour Medals for the surplus Hearts of the Lives won in the match. */
function tourCharmSurplusMedals(array $run, array $stats): int {
    $per = tourCharmP($run, 'nico', 'per');
    if ($per <= 0) {
        return 0;
    }
    return min(tourCharmP($run, 'nico', 'cap'), max(0, intval($stats['surplus'] ?? 0)) * $per);
}

/** More relics to choose from at the headliner's gift (Lantern, Golden Dice). */
function tourCharmRelicExtra(array $run): int {
    return (tourCharmLv($run, 'ginko') > 0 ? 1 : 0) + tourCharmP($run, 'lanzhu', 'relic');
}

/** What every further card costs less in a shop where a card was already bought, in percent. */
const TOUR_SHOP_MORE_CARDS_PCT = 30;

/**
 * The price of a card in a shop: after the first one bought there, every further card costs less.
 * Takoyaki: the first one costs less too. $bought = what was bought there so far.
 */
function tourCharmShopCardPrice(array $run, int $price, array $bought): int {
    $pct = tourCharmP($run, 'chisato', 'pct');
    foreach ($bought as $item => $on) {
        if ($on && strncmp((string)$item, 'card', 4) === 0) {
            $pct = TOUR_SHOP_MORE_CARDS_PCT;
            break;
        }
    }
    if ($pct <= 0) {
        return $price;
    }
    return max(0, (int)(round($price * (100 - $pct) / 100 / 5) * 5));
}

/** Change to the Medals of a won match, in percent, from the charm (for a match of kind $kind). */
function tourCharmPayPct(array $run, string $kind): int {
    $c = tourCharm($run);
    if ($c === null) {
        return 0;
    }
    switch ($c['id']) {
        case 'nico':
        case 'kanan':
            return -tourCharmP($run, $c['id'], 'cut');
        case 'yoshiko':
        case 'karin':
        case 'tsubasa':
            return tourCharmP($run, $c['id'], 'pct');
        case 'lanzhu':
            return $kind === 'boss' ? tourCharmP($run, 'lanzhu', 'pct') : 0;
        case 'margarete':
            return $kind === 'elite' ? tourCharmP($run, 'margarete', 'pct') : 0;
        case 'izumi':
            return $kind === 'encore' ? tourCharmP($run, 'izumi', 'pct') : 0;
    }
    return 0;
}

/** A run has ended: when it earned bond or charm wins, they are owed to its account. */
function tourCharmMarkDue(array &$run): void {
    if (!empty($run['charms']) || !tourCharmEarns($run)) {
        return;
    }
    $delta = tourCharmRunDelta($run);
    if ($delta['bond'] || $delta['use'] || !empty($delta['fan'])) {
        $run['charms'] = 'pending';
    }
}

/**
 * Deliver what an ended run earned towards charms while that is still "pending". Call it with NO
 * lock held (the account host is asked over HTTP on a two-host install). Never throws. Returns the
 * run as stored afterwards, or null when nothing was done.
 */
function tourRunDeliverCharms(string $runId): ?array {
    try {
        $run = tourRunLoad($runId);
        $uid = is_array($run) ? trim((string)($run['uid'] ?? '')) : '';
        if ($run === null || $uid === '' || ($run['charms'] ?? '') !== 'pending' || tourRunIsActive($run)) {
            return null;
        }
        $res = tourMetaCall(['op' => 'charm_put', 'discord_id' => $uid, 'run_id' => $runId, 'delta' => tourCharmRunDelta($run)]);
        if (!is_array($res) || empty($res['success'])) {
            return null;
        }
        $news = is_array($res['news'] ?? null) ? $res['news'] : [];
        return tourRunWithLock($runId, static function () use ($runId, $news): ?array {
            $fresh = tourRunLoad($runId);
            if ($fresh !== null && ($fresh['charms'] ?? '') === 'pending') {
                $fresh['charms'] = 'saved';
                $fresh['charm_news'] = [
                    'bond' => array_values(is_array($news['bond'] ?? null) ? $news['bond'] : []),
                    'unlocked' => array_values(array_map('strval', is_array($news['unlocked'] ?? null) ? $news['unlocked'] : [])),
                    'level' => array_values(is_array($news['level'] ?? null) ? $news['level'] : []),
                ];
                tourRunSave($fresh);
            }
            return $fresh;
        });
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Pillow: sleep through the match of the stop the run stands on. It counts as won.
 *
 * @throws TourFail stage_mismatch
 */
function tourRunCharmSkip(array &$run, int $stop): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if ($stop !== intval($run['stop'] ?? 0) || empty(tourCharmCanView($run)['skip'])) {
        throw new TourFail('stage_mismatch');
    }
    tourCharmSpend($run);
    tourRunApplyResult($run, [
        'stop' => $stop,
        'attempt' => intval($run['attempt'] ?? 0),
        'kind' => (string)($run['plan']['stops'][$stop]['kind'] ?? ''),
        'won' => true,
        'skipped' => true,
        'turns' => 0,
        'end_reason' => 'charm',
        'room_id' => '',
        'at' => time(),
    ]);
}
