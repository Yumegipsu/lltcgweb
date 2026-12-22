<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #400 Sumire PL!SP-bp5-004: red heart she gains leaves with her on Baton Touch.
 * #401 17c Ginko PL!HS-bp8-004: copied [On Enter] does not pay the cost before "：".
 * #402 Rina PL!N-pb1-009: Live Start needs a Member without a Blade Heart from Live storage, and draws 1.
 */
final class Issue400to402OpenBugsTest extends TestCase
{
    private function card(string $no, string $id): array
    {
        $c = \tcgCatalogCardByNo($no);
        $this->assertIsArray($c, $no);
        $c['instance_id'] = $id;
        $c['active'] = true;
        $c['entered_turn'] = 1;
        return $c;
    }

    private function player(string $id): array
    {
        return [
            'id' => $id, 'name' => strtoupper($id), 'hand' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'waiting_room' => [],
            'energy_zone' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-e$i", 'card_type' => 'エネルギー', 'active' => true,
            ], range(1, 12)),
            'main_deck' => array_map(static fn(int $i): array => [
                'instance_id' => "$id-d$i", 'card_no' => 'PL!HS-bp1-021-L', 'card_type' => 'ライブ', 'card_type_en' => 'Live',
            ], range(1, 12)),
            'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
        ];
    }

    private function state(array $p1, string $phase = 'main_first'): array
    {
        return [
            'room_id' => 'I400402', 'status' => 'playing', 'seq' => 1, 'turn' => 3,
            'phase' => $phase, 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'live_attempt' => ['p1', 'p2'],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
    }

    private function activeEnergy(array $p): int
    {
        return count(array_filter($p['energy_zone'], static fn($e) => !empty($e['active'])));
    }

    public function testSumireRedHeartIsOnSumireAndLeavesWhenBatonTouched(): void
    {
        $p1 = $this->player('p1');
        $p1['stage']['left'] = $this->card('PL!SP-bp5-004-AR', 'sumire');
        $p1['hand'] = [$this->card('PL!HS-bp8-010-N', 'replacement')];
        $state = $this->state($p1);

        $m = $state['players']['p1']['stage']['left'];
        $state['players']['p1']['stage']['left'] = null;
        $state['players']['p1']['stage']['center'] = $m;
        $state = \resolveAreaMoveEnterAutos($state, 'p1', 'sumire', 'left');

        $this->assertSame(['red'], $state['players']['p1']['stage']['center']['bonus_hearts'] ?? null);
        $this->assertNotContains('red', \getBonusHeartsFlat($state, 'p1'));

        $state = \actionPlayMember($state, 'p1', ['card_id' => 'replacement', 'slot' => 'center', 'baton_id' => 'sumire']);

        $this->assertSame('replacement', $state['players']['p1']['stage']['center']['instance_id'] ?? null);
        $this->assertEmpty($state['players']['p1']['stage']['center']['bonus_hearts'] ?? []);
        $this->assertNotContains('red', \getBonusHeartsFlat($state, 'p1'), 'red heart must not stay in the player pool');
        foreach ($state['players']['p1']['waiting_room'] as $c) {
            if (($c['instance_id'] ?? '') === 'sumire') {
                $this->assertEmpty($c['bonus_hearts'] ?? []);
            }
        }
    }

    public function testSumireEnergyPlacedHeartIsOnSumire(): void
    {
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $this->card('PL!SP-bp5-004-P', 'sumire');
        $state = \spBp5OnEnergyPlaced($this->state($p1), 'p1');
        $this->assertSame(['red'], $state['players']['p1']['stage']['center']['bonus_hearts'] ?? null);
        $this->assertSame([], \getBonusHeartsFlat($state, 'p1'));
    }

    private function copyOnEnter(string $discardNo): array
    {
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $this->card('PL!HS-bp8-004-P', 'g17');
        $p1['hand'] = [$this->card($discardNo, 'copy'), $this->card('PL!HS-bp8-010-N', 'extra1'), $this->card('PL!HS-bp1-021-L', 'extra2')];
        $p1['waiting_room'] = [$this->card('PL!HS-bp1-021-L', 'wr_live')];
        $state = $this->state($p1);
        $state = \actionActivateAbility($state, 'p1', ['card_id' => 'g17', 'ability_index' => 1]);
        return \actionResolvePrompt($state, 'p1', ['choice' => 'copy', 'card_id' => 'copy', 'card_ids' => ['copy']]);
    }

    public function testCopiedFantasyGinkoPromptIsFree(): void
    {
        $state = $this->copyOnEnter('PL!HS-pb1-004-R');
        $pr = $state['pending_prompt'] ?? [];
        $this->assertSame('optional_discard_mill_add_wr_subunit_live', $pr['type'] ?? null);
        $this->assertTrue(!empty($pr['free_cost']));
        $this->assertSame(0, $pr['ability']['discard'] ?? null);

        $energy = $this->activeEnergy($state['players']['p1']);
        $state = \actionResolvePrompt($state, 'p1', ['choice' => 'yes']);
        $this->assertSame($energy, $this->activeEnergy($state['players']['p1']));
        $this->assertSame(['extra1', 'extra2'], array_column($state['players']['p1']['hand'], 'instance_id'));
        $this->assertSame('pick_wr_live', $state['pending_prompt']['step'] ?? null);
    }

    /** @dataProvider copiedCostAbilities */
    public function testCopiedColonCostAbilitiesResolveWithoutPaying(string $no, string $nextType): void
    {
        $state = $this->copyOnEnter($no);
        $pr = $state['pending_prompt'] ?? [];
        $this->assertTrue(!empty($pr['free_cost']) || !empty($pr['ability']['free_cost']), "$no prompt is free");
        $this->assertStringNotContainsString('Pay', implode(' ', $pr['choice_labels'] ?? []));

        $energy = $this->activeEnergy($state['players']['p1']);
        $state = \actionResolvePrompt($state, 'p1', ['choice' => 'yes']);

        $this->assertSame($energy, $this->activeEnergy($state['players']['p1']));
        $this->assertSame(['extra1', 'extra2'], array_column($state['players']['p1']['hand'], 'instance_id'));
        $this->assertTrue(!empty($state['players']['p1']['stage']['center']['active']), 'Ginko is not put into Wait');
        $this->assertSame($nextType, $state['pending_prompt']['type'] ?? null);
    }

    public static function copiedCostAbilities(): array
    {
        return [
            'Hime discard then look' => ['PL!HS-bp1-009-P', 'pick_looked_deck_hand'],
            'Sayaka discard then look' => ['PL!HS-pb1-018-N', 'pick_looked_deck_hand'],
            'Izumi wait and discard then look' => ['PL!HS-bp5-008-P', 'pick_looked_deck_hand'],
            'Ceras wait then surveil' => ['PL!HS-bp8-015-N', 'surveil_arrange'],
        ];
    }

    public function testCopiedHimeEnergyCostIsNotPaid(): void
    {
        $state = $this->copyOnEnter('PL!HS-bp2-009-P');
        $this->assertSame(['Yes — Resolve (no cost)', 'No — Skip'], $state['pending_prompt']['choice_labels'] ?? null);
        $energy = $this->activeEnergy($state['players']['p1']);
        $state = \actionResolvePrompt($state, 'p1', ['choice' => 'yes']);
        $this->assertSame($energy, $this->activeEnergy($state['players']['p1']));
    }

    public function testCopiedHimeGroupDiscardSkipsDiscardAndOffersChoice(): void
    {
        $state = $this->copyOnEnter('PL!HS-bp8-006-P');
        $this->assertSame('Choose one:', $state['pending_prompt']['prompt'] ?? null);
        $this->assertSame(['extra1', 'extra2'], array_column($state['players']['p1']['hand'], 'instance_id'));
    }

    public function testClientDoesNotAskForDiscardWhenCopiedCostIsFree(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/client/js/prompt-renderer.js');
        $start = strpos($js, 'function promptDiscardCount(pr, choice){');
        $this->assertNotFalse($start);
        $fn = substr($js, $start, strpos($js, "\n}\n", $start) - $start);
        foreach (['optional_discard_mill_add_wr_subunit_live', 'optional_discard_look_reveal_subunit', 'optional_discard_prompt'] as $type) {
            $pos = strpos($fn, "pr.type==='$type'");
            $this->assertNotFalse($pos, $type);
            $this->assertStringContainsString('free_cost', substr($fn, $pos, 220), "$type honors free_cost");
        }
        $this->assertStringNotContainsString(
            "if(pr.type==='optional_discard_mill_add_wr_subunit_live') return pr.ability?.discard||1;",
            $fn
        );
    }

    private function live(): array
    {
        return [
            'instance_id' => 'live1', 'card_type' => 'ライブ', 'card_type_en' => 'Live', 'score' => 1,
            'required_hearts' => [['color' => 'yellow', 'count' => 1]], 'abilities' => [],
        ];
    }

    private function rinaLiveStart(array $zone, string $no = 'PL!N-pb1-009-R'): array
    {
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $this->card($no, 'rina');
        $p1['live_zone'] = $zone;
        $GLOBALS['TUT_PERF_MANUAL_PHASES'] = true;
        try {
            return \beginLiveStartForPerformer($this->state($p1, 'live_start_effects'), 'p1');
        } finally {
            unset($GLOBALS['TUT_PERF_MANUAL_PHASES']);
        }
    }

    /** @dataProvider rinaPrintings */
    public function testRinaDoesNothingWithoutMemberWithoutBladeHeartFromStorage(string $no): void
    {
        foreach ([[$this->live()], [$this->live(), $this->card('PL!HS-bp8-010-N', 'withblade')]] as $zone) {
            $state = $this->rinaLiveStart($zone, $no);
            $this->assertSame(0, count($state['players']['p1']['hand']));
            $this->assertEmpty($state['players']['p1']['stage']['center']['bonus_hearts'] ?? []);
            $this->assertSame([], $state['live_modifiers']['p1']['bonus_hearts'] ?? []);
        }
    }

    /** @dataProvider rinaPrintings */
    public function testRinaDrawsAndGainsHeartsWhenMemberWithoutBladeHeartLeftStorage(string $no): void
    {
        $state = $this->rinaLiveStart([$this->live(), $this->card('LL-bp1-001-R＋', 'noblade')], $no);
        $this->assertContains('noblade', array_column($state['players']['p1']['waiting_room'], 'instance_id'));
        $this->assertSame(1, count($state['players']['p1']['hand']));
        $bonus = $state['players']['p1']['stage']['center']['bonus_hearts'] ?? [];
        sort($bonus);
        $this->assertSame(['blue', 'purple', 'yellow'], $bonus);
    }

    public static function rinaPrintings(): array
    {
        return [['PL!N-pb1-009-R'], ['PL!N-pb1-009-P＋']];
    }

    public function testRinaConditionDoesNotCarryIntoNextTurn(): void
    {
        $state = $this->state($this->player('p1'));
        \noteLiveStorageMembersToWaitingRoom($state, 'p1', [$this->card('LL-bp1-001-R＋', 'noblade')]);
        $this->assertTrue(\liveStorageMemberWithoutBladeHeartToWrThisTurn($state, 'p1'));
        $state['turn']++;
        $this->assertFalse(\liveStorageMemberWithoutBladeHeartToWrThisTurn($state, 'p1'));
    }

    public function testRinaEnglishTextMatchesJapanese(): void
    {
        foreach (['PL!N-pb1-009-R', 'PL!N-pb1-009-P＋'] as $no) {
            $c = \tcgCatalogCardByNo($no);
            $this->assertStringContainsString('without a Blade Heart', $c['text']);
            $this->assertStringContainsString('draw 1 card', $c['text']);
            foreach (['text_es', 'text_ko', 'text_zh', 'text_th', 'text_pt', 'text_fr'] as $k) {
                $this->assertMatchesRegularExpression('/Blade|ブレード|블레이드|应援|เบลด/u', $c[$k], "$no $k");
            }
        }
    }
}
