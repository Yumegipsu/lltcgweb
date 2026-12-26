<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Open Discord reports for Sunshine DUO:
 * #404 Dia discard any hand card
 * #405 Chika stack / unstack Lives
 * #406 Braveheart Coaster Live Start
 * #407 Hop? Step? Jump! Live Success
 * #408 Mari WR bottom + Wait
 * #409 Riko Always Blade + On Enter Wait
 * #410 Mari draw or Blue heart / surplus wipe
 * #411 New Romantic Sailors
 */
final class Issue404to411PbLs02OpenBugsTest extends TestCase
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
            ], range(1, 8)),
            'energy_deck' => [],
            'live_zone' => [], 'success_lives' => [],
        ];
    }

    private function state(array $p1, array $p2, string $phase = 'main_first'): array
    {
        return [
            'room_id' => 'T404', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => $phase, 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => $p2],
        ];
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

    private function logText(array $state): string
    {
        return implode("\n", array_map(
            static fn($e) => is_array($e) ? (string)($e['msg'] ?? $e['message'] ?? '') : (string)$e,
            $state['log'] ?? []
        ));
    }

    public function testDiaDiscardAcceptsAnyHandCard(): void
    {
        $dia = $this->card('PL!S-pb2-031-N', 'dia');
        $member = $this->card('PL!S-pb2-001-R', 'hand-member');
        $greenLive = $this->card('PL!S-bp5-022-L', 'top-live');
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $dia;
        $p1['hand'] = [$member];
        $p1['main_deck'] = [$greenLive, $this->card('PL!S-pb2-001-R', 'top-m')];
        $state = $this->state($p1, $this->player('p2'));
        $ab = $this->abilityOf($dia, 'optional_discard_look_reveal');
        $state = \resolveAbilityEffect($state, 'p1', $dia, $ab, ['slot' => 'center', 'phase' => 'on_enter']);
        $this->assertSame('plspb2_optional_discard_look', $state['pending_prompt']['type'] ?? null);
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));

        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'yes', [
            'discard_ids' => ['hand-member'],
        ]);
        $this->assertSame([], $state['players']['p1']['hand']);
        $seen = array_merge(
            array_column($state['players']['p1']['waiting_room'], 'instance_id'),
            array_column($state['players']['p1']['main_deck'], 'instance_id'),
            array_column($state['surveil_stash'] ?? [], 'instance_id')
        );
        $this->assertContains('hand-member', $seen);
        $this->assertSame('pick_looked_deck_hand', $state['pending_prompt']['type'] ?? null);
    }

    public function testYouLookRevealRejectsBladeHeartMember(): void
    {
        $blade = $this->card('PL!S-pb2-001-R', 'blade');
        $this->assertNotEmpty($blade['blade_hearts'] ?? []);
        $this->assertFalse(\cardMatchesLookPick($blade, [
            'filter' => 'member',
            'group' => 'Sunshine',
            'no_blade_heart' => true,
        ]));
        $plain = $this->card('PL!S-pb2-031-N', 'plain');
        $this->assertTrue(\cardMatchesLookPick($plain, [
            'filter' => 'member',
            'group' => 'Sunshine',
            'no_blade_heart' => true,
        ]));
    }

    public function testChikaStacksLiveAndUnstacksForBlade(): void
    {
        $chika = $this->card('PL!S-pb2-001-R', 'chika');
        $live = $this->card('PL!S-pb2-039-L', 'aq-live');
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $chika;
        $p1['waiting_room'] = [$live];
        $state = $this->state($p1, $this->player('p2'), 'live_performance_first');
        $state = \plSPb2ResolveAutoOnLiveWr($state, 'p1', $live);
        $this->assertSame('plspb2_chika_stack', $state['pending_prompt']['type'] ?? null);
        $state['phase'] = 'main_first';
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'yes', []);
        $stacked = $state['players']['p1']['stage']['center']['stacked_members'] ?? [];
        $this->assertSame('aq-live', $stacked[0]['instance_id'] ?? null);
        $this->assertNotContains('aq-live', array_column($state['players']['p1']['waiting_room'], 'instance_id'));

        $ab = $this->abilityOf($chika, 'unstack_lives_to_deck_top_blade_per');
        $state['phase'] = 'live_start_effects';
        $before = \getMemberBlade($state['players']['p1']['stage']['center'], $state, 'p1', 'center');
        $state = \resolveAbilityEffect($state, 'p1', $state['players']['p1']['stage']['center'], $ab, [
            'slot' => 'center', 'phase' => 'live_start',
        ]);
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $this->assertSame('aq-live', $state['players']['p1']['main_deck'][0]['instance_id'] ?? null);
        $after = \getMemberBlade($state['players']['p1']['stage']['center'], $state, 'p1', 'center');
        $this->assertSame($before + 1, $after);
    }

    public function testBraveheartAppliesBothThresholds(): void
    {
        $live = $this->card('PL!S-pb2-040-L', 'brave');
        $a = $this->card('PL!S-pb2-001-R', 'c1');
        $b = $this->card('PL!S-pb2-032-N', 'c2');
        $p1 = $this->player('p1', 8);
        $p2 = $this->player('p2', 8);
        $p1['stage'] = ['left' => $a, 'center' => $b, 'right' => null];
        $p1['hand'] = array_map(fn(int $i) => $this->card('PL!S-pb2-001-R', "h1$i"), range(1, 6));
        $p2['hand'] = array_map(fn(int $i) => $this->card('PL!S-pb2-001-R', "h2$i"), range(1, 6));
        $p1['live_zone'] = [$live];
        $state = $this->state($p1, $p2, 'live_start_effects');
        $ab = $this->abilityOf($live, 'score_and_hearts_if_subunit_hand_energy_thresholds');
        $printed = intval($live['score'] ?? 0);
        $state = \resolveAbilityEffect($state, 'p1', $live, $ab, ['phase' => 'live_start']);
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $lz = $state['players']['p1']['live_zone'][0];
        $this->assertSame($printed + 2, intval($lz['score'] ?? 0));
        $this->assertSame(2, intval($lz['hearts_color_increase']['red'] ?? 0));
    }

    public function testHopDrawsAndAddsWhenSameUnitDistinctNames(): void
    {
        $live = $this->card('PL!S-pb2-039-L', 'hop');
        $p1 = $this->player('p1');
        $p1['stage'] = [
            'left' => $this->card('PL!S-pb2-001-R', 'chika'),
            'center' => $this->card('PL!S-pb2-032-N', 'you'),
            'right' => $this->card('PL!S-pb2-027-N', 'ruby'),
        ];
        $this->assertTrue(\cardMatchesSubunit($p1['stage']['left'], 'CYaRon！'));
        $this->assertTrue(\cardMatchesSubunit($p1['stage']['center'], 'CYaRon！'));
        $this->assertTrue(\cardMatchesSubunit($p1['stage']['right'], 'CYaRon！'), $third['card_no'] ?? '');
        $wr = $this->card('PL!S-pb2-039-L', 'wr-live');
        $p1['waiting_room'] = [$wr];
        $state = $this->state($p1, $this->player('p2'), 'live_success');
        $ab = $this->abilityOf($live, 'draw_if_stage_same_subunit_group_trio');
        $deckBefore = count($state['players']['p1']['main_deck']);
        $state = \resolveAbilityEffect($state, 'p1', $live, $ab, ['phase' => 'live_success']);
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $this->assertSame($deckBefore - 1, count($state['players']['p1']['main_deck']));
        $this->assertNotEmpty($state['pending_prompt'] ?? null, 'distinct names should offer a Waiting Room add');
    }

    public function testMariPutsThreeDistinctGuiltyKissBottomThenWaits(): void
    {
        $mari = $this->card('PL!S-pb2-026-N', 'mari');
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $mari;
        $p1['waiting_room'] = [
            $this->card('PL!S-pb2-011-R', 'wr-riko'),
            $this->card('PL!S-pb2-017-R', 'wr-mari'),
            $this->card('PL!S-pb2-024-N', 'wr-gk'),
        ];
        $opp = $this->card('PL!S-pb2-001-R', 'opp');
        $this->assertLessThanOrEqual(2, intval($opp['blade'] ?? 0));
        $p2 = $this->player('p2');
        $p2['stage']['center'] = $opp;
        $state = $this->state($p1, $p2);
        $ab = $this->abilityOf($mari, 'wr_distinct_subunit_deck_bottom_wait_opp_max_printed_blade');
        $state = \resolveAbilityEffect($state, 'p1', $mari, $ab, ['slot' => 'center', 'phase' => 'on_enter']);
        $this->assertSame('plspb2_mari_wr_bottom', $state['pending_prompt']['type'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'pick', [
            'card_ids' => ['wr-riko', 'wr-mari', 'wr-gk'],
        ]);
        $this->assertSame([], $state['players']['p1']['waiting_room']);
        $this->assertSame('plspb2_pick_opp_member', $state['pending_prompt']['type'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'opp', []);
        $this->assertTrue(!empty($state['players']['p2']['stage']['center']['in_wait']));
    }

    public function testRikoAlwaysBladeAndOnEnterWait(): void
    {
        $riko = $this->card('PL!S-pb2-011-R', 'riko');
        $left = $this->card('PL!S-pb2-001-R', 'left');
        $left['in_wait'] = true;
        $left['active'] = false;
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $left, 'center' => $riko, 'right' => null];
        $gkLive = $this->card('PL!S-pb2-042-L', 'gk-live');
        $p1['live_zone'] = [$gkLive];
        $opp = $this->card('PL!S-pb2-001-R', 'opp');
        $p2 = $this->player('p2');
        $p2['stage']['center'] = $opp;
        $state = $this->state($p1, $p2);
        $base = intval($riko['blade'] ?? 0);
        $side = \getMemberBlade($left, $state, 'p1', 'left');
        $this->assertSame($base + $side, \getMemberBlade($riko, $state, 'p1', 'center'));

        $ab = $this->abilityOf($riko, 'wait_opp_lower_blade_than_self');
        $state = \resolveAbilityEffect($state, 'p1', $riko, $ab, ['slot' => 'center', 'phase' => 'on_enter']);
        $this->assertSame('plspb2_pick_opp_member', $state['pending_prompt']['type'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'opp', []);
        $this->assertTrue(!empty($state['players']['p2']['stage']['center']['in_wait']));
    }

    public function testMariChoiceGrantsBlueHeartAndWipesOpponentSurplus(): void
    {
        $mari = $this->card('PL!S-pb2-017-R', 'mari');
        $other = $this->card('PL!S-pb2-026-N', 'gk');
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $other, 'center' => $mari, 'right' => null];
        $state = $this->state($p1, $this->player('p2'));
        $ab = $this->abilityOf($mari, 'choose_draw_or_blue_heart_surplus_wipe_if_other_subunit');
        $state = \resolveAbilityEffect($state, 'p1', $mari, $ab, ['slot' => 'center', 'phase' => 'on_enter']);
        $this->assertSame('plspb2_mari_choice', $state['pending_prompt']['type'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'heart', []);
        $this->assertContains('blue', $state['live_modifiers']['p1']['bonus_hearts'] ?? []);
        $state['_live_excess_hearts'] = ['p1' => 0, 'p2' => 3];
        $state['_live_excess_heart_colors'] = ['p1' => [], 'p2' => ['red', 'red', 'red']];
        $state = \plSPb2WipeSurplusAtPerformanceEnd($state, 'p2');
        $this->assertSame(0, intval($state['_live_excess_hearts']['p2']));
        $this->assertSame([], $state['_live_excess_heart_colors']['p2']);
    }

    public function testSailorsWaitThenResolveOnEnter(): void
    {
        $live = $this->card('PL!S-pb2-042-L', 'sailors');
        $a = $this->card('PL!S-pb2-026-N', 'gk-a');
        $b = $this->card('PL!S-pb2-024-N', 'gk-b');
        $p1 = $this->player('p1');
        $p1['stage'] = ['left' => $a, 'center' => $b, 'right' => null];
        $p1['live_zone'] = [$live];
        $p1['hand'] = [$this->card('PL!S-pb2-001-R', 'discard-me')];
        $p1['waiting_room'] = [
            $this->card('PL!S-pb2-011-R', 'wr-riko'),
            $this->card('PL!S-pb2-017-R', 'wr-mari'),
            $this->card('PL!S-pb2-024-N', 'wr-gk'),
        ];
        $state = $this->state($p1, $this->player('p2'), 'main_first');
        $ab = $this->abilityOf($live, 'wait_distinct_subunit_score_then_resolve_on_enter');
        $printed = intval($live['score'] ?? 0);
        $state = \resolveAbilityEffect($state, 'p1', $live, $ab, ['phase' => 'live_start']);
        $this->assertSame('plspb2_sailors', $state['pending_prompt']['type'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'yes', [
            'card_ids' => ['gk-a', 'gk-b'],
        ]);
        $this->assertSame($printed + 1, intval($state['players']['p1']['live_zone'][0]['score'] ?? 0));
        $this->assertTrue(!empty($state['players']['p1']['stage']['left']['in_wait']));
        $this->assertSame('on_enter', $state['pending_prompt']['step'] ?? null);
        $state = \plSPb2ResolvePrompt($state, 'p1', $state['pending_prompt'], 'gk-a', []);
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        // Mari 026 On Enter should offer the WR bottom prompt (cost still unpaid / optional).
        $this->assertSame('plspb2_mari_wr_bottom', $state['pending_prompt']['type'] ?? null);
    }
}
