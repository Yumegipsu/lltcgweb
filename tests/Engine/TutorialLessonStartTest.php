<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Guided tutorial lessons: every scripted board in tutorial_lessons.json must build into a
 * playable room, and the scripted action each lesson opens with must be accepted by the engine.
 */
final class TutorialLessonStartTest extends TestCase
{
    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/src/Game/TutorialLessonSetup.php';
    }

    /** @return array<int, array<string, mixed>> */
    private function matchLessons(): array {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/tutorial_lessons.json'), true);
        $this->assertIsArray($data);
        return array_values(array_filter(
            $data['lessons'] ?? [],
            static fn($l) => ($l['kind'] ?? '') === 'match'
        ));
    }

    private function cardNos(array $cards): array {
        return array_map(static fn($c) => (string)($c['card_no'] ?? ''), $cards);
    }

    public function testEveryMatchLessonBuildsItsScriptedBoard(): void {
        $lessons = $this->matchLessons();
        $this->assertNotEmpty($lessons);
        foreach ($lessons as $lesson) {
            $id = (string)$lesson['id'];
            $sc = $lesson['scenario'];
            $res = apiTutorialLessonStart(['lesson' => $id, 'name' => 'Learner']);
            $this->assertSame($id, $res['lesson'] ?? null, $id);
            $state = loadGame($res['room_id']);
            $this->assertIsArray($state, $id);
            $this->assertSame($id, $state['tutorial_lesson'] ?? null, $id);
            $this->assertTrue($state['tutorial_guide'] ?? false, $id);

            $expectPhase = ['setup' => 'setup', 'live' => 'live_set'][$sc['phase'] ?? 'main'] ?? null;
            if ($expectPhase !== null) {
                $this->assertSame($expectPhase, $state['phase'], $id);
            } else {
                $this->assertContains($state['phase'], ['main_first', 'main_second'], $id);
            }

            foreach (['p1', 'p2'] as $pid) {
                $spec = $sc[$pid] ?? [];
                $player = $state['players'][$pid];
                if (isset($spec['hand'])) {
                    $this->assertSame($spec['hand'], $this->cardNos($player['hand']), "$id $pid hand");
                }
                foreach (($spec['stage'] ?? []) as $slot => $raw) {
                    $want = is_array($raw) ? ($raw['card'] ?? '') : $raw;
                    $this->assertSame($want, $player['stage'][$slot]['card_no'] ?? null, "$id $pid stage $slot");
                }
                if (isset($spec['energy'])) {
                    $this->assertCount(intval($spec['energy']), $player['energy_zone'], "$id $pid energy");
                }
                if (isset($spec['success_lives'])) {
                    $this->assertCount(count($spec['success_lives']), $player['success_lives'] ?? [], "$id $pid wins");
                }
                $ids = array_map(static fn($c) => $c['instance_id'] ?? '', array_merge(
                    $player['hand'], $player['main_deck'], $player['waiting_room'] ?? []
                ));
                $this->assertSame(count($ids), count(array_unique($ids)), "$id $pid unique instance ids");
            }
        }
    }

    public function testUnknownOrMalformedLessonIdIsRejected(): void {
        foreach (['nope', '../cards', 'basics', ''] as $bad) {
            try {
                apiTutorialLessonStart(['lesson' => $bad]);
                $this->fail('Expected rejection for lesson id: ' . $bad);
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testBatonLessonAllowsTheTaughtPlay(): void {
        $res = apiTutorialLessonStart(['lesson' => 'baton']);
        $state = loadGame($res['room_id']);
        $p1 = $state['players']['p1'];
        $lanzhu = null;
        foreach ($p1['hand'] as $c) {
            if (($c['card_no'] ?? '') === 'PL!N-sd1-012-SD') {
                $lanzhu = $c;
            }
        }
        $this->assertNotNull($lanzhu, 'Lanzhu is in the scripted hand');
        $slot = null;
        $batonId = null;
        foreach ($p1['stage'] as $s => $m) {
            if ($m && intval($m['cost'] ?? 0) === 4) {
                $slot = $s;
                $batonId = $m['instance_id'];
            }
        }
        $this->assertNotNull($slot, 'A cost 4 member is on the Stage to Baton Touch');
        $after = applyAction($state, 'p1', 'play_member', [
            'card_id' => $lanzhu['instance_id'], 'slot' => $slot, 'baton_id' => $batonId,
        ]);
        $this->assertSame('PL!N-sd1-012-SD', $after['players']['p1']['stage'][$slot]['card_no'] ?? null);
    }

    public function testLiveLessonRoomIsNotAutoAdvancedWhileTheLearnerReads(): void {
        $res = apiTutorialLessonStart(['lesson' => 'save_live']);
        $state = loadGame($res['room_id']);
        $this->assertSame('live_set', $state['phase']);
        $this->assertFalse(applyCpuStuckLiveSetTimeout($state));
    }
}
