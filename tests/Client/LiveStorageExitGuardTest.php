<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * Two long-standing Live storage display faults:
 *  - a face-down card in a sideways slot stretched the upright card back over the slot, cropping it;
 *  - cards leaving storage for the Waiting Room vanished instead of flying out, both when a performer's
 *    Member cards are discarded as their Live Start begins and when nobody played a Live card (the
 *    stuck-presentation heals aborted that round while it was still playing).
 */
final class LiveStorageExitGuardTest extends TestCase
{
    private function src(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel));
    }

    public function testFaceDownStorageCardShowsTheWholeBackTurnedSideways(): void
    {
        $html = $this->src('index.html');
        $this->assertStringContainsString('function appendLiveFacedownBack(parent) {', $html);
        $this->assertStringContainsString("wrap.className = 'live-facedown-rot';", $html);

        $render = $this->src('client/js/board-render.js');
        $this->assertStringContainsString('appendLiveFacedownBack(backFace);', $render);
        $this->assertStringNotContainsString('appendCardBack(backFace, { landscapeFrame: false });', $render);
        $this->assertStringContainsString('appendLiveFacedownBack(backFace);', $this->src('client/js/spectacle.js'));

        // index.html links shell-all.css; board.css is the edit copy and must match.
        foreach (['client/css/shell-all.css', 'client/css/board.css'] as $file) {
            $css = $this->src($file);
            $this->assertMatchesRegularExpression(
                '/\.live-storage-facedown \.live-facedown-rot\{[^}]*rotate\(-90deg\)!important/',
                $css,
                $file
            );
            $this->assertMatchesRegularExpression(
                '/\.live-slot-wrap\.opp [^{]*\.live-facedown-rot\{\s*transform:translate\(-50%, -50%\) rotate\(90deg\)!important/',
                $css,
                $file
            );
            // The card keeps its own shape where the slot is not 88:63 (phone board).
            $this->assertStringContainsString('width:min(100cqh, calc(100cqw * 63 / 88))!important;', $css, $file);
        }
    }

    public function testMemberCardsDiscardedAtLiveStartFlyOutBeforeTheBoardIsRepainted(): void
    {
        $spectacle = $this->src('client/js/spectacle.js');
        $start = strpos($spectacle, 'async function playLiveShowEarlyStorageExits(prior, board, myId) {');
        $this->assertNotFalse($start);
        $body = substr($spectacle, $start, strpos($spectacle, "\n}\n", $start) - $start);
        // Stages that own their exits after the verdict are left alone.
        $this->assertStringContainsString("['outcomes', 'judge', 'done'].includes(stage)", $body);
        $this->assertStringContainsString('playLiveStorageWrDiscards(prior, board, myId, { skipInitialRender: true })', $body);
        // A second caller waits for the flights; it must not go on to paint the slots empty.
        $this->assertStringContainsString('await G._liveShowEarlyExitPromise;', $body);

        $runner = strpos($spectacle, 'await playLiveShowEarlyStorageExits(prior, board, myId);');
        $this->assertNotFalse($runner);
        $paint = strpos($spectacle, 'holdLiveShowStorageBeforeOutcomePaint(prior, board);', $runner);
        $this->assertNotFalse($paint, 'the runner must fly the cards out before its repaint');

        $apply = $this->src('client/js/state-apply.js');
        $early = strpos($apply, 'await playLiveShowEarlyStorageExits(prev, s, G.playerId);');
        $this->assertNotFalse($early);
        $this->assertGreaterThan($early, strpos($apply, 'commitServerBoardToUi(s);', $early));
    }

    public function testAnEmptyLiveRoundIsNotAbortedWhileItIsStillPlaying(): void
    {
        $spectacle = $this->src('client/js/spectacle.js');
        $this->assertStringContainsString('if (emptyRoundHoldOwned) G._emptyLiveRoundHoldUntil = Date.now() + 20000;', $spectacle);
        $this->assertStringContainsString('if (emptyRoundHoldOwned) G._emptyLiveRoundHoldUntil = 0;', $spectacle);
        // Live cards dumped by a cannot-live effect fly out with the Member cards.
        $this->assertStringContainsString(
            'if (revealBoard && collectLiveStorageWrDiscards(revealBoard, next).length) {',
            $spectacle
        );

        $html = $this->src('index.html');
        $this->assertMatchesRegularExpression(
            '/function releaseStuckPresentation\(opts = \{\}\) \{\n(?:\s*\/\/[^\n]*\n)*\s*if \(!opts\.forceCloseLiveShow && \(G\._emptyLiveRoundHoldUntil \|\| 0\) > Date\.now\(\)\) return;/',
            $html
        );

        $sync = $this->src('client/js/game-sync.js');
        $this->assertStringContainsString('const emptyRoundPresenting = (G._emptyLiveRoundHoldUntil || 0) > Date.now();', $sync);
        $this->assertStringContainsString('&& !emptyRoundPresenting) {', $sync);

        $apply = $this->src('client/js/state-apply.js');
        $this->assertStringContainsString('if (guards && !emptyRoundPlaying && !tutorialOwesLiveShow(s)', $apply);
        $this->assertStringContainsString('&& !((G._emptyLiveRoundHoldUntil || 0) > Date.now())', $apply);
    }

    public function testAStorageCardStillOnTheMatFliesOutEvenWhenItsPileWasAlreadyPainted(): void
    {
        // The next turn can arrive while the results are still on screen: the board is then
        // painted from it, so the card is in its Success pile / Waiting Room and in storage.
        $html = $this->src('index.html');
        $this->assertStringContainsString('function liveStorageSourceCardEl(m, myId) {', $html);
        $this->assertStringContainsString(
            'if (isLiveStorageExit && !liveSrcEl && cardEl && domCardAtMoveLoc(cardEl, m.to, myId)) {',
            $html
        );
        $this->assertStringContainsString(
            'let fr = (liveSrcEl && cardEl && cardEl !== liveSrcEl) ? rectFromEl(liveSrcEl) : null;',
            $html
        );

        // Closing the performance screen must not wipe a storage card that still owes its flight.
        $spectacle = $this->src('client/js/spectacle.js');
        $this->assertStringContainsString(
            'sweepStaleLiveStorageFlipDom(G.gameState, G.playerId, { keepOwedExits: true });',
            $spectacle
        );
        $this->assertStringContainsString('if (owesExit(pid, cardEl)) continue;', $spectacle);
    }

    public function testALongMatchLogRebuildDoesNotSealTheEmptyRoundStillOwed(): void
    {
        // The server keeps only the newest log lines, so late in a match every update rebuilds
        // the log. Sealing the current "No Lives" turn there made its storage cards vanish.
        $html = $this->src('index.html');
        $this->assertStringContainsString('function resyncGameLogFromState(s, prev = null) {', $html);
        $this->assertStringContainsString('primeReplayEmptyLivePresentedFromLog(s, owedTurn);', $html);
        $this->assertStringContainsString('resyncGameLogFromState(next, prev);', $html);
        $this->assertStringContainsString('resyncGameLogFromState(final, prev);', $html);
        $this->assertStringContainsString(
            'if (truncated) resyncGameLogFromState(s, prev);',
            $this->src('client/js/state-apply.js')
        );
        $this->assertStringContainsString(
            'if (owedTurn != null && inTurn === owedTurn && !emptyLiveRoundAlreadyPresented(inTurn)) continue;',
            $this->src('client/js/spectacle.js')
        );
    }

    public function testAFirstRoundWithNoLivesIsNotSealedOrCancelledBeforeItIsShown(): void
    {
        // Found on turn 1 of a CPU match: the opponent set Member cards face-down, nobody had a
        // Live, and the cards vanished with no fly-out, no "No Lives" banner and no turn banner.
        $apply = $this->src('client/js/state-apply.js');
        // 1. A catch-up inside the Main phase sealed that turn's Live round, which had not begun.
        $this->assertStringContainsString('function liveRoundStillToShow(prev, next) {', $apply);
        $this->assertStringContainsString(
            'if (isMain(prev?.phase) && isMain(next?.phase) && Number(next?.turn) === Number(prev?.turn)) return true;',
            $apply
        );
        $this->assertStringContainsString('&& !liveRoundStillToShow(G.gameState, s)) {', $apply);
        // 2. The update ending the round was forced in over the opponent's last card still flying
        //    into storage; that older update finishing then cancelled the round.
        $this->assertStringContainsString('function emptyLiveRoundOwed(prev, next) {', $apply);
        $this->assertStringContainsString(
            'if (guards && !emptyRoundPlaying && !tutorialOwesLiveShow(s) && !emptyLiveRoundOwed(G.gameState, s)',
            $apply
        );
        // 3. The round's end board must never step back to the reveal playback board.
        $spectacle = $this->src('client/js/spectacle.js');
        $this->assertStringContainsString('const settledNext = pickSpectacleStateForPerf(G.gameState || next);', $spectacle);
        $this->assertStringContainsString('if ((settledNext?.seq ?? 0) >= (next?.seq ?? 0)) next = settledNext;', $spectacle);
        $this->assertStringNotContainsString("\n    next = pickSpectacleStateForPerf(G.gameState || next);", $spectacle);
    }

    public function testARoundWithNoLivesPlaysOnceAndIsNotPaintedOverOrCutShort(): void
    {
        // Found by playing many such rounds in a row against the CPU, with fast and slow answers.
        $apply = $this->src('client/js/state-apply.js');
        // 1. The same update arriving twice played the round twice at once.
        $this->assertStringContainsString(
            'if (G._emptyRoundPresentingSeq != null && (s.seq ?? 0) <= G._emptyRoundPresentingSeq) {',
            $apply
        );
        $this->assertStringContainsString('G._emptyRoundPresentingSeq = s.seq ?? 0;', $apply);
        $this->assertStringContainsString("G._emptyRoundPresentingSeq = null;\n        G._animHideIids = null;", $apply);
        // 2. The CPU's next action flushed the queued next-turn board over the round.
        $this->assertStringContainsString(
            'if (G._emptyRoundPresentingSeq != null && (G._emptyLiveRoundHoldUntil || 0) > Date.now()) return;',
            $apply
        );
        // 3. The second forced-apply route skipped the "round still owed" check.
        $this->assertStringContainsString("&& !emptyLiveRoundOwed(G.gameState, next)\n", $apply);
        // 4. An older live_set update must not cancel the round being shown.
        $this->assertStringContainsString(
            '(s.seq ?? 0) < Math.max(G.lastSeq ?? 0, G._emptyRoundPresentingSeq ?? 0);',
            $apply
        );
        // 5. The stuck-presentation heals stand down while the round is shown.
        $this->assertStringContainsString("'skip post-Live abort: empty round still showing'", $apply);
        $this->assertStringContainsString(
            'if (postLiveBusy && !emptyRoundShowing && !serverLiveShowInFlight && !tutorialHoldsShow',
            $this->src('client/js/game-sync.js')
        );
        $html = $this->src('index.html');
        $this->assertMatchesRegularExpression(
            '/function cpuHumanTurnInputBlocked\(s\) \{[^}]*?if \(\(G\._emptyLiveRoundHoldUntil \|\| 0\) > Date\.now\(\)\) return false;/s',
            $html
        );
    }

    public function testARoundWithNoLivesShowsItsBannersOnceAndInOrder(): void
    {
        $spectacle = $this->src('client/js/spectacle.js');
        // "No Lives played this turn" was dropped by the gate that keeps phase banners out of a round.
        $this->assertStringContainsString("if (isMainOrTurn && !isPerfSplash && key !== 'splash.noLives') {", $spectacle);
        // The Main phase banner was marked as shown while it was being dropped, so it never came.
        $this->assertStringContainsString('G._emptyRoundMainBannerOwed = true;', $spectacle);
        $this->assertMatchesRegularExpression(
            '/queueTurnBeginBannerForState\(next\);\s*queuedTurnBegin = true;\s*\}\s*if \(G\._emptyRoundMainBannerOwed\) \{/s',
            $spectacle
        );
        // "Turn N" could be queued by two routes for one turn.
        $this->assertStringContainsString("if (opts.titleKey === 'splash.turn' && opts.titleVars?.turn != null) {", $spectacle);
        $this->assertStringContainsString("'skip repeated turn splash'", $spectacle);
    }

    public function testAnOpponentMemberPlayedFromHandNeverStaysOnItsBack(): void
    {
        // Found in a Tour match: a Member played by Baton Touch stayed face-down on the Stage
        // (the flip was cancelled by the round that had just ended) and vanished under the pointer.
        $html = $this->src('index.html');
        $this->assertStringContainsString('settleOnAbort = false', $html);
        $this->assertStringContainsString(
            "if (settleOnAbort && cardEl.isConnected && !cardEl.classList.contains('revealed')) {",
            $html
        );
        $this->assertStringContainsString('settleOnAbort: true', $this->src('client/js/spectacle.js'));
        $render = $this->src('client/js/board-render.js');
        $this->assertStringContainsString('const flipNeverRan = ', $render);
        $this->assertStringContainsString("existing.classList.contains('revealed') || flipNeverRan);", $render);
        $this->assertStringContainsString('d.dataset.flipAt = String(Date.now());', $render);
    }

    public function testACardChangedForATourKeepsItsBadgeIconSmallInHand(): void
    {
        // A hand card sizes every image inside it to the whole card; the badge icon filled half of it.
        $css = $this->src('client/css/tour-mode.css');
        $this->assertStringContainsString('.tour-mod-ico{width:14px!important;height:14px!important;', $css);
        $this->assertStringContainsString('.tour-mods--board .tour-mod-ico{width:11px!important;height:11px!important}', $css);
        $this->assertMatchesRegularExpression(
            '/\.hcard:not\(\.card-live-hand\) img\{width:100%;height:100%/',
            $this->src('client/css/shell-all.css')
        );
    }

    /**
     * The back shown while a storage card flips must lie exactly as the face-down card did
     * (whole back, turned 90deg). It used to be rebuilt another way round the moment the flip
     * started, so the card visibly turned before flipping.
     */
    public function testTheFlipStartsFromTheSameBackTheFaceDownCardShowed(): void
    {
        $html = $this->src('index.html');
        $this->assertSame(1, preg_match('/function buildLiveStorageFlipInner\(card\) \{(.*?)\n\}/s', $html, $m));
        $this->assertStringContainsString('appendLiveFacedownBack(backFace)', $m[1], 'the flip back is the face-down back');
        $this->assertStringContainsString("backFace.classList.add('live-flip-back--spun')", $m[1], 'a Member on a turned shell fills it');
        $this->assertStringNotContainsString('appendFlipBackFill(backFace, card)', $m[1], 'the old back (turned its own way) is gone');
        foreach (['client/css/shell-all.css', 'client/css/board.css'] as $css) {
            $c = $this->src($css);
            $this->assertStringContainsString('.lcard.live-card.live-storage-flip .live-flip-back > .live-facedown-rot{', $c, $css);
            $this->assertStringContainsString('.live-slot-wrap.opp .lcard.live-card.live-storage-flip .live-flip-back > .live-facedown-rot{', $c, $css);
            $this->assertStringContainsString('.live-flip-back--spun > .card-back-fill{transform:rotate(180deg)}', $c, $css);
        }
    }

    /**
     * A round where nothing was set must not bring back Members cleared on earlier turns: the
     * look-back for "storage to Waiting Room" moves stays inside the turn being shown.
     */
    public function testARoundWithNothingSetDoesNotBringBackCardsOfEarlierTurns(): void
    {
        $js = $this->src('client/js/spectacle.js');
        $this->assertSame(1, preg_match('/function buildEmptyLiveWrPlayback\(prev, next\) \{(.*?)\n\}/s', $js, $m));
        $this->assertStringContainsString('if (inTurn === showTurn) ofTurn.push(e);', $m[1]);
        $this->assertStringNotContainsString("anims = (next.log || []).flatMap(e => e.anim || [])", $m[1], 'the whole match log is not searched');
    }

    /**
     * While a round with no Lives is shown nothing else paints a newer board over it: not a
     * catch-up that was overtaken, not another update, not the action's own safety repaint.
     */
    public function testNothingPaintsTheNextBoardOverARoundWithNoLives(): void
    {
        $js = $this->src('client/js/spectacle.js');
        $this->assertStringContainsString('function emptyLiveRoundOwnsBoard() {', $js);
        $apply = $this->src('client/js/state-apply.js');
        $at = strpos($apply, 'async function applyStateUpdateInner(s) {');
        $this->assertNotFalse($at);
        $head = substr($apply, $at, 1800);
        $this->assertStringContainsString('emptyLiveRoundOwnsBoard()', $head, 'an update is held at the door');
        $this->assertStringContainsString("s?.status !== 'finished'", $head, 'the end of the match is never held');
        $this->assertStringContainsString('global.enqueuePendingState(s);', $head, 'a newer update waits, it is not lost');
        $html = $this->src('index.html');
        $this->assertMatchesRegularExpression(
            '/if \(isPresentationSuperseded\(\) \|\| isLogSyncSuperseded\(syncEpoch\)\) \{[^}]*?emptyLiveRoundOwnsBoard\(\)\) return;/s',
            $html,
            'an overtaken catch-up does not paint'
        );
        $this->assertStringContainsString('!G.animating && !emptyRoundPlaying && G.gameState', $html, 'the safety repaint stands down');
    }

    /**
     * Cards just laid into my storage stay there until the server is told, and a card the
     * server reveals without a reveal step flips instead of being swapped for its face.
     */
    public function testJustPlacedCardsStayAndASkippedRevealStillFlips(): void
    {
        $js = $this->src('client/js/board-render.js');
        $this->assertStringContainsString('G._liveSetLockPid === pid && isLiveSetPhase(s?.phase)', $js);
        $this->assertStringContainsString('function playLiveStorageCatchupFlip(cardEl, card, prefix, slotIndex) {', $js);
        $this->assertStringContainsString('if (liveStorageCatchupFlipRunning(existingCard)) continue;', $js);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $js);
        $this->assertStringContainsString(
            'liveStorageCatchupFlipRunning(cardEl)) return false;',
            $this->src('client/js/spectacle.js'),
            'a running catch-up flip is not snapped to its face'
        );
    }
}
