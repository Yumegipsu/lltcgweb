<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — the shop: what it shows, what a purchase costs and changes, what it refuses, leaving,
 * and the Tour Medal arithmetic (what a run has in hand, and what it keeps when it ends).
 *
 * The runs here stand in a shop from the start: their map is laid out by the test (shop, shop, boss)
 * and their wallet is filled in the stored document, since Medals are otherwise won in matches.
 */
final class TourShopTest extends TestCase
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

    private function fail200(array $resp, string $code): void
    {
        $this->assertFalse($resp['success'] ?? null, json_encode([$resp['success'] ?? null, $resp['code'] ?? null]));
        $this->assertSame($code, $resp['code'] ?? null);
        $this->assertArrayHasKey('run', $resp, "$code carries the run");
        $this->tourAssertCleanAnswer($resp);
    }

    /** A run standing in the first of two shops, with Medals in hand: [credentials, stored run]. */
    private function inShop(int $earned, int $advance = 0, int $stamina = 3, string $deck = 'muse'): array
    {
        $layers = [self::tourLayer(['shop']), self::tourLayer(['shop']), self::tourLayer(['boss'])];
        return $this->tourNewOnMap(['deck' => $deck], $layers, static function (array &$run) use ($earned, $advance, $stamina): void {
            $run['wallet'] = ['advance' => $advance, 'earned' => $earned, 'spent' => 0];
            $run['stamina'] = $stamina;
        });
    }

    /** Leave the shop the run is in and step onto the single node behind it: the run view. */
    private function leaveAndStepOn(array $cred): array
    {
        $resp = \apiTourShopLeave($cred + ['stop' => $this->tourRun($cred)['stop']]);
        $this->assertTrue($resp['success']);
        $this->assertSame('route', $resp['run']['stage']);
        return $this->tourRoute($cred, 0)['run'];
    }

    private function buy(array $cred, string $item, array $extra = []): array
    {
        return \apiTourShopBuy($cred + ['stop' => $this->tourRun($cred)['stop'], 'item' => $item] + $extra);
    }

    public function testWhatAShopShows(): void
    {
        [$cred, $run] = $this->inShop(0);
        $this->assertSame(['shop', 0, [0]], [$run['stage'], $run['stop'], $run['path']]);
        $this->assertSame(['stop' => 0, 'bought' => []], $run['shop']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['index' => 0, 'kind' => 'shop', 'venue' => 'shop', 'state' => 'current'], $view['stops'][0]);
        $this->assertSame(['id' => '0-0', 'index' => 0, 'lane' => 0, 'kind' => 'shop', 'venue' => 'shop', 'next' => [0], 'state' => 'current'], $view['map']['layers'][0][0]);
        $this->assertNull($view['route']);
        $this->assertNull($view['draft']);

        $shop = $view['shop'];
        $stock = $run['plan']['stops'][0]['stock'];
        $this->assertSame(['stop', 'bought', 'cards', 'perks', 'stamina', 'tool', 'reroll', 'remove', 'restock'], array_keys($shop));
        $this->assertSame(0, $shop['stop']);
        $this->assertSame([], $shop['bought']);
        $this->assertSame(['card0', 'card1', 'card2'], array_column($shop['cards'], 'item'));
        $this->assertSame(array_column($stock['cards'], 'no'), array_column($shop['cards'], 'no'));
        $this->assertSame([45, 45, 55], array_column($shop['cards'], 'price'));
        $map = \tourCardMap();
        foreach ($shop['cards'] as $i => $card) {
            $this->assertSame(['item', 'no', 'price', 'sold', 'legal', 'suggest'], array_keys($card));
            $this->assertFalse($card['sold']);
            $this->assertNotEmpty($card['legal']);
            $this->assertContains($card['suggest'], $card['legal']);
            foreach ($card['legal'] as $idx) {
                $this->assertSame($map[$card['no']]['card_type'], $map[$run['deck']['main'][$idx]]['card_type'], 'a card replaces one of its own type');
            }
            $this->assertSame($i === 2, \tourCardIsLive($map[$card['no']]));
        }
        $this->assertSame(['perk0', 'perk1', 'look'], array_column($shop['perks'], 'item'));
        $this->assertSame(array_merge(array_column($stock['perks'], 'id'), [TOUR_LOOK_PERK]), array_column($shop['perks'], 'id'));
        foreach ($shop['perks'] as $perk) {
            $this->assertSame(['item', 'id', 'price', 'sold'], array_keys($perk));
            $this->assertSame(\TOUR_PLAN_PERKS[$perk['id']] ?? TOUR_LOOK_PRICE, $perk['price']);
            $this->assertFalse($perk['sold']);
        }
        // Stamina is full: there is nothing to refill.
        $this->assertSame(['item' => 'stamina', 'price' => 50, 'sold' => true], $shop['stamina']);
        // The stock list of the plan itself is never sent.
        $this->assertStringNotContainsString('"stock"', json_encode($view));
        $this->assertSame($shop, \tourRunShopView($run));

        // No shop outside the shop stage.
        foreach (['route', 'ready', 'draft', 'match', 'done'] as $stage) {
            $this->assertNull(\tourRunShopView(['stage' => $stage] + $run), $stage);
        }
        $this->assertNull(\tourRunShopView(['status' => 'abandoned'] + $run));
    }

    /** Item 3: too few Medals, and items that are not for sale. Nothing is charged or changed. */
    public function testRefusals(): void
    {
        [$cred, $run] = $this->inShop(44, 0, 3);
        $unchanged = function () use ($cred, $run): void {
            $now = $this->tourRun($cred);
            $this->assertSame([$run['seq'], $run['wallet'], $run['deck'], $run['perks'], $run['shop'], $run['stamina'], $run['swaps']],
                [$now['seq'], $now['wallet'], $now['deck'], $now['perks'], $now['shop'], $now['stamina'], $now['swaps']], 'nothing was changed or saved');
        };
        $view = \tourRunShopView($run);
        $ok = $view['cards'][0]['suggest'];

        // 44 Medals buy nothing here (the cheapest item costs 45).
        foreach (['card0', 'card1', 'card2', 'perk0', 'perk1'] as $item) {
            $resp = $this->buy($cred, $item, ['replace_index' => $ok]);
            $this->fail200($resp, 'medals_short');
            $this->assertSame(44, $resp['run']['wallet']['have']);
            $this->assertSame('shop', $resp['run']['stage']);
        }
        // The price is checked before the place in the deck.
        $this->fail200($this->buy($cred, 'card0', ['replace_index' => -1]), 'medals_short');
        // Things the shop does not have. Stamina is full, so the refill is not for sale either.
        foreach (['card3', 'perk2', 'card', 'CARD0', 'opening_act', 'x', '', ' stamina', 0, null, ['card0']] as $item) {
            $this->fail200($this->buy($cred, 'x', ['item' => $item]), 'item_invalid');
        }
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 0]), 'item_invalid');
        $this->fail200($this->buy($cred, 'stamina'), 'item_invalid');
        // Another layer than the shop's, or none.
        foreach ([1, 2, -1, 99, 'x', null] as $stop) {
            $this->fail200(\apiTourShopBuy($cred + ['stop' => $stop, 'item' => 'card0', 'replace_index' => $ok]), 'stage_mismatch');
            $this->fail200(\apiTourShopLeave($cred + ['stop' => $stop]), 'stage_mismatch');
        }
        $this->fail200(\apiTourShopBuy($cred + ['item' => 'card0', 'replace_index' => $ok]), 'stage_mismatch');
        $this->fail200(\apiTourShopLeave($cred), 'stage_mismatch');
        // A shop is not a match and has no draft or route choice.
        $this->fail200(\apiTourMatchStart($cred), 'stage_mismatch');
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 0, 'pick' => -1]), 'stage_mismatch');
        $this->fail200(\apiTourRoutePick($cred + ['stop' => 0, 'lane' => 1]), 'stage_mismatch');
        $unchanged();
    }

    /** Item 3: a card costs its price once, replaces one legal deck card and keeps the deck legal. */
    public function testBuyingACard(): void
    {
        [$cred, $run] = $this->inShop(200);
        $shop = \tourRunShopView($run);
        $card = $shop['cards'][0];
        $live = $shop['cards'][2];
        $map = \tourCardMap();
        $this->assertTrue(\tourCardIsMember($map[$card['no']]));

        // A place a Member cannot take: a Live's, outside the deck, or none named.
        $liveIndex = $live['legal'][0];
        $before = $run;
        foreach ([$liveIndex, -1, 60, 999, 'x', null] as $bad) {
            $resp = $this->buy($cred, 'card0', ['replace_index' => $bad]);
            $this->fail200($resp, 'replace_invalid');
            $this->assertSame(200, $resp['run']['wallet']['have'], 'nothing was charged');
            $this->assertFalse($resp['run']['shop']['cards'][0]['sold']);
        }
        $this->fail200($this->buy($cred, 'card0'), 'replace_invalid');
        $this->fail200($this->buy($cred, 'card2', ['replace_index' => $card['suggest']]), 'replace_invalid');
        $now = $this->tourRun($cred);
        $this->assertSame([$before['seq'], $before['deck'], $before['wallet']], [$now['seq'], $now['deck'], $now['wallet']]);

        // The purchase.
        $at = $card['suggest'];
        $resp = $this->buy($cred, 'card0', ['replace_index' => $at]);
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $view = $resp['run'];
        $this->assertSame(['have' => 155, 'earned' => 200, 'spent' => 45, 'advance' => 0], $view['wallet']);
        $this->assertSame(155, $view['bank']['amount']);
        $this->assertSame('shop', $view['stage'], 'buying does not leave the shop');
        $this->assertSame([true, false, false], array_column($view['shop']['cards'], 'sold'));
        $this->assertSame(['card0'], $view['shop']['bought']);
        $after = $this->tourRun($cred);
        $diff = array_keys(array_diff_assoc($after['deck']['main'], $before['deck']['main']));
        $this->assertSame([$at], $diff, 'exactly one deck card was replaced');
        $this->assertSame($card['no'], $after['deck']['main'][$at]);
        $this->assertSame($before['deck']['energy'], $after['deck']['energy']);
        $this->assertSame([['stop' => 0, 'in' => $card['no'], 'out' => $before['deck']['main'][$at], 'index' => $at]], $after['swaps']);
        $this->assertSame($after['swaps'], $view['swaps']);
        $this->assertSame(['stop' => 0, 'bought' => ['card0' => true]], $after['shop']);
        $check = \tcgValidateDeckLists($after['deck']['main'], $after['deck']['energy'], $map, null);
        $this->assertTrue($check['valid'], json_encode($check['errors'] ?? null));
        $this->assertNotContains($at, [$view['shop']['cards'][1]['suggest']], 'the card just bought is not the one suggested to replace next');

        // The same request again: the card is sold, nothing more is charged.
        foreach ([$at, $card['legal'][1]] as $index) {
            $again = $this->buy($cred, 'card0', ['replace_index' => $index]);
            $this->fail200($again, 'item_invalid');
            $this->assertSame(155, $again['run']['wallet']['have']);
        }
        $this->assertSame([$after['seq'], $after['deck'], $after['swaps']], [$this->tourRun($cred)['seq'], $this->tourRun($cred)['deck'], $this->tourRun($cred)['swaps']]);

        // The Live goes over a Live; the other Member over the first one bought, if the player says so.
        $resp = $this->buy($cred, 'card2', ['replace_index' => $liveIndex]);
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->assertSame(115, $resp['run']['wallet']['have'], 'after the first card the others cost 30% less');
        $resp = $this->buy($cred, 'card1', ['replace_index' => $at]);
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->assertSame(['have' => 85, 'earned' => 200, 'spent' => 115, 'advance' => 0], $resp['run']['wallet']);
        $this->assertSame([true, true, true], array_column($resp['run']['shop']['cards'], 'sold'));
        $this->assertSame(['card0', 'card2', 'card1'], $resp['run']['shop']['bought'], 'what was bought here, in the order it was bought');
        $end = $this->tourRun($cred);
        $this->assertSame($shop['cards'][1]['no'], $end['deck']['main'][$at]);
        $this->assertSame($live['no'], $end['deck']['main'][$liveIndex]);
        $this->assertCount(3, $end['swaps']);
        $this->assertSame($card['no'], $end['swaps'][2]['out'], 'the swap list says what each card replaced');
        $check = \tcgValidateDeckLists($end['deck']['main'], $end['deck']['energy'], $map, null);
        $this->assertTrue($check['valid'], json_encode($check['errors'] ?? null));
    }

    /** A card that would make the deck illegal is refused by the deck check itself, whatever "legal" says. */
    public function testACardPurchaseNeverLeavesAnIllegalDeck(): void
    {
        [$cred, $run] = $this->inShop(200);
        $doc = $run;
        $main = $doc['deck']['main'];
        // The fifth copy of a card the deck holds four times.
        $counts = array_count_values($main);
        arsort($counts);
        $four = (string)array_key_first($counts);
        $this->assertSame(4, $counts[$four]);
        $other = null;
        foreach ($main as $idx => $no) {
            if ($no !== $four && \tourCardIsMember(\tourCardMap()[$no]) === \tourCardIsMember(\tourCardMap()[$four])) {
                $other = $idx;
                break;
            }
        }
        $this->assertNotNull($other);
        try {
            \tourRunSwapIn($doc, 0, $four, $other, [$other]);
            $this->fail('a fifth copy');
        } catch (\TourFail $e) {
            $this->assertSame('replace_invalid', $e->tourCode);
        }
        $this->assertSame($run['deck'], $doc['deck']);
        $this->assertSame([], $doc['swaps']);
        // tourRunSwapOptions says the same: a card the deck is full of may only replace its own copies.
        [$legal] = \tourRunSwapOptions($doc, [$four]);
        $this->assertSame(array_keys($main, $four, true), $legal[0]);
    }

    /** Item 3: a run upgrade is owned afterwards, cannot be bought twice, and shows sold in a later shop. */
    public function testBuyingRunUpgrades(): void
    {
        [$cred, $run] = $this->inShop(100, 60);
        $shop = \tourRunShopView($run);
        [$a, $b] = $shop['perks'];
        $this->assertSame(160, \tourRunWallet($run));

        $resp = $this->buy($cred, 'perk1');
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $view = $resp['run'];
        $this->assertSame([$b['id']], $view['perks']);
        $this->assertSame(['have' => 160 - $b['price'], 'earned' => 100, 'spent' => $b['price'], 'advance' => 60], $view['wallet']);
        $this->assertSame([false, true, false], array_column($view['shop']['perks'], 'sold'));
        $this->assertSame(['perk1'], $view['shop']['bought']);
        $this->assertSame('shop', $view['stage']);
        $stored = $this->tourRun($cred);
        $this->assertSame([$b['id']], $stored['perks']);
        $this->assertSame(['perk1' => true], $stored['shop']['bought']);
        $this->assertSame($run['deck'], $stored['deck'], 'an upgrade does not touch the deck');

        // Again: sold. A replace_index sent along changes nothing about that.
        $again = $this->buy($cred, 'perk1', ['replace_index' => 0]);
        $this->fail200($again, 'item_invalid');
        $this->assertSame($view['wallet'], $again['run']['wallet']);
        $this->assertSame([$b['id']], $this->tourRun($cred)['perks']);

        // The other one. 160 Medals pay for any two of the three (70 + 60 at most).
        $resp = $this->buy($cred, 'perk0');
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->assertSame([$b['id'], $a['id']], $resp['run']['perks']);
        $left = 160 - $a['price'] - $b['price'];
        $this->assertSame($left, $resp['run']['wallet']['have']);
        $this->assertSame([true, true, false], array_column($resp['run']['shop']['perks'], 'sold'));

        // The next shop stocks two of the three upgrades: the ones the run owns are sold there.
        $view = $this->leaveAndStepOn($cred);
        $this->assertSame(['shop', 1], [$view['stage'], $view['stop']]);
        $this->assertSame(['stop' => 1, 'bought' => []], $this->tourRun($cred)['shop'], 'a new shop, nothing bought there yet');
        $this->assertSame([], $view['shop']['bought'], 'an upgrade owned from before is sold here, but was not bought here');
        $this->assertSame([$b['id'], $a['id']], $view['perks'], 'upgrades last the run');
        $owned = 0;
        foreach ($view['shop']['perks'] as $perk) {
            $has = in_array($perk['id'], [$a['id'], $b['id']], true);
            $this->assertSame($has, $perk['sold'], $perk['id']);
            $owned += $has ? 1 : 0;
            $resp = $this->buy($cred, $perk['item']);
            if ($has) {
                $this->fail200($resp, 'item_invalid');
            } elseif ($perk['price'] > $left) {
                $this->fail200($resp, 'medals_short');
            } else {
                $this->assertTrue($resp['success']);
                $left -= $perk['price'];
            }
        }
        $this->assertGreaterThanOrEqual(1, $owned, 'two of three upgrades are stocked, the run owns two');
        $this->assertSame($left, $this->tourRun($cred)['wallet']['advance'] + 100 - $this->tourRun($cred)['wallet']['spent']);
        $this->assertSame(array_values(array_unique($this->tourRun($cred)['perks'])), $this->tourRun($cred)['perks'], 'no upgrade is held twice');

        foreach (\TOUR_PLAN_PERKS as $id => $price) {
            $this->assertSame(in_array($id, $this->tourRun($cred)['perks'], true), \tourRunHasPerk($this->tourRun($cred), $id));
        }
        $this->assertFalse(\tourRunHasPerk([], 'opening_act'));
    }

    /** Item 3: the Stamina refill: +1, once per shop, not for sale at full Stamina. */
    public function testStaminaRefill(): void
    {
        [$cred, $run] = $this->inShop(200, 0, 1);
        $this->assertSame(['item' => 'stamina', 'price' => 50, 'sold' => false], \tourRunShopView($run)['stamina']);
        $resp = $this->buy($cred, 'stamina');
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->assertSame([2, 3, 150, 50], [$resp['run']['stamina'], $resp['run']['stamina_max'], $resp['run']['wallet']['have'], $resp['run']['wallet']['spent']]);
        $this->assertTrue($resp['run']['shop']['stamina']['sold'], 'one refill per shop');
        $again = $this->buy($cred, 'stamina');
        $this->fail200($again, 'item_invalid');
        $this->assertSame([2, 150], [$again['run']['stamina'], $again['run']['wallet']['have']]);

        // The next shop sells one more; then Stamina is full and the one after would not.
        $this->assertSame(['stamina'], $again['run']['shop']['bought']);
        $view = $this->leaveAndStepOn($cred);
        $this->assertSame([1, false], [$view['stop'], $view['shop']['stamina']['sold']]);
        $resp = $this->buy($cred, 'stamina');
        $this->assertTrue($resp['success']);
        $this->assertSame([3, 100, 100], [$resp['run']['stamina'], $resp['run']['wallet']['have'], $resp['run']['bank']['amount']]);

        $doc = $this->tourRun($cred);
        $doc['shop']['bought'] = [];
        $this->assertTrue(\tourRunShopView($doc)['stamina']['sold'], 'full Stamina: sold out, also in a shop where none was bought');
        try {
            \tourRunShopBuy($doc, 1, 'stamina', -1);
            $this->fail('a refill at full Stamina');
        } catch (\TourFail $e) {
            $this->assertSame('item_invalid', $e->tourCode);
        }
        $this->assertSame([3, 100], [$doc['stamina'], $doc['wallet']['spent']]);
        // With the Stamina upgrade (4 at most) a refill at 3 is for sale and stops at 4.
        $doc['stamina_max'] = 4;
        $this->assertFalse(\tourRunShopView($doc)['stamina']['sold']);
        \tourRunShopBuy($doc, 1, 'stamina', -1);
        $this->assertSame([4, 150], [$doc['stamina'], $doc['wallet']['spent']]);
    }

    /** Item 3: leaving moves the run on; a repeat is harmless; nothing can be bought afterwards. */
    public function testLeaving(): void
    {
        [$cred, $run] = $this->inShop(300, 0, 2);
        $resp = \apiTourShopLeave($cred + ['stop' => 0]);
        $this->assertTrue($resp['success']);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $view = $resp['run'];
        // The way on is chosen on the map, also when there is one way only.
        $this->assertSame(['route', 1, 0], [$view['stage'], $view['stop'], $view['attempt']]);
        $this->assertSame(['stop' => 1, 'options' => [0]], $view['route']);
        $this->assertNull($view['shop']);
        $this->assertNull($this->tourRun($cred)['shop']);
        $this->assertSame(['done', 'open', 'ahead'], array_map(static fn(array $l): string => $l[0]['state'], $view['map']['layers']));
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 0, 'item' => 'stamina']), 'stage_mismatch');
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 1, 'item' => 'stamina']), 'stage_mismatch');
        $this->assertTrue(\apiTourShopLeave($cred + ['stop' => 0])['success'], 'a repeat while the way on is chosen');
        $view = $this->tourRoute($cred, 0)['run'];
        $this->assertSame(['shop', 1, 0], [$view['stage'], $view['stop'], $view['attempt']]);
        $this->assertSame(['visited', 'current', 'locked'], array_column($view['stops'], 'state'));
        $this->assertSame(['done', 'current', 'ahead'], array_map(static fn(array $l): string => $l[0]['state'], $view['map']['layers']));
        $this->assertArrayNotHasKey('won', $view['map']['layers'][0][0]);
        $this->assertSame(300, $view['wallet']['have'], 'leaving costs nothing');
        $this->assertNull($view['last_result'], 'a shop is not a result');
        $stored = $this->tourRun($cred);
        $this->assertSame([0, 0], $stored['path']);
        $this->assertSame([], $stored['results']);

        // The first shop again: leaving it once more is not an error and changes nothing; buying there is refused.
        $again = \apiTourShopLeave($cred + ['stop' => 0]);
        $this->assertTrue($again['success']);
        $this->assertSame([1, 'shop', $stored['seq']], [$again['run']['stop'], $again['run']['stage'], $this->tourRun($cred)['seq']]);
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 0, 'item' => 'stamina']), 'stage_mismatch');
        $this->assertSame(2, $this->tourRun($cred)['stamina']);

        // Out of the last shop: the last node behind it is stepped onto at once.
        $view = \apiTourShopLeave($cred + ['stop' => 1])['run'];
        $this->assertSame(['ready', 2, 'boss'], [$view['stage'], $view['stop'], $view['stops'][2]['kind']]);
        $this->assertNull($view['shop']);
        $this->assertNull($this->tourRun($cred)['shop']);
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 2, 'item' => 'stamina']), 'stage_mismatch');
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 1, 'item' => 'stamina']), 'stage_mismatch');
        $this->fail200(\apiTourShopLeave($cred + ['stop' => 2]), 'stage_mismatch');
        $this->assertTrue(\apiTourShopLeave($cred + ['stop' => 1])['success'], 'a repeat for a shop that is behind');
        $this->assertSame([2, 300], [$this->tourRun($cred)['stamina'], \tourRunWallet($this->tourRun($cred))]);
        $this->tourStart($cred);
    }

    /** Item 3: Medals in hand, and Medals kept: what was earned minus what was spent beyond the advance. */
    public function testWalletAndBankArithmetic(): void
    {
        // [advance, earned, spent] => [in hand, kept]
        $rows = [
            [[0, 0, 0], [0, 0]],
            [[60, 0, 0], [60, 0]],
            [[60, 0, 45], [15, 0]],
            [[60, 0, 60], [0, 0]],
            [[60, 100, 0], [160, 100]],
            [[60, 100, 30], [130, 100]],
            [[60, 100, 60], [100, 100]],
            [[60, 100, 61], [99, 99]],
            [[60, 100, 105], [55, 55]],
            [[60, 100, 160], [0, 0]],
            [[0, 100, 45], [55, 55]],
            [[0, 265, 0], [265, 265]],
            [[20, 50, 70], [0, 0]],
            // A document that says more was spent than there was keeps nothing and owes nothing.
            [[0, 10, 50], [0, 0]],
            [[40, 10, 90], [0, 0]],
        ];
        foreach ($rows as [[$advance, $earned, $spent], [$have, $kept]]) {
            $run = ['status' => 'active', 'wallet' => ['advance' => $advance, 'earned' => $earned, 'spent' => $spent]];
            $label = json_encode($run['wallet']);
            $this->assertSame($have, \tourRunWallet($run), "in hand $label");
            $this->assertSame($kept, \tourRunBankAmount($run), "kept $label");
            $this->assertLessThanOrEqual($earned, \tourRunBankAmount($run), "$label: the advance itself is never kept");
            $this->assertLessThanOrEqual(\tourRunWallet($run), \tourRunBankAmount($run), "$label: never more than is in hand");
        }
        $this->assertSame([0, 0], [\tourRunWallet([]), \tourRunBankAmount([])]);
        $this->assertSame([0, 0], [\tourRunWallet(['wallet' => 'x']), \tourRunBankAmount(['wallet' => null])]);

        // The same through a run: 40 Medals in advance and 100 earned, 115 spent in the shop.
        [$cred, $run] = $this->inShop(100, 40, 2);
        $shop = \tourRunShopView($run);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['have' => 140, 'earned' => 100, 'spent' => 0, 'advance' => 40], $view['wallet']);
        $this->assertSame(100, $view['bank']['amount']);
        $view = $this->buy($cred, 'card0', ['replace_index' => $shop['cards'][0]['suggest']])['run'];
        $this->assertSame([95, 95], [$view['wallet']['have'], $view['bank']['amount']], 'the advance is spent first: 45 takes the 40 and 5 of what was earned');
        $view = $this->buy($cred, 'stamina')['run'];
        $this->assertSame([45, 45, 95], [$view['wallet']['have'], $view['bank']['amount'], $view['wallet']['spent']]);
    }

    /** What the run keeps is fixed when it ends: here in the middle of a shop. */
    public function testBankIsFixedWhenTheRunEnds(): void
    {
        [$cred, $run] = $this->inShop(100, 40, 2);
        $shop = \tourRunShopView($run);
        $this->buy($cred, 'card0', ['replace_index' => $shop['cards'][0]['suggest']]);
        $view = $this->buy($cred, 'stamina')['run'];
        $this->assertSame(['have' => 45, 'earned' => 100, 'spent' => 95, 'advance' => 40], $view['wallet']);
        $this->assertSame(45, $view['bank']['amount']);
        $this->assertSame(0, $this->tourRun($cred)['bank']['amount'], 'while the run is active the stored amount is not set');

        $resp = \apiTourAbandon($cred);
        $this->assertSame(['abandoned', 'done'], [$resp['run']['status'], $resp['run']['stage']]);
        $this->assertSame(['amount' => 45, 'granted' => 0, 'balance' => null], $resp['run']['bank']);
        $this->assertNull($resp['run']['shop']);
        $stored = $this->tourRun($cred);
        $this->assertSame(['amount' => 45, 'granted' => 0, 'balance' => null], $stored['bank']);
        $this->assertSame('guest', $stored['coins']['state'], 'a guest run keeps nothing');
        // An ended run shows the amount it ended with, whatever the wallet says afterwards.
        $stored['wallet']['spent'] = 0;
        $this->assertSame(45, \tourRunView($stored)['bank']['amount']);
        $this->fail200($this->buy($cred, 'perk0'), 'stage_mismatch');
    }
}
