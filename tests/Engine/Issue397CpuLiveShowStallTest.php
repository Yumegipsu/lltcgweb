<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #397 / #383: CPU Live Show softlock after reveal.
 * When Live Start finishes with no prompt, the room parks on live_show stage
 * live_start waiting for an ack. If the client drops the runner, the old 90s
 * solo stall left the match looking like the Live Phase "skipped". Early beats
 * must advance after a short CPU/solo timeout.
 */
final class Issue397CpuLiveShowStallTest extends TestCase
{
    private function cpuLiveStartParked(int $startedAtOffset = -6): array
    {
        $live = [
            'instance_id' => 'p1-live',
            'card_no' => 'TEST-LIVE',
            'card_type' => 'ライブ',
            'card_type_en' => 'Live',
            'name_en' => 'Test Live',
            'score' => 1,
            'hearts' => [],
            'abilities' => [],
            'revealed' => true,
        ];
        return [
            'room_id' => 'T397',
            'status' => 'playing',
            'cpu_solo' => true,
            'cpu_difficulty' => 'easy',
            'seq' => 20,
            'turn' => 2,
            'phase' => 'live_start_effects',
            'first_player' => 'p1',
            'active_player' => 'p1',
            'live_attempt' => ['p1'],
            '_live_start_perf_pid' => 'p1',
            '_live_start_done' => ['p1' => true],
            'live_show' => [
                'turn' => 2,
                'stage' => 'live_start',
                'performer' => 'p1',
                'started_at' => time() + $startedAtOffset,
                'stage_seq' => 2,
                'acks' => [],
                'played_lives' => ['p1' => ['p1-live'], 'p2' => []],
            ],
            'log' => [],
            'players' => [
                'p1' => [
                    'id' => 'p1', 'name' => 'Human', 'token' => 'h',
                    'hand' => [], 'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
                    'energy_deck' => [], 'success_lives' => [], 'live_zone' => [$live],
                ],
                'p2' => [
                    'id' => 'p2', 'name' => 'CPU (Easy)', 'token' => 'c',
                    'is_cpu' => true, 'deck_choice' => 'cpu',
                    'hand' => [], 'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
                    'energy_deck' => [], 'success_lives' => [], 'live_zone' => [],
                ],
            ],
        ];
    }

    public function testCpuSoloLiveStartBeatAdvancesAfterShortStall(): void
    {
        $state = $this->cpuLiveStartParked(-6);
        $changed = \applyPhaseTimeouts($state);
        $this->assertTrue($changed);
        $stage = $state['live_show']['stage'] ?? null;
        // Should leave live_start (Yell / performance / later beat).
        $this->assertNotSame('live_start', $stage);
        $this->assertGreaterThan(20, intval($state['seq'] ?? 0));
    }

    public function testFreshCpuLiveStartBeatIsNotForcedImmediately(): void
    {
        $state = $this->cpuLiveStartParked(-1);
        $changed = \applyPhaseTimeouts($state);
        // Under 5s: may stamp started_at refresh or no-op, but must stay on live_start.
        $this->assertSame('live_start', $state['live_show']['stage'] ?? null);
        // Either unchanged or only re-armed the window.
        if ($changed) {
            $this->assertSame('live_start', $state['live_show']['stage'] ?? null);
        }
    }
}
