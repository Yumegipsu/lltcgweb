<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * #398 / #399: Live Phase result popups skipped (and Yell anims repeated) when
 * live_show cleared on Success / match-end before judge played, or when poll
 * finishedUnblock tore down chrome mid final presentation.
 */
final class Issue398LiveResultsGuardTest extends TestCase
{
    private function read(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel));
    }

    public function testJudgePresentedTrackedSeparatelyFromPerformanceSeal(): void
    {
        $src = $this->read('client/js/spectacle.js');
        foreach ([
            'function markLiveShowJudgePresented(turn)',
            'function liveShowJudgePresentedForTurn(turn)',
            'function liveRoundResultsPresentationOwed(prev, next)',
            'function prepareLiveResultsRecovery(prev, next)',
            'function clearLiveSpectacleDoneForTurn(turn)',
        ] as $needle) {
            $this->assertStringContainsString($needle, $src, $needle);
        }
    }

    public function testSealDoesNotPersistDoneWithoutJudge(): void
    {
        $src = $this->read('client/js/spectacle.js');
        $seal = strpos($src, 'function sealLiveShowSpectacleTurn(board, prior = null)');
        $this->assertGreaterThan(0, $seal);
        $chunk = substr($src, $seal, 900);
        $this->assertStringContainsString('liveShowJudgePresentedForTurn(turn)', $chunk);
        $this->assertStringContainsString('savePerfSpectacleDoneKey(prior || board, board, turn)', $chunk);
        // Done key only inside the judge-presented guard.
        $this->assertMatchesRegularExpression(
            '/if \(liveShowJudgePresentedForTurn\(turn\)\) \{\s*savePerfSpectacleDoneKey/',
            $chunk
        );
    }

    public function testRunPerformanceSpectacleResumesResultsWithoutFullYellReplay(): void
    {
        $src = $this->read('client/js/spectacle.js');
        $fn = strpos($src, 'async function runPerformanceSpectacle(perfPrev, next, myId, opts = {})');
        $this->assertGreaterThan(0, $fn);
        $end = strpos($src, "\nconst BLOCKING_OVERLAY_IDS = [", $fn);
        $chunk = substr($src, $fn, ($end !== false ? $end : $fn + 5000) - $fn);
        $this->assertStringContainsString('resumeResultsOnly', $chunk);
        $this->assertStringContainsString("perfSeekPhase(perfPrev, next, myId, 'outcomes', { forward: true, animate: false })", $chunk);
        $this->assertStringContainsString('markLiveShowJudgePresented(showTurn)', $chunk);
        // Must not treat Performance-presented alone as a full skip.
        $this->assertStringNotContainsString(
            "liveShowPerformancePresentedForTurn(showTurn) || liveSpectacleDoneForTurn(showTurn)))",
            $chunk
        );
    }

    public function testFinishedUnblockDefersToFinishPresentation(): void
    {
        $sync = $this->read('client/js/game-sync.js');
        $this->assertStringContainsString('G._finishLivePresentationActive', $sync);
        $block = strpos($sync, 'if (finishedUnblock)');
        $this->assertGreaterThan(0, $block);
        $chunk = substr($sync, $block, 600);
        $this->assertStringContainsString('if (G._finishLivePresentationActive)', $chunk);
        $this->assertStringContainsString('return true;', $chunk);

        $apply = $this->read('client/js/state-apply.js');
        $this->assertStringContainsString('G._finishLivePresentationActive = true;', $apply);
        $this->assertStringContainsString('G._finishLivePresentationActive = false;', $apply);
    }

    public function testLiveShowClearedPathRecoversResultsBeforeSeal(): void
    {
        $src = $this->read('client/js/state-apply.js');
        $this->assertStringContainsString('liveRoundResultsPresentationOwed', $src);
        $this->assertStringContainsString('maybePlayFinalLiveRoundPresentation(prev, s, newEntries)', $src);
        $idx = strpos($src, 'prev?.live_show?.stage');
        $this->assertGreaterThan(0, $idx);
        $chunk = substr($src, $idx, 1200);
        $this->assertStringContainsString('resultsOwed', $chunk);
        $this->assertStringContainsString('maybePlayFinalLiveRoundPresentation', $chunk);
    }

    public function testCpuLiveShowRunnerDoesNotSoftAssignFinishedPastResults(): void
    {
        $src = $this->read('client/js/spectacle.js');
        $this->assertStringContainsString('function ensureLiveRoundJudgeResultsPresented(prev, next, myId)', $src);
        $fn = strpos($src, 'async function presentServerLiveShowStage(prev, next, myId)');
        $this->assertGreaterThan(0, $fn);
        $chunk = substr($src, $fn, 12000);
        $this->assertStringContainsString('ensureLiveRoundJudgeResultsPresented', $chunk);
        // Finished boards must go through applyFinishedState, not lastSeq soft-bump alone.
        $this->assertStringContainsString('await applyFinishedState(board, prior)', $chunk);
        $this->assertStringContainsString('skips applyFinishedState', $chunk);
    }
}
