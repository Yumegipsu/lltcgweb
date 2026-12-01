<?php
declare(strict_types=1);

namespace Tests\Engine;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/effects.php';

/**
 * Engine coverage for 2026-11 skill-bearing PR promos.
 */
final class NewPrPromoSkills202611Test extends TestCase
{
    private function baseState(): array
    {
        return [
            'room_id' => 'TEST',
            'status' => 'playing',
            'seq' => 1,
            'turn' => 1,
            'phase' => 'main_first',
            'first_player' => 'p1',
            'active_player' => 'p1',
            'log' => [],
            'live_modifiers' => [
                'p1' => ['blade_bonus' => 0, 'bonus_hearts' => [], 'score_bonus' => 0],
                'p2' => ['blade_bonus' => 0, 'bonus_hearts' => [], 'score_bonus' => 0],
            ],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'P1',
                    'hand' => [],
                    'main_deck' => [],
                    'waiting_room' => [],
                    'energy_zone' => [],
                    'stage' => ['center' => null, 'left' => null, 'right' => null],
                    'live_zone' => [],
                    'success_lives' => [],
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'P2',
                    'hand' => [],
                    'main_deck' => [],
                    'waiting_room' => [],
                    'energy_zone' => [],
                    'stage' => ['center' => null, 'left' => null, 'right' => null],
                    'live_zone' => [],
                    'success_lives' => [],
                ],
            ],
        ];
    }

    public function testCardsJsonHasAbilitiesForNewSkillPrs(): void
    {
        $cards = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/cards.json'),
            true
        )['cards'] ?? [];
        $by = [];
        foreach ($cards as $c) {
            $by[$c['card_no'] ?? ''] = $c;
        }
        $nos = [
            'PL!-bp3-001-PR',
            'PL!-PR-027-PR',
            'PL!N-PR-036-PR',
            'PL!N-PR-037-PR',
            'PL!N-PR-038-PR',
            'PL!N-PR-039-PR',
            'PL!SP-PR-033-PR',
            'PL!SP-PR-034-PR',
            'PL!SP-PR-035-PR',
            'PL!HS-bp5-008-PR',
            'PL!HS-PR-043-PR',
        ];
        foreach ($nos as $no) {
            $this->assertNotEmpty($by[$no]['abilities'] ?? null, $no);
            $this->assertNotSame('', trim((string)($by[$no]['text'] ?? '')), $no . ' EN text');
        }
    }

    public function testAddFromWrIfSuccessScore(): void
    {
        $state = $this->baseState();
        $state['players']['p1']['success_lives'] = [
            ['card_type' => 'ライブ', 'score' => 6],
            ['card_type' => 'ライブ', 'score' => 5],
        ];
        $state['players']['p1']['waiting_room'] = [[
            'instance_id' => 'wr1',
            'name_en' => 'Any Card',
            'card_type' => 'メンバー',
            'cost' => 3,
        ]];
        $rin = [
            'instance_id' => 'rin1',
            'name_en' => 'Rin Hoshizora',
            'card_type' => 'メンバー',
            'abilities' => [[
                'trigger' => 'on_enter',
                'type' => 'add_from_wr_if_success_score',
                'min_success_score_sum' => 11,
                'filter' => '',
                'count' => 1,
            ]],
        ];
        $state = resolveAbilityEffect($state, 'p1', $rin, $rin['abilities'][0], [
            'phase' => 'on_enter',
        ]);
        $this->assertNotEmpty($state['pending_prompt'] ?? null);
        $this->assertContains(
            $state['pending_prompt']['type'] ?? '',
            ['pick_wr_to_hand', 'add_from_wr', 'pick_wr'],
            'expected a Waiting Room pick prompt'
        );
    }

    public function testBatonIncomingBladeMaxCost(): void
    {
        $state = $this->baseState();
        $incoming = [
            'instance_id' => 'in1',
            'name_en' => 'Incoming',
            'card_type' => 'メンバー',
            'cost' => 11,
            'live_blade_bonus' => 0,
        ];
        $state['players']['p1']['stage']['center'] = $incoming;
        $leaving = [
            'instance_id' => 'out1',
            'name_en' => 'Rina',
            'card_type' => 'メンバー',
            'abilities' => [[
                'trigger' => 'on_leave_stage',
                'type' => 'on_leave_baton_incoming_blade',
                'max_cost' => 11,
                'amount' => 2,
            ]],
        ];
        $state = resolveAbilityEffect($state, 'p1', $leaving, $leaving['abilities'][0], [
            'baton_incoming' => $incoming,
        ]);
        $this->assertSame(2, intval($state['players']['p1']['stage']['center']['live_blade_bonus'] ?? 0));

        $state2 = $this->baseState();
        $high = array_merge($incoming, ['cost' => 12, 'live_blade_bonus' => 0]);
        $state2['players']['p1']['stage']['center'] = $high;
        $state2 = resolveAbilityEffect($state2, 'p1', $leaving, $leaving['abilities'][0], [
            'baton_incoming' => $high,
        ]);
        $this->assertSame(0, intval($state2['players']['p1']['stage']['center']['live_blade_bonus'] ?? 0));
    }

    public function testLiveScoreIfOppYellCount(): void
    {
        $state = $this->baseState();
        $state['players']['p2']['yell_cards'] = array_fill(0, 12, [
            'instance_id' => 'y',
            'card_type' => 'メンバー',
        ]);
        // Distinct ids for realism
        foreach ($state['players']['p2']['yell_cards'] as $i => &$c) {
            $c['instance_id'] = 'y' . $i;
        }
        unset($c);
        $mia = [
            'instance_id' => 'mia1',
            'name_en' => 'Mia Taylor',
            'card_type' => 'メンバー',
            'abilities' => [[
                'trigger' => 'live_success',
                'type' => 'live_score_if_opp_yell_count',
                'min_count' => 12,
                'amount' => 1,
            ]],
        ];
        $state = resolveAbilityEffect($state, 'p1', $mia, $mia['abilities'][0], [
            'phase' => 'live_success',
        ]);
        $this->assertSame(1, intval($state['live_modifiers']['p1']['score_bonus'] ?? 0));
    }

    public function testOptionalWrMembersDeckBottomHeartsBladePrompt(): void
    {
        $state = $this->baseState();
        $state['players']['p1']['waiting_room'] = [
            [
                'instance_id' => 'm1',
                'name_en' => 'A',
                'card_type' => 'メンバー',
                'hearts' => [['color' => 'yellow', 'count' => 6]],
            ],
            [
                'instance_id' => 'm2',
                'name_en' => 'B',
                'card_type' => 'メンバー',
                'hearts' => [['color' => 'pink', 'count' => 6]],
            ],
        ];
        $kanata = [
            'instance_id' => 'k1',
            'name_en' => 'Kanata Konoe',
            'card_type' => 'メンバー',
            'abilities' => [[
                'trigger' => 'live_start',
                'type' => 'optional_wr_members_deck_bottom_hearts_blade',
                'exact_pick' => 2,
                'min_hearts' => 12,
                'blade' => 3,
            ]],
        ];
        $state['players']['p1']['stage']['center'] = $kanata;
        $GLOBALS['TUT_PERF_MANUAL_PHASES'] = true;
        try {
            $state = resolveAbilityEffect($state, 'p1', $kanata, $kanata['abilities'][0], [
                'phase' => 'live_start',
                'slot' => 'center',
            ]);
            $this->assertSame('optional_wr_members_deck_bottom_hearts_blade', $state['pending_prompt']['type'] ?? null);

            $state = actionResolvePrompt($state, 'p1', ['choice' => 'yes']);
            $this->assertSame('pick_members', $state['pending_prompt']['step'] ?? null);
            $state = actionResolvePrompt($state, 'p1', ['card_ids' => ['m1', 'm2']]);
            $this->assertNull($state['pending_prompt'] ?? null);
            $this->assertSame(3, intval($state['players']['p1']['stage']['center']['live_blade_bonus'] ?? 0));
            $this->assertCount(2, $state['players']['p1']['main_deck']);
            $this->assertCount(0, $state['players']['p1']['waiting_room']);
        } finally {
            unset($GLOBALS['TUT_PERF_MANUAL_PHASES']);
        }
    }

    public function testPromptRendererHasHeartsBladePickBranch(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/client/js/prompt-renderer.js');
        $this->assertStringContainsString(
            "pr?.type==='optional_wr_members_deck_bottom_hearts_blade'&&pr.step==='pick_members'",
            $js
        );
    }
}
