<?php

declare(strict_types=1);

namespace LLTCG\Tests\Missions;

use PHPUnit\Framework\TestCase;

/** Tournament participation mission is credited from the bracket result and repaired when missions are viewed. */
final class TournamentMissionCreditTest extends TestCase
{
    private string $uid;
    private string $opp;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/missions.php';
        require_once dirname(__DIR__, 2) . '/tournament_lib.php';
        require_once dirname(__DIR__, 2) . '/tournament_formats.php';
        require_once dirname(__DIR__, 2) . '/tournament_tick.php';
        $db = tcgDb();
        tcgDbEnsureTournamentSchema($db);
        tcgDbEnsureColumn($db, 'tcg_tournament_entrants', 'elim_reason', "TEXT NOT NULL DEFAULT ''");
        $this->uid = 'test_tm_' . bin2hex(random_bytes(4));
        $this->opp = 'test_tm_opp_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->uid, ['username' => 'liro test']);
        tcgEnsureUser($this->opp, ['username' => 'opp']);
    }

    private function seedPlayedGame(string $reason = 'game', string $entrantStatus = 'eliminated', string $elim = '', ?string $p2 = null, string $room = '59B1BF'): string
    {
        $db = tcgDb();
        $tid = 'TM' . strtoupper(bin2hex(random_bytes(3)));
        $now = time();
        $db->prepare('INSERT INTO tcg_tournaments (id, host_discord_id, title, status, start_at, created_at, updated_at) VALUES (?, ?, "T", "finished", ?, ?, ?)')
            ->execute([$tid, $this->uid, $now - 3600, $now - 7200, $now]);
        $db->prepare('INSERT INTO tcg_tournament_entrants (tournament_id, discord_id, status, deck_snapshot, registered_at, elim_reason) VALUES (?, ?, ?, "{}", ?, ?)')
            ->execute([$tid, $this->uid, $entrantStatus, $now - 7000, $elim]);
        $p2 ??= $this->opp;
        $meta = json_encode([
            'best_of' => 1,
            'games' => [[
                'room_id' => $room,
                'winner_discord_id' => $this->opp,
                'reason' => $reason,
                'at' => $now - 3000,
            ]],
        ]);
        $db->prepare('INSERT INTO tcg_tournament_matches (id, tournament_id, round, bracket_slot, p1_discord_id, p2_discord_id, room_id, status, winner_discord_id, meta_json, created_at, updated_at)
            VALUES (?, ?, 1, 1, ?, ?, ?, "done", ?, ?, ?, ?)')
            ->execute(['M' . $tid, $tid, $this->opp, $p2 === '' ? null : $this->uid, $room, $this->opp, $meta, $now, $now]);
        return $tid;
    }

    public function testViewingMissionsCreditsTournamentPlayedAfterMonthlyBackfillAlreadyRan(): void
    {
        tcgMissionBackfillPeriodHistory($this->uid);
        $this->assertFalse(tcgMissionIsCompleted($this->uid, 'monthly_tournament', tcgMissionMonthKey()));

        $this->seedPlayedGame();
        tcgMissionCheckPeriodic($this->uid);

        $this->assertTrue(tcgMissionIsCompleted($this->uid, 'monthly_tournament', tcgMissionMonthKey()));
    }

    public function testRecordedTournamentGameCreditsBothPlayers(): void
    {
        $db = tcgDb();
        $tid = 'TR' . strtoupper(bin2hex(random_bytes(3)));
        $now = time();
        $db->prepare('INSERT INTO tcg_tournaments (id, host_discord_id, title, status, start_at, created_at, updated_at) VALUES (?, ?, "T", "running", ?, ?, ?)')
            ->execute([$tid, $this->uid, $now - 600, $now - 1200, $now]);
        foreach ([$this->uid, $this->opp] as $id) {
            $db->prepare('INSERT INTO tcg_tournament_entrants (tournament_id, discord_id, status, deck_snapshot, registered_at) VALUES (?, ?, "playing", "{}", ?)')
                ->execute([$tid, $id, $now - 1000]);
        }
        $mid = 'MR' . $tid;
        $db->prepare('INSERT INTO tcg_tournament_matches (id, tournament_id, round, bracket_slot, p1_discord_id, p2_discord_id, room_id, status, meta_json, created_at, updated_at)
            VALUES (?, ?, 1, 1, ?, ?, "LROOM1", "live", "{}", ?, ?)')
            ->execute([$mid, $tid, $this->opp, $this->uid, $now, $now]);

        tcgTournamentRecordGameResult($mid, $this->opp, 'game');

        $this->assertTrue(tcgMissionIsCompleted($this->uid, 'monthly_tournament', tcgMissionMonthKey()));
        $this->assertTrue(tcgMissionIsCompleted($this->opp, 'monthly_tournament', tcgMissionMonthKey()));
        // A tournament game also counts as the day's ranked match, for the loser too.
        $this->assertTrue(tcgMissionIsCompleted($this->uid, 'daily_ranked_match', tcgTodayJst()));
        $this->assertTrue(tcgMissionIsCompleted($this->opp, 'daily_ranked_match', tcgTodayJst()));
    }

    public function testFinishedTournamentMatchCreditsTheDailyRankedMissionButNotRankedCounters(): void
    {
        $ids = array_column(tcgMissionOnGameFinished([
            'room_id' => 'TRN' . bin2hex(random_bytes(3)),
            'status' => 'finished',
            'mode' => 'tournament',
            'winner' => 'p1',
            'players' => [
                'p1' => ['id' => 'p1', 'name' => 'A', 'discord_id' => $this->uid],
                'p2' => ['id' => 'p2', 'name' => 'B', 'discord_id' => $this->opp],
            ],
        ]), 'id');
        $this->assertContains('daily_ranked_match', $ids);
        $this->assertTrue(tcgMissionIsCompleted($this->opp, 'daily_ranked_match', tcgTodayJst()));
        $this->assertSame(0, tcgMissionCounterGet($this->uid, 'ranked', tcgMissionWeekKey()));
    }

    public function testByeAndNoShowDoNotCount(): void
    {
        $this->seedPlayedGame('game', 'eliminated', '', '', '');
        $this->assertFalse(tcgMissionUserPlayedTournamentThisMonth($this->uid));

        $other = 'test_tm_ns_' . bin2hex(random_bytes(3));
        tcgEnsureUser($other, ['username' => 'ns']);
        $saved = $this->uid;
        $this->uid = $other;
        $this->seedPlayedGame('game', 'no_show');
        $this->uid = $saved;
        tcgMissionCheckPeriodic($other);
        $this->assertFalse(tcgMissionIsCompleted($other, 'monthly_tournament', tcgMissionMonthKey()));
    }
}
