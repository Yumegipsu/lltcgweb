<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** The "New in the Shop" popup: loaded, started from the hub, translated, and fed by valid catalog dates. */
final class ShopPopupGuardTest extends TestCase
{
    private function read(string $file): string
    {
        return str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/' . $file));
    }

    public function testThePopupIsLoadedAndScheduledFromTheHub(): void
    {
        $html = $this->read('index.html');
        $this->assertStringContainsString('client/js/shop-popup.js?v=', $html);
        $this->assertStringContainsString('client/css/shop-popup.css?v=', $html);
        $this->assertStringContainsString('window.LLTCG_SHOP_POPUP?.schedule({', $html);
        $this->assertStringContainsString('async function openCosmeticInShop(kind, id)', $html);
        $this->assertStringContainsString('isBusy: () => state.scheduled', $this->read('client/js/login-bonus.js'));
    }

    public function testEveryLocaleHasTheTexts(): void
    {
        $i18n = $this->read('i18n.js');
        foreach (['newTitle', 'newLead', 'newMore', 'newOpen', 'newSleeve', 'newPlaymat'] as $key) {
            $this->assertSame(8, substr_count($i18n, '"' . $key . '":'), $key);
        }
    }

    public function testCatalogDatesAreRealDates(): void
    {
        foreach (['sleeves_catalog.json', 'playmats_catalog.json'] as $file) {
            foreach (json_decode($this->read($file), true)['items'] as $item) {
                if (isset($item['added_at'])) {
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $item['added_at'], $item['id']);
                    $this->assertNotFalse(strtotime($item['added_at']), $item['id']);
                }
            }
        }
    }
}
