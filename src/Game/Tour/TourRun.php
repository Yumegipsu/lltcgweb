<?php
/**
 * Live Tour — the run: creation, the view sent to the client, settling a finished stop, the draft.
 *
 * A run is five stops played in order with one deck. Winning a stop earns Coins and a draft pick;
 * losing one costs 1 Stamina and the run moves on (the last stop is retried while Stamina remains).
 * The run document is the only source of truth: results are read from the finished room on the
 * server (tourRunSettle), never reported by the client.
 *
 * Run document fields:
 *   v, run_id (12 hex), token (bearer secret, never in a view), seq, status
 *   ("active"|"cleared"|"failed"|"abandoned"), seed, gen, uid (account id or null), name, starter,
 *   group, deck_label, stamina, stamina_max, stop (0..4), attempt, stage
 *   ("ready"|"match"|"draft"|"done"), deck{main[60], energy[12]}, swaps[{stop,in,out,index}],
 *   plan{stops[5]}, room (null | {room_id, p1_token, cpu_token, stop, attempt, started_at}),
 *   reroll (stop => how often that stop was restarted with a new shuffle after its room was lost),
 *   results[{stop, attempt, kind, won, turns, end_reason, room_id, at}],
 *   last_result (null | {stop, kind, won, stamina_delta, coins_delta, turns, voided}),
 *   coins{earned, state ("none"|"guest"|"pending"|"paid"), granted, capped, balance}, created_at, updated_at
 *
 * Needs the rules engine (api.php) to be loaded. Lock order: see TourRunStore.php.
 */

require_once __DIR__ . '/../SeededRng.php';
require_once __DIR__ . '/TourSeed.php';
require_once __DIR__ . '/TourPool.php';
require_once __DIR__ . '/TourPlan.php';
require_once __DIR__ . '/TourRunStore.php';

/** Generation of codes and pool file this server creates. */
const TOUR_GEN = 1;
const TOUR_STAMINA = 3;
/** Most Coins one run can pay, and most a single account can receive from runs in 24 hours. */
const TOUR_COIN_RUN_CAP = 300;
const TOUR_COIN_DAY_CAP = 600;
/**
 * The five stops. This table is the only place to tune the mode.
 *   head      Success Lives each seat starts with
 *   upgrades  how many of the opponent starter's weakest cards are replaced
 *   coins     Coins earned for winning the stop (paid once, when the run ends)
 */
const TOUR_STOPS = [
    ['kind' => 'sprint', 'venue' => 'street',    'cpu_difficulty' => 'easy',   'head' => ['p1' => 2, 'p2' => 2], 'upgrades' => 0,  'coins' => 30],
    ['kind' => 'sprint', 'venue' => 'livehouse', 'cpu_difficulty' => 'normal', 'head' => ['p1' => 2, 'p2' => 2], 'upgrades' => 3,  'coins' => 30],
    ['kind' => 'encore', 'venue' => 'encore',    'cpu_difficulty' => 'easy',   'head' => ['p1' => 2, 'p2' => 0], 'upgrades' => 0,  'coins' => 30],
    ['kind' => 'head',   'venue' => 'arena',     'cpu_difficulty' => 'normal', 'head' => ['p1' => 1, 'p2' => 1], 'upgrades' => 6,  'coins' => 50],
    ['kind' => 'boss',   'venue' => 'dome',      'cpu_difficulty' => 'hard',   'head' => ['p1' => 0, 'p2' => 1], 'upgrades' => 10, 'coins' => 120],
];

/** A room lost within this many seconds of its start is rebuilt with the same opening. */
const TOUR_VOID_SAME_OPENING_SEC = 600;

/**
 * An expected failure of a Tour action. ->tourCode is the API failure code (run_not_found, run_over,
 * stage_mismatch, stop_in_progress, stop_settled, pick_invalid, replace_invalid, deck_required,
 * room_busy, tour_unavailable);
 * ->run, when set, is the run document to show with it.
 */
class TourFail extends Exception {
    public string $tourCode;
    public ?array $run;

    public function __construct(string $tourCode, ?array $run = null) {
        parent::__construct($tourCode);
        $this->tourCode = $tourCode;
        $this->run = $run;
    }
}

/** card_no => card for the whole catalog (cached for the life of the process). */
function tourCardMap(): array {
    static $map = null;
    if ($map === null) {
        require_once __DIR__ . '/../../../deck_validate.php';
        $map = tcgBuildCardMap(tcgLoadCardsData());
    }
    return $map;
}

/** Coins for winning a stop. */
function tourStopCoins(int $stop): int {
    return intval(TOUR_STOPS[$stop]['coins'] ?? 0);
}

/**
 * Create and save a run.
 *
 * $body: seed (optional code in any spelling), deck (starter key, needed without a seed), name.
 * With a seed the deck comes from the code. The account, when the request carries a login, is bound
 * here once and never changed.
 *
 * @return array the full run document (including its token)
 * @throws TourSeedError seed_invalid | seed_checksum | seed_version
 * @throws TourFail deck_required
 */
function tourRunNew(array $body): array {
    $pool = tourPoolLoad(TOUR_GEN);
    $rawSeed = is_scalar($body['seed'] ?? null) ? trim((string)$body['seed']) : '';
    if ($rawSeed !== '') {
        $seed = tourSeedDecode($rawSeed)['code'];
    } else {
        $deck = is_scalar($body['deck'] ?? null) ? strtolower(trim((string)$body['deck'])) : '';
        if ($deck === '' || !in_array($deck, $pool['starter_order'], true)) {
            throw new TourFail('deck_required');
        }
        $seed = tourSeedEncode(TOUR_GEN, $deck, random_int(0, TOUR_SEED_N_MAX));
    }

    $uid = null;
    try {
        tcgRequireAuthLoader();
        $uid = tcgOptionalAuthUserId($body);
    } catch (Throwable $e) {
        $uid = null;
    }

    $cardsData = tcgLoadCardsData();
    $plan = tourPlanBuild($seed, $pool, $cardsData, TOUR_STOPS);
    // Every card the run will ever put on the table must exist in the catalog now. Otherwise the run
    // would be created and then fail when its match is built.
    if (tourPlanMissingCards($plan, tcgBuildCardMap($cardsData))) {
        throw new TourFail('tour_unavailable');
    }

    require_once __DIR__ . '/TourMatchSetup.php';
    $now = time();
    $run = [
        'v' => 1,
        'run_id' => '',
        'token' => generateToken(),
        'seq' => 0,
        'status' => 'active',
        'seed' => $seed,
        'gen' => TOUR_GEN,
        'uid' => ($uid !== null && $uid !== '') ? (string)$uid : null,
        'name' => tourCleanName(is_scalar($body['name'] ?? null) ? (string)$body['name'] : ''),
        'starter' => $plan['starter'],
        'group' => $plan['group'],
        'deck_label' => $plan['deck_label'],
        'stamina' => TOUR_STAMINA,
        'stamina_max' => TOUR_STAMINA,
        'stop' => 0,
        'attempt' => 0,
        'stage' => 'ready',
        'deck' => $plan['deck'],
        'swaps' => [],
        'plan' => ['stops' => $plan['stops']],
        'room' => null,
        'results' => [],
        'last_result' => null,
        'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
        'created_at' => $now,
        'updated_at' => $now,
    ];
    for ($try = 0; $try < 8; $try++) {
        $id = strtoupper(bin2hex(random_bytes(6)));
        if (tourRunStore()->load($id) === null) {
            $run['run_id'] = $id;
            break;
        }
    }
    if ($run['run_id'] === '') {
        throw new RuntimeException('Could not allocate a Tour run id');
    }
    tourRunSave($run);
    return $run;
}

/**
 * Load a run and check its bearer secret.
 *
 * @throws TourFail run_not_found for an unknown run and for a wrong secret alike
 */
function tourRunAuth(string $runId, string $runToken): array {
    $runId = strtoupper(trim($runId));
    $run = tourRunLoad($runId);
    $stored = is_array($run) ? (string)($run['token'] ?? '') : '';
    if ($run === null || $stored === '' || $runToken === '' || !hash_equals($stored, $runToken)) {
        throw new TourFail('run_not_found');
    }
    return $run;
}

function tourRunIsActive(array $run): bool {
    return ($run['status'] ?? '') === 'active';
}

/** Index of the last stop of the run's plan. */
function tourRunLastStop(array $run): int {
    return max(0, count($run['plan']['stops'] ?? []) - 1);
}

/**
 * What the client may see of a run. Never holds the run secret, room tokens, opponent deck lists,
 * offers of stops not yet won, or the Encore answer.
 */
function tourRunView(array $run): array {
    $stopNow = intval($run['stop'] ?? 0);
    $active = tourRunIsActive($run);
    $stage = (string)($run['stage'] ?? 'ready');
    $planStops = array_values($run['plan']['stops'] ?? []);

    $byStop = [];
    foreach ($run['results'] ?? [] as $res) {
        $byStop[intval($res['stop'] ?? -1)][] = $res;
    }

    $stops = [];
    foreach ($planStops as $i => $ps) {
        $results = $byStop[$i] ?? [];
        $won = false;
        $lost = 0;
        foreach ($results as $res) {
            if (!empty($res['won'])) {
                $won = true;
            } else {
                $lost++;
            }
        }
        if ($won) {
            $state = 'won';
        } elseif ($i < $stopNow) {
            $state = 'lost';
        } elseif ($i === $stopNow && $active) {
            $state = 'current';
        } elseif ($i === $stopNow && $lost > 0) {
            $state = 'lost';
        } else {
            $state = 'locked';
        }
        $row = [
            'index' => $i,
            'kind' => (string)($ps['kind'] ?? ''),
            'venue' => (string)($ps['venue'] ?? ''),
            'state' => $state,
        ];
        if (($state === 'won' || $state === 'lost') && $results) {
            $row['turns'] = intval($results[count($results) - 1]['turns'] ?? 0);
        }
        if ($state === 'current') {
            $row['cpu_difficulty'] = (string)($ps['cpu_difficulty'] ?? 'easy');
            $row['head'] = [
                'p1' => intval($ps['head']['p1'] ?? 0),
                'p2' => intval($ps['head']['p2'] ?? 0),
            ];
            if ($row['kind'] === 'encore') {
                $row['encore'] = ['live' => (string)($ps['encore']['live'] ?? '')];
            } else {
                $opp = $ps['opp'] ?? [];
                $row['opp'] = [
                    'group' => (string)($opp['group'] ?? ''),
                    'starter' => (string)($opp['starter'] ?? ''),
                    'deck_label' => (string)($opp['deck_label'] ?? ''),
                    'aces' => array_values(array_map('strval', $opp['aces'] ?? [])),
                ];
            }
            if ($row['kind'] === 'boss') {
                $row['boss'] = [
                    'stage_card' => (string)($ps['boss']['stage_card'] ?? ''),
                    'extra_energy' => intval($ps['boss']['extra_energy'] ?? 0),
                ];
                $row['attempts_lost'] = $lost;
            }
        }
        $stops[] = $row;
    }

    $room = null;
    if ($active && $stage === 'match' && is_array($run['room'] ?? null)) {
        $room = [
            'room_id' => (string)($run['room']['room_id'] ?? ''),
            'stop' => intval($run['room']['stop'] ?? 0),
            'attempt' => intval($run['room']['attempt'] ?? 0),
            'status' => 'playing',
        ];
    }

    $last = null;
    if (is_array($run['last_result'] ?? null)) {
        $lr = $run['last_result'];
        $last = [
            'stop' => intval($lr['stop'] ?? 0),
            'kind' => (string)($lr['kind'] ?? ''),
            'won' => !empty($lr['won']),
            'stamina_delta' => intval($lr['stamina_delta'] ?? 0),
            'coins_delta' => intval($lr['coins_delta'] ?? 0),
            'turns' => intval($lr['turns'] ?? 0),
            'voided' => !empty($lr['voided']),
        ];
    }

    $swaps = [];
    foreach ($run['swaps'] ?? [] as $sw) {
        $swaps[] = [
            'stop' => intval($sw['stop'] ?? 0),
            'in' => (string)($sw['in'] ?? ''),
            'out' => (string)($sw['out'] ?? ''),
            'index' => intval($sw['index'] ?? 0),
        ];
    }

    $coins = is_array($run['coins'] ?? null) ? $run['coins'] : [];
    $seed = (string)($run['seed'] ?? '');

    return [
        'run_id' => (string)($run['run_id'] ?? ''),
        'status' => (string)($run['status'] ?? 'active'),
        'seed' => $seed,
        'seed_display' => tourSeedDisplay($seed),
        'gen' => intval($run['gen'] ?? TOUR_GEN),
        'signed_in' => !empty($run['uid']),
        // False when the request comes from another login than the one the run pays (see tourViewerSet).
        'mine' => tourViewerOwns($run),
        'starter' => (string)($run['starter'] ?? ''),
        'group' => (string)($run['group'] ?? ''),
        'deck_label' => (string)($run['deck_label'] ?? ''),
        'stamina' => max(0, intval($run['stamina'] ?? 0)),
        'stamina_max' => intval($run['stamina_max'] ?? TOUR_STAMINA),
        'stop' => $stopNow,
        'attempt' => intval($run['attempt'] ?? 0),
        'stage' => $stage,
        'total' => count($planStops),
        'stops' => $stops,
        'deck' => [
            'main' => array_values(array_map('strval', $run['deck']['main'] ?? [])),
            'energy' => array_values(array_map('strval', $run['deck']['energy'] ?? [])),
        ],
        'swaps' => $swaps,
        'draft' => tourRunDraftView($run),
        'room' => $room,
        'last_result' => $last,
        'coins' => [
            'earned' => intval($coins['earned'] ?? 0),
            'state' => (string)($coins['state'] ?? 'none'),
            'granted' => intval($coins['granted'] ?? 0),
            'capped' => !empty($coins['capped']),
            'balance' => isset($coins['balance']) ? intval($coins['balance']) : null,
            'run_cap' => TOUR_COIN_RUN_CAP,
        ],
        'created_at' => intval($run['created_at'] ?? 0),
        'updated_at' => intval($run['updated_at'] ?? 0),
    ];
}

/**
 * Who is asking, for the "mine" flag of the run view. The Tour API sets it once per request to the
 * signed-in account id ('' for a guest). Left unset (tools, tests), every run counts as the asker's.
 */
function tourViewerSet(?string $uid): void {
    $GLOBALS['__tcg_tour_viewer'] = $uid;
}

/** A run pays the account that started it. True when that is the asker (or the run has no account). */
function tourViewerOwns(array $run): bool {
    $owner = trim((string)($run['uid'] ?? ''));
    if ($owner === '' || !array_key_exists('__tcg_tour_viewer', $GLOBALS) || $GLOBALS['__tcg_tour_viewer'] === null) {
        return true;
    }
    return (string)$GLOBALS['__tcg_tour_viewer'] === $owner;
}

/**
 * A run has just ended: note what it is owed. No request and no database write happens here, because
 * this runs inside the run lock and, at the end of a match, inside the room lock of the finishing
 * action. A signed-in run with Coins earned becomes "pending"; tourRunDeliverPayout pays it.
 */
function tourRunMarkPayoutDue(array &$run): void {
    if (!is_array($run['coins'] ?? null)) {
        $run['coins'] = ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null];
    }
    if (($run['coins']['state'] ?? '') === 'paid') {
        return;
    }
    if (trim((string)($run['uid'] ?? '')) === '') {
        $run['coins']['state'] = 'guest';
    } elseif (intval($run['coins']['earned'] ?? 0) <= 0) {
        $run['coins']['state'] = 'none';
    } else {
        $run['coins']['state'] = 'pending';
    }
}

/**
 * Pay an ended run whose Coins are still "pending". Call it with NO lock held: the slow step (a
 * request to the account host) runs unlocked, then the outcome is written under the run lock to a
 * fresh copy of the run. Never throws. Returns the run as stored afterwards (null if it is gone).
 */
function tourRunDeliverPayout(string $runId): ?array {
    try {
        $run = tourRunLoad($runId);
        if ($run === null || tourRunIsActive($run) || ($run['coins']['state'] ?? '') !== 'pending') {
            return $run;
        }
        require_once __DIR__ . '/../../../tour_payout.php';
        $outcome = tcgTourPayoutOutcome($run);
        if ($outcome === null) {
            return $run;
        }
        return tourRunWithLock($runId, static function () use ($runId, $outcome): ?array {
            $fresh = tourRunLoad($runId);
            if ($fresh === null) {
                return null;
            }
            if (!tourRunIsActive($fresh) && ($fresh['coins']['state'] ?? '') === 'pending') {
                tcgTourRecordPayout($fresh, $outcome);
                tourRunSave($fresh);
            }
            return $fresh;
        });
    } catch (Throwable $e) {
        return tourRunLoad($runId);
    }
}

/** Keep the account's owed list in step with an ended run: listed while its Coins are pending. */
function tourRunSyncOwed(?array $run): void {
    if (!is_array($run) || tourRunIsActive($run)) {
        return;
    }
    $uid = trim((string)($run['uid'] ?? ''));
    if ($uid !== '') {
        tourOwedSet($uid, (string)($run['run_id'] ?? ''), ($run['coins']['state'] ?? '') === 'pending');
    }
}

/**
 * Try to pay the other ended runs this account is still owed for (not $exceptRunId). Call it with NO
 * lock held. Stops at the first delivery that fails, so a down account host costs one timeout.
 */
function tourRunDeliverOwed(string $uid, string $exceptRunId = '', int $max = 2): void {
    try {
        $done = 0;
        foreach (tourOwedList($uid) as $runId) {
            if ($runId === $exceptRunId) {
                continue;
            }
            if ($done++ >= $max) {
                break;
            }
            $run = tourRunDeliverPayout($runId);
            if ($run === null) {
                // The run document has expired: nothing can be paid from it any more.
                tourOwedSet($uid, $runId, false);
                continue;
            }
            tourRunSyncOwed($run);
            if (($run['coins']['state'] ?? '') === 'pending') {
                break;
            }
        }
    } catch (Throwable $e) {
        // Tried again on the next Tour call.
    }
}

/**
 * Apply the result of the current stop: the only place Stamina, Coins earned and progress change.
 * $result = [stop, attempt, kind, won, turns, end_reason, room_id, at].
 */
function tourRunApplyResult(array &$run, array $result): void {
    $stop = intval($result['stop']);
    $won = !empty($result['won']);
    $run['results'][] = $result;
    $run['room'] = null;
    $staminaDelta = 0;
    $coinsDelta = 0;
    if ($won) {
        $coinsDelta = tourStopCoins($stop);
        $run['coins']['earned'] = intval($run['coins']['earned'] ?? 0) + $coinsDelta;
        if ($stop >= tourRunLastStop($run)) {
            $run['status'] = 'cleared';
            $run['stage'] = 'done';
        } else {
            $run['stage'] = 'draft';
        }
    } else {
        $staminaDelta = -1;
        $run['stamina'] = intval($run['stamina'] ?? 0) - 1;
        if ($run['stamina'] <= 0) {
            $run['stamina'] = 0;
            $run['status'] = 'failed';
            $run['stage'] = 'done';
        } elseif ($stop >= tourRunLastStop($run)) {
            // The last stop is played again, with a new seeded shuffle.
            $run['attempt'] = intval($run['attempt'] ?? 0) + 1;
            $run['stage'] = 'ready';
        } else {
            $run['stop'] = $stop + 1;
            $run['attempt'] = 0;
            $run['stage'] = 'ready';
        }
    }
    $run['last_result'] = [
        'stop' => $stop,
        'kind' => (string)($result['kind'] ?? ''),
        'won' => $won,
        'stamina_delta' => $staminaDelta,
        'coins_delta' => $coinsDelta,
        'turns' => intval($result['turns'] ?? 0),
        'voided' => false,
    ];
    if (!tourRunIsActive($run)) {
        tourRunMarkPayoutDue($run);
    }
}

/**
 * A finished Tour room counts as a won stop only when the player (p1) won it by play: a natural
 * finish (the same rule ordinary matches use before they pay Coins), never a resign or a
 * disconnect. The client holds the CPU seat's token, so "the CPU seat gave up" proves nothing.
 */
function tourRoomIsPlayerWin(array $room): bool {
    if (($room['status'] ?? '') !== 'finished' || ($room['winner'] ?? null) !== 'p1') {
        return false;
    }
    if (($room['resigned_by'] ?? null) === 'p2' && ($room['natural_win_locked'] ?? null) !== 'p1') {
        return false;
    }
    if (function_exists('tcgCoinsNaturalFinish')) {
        return tcgCoinsNaturalFinish($room);
    }
    if (($room['natural_win_locked'] ?? null) === 'p1') {
        return true;
    }
    $reason = strtolower(trim((string)($room['end_reason'] ?? '')));
    return $reason === '' || $reason === 'game';
}

/**
 * Bring a run up to date with its open room. Idempotent. Returns true when $run changed (the caller
 * saves it). Call inside the run lock.
 *
 *  - no open room: nothing
 *  - the room no longer exists: the stop starts over, nothing is lost (last_result.voided)
 *  - the room is not finished, or is not this run's room for this stop and attempt: nothing
 *  - finished: p1 winning is a win; anything else (loss, resign, the turn limit) is a loss
 *
 * @param array|null $roomState the room when the caller already holds it (the finish hook)
 */
function tourRunSettle(array &$run, ?array $roomState = null): bool {
    $ref = $run['room'] ?? null;
    if (!is_array($ref) || empty($ref['room_id'])) {
        return false;
    }
    $roomId = (string)$ref['room_id'];
    $stop = intval($ref['stop'] ?? 0);
    $attempt = intval($ref['attempt'] ?? 0);
    $kind = (string)($run['plan']['stops'][$stop]['kind'] ?? '');

    if (!tourRunIsActive($run)) {
        $run['room'] = null;
        return true;
    }

    $room = ($roomState !== null && (string)($roomState['room_id'] ?? '') === $roomId)
        ? $roomState
        : tourLoadRoomSurely($roomId);
    if (!is_array($room)) {
        // The room is gone (expired, or lost with the store): the stop starts over, no Stamina lost.
        // A room that had been open for a while restarts with a different shuffle, so leaving a
        // losing match until its room expires does not replay an opening that was already seen.
        if (time() - intval($ref['started_at'] ?? 0) >= TOUR_VOID_SAME_OPENING_SEC) {
            if (!is_array($run['reroll'] ?? null)) {
                $run['reroll'] = [];
            }
            $run['reroll'][$stop] = intval($run['reroll'][$stop] ?? 0) + 1;
        }
        $run['room'] = null;
        $run['stage'] = 'ready';
        $run['last_result'] = [
            'stop' => $stop,
            'kind' => $kind,
            'won' => false,
            'stamina_delta' => 0,
            'coins_delta' => 0,
            'turns' => 0,
            'voided' => true,
        ];
        return true;
    }
    if (($room['status'] ?? '') !== 'finished') {
        return false;
    }
    $tour = $room['tour'] ?? null;
    if (!is_array($tour)
        || (string)($tour['run_id'] ?? '') !== (string)($run['run_id'] ?? '')
        || intval($tour['stop'] ?? -1) !== $stop
        || intval($tour['attempt'] ?? -1) !== $attempt) {
        return false;
    }
    if (intval($run['stop'] ?? 0) !== $stop || intval($run['attempt'] ?? 0) !== $attempt) {
        // A room of an earlier stop: it can no longer count.
        $run['room'] = null;
        return true;
    }

    tourRunApplyResult($run, [
        'stop' => $stop,
        'attempt' => $attempt,
        'kind' => $kind,
        'won' => tourRoomIsPlayerWin($room),
        'turns' => intval($room['turn'] ?? 0),
        'end_reason' => (string)($room['end_reason'] ?? ''),
        'room_id' => $roomId,
        'at' => time(),
    ]);
    return true;
}

/**
 * Read a room, and do not take one failed read for "the room is gone": the file store reads without
 * a lock, so a read that lands in the middle of a write comes back empty.
 */
function tourLoadRoomSurely(string $roomId): ?array {
    for ($try = 0; $try < 4; $try++) {
        if ($try > 0) {
            usleep(60000);
        }
        $room = loadGame($roomId);
        if (is_array($room)) {
            return $room;
        }
    }
    return null;
}

/**
 * Finish hook: a Tour room has just finished and been saved. Takes the run lock (the caller holds the
 * room lock, which is the allowed order) and settles the run.
 */
function tourRunSettleByRoom(array $state): void {
    $runId = strtoupper(trim((string)($state['tour']['run_id'] ?? '')));
    if (!tourRunIdValid($runId) || ($state['status'] ?? '') !== 'finished') {
        return;
    }
    $ended = tourRunWithLock($runId, static function () use ($runId, $state): ?array {
        $run = tourRunLoad($runId);
        if ($run === null) {
            return null;
        }
        if (tourRunSettle($run, $state)) {
            tourRunSave($run);
        }
        return tourRunIsActive($run) ? null : $run;
    });
    // The run ended here: note the Coins on the account's owed list (a local write, no request).
    tourRunSyncOwed($ended);
}

/**
 * Give up the current stop without a room: it counts as a loss. Returns false (and changes nothing)
 * unless the run is active and waiting to start a stop.
 */
function tourRunForfeitCurrent(array &$run): bool {
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'ready' || !empty($run['room'])) {
        return false;
    }
    $stop = intval($run['stop'] ?? 0);
    tourRunApplyResult($run, [
        'stop' => $stop,
        'attempt' => intval($run['attempt'] ?? 0),
        'kind' => (string)($run['plan']['stops'][$stop]['kind'] ?? ''),
        'won' => false,
        'turns' => 0,
        'end_reason' => 'forfeit',
        'room_id' => '',
        'at' => time(),
    ]);
    return true;
}

function tourCardIsLive(?array $card): bool {
    return is_array($card) && ($card['card_type'] ?? '') === 'ライブ';
}

function tourCardIsMember(?array $card): bool {
    return is_array($card) && ($card['card_type'] ?? '') === 'メンバー';
}

/**
 * The pending draft of a run, or null when no pick is due.
 *
 * @return array{stop:int, offer:array<int,string>, suggest:array<int,?int>, legal:array<int,array<int,int>>}|null
 *   legal[i]    every deck.main index offer i may replace: a card of the same type (Member or Live);
 *               when the deck already holds four copies of the offered card, only those copies
 *   suggest[i]  the index proposed for offer i: the starter's weakest card of that type that was not
 *               drafted earlier in this run (null only when nothing is legal)
 */
function tourRunDraftView(array $run): ?array {
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft') {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!is_array($offer) || !$offer) {
        return null;
    }
    $offer = array_values(array_map('strval', $offer));
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    $cardMap = tourCardMap();

    $copies = [];
    foreach ($main as $no) {
        $id = tcgDeckCopyIdentity($no);
        $copies[$id] = ($copies[$id] ?? 0) + 1;
    }
    $replaced = [];
    foreach ($run['swaps'] ?? [] as $sw) {
        $replaced[intval($sw['index'] ?? -1)] = true;
    }
    $starter = [];
    try {
        $starter = tourPoolLoad(intval($run['gen'] ?? TOUR_GEN))['starters'][(string)($run['starter'] ?? '')] ?? [];
    } catch (Throwable $e) {
        $starter = [];
    }

    $legal = [];
    $suggest = [];
    foreach ($offer as $i => $no) {
        $card = $cardMap[$no] ?? null;
        $isLive = tourCardIsLive($card);
        $id = tcgDeckCopyIdentity($no);
        $full = ($copies[$id] ?? 0) >= 4;
        $rows = [];
        foreach ($main as $idx => $deckNo) {
            $deckCard = $cardMap[$deckNo] ?? null;
            if ($card === null || ($isLive ? !tourCardIsLive($deckCard) : !tourCardIsMember($deckCard))) {
                continue;
            }
            if ($full && tcgDeckCopyIdentity($deckNo) !== $id) {
                continue;
            }
            $rows[] = $idx;
        }
        $legal[$i] = $rows;

        $pick = null;
        $weak = array_map('intval', $starter[$isLive ? 'weak_lives' : 'weak_members'] ?? []);
        foreach ($weak as $idx) {
            if (!isset($replaced[$idx]) && in_array($idx, $rows, true)) {
                $pick = $idx;
                break;
            }
        }
        if ($pick === null) {
            foreach ($rows as $idx) {
                if (!isset($replaced[$idx])) {
                    $pick = $idx;
                    break;
                }
            }
        }
        if ($pick === null && $rows) {
            $pick = $rows[0];
        }
        $suggest[$i] = $pick;
    }

    return ['stop' => $stop, 'offer' => $offer, 'suggest' => $suggest, 'legal' => $legal];
}

/**
 * Take a draft pick (or skip it with $pick = -1) and move on to the next stop.
 *
 * A request for a stop that was already picked ($stop below the run's stop) changes nothing and
 * does not fail, so a repeated request is harmless.
 *
 * @throws TourFail stage_mismatch (no pick is due for that stop), pick_invalid, replace_invalid
 */
function tourRunDraftPick(array &$run, int $stop, int $pick, int $replaceIndex): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft' || $stop !== intval($run['stop'] ?? 0)) {
        throw new TourFail('stage_mismatch');
    }
    $draft = tourRunDraftView($run);
    if ($pick !== -1) {
        if ($draft === null || $pick < 0 || $pick > 2 || !isset($draft['offer'][$pick])) {
            throw new TourFail('pick_invalid');
        }
        if (!in_array($replaceIndex, $draft['legal'][$pick], true)) {
            throw new TourFail('replace_invalid');
        }
        $main = array_values($run['deck']['main']);
        $in = $draft['offer'][$pick];
        $out = (string)$main[$replaceIndex];
        $main[$replaceIndex] = $in;
        require_once __DIR__ . '/../../../deck_validate.php';
        $check = tcgValidateDeckLists($main, array_values($run['deck']['energy']), tourCardMap(), null);
        if (empty($check['valid'])) {
            throw new TourFail('replace_invalid');
        }
        $run['deck']['main'] = $main;
        $run['swaps'][] = ['stop' => $stop, 'in' => $in, 'out' => $out, 'index' => $replaceIndex];
    }
    $run['stop'] = $stop + 1;
    $run['attempt'] = 0;
    $run['stage'] = 'ready';
}

/**
 * End a run early. What was earned so far is owed (tourRunDeliverPayout pays it). The caller resigns an open room afterwards
 * (outside the run lock); that room no longer belongs to the run, so it is not counted.
 */
function tourRunAbandon(array &$run): void {
    if (!tourRunIsActive($run)) {
        return;
    }
    $run['status'] = 'abandoned';
    $run['stage'] = 'done';
    $run['room'] = null;
    tourRunMarkPayoutDue($run);
}
