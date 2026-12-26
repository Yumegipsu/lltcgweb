<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use LLTCG\Tests\Engine\TourTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour — paying a finished run: once per run, capped per run and per account per 24 hours, only
 * for a signed-in run, through the secret-gated webhook when the match host is not the account host.
 */
final class TourPayoutTest extends TestCase
{
    use TourTestKit;

    private string $uid = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
        $this->uid = 'test_tour_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->uid, ['username' => 'Tour Payout']);
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    private function runId(): string
    {
        return strtoupper(bin2hex(random_bytes(6)));
    }

    private function grant(string $runId, string $uid): ?array
    {
        $stmt = tcgDb()->prepare('SELECT amount, created_at FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
        $stmt->execute(['TOUR' . $runId, $uid]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? ['amount' => intval($row['amount']), 'created_at' => intval($row['created_at'])] : null;
    }

    private function grantCount(string $uid): int
    {
        $stmt = tcgDb()->prepare("SELECT COUNT(*) FROM tcg_coin_grants WHERE room_id LIKE 'TOUR%' AND discord_id = ?");
        $stmt->execute([$uid]);
        return intval($stmt->fetchColumn());
    }

    /** Item 29, first part. */
    public function testPaysOncePerRun(): void
    {
        $runId = $this->runId();
        $before = tcgGetCoins($this->uid);
        $first = tcgTourApplyPayout($runId, $this->uid, 260);
        $this->assertSame(['granted' => 260, 'already' => false, 'capped' => false, 'balance' => $before + 260, 'medals_granted' => 0, 'medals_balance' => 0], $first);
        $this->assertSame($before + 260, tcgGetCoins($this->uid));
        $this->assertSame(260, $this->grant($runId, $this->uid)['amount']);

        foreach ([260, 30, 300, 0] as $amount) {
            $again = tcgTourApplyPayout($runId, $this->uid, $amount);
            $this->assertTrue($again['already']);
            $this->assertSame(260, $again['granted'], 'the stored amount is reported');
            $this->assertSame($before + 260, $again['balance']);
        }
        $this->assertSame($before + 260, tcgGetCoins($this->uid));
        $this->assertSame(1, $this->grantCount($this->uid));
        // The run id is matched whatever its case.
        $this->assertTrue(tcgTourApplyPayout(strtolower($runId), $this->uid, 260)['already']);

        // Another account is another grant.
        $other = 'test_tour_' . bin2hex(random_bytes(4));
        $res = tcgTourApplyPayout($runId, $other, 30);
        $this->assertSame([30, false], [$res['granted'], $res['already']]);
        $this->assertSame(30, tcgGetCoins($other), 'the account row is created when needed');
    }

    /** Item 29: the per-run cap. */
    public function testAmountAboveTheRunCapIsClamped(): void
    {
        $this->assertSame(600, TOUR_COIN_RUN_CAP);
        $this->assertSame(600, TOUR_COIN_DAY_CAP);
        // One node per layer is won at most: the best-paying path stays under the run cap.
        $this->assertSame(260, array_sum(array_column(TOUR_PLAN_LAYERS, 'coins')), 'a full run stays under the run cap');
        $before = tcgGetCoins($this->uid);
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 100000);
        $this->assertSame(['granted' => 600, 'already' => false, 'capped' => false, 'balance' => $before + 600], array_slice($res, 0, 4, true));
        $res = tcgTourApplyPayout($this->runId(), $this->uid, -50);
        $this->assertSame([0, false, false, $before + 600], [$res['granted'], $res['already'], $res['capped'], $res['balance']]);
    }

    /** Item 29: the 24-hour cap. */
    public function testDailyCap(): void
    {
        $before = tcgGetCoins($this->uid);
        $runs = [$this->runId(), $this->runId(), $this->runId(), $this->runId()];
        $a = tcgTourApplyPayout($runs[0], $this->uid, 260);
        $b = tcgTourApplyPayout($runs[1], $this->uid, 260);
        $c = tcgTourApplyPayout($runs[2], $this->uid, 260);
        $d = tcgTourApplyPayout($runs[3], $this->uid, 260);
        $this->assertSame([260, false], [$a['granted'], $a['capped']]);
        $this->assertSame([260, false], [$b['granted'], $b['capped']]);
        $this->assertSame([80, true], [$c['granted'], $c['capped']], 'the third run gets what is left of 600');
        $this->assertSame([0, true], [$d['granted'], $d['capped']]);
        $this->assertSame($before + 600, tcgGetCoins($this->uid));
        $this->assertSame($before + 600, $d['balance']);
        // A run that was paid nothing is still recorded, so it cannot be paid later.
        $this->assertSame(0, $this->grant($runs[3], $this->uid)['amount']);
        $again = tcgTourApplyPayout($runs[3], $this->uid, 260);
        $this->assertSame([0, true, true], [$again['granted'], $again['already'], $again['capped']]);
        $again = tcgTourApplyPayout($runs[2], $this->uid, 260);
        $this->assertSame([80, true, true], [$again['granted'], $again['already'], $again['capped']]);

        // The window rolls: grants older than 24 hours no longer count.
        tcgDb()->prepare("UPDATE tcg_coin_grants SET created_at = ? WHERE discord_id = ? AND room_id IN (?, ?)")
            ->execute([time() - 86400 - 60, $this->uid, 'TOUR' . $runs[0], 'TOUR' . $runs[1]]);
        $e = tcgTourApplyPayout($this->runId(), $this->uid, 260);
        $this->assertSame([260, false], [$e['granted'], $e['capped']]);

        // Coins from ordinary matches do not use up the Tour cap, and the cap is per account.
        tcgDb()->prepare('INSERT INTO tcg_coin_grants (room_id, discord_id, amount, created_at) VALUES (?, ?, ?, ?)')
            ->execute(['ABCD1234', $this->uid, 5000, time()]);
        $f = tcgTourApplyPayout($this->runId(), $this->uid, 100);
        $this->assertSame([100, false], [$f['granted'], $f['capped']]);
        $other = 'test_tour_' . bin2hex(random_bytes(4));
        $this->assertSame(260, tcgTourApplyPayout($this->runId(), $other, 260)['granted']);
    }

    public function testBadArgumentsAreRejected(): void
    {
        foreach ([['', $this->uid], ['!!!', $this->uid], [$this->runId(), ''], [$this->runId(), '   ']] as [$runId, $uid]) {
            try {
                tcgTourApplyPayout($runId, $uid, 100);
                $this->fail('expected a rejection');
            } catch (\Exception $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
    }

    /** What tcgTourPostPayout records for the cases that never reach the database. */
    public function testGuestAndEmptyRunsAreNotPaid(): void
    {
        $users = intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_users')->fetchColumn());
        $grants = intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_coin_grants')->fetchColumn());

        $run = ['run_id' => $this->runId(), 'uid' => null, 'status' => 'cleared', 'coins' => ['earned' => 260, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null]];
        tcgTourPostPayout($run);
        $this->assertSame(['earned' => 260, 'state' => 'guest', 'granted' => 0, 'capped' => false, 'balance' => null], $run['coins']);

        $run = ['run_id' => $this->runId(), 'uid' => $this->uid, 'status' => 'failed', 'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null]];
        tcgTourPostPayout($run);
        $this->assertSame('none', $run['coins']['state']);
        $this->assertNull($this->grant($run['run_id'], $this->uid));

        $this->assertSame($users, intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_users')->fetchColumn()));
        $this->assertSame($grants, intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_coin_grants')->fetchColumn()));
    }

    /** Item 30, and the webhook's answer. */
    public function testWebhookNeedsTheInternalSecret(): void
    {
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        $secret = tcgInternalMatchSecret();
        $this->assertNotSame('', $secret);
        $runId = $this->runId();
        $body = ['run_id' => $runId, 'discord_id' => $this->uid, 'amount' => 260, 'seed' => '1C15NM77', 'status' => 'cleared', 'stops_won' => 5];
        $before = tcgGetCoins($this->uid);

        foreach ([null, '', 'wrong-' . $secret, substr($secret, 0, -1)] as $header) {
            unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
            if ($header !== null) {
                $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $header;
            }
            try {
                tcgApiTourApplyResult($body);
                $this->fail('the webhook must refuse a request without the secret');
            } catch (\Exception $e) {
                $this->assertSame(401, $e->getCode());
            }
        }
        // A login is not a substitute for the secret.
        [, $token] = $this->tourLogin(1);
        try {
            tcgApiTourApplyResult($body + ['auth_token' => $token, 'token' => $token]);
            $this->fail('a signed-in user cannot call the webhook');
        } catch (\Exception $e) {
            $this->assertSame(401, $e->getCode());
        }
        $this->assertSame($before, tcgGetCoins($this->uid));
        $this->assertNull($this->grant($runId, $this->uid));

        $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $secret;
        $res = tcgApiTourApplyResult($body);
        $this->assertSame(['success' => true, 'granted' => 260, 'already' => false, 'capped' => false, 'balance' => $before + 260, 'medals_granted' => 0, 'medals_balance' => 0], $res);
        $res = tcgApiTourApplyResult($body);
        $this->assertSame(['success' => true, 'granted' => 260, 'already' => true, 'capped' => false, 'balance' => $before + 260, 'medals_granted' => 0, 'medals_balance' => 0], $res);
        foreach ([['run_id' => 'nope'] + $body, ['discord_id' => ''] + $body, ['run_id' => ['x']] + $body] as $bad) {
            try {
                tcgApiTourApplyResult($bad);
                $this->fail('expected a rejection');
            } catch (\Throwable $e) {
                $this->assertSame(400, $e->getCode());
            }
        }

        $src = file_get_contents(dirname(__DIR__, 2) . '/account.php');
        $this->assertMatchesRegularExpression(
            "/case 'tour_apply_result':\s*require_once __DIR__ \. '\/tour_payout\.php';\s*echo json_encode\(tcgApiTourApplyResult\(\\\$body\)\);\s*break;/",
            $src
        );
        $fn = file_get_contents(dirname(__DIR__, 2) . '/tour_payout.php');
        $at = strpos($fn, 'function tcgApiTourApplyResult');
        $this->assertLessThan(strpos($fn, 'tcgTourApplyPayout(', $at), strpos($fn, 'tcgRequireInternalMatchSecret();', $at), 'the secret is checked before anything is paid');
    }

    /**
     * The match host is not the account host: the grant goes through the webhook. A failed delivery
     * leaves the run "pending"; the next attempt pays it, once.
     */
    public function testPayoutThroughTheWebhookAndRetry(): void
    {
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        $secret = tcgInternalMatchSecret();
        $run = [
            'run_id' => $this->runId(),
            'uid' => $this->uid,
            'seed' => '1C15NM77',
            'status' => 'cleared',
            'results' => [['won' => true], ['won' => false], ['won' => true]],
            'coins' => ['earned' => 150, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
        ];
        $before = tcgGetCoins($this->uid);
        $posts = [];
        $deliver = false;
        $prevPost = $GLOBALS['__tcg_tour_payout_post'] ?? null;
        $prevStore = getenv('TCG_GAME_STORE');
        $GLOBALS['__tcg_tour_payout_post'] = static function (array $payload) use (&$posts, &$deliver, $secret): ?array {
            $posts[] = $payload;
            if (!$deliver) {
                return null;
            }
            // What the account host does with the request.
            $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $secret;
            try {
                return json_decode(json_encode(tcgApiTourApplyResult(json_decode(json_encode($payload), true))), true);
            } finally {
                unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
            }
        };
        putenv('TCG_GAME_STORE=redis');
        try {
            $this->assertTrue(tcgMissionShouldWriteOnHostinger());
            tcgTourPostPayout($run);
            $this->assertSame('pending', $run['coins']['state']);
            $this->assertSame(0, $run['coins']['granted']);
            $this->assertSame($before, tcgGetCoins($this->uid));
            $this->assertSame([[
                'run_id' => $run['run_id'],
                'discord_id' => $this->uid,
                'amount' => 150,
                'medals' => 0,
                'spot_pct' => 0,
                'seed' => '1C15NM77',
                'status' => 'cleared',
                'stops_won' => 2,
            ]], $posts);

            $deliver = true;
            tcgTourPostPayout($run);
            $this->assertSame(['earned' => 150, 'state' => 'paid', 'granted' => 150, 'capped' => false, 'balance' => $before + 150], $run['coins']);
            $this->assertSame($before + 150, tcgGetCoins($this->uid));

            // Paid: nothing more is sent.
            tcgTourPostPayout($run);
            $this->assertCount(2, $posts);

            // A delivery whose answer was lost is sent again and recognised by the account host.
            $run['coins'] = ['earned' => 150, 'state' => 'pending', 'granted' => 0, 'capped' => false, 'balance' => null];
            tcgTourPostPayout($run);
            $this->assertSame(['paid', 150], [$run['coins']['state'], $run['coins']['granted']]);
            $this->assertSame($before + 150, tcgGetCoins($this->uid), 'still paid once');
        } finally {
            putenv($prevStore === false ? 'TCG_GAME_STORE' : 'TCG_GAME_STORE=' . $prevStore);
            $GLOBALS['__tcg_tour_payout_post'] = $prevPost;
        }
        $this->assertFalse(tcgMissionShouldWriteOnHostinger());
    }

    /** Item 29, last part: a signed-in run played to the end. */
    public function testClearedSignedInRunIsPaid(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        tcgDb()->prepare("DELETE FROM tcg_coin_grants WHERE discord_id = ? AND room_id LIKE 'TOUR%'")->execute([$uid]);
        $before = tcgGetCoins($uid);
        $otherGrants = intval(tcgDb()->query("SELECT COUNT(*) FROM tcg_coin_grants WHERE room_id NOT LIKE 'TOUR%'")->fetchColumn());

        $medalsBefore = tcgTourMetaRow($uid)['balance'];
        [$cred, $new] = $this->tourNew(['deck' => 'sunshine', 'name' => 'Aki']);
        $this->assertTrue($new['run']['signed_in']);
        $final = $this->tourPlayRunToClear($cred, true)['run'];

        // Every match on the way was won: the Coins and Medals of those nodes, plus 20 Medals for
        // each rest stop walked over (Stamina was full there).
        [$coins, $medals] = $this->tourWonPay($this->tourRun($cred));
        $this->assertGreaterThanOrEqual(110 + 10, $coins);
        $this->assertLessThanOrEqual(260, $coins);
        $this->assertSame(['cleared', 'done', 2], [$final['status'], $final['stage'], $final['stamina']]);
        $this->assertSame(['earned' => $coins, 'state' => 'paid', 'granted' => $coins, 'capped' => false, 'balance' => $before + $coins, 'run_cap' => 600], $final['coins']);
        $this->assertSame($before + $coins, tcgGetCoins($uid));
        $this->assertSame($coins, $this->grant($cred['run_id'], $uid)['amount']);
        $kept = $final['wallet']['earned'];
        $this->assertSame(0, ($kept - $medals) % 20);
        $this->assertGreaterThanOrEqual($medals, $kept);
        $granted = min($kept, TOUR_MEDAL_RUN_CAP);
        $this->assertSame(['amount' => $kept, 'granted' => $granted, 'balance' => $medalsBefore + $granted], $final['bank'], 'the Medals arrive with the Coins, up to the cap of a run');
        $this->assertSame($medalsBefore + $granted, tcgTourMetaRow($uid)['balance']);
        $before += $coins - 260;
        $this->assertSame(1, $this->grantCount($uid), 'one grant for the whole run');
        $this->assertSame($otherGrants, intval(tcgDb()->query("SELECT COUNT(*) FROM tcg_coin_grants WHERE room_id NOT LIKE 'TOUR%'")->fetchColumn()), 'none of the six rooms paid by itself');

        // Asking again never pays again.
        for ($i = 0; $i < 3; $i++) {
            $again = apiTourState($cred + $this->tourActionExtra)['run'];
            $this->assertSame($final['coins'], $again['coins']);
        }
        $this->assertSame($before + 260, tcgGetCoins($uid));
        $this->assertTrue(apiTourAbandon($cred)['success']);
        $this->assertSame($before + 260, tcgGetCoins($uid));
        $this->assertSame(1, $this->grantCount($uid));
        $this->assertSame($medalsBefore + $granted, tcgTourMetaRow($uid)['balance'], 'and the Medals once');
    }

    /** A signed-in run ended early is paid what it had earned; a failed one likewise. */
    public function testAbandonedAndFailedSignedInRuns(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        tcgDb()->prepare("DELETE FROM tcg_coin_grants WHERE discord_id = ? AND room_id LIKE 'TOUR%'")->execute([$uid]);
        $before = tcgGetCoins($uid);

        $medalsBefore = tcgTourMetaRow($uid)['balance'];
        $line = self::tourLineLayers(5, 30);
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], $line);
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $this->tourStart($cred);
        $resp = apiTourAbandon($cred);
        $this->assertSame(['amount' => 30, 'granted' => 30, 'balance' => $medalsBefore + 30], $resp['run']['bank']);
        $this->assertSame('abandoned', $resp['run']['status']);
        $this->assertSame(['earned' => 30, 'state' => 'paid', 'granted' => 30, 'capped' => false, 'balance' => $before + 30, 'run_cap' => 600], $resp['run']['coins']);
        $this->assertSame($before + 30, tcgGetCoins($uid));

        // Win one stop, then lose three.
        $this->tourFreshIp();
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], $line);
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        foreach ([1, 2, 3] as $stop) {
            $this->tourFreshIp();
            $this->assertSame($stop, $this->tourWalk($cred)['stop']);
            $this->tourPlayStop($cred, false);
        }
        $run = apiTourState($cred)['run'];
        $this->assertSame(['failed', 'done', 0], [$run['status'], $run['stage'], $run['stamina']]);
        $this->assertSame(['paid', 30, $before + 60], [$run['coins']['state'], $run['coins']['granted'], $run['coins']['balance']]);
        $this->assertSame($before + 60, tcgGetCoins($uid));
        $this->assertSame(['amount' => 30, 'granted' => 30, 'balance' => $medalsBefore + 60], $run['bank'], 'a failed run keeps its Medals too');

        // A run with nothing earned writes nothing.
        $this->tourFreshIp();
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $resp = apiTourAbandon($cred);
        $this->assertSame(['abandoned', 'none', 0], [$resp['run']['status'], $resp['run']['coins']['state'], $resp['run']['coins']['granted']]);
        $this->assertNull($this->grant($cred['run_id'], $uid));
        $this->assertSame(2, $this->grantCount($uid));
        $this->assertSame(['amount' => 0, 'granted' => 0, 'balance' => null], $resp['run']['bank']);
        $this->assertSame($medalsBefore + 60, tcgTourMetaRow($uid)['balance']);
    }
}
