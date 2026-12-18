<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Open Discord reports:
 * #391 Amazing Travel DNA Live Start WR Member → deck bottom, −green
 * #392 Hanamaru On Enter energy Wait when AZALEA green ≥5
 * #393 Dia continuous −3 cost when AZALEA green ≥5
 * #394 Kanan Live Success energy Wait when 3 distinct AZALEA names
 * #395 Kanamari empty "pick" must not silently finish
 */
final class Issue391to396PbLs02OpenBugsTest extends TestCase
{
    private function card(string $no, string $id): array
    {
        $c = \tcgCatalogCardByNo($no);
        $this->assertIsArray($c, $no);
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    private function player(string $id, int $energy = 8): array
    {
        return [
            'id' => $id, 'name' => strtoupper($id), 'hand' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'waiting_room' => [],
            'energy_zone' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-e$i", 'card_type' => 'エネルギー', 'active' => true,
            ], range(1, $energy)),
            'main_deck' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-d$i", 'card_no' => 'PL!S-bp5-022-L', 'card_type' => 'ライブ',
            ], range(1, 6)),
            'energy_deck' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-ed$i", 'card_type' => 'エネルギー', 'active' => false,
            ], range(1, 4)),
            'live_zone' => [], 'success_lives' => [],
        ];
    }

    private function energyWaitCount(array $p): int
    {
        $n = 0;
        foreach ($p['energy_zone'] ?? [] as $e) {
            if (is_array($e) && empty($e['active'])) {
                $n++;
            }
        }
        return $n;
    }

    private function abilityOf(array $card, string $type): array
    {
        foreach ($card['abilities'] ?? [] as $ab) {
            if (($ab['type'] ?? '') === $type) {
                return $ab;
            }
        }
        $this->fail("missing ability $type on " . ($card['card_no'] ?? '?'));
    }

    public function testAmazingTravelDnaLiveStartPutsMemberBottomAndReducesGreen(): void
    {
        $live = $this->card('PL!S-pb2-041-L', 'dna');
        $kanan = $this->card('PL!S-bp2-012-N', 'kanan');
        $dia = $this->card('PL!S-PR-028-PR', 'dia');
        $hana = $this->card('PL!S-PR-031-PR', 'hana');
        $wrMember = $this->card('PL!S-PR-016-PR', 'wr_dia'); // Dia cost 9, 2 green
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $kanan, 'center' => $dia, 'right' => $hana];
        $p1['waiting_room'] = [$wrMember];
        $p1['live_zone'] = [$live];
        $p1['main_deck'] = [
            ['instance_id' => 'p1-d1', 'card_no' => 'PL!S-bp5-022-L', 'card_type' => 'ライブ'],
        ];
        $state = [
            'room_id' => 'T391', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $ab = $this->abilityOf($live, 'wr_subunit_member_deck_bottom_reduce_green_hearts');
        $state = \resolveAbilityEffect($state, 'p1', $live, $ab, [
            'phase' => 'live_start',
        ]);
        $this->assertSame('plspb2_wr_member_deck_bottom_green', $state['pending_prompt']['type'] ?? null);
        // Resolve without advancing live_start_effects (incomplete Live Set state
        // would draw/shuffle and obscure the deck-bottom placement).
        $prompt = $state['pending_prompt'];
        unset($state['pending_prompt']);
        $state['phase'] = 'main_first';
        $state['pending_prompt'] = $prompt;
        $state = \plSPb2ResolvePrompt($state, 'p1', $prompt, 'pick', [
            'card_ids' => ['wr_dia'],
        ]);
        $this->assertSame([], $state['players']['p1']['waiting_room']);
        $deckIds = array_column($state['players']['p1']['main_deck'], 'instance_id');
        $this->assertSame('wr_dia', $deckIds[count($deckIds) - 1] ?? null);
        $lz = $state['players']['p1']['live_zone'][0] ?? null;
        $this->assertSame('dna', $lz['instance_id'] ?? null);
        $this->assertSame(2, intval($lz['hearts_color_reduction']['green'] ?? 0));
    }

    public function testHanamaruOnEnterEnergyWaitWhenAzaleaGreenOk(): void
    {
        $hana = $this->card('PL!S-pb2-016-R', 'hana');
        $a = $this->card('PL!S-PR-016-PR', 'a'); // 2 green
        $b = $this->card('PL!S-PR-019-PR', 'b'); // 2 green
        $c = $this->card('PL!S-PR-037-PR', 'c'); // 2 green → total 6 ≥ 5
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $a, 'center' => $hana, 'right' => $b];
        // Extra AZALEA not required for gate once a+b+hana greens sum ≥5; keep c off-stage.
        unset($c);
        $edBefore = count($p1['energy_deck']);
        $zoneBefore = count($p1['energy_zone']);
        $state = [
            'room_id' => 'T392', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $ab = $this->abilityOf($hana, 'energy_wait_from_deck_if_stage_subunit_heart_color_min');
        $state = \resolveAbilityEffect($state, 'p1', $hana, $ab, [
            'slot' => 'center', 'phase' => 'on_enter',
        ]);
        $log = implode("\n", $state['log'] ?? []);
        $this->assertStringNotContainsString('pending implementation', $log);
        $this->assertSame($edBefore - 1, count($state['players']['p1']['energy_deck']));
        $this->assertSame($zoneBefore + 1, count($state['players']['p1']['energy_zone']));
        $this->assertSame(1, $this->energyWaitCount($state['players']['p1']));
    }

    public function testDiaHandCostReducedWhenAzaleaGreenMinMet(): void
    {
        $dia = $this->card('PL!S-pb2-013-R', 'dia');
        $base = intval($dia['cost'] ?? 0);
        $this->assertGreaterThan(3, $base);
        $a = $this->card('PL!S-PR-016-PR', 'a'); // 2
        $b = $this->card('PL!S-PR-019-PR', 'b'); // 2
        $c = $this->card('PL!S-PR-037-PR', 'c'); // 2 → total 6 ≥ 5
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $a, 'center' => $b, 'right' => $c];
        $p1['hand'] = [$dia];
        $state = [
            'room_id' => 'T393', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $eff = \getEffectiveHandCost($state, 'p1', $dia);
        $this->assertSame($base - 3, $eff);
    }

    public function testKananLiveSuccessEnergyWaitWithThreeDistinctAzalea(): void
    {
        $kanan = $this->card('PL!S-pb2-012-R', 'kanan');
        $dia = $this->card('PL!S-PR-016-PR', 'dia');
        $hana = $this->card('PL!S-PR-019-PR', 'hana');
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $kanan, 'center' => $dia, 'right' => $hana];
        $edBefore = count($p1['energy_deck']);
        $waitBefore = $this->energyWaitCount($p1);
        $state = [
            'room_id' => 'T394', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'live_success', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $ab = $this->abilityOf($kanan, 'if_stage_subunit_distinct_names');
        $state = \resolveAbilityEffect($state, 'p1', $kanan, $ab, [
            'phase' => 'live_success', 'slot' => 'left',
        ]);
        $log = implode("\n", $state['log'] ?? []);
        $this->assertStringNotContainsString('pending implementation', $log);
        $this->assertSame($waitBefore + 1, $this->energyWaitCount($state['players']['p1']));
        $this->assertSame($edBefore - 1, count($state['players']['p1']['energy_deck']));
    }

    public function testKanamariEmptyPickDoesNotSilentlyFinish(): void
    {
        $duo = $this->card('PL!S-pb2-000-DUO', 'duo');
        $duo['baton_count'] = 2;
        $duo['baton_member_groups'] = ['Sunshine', 'Sunshine'];
        $liveA = $this->card('PL!S-bp7-023-L', 'liveA');
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => null, 'center' => $duo, 'right' => null];
        $p1['waiting_room'] = [$liveA];
        $state = [
            'room_id' => 'T395', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $ab = $this->abilityOf($duo, 'wr_lives_to_deck_top_if_double_baton_group');
        $state = \resolveAbilityEffect($state, 'p1', $duo, $ab, [
            'slot' => 'center', 'phase' => 'live_start',
        ]);
        $this->assertSame('plspb2_wr_lives_deck_top', $state['pending_prompt']['type'] ?? null);
        $this->expectException(\Exception::class);
        \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'pick']);
    }
}
