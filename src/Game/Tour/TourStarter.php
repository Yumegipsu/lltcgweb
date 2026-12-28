<?php
/**
 * Live Tour — deck bonuses: each starter deck has one of its own for the whole Tour. The slow decks
 * get help in matches, the fast ones a small perk between them. The bonus follows from the run's
 * "starter", so nothing is stored but what was used up on the current map:
 *
 *   meta_st{deck_shop, deck_work: the map the once-per-map bonus was last used on}
 *
 *   hasunosora        opponents never play a Live on turn 1
 *   sunshine          the Yell reveals 1 more card on turns 1 to 3
 *   nijigasaki_cheer  the Yell reveals 2 more cards on turns 1 to 3
 *   nijigasaki        every card offer has 1 more card
 *   superstar_cheer   the first Merch Booth reroll on each map is free
 *   muse              the first Workshop change on each map is half price
 *   liella            1 more reroll at every Intermission
 */

/** Cards the Yell reveals on top of the Blades, and the last turn it does. */
const TOUR_STARTER_YELL = [
    'sunshine' => ['n' => 1, 'until' => 3],
    'nijigasaki_cheer' => ['n' => 2, 'until' => 3],
];
const TOUR_STARTER_WORK_PCT = 50;

function tourStarterIs(array $run, string $starter): bool {
    return (string)($run['starter'] ?? '') === $starter;
}

/** True while the once-per-map bonus kept under $mark is still unused on this map. */
function tourStarterUnused(array $run, string $mark): bool {
    return !isset($run['meta_st'][$mark]) || intval($run['meta_st'][$mark]) !== tourRunLeg($run);
}

function tourStarterUse(array &$run, string $mark): void {
    if (!is_array($run['meta_st'] ?? null)) {
        $run['meta_st'] = [];
    }
    $run['meta_st'][$mark] = tourRunLeg($run);
}

/** True when the opponent holds its Lives on turn 1. The Spotlight level that allows them on map 1 is paid for, so it wins there. */
function tourStarterCpuHoldsLives(array $run): bool {
    $firstMap = tourRunLeg($run) === 0;
    if ($firstMap && tourRunSpotHas($run, 'early_lives')) {
        return false;
    }
    return $firstMap || tourStarterIs($run, 'hasunosora');
}

/** {n, until} for the match room, or null. Never on the prepared Encore board. */
function tourStarterYell(array $run, string $kind): ?array {
    return $kind === 'encore' ? null : (TOUR_STARTER_YELL[(string)($run['starter'] ?? '')] ?? null);
}

/** One more card in the card offer of the stop just won. */
function tourStarterExtendOffer(array &$run, int $stop): void {
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!tourStarterIs($run, 'nijigasaki') || !is_array($offer) || !$offer || !empty($run['plan']['stops'][$stop]['offer_deck'])) {
        return;
    }
    try {
        $offered = [];
        foreach ($offer as $no) {
            $offered[tcgDeckCopyIdentity((string)$no)] = true;
        }
        $more = tourPlanOffer(
            (string)($run['seed'] ?? ''), 'deck:offer:' . tourRunLeg($run) . ':' . $stop,
            tourPoolLoad(intval($run['gen'] ?? TOUR_GEN)), (string)$run['starter'], tourCardMap(), ['M'], [0.0, 1.0], $offered
        );
        $run['plan']['stops'][$stop]['offer'] = array_values(array_merge(array_map('strval', $offer), $more));
        $run['plan']['stops'][$stop]['offer_deck'] = 1;
    } catch (Throwable $e) {
        // The planned offer stands.
    }
}

/** A Workshop price as this run's deck pays it. */
function tourStarterWorkPrice(array $run, int $price): int {
    if ($price <= 0 || !tourStarterIs($run, 'muse') || !tourStarterUnused($run, 'deck_work')) {
        return $price;
    }
    return max(5, (int)(round($price * (100 - TOUR_STARTER_WORK_PCT) / 100 / 5) * 5));
}

/** More rerolls handed out at an Intermission. The Spotlight level "No rerolls" allows none. */
function tourStarterModRerolls(array $run): int {
    return tourStarterIs($run, 'liella') && !tourRunSpotHas($run, 'no_reroll') ? 1 : 0;
}
