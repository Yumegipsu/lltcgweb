<?php

declare(strict_types=1);

namespace LLTCG\Tests\Tournament;

use PHPUnit\Framework\TestCase;

/**
 * Classic double elim with first-round byes must not stall the losers bracket.
 * Reproduces the 5-player Live Search bracket: three byes, then losers seats left empty.
 */
final class TournamentClassicDeByeTest extends TestCase
{
    private string $tid = '';
    private string $host = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        putenv('TCG_TOURNAMENTS_ENABLED=1');
        require_once dirname(__DIR__, 2) . '/db.php';
        require_once dirname(__DIR__, 2) . '/tournament.php';
        tcgDbEnsureColumn(tcgDb(), 'tcg_tournament_matches', 'bracket_side', "TEXT NOT NULL DEFAULT 'winners'");
        tcgDbEnsureColumn(tcgDb(), 'tcg_tournament_matches', 'meta_json', "TEXT NOT NULL DEFAULT '{}'");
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
        if ($this->host !== '') {
            $db->prepare('DELETE FROM tcg_users WHERE discord_id = ?')->execute([$this->host]);
        }
    }

    private function ensureHost(string $suffix): void
    {
        $this->host = 'host_' . $suffix;
        $now = time();
        tcgDb()->prepare(
            'INSERT OR REPLACE INTO tcg_users (discord_id, username, avatar_url, starter_deck, created_at, updated_at)
             VALUES (?, ?, NULL, "muse", ?, ?)'
        )->execute([$this->host, $this->host, $now, $now]);
    }

    public function testFivePlayerByesAdvanceLoneLosersPlayer(): void
    {
        $suffix = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $this->tid = 'TB' . $suffix;
        $this->ensureHost($suffix);
        $now = time();
        $settings = tcgTournamentEncodeSettings([
            'format' => 'double_elim_bracket',
            'best_of' => 3,
            'bracket_size' => 8,
        ]);
        tcgDb()->prepare(
            'INSERT INTO tcg_tournaments
             (id, host_discord_id, title, status, game_mode, start_at, checkin_mins,
              min_players, max_players, entry_fee_coins, prize_pool_coins, settings_json, created_at, updated_at)
             VALUES (?, ?, "Bye DE", "running", "standard", ?, 10, 2, 16, 0, 0, ?, ?, ?)'
        )->execute([$this->tid, $this->host, $now, $settings, $now, $now]);

        $arc = 'arc_' . $suffix;
        $kyra = 'kyra_' . $suffix;
        $mere = 'mere_' . $suffix;
        $mizu = 'mizu_' . $suffix;
        $glow = 'glow_' . $suffix;

        $this->bye('winners', 1, 0, $arc);
        $this->bye('winners', 1, 1, $kyra);
        $this->bye('winners', 1, 2, $mere);
        $this->done('winners', 1, 3, $mizu, $glow, $glow);
        $this->done('winners', 2, 0, $arc, $kyra, $kyra);
        $this->done('winners', 2, 1, $mere, $glow, $mere);
        $this->done('winners', 3, 0, $kyra, $mere, $mere);
        $this->pending('losers', 1, 1, null, $mizu);
        $this->pending('losers', 2, 0, null, $arc);
        $this->pending('losers', 2, 1, null, $glow);
        $this->pending('losers', 4, 0, null, $kyra);
        $this->pending('grand_final', 1, 0, $mere, null);

        tcgTournamentAdvanceCompletedRounds($this->tid);

        $l1 = $this->slot('losers', 1, 1);
        $this->assertSame('done', (string)($l1['status'] ?? ''));
        $this->assertSame($mizu, (string)($l1['winner_discord_id'] ?? ''));
        $this->assertWalkoverSeat($l1, $mizu);

        $l2a = $this->slot('losers', 2, 0);
        $this->assertSame('done', (string)($l2a['status'] ?? ''));
        $this->assertSame($arc, (string)($l2a['winner_discord_id'] ?? ''));
        $this->assertWalkoverSeat($l2a, $arc);

        $l2b = $this->slot('losers', 2, 1);
        $this->assertContains((string)($l2b['status'] ?? ''), ['pending', 'ready', 'live']);
        $seats = [(string)($l2b['p1_discord_id'] ?? ''), (string)($l2b['p2_discord_id'] ?? '')];
        $this->assertContains($mizu, $seats);
        $this->assertContains($glow, $seats);

        $l3 = $this->slot('losers', 3, 0);
        $this->assertSame($arc, (string)($l3['p1_discord_id'] ?? ''));
        $this->assertSame('', (string)($l3['p2_discord_id'] ?? ''));

        $dead = $this->slot('losers', 1, 0);
        $this->assertSame('done', (string)($dead['status'] ?? ''));
        $this->assertSame('', (string)($dead['winner_discord_id'] ?? ''));
    }

    public function testFullFourPlayerBracketDoesNotWalkOverRealMatches(): void
    {
        $suffix = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $this->tid = 'TF' . $suffix;
        $this->ensureHost($suffix);
        $now = time();
        $settings = tcgTournamentEncodeSettings([
            'format' => 'double_elim_bracket',
            'best_of' => 1,
            'bracket_size' => 4,
        ]);
        tcgDb()->prepare(
            'INSERT INTO tcg_tournaments
             (id, host_discord_id, title, status, game_mode, start_at, checkin_mins,
              min_players, max_players, entry_fee_coins, prize_pool_coins, settings_json, created_at, updated_at)
             VALUES (?, ?, "Full DE", "running", "standard", ?, 10, 2, 16, 0, 0, ?, ?, ?)'
        )->execute([$this->tid, $this->host, $now, $settings, $now, $now]);

        $a = 'a_' . $suffix;
        $b = 'b_' . $suffix;
        $c = 'c_' . $suffix;
        $d = 'd_' . $suffix;
        $this->done('winners', 1, 0, $a, $b, $a);
        $this->pending('winners', 1, 1, $c, $d);

        tcgTournamentAdvanceCompletedRounds($this->tid);

        $l1 = $this->slot('losers', 1, 0);
        $this->assertNotSame('done', (string)($l1['status'] ?? ''));
        $this->assertSame($b, (string)($l1['p1_discord_id'] ?? ''));
        $this->assertSame('', (string)($l1['p2_discord_id'] ?? ''));
    }

    private function bye(string $side, int $round, int $slot, string $player): void
    {
        $this->insert($side, $round, $slot, $player, null, 'done', $player);
    }

    private function done(string $side, int $round, int $slot, string $p1, string $p2, string $winner): void
    {
        $this->insert($side, $round, $slot, $p1, $p2, 'done', $winner);
    }

    private function pending(string $side, int $round, int $slot, ?string $p1, ?string $p2): void
    {
        $this->insert($side, $round, $slot, $p1, $p2, 'pending', null);
    }

    private function insert(
        string $side,
        int $round,
        int $slot,
        ?string $p1,
        ?string $p2,
        string $status,
        ?string $winner
    ): void {
        $now = time();
        tcgDb()->prepare(
            'INSERT INTO tcg_tournament_matches
             (id, tournament_id, round, bracket_slot, bracket_side, p1_discord_id, p2_discord_id,
              status, winner_discord_id, meta_json, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            tcgTournamentMatchNewId(),
            $this->tid,
            $round,
            $slot,
            $side,
            $p1,
            $p2,
            $status,
            $winner,
            tcgTournamentEncodeMatchMeta(['best_of' => 3, 'p1_wins' => 0, 'p2_wins' => 0, 'games' => []]),
            $now,
            $now,
        ]);
    }

    /** @param array<string,mixed> $match */
    private function assertWalkoverSeat(array $match, string $player): void
    {
        $p1 = (string)($match['p1_discord_id'] ?? '');
        $p2 = (string)($match['p2_discord_id'] ?? '');
        $this->assertTrue($p1 === $player || $p2 === $player);
        $this->assertFalse($p1 === $player && $p2 === $player);
        $this->assertTrue($p1 === '' || $p2 === '');
    }

    /** @return array<string,mixed> */
    private function slot(string $side, int $round, int $slot): array
    {
        $m = tcgTournamentFindMatchSlot(tcgTournamentFetchMatches($this->tid), $side, $round, $slot);
        $this->assertIsArray($m, "$side R$round S$slot");
        return $m;
    }
}
