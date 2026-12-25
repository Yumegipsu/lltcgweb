<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — a run from the API functions' point of view: the six actions, the settle hook in the
 * match finish paths, the draft, Stamina, the retry of the last stop, and resuming.
 *
 * Rooms are finished through handleAction with the seat tokens tour_match_start hands out.
 */
final class TourRunFlowTest extends TestCase
{
    use TourTestKit;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
    }

    protected function setUp(): void
    {
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    private function fail200(array $resp, string $code): void
    {
        $this->assertFalse($resp['success'] ?? null, json_encode($resp));
        $this->assertSame($code, $resp['code'] ?? null);
        $this->tourAssertCleanAnswer($resp);
    }

    public function testNewRunShape(): void
    {
        [$cred, $resp] = $this->tourNew(['deck' => 'liella', 'name' => 'Aki']);
        $this->assertSame(['success', 'run_token', 'run'], array_keys($resp));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $resp['run_token']);
        $this->tourAssertCleanAnswer($resp);
        $run = $resp['run'];
        $this->assertSame([
            'run_id', 'status', 'seed', 'seed_display', 'gen', 'signed_in', 'mine', 'starter', 'group', 'deck_label',
            'stamina', 'stamina_max', 'stop', 'attempt', 'stage', 'total', 'stops', 'deck', 'swaps', 'draft',
            'room', 'last_result', 'coins', 'created_at', 'updated_at',
        ], array_keys($run));
        $this->assertMatchesRegularExpression('/^[0-9A-F]{12}$/', $run['run_id']);
        $this->assertSame(['active', 'ready', 0, 0, 3, 3, 5, false, 'liella'],
            [$run['status'], $run['stage'], $run['stop'], $run['attempt'], $run['stamina'], $run['stamina_max'], $run['total'], $run['signed_in'], $run['starter']]);
        $this->assertCount(60, $run['deck']['main']);
        $this->assertCount(12, $run['deck']['energy']);
        $this->assertNull($run['draft']);
        $this->assertNull($run['room']);
        $this->assertNull($run['last_result']);
        $this->assertSame(['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null, 'run_cap' => 300], $run['coins']);
        $this->assertSame(['sprint', 'sprint', 'encore', 'head', 'boss'], array_column($run['stops'], 'kind'));
        $this->assertSame(['current', 'locked', 'locked', 'locked', 'locked'], array_column($run['stops'], 'state'));
        $this->assertSame(['index', 'kind', 'venue', 'state', 'cpu_difficulty', 'head', 'opp'], array_keys($run['stops'][0]));
        $this->assertSame(['group', 'starter', 'deck_label', 'aces'], array_keys($run['stops'][0]['opp']));
        $this->assertSame(['index', 'kind', 'venue', 'state'], array_keys($run['stops'][1]), 'a locked stop shows nothing of what is coming');
        // Nothing of the plan (opponent lists, later offers, the Encore answer) is in the view.
        $json = json_encode($resp);
        $this->assertStringNotContainsString('solution', $json);
        $this->assertStringNotContainsString('yell_stack', $json);
        $this->assertStringNotContainsString('"plan"', $json);
        $this->assertStringNotContainsString('"offer"', $json);

        // The same code gives the same run; a code decides the deck by itself.
        [$cred2, $resp2] = $this->tourNew(['seed' => strtolower($run['seed_display']), 'deck' => 'muse']);
        $this->assertNotSame($cred['run_id'], $cred2['run_id']);
        $this->assertSame($run['seed'], $resp2['run']['seed']);
        $this->assertSame('liella', $resp2['run']['starter']);
        $this->assertSame($run['stops'], $resp2['run']['stops']);
        $this->assertSame($this->tourRun($cred)['plan'], $this->tourRun($cred2)['plan']);
    }

    public function testNewRunFailures(): void
    {
        $this->fail200(\apiTourNew([]), 'deck_required');
        $this->fail200(\apiTourNew(['deck' => 'no_such_deck']), 'deck_required');
        $this->fail200(\apiTourNew(['seed' => '!!']), 'seed_invalid');
        $good = \tourSeedEncode(1, 'muse', 77);
        $last = substr($good, -1);
        $bad = substr($good, 0, -1) . ($last === '2' ? '3' : '2');
        $this->fail200(\apiTourNew(['seed' => $bad]), 'seed_checksum');
        $this->fail200(\apiTourNew(['seed' => '9' . substr($good, 1)]), 'seed_version');
    }

    /** Item 22: the finish hook settles the run; tour_state only reports it. */
    public function testWinMovesTheRunToTheDraftThroughTheFinishHook(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki']);
        $start = $this->tourStart($cred);
        $this->tourAssertCleanAnswer($start, true);
        $this->assertSame(
            ['success', 'room_id', 'player_token', 'cpu_token', 'player_id', 'cpu_difficulty', 'run'],
            array_slice(array_keys($start), 0, 7)
        );
        $this->assertSame('p1', $start['player_id']);
        $this->assertSame('easy', $start['cpu_difficulty']);
        $this->assertSame('match', $start['run']['stage']);
        $this->assertSame(['room_id' => $start['room_id'], 'stop' => 0, 'attempt' => 0, 'status' => 'playing'], $start['run']['room']);
        $room = \loadGame($start['room_id']);
        $this->assertSame($cred['run_id'], $room['tour']['run_id']);
        $this->assertSame('p1', \getPlayerIdByToken($room, $start['player_token']));
        $this->assertSame('p2', \getPlayerIdByToken($room, $start['cpu_token']));

        $end = $this->tourFinish($start, 'p1');
        $this->assertCount(3, $end['players']['p1']['success_lives']);

        // No tour_state call has been made: the stored run is already settled.
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'draft', 0, 3], [$run['status'], $run['stage'], $run['stop'], $run['stamina']]);
        $this->assertNull($run['room']);
        $this->assertSame(30, $run['coins']['earned']);
        $this->assertCount(1, $run['results']);
        $this->assertSame(['stop' => 0, 'attempt' => 0, 'kind' => 'sprint', 'won' => true, 'end_reason' => 'game', 'room_id' => $start['room_id']],
            array_intersect_key($run['results'][0], array_flip(['stop', 'attempt', 'kind', 'won', 'end_reason', 'room_id'])));
        $seq = $run['seq'];

        $state = \apiTourState($cred);
        $this->tourAssertCleanAnswer($state);
        $this->assertSame(['success', 'run'], array_keys($state));
        $view = $state['run'];
        $this->assertSame('draft', $view['stage']);
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 30, 'turns' => $end['turn'], 'voided' => false], $view['last_result']);
        $this->assertSame('won', $view['stops'][0]['state']);
        $this->assertSame('locked', $view['stops'][1]['state']);
        $this->assertNull($view['room']);
        $this->assertSame(['stop', 'offer', 'suggest', 'legal'], array_keys($view['draft']));
        $this->assertSame(0, $view['draft']['stop']);
        $this->assertCount(3, $view['draft']['offer']);
        $this->assertSame($seq, $this->tourRun($cred)['seq'], 'tour_state had nothing to write');

        // A second settle of the same finished room changes nothing.
        \tourRunSettleByRoom(\loadGame($start['room_id']));
        $this->assertSame($seq, $this->tourRun($cred)['seq']);
        $this->assertSame(30, $this->tourRun($cred)['coins']['earned']);

        // Starting the next match is refused until the pick is made.
        $this->fail200(\apiTourMatchStart($cred), 'stage_mismatch');
    }

    /**
     * Item 22 again, for a room that ends inside the player's own action (the answer to "which Live to
     * place"): the hook in that action's finish branch settles the run before the action returns.
     */
    public function testWinInsideAnActionSettlesInItsFinishBranch(): void
    {
        [$cred] = $this->tourNew(['deck' => 'liella']);
        $start = $this->tourStart($cred);
        $this->tourFinishByJudgePick($start);
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'draft', 0, 3, 30], [$run['status'], $run['stage'], $run['stop'], $run['stamina'], $run['coins']['earned']]);
        $this->assertNull($run['room']);
        $this->assertSame('game', $run['results'][0]['end_reason']);
        // Late requests for the finished room change nothing.
        $seq = $run['seq'];
        $this->tourAct($start, 'p1', 'resign');
        $this->tourAct($start, 'p1', 'live_show_ack', ['stage_seq' => 0]);
        $this->assertSame($seq, $this->tourRun($cred)['seq']);
        $this->assertSame('p1', \loadGame($start['room_id'])['winner']);
    }

    /** A loss through the finish hook costs one Stamina and moves on. */
    public function testLossCostsOneStaminaAndMovesOn(): void
    {
        [$cred] = $this->tourNew(['deck' => 'sunshine']);
        $start = $this->tourStart($cred);
        $this->tourFinish($start, 'p2');
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'ready', 1, 0, 2], [$run['status'], $run['stage'], $run['stop'], $run['attempt'], $run['stamina']]);
        $this->assertSame(0, $run['coins']['earned']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => false, 'stamina_delta' => -1, 'coins_delta' => 0], array_slice($view['last_result'], 0, 5));
        $this->assertSame(['lost', 'current'], [$view['stops'][0]['state'], $view['stops'][1]['state']]);
        $this->assertNull($view['draft']);
    }

    /** Item 23. */
    public function testDraftPick(): void
    {
        [$cred] = $this->tourNew(['deck' => 'nijigasaki']);
        $this->tourPlayStop($cred, true);
        $before = $this->tourRun($cred);
        $draft = \apiTourState($cred)['run']['draft'];
        $this->assertSame($before['plan']['stops'][0]['offer'], $draft['offer']);
        $map = \tourCardMap();
        foreach ($draft['offer'] as $i => $no) {
            $this->assertNotEmpty($draft['legal'][$i]);
            $this->assertContains($draft['suggest'][$i], $draft['legal'][$i]);
            foreach ($draft['legal'][$i] as $idx) {
                $this->assertSame($map[$no]['card_type'], $map[$before['deck']['main'][$idx]]['card_type']);
            }
        }
        $unchanged = function () use ($cred, $before): void {
            $now = $this->tourRun($cred);
            $this->assertSame($before['deck'], $now['deck']);
            $this->assertSame([$before['stop'], $before['stage'], $before['seq']], [$now['stop'], $now['stage'], $now['seq']]);
            $this->assertSame([], $now['swaps']);
        };
        $liveIndex = null;
        foreach ($before['deck']['main'] as $idx => $no) {
            if (\tourCardIsLive($map[$no] ?? null)) {
                $liveIndex = $idx;
                break;
            }
        }
        $this->assertNotNull($liveIndex);
        $this->assertTrue(\tourCardIsMember($map[$draft['offer'][0]]), 'the first offer after stop 0 is a Member');
        $ok = $draft['suggest'][0];

        foreach ([3, -2, 99, 'x', null] as $badPick) {
            $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => $badPick, 'replace_index' => $ok]);
            $this->fail200($resp, 'pick_invalid');
            $this->assertSame('draft', $resp['run']['stage']);
        }
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 0, 'replace_index' => $ok]), 'pick_invalid');
        foreach ([$liveIndex, -1, 60, 999] as $badIndex) {
            $this->fail200(\apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0, 'replace_index' => $badIndex]), 'replace_invalid');
        }
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0]), 'replace_invalid');
        foreach ([1, 4, 7] as $wrongStop) {
            $this->fail200(\apiTourDraftPick($cred + ['stop' => $wrongStop, 'pick' => 0, 'replace_index' => $ok]), 'stage_mismatch');
        }
        $this->fail200(\apiTourDraftPick($cred + ['pick' => 0, 'replace_index' => $ok]), 'stage_mismatch');
        $unchanged();

        // A legal pick replaces exactly one entry.
        $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0, 'replace_index' => $ok]);
        $this->assertTrue($resp['success']);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $after = $this->tourRun($cred);
        $diff = [];
        foreach ($after['deck']['main'] as $idx => $no) {
            if ($no !== $before['deck']['main'][$idx]) {
                $diff[] = $idx;
            }
        }
        $this->assertSame([$ok], $diff);
        $this->assertSame($draft['offer'][0], $after['deck']['main'][$ok]);
        $this->assertSame($before['deck']['energy'], $after['deck']['energy']);
        $this->assertSame([['stop' => 0, 'in' => $draft['offer'][0], 'out' => $before['deck']['main'][$ok], 'index' => $ok]], $after['swaps']);
        $this->assertSame($after['swaps'], $resp['run']['swaps']);
        $this->assertSame([1, 0, 'ready'], [$after['stop'], $after['attempt'], $after['stage']]);
        $this->assertNull($resp['run']['draft']);
        $check = \tcgValidateDeckLists($after['deck']['main'], $after['deck']['energy'], $map, null);
        $this->assertTrue($check['valid'], json_encode($check['errors'] ?? null));

        // The same request again: success, nothing changes.
        $again = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0, 'replace_index' => $ok]);
        $this->assertTrue($again['success']);
        $now = $this->tourRun($cred);
        $this->assertSame($after['deck'], $now['deck']);
        $this->assertSame($after['swaps'], $now['swaps']);
        $this->assertSame([$after['stop'], $after['stage'], $after['seq']], [$now['stop'], $now['stage'], $now['seq']]);

        // A pick for the stop that has not been won yet.
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 1, 'pick' => 0, 'replace_index' => $ok]), 'stage_mismatch');
        $start = $this->tourStart($cred);
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 1, 'pick' => 0, 'replace_index' => $ok]), 'stop_in_progress');
        $this->assertSame('match', $this->tourRun($cred)['stage']);

        // Skip: the run moves on with the deck as it is. The second offer ends with a Live.
        $this->tourFinish($start, 'p1');
        $draft1 = \apiTourState($cred)['run']['draft'];
        $this->assertSame(1, $draft1['stop']);
        $this->assertTrue(\tourCardIsLive($map[$draft1['offer'][2]]));
        $this->assertNotContains($ok, [$draft1['suggest'][0], $draft1['suggest'][1]], 'a drafted card is never the suggested card to replace');
        $skip = \apiTourDraftPick($cred + ['stop' => 1, 'pick' => -1, 'replace_index' => 5]);
        $this->assertTrue($skip['success']);
        $end = $this->tourRun($cred);
        $this->assertSame($after['deck'], $end['deck']);
        $this->assertCount(1, $end['swaps']);
        $this->assertSame([2, 'ready'], [$end['stop'], $end['stage']]);
    }

    /** Item 24, first part. */
    public function testThreeLostStopsFailTheRun(): void
    {
        [$cred] = $this->tourNew(['deck' => 'hasunosora']);
        foreach ([2, 1] as $left) {
            $this->tourFreshIp();
            $this->tourPlayStop($cred, false);
            $run = $this->tourRun($cred);
            $this->assertSame(['active', 'ready', $left], [$run['status'], $run['stage'], $run['stamina']]);
        }
        $this->assertSame('encore', $this->tourRun($cred)['plan']['stops'][2]['kind']);
        // The third loss is the Encore missed at the turn limit.
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame(['failed', 'done', 0, 2], [$run['status'], $run['stage'], $run['stamina'], $run['stop']]);
        $this->assertSame('turn_limit', $run['results'][2]['end_reason']);
        $this->assertSame('guest', $run['coins']['state']);

        $view = \apiTourState($cred)['run'];
        $this->assertSame(['lost', 'lost', 'lost', 'locked', 'locked'], array_column($view['stops'], 'state'));
        $this->assertNull($view['room']);
        $this->assertNull($view['draft']);
        $this->fail200(\apiTourMatchStart($cred), 'run_over');
        $this->fail200(\apiTourForfeitStop($cred), 'run_over');
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 2, 'pick' => -1]), 'stage_mismatch');
        $over = \apiTourAbandon($cred);
        $this->assertTrue($over['success']);
        $this->assertSame('failed', $over['run']['status'], 'a finished run stays what it was');
    }

    /**
     * Items 24 (second part) and 27: a whole guest run. Every stop is won, the last one after one loss.
     */
    public function testGuestRunToTheEnd(): void
    {
        $hasDb = extension_loaded('pdo_sqlite');
        $count = static fn(string $sql): int => intval(\tcgDb()->query($sql)->fetchColumn());
        if ($hasDb) {
            $usersBefore = $count('SELECT COUNT(*) FROM tcg_users');
            $grantsBefore = $count('SELECT COUNT(*) FROM tcg_coin_grants');
        }

        [$cred] = $this->tourNew(['deck' => 'liella', 'name' => 'Aki']);
        $final = $this->tourPlayRunToClear($cred, true)['run'];

        $this->assertSame(['cleared', 'done', 4, 1, 2], [$final['status'], $final['stage'], $final['stop'], $final['attempt'], $final['stamina']]);
        $this->assertSame(['won', 'won', 'won', 'won', 'won'], array_column($final['stops'], 'state'));
        $this->assertSame(['earned' => 260, 'state' => 'guest', 'granted' => 0, 'capped' => false, 'balance' => null, 'run_cap' => 300], $final['coins']);
        $this->assertFalse($final['signed_in']);
        $this->assertNull($final['room']);
        $this->assertNull($final['draft']);
        $this->assertSame(['stop' => 4, 'kind' => 'boss', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 120], array_slice($final['last_result'], 0, 5));

        $run = $this->tourRun($cred);
        $this->assertSame([true, true, true, true, false, true], array_column($run['results'], 'won'));
        $this->assertSame([0, 1, 2, 3, 4, 4], array_column($run['results'], 'stop'));
        $this->assertSame([0, 0, 0, 0, 0, 1], array_column($run['results'], 'attempt'));
        $this->assertSame('game', $run['results'][2]['end_reason'], 'the Encore was cleared by its Live');
        $this->fail200(\apiTourMatchStart($cred), 'run_over');

        if ($hasDb) {
            $this->assertSame($usersBefore, $count('SELECT COUNT(*) FROM tcg_users'), 'a guest run creates no account row');
            $this->assertSame($grantsBefore, $count('SELECT COUNT(*) FROM tcg_coin_grants'), 'a guest run writes no grant');
        }
    }

    /** The last stop is played again after a loss, with a different seeded opening. */
    public function testBossRetryView(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        \tourRunWithLock($cred['run_id'], static function () use ($cred): void {
            $run = \tourRunLoad($cred['run_id']);
            $run['stop'] = 4;
            \tourRunSave($run);
        });
        $first = $this->tourStart($cred);
        $this->assertSame('hard', $first['cpu_difficulty']);
        $opening = $this->tourNos(\loadGame($first['room_id'])['players']['p1']['hand']);
        $this->tourFinish($first, 'p2');
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 4, 1, 2], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $boss = $view['stops'][4];
        $this->assertSame('current', $boss['state']);
        $this->assertSame(1, $boss['attempts_lost']);
        $this->assertSame(['p1' => 0, 'p2' => 1], $boss['head']);
        $this->assertSame(['stage_card', 'extra_energy'], array_keys($boss['boss']));
        $this->assertSame(['stop' => 4, 'kind' => 'boss', 'won' => false, 'stamina_delta' => -1], array_slice($view['last_result'], 0, 4));

        $second = $this->tourStart($cred);
        $this->assertNotSame($first['room_id'], $second['room_id']);
        $room = \loadGame($second['room_id']);
        $this->assertSame(1, $room['tour']['attempt']);
        $this->assertNotSame($opening, $this->tourNos($room['players']['p1']['hand']));
    }

    /** Item 25. */
    public function testMatchStartResumesAndRebuildsALostRoom(): void
    {
        [$cred] = $this->tourNew(['deck' => 'superstar_cheer']);
        $first = $this->tourStart($cred);
        $again = $this->tourStart($cred);
        $this->assertSame([$first['room_id'], $first['player_token'], $first['cpu_token']], [$again['room_id'], $again['player_token'], $again['cpu_token']]);
        $this->assertSame($first['run']['updated_at'], $again['run']['updated_at']);

        $old = \loadGame($first['room_id']);
        $order = fn(array $room): array => [
            $this->tourNos($room['players']['p1']['hand']),
            $this->tourNos($room['players']['p1']['main_deck']),
            $this->tourNos($room['players']['p1']['energy_deck']),
            $this->tourNos($room['players']['p1']['success_lives']),
            $this->tourNos($room['players']['p2']['hand']),
            $this->tourNos($room['players']['p2']['main_deck']),
            $this->tourNos($room['players']['p2']['energy_deck']),
            $this->tourNos($room['players']['p2']['success_lives']),
            $room['first_player'],
        ];

        // The room disappears (expired or lost with the store).
        \tcgResolveGameStore()->delete($first['room_id']);
        $this->assertNull(\loadGame($first['room_id']));
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 0, 0, 3], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => false, 'stamina_delta' => 0, 'coins_delta' => 0, 'turns' => 0, 'voided' => true], $view['last_result']);
        $this->assertNull($view['room']);

        $new = $this->tourStart($cred);
        $this->assertNotSame($first['room_id'], $new['room_id']);
        $this->assertSame($order($old), $order(\loadGame($new['room_id'])), 'the stop starts over with the same opening');
        $run = $this->tourRun($cred);
        $this->assertSame([3, 0, 0, 'match'], [$run['stamina'], $run['stop'], $run['attempt'], $run['stage']]);
        $this->assertSame([], $run['results']);

        // Lost again, this time without a tour_state call in between: tour_match_start voids and rebuilds.
        \tcgResolveGameStore()->delete($new['room_id']);
        $third = $this->tourStart($cred);
        $this->assertNotSame($new['room_id'], $third['room_id']);
        $this->assertSame($order($old), $order(\loadGame($third['room_id'])));
        $this->assertSame(3, $this->tourRun($cred)['stamina']);
    }

    /** A room that finished while the finish hook could not reach the run is settled by the next call. */
    public function testFinishedRoomIsSettledByTheNextCall(): void
    {
        foreach (['state', 'match_start', 'draft_pick'] as $via) {
            $this->tourFreshIp();
            [$cred] = $this->tourNew(['deck' => 'muse']);
            $start = $this->tourStart($cred);
            // Finish the room behind the run's back.
            $room = \loadGame($start['room_id']);
            $room['status'] = 'finished';
            $room['winner'] = 'p1';
            $room['end_reason'] = 'game';
            $room['seq']++;
            \saveGame($start['room_id'], $room);
            $this->assertSame('match', $this->tourRun($cred)['stage']);

            if ($via === 'state') {
                $resp = \apiTourState($cred);
                $this->assertTrue($resp['success']);
                $this->assertSame('draft', $resp['run']['stage']);
            } elseif ($via === 'match_start') {
                $resp = \apiTourMatchStart($cred);
                $this->fail200($resp, 'stop_settled');
                $this->assertSame('draft', $resp['run']['stage']);
                $this->assertTrue($resp['run']['last_result']['won']);
            } else {
                $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => -1]);
                $this->assertTrue($resp['success'], json_encode($resp));
                $this->assertSame([1, 'ready'], [$resp['run']['stop'], $resp['run']['stage']]);
            }
            $run = $this->tourRun($cred);
            $this->assertCount(1, $run['results'], $via);
            $this->assertSame(30, $run['coins']['earned'], $via);
        }
    }

    /** Item 26, first part. */
    public function testForfeitCostsExactlyOneStamina(): void
    {
        [$cred] = $this->tourNew(['deck' => 'nijigasaki_cheer']);
        $start = $this->tourStart($cred);
        $this->tourAct($start, 'p1', 'mulligan', ['card_ids' => []]);

        $resp = \apiTourForfeitStop($cred);
        $this->assertTrue($resp['success'], json_encode($resp));
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $this->assertSame([2, 1, 'ready', 'active'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage'], $resp['run']['status']]);
        $room = \loadGame($start['room_id']);
        $this->assertSame(['finished', 'p2', 'resign', 'p1'], [$room['status'], $room['winner'], $room['end_reason'], $room['resigned_by']]);
        $this->assertSame('resign', $this->tourRun($cred)['results'][0]['end_reason']);

        // Again, and again with the stop that was given up named: nothing more is lost.
        foreach ([[], ['stop' => 0, 'attempt' => 0]] as $extra) {
            $resp = \apiTourForfeitStop($cred + $extra);
            $this->assertTrue($resp['success']);
            $this->assertSame([2, 1, 'ready'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage']]);
        }
        $this->assertCount(1, $this->tourRun($cred)['results']);

        // A stop that was not started is given up only when the request names it.
        $resp = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertTrue($resp['success']);
        $this->assertSame([1, 2, 'ready'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage']]);
        $this->assertSame('forfeit', $this->tourRun($cred)['results'][1]['end_reason']);
        $resp = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertSame(1, $resp['run']['stamina'], 'the same request again changes nothing');
    }

    /** Ending the run early: the open room is resigned but not counted, earned Coins are kept. */
    public function testAbandon(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $start = $this->tourStart($cred);

        $resp = \apiTourAbandon($cred);
        $this->assertTrue($resp['success']);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['abandoned', 'done', 3, 1], [$resp['run']['status'], $resp['run']['stage'], $resp['run']['stamina'], $resp['run']['stop']]);
        $this->assertSame(30, $resp['run']['coins']['earned']);
        $this->assertSame('guest', $resp['run']['coins']['state']);
        $this->assertNull($resp['run']['room']);
        $room = \loadGame($start['room_id']);
        $this->assertSame(['finished', 'p2', 'resign'], [$room['status'], $room['winner'], $room['end_reason']]);
        $run = $this->tourRun($cred);
        $this->assertCount(1, $run['results'], 'the resigned room is not a lost stop');
        $this->assertSame(3, $run['stamina']);

        $again = \apiTourAbandon($cred);
        $this->assertTrue($again['success']);
        $this->assertSame('abandoned', $again['run']['status']);
        $this->fail200(\apiTourMatchStart($cred), 'run_over');
        $this->fail200(\apiTourForfeitStop($cred), 'run_over');
    }

    /** Item 26, second part. */
    public function testWrongRunSecretIsRunNotFoundForEveryAction(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $before = $this->tourRun($cred);
        $bodies = [
            ['run_id' => $cred['run_id'], 'run_token' => str_repeat('0', 32)],
            ['run_id' => $cred['run_id'], 'run_token' => ''],
            ['run_id' => $cred['run_id']],
            // The login field must never be read as the run secret.
            ['run_id' => $cred['run_id'], 'token' => $cred['run_token']],
            ['run_id' => 'FFFFFFFFFFFF', 'run_token' => $cred['run_token']],
            ['run_id' => '../' . $cred['run_id'], 'run_token' => $cred['run_token']],
            ['run_id' => ['x'], 'run_token' => ['y']],
            [],
        ];
        foreach ($bodies as $body) {
            foreach (['apiTourState', 'apiTourMatchStart', 'apiTourForfeitStop', 'apiTourAbandon'] as $fn) {
                $resp = $fn($body);
                $this->fail200($resp, 'run_not_found');
                $this->assertArrayNotHasKey('run', $resp, $fn);
            }
            $this->fail200(\apiTourDraftPick($body + ['stop' => 0, 'pick' => -1]), 'run_not_found');
        }
        $after = $this->tourRun($cred);
        $this->assertSame($before, $after, 'nothing was changed');
        $this->assertTrue(\apiTourState($cred)['success']);
    }

    /** Own rate-limit buckets: starting matches does not use up create_room, and each action has a limit. */
    public function testRateLimits(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        for ($i = 0; $i < 19; $i++) {
            $this->assertTrue(\apiTourNew(['deck' => 'muse'])['success']);
        }
        try {
            \apiTourNew(['deck' => 'muse']);
            $this->fail('the 21st run from one address is refused');
        } catch (\Exception $e) {
            $this->assertSame(429, $e->getCode());
        }
        // The other buckets are untouched by that.
        $this->assertTrue(\apiTourState($cred)['success']);
        $this->tourStart($cred);
        \tcgRateLimitForAction('create_room');
        $this->addToAssertionCount(1);
    }
}
