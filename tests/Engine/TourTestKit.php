<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

/**
 * Shared helpers for the Live Tour tests: starting runs through the API functions, driving a Tour
 * room to its end through handleAction with both seat tokens, and putting a seat one Live away from
 * winning so a real finish (third Success Live, end_reason "game") can be reached in a few actions.
 *
 * A run is a path through a seeded map, so the helpers here also walk it: tourWalk takes the run to
 * its next match (choosing lanes, leaving shops), tourNewOnMap gives a real run a map the test lays
 * out itself (tourLayer rows), and tourDoc / tourDocAt make an unsaved run document for the builders.
 */
trait TourTestKit
{
    /** card instance to set as the Live, per room and seat (filled by tourRigSoleLiveWin). */
    private array $tourRigLive = [];
    /** Extra keys sent with every handleAction body (for example auth_token). */
    private array $tourActionExtra = [];

    protected static function tourBoot(): void
    {
        // Stage Rules change opening hands, Energy and costs; the suites that are not about them plan none.
        putenv('TCG_TOUR_RULES=off');
        $root = dirname(__DIR__, 2);
        require_once $root . '/deck_validate.php';
        require_once $root . '/coins.php';
        require_once $root . '/missions.php';
        require_once $root . '/match_bridge.php';
        require_once $root . '/src/Game/Tour/TourApi.php';
        require_once $root . '/tour_payout.php';
        // No Tour test may reach another host: the payout webhook call is replaced for the whole process.
        if (!isset($GLOBALS['__tcg_tour_payout_post'])) {
            $GLOBALS['__tcg_tour_payout_post'] = static function (array $payload): ?array {
                $GLOBALS['__tcg_tour_payout_posts'][] = $payload;
                return null;
            };
        }
    }

    /**
     * A new client address per call: every rate-limit bucket starts empty, and nothing a Tour test
     * does counts against the address the other tests share. tourRestoreIp() puts the old value back.
     */
    protected function tourFreshIp(): void
    {
        if (!array_key_exists('__tour_test_ip_before', $GLOBALS)) {
            $GLOBALS['__tour_test_ip_before'] = $_SERVER['REMOTE_ADDR'] ?? null;
        }
        $n = $GLOBALS['__tour_test_ip'] = intval($GLOBALS['__tour_test_ip'] ?? 0) + 1;
        $_SERVER['REMOTE_ADDR'] = '10.' . (getmypid() % 200 + 1) . '.' . intdiv($n, 250) . '.' . ($n % 250 + 1);
    }

    /** Call from tearDown: the address the test process had before the first tourFreshIp(). */
    protected function tourRestoreIp(): void
    {
        if (!array_key_exists('__tour_test_ip_before', $GLOBALS)) {
            return;
        }
        if ($GLOBALS['__tour_test_ip_before'] === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $GLOBALS['__tour_test_ip_before'];
        }
        unset($GLOBALS['__tour_test_ip_before']);
    }

    protected function tourSignedOut(): void
    {
        unset($_SERVER['HTTP_X_AUTH_TOKEN'], $_SERVER['HTTP_AUTHORIZATION'], $_SESSION['user_id']);
        $this->tourActionExtra = [];
    }

    /** Local fake login token for one of the two local test accounts (slot 1 or 2). */
    protected function tourLogin(int $slot = 1): array
    {
        tcgRequireAuthLoader();
        $user = \tcgLocalDevUserBySlot($slot);
        $token = \tcgLocalIssueToken($user['id']);
        $this->tourActionExtra = ['auth_token' => $token];
        return [$user['id'], $token];
    }

    /** The login fields the helpers add to a request ([] when signed out). */
    protected function tourActionExtraPublic(): array
    {
        return $this->tourActionExtra;
    }

    /**
     * tour_new as the tests want it: a "seed" in the body is the map of a NEW Tour (the code is pinned,
     * the request names only the deck), so the run earns like any new Tour. With "typed" => true the
     * seed is sent as a player would type it in, which starts a run that pays nothing outside itself.
     */
    protected function tourApiNew(array $body): array
    {
        $typed = !empty($body['typed']);
        unset($body['typed']);
        $seed = is_scalar($body['seed'] ?? null) ? (string)$body['seed'] : '';
        if ($typed || $seed === '') {
            return \apiTourNew($body);
        }
        try {
            $decoded = \tourSeedDecode($seed);
            $deck = (string)(\tourPoolLoad(\TOUR_GEN)['starter_order'][$decoded['deck_index']] ?? '');
        } catch (\Throwable $e) {
            return \apiTourNew($body);
        }
        unset($body['seed']);
        \tourRunPinCode($decoded['code']);
        try {
            return \apiTourNew($body + ['deck' => $deck]);
        } finally {
            \tourRunPinCode(null);
        }
    }

    /** @return array{0: array{run_id:string, run_token:string}, 1: array} credentials and the tour_new answer */
    protected function tourNew(array $body): array
    {
        $resp = $this->tourApiNew($body + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_new: ' . json_encode($resp));
        return [['run_id' => $resp['run']['run_id'], 'run_token' => $resp['run_token']], $resp];
    }

    protected function tourStart(array $cred): array
    {
        $resp = \apiTourMatchStart($cred + ['name' => 'Aki'] + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_match_start: ' . json_encode($resp));
        return $resp;
    }

    protected function tourAct(array $start, string $pid, string $type, array $data = []): array
    {
        return \handleAction([
            'room_id' => $start['room_id'],
            'token' => $pid === 'p1' ? $start['player_token'] : $start['cpu_token'],
            'type' => $type,
            'data' => $data,
        ] + $this->tourActionExtra);
    }

    /**
     * Put $winner one Live away from the match win, at the moment the Live set begins: three
     * ability-less Members on its Stage whose hearts (with the known deck top as Yell) pay an
     * ability-less Live in its hand, and exactly two Success Lives. The board is one of the pool's
     * stored Encore boards with its solving Member already played, so the Live is certain to clear.
     */
    protected function tourRigSoleLiveWin(string $roomId, string $winner): void
    {
        $state = \loadGame($roomId);
        $this->assertIsArray($state);
        $this->assertSame('live_set', $state['phase'] ?? null);
        $pool = \tourPoolLoad(1);
        $fb = $pool['groups'][array_key_first($pool['groups'])]['encore_fallback'];
        $all = \tcgLoadCardsData()['cards'];
        $one = function (string $no) use ($all): array {
            $built = \buildDeck($all, [$no]);
            $this->assertCount(1, $built, "card $no");
            return $built[0];
        };
        $w = $state['players'][$winner];
        foreach (['left' => $fb['stage']['left'], 'right' => $fb['stage']['right'], 'center' => $fb['solution']['card']] as $slot => $no) {
            $card = $one($no);
            $card['active'] = true;
            $w['stage'][$slot] = $card;
        }
        $live = $one($fb['live']);
        $w['hand'][] = $live;
        $top = [];
        foreach ($fb['yell_stack'] as $no) {
            $top[] = $one($no);
        }
        $w['main_deck'] = array_merge($top, $w['main_deck']);
        $w['success_lives'] = array_slice($w['success_lives'], 0, 2);
        foreach ($fb['banked'] as $no) {
            if (count($w['success_lives']) < 2) {
                $w['success_lives'][] = $one($no);
            }
        }
        $state['players'][$winner] = $w;
        if ($winner === 'p2') {
            // The opponent wins right here with its Live, also on turn 1.
            $state['tour']['cpu_holds_lives'] = false;
        }
        $state['seq'] = intval($state['seq'] ?? 0) + 1;
        \saveGame($roomId, $state);
        $this->tourRigLive[$roomId][$winner] = $live['instance_id'];
    }

    /**
     * Play a room on through handleAction with both seat tokens: the mulligan (keep), End Main for
     * whoever is active, the Live set (a seat prepared by tourRigSoleLiveWin sets its Live, every other
     * seat sets nothing) and the Live show acknowledgements. Returns when the room is finished or has
     * reached $untilPhase.
     */
    protected function tourDrive(array $start, ?string $untilPhase = null): array
    {
        $roomId = $start['room_id'];
        for ($i = 0; $i < 120; $i++) {
            $s = \loadGame($roomId);
            $this->assertIsArray($s, 'room exists');
            $phase = (string)($s['phase'] ?? '');
            if (($s['status'] ?? '') === 'finished' || ($untilPhase !== null && $phase === $untilPhase)) {
                return $s;
            }
            $this->assertEmpty($s['pending_prompt'] ?? null, 'no prompt is expected on these boards');
            if ($phase === 'setup') {
                // Keep every card. In a Tour room the CPU seat is ready from the start.
                $pid = empty($s['players']['p1']['ready_mulligan']) ? 'p1' : 'p2';
                $this->tourAct($start, $pid, 'mulligan', ['card_ids' => []]);
            } elseif ($phase === 'main_first' || $phase === 'main_second') {
                $this->tourAct($start, (string)$s['active_player'], 'end_main');
            } elseif ($phase === 'live_set') {
                $pid = \currentLiveSetPlayer($s);
                $this->assertNotNull($pid, 'somebody still has to lock in');
                $liveId = $this->tourRigLive[$roomId][$pid] ?? null;
                if ($liveId !== null) {
                    $this->tourAct($start, $pid, 'set_live_cards', ['card_ids' => [$liveId]]);
                }
                $this->tourAct($start, $pid, 'end_live_set');
            } elseif (is_array($s['live_show'] ?? null)) {
                $seq = $s['live_show']['stage_seq'];
                $this->tourAct($start, 'p2', 'live_show_ack', ['stage_seq' => $seq]);
                $this->tourAct($start, 'p1', 'live_show_ack', ['stage_seq' => $seq]);
            } else {
                $this->fail('room is stuck in phase ' . $phase);
            }
        }
        $this->fail('room did not finish');
    }

    /** Finish the open room with the given seat winning by its third Success Live. */
    protected function tourFinish(array $start, string $winner): array
    {
        $s = $this->tourDrive($start, 'live_set');
        $this->assertSame('live_set', $s['phase'] ?? null);
        $this->tourRigSoleLiveWin($start['room_id'], $winner);
        $end = $this->tourDrive($start);
        $this->assertSame($winner, $end['winner'] ?? null);
        $this->assertSame('game', $end['end_reason'] ?? null);
        return $end;
    }

    /**
     * Finish the open room as a win of the player (p1) inside one action: the player has won a Live
     * round with two Lives in storage while holding two Success Lives, the engine asks which one to
     * place, and the answer places the third. The room therefore ends in the action's own finish
     * branch (tourFinish ends it in the heal that runs at the start of the next request).
     */
    protected function tourFinishByJudgePick(array $start): array
    {
        $s = $this->tourDrive($start, 'live_set');
        $this->assertSame('live_set', $s['phase'] ?? null);
        $p = $s['players']['p1'];
        $lives = [];
        foreach ($p['main_deck'] as $i => $card) {
            if (($card['card_type'] ?? '') === 'ライブ' && count($lives) < 4) {
                $lives[$i] = $card;
            }
        }
        $this->assertGreaterThanOrEqual(4, count($lives));
        $p['main_deck'] = array_values(array_diff_key($p['main_deck'], $lives));
        $lives = array_values($lives);
        $p['live_zone'] = [$lives[0], $lives[1]];
        $p['success_lives'] = array_slice(array_merge($p['success_lives'], [$lives[2], $lives[3]]), 0, 2);
        $s['players']['p1'] = $p;
        $s['phase'] = 'live_judge';
        $s['live_attempt'] = ['p1'];
        $s['live_ready'] = ['p1' => true, 'p2' => true];
        unset($s['live_show']);
        $s['_live_judge_ctx'] = [
            'live_winners' => ['p1'],
            'block_tie_success' => false,
            'is_score_tie' => false,
            'success_placed_by' => [],
            'winner_index' => 0,
        ];
        $s = \advanceLiveJudgeWinners($s);
        $this->assertSame('pick_judge_success_live', $s['pending_prompt']['type'] ?? null);
        $this->assertSame('playing', $s['status']);
        \saveGame($start['room_id'], $s);

        $out = $this->tourAct($start, 'p1', 'resolve_prompt', ['card_id' => $lives[0]['instance_id']]);
        $this->assertTrue($out['finished'] ?? false, json_encode($out));
        $this->assertSame('game', $out['end_reason'] ?? null);
        $end = \loadGame($start['room_id']);
        $this->assertSame(['finished', 'p1', 'game'], [$end['status'], $end['winner'], $end['end_reason']]);
        $this->assertCount(3, $end['players']['p1']['success_lives']);
        $this->tourLastOut = $out;
        return $end;
    }

    /** Answer of the last action sent by tourFinishByJudgePick. */
    private array $tourLastOut = [];

    protected function tourRun(array $cred): array
    {
        $run = \tourRunLoad($cred['run_id']);
        $this->assertIsArray($run);
        return $run;
    }

    protected function tourInstanceId(array $cards, string $cardNo): string
    {
        foreach ($cards as $card) {
            if (is_array($card) && ($card['card_no'] ?? '') === $cardNo) {
                return (string)$card['instance_id'];
            }
        }
        $this->fail("card $cardNo not found");
    }

    /** card_no list of a zone. */
    protected function tourNos(array $cards): array
    {
        return array_map(static fn($c) => (string)($c['card_no'] ?? ''), array_values($cards));
    }

    /**
     * Play one Encore line in an open Encore room through handleAction with both tokens.
     * $line = ['play' => null|['card','slot','baton'], 'extras' => [card_no...], 'live' => card_no|null]
     * (live null = no Live is set at all).
     */
    protected function tourPlayEncoreLine(array $start, array $line): array
    {
        $roomId = $start['room_id'];
        $s = \loadGame($roomId);
        if (is_array($line['play'] ?? null)) {
            $slot = $line['play']['slot'];
            $baton = !empty($line['play']['baton']) && !empty($s['players']['p1']['stage'][$slot]);
            $this->tourAct($start, 'p1', 'play_member', [
                'card_id' => $this->tourInstanceId($s['players']['p1']['hand'], $line['play']['card']),
                'slot' => $slot,
                'baton_id' => $baton ? $s['players']['p1']['stage'][$slot]['instance_id'] : null,
            ]);
        }
        $this->tourAct($start, 'p1', 'end_main');
        $s = \loadGame($roomId);
        $this->assertSame('live_set', $s['phase']);
        $this->assertTrue(!empty($s['live_ready']['p2']), 'the CPU is locked in by the server');
        $this->assertSame('p1', $s['active_player']);
        $ids = [];
        if (!empty($line['live'])) {
            $ids[] = $this->tourInstanceId($s['players']['p1']['hand'], $line['live']);
        }
        foreach ($line['extras'] ?? [] as $no) {
            $ids[] = $this->tourInstanceId($s['players']['p1']['hand'], $no);
        }
        if ($ids) {
            $this->tourAct($start, 'p1', 'set_live_cards', ['card_ids' => $ids]);
        }
        $this->tourAct($start, 'p1', 'end_live_set');
        for ($i = 0; $i < 40; $i++) {
            $s = \loadGame($roomId);
            if (($s['status'] ?? '') === 'finished') {
                return $s;
            }
            $show = $s['live_show'] ?? null;
            $this->assertIsArray($show, 'an unfinished Encore is in its Live show');
            $this->assertEmpty($s['pending_prompt'] ?? null);
            $this->tourAct($start, 'p2', 'live_show_ack', ['stage_seq' => $show['stage_seq']]);
            $this->tourAct($start, 'p1', 'live_show_ack', ['stage_seq' => $show['stage_seq']]);
        }
        $this->fail('Encore room did not finish');
    }
    /** The solving line and the two losing lines of an Encore board. */
    protected function tourEncoreLines(array $enc): array
    {
        return [
            'solution' => ['play' => ['card' => $enc['solution']['card'], 'slot' => $enc['solution']['slot'], 'baton' => false], 'extras' => [], 'live' => $enc['live']],
            'passive' => ['play' => null, 'extras' => [], 'live' => $enc['live']],
            'no_live' => ['play' => null, 'extras' => [], 'live' => null],
        ];
    }

    /** Start the run's current stop and finish it as a win (true) or a loss (false) of the player. */
    protected function tourPlayStop(array $cred, bool $win): array
    {
        $run = $this->tourRun($cred);
        $ps = $run['plan']['stops'][$run['stop']];
        $start = $this->tourStart($cred);
        if ($ps['kind'] === 'encore') {
            $lines = $this->tourEncoreLines($ps['encore']);
            $end = $this->tourPlayEncoreLine($start, $win ? $lines['solution'] : $lines['passive']);
            $this->assertSame($win ? 'p1' : 'p2', $end['winner'] ?? null, 'Encore result');
            $this->assertSame($win ? 'game' : 'turn_limit', $end['end_reason'] ?? null);
        } else {
            $this->tourFinish($start, $win ? 'p1' : 'p2');
        }
        return $start;
    }

    /** Lose the stop and move on, also when it could be played again for Tour Medals. */
    protected function tourLoseStop(array $cred): array
    {
        $start = $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        if (\tourRunRetryOpen($run)) {
            $resp = \apiTourForfeitStop($cred + ['stop' => $run['stop'], 'attempt' => $run['attempt']] + $this->tourActionExtra);
            $this->assertTrue($resp['success'] ?? false, 'tour_forfeit_stop: ' . json_encode($resp['code'] ?? null));
        }
        return $start;
    }

    /** Keep the deck at the draft that follows a win. */
    protected function tourSkipDraft(array $cred): array
    {
        $run = $this->tourRun($cred);
        $resp = \apiTourDraftPick($cred + ['stop' => $run['stop'], 'pick' => -1] + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_draft_pick: ' . json_encode($resp));
        return $resp;
    }

    // ── The map ──────────────────────────────────────────────────────────────────────────────

    /** Node kinds a walk steps onto, most wanted first: matches before anything else. */
    protected static function tourMatchesFirst(): array
    {
        return ['sprint', 'head', 'boss', 'encore', 'elite', 'rest', 'shop', 'gacha', 'workshop', 'studio', 'event'];
    }

    /**
     * One row of a layer table with the node kinds fixed (lane 0 first), for a map a test lays out
     * itself. Pass it to tourPlanBuild / tourNewOnMap. $over replaces any field of the row.
     */
    protected static function tourLayer(array $kinds, array $over = []): array
    {
        return $over + [
            'width' => count($kinds), 'fixed' => array_values($kinds), 'venue' => 'hall', 'cpu' => 'easy', 'upgrades' => 0,
            'stage' => [4], 'shape' => ['M', 'M', 'L'], 'band' => [0.10, 0.60], 'coins' => 10, 'medals' => 30,
        ];
    }

    /** $matches matches in a row (Sprints, then the boss), one node per layer, each paying $coins Coins and 30 Medals. */
    protected static function tourLineLayers(int $matches, int $coins = 10): array
    {
        $layers = [];
        for ($i = 0; $i < $matches; $i++) {
            $layers[] = self::tourLayer([$i === $matches - 1 ? 'boss' : 'sprint'], ['coins' => $coins]);
        }
        return $layers;
    }

    /** Node kinds of the map the main fixture run is played on (see tourClassicLayers). */
    protected const TOUR_CLASSIC_MAIN = [['sprint'], ['sprint', 'sprint', 'gacha'], ['rest', 'sprint', 'studio'], ['head', 'studio', 'elite'],
        ['rest', 'head', 'head'], ['shop', 'rest'], ['boss']];

    /**
     * The seven-layer map these fixtures were first written on, with the kind of every node given, so
     * the steps below keep meaning the same stops whatever the real layer table becomes.
     */
    protected static function tourClassicLayers(array $kinds): array
    {
        $rows = [
            ['venue' => 'street', 'cpu' => 'easy', 'upgrades' => 0, 'stage' => [4], 'shape' => ['M', 'M', 'M'], 'band' => [0.30, 0.70], 'coins' => 20, 'medals' => 20],
            ['venue' => 'livehouse', 'cpu' => 'normal', 'upgrades' => 2, 'stage' => [5], 'shape' => ['M', 'M', 'L'], 'band' => [0.25, 0.60], 'coins' => 25, 'medals' => 25],
            ['venue' => 'hall', 'cpu' => 'normal', 'upgrades' => 4, 'stage' => [7], 'shape' => ['M', 'M', 'M'], 'band' => [0.20, 0.55], 'coins' => 30, 'medals' => 30],
            ['venue' => 'arena', 'cpu' => 'normal', 'upgrades' => 6, 'stage' => [7, 4], 'shape' => ['M', 'M', 'L'], 'band' => [0.10, 0.40], 'coins' => 35, 'medals' => 40],
            ['venue' => 'stadium', 'cpu' => 'hard', 'upgrades' => 8, 'stage' => [9, 4], 'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 40, 'medals' => 50],
            ['venue' => 'backstage', 'cpu' => 'normal', 'upgrades' => 0, 'stage' => [], 'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 0, 'medals' => 0],
            ['venue' => 'dome', 'cpu' => 'hard', 'upgrades' => 10, 'stage' => [9, 6], 'shape' => ['M', 'M', 'M'], 'band' => [0.00, 0.25], 'coins' => 110, 'medals' => 100],
        ];
        $out = [];
        foreach ($rows as $i => $row) {
            $out[] = self::tourLayer($kinds[$i], $row);
        }
        return $out;
    }

    /** tour_new for a new Tour with a pinned code, put on a classic map: the answer the client would get. */
    protected function tourNewClassic(array $body, array $kinds): array
    {
        $new = $this->tourApiNew($body);
        $cred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $layers = self::tourClassicLayers($kinds);
        $this->tourPatchRun($cred, static function (array &$run) use ($layers): void {
            $plan = \tourPlanBuild((string)$run['seed'], \tourPoolLoad(1), \tcgLoadCardsData(), $layers);
            $run['plan'] = ['layers' => $plan['layers'], 'stops' => self::tourBlankStops($plan['layers'])];
            $run['path'] = [];
            $run['last_result'] = null;
            \tourRunEnter($run, 0);
        });
        $extra = array_intersect_key($body, ['auth_token' => 1, 'discord_id' => 1]);
        $new['run'] = \apiTourState($cred + $extra)['run'];
        return $new;
    }

    /** The "not chosen yet" rows a run starts with, one per layer. */
    protected static function tourBlankStops(array $layers): array
    {
        return array_map(static fn(int $i): array => ['index' => $i, 'kind' => 'route', 'venue' => ''], array_keys($layers));
    }

    /**
     * tour_new, then the stored run gets a map built from $layers for its own code (everything else
     * in the document is what tour_new wrote). $patch may change the document before the run enters
     * layer 0 again. Returns [credentials, stored run].
     */
    protected function tourNewOnMap(array $body, array $layers, ?callable $patch = null): array
    {
        [$cred] = $this->tourNew($body);
        \tourRunWithLock($cred['run_id'], static function () use ($cred, $layers, $patch): void {
            $run = \tourRunLoad($cred['run_id']);
            $plan = \tourPlanBuild((string)$run['seed'], \tourPoolLoad(1), \tcgLoadCardsData(), $layers);
            $run['plan'] = ['layers' => $plan['layers'], 'stops' => self::tourBlankStops($plan['layers'])];
            $run['path'] = [];
            $run['last_result'] = null;
            if ($patch !== null) {
                $patch($run);
            }
            \tourRunEnter($run, 0);
            \tourRunSave($run);
        });
        return [$cred, $this->tourRun($cred)];
    }

    /** Change the stored run under its lock (a test's shortcut to a state that is slow to play to). */
    protected function tourPatchRun(array $cred, callable $patch): array
    {
        \tourRunWithLock($cred['run_id'], static function () use ($cred, $patch): void {
            $run = \tourRunLoad($cred['run_id']);
            $patch($run);
            \tourRunSave($run);
        });
        return $this->tourRun($cred);
    }

    /**
     * An unsaved run document, as tour_new stores it, for a code and a layer table (default: the
     * real one). It stands before layer 0 with nothing chosen; see tourDocAt.
     */
    protected function tourDoc(string $starter, int $n, ?array $layers = null, string $name = 'Aki'): array
    {
        $code = \tourSeedEncode(1, $starter, $n);
        $plan = \tourPlanBuild($code, \tourPoolLoad(1), \tcgLoadCardsData(), $layers);
        return [
            'v' => 2,
            'run_id' => strtoupper(substr(sha1($code . json_encode($layers)), 0, 12)),
            'token' => 'unused',
            'seq' => 1,
            'status' => 'active',
            'seed' => $code,
            'gen' => 1,
            'uid' => null,
            'name' => $name,
            'starter' => $plan['starter'],
            'group' => $plan['group'],
            'deck_label' => $plan['deck_label'],
            'stamina' => 3,
            'stamina_max' => 3,
            'stop' => 0,
            'attempt' => 0,
            'stage' => 'route',
            'deck' => $plan['deck'],
            'swaps' => [],
            'plan' => ['layers' => $plan['layers'], 'stops' => self::tourBlankStops($plan['layers'])],
            'path' => [],
            'room' => null,
            'results' => [],
            'last_result' => null,
            'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
            'wallet' => ['advance' => 0, 'earned' => 0, 'spent' => 0],
            'bank' => ['amount' => 0, 'granted' => 0, 'balance' => null],
            'perks' => [],
            'meta' => ['rehearsal' => 0, 'stamina' => 0, 'advance' => 0],
            'shop' => null,
        ];
    }

    /** The document standing on the node of $layer in $lane, ready to start (nothing before it is filled in). */
    protected function tourDocAt(array $run, int $layer, int $lane = 0, int $attempt = 0): array
    {
        $node = $run['plan']['layers'][$layer][$lane] ?? null;
        $this->assertIsArray($node, "node $layer-$lane");
        $run['stop'] = $layer;
        $run['attempt'] = $attempt;
        $run['path'][$layer] = $lane;
        $run['plan']['stops'][$layer] = $node;
        $run['stage'] = 'ready';
        return $run;
    }

    /** [layer, lane] of the first node of one of $kinds in a document's map (from layer $from on), or null. */
    protected function tourFindNode(array $run, array $kinds, int $from = 0): ?array
    {
        foreach ($run['plan']['layers'] as $i => $nodes) {
            foreach ($nodes as $lane => $node) {
                if ($i >= $from && in_array($node['kind'], $kinds, true)) {
                    return [$i, $lane];
                }
            }
        }
        return null;
    }

    /** A three-layer table whose middle layer is the Encore (every code then has an Encore node at 1-0). */
    protected static function tourEncoreLayers(): array
    {
        return [self::tourLayer(['sprint']), self::tourLayer(['encore']), self::tourLayer(['boss'])];
    }

    /** tour_route_pick for the layer the run stands on. */
    protected function tourRoute(array $cred, int $lane): array
    {
        $run = $this->tourRun($cred);
        $resp = \apiTourRoutePick($cred + ['stop' => $run['stop'], 'lane' => $lane] + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_route_pick: ' . json_encode(['code' => $resp['code'] ?? null, 'stop' => $run['stop'], 'lane' => $lane]));
        return $resp;
    }

    /** The open lane whose node kind comes first in $prefer (the first open lane when none is listed). */
    protected function tourPickLane(array $run, array $prefer): int
    {
        $stop = intval($run['stop']);
        $options = \tourRunOptions($run, $stop);
        $this->assertNotEmpty($options, 'a route choice has options');
        foreach ($prefer as $kind) {
            foreach ($options as $lane) {
                if ($run['plan']['layers'][$stop][$lane]['kind'] === $kind) {
                    return $lane;
                }
            }
        }
        return $options[0];
    }

    /**
     * Move the run on until it needs a match or is over: at a route choice take the lane $prefer
     * names first, leave every shop. Returns the stored run (stage ready, match, draft or done).
     */
    protected function tourWalk(array $cred, ?array $prefer = null): array
    {
        $prefer ??= self::tourMatchesFirst();
        for ($i = 0; $i < 30; $i++) {
            $run = $this->tourRun($cred);
            $stage = (string)$run['stage'];
            if ($run['status'] !== 'active' || !in_array($stage, ['route', 'shop', 'gacha', 'workshop', 'studio', 'event'], true)) {
                return $run;
            }
            if ($stage === 'route') {
                $this->tourRoute($cred, $this->tourPickLane($run, $prefer));
            } elseif ($stage === 'event') {
                // The second option of every event can always be taken.
                $resp = \apiTourStopAct($cred + ['stop' => $run['stop'], 'act' => 'event', 'choice' => 1] + $this->tourActionExtra);
                $this->assertTrue($resp['success'] ?? false, 'tour_stop_act: ' . json_encode($resp['code'] ?? null));
            } else {
                $resp = \apiTourShopLeave($cred + ['stop' => $run['stop']] + $this->tourActionExtra);
                $this->assertTrue($resp['success'] ?? false, 'tour_shop_leave: ' . json_encode($resp['code'] ?? null));
            }
        }
        $this->fail('the run did not reach a match');
    }

    /**
     * Play a run to its end, winning every match (the last one after one loss, when $bossLoss) and
     * keeping the deck at every draft. Returns the tour_state answer.
     */
    protected function tourPlayRunToClear(array $cred, bool $bossLoss = false, ?array $prefer = null): array
    {
        for ($i = 0; $i < 40; $i++) {
            $this->tourFreshIp();
            $run = $this->tourWalk($cred, $prefer);
            if ($run['status'] !== 'active') {
                break;
            }
            if ($run['stage'] === 'draft') {
                $this->tourSkipDraft($cred);
                continue;
            }
            $this->assertSame('ready', $run['stage']);
            $last = $run['stop'] === count($run['plan']['stops']) - 1;
            if ($last && $bossLoss && $run['attempt'] === 0) {
                $this->tourPlayStop($cred, false);
                $after = $this->tourRun($cred);
                $this->assertSame([$run['stop'], 1, 'ready', 'active'], [$after['stop'], $after['attempt'], $after['stage'], $after['status']]);
                continue;
            }
            $this->tourPlayStop($cred, true);
        }
        $resp = \apiTourState($cred + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false);
        return $resp;
    }

    /** Give up the stop the run is about to start (no room is opened): a loss, one Stamina. */
    protected function tourForfeit(array $cred): array
    {
        $run = $this->tourRun($cred);
        $this->assertSame('ready', $run['stage'], 'only a stop that has not been started is given up this way');
        $resp = \apiTourForfeitStop($cred + ['stop' => $run['stop'], 'attempt' => $run['attempt']] + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_forfeit_stop: ' . json_encode($resp['code'] ?? null));
        $this->assertCount(count($run['results']) + 1, $this->tourRun($cred)['results']);
        return $resp;
    }

    /** A code for $starter whose map, built from $layers, passes $test(edges) (edges[layer][lane] = next lanes). */
    protected function tourCodeWhere(string $starter, array $layers, callable $test): string
    {
        for ($n = 1; $n < 400; $n++) {
            $code = \tourSeedEncode(1, $starter, $n * 7919);
            if ($test(\tourPlanMapEdges($code, $layers))) {
                return $code;
            }
        }
        $this->fail('no code gives the map this test needs');
    }

    /** Coins and Medals of the matches a stored run has won, from the nodes it took. */
    protected function tourWonPay(array $run): array
    {
        $coins = 0;
        $medals = 0;
        foreach ($run['results'] as $res) {
            if (!empty($res['won'])) {
                $coins += intval($run['plan']['stops'][$res['stop']]['pay']['coins']);
                $medals += intval($run['plan']['stops'][$res['stop']]['pay']['medals']);
            }
        }
        return [$coins, $medals];
    }

    /** No answer may hold a key named "ok" or "token"; "player_token" only where it is allowed. */
    protected function tourAssertCleanAnswer(array $resp, bool $allowPlayerToken = false, string $path = ''): void
    {
        foreach ($resp as $key => $val) {
            $here = $path . '/' . $key;
            $this->assertNotSame('ok', $key, $here);
            $this->assertNotSame('token', $key, $here);
            $this->assertNotSame('p1_token', $key, $here);
            if (!$allowPlayerToken || $path !== '') {
                $this->assertNotSame('player_token', $key, $here);
                $this->assertNotSame('cpu_token', $key, $here);
            }
            if (is_array($val)) {
                $this->tourAssertCleanAnswer($val, $allowPlayerToken, $here);
            }
        }
    }
}
