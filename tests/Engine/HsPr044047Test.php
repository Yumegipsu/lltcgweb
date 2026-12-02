<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/effects.php';

/** Official Hasunosora PRs PL!HS-PR-044-PR (Kosuzu Always blade) + PL!HS-PR-047-PR (Energy). */
final class HsPr044047Test extends TestCase
{
    public function testCardsPresentInCatalog(): void
    {
        $cards = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/cards.json'),
            true
        )['cards'] ?? [];
        $by = [];
        foreach ($cards as $c) {
            $by[$c['card_no'] ?? ''] = $c;
        }

        $kosuzu = $by['PL!HS-PR-044-PR'] ?? null;
        $this->assertNotNull($kosuzu);
        $this->assertSame('Member', $kosuzu['card_type_en'] ?? null);
        $this->assertSame(4, intval($kosuzu['cost'] ?? 0));
        $this->assertSame(1, intval($kosuzu['blade'] ?? 0));
        $this->assertStringContainsString('cost 13', (string) ($kosuzu['text'] ?? ''));
        $this->assertSame('continuous', $kosuzu['abilities'][0]['trigger'] ?? null);
        $this->assertSame(
            'set_printed_blade_if_stage_min_cost',
            $kosuzu['abilities'][0]['type'] ?? null
        );

        $energy = $by['PL!HS-PR-047-PR'] ?? null;
        $this->assertNotNull($energy);
        $this->assertSame('Energy', $energy['card_type_en'] ?? null);
        $this->assertSame('Hasunosora', $energy['group'] ?? null);
        $this->assertStringContainsString(
            'PL!HS-PR-047-PR.png',
            (string) ($energy['image'] ?? '')
        );
    }

    public function testKosuzuPrintedBladeBecomesThreeWithCost13Ally(): void
    {
        $kosuzu = [
            'instance_id' => 'k1',
            'card_no' => 'PL!HS-PR-044-PR',
            'name_en' => 'Kosuzu Kachimachi',
            'card_type' => 'メンバー',
            'cost' => 4,
            'blade' => 1,
            'active' => true,
            'abilities' => [[
                'trigger' => 'continuous',
                'type' => 'set_printed_blade_if_stage_min_cost',
                'min_cost' => 13,
                'blade' => 3,
            ]],
        ];
        $big = [
            'instance_id' => 'b1',
            'name_en' => 'Big Member',
            'card_type' => 'メンバー',
            'cost' => 13,
            'blade' => 2,
            'active' => true,
        ];
        $state = [
            'players' => [
                'p1' => [
                    'stage' => [
                        'center' => $kosuzu,
                        'left' => null,
                        'right' => null,
                    ],
                    'hand' => [],
                    'success_lives' => [],
                    'energy_zone' => [],
                ],
                'p2' => [
                    'stage' => ['center' => null, 'left' => null, 'right' => null],
                    'hand' => [],
                    'success_lives' => [],
                    'energy_zone' => [],
                ],
            ],
            'live_modifiers' => [
                'p1' => ['blade_bonus' => 0, 'bonus_hearts' => []],
                'p2' => ['blade_bonus' => 0, 'bonus_hearts' => []],
            ],
        ];

        $this->assertSame(1, getMemberBlade($kosuzu, $state, 'p1', 'center'));

        $state['players']['p1']['stage']['left'] = $big;
        $this->assertSame(3, getMemberBlade($kosuzu, $state, 'p1', 'center'));
    }
}
