<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use PHPUnit\Framework\TestCase;

/** Rule set 3 (January 2027 on): small losses at B, softer rematches, capped streak upsets, better A / S rank-ups. */
final class SeasonRulesV3Test extends TestCase
{
    private const SEASON = '2027-01';

    /** @var list<string> */
    private array $ids = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        $root = dirname(__DIR__, 2);
        require_once $root . '/season.php';
        require_once $root . '/matchmaking.php';
        require_once $root . '/gifts.php';
        $GLOBALS['TCG_SEASON_NOW'] = strtotime('2027-01-10 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCG_SEASON_NOW']);
        $db = tcgDb();
        foreach ($this->ids as $id) {
            foreach (['tcg_season_rankup', 'tcg_season_history', 'tcg_season_rank', 'tcg_rank', 'tcg_match_queue', 'tcg_users'] as $t) {
                $db->prepare("DELETE FROM $t WHERE discord_id = ?")->execute([$id]);
            }
            $db->prepare('DELETE FROM tcg_gifts WHERE id LIKE ?')->execute(['%' . $id . '%']);
            $db->prepare('DELETE FROM tcg_ranked_matches WHERE p1_id = ? OR p2_id = ?')->execute([$id, $id]);
        }
    }

    private function user(int $step, int $points = 50): string
    {
        $id = 'v3_' . bin2hex(random_bytes(4));
        tcgEnsureUser($id, ['username' => $id]);
        $this->ids[] = $id;
        tcgSeasonEnsureSchema(tcgDb());
        tcgDb()->prepare('INSERT OR REPLACE INTO tcg_season_rank
            (discord_id, game_mode, season_id, step, points, peak_step, wins, losses, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?)')
            ->execute([$id, TCG_GAME_MODE_STANDARD, self::SEASON, $step, $points, $step, tcgSeasonNow()]);
        return $id;
    }

    private function won(string $winner, string $loser, int $secondsAgo): void
    {
        tcgDb()->prepare('INSERT INTO tcg_ranked_matches
            (match_id, room_id, p1_id, p2_id, p1_token, p2_token, status, created_at, game_mode, winner_pid)
            VALUES (?, ?, ?, ?, \'t1\', \'t2\', \'done\', ?, ?, \'p1\')')
            ->execute(['V3' . bin2hex(random_bytes(5)), 'ROOMV3', $winner, $loser, tcgSeasonNow() - $secondsAgo, TCG_GAME_MODE_STANDARD]);
    }

    /** @return array<string,int> gift reward type => amount */
    private function gift(string $uid, string $suffix): array
    {
        foreach (tcgGiftsForUser($uid) as $g) {
            if (str_ends_with((string)$g['id'], $suffix)) {
                return array_column($g['rewards'], 'amount', 'type');
            }
        }
        return [];
    }

    public function testBLosesALittleAndNeverFallsToC(): void
    {
        $this->assertSame(['step' => 1, 'points' => 40], tcgSeasonMovePoints(1, 40, 32, false, 3), 'C is still protected');
        $this->assertSame([2, 4], [tcgSeasonLossDelta(16, 2, 3), tcgSeasonLossDelta(16, 3, 3)]);
        $this->assertSame(['step' => 2, 'points' => 0], tcgSeasonMovePoints(2, 1, 5, false, 3), 'B Green is the floor');
        $this->assertSame(['step' => 2, 'points' => 97], tcgSeasonMovePoints(3, 1, 4, false, 3));
        $this->assertSame(['step' => 3, 'points' => 98], tcgSeasonMovePoints(4, 3, 5, false, 3), 'A can fall to B');
        $this->assertSame(tcgSeasonLossDelta(16, 6, 2), tcgSeasonLossDelta(16, 6, 3), 'A and S losses are unchanged');
        $rates = tcgSeasonRatesPayload(self::SEASON);
        $this->assertSame([3, 2, 2], [$rates['rules_version'], $rates['floor_step'], $rates['protect_below']]);
        $this->assertSame(['percents' => [100, 100, 75, 50], 'daily_full_wins' => 6], $rates['rematch']);
        $this->assertNull(tcgSeasonRatesPayload('2026-12')['rematch']);
    }

    public function testRematchesPayFullTwiceThenSeventyFiveThenHalf(): void
    {
        foreach ([0 => [1.0, 20], 1 => [1.0, 20], 2 => [0.75, 15], 3 => [0.5, 10], 5 => [0.5, 10]] as $prior => [$scale, $points]) {
            $a = $this->user(4, 0);
            $b = $this->user(4, 90);
            for ($i = 1; $i <= $prior; $i++) {
                $this->won($a, $b, $i * 600);
            }
            $change = tcgSeasonApplyResult($a, $b, false, TCG_GAME_MODE_STANDARD);
            $this->assertEquals($scale, $change[$a]['rematch_scale'], "after $prior wins in a row");
            $this->assertSame($points, $change[$a]['delta'], "after $prior wins in a row");
        }
    }

    public function testManyWinsInADayOverOneOpponentPayHalfEvenWithOthersInBetween(): void
    {
        foreach ([5 => 1.0, 6 => 0.5] as $wins => $scale) {
            $a = $this->user(4, 0);
            $b = $this->user(4, 90);
            $c = $this->user(4, 90);
            for ($i = 1; $i <= $wins; $i++) {
                $this->won($a, $b, 1000 + $i * 600);
            }
            $this->won($c, $a, 100); // breaks the back-to-back run
            $change = tcgSeasonApplyResult($a, $b, false, TCG_GAME_MODE_STANDARD);
            $this->assertEquals($scale, $change[$a]['rematch_scale'], "$wins wins today");
        }
    }

    public function testUpsetAfterAStreakCostsNoMoreThanOneAndAHalfWins(): void
    {
        $fresh = tcgSeasonApplyResult($this->user(0), $top = $this->user(6, 50), false, TCG_GAME_MODE_STANDARD);
        $this->assertSame(19, $fresh[$top]['delta'], 'no streak: the normal upset loss');

        $low = $this->user(0);
        $high = $this->user(6, 50);
        foreach ([600, 1200, 1800] as $ago) {
            $this->won($high, $low, $ago);
        }
        $change = tcgSeasonApplyResult($low, $high, false, TCG_GAME_MODE_STANDARD);
        $this->assertSame(8, $change[$high]['delta'], 'the next win would have paid 5, so the loss is capped at 7.5, rounded up');
        $this->assertSame(40, $change[$low]['delta'], 'the winner still gets everything');
    }

    public function testRankUpRewardsAreRaisedFromAGreenAndOldSeasonsAreNot(): void
    {
        $id = $this->user(0);
        tcgSeasonGrantRankUp($id, TCG_GAME_MODE_STANDARD, self::SEASON, 4, true);
        $this->assertSame(['coins' => 750, 'star_gems' => 300, 'scouting_ticket' => 5, 'pr_pack' => 3], $this->gift($id, '-s4'));
        $this->assertSame([], $this->gift($id, '-topup'));
        tcgSeasonGrantRankUp($id, TCG_GAME_MODE_STANDARD, self::SEASON, 4, true);
        $this->assertSame([], $this->gift($id, '-topup'), 'the full reward needs no top-up');
        $this->assertSame(TCG_SEASON_RANKUP_REWARDS[4], tcgSeasonRankUpReward(4, 2));
        $this->assertSame(TCG_SEASON_RANKUP_REWARDS[3], tcgSeasonRankUpReward(3, 3), 'ranks below A keep their rewards');
        $this->assertNull(tcgSeasonRankUpReward(4, 1));
    }

    public function testPlayersWhoGotTheOldJanuaryGiftAreOfferedTheDifferenceOnce(): void
    {
        $id = $this->user(4);
        tcgDb()->prepare('INSERT INTO tcg_season_rankup (discord_id, game_mode, season_id, step, granted_at, notified) VALUES (?, ?, ?, 4, ?, 1)')
            ->execute([$id, TCG_GAME_MODE_STANDARD, self::SEASON, tcgSeasonNow()]);
        tcgSeasonOfferRewardGift($id, 'season-rankup-' . self::SEASON . '-standard-' . $id . '-s4', 'old', 'old',
            tcgSeasonRewardToGiftItems(TCG_SEASON_RANKUP_REWARDS[4]));
        tcgSeasonSettle($id, TCG_GAME_MODE_STANDARD);
        tcgSeasonSettle($id, TCG_GAME_MODE_STANDARD);
        $this->assertSame(['coins' => 250, 'star_gems' => 150, 'pr_pack' => 3], $this->gift($id, '-s4-topup'));
        $topups = array_filter(tcgGiftsForUser($id), static fn($g) => str_ends_with((string)$g['id'], '-topup'));
        $this->assertCount(1, $topups);
    }
}
