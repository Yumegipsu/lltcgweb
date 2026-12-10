<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Guard: Season 2 #369 P1 deck-builder filters (cost chips, idol, current-deck view, comps). */
final class DeckBuilderFilterP1GuardTest extends TestCase
{
    private function html(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
    }

    private function i18n(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/i18n.js');
    }

    public function testCostAndScoreChipsArePrimaryNotOnlyAdvanced(): void
    {
        $h = $this->html();
        // Primary panel appends cost/score before advanced heart wrap.
        $this->assertStringContainsString(
            "rows.appendChild(addRangeChipBlock('cost', 'costMin', 'costMax', DECK_COST_VALUES, { layout: 'tilde' }));",
            $h
        );
        $this->assertStringContainsString(
            "rows.appendChild(addRangeChipBlock('score', 'scoreMin', 'scoreMax', DECK_SCORE_VALUES, { layout: 'tilde' }));",
            $h
        );
        // Advanced no longer hosts cost/score (blade stays advanced).
        $this->assertStringNotContainsString(
            "advanced.appendChild(addRangeChipBlock('cost', 'costMin', 'costMax'",
            $h
        );
        $this->assertStringContainsString(
            "heartWrap.appendChild(addRangeChipBlock('blade', 'bladeMin', 'bladeMax', DECK_BLADE_VALUES));",
            $h
        );
        $this->assertStringContainsString(
            '// Cost / score chips live in the primary panel; advanced = product/hearts/blade.',
            $h
        );
    }

    public function testIdolFilterWiringExists(): void
    {
        $h = $this->html();
        $this->assertStringContainsString("idol: '',", $h);
        $this->assertStringContainsString('function cardMatchesIdolFilter', $h);
        $this->assertStringContainsString('function deckFilterIdolOptions', $h);
        $this->assertStringContainsString('if (!isMemberCard(c) && !isEnergyCard(c)) return false;', $h);
        $this->assertStringContainsString("idolSelectId: 'deck-filter-idol'", $h);
        $this->assertStringContainsString('refreshDeckFilterIdolSelect', $h);
        $this->assertStringContainsString('if (filters.idol && !cardMatchesIdolFilter(c, filters.idol)) return false;', $h);
    }

    /** #373: crossover Members match school chips via extra_groups. */
    public function testGroupFilterHonorsExtraGroups(): void
    {
        $h = $this->html();
        $this->assertStringContainsString('function cardMatchesDeckGroupFilter', $h);
        $this->assertStringContainsString('(c.extra_groups || []).includes(groupFilter)', $h);
        $deckgen = (string) file_get_contents(dirname(__DIR__, 2) . '/deckgen.php');
        $this->assertStringContainsString("foreach (\$card['extra_groups'] ?? [] as \$extra)", $deckgen);
    }

    public function testCurrentDeckRespectsPoolFilters(): void
    {
        $h = $this->html();
        $this->assertStringContainsString('function cardMatchesCurrentDeckViewFilters', $h);
        $this->assertStringContainsString('function currentDeckViewFiltersActive', $h);
        // Search is collection-only; Current deck matching always uses empty search.
        $this->assertStringContainsString("cardMatchesCurrentDeckViewFilters(card, filters, '')", $h);
        $this->assertStringContainsString('// Search box only filters the Collection / pool — Current deck ignores it.', $h);
        $this->assertStringContainsString("t('deck.deckFilteredEmpty')", $h);
    }

    public function testDeckBuilderCompositionChartsExist(): void
    {
        $h = $this->html();
        $this->assertStringContainsString('id="deck-current-comp"', $h);
        $this->assertStringContainsString('id="btn-deck-comp-toggle"', $h);
        $this->assertStringContainsString('function computeDeckBuilderComposition', $h);
        $this->assertStringContainsString('function renderDeckBuilderCompositionCharts', $h);
        $this->assertStringContainsString('function deckCompositionChartsWanted', $h);
        $this->assertStringContainsString('renderDeckBuilderCompositionCharts();', $h);
    }

    public function testIdolAndCompositionStringsInAllEightLocales(): void
    {
        $i18n = $this->i18n();
        $this->assertSame(
            8,
            preg_match_all('/"allIdols":\s*"[^"]+"/', $i18n),
            'deck.filters.allIdols in each locale'
        );
        $this->assertSame(
            8,
            preg_match_all('/"idol":\s*"[^"]+",\s*"rarity":/', $i18n),
            'deck.filters.label.idol in each locale'
        );
        $this->assertSame(
            8,
            preg_match_all('/"deckFilteredEmpty":\s*"[^"]+"/', $i18n),
            'deck.deckFilteredEmpty in each locale'
        );
        $this->assertSame(
            8,
            preg_match_all('/"composition":\s*\{\s*"cost":/', $i18n),
            'deck.composition in each locale'
        );
        $this->assertSame(
            8,
            preg_match_all('/"show":\s*"[^"]+",\s*"hide":\s*"[^"]+"/', $i18n),
            'deck.composition show/hide in each locale'
        );
    }
}
