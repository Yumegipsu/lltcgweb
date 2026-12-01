<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Regression for open Season 2 bug reports:
 * #365 Solitude Rain + Setsuna continuous reds
 * #366 Eli pb2 own Success Live min_score
 * #368 Snow Halation orange stamped on Yell reveal (not only heart-check)
 */
final class Issue365366368OpenBugsTest extends TestCase
{
    private static ?array $catalog = null;

    private function card(string $no, string $id): array
    {
        if (self::$catalog === null) {
            $data = json_decode((string) file_get_contents((string) constant('CARDS_FILE')), true);
            foreach ($data['cards'] as $c) {
                self::$catalog[$c['card_no']] = $c;
            }
        }
        $c = self::$catalog[$no];
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    private function blankPlayer(string $id): array
    {
        return [
            'id' => $id,
            'name' => strtoupper($id),
            'hand' => [],
            'waiting_room' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'energy_zone' => [],
            'energy_deck' => [],
            'main_deck' => [],
            'success_lives' => [],
            'live_zone' => [],
            'yell_cards' => [],
        ];
    }

    public function testEliPb2UsesOwnSuccessScoreNotCombined(): void
    {
        $eli = $this->card('PL!-pb2-020-N', 'eli');
        $state = [
            'status' => 'playing',
            'phase' => 'live_show',
            'players' => [
                'p1' => array_merge($this->blankPlayer('p1'), [
                    'stage' => ['left' => null, 'center' => $eli, 'right' => null],
                    'success_lives' => [['card_type' => 'ライブ', 'score' => 4]],
                ]),
                'p2' => array_merge($this->blankPlayer('p2'), [
                    'success_lives' => [['card_type' => 'ライブ', 'score' => 8]],
                ]),
            ],
        ];

        $hearts = \prVol9ApplyContinuousHearts(
            $state,
            'p1',
            $eli,
            $eli['abilities'][0],
            []
        );
        $this->assertSame([], $hearts, 'own Success Live is 4 (<9); opponent score must not unlock Eli');

        $state['players']['p1']['success_lives'] = [
            ['card_type' => 'ライブ', 'score' => 5],
            ['card_type' => 'ライブ', 'score' => 4],
        ];
        $hearts = \prVol9ApplyContinuousHearts(
            $state,
            'p1',
            $eli,
            $eli['abilities'][0],
            []
        );
        $this->assertContains('pink', $hearts);
        $this->assertContains('yellow', $hearts);
    }

    public function testPrEliStillUsesCombinedSuccessSum(): void
    {
        $eli = $this->card('PL!-PR-024-PR', 'eli_pr');
        $state = [
            'status' => 'playing',
            'phase' => 'live_show',
            'players' => [
                'p1' => array_merge($this->blankPlayer('p1'), [
                    'stage' => ['left' => null, 'center' => $eli, 'right' => null],
                    'success_lives' => [['card_type' => 'ライブ', 'score' => 4]],
                ]),
                'p2' => array_merge($this->blankPlayer('p2'), [
                    'success_lives' => [['card_type' => 'ライブ', 'score' => 6]],
                ]),
            ],
        ];
        $hearts = \prVol9ApplyContinuousHearts(
            $state,
            'p1',
            $eli,
            $eli['abilities'][0],
            []
        );
        $this->assertContains('pink', $hearts, 'PR Eli still uses combined ≥10');
    }

    public function testSolitudeRainConvertsSetsunaContinuousReds(): void
    {
        $GLOBALS['TUT_PERF_MANUAL_PHASES'] = true;
        try {
            $live = $this->card('PL!N-bp8-026-L', 'sr');
            $setsuna = $this->card('PL!N-bp7-007-SEC', 'set');
            // Printed convertible = 2 (red+blue). Always reds from stacked + zone energy tip past 5.
            \attachStackedEnergyCardsToMember($setsuna, [
                ['instance_id' => 'e1', 'card_type' => 'エネルギー', 'card_type_en' => 'Energy'],
                ['instance_id' => 'e2', 'card_type' => 'エネルギー', 'card_type_en' => 'Energy'],
            ]);
            $energyZone = [];
            for ($i = 0; $i < 8; $i++) {
                $energyZone[] = [
                    'instance_id' => 'ez' . $i,
                    'card_type' => 'エネルギー',
                    'card_type_en' => 'Energy',
                    'active' => true,
                ];
            }
            $state = [
                'room_id' => 'T365',
                'status' => 'playing',
                'phase' => 'live_start_effects',
                'seq' => 1,
                'turn' => 5,
                'first_player' => 'p1',
                'active_player' => 'p1',
                'log' => [],
                'players' => [
                    'p1' => array_merge($this->blankPlayer('p1'), [
                        'stage' => ['left' => null, 'center' => $setsuna, 'right' => null],
                        'live_zone' => [$live],
                        'energy_zone' => $energyZone,
                        'main_deck' => [],
                    ]),
                    'p2' => $this->blankPlayer('p2'),
                ],
            ];
            $state = \initLiveModifiers($state);
            $state = \resolveAbilityEffect($state, 'p1', $live, $live['abilities'][0], ['phase' => 'live_start']);
            $this->assertSame('bp7_pick_stage_member', $state['pending_prompt']['type'] ?? null);
            $cand = $state['pending_prompt']['candidates'][0] ?? [];
            $state = \actionResolvePrompt($state, 'p1', [
                'slot' => $cand['slot'] ?? 'center',
                'card_id' => $cand['instance_id'] ?? 'set',
                'card_ids' => [$cand['instance_id'] ?? 'set'],
                'slots' => [$cand['slot'] ?? 'center'],
            ]);
            $m = $state['players']['p1']['stage']['center'];
            $this->assertNotEmpty($m['bp8_heart_recolor'] ?? null);
            $continuous = \getContinuousPerformanceHearts($state, 'p1');
            $this->assertNotEmpty($continuous);
            foreach ($continuous as $c) {
                $this->assertSame(
                    'purple',
                    \normalizeHeartColor((string)$c),
                    'Setsuna Always reds must become purple under Solitude Rain'
                );
            }
            $this->assertGreaterThanOrEqual(
                7,
                intval($state['players']['p1']['live_zone'][0]['score'] ?? 0),
                'converted Always reds should count toward the +1 score threshold'
            );
        } finally {
            unset($GLOBALS['TUT_PERF_MANUAL_PHASES']);
        }
    }

    public function testSnowHalationOrangeMarksOnYellSync(): void
    {
        $live = $this->card('PL!-bp8-023-SECL', 'snow');
        $yell = [
            [
                'instance_id' => 'y1',
                'card_no' => 'T-y1',
                'name_en' => 'Bladeless',
                'card_type' => 'メンバー',
                'card_type_en' => 'Member',
                'group' => "μ's",
                'cost' => 4,
                'blade' => 1,
                'hearts' => [['color' => 'pink', 'count' => 1]],
                'blade_hearts' => [],
                'active' => true,
            ],
        ];
        $state = [
            'status' => 'playing',
            'phase' => 'yell_reveal',
            'players' => [
                'p1' => array_merge($this->blankPlayer('p1'), [
                    'live_zone' => [$live],
                    'stage' => [
                        'left' => null,
                        'center' => [
                            'instance_id' => 'm1',
                            'card_type' => 'メンバー',
                            'name_en' => 'M',
                            'cost' => 9,
                            'blade' => 1,
                            'hearts' => [],
                            'active' => true,
                        ],
                        'right' => null,
                    ],
                ]),
                'p2' => $this->blankPlayer('p2'),
            ],
        ];
        $state = \initLiveModifiers($state);
        $state = \resolveAbilityEffect($state, 'p1', $live, $live['abilities'][0], ['phase' => 'live_start']);
        $this->assertSame(4, intval($state['live_modifiers']['p1']['bp8_yell_orange']['max_cost'] ?? 0));

        $state = \syncPlayerYellPools($state, 'p1', $yell);
        $marked = $state['yell_reveal']['p1'][0] ?? [];
        $this->assertContains('orange', $marked['blade_hearts'] ?? []);
        $this->assertTrue(!empty($marked['bp8_orange']));
        $tally = \aggregateYellHeartsByColor($state['yell_reveal']['p1']);
        $this->assertContains(['color' => 'any', 'count' => 1], $tally);
    }
}
