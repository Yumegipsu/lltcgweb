<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour, review finding S3: an Encore board must need its answer. The player has Energy equal
 * to the solving Member's cost, and Baton Touch discounts often pay for two plays, so two of the
 * "wrong" Members could clear the Live together while the answer stayed in hand. No line, with
 * however many plays, may clear without playing the solving card.
 */
final class TourReviewEncoreAnswerTest extends TestCase
{
    private static array $pool = [];
    private static array $cardsData = [];
    private static array $cardMap = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/deck_validate.php';
        require_once $root . '/src/Game/Tour/TourPlan.php';
        self::$pool = \tourPoolLoad(1);
        self::$cardsData = \tcgLoadCardsData();
        self::$cardMap = \tcgBuildCardMap(self::$cardsData);
    }

    /** @return array<int,array{0:string,1:string,2:array,3:string}> [group, starter key, board, label] */
    private function boards(int $perStarter): array
    {
        $boards = [];
        foreach (self::$pool['groups'] as $group => $data) {
            $boards[] = [(string)$group, (string)$data['starters'][0], $data['encore_fallback'], "fallback $group"];
        }
        foreach (\TOUR_SEED_STARTERS as $s => $key) {
            for ($i = 0; $i < $perStarter; $i++) {
                $code = \tourSeedEncode(1, $key, ($s * 2000003 + $i * 5544331 + 91) % (\TOUR_SEED_N_MAX + 1));
                $group = '';
                foreach (self::$pool['groups'] as $name => $data) {
                    $group = in_array($key, $data['starters'], true) ? (string)$name : $group;
                }
                $boards[] = [$group, $key, \tourEncorePlan($code, self::$pool, $group, self::$cardMap), "encore $code"];
            }
        }
        return $boards;
    }

    public function testNoLineClearsWithoutTheSolvingCard(): void
    {
        $multi = 0;
        $bad = [];
        foreach ($this->boards(15) as [$group, $key, $enc, $label]) {
            $state = \tourEncoreScratchState($enc, self::$cardMap);
            $solver = (string)$enc['solution']['card'];
            $more = \tourEncoreEnumerateMultiLines($state);
            $multi += count($more);
            foreach (array_merge(\tourEncoreEnumerateLines($state), $more) as $line) {
                $o = \tourEncoreLineOutcome($state, $line);
                $this->assertTrue($o['legal'], $label . ' ' . json_encode($line, JSON_UNESCAPED_UNICODE));
                $this->assertTrue($o['deck_ok'], "$label: a line reaches past the stacked cards");
                $this->assertLessThanOrEqual($enc['energy'], $o['cost'], $label);
                if ($o['clears'] && !\tourEncoreLinePlaysCard($line, $solver)) {
                    $bad[$label] = json_encode(\tourEncoreLinePlays($line), JSON_UNESCAPED_UNICODE);
                }
            }
        }
        $this->assertGreaterThan(200, $multi, 'two-play lines exist on these boards');
        $this->assertSame([], $bad, count($bad) . ' boards can be cleared without their answer');
    }

    /** The several-plays predictor against the rules engine itself. */
    public function testSeveralPlaysPredictorAgreesWithTheEngine(): void
    {
        $lines = 0;
        $clears = 0;
        foreach ($this->boards(2) as [$group, $key, $enc, $label]) {
            $base = $this->encoreRoom($enc, $key);
            foreach (\tourEncoreEnumerateMultiLines($base) as $line) {
                $predicted = \tourEncoreLineClears($base, $line);
                $end = $this->playLine($base, $line);
                $won = ($end['status'] ?? '') === 'finished' && ($end['winner'] ?? '') === 'p1';
                $this->assertSame($predicted, $won, $label . ' ' . json_encode($line, JSON_UNESCAPED_UNICODE));
                $lines++;
                $clears += $won ? 1 : 0;
            }
        }
        $this->assertGreaterThan(60, $lines);
        $this->assertGreaterThan(5, $clears, 'some several-play lines (with the answer) do clear');
    }

    private function encoreRoom(array $enc, string $starterKey): array
    {
        $state = \tourEncoreScratchState($enc, self::$cardMap);
        $starter = self::$pool['starters'][$starterKey];
        $filler = \buildDeck(self::$cardsData['cards'], array_slice($starter['main'], 0, 40));
        $state['players']['p1']['main_deck'] = array_merge($state['players']['p1']['main_deck'], $filler);
        $state['players']['p1']['token'] = 'encore-p1';
        $state['players']['p2']['token'] = 'encore-p2';
        $state['players']['p2']['main_deck'] = \buildDeck(self::$cardsData['cards'], $starter['main']);
        $state['players']['p2']['energy_deck'] = \buildDeck(self::$cardsData['cards'], $starter['energy']);
        $state['cpu_solo'] = true;
        $state['cpu_difficulty'] = 'easy';
        unset($state['tour']);
        return $state;
    }

    private function instanceId(array $cards, string $cardNo): string
    {
        foreach ($cards as $card) {
            if (($card['card_no'] ?? '') === $cardNo) {
                return (string)$card['instance_id'];
            }
        }
        $this->fail("card $cardNo not found");
    }

    private function playLine(array $state, array $line): array
    {
        foreach (\tourEncoreLinePlays($line) as $play) {
            $slot = $play['slot'];
            $state = \applyAction($state, 'p1', 'play_member', [
                'card_id' => $this->instanceId($state['players']['p1']['hand'], $play['card']),
                'slot' => $slot,
                'baton_id' => $play['baton'] ? $state['players']['p1']['stage'][$slot]['instance_id'] : null,
            ]);
        }
        $state = \applyAction($state, 'p1', 'end_main', []);
        $this->assertSame('live_set', $state['phase']);
        if (empty($state['live_ready']['p2'])) {
            $state = \applyAction($state, 'p2', 'end_live_set', []);
        }
        $ids = [$this->instanceId($state['players']['p1']['hand'], $line['live'])];
        foreach ($line['extras'] as $no) {
            $ids[] = $this->instanceId($state['players']['p1']['hand'], $no);
        }
        $state = \applyAction($state, 'p1', 'set_live_cards', ['card_ids' => $ids]);
        $state = \applyAction($state, 'p1', 'end_live_set', []);
        for ($i = 0; $i < 40; $i++) {
            $show = $state['live_show'] ?? null;
            if (($state['status'] ?? '') === 'finished' || intval($state['turn']) !== 3
                || !is_array($show) || ($show['stage'] ?? '') === 'done') {
                break;
            }
            $state = \applyAction($state, 'p1', 'live_show_ack', ['stage_seq' => $show['stage_seq']]);
        }
        return $state;
    }
}
