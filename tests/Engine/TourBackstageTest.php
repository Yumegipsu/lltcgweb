<?php

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: runs of several maps, the Backstage stop between two maps, and the changes a run makes
 * to its own cards there.
 */
final class TourBackstageTest extends TestCase
{
    use TourTestKit;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
    }

    protected function setUp(): void
    {
        putenv('TCG_TOUR_MAPS=3');
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        putenv('TCG_TOUR_MAPS=1');
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    /** A run on maps of one boss each: [credentials, stored run]. */
    private function shortRun(?callable $patch = null): array
    {
        return $this->tourNewOnMap(['deck' => 'muse'], [self::tourLayer(['boss'])], static function (array &$run) use ($patch): void {
            $run['later'] = [$run['plan']['layers'], $run['plan']['layers']];
            if ($patch !== null) {
                $patch($run);
            }
        });
    }

    public function testLaterMapsKeepTheShapeAndAreHarder(): void
    {
        $rank = ['easy' => 0, 'normal' => 1, 'hard' => 2];
        $this->assertSame(TOUR_PLAN_LAYERS, \tourPlanMapLayers(0));
        for ($m = 1; $m < TOUR_MAPS; $m++) {
            $prev = \tourPlanMapLayers($m - 1);
            foreach (\tourPlanMapLayers($m) as $i => $row) {
                $this->assertSame($prev[$i]['width'], $row['width']);
                $this->assertGreaterThanOrEqual($rank[$prev[$i]['cpu']], $rank[$row['cpu']]);
                $this->assertGreaterThanOrEqual($prev[$i]['upgrades'], $row['upgrades']);
                $this->assertGreaterThanOrEqual(count($prev[$i]['stage']), count($row['stage']));
                $this->assertArrayNotHasKey('encore', $row['types'] ?? []);
                if (isset($row['types'])) {
                    $this->assertSame(100, array_sum($row['types']));
                }
            }
        }
    }

    public function testTheFirstMapOfACodeIsUnchangedAndLaterMapsDiffer(): void
    {
        $pool = \tourPoolLoad(1);
        $cards = \tcgLoadCardsData();
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $run = $this->tourRun($cred);
        $this->assertSame([0, 3], [$run['leg'], $run['legs']]);
        $this->assertCount(2, $run['later']);
        $first = \tourPlanBuild($run['seed'], $pool, $cards);
        $this->assertSame($first['layers'], $run['plan']['layers']);
        $second = \tourPlanBuild($run['seed'], $pool, $cards, null, 1);
        $this->assertSame($second['layers'], $run['later'][0], 'the same code always gives the same second map');
        $this->assertNotSame(json_encode($first['layers']), json_encode($second['layers']));
        foreach ($run['later'] as $layers) {
            $this->assertSame(['boss'], array_column($layers[count($layers) - 1], 'kind'));
            foreach ($layers as $row) {
                $this->assertNotContains('encore', array_column($row, 'kind'));
            }
        }
        $view = \apiTourState($cred)['run'];
        $this->assertSame([0, 3, [], TOUR_MOD_REROLLS, null], [$view['leg'], $view['legs'], $view['mods'], $view['mod_rerolls'], $view['backstage']]);
        $this->assertStringNotContainsString('"later"', json_encode($view), 'maps ahead are not sent');
    }

    public function testClearingAMapOpensBackstageAndTheThirdBossClearsTheRun(): void
    {
        [$cred] = $this->shortRun(static function (array &$run): void {
            $run['stamina'] = 2;
        });
        $this->tourPlayStop($cred, true);
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'mod', 0, 3], [$run['status'], $run['stage'], $run['leg'], $run['stamina']]);
        $this->assertSame(TOUR_BACKSTAGE_MEDALS + 30, $run['wallet']['earned']);
        $this->assertSame(TOUR_MOD_REROLLS + 1, $run['mod_rerolls']);

        $resp = \apiTourState($cred);
        $bs = $resp['run']['backstage'];
        $this->assertSame([0, 0, 1, TOUR_BACKSTAGE_MEDALS], [$bs['leg'], $bs['rolls'], $bs['stamina_delta'], $bs['medals_delta']]);
        $this->assertCount(TOUR_MOD_OFFER_CARDS, $bs['offer']);
        $map = \tourCardMap();
        $seen = [];
        foreach ($bs['offer'] as $row) {
            $this->assertSame($run['deck']['main'][$row['index']], $row['no']);
            $this->assertArrayNotHasKey($row['no'], $seen, 'three different cards');
            $seen[$row['no']] = true;
            $this->assertNotEmpty($row['mods']);
            $this->assertLessThanOrEqual(TOUR_MOD_OFFER_CHOICES, count($row['mods']));
            $member = \tourCardIsMember($map[$row['no']]);
            foreach ($row['mods'] as $mod) {
                $this->assertContains($mod['type'], $member ? ['blade', 'heart', 'discount'] : ['score', 'easier']);
            }
        }
        // No match can start from Backstage, and the stage checks hold.
        $this->assertSame('stage_mismatch', \apiTourMatchStart($cred + ['name' => 'Aki'])['code'] ?? null);
        $this->assertSame('stage_mismatch', \apiTourModPick($cred + ['leg' => 1, 'card' => 0, 'choice' => 0])['code'] ?? null);
        $this->assertSame('pick_invalid', \apiTourModPick($cred + ['leg' => 0, 'card' => 7, 'choice' => 0])['code'] ?? null);
        $this->assertSame('pick_invalid', \apiTourModPick($cred + ['leg' => 0, 'card' => 0, 'choice' => 5])['code'] ?? null);

        // A reroll gives another offer, the same one every time for the same run; it costs a reroll.
        $again = \apiTourModReroll($cred + ['leg' => 0]);
        $this->assertTrue($again['success'], json_encode($again['code'] ?? null));
        $this->assertSame([1, TOUR_MOD_REROLLS], [$again['run']['backstage']['rolls'], $again['run']['backstage']['rerolls']]);
        $this->assertSame(\tourRunModRoll($run, 1), $this->tourRun($cred)['mod']['offer']);
        $this->assertTrue(\apiTourModReroll($cred + ['leg' => 0])['success']);
        // None held any more: two are for sale, as far as the Medals go.
        $have = \tourRunWallet($this->tourRun($cred));
        $sold = 0;
        while (($more = \apiTourModReroll($cred + ['leg' => 0]))['success']) {
            $sold++;
            $this->assertSame($have - $sold * TOUR_REROLL['mod']['price'], $more['run']['wallet']['have']);
        }
        $this->assertSame(min(2, intdiv($have, TOUR_REROLL['mod']['price'])), $sold);
        $this->assertSame($sold === 2 ? 'pick_invalid' : 'medals_short', $more['code']);

        $offer = $this->tourRun($cred)['mod']['offer'];
        $picked = \apiTourModPick($cred + ['leg' => 0, 'card' => 1, 'choice' => 0]);
        $this->assertTrue($picked['success'], json_encode($picked['code'] ?? null));
        $view = $picked['run'];
        $this->assertSame([1, 0, 'ready', null], [$view['leg'], $view['stop'], $view['stage'], $view['backstage']]);
        $want = ['index' => $offer[1]['index'], 'no' => $offer[1]['no']] + $offer[1]['mods'][0];
        $this->assertEquals([$want], $view['mods']);
        $this->assertSame('current', $view['stops'][0]['state'], 'the first map\'s win is not shown on the second map');
        // A repeat of the pick for the map left behind changes nothing.
        $repeat = \apiTourModPick($cred + ['leg' => 0, 'card' => 0, 'choice' => 0]);
        $this->assertTrue($repeat['success']);
        $this->assertEquals([$want], $repeat['run']['mods']);

        // Map 2: its boss is required too (a loss is a retry), then Backstage, skipped this time.
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'ready', 1, 1], [$run['status'], $run['stage'], $run['attempt'], $run['leg']]);
        $this->tourPlayStop($cred, true);
        $this->assertSame('mod', $this->tourRun($cred)['stage']);
        $skip = \apiTourModPick($cred + ['leg' => 1, 'card' => -1]);
        $this->assertTrue($skip['success']);
        $this->assertSame([2, 'ready'], [$skip['run']['leg'], $skip['run']['stage']]);
        $this->assertCount(1, $skip['run']['mods']);

        $this->tourPlayStop($cred, true);
        $run = $this->tourRun($cred);
        $this->assertSame(['cleared', 'done', 2], [$run['status'], $run['stage'], $run['leg']]);
        $this->assertSame([0, 1, 1, 2], array_column($run['results'], 'leg'));
    }

    public function testAChangeIsOnTheCardInTheMatchAndLeavesWithTheCard(): void
    {
        $map = \tourCardMap();
        [$cred, $run] = $this->shortRun();
        $main = $run['deck']['main'];
        $memberAt = $liveAt = null;
        foreach ($main as $i => $no) {
            if ($memberAt === null && \tourCardIsMember($map[$no]) && intval($map[$no]['cost']) >= 4) {
                $memberAt = $i;
            }
            if ($liveAt === null && \tourCardIsLive($map[$no])) {
                $liveAt = $i;
            }
        }
        $member = $map[$main[$memberAt]];
        $live = $map[$main[$liveAt]];
        $need = (string)$live['required_hearts'][0]['color'];
        $count = static fn(array $hearts, string $color): int => array_sum(array_map(
            static fn(array $h): int => $h['color'] === $color ? intval($h['count']) : 0, $hearts));
        $this->tourPatchRun($cred, static function (array &$run) use ($memberAt, $liveAt, $main, $need): void {
            $run['mods'] = [
                ['index' => $memberAt, 'no' => $main[$memberAt], 'type' => 'discount', 'value' => 2, 'color' => ''],
                ['index' => $memberAt, 'no' => $main[$memberAt], 'type' => 'heart', 'value' => 1, 'color' => 'green'],
                ['index' => $liveAt, 'no' => $main[$liveAt], 'type' => 'score', 'value' => 1, 'color' => ''],
                ['index' => $liveAt, 'no' => $main[$liveAt], 'type' => 'easier', 'value' => 1, 'color' => $need],
            ];
        });
        $start = $this->tourStart($cred);
        $state = \loadGame($start['room_id']);
        $p1 = $state['players']['p1'];
        $all = array_merge($p1['main_deck'], $p1['hand'], $p1['success_lives'] ?? [], array_values(array_filter($p1['stage'] ?? [], 'is_array')));
        $changed = array_values(array_filter($all, static fn(array $c): bool => !empty($c['tour_mods'])));
        $this->assertCount(2, $changed, 'one instance per changed deck position, not every copy');
        foreach ($changed as $card) {
            if ($card['card_no'] === $main[$memberAt]) {
                $this->assertSame(intval($member['cost']) - 2, $card['cost']);
                $this->assertSame($count($member['hearts'], 'green') + 1, $count($card['hearts'], 'green'));
                $this->assertSame(['discount', 'heart'], array_column($card['tour_mods'], 'type'));
            } else {
                $this->assertSame($main[$liveAt], $card['card_no']);
                $this->assertSame(intval($live['score']) + 1, $card['score']);
                $this->assertSame($count($live['required_hearts'], $need) - 1, $count($card['required_hearts'], $need));
                $this->assertSame(\countRequiredHearts($live) - 1, \countRequiredHearts($card));
            }
        }
        foreach ($state['players']['p2'] as $zone) {
            $this->assertStringNotContainsString('tour_mods', json_encode($zone), 'the opponent has none');
        }

        // Swapping the changed card out of the deck takes its changes with it.
        $doc = $this->tourRun($cred);
        \tourRunSwapIn($doc, $doc['stop'], $main[$memberAt === 0 ? 1 : 0], $memberAt, [$memberAt]);
        $this->assertSame([$liveAt, $liveAt], array_column($doc['mods'], 'index'));
    }

    public function testACardTakesTwoChangesAtMostAndNeverTheSameKindTwice(): void
    {
        [, $run] = $this->shortRun();
        $map = \tourCardMap();
        foreach ($run['deck']['main'] as $i => $no) {
            if (\tourCardIsMember($map[$no])) {
                $run['mods'][] = ['index' => $i, 'no' => $no, 'type' => 'blade', 'value' => 1, 'color' => ''];
            }
        }
        for ($roll = 0; $roll < 6; $roll++) {
            foreach (\tourRunModRoll($run, $roll) as $row) {
                $this->assertNotContains('blade', array_column($row['mods'], 'type'));
            }
        }
        foreach ($run['deck']['main'] as $i => $no) {
            if (\tourCardIsMember($map[$no])) {
                $run['mods'][] = ['index' => $i, 'no' => $no, 'type' => 'heart', 'value' => 1, 'color' => 'red'];
            }
        }
        foreach (\tourRunModRoll($run, 0) as $row) {
            $this->assertTrue(\tourCardIsLive($map[$row['no']]), 'every Member is full: only Lives are offered');
        }
    }
}
