<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour: the Skill Studio stop, and a learned skill as one of a run's card changes.
 */
final class TourGraftsTest extends TestCase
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

    /** A guest run standing on the first node of a map of single-node layers: [credentials, stored run]. */
    private function runOn(array $kinds, ?callable $patch = null): array
    {
        $layers = array_map(static fn(string $kind): array => self::tourLayer([$kind]), $kinds);
        return $this->tourNewOnMap(['seed' => \tourSeedEncode(1, 'muse', 31), 'name' => 'Guest'], $layers, $patch);
    }

    private function act(array $cred, array $body): array
    {
        return \apiTourStopAct($cred + $body + $this->tourActionExtra);
    }

    public function testAStudioShowsThreeSkillsRerollsAndTeachesOne(): void
    {
        [$cred] = $this->runOn(['studio', 'head', 'boss'], static function (array &$run): void {
            $run['wallet']['earned'] = 300;
        });
        $view = \apiTourState($cred)['run'];
        $this->assertSame('studio', $view['stage']);
        $st = $view['studio'];
        $this->assertSame(['stop', 'done', 'left', 'price', 'offer', 'cards'], array_keys($st));
        $this->assertSame([0, false, TOUR_GRAFT_REROLL['max'], TOUR_GRAFT_REROLL['price']], [$st['stop'], $st['done'], $st['left'], $st['price']]);
        $this->assertCount(TOUR_GRAFT_OFFER, $st['offer']);
        $pool = \tourGraftPool();
        foreach ($st['offer'] as $o) {
            $this->assertSame(['id', 'tier', 'src', 'line', 'trigger', 'price'], array_keys($o));
            $g = $pool[$o['id']];
            $this->assertSame([$g['tier'], $g['src'], $g['line'], $g['trigger'], TOUR_GRAFT_PRICES[$g['tier']]], [$o['tier'], $o['src'], $o['line'], $o['trigger'], $o['price']]);
        }
        $this->assertCount(TOUR_GRAFT_OFFER, array_unique(array_column($st['offer'], 'id')), 'three different skills');
        $main = $this->tourRun($cred)['deck']['main'];
        $cardMap = \tourCardMap();
        $this->assertNotEmpty($st['cards']);
        foreach ($st['cards'] as $row) {
            $this->assertSame(['index', 'no'], array_keys($row));
            $this->assertSame($main[$row['index']], $row['no']);
            $this->assertTrue(\tourCardIsMember($cardMap[$row['no']]), 'only Members learn skills');
        }
        $this->assertSame(array_values(array_unique(array_column($st['cards'], 'no'))), array_column($st['cards'], 'no'), 'plain copies share a row');
        // The same run always sees the same skills.
        $this->assertSame(array_column($st['offer'], 'id'), \tourGraftDraw($this->tourRun($cred), 0, 0));

        // Three others cost Medals.
        $rolled = $this->act($cred, ['stop' => 0, 'act' => 'studio_roll']);
        $this->assertTrue($rolled['success']);
        $this->assertSame(300 - TOUR_GRAFT_REROLL['price'], \tourRunWallet($this->tourRun($cred)));
        $this->assertSame(TOUR_GRAFT_REROLL['max'] - 1, $rolled['run']['studio']['left']);
        $this->assertNotSame(array_column($st['offer'], 'id'), array_column($rolled['run']['studio']['offer'], 'id'));
        $offer = $rolled['run']['studio']['offer'];

        // A Live cannot learn one, and the skill has to be one of the three.
        $liveAt = null;
        foreach ($main as $i => $no) {
            if (\tourCardIsLive($cardMap[$no])) {
                $liveAt = $i;
                break;
            }
        }
        $this->assertSame('pick_invalid', $this->act($cred, ['stop' => 0, 'act' => 'studio_take', 'card' => $liveAt, 'choice' => 0])['code']);
        $at = $rolled['run']['studio']['cards'][0]['index'];
        $this->assertSame('pick_invalid', $this->act($cred, ['stop' => 0, 'act' => 'studio_take', 'card' => $at, 'choice' => 7])['code']);

        $before = \tourRunWallet($this->tourRun($cred));
        $took = $this->act($cred, ['stop' => 0, 'act' => 'studio_take', 'card' => $at, 'choice' => 1]);
        $this->assertTrue($took['success']);
        $this->assertSame($before - $offer[1]['price'], \tourRunWallet($this->tourRun($cred)));
        $this->assertSame([[
            'index' => $at, 'no' => $main[$at], 'type' => 'skill', 'value' => 1, 'color' => '',
            'skill' => $offer[1]['id'], 'src' => $offer[1]['src'], 'line' => $offer[1]['line'],
        ]], $took['run']['mods']);
        $this->assertSame([true, 0, [], []], [$took['run']['studio']['done'], $took['run']['studio']['left'], $took['run']['studio']['offer'], $took['run']['studio']['cards']]);
        // One skill a Studio.
        $this->assertSame('item_invalid', $this->act($cred, ['stop' => 0, 'act' => 'studio_take', 'card' => $at + 1, 'choice' => 0])['code']);
        $this->assertSame('item_invalid', $this->act($cred, ['stop' => 0, 'act' => 'studio_roll'])['code']);

        // The Member carries the skill into the next match, on exactly one copy.
        $this->assertTrue(\apiTourShopLeave($cred + ['stop' => 0] + $this->tourActionExtra)['success']);
        $this->tourRoute($cred, 0);
        $start = $this->tourStart($cred);
        $p1 = \loadGame($start['room_id'])['players']['p1'];
        $all = array_merge($p1['main_deck'], $p1['hand'], $p1['success_lives'] ?? [], array_values(array_filter($p1['stage'] ?? [], 'is_array')));
        $with = array_values(array_filter($all, static fn(array $c): bool => !empty($c['tour_grafts'])));
        $this->assertCount(1, $with);
        $this->assertSame($main[$at], $with[0]['card_no']);
        $last = $with[0]['abilities'][count($with[0]['abilities']) - 1];
        $this->assertTrue($last['tour_graft']);
        $this->assertSame([$offer[1]['src'], $offer[1]['line'], $pool[$offer[1]['id']]['ability']['type']], [$last['tour_src'], $last['tour_line'], $last['type']]);
        $this->assertNotSame('', $last['tour_text']);
        $this->assertContains(['type' => 'skill', 'value' => 1, 'color' => '', 'skill' => $offer[1]['id'], 'src' => $offer[1]['src'], 'line' => $offer[1]['line']], $with[0]['tour_mods']);
    }

    public function testAStudioNeedsMedalsAndALeftStudioChangesNothing(): void
    {
        [$cred] = $this->runOn(['studio', 'head', 'boss']);
        $st = \apiTourState($cred)['run']['studio'];
        $this->assertSame(0, \tourRunWallet($this->tourRun($cred)));
        $this->assertSame('medals_short', $this->act($cred, ['stop' => 0, 'act' => 'studio_take', 'card' => $st['cards'][0]['index'], 'choice' => 0])['code']);
        $this->assertSame('medals_short', $this->act($cred, ['stop' => 0, 'act' => 'studio_roll'])['code']);
        $this->assertSame([], $this->tourRun($cred)['mods'] ?? []);
        $this->assertTrue(\apiTourShopLeave($cred + ['stop' => 0] + $this->tourActionExtra)['success']);
        // A late request for the stop the run has left is answered and changes nothing.
        $late = $this->act($cred, ['stop' => 0, 'act' => 'studio_roll']);
        $this->assertTrue($late['success']);
        $this->assertNull($late['run']['studio']);
        $this->assertSame([], $this->tourRun($cred)['mods'] ?? []);
    }

    public function testALearnedSkillSitsBesideTheOtherChangesAndFollowsItsCard(): void
    {
        [$cred, $run] = $this->runOn(['studio', 'head', 'boss']);
        $cardMap = \tourCardMap();
        $members = [];
        foreach ($run['deck']['main'] as $i => $no) {
            if (\tourCardIsMember($cardMap[$no]) && intval($cardMap[$no]['cost'] ?? 0) >= 2) {
                $members[] = $i;
            }
        }
        $at = $members[3];
        $no = $run['deck']['main'][$at];
        $run['mods'] = [['index' => $at, 'no' => $no, 'type' => 'skill', 'value' => 1, 'color' => '', 'skill' => 'burst', 'leg' => 0]];
        $this->assertSame('burst', \tourRunSkillAt($run, $at));
        $this->assertSame([], \tourRunModKindsAt($run, $at));
        // It does not use up one of the card's two changes.
        $colors = \tourRunHeartColors($run);
        $plain = \tourModOptionsAt(['mods' => []] + $run, $at, $colors);
        $this->assertNotEmpty($plain);
        $this->assertSame($plain, \tourModOptionsAt($run, $at, $colors));
        $run['mods'][] = ['index' => $at, 'no' => $no, 'type' => 'blade', 'value' => 1, 'color' => '', 'leg' => 0];
        $run['mods'][] = ['index' => $at, 'no' => $no, 'type' => 'discount', 'value' => 1, 'color' => '', 'leg' => 0];
        $this->assertSame([], \tourModOptionsAt($run, $at, $colors), 'two plain changes are the limit');
        // A card with a skill is not offered a second one; its plain copies still are.
        $view = \tourRunStudioView($run);
        $this->assertNotContains($at, array_column($view['cards'], 'index'));

        // Taking an earlier card out moves the skill up with its card; taking the card out drops it.
        $moved = $run;
        \tourRunRemoveCard($moved, $members[0]);
        $this->assertSame('burst', \tourRunSkillAt($moved, $at - 1));
        $this->assertNull(\tourRunSkillAt($moved, $at));
        $gone = $run;
        \tourRunRemoveCard($gone, $at);
        $this->assertSame([], $gone['mods']);
        // Another card put in its place does not inherit it.
        $swapped = $run;
        $in = $run['plan']['layers'][1][0]['offer'][0] ?? null;
        [$legal] = \tourRunSwapOptions($swapped, [(string)$in]);
        if (in_array($at, $legal[0], true)) {
            \tourRunSwapIn($swapped, 0, (string)$in, $at, $legal[0]);
            $this->assertNull(\tourRunSkillAt($swapped, $at));
        }
        // A skill the pool no longer has is carried without effect.
        $run['mods'] = [['index' => $at, 'no' => $no, 'type' => 'skill', 'value' => 1, 'color' => '', 'skill' => 'retired', 'leg' => 0]];
        $this->assertSame([['index' => $at, 'no' => $no, 'type' => 'skill', 'value' => 1, 'color' => '', 'skill' => 'retired', 'src' => '', 'line' => 0]], \tourRunModsView($run));
    }
}
