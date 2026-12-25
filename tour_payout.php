<?php
/**
 * Live Tour — paying the Coins of a finished run.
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
function tcgTourApplyPayout(string $runId, string $discordId, int $amount): array {
    $roomId = tcgTourGrantRoomId($runId);
    $discordId = trim($discordId);
    if ($roomId === 'TOUR' || $discordId === '') {
        throw new Exception('run_id and discord_id required', 400);
    }
    $want = max(0, min($amount, TOUR_COIN_RUN_CAP));
    // The grant row references the account row.
    tcgEnsureUser($discordId);

    return tcgDbRetry(static function () use ($roomId, $discordId, $want): array {
        $db = tcgDb();
        $stored = static function () use ($db, $roomId, $discordId): ?int {
            $stmt = $db->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
            $stmt->execute([$roomId, $discordId]);
            $val = $stmt->fetchColumn();
            return $val === false ? null : intval($val);
        };
        $already = static function (int $paid) use ($discordId, $want): array {
            return ['granted' => $paid, 'already' => true, 'capped' => $paid < $want, 'balance' => tcgGetCoins($discordId)];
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
        return ['granted' => $grant, 'already' => false, 'capped' => $grant < $want, 'balance' => tcgGetCoins($discordId)];
    });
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
    if ($earned <= 0) {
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
            $res = tcgTourApplyPayout($runId, $uid, $earned);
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
    ];
}

/** Write a payout outcome (or "could not be delivered" for null) into $run['coins']. The caller saves the run. */
function tcgTourRecordPayout(array &$run, ?array $outcome): void {
    if (!is_array($run['coins'] ?? null)) {
        $run['coins'] = ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null];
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
    $runId = is_scalar($body['run_id'] ?? null) ? strtoupper(trim((string)$body['run_id'])) : '';
    $discordId = is_scalar($body['discord_id'] ?? null) ? trim((string)$body['discord_id']) : '';
    if (!tourRunIdValid($runId) || $discordId === '') {
        throw new Exception('run_id and discord_id required', 400);
    }
    $res = tcgTourApplyPayout($runId, $discordId, max(0, intval($body['amount'] ?? 0)));
    return [
        'success' => true,
        'granted' => $res['granted'],
        'already' => $res['already'],
        'capped' => $res['capped'],
        'balance' => $res['balance'],
    ];
}
