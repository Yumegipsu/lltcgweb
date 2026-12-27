<?php

declare(strict_types=1);

namespace LLTCG\Tests\Missions;

use PHPUnit\Framework\TestCase;

/**
 * Season 3 feedback: the form is open for the last week of the season, up to its end on Jan 1 UTC, and
 * sending it completes a Season 3 SR+ Ticket milestone, also for players who sent it before the milestone existed.
 */
final class SeasonThreeFeedbackTest extends TestCase
{
    private const ID = 'ms_season_feedback_2026_12';
    private string $uid;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/missions.php';
        require_once dirname(__DIR__, 2) . '/season_stats.php';
        require_once dirname(__DIR__, 2) . '/sleeve_shop.php';
        unset($GLOBALS['TCG_SEASON_NOW']);
        $this->uid = 'test_s3fb_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->uid, ['username' => 'S3 Test']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCG_SEASON_NOW']);
        if (extension_loaded('pdo_sqlite')) {
            $db = tcgDb();
            $db->prepare('DELETE FROM tcg_season_feedback WHERE discord_id = ?')->execute([$this->uid]);
            $db->prepare('DELETE FROM tcg_season_rank WHERE discord_id = ?')->execute([$this->uid]);
            $db->prepare('DELETE FROM tcg_users WHERE discord_id = ?')->execute([$this->uid]);
        }
    }

    private function at(string $utc): void
    {
        $GLOBALS['TCG_SEASON_NOW'] = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private function playedRanked(string $seasonId): void
    {
        $db = tcgDb();
        tcgSeasonEnsureSchema($db);
        $db->prepare('INSERT OR REPLACE INTO tcg_season_rank (discord_id, game_mode, season_id, step, points, peak_step, wins, losses, updated_at)
            VALUES (?, ?, ?, 0, 0, 0, 1, 0, ?)')->execute([$this->uid, 'standard', $seasonId, time()]);
    }

    /** @return array<string,mixed>|null */
    private function entry(string $id): ?array
    {
        foreach (tcgMissionListForUser($this->uid) as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }
        return null;
    }

    public function testFormIsOpenUntilTheSeasonEnds(): void
    {
        $this->playedRanked('2026-12');
        $this->at('2026-12-24 23:59:59');
        $this->assertFalse(tcgSeasonFeedbackWindow($this->uid)['open']);
        foreach (['2026-12-25 00:00:00', '2026-12-31 23:59:59'] as $when) {
            $this->at($when);
            $win = tcgSeasonFeedbackWindow($this->uid);
            $this->assertTrue($win['open'] && $win['eligible'], $when);
            $this->assertSame(self::ID, $win['milestone']);
            $this->assertSame(gmmktime(0, 0, 0, 1, 1, 2027), $win['closes_at']);
        }
        $this->at('2027-01-01 00:00:00');
        $this->assertNull(tcgMissionDefById(self::ID), 'gone once the season is over');
    }

    public function testSendingGivesOneTicketOnce(): void
    {
        $this->at('2026-12-28 12:00:00');
        $this->playedRanked('2026-12');
        $this->assertNull(tcgMissionDefById('ms_season_feedback_2026_11'), 'the Season 2 milestone stays gone');
        $list = array_values(array_filter(tcgMissionListForUser($this->uid), fn($m) => $m['type'] === 'milestone'));
        $this->assertSame([self::ID, 'active'], [$list[0]['id'], $list[0]['status']]);
        $this->assertSame(self::ID, tcgSeasonFeedbackSave($this->uid, 'season three thoughts')['mission_completions'][0]['id'] ?? null);
        $this->assertSame([], tcgSeasonFeedbackSave($this->uid, 'edited')['mission_completions']);
        $before = tcgGetScoutingTierTickets($this->uid, 'sr');
        tcgMissionClaim($this->uid, self::ID);
        $this->assertSame($before + 1, tcgGetScoutingTierTickets($this->uid, 'sr'));
    }

    public function testEarlySubmittersAreCreditedRetroactively(): void
    {
        $this->at('2026-12-28 12:00:00');
        $db = tcgDb();
        tcgSeasonStatsEnsureSchema($db);
        $db->prepare('INSERT INTO tcg_season_feedback (season_id, discord_id, username, body, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 1)')
            ->execute(['2026-12', $this->uid, 'x', 'sent before the milestone existed']);
        $this->assertSame('completed', $this->entry(self::ID)['status']);
    }
}
