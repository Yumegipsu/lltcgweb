<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use LLTCG\Tests\Engine\TourTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour — what an account keeps between runs: Tour Medals paid once per run together with its
 * Coins, the permanent upgrades bought with them, the levels a new run starts with, the tour_meta
 * action, and the account host's webhook operations.
 */
final class TourMetaTest extends TestCase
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
        $this->uid = 'test_tourmeta_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->uid, ['username' => 'Tour Meta']);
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

    /** Set an account's Medal balance and upgrade levels directly. */
    private function setMeta(string $uid, int $balance, array $levels = []): void
    {
        tcgTourMetaEnsureSchema();
        tcgEnsureUser($uid);
        // The account starts with no bond towards idol charms.
        tcgTourCharmEnsureSchema();
        tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
        tcgDb()->prepare('INSERT INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(discord_id) DO UPDATE SET balance = excluded.balance, upgrades = excluded.upgrades')
            ->execute([$uid, $balance, json_encode((object)$levels), time()]);
    }

    private function secret(): string
    {
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        return tcgInternalMatchSecret();
    }

    /**
     * Two-host mode for the callable: requests to the account host go through $post. Restores the
     * environment afterwards.
     */
    private function onTwoHosts(callable $post, callable $fn): void
    {
        $prevPost = $GLOBALS['__tcg_tour_payout_post'] ?? null;
        $prevStore = getenv('TCG_GAME_STORE');
        $GLOBALS['__tcg_tour_payout_post'] = $post;
        putenv('TCG_GAME_STORE=redis');
        try {
            $this->assertTrue(tcgMissionShouldWriteOnHostinger());
            $fn();
        } finally {
            putenv($prevStore === false ? 'TCG_GAME_STORE' : 'TCG_GAME_STORE=' . $prevStore);
            $GLOBALS['__tcg_tour_payout_post'] = $prevPost;
        }
    }

    /** What the account host does with a request of the match host. */
    private function accountHost(array $payload): array
    {
        $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $this->secret();
        try {
            return json_decode(json_encode(tcgApiTourApplyResult(json_decode(json_encode($payload), true))), true);
        } finally {
            unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
        }
    }

    /** Item 5: the Medals of a run arrive once, with its Coins. */
    public function testMedalsArePaidOncePerRunWithTheCoins(): void
    {
        $this->assertSame(['balance' => 0, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 0, 'advance' => 0])], tcgTourMetaRow($this->uid));
        $runId = $this->runId();
        $coins = tcgGetCoins($this->uid);
        $first = tcgTourApplyPayout($runId, $this->uid, 120, 85);
        $this->assertSame(['granted' => 120, 'already' => false, 'capped' => false, 'balance' => $coins + 120, 'medals_granted' => 85, 'medals_balance' => 85], $first);
        $this->assertSame(85, tcgTourMetaRow($this->uid)['balance']);

        // The same run again, whatever it claims: nothing more.
        foreach ([[120, 85], [120, 400], [0, 85], [300, 0]] as [$amount, $medals]) {
            $again = tcgTourApplyPayout($runId, $this->uid, $amount, $medals);
            unset($again['capped']);
            $this->assertSame(['granted' => 120, 'already' => true, 'balance' => $coins + 120, 'medals_granted' => 0, 'medals_balance' => 85], $again);
        }
        $this->assertTrue(tcgTourApplyPayout(strtolower($runId), $this->uid, 120, 85)['already'], 'whatever the case of the run id');
        $this->assertSame(85, tcgTourMetaRow($this->uid)['balance']);
        $this->assertSame($coins + 120, tcgGetCoins($this->uid));

        // Another run adds to the balance; another account has its own.
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 10, 15);
        $this->assertSame([15, 100], [$res['medals_granted'], $res['medals_balance']]);
        $other = 'test_tourmeta_' . bin2hex(random_bytes(4));
        $res = tcgTourApplyPayout($runId, $other, 0, 40);
        $this->assertSame([0, false, 40, 40], [$res['granted'], $res['already'], $res['medals_granted'], $res['medals_balance']]);
        $this->assertSame(100, tcgTourMetaRow($this->uid)['balance']);
        // Upgrade levels are not touched by a payout.
        $this->setMeta($this->uid, 100, ['rehearsal' => 2, 'advance' => 1]);
        tcgTourApplyPayout($this->runId(), $this->uid, 0, 5);
        $this->assertSame(['balance' => 105, 'upgrades' => \tourMetaLevels(['rehearsal' => 2, 'stamina' => 0, 'advance' => 1])], tcgTourMetaRow($this->uid));
    }

    /** Item 5: a run that earned Medals but no Coins is still delivered, once. */
    public function testMedalsWithoutCoins(): void
    {
        $runId = $this->runId();
        $coins = tcgGetCoins($this->uid);
        $res = tcgTourApplyPayout($runId, $this->uid, 0, 60);
        $this->assertSame(['granted' => 0, 'already' => false, 'capped' => false, 'balance' => $coins, 'medals_granted' => 60, 'medals_balance' => 60], $res);
        $again = tcgTourApplyPayout($runId, $this->uid, 0, 60);
        $this->assertSame([true, 0, 60], [$again['already'], $again['medals_granted'], $again['medals_balance']]);
        $stmt = tcgDb()->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
        $stmt->execute(['TOUR' . $runId, $this->uid]);
        $this->assertSame(0, intval($stmt->fetchColumn()), 'the run is recorded with 0 Coins, which is what stops a second delivery');

        // The 24-hour Coin limit does not hold back Medals.
        foreach ([1, 2, 3] as $i) {
            tcgTourApplyPayout($this->runId(), $this->uid, 300, 0);
        }
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 100, 30);
        $this->assertSame([0, true, 30, 90], [$res['granted'], $res['capped'], $res['medals_granted'], $res['medals_balance']]);

        // Through the run document: nothing earned in Coins, Medals kept. Delivered directly here...
        $run = ['run_id' => $this->runId(), 'uid' => $this->uid, 'status' => 'failed', 'results' => [],
            'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
            'bank' => ['amount' => 25, 'granted' => 0, 'balance' => null]];
        tcgTourPostPayout($run);
        $this->assertSame('paid', $run['coins']['state']);
        $this->assertSame(['amount' => 25, 'granted' => 25, 'balance' => 115], $run['bank']);

        // ...and on two hosts it stays owed ("pending") until the account host answers.
        $run = ['run_id' => $this->runId(), 'uid' => $this->uid, 'seed' => '1C15NM77', 'status' => 'abandoned', 'results' => [['won' => true]],
            'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
            'bank' => ['amount' => 35, 'granted' => 0, 'balance' => null]];
        $posts = [];
        $deliver = false;
        $this->onTwoHosts(function (array $payload) use (&$posts, &$deliver): ?array {
            $posts[] = $payload;
            return $deliver ? $this->accountHost($payload) : null;
        }, function () use (&$run, &$posts, &$deliver): void {
            tcgTourPostPayout($run);
            $this->assertSame('pending', $run['coins']['state'], 'Medals are owed although no Coins were earned');
            $this->assertSame(['amount' => 35, 'granted' => 0, 'balance' => null], $run['bank']);
            $this->assertSame([['run_id' => $run['run_id'], 'discord_id' => $this->uid, 'amount' => 0, 'medals' => 35, 'spot_pct' => 0, 'seed' => '1C15NM77', 'status' => 'abandoned', 'stops_won' => 1]], $posts);
            $this->assertSame(115, tcgTourMetaRow($this->uid)['balance']);
            $deliver = true;
            tcgTourPostPayout($run);
            $this->assertSame(['paid', 0], [$run['coins']['state'], $run['coins']['granted']]);
            $this->assertSame(['amount' => 35, 'granted' => 35, 'balance' => 150], $run['bank']);
            tcgTourPostPayout($run);
            $this->assertCount(2, $posts, 'paid: nothing more is sent');
            // An answer that was lost: sent again, recognised, not added again.
            $run['coins']['state'] = 'pending';
            $run['bank'] = ['amount' => 35, 'granted' => 0, 'balance' => null];
            tcgTourPostPayout($run);
            $this->assertSame('paid', $run['coins']['state']);
            $this->assertSame(150, $run['bank']['balance']);
        });
        $this->assertSame(150, tcgTourMetaRow($this->uid)['balance']);

        // Nothing at all earned: nothing is sent or written.
        $run = ['run_id' => $this->runId(), 'uid' => $this->uid, 'status' => 'failed',
            'coins' => ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
            'bank' => ['amount' => 0, 'granted' => 0, 'balance' => null]];
        tcgTourPostPayout($run);
        $this->assertSame('none', $run['coins']['state']);
    }

    /** Item 5: the most one run can add. */
    public function testMedalRunCap(): void
    {
        $this->assertSame(400, TOUR_MEDAL_RUN_CAP);
        // A run that wins everything and spends nothing earns more than this: the cap is what keeps the
        // permanent upgrades at their pace however many Medals the maps pay.
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 0, 100000);
        $this->assertSame([400, 400], [$res['medals_granted'], $res['medals_balance']]);
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 0, 401);
        $this->assertSame([400, 800], [$res['medals_granted'], $res['medals_balance']]);
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 0, -50);
        $this->assertSame([0, 800], [$res['medals_granted'], $res['medals_balance']]);
        // The webhook clamps the same way.
        $res = $this->accountHost(['run_id' => $this->runId(), 'discord_id' => $this->uid, 'amount' => 0, 'medals' => 999999]);
        $this->assertSame([true, 400, 1200], [$res['success'], $res['medals_granted'], $res['medals_balance']]);
        $res = $this->accountHost(['run_id' => $this->runId(), 'discord_id' => $this->uid, 'amount' => 0, 'medals' => -7]);
        $this->assertSame([0, 1200], [$res['medals_granted'], $res['medals_balance']]);
        // A run on Spotlight levels may keep that many percent more, never more than all levels together give.
        $res = tcgTourApplyPayout($this->runId(), $this->uid, 0, 100000, 45);
        $this->assertSame([580, 1780], [$res['medals_granted'], $res['medals_balance']]);
        $res = $this->accountHost(['run_id' => $this->runId(), 'discord_id' => $this->uid, 'amount' => 0, 'medals' => 999999, 'spot_pct' => 5000]);
        $this->assertSame([860, 2640], [$res['medals_granted'], $res['medals_balance']]);
        $res = $this->accountHost(['run_id' => $this->runId(), 'discord_id' => $this->uid, 'amount' => 0, 'medals' => 999999, 'spot_pct' => -40]);
        $this->assertSame([400, 3040], [$res['medals_granted'], $res['medals_balance']]);
    }

    /** Item 5: a guest run keeps nothing, whatever it earned. */
    public function testGuestsKeepNothing(): void
    {
        tcgTourMetaEnsureSchema();
        $rows = intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_tour_meta')->fetchColumn());
        $total = intval(tcgDb()->query('SELECT COALESCE(SUM(balance), 0) FROM tcg_tour_meta')->fetchColumn());
        $grants = intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_coin_grants')->fetchColumn());

        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], self::tourLineLayers(3, 30));
        $this->tourPlayStop($cred, true);
        $resp = \apiTourAbandon($cred);
        $this->assertSame(['abandoned', 'guest'], [$resp['run']['status'], $resp['run']['coins']['state']]);
        $this->assertSame(['amount' => 30, 'granted' => 0, 'balance' => null], $resp['run']['bank']);
        $this->assertFalse($resp['run']['signed_in']);
        $this->assertSame(\tourMetaLevels([]) + ['rehearsal_pct' => 0, 'rerolls' => 0], $resp['run']['meta']);

        $run = ['run_id' => $this->runId(), 'uid' => null, 'status' => 'cleared',
            'coins' => ['earned' => 260, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null],
            'bank' => ['amount' => 200, 'granted' => 0, 'balance' => null]];
        tcgTourPostPayout($run);
        $this->assertSame('guest', $run['coins']['state']);
        $this->assertSame(['amount' => 200, 'granted' => 0, 'balance' => null], $run['bank']);

        $this->assertSame($rows, intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_tour_meta')->fetchColumn()));
        $this->assertSame($total, intval(tcgDb()->query('SELECT COALESCE(SUM(balance), 0) FROM tcg_tour_meta')->fetchColumn()));
        $this->assertSame($grants, intval(tcgDb()->query('SELECT COUNT(*) FROM tcg_coin_grants')->fetchColumn()));
    }

    /** Item 5: buying permanent upgrades. */
    public function testBuyingUpgrades(): void
    {
        $this->assertSame([
            'rehearsal' => [150, 300, 500], 'stamina' => [400], 'advance' => [100, 200, 300],
            'fan_mail' => [40, 60, 80, 100, 120], 'loose_change' => [50, 75, 100, 125], 'encore_tips' => [40, 60, 80, 100],
            'collector' => [60, 90, 120, 150, 180], 'warmup' => [80, 120, 160], 'charm_pocket' => [300],
            'reroll_token' => [150, 250], 'reroll_deal' => [250, 400, 600], 'matching_set' => [250, 400, 600], 'trainee' => [200], 'souvenir' => [150, 250], 'scout' => [200], 'polish' => [500, 700],
        ], TOUR_META_UPGRADES);
        $zero = \tourMetaLevels([]);

        // An account that never played has no row and no Medals.
        $this->assertSame(['success' => false, 'code' => 'medals_short', 'balance' => 0, 'upgrades' => $zero], tcgTourMetaBuy($this->uid, 'rehearsal'));
        foreach (['', 'x', 'Rehearsal', 'rehearsal ', 'opening_act', '0'] as $id) {
            $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], tcgTourMetaBuy($this->uid, $id), "id '$id'");
        }

        // One Medal short, then exactly enough.
        $this->setMeta($this->uid, 149);
        $res = tcgTourMetaBuy($this->uid, 'rehearsal');
        $this->assertSame(['success' => false, 'code' => 'medals_short', 'balance' => 149, 'upgrades' => $zero], $res);
        $this->assertSame(['balance' => 149, 'upgrades' => $zero], tcgTourMetaRow($this->uid), 'a refused purchase changes nothing');
        $this->setMeta($this->uid, 150);
        $res = tcgTourMetaBuy($this->uid, 'rehearsal');
        $this->assertSame(['success' => true, 'balance' => 0, 'upgrades' => ['rehearsal' => 1] + $zero], $res);
        $this->assertSame(['balance' => 0, 'upgrades' => ['rehearsal' => 1] + $zero], tcgTourMetaRow($this->uid));

        // Every level of every upgrade, in order: each costs its own price, and the top level is the end.
        $this->setMeta($this->uid, 12000);
        $balance = 12000;
        $levels = $zero;
        foreach (TOUR_META_UPGRADES as $id => $costs) {
            foreach ($costs as $lv => $cost) {
                $this->assertSame($cost, \tourMetaNextCost($levels, $id));
                $res = tcgTourMetaBuy($this->uid, $id);
                $balance -= $cost;
                $levels[$id] = $lv + 1;
                $this->assertSame(['success' => true, 'balance' => $balance, 'upgrades' => $levels], $res, "$id level " . ($lv + 1));
            }
            $this->assertNull(\tourMetaNextCost($levels, $id));
            $res = tcgTourMetaBuy($this->uid, $id);
            $this->assertSame(['success' => false, 'code' => 'upgrade_maxed', 'balance' => $balance, 'upgrades' => $levels], $res, $id);
        }
        $this->assertSame(12000 - array_sum(array_map('array_sum', TOUR_META_UPGRADES)), $balance);
        $this->assertSame(array_map('count', TOUR_META_UPGRADES), $levels);
        $this->assertSame(['balance' => $balance, 'upgrades' => $levels], tcgTourMetaRow($this->uid));

        // Medals arriving between purchases are kept: the balance is changed in the database, never
        // written back from an older reading.
        $this->setMeta($this->uid, 300);
        tcgTourApplyPayout($this->runId(), $this->uid, 0, 70);
        $this->assertSame(270, tcgTourMetaBuy($this->uid, 'advance')['balance']);
        tcgTourApplyPayout($this->runId(), $this->uid, 0, 30);
        $this->assertSame(100, tcgTourMetaBuy($this->uid, 'advance')['balance']);
        $this->assertSame(['balance' => 100, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 0, 'advance' => 2])], tcgTourMetaRow($this->uid));
        $this->assertSame('medals_short', tcgTourMetaBuy($this->uid, 'advance')['code']);

        // Stored levels that make no sense are read as the nearest real ones.
        $this->setMeta($this->uid, 10, ['rehearsal' => 99, 'stamina' => -4, 'advance' => 'x', 'nothing' => 5]);
        $this->assertSame(['balance' => 10, 'upgrades' => \tourMetaLevels(['rehearsal' => 3, 'stamina' => 0, 'advance' => 0])], tcgTourMetaRow($this->uid));
        $this->assertSame('upgrade_maxed', tcgTourMetaBuy($this->uid, 'rehearsal')['code']);
        tcgDb()->prepare('UPDATE tcg_tour_meta SET upgrades = ?, balance = ? WHERE discord_id = ?')->execute(['not json', -30, $this->uid]);
        $this->assertSame(['balance' => 0, 'upgrades' => $zero], tcgTourMetaRow($this->uid));
    }

    /** Item 5: a signed-in run starts with the levels its account has at that moment. */
    public function testANewRunStartsWithTheAccountsUpgrades(): void
    {
        [$uid] = $this->tourLogin(1);
        $this->setMeta($uid, 777, ['rehearsal' => 2, 'stamina' => 1, 'advance' => 3]);
        [$cred, $resp] = $this->tourNew(['deck' => 'sunshine']);
        $view = $resp['run'];
        $this->assertSame([4, 4], [$view['stamina'], $view['stamina_max']]);
        $this->assertSame(['have' => 60, 'earned' => 0, 'spent' => 0, 'advance' => 60], $view['wallet']);
        $this->assertSame(\tourMetaLevels(['rehearsal' => 2, 'stamina' => 1, 'advance' => 3]) + ['rehearsal_pct' => 50, 'rerolls' => 0], $view['meta']);
        $this->assertSame(0, $view['bank']['amount'], 'the advance is not something the run keeps');
        $this->assertSame(['sure' => false, 'chance' => 50], $view['stops'][0]['my_stage']);
        $stored = $this->tourRun($cred);
        $this->assertSame(\tourMetaLevels(['rehearsal' => 2, 'stamina' => 1, 'advance' => 3]), $stored['meta']);
        $this->assertSame(['advance' => 60, 'earned' => 0, 'spent' => 0], $stored['wallet']);
        $this->assertSame(777, tcgTourMetaRow($uid)['balance'], 'starting a run costs nothing');

        // The run keeps the levels it began with; the next run has the new ones.
        $this->setMeta($uid, 0, ['advance' => 1]);
        $this->tourFreshIp();
        $again = \apiTourState($cred + $this->tourActionExtra)['run'];
        $this->assertSame([4, 60, 50], [$again['stamina_max'], $again['wallet']['advance'], $again['meta']['rehearsal_pct']]);
        // Ended at once, the run of an account with an advance pays nothing and keeps nothing.
        $resp = \apiTourAbandon($cred + $this->tourActionExtra);
        $this->assertSame(['abandoned', 'none'], [$resp['run']['status'], $resp['run']['coins']['state']]);
        $this->assertSame(['amount' => 0, 'granted' => 0, 'balance' => null], $resp['run']['bank']);
        $this->assertSame(0, tcgTourMetaRow($uid)['balance'], 'the advance never turns into Medals of the account');

        $this->tourFreshIp();
        [$cred2, $resp] = $this->tourNew(['deck' => 'muse']);
        $this->assertSame([3, 3, 20, 0], [$resp['run']['stamina'], $resp['run']['stamina_max'], $resp['run']['wallet']['have'], $resp['run']['meta']['rehearsal_pct']]);

        // An advance spent in a shop is not owed back, and what is earned on top is kept in full.
        $this->setMeta($uid, 0, ['advance' => 3]);
        $this->tourFreshIp();
        [$cred3] = $this->tourNewOnMap(['deck' => 'muse'], [self::tourLayer(['sprint']), self::tourLayer(['shop']), self::tourLayer(['boss'])]);
        $this->assertSame(60, $this->tourRun($cred3)['wallet']['advance']);
        $this->tourPlayStop($cred3, true);
        $this->tourSkipDraft($cred3);
        $this->tourRoute($cred3, 0);
        $buy = \apiTourShopBuy($cred3 + ['stop' => 1, 'item' => 'perk0'] + $this->tourActionExtra);
        $this->assertTrue($buy['success'], json_encode($buy['code'] ?? null));
        $price = $buy['run']['wallet']['spent'];
        $this->assertSame(90 - $price, $buy['run']['wallet']['have']);
        $resp = \apiTourAbandon($cred3 + $this->tourActionExtra);
        $kept = 30 - max(0, $price - 60);
        $this->assertSame(['amount' => $kept, 'granted' => $kept, 'balance' => $kept], $resp['run']['bank']);
        $this->assertSame($kept, tcgTourMetaRow($uid)['balance']);
        $this->setMeta($uid, 0);
    }

    /** Item 5: on two hosts a run is refused while the account's upgrades cannot be read. */
    public function testNoRunWhileTheUpgradesCannotBeRead(): void
    {
        [$uid] = $this->tourLogin(1);
        $this->setMeta($uid, 0, ['stamina' => 1, 'advance' => 2]);
        $posts = [];
        $answer = null;
        $this->onTwoHosts(function (array $payload) use (&$posts, &$answer) {
            $posts[] = $payload;
            return is_callable($answer) ? $answer($payload) : $answer;
        }, function () use ($uid, &$posts, &$answer): void {
            // No answer, an answer that is not one, and a refusal.
            foreach ([null, 'x', ['success' => false, 'code' => 'upgrade_invalid'], ['balance' => 5]] as $reply) {
                $answer = $reply;
                $posts = [];
                $this->tourFreshIp();
                $resp = $this->tourApiNew(['deck' => 'muse'] + $this->tourActionExtra);
                $this->assertSame(['success' => false, 'code' => 'tour_unavailable'], $resp, json_encode($reply));
                $this->assertSame([['op' => 'meta_get', 'discord_id' => $uid]], $posts);
            }
            // A guest needs no upgrades: the account host is not asked.
            $posts = [];
            $extra = $this->tourActionExtraPublic();
            $this->tourSignedOut();
            $resp = $this->tourApiNew(['deck' => 'muse']);
            $this->assertTrue($resp['success']);
            $this->assertSame([], $posts);
            $this->assertSame([3, 0], [$resp['run']['stamina_max'], $resp['run']['wallet']['advance']]);

            // Answered: the run starts with what the account host says.
            $this->tourLogin(1);
            $answer = fn(array $payload): array => $this->accountHost($payload);
            $this->tourFreshIp();
            $resp = $this->tourApiNew(['deck' => 'muse'] + $this->tourActionExtra);
            $this->assertTrue($resp['success']);
            $this->assertSame([4, 40], [$resp['run']['stamina_max'], $resp['run']['wallet']['advance']]);
        });
        $this->setMeta($uid, 0);
    }

    /** Item 5: the tour_meta action. */
    public function testTourMetaAction(): void
    {
        // Signed out.
        $this->assertSame(['success' => false, 'code' => 'sign_in_required'], \apiTourMeta([]));
        $this->assertSame(['success' => false, 'code' => 'sign_in_required'], \apiTourMeta(['buy' => 'rehearsal']));
        $this->assertSame(['success' => false, 'code' => 'sign_in_required'], \apiTourMeta(['auth_token' => 'nope', 'discord_id' => $this->uid]));

        [$uid] = $this->tourLogin(1);
        $this->setMeta($uid, 460);
        $extra = $this->tourActionExtraPublic();
        $resp = \apiTourMeta($extra);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(array_keys(TOUR_META_UPGRADES), array_column($resp['meta']['upgrades'], 'id'));
        $resp['meta']['upgrades'] = array_slice($resp['meta']['upgrades'], 0, 3);
        $this->assertSame(['success' => true, 'meta' => ['balance' => 460, 'upgrades' => [
            ['id' => 'rehearsal', 'level' => 0, 'max' => 3, 'cost' => 150, 'now' => 0, 'next' => 25],
            ['id' => 'stamina', 'level' => 0, 'max' => 1, 'cost' => 400, 'now' => 0, 'next' => 1],
            ['id' => 'advance', 'level' => 0, 'max' => 3, 'cost' => 100, 'now' => 0, 'next' => 20],
        ], 'charms' => \tourCharmAccountView([]), 'decks' => []]], $resp);
        // Whose Medals: the login's, whatever the body says.
        $this->setMeta($this->uid, 9999);
        $this->assertSame(460, \apiTourMeta(['discord_id' => $this->uid, 'uid' => $this->uid] + $extra)['meta']['balance']);

        // A purchase answers with the new state.
        $resp = \apiTourMeta(['buy' => 'stamina'] + $extra);
        $this->assertSame([true, 60], [$resp['success'], $resp['meta']['balance']]);
        $this->assertSame(['id' => 'stamina', 'level' => 1, 'max' => 1, 'cost' => null, 'now' => 1, 'next' => null], $resp['meta']['upgrades'][1]);
        $this->assertSame(['balance' => 60, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 1, 'advance' => 0])], tcgTourMetaRow($uid));
        $this->assertSame(9999, tcgTourMetaRow($this->uid)['balance']);

        // Refusals carry the unchanged state, so the screen can show it.
        $resp = \apiTourMeta(['buy' => 'stamina'] + $extra);
        $this->assertSame([false, 'upgrade_maxed', 60], [$resp['success'], $resp['code'], $resp['meta']['balance']]);
        $resp = \apiTourMeta(['buy' => 'advance'] + $extra);
        $this->assertSame([false, 'medals_short', 60], [$resp['success'], $resp['code'], $resp['meta']['balance']]);
        $this->assertSame(0, $resp['meta']['upgrades'][2]['level']);
        $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], \apiTourMeta(['buy' => 'everything'] + $extra));
        $this->assertSame(['balance' => 60, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 1, 'advance' => 0])], tcgTourMetaRow($uid));
        // "buy" that is not a name is a plain read.
        foreach ([['x'], '', '  ', null] as $buy) {
            $resp = \apiTourMeta(['buy' => $buy] + $extra);
            $this->assertSame([true, 60], [$resp['success'], $resp['meta']['balance']]);
        }

        // Top levels in the view.
        $this->setMeta($uid, 12, ['rehearsal' => 3, 'stamina' => 1, 'advance' => 3]);
        $this->assertSame([
            ['id' => 'rehearsal', 'level' => 3, 'max' => 3, 'cost' => null, 'now' => 75, 'next' => null],
            ['id' => 'stamina', 'level' => 1, 'max' => 1, 'cost' => null, 'now' => 1, 'next' => null],
            ['id' => 'advance', 'level' => 3, 'max' => 3, 'cost' => null, 'now' => 60, 'next' => null],
        ], array_slice(\apiTourMeta($extra)['meta']['upgrades'], 0, 3));
        $this->setMeta($uid, 300, ['rehearsal' => 1, 'advance' => 2]);
        $rows = \apiTourMeta($extra)['meta']['upgrades'];
        $this->assertSame(['level' => 1, 'cost' => 300, 'now' => 25, 'next' => 50], array_intersect_key($rows[0], array_flip(['level', 'cost', 'now', 'next'])));
        $this->assertSame(['level' => 2, 'cost' => 300, 'now' => 40, 'next' => 60], array_intersect_key($rows[2], array_flip(['level', 'cost', 'now', 'next'])));

        // On two hosts the action asks the account host, and says so when it does not answer.
        $posts = [];
        $answer = null;
        $this->onTwoHosts(function (array $payload) use (&$posts, &$answer) {
            $posts[] = $payload;
            return is_callable($answer) ? $answer($payload) : $answer;
        }, function () use ($uid, $extra, &$posts, &$answer): void {
            $this->assertSame(['success' => false, 'code' => 'tour_unavailable'], \apiTourMeta($extra));
            $this->assertSame(['success' => false, 'code' => 'tour_unavailable'], \apiTourMeta(['buy' => 'advance'] + $extra));
            $this->assertSame([['op' => 'meta_get', 'discord_id' => $uid], ['op' => 'meta_buy', 'discord_id' => $uid, 'id' => 'advance']], $posts);
            $this->assertSame(300, tcgTourMetaRow($uid)['balance']);
            $answer = fn(array $payload): array => $this->accountHost($payload);
            $resp = \apiTourMeta(['buy' => 'advance'] + $extra);
            $this->assertSame([true, 0, 3], [$resp['success'], $resp['meta']['balance'], $resp['meta']['upgrades'][2]['level']]);
            $resp = \apiTourMeta(['buy' => 'rehearsal'] + $extra);
            $this->assertSame([false, 'medals_short', 0], [$resp['success'], $resp['code'], $resp['meta']['balance']]);
            $this->assertSame([true, 0], [\apiTourMeta($extra)['success'], \apiTourMeta($extra)['meta']['balance']]);
        });
        $this->setMeta($uid, 0);
    }

    /** Item 5: the account host's operations are behind the internal secret, like the payout. */
    public function testWebhookOperationsNeedTheInternalSecret(): void
    {
        $secret = $this->secret();
        $this->setMeta($this->uid, 500, ['advance' => 1]);
        $get = ['op' => 'meta_get', 'discord_id' => $this->uid];
        $buy = ['op' => 'meta_buy', 'discord_id' => $this->uid, 'id' => 'rehearsal'];
        [, $token] = $this->tourLogin(1);
        foreach ([null, '', 'wrong-' . $secret, substr($secret, 0, -1)] as $header) {
            foreach ([$get, $buy, $buy + ['auth_token' => $token, 'token' => $token]] as $body) {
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
        }
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
        $this->assertSame(['balance' => 500, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 0, 'advance' => 1])], tcgTourMetaRow($this->uid), 'nothing was bought');

        $levels = \tourMetaLevels(['advance' => 1]);
        $this->assertSame(['success' => true, 'balance' => 500, 'upgrades' => $levels, 'charms' => ['bond' => [], 'use' => [], 'runs' => []], 'decks' => []], $this->accountHost($get));
        $this->assertSame(['success' => true, 'balance' => 350, 'upgrades' => ['rehearsal' => 1] + $levels], $this->accountHost($buy));
        $this->assertSame(['success' => true, 'balance' => 50, 'upgrades' => ['rehearsal' => 2] + $levels], $this->accountHost($buy));
        $this->assertSame(['success' => false, 'code' => 'medals_short', 'balance' => 50, 'upgrades' => ['rehearsal' => 2] + $levels], $this->accountHost($buy));
        $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], $this->accountHost(['id' => 'x'] + $buy));
        $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], $this->accountHost(['op' => 'meta_buy', 'discord_id' => $this->uid]));
        $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], $this->accountHost(['op' => 'meta_get', 'discord_id' => '  ']));
        $this->assertSame(['success' => false, 'code' => 'upgrade_invalid'], $this->accountHost(['op' => 'meta_buy', 'discord_id' => ['x'], 'id' => 'rehearsal']));
        // An account that has no row yet reads as zeros and gets none from being read.
        $fresh = 'test_tourmeta_' . bin2hex(random_bytes(4));
        $this->assertSame(['success' => true, 'balance' => 0, 'upgrades' => \tourMetaLevels(['rehearsal' => 0, 'stamina' => 0, 'advance' => 0]), 'charms' => ['bond' => [], 'use' => [], 'runs' => []], 'decks' => []], $this->accountHost(['op' => 'meta_get', 'discord_id' => $fresh]));
        $stmt = tcgDb()->prepare('SELECT COUNT(*) FROM tcg_tour_meta WHERE discord_id = ?');
        $stmt->execute([$fresh]);
        $this->assertSame(0, intval($stmt->fetchColumn()));
        // An unknown "op" is not a meta operation: it is read as a payout and needs a run id.
        try {
            $this->accountHost(['op' => 'meta_reset', 'discord_id' => $this->uid]);
            $this->fail('expected a rejection');
        } catch (\Throwable $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame(50, tcgTourMetaRow($this->uid)['balance']);

        $fn = file_get_contents(dirname(__DIR__, 2) . '/tour_payout.php');
        $at = strpos($fn, 'function tcgApiTourApplyResult');
        $this->assertLessThan(strpos($fn, 'tcgTourMetaOp(', $at), strpos($fn, 'tcgRequireInternalMatchSecret();', $at), 'the secret is checked before any operation');
    }

    /** Item 6: a signed-in run from before the map is ended by its next call and is paid the Coins it had earned. */
    public function testAnOldSignedInRunIsEndedAndPaidItsCoins(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        tcgDb()->prepare("DELETE FROM tcg_coin_grants WHERE discord_id = ? AND room_id LIKE 'TOUR%'")->execute([$uid]);
        $this->setMeta($uid, 0);
        $makeOld = function () use ($uid): array {
            $this->tourFreshIp();
            [$cred] = $this->tourNew(['deck' => 'muse']);
            $this->tourPatchRun($cred, static function (array &$run): void {
                $first = $run['plan']['layers'][0][0];
                $stops = [];
                foreach (['sprint', 'sprint', 'encore', 'head', 'boss'] as $i => $kind) {
                    $stops[] = ['index' => $i, 'kind' => $kind, 'venue' => 'street', 'cpu_difficulty' => 'easy', 'head' => ['p1' => 2, 'p2' => 2], 'first' => 'p1', 'opp' => $first['opp'], 'offer' => $first['offer']];
                }
                $run['v'] = 1;
                $run['plan'] = ['stops' => $stops];
                $run['stop'] = 1;
                $run['stage'] = 'ready';
                $run['coins']['earned'] = 30;
                $run['results'] = [['stop' => 0, 'attempt' => 0, 'kind' => 'sprint', 'won' => true, 'turns' => 5, 'end_reason' => 'game', 'room_id' => 'AAAAAAAA', 'at' => time()]];
                unset($run['path'], $run['wallet'], $run['bank'], $run['perks'], $run['meta'], $run['shop']);
            });
            return $cred;
        };
        $grant = static function (array $cred) use ($uid): ?int {
            $stmt = tcgDb()->prepare('SELECT amount FROM tcg_coin_grants WHERE room_id = ? AND discord_id = ?');
            $stmt->execute(['TOUR' . $cred['run_id'], $uid]);
            $val = $stmt->fetchColumn();
            return $val === false ? null : intval($val);
        };

        // tour_state: ended and paid in the same call.
        $before = tcgGetCoins($uid);
        $cred = $makeOld();
        $resp = \apiTourState($cred + $this->tourActionExtra);
        $this->assertTrue($resp['success']);
        $this->assertSame(['abandoned', 'done'], [$resp['run']['status'], $resp['run']['stage']]);
        $this->assertSame(['earned' => 30, 'state' => 'paid', 'granted' => 30, 'capped' => false, 'balance' => $before + 30, 'run_cap' => 600], $resp['run']['coins']);
        $this->assertSame(30, $grant($cred));
        $this->assertSame($before + 30, tcgGetCoins($uid));
        $this->assertSame(0, tcgTourMetaRow($uid)['balance'], 'an old run has no Medals');
        $this->tourFreshIp();
        \apiTourState($cred + $this->tourActionExtra);
        $this->assertSame($before + 30, tcgGetCoins($uid), 'once');

        // Ended by another action: the Coins stay owed, and are paid by the run's next tour_state.
        foreach (['tour_match_start', 'tour_route_pick'] as $name) {
            $before = tcgGetCoins($uid);
            $cred = $makeOld();
            $resp = $name === 'tour_match_start'
                ? \apiTourMatchStart($cred + ['name' => 'Aki'] + $this->tourActionExtra)
                : \apiTourRoutePick($cred + ['stop' => 1, 'lane' => 0] + $this->tourActionExtra);
            $this->assertFalse($resp['success'], $name);
            $stored = $this->tourRun($cred);
            $this->assertSame(['abandoned', 30], [$stored['status'], $stored['coins']['earned']], $name);
            $this->assertContains($stored['coins']['state'], ['pending', 'paid'], "$name: the Coins are owed or paid, never dropped");
            $this->tourFreshIp();
            $resp = \apiTourState($cred + $this->tourActionExtra);
            $this->assertSame(['paid', 30], [$resp['run']['coins']['state'], $resp['run']['coins']['granted']], $name);
            $this->assertSame($before + 30, tcgGetCoins($uid), $name);
            $this->assertSame(30, $grant($cred), $name);
        }
        $this->assertSame([], \tourOwedList($uid));
    }
}
