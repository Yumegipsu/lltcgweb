<?php
/**
 * Live Tour — what the account's permanent upgrades do inside a run (the table is in TourMeta.php).
 * A run keeps the levels it began with in "meta"; what an upgrade has used up is in "meta_st":
 *
 *   meta_st{shop: "leg:stop" of the first shop of the Tour, draft: 1 once the first card offer was
 *           made, tokens: Reroll Tokens left}
 */

/** The level of permanent upgrade $id this run began with. */
function tourMetaLv(array $run, string $id): int {
    return tourMetaLevels($run['meta'] ?? [])[$id] ?? 0;
}

/** What that level gives (its number from TOUR_META_VALUES, or the level itself). */
function tourMetaVal(array $run, string $id): int {
    return tourMetaValueAt($id, tourMetaLv($run, $id));
}

/** Reroll Tokens the run has left. */
function tourMetaTokens(array $run): int {
    return max(0, intval($run['meta_st']['tokens'] ?? 0));
}

function tourMetaSpendToken(array &$run): void {
    if (!is_array($run['meta_st'] ?? null)) {
        $run['meta_st'] = [];
    }
    $run['meta_st']['tokens'] = max(0, tourMetaTokens($run) - 1);
}

/** A Tour begins. Souvenir: random items. Reroll Token: the tokens. */
function tourMetaRunStart(array &$run): void {
    $run['meta_st'] = ['tokens' => tourMetaLv($run, 'reroll_token')];
    $ids = array_keys(TOUR_PLAN_ITEMS);
    $n = 0;
    for ($i = 0; $i < tourMetaLv($run, 'souvenir') && $ids; $i++) {
        tourRunGiveItem($run, (string)$ids[tcgRngDraw((string)($run['seed'] ?? ''), 'meta:item', $n, count($ids))]);
    }
}

/** The run steps onto a stop. Loose Change: the first shop of the Tour is the cheap one. */
function tourMetaOnVisit(array &$run, string $kind, int $stop): void {
    if ($kind === 'shop' && !isset($run['meta_st']['shop'])) {
        if (!is_array($run['meta_st'] ?? null)) {
            $run['meta_st'] = [];
        }
        $run['meta_st']['shop'] = tourRunLeg($run) . ':' . $stop;
    }
}

/** Percent off every price where the run stands (Loose Change, in the first shop of the Tour). */
function tourMetaPriceCut(array $run): int {
    if (($run['stage'] ?? '') !== 'shop' || ($run['meta_st']['shop'] ?? '') !== tourRunLeg($run) . ':' . intval($run['stop'] ?? 0)) {
        return 0;
    }
    return tourMetaVal($run, 'loose_change');
}

/**
 * Warm-up: extra cards in the opening hand of the first match of the Tour (and, from level 2, of
 * every map). A match played again is not a first match.
 */
function tourMetaWarmupCards(array $run): int {
    $lv = tourMetaLv($run, 'warmup');
    if ($lv <= 0) {
        return 0;
    }
    $results = is_array($run['results'] ?? null) ? $run['results'] : [];
    if (!$results) {
        return $lv >= 3 ? 2 : 1;
    }
    $leg = tourRunLeg($run);
    foreach ($results as $res) {
        if (is_array($res) && intval($res['leg'] ?? 0) === $leg) {
            return 0;
        }
    }
    return $lv >= 2 ? 1 : 0;
}

/** What the upgrades do to a match room about to start (not the Encore, whose board is prepared). */
function tourMetaRoomSetup(array $state, array $run): array {
    $n = tourMetaWarmupCards($run);
    $deck = $state['players']['p1']['main_deck'] ?? null;
    if ($n > 0 && is_array($deck) && count($deck) > $n) {
        $drawn = array_splice($deck, 0, $n);
        $state['players']['p1']['main_deck'] = array_values($deck);
        $state['players']['p1']['hand'] = array_values(array_merge($state['players']['p1']['hand'] ?? [], $drawn));
    }
    return $state;
}

/** Trainee Bench: the first card offer of a Tour holds one more card. */
function tourMetaExtendOffer(array &$run, int $stop): void {
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!is_array($offer) || !$offer || !empty($run['meta_st']['draft'])) {
        return;
    }
    if (!is_array($run['meta_st'] ?? null)) {
        $run['meta_st'] = [];
    }
    $run['meta_st']['draft'] = 1;
    if (tourMetaLv($run, 'trainee') <= 0) {
        return;
    }
    try {
        $offered = [];
        foreach ($offer as $no) {
            $offered[tcgDeckCopyIdentity((string)$no)] = true;
        }
        $more = tourPlanOffer(
            (string)($run['seed'] ?? ''), 'meta:offer', tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)),
            (string)($run['starter'] ?? ''), tourCardMap(), ['M'], [0.0, 1.0], $offered
        );
        $run['plan']['stops'][$stop]['offer'] = array_values(array_merge(array_map('strval', $offer), $more));
    } catch (Throwable $e) {
        // The planned offer stands.
    }
}

/**
 * Reroll Token at a card offer: other cards to choose from, as many as before.
 *
 * @throws TourFail stage_mismatch, item_invalid (no token left, or the second card of an offer)
 */
function tourMetaDraftReroll(array &$run, int $stop): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft' || $stop !== intval($run['stop'] ?? 0) || !is_array($offer) || !$offer) {
        throw new TourFail('stage_mismatch');
    }
    if (tourMetaTokens($run) <= 0 || intval($run['draft2'] ?? -1) === $stop) {
        throw new TourFail('item_invalid');
    }
    $cardMap = tourCardMap();
    $offered = [];
    $shape = [];
    foreach ($offer as $no) {
        $offered[tcgDeckCopyIdentity((string)$no)] = true;
        $shape[] = tourCardIsLive($cardMap[(string)$no] ?? null) ? 'L' : 'M';
    }
    try {
        $new = tourPlanOffer(
            (string)($run['seed'] ?? ''), 'meta:reroll:' . tourRunLeg($run) . ':' . $stop . ':' . tourMetaTokens($run),
            tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)), (string)($run['starter'] ?? ''), $cardMap, $shape, [0.15, 0.65], $offered
        );
    } catch (Throwable $e) {
        throw new TourFail('tour_unavailable');
    }
    $run['plan']['stops'][$stop]['offer'] = array_values(array_map('strval', $new));
    tourMetaSpendToken($run);
}

/**
 * Second Charm Pocket at a rest stop: the charm carried and the spare trade places. Allowed from the
 * rest until the run steps onto its next stop.
 *
 * @throws TourFail stage_mismatch
 */
function tourMetaCharmSwitch(array &$run): void {
    $spare = $run['charm_spare'] ?? null;
    if (!tourRunIsActive($run) || empty($run['rest_switch']) || !is_array($spare) || !isset(TOUR_CHARMS[(string)($spare['id'] ?? '')]) || !empty($run['room'])) {
        throw new TourFail('stage_mismatch');
    }
    $old = tourCharm($run);
    tourCharmSwap($run, $spare);
    $run['charm_spare'] = $old;
}

/** The spare charm of a run ({id, lv}) or null. */
function tourMetaSpare(array $run): ?array {
    $s = $run['charm_spare'] ?? null;
    if (!is_array($s) || !isset(TOUR_CHARMS[(string)($s['id'] ?? '')])) {
        return null;
    }
    return ['id' => (string)$s['id'], 'lv' => max(1, min(count(TOUR_CHARM_LV_NEED), intval($s['lv'] ?? 1)))];
}
