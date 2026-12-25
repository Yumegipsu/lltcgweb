<?php
/**
 * Live Tour — the plan of a run.
 *
 * tourPlanBuild turns a code into everything that code fixes: the starting deck, the five stops,
 * each opponent's deck and who goes first, the four draft offers, the boss's Stage Member and the
 * Encore board. It is a pure function of the code, the frozen pool file and the card stats: no
 * global random calls, no clock, nothing read from the request. It is called once when a run is
 * created and its result is stored in the run.
 *
 * Seeded streams of the run code (each with its own counter from 0):
 *   "opp:<i>"    opponent of stop i: group, starter, upgrades
 *   "first:<i>"  who goes first at stop i (0 = p1, 1 = p2)
 *   "offer:<d>"  the three cards offered after winning stop d
 *   "encore"     the Encore board (TourEncore.php)
 *
 * Needs deck_validate.php / deckgen.php, src/Game/SeededRng.php and, for the Encore, the rules engine.
 */

require_once __DIR__ . '/../SeededRng.php';
require_once __DIR__ . '/TourSeed.php';
require_once __DIR__ . '/TourPool.php';
require_once __DIR__ . '/TourEncore.php';
require_once __DIR__ . '/../../../deck_validate.php';

/**
 * The plan-side columns of the stop table. A caller that owns a fuller table (rewards and so on)
 * can pass its own rows to tourPlanBuild as long as each row has these keys.
 *   upgrades  how many of the opponent starter's weakest cards are replaced (every fifth is a Live)
 *   head      Success Lives each seat starts with
 */
const TOUR_PLAN_STOPS = [
    ['kind' => 'sprint', 'venue' => 'street',    'cpu_difficulty' => 'easy',   'head' => ['p1' => 2, 'p2' => 2], 'upgrades' => 0],
    ['kind' => 'sprint', 'venue' => 'livehouse', 'cpu_difficulty' => 'normal', 'head' => ['p1' => 2, 'p2' => 2], 'upgrades' => 3],
    ['kind' => 'encore', 'venue' => 'encore',    'cpu_difficulty' => 'easy',   'head' => ['p1' => 2, 'p2' => 0], 'upgrades' => 0],
    ['kind' => 'head',   'venue' => 'arena',     'cpu_difficulty' => 'normal', 'head' => ['p1' => 1, 'p2' => 1], 'upgrades' => 6],
    ['kind' => 'boss',   'venue' => 'dome',      'cpu_difficulty' => 'hard',   'head' => ['p1' => 0, 'p2' => 1], 'upgrades' => 10],
];
/** Share of a group's best-first list an opponent upgrade is drawn from. */
const TOUR_PLAN_UPGRADE_TOP = 0.30;
/** Redraws allowed per opponent when a pick would make the list illegal. */
const TOUR_PLAN_UPGRADE_REDRAWS = 20;
/** Draft after stop d: what the three slots hold (M = Member, L = Live). */
const TOUR_PLAN_OFFER_SHAPES = [['M', 'M', 'M'], ['M', 'M', 'L'], ['M', 'M', 'M'], ['M', 'M', 'L']];
/** Draft after stop d: rank band (share of the best-first list) the cards come from. Later is better. */
const TOUR_PLAN_OFFER_BANDS = [[0.30, 0.70], [0.20, 0.55], [0.10, 0.40], [0.00, 0.25]];
/** The boss's Stage Member costs at most this much. */
const TOUR_PLAN_BOSS_STAGE_MAX_COST = 9;
const TOUR_PLAN_BOSS_EXTRA_ENERGY = 1;

/**
 * Build the plan for a code.
 *
 * @param string $seed      a Tour code (any spelling tourSeedDecode accepts)
 * @param array $pool       tourPoolLoad(<generation of the code>)
 * @param array $cardsData  ['cards' => [...]] as from tcgLoadCardsData()
 * @param array|null $stops stop table rows (default TOUR_PLAN_STOPS)
 * @return array{starter:string, group:string, deck_label:string, deck:array{main:array, energy:array}, stops:array}
 *   stops[i] = index, kind, venue, cpu_difficulty, head{p1,p2}, first ("p1"|"p2"),
 *              opp{group, starter, deck_label, main[60], energy[12], aces[<=3]},
 *              offer[3 card_no]                          stops 0-3 (the draft after winning that stop)
 *              boss{stage_card, extra_energy}            the boss stop
 *              encore{live, stage{left,right}, hand[4], energy, yell_stack[12], banked[2], solution{card,slot}}
 *                                                        the Encore stop; its opp is a plain starter
 * @throws TourSeedError for an unusable code
 */
function tourPlanBuild(string $seed, array $pool, array $cardsData, ?array $stops = null): array {
    $decoded = tourSeedDecode($seed);
    $seed = $decoded['code'];
    if (intval($pool['gen'] ?? 0) !== $decoded['gen']) {
        throw new RuntimeException('Tour plan: pool generation does not match the code');
    }
    $starterKey = (string)($pool['starter_order'][$decoded['deck_index']] ?? '');
    $starter = $pool['starters'][$starterKey] ?? null;
    if ($starterKey === '' || !is_array($starter)) {
        throw new RuntimeException('Tour plan: starter deck missing from the pool');
    }
    $group = (string)$starter['group'];
    $stops = $stops ?? TOUR_PLAN_STOPS;
    $cardMap = tcgBuildCardMap($cardsData);

    $offers = tourPlanOffers($seed, $pool, $starterKey, $cardMap);

    $out = [];
    $prevMatchGroup = null;
    $prevMatchStarter = null;
    foreach (array_values($stops) as $i => $row) {
        $kind = (string)$row['kind'];
        $stop = [
            'index' => $i,
            'kind' => $kind,
            'venue' => (string)$row['venue'],
            'cpu_difficulty' => (string)$row['cpu_difficulty'],
            'head' => ['p1' => intval($row['head']['p1'] ?? 0), 'p2' => intval($row['head']['p2'] ?? 0)],
        ];
        if ($kind === 'encore') {
            // One prepared turn: the CPU went first and has nothing to do. Its deck is a plain starter.
            $stop['first'] = 'p2';
            $stop['opp'] = $prevMatchStarter !== null
                ? tourPlanStarterOpponent($pool, $prevMatchStarter)
                : tourPlanOpponent($seed, $i, $pool, $cardMap, $group, null, 0);
        } else {
            $c = 0;
            $stop['first'] = tcgRngDraw($seed, 'first:' . $i, $c, 2) === 1 ? 'p2' : 'p1';
            $stop['opp'] = tourPlanOpponent(
                $seed,
                $i,
                $pool,
                $cardMap,
                $group,
                $prevMatchGroup,
                intval($row['upgrades'] ?? 0)
            );
            $prevMatchGroup = $stop['opp']['group'];
            $prevMatchStarter = $stop['opp']['starter'];
        }
        if (isset($offers[$i])) {
            $stop['offer'] = $offers[$i];
        }
        if ($kind === 'boss') {
            $stop['boss'] = [
                'stage_card' => tourPlanBossStageCard($stop['opp']['main'], $cardMap),
                'extra_energy' => TOUR_PLAN_BOSS_EXTRA_ENERGY,
            ];
        }
        if ($kind === 'encore') {
            $stop['encore'] = tourEncorePlan($seed, $pool, $group, $cardMap);
        }
        $out[] = $stop;
    }

    return [
        'starter' => $starterKey,
        'group' => $group,
        'deck_label' => (string)$starter['label'],
        'deck' => [
            'main' => array_values($starter['main']),
            'energy' => array_values($starter['energy']),
        ],
        'stops' => $out,
    ];
}

/** An opponent block for a starter exactly as printed (no upgrades). */
function tourPlanStarterOpponent(array $pool, string $starterKey): array {
    $starter = $pool['starters'][$starterKey] ?? null;
    if (!is_array($starter)) {
        throw new RuntimeException('Tour plan: starter deck missing from the pool');
    }
    return [
        'group' => (string)$starter['group'],
        'starter' => $starterKey,
        'deck_label' => (string)$starter['label'],
        'main' => array_values($starter['main']),
        'energy' => array_values($starter['energy']),
        'aces' => array_slice(array_values($starter['aces'] ?? []), 0, 3),
    ];
}

/** The best share of a best-first card_no list (at least one card). */
function tourPlanTopShare(array $nos, float $share): array {
    $n = count($nos);
    if ($n === 0) {
        return [];
    }
    return array_slice($nos, 0, max(1, (int)ceil($share * $n)));
}

/**
 * The opponent of one match stop (stream "opp:<stop>").
 *
 *  1. Group: seeded pick among the groups other than the player's and other than $prevGroup.
 *  2. Starter: seeded pick among that group's starters.
 *  3. $upgrades of the starter's weakest cards are replaced, weakest first: every fifth upgrade is
 *     a Live (floor(k / 5) Lives), the rest are Members. Each replacement is a seeded pick from the
 *     best 30 % of the group's list (Lives: only those whose colours the starter's Members print),
 *     never the same card twice. A pick that would make the list illegal is undone and redrawn.
 *  4. aces = the first three upgrade cards, topped up from the starter's own aces.
 *
 * @return array{group:string, starter:string, deck_label:string, main:array, energy:array, aces:array}
 */
function tourPlanOpponent(
    string $seed,
    int $stopIndex,
    array $pool,
    array $cardMap,
    string $playerGroup,
    ?string $prevGroup,
    int $upgrades
): array {
    $stream = 'opp:' . $stopIndex;
    $c = 0;
    $all = tourPoolGroupOrder($pool);
    $groups = array_values(array_filter($all, static fn($g) => $g !== $playerGroup && $g !== $prevGroup));
    if (!$groups) {
        $groups = array_values(array_filter($all, static fn($g) => $g !== $playerGroup));
    }
    if (!$groups) {
        $groups = $all;
    }
    if (!$groups) {
        throw new RuntimeException('Tour plan: the pool has no groups');
    }
    $group = $groups[tcgRngDraw($seed, $stream, $c, count($groups))];
    $keys = array_values($pool['groups'][$group]['starters'] ?? []);
    if (!$keys) {
        throw new RuntimeException('Tour plan: group without a starter deck');
    }
    $key = (string)$keys[tcgRngDraw($seed, $stream, $c, count($keys))];
    $opp = tourPlanStarterOpponent($pool, $key);
    if ($upgrades <= 0) {
        return $opp;
    }

    $starter = $pool['starters'][$key];
    $groupPool = $pool['groups'][$group];
    $colors = array_map('strval', $starter['member_colors'] ?? []);
    $memberNos = array_map(static fn($e) => (string)$e['no'], $groupPool['members'] ?? []);
    $liveNos = [];
    foreach ($groupPool['lives'] ?? [] as $e) {
        if (!array_diff(array_map('strval', $e['colors'] ?? []), $colors)) {
            $liveNos[] = (string)$e['no'];
        }
    }
    $liveCount = intdiv($upgrades, 5);
    $jobs = [
        [$upgrades - $liveCount, tourPlanTopShare($memberNos, TOUR_PLAN_UPGRADE_TOP), array_values($starter['weak_members'] ?? [])],
        [$liveCount, tourPlanTopShare($liveNos, TOUR_PLAN_UPGRADE_TOP), array_values($starter['weak_lives'] ?? [])],
    ];

    $main = $opp['main'];
    $picked = [];
    $usedIds = [];
    $redraws = TOUR_PLAN_UPGRADE_REDRAWS;
    foreach ($jobs as [$count, $cands, $weak]) {
        for ($u = 0; $u < $count && isset($weak[$u]); $u++) {
            $index = intval($weak[$u]);
            while (true) {
                $avail = array_values(array_filter(
                    $cands,
                    static fn($no) => !isset($usedIds[tcgDeckCopyIdentity($no)])
                ));
                if (!$avail) {
                    break 2;
                }
                $no = $avail[tcgRngDraw($seed, $stream, $c, count($avail))];
                $usedIds[tcgDeckCopyIdentity($no)] = true;
                $try = $main;
                $try[$index] = $no;
                if (tcgValidateDeckLists($try, $opp['energy'], $cardMap, null)['valid']) {
                    $main = $try;
                    $picked[] = $no;
                    break;
                }
                if (--$redraws < 0) {
                    break 3;
                }
            }
        }
    }

    $opp['main'] = $main;
    $aces = array_slice($picked, 0, 3);
    foreach ($opp['aces'] as $no) {
        if (count($aces) >= 3) {
            break;
        }
        if (!in_array($no, $aces, true)) {
            $aces[] = $no;
        }
    }
    $opp['aces'] = $aces;
    return $opp;
}

/**
 * The four draft offers of a run (stream "offer:<d>", d = the stop just won). All twelve cards are
 * fixed by the code alone; they do not depend on earlier picks.
 *
 * A card is not offered when it was already offered in this run, when the starter already holds
 * four copies of it, or, for a Live, when it needs a colour the starter's Members do not print.
 * An empty band falls back to the group's whole list.
 *
 * @return array<int,array<int,string>> four lists of three card_no
 */
function tourPlanOffers(string $seed, array $pool, string $starterKey, array $cardMap): array {
    $starter = $pool['starters'][$starterKey] ?? null;
    if (!is_array($starter)) {
        throw new RuntimeException('Tour plan: starter deck missing from the pool');
    }
    $groupPool = $pool['groups'][(string)$starter['group']] ?? [];
    $colors = array_map('strval', $starter['member_colors'] ?? []);
    $deckCopies = [];
    foreach ($starter['main'] as $no) {
        $id = tcgDeckCopyIdentity((string)$no);
        $deckCopies[$id] = ($deckCopies[$id] ?? 0) + 1;
    }
    $offered = [];

    $out = [];
    foreach (TOUR_PLAN_OFFER_SHAPES as $d => $shape) {
        $stream = 'offer:' . $d;
        $c = 0;
        [$lo, $hi] = TOUR_PLAN_OFFER_BANDS[$d];
        $offer = [];
        // The three cards of one offer carry three different names (two printings of one Member
        // side by side read as the same choice twice).
        $names = [];
        foreach ($shape as $type) {
            $isLive = $type === 'L';
            $list = array_values($groupPool[$isLive ? 'lives' : 'members'] ?? []);
            $usable = static function (array $entry) use (&$offered, &$names, $deckCopies, $colors, $isLive, $cardMap): bool {
                $no = (string)$entry['no'];
                $id = tcgDeckCopyIdentity($no);
                if (!isset($cardMap[$no]) || isset($offered[$id]) || ($deckCopies[$id] ?? 0) >= 4) {
                    return false;
                }
                if (isset($names[(string)($cardMap[$no]['name'] ?? '')])) {
                    return false;
                }
                return !$isLive || !array_diff(array_map('strval', $entry['colors'] ?? []), $colors);
            };
            $n = count($list);
            $from = (int)floor($lo * $n);
            $to = (int)ceil($hi * $n);
            $cands = array_values(array_filter(array_slice($list, $from, max(0, $to - $from)), $usable));
            if (!$cands) {
                $cands = array_values(array_filter($list, $usable));
            }
            if (!$cands) {
                throw new RuntimeException('Tour plan: no card left to offer');
            }
            $no = (string)$cands[tcgRngDraw($seed, $stream, $c, count($cands))]['no'];
            $offered[tcgDeckCopyIdentity($no)] = true;
            $names[(string)($cardMap[$no]['name'] ?? '')] = true;
            $offer[] = $no;
        }
        $out[] = $offer;
    }
    return $out;
}

/**
 * card_no of every card a plan names that the catalog does not have (empty when the plan can be
 * played): the starting deck, each opponent, the draft offers, the boss's Stage Member and the
 * Encore board.
 *
 * @return array<int,string>
 */
function tourPlanMissingCards(array $plan, array $cardMap): array {
    $nos = array_merge($plan['deck']['main'] ?? [], $plan['deck']['energy'] ?? []);
    foreach ($plan['stops'] ?? [] as $stop) {
        $opp = is_array($stop['opp'] ?? null) ? $stop['opp'] : [];
        $nos = array_merge($nos, $opp['main'] ?? [], $opp['energy'] ?? [], $opp['aces'] ?? [], $stop['offer'] ?? []);
        if (!empty($stop['boss']['stage_card'])) {
            $nos[] = $stop['boss']['stage_card'];
        }
        $enc = is_array($stop['encore'] ?? null) ? $stop['encore'] : null;
        if ($enc !== null) {
            $nos = array_merge(
                $nos,
                [$enc['live'] ?? ''],
                array_values(is_array($enc['stage'] ?? null) ? $enc['stage'] : []),
                $enc['hand'] ?? [],
                $enc['yell_stack'] ?? [],
                $enc['banked'] ?? [],
                [$enc['solution']['card'] ?? '']
            );
        }
    }
    $missing = [];
    foreach (array_unique(array_map('strval', $nos)) as $no) {
        if ($no === '' || !isset($cardMap[$no])) {
            $missing[] = $no;
        }
    }
    return $missing;
}

/** The boss's Stage Member: the highest-cost Member costing at most 9 in its list, first one on ties. */
function tourPlanBossStageCard(array $main, array $cardMap): string {
    $best = '';
    $bestCost = -1;
    foreach ($main as $no) {
        $card = $cardMap[$no] ?? null;
        if (!$card || ($card['card_type'] ?? '') !== 'メンバー') {
            continue;
        }
        $cost = intval($card['cost'] ?? 0);
        if ($cost <= TOUR_PLAN_BOSS_STAGE_MAX_COST && $cost > $bestCost) {
            $best = (string)$no;
            $bestCost = $cost;
        }
    }
    if ($best === '') {
        throw new RuntimeException('Tour plan: the boss list has no Member for the Stage');
    }
    return $best;
}
