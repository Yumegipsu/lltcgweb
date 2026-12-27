<?php

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/** Live Tour: Matching Set (Workshop changes on more copies) and the opponent holding its Lives on turn 1. */
final class TourMatchingSetTest extends TestCase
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

    private function runAt(int $lv, array $body = []): array
    {
        [$cred] = $this->tourNewOnMap($body + ['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], [self::tourLayer(['workshop']), self::tourLayer(['boss'])],
            static function (array &$run) use ($lv): void {
                $run['meta'] = \tourMetaLevels(['matching_set' => $lv]);
                $run['wallet']['earned'] = 1000;
            });
        return $cred;
    }

    /** The first Member the deck holds at least $n copies of: its Workshop row. */
    private function rowWithCopies(array $view, int $n): array
    {
        foreach ($view['workshop']['cards'] as $row) {
            if (\tourCardIsMember(\tourCardMap()[$row['no']]) && count(array_keys($view['deck']['main'], $row['no'], true)) >= $n) {
                return $row;
            }
        }
        $this->fail('no Member with ' . $n . ' copies');
    }

    public function testEachLevelChangesMoreCopiesForOnePrice(): void
    {
        foreach ([0 => 1, 1 => 2, 2 => 3, 3 => 4] as $lv => $copies) {
            $this->tourFreshIp();
            $cred = $this->runAt($lv);
            $view = \apiTourState($cred)['run'];
            $row = $this->rowWithCopies($view, 4);
            $this->assertSame($copies, $row['mods'][0]['copies'] ?? 1, "level $lv");
            $after = \apiTourStopAct($cred + ['stop' => 0, 'act' => 'workshop', 'card' => $row['index'], 'choice' => 0])['run'];
            $this->assertCount($copies, $after['mods']);
            $this->assertCount($copies, array_unique(array_column($after['mods'], 'index')));
            $this->assertSame([$row['no']], array_values(array_unique(array_column($after['mods'], 'no'))));
            $this->assertSame([$row['mods'][0]['price'], 1], [$after['wallet']['spent'], $after['workshop']['bought']], 'one purchase');

            // A second change of the same copies lands on the same ones.
            $own = array_values(array_filter($after['workshop']['cards'], static fn(array $r): bool => $r['index'] === $row['index']))[0];
            $two = \apiTourStopAct($cred + ['stop' => 0, 'act' => 'workshop', 'card' => $own['index'], 'choice' => 0])['run'];
            $byIndex = array_count_values(array_column($two['mods'], 'index'));
            $this->assertSame(array_fill(0, $copies, 2), array_values($byIndex));

            // Every one of them is changed in the match.
            \apiTourShopLeave($cred + ['stop' => 0]);
            $p1 = \tourBuildRoom($this->tourRun($cred), \tcgLoadCardsData())['state']['players']['p1'];
            $changed = array_filter(array_merge($p1['hand'], $p1['main_deck'], array_filter(array_values($p1['stage']))), static fn(array $c): bool => count($c['tour_mods'] ?? []) === 2);
            $this->assertCount($copies, $changed);
        }
    }

    public function testCopiesThatCannotTakeTheChangeAreLeftOutAndOtherPrintingsCount(): void
    {
        $run = $this->tourRun($this->runAt(3));
        $view = \tourRunWorkshopView($run);
        $row = $this->rowWithCopies(['workshop' => $view, 'deck' => $run['deck']], 4);
        $at = array_keys($run['deck']['main'], $row['no'], true);
        $run['mods'] = [['index' => $at[1], 'no' => $row['no'], 'type' => 'blade', 'value' => 1, 'color' => '', 'leg' => 0]];
        $this->assertSame([$at[0], $at[2], $at[3]], \tourWorkshopTargets($run, $at[0], 'blade'));
        $this->assertCount(4, \tourWorkshopTargets($run, $at[0], 'heart'));
        // Another printing of the same card is a copy too.
        $run['mods'] = [];
        $run['deck']['main'][$at[2]] = $row['no'] . '+';
        $this->assertContains($at[2], \tourWorkshopTargets($run, $at[0], 'blade'));
    }

    public function testAtTheTopLevelACopyAddedLaterIsChangedToo(): void
    {
        foreach ([2 => 0, 3 => 1] as $lv => $more) {
            $this->tourFreshIp();
            $run = $this->tourRun($this->runAt($lv));
            $row = $this->rowWithCopies(['workshop' => \tourRunWorkshopView($run), 'deck' => $run['deck']], 4);
            $no = $row['no'];
            $at = array_keys($run['deck']['main'], $no, true);
            // Swap one copy out for another card, buy the change, then swap a copy back in.
            $other = null;
            foreach ($run['deck']['main'] as $c) {
                if ($c !== $no && \tourCardIsMember(\tourCardMap()[$c]) && count(array_keys($run['deck']['main'], $c, true)) < 4) {
                    $other = $c;
                    break;
                }
            }
            $this->assertNotNull($other);
            \tourRunSwapIn($run, 0, $other, $at[3], [$at[3]]);
            \tourRunWorkshopBuy($run, 0, $at[0], 0);
            $this->assertCount(3, $run['mods']);
            \tourRunSwapIn($run, 0, $no, $at[3], [$at[3]]);
            $this->assertCount(3 + $more, $run['mods'], "level $lv");
            if ($more) {
                $this->assertSame([$at[3], $no], [$run['mods'][3]['index'], $run['mods'][3]['no']]);
            }
        }
    }

    /** A Live phase of turn $turn in which the opponent has to choose. */
    private function liveSet(array $spot, int $turn, int $leg = 0): array
    {
        $this->tourFreshIp();
        $cred = $this->runAt(0, ['spotlight' => $spot]);
        \apiTourShopLeave($cred + ['stop' => 0]);
        $state = \tourBuildRoom(['leg' => $leg] + $this->tourRun($cred), \tcgLoadCardsData())['state'];
        $state = array_merge($state, ['status' => 'playing', 'phase' => 'live_set', 'turn' => $turn, 'first_player' => 'p2', 'active_player' => 'p2',
            'live_ready' => ['p1' => false, 'p2' => false], 'pending_prompt' => null]);
        $cards = array_merge($state['players']['p2']['main_deck'], $state['players']['p2']['hand']);
        $live = array_values(array_filter($cards, 'isLiveTypeCard'));
        $member = array_values(array_filter($cards, 'isMemberCard'));
        $state['players']['p2']['hand'] = [$live[0], $live[1], $member[0]];
        return [$state, $live[0]['instance_id'], $member[0]['instance_id']];
    }

    public function testTheOpponentPlacesOnlyMembersOnTurnOne(): void
    {
        [$state, $live, $member] = $this->liveSet([], 1);
        $this->assertTrue($state['tour']['cpu_holds_lives']);
        $out = \actionSetLiveCards($state, 'p2', ['card_ids' => [$live, $member]]);
        $this->assertSame([$member], array_column($out['players']['p2']['live_zone'], 'instance_id'));
        // Lives alone: nothing is placed and the match moves on.
        $out = \actionSetLiveCards($state, 'p2', ['card_ids' => [$live]]);
        $this->assertSame([], $out['players']['p2']['live_zone']);
        $this->assertTrue($out['live_ready']['p2']);

        // Turn 2, the Spotlight level, and turn 1 of the later maps.
        foreach ([[[], 2, 0], [['early_lives'], 1, 0], [[], 1, 1], [[], 1, 2]] as [$spot, $turn, $leg]) {
            [$state, $live] = $this->liveSet($spot, $turn, $leg);
            $out = \actionSetLiveCards($state, 'p2', ['card_ids' => [$live]]);
            $this->assertSame([$live], array_column($out['players']['p2']['live_zone'], 'instance_id'), json_encode($spot) . " turn $turn map $leg");
        }
    }

    public function testThePlayerMayStillPlaceLivesOnTurnOne(): void
    {
        [$state] = $this->liveSet([], 1);
        $state['active_player'] = $state['first_player'] = 'p1';
        $cards = array_merge($state['players']['p1']['main_deck'], $state['players']['p1']['hand']);
        $live = array_values(array_filter($cards, 'isLiveTypeCard'))[0];
        $state['players']['p1']['hand'] = [$live];
        $out = \actionSetLiveCards($state, 'p1', ['card_ids' => [$live['instance_id']]]);
        $this->assertSame([$live['instance_id']], array_column($out['players']['p1']['live_zone'], 'instance_id'));
    }
}
