<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** The "Searching" pill must match the server queue (players reported waiting forever until a refresh). */
final class QueueKeepsSearchingGuardTest extends TestCase
{
    private function fn(string $signature): string
    {
        $html = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/index.html'));
        $start = strpos($html, $signature);
        $this->assertNotFalse($start, $signature);
        return substr($html, $start, strpos($html, "\n}\n", $start) - $start);
    }

    public function testAMatchFoundWhileSpectatingIsEntered(): void
    {
        $body = $this->fn('async function enterRankedMatch(st)');
        $leave = strpos($body, 'await leaveSpectatedGameForMatch();');
        $this->assertNotFalse($leave);
        $this->assertLessThan(strpos($body, "G.gameState?.mode === 'ranked'"), $leave, 'leave the watched game before the own-match check');
        $this->assertStringContainsString('await leaveSpectatedGameForMatch();', $this->fn('async function enterCasualMatch(st)'));
        $this->assertStringContainsString('if (G.isSpectator) return false;', $this->fn('function isGameBusyForRankedSide()'));
    }

    public function testAFalseUnloadRejoinsAndADroppedQueueSaysSo(): void
    {
        $html = (string)file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $this->assertStringContainsString("rejoinQueueIfPageSurvives('ranked', ranked)", $html);
        $this->assertStringContainsString("rejoinQueueIfPageSurvives('casual', casual)", $html);
        foreach (['function applyRankedStatusResponse(res)', 'function applyCasualStatusResponse(res)'] as $fn) {
            $this->assertStringContainsString('if (wasSearching) noteQueueLost();', $this->fn($fn));
        }
        $this->assertSame(8, substr_count((string)file_get_contents(dirname(__DIR__, 2) . '/i18n.js'), '"queueLost":'));
    }

    public function testStatusRepliesFromBeforeAJoinOrLeaveAreIgnored(): void
    {
        $this->assertStringContainsString('if (epoch !== (A.rankedQueueEpoch || 0)) return;', $this->fn('async function pollRankedStatus()'));
        $this->assertStringContainsString('if (epoch !== (A.casualQueueEpoch || 0)) return;', $this->fn('async function pollCasualStatus()'));
    }
}
