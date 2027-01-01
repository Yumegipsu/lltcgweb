<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/** Live Tour: paid rerolls, Second Look (run upgrade) and Reroll Discount (permanent upgrade). */
final class TourRerollTest extends TestCase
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

    private function runWith(array $kinds, array $levels = [], array $perks = [], int $medals = 500): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        [$cred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], $layers,
            static function (array &$run) use ($levels, $perks, $medals): void {
                $run['meta'] = \tourMetaLevels($levels);
                \tourMetaRunStart($run);
                $run['perks'] = $perks;
                $run['wallet']['earned'] = $medals;
            });
        return $cred;
    }

    private function here(array $cred): array
    {
        if ($this->tourRun($cred)['stage'] === 'route') {
            $this->tourRoute($cred, 0);
        }
        return \apiTourState($cred)['run'];
    }

    private function act(array $cred, string $act, int $stop = 0): array
    {
        return \apiTourStopAct($cred + ['stop' => $stop, 'act' => $act]);
    }

    public function testAShopIsRestockedForMedalsTwice(): void
    {
        $cred = $this->runWith(['shop', 'boss']);
        $before = $this->here($cred)['shop'];
        $this->assertSame(['left' => 2, 'price' => 30], $before['restock']);
        // The first card and the first upgrade are bought: they stay sold through a restock.
        $buy = \apiTourShopBuy($cred + ['stop' => 0, 'item' => 'card0', 'replace_index' => $before['cards'][0]['suggest']]);
        $this->assertTrue($buy['success'], json_encode($buy['code'] ?? null));
        $this->assertTrue(\apiTourShopBuy($cred + ['stop' => 0, 'item' => 'perk0'])['success']);
        $have = 500 - $before['cards'][0]['price'] - $before['perks'][0]['price'];
        // Once a card is bought here the others cost less, on a restocked shelf too.
        $cur = $this->here($cred)['shop'];
        $this->assertLessThan($before['cards'][1]['price'], $cur['cards'][1]['price']);
        $shown = array_column($before['cards'], 'no');
        foreach ([1, 0] as $n => $left) {
            $resp = $this->act($cred, 'shop_restock');
            $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
            $shop = $resp['run']['shop'];
            $this->assertSame($have - 30 * ($n + 1), $resp['run']['wallet']['have']);
            $this->assertSame($left, $shop['restock']['left']);
            $this->assertSame([$before['cards'][0]['no'], true], [$shop['cards'][0]['no'], $shop['cards'][0]['sold']]);
            $this->assertSame([$before['perks'][0]['id'], true], [$shop['perks'][0]['id'], $shop['perks'][0]['sold']]);
            foreach ([1, 2] as $i) {
                $this->assertNotContains($shop['cards'][$i]['no'], $shown, 'never a card shown here before');
                $this->assertSame($cur['cards'][$i]['price'], $shop['cards'][$i]['price'], 'a Member for a Member, a Live for a Live');
                $this->assertNotEmpty($shop['cards'][$i]['legal']);
            }
            $this->assertNotSame($cur['perks'][1]['id'], $shop['perks'][1]['id']);
            $this->assertFalse($shop['perks'][1]['sold']);
            $this->assertNotSame($cur['tool']['tool'], $shop['tool']['tool']);
            $this->assertSame([$cur['remove'], $cur['reroll']], [$shop['remove'], $shop['reroll']]);
            $shown = array_merge($shown, array_column($shop['cards'], 'no'));
            $cur = $shop;
        }
        $no = $this->act($cred, 'shop_restock');
        $this->assertSame([false, 'item_invalid'], [$no['success'], $no['code']]);
        $this->assertSame($cur, \apiTourState($cred)['run']['shop'], 'a refusal changes nothing');
        // What the restocked shelf shows is what is bought.
        $this->assertTrue(\apiTourShopBuy($cred + ['stop' => 0, 'item' => 'card1', 'replace_index' => $cur['cards'][1]['suggest']])['success']);
        $this->assertContains($cur['cards'][1]['no'], $this->tourRun($cred)['deck']['main']);
    }

    public function testARestockNeedsMedalsAShopAndAnUnsoldCard(): void
    {
        $cred = $this->runWith(['shop', 'boss'], [], [], 25);
        $this->assertSame('stage_mismatch', $this->act($cred, 'shop_restock', 1)['code']);
        $shop = $this->here($cred)['shop'];
        $this->assertSame('medals_short', $this->act($cred, 'shop_restock')['code']);
        $this->assertSame($shop, \apiTourState($cred)['run']['shop']);
        $run = $this->tourRun($cred);
        $run['shop']['bought'] = ['card0' => true, 'card1' => true, 'card2' => true];
        $this->assertSame(0, \tourShopRestockTerms($run)['left']);
    }

    public function testACardOfferIsRerolledForMedals(): void
    {
        $cred = $this->runWith(['sprint', 'boss'], [], [], 100);
        $this->assertSame('stage_mismatch', $this->act($cred, 'draft_reroll')['code']);
        $this->here($cred);
        $this->tourPlayStop($cred, true);
        $run = \apiTourState($cred)['run'];
        $have = $run['wallet']['have'];
        $seen = $run['draft'];
        $shown = $seen['offer'];
        $this->assertSame(['left' => 2, 'price' => 30], $seen['again']);
        foreach ([1, 0] as $n => $left) {
            $run = $this->act($cred, 'draft_reroll')['run'];
            $this->assertSame([$left, $have - 30 * ($n + 1)], [$run['draft']['again']['left'], $run['wallet']['have']]);
            $this->assertSame([], array_intersect($shown, $run['draft']['offer']), 'never a card shown here before');
            $seen = $run['draft'];
            $shown = array_merge($shown, $seen['offer']);
        }
        $this->assertSame('item_invalid', $this->act($cred, 'draft_reroll')['code']);
        $this->assertTrue(\apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0, 'replace_index' => $seen['suggest'][0]])['success']);
    }

    public function testTheIntermissionSellsRerollsOnceNoneIsHeld(): void
    {
        $base = ['seed' => 'X', 'status' => 'active', 'stage' => 'mod', 'leg' => 0, 'mod' => ['leg' => 0, 'rolls' => 0], 'mod_rerolls' => 1,
            'wallet' => ['earned' => 100, 'spent' => 0, 'advance' => 0], 'deck' => $this->tourRun($this->runWith(['boss']))['deck'], 'mods' => []];
        $run = $base;
        \tourRunModReroll($run, 0);
        $this->assertSame([0, 100, 1], [$run['mod_rerolls'], \tourRunWallet($run), $run['mod']['rolls']]);
        \tourRunModReroll($run, 0);
        \tourRunModReroll($run, 0);
        $this->assertSame([0, 10, 3], [$run['mod_rerolls'], \tourRunWallet($run), $run['mod']['rolls']]);
        $this->assertSame(0, \tourModRerollTerms($run)['left']);
        // "No rerolls" (Spotlight) sells none; the ones a relic gives still work.
        $run = ['spotlight' => ['no_reroll']] + $base;
        \tourRunModReroll($run, 0);
        try {
            \tourRunModReroll($run, 0);
            $this->fail('no reroll is for sale');
        } catch (\TourFail $e) {
            $this->assertSame('pick_invalid', $e->tourCode);
        }
        // Second Look: the first one of each Intermission is free and spends nothing the run holds.
        $run = ['perks' => ['second_look']] + $base;
        \tourRunModReroll($run, 0);
        $this->assertSame([1, 100], [$run['mod_rerolls'], \tourRunWallet($run)]);
        \tourRunModReroll($run, 0);
        $this->assertSame([0, 100], [$run['mod_rerolls'], \tourRunWallet($run)]);
        $run['leg'] = 1;
        $this->assertTrue(\tourRerollLook($run));
    }

    public function testSecondLookIsSoldAtEveryShopAndWorksOncePerStop(): void
    {
        $cred = $this->runWith(['shop', 'gacha', 'studio', 'shop', 'boss']);
        $shop = $this->here($cred)['shop'];
        $row = array_column($shop['perks'], null, 'item')['look'];
        $this->assertSame(['item' => 'look', 'id' => 'second_look', 'price' => TOUR_LOOK_PRICE, 'sold' => false], $row);
        $run = \apiTourShopBuy($cred + ['stop' => 0, 'item' => 'look'])['run'];
        $this->assertSame([['second_look'], 380], [$run['perks'], $run['wallet']['have']]);
        $this->assertSame(['price' => 0, 'look' => true, 'left' => 2], $run['shop']['restock']);
        $run = $this->act($cred, 'shop_restock')['run'];
        $this->assertSame([380, 30], [$run['wallet']['have'], $run['shop']['restock']['price']], 'free once here');
        \apiTourShopLeave($cred + ['stop' => 0]);

        $gacha = $this->here($cred)['gacha'];
        $this->assertSame([0, false], [$gacha['price'], isset($gacha['look'])], 'the first roll is free anyway');
        $run = $this->act($cred, 'gacha_roll', 1)['run'];
        $this->assertSame([0, true], [$run['gacha']['price'], $run['gacha']['look'] ?? false]);
        $run = $this->act($cred, 'gacha_roll', 1)['run'];
        $this->assertSame([380, 40], [$run['wallet']['have'], $run['gacha']['price']]);
        \apiTourShopLeave($cred + ['stop' => 1]);

        $this->assertTrue($this->here($cred)['studio']['look']);
        $run = $this->act($cred, 'studio_roll', 2)['run'];
        $this->assertSame([380, 25], [$run['wallet']['have'], $run['studio']['price']]);
        \apiTourShopLeave($cred + ['stop' => 2]);

        $shop = $this->here($cred)['shop'];
        $this->assertTrue($shop['restock']['look']);
        $this->assertTrue(array_column($shop['perks'], null, 'item')['look']['sold'], 'one per Tour');
    }

    public function testSecondLookGoesBeforeATokenAndACharmBeforeBoth(): void
    {
        $cred = $this->runWith(['studio', 'boss'], ['reroll_token' => 1], ['second_look']);
        $this->here($cred);
        $run = $this->act($cred, 'studio_roll')['run'];
        $this->assertSame([1, true], [$run['meta']['rerolls'], $run['studio']['token'] ?? false], 'the token is kept for the next one');
        $stored = $this->tourRun($cred);
        $stored['charm'] = ['id' => 'riko', 'lv' => 3];
        $view = \tourRunStudioView($stored);
        $this->assertSame([0, false, false], [$view['price'], isset($view['token']), isset($view['look'])]);
        // Sketch Board makes shop rerolls cheaper, on top of the discount.
        $stored['charm'] = ['id' => 'rina', 'lv' => 1];
        $stored['meta']['reroll_deal'] = 1;
        $this->assertSame(10, \tourRerollPrice($stored, 30, \tourCharmP($stored, 'rina', 'pct')));
        $stored['charm']['lv'] = 3;
        $this->assertSame(0, \tourRerollPrice($stored, 30, \tourCharmP($stored, 'rina', 'pct')));
    }

    public function testEveryDiscountLevelMakesEveryRerollCheaper(): void
    {
        $prices = array_merge(array_column(TOUR_REROLL, 'price'), [TOUR_GRAFT_REROLL['price'], TOUR_PLAN_GACHA['price'], TOUR_PLAN_SHOP_REROLL]);
        foreach ($prices as $base) {
            $last = $base + 1;
            foreach ([0, 1, 2, 3] as $lv) {
                $price = \tourRerollPrice(['meta' => \tourMetaLevels(['reroll_deal' => $lv])], $base);
                $this->assertLessThan($last, $price, "$base at level $lv");
                $this->assertGreaterThan(0, $price);
                $last = $price;
            }
        }
        $cred = $this->runWith(['shop', 'boss'], ['reroll_deal' => 3]);
        $shop = $this->here($cred)['shop'];
        $this->assertSame([10, 15, 45], [$shop['restock']['price'], $shop['reroll']['price'], $shop['cards'][0]['price']], 'only rerolls are cheaper');
    }
}
