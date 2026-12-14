<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * New-account / lobby / milestone starter pools must stay in sync with cards.json.
 * Cheer (and future) starters must not silently become milestone-only while missing
 * from signup or guest lobby lists.
 */
final class StarterDeckOptionsGuardTest extends TestCase
{
    /** @return list<string> */
    private function cardsJsonStarterKeys(): array
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/cards.json'), true);
        $this->assertIsArray($data);
        $keys = array_keys($data['starter_decks'] ?? []);
        sort($keys);
        return $keys;
    }

    public function testPhpStarterRegistryMatchesCardsJson(): void
    {
        require_once dirname(__DIR__, 2) . '/booster.php';
        $phpKeys = tcgStarterDeckKeys();
        sort($phpKeys);
        $this->assertSame(
            $this->cardsJsonStarterKeys(),
            $phpKeys,
            'tcgStarterDecks() must list every cards.json starter (feeds account starter_options)'
        );
    }

    public function testAccountMeExposesFullStarterOptions(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/account.php');
        $this->assertStringContainsString("'starter_options' => tcgStarterDecks()", $src);
    }

    public function testLobbyOrderIncludesEveryCatalogStarter(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $this->assertMatchesRegularExpression(
            '/const LOBBY_STARTER_DECK_ORDER\s*=\s*\[/',
            $html
        );
        $this->assertStringContainsString('function lobbyStarterDeckIds()', $html);
        foreach ($this->cardsJsonStarterKeys() as $key) {
            $this->assertStringContainsString("'" . $key . "'", $html, "lobby order missing $key");
        }
        // Guest / experiment / basic-deck lists must use the derived helper, not a stale constant.
        $this->assertStringContainsString('lobbyStarterDeckIds()', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/const LOBBY_STARTER_DECKS\s*=/',
            $html,
            'stale LOBBY_STARTER_DECKS constant would drop newer starters again'
        );
    }
}
