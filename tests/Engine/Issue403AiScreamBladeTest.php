<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Regression for GitHub issue #403 —
 * Ai♡Scream! (LL-PR-004-PR) otherwise branch must give every Stage Member
 * +1 Blade until the Live ends, not +1 Yell once for the whole Stage.
 */
final class Issue403AiScreamBladeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['TUT_PERF_MANUAL_PHASES'] = true;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TUT_PERF_MANUAL_PHASES']);
    }

    private function cardByNo(string $cardNo, string $instanceId, bool $keepAbilities = false): array
    {
        $data = json_decode((string) file_get_contents((string) constant('CARDS_FILE')), true);
        $this->assertIsArray($data);
        foreach ($data['cards'] ?? [] as $card) {
            if (($card['card_no'] ?? '') === $cardNo) {
                $card['instance_id'] = $instanceId;
                $card['active'] = true;
                if (!$keepAbilities) {
                    $card['abilities'] = [];
                }
                return $card;
            }
        }
        $this->fail('Missing test card ' . $cardNo);
    }

    private function baseState(): array
    {
        $deck = [];
        for ($i = 0; $i < 12; $i++) {
            $deck[] = ['instance_id' => 'd' . $i, 'card_type' => 'ライブ', 'card_no' => 'LL-PR-004-PR'];
        }
        $player = static fn(string $id): array => [
            'id' => $id,
            'name' => strtoupper($id),
            'hand' => [
                ['instance_id' => $id . '-h1', 'card_type' => 'メンバー', 'card_no' => 'PL!HS-bp8-010-N'],
                ['instance_id' => $id . '-h2', 'card_type' => 'メンバー', 'card_no' => 'PL!HS-bp8-014-N'],
            ],
            'waiting_room' => [],
            'stage' => ['left' => null, 'center' => null, 'right' => null],
            'energy_zone' => [],
            'energy_deck' => [],
            'main_deck' => $deck,
            'success_lives' => [],
            'live_zone' => [],
        ];
        return [
            'status' => 'playing',
            'phase' => 'live_start_effects',
            'seq' => 1,
            'turn' => 2,
            'first_player' => 'p1',
            'active_player' => 'p1',
            'live_attempt' => ['p1', 'p2'],
            'log' => [],
            'players' => [
                'p1' => $player('p1'),
                'p2' => $player('p2'),
            ],
        ];
    }

    private function placeStages(array $state): array
    {
        // No Live Start on these Members, so catalog hydration cannot open another prompt.
        $state['players']['p1']['stage'] = [
            'left' => $this->cardByNo('PL!-PR-003-PR', 'p1l'),
            'center' => $this->cardByNo('PL!-PR-001-PR', 'p1c'),
            'right' => $this->cardByNo('PL!-PR-005-PR', 'p1r'),
        ];
        $state['players']['p2']['stage'] = [
            'left' => $this->cardByNo('PL!-PR-003-PR', 'p2l'),
            'center' => null,
            'right' => $this->cardByNo('PL!-PR-005-PR', 'p2r'),
        ];
        $state['players']['p1']['live_zone'] = [$this->cardByNo('LL-PR-004-PR', 'ai', true)];
        return \initLiveModifiers($state);
    }

    private function answer(array $state, string $text): array
    {
        $state = \resolveLiveStartAbilities($state, 'p1');
        $guard = 0;
        while (!empty($state['pending_prompt']) && $guard++ < 6) {
            $type = $state['pending_prompt']['type'] ?? '';
            if ($type === 'live_start_order_sources') {
                $ids = array_column($state['pending_prompt']['candidates'] ?? [], 'instance_id');
                $state = \actionResolvePrompt($state, (string) $state['pending_prompt']['responder'], ['card_ids' => $ids]);
                continue;
            }
            if ($type === 'opponent_text_answer') {
                return \actionResolvePrompt($state, 'p2', ['answer_text' => $text]);
            }
            $this->fail('Unexpected prompt ' . $type);
        }
        $this->fail('Ai Scream did not ask the opponent');
    }

    private function memberBlade(array $state, string $pid, string $slot): int
    {
        $member = $state['players'][$pid]['stage'][$slot];
        $this->assertIsArray($member);
        return \getMemberBlade($member, $state, $pid, $slot);
    }

    public function testOtherwiseAnswerGivesEveryStageMemberPlusOneBlade(): void
    {
        $state = $this->placeStages($this->baseState());
        $before = [];
        foreach (['p1' => ['left', 'center', 'right'], 'p2' => ['left', 'right']] as $pid => $slots) {
            foreach ($slots as $slot) {
                $before[$pid][$slot] = $this->memberBlade($state, $pid, $slot);
            }
        }
        $yellBefore = [
            'p1' => \computeYellBladeTotal($state, 'p1'),
            'p2' => \computeYellBladeTotal($state, 'p2'),
        ];

        $state = $this->answer($state, 'vanilla');

        $this->assertSame(1, \getBothStagesBladeBonus($state));
        foreach ($before as $pid => $slots) {
            foreach ($slots as $slot => $printed) {
                $this->assertSame(
                    $printed + 1,
                    $this->memberBlade($state, $pid, $slot),
                    "$pid $slot should gain 1 Blade"
                );
            }
        }
        $this->assertSame($yellBefore['p1'] + 3, \computeYellBladeTotal($state, 'p1'));
        $this->assertSame($yellBefore['p2'] + 2, \computeYellBladeTotal($state, 'p2'));

        $late = $this->cardByNo('PL!-PR-001-PR', 'p2c');
        $latePrinted = intval($late['blade'] ?? 0);
        $state['players']['p2']['stage']['center'] = $late;
        $this->assertSame($latePrinted + 1, $this->memberBlade($state, 'p2', 'center'));
        $this->assertSame($yellBefore['p2'] + 3 + $latePrinted, \computeYellBladeTotal($state, 'p2'));
    }

    public function testWaitedMemberGainsBladeButDoesNotAddItToYell(): void
    {
        $state = $this->placeStages($this->baseState());
        \waitMember($state['players']['p1']['stage']['left'], $state);
        $leftBefore = $this->memberBlade($state, 'p1', 'left');
        $yellBefore = \computeYellBladeTotal($state, 'p1');

        $state = $this->answer($state, 'ramen');

        $this->assertSame($leftBefore + 1, $this->memberBlade($state, 'p1', 'left'));
        $this->assertSame($yellBefore + 2, \computeYellBladeTotal($state, 'p1'));
    }

    public function testListedFlavorDoesNotGrantStageBlade(): void
    {
        $state = $this->placeStages($this->baseState());
        $leftBefore = $this->memberBlade($state, 'p1', 'left');
        $yellBefore = \computeYellBladeTotal($state, 'p1');

        $state = $this->answer($state, 'chocolate mint');

        $this->assertSame(0, \getBothStagesBladeBonus($state));
        $this->assertSame($leftBefore, $this->memberBlade($state, 'p1', 'left'));
        $this->assertSame($yellBefore, \computeYellBladeTotal($state, 'p1'));
        $this->assertCount(1, $state['players']['p1']['hand']);
        $this->assertCount(1, $state['players']['p2']['hand']);
    }
}
