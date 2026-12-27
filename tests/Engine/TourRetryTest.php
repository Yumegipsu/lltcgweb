<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: a lost stop can be played again for Tour Medals (free with the Challenge Flag, see
 * TourCharmsTest) or passed up at no cost.
 */
final class TourRetryTest extends TestCase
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
        $this->tourRestoreIp();
    }

    /** A guest run without a charm that holds $medals Tour Medals. */
    private function runWithMedals(int $medals, array $kinds = ['sprint', 'sprint', 'boss'], ?callable $patch = null): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        [$cred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], $layers,
            static function (array &$run) use ($medals, $patch): void {
                $run['wallet'] = ['earned' => $medals, 'spent' => 0, 'advance' => 0];
                if ($patch !== null) {
                    $patch($run);
                }
            });
        return $cred;
    }

    public function testALostStopIsPlayedAgainForMedals(): void
    {
        $cred = $this->runWithMedals(60);
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([0, 1, 'ready', 2, 60], [$view['stop'], $view['attempt'], $view['stage'], $view['stamina'], $view['wallet']['have']], 'nothing is paid yet');
        $this->assertSame(['price' => 25, 'paid' => false], $view['retry']);

        $start = \apiTourMatchStart($cred);
        $this->assertTrue($start['success'], json_encode($start));
        $this->assertSame([35, null], [$start['run']['wallet']['have'], $start['run']['retry']]);
        // Opening the same match again (resume) charges nothing.
        $again = \apiTourMatchStart($cred);
        $this->assertSame([$start['room_id'], 35], [$again['room_id'], $again['run']['wallet']['have']]);

        // A second loss offers it once more, at the same price; a win goes on as always.
        $this->tourFinish($start, 'p2');
        $view = \apiTourState($cred)['run'];
        $this->assertSame([0, 2, 1, ['price' => 25, 'paid' => false]], [$view['stop'], $view['attempt'], $view['stamina'], $view['retry']]);
        $this->tourPlayStop($cred, true);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['draft', 0, null, 50], [$view['stage'], $view['stop'], $view['retry'], $view['wallet']['spent']]);
    }

    public function testAMatchThatVanishedIsNotPaidTwice(): void
    {
        $cred = $this->runWithMedals(30);
        $this->tourPlayStop($cred, false);
        $start = \apiTourMatchStart($cred);
        $this->assertSame(5, $start['run']['wallet']['have']);
        $this->tourPatchRun($cred, static function (array &$run): void {
            $run['room']['room_id'] = 'FFFFFFFF';
        });
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['ready', ['price' => 0, 'paid' => true]], [$view['stage'], $view['retry']]);
        $start = \apiTourMatchStart($cred);
        $this->assertTrue($start['success'], json_encode($start));
        $this->assertSame(5, $start['run']['wallet']['have']);
    }

    public function testMovingOnIsFreeAndOnlyDoneOnce(): void
    {
        $cred = $this->runWithMedals(60);
        $this->tourPlayStop($cred, false);
        $on = \apiTourForfeitStop($cred + ['stop' => 0, 'attempt' => 1]);
        $this->assertTrue($on['success'], json_encode($on));
        $this->assertSame([1, 2, 60, null], [$on['run']['stop'], $on['run']['stamina'], $on['run']['wallet']['have'], $on['run']['retry']]);
        $twice = \apiTourForfeitStop($cred + ['stop' => 0, 'attempt' => 1]);
        $this->assertSame([1, 2], [$twice['run']['stop'], $twice['run']['stamina']]);
        $this->assertCount(1, $this->tourRun($cred)['results']);
    }

    public function testGivingUpAnOpenMatchMovesOnButResigningItOffersAnotherTry(): void
    {
        $cred = $this->runWithMedals(60);
        \apiTourMatchStart($cred);
        $out = \apiTourForfeitStop($cred);
        $this->assertSame([1, 2, null], [$out['run']['stop'], $out['run']['stamina'], $out['run']['retry']]);

        $this->tourFreshIp();
        $cred = $this->runWithMedals(60);
        $start = \apiTourMatchStart($cred);
        $this->tourAct($start, 'p1', 'resign', []);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([0, 2, 25], [$view['stop'], $view['stamina'], $view['retry']['price']]);
    }

    public function testWithoutEnoughMedalsTheTourMovesOn(): void
    {
        $cred = $this->runWithMedals(24);
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([1, null, 24], [$view['stop'], $view['retry'], $view['wallet']['have']]);
    }

    public function testThePriceFollowsPassAndDebt(): void
    {
        $cred = $this->runWithMedals(60, ['sprint', 'sprint', 'boss'], static function (array &$run): void {
            $run['relics'] = ['backstage_pass'];
        });
        $this->tourPlayStop($cred, false);
        $price = \apiTourState($cred)['run']['retry']['price'];
        $this->assertSame(\tourRunPrice($this->tourRun($cred), TOUR_RETRY_PRICE), $price);
        $this->assertLessThan(25, $price);
        $this->assertSame(60 - $price, \apiTourMatchStart($cred)['run']['wallet']['have']);
    }

    public function testTheHeadlinerStaysFreeAndNoStaminaEndsTheTour(): void
    {
        $cred = $this->runWithMedals(60, ['boss']);
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame([0, 1, 'ready', null], [$view['stop'], $view['attempt'], $view['stage'], $view['retry']]);
        $this->assertSame(60, \apiTourMatchStart($cred)['run']['wallet']['have']);

        $this->tourFreshIp();
        $cred = $this->runWithMedals(60, ['sprint', 'boss'], static function (array &$run): void {
            $run['stamina'] = 1;
        });
        $this->tourPlayStop($cred, false);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['failed', null], [$view['status'], $view['retry']]);
    }

    public function testALostEncoreIsOfferedToo(): void
    {
        $doc = $this->tourDoc('muse', 50000);
        \tourRunEnter($doc, 0);
        $doc['wallet']['earned'] = 60;
        $doc['plan']['stops'][0]['kind'] = 'encore';
        \tourRunApplyResult($doc, ['stop' => 0, 'attempt' => 0, 'kind' => 'encore', 'won' => false, 'turns' => 1, 'end_reason' => 'turn_limit', 'room_id' => 'AAAAAAAA', 'at' => 0]);
        $this->assertSame([0, 25], [$doc['stop'], \tourRunView($doc)['retry']['price'] ?? null]);
    }
}
