<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TourTestKit.php';

/**
 * Live Tour Stage Rules: a twist some matches carry that changes the match for both seats.
 */
final class TourStageRuleTest extends TestCase
{
    use TourTestKit;

    private static array $cardsData;
    private static array $cardMap;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
        self::$cardsData = \tcgLoadCardsData();
        self::$cardMap = \tourCardMap();
    }

    protected function tearDown(): void
    {
        putenv('TCG_TOUR_RULES=off');
    }

    /** A head-start match of a one-node map with $rule on it, built into a room. */
    private function room(string $rule, string $starter = 'muse', int $n = 5150, string $kind = 'head'): array
    {
        putenv('TCG_TOUR_RULES=' . $rule);
        $run = $this->tourDocAt($this->tourDoc($starter, $n, [self::tourLayer([$kind], ['stage' => [7, 4]])]), 0);
        putenv('TCG_TOUR_RULES=off');
        return [\tourBuildRoom($run, self::$cardsData)['state'], $run];
    }

    private function printed(array $card): array
    {
        return self::$cardMap[(string)$card['card_no']];
    }

    public function testThePlanPutsRulesOnSomeMatchesAndNothingElseMoves(): void
    {
        $pool = \tourPoolLoad(1);
        $seen = [];
        $plainMatches = 0;
        $ruled = 0;
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            for ($i = 0; $i < 6; $i++) {
                $code = \tourSeedEncode(1, $starter, 300 + $s * 17 + $i);
                foreach ([0, 1, 2] as $map) {
                    putenv('TCG_TOUR_RULES');
                    $with = \tourPlanBuild($code, $pool, self::$cardsData, null, $map);
                    $this->assertSame($with, \tourPlanBuild($code, $pool, self::$cardsData, null, $map), 'same code, same rules');
                    putenv('TCG_TOUR_RULES=off');
                    $without = \tourPlanBuild($code, $pool, self::$cardsData, null, $map);
                    foreach ($with['layers'] as $li => $nodes) {
                        foreach ($nodes as $lane => $node) {
                            $rule = $node['rule'] ?? null;
                            $bare = $node;
                            unset($bare['rule']);
                            $this->assertSame($without['layers'][$li][$lane], $bare, "$code map $map node $li-$lane: only the rule is new");
                            $kind = $node['kind'];
                            if ($kind === 'boss') {
                                $this->assertSame($map > 0, $rule !== null, "$code map $map headliner");
                            } elseif (in_array($kind, ['sprint', 'head', 'elite'], true)) {
                                $plainMatches++;
                                $ruled += $rule !== null ? 1 : 0;
                            } else {
                                $this->assertNull($rule, "$code a $kind stop carries no rule");
                            }
                            if ($rule !== null) {
                                $this->assertArrayHasKey($rule, TOUR_STAGE_RULES);
                                $seen[$rule] = true;
                            }
                        }
                    }
                }
            }
        }
        $share = $ruled / max(1, $plainMatches);
        $this->assertGreaterThan(0.24, $share, 'about a third of ordinary matches carry a rule');
        $this->assertLessThan(0.44, $share);
        $this->assertCount(count(TOUR_STAGE_RULES), $seen, 'every rule turns up');

        // The switch: a rule id forces it, anything else plans none.
        putenv('TCG_TOUR_RULES=nonsense');
        $this->assertNull(\tourStageRulePick('X', '1.0', 'head', 1));
        putenv('TCG_TOUR_RULES=fan_rush');
        $this->assertSame('fan_rush', \tourStageRulePick('X', '1.0', 'boss', 0));
        $this->assertNull(\tourStageRulePick('X', '1.0', 'encore', 0));
    }

    public function testFullChargeAndFullHandsChangeBothOpenings(): void
    {
        [$plain] = $this->room('off');
        $this->assertArrayNotHasKey('rule', $plain['tour']);
        [$state] = $this->room('full_charge');
        $this->assertSame(['id' => 'full_charge', 'energy' => 3], $state['tour']['rule']);
        foreach (['p1', 'p2'] as $pid) {
            $this->assertCount(count($plain['players'][$pid]['energy_zone']) + 3, $state['players'][$pid]['energy_zone'], $pid);
            $this->assertCount(count($plain['players'][$pid]['energy_deck']) - 3, $state['players'][$pid]['energy_deck'], $pid);
            foreach ($state['players'][$pid]['energy_zone'] as $e) {
                $this->assertTrue($e['active']);
            }
            $this->assertCount(count($plain['players'][$pid]['hand']), $state['players'][$pid]['hand']);
        }
        [$state] = $this->room('full_hands');
        foreach (['p1', 'p2'] as $pid) {
            $this->assertCount(count($plain['players'][$pid]['hand']) + 2, $state['players'][$pid]['hand'], $pid);
            $this->assertCount(count($plain['players'][$pid]['main_deck']) - 2, $state['players'][$pid]['main_deck'], $pid);
            $this->assertCount(count($plain['players'][$pid]['energy_zone']), $state['players'][$pid]['energy_zone']);
        }
    }

    public function testBigStageDiscountsOnlyTheBigMembersOfBothDecks(): void
    {
        $big = 0;
        foreach (['muse', 'liella', 'hasunosora'] as $starter) {
            [$state] = $this->room('big_stage', $starter, 5200);
            foreach (['p1', 'p2'] as $pid) {
                foreach (array_merge($state['players'][$pid]['main_deck'], $state['players'][$pid]['hand']) as $card) {
                    $printed = $this->printed($card);
                    if (!\tourCardIsMember($printed)) {
                        $this->assertArrayNotHasKey('tour_big', $card);
                        continue;
                    }
                    $cost = intval($printed['cost']);
                    if ($cost >= 10) {
                        $big++;
                        $this->assertSame($cost - 2, $card['cost'], $card['card_no']);
                        $this->assertContains(['type' => 'discount', 'value' => 2, 'color' => '', 'rule' => 'tour_big'], $card['tour_mods']);
                    } elseif ($pid === 'p2') {
                        // (the player's own cards can carry run upgrades; the opponent's are plain)
                        $this->assertSame($cost, $card['cost'], $card['card_no']);
                    }
                }
            }
        }
        $this->assertGreaterThan(10, $big, 'the decks hold big Members');
    }

    public function testOpeningSaleLowersCostsThenGivesThemBackOnTurnThree(): void
    {
        [$state] = $this->room('opening_sale');
        $this->assertSame(['id' => 'opening_sale', 'sale_by' => 2, 'sale_until' => 2], $state['tour']['rule']);
        $onSale = 0;
        foreach (['p1', 'p2'] as $pid) {
            foreach (array_merge($state['players'][$pid]['main_deck'], $state['players'][$pid]['hand']) as $card) {
                $printed = $this->printed($card);
                if (!\tourCardIsMember($printed)) {
                    continue;
                }
                $cost = intval($printed['cost']);
                $want = $cost - min(2, max(0, $cost - 1));
                $this->assertSame($want, $card['cost'], "$pid " . $card['card_no']);
                $this->assertGreaterThanOrEqual(min(1, $cost), $card['cost'], 'never free because of the sale');
                $onSale += $want < $cost ? 1 : 0;
            }
        }
        $this->assertGreaterThan(60, $onSale);

        // A discounted Member that reached the Stage and one in the Waiting Room get their cost back too.
        $p = &$state['players']['p1'];
        foreach ($p['hand'] as $i => $card) {
            if (isset($card['tour_sale'])) {
                $p['stage']['left'] = $card;
                array_splice($p['hand'], $i, 1);
                break;
            }
        }
        foreach ($p['main_deck'] as $i => $card) {
            if (isset($card['tour_sale'])) {
                $p['waiting_room'][] = $card;
                array_splice($p['main_deck'], $i, 1);
                break;
            }
        }
        unset($p);

        $state['turn'] = 2;
        $same = \tourStageRuleOnTurn($state);
        $this->assertSame($state, $same, 'turn 2 is still on sale');

        $state['turn'] = 3;
        $logBefore = count($state['log']);
        $after = \tourStageRuleOnTurn($state);
        $this->assertCount($logBefore + 1, $after['log']);
        $this->assertTrue($after['tour']['rule']['sale_over']);
        $checked = 0;
        foreach (['p1', 'p2'] as $pid) {
            $pl = $after['players'][$pid];
            $all = array_merge($pl['main_deck'], $pl['hand'], $pl['waiting_room'], array_values(array_filter($pl['stage'], 'is_array')));
            foreach ($all as $card) {
                $printed = $this->printed($card);
                if (!\tourCardIsMember($printed)) {
                    continue;
                }
                $this->assertArrayNotHasKey('tour_sale', $card);
                if ($pid === 'p2') {
                    $this->assertSame(intval($printed['cost']), $card['cost'], $card['card_no']);
                    $this->assertArrayNotHasKey('tour_mods', $card);
                    $checked++;
                }
                foreach ($card['tour_mods'] ?? [] as $m) {
                    $this->assertNotSame('tour_sale', $m['rule'] ?? '');
                }
            }
        }
        $this->assertGreaterThan(40, $checked);
        $this->assertSame($after, \tourStageRuleOnTurn($after), 'it ends once');
    }

    public function testDoubleTimeFanRushAndLoudCrowdInTheEngine(): void
    {
        // Double Time: two Energy a step, never past the storage limit.
        [$state] = $this->room('double_time');
        foreach (['p1', 'p2'] as $pid) {
            $before = count($state['players'][$pid]['energy_zone']);
            $next = \doEnergyPhase($state, $pid);
            $this->assertCount($before + 2, $next['players'][$pid]['energy_zone'], $pid);
            $this->assertStringContainsString('placed 2 Energy in storage', (string)end($next['log'])['msg']);
        }
        $p = &$state['players']['p1'];
        while (count($p['energy_zone']) < ENERGY_ZONE_MAX - 1) {
            $p['energy_zone'][] = array_pop($p['energy_deck']);
        }
        unset($p);
        $next = \doEnergyPhase($state, 'p1');
        $this->assertCount(ENERGY_ZONE_MAX, $next['players']['p1']['energy_zone']);
        $this->assertStringContainsString('placed 1 Energy in storage', (string)end($next['log'])['msg']);

        // Fan Rush: two cards a draw step.
        [$state] = $this->room('fan_rush');
        foreach (['p1', 'p2'] as $pid) {
            $before = count($state['players'][$pid]['hand']);
            $deck = count($state['players'][$pid]['main_deck']);
            $next = \doDrawPhase($state, $pid);
            $this->assertCount($before + 2, $next['players'][$pid]['hand'], $pid);
            $this->assertCount($deck - 2, $next['players'][$pid]['main_deck'], $pid);
        }

        // Loud Crowd: two more Yell cards for either seat that has Blades; none without Blades.
        [$plain] = $this->room('off');
        [$state] = $this->room('loud_crowd');
        foreach (['p2', 'p1'] as $pid) {
            foreach ([$plain, $state] as $k => $st) {
                foreach ($st['players'][$pid]['hand'] as $card) {
                    if (isMemberCard($card) && intval($card['blade'] ?? 0) > 0) {
                        $card['active'] = true;
                        $st['players'][$pid]['stage']['center'] = $card;
                        break;
                    }
                }
                $counts[$k] = \computeYellRevealCount($st, $pid);
            }
            $this->assertGreaterThan(0, $counts[0], $pid);
            $this->assertSame($counts[0] + 2, $counts[1], "$pid Yell");
        }
        $empty = $state;
        foreach (['p1', 'p2'] as $pid) {
            $empty['players'][$pid]['stage'] = ['left' => null, 'center' => null, 'right' => null];
            $this->assertSame(0, \computeYellRevealCount($empty, $pid), 'no Blades, no Yell');
        }

        // A room without a rule is the ordinary game.
        $before = count($plain['players']['p1']['energy_zone']);
        $this->assertCount($before + 1, \doEnergyPhase($plain, 'p1')['players']['p1']['energy_zone']);
        $hand = count($plain['players']['p1']['hand']);
        $this->assertCount($hand + 1, \doDrawPhase($plain, 'p1')['players']['p1']['hand']);
        $this->assertSame(1, \tourRuleEnergyPerTurn(['tour' => []]));
        $this->assertSame(0, \tourRuleYellBonus([]));
    }

    public function testTheRunViewShowsTheRuleOnTheMapAndTheStop(): void
    {
        putenv('TCG_TOUR_RULES=loud_crowd');
        $run = $this->tourDocAt($this->tourDoc('sunshine', 5300, [self::tourLayer(['head']), self::tourLayer(['boss'])]), 0);
        putenv('TCG_TOUR_RULES=off');
        $view = \tourRunView($run);
        $want = ['id' => 'loud_crowd', 'yell' => 2];
        $this->assertSame($want, $view['stops'][0]['rule']);
        $this->assertSame($want, $view['map']['layers'][0][0]['rule']);

        $plain = \tourRunView($this->tourDocAt($this->tourDoc('sunshine', 5300, [self::tourLayer(['head']), self::tourLayer(['boss'])]), 0));
        $this->assertArrayNotHasKey('rule', $plain['stops'][0]);
        $this->assertArrayNotHasKey('rule', $plain['map']['layers'][0][0]);
    }

    /** The real end-of-round step, with nobody having cleared a Live. */
    private function endRound(array $state): array
    {
        return \completeLiveRoundTurnAdvance($state, ['kind' => 'empty', 'attempting' => [], 'success_placed_by' => []]);
    }

    public function testTheSaleEndsThroughTheRealTurnAdvanceAndTurnsKeepTheirRule(): void
    {
        [$state] = $this->room('opening_sale');
        $state['phase'] = 'live_result';
        $state['active_player'] = $state['first_player'] ?? 'p1';
        $costs = static function (array $st): int {
            $n = 0;
            foreach (['p1', 'p2'] as $pid) {
                foreach (array_merge($st['players'][$pid]['main_deck'], $st['players'][$pid]['hand']) as $c) {
                    $n += isset($c['tour_sale']) ? 1 : 0;
                }
            }
            return $n;
        };
        $this->assertSame(1, intval($state['turn']));
        $this->assertGreaterThan(60, $costs($state));
        $t2 = $this->endRound($state);
        $this->assertSame(2, $t2['turn']);
        $this->assertGreaterThan(60, $costs($t2), 'turn 2 is still on sale');
        $this->assertArrayNotHasKey('sale_over', $t2['tour']['rule']);
        $t3 = $this->endRound($t2);
        $this->assertSame(3, $t3['turn']);
        $this->assertSame(0, $costs($t3), 'turn 3: every Member is back to its cost');
        $this->assertTrue($t3['tour']['rule']['sale_over']);
        $msgs = array_column($t3['log'], 'msg');
        $sale = array_search('Stage Rule: the opening sale is over. Members cost their usual amount again.', $msgs, true);
        $turn = array_search('=== Turn 3 begins ===', $msgs, true);
        $this->assertNotFalse($sale);
        $this->assertNotFalse($turn);
        $this->assertLessThan($turn, $sale, 'said before the turn starts');
        $this->assertSame(1, count(array_keys($msgs, $msgs[$sale], true)));
        $t4 = $this->endRound($t3);
        $this->assertSame(1, count(array_keys(array_column($t4['log'], 'msg'), $msgs[$sale], true)), 'said once');

        // The turn start of a Double Time / Fan Rush room places and draws by the rule (first player's turn start).
        foreach (['double_time' => [2, 1], 'fan_rush' => [1, 2], 'off' => [1, 1]] as $rule => [$energy, $cards]) {
            [$st] = $this->room($rule);
            $st['phase'] = 'live_result';
            $first = $st['first_player'] ?? 'p1';
            $e0 = count($st['players'][$first]['energy_zone']);
            $h0 = count($st['players'][$first]['hand']);
            $next = $this->endRound($st);
            $who = $next['active_player'];
            $this->assertSame($first, $who);
            $this->assertCount($e0 + $energy, $next['players'][$who]['energy_zone'], "$rule Energy at turn start");
            $this->assertCount($h0 + $cards, $next['players'][$who]['hand'], "$rule cards at turn start");
        }
    }

    public function testRulesAtTheEdges(): void
    {
        // Double Time with one Energy card left in the Energy deck places just that one.
        [$state] = $this->room('double_time');
        $state['players']['p1']['energy_deck'] = array_slice($state['players']['p1']['energy_deck'], 0, 1);
        $before = count($state['players']['p1']['energy_zone']);
        $next = \doEnergyPhase($state, 'p1');
        $this->assertCount($before + 1, $next['players']['p1']['energy_zone']);
        $this->assertSame([], $next['players']['p1']['energy_deck']);
        $this->assertStringContainsString('placed 1 Energy', (string)end($next['log'])['msg']);
        $again = \doEnergyPhase($next, 'p1');
        $this->assertCount($before + 1, $again['players']['p1']['energy_zone'], 'an empty Energy deck places nothing');
        // A full storage stays full.
        $full = $state;
        while (count($full['players']['p2']['energy_zone']) < ENERGY_ZONE_MAX) {
            $full['players']['p2']['energy_zone'][] = array_pop($full['players']['p2']['energy_deck']);
        }
        $this->assertCount(ENERGY_ZONE_MAX, \doEnergyPhase($full, 'p2')['players']['p2']['energy_zone']);

        // Fan Rush with one card left: the second card comes from the refreshed Waiting Room, and no card is lost.
        [$state] = $this->room('fan_rush');
        $p = &$state['players']['p1'];
        $p['waiting_room'] = array_splice($p['main_deck'], 1);
        $total = count($p['hand']) + count($p['main_deck']) + count($p['waiting_room']);
        $hand = count($p['hand']);
        unset($p);
        $next = \doDrawPhase($state, 'p1');
        $np = $next['players']['p1'];
        $this->assertCount($hand + 2, $np['hand']);
        $this->assertSame($total, count($np['hand']) + count($np['main_deck']) + count($np['waiting_room']));
        $ids = array_column(array_merge($np['hand'], $np['main_deck'], $np['waiting_room']), 'instance_id');
        $this->assertSame(count($ids), count(array_unique($ids)));
        // Nothing left anywhere: it draws what there is and does not fail.
        $dry = $state;
        $dry['players']['p1']['main_deck'] = [];
        $dry['players']['p1']['waiting_room'] = [];
        $this->assertCount($hand, \doDrawPhase($dry, 'p1')['players']['p1']['hand']);

        // A discount never takes a Member below 1, is applied once, and leaves the card's other changes alone.
        $member = null;
        foreach ($state['players']['p2']['main_deck'] as $c) {
            if (isMemberCard($c) && intval($c['cost']) >= 4) {
                $member = $c;
                break;
            }
        }
        $this->assertNotNull($member);
        $card = $member;
        $card['tour_mods'] = [['type' => 'blade', 'value' => 1, 'color' => '']];
        $this->assertSame(2, \tourRuleDiscountCard($card, 2, 'tour_sale'));
        $this->assertSame(0, \tourRuleDiscountCard($card, 2, 'tour_sale'), 'once');
        $this->assertSame(intval($member['cost']) - 2, $card['cost']);
        $wrap = ['players' => ['p1' => ['hand' => [$card], 'stage' => ['left' => $card, 'center' => null, 'right' => null]]]];
        \tourRuleEndSaleIn($wrap);
        foreach ([$wrap['players']['p1']['hand'][0], $wrap['players']['p1']['stage']['left']] as $back) {
            $this->assertSame(intval($member['cost']), $back['cost']);
            $this->assertSame([['type' => 'blade', 'value' => 1, 'color' => '']], $back['tour_mods']);
            $this->assertArrayNotHasKey('tour_sale', $back);
        }
        $cheap = $member;
        $cheap['cost'] = 2;
        $this->assertSame(1, \tourRuleDiscountCard($cheap, 2, 'tour_sale'));
        $this->assertSame(1, $cheap['cost']);
        $one = $member;
        $one['cost'] = 1;
        $this->assertSame(0, \tourRuleDiscountCard($one, 2, 'tour_sale'));
        $this->assertArrayNotHasKey('tour_mods', $one);
        $live = ['card_type' => 'ライブ', 'cost' => 5, 'instance_id' => 'x'];
        $this->assertSame(0, \tourRuleDiscountCard($live, 2, 'tour_sale'), 'Members only');

        // The Encore never carries a rule, even with the switch forcing one; neither does a rule id nobody knows.
        putenv('TCG_TOUR_RULES=fan_rush');
        $run = $this->tourDocAt($this->tourDoc('muse', 5400, self::tourEncoreLayers()), 1);
        putenv('TCG_TOUR_RULES=off');
        $this->assertSame('encore', $run['plan']['stops'][1]['kind']);
        $this->assertArrayNotHasKey('rule', $run['plan']['stops'][1]);
        $enc = \tourBuildRoom($run, self::$cardsData)['state'];
        $this->assertArrayNotHasKey('rule', $enc['tour']);
        $this->assertSame(1, \tourRuleDrawPerTurn($enc));
        [$plain] = $this->room('off');
        $this->assertSame($plain, \tourStageRuleRoomSetup($plain, 'no_such_rule'));
        $this->assertSame($plain, \tourStageRuleRoomSetup($plain, null));

        // Matches outside Live Tour are untouched.
        $bare = ['turn' => 3, 'players' => ['p1' => [], 'p2' => []], 'log' => []];
        $this->assertSame($bare, \tourStageRuleOnTurn($bare));
        $this->assertSame(1, \tourRuleEnergyPerTurn($bare));
        $this->assertSame(1, \tourRuleDrawPerTurn($bare));
        $this->assertSame(0, \tourRuleYellBonus($bare));
    }

    public function testEveryStarterBuildsARoomUnderEveryRule(): void
    {
        foreach (TOUR_SEED_STARTERS as $starter) {
            foreach (array_keys(TOUR_STAGE_RULES) as $rule) {
                foreach (['head', 'boss'] as $kind) {
                    [$state] = $this->room($rule, $starter, 5500, $kind);
                    $this->assertSame($rule, $state['tour']['rule']['id'], "$starter $rule $kind");
                    foreach (['p1', 'p2'] as $pid) {
                        $p = $state['players'][$pid];
                        $ids = array_column(array_merge($p['main_deck'], $p['hand'], $p['success_lives'], array_values(array_filter($p['stage'], 'is_array'))), 'instance_id');
                        $this->assertSame(count($ids), count(array_unique($ids)), "$starter $rule $kind $pid: no card twice");
                        $this->assertCount(60, $ids, "$starter $rule $kind $pid: all 60 cards are in the match");
                        $this->assertLessThanOrEqual(ENERGY_ZONE_MAX, count($p['energy_zone']));
                        $this->assertCount(12, array_merge($p['energy_zone'], $p['energy_deck']), "$starter $rule $kind $pid: 12 Energy");
                        foreach (array_merge($p['main_deck'], $p['hand']) as $c) {
                            if (isMemberCard($c)) {
                                $this->assertGreaterThanOrEqual(min(1, intval($this->printed($c)['cost'])), intval($c['cost']));
                            }
                        }
                    }
                }
            }
        }
    }
}
