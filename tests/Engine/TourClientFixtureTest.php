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
 * It also pins the things both sides read from tables: the two stop tables, and a text key for
 * every venue, stop kind and difficulty the server can send.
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
        $this->tourLogin(1);
        $auth = $this->tourActionExtra;
        $good = \tourSeedEncode(1, 'liella', 4242);
        $this->assertSame($this->fixture('tour_new')['run']['seed'], $good, 'the fixtures were written for another code');

        $this->assertMatchesFixture('fail_deck_required', \apiTourNew(['name' => 'Aki'] + $auth));
        $this->assertMatchesFixture('fail_seed_invalid', \apiTourNew(['seed' => '1C15-NM'] + $auth));
        $this->assertMatchesFixture('fail_seed_checksum', \apiTourNew(['seed' => substr($good, 0, -1) . (substr($good, -1) === '2' ? '3' : '2')] + $auth));
        $this->assertMatchesFixture('fail_seed_version', \apiTourNew(['seed' => '9' . substr($good, 1)] + $auth));

        $new = \apiTourNew(['seed' => \tourSeedDisplay($good), 'name' => 'Aki'] + $auth);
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
    }

    public function testEveryFixtureIsAnAnswerShapeTheServerStillHas(): void
    {
        [, $resp] = $this->tourNew(['deck' => 'muse', 'name' => 'Guest']);
        $runKeys = array_keys($resp['run']);
        $coinKeys = array_keys($resp['run']['coins']);
        $files = glob($this->dir() . '/*.json') ?: [];
        $this->assertGreaterThanOrEqual(40, count($files));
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
            }
            foreach (['run_token', 'player_token', 'cpu_token'] as $secret) {
                if (isset($fx[$secret])) {
                    $this->assertMatchesRegularExpression('/^(0a|1b|2c){16}$/', $fx[$secret], $name . ': a real secret was written to a fixture');
                }
            }
        }
        sort($codes);
        $this->assertSame([
            'deck_required', 'pick_invalid', 'replace_invalid', 'room_busy', 'run_not_found', 'run_over', 'seed_checksum',
            'seed_invalid', 'seed_version', 'stage_mismatch', 'stop_in_progress', 'stop_settled', 'tour_unavailable',
        ], $codes, 'one fixture per failure code');
        // Every code the server can answer with is one of those.
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourRun.php')
            . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourApi.php')
            . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Game/Tour/TourSeed.php');
        $this->assertGreaterThan(10, preg_match_all('/new (?:TourFail|TourSeedError)\(\'([a-z_]+)\'/', $src, $m));
        // (tour_unavailable is answered by tourApiFail directly, for a run store that cannot lock or write.)
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), $codes)), 'a failure code without a fixture');
    }

    public function testBothStopTablesAgree(): void
    {
        $this->assertSame(count(TOUR_PLAN_STOPS), count(TOUR_STOPS));
        foreach (TOUR_STOPS as $i => $row) {
            unset($row['coins']);
            $this->assertSame(TOUR_PLAN_STOPS[$i], $row, 'stop ' . $i . ': the plan table and the run table differ');
        }
    }

    public function testEveryValueTheServerSendsHasItsTextKey(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'] as $locale) {
            $pack = json_decode((string) file_get_contents($root . '/tour_' . $locale . '.json'), true);
            $this->assertIsArray($pack, 'tour_' . $locale . '.json');
            foreach (TOUR_STOPS as $row) {
                $this->assertNotSame('', trim((string) ($pack['venue'][$row['venue']] ?? '')), $locale . ': venue.' . $row['venue']);
                $this->assertNotSame('', trim((string) ($pack['stakes'][$row['kind']] ?? '')), $locale . ': stakes.' . $row['kind']);
                $this->assertNotSame('', trim((string) ($pack['difficulty'][$row['cpu_difficulty']] ?? '')), $locale . ': difficulty.' . $row['cpu_difficulty']);
            }
        }
    }
}
