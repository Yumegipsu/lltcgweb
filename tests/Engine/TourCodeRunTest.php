<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — what a Tour code gives away, and what a Tour started from one may pay.
 *
 * A new Tour keeps its code to itself until it is over, so a map that has been seen cannot be started
 * again for its rewards. A Tour started from a code the player entered shows the code and pays nothing
 * that leaves the run: no Coins, no Tour Medals kept.
 */
final class TourCodeRunTest extends TestCase
{
    use TourTestKit;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
    }

    protected function setUp(): void
    {
        $this->tourSignedOut();
        $this->tourFreshIp();
    }

    public function testANewTourHidesItsCodeUntilItIsOver(): void
    {
        $resp = \apiTourNew(['deck' => 'muse', 'name' => 'Aki']);
        $this->assertTrue($resp['success']);
        $cred = ['run_id' => $resp['run']['run_id'], 'run_token' => $resp['run_token']];
        $stored = $this->tourRun($cred);
        $this->assertMatchesRegularExpression('/^1[0-9A-Z]{7}$/', $stored['seed'], 'the run itself has a code');
        $this->assertFalse($stored['from_code']);
        foreach ([$resp['run'], \apiTourState($cred)['run']] as $view) {
            $this->assertSame(['', '', false], [$view['seed'], $view['seed_display'], $view['from_code']]);
            $this->assertStringNotContainsString($stored['seed'], json_encode($view), 'the code is nowhere in the answer');
        }
        // A stop later it is still hidden.
        $this->tourPlayStop($cred, true);
        $this->assertSame('', \apiTourState($cred)['run']['seed']);
        // Over (here: given up): the code is shown, to play the same Tour again or to share it.
        $over = \apiTourAbandon($cred)['run'];
        $this->assertSame([$stored['seed'], \tourSeedDisplay($stored['seed'])], [$over['seed'], $over['seed_display']]);
        $this->assertSame($stored['seed'], \apiTourState($cred)['run']['seed']);
    }

    public function testATourFromACodeShowsItAndPaysNothingOutsideTheRun(): void
    {
        [$uid] = $this->tourLogin(2);
        $auth = $this->tourActionExtraPublic();
        require_once dirname(__DIR__, 2) . '/tour_payout.php';
        \tcgTourMetaEnsureSchema();
        $coinsBefore = \tcgGetCoins($uid);
        $medalsBefore = \tcgTourMetaRow($uid)['balance'];
        $code = \tourSeedEncode(1, 'muse', 31);

        $resp = \apiTourNew(['seed' => $code, 'name' => 'Aki'] + $auth);
        $this->assertTrue($resp['success'], json_encode($resp));
        $cred = ['run_id' => $resp['run']['run_id'], 'run_token' => $resp['run_token']];
        $this->assertSame([$code, true, true], [$resp['run']['seed'], $resp['run']['from_code'], $resp['run']['signed_in']]);
        $this->assertTrue($this->tourRun($cred)['from_code']);

        // A won match: Tour Medals to spend inside the run, no Coins.
        $this->tourPlayStop($cred, true);
        $run = $this->tourRun($cred);
        $this->assertSame(0, $run['coins']['earned']);
        $this->assertSame(TOUR_PLAN_LAYERS[0]['medals'], $run['wallet']['earned']);
        $this->assertSame(0, $run['last_result']['coins_delta']);
        $this->assertGreaterThan(0, \apiTourState($cred + $auth)['run']['wallet']['have'], 'the Medals are there to spend in the run');

        // Ended: nothing is owed, nothing is granted, on the account or in the run.
        $over = \apiTourAbandon($cred + $auth)['run'];
        $this->assertSame(['code', 0, 0], [$over['coins']['state'], $over['coins']['earned'], $over['coins']['granted']]);
        $this->assertSame(0, $over['bank']['amount']);
        \tourRunDeliverPayout($cred['run_id']);
        $this->assertSame('code', $this->tourRun($cred)['coins']['state']);
        $this->assertSame($coinsBefore, \tcgGetCoins($uid));
        $this->assertSame($medalsBefore, \tcgTourMetaRow($uid)['balance']);

        // The same code as a new Tour would have paid: the rule is about where the code came from.
        $this->tourFreshIp();
        [$cred2, $new2] = $this->tourNew(['seed' => $code, 'name' => 'Aki']);
        $this->assertSame(['', false], [$new2['run']['seed'], $new2['run']['from_code']]);
        $this->tourPlayStop($cred2, true);
        $this->assertSame(TOUR_PLAN_LAYERS[0]['coins'], $this->tourRun($cred2)['coins']['earned']);
    }

    /** The boss of the first map starts level and on the Normal CPU; later bosses keep their head start. */
    public function testOnlyTheFirstBossStartsLevel(): void
    {
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        $code = \tourSeedEncode(1, 'muse', 31);
        $want = [0 => [['p1' => 0, 'p2' => 0], 'normal'], 1 => [['p1' => 0, 'p2' => 1], 'hard'], 2 => [['p1' => 0, 'p2' => 1], 'hard']];
        foreach ($want as $map => [$head, $cpu]) {
            $layers = \tourPlanBuild($code, $pool, $data, null, $map)['layers'];
            $boss = end($layers)[0];
            $this->assertSame(['boss', $head, $cpu], [$boss['kind'], $boss['head'], $boss['cpu_difficulty']], "map $map");
        }
    }
}
