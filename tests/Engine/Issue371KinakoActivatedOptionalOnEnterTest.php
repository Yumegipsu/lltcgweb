<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #371: Kinako PL!SP-bp2-006 activated discard→trigger must open the discarded
 * Member's optional On Enter (not silently clear after the WR discard).
 */
final class Issue371KinakoActivatedOptionalOnEnterTest extends TestCase
{
    private function cardByNo(string $cardNo, string $instanceId): array
    {
        $data = json_decode((string) file_get_contents((string) constant('CARDS_FILE')), true);
        $this->assertIsArray($data);
        foreach ($data['cards'] ?? [] as $card) {
            if (($card['card_no'] ?? '') === $cardNo) {
                $card['instance_id'] = $instanceId;
                $card['active'] = true;
                return $card;
            }
        }
        $this->fail('Missing test card ' . $cardNo);
    }

    public function testKinakoHandPickOpensOptionalDiscardOnEnter(): void
    {
        $kinako = $this->cardByNo('PL!SP-bp2-006-P', 'kinako371');
        // Keke: optional_discard_prompt → energy_wait_from_deck
        $keke = $this->cardByNo('PL!SP-PR-004-PR', 'keke371');
        $energyDeck = [];
        for ($i = 0; $i < 3; $i++) {
            $energyDeck[] = [
                'instance_id' => 'ed371_' . $i,
                'card_type' => 'エネルギー',
                'card_type_en' => 'Energy',
                'active' => true,
            ];
        }
        $filler = $this->cardByNo('PL!SP-bp2-012-N', 'filler371');

        $state = [
            'status' => 'playing',
            'phase' => 'main_first',
            'seq' => 1,
            'turn' => 1,
            'first_player' => 'p1',
            'active_player' => 'p1',
            'live_attempt' => ['p1', 'p2'],
            'log' => [],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'P1',
                    'hand' => [$keke, $filler],
                    'waiting_room' => [],
                    'stage' => ['left' => null, 'center' => $kinako, 'right' => null],
                    'energy_zone' => [],
                    'energy_deck' => $energyDeck,
                    'main_deck' => [['instance_id' => 'deck_top371']],
                    'success_lives' => [],
                    'live_zone' => [],
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'P2',
                    'hand' => [],
                    'waiting_room' => [],
                    'stage' => ['left' => null, 'center' => null, 'right' => null],
                    'energy_zone' => [],
                    'energy_deck' => [],
                    'main_deck' => [],
                    'success_lives' => [],
                    'live_zone' => [],
                ],
            ],
        ];

        $state = \actionActivateAbility($state, 'p1', [
            'card_id' => 'kinako371',
            'ability_index' => 1,
        ]);
        $this->assertSame(
            'activated_discard_trigger_on_enter',
            $state['pending_prompt']['type'] ?? null
        );

        $state = \actionResolvePrompt($state, 'p1', ['card_id' => 'keke371']);

        $this->assertSame(
            'optional_discard_prompt',
            $state['pending_prompt']['type'] ?? null,
            'Keke optional On Enter must open after Kinako discards her to WR'
        );
        $wrIds = array_column($state['players']['p1']['waiting_room'] ?? [], 'instance_id');
        $this->assertContains('keke371', $wrIds);
        $handIds = array_column($state['players']['p1']['hand'] ?? [], 'instance_id');
        $this->assertContains('filler371', $handIds);
        $this->assertNotContains('keke371', $handIds);
    }
}
