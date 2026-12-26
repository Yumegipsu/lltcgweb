<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use LLTCG\Game\Store\GameStoreInterface;
use LLTCG\Tests\Engine\TourTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour, review findings A3 / A4: the Coins of an ended run are delivered with no lock held.
 * The action that ends a run (inside the room lock and the run lock) only notes what is owed; the
 * next Tour call pays it. A run save that the store dropped is an error, never a silent success.
 */
final class TourReviewPayoutFlowTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    private function grantAmount(string $runId, string $uid): ?int
    {
        $stmt = tcgDb()->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
        $stmt->execute(['TOUR' . $runId, $uid]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : intval($val);
    }

    /** One stop won (30 Coins), then three lost: the third loss ends the run inside a game action. */
    private function runEndedByAGameAction(): array
    {
        [$uid] = $this->tourLogin(1);
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], self::tourLineLayers(5, 30));
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        for ($i = 0; $i < 3; $i++) {
            $this->tourFreshIp();
            $this->tourWalk($cred);
            $this->tourPlayStop($cred, false);
        }
        return [$uid, $cred];
    }

    public function testTheActionThatEndsARunPaysNothingItself(): void
    {
        [$uid, $cred] = $this->runEndedByAGameAction();
        $run = $this->tourRun($cred);
        $this->assertSame(['failed', 'done', 0], [$run['status'], $run['stage'], $run['stamina']]);
        $this->assertSame(30, $run['coins']['earned']);
        $this->assertSame('pending', $run['coins']['state'], 'owed, not yet paid');
        $this->assertNull($this->grantAmount($cred['run_id'], $uid), 'no grant was written by the game action');

        $before = tcgGetCoins($uid);
        $resp = \apiTourState($cred + $this->tourActionExtra);
        $this->assertTrue($resp['success']);
        $this->assertSame(['paid', 30], [$resp['run']['coins']['state'], $resp['run']['coins']['granted']]);
        $this->assertSame($before + 30, tcgGetCoins($uid));
        $this->assertSame(30, $this->grantAmount($cred['run_id'], $uid));
        $this->assertSame('paid', $this->tourRun($cred)['coins']['state'], 'the stored run says so too');
        $this->assertSame([30, 30], [$resp['run']['bank']['amount'], $resp['run']['bank']['granted']], 'the Medals of the won stop came with the Coins');

        // Asking again pays nothing more.
        $this->tourFreshIp();
        \apiTourState($cred + $this->tourActionExtra);
        $this->assertSame($before + 30, tcgGetCoins($uid));
    }

    /** Two-host path: the request to the account host is made while no run lock is held. */
    public function testDeliveryHoldsNoRunLockAndAFailedOneStaysOwed(): void
    {
        [$uid, $cred] = $this->runEndedByAGameAction();
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        $secret = tcgInternalMatchSecret();
        $before = tcgGetCoins($uid);
        $posts = 0;
        $lockWasFree = [];
        $deliver = false;
        $prevPost = $GLOBALS['__tcg_tour_payout_post'] ?? null;
        $prevStore = getenv('TCG_GAME_STORE');
        $GLOBALS['__tcg_tour_payout_post'] = static function (array $payload) use (&$posts, &$lockWasFree, &$deliver, $secret): ?array {
            // Only the Coin delivery is counted here (bond towards charms is delivered apart from it).
            if (($payload['op'] ?? '') === 'charm_put') {
                return null;
            }
            $posts++;
            // The run lock is not re-entrant: taking it here only works when the caller does not hold it.
            $t0 = microtime(true);
            try {
                $lockWasFree[] = \tourRunWithLock($payload['run_id'], static fn(): bool => true) === true
                    && (microtime(true) - $t0) < 2.0;
            } catch (\Throwable $e) {
                $lockWasFree[] = false;
            }
            if (!$deliver) {
                return null;
            }
            $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $secret;
            try {
                return json_decode(json_encode(tcgApiTourApplyResult(json_decode(json_encode($payload), true))), true);
            } finally {
                unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
            }
        };
        putenv('TCG_GAME_STORE=redis');
        try {
            $this->assertTrue(tcgMissionShouldWriteOnHostinger());
            $resp = \apiTourState($cred + $this->tourActionExtra);
            $this->assertTrue($resp['success']);
            $this->assertSame('pending', $resp['run']['coins']['state'], 'could not be delivered: still owed');
            $this->assertSame('pending', $this->tourRun($cred)['coins']['state']);
            $this->assertSame($before, tcgGetCoins($uid));
            $this->assertSame(1, $posts);

            $deliver = true;
            $this->tourFreshIp();
            $resp = \apiTourState($cred + $this->tourActionExtra);
            $this->assertSame(['paid', 30, $before + 30], [$resp['run']['coins']['state'], $resp['run']['coins']['granted'], $resp['run']['coins']['balance']]);
            $this->assertSame([30, 30, tcgTourMetaRow($uid)['balance']], [$resp['run']['bank']['amount'], $resp['run']['bank']['granted'], $resp['run']['bank']['balance']]);
            $this->assertSame($before + 30, tcgGetCoins($uid));
            $this->assertSame([true, true], $lockWasFree, 'the request ran with the run lock free');

            // Paid: nothing more is sent.
            $this->tourFreshIp();
            \apiTourState($cred + $this->tourActionExtra);
            $this->assertSame(2, $posts);
        } finally {
            putenv($prevStore === false ? 'TCG_GAME_STORE' : 'TCG_GAME_STORE=' . $prevStore);
            $GLOBALS['__tcg_tour_payout_post'] = $prevPost;
        }
    }

    /** Ending a run from the menu pays in the same call, and the stored run is the ended one. */
    public function testAbandonPaysAndTheStoredRunIsEnded(): void
    {
        [$uid] = $this->tourLogin(1);
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], self::tourLineLayers(5, 30));
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $start = $this->tourStart($cred);
        $before = tcgGetCoins($uid);

        $this->tourFreshIp();
        $resp = \apiTourAbandon($cred + $this->tourActionExtra);
        $this->assertTrue($resp['success']);
        $this->assertSame(['abandoned', 'paid', 30], [$resp['run']['status'], $resp['run']['coins']['state'], $resp['run']['coins']['granted']]);
        $stored = $this->tourRun($cred);
        $this->assertSame(['abandoned', 'done', 'paid'], [$stored['status'], $stored['stage'], $stored['coins']['state']]);
        $this->assertNull($stored['room']);
        $this->assertCount(1, $stored['results'], 'the open room was not counted as a lost stop');
        $this->assertSame($before + 30, tcgGetCoins($uid));
        $this->assertSame('finished', \loadGame($start['room_id'])['status']);
    }

    /**
     * The browser that played a run forgets it before the Coins were paid. The account is still
     * owed: starting another Tour (from any device) pays the old run.
     */
    public function testCoinsOfAForgottenRunArePaidWhenTheAccountStartsAnotherTour(): void
    {
        [$uid, $cred] = $this->runEndedByAGameAction();
        $this->assertSame('pending', $this->tourRun($cred)['coins']['state']);
        $this->assertSame([$cred['run_id']], \tourOwedList($uid));
        $before = tcgGetCoins($uid);

        $this->tourFreshIp();
        [$cred2] = $this->tourNew(['deck' => 'muse']);
        $this->assertNotSame($cred['run_id'], $cred2['run_id']);
        $this->assertSame($before + 30, tcgGetCoins($uid));
        $this->assertSame('paid', $this->tourRun($cred)['coins']['state']);
        $this->assertSame(30, $this->grantAmount($cred['run_id'], $uid));
        $this->assertSame([], \tourOwedList($uid), 'nothing is owed any more');

        // The old run's own call later changes nothing.
        $this->tourFreshIp();
        $resp = \apiTourState($cred + $this->tourActionExtra);
        $this->assertSame(['paid', 30], [$resp['run']['coins']['state'], $resp['run']['coins']['granted']]);
        $this->assertSame($before + 30, tcgGetCoins($uid));
    }

    /** A run the store cannot lock or keep answers "tour_unavailable" and changes nothing. */
    public function testAStoreThatDropsWritesAnswersTourUnavailable(): void
    {
        $this->tourLogin(1);
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);
        $real = \tourRunStore();
        $dropping = new class($real) implements GameStoreInterface {
            public function __construct(private GameStoreInterface $inner) {}
            public function load(string $roomId): ?array { return $this->inner->load($roomId); }
            public function save(string $roomId, array $state): void {}
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { return $this->inner->withLock($roomId, $fn, $timeoutSec); }
            public function delete(string $roomId): void {}
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        };
        $prev = $GLOBALS['__tcg_tour_run_store'] ?? null;
        \tourRunSetStore($dropping);
        try {
            // The room finishes while the run cannot be written: the game action itself still succeeds.
            $this->tourFinish($start, 'p2');
            $resp = \apiTourState($cred + $this->tourActionExtra);
            $this->assertSame(['success' => false, 'code' => 'tour_unavailable'], $resp);
            $this->assertSame(3, $real->load($cred['run_id'])['stamina'], 'nothing was kept');
        } finally {
            \tourRunSetStore($prev);
        }
    }

    /** A store that drops the write must surface as an error. */
    public function testADroppedRunSaveIsAnError(): void
    {
        $this->tourLogin(1);
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $real = \tourRunStore();
        $dropping = new class($real) implements GameStoreInterface {
            public function __construct(private GameStoreInterface $inner) {}
            public function load(string $roomId): ?array { return $this->inner->load($roomId); }
            public function save(string $roomId, array $state): void { /* dropped, like a lost lock */ }
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { return $this->inner->withLock($roomId, $fn, $timeoutSec); }
            public function delete(string $roomId): void { $this->inner->delete($roomId); }
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        };
        $prev = $GLOBALS['__tcg_tour_run_store'] ?? null;
        \tourRunSetStore($dropping);
        try {
            $run = \tourRunLoad($cred['run_id']);
            $seq = $run['seq'];
            $threw = false;
            try {
                \tourRunSave($run);
            } catch (\RuntimeException $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'a dropped save is reported');
            $this->assertSame($seq, $real->load($cred['run_id'])['seq'], 'nothing was stored');
        } finally {
            \tourRunSetStore($prev);
        }
    }
}
