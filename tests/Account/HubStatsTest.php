<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use PHPUnit\Framework\TestCase;

/**
 * Main-menu counters: players online (anonymous heartbeats) and players in / searching for Ranked.
 */
final class HubStatsTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/hub_stats.php';
        require_once dirname(__DIR__, 2) . '/match_bridge.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            foreach ([$f, $f . '.lock', $f . '-journal'] as $x) {
                if (is_file($x)) {
                    @unlink($x);
                }
            }
        }
        if (function_exists('tcgNoteOverflowProbeSuccess')) {
            \tcgNoteOverflowProbeSuccess();
        }
        unset($_SERVER['REMOTE_ADDR']);
    }

    private function tmpFile(string $suffix): string
    {
        $f = sys_get_temp_dir() . '/hubstats_' . bin2hex(random_bytes(4)) . $suffix;
        $this->tmp[] = $f;
        return $f;
    }

    private function presence(): \PDO
    {
        return \tcgHubPresenceOpen($this->tmpFile('.sqlite'));
    }

    public function testOnlineCountsDistinctClientsOnceAndExpiresQuietOnes(): void
    {
        $db = $this->presence();
        $now = 1_800_000_000;
        \tcgHubPresenceTouch($db, 'client-aaaaaaaa', 'ip1', $now);
        \tcgHubPresenceTouch($db, 'client-bbbbbbbb', 'ip2', $now);
        \tcgHubPresenceTouch($db, 'client-aaaaaaaa', 'ip1', $now + 30); // same browser again
        $this->assertSame(2, \tcgHubPresenceCount($db, $now + 30));

        // A client that stops pinging drops out after the window; one that keeps pinging stays.
        \tcgHubPresenceTouch($db, 'client-bbbbbbbb', 'ip2', $now + 100);
        $this->assertSame(1, \tcgHubPresenceCount($db, $now + TCG_HUB_ONLINE_WINDOW_SEC + 40), 'aaaa expired, bbbb still online');
        $this->assertSame(0, \tcgHubPresenceCount($db, $now + 1000));
    }

    public function testOneAddressCannotInflateTheCountPastTheCap(): void
    {
        $db = $this->presence();
        $now = 1_800_000_000;
        for ($i = 0; $i < TCG_HUB_ONLINE_PER_IP_CAP + 40; $i++) {
            \tcgHubPresenceTouch($db, sprintf('spam-client-%04d', $i), 'same-ip', $now);
        }
        \tcgHubPresenceTouch($db, 'genuine-player-1', 'other-ip', $now);
        $this->assertSame(TCG_HUB_ONLINE_PER_IP_CAP + 1, \tcgHubPresenceCount($db, $now));
    }

    public function testOnlineIsNeverLowerThanThePlayersInRanked(): void
    {
        $this->assertSame(2, \tcgHubOnlineTotal(1, 2));
        $this->assertSame(7, \tcgHubOnlineTotal(7, 2));
        $this->assertSame(7, \tcgHubOnlineTotal(7, null));
        $this->assertNull(\tcgHubOnlineTotal(null, 2), 'unknown stays hidden');
    }

    public function testAHeartbeatFromAnotherScreenCountsAsOnline(): void
    {
        require_once dirname(__DIR__, 2) . '/db.php';
        $cid = 'test-' . bin2hex(random_bytes(8));
        $this->assertSame(['success' => true], \tcgApiHubStats(['client_id' => $cid, 'beat' => '1']));
        $st = \tcgHubPresenceOpen()->prepare('SELECT COUNT(*) FROM online_presence WHERE client_id = ?');
        $st->execute([$cid]);
        $this->assertSame(1, (int)$st->fetchColumn());
        \tcgHubPresenceOpen()->prepare('DELETE FROM online_presence WHERE client_id = ?')->execute([$cid]);
    }

    public function testClientIdMustLookLikeABrowserGeneratedId(): void
    {
        $this->assertSame('abcd1234-EFGH_56', \tcgHubPresenceValidClientId('  abcd1234-EFGH_56 '));
        foreach (['', 'short', str_repeat('a', 65), 'has space in it', "semi;colon'; DROP", 123, null, ['x']] as $bad) {
            $this->assertSame('', \tcgHubPresenceValidClientId($bad), json_encode($bad));
        }
    }

    public function testIpHashIsStableButNotTheRawAddress(): void
    {
        $h = \tcgHubPresenceIpHash('203.0.113.9');
        $this->assertSame($h, \tcgHubPresenceIpHash('203.0.113.9'));
        $this->assertNotSame($h, \tcgHubPresenceIpHash('203.0.113.10'));
        $this->assertStringNotContainsString('203', $h);
        $this->assertSame(16, strlen($h));
    }

    public function testRankedLivePlayersCountSeatsThatArePolling(): void
    {
        $matches = [
            ['game_mode' => 'standard', 'live_players' => 2],
            ['game_mode' => 'starters', 'live_players' => 1], // one seat disconnected
            ['game_mode' => 'randomized'],                      // older host: assume 1v1
            'junk',
            ['game_mode' => 'standard', 'live_players' => 9],   // clamped to a 1v1 room
        ];
        $this->assertSame(2 + 1 + 2 + 2, \tcgRankedLivePlayersFromMatches($matches, null));
        $this->assertSame(4, \tcgRankedLivePlayersFromMatches($matches, 'standard'));
        $this->assertSame(1, \tcgRankedLivePlayersFromMatches($matches, 'starters'));
        $this->assertSame(0, \tcgRankedLivePlayersFromMatches([], null));
    }

    public function testRankedLiveIsCachedAndOnlyOneFetchHitsTheMatchHost(): void
    {
        $cache = $this->tmpFile('.json');
        $playingCalls = 0;
        $searchCalls = 0;
        $playing = function () use (&$playingCalls): ?int { $playingCalls++; return 6; };
        $search = function () use (&$searchCalls): int { $searchCalls++; return 2; };

        $first = \tcgHubRankedLive($cache, $playing, $search);
        $this->assertSame(['playing' => 6, 'searching' => 2], $first);
        $second = \tcgHubRankedLive($cache, $playing, $search);
        $this->assertSame($first, $second);
        $this->assertSame(1, $playingCalls, 'second hub load is served from cache');
        $this->assertSame(1, $searchCalls);

        // Once the cache is older than the TTL it refreshes.
        touch($cache, time() - TCG_HUB_RANKED_CACHE_SEC - 5);
        \tcgHubRankedLive($cache, static fn() => 8, static fn() => 0);
        $this->assertSame(['playing' => 8, 'searching' => 0], \tcgHubRankedLive($cache, $playing, $search));
        $this->assertSame(1, $playingCalls);
    }

    public function testRankedLiveKeepsTheLastKnownNumberWhenTheMatchHostIsDown(): void
    {
        $cache = $this->tmpFile('.json');
        \tcgHubRankedLive($cache, static fn() => 4, static fn() => 1);
        touch($cache, time() - TCG_HUB_RANKED_CACHE_SEC - 5);
        $down = \tcgHubRankedLive($cache, static fn() => null, static fn() => 3);
        $this->assertSame(['playing' => 4, 'searching' => 3], $down, 'stale playing beats a wrong 0');

        // No history at all: unknown, so the badge hides the number rather than claiming 0 playing.
        $fresh = \tcgHubRankedLive($this->tmpFile('.json'), static fn() => null, static fn() => 0);
        $this->assertNull($fresh['playing']);

        // A throwing fetch is the same as unreachable.
        $boom = \tcgHubRankedLive($this->tmpFile('.json'), static function (): ?int { throw new \RuntimeException('x'); }, static fn() => 0);
        $this->assertNull($boom['playing']);
    }

    public function testApiCountsTheCallerAndNeverCallsTheMatchHostWhenItIsCoolingDown(): void
    {
        require_once dirname(__DIR__, 2) . '/db.php';
        \tcgNoteOverflowProbeFailure(); // match host "unreachable": no network in tests
        @unlink(\tcgHubRankedCacheFile());
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 200);
        $cid = 'test-' . bin2hex(random_bytes(8));

        $res = \tcgApiHubStats(['client_id' => $cid]);
        $this->assertTrue($res['success']);
        $this->assertGreaterThanOrEqual(1, $res['online']);
        $this->assertArrayHasKey('playing', $res['ranked']);
        $this->assertArrayHasKey('searching', $res['ranked']);
        $this->assertIsInt($res['ranked']['searching']);

        // A read without a client id (or with a junk one) does not add a player.
        $before = $res['online'];
        $this->assertSame($before, \tcgApiHubStats([])['online']);
        $this->assertSame($before, \tcgApiHubStats(['client_id' => 'no'])['online']);
        // Heartbeating again with the same id does not either.
        $this->assertSame($before, \tcgApiHubStats(['client_id' => $cid])['online']);

        // Clean up this test's row so repeated runs do not grow the file.
        \tcgHubPresenceOpen()->prepare('DELETE FROM online_presence WHERE client_id = ?')->execute([$cid]);
        @unlink(\tcgHubRankedCacheFile());
    }
}
