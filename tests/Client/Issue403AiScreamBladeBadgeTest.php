<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Issue #403: Stage Blade badges and Yell estimate must count Ai Scream's per-Member gain. */
final class Issue403AiScreamBladeBadgeTest extends TestCase
{
    private function functionBody(string $html, string $name): string
    {
        $start = strpos($html, 'function ' . $name . '(');
        $this->assertNotFalse($start, $name . ' missing');
        $next = strpos($html, "\nfunction ", $start + 1);
        $this->assertNotFalse($next, $name . ' has no following function');
        return substr($html, $start, $next - $start);
    }

    public function testStageBadgeAndYellEstimateIncludeBothStagesBlade(): void
    {
        $html = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/index.html'));
        $badge = $this->functionBody($html, 'memberModifierBladeBonus');
        $yell = $this->functionBody($html, 'estimateYellBlade');

        $this->assertStringContainsString('both_stages_blade', $badge);
        $this->assertStringContainsString('total += bothStages;', $yell);
        $this->assertStringNotContainsString("total += bothStages;\n  // Yell reveal count", $yell);
        $loopEnd = strpos($yell, 'const lm =');
        $this->assertNotFalse($loopEnd);
        $this->assertLessThan($loopEnd, strpos($yell, 'total += bothStages;'));
    }
}
