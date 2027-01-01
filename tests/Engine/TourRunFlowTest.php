<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour — a run from the API functions' point of view: starting it, choosing the way on the map,
 * the settle hook in the match finish paths, the draft, rest stops, Stamina, the retry of the last
 * stop, resuming, and a run document from before the map. (Shops: TourShopTest.)
 *
 * Rooms are finished through handleAction with the seat tokens tour_match_start hands out. Where a
 * test needs a particular map it lays one out itself (TourTestKit::tourNewOnMap); the run is otherwise
 * the real document.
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
        $this->assertFalse($resp['success'] ?? null, json_encode([$resp['success'] ?? null, $resp['code'] ?? null]));
        $this->assertSame($code, $resp['code'] ?? null);
        $this->tourAssertCleanAnswer($resp);
    }

    /** Matches in a row, one node per layer: every step on is taken at once, no choice is offered. */
    private static function line(int $matches): array
    {
        $rows = [];
        for ($i = 0; $i < $matches; $i++) {
            $rows[] = self::tourLayer([$i === $matches - 1 ? 'boss' : 'sprint'], ['shape' => $i % 2 ? ['M', 'M', 'L'] : ['M', 'M', 'M']]);
        }
        return $rows;
    }

    public function testNewRunShape(): void
    {
        $code = \tourSeedEncode(1, 'liella', 4242);
        [$cred, $resp] = $this->tourNew(['seed' => $code, 'name' => 'Aki']);
        $this->assertSame(['success', 'run_token', 'run'], array_keys($resp));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $resp['run_token']);
        $this->tourAssertCleanAnswer($resp);
        $run = $resp['run'];
        $this->assertSame([
            'run_id', 'status', 'seed', 'seed_display', 'from_code', 'gen', 'signed_in', 'mine', 'starter', 'group', 'deck_label',
            'stamina', 'stamina_max', 'stop', 'attempt', 'stage', 'total', 'leg', 'legs', 'mods', 'mod_rerolls', 'backstage', 'stops', 'map', 'route', 'shop', 'gacha', 'workshop', 'studio', 'event', 'items', 'armed', 'relics', 'curses', 'spotlight', 'sets', 'charm', 'charm_pop', 'charm_can', 'retry', 'charms', 'charm_news', 'bond', 'item_max', 'wallet', 'bank',
            'perks', 'meta', 'deck', 'swaps', 'draft', 'room', 'last_result', 'coins', 'archive', 'created_at', 'updated_at',
        ], array_keys($run));
        $this->assertMatchesRegularExpression('/^[0-9A-F]{12}$/', $run['run_id']);
        // The first layer has one node, so the run already stands on it.
        $this->assertSame(['active', 'ready', 0, 0, 3, 3, 10, false, 'liella'],
            [$run['status'], $run['stage'], $run['stop'], $run['attempt'], $run['stamina'], $run['stamina_max'], $run['total'], $run['signed_in'], $run['starter']]);
        $this->assertCount(60, $run['deck']['main']);
        $this->assertCount(12, $run['deck']['energy']);
        $this->assertNull($run['draft']);
        $this->assertNull($run['room']);
        $this->assertNull($run['last_result']);
        $this->assertNull($run['route']);
        $this->assertNull($run['shop']);
        $this->assertSame(['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null, 'run_cap' => 600], $run['coins']);
        $this->assertSame(['have' => 0, 'earned' => 0, 'spent' => 0, 'advance' => 0], $run['wallet']);
        $this->assertSame(['amount' => 0, 'granted' => 0, 'balance' => null], $run['bank']);
        $this->assertSame([], $run['perks']);
        $this->assertSame(\tourMetaLevels([]) + ['rehearsal_pct' => 0, 'rerolls' => 0], $run['meta']);

        // One row per layer: the node taken there, "route" while nothing is chosen.
        $this->assertSame(array_merge(['sprint'], array_fill(0, 9, 'route')), array_column($run['stops'], 'kind'));
        $this->assertSame(array_merge(['street'], array_fill(0, 9, '')), array_column($run['stops'], 'venue'));
        $this->assertSame(array_merge(['current'], array_fill(0, 9, 'locked')), array_column($run['stops'], 'state'));
        $this->assertSame(['index', 'kind', 'venue', 'state', 'pay', 'stage', 'my_stage', 'cpu_difficulty', 'head', 'opp'], array_keys($run['stops'][0]));
        $this->assertSame(['group', 'starter', 'deck_label', 'aces'], array_keys($run['stops'][0]['opp']));
        $this->assertSame(['coins' => 10, 'medals' => 30], $run['stops'][0]['pay']);
        $this->assertSame(['sure' => false, 'chance' => 0], $run['stops'][0]['my_stage']);
        $this->assertSame(['index', 'kind', 'venue', 'state'], array_keys($run['stops'][1]), 'a layer not reached shows nothing of what is coming');

        // The map: every node, where it leads and how it stands. Nothing else of a node that cannot be chosen yet.
        $stored = $this->tourRun($cred);
        $this->assertSame(2, $stored['v']);
        $this->assertSame([0], $stored['path']);
        $this->assertSame(['layers'], array_keys($run['map']));
        $this->assertSame([1, 3, 3, 3, 3, 3, 3, 3, 2, 1], array_map('count', $run['map']['layers']));
        foreach ($run['map']['layers'] as $i => $nodes) {
            foreach ($nodes as $lane => $node) {
                $plan = $stored['plan']['layers'][$i][$lane];
                $this->assertSame(['id', 'index', 'lane', 'kind', 'venue', 'next', 'state'], array_slice(array_keys($node), 0, 7));
                $this->assertSame([$plan['id'], $i, $lane, $plan['kind'], $plan['venue'], $plan['next']],
                    [$node['id'], $node['index'], $node['lane'], $node['kind'], $node['venue'], $node['next']]);
                if ($i === 0) {
                    $this->assertSame(['id', 'index', 'lane', 'kind', 'venue', 'next', 'state', 'won'], array_keys($node));
                    $this->assertSame(['current', false], [$node['state'], $node['won']]);
                } else {
                    $this->assertCount(7, $node, "node $i-$lane is ahead: no opponent, pay or stock yet");
                    $this->assertSame('ahead', $node['state'], 'the first node leads to every lane, so everything is still reachable');
                }
            }
        }
        // Nothing of the plan (opponent lists, offers, shop stock, the Encore answer) is in the view.
        $json = json_encode($resp);
        foreach (['solution', 'yell_stack', '"plan"', '"offer"', '"stock"', '"layers":[[{"id":"0-0","index":0,"lane":0,"kind":"sprint","venue":"street","next":[0,1,2],"cpu'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringNotContainsString(json_encode($stored['plan']['stops'][0]['opp']['main']), $json, "the opponent's list");

        // The same code gives the same run; a code decides the deck by itself.
        [$cred2, $resp2] = $this->tourNew(['seed' => strtolower(\tourSeedDisplay($code)), 'deck' => 'muse']);
        $this->assertNotSame($cred['run_id'], $cred2['run_id']);
        $this->assertSame($run['seed'], $resp2['run']['seed']);
        $this->assertSame('liella', $resp2['run']['starter']);
        $this->assertSame($run['stops'], $resp2['run']['stops']);
        $this->assertSame($run['map'], $resp2['run']['map']);
        $this->assertSame($stored['plan'], $this->tourRun($cred2)['plan']);
        $this->assertSame(json_encode(\tourPlanBuild($code, \tourPoolLoad(1), \tcgLoadCardsData())['layers']), json_encode($stored['plan']['layers']));
    }

    public function testNewRunFailures(): void
    {
        $this->fail200($this->tourApiNew([]), 'deck_required');
        $this->fail200($this->tourApiNew(['deck' => 'no_such_deck']), 'deck_required');
        $this->fail200($this->tourApiNew(['seed' => '!!']), 'seed_invalid');
        $good = \tourSeedEncode(1, 'muse', 77);
        $last = substr($good, -1);
        $bad = substr($good, 0, -1) . ($last === '2' ? '3' : '2');
        $this->fail200($this->tourApiNew(['seed' => $bad]), 'seed_checksum');
        $this->fail200($this->tourApiNew(['seed' => '9' . substr($good, 1)]), 'seed_version');
    }

    /** Item 2: choosing the way. Only the lanes the last node leads to are accepted. */
    public function testRouteChoice(): void
    {
        $layers = [
            self::tourLayer(['sprint']),
            self::tourLayer(['sprint', 'sprint', 'sprint']),
            self::tourLayer(['sprint', 'shop', 'rest']),
            self::tourLayer(['boss']),
        ];
        // Lane 0 of layer 1 never leads to lane 2 of layer 2; here it leads to both others.
        $code = $this->tourCodeWhere('muse', $layers, static fn(array $e): bool => $e[1][0] === [0, 1]);
        [$cred, $run] = $this->tourNewOnMap(['seed' => $code], $layers);
        $this->assertSame([0, 'ready', [0]], [$run['stop'], $run['stage'], $run['path']]);
        $pick = fn(array $body): array => \apiTourRoutePick($cred + $body);
        $same = function (array $before) use ($cred): void {
            $now = $this->tourRun($cred);
            $this->assertSame([$before['seq'], $before['stop'], $before['stage'], $before['path'], $before['stamina']],
                [$now['seq'], $now['stop'], $now['stage'], $now['path'], $now['stamina']], 'nothing was changed or saved');
        };

        // No choice is due on the first node: naming the node the run stands on is harmless, another is refused.
        $resp = $pick(['stop' => 0, 'lane' => 0]);
        $this->assertTrue($resp['success']);
        $this->fail200($pick(['stop' => 0, 'lane' => 1]), 'stage_mismatch');
        $this->fail200($pick(['stop' => 1, 'lane' => 0]), 'stage_mismatch');
        $same($run);

        // Win the first match: no choice while the draft pick is due.
        $this->tourPlayStop($cred, true);
        $atDraft = $this->tourRun($cred);
        $this->assertSame('draft', $atDraft['stage']);
        $this->fail200($pick(['stop' => 1, 'lane' => 0]), 'stage_mismatch');
        $same($atDraft);
        $view = $this->tourSkipDraft($cred)['run'];

        // Three ways on.
        $this->assertSame(['active', 'route', 1, 0], [$view['status'], $view['stage'], $view['stop'], $view['attempt']]);
        $this->assertSame(['stop' => 1, 'options' => [0, 1, 2]], $view['route']);
        $this->assertSame(['index' => 1, 'kind' => 'route', 'venue' => '', 'state' => 'current'], $view['stops'][1]);
        $this->assertSame(['done', true], [$view['map']['layers'][0][0]['state'], $view['map']['layers'][0][0]['won']]);
        foreach ($view['map']['layers'][1] as $lane => $node) {
            $this->assertSame('open', $node['state']);
            $this->assertSame(['id', 'index', 'lane', 'kind', 'venue', 'next', 'state', 'cpu_difficulty', 'head', 'pay', 'opp', 'stage_count'], array_keys($node));
            $this->assertSame(['group', 'deck_label'], array_keys($node['opp']), 'an open node names its opponent, not the list');
            $this->assertSame(['coins' => 10, 'medals' => 30], $node['pay']);
            $this->assertSame(1, $node['stage_count']);
        }
        $this->assertSame(['ahead', 'ahead', 'ahead'], array_column($view['map']['layers'][2], 'state'));
        $atRoute = $this->tourRun($cred);
        $this->assertSame([0], $atRoute['path']);

        // Everything else is refused while the choice is due.
        $this->fail200(\apiTourMatchStart($cred), 'stage_mismatch');
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 1, 'pick' => -1]), 'stage_mismatch');
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 1, 'item' => 'stamina']), 'stage_mismatch');
        $this->fail200(\apiTourShopLeave($cred + ['stop' => 1]), 'stage_mismatch');
        $forfeit = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertTrue($forfeit['success']);
        $this->assertSame(3, $forfeit['run']['stamina'], 'a node that was not chosen cannot be given up');

        // Lanes the layer does not have, and unreadable ones.
        foreach ([3, -1, 99, 'x', null, 1.5, [1]] as $lane) {
            $resp = $pick(['stop' => 1, 'lane' => $lane]);
            $this->fail200($resp, 'route_invalid');
            $this->assertSame(['route', 1], [$resp['run']['stage'], $resp['run']['stop']], 'the failure carries the run');
        }
        $this->fail200($pick(['stop' => 1]), 'route_invalid');
        // Another layer than the one the choice is due for.
        foreach ([2, 3, 7, -1] as $stop) {
            $this->fail200($pick(['stop' => $stop, 'lane' => 0]), 'stage_mismatch');
        }
        $this->fail200($pick(['lane' => 0]), 'stage_mismatch');
        $this->fail200($pick(['stop' => 'x', 'lane' => 0]), 'stage_mismatch');
        // A layer the run has left: nothing happens, and it is not an error.
        $this->assertTrue($pick(['stop' => 0, 'lane' => 0])['success']);
        $same($atRoute);

        // The choice.
        $resp = $pick(['stop' => 1, 'lane' => 0]);
        $this->assertTrue($resp['success']);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $view = $resp['run'];
        $this->assertSame(['ready', 1, 0], [$view['stage'], $view['stop'], $view['attempt']]);
        $this->assertNull($view['route']);
        $this->assertSame(['sprint', 'current'], [$view['stops'][1]['kind'], $view['stops'][1]['state']]);
        $this->assertSame(['current', 'off', 'off'], array_column($view['map']['layers'][1], 'state'));
        $this->assertSame(['ahead', 'ahead', 'off'], array_column($view['map']['layers'][2], 'state'), 'what the chosen node does not lead to is out of reach');
        $this->assertSame(['ahead'], array_column($view['map']['layers'][3], 'state'));
        $chosen = $this->tourRun($cred);
        $this->assertSame([0, 0], $chosen['path']);
        $this->assertSame($chosen['plan']['layers'][1][0], $chosen['plan']['stops'][1]);

        // The same request again changes nothing; another lane is no longer on offer.
        $this->assertTrue($pick(['stop' => 1, 'lane' => 0])['success']);
        $same($chosen);
        $this->fail200($pick(['stop' => 1, 'lane' => 1]), 'stage_mismatch');
        $same($chosen);

        // Lose there: the run moves on to the next choice, between the two lanes that node leads to.
        $view = $this->tourForfeit($cred)['run'];
        $this->assertSame(['route', 2, 2], [$view['stage'], $view['stop'], $view['stamina']]);
        $this->assertSame(['stop' => 2, 'options' => [0, 1]], $view['route']);
        $this->assertSame(['open', 'open', 'off'], array_column($view['map']['layers'][2], 'state'));
        $this->assertSame(['done', false], [$view['map']['layers'][1][0]['state'], $view['map']['layers'][1][0]['won']]);
        $this->assertArrayNotHasKey('pay', $view['map']['layers'][2][1], 'a shop has no opponent and no pay');
        $before = $this->tourRun($cred);
        // Lane 2 exists (a rest stop) but is not where the path leads.
        $resp = $pick(['stop' => 2, 'lane' => 2]);
        $this->fail200($resp, 'route_invalid');
        $this->assertSame(2, $resp['run']['stamina'], 'the rest stop was not used');
        $same($before);

        $view = $pick(['stop' => 2, 'lane' => 1])['run'];
        $this->assertSame(['shop', 2], [$view['stage'], $view['stop']]);
        $this->assertSame(['shop', 'shop', 'current'], [$view['stops'][2]['kind'], $view['stops'][2]['venue'], $view['stops'][2]['state']]);
        $this->assertSame(2, $view['shop']['stop']);
        $this->assertSame([0, 0, 1], $this->tourRun($cred)['path']);
        $this->fail200($pick(['stop' => 2, 'lane' => 0]), 'stage_mismatch');
    }

    /** Item 2: a rest stop is used when it is stepped onto; a single way on is still confirmed by the player. */
    public function testRestStopAndSingleWayOn(): void
    {
        $layers = [self::tourLayer(['sprint']), self::tourLayer(['rest', 'sprint']), self::tourLayer(['rest']), self::tourLayer(['sprint']), self::tourLayer(['rest']), self::tourLayer(['boss'])];
        [$cred, $run] = $this->tourNewOnMap(['deck' => 'sunshine'], $layers);
        $this->assertSame([0, 'ready'], [$run['stop'], $run['stage']], 'the first node is stepped onto without asking');

        // Lose the first match: Stamina 2, and a choice between the rest stop and a match.
        $view = $this->tourForfeit($cred)['run'];
        $this->assertSame(['route', 1, 2], [$view['stage'], $view['stop'], $view['stamina']]);
        $this->assertSame([0, 1], $view['route']['options']);

        // The rest stop gives the Stamina back. Behind it is one node only, another rest stop: the
        // run waits for the player to step onto it.
        $resp = \apiTourRoutePick($cred + ['stop' => 1, 'lane' => 0]);
        $this->assertTrue($resp['success']);
        $view = $resp['run'];
        $this->assertSame(['active', 'route', 2, 0, 3, 3], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina'], $view['stamina_max']]);
        $this->assertSame(['stop' => 2, 'options' => [0]], $view['route']);
        $this->assertSame(['stop' => 1, 'kind' => 'rest', 'won' => true, 'stamina_delta' => 1, 'coins_delta' => 0, 'medals_delta' => 0, 'turns' => 0, 'voided' => false], $view['last_result']);
        $this->assertSame(0, $view['wallet']['have']);
        $this->assertSame(['open'], array_column($view['map']['layers'][2], 'state'));
        $stored = $this->tourRun($cred);
        $this->assertSame([0, 0], $stored['path']);

        // Asked again, the rest stop is not used a second time.
        $again = \apiTourRoutePick($cred + ['stop' => 1, 'lane' => 0]);
        $this->assertTrue($again['success']);
        $this->assertSame([3, 0, 2, $stored['seq']], [$again['run']['stamina'], $again['run']['wallet']['have'], $again['run']['stop'], $this->tourRun($cred)['seq']]);
        // A lane that is not there is refused, also when there is only one.
        $this->fail200(\apiTourRoutePick($cred + ['stop' => 2, 'lane' => 1]), 'route_invalid');
        $this->fail200(\apiTourMatchStart($cred), 'stage_mismatch');

        // The second rest stop, at full Stamina, gives Medals. Then one match, again confirmed.
        $view = \apiTourRoutePick($cred + ['stop' => 2, 'lane' => 0])['run'];
        $this->assertSame(['route', 3, 3], [$view['stage'], $view['stop'], $view['stamina']]);
        $this->assertSame(['have' => \TOUR_REST_MEDALS, 'earned' => \TOUR_REST_MEDALS, 'spent' => 0, 'advance' => 0], $view['wallet']);
        $this->assertSame(20, \TOUR_REST_MEDALS);
        $this->assertSame(['stop' => 2, 'kind' => 'rest', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 0, 'medals_delta' => 20, 'turns' => 0, 'voided' => false], $view['last_result']);
        $view = \apiTourRoutePick($cred + ['stop' => 3, 'lane' => 0])['run'];
        $this->assertSame(['ready', 3, 0], [$view['stage'], $view['stop'], $view['attempt']]);
        $this->assertNull($view['route']);
        $this->assertSame(['lost', 'visited', 'visited', 'current', 'locked', 'locked'], array_column($view['stops'], 'state'));
        $this->assertSame(['sprint', 'rest', 'rest', 'sprint', 'route', 'route'], array_column($view['stops'], 'kind'));
        $this->assertSame(['index' => 1, 'kind' => 'rest', 'venue' => 'rest', 'state' => 'visited'], $view['stops'][1]);
        $this->assertSame(['done', 'off'], array_column($view['map']['layers'][1], 'state'));
        $this->assertArrayNotHasKey('won', $view['map']['layers'][1][0], 'a rest stop is not won or lost');
        $this->assertSame(0, $view['coins']['earned']);
        $stored = $this->tourRun($cred);
        $this->assertSame([0, 0, 0, 0], $stored['path']);
        $this->assertCount(1, $stored['results'], 'a rest stop is not a result');

        // Win that match and keep the deck: the rest stop behind it waits for the step. Taken, it
        // pays Medals again, and the last node behind it is stepped onto without asking.
        $this->tourPlayStop($cred, true);
        $view = $this->tourSkipDraft($cred)['run'];
        $this->assertSame(['route', 4, [0]], [$view['stage'], $view['stop'], $view['route']['options']]);
        $view = \apiTourRoutePick($cred + ['stop' => 4, 'lane' => 0])['run'];
        $this->assertSame(['ready', 5, 3], [$view['stage'], $view['stop'], $view['stamina']]);
        $this->assertSame('boss', $view['stops'][5]['kind']);
        $this->assertSame(['stop' => 4, 'kind' => 'rest', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 0, 'medals_delta' => 20, 'turns' => 0, 'voided' => false], $view['last_result']);
        $this->assertSame(20 + 30 + 20, $view['wallet']['have']);
        $this->assertSame(['lost', 'visited', 'visited', 'won', 'visited', 'current'], array_column($view['stops'], 'state'));
    }

    /** A rest stop below full Stamina gives exactly one back, never past the most the run can hold. */
    public function testRestStopGivesOneStamina(): void
    {
        $layers = [self::tourLayer(['rest']), self::tourLayer(['rest']), self::tourLayer(['rest']), self::tourLayer(['boss'])];
        [$cred, $run] = $this->tourNewOnMap(['deck' => 'muse'], $layers, static function (array &$run): void {
            $run['stamina'] = 1;
        });
        // Three rest stops in a row: 1 -> 2 -> 3, then Medals. Only the first is taken without asking.
        $this->assertSame([1, 'route', 2, 3], [$run['stop'], $run['stage'], $run['stamina'], $run['stamina_max']]);
        $this->assertSame(['stop' => 0, 'kind' => 'rest', 'stamina_delta' => 1, 'medals_delta' => 0],
            array_intersect_key($run['last_result'], array_flip(['stop', 'kind', 'stamina_delta', 'medals_delta'])));
        $view = $this->tourRoute($cred, 0)['run'];
        $this->assertSame([2, 'route', 3, 0], [$view['stop'], $view['stage'], $view['stamina'], $view['wallet']['earned']]);
        $view = $this->tourRoute($cred, 0)['run'];
        $this->assertSame([3, 'ready', 3, 20], [$view['stop'], $view['stage'], $view['stamina'], $view['wallet']['earned']]);
        $run = $this->tourRun($cred);
        $this->assertSame(['advance' => 0, 'earned' => 20, 'spent' => 0], $run['wallet']);
        $this->assertSame([0, 0, 0, 0], $run['path']);
        $this->assertSame(['stop' => 2, 'kind' => 'rest', 'stamina_delta' => 0, 'medals_delta' => 20],
            array_intersect_key($run['last_result'], array_flip(['stop', 'kind', 'stamina_delta', 'medals_delta'])));

        $doc = $this->tourDoc('muse', 5, [self::tourLayer(['rest']), self::tourLayer(['boss'])]);
        $doc['stamina'] = 2;
        \tourRunTakeNode($doc, 0, 0);
        $this->assertSame(['stop' => 0, 'kind' => 'rest', 'won' => true, 'stamina_delta' => 1, 'coins_delta' => 0, 'medals_delta' => 0, 'turns' => 0, 'voided' => false], $doc['last_result']);
        $this->assertSame([3, 0, 1, 'ready'], [$doc['stamina'], $doc['wallet']['earned'], $doc['stop'], $doc['stage']]);
        // With the Stamina upgrade the most is 4.
        $doc = $this->tourDoc('muse', 5, [self::tourLayer(['rest']), self::tourLayer(['rest']), self::tourLayer(['boss'])]);
        $doc['stamina'] = 3;
        $doc['stamina_max'] = 4;
        \tourRunTakeNode($doc, 0, 0);
        $this->assertSame([4, 0, 'route'], [$doc['stamina'], $doc['wallet']['earned'], $doc['stage']]);
        \tourRunChoose($doc, 1, 0);
        $this->assertSame([4, 20, 'ready', 2], [$doc['stamina'], $doc['wallet']['earned'], $doc['stage'], $doc['stop']]);
    }

    /** The lanes a run may step onto, and what stepping onto a node that does not exist does. */
    public function testOptionsFollowThePath(): void
    {
        $doc = $this->tourDoc('liella', 4242);
        $this->assertSame([0], \tourRunOptions($doc, 0));
        $this->assertSame([], \tourRunOptions($doc, 1), 'nothing is on offer before the node in front of it is taken');
        $this->assertSame([], \tourRunOptions($doc, 7));
        $this->assertSame([], \tourRunOptions($doc, -1));
        foreach ($doc['plan']['layers'] as $i => $nodes) {
            if ($i === 6) {
                break;
            }
            foreach ($nodes as $lane => $node) {
                $at = $doc;
                $at['path'][$i] = $lane;
                $this->assertSame($node['next'], \tourRunOptions($at, $i + 1), "from node $i-$lane");
            }
        }
        try {
            \tourRunTakeNode($doc, 1, 9);
            $this->fail('a node that is not on the map');
        } catch (\TourFail $e) {
            $this->assertSame('route_invalid', $e->tourCode);
        }
        $this->assertSame([], $doc['path']);
    }

    /** Item 22: the finish hook settles the run; tour_state only reports it. A win pays Coins and Medals. */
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
        $this->assertSame(['coins' => 10, 'medals' => 30], $run['plan']['stops'][0]['pay']);
        $this->assertSame(10, $run['coins']['earned']);
        $this->assertSame(['advance' => 0, 'earned' => 30, 'spent' => 0], $run['wallet']);
        $this->assertCount(1, $run['results']);
        $this->assertSame(['stop' => 0, 'attempt' => 0, 'kind' => 'sprint', 'won' => true, 'end_reason' => 'game', 'room_id' => $start['room_id']],
            array_intersect_key($run['results'][0], array_flip(['stop', 'attempt', 'kind', 'won', 'end_reason', 'room_id'])));
        $seq = $run['seq'];

        $state = \apiTourState($cred);
        $this->tourAssertCleanAnswer($state);
        $this->assertSame(['success', 'run'], array_keys($state));
        $view = $state['run'];
        $this->assertSame('draft', $view['stage']);
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 10, 'medals_delta' => 30, 'turns' => $end['turn'], 'voided' => false], $view['last_result']);
        $this->assertSame('won', $view['stops'][0]['state']);
        $this->assertSame('locked', $view['stops'][1]['state']);
        $this->assertNull($view['room']);
        $this->assertNull($view['route'], 'the way on is chosen after the pick');
        $this->assertSame(['have' => 30, 'earned' => 30, 'spent' => 0, 'advance' => 0], $view['wallet']);
        $this->assertSame(['amount' => 30, 'granted' => 0, 'balance' => null], $view['bank'], 'what the run would keep if it ended now');
        $this->assertSame(['stop', 'offer', 'suggest', 'legal', 'again'], array_keys($view['draft']));
        $this->assertSame(0, $view['draft']['stop']);
        $this->assertCount(3, $view['draft']['offer']);
        $this->assertSame($seq, $this->tourRun($cred)['seq'], 'tour_state had nothing to write');

        // A second settle of the same finished room changes nothing.
        \tourRunSettleByRoom(\loadGame($start['room_id']));
        $this->assertSame($seq, $this->tourRun($cred)['seq']);
        $this->assertSame(10, $this->tourRun($cred)['coins']['earned']);
        $this->assertSame(30, $this->tourRun($cred)['wallet']['earned']);

        // Starting the next match is refused until the pick is made.
        $this->fail200(\apiTourMatchStart($cred), 'stage_mismatch');

        // After the pick the run stands before layer 1, which the first node leads into everywhere.
        $view = $this->tourSkipDraft($cred)['run'];
        $this->assertSame(['route', 1], [$view['stage'], $view['stop']]);
        $this->assertSame(['stop' => 1, 'options' => [0, 1, 2]], $view['route']);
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
        $this->assertSame(['active', 'draft', 0, 3, 10, 30], [$run['status'], $run['stage'], $run['stop'], $run['stamina'], $run['coins']['earned'], $run['wallet']['earned']]);
        $this->assertNull($run['room']);
        $this->assertSame('game', $run['results'][0]['end_reason']);
        // Late requests for the finished room change nothing.
        $seq = $run['seq'];
        $this->tourAct($start, 'p1', 'resign');
        $this->tourAct($start, 'p1', 'live_show_ack', ['stage_seq' => 0]);
        $this->assertSame($seq, $this->tourRun($cred)['seq']);
        $this->assertSame('p1', \loadGame($start['room_id'])['winner']);
    }

    /** A loss through the finish hook costs one Stamina and moves on: no Coins, no Medals, no draft. */
    public function testLossCostsOneStaminaAndMovesOn(): void
    {
        [$cred] = $this->tourNew(['deck' => 'sunshine']);
        $start = $this->tourStart($cred);
        $this->tourFinish($start, 'p2');
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 'route', 1, 0, 2], [$run['status'], $run['stage'], $run['stop'], $run['attempt'], $run['stamina']]);
        $this->assertSame(0, $run['coins']['earned']);
        $this->assertSame(0, $run['wallet']['earned']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => false, 'stamina_delta' => -1, 'coins_delta' => 0, 'medals_delta' => 0], array_slice($view['last_result'], 0, 6));
        $this->assertSame(['lost', 'current'], [$view['stops'][0]['state'], $view['stops'][1]['state']]);
        $this->assertSame(['done', false], [$view['map']['layers'][0][0]['state'], $view['map']['layers'][0][0]['won']]);
        $this->assertNull($view['draft']);
        $this->assertSame([0, 1, 2], $view['route']['options']);
    }

    /** Item 23. */
    public function testDraftPick(): void
    {
        [$cred] = $this->tourNewOnMap(['deck' => 'nijigasaki'], self::line(4));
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

        // This deck's bonus is one more card than the plan's three.
        $this->assertCount(4, $draft['offer']);
        foreach ([4, -2, 99, 'x', null] as $badPick) {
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
        $this->assertSame([1, 0, 'route'], [$after['stop'], $after['attempt'], $after['stage']]);
        $this->assertNull($resp['run']['draft']);
        $this->assertSame($before['wallet'], $after['wallet'], 'a draft pick costs nothing');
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
        $this->tourWalk($cred);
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
        $this->assertSame([2, 'route'], [$end['stop'], $end['stage']]);
    }

    /** Item 24, first part: the run fails when the last Stamina is lost. */
    public function testThreeLostStopsFailTheRun(): void
    {
        $layers = [self::tourLayer(['sprint']), self::tourLayer(['sprint']), self::tourLayer(['encore']), self::tourLayer(['sprint']), self::tourLayer(['boss'])];
        [$cred] = $this->tourNewOnMap(['deck' => 'hasunosora'], $layers);
        foreach ([2, 1] as $left) {
            $this->tourFreshIp();
            $this->tourPlayStop($cred, false);
            $run = $this->tourRun($cred);
            $this->assertSame(['active', 'route', $left], [$run['status'], $run['stage'], $run['stamina']]);
            $this->tourWalk($cred);
        }
        $this->assertSame('encore', $this->tourRun($cred)['plan']['stops'][2]['kind']);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['index', 'kind', 'venue', 'state', 'pay', 'stage', 'my_stage', 'cpu_difficulty', 'head', 'encore'], array_keys($view['stops'][2]));
        $this->assertSame(['live'], array_keys($view['stops'][2]['encore']), 'the Encore shows its Live and nothing of the answer');
        $this->assertSame([[], ['sure' => false, 'chance' => 0]], [$view['stops'][2]['stage'], $view['stops'][2]['my_stage']]);
        // The third loss is the Encore missed at the turn limit.
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame(['failed', 'done', 0, 2], [$run['status'], $run['stage'], $run['stamina'], $run['stop']]);
        $this->assertSame('turn_limit', $run['results'][2]['end_reason']);
        $this->assertSame('guest', $run['coins']['state']);
        $this->assertSame([0, 0, 0], $run['path'], 'the run never went past the Encore');

        $view = \apiTourState($cred)['run'];
        $this->assertSame(['lost', 'lost', 'lost', 'locked', 'locked'], array_column($view['stops'], 'state'));
        $this->assertSame(['done', 'done', 'done', 'off', 'off'], array_map(static fn(array $l): string => $l[0]['state'], $view['map']['layers']));
        $this->assertNull($view['room']);
        $this->assertNull($view['draft']);
        $this->assertNull($view['route']);
        $this->assertNull($view['shop']);
        $this->assertSame(['stop' => 2, 'kind' => 'encore', 'won' => false, 'stamina_delta' => -1], array_slice($view['last_result'], 0, 4));
        $this->fail200(\apiTourMatchStart($cred), 'run_over');
        $this->fail200(\apiTourForfeitStop($cred), 'run_over');
        $this->fail200(\apiTourDraftPick($cred + ['stop' => 2, 'pick' => -1]), 'stage_mismatch');
        $this->fail200(\apiTourRoutePick($cred + ['stop' => 3, 'lane' => 0]), 'stage_mismatch');
        $this->fail200(\apiTourRoutePick($cred + ['stop' => 2, 'lane' => 0]), 'stage_mismatch');
        $this->fail200(\apiTourShopBuy($cred + ['stop' => 2, 'item' => 'stamina']), 'stage_mismatch');
        $this->fail200(\apiTourShopLeave($cred + ['stop' => 2]), 'stage_mismatch');
        $over = \apiTourAbandon($cred);
        $this->assertTrue($over['success']);
        $this->assertSame('failed', $over['run']['status'], 'a finished run stays what it was');
    }

    /**
     * Items 24 (second part) and 27: a whole guest run on the real map. Every match on the way is won,
     * the last one after one loss.
     */
    public function testGuestRunToTheEnd(): void
    {
        $hasDb = extension_loaded('pdo_sqlite');
        $count = static fn(string $sql): int => intval(\tcgDb()->query($sql)->fetchColumn());
        if ($hasDb) {
            \tcgTourMetaEnsureSchema();
            $usersBefore = $count('SELECT COUNT(*) FROM tcg_users');
            $grantsBefore = $count('SELECT COUNT(*) FROM tcg_coin_grants');
            $metaBefore = $count('SELECT COUNT(*) FROM tcg_tour_meta');
        }

        [$cred] = $this->tourNew(['seed' => \tourSeedEncode(1, 'liella', 4242), 'name' => 'Aki']);
        $final = $this->tourPlayRunToClear($cred, true)['run'];
        $run = $this->tourRun($cred);
        [$coins, $medals] = $this->tourWonPay($run);

        $this->assertSame(['cleared', 'done', 9, 1, 2], [$final['status'], $final['stage'], $final['stop'], $final['attempt'], $final['stamina']]);
        $this->assertSame(10, $final['total']);
        foreach ($final['stops'] as $i => $row) {
            $this->assertSame(\tourPlanIsMatchKind($row['kind']) ? 'won' : 'visited', $row['state'], "layer $i ({$row['kind']})");
            $this->assertSame($run['plan']['layers'][$i][$run['path'][$i]]['kind'], $row['kind']);
        }
        $this->assertCount(10, $run['path'], 'one node taken in every layer');
        foreach ($run['path'] as $i => $lane) {
            if ($i > 0) {
                $this->assertContains($lane, $run['plan']['layers'][$i - 1][$run['path'][$i - 1]]['next'], "layer $i was reached along a path");
            }
        }
        $this->assertGreaterThanOrEqual(110 + 10, $coins);
        $this->assertLessThanOrEqual(260, $coins);
        $this->assertSame(['earned' => $coins, 'state' => 'guest', 'granted' => 0, 'capped' => false, 'balance' => null, 'run_cap' => 600], $final['coins']);
        // Medals: the matches won, plus 20 for a rest stop taken at full Stamina. A guest keeps none.
        $rests = count(array_filter($final['stops'], static fn(array $r): bool => $r['kind'] === 'rest'));
        $this->assertSame($medals + 20 * $rests, $final['wallet']['earned']);
        $this->assertSame(['have' => $final['wallet']['earned'], 'earned' => $final['wallet']['earned'], 'spent' => 0, 'advance' => 0], $final['wallet']);
        $this->assertSame(['amount' => $final['wallet']['earned'], 'granted' => 0, 'balance' => null], $final['bank']);
        $this->assertFalse($final['signed_in']);
        $this->assertNull($final['room']);
        $this->assertNull($final['draft']);
        $this->assertNull($final['route']);
        $this->assertSame(['stop' => 9, 'kind' => 'boss', 'won' => true, 'stamina_delta' => 0, 'coins_delta' => 110, 'medals_delta' => 150], array_slice($final['last_result'], 0, 6));
        foreach ($final['map']['layers'] as $i => $nodes) {
            foreach ($nodes as $lane => $node) {
                $this->assertSame($run['path'][$i] === $lane ? 'done' : 'off', $node['state'], "node $i-$lane of an ended run");
            }
        }

        $this->assertSame([false, true], array_slice(array_column($run['results'], 'won'), -2));
        $this->assertSame([9, 9], array_slice(array_column($run['results'], 'stop'), -2));
        $this->assertSame([0, 1], array_slice(array_column($run['results'], 'attempt'), -2));
        $this->assertNotContains(false, array_slice(array_column($run['results'], 'won'), 0, -2));
        $this->fail200(\apiTourMatchStart($cred), 'run_over');

        if ($hasDb) {
            $this->assertSame($usersBefore, $count('SELECT COUNT(*) FROM tcg_users'), 'a guest run creates no account row');
            $this->assertSame($grantsBefore, $count('SELECT COUNT(*) FROM tcg_coin_grants'), 'a guest run writes no grant');
            $this->assertSame($metaBefore, $count('SELECT COUNT(*) FROM tcg_tour_meta'), 'a guest run keeps no Medals');
        }
    }

    /**
     * Many runs on their real maps, without rooms: results are applied directly, the way on, the picks
     * and the purchases are chosen by a seeded dice. Whatever happens, the run stays consistent: it
     * follows the paths, its Stamina and Medals add up, and it ends cleared or failed.
     */
    public function testManyRunsStayConsistentOnTheirMaps(): void
    {
        $ended = ['cleared' => 0, 'failed' => 0];
        $seen = ['route' => 0, 'single' => 0, 'shop' => 0, 'rest' => 0, 'draft' => 0, 'bought' => 0, 'retry' => 0];
        foreach (\TOUR_SEED_STARTERS as $s => $starter) {
            for ($k = 0; $k < 12; $k++) {
                $run = $this->tourDoc($starter, 50000 + $s * 9973 + $k * 104729);
                $label = $run['seed'];
                mt_srand(crc32($label));
                $winPct = [35, 60, 85][$k % 3];
                \tourRunEnter($run, 0);
                $losses = 0;
                $refills = 0;
                $spent = 0;
                $medals = 0;
                $coins = 0;
                $restStamina = 0;
                for ($step = 0; $step < 80 && $run['status'] === 'active'; $step++) {
                    $stop = $run['stop'];
                    $view = \tourRunView($run);
                    $this->assertSame($run['stage'], $view['stage'], $label);
                    $this->assertSame(\tourRunWallet($run), $view['wallet']['have'], $label);
                    $this->assertSame($view['wallet']['advance'] + $view['wallet']['earned'] - $view['wallet']['spent'], $view['wallet']['have'], $label);
                    $this->assertLessThanOrEqual($view['wallet']['earned'], $view['bank']['amount'], $label);
                    $this->assertSame($run['stage'] === 'route', $view['route'] !== null, $label);
                    $this->assertSame($run['stage'] === 'shop', $view['shop'] !== null, $label);
                    $this->assertSame($run['stage'] === 'draft', $view['draft'] !== null, $label);
                    $open = [];
                    foreach ($view['map']['layers'][$stop] as $node) {
                        if ($node['state'] === 'open') {
                            $open[] = $node['lane'];
                        }
                    }
                    if ($run['stage'] === 'route') {
                        $options = \tourRunOptions($run, $stop);
                        $this->assertGreaterThanOrEqual(1, count($options), $label);
                        $this->assertTrue($stop > 0 && $stop < count($view['map']['layers']) - 1, "$label: the first and the last node are stepped onto without asking");
                        $seen['single'] += count($options) === 1 ? 1 : 0;
                        $this->assertSame($options, $view['route']['options'], $label);
                        $this->assertSame($options, $open, "$label: the open nodes of the map are the options");
                        $this->assertSame($run['plan']['layers'][$stop - 1][$run['path'][$stop - 1]]['next'], $options, $label);
                        $lane = $options[mt_rand(0, count($options) - 1)];
                        \tourRunChoose($run, $stop, $lane);
                        $this->assertSame($lane, $run['path'][$stop], $label);
                        $seen['route']++;
                    } elseif ($run['stage'] === 'shop') {
                        $this->assertSame([], $open, $label);
                        $this->assertSame('shop', $run['plan']['stops'][$stop]['kind'], $label);
                        $items = array_merge($view['shop']['cards'], $view['shop']['perks'], [$view['shop']['stamina']]);
                        shuffle($items);
                        foreach ($items as $it) {
                            // A card bought here makes the other cards cheaper: read the price it has now.
                            $now = \tourRunShopView($run);
                            $it['price'] = array_column(array_merge($now['cards'], $now['perks'], [$now['stamina']]), 'price', 'item')[$it['item']];
                            if ($it['sold'] || $it['price'] > \tourRunWallet($run) || mt_rand(0, 1) === 0) {
                                continue;
                            }
                            $have = \tourRunWallet($run);
                            \tourRunShopBuy($run, $stop, $it['item'], $it['suggest'] ?? -1);
                            $this->assertSame($have - $it['price'], \tourRunWallet($run), "$label: {$it['item']} was charged once");
                            $spent += $it['price'];
                            $refills += $it['item'] === 'stamina' ? 1 : 0;
                            $seen['bought']++;
                        }
                        $check = \tcgValidateDeckLists($run['deck']['main'], $run['deck']['energy'], \tourCardMap(), null);
                        $this->assertTrue($check['valid'], "$label: the deck is legal after shopping");
                        \tourRunShopLeave($run, $stop);
                        $seen['shop']++;
                    } elseif (in_array($run['stage'], ['gacha', 'workshop', 'studio'], true)) {
                        // The new stops are walked through here; TourStopsTest plays them.
                        $this->assertSame($run['stage'], $run['plan']['stops'][$stop]['kind'], $label);
                        $this->assertNotNull($view[$run['stage']], $label);
                        \tourRunShopLeave($run, $stop);
                    } elseif ($run['stage'] === 'event') {
                        $this->assertNotNull($view['event'], $label);
                        $before = [$run['stamina'], count($run['deck']['main'])];
                        \tourRunEventPick($run, $stop, 1);
                        $this->assertSame($before, [$run['stamina'], count($run['deck']['main'])], "$label: the second option never costs Stamina or a card");
                        $medals += $run['last_result']['medals_delta'];
                    } elseif ($run['stage'] === 'draft') {
                        $pick = mt_rand(-1, 2);
                        \tourRunDraftPick($run, $stop, $pick, $pick < 0 ? -1 : $view['draft']['suggest'][$pick]);
                        $seen['draft']++;
                    } else {
                        $this->assertSame('ready', $run['stage'], $label);
                        $node = $run['plan']['stops'][$stop];
                        $this->assertTrue(\tourPlanIsMatchKind($node['kind']), "$label: only a match waits to be started");
                        $this->assertSame($node['id'], $run['plan']['layers'][$stop][$run['path'][$stop]]['id'], $label);
                        if ($view['retry'] !== null) {
                            $this->assertSame(['price' => 25, 'paid' => false], $view['retry'], $label);
                            if (mt_rand(0, 1) === 0) {
                                $have = [$run['stamina'], \tourRunWallet($run), count($run['results'])];
                                $this->assertTrue(\tourRunForfeitCurrent($run), $label);
                                $this->assertGreaterThan($stop, $run['stop'], "$label: the run moves on");
                                $this->assertCount($have[2], $run['results'], "$label: passing up another try is no second loss");
                                continue;
                            }
                            \tourRunRetryPay($run);
                            $spent += 25;
                        }
                        $won = mt_rand(0, 99) < $winPct;
                        $seen['retry'] += $run['attempt'] > 0 ? 1 : 0;
                        \tourRunApplyResult($run, ['stop' => $stop, 'attempt' => $run['attempt'], 'kind' => $node['kind'], 'won' => $won, 'turns' => 4, 'end_reason' => 'game', 'room_id' => 'AAAAAAAA', 'at' => 0]);
                        $losses += $won ? 0 : 1;
                        $coins += $won ? $node['pay']['coins'] : 0;
                        $medals += $won ? $node['pay']['medals'] : 0;
                        $this->assertSame($won && $stop < 6 ? 'draft' : $run['stage'], $run['stage'], $label);
                    }
                    $this->assertGreaterThanOrEqual($stop, $run['stop'], "$label: a run never goes back");
                    $this->assertLessThanOrEqual($run['stamina_max'], $run['stamina'], $label);
                    $this->assertGreaterThanOrEqual(0, $run['stamina'], $label);
                }
                // Rest stops on the path: each gave one Stamina or 20 Medals.
                $rests = 0;
                foreach ($run['path'] as $i => $lane) {
                    $node = $run['plan']['layers'][$i][$lane];
                    $taken = $run['plan']['stops'][$i];
                    if (isset($taken['offer_deck'])) { // the deck bonus added a card to this offer
                        unset($taken['offer_deck']);
                        array_pop($taken['offer']);
                    }
                    $this->assertSame($node, $taken, "$label: the row of layer $i is the node taken");
                    if ($i > 0) {
                        $this->assertContains($lane, $run['plan']['layers'][$i - 1][$run['path'][$i - 1]]['next'], "$label: layer $i was reached along a path");
                    }
                    $rests += $node['kind'] === 'rest' ? 1 : 0;
                }
                $seen['rest'] += $rests;
                $restMedals = intdiv($run['wallet']['earned'] - $medals, 20);
                $this->assertSame($medals + 20 * $restMedals, $run['wallet']['earned'], "$label: Medals come from wins and rest stops only");
                $this->assertGreaterThanOrEqual(0, $restMedals, $label);
                $this->assertLessThanOrEqual($rests, $restMedals, $label);
                $this->assertSame(3 - $losses + $refills + ($rests - $restMedals), $run['stamina'], "$label: Stamina adds up");
                $this->assertSame($spent, $run['wallet']['spent'], $label);
                $this->assertSame($coins, $run['coins']['earned'], $label);
                $this->assertSame($run['wallet']['earned'] - $spent, $run['bank']['amount'], "$label: without an advance the run keeps what it did not spend");
                $this->assertContains($run['status'], ['cleared', 'failed'], $label);
                $this->assertSame(['done', 'guest', null], [$run['stage'], $run['coins']['state'], $run['room']], $label);
                if ($run['status'] === 'cleared') {
                    $this->assertSame([9, true], [$run['stop'], end($run['results'])['won']], $label);
                    $this->assertCount(10, $run['path'], $label);
                    $this->assertGreaterThan(0, $run['stamina'], $label);
                } else {
                    $this->assertSame([0, false], [$run['stamina'], end($run['results'])['won']], $label);
                }
                $ended[$run['status']]++;
                $view = \tourRunView($run);
                $this->assertSame([null, null, null], [$view['route'], $view['shop'], $view['draft']], $label);
            }
        }
        mt_srand();
        $this->assertGreaterThan(15, $ended['cleared'], json_encode($ended));
        $this->assertGreaterThan(15, $ended['failed'], json_encode($ended));
        foreach ($seen as $what => $n) {
            $this->assertGreaterThan(10, $n, "$what was exercised " . json_encode($seen));
        }
    }

    /** The last stop is played again after a loss, with a different seeded opening, while Stamina remains. */
    public function testBossRetryView(): void
    {
        $boss = self::tourLayer(['boss'], ['cpu' => 'hard', 'stage' => [9, 6], 'upgrades' => 10, 'coins' => 110, 'medals' => 100, 'venue' => 'dome']);
        [$cred, $run] = $this->tourNewOnMap(['deck' => 'muse'], [$boss]);
        $this->assertSame([0, 'ready'], [$run['stop'], $run['stage']]);
        $first = $this->tourStart($cred);
        $this->assertSame('hard', $first['cpu_difficulty']);
        $opening = $this->tourNos(\loadGame($first['room_id'])['players']['p1']['hand']);
        $this->tourFinish($first, 'p2');
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 0, 1, 2], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $row = $view['stops'][0];
        $this->assertSame('current', $row['state']);
        $this->assertSame(1, $row['attempts_lost']);
        $this->assertSame(['p1' => 0, 'p2' => 0], $row['head'], 'the boss of the first map starts level');
        $this->assertSame(['stage_card', 'extra_energy'], array_keys($row['boss']));
        $this->assertSame(['center', 'left'], array_column($row['stage'], 'slot'));
        $this->assertSame($row['boss']['stage_card'], $row['stage'][0]['card']);
        $this->assertSame(['coins' => 110, 'medals' => 100], $row['pay']);
        $this->assertSame(['stop' => 0, 'kind' => 'boss', 'won' => false, 'stamina_delta' => -1], array_slice($view['last_result'], 0, 4));
        $this->assertSame(['current', false], [$view['map']['layers'][0][0]['state'], $view['map']['layers'][0][0]['won']]);

        $second = $this->tourStart($cred);
        $this->assertNotSame($first['room_id'], $second['room_id']);
        $room = \loadGame($second['room_id']);
        $this->assertSame(1, $room['tour']['attempt']);
        $this->assertNotSame($opening, $this->tourNos($room['players']['p1']['hand']));

        // Lost again, then won on the last Stamina: the run is cleared and paid for one win.
        $this->tourFinish($second, 'p2');
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 0, 2, 1, 2], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina'], $view['stops'][0]['attempts_lost']]);
        $this->tourFreshIp();
        $this->tourPlayStop($cred, true);
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['cleared', 'done', 0, 2, 1], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $this->assertSame([110, 100, 100], [$view['coins']['earned'], $view['wallet']['earned'], $view['bank']['amount']]);
        $this->assertSame('won', $view['stops'][0]['state']);
        $this->assertNull($view['draft'], 'the last stop has no draft');
    }

    /** The last stop lost with one Stamina left ends the run. */
    public function testLastStopLostOnTheLastStaminaFailsTheRun(): void
    {
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], self::line(2), static function (array &$run): void {
            $run['stamina'] = 1;
        });
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $view = $this->tourForfeit($cred)['run'];
        $this->assertSame(['failed', 'done', 1, 0, 0], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $this->assertSame(['won', 'lost'], array_column($view['stops'], 'state'));
        $this->assertSame([10, 30, 30, 'guest'], [$view['coins']['earned'], $view['wallet']['earned'], $view['bank']['amount'], $view['coins']['state']]);
        $this->fail200(\apiTourMatchStart($cred), 'run_over');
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
            $this->tourNos(array_filter($room['players']['p2']['stage'], 'is_array')),
            $room['first_player'],
        ];

        // The room disappears (expired or lost with the store).
        \tcgResolveGameStore()->delete($first['room_id']);
        $this->assertNull(\loadGame($first['room_id']));
        $view = \apiTourState($cred)['run'];
        $this->assertSame(['active', 'ready', 0, 0, 3], [$view['status'], $view['stage'], $view['stop'], $view['attempt'], $view['stamina']]);
        $this->assertSame(['stop' => 0, 'kind' => 'sprint', 'won' => false, 'stamina_delta' => 0, 'coins_delta' => 0, 'medals_delta' => 0, 'turns' => 0, 'voided' => true], $view['last_result']);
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
        $this->assertSame([0, 0], [$this->tourRun($cred)['coins']['earned'], $this->tourRun($cred)['wallet']['earned']]);
    }

    /** A room that finished while the finish hook could not reach the run is settled by the next call, whichever it is. */
    public function testFinishedRoomIsSettledByTheNextCall(): void
    {
        foreach (['state', 'match_start', 'draft_pick', 'route_pick', 'shop_buy', 'shop_leave'] as $via) {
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
            } elseif ($via === 'draft_pick') {
                $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => -1]);
                $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
                $this->assertSame([1, 'route'], [$resp['run']['stop'], $resp['run']['stage']]);
            } elseif ($via === 'route_pick') {
                // The node the run stands on is named: nothing to choose, and the settled run is answered.
                $resp = \apiTourRoutePick($cred + ['stop' => 0, 'lane' => 0]);
                $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
                $this->assertSame('draft', $resp['run']['stage']);
            } else {
                $resp = $via === 'shop_buy' ? \apiTourShopBuy($cred + ['stop' => 0, 'item' => 'stamina']) : \apiTourShopLeave($cred + ['stop' => 0]);
                $this->fail200($resp, 'stage_mismatch');
                $this->assertSame('draft', $resp['run']['stage'], 'the answer shows the settled run');
            }
            $run = $this->tourRun($cred);
            $this->assertCount(1, $run['results'], $via);
            $this->assertSame(10, $run['coins']['earned'], $via);
            $this->assertSame(30, $run['wallet']['earned'], $via);
        }
    }

    /** Item 26, first part. */
    public function testForfeitCostsExactlyOneStamina(): void
    {
        [$cred] = $this->tourNewOnMap(['deck' => 'nijigasaki_cheer'], self::line(3));
        $start = $this->tourStart($cred);
        $this->tourAct($start, 'p1', 'mulligan', ['card_ids' => []]);

        $resp = \apiTourForfeitStop($cred);
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['success', 'run'], array_keys($resp));
        $this->assertSame([2, 1, 'route', 'active'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage'], $resp['run']['status']]);
        $room = \loadGame($start['room_id']);
        $this->assertSame(['finished', 'p2', 'resign', 'p1'], [$room['status'], $room['winner'], $room['end_reason'], $room['resigned_by']]);
        $this->assertSame('resign', $this->tourRun($cred)['results'][0]['end_reason']);

        // Again, and again with the stop that was given up named: nothing more is lost.
        foreach ([[], ['stop' => 0, 'attempt' => 0]] as $extra) {
            $resp = \apiTourForfeitStop($cred + $extra);
            $this->assertTrue($resp['success']);
            $this->assertSame([2, 1, 'route'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage']]);
        }
        $this->assertCount(1, $this->tourRun($cred)['results']);
        // A node that has not been stepped onto cannot be given up, named or not.
        $resp = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertSame([2, 1, 'route'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage']]);
        $this->assertCount(1, $this->tourRun($cred)['results']);
        $this->tourWalk($cred);

        // A stop that was not started is given up only when the request names it.
        $resp = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertTrue($resp['success']);
        $this->assertSame([1, 2, 'ready'], [$resp['run']['stamina'], $resp['run']['stop'], $resp['run']['stage']], 'the last node is stepped onto at once');
        $this->assertSame('forfeit', $this->tourRun($cred)['results'][1]['end_reason']);
        $resp = \apiTourForfeitStop($cred + ['stop' => 1, 'attempt' => 0]);
        $this->assertSame(1, $resp['run']['stamina'], 'the same request again changes nothing');
        $this->assertSame([0, 0], [$resp['run']['coins']['earned'], $resp['run']['wallet']['earned']]);
    }

    /** Ending the run early: the open room is resigned but not counted, what was earned is kept. */
    public function testAbandon(): void
    {
        [$cred] = $this->tourNewOnMap(['deck' => 'muse'], self::line(3));
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $this->tourWalk($cred);
        $start = $this->tourStart($cred);

        $resp = \apiTourAbandon($cred);
        $this->assertTrue($resp['success']);
        $this->tourAssertCleanAnswer($resp);
        $this->assertSame(['abandoned', 'done', 3, 1], [$resp['run']['status'], $resp['run']['stage'], $resp['run']['stamina'], $resp['run']['stop']]);
        $this->assertSame(10, $resp['run']['coins']['earned']);
        $this->assertSame('guest', $resp['run']['coins']['state']);
        $this->assertSame(['amount' => 30, 'granted' => 0, 'balance' => null], $resp['run']['bank'], 'a guest run counts its Medals but keeps none');
        $this->assertNull($resp['run']['room']);
        $this->assertSame(['won', 'locked', 'locked'], array_column($resp['run']['stops'], 'state'));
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
        $this->fail200(\apiTourRoutePick($cred + ['stop' => 1, 'lane' => 0]), 'stage_mismatch');

        // Ending a run that waits at a route choice works the same way.
        $this->tourFreshIp();
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $this->tourForfeit($cred);
        $this->assertSame('route', $this->tourRun($cred)['stage']);
        $resp = \apiTourAbandon($cred);
        $this->assertSame(['abandoned', 'done', 2, 1], [$resp['run']['status'], $resp['run']['stage'], $resp['run']['stamina'], $resp['run']['stop']]);
        $this->assertNull($resp['run']['route']);
        $this->assertSame(['lost', 'locked'], array_slice(array_column($resp['run']['stops'], 'state'), 0, 2));
        $this->assertNotContains('open', array_merge(...array_map(static fn(array $l): array => array_column($l, 'state'), $resp['run']['map']['layers'])));
    }

    /**
     * Item 6: a run document from before the map (v 1, five fixed stops, no layers) cannot be
     * continued. The first action that loads it ends it; what it had earned stays owed.
     */
    public function testARunFromBeforeTheMapIsEndedByItsNextCall(): void
    {
        $calls = [
            'tour_state' => static fn(array $c): array => \apiTourState($c),
            'tour_match_start' => static fn(array $c): array => \apiTourMatchStart($c),
            'tour_draft_pick' => static fn(array $c): array => \apiTourDraftPick($c + ['stop' => 1, 'pick' => -1]),
            'tour_route_pick' => static fn(array $c): array => \apiTourRoutePick($c + ['stop' => 1, 'lane' => 0]),
            'tour_shop_leave' => static fn(array $c): array => \apiTourShopLeave($c + ['stop' => 1]),
            'tour_forfeit_stop' => static fn(array $c): array => \apiTourForfeitStop($c + ['stop' => 1, 'attempt' => 0]),
            'tour_abandon' => static fn(array $c): array => \apiTourAbandon($c),
        ];
        foreach ($calls as $name => $call) {
            $this->tourFreshIp();
            [$cred] = $this->tourNew(['deck' => 'muse']);
            $old = $this->tourPatchRun($cred, static function (array &$run): void {
                // What tour_new used to store: five stops, no map, no wallet.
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
            $this->assertSame([1, 'active'], [$old['v'], $old['status']]);

            $resp = $call($cred);
            $stored = $this->tourRun($cred);
            $this->assertSame(['abandoned', 'done', 1], [$stored['status'], $stored['stage'], $stored['stop']], "$name ended the old run");
            $this->assertNull($stored['room'], $name);
            $this->assertSame(30, $stored['coins']['earned'], "$name: what was earned is kept");
            $this->assertSame('guest', $stored['coins']['state'], $name);
            $this->assertSame(['amount' => 0, 'granted' => 0, 'balance' => null], $stored['bank'], "$name: an old run has no Medals");
            $this->assertCount(1, $stored['results'], "$name: no stop was counted as lost");
            $this->assertSame(3, $stored['stamina'], $name);

            // The answer shows an ended run and never opens a room for it.
            $this->tourAssertCleanAnswer($resp);
            $this->assertArrayNotHasKey('room_id', $resp, $name);
            if (in_array($name, ['tour_state', 'tour_abandon', 'tour_forfeit_stop'], true)) {
                $this->assertTrue($resp['success'], $name);
            } else {
                $this->assertSame([false, $name === 'tour_match_start' ? 'run_over' : 'stage_mismatch'], [$resp['success'], $resp['code'] ?? null], $name);
            }
            {
                $view = $resp['run'];
                $this->assertSame(['abandoned', 'done', 30], [$view['status'], $view['stage'], $view['coins']['earned']], $name);
                $this->assertSame(['layers' => []], $view['map'], "$name: an old run has no map to show");
                $this->assertNull($view['route'], $name);
                $this->assertNull($view['shop'], $name);
                $this->assertSame(['have' => 0, 'earned' => 0, 'spent' => 0, 'advance' => 0], $view['wallet'], $name);
                $this->assertSame(5, $view['total'], $name);
            }
            // Later calls leave it as it is.
            $seq = $stored['seq'];
            $this->assertSame('abandoned', \apiTourState($cred)['run']['status']);
            $this->assertSame($seq, $this->tourRun($cred)['seq'], $name);
        }
    }

    /** A run of the current version is never ended that way, whatever stage it is in. */
    public function testACurrentRunIsNotTakenForAnOldOne(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        $this->assertSame(2, $this->tourRun($cred)['v']);
        foreach ([\apiTourState($cred), \apiTourRoutePick($cred + ['stop' => 0, 'lane' => 0]), \apiTourShopLeave($cred + ['stop' => 0])] as $resp) {
            $this->assertSame('active', $resp['run']['status']);
        }
        $this->assertSame('active', $this->tourRun($cred)['status']);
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
            $more = [
                \apiTourDraftPick($body + ['stop' => 0, 'pick' => -1]),
                \apiTourRoutePick($body + ['stop' => 0, 'lane' => 0]),
                \apiTourShopBuy($body + ['stop' => 0, 'item' => 'stamina']),
                \apiTourShopLeave($body + ['stop' => 0]),
            ];
            foreach ($more as $resp) {
                $this->fail200($resp, 'run_not_found');
                $this->assertArrayNotHasKey('run', $resp);
            }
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
            $this->assertTrue($this->tourApiNew(['deck' => 'muse'])['success']);
        }
        try {
            $this->tourApiNew(['deck' => 'muse']);
            $this->fail('the 21st run from one address is refused');
        } catch (\Exception $e) {
            $this->assertSame(429, $e->getCode());
        }
        // The other buckets are untouched by that.
        $this->assertTrue(\apiTourState($cred)['success']);
        $this->tourStart($cred);
        \tcgRateLimitForAction('create_room');

        // The route and shop actions and tour_meta are limited too (they share one bucket with the draft pick).
        $calls = [
            static fn(): array => \apiTourRoutePick($cred + ['stop' => 0, 'lane' => 0]),
            static fn(): array => \apiTourShopBuy($cred + ['stop' => 0, 'item' => 'stamina']),
            static fn(): array => \apiTourShopLeave($cred + ['stop' => 0]),
            static fn(): array => \apiTourMeta([]),
        ];
        foreach ($calls as $k => $call) {
            $this->tourFreshIp();
            $refused = null;
            for ($i = 1; $i <= 80 && $refused === null; $i++) {
                try {
                    $call();
                } catch (\Exception $e) {
                    $this->assertSame(429, $e->getCode());
                    $refused = $i;
                }
            }
            $this->assertSame(61, $refused, "call $k is refused after 60 requests from one address");
        }
    }
}
