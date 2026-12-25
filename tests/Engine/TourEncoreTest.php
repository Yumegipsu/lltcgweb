<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — the Encore stop, played through the rules engine.
 *
 * Every board is built by the real room builder, saved, and played through handleAction with the two
 * seat tokens: the stored solution must win by the third Success Live, and the two ways of not solving
 * it (set the Live without playing a Member; set no Live) must end at the turn limit as a loss.
 */
final class TourEncoreTest extends TestCase
{
    use TourTestKit;

    private const SEEDS_PER_GROUP = 40;

    private static array $pool = [];
    private static array $cardsData = [];
    private static array $cardMap = [];

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
        self::$pool = \tourPoolLoad(1);
        self::$cardsData = \tcgLoadCardsData();
        self::$cardMap = \tourCardMap();
    }

    protected function setUp(): void
    {
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    /** A run document standing at the Encore stop (never saved: the room is built from it directly). */
    private function runAtEncore(string $starter, int $n, ?array $board = null): array
    {
        $code = \tourSeedEncode(1, $starter, $n);
        $plan = \tourPlanBuild($code, self::$pool, self::$cardsData, TOUR_STOPS);
        if ($board !== null) {
            $plan['stops'][2]['encore'] = $board;
        }
        return [
            'run_id' => strtoupper(substr(sha1('encore' . $code), 0, 12)),
            'status' => 'active',
            'seed' => $code,
            'gen' => 1,
            'name' => 'Aki',
            'starter' => $plan['starter'],
            'group' => $plan['group'],
            'deck_label' => $plan['deck_label'],
            'stop' => 2,
            'attempt' => 0,
            'stage' => 'ready',
            'deck' => $plan['deck'],
            'swaps' => [],
            'plan' => ['stops' => $plan['stops']],
        ];
    }

    /** Build and save the Encore room of a run; the answer has the shape of tour_match_start. */
    private function openRoom(array $run): array
    {
        $built = \tourBuildEncoreRoom($run, self::$cardsData);
        \saveGame($built['room_id'], $built['state']);
        return ['room_id' => $built['room_id'], 'player_token' => $built['p1_token'], 'cpu_token' => $built['cpu_token']];
    }

    /** Play the three lines of one board, each in a fresh room. */
    private function assertBoardPlays(array $run, string $label): void
    {
        $enc = $run['plan']['stops'][2]['encore'];
        foreach ($this->tourEncoreLines($enc) as $name => $line) {
            $start = $this->openRoom($run);
            $end = $this->tourPlayEncoreLine($start, $line);
            $p1 = $end['players']['p1'];
            if ($name === 'solution') {
                $this->assertSame(['finished', 'p1', 'game'], [$end['status'], $end['winner'], $end['end_reason']], "$label $name");
                $this->assertCount(3, $p1['success_lives'], "$label $name");
                $this->assertSame($enc['live'], $p1['success_lives'][2]['card_no'], "$label $name");
                $this->assertSame($enc['solution']['card'], $p1['stage'][$enc['solution']['slot']]['card_no'], "$label $name");
            } else {
                $this->assertSame(['finished', 'p2', 'turn_limit'], [$end['status'], $end['winner'], $end['end_reason']], "$label $name");
                $this->assertCount(2, $p1['success_lives'], "$label $name");
                $this->assertArrayNotHasKey('natural_win_locked', array_filter($end, static fn($v) => $v !== null), "$label $name");
                $this->assertFalse(\tcgCoinsNaturalFinish($end), "$label $name");
                $last = end($end['log']);
                $this->assertSame('The turn is over. The Live was not cleared.', is_array($last) ? ($last['msg'] ?? $last['text'] ?? null) : $last, "$label $name");
            }
            $this->assertSame(3, $end['turn'], "$label $name: the room never reaches a fourth turn");
            $this->assertSame([], $end['players']['p2']['success_lives'], "$label $name");
            \tcgResolveGameStore()->delete($start['room_id']);
        }
    }

    /** @return array<int,array{0:string,1:string}> [group, starter key] for the five groups */
    private static function groupStarters(): array
    {
        $out = [];
        foreach (self::$pool['groups'] as $group => $data) {
            $out[] = [(string)$group, (string)$data['starters'][0]];
        }
        return $out;
    }

    public static function groupProvider(): array
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/src/Game/Tour/TourPool.php';
        $rows = [];
        foreach (\tourPoolLoad(1)['groups'] as $group => $data) {
            $rows[(string)$group] = [(string)$group, (string)$data['starters'][0]];
        }
        return $rows;
    }

    /**
     * Items 17, 18 and 19: forty codes of every group.
     *
     * @dataProvider groupProvider
     */
    public function testGeneratedBoardsThroughTheEngine(string $group, string $starter): void
    {
        $generated = 0;
        $boards = [];
        for ($i = 0; $i < self::SEEDS_PER_GROUP; $i++) {
            $n = (911 + $i * 15485863 + strlen($group) * 104729 + crc32($starter)) % (TOUR_SEED_N_MAX + 1);
            $run = $this->runAtEncore($starter, $n);
            $this->assertSame($group, $run['group']);
            $enc = $run['plan']['stops'][2]['encore'];
            if ($enc != self::$pool['groups'][$group]['encore_fallback']) {
                $generated++;
            }
            $boards[json_encode([$enc['live'], $enc['stage'], $enc['hand'], $enc['yell_stack']])] = true;
            $this->assertBoardPlays($run, "$group {$run['seed']}");
        }
        $this->assertGreaterThanOrEqual(intdiv(self::SEEDS_PER_GROUP * 3, 4), $generated, "$group: most codes get their own board");
        $this->assertGreaterThanOrEqual(intdiv(self::SEEDS_PER_GROUP, 2), count($boards), "$group: the boards differ from code to code");
    }

    /** Item 20, second part: the stored fallback board of every group. */
    public function testFallbackBoardsThroughTheEngine(): void
    {
        foreach (self::groupStarters() as [$group, $starter]) {
            $board = self::$pool['groups'][$group]['encore_fallback'];
            $this->assertNotEmpty($board['live']);
            $run = $this->runAtEncore($starter, 2468, $board);
            $this->assertBoardPlays($run, "$group fallback");
        }
        // The fallback boards of the starters that share a group play on their own decks too.
        foreach (TOUR_SEED_STARTERS as $starter) {
            $run = $this->runAtEncore($starter, 13579);
            $run['plan']['stops'][2]['encore'] = self::$pool['groups'][$run['group']]['encore_fallback'];
            $this->assertBoardPlays($run, "$starter fallback");
        }
    }

    /** Item 19: the CPU is locked in by the server, and the room needs nothing from the CPU seat at all. */
    public function testCpuTakesNoPart(): void
    {
        $run = $this->runAtEncore('liella', 4242);
        $enc = $run['plan']['stops'][2]['encore'];
        $start = $this->openRoom($run);
        $act = fn(string $type, array $data = []) => $this->tourAct($start, 'p1', $type, $data);
        $s = \loadGame($start['room_id']);
        $act('play_member', ['card_id' => $this->tourInstanceId($s['players']['p1']['hand'], $enc['solution']['card']), 'slot' => 'center', 'baton_id' => null]);
        $act('end_main');
        $s = \loadGame($start['room_id']);
        $this->assertSame('live_set', $s['phase']);
        $this->assertSame([false, true], [$s['live_ready']['p1'], $s['live_ready']['p2']]);
        $this->assertSame('p1', $s['active_player']);
        $this->assertSame('p1', \currentLiveSetPlayer($s));
        $this->assertSame([], $s['players']['p2']['live_zone']);
        $this->assertSame([], $s['players']['p2']['hand'], 'the CPU drew nothing');
        $act('set_live_cards', ['card_ids' => [$this->tourInstanceId($s['players']['p1']['hand'], $enc['live'])]]);
        $act('end_live_set');
        for ($i = 0; $i < 30; $i++) {
            $s = \loadGame($start['room_id']);
            if ($s['status'] === 'finished') {
                break;
            }
            $this->assertSame(['p1'], \liveShowRequiredAckPlayers($s), 'only the player has to acknowledge');
            $act('live_show_ack', ['stage_seq' => $s['live_show']['stage_seq']]);
        }
        $this->assertSame(['finished', 'p1', 'game'], [$s['status'], $s['winner'], $s['end_reason']]);
    }

    /**
     * Item 20, first part: the generator's predictor and the engine agree on every line of ten boards
     * (the engine here is applyAction on the room the builder makes, the player acting alone).
     */
    public function testPredictorAgreesWithTheEngineOnBuiltRooms(): void
    {
        $lines = 0;
        $clears = 0;
        $boards = 0;
        foreach (self::groupStarters() as $g => [$group, $starter]) {
            foreach ([0, 1] as $k) {
                $run = $this->runAtEncore($starter, 60000 + $g * 977 + $k * 131071);
                $enc = $run['plan']['stops'][2]['encore'];
                $scratch = \tourEncoreScratchState($enc, self::$cardMap);
                $all = \tourEncoreEnumerateLines($scratch);
                $this->assertGreaterThanOrEqual(4, count($all), $run['seed']);
                $boardClears = 0;
                foreach ($all as $line) {
                    $predicted = \tourEncoreLineClears($scratch, $line);
                    $state = \tourBuildEncoreRoom($run, self::$cardsData)['state'];
                    $end = $this->playInMemory($state, $line);
                    $won = ($end['winner'] ?? null) === 'p1';
                    $this->assertSame('finished', $end['status'], $run['seed']);
                    $this->assertSame($predicted, $won, $run['seed'] . ' ' . json_encode($line, JSON_UNESCAPED_UNICODE));
                    $this->assertSame($won ? 'game' : 'turn_limit', $end['end_reason'], $run['seed']);
                    $lines++;
                    $boardClears += $won ? 1 : 0;
                }
                $this->assertGreaterThan(0, $boardClears, $run['seed']);
                $this->assertLessThanOrEqual(intdiv(count($all), 2), $boardClears, $run['seed'] . ': at most half of the lines clear');
                $clears += $boardClears;
                $boards++;
            }
        }
        $this->assertSame(10, $boards);
        $this->assertGreaterThan(100, $lines);
        $this->assertGreaterThan(10, $clears);
    }

    private function playInMemory(array $state, array $line): array
    {
        $hand = fn(array $s, string $no): string => $this->tourInstanceId($s['players']['p1']['hand'], $no);
        if ($line['play'] !== null) {
            $slot = $line['play']['slot'];
            $state = \applyAction($state, 'p1', 'play_member', [
                'card_id' => $hand($state, $line['play']['card']),
                'slot' => $slot,
                'baton_id' => $line['play']['baton'] ? $state['players']['p1']['stage'][$slot]['instance_id'] : null,
            ]);
        }
        $state = \applyAction($state, 'p1', 'end_main', []);
        $this->assertTrue($state['live_ready']['p2']);
        $ids = [$hand($state, $line['live'])];
        foreach ($line['extras'] as $no) {
            $ids[] = $hand($state, $no);
        }
        $state = \applyAction($state, 'p1', 'set_live_cards', ['card_ids' => $ids]);
        $state = \applyAction($state, 'p1', 'end_live_set', []);
        for ($i = 0; $i < 40 && ($state['status'] ?? '') !== 'finished'; $i++) {
            $this->assertIsArray($state['live_show'] ?? null);
            $this->assertEmpty($state['pending_prompt'] ?? null);
            $state = \applyAction($state, 'p1', 'live_show_ack', ['stage_seq' => $state['live_show']['stage_seq']]);
        }
        return $state;
    }
}
