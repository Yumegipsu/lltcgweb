<?php
/**
 * Live Tour — where run documents are kept.
 *
 * A run is one JSON document per run id, stored beside the live rooms on the host that serves the
 * matches, through a second instance of the room store classes:
 *   - TCG_GAME_STORE=redis : Redis keys "lltcg:tour:<RUN_ID>", kept for 7 days
 *   - otherwise            : files under <data dir>/tour_runs/ (the data dir is not served over HTTP
 *                            and the room cleanup never looks there)
 *
 * Lock order: room lock, then run lock — or the run lock alone. Never take a room lock (never call
 * handleAction, withLock or saveGame on an existing room) while a run lock is held. The run lock is
 * not re-entrant: do not nest tourRunWithLock for the same run.
 */

use LLTCG\Game\Store\GameStoreInterface;
use LLTCG\Game\Store\JsonFileGameStore;
use LLTCG\Game\Store\RedisClient;
use LLTCG\Game\Store\RedisGameStore;

/** The run store could not take the lock or keep a write. The API answers "tour_unavailable". */
class TourStoreError extends RuntimeException {
}

/** Redis key prefix and lifetime of a run document. */
const TOUR_RUN_REDIS_PREFIX = 'lltcg:tour:';
const TOUR_RUN_REDIS_TTL_SEC = 604800;
/** Seconds to wait for a run lock. */
const TOUR_RUN_LOCK_TIMEOUT_SEC = 5.0;

function tourRunStore(): GameStoreInterface {
    if (isset($GLOBALS['__tcg_tour_run_store'])
        && $GLOBALS['__tcg_tour_run_store'] instanceof GameStoreInterface) {
        return $GLOBALS['__tcg_tour_run_store'];
    }
    $mode = strtolower(trim((string)(getenv('TCG_GAME_STORE') ?: 'file')));
    if ($mode === 'redis') {
        $url = trim((string)(getenv('TCG_REDIS_URL') ?: ''));
        if ($url === '') {
            throw new RuntimeException('TCG_GAME_STORE=redis requires TCG_REDIS_URL');
        }
        $store = new RedisGameStore(
            RedisClient::fromUrl($url),
            TOUR_RUN_REDIS_PREFIX,
            TOUR_RUN_REDIS_TTL_SEC,
            null,
            TOUR_RUN_LOCK_TIMEOUT_SEC,
            null,
            'off'
        );
    } else {
        $store = new JsonFileGameStore(tcgPath('data') . 'tour_runs/', TOUR_RUN_LOCK_TIMEOUT_SEC);
    }
    $GLOBALS['__tcg_tour_run_store'] = $store;
    return $store;
}

/** @internal tests may inject a store (null goes back to the configured one). */
function tourRunSetStore(?GameStoreInterface $store): void {
    $GLOBALS['__tcg_tour_run_store'] = $store;
}

/** A run id is exactly 12 uppercase hex characters; anything else is rejected before the store. */
function tourRunIdValid(string $runId): bool {
    return preg_match('/^[0-9A-F]{12}$/', $runId) === 1;
}

function tourRunLoad(string $runId): ?array {
    if (!tourRunIdValid($runId)) {
        return null;
    }
    $run = tourRunStore()->load($runId);
    return is_array($run) && (string)($run['run_id'] ?? '') === $runId ? $run : null;
}

/**
 * Save a run. Raises $run['seq'] and stamps updated_at first, so the caller's copy matches what was
 * written. Call it inside tourRunWithLock (the one exception is the first save of a new run).
 */
function tourRunSave(array &$run): void {
    $runId = (string)($run['run_id'] ?? '');
    if (!tourRunIdValid($runId)) {
        throw new RuntimeException('Tour run has no valid id');
    }
    $run['seq'] = intval($run['seq'] ?? 0) + 1;
    $run['updated_at'] = time();
    tourRunStore()->save($runId, $run);
    // The stores drop a write without an error when it would clobber a newer copy or when the lock
    // was lost meanwhile. An answer must never be built from a run that was not stored.
    $stored = tourRunStore()->load($runId);
    if (!is_array($stored) || intval($stored['seq'] ?? -1) !== $run['seq']) {
        throw new TourStoreError('Tour run could not be saved');
    }
}

/**
 * Run $fn while holding the lock of one run.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function tourRunWithLock(string $runId, callable $fn): mixed {
    if (!tourRunIdValid($runId)) {
        throw new RuntimeException('Tour run has no valid id');
    }
    $entered = false;
    try {
        return tourRunStore()->withLock($runId, static function () use ($fn, &$entered) {
            $entered = true;
            return $fn();
        }, TOUR_RUN_LOCK_TIMEOUT_SEC);
    } catch (TourStoreError $e) {
        throw $e;
    } catch (Exception $e) {
        if ($entered) {
            throw $e;
        }
        // The lock was never taken (another request holds this run).
        throw new TourStoreError('Tour run is busy');
    }
}

/**
 * Coins still owed, per account: the ids of ended runs whose payout has not been delivered yet. It
 * is a small document in the run store under its own key, so a payout that failed is found again
 * from any device the next time that account uses the Tour, also when the browser that played the
 * run has forgotten it. Its lock is a leaf: nothing else is locked while it is held.
 */
const TOUR_OWED_MAX = 20;

function tourOwedKey(string $uid): string {
    return 'OWED' . strtoupper(substr(hash('sha256', $uid), 0, 24));
}

/** @return array<int,string> run ids, oldest first */
function tourOwedList(string $uid): array {
    $uid = trim($uid);
    if ($uid === '') {
        return [];
    }
    $doc = tourRunStore()->load(tourOwedKey($uid));
    $ids = is_array($doc) && is_array($doc['runs'] ?? null) ? $doc['runs'] : [];
    return array_values(array_filter(array_map('strval', $ids), 'tourRunIdValid'));
}

/** Add ($owed true) or remove a run id. Writes only when the list changes. Never throws. */
function tourOwedSet(string $uid, string $runId, bool $owed): void {
    $uid = trim($uid);
    if ($uid === '' || !tourRunIdValid($runId)) {
        return;
    }
    try {
        if (in_array($runId, tourOwedList($uid), true) === $owed) {
            return;
        }
        $key = tourOwedKey($uid);
        $store = tourRunStore();
        $store->withLock($key, static function () use ($store, $key, $uid, $runId, $owed): void {
            $doc = $store->load($key);
            $ids = tourOwedList($uid);
            $ids = array_values(array_diff($ids, [$runId]));
            if ($owed) {
                $ids[] = $runId;
                $ids = array_slice($ids, -TOUR_OWED_MAX);
            }
            if (!$ids) {
                $store->delete($key);
                return;
            }
            $store->save($key, [
                'runs' => $ids,
                'seq' => intval(is_array($doc) ? ($doc['seq'] ?? 0) : 0) + 1,
                'updated_at' => time(),
            ]);
        }, TOUR_RUN_LOCK_TIMEOUT_SEC);
    } catch (Throwable $e) {
        // The run itself still says "pending"; its own tour_state call pays it.
    }
}
