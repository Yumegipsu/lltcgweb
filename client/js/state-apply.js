/**
 * TCG state apply pipeline — onState gate, applyStateUpdate, pending queue.
 */
(function (global) {
  'use strict';

  function isReplayViewingState(s) {
    return !!(s && ((s.mode || '') === 'replay_view' || s.replay))
      || (typeof global.isReplayViewing === 'function' && global.isReplayViewing());
  }

  function replayStepDelta(prev, next) {
    const prevStep = prev?.replay?.step;
    const nextStep = next?.replay?.step ?? G.replayStep;
    if (typeof prevStep === 'number' && typeof nextStep === 'number') return nextStep - prevStep;
    return null;
  }

  function primeReplaySnapshotPresentationContext(s) {
    if (typeof clearPerfSpectacleDoneStorage === 'function') clearPerfSpectacleDoneStorage();
    if (typeof primePerfSpectacleDoneKeysFromLog === 'function') primePerfSpectacleDoneKeysFromLog(s);
    if (typeof primeReplayEmptyLivePresentedFromLog === 'function') {
      primeReplayEmptyLivePresentedFromLog(s);
    }
    if (typeof clearPhaseBannerShownKeys === 'function') clearPhaseBannerShownKeys();
    // Scrub lands mid-match: treat the current phase splash as already shown so the
    // next +1 step does not re-fire Main/Live splash for the same turn/phase.
    if (typeof markPhaseBannerShownForState === 'function') markPhaseBannerShownForState(s);
    G._announceBaseline = (s?.log || []).length;
    G._prevLogLen = (s?.log || []).length;
    G._lastPhase = s?.phase ?? null;
    G._deferPerfSpectaclePrev = null;
    G._livePostRevealBoard = null;
    G._liveStorageOutcomePending = false;
    G._liveStorageOutcomesPlayedKey = null;
    G._liveStorageOutcomesPlayedBluffKey = null;
    G._liveStorageOutcomesPlayedLiveKey = null;
    G._liveShowPlayedIids = null;
    if (typeof resetMovementLedger === 'function') resetMovementLedger();
    G._liveRoundPlaybackActive = false;
    G._liveRoundPostSpectacleReady = false;
    G._liveSpectacleGateRunning = false;
    G._postSpectacleSplashPause = false;
    if (typeof resyncGameLogFromState === 'function') resyncGameLogFromState(s);
  }

  function applyReplaySnapshot(s) {
    G._lastAppliedAt = Date.now();
    G._pendingStateQueue = [];
    G._promptSubmitKey = null;
    G._resolvePromptSentKey = null;
    G.lastSeq = s?.seq ?? G.lastSeq;
    G.playerId = G.isSpectator
      ? ((G.spectatorViewAs === 'p1' || G.spectatorViewAs === 'p2') ? G.spectatorViewAs : (s.view_as || 'p1'))
      : (s.my_id || G.playerId);
    if (typeof applyReplayStateFromPoll === 'function') applyReplayStateFromPoll(s);
    if (document.querySelector('.screen.active')?.id !== 'screen-game') showScr('game');
    if (typeof dismissAllGameplayOverlays === 'function') dismissAllGameplayOverlays();
    const recType = (typeof replayActionTypeAtStep === 'function')
      ? replayActionTypeAtStep(s?.replay?.step ?? G.replayStep)
      : '';
    const coinStep = typeof replayShouldShowCoinOverlay === 'function'
      ? replayShouldShowCoinOverlay(s?.replay?.step ?? G.replayStep, s)
      : (recType === 'ack_coin_flip'
        || (recType === 'choose_first_player' && s?.phase === 'coin_flip')
        || (!recType && s?.phase === 'coin_flip'));
    if (!coinStep && typeof resetCoinFlipPresentation === 'function') {
      resetCoinFlipPresentation();
    }
    primeReplaySnapshotPresentationContext(s);
    G.gameState = s;
    renderGame(s, { skipPrompt: true });
    G._presentationAborted = false;
    G._replayLastAppliedStep = s?.replay?.step ?? G.replayStep;
    if (typeof syncReplayPromptReadOnlyUi === 'function') syncReplayPromptReadOnlyUi(true);
    if (typeof syncReplayControlBar === 'function') syncReplayControlBar();
  }

  async function applyReplayStateUpdate(prev, s) {
    const delta = replayStepDelta(prev, s);
    const setupPhase = (prev?.phase === 'coin_flip' || prev?.phase === 'setup'
      || s?.phase === 'coin_flip' || s?.phase === 'setup');
    const scrub = !prev || G._replaySeekWasScrub || delta == null || delta !== 1 || setupPhase;
    if (typeof abortGameplayPresentation === 'function') {
      // Soft forward keeps coin/mull overlays and avoids wiping a banner only to
      // re-queue the same Main Phase splash on the next live→main mis-detect.
      // Coin/mulligan setup still snapshots so each step matches the recorded overlay.
      abortGameplayPresentation(scrub ? {} : { softReplayForward: true, skipAbortFlag: true });
    }
    if (scrub) {
      applyReplaySnapshot(s);
      G._replaySeekWasScrub = false;
      return;
    }
    G._replayForwardApply = true;
    G._presentationAborted = false;
    try {
      if (typeof holdLivePolls === 'function') holdLivePolls();
      await global.applyStateUpdate(s);
      // Replay steps are discrete — always land on the sought server board so the
      // next +1 does not treat a stale live_* board as prev (Main Phase loop).
      if (s && (G.gameState?.seq ?? 0) <= (s.seq ?? 0)) {
        const phaseDesync = G.gameState && G.gameState.phase !== s.phase;
        const turnDesync = G.gameState && G.gameState.active_player !== s.active_player;
        if (!G.gameState || phaseDesync || turnDesync || (G.gameState.seq ?? 0) < (s.seq ?? 0)) {
          G.gameState = s;
          renderGame(s, { skipPrompt: true });
        }
      }
    } finally {
      G._replayForwardApply = false;
      G._replayLastAppliedStep = s?.replay?.step ?? G.replayStep;
      G._replaySeekWasScrub = false;
      if (typeof releaseLivePolls === 'function') releaseLivePolls();
      if (typeof syncReplayPromptReadOnlyUi === 'function') syncReplayPromptReadOnlyUi(true);
      if (typeof syncReplayControlBar === 'function') syncReplayControlBar();
    }
  }

  function presentationFlagsFromG() {
    return {
      animating: !!G.animating,
      perfSpectacle: !!G._perfSpectacleActive,
      heartCheckHold: !!G._perfHeartCheckHold,
      spectacleGate: !!G._liveSpectacleGateRunning,
      liveRoundPlayback: !!G._liveRoundPlaybackActive,
      liveShowRunner: !!G._liveShowRunnerActive,
      logSync: !!G._logSyncInFlight,
      directorActive: typeof LiveRoundDirector !== 'undefined' && !!LiveRoundDirector.active,
      postSpectacleReady: !!G._liveRoundPostSpectacleReady,
      isSpectator: !!G.isSpectator,
    };
  }

  /**
   * Tutorial rooms resolve a whole Performance in one update. Force-applying that update
   * over a running animation would skip the show the tutorial is about to explain.
   */
  function tutorialOwesLiveShow(next) {
    if (!G.isTutorial || !G.tutorialLive) return false;
    try {
      return typeof liveSpectaclePendingForTransition === 'function'
        && !!liveSpectaclePendingForTransition(G.gameState, next);
    } catch (_) { return false; }
  }

  /**
   * True when sealing would hide a Live round the player has not seen yet:
   * - the Main phase of a turn comes before that turn's Live round, so a catch-up inside it
   *   (a card played while an animation ran) has no round to seal. Sealing there made the
   *   round end later with no fly-out and no banners;
   * - a round nobody played a Live in still owes its "No Lives" banner, the cards flying to
   *   the Waiting Room and the next turn's banner. It is short and time-boxed, so it runs.
   */
  function liveRoundStillToShow(prev, next) {
    try {
      const isMain = (ph) => typeof isMainOrActivePhase === 'function' && isMainOrActivePhase(ph);
      if (isMain(prev?.phase) && isMain(next?.phase) && Number(next?.turn) === Number(prev?.turn)) return true;
    } catch (_) { /* fall through */ }
    return emptyLiveRoundOwed(prev, next);
  }

  /** This update ends a round nobody played a Live in, and that round has not been shown. */
  function emptyLiveRoundOwed(prev, next) {
    try {
      return !!prev && !!next && typeof shouldPresentEmptyLiveRound === 'function'
        && !!shouldPresentEmptyLiveRound(prev, next);
    } catch (_) { return false; }
  }

  function applyTurnAdvanceNow(s) {
    TCG_DEBUG.warn('state', 'apply turn-advance despite presentation hold', {
      seq: s.seq,
      from: G.gameState?.phase,
      to: s.phase,
      active: s.active_player,
      actionEpoch: G._actionApplyEpoch || null,
    });
    G._pendingStateQueue = (G._pendingStateQueue || []).filter(st => (st.seq ?? 0) > (s.seq ?? 0));
    if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active) {
      LiveRoundDirector.abort('turn-advance');
    }
    // Force-apply must not leave an old picker open while the new board paints.
    // Never clear _lastResolvedPromptKey — that reopened answered skills.
    if (typeof global.dismissLocalPromptChrome === 'function') {
      global.dismissLocalPromptChrome('turn-advance');
    } else {
      G._promptSubmitKey = null;
      G._resolvePromptSentKey = null;
      G._lastSurfacedPromptKey = null;
      if (typeof clearDeferredPromptState === 'function') {
        clearDeferredPromptState({ skipBannerRefresh: true });
      }
    }
    // Clear leftover Checking hearts / empty-LIVE chrome that pinned End Main.
    if (typeof perfClearHeartCheckHold === 'function') perfClearHeartCheckHold();
    else G._perfHeartCheckHold = false;
    if (typeof perfCloseSpectacle === 'function' && G._perfSpectacleActive) {
      perfCloseSpectacle();
    } else {
      G._perfSpectacleActive = false;
    }
    // Seal empty-LIVE / spectacle so applyStateUpdate cannot re-present the gap.
    // Not while the round is still being set (lock-in snapshots are live_set -> live_set):
    // sealing there marked the turn as shown before its Performance ever ran.
    if (typeof markEmptyLiveRoundPresented === 'function' && G.gameState && s.phase !== 'live_set'
        && !liveRoundStillToShow(G.gameState, s)) {
      try { markEmptyLiveRoundPresented(G.gameState, s); } catch (_) { /* ignore */ }
    }
    G.animating = false;
    G._liveRoundPlaybackActive = false;
    G._liveSpectacleGateRunning = false;
    G._liveShowRunnerActive = false;
    G._presentationAborted = false;
    if (typeof dropStaleLiveRoundPlaybackBoards === 'function') {
      dropStaleLiveRoundPlaybackBoards('turn-advance');
    }
    G._animHideIids = null;
    G._logSyncInFlight = false;
    if (typeof clearHandArrivingFlags === 'function') clearHandArrivingFlags();
    if (G._livePollHold && typeof releaseLivePolls === 'function') releaseLivePolls();
    return applyStateUpdate(s);
  }

  /**
   * Expand get_state log deltas onto the client log before apply.
   * Server may send log_mode=delta with only new rows (since_log_id).
   * Dedupes by entry.id so overlapping deltas / mid-playback prev never
   * inflate the log and trigger a full historical re-flight (#182).
   */
  function logMaxId(log) {
    let max = 0;
    for (let i = 0; i < log.length; i++) {
      const id = Number(log[i]?.id);
      if (Number.isFinite(id) && id > max) max = id;
    }
    return max;
  }

  function hydrateIncomingLog(s) {
    if (!s || typeof s !== 'object' || s.unchanged || s.error) return s;
    const mode = s.log_mode || 'full';
    if (mode === 'delta') {
      const boardLog = Array.isArray(G.gameState?.log) ? G.gameState.log : [];
      // G.gameState can briefly be an older playback board (Live reveal, deferred layout).
      // A delta starts after G.lastLogId, so stitching it onto that shorter log leaves a hole
      // (the Performance markers went missing and the show was skipped). Merge onto the last
      // hydrated log for this room whenever it reaches further than the board's.
      const kept = G._hydratedLog;
      const keptLog = (kept && kept.room === G.roomId && Array.isArray(kept.log)) ? kept.log : null;
      // lastLogId resets with each new match, so a kept log beyond it is from an earlier one.
      const keptMax = keptLog ? logMaxId(keptLog) : 0;
      const prev = (keptLog && keptMax > logMaxId(boardLog) && keptMax <= (Number(G.lastLogId) || 0))
        ? keptLog : boardLog;
      const delta = Array.isArray(s.log) ? s.log : [];
      const seen = new Set();
      const merged = [];
      const pushUnique = (e) => {
        const id = Number(e?.id);
        if (Number.isFinite(id) && id > 0) {
          if (seen.has(id)) return;
          seen.add(id);
        }
        merged.push(e);
      };
      for (let i = 0; i < prev.length; i++) pushUnique(prev[i]);
      for (let i = 0; i < delta.length; i++) pushUnique(delta[i]);
      let out = merged;
      if (out.length > 500) out = out.slice(-500);
      s = { ...s, log: out, log_mode: 'full' };
    }
    if (Array.isArray(s.log)) G._hydratedLog = { room: G.roomId, log: s.log };
    const lid = Number(s.log_id);
    if (Number.isFinite(lid) && lid > 0) {
      G.lastLogId = Math.max(Number(G.lastLogId) || 0, lid);
    } else if (Array.isArray(s.log)) {
      let max = Number(G.lastLogId) || 0;
      for (let i = 0; i < s.log.length; i++) {
        const id = Number(s.log[i]?.id);
        if (Number.isFinite(id) && id > max) max = id;
      }
      G.lastLogId = max;
    }
    return s;
  }
  global.hydrateIncomingLog = hydrateIncomingLog;

  /**
   * Entries that arrived after `prev` for log-sync animation.
   * After a truncation resync the DOM already has the full body — return [].
   * Prefer id alignment so a mid-playback prev.log length does not mis-slice.
   */
  function sliceNewLogEntriesForAnim(prev, next, truncated) {
    const nextLog = Array.isArray(next?.log) ? next.log : [];
    if (truncated) return [];
    if (!nextLog.length) return [];
    if (!prev?.log?.length) return nextLog.slice();
    let lastId = null;
    for (let i = prev.log.length - 1; i >= 0; i--) {
      const id = Number(prev.log[i]?.id);
      if (Number.isFinite(id) && id > 0) {
        lastId = id;
        break;
      }
    }
    if (lastId != null) {
      const idx = nextLog.findIndex(e => Number(e?.id) === lastId);
      if (idx >= 0) return nextLog.slice(idx + 1);
      // Cannot align ids (rare) — avoid replaying the whole history.
      return [];
    }
    return nextLog.slice(prev.log.length);
  }
  global.sliceNewLogEntriesForAnim = sliceNewLogEntriesForAnim;

  global.onState = function onState(s) {
    if (G.isTutorial && !G.tutorialLive) return;
    if (typeof global.tcgNormalizeZoneLists === 'function' && s?.players) {
      global.tcgNormalizeZoneLists(s.players.p1);
      global.tcgNormalizeZoneLists(s.players.p2);
    }
    s = hydrateIncomingLog(s);
    // Keep reconnect credentials fresh while the match is live, and through the
    // finished win/loss overlay so refresh can restore that screen.
    if (!G.isSpectator && G.roomId && G.token && s
        && typeof global.saveActiveGameSession === 'function') {
      const now = Date.now();
      if (!G._lastActiveGameSaveAt || now - G._lastActiveGameSaveAt > 5000) {
        G._lastActiveGameSaveAt = now;
        try { global.saveActiveGameSession(); } catch (e) { /* ignore */ }
      }
    }
    if (isReplayViewingState(s)) {
      if (typeof G._replaySeekAppliedStep === 'number' && s.replay) {
        const pollStep = s.replay.step ?? 0;
        if (pollStep < G._replaySeekAppliedStep) {
          TCG_DEBUG.logOnce('state', `replay-stale:${pollStep}`, 'skip stale replay poll', {
            pollStep,
            applied: G._replaySeekAppliedStep,
          });
          return;
        }
      }
      if (G._replaySeekInFlight && s.replay) {
        const pollStep = s.replay.step ?? 0;
        const target = G._replaySeekTarget ?? G.replayStep;
        if (pollStep < target) {
          TCG_DEBUG.logOnce('state', `replay-inflight:${pollStep}`, 'skip replay poll during seek', {
            pollStep,
            target,
          });
          return;
        }
      }
      TCG_DEBUG.log('state', 'apply replay snapshot', TCG_DEBUG.snap(s));
      return applyStateUpdate(s);
    }
    if(s.seq<=G.lastSeq && G.gameState) {
      const delayedSpec = !!(G.isSpectator && (s.spectate_stream_delayed || s.spectate_stream_waiting));
      const boardSeq = G.gameState.seq ?? 0;
      const incomingSeq = s.seq ?? 0;
      // applyStateUpdate bumps lastSeq before log-sync commits the board. Do not treat
      // that window as "already applied" or the client stays stale until a full refresh.
      if (boardSeq < incomingSeq) {
        TCG_DEBUG.warn('state', 'catch-up: board behind lastSeq', {
          boardSeq,
          last: G.lastSeq,
          incoming: incomingSeq,
        });
      } else {
        const sameBoard = (incomingSeq === boardSeq)
          && !!s.spectate_stream_waiting === !!G.gameState.spectate_stream_waiting;
        if (!delayedSpec || sameBoard) {
          TCG_DEBUG.logOnce('state', `stale:${s.seq}`, 'skip stale', { incoming: s.seq, last: G.lastSeq });
          if (typeof tryFlushSpectacleRecovery === 'function') tryFlushSpectacleRecovery();
          return;
        }
      }
    }
    // Same seq already mid-apply (lastSeq not bumped until paint) — do not re-enter.
    if (G._applyInFlightSeq != null && (s.seq ?? 0) <= G._applyInFlightSeq
        && (G.gameState?.seq ?? 0) < (s.seq ?? 0)) {
      enqueuePendingState(s);
      return;
    }
    if (G._applyInFlightSeq != null && (s.seq ?? 0) <= G._applyInFlightSeq
        && (G.gameState?.seq ?? 0) >= (s.seq ?? 0)) {
      return;
    }
    // Spectators use the same queue/apply path as players so LIVE reveal + Performance
    // spectacle can run. Do not force-clear animating / poll hold here.
    if (G.isSpectator) clearPvPWatchdog();
    if (s.status === 'finished') {
      clearPvPWatchdog();
      // Persist signed-in players' Recent Matches entry as soon as the finished
      // server state arrives. Final spectacle or win-overlay presentation must not
      // be able to prevent replay autosave.
      if (!G.isSpectator && typeof global.autosaveFinishedReplay === 'function') {
        void global.autosaveFinishedReplay({ toast: false });
      }
      // Rematch votes bump seq while both sides stay on finished — sync UI without
      // replaying triumph / re-opening the win flow from scratch.
      if (G.rematchWaiting && G.gameState?.status === 'finished') {
        if ((s.seq ?? 0) < (G.lastSeq ?? 0)) return;
        G.lastSeq = s.seq;
        G.gameState = s;
        if (typeof global.syncWinRematchUi === 'function') global.syncWinRematchUi(s);
        return;
      }
      // Ranked post-finish recover polls (#181): refresh applied/PR without replaying win UI.
      if (G._rankedFinishRecovering && G.gameState?.status === 'finished') {
        if ((s.seq ?? 0) < (G.lastSeq ?? 0)) return;
        const rankedWasApplied = !!G.gameState?.ranked?.applied;
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        G.gameState = s;
        if (s.ranked?.applied) {
          G._rankedFinishRecovering = false;
          clearTimeout(G._rankedFinishRecoverTimer);
          if (typeof stopPoll === 'function') stopPoll();
          // The win screen can be built from a board that has no ranked result yet: the
          // Live show's own fetch finishes the room before the result is applied. Paint
          // the rank change and the PR pack line now that they are here.
          const winOpen = !!global.document?.getElementById('overlay-win')?.classList.contains('open');
          if (!rankedWasApplied && winOpen && !G.isSpectator) {
            const myId = s.my_id || G.playerId;
            if (typeof global.syncWinRankedPrReward === 'function') {
              global.syncWinRankedPrReward(s, !!(myId && s.winner && s.winner === myId));
            }
            if (typeof global.syncWinSeasonChange === 'function') global.syncWinSeasonChange(s);
          }
        }
        return;
      }
      TCG_DEBUG.log('state', 'apply finished (immediate)', TCG_DEBUG.snap(s));
      return applyStateUpdate(s);
    }
    if (G.rematchWaiting && s.status !== 'finished') {
      G.rematchWaiting = false;
      G.rematchRequested = false;
      global.el?.('overlay-win')?.classList.remove('open');
    }
    const guards = global.LLTCG_PRESENTATION_GUARDS;
    const holdFlags = presentationFlagsFromG();
    // Only force-apply when presentation is actually holding AND the snapshot is a
    // permitted turn-advance / plain Main catch-up. Do not treat leftover chrome
    // flags alone as a reason to abort healthy skill animations.
    // An empty Live round that is still playing is not a held presentation to break:
    // let it finish (it is time-boxed) and apply this snapshot from the queue after.
    const emptyRoundPlaying = (G._emptyLiveRoundHoldUntil || 0) > Date.now();
    // Nor is a round that is about to be shown as empty: forcing it in over the opponent's
    // last card still flying into Live storage ran two updates at once, and the first one
    // finishing cancelled the round (cards gone, no banners). It waits its turn in the queue.
    if (guards && !emptyRoundPlaying && !tutorialOwesLiveShow(s) && !emptyLiveRoundOwed(G.gameState, s)
        && guards.mayForceApplyHeldSnapshot(G.gameState, s, holdFlags)
        && (G.animating || G._liveRoundPlaybackActive || G._logSyncInFlight
          || holdFlags.directorActive
          || shouldHoldStateForLocalPrompt(s))) {
      return applyTurnAdvanceNow(s);
    }
    if (shouldHoldStateForLocalPrompt(s)) {
      TCG_DEBUG.log('state', 'queue (local prompt open)', { seq: s.seq, phase: s.phase, q: (G._pendingStateQueue?.length || 0) + 1 });
      if (G.tutorialLive && typeof global.TutorialInteractive?.onIncomingState === 'function') {
        global.TutorialInteractive.onIncomingState(s, G.gameState);
      }
      enqueuePendingState(s);
      return;
    }
    if (G.animating || G._perfSpectacleActive || G._liveSpectacleGateRunning || G._liveRoundPlaybackActive
        || (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active)) {
      // Authoritative live_show cursor advances must not sit behind open chrome —
      // that freezes Win/Loss for players waiting on an opponent ack, and spectators
      // who never ack but must still observe stage_seq changes.
      const incomingShow = s?.live_show || null;
      const currentShow = G.gameState?.live_show || null;
      const liveShowCursorAdvanced = !!(
        incomingShow
        && (
          !currentShow
          || (incomingShow.stage || '') !== (currentShow.stage || '')
          || (incomingShow.stage_seq ?? 0) !== (currentShow.stage_seq ?? 0)
          || incomingShow.stage === 'done'
        )
      ) || (!!currentShow && currentShow.stage !== 'done' && !incomingShow);
      if (liveShowCursorAdvanced && !G._liveShowRunnerActive) {
        TCG_DEBUG.log('state', 'apply live_show advance during spectacle', {
          seq: s.seq,
          from: currentShow?.stage,
          to: incomingShow?.stage,
          stageSeq: incomingShow?.stage_seq,
        });
        return applyStateUpdate(s);
      }
      TCG_DEBUG.log('state', 'queue (animating)', { seq: s.seq, phase: s.phase, q: (G._pendingStateQueue?.length || 0) + 1 });
      if (G.tutorialLive && typeof global.TutorialInteractive?.onIncomingState === 'function') {
        global.TutorialInteractive.onIncomingState(s, G.gameState);
      }
      enqueuePendingState(s);
      return;
    }
    TCG_DEBUG.log('state', 'apply', TCG_DEBUG.snap(s));
    return applyStateUpdate(s);
  };

  global.applyFinishedState = async function applyFinishedState(s, prev) {
    // Own chrome teardown for the final Live results → win path. Poll finishedUnblock
    // must not force-close spectacle while this is set (#398/#399).
    // The count is how the Live show runner tells "a finish is being applied" from its
    // own use of the flag (it raises the flag while it plays the last verdict, then
    // hands the finished board over here unless a finish is already being applied).
    G._finishApplyInFlight = (G._finishApplyInFlight || 0) + 1;
    G._finishLivePresentationActive = true;
    try {
    // Drop Success-Live pick / skill overlays immediately so a late resurface cannot
    // cover the win screen after a 3rd Success (softlock until refresh).
    if (typeof global.closeM === 'function') {
      global.closeM('overlay-pick');
      global.closeM('overlay-prompt');
      global.closeM('overlay-hand-pick');
    }
    // Finish presentation awaits can outlive hub / rematch / spectate boots. If the
    // session epoch or room changed, never reopen overlay-win on the new context
    // (seen as a random resign/win screen mid-game or while spectating).
    const finishRoomId = G.roomId;
    const finishEpoch = G._gameSessionEpoch;
    const finishStillCurrent = () => (
      G.roomId === finishRoomId && G._gameSessionEpoch === finishEpoch
    );
    const showWinIfCurrent = () => {
      if (!finishStillCurrent()) {
        TCG_DEBUG.warn('state', 'finished apply superseded — skip showWin', {
          finishRoom: finishRoomId,
          finishEpoch,
          room: G.roomId,
          epoch: G._gameSessionEpoch,
        });
        return false;
      }
      if (typeof showWin === 'function') {
        showWin(s, { expectRoomId: finishRoomId, expectEpoch: finishEpoch });
      }
      return true;
    };
    // The final presentation usually commits the finished board itself, but not on every
    // path (results already shown, nothing left in Live storage). Once the result is up the
    // finished board must be the current one: the rematch / ranked follow-up polls in onState,
    // the poll gate and the watchdogs all read G.gameState, and the Live show runner no longer
    // stores a finished board on its own.
    // A resigned match skips the final Live round step, which is what deals with a show
    // panel left up on a confirmed beat. Nothing else would close that panel, and the wait
    // below would sit on it for its full 12 s.
    const closeLeftOverShowPanel = () => {
      if (typeof liveShowPanelLeftOver === 'function' && liveShowPanelLeftOver()
          && typeof perfCloseSpectacle === 'function') {
        perfCloseSpectacle();
      }
    };
    const makeFinishedBoardCurrent = () => {
      if (G.gameState?.status === 'finished') return;
      G.gameState = s;
      G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
    };
    const heldPostRevealBoard = G._livePostRevealBoard;
    G._liveStorageOutcomePending = false;
    G._liveStorageOutcomesPlayedKey = null;
    G._liveStorageOutcomesPlayedBluffKey = null;
    G._liveStorageOutcomesPlayedLiveKey = null;
    G._promptSubmitKey = null;
    G._resolvePromptSentKey = null;
    G._lastResolvedPromptKey = null;
    G._lastSurfacedPromptKey = null;
    if (typeof global.clearDeferredPromptState === 'function') {
      global.clearDeferredPromptState({ skipBannerRefresh: true });
    }
    if (G.isSpectator) {
      G.lastSeq = s.seq;
      if (typeof alignSpectatorStageBoard === 'function') {
        s = alignSpectatorStageBoard(s);
      }
      const cur = document.querySelector('.screen.active')?.id;
      if (cur !== 'screen-game') showScr('game');

      const prevLogLen = prev?.log?.length || 0;
      const newEntries = (s.log || []).slice(prevLogLen);
      const resigned = typeof gameResignedBy === 'function' && !!gameResignedBy(s);
      let playedFinalLiveRound = false;
      if (!resigned && typeof maybePlayFinalLiveRoundPresentation === 'function') {
        playedFinalLiveRound = await maybePlayFinalLiveRoundPresentation(prev, s, newEntries);
      }
      if (!finishStillCurrent()) return;
      closeLeftOverShowPanel();
      if (typeof waitForLivePresentationIdle === 'function') {
        const idle = await waitForLivePresentationIdle(12000);
        if (!finishStillCurrent()) return;
        if (!idle) {
          if (typeof abortGameplayPresentation === 'function') {
            abortGameplayPresentation({ skipAbortFlag: true });
          }
          G.animating = false;
          G._perfSpectacleActive = false;
          G._liveRoundPlaybackActive = false;
          G._liveSpectacleGateRunning = false;
        }
      }

      if (!resigned && typeof global.playOwedLiveStorageOutcomesBeforeFinish === 'function') {
        await global.playOwedLiveStorageOutcomesBeforeFinish(
          G._livePostRevealBoard || heldPostRevealBoard || prev, s, G.playerId);
      }
      if (!finishStillCurrent()) return;
      G._livePostRevealBoard = null;
      if (typeof resetMovementLedger === 'function') resetMovementLedger();

      abortGameplayPresentation();
      stopPoll();
      // Drop resume session so refresh does not rejoin a finished room; keep G.token for leave.
      if (typeof clearSpectatorSession === 'function') clearSpectatorSession();

      if (typeof shouldPlaySuccessLiveTriumph === 'function' && shouldPlaySuccessLiveTriumph(prev, s)) {
        G.animating = true;
        try {
          G.gameState = s;
          renderGame(s, { skipLog: true });
          await playSuccessLiveTriumphCelebration(s, G.playerId);
        } finally {
          G.animating = false;
        }
      } else if (!playedFinalLiveRound) {
        G.gameState = s;
        renderGame(s, { skipLog: true });
      }

      if (!finishStillCurrent()) return;
      makeFinishedBoardCurrent();
      if (typeof catchUpGameLog === 'function') catchUpGameLog(s, prev);
      if (prev && !resigned && typeof flushPostLiveLogBanners === 'function') {
        flushPostLiveLogBanners(prev, s, G.playerId);
      }
      if (!showWinIfCurrent()) return;
      if (typeof maybeFollowTournamentBo3NextSpectate === 'function') {
        void maybeFollowTournamentBo3NextSpectate(s);
      }
      return;
    }
    G.lastSeq = s.seq;
    G.playerId = s.my_id || G.playerId;
    const cur = document.querySelector('.screen.active')?.id;
    if (cur !== 'screen-game') showScr('game');

    const prevLogLen = prev?.log?.length || 0;
    const newEntries = (s.log || []).slice(prevLogLen);
    const resigned = !!gameResignedBy(s);
    let playedFinalLiveRound = false;
    if (!resigned) {
      playedFinalLiveRound = await maybePlayFinalLiveRoundPresentation(prev, s, newEntries);
    }
    if (!finishStillCurrent()) return;
    closeLeftOverShowPanel();
    // Cap wait so a stuck spectacle cannot delay the win/loss screen until refresh.
    if (typeof waitForLivePresentationIdle === 'function') {
      const idle = await waitForLivePresentationIdle(12000);
      if (!finishStillCurrent()) return;
      if (!idle) {
        TCG_DEBUG.warn('state', 'finished: presentation still busy — forcing win overlay');
        if (typeof abortGameplayPresentation === 'function') {
          abortGameplayPresentation({ skipAbortFlag: true });
        }
        G.animating = false;
        G._perfSpectacleActive = false;
        G._liveRoundPlaybackActive = false;
        G._liveSpectacleGateRunning = false;
      }
    }

    if (!resigned && typeof global.playOwedLiveStorageOutcomesBeforeFinish === 'function') {
      await global.playOwedLiveStorageOutcomesBeforeFinish(
        G._livePostRevealBoard || heldPostRevealBoard || prev, s, G.playerId);
    }
    if (!finishStillCurrent()) return;
    G._livePostRevealBoard = null;
    if (typeof resetMovementLedger === 'function') resetMovementLedger();

    abortGameplayPresentation();
    const rematchSettings = typeof global.captureRematchSettings === 'function'
      ? global.captureRematchSettings(s) : null;
    const rematchEligible = typeof global.isFriendPvpRematchEligible === 'function'
      && global.isFriendPvpRematchEligible(rematchSettings);
    const rankedNeedsRecover = s.mode === 'ranked' && !(s.ranked && s.ranked.applied);
    if (rematchEligible) {
      G.rematchWaiting = true;
      resumePollingTick(400);
    } else if (rankedNeedsRecover) {
      // Keep brief polls so VPS maybeRecover can retry Hostinger Elo webhook (#181).
      G._rankedFinishRecovering = true;
      clearTimeout(G._rankedFinishRecoverTimer);
      G._rankedFinishRecoverTimer = setTimeout(() => {
        // The player may be in another match by now (leaving resets G in place, which
        // also loses this timer's id): never stop that match's polling.
        if (!finishStillCurrent()) return;
        G._rankedFinishRecovering = false;
        if (!G.rematchWaiting && typeof stopPoll === 'function') stopPoll();
      }, 15000);
      resumePollingTick(800);
    } else {
      G._rankedFinishRecovering = false;
      stopPoll();
    }

    if (shouldPlaySuccessLiveTriumph(prev, s)) {
      G.animating = true;
      try {
        G.gameState = s;
        renderGame(s, { skipLog: true });
        await playSuccessLiveTriumphCelebration(s, G.playerId);
      } finally {
        G.animating = false;
      }
    } else if (!playedFinalLiveRound) {
      G.gameState = s;
      renderGame(s, { skipLog: true });
    }

    if (!finishStillCurrent()) return;
    makeFinishedBoardCurrent();
    catchUpGameLog(s, prev);
    if (prev && !resigned) flushPostLiveLogBanners(prev, s, G.playerId);
    if (!showWinIfCurrent()) return;
    if (G.rematchWaiting && typeof global.syncWinRematchUi === 'function') {
      global.syncWinRematchUi(s);
    }
    } finally {
      G._finishApplyInFlight = Math.max(0, (G._finishApplyInFlight || 0) - 1);
      // Two overlapping runs: the flag stays up until the last one ends.
      if (!G._finishApplyInFlight) {
        G._finishLivePresentationActive = false;
      }
    }
  };

  /** Apply one server state snapshot: spectacle gate, log anims, or direct render. */
  async function applyStateUpdateInner(s) {
    if (G.isTutorial && !G.tutorialLive) return;
    if (isReplayViewingState(s) && !G._replayForwardApply) {
      await applyReplayStateUpdate(G.gameState, s);
      return;
    }
    const replayForward = !!G._replayForwardApply;
    // A round with no Lives is being shown from an older board on purpose. Another copy of its
    // update is dropped, and a newer update waits in the queue the round flushes when it ends;
    // applying either here painted the next turn over the cards still waiting to fly out.
    if (!replayForward && s?.status !== 'finished'
        && typeof emptyLiveRoundOwnsBoard === 'function' && emptyLiveRoundOwnsBoard()) {
      if ((s?.seq ?? 0) > G._emptyRoundPresentingSeq && typeof global.enqueuePendingState === 'function') {
        global.enqueuePendingState(s);
      }
      TCG_DEBUG.log('live', 'update held: empty round owns the board', { seq: s?.seq, showing: G._emptyRoundPresentingSeq });
      return;
    }
    G._lastAppliedAt = Date.now();
    G._presentationAborted = false;
    if (!replayForward) syncPromptSubmitState(s);
    if (!s?.pending_prompt) clearDeferredPromptState();
    clearStaleOpponentSkillWaitIfResolved(s, G.playerId);
    const prev = G.gameState;
    restorePerfSpectacleDoneKey();
    markSpectacleDoneFromState(s, prev);
    if (typeof settledMainBlocksLiveSpectacle === 'function'
        && settledMainBlocksLiveSpectacle(prev, s)
        && typeof dropStaleLiveRoundPlaybackBoards === 'function') {
      dropStaleLiveRoundPlaybackBoards('applyState: settled Main (On Enter / baton / play)');
    }
    if (prev && !isLiveSetPhase(prev.phase) && isLiveSetPhase(s.phase)) {
      G._perfYellRevealCache = null;
      G._deferPerfSpectaclePrev = null;
      G._liveSetStorageBaseline = null;
      G._livePostRevealBoard = null;
      G._perfSplashShownForTurn = null;
      G._spectacleRecoveryPending = null;
      G._spectacleRecoveryAttempts = 0;
      // Allow this turn's pre-Performance flip even if Main polls sealed reveal early.
      if (s.turn != null) G._liveStorageRevealDoneTurns?.delete(s.turn);
    }
    syncDeferredHandDrawMask(prev, s, G.playerId);
    syncLiveSuccessPresentationDefer(prev, s);
    if (isLiveSetPhase(s.phase)) refreshLiveSetStorageBaseline(s);
    const oppId = G.playerId === 'p1' ? 'p2' : 'p1';
    const truncated = prev && logWasTruncated(prev, s);
    if (truncated) resyncGameLogFromState(s, prev);
    // After truncation the panel was fully rebuilt — never treat the whole log
    // as newEntries (that re-played Turn 1 while placing a later card; #182).
    const newEntries = sliceNewLogEntriesForAnim(prev, s, truncated);
    const prevLogLen = truncated
      ? ((s.log || []).length)
      : ((s.log || []).length - newEntries.length);
    const hasAnimSteps = newEntries.some(e => e.anim?.length);
    ensurePerfSpectacleNotStaleDone(prev, s);
    maybeToastWrFizzleFromLog(newEntries);

    // Do NOT bump lastSeq here. Advancing it before gameState/render commits made
    // force get_state answer "unchanged" while the board was still the prior seq
    // (own-turn actions required a full page refresh). commitServerBoardToUi and
    // the paint paths below advance lastSeq when the UI actually catches up.
    G._applyInFlightSeq = Math.max(G._applyInFlightSeq ?? 0, s.seq ?? 0);
    G.playerId = G.isSpectator
      ? ((G.spectatorViewAs === 'p1' || G.spectatorViewAs === 'p2') ? G.spectatorViewAs : (s.view_as || 'p1'))
      : (s.my_id || G.playerId);
    if (G.isSpectator && typeof alignSpectatorStageBoard === 'function') {
      s = alignSpectatorStageBoard(s);
    }
    maybeResetBatonTouchToggle(prev, s);
    applyReplayStateFromPoll(s);
    stashPerfYellRevealCache(s);
    if (s.status === 'waiting') {
      G.gameState = s;
      G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
      updateWaitingTimerInfo(s.phase_timer_cfg);
      showScr('waiting');
      return;
    }
    if (s.status === 'finished') {
      // Replay forward (+1 autoplay / step): never open the live win overlay until the
      // final recorded step. Soft-skips can mark status=finished early; popping showWin
      // mid-timeline made replays look truncated (#187).
      if (replayForward || (typeof global.isReplayViewing === 'function' && global.isReplayViewing())
          || (s.mode || '') === 'replay_view') {
        const step = Number(s.replay?.step ?? G.replayStep ?? 0);
        const total = Number(s.replay?.total ?? G.replayTotal ?? 0);
        G.gameState = s;
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        if (typeof applyReplayStateFromPoll === 'function') applyReplayStateFromPoll(s);
        if (typeof renderGame === 'function') {
          renderGame(s, { skipPrompt: true, skipLog: true });
        }
        if (typeof catchUpGameLog === 'function') catchUpGameLog(s, prev);
        if (total > 0 && step >= total && typeof showWin === 'function') {
          showWin(s);
        }
        return;
      }
      await applyFinishedState(s, prev);
      return;
    }
    const cur = document.querySelector('.screen.active')?.id;
    if (cur !== 'screen-game') showScr('game');

    // Advance tutorial dialogue from the incoming state before board animations so
    // players can start reading the next tip while presentation is still playing.
    if (!replayForward && G.tutorialLive
        && typeof global.TutorialInteractive?.onIncomingState === 'function') {
      global.TutorialInteractive.onIncomingState(s, prev);
    }

    // Spectators previously returned here with a bare renderGame — that skipped LIVE
    // storage reveal and Performance spectacle. Fall through the same presentation path.

    if (G._announceBaseline == null && isActiveGameplay(s)) {
      G._announceBaseline = prev?.log?.length ?? (s.log || []).length;
      if (!prev) G._lastPhase = s.phase;
    }

    const livePrev = (typeof effectiveLiveRoundPrev === 'function'
      ? effectiveLiveRoundPrev(prev, s)
      : null) ?? effectiveEmptyLiveRoundPrev(prev, s);

    // Member-only / empty LIVE rounds must present the "No Lives played" splash
    // before live_show or Performance gates can soft-lock or skip them.
    const emptyRoundPrev = livePrev || prev;
    const emptyRoundDue = !liveSetPlacementInProgress(s)
      && !(s.live_show?.stage && s.live_show.stage !== 'done')
      && (
        shouldPresentEmptyLiveRound(emptyRoundPrev, s)
        || shouldPresentEmptyLiveRound(prev, s)
        || (
          newEntries.some(e => e.msg === 'No Lives played this turn.')
          && !emptyLiveRoundAlreadyPresented(
            emptyLiveRoundShowTurn(prev, s) ?? emptyLiveRoundShowTurn(emptyRoundPrev, s) ?? s.turn
          )
        )
      );
    if (emptyRoundDue && typeof presentLiveRound === 'function') {
      // The same update can arrive twice (the action's own answer and the pull after it).
      // lastSeq is held back below, so nothing else stops the second copy: without this the
      // round played twice at once (two banners, cards jumping back into storage).
      if (G._emptyRoundPresentingSeq != null && (s.seq ?? 0) <= G._emptyRoundPresentingSeq) {
        TCG_DEBUG.log('live', 'empty round already playing for this update', { seq: s.seq });
        return;
      }
      G._emptyRoundPresentingSeq = s.seq ?? 0;
      // Keep lastSeq at the pre-presentation board until empty-round playback commits.
      // Bumping early made get_state return unchanged while UI stayed on live_set.
      G.lastSeq = prev?.seq ?? G.lastSeq ?? 0;
      G.animating = true;
      try {
        await presentLiveRound(emptyRoundPrev, s, G.playerId, {
          newEntries,
          forceEmptyRound: true,
        });
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        if ((G.gameState?.seq ?? 0) < (s.seq ?? 0)) {
          G.gameState = s;
          if (typeof renderGame === 'function') {
            renderGame(s, { skipLog: true });
          }
        }
        if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
          doCPU(G.gameState || s);
          armWatchdog(G.gameState || s);
        }
      } finally {
        G._emptyRoundPresentingSeq = null;
        G._animHideIids = null;
        clearHandArrivingFlags();
        G.animating = false;
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        releaseLivePollsAndFlush();
      }
      return;
    }

    const pendingSpectacleTurn = detectPendingLiveSpectacleTurn(livePrev, s)
      ?? detectPendingLiveSpectacleTurn(prev, s);
    const spectacleGateActive = pendingSpectacleTurn != null && !liveSpectacleDoneForTurn(pendingSpectacleTurn);

    const skipPromptForLive = typeof shouldDeferPromptForLivePresentation === 'function'
      && shouldDeferPromptForLivePresentation(s, G.playerId);
    const commitServerBoardToUi = (board) => {
      if (!board) return;
      G.gameState = board;
      G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);
      renderGame(board, {
        skipLog: true,
        skipPrompt: skipPromptForLive || replayForward,
      });
    };
    const uiBehindServer = (board = G.gameState) => {
      if (!board) return true;
      if ((board.seq ?? 0) < (s.seq ?? 0)) return true;
      if (board.phase !== s.phase) return true;
      if (board.active_player !== s.active_player) return true;
      const br = board.live_ready || null;
      const sr = s.live_ready || null;
      if (!!br !== !!sr) return true;
      if (br && sr && (br.p1 !== sr.p1 || br.p2 !== sr.p2)) return true;
      return false;
    };

    if (s.live_show?.stage && s.live_show.stage !== 'done'
        && typeof presentServerLiveShowStage === 'function') {
      // Soft-update only while the stage runner owns the cursor — avoids re-entry.
      if (G._liveShowRunnerActive) {
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        G.gameState = s;
        // Chained Live Start skills arrive while the runner owns the cursor —
        // paint + surface the next prompt (soft-assign alone softlocks until refresh).
        if (!replayForward && typeof renderGame === 'function') {
          renderGame(s, {
            skipLog: true,
            skipPrompt: skipPromptForLive || replayForward,
          });
        }
        if (!replayForward && s.pending_prompt?.responder === G.playerId
            && typeof ensurePendingPromptSurfaced === 'function') {
          ensurePendingPromptSurfaced(s, G.playerId);
        }
        return;
      }
      // Paint only the board-safe state first. Judge chrome remains gated by
      // live_show.stage while the director seeks/resumes the persisted beat.
      if (!replayForward && typeof playLiveShowEarlyStorageExits === 'function') {
        await playLiveShowEarlyStorageExits(prev, s, G.playerId);
      }
      if (typeof holdLiveShowStorageBeforeOutcomePaint === 'function') {
        holdLiveShowStorageBeforeOutcomePaint(prev, s);
      }
      commitServerBoardToUi(s);
      await presentServerLiveShowStage(prev, s, G.playerId);
      const live = G.gameState || s;
      // The match ended inside the show and the runner has handed the finished board to
      // applyFinishedState: no prompt to surface, no CPU move to schedule.
      if (live.status === 'finished') return;
      if (live.pending_prompt?.responder === G.playerId
          && typeof ensurePendingPromptSurfaced === 'function') {
        ensurePendingPromptSurfaced(live, G.playerId);
      }
      if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
        doCPU(live);
        armWatchdog(live);
      }
      // Always stop here — the runner chains stages and seals the turn so the
      // legacy presentLiveRound path cannot start a second broken show.
      return;
    }

    // Finished live_show cursor: seal so legacy recovery cannot re-open spectacle
    // with lives already moved to Success / Waiting Room.
    if (s.live_show?.stage === 'done' && typeof sealLiveShowSpectacleTurn === 'function') {
      if (G._perfSpectacleActive && typeof perfCloseSpectacle === 'function') perfCloseSpectacle();
      sealLiveShowSpectacleTurn(s, prev);
      if (typeof playLiveShowPostJudgeStorageExits === 'function') {
        await playLiveShowPostJudgeStorageExits(prev, s, G.playerId);
      }
      commitServerBoardToUi(s);
      const live = G.gameState || s;
      if (!replayForward && live.pending_prompt?.responder === G.playerId
          && typeof ensurePendingPromptSurfaced === 'function') {
        ensurePendingPromptSurfaced(live, G.playerId);
      }
      if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
        doCPU(live);
        armWatchdog(live);
      }
      return;
    } else if (prev?.live_show?.stage
        && prev.live_show.stage !== 'done'
        && !s.live_show?.stage) {
      // Server often unsets live_show after Success (esp. match-ending 3rd Success)
      // instead of leaving stage=done. If outcomes/judge never played, recover them
      // before sealing — closing early skipped Live result popups (#398/#399).
      const resultsOwed = typeof liveRoundResultsPresentationOwed === 'function'
        && liveRoundResultsPresentationOwed(prev, s);
      if (resultsOwed && typeof maybePlayFinalLiveRoundPresentation === 'function') {
        // The flag raised here is this call's own. Say so, or a results panel left up on
        // a confirmed beat looks busy and is waited on for 15 s (two players: the one who
        // confirmed first, when the round was settled before the judge beat was served).
        const callerHoldsAnimating = !G.animating;
        G.animating = true;
        try {
          await maybePlayFinalLiveRoundPresentation(prev, s, newEntries, { callerHoldsAnimating });
        } finally {
          G.animating = false;
        }
      } else if (G._perfSpectacleActive && typeof perfCloseSpectacle === 'function') {
        perfCloseSpectacle();
      }
      if (typeof sealLiveShowSpectacleTurn === 'function') sealLiveShowSpectacleTurn(s, prev);
      if (typeof playLiveShowPostJudgeStorageExits === 'function') {
        await playLiveShowPostJudgeStorageExits(prev, s, G.playerId);
      }
      commitServerBoardToUi(s);
      const live = G.gameState || s;
      if (!replayForward && live.pending_prompt?.responder === G.playerId
          && typeof ensurePendingPromptSurfaced === 'function') {
        ensurePendingPromptSurfaced(live, G.playerId);
      }
      if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
        doCPU(live);
        armWatchdog(live);
      }
      return;
    }

    if (spectacleGateActive && (G.gameState?.seq ?? 0) < (s.seq ?? 0)) {
      // Soft-merge only while Live Start skill waits own the round — not for every
      // stuck _liveRoundPlaybackActive (that caused ghost Performance loops).
      const softMergeLiveStart = !!(G._awaitingLiveStartPrompts
        || (G._liveRoundPlaybackActive
          && G.gameState?.phase === 'live_start_effects'
          && typeof liveStartPromptNeedsWait === 'function'
          && liveStartPromptNeedsWait(G.gameState, G.playerId)));
      if (softMergeLiveStart) {
        // Keep reveal/spectacle pipeline alive; presentLiveRound wait observes G.gameState.
        TCG_DEBUG.log('state', 'soft-merge during Live Start wait', {
          fromSeq: G.gameState?.seq, toSeq: s.seq, phase: s.phase,
        });
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
        G.gameState = s;
        renderGame(s, {
          skipLog: true,
          skipPrompt: skipPromptForLive || replayForward,
        });
        if (!replayForward && typeof ensurePendingPromptSurfaced === 'function') {
          ensurePendingPromptSurfaced(s, G.playerId);
        }
        // Soft-merge returns before the applyStateUpdate doCPU tail — keep CPU Live Start moving.
        if (!replayForward && G.isCPU && !(G.tutorialLive && G.tutorialHoldCpu)) {
          const cpuId = typeof cpuOpponentId === 'function' ? cpuOpponentId() : 'p2';
          if (s.pending_prompt?.responder === cpuId && typeof scheduleCpuResolvePrompt === 'function') {
            scheduleCpuResolvePrompt(s, s.players?.[cpuId]);
            if (typeof armCpuPromptHangWatch === 'function') armCpuPromptHangWatch(s);
          } else if (typeof doCPU === 'function') {
            doCPU(s);
            if (typeof armWatchdog === 'function') armWatchdog(s);
          }
        }
        // Do not re-enter the gate / Main paint path while presentLiveRound owns the show.
        if (G._liveSpectacleGateRunning || G._liveRoundPlaybackActive) return;
      } else if (typeof abortStuckLiveRoundPlayback === 'function') {
        abortStuckLiveRoundPlayback('behind server during spectacle');
        // Must render — committing seq without paint leaves LIVE chrome stuck until refresh.
        commitServerBoardToUi(s);
      }
    }

    if (await runLiveSpectacleGate(prev, s, newEntries, G.playerId)) {
      if (replayForward) commitServerBoardToUi(s);
      const live = G.gameState || s;
      if (!replayForward && live.pending_prompt?.responder === G.playerId
          && (live.pending_prompt?.type === 'pick_judge_success_live'
              || live.phase === 'live_success_effects'
              || (typeof isPostLiveSkillPrompt === 'function' && isPostLiveSkillPrompt(live)))) {
        ensurePendingPromptSurfaced(live, G.playerId);
      }
      if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
        doCPU(live);
        armWatchdog(live);
      }
      return;
    }

    if (spectacleGateActive && !liveSpectacleDoneForTurn(pendingSpectacleTurn)) {
      const stuckOnLiveSet = typeof isLiveSetPhase === 'function'
        && isLiveSetPhase(G.gameState?.phase) && !isLiveSetPhase(s.phase);
      if (stuckOnLiveSet && typeof abortStuckLiveRoundPlayback === 'function') {
        abortStuckLiveRoundPlayback('stale live_set after server advance');
        commitServerBoardToUi(s);
      } else if (replayForward) {
        commitServerBoardToUi(s);
      } else if (!G.animating && !G._liveSpectacleGateRunning && !G._liveRoundPlaybackActive
          && uiBehindServer()) {
        commitServerBoardToUi(s);
      }
      // Replay: once the sought board is already past LIVE pipeline, do not soft-lock
      // every main-phase step behind a stale spectacle gate (caused Main Phase splash loops).
      const replayPastLiveGate = replayForward
        && typeof isLiveSetPhase === 'function'
        && !isLiveSetPhase(s.phase)
        && (typeof isLiveSpectaclePipelinePhase !== 'function' || !isLiveSpectaclePipelinePhase(s.phase));
      if (!replayPastLiveGate) {
        if (!replayForward && !G.animating && !G._liveSpectacleGateRunning
            && typeof shouldRecoverMissedLiveSpectacle === 'function'
            && shouldRecoverMissedLiveSpectacle(prev, s)) {
          G.animating = true;
          try {
            await runLiveSpectacleGate(prev, s, newEntries, G.playerId);
          } finally {
            G.animating = false;
            releaseLivePollsAndFlush();
          }
          const live = G.gameState || s;
          if (live.pending_prompt?.responder === G.playerId) {
            ensurePendingPromptSurfaced(live, G.playerId);
          }
          if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
            doCPU(live);
            armWatchdog(live);
          }
          return;
        }
        const live = G.gameState || s;
        if (!replayForward && live.pending_prompt?.responder === G.playerId) {
          ensurePendingPromptSurfaced(live, G.playerId);
        }
        if (!replayForward && G.isCPU && !G.animating && !(G.tutorialLive && G.tutorialHoldCpu)) {
          doCPU(live);
          armWatchdog(live);
        }
        return;
      }
    }

      if (prev && newEntries.length && hasAnimSteps) {
      // Supersede any in-flight log-sync (opening deal / prior catch-up) so two
      // playLogSyncedSequence loops cannot append the same turn headers (#182).
      if (G._logSyncInFlight) {
        G._logSyncEpoch = (G._logSyncEpoch || 0) + 1;
        G._logSyncInFlight = false;
      }
      TCG_DEBUG.log('apply', 'playLogSyncedSequence', { entries: newEntries.length, anims: newEntries.filter(e => e.anim?.length).length, ...TCG_DEBUG.trans(prev, s) });
      G.animating = true;
      try {
        await playLogSyncedSequence(prev, s, newEntries, G.playerId);
        // Never roll a newer board back to this (older) snapshot: overlapping applies
        // used to land here last and the CPU then acted on a seq-7 view of a seq-9 prompt.
        if (!G.gameState || (G.gameState.seq ?? 0) < (s.seq ?? 0)
            || ((G.gameState.seq ?? 0) === (s.seq ?? 0)
              && (G.gameState.phase !== s.phase
                || G.gameState.active_player !== s.active_player))) {
          G.gameState = s;
          if (typeof renderGame === 'function') {
            renderGame(s, { skipLog: true });
          }
        }
        G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
      } finally {
        G.animating = false;
        G._applyInFlightSeq = null;
        flushPendingState();
      }
    } else {
      G._prevLogLen = prevLogLen;
      G._prevRects = prev ? collectCardRects() : {};
      G._handSlotsBefore = prev ? collectHandSlotRects() : null;
      let moves = prev ? diffCardMoves(prev, s) : [];
      if (G._deferredHandDrawIids?.size) {
        moves = filterDeferredHandDrawMoves(moves, G._deferredHandDrawIids);
      }
      if (prev) {
        moves = filterLiveStorageDeferredMoves(prev, moves, s);
      }
      if (emptyLiveRoundPresentationPending(prev, s)) {
        moves = filterEmptyLivePendingWrMoves(prev, moves, s);
        // Suppress turn-prep Energy/Draw flights until playEmptySkipTurnPrepSequence.
        moves = (moves || []).filter(m => {
          if (typeof isHiddenSourceToHand === 'function' && isHiddenSourceToHand(m)) return false;
          if (m.to?.zone === 'energy' && m.from?.zone === 'energy_deck') return false;
          return true;
        });
      }
      const openingDeal = isOpeningHandDealTransition(prev, s);
      const setupMulliganOnly = prev?.phase === 'setup' && s.phase === 'setup';
      if (setupMulliganOnly) moves = [];
      if (openingDeal) {
        const openingIds = openingHandDealIids(s);
        moves = moves.filter(m => !openingIds.has(m.iid));
      }
      G._animHideIids = prev && moves.length ? animHideIidsForMoves(prev, moves) : null;
      G._liveRevealFlips = prev && typeof resolveLiveRevealFlipKeys === 'function'
        ? resolveLiveRevealFlipKeys(prev, s, G.playerId)
        : new Set();
      rememberPerfSpectacleBaseline(prev, s);
      const livePlan = liveRoundPresentationPlan(livePrev, s);
      const emptySkip = !liveSetPlacementInProgress(s)
        && (livePlan.wantsEmptyRound || shouldPresentEmptyLiveRound(livePrev, s));
      // A settled Main (On Enter / baton / play) skips presentLiveRound without painting.
      // Entering this branch for it left the board on the old seq forever (CPU stuck on a
      // resolved prompt), so those snapshots take the direct-render path below.
      const settledMainNoLive = typeof settledMainBlocksLiveSpectacle === 'function'
        && settledMainBlocksLiveSpectacle(livePrev, s);
      if (!spectacleGateActive && pendingSpectacleTurn == null && !settledMainNoLive
          && (livePlan.needsLiveReveal || livePlan.wantsSpectacle || emptySkip)) {
        TCG_DEBUG.log('apply', 'presentLiveRound', { ...livePlan, emptySkip, solo: isSoloPlayerEmptyLiveRound(livePrev, s) }, TCG_DEBUG.trans(livePrev, s));
        G.animating = true;
        try {
          await presentLiveRound(livePrev, s, G.playerId, {
            newEntries,
            forceEmptyRound: emptySkip && !livePlan.wantsEmptyRound,
          });
          if (!replayForward) {
            const after = (typeof pickLatestStateForPlayback === 'function'
              ? pickLatestStateForPlayback(G.gameState) : null) || G.gameState || s;
            ensurePendingPromptSurfaced(after, G.playerId);
          }
        } finally {
          G._animHideIids = null;
          clearHandArrivingFlags();
          G.animating = false;
          if (!replayForward) {
            const after = (typeof pickLatestStateForPlayback === 'function'
              ? pickLatestStateForPlayback(G.gameState) : null) || G.gameState || s;
            if (after.pending_prompt?.responder === G.playerId) {
              ensurePendingPromptSurfaced(after, G.playerId);
            }
          }
          releaseLivePollsAndFlush();
          // presentLiveRound can bail without painting; never leave the board on an old seq.
          if (!replayForward && !G._liveRoundPlaybackActive && !G._perfSpectacleActive
              && (G.gameState?.seq ?? 0) < (s.seq ?? 0)) {
            G.gameState = s;
            G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
            renderGame(s, { skipLog: true });
          }
        }
      } else {
          const emptyPending = emptyLiveRoundPresentationPending(prev, s);
          TCG_DEBUG.log('apply', 'direct render', { moves: moves.length, newLog: newEntries.length, emptyPending, ...TCG_DEBUG.trans(prev, s) });
          let animPrev = prev;
          let emptyRoundHandled = false;
          if (emptyPending && isLeavingLiveSetPhase(prev, s)) {
            G.animating = true;
            try {
              await presentLiveRound(prev, s, G.playerId, { newEntries, forceEmptyRound: true });
              if (!replayForward) {
                const after = (typeof pickLatestStateForPlayback === 'function'
                  ? pickLatestStateForPlayback(G.gameState) : null) || G.gameState || s;
                ensurePendingPromptSurfaced(after, G.playerId);
              }
              emptyRoundHandled = true;
            } finally {
              G._animHideIids = null;
              clearHandArrivingFlags();
              G.animating = false;
              releaseLivePollsAndFlush();
            }
          } else if (shouldAnimateEmptyLiveStorageWr(animPrev, s) && shouldPresentEmptyLiveRound(prev, s)) {
            G.animating = true;
            try {
              const wrFrom = buildEmptyLiveWrPlayback(animPrev, s) || animPrev;
              if (wrFrom && liveStorageHasCards(wrFrom)) {
                G.gameState = wrFrom;
                renderGame(wrFrom, { skipLog: true });
                await runLiveStorageRevealSequence(wrFrom, s, G.playerId, {
                  deferWrDiscards: true,
                  skipIntroBanner: true,
                });
              }
              await queueEmptyLiveRoundBanner();
              await waitForBannersIdle();
              const revealBoard = G._livePostRevealBoard || wrFrom;
              if (revealBoard && collectLiveStorageWrDiscards(revealBoard, s).length) {
                await playLiveStorageWrDiscards(revealBoard, s, G.playerId, { initialDelayMs: LIVE_BLUFF_WR_DELAY_MS });
                animPrev = G.gameState;
              }
              G._livePostRevealBoard = null;
              moves = diffCardMoves(animPrev, s);
              if (G._deferredHandDrawIids?.size) {
                moves = filterDeferredHandDrawMoves(moves, G._deferredHandDrawIids);
              }
              if (prev) {
                moves = filterLiveStorageDeferredMoves(prev, moves, s);
              }
              moves = filterEmptyLivePendingWrMoves(prev, moves, s);
              G._prevRects = collectCardRects();
              G._handSlotsBefore = collectHandSlotRects();
              G._animHideIids = animPrev && moves.length ? animHideIidsForMoves(animPrev, moves) : null;
              flushPostLiveLogBanners(animPrev, s, G.playerId, { emptySkip: true });
              markEmptyLiveRoundPresented(prev, s);
              clearEmptyLiveRoundPerfState();
              await playEmptySkipTurnPrepSequence(prev, s, newEntries, G.playerId);
              emptyRoundHandled = true;
              nudgeCpuAfterStatePresentation(s);
            } finally {
              G.animating = false;
            }
          } else if (G._livePostRevealBoard) {
            G.animating = true;
            try {
              if (await maybeAnimatePendingLiveStorageWr(s, G.playerId)) {
                animPrev = G.gameState;
                moves = diffCardMoves(animPrev, s);
                if (G._deferredHandDrawIids?.size) {
                  moves = filterDeferredHandDrawMoves(moves, G._deferredHandDrawIids);
                }
                if (prev) {
                  moves = filterLiveStorageDeferredMoves(prev, moves, s);
                }
                G._prevRects = collectCardRects();
                G._handSlotsBefore = collectHandSlotRects();
                G._animHideIids = animPrev && moves.length ? animHideIidsForMoves(animPrev, moves) : null;
              }
            } finally {
              G.animating = false;
            }
          }
          if (!emptyRoundHandled) {
          applyTurnPrepEntriesToState(s, s, newEntries);
          if (!liveSpectaclePendingForTransition(prev, s)) {
            queueStateAnnouncements(prev, s, G.playerId, {
              emptyLiveSkip: isEmptyLiveSkipTransition(prev, s),
              replayForward,
            });
          }
          const hideHandsOnMat = handsHiddenOnMat(s);
          const deferHand = hideHandsOnMat || openingDeal || handLayoutDeferForPlayer(moves, G.playerId);
          const deferOppHand = hideHandsOnMat || openingDeal || shouldDeferOpponentHandLayout(moves, s, G.playerId);
          captureHandShiftBaselines(moves, G.playerId);
          captureFlightArtClones(moves, G.playerId, animPrev);
          prepareWrPileAnimPending(animPrev, s, moves);
          // A newer snapshot may have committed while this one waited on a presentation
          // await; painting the older one now would roll the board (and the CPU's view) back.
          if (!replayForward && !G.isSpectator && (G.gameState?.seq ?? 0) > (s.seq ?? 0)) {
            TCG_DEBUG.warn('state', 'skip stale direct-render commit', { incoming: s.seq, board: G.gameState?.seq });
            clearWrPileAnimPending(s, G.playerId);
            clearHandArrivingFlags();
            G._animHideIids = null;
            flushPendingState();
            return;
          }
          G.gameState = s;
          G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
          renderGame(s, { skipHand: deferHand, skipOppHand: deferOppHand });
          // Keep round-scoped departure latches so newer-seq paints cannot invent
          // ghost Live→WR/Success flights after the first owned handoff.
          const silentWrAdds = animPrev ? wrCardsAddedWithoutAnimMoves(animPrev, s, moves) : [];
          if (silentWrAdds.length) {
            void refreshWaitingRoomPiles(s, G.playerId, {
              releaseIids: silentWrAdds.map(x => x.iid),
            });
          }
          if (moves.length && (deferHand || deferOppHand) && !openingDeal) {
            primeDeferredHandLayoutsAfterRender(s, G.playerId, moves);
          }
          const handSlotsAfter = (deferHand || deferOppHand)
            ? projectHandSlotRects(s, G.playerId)
            : collectHandSlotRects();
          if (openingDeal) {
            G.animating = true;
            try {
              await playOpeningHandDeal(prev, s, G.playerId);
              if (moves.length) {
                await playCardMoveAnimations(prev, s, G._prevRects, G.playerId, G._handSlotsBefore, handSlotsAfter, moves);
              }
            } finally {
              clearWrPileAnimPending(s, G.playerId);
              clearHandDepartRemovals();
              clearHandShiftBaselines();
              G._animHideIids = null;
              clearHandArrivingFlags();
              G.animating = false;
              flushPendingState();
            }
          } else if (animPrev && moves.length) {
            G.animating = true;
            if (!(deferHand || deferOppHand)) markHandDepartRemovals(moves);
            try {
              const liveSetPlacements = isLiveSetPhase(s.phase)
                && moves.length > 0
                && moves.every(m => m.from?.zone === 'hand' && m.to?.zone === 'live');
              if (liveSetPlacements) {
                await playHandToLiveStoragePlacements(animPrev, s, G.playerId, moves);
              } else {
                await playCardMoveAnimations(animPrev, s, G._prevRects, G.playerId, G._handSlotsBefore, handSlotsAfter, moves);
              }
            } finally {
              clearWrPileAnimPending(s, G.playerId);
              if (wrCardsAddedWithoutAnimMoves(animPrev, s, moves).length) {
                void refreshWaitingRoomPiles(s, G.playerId, { clearPending: true });
              }
              finalizeDeferredHandLayouts(s, G.playerId, { deferMine: deferHand, deferOpp: deferOppHand });
              clearHandDepartRemovals();
              clearHandShiftBaselines();
              G._animHideIids = null;
              clearHandArrivingFlags();
              G.animating = false;
              flushPendingState();
            }
          } else {
            G._animHideIids = null;
            if (G._wrPilePendingIids?.size && typeof clearWrPileAnimPending === 'function') {
              clearWrPileAnimPending(s, G.playerId);
            } else if (prev && wrCardsAddedWithoutAnimMoves(prev, s, moves).length) {
              void refreshWaitingRoomPiles(s, G.playerId, { clearPending: true });
            }
            flushPendingState();
          }
          }
      }
    }

    if (G._liveSetLockPid && s.phase === 'live_set') {
      const lockPid = G._liveSetLockPid;
      // set_live_cards responses omit live_ready — keep optimistic lock-in so the
      // End LIVE Phase button cannot reappear while end_live_set is still in flight.
      if (!s.live_ready?.[lockPid]) {
        s.live_ready = { ...(s.live_ready || {}), [lockPid]: true };
      }
    }
    if (G._liveSetLockPid && s.phase !== 'live_set') {
      G._liveSetLockPid = null;
    } else if (G._liveSetLockPid && s.live_ready?.[G._liveSetLockPid]
        && s.active_player && s.active_player !== G._liveSetLockPid) {
      G._liveSetLockPid = null;
    }
    // A late copy of an older live_set snapshot (seq behind what the server already sent)
    // must not cancel the show the newer state started.
    // lastSeq is held back while an empty round plays, so count the update it is playing too.
    const staleLiveSetSnapshot = (s.seq ?? 0) < Math.max(G.lastSeq ?? 0, G._emptyRoundPresentingSeq ?? 0);
    if (!staleLiveSetSnapshot && liveSetPlacementInProgress(s)
        && (G._liveRoundPlaybackActive || G._perfSpectacleActive || G._liveSpectacleGateRunning || G._livePollHold)) {
      TCG_DEBUG.warn('live', 'abort stuck presentation during live_set placement');
      abortGameplayPresentation({ skipAbortFlag: true });
    }
    if (G.isTutorial && !G.tutorialLive) return;
    if (newEntries.some(e => (e?.msg || '').includes('cannot attempt a Live; Live cards in storage went to the Waiting Room.'))
        && typeof refreshWaitingRoomPiles === 'function') {
      void refreshWaitingRoomPiles(G.gameState || s, G.playerId, { clearPending: true });
    }
    tcgDebugOnStateApplied(prev, s, newEntries);
    ensurePollHoldReleased(G.gameState || s);
    if (!replayForward && !G.animating && !G._perfSpectacleActive && !G._liveSpectacleGateRunning) {
      if (shouldRecoverMissedLiveSpectacle(prev, s)) {
        await runLiveSpectacleGate(prev, s, newEntries, G.playerId);
      }
      // Keep recovery if the show is still owed after the gate attempt.
      const after = G.gameState || s;
      if (!shouldRecoverMissedLiveSpectacle(prev, after)
          && !(typeof liveSpectacleStillOwedOnBoard === 'function'
            && liveSpectacleStillOwedOnBoard(prev, after))) {
        G._spectacleRecoveryPending = null;
      }
    } else if (!replayForward && shouldRecoverMissedLiveSpectacle(prev, s)) {
      G._spectacleRecoveryPending = { prev, s, newEntries, myId: G.playerId };
    }
    clearStalePerfDeferState(prev, s);
    if (!G.animating && !G._liveRoundPlaybackActive && !liveSetPlacementInProgress(s)
        && shouldPresentEmptyLiveRound(prev, s)) {
      G.animating = true;
      try {
        await presentLiveRound(prev, s, G.playerId, { newEntries, forceEmptyRound: true });
      } finally {
        G.animating = false;
        releaseLivePollsAndFlush();
      }
    }
    if (!G.animating && typeof reconcileWrPilePending === 'function') {
      reconcileWrPilePending(G.gameState || s, G.playerId);
    }
    flushPendingState();
    if (!replayForward && !G.animating && !G._perfSpectacleActive && s.pending_prompt?.responder === G.playerId
        && (s.phase === 'live_success_effects'
            || s.phase === 'live_start_effects'
            || s.phase === 'main_first'
            || s.phase === 'main_second'
            || (s.phase === 'live_judge' && s.pending_prompt?.type === 'pick_judge_success_live'))) {
      ensurePendingPromptSurfaced(s, G.playerId);
    }
    // Softlock heal only when deferred still matches live pending_prompt.
    // Never resurrect a resolved picker when live already cleared the prompt.
    if (!replayForward && !G.animating && !G._perfSpectacleActive
        && G._deferredPromptState?.pending_prompt?.responder === G.playerId) {
      if (typeof maySurfaceDeferredPromptState === 'function'
          && maySurfaceDeferredPromptState(G._deferredPromptState, s)) {
        ensurePendingPromptSurfaced(G._deferredPromptState, G.playerId);
      } else if (!s.pending_prompt && typeof clearDeferredPromptState === 'function') {
        clearDeferredPromptState({ skipBannerRefresh: true });
      }
    }
    clearStaleCpuPromptBusyIfResolved(G.gameState || s);
    if (G.playerId) updateOpponentSkillWaitBanner(G.gameState || s, G.playerId);
    if (!replayForward && G.isCPU && !(G.tutorialLive && G.tutorialHoldCpu)) {
      const live = G.gameState || s;
      const cpuId = typeof cpuOpponentId === 'function' ? cpuOpponentId() : 'p2';
      const cpuOwnsPrompt = live?.pending_prompt?.responder === cpuId;
      const cpuTurnLiveSet = live?.phase === 'live_set'
        && live?.active_player === cpuId
        && !live?.live_ready?.[cpuId]
        && !cpuOwnsPrompt;
      // Presentation can stay latched after the human locks in — still nudge CPU live_set.
      const shouldRunCpu = !G.animating || cpuOwnsPrompt || cpuTurnLiveSet;
      if (shouldRunCpu) {
        if (cpuOwnsPrompt && typeof scheduleCpuResolvePrompt === 'function') {
          scheduleCpuResolvePrompt(live, live.players?.[cpuId]);
          if (typeof armCpuPromptHangWatch === 'function') armCpuPromptHangWatch(live);
        } else if (typeof doCPU === 'function') {
          doCPU(live);
        }
      }
      if (typeof armWatchdog === 'function') armWatchdog(live);
    } else if (!replayForward && !G.isCPU && !G.isSpectator) {
      armPvPWatchdog(G.gameState || s);
    }
    if (G.tutorialLive && typeof global.TutorialInteractive?.onStateApplied === 'function') {
      global.TutorialInteractive.onStateApplied(G.gameState || s, prev);
    }
    // If the painted board reached this snapshot, observe its seq; otherwise leave
    // lastSeq behind so the next force pull cannot short-circuit as unchanged.
    if ((G.gameState?.seq ?? 0) >= (s.seq ?? 0)) {
      G.lastSeq = Math.max(G.lastSeq ?? 0, s.seq ?? 0);
    }
    if (G._applyInFlightSeq === (s.seq ?? 0)) G._applyInFlightSeq = null;
  }

  /**
   * Overlapping applies (poll + action response + queue flush) can finish out of order:
   * an older snapshot's long log-sync used to commit last and roll the board back to a
   * stale seq (CPU then acted on a hand/prompt that no longer existed).
   */
  global.applyStateUpdate = async function applyStateUpdate(s) {
    try {
      return await applyStateUpdateInner(s);
    } finally {
      const seq = s?.seq ?? 0;
      if (G._newestAppliedRoom !== G.roomId) {
        G._newestAppliedRoom = G.roomId;
        G._newestAppliedBoard = null;
      }
      const done = G._newestAppliedBoard;
      if (!done || seq >= (done.seq ?? 0)) {
        G._newestAppliedBoard = s;
      } else if (!G.isSpectator && !G.isTutorial && (G.gameState?.seq ?? 0) < (done.seq ?? 0)) {
        TCG_DEBUG.warn('state', 'older apply finished last — restoring newer board', {
          applied: seq, board: G.gameState?.seq, newest: done.seq,
        });
        G.gameState = done;
        G.lastSeq = Math.max(G.lastSeq ?? 0, done.seq ?? 0);
        if (typeof renderGame === 'function') renderGame(done, { skipLog: true });
      }
    }
  };

  global.enqueuePendingState = function enqueuePendingState(s) {
    if (!s) return;
    const seq = s.seq ?? 0;
    const boardSeq = G.gameState?.seq ?? 0;
    const last = G.lastSeq ?? 0;
    // Allow queue when the board is still behind even if lastSeq was bumped early.
    if (seq <= last && seq <= boardSeq) return;
    const q = G._pendingStateQueue || [];
    // Full get_state boards are large (log + zones). During Live Start / spectacle
    // holds every seq used to push another snapshot → Chrome memory spikes /
    // Page Unresponsive. Keep only the oldest still-owed board (transition prev)
    // and the newest (authoritative catch-up). Never drop a live_set snapshot when
    // the newest state already blew past LIVE placement — that skipped the phase UI.
    let oldest = null;
    let liveSetSnap = null;
    const isLiveSetPh = (ph) => ph === 'live_set' || ph === 'live_set_first' || ph === 'live_set_second';
    for (let i = 0; i < q.length; i++) {
      const st = q[i];
      const stSeq = st?.seq ?? 0;
      if (stSeq <= Math.min(last, boardSeq) || stSeq >= seq) continue;
      if (isLiveSetPh(st?.phase)) liveSetSnap = st;
      if (!oldest || stSeq < (oldest.seq ?? 0)) oldest = st;
    }
    if (!liveSetSnap && isLiveSetPh(s?.phase)) liveSetSnap = s;
    if (liveSetSnap && !isLiveSetPh(s?.phase) && isLiveSetPh(liveSetSnap.phase)) {
      oldest = liveSetSnap;
    }
    G._pendingStateQueue = oldest ? [oldest, s] : [s];
  };

  const LIVE_POLL_HOLD_WATCHDOG_MS = 8000;

  function clearLivePollHoldWatchdog() {
    if (G._livePollHoldWatchdog) {
      clearTimeout(G._livePollHoldWatchdog);
      G._livePollHoldWatchdog = null;
    }
  }

  /**
   * Soft Main heal only: clear a stuck poll hold when playback is already idle.
   * Never abort LiveRoundDirector / close spectacle (0343150 watchdog did that
   * and skipped Live animations / desynced clients until refresh).
   */
  function livePollHoldWatchdogMayRelease(state) {
    const guards = global.LLTCG_PRESENTATION_GUARDS;
    if (guards && typeof guards.livePollHoldWatchdogMayRelease === 'function') {
      return guards.livePollHoldWatchdogMayRelease(state, {
        liveRoundPlayback: !!G._liveRoundPlaybackActive,
        spectacleGate: !!G._liveSpectacleGateRunning,
        liveShowRunner: !!G._liveShowRunnerActive,
        perfSpectacle: !!G._perfSpectacleActive,
        directorActive: typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active,
      });
    }
    const ph = state?.phase;
    const stage = state?.live_show?.stage;
    const onSettledMain = ph === 'main_first' || ph === 'main_second'
      || ph === 'active_first' || ph === 'active_second';
    const liveBusy = !!(stage && stage !== 'done')
      || ph === 'live_start_effects' || ph === 'live_performance_first'
      || ph === 'live_performance_second' || ph === 'live_judge'
      || ph === 'live_success_effects' || ph === 'live_set'
      || G._liveRoundPlaybackActive || G._liveSpectacleGateRunning
      || G._liveShowRunnerActive || G._perfSpectacleActive
      || (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active);
    return onSettledMain && !liveBusy;
  }

  function armLivePollHoldWatchdog() {
    clearLivePollHoldWatchdog();
    G._livePollHoldWatchdog = setTimeout(function livePollHoldWatchdogTick() {
      G._livePollHoldWatchdog = null;
      if (!G._livePollHold) return;
      const s = G.gameState;
      if (livePollHoldWatchdogMayRelease(s)) {
        TCG_DEBUG.warn('poll', 'live poll hold watchdog — soft release on idle Main');
        releaseLivePolls({ forceResume: true });
        return;
      }
      // Still in a legal hold window — check again later, do not nuke presentation.
      G._livePollHoldWatchdog = setTimeout(livePollHoldWatchdogTick, LIVE_POLL_HOLD_WATCHDOG_MS);
    }, LIVE_POLL_HOLD_WATCHDOG_MS);
  }

  global.holdLivePolls = function holdLivePolls() {
    if (!G._livePollHold) TCG_DEBUG.log('poll', 'holdLivePolls');
    G._livePollHold = true;
    G._livePollHoldAt = Date.now();
    armLivePollHoldWatchdog();
  };

  global.releaseLivePolls = function releaseLivePolls(opts = {}) {
    clearLivePollHoldWatchdog();
    G._livePollHoldAt = 0;
    const wasHeld = !!G._livePollHold;
    G._livePollHold = false;
    if (!wasHeld && !opts.forceResume) return;
    TCG_DEBUG.log('poll', 'releaseLivePolls', { forceResume: !!opts.forceResume, wasHeld });
    if (!G.polling) return;
    // Always re-arm sync. Spectacle chrome may still be up while waiting on the
    // opponent's live_show ack — polls are allowed then, and skipping resume left
    // one client stale until the ~3.2s safety poll (looks like "their turn").
    if (G.syncEnabled && G.syncTicket && typeof scheduleDeferredSyncPull === 'function') {
      scheduleDeferredSyncPull(250);
    } else if (typeof resumePollingTick === 'function') {
      resumePollingTick(250);
    }
  };

  global.releaseLivePollsAndFlush = function releaseLivePollsAndFlush() {
    releaseLivePolls();
    flushPendingState();
    // Defer recovery so runLiveSpectacleGate's finally cannot synchronously re-enter the gate
    // (that path used to chain release → recovery → gate → release → poll=0).
    if (typeof tryFlushSpectacleRecovery === 'function') {
      clearTimeout(G._spectacleRecoveryTimer);
      G._spectacleRecoveryTimer = setTimeout(() => {
        G._spectacleRecoveryTimer = null;
        tryFlushSpectacleRecovery();
      }, 0);
    }
  };

  global.flushPendingState = function flushPendingState() {
    if (typeof global.isReplayViewing === 'function' && global.isReplayViewing() && !G._replayForwardApply) return;
    // A round with no Lives is being shown. Its helpers drop G.animating between steps, and a
    // flush then (the CPU's next action asks for one) painted the next turn's board over it:
    // the storage cards blinked and vanished at once. The round flushes the queue when it ends.
    if (G._emptyRoundPresentingSeq != null && (G._emptyLiveRoundHoldUntil || 0) > Date.now()) return;
    const q = G._pendingStateQueue;
    if (!q?.length) {
      // Do NOT schedule a sync pull on every empty flush — that re-arms poll=0 forever
      // whenever apply/release ends with an empty queue. Catch-up is owned by SSE
      // (onSyncStateEvent), releaseLivePolls → resumePollingTick, and explicit pulls.
      return;
    }
    const next = q[0];
    const guards = global.LLTCG_PRESENTATION_GUARDS;
    const holdFlags = presentationFlagsFromG();
    // Only End Main / phase handoffs abort presentation mid-flight — not board catch-up.
    const forceAdvance = !!(G._actionApplyEpoch
      && !((G._emptyLiveRoundHoldUntil || 0) > Date.now())
      && !tutorialOwesLiveShow(next)
      // An owed "No Lives" round is shown, not forced in (see onState).
      && !emptyLiveRoundOwed(G.gameState, next)
      && guards?.isTurnAdvanceSnapshot?.(G.gameState, next)
      && guards?.mayForceApplyHeldSnapshot?.(G.gameState, next, holdFlags));
    if (isPresentationSuperseded() && !forceAdvance) return;
    if (G.animating && !forceAdvance) return;
    q.shift();
    TCG_DEBUG.log('state', 'flush pending', { seq: next?.seq, remaining: q.length, forceAdvance });
    const boardSeq = G.gameState?.seq ?? 0;
    const nextSeq = next?.seq ?? 0;
    if (next && (nextSeq > (G.lastSeq ?? 0) || nextSeq > boardSeq)) {
      const cur = G.gameState;
      if (cur && typeof liveSpectaclePendingForTransition === 'function'
          && liveSpectaclePendingForTransition(cur, next)) {
        TCG_DEBUG.log('state', 'flush pending: spectacle still owed — apply queued state', { seq: next.seq });
      }
      if (forceAdvance) {
        void applyTurnAdvanceNow(next);
      } else {
        applyStateUpdate(next);
      }
    }
    tryFlushSpectacleRecovery();
  };

  /**
   * Safety net for a stuck post-judge hold. After a successful Live the board keeps the old Live
   * storage on the mat (`_liveStorageOutcomePending` + `_livePostRevealBoard`) until the
   * Live → Success flight hands off. If that hand-off never ran (flight superseded by the next
   * state, a filtered race), the flag stayed set and the card graphic sat in Live storage next to
   * the Success pile until the next round reset it. Only acts on a settled Main/Active board whose
   * server Live zones are empty, with every presentation flag idle for a moment, so it can never
   * cut a flight short.
   */
  const GHOST_IDLE_MS = 1500;
  let ghostSince = 0;
  function liveStorageGhostWatchTick() {
    const G_ = global.G;
    if (!G_ || (!G_._liveStorageOutcomePending && !G_._livePostRevealBoard)) { ghostSince = 0; return; }
    const s = G_.gameState;
    const ph = s?.phase;
    const mainLike = ph === 'main_first' || ph === 'main_second' || ph === 'active_first' || ph === 'active_second';
    const director = typeof global.LiveRoundDirector !== 'undefined' && global.LiveRoundDirector.active;
    const busy = G_.animating || G_._perfSpectacleActive || G_._liveSpectacleGateRunning
      || G_._liveRoundPlaybackActive || G_._liveWrDiscardInProgress || G_._livePollHold
      || G_._liveShowRunnerActive || director || (G_._pendingStateQueue && G_._pendingStateQueue.length);
    const liveLeft = ['p1', 'p2'].some((pid) => (s?.players?.[pid]?.live_zone || []).some(Boolean));
    if (!s || s.status === 'finished' || !mainLike || s.pending_prompt || busy || liveLeft) { ghostSince = 0; return; }
    const now = Date.now();
    if (!ghostSince) { ghostSince = now; return; }
    if (now - ghostSince < GHOST_IDLE_MS) return;
    ghostSince = 0;
    global.__liveStorageGhostFired = (global.__liveStorageGhostFired || 0) + 1;
    TCG_DEBUG.warn('live', 'clearing stuck post-judge Live storage hold', { seq: s.seq, phase: ph });
    try {
      if (typeof global.commitLiveRoundAfterOutcomes === 'function') {
        global.commitLiveRoundAfterOutcomes(s);
      } else {
        G_._liveStorageOutcomePending = false;
        G_._livePostRevealBoard = null;
      }
      if (typeof global.syncLiveStorageSlotsFromState === 'function') {
        global.syncLiveStorageSlotsFromState(G_.gameState || s, G_.playerId);
      }
    } catch (e) {
      G_._liveStorageOutcomePending = false;
      G_._livePostRevealBoard = null;
      TCG_DEBUG.warn('live', 'stuck-hold cleanup failed', e);
    }
  }
  if (!global.__liveStorageGhostWatch) {
    global.__liveStorageGhostWatch = setInterval(liveStorageGhostWatchTick, 500);
  }
  global.liveStorageGhostWatchTick = liveStorageGhostWatchTick;

  /**
   * Match watchdog — a hung win/loss presentation used to need a manual refresh.
   *  1. A finished match whose win overlay never opens (final-round presentation or queued apply
   *     wedged) is forced onto the win screen after FINISH_STALL_MS.
   *  2. Presentation chrome that stays busy with no state / cursor / spectacle-phase progress for
   *     PRESENTATION_STALL_MS (polls held, so even the finished state never arrives) reloads the page
   *     once; the saved session restores the board or the win screen exactly like a manual refresh.
   * The server advances a stuck Live show itself after 25s (PvP) / 90s (solo), so any real show beats
   * these limits. Never acts while hidden, with a skill prompt open, or outside a live player seat.
   */
  const MATCH_WATCH_TICK_MS = 1000;
  let mwFinishedAt = 0;
  let mwFinishedRoom = null;
  let mwForced = false;
  let mwBusySince = 0;
  let mwLastSig = '';

  function matchWatchReset() {
    mwFinishedAt = 0; mwFinishedRoom = null; mwForced = false; mwBusySince = 0; mwLastSig = '';
  }

  /**
   * The Live show runner raises the finish flag while it plays the last verdict. If that
   * never comes back and a safety net has to open the win screen, the flag must not stay
   * up: the poll gate would keep every later poll on this finished board out (rematch,
   * ranked follow-up). An applyFinishedState that is still running keeps its flag.
   */
  function releaseOrphanFinishHold(G_) {
    if (G_ && !((G_._finishApplyInFlight || 0) > 0)) G_._finishLivePresentationActive = false;
  }

  function matchWatchForceWin(G_, fin) {
    TCG_DEBUG.warn('state', 'match watchdog — win overlay never opened, forcing it', { seq: fin?.seq });
    try {
      if (typeof global.abortGameplayPresentation === 'function') {
        global.abortGameplayPresentation({ skipAbortFlag: true });
      }
    } catch (e) { /* ignore */ }
    G_.animating = false;
    G_._perfSpectacleActive = false;
    G_._liveRoundPlaybackActive = false;
    G_._liveSpectacleGateRunning = false;
    G_._liveShowRunnerActive = false;
    G_._livePostRevealBoard = null;
    G_._liveStorageOutcomePending = false;
    releaseOrphanFinishHold(G_);
    try {
      if (G_.gameState !== fin) {
        G_.gameState = fin;
        G_.lastSeq = Math.max(G_.lastSeq ?? 0, fin.seq ?? 0);
      }
      if (typeof global.renderGame === 'function') global.renderGame(fin, { skipLog: true });
    } catch (e) { TCG_DEBUG.warn('state', 'match watchdog render failed', e); }
    if (typeof global.showWin === 'function') {
      global.showWin(fin, { expectRoomId: G_.roomId, expectEpoch: G_._gameSessionEpoch });
    }
  }

  /** #369: clear wedged Live chrome when the server board already moved on (no reload). */
  global.forceAbortStuckPostLivePresentation = function forceAbortStuckPostLivePresentation(reason) {
    const G_ = global.G;
    // A round with no Lives is still being shown (time-boxed, so a real hang heals after it).
    // A finished match or a Tour result still gets through.
    if ((G_?._emptyLiveRoundHoldUntil || 0) > Date.now() && G_?.gameState?.status !== 'finished'
        && !/^tour:/.test(reason || '')) {
      TCG_DEBUG.log('state', 'skip post-Live abort: empty round still showing', { reason: reason || '' });
      return;
    }
    TCG_DEBUG.warn('state', 'force abort stuck post-Live presentation', { reason: reason || '', phase: G_?.gameState?.phase });
    try {
      if (typeof global.abortStuckLiveRoundPlayback === 'function') {
        global.abortStuckLiveRoundPlayback(reason || 'post-Live soft abort');
      }
    } catch (e) { /* ignore */ }
    try {
      if (typeof global.abortGameplayPresentation === 'function') {
        global.abortGameplayPresentation({ skipAbortFlag: true });
      }
    } catch (e) { /* ignore */ }
    if (!G_) return;
    G_.animating = false;
    G_._perfSpectacleActive = false;
    G_._liveSpectacleGateRunning = false;
    G_._liveRoundPlaybackActive = false;
    G_._liveShowRunnerActive = false;
    G_._livePollHold = false;
    G_._perfHeartCheckHold = false;
    G_._livePostRevealBoard = null;
    G_._liveStorageOutcomePending = false;
    G_._presentationAborted = false;
    releaseOrphanFinishHold(G_);
    try {
      if (typeof global.LiveRoundDirector !== 'undefined' && global.LiveRoundDirector.active) {
        global.LiveRoundDirector.end(reason || 'post-Live soft abort');
      }
    } catch (e) { /* ignore */ }
    try {
      if (typeof global.perfCloseSpectacle === 'function') global.perfCloseSpectacle();
    } catch (e) { /* ignore */ }
    try {
      if (typeof global.perfClearHeartCheckHold === 'function') global.perfClearHeartCheckHold();
    } catch (e) { /* ignore */ }
    try {
      if (typeof global.releaseLivePolls === 'function') {
        global.releaseLivePolls({ forceResume: true });
      }
    } catch (e) { /* ignore */ }
    try {
      if (G_.gameState && typeof global.renderGame === 'function') {
        global.renderGame(G_.gameState, { skipLog: true });
      }
    } catch (e) { /* ignore */ }
    try {
      if (G_.gameState?.status === 'finished' && typeof global.showWin === 'function') {
        const winOpen = !!document.getElementById('overlay-win')?.classList.contains('open');
        if (!winOpen) {
          global.showWin(G_.gameState, { expectRoomId: G_.roomId, expectEpoch: G_._gameSessionEpoch });
        }
      }
    } catch (e) { /* ignore */ }
  };

  function matchWatchdogTick() {
    const G_ = global.G;
    const guards = global.LLTCG_PRESENTATION_GUARDS;
    const notPlayer = !G_ || !G_.roomId || !G_.token || G_.isTutorial || G_.replayMode || G_.isSpectator;
    if (notPlayer || !guards || typeof guards.finishedStallAction !== 'function') { matchWatchReset(); return; }
    const now = Date.now();
    const ov = global.__matchWatchdogMs || {};
    const board = G_.gameState;
    const onGame = document.querySelector('.screen.active')?.id === 'screen-game';

    // 1) finished match, no win overlay
    const fin = (G_._finishedSeenState && G_._finishedSeenRoom === G_.roomId)
      ? G_._finishedSeenState
      : (board?.status === 'finished' ? board : null);
    if (fin && onGame) {
      if (!mwFinishedAt || mwFinishedRoom !== G_.roomId) {
        mwFinishedAt = now; mwFinishedRoom = G_.roomId; mwForced = false;
      }
      const winOpen = !!document.getElementById('overlay-win')?.classList.contains('open');
      if (winOpen) { mwForced = true; }
      const act = guards.finishedStallAction({
        now, finishedSeenAt: mwFinishedAt, winOverlayOpen: winOpen, forced: mwForced, finishStallMs: ov.finish,
      });
      if (act === 'force_win') {
        mwForced = true;
        matchWatchForceWin(G_, G_._finishedSeenState && G_._finishedSeenRoom === G_.roomId ? G_._finishedSeenState : fin);
      }
    } else {
      mwFinishedAt = 0; mwFinishedRoom = null; mwForced = false;
    }

    // 2) presentation busy with zero progress
    const director = typeof global.LiveRoundDirector !== 'undefined' && !!global.LiveRoundDirector.active;
    const busy = !!(G_.animating || G_._perfSpectacleActive || G_._liveSpectacleGateRunning
      || G_._liveRoundPlaybackActive || G_._liveShowRunnerActive || G_._livePollHold || director);
    const sig = [
      board?.seq, board?.phase, board?.live_show?.stage, board?.live_show?.stage_seq,
      G_.lastSeq, G_._perfSpectaclePhase || '', (G_._pendingStateQueue || []).length, G_.roomId,
      // A finished board the Live show runner holds before it is current: progress too.
      G_._finishedSeenState?.seq ?? '',
    ].join('|');
    if (!busy || sig !== mwLastSig || document.hidden) mwBusySince = now;
    mwLastSig = sig;
    let lastReloadAt = 0;
    try { lastReloadAt = Number(sessionStorage.getItem('tcg_stall_reload_at') || 0); } catch (e) { /* ignore */ }
    const serverSettled = !!(guards.isPostLiveSettledBoard?.(board)
      || (fin && (board?.status === 'finished' || !!fin)));
    const act2 = guards.presentationStallAction({
      busy, busySince: mwBusySince, now, hidden: document.hidden, hasPrompt: !!board?.pending_prompt,
      finished: board?.status === 'finished' || !!fin, notPlayerSession: !onGame, lastReloadAt,
      stallMs: ov.stall, postLiveStallMs: ov.postLive, serverSettled,
    });
    if (act2 === 'soft_abort') {
      TCG_DEBUG.warn('state', 'match watchdog — soft-abort stuck post-Live presentation', {
        seq: board?.seq, phase: board?.phase, stage: board?.live_show?.stage || null,
      });
      mwBusySince = now;
      global.forceAbortStuckPostLivePresentation('watchdog: post-Live soft abort');
      return;
    }
    if (act2 === 'reload') {
      // Prefer soft abort once more before a reload that historically re-froze (#369).
      if (serverSettled) {
        TCG_DEBUG.warn('state', 'match watchdog — soft-abort before reload', {
          seq: board?.seq, phase: board?.phase,
        });
        mwBusySince = now;
        global.forceAbortStuckPostLivePresentation('watchdog: pre-reload soft abort');
        return;
      }
      TCG_DEBUG.warn('state', 'match watchdog — presentation stalled, reloading to resume', {
        seq: board?.seq, phase: board?.phase, stage: board?.live_show?.stage || null,
        flags: { anim: !!G_.animating, spec: !!G_._perfSpectacleActive, hold: !!G_._livePollHold, runner: !!G_._liveShowRunnerActive },
      });
      mwBusySince = now;
      try { sessionStorage.setItem('tcg_stall_reload_at', String(now)); } catch (e) { /* ignore */ }
      try { if (typeof global.saveActiveGameSession === 'function') global.saveActiveGameSession(); } catch (e) { /* ignore */ }
      const reload = global.__matchWatchdogReloadFn || function () { global.location.reload(); };
      reload();
    }
  }
  if (!global.__matchWatchdog) {
    global.__matchWatchdog = setInterval(matchWatchdogTick, MATCH_WATCH_TICK_MS);
  }
  global.matchWatchdogTick = matchWatchdogTick;
  global.matchWatchdogReset = matchWatchReset;

  const _origOnState = global.onState;
  if (typeof _origOnState === 'function' && !_origOnState.__matchWatchHooked) {
    const hooked = function onStateWithMatchWatch(s) {
      try {
        if (s && s.status === 'finished') {
          global.G._finishedSeenState = s;
          global.G._finishedSeenRoom = global.G.roomId;
        } else if (s) {
          global.G._finishedSeenState = null;
          global.G._finishedSeenRoom = null;
        }
      } catch (e) { /* ignore */ }
      return _origOnState.apply(this, arguments);
    };
    hooked.__matchWatchHooked = true;
    global.onState = hooked;
  }

  const _origApplyStateUpdate = global.applyStateUpdate;
  if (typeof _origApplyStateUpdate === 'function' && !_origApplyStateUpdate.__stampsHooked) {
    const wrapped = async function applyStateUpdateWithStamps(s) {
      await _origApplyStateUpdate(s);
      global.TCG_STAMPS?.syncGameUi?.(s);
      global.TCG_STAMPS?.onState?.(s);
    };
    wrapped.__stampsHooked = true;
    global.applyStateUpdate = wrapped;
  }

})(window);
