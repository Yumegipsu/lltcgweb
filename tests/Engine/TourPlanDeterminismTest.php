<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour plans: one code always gives the same run (opponents, first player, draft offers,
 * boss board, Encore board), built only from the frozen pool file and never from global random
 * calls. Also guards the pool file itself and the Encore boards it can produce.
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

    /** @return array<int,string> 56 codes: every starter with 8 different numbers. */
    private function codes(): array {
        $out = [];
        foreach (TOUR_SEED_STARTERS as $s => $key) {
            for ($i = 0; $i < 8; $i++) {
                $out[] = tourSeedEncode(1, $key, ($s * 1000003 + $i * 7654321 + 17) % (TOUR_SEED_N_MAX + 1));
            }
        }
        return $out;
    }

    private function plan(string $code): array {
        return tourPlanBuild($code, self::$pool, self::$cardsData);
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

    public function testPlanShapeForManyCodes(): void {
        $codes = $this->codes();
        $this->assertGreaterThanOrEqual(50, count($codes));
        $firsts = ['p1' => 0, 'p2' => 0];
        foreach ($codes as $code) {
            $plan = $this->plan($code);
            $starter = self::$pool['starters'][$plan['starter']];
            $this->assertSame(tourSeedDecode($code)['starter'], $plan['starter'], $code);
            $this->assertSame($starter['group'], $plan['group'], $code);
            $this->assertCount(60, $plan['deck']['main'], $code);
            $this->assertCount(12, $plan['deck']['energy'], $code);

            $stops = $plan['stops'];
            $this->assertCount(5, $stops, $code);
            $this->assertSame(['sprint', 'sprint', 'encore', 'head', 'boss'], array_column($stops, 'kind'), $code);
            $this->assertSame(['street', 'livehouse', 'encore', 'arena', 'dome'], array_column($stops, 'venue'), $code);
            $this->assertSame(['easy', 'normal', 'easy', 'normal', 'hard'], array_column($stops, 'cpu_difficulty'), $code);
            $this->assertSame([0, 1, 2, 3, 4], array_column($stops, 'index'), $code);
            $this->assertSame(['p1' => 2, 'p2' => 2], $stops[0]['head'], $code);
            $this->assertSame(['p1' => 2, 'p2' => 2], $stops[1]['head'], $code);
            $this->assertSame(['p1' => 1, 'p2' => 1], $stops[3]['head'], $code);
            $this->assertSame(['p1' => 0, 'p2' => 1], $stops[4]['head'], $code);

            $prevGroup = null;
            foreach ($stops as $i => $stop) {
                $label = "$code stop $i";
                $this->assertContains($stop['first'], ['p1', 'p2'], $label);
                $opp = $stop['opp'];
                $oppStarter = self::$pool['starters'][$opp['starter']] ?? null;
                $this->assertIsArray($oppStarter, $label);
                $this->assertSame($oppStarter['group'], $opp['group'], $label);
                $this->assertSame($oppStarter['label'], $opp['deck_label'], $label);
                $this->assertNotSame($plan['group'], $opp['group'], "$label: opponent is from another group");
                $this->assertCount(60, $opp['main'], $label);
                $this->assertSame($oppStarter['energy'], $opp['energy'], $label);

                // Every opponent list is a legal deck.
                $check = tcgValidateDeckLists($opp['main'], $opp['energy'], self::$cardMap, null);
                $this->assertTrue($check['valid'], $label . ': ' . implode('; ', $check['errors']));

                // Exactly the planned number of the starter's weakest cards were replaced, same type.
                $want = [0, 3, 0, 6, 10][$i];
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

                // Cards to watch: up to three, all in the list.
                $this->assertNotEmpty($opp['aces'], $label);
                $this->assertLessThanOrEqual(3, count($opp['aces']), $label);
                foreach ($opp['aces'] as $ace) {
                    $this->assertContains($ace, $opp['main'], "$label: ace $ace");
                }
                if ($want >= 3) {
                    foreach ($opp['aces'] as $ace) {
                        $this->assertNotContains($ace, $oppStarter['main'], "$label: aces are the upgrade cards");
                    }
                } else {
                    $this->assertSame($oppStarter['aces'], $opp['aces'], $label);
                }

                if ($stop['kind'] === 'encore') {
                    $this->assertSame('p2', $stop['first'], $label);
                    $this->assertSame($stops[1]['opp']['starter'], $opp['starter'], "$label: Encore reuses stop 1's starter");
                    $this->assertArrayHasKey('encore', $stop, $label);
                } else {
                    $this->assertNotSame($prevGroup, $opp['group'], "$label: group differs from the previous match stop");
                    $prevGroup = $opp['group'];
                    $firsts[$stop['first']]++;
                    $this->assertArrayNotHasKey('encore', $stop, $label);
                }
                $this->assertSame($i < 4, isset($stop['offer']), $label);
                $this->assertSame($i === 4, isset($stop['boss']), $label);
            }

            // The boss's Stage Member: a Member of the boss list costing at most 9, the dearest such.
            $boss = $stops[4];
            $stageCard = $boss['boss']['stage_card'];
            $this->assertSame(1, $boss['boss']['extra_energy'], $code);
            $this->assertContains($stageCard, $boss['opp']['main'], $code);
            $this->assertSame(self::MEMBER, $this->card($stageCard)['card_type'], $code);
            $cost = intval($this->card($stageCard)['cost']);
            $this->assertLessThanOrEqual(9, $cost, $code);
            foreach ($boss['opp']['main'] as $no) {
                $c = $this->card($no);
                if ($c['card_type'] === self::MEMBER && intval($c['cost']) <= 9) {
                    $this->assertLessThanOrEqual($cost, intval($c['cost']), "$code: $no costs more than the chosen Stage Member");
                }
            }
        }
        // Who goes first is a coin per stop: over 224 match stops both sides must come up often.
        $this->assertGreaterThan(60, $firsts['p1']);
        $this->assertGreaterThan(60, $firsts['p2']);
    }

    public function testDraftOffersForManyCodes(): void {
        foreach ($this->codes() as $code) {
            $plan = $this->plan($code);
            $starter = self::$pool['starters'][$plan['starter']];
            $group = self::$pool['groups'][$plan['group']];
            $rank = ['M' => array_flip(array_column($group['members'], 'no')), 'L' => array_flip(array_column($group['lives'], 'no'))];
            $size = ['M' => count($group['members']), 'L' => count($group['lives'])];
            $identities = [];
            $all = [];
            foreach ([0, 1, 2, 3] as $d) {
                $offer = $plan['stops'][$d]['offer'];
                $this->assertCount(3, $offer, "$code offer $d");
                $shape = $d % 2 === 0 ? ['M', 'M', 'M'] : ['M', 'M', 'L'];
                [$lo, $hi] = [[0.30, 0.70], [0.20, 0.55], [0.10, 0.40], [0.00, 0.25]][$d];
                foreach ($offer as $slot => $no) {
                    $label = "$code offer $d slot $slot ($no)";
                    $card = $this->card($no);
                    $type = $shape[$slot];
                    $this->assertSame($type === 'L' ? self::LIVE : self::MEMBER, $card['card_type'], $label);
                    $this->assertNotSame(self::ENERGY, $card['card_type'], $label);
                    $this->assertNotContains((string)($card['rarity'] ?? ''), ['SD', 'SD2'], $label);
                    $this->assertFalse($this->hasPoint($no), "$label carries deck points");
                    $this->assertTrue(isset($rank[$type][$no]), "$label is in the group's pool");
                    $this->assertTrue(deckgenCardMatchesGroupFilter($card, $plan['group']), $label);
                    $this->assertLessThan(4, tcgCountCopiesByIdentity($starter['main'], $no), $label);
                    if ($type === 'L') {
                        $this->assertSame([], array_values(array_diff($this->liveColors($card), $starter['member_colors'])),
                            "$label needs a colour the starter's Members do not have");
                    } else {
                        // Members always come from the rising rank band (their bands are never empty).
                        $share = $rank[$type][$no] / $size[$type];
                        $this->assertGreaterThanOrEqual(floor($lo * $size[$type]) / $size[$type], $share, $label);
                        $this->assertLessThan($hi + 1 / $size[$type], $share, $label);
                    }
                    $identities[tcgDeckCopyIdentity($no)] = true;
                    $all[] = $no;
                }
            }
            $this->assertCount(12, $all, $code);
            $this->assertCount(12, $identities, "$code: twelve offers, twelve different cards");

            // Whatever is picked, the deck stays legal: put each offer over the weakest card of its type.
            foreach ([0, 1, 2, 3] as $d) {
                foreach ($plan['stops'][$d]['offer'] as $no) {
                    $main = $starter['main'];
                    $isLive = $this->card($no)['card_type'] === self::LIVE;
                    $main[$isLive ? $starter['weak_lives'][0] : $starter['weak_members'][0]] = $no;
                    $check = tcgValidateDeckLists($main, $starter['energy'], self::$cardMap, null);
                    $this->assertTrue($check['valid'], "$code $no: " . implode('; ', $check['errors']));
                }
            }
        }
    }

    // ── 8. Different codes differ ────────────────────────────────────────────────────────────

    public function testDifferentNumberChangesTheRun(): void {
        foreach (TOUR_SEED_STARTERS as $key) {
            $base = $this->plan(tourSeedEncode(1, $key, 1234567));
            foreach ([1234568, 1, 99999999] as $n) {
                $other = $this->plan(tourSeedEncode(1, $key, $n));
                $this->assertSame($base['starter'], $other['starter']);
                $this->assertSame($base['deck'], $other['deck'], 'the starting deck depends on the deck index only');
                $sig = static fn(array $p): string => json_encode([
                    array_column($p['stops'], 'offer'),
                    array_map(static fn($s) => [$s['opp']['starter'], $s['opp']['main']], $p['stops']),
                ]);
                $this->assertNotSame($sig($base), $sig($other), "$key: N 1234567 vs $n");
            }
        }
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
            $plan = $this->plan($code);
            $enc = $plan['stops'][2]['encore'];
            $info = null;
            $again = tourEncorePlan($code, self::$pool, $plan['group'], self::$cardMap, $info);
            $this->assertSame($enc, $again, "$code: the Encore is part of the plan and repeatable");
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
        $this->assertGreaterThanOrEqual(50, $generated, "generated $generated, fallback $fallbacks");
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
            $plan = $this->plan($code);
            $boards[] = [$plan['group'], $key, $plan['stops'][2]['encore'], "encore $code"];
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
