<?php
/**
 * Live Tour — paying a finished run, and the account's Tour Medals and permanent upgrades.
 *
 * Tour Medals and upgrade levels are one row per account in tcg_tour_meta (created on first use).
 * A run's Medals are added in the same transaction as its Coin grant row, so they too arrive at
 * most once per run. tcgTourMetaOp reads the row and buys upgrades.
 *
 * A run pays once, when it ends (cleared, failed or ended early), never per match. The grant is a
 * row in tcg_coin_grants with room_id "TOUR" + run id: the table's primary key (room_id, discord_id)
 * makes a repeated payout a no-op, and real room ids are hex so the prefix cannot collide. Caps are
 * enforced here, on the host that owns the account database: TOUR_COIN_RUN_CAP per run and
 * TOUR_COIN_DAY_CAP per account per rolling 24 hours.
 *
 * - tcgTourPayoutOutcome runs on the match host after a run has ended (no lock held)
 * - tcgTourApplyPayout  writes the grant (account host)
 * - tcgApiTourApplyResult  account.php?action=tour_apply_result, the match host's webhook
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/coins.php';
require_once __DIR__ . '/src/Game/Tour/TourRun.php';
require_once __DIR__ . '/src/Game/Tour/TourMeta.php';

/** tcg_coin_grants.room_id of a run. */
function tcgTourGrantRoomId(string $runId): string {
    return 'TOUR' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $runId) ?? '');
}

/**
 * Grant the Coins of one run to one account, at most once.
 *
 * grant = max(0, min(amount, run cap, day cap - what this account received from runs in the last
 * 24 hours)). The grant row is written even when the grant is 0, so a second call is recognised.
 * The row and the balance change are one transaction.
 *
 * @return array{granted:int, already:bool, capped:bool, balance:int}
 *   already  true when this run was paid before (granted is then the stored amount)
 *   capped   true when the 24-hour limit reduced the grant
 */
function tcgTourApplyPayout(string $runId, string $discordId, int $amount, int $medals = 0, int $spotPct = 0): array {
    $roomId = tcgTourGrantRoomId($runId);
    $discordId = trim($discordId);
    if ($roomId === 'TOUR' || $discordId === '') {
        throw new Exception('run_id and discord_id required', 400);
    }
    $want = max(0, min($amount, TOUR_COIN_RUN_CAP));
    // A run played on Spotlight levels may keep that many percent more.
    $medalCap = (int)round(TOUR_MEDAL_RUN_CAP * (100 + max(0, min($spotPct, TOUR_SPOT_PCT_MAX))) / 100);
    $medals = max(0, min($medals, $medalCap));
    tcgTourMetaEnsureSchema();
    // The grant row references the account row.
    tcgEnsureUser($discordId);

    return tcgDbRetry(static function () use ($roomId, $discordId, $want, $medals): array {
        $db = tcgDb();
        $stored = static function () use ($db, $roomId, $discordId): ?int {
            $stmt = $db->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
            $stmt->execute([$roomId, $discordId]);
            $val = $stmt->fetchColumn();
            return $val === false ? null : intval($val);
        };
        $already = static function (int $paid) use ($discordId, $want): array {
            return ['granted' => $paid, 'already' => true, 'capped' => $paid < $want, 'balance' => tcgGetCoins($discordId),
                'medals_granted' => 0, 'medals_balance' => tcgTourMetaRow($discordId)['balance']];
        };

        // IMMEDIATE takes the write lock up front, so two payouts of one account cannot both read
        // the same 24-hour total.
        $db->exec('BEGIN IMMEDIATE');
        $open = true;
        try {
            $paid = $stored();
            if ($paid !== null) {
                $db->exec('ROLLBACK');
                $open = false;
                return $already($paid);
            }
            $now = time();
            $stmt = $db->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM tcg_coin_grants
                 WHERE discord_id = ? AND room_id LIKE 'TOUR%' AND created_at >= ?"
            );
            $stmt->execute([$discordId, $now - 86400]);
            $dayTotal = intval($stmt->fetchColumn());
            $grant = max(0, min($want, TOUR_COIN_DAY_CAP - $dayTotal));
            try {
                $db->prepare('INSERT INTO tcg_coin_grants (room_id, discord_id, amount, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([$roomId, $discordId, $grant, $now]);
            } catch (Throwable $e) {
                if (tcgDbIsLockedException($e)) {
                    throw $e;
                }
                // Unique key: another request paid this run a moment ago.
                $db->exec('ROLLBACK');
                $open = false;
                $paid = $stored();
                if ($paid === null) {
                    throw $e;
                }
                return $already($paid);
            }
            if ($grant > 0) {
                $db->prepare('UPDATE tcg_users SET coins = COALESCE(coins, 0) + ?, updated_at = ? WHERE discord_id = ?')
                    ->execute([$grant, $now, $discordId]);
            }
            if ($medals > 0) {
                $db->prepare('INSERT INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, ?, ?, ?)
                    ON CONFLICT(discord_id) DO UPDATE SET balance = balance + excluded.balance, updated_at = excluded.updated_at')
                    ->execute([$discordId, $medals, '{}', $now]);
            }
            $db->exec('COMMIT');
            $open = false;
        } catch (Throwable $e) {
            if ($open) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                    // nothing left to roll back
                }
            }
            throw $e;
        }
        return ['granted' => $grant, 'already' => false, 'capped' => $grant < $want, 'balance' => tcgGetCoins($discordId),
            'medals_granted' => $medals, 'medals_balance' => tcgTourMetaRow($discordId)['balance']];
    });
}

/** Most Tour Medals one run can add to an account (match wins pay 265 at most, rest stops a little more). */
const TOUR_MEDAL_RUN_CAP = 400;
/** Every Spotlight level together (the sum of TOUR_SPOTLIGHT, which this host does not load). */
const TOUR_SPOT_PCT_MAX = 115;

function tcgTourMetaEnsureSchema(): void {
    static $done = false;
    if ($done) {
        return;
    }
    tcgDb()->exec('CREATE TABLE IF NOT EXISTS tcg_tour_meta (
        discord_id TEXT PRIMARY KEY,
        balance INTEGER NOT NULL DEFAULT 0,
        upgrades TEXT NOT NULL DEFAULT \'{}\',
        updated_at INTEGER NOT NULL DEFAULT 0
    )');
    $done = true;
}

/** ['balance' => int, 'upgrades' => levels] of an account (zeros when it has no row yet). */
function tcgTourMetaRow(string $discordId): array {
    tcgTourMetaEnsureSchema();
    $stmt = tcgDb()->prepare('SELECT balance, upgrades FROM tcg_tour_meta WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $levels = is_array($row) ? json_decode((string)$row['upgrades'], true) : [];
    return [
        'balance' => is_array($row) ? max(0, intval($row['balance'])) : 0,
        'upgrades' => tourMetaLevels(is_array($levels) ? $levels : []),
    ];
}

/**
 * Buy the next level of a permanent upgrade. One transaction: the balance is checked and reduced
 * and the level raised together.
 *
 * @return array{success:bool, code?:string, balance?:int, upgrades?:array}
 *   failures: upgrade_invalid (unknown id), upgrade_maxed, medals_short
 */
function tcgTourMetaBuy(string $discordId, string $id): array {
    if (!isset(TOUR_META_UPGRADES[$id])) {
        return ['success' => false, 'code' => 'upgrade_invalid'];
    }
    tcgTourMetaEnsureSchema();
    return tcgDbRetry(static function () use ($discordId, $id): array {
        $db = tcgDb();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $row = tcgTourMetaRow($discordId);
            $cost = tourMetaNextCost($row['upgrades'], $id);
            $fail = $cost === null ? 'upgrade_maxed' : ($cost > $row['balance'] ? 'medals_short' : null);
            if ($fail !== null) {
                $db->exec('ROLLBACK');
                return ['success' => false, 'code' => $fail] + $row;
            }
            $row['upgrades'][$id]++;
            $row['balance'] -= $cost;
            $db->prepare('UPDATE tcg_tour_meta SET balance = ?, upgrades = ?, updated_at = ? WHERE discord_id = ?')
                ->execute([$row['balance'], json_encode($row['upgrades']), time(), $discordId]);
            $db->exec('COMMIT');
            return ['success' => true] + $row;
        } catch (Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // nothing left to roll back
            }
            throw $e;
        }
    });
}

/**
 * The account-side operations the match host asks for: {"op": "meta_get" | "meta_buy",
 * "discord_id": "...", "id": "<upgrade>"}. Answers {"success": true, "balance", "upgrades"} or
 * {"success": false, "code"}.
 */
function tcgTourMetaOp(array $body): array {
    $discordId = is_scalar($body['discord_id'] ?? null) ? trim((string)$body['discord_id']) : '';
    if ($discordId === '') {
        return ['success' => false, 'code' => 'upgrade_invalid'];
    }
    if (($body['op'] ?? '') === 'meta_buy') {
        return tcgTourMetaBuy($discordId, is_scalar($body['id'] ?? null) ? (string)$body['id'] : '');
    }
    $runId = is_scalar($body['run_id'] ?? null) ? strtoupper(trim((string)$body['run_id'])) : '';
    switch ((string)($body['op'] ?? '')) {
        case 'charm_put':
            if (!tourRunIdValid($runId)) {
                return ['success' => false, 'code' => 'run_not_found'];
            }
            return tcgTourCharmPut($discordId, $runId, is_array($body['delta'] ?? null) ? $body['delta'] : []);
        case 'archive_put':
            return tcgTourArchivePut($discordId, $runId, is_array($body['entry'] ?? null) ? $body['entry'] : []);
        case 'archive_list':
            return ['success' => true, 'archive' => tcgTourArchiveList($discordId)];
        case 'archive_get':
            $entry = tcgTourArchiveGet($discordId, $runId);
            return $entry === null ? ['success' => false, 'code' => 'run_not_found'] : ['success' => true, 'entry' => $entry];
    }
    require_once __DIR__ . '/tour_tutorial_missions.php';
    return ['success' => true] + tcgTourMetaRow($discordId)
        + ['charms' => tcgTourCharmData($discordId), 'decks' => tcgTourDecksCleared($discordId)];
}

// ── Idol charms: what an account has earned (TourCharms.php holds the rules) ─────────

function tcgTourCharmEnsureSchema(): void {
    static $done = false;
    if ($done) {
        return;
    }
    tcgDb()->exec('CREATE TABLE IF NOT EXISTS tcg_tour_charms (
        discord_id TEXT PRIMARY KEY,
        data TEXT NOT NULL DEFAULT \'{}\',
        updated_at INTEGER NOT NULL DEFAULT 0
    )');
    $done = true;
}

/** {bond, use, runs} of an account (empty when it has no row yet). */
function tcgTourCharmData(string $discordId): array {
    tcgTourCharmEnsureSchema();
    $stmt = tcgDb()->prepare('SELECT data FROM tcg_tour_charms WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $raw = $stmt->fetchColumn();
    return tourCharmDataClean(is_string($raw) ? json_decode($raw, true) : null);
}

/**
 * Add what a run earned (bond per idol, wins of the charm it carried). At most once per run: a
 * repeat answers success with empty news.
 *
 * @return array{success:bool, news:array, charms:array}
 */
function tcgTourCharmPut(string $discordId, string $runId, array $delta): array {
    tcgTourCharmEnsureSchema();
    return tcgDbRetry(static function () use ($discordId, $runId, $delta): array {
        $db = tcgDb();
        $db->exec('BEGIN IMMEDIATE');
        try {
            [$data, $news] = tourCharmApply(tcgTourCharmData($discordId), $runId, $delta);
            $db->prepare('INSERT INTO tcg_tour_charms (discord_id, data, updated_at) VALUES (?, ?, ?)
                ON CONFLICT(discord_id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at')
                ->execute([$discordId, json_encode($data), time()]);
            $db->exec('COMMIT');
            return ['success' => true, 'news' => $news, 'charms' => $data];
        } catch (Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // nothing left to roll back
            }
            throw $e;
        }
    });
}

/** Completed Tours kept per account, and the largest one entry may be. */
const TOUR_ARCHIVE_KEEP = 50;
const TOUR_ARCHIVE_MAX_BYTES = 60000;

function tcgTourArchiveEnsureSchema(): void {
    static $done = false;
    if ($done) {
        return;
    }
    tcgDb()->exec('CREATE TABLE IF NOT EXISTS tcg_tour_archive (
        discord_id TEXT NOT NULL,
        run_id TEXT NOT NULL,
        ended_at INTEGER NOT NULL DEFAULT 0,
        data TEXT NOT NULL,
        PRIMARY KEY (discord_id, run_id)
    )');
    $done = true;
}

/**
 * Keep one completed Tour. The first write for a run wins (asking twice is harmless), and only the
 * newest TOUR_ARCHIVE_KEEP of an account stay.
 */
function tcgTourArchivePut(string $discordId, string $runId, array $entry): array {
    if (!tourRunIdValid($runId) || ($entry['status'] ?? '') !== 'cleared') {
        return ['success' => false, 'code' => 'run_not_found'];
    }
    $entry['run_id'] = $runId;
    $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) > TOUR_ARCHIVE_MAX_BYTES) {
        return ['success' => false, 'code' => 'run_not_found'];
    }
    tcgTourArchiveEnsureSchema();
    $db = tcgDb();
    $endedAt = intval($entry['ended_at'] ?? 0) ?: time();
    $db->prepare('INSERT OR IGNORE INTO tcg_tour_archive (discord_id, run_id, ended_at, data) VALUES (?, ?, ?, ?)')
        ->execute([$discordId, $runId, $endedAt, $json]);
    $db->prepare('DELETE FROM tcg_tour_archive WHERE discord_id = ? AND run_id NOT IN (
        SELECT run_id FROM tcg_tour_archive WHERE discord_id = ? ORDER BY ended_at DESC, run_id DESC LIMIT ' . TOUR_ARCHIVE_KEEP . ')')
        ->execute([$discordId, $discordId]);
    return ['success' => true];
}

/** One kept Tour in full, or null. */
function tcgTourArchiveGet(string $discordId, string $runId): ?array {
    if (!tourRunIdValid($runId)) {
        return null;
    }
    tcgTourArchiveEnsureSchema();
    $stmt = tcgDb()->prepare('SELECT data FROM tcg_tour_archive WHERE discord_id = ? AND run_id = ?');
    $stmt->execute([$discordId, $runId]);
    $data = $stmt->fetchColumn();
    $entry = is_string($data) ? json_decode($data, true) : null;
    return is_array($entry) ? $entry : null;
}

/** The kept Tours of an account, newest first, as short rows for the list. */
function tcgTourArchiveList(string $discordId): array {
    tcgTourArchiveEnsureSchema();
    $stmt = tcgDb()->prepare('SELECT data FROM tcg_tour_archive WHERE discord_id = ? ORDER BY ended_at DESC, run_id DESC LIMIT ' . TOUR_ARCHIVE_KEEP);
    $stmt->execute([$discordId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $data) {
        $e = json_decode((string)$data, true);
        if (!is_array($e)) {
            continue;
        }
        $won = 0;
        $lost = 0;
        foreach (is_array($e['results'] ?? null) ? $e['results'] : [] as $res) {
            if (!empty($res['won'])) {
                $won++;
            } else {
                $lost++;
            }
        }
        $out[] = [
            'run_id' => (string)($e['run_id'] ?? ''),
            'ended_at' => intval($e['ended_at'] ?? 0),
            'starter' => (string)($e['starter'] ?? ''),
            'group' => (string)($e['group'] ?? ''),
            'deck_label' => (string)($e['deck_label'] ?? ''),
            'seed_display' => (string)($e['seed_display'] ?? ''),
            'from_code' => !empty($e['from_code']),
            'legs' => intval($e['legs'] ?? 0),
            'stamina' => intval($e['stamina'] ?? 0),
            'stamina_max' => intval($e['stamina_max'] ?? 0),
            'won' => $won,
            'lost' => $lost,
            'relics' => count(is_array($e['relics'] ?? null) ? $e['relics'] : []),
            'changed' => count(is_array($e['mods'] ?? null) ? $e['mods'] : []),
        ];
    }
    return $out;
}

/** Won stops of a run. */
function tcgTourStopsWon(array $run): int {
    $n = 0;
    foreach ($run['results'] ?? [] as $res) {
        if (!empty($res['won'])) {
            $n++;
        }
    }
    return $n;
}

/**
 * Work out what a run that has ended is owed and, for a signed-in run with Coins earned, deliver it.
 * Reads $run only; nothing is written to it. This is the slow part (an HTTP call to the account
 * host on a two-host install), so it is called with NO run lock and NO room lock held.
 *
 *   no account bound to the run   ['state' => 'guest']   (nothing is written anywhere)
 *   nothing earned                ['state' => 'none']
 *   paid                          ['state' => 'paid', 'granted', 'capped', 'balance']
 *   could not be delivered        null (the run stays "pending" and is tried again)
 *
 * On the match host (Redis room store) the grant is posted to the account host's webhook; on a
 * single-host install it is applied directly. The grant is at most once per run, so asking twice
 * is harmless.
 */
function tcgTourPayoutOutcome(array $run): ?array {
    $uid = trim((string)($run['uid'] ?? ''));
    if ($uid === '') {
        return ['state' => 'guest'];
    }
    $earned = intval($run['coins']['earned'] ?? 0);
    $medals = max(0, intval($run['bank']['amount'] ?? 0));
    if ($earned <= 0 && $medals <= 0) {
        return ['state' => 'none'];
    }
    $runId = (string)($run['run_id'] ?? '');
    $res = null;
    try {
        require_once __DIR__ . '/match_bridge.php';
        if (tcgMissionShouldWriteOnHostinger()) {
            $payload = [
                'run_id' => $runId,
                'discord_id' => $uid,
                'amount' => $earned,
                'medals' => $medals,
                'spot_pct' => tourRunSpotPct($run),
                'seed' => (string)($run['seed'] ?? ''),
                'status' => (string)($run['status'] ?? ''),
                'stops_won' => tcgTourStopsWon($run),
            ];
            // Tests replace the HTTP call with a callable so no request ever leaves the process.
            $post = $GLOBALS['__tcg_tour_payout_post'] ?? null;
            $reply = is_callable($post)
                ? $post($payload)
                : tcgMatchBridgeHttpPostJson(tcgHostingerAccountActionUrl('tour_apply_result'), $payload, 12);
            if (is_array($reply) && !empty($reply['success'])) {
                $res = $reply;
            }
        } else {
            $res = tcgTourApplyPayout($runId, $uid, $earned, $medals, tourRunSpotPct($run));
        }
    } catch (Throwable $e) {
        $res = null;
    }
    if (!is_array($res)) {
        return null;
    }
    return [
        'state' => 'paid',
        'granted' => intval($res['granted'] ?? 0),
        'capped' => !empty($res['capped']),
        'balance' => isset($res['balance']) ? intval($res['balance']) : null,
        'medals_granted' => intval($res['medals_granted'] ?? 0),
        'medals_balance' => isset($res['medals_balance']) ? intval($res['medals_balance']) : null,
    ];
}

/** Write a payout outcome (or "could not be delivered" for null) into $run['coins']. The caller saves the run. */
function tcgTourRecordPayout(array &$run, ?array $outcome): void {
    if (!is_array($run['coins'] ?? null)) {
        $run['coins'] = tourRunCoinsBlank();
    }
    if (($run['coins']['state'] ?? '') === 'paid') {
        return;
    }
    if ($outcome === null) {
        $run['coins']['state'] = 'pending';
        return;
    }
    $run['coins']['state'] = (string)$outcome['state'];
    if ($outcome['state'] === 'paid') {
        $run['coins']['granted'] = intval($outcome['granted'] ?? 0);
        $run['coins']['capped'] = !empty($outcome['capped']);
        $run['coins']['balance'] = isset($outcome['balance']) ? intval($outcome['balance']) : null;
        $run['bank'] = [
            'amount' => max(0, intval($run['bank']['amount'] ?? 0)),
            'granted' => intval($outcome['medals_granted'] ?? 0),
            'balance' => isset($outcome['medals_balance']) ? intval($outcome['medals_balance']) : null,
        ];
    }
}

/**
 * Deliver and record in one step, on a run array the caller owns. Only for callers that hold no
 * lock (tests, tools): the Tour API delivers with tourRunDeliverPayout.
 */
function tcgTourPostPayout(array &$run): void {
    if (is_array($run['coins'] ?? null) && ($run['coins']['state'] ?? '') === 'paid') {
        return;
    }
    tcgTourRecordPayout($run, tcgTourPayoutOutcome($run));
}

/**
 * Webhook of the match host (secret-gated, no user session).
 *
 * Request:  {"run_id":"9F2C41A7B3D0","discord_id":"<id>","amount":260,"seed":"1C15NM77","status":"cleared","stops_won":5}
 * Response: {"success":true,"granted":260,"already":false,"capped":false,"balance":4310}
 */
function tcgApiTourApplyResult(array $body): array {
    require_once __DIR__ . '/match_bridge.php';
    tcgRequireInternalMatchSecret();
    if (in_array($body['op'] ?? '', ['meta_get', 'meta_buy', 'archive_put', 'archive_list', 'archive_get', 'charm_put'], true)) {
        return tcgTourMetaOp($body);
    }
    $runId = is_scalar($body['run_id'] ?? null) ? strtoupper(trim((string)$body['run_id'])) : '';
    $discordId = is_scalar($body['discord_id'] ?? null) ? trim((string)$body['discord_id']) : '';
    if (!tourRunIdValid($runId) || $discordId === '') {
        throw new Exception('run_id and discord_id required', 400);
    }
    $res = tcgTourApplyPayout($runId, $discordId, max(0, intval($body['amount'] ?? 0)), max(0, intval($body['medals'] ?? 0)), max(0, intval($body['spot_pct'] ?? 0)));
    return [
        'success' => true,
        'granted' => $res['granted'],
        'already' => $res['already'],
        'capped' => $res['capped'],
        'balance' => $res['balance'],
        'medals_granted' => $res['medals_granted'],
        'medals_balance' => $res['medals_balance'],
    ];
}
