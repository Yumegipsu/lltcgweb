<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use LLTCG\Game\Store\GameStoreInterface;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour, smaller review findings on the server:
 *  E2  tour_forfeit_stop must not answer "done" when the room could not be given up
 *  A7  a player name is escaped once in the room, not twice
 *  S2  a plan that names a card the catalog lacks is refused when the run is created
 *  C5  the run view says whether the asker is the account the run pays ("mine")
 *  D9  one draft offer never shows the same card name twice
 *  C4  the coin-grant table has the index the 24-hour sum needs
 */
final class TourReviewServerSmallTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        \tourViewerSet(null);
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    public function testForfeitSaysSoWhenTheRoomCouldNotBeGivenUp(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $start = $this->tourStart($cred);
        $real = \tcgResolveGameStore();
        $busy = new class($real) implements GameStoreInterface {
            public function __construct(private GameStoreInterface $inner) {}
            public function load(string $roomId): ?array { return $this->inner->load($roomId); }
            public function save(string $roomId, array $state): void { $this->inner->save($roomId, $state); }
            public function withLock(string $roomId, callable $fn, ?float $timeoutSec = null): mixed { throw new \Exception('Lock timeout'); }
            public function delete(string $roomId): void { $this->inner->delete($roomId); }
            public function normalizeRoomId(string $roomId): string { return $this->inner->normalizeRoomId($roomId); }
        };
        \tcgSetGameStore($busy);
        try {
            $resp = \apiTourForfeitStop($cred + ['stop' => 0, 'attempt' => 0]);
        } finally {
            \tcgSetGameStore($real);
        }
        $this->assertFalse($resp['success']);
        $this->assertSame('room_busy', $resp['code']);
        $this->assertSame(['match', 3], [$resp['run']['stage'], $resp['run']['stamina']], 'nothing was given up');
        $this->assertSame($start['room_id'], $resp['run']['room']['room_id']);
        $this->assertNotSame('finished', \loadGame($start['room_id'])['status']);

        // Tried again with the room free: the stop is given up, once.
        $this->tourFreshIp();
        $resp = \apiTourForfeitStop($cred + ['stop' => 0, 'attempt' => 0]);
        $this->assertTrue($resp['success']);
        $this->assertSame(['route', 2, 1], [$resp['run']['stage'], $resp['run']['stamina'], $resp['run']['stop']]);
        $this->assertSame('finished', \loadGame($start['room_id'])['status']);
    }

    public function testAPlayerNameIsEscapedOnceInTheRoom(): void
    {
        $raw = 'Tom & "Jerry" <3';
        [$cred] = $this->tourNew(['deck' => 'muse', 'name' => $raw]);
        $this->assertSame($raw, $this->tourRun($cred)['name'], 'the run keeps the name as typed');
        $resp = \apiTourMatchStart($cred + ['name' => $raw]);
        $this->assertTrue($resp['success']);
        $room = \loadGame($resp['room_id']);
        $this->assertSame(htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $room['players']['p1']['name']);
        $this->assertStringNotContainsString('&amp;amp;', $room['players']['p1']['name']);
        $this->assertStringNotContainsString('<', $room['players']['p1']['name']);

        // A name the engine would take for a CPU seat still becomes "Player", also when it only
        // looks like one after escaping.
        $this->assertSame('Player', \tourCleanName('CPU (Hard)'));
        $this->assertSame('Player', \tourCleanName("  \x01 "));
        $this->assertSame('Aki', \tourSafeName('Aki'));
        $this->assertSame(24, mb_strlen(\tourCleanName(str_repeat('あ', 40))));
    }

    public function testAPlanThatNamesAnUnknownCardIsNotPlayable(): void
    {
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        $map = \tcgBuildCardMap($data);
        $plan = \tourPlanBuild(\tourSeedEncode(1, 'muse', 31337), $pool, $data);
        $this->assertSame([], \tourPlanMissingCards($plan, $map));

        // One card of every kind of place a plan names cards in.
        $named = ['deck' => $plan['deck']['main'][0]];
        foreach ($plan['layers'] as $nodes) {
            foreach ($nodes as $node) {
                $named += array_filter([
                    'offer' => $node['offer'][1] ?? null,
                    'opponent deck' => $node['opp']['main'][7] ?? null,
                    'opponent Stage' => $node['stage'][0]['card'] ?? null,
                    'shop' => $node['stock']['cards'][2]['no'] ?? null,
                    'boss' => $node['boss']['stage_card'] ?? null,
                    'encore' => $node['encore']['solution']['card'] ?? null,
                ]);
            }
        }
        foreach (['deck', 'offer', 'opponent deck', 'opponent Stage', 'shop', 'boss'] as $place) {
            $this->assertArrayHasKey($place, $named);
        }
        foreach ($named as $place => $no) {
            $less = $map;
            foreach (\tcgCardNoLookupKeys((string)$no) as $key) {
                unset($less[$key]);
            }
            $this->assertContains((string)$no, \tourPlanMissingCards($plan, $less), "missing $no ($place) is reported");
        }
        // The Encore board, on a map that has one for sure.
        $plan = \tourPlanBuild(\tourSeedEncode(1, 'muse', 31337), $pool, $data, self::tourEncoreLayers());
        $no = (string)$plan['layers'][1][0]['encore']['solution']['card'];
        $less = $map;
        foreach (\tcgCardNoLookupKeys($no) as $key) {
            unset($less[$key]);
        }
        $this->assertContains($no, \tourPlanMissingCards($plan, $less));
        $this->assertSame([], \tourPlanMissingCards($plan, $map));
    }

    public function testTheRunViewSaysWhoseRunItIs(): void
    {
        // A signed-in run.
        [$uid] = $this->tourLogin(1);
        [$cred, $resp] = $this->tourNew(['deck' => 'muse']);
        $this->assertTrue($resp['run']['signed_in']);
        $this->assertTrue($resp['run']['mine']);
        $this->assertTrue(\apiTourState($cred + $this->tourActionExtraPublic())['run']['mine'], 'same login');

        // The same browser, signed out or signed in as someone else.
        $this->tourSignedOut();
        $this->tourFreshIp();
        $view = \apiTourState($cred)['run'];
        $this->assertFalse($view['mine'], 'a guest is not the account this run pays');
        $this->assertTrue($view['signed_in']);
        $this->tourLogin(2);
        $this->tourFreshIp();
        $this->assertFalse(\apiTourState($cred + $this->tourActionExtraPublic())['run']['mine'], 'another account');

        // A guest run belongs to whoever holds it.
        $this->tourSignedOut();
        $this->tourFreshIp();
        [$guest, $resp] = $this->tourNew(['deck' => 'muse']);
        $this->assertTrue($resp['run']['mine']);
        $this->assertFalse($resp['run']['signed_in']);
        $this->tourLogin(1);
        $this->tourFreshIp();
        $this->assertTrue(\apiTourState($guest + $this->tourActionExtraPublic())['run']['mine']);

        // The account id itself never leaves the server.
        $this->assertStringNotContainsString((string)$uid, json_encode($view));
    }

    public function testOneOfferNeverShowsTheSameNameTwice(): void
    {
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        $map = \tcgBuildCardMap($data);
        $offers = 0;
        foreach (\TOUR_SEED_STARTERS as $s => $key) {
            for ($i = 0; $i < 25; $i++) {
                $code = \tourSeedEncode(1, $key, ($s * 7000003 + $i * 3311177 + 29) % (\TOUR_SEED_N_MAX + 1));
                $plan = \tourPlanBuild($code, $pool, $data);
                foreach ($plan['layers'] as $nodes) {
                    foreach ($nodes as $node) {
                        $lists = [];
                        if (!empty($node['offer'])) {
                            $lists['offer'] = $node['offer'];
                        }
                        if (!empty($node['stock']['cards'])) {
                            $lists['shop'] = array_column($node['stock']['cards'], 'no');
                        }
                        foreach ($lists as $what => $list) {
                            $this->assertCount(3, $list);
                            $names = array_map(static fn($no) => (string)$map[$no]['name'], $list);
                            $this->assertCount(3, array_unique($names), "$code node {$node['id']} $what: " . implode(' / ', $names));
                            $this->assertCount(3, array_unique(array_map('tcgDeckCopyIdentity', $list)), "$code node {$node['id']} $what");
                            $offers++;
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(7 * 25 * 10, $offers);
    }

    public function testCoinGrantsHaveTheIndexTheDailySumNeeds(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        $db = \tcgDb();
        $cols = [];
        foreach ($db->query("PRAGMA index_info('idx_tcg_coin_grants_user_time')")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $cols[] = $row['name'];
        }
        $this->assertSame(['discord_id', 'created_at'], $cols);
        $plan = $db->query("EXPLAIN QUERY PLAN SELECT COALESCE(SUM(amount), 0) FROM tcg_coin_grants WHERE discord_id = 'x' AND room_id LIKE 'TOUR%' AND created_at >= 5")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('idx_tcg_coin_grants_user_time', json_encode($plan));
    }
}
