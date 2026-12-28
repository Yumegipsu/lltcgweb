<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour, review finding S1: a code's Tour also depends on the live data of the pool's cards.
 * The lock file pins that data and the whole plan of two codes per starter deck.
 *
 * If this test fails after a card-data change: data used by generation 1 changed, so codes already
 * shared no longer give the same Tour. Restore the data, or ship generation 2, or accept the change
 * with `php scripts/build_tour_pool_lock.php --accept`. Do not just regenerate without deciding.
 */
final class TourPoolLockTest extends TestCase
{
    use TourTestKit;

    public static function setUpBeforeClass(): void
    {
        self::tourBoot();
        // The golden plans are the real ones, Stage Rules included.
        putenv('TCG_TOUR_RULES');
        require_once dirname(__DIR__, 2) . '/src/Game/Tour/TourPoolLock.php';
    }

    public static function tearDownAfterClass(): void
    {
        putenv('TCG_TOUR_RULES=off');
    }

    public function testLiveCardDataAndGoldenCodesMatchTheLock(): void
    {
        $this->assertSame([], \tourPoolLockCheck(1, \tcgLoadCardsData()));
    }

    public function testTheLockCoversEveryStarterAndEveryPoolCard(): void
    {
        $lock = json_decode((string)file_get_contents(\tourPoolLockPath(1)), true);
        $this->assertCount(count(\TOUR_SEED_STARTERS) * 2, $lock['plans']);
        foreach (array_keys($lock['plans']) as $code) {
            $this->assertSame(1, \tourSeedDecode((string)$code)['gen']);
        }
        [$nos] = \tourPoolLockCardNos(\tourPoolLoad(1));
        $this->assertSame($nos, array_map('strval', array_keys($lock['cards'])));
        $this->assertNotContains('missing', $lock['cards'], 'every pool card exists in the catalog');
    }

    /** One stat of one pool card changes: the check names the card and says codes changed. */
    public function testAChangedPoolCardIsReported(): void
    {
        $pool = \tourPoolLoad(1);
        $data = \tcgLoadCardsData();
        $target = (string)$pool['groups']["μ's"]['vanilla_members'][0];
        $hit = false;
        foreach ($data['cards'] as &$card) {
            if (in_array((string)$card['card_no'], \tcgCardNoLookupKeys($target), true)) {
                $card['cost'] = intval($card['cost'] ?? 0) + 2;
                $hit = true;
            }
        }
        unset($card);
        $this->assertTrue($hit);
        $problems = \tourPoolLockCheck(1, $data);
        $this->assertContains('card data changed: ' . $target, $problems);
        $this->assertStringContainsString('ship generation 2', end($problems));

        // An ability-less Encore card that gains an ability is a change too.
        $data = \tcgLoadCardsData();
        foreach ($data['cards'] as &$card) {
            if (in_array((string)$card['card_no'], \tcgCardNoLookupKeys($target), true)) {
                $card['abilities'] = [['trigger' => 'on_enter', 'type' => 'draw', 'count' => 1]];
            }
        }
        unset($card);
        $this->assertContains('card data changed: ' . $target, \tourPoolLockCheck(1, $data));

        // A card the pool does not name can change freely, and so can a pool card's card text.
        $data = \tcgLoadCardsData();
        [$nos] = \tourPoolLockCardNos($pool);
        $inPool = array_flip($nos);
        $other = false;
        foreach ($data['cards'] as &$card) {
            if (!$other && !isset($inPool[(string)$card['card_no']]) && ($card['card_type'] ?? '') === 'メンバー') {
                $card['cost'] = 99;
                $other = true;
            }
        }
        unset($card);
        $data['cards'][] = ['card_no' => 'ZZ-new-001-N', 'name' => 'New', 'card_type' => 'メンバー', 'group' => "μ's", 'cost' => 1];
        $this->assertTrue($other);
        $this->assertSame([], \tourPoolLockCheck(1, $data));
    }
}
