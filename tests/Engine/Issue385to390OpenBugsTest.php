<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Open Discord reports:
 * #385 Fantasy Ginko optional Energy must not pay before accept; free_cost skips pay
 * #386 Saikou Heart bumps this Live's score (+1 / +2 for both 1 and 5)
 * #387 Shizuku Live Start heart choice offers all six colors
 * #388 Riko pb2-002 activated WR Lives → deck bottom + Energy
 * #389 Kanamari pb2-000 Live Start WR Lives → deck top after double Aqours Baton
 * #390 Ruby pb2-018 On Enter CYaRon! Lives then opp Lives
 */
final class Issue385to390OpenBugsTest extends TestCase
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

    public function testFantasyGinkoOptionalDoesNotPayEnergyUntilAccepted(): void
    {
        $ginko = $this->card('PL!HS-pb1-004-P＋', 'ginko');
        $hand = $this->card('PL!HS-bp8-010-N', 'hand1');
        $p1 = $this->player('p1', 4);
        $p1['stage'] = ['left' => null, 'center' => $ginko, 'right' => null];
        $p1['hand'] = [$hand];
        $before = $this->energyActive($p1);
        $state = [
            'room_id' => 'T385A', 'status' => 'playing', 'seq' => 1, 'turn' => 2,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \resolveAbilityEffect($state, 'p1', $ginko, $ginko['abilities'][0], [
            'slot' => 'center', 'phase' => 'on_enter',
        ]);
        $this->assertSame('optional_discard_mill_add_wr_subunit_live', $state['pending_prompt']['type'] ?? null);
        $this->assertSame($before, $this->energyActive($state['players']['p1']), 'Energy must not be paid before Yes');

        $declined = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'no']);
        $this->assertSame($before, $this->energyActive($declined['players']['p1']), 'Decline must refund nothing / pay nothing');
        $this->assertArrayNotHasKey('pending_prompt', $declined);
    }

    public function testFantasyGinkoFreeCostSkipsEnergyAndDiscard(): void
    {
        $ginko = $this->card('PL!HS-pb1-004-P＋', 'ginko');
        $ab = $ginko['abilities'][0];
        $ab['free_cost'] = true;
        $p1 = $this->player('p1', 2);
        $p1['stage'] = ['left' => null, 'center' => $ginko, 'right' => null];
        $p1['waiting_room'] = [$this->card('PL!HS-bp1-021-L', 'cb_live')];
        $before = $this->energyActive($p1);
        $state = [
            'room_id' => 'T385B', 'status' => 'playing', 'seq' => 1, 'turn' => 2,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \resolveAbilityEffect($state, 'p1', $ginko, $ab, [
            'slot' => 'center', 'phase' => 'on_enter', 'free_cost' => true,
        ]);
        $this->assertSame('optional_discard_mill_add_wr_subunit_live', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'yes']);
        $this->assertSame($before, $this->energyActive($state['players']['p1']));
        $this->assertSame('pick_wr_live', $state['pending_prompt']['step'] ?? null);
    }

    public function testSaikouHeartScoreBonusWithBothOneAndFive(): void
    {
        $live = $this->card('PL!N-bp3-026-L', 'saikou');
        $one = $this->card('PL!N-bp1-027-L', 'score1');
        $five = $this->card('PL!N-bp3-028-L', 'score5');
        // Force printed scores for the Success pile check.
        $one['score'] = 1;
        $one['_printed_score'] = 1;
        $five['score'] = 5;
        $five['_printed_score'] = 5;
        $p1 = $this->player('p1');
        $p1['live_zone'] = [$live];
        $p1['success_lives'] = [$one, $five];
        $state = [
            'room_id' => 'T386', 'status' => 'playing', 'seq' => 1, 'turn' => 4,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $printed = intval($live['score'] ?? 3);
        $state = \resolveAbilityEffect($state, 'p1', $live, $live['abilities'][0], [
            'phase' => 'live_start',
        ]);
        $this->assertSame($printed + 2, intval($state['players']['p1']['live_zone'][0]['score'] ?? 0));
        $this->assertSame(2, intval($state['players']['p1']['live_zone'][0]['_effect_score_bonus'] ?? 0));
    }

    public function testShizukuHeartChoiceOffersAllSixColors(): void
    {
        $shizuku = $this->card('PL!N-bp1-003-P＋', 'shizuku');
        $ab = $shizuku['abilities'][1];
        $this->assertSame('optional_pay_energy', $ab['type'] ?? null);
        $p1 = $this->player('p1', 4);
        $p1['stage'] = ['left' => null, 'center' => $shizuku, 'right' => null];
        $state = [
            'room_id' => 'T387', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \resolveAbilityEffect($state, 'p1', $shizuku, $ab, [
            'slot' => 'center', 'phase' => 'live_start',
        ]);
        $this->assertSame('optional_pay_energy_live_start', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['choice' => 'yes']);
        $this->assertSame('choose_heart_modifier', $state['pending_prompt']['type'] ?? null);
        $choices = $state['pending_prompt']['choices'] ?? [];
        sort($choices);
        $this->assertSame(['blue', 'green', 'pink', 'purple', 'red', 'yellow'], $choices);
    }

    public function testRikoActivatedPutsLivesOnDeckBottomAndActivatesEnergy(): void
    {
        $riko = $this->card('PL!S-pb2-002-PP', 'riko');
        $liveA = $this->card('PL!S-bp5-022-L', 'liveA');
        $liveB = $this->card('PL!S-bp6-022-L', 'liveB');
        $p1 = $this->player('p1', 6);
        foreach ([0, 1, 2] as $i) {
            $p1['energy_zone'][$i]['active'] = false;
        }
        $p1['stage'] = ['left' => null, 'center' => $riko, 'right' => null];
        $p1['waiting_room'] = [$liveA, $liveB];
        $p1['hand'] = [];
        $before = $this->energyActive($p1);
        $state = [
            'room_id' => 'T388', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'live_attempt' => ['p1', 'p2'],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $state = \applyAction($state, 'p1', 'activate_ability', [
            'card_id' => 'riko', 'ability_index' => 0,
        ]);
        $this->assertSame('plspb2_wr_lives_deck_bottom_energy', $state['pending_prompt']['type'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', [
            'choice' => 'pick', 'card_ids' => ['liveA', 'liveB'],
        ]);
        $deck = $state['players']['p1']['main_deck'];
        $bottom = array_slice($deck, -2);
        $this->assertSame(['liveA', 'liveB'], array_column($bottom, 'instance_id'));
        $this->assertSame($before + 2, $this->energyActive($state['players']['p1']));
        $this->assertSame([], $state['players']['p1']['waiting_room']);
    }

    public function testKanamariLiveStartPutsLivesOnDeckTopAfterDoubleBaton(): void
    {
        $duo = $this->card('PL!S-pb2-000-DUO', 'duo');
        $duo['baton_count'] = 2;
        $duo['baton_member_groups'] = ['Sunshine', 'Sunshine'];
        $liveA = $this->card('PL!S-bp7-023-L', 'liveA');
        $liveB = $this->card('PL!S-bp6-022-L', 'liveB');
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => null, 'center' => $duo, 'right' => null];
        $p1['waiting_room'] = [$liveA, $liveB];
        $p1['main_deck'] = [
            ['instance_id' => 'p1-d1', 'card_no' => 'PL!S-bp6-022-L', 'card_type' => 'ライブ'],
            ['instance_id' => 'p1-d2', 'card_no' => 'PL!S-bp6-022-L', 'card_type' => 'ライブ'],
        ];
        $state = [
            'room_id' => 'T389', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'live_start_effects', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
        $ab = null;
        foreach ($duo['abilities'] as $row) {
            if (($row['type'] ?? '') === 'wr_lives_to_deck_top_if_double_baton_group') {
                $ab = $row;
            }
        }
        $this->assertIsArray($ab);
        $state = \resolveAbilityEffect($state, 'p1', $duo, $ab, [
            'slot' => 'center', 'phase' => 'live_start',
        ]);
        $this->assertSame('plspb2_wr_lives_deck_top', $state['pending_prompt']['type'] ?? null);
        $candIds = array_column($state['pending_prompt']['candidates'] ?? [], 'instance_id');
        sort($candIds);
        $this->assertSame(['liveA', 'liveB'], $candIds);
        $state = \applyAction($state, 'p1', 'resolve_prompt', [
            'choice' => 'pick', 'card_ids' => ['liveA', 'liveB'],
        ]);
        $this->assertSame([], $state['players']['p1']['waiting_room']);
        $deckIds = array_column($state['players']['p1']['main_deck'], 'instance_id');
        $handIds = array_column($state['players']['p1']['hand'], 'instance_id');
        $all = array_merge($deckIds, $handIds);
        $this->assertContains('liveA', $all);
        $this->assertContains('liveB', $all);
    }

    public function testRubyOnEnterOffersCyaRonThenOpponentLives(): void
    {
        $ruby = $this->card('PL!S-pb2-018-P＋', 'ruby');
        $cyaron = $this->card('PL!S-bp6-022-L', 'cyaron_live');
        $oppLive = $this->card('PL!N-bp1-027-L', 'opp_live');
        $p1 = $this->player('p1', 20);
        $p1['hand'] = [$ruby];
        $p1['waiting_room'] = [$cyaron];
        $p2 = $this->player('p2');
        $p2['waiting_room'] = [$oppLive];
        $state = [
            'room_id' => 'T390', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $p2],
        ];
        $state = \applyAction($state, 'p1', 'play_member', ['card_id' => 'ruby', 'slot' => 'center']);
        $this->assertSame('pick_wr_to_hand', $state['pending_prompt']['type'] ?? null);
        $this->assertSame('p1', $state['pending_prompt']['responder'] ?? null);
        $state = \applyAction($state, 'p1', 'resolve_prompt', ['card_id' => 'cyaron_live']);
        $this->assertSame('pick_wr_to_hand', $state['pending_prompt']['type'] ?? null);
        $this->assertSame('p2', $state['pending_prompt']['responder'] ?? null);
        $state = \applyAction($state, 'p2', 'resolve_prompt', ['card_id' => 'opp_live']);
        $this->assertContains('cyaron_live', array_column($state['players']['p1']['hand'], 'instance_id'));
        $this->assertContains('opp_live', array_column($state['players']['p2']['hand'], 'instance_id'));
    }
}
