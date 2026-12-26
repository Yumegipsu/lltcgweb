<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use LLTCG\Tests\Engine\TourTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour — Past Tours: a completed Tour of a signed-in player is kept with the build that
 * finished it, can be listed and read back by that account only, and nothing else is kept.
 */
final class TourArchiveTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    private function wipe(string $uid): void
    {
        tcgTourArchiveEnsureSchema();
        tcgDb()->prepare('DELETE FROM tcg_tour_archive WHERE discord_id = ?')->execute([$uid]);
    }

    private function entry(string $runId, int $endedAt): array
    {
        return ['v' => 1, 'run_id' => $runId, 'status' => 'cleared', 'ended_at' => $endedAt, 'starter' => 'sunshine',
            'results' => [['leg' => 0, 'stop' => 0, 'kind' => 'sprint', 'won' => true, 'turns' => 6]],
            'deck' => ['main' => ['A', 'B'], 'energy' => []], 'mods' => [], 'relics' => ['x']];
    }

    /** A signed-in Tour played to the end is kept, with its final deck and every match. */
    public function testCompletedSignedInTourIsKeptWithItsBuild(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;

        [$cred] = $this->tourNew(['deck' => 'sunshine', 'name' => 'Aki']);
        $this->assertSame('', $this->tourRun($cred)['archive'] ?? '', 'nothing is kept while the Tour is being played');
        $this->assertSame([], apiTourArchive($auth)['archive']);

        $final = $this->tourPlayRunToClear($cred, true)['run'];
        $this->assertSame('cleared', $final['status']);
        $this->assertSame('saved', $final['archive']);

        $list = apiTourArchive($auth);
        $this->assertTrue($list['success']);
        $this->assertCount(1, $list['archive']);
        $row = $list['archive'][0];
        $this->assertSame($cred['run_id'], $row['run_id']);
        $this->assertSame('sunshine', $row['starter']);
        $this->assertSame($final['stamina'], $row['stamina']);
        $this->assertGreaterThan(0, $row['won']);
        $this->assertSame(1, $row['lost'], 'the one boss loss on the way is counted');

        $one = apiTourArchive(['run' => $cred['run_id']] + $auth);
        $this->assertTrue($one['success']);
        $e = $one['entry'];
        $this->assertSame($final['deck'], $e['deck'], 'the deck that finished the Tour');
        $this->assertSame($final['mods'], $e['mods']);
        $this->assertSame($final['relics'], $e['relics']);
        $this->assertSame($final['swaps'], $e['swaps']);
        $this->assertSame($final['wallet'], $e['wallet']);
        $this->assertSame($final['seed'], $e['seed']);
        $this->assertSame($final['coins']['granted'], $e['coins']['granted'], 'what the Tour really paid');
        $this->assertSame($row['won'] + $row['lost'], count($e['results']));
        foreach ($e['results'] as $res) {
            $this->assertSame(['leg', 'stop', 'kind', 'won', 'turns'], array_keys($res));
        }
        // Nothing of the run's secrets or of the account is in what is kept.
        $json = json_encode($e);
        foreach (['run_token', 'token', 'uid', 'discord', $uid, 'room_id'] as $never) {
            $this->assertStringNotContainsString('"' . $never, $json);
        }

        // Asking again keeps one copy and does not change it.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('saved', apiTourState($cred + $auth)['run']['archive']);
        }
        $this->assertSame($e, apiTourArchive(['run' => $cred['run_id']] + $auth)['entry']);
        $this->assertCount(1, apiTourArchive($auth)['archive']);
        $this->wipe($uid);
    }

    /** A Tour that was lost or left is not a past success. */
    public function testFailedAndAbandonedToursAreNotKept(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        [$cred] = $this->tourNew(['deck' => 'sunshine', 'name' => 'Aki']);
        $this->tourWalk($cred);
        $this->tourPlayStop($cred, true);
        $out = apiTourAbandon($cred + $this->tourActionExtra);
        $this->assertTrue($out['success']);
        $this->assertSame('', $out['run']['archive']);
        $this->assertSame([], apiTourArchive($this->tourActionExtra)['archive']);
    }

    /** A guest has no archive, and a guest's completed Tour asks for nothing. */
    public function testGuestsHaveNoArchive(): void
    {
        $this->assertSame('sign_in_required', apiTourArchive([])['code']);
        $run = ['run_id' => 'AAAAAAAAAAAA', 'uid' => null, 'status' => 'cleared'];
        tourRunMarkPayoutDue($run);
        $this->assertArrayNotHasKey('archive', $run);
    }

    /** The account host: one copy per run, read only by its account, newest first, a bounded number. */
    public function testAccountHostKeepsOneCopyPerRunForItsAccountOnly(): void
    {
        $a = 'test_tourarch_' . bin2hex(random_bytes(4));
        $b = 'test_tourarch_' . bin2hex(random_bytes(4));
        tcgEnsureUser($a);
        tcgEnsureUser($b);
        $id = static fn(int $n): string => strtoupper(str_pad(dechex($n), 12, 'a', STR_PAD_LEFT));

        $this->assertSame(['success' => true], tcgTourArchivePut($a, $id(1), $this->entry($id(1), 1000)));
        // The first copy stays.
        $changed = ['starter' => 'other'] + $this->entry($id(1), 2000);
        $this->assertSame(['success' => true], tcgTourArchivePut($a, $id(1), $changed));
        $this->assertSame('sunshine', tcgTourArchiveGet($a, $id(1))['starter']);
        $this->assertNull(tcgTourArchiveGet($b, $id(1)), 'another account cannot read it');
        $this->assertSame([], tcgTourArchiveList($b));

        // Not a completed Tour, a bad id, too large: refused.
        $this->assertFalse(tcgTourArchivePut($a, $id(2), ['status' => 'failed'] + $this->entry($id(2), 1))['success']);
        $this->assertFalse(tcgTourArchivePut($a, 'nope', $this->entry('nope', 1))['success']);
        $this->assertFalse(tcgTourArchivePut($a, $id(3), ['pad' => str_repeat('x', TOUR_ARCHIVE_MAX_BYTES)] + $this->entry($id(3), 1))['success']);
        $this->assertCount(1, tcgTourArchiveList($a));

        for ($n = 10; $n < 10 + TOUR_ARCHIVE_KEEP + 5; $n++) {
            tcgTourArchivePut($a, $id($n), $this->entry($id($n), 5000 + $n));
        }
        $list = tcgTourArchiveList($a);
        $this->assertCount(TOUR_ARCHIVE_KEEP, $list, 'only the newest are kept');
        $this->assertSame($id(10 + TOUR_ARCHIVE_KEEP + 4), $list[0]['run_id'], 'newest first');
        $this->assertNull(tcgTourArchiveGet($a, $id(1)), 'the oldest made room');
        $this->assertSame(['won' => 1, 'lost' => 0, 'relics' => 1], array_intersect_key($list[0], ['won' => 1, 'lost' => 1, 'relics' => 1]));

        // The webhook: only with the internal secret, and by operation.
        $body = ['op' => 'archive_list', 'discord_id' => $a];
        try {
            tcgApiTourApplyResult($body);
            $this->fail('the webhook answered without the internal secret');
        } catch (\Exception $e) {
            $this->assertSame('Unauthorized', $e->getMessage());
        }
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = tcgInternalMatchSecret();
        $this->assertCount(TOUR_ARCHIVE_KEEP, tcgApiTourApplyResult($body)['archive']);
        $this->assertSame('run_not_found', tcgApiTourApplyResult(['op' => 'archive_get', 'discord_id' => $b, 'run_id' => $list[0]['run_id']])['code']);
        $this->assertSame($list[0]['run_id'], tcgApiTourApplyResult(['op' => 'archive_get', 'discord_id' => $a, 'run_id' => $list[0]['run_id']])['entry']['run_id']);
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);

        tcgDb()->prepare('DELETE FROM tcg_tour_archive WHERE discord_id IN (?, ?)')->execute([$a, $b]);
    }

    /** When the account host does not answer, the Tour stays "pending" and is saved on a later ask. */
    public function testSavingIsRetriedUntilTheAccountHostAnswers(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;
        [$cred] = $this->tourNew(['deck' => 'sunshine', 'name' => 'Aki']);

        $prevPost = $GLOBALS['__tcg_tour_payout_post'] ?? null;
        $prevStore = getenv('TCG_GAME_STORE');
        $down = true;
        if (tcgInternalMatchSecret() === '') {
            putenv('TCG_INTERNAL_MATCH_SECRET=test-secret-' . getmypid());
        }
        $secret = tcgInternalMatchSecret();
        $GLOBALS['__tcg_tour_payout_post'] = static function (array $payload) use (&$down, $secret): ?array {
            if ($down && str_starts_with((string)($payload['op'] ?? ''), 'archive_')) {
                return null;
            }
            $_SERVER['HTTP_X_TCG_INTERNAL_SECRET'] = $secret;
            try {
                return json_decode(json_encode(tcgApiTourApplyResult(json_decode(json_encode($payload), true))), true);
            } finally {
                unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
            }
        };
        putenv('TCG_GAME_STORE=redis');
        try {
            $final = $this->tourPlayRunToClear($cred, false)['run'];
            $this->assertSame('cleared', $final['status']);
            $this->assertSame('pending', $final['archive']);
            $this->assertSame('paid', $final['coins']['state'], 'the payout does not wait for the archive');
            $this->assertSame('tour_unavailable', apiTourArchive($auth)['code']);
            $down = false;
            $this->assertSame('saved', apiTourState($cred + $auth)['run']['archive']);
            $this->assertSame($cred['run_id'], apiTourArchive($auth)['archive'][0]['run_id']);
        } finally {
            putenv($prevStore === false ? 'TCG_GAME_STORE' : 'TCG_GAME_STORE=' . $prevStore);
            $GLOBALS['__tcg_tour_payout_post'] = $prevPost;
            $this->wipe($uid);
        }
    }
}
