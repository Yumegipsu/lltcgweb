<?php

declare(strict_types=1);

require_once __DIR__ . '/TourTestKit.php';

use PHPUnit\Framework\TestCase;

/**
 * Issue #413: a Live with the Live Tour "+1 score" change scored its printed value again after it
 * had been in the Waiting Room (or after Live scores were refreshed), while its badge still showed.
 */
final class TourLiveScoreModTest extends TestCase
{
    private const LIVE = 'PL!-sd1-020-SD'; // printed score 2

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/effects.php';
        require_once dirname(__DIR__, 2) . '/src/Game/Tour/TourMatchSetup.php';
    }

    /** @return array<string, mixed> */
    private function live(int $mods): array
    {
        $card = tcgCatalogCardByNo(self::LIVE);
        $this->assertSame(2, intval($card['score']));
        $card['instance_id'] = 'live_1';
        for ($i = 0; $i < $mods; $i++) {
            tourApplyCardMod($card, ['type' => 'score', 'value' => 1, 'color' => '']);
        }
        return $card;
    }

    public function testScoreChangeSurvivesTheWaitingRoom(): void
    {
        $card = $this->live(1);
        $this->assertSame(3, liveCardScoreForJudge($card));
        $card['score'] += 2; // a one-round bonus on top
        $card['live_score_bonus'] = 1;
        for ($trip = 1; $trip <= 3; $trip++) {
            $card = liveCardRestorePrintedScore($card);
            $this->assertSame(3, liveCardScoreForJudge($card), "trip $trip");
            $this->assertSame(3, liveCardCharacteristicScore($card), "trip $trip");
        }
    }

    public function testTwoScoreChangesBothCount(): void
    {
        $this->assertSame(4, liveCardScoreForJudge(liveCardRestorePrintedScore($this->live(2))));
    }

    public function testACardThatAlreadyLostItsChangeGetsItBack(): void
    {
        $card = $this->live(1);
        $card['score'] = 2;
        $card['_printed_score'] = 2;
        $this->assertSame(3, liveCardScoreForJudge(liveCardRestorePrintedScore($card)));
    }

    public function testRefreshingLiveScoresKeepsTheChange(): void
    {
        $empty = ['stage' => ['left' => null, 'center' => null, 'right' => null], 'live_zone' => [], 'success_lives' => [],
            'waiting_room' => [], 'hand' => [], 'energy_zone' => [], 'main_deck' => [], 'name' => 'A'];
        $state = ['players' => ['p1' => ['live_zone' => [$this->live(1)]] + $empty, 'p2' => $empty],
            'turn' => 1, 'phase' => 'live_performance_first', 'log' => [], 'seq' => 1];
        $r = spBp2RefreshLiveZoneScores($state, 'p1');
        $state = is_array($r) ? $r : $state;
        $this->assertSame(3, liveCardScoreForJudge($state['players']['p1']['live_zone'][0]));
    }

    public function testOtherLivesStillGoBackToTheirPrintedScore(): void
    {
        $card = $this->live(0);
        $card['score'] = 5;
        $card['tour_mods'] = [['type' => 'easier', 'value' => 1, 'color' => 'pink']];
        $this->assertSame(2, liveCardScoreForJudge(liveCardRestorePrintedScore($card)));
    }

    public function testOneHeartLessSurvivesTheWaitingRoom(): void
    {
        $card = $this->live(0);
        $before = $card['required_hearts'];
        tourApplyCardMod($card, ['type' => 'easier', 'value' => 1, 'color' => (string)$before[0]['color']]);
        $want = $card['required_hearts'];
        $this->assertNotSame($before, $want);
        $this->assertSame($want, liveCardRestorePrintedScore($card)['required_hearts']);
    }
}
