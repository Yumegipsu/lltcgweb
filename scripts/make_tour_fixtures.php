<?php
/**
 * Live Tour: writes real answers of the Tour API functions to tests/fixtures/tour/ as JSON.
 *
 * The fixtures are what scripts/test_tour_client_contract.mjs feeds to client/js/tour-mode.js, so the
 * client is checked against shapes the server really produces. Run this again after any change to
 * what a Tour action answers (tests/Engine/TourClientFixtureTest.php fails when they drift apart):
 *
 *   php -d memory_limit=3G scripts/make_tour_fixtures.php [output dir]
 *
 * Nothing here touches the repo's data/ or games/: everything runs in the temporary directories of
 * the PHPUnit bootstrap, with the local fake login, and rooms are played to their end through
 * handleAction with the helpers of tests/Engine/TourTestKit.php. No request leaves the process.
 *
 * What is changed before writing:
 *  - run_token, player_token and cpu_token are replaced by fixed placeholders;
 *  - room states (room_state_*.json) are cut down to the fields a client reads to recognise a Tour
 *    room, plus "_fixture": the full list of top-level keys the player was sent and every path at
 *    which a key named "rng" was found (there must be none).
 */

$root = dirname(__DIR__);
$outDir = rtrim($argv[1] ?? ($root . '/tests/fixtures/tour'), '/\\');
if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Cannot create $outDir\n");
    exit(1);
}
require $root . '/tests/bootstrap.php';
require_once $root . '/tests/Engine/TourTestKit.php';

$t = new class('fixtures') extends PHPUnit\Framework\TestCase {
    use LLTCG\Tests\Engine\TourTestKit;

    public string $outDir = '';

    private const PLACEHOLDERS = [
        'run_token' => '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a',
        'player_token' => '1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b',
        'cpu_token' => '2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c',
    ];

    private function put(string $name, array $data): void
    {
        foreach (self::PLACEHOLDERS as $key => $value) {
            if (isset($data[$key])) {
                $data[$key] = $value;
            }
        }
        file_put_contents(
            $this->outDir . '/' . $name . '.json',
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
        echo "wrote $name.json\n";
    }

    /** Every path at which a key named $key occurs. */
    private function pathsOfKey(array $node, string $key, string $prefix = ''): array
    {
        $out = [];
        foreach ($node as $k => $v) {
            if ((string)$k === $key) {
                $out[] = $prefix . $k;
            }
            if (is_array($v)) {
                $out = array_merge($out, $this->pathsOfKey($v, $key, $prefix . $k . '.'));
            }
        }
        return $out;
    }

    /** The part of a player's room view that marks it as a Tour room, and what else it was sent. */
    private function roomView(array $start): array
    {
        $view = \filterStateForClient(\loadGame($start['room_id']), $start['room_id'], $start['player_token']);
        $keep = [
            'room_id', 'status', 'turn', 'phase', 'first_player', 'active_player', 'winner', 'end_reason',
            'turn_limit', 'turn_limit_loser', 'tour', 'cpu_solo', 'cpu_difficulty', 'game_mode', 'my_id', 'mode',
        ];
        $out = [];
        foreach ($keep as $key) {
            if (array_key_exists($key, $view)) {
                $out[$key] = $view[$key];
            }
        }
        foreach (['p1', 'p2'] as $pid) {
            $p = $view['players'][$pid] ?? [];
            $out['players'][$pid] = [
                'name' => $p['name'] ?? null,
                'deck_choice' => $p['deck_choice'] ?? null,
                'success_lives' => count($p['success_lives'] ?? []),
                'hand' => count($p['hand'] ?? []),
            ];
        }
        $out['_fixture'] = [
            'top_keys' => array_keys($view),
            'rng_paths' => $this->pathsOfKey($view, 'rng'),
        ];
        return $out;
    }

    public function go(): void
    {
        self::tourBoot();
        $this->tourSignedOut();
        $this->tourFreshIp();
        // A signed-in player (local fake login, test account 1): the body carries the login as the
        // client sends it.
        [$uid] = $this->tourLogin(1);
        \tcgEnsureUser($uid, ['username' => 'LocalDev']);
        $auth = $this->tourActionExtra;

        // ── Failures of tour_new ──
        $good = \tourSeedEncode(1, 'liella', 4242);
        $this->put('fail_deck_required', \apiTourNew(['name' => 'Aki'] + $auth));
        $this->put('fail_seed_invalid', \apiTourNew(['seed' => '1C15-NM'] + $auth));
        $this->put('fail_seed_checksum', \apiTourNew(['seed' => substr($good, 0, -1) . (substr($good, -1) === '2' ? '3' : '2')] + $auth));
        $this->put('fail_seed_version', \apiTourNew(['seed' => '9' . substr($good, 1)] + $auth));

        // ── A signed-in run, from a code, played to the end ──
        $new = \apiTourNew(['seed' => \tourSeedDisplay($good), 'name' => 'Aki'] + $auth);
        $this->put('tour_new', $new);
        $cred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $call = $cred + $auth;
        $this->put('tour_state_ready', \apiTourState($call));
        $this->put('fail_run_not_found', \apiTourState(['run_id' => $cred['run_id'], 'run_token' => str_repeat('0', 32)] + $auth));

        // Stop 0: Sprint.
        $start = \apiTourMatchStart($call + ['name' => 'Aki']);
        $this->put('tour_match_start', $start);
        $this->put('room_state_sprint', $this->roomView($start));
        $this->put('tour_state_match', \apiTourState($call));
        $this->put('fail_stop_in_progress', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 0, 'replace_index' => 0]));
        // The room is busy with another request (its lock cannot be taken): giving up the stop fails.
        $realStore = \tcgResolveGameStore();
        \tcgSetGameStore(new class($realStore) implements \LLTCG\Game\Store\GameStoreInterface {
            public function __construct(private \LLTCG\Game\Store\GameStoreInterface $inner) {}
            public function load(string $roomId): ?array { return $this->inner->load($roomId); }
            public function save(string $roomId, array $state): void { $this->inner->save($roomId, $state); }
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { throw new \Exception('Lock timeout'); }
            public function delete(string $roomId): void { $this->inner->delete($roomId); }
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        });
        try {
            $this->put('fail_room_busy', \apiTourForfeitStop($call + ['stop' => 0, 'attempt' => 0]));
        } finally {
            \tcgSetGameStore($realStore);
        }
        // The run store cannot keep a write: nothing changed, the player can try again.
        $realRuns = \tourRunStore();
        \tourRunSetStore(new class($realRuns) implements \LLTCG\Game\Store\GameStoreInterface {
            public function __construct(private \LLTCG\Game\Store\GameStoreInterface $inner) {}
            public function load(string $roomId): ?array { return $this->inner->load($roomId); }
            public function save(string $roomId, array $state): void {}
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { throw new \Exception('Lock timeout'); }
            public function delete(string $roomId): void {}
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        });
        try {
            $this->put('fail_tour_unavailable', \apiTourState($call));
        } finally {
            \tourRunSetStore($realRuns);
        }
        $this->tourFinishByJudgePick($start);
        $this->put('room_state_sprint_finished', $this->roomView($start));
        // The stop is won and a pick is due: starting a match is refused.
        $this->put('fail_stage_mismatch', \apiTourMatchStart($call));
        $draftState = \apiTourState($call);
        $this->put('tour_state_draft', $draftState);
        $draft = $draftState['run']['draft'];
        $this->put('fail_pick_invalid', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 3, 'replace_index' => $draft['suggest'][0]]));
        $bad = 0;
        while (in_array($bad, $draft['legal'][0], true)) {
            $bad++;
        }
        $this->put('fail_replace_invalid', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 0, 'replace_index' => $bad]));
        $this->put('tour_draft_pick', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 0, 'replace_index' => $draft['suggest'][0]]));

        // Stop 1: Sprint, won; the draft is skipped.
        $this->tourFreshIp();
        $this->tourPlayStop($cred, true);
        $this->put('tour_state_draft_second', \apiTourState($call));
        $this->put('tour_draft_pick_skip', \apiTourDraftPick($call + ['stop' => 1, 'pick' => -1]));

        // Stop 2: Encore, cleared.
        $this->tourFreshIp();
        $start = \apiTourMatchStart($call);
        $this->put('tour_match_start_encore', $start);
        $this->put('room_state_encore', $this->roomView($start));
        $enc = $this->tourRun($cred)['plan']['stops'][2]['encore'];
        $this->tourPlayEncoreLine($start, $this->tourEncoreLines($enc)['solution']);
        $this->put('room_state_encore_cleared', $this->roomView($start));
        $this->put('tour_state_encore_won', \apiTourState($call));
        $this->tourSkipDraft($cred);

        // Stop 3: head start, won.
        $this->tourFreshIp();
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);

        // Stop 4: the last stop, lost once, then won.
        $this->tourFreshIp();
        $start = \apiTourMatchStart($call);
        $this->put('tour_match_start_boss', $start);
        $this->put('room_state_boss', $this->roomView($start));
        $this->tourFinish($start, 'p2');
        $this->put('room_state_boss_lost', $this->roomView($start));
        $this->put('tour_state_boss_retry', \apiTourState($call));
        // A room that finished without the run hearing of it: tour_match_start settles and says so.
        $this->tourFreshIp();
        $start = \apiTourMatchStart($call);
        $this->put('tour_match_start_boss_retry', $start);
        $this->tourDrive($start, 'live_set');
        $this->tourRigSoleLiveWin($start['room_id'], 'p1');
        // Finish it with the run store unreachable for the finish hook, as after a lost request.
        $real = \tourRunStore();
        \tourRunSetStore(new class implements \LLTCG\Game\Store\GameStoreInterface {
            public function load(string $roomId): ?array { throw new \RuntimeException('run store unreachable'); }
            public function save(string $roomId, array $state): void { throw new \RuntimeException('run store unreachable'); }
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { throw new \RuntimeException('run store unreachable'); }
            public function delete(string $roomId): void {}
            public function normalizeRoomId(string $roomId): string { return $roomId; }
        });
        try {
            $this->tourDrive($start);
        } finally {
            \tourRunSetStore($real);
        }
        $this->put('room_state_boss_won', $this->roomView($start));
        $this->put('fail_stop_settled', \apiTourMatchStart($call));
        $this->put('tour_state_cleared', \apiTourState($call));
        $this->put('fail_run_over', \apiTourMatchStart($call));

        // ── A guest run that fails: a stop given up, then two lost stops ──
        $this->tourSignedOut();
        $this->tourFreshIp();
        $new = \apiTourNew(['deck' => 'muse', 'name' => 'Guest']);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->put('tour_new_guest', $new);
        $start = \apiTourMatchStart($gcred);
        $this->put('tour_match_start_guest', $start);
        $this->tourAct($start, 'p1', 'mulligan', ['card_ids' => []]);
        $this->put('tour_state_match_guest', \apiTourState($gcred));
        $this->put('tour_forfeit_stop', \apiTourForfeitStop($gcred));
        $this->tourPlayStop($gcred, false);
        // Stop 2: the Encore, with the Live set but no Member played, so the Live is not cleared.
        $start = $this->tourPlayStop($gcred, false);
        $this->put('room_state_encore_lost', $this->roomView($start));
        $this->put('tour_state_failed', \apiTourState($gcred));

        // ── A guest run that is cleared (no Coins are written for a guest) ──
        $this->tourFreshIp();
        $new = \apiTourNew(['deck' => 'sunshine', 'name' => 'Guest']);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->put('tour_state_cleared_guest', $this->tourPlayRunToClear($gcred));

        // ── A room that is gone, and ending a run early ──
        $this->tourFreshIp();
        $new = \apiTourNew(['deck' => 'hasunosora', 'name' => 'Guest']);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $start = \apiTourMatchStart($gcred);
        \tcgResolveGameStore()->delete($start['room_id']);
        $this->put('tour_state_voided', \apiTourState($gcred));
        \apiTourMatchStart($gcred);
        $this->put('tour_abandon', \apiTourAbandon($gcred));

        // ── The account host's webhook ──
        if (\tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=sample-secret');
        }
        $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = \tcgInternalMatchSecret();
        $body = ['run_id' => '9F2C41A7B3D0', 'discord_id' => '900000000000000002', 'amount' => 260, 'seed' => $good, 'status' => 'cleared', 'stops_won' => 5];
        $this->put('tour_apply_result', ['request' => $body, 'response' => \tcgApiTourApplyResult($body)]);
        $this->put('tour_apply_result_repeat', ['request' => $body, 'response' => \tcgApiTourApplyResult($body)]);
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);

        $this->tourRestoreIp();
    }
};
$t->outDir = $outDir;
$t->go();
