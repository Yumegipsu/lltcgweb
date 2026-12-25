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

    /**
     * Source with every comment blanked (whole-line and trailing // comments, block comments);
     * strings, template literals and regex literals are left alone and line breaks stay where
     * they were. A pin must hold on code, never on a comment.
     */
    private function code(string $src): string
    {
        $out = '';
        $last = '';
        $n = strlen($src);
        $i = 0;
        while ($i < $n) {
            $c = $src[$i];
            $d = $i + 1 < $n ? $src[$i + 1] : '';
            if ($c === '/' && $d === '/') {
                while ($i < $n && $src[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($c === '/' && $d === '*') {
                $close = strpos($src, '*/', $i + 2);
                $end = $close === false ? $n : $close + 2;
                $out .= preg_replace('/[^\n]/', '', substr($src, $i, $end - $i));
                $i = $end;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                $j = $i + 1;
                while ($j < $n && $src[$j] !== $c) {
                    $j += $src[$j] === '\\' ? 2 : 1;
                }
                $out .= substr($src, $i, $j + 1 - $i);
                $i = $j + 1;
                $last = $c;
                continue;
            }
            if ($c === '/' && ($last === '' || strpos('(,=:[!&|?{};', $last) !== false)) {
                // A regex literal: up to the closing slash on the same line.
                $j = $i + 1;
                $inClass = false;
                while ($j < $n && $src[$j] !== "\n" && ($inClass || $src[$j] !== '/')) {
                    if ($src[$j] === '\\') {
                        $j++;
                    } elseif ($src[$j] === '[') {
                        $inClass = true;
                    } elseif ($src[$j] === ']') {
                        $inClass = false;
                    }
                    $j++;
                }
                if ($j < $n && $src[$j] === '/') {
                    $out .= substr($src, $i, $j + 1 - $i);
                    $i = $j + 1;
                    $last = '/';
                    continue;
                }
            }
            $out .= $c;
            if (!ctype_space($c)) {
                $last = $c;
            }
            $i++;
        }
        return $out;
    }

    /** Regex for `if (COND) STATEMENT`, with the statement on the same line or in braces. */
    private function ifThen(string $cond, string $statement): string
    {
        return 'if \(' . $cond . '\)\s*(?:' . $statement . '|\{\s*' . $statement . '\s*\})';
    }

    /** Position of the first match of a regex in $text, or false. */
    private function posOf(string $regex, string $text)
    {
        return preg_match($regex, $text, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : false;
    }

    /**
     * True when the code at $pos sits inside the block of an `if` whose condition matches
     * $condRegex. Where in the nesting that `if` is does not matter.
     */
    private function insideIfWith(string $code, int $pos, string $condRegex): bool
    {
        if (!preg_match_all('/\bif \(([^{};]*)\)\s*\{/', substr($code, 0, $pos), $all, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        foreach ($all[0] as $k => $hit) {
            if (preg_match($condRegex, $all[1][$k][0]) !== 1) {
                continue;
            }
            // Is the block opened by this `if` still open at $pos?
            $depth = 1;
            $open = true;
            for ($i = $hit[1] + strlen($hit[0]); $i < $pos; $i++) {
                if ($code[$i] === '{') {
                    $depth++;
                } elseif ($code[$i] === '}' && --$depth === 0) {
                    $open = false;
                    break;
                }
            }
            if ($open) {
                return true;
            }
        }
        return false;
    }

    public function testCommentsNeverCountAsCode(): void
    {
        $this->assertSame("a(); \nb();", $this->code("a(); // applyFinishedState( here\nb();"));
        $this->assertSame("try {\n  \n\n  x();\n}", $this->code("try {\n  /* clean-up {see\n the notes} */\n  x();\n}"));
        $this->assertSame("const u = 'http://x/*y*/'; ", $this->code("const u = 'http://x/*y*/'; // tail"));
        $this->assertSame('if (/no \/\/ show [/]x/i.test(m)) y(); ', $this->code('if (/no \/\/ show [/]x/i.test(m)) y(); // z'));
        $this->assertSame("const r = a / b; \nconst s = c / d;", $this->code("const r = a / b; // half\nconst s = c / d;"));
        $code = "if (a && !G.flag\n    && b) {\n  if (c) { d(); }\n  call();\n}\nif (!G.flag) { e(); }\nother();";
        $this->assertTrue($this->insideIfWith($code, (int) strpos($code, 'call();'), '/(?<!!)!G\.flag\b/'));
        $this->assertFalse($this->insideIfWith($code, (int) strpos($code, 'other();'), '/(?<!!)!G\.flag\b/'), 'a closed block does not guard what follows it');
        $this->assertFalse($this->insideIfWith($code, (int) strpos($code, 'call();'), '/G\.other\b/'));
        $this->assertMatchesRegularExpression('/^' . $this->ifThen('!ok\(\)', 'return;') . '$/', 'if (!ok()) return;');
        $this->assertMatchesRegularExpression('/^' . $this->ifThen('!ok\(\)', 'return;') . '$/', "if (!ok()) {\n  return;\n}");
        $this->assertDoesNotMatchRegularExpression('/^' . $this->ifThen('!ok\(\)', 'return;') . '/', 'if (!ok()) { log(); return; }');
    }

    /** Code between two markers (the first is included), comments blanked. */
    private function between(string $src, string $from, string $to): string
    {
        $a = strpos($src, $from);
        $this->assertNotFalse($a, 'missing: ' . $from);
        $b = strpos($src, $to, $a + strlen($from));
        $this->assertNotFalse($b, 'missing after "' . $from . '": ' . $to);
        return $this->code(substr($src, $a, $b - $a));
    }

    public function testJudgePresentedTrackedSeparatelyFromPerformanceSeal(): void
    {
        $src = $this->code($this->read('client/js/spectacle.js'));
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
        // The whole function, to its closing brace.
        $chunk = $this->between($src, 'function sealLiveShowSpectacleTurn(board, prior = null)', "\n}\n");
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
        $this->assertNotFalse($end);
        $chunk = $this->code(substr($src, $fn, $end - $fn));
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
        // The whole "finished match" branch of the poll gate, up to the runner check after it.
        $chunk = $this->between($sync, 'if (finishedUnblock) {', 'if (G._liveShowRunnerActive) return true;');
        $this->assertMatchesRegularExpression(
            '/^if \(finishedUnblock\) \{\s*if \(G\._finishLivePresentationActive\) \{\s*return true;\s*\}/',
            $chunk,
            'the gate keeps out before it clears anything'
        );

        $apply = $this->code($this->read('client/js/state-apply.js'));
        $this->assertStringContainsString('G._finishLivePresentationActive = true;', $apply);
        $this->assertStringContainsString('G._finishLivePresentationActive = false;', $apply);
    }

    public function testLiveShowClearedPathRecoversResultsBeforeSeal(): void
    {
        $src = $this->read('client/js/state-apply.js');
        $this->assertStringContainsString('liveRoundResultsPresentationOwed', $this->code($src));
        // The finish path (applyFinishedState) plays the end of the round.
        $this->assertStringContainsString(
            'maybePlayFinalLiveRoundPresentation(prev, s, newEntries)',
            $this->code($src)
        );
        // The "show was cleared on the next board" branch, up to the branch after it.
        $chunk = $this->between($src, '} else if (prev?.live_show?.stage', 'if (spectacleGateActive &&');
        $this->assertStringContainsString('liveRoundResultsPresentationOwed(prev, s)', $chunk);
        $own = strpos($chunk, 'const callerHoldsAnimating = !G.animating;');
        $raise = strpos($chunk, 'G.animating = true;');
        // Layout-tolerant: one line or one argument per line, shorthand or spelled-out property.
        $call = $this->posOf(
            '/await maybePlayFinalLiveRoundPresentation\(\s*prev,\s*s,\s*newEntries,\s*\{\s*callerHoldsAnimating(?::\s*callerHoldsAnimating)?,?\s*\},?\s*\);/',
            $chunk
        );
        $seal = strpos($chunk, 'sealLiveShowSpectacleTurn(s, prev)');
        $this->assertNotFalse($own, 'the branch notes whether the animating flag is its own');
        $this->assertNotFalse($raise);
        $this->assertNotFalse($call, 'and tells the end-of-round step (a leftover results panel is not waited on for 15 s)');
        $this->assertNotFalse($seal);
        $this->assertLessThan($raise, $own, 'it reads the flag before raising it');
        $this->assertLessThan($call, $raise);
        $this->assertLessThan($seal, $call, 'the results are recovered before the turn is sealed');
    }

    public function testCpuLiveShowRunnerDoesNotSoftAssignFinishedPastResults(): void
    {
        $src = $this->read('client/js/spectacle.js');
        $this->assertStringContainsString('function ensureLiveRoundJudgeResultsPresented(prev, next, myId)', $src);
        $fn = strpos($src, 'async function presentServerLiveShowStage(prev, next, myId)');
        $this->assertGreaterThan(0, $fn);
        $end = strpos($src, "\nfunction shouldSuppressLiveJudgeMatOverlay(", $fn);
        $this->assertGreaterThan($fn, $end);
        $chunk = $this->code(substr($src, $fn, $end - $fn));
        $this->assertStringContainsString('ensureLiveRoundJudgeResultsPresented', $chunk);
        // Finished boards must go through applyFinishedState, not lastSeq soft-bump alone.
        // One hand-over, from the finally block: the runner's own "playback" hold is released
        // there, so the finish path does not wait on the runner that called it. What the runner
        // does on each path is checked by running it (testLiveShowRunnerHandsAFinishedMatchOverOnce).
        // The runner's clean-up block is found by the line it starts with (an inner try/finally
        // added elsewhere in the runner must not move this pin).
        $cleanup = strpos($chunk, 'const finishApplyRunning = (G._finishApplyInFlight || 0) > 0;');
        $this->assertNotFalse($cleanup, '"a finish is already running" is read from applyFinishedState\'s own count');
        $this->assertSame($cleanup, strrpos($chunk, 'const finishApplyRunning ='), 'in one place');
        $finally = strrpos(substr($chunk, 0, $cleanup), '} finally {');
        $this->assertNotFalse($finally);
        $this->assertDoesNotMatchRegularExpression(
            '/[{}]/',
            substr($chunk, $finally + strlen('} finally {'), $cleanup - $finally - strlen('} finally {')),
            'that line sits directly in the finally block'
        );
        $call = strpos($chunk, 'await applyFinishedState(board, prior || next)');
        $this->assertNotFalse($call);
        $this->assertGreaterThan($cleanup, $call, 'the call is in the finally block');
        $this->assertSame($call, strrpos($chunk, 'await applyFinishedState('), 'and it is the only awaited call');
        $this->assertSame(1, substr_count($chunk, 'applyFinishedState('), 'the only call of any kind');
        $release = strpos($chunk, 'G._liveRoundPlaybackActive = false;', $cleanup);
        $this->assertNotFalse($release);
        $this->assertLessThan($call, $release, 'the runner flags are cleared before the hand-over');
        // G.gameState says nothing about whether the finish was applied: the verdict and the
        // post-judge storage exits can both make the finished board current first.
        $this->assertStringNotContainsString("G.gameState?.status !== 'finished'", $chunk);
        // "A finish is already running" comes from applyFinishedState's own count: the runner raises
        // the finish flag itself while it plays the last verdict.
        $this->assertStringContainsString('&& !finishApplyRunning', $chunk);
        // The last verdict is played with the poll gate kept out, before the runner lets go.
        $hold = strrpos(substr($chunk, 0, $finally), 'holdShowForFinish(board);');
        $this->assertNotFalse($hold, 'the hold is raised before the finally block');
        $verdict = strpos($chunk, 'await ensureLiveRoundJudgeResultsPresented(prior || next, board, myId);', $hold);
        $this->assertNotFalse($verdict);
        $this->assertLessThan($finally, $verdict, 'and the verdict of a finished match is played under it');
        // A finished board that belongs to the finish path closes the show panel, also when a
        // finish is already being applied: that finish is waiting for the panel to go away.
        $this->assertMatchesRegularExpression(
            '/if \(finishForApply\s*\|\|\s*!stage\b[^{]*\{\s*if \(G\._perfSpectacleActive\) perfCloseSpectacle\(\);/',
            substr($chunk, $cleanup)
        );
    }

    /**
     * A show panel left up on a beat this client confirmed, and the safety nets around a match
     * that ends inside the Live show. Each of these is run in
     * testLiveShowRunnerHandsAFinishedMatchOverOnce; the pins here are for a machine without node.
     */
    public function testLeftoverShowPanelAndFinishSafetyNets(): void
    {
        $spec = $this->read('client/js/spectacle.js');
        // One test for "the panel is up and nothing is running behind it", used by both files.
        $helper = $this->between($spec, "\nfunction liveShowPanelLeftOver(", "\nasync function maybePlayFinalLiveRoundPresentation(");
        foreach ([
            '!!G._perfSpectacleActive',
            '!G._liveSpectacleGateRunning',
            '!G._liveRoundPlaybackActive',
            '!G._liveShowRunnerActive',
            '!directorActive',
        ] as $needle) {
            $this->assertStringContainsString($needle, $helper, $needle);
        }
        // "Not animating, unless the caller says the flag is its own": either spelling of it.
        $this->assertMatchesRegularExpression(
            '/&&\s*(?:!\(\s*G\.animating\s*&&\s*!opts\.callerHoldsAnimating\s*\)|\(\s*!G\.animating\s*\|\|\s*(?:!!)?opts\.callerHoldsAnimating\s*\))\s*;/',
            $helper,
            'an animation that is not the caller\'s own means the panel is not left over'
        );
        $final = $this->between($spec, "\nasync function maybePlayFinalLiveRoundPresentation(", "\nfunction syncLogAfterLivePresentation(");
        $this->assertMatchesRegularExpression(
            '/^\s*async function maybePlayFinalLiveRoundPresentation\(prev, next, newEntries, opts = \{\}\) \{/',
            $final
        );
        $this->assertMatchesRegularExpression(
            '/const leftoverPanelOnly = liveShowPanelLeftOver\(\{\s*callerHoldsAnimating: !!opts\.callerHoldsAnimating,?\s*\}\);/',
            $final
        );
        // A leftover panel gets the verdict at once; anything really running is still waited for.
        $leftover = strpos($final, 'if (leftoverPanelOnly) {');
        $verdict = strpos($final, 'await ensureLiveRoundJudgeResultsPresented(prev, next, G.playerId);');
        $wait = strpos($final, 'settled = await waitForLivePresentationIdle(15000);');
        $this->assertNotFalse($leftover);
        $this->assertNotFalse($verdict);
        $this->assertNotFalse($wait);
        $this->assertLessThan($verdict, $leftover);
        $this->assertLessThan($wait, $verdict, 'the wait is the other branch');

        $apply = $this->read('client/js/state-apply.js');
        $finish = $this->between(
            $apply,
            'global.applyFinishedState = async function applyFinishedState(s, prev) {',
            'async function applyStateUpdateInner(s) {'
        );
        // Resigned match: the leftover panel is closed before each 12 s idle wait (spectator, player).
        $this->assertMatchesRegularExpression(
            '/const closeLeftOverShowPanel = \(\) => \{\s*if \(typeof liveShowPanelLeftOver === \'function\' && liveShowPanelLeftOver\(\)\s*&& typeof perfCloseSpectacle === \'function\'\) \{\s*perfCloseSpectacle\(\);/',
            $finish
        );
        $this->assertSame(2, substr_count($finish, 'await waitForLivePresentationIdle(12000)'));
        $this->assertSame(
            2,
            preg_match_all(
                '/' . $this->ifThen('!finishStillCurrent\(\)', 'return;') . '\s*closeLeftOverShowPanel\(\);\s*if \(typeof waitForLivePresentationIdle === \'function\'\) \{\s*const idle = await waitForLivePresentationIdle\(12000\);/',
                $finish
            ),
            'both branches close a leftover panel right before their idle wait'
        );
        // Ranked follow-up timer: does nothing once the player is in another room or session.
        $this->assertMatchesRegularExpression(
            '/G\._rankedFinishRecoverTimer = setTimeout\(\(\) => \{\s*' . $this->ifThen('!finishStillCurrent\(\)', 'return;')
                . '\s*G\._rankedFinishRecovering = false;\s*'
                . $this->ifThen('!G\.rematchWaiting && typeof stopPoll === \'function\'', 'stopPoll\(\);') . '\s*\}, 15000\);/',
            $finish
        );
        $this->assertMatchesRegularExpression(
            '/const finishStillCurrent = \(\) => \(\s*G\.roomId === finishRoomId && G\._gameSessionEpoch === finishEpoch\s*\);/',
            $finish
        );
        // Match watchdog: a finished board the runner holds counts as progress for the stall clock.
        $sig = $this->between($apply, 'const sig = [', "].join('|');");
        $this->assertStringContainsString('G_._finishedSeenState?.seq', $sig);
        // Both safety nets let go of a finish flag nobody owns, and only of that.
        $this->assertMatchesRegularExpression(
            '/function releaseOrphanFinishHold\(G_\) \{\s*'
                . $this->ifThen('G_ && !\(\(G_\._finishApplyInFlight \|\| 0\) > 0\)', 'G_\._finishLivePresentationActive = false;') . '\s*\}/',
            $this->code($apply)
        );
        $this->assertSame(2, preg_match_all('/^\s*releaseOrphanFinishHold\(G_\);$/m', $this->code($apply)));

        // Poll gate: no runner restart while a finished match is being presented.
        $sync = $this->code($this->read('client/js/game-sync.js'));
        $restart = strpos($sync, 'void presentServerLiveShowStage(null, G.gameState, myId);');
        $this->assertNotFalse($restart, 'the gate restarts the runner in one known place');
        $this->assertSame(1, substr_count($sync, 'presentServerLiveShowStage(null, G.gameState,'), 'and only there');
        $this->assertTrue(
            $this->insideIfWith($sync, (int) $restart, '/(?<!!)!G\._finishLivePresentationActive\b/'),
            'the restart sits inside an "if" that requires the finish flag to be down'
        );
        $this->assertTrue(
            $this->insideIfWith($sync, (int) $restart, '/guards\.shouldResumeLiveShowRunner\(G\.gameState, flags\)/'),
            'and inside the "should the runner be resumed" test'
        );
        $this->assertSame(1, substr_count($sync, 'guards.shouldResumeLiveShowRunner('), 'one restart branch, the guarded one');
    }

    /** The runner itself, run in Node against stand-ins: one finish, no self-wait, no finished board stored on the way. */
    public function testLiveShowRunnerHandsAFinishedMatchOverOnce(): void
    {
        $found = preg_split('/\R/', trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
        $node = trim((string) ($found[0] ?? ''));
        if ($node === '') {
            $this->markTestSkipped('node not available');
        }
        $script = dirname(__DIR__, 2) . '/scripts/test_live_show_finish.mjs';
        $this->assertFileExists($script);
        $lines = [];
        $status = -1;
        exec(escapeshellarg($node) . ' ' . escapeshellarg($script) . ' 2>&1', $lines, $status);
        $out = implode("\n", $lines);
        // On failure show the failing checks, not several hundred "ok" lines.
        $shown = implode("\n", array_slice(array_values(array_filter(
            $lines,
            static fn (string $l): bool => !str_starts_with($l, 'ok ')
        )), 0, 40));
        $this->assertSame(0, $status, $shown);
        $this->assertStringContainsString('all passed', $out, $shown);
        $this->assertStringNotContainsString('FAIL', $out, $shown);
    }
}
