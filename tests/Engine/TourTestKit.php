<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

/**
 * Shared helpers for the Live Tour tests: starting runs through the API functions, driving a Tour
 * room to its end through handleAction with both seat tokens, and putting a seat one Live away from
 * winning so a real finish (third Success Live, end_reason "game") can be reached in a few actions.
 */
trait TourTestKit
{
    /** card instance to set as the Live, per room and seat (filled by tourRigSoleLiveWin). */
    private array $tourRigLive = [];
    /** Extra keys sent with every handleAction body (for example auth_token). */
    private array $tourActionExtra = [];

    protected static function tourBoot(): void
    {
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

    /** @return array{0: array{run_id:string, run_token:string}, 1: array} credentials and the tour_new answer */
    protected function tourNew(array $body): array
    {
        $resp = \apiTourNew($body + $this->tourActionExtra);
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

    /** Keep the deck at the draft that follows a win. */
    protected function tourSkipDraft(array $cred): array
    {
        $run = $this->tourRun($cred);
        $resp = \apiTourDraftPick($cred + ['stop' => $run['stop'], 'pick' => -1] + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false, 'tour_draft_pick: ' . json_encode($resp));
        return $resp;
    }

    /** Win every stop of a new run (the last one after one loss, when $bossLoss) and return tour_state. */
    protected function tourPlayRunToClear(array $cred, bool $bossLoss = false): array
    {
        for ($stop = 0; $stop < 5; $stop++) {
            $this->tourFreshIp();
            $run = $this->tourRun($cred);
            $this->assertSame($stop, $run['stop']);
            $this->assertSame('ready', $run['stage']);
            if ($stop === 4 && $bossLoss) {
                $this->tourPlayStop($cred, false);
                $run = $this->tourRun($cred);
                $this->assertSame([4, 1, 'ready', 'active'], [$run['stop'], $run['attempt'], $run['stage'], $run['status']]);
            }
            $this->tourPlayStop($cred, true);
            if ($stop < 4) {
                $this->assertSame('draft', $this->tourRun($cred)['stage']);
                $this->tourSkipDraft($cred);
            }
        }
        $resp = \apiTourState($cred + $this->tourActionExtra);
        $this->assertTrue($resp['success'] ?? false);
        return $resp;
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
