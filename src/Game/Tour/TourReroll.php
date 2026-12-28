<?php
/**
 * Live Tour — rerolls: what one costs where the run stands, and the ones that have no charm or stop
 * of their own (Merch Booth stock, a card offer after a win, the Intermission).
 *
 * Every reroll goes through tourRerollTerms, so all of them follow the same order: free by a charm,
 * free by Second Look (run upgrade: the first reroll at every stop), free by a Reroll Token
 * (permanent upgrade), else paid in Tour Medals less Reroll Discount (permanent upgrade).
 *
 * Before all of these, the Superstar!! cheer deck restocks its first Merch Booth on each map for free.
 *
 *   meta_st{look: the stop Second Look was last used at,
 *           draws: [stop, rerolls of its card offer, copy identities of the cards turned down]}
 *   shop{rolls: how often this shop was restocked, seen: copy identities of the cards turned down}
 *    mod{paid: rerolls paid for at this Intermission}
 */

/** Tour Medals for a reroll, and how many one stop allows. */
const TOUR_REROLL = [
    'shop' => ['price' => 30, 'max' => 2],
    'draft' => ['price' => 30, 'max' => 2],
    'mod' => ['price' => 45, 'max' => 2],
];
/** Second Look, a run upgrade every shop sells. */
const TOUR_LOOK_PERK = 'second_look';
const TOUR_LOOK_PRICE = 120;

/** The stop a run stands at, as a key: Second Look is used once for each. */
function tourRerollStopKey(array $run): string {
    return tourRunLeg($run) . ':' . (($run['stage'] ?? '') === 'mod' ? 'mod' : intval($run['stop'] ?? 0));
}

/** True while Second Look still makes a reroll free where the run stands. */
function tourRerollLook(array $run): bool {
    return tourRunHasPerk($run, TOUR_LOOK_PERK) && (string)($run['meta_st']['look'] ?? '') !== tourRerollStopKey($run);
}

/** What a reroll of base price $base costs this run, $pct percent less (a charm), then Reroll Discount. */
function tourRerollPrice(array $run, int $base, int $pct = 0): int {
    $price = tourRunPrice($run, $base) * (100 - $pct) / 100 * (100 - tourMetaVal($run, 'reroll_deal')) / 100;
    return $price <= 0 ? 0 : max(5, (int)(round($price / 5) * 5));
}

/**
 * The next reroll here: {left, price} and, when it is free for that reason, look or token = true.
 *
 * @param int $price what it costs when nothing makes it free (0 = a charm already does)
 */
function tourRerollTerms(array $run, int $price, int $left, bool $tokens = true): array {
    $out = ['left' => max(0, $left), 'price' => $price];
    if ($price <= 0 || $left <= 0) {
        return $out;
    }
    if (tourRerollLook($run)) {
        return ['price' => 0, 'look' => true] + $out;
    }
    return $tokens && tourMetaTokens($run) > 0 ? ['price' => 0, 'token' => true] + $out : $out;
}

/** Pay for a reroll by its terms. @throws TourFail item_invalid (none left), medals_short */
function tourRerollPay(array &$run, array $terms): void {
    if ($terms['left'] <= 0) {
        throw new TourFail('item_invalid');
    }
    tourRunPay($run, $terms['price']);
    if (!empty($terms['deck'])) {
        tourStarterUse($run, 'deck_shop');
    } elseif (!empty($terms['look'])) {
        if (!is_array($run['meta_st'] ?? null)) {
            $run['meta_st'] = [];
        }
        $run['meta_st']['look'] = tourRerollStopKey($run);
    } elseif (!empty($terms['token'])) {
        tourMetaSpendToken($run);
    }
}

// ── Merch Booth ──────────────────────────────────────

/** Restocking the shop the run stands in. Nothing is left to do once all its cards were bought. */
function tourShopRestockTerms(array $run): array {
    $bought = is_array($run['shop']['bought'] ?? null) ? $run['shop']['bought'] : [];
    $open = 0;
    foreach (array_keys(array_values($run['plan']['stops'][intval($run['stop'] ?? 0)]['stock']['cards'] ?? [])) as $i) {
        $open += empty($bought['card' . $i]) ? 1 : 0;
    }
    // Sketch Board (charm): rerolls cost less in a shop.
    $price = tourRerollPrice($run, TOUR_REROLL['shop']['price'], tourCharmP($run, 'rina', 'pct'));
    $left = $open > 0 ? TOUR_REROLL['shop']['max'] - intval($run['shop']['rolls'] ?? 0) : 0;
    if ($price > 0 && $left > 0 && tourStarterIs($run, 'superstar_cheer') && tourStarterUnused($run, 'deck_shop')) {
        return ['left' => $left, 'price' => 0, 'deck' => true];
    }
    return tourRerollTerms($run, $price, $left);
}

/**
 * Other cards, another item and other upgrades (stream "restock:<map>:<stop>:<roll>"). What was
 * bought here stays sold; the Stamina refill, the Intermission reroll and the card removal stay.
 *
 * @throws TourFail stage_mismatch, item_invalid (no restock left), medals_short, tour_unavailable
 */
function tourRunShopRestock(array &$run, int $stop): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    $view = tourRunShopView($run);
    if ($view === null || $stop !== $view['stop']) {
        throw new TourFail('stage_mismatch');
    }
    $bought = is_array($run['shop']['bought'] ?? null) ? $run['shop']['bought'] : [];
    $stock = $run['plan']['stops'][$stop]['stock'];
    $seed = (string)($run['seed'] ?? '');
    $roll = intval($run['shop']['rolls'] ?? 0) + 1;
    $stream = 'restock:' . tourRunLeg($run) . ':' . $stop . ':' . $roll;
    $cardMap = tourCardMap();

    // A card turned down here does not come back.
    $cards = array_values($stock['cards'] ?? []);
    $offered = array_fill_keys(array_map('strval', $run['shop']['seen'] ?? []), true);
    $open = [];
    $shape = [];
    foreach ($cards as $i => $it) {
        $offered[tcgDeckCopyIdentity((string)($it['no'] ?? ''))] = true;
        $seen = array_map('strval', array_keys($offered));
        if (empty($bought['card' . $i])) {
            $open[] = $i;
            $shape[] = tourCardIsLive($cardMap[(string)($it['no'] ?? '')] ?? null) ? 'L' : 'M';
        }
    }
    if ($open) {
        try {
            $new = tourPlanOffer($seed, $stream, tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)), (string)($run['starter'] ?? ''), $cardMap, $shape, TOUR_PLAN_SHOP_BAND, $offered);
        } catch (Throwable $e) {
            throw new TourFail('tour_unavailable');
        }
        foreach ($open as $n => $i) {
            $cards[$i]['no'] = (string)$new[$n];
        }
    }

    // Upgrades the run does not have: the ones not on the shelf come first.
    $perks = array_values($stock['perks'] ?? []);
    $shown = array_map(static fn(array $it): string => (string)($it['id'] ?? ''), $perks);
    $ids = array_values(array_filter(array_keys(TOUR_PLAN_PERKS), static fn(string $id): bool => !tourRunHasPerk($run, $id)));
    $c = 0;
    tcgRngShuffle($ids, $seed, $stream . ':perks', $c);
    $ids = array_merge(array_values(array_diff($ids, $shown)), array_values(array_intersect($ids, $shown)));
    foreach ($perks as $i => $it) {
        if (!tourRunHasPerk($run, $shown[$i]) && $ids) {
            $id = (string)array_shift($ids);
            $perks[$i] = ['id' => $id, 'price' => TOUR_PLAN_PERKS[$id]];
        }
    }

    if (is_array($stock['item'] ?? null) && empty($bought['tool'])) {
        $items = array_values(array_diff(array_keys(TOUR_PLAN_ITEMS), [(string)($stock['item']['id'] ?? '')]));
        $ci = 0;
        $id = (string)$items[tcgRngDraw($seed, $stream . ':item', $ci, count($items))];
        $stock['item'] = ['id' => $id, 'price' => TOUR_PLAN_ITEMS[$id]];
    }

    tourRerollPay($run, $view['restock']);
    $run['plan']['stops'][$stop]['stock'] = ['cards' => $cards, 'perks' => $perks] + $stock;
    $run['shop']['rolls'] = $roll;
    $run['shop']['seen'] = $seen ?? [];
}

// ── Card offer after a win ───────────────────────────

/** How often the card offer the run stands at was rerolled. */
function tourDraftDraws(array $run): int {
    $d = $run['meta_st']['draws'] ?? null;
    return is_array($d) && ($d[0] ?? '') === tourRerollStopKey($run) ? intval($d[1] ?? 0) : 0;
}

function tourDraftRerollTerms(array $run): array {
    return tourRerollTerms($run, tourRerollPrice($run, TOUR_REROLL['draft']['price']), TOUR_REROLL['draft']['max'] - tourDraftDraws($run));
}

/**
 * Other cards to choose from, as many as before and from the same part of the list.
 *
 * @throws TourFail stage_mismatch, item_invalid (no reroll left, or the second card of an offer),
 *                  medals_short, tour_unavailable
 */
function tourRunDraftReroll(array &$run, int $stop): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft' || $stop !== intval($run['stop'] ?? 0) || !is_array($offer) || !$offer) {
        throw new TourFail('stage_mismatch');
    }
    if (intval($run['draft2'] ?? -1) === $stop) {
        throw new TourFail('item_invalid');
    }
    $terms = tourDraftRerollTerms($run);
    $draws = tourDraftDraws($run) + 1;
    $cardMap = tourCardMap();
    // A card turned down here does not come back.
    $offered = $draws > 1 ? array_fill_keys(array_map('strval', $run['meta_st']['draws'][2] ?? []), true) : [];
    $shape = [];
    foreach ($offer as $no) {
        $offered[tcgDeckCopyIdentity((string)$no)] = true;
        $shape[] = tourCardIsLive($cardMap[(string)$no] ?? null) ? 'L' : 'M';
    }
    $seen = array_map('strval', array_keys($offered));
    try {
        $new = tourPlanOffer(
            (string)($run['seed'] ?? ''), 'meta:reroll:' . tourRunLeg($run) . ':' . $stop . ':' . $draws,
            tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)), (string)($run['starter'] ?? ''), $cardMap, $shape,
            TOUR_PLAN_LAYERS[$stop]['band'] ?? [0.15, 0.65], $offered
        );
    } catch (Throwable $e) {
        throw new TourFail('tour_unavailable');
    }
    tourRerollPay($run, $terms);
    $run['meta_st']['draws'] = [tourRerollStopKey($run), $draws, $seen];
    $run['plan']['stops'][$stop]['offer'] = array_values(array_map('strval', $new));
}

// ── Intermission ─────────────────────────────────────

/**
 * A reroll at the Intermission beyond the ones the run holds: free by Second Look, else paid. The
 * Spotlight level "No rerolls" allows none.
 */
function tourModRerollTerms(array $run): array {
    $left = tourRunSpotHas($run, 'no_reroll') ? 0 : TOUR_REROLL['mod']['max'] - intval($run['mod']['paid'] ?? 0);
    return tourRerollTerms($run, tourRerollPrice($run, TOUR_REROLL['mod']['price']), $left, false);
}
