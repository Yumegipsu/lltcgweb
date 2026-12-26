<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/** Live Tour: what each permanent upgrade does inside a run. */
final class TourMetaUpgradesTest extends TestCase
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

    /** A run on a map of single-node layers with these upgrade levels: [credentials, stored run]. */
    private function runWith(array $levels, array $kinds, ?callable $patch = null): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        return $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest'], $layers,
            static function (array &$run) use ($levels, $patch): void {
                $run['meta'] = \tourMetaLevels($levels);
                \tourMetaRunStart($run);
                if ($patch !== null) {
                    $patch($run);
                }
            });
    }

    private function step(array $cred): array
    {
        if ($this->tourRun($cred)['stage'] === 'route') {
            $this->tourRoute($cred, 0);
        }
        return $this->tourRun($cred);
    }

    private function act(array $cred, string $act, array $more = []): array
    {
        return \apiTourStopAct($cred + ['stop' => $this->tourRun($cred)['stop'], 'act' => $act] + $more);
    }

    /** Every level bought gives more than the one before, and the screen shows both numbers. */
    public function testEveryLevelGivesMore(): void
    {
        foreach (TOUR_META_UPGRADES as $id => $costs) {
            for ($lv = 0; $lv < count($costs); $lv++) {
                $this->assertGreaterThan(\tourMetaValueAt($id, $lv), \tourMetaValueAt($id, $lv + 1), "$id level " . ($lv + 1));
            }
        }
        $rows = array_column(\tourMetaView(10, \tourMetaLevels(['loose_change' => 4, 'polish' => 1]))['upgrades'], null, 'id');
        $this->assertSame([20, null, null], [$rows['loose_change']['now'], $rows['loose_change']['next'], $rows['loose_change']['cost']]);
        $this->assertSame([25, 50, 700], [$rows['polish']['now'], $rows['polish']['next'], $rows['polish']['cost']]);
    }

    public function testLooseChangeOnlyInTheFirstShop(): void
    {
        [$cred] = $this->runWith(['loose_change' => 4], ['shop', 'shop', 'boss']);
        $run = $this->step($cred);
        $this->assertSame('shop', $run['stage']);
        $this->assertSame(80, \tourRunPrice($run, 100));
        $this->assertTrue(\apiTourShopLeave($cred + ['stop' => 0])['success']);
        $run = $this->step($cred);
        $this->assertSame(['shop', 1], [$run['stage'], $run['stop']]);
        $this->assertSame(100, \tourRunPrice($run, 100));
    }

    public function testEncoreTipsAndMedalCollector(): void
    {
        $paid = function (array $levels): array {
            $this->tourFreshIp();
            [$cred] = $this->runWith($levels, ['sprint', 'encore', 'boss'], static function (array &$run): void {
                foreach ([0, 1] as $i) {
                    $run['plan']['layers'][$i][0]['pay']['medals'] = 100;
                }
            });
            $this->step($cred);
            $this->tourPlayStop($cred, true);
            $first = $this->tourRun($cred)['wallet']['earned'];
            $this->tourSkipDraft($cred);
            $this->step($cred);
            $this->tourPlayStop($cred, true);
            return [$first, $this->tourRun($cred)['wallet']['earned'] - $first];
        };
        $this->assertSame([100, 100], $paid([]));
        $this->assertSame([100, 120], $paid(['encore_tips' => 4]));
        $this->assertSame([115, 115], $paid(['collector' => 5]));
    }

    public function testWarmUpCards(): void
    {
        $hand = function (int $lv, array $results, int $leg = 0): int {
            $this->tourFreshIp();
            [$cred] = $this->runWith(['warmup' => $lv], ['sprint', 'boss']);
            $run = $this->step($cred);
            $run['results'] = $results;
            $run['leg'] = $leg;
            $state = \tourBuildRoom($run, \tcgLoadCardsData())['state'];
            $p = $state['players']['p1'];
            $ids = array_map(static fn($c): string => (string)(is_array($c) ? ($c['instance_id'] ?? '') : $c), array_merge($p['hand'], $p['main_deck']));
            $this->assertSame(count($ids), count(array_unique($ids)), 'no card is in two places');
            return count($p['hand']);
        };
        $base = $hand(0, []);
        $done = [['stop' => 0, 'kind' => 'sprint', 'won' => true, 'leg' => 0]];
        $this->assertSame([1, 1, 2], [$hand(1, []) - $base, $hand(2, []) - $base, $hand(3, []) - $base]);
        // A later match of the same map (also the first one played again): nothing.
        $this->assertSame([0, 0, 0], [$hand(1, $done) - $base, $hand(2, $done) - $base, $hand(3, $done) - $base]);
        // The first match of the second map: from level 2.
        $this->assertSame([0, 1, 1], [$hand(1, $done, 1) - $base, $hand(2, $done, 1) - $base, $hand(3, $done, 1) - $base]);
    }

    public function testTraineeBenchAddsACardToTheFirstOfferOnly(): void
    {
        [$cred, $run] = $this->runWith(['trainee' => 1], ['sprint', 'sprint', 'boss']);
        $planned = array_map(static fn(int $i): int => count($run['plan']['layers'][$i][0]['offer']), [0, 1]);
        foreach ([1, 0] as $i => $extra) {
            $this->step($cred);
            $this->tourPlayStop($cred, true);
            $offer = \apiTourState($cred)['run']['draft']['offer'];
            $this->assertCount($planned[$i] + $extra, $offer);
            $this->assertCount(count($offer), array_unique($offer));
            if ($i === 0) {
                // The extra card can be taken like the others.
                $view = \apiTourState($cred)['run']['draft'];
                $last = count($offer) - 1;
                $ok = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => $last, 'replace_index' => $view['suggest'][$last]]);
                $this->assertTrue($ok['success'], json_encode($ok['code'] ?? null));
                $this->assertContains($offer[$last], $this->tourRun($cred)['deck']['main']);
            }
        }
    }

    public function testRerollTokenAtADraft(): void
    {
        [$cred] = $this->runWith(['reroll_token' => 2], ['sprint', 'sprint', 'boss']);
        $no = $this->act($cred, 'draft_reroll');
        $this->assertSame([false, 'stage_mismatch'], [$no['success'], $no['code']]);
        $this->step($cred);
        $this->tourPlayStop($cred, true);
        $seen = \apiTourState($cred)['run']['draft'];
        $this->assertSame(2, $seen['reroll']);
        foreach ([1, 0] as $left) {
            $view = $this->act($cred, 'draft_reroll')['run'];
            $this->assertSame($left, $view['meta']['rerolls']);
            $this->assertCount(count($seen['offer']), $view['draft']['offer']);
            $this->assertSame([], array_intersect($seen['offer'], $view['draft']['offer']), 'other cards');
            $seen = $view['draft'];
        }
        $this->assertArrayNotHasKey('reroll', $seen);
        $no = $this->act($cred, 'draft_reroll');
        $this->assertSame([false, 'item_invalid'], [$no['success'], $no['code']]);
        $this->assertSame($seen['offer'], \apiTourState($cred)['run']['draft']['offer']);
    }

    public function testRerollTokenPaysForAGachaRollAndAStudioReroll(): void
    {
        foreach (['gacha' => 'gacha_roll', 'studio' => 'studio_roll'] as $kind => $act) {
            $this->tourFreshIp();
            [$cred] = $this->runWith(['reroll_token' => 1], [$kind, 'boss'], static function (array &$run): void {
                $run['wallet']['earned'] = 500;
            });
            $this->step($cred);
            if ($kind === 'gacha') {
                $this->assertArrayNotHasKey('token', \apiTourState($cred)['run']['gacha'], 'the first roll is free anyway');
                $this->assertSame(1, $this->act($cred, $act)['run']['meta']['rerolls']);
            }
            $view = \apiTourState($cred)['run'][$kind];
            $this->assertSame([0, true], [$view['price'], $view['token'] ?? false], $kind);
            $run = $this->act($cred, $act)['run'];
            $this->assertSame([500, 0], [$run['wallet']['have'], $run['meta']['rerolls']], $kind);
            if ($run[$kind]['left'] > 0) {
                $this->assertGreaterThan(0, $run[$kind]['price'], $kind);
                $this->assertArrayNotHasKey('token', $run[$kind]);
            }
        }
    }

    public function testSouvenirGivesItemsAtTheStart(): void
    {
        foreach ([0, 1, 2] as $lv) {
            $this->tourFreshIp();
            [$cred] = $this->runWith(['souvenir' => $lv], ['sprint', 'boss']);
            $items = \tourRunItems($this->tourRun($cred));
            $this->assertCount($lv, $items);
            foreach ($items as $id) {
                $this->assertArrayHasKey($id, TOUR_PLAN_ITEMS);
            }
        }
    }

    public function testScoutReportNamesTheOpponentsAhead(): void
    {
        foreach ([0, 1] as $lv) {
            $this->tourFreshIp();
            [$cred] = $this->runWith(['scout' => $lv], ['sprint', 'sprint', 'encore', 'boss']);
            $map = \apiTourState($cred)['run']['map']['layers'];
            $this->assertSame('ahead', $map[1][0]['state']);
            $this->assertSame($lv === 1, isset($map[1][0]['opp']));
            $this->assertSame($lv === 1, isset($map[3][0]['opp']));
            $this->assertArrayNotHasKey('opp', $map[2][0], 'the Encore has a prepared board, not a deck to name');
            if ($lv === 1) {
                $this->assertNotSame('', $map[1][0]['opp']['group']);
                $this->assertSame(['group', 'deck_label'], array_keys($map[1][0]['opp']), 'nothing else about it is told');
            }
        }
    }

    public function testCharmPocketSwitchesAtARestStopOnly(): void
    {
        [$cred] = $this->runWith(['charm_pocket' => 1], ['sprint', 'rest', 'sprint', 'boss'], static function (array &$run): void {
            $run['charm'] = ['id' => 'umi', 'lv' => 1];
            $run['charm_spare'] = ['id' => 'kanan', 'lv' => 2];
        });
        $can = \apiTourState($cred)['run']['charm_can'];
        $this->assertSame([['id' => 'kanan', 'lv' => 2], false], [$can['spare'], $can['switch']]);
        $this->assertSame('stage_mismatch', $this->act($cred, 'charm_switch')['code']);
        $this->step($cred);
        $this->tourPlayStop($cred, true);
        $this->tourSkipDraft($cred);
        $this->tourPatchRun($cred, static function (array &$run): void {
            \tourCharmSpend($run);
        });
        $left = \tourCharmUses($this->tourRun($cred))[1];
        $this->tourRoute($cred, 0);
        $before = \apiTourState($cred)['run'];
        $this->assertTrue($before['charm_can']['switch']);
        $on = $this->act($cred, 'charm_switch')['run'];
        $this->assertSame(['kanan', 2, 'umi'], [$on['charm']['id'], $on['charm']['lv'], $on['charm_can']['spare']['id']]);
        $this->assertSame($before['stamina_max'] + 1, $on['stamina_max']);
        // Back again: neither Stamina nor a used-up charm is refilled by switching.
        $back = $this->act($cred, 'charm_switch')['run'];
        $this->assertSame(['umi', $before['stamina'], $before['stamina_max']], [$back['charm']['id'], $back['stamina'], $back['stamina_max']]);
        $this->assertSame($left, \tourCharmUses($this->tourRun($cred))[1]);
        // The next stop ends it.
        $this->step($cred);
        $this->assertSame('stage_mismatch', $this->act($cred, 'charm_switch')['code']);
    }

    public function testFanMailAndCharmPolish(): void
    {
        $won = static fn(int $n): array => array_fill(0, $n, ['kind' => 'sprint', 'won' => true]);
        $run = ['group' => '', 'meta' => \tourMetaLevels(['fan_mail' => 3, 'polish' => 1]), 'charm_wins' => ['umi' => 4], 'results' => $won(2)];
        $delta = \tourCharmRunDelta($run);
        $this->assertSame(['umi' => 5], $delta['use']);
        $this->assertArrayNotHasKey('fan', $delta, 'a Tour with too few wins brings no letters');
        $run['results'] = $won(3);
        $run['meta']['polish'] = 2;
        $delta = \tourCharmRunDelta($run);
        $this->assertSame([['umi' => 6], 3], [$delta['use'], $delta['fan']]);

        $need = TOUR_CHARMS['nico']['need'];
        $start = ['bond' => ['umi' => 1, 'kotori' => 2, 'nico' => $need], 'use' => [], 'runs' => []];
        [$data] = \tourCharmApply($start, 'AAAAAAAAAAAA', ['bond' => [], 'use' => [], 'fan' => 3]);
        $this->assertSame(6, $data['bond']['umi'] + $data['bond']['kotori']);
        $this->assertSame($need, $data['bond']['nico'], 'an unlocked idol needs no more');
        $this->assertCount(3, $data['bond'], 'idols never met get none');
        $this->assertSame($data, \tourCharmApply($data, 'AAAAAAAAAAAA', ['bond' => [], 'use' => [], 'fan' => 3])[0], 'once per Tour');
        $none = ['bond' => [], 'use' => [], 'runs' => []];
        $this->assertSame([], \tourCharmApply($none, 'BBBBBBBBBBBB', ['bond' => [], 'use' => [], 'fan' => 3])[0]['bond']);
    }
}
