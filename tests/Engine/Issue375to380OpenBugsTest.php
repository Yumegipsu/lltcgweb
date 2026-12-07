<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Open Discord reports:
 * #375 Center-only Live Start fired from a side slot
 * #376 Leah area-move Energy after BP7 Position/Formation Change
 * #377 Ruby Saint Snow WR pick omitted dual-group Awaken the Power
 * #380 START!! True dreams put a non-Liella Yell card on deck
 */
final class Issue375to380OpenBugsTest extends TestCase
{
    private function card(string $no, string $id): array
    {
        $c = \tcgCatalogCardByNo($no);
        $this->assertIsArray($c, $no);
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    private function player(string $id, int $energy = 20): array
    {
        return [
            'id' => $id, 'name' => strtoupper($id), 'hand' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'waiting_room' => [],
            'energy_zone' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-e$i", 'card_type' => 'エネルギー', 'active' => true,
            ], range(1, $energy)),
            'main_deck' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-d$i", 'card_no' => 'PL!N-bp1-007-P', 'card_type' => 'メンバー',
            ], range(1, 6)),
            'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
        ];
    }

    private function energyActive(array $p): int
    {
        $n = 0;
        foreach ($p['energy_zone'] ?? [] as $e) {
            if (!empty($e['active'])) {
                $n++;
            }
        }
        return $n;
    }

    public function testChisatoCenterLiveStartDoesNotFireFromTheSide(): void
    {
        $chisato = $this->card('PL!SP-bp5-003-P', 'chi');
        $chisato['active'] = false;
        $other = $this->card('PL!S-bp5-009-R', 'other');
        $other['active'] = false;
        $ab = null;
        foreach ($chisato['abilities'] as $row) {
            if (($row['type'] ?? '') === 'live_start_activate_all_group_and_energy') {
                $ab = $row;
            }
        }
        $this->assertIsArray($ab);

        $p1 = $this->player('p1', 4);
        foreach ($p1['energy_zone'] as &$e) {
            $e['active'] = false;
        }
        unset($e);
        $p1['stage'] = ['left' => $chisato, 'center' => $other, 'right' => null];
        $state = [
            'room_id' => 'T375', 'status' => 'playing', 'seq' => 1, 'turn' => 4,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \resolveAbilityEffect($state, 'p1', $chisato, $ab, ['phase' => 'live_start', 'slot' => 'left']);
        $this->assertSame(0, $this->energyActive($state['players']['p1']), 'side slot must not untap Energy');
        $this->assertFalse(!empty($state['players']['p1']['stage']['left']['active']));
        $this->assertFalse(!empty($state['players']['p1']['stage']['center']['active']));

        $p1['stage'] = ['left' => $other, 'center' => $chisato, 'right' => null];
        $state['players']['p1'] = $p1;
        $state = \resolveAbilityEffect($state, 'p1', $chisato, $ab, ['phase' => 'live_start', 'slot' => 'center']);
        $this->assertSame(4, $this->energyActive($state['players']['p1']), 'Center Chisato untaps Energy');
        $this->assertTrue(!empty($state['players']['p1']['stage']['center']['active']));
    }

    public function testLeahActivatesEnergyAfterRubyPositionChangeToCenter(): void
    {
        $leah = $this->card('PL!S-bp5-222-R', 'leah');
        $aqours = $this->card('PL!S-bp5-009-R', 'ruby009');
        $ruby = $this->card('PL!S-bp7-018-N', 'ruby018');
        $p1 = $this->player('p1', 20);
        foreach ([1, 2, 3] as $i) {
            $p1['energy_zone'][$i - 1]['active'] = false;
        }
        $p1['stage'] = ['left' => $leah, 'center' => $aqours, 'right' => null];
        $p1['hand'] = [$ruby];
        $state = [
            'room_id' => 'T376A', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $before = $this->energyActive($p1);
        $state = \applyAction($state, 'p1', 'play_member', ['card_id' => 'ruby018', 'slot' => 'right']);
        $this->assertSame('bp7_pick_stage_member', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'left', 'slot' => 'left', 'card_id' => 'leah']);
        $this->assertSame('center', \findMemberSlot($state['players']['p1'], 'leah'));
        $this->assertSame($before - 4 + 2, $this->energyActive($state['players']['p1']), 'Leah auto activates 2 Energy after moving');
    }

    public function testLeahActivatesEnergyAfterKananFormationChange(): void
    {
        $leah = $this->card('PL!S-bp5-222-R', 'leah');
        $aqours = $this->card('PL!S-bp5-009-R', 'ruby009');
        $kanan = $this->card('PL!S-bp7-012-N', 'kanan012');
        $p1 = $this->player('p1', 20);
        foreach ([1, 2, 3] as $i) {
            $p1['energy_zone'][$i - 1]['active'] = false;
        }
        $p1['stage'] = ['left' => $leah, 'center' => $aqours, 'right' => null];
        $p1['hand'] = [$kanan];
        $state = [
            'room_id' => 'T376B', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $before = $this->energyActive($p1);
        $state = \applyAction($state, 'p1', 'play_member', ['card_id' => 'kanan012', 'slot' => 'right']);
        $this->assertSame('bp7_confirm', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'yes']);
        $this->assertNotSame('left', \findMemberSlot($state['players']['p1'], 'leah'));
        $this->assertSame($before - 17 + 2, $this->energyActive($state['players']['p1']), 'Leah auto activates 2 Energy after Formation Change');
    }

    public function testRubySaintSnowPickIncludesAwakenThePower(): void
    {
        $awaken = $this->card('PL!S-bp5-023-L', 'awaken');
        $this->assertTrue(\cardMatchesSubunit($awaken, 'Saint Snow'));
        $p1 = $this->player('p1');
        $p1['hand'] = [$this->card('PL!S-bp5-009-R', 'ruby')];
        $p1['waiting_room'] = [
            $awaken,
            $this->card('PL!S-bp5-022-L', 'selfcontrol'),
            $this->card('PL!N-bp1-007-P', 'other'),
        ];
        $state = [
            'room_id' => 'T377', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \applyAction($state, 'p1', 'play_member', ['card_id' => 'ruby', 'slot' => 'center']);
        $this->assertSame('sbp5_pay_energy_wr_subunit_blade', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'yes']);
        $ids = array_column($state['pending_prompt']['candidates'] ?? [], 'instance_id');
        sort($ids);
        $this->assertSame(['awaken', 'selfcontrol'], $ids);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['card_id' => 'awaken']);
        $this->assertSame(['awaken'], array_column($state['players']['p1']['hand'], 'instance_id'));
    }

    public function testTrueDreamsYellPickRejectsNonLiellaCards(): void
    {
        $live = $this->card('PL!SP-bp7-023-L', 'dreams');
        $niji = $this->card('PL!N-bp8-029-L', 'circle');
        $liella = $this->card('PL!SP-bp7-023-L', 'dreams2');
        $p1 = $this->player('p1');
        $p1['live_zone'] = [$live];
        $p1['_pending_yell_wr'] = [$niji, $liella];
        $state = [
            'room_id' => 'T380', 'status' => 'playing', 'seq' => 1, 'turn' => 4,
            'phase' => 'live_success', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'live_attempt' => ['p1'],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \resolveAbilityEffect($state, 'p1', $live, $live['abilities'][0], [
            'yell_cards' => [$niji, $liella],
            'phase' => 'live_success',
        ]);
        $pr = $state['pending_prompt'] ?? [];
        $this->assertSame('live_success_pick_yell_deck_top', $pr['type'] ?? null);
        $this->assertSame(['dreams2'], array_column($pr['candidates'] ?? [], 'instance_id'));
        $this->assertStringContainsString('Liella!', (string)($pr['prompt'] ?? ''));

        $blocked = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'pick', 'card_id' => 'circle']);
        $this->assertSame('live_success_pick_yell_deck_top', $blocked['pending_prompt']['type'] ?? null);
        $this->assertNotSame('circle', $blocked['players']['p1']['main_deck'][0]['instance_id'] ?? '');

        $ok = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'pick', 'card_id' => 'dreams2']);
        $this->assertSame('dreams2', $ok['players']['p1']['main_deck'][0]['instance_id'] ?? '');
    }

    public function testUnfilteredYellDeckTopStillOffersAnyRevealedCard(): void
    {
        $kaho = $this->card('PL!HS-bp6-001-P', 'kaho');
        $niji = $this->card('PL!N-bp8-029-L', 'circle');
        $state = [
            'room_id' => 'T380B', 'status' => 'playing', 'seq' => 1, 'turn' => 4,
            'phase' => 'live_success', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => [
                'p1' => array_merge($this->player('p1'), [
                    'stage' => ['left' => null, 'center' => $kaho, 'right' => null],
                    '_pending_yell_wr' => [$niji],
                ]),
                'p2' => $this->player('p2'),
            ],
        ];
        $ab = null;
        foreach ($kaho['abilities'] as $row) {
            if (($row['type'] ?? '') === 'live_success_pick_yell_deck_top') {
                $ab = $row;
            }
        }
        $this->assertIsArray($ab);
        $state = \resolveAbilityEffect($state, 'p1', $kaho, $ab, [
            'yell_cards' => [$niji],
            'phase' => 'live_success',
        ]);
        $this->assertSame(['circle'], array_column($state['pending_prompt']['candidates'] ?? [], 'instance_id'));
    }
}
