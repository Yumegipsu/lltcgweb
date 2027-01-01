<?php

declare(strict_types=1);

namespace LLTCG\Tests\Missions;

use PHPUnit\Framework\TestCase;

final class MissionProgressTest extends TestCase
{
    private string $discordId;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/missions.php';
        $this->discordId = 'test_missions_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->discordId, ['username' => 'Mission Test']);
    }

    public function testDailyPeriodKeyUsesJstDateFormat(): void
    {
        $def = tcgMissionDefById('daily_ranked_match');
        $this->assertNotNull($def);
        $period = tcgMissionPeriodKey($def);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $period);
        $this->assertSame(tcgTodayJst(), $period);
    }

    public function testRetroactiveRankedMilestonesFromGamesCount(): void
    {
        $db = tcgDb();
        $db->prepare('UPDATE tcg_rank SET games = 10, wins = 5, losses = 5, updated_at = ? WHERE discord_id = ?')
            ->execute([time(), $this->discordId]);

        tcgMissionBackfillRetroactive($this->discordId);

        $period = '';
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_ranked_1', $period));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_ranked_5', $period));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_ranked_10', $period));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_ranked_50', $period));
    }

    public function testRankedAndUnrankedProgressShownInMissionList(): void
    {
        $db = tcgDb();
        $db->prepare('UPDATE tcg_rank SET games = 7, wins = 4, losses = 3, updated_at = ? WHERE discord_id = ?')
            ->execute([time(), $this->discordId]);
        $db->prepare('UPDATE tcg_users SET unranked_games = 1, updated_at = ? WHERE discord_id = ?')
            ->execute([time(), $this->discordId]);

        $list = tcgMissionListForUser($this->discordId);
        $byId = [];
        foreach ($list as $m) {
            $byId[$m['id']] = $m;
        }

        $this->assertSame(1, $byId['ms_ranked_1']['progress'] ?? null);
        $this->assertSame(5, $byId['ms_ranked_5']['progress'] ?? null);
        $this->assertSame(7, $byId['ms_ranked_10']['progress'] ?? null);
        $this->assertSame(7, $byId['ms_ranked_50']['progress'] ?? null);
        $this->assertSame(50, $byId['ms_ranked_50']['threshold'] ?? null);
        $this->assertSame(7, $byId['ms_ranked_50']['ranked_games'] ?? null);
        $this->assertSame(1, $byId['ms_unranked_1']['progress'] ?? null);
        $this->assertSame(1, $byId['ms_unranked_1']['unranked_games'] ?? null);
    }

    public function testRankedFinishCreditsDailyAndThresholds(): void
    {
        require_once dirname(__DIR__, 2) . '/matchmaking.php';

        $oppId = 'test_ranked_opp_' . bin2hex(random_bytes(3));
        tcgEnsureUser($oppId, ['username' => 'Ranked Opp']);

        $state = [
            'status' => 'finished',
            'mode' => 'ranked',
            'winner' => 'p1',
            'turn' => 6,
            'ranked' => [
                'p1_discord_id' => $this->discordId,
                'p2_discord_id' => $oppId,
            ],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'Opponent',
                    'discord_id' => $oppId,
                ],
            ],
        ];
        tcgApplyRankResult($this->discordId, $oppId, false);

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertContains('daily_ranked_match', $ids);
        $this->assertContains('ms_ranked_1', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'daily_ranked_match', tcgTodayJst()));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_ranked_1', ''));

        $list = tcgMissionListForUser($this->discordId);
        $byId = [];
        foreach ($list as $m) {
            $byId[$m['id']] = $m;
        }
        $this->assertSame(1, $byId['ms_ranked_1']['progress'] ?? null);
        $this->assertSame(1, $byId['ms_ranked_5']['progress'] ?? null);
        $this->assertSame('completed', $byId['ms_ranked_1']['status'] ?? null);
        $this->assertSame('active', $byId['ms_ranked_5']['status'] ?? null);
    }

    public function testGroupDeckValidationMainOnlyAndMixedFails(): void
    {
        $cardMap = [
            'MUSE-1' => ['card_type_en' => 'Member', 'group' => "μ's"],
            'MUSE-2' => ['card_type_en' => 'Live', 'group' => "μ's"],
            'MUSE-E' => ['card_type_en' => 'Energy', 'group' => 'Sunshine'],
            'AQ-1' => ['card_type_en' => 'Member', 'group' => 'Sunshine'],
        ];

        $this->assertTrue(tcgDeckMainIsSingleGroup(['MUSE-1', 'MUSE-2', 'MUSE-E'], "μ's", $cardMap));
        $this->assertFalse(tcgDeckMainIsSingleGroup(['MUSE-1', 'AQ-1'], "μ's", $cardMap));
        $this->assertFalse(tcgDeckMainIsSingleGroup([], "μ's", $cardMap));
    }

    public function testMissionQueueCpuCreditsDailyRankedMatchWithoutElo(): void
    {
        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'cpu_solo' => true,
            'mission_queue_cpu' => true,
            'winner' => 'p1',
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Normal)',
                    'deck_choice' => 'cpu:normal',
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertContains('daily_ranked_match', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'daily_ranked_match', tcgTodayJst()));
        // Must not look like a real ranked finish for weekly / Elo ladders.
        $this->assertNotContains('weekly_ranked_win', $ids);
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_ranked_1', ''));
    }

    /** @return list<string> ids completed by a CPU match in this game mode */
    private function cpuMatchCompletions(string $gameMode, bool $fromRankedQueue): array
    {
        return array_column(tcgMissionOnGameFinished([
            'room_id' => 'CPUQ' . bin2hex(random_bytes(3)),
            'status' => 'finished',
            'mode' => 'unranked',
            'game_mode' => $gameMode,
            'cpu_solo' => true,
            'mission_queue_cpu' => $fromRankedQueue,
            'winner' => 'p1',
            'players' => [
                'p1' => ['id' => 'p1', 'name' => 'Human', 'discord_id' => $this->discordId],
                'p2' => ['id' => 'p2', 'name' => 'CPU (Normal)', 'deck_choice' => 'cpu:normal'],
            ],
        ]), 'id');
    }

    public function testMissionQueueCpuInRandomModeCreditsTheWeeklyRandomMission(): void
    {
        // Not an ordinary CPU match, and not another mode.
        $this->assertNotContains('weekly_ranked_random', $this->cpuMatchCompletions('randomized', false));
        $this->assertNotContains('weekly_ranked_random', $this->cpuMatchCompletions('standard', true));
        $this->assertNotContains('weekly_ranked_random', $this->cpuMatchCompletions('starters', false));

        $ids = $this->cpuMatchCompletions('randomized', true);
        $this->assertContains('weekly_ranked_random', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'weekly_ranked_random', tcgMissionWeekKey()));
        // The other weekly and monthly ranked missions still need real opponents.
        $this->assertNotContains('weekly_ranked_win', $ids);
        $this->assertSame(0, tcgMissionCounterGet($this->discordId, 'ranked', tcgMissionWeekKey()));
        $this->assertSame(0, tcgMissionCounterGet($this->discordId, 'ranked', tcgMissionMonthKey()));
        $this->assertNotContains('weekly_ranked_random', $this->cpuMatchCompletions('randomized', true), 'once a week');
    }

    public function testMissionQueueCpuInStarterModeCreditsTheWeeklyMission(): void
    {
        $this->assertContains('weekly_ranked_random', $this->cpuMatchCompletions('starters', true));
    }

    public function testFinishReportCarriesTheGameMode(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("'game_mode' => (string)(\$state['game_mode'] ?? '')", (string)file_get_contents($root . '/match_bridge.php'));
        $this->assertStringContainsString("'game_mode' => (string)(\$body['game_mode'] ?? '')", (string)file_get_contents($root . '/account.php'));
    }

    public function testOrdinaryCpuSoloDoesNotCreditDailyRankedMatch(): void
    {
        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'cpu_solo' => true,
            'winner' => 'p1',
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'deck_choice' => 'cpu:easy',
                ],
            ],
        ];
        $completions = tcgMissionOnGameFinished($state);
        $this->assertNotContains('daily_ranked_match', array_column($completions, 'id'));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'daily_ranked_match', tcgTodayJst()));
    }

    public function testGroupWinMilestoneCompletesForSignedInWinner(): void
    {
        $cards = json_decode((string)file_get_contents(CARDS_FILE), true) ?: [];
        $main = $cards['starter_decks']['nijigasaki']['main_deck'] ?? [];
        $this->assertNotEmpty($main);

        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'winner' => 'p1',
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                    'deck_snapshot' => ['main_nos' => $main, 'energy_nos' => []],
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'deck_choice' => 'cpu:easy',
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertContains('ms_win_nijigasaki', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_win_nijigasaki', ''));
    }

    public function testWinOnTurn3MilestoneCompletesAndClaimsCoinsPlusPr(): void
    {
        require_once dirname(__DIR__, 2) . '/coins.php';
        require_once dirname(__DIR__, 2) . '/ranked_pr_rewards.php';

        $beforeCoins = tcgGetCoins($this->discordId);
        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'winner' => 'p1',
            'turn' => 3,
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'deck_choice' => 'cpu:easy',
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertContains('ms_win_turn_3', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_win_turn_3', ''));

        $stateWrongTurn = $state;
        $stateWrongTurn['turn'] = 4;
        $otherId = 'test_missions_t3_' . bin2hex(random_bytes(3));
        tcgEnsureUser($otherId, ['username' => 'Turn3 Other']);
        $stateWrongTurn['players']['p1']['discord_id'] = $otherId;
        $miss = tcgMissionOnGameFinished($stateWrongTurn);
        $this->assertNotContains('ms_win_turn_3', array_column($miss, 'id'));

        $claim = tcgMissionClaim($this->discordId, 'ms_win_turn_3');
        $this->assertSame('coins_and_pr_pack', $claim['mission']['reward_type'] ?? null);
        $this->assertSame(800, $claim['coins_gained'] ?? null);
        $this->assertSame($beforeCoins + 800, $claim['coins'] ?? null);
        $this->assertNotEmpty($claim['pr_pack']['cards'] ?? []);
        $this->assertTrue(tcgMissionIsClaimed($this->discordId, 'ms_win_turn_3', ''));
    }

    public function testYellAndLiveScorePeakMilestones(): void
    {
        require_once dirname(__DIR__, 2) . '/coins.php';
        require_once dirname(__DIR__, 2) . '/ranked_pr_rewards.php';

        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'winner' => 'p2',
            'turn' => 8,
            '_mission_peaks' => [
                'p1' => ['yell' => 20, 'live' => 15], // yell = Yell cards in one Live performance
            ],
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'deck_choice' => 'cpu:easy',
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertContains('ms_yell_score_20', $ids);
        $this->assertContains('ms_live_score_15', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_yell_score_20', ''));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_live_score_15', ''));

        $before = tcgGetCoins($this->discordId);
        $claimYell = tcgMissionClaim($this->discordId, 'ms_yell_score_20');
        $this->assertSame(500, $claimYell['coins_gained'] ?? null);
        $this->assertSame($before + 500, $claimYell['coins'] ?? null);
        $this->assertNotEmpty($claimYell['pr_pack']['cards'] ?? []);

        $claimLive = tcgMissionClaim($this->discordId, 'ms_live_score_15');
        $this->assertSame(500, $claimLive['coins_gained'] ?? null);
        $this->assertNotEmpty($claimLive['pr_pack']['cards'] ?? []);
    }

    public function testResignToCpuDoesNotGrantCpuGroupWinMission(): void
    {
        $cards = json_decode((string)file_get_contents(CARDS_FILE), true) ?: [];
        $liella = $cards['starter_decks']['liella']['main_deck']
            ?? $cards['starter_decks']['superstar']['main_deck']
            ?? [];
        $hasu = $cards['starter_decks']['hasunosora']['main_deck'] ?? [];
        $this->assertNotEmpty($liella);
        $this->assertNotEmpty($hasu);

        // Legacy bug: solo join copied human discord_id onto the CPU seat.
        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'winner' => 'p2',
            'end_reason' => 'resign',
            'resigned_by' => 'p1',
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Human',
                    'discord_id' => $this->discordId,
                    'deck_choice' => 'liella',
                    'deck_snapshot' => ['main_nos' => $liella, 'energy_nos' => []],
                ],
                'p2' => [
                    'id' => 'p2',
                    'name' => 'CPU (Easy)',
                    'discord_id' => $this->discordId,
                    'deck_choice' => 'cpu:easy',
                    'deck_snapshot' => ['main_nos' => $hasu, 'energy_nos' => []],
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $ids = array_column($completions, 'id');
        $this->assertNotContains('ms_win_hasunosora', $ids);
        $this->assertNotContains('ms_win_liella', $ids);
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_hasunosora', ''));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_liella', ''));
    }

    public function testRetractClaimedGroupWinClawsBackGemsFloorZero(): void
    {
        tcgMissionMarkCompleted($this->discordId, 'ms_win_hasunosora');
        tcgMissionClaim($this->discordId, 'ms_win_hasunosora');
        $this->assertSame(1000, tcgGetStarGems($this->discordId));

        // Spend most gems so clawback must floor at 0.
        tcgSoftClawbackStarGems($this->discordId, 900);
        $this->assertSame(100, tcgGetStarGems($this->discordId));

        $result = tcgMissionRetract($this->discordId, 'ms_win_hasunosora');
        $this->assertTrue($result['retracted']);
        $this->assertTrue($result['was_claimed']);
        $this->assertSame(100, $result['gems_clawed']);
        $this->assertSame(0, tcgGetStarGems($this->discordId));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_hasunosora', ''));
    }

    public function testClawbackFalseCpuGroupWinsKeepsLegitWins(): void
    {
        $cards = json_decode((string)file_get_contents(CARDS_FILE), true) ?: [];
        $cardMap = tcgBuildCardMap($cards);
        $hasu = $cards['starter_decks']['hasunosora']['main_deck'] ?? [];
        $niji = $cards['starter_decks']['nijigasaki']['main_deck'] ?? [];
        $this->assertNotEmpty($hasu);
        $this->assertNotEmpty($niji);

        // Illegit Hasu completion (as if old CPU-win path granted it).
        tcgMissionMarkCompleted($this->discordId, 'ms_win_hasunosora');
        tcgMissionClaim($this->discordId, 'ms_win_hasunosora');
        // Legit Niji completion.
        tcgMissionMarkCompleted($this->discordId, 'ms_win_nijigasaki');

        $falseState = [
            'status' => 'finished',
            'winner' => 'p2',
            'players' => [
                'p1' => [
                    'discord_id' => $this->discordId,
                    'deck_choice' => 'liella',
                    'deck_snapshot' => ['main_nos' => $niji, 'energy_nos' => []],
                ],
                'p2' => [
                    'name' => 'CPU (Easy)',
                    'discord_id' => $this->discordId,
                    'deck_choice' => 'cpu:easy',
                    'deck_snapshot' => ['main_nos' => $hasu, 'energy_nos' => []],
                ],
            ],
        ];
        $legitState = [
            'status' => 'finished',
            'winner' => 'p1',
            'players' => [
                'p1' => [
                    'discord_id' => $this->discordId,
                    'deck_choice' => 'nijigasaki',
                    'deck_snapshot' => ['main_nos' => $niji, 'energy_nos' => []],
                ],
                'p2' => [
                    'name' => 'CPU (Easy)',
                    'deck_choice' => 'cpu:easy',
                    'deck_snapshot' => ['main_nos' => $hasu, 'energy_nos' => []],
                ],
            ],
        ];

        $falseEv = tcgMissionGroupWinEvidenceFromState($falseState, $this->discordId, $cardMap);
        $legitEv = tcgMissionGroupWinEvidenceFromState($legitState, $this->discordId, $cardMap);
        $this->assertSame('false_cpu', $falseEv['ms_win_hasunosora'] ?? null);
        $this->assertSame('legit', $legitEv['ms_win_nijigasaki'] ?? null);

        // Persist evidence via a fake replay row for the false Hasu win only.
        $payload = json_encode([
            'schema_version' => 1,
            'meta' => ['saver_player_id' => 'p1'],
            'baseline' => $falseState,
            'actions' => [['index' => 1]],
        ], JSON_UNESCAPED_SLASHES);
        tcgDb()->prepare('INSERT INTO tcg_replays (
                discord_id, room_id, saver_player_id, saver_name, opponent_name, winner, end_reason,
                turn, phase, action_count, duration_seconds, payload_json, saved_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $this->discordId, 'TESTROOM', 'p1', 'Human', 'CPU', 'p2', 'resign',
                1, 'finished', 1, 1, $payload, time(),
            ]);

        // Legit niji evidence via second replay where human won.
        $payload2 = json_encode([
            'schema_version' => 1,
            'meta' => ['saver_player_id' => 'p1'],
            'baseline' => $legitState,
            'actions' => [['index' => 1]],
        ], JSON_UNESCAPED_SLASHES);
        tcgDb()->prepare('INSERT INTO tcg_replays (
                discord_id, room_id, saver_player_id, saver_name, opponent_name, winner, end_reason,
                turn, phase, action_count, duration_seconds, payload_json, saved_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $this->discordId, 'TESTROOM2', 'p1', 'Human', 'CPU', 'p1', null,
                1, 'finished', 1, 1, $payload2, time(),
            ]);

        $results = tcgMissionClawbackFalseCpuGroupWins();
        $mine = array_values(array_filter(
            $results,
            fn(array $r): bool => ($r['discord_id'] ?? '') === $this->discordId
        ));
        $ids = array_column($mine, 'mission_id');
        $this->assertContains('ms_win_hasunosora', $ids);
        $this->assertNotContains('ms_win_nijigasaki', $ids);
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_hasunosora', ''));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_win_nijigasaki', ''));
        $this->assertSame(0, tcgGetStarGems($this->discordId));
    }

    public function testClawbackRetractsGroupWinWithoutAnyEvidence(): void
    {
        tcgMissionMarkCompleted($this->discordId, 'ms_win_muse');
        tcgMissionClaim($this->discordId, 'ms_win_muse');
        $this->assertSame(1000, tcgGetStarGems($this->discordId));

        $results = tcgMissionClawbackFalseCpuGroupWins();
        $mine = array_values(array_filter(
            $results,
            fn(array $r): bool => ($r['discord_id'] ?? '') === $this->discordId
        ));
        $ids = array_column($mine, 'mission_id');
        $this->assertContains('ms_win_muse', $ids);
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_muse', ''));
        $this->assertSame(0, tcgGetStarGems($this->discordId));
    }

    public function testGroupWinMilestoneSkippedWithoutDiscordId(): void
    {
        $cards = json_decode((string)file_get_contents(CARDS_FILE), true) ?: [];
        $main = $cards['starter_decks']['nijigasaki']['main_deck'] ?? [];
        $this->assertNotEmpty($main);

        $state = [
            'status' => 'finished',
            'mode' => 'unranked',
            'winner' => 'p1',
            'players' => [
                'p1' => [
                    'id' => 'p1',
                    'name' => 'Guest',
                    'deck_snapshot' => ['main_nos' => $main, 'energy_nos' => []],
                ],
            ],
        ];

        $completions = tcgMissionOnGameFinished($state);
        $this->assertSame([], $completions);
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_win_nijigasaki', ''));
    }

    public function testProfileFlagMissionCompletesAndClaims(): void
    {
        $before = tcgGetStarGems($this->discordId);
        $completions = tcgMissionOnProfileFlagSet($this->discordId);
        $this->assertNotEmpty($completions);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_profile_flag', ''));

        $result = tcgMissionClaim($this->discordId, 'ms_profile_flag');
        $this->assertSame(100, $result['star_gems_gained']);
        $this->assertSame($before + 100, tcgGetStarGems($this->discordId));
    }

    public function testClaimGrantsGemsOnceAndRejectsDoubleClaim(): void
    {
        $before = tcgGetStarGems($this->discordId);
        tcgMissionMarkCompleted($this->discordId, 'ms_profile_banner');
        $result = tcgMissionClaim($this->discordId, 'ms_profile_banner');
        $this->assertSame(100, $result['star_gems_gained']);
        $this->assertSame($before + 100, $result['star_gems']);
        $this->assertSame($before + 100, tcgGetStarGems($this->discordId));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Mission reward already claimed');
        tcgMissionClaim($this->discordId, 'ms_profile_banner');
    }

    public function testDailyCompleteAllActiveUntilSubDailiesDone(): void
    {
        $def = tcgMissionDefById('daily_complete_all');
        $this->assertNotNull($def);
        $this->assertSame('active', tcgMissionStatusForDef($this->discordId, $def));

        $period = tcgTodayJst();
        tcgMissionMarkCompleted($this->discordId, 'daily_open_all_boosters', $period);
        tcgMissionMarkCompleted($this->discordId, 'daily_ranked_match', $period);
        tcgMissionMarkCompleted($this->discordId, 'daily_use_stamp', $period);

        $this->assertSame('active', tcgMissionStatusForDef($this->discordId, $def));
        $done = tcgMissionTryCompleteAllDaily($this->discordId);
        $this->assertNotEmpty($done);
        $this->assertSame('completed', tcgMissionStatusForDef($this->discordId, $def));
    }

    public function testLaunchDayRetroactiveDailyBoostersWhenAlreadyExhausted(): void
    {
        require_once dirname(__DIR__, 2) . '/booster.php';
        $today = TCG_MISSION_DAILY_BOOSTERS_BACKFILL_JST;
        $allow = tcgDailyOpenAllowance($this->discordId);
        $limit = intval($allow['limit'] ?? TCG_DAILY_PACK_LIMIT);

        $db = tcgDb();
        $db->prepare('UPDATE tcg_daily_state SET last_open_date = ?, packs_opened_today = ? WHERE discord_id = ?')
            ->execute([$today, $limit, $this->discordId]);

        tcgMissionBackfillDailyBoostersLaunchDay($this->discordId, $today);

        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'daily_open_all_boosters', $today));

        $otherDay = $today === '2026-07-08' ? '2026-07-09' : '2026-07-08';
        $uid2 = $this->discordId . '_no_backfill';
        tcgEnsureUser($uid2, ['username' => 'No backfill']);
        $db->prepare('UPDATE tcg_daily_state SET last_open_date = ?, packs_opened_today = ? WHERE discord_id = ?')
            ->execute([$otherDay, $limit, $uid2]);
        tcgMissionBackfillDailyBoostersLaunchDay($uid2, $otherDay);
        $this->assertFalse(tcgMissionIsCompleted($uid2, 'daily_open_all_boosters', $otherDay));
    }

    public function testStampMissionCompletesWhenDiscordIdPresent(): void
    {
        $before = tcgMissionIsCompleted($this->discordId, 'daily_use_stamp', tcgTodayJst());
        $this->assertFalse($before);

        $done = tcgMissionOnStampSent($this->discordId);
        $this->assertNotEmpty($done);
        $this->assertSame('daily_use_stamp', $done[0]['id'] ?? null);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'daily_use_stamp', tcgTodayJst()));
    }

    public function testMissionStampSentIsIdempotent(): void
    {
        $first = tcgMissionOnStampSent($this->discordId);
        $this->assertNotEmpty($first);
        $second = tcgMissionOnStampSent($this->discordId);
        $this->assertSame([], $second);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'daily_use_stamp', tcgTodayJst()));
    }

    public function testCollectionCardMilestonesCompleteAndGrantStarter(): void
    {
        require_once dirname(__DIR__, 2) . '/booster.php';
        if (!defined('TCG_MAX_DECK_PRESETS')) {
            define('TCG_MAX_DECK_PRESETS', 15);
        }
        if (!defined('CARDS_FILE')) {
            define('CARDS_FILE', dirname(__DIR__, 2) . '/cards.json');
        }
        $cards = tcgReadCardsDataFile();
        $this->assertNotEmpty($cards['starter_decks']['liella'] ?? null);
        $this->assertNotEmpty($cards['starter_decks']['muse'] ?? null);

        tcgGrantStarterDeck($this->discordId, 'liella', $cards);
        $this->assertSame(['liella'], tcgOwnedStarterKeys($this->discordId));

        // Inflate collection qty without needing 400 unique cards.
        $db = tcgDb();
        $db->prepare('INSERT INTO tcg_collection (discord_id, card_no, qty, acquired_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(discord_id, card_no) DO UPDATE SET qty = excluded.qty')
            ->execute([$this->discordId, 'TEST-FILL-CARD', 400, time()]);

        $completions = tcgMissionCheckCollectionThresholds($this->discordId);
        $ids = array_column($completions, 'id');
        $this->assertContains('ms_cards_400', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_cards_400', ''));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_cards_800', ''));

        try {
            tcgMissionClaim($this->discordId, 'ms_cards_400', null);
            $this->fail('Expected claim without starter to throw');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Choose a starter deck', $e->getMessage());
        }

        $result = tcgMissionClaim($this->discordId, 'ms_cards_400', 'muse');
        $this->assertSame('muse', $result['starter_granted']['starter_deck'] ?? null);
        $this->assertContains('muse', tcgOwnedStarterKeys($this->discordId));
        $this->assertContains('liella', tcgOwnedStarterKeys($this->discordId));
        $this->assertTrue(tcgMissionIsClaimed($this->discordId, 'ms_cards_400', ''));

        // Primary starter stays the initial pick.
        $stmt = $db->prepare('SELECT starter_deck FROM tcg_users WHERE discord_id = ?');
        $stmt->execute([$this->discordId]);
        $this->assertSame('liella', $stmt->fetchColumn());
    }

    public function testStickerExchangeMilestonesFromCounter(): void
    {
        $db = tcgDb();
        $db->prepare('UPDATE tcg_users SET sticker_exchanges = 10, updated_at = ? WHERE discord_id = ?')
            ->execute([time(), $this->discordId]);

        $completions = tcgMissionCheckStickerExchangeThresholds($this->discordId);
        $ids = array_column($completions, 'id');
        $this->assertContains('ms_sticker_1', $ids);
        $this->assertContains('ms_sticker_10', $ids);
        $this->assertNotContains('ms_sticker_50', $ids);

        $period = '';
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_sticker_1', $period));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_sticker_10', $period));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_sticker_50', $period));

        $list = tcgMissionListForUser($this->discordId);
        $byId = [];
        foreach ($list as $m) {
            $byId[$m['id']] = $m;
        }
        $this->assertSame(10, $byId['ms_sticker_10']['progress'] ?? null);
        $this->assertSame(10, $byId['ms_sticker_50']['progress'] ?? null);
        $this->assertSame(50, $byId['ms_sticker_50']['threshold'] ?? null);
    }

    public function testStickerExchangeBackfillFromCounter(): void
    {
        $db = tcgDb();
        $db->prepare('UPDATE tcg_users SET sticker_exchanges = 50, updated_at = ? WHERE discord_id = ?')
            ->execute([time(), $this->discordId]);

        tcgMissionBackfillRetroactive($this->discordId);

        $period = '';
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_sticker_1', $period));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_sticker_10', $period));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_sticker_50', $period));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_sticker_100', $period));
    }

    public function testPlayIdolMilestonesCoinsAndHiddenUntilStarted(): void
    {
        require_once dirname(__DIR__, 2) . '/coins.php';
        require_once dirname(__DIR__, 2) . '/play_stats.php';

        $idol = 'Honoka Kosaka';
        $id100 = 'ms_play_idol:' . $idol . ':100';
        $id500 = 'ms_play_idol:' . $idol . ':500';
        $def = tcgMissionDefById($id100);
        $this->assertNotNull($def);
        $this->assertSame('coins', $def['reward_type'] ?? null);
        $this->assertSame(200, intval($def['reward'] ?? 0));

        $listBefore = tcgMissionListForUser($this->discordId);
        $idsBefore = array_column($listBefore, 'id');
        $this->assertNotContains($id100, $idsBefore);

        tcgBumpPlayStat($this->discordId, TCG_PLAY_TRACKER_STAGE, TCG_PLAY_DIM_IDOL, $idol, 100);
        $completions = tcgMissionCheckPlayStatThresholds($this->discordId);
        $this->assertContains($id100, array_column($completions, 'id'));
        $this->assertNotContains($id500, array_column($completions, 'id'));

        $list = tcgMissionListForUser($this->discordId);
        $byId = [];
        foreach ($list as $m) {
            $byId[$m['id']] = $m;
        }
        $this->assertArrayHasKey($id100, $byId);
        $this->assertSame(100, $byId[$id100]['progress'] ?? null);
        $this->assertSame('completed', $byId[$id100]['status'] ?? null);
        $this->assertSame('missions.milestone.playIdol', $byId[$id100]['i18n_key'] ?? null);
        $this->assertSame($idol, $byId[$id100]['i18n_vars']['idol'] ?? null);
        $this->assertSame(100, intval($byId[$id100]['i18n_vars']['n'] ?? 0));
        $this->assertArrayHasKey($id500, $byId);
        $this->assertSame('active', $byId[$id500]['status'] ?? null);

        $beforeCoins = tcgGetCoins($this->discordId);
        $claim = tcgMissionClaim($this->discordId, $id100);
        $this->assertSame('coins', $claim['mission']['reward_type'] ?? null);
        $this->assertSame(200, intval($claim['coins_gained'] ?? 0));
        $this->assertSame($beforeCoins + 200, tcgGetCoins($this->discordId));
    }

    public function testPlayLiveGroupAndSubunitMilestones(): void
    {
        require_once dirname(__DIR__, 2) . '/play_stats.php';

        $unitId = 'ms_play_unit:Sunshine:100';
        $subId = 'ms_play_subunit:CYaRon！:100';
        $this->assertNotNull(tcgMissionDefById($unitId));
        // Subunit may use fullwidth or ascii bang depending on catalog — pick an existing play def.
        $subDef = null;
        foreach (tcgMissionPlayDefinitions() as $def) {
            if (($def['play_family'] ?? '') === 'subunit' && intval($def['threshold'] ?? 0) === 100) {
                $subDef = $def;
                break;
            }
        }
        $this->assertNotNull($subDef);

        tcgBumpPlayStat($this->discordId, TCG_PLAY_TRACKER_LIVE_SUCCESS, TCG_PLAY_DIM_UNIT, 'Sunshine', 100);
        tcgBumpPlayStat(
            $this->discordId,
            TCG_PLAY_TRACKER_LIVE_SUCCESS,
            TCG_PLAY_DIM_SUBUNIT,
            (string)$subDef['play_key'],
            100
        );
        $completions = tcgMissionCheckPlayStatThresholds($this->discordId);
        $ids = array_column($completions, 'id');
        $this->assertContains($unitId, $ids);
        $this->assertContains($subDef['id'], $ids);
    }

    public function testPlayStatBridgeDeltasUnlockMission(): void
    {
        require_once dirname(__DIR__, 2) . '/play_stats.php';
        $idol = 'Umi Sonoda';
        $missionId = 'ms_play_idol:' . $idol . ':100';
        $room = 'PLAY' . strtoupper(bin2hex(random_bytes(3)));
        tcgApplyPlayStatDeltasOnce($room, [
            $this->discordId => [
                [
                    'tracker' => TCG_PLAY_TRACKER_STAGE,
                    'dim' => TCG_PLAY_DIM_IDOL,
                    'key' => $idol,
                    'count' => 100,
                ],
            ],
        ]);
        $completions = tcgMissionCheckPlayStatThresholds($this->discordId);
        $this->assertContains($missionId, array_column($completions, 'id'));
        $this->assertFalse(tcgApplyPlayStatDeltasOnce($room, [
            $this->discordId => [
                [
                    'tracker' => TCG_PLAY_TRACKER_STAGE,
                    'dim' => TCG_PLAY_DIM_IDOL,
                    'key' => $idol,
                    'count' => 100,
                ],
            ],
        ]));
        $this->assertSame(100, tcgGetPlayStat($this->discordId, TCG_PLAY_TRACKER_STAGE, TCG_PLAY_DIM_IDOL, $idol));
    }

    public function testFriendMissionsCompleteAndClaimGemsAndCoins(): void
    {
        require_once dirname(__DIR__, 2) . '/social.php';
        require_once dirname(__DIR__, 2) . '/coins.php';
        tcgSocialEnsureSchema();

        $other = 'test_friend_other_' . bin2hex(random_bytes(3));
        tcgEnsureUser($other, ['username' => 'Friend Other']);
        [$lo, $hi] = tcgSocialPair($this->discordId, $other);
        $now = time();
        tcgDb()->prepare(
            'INSERT INTO tcg_friends (user_lo, user_hi, requester_id, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$lo, $hi, $this->discordId, 'accepted', $now, $now]);

        $done = tcgMissionCheckFriendCount($this->discordId);
        $this->assertContains('ms_friend_1', array_column($done, 'id'));
        $this->assertNotContains('ms_friend_10', array_column($done, 'id'));
        $this->assertTrue(tcgMissionIsCompleted($this->discordId, 'ms_friend_1', ''));
        $this->assertFalse(tcgMissionIsCompleted($this->discordId, 'ms_friend_10', ''));

        $gemsBefore = tcgGetStarGems($this->discordId);
        $coinsBefore = tcgGetCoins($this->discordId);
        $claim = tcgMissionClaim($this->discordId, 'ms_friend_1');
        $this->assertSame('star_gems_and_coins', $claim['mission']['reward_type']);
        $this->assertSame(100, $claim['star_gems_gained']);
        $this->assertSame(100, $claim['coins_gained']);
        $this->assertSame($gemsBefore + 100, tcgGetStarGems($this->discordId));
        $this->assertSame($coinsBefore + 100, tcgGetCoins($this->discordId));
    }
}
