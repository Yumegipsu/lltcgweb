<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use LLTCG\Game\Store\GameStoreInterface;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour, review findings A5 / A6 / S4: what happens when the room of a stop cannot be read.
 *  - one failed read (a room file caught in the middle of a write) must not void the stop
 *  - a room that is really gone restarts the stop without a Stamina loss; when the room had been
 *    open for a while, the restart is shuffled differently, so walking away from a losing match
 *    until the room expires does not replay a known opening
 */
final class TourReviewLostRoomTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        self::tourBoot();
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        $this->tourRestoreIp();
    }

    private function opening(array $room): array
    {
        return [
            $this->tourNos($room['players']['p1']['hand']),
            $this->tourNos($room['players']['p1']['main_deck']),
            $this->tourNos($room['players']['p2']['hand']),
            $this->tourNos($room['players']['p2']['main_deck']),
        ];
    }

    private function sortedCards(array $room, string $pid): array
    {
        $all = array_merge($this->tourNos($room['players'][$pid]['hand']), $this->tourNos($room['players'][$pid]['main_deck']),
            // the Live set aside as a Success Live is a random pick, so it differs between the two rooms
            $this->tourNos($room['players'][$pid]['success_lives']));
        sort($all);
        return $all;
    }

    private function ageRoom(array $cred, int $seconds): void
    {
        \tourRunWithLock($cred['run_id'], static function () use ($cred, $seconds): void {
            $run = \tourRunLoad($cred['run_id']);
            $run['room']['started_at'] = time() - $seconds;
            \tourRunSave($run);
        });
    }

    public function testOneFailedReadDoesNotVoidTheStop(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);
        $real = \tcgResolveGameStore();
        $flaky = new class($real) implements GameStoreInterface {
            public int $failNext = 0;
            public int $nullLoads = 0;
            public function __construct(private GameStoreInterface $inner) {}
            public function load(string $roomId): ?array
            {
                if ($this->failNext > 0) {
                    $this->failNext--;
                    $this->nullLoads++;
                    return null;
                }
                return $this->inner->load($roomId);
            }
            public function save(string $roomId, array $state): void { $this->inner->save($roomId, $state); }
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { return $this->inner->withLock($roomId, $fn, $timeoutSec); }
            public function delete(string $roomId): void { $this->inner->delete($roomId); }
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        };
        \tcgSetGameStore($flaky);
        try {
            $flaky->failNext = 1;
            $view = \apiTourState($cred)['run'];
            $this->assertSame(1, $flaky->nullLoads, 'the room read did fail once');
            $this->assertSame('match', $view['stage'], 'the stop is still being played');
            $this->assertSame($start['room_id'], $view['room']['room_id'] ?? null);
            $this->assertFalse($view['last_result']['voided'] ?? false);
        } finally {
            \tcgSetGameStore($real);
        }
        // The match still counts.
        $this->tourFinish($start, 'p1');
        $run = $this->tourRun($cred);
        $this->assertSame(['draft', 10, 30], [$run['stage'], $run['coins']['earned'], $run['wallet']['earned']]);
    }

    public function testARoomLostRightAfterItStartedKeepsItsOpening(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $first = $this->tourStart($cred);
        $old = \loadGame($first['room_id']);
        \tcgResolveGameStore()->delete($first['room_id']);

        $view = \apiTourState($cred)['run'];
        $this->assertSame(['ready', 3, true], [$view['stage'], $view['stamina'], $view['last_result']['voided']]);
        $new = $this->tourStart($cred);
        $room = \loadGame($new['room_id']);
        $this->assertSame($this->opening($old), $this->opening($room), 'same code, same stop: the same opening');
        $this->assertSame($old['rng']['seed'], $room['rng']['seed']);
    }

    public function testARoomLostLongAfterItStartedIsShuffledDifferently(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $first = $this->tourStart($cred);
        $old = \loadGame($first['room_id']);
        $run = $this->tourRun($cred);
        $base = $run['seed'] . '#0#0';
        $this->assertSame($base, $old['rng']['seed']);

        // The player walks away; the room expires an hour later.
        $this->ageRoom($cred, 3700);
        \tcgResolveGameStore()->delete($first['room_id']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 0, 0, 3], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $this->assertTrue($view['last_result']['voided']);

        $new = $this->tourStart($cred);
        $room = \loadGame($new['room_id']);
        $this->assertSame($base . '#r1', $room['rng']['seed']);
        $this->assertNotSame($this->opening($old), $this->opening($room), 'the opening is not the one already seen');
        $this->assertSame($this->sortedCards($old, 'p1'), $this->sortedCards($room, 'p1'), 'the same deck');
        $this->assertSame($this->sortedCards($old, 'p2'), $this->sortedCards($room, 'p2'), 'against the same opponent deck');
        $this->assertSame([], $this->tourRun($cred)['results']);

        // Again, this time found by tour_match_start itself.
        $this->ageRoom($cred, 3700);
        \tcgResolveGameStore()->delete($new['room_id']);
        $third = $this->tourStart($cred);
        $this->assertSame($base . '#r2', \loadGame($third['room_id'])['rng']['seed']);
        $this->assertSame(3, $this->tourRun($cred)['stamina']);

        // The next stop is not affected.
        $this->tourFinish($third, 'p1');
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $next = $this->tourStart($cred);
        $this->assertSame($run['seed'] . '#1#0', \loadGame($next['room_id'])['rng']['seed']);
    }
}
