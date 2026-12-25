<?php

declare(strict_types=1);

namespace LLTCG\Tests\Social;

use PHPUnit\Framework\TestCase;

/**
 * Physical collection on profiles: real-life cards a player records. Own tables, visible to anyone who
 * can open the profile, and never part of the in-game collection.
 */
final class PhysicalCollectionTest extends TestCase
{
    private const DEV1 = '900000000000000001';
    private const DEV2 = '900000000000000002';

    /** @var list<string> */
    private array $users = [];
    /** @var list<string> */
    private array $cards = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('tcgApiPhysicalGet')) {
            if (!defined('TCG_ACCOUNT_LIB_ONLY')) {
                define('TCG_ACCOUNT_LIB_ONLY', true);
            }
            require_once dirname(__DIR__, 2) . '/account.php';
        }
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        $data = tcgLoadCardsData();
        $this->cards = [];
        foreach ($data['cards'] as $c) {
            if (($c['card_type_en'] ?? '') === 'Member') {
                $this->cards[] = (string)$c['card_no'];
                if (count($this->cards) >= 130) {
                    break;
                }
            }
        }
        $this->assertGreaterThanOrEqual(130, count($this->cards));
        foreach ([self::DEV1, self::DEV2] as $id) {
            $this->wipe($id);
        }
        $this->clearRateLimits();
    }

    protected function tearDown(): void
    {
        foreach (array_merge($this->users, [self::DEV1, self::DEV2]) as $id) {
            $this->wipe($id);
        }
        $this->users = [];
        unset($_SERVER['CONTENT_LENGTH']);
        $this->clearRateLimits();
    }

    private function wipe(string $id): void
    {
        $db = tcgDb();
        foreach (['tcg_physical_collection', 'tcg_physical_log', 'tcg_collection', 'tcg_users'] as $table) {
            $db->prepare("DELETE FROM $table WHERE discord_id = ?")->execute([$id]);
        }
    }

    private function clearRateLimits(): void
    {
        foreach (glob(tcgRateLimitDir() . 'physical_*') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function user(string $name = 'Collector'): string
    {
        $id = 'test_phys_' . bin2hex(random_bytes(4));
        tcgEnsureUser($id, ['username' => $name, 'avatar_url' => null]);
        $this->users[] = $id;
        return $id;
    }

    private function token(string $id): string
    {
        return tcgLocalIssueToken($id);
    }

    public function testSchemaExistsAndIsSeparateFromGameCollection(): void
    {
        $tables = tcgDb()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('tcg_physical_collection', $tables);
        $this->assertContains('tcg_physical_log', $tables);
        $this->assertFileExists(dirname(__DIR__, 2) . '/migrations/026_physical_collection.sql');
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/physical_collection.php');
        // The module must not touch the in-game collection table at all.
        $this->assertSame(0, preg_match('/\btcg_collection\b(?!\s*\(in-game)/', preg_replace('~/\*.*?\*/~s', '', $src)));
    }

    public function testAddMergesDuplicatesAndTracksPrintingsSeparately(): void
    {
        $u = $this->user();
        [$a, $b] = $this->cards;
        $res = tcgPhysicalAdd($u, [$a, ['card_no' => $a, 'qty' => 2], ['card_no' => $b, 'qty' => 1]], 1000);
        $this->assertSame(4, $res['added']);
        $this->assertSame([$a => 3, $b => 1], tcgPhysicalMap($u));
        $this->assertSame(['unique' => 2, 'total' => 4], tcgPhysicalSummary($u));
        // A second add of the same printing raises its quantity instead of making a second entry.
        tcgPhysicalAdd($u, [$a], 1010);
        $this->assertSame(4, tcgPhysicalMap($u)[$a]);
        $this->assertSame(2, tcgPhysicalSummary($u)['unique']);
    }

    public function testCardNumbersResolveAcrossPlusForms(): void
    {
        $plus = null;
        foreach (tcgLoadCardsData()['cards'] as $c) {
            if (str_contains((string)$c['card_no'], '＋')) {
                $plus = (string)$c['card_no'];
                break;
            }
        }
        if ($plus === null) {
            $this->markTestSkipped('no fullwidth plus card in catalog');
        }
        $u = $this->user();
        tcgPhysicalAdd($u, [str_replace('＋', '+', $plus)], 1000);
        $this->assertSame([$plus => 1], tcgPhysicalMap($u));
    }

    public function testUnknownCardAndBadQuantityRejectTheWholeBatch(): void
    {
        $u = $this->user();
        foreach ([
            [$this->cards[0], 'NOT-A-REAL-CARD-001'],
            [['card_no' => $this->cards[0], 'qty' => 0]],
            [['card_no' => $this->cards[0], 'qty' => 100]],
            [],
            'nope',
        ] as $bad) {
            try {
                tcgPhysicalAdd($u, $bad, 1000);
                $this->fail('expected rejection');
            } catch (\Exception $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
        $this->assertSame([], tcgPhysicalMap($u));
        $this->assertSame([], tcgPhysicalTimeline($u)['entries']);
    }

    public function testCaps(): void
    {
        $u = $this->user();
        // Batch size.
        try {
            tcgPhysicalAdd($u, array_slice($this->cards, 0, TCG_PHYSICAL_MAX_BATCH + 1), 1000);
            $this->fail('expected batch cap');
        } catch (\Exception $e) {
            $this->assertSame(400, $e->getCode());
        }
        // Distinct-card cap (lowered here; the real one is TCG_PHYSICAL_MAX_ENTRIES).
        tcgPhysicalAdd($u, array_slice($this->cards, 0, 3), 1000, 3);
        try {
            tcgPhysicalAdd($u, [$this->cards[3]], 1001, 3);
            $this->fail('expected collection cap');
        } catch (\Exception $e) {
            $this->assertStringContainsString('full', $e->getMessage());
        }
        // More copies of a card already held still fit under the cap.
        tcgPhysicalAdd($u, [$this->cards[0]], 1002, 3);
        $this->assertSame(2, tcgPhysicalMap($u)[$this->cards[0]]);
        // Quantity stops at the per-card maximum.
        tcgPhysicalAdd($u, [['card_no' => $this->cards[1], 'qty' => 99]], 1003, 3);
        $this->assertSame(TCG_PHYSICAL_MAX_QTY, tcgPhysicalMap($u)[$this->cards[1]]);
        $this->assertGreaterThan(0, TCG_PHYSICAL_MAX_ENTRIES);
    }

    public function testOversizedRequestIsRejected(): void
    {
        tcgEnsureUser(self::DEV1, ['username' => 'LocalDev1', 'avatar_url' => null]);
        $_SERVER['CONTENT_LENGTH'] = (string)(TCG_PHYSICAL_MAX_BODY_BYTES + 1);
        try {
            tcgApiPhysicalAdd(['token' => $this->token(self::DEV1), 'cards' => [$this->cards[0]]]);
            $this->fail('expected 413');
        } catch (\Exception $e) {
            $this->assertSame(413, $e->getCode());
        }
        $this->assertSame([], tcgPhysicalMap(self::DEV1));
    }

    public function testSetQuantityAndRemoveKeepTimelineInStep(): void
    {
        $u = $this->user();
        [$a, $b] = $this->cards;
        tcgPhysicalAdd($u, [['card_no' => $a, 'qty' => 2]], 1000);
        tcgPhysicalAdd($u, [['card_no' => $a, 'qty' => 3], $b], 10000);
        // Lowering trims the newest adds first: 5 -> 3 leaves 2 (old) + 1 (new).
        $res = tcgPhysicalSetQty($u, $a, 3, 20000);
        $this->assertSame(2, $res['removed']);
        $tl = tcgPhysicalTimeline($u)['entries'];
        $this->assertCount(2, $tl);
        $this->assertSame(2, $tl[0]['count']);
        $this->assertSame(2, $tl[1]['count']);
        // Raising is an add with its own timeline entry.
        $res = tcgPhysicalSetQty($u, $a, 4, 30000);
        $this->assertSame(1, $res['added']);
        $this->assertCount(3, tcgPhysicalTimeline($u)['entries']);
        // Removing drops the card and every timeline row for it.
        $res = tcgPhysicalSetQty($u, $a, 0, 40000);
        $this->assertSame(4, $res['removed']);
        $this->assertSame([], $res['rows']);
        $this->assertSame([$b => 1], tcgPhysicalMap($u));
        $tl = tcgPhysicalTimeline($u)['entries'];
        $this->assertCount(1, $tl);
        $this->assertSame([['card_no' => $b, 'qty' => 1]], $tl[0]['cards']);
        // The timeline always sums to what is held.
        $this->assertSame(tcgPhysicalSummary($u)['total'], array_sum(array_column($tl, 'count')));
    }

    public function testRemoveManyDropsCardsAndTheirTimelineRows(): void
    {
        $u = $this->user();
        [$a, $b, $c, $d] = $this->cards;
        tcgPhysicalAdd($u, [['card_no' => $a, 'qty' => 3], $b, $c], 1000);
        // $d is not held: ignored. Duplicates count once.
        $res = tcgPhysicalRemoveMany($u, [$a, $a, $c, $d]);
        $this->assertSame(4, $res['removed']);
        $this->assertEqualsCanonicalizing([$a, $c], $res['card_nos']);
        $this->assertSame([$b => 1], tcgPhysicalMap($u));
        $tl = tcgPhysicalTimeline($u)['entries'];
        $this->assertCount(1, $tl);
        $this->assertSame(1, $tl[0]['count']);
        foreach ([[], 'x', array_slice($this->cards, 0, TCG_PHYSICAL_MAX_BATCH + 1), [['card_no' => $b]]] as $bad) {
            try {
                tcgPhysicalRemoveMany($u, $bad);
                $this->fail('expected rejection');
            } catch (\Exception $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
        $this->assertSame([$b => 1], tcgPhysicalMap($u));
        // Through the API it only ever touches the caller.
        tcgEnsureUser(self::DEV1, ['username' => 'LocalDev1', 'avatar_url' => null]);
        tcgPhysicalAdd(self::DEV1, [$a, $b], 1000);
        $out = tcgApiPhysicalRemove(['token' => $this->token(self::DEV1), 'user_id' => $u, 'cards' => [$b]]);
        $this->assertSame(1, $out['removed']);
        $this->assertSame(['unique' => 1, 'total' => 1], $out['summary']);
        $this->assertSame([$b => 1], tcgPhysicalMap($u));
        $this->assertSame([$a => 1], tcgPhysicalMap(self::DEV1));
    }

    public function testSetManyHoldsSeveralCopiesAndRemoves(): void
    {
        $u = $this->user();
        [$a, $b, $c, $d] = $this->cards;
        tcgPhysicalAdd($u, [$a, ['card_no' => $b, 'qty' => 5]], 1000);
        // One save: 4 copies of a card already held, 3 of a new one, fewer of another, and one not held set to 0.
        $res = tcgPhysicalSetMany($u, [
            ['card_no' => $a, 'qty' => 4],
            ['card_no' => $c, 'qty' => 3],
            ['card_no' => $b, 'qty' => 2],
            ['card_no' => $d, 'qty' => 0],
        ], 50000);
        $this->assertSame(6, $res['added']);
        $this->assertSame(3, $res['removed']);
        $this->assertEquals([$a => 4, $b => 2, $c => 3], tcgPhysicalMap($u));
        $this->assertSame(['unique' => 3, 'total' => 9], tcgPhysicalSummary($u));
        $tl = tcgPhysicalTimeline($u)['entries'];
        $this->assertSame(9, array_sum(array_column($tl, 'count')));
        $this->assertSame(6, $tl[0]['count']);
        // Setting 0 removes; the rest of the list still applies.
        $res = tcgPhysicalSetMany($u, [['card_no' => $a, 'qty' => 0], ['card_no' => $b, 'qty' => 99]], 90000);
        $this->assertSame([$a], $res['gone']);
        $this->assertEquals([$b => 99, $c => 3], tcgPhysicalMap($u));
        // A bad entry rejects the whole list and writes nothing.
        foreach ([
            [['card_no' => $c, 'qty' => 1], ['card_no' => 'NOT-A-CARD', 'qty' => 2]],
            [['card_no' => $c, 'qty' => 1], ['card_no' => $b, 'qty' => 100]],
            [['card_no' => $c, 'qty' => -1]],
            [$c],
            [],
        ] as $bad) {
            try {
                tcgPhysicalSetMany($u, $bad, 95000);
                $this->fail('expected rejection');
            } catch (\Exception $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
        $this->assertEquals([$b => 99, $c => 3], tcgPhysicalMap($u));
        // The distinct-card cap still applies, but swapping one card for another at the cap works.
        try {
            tcgPhysicalSetMany($u, [['card_no' => $d, 'qty' => 2]], 96000, 2);
            $this->fail('expected cap');
        } catch (\Exception $e) {
            $this->assertStringContainsString('full', $e->getMessage());
        }
        tcgPhysicalSetMany($u, [['card_no' => $d, 'qty' => 2], ['card_no' => $c, 'qty' => 0]], 97000, 2);
        $this->assertEquals([$b => 99, $d => 2], tcgPhysicalMap($u));
        // API: caller only.
        tcgEnsureUser(self::DEV1, ['username' => 'LocalDev1', 'avatar_url' => null]);
        $out = tcgApiPhysicalSetMany(['token' => $this->token(self::DEV1), 'user_id' => $u, 'cards' => [['card_no' => $a, 'qty' => 7]]]);
        $this->assertSame(['unique' => 1, 'total' => 7], $out['summary']);
        $this->assertEquals([$b => 99, $d => 2], tcgPhysicalMap($u));
    }

    public function testTimelineGroupsAddsMadeCloseTogether(): void
    {
        $u = $this->user();
        $gap = TCG_PHYSICAL_GROUP_GAP_SEC;
        $t = 100000;
        // One sitting: three saves, each within the gap of the one before (the whole run is longer than one gap).
        tcgPhysicalAdd($u, array_slice($this->cards, 0, 5), $t);
        tcgPhysicalAdd($u, array_slice($this->cards, 5, 4), $t + $gap - 10);
        tcgPhysicalAdd($u, array_slice($this->cards, 9, 3), $t + 2 * $gap - 20);
        // A lone add much later is its own entry.
        tcgPhysicalAdd($u, [$this->cards[20]], $t + 10 * $gap);
        // Just past the gap: a separate entry again.
        tcgPhysicalAdd($u, [$this->cards[21], $this->cards[22]], $t + 11 * $gap + 1);

        $tl = tcgPhysicalTimeline($u);
        $this->assertNull($tl['next_before']);
        $this->assertSame([2, 1, 12], array_column($tl['entries'], 'count'));
        $this->assertSame([2, 1, 12], array_column($tl['entries'], 'unique'));
        $big = $tl['entries'][2];
        $this->assertSame($t, $big['from']);
        $this->assertSame($t + 2 * $gap - 20, $big['at']);
        $this->assertCount(TCG_PHYSICAL_TIMELINE_CARDS, $big['cards']);
        $this->assertSame([['card_no' => $this->cards[20], 'qty' => 1]], $tl['entries'][1]['cards']);
    }

    public function testTimelinePaging(): void
    {
        $u = $this->user();
        for ($i = 0; $i < 7; $i++) {
            tcgPhysicalAdd($u, [$this->cards[$i]], 100000 + $i * 10 * TCG_PHYSICAL_GROUP_GAP_SEC);
        }
        $seen = [];
        $before = 0;
        $pages = 0;
        do {
            $page = tcgPhysicalTimeline($u, $before, 3);
            foreach ($page['entries'] as $e) {
                $seen[] = $e['cards'][0]['card_no'];
            }
            $before = (int)($page['next_before'] ?? 0);
            $pages++;
        } while ($before > 0 && $pages < 10);
        $this->assertSame(3, $pages);
        $this->assertSame(array_reverse(array_slice($this->cards, 0, 7)), $seen);
    }

    public function testNeverCountsForDeckLegalityOrTheGameCollection(): void
    {
        $u = $this->user();
        $card = $this->cards[0];
        tcgPhysicalAdd($u, [['card_no' => $card, 'qty' => 4]], 1000);
        // The in-game collection is untouched.
        $owned = tcgGetCollectionMap($u);
        $this->assertSame(0, tcgOwnedQtyForCardNo($owned, $card));
        $this->assertSame(0, tcgCollectionTotalCards($u));
        // A deck using that card is still rejected for not owning it.
        $cardMap = tcgBuildCardMap(tcgLoadCardsData());
        $check = tcgValidateDeckLists([$card], [], $cardMap, $owned, true);
        $this->assertFalse($check['valid'] ?? false);
        $this->assertNotEmpty(array_filter($check['errors'], static fn($e) => str_contains($e, 'Not enough copies of')));
        // And granting the in-game card does not show up as a physical card.
        tcgAddCardsToCollection($u, [$this->cards[5]]);
        $this->assertSame(1, tcgOwnedQtyForCardNo(tcgGetCollectionMap($u), $this->cards[5]));
        $this->assertArrayNotHasKey($this->cards[5], tcgPhysicalMap($u));
    }

    public function testApiRequiresSignIn(): void
    {
        foreach (['tcgApiPhysicalGet', 'tcgApiPhysicalTimeline', 'tcgApiPhysicalAdd', 'tcgApiPhysicalSet', 'tcgApiPhysicalRemove', 'tcgApiPhysicalSetMany'] as $fn) {
            try {
                $fn(['token' => 'not-a-token', 'cards' => [$this->cards[0]], 'card_no' => $this->cards[0], 'qty' => 1]);
                $this->fail($fn . ' should need auth');
            } catch (\Exception $e) {
                $this->assertSame(401, $e->getCode(), $fn);
            }
        }
    }

    public function testOwnerEditsAndAnotherPlayerSeesItOnTheProfile(): void
    {
        tcgEnsureUser(self::DEV1, ['username' => 'LocalDev1', 'avatar_url' => null]);
        tcgEnsureUser(self::DEV2, ['username' => 'LocalDev2', 'avatar_url' => null]);
        $t1 = $this->token(self::DEV1);
        $t2 = $this->token(self::DEV2);
        [$a, $b, $c] = $this->cards;

        $add = tcgApiPhysicalAdd(['token' => $t1, 'cards' => [['card_no' => $a, 'qty' => 2], $b, $c]]);
        $this->assertTrue($add['success']);
        $this->assertSame(4, $add['added']);
        $this->assertSame(['unique' => 3, 'total' => 4], $add['summary']);
        $this->assertCount(1, $add['timeline']['entries']);

        $mine = tcgApiPhysicalGet(['token' => $t1]);
        $this->assertTrue($mine['is_self']);
        $this->assertCount(3, $mine['cards']);

        // Another signed-in player sees the same cards and timeline, read-only.
        $theirs = tcgApiPhysicalGet(['token' => $t2, 'user_id' => self::DEV1]);
        $this->assertFalse($theirs['is_self']);
        $this->assertSame('LocalDev1', $theirs['owner']['username']);
        $this->assertEqualsCanonicalizing([$a, $b, $c], array_column($theirs['cards'], 'card_no'));
        $this->assertSame(4, $theirs['timeline']['entries'][0]['count']);
        $this->assertSame($theirs['timeline'], tcgApiPhysicalTimeline(['token' => $t2, 'user_id' => self::DEV1])['timeline']);

        // The profile payload carries the summary for the same viewer.
        $profile = tcgApiSocialGetProfile(['token' => $t2, 'user_id' => self::DEV1]);
        $this->assertSame(3, $profile['profile']['physical']['unique']);
        $this->assertSame(4, $profile['profile']['physical']['total']);
        $this->assertEqualsCanonicalizing([$a, $b, $c], $profile['profile']['physical']['recent']);

        // Writes only ever touch the caller's own collection, whatever user_id is sent.
        tcgApiPhysicalSet(['token' => $t2, 'user_id' => self::DEV1, 'card_no' => $a, 'qty' => 0]);
        tcgApiPhysicalAdd(['token' => $t2, 'user_id' => self::DEV1, 'cards' => [$this->cards[9]]]);
        $this->assertSame([$a => 2, $b => 1, $c => 1], tcgPhysicalMap(self::DEV1));
        $this->assertSame([$this->cards[9] => 1], tcgPhysicalMap(self::DEV2));

        // Owner removes one card.
        $set = tcgApiPhysicalSet(['token' => $t1, 'card_no' => $a, 'qty' => 0]);
        $this->assertSame(2, $set['removed']);
        $this->assertSame(['unique' => 2, 'total' => 2], $set['summary']);
        $this->assertEqualsCanonicalizing([$b, $c], array_column(tcgApiPhysicalGet(['token' => $t2, 'user_id' => self::DEV1])['cards'], 'card_no'));
    }

    public function testUnknownPlayerIs404(): void
    {
        tcgEnsureUser(self::DEV1, ['username' => 'LocalDev1', 'avatar_url' => null]);
        try {
            tcgApiPhysicalGet(['token' => $this->token(self::DEV1), 'user_id' => 'nobody_' . bin2hex(random_bytes(4))]);
            $this->fail('expected 404');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function testWritesAreRateLimited(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/config/rate_limit.php');
        $this->assertMatchesRegularExpression("/case 'physical_write':\s*tcgRateLimitCheck\('physical_write', tcgRateLimitAuthKey\(\\\$body, \\\$authToken\), (\d+)/", $src);
        preg_match("/tcgRateLimitCheck\('physical_write', [^,]+, [^,]+\), (\d+)/", $src, $m);
        $max = (int)$m[1];
        $body = ['token' => 'ratelimit-test-' . bin2hex(random_bytes(4))];
        for ($i = 0; $i < $max; $i++) {
            tcgRateLimitForAction('physical_write', $body);
        }
        try {
            tcgRateLimitForAction('physical_write', $body);
            $this->fail('expected 429');
        } catch (\Exception $e) {
            $this->assertSame(429, $e->getCode());
        }
    }
}
