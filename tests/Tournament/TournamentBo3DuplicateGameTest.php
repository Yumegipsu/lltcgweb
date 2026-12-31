<?php

declare(strict_types=1);

namespace LLTCG\Tests\Tournament;

use PHPUnit\Framework\TestCase;

/** A finished Bo3 game must be scored once, even if the finish report is applied again. */
final class TournamentBo3DuplicateGameTest extends TestCase
{
    private string $tid = '';
    private string $p1 = '';
    private string $p2 = '';
    private string $mid = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/tournament_lib.php';
        require_once dirname(__DIR__, 2) . '/tournament_formats.php';
        require_once dirname(__DIR__, 2) . '/tournament_tick.php';
        $db = tcgDb();
        tcgDbEnsureTournamentSchema($db);

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $this->tid = 'TB' . $suffix;
        $this->p1 = 'bo3_p1_' . $suffix;
        $this->p2 = 'bo3_p2_' . $suffix;
        $this->mid = 'MB' . $suffix;
        $now = time();
        tcgEnsureUser($this->p1, ['username' => 'p1']);
        tcgEnsureUser($this->p2, ['username' => 'p2']);
        $db->prepare('INSERT INTO tcg_tournaments (id, host_discord_id, title, status, start_at, created_at, updated_at) VALUES (?, ?, "T", "running", ?, ?, ?)')
            ->execute([$this->tid, $this->p1, $now - 60, $now - 120, $now]);
        $meta = json_encode(['best_of' => 3, 'p1_wins' => 0, 'p2_wins' => 0, 'games' => []]);
        $db->prepare('INSERT INTO tcg_tournament_matches (id, tournament_id, round, bracket_slot, p1_discord_id, p2_discord_id, room_id, status, meta_json, created_at, updated_at)
            VALUES (?, ?, 1, 1, ?, ?, "ROOMG1", "live", ?, ?, ?)')
            ->execute([$this->mid, $this->tid, $this->p1, $this->p2, $meta, $now, $now]);
    }

    protected function tearDown(): void
    {
        if ($this->tid === '') {
            return;
        }
        $db = tcgDb();
        $db->prepare('DELETE FROM tcg_tournament_matches WHERE tournament_id = ?')->execute([$this->tid]);
        $db->prepare('DELETE FROM tcg_tournament_entrants WHERE tournament_id = ?')->execute([$this->tid]);
        $db->prepare('DELETE FROM tcg_tournaments WHERE id = ?')->execute([$this->tid]);
        foreach ([$this->p1, $this->p2] as $u) {
            $db->prepare('DELETE FROM tcg_users WHERE discord_id = ?')->execute([$u]);
        }
    }

    /** @return array<string,mixed> */
    private function matchRow(): array
    {
        $stmt = tcgDb()->prepare('SELECT status, room_id, winner_discord_id, meta_json FROM tcg_tournament_matches WHERE id = ?');
        $stmt->execute([$this->mid]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    public function testSecondReportOfTheSameBo3GameDoesNotEndTheSeries(): void
    {
        tcgTournamentRecordGameResult($this->mid, $this->p1, 'game', 'ROOMG1');
        $afterFirst = $this->matchRow();
        $this->assertSame('pending', $afterFirst['status']);
        $meta = tcgTournamentDecodeMatchMeta((string)$afterFirst['meta_json']);
        $this->assertSame(1, (int)$meta['p1_wins']);
        $this->assertCount(1, $meta['games']);

        // The VPS finish webhook can retry the same room after the series cleared room_id.
        tcgTournamentRecordGameResult($this->mid, $this->p1, 'game', 'ROOMG1');
        tcgTournamentRecordGameResult($this->mid, $this->p1, 'game');

        $afterRetry = $this->matchRow();
        $this->assertSame('pending', $afterRetry['status']);
        $this->assertNull($afterRetry['winner_discord_id']);
        $meta = tcgTournamentDecodeMatchMeta((string)$afterRetry['meta_json']);
        $this->assertSame(1, (int)$meta['p1_wins']);
        $this->assertSame(0, (int)$meta['p2_wins']);
        $this->assertCount(1, $meta['games']);
    }

    public function testStaleReportDoesNotScoreTheNextSeededGame(): void
    {
        tcgTournamentRecordGameResult($this->mid, $this->p1, 'game', 'ROOMG1');
        tcgDb()->prepare('UPDATE tcg_tournament_matches SET room_id = "ROOMG2", status = "live" WHERE id = ?')
            ->execute([$this->mid]);

        tcgTournamentRecordGameResult($this->mid, $this->p1, 'game', 'ROOMG1');

        $row = $this->matchRow();
        $this->assertSame('live', $row['status']);
        $this->assertSame('ROOMG2', $row['room_id']);
        $meta = tcgTournamentDecodeMatchMeta((string)$row['meta_json']);
        $this->assertSame(1, (int)$meta['p1_wins']);
        $this->assertCount(1, $meta['games']);

        tcgTournamentRecordGameResult($this->mid, $this->p2, 'game', 'ROOMG2');
        $row = $this->matchRow();
        $this->assertSame('pending', $row['status']);
        $meta = tcgTournamentDecodeMatchMeta((string)$row['meta_json']);
        $this->assertSame(1, (int)$meta['p1_wins']);
        $this->assertSame(1, (int)$meta['p2_wins']);
        $this->assertCount(2, $meta['games']);
    }
}
