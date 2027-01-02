<?php
/**
 * Hub live counters: players online and Ranked activity, shown on the main menu.
 *
 * Online: every client past the title page, on any screen and in any match, sends an anonymous heartbeat
 * (a random id kept in its browser, never linked to an account) about once a minute. "Online" is the
 * number of distinct ids seen in the last TCG_HUB_ONLINE_WINDOW_SEC seconds, and never less than the
 * number of players in ranked matches. Rows live in their own small SQLite file, not tcg.db, so
 * heartbeat writes can never wait on (or block) ranked, missions or tournament writes.
 *
 * Ranked: `playing` is players in live ranked rooms on the match host (one VPS call for all modes),
 * `searching` is the local ranked queue. Both are cached for a few seconds and recomputed by a single
 * request at a time, so a busy hub never stampedes the small match host.
 */
require_once __DIR__ . '/config/paths.php';
require_once __DIR__ . '/config/rate_limit.php';

const TCG_HUB_ONLINE_WINDOW_SEC = 150;
const TCG_HUB_ONLINE_PER_IP_CAP = 200;
const TCG_HUB_RANKED_CACHE_SEC = 20;
const TCG_HUB_RANKED_STALE_SEC = 600;

/** Default location of the presence store. */
function tcgHubPresenceFile(): string {
    return tcgPath('data') . 'online_presence.sqlite';
}

/** Open (and create) the presence store. Cached per file for the life of the request. */
function tcgHubPresenceOpen(?string $file = null): PDO {
    static $open = [];
    $file = $file ?? tcgHubPresenceFile();
    if (isset($open[$file])) {
        return $open[$file];
    }
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 1500');
    // Heartbeats are disposable: skip fsync, a crash just forgets the last minute of presence.
    $db->exec('PRAGMA synchronous = OFF');
    $db->exec('CREATE TABLE IF NOT EXISTS online_presence (
        client_id TEXT NOT NULL PRIMARY KEY,
        ip_hash TEXT NOT NULL,
        seen_at INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_online_presence_seen ON online_presence(seen_at)');
    return $open[$file] = $db;
}

/** A random id made by the browser: letters, digits, dash, underscore; 8-64 characters. */
function tcgHubPresenceValidClientId(mixed $id): string {
    $id = is_string($id) ? trim($id) : '';
    return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) ? $id : '';
}

/** One-way, salted tag for the caller's IP. Only used to cap how many "players" one address can add. */
function tcgHubPresenceIpHash(string $ip): string {
    static $salt = null;
    if ($salt === null) {
        $file = tcgPath('data') . 'online_presence.salt';
        $salt = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        if ($salt === '') {
            $salt = bin2hex(random_bytes(16));
            @file_put_contents($file, $salt, LOCK_EX);
        }
    }
    return substr(hash('sha256', $salt . '|' . $ip), 0, 16);
}

/** Record (or refresh) a heartbeat and drop rows nobody refreshed recently. */
function tcgHubPresenceTouch(PDO $db, string $clientId, string $ipHash, ?int $now = null): void {
    $now = $now ?? time();
    $db->prepare('INSERT INTO online_presence (client_id, ip_hash, seen_at) VALUES (?, ?, ?)
        ON CONFLICT(client_id) DO UPDATE SET ip_hash = excluded.ip_hash, seen_at = excluded.seen_at')
        ->execute([$clientId, $ipHash, $now]);
    // Old rows are useless after the window; trim them now and then (not on every beat).
    if (random_int(1, 20) === 1) {
        $db->prepare('DELETE FROM online_presence WHERE seen_at < ?')->execute([$now - TCG_HUB_ONLINE_WINDOW_SEC * 4]);
    }
}

/** Distinct clients seen inside the window. One address can add at most TCG_HUB_ONLINE_PER_IP_CAP. */
function tcgHubPresenceCount(PDO $db, ?int $now = null): int {
    $now = $now ?? time();
    // The cap is an int constant inlined on purpose: a bound PDO param arrives as text, and SQLite
    // sorts any text above any integer, which would silently turn MIN(c, ?) into plain c.
    $cap = (int)TCG_HUB_ONLINE_PER_IP_CAP;
    $stmt = $db->prepare('SELECT SUM(MIN(c, ' . $cap . ')) FROM (
        SELECT COUNT(*) AS c FROM online_presence WHERE seen_at >= ? GROUP BY ip_hash
    )');
    $stmt->execute([$now - TCG_HUB_ONLINE_WINDOW_SEC]);
    return max(0, (int)$stmt->fetchColumn());
}

function tcgHubRankedCacheFile(): string {
    return tcgPath('data') . 'hub_ranked_live.json';
}

/** @return array{playing:?int,searching:int,at:int}|null */
function tcgHubRankedReadCache(string $file, int $maxAgeSec): ?array {
    if (!is_file($file) || (time() - (int)@filemtime($file)) > $maxAgeSec) {
        return null;
    }
    $c = json_decode((string)@file_get_contents($file), true);
    if (!is_array($c) || !array_key_exists('playing', $c) || !isset($c['searching'])) {
        return null;
    }
    return [
        'playing' => $c['playing'] === null ? null : max(0, (int)$c['playing']),
        'searching' => max(0, (int)$c['searching']),
        'at' => (int)($c['at'] ?? 0),
    ];
}

/**
 * Ranked activity for the hub badge. `playing` is null when the match host could not be asked and
 * there is no recent value (the badge then hides the number instead of showing a wrong 0).
 *
 * @param callable|null $fetchPlaying test seam: () => ?int
 * @param callable|null $fetchSearching test seam: () => int
 * @return array{playing:?int,searching:int}
 */
function tcgHubRankedLive(?string $cacheFile = null, ?callable $fetchPlaying = null, ?callable $fetchSearching = null): array {
    $file = $cacheFile ?? tcgHubRankedCacheFile();
    $fresh = tcgHubRankedReadCache($file, TCG_HUB_RANKED_CACHE_SEC);
    if ($fresh !== null) {
        return ['playing' => $fresh['playing'], 'searching' => $fresh['searching']];
    }

    $lock = @fopen($file . '.lock', 'c');
    $owner = $lock !== false && @flock($lock, LOCK_EX | LOCK_NB);
    if (!$owner) {
        if ($lock !== false) {
            fclose($lock);
        }
        // Someone else is refreshing: serve whatever we last had instead of piling onto the match host.
        $stale = tcgHubRankedReadCache($file, TCG_HUB_RANKED_STALE_SEC);
        return $stale !== null
            ? ['playing' => $stale['playing'], 'searching' => $stale['searching']]
            : ['playing' => null, 'searching' => 0];
    }
    try {
        $previous = tcgHubRankedReadCache($file, TCG_HUB_RANKED_STALE_SEC);
        $playing = null;
        try {
            if ($fetchPlaying !== null) {
                $playing = $fetchPlaying();
            } else {
                require_once __DIR__ . '/match_bridge.php';
                $playing = tcgFetchOverflowRankedLivePlayersAllModes();
            }
        } catch (Throwable $e) {
            $playing = null;
        }
        if ($playing === null && $previous !== null) {
            $playing = $previous['playing'];
        }
        $searching = 0;
        try {
            if ($fetchSearching !== null) {
                $searching = (int)$fetchSearching();
            } else {
                require_once __DIR__ . '/db.php';
                require_once __DIR__ . '/matchmaking.php';
                $searching = tcgRankedQueueTotal();
            }
        } catch (Throwable $e) {
            $searching = 0;
        }
        $out = ['playing' => $playing, 'searching' => max(0, $searching)];
        @file_put_contents($file, json_encode($out + ['at' => time()]), LOCK_EX);
        return $out;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Everyone in the game includes players in ranked matches, even when a heartbeat of theirs is missing. */
function tcgHubOnlineTotal(?int $online, ?int $rankedPlaying): ?int {
    return $online === null ? null : max($online, (int)$rankedPlaying);
}

/**
 * Public hub counters. Works for guests. When `client_id` is sent it also counts as a heartbeat.
 * `beat` = heartbeat only (sent from every screen but the main menu): no counters are computed.
 *
 * @param array<string,mixed> $body
 * @return array<string,mixed>
 */
function tcgApiHubStats(array $body): array {
    tcgRateLimitForAction('hub_stats', $body);
    $online = null;
    try {
        $db = tcgHubPresenceOpen();
        $cid = tcgHubPresenceValidClientId($body['client_id'] ?? '');
        if ($cid !== '') {
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            tcgHubPresenceTouch($db, $cid, tcgHubPresenceIpHash(is_string($ip) ? $ip : 'unknown'));
        }
        if (!empty($body['beat'])) {
            return ['success' => true];
        }
        $online = tcgHubPresenceCount($db);
    } catch (Throwable $e) {
        // A broken presence file must never take the hub down; the badge just hides.
        $online = null;
    }
    if (!empty($body['beat'])) {
        return ['success' => true];
    }
    $ranked = tcgHubRankedLive();
    return [
        'success' => true,
        'online' => tcgHubOnlineTotal($online, $ranked['playing']),
        'ranked' => $ranked,
        'server_now' => time(),
    ];
}
