<?php

declare(strict_types=1);

namespace LLTCG\Tests\Casual;

use PHPUnit\Framework\TestCase;

/** "Someone is in the unranked queue, I click to queue, and no game loads." */
final class CasualQueueMeetsOpponentTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        require_once dirname(__DIR__, 2) . '/casual_matchmaking.php';
        \tcgCasualEnsureApiHelpers();
        \tcgDb()->exec('DELETE FROM tcg_casual_queue');
        \tcgDb()->exec('DELETE FROM tcg_casual_matches');
        $this->clearCache();
    }

    protected function tearDown(): void
    {
        putenv('TCG_GAME_STORE');
        \tcgDb()->exec('DELETE FROM tcg_casual_queue');
        $this->clearCache();
    }

    private function clearCache(): void
    {
        foreach (glob(\tcgPath('data') . 'casual_queue_stats_cache_*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** The count was cached for 15 seconds, so it kept advertising a player who had already left. */
    public function testWaitingCountIsNeverStale(): void
    {
        $this->assertSame(0, \tcgCasualQueuePublicStats('standard')['waiting']);
        $now = time();
        $ins = \tcgDb()->prepare('INSERT INTO tcg_casual_queue (queue_key, discord_id, player_name, join_body, joined_at, last_seen_at, game_mode) VALUES (?, NULL, ?, ?, ?, ?, ?)');
        $ins->execute(['stale_a', 'A', '{}', $now, $now, 'standard']);
        $this->assertSame(1, \tcgCasualQueuePublicStats('standard')['waiting'], 'a new player shows at once');
        $ins->execute(['stale_b', 'B', '{}', $now - 86400, $now - 86400, 'standard']);
        $this->assertSame(1, \tcgCasualQueuePublicStats('standard')['waiting'], 'an abandoned row is not a waiting player');
        \tcgCasualQueueLeave('stale_a');
        $this->assertSame(0, \tcgCasualQueuePublicStats('standard')['waiting'], 'a player who left is gone at once');
    }

    /** Starter ownership lives on the main site; the match host only has an old copy of it. */
    public function testMatchHostDoesNotRefuseAStarterItCannotLookUp(): void
    {
        putenv('TCG_GAME_STORE=redis');
        \tcgValidateCasualStartersModeDeck(['deck' => 'hasunosora'], 'new_player_' . bin2hex(random_bytes(3)), \tcgLoadCardsData());
        $this->addToAssertionCount(1);
        $this->expectExceptionMessage('requires a starter deck');
        \tcgValidateCasualStartersModeDeck(['deck' => 'preset:1'], 'new_player', \tcgLoadCardsData());
    }

    public function testMainSiteStillChecksOwnership(): void
    {
        putenv('TCG_GAME_STORE');
        $this->expectExceptionMessage('You do not own that starter deck');
        \tcgValidateCasualStartersModeDeck(['deck' => 'hasunosora'], 'new_player_' . bin2hex(random_bytes(3)), \tcgLoadCardsData());
    }

    /**
     * Two waiting players were each pointed at the other's menu, and switching leaves the old queue, so they
     * swapped places and never met. Unranked searchers stay put; Ranked searchers are still told to come over.
     */
    public function testOnlyOneSideIsSentToTheOtherMenuWhileSearching(): void
    {
        $html = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/index.html'));
        $body = static function (string $sig) use ($html): string {
            $at = strpos($html, $sig);
            self::assertNotFalse($at, $sig);
            return substr($html, $at, strpos($html, "\n}\n", $at) - $at);
        };
        $casual = $body('async function refreshCasualOtherMenuHint()');
        $this->assertSame(2, substr_count($casual, 'A.casualSearching'), 'checked before asking and again when the answer arrives');
        $this->assertStringContainsString("renderQueueOtherMenuHint('casual-queue-other-menu', 0)", $body('function setCasualSearchingUI('));
        $this->assertStringNotContainsString('A.rankedSearching', $body('async function refreshRankedOtherMenuHint()'));
    }
}
