<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: idol charms. The table, the account arithmetic (bond, unlock, level), what a charm
 * does to a run and to a match room, and the charms used during a match.
 */
final class TourCharmsTest extends TestCase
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

    /** A guest run on a map of single-node layers carrying charm $id at level $lv: [credentials, stored run]. */
    private function runWith(string $id, int $lv, array $kinds, ?callable $patch = null, string $starter = 'muse'): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        return $this->tourNewOnMap(['seed' => \tourSeedEncode(1, $starter, 21), 'name' => 'Guest'], $layers,
            static function (array &$run) use ($id, $lv, $patch): void {
                $run['charm'] = $id === '' ? null : ['id' => $id, 'lv' => $lv];
                if ($patch !== null) {
                    $patch($run);
                }
            });
    }

    /** Step onto the only node of the next row when the run waits for that. */
    private function step(array $cred): array
    {
        $run = $this->tourRun($cred);
        if ($run['stage'] === 'route') {
            $this->tourRoute($cred, 0);
        }
        return $this->tourRun($cred);
    }

    private function room(array $run): array
    {
        return \tourBuildRoom($run, \tcgLoadCardsData())['state'];
    }

    public function testEveryIdolHasACharmWithThreeLevels(): void
    {
        $this->assertCount(59, TOUR_CHARMS);
        $names = [];
        foreach (\tcgLoadCardsData()['cards'] as $card) {
            foreach (preg_split('/[&＆]/u', (string)($card['name'] ?? '')) ?: [] as $part) {
                $names[\tourCharmNameKey((string)$part)] = true;
            }
        }
        foreach (TOUR_CHARMS as $id => $c) {
            $this->assertArrayHasKey(\tourCharmNameKey($c['jp']), $names, "$id: no card carries the name {$c['jp']}");
            $this->assertSame([$id], \tourCharmIdolsOfName($c['jp']));
            $this->assertGreaterThan(0, $c['need']);
            $this->assertNotEmpty($c['p'], $id);
            foreach ($c['p'] as $key => $row) {
                $this->assertCount(3, $row, "$id.$key");
            }
            if ($c['by'] !== 'stage') {
                $this->assertContains($c['deck'], ["μ's", 'Sunshine', 'Superstar'], $id);
            }
        }
        $this->assertSame(['honoka', 'kotori'], \tourCharmIdolsOfName('高坂 穂乃果＆南 ことり'));
        $this->assertSame([], \tourCharmIdolsOfName('Nobody'));
        $this->assertSame([1, 1, 2, 2, 3], array_map('tourCharmLevelFor', [0, 7, 8, 23, 24]));
    }

    /** Level 2 and level 3 each improve the charm, and the screens can say how. */
    public function testEveryLevelOfEveryCharmAddsSomethingThePlayerIsTold(): void
    {
        $en = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/tour_en.json'), true);
        foreach (TOUR_CHARMS as $id => $c) {
            $desc = (string)$en['charmDesc'][$id];
            foreach ([2, 3] as $lv) {
                $changed = [];
                foreach ($c['p'] as $key => $row) {
                    if ($row[$lv - 1] !== $row[$lv - 2]) {
                        $changed[] = $key;
                    }
                }
                $this->assertNotEmpty($changed, "$id: level $lv changes nothing");
                $line = (string)($en['charmL' . $lv][$id] ?? '');
                // The screens show a raised number as "15 → 20" when the description names it (for level 3
                // also when the level 2 line does).
                $named = $desc . ($lv === 3 ? ' ' . (string)($en['charmL2'][$id] ?? '') : '');
                $shown = array_filter($changed, static fn(string $key): bool => strpos($named, '{' . $key . '}') !== false);
                $this->assertTrue($line !== '' || $shown, "$id: level $lv changes " . implode(', ', $changed) . ' but no text says so');
                // A change the description does not name needs the level's own line.
                if (!$shown) {
                    $this->assertNotSame('', $line, "$id: level $lv");
                }
            }
        }
    }

    public function testBondUnlocksOnceAndWinsLevelOnlyAnOwnedCharm(): void
    {
        [$data, $news] = \tourCharmApply([], 'RUN1', ['bond' => ['kotori' => 5, 'kozue' => 9, 'bogus' => 3], 'charm' => 'kotori', 'wins' => 9]);
        $this->assertSame(['kotori' => 5, 'kozue' => 6], $data['bond']);
        $this->assertSame(['kozue'], $news['unlocked']);
        $this->assertSame([], $news['level'], 'a charm the account does not have gains no wins');
        $this->assertSame([], $data['use']);

        // The same run again changes nothing.
        [$again, $none] = \tourCharmApply($data, 'RUN1', ['bond' => ['kotori' => 50]]);
        $this->assertSame($data, $again);
        $this->assertSame(['bond' => [], 'unlocked' => [], 'level' => []], $none);

        [$data, $news] = \tourCharmApply($data, 'RUN2', ['bond' => ['kotori' => 500], 'charm' => 'kozue', 'wins' => 8]);
        $this->assertSame(12, $data['bond']['kotori'], 'bond stops at what unlocks the charm');
        $this->assertSame(['kotori'], $news['unlocked']);
        $this->assertSame([['id' => 'kozue', 'lv' => 2]], $news['level']);
        [$data, $news] = \tourCharmApply($data, 'RUN3', ['use' => ['kozue' => 16, 'umi' => 5]]);
        $this->assertSame([['id' => 'kozue', 'lv' => 3]], $news['level']);
        $this->assertSame(24, $data['use']['kozue']);

        $view = array_column(\tourCharmAccountView($data), null, 'id');
        $this->assertSame([true, 3, null], [$view['kozue']['unlocked'], $view['kozue']['lv'], $view['kozue']['next']]);
        $this->assertSame([true, 1, 8], [$view['kotori']['unlocked'], $view['kotori']['lv'], $view['kotori']['next']]);
        $this->assertSame([false, 0, 0], [$view['umi']['unlocked'], $view['umi']['lv'], $view['umi']['bond']]);
    }

    public function testWhatARunEarns(): void
    {
        $run = ['uid' => 'u1', 'group' => "μ's", 'bond' => ['kotori' => 3, 'tsubasa' => 9, 'nope' => 1], 'charm' => ['id' => 'umi', 'lv' => 1], 'charm_wins' => ['umi' => 2, 'eli' => 1, 'nope' => 4],
            'results' => [['won' => true, 'kind' => 'sprint'], ['won' => false, 'kind' => 'elite'], ['won' => true, 'kind' => 'elite'],
                ['won' => true, 'kind' => 'boss'], ['won' => true, 'kind' => 'sprint', 'skipped' => true]]];
        $delta = \tourCharmRunDelta($run);
        $this->assertSame(['kotori' => 3, 'tsubasa' => 1, 'anju' => 3, 'erena' => 1], $delta['bond'], 'rival bond comes from feats, never from a Stage');
        $this->assertSame(['umi' => 2, 'eli' => 1], $delta['use'], 'wins go to the charm carried when they were made');

        $run['charm'] = ['id' => 'yuna', 'lv' => 2];
        $this->assertSame(['kotori' => 6, 'tsubasa' => 2, 'anju' => 6, 'erena' => 2], \tourCharmRunDelta($run)['bond']);

        $due = $run;
        \tourCharmMarkDue($due);
        $this->assertSame('pending', $due['charms']);
        foreach ([['uid' => ''], ['from_code' => true]] as $over) {
            $none = $over + $run;
            \tourCharmMarkDue($none);
            $this->assertArrayNotHasKey('charms', $none);
        }
    }

    public function testAGuestCannotTakeACharm(): void
    {
        // Nor change one between maps: Backstage does not offer it to a run that earns nothing.
        [$cred] = $this->runWith('', 1, ['sprint', 'sprint', 'boss']);
        $this->tourPatchRun($cred, static function (array &$run): void {
            $run['later'] = [$run['plan']['layers']];
            \tourRunBackstageOpen($run);
        });
        $this->assertFalse(\tourRunView($this->tourRun($cred))['backstage']['charm_swap']);
        $no = \apiTourModPick($cred + ['leg' => 0, 'card' => -1, 'choice' => 0, 'charm' => 'kotori']);
        $this->assertSame([false, 'charm_invalid'], [$no['success'], $no['code']]);
        $this->tourFreshIp();
        $resp = $this->tourApiNew(['seed' => \tourSeedEncode(1, 'muse', 21), 'name' => 'Guest', 'charm' => 'kotori']);
        $this->assertFalse($resp['success']);
        $this->assertSame('charm_invalid', $resp['code']);
    }

    public function testPayAndStaminaCharmsShapeTheRun(): void
    {
        [, $plain] = $this->runWith('', 1, ['sprint', 'sprint', 'boss']);
        $base = \tourRunView($plain)['stops'][0]['pay']['medals'];
        $this->tourFreshIp();
        [, $kanan] = $this->runWith('kanan', 1, ['sprint', 'sprint', 'boss']);
        $view = \tourRunView($kanan);
        $this->assertSame((int)round($base * 0.75), $view['stops'][0]['pay']['medals']);
        $this->assertSame(['id' => 'kanan', 'lv' => 1], ['id' => $view['charm']['id'], 'lv' => $view['charm']['lv']]);
        $this->tourFreshIp();
        [, $lan] = $this->runWith('lanzhu', 2, ['sprint', 'sprint', 'boss']);
        $v = \tourRunView($lan);
        $this->assertSame($base, $v['stops'][0]['pay']['medals']);
        $this->assertSame(\tourRunMedalsFor($plain, 30, 'boss') * 2, \tourRunMedalsFor($lan, 30, 'boss'));
        $this->assertSame(4, \tourRunItemMax(['charm' => ['id' => 'kanon', 'lv' => 3]]));
        $this->assertSame(3, \tourRunItemMax(['charm' => ['id' => 'kanon', 'lv' => 2]]));
    }

    public function testRoomSetupCharms(): void
    {
        [, $plain] = $this->runWith('', 1, ['sprint', 'sprint', 'boss']);
        $base = $this->room($plain)['players'];
        $count = static fn(array $p): int => count(array_filter($p['stage'], 'is_array'));

        $with = function (string $id, int $lv, ?callable $patch = null): array {
            $this->tourFreshIp();
            [, $run] = $this->runWith($id, $lv, ['sprint', 'sprint', 'boss'], $patch);
            return $this->room($run);
        };

        $s = $with('sumire', 1)['players'];
        $this->assertSame($count($base['p1']) + 1, $count($s['p1']), 'Tiara: one more Member starts on Stage');
        $this->assertSame(count($base['p1']['main_deck']) - 1, count($s['p1']['main_deck']));

        $s = $with('mei', 1)['players'];
        $this->assertSame(count($base['p2']['energy_zone']) - 1, count($s['p2']['energy_zone']), 'Sunglasses: the opponent has one Energy less');

        $s = $with('erena', 1)['players'];
        $this->assertSame($count($base['p2']) - 1, $count($s['p2']), 'Velvet Rope: one Member fewer on the opponent Stage');

        $s = $with('anju', 2)['players'];
        $this->assertSame(count($base['p1']['hand']) + 1, count($s['p1']['hand']), 'Hand Mirror: a copy joins the hand');
        $guest = array_values(array_filter($s['p1']['hand'], static fn(array $c): bool => !empty($c['tour_guest'])));
        $this->assertCount(1, $guest);

        $st = $with('tsubasa', 1);
        $this->assertSame(min(2, count($base['p1']['success_lives']) + 1), count($st['players']['p1']['success_lives']));
        $this->assertSame(min(2, count($base['p2']['success_lives']) + 1), count($st['players']['p2']['success_lives']));
        $one = $st;
        foreach (['p1', 'p2'] as $pid) {
            $one['players'][$pid]['main_deck'] = array_merge($one['players'][$pid]['main_deck'], $one['players'][$pid]['success_lives']);
            $one['players'][$pid]['success_lives'] = [];
        }
        unset($one['tour']['head']);
        $this->tourFreshIp();
        [, $tsu] = $this->runWith('tsubasa', 1, ['sprint', 'sprint', 'boss']);
        $re = \tourCharmRoomSetup($one, $tsu, ['kind' => 'head'], [], 'x');
        $this->assertSame([1, 1], [count($re['players']['p1']['success_lives']), count($re['players']['p2']['success_lives'])], 'Laurel Wreath: one Success Live each from nothing');
        $this->assertSame(count($st['players']['p2']['success_lives']), $st['tour']['head']['p2'], 'the head start is what the room really began with');

        $s = $with('rurino', 3)['players'];
        $this->assertSame(count($base['p1']['energy_zone']) + 3, count($s['p1']['energy_zone']), 'Battery: full charge');
        $s = $with('rurino', 3, static function (array &$run): void { $run['charm_st']['charge'] = 2; })['players'];
        $this->assertSame(count($base['p1']['energy_zone']) + 1, count($s['p1']['energy_zone']));

        $s = $with('honoka', 2)['players'];
        $this->assertSame(count($base['p1']['hand']), count($s['p1']['hand']), 'Steamed Bun does nothing above 1 Stamina');
        $s = $with('honoka', 2, static function (array &$run): void { $run['stamina'] = 1; })['players'];
        $this->assertSame([count($base['p1']['hand']) + 2, count($base['p1']['energy_zone']) + 1], [count($s['p1']['hand']), count($s['p1']['energy_zone'])]);

        $s = $with('shioriko', 3)['players'];
        $this->assertNotEmpty(array_filter($s['p1']['hand'], static fn(array $c): bool => !\isMemberCard($c)), 'Clipboard: a Live in the opening hand');
        $this->assertGreaterThanOrEqual(2, count(array_filter($s['p1']['hand'], static fn(array $c): bool => \isMemberCard($c) && intval($c['cost']) <= 4)));
        $this->assertSame(count($base['p1']['hand']), count($s['p1']['hand']));

        $blades = static function (array $p): int {
            $n = 0;
            foreach (array_merge($p['main_deck'], $p['hand']) as $c) {
                $n += \isMemberCard($c) ? intval($c['blade'] ?? 0) : 0;
            }
            return $n;
        };
        $s = $with('setsuna', 3)['players'];
        $this->assertGreaterThan($blades($base['p1']), $blades($s['p1']), 'Megaphone: more Blades');

        // The cards of both seats are all still there, whatever the charm moved.
        foreach (['dia', 'kasumi', 'leah', 'maki', 'mia', 'keke', 'tsuzuri'] as $id) {
            $s = $with($id, 3)['players'];
            foreach (['p1', 'p2'] as $pid) {
                $all = static fn(array $p): int => count($p['main_deck']) + count($p['hand']) + count(array_filter($p['stage'], 'is_array')) + count($p['success_lives']);
                $this->assertSame($all($base[$pid]), $all($s[$pid]), "$id $pid");
            }
        }
        $s = $with('dia', 1)['players'];
        $top = max(array_map(static fn(array $c): int => \isMemberCard($c) ? intval($c['cost']) : 0, $s['p2']['main_deck']));
        $this->assertSame($top, intval($s['p2']['main_deck'][count($s['p2']['main_deck']) - 1]['cost']), 'Folding Fan: the most expensive Member is at the bottom');
    }

    public function testEveryCharmHasASecondEffectAtTheTopLevelForItsUnitOrGroup(): void
    {
        $this->assertSame([], array_diff(array_keys(TOUR_CHARMS), array_keys(TOUR_CHARM_SUB)));
        $this->assertCount(count(TOUR_CHARMS), TOUR_CHARM_SUB);
        $cards = \tcgLoadCardsData()['cards'];
        foreach (TOUR_CHARM_SUB as $id => $sub) {
            $this->assertArrayHasKey($sub['t'], TOUR_CHARM_SUB_P, $id);
            if (!isset($sub['unit'])) {
                $this->assertSame(TOUR_CHARMS[$id]['deck'], $sub['group'], $id);
                continue;
            }
            // The unit is the one the idol's own cards carry.
            $seen = [];
            foreach ($cards as $card) {
                if (\isMemberCard($card) && \tourCharmIdolsOfName((string)$card['name']) === [$id]) {
                    $unit = \tourUnitKey((string)($card['subunit'] ?? ''));
                    $seen[$unit] = ($seen[$unit] ?? 0) + 1;
                }
            }
            arsort($seen);
            $this->assertSame($sub['unit'], array_key_first($seen), $id);
        }
        $this->assertNull(\tourCharmSub(['charm' => ['id' => 'eli', 'lv' => 2]]));
        $this->assertSame('BiBi', \tourCharmSub(['charm' => ['id' => 'eli', 'lv' => 3]])['unit']);
    }

    public function testSecondEffectsInAMatch(): void
    {
        // A charm whose own effect leaves the room alone, so the room differs by the second one only.
        $of = ['muse' => 'muse', 'aqours' => 'sunshine', 'niji' => 'nijigasaki', 'liella' => 'liella', 'hasu' => 'hasunosora'];
        $rooms = function (string $id, string $starter): array {
            $out = [];
            foreach ([2, 3] as $lv) {
                $this->tourFreshIp();
                [, $run] = $this->runWith($id, $lv, ['sprint', 'sprint', 'boss'], null, $starter);
                $out[] = $this->room($run)['players']['p1'];
            }
            return $out;
        };
        $each = static function (array $p): array {
            return array_values(array_merge($p['main_deck'], $p['hand'], array_values(array_filter($p['stage'], 'is_array'))));
        };
        $changed = 0;
        foreach (['riko', 'kanan', 'chika', 'karin', 'ayumu', 'kanon', 'margarete', 'kinako', 'kaho', 'ceras', 'eli', 'nozomi', 'yoshiko', 'ruby', 'ai', 'sayaka', 'sarah', 'yuna', 'mao'] as $id) {
            $sub = \tourCharmSubOf($id);
            $starter = $of[TOUR_CHARMS[$id]['g']] ?? ['Sunshine' => 'sunshine', 'Superstar' => 'liella'][$sub['group']];
            [$two, $three] = $rooms($id, $starter);
            // Card copies get new ids in every room, so the two rooms are compared as a whole.
            $sum = static fn(array $p, string $key): int => array_sum(array_map(static fn(array $c): int => \isMemberCard($c) ? intval($c[$key] ?? 0) : 0, $each($p)));
            $fits = count(array_filter($each($two), static fn(array $c): bool => \tourCharmSubFits($c, $sub)));
            $changed += $fits;
            $blade = strncmp($sub['t'], 'blade', 5) === 0;
            $this->assertSame(count($each($two)), count($each($three)));
            $this->assertSame($sum($two, 'blade') + ($blade ? $fits : 0), $sum($three, 'blade'), "$id blade");
            $this->assertSame($sum($two, 'cost') - ($blade ? 0 : $fits), $sum($three, 'cost'), "$id cost");
        }
        $this->assertGreaterThan(20, $changed);

        foreach (['hanayo' => 'muse', 'hanamaru' => 'sunshine', 'rina' => 'nijigasaki', 'tomari' => 'liella'] as $id => $starter) {
            [$two, $three] = $rooms($id, $starter);
            $sub = \tourCharmSubOf($id);
            $fits = static fn(array $c): bool => \tourCharmSubFits($c, $sub);
            $this->assertGreaterThanOrEqual(2, count(array_filter($three['hand'], $fits)), $id);
            $this->assertSame(count($two['hand']), count($three['hand']), $id);
            $this->assertSame(count($two['main_deck']), count($three['main_deck']), $id);
            $lives = static fn(array $p): int => count(array_filter($p['hand'], static fn(array $c): bool => !\isMemberCard($c)));
            $this->assertSame($lives($two), $lives($three), "$id: a Live is never traded away");
        }

        foreach (['kotori' => 'muse', 'you' => 'sunshine', 'izumi' => 'hasunosora'] as $id => $starter) {
            [$two, $three] = $rooms($id, $starter);
            $sub = \tourCharmSubOf($id);
            $have = count(array_filter($three['hand'], static fn(array $c): bool => \tourCharmSubFits($c, $sub)));
            $this->assertSame(count($two['energy_zone']) + ($have >= 2 ? 1 : 0), count($three['energy_zone']), $id);
        }
        // Both sides of that rule, on a hand made for it.
        $sub = \tourCharmSubOf('kotori');
        $member = ['card_type' => 'メンバー', 'card_type_en' => 'Member', 'subunit' => 'Printemps', 'cost' => 4];
        foreach ([1 => 0, 2 => 1] as $n => $want) {
            $p = ['hand' => array_fill(0, $n, $member), 'main_deck' => [], 'stage' => []];
            $got = 0;
            \tourCharmSubSetup($p, $sub, static function (array &$p, int $k) use (&$got): void { $got += $k; });
            $this->assertSame($want, $got);
        }
    }

    public function testSecondEffectPaysMedalsForAWinWithTheUnit(): void
    {
        $pay = static function (int $lv, array $bond): int {
            $charm = ['medals' => 0, 'stamina' => 0, 'notes' => []];
            return \tourCharmWinMedals(['charm' => ['id' => 'megumi', 'lv' => $lv]], [], ['turns' => 5], ['bond' => $bond], $charm);
        };
        $this->assertSame(8, $pay(3, ['hime' => 2, 'rurino' => 1]));
        $this->assertSame(0, $pay(3, ['kaho' => 2]));
        $this->assertSame(0, $pay(2, ['hime' => 2]));
    }

    public function testFurtherCardsInAShopCostLess(): void
    {
        $this->assertSame(45, \tourCharmShopCardPrice([], 45, []));
        $this->assertSame(45, \tourCharmShopCardPrice([], 45, ['perk0' => true]));
        $this->assertSame(30, \tourCharmShopCardPrice([], 45, ['card1' => true]));
        $chisato = ['charm' => ['id' => 'chisato', 'lv' => 3]];
        $this->assertSame(0, \tourCharmShopCardPrice($chisato, 55, []));
        $this->assertSame(40, \tourCharmShopCardPrice($chisato, 55, ['card0' => true]));
    }

    public function testCharmsUsedDuringAMatch(): void
    {
        [$cred] = $this->runWith('umi', 2, ['sprint', 'sprint', 'boss']);
        $start = $this->tourStart($cred);
        $this->tourDrive($start, 'main_first');
        $state = \loadGame($start['room_id']);
        $this->assertSame(['id' => 'umi', 'lv' => 2, 'active' => 'slot_opp', 'left' => 2, 'used' => 0, 'swaps' => []], $state['tour']['charm']);
        // Make it the player's Main Phase whatever the first-player draw was.
        $state['active_player'] = 'p1';
        $state['phase'] = $state['first_player'] === 'p1' ? 'main_first' : 'main_second';
        unset($state['pending_prompt']);
        $slot = null;
        foreach ($state['players']['p2']['stage'] as $s => $card) {
            $slot = is_array($card) ? $s : $slot;
        }
        $this->assertNotNull($slot, 'the opponent starts with a Member on Stage');
        $hand = count($state['players']['p2']['hand']);
        $after = \applyActionCore($state, 'p1', 'tour_charm', ['slot' => $slot]);
        $this->assertNull($after['players']['p2']['stage'][$slot]);
        $this->assertCount($hand + 1, $after['players']['p2']['hand']);
        $this->assertSame([1, 1], [$after['tour']['charm']['left'], $after['tour']['charm']['used']]);
        $this->assertSame(intval($state['seq']) + 1, intval($after['seq']), 'the change reaches the screens');

        foreach ([['p2', ['slot' => $slot]], ['p1', ['slot' => 'nowhere']], ['p1', ['slot' => $slot]]] as [$pid, $data]) {
            try {
                \applyActionCore($pid === 'p1' ? $after : $state, $pid, 'tour_charm', $data);
                $this->fail('the charm should not be usable here');
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $live = $state;
        $live['phase'] = 'live_set';
        $this->expectException(\Exception::class);
        \applyActionCore($live, 'p1', 'tour_charm', ['slot' => $slot]);
    }

    public function testTarotEnergyAndStageMask(): void
    {
        [$cred] = $this->runWith('nozomi', 2, ['sprint', 'sprint', 'boss']);
        $start = $this->tourStart($cred);
        $this->tourDrive($start, 'main_first');
        $state = \loadGame($start['room_id']);
        $state['active_player'] = 'p1';
        $state['phase'] = $state['first_player'] === 'p1' ? 'main_first' : 'main_second';
        unset($state['pending_prompt']);
        $hand = count($state['players']['p1']['hand']);
        $deck = count($state['players']['p1']['main_deck']);
        $after = \applyActionCore($state, 'p1', 'tour_charm', []);
        $this->assertCount($hand + 1, $after['players']['p1']['hand']);
        $this->assertCount($deck - 1, $after['players']['p1']['main_deck']);
        $this->assertSame(0, $after['tour']['charm']['left']);

        // Ice Skate readies used Energy.
        $sk = $state;
        $sk['tour']['charm'] = ['id' => 'sayaka', 'lv' => 1, 'active' => 'none', 'left' => 1, 'used' => 0, 'swaps' => []];
        foreach ($sk['players']['p1']['energy_zone'] as $i => $e) {
            $sk['players']['p1']['energy_zone'][$i]['active'] = false;
        }
        $after = \applyActionCore($sk, 'p1', 'tour_charm', []);
        $this->assertSame(2, count(array_filter($after['players']['p1']['energy_zone'], static fn(array $e): bool => !empty($e['active']))));

        // Stage Mask trades the two Members of one position, and the run keeps the card taken.
        $mk = $state;
        $mk['tour']['charm'] = ['id' => 'shizuku', 'lv' => 2, 'active' => 'slot_both', 'left' => 1, 'used' => 0, 'swaps' => []];
        $slot = null;
        foreach ($mk['players']['p2']['stage'] as $s => $card) {
            $slot = is_array($card) ? $s : $slot;
        }
        $mine = null;
        foreach ($mk['players']['p1']['hand'] as $i => $card) {
            if (\isMemberCard($card)) {
                $mine = $card;
                array_splice($mk['players']['p1']['hand'], $i, 1);
                break;
            }
        }
        $mine['active'] = true;
        $mk['players']['p1']['stage'][$slot] = $mine;
        $theirs = $mk['players']['p2']['stage'][$slot];
        $after = \applyActionCore($mk, 'p1', 'tour_charm', ['slot' => $slot]);
        $this->assertSame($theirs['instance_id'], $after['players']['p1']['stage'][$slot]['instance_id']);
        $this->assertSame($mine['instance_id'], $after['players']['p2']['stage'][$slot]['instance_id']);
        $this->assertSame(intval($theirs['blade'] ?? 0) + 1, intval($after['players']['p1']['stage'][$slot]['blade']));
        $this->assertSame([['give' => $mine['card_no'], 'take' => $theirs['card_no']]], $after['tour']['charm']['swaps']);

        $run = $this->tourRun($cred);
        $run['charm'] = ['id' => 'shizuku', 'lv' => 2];
        $size = count($run['deck']['main']);
        $had = count(array_keys($run['deck']['main'], $mine['card_no'], true));
        \tourCharmTakeStats($run, \tourCharmRoomStats($after), 'sprint', 0);
        $this->assertCount($size, $run['deck']['main']);
        $this->assertCount($had - 1, array_keys($run['deck']['main'], $mine['card_no'], true));
        $this->assertContains($theirs['card_no'], $run['deck']['main']);
        $this->assertSame(1, \tourCharmUses($run)[0] - \tourCharmUses($run)[1], 'the use is spent for this map');
        $this->assertSame('blade', $run['charm_mods'][0]['type']);
    }

    public function testWinningALiveRecordsWhoStoodOnStage(): void
    {
        [$cred] = $this->runWith('nico', 1, ['sprint', 'sprint', 'boss']);
        $start = $this->tourStart($cred);
        $this->tourFinish($start, 'p1');
        $room = \loadGame($start['room_id']);
        $this->assertNotEmpty($room['tour']['bond']);
        $this->assertSame(3, array_sum($room['tour']['bond']), 'one for each Member on Stage when the Live was won');
        $stats = \tourCharmRoomStats($room);
        $this->assertSame(1, $stats['p1_lives']);
        $this->assertSame(0, $stats['p2_lives']);
        $this->assertNotEmpty($stats['bond']);
        // A guest run earns no bond, but the result card still names what the charm did.
        $run = $this->tourRun($cred);
        $this->assertSame([], $run['bond']);
        $this->assertSame('', $run['charms']);
        $this->assertSame((int)round(30 * 0.7) + min(16, $stats['surplus'] * 2), $run['last_result']['medals_delta']);
    }

    public function testPillowSkipsAMatch(): void
    {
        [$cred] = $this->runWith('kanata', 2, ['sprint', 'sprint', 'boss']);
        $view = \tourRunView($this->tourRun($cred));
        $this->assertSame(['skip' => true], $view['charm_can']);
        $resp = \apiTourStopAct($cred + ['stop' => 0, 'act' => 'charm_skip']);
        $this->assertTrue($resp['success'], json_encode($resp));
        $run = $resp['run'];
        $this->assertSame([1, 'route'], [$run['stop'], $run['stage']], 'no card is offered at level 2');
        $this->assertSame([true, true, 15, 0], [$run['last_result']['won'], $run['last_result']['skipped'], $run['last_result']['medals_delta'], $run['last_result']['coins_delta']]);
        $this->assertSame(['skip' => false], \tourRunView($this->step($cred))['charm_can'], 'once per map');
        $again = \apiTourStopAct($cred + ['stop' => 1, 'act' => 'charm_skip']);
        $this->assertFalse($again['success']);
        $this->assertSame([], \tourCharmRunDelta($this->tourRun($cred))['use'], 'a match slept through is no win for the charm');
    }

    public function testFlagRetriesAndFeatherCurses(): void
    {
        [$cred] = $this->runWith('kosuzu', 1, ['sprint', 'sprint', 'boss']);
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame([0, 1, 'ready', 2], [$run['stop'], $run['attempt'], $run['stage'], $run['stamina']]);
        $this->assertSame(['price' => 0, 'paid' => false], \tourRunView($run)['retry']);
        $this->assertContains('retry', $run['last_result']['charm']['notes']);
        // Passing the second try up is free.
        $resp = \apiTourForfeitStop($cred + ['stop' => 0, 'attempt' => 1]);
        $this->assertTrue($resp['success']);
        $this->assertSame([1, 2], [$resp['run']['stop'], $resp['run']['stamina']]);
        $this->assertCount(1, $this->tourRun($cred)['results']);
        $this->step($cred);
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame([1, 1, 'ready', 0], [$run['stop'], $run['stamina'], $run['stage'], \tourRunView($run)['retry']['price']], 'free as often as Stamina allows');
        $this->tourPlayStop($cred, true);
        $this->assertSame(['draft', 0], [$this->tourRun($cred)['stage'], $this->tourRun($cred)['wallet']['spent']]);

        // From level 2 a match played again starts with more cards in hand.
        foreach ([1 => 0, 2 => 1, 3 => 2] as $lv => $more) {
            $this->tourFreshIp();
            [$c] = $this->runWith('kosuzu', $lv, ['sprint', 'sprint', 'boss']);
            $doc = $this->tourRun($c);
            $plain = count($this->room($doc)['players']['p1']['hand']);
            $doc['retry'] = ['stop' => 0, 'leg' => 0, 'paid' => true];
            $this->assertCount($plain + $more, $this->room($doc)['players']['p1']['hand'], "level $lv");
        }

        $this->tourFreshIp();
        [$c2, $run] = $this->tourNew(['seed' => \tourSeedEncode(1, 'muse', 22), 'name' => 'Guest']);
        $this->assertSame([], $run['run']['curses']);
        $doc = $this->tourRun($c2);
        $doc['charm'] = ['id' => 'yoshiko', 'lv' => 1];
        \tourCharmMapStart($doc, true);
        $this->assertCount(1, $doc['curses']);
        $this->assertSame($doc['curses'][0]['id'], $doc['charm_pop']['curse']);
    }

    public function testSecondPickSailorCapAndCompass(): void
    {
        [$cred] = $this->runWith('ceras', 1, ['sprint', 'sprint', 'boss']);
        $this->tourPlayStop($cred, true);
        $run = $this->tourRun($cred);
        $draft = \tourRunDraftView($run);
        $this->assertCount(3, $draft['offer']);
        $this->assertArrayNotHasKey('second', $draft);
        $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => 0, 'replace_index' => $draft['suggest'][0]]);
        $this->assertTrue($resp['success'], json_encode($resp));
        $this->assertSame('draft', $resp['run']['stage']);
        $this->assertCount(2, $resp['run']['draft']['offer']);
        $this->assertTrue($resp['run']['draft']['second']);
        $this->assertNotContains($draft['offer'][0], $resp['run']['draft']['offer']);
        $resp = \apiTourDraftPick($cred + ['stop' => 0, 'pick' => -1]);
        $this->assertSame([1, 'route'], [$resp['run']['stop'], $resp['run']['stage']]);
        $this->assertSame(1, $resp['run']['charm']['uses']['left'], 'keeping the deck spends no use');

        // Tangerine: one more card to choose from.
        $this->tourFreshIp();
        [$cred] = $this->runWith('chika', 1, ['sprint', 'sprint', 'boss']);
        $this->tourPlayStop($cred, true);
        $this->assertCount(4, \tourRunDraftView($this->tourRun($cred))['offer']);

        // Sailor Cap and Compass on a map with a choice.
        $layers = [self::tourLayer(['sprint']), self::tourLayer(['rest', 'shop', 'sprint']), self::tourLayer(['sprint', 'sprint', 'sprint']), self::tourLayer(['sprint']), self::tourLayer(['boss'])];
        $this->tourFreshIp();
        [$cred, $run] = $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 23), 'name' => 'Guest'], $layers, static function (array &$run): void {
            $run['charm'] = ['id' => 'karin', 'lv' => 1];
        });
        $map = \tourRunView($run)['map']['layers'];
        $this->assertNotSame('hidden', $map[1][0]['kind']);
        $this->assertSame(['hidden', 'hidden', 'boss'], [$map[2][0]['kind'], $map[3][0]['kind'], $map[4][0]['kind']], 'only the next row and the headliner show');
    }

    public function testLossCharms(): void
    {
        // Game Console: the Tour goes on once.
        [$cred] = $this->runWith('ren', 2, ['sprint', 'sprint', 'sprint', 'boss'], static function (array &$run): void { $run['stamina'] = 1; });
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertSame(['active', 1], [$run['status'], $run['stamina']]);
        $this->assertContains('revive', $run['last_result']['charm']['notes']);
        $this->assertSame(20, $run['last_result']['medals_delta']);
        $this->step($cred);
        $this->tourPlayStop($cred, false);
        $this->assertSame('failed', $this->tourRun($cred)['status']);

        // Milk Bottle: a loss makes a Member stronger for the rest of the Tour.
        $this->tourFreshIp();
        [$cred] = $this->runWith('kinako', 2, ['sprint', 'sprint', 'boss']);
        $this->tourPlayStop($cred, false);
        $run = $this->tourRun($cred);
        $this->assertCount(2, $run['charm_mods']);
        $this->assertSame(['blade', true], [$run['charm_mods'][0]['type'], $run['charm_mods'][0]['charm']]);
        $this->assertCount(2, array_filter(\tourRunView($run)['mods'], static fn(array $m): bool => !empty($m['charm'])));
    }
}
