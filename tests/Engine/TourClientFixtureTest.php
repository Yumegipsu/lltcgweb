<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — the fixtures in tests/fixtures/tour/ are what scripts/test_tour_client_contract.mjs
 * feeds to the client. This test replays the start of the same run (the same code, so the same
 * plan) through the API functions and fails when an answer no longer matches its fixture, which
 * means: run `php -d memory_limit=3G scripts/make_tour_fixtures.php` and the client check again.
 *
 * It also pins what both sides read from tables: a text key in every language pack for every venue,
 * node kind, difficulty, run upgrade and permanent upgrade the server can send.
 */
final class TourClientFixtureTest extends TestCase
{
    use TourTestKit;

    /** Values that differ on every run of the same code. */
    private const VOLATILE = ['run_id', 'run_token', 'player_token', 'cpu_token', 'room_id', 'created_at', 'updated_at'];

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

    private function dir(): string
    {
        return dirname(__DIR__) . '/fixtures/tour';
    }

    private function fixture(string $name): array
    {
        $path = $this->dir() . '/' . $name . '.json';
        $this->assertFileExists($path, 'write the fixtures with scripts/make_tour_fixtures.php');
        $data = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($data, $name . '.json');
        return $data;
    }

    /** The answer with everything that changes from run to run blanked, at any depth. */
    private function stable(array $node): array
    {
        foreach ($node as $key => $value) {
            if (in_array($key, self::VOLATILE, true) && $value !== null) {
                $node[$key] = '*';
            } elseif (is_array($value)) {
                $node[$key] = $this->stable($value);
            }
        }
        return $node;
    }

    private function assertMatchesFixture(string $name, array $live): void
    {
        $this->assertSame(
            json_encode($this->stable($this->fixture($name)), JSON_PRETTY_PRINT),
            json_encode($this->stable($live), JSON_PRETTY_PRINT),
            $name . '.json no longer matches what the server answers. Run scripts/make_tour_fixtures.php, then scripts/test_tour_client_contract.mjs.'
        );
    }

    public function testTheFirstStopAnswersMatchTheirFixtures(): void
    {
        [$uid] = $this->tourLogin(1);
        $auth = $this->tourActionExtra;
        // The fixtures were written for an account without permanent upgrades.
        require_once dirname(__DIR__, 2) . '/tour_payout.php';
        \tcgTourMetaEnsureSchema();
        \tcgDb()->prepare("UPDATE tcg_tour_meta SET upgrades = '{}' WHERE discord_id = ?")->execute([$uid]);
        $good = \tourSeedEncode(1, 'liella', 4242);
        $this->assertSame($this->fixture('tour_state_cleared')['run']['seed'], $good, 'the fixtures were written for another code');

        $this->assertMatchesFixture('fail_deck_required', $this->tourApiNew(['name' => 'Aki'] + $auth));
        $this->assertMatchesFixture('fail_seed_invalid', $this->tourApiNew(['seed' => '1C15-NM'] + $auth));
        \tcgTourCharmEnsureSchema();
        \tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
        $this->assertMatchesFixture('fail_charm_invalid', $this->tourApiNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kotori'] + $auth));
        $this->assertMatchesFixture('fail_seed_checksum', $this->tourApiNew(['seed' => substr($good, 0, -1) . (substr($good, -1) === '2' ? '3' : '2')] + $auth));
        $this->assertMatchesFixture('fail_seed_version', $this->tourApiNew(['seed' => '9' . substr($good, 1)] + $auth));

        $new = $this->tourNewClassic(['seed' => \tourSeedDisplay($good), 'name' => 'Aki'] + $auth, self::TOUR_CLASSIC_MAIN);
        $this->assertMatchesFixture('tour_new', $new);
        $cred = ['run_id' => $new['run']['run_id'], 'run_token' => $new['run_token']];
        $call = $cred + $auth;
        $this->assertMatchesFixture('tour_state_ready', \apiTourState($call));
        $this->assertMatchesFixture('fail_run_not_found', \apiTourState(['run_id' => $cred['run_id'], 'run_token' => str_repeat('0', 32)] + $auth));

        $start = \apiTourMatchStart($call + ['name' => 'Aki']);
        $this->assertMatchesFixture('tour_match_start', $start);
        $this->assertMatchesFixture('tour_state_match', \apiTourState($call));
        $this->assertMatchesFixture('fail_stop_in_progress', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 0, 'replace_index' => 0]));

        // What the player is sent of the room: the Tour fields, and no seed anywhere.
        $fx = $this->fixture('room_state_sprint');
        $view = \filterStateForClient(\loadGame($start['room_id']), $start['room_id'], $start['player_token']);
        $this->assertSame($this->stable($fx['tour']), $this->stable($view['tour']));
        $this->assertSame($fx['_fixture']['top_keys'], array_keys($view), 'the top-level keys a player is sent changed');
        $this->assertArrayNotHasKey('rng', $view);
        $this->assertSame([], $fx['_fixture']['rng_paths']);

        $this->tourFinishByJudgePick($start);
        $this->assertMatchesFixture('fail_stage_mismatch', \apiTourMatchStart($call));
        $draftState = \apiTourState($call);
        $this->assertMatchesFixture('tour_state_draft', $draftState);
        $draft = $draftState['run']['draft'];
        $this->assertMatchesFixture('fail_pick_invalid', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 3, 'replace_index' => $draft['suggest'][0]]));
        $this->assertMatchesFixture('tour_draft_pick', \apiTourDraftPick($call + ['stop' => 0, 'pick' => 0, 'replace_index' => $draft['suggest'][0]]));

        // The way on, a second won stop, and the rest stop behind it.
        $this->assertMatchesFixture('tour_state_route', \apiTourState($call));
        $this->assertMatchesFixture('fail_route_invalid', \apiTourRoutePick($call + ['stop' => 1, 'lane' => 7]));
        $this->assertMatchesFixture('tour_route_pick', \apiTourRoutePick($call + ['stop' => 1, 'lane' => 0]));
        $this->tourFreshIp();
        $this->tourPlayStop($cred, true);
        // (The number of turns the match took is the one thing here the code does not decide.)
        $second = \apiTourState($call);
        $fx = $this->fixture('tour_state_draft_second');
        $second['run']['last_result']['turns'] = $fx['run']['last_result']['turns'];
        $this->assertMatchesFixture('tour_state_draft_second', $second);
        $skip = \apiTourDraftPick($call + ['stop' => 1, 'pick' => -1]);
        $skip['run']['last_result']['turns'] = $this->fixture('tour_draft_pick_skip')['run']['last_result']['turns'];
        $this->assertMatchesFixture('tour_draft_pick_skip', $skip);
        $this->assertMatchesFixture('tour_route_pick_rest', \apiTourRoutePick($call + ['stop' => 2, 'lane' => 0]));
    }

    /** The shop answers, from a run brought to the same shop with the same Medals without playing its matches. */
    public function testTheShopAnswersMatchTheirFixtures(): void
    {
        $fx = $this->fixture('tour_state_shop');
        $doc = $this->tourDoc('liella', 4242, self::tourClassicLayers(self::TOUR_CLASSIC_MAIN));
        $this->assertSame($this->fixture('tour_state_cleared')['run']['seed'], $doc['seed']);
        \tourRunEnter($doc, 0);
        foreach ([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0] as $stop => $lane) {
            $node = $doc['plan']['stops'][$stop - 1];
            if (\tourPlanIsMatchKind($node['kind'])) {
                \tourRunApplyResult($doc, ['stop' => $stop - 1, 'attempt' => 0, 'kind' => $node['kind'], 'won' => true, 'turns' => 4, 'end_reason' => 'game', 'room_id' => 'AAAAAAAA', 'at' => 0]);
                \tourRunDraftPick($doc, $stop - 1, -1, -1);
            }
            \tourRunChoose($doc, $stop, $lane);
        }
        $this->assertSame(['shop', 5, 125], [$doc['stage'], $doc['stop'], \tourRunWallet($doc)]);
        // What the two runs can differ in: the card drafted after the first stop of the fixture run
        // (so the deck, and with it the deck positions a shop card may replace), and what is not the shop.
        $shop = \tourRunShopView($doc);
        $strip = static function (array $shop): array {
            foreach ($shop['cards'] as &$card) {
                unset($card['legal'], $card['suggest']);
            }
            return $shop;
        };
        $this->assertSame($strip($fx['run']['shop']), $strip($shop), 'tour_state_shop.json: the shop of this code changed. Run scripts/make_tour_fixtures.php.');
        $this->assertSame($fx['run']['wallet'], \tourRunView($doc)['wallet']);

        $card = $this->fixture('tour_shop_buy_card')['run'];
        \tourRunShopBuy($doc, 5, 'card0', $shop['cards'][0]['suggest']);
        $this->assertSame([$card['wallet'], $strip($card['shop'])], [\tourRunView($doc)['wallet'], $strip(\tourRunShopView($doc))]);
        $perk = $this->fixture('tour_shop_buy_perk')['run'];
        \tourRunShopBuy($doc, 5, 'perk0', -1);
        $this->assertSame([$perk['wallet'], $perk['perks'], $strip($perk['shop'])], [\tourRunView($doc)['wallet'], \tourRunView($doc)['perks'], $strip(\tourRunShopView($doc))]);
        foreach (['fail_item_invalid' => 'card0', 'fail_medals_short' => 'perk1'] as $name => $item) {
            try {
                \tourRunShopBuy($doc, 5, $item, $shop['cards'][0]['suggest']);
                $this->fail($name);
            } catch (\TourFail $e) {
                $this->assertSame($this->fixture($name)['code'], $e->tourCode);
            }
        }
        $leave = $this->fixture('tour_shop_leave')['run'];
        \tourRunShopLeave($doc, 5);
        $view = \tourRunView($doc);
        $this->assertSame([$leave['stage'], $leave['stop'], $leave['shop'], $leave['wallet'], $leave['map']], [$view['stage'], $view['stop'], $view['shop'], $view['wallet'], $view['map']]);
    }

    /** The tour_meta answers, for an account in the state the fixture account was in. */
    public function testTheMetaAnswersMatchTheirFixtures(): void
    {
        $this->assertMatchesFixture('fail_sign_in_required', \apiTourMeta([]));
        [$uid] = $this->tourLogin(1);
        $auth = $this->tourActionExtra;
        require_once dirname(__DIR__, 2) . '/tour_payout.php';
        \tcgTourMetaEnsureSchema();
        $fx = $this->fixture('tour_meta');
        \tcgEnsureUser($uid, ['username' => 'LocalDev']);
        \tcgDb()->prepare('INSERT INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, ?, ?, 0)
            ON CONFLICT(discord_id) DO UPDATE SET balance = excluded.balance, upgrades = excluded.upgrades')->execute([$uid, $fx['meta']['balance'], '{}']);
        \tcgTourCharmEnsureSchema();
        \tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
        // The fixture account has cleared a Tour with one deck.
        \tcgTourArchivePut($uid, 'FFFFFF000001', ['status' => 'cleared', 'starter' => 'liella', 'ended_at' => 1]);
        try {
            $this->assertMatchesFixture('tour_meta', \apiTourMeta($auth));
            $this->assertMatchesFixture('tour_meta_buy', \apiTourMeta(['buy' => 'stamina'] + $auth));
            $this->assertMatchesFixture('fail_upgrade_maxed', \apiTourMeta(['buy' => 'stamina'] + $auth));
        } finally {
            \tcgDb()->prepare("UPDATE tcg_tour_meta SET balance = 0, upgrades = '{}' WHERE discord_id = ?")->execute([$uid]);
            \tcgDb()->prepare("DELETE FROM tcg_tour_archive WHERE discord_id = ? AND run_id = 'FFFFFF000001'")->execute([$uid]);
        }
    }

    public function testEveryFixtureIsAnAnswerShapeTheServerStillHas(): void
    {
        [, $resp] = $this->tourNew(['deck' => 'muse', 'name' => 'Guest']);
        $runKeys = array_keys($resp['run']);
        $coinKeys = array_keys($resp['run']['coins']);
        $files = glob($this->dir() . '/*.json') ?: [];
        $this->assertGreaterThanOrEqual(60, count($files));
        $stages = [];
        $results = [];
        $codes = [];
        foreach ($files as $file) {
            $name = basename($file, '.json');
            $fx = $this->fixture($name);
            if (str_starts_with($name, 'room_state_') || str_starts_with($name, 'tour_apply_result')) {
                continue;
            }
            $this->tourAssertCleanAnswer($fx, str_starts_with($name, 'tour_match_start'));
            if (str_starts_with($name, 'fail_')) {
                $this->assertFalse($fx['success'], $name);
                $codes[] = $fx['code'];
                $this->assertSame(substr($name, 5), $fx['code'], $name . ' holds another failure code');
            } else {
                $this->assertTrue($fx['success'], $name);
            }
            if (isset($fx['run'])) {
                $this->assertSame($runKeys, array_keys($fx['run']), $name . ': run view keys');
                $this->assertSame($coinKeys, array_keys($fx['run']['coins']), $name . ': coins keys');
                foreach (['wallet', 'bank', 'meta', 'map'] as $part) {
                    $this->assertSame(array_keys($resp['run'][$part]), array_keys($fx['run'][$part]), "$name: $part keys");
                }
                $stages[$fx['run']['stage']] = true;
                $results[(string)($fx['run']['last_result']['kind'] ?? '')] = true;
                $this->assertSame($fx['run']['stage'] === 'route', $fx['run']['route'] !== null, $name);
                $this->assertSame($fx['run']['stage'] === 'shop', $fx['run']['shop'] !== null, $name);
                $this->assertSame($fx['run']['stage'] === 'draft', $fx['run']['draft'] !== null, $name);
            } elseif (isset($fx['meta'])) {
                // A plain read also lists the idol charms; a purchase and a refusal do not.
                $this->assertSame(['balance', 'upgrades'], array_slice(array_keys($fx['meta']), 0, 2), $name);
                $this->assertSame([], array_values(array_diff(array_keys($fx['meta']), ['balance', 'upgrades', 'charms', 'decks'])), $name);
                if (isset($fx['meta']['charms'])) {
                    $this->assertSame(array_keys(\TOUR_CHARMS), array_column($fx['meta']['charms'], 'id'), $name);
                }
                $this->assertSame(array_keys(\TOUR_META_UPGRADES), array_column($fx['meta']['upgrades'], 'id'), $name);
            }
            foreach (['run_token', 'player_token', 'cpu_token'] as $secret) {
                if (isset($fx[$secret])) {
                    $this->assertMatchesRegularExpression('/^(0a|1b|2c){16}$/', $fx[$secret], $name . ': a real secret was written to a fixture');
                }
            }
        }
        sort($codes);
        $this->assertSame([
            'charm_invalid', 'deck_required', 'item_invalid', 'medals_short', 'pick_invalid', 'replace_invalid', 'room_busy', 'route_invalid',
            'run_not_found', 'run_over', 'seed_checksum', 'seed_invalid', 'seed_version', 'sign_in_required', 'stage_mismatch',
            'stop_in_progress', 'stop_settled', 'tour_unavailable', 'upgrade_maxed',
        ], $codes, 'one fixture per failure code');
        // Every stage of a run and every kind of result is in at least one fixture.
        ksort($stages);
        $this->assertSame(['done', 'draft', 'event', 'gacha', 'match', 'mod', 'ready', 'route', 'shop', 'studio', 'workshop'], array_keys($stages));
        foreach (['sprint', 'head', 'encore', 'boss', 'rest'] as $kind) {
            $this->assertArrayHasKey($kind, $results, "a fixture whose last result is a $kind");
        }
        foreach (['tour_route_pick', 'tour_shop_buy_card', 'tour_shop_buy_perk', 'tour_shop_buy_stamina', 'tour_shop_leave', 'tour_meta', 'tour_meta_buy',
            'tour_state_backstage', 'tour_mod_reroll', 'tour_mod_pick'] as $name) {
            $this->assertTrue($this->fixture($name)['success'], $name);
        }
        $this->assertCount(3, $this->fixture('tour_state_backstage')['run']['backstage']['offer']);
        $this->assertSame(1, $this->fixture('tour_mod_reroll')['run']['backstage']['rolls']);
        $this->assertSame([1, 1], [$this->fixture('tour_mod_pick')['run']['leg'], count($this->fixture('tour_mod_pick')['run']['mods'])]);
        $this->assertSame('rest', $this->fixture('tour_route_pick_rest')['run']['last_result']['kind']);
        $this->assertSame(['card0'], $this->fixture('tour_shop_buy_card')['run']['shop']['bought']);
        $this->assertSame(['stamina'], $this->fixture('tour_shop_buy_stamina')['run']['shop']['bought']);
        $this->assertNotSame([], $this->fixture('tour_shop_buy_perk')['run']['perks']);
        // Every code the server can answer with is one of those.
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourRun.php')
            . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourApi.php')
            . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourSeed.php');
        $this->assertGreaterThan(10, preg_match_all('/new (?:TourFail|TourSeedError)\(\'([a-z_]+)\'/', $src, $m));
        // (tour_unavailable is answered by tourApiFail directly, for a run store that cannot lock or write.)
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), $codes)), 'a failure code without a fixture');
    }

    public function testEveryValueTheServerSendsHasItsTextKey(): void
    {
        $root = dirname(__DIR__, 2);
        // Every venue and kind a node of any map can carry, and every difficulty.
        $venues = ['shop' => true, 'rest' => true, 'encore' => true, 'gacha' => true, 'workshop' => true, 'event' => true, 'studio' => true];
        $kinds = [];
        $cpus = [];
        foreach (TOUR_PLAN_LAYERS as $row) {
            $rowKinds = $row['fixed'] ?? array_keys($row['types']);
            foreach ($rowKinds as $kind) {
                $kinds[$kind] = true;
                if (\tourPlanIsMatchKind($kind) && $kind !== 'encore') {
                    $venues[$row['venue']] = true;
                    $cpus[$row['cpu']] = true;
                }
            }
        }
        ksort($kinds);
        $this->assertSame(['boss', 'elite', 'encore', 'event', 'gacha', 'head', 'rest', 'shop', 'sprint', 'studio', 'workshop'], array_keys($kinds));
        // The same, read off real maps (what a client is really sent).
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        foreach ([11, 222, 3333, 44444] as $n) {
            foreach (\tourPlanBuild(\tourSeedEncode(1, 'muse', $n), $pool, $data)['layers'] as $nodes) {
                foreach ($nodes as $node) {
                    $this->assertArrayHasKey($node['venue'], $venues, 'a venue the tables above do not give');
                    $this->assertArrayHasKey($node['kind'], $kinds);
                    if (isset($node['cpu_difficulty'])) {
                        $cpus[$node['cpu_difficulty']] = true;
                    }
                }
            }
        }
        $missing = [];
        foreach (['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'] as $locale) {
            $pack = json_decode((string) file_get_contents($root . '/tour_' . $locale . '.json'), true);
            $this->assertIsArray($pack, 'tour_' . $locale . '.json');
            $want = [];
            foreach (array_keys($venues) as $venue) {
                $want[] = ['venue', $venue];
            }
            foreach (array_keys($kinds) as $kind) {
                $want[] = ['kind', $kind];
                if (\tourPlanIsMatchKind($kind)) {
                    $want[] = ['stakes', $kind];
                }
            }
            foreach (array_keys($cpus) as $cpu) {
                $want[] = ['difficulty', $cpu];
            }
            foreach (array_keys(\TOUR_META_UPGRADES) as $id) {
                $want[] = ['upgradeName', $id];
            }
            foreach (array_keys(\TOUR_PLAN_ITEMS) as $id) {
                $want[] = ['toolName', $id];
                $want[] = ['toolDesc', $id];
            }
            foreach (\TOUR_PLAN_EVENTS as $id) {
                foreach (['eventTitle', 'eventText', 'eventA', 'eventB'] as $group) {
                    $want[] = [$group, $id];
                }
            }
            foreach (array_keys(\TOUR_GACHA_TIERS) as $id) {
                $want[] = ['tier', $id];
            }
            foreach (\TOUR_RELICS as $id) {
                $want[] = ['relicName', $id];
                $want[] = ['relicDesc', $id];
            }
            foreach (\TOUR_CURSES as $id) {
                $want[] = ['curseName', $id];
                $want[] = ['curseDesc', $id];
            }
            foreach (array_keys(\TOUR_SPOTLIGHT) as $id) {
                $want[] = ['spotName', $id];
                $want[] = ['spotDesc', $id];
            }
            foreach ($want as [$group, $key]) {
                if (trim((string) ($pack[$group][$key] ?? '')) === '') {
                    $missing[] = "$locale: $group.$key";
                }
            }
        }
        $this->assertSame([], $missing, 'text keys missing from the language packs');
    }
}
