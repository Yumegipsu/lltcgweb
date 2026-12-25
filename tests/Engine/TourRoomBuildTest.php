<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — the rooms the builder makes for each kind of stop: what is on the board, that the same
 * run, stop and attempt always open the same way, the drafted card in the opening hand, the seeded
 * mulligan, what the client is shown, and that a 2-2 start needs no change to the win rules.
 */
final class TourRoomBuildTest extends TestCase
{
    use TourTestKit;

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

    /** A run document as tour_new stores it, moved to the given stop (never saved). */
    private function runDoc(string $starter, int $n, int $stop = 0, int $attempt = 0, string $name = 'Aki'): array
    {
        $code = \tourSeedEncode(1, $starter, $n);
        $plan = \tourPlanBuild($code, self::$pool, self::$cardsData, TOUR_STOPS);
        return [
            'v' => 1,
            'run_id' => strtoupper(substr(sha1($code), 0, 12)),
            'token' => 'unused',
            'seq' => 1,
            'status' => 'active',
            'seed' => $code,
            'gen' => 1,
            'uid' => null,
            'name' => $name,
            'starter' => $plan['starter'],
            'group' => $plan['group'],
            'deck_label' => $plan['deck_label'],
            'stamina' => 3,
            'stamina_max' => 3,
            'stop' => $stop,
            'attempt' => $attempt,
            'stage' => 'ready',
            'deck' => $plan['deck'],
            'swaps' => [],
            'plan' => ['stops' => $plan['stops']],
            'room' => null,
            'results' => [],
            'last_result' => null,
            'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
        ];
    }

    private function build(array $run): array
    {
        return \tourBuildRoom($run, self::$cardsData);
    }

    /** Every card of a seat that came from its main deck list / its Energy list. */
    private function seatCards(array $p): array
    {
        $main = array_merge(
            $p['main_deck'], $p['hand'], $p['success_lives'], $p['waiting_room'] ?? [], $p['live_zone'] ?? [],
            array_values(array_filter($p['stage'], 'is_array'))
        );
        $energy = array_merge($p['energy_deck'], $p['energy_zone']);
        return [$main, $energy];
    }

    private function sorted(array $nos): array
    {
        $nos = array_map('strval', array_values($nos));
        sort($nos);
        return $nos;
    }

    private function isLive(string $no): bool
    {
        return \tourCardIsLive(self::$cardMap[$no] ?? null);
    }

    private function assertCommonRoom(array $built, array $run, string $label): array
    {
        $state = $built['state'];
        $ps = $run['plan']['stops'][$run['stop']];
        $this->assertMatchesRegularExpression('/^[0-9A-F]{8}$/', $built['room_id'], $label);
        $this->assertSame($built['room_id'], $state['room_id'], $label);
        $this->assertSame($built['p1_token'], $state['players']['p1']['token'], $label);
        $this->assertSame($built['cpu_token'], $state['players']['p2']['token'], $label);
        $this->assertNotSame($built['p1_token'], $built['cpu_token'], $label);

        $ids = [];
        foreach (['p1', 'p2'] as $pid) {
            [$main, $energy] = $this->seatCards($state['players'][$pid]);
            $this->assertCount(60, $main, "$label $pid main cards");
            $this->assertCount(12, $energy, "$label $pid Energy");
            foreach (array_merge($main, $energy) as $card) {
                $ids[] = $card['instance_id'];
            }
        }
        $this->assertCount(144, array_unique($ids), "$label unique instance ids");

        $this->assertSame([
            'run_id' => $run['run_id'],
            'stop' => $run['stop'],
            'attempt' => $run['attempt'],
            'kind' => $ps['kind'],
            'venue' => $ps['venue'],
            'total' => 5,
            'passive_cpu' => $ps['kind'] === 'encore',
            'goal_live' => $ps['kind'] === 'encore' ? $ps['encore']['live'] : null,
        ], $state['tour'], $label);
        $this->assertSame(['v' => 1, 'seed' => $run['seed'] . '#' . $run['stop'] . '#' . $run['attempt'], 'c' => []], $state['rng'], $label);
        $this->assertTrue($state['_missions_applied'], $label);
        $this->assertTrue($state['cpu_solo'], $label);
        $this->assertSame($ps['cpu_difficulty'], $state['cpu_difficulty'], $label);
        foreach (['tutorial_guide', 'tutorial_lesson', 'is_tutorial', 'ranked', 'event_match', 'phase_timer_cfg', 'mission_queue_cpu'] as $absent) {
            $this->assertArrayNotHasKey($absent, $state, "$label $absent");
        }
        $this->assertNotSame('tutorial', $state['mode'] ?? '', $label);
        $this->assertNotSame('ranked', $state['mode'] ?? '', $label);
        $this->assertTrue(\isCpuSoloMatch($state), $label);
        $this->assertFalse(\isCpuPlayer($state['players']['p1']), $label);
        $this->assertTrue(\isCpuPlayer($state['players']['p2']), $label);
        $this->assertSame('cpu:' . $ps['cpu_difficulty'], $state['players']['p2']['deck_choice'], $label);
        $this->assertSame($run['starter'], $state['players']['p1']['deck_choice'], $label);
        foreach (['p1', 'p2'] as $pid) {
            $this->assertArrayNotHasKey('discord_id', $state['players'][$pid], $label);
            $this->assertTrue($state['players'][$pid]['ready_mulligan'] || $pid === 'p1', $label);
        }
        return $state;
    }

    /** Item 11: Sprint, head start and boss rooms. */
    public function testMatchRoomsForEveryStopKind(): void
    {
        $expect = [
            0 => ['kind' => 'sprint', 'head' => [2, 2], 'diff' => 'easy'],
            1 => ['kind' => 'sprint', 'head' => [2, 2], 'diff' => 'normal'],
            3 => ['kind' => 'head', 'head' => [1, 1], 'diff' => 'normal'],
            4 => ['kind' => 'boss', 'head' => [0, 1], 'diff' => 'hard'],
        ];
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            foreach ($expect as $stop => $want) {
                $run = $this->runDoc($starter, 31337 + $s * 7919 + $stop);
                $run['stop'] = $stop;
                $ps = $run['plan']['stops'][$stop];
                $label = "$starter stop $stop";
                $this->assertSame($want['kind'], $ps['kind'], $label);
                $state = $this->assertCommonRoom($this->build($run), $run, $label);
                $p1 = $state['players']['p1'];
                $p2 = $state['players']['p2'];

                $this->assertSame('setup', $state['phase'], $label);
                $this->assertSame('setup', $state['status'], $label);
                $this->assertSame($ps['first'], $state['first_player'], $label);
                $this->assertFalse($p1['ready_mulligan'], $label);
                $this->assertTrue($p2['ready_mulligan'], $label);
                $this->assertSame(0, $p2['mulligan_redrawn'], $label);
                $this->assertSame($want['diff'], $state['cpu_difficulty'], $label);
                $this->assertArrayNotHasKey('turn_limit', $state, $label);

                $this->assertCount($want['head'][0], $p1['success_lives'], $label);
                $this->assertCount($want['head'][1], $p2['success_lives'], $label);
                $this->assertCount(6, $p1['hand'], $label);
                $this->assertCount(6, $p2['hand'], $label);
                $this->assertCount(3, $p1['energy_zone'], $label);
                $this->assertCount(60 - 6 - $want['head'][0], $p1['main_deck'], $label);
                $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p1['stage'], $label);

                // The cards are exactly the run deck and the planned opponent list, nothing added.
                [$m1, $e1] = $this->seatCards($p1);
                [$m2, $e2] = $this->seatCards($p2);
                $this->assertSame($this->sorted($run['deck']['main']), $this->sorted($this->tourNos($m1)), $label);
                $this->assertSame($this->sorted($run['deck']['energy']), $this->sorted($this->tourNos($e1)), $label);
                $this->assertSame($this->sorted($ps['opp']['main']), $this->sorted($this->tourNos($m2)), $label);
                $this->assertSame($this->sorted($ps['opp']['energy']), $this->sorted($this->tourNos($e2)), $label);

                // Banked Success Lives: the lowest-scoring Lives of each seat's own list.
                foreach ([['p1', $run['deck']['main'], $p1], ['p2', $ps['opp']['main'], $p2]] as [$pid, $list, $seat]) {
                    $scores = [];
                    foreach ($list as $no) {
                        if ($this->isLive($no)) {
                            $scores[] = intval(self::$cardMap[$no]['score'] ?? 0);
                        }
                    }
                    sort($scores);
                    $banked = array_map(static fn($c) => intval($c['score'] ?? 0), $seat['success_lives']);
                    foreach ($seat['success_lives'] as $card) {
                        $this->assertTrue($this->isLive($card['card_no']), "$label $pid banks only Lives");
                    }
                    sort($banked);
                    $this->assertSame(array_slice($scores, 0, count($banked)), $banked, "$label $pid lowest scores first");
                }

                if ($want['kind'] === 'boss') {
                    $this->assertSame($ps['boss']['stage_card'], $p2['stage']['center']['card_no'], $label);
                    $this->assertTrue($p2['stage']['center']['active'], $label);
                    $this->assertNull($p2['stage']['left'], $label);
                    $this->assertNull($p2['stage']['right'], $label);
                    $this->assertSame(1, $ps['boss']['extra_energy'], $label);
                    $this->assertCount(4, $p2['energy_zone'], $label);
                    $this->assertCount(8, $p2['energy_deck'], $label);
                    $this->assertCount(60 - 6 - 1 - 1, $p2['main_deck'], $label);
                    foreach ($p2['energy_zone'] as $e) {
                        $this->assertTrue($e['active'], $label);
                    }
                } else {
                    $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p2['stage'], $label);
                    $this->assertCount(3, $p2['energy_zone'], $label);
                    $this->assertCount(60 - 6 - $want['head'][1], $p2['main_deck'], $label);
                }
            }
        }
    }

    /** Item 11: the Encore room. */
    public function testEncoreRoom(): void
    {
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            $run = $this->runDoc($starter, 555 + $s * 104729, 2);
            $ps = $run['plan']['stops'][2];
            $enc = $ps['encore'];
            $label = "$starter encore";
            $state = $this->assertCommonRoom($this->build($run), $run, $label);
            $p1 = $state['players']['p1'];
            $p2 = $state['players']['p2'];

            $this->assertSame(['playing', 3, 'main_second', 'p2', 'p1'],
                [$state['status'], $state['turn'], $state['phase'], $state['first_player'], $state['active_player']], $label);
            $this->assertSame(3, $state['turn_limit'], $label);
            $this->assertSame('p1', $state['turn_limit_loser'], $label);
            $this->assertTrue($p1['ready_mulligan'], $label);
            $this->assertTrue($p2['ready_mulligan'], $label);

            $this->assertSame($enc['hand'], $this->tourNos($p1['hand']), $label);
            $this->assertSame($enc['stage']['left'], $p1['stage']['left']['card_no'], $label);
            $this->assertSame($enc['stage']['right'], $p1['stage']['right']['card_no'], $label);
            $this->assertNull($p1['stage']['center'], $label);
            $this->assertTrue($p1['stage']['left']['active'] && $p1['stage']['right']['active'], $label);
            $this->assertSame($enc['banked'], $this->tourNos($p1['success_lives']), $label);
            $this->assertCount($enc['energy'], $p1['energy_zone'], $label);
            $this->assertCount(52, $p1['main_deck'], $label);
            $this->assertSame($enc['yell_stack'], array_slice($this->tourNos($p1['main_deck']), 0, 12), "$label stacked deck top");
            // Below the stack: the run deck in its seeded order.
            $c = 0;
            $filler = $run['deck']['main'];
            \tcgRngShuffle($filler, $run['seed'] . '#2#0', 'open:p1:main', $c);
            $this->assertSame(array_slice($filler, 0, 40), array_slice($this->tourNos($p1['main_deck']), 12), $label);

            $this->assertSame([], $p2['hand'], $label);
            $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p2['stage'], $label);
            $this->assertSame([], $p2['success_lives'], $label);
            $this->assertCount(3, $p2['energy_zone'], $label);
            $this->assertCount(60, $p2['main_deck'], $label);
            $this->assertSame($this->sorted($ps['opp']['main']), $this->sorted($this->tourNos($p2['main_deck'])), $label);
        }
    }

    /** Item 12. */
    public function testSameRunStopAndAttemptOpenTheSameWay(): void
    {
        $order = fn(array $state): array => [
            $this->tourNos($state['players']['p1']['hand']),
            $this->tourNos($state['players']['p1']['main_deck']),
            $this->tourNos($state['players']['p1']['energy_deck']),
            $this->tourNos($state['players']['p1']['energy_zone']),
            $this->tourNos($state['players']['p1']['success_lives']),
            $this->tourNos($state['players']['p2']['hand']),
            $this->tourNos($state['players']['p2']['main_deck']),
            $this->tourNos($state['players']['p2']['energy_deck']),
            $this->tourNos($state['players']['p2']['energy_zone']),
            $this->tourNos($state['players']['p2']['success_lives']),
            $state['first_player'],
        ];
        foreach ([0, 1, 2, 3, 4] as $stop) {
            $run = $this->runDoc('liella', 20260 + $stop, $stop);
            $a = $this->build($run);
            // The global generator plays no part: disturb it between the two builds.
            mt_srand(12345 + $stop);
            $scratch = range(1, 50);
            shuffle($scratch);
            $b = $this->build($run);
            $this->assertNotSame($a['room_id'], $b['room_id']);
            $this->assertNotSame($a['p1_token'], $b['p1_token']);
            $this->assertSame($order($a['state']), $order($b['state']), "stop $stop built twice");

            $retry = $run;
            $retry['attempt'] = 1;
            $c = $this->build($retry);
            $this->assertNotSame($order($a['state']), $order($c['state']), "stop $stop attempt 1 is shuffled differently");

            $other = $this->runDoc('liella', 99000 + $stop, $stop);
            $this->assertNotSame($order($a['state'])[0], $order($this->build($other)['state'])[0], "stop $stop other code");
        }
    }

    /** Item 13: the newest drafted card is in the opening six. */
    public function testDraftedCardStartsInTheOpeningHand(): void
    {
        $memberDrafts = 0;
        $liveDrafts = 0;
        $moved = 0;
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            for ($i = 0; $i < 6; $i++) {
                $n = 4000 + $s * 1009 + $i * 31;
                // A Member drafted after stop 0, seen at stop 1.
                $run = $this->runDoc($starter, $n, 0);
                $run['stage'] = 'draft';
                $draft = \tourRunDraftView($run);
                \tourRunDraftPick($run, 0, $i % 3, $draft['suggest'][$i % 3]);
                $in = $draft['offer'][$i % 3];
                $this->assertSame([1, 'ready'], [$run['stop'], $run['stage']]);
                $state = $this->build($run)['state'];
                $this->assertContains($in, $this->tourNos($state['players']['p1']['hand']), "$starter $n Member");
                $memberDrafts++;

                // Where it would have been without the rule.
                $list = $run['deck']['main'];
                \tourBankSuccessLives($list, 2, self::$cardMap);
                $c = 0;
                \tcgRngShuffle($list, $run['seed'] . '#1#0', 'open:p1:main', $c);
                if (array_search($in, $list, true) >= 6) {
                    $moved++;
                    // Only two positions were exchanged: the rest of the order is the plain seeded shuffle.
                    $got = array_merge($this->tourNos($state['players']['p1']['hand']), $this->tourNos($state['players']['p1']['main_deck']));
                    $differs = 0;
                    foreach ($got as $k => $no) {
                        $differs += ($no !== $list[$k]) ? 1 : 0;
                    }
                    $this->assertLessThanOrEqual(2, $differs, "$starter $n");
                }

                // A Live drafted after stop 1 and no pick after the Encore, seen at stop 3 where one
                // Live is banked: the drafted Live must be in hand, not among the Success Lives.
                $run = $this->runDoc($starter, $n, 1);
                $run['stage'] = 'draft';
                $draft = \tourRunDraftView($run);
                $live = $draft['offer'][2];
                $this->assertTrue($this->isLive($live));
                \tourRunDraftPick($run, 1, 2, $draft['suggest'][2]);
                $run['stage'] = 'draft';
                \tourRunDraftPick($run, 2, -1, -1);
                $this->assertSame([3, 'ready'], [$run['stop'], $run['stage']]);
                $state = $this->build($run)['state'];
                $p1 = $state['players']['p1'];
                $this->assertContains($live, $this->tourNos($p1['hand']), "$starter $n Live");
                $this->assertCount(1, $p1['success_lives']);
                $copies = count(array_keys($run['deck']['main'], $live, true));
                if ($copies === 1) {
                    $this->assertNotContains($live, $this->tourNos($p1['success_lives']), "$starter $n the drafted Live is not banked");
                }
                [$main] = $this->seatCards($p1);
                $this->assertSame($this->sorted($run['deck']['main']), $this->sorted($this->tourNos($main)));
                $liveDrafts++;
            }
        }
        $this->assertSame(42, $memberDrafts);
        $this->assertSame(42, $liveDrafts);
        $this->assertGreaterThan(20, $moved, 'the rule was exercised, not satisfied by chance');
    }

    /** Item 14. */
    public function testMulliganIsSeededAndStartsTheMatch(): void
    {
        $run = $this->runDoc('sunshine', 8642, 0);
        $after = [];
        foreach ([[1, 4], [1, 4], [0, 2, 5]] as $k => $positions) {
            $state = $this->build($run)['state'];
            $ids = [];
            foreach ($positions as $pos) {
                $ids[] = $state['players']['p1']['hand'][$pos]['instance_id'];
            }
            $returned = array_map(fn($pos) => $state['players']['p1']['hand'][$pos]['card_no'], $positions);
            $deckBefore = $this->tourNos($state['players']['p1']['main_deck']);
            $p2Before = [$this->tourNos($state['players']['p2']['hand']), $this->tourNos($state['players']['p2']['main_deck'])];
            mt_srand($k + 1);
            $state = \applyAction($state, 'p1', 'mulligan', ['card_ids' => $ids]);

            $this->assertSame('playing', $state['status']);
            $this->assertSame(1, $state['turn']);
            $this->assertSame('main_first', $state['phase']);
            $this->assertSame($state['first_player'], $state['active_player']);
            $this->assertTrue($state['players']['p1']['ready_mulligan']);
            $this->assertSame(count($positions), $state['players']['p1']['mulligan_redrawn']);
            $this->assertArrayHasKey('mull:p1', $state['rng']['c']);
            $this->assertArrayNotHasKey('mull:p2', $state['rng']['c']);
            // The CPU kept its seeded hand; only the first player's turn draw touched a deck.
            $firstIsCpu = $state['first_player'] === 'p2';
            $p2Hand = $this->tourNos($state['players']['p2']['hand']);
            $this->assertSame($p2Before[0], array_slice($p2Hand, 0, 6));
            $this->assertCount($firstIsCpu ? 7 : 6, $p2Hand);

            $p1 = $state['players']['p1'];
            $all = array_merge($this->tourNos($p1['hand']), $this->tourNos($p1['main_deck']));
            $this->assertSame($this->sorted(array_merge($this->tourNos($this->build($run)['state']['players']['p1']['hand']), $deckBefore)), $this->sorted($all));
            $this->assertNotSame($deckBefore, $this->tourNos($p1['main_deck']), 'the deck was reshuffled');
            $after[$k] = [$this->tourNos($p1['hand']), $this->tourNos($p1['main_deck']), $returned];
        }
        $this->assertSame($after[0], $after[1], 'same cards returned, same result');
        $this->assertNotSame($after[0][1], $after[2][1]);

        // Keeping every card does not shuffle at all.
        $state = $this->build($run)['state'];
        $deck = $this->tourNos($state['players']['p1']['main_deck']);
        $state = \applyAction($state, 'p1', 'mulligan', ['card_ids' => []]);
        $this->assertSame([], $state['rng']['c']);
        $now = $this->tourNos($state['players']['p1']['main_deck']);
        $this->assertSame($state['first_player'] === 'p1' ? array_slice($deck, 1) : $deck, $now);
    }

    /** A room without a seed mulligans as before and never gains Tour fields. */
    public function testOrdinaryRoomMulliganIsUntouched(): void
    {
        $created = \createRoom(['name' => 'Plain P1', 'deck' => 'nijigasaki']);
        \joinRoom(['room_id' => $created['room_id'], 'name' => 'Plain P2', 'deck' => 'cpu', 'cpu_difficulty' => 'easy', 'first_player' => 'p1']);
        $state = \loadGame($created['room_id']);
        $this->assertSame('setup', $state['phase']);
        $before = $this->sorted(array_merge($this->tourNos($state['players']['p1']['hand']), $this->tourNos($state['players']['p1']['main_deck'])));
        $ids = [$state['players']['p1']['hand'][0]['instance_id'], $state['players']['p1']['hand'][3]['instance_id']];
        $state = \applyAction($state, 'p1', 'mulligan', ['card_ids' => $ids]);
        $this->assertArrayNotHasKey('rng', $state);
        $this->assertArrayNotHasKey('tour', $state);
        $this->assertArrayNotHasKey('turn_limit', $state);
        $this->assertCount(6, $state['players']['p1']['hand']);
        $this->assertSame(2, $state['players']['p1']['mulligan_redrawn']);
        $this->assertSame($before, $this->sorted(array_merge($this->tourNos($state['players']['p1']['hand']), $this->tourNos($state['players']['p1']['main_deck']))));
    }

    /** Item 15. */
    public function testWhatTheClientIsShown(): void
    {
        foreach ([0, 2] as $stop) {
            $run = $this->runDoc('muse', 1212, $stop);
            $built = $this->build($run);
            $state = $built['state'];
            $view = \filterStateForPlayer($state, $built['p1_token']);
            $this->assertArrayNotHasKey('rng', $view);
            $this->assertStringNotContainsString($run['seed'] . '#', json_encode($view), 'the match seed is nowhere in the view');
            $this->assertSame($state['tour'], $view['tour']);
            $this->assertTrue($view['cpu_solo']);
            $this->assertSame($state['cpu_difficulty'], $view['cpu_difficulty']);
            $this->assertSame([], $view['players']['p2']['main_deck']);
            $this->assertSame(count($state['players']['p2']['main_deck']), $view['players']['p2']['main_deck_count']);
            $this->assertSame($this->sorted($this->tourNos($state['players']['p2']['main_deck'])), $view['players']['p2']['main_deck_cards']);
            $this->assertSame('', $view['players']['p2']['token']);
            if ($stop === 2) {
                $this->assertSame(3, $view['turn_limit']);
                $this->assertSame('p1', $view['turn_limit_loser']);
                $this->assertSame($run['plan']['stops'][2]['encore']['live'], $view['tour']['goal_live']);
            }
            // The server-side state still has it.
            $this->assertArrayHasKey('rng', $state);
            $this->assertTrue(\isCpuSoloMatch($state));

            // Once an action has been taken the room keeps a copy of its opening board for replays.
            // That copy holds the seed too, and it must not reach a player or a spectator either.
            $played = \captureReplayBaselineIfNeeded($state);
            $this->assertSame($state['rng'], $played['replay_baseline']['rng'] ?? null, 'the stored copy keeps the seed');
            $view = \filterStateForPlayer($played, $built['p1_token']);
            $this->assertSame([], $this->pathsOfKey($view, 'rng'), 'no "rng" key anywhere in the player view');
            $this->assertStringNotContainsString($run['seed'] . '#', json_encode($view), 'the match seed is nowhere in the view');
            $this->assertArrayHasKey('tour', $view);
        }
    }

    /** Every path at which $key occurs in a nested array. */
    private function pathsOfKey(array $node, string $key, string $prefix = ''): array
    {
        $out = [];
        foreach ($node as $k => $v) {
            if ((string)$k === $key) {
                $out[] = $prefix . $k;
            }
            if (is_array($v)) {
                $out = array_merge($out, $this->pathsOfKey($v, $key, $prefix . $k . '.'));
            }
        }
        return $out;
    }

    public function testSpectatorViewHasNoSeed(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/spectate.php');
        $at = strpos($src, 'function filterStateForSpectator');
        $this->assertNotFalse($at);
        $body = substr($src, $at, 1200);
        $this->assertMatchesRegularExpression('/\$filtered = tcgStripServerOnlyState\(\$state\);/', $body);
        $this->assertSame(['a' => 1], \tcgStripServerOnlyState(['a' => 1, 'rng' => ['seed' => 's'], 'replay_baseline' => ['rng' => 1], 'action_log' => [1]]));
    }

    /** Item 15: a name the engine would take for a CPU seat. */
    public function testPlayerNames(): void
    {
        foreach (['COMET', 'CPU fan', 'COM', 'my CPU', "\u{1F916} bot", '', '   ', "\x01\x02"] as $name) {
            $this->assertSame('Player', \tourSafeName($name), json_encode($name));
        }
        // The engine's seat check is exact about case, and so is this.
        foreach (['cpu', 'Computer', 'Comet'] as $name) {
            $this->assertSame($name, \tourSafeName($name));
            $this->assertFalse(\isCpuPlayer(['name' => $name, 'deck_choice' => 'muse']));
        }
        $this->assertSame('Aki', \tourSafeName('  Aki  '));
        $this->assertSame('&lt;b&gt;Aki&lt;/b&gt;', \tourSafeName('<b>Aki</b>'));
        $this->assertSame('あいうえおかきくけこさしすせそたちつてとなにぬね', \tourSafeName('あいうえおかきくけこさしすせそたちつてとなにぬねのはひふへほ'));
        $this->assertSame('a b', \tourSafeName("a\nb"));

        foreach (['COMET', 'CPU fan'] as $name) {
            foreach ([0, 2] as $stop) {
                $state = $this->build($this->runDoc('muse', 77, $stop, 0, $name))['state'];
                $this->assertSame('Player', $state['players']['p1']['name']);
                $this->assertTrue(\isCpuSoloMatch($state));
            }
        }
        $state = $this->build($this->runDoc('muse', 77, 0, 0, 'Aki'))['state'];
        $this->assertSame('Aki', $state['players']['p1']['name']);
        $this->assertSame('CPU (Easy)', $state['players']['p2']['name']);
    }

    /** A Sprint room after the mulligan, in the Live Judge of a round with the given Lives in storage. */
    private function judgeState(array $liveZoneOf, array $winners, bool $tie): array
    {
        $state = $this->build($this->runDoc('nijigasaki', 4711, 0))['state'];
        $state = \applyAction($state, 'p1', 'mulligan', ['card_ids' => []]);
        $this->assertSame('playing', $state['status']);
        foreach ($liveZoneOf as $pid) {
            $p = $state['players'][$pid];
            foreach ($p['main_deck'] as $i => $card) {
                if ($this->isLive($card['card_no'])) {
                    array_splice($p['main_deck'], $i, 1);
                    $p['live_zone'] = [$card];
                    break;
                }
            }
            $this->assertCount(1, $p['live_zone']);
            $state['players'][$pid] = $p;
        }
        $state['phase'] = 'live_judge';
        $state['live_attempt'] = $liveZoneOf;
        $state['_live_judge_ctx'] = [
            'live_winners' => $winners,
            'block_tie_success' => false,
            'is_score_tie' => $tie,
            'success_placed_by' => [],
            'winner_index' => 0,
        ];
        return $state;
    }

    /** Item 16: a 2-2 start needs no change to the win rules. */
    public function testSprintIsDecidedByTheNextSoleLiveWin(): void
    {
        foreach (['p1', 'p2'] as $winner) {
            $state = $this->judgeState([$winner], [$winner], false);
            $this->assertCount(2, $state['players'][$winner]['success_lives']);
            $after = \advanceLiveJudgeWinners($state);
            $this->assertSame('finished', $after['status'], $winner);
            $this->assertSame($winner, $after['winner']);
            $this->assertSame('game', $after['end_reason']);
            $this->assertSame($winner, $after['natural_win_locked']);
            $this->assertCount(3, $after['players'][$winner]['success_lives']);
            $this->assertTrue(\tcgCoinsNaturalFinish($after), 'a natural finish: only the Tour guard keeps it from paying');
            $this->assertSame(0, \tcgCoinsForFinishedMatch($after, 'p1'));
            $this->assertSame(0, \tcgCoinsForFinishedMatch($after, 'p2'));
        }
    }

    public function testSprintScoreTieAtTwoEachPlacesNothing(): void
    {
        $state = $this->judgeState(['p1', 'p2'], ['p1', 'p2'], true);
        $turn = $state['turn'];
        $after = \advanceLiveJudgeWinners($state);
        $this->assertSame('playing', $after['status']);
        $this->assertArrayNotHasKey('winner', array_filter($after, static fn($v) => $v !== null));
        $this->assertCount(2, $after['players']['p1']['success_lives']);
        $this->assertCount(2, $after['players']['p2']['success_lives']);
        $this->assertSame([], $after['players']['p1']['live_zone']);
        $this->assertSame([], $after['players']['p2']['live_zone']);
        $this->assertSame($turn + 1, $after['turn'], 'the room goes on to the next turn');
        $this->assertContains($after['phase'], ['main_first', 'active_first']);
        $this->assertArrayNotHasKey('end_reason', array_filter($after, static fn($v) => $v !== null));
    }
}
