<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * The two engine hooks the Encore stop adds, on ordinary rooms: a turn limit that ends the room when
 * the limit turn is over, and the CPU seat being locked in at the Live set. Both do nothing in a room
 * that does not carry the fields.
 */
final class TourTurnLimitTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/coins.php';
        require_once dirname(__DIR__, 2) . '/missions.php';
    }

    private ?string $ipBefore = null;

    /** The rooms made here must not count against the create_room limit the other tests share. */
    protected function setUp(): void
    {
        $this->ipBefore = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '10.250.' . (getmypid() % 250) . '.' . random_int(1, 250);
    }

    protected function tearDown(): void
    {
        if ($this->ipBefore === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->ipBefore;
        }
    }

    /** An ordinary CPU room after both mulligans. $first decides who goes first. */
    private function playingRoom(string $first = 'p1'): array
    {
        $created = \createRoom(['name' => 'Limit P1', 'deck' => 'nijigasaki']);
        \joinRoom([
            'room_id' => $created['room_id'],
            'name' => 'Limit P2',
            'deck' => 'cpu',
            'cpu_difficulty' => 'easy',
            'first_player' => $first,
        ]);
        $state = \loadGame($created['room_id']);
        $this->assertIsArray($state);
        foreach (['p1', 'p2'] as $pid) {
            if (empty($state['players'][$pid]['ready_mulligan'])) {
                $state = \applyAction($state, $pid, 'mulligan', ['card_ids' => []]);
            }
        }
        $this->assertSame('playing', $state['status']);
        $this->assertSame($first, $state['first_player']);
        $this->assertArrayNotHasKey('tour', $state);
        $this->assertArrayNotHasKey('turn_limit', $state);
        return $state;
    }

    private function lastLog(array $state): string
    {
        $last = end($state['log']);
        return (string)($last['msg'] ?? '');
    }

    private function advance(array $state, string $kind = 'empty'): array
    {
        return \completeLiveRoundTurnAdvance($state, [
            'kind' => $kind,
            'attempting' => $kind === 'empty' ? [] : ['p1'],
            'success_placed_by' => [],
        ]);
    }

    public function testRoomWithoutALimitAdvancesAsBefore(): void
    {
        foreach ([1, 3, 9] as $turn) {
            foreach (['empty', 'judge'] as $kind) {
                $state = $this->playingRoom();
                $state['turn'] = $turn;
                $after = $this->advance($state, $kind);
                $this->assertSame('playing', $after['status'], "turn $turn $kind");
                $this->assertSame($turn + 1, $after['turn']);
                $this->assertNull($after['winner'] ?? null);
                $this->assertNull($after['end_reason'] ?? null);
                $this->assertStringNotContainsString('The turn is over', json_encode($after['log']));
            }
        }
    }

    public function testLimitEndsTheRoomWhenTheLimitTurnIsOver(): void
    {
        foreach (['empty', 'judge'] as $kind) {
            // Before the limit turn: nothing happens.
            $state = $this->playingRoom();
            $state['turn_limit'] = 3;
            $state['turn_limit_loser'] = 'p1';
            $state['turn'] = 2;
            $after = $this->advance($state, $kind);
            $this->assertSame(['playing', 3], [$after['status'], $after['turn']], $kind);
            $this->assertSame(3, $after['turn_limit']);

            // At the limit turn: the named seat loses.
            $seq = $after['seq'];
            $end = $this->advance($after, $kind);
            $this->assertSame(['finished', 'p2', 'turn_limit', 3], [$end['status'], $end['winner'], $end['end_reason'], $end['turn']], $kind);
            $this->assertSame('The turn is over. The Live was not cleared.', $this->lastLog($end));
            $this->assertGreaterThan($seq, $end['seq']);
            $this->assertArrayNotHasKey('natural_win_locked', $end);
            $this->assertFalse(\tcgCoinsNaturalFinish($end), 'a turn-limit finish is not a natural finish');

            // The other seat can be the one that loses; a turn past the limit ends it as well.
            $state = $this->playingRoom();
            $state['turn_limit'] = 3;
            $state['turn_limit_loser'] = 'p2';
            $state['turn'] = 5;
            $end = $this->advance($state, $kind);
            $this->assertSame(['finished', 'p1', 'turn_limit'], [$end['status'], $end['winner'], $end['end_reason']], $kind);

            // Without the loser field the first seat is the default.
            $state = $this->playingRoom();
            $state['turn_limit'] = 1;
            $end = $this->advance($state, $kind);
            $this->assertSame(['finished', 'p2', 'turn_limit'], [$end['status'], $end['winner'], $end['end_reason']], $kind);
        }
    }

    public function testThirdSuccessLiveWinsBeforeTheLimitApplies(): void
    {
        $state = $this->playingRoom();
        $state['turn_limit'] = 3;
        $state['turn_limit_loser'] = 'p1';
        $state['turn'] = 3;
        $state['players']['p1']['success_lives'] = array_slice($state['players']['p1']['main_deck'], 0, 3);
        $end = \completeLiveRoundTurnAdvance($state, ['kind' => 'judge', 'attempting' => ['p1'], 'success_placed_by' => ['p1']]);
        $this->assertSame(['finished', 'p1', 'game'], [$end['status'], $end['winner'], $end['end_reason']]);
        $this->assertTrue(\tcgCoinsNaturalFinish($end));
    }

    public function testValuesThatAreNotALimitAreIgnored(): void
    {
        foreach ([0, -1, '', null, 'abc', false] as $value) {
            $state = $this->playingRoom();
            $state['turn_limit'] = $value;
            $state['turn'] = 7;
            $after = $this->advance($state);
            $this->assertSame(['playing', 8], [$after['status'], $after['turn']], json_encode($value));
        }
    }

    public function testTurnLimitIsNotANaturalFinishForRewards(): void
    {
        $base = ['status' => 'finished', 'winner' => 'p2', 'players' => ['p1' => ['name' => 'A'], 'p2' => ['name' => 'B']]];
        $this->assertFalse(\tcgCoinsNaturalFinish($base + ['end_reason' => 'turn_limit']));
        $this->assertTrue(\tcgCoinsNaturalFinish($base + ['end_reason' => 'game']));
        $this->assertSame(0, \tcgCoinsForFinishedMatch($base + ['end_reason' => 'turn_limit'], 'p2'));
        $this->assertSame(0, \tcgCoinsForFinishedMatch($base + ['end_reason' => 'turn_limit'], 'p1'));
    }

    /** The CPU lock-in only happens in a room that asks for it, and only for a CPU that goes first. */
    public function testPassiveCpuLockInNeedsTheTourField(): void
    {
        $toLiveSet = function (array $state): array {
            $state = \applyAction($state, $state['first_player'], 'end_main', []);
            $this->assertSame('main_second', $state['phase']);
            $state = \applyAction($state, $state['active_player'], 'end_main', []);
            $this->assertSame('live_set', $state['phase']);
            return $state;
        };

        // Ordinary room, CPU first: the CPU still has to lock in by itself.
        $plain = $toLiveSet($this->playingRoom('p2'));
        $this->assertSame([false, false], [$plain['live_ready']['p1'], $plain['live_ready']['p2']]);
        $this->assertSame('p2', \currentLiveSetPlayer($plain));

        // The same room with the field: the CPU is locked in with nothing set.
        $state = $this->playingRoom('p2');
        $state['tour'] = ['passive_cpu' => true];
        $state = $toLiveSet($state);
        $this->assertSame([false, true], [$state['live_ready']['p1'], $state['live_ready']['p2']]);
        $this->assertSame('p1', \currentLiveSetPlayer($state));
        $this->assertSame('p1', $state['active_player']);
        $this->assertSame([], $state['players']['p2']['live_zone']);

        // The field set to false, and the field set with the human going first: nothing changes.
        $state = $this->playingRoom('p2');
        $state['tour'] = ['passive_cpu' => false];
        $state = $toLiveSet($state);
        $this->assertSame([false, false], [$state['live_ready']['p1'], $state['live_ready']['p2']]);

        $state = $this->playingRoom('p1');
        $state['tour'] = ['passive_cpu' => true];
        $state = $toLiveSet($state);
        $this->assertSame([false, false], [$state['live_ready']['p1'], $state['live_ready']['p2']]);
        $this->assertSame('p1', \currentLiveSetPlayer($state));
    }
}
