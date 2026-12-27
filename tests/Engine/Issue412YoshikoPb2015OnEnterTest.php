<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #412 PL!S-pb2-015 Yoshiko On Enter:
 * for each other Guilty Kiss Member, look at the top 2 and add 1 to hand.
 */
final class Issue412YoshikoPb2015OnEnterTest extends TestCase
{
    private function card(string $no, string $id): array
    {
        $c = \tcgCatalogCardByNo($no);
        $this->assertIsArray($c, $no);
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    private function player(string $id): array
    {
        return [
            'id' => $id,
            'name' => strtoupper($id),
            'hand' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'waiting_room' => [],
            'energy_zone' => [],
            'main_deck' => [],
            'energy_deck' => [],
            'live_zone' => [],
            'success_lives' => [],
        ];
    }

    private function state(array $p1): array
    {
        return [
            'room_id' => 'T412',
            'status' => 'playing',
            'seq' => 1,
            'turn' => 3,
            'phase' => 'main_first',
            'first_player' => 'p1',
            'active_player' => 'p1',
            'log' => [],
            'players' => ['p1' => $p1, 'p2' => $this->player('p2')],
        ];
    }

    private function logText(array $state): string
    {
        return implode("\n", array_map(
            static fn($e) => is_array($e) ? (string)($e['msg'] ?? $e['message'] ?? '') : (string)$e,
            $state['log'] ?? []
        ));
    }

    private function deckCards(): array
    {
        return [
            $this->card('PL!S-pb2-001-R', 'd1'),
            $this->card('PL!S-pb2-011-R', 'd2'),
            $this->card('PL!S-pb2-017-R', 'd3'),
            $this->card('PL!S-pb2-026-N', 'd4'),
            $this->card('PL!S-pb2-027-N', 'd5'),
        ];
    }

    public function testAloneDoesNotLook(): void
    {
        $yoshiko = $this->card('PL!S-pb2-015-R', 'yoshiko');
        $p1 = $this->player('p1');
        $p1['stage']['center'] = $yoshiko;
        $p1['main_deck'] = $this->deckCards();
        $state = $this->state($p1);
        $state = \resolveOnEnterAbilities($state, 'p1', $yoshiko, 'center');
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $this->assertEmpty($state['pending_prompt'] ?? null);
        $this->assertSame([], $state['players']['p1']['hand']);
        $this->assertCount(5, $state['players']['p1']['main_deck']);
    }

    public function testOneOtherGuiltyKissLooksTwoAndAddsOne(): void
    {
        $yoshiko = $this->card('PL!S-pb2-015-R', 'yoshiko');
        $riko = $this->card('PL!S-pb2-011-R', 'riko');
        $p1 = $this->player('p1');
        $p1['stage']['left'] = $riko;
        $p1['stage']['center'] = $yoshiko;
        $p1['main_deck'] = $this->deckCards();
        $state = $this->state($p1);
        $state = \resolveOnEnterAbilities($state, 'p1', $yoshiko, 'center');
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $this->assertSame('pick_looked_deck_hand', $state['pending_prompt']['type'] ?? null);
        $this->assertFalse(!empty($state['pending_prompt']['optional']));
        $this->assertCount(2, $state['pending_prompt']['candidates'] ?? []);

        $pick = (string)($state['pending_prompt']['candidates'][0]['instance_id'] ?? '');
        $state = \actionResolvePrompt($state, 'p1', ['card_id' => $pick]);
        $this->assertEmpty($state['pending_prompt'] ?? null);
        $this->assertSame([$pick], array_column($state['players']['p1']['hand'], 'instance_id'));
        $this->assertCount(1, $state['players']['p1']['waiting_room']);
        $this->assertCount(3, $state['players']['p1']['main_deck']);
    }

    public function testTwoOtherGuiltyKissRepeatLookAfterFirstPick(): void
    {
        $yoshiko = $this->card('PL!S-pb2-015-P＋', 'yoshiko');
        $p1 = $this->player('p1');
        $p1['stage'] = [
            'left' => $this->card('PL!S-pb2-011-R', 'riko'),
            'center' => $yoshiko,
            'right' => $this->card('PL!S-pb2-017-R', 'mari'),
        ];
        $p1['main_deck'] = $this->deckCards();
        $state = $this->state($p1);
        $state = \resolveOnEnterAbilities($state, 'p1', $yoshiko, 'center');
        $this->assertSame('pick_looked_deck_hand', $state['pending_prompt']['type'] ?? null);

        $first = (string)($state['pending_prompt']['candidates'][0]['instance_id'] ?? '');
        $state = \actionResolvePrompt($state, 'p1', ['card_id' => $first]);
        $this->assertSame('pick_looked_deck_hand', $state['pending_prompt']['type'] ?? null, 'second Guilty Kiss should look again');
        $this->assertCount(2, $state['pending_prompt']['candidates'] ?? []);

        $second = (string)($state['pending_prompt']['candidates'][1]['instance_id'] ?? '');
        $state = \actionResolvePrompt($state, 'p1', ['card_id' => $second]);
        $this->assertEmpty($state['pending_prompt'] ?? null);
        $this->assertEqualsCanonicalizing([$first, $second], array_column($state['players']['p1']['hand'], 'instance_id'));
        $this->assertCount(2, $state['players']['p1']['waiting_room']);
        $this->assertCount(1, $state['players']['p1']['main_deck']);
    }

    public function testNonGuiltyKissStageMemberDoesNotCount(): void
    {
        $yoshiko = $this->card('PL!S-pb2-015-R', 'yoshiko');
        $p1 = $this->player('p1');
        $p1['stage']['left'] = $this->card('PL!S-pb2-001-R', 'chika');
        $p1['stage']['center'] = $yoshiko;
        $p1['main_deck'] = $this->deckCards();
        $state = $this->state($p1);
        $state = \resolveOnEnterAbilities($state, 'p1', $yoshiko, 'center');
        $this->assertStringNotContainsString('pending implementation', $this->logText($state));
        $this->assertEmpty($state['pending_prompt'] ?? null);
        $this->assertCount(5, $state['players']['p1']['main_deck']);
    }
}
