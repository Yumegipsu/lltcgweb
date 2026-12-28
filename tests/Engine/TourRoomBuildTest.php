<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — the rooms the builder makes for each kind of node: what is on the board (the Members
 * the opponent starts with on Stage, the player's own head start from run upgrades and the Rehearsal
 * roll), that the same run, stop and attempt always open the same way, the drafted card in the
 * opening hand, the seeded mulligan, what the client is shown, and that a 2-2 start needs no change
 * to the win rules.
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

    /** Five matches in a row (sprint, sprint, sprint, head start, boss), one node per layer. */
    private static function lineLayers(): array
    {
        return [
            self::tourLayer(['sprint'], ['shape' => ['M', 'M', 'M']]),
            self::tourLayer(['sprint'], ['shape' => ['M', 'M', 'L'], 'cpu' => 'normal']),
            self::tourLayer(['sprint'], ['shape' => ['M', 'M', 'M']]),
            self::tourLayer(['head'], ['stage' => [7, 4], 'cpu' => 'normal']),
            self::tourLayer(['boss'], ['stage' => [9, 6], 'cpu' => 'hard', 'upgrades' => 10]),
        ];
    }

    /** A run document standing on node $stop-0 of the five-match line (never saved). */
    private function runDoc(string $starter, int $n, int $stop = 0, int $attempt = 0, string $name = 'Aki'): array
    {
        return $this->tourDocAt($this->tourDoc($starter, $n, self::lineLayers(), $name), $stop, 0, $attempt);
    }

    /** A run document standing on the Encore node of a three-layer map (never saved). */
    private function encoreDoc(string $starter, int $n, string $name = 'Aki'): array
    {
        return $this->tourDocAt($this->tourDoc($starter, $n, self::tourEncoreLayers(), $name), 1);
    }

    /** Every match node that is not the Encore, of the real map of a code: the document standing on each. */
    private function docsOnEveryMatchNode(string $starter, int $n): array
    {
        $doc = $this->tourDoc($starter, $n);
        $out = [];
        foreach ($doc['plan']['layers'] as $i => $nodes) {
            foreach ($nodes as $lane => $node) {
                if (in_array($node['kind'], ['sprint', 'head', 'boss', 'elite'], true)) {
                    $out[] = $this->tourDocAt($doc, $i, $lane);
                }
            }
        }
        return $out;
    }

    /** card_no on each Stage slot (null for an empty one). */
    private function stageNos(array $p): array
    {
        return array_map(static fn($c) => is_array($c) ? (string)$c['card_no'] : null, $p['stage']);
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

        $yell = $ps['kind'] === 'encore' ? null : (['sunshine' => 1, 'nijigasaki_cheer' => 2][$run['starter']] ?? null);
        $this->assertSame([
            'run_id' => $run['run_id'],
            'stop' => $run['stop'],
            'attempt' => $run['attempt'],
            'kind' => $ps['kind'],
            'venue' => $ps['venue'],
            'total' => count($run['plan']['stops']),
            'leg' => 0,
            'legs' => 1,
            'passive_cpu' => $ps['kind'] === 'encore',
            'goal_live' => $ps['kind'] === 'encore' ? $ps['encore']['live'] : null,
            'cpu_holds_lives' => true,
        ] + ($yell === null ? [] : ['yell_bonus' => ['n' => $yell, 'until' => 3]]) + [
            // What the idol charms read at the end: the Success Lives each side began with, the idols
            // on Stage for each Live won, and the surplus Hearts of those Lives.
            'head' => ['p1' => count($state['players']['p1']['success_lives']), 'p2' => count($state['players']['p2']['success_lives'])],
            'bond' => [],
            'surplus' => 0,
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

    /** Item 11 and item 4: Sprint, head start and boss rooms, on every match node of real maps. */
    public function testMatchRoomsForEveryNodeKind(): void
    {
        $head = ['sprint' => [2, 2], 'head' => [1, 1], 'boss' => [0, 0], 'elite' => [1, 1]]; // the first map's boss starts level
        $built = ['sprint' => 0, 'head' => 0, 'boss' => 0, 'elite' => 0];
        $twoOnStage = 0;
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            foreach ([31337 + $s * 7919, 90001 + $s * 104729] as $n) {
                foreach ($this->docsOnEveryMatchNode($starter, $n) as $run) {
                    $stop = $run['stop'];
                    $ps = $run['plan']['stops'][$stop];
                    $want = ['kind' => $ps['kind'], 'head' => $head[$ps['kind']], 'diff' => $ps['kind'] === 'elite' ? TOUR_PLAN_MAP_CPU[TOUR_PLAN_LAYERS[$stop]['cpu']] : TOUR_PLAN_LAYERS[$stop]['cpu']];
                    $label = "$starter {$run['seed']} node {$ps['id']} ({$ps['kind']})";
                    $state = $this->assertCommonRoom($this->build($run), $run, $label);
                    $built[$ps['kind']]++;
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
                    // Without a run upgrade or a Rehearsal level the player starts with an empty Stage.
                    $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p1['stage'], $label);

                    // The cards are exactly the run deck and the planned opponent list, nothing added.
                    [$m1, $e1] = $this->seatCards($p1);
                    [$m2, $e2] = $this->seatCards($p2);
                    $this->assertSame($this->sorted($run['deck']['main']), $this->sorted($this->tourNos($m1)), $label);
                    $this->assertSame($this->sorted($run['deck']['energy']), $this->sorted($this->tourNos($e1)), $label);
                    $this->assertSame($this->sorted($ps['opp']['main']), $this->sorted($this->tourNos($m2)), $label);
                    $this->assertSame($this->sorted($ps['opp']['energy']), $this->sorted($this->tourNos($e2)), $label);

                    // Banked Success Lives: Lives of each seat's own list, picked at random per match.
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
                        if ($banked) {
                            self::$bankSeen++;
                            if ($banked !== array_slice($scores, 0, count($banked))) {
                                self::$bankNotLowest++;
                            }
                        }
                    }

                    // The Members the node names stand on the opponent's Stage, on their slots, active,
                    // and each has left the opponent's deck: one copy fewer among the other cards.
                    $this->assertNotEmpty($ps['stage'], $label);
                    $expect = ['left' => null, 'center' => null, 'right' => null];
                    foreach ($ps['stage'] as $st) {
                        $expect[$st['slot']] = $st['card'];
                    }
                    $this->assertSame($expect, $this->stageNos($p2), "$label: the opponent's starting Stage");
                    $elsewhere = array_count_values($this->tourNos(array_merge($p2['main_deck'], $p2['hand'], $p2['success_lives'])));
                    $inList = array_count_values($ps['opp']['main']);
                    $onStage = array_count_values(array_column($ps['stage'], 'card'));
                    foreach ($onStage as $no => $copies) {
                        $this->assertSame($inList[$no] - $copies, $elsewhere[$no] ?? 0, "$label: $no on Stage is no longer in the deck");
                    }
                    foreach ($ps['stage'] as $st) {
                        $member = $p2['stage'][$st['slot']];
                        $this->assertTrue($member['active'], $label);
                        $this->assertTrue(\isMemberCard($member), $label);
                        $this->assertNotSame('', (string)$member['instance_id'], $label);
                    }
                    $stageCount = count($ps['stage']);
                    $twoOnStage += $stageCount === 2 ? 1 : 0;
                    $this->assertCount(60 - 6 - $want['head'][1] - $stageCount, $p2['main_deck'], $label);
                    $this->assertSame([], $p2['waiting_room'] ?? [], $label);

                    if ($want['kind'] === 'boss') {
                        $this->assertSame($ps['boss']['stage_card'], $p2['stage']['center']['card_no'], $label);
                        $this->assertNotNull($p2['stage']['left'], $label);
                        $this->assertNull($p2['stage']['right'], $label);
                        $this->assertSame(1, $ps['boss']['extra_energy'], $label);
                        $this->assertCount(4, $p2['energy_zone'], $label);
                        $this->assertCount(8, $p2['energy_deck'], $label);
                        foreach ($p2['energy_zone'] as $e) {
                            $this->assertTrue($e['active'], $label);
                        }
                    } else {
                        $this->assertCount(3, $p2['energy_zone'], $label);
                        $this->assertCount(9, $p2['energy_deck'], $label);
                    }
                }
            }
        }
        $this->assertGreaterThan(40, $built['sprint'], json_encode($built));
        $this->assertGreaterThan(25, $built['head'], json_encode($built));
        $this->assertGreaterThan(5, $built['elite'], json_encode($built));
        $this->assertSame(14, $built['boss']);
        $this->assertGreaterThan(40, $twoOnStage, 'nodes with two starting Members were built');
    }

    /** Item 4: a node whose starting Stage cannot be put on the board is an error, not a silent gap. */
    public function testOpponentStageMustComeFromItsOwnList(): void
    {
        $run = $this->runDoc('muse', 4242, 3);
        $ps = $run['plan']['stops'][3];
        $this->assertCount(2, $ps['stage']);
        $notInList = null;
        foreach (self::$pool['starters']['muse']['main'] as $no) {
            if (!in_array($no, $ps['opp']['main'], true) && \tourCardIsMember(self::$cardMap[$no])) {
                $notInList = $no;
                break;
            }
        }
        $this->assertNotNull($notInList);
        $live = null;
        foreach ($ps['opp']['main'] as $no) {
            if ($this->isLive($no)) {
                $live = $no;
            }
        }
        $bad = [
            'a card the opponent does not hold' => [['slot' => 'center', 'card' => $notInList]],
            'no card' => [['slot' => 'center', 'card' => '']],
            'a slot that does not exist' => [['slot' => 'top', 'card' => $ps['stage'][0]['card']]],
            'one slot twice' => [['slot' => 'center', 'card' => $ps['stage'][0]['card']], ['slot' => 'center', 'card' => $ps['stage'][1]['card']]],
            'a Live' => [['slot' => 'center', 'card' => $live]],
        ];
        foreach ($bad as $what => $stage) {
            $doc = $run;
            $doc['plan']['stops'][3]['stage'] = $stage;
            try {
                $this->build($doc);
                $this->fail("a room was built with $what on the opponent's Stage");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Tour room', $e->getMessage(), $what);
            }
        }
    }

    /** No starting Stage at all (a table without caps) builds an empty Stage. */
    public function testNodeWithoutStageBuildsAnEmptyStage(): void
    {
        $run = $this->runDoc('muse', 4242, 0);
        unset($run['plan']['stops'][0]['stage']);
        $p2 = $this->build($run)['state']['players']['p2'];
        $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p2['stage']);
        $this->assertCount(60 - 6 - 2, $p2['main_deck']);
    }

    /** Item 11: the Encore room. */
    public function testEncoreRoom(): void
    {
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            $run = $this->encoreDoc($starter, 555 + $s * 104729);
            $ps = $run['plan']['stops'][1];
            $enc = $ps['encore'];
            $this->assertSame(\tourEncorePlan($run['seed'], self::$pool, $run['group'], self::$cardMap), $enc, 'the board of this code');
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
            \tcgRngShuffle($filler, $run['seed'] . '#1#0', 'open:p1:main', $c);
            $this->assertSame(array_slice($filler, 0, 40), array_slice($this->tourNos($p1['main_deck']), 12), $label);

            $this->assertSame([], $p2['hand'], $label);
            $this->assertSame(['left' => null, 'center' => null, 'right' => null], $p2['stage'], $label);
            $this->assertSame([], $p2['success_lives'], $label);
            $this->assertCount(3, $p2['energy_zone'], $label);
            $this->assertCount(60, $p2['main_deck'], $label);
            $this->assertSame($this->sorted($ps['opp']['main']), $this->sorted($this->tourNos($p2['main_deck'])), $label);

            // Item 4: the prepared board is the same whatever the run owns. No head start, no extra
            // Energy, no seventh card: any of them would change the puzzle.
            $rich = $run;
            $rich['perks'] = ['opening_act', 'extra_energy', 'big_hand'];
            $rich['meta'] = ['rehearsal' => 3, 'stamina' => 1, 'advance' => 3];
            $board = fn(array $st): array => [
                $this->tourNos($st['players']['p1']['hand']), $this->stageNos($st['players']['p1']), $this->tourNos($st['players']['p1']['main_deck']),
                $this->tourNos($st['players']['p1']['energy_zone']), $this->tourNos($st['players']['p1']['success_lives']),
                $this->stageNos($st['players']['p2']), $this->tourNos($st['players']['p2']['energy_zone']), $this->tourNos($st['players']['p2']['hand']),
            ];
            $this->assertSame($board($state), $board($this->build($rich)['state']), "$label: run upgrades do not touch the Encore board");
            $this->assertSame(['sure' => false, 'chance' => 0], \tourRunView($rich)['stops'][1]['my_stage'], $label);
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
            $this->stageNos($state['players']['p1']),
            $this->stageNos($state['players']['p2']),
            $state['first_player'],
        ];
        $rich = ['perks' => ['opening_act', 'extra_energy', 'big_hand'], 'meta' => ['rehearsal' => 2, 'stamina' => 0, 'advance' => 0]];
        foreach ([0, 1, 2, 3, 4, 'encore', 'upgrades 0', 'upgrades 3', 'upgrades 4'] as $stop) {
            if ($stop === 'encore') {
                $run = $this->encoreDoc('liella', 20266);
                $other = $this->encoreDoc('liella', 99006);
            } elseif (is_string($stop)) {
                // The same for a run with every run upgrade and a Rehearsal level.
                $at = intval(substr($stop, -1));
                $run = $rich + $this->runDoc('liella', 20270 + $at, $at);
                $other = $rich + $this->runDoc('liella', 99010 + $at, $at);
            } else {
                $run = $this->runDoc('liella', 20260 + $stop, $stop);
                $other = $this->runDoc('liella', 99000 + $stop, $stop);
            }
            $a = $this->build($run);
            // The global generator plays no part: disturb it between the two builds.
            mt_srand(12345 + crc32((string)$stop));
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

            $this->assertNotSame($order($a['state'])[0], $order($this->build($other)['state'])[0], "stop $stop other code");
        }
    }

    private static int $bankSeen = 0;
    private static int $bankNotLowest = 0;

    /**
     * The Lives a seat starts with as Success Lives are a seeded random pick, not the lowest scores:
     * otherwise an upgrade on a low-score Live is wasted, because that Live never reaches the deck.
     */
    public function testBankedSuccessLivesAreARandomPick(): void
    {
        $notLowest = 0;
        $seen = 0;
        $different = 0;
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            for ($i = 0; $i < 8; $i++) {
                $run = $this->runDoc($starter, 7100 + $s * 53 + $i, 0);
                $lives = [];
                foreach ($run['deck']['main'] as $no) {
                    if ($this->isLive($no)) {
                        $lives[] = intval(self::$cardMap[$no]['score'] ?? 0);
                    }
                }
                sort($lives);
                $picks = [];
                foreach ([0, 1, 2] as $attempt) {
                    $list = $run['deck']['main'];
                    $seed = $run['seed'] . '#3#' . $attempt;
                    $taken = \tourBankSuccessLives($list, 1, self::$cardMap, [], $seed, 'bank:p1');
                    $again = $run['deck']['main'];
                    $this->assertSame($taken, \tourBankSuccessLives($again, 1, self::$cardMap, [], $seed, 'bank:p1'), 'same seed, same pick');
                    $this->assertTrue($this->isLive($taken[0]));
                    $this->assertCount(count($run['deck']['main']) - 1, $list);
                    $picks[] = $taken[0];
                    $seen++;
                    if (intval(self::$cardMap[$taken[0]]['score'] ?? 0) > $lives[0]) {
                        $notLowest++;
                    }
                }
                $different += count(array_unique($picks)) > 1 ? 1 : 0;
            }
        }
        $this->assertGreaterThan(intdiv($seen, 5), $notLowest, 'a Live above the lowest score is often the one set aside');
        $this->assertGreaterThan(10, $different, 'another attempt of the same match can set a different Live aside');

        // A kept position (the newest drafted card) is still passed over.
        $run = $this->runDoc('muse', 7400, 0);
        $liveAt = [];
        foreach ($run['deck']['main'] as $k => $no) {
            if ($this->isLive($no)) {
                $liveAt[] = $k;
            }
        }
        foreach ($liveAt as $k) {
            $list = $run['deck']['main'];
            $before = count(array_keys($list, $list[$k], true));
            $taken = \tourBankSuccessLives($list, count($liveAt) - 1, self::$cardMap, [$k], $run['seed'] . '#2#0', 'bank:p1');
            $this->assertSame($before - count(array_keys($taken, $run['deck']['main'][$k], true)) >= 1, true, 'the kept Live stays in the deck');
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
                $this->assertSame([1, 'route'], [$run['stop'], $run['stage']]);
                \tourRunChoose($run, 1, 0);
                $this->assertSame([1, 'ready'], [$run['stop'], $run['stage']]);
                $state = $this->build($run)['state'];
                $this->assertContains($in, $this->tourNos($state['players']['p1']['hand']), "$starter $n Member");
                $memberDrafts++;

                // Where it would have been without the rule.
                $list = $run['deck']['main'];
                \tourBankSuccessLives($list, 2, self::$cardMap, [], $run['seed'] . '#1#0', 'bank:p1');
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

                // A Live drafted after stop 1 and no pick after stop 2, seen at stop 3 where one
                // Live is banked: the drafted Live must be in hand, not among the Success Lives.
                $run = $this->runDoc($starter, $n, 1);
                $run['stage'] = 'draft';
                $draft = \tourRunDraftView($run);
                $live = $draft['offer'][2];
                $this->assertTrue($this->isLive($live));
                \tourRunDraftPick($run, 1, 2, $draft['suggest'][2]);
                \tourRunChoose($run, 2, 0);
                $run['stage'] = 'draft';
                \tourRunDraftPick($run, 2, -1, -1);
                \tourRunChoose($run, 3, 0);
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
        foreach ([0, 'encore'] as $stop) {
            $run = $stop === 'encore' ? $this->encoreDoc('muse', 1212) : $this->runDoc('muse', 1212, 0);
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
            if ($stop === 'encore') {
                $this->assertSame(3, $view['turn_limit']);
                $this->assertSame('p1', $view['turn_limit_loser']);
                $this->assertSame($run['plan']['stops'][1]['encore']['live'], $view['tour']['goal_live']);
            } else {
                // The opponent's starting Stage is on the board for the player to see.
                $this->assertSame($run['plan']['stops'][0]['stage'][0]['card'], $view['players']['p2']['stage']['center']['card_no']);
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
            foreach ([0, 'encore'] as $stop) {
                $state = $this->build($stop === 'encore' ? $this->encoreDoc('muse', 77, $name) : $this->runDoc('muse', 77, 0, 0, $name))['state'];
                $this->assertSame('Player', $state['players']['p1']['name']);
                $this->assertTrue(\isCpuSoloMatch($state));
            }
        }
        $state = $this->build($this->runDoc('muse', 77, 0, 0, 'Aki'))['state'];
        $this->assertSame('Aki', $state['players']['p1']['name']);
        $this->assertSame('CPU (Easy)', $state['players']['p2']['name']);
    }

    /** Cost of a catalog Member. */
    private function cost(string $no): int
    {
        return intval(self::$cardMap[$no]['cost'] ?? 0);
    }

    /** Item 4: the three run upgrades, each alone and all together, on every kind of match. */
    public function testRunUpgradesChangeThePlayersOpening(): void
    {
        $withStage = 0;
        foreach (TOUR_SEED_STARTERS as $s => $starter) {
            foreach ([0, 3, 4] as $stop) {
                $plain = $this->runDoc($starter, 7100 + $s * 613 + $stop, $stop);
                $label = "$starter stop $stop";
                $base = $this->build($plain)['state'];
                $b1 = $base['players']['p1'];
                $head = count($b1['success_lives']);
                $this->assertSame([6, 3, 9, 60 - 6 - $head], [count($b1['hand']), count($b1['energy_zone']), count($b1['energy_deck']), count($b1['main_deck'])], $label);
                $this->assertSame(['sure' => false, 'chance' => 0], \tourRunView($plain)['stops'][$stop]['my_stage'], $label);

                // Extra Energy: four Energy, all active; nothing else moves.
                $p1 = $this->build(['perks' => ['extra_energy']] + $plain)['state']['players']['p1'];
                $this->assertCount(4, $p1['energy_zone'], "$label extra_energy");
                $this->assertCount(8, $p1['energy_deck'], "$label extra_energy");
                foreach ($p1['energy_zone'] as $e) {
                    $this->assertTrue($e['active'], "$label extra_energy");
                }
                $this->assertSame($this->tourNos($b1['hand']), $this->tourNos($p1['hand']), "$label extra_energy");
                $this->assertSame($this->tourNos($b1['main_deck']), $this->tourNos($p1['main_deck']), "$label extra_energy");
                $this->assertSame($this->stageNos($b1), $this->stageNos($p1), "$label extra_energy");

                // Big Hand: the seventh card is the one that was on top of the deck.
                $p1 = $this->build(['perks' => ['big_hand']] + $plain)['state']['players']['p1'];
                $this->assertCount(7, $p1['hand'], "$label big_hand");
                $this->assertSame(array_merge($this->tourNos($b1['hand']), [$b1['main_deck'][0]['card_no']]), $this->tourNos($p1['hand']), "$label big_hand");
                $this->assertSame(array_slice($this->tourNos($b1['main_deck']), 1), $this->tourNos($p1['main_deck']), "$label big_hand");
                $this->assertCount(3, $p1['energy_zone'], "$label big_hand");

                // Opening Act: one Member of the deck in the centre, costing 4 at most, out of the deck.
                $run = ['perks' => ['opening_act']] + $plain;
                $this->assertSame(['sure' => true, 'chance' => 0], \tourRunView($run)['stops'][$stop]['my_stage'], $label);
                $state = $this->build($run)['state'];
                $p1 = $state['players']['p1'];
                $this->assertNull($p1['stage']['left'], "$label opening_act");
                $this->assertNull($p1['stage']['right'], "$label opening_act");
                $member = $p1['stage']['center'];
                $this->assertIsArray($member, "$label opening_act");
                $this->assertTrue(\isMemberCard($member), "$label opening_act");
                $this->assertTrue($member['active'], "$label opening_act");
                $this->assertContains($member['card_no'], $plain['deck']['main'], "$label opening_act");
                $this->assertLessThanOrEqual(\TOUR_PLAYER_STAGE_MAX_COST, $this->cost($member['card_no']), "$label opening_act");
                $this->assertSame(4, \TOUR_PLAYER_STAGE_MAX_COST);
                $this->assertCount(6, $p1['hand'], "$label opening_act");
                $this->assertCount(60 - 6 - $head - 1, $p1['main_deck'], "$label opening_act: the Member left the deck");
                $elsewhere = $this->tourNos(array_merge($p1['hand'], $p1['main_deck'], $p1['success_lives']));
                $this->assertSame(
                    count(array_keys($plain['deck']['main'], $member['card_no'], true)) - 1,
                    count(array_keys($elsewhere, $member['card_no'], true)),
                    "$label opening_act: one copy fewer in hand and deck"
                );
                [$m1] = $this->seatCards($p1);
                $this->assertSame($this->sorted($plain['deck']['main']), $this->sorted($this->tourNos($m1)), "$label opening_act: still the run's 60 cards");
                $this->assertSame($this->tourNos($b1['success_lives']), $this->tourNos($p1['success_lives']), "$label opening_act");
                // The opponent's side is untouched by anything the player owns.
                $this->assertSame($this->stageNos($base['players']['p2']), $this->stageNos($state['players']['p2']), $label);
                $this->assertSame($this->tourNos($base['players']['p2']['hand']), $this->tourNos($state['players']['p2']['hand']), $label);
                $this->assertCount(count($base['players']['p2']['energy_zone']), $state['players']['p2']['energy_zone'], $label);
                $withStage++;

                // All three together.
                $rich = ['perks' => ['big_hand', 'opening_act', 'extra_energy']] + $plain;
                $all = $this->assertCommonRoom($this->build($rich), $rich, "$label all")['players']['p1'];
                $this->assertSame([7, 4, 8, 60 - 7 - $head - 1], [count($all['hand']), count($all['energy_zone']), count($all['energy_deck']), count($all['main_deck'])], "$label all");
                $this->assertSame($member['card_no'], $all['stage']['center']['card_no'], "$label all: the same Member as with Opening Act alone");
            }
        }
        $this->assertSame(21, $withStage);
    }

    /** Item 4: which Member the player's head start takes. */
    public function testPlayerStagePick(): void
    {
        $byCost = [];
        $live = null;
        foreach (self::$pool['starters']['muse']['main'] as $no) {
            if (\tourCardIsMember(self::$cardMap[$no])) {
                $byCost[$this->cost($no)] ??= $no;
            } else {
                $live ??= $no;
            }
        }
        ksort($byCost);
        $cheap = array_values(array_filter($byCost, fn(int $c): bool => $c <= 4, ARRAY_FILTER_USE_KEY));
        $dear = array_values(array_filter($byCost, fn(int $c): bool => $c > 4, ARRAY_FILTER_USE_KEY));
        $this->assertGreaterThanOrEqual(2, count($cheap));
        $this->assertGreaterThanOrEqual(2, count($dear));
        $act = ['perks' => ['opening_act']];

        // Among Members costing 4 or less, a seeded pick: every one of them comes up, no dearer one ever.
        $seen = [];
        for ($k = 0; $k < 60; $k++) {
            $list = array_merge([$live], $dear, $cheap, [$live]);
            $before = $list;
            $got = \tourPlayerStageCards($act, $list, self::$cardMap, "S#0#$k", null);
            $this->assertSame(['center'], array_keys($got));
            $this->assertContains($got['center'], $cheap);
            $seen[$got['center']] = true;
            $this->assertCount(count($before) - 1, $list, 'the Member left the list');
            $rest = $before;
            unset($rest[array_search($got['center'], $rest, true)]);
            $this->assertSame(array_values($rest), $list, 'the rest keeps its order');
            $again = $before;
            $this->assertSame($got, \tourPlayerStageCards($act, $again, self::$cardMap, "S#0#$k", null), 'the same seed picks the same Member');
        }
        $this->assertCount(count($cheap), $seen, 'the pick is spread over every Member that qualifies');

        // No Member costs 4 or less: the cheapest one.
        $list = array_merge([$live], array_reverse($dear));
        $got = \tourPlayerStageCards($act, $list, self::$cardMap, 'S#0#0', null);
        $this->assertSame(['center' => $dear[0]], $got);
        // No Member at all: nobody.
        $list = [$live, $live];
        $this->assertSame([], \tourPlayerStageCards($act, $list, self::$cardMap, 'S#0#0', null));
        $this->assertSame([$live, $live], $list);
        // The newest drafted card is passed over while another Member qualifies...
        for ($k = 0; $k < 20; $k++) {
            $list = [$cheap[0], $cheap[1]];
            $this->assertSame(['center' => $cheap[1]], \tourPlayerStageCards($act, $list, self::$cardMap, "S#1#$k", $cheap[0]));
        }
        // ...and taken when it is the only one.
        $list = [$live, $cheap[0], $dear[0]];
        $this->assertSame(['center' => $cheap[0]], \tourPlayerStageCards($act, $list, self::$cardMap, 'S#1#0', $cheap[0]));
        // Without the upgrade and without a Rehearsal level: nobody, and the list is not touched.
        $list = [$cheap[0], $cheap[1]];
        $this->assertSame([], \tourPlayerStageCards([], $list, self::$cardMap, 'S#0#0', null));
        $this->assertSame([$cheap[0], $cheap[1]], $list);

        // In a room: the card drafted last is in the opening hand, never the one put on Stage.
        $run = $this->runDoc('muse', 606, 0);
        $run['stage'] = 'draft';
        $draft = \tourRunDraftView($run);
        \tourRunDraftPick($run, 0, 0, $draft['suggest'][0]);
        \tourRunChoose($run, 1, 0);
        $run['perks'] = ['opening_act'];
        $p1 = $this->build($run)['state']['players']['p1'];
        $this->assertContains($draft['offer'][0], $this->tourNos($p1['hand']));
        $this->assertNotSame($draft['offer'][0], $p1['stage']['center']['card_no']);
    }

    /** Item 4: the Rehearsal roll. One roll per match seed, at the rate of the level the run began with. */
    public function testRehearsalRoll(): void
    {
        $this->assertSame([0, 25, 50, 75], \TOUR_META_REHEARSAL_PCT);
        $members = [];
        foreach (self::$pool['starters']['liella']['main'] as $no) {
            if (\tourCardIsMember(self::$cardMap[$no])) {
                $members[] = $no;
            }
        }
        // The rate over 2000 match seeds, with the roll read off the seeded stream it is documented to use.
        $rolls = 2000;
        foreach ([0 => 0, 1 => 25, 2 => 50, 3 => 75, 9 => 75, -1 => 0] as $level => $pct) {
            $run = ['meta' => ['rehearsal' => $level]];
            $hits = 0;
            for ($k = 0; $k < $rolls; $k++) {
                $seed = "1C15NM77#3#$k";
                $list = $members;
                $got = \tourPlayerStageCards($run, $list, self::$cardMap, $seed, null);
                $c = 0;
                $expect = $pct > 0 && \tcgRngDraw($seed, 'pstage:roll', $c, 100) < $pct;
                $this->assertSame($expect, $got !== [], "level $level seed $seed");
                if ($got !== []) {
                    $this->assertSame(['center'], array_keys($got), 'a Rehearsal Member alone takes the centre');
                    $this->assertLessThanOrEqual(4, $this->cost($got['center']));
                    $this->assertCount(count($members) - 1, $list);
                    $hits++;
                } else {
                    $this->assertSame($members, $list);
                }
            }
            $this->assertEqualsWithDelta($pct / 100, $hits / $rolls, 0.035, "level $level: $hits of $rolls");
        }
        // A higher level never loses a head start a lower level had on the same seed.
        for ($k = 0; $k < 200; $k++) {
            $had = false;
            foreach ([1, 2, 3] as $level) {
                $list = $members;
                $has = \tourPlayerStageCards(['meta' => ['rehearsal' => $level]], $list, self::$cardMap, "X#0#$k", null) !== [];
                $this->assertTrue($has || !$had, "seed $k level $level");
                $had = $has;
            }
        }

        // In rooms: the same run, stop and attempt always roll the same; attempts and stops roll apart.
        $onStage = 0;
        $both = 0;
        $builds = 0;
        foreach ([1 => 25, 2 => 50, 3 => 75] as $level => $pct) {
            foreach ([0, 4] as $stop) {
                for ($attempt = 0; $attempt < 12; $attempt++) {
                    $run = $this->runDoc('liella', 8800 + $stop, $stop, $attempt);
                    $run['meta'] = ['rehearsal' => $level, 'stamina' => 0, 'advance' => 0];
                    $label = "level $level stop $stop attempt $attempt";
                    $this->assertSame(['sure' => false, 'chance' => $pct], \tourRunView($run)['stops'][$stop]['my_stage'], $label);
                    $c = 0;
                    $expect = \tcgRngDraw($run['seed'] . "#$stop#$attempt", 'pstage:roll', $c, 100) < $pct;
                    $p1 = $this->build($run)['state']['players']['p1'];
                    $this->assertSame($expect, $p1['stage']['center'] !== null, $label);
                    $this->assertNull($p1['stage']['left'], $label);
                    $this->assertSame($this->stageNos($p1), $this->stageNos($this->build($run)['state']['players']['p1']), "$label: built twice");
                    $this->assertCount(60 - 6 - count($p1['success_lives']) - ($expect ? 1 : 0), $p1['main_deck'], $label);
                    $onStage += $expect ? 1 : 0;
                    $builds++;

                    // With Opening Act as well: that Member in the centre, the Rehearsal one on the left.
                    $run['perks'] = ['opening_act'];
                    $this->assertSame(['sure' => true, 'chance' => $pct], \tourRunView($run)['stops'][$stop]['my_stage'], $label);
                    $p1 = $this->build($run)['state']['players']['p1'];
                    $this->assertNotNull($p1['stage']['center'], $label);
                    $this->assertSame($expect, $p1['stage']['left'] !== null, $label);
                    $this->assertNull($p1['stage']['right'], $label);
                    if ($expect) {
                        $both++;
                        $this->assertTrue($p1['stage']['left']['active'], $label);
                        $this->assertLessThanOrEqual(4, $this->cost($p1['stage']['left']['card_no']), $label);
                        $this->assertNotSame($p1['stage']['center']['instance_id'], $p1['stage']['left']['instance_id'], $label);
                        $this->assertCount(60 - 6 - count($p1['success_lives']) - 2, $p1['main_deck'], $label);
                        [$m1] = $this->seatCards($p1);
                        $this->assertSame($this->sorted($run['deck']['main']), $this->sorted($this->tourNos($m1)), $label);
                    }
                }
            }
        }
        $this->assertSame(72, $builds);
        $this->assertGreaterThan(20, $onStage, 'some of the 72 rolls succeeded');
        $this->assertLessThan(60, $onStage, 'and some did not');
        $this->assertSame($onStage, $both);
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
