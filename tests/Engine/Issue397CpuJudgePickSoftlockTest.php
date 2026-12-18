<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Refs #397 follow-up: CPU multi-Live Success pick must not softlock live_judge.
 * ZonicALT rooms (e.g. C22CEF72) parked with _live_judge_ctx + lives still in
 * storage after a stuck-prompt dismiss cleared pick_judge_success_live.
 */
final class Issue397CpuJudgePickSoftlockTest extends TestCase
{
    private function live(string $id, int $score): array
    {
        return [
            'instance_id' => $id,
            'card_no' => 'TEST-' . $id,
            'card_type' => 'ライブ',
            'card_type_en' => 'Live',
            'name_en' => 'Live ' . $id,
            'score' => $score,
            'required_hearts' => [],
        ];
    }

    private function stuckJudgeState(): array
    {
        return [
            'room_id' => 'CPUJUDGE',
            'status' => 'playing',
            'cpu_solo' => true,
            'seq' => 70,
            'turn' => 7,
            'phase' => 'live_judge',
            'first_player' => 'p2',
            'active_player' => 'p1',
            'live_attempt' => ['p2', 'p1'],
            'live_round_success' => ['p2' => true],
            'live_perf_success' => [
                'p1' => [],
                'p2' => ['live_hi', 'live_lo'],
            ],
            '_live_judge_ctx' => [
                'live_winners' => ['p2'],
                'block_tie_success' => false,
                'is_score_tie' => false,
                'success_placed_by' => [],
                'winner_index' => 0,
            ],
            'log' => [],
            'action_log' => [],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'zonicalt',
                    'token' => 'human-token',
                    'hand' => [],
                    'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'waiting_room' => [],
                    'energy_zone' => [],
                    'energy_deck' => [],
                    'main_deck' => [
                        ['instance_id' => 'd1', 'card_type' => 'メンバー', 'name_en' => 'D1'],
                    ],
                    'live_zone' => [],
                    'success_lives' => [],
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'token' => 'cpu-token',
                    'is_cpu' => true,
                    'deck_choice' => 'cpu',
                    'hand' => [],
                    'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'waiting_room' => [],
                    'energy_zone' => [],
                    'energy_deck' => [],
                    'main_deck' => [
                        ['instance_id' => 'd2', 'card_type' => 'メンバー', 'name_en' => 'D2'],
                    ],
                    'live_zone' => [$this->live('live_hi', 4), $this->live('live_lo', 2)],
                    'success_lives' => [],
                ],
            ],
        ];
    }

    public function testCpuMultiLiveJudgeAutoPicksWithoutPrompt(): void
    {
        $state = $this->stuckJudgeState();
        unset($state['_live_judge_ctx']);
        $state['_live_judge_ctx'] = [
            'live_winners' => ['p2'],
            'block_tie_success' => false,
            'is_score_tie' => false,
            'success_placed_by' => [],
            'winner_index' => 0,
        ];

        $after = \advanceLiveJudgeWinners($state);

        $this->assertNotSame('pick_judge_success_live', $after['pending_prompt']['type'] ?? null);
        $this->assertSame(['live_hi'], array_column($after['players']['p2']['success_lives'], 'instance_id'));
        $this->assertSame([], $after['players']['p2']['live_zone']);
        $this->assertContains($after['phase'], ['main_first', 'active_first', 'main_second', 'active_second']);
    }

    public function testStuckLiveJudgeHealsOnPhaseTimeoutPoll(): void
    {
        $state = $this->stuckJudgeState();
        $changed = \applyPhaseTimeouts($state);
        $this->assertTrue($changed);
        $this->assertNotSame('live_judge', $state['phase'] ?? null);
        $this->assertSame(['live_hi'], array_column($state['players']['p2']['success_lives'], 'instance_id'));
        $this->assertArrayNotHasKey('_live_judge_ctx', $state);
    }

    public function testForceDismissPickJudgeStillPlacesSuccessLive(): void
    {
        $state = $this->stuckJudgeState();
        $state['pending_prompt'] = [
            'type' => 'pick_judge_success_live',
            'owner' => 'p2',
            'responder' => 'p2',
            'source_name' => 'CPU (Easy)',
            'candidates' => [
                ['instance_id' => 'live_hi', 'score' => 4],
                ['instance_id' => 'live_lo', 'score' => 2],
            ],
        ];

        $after = \forceDismissPendingPromptForPlayer($state, 'p2', 'CPU prompt timed out');

        $this->assertNotSame('pick_judge_success_live', $after['pending_prompt']['type'] ?? null);
        $this->assertSame(['live_hi'], array_column($after['players']['p2']['success_lives'], 'instance_id'));
    }
}
