<?php
/**
 * Live Tour — the API actions (POST api.php?action=tour_*; JSON body; match host only).
 *
 * Rules every action follows:
 *  - The run secret is sent as "run_token", never "token" (the client writes the login into "token").
 *  - A success answers {"success": true, ..., "run": <run view>}.
 *  - An expected failure answers HTTP 200 {"success": false, "code": "<code>"} (with "run" when the
 *    run is known), so the client can show its own text. Codes: seed_invalid, seed_checksum,
 *    seed_version, deck_required, run_not_found (also a wrong run_token), run_over, stage_mismatch,
 *    stop_in_progress, stop_settled, pick_invalid, replace_invalid, route_invalid, item_invalid,
 *    medals_short, upgrade_invalid, upgrade_maxed, sign_in_required. Only unexpected faults throw.
 *  - No answer holds a key named "ok" or "token"; only tour_match_start holds "player_token".
 *  - Lock order: a room lock is never taken while a run lock is held. tour_forfeit_stop and
 *    tour_abandon therefore resign the room outside the run lock.
 */

require_once __DIR__ . '/TourRun.php';
require_once __DIR__ . '/TourMatchSetup.php';

/** {"success": false, "code": ...} with the run view when the run is known. */
function tourApiFail(string $code, ?array $run = null): array {
    $out = ['success' => false, 'code' => $code];
    if ($run !== null) {
        $out['run'] = tourRunView($run);
    }
    return $out;
}

/** The site owner's account (same id as TCG_SOCIAL_OWNER_ID in social.php): the only one let in while the Tour is closed. */
const TOUR_OWNER_ID = '213038604975472640';

/**
 * Who may use the Tour. Everyone, signed in or not. TCG_TOUR_ACCESS=owner closes it again to
 * all but the site owner (everyone else then gets tour_unavailable from every action).
 */
function tourApiAccessAllowed(string $uid): bool {
    $mode = getenv('TCG_TOUR_ACCESS');
    if (!is_string($mode) || strtolower(trim($mode)) !== 'owner') {
        return true;
    }
    return $uid !== '' && hash_equals(TOUR_OWNER_ID, $uid);
}

/** Note who is asking (the signed-in account, '' for a guest) for the run view's "mine" flag; returns that id. */
function tourApiNoteViewer(array $body): string {
    $uid = '';
    try {
        tcgRequireAuthLoader();
        $uid = trim((string)(tcgOptionalAuthUserId($body) ?? ''));
    } catch (Throwable $e) {
        $uid = '';
    }
    tourViewerSet($uid);
    return $uid;
}

/** Run an action body and turn the expected failures into their answer. */
function tourApiGuard(callable $fn, array $body = []): array {
    try {
        if (!tourApiAccessAllowed(tourApiNoteViewer($body))) {
            return tourApiFail('tour_unavailable');
        }
        return $fn();
    } catch (TourSeedError $e) {
        return tourApiFail($e->tourCode);
    } catch (TourFail $e) {
        return tourApiFail($e->tourCode, $e->run);
    } catch (TourStoreError $e) {
        // Nothing was changed, or the change was not kept: the player can simply try again.
        return tourApiFail('tour_unavailable');
    }
}

/** [run id, run secret] from a request body. */
function tourApiCredentials(array $body): array {
    $runId = is_scalar($body['run_id'] ?? null) ? strtoupper(trim((string)$body['run_id'])) : '';
    $token = is_scalar($body['run_token'] ?? null) ? trim((string)$body['run_token']) : '';
    return [$runId, $token];
}

/**
 * Authenticate, then run $fn inside the run lock on a fresh copy of the run. $fn returns the answer
 * array and sets $dirty when it changed the run; a changed run is saved (also when $fn fails with an
 * expected failure) and the answer's "run" is rebuilt from what was saved.
 *
 * @param callable(array &$run, bool &$dirty): array $fn
 */
function tourApiWithRun(array $body, callable $fn): array {
    [$runId, $token] = tourApiCredentials($body);
    // First check without the lock: an unknown run or a wrong secret never creates a lock file.
    tourRunAuth($runId, $token);
    $endedOld = false;
    try {
        return tourApiWithRunLocked($runId, $token, $fn, $endedOld);
    } finally {
        // An old run that was ended here is noted on the account's owed list (a local write), also
        // when the action itself then failed, so its Coins are paid with the account's next Tour call.
        if ($endedOld) {
            tourRunSyncOwed(tourRunLoad($runId));
        }
    }
}

/** The locked part of tourApiWithRun. $endedOld is set when a run from before the map was ended. */
function tourApiWithRunLocked(string $runId, string $token, callable $fn, bool &$endedOld): array {
    return tourRunWithLock($runId, static function () use ($runId, $token, $fn, &$endedOld): array {
        $run = tourRunAuth($runId, $token);
        $dirty = false;
        // A run from before the map cannot be continued: it ends here and keeps what it earned.
        if (intval($run['v'] ?? 1) < 2 && tourRunIsActive($run)) {
            tourRunAbandon($run);
            $dirty = true;
            $endedOld = true;
        }
        try {
            $out = $fn($run, $dirty);
        } catch (TourFail $e) {
            // A failure raised after the run changed (a settle that came first) still saves it.
            if ($dirty) {
                tourRunSave($run);
            }
            throw new TourFail($e->tourCode, $e->run !== null ? $run : null);
        }
        if ($dirty) {
            tourRunSave($run);
            if (isset($out['run'])) {
                $out['run'] = tourRunView($run);
            }
        }
        return $out;
    });
}

/**
 * Last step of an answer, with no lock held: when the run in it has ended and its Coins are still
 * owed, deliver them now and show the run as stored afterwards.
 */
function tourApiSettleCoins(array $body, array $out): array {
    $view = $out['run'] ?? null;
    if (!is_array($view) || ($view['status'] ?? 'active') === 'active') {
        return $out;
    }
    $payDue = ($view['coins']['state'] ?? '') === 'pending';
    $keepDue = ($view['archive'] ?? '') === 'pending';
    $charmDue = ($view['charms'] ?? '') === 'pending';
    if (!$payDue && !$keepDue && !$charmDue) {
        return $out;
    }
    [$runId] = tourApiCredentials($body);
    $run = null;
    if ($payDue) {
        $run = tourRunDeliverPayout($runId);
        if (is_array($run)) {
            tourRunSyncOwed($run);
        }
    }
    // After the payout, so the archive holds what the run really paid.
    if ($keepDue) {
        $run = tourRunDeliverArchive($runId) ?? $run;
    }
    // What the run earned towards idol charms (bond, charm wins): the answer says what it unlocked.
    if ($charmDue) {
        $run = tourRunDeliverCharms($runId) ?? $run;
    }
    if (is_array($run)) {
        $out['run'] = tourRunView($run);
    }
    return $out;
}

/** With no lock held: pay what the account behind this run is still owed for its other runs. */
function tourApiSettleOwed(string $runId): void {
    $run = tourRunLoad($runId);
    $uid = is_array($run) ? trim((string)($run['uid'] ?? '')) : '';
    if ($uid !== '') {
        tourRunDeliverOwed($uid, $runId);
    }
}

/**
 * Resign a run's open room as the player (outside any run lock). Best effort: a room that is gone
 * or already finished is left to the settle step.
 */
function tourApiResignRoom(?array $roomRef): void {
    if (!is_array($roomRef) || empty($roomRef['room_id']) || empty($roomRef['p1_token'])) {
        return;
    }
    try {
        $room = loadGame((string)$roomRef['room_id']);
        if (!is_array($room) || ($room['status'] ?? '') === 'finished') {
            return;
        }
        handleAction([
            'room_id' => (string)$roomRef['room_id'],
            'token' => (string)$roomRef['p1_token'],
            'type' => 'resign',
            'data' => [],
        ]);
    } catch (Throwable $e) {
        // The run is settled from the room's stored state afterwards.
    }
}

/**
 * tour_new — start a run.
 * Request:  {"seed": "1c15-nm77" (optional), "deck": "liella" (needed without a seed), "name": "Aki"}
 * Response: {"success": true, "run_token": "<32 hex>", "run": {...}}
 * Failures: seed_invalid, seed_checksum, seed_version, deck_required
 */
function apiTourNew(array $body): array {
    tcgRateLimitForAction('tour_new', $body);
    return tourApiGuard(static function () use ($body): array {
        $run = tourRunNew($body);
        // Coins a failed payout still owes this account are tried again whenever it starts a Tour.
        tourApiSettleOwed((string)$run['run_id']);
        return ['success' => true, 'run_token' => (string)$run['token'], 'run' => tourRunView($run)];
    }, $body);
}

/**
 * tour_state — where the run stands. Settles a finished stop and retries a pending payout first, so
 * this is both the resume call and the "what happened in my match" call.
 * Request:  {"run_id": "...", "run_token": "..."}
 * Response: {"success": true, "run": {...}}
 * Failure:  run_not_found
 */
function apiTourState(array $body): array {
    tcgRateLimitForAction('tour_state', $body);
    return tourApiGuard(static function () use ($body): array {
        $out = tourApiWithRun($body, static function (array &$run, bool &$dirty): array {
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            return ['success' => true, 'run' => tourRunView($run)];
        });
        $out = tourApiSettleCoins($body, $out);
        tourApiSettleOwed(tourApiCredentials($body)[0]);
        return $out;
    }, $body);
}

/**
 * tour_match_start — open (or return) the room of the current stop.
 * Request:  {"run_id": "...", "run_token": "...", "name": "Aki"}
 * Response: {"success": true, "room_id": "AB12CD34", "player_token": "<hex>", "cpu_token": "<hex>",
 *            "player_id": "p1", "cpu_difficulty": "normal", "run": {...}, "sync_enabled": false}
 * Failures: run_not_found, run_over, stage_mismatch (a draft pick is due), stop_settled (the open
 *           room had finished: the run in the answer shows the result), medals_short (a lost stop is
 *           played again for Tour Medals, see "retry" in the run)
 *
 * A second call while the room is open returns the same room and tokens. When the room no longer
 * exists the stop starts over with the same seeded opening and no Stamina is lost.
 */
function apiTourMatchStart(array $body): array {
    tcgRateLimitForAction('tour_match_start', $body);
    return tourApiGuard(static function () use ($body): array {
        return tourApiWithRun($body, static function (array &$run, bool &$dirty) use ($body): array {
            $hadRoom = !empty($run['room']);
            $resultsBefore = count($run['results'] ?? []);
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            if ($hadRoom && count($run['results'] ?? []) > $resultsBefore) {
                throw new TourFail('stop_settled', $run);
            }
            if (!tourRunIsActive($run)) {
                throw new TourFail('run_over', $run);
            }
            $stage = (string)($run['stage'] ?? '');
            if ($stage === 'draft' || $stage === 'route' || $stage === 'shop' || $stage === 'mod') {
                throw new TourFail('stage_mismatch', $run);
            }
            if (is_scalar($body['name'] ?? null) && trim((string)$body['name']) !== '') {
                $name = tourCleanName((string)$body['name']);
                if ($name !== (string)($run['name'] ?? '') && $stage !== 'match') {
                    $run['name'] = $name;
                    $dirty = true;
                }
            }
            $ps = tourCurrentStopPlan($run);
            $diff = normalizeCpuDifficulty($ps['cpu_difficulty'] ?? 'easy');

            if ($stage === 'match' && is_array($run['room'] ?? null)) {
                $ref = $run['room'];
            } else {
                if ($stage !== 'ready') {
                    throw new TourFail('stage_mismatch', $run);
                }
                try {
                    tourRunRetryPay($run);
                } catch (TourFail $e) {
                    throw new TourFail($e->tourCode, $run);
                }
                $built = tourBuildRoom($run, tcgLoadCardsData());
                // A brand-new room id: no room lock exists for it yet.
                saveGame($built['room_id'], $built['state']);
                $ref = [
                    'room_id' => $built['room_id'],
                    'p1_token' => $built['p1_token'],
                    'cpu_token' => $built['cpu_token'],
                    'stop' => intval($run['stop'] ?? 0),
                    'attempt' => intval($run['attempt'] ?? 0),
                    'started_at' => time(),
                ];
                $run['room'] = $ref;
                $run['stage'] = 'match';
                // Battery (charm): each match started drains one charge until the next rest.
                if (tourCharmLv($run, 'rurino') > 0) {
                    $run['charm_st']['charge'] = tourCharmCount($run, 'charge') + 1;
                }
                $dirty = true;
            }

            return tcgSyncAttachMeta([
                'success' => true,
                'room_id' => (string)$ref['room_id'],
                'player_token' => (string)$ref['p1_token'],
                'cpu_token' => (string)$ref['cpu_token'],
                'player_id' => 'p1',
                'cpu_difficulty' => $diff,
                'run' => tourRunView($run),
            ], (string)$ref['room_id'], (string)$ref['p1_token']);
        });
    }, $body);
}

/**
 * tour_draft_pick — take one of the three offered cards (or keep the deck with pick -1).
 * Request:  {"run_id": "...", "run_token": "...", "stop": 1, "pick": 0, "replace_index": 17}
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch, stop_in_progress (that stop is still being played),
 *           pick_invalid, replace_invalid
 *
 * A repeat of a pick that was already applied (stop below the run's stop) answers success and
 * changes nothing.
 */
function apiTourDraftPick(array $body): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body): array {
        return tourApiWithRun($body, static function (array &$run, bool &$dirty) use ($body): array {
            $int = static function ($v): ?int {
                if (is_int($v)) {
                    return $v;
                }
                if (is_float($v) && floor($v) === $v && abs($v) < 100000) {
                    return (int)$v;
                }
                return (is_string($v) && preg_match('/^-?\d{1,6}$/', $v)) ? intval($v) : null;
            };
            // A stop that has just finished is settled first, so the pick that follows a win is accepted
            // even when the finish hook could not reach the run.
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            $stop = $int($body['stop'] ?? null);
            if ($stop === null) {
                throw new TourFail('stage_mismatch', $run);
            }
            if (tourRunIsActive($run) && ($run['stage'] ?? '') === 'match' && $stop === intval($run['stop'] ?? 0)) {
                throw new TourFail('stop_in_progress', $run);
            }
            $before =[$run['stop'] ?? 0, $run['stage'] ?? '', count($run['swaps'] ?? [])];
            try {
                // An unreadable pick is passed on as an impossible one, so the stop is checked first.
                tourRunDraftPick($run, $stop, $int($body['pick'] ?? null) ?? -99, $int($body['replace_index'] ?? null) ?? -1);
            } catch (TourFail $e) {
                throw new TourFail($e->tourCode, $run);
            }
            if ($before !== [$run['stop'] ?? 0, $run['stage'] ?? '', count($run['swaps'] ?? [])]) {
                $dirty = true;
            }
            return ['success' => true, 'run' => tourRunView($run)];
        });
    }, $body);
}

/**
 * tour_forfeit_stop — give up the stop that is being played. It counts as a loss (1 Stamina).
 * Request:  {"run_id": "...", "run_token": "..."}   optional: "stop" and "attempt" (see below)
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, run_over, room_busy (the open room could not be given up just now)
 *
 * With an open room the room is resigned and the run settles from it; a repeated call finds no open
 * room and changes nothing. Without an open room a stop that has not been started is given up only
 * when the request names it ("stop" and "attempt" equal to the run's), so a repeated or stray call
 * can never cost a second Stamina.
 */
function apiTourForfeitStop(array $body): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body): array {
        [$runId, $token] = tourApiCredentials($body);
        // Read without the run lock: the resign takes the room lock, whose finish hook takes the run lock.
        $peek = tourRunAuth($runId, $token);
        if (!tourRunIsActive($peek)) {
            throw new TourFail('run_over', $peek);
        }
        tourApiResignRoom($peek['room'] ?? null);

        $out = tourApiWithRun($body, static function (array &$run, bool &$dirty) use ($body, $peek): array {
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            // The room could not be given up just now (it is busy with another request): say so,
            // so the caller can try again, instead of "done" with nothing changed.
            if (tourRunIsActive($run) && !empty($run['room'])) {
                throw new TourFail('room_busy', $run);
            }
            $named = isset($body['stop'], $body['attempt'])
                && is_numeric($body['stop']) && is_numeric($body['attempt'])
                && intval($body['stop']) === intval($run['stop'] ?? 0)
                && intval($body['attempt']) === intval($run['attempt'] ?? 0);
            // A match given up here is a decision to move on: no other try is offered for it.
            $gaveUp = is_array($peek['room'] ?? null) && tourRunRetryOpen($run)
                && intval($peek['room']['stop'] ?? -1) === intval($run['stop'] ?? 0)
                && intval($peek['room']['attempt'] ?? -1) + 1 === intval($run['attempt'] ?? 0);
            if (($named || $gaveUp) && tourRunForfeitCurrent($run)) {
                $dirty = true;
            }
            return ['success' => true, 'run' => tourRunView($run)];
        });
        return tourApiSettleCoins($body, $out);
    }, $body);
}

/**
 * tour_abandon — end the run now. Coins earned so far are paid. An open room is resigned, but it is
 * not counted as a lost stop.
 * Request:  {"run_id": "...", "run_token": "..."}
 * Response: {"success": true, "run": {...}}
 * Failure:  run_not_found
 */
function apiTourAbandon(array $body): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body): array {
        $roomRef = null;
        $out = tourApiWithRun($body, static function (array &$run, bool &$dirty) use (&$roomRef): array {
            // A stop that already finished keeps its real result.
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            if (tourRunIsActive($run)) {
                $roomRef = is_array($run['room'] ?? null) ? $run['room'] : null;
                tourRunAbandon($run);
                $dirty = true;
            }
            return ['success' => true, 'run' => tourRunView($run)];
        });
        // Outside the run lock: the run has already let go of this room.
        tourApiResignRoom($roomRef);
        return tourApiSettleCoins($body, $out);
    }, $body);
}

/** A whole number from a request value, or null. */
function tourApiInt($v): ?int {
    if (is_int($v)) {
        return $v;
    }
    if (is_float($v) && floor($v) === $v && abs($v) < 100000) {
        return (int)$v;
    }
    return (is_string($v) && preg_match('/^-?\d{1,6}$/', $v)) ? intval($v) : null;
}

/**
 * Shared body of the three actions that move a run along without a match (route, shop buy, shop
 * leave): settle first, then apply $step; an expected failure carries the run.
 *
 * @param callable(array &$run): void $step
 */
function tourApiStep(array $body, callable $step): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body, $step): array {
        return tourApiWithRun($body, static function (array &$run, bool &$dirty) use ($step): array {
            if (tourRunSettle($run)) {
                $dirty = true;
            }
            $before = json_encode([$run['stop'] ?? 0, $run['stage'] ?? '', $run['path'] ?? [], $run['wallet'] ?? [], $run['shop'] ?? null, $run['stamina'] ?? 0, $run['leg'] ?? 0, $run['mod'] ?? null, $run['mods'] ?? [], $run['visit'] ?? null, $run['items'] ?? [], $run['armed'] ?? [], $run['mod_rerolls'] ?? 0, $run['deck']['main'] ?? [], $run['last_result'] ?? null, $run['relics'] ?? [], $run['curses'] ?? [], $run['stamina_max'] ?? 0, $run['charm_st'] ?? [], $run['charm'] ?? null, $run['charm_spare'] ?? null, $run['meta_st'] ?? null, $run['rest_switch'] ?? null, $run['charm_mods'] ?? [], $run['results'] ?? [], $run['draft2'] ?? null, $run['plan']['stops'][intval($run['stop'] ?? 0)]['offer'] ?? null]);
            try {
                $step($run);
            } catch (TourFail $e) {
                throw new TourFail($e->tourCode, $run);
            }
            if ($before !== json_encode([$run['stop'] ?? 0, $run['stage'] ?? '', $run['path'] ?? [], $run['wallet'] ?? [], $run['shop'] ?? null, $run['stamina'] ?? 0, $run['leg'] ?? 0, $run['mod'] ?? null, $run['mods'] ?? [], $run['visit'] ?? null, $run['items'] ?? [], $run['armed'] ?? [], $run['mod_rerolls'] ?? 0, $run['deck']['main'] ?? [], $run['last_result'] ?? null, $run['relics'] ?? [], $run['curses'] ?? [], $run['stamina_max'] ?? 0, $run['charm_st'] ?? [], $run['charm'] ?? null, $run['charm_spare'] ?? null, $run['meta_st'] ?? null, $run['rest_switch'] ?? null, $run['charm_mods'] ?? [], $run['results'] ?? [], $run['draft2'] ?? null, $run['plan']['stops'][intval($run['stop'] ?? 0)]['offer'] ?? null])) {
                $dirty = true;
            }
            return ['success' => true, 'run' => tourRunView($run)];
        });
    }, $body);
}

/**
 * tour_route_pick — choose the next node on the map.
 * Request:  {"run_id": "...", "run_token": "...", "stop": 2, "lane": 1}
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch (no choice is due there), route_invalid
 *
 * A rest stop is used at once. A repeat of a choice that was already applied changes nothing.
 */
function apiTourRoutePick(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        $stop = tourApiInt($body['stop'] ?? null);
        if ($stop === null) {
            throw new TourFail('stage_mismatch');
        }
        tourRunChoose($run, $stop, tourApiInt($body['lane'] ?? null) ?? -1);
    });
}

/**
 * tour_shop_buy — buy one item of the shop the run stands in.
 * Request:  {"run_id": "...", "run_token": "...", "stop": 2, "item": "card0", "replace_index": 17}
 *           item: "card0".."card2" (needs replace_index), "perk0", "perk1", "stamina"
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch, item_invalid, medals_short, replace_invalid
 */
function apiTourShopBuy(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        $item = is_scalar($body['item'] ?? null) ? (string)$body['item'] : '';
        tourRunShopBuy($run, tourApiInt($body['stop'] ?? null) ?? -1, $item, tourApiInt($body['replace_index'] ?? null) ?? -1);
    });
}

/**
 * tour_shop_leave — leave the shop and move on.
 * Request:  {"run_id": "...", "run_token": "...", "stop": 2}
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch
 */
function apiTourShopLeave(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        tourRunShopLeave($run, tourApiInt($body['stop'] ?? null) ?? -1);
    });
}

/**
 * tour_mod_pick — Backstage: take one offered change to a card (or none with card -1) and start the
 * next map.
 * Request:  {"run_id": "...", "run_token": "...", "leg": 0, "card": 1, "choice": 0}
 *           optional "charm": the idol charm to carry on the next map ("" for none); signed-in runs only
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch, pick_invalid, charm_invalid, tour_unavailable
 *
 * A repeat for a map the run has already left changes nothing.
 */
function apiTourModPick(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        $leg = tourApiInt($body['leg'] ?? null);
        if ($leg === null) {
            throw new TourFail('stage_mismatch');
        }
        if ($leg < tourRunLeg($run)) {
            return;
        }
        // "charm": the charm to carry on the next map ("" for none; left out, the charm stays).
        $swap = null;
        $want = is_scalar($body['charm'] ?? null) ? trim((string)$body['charm']) : null;
        $has = tourCharm($run);
        if ($want !== null && $want !== ($has !== null ? $has['id'] : '')) {
            tourRunBackstageCheck($run, $leg);
            $uid = trim((string)($run['uid'] ?? ''));
            if (!tourCharmEarns($run) || $uid === '' || $uid !== trim((string)($GLOBALS['__tcg_tour_viewer'] ?? ''))) {
                throw new TourFail('charm_invalid');
            }
            $swap = ['id' => '', 'lv' => 1];
            $spare = tourMetaSpare($run);
            if ($spare !== null && $want === $spare['id']) {
                // The spare charm is taken up: nothing to ask the account.
                $swap = $spare + ['from_spare' => true];
            } elseif ($want !== '') {
                // Asked while the run is held: a short read of the account, as when a Tour begins.
                $fetched = tourMetaFetch($uid);
                if ($fetched === null) {
                    throw new TourFail('tour_unavailable');
                }
                if (!tourCharmUnlocked($fetched['charms'], $want)) {
                    throw new TourFail('charm_invalid');
                }
                $swap = ['id' => $want, 'lv' => tourCharmLevelFor(intval($fetched['charms']['use'][$want] ?? 0))];
            }
        }
        tourRunModPick($run, $leg, tourApiInt($body['card'] ?? null) ?? -99, tourApiInt($body['choice'] ?? null) ?? -1, tourApiInt($body['relic'] ?? null) ?? 0, $swap);
    });
}

/**
 * tour_mod_reroll — Backstage: spend a reroll for another offer.
 * Request:  {"run_id": "...", "run_token": "...", "leg": 0}
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch, pick_invalid (no reroll left), medals_short
 */
function apiTourModReroll(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        tourRunModReroll($run, tourApiInt($body['leg'] ?? null) ?? -1);
    });
}

/**
 * tour_stop_act — act at a gacha, workshop or event stop.
 * Request:  {"run_id": "...", "run_token": "...", "stop": 3, "act": "gacha_roll"}
 *           act: "gacha_roll"                              roll (the first roll of a stop is free)
 *                "gacha_take" + replace_index              put the rolled card in the deck
 *                "workshop" + card (deck position), choice buy that change for that card
 *                "studio_roll"                             pay to see three other skills
 *                "studio_take" + card (deck position), choice  buy that offered skill for that Member
 *                "draft_reroll"                            other cards at a card offer
 *                "shop_restock"                            other cards, item and upgrades at a shop
 *                "event" + choice (0 or 1)                 choose an option; the run moves on
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch, item_invalid (nothing left to roll or buy), pick_invalid,
 *           medals_short, replace_invalid
 *
 * Gacha and workshop stops are left with tour_shop_leave. A repeat for a stop the run has left
 * changes nothing.
 */
function apiTourStopAct(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        $stop = tourApiInt($body['stop'] ?? null);
        if ($stop === null) {
            throw new TourFail('stage_mismatch');
        }
        $act = is_scalar($body['act'] ?? null) ? (string)$body['act'] : '';
        $choice = tourApiInt($body['choice'] ?? null) ?? -1;
        switch ($act) {
            case 'gacha_roll': tourRunGachaRoll($run, $stop); break;
            case 'gacha_take': tourRunGachaTake($run, $stop, tourApiInt($body['replace_index'] ?? null) ?? -1); break;
            case 'workshop': tourRunWorkshopBuy($run, $stop, tourApiInt($body['card'] ?? null) ?? -1, $choice); break;
            case 'studio_roll': tourRunStudioRoll($run, $stop); break;
            case 'studio_take': tourRunStudioTake($run, $stop, tourApiInt($body['card'] ?? null) ?? -1, $choice); break;
            case 'event': tourRunEventPick($run, $stop, $choice); break;
            // Pillow (charm): sleep through the match about to start; it counts as won.
            case 'charm_skip': tourRunCharmSkip($run, $stop); break;
            // Other cards at a card offer, and other stock at a shop.
            case 'draft_reroll': tourRunDraftReroll($run, $stop); break;
            case 'shop_restock': tourRunShopRestock($run, $stop); break;
            // Second Charm Pocket (permanent upgrade): after a rest, the charm and the spare trade places.
            case 'charm_switch': tourMetaCharmSwitch($run); break;
            default: throw new TourFail('stage_mismatch');
        }
    });
}

/**
 * tour_item_use — set an item against the opponent of the match about to start, or take it back.
 * Request:  {"run_id": "...", "run_token": "...", "stop": 3, "item": "power_cut"}
 * Response: {"success": true, "run": {...}}
 * Failures: run_not_found, stage_mismatch (no match is about to start there), item_invalid
 */
function apiTourItemUse(array $body): array {
    return tourApiStep($body, static function (array &$run) use ($body): void {
        $item = is_scalar($body['item'] ?? null) ? (string)$body['item'] : '';
        tourRunItemToggle($run, tourApiInt($body['stop'] ?? null) ?? -1, $item);
    });
}

/**
 * tour_meta — the signed-in account's Tour Medals and permanent upgrades; with "buy" set, buy the
 * next level of that upgrade first.
 * Request:  {} or {"buy": "rehearsal"}
 * Response: {"success": true, "meta": {"balance": 320, "upgrades": [{"id", "level", "max", "cost", "now", "next"}]}}
 * Failures: sign_in_required, tour_unavailable (the account host did not answer), upgrade_invalid,
 *           upgrade_maxed, medals_short (these three carry "meta" as it stands)
 */
function apiTourMeta(array $body): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body): array {
        $uid = trim((string)($GLOBALS['__tcg_tour_viewer'] ?? ''));
        if ($uid === '') {
            return tourApiFail('sign_in_required');
        }
        $buy = is_scalar($body['buy'] ?? null) ? trim((string)$body['buy']) : '';
        $res = tourMetaCall($buy !== ''
            ? ['op' => 'meta_buy', 'discord_id' => $uid, 'id' => $buy]
            : ['op' => 'meta_get', 'discord_id' => $uid]);
        if (!is_array($res) || !isset($res['success'])) {
            return tourApiFail('tour_unavailable');
        }
        $out = empty($res['success'])
            ? ['success' => false, 'code' => (string)($res['code'] ?? 'tour_unavailable')]
            : ['success' => true];
        if (isset($res['balance'])) {
            $out['meta'] = tourMetaView(intval($res['balance']), tourMetaLevels($res['upgrades'] ?? []));
            // Idol charms: every charm with the account's bond, level and numbers.
            if (is_array($res['charms'] ?? null)) {
                $out['meta']['charms'] = tourCharmAccountView($res['charms']);
            }
            // The starter decks this account has cleared a Tour with.
            if (is_array($res['decks'] ?? null)) {
                $out['meta']['decks'] = array_values(array_filter($res['decks'], 'is_string'));
            }
        }
        return $out;
    }, $body);
}

/**
 * tour_archive: the completed Tours kept for the signed-in account.
 *
 * Request:  {} for the list, {"run": "<run id>"} for one Tour in full
 * Response: {"success": true, "archive": [summary, ...]} or {"success": true, "entry": {...}}
 * Failures: sign_in_required, tour_unavailable (the account host did not answer), run_not_found
 */
function apiTourArchive(array $body): array {
    tcgRateLimitForAction('tour_draft_pick', $body);
    return tourApiGuard(static function () use ($body): array {
        $uid = trim((string)($GLOBALS['__tcg_tour_viewer'] ?? ''));
        if ($uid === '') {
            return tourApiFail('sign_in_required');
        }
        $runId = is_scalar($body['run'] ?? null) ? strtoupper(trim((string)$body['run'])) : '';
        if ($runId !== '' && !tourRunIdValid($runId)) {
            return tourApiFail('run_not_found');
        }
        $res = tourMetaCall($runId !== ''
            ? ['op' => 'archive_get', 'discord_id' => $uid, 'run_id' => $runId]
            : ['op' => 'archive_list', 'discord_id' => $uid]);
        if (!is_array($res) || !isset($res['success'])) {
            return tourApiFail('tour_unavailable');
        }
        if (empty($res['success'])) {
            return tourApiFail((string)($res['code'] ?? 'tour_unavailable'));
        }
        return $runId !== ''
            ? ['success' => true, 'entry' => is_array($res['entry'] ?? null) ? $res['entry'] : null]
            : ['success' => true, 'archive' => array_values(is_array($res['archive'] ?? null) ? $res['archive'] : [])];
    }, $body);
}
