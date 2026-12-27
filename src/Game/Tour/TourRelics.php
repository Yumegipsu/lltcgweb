<?php

declare(strict_types=1);

/**
 * Live Tour: relics (lasting gifts of a run), curses (lasting troubles, for one map), Spotlight
 * levels (handicaps chosen before a run for more Tour Medals) and the unit bonus of a deck.
 *
 * None of these changes a rule of a match. Each is applied when a match room is built, or in the
 * run's own bookkeeping (prices, Tour Medals, Stamina).
 */

require_once __DIR__ . '/../../../subunits.php';

/** Relics, in offer order. */
const TOUR_RELICS = ['fan_club', 'backstage_pass', 'second_wind', 'cheer_squad', 'heckler', 'stage_lights', 'lucky_coin'];
/** Curses. A curse holds until the map it was picked up on is over. */
const TOUR_CURSES = ['sore_throat', 'debt', 'stage_nerves', 'short_pay'];
/** Spotlight levels and the percent of Tour Medals each adds to every match win. */
const TOUR_SPOTLIGHT = ['cpu_up' => 20, 'low_stamina' => 15, 'no_retry' => 25, 'pricey' => 10, 'no_reroll' => 10, 'strong_opp' => 20, 'early_lives' => 15];

/** Relics offered after a headliner win. */
const TOUR_RELIC_OFFER = 3;
/** Fan Club: Tour Medals more for every match won. */
const TOUR_RELIC_FAN_MEDALS = 10;
/** Backstage Pass: percent off every price. */
const TOUR_RELIC_PASS_PCT = 20;
/** Cheer Squad: Members of at most this cost get 1 more Blade. */
const TOUR_RELIC_CHEER_MAX_COST = 4;
/** Debt (curse) and Price Hike (Spotlight): percent added to every price. */
const TOUR_CURSE_DEBT_PCT = 25;
const TOUR_SPOT_PRICEY_PCT = 25;
/** Small Crowd (curse): percent of a match's Tour Medals lost. */
const TOUR_CURSE_SHORT_PAY_PCT = 25;
/** Lucky Charm seller (event): the price of its relic. */
const TOUR_EVENT_CHARM_PRICE = 90;
/** Unit bonus: Members of one unit above the starter's largest unit, for the first and the second step. */
const TOUR_SET_STEPS = [3, 6];

/** The relics a run holds. */
function tourRunRelics(array $run): array {
    $out = [];
    foreach (is_array($run['relics'] ?? null) ? $run['relics'] : [] as $id) {
        if (is_string($id) && in_array($id, TOUR_RELICS, true) && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

function tourRunHasRelic(array $run, string $id): bool {
    return in_array($id, tourRunRelics($run), true);
}

/** The curses that hold right now: those picked up on the map the run is on. */
function tourRunCurses(array $run): array {
    $leg = tourRunLeg($run);
    $out = [];
    foreach (is_array($run['curses'] ?? null) ? $run['curses'] : [] as $row) {
        $id = is_array($row) ? (string)($row['id'] ?? '') : '';
        if (in_array($id, TOUR_CURSES, true) && intval($row['leg'] ?? -1) === $leg && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

function tourRunHasCurse(array $run, string $id): bool {
    return in_array($id, tourRunCurses($run), true);
}

/** Spotlight levels from a request: known ids, each once, in table order. */
function tourSpotlightParse($raw): array {
    $want = [];
    foreach (is_array($raw) ? $raw : [] as $id) {
        if (is_string($id)) {
            $want[$id] = true;
        }
    }
    return array_values(array_filter(array_keys(TOUR_SPOTLIGHT), static fn(string $id): bool => isset($want[$id])));
}

/** The Spotlight levels of a run. */
function tourRunSpot(array $run): array {
    return tourSpotlightParse($run['spotlight'] ?? []);
}

function tourRunSpotHas(array $run, string $id): bool {
    return in_array($id, tourRunSpot($run), true);
}

/** Percent of Tour Medals the run's Spotlight levels add to a match win. */
function tourRunSpotPct(array $run): int {
    $pct = 0;
    foreach (tourRunSpot($run) as $id) {
        $pct += TOUR_SPOTLIGHT[$id];
    }
    return $pct;
}

/** Spotlight "cpu_up": every opponent of these maps plays one level higher. */
function tourSpotlightRaiseCpu(array &$layers): void {
    foreach ($layers as $i => $nodes) {
        foreach ($nodes as $lane => $node) {
            if (isset($node['cpu_difficulty'])) {
                $layers[$i][$lane]['cpu_difficulty'] = TOUR_PLAN_MAP_CPU[(string)$node['cpu_difficulty']] ?? 'hard';
            }
        }
    }
}

/** A price as this run pays it: relics, curses and Spotlight move it, in steps of 5. */
function tourRunPrice(array $run, int $base): int {
    if ($base <= 0) {
        return 0;
    }
    $pct = 100;
    if (tourRunHasRelic($run, 'backstage_pass')) {
        $pct -= TOUR_RELIC_PASS_PCT;
    }
    if (tourRunHasCurse($run, 'debt')) {
        $pct += TOUR_CURSE_DEBT_PCT;
    }
    if (tourRunSpotHas($run, 'pricey')) {
        $pct += TOUR_SPOT_PRICEY_PCT;
    }
    // Loose Change (permanent upgrade): the first shop of a Tour.
    $pct -= tourMetaPriceCut($run);
    if ($pct === 100) {
        return $base;
    }
    return max(5, (int)(round($base * $pct / 100 / 5) * 5));
}

/** Tour Medals a won match gives this run, from what its node pays. */
function tourRunMedalsFor(array $run, int $base, string $kind = ''): int {
    if ($base <= 0) {
        return 0;
    }
    // The run's charm can raise or cut what a win pays (for some, only wins of one kind).
    // Medal Collector (permanent upgrade) raises it too.
    $medals = (int)round($base * (100 + tourRunSpotPct($run) + tourCharmPayPct($run, $kind) + tourMetaVal($run, 'collector')) / 100);
    if (tourRunHasCurse($run, 'short_pay')) {
        $medals = (int)round($medals * (100 - TOUR_CURSE_SHORT_PAY_PCT) / 100);
    }
    if (tourRunHasRelic($run, 'fan_club')) {
        $medals += TOUR_RELIC_FAN_MEDALS;
    }
    return max(0, $medals);
}

/**
 * Give the run a relic. Stage Lights and Lucky Coin act at once (one more Stamina; one more
 * reroll). False when it is unknown or already held.
 */
function tourRunGiveRelic(array &$run, string $id): bool {
    if (!in_array($id, TOUR_RELICS, true) || tourRunHasRelic($run, $id)) {
        return false;
    }
    $run['relics'] = array_merge(tourRunRelics($run), [$id]);
    if ($id === 'stage_lights') {
        $run['stamina_max'] = intval($run['stamina_max'] ?? TOUR_STAMINA) + 1;
        $run['stamina'] = intval($run['stamina'] ?? 0) + 1;
    } elseif ($id === 'lucky_coin') {
        $run['mod_rerolls'] = max(0, intval($run['mod_rerolls'] ?? 0)) + 1;
    }
    return true;
}

/** Put a curse on the run for the rest of the map it is on. False when it is unknown or already holds. */
function tourRunGiveCurse(array &$run, string $id): bool {
    if (!in_array($id, TOUR_CURSES, true) || tourRunHasCurse($run, $id)) {
        return false;
    }
    $leg = tourRunLeg($run);
    $rows = [];
    foreach (is_array($run['curses'] ?? null) ? $run['curses'] : [] as $row) {
        // Curses of earlier maps are over: drop them.
        if (is_array($row) && intval($row['leg'] ?? -1) === $leg) {
            $rows[] = $row;
        }
    }
    $rows[] = ['id' => $id, 'leg' => $leg];
    $run['curses'] = $rows;
    return true;
}

/** Up to $count relics the run does not hold, drawn from the run's code (stream $stream). */
function tourRunRelicDraw(array $run, string $stream, int $count): array {
    $left = array_values(array_diff(TOUR_RELICS, tourRunRelics($run)));
    $c = 0;
    $out = [];
    while ($left && count($out) < $count) {
        $at = tcgRngDraw((string)($run['seed'] ?? ''), $stream, $c, count($left));
        $out[] = $left[$at];
        array_splice($left, $at, 1);
    }
    return $out;
}

/** One curse the run is not under, drawn from the run's code, or ''. */
function tourRunCurseDraw(array $run, string $stream): string {
    $left = array_values(array_diff(TOUR_CURSES, tourRunCurses($run)));
    if (!$left) {
        return '';
    }
    $c = 0;
    return $left[tcgRngDraw((string)($run['seed'] ?? ''), $stream, $c, count($left))];
}

/** A unit name as one key for all its spellings. */
function tourUnitKey(string $raw): string {
    $raw = trim($raw);
    if ($raw === '' || $raw === '-') {
        return '';
    }
    return subunitDisplayEn(str_replace(['E del Note', '！'], ['Edel Note', '!'], $raw));
}

/** Members of each unit in a deck list, most first (ties: by name). */
function tourUnitCounts(array $main): array {
    $cardMap = tourCardMap();
    $counts = [];
    foreach ($main as $no) {
        $card = $cardMap[(string)$no] ?? null;
        if (!tourCardIsMember($card)) {
            continue;
        }
        $unit = tourUnitKey((string)($card['subunit'] ?? ''));
        if ($unit !== '') {
            $counts[$unit] = ($counts[$unit] ?? 0) + 1;
        }
    }
    uksort($counts, static fn(string $a, string $b): int => ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b));
    return $counts;
}

/**
 * The unit bonus of the run's deck. The starter's largest unit is the base; a deck with a unit that
 * many Members plus TOUR_SET_STEPS[0] reaches step 1 (one more card in the opening hand), plus
 * TOUR_SET_STEPS[1] step 2 (also one more Energy).
 *
 * @return array{unit:string, count:int, need:int[], tier:int, units:array}
 */
function tourRunSets(array $run): array {
    $counts = tourUnitCounts(array_values(array_map('strval', $run['deck']['main'] ?? [])));
    $base = intval($run['set_base'] ?? 0);
    if ($base <= 0) {
        try {
            $starter = tourPoolLoad(intval($run['gen'] ?? TOUR_GEN))['starters'][(string)($run['starter'] ?? '')] ?? [];
            $first = tourUnitCounts(array_values(array_map('strval', $starter['main'] ?? [])));
            $base = $first ? max($first) : 0;
        } catch (Throwable $e) {
            $base = 0;
        }
    }
    $unit = (string)(array_key_first($counts) ?? '');
    $count = $unit !== '' ? $counts[$unit] : 0;
    // Hot Plate (charm): each step needs fewer Members.
    $less = tourCharmP($run, 'ai', 'n');
    $need = array_map(static fn(int $step): int => $base + max(1, $step - $less), TOUR_SET_STEPS);
    $tier = 0;
    if ($base > 0) {
        foreach ($need as $n) {
            $tier += $count >= $n ? 1 : 0;
        }
    }
    $units = [];
    foreach ($counts as $name => $n) {
        $units[] = ['unit' => $name, 'count' => $n];
    }
    return ['unit' => $unit, 'count' => $count, 'need' => $need, 'tier' => $tier, 'units' => $units];
}
