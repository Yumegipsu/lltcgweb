<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour rooms pay nothing per match: no Coins, no mission credit, no Event Points and no play
 * stats, for a signed-in player, however the room ends. An ordinary CPU room finished the same way by
 * the same account does pay, which shows the checks here can see a reward when there is one.
 */
final class TourNoMatchRewardsTest extends TestCase
{
    use TourTestKit;

    private string $uid = '';
    private string $eventId = '';

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
        $root = dirname(__DIR__, 2);
        require_once $root . '/events.php';
        require_once $root . '/play_stats.php';
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        $this->tourFreshIp();
        $this->tourSignedOut();
        [$this->uid] = $this->tourLogin(1);
        \tcgEnsureUser($this->uid, ['username' => 'Tour Tester']);
        \tcgEventsEnsureSchema();
        \tcgPlayStatsEnsureSchema();
        // An event is running, so an ordinary CPU win would pay Event Points.
        $db = \tcgDb();
        $db->exec("UPDATE tcg_events SET status = 'ended' WHERE status = 'active'");
        $this->eventId = strtoupper(bin2hex(random_bytes(4)));
        $now = time();
        $db->prepare(
            'INSERT INTO tcg_events (id, name, banner_url, starts_at, ends_at, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->eventId, 'Tour Test Event', '', $now - 60, $now + 3600, 'active', $now, $now]);
    }

    protected function tearDown(): void
    {
        if ($this->eventId !== '') {
            \tcgDb()->prepare("UPDATE tcg_events SET status = 'ended' WHERE id = ?")->execute([$this->eventId]);
        }
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    /** Everything a finished match could have written for this account. */
    private function ledger(): array
    {
        $db = \tcgDb();
        $one = static function (string $sql, array $args) use ($db): int {
            $stmt = $db->prepare($sql);
            $stmt->execute($args);
            return intval($stmt->fetchColumn());
        };
        $u = [$this->uid];
        return [
            'coins' => \tcgGetCoins($this->uid),
            'coin_grants' => $one('SELECT COUNT(*) FROM tcg_coin_grants WHERE discord_id = ?', $u),
            'coin_grant_sum' => $one('SELECT COALESCE(SUM(amount), 0) FROM tcg_coin_grants WHERE discord_id = ?', $u),
            'mission_progress' => $one('SELECT COUNT(*) FROM tcg_mission_progress WHERE discord_id = ?', $u),
            'mission_counters' => $one('SELECT COALESCE(SUM(count), 0) FROM tcg_mission_counters WHERE discord_id = ?', $u),
            'mission_events' => $one('SELECT COUNT(*) FROM tcg_mission_events WHERE discord_id = ?', $u),
            'event_point_grants' => $one('SELECT COUNT(*) FROM tcg_event_point_grants WHERE discord_id = ?', $u),
            'event_points' => $one('SELECT COALESCE(SUM(points), 0) FROM tcg_event_points WHERE discord_id = ?', $u),
            'play_stats' => $one('SELECT COALESCE(SUM(count), 0) FROM tcg_play_stats WHERE discord_id = ?', $u),
            'play_stat_rows' => $one('SELECT COUNT(*) FROM tcg_play_stats WHERE discord_id = ?', $u),
            'play_stat_matches' => $one('SELECT COUNT(*) FROM tcg_play_stat_match_applied', []),
        ];
    }

    private function assertNothingForRoom(string $roomId, string $label): void
    {
        $db = \tcgDb();
        foreach (['tcg_coin_grants', 'tcg_event_point_grants', 'tcg_play_stat_match_applied'] as $table) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM $table WHERE room_id = ?");
            $stmt->execute([$roomId]);
            $this->assertSame(0, intval($stmt->fetchColumn()), "$label: no $table row for the room");
        }
        $room = \loadGame($roomId);
        $this->assertSame('finished', $room['status'], $label);
        $this->assertTrue($room['_missions_applied'], $label);
        foreach (['_coin_grants', '_event_point_grants', '_hostinger_mission_completions'] as $key) {
            $this->assertArrayNotHasKey($key, $room, "$label $key");
        }
        $this->assertSame(0, \tcgCoinsForFinishedMatch($room, 'p1'), $label);
        $this->assertSame([], \tcgCoinsOnGameFinished($room), $label);
        $this->assertSame(0, \tcgEventPointsForFinishedMatch($room, 'p1'), $label);
        $this->assertNull(\tcgPlayStatsSeatIsTrackable($room, 'p1'), $label);
        $this->assertTrue(\tcgMatchIsTutorial($room), $label);
    }

    /** Item 28. */
    public function testTourRoomsPayNothingPerMatch(): void
    {
        $before = $this->ledger();

        // Five matches in a row, the third an Encore.
        $layers = [self::tourLayer(['sprint']), self::tourLayer(['sprint']), self::tourLayer(['encore']), self::tourLayer(['sprint']), self::tourLayer(['boss'])];
        [$cred] = $this->tourNewOnMap(['deck' => 'muse', 'name' => 'Aki'], $layers);
        $this->assertTrue(\apiTourState($cred + $this->tourActionExtra)['run']['signed_in'], 'the run is bound to the account');
        $this->assertSame($this->uid, $this->tourRun($cred)['uid']);

        // A natural win (third Success Live, end_reason "game"): the case an ordinary room pays for.
        // It ends inside the player's own action, in the finish branch that pays an ordinary room.
        $start = $this->tourStart($cred);
        $end = $this->tourFinishByJudgePick($start);
        $this->assertSame(['p1', 'game'], [$end['winner'], $end['end_reason']]);
        $this->assertSame($this->uid, $end['players']['p1']['discord_id'] ?? null, 'the finish branch knew who was playing');
        $this->assertSame('draft', $this->tourRun($cred)['stage']);
        $this->assertSame($before, $this->ledger(), 'after a natural win');
        $this->assertNothingForRoom($start['room_id'], 'win');
        foreach (['coin_grant', 'event_point_grant', 'mission_completions'] as $key) {
            $this->assertArrayNotHasKey($key, $this->tourLastOut);
        }

        // A natural loss (it ends in the judge step that runs at the start of the next request).
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $start = $this->tourStart($cred);
        $this->tourFinish($start, 'p2');
        $this->assertSame($before, $this->ledger(), 'after a natural loss');
        $this->assertNothingForRoom($start['room_id'], 'loss');
        // The lost stop could be played again for Tour Medals: move on instead.
        \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 1] + $this->tourActionExtra);

        // The Encore: a Member is played and a Live is cleared, by the signed-in player.
        $this->assertSame([2, 'encore'], [$this->tourWalk($cred)['stop'], $this->tourRun($cred)['plan']['stops'][2]['kind']]);
        $start = $this->tourPlayStop($cred, true);
        $this->assertSame($before, $this->ledger(), 'after the Encore');
        $this->assertNothingForRoom($start['room_id'], 'encore');

        // A resign.
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $start = $this->tourStart($cred);
        $this->tourAct($start, 'p1', 'mulligan', ['card_ids' => []]);
        $out = $this->tourAct($start, 'p1', 'resign');
        $this->assertSame('resign', $out['end_reason'] ?? null);
        foreach (['coin_grant', 'event_point_grant', 'mission_completions'] as $key) {
            $this->assertArrayNotHasKey($key, $out);
        }
        $this->assertSame($before, $this->ledger(), 'after a resign');
        $this->assertNothingForRoom($start['room_id'], 'resign');

        // The run itself is still going (two wins, two losses, the last stop on offer again): nothing has been paid yet.
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 3, 1, 20, 'none'], [$run['status'], $run['stop'], $run['stamina'], $run['coins']['earned'], $run['coins']['state']]);
        $this->assertSame(60, $run['wallet']['earned'], 'Tour Medals are counted in the run, not paid per match');
        $stmt = \tcgDb()->prepare("SELECT COUNT(*) FROM tcg_coin_grants WHERE room_id LIKE 'TOUR%' AND discord_id = ?");
        $stmt->execute([$this->uid]);
        $this->assertSame(0, intval($stmt->fetchColumn()));
    }

    /** The same finish in an ordinary CPU room, by the same account, does pay. */
    public function testOrdinaryCpuRoomStillPays(): void
    {
        $before = $this->ledger();
        $created = \createRoom(['name' => 'Plain Player', 'deck' => 'muse'] + $this->tourActionExtra);
        \joinRoom(['room_id' => $created['room_id'], 'name' => 'Plain CPU', 'deck' => 'cpu', 'cpu_difficulty' => 'easy', 'first_player' => 'p1']);
        $room = \loadGame($created['room_id']);
        $this->assertArrayNotHasKey('tour', $room);
        $start = [
            'room_id' => $created['room_id'],
            'player_token' => $room['players']['p1']['token'],
            'cpu_token' => $room['players']['p2']['token'],
        ];
        $end = $this->tourFinishByJudgePick($start);
        $this->assertSame(['p1', 'game'], [$end['winner'], $end['end_reason']]);
        $this->assertArrayHasKey('coin_grant', $this->tourLastOut);

        $after = $this->ledger();
        $this->assertGreaterThan($before['coins'], $after['coins'], 'an ordinary CPU win pays Coins');
        $this->assertSame($before['coin_grants'] + 1, $after['coin_grants']);
        $this->assertGreaterThan($before['event_points'], $after['event_points'], 'and Event Points while an event runs');
        $stmt = \tcgDb()->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
        $stmt->execute([$created['room_id'], $this->uid]);
        $this->assertSame($after['coins'] - $before['coins'], intval($stmt->fetchColumn()));
    }
}
