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

    /** tour_route_pick onto a node, checked: the map of the code is what this script was written for. */
    private function step(array $call, int $stop, int $lane, string $kind): array
    {
        $resp = \apiTourRoutePick($call + ['stop' => $stop, 'lane' => $lane]);
        if (empty($resp['success']) || ($resp['run']['map']['layers'][$stop][$lane]['kind'] ?? '') !== $kind) {
            fwrite(STDERR, "Node $stop-$lane is not the $kind this script expects (" . json_encode($resp['code'] ?? ($resp['run']['map']['layers'][$stop][$lane]['kind'] ?? null)) . "). The plan changed: choose the way again.\n");
            exit(1);
        }
        return $resp;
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

        // The account starts from a known state: 1000 Tour Medals, no permanent upgrade.
        require_once dirname(__DIR__) . '/tour_payout.php';
        \tcgTourMetaEnsureSchema();
        \tcgDb()->prepare('INSERT INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, 1000, ?, 0)
            ON CONFLICT(discord_id) DO UPDATE SET balance = 1000, upgrades = excluded.upgrades')->execute([$uid, '{}']);

        // ── Failures of tour_new ──
        $good = \tourSeedEncode(1, 'liella', 4242);
        $this->put('fail_deck_required', $this->tourApiNew(['name' => 'Aki'] + $auth));
        $this->put('fail_seed_invalid', $this->tourApiNew(['seed' => '1C15-NM'] + $auth));
        // A charm the account has not unlocked cannot be taken along.
        \tcgTourCharmEnsureSchema();
        \tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
        $this->put('fail_charm_invalid', $this->tourApiNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kotori'] + $auth));
        $this->put('fail_seed_checksum', $this->tourApiNew(['seed' => substr($good, 0, -1) . (substr($good, -1) === '2' ? '3' : '2')] + $auth));
        $this->put('fail_seed_version', $this->tourApiNew(['seed' => '9' . substr($good, 1)] + $auth));

        // ── A signed-in run, played to the end ──
        // The way taken: 0-0, 1-0, 2-0 (rest), 3-0, 4-0 (rest), 5-0 (shop), 6-0.
        $new = $this->tourNewClassic(['seed' => \tourSeedDisplay($good), 'name' => 'Aki'] + $auth, self::TOUR_CLASSIC_MAIN);
        $this->put('tour_new', $new);
        $cred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $call = $cred + $auth;
        $this->put('tour_state_ready', \apiTourState($call));
        $this->put('fail_run_not_found', \apiTourState(['run_id' => $cred['run_id'], 'run_token' => str_repeat('0', 32)] + $auth));

        // Layer 0: Sprint.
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

        // The way on is chosen on the map: three nodes are open.
        $this->put('tour_state_route', \apiTourState($call));
        $this->put('fail_route_invalid', \apiTourRoutePick($call + ['stop' => 1, 'lane' => 7]));
        $this->put('tour_route_pick', $this->step($call, 1, 0, 'sprint'));

        // Layer 1: Sprint, won; the draft is skipped.
        $this->tourFreshIp();
        $this->tourPlayStop($cred, true);
        $this->put('tour_state_draft_second', \apiTourState($call));
        $this->put('tour_draft_pick_skip', \apiTourDraftPick($call + ['stop' => 1, 'pick' => -1]));

        // Layer 2: a rest stop. Stamina is full, so it gives Tour Medals.
        $this->put('tour_route_pick_rest', $this->step($call, 2, 0, 'rest'));

        // Layer 3: head start, won. Layer 4: another rest stop.
        $this->tourFreshIp();
        $this->step($call, 3, 0, 'head');
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $this->step($call, 4, 0, 'rest');

        // Layer 5: the shop, with 125 Tour Medals in hand.
        $this->tourFreshIp();
        $this->step($call, 5, 0, 'shop');
        $shopState = \apiTourState($call);
        $this->put('tour_state_shop', $shopState);
        // The same shop restocked; the run goes on from before that.
        $asWas = \tourRunLoad($cred['run_id']);
        $this->put('tour_shop_restock', \apiTourStopAct($call + ['stop' => 5, 'act' => 'shop_restock']));
        \tourRunWithLock($cred['run_id'], static function () use ($asWas): void {
            \tourRunSave($asWas);
        });
        $shop = $shopState['run']['shop'];
        $this->put('tour_shop_buy_card', \apiTourShopBuy($call + ['stop' => 5, 'item' => 'card0', 'replace_index' => $shop['cards'][0]['suggest']]));
        $this->put('tour_shop_buy_perk', \apiTourShopBuy($call + ['stop' => 5, 'item' => 'perk0']));
        // Sold already.
        $this->put('fail_item_invalid', \apiTourShopBuy($call + ['stop' => 5, 'item' => 'card0', 'replace_index' => $shop['cards'][0]['suggest']]));
        // Not enough Medals left for the second run upgrade.
        $this->put('fail_medals_short', \apiTourShopBuy($call + ['stop' => 5, 'item' => 'perk1']));
        $this->put('tour_shop_leave', \apiTourShopLeave($call + ['stop' => 5]));

        // Layer 6: the last stop, lost once, then won.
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
        // Past Tours: this completed Tour is the only one the fixture account keeps.
        \tcgTourArchiveEnsureSchema();
        \tcgDb()->prepare('DELETE FROM tcg_tour_archive WHERE discord_id = ? AND run_id <> ?')->execute([$uid, $call['run_id']]);
        $this->put('tour_archive', \apiTourArchive($auth));
        $this->put('tour_archive_one', \apiTourArchive(['run' => $call['run_id']] + $auth));
        $this->put('fail_run_over', \apiTourMatchStart($call));

        // ── A run started from a typed-in code: the code shows, and nothing leaves the run ──
        $this->tourFreshIp();
        $typed = $this->tourApiNew(['seed' => \tourSeedDisplay($good), 'name' => 'Aki', 'typed' => true] + $auth);
        $this->put('tour_new_code', $typed);
        $tcred = ['run_id' => $typed['run']['run_id'], 'run_token' => $typed['run_token']];
        $this->tourPlayStop($tcred, true);
        $this->tourSkipDraft($tcred);
        $this->put('tour_abandon_code', \apiTourAbandon($tcred + $auth));

        // ── The account's Tour Medals and permanent upgrades ──
        $this->tourFreshIp();
        // Shown with no bond towards idol charms, whatever the runs above earned.
        \tcgTourCharmEnsureSchema();
        \tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
        $this->put('tour_meta', \apiTourMeta($auth));
        $this->put('tour_meta_buy', \apiTourMeta(['buy' => 'stamina'] + $auth));
        $this->put('fail_upgrade_maxed', \apiTourMeta(['buy' => 'stamina'] + $auth));

        // ── A guest run with an Encore, cleared (map: sprint / sprint sprint encore / ...) ──
        $this->tourSignedOut();
        $this->tourFreshIp();
        $this->put('fail_sign_in_required', \apiTourMeta([]));
        $encoreCode = \tourSeedEncode(1, 'sunshine', 22);
        $new = $this->tourNewClassic(['seed' => $encoreCode, 'name' => 'Guest'], [['sprint'], ['encore', 'gacha', 'sprint'], ['head', 'shop', 'rest'], ['elite', 'elite', 'workshop'], ['rest', 'elite', 'shop'], ['shop', 'rest'], ['boss']]);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->tourPlayStop($gcred, true);
        $this->tourSkipDraft($gcred);
        $this->step($gcred, 1, 0, 'encore');
        $start = \apiTourMatchStart($gcred);
        $this->put('tour_match_start_encore', $start);
        $this->put('room_state_encore', $this->roomView($start));
        $enc = $this->tourRun($gcred)['plan']['stops'][1]['encore'];
        $this->tourPlayEncoreLine($start, $this->tourEncoreLines($enc)['solution']);
        $this->put('room_state_encore_cleared', $this->roomView($start));
        $this->put('tour_state_encore_won', \apiTourState($gcred));

        // ── A guest run that fails: a stop given up, the Encore missed, one more lost stop ──
        $this->tourFreshIp();
        $new = $this->tourNewClassic(['seed' => $encoreCode, 'name' => 'Guest'], [['sprint'], ['encore', 'gacha', 'sprint'], ['head', 'shop', 'rest'], ['elite', 'elite', 'workshop'], ['rest', 'elite', 'shop'], ['shop', 'rest'], ['boss']]);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->put('tour_new_guest', $new);
        $start = \apiTourMatchStart($gcred);
        $this->put('tour_match_start_guest', $start);
        $this->tourAct($start, 'p1', 'mulligan', ['card_ids' => []]);
        $this->put('tour_state_match_guest', \apiTourState($gcred));
        $this->put('tour_forfeit_stop', \apiTourForfeitStop($gcred));
        // The Encore, with the Live set but no Member played, so the Live is not cleared.
        $this->step($gcred, 1, 0, 'encore');
        $start = $this->tourPlayStop($gcred, false);
        $this->put('room_state_encore_lost', $this->roomView($start));
        $this->step($gcred, 2, 0, 'head');
        $this->tourPlayStop($gcred, false);
        $this->put('tour_state_failed', \apiTourState($gcred));

        // ── A lost stop that can be played again for Tour Medals: offered, paid, passed up ──
        $this->tourFreshIp();
        $new = $this->tourNewClassic(['seed' => $encoreCode, 'name' => 'Guest'], [['sprint'], ['encore', 'gacha', 'sprint'], ['head', 'shop', 'rest'], ['elite', 'elite', 'workshop'], ['rest', 'elite', 'shop'], ['shop', 'rest'], ['boss']]);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->tourPatchRun($gcred, static function (array &$run): void { $run['wallet']['earned'] = 60; });
        $this->tourPlayStop($gcred, false);
        $this->put('tour_state_retry', \apiTourState($gcred));
        $lost = $this->tourRun($gcred);
        $this->put('tour_forfeit_stop_retry', \apiTourForfeitStop($gcred + ['stop' => 0, 'attempt' => 1]));
        // The same run once more from the lost stop, this time paying for another try.
        \tourRunSave($lost);
        $this->put('tour_match_start_retry', \apiTourMatchStart($gcred));

        // ── A guest run that is cleared (nothing is written for a guest) ──
        $this->tourFreshIp();
        $new = $this->tourApiNew(['seed' => \tourSeedEncode(1, 'sunshine', 5), 'name' => 'Guest']);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->put('tour_state_cleared_guest', $this->tourPlayRunToClear($gcred));

        // ── A guest run short of Stamina in a shop, then a room that is gone, and ending a run early ──
        // Map: sprint / sprint gacha shop / sprint head event / shop sprint head / head gacha shop / ...
        $this->tourFreshIp();
        $new = $this->tourNewClassic(['seed' => \tourSeedEncode(1, 'hasunosora', 2), 'name' => 'Guest'], [['sprint'], ['sprint', 'gacha', 'shop'],
            ['sprint', 'head', 'studio'], ['shop', 'elite', 'head'], ['head', 'gacha', 'shop'], ['shop', 'rest'], ['boss']]);
        $gcred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $this->tourPlayStop($gcred, true);
        $this->tourSkipDraft($gcred);
        $this->step($gcred, 1, 0, 'sprint');
        $this->tourPlayStop($gcred, false);
        $this->step($gcred, 2, 0, 'sprint');
        $this->tourPlayStop($gcred, true);
        $this->tourSkipDraft($gcred);
        $this->tourFreshIp();
        $this->step($gcred, 3, 0, 'shop');
        $this->put('tour_shop_buy_stamina', \apiTourShopBuy($gcred + ['stop' => 3, 'item' => 'stamina']));
        \apiTourShopLeave($gcred + ['stop' => 3]);
        $this->step($gcred, 4, 0, 'head');
        $start = \apiTourMatchStart($gcred);
        \tcgResolveGameStore()->delete($start['room_id']);
        $this->put('tour_state_voided', \apiTourState($gcred));
        \apiTourMatchStart($gcred);
        $this->put('tour_abandon', \apiTourAbandon($gcred));

        // ── Backstage: a guest run of three maps (one boss each) clears its first map ──
        $this->tourFreshIp();
        putenv('TCG_TOUR_MAPS=3');
        [$bcred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 7), 'name' => 'Guest'], [self::tourLayer(['boss'])], static function (array &$run): void {
            $run['later'] = [$run['plan']['layers'], $run['plan']['layers']];
            $run['stamina'] = 2;
        });
        putenv('TCG_TOUR_MAPS=1');
        $this->tourPlayStop($bcred, true);
        $this->put('tour_state_backstage', \apiTourState($bcred));
        $this->put('tour_mod_reroll', \apiTourModReroll($bcred + ['leg' => 0]));
        $this->put('tour_mod_pick', \apiTourModPick($bcred + ['leg' => 0, 'card' => 0, 'choice' => 0]));

        // ── The other stops: a guest run on a map of one gacha, workshop, event, elite match and boss ──
        $this->tourFreshIp();
        $stopLayers = [self::tourLayer(['gacha']), self::tourLayer(['workshop']), self::tourLayer(['event']), self::tourLayer(['elite']), self::tourLayer(['boss'])];
        [$scred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 11), 'name' => 'Guest'], $stopLayers, static function (array &$run): void {
            $run['plan']['layers'][2][0]['event'] = ['id' => 'overtime'];
            $run['wallet']['earned'] = 300;
            $run['items'] = ['power_cut'];
        });
        $this->put('tour_state_gacha', \apiTourState($scred));
        $rolled = \apiTourStopAct($scred + ['stop' => 0, 'act' => 'gacha_roll']);
        $this->put('tour_gacha_roll', $rolled);
        $this->put('tour_gacha_take', \apiTourStopAct($scred + ['stop' => 0, 'act' => 'gacha_take', 'replace_index' => $rolled['run']['gacha']['card']['suggest']]));
        \apiTourShopLeave($scred + ['stop' => 0]);
        $work = $this->step($scred, 1, 0, 'workshop');
        $this->put('tour_state_workshop', $work);
        $this->put('tour_workshop_buy', \apiTourStopAct($scred + ['stop' => 1, 'act' => 'workshop', 'card' => $work['run']['workshop']['cards'][0]['index'], 'choice' => 0]));
        \apiTourShopLeave($scred + ['stop' => 1]);
        $this->tourFreshIp();
        $this->put('tour_state_event', $this->step($scred, 2, 0, 'event'));
        $this->put('tour_event_pick', \apiTourStopAct($scred + ['stop' => 2, 'act' => 'event', 'choice' => 0]));
        $this->put('tour_state_items', $this->step($scred, 3, 0, 'elite'));
        $this->put('tour_item_use', \apiTourItemUse($scred + ['stop' => 3, 'item' => 'power_cut']));
        $this->tourFreshIp();
        $this->tourPlayStop($scred, true);
        $this->put('tour_state_elite_won', \apiTourState($scred));

        // ── Relics, a curse, the unit bonus and Spotlight levels: a promoter, then a match ──
        $this->tourFreshIp();
        $relicLayers = [self::tourLayer(['event']), self::tourLayer(['head']), self::tourLayer(['boss'])];
        [$rcred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 13), 'name' => 'Guest', 'spotlight' => ['cpu_up', 'no_retry']], $relicLayers, static function (array &$run): void {
            $run['plan']['layers'][0][0]['event'] = ['id' => 'promoter'];
            $run['relics'] = ['fan_club'];
            $run['set_base'] = 17;
        });
        $this->put('tour_state_promoter', \apiTourState($rcred));
        $this->put('tour_promoter_pick', \apiTourStopAct($rcred + ['stop' => 0, 'act' => 'event', 'choice' => 0]));
        $this->put('tour_state_relics', $this->step($rcred, 1, 0, 'head'));

        // ── A Skill Studio: see three other skills, teach one to a Member, then the match that follows ──
        $this->tourFreshIp();
        $studioLayers = [self::tourLayer(['studio']), self::tourLayer(['head']), self::tourLayer(['boss'])];
        [$gcred] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 17), 'name' => 'Guest'], $studioLayers, static function (array &$run): void {
            $run['wallet']['earned'] = 300;
        });
        $this->put('tour_state_studio', \apiTourState($gcred));
        $rolledStudio = \apiTourStopAct($gcred + ['stop' => 0, 'act' => 'studio_roll']);
        $this->put('tour_studio_roll', $rolledStudio);
        $this->put('tour_studio_take', \apiTourStopAct($gcred + ['stop' => 0, 'act' => 'studio_take', 'card' => $rolledStudio['run']['studio']['cards'][0]['index'], 'choice' => 0]));
        $this->put('tour_studio_leave', \apiTourShopLeave($gcred + ['stop' => 0]));
        $this->put('tour_state_skill', $this->step($gcred, 1, 0, 'head'));

        // ── The account host's webhook ──
        if (\tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=sample-secret');
        }
        $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = \tcgInternalMatchSecret();
        $body = ['run_id' => '9F2C41A7B3D0', 'discord_id' => '900000000000000002', 'amount' => 260, 'medals' => 185, 'seed' => $good, 'status' => 'cleared', 'stops_won' => 6];
        $this->put('tour_apply_result', ['request' => $body, 'response' => \tcgApiTourApplyResult($body)]);
        $this->put('tour_apply_result_repeat', ['request' => $body, 'response' => \tcgApiTourApplyResult($body)]);
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);

        $this->tourRestoreIp();
    }
};
$t->outDir = $outDir;
$t->go();
