<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * Always Blade/heart gains must show on Main via yellow bonuses — client continuous
 * mirrors must include the Hime / Rurino / BP08 types the server already applies.
 */
final class RealtimeAlwaysStatMirrorTest extends TestCase
{
    private function html(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/index.html'));
    }

    public function testNamedOnStageHelpersExist(): void
    {
        $html = $this->html();
        $this->assertStringContainsString('function tcgClientStageHasNamedMember(p, names)', $html);
        $this->assertStringContainsString('function tcgClientDistinctStackedCosts(member)', $html);
        $this->assertStringContainsString('function tcgClientCardInGroup(card, group)', $html);
    }

    public function testHeartMirrorIncludesNamedOnStage(): void
    {
        $html = $this->html();
        $from = strpos($html, 'function clientMemberContinuousHeartColors');
        $this->assertNotFalse($from);
        $to = strpos($html, 'function memberMatchesStageGroupAura', $from);
        $body = substr($html, $from, ($to !== false ? $to : $from + 8000) - $from);
        $this->assertStringContainsString("'heart_bonus_if_named_on_stage'", $body);
        $this->assertStringContainsString('tcgClientStageHasNamedMember', $body);
    }

    public function testBladeMirrorIncludesNamedOnStageAndBp8Always(): void
    {
        $html = $this->html();
        $from = strpos($html, 'function clientMemberContinuousBladeBonus');
        $this->assertNotFalse($from);
        $to = strpos($html, 'function tcgClientMemberStageSlot', $from);
        $body = substr($html, $from, ($to !== false ? $to : $from + 20000) - $from);
        foreach ([
            'blade_bonus_if_named_on_stage',
            'bp8_blade_per_hand_below',
            'bp8_bonus_per_distinct_stacked_cost',
            'bp8_blade_per_other_group',
            'bp8_blade_per_own_cost',
        ] as $type) {
            $this->assertStringContainsString("'" . $type . "'", $body, "missing $type");
        }
    }
}
