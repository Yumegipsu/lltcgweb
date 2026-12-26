<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Every skill of the Live Tour graft pool, grafted onto a Member that has no skills of its own and
 * comes from another card than the skill's, then used in a real room: an On Enter skill by playing
 * the Member, the others by running a Live with the Member on Stage. Each is compared with the same
 * board without the graft, so a skill that stopped doing anything fails here.
 */
final class TourGraftPoolTest extends TestCase
{
    use TourTestKit;

    /** What each skill must change against the same board without it. */
    private const EXPECT = [
        'quick_draw' => ['hand' => 1],
        'tidy_hand' => ['wr' => 1, 'prompts' => ['effect_discard_hand']],
        'warm_up' => ['blade' => 1],
        'extra_push' => ['blade' => 1, 'wr' => 1, 'prompts' => ['optional_live_start']],
        'afterglow' => ['hand' => 1],
        'left_wing' => ['blade' => 2, 'wr' => 2],
        'right_wing' => ['blade' => 2, 'wr' => 2],
        'peek' => ['prompts' => ['look_top_optional_wr']],
        'fresh_hand' => ['hand' => 1, 'wr' => 1, 'prompts' => ['effect_discard_hand']],
        'recharge' => ['active' => 2, 'energy_log' => 1],
        'spark' => ['blade' => 2],
        'big_push' => ['blade' => 2, 'wr' => 2, 'prompts' => ['optional_live_start']],
        'center_stage' => ['blade' => 2, 'wr' => 2],
        'hush' => ['opp_wait' => 1, 'prompts' => ['wait_opponent_stage_pick']],
        'encore_draw' => ['hand' => 1, 'wr' => 1, 'prompts' => ['effect_discard_hand']],
        'new_energy' => ['energy' => 1],
        'double_draw' => ['hand' => 2],
        'burst' => ['blade' => 3],
        'star_center' => ['blade' => 5, 'wr' => 5],
        'crowd_favorite' => ['score' => 1],
        'upstage' => ['opp_wait' => 1, 'prompts' => ['wait_opponent_stage_pick']],
        'scout' => ['hand' => 2, 'wr' => 4, 'prompts' => ['pick_looked_deck_hand']],
        'full_charge' => ['energy_log' => 1],
    ];

    /** Prompt types answered in the scenario being run. */
    private array $prompts = [];

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
    }

    private function one(string $no, string $id): array
    {
        $built = \buildDeck(\tcgLoadCardsData()['cards'], [$no]);
        $this->assertCount(1, $built, "card $no");
        $built[0]['instance_id'] = $id;
        return $built[0];
    }

    private function baseState(): array
    {
        static $made = null;
        return $made ??= $this->makeBaseState();
    }

    private function makeBaseState(): array
    {
        $created = \createRoom(['name' => 'P1', 'deck' => 'muse']);
        \joinRoom(['room_id' => $created['room_id'], 'name' => 'P2', 'deck' => 'cpu', 'cpu_difficulty' => 'easy', 'first_player' => 'p1']);
        $s = \loadGame($created['room_id']);
        $s = \applyAction($s, 'p1', 'mulligan', ['card_ids' => []]);
        $s = \applyAction($s, 'p2', 'mulligan', ['card_ids' => []]);
        $this->assertSame('main_first', $s['phase']);
        $fb = \tourPoolLoad(1);
        $fb = $fb['groups'][array_key_first($fb['groups'])]['encore_fallback'];
        $p = $s['players']['p1'];
        $p['stage'] = ['left' => null, 'center' => null, 'right' => null];
        $p['energy_zone'] = [];
        for ($i = 0; $i < 9; $i++) {
            $p['energy_zone'][] = ['instance_id' => 'en' . $i, 'active' => $i < 7, 'card_type' => 'エネルギー'];
        }
        $top = [];
        foreach ($fb['yell_stack'] as $i => $no) {
            $top[] = $this->one($no, 'top' . $i);
        }
        $p['main_deck'] = array_merge($top, $p['main_deck']);
        $s['players']['p1'] = $p;
        $opp = $this->one($fb['stage']['left'], 'opp');
        $opp['active'] = true;
        $opp['cost'] = 2;
        $s['players']['p2']['stage']['center'] = $opp;
        $s['_fb'] = $fb;
        return $s;
    }

    private function answer(array $s): array
    {
        $prompt = $s['pending_prompt'];
        $pid = (string)($prompt['responder'] ?? $prompt['owner'] ?? 'p1');
        $type = (string)($prompt['type'] ?? '');
        $hand = array_column($s['players'][$pid]['hand'] ?? [], 'instance_id');
        $this->prompts[] = $type;
        switch ($type) {
            case 'effect_discard_hand':
                return \applyAction($s, $pid, 'resolve_prompt', ['discard_ids' => array_slice($hand, 0, intval($prompt['count'] ?? 1))]);
            case 'wait_opponent_stage_pick':
                return \applyAction($s, $pid, 'resolve_prompt', ['member_ids' => [$prompt['candidates'][0]['instance_id']]]);
            case 'pick_looked_deck_hand':
                return \applyAction($s, $pid, 'resolve_prompt', ['card_ids' => array_slice($prompt['eligible_ids'], 0, intval($prompt['pick_count']))]);
            case 'look_top_optional_wr':
                return \applyAction($s, $pid, 'resolve_prompt', ['choice' => 'no']);
            case 'optional_live_start':
            case 'optional_ability':
                return \applyAction($s, $pid, 'resolve_prompt', ['choice' => 'yes', 'pay' => true]);
            default:
                $this->fail('unexpected prompt ' . $type . ' ' . json_encode($prompt, JSON_UNESCAPED_UNICODE));
        }
    }

    private function metrics(array $s, string $hostId): array
    {
        $p = $s['players']['p1'];
        $blade = 0;
        foreach ($p['stage'] as $slot => $m) {
            if (is_array($m) && ($m['instance_id'] ?? '') === $hostId) {
                $blade = \getMemberBlade($m, $s, 'p1', (string)$slot);
            }
        }
        $oppWait = 0;
        foreach ($s['players']['p2']['stage'] as $m) {
            $oppWait += (is_array($m) && empty($m['active'])) ? 1 : 0;
        }
        return [
            'hand' => count($p['hand']),
            'active' => count(array_filter($p['energy_zone'], static fn($e) => !empty($e['active']))),
            'energy' => count($p['energy_zone']),
            'wr' => count($p['waiting_room']),
            'blade' => $blade,
            'score' => \getLiveTotalScore($s, 'p1'),
            'opp_wait' => $oppWait,
            // Energy made active again shows only in the log once the turn has moved on.
            'energy_log' => count(array_filter($s['log'] ?? [], static fn($e): bool => str_contains(is_array($e) ? (string)($e['msg'] ?? '') : (string)$e, 'activated 2 Energy'))),
        ];
    }

    private function runSkill(?string $skill, string $trigger, string $slot): array
    {
        $s = $this->baseState();
        $fb = $s['_fb'];
        unset($s['_fb']);
        $nos = ['left' => $fb['stage']['left'], 'right' => $fb['stage']['right'], 'center' => $fb['solution']['card']];
        $host = $this->one($nos[$slot], 'host');
        $this->assertEmpty($host['abilities'] ?? [], 'the host has no skill of its own');
        if ($skill !== null) {
            \tourApplyCardMod($host, ['type' => 'skill', 'skill' => $skill]);
            $this->assertCount(1, $host['abilities'], "$skill is on the card");
        }
        $max = ['blade' => 0, 'score' => 0, 'active' => 0];
        $sample = function (array $s) use (&$max): void {
            $m = $this->metrics($s, 'host');
            $max['blade'] = max($max['blade'], $m['blade']);
            $max['score'] = max($max['score'], $m['score']);
            $max['active'] = max($max['active'], $m['active']);
        };
        if ($trigger === 'on_enter') {
            $s['players']['p1']['hand'][] = $host;
            $s = \applyAction($s, 'p1', 'play_member', ['card_id' => 'host', 'slot' => 'center']);
            for ($i = 0; $i < 6 && !empty($s['pending_prompt']); $i++) {
                $s = $this->answer($s);
            }
            $this->assertEmpty($s['pending_prompt'] ?? null);
            return $this->metrics($s, 'host');
        }
        foreach ($nos as $sl => $no) {
            $card = $sl === $slot ? $host : $this->one($no, 'st_' . $sl);
            $card['active'] = true;
            $s['players']['p1']['stage'][$sl] = $card;
        }
        $s['players']['p1']['hand'][] = $this->one($fb['live'], 'thelive');
        $wins = count($s['players']['p1']['success_lives']);
        $set = false;
        for ($i = 0; $i < 80; $i++) {
            $sample($s);
            if (($s['status'] ?? '') === 'finished' || count($s['players']['p1']['success_lives']) > $wins) {
                break;
            }
            $phase = (string)($s['phase'] ?? '');
            if (!empty($s['pending_prompt'])) {
                $s = $this->answer($s);
            } elseif ($phase === 'main_first' || $phase === 'main_second') {
                $s = \applyAction($s, (string)$s['active_player'], 'end_main', []);
            } elseif ($phase === 'live_set') {
                $pid = \currentLiveSetPlayer($s);
                if ($pid === 'p1' && !$set) {
                    $s = \applyAction($s, 'p1', 'set_live_cards', ['card_ids' => ['thelive']]);
                    $set = true;
                }
                $s = \applyAction($s, (string)$pid, 'end_live_set', []);
            } elseif (is_array($s['live_show'] ?? null)) {
                $seq = $s['live_show']['stage_seq'];
                $s = \applyAction($s, 'p2', 'live_show_ack', ['stage_seq' => $seq]);
                $s = \applyAction($s, 'p1', 'live_show_ack', ['stage_seq' => $seq]);
            } else {
                $this->fail('stuck in phase ' . $phase);
            }
        }
        $this->assertGreaterThan($wins, count($s['players']['p1']['success_lives']), 'the Live cleared');
        return $max + $this->metrics($s, 'host');
    }

    public function testEverySkillOfThePoolWorksOnAnotherCard(): void
    {
        $pool = \tourGraftPool();
        $raw = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/tour_grafts_v1.json'), true);
        $this->assertCount(count($raw['skills']), $pool, 'every pool entry still matches its card');
        $this->assertSame(array_keys(self::EXPECT), array_keys($pool), 'every skill of the pool has an expectation here');
        $plain = [];
        foreach ($pool as $id => $g) {
            $id = (string)$id;
            $kind = $g['trigger'] === 'on_enter' ? 'on_enter' : 'live';
            $slot = $id === 'left_wing' ? 'left' : ($id === 'right_wing' ? 'right' : 'center');
            $this->prompts = [];
            $plain[$kind . $slot] ??= $this->runSkill(null, $kind, $slot);
            $this->assertSame([], $this->prompts, 'the board without a graft asks nothing');
            $got = $this->runSkill($id, $kind, $slot);
            $diff = [];
            foreach ($got as $k => $v) {
                if ($v !== $plain[$kind . $slot][$k]) {
                    $diff[$k] = $v - $plain[$kind . $slot][$k];
                }
            }
            if ($this->prompts) {
                $diff['prompts'] = $this->prompts;
            }
            $this->assertEquals(self::EXPECT[$id], $diff, "what $id changes");
        }
    }

    public function testAGraftedSkillStaysThroughTheCatalogSyncAndNamesItsTextInPrompts(): void
    {
        $host = $this->one(\tourPoolLoad(1)['groups'][array_key_first(\tourPoolLoad(1)['groups'])]['encore_fallback']['solution']['card'], 'host');
        \tourApplyCardMod($host, ['type' => 'skill', 'skill' => 'tidy_hand']);
        \tourApplyCardMod($host, ['type' => 'skill', 'skill' => 'burst']);
        $this->assertCount(1, $host['abilities'], 'a card takes one skill');
        $this->assertSame([['type' => 'skill', 'value' => 1, 'color' => '', 'skill' => 'tidy_hand', 'src' => 'PL!HS-bp1-010-N', 'line' => 0]], $host['tour_mods']);
        for ($i = 0; $i < 2; $i++) {
            \mergeCardCatalogFields($host);
            $this->assertCount(1, $host['abilities']);
        }
        $ab = $host['abilities'][0];
        $this->assertTrue($ab['tour_graft']);
        $this->assertSame('draw_and_discard', $ab['type']);
        $this->assertSame('[On Enter] Draw 1 card and put 1 card from your hand into the Waiting Room.', $ab['tour_text']);
        $this->assertSame($ab['tour_text'], \abilityEffectTextFromSource($host, $ab, 0));

        // On a card with a skill of its own the graft comes after it, and both survive the sync.
        $own = $this->one('PL!HS-bp5-011-N', 'own');
        \tourApplyCardMod($own, ['type' => 'skill', 'skill' => 'burst']);
        \mergeCardCatalogFields($own);
        $this->assertSame(['draw_cards', 'blade_bonus'], array_column($own['abilities'], 'type'));
        $this->assertArrayNotHasKey('tour_graft', $own['abilities'][0]);

        // An unknown skill, and a skill on a Live, change nothing.
        $live = $this->one(\tourPoolLoad(1)['groups'][array_key_first(\tourPoolLoad(1)['groups'])]['encore_fallback']['live'], 'live');
        $before = $live;
        \tourApplyCardMod($live, ['type' => 'skill', 'skill' => 'burst']);
        $this->assertSame($before, $live);
        $plain = $this->one('PL!HS-bp5-011-N', 'plain');
        $before = $plain;
        \tourApplyCardMod($plain, ['type' => 'skill', 'skill' => 'nope']);
        $this->assertSame($before, $plain);
    }
}
