<?php

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: relics, curses, the unit bonus of a deck and the Spotlight levels chosen before a run.
 */
final class TourRelicsTest extends TestCase
{
    use TourTestKit;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
    }

    protected function setUp(): void
    {
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    /** A guest run standing on the first node of a map of single-node layers: [credentials, stored run]. */
    private function runOn(array $kinds, ?callable $patch = null, array $body = []): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        return $this->tourNewOnMap($body + ['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], $layers, $patch);
    }

    private function room(array $run): array
    {
        return \tourBuildRoom($run, \tcgLoadCardsData())['state']['players'];
    }

    public function testSpotlightLevelsShapeANewRun(): void
    {
        $seed = \tourSeedEncode(1, 'muse', 21);
        [$plainCred, $plain] = $this->tourNew(['seed' => $seed, 'name' => 'Guest']);
        $this->tourFreshIp();
        [$cred, $resp] = $this->tourNew(['seed' => $seed, 'name' => 'Guest', 'spotlight' => ['low_stamina', 'no_reroll', 'bogus', 'cpu_up', 'cpu_up', 7]]);
        $view = $resp['run'];
        $this->assertSame(['levels' => ['cpu_up', 'low_stamina', 'no_reroll'], 'pct' => 45], $view['spotlight']);
        $this->assertSame(['levels' => [], 'pct' => 0], $plain['run']['spotlight']);
        $this->assertSame([2, 2, 0], [$view['stamina'], $view['stamina_max'], $view['mod_rerolls']]);
        $this->assertSame([3, 3, TOUR_MOD_REROLLS], [$plain['run']['stamina'], $plain['run']['stamina_max'], $plain['run']['mod_rerolls']]);
        $this->assertSame($plain['run']['seed'], $view['seed'], 'the levels are not part of the code');

        // Every opponent of every map plays one level higher; nothing else of the maps moves.
        $a = $this->tourRun($plainCred);
        $b = $this->tourRun($cred);
        $seen = 0;
        foreach (array_merge([$a['plan']['layers']], $a['later']) as $m => $layers) {
            $other = array_merge([$b['plan']['layers']], $b['later'])[$m];
            foreach ($layers as $i => $nodes) {
                foreach ($nodes as $lane => $node) {
                    $up = $other[$i][$lane];
                    if (isset($node['cpu_difficulty'])) {
                        $seen++;
                        $this->assertSame(TOUR_PLAN_MAP_CPU[$node['cpu_difficulty']], $up['cpu_difficulty']);
                        unset($node['cpu_difficulty'], $up['cpu_difficulty']);
                    }
                    $this->assertSame($node, $up);
                }
            }
        }
        $this->assertGreaterThan(5, $seen);

        // What a match is shown to pay is what it pays.
        $base = $plain['run']['stops'][0]['pay']['medals'];
        $this->assertGreaterThan(0, $base);
        $this->assertSame((int)round($base * 1.45), $view['stops'][0]['pay']['medals']);
    }

    public function testPricesAndMedalsFollowRelicsCursesAndSpotlight(): void
    {
        $run = ['leg' => 1, 'relics' => [], 'curses' => [], 'spotlight' => []];
        $this->assertSame([40, 0, 20], [\tourRunPrice($run, 40), \tourRunPrice($run, 0), \tourRunMedalsFor($run, 20)]);
        $this->assertSame(30, \tourRunPrice(['relics' => ['backstage_pass']] + $run, 40));
        $this->assertSame(50, \tourRunPrice(['curses' => [['id' => 'debt', 'leg' => 1]]] + $run, 40));
        $this->assertSame(40, \tourRunPrice(['curses' => [['id' => 'debt', 'leg' => 0]]] + $run, 40), 'a curse of an earlier map is over');
        $this->assertSame(60, \tourRunPrice(['curses' => [['id' => 'debt', 'leg' => 1]], 'spotlight' => ['pricey']] + $run, 40));
        $this->assertSame(40, \tourRunPrice(['relics' => ['backstage_pass'], 'curses' => [['id' => 'debt', 'leg' => 1]]] + $run, 40), '105%, in steps of 5');
        $this->assertSame(5, \tourRunPrice(['relics' => ['backstage_pass']] + $run, 5), 'never free');

        $this->assertSame(29, \tourRunMedalsFor(['spotlight' => ['cpu_up', 'no_retry']] + $run, 20));
        $this->assertSame(15, \tourRunMedalsFor(['curses' => [['id' => 'short_pay', 'leg' => 1]]] + $run, 20));
        $this->assertSame(30, \tourRunMedalsFor(['relics' => ['fan_club']] + $run, 20));
        $this->assertSame(0, \tourRunMedalsFor(['relics' => ['fan_club']] + $run, 0), 'a stop that pays nothing stays so');
        $this->assertSame(array_sum(TOUR_SPOTLIGHT), \tourRunSpotPct(['spotlight' => array_keys(TOUR_SPOTLIGHT)]));
        require_once dirname(__DIR__, 2) . '/tour_payout.php';
        $this->assertSame(TOUR_SPOT_PCT_MAX, array_sum(TOUR_SPOTLIGHT), 'the account host allows what all levels together give');

        // A paid gacha roll, a shop and a workshop all read the same price.
        [$cred] = $this->runOn(['gacha', 'shop', 'workshop', 'boss'], static function (array &$r): void {
            $r['relics'] = ['backstage_pass'];
            $r['wallet']['earned'] = 500;
            $r['meta_st']['deck_work'] = 0; // the deck bonus (a cheaper first Workshop change) is used up
        });
        $this->tourFreshIp();
        $rolled = \apiTourStopAct($cred + ['stop' => 0, 'act' => 'gacha_roll'])['run'];
        $this->assertSame(\tourRunPrice(['relics' => ['backstage_pass']], TOUR_PLAN_GACHA['price']), $rolled['gacha']['price']);
        $this->assertSame(30, $rolled['gacha']['price']);
        $this->tourFreshIp();
        \apiTourShopLeave($cred + ['stop' => 0]);
        $shop = $this->tourRoute($cred, 0)['run']['shop'];
        $stock = $this->tourRun($cred)['plan']['stops'][1]['stock'];
        $this->assertSame((int)max(5, round($stock['stamina'] * 0.8 / 5) * 5), $shop['stamina']['price']);
        $this->assertSame((int)max(5, round($stock['cards'][0]['price'] * 0.8 / 5) * 5), $shop['cards'][0]['price']);
        $this->tourFreshIp();
        \apiTourShopLeave($cred + ['stop' => 1]);
        $work = $this->tourRoute($cred, 0)['run']['workshop'];
        $prices = array_unique(array_column(array_merge(...array_column($work['cards'], 'mods')), 'price'));
        sort($prices);
        $want = array_values(array_unique(array_map(static fn(int $p): int => \tourRunPrice(['relics' => ['backstage_pass']], $p), TOUR_WORKSHOP_PRICES)));
        sort($want);
        $this->assertSame($want, $prices);
    }

    public function testRelicsCursesSpotlightAndTheUnitBonusInTheRoom(): void
    {
        [$cred, $run] = $this->runOn(['head', 'boss']);
        $this->tourStart($cred);
        $run = ['room' => null] + $this->tourRun($cred);
        $plain = $this->room($run);
        $this->assertSame([6, 6, 3, 3], [count($plain['p1']['hand']), count($plain['p2']['hand']), count($plain['p1']['energy_zone']), count($plain['p2']['energy_zone'])]);
        $sets = \tourRunSets($run);
        $this->assertSame(['Printemps', 20, [23, 26], 0], [$sets['unit'], $sets['count'], $sets['need'], $sets['tier']]);
        $this->assertSame(20, $run['set_base']);

        $p = $this->room(['relics' => ['heckler']] + $run);
        $this->assertSame([6, 5, count($plain['p2']['main_deck']) + 1], [count($p['p1']['hand']), count($p['p2']['hand']), count($p['p2']['main_deck'])], 'Heckler');
        $p = $this->room(['curses' => [['id' => 'sore_throat', 'leg' => 0], ['id' => 'stage_nerves', 'leg' => 0]]] + $run);
        $this->assertSame([5, 6, 3, 4], [count($p['p1']['hand']), count($p['p2']['hand']), count($p['p1']['energy_zone']), count($p['p2']['energy_zone'])], 'Sore Throat and Stage Nerves');
        $p = $this->room(['curses' => [['id' => 'sore_throat', 'leg' => 1]]] + $run);
        $this->assertCount(6, $p['p1']['hand'], 'a curse of another map does nothing');
        $p = $this->room(['spotlight' => ['strong_opp']] + $run);
        $this->assertSame([3, 4], [count($p['p1']['energy_zone']), count($p['p2']['energy_zone'])], 'Charged rivals');

        // Cheer Squad: one more Blade on every cheap Member, shown on the card; nothing else moves.
        $p = $this->room(['relics' => ['cheer_squad']] + $run);
        $map = \tourCardMap();
        $cheap = 0;
        foreach (array_merge($p['p1']['main_deck'], $p['p1']['hand']) as $card) {
            $printed = $map[$card['card_no']];
            if (\tourCardIsMember($printed) && intval($printed['cost']) <= TOUR_RELIC_CHEER_MAX_COST) {
                $cheap++;
                $this->assertSame(intval($printed['blade']) + 1, $card['blade'], $card['card_no']);
                $this->assertSame([['type' => 'blade', 'value' => 1, 'color' => '']], $card['tour_mods']);
            } else {
                $this->assertSame(intval($printed['blade'] ?? 0), intval($card['blade'] ?? 0), $card['card_no']);
                $this->assertArrayNotHasKey('tour_mods', $card);
            }
        }
        $this->assertGreaterThan(5, $cheap);
        foreach ($p['p2']['main_deck'] as $card) {
            $this->assertArrayNotHasKey('tour_mods', $card);
        }

        // The unit bonus: one more card in hand, then one more Energy as well.
        $p = $this->room(['set_base' => 17] + $run);
        $this->assertSame(1, \tourRunSets(['set_base' => 17] + $run)['tier']);
        $this->assertSame([7, 3, 6, 3], [count($p['p1']['hand']), count($p['p1']['energy_zone']), count($p['p2']['hand']), count($p['p2']['energy_zone'])]);
        $p = $this->room(['set_base' => 14] + $run);
        $this->assertSame(2, \tourRunSets(['set_base' => 14] + $run)['tier']);
        $this->assertSame([7, 4, 6, 3], [count($p['p1']['hand']), count($p['p1']['energy_zone']), count($p['p2']['hand']), count($p['p2']['energy_zone'])]);
        $this->assertSame(count($plain['p1']['main_deck']) - 1, count($p['p1']['main_deck']));

        // Spellings of one unit count together.
        $this->assertSame(\tourUnitKey('みらくらぱーく！'), \tourUnitKey('みらくらぱーく!'));
        $this->assertSame('Edel Note', \tourUnitKey('E del Note'));
        $this->assertSame(['CYaRon!', ''], [\tourUnitKey('CYaRon！'), \tourUnitKey('-')]);
    }

    public function testSecondWindSavesTheFirstLossOfEachMapAndOneShotEndsARun(): void
    {
        [$cred] = $this->runOn(['head', 'head', 'boss'], static function (array &$r): void {
            $r['relics'] = ['second_wind'];
        });
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([3, 1, 0, ['saved' => 'second_wind']], [$view['stamina'], $view['stop'], $view['last_result']['stamina_delta'], $view['last_result']['gain']]);
        $this->tourRoute($cred, 0);
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([2, 2, -1], [$view['stamina'], $view['stop'], $view['last_result']['stamina_delta']]);
        $this->assertArrayNotHasKey('gain', $view['last_result']);

        // One shot: a headliner loss ends the run, with Stamina left.
        [$cred] = $this->runOn(['boss'], null, ['spotlight' => ['no_retry']]);
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['failed', 'done', 2], [$view['status'], $view['stage'], $view['stamina']]);
    }

    public function testAHeadlinerWinOffersRelicsAndOneGoesWithTheRun(): void
    {
        [$cred] = $this->runOn(['boss'], static function (array &$r): void {
            $r['later'] = [$r['plan']['layers'], $r['plan']['layers']];
            $r['legs'] = 3;
        });
        $this->tourPlayStop($cred, true);
        $bs = \apiTourState($cred)['run']['backstage'];
        $this->assertSame(['leg', 'rolls', 'rerolls', 'again', 'stamina_delta', 'medals_delta', 'offer', 'charm_swap', 'relics'], array_keys($bs));
        $this->assertCount(TOUR_RELIC_OFFER, $bs['relics']);
        $this->assertSame($bs['relics'], array_values(array_unique($bs['relics'])));
        $this->assertSame([], array_diff($bs['relics'], TOUR_RELICS));
        $this->tourFreshIp();
        $this->assertSame($bs['relics'], \apiTourModReroll($cred + ['leg' => 0])['run']['backstage']['relics'], 'a reroll changes the cards, not the relics');
        $this->assertSame('pick_invalid', \apiTourModPick($cred + ['leg' => 0, 'card' => -1, 'relic' => 3])['code'] ?? null);
        $before = \apiTourState($cred)['run'];
        $this->tourFreshIp();
        $after = \apiTourModPick($cred + ['leg' => 0, 'card' => -1, 'relic' => 1])['run'];
        $this->assertSame([[$bs['relics'][1]], 1, []], [$after['relics'], $after['leg'], $after['curses']]);
        $this->assertSame($before['stamina_max'] + ($bs['relics'][1] === 'stage_lights' ? 1 : 0), $after['stamina_max']);
        // A repeat for the map the run has left changes nothing.
        $again = \apiTourModPick($cred + ['leg' => 0, 'card' => -1, 'relic' => 0])['run'];
        $this->assertSame($after['relics'], $again['relics']);

        // What a relic does when it is given, and that it is given once.
        $run = ['seed' => 'X', 'stamina' => 2, 'stamina_max' => 3, 'mod_rerolls' => 1, 'relics' => []];
        $this->assertTrue(\tourRunGiveRelic($run, 'stage_lights'));
        $this->assertTrue(\tourRunGiveRelic($run, 'lucky_coin'));
        $this->assertFalse(\tourRunGiveRelic($run, 'lucky_coin'));
        $this->assertFalse(\tourRunGiveRelic($run, 'nope'));
        $this->assertSame([3, 4, 2, ['stage_lights', 'lucky_coin']], [$run['stamina'], $run['stamina_max'], $run['mod_rerolls'], $run['relics']]);
        $this->assertSame([], \tourRunRelicDraw(['seed' => 'X', 'relics' => TOUR_RELICS], 's', 3));
        $this->assertCount(2, \tourRunRelicDraw(['seed' => 'X', 'relics' => array_slice(TOUR_RELICS, 2)], 's', 3));

        // Lucky Coin adds a reroll at every Intermission; "No rerolls" takes the usual one away.
        foreach ([[['lucky_coin'], [], 2], [[], ['no_reroll'], 0], [['lucky_coin'], ['no_reroll'], 1]] as [$relics, $spot, $want]) {
            $r = ['seed' => $after['seed'], 'status' => 'active', 'leg' => 0, 'stamina' => 3, 'stamina_max' => 3, 'mod_rerolls' => 0, 'relics' => $relics, 'spotlight' => $spot]
                + $this->tourRun($cred);
            \tourRunBackstageOpen($r);
            $this->assertSame($want, $r['mod_rerolls']);
        }
    }

    public function testThePromoterAndTheCharmStall(): void
    {
        $onEvent = function (string $id, ?callable $patch = null): array {
            return $this->runOn(['event', 'boss'], static function (array &$run) use ($id, $patch): void {
                $run['plan']['layers'][0][0]['event'] = ['id' => $id];
                if ($patch !== null) {
                    $patch($run);
                }
            });
        };
        $pick = function (array $cred, int $choice): array {
            $this->tourFreshIp();
            return \apiTourStopAct($cred + ['stop' => 0, 'act' => 'event', 'choice' => $choice]);
        };

        // The promoter: a relic for free, and a curse until this map is over.
        [$cred] = $onEvent('promoter');
        $o = \apiTourState($cred)['run']['event']['options'][0];
        $this->assertTrue($o['can']);
        $this->assertContains($o['relic'], TOUR_RELICS);
        $this->assertContains($o['curse'], TOUR_CURSES);
        $after = $pick($cred, 0)['run'];
        $this->assertSame([[$o['relic']], [$o['curse']], 0], [$after['relics'], $after['curses'], $after['wallet']['spent']]);
        $this->assertSame(['event' => 'promoter', 'choice' => 'a', 'relic' => $o['relic'], 'curse' => $o['curse']], $after['last_result']['gain']);
        $stored = $this->tourRun($cred);
        $this->assertSame([], \tourRunCurses(['leg' => 1] + $stored), 'the curse ends with the map');
        $this->assertSame([$o['relic']], \tourRunRelics(['leg' => 1] + $stored));
        // With every relic held there is nothing to offer.
        [$cred] = $onEvent('promoter', static function (array &$run): void {
            $run['relics'] = TOUR_RELICS;
        });
        $this->assertFalse(\apiTourState($cred)['run']['event']['options'][0]['can']);
        $this->assertSame('pick_invalid', $pick($cred, 0)['code'] ?? null);

        // The charm stall: the same relic for Medals.
        [$cred] = $onEvent('charm');
        $o = \apiTourState($cred)['run']['event']['options'][0];
        $this->assertSame([false, TOUR_EVENT_CHARM_PRICE, ''], [$o['can'], $o['n'], $o['curse']]);
        $this->assertSame('pick_invalid', $pick($cred, 0)['code'] ?? null);
        [$cred] = $onEvent('charm', static function (array &$run): void {
            $run['wallet']['earned'] = 200;
        });
        $o = \apiTourState($cred)['run']['event']['options'][0];
        $this->assertTrue($o['can']);
        $after = $pick($cred, 0)['run'];
        $this->assertSame([[$o['relic']], [], TOUR_EVENT_CHARM_PRICE, 200 - TOUR_EVENT_CHARM_PRICE], [$after['relics'], $after['curses'], $after['wallet']['spent'], $after['wallet']['have']]);
        $this->assertSame(-TOUR_EVENT_CHARM_PRICE, $after['last_result']['medals_delta']);
    }
}
