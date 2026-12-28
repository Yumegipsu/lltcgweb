<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/** Live Tour: the bonus each starter deck has for the whole Tour (src/Game/Tour/TourStarter.php). */
final class TourStarterBonusTest extends TestCase
{
    use TourTestKit;

    private const STARTERS = ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'];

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

    private function runOf(string $starter, array $kinds, ?callable $patch = null, array $body = []): array
    {
        $this->tourFreshIp();
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        [$cred] = $this->tourNewOnMap($body + ['seed' => \tourSeedEncode(1, $starter, 21), 'name' => 'Guest'], $layers,
            static function (array &$run) use ($patch): void {
                $run['wallet']['earned'] = 1000;
                if ($patch !== null) {
                    $patch($run);
                }
            });
        $this->assertSame($starter, $this->tourRun($cred)['starter']);
        return $cred;
    }

    private function here(array $cred): array
    {
        if ($this->tourRun($cred)['stage'] === 'route') {
            $this->tourRoute($cred, 0);
        }
        return \apiTourState($cred)['run'];
    }

    private function act(array $cred, string $act, array $more = []): array
    {
        $resp = \apiTourStopAct($more + $cred + ['stop' => 0, 'act' => $act]);
        $this->assertTrue($resp['success'], json_encode($resp['code'] ?? null));
        return $resp['run'];
    }

    public function testOnlyTheHasunosoraDeckKeepsLivesAwayOnLaterMaps(): void
    {
        foreach (self::STARTERS as $starter) {
            foreach ([0, 1, 2] as $leg) {
                $hold = static fn(array $spot): bool => \tourStarterCpuHoldsLives(['starter' => $starter, 'leg' => $leg, 'spotlight' => $spot]);
                $this->assertSame($leg === 0 || $starter === 'hasunosora', $hold([]), "$starter map $leg");
                $this->assertSame($leg > 0 && $starter === 'hasunosora', $hold(['early_lives']), "$starter map $leg, Early Lives");
            }
        }
        // In the room, on the second map.
        $cred = $this->runOf('hasunosora', ['sprint', 'boss']);
        $this->here($cred);
        $state = \tourBuildRoom(['leg' => 1] + $this->tourRun($cred), \tcgLoadCardsData())['state'];
        $this->assertTrue($state['tour']['cpu_holds_lives']);
    }

    public function testTheSlowDecksRevealMoreYellCardsOnTheFirstThreeTurns(): void
    {
        foreach (self::STARTERS as $starter) {
            $more = ['sunshine' => 1, 'nijigasaki_cheer' => 2][$starter] ?? 0;
            $cred = $this->runOf($starter, ['sprint', 'boss']);
            $this->here($cred);
            $state = \tourBuildRoom($this->tourRun($cred), \tcgLoadCardsData())['state'];
            $this->assertSame($more > 0, isset($state['tour']['yell_bonus']), $starter);
            $member = null;
            foreach (array_merge($state['players']['p1']['main_deck'], $state['players']['p1']['hand']) as $card) {
                if (\isMemberCard($card) && intval($card['blade'] ?? 0) > 0) {
                    $member = $card;
                    break;
                }
            }
            $this->assertNotNull($member);
            foreach (['p1', 'p2'] as $pid) {
                $state['players'][$pid]['stage'] = ['left' => null, 'center' => null, 'right' => null];
            }
            $state['turn'] = 1;
            $this->assertSame(0, \computeYellRevealCount($state, 'p1'), 'no Blades, no Yell');
            foreach (['p1', 'p2'] as $pid) {
                $state['players'][$pid]['stage']['center'] = ['active' => true] + $member;
            }
            foreach ([1 => $more, 2 => $more, 3 => $more, 4 => 0, 9 => 0] as $turn => $extra) {
                $state['turn'] = $turn;
                $blades = \computeYellBladeTotal($state, 'p1');
                $this->assertGreaterThan(0, $blades);
                $this->assertSame($blades + $extra, \computeYellRevealCount($state, 'p1'), "$starter turn $turn");
                $this->assertSame(\computeYellBladeTotal($state, 'p2'), \computeYellRevealCount($state, 'p2'), 'never the opponent');
            }
            // The cards really are revealed, and the log says why.
            $state['turn'] = 1;
            [$after, $cards] = \drawYellCardsForPlayer($state, 'p1');
            $this->assertCount(\computeYellBladeTotal($state, 'p1') + $more, $cards);
            $this->assertSame($more > 0, str_contains(json_encode($after['log'] ?? []), 'Deck bonus: Yell reveals ' . $more));
        }
    }

    public function testThePreparedEncoreBoardHasNoYellBonus(): void
    {
        $this->assertNull(\tourStarterYell(['starter' => 'sunshine'], 'encore'));
        $this->assertSame(['n' => 1, 'until' => 3], \tourStarterYell(['starter' => 'sunshine'], 'boss'));
        $this->assertSame(0, \tourYellBonus(['turn' => 1], 'p1'), 'other matches have none');
    }

    public function testEveryCardOfferOfTheNijigasakiDeckHasOneMoreCard(): void
    {
        foreach (['nijigasaki' => 1, 'nijigasaki_cheer' => 0] as $starter => $more) {
            foreach ([0, 1] as $trainee) {
                $cred = $this->runOf($starter, ['sprint', 'sprint', 'boss'], static function (array &$run) use ($trainee): void {
                    $run['meta'] = \tourMetaLevels(['trainee' => $trainee]);
                });
                $run = $this->tourRun($cred);
                foreach ([0, 1] as $i) {
                    $planned = count($run['plan']['layers'][$i][0]['offer']);
                    $this->here($cred);
                    $this->tourPlayStop($cred, true);
                    $draft = \apiTourState($cred)['run']['draft'];
                    $this->assertCount($planned + $more + ($i === 0 ? $trainee : 0), $draft['offer'], "$starter match $i");
                    $this->assertCount(count($draft['offer']), array_unique($draft['offer']));
                    if ($more && $i === 0) {
                        $again = $this->act($cred, 'draft_reroll')['draft'];
                        $this->assertCount(count($draft['offer']), $again['offer'], 'a reroll keeps the size');
                        $draft = $again;
                    }
                    $last = count($draft['offer']) - 1;
                    $ok = \apiTourDraftPick($cred + ['stop' => $i, 'pick' => $last, 'replace_index' => $draft['suggest'][$last]]);
                    $this->assertTrue($ok['success'], json_encode($ok['code'] ?? null));
                    $this->assertContains($draft['offer'][$last], $this->tourRun($cred)['deck']['main']);
                }
            }
        }
    }

    public function testTheFirstShopRerollOfEachMapIsFreeWithTheSuperstarCheerDeck(): void
    {
        $cred = $this->runOf('superstar_cheer', ['shop', 'boss'], static function (array &$run): void {
            $run['meta'] = \tourMetaLevels(['reroll_token' => 1]);
            \tourMetaRunStart($run);
            $run['perks'] = ['second_look'];
        });
        $run = $this->here($cred);
        $have = $run['wallet']['have'];
        $this->assertSame(['left' => 2, 'price' => 0, 'deck' => true], $run['shop']['restock']);
        $run = $this->act($cred, 'shop_restock');
        $this->assertSame([$have, 1], [$run['wallet']['have'], $run['meta']['rerolls']], 'neither Medals nor the token');
        $this->assertTrue($run['shop']['restock']['look'] ?? false, 'Second Look is still there');
        $this->assertSame(1, $run['shop']['restock']['left']);
        $stored = $this->tourRun($cred);
        $this->assertFalse(\tourStarterUnused($stored, 'deck_shop'));
        $stored['leg'] = 1;
        $this->assertTrue(\tourStarterUnused($stored, 'deck_shop'), 'again on the next map');
        // Any other deck pays.
        $cred = $this->runOf('muse', ['shop', 'boss']);
        $this->assertSame(['left' => 2, 'price' => 30], $this->here($cred)['shop']['restock']);
    }

    public function testTheFirstWorkshopChangeOfEachMapIsHalfPriceWithTheMuseDeck(): void
    {
        $cred = $this->runOf('muse', ['workshop', 'boss']);
        $view = $this->here($cred);
        $full = $this->tourRun($cred);
        $full['meta_st']['deck_work'] = 0;
        $row = $view['workshop']['cards'][0];
        $price = $row['mods'][0]['price'];
        $normal = \tourRunWorkshopView($full)['cards'][0]['mods'][0]['price'];
        $this->assertLessThanOrEqual(5, abs($normal / 2 - $price));
        $this->assertLessThan($normal, $price);
        $run = $this->act($cred, 'workshop', ['card' => $row['index'], 'choice' => 0]);
        $this->assertSame($price, $run['wallet']['spent']);
        $stored = $this->tourRun($cred);
        $this->assertSame(0, $stored['meta_st']['deck_work']);
        $this->assertSame(100, \tourStarterWorkPrice($stored, 100));
        $this->assertSame(50, \tourStarterWorkPrice(['leg' => 1] + $stored, 100), 'again on the next map');
        $this->assertSame(0, \tourStarterWorkPrice(['leg' => 1] + $stored, 0));
        $this->assertSame(100, \tourStarterWorkPrice(['starter' => 'liella', 'leg' => 0], 100));
    }

    public function testTheLiellaDeckGetsOneMoreIntermissionReroll(): void
    {
        foreach (self::STARTERS as $starter) {
            foreach ([[[], 1], [['no_reroll'], 0]] as [$spot, $base]) {
                $run = $this->tourRun($this->runOf($starter, ['boss']));
                $run['spotlight'] = $spot;
                $run['mod_rerolls'] = 0;
                \tourRunBackstageOpen($run);
                $this->assertSame($base + ($starter === 'liella' && !$spot ? 1 : 0), $run['mod_rerolls'], $starter);
            }
        }
    }
}
