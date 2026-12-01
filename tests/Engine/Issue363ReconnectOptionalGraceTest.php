<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/** #363: force reconnect must not auto-skip an optional skill that timed out mid-refresh. */
final class Issue363ReconnectOptionalGraceTest extends TestCase
{
    private function stateWithOptionalPrompt(): array
    {
        return [
            'status' => 'playing',
            'phase' => 'main_first',
            'seq' => 10,
            'turn' => 3,
            'active_player' => 'p1',
            'mode' => 'casual',
            'phase_timer_cfg' => ['enabled' => true, 'duration' => 60],
            'phase_timer' => [
                'deadlines' => ['p1' => time() - 5, 'p2' => null],
                'durations' => ['p1' => 60, 'p2' => null],
                'window_ids' => ['p1' => 1, 'p2' => null],
                'paused_remaining' => ['p1' => null, 'p2' => null],
                'next_window_id' => 1,
            ],
            'pending_prompt' => [
                'type' => 'optional_discard_prompt',
                'optional' => true,
                'owner' => 'p1',
                'responder' => 'p1',
                'source_id' => 'm1',
                'choices' => ['yes', 'skip'],
                'prompt' => 'Use optional effect?',
            ],
            'players' => [
                'p1' => [
                    'id' => 'p1', 'name' => 'P1', 'token' => 'tok-p1',
                    'hand' => [], 'waiting_room' => [],
                    'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'energy_zone' => [], 'main_deck' => [], 'live_zone' => [], 'success_lives' => [],
                ],
                'p2' => [
                    'id' => 'p2', 'name' => 'P2', 'token' => 'tok-p2',
                    'hand' => [], 'waiting_room' => [],
                    'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'energy_zone' => [], 'main_deck' => [], 'live_zone' => [], 'success_lives' => [],
                ],
            ],
            'log' => [],
        ];
    }

    public function testExpiredOptionalGetsOneReconnectGrace(): void
    {
        $state = $this->stateWithOptionalPrompt();
        $this->assertTrue(\grantReconnectOptionalPromptGrace($state, 'tok-p1'));
        $this->assertNotNull($state['pending_prompt'] ?? null);
        $this->assertGreaterThan(time(), intval($state['phase_timer']['deadlines']['p1'] ?? 0));
        $this->assertSame(
            \promptTimerKey($state['pending_prompt']),
            $state['phase_timer']['reconnect_grace_key'] ?? null
        );
        // Second force reconnect on the same prompt must not keep extending forever.
        $state['phase_timer']['deadlines']['p1'] = time() - 1;
        $this->assertFalse(\grantReconnectOptionalPromptGrace($state, 'tok-p1'));
    }

    public function testMandatoryPromptDoesNotGetGrace(): void
    {
        $state = $this->stateWithOptionalPrompt();
        $state['pending_prompt'] = [
            'type' => 'bp7_pick_stage_member',
            'owner' => 'p1',
            'responder' => 'p1',
            'source_id' => 'm1',
            'candidates' => [['slot' => 'center', 'instance_id' => 'm1']],
            'prompt' => 'Choose a Member.',
        ];
        $this->assertFalse(\grantReconnectOptionalPromptGrace($state, 'tok-p1'));
    }
}
