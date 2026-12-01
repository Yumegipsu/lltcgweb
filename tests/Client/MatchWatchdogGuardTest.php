<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * A hung win/loss presentation used to need a manual refresh, and the win overlay could keep its
 * hard-coded "You Win!" default. Guards for the match watchdog + the hardened win headline.
 */
final class MatchWatchdogGuardTest extends TestCase
{
    private function read(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel));
    }

    public function testWinHeadlineHasNoStaleDefaultOrI18nOverwrite(): void
    {
        $html = $this->read('index.html');
        $this->assertStringNotContainsString('data-i18n="win.youWin"', $html);
        $this->assertMatchesRegularExpression('/<div class="wtitle" id="wtitle" style="[^"]*"><\/div>/', $html);
        // Bookkeeping that can throw must sit inside try/catch so the headline always runs.
        $this->assertStringContainsString("win bookkeeping failed", $html);
        $this->assertStringContainsString("win overlay cleanup failed", $html);
    }

    public function testWatchdogCoversFinishedAndStalledPresentation(): void
    {
        $src = $this->read('client/js/state-apply.js');
        foreach (['matchWatchdogTick', 'matchWatchForceWin', 'finishedStallAction', 'presentationStallAction',
            'tcg_stall_reload_at', '_finishedSeenState'] as $needle) {
            $this->assertStringContainsString($needle, $src, $needle);
        }
        // Never for spectators / tutorial / replay.
        $this->assertStringContainsString('G_.isTutorial || G_.replayMode || G_.isSpectator', $src);
    }

    public function testStallDecisionsViaNode(): void
    {
        $found = preg_split('/\R/', trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
        $node = trim((string) ($found[0] ?? ''));
        if ($node === '') {
            $this->markTestSkipped('node not available');
        }
        $guards = dirname(__DIR__, 2) . '/client/js/presentation-guards.js';
        $js = <<<'JS'
const g = require(process.argv[2]);
const now = 1e6;
const out = {
  finishedTooSoon: g.finishedStallAction({ now, finishedSeenAt: now - 5000 }),
  finishedStalled: g.finishedStallAction({ now, finishedSeenAt: now - 31000 }),
  finishedOverlayOpen: g.finishedStallAction({ now, finishedSeenAt: now - 99000, winOverlayOpen: true }),
  finishedAlreadyForced: g.finishedStallAction({ now, finishedSeenAt: now - 99000, forced: true }),
  stallBusyShort: g.presentationStallAction({ now, busy: true, busySince: now - 60000 }),
  stallBusyLong: g.presentationStallAction({ now, busy: true, busySince: now - 101000 }),
  stallIdle: g.presentationStallAction({ now, busy: false, busySince: now - 500000 }),
  stallHidden: g.presentationStallAction({ now, busy: true, busySince: now - 500000, hidden: true }),
  stallPrompt: g.presentationStallAction({ now, busy: true, busySince: now - 500000, hasPrompt: true }),
  stallFinished: g.presentationStallAction({ now, busy: true, busySince: now - 500000, finished: true }),
  stallFinishedSettled: g.presentationStallAction({
    now, busy: true, busySince: now - 15000, finished: true, serverSettled: true,
  }),
  stallPostLiveSoft: g.presentationStallAction({
    now, busy: true, busySince: now - 15000, serverSettled: true,
  }),
  stallPostLiveTooSoon: g.presentationStallAction({
    now, busy: true, busySince: now - 3000, serverSettled: true,
  }),
  postLiveAbortOk: g.mayForceAbortStuckPostLivePresentation(
    { status: 'playing', phase: 'main_first' },
    { animating: true },
    13000
  ),
  postLiveAbortMidLive: g.mayForceAbortStuckPostLivePresentation(
    { status: 'playing', phase: 'live_success_effects', live_show: { stage: 'performance' } },
    { animating: true },
    60000
  ),
  stallCooldown: g.presentationStallAction({ now, busy: true, busySince: now - 500000, lastReloadAt: now - 60000 }),
  stallAfterCooldown: g.presentationStallAction({ now, busy: true, busySince: now - 500000, lastReloadAt: now - 400000 }),
};
console.log(JSON.stringify(out));
JS;
        $tmp = tempnam(sys_get_temp_dir(), 'mw') . '.js';
        file_put_contents($tmp, $js);
        $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($guards) . ' 2>&1');
        @unlink($tmp);
        $r = json_decode(trim($raw), true);
        $this->assertIsArray($r, $raw);
        $this->assertNull($r['finishedTooSoon']);
        $this->assertSame('force_win', $r['finishedStalled']);
        $this->assertNull($r['finishedOverlayOpen']);
        $this->assertNull($r['finishedAlreadyForced']);
        $this->assertNull($r['stallBusyShort']);
        $this->assertSame('reload', $r['stallBusyLong']);
        $this->assertSame('soft_abort', $r['stallFinishedSettled']);
        $this->assertSame('soft_abort', $r['stallPostLiveSoft']);
        $this->assertNull($r['stallPostLiveTooSoon']);
        $this->assertTrue($r['postLiveAbortOk']);
        $this->assertFalse($r['postLiveAbortMidLive']);
        foreach (['stallIdle', 'stallHidden', 'stallPrompt', 'stallFinished', 'stallCooldown'] as $k) {
            $this->assertNull($r[$k], $k);
        }
        $this->assertSame('reload', $r['stallAfterCooldown']);
    }

    public function testForceAbortHelperIsWired(): void
    {
        $src = $this->read('client/js/state-apply.js');
        $this->assertStringContainsString('forceAbortStuckPostLivePresentation', $src);
        $this->assertStringContainsString("act2 === 'soft_abort'", $src);
        $sync = $this->read('client/js/game-sync.js');
        $this->assertStringContainsString('mayForceAbortStuckPostLivePresentation', $sync);
        $this->assertStringContainsString('forceAbortStuckPostLivePresentation', $sync);
    }
}
