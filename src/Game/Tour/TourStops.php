<?php
/**
 * Live Tour: the stops that are not matches, shops or rests, and what a run carries besides cards.
 *
 *   gacha     roll a card of a seeded rarity and put it in the deck in place of another
 *   workshop  pay Tour Medals for a change of your choice to a deck card
 *   event     one choice between two outcomes
 *   items     single-use handicaps for the opponent of one match, set before that match starts
 *   removal   taking a Member out of the deck for the rest of the run
 *
 * Everything random here is drawn from the run code, so the same run and the same choices always
 * see the same rolls. Included by TourRun.php, whose helpers these functions use.
 */

/** The run's visit to a gacha, workshop or event stop, or null when it is not at one of that kind. */
function tourRunVisit(array $run, string $kind): ?array {
    $visit = $run['visit'] ?? null;
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== $kind || !is_array($visit)
        || intval($visit['stop'] ?? -1) !== intval($run['stop'] ?? 0)) {
        return null;
    }
    return $visit;
}

/**
 * Shared entry check of the visit actions. Returns false for a request about a stop the run has
 * already left (which changes nothing).
 *
 * @throws TourFail stage_mismatch
 */
function tourRunVisitCheck(array $run, string $kind, int $stop): bool {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return false;
    }
    if (tourRunVisit($run, $kind) === null || $stop !== intval($run['stop'] ?? 0)) {
        throw new TourFail('stage_mismatch');
    }
    return true;
}

/** Take Tour Medals out of the wallet. @throws TourFail medals_short */
function tourRunPay(array &$run, int $price): void {
    if ($price > tourRunWallet($run)) {
        throw new TourFail('medals_short');
    }
    $run['wallet']['spent'] = intval($run['wallet']['spent'] ?? 0) + max(0, $price);
}

// ── Items ────────────────────────────────────────────

/** @return array<int,string> the items the run carries */
function tourRunItems(array $run): array {
    $out = [];
    foreach (is_array($run['items'] ?? null) ? $run['items'] : [] as $id) {
        if (is_string($id) && isset(TOUR_PLAN_ITEMS[$id])) {
            $out[] = $id;
        }
    }
    return $out;
}

/** @return array<int,string> the items set against the opponent of the stop the run stands on */
function tourRunArmed(array $run): array {
    $out = [];
    foreach (is_array($run['armed'] ?? null) ? $run['armed'] : [] as $id) {
        if (is_string($id) && isset(TOUR_PLAN_ITEMS[$id])) {
            $out[] = $id;
        }
    }
    return $out;
}

/** Put an item in the bag. False when the bag is full or the item is unknown. */
function tourRunGiveItem(array &$run, string $id): bool {
    if (!isset(TOUR_PLAN_ITEMS[$id]) || count(tourRunItems($run)) + count(tourRunArmed($run)) >= tourRunItemMax($run)) {
        return false;
    }
    $run['items'] = array_merge(tourRunItems($run), [$id]);
    return true;
}

/**
 * Set an item against the opponent of the match about to start, or take it back. It is used up when
 * that match ends. Not at the Encore, whose board is prepared. One of each kind per match.
 *
 * @throws TourFail stage_mismatch, item_invalid
 */
function tourRunItemToggle(array &$run, int $stop, string $item): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'ready' || $stop !== intval($run['stop'] ?? 0)) {
        throw new TourFail('stage_mismatch');
    }
    $ps = $run['plan']['stops'][$stop] ?? [];
    $kind = (string)($ps['kind'] ?? '');
    if (!tourPlanIsMatchKind($kind) || $kind === 'encore') {
        throw new TourFail('item_invalid');
    }
    $items = tourRunItems($run);
    $armed = tourRunArmed($run);
    $at = array_search($item, $armed, true);
    if ($at !== false) {
        array_splice($armed, $at, 1);
        $items[] = $item;
    } else {
        $at = array_search($item, $items, true);
        if ($at === false || ($item === 'late_arrival' && empty($ps['stage']))) {
            throw new TourFail('item_invalid');
        }
        array_splice($items, $at, 1);
        $armed[] = $item;
    }
    $run['items'] = $items;
    $run['armed'] = $armed;
}

// ── Card removal ─────────────────────────────────────

/** Where the card that began the run at deck position $at is now, or null when it was taken out. */
function tourRunOriginIndex(array $run, int $at): ?int {
    $origin = $run['deck']['origin'] ?? null;
    if (!is_array($origin)) {
        return ($at >= 0 && $at < count($run['deck']['main'] ?? [])) ? $at : null;
    }
    $now = array_search($at, array_map('intval', array_values($origin)), true);
    return $now === false ? null : $now;
}

/** @return array<int,int> deck positions that can be taken out: every Member while the deck holds more than the minimum */
function tourRunRemovable(array $run): array {
    $cardMap = tourCardMap();
    $members = [];
    foreach (array_values($run['deck']['main'] ?? []) as $idx => $no) {
        if (tourCardIsMember($cardMap[(string)$no] ?? null)) {
            $members[] = $idx;
        }
    }
    return count($members) > TOUR_REMOVE_MIN_MEMBERS ? $members : [];
}

/**
 * Take the card at $index out of the deck. Changes and draft records are kept by position, so the
 * ones after it move up with their cards and the ones of the removed card go with it.
 *
 * @return string the card_no taken out
 */
function tourRunRemoveCard(array &$run, int $index): string {
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    if (!isset($main[$index])) {
        throw new TourFail('replace_invalid');
    }
    $origin = is_array($run['deck']['origin'] ?? null) ? array_values($run['deck']['origin']) : array_keys($main);
    $no = $main[$index];
    array_splice($main, $index, 1);
    array_splice($origin, $index, 1);
    $run['deck']['main'] = $main;
    $run['deck']['origin'] = $origin;
    foreach (['mods', 'swaps', 'charm_mods'] as $key) {
        $rows = [];
        foreach (is_array($run[$key] ?? null) ? $run[$key] : [] as $row) {
            $at = is_array($row) ? intval($row['index'] ?? -1) : -1;
            if (!is_array($row) || $at === $index) {
                continue;
            }
            if ($at > $index) {
                $row['index'] = $at - 1;
            }
            $rows[] = $row;
        }
        $run[$key] = $rows;
    }
    $run['removed'][] = ['no' => $no, 'leg' => tourRunLeg($run), 'stop' => intval($run['stop'] ?? 0)];
    return $no;
}

// ── Gacha ────────────────────────────────────────────

/**
 * One gacha roll (stream "gacha:<map>:<stop>:<roll>"): a rarity by weight, then a card of that part
 * of a best-first list. Most rolls are a Member or a Live of the run's own group; some are a guest,
 * a Member of another group. A card the deck holds four copies of, and a Live that needs a colour
 * the starter's Members do not print, is never rolled.
 *
 * @return array{no:string, tier:string, guest:bool}|null null when nothing can be rolled
 */
function tourGachaDraw(array $run, int $stop, int $roll): ?array {
    $pool = tourPoolLoad(intval($run['gen'] ?? TOUR_GEN));
    $starter = $pool['starters'][(string)($run['starter'] ?? '')] ?? null;
    if (!is_array($starter)) {
        return null;
    }
    $seed = (string)($run['seed'] ?? '');
    $stream = 'gacha:' . tourRunLeg($run) . ':' . $stop . ':' . $roll;
    $c = 0;
    $cardMap = tourCardMap();

    $tier = 'common';
    // Shiny Star (charm): the top rarity comes up more often, at the cost of the common one.
    $tiers = TOUR_GACHA_TIERS;
    $topPct = tourCharmP($run, 'mari', 'pct');
    if ($topPct > $tiers['top']['weight']) {
        $tiers['common']['weight'] -= $topPct - $tiers['top']['weight'];
        $tiers['top']['weight'] = $topPct;
    }
    $r = tcgRngDraw($seed, $stream, $c, array_sum(array_column($tiers, 'weight')));
    foreach ($tiers as $id => $t) {
        if ($r < $t['weight']) {
            $tier = (string)$id;
            break;
        }
        $r -= $t['weight'];
    }
    $group = (string)$starter['group'];
    $others = array_values(array_filter(array_keys($pool['groups'] ?? []), static fn($g): bool => (string)$g !== $group));
    // Suitcase (charm, top level): guests come up far more often.
    $guest = tcgRngDraw($seed, $stream, $c, 100) < max(TOUR_GACHA_GUEST_PCT, tourCharmP($run, 'keke', 'guest')) && $others;
    $isLive = false;
    if ($guest) {
        $list = array_values($pool['groups'][$others[tcgRngDraw($seed, $stream, $c, count($others))]]['members'] ?? []);
    } else {
        $isLive = tcgRngDraw($seed, $stream, $c, 4) === 0;
        $list = array_values($pool['groups'][$group][$isLive ? 'lives' : 'members'] ?? []);
    }

    $copies = [];
    foreach ($run['deck']['main'] ?? [] as $no) {
        $id = tcgDeckCopyIdentity((string)$no);
        $copies[$id] = ($copies[$id] ?? 0) + 1;
    }
    $colors = array_map('strval', $starter['member_colors'] ?? []);
    $usable = static function (array $entry) use ($copies, $colors, $isLive, $cardMap): bool {
        $no = (string)($entry['no'] ?? '');
        if (!isset($cardMap[$no]) || ($copies[tcgDeckCopyIdentity($no)] ?? 0) >= 4) {
            return false;
        }
        return !$isLive || !array_diff(array_map('strval', $entry['colors'] ?? []), $colors);
    };
    [$lo, $hi] = TOUR_GACHA_TIERS[$tier]['band'];
    $n = count($list);
    $from = (int)floor($lo * $n);
    $cands = array_values(array_filter(array_slice($list, $from, max(0, (int)ceil($hi * $n) - $from)), $usable));
    if (!$cands) {
        $cands = array_values(array_filter($list, $usable));
    }
    if (!$cands) {
        return null;
    }
    return ['no' => (string)$cands[tcgRngDraw($seed, $stream, $c, count($cands))]['no'], 'tier' => $tier, 'guest' => (bool)$guest];
}

/**
 * The gacha stop the run stands at, or null. "price" is what the next roll costs (the first is free),
 * "left" how many rolls remain. "card" is the card rolled and not yet taken, with the deck positions
 * it may replace ("legal") and the one proposed ("suggest"), like a draft offer.
 */
function tourRunGachaView(array $run): ?array {
    $visit = tourRunVisit($run, 'gacha');
    if ($visit === null) {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $g = is_array($run['plan']['stops'][$stop]['gacha'] ?? null) ? $run['plan']['stops'][$stop]['gacha'] : TOUR_PLAN_GACHA;
    $rolls = intval($visit['rolls'] ?? 0);
    $max = intval($g['max'] ?? 0);
    $card = null;
    if (is_array($visit['card'] ?? null)) {
        $no = (string)($visit['card']['no'] ?? '');
        [$legal, $suggest] = tourRunSwapOptions($run, [$no]);
        $card = [
            'no' => $no,
            'tier' => (string)($visit['card']['tier'] ?? 'common'),
            'guest' => !empty($visit['card']['guest']),
            'legal' => $legal[0],
            'suggest' => $suggest[0],
        ];
    }
    // The first roll is free (Shiny Star charm at its top level: the second too).
    $price = $rolls <= tourCharmP($run, 'mari', 'free') ? 0 : tourRerollPrice($run, intval($g['price'] ?? 0));
    $terms = tourRerollTerms($run, $price, $max - $rolls);
    return ['stop' => $stop, 'rolls' => $rolls, 'left' => $terms['left'], 'price' => $terms['price'], 'card' => $card] + $terms;
}

/**
 * Roll the gacha. A card rolled before and not taken is given up.
 *
 * @throws TourFail stage_mismatch, item_invalid (no roll left), medals_short, tour_unavailable
 */
function tourRunGachaRoll(array &$run, int $stop): void {
    if (!tourRunVisitCheck($run, 'gacha', $stop)) {
        return;
    }
    $view = tourRunGachaView($run);
    if ($view['left'] <= 0) {
        throw new TourFail('item_invalid');
    }
    if ($view['price'] > tourRunWallet($run)) {
        throw new TourFail('medals_short');
    }
    $card = tourGachaDraw($run, $stop, $view['rolls']);
    if ($card === null) {
        throw new TourFail('tour_unavailable');
    }
    tourRerollPay($run, $view);
    $run['visit']['rolls'] = $view['rolls'] + 1;
    $run['visit']['card'] = $card;
}

/**
 * Put the rolled card into the deck in place of the card at $replaceIndex.
 *
 * @throws TourFail stage_mismatch, pick_invalid (nothing rolled), replace_invalid
 */
function tourRunGachaTake(array &$run, int $stop, int $replaceIndex): void {
    if (!tourRunVisitCheck($run, 'gacha', $stop)) {
        return;
    }
    $view = tourRunGachaView($run);
    if (!is_array($view['card'])) {
        throw new TourFail('pick_invalid');
    }
    tourRunSwapIn($run, $stop, $view['card']['no'], $replaceIndex, $view['card']['legal']);
    $run['visit']['card'] = null;
}

// ── Workshop ─────────────────────────────────────────

/**
 * Every change a workshop sells for the deck card at $index, with its price: the kinds the card can
 * still take, a Heart in each colour the deck's Lives ask for, one Heart less in each colour the
 * Live needs.
 *
 * @param array<int,string> $colors tourRunHeartColors($run)
 * @return array<int,array{type:string, value:int, color:string, price:int}>
 */
function tourModOptionsAt(array $run, int $index, array $colors): array {
    $card = tourCardMap()[(string)($run['deck']['main'][$index] ?? '')] ?? null;
    if ($card === null) {
        return [];
    }
    $have = tourRunModKindsAt($run, $index);
    if (count($have) >= TOUR_MOD_MAX_PER_CARD) {
        return [];
    }
    $out = [];
    foreach (tourModKindsFor($card, $have) as $kind) {
        // Birdhouse (charm): workshops charge less.
        $price = (int)(round(tourRunPrice($run, intval(TOUR_WORKSHOP_PRICES[$kind] ?? 0)) * (100 - tourCharmP($run, 'kotori', 'pct')) / 100 / 5) * 5);
        $price = tourStarterWorkPrice($run, $price);
        if ($kind === 'heart') {
            foreach ($colors as $col) {
                $out[] = ['type' => 'heart', 'value' => 1, 'color' => (string)$col, 'price' => $price];
            }
        } elseif ($kind === 'easier') {
            $seen = [];
            foreach ($card['required_hearts'] as $h) {
                $col = (string)($h['color'] ?? '');
                if (intval($h['count'] ?? 0) > 0 && !isset($seen[$col])) {
                    $seen[$col] = true;
                    $out[] = ['type' => 'easier', 'value' => 1, 'color' => $col, 'price' => $price];
                }
            }
        } else {
            $out[] = ['type' => $kind, 'value' => 1, 'color' => '', 'price' => $price];
        }
    }
    return $out;
}

/**
 * The deck positions a Workshop change of kind $kind bought for the card at $index goes on: that
 * card and, with Matching Set (permanent upgrade), more copies of it: one more, two more, then all.
 * Copies that already have this kind of change, or as many changes as a card can take, are left out.
 * Copies with the same changes as the chosen one come first, then plain ones.
 *
 * @return array<int,int>
 */
function tourWorkshopTargets(array $run, int $index, string $kind): array {
    $lv = tourMetaLv($run, 'matching_set');
    if ($lv <= 0) {
        return [$index];
    }
    $id = tourCardCopyId((string)($run['deck']['main'][$index] ?? ''));
    $own = tourRunModsKey($run, $index);
    $groups = [[], [], []];
    foreach (array_values($run['deck']['main'] ?? []) as $idx => $no) {
        if ($idx === $index || tourCardCopyId((string)$no) !== $id) {
            continue;
        }
        $have = tourRunModKindsAt($run, $idx);
        if (count($have) >= TOUR_MOD_MAX_PER_CARD || in_array($kind, $have, true)) {
            continue;
        }
        $key = tourRunModsKey($run, $idx);
        $groups[$key === $own ? 0 : ($key === '' ? 1 : 2)][] = $idx;
    }
    $more = array_merge(...$groups);
    $top = count(TOUR_META_UPGRADES['matching_set']);
    return array_merge([$index], $lv >= $top ? $more : array_slice($more, 0, $lv));
}

/** What tells copies of one card from other cards, whichever printing they are. */
function tourCardCopyId(string $no): string {
    require_once __DIR__ . '/../../../deckgen.php';
    return tcgDeckCopyIdentity($no);
}

/** The changes on the deck card at $index as one string ('' for a plain card): equal for copies that are alike. */
function tourRunModsKey(array $run, int $index): string {
    $keys = array_map(static fn(array $m): string => implode(':', [$m['type'] ?? '', $m['value'] ?? '', $m['color'] ?? '', $m['skill'] ?? '']), tourRunModsAt($run, $index));
    sort($keys);
    return implode('|', $keys);
}

/**
 * Matching Set at its top level: a copy that joins the deck later gets the Workshop changes its card
 * already has (from the copy with the most of them). Called when the card at $index has just come in.
 */
function tourWorkshopMatchNewCopy(array &$run, int $index): void {
    if (tourMetaLv($run, 'matching_set') < count(TOUR_META_UPGRADES['matching_set'])) {
        return;
    }
    $no = (string)($run['deck']['main'][$index] ?? '');
    $id = tourCardCopyId($no);
    $byCopy = [];
    foreach ($run['mods'] ?? [] as $m) {
        $at = intval($m['index'] ?? -1);
        if (!empty($m['work']) && $at !== $index && tourCardCopyId((string)($run['deck']['main'][$at] ?? '')) === $id) {
            $byCopy[$at][] = $m;
        }
    }
    $best = [];
    foreach ($byCopy as $mods) {
        if (count($mods) > count($best)) {
            $best = $mods;
        }
    }
    foreach ($best as $m) {
        $run['mods'][] = ['index' => $index, 'no' => $no] + $m;
    }
}

/**
 * The workshop the run stands at, or null. "cards" lists the deck cards that can take a change, one
 * row for all copies of a card that are alike, with what each may buy. A change that goes on more
 * than one copy says on how many ("copies").
 */
function tourRunWorkshopView(array $run): ?array {
    $visit = tourRunVisit($run, 'workshop');
    if ($visit === null) {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $max = intval($run['plan']['stops'][$stop]['workshop']['max'] ?? TOUR_PLAN_WORKSHOP_MAX) + tourCharmP($run, 'kotori', 'more');
    $colors = tourRunHeartColors($run);
    $cards = [];
    $seen = [];
    foreach (array_values(array_map('strval', $run['deck']['main'] ?? [])) as $idx => $no) {
        $key = $no . '|' . tourRunModsKey($run, $idx);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $mods = tourModOptionsAt($run, $idx, $colors);
        foreach ($mods as $i => $m) {
            $copies = count(tourWorkshopTargets($run, $idx, $m['type']));
            if ($copies > 1) {
                $mods[$i]['copies'] = $copies;
            }
        }
        if ($mods) {
            $cards[] = ['index' => $idx, 'no' => $no, 'mods' => $mods];
        }
    }
    $bought = intval($visit['bought'] ?? 0);
    return ['stop' => $stop, 'bought' => $bought, 'left' => max(0, $max - $bought), 'cards' => $cards];
}

/**
 * Buy change $choice (a position in tourModOptionsAt) for the deck card at $index.
 *
 * @throws TourFail stage_mismatch, item_invalid (the workshop has sold all it sells), pick_invalid, medals_short
 */
function tourRunWorkshopBuy(array &$run, int $stop, int $index, int $choice): void {
    if (!tourRunVisitCheck($run, 'workshop', $stop)) {
        return;
    }
    $view = tourRunWorkshopView($run);
    if ($view['left'] <= 0) {
        throw new TourFail('item_invalid');
    }
    $mod = tourModOptionsAt($run, $index, tourRunHeartColors($run))[$choice] ?? null;
    if (!is_array($mod)) {
        throw new TourFail('pick_invalid');
    }
    tourRunPay($run, $mod['price']);
    foreach (tourWorkshopTargets($run, $index, $mod['type']) as $idx) {
        $run['mods'][] = [
            'index' => $idx,
            'no' => (string)$run['deck']['main'][$idx],
            'type' => $mod['type'],
            'value' => $mod['value'],
            'color' => $mod['color'],
            'leg' => tourRunLeg($run),
            'work' => true,
        ];
    }
    $run['visit']['bought'] = $view['bought'] + 1;
    if (tourStarterIs($run, 'muse')) {
        tourStarterUse($run, 'deck_work');
    }
}

// ── Events ───────────────────────────────────────────

/**
 * The event of the stop the run stands at with everything its two options would do, or null.
 * Whatever an option draws at random (stream "event:<map>:<stop>") is drawn here, so the view and
 * the pick agree.
 *
 * @return array{id:string, a:array, b:array}|null each option: ok, and where it applies card (card_no),
 *   index (its deck position), item, change, win (the wager's coin)
 */
function tourRunEventPlan(array $run): ?array {
    if (tourRunVisit($run, 'event') === null) {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $id = (string)($run['plan']['stops'][$stop]['event']['id'] ?? '');
    if (!in_array($id, TOUR_PLAN_EVENTS, true)) {
        return null;
    }
    $seed = (string)($run['seed'] ?? '');
    $stream = 'event:' . tourRunLeg($run) . ':' . $stop;
    $c = 0;
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    $wallet = tourRunWallet($run);
    $a = ['ok' => true];
    $b = ['ok' => true];
    if ($id === 'overtime') {
        // One more point on a Live of the deck, paid for with Stamina the run can spare.
        $cardMap = tourCardMap();
        $lives = [];
        foreach ($main as $idx => $no) {
            $card = $cardMap[$no] ?? null;
            $have = tourRunModKindsAt($run, $idx);
            if (tourCardIsLive($card) && count($have) < TOUR_MOD_MAX_PER_CARD && in_array('score', tourModKindsFor($card, $have), true)) {
                $lives[] = $idx;
            }
        }
        if ($lives) {
            $at = $lives[tcgRngDraw($seed, $stream, $c, count($lives))];
            $a += ['index' => $at, 'card' => $main[$at], 'change' => ['type' => 'score', 'value' => 1, 'color' => '']];
        }
        $a['ok'] = $lives && intval($run['stamina'] ?? 0) >= 2;
    } elseif ($id === 'vendor') {
        $ids = array_keys(TOUR_PLAN_ITEMS);
        $a['item'] = (string)$ids[tcgRngDraw($seed, $stream, $c, count($ids))];
        $a['ok'] = $wallet >= tourRunPrice($run, TOUR_EVENT_VENDOR_PRICE) && count(tourRunItems($run)) + count(tourRunArmed($run)) < tourRunItemMax($run);
    } elseif ($id === 'wager') {
        $a['win'] = tcgRngDraw($seed, $stream, $c, 2) === 1;
        $a['ok'] = $wallet >= TOUR_EVENT_WAGER_STAKE;
    } elseif ($id === 'clearout') {
        // The starter's weakest Member that is still in the deck.
        $removable = tourRunRemovable($run);
        $at = null;
        try {
            $starter = tourPoolLoad(intval($run['gen'] ?? TOUR_GEN))['starters'][(string)($run['starter'] ?? '')] ?? [];
        } catch (Throwable $e) {
            $starter = [];
        }
        foreach (array_map('intval', $starter['weak_members'] ?? []) as $first) {
            $now = tourRunOriginIndex($run, $first);
            if ($now !== null && in_array($now, $removable, true)) {
                $at = $now;
                break;
            }
        }
        $at = $at ?? ($removable[0] ?? null);
        if ($at !== null) {
            $a += ['index' => $at, 'card' => $main[$at]];
        }
        $a['ok'] = $at !== null;
    } elseif ($id === 'promoter' || $id === 'charm') {
        // A relic the run does not hold yet: free with a curse for this map (promoter), or for Medals (charm).
        $a['relic'] = (string)(tourRunRelicDraw($run, $stream . ':relic', 1)[0] ?? '');
        $a['ok'] = $a['relic'] !== '';
        if ($id === 'promoter') {
            $a['curse'] = tourRunCurseDraw($run, $stream . ':curse');
            $a['ok'] = $a['ok'] && $a['curse'] !== '';
        } else {
            $a['ok'] = $a['ok'] && $wallet >= tourRunStallPrice($run);
        }
    }
    return ['id' => $id, 'a' => $a, 'b' => $b];
}

/** The event the run stands at, as the client may see it (never the wager's coin), or null. */
function tourRunEventView(array $run): ?array {
    $plan = tourRunEventPlan($run);
    if ($plan === null) {
        return null;
    }
    // The number each option's text names (Medals, or Stamina for Overtime's first option).
    $numbers = [
        'fan_letter' => [TOUR_EVENT_LETTER_MEDALS, 1],
        'overtime' => [1, TOUR_EVENT_OVERTIME_MEDALS],
        'vendor' => [tourRunPrice($run, TOUR_EVENT_VENDOR_PRICE), 0],
        'promoter' => [0, 0],
        'charm' => [tourRunStallPrice($run), 0],
        'wager' => [TOUR_EVENT_WAGER_STAKE, 0],
        'clearout' => [0, TOUR_EVENT_CLEAROUT_MEDALS],
    ][$plan['id']];
    $options = [];
    foreach (['a', 'b'] as $n => $key) {
        $o = $plan[$key];
        $options[] = [
            'id' => $key,
            'can' => !empty($o['ok']),
            'card' => (string)($o['card'] ?? ''),
            'item' => (string)($o['item'] ?? ''),
            'relic' => (string)($o['relic'] ?? ''),
            'curse' => (string)($o['curse'] ?? ''),
            'n' => $numbers[$n],
            'prize' => ($plan['id'] === 'wager' && $key === 'a') ? TOUR_EVENT_WAGER_WIN : 0,
        ];
    }
    return ['stop' => intval($run['stop'] ?? 0), 'id' => $plan['id'], 'options' => $options];
}

/**
 * Choose an option of the event (0 = the first, 1 = the second) and move on. What it did is kept in
 * last_result ("gain") for the client to say.
 *
 * @throws TourFail stage_mismatch, pick_invalid (no such option, or one the run cannot take)
 */
function tourRunEventPick(array &$run, int $stop, int $choice): void {
    if (!tourRunVisitCheck($run, 'event', $stop)) {
        return;
    }
    $plan = tourRunEventPlan($run);
    $key = [0 => 'a', 1 => 'b'][$choice] ?? '';
    if ($plan === null || $key === '' || empty($plan[$key]['ok'])) {
        throw new TourFail('pick_invalid');
    }
    $o = $plan[$key];
    $id = $plan['id'];
    $stamina = 0;
    $medals = 0;
    $gain = ['event' => $id, 'choice' => $key];
    $full = intval($run['stamina'] ?? 0) >= intval($run['stamina_max'] ?? TOUR_STAMINA);
    switch ($id . ':' . $key) {
        case 'fan_letter:a':
            if ($full) {
                $medals = TOUR_EVENT_LETTER_MEDALS;
            } else {
                $stamina = 1;
            }
            break;
        case 'fan_letter:b':
            $gain['reroll'] = 1;
            break;
        case 'overtime:a':
            $stamina = -1;
            $run['mods'][] = ['index' => $o['index'], 'no' => $o['card'], 'leg' => tourRunLeg($run)] + $o['change'];
            $gain['card'] = $o['card'];
            $gain['change'] = $o['change'];
            break;
        case 'overtime:b':
            $medals = TOUR_EVENT_OVERTIME_MEDALS;
            break;
        case 'vendor:a':
            $medals = -tourRunPrice($run, TOUR_EVENT_VENDOR_PRICE);
            tourRunGiveItem($run, $o['item']);
            $gain['item'] = $o['item'];
            break;
        case 'wager:a':
            $medals = !empty($o['win']) ? TOUR_EVENT_WAGER_WIN - TOUR_EVENT_WAGER_STAKE : -TOUR_EVENT_WAGER_STAKE;
            $gain['wager'] = !empty($o['win']) ? 'win' : 'lose';
            break;
        case 'clearout:a':
            $gain['removed'] = tourRunRemoveCard($run, $o['index']);
            break;
        case 'clearout:b':
            $medals = TOUR_EVENT_CLEAROUT_MEDALS;
            break;
        case 'promoter:a':
            tourRunGiveRelic($run, $o['relic']);
            tourRunGiveCurse($run, $o['curse']);
            $gain['relic'] = $o['relic'];
            $gain['curse'] = $o['curse'];
            break;
        case 'charm:a':
            $medals = -tourRunStallPrice($run);
            tourRunGiveRelic($run, $o['relic']);
            $gain['relic'] = $o['relic'];
            break;
        default:
            // Walking away (vendor, wager): nothing happens.
            break;
    }
    $run['stamina'] = intval($run['stamina'] ?? 0) + $stamina;
    if ($medals > 0) {
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $medals;
    } elseif ($medals < 0) {
        $run['wallet']['spent'] = intval($run['wallet']['spent'] ?? 0) - $medals;
    }
    if (!empty($gain['reroll'])) {
        $run['mod_rerolls'] = max(0, intval($run['mod_rerolls'] ?? 0)) + 1;
    }
    $run['last_result'] = [
        'stop' => $stop, 'leg' => tourRunLeg($run), 'kind' => 'event', 'won' => true, 'stamina_delta' => $stamina,
        'coins_delta' => 0, 'medals_delta' => $medals, 'turns' => 0, 'voided' => false, 'gain' => $gain,
    ];
    tourRunEnter($run, $stop + 1);
}

/** What the relic stall event charges (Paper Lantern charm: less from its second level). */
function tourRunStallPrice(array $run): int {
    return (int)(round(tourRunPrice($run, TOUR_EVENT_CHARM_PRICE) * (100 - tourCharmP($run, 'ginko', 'stall')) / 100 / 5) * 5);
}
