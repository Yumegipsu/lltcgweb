<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour plans: one code always gives the same run (the map and its paths, every node's opponent,
 * first player, starting Stage, pay and draft offer, the shop stock, the boss board, the Encore
 * board), built only from the frozen pool file and never from global random calls. Also guards the
 * pool file itself and the Encore boards it can produce.
 */
final class TourPlanDeterminismTest extends TestCase
{
    private const MEMBER = 'メンバー';
    private const LIVE = 'ライブ';
    private const ENERGY = 'エネルギー';
    private const COLORS = ['pink', 'red', 'yellow', 'green', 'blue', 'purple'];
    private const WILD = ['', 'any', 'gray', 'all', 'wild', 'all2'];

    private static array $pool = [];
    private static array $cardsData = [];
    private static array $cardMap = [];

    public static function setUpBeforeClass(): void {
        $root = dirname(__DIR__, 2);
        require_once $root . '/deck_validate.php';
        require_once $root . '/src/Game/Tour/TourPlan.php';
        self::$pool = tourPoolLoad(1);
        self::$cardsData = tcgLoadCardsData();
        self::$cardMap = tcgBuildCardMap(self::$cardsData);
    }

    /** @return array<int,string> 63 codes: every starter with 9 different numbers. */
    private function codes(): array {
        $out = [];
        foreach (TOUR_SEED_STARTERS as $s => $key) {
            for ($i = 0; $i < 9; $i++) {
                $out[] = tourSeedEncode(1, $key, ($s * 1000003 + $i * 7654321 + 17) % (TOUR_SEED_N_MAX + 1));
            }
        }
        return $out;
    }

    /** Plans are built once per code for the whole class (three tests walk the same 63). */
    private static array $plans = [];

    private function plan(string $code): array {
        return self::$plans[$code] ??= tourPlanBuild($code, self::$pool, self::$cardsData);
    }

    /** Every node of a plan, layer by layer. */
    private function nodes(array $plan): array {
        return array_merge(...array_values($plan['layers']));
    }

    private function isMatch(array $node): bool {
        return in_array($node['kind'], ['sprint', 'head', 'encore', 'boss', 'elite'], true);
    }

    /** Catalog card. (No PHPUnit array assertion on the catalog itself: those export the whole array.) */
    private function card(string $no): array {
        $card = self::$cardMap[$no] ?? null;
        if (!is_array($card)) {
            $this->fail("card $no is not in cards.json");
        }
        return $card;
    }

    private function hasPoint(string $no): bool {
        return !empty(self::$cardMap[$no]['loveca_point']) || tcgGetLovecaPointForCardNo($no) > 0;
    }

    /** Non-wild colours a Live requires. */
    private function liveColors(array $card): array {
        $out = [];
        foreach ($card['required_hearts'] ?? [] as $h) {
            $color = strtolower(trim((string)($h['color'] ?? '')));
            if (!in_array($color, self::WILD, true)) {
                $out[$color] = true;
            }
        }
        return array_keys($out);
    }

    // ── 7. Same code, same plan; every plan is legal ─────────────────────────────────────────

    public function testSameCodeGivesIdenticalPlan(): void {
        $a = $this->plan('1C15NM77');
        $b = $this->plan('1C15NM77');
        $this->assertSame(json_encode($a), json_encode($b));
        // Any spelling of the code is the same run.
        $this->assertSame(json_encode($a), json_encode($this->plan(' 1c15-nm77 ')));
        $this->assertSame(json_encode($a), json_encode($this->plan('IC15-NM77')));
        // A copy of the pool decoded afresh from disk gives the same plan (no hidden state).
        $fresh = json_decode((string)file_get_contents(tourPoolPath(1)), true);
        $this->assertSame(json_encode($a), json_encode(tourPlanBuild('1C15NM77', $fresh, self::$cardsData)));

        $this->assertSame('liella', $a['starter']);
        $this->assertSame('Superstar', $a['group']);
        $this->assertSame(self::$pool['starters']['liella']['main'], $a['deck']['main']);
        $this->assertSame(self::$pool['starters']['liella']['energy'], $a['deck']['energy']);
        $this->assertSame(self::$pool['starters']['liella']['label'], $a['deck_label']);
    }

    /** The layer table itself: what the client and the texts were written for. */
    public function testLayerTable(): void {
        $this->assertSame([1, 3, 3, 3, 3, 3, 3, 3, 2, 1], array_column(TOUR_PLAN_LAYERS, 'width'));
        $this->assertSame(['sprint'], TOUR_PLAN_LAYERS[0]['fixed']);
        $this->assertSame(['shop', 'rest'], TOUR_PLAN_LAYERS[8]['fixed']);
        $this->assertSame(['boss'], TOUR_PLAN_LAYERS[9]['fixed']);
        $this->assertSame('normal', TOUR_PLAN_LAYERS[9]['cpu'], 'the first boss plays on the Normal CPU');
        $this->assertSame(['p1' => 0, 'p2' => 0], TOUR_PLAN_HEAD_FIRST_BOSS);
        $this->assertSame(2, TOUR_PLAN_QUIET_MAX);
        foreach ([1, 2, 3, 4, 5, 6, 7] as $i) {
            $this->assertArrayNotHasKey('fixed', TOUR_PLAN_LAYERS[$i]);
            $kinds = array_keys(TOUR_PLAN_LAYERS[$i]['types']);
            $this->assertSame([], array_values(array_diff($kinds, ['sprint', 'head', 'encore', 'elite', 'shop', 'rest', 'gacha', 'workshop', 'studio', 'event'])), "layer $i");
            $this->assertNotEmpty(array_intersect($kinds, ['sprint', 'head']), "layer $i can always fall back to a match");
        }
        $this->assertSame(['sprint', 'head', 'encore', 'boss', 'elite'], TOUR_PLAN_MATCH_KINDS);
        $this->assertSame(['gacha', 'workshop', 'event', 'studio'], TOUR_PLAN_VISIT_KINDS);
        $this->assertSame(['stage_fright', 'power_cut', 'late_arrival'], array_keys(TOUR_PLAN_ITEMS));
        $this->assertSame(['center', 'left', 'right'], TOUR_PLAN_STAGE_SLOTS);
        $this->assertSame(['opening_act', 'extra_energy', 'big_hand'], array_keys(TOUR_PLAN_PERKS));
        // The most a run can pay stays under the caps of the payout.
        require_once dirname(__DIR__, 2) . '/src/Game/Tour/TourRun.php';
        $coins = 0;
        $medals = 0;
        foreach (TOUR_PLAN_LAYERS as $row) {
            $coins += intval($row['coins']);
            $medals += max(intval($row['medals']), isset($row['fixed']) && in_array('rest', $row['fixed'], true) ? TOUR_REST_MEDALS : 0);
        }
        $this->assertSame(260, $coins);
        $this->assertLessThanOrEqual(TOUR_COIN_RUN_CAP, $coins, 'a full run stays under the Coin cap');
        $this->assertSame(570, $medals, 'every match won, and the last rest stop at full Stamina');
    }

    /** Item 1: the map. Widths, kinds, paths that never cross, every node reachable. */
    public function testMapShapeForManyCodes(): void {
        $codes = $this->codes();
        $this->assertGreaterThanOrEqual(60, count($codes));
        $widths = array_column(TOUR_PLAN_LAYERS, 'width');
        $last = count($widths) - 1;
        $kindsSeen = [];
        $maps = [];
        $withEncore = 0;
        $forks = 0;
        foreach ($codes as $code) {
            $plan = $this->plan($code);
            $starter = self::$pool['starters'][$plan['starter']];
            $this->assertSame(['starter', 'group', 'deck_label', 'deck', 'layers'], array_keys($plan), $code);
            $this->assertSame(tourSeedDecode($code)['starter'], $plan['starter'], $code);
            $this->assertSame($starter['group'], $plan['group'], $code);
            $this->assertCount(60, $plan['deck']['main'], $code);
            $this->assertCount(12, $plan['deck']['energy'], $code);

            $layers = $plan['layers'];
            $this->assertSame($widths, array_map('count', $layers), "$code: layer widths");
            $encores = 0;
            $reached = [0 => [0 => true]];
            foreach ($layers as $i => $nodes) {
                $row = TOUR_PLAN_LAYERS[$i];
                $allowed = $row['fixed'] ?? array_keys($row['types']);
                $this->assertSame(range(0, $widths[$i] - 1), array_keys($nodes), "$code layer $i: lanes are a list");
                $count = ['shop' => 0, 'rest' => 0, 'match' => 0, 'gacha' => 0, 'workshop' => 0, 'event' => 0, 'studio' => 0];
                foreach ($nodes as $lane => $node) {
                    $label = "$code node $i-$lane";
                    $this->assertSame([$i . '-' . $lane, $i, $lane], [$node['id'], $node['index'], $node['lane']], $label);
                    $this->assertContains($node['kind'], $allowed, $label);
                    $kindsSeen[$node['kind']] = ($kindsSeen[$node['kind']] ?? 0) + 1;
                    $venue = ['shop' => 'shop', 'rest' => 'rest', 'encore' => 'encore', 'gacha' => 'gacha', 'workshop' => 'workshop', 'event' => 'event', 'studio' => 'studio'][$node['kind']] ?? $row['venue'];
                    $this->assertSame($venue, $node['venue'], $label);
                    $encores += $node['kind'] === 'encore' ? 1 : 0;
                    $count[$this->isMatch($node) ? 'match' : $node['kind']]++;

                    // Paths: lanes of the next layer, sorted, each once.
                    $next = $node['next'];
                    if ($i === $last) {
                        $this->assertSame([], $next, "$label: the last layer leads nowhere");
                        continue;
                    }
                    $this->assertNotEmpty($next, "$label: a dead end");
                    $sorted = array_values(array_unique($next));
                    sort($sorted);
                    $this->assertSame($sorted, $next, "$label: next is sorted and without repeats");
                    foreach ($next as $to) {
                        $this->assertIsInt($to, $label);
                        $this->assertArrayHasKey($to, $layers[$i + 1], "$label leads to a lane the next layer does not have");
                        if (isset($reached[$i][$lane])) {
                            $reached[$i + 1][$to] = true;
                        }
                    }
                    $forks += count($next) > 1 ? 1 : 0;
                }
                // Two paths never cross.
                for ($a = 0; $a < $widths[$i]; $a++) {
                    for ($b = $a + 1; $b < $widths[$i] && $i < $last; $b++) {
                        $this->assertLessThanOrEqual(min($nodes[$b]['next']), max($nodes[$a]['next']), "$code layer $i: the paths of lanes $a and $b cross");
                    }
                }
                if (!isset($row['fixed'])) {
                    $this->assertGreaterThanOrEqual(1, $count['match'], "$code layer $i has a match");
                    $this->assertLessThanOrEqual(1, $count['shop'], "$code layer $i: one shop at most");
                    $this->assertLessThanOrEqual(1, $count['rest'], "$code layer $i: one rest stop at most");
                    foreach (TOUR_PLAN_VISIT_KINDS as $visit) {
                        $this->assertLessThanOrEqual(1, $count[$visit], "$code layer $i: one $visit stop at most");
                    }
                }
            }
            foreach ($layers as $i => $nodes) {
                $got = array_keys($reached[$i] ?? []);
                sort($got);
                $this->assertSame(array_keys($nodes), $got, "$code layer $i: every node can be reached from the first one");
            }
            $this->assertLessThanOrEqual(1, $encores, "$code: one Encore per map at most");
            $withEncore += $encores;
            $this->assertSame(['sprint'], array_column($layers[0], 'kind'), $code);
            $this->assertSame(['shop', 'rest'], array_column($layers[8], 'kind'), $code);
            $this->assertSame(['boss'], array_column($layers[9], 'kind'), $code);
            $this->assertSame([[0], [0]], array_column($layers[8], 'next'), "$code: both backstage nodes lead to the Dome");
            // No way through the map is a free ride: never more than two stops in a row without a match,
            // and at least four matches on every path.
            $walk = function (int $i, int $lane, int $quiet, int $matches) use (&$walk, $layers, $last, $code): void {
                $node = $layers[$i][$lane];
                $quiet = $this->isMatch($node) ? 0 : $quiet + 1;
                $matches += $this->isMatch($node) ? 1 : 0;
                $this->assertLessThanOrEqual(TOUR_PLAN_QUIET_MAX, $quiet, "$code node $i-$lane: too many stops in a row without a match");
                if ($i === $last) {
                    $this->assertGreaterThanOrEqual(4, $matches, "$code: a path with fewer than four matches");
                    return;
                }
                foreach ($node['next'] as $to) {
                    $walk($i + 1, $to, $quiet, $matches);
                }
            };
            $walk(0, 0, 0, 0);
            $this->assertSame([[0, 1, 2]], array_column($layers[0], 'next'), "$code: the first node leads everywhere");

            $this->assertSame([], tourPlanMissingCards($plan, self::$cardMap), "$code: every card of the plan is in the catalog");
            $maps[json_encode(array_map(static fn(array $nodes): array => array_map(static fn(array $n): array => [$n['kind'], $n['next']], $nodes), $layers))] = true;
        }
        foreach (['sprint', 'head', 'encore', 'boss', 'elite', 'shop', 'rest', 'gacha', 'workshop', 'studio', 'event'] as $kind) {
            $this->assertGreaterThan(0, $kindsSeen[$kind] ?? 0, "no $kind node in " . count($codes) . ' maps');
        }
        $this->assertGreaterThan(5, $withEncore, 'some maps hold an Encore');
        $this->assertLessThan(count($codes), $withEncore, 'and some do not');
        $this->assertGreaterThan(count($codes) * 3, $forks, 'the maps do branch');
        $this->assertGreaterThan(count($codes) - 5, count($maps), 'the maps differ from code to code');
    }

    /** Item 1: what a match node holds. */
    public function testMatchNodesForManyCodes(): void {
        $firsts = ['p1' => 0, 'p2' => 0];
        $last = count(TOUR_PLAN_LAYERS) - 1;
        $stageCount = 0;
        $elites = 0;
        $eventsSeen = [];
        foreach ($this->codes() as $code) {
            $plan = $this->plan($code);
            $encoreBoard = null;
            foreach ($this->nodes($plan) as $node) {
                $i = $node['index'];
                $row = TOUR_PLAN_LAYERS[$i];
                $label = "$code node {$node['id']} ({$node['kind']})";
                if (!$this->isMatch($node)) {
                    foreach (['opp', 'stage', 'offer', 'pay', 'head', 'first', 'cpu_difficulty', 'encore', 'boss', 'elite'] as $key) {
                        $this->assertArrayNotHasKey($key, $node, "$label $key");
                    }
                    if ($node['kind'] === 'gacha') {
                        $this->assertSame(TOUR_PLAN_GACHA, $node['gacha'], $label);
                    } elseif ($node['kind'] === 'workshop') {
                        $this->assertSame(['max' => TOUR_PLAN_WORKSHOP_MAX], $node['workshop'], $label);
                    } elseif ($node['kind'] === 'event') {
                        $this->assertSame(['id'], array_keys($node['event']), $label);
                        $this->assertContains($node['event']['id'], TOUR_PLAN_EVENTS, $label);
                        $eventsSeen[$node['event']['id']] = true;
                    }
                    continue;
                }
                $isEncore = $node['kind'] === 'encore';
                $isElite = $node['kind'] === 'elite';
                // An elite match: the CPU one tier up, more upgrades, one more Member on Stage, twice the Medals, an item.
                $cpu = $isElite ? TOUR_PLAN_MAP_CPU[$row['cpu']] : $row['cpu'];
                $this->assertSame($isEncore ? 'easy' : $cpu, $node['cpu_difficulty'], $label);
                $this->assertSame($node['kind'] === 'boss' ? TOUR_PLAN_HEAD_FIRST_BOSS : TOUR_PLAN_HEAD[$node['kind']], $node['head'], $label . ' (the first map)');
                $this->assertSame(['coins' => $row['coins'], 'medals' => $row['medals'] * ($isElite ? TOUR_PLAN_ELITE_MEDALS_X : 1)], $node['pay'], $label);
                $this->assertSame($isElite, isset($node['elite']), $label);
                if ($isElite) {
                    $this->assertSame(['item'], array_keys($node['elite']), $label);
                    $this->assertArrayHasKey($node['elite']['item'], TOUR_PLAN_ITEMS, $label);
                    $elites++;
                }
                $this->assertGreaterThan(0, $node['pay']['coins'], $label);
                $this->assertGreaterThan(0, $node['pay']['medals'], $label);
                $this->assertContains($node['first'], ['p1', 'p2'], $label);
                $this->assertSame($i < $last, isset($node['offer']), $label);
                $this->assertSame($node['kind'] === 'boss', isset($node['boss']), $label);
                $this->assertSame($isEncore, isset($node['encore']), $label);
                $this->assertSame(!$isEncore, isset($node['stage']), $label);

                $opp = $node['opp'];
                $this->assertSame(['group', 'starter', 'deck_label', 'main', 'energy', 'aces'], array_keys($opp), $label);
                $oppStarter = self::$pool['starters'][$opp['starter']] ?? null;
                $this->assertIsArray($oppStarter, $label);
                $this->assertSame($oppStarter['group'], $opp['group'], $label);
                $this->assertSame($oppStarter['label'], $opp['deck_label'], $label);
                $this->assertNotSame($plan['group'], $opp['group'], "$label: opponent is from another group");
                $this->assertCount(60, $opp['main'], $label);
                $this->assertCount(12, $opp['energy'], $label);
                $this->assertSame($oppStarter['energy'], $opp['energy'], $label);

                // Every opponent list is a legal deck.
                $check = tcgValidateDeckLists($opp['main'], $opp['energy'], self::$cardMap, null);
                $this->assertTrue($check['valid'], $label . ': ' . implode('; ', $check['errors']));

                // Exactly the planned number of the starter's weakest cards were replaced, same type.
                $want = $isEncore ? 0 : intval($row['upgrades']) + ($isElite ? TOUR_PLAN_ELITE_UPGRADES : 0);
                $changed = [];
                foreach ($opp['main'] as $idx => $no) {
                    if ($no !== $oppStarter['main'][$idx]) {
                        $changed[] = $idx;
                        $this->assertSame(
                            $this->card($oppStarter['main'][$idx])['card_type'],
                            $this->card($no)['card_type'],
                            "$label: index $idx keeps its card type"
                        );
                        $this->assertFalse($this->hasPoint($no), "$label: $no");
                    }
                }
                $this->assertCount($want, $changed, $label);
                $liveUp = intdiv($want, 5);
                $expectIdx = array_merge(
                    array_slice($oppStarter['weak_members'], 0, $want - $liveUp),
                    array_slice($oppStarter['weak_lives'], 0, $liveUp)
                );
                sort($expectIdx);
                $this->assertSame($expectIdx, $changed, "$label: the weakest cards are the ones replaced");

                // Cards to watch: up to three, all in the list; the upgrade cards first.
                $this->assertNotEmpty($opp['aces'], $label);
                $this->assertLessThanOrEqual(3, count($opp['aces']), $label);
                $fresh = 0;
                foreach ($opp['aces'] as $ace) {
                    $this->assertContains($ace, $opp['main'], "$label: ace $ace");
                    $fresh += in_array($ace, $oppStarter['main'], true) ? 0 : 1;
                }
                $this->assertSame(min(3, $want), $fresh, "$label: aces are the upgrade cards, topped up from the starter's");
                if ($want === 0) {
                    $this->assertSame($oppStarter['aces'], $opp['aces'], $label);
                }

                if ($isEncore) {
                    $this->assertSame('p2', $node['first'], $label);
                    $this->assertSame($oppStarter['main'], $opp['main'], "$label: the Encore opponent is a plain starter");
                    $encoreBoard = $node['encore'];
                    $this->assertSame(tourEncorePlan($code, self::$pool, $plan['group'], self::$cardMap), $encoreBoard, "$label: the board of this code");
                    continue;
                }
                $firsts[$node['first']]++;

                // Members the opponent starts with on Stage: one per cost cap, the dearest Member of its
                // list under the cap, centre first, each list position used once.
                $caps = $row['stage'];
                if ($isElite && count($caps) < 3) {
                    $caps[] = TOUR_PLAN_MAP_STAGE_EXTRA;
                }
                $this->assertNotEmpty($caps, $label);
                $this->assertCount(count($caps), $node['stage'], $label);
                $this->assertSame(array_slice(['center', 'left', 'right'], 0, count($caps)), array_column($node['stage'], 'slot'), $label);
                $left = $opp['main'];
                foreach ($node['stage'] as $n => $st) {
                    $this->assertSame(['slot', 'card'], array_keys($st), $label);
                    $at = array_search($st['card'], $left, true);
                    $this->assertNotFalse($at, "$label: Stage card {$st['card']} is not (or no longer) in the opponent's list");
                    $card = $this->card($st['card']);
                    $this->assertSame(self::MEMBER, $card['card_type'], $label);
                    $cost = intval($card['cost']);
                    $this->assertLessThanOrEqual($caps[$n], $cost, "$label slot {$st['slot']}");
                    foreach ($left as $no) {
                        $c = $this->card($no);
                        if ($c['card_type'] === self::MEMBER && intval($c['cost']) <= $caps[$n]) {
                            $this->assertLessThanOrEqual($cost, intval($c['cost']), "$label: $no costs more than the chosen Stage Member");
                        }
                    }
                    unset($left[$at]);
                    $stageCount++;
                }
                if ($node['kind'] === 'boss') {
                    $this->assertSame(['stage_card' => $node['stage'][0]['card'], 'extra_energy' => 1], $node['boss'], $label);
                    $this->assertCount(2, $node['stage'], $label);
                }
            }
        }
        // Who goes first is a coin per node: both sides must come up often.
        $this->assertGreaterThan(150, $firsts['p1']);
        $this->assertGreaterThan(150, $firsts['p2']);
        $this->assertGreaterThan(600, $stageCount);
    }

    /** Item 1: draft offers of every match node, and the stock of every shop. */
    public function testOffersAndShopStockForManyCodes(): void {
        $offers = 0;
        $shops = 0;
        $perkPairs = [];
        foreach ($this->codes() as $code) {
            $plan = $this->plan($code);
            $starter = self::$pool['starters'][$plan['starter']];
            $group = self::$pool['groups'][$plan['group']];
            $rank = ['M' => array_flip(array_column($group['members'], 'no')), 'L' => array_flip(array_column($group['lives'], 'no'))];
            $size = ['M' => count($group['members']), 'L' => count($group['lives'])];

            /** One list of three cards the player may put into the deck. */
            $checkList = function (array $nos, array $shape, ?array $band, string $label) use ($plan, $starter, $rank, $size): void {
                $this->assertCount(3, $nos, $label);
                $names = [];
                foreach ($nos as $slot => $no) {
                    $here = "$label slot $slot ($no)";
                    $card = $this->card($no);
                    $type = $shape[$slot];
                    $this->assertSame($type === 'L' ? self::LIVE : self::MEMBER, $card['card_type'], $here);
                    $this->assertNotContains((string)($card['rarity'] ?? ''), ['SD', 'SD2'], $here);
                    $this->assertFalse($this->hasPoint($no), "$here carries deck points");
                    $this->assertTrue(isset($rank[$type][$no]), "$here is in the group's pool");
                    $this->assertTrue(deckgenCardMatchesGroupFilter($card, $plan['group']), $here);
                    $this->assertLessThan(4, tcgCountCopiesByIdentity($starter['main'], $no), $here);
                    if ($type === 'L') {
                        $this->assertSame([], array_values(array_diff($this->liveColors($card), $starter['member_colors'])),
                            "$here needs a colour the starter's Members do not have");
                    } elseif ($band !== null) {
                        // Members always come from the rank band (their bands are never empty).
                        [$lo, $hi] = $band;
                        $share = $rank[$type][$no] / $size[$type];
                        $this->assertGreaterThanOrEqual(floor($lo * $size[$type]) / $size[$type], $share, $here);
                        $this->assertLessThan($hi + 1 / $size[$type], $share, $here);
                    }
                    $names[(string)$card['name']] = true;
                    // Whatever is taken, the deck stays legal: put it over the weakest card of its type.
                    $main = $starter['main'];
                    $main[$type === 'L' ? $starter['weak_lives'][0] : $starter['weak_members'][0]] = $no;
                    $check = tcgValidateDeckLists($main, $starter['energy'], self::$cardMap, null);
                    $this->assertTrue($check['valid'], "$here: " . implode('; ', $check['errors']));
                }
                $this->assertCount(3, $names, "$label: three different names");
            };

            $before = [];
            foreach ($plan['layers'] as $i => $nodes) {
                $row = TOUR_PLAN_LAYERS[$i];
                $here = [];
                foreach ($nodes as $node) {
                    $label = "$code node {$node['id']}";
                    if (isset($node['offer'])) {
                        $checkList($node['offer'], $row['shape'], $row['band'], "$label offer");
                        foreach ($node['offer'] as $no) {
                            $id = tcgDeckCopyIdentity($no);
                            $this->assertArrayNotHasKey($id, $before, "$label: $no was already offered in an earlier layer");
                            $here[$id] = true;
                        }
                        $offers++;
                    }
                    if ($node['kind'] !== 'shop') {
                        $this->assertArrayNotHasKey('stock', $node, $label);
                        continue;
                    }
                    $stock = $node['stock'];
                    $this->assertSame(['cards', 'perks', 'stamina', 'item', 'reroll', 'remove'], array_keys($stock), $label);
                    $this->assertSame(TOUR_PLAN_ITEMS[$stock['item']['id']] ?? null, $stock['item']['price'], $label);
                    $this->assertSame([TOUR_PLAN_SHOP_REROLL, TOUR_PLAN_SHOP_REMOVE], [$stock['reroll'], $stock['remove']], $label);
                    $this->assertSame(50, $stock['stamina'], $label);
                    $this->assertSame([['no', 'price'], ['no', 'price'], ['no', 'price']], array_map('array_keys', $stock['cards']), $label);
                    $this->assertSame([45, 45, 55], array_column($stock['cards'], 'price'), "$label: two Members and a Live");
                    $checkList(array_column($stock['cards'], 'no'), ['M', 'M', 'L'], TOUR_PLAN_SHOP_BAND, "$label stock");
                    $this->assertCount(2, $stock['perks'], $label);
                    $ids = array_column($stock['perks'], 'id');
                    $this->assertCount(2, array_unique($ids), "$label: two different run upgrades");
                    foreach ($stock['perks'] as $perk) {
                        $this->assertSame(['id', 'price'], array_keys($perk), $label);
                        $this->assertSame(TOUR_PLAN_PERKS[$perk['id']] ?? null, $perk['price'], "$label {$perk['id']}");
                    }
                    sort($ids);
                    $perkPairs[implode('+', $ids)] = true;
                    $shops++;
                }
                // Offers of one layer are alternatives; they count as offered for the layers after it.
                $before += $here;
            }
        }
        $this->assertGreaterThan(500, $offers);
        $this->assertGreaterThan(100, $shops);
        $this->assertCount(3, $perkPairs, 'every pair of run upgrades is stocked somewhere');
    }

    // ── 8. Different codes differ ────────────────────────────────────────────────────────────

    public function testDifferentNumberChangesTheRun(): void {
        $firstSame = [];
        foreach (TOUR_SEED_STARTERS as $key) {
            $base = $this->plan(tourSeedEncode(1, $key, 1234567));
            foreach ([1234568, 1, 99999999] as $n) {
                $other = $this->plan(tourSeedEncode(1, $key, $n));
                $this->assertSame($base['starter'], $other['starter']);
                $this->assertSame($base['deck'], $other['deck'], 'the starting deck depends on the deck index only');
                $sig = fn(array $p): string => json_encode(array_map(
                    static fn(array $n): array => [$n['kind'], $n['next'], $n['offer'] ?? null, $n['opp']['starter'] ?? null, $n['opp']['main'] ?? null, $n['stock'] ?? null],
                    $this->nodes($p)
                ));
                $this->assertNotSame($sig($base), $sig($other), "$key: N 1234567 vs $n");
                // Already the first node, which every map has, differs in what it offers or whom it meets.
                $first = static fn(array $p): string => json_encode([$p['layers'][0][0]['offer'], $p['layers'][0][0]['opp']['starter'], $p['layers'][0][0]['first']]);
                $firstSame[$key][] = $first($base) === $first($other);
            }
        }
        $same = array_sum(array_map(static fn(array $l): int => count(array_filter($l)), $firstSame));
        $this->assertLessThan(3, $same, 'the first node differs from code to code');
    }

    /** A layer table passed in replaces the default one: the plan follows it exactly. */
    public function testPlanFollowsTheLayerTableItIsGiven(): void {
        $row = static fn(array $kinds, array $over = []): array => $over + [
            'width' => count($kinds), 'fixed' => $kinds, 'venue' => 'hall', 'cpu' => 'normal', 'upgrades' => 0,
            'stage' => [4], 'shape' => ['M', 'M', 'L'], 'band' => [0.1, 0.6], 'coins' => 7, 'medals' => 9,
        ];
        $table = [$row(['sprint']), $row(['shop', 'encore', 'rest', 'head'], ['stage' => [9, 4, 2]]), $row(['boss'], ['stage' => []])];
        $code = tourSeedEncode(1, 'muse', 2468);
        $plan = tourPlanBuild($code, self::$pool, self::$cardsData, $table);
        $this->assertSame(json_encode($plan), json_encode(tourPlanBuild($code, self::$pool, self::$cardsData, $table)));
        $this->assertSame([['sprint'], ['shop', 'encore', 'rest', 'head'], ['boss']], array_map(static fn($l) => array_column($l, 'kind'), $plan['layers']));
        $this->assertSame([[0, 1, 2, 3]], array_column($plan['layers'][0], 'next'));
        $this->assertSame([[0], [0], [0], [0]], array_column($plan['layers'][1], 'next'));
        $this->assertSame(['coins' => 7, 'medals' => 9], $plan['layers'][1][3]['pay']);
        $this->assertSame(['center', 'left', 'right'], array_column($plan['layers'][1][3]['stage'], 'slot'), 'three caps, three slots');
        $this->assertSame([], $plan['layers'][2][0]['stage'], 'no cap, nobody on Stage');
        $this->assertSame('', $plan['layers'][2][0]['boss']['stage_card']);
        $this->assertSame([], tourPlanMissingCards($plan, self::$cardMap));
        // The streams are per node, so a node keeps its opponent whatever else the table holds.
        $other = tourPlanBuild($code, self::$pool, self::$cardsData, [$row(['sprint']), $row(['rest', 'rest', 'rest', 'head'], ['stage' => [9, 4, 2]]), $row(['boss'])]);
        $this->assertSame($plan['layers'][1][3]['opp'], $other['layers'][1][3]['opp']);
        $this->assertSame($plan['layers'][1][3]['first'], $other['layers'][1][3]['first']);
    }

    /** The path rules, on tables of other widths than the default one. */
    public function testPathsNeverCrossForAnyWidths(): void {
        $checked = 0;
        foreach ([[1, 2, 3, 4, 1], [1, 4, 2, 4, 3, 1], [2, 5, 5, 1], [3, 3, 3], [1, 5, 1, 5, 2]] as $widths) {
            $layers = array_map(static fn(int $w): array => ['width' => $w], $widths);
            for ($n = 0; $n < 60; $n++) {
                $code = tourSeedEncode(1, 'muse', 1000 + $n * 7919);
                $edges = tourPlanMapEdges($code, $layers);
                $this->assertSame($edges, tourPlanMapEdges($code, $layers));
                $this->assertCount(count($widths), $edges);
                foreach ($edges as $i => $rows) {
                    $label = $code . ' ' . json_encode($widths) . " layer $i";
                    $this->assertCount($widths[$i], $rows, $label);
                    if ($i === count($widths) - 1) {
                        $this->assertSame(array_fill(0, $widths[$i], []), $rows, $label);
                        continue;
                    }
                    $seen = [];
                    $floor = 0;
                    foreach ($rows as $lane => $list) {
                        $this->assertNotEmpty($list, "$label lane $lane");
                        $sorted = array_values(array_unique($list));
                        sort($sorted);
                        $this->assertSame($sorted, $list, "$label lane $lane");
                        $this->assertGreaterThanOrEqual($floor, min($list), "$label lane $lane crosses the lane before it");
                        $this->assertLessThan($widths[$i + 1], max($list), "$label lane $lane");
                        $floor = max($list);
                        $seen += array_flip($list);
                    }
                    $this->assertCount($widths[$i + 1], $seen, "$label: a node of the next layer has no way in");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(900, $checked);
    }

    public function testDeckIndexChangesTheStarter(): void {
        $seen = [];
        foreach (TOUR_SEED_STARTERS as $key) {
            $plan = $this->plan(tourSeedEncode(1, $key, 1234567));
            $this->assertSame($key, $plan['starter']);
            $this->assertSame(self::$pool['starters'][$key]['main'], $plan['deck']['main']);
            $seen[json_encode($plan['deck']['main'])] = true;
        }
        $this->assertCount(count(TOUR_SEED_STARTERS), $seen, 'seven deck indexes, seven different decks');
    }

    // ── 9. No global random state in, none out ───────────────────────────────────────────────

    public function testPlanIgnoresAndPreservesTheGlobalGenerator(): void {
        foreach (['1C15NM77', '10000003', '1VZZZZZ7'] as $code) {
            mt_srand(1);
            srand(1);
            $a = json_encode($this->plan($code));
            mt_srand(2);
            srand(2);
            $b = json_encode($this->plan($code));
            $this->assertSame($a, $b, $code);
        }

        mt_srand(4242);
        $first = mt_rand();
        $second = mt_rand();
        $third = mt_rand();
        mt_srand(4242);
        $this->assertSame($first, mt_rand());
        $this->plan('1C15NM77');
        $this->assertSame($second, mt_rand(), 'building a plan must not draw from or reseed mt_rand');
        $info = null;
        tourEncorePlan('1C15NM77', self::$pool, 'Superstar', self::$cardMap, $info);
        $this->assertSame($third, mt_rand());
        mt_srand();
    }

    public function testPlanRejectsUnusableCodes(): void {
        foreach (['1C15NM7R' => 'seed_checksum', '2C15NM77' => 'seed_version', '1C15' => 'seed_invalid'] as $code => $want) {
            try {
                $this->plan((string)$code);
                $this->fail("plan built for $code");
            } catch (\TourSeedError $e) {
                $this->assertSame($want, $e->tourCode);
            }
        }
        $this->expectException(\RuntimeException::class);
        tourPlanBuild('1C15NM77', ['gen' => 2] + self::$pool, self::$cardsData);
    }

    // ── 10. The frozen pool file ─────────────────────────────────────────────────────────────

    public function testEveryPoolCardExistsInTheCatalog(): void {
        $pool = self::$pool;
        $nos = [];
        foreach ($pool['starters'] as $starter) {
            array_push($nos, ...$starter['main'], ...$starter['energy'], ...$starter['aces']);
        }
        foreach ($pool['groups'] as $group) {
            array_push($nos, ...array_column($group['members'], 'no'), ...array_column($group['lives'], 'no'));
            array_push($nos, ...$group['vanilla_members'], ...$group['vanilla_lives']);
            $fb = $group['encore_fallback'];
            array_push($nos, $fb['live'], $fb['stage']['left'], $fb['stage']['right'], $fb['solution']['card']);
            array_push($nos, ...$fb['hand'], ...$fb['yell_stack'], ...$fb['banked']);
        }
        $exact = [];
        foreach (self::$cardsData['cards'] as $c) {
            $exact[(string)($c['card_no'] ?? '')] = true;
        }
        $nos = array_values(array_unique($nos));
        $this->assertGreaterThan(1000, count($nos));
        $missing = [];
        foreach ($nos as $no) {
            if (!is_string($no) || !isset($exact[$no])) {
                $missing[] = $no;
            }
        }
        $this->assertSame([], $missing, 'pool cards that are not in cards.json (renamed?)');
    }

    public function testPoolFileShape(): void {
        $pool = self::$pool;
        $this->assertSame(1, $pool['gen']);
        $this->assertSame(TOUR_SEED_STARTERS, $pool['starter_order'], 'deck index in a code = position in starter_order');
        $this->assertSame(TOUR_SEED_STARTERS, array_keys($pool['starters']));
        $this->assertSame(tourPoolGroupOrder($pool), array_keys($pool['groups']));
        $this->assertCount(5, $pool['groups']);
        $this->assertTrue($pool === tourPoolLoad(1), 'cached load returns the same data');

        foreach ($pool['starters'] as $key => $starter) {
            $this->assertArrayHasKey($starter['group'], $pool['groups'], $key);
            $this->assertContains($key, $pool['groups'][$starter['group']]['starters'], $key);
            $this->assertNotSame('', (string)$starter['label'], $key);
            $this->assertCount(60, $starter['main'], $key);
            $this->assertCount(12, $starter['energy'], $key);
            $check = tcgValidateDeckLists($starter['main'], $starter['energy'], self::$cardMap, null);
            $this->assertTrue($check['valid'], $key . ': ' . implode('; ', $check['errors']));
            $this->assertSame(self::$cardsData['starter_decks'][$key]['main_deck'], $starter['main'], "$key is the catalog starter");

            // weak_members / weak_lives together index every card once, by type, weakest first.
            $this->assertCount(48, $starter['weak_members'], $key);
            $this->assertCount(12, $starter['weak_lives'], $key);
            $allIdx = array_merge($starter['weak_members'], $starter['weak_lives']);
            sort($allIdx);
            $this->assertSame(range(0, 59), $allIdx, $key);
            $prev = null;
            foreach ($starter['weak_members'] as $idx) {
                $card = $this->card($starter['main'][$idx]);
                $this->assertSame(self::MEMBER, $card['card_type'], "$key index $idx");
                $q = [deckgenMemberBuildScore($card), $idx];
                if ($prev !== null) {
                    $this->assertGreaterThan(0, $q <=> $prev, "$key weak_members order at $idx");
                }
                $prev = $q;
            }
            foreach ($starter['weak_lives'] as $idx) {
                $this->assertSame(self::LIVE, $this->card($starter['main'][$idx])['card_type'], "$key index $idx");
            }

            $this->assertNotEmpty($starter['member_colors'], $key);
            $this->assertSame([], array_values(array_diff($starter['member_colors'], self::COLORS)), $key);
            $printed = [];
            foreach ($starter['main'] as $no) {
                $card = $this->card($no);
                if ($card['card_type'] === self::MEMBER) {
                    foreach ($card['hearts'] ?? [] as $h) {
                        $printed[(string)$h['color']] = true;
                    }
                }
            }
            foreach ($starter['member_colors'] as $color) {
                $this->assertArrayHasKey($color, $printed, "$key $color");
            }
            $this->assertCount(3, $starter['aces'], $key);
            foreach ($starter['aces'] as $ace) {
                $this->assertContains($ace, $starter['main'], $key);
                $this->assertSame(self::MEMBER, $this->card($ace)['card_type'], $key);
            }
        }

        $starterIds = [];
        foreach ($pool['starters'] as $starter) {
            foreach ($starter['main'] as $no) {
                $starterIds[tcgDeckCopyIdentity($no)] = true;
            }
        }
        foreach ($pool['groups'] as $name => $group) {
            $this->assertNotEmpty($group['starters'], $name);
            foreach (['members' => self::MEMBER, 'lives' => self::LIVE] as $listKey => $type) {
                $list = $group[$listKey];
                $this->assertGreaterThan(30, count($list), "$name $listKey");
                $ids = [];
                $prev = null;
                foreach ($list as $entry) {
                    $no = $entry['no'];
                    $card = $this->card($no);
                    $label = "$name $listKey $no";
                    $this->assertSame($type, $card['card_type'], $label);
                    $this->assertTrue(deckgenCardMatchesGroupFilter($card, $name), $label);
                    $this->assertNotContains((string)($card['rarity'] ?? ''), ['SD', 'SD2'], $label);
                    $this->assertFalse($this->hasPoint($no), "$label carries deck points");
                    $id = tcgDeckCopyIdentity($no);
                    $this->assertFalse(isset($ids[$id]), "$label: one printing per card");
                    $this->assertFalse(isset($starterIds[$id]), "$label is a starter card");
                    $ids[$id] = true;
                    $this->assertIsInt($entry['q'], $label);
                    if ($prev !== null) {
                        $this->assertTrue(
                            $prev['q'] > $entry['q'] || ($prev['q'] === $entry['q'] && strcmp($prev['no'], $no) < 0),
                            "$label: sorted best first, then by card number"
                        );
                    }
                    $prev = $entry;
                    if ($type === self::LIVE) {
                        $colors = $this->liveColors($card);
                        sort($colors);
                        $have = $entry['colors'];
                        sort($have);
                        $this->assertSame($colors, $have, $label);
                    } else {
                        $this->assertSame(deckgenMemberBuildScore($card), $entry['q'], "$label: q is frozen from the build score");
                    }
                }
            }

            $this->assertGreaterThanOrEqual(15, count($group['vanilla_members']), $name);
            $this->assertGreaterThanOrEqual(3, count($group['vanilla_lives']), $name);
            $this->assertCount(count($group['vanilla_members']), array_unique(array_map('tcgDeckCopyIdentity', $group['vanilla_members'])), $name);
            foreach ($group['vanilla_members'] as $no) {
                $card = $this->card($no);
                $this->assertSame(self::MEMBER, $card['card_type'], $no);
                $this->assertSame($name, $card['group'], $no);
                $this->assertEmpty($card['abilities'] ?? [], "$no has abilities");
                $this->assertGreaterThanOrEqual(1, intval($card['cost'] ?? 0), $no);
                $this->assertFalse($this->hasPoint($no), $no);
                foreach ($card['blade_hearts'] ?? [] as $bh) {
                    $this->assertContains($bh, self::COLORS, "$no Blade Heart");
                }
                foreach ($card['hearts'] ?? [] as $h) {
                    $this->assertContains($h['color'], self::COLORS, "$no heart");
                }
            }
            foreach ($group['vanilla_lives'] as $no) {
                $card = $this->card($no);
                $this->assertSame(self::LIVE, $card['card_type'], $no);
                $this->assertSame($name, $card['group'], $no);
                $this->assertEmpty($card['abilities'] ?? [], "$no has abilities");
                $need = 0;
                foreach ($card['required_hearts'] ?? [] as $h) {
                    $need += intval($h['count'] ?? 1);
                }
                $this->assertGreaterThanOrEqual(4, $need, $no);
                $this->assertLessThanOrEqual(9, $need, $no);
            }
        }
    }

    public function testPoolLoadFailsForAMissingGeneration(): void {
        $this->expectException(\RuntimeException::class);
        tourPoolLoad(9);
    }

    // ── The Encore board: stored solution clears, passive play does not ──────────────────────

    /** Shape and fairness checks for one board, with the predictor only. */
    private function assertEncoreBoardHolds(array $enc, string $group, string $label): void {
        $vanillaMembers = self::$pool['groups'][$group]['vanilla_members'];
        $vanillaLives = self::$pool['groups'][$group]['vanilla_lives'];

        $this->assertSame(
            ['live', 'stage', 'hand', 'energy', 'yell_stack', 'banked', 'solution'],
            array_keys($enc),
            $label
        );
        $this->assertContains($enc['live'], $vanillaLives, $label);
        $this->assertSame(['left', 'right'], array_keys($enc['stage']), $label);
        $this->assertNotSame($enc['stage']['left'], $enc['stage']['right'], $label);
        $this->assertCount(4, $enc['hand'], $label);
        $this->assertCount(4, array_unique($enc['hand']), $label);
        $this->assertContains($enc['live'], $enc['hand'], $label);
        $this->assertContains($enc['solution']['card'], $enc['hand'], $label);
        $this->assertSame('center', $enc['solution']['slot'], $label);
        $this->assertCount(12, $enc['yell_stack'], $label);
        $this->assertCount(2, $enc['banked'], $label);
        foreach ($enc['banked'] as $no) {
            $this->assertContains($no, $vanillaLives, $label);
            $this->assertNotSame($enc['live'], $no, $label);
        }
        $members = array_merge(array_values($enc['stage']), array_diff($enc['hand'], [$enc['live']]), $enc['yell_stack']);
        $copies = [];
        foreach ($members as $no) {
            $this->assertContains($no, $vanillaMembers, "$label: $no");
            $id = tcgDeckCopyIdentity($no);
            $copies[$id] = ($copies[$id] ?? 0) + 1;
        }
        $this->assertLessThanOrEqual(4, max($copies), "$label: at most four copies of a card on the board");
        foreach ($enc['stage'] as $no) {
            $this->assertLessThanOrEqual(9, intval($this->card($no)['cost']), $label);
        }
        $solverCost = intval($this->card($enc['solution']['card'])['cost']);
        $this->assertGreaterThanOrEqual(2, $solverCost, $label);
        $this->assertLessThanOrEqual(8, $solverCost, $label);
        $this->assertSame($solverCost, $enc['energy'], "$label: Energy is exactly the solving Member's cost");

        $state = tourEncoreScratchState($enc, self::$cardMap);
        $this->assertNull($state['players']['p1']['stage']['center'], $label);
        $this->assertSame($enc['live'], tourEncoreGoalLive($state), $label);

        // The stored solution clears.
        $solution = ['play' => ['card' => $enc['solution']['card'], 'slot' => $enc['solution']['slot']], 'extras' => []];
        $out = tourEncoreLineOutcome($state, $solution);
        $this->assertTrue($out['legal'], $label);
        $this->assertSame($enc['energy'], $out['cost'], $label);
        $this->assertTrue($out['clears'], "$label: the stored solution must clear");
        $this->assertTrue(tourEncoreLineClears($state, $solution), $label);
        // ... and it clears on the hearts the player can see, without help from the hidden deck.
        $this->assertTrue(TOUR_ENCORE_SOLUTION_WITHOUT_YELL);
        $this->assertTrue($out['clears_on_stage'], "$label: the solution must not depend on the Yell");

        // Setting the Live without playing a Member never clears, with or without extra cards.
        $others = array_values(array_diff($enc['hand'], [$enc['live']]));
        foreach ([[], [$others[0]], [$others[1]], [$others[2]], [$others[0], $others[1]], [$others[1], $others[2]]] as $extras) {
            $passive = tourEncoreLineOutcome($state, ['play' => null, 'extras' => $extras]);
            $this->assertTrue($passive['legal'], $label);
            $this->assertFalse($passive['clears'], "$label: the passive line must not clear (" . count($extras) . ' extra)');
            $this->assertFalse($passive['clears_on_stage'], $label);
        }

        // Every line stays inside the twelve known cards, and the board is neither a gift nor a wall.
        $lines = tourEncoreEnumerateLines($state);
        $this->assertGreaterThanOrEqual(4, count($lines), $label);
        $clearing = 0;
        $sawSolution = false;
        foreach ($lines as $line) {
            $o = tourEncoreLineOutcome($state, $line);
            $this->assertTrue($o['legal'], $label . ' ' . json_encode($line));
            $this->assertTrue($o['deck_ok'], "$label: a line reaches past the stacked cards");
            $this->assertLessThanOrEqual(12, $o['draws'] + $o['yell'], $label);
            $this->assertSame($enc['live'], $line['live'], $label);
            if ($o['clears']) {
                $clearing++;
            }
            // Hearts on the Stage are never lost to the Yell: what looks certain is certain.
            $this->assertTrue($o['clears'] || !$o['clears_on_stage'], $label);
            if ($line['play'] !== null && $line['play']['card'] === $enc['solution']['card']
                && $line['play']['slot'] === 'center' && $line['extras'] === []) {
                $sawSolution = true;
                $this->assertTrue($o['clears'], $label);
                $this->assertFalse($line['play']['baton'], $label);
            }
        }
        $this->assertTrue($sawSolution, "$label: the solution is one of the enumerated lines");
        $this->assertGreaterThanOrEqual(1, $clearing, $label);
        $this->assertLessThanOrEqual(intdiv(count($lines), 2), $clearing, "$label: at most half of the lines clear");

        // The predictor never changes the state it is given.
        $this->assertSame(json_encode(tourEncoreScratchState($enc, self::$cardMap)), json_encode($state), $label);
    }

    public function testEncoreFallbackBoardsHold(): void {
        foreach (self::$pool['groups'] as $group => $data) {
            $this->assertEncoreBoardHolds($data['encore_fallback'], (string)$group, "fallback $group");
        }
    }

    public function testGeneratedEncoreBoardsHold(): void {
        $generated = 0;
        $fallbacks = 0;
        foreach ($this->codes() as $code) {
            $group = self::$pool['starters'][tourSeedDecode($code)['starter']]['group'];
            $plan = ['group' => $group];
            $enc = tourEncorePlan($code, self::$pool, $group, self::$cardMap);
            $info = null;
            $again = tourEncorePlan($code, self::$pool, $plan['group'], self::$cardMap, $info);
            $this->assertSame($enc, $again, "$code: the Encore board of a code is repeatable");
            $this->assertIsBool($info['fallback']);
            $this->assertLessThanOrEqual(TOUR_ENCORE_ATTEMPTS, $info['attempts']);
            if ($info['fallback']) {
                $fallbacks++;
                $this->assertSame(self::$pool['groups'][$plan['group']]['encore_fallback'], $enc, $code);
            } else {
                $generated++;
            }
            $this->assertEncoreBoardHolds($enc, $plan['group'], "encore $code");
        }
        // The stored fallback is a safety net, not the normal case.
        $this->assertGreaterThanOrEqual(56, $generated, "generated $generated, fallback $fallbacks");
    }

    public function testEncoreFallsBackWhenNoBoardCanBeGenerated(): void {
        $pool = self::$pool;
        $pool['groups']['Superstar']['vanilla_lives'] = [];
        $info = null;
        $enc = tourEncorePlan('1C15NM77', $pool, 'Superstar', self::$cardMap, $info);
        $this->assertTrue($info['fallback']);
        $this->assertSame(self::$pool['groups']['Superstar']['encore_fallback'], $enc);

        $this->expectException(\RuntimeException::class);
        tourEncorePlan('1C15NM77', self::$pool, 'No Such Group', self::$cardMap);
    }

    public function testPredictorRejectsLinesThatCannotBePlayed(): void {
        $enc = self::$pool['groups']['Nijigasaki']['encore_fallback'];
        $state = tourEncoreScratchState($enc, self::$cardMap);
        $solver = $enc['solution']['card'];

        $noEnergy = $state;
        $noEnergy['players']['p1']['energy_zone'] = [];
        $out = tourEncoreLineOutcome($noEnergy, ['play' => ['card' => $solver, 'slot' => 'center'], 'extras' => []]);
        $this->assertFalse($out['legal']);
        $this->assertSame('energy', $out['reason']);
        $this->assertFalse(tourEncoreLineClears($noEnergy, ['play' => ['card' => $solver, 'slot' => 'center'], 'extras' => []]));

        $this->assertSame('not_in_hand', tourEncoreLineOutcome($state, ['play' => ['card' => 'NOPE', 'slot' => 'center'], 'extras' => []])['reason']);
        $this->assertSame('slot', tourEncoreLineOutcome($state, ['play' => ['card' => $solver, 'slot' => 'top'], 'extras' => []])['reason']);
        $this->assertSame('not_member', tourEncoreLineOutcome($state, ['play' => ['card' => $enc['live'], 'slot' => 'center'], 'extras' => []])['reason']);
        $this->assertSame('extra_not_in_hand', tourEncoreLineOutcome($state, ['play' => ['card' => $solver, 'slot' => 'center'], 'extras' => [$solver]])['reason']);

        // A Member that entered this turn cannot be replaced (the engine's rule).
        $entered = $state;
        $entered['players']['p1']['stage']['left']['entered_turn'] = $entered['turn'];
        $this->assertSame('entered_this_turn', tourEncoreLineOutcome($entered, ['play' => ['card' => $solver, 'slot' => 'left'], 'extras' => []])['reason']);

        // No Live in hand: nothing to clear.
        $noLive = $state;
        $noLive['players']['p1']['hand'] = array_values(array_filter(
            $noLive['players']['p1']['hand'],
            static fn($c) => $c['card_no'] !== $enc['live']
        ));
        $this->assertSame('no_live', tourEncoreLineOutcome($noLive, ['play' => null, 'extras' => []])['reason']);

        // Past the end of the deck the predictor says so instead of guessing.
        $short = $state;
        $short['players']['p1']['main_deck'] = array_slice($short['players']['p1']['main_deck'], 0, 1);
        $this->assertFalse(tourEncoreLineOutcome($short, ['play' => ['card' => $solver, 'slot' => 'center'], 'extras' => []])['deck_ok']);
    }

    /**
     * The predictor against the rules engine itself: every line of several boards is played through
     * applyAction on a full room and must end the way tourEncoreLineClears says. (The room here has
     * no Tour fields, so the CPU's empty Live set is locked by hand and a miss simply moves to turn 4.)
     */
    public function testPredictorAgreesWithTheEngine(): void {
        $boards = [];
        foreach (self::$pool['groups'] as $group => $data) {
            $boards[] = [(string)$group, $data['starters'][0], $data['encore_fallback'], "fallback $group"];
        }
        foreach (TOUR_SEED_STARTERS as $i => $key) {
            $code = tourSeedEncode(1, $key, 424243 + $i * 1299709);
            $group = self::$pool['starters'][$key]['group'];
            $boards[] = [$group, $key, tourEncorePlan($code, self::$pool, $group, self::$cardMap), "encore $code"];
        }

        $lines = 0;
        $clears = 0;
        foreach ($boards as [$group, $starterKey, $enc, $label]) {
            $base = $this->encoreRoom($enc, $starterKey);
            foreach (tourEncoreEnumerateLines($base) as $line) {
                $predicted = tourEncoreLineClears($base, $line);
                $end = $this->playEncoreLine($base, $line);
                $won = ($end['status'] ?? '') === 'finished' && ($end['winner'] ?? '') === 'p1';
                $this->assertSame($predicted, $won, $label . ' ' . json_encode($line, JSON_UNESCAPED_UNICODE));
                if ($won) {
                    $this->assertSame('game', $end['end_reason'] ?? null, $label);
                    $this->assertCount(3, $end['players']['p1']['success_lives'], $label);
                    $clears++;
                } else {
                    $this->assertCount(2, $end['players']['p1']['success_lives'], $label);
                }
                $lines++;
            }
        }
        $this->assertGreaterThan(300, $lines);
        $this->assertGreaterThan(30, $clears);
    }

    /** A full room around an Encore board: real deck under the twelve stacked cards, CPU with a starter. */
    private function encoreRoom(array $enc, string $starterKey): array {
        $state = tourEncoreScratchState($enc, self::$cardMap);
        $starter = self::$pool['starters'][$starterKey];
        $filler = buildDeck(self::$cardsData['cards'], array_slice($starter['main'], 0, 40));
        $this->assertCount(40, $filler);
        $state['players']['p1']['main_deck'] = array_merge($state['players']['p1']['main_deck'], $filler);
        $state['players']['p1']['token'] = 'encore-p1';
        $state['players']['p2']['token'] = 'encore-p2';
        $state['players']['p2']['main_deck'] = buildDeck(self::$cardsData['cards'], $starter['main']);
        $state['players']['p2']['energy_deck'] = buildDeck(self::$cardsData['cards'], $starter['energy']);
        $state['cpu_solo'] = true;
        $state['cpu_difficulty'] = 'easy';
        // A plain room: with no Tour fields no Tour hook can take part in this comparison.
        unset($state['tour']);
        return $state;
    }

    private function instanceId(array $cards, string $cardNo): string {
        foreach ($cards as $card) {
            if (($card['card_no'] ?? '') === $cardNo) {
                return (string)$card['instance_id'];
            }
        }
        $this->fail("card $cardNo not found");
    }

    private function playEncoreLine(array $state, array $line): array {
        if ($line['play'] !== null) {
            $slot = $line['play']['slot'];
            $state = applyAction($state, 'p1', 'play_member', [
                'card_id' => $this->instanceId($state['players']['p1']['hand'], $line['play']['card']),
                'slot' => $slot,
                'baton_id' => $line['play']['baton'] ? $state['players']['p1']['stage'][$slot]['instance_id'] : null,
            ]);
        }
        $state = applyAction($state, 'p1', 'end_main', []);
        $this->assertSame('live_set', $state['phase']);
        if (empty($state['live_ready']['p2'])) {
            $state = applyAction($state, 'p2', 'end_live_set', []);
        }
        $ids = [$this->instanceId($state['players']['p1']['hand'], $line['live'])];
        foreach ($line['extras'] as $no) {
            $ids[] = $this->instanceId($state['players']['p1']['hand'], $no);
        }
        $state = applyAction($state, 'p1', 'set_live_cards', ['card_ids' => $ids]);
        $state = applyAction($state, 'p1', 'end_live_set', []);
        for ($i = 0; $i < 40; $i++) {
            $show = $state['live_show'] ?? null;
            if (($state['status'] ?? '') === 'finished' || intval($state['turn']) !== 3
                || !is_array($show) || ($show['stage'] ?? '') === 'done') {
                break;
            }
            $this->assertEmpty($state['pending_prompt'] ?? null, 'an ability-less board never opens a prompt');
            $state = applyAction($state, 'p1', 'live_show_ack', ['stage_seq' => $show['stage_seq']]);
        }
        return $state;
    }
}
