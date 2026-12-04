<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #372: PL!HS-bp8-004 (17c Ginko) copies a discarded Member's [On Enter] and must
 * trigger it without paying that ability's cost (e.g. SD Ginko optional discard).
 */
final class Issue372GinkoFreeCopiedOnEnterTest extends TestCase
{
    private static ?array $catalog = null;

    private function card(string $no, string $id): array
    {
        if (self::$catalog === null) {
            $data = json_decode((string) file_get_contents((string) constant('CARDS_FILE')), true);
            self::$catalog = [];
            foreach ($data['cards'] ?? [] as $c) {
                self::$catalog[$c['card_no']] = $c;
            }
        }
        $this->assertArrayHasKey($no, self::$catalog, "missing $no");
        $c = self::$catalog[$no];
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    public function testCopiedSdGinkoOnEnterSkipsSecondDiscardAndOffersWrAdd(): void
    {
        $ginko = $this->card('PL!HS-bp8-004-SEC', 'gi17');
        $sd = $this->card('PL!HS-sd1-004-SD', 'sd_gi');
        $wrMember = $this->card('PL!HS-bp8-010-N', 'wr_ally');

        $state = [
            'room_id' => 'I372',
            'status' => 'playing',
            'phase' => 'main_first',
            'seq' => 1,
            'turn' => 3,
            'first_player' => 'p1',
            'active_player' => 'p1',
            'live_attempt' => ['p1', 'p2'],
            'log' => [],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'P1',
                    'hand' => [$sd],
                    'waiting_room' => [$wrMember],
                    'stage' => ['left' => null, 'center' => $ginko, 'right' => null],
                    'energy_zone' => [],
                    'energy_deck' => [],
                    'main_deck' => [],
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

        // Activated ability index 1 on SEC print.
        $state = \actionActivateAbility($state, 'p1', [
            'card_id' => 'gi17',
            'ability_index' => 1,
        ]);
        $this->assertNotEmpty($state['pending_prompt'] ?? null, '17c Ginko should ask for a hand discard');

        $state = \actionResolvePrompt($state, 'p1', [
            'choice' => 'sd_gi',
            'card_id' => 'sd_gi',
            'card_ids' => ['sd_gi'],
        ]);

        $wrIds = array_column($state['players']['p1']['waiting_room'] ?? [], 'instance_id');
        $this->assertContains('sd_gi', $wrIds, 'SD Ginko paid 17c activated cost');

        $promptType = (string)($state['pending_prompt']['type'] ?? '');
        $this->assertNotSame(
            'optional_discard_prompt',
            $promptType,
            'copied SD On Enter must not demand a second hand discard'
        );
        $this->assertTrue(
            $promptType !== '' && (
                str_contains($promptType, 'wr')
                || str_contains($promptType, 'waiting')
                || str_contains($promptType, 'add_from')
                || !empty($state['pending_prompt']['candidates'])
            ),
            'expected Waiting Room add pick after free copied On Enter, got: ' . $promptType
        );
    }
}
