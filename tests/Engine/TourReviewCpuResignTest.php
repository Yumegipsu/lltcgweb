<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour, review finding E1: tour_match_start hands the client the CPU seat's token, and a
 * resign sent with that token used to end the room as a win for the player, which settled as a won
 * stop and paid Coins. A stop is won only by a natural finish, and the CPU seat of a Tour room
 * cannot resign.
 */
final class TourReviewCpuResignTest extends TestCase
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

    public function testCpuSeatCannotResignATourRoom(): void
    {
        [$uid] = $this->tourLogin(1);
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);
        $before = $this->tourRun($cred);

        $this->tourAct($start, 'p2', 'resign');

        $room = \loadGame($start['room_id']);
        $this->assertNotSame('finished', $room['status'] ?? null, 'the room is still open');
        $this->assertArrayNotHasKey('resigned_by', $room);
        $run = $this->tourRun($cred);
        $this->assertSame(
            [$before['status'], $before['stage'], $before['stop'], $before['stamina']],
            [$run['status'], $run['stage'], $run['stop'], $run['stamina']]
        );
        $this->assertSame(0, $run['coins']['earned']);
        $this->assertSame([], $run['results']);
        $this->assertNotSame('', (string)$uid);

        // The player's own resign still works and is a lost stop.
        $this->tourAct($start, 'p1', 'resign');
        $room = \loadGame($start['room_id']);
        $this->assertSame(['finished', 'p2', 'resign', 'p1'], [$room['status'], $room['winner'], $room['end_reason'], $room['resigned_by']]);
        $run = $this->tourRun($cred);
        $this->assertSame([1, 2, 0], [$run['stop'], $run['stamina'], $run['coins']['earned']]);
        $this->assertFalse($run['results'][0]['won']);
    }

    /** Whatever way a room came to end with the CPU seat resigned, it is not a win. */
    public function testRoomEndedByACpuResignSettlesAsALostStop(): void
    {
        $this->tourLogin(1);
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);

        $room = \loadGame($start['room_id']);
        $room['status'] = 'finished';
        $room['winner'] = 'p1';
        $room['end_reason'] = 'resign';
        $room['resigned_by'] = 'p2';
        \saveGame($start['room_id'], $room);
        \tcgTourSettleFinishedRoom(\loadGame($start['room_id']));

        $run = $this->tourRun($cred);
        $this->assertFalse($run['results'][0]['won'], 'a resign by the CPU seat is not a won stop');
        $this->assertSame([1, 2, 0], [$run['stop'], $run['stamina'], $run['coins']['earned']]);
    }

    /** A disconnect or any other early end does not count as a win either. */
    public function testOnlyANaturalFinishIsAWin(): void
    {
        $this->tourLogin(1);
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);

        $room = \loadGame($start['room_id']);
        $room['status'] = 'finished';
        $room['winner'] = 'p1';
        $room['end_reason'] = 'disconnect';
        \saveGame($start['room_id'], $room);
        \tcgTourSettleFinishedRoom(\loadGame($start['room_id']));
        $run = $this->tourRun($cred);
        $this->assertFalse($run['results'][0]['won']);
        $this->assertSame(0, $run['coins']['earned']);

        // A natural win of the next stop still counts and still earns.
        $this->tourWalk($cred);
        $start = $this->tourStart($cred);
        $this->tourFinish($start, 'p1');
        $run = $this->tourRun($cred);
        $this->assertTrue($run['results'][1]['won']);
        $this->assertSame('game', $run['results'][1]['end_reason']);
        $this->assertGreaterThan(0, $run['coins']['earned']);
    }

    /** An ordinary CPU room is unchanged: its CPU seat can still be resigned by the client. */
    public function testOrdinaryCpuRoomIsUnchanged(): void
    {
        $this->tourFreshIp();
        $a = \createRoom(['name' => 'Aki', 'deck' => 'muse']);
        \joinRoom(['room_id' => $a['room_id'], 'name' => 'Plain CPU', 'deck' => 'cpu', 'cpu_difficulty' => 'easy', 'first_player' => 'p1']);
        $room = \loadGame($a['room_id']);
        $this->assertTrue(\isCpuSoloMatch($room));
        $this->assertArrayNotHasKey('tour', $room);
        $a['cpu_token'] = $room['players']['p2']['token'];
        \handleAction(['room_id' => $a['room_id'], 'token' => $a['cpu_token'], 'type' => 'resign', 'data' => []]);
        $room = \loadGame($a['room_id']);
        $this->assertSame(['finished', 'p1', 'resign', 'p2'], [$room['status'], $room['winner'], $room['end_reason'], $room['resigned_by']]);
    }
}
