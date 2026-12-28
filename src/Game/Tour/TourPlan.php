<?php
/**
 * Live Tour — the plan of a run.
 *
 * tourPlanBuild turns a code into everything that code fixes: the starting deck and the map (layers
 * of nodes joined by paths). A node is a match (with its opponent, who goes first, the Members the
 * opponent starts with on Stage and the draft offered for winning), a shop (with its stock) or a rest
 * stop. The player chooses a path; the plan holds every node. It is a pure function of the code, the frozen pool file and the card stats: no
 * global random calls, no clock, nothing read from the request. It is called once when a run is
 * created and its result is stored in the run.
 *
 * Seeded streams of the run code (each with its own counter from 0):
 *   "map", "map:edges"   node kinds and the paths between layers
 *   "opp:<l>.<n>"        opponent of the node in layer l, lane n: group, starter, upgrades
 *   "first:<l>.<n>"      who goes first there (0 = p1, 1 = p2)
 *   "offer:<l>.<n>"      the three cards offered after winning there
 *   "shop:<l>.<n>", "shop:<l>.<n>:perks"   a shop's stock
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
 * The layers of the map, first to last. This table is the only place to tune the route.
 *   width     nodes in the layer (lanes 0..width-1)
 *   types     weighted node kinds drawn for each lane (a fixed list of kinds when "fixed" is set)
 *   venue     venue key of a match node of this layer
 *   cpu       CPU difficulty of a match node
 *   upgrades  how many of the opponent starter's weakest cards are replaced (every fifth is a Live)
 *   stage     cost caps of the Members the opponent starts with on Stage (centre first, then left)
 *   shape     the draft offered after winning a match here (M = Member, L = Live)
 *   band      rank band (share of the best-first list) the offer comes from. Later is better.
 *   coins     Coins for winning a match here (paid once, when the run ends)
 *   medals    Tour Medals for winning a match here
 */
const TOUR_PLAN_LAYERS = [
    ['width' => 1, 'fixed' => ['sprint'], 'venue' => 'street', 'cpu' => 'easy', 'upgrades' => 0, 'stage' => [4],
        'shape' => ['M', 'M', 'M'], 'band' => [0.30, 0.70], 'coins' => 10, 'medals' => 30],
    ['width' => 3, 'types' => ['sprint' => 50, 'encore' => 20, 'shop' => 15, 'gacha' => 15], 'venue' => 'livehouse', 'cpu' => 'normal', 'upgrades' => 2, 'stage' => [5],
        'shape' => ['M', 'M', 'L'], 'band' => [0.25, 0.60], 'coins' => 15, 'medals' => 35],
    ['width' => 3, 'types' => ['sprint' => 40, 'head' => 15, 'event' => 15, 'studio' => 15, 'rest' => 15], 'venue' => 'livehouse', 'cpu' => 'normal', 'upgrades' => 3, 'stage' => [5],
        'shape' => ['M', 'M', 'M'], 'band' => [0.25, 0.60], 'coins' => 15, 'medals' => 40],
    ['width' => 3, 'types' => ['sprint' => 20, 'head' => 20, 'shop' => 15, 'studio' => 15, 'event' => 10, 'rest' => 10, 'encore' => 10], 'venue' => 'hall', 'cpu' => 'normal', 'upgrades' => 4, 'stage' => [7],
        'shape' => ['M', 'M', 'M'], 'band' => [0.20, 0.55], 'coins' => 20, 'medals' => 45],
    ['width' => 3, 'types' => ['head' => 30, 'sprint' => 20, 'workshop' => 15, 'gacha' => 15, 'shop' => 10, 'rest' => 10], 'venue' => 'hall', 'cpu' => 'normal', 'upgrades' => 5, 'stage' => [7],
        'shape' => ['M', 'M', 'L'], 'band' => [0.15, 0.50], 'coins' => 20, 'medals' => 50],
    ['width' => 3, 'types' => ['head' => 30, 'sprint' => 10, 'elite' => 15, 'shop' => 15, 'studio' => 15, 'workshop' => 10, 'rest' => 5], 'venue' => 'arena', 'cpu' => 'normal', 'upgrades' => 6, 'stage' => [7, 4],
        'shape' => ['M', 'M', 'L'], 'band' => [0.10, 0.40], 'coins' => 20, 'medals' => 60],
    ['width' => 3, 'types' => ['head' => 35, 'elite' => 15, 'event' => 15, 'shop' => 15, 'gacha' => 10, 'rest' => 10], 'venue' => 'arena', 'cpu' => 'hard', 'upgrades' => 7, 'stage' => [7, 4],
        'shape' => ['M', 'M', 'M'], 'band' => [0.05, 0.30], 'coins' => 25, 'medals' => 65],
    ['width' => 3, 'types' => ['head' => 30, 'elite' => 20, 'shop' => 15, 'gacha' => 10, 'event' => 10, 'rest' => 15], 'venue' => 'stadium', 'cpu' => 'hard', 'upgrades' => 8, 'stage' => [9, 4],
        'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 25, 'medals' => 75],
    ['width' => 2, 'fixed' => ['shop', 'rest'], 'venue' => 'backstage', 'cpu' => 'normal', 'upgrades' => 0, 'stage' => [],
        'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 0, 'medals' => 0],
    // The first map's boss plays on the Normal CPU; each later map moves it one tier up like every match.
    ['width' => 1, 'fixed' => ['boss'], 'venue' => 'dome', 'cpu' => 'normal', 'upgrades' => 10, 'stage' => [9, 6],
        'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 110, 'medals' => 150],
];
/** A path never holds more than this many stops in a row without a match. */
const TOUR_PLAN_QUIET_MAX = 2;
/** Maps a run plays one after the other. Each ends in a boss; the last one clears the run. */
const TOUR_MAPS = 3;
/** Later maps are harder: the CPU of every match is one tier up per map ... */
const TOUR_PLAN_MAP_CPU = ['easy' => 'normal', 'normal' => 'hard', 'hard' => 'hard'];
/** ... its starter gets this many more upgrades per map, and Tour Medals pay this much more (percent per map). */
const TOUR_PLAN_MAP_UPGRADES = 4;
const TOUR_PLAN_MAP_MEDALS_PCT = 25;
/** A later map pays this share (percent) of the first map's Coins, rounded to 5: a run of three maps pays 600 at most. */
const TOUR_PLAN_MAP_COINS_PCT = 65;
/** Cost cap of the one extra Member every opponent of a later map starts with on Stage. */
const TOUR_PLAN_MAP_STAGE_EXTRA = 4;

/**
 * The layer table of map $map (0 = the first). Later maps keep the first map's shape and are harder:
 * a stronger CPU, more upgrades, one more Member on Stage, no Encore (a run holds one), more Medals.
 */
function tourPlanMapLayers(int $map): array {
    $rows = TOUR_PLAN_LAYERS;
    for ($m = 1; $m <= $map; $m++) {
        foreach ($rows as $i => $row) {
            $row['cpu'] = TOUR_PLAN_MAP_CPU[(string)$row['cpu']] ?? 'hard';
            $row['medals'] = (int)round(intval($row['medals']) * (100 + TOUR_PLAN_MAP_MEDALS_PCT) / 100);
            if ($m === 1) {
                $row['coins'] = (int)(round(intval($row['coins']) * TOUR_PLAN_MAP_COINS_PCT / 100 / 5) * 5);
            }
            if (!empty($row['stage']) || !isset($row['fixed']) || in_array('sprint', $row['fixed'], true)) {
                $row['upgrades'] = intval($row['upgrades']) + TOUR_PLAN_MAP_UPGRADES;
                if ($m === 1 && count($row['stage']) < count(TOUR_PLAN_STAGE_SLOTS)) {
                    $row['stage'][] = TOUR_PLAN_MAP_STAGE_EXTRA;
                }
            }
            if (isset($row['types']['encore'])) {
                $first = 'sprint';
                foreach (array_keys($row['types']) as $k) {
                    if ($k !== 'encore' && tourPlanIsMatchKind((string)$k)) {
                        $first = (string)$k;
                        break;
                    }
                }
                $row['types'][$first] += $row['types']['encore'];
                unset($row['types']['encore']);
            }
            $rows[$i] = $row;
        }
    }
    return $rows;
}

/** Success Lives each seat starts with, by match kind. */
const TOUR_PLAN_HEAD = [
    'sprint' => ['p1' => 2, 'p2' => 2],
    'head' => ['p1' => 1, 'p2' => 1],
    'encore' => ['p1' => 2, 'p2' => 0],
    'boss' => ['p1' => 0, 'p2' => 1],
    'elite' => ['p1' => 1, 'p2' => 1],
];
/** The boss of the first map starts level with the player; later bosses start one Success Live ahead. */
const TOUR_PLAN_HEAD_FIRST_BOSS = ['p1' => 0, 'p2' => 0];
const TOUR_PLAN_MATCH_KINDS = ['sprint', 'head', 'encore', 'boss', 'elite'];
/** An elite match: the CPU one tier up, this many more upgrades, one more Member on Stage; it pays this many times the Medals and an item. */
const TOUR_PLAN_ELITE_UPGRADES = 4;
const TOUR_PLAN_ELITE_MEDALS_X = 2;
/** Single-use items that hinder the opponent of one match (id => shop price). */
const TOUR_PLAN_ITEMS = ['stage_fright' => 40, 'power_cut' => 40, 'late_arrival' => 45];
/** More shop stock: one more change reroll for the Intermission, and taking one Member out of the deck. */
const TOUR_PLAN_SHOP_REROLL = 35;
const TOUR_PLAN_SHOP_REMOVE = 40;
/** A gacha stop: the first roll is free, each further roll costs this; at most this many rolls. */
const TOUR_PLAN_GACHA = ['price' => 40, 'max' => 3];
/** A workshop sells this many changes. */
const TOUR_PLAN_WORKSHOP_MAX = 2;
/** The events an event stop can hold. */
const TOUR_PLAN_EVENTS = ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'];
/** Stops that are not matches and are not used up at once: the run stays there until it leaves. */
const TOUR_PLAN_VISIT_KINDS = ['gacha', 'workshop', 'event', 'studio'];
/** Share of a group's best-first list an opponent upgrade is drawn from. */
const TOUR_PLAN_UPGRADE_TOP = 0.30;
/** Redraws allowed per opponent when a pick would make the list illegal. */
const TOUR_PLAN_UPGRADE_REDRAWS = 20;
const TOUR_PLAN_BOSS_EXTRA_ENERGY = 1;
/** Stage slots the opponent's starting Members take, in order. */
const TOUR_PLAN_STAGE_SLOTS = ['center', 'left', 'right'];
/** Shop stock: Tour Medal prices, and the rank band its cards come from. */
const TOUR_PLAN_SHOP_BAND = [0.00, 0.35];
const TOUR_PLAN_SHOP_PRICES = ['member' => 45, 'live' => 55, 'stamina' => 50];
/** Run upgrades a shop can stock (id => price). Two are stocked per shop. */
const TOUR_PLAN_PERKS = ['opening_act' => 70, 'extra_energy' => 60, 'big_hand' => 50];

function tourPlanIsMatchKind(string $kind): bool {
    return in_array($kind, TOUR_PLAN_MATCH_KINDS, true);
}

/**
 * Build the plan for a code.
 *
 * @param string $seed      a Tour code (any spelling tourSeedDecode accepts)
 * @param array $pool       tourPoolLoad(<generation of the code>)
 * @param array $cardsData  ['cards' => [...]] as from tcgLoadCardsData()
 * @param array|null $layers layer table rows (default TOUR_PLAN_LAYERS)
 * @return array{starter:string, group:string, deck_label:string, deck:array{main:array, energy:array}, layers:array}
 *   layers[i][lane] = a node:
 *     id ("<layer>-<lane>"), index (the layer), lane, kind, venue, next[lanes of the next layer]
 *     match kinds:  cpu_difficulty, head{p1,p2}, first ("p1"|"p2"), pay{coins, medals},
 *                   opp{group, starter, deck_label, main[60], energy[12], aces[<=3]},
 *                   stage[{slot, card}]  Members the opponent starts with on Stage (not the Encore),
 *                   offer[3 card_no]     the draft after winning (not the last layer)
 *       boss:       boss{stage_card, extra_energy}
 *       encore:     encore{live, stage{left,right}, hand[4], energy, yell_stack[12], banked[2], solution{card,slot}}
 *     shop:         stock{cards[{no, price}], perks[{id, price}], stamina}
 *     rest:         nothing more
 * @throws TourSeedError for an unusable code
 */
function tourPlanBuild(string $seed, array $pool, array $cardsData, ?array $layers = null, int $map = 0): array {
    $decoded = tourSeedDecode($seed);
    $code = $decoded['code'];
    // A later map draws from its own streams, so it never repeats the first map of the same code.
    $seed = $map > 0 ? $code . '~m' . $map : $code;
    if (intval($pool['gen'] ?? 0) !== $decoded['gen']) {
        throw new RuntimeException('Tour plan: pool generation does not match the code');
    }
    $starterKey = (string)($pool['starter_order'][$decoded['deck_index']] ?? '');
    $starter = $pool['starters'][$starterKey] ?? null;
    if ($starterKey === '' || !is_array($starter)) {
        throw new RuntimeException('Tour plan: starter deck missing from the pool');
    }
    $group = (string)$starter['group'];
    $layers = array_values($layers ?? tourPlanMapLayers($map));
    $cardMap = tcgBuildCardMap($cardsData);
    $last = count($layers) - 1;

    $edges = tourPlanMapEdges($seed, $layers);
    $kinds = tourPlanMapKinds($seed, $layers, $edges);

    $offered = [];
    $encore = null;
    $out = [];
    foreach ($layers as $i => $row) {
        $nodes = [];
        foreach ($kinds[$i] as $lane => $kind) {
            $tag = $i . '.' . $lane;
            $node = [
                'id' => $i . '-' . $lane,
                'index' => $i,
                'lane' => $lane,
                'kind' => $kind,
                'venue' => (string)$row['venue'],
                'next' => $edges[$i][$lane] ?? [],
            ];
            if ($kind === 'shop') {
                $node['venue'] = 'shop';
                $node['stock'] = tourPlanShopStock($seed, $tag, $pool, $starterKey, $cardMap);
            } elseif ($kind === 'rest') {
                $node['venue'] = 'rest';
            } elseif ($kind === 'gacha') {
                $node['venue'] = 'gacha';
                $node['gacha'] = TOUR_PLAN_GACHA;
            } elseif ($kind === 'workshop') {
                $node['venue'] = 'workshop';
                $node['workshop'] = ['max' => TOUR_PLAN_WORKSHOP_MAX];
            } elseif ($kind === 'studio') {
                $node['venue'] = 'studio';
            } elseif ($kind === 'event') {
                $node['venue'] = 'event';
                $c = 0;
                $node['event'] = ['id' => TOUR_PLAN_EVENTS[tcgRngDraw($seed, 'event:' . $tag, $c, count(TOUR_PLAN_EVENTS))]];
            } else {
                $node['cpu_difficulty'] = (string)$row['cpu'];
                $node['head'] = $kind === 'boss' && $map === 0 ? TOUR_PLAN_HEAD_FIRST_BOSS : TOUR_PLAN_HEAD[$kind];
                $node['pay'] = ['coins' => intval($row['coins']), 'medals' => intval($row['medals'])];
                if ($kind === 'encore') {
                    // One prepared turn: the CPU went first and has nothing to do. Its deck is a plain starter.
                    $node['venue'] = 'encore';
                    $node['cpu_difficulty'] = 'easy';
                    $node['first'] = 'p2';
                    $node['opp'] = tourPlanOpponent($seed, $tag, $pool, $cardMap, $group, null, 0);
                    $encore = $encore ?? tourEncorePlan($code, $pool, $group, $cardMap);
                    $node['encore'] = $encore;
                } else {
                    $c = 0;
                    $node['first'] = tcgRngDraw($seed, 'first:' . $tag, $c, 2) === 1 ? 'p2' : 'p1';
                    $upgrades = intval($row['upgrades'] ?? 0);
                    $caps = array_values($row['stage'] ?? []);
                    if ($kind === 'elite') {
                        $node['cpu_difficulty'] = TOUR_PLAN_MAP_CPU[(string)$row['cpu']] ?? 'hard';
                        $node['pay']['medals'] *= TOUR_PLAN_ELITE_MEDALS_X;
                        $upgrades += TOUR_PLAN_ELITE_UPGRADES;
                        if (count($caps) < count(TOUR_PLAN_STAGE_SLOTS)) {
                            $caps[] = TOUR_PLAN_MAP_STAGE_EXTRA;
                        }
                        $ids = array_keys(TOUR_PLAN_ITEMS);
                        $ci = 0;
                        $node['elite'] = ['item' => (string)$ids[tcgRngDraw($seed, 'elite:' . $tag, $ci, count($ids))]];
                    }
                    $node['opp'] = tourPlanOpponent($seed, $tag, $pool, $cardMap, $group, null, $upgrades);
                    $node['stage'] = tourPlanStageCards($node['opp']['main'], $cardMap, $caps);
                    // A Stage Rule changes the match for both seats (its own stream, so nothing else moves).
                    $rule = tourStageRulePick($seed, $tag, $kind, $map);
                    if ($rule !== null) {
                        $node['rule'] = $rule;
                    }
                }
                if ($i < $last) {
                    $node['offer'] = tourPlanOffer($seed, 'offer:' . $tag, $pool, $starterKey, $cardMap, $row['shape'], $row['band'], $offered);
                }
                if ($kind === 'boss') {
                    $node['boss'] = [
                        'stage_card' => (string)($node['stage'][0]['card'] ?? ''),
                        'extra_energy' => TOUR_PLAN_BOSS_EXTRA_ENERGY,
                    ];
                }
            }
            $nodes[] = $node;
        }
        // Cards offered in one layer are alternatives (one lane is played), so they only count as
        // "already offered" for the layers after it.
        foreach ($nodes as $node) {
            foreach ($node['offer'] ?? [] as $no) {
                $offered[tcgDeckCopyIdentity((string)$no)] = true;
            }
        }
        $out[] = $nodes;
    }

    return [
        'starter' => $starterKey,
        'group' => $group,
        'deck_label' => (string)$starter['label'],
        'deck' => [
            'main' => array_values($starter['main']),
            'energy' => array_values($starter['energy']),
        ],
        'layers' => $out,
    ];
}

/**
 * The kind of every node (stream "map"). A layer with "fixed" kinds takes them as listed. Otherwise
 * each lane draws from the layer's weights, with these rules: the map holds at most one Encore, a
 * layer holds at most one shop and one rest stop, and every drawn layer keeps at least one match.
 * A draw that breaks a rule becomes the layer's first match kind.
 *
 * With $edges (tourPlanMapEdges of the same table) no path holds more than TOUR_PLAN_QUIET_MAX stops
 * in a row without a match: a drawn stop that would make such a run, counting the fixed layers right
 * after it, becomes the layer's first match kind. Fixed layers are never changed.
 *
 * @return array<int,array<int,string>>
 */
function tourPlanMapKinds(string $seed, array $layers, ?array $edges = null): array {
    $c = 0;
    $encoreUsed = false;
    $out = [];
    foreach ($layers as $i => $row) {
        if (isset($row['fixed'])) {
            $out[$i] = array_values(array_map('strval', $row['fixed']));
            continue;
        }
        $types = $row['types'];
        $total = array_sum($types);
        $fallback = '';
        foreach (array_keys($types) as $k) {
            if (tourPlanIsMatchKind((string)$k) && $k !== 'encore') {
                $fallback = (string)$k;
                break;
            }
        }
        $lanes = [];
        $seen = [];
        for ($lane = 0; $lane < intval($row['width']); $lane++) {
            $roll = tcgRngDraw($seed, 'map', $c, $total);
            $kind = $fallback;
            foreach ($types as $k => $w) {
                if ($roll < $w) {
                    $kind = (string)$k;
                    break;
                }
                $roll -= $w;
            }
            if (($kind === 'encore' && $encoreUsed) || (!tourPlanIsMatchKind($kind) && isset($seen[$kind]))) {
                $kind = $fallback;
            }
            $encoreUsed = $encoreUsed || $kind === 'encore';
            $seen[$kind] = true;
            $lanes[] = $kind;
        }
        if (!array_filter($lanes, static fn($k) => tourPlanIsMatchKind($k))) {
            $lanes[tcgRngDraw($seed, 'map', $c, count($lanes))] = $fallback;
        }
        $out[$i] = $lanes;
    }
    if ($edges !== null) {
        $out = tourPlanQuietCap($out, $layers, $edges);
    }
    return $out;
}

/**
 * Apply the "quiet run" rule to drawn kinds (see tourPlanMapKinds). Draws nothing.
 *
 * @param array<int,array<int,string>> $kinds
 * @return array<int,array<int,string>>
 */
function tourPlanQuietCap(array $kinds, array $layers, array $edges): array {
    $layers = array_values($layers);
    $n = count($layers);
    $quiet = static fn(array $lanes): bool => !array_filter($lanes, static fn($k) => tourPlanIsMatchKind((string)$k));
    // $run[$lane]: the longest run of stops without a match that ends on that node of the layer before.
    $run = [];
    for ($i = 0; $i < $n; $i++) {
        $fixed = isset($layers[$i]['fixed']);
        // Fixed layers right after this one that hold no match at all: a quiet stop here runs on through them.
        $ahead = 0;
        for ($j = $i + 1; $j < $n && isset($layers[$j]['fixed']) && $quiet($kinds[$j]); $j++) {
            $ahead++;
        }
        $fallback = '';
        foreach (array_keys($layers[$i]['types'] ?? []) as $k) {
            if (tourPlanIsMatchKind((string)$k) && $k !== 'encore') {
                $fallback = (string)$k;
                break;
            }
        }
        $now = [];
        foreach ($kinds[$i] as $lane => $kind) {
            $before = 0;
            if ($i > 0) {
                foreach ($edges[$i - 1] ?? [] as $from => $list) {
                    if (in_array($lane, $list, true)) {
                        $before = max($before, intval($run[$from] ?? 0));
                    }
                }
            }
            if (!tourPlanIsMatchKind((string)$kind) && !$fixed && $fallback !== ''
                && $before + 1 + $ahead > TOUR_PLAN_QUIET_MAX) {
                $kind = $fallback;
                $kinds[$i][$lane] = $kind;
            }
            $now[$lane] = tourPlanIsMatchKind((string)$kind) ? 0 : $before + 1;
        }
        $run = $now;
    }
    return $kinds;
}

/**
 * The paths between layers (stream "map:edges"): for each node, the lanes of the next layer it leads
 * to. Lanes are spread over the same width, so a node leads straight ahead and, each on a coin flip,
 * to the neighbours of that lane. Two paths never cross, and every node of the next layer can be
 * reached. The last layer has no paths.
 *
 * @return array<int,array<int,array<int,int>>>
 */
function tourPlanMapEdges(string $seed, array $layers): array {
    $c = 0;
    $out = [];
    $n = count($layers);
    for ($i = 0; $i < $n; $i++) {
        $w = intval($layers[$i]['width']);
        if ($i === $n - 1) {
            $out[$i] = array_fill(0, $w, []);
            continue;
        }
        $nw = intval($layers[$i + 1]['width']);
        $rows = [];
        $floor = 0;
        $reached = [];
        for ($lane = 0; $lane < $w; $lane++) {
            if ($w === 1 || $nw === 1) {
                $list = range(0, $nw - 1);
            } else {
                // The lane straight ahead, by position across the width.
                $ahead = (int)round($lane * ($nw - 1) / ($w - 1));
                $list = [$ahead];
                foreach ([$ahead - 1, $ahead + 1] as $side) {
                    if ($side >= 0 && $side < $nw && tcgRngDraw($seed, 'map:edges', $c, 2) === 1) {
                        $list[] = $side;
                    }
                }
                // Paths never cross: nothing leads left of where the lane before it already leads.
                $list = array_values(array_filter($list, static fn($to) => $to >= $floor));
                if (!$list) {
                    $list = [$floor];
                }
            }
            sort($list);
            $floor = max($floor, max($list));
            $rows[$lane] = $list;
            foreach ($list as $to) {
                $reached[$to] = true;
            }
        }
        // A node nothing leads to is joined to the lane behind it.
        for ($to = 0; $to < $nw; $to++) {
            if (isset($reached[$to])) {
                continue;
            }
            $from = (int)round($to * ($w - 1) / max(1, $nw - 1));
            $rows[$from][] = $to;
            sort($rows[$from]);
        }
        $out[$i] = $rows;
    }
    return $out;
}

/**
 * The Members an opponent starts with on Stage: for each cost cap in turn, the highest-cost Member
 * of its list costing at most that much (first one on ties), each list position used once.
 *
 * @return array<int,array{slot:string, card:string}>
 */
function tourPlanStageCards(array $main, array $cardMap, array $caps): array {
    $used = [];
    $out = [];
    foreach (array_values($caps) as $n => $cap) {
        $best = -1;
        $bestCost = -1;
        foreach (array_values($main) as $idx => $no) {
            $card = $cardMap[$no] ?? null;
            if (isset($used[$idx]) || !$card || ($card['card_type'] ?? '') !== 'メンバー') {
                continue;
            }
            $cost = intval($card['cost'] ?? 0);
            if ($cost <= intval($cap) && $cost > $bestCost) {
                $best = $idx;
                $bestCost = $cost;
            }
        }
        if ($best < 0 || !isset(TOUR_PLAN_STAGE_SLOTS[$n])) {
            continue;
        }
        $used[$best] = true;
        $out[] = ['slot' => TOUR_PLAN_STAGE_SLOTS[$n], 'card' => (string)array_values($main)[$best]];
    }
    return $out;
}

/**
 * What one shop sells (stream "shop:<layer>.<lane>"): two Members and one Live from the best part of
 * the player's group, two run upgrades, and a Stamina refill. Fixed by the code alone.
 *
 * @return array{cards:array<int,array{no:string, price:int}>, perks:array<int,array{id:string, price:int}>, stamina:int}
 */
function tourPlanShopStock(string $seed, string $tag, array $pool, string $starterKey, array $cardMap): array {
    $none = [];
    $nos = tourPlanOffer($seed, 'shop:' . $tag, $pool, $starterKey, $cardMap, ['M', 'M', 'L'], TOUR_PLAN_SHOP_BAND, $none);
    $cards = [];
    foreach ($nos as $no) {
        $isLive = (($cardMap[$no]['card_type'] ?? '') === 'ライブ');
        $cards[] = ['no' => $no, 'price' => TOUR_PLAN_SHOP_PRICES[$isLive ? 'live' : 'member']];
    }
    $ids = array_keys(TOUR_PLAN_PERKS);
    $c = 0;
    tcgRngShuffle($ids, $seed, 'shop:' . $tag . ':perks', $c);
    $perks = [];
    foreach (array_slice($ids, 0, 2) as $id) {
        $perks[] = ['id' => (string)$id, 'price' => TOUR_PLAN_PERKS[$id]];
    }
    $items = array_keys(TOUR_PLAN_ITEMS);
    $ci = 0;
    $item = (string)$items[tcgRngDraw($seed, 'shop:' . $tag . ':item', $ci, count($items))];
    return [
        'cards' => $cards, 'perks' => $perks, 'stamina' => TOUR_PLAN_SHOP_PRICES['stamina'],
        'item' => ['id' => $item, 'price' => TOUR_PLAN_ITEMS[$item]],
        'reroll' => TOUR_PLAN_SHOP_REROLL,
        'remove' => TOUR_PLAN_SHOP_REMOVE,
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
    string $stopIndex,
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
 * One list of cards to choose from (a draft, or a shop's cards), drawn from its own stream.
 *
 * A card is not offered when it is in $offered (cards of earlier offers of this run; the caller adds
 * to it), when the starter already holds four copies of it, or, for a Live, when it needs a colour
 * the starter's Members do not print. The cards of one offer carry different names. An empty band
 * falls back to the group's whole list, and then to cards that were offered before.
 *
 * @param array $shape  slots, 'M' = Member, 'L' = Live
 * @param array $band   [from, to] share of the best-first list
 * @return array<int,string> card_no per slot
 */
function tourPlanOffer(string $seed, string $stream, array $pool, string $starterKey, array $cardMap, array $shape, array $band, array $offered): array {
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
    $c = 0;
    [$lo, $hi] = $band;
    $offer = [];
    // Two printings of one Member side by side read as the same choice twice.
    $names = [];
    foreach ($shape as $type) {
        $isLive = $type === 'L';
        $list = array_values($groupPool[$isLive ? 'lives' : 'members'] ?? []);
        $usable = static function (array $entry, bool $fresh = true) use (&$offered, &$names, $deckCopies, $colors, $isLive, $cardMap): bool {
            $no = (string)$entry['no'];
            $id = tcgDeckCopyIdentity($no);
            if (!isset($cardMap[$no]) || ($fresh && isset($offered[$id])) || ($deckCopies[$id] ?? 0) >= 4) {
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
            $cands = array_values(array_filter($list, static fn(array $e) => $usable($e, false)));
        }
        if (!$cands) {
            throw new RuntimeException('Tour plan: no card left to offer');
        }
        $no = (string)$cands[tcgRngDraw($seed, $stream, $c, count($cands))]['no'];
        $offered[tcgDeckCopyIdentity($no)] = true;
        $names[(string)($cardMap[$no]['name'] ?? '')] = true;
        $offer[] = $no;
    }
    return $offer;
}

/**
 * card_no of every card a plan names that the catalog does not have (empty when the plan can be
 * played): the starting deck, each opponent and its starting Stage, the draft offers, the shop
 * stock and the Encore board.
 *
 * @return array<int,string>
 */
function tourPlanMissingCards(array $plan, array $cardMap): array {
    $nos = array_merge($plan['deck']['main'] ?? [], $plan['deck']['energy'] ?? []);
    foreach ($plan['layers'] ?? [] as $nodes) {
        foreach ($nodes as $stop) {
            $opp = is_array($stop['opp'] ?? null) ? $stop['opp'] : [];
            $nos = array_merge($nos, $opp['main'] ?? [], $opp['energy'] ?? [], $opp['aces'] ?? [], $stop['offer'] ?? []);
            foreach ($stop['stage'] ?? [] as $st) {
                $nos[] = $st['card'] ?? '';
            }
            foreach ($stop['stock']['cards'] ?? [] as $it) {
                $nos[] = $it['no'] ?? '';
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
    }
    $missing = [];
    foreach (array_unique(array_map('strval', $nos)) as $no) {
        if ($no === '' || !isset($cardMap[$no])) {
            $missing[] = $no;
        }
    }
    return $missing;
}
