<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Guard: Card List reuses deck-builder search/filter controls. */
final class CardListFiltersGuardTest extends TestCase
{
    private function html(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
    }

    public function testCardListHasSearchAndFilterHosts(): void
    {
        $h = $this->html();
        $this->assertStringContainsString('id="inp-card-list-search"', $h);
        $this->assertStringContainsString('id="card-list-filter-panel"', $h);
        $this->assertStringContainsString('id="card-list-filter-stats"', $h);
    }

    public function testCardListFilterSurfaceIsWired(): void
    {
        $h = $this->html();
        $this->assertStringContainsString('function cardFilterSurface', $h);
        $this->assertStringContainsString("ensureCardFilterPanel('cardList')", $h);
        $this->assertStringContainsString('function cardMatchesCardListFilters', $h);
        $this->assertStringContainsString("on('inp-card-list-search', 'input'", $h);
    }

    public function testCardListOwnedFilterLabelsExistInAllLocales(): void
    {
        $i18n = (string) file_get_contents(dirname(__DIR__, 2) . '/i18n.js');
        // matchCount is card-list-only (spectate uses a different noMatches key).
        $this->assertSame(8, substr_count($i18n, '"matchCount":'));
        $this->assertSame(8, substr_count($i18n, '"owned": { "owned":'));
        $this->assertGreaterThanOrEqual(8, substr_count($i18n, '"owned": "Owned"')
            + substr_count($i18n, '"owned": "所持"')
            + substr_count($i18n, '"owned": "Poseídas"')
            + substr_count($i18n, '"owned": "보유"')
            + substr_count($i18n, '"owned": "已拥有"')
            + substr_count($i18n, '"owned": "ที่มีอยู่"')
            + substr_count($i18n, '"owned": "Possuídas"')
            + substr_count($i18n, '"owned": "Possédées"'));
    }
}
