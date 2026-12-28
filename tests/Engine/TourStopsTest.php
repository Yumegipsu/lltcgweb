<?php

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: gacha, workshop and event stops, elite matches, the items a run carries against one
 * opponent, taking a card out of the deck, and what later maps pay.
 */
final class TourStopsTest extends TestCase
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
    private function runOn(array $kinds, ?callable $patch = null, int $n = 21): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        return $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', $n), 'name' => 'Guest'], $layers, $patch);
    }

    private function act(array $cred, array $body): array
    {
        $this->tourFreshIp();
        return \apiTourStopAct($cred + $body);
    }

    private function isMember(string $no): bool
    {
        return \tourCardIsMember(\tourCardMap()[$no] ?? null);
    }

    public function testLaterMapsPayLessCoinsAndARunStaysUnderItsCap(): void
    {
        $this->assertSame(600, TOUR_COIN_RUN_CAP);
        $this->assertSame([5, 10, 10, 15, 15, 15, 15, 15, 0, 70], array_column(\tourPlanMapLayers(1), 'coins'));
        $this->assertSame(array_column(\tourPlanMapLayers(1), 'coins'), array_column(\tourPlanMapLayers(2), 'coins'), 'the cut is made once');
        $total = 0;
        for ($m = 0; $m < TOUR_MAPS; $m++) {
            $total += array_sum(array_column(\tourPlanMapLayers($m), 'coins'));
        }
        $this->assertSame(TOUR_COIN_RUN_CAP, $total, 'every match of three maps won pays exactly the cap');
        $this->assertSame(25, TOUR_PLAN_MAP_MEDALS_PCT);
        $this->assertSame([38, 44, 50, 56, 63, 75, 81, 94, 0, 188], array_column(\tourPlanMapLayers(1), 'medals'));
        // The boss: Normal on the first map, one tier up on each later one.
        $this->assertSame(['normal', 'hard', 'hard'], [\tourPlanMapLayers(0)[9]['cpu'], \tourPlanMapLayers(1)[9]['cpu'], \tourPlanMapLayers(2)[9]['cpu']]);
        // Later maps hold the new stops too, and no Encore.
        foreach (\tourPlanMapLayers(2) as $row) {
            $this->assertSame(100, array_sum($row['types'] ?? [100]));
            $this->assertArrayNotHasKey('encore', $row['types'] ?? []);
        }
    }

    public function testGachaRollsAreSeededPaidAndGoIntoTheDeck(): void
    {
        [$cred, $run] = $this->runOn(['gacha', 'boss']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['gacha', 0], [$view['stage'], $view['stop']]);
        $this->assertSame(['stop' => 0, 'rolls' => 0, 'left' => 3, 'price' => 0, 'card' => null], $view['gacha']);
        $this->assertNull($view['shop']);
        // Nothing to take yet; a match cannot be started from here.
        $this->assertSame('pick_invalid', $this->act($cred, ['stop' => 0, 'act' => 'gacha_take', 'replace_index' => 0])['code']);
        $this->assertSame('stage_mismatch', \apiTourMatchStart($cred)['code']);

        // The first roll is free and the same for every run of this code.
        $first = $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll'])['run'];
        $card = $first['gacha']['card'];
        $this->assertSame(['no', 'tier', 'guest', 'legal', 'suggest'], array_keys($card));
        $this->assertArrayHasKey($card['tier'], TOUR_GACHA_TIERS);
        $this->assertNotEmpty($card['legal']);
        $this->assertContains($card['suggest'], $card['legal']);
        $this->assertSame([1, 2, TOUR_PLAN_GACHA['price'], 0], [$first['gacha']['rolls'], $first['gacha']['left'], $first['gacha']['price'], $first['wallet']['spent']]);
        [$cred2] = $this->runOn(['gacha', 'boss']);
        $this->assertSame($card['no'], $this->act($cred2, ['stop' => 0, 'act' => 'gacha_roll'])['run']['gacha']['card']['no'], 'same code, same roll');

        // The second roll costs Medals the run does not have.
        $short = $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll']);
        $this->assertSame(['medals_short', $card['no']], [$short['code'], $short['run']['gacha']['card']['no']]);

        // Take the card: it replaces a deck card of its type.
        $this->assertSame('replace_invalid', $this->act($cred, ['stop' => 0, 'act' => 'gacha_take', 'replace_index' => 999])['code']);
        $took = $this->act($cred, ['stop' => 0, 'act' => 'gacha_take', 'replace_index' => $card['suggest']])['run'];
        $this->assertSame($card['no'], $took['deck']['main'][$card['suggest']]);
        $this->assertCount(60, $took['deck']['main']);
        $this->assertSame(['in' => $card['no'], 'index' => $card['suggest']], array_intersect_key(end($took['swaps']), ['in' => 1, 'index' => 1]));
        $this->assertNull($took['gacha']['card']);
        $this->assertSame('gacha', $took['stage'], 'the run stays until it leaves');

        // With Medals: two more paid rolls, then the stop has none left.
        $this->tourPatchRun($cred, static function (array &$r): void {
            $r['wallet']['earned'] = 100;
        });
        $second = $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll'])['run'];
        $this->assertSame([40, 60, 1], [$second['wallet']['spent'], $second['wallet']['have'], $second['gacha']['left']]);
        $third = $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll'])['run'];
        $this->assertSame([80, 0], [$third['wallet']['spent'], $third['gacha']['left']]);
        $this->assertSame('item_invalid', $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll'])['code']);
        $this->assertSame(20, \tourRunWallet($this->tourRun($cred)), 'a refused roll is not charged');

        // Leaving gives up the card on the table; the run moves on, and a late request changes nothing.
        $left = \apiTourShopLeave($cred + ['stop' => 0])['run'];
        $this->assertSame(['ready', 1], [$left['stage'], $left['stop']]);
        $this->assertNull($left['gacha']);
        $this->assertNotContains($third['gacha']['card']['no'], array_diff($left['deck']['main'], $took['deck']['main']));
        $late = $this->act($cred, ['stop' => 0, 'act' => 'gacha_roll']);
        $this->assertTrue($late['success']);
        $this->assertSame(80, $late['run']['wallet']['spent']);
    }

    public function testGachaDrawsEveryRarityAndSomeGuests(): void
    {
        [, $run] = $this->runOn(['gacha', 'boss']);
        $pool = \tourPoolLoad(1);
        $group = $pool['starters'][$run['starter']]['group'];
        $own = array_flip(array_merge(array_column($pool['groups'][$group]['members'], 'no'), array_column($pool['groups'][$group]['lives'], 'no')));
        $tiers = [];
        $guests = 0;
        $lives = 0;
        for ($roll = 0; $roll < 400; $roll++) {
            $card = \tourGachaDraw($run, 0, $roll);
            $this->assertIsArray($card);
            $this->assertSame($card, \tourGachaDraw($run, 0, $roll), 'a roll is fixed by the code');
            $tiers[$card['tier']] = ($tiers[$card['tier']] ?? 0) + 1;
            $catalog = \tourCardMap()[$card['no']] ?? null;
            $this->assertNotNull($catalog, $card['no']);
            if ($card['guest']) {
                $guests++;
                $this->assertArrayNotHasKey($card['no'], $own, 'a guest comes from another group');
                $this->assertTrue($this->isMember($card['no']), 'a guest is a Member');
            } else {
                $this->assertArrayHasKey($card['no'], $own);
                $lives += \tourCardIsLive($catalog) ? 1 : 0;
            }
            [$legal] = \tourRunSwapOptions($run, [$card['no']]);
            $this->assertNotEmpty($legal[0], $card['no'] . ' can go into the deck');
        }
        $this->assertSame(['common', 'rare', 'top'], (static function (array $t): array { ksort($t); return array_keys($t); })($tiers));
        $this->assertGreaterThan($tiers['rare'], $tiers['common']);
        $this->assertGreaterThan($tiers['top'], $tiers['rare']);
        $this->assertGreaterThan(40, $guests);
        $this->assertLessThan(130, $guests);
        $this->assertGreaterThan(40, $lives);
    }

    public function testWorkshopSellsAChosenChangeTwice(): void
    {
        [$cred] = $this->runOn(['workshop', 'boss'], static function (array &$run): void {
            $run['wallet']['earned'] = 200;
            $run['meta_st']['deck_work'] = 0; // the deck bonus (a cheaper first change) is used up
        });
        $view = \apiTourState($cred)['run'];
        $w = $view['workshop'];
        $this->assertSame(['stop', 'bought', 'left', 'cards'], array_keys($w));
        $this->assertSame([0, 0, TOUR_PLAN_WORKSHOP_MAX], [$w['stop'], $w['bought'], $w['left']]);
        $this->assertNotEmpty($w['cards']);
        $nos = array_column($w['cards'], 'no');
        $this->assertSame($nos, array_values(array_unique($nos)), 'plain copies of a card share one row');
        $member = null;
        $live = null;
        foreach ($w['cards'] as $row) {
            $this->assertSame($view['deck']['main'][$row['index']], $row['no']);
            foreach ($row['mods'] as $m) {
                $this->assertSame(['type', 'value', 'color', 'price'], array_keys($m));
                $this->assertSame(TOUR_WORKSHOP_PRICES[$m['type']], $m['price']);
                $this->assertSame($this->isMember($row['no']), in_array($m['type'], ['blade', 'heart', 'discount'], true), $row['no']);
            }
            if ($this->isMember($row['no'])) {
                $member ??= $row;
            } else {
                $live ??= $row;
            }
        }
        $this->assertNotNull($member);
        $this->assertNotNull($live);

        $this->assertSame('pick_invalid', $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => $member['index'], 'choice' => 99])['code']);
        $this->assertSame('pick_invalid', $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => 999, 'choice' => 0])['code']);

        $want = $member['mods'][0];
        $one = $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => $member['index'], 'choice' => 0])['run'];
        $this->assertSame([['index' => $member['index'], 'no' => $member['no'], 'type' => $want['type'], 'value' => 1, 'color' => $want['color']]], $one['mods']);
        $this->assertSame([$want['price'], 1, 1], [$one['wallet']['spent'], $one['workshop']['bought'], $one['workshop']['left']]);
        // The changed copy is now its own row, without the kind of change it already has.
        $own = array_values(array_filter($one['workshop']['cards'], static fn(array $r): bool => $r['index'] === $member['index']));
        $this->assertCount(1, $own);
        $this->assertNotContains($want['type'], array_column($own[0]['mods'], 'type'));

        // Too dear: the Live's score change costs more than the run has left.
        $this->tourPatchRun($cred, static function (array &$r): void {
            $r['wallet']['earned'] = $r['wallet']['spent'] + 10;
        });
        $scoreAt = array_search('score', array_column($live['mods'], 'type'), true);
        $short = $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => $live['index'], 'choice' => $scoreAt]);
        $this->assertSame('medals_short', $short['code']);
        $this->assertCount(1, $short['run']['mods']);

        $this->tourPatchRun($cred, static function (array &$r): void {
            $r['wallet']['earned'] = 400;
        });
        $two = $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => $live['index'], 'choice' => $scoreAt])['run'];
        $this->assertSame(['score', 0], [$two['mods'][1]['type'], $two['workshop']['left']]);
        $this->assertSame('item_invalid', $this->act($cred, ['stop' => 0, 'act' => 'workshop', 'card' => $live['index'], 'choice' => 0])['code']);

        // The changes are on the cards of the next match.
        \apiTourShopLeave($cred + ['stop' => 0]);
        $room = \tourBuildRoom($this->tourRun($cred), \tcgLoadCardsData())['state'];
        $changed = [];
        foreach (array_merge($room['players']['p1']['hand'], $room['players']['p1']['main_deck'], $room['players']['p1']['success_lives']) as $card) {
            if (!empty($card['tour_mods'])) {
                $changed[$card['card_no']] = array_column($card['tour_mods'], 'type');
            }
        }
        $expected = [$member['no'] => [$want['type']], $live['no'] => ['score']];
        ksort($expected);
        ksort($changed);
        $this->assertSame($expected, $changed);
    }

    /** One run per event and option: [event id, option, patch, what the run looks like afterwards]. */
    public function testEveryEventOption(): void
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
            return $this->act($cred, ['stop' => 0, 'act' => 'event', 'choice' => $choice]);
        };
        $hurt = static function (array &$run): void {
            $run['stamina'] = 2;
        };

        foreach (TOUR_PLAN_EVENTS as $id) {
            [$cred] = $onEvent($id);
            $view = \apiTourState($cred)['run'];
            $this->assertSame(['event', 0], [$view['stage'], $view['stop']], $id);
            $this->assertSame(['stop', 'id', 'options'], array_keys($view['event']), $id);
            $this->assertSame($id, $view['event']['id']);
            $this->assertSame(['a', 'b'], array_column($view['event']['options'], 'id'), $id);
            foreach ($view['event']['options'] as $o) {
                $this->assertSame(['id', 'can', 'card', 'item', 'relic', 'curse', 'n', 'prize'], array_keys($o), $id);
            }
            $this->assertTrue($view['event']['options'][1]['can'], "$id: the second option can always be taken");
            $this->assertSame('pick_invalid', $pick($cred, 2)['code'], $id);
            // The second option moves the run on and never costs anything.
            $after = $pick($cred, 1)['run'];
            $this->assertSame(['ready', 1, 3, 60], [$after['stage'], $after['stop'], $after['stamina'], count($after['deck']['main'])], $id);
            $this->assertNull($after['event']);
            $this->assertSame(['event', $id, 'b'], [$after['last_result']['kind'], $after['last_result']['gain']['event'], $after['last_result']['gain']['choice']]);
            $this->assertSame(0, $after['wallet']['spent'], $id);
            // A repeat for the stop the run has left changes nothing.
            $again = $pick($cred, 0);
            $this->assertTrue($again['success'], $id);
            $this->assertSame($after['wallet'], $again['run']['wallet'], $id);
        }

        // Fan letter: Stamina when some is missing, Medals when it is full; or a reroll.
        [$cred] = $onEvent('fan_letter', $hurt);
        $r = $pick($cred, 0)['run'];
        $this->assertSame([3, 0, 1], [$r['stamina'], $r['wallet']['earned'], $r['last_result']['stamina_delta']]);
        [$cred] = $onEvent('fan_letter');
        $r = $pick($cred, 0)['run'];
        $this->assertSame([3, TOUR_EVENT_LETTER_MEDALS, TOUR_EVENT_LETTER_MEDALS], [$r['stamina'], $r['wallet']['earned'], $r['last_result']['medals_delta']]);
        [$cred] = $onEvent('fan_letter');
        $r = $pick($cred, 1)['run'];
        $this->assertSame([TOUR_MOD_REROLLS + 1, 1], [$r['mod_rerolls'], $r['last_result']['gain']['reroll']]);

        // Overtime: a Live scores one more for one Stamina; not with a single Stamina left.
        [$cred] = $onEvent('overtime');
        $shown = \apiTourState($cred)['run']['event']['options'][0];
        $this->assertTrue($shown['can']);
        $this->assertTrue(\tourCardIsLive(\tourCardMap()[$shown['card']]));
        $r = $pick($cred, 0)['run'];
        $this->assertSame([2, -1], [$r['stamina'], $r['last_result']['stamina_delta']]);
        $this->assertSame([['no' => $shown['card'], 'type' => 'score', 'value' => 1, 'color' => '']], array_map(static fn(array $m): array => array_diff_key($m, ['index' => 1]), $r['mods']));
        $this->assertSame($shown['card'], $r['deck']['main'][$r['mods'][0]['index']]);
        $this->assertSame(['card' => $shown['card'], 'change' => ['type' => 'score', 'value' => 1, 'color' => '']], array_intersect_key($r['last_result']['gain'], ['card' => 1, 'change' => 1]));
        [$cred] = $onEvent('overtime', static function (array &$run): void {
            $run['stamina'] = 1;
        });
        $this->assertFalse(\apiTourState($cred)['run']['event']['options'][0]['can']);
        $refused = $pick($cred, 0);
        $this->assertSame(['pick_invalid', 'event', 1], [$refused['code'], $refused['run']['stage'], $refused['run']['stamina']]);
        $this->assertSame(TOUR_EVENT_OVERTIME_MEDALS, $pick($cred, 1)['run']['wallet']['earned']);

        // Vendor: an item for Medals, when the run has them and room in the bag.
        [$cred] = $onEvent('vendor');
        $this->assertFalse(\apiTourState($cred)['run']['event']['options'][0]['can'], 'no Medals');
        [$cred] = $onEvent('vendor', static function (array &$run): void {
            $run['wallet']['earned'] = 50;
        });
        $shown = \apiTourState($cred)['run']['event']['options'][0];
        $this->assertSame([true, TOUR_EVENT_VENDOR_PRICE], [$shown['can'], $shown['n']]);
        $this->assertArrayHasKey($shown['item'], TOUR_PLAN_ITEMS);
        $r = $pick($cred, 0)['run'];
        $this->assertSame([[$shown['item']], TOUR_EVENT_VENDOR_PRICE, 20, -TOUR_EVENT_VENDOR_PRICE], [$r['items'], $r['wallet']['spent'], $r['wallet']['have'], $r['last_result']['medals_delta']]);
        [$cred] = $onEvent('vendor', static function (array &$run): void {
            $run['wallet']['earned'] = 50;
            $run['items'] = ['power_cut', 'power_cut', 'stage_fright'];
        });
        $this->assertFalse(\apiTourState($cred)['run']['event']['options'][0]['can'], 'a full bag');

        // Wager: the coin is seeded and never shown; the wallet moves by the stake or the winnings.
        $outcomes = [];
        foreach ([21, 22, 23, 24, 25, 26, 27, 28] as $n) {
            [$cred] = $this->runOn(['event', 'boss'], static function (array &$run): void {
                $run['plan']['layers'][0][0]['event'] = ['id' => 'wager'];
                $run['wallet']['earned'] = TOUR_EVENT_WAGER_STAKE;
            }, $n);
            $shown = \apiTourState($cred)['run']['event']['options'][0];
            $this->assertSame([true, TOUR_EVENT_WAGER_STAKE, TOUR_EVENT_WAGER_WIN], [$shown['can'], $shown['n'], $shown['prize']]);
            $r = $pick($cred, 0)['run'];
            $won = $r['last_result']['gain']['wager'];
            $outcomes[$won] = true;
            $this->assertSame($won === 'win' ? TOUR_EVENT_WAGER_WIN : 0, $r['wallet']['have'], "code $n");
            $this->assertSame($won === 'win' ? TOUR_EVENT_WAGER_WIN - TOUR_EVENT_WAGER_STAKE : -TOUR_EVENT_WAGER_STAKE, $r['last_result']['medals_delta']);
        }
        $this->assertSame(['lose' => true, 'win' => true], (static function (array $o): array { ksort($o); return $o; })($outcomes), 'both sides of the coin come up');
        [$cred] = $onEvent('wager');
        $this->assertFalse(\apiTourState($cred)['run']['event']['options'][0]['can'], 'no stake');

        // Clear-out: the starter's weakest Member leaves the deck.
        [$cred, $before] = $onEvent('clearout');
        $shown = \apiTourState($cred)['run']['event']['options'][0];
        $weakest = $before['deck']['main'][\tourPoolLoad(1)['starters'][$before['starter']]['weak_members'][0]];
        $this->assertSame([true, $weakest], [$shown['can'], $shown['card']]);
        $r = $pick($cred, 0)['run'];
        $this->assertCount(59, $r['deck']['main']);
        $this->assertSame($weakest, $r['last_result']['gain']['removed']);
        $this->assertSame(array_count_values($before['deck']['main'])[$weakest] - 1, array_count_values($r['deck']['main'])[$weakest] ?? 0);
        [$cred] = $onEvent('clearout');
        $this->assertSame(TOUR_EVENT_CLEAROUT_MEDALS, $pick($cred, 1)['run']['wallet']['earned']);
    }

    public function testShopSellsAnItemARerollAndARemoval(): void
    {
        [$cred, $run] = $this->runOn(['shop', 'boss'], static function (array &$run): void {
            $run['wallet']['earned'] = 400;
            // Changes and a draft record on three neighbouring Members, to see them move with their cards.
            $run['mods'] = [];
            $run['swaps'] = [];
        });
        $map = \tourCardMap();
        $members = array_values(array_filter(array_keys($run['deck']['main']), static fn(int $i): bool => \tourCardIsMember($map[$run['deck']['main'][$i]] ?? null)));
        [$a, $b, $c] = [$members[3], $members[4], $members[5]];
        $this->assertSame([$a + 1, $a + 2], [$b, $c], 'three Members in a row');
        $run = $this->tourPatchRun($cred, static function (array &$r) use ($a, $b, $c): void {
            $main = $r['deck']['main'];
            $r['mods'] = [
                ['index' => $a, 'no' => $main[$a], 'type' => 'blade', 'value' => 1, 'color' => '', 'leg' => 0],
                ['index' => $b, 'no' => $main[$b], 'type' => 'blade', 'value' => 1, 'color' => '', 'leg' => 0],
                ['index' => $c, 'no' => $main[$c], 'type' => 'heart', 'value' => 1, 'color' => 'pink', 'leg' => 0],
            ];
            $r['swaps'] = [['stop' => 0, 'in' => $main[$c], 'out' => $main[$c], 'index' => $c]];
        });
        $main = $run['deck']['main'];

        $view = \apiTourState($cred)['run'];
        $shop = $view['shop'];
        $stock = $run['plan']['stops'][0]['stock'];
        $this->assertSame(['item' => 'tool', 'tool' => $stock['item']['id'], 'price' => TOUR_PLAN_ITEMS[$stock['item']['id']], 'sold' => false], $shop['tool']);
        $this->assertSame(['item' => 'reroll', 'price' => TOUR_PLAN_SHOP_REROLL, 'sold' => false], $shop['reroll']);
        $this->assertSame(['item', 'price', 'sold', 'removable'], array_keys($shop['remove']));
        $this->assertSame([TOUR_PLAN_SHOP_REMOVE, false, $members], [$shop['remove']['price'], $shop['remove']['sold'], $shop['remove']['removable']]);

        $buy = function (string $item, int $replace = -1) use ($cred): array {
            $this->tourFreshIp();
            return \apiTourShopBuy($cred + ['stop' => 0, 'item' => $item, 'replace_index' => $replace]);
        };
        // The item and the reroll: once each.
        $r = $buy('tool')['run'];
        $this->assertSame([[$stock['item']['id']], true], [$r['items'], $r['shop']['tool']['sold']]);
        $this->assertSame('item_invalid', $buy('tool')['code']);
        $r = $buy('reroll')['run'];
        $this->assertSame([TOUR_MOD_REROLLS + 1, true], [$r['mod_rerolls'], $r['shop']['reroll']['sold']]);
        $this->assertSame(TOUR_PLAN_ITEMS[$stock['item']['id']] + TOUR_PLAN_SHOP_REROLL, $r['wallet']['spent']);

        // Removal: a Member only, at a position the shop names.
        $live = array_values(array_diff(array_keys($main), $members))[0];
        foreach ([-1, 999, $live] as $bad) {
            $this->assertSame('replace_invalid', $buy('remove', $bad)['code'], "position $bad");
        }
        $this->assertCount(60, $this->tourRun($cred)['deck']['main']);
        $r = $buy('remove', $b)['run'];
        $after = $r['deck']['main'];
        $this->assertCount(59, $after);
        $this->assertSame(array_merge(array_slice($main, 0, $b), array_slice($main, $b + 1)), $after);
        // The change of the removed card is gone; the ones after it moved up with their cards.
        $this->assertSame([
            ['index' => $a, 'no' => $main[$a], 'type' => 'blade', 'value' => 1, 'color' => ''],
            ['index' => $c - 1, 'no' => $main[$c], 'type' => 'heart', 'value' => 1, 'color' => 'pink'],
        ], $r['mods']);
        $this->assertSame([$c - 1], array_column($r['swaps'], 'index'));
        $this->assertSame($main[$c], $after[$r['mods'][1]['index']]);
        $this->assertTrue($r['shop']['remove']['sold']);
        $this->assertSame('item_invalid', $buy('remove', $a)['code']);
        $stored = $this->tourRun($cred);
        $this->assertSame(array_merge(range(0, $b - 1), range($b + 1, 59)), $stored['deck']['origin'], 'first positions are remembered');
        $this->assertSame($main[$b], $stored['removed'][0]['no']);

        // A smaller deck still takes a new card, and still starts a match.
        $card = $r['shop']['cards'][0];
        $this->assertNotEmpty($card['legal']);
        $r = $buy($card['item'], $card['suggest'])['run'];
        $this->assertSame($card['no'], $r['deck']['main'][$card['suggest']]);
        $this->assertCount(59, $r['deck']['main']);
        \apiTourShopLeave($cred + ['stop' => 0]);
        $now = $this->tourRun($cred);
        $room = \tourBuildRoom($now, \tcgLoadCardsData())['state'];
        $p1 = $room['players']['p1'];
        $this->assertCount(59, array_merge($p1['hand'], $p1['main_deck'], $p1['success_lives']));
        $got = $this->tourNos(array_merge($p1['hand'], $p1['main_deck'], $p1['success_lives']));
        sort($got);
        $want = $now['deck']['main'];
        sort($want);
        $this->assertSame($want, $got);

        // The floor: a deck at the minimum of Members sells no removal.
        [$cred2, $run2] = $this->runOn(['shop', 'boss'], static function (array &$r): void {
            $r['wallet']['earned'] = 400;
        });
        $this->tourPatchRun($cred2, static function (array &$r): void {
            $cut = 48 - TOUR_REMOVE_MIN_MEMBERS;
            foreach (\tourRunRemovable($r) as $n => $idx) {
                if ($n < $cut) {
                    \tourRunRemoveCard($r, \tourRunRemovable($r)[0]);
                }
            }
        });
        $low = \apiTourState($cred2)['run'];
        $this->assertCount(60 - (48 - TOUR_REMOVE_MIN_MEMBERS), $low['deck']['main']);
        $this->assertSame([true, []], [$low['shop']['remove']['sold'], $low['shop']['remove']['removable']]);
        $this->tourFreshIp();
        $this->assertSame('item_invalid', \apiTourShopBuy($cred2 + ['stop' => 0, 'item' => 'remove', 'replace_index' => 0])['code']);
        // The suggestions of the starter's weak cards still point at real positions.
        foreach ($low['shop']['cards'] as $it) {
            if ($it['suggest'] !== null) {
                $this->assertContains($it['suggest'], $it['legal']);
            }
        }
    }

    public function testItemsHinderOneOpponentAndAreUsedUp(): void
    {
        [$cred, $run] = $this->runOn(['elite', 'boss'], static function (array &$run): void {
            $run['items'] = ['stage_fright', 'power_cut', 'late_arrival'];
        });
        $ps = $run['plan']['stops'][0];
        $this->assertSame(['ready', 'elite'], [$run['stage'], $ps['kind']]);
        $this->assertArrayHasKey($ps['elite']['item'], TOUR_PLAN_ITEMS);
        $this->assertCount(2, $ps['stage'], 'an elite opponent starts with one more Member');
        $view = \apiTourState($cred)['run'];
        $this->assertSame([['stage_fright', 'power_cut', 'late_arrival'], []], [$view['items'], $view['armed']]);
        $this->assertSame(['item' => $ps['elite']['item']], $view['stops'][0]['elite']);
        $this->assertSame(30 * TOUR_PLAN_ELITE_MEDALS_X, $view['stops'][0]['pay']['medals']);

        $use = function (string $item, int $stop = 0) use ($cred): array {
            $this->tourFreshIp();
            return \apiTourItemUse($cred + ['stop' => $stop, 'item' => $item]);
        };
        $this->assertSame('item_invalid', $use('nothing')['code']);
        $this->assertSame('stage_mismatch', $use('power_cut', 1)['code']);
        $r = $use('power_cut')['run'];
        $this->assertSame([['stage_fright', 'late_arrival'], ['power_cut']], [$r['items'], $r['armed']]);
        // Taken back, then set again with the others.
        $r = $use('power_cut')['run'];
        $this->assertSame([['stage_fright', 'late_arrival', 'power_cut'], []], [$r['items'], $r['armed']]);
        $use('power_cut');
        $use('stage_fright');
        $r = $use('late_arrival')['run'];
        $this->assertSame([[], ['power_cut', 'stage_fright', 'late_arrival']], [$r['items'], $r['armed']]);

        // The plain room of this stop, and the room with the items.
        $plain = \tourBuildRoom(['armed' => []] + $this->tourRun($cred), \tcgLoadCardsData())['state']['players']['p2'];
        $this->assertSame([6, 3, 2], [count($plain['hand']), count($plain['energy_zone']), count(array_filter($plain['stage']))]);
        $start = $this->tourStart($cred);
        $p2 = \tcgResolveGameStore()->load($start['room_id'])['players']['p2'];
        $this->assertCount(6 - TOUR_ITEM_STAGE_FRIGHT_CARDS, $p2['hand'], 'Stage Fright');
        $this->assertCount(2, $p2['energy_zone'], 'Power Cut');
        $this->assertCount(10, $p2['energy_deck']);
        $this->assertCount(1, array_filter($p2['stage']), 'Late Arrival');
        $this->assertSame($ps['stage'][0]['card'], $p2['stage']['center']['card_no'], 'the first starting Member stays');
        // Nothing left the opponent's cards: they are in other places.
        $all = $this->tourNos(array_merge($p2['hand'], $p2['main_deck'], $p2['success_lives'], array_values(array_filter($p2['stage']))));
        sort($all);
        $list = $ps['opp']['main'];
        sort($list);
        $this->assertSame($list, $all);
        // While the match is open nothing can be set or taken back.
        $this->assertSame('stage_mismatch', $use('power_cut')['code']);

        // The win uses the items up and brings the elite prize.
        $this->tourFinish($start, 'p1');
        $won = \apiTourState($cred)['run'];
        $this->assertSame(['draft', [], [$ps['elite']['item']]], [$won['stage'], $won['armed'], $won['items']]);
        $this->assertSame(['item' => $ps['elite']['item']], $won['last_result']['gain']);
        $this->assertSame(30 * TOUR_PLAN_ELITE_MEDALS_X, $won['last_result']['medals_delta']);
    }

    public function testItemsAreUsedUpByALossAndNotAtTheEncoreAndTheBagHasALimit(): void
    {
        [$cred] = $this->runOn(['sprint', 'boss'], static function (array &$run): void {
            $run['items'] = ['power_cut'];
        });
        $this->tourFreshIp();
        \apiTourItemUse($cred + ['stop' => 0, 'item' => 'power_cut']);
        $this->tourPlayStop($cred, false);
        $lost = \apiTourState($cred)['run'];
        $this->assertSame([[], [], 2], [$lost['items'], $lost['armed'], $lost['stamina']]);
        $this->assertArrayNotHasKey('gain', $lost['last_result']);

        // A full bag takes nothing more: an elite win then brings no item.
        $run = $this->tourRun($cred);
        $this->assertTrue(\tourRunGiveItem($run, 'power_cut'));
        $this->assertTrue(\tourRunGiveItem($run, 'stage_fright'));
        $this->assertTrue(\tourRunGiveItem($run, 'power_cut'));
        $this->assertFalse(\tourRunGiveItem($run, 'late_arrival'));
        $this->assertFalse(\tourRunGiveItem($run, 'no_such_item'));
        $this->assertCount(TOUR_ITEM_MAX, \tourRunItems($run));

        // The Encore board is prepared: no item there.
        [$enc] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], self::tourEncoreLayers(), static function (array &$run): void {
            $run['items'] = ['power_cut'];
        });
        $doc = $this->tourRun($enc);
        $node = $this->tourFindNode($doc, ['encore']);
        $this->assertNotNull($node);
        $at = $this->tourPatchRun($enc, static function (array &$r) use ($node): void {
            for ($i = 0; $i < $node[0]; $i++) {
                $r['path'][$i] = 0;
            }
            $r['stop'] = $node[0];
            \tourRunTakeNode($r, $node[0], $node[1]);
        });
        $this->assertSame(['ready', 'encore'], [$at['stage'], $at['plan']['stops'][$at['stop']]['kind']]);
        $this->tourFreshIp();
        $refused = \apiTourItemUse($enc + ['stop' => $at['stop'], 'item' => 'power_cut']);
        $this->assertSame(['item_invalid', ['power_cut']], [$refused['code'], $refused['run']['items']]);
    }

    public function testAnEliteNodeOnARealMapIsHarderThanItsLayer(): void
    {
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        $rank = ['easy' => 0, 'normal' => 1, 'hard' => 2];
        $seen = 0;
        for ($n = 1; $n < 60 && $seen < 6; $n++) {
            foreach (\tourPlanBuild(\tourSeedEncode(1, 'liella', $n), $pool, $data)['layers'] as $i => $nodes) {
                foreach ($nodes as $node) {
                    if ($node['kind'] !== 'elite') {
                        continue;
                    }
                    $seen++;
                    $row = TOUR_PLAN_LAYERS[$i];
                    $this->assertGreaterThanOrEqual($rank[$row['cpu']], $rank[$node['cpu_difficulty']]);
                    $this->assertSame($row['medals'] * TOUR_PLAN_ELITE_MEDALS_X, $node['pay']['medals']);
                    $this->assertSame($row['coins'], $node['pay']['coins'], 'Coins stay under the run cap');
                    $this->assertCount(min(3, count($row['stage']) + 1), $node['stage']);
                    $this->assertArrayHasKey('offer', $node, 'an elite win is followed by a draft like any match');
                }
            }
        }
        $this->assertGreaterThanOrEqual(6, $seen);
    }
}
