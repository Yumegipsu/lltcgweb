/**
 * LIVE Performance spectacle — gating, presentLiveRound, yell stack, judge UI.
 * Loaded after the main index.html script so shared helpers (el, enrichCard, etc.) exist.
 * CSS for #perf-spectacle remains in index.html.
 */
'use strict';

/** Portrait mid-range / reduced-motion: skip heavy spectacle paths. */
function tcgSpectacleReduced() {
  try {
    if (window.TCG_LOW_END) return true;
    if (document.documentElement.classList.contains('tcg-low-end')) return true;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return true;
  } catch (_) { /* ignore */ }
  return false;
}

/** Slideshow tutorial (state snapshots) — never run the real Performance show. */
function isSlideshowTutorial() {
  return !!(G.isTutorial && !G.tutorialLive);
}

/**
 * Live interactive tutorial: pause the Performance show until the current guide
 * step's spectacle_gate matches (player taps Next), then continue.
 */
function tutorialLiveSpectacleNeedsHold() {
  if (!G.tutorialLive || !G.isTutorial) return false;
  const st = G.tutorialData?.steps?.[G.tutorialStep];
  if (!st) return false;
  if (st.spectacle_gate) return true;
  if (st.kind === 'watch' && st.goal?.type === 'live_judge_reached') return true;
  // cpu_after is still ending LIVE set — Performance teaching steps are next.
  if (st.goal?.type === 'end_live_set' || st.id === 'set_live') return true;
  return false;
}

async function awaitTutorialLiveSpectacleGate(gate) {
  if (!G.tutorialLive || !G.isTutorial) return;
  const order = ['intro', 'hearts', 'hearts2', 'pre_yell'];
  const gateIdx = order.indexOf(gate);
  if (gateIdx < 0) return;

  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const currentStep = () => G.tutorialData?.steps?.[G.tutorialStep];

  // Wait until the guide has reached a spectacle-aware step (not still on set_live).
  for (let i = 0; i < 600; i++) {
    if (!G.tutorialLive) return;
    const st = currentStep();
    if (!st) return;
    if (st.spectacle_gate || (st.kind === 'watch' && st.goal?.type === 'live_judge_reached')) break;
    await sleep(80);
  }

  while (G.tutorialLive) {
    const st = currentStep();
    if (!st) return;
    // Watch-through step: no more pause gates.
    if (st.kind === 'watch' && st.goal?.type === 'live_judge_reached') return;
    const stGate = st.spectacle_gate || '';
    const stIdx = order.indexOf(stGate);
    if (stGate === gate) {
      G._tutSpectacleGateReady = gate;
      if (typeof window.TutorialInteractive?.syncStepUi === 'function') {
        window.TutorialInteractive.syncStepUi();
      }
      const stepAt = G.tutorialStep;
      while (G.tutorialLive && G.tutorialStep === stepAt) {
        await sleep(100);
      }
      G._tutSpectacleGateReady = null;
      return;
    }
    // Guide is still on an earlier gate — wait for the player.
    if (stIdx >= 0 && stIdx < gateIdx) {
      await sleep(100);
      continue;
    }
    // Already past this gate.
    if (stIdx > gateIdx) return;
    // No spectacle_gate yet (cpu_after / set_live) — do not fast-forward the show.
    await sleep(100);
  }
}

function liveStorageHasCards(s) {
  if (!s?.players) return false;
  return (s.players.p1?.live_zone?.length || 0) + (s.players.p2?.live_zone?.length || 0) > 0;
}

function liveZoneLiveCards(s) {
  if (!s?.players) return [];
  const cards = [];
  for (const pid of ['p1', 'p2']) {
    for (const c of s.players[pid]?.live_zone || []) {
      if (isLiveTypeCard(c)) cards.push(c);
    }
  }
  return cards;
}

function liveRoundHasLiveCards(s) {
  return liveZoneLiveCards(s).length > 0;
}

/** Debug card tests seed Live storage during Main for [Always] QA — not a live round yet. */
function debugLiveZonePreseedActive(s) {
  if (!s?.debug_card_test?.live_zone_preseed) return false;
  if (isLiveSetPhase(s.phase) || isLiveSpectaclePipelinePhase(s.phase) || s.phase === 'live_success_effects') {
    return false;
  }
  return isMainOrActivePhase(s.phase);
}

function liveRoundHasLiveCardsForRound(s) {
  if (!s) return false;
  if (debugLiveZonePreseedActive(s)) return false;
  return liveRoundHasLiveCards(s);
}

/** Live cards on board or in the live_set placement baseline (optimistic / batched polls). */
function liveRoundBoardHasLiveCards(s) {
  if (liveRoundHasLiveCardsForRound(s)) return true;
  const baseline = G._liveSetStorageBaseline;
  return !!(baseline && liveRoundHasLiveCardsForRound(baseline));
}

function isLiveSetPhase(ph) {
  return ph === 'live_set' || ph === 'live_set_first' || ph === 'live_set_second';
}

function isLeavingLiveSetPhase(prev, next) {
  return isLiveSetPhase(prev?.phase) && !isLiveSetPhase(next?.phase);
}

/** First poll entering live_set — placement is open but the LIVE Phase splash should still show. */
function isEnteringLiveSetPhase(prev, next) {
  return !!prev && !!next && prev.phase !== next.phase && isLiveSetPhase(next.phase);
}

/** Block phase-transition banners during live_set placement, except the entry splash. */
function phaseBannerBlockedByLivePlacement(prev, s) {
  return liveSetPlacementInProgress(s) && !isEnteringLiveSetPhase(prev, s);
}

/** LIVE placement (entering or staying in live_set) — not performance/judge yet. */
function isLiveSetPlacementOnly(prev, next) {
  return isLiveSetPhase(next?.phase) && !isLeavingLiveSetPhase(prev, next);
}

/** True while live_set is open and at least one player has not locked in yet. */
function liveSetPlacementInProgress(s) {
  if (s?.phase !== 'live_set') return false;
  const ready = s.live_ready;
  if (!ready || typeof ready !== 'object') return false;
  return ready.p1 !== true || ready.p2 !== true;
}

/** True when this LIVE round had actual Live cards played (not empty/member-only skip). */
function liveRoundHadLivesPlayed(prev, next, showTurn = null) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (isEmptyLiveSkipTransition(prev, next)) return false;
  if (shouldIgnoreStaleLivePerfSignals(prev, next)) return false;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  if (newLogHasLivePerformance(prev, next)) return true;
  // Strict on Main: do not treat prior-turn log as this transition's Lives.
  const strict = isMainOrActivePhase(next?.phase) && !isLeavingLiveSetPhase(prev, next)
    && prev?.phase !== 'live_start_effects';
  if (logHasLivePerformanceForShowTurn(prev, next, turn, { strict })) return true;
  if (isLeavingLiveSetPhase(prev, next)
      || prev?.phase === 'live_start_effects'
      || next?.phase === 'live_start_effects') {
    if (liveRoundBoardHasLiveCards(prev) || liveRoundBoardHasLiveCards(next)) return true;
    const deferred = G._deferPerfSpectaclePrev;
    if (deferred && liveRoundHasLiveCardsForRound(deferred)) return true;
  }
  return false;
}

/** Client still owes full Performance spectacle playback for this transition. */
/** Lives were played this round and client playback has not finished yet. */
function liveSpectacleStillPending(prev, next, showTurn = null) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  if (turn == null) return false;
  if (emptyLiveRoundAlreadyPresented(turn)) return false;
  return liveRoundHadLivesPlayed(prev, next, turn) && !liveSpectacleDoneForTurn(turn);
}

const LIVE_SHOW_STAGE_ORDER = ['reveal', 'live_start', 'performance', 'outcomes', 'judge', 'done'];
function liveShowStageAtLeast(s, stage) {
  const current = s?.live_show?.stage;
  if (!current) return false;
  return LIVE_SHOW_STAGE_ORDER.indexOf(current) >= LIVE_SHOW_STAGE_ORDER.indexOf(stage);
}

function liveJudgePresentationPending(s = G.gameState) {
  if (!s) return false;
  if (s.live_show && !liveShowStageAtLeast(s, 'judge')) return true;
  if (G._perfSpectacleActive || G._liveSpectacleGateRunning || G._liveRoundPlaybackActive) return true;
  const prev = buildPerfSpectaclePrev(null, s);
  return !!(prev && liveSpectacleStillPending(prev, s));
}

function liveSpectacleOwed(prev, next, showTurn = null) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  if (turn == null) return false;
  if (!liveRoundHadLivesPlayed(prev, next, turn)) return false;
  if (liveSpectacleDoneForTurn(turn)) return false;
  if (emptyLiveRoundAlreadyPresented(turn)) return false;
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return false;
  if (!liveRoundJudgeReady(next)) return false;
  if (pendingPromptBlocksPerfSpectacle(next)) return false;
  return true;
}

/**
 * Like liveSpectacleOwed, but ignores the main→main stale-signal gate.
 * Used to re-arm recovery after a missed show once the server is already on Main.
 * Must NOT re-arm from full-log "performed Live!" alone on ordinary Main→Main polls
 * (that caused stale Performance splash + ghost flips when playing a Member later).
 */
function liveSpectacleStillOwedOnBoard(prev, next, showTurn = null) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  if (turn == null) return false;
  if (liveSpectacleDoneForTurn(turn)) return false;
  if (emptyLiveRoundAlreadyPresented(turn)) return false;
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return false;

  const staleMain = shouldIgnoreStaleLivePerfSignals(prev, next);
  // Ordinary Main→Main (baton / play Member / energy): never re-arm Performance from
  // leftover prior-round boards or historical log markers. That replayed last turn's
  // show after baton and left the board looking "rewound" (#105 / #25).
  // Missed-show recovery belongs on leaving-live-set / catch-up / tab-visible paths.
  if (staleMain) return false;

  const deferredHasLives = !!(G._deferPerfSpectaclePrev
    && liveRoundHasLiveCardsForRound(G._deferPerfSpectaclePrev));
  const boardHasLives = liveRoundBoardHasLiveCards(prev) || liveRoundBoardHasLiveCards(next);

  if (!logHasLivePerformanceForTurn(next, turn)
      && !boardHasLives
      && !deferredHasLives) {
    return false;
  }

  if (!liveRoundJudgeReady(next)) return false;
  if (pendingPromptBlocksPerfSpectacle(next)) return false;
  return true;
}

/** Block main-phase log/phase banners until spectacle completes or round had no Lives. */
function liveSpectaclePendingForTransition(prev, next) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (isEmptyLiveSkipTransition(prev, next) || shouldPresentEmptyLiveRound(prev, next)) return false;
  if (detectPendingLiveSpectacleTurn(prev, next) != null) return true;
  const turn = inferLiveShowTurn(prev, next);
  if (turn == null) return false;
  if (fullLogHasEmptyLiveSkipForTurn(next, turn) && !logHasLivePerformanceForTurn(next, turn)) {
    return false;
  }
  return liveRoundHadLivesPlayed(prev, next, turn)
    && !liveSpectacleDoneForTurn(turn)
    && !emptyLiveRoundAlreadyPresented(turn);
}

/** Either side set a Live card this round — spectacle is mandatory once performance is owed. */
function liveRoundRequiresSpectacle(prev, next, showTurn = null) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  if (!liveRoundHadLivesPlayed(prev, next, turn)) return false;
  if (liveSpectacleDoneForTurn(turn)) return false;
  if (isLiveSetPlacementOnly(prev, next)) return false;
  if (pendingPromptBlocksPerfSpectacle(next)) return false;
  // Must be in/through performance (or this poll just logged it) — not merely leaving live_set.
  const ph = next.phase;
  const performanceOwed = liveRoundJudgeReady(next)
    || isLivePerformancePhase(ph)
    || ph === 'live_judge'
    || newLogHasLivePerformance(prev, next);
  if (!performanceOwed) return false;
  if (liveRoundBoardHasLiveCards(prev) || liveRoundBoardHasLiveCards(next)) return true;
  if (newLogHasLivePerformance(prev, next)
      || logHasLivePerformanceForShowTurn(prev, next, turn, { strict: true })) return true;
  if (resolvedPerfSignalsForTransition(prev, next)) return true;
  return false;
}

/*
 * LIVE_ROUND_ORDER — client playback contract when the server batches live_set..main in one poll.
 * 1 LIVE placement (live_set UI, no spectacle)
 * 2 Opponent reveal (runLiveStorageRevealSequence / playLivePhaseTransition)
 * 3 Live Start prompts (live_start_effects; block spectacle until cleared)
 * 3A Performance spectacle (queuePerformancePhaseBanner + runPerformanceSpectacle)
 * 4-5 Yells, outcomes, judge (inside spectacle)
 * 6 Normal mat view (hold live storage; defer turn commit until step 9)
 * 7-8 Post-live prompts (live_success_effects, pick_judge_success_live)
 * 9 Storage to WR / Success (playDeferredLiveStorageOutcomes)
 * 3B No Lives: empty splash, then step 9 for member bluffs only
 * After: Main Phase / turn banners (flushPostLiveLogBanners)
 * Guard: G._liveRoundPlaybackActive blocks main_* and turn-begin banners until step 9 completes.
 */

function isLiveRoundPlaybackActive() {
  return !!G._liveRoundPlaybackActive
    || !!(typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active
      && !LiveRoundDirector.bannersReleased);
}

function livePlaybackBlocksMainPhaseUi(s, prev) {
  if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.blocksPhaseBanners()) return true;
  if (G._liveRoundPlaybackActive) return true;
  if (G._liveStorageOutcomePending) return true;
  if (!prev || !s) return false;
  const ph = s.phase;
  if (ph !== 'main_first' && ph !== 'main_second' && ph !== 'active_first' && ph !== 'active_second') {
    return false;
  }
  if (liveSpectaclePendingForTransition(prev, s)) return true;
  return false;
}

function nudgeCpuAfterStatePresentation(s) {
  if (!G.isCPU || G.animating || G._perfSpectacleActive || G._liveSpectacleGateRunning) return;
  if (G.tutorialLive && G.tutorialHoldCpu) return;
  ensurePollHoldReleased(s || G.gameState);
  const live = s || G.gameState;
  if (!live) return;
  doCPU(live);
  armWatchdog(live);
}

/**
 * True when the CURRENT performance round already logged a performance result.
 * Round-scoped (anchored at the latest Performance Phase / Live Start Effects
 * marker) so an earlier turn's "performed Live!" never suppresses this round's
 * pre-performance Live Start prompt wait.
 */
function currentRoundLogHasPerformance(next) {
  const log = next?.log || [];
  if (!log.length) return false;
  const start = currentPerformanceRoundLogStart(next);
  for (let i = start; i < log.length; i++) {
    if (/ performed Live! Blades: /.test(log[i]?.msg || '')) return true;
  }
  return false;
}

/** True while this board is still resolving Live Start skills (any performer). */
function isLiveStartPromptResolutionActive(s) {
  if (!s) return false;
  if (s.phase === 'live_start_effects') return true;
  return s.live_show?.stage === 'live_start';
}

function liveStartPromptNeedsWait(next, myId) {
  if (!next) return false;
  // Sequential live_show: the 1st performer may already have "performed Live!"
  // before the 2nd performer's Live Start prompts. Still wait while the server
  // is in live_start_effects / live_show.stage=live_start.
  if (isLiveStartPromptResolutionActive(next)) {
    if (G.isSpectator) return true;
    if (!next.pending_prompt) return true;
    const pr = next.pending_prompt;
    if (PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type)) return false;
    return true;
  }
  // Spectators never receive pending_prompt (only pending_prompt_meta). Still wait
  // out live_start_effects so we do not skip/seal Performance while players choose.
  if (G.isSpectator) {
    if (currentRoundLogHasPerformance(next)) return false;
    return false;
  }
  if (!next.pending_prompt) return false;
  const pr = next.pending_prompt;
  if (PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type)) return false;
  if (next.phase === 'live_success_effects') return false;
  // Only bail once THIS round has actually performed — pre-performance Live Start
  // skills (e.g. optional [Live Start] choices) must resolve before the spectacle.
  if (currentRoundLogHasPerformance(next)) return false;
  const from = next.log?.length ? Math.max(0, next.log.length - 24) : 0;
  const slice = (next.log || []).slice(from);
  if (!slice.some(e => /^=== Live Start Effects/.test(e.msg || ''))) return false;
  return pr.responder === myId || pr.responder === (myId === 'p1' ? 'p2' : 'p1');
}

function shouldPullSkillResolutionDirect() {
  return !!(G._liveRoundPlaybackActive || G._livePollHold || G._liveSpectacleGateRunning || G._perfSpectacleActive);
}

async function pullPromptResolutionState() {
  if (shouldPullSkillResolutionDirect() && typeof pullSkillResolutionState === 'function') {
    return pullSkillResolutionState();
  }
  await pullLatestState(true);
  return G.gameState;
}

async function waitForPipelinePromptResolution(myId, opts = {}) {
  const maxMs = opts.maxMs ?? 120000;
  const start = performance.now();
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  const isResolved = opts.isResolved || ((s) => !s?.pending_prompt);
  let stalePulls = 0;
  while (performance.now() - start < maxMs) {
    if (isPresentationSuperseded()) return;
    const cur = G.gameState || opts.targetState;
    if (!cur) return;
    if (cur.status === 'finished') return;
    if (isResolved(cur)) return;
    const pr = cur.pending_prompt;
    if (pr?.type === 'pick_judge_success_live' && pr?.responder === myId) {
      if (!(typeof isPromptSubmitting === 'function' && isPromptSubmitting(cur))
          && !(G._resolvePromptSentKey && typeof promptIdentityKey === 'function'
            && G._resolvePromptSentKey === promptIdentityKey(cur))) {
        ensurePendingPromptSurfaced(cur, myId);
      }
    }
    const cpuId = (typeof cpuOpponentId === 'function') ? cpuOpponentId() : 'p2';
    if (G.isCPU && pr?.responder === cpuId) {
      doCPU(cur);
      // cpuAct's normal pullLatestState is blocked while live presentation holds polls;
      // without a direct skill pull the client keeps the stale optional_live_start and softlocks.
      await pullPromptResolutionState();
      await sleep(120);
      continue;
    }
    const seqBefore = G.lastSeq ?? 0;
    // Spectators have no pending_prompt — keep polling until the phase advances.
    if (G.isSpectator) {
      await pullPromptResolutionState();
      if ((G.lastSeq ?? 0) > seqBefore || G.gameState?.status === 'finished') {
        stalePulls = 0;
        continue;
      }
      if (G._pendingStateQueue?.length) flushPendingState();
    } else if (pr?.responder === myId && !isMyBlockingPromptOpen(cur)) {
      if (isLiveSuccessDiscardPrompt(cur)) clearLiveSuccessHandDeferral(cur);
      const submitting = (typeof isPromptSubmitting === 'function' && isPromptSubmitting(cur))
        || (G._resolvePromptSentKey && typeof promptIdentityKey === 'function'
          && G._resolvePromptSentKey === promptIdentityKey(cur));
      if (!submitting && (isLiveSuccessDiscardPrompt(cur)
          || pr.type === 'pick_judge_success_live'
          || isMidSpectacleYellRetryPrompt(cur)
          || isPostLiveSkillPrompt(cur)
          || isDeferredLiveSuccessPrompt(cur)
          || isLiveStartPromptResolutionActive(cur)
          || pr.type === 'optional_live_start'
          || (typeof pr.type === 'string' && pr.type.startsWith('live_start_')))) {
        ensurePendingPromptSurfaced(cur, myId);
      }
      if (!isMyBlockingPromptOpen(cur)) await pullPromptResolutionState();
    } else if (pr?.responder === oppId && !G.isCPU) {
      await pullPromptResolutionState();
      if ((G.lastSeq ?? 0) > seqBefore || G.gameState?.status === 'finished') {
        stalePulls = 0;
        continue;
      }
      if (G._pendingStateQueue?.length) flushPendingState();
    } else {
      // Prompt open / waiting on self UI — do not hammer get_state.
      await sleep(300);
      continue;
    }
    if ((G.lastSeq ?? 0) <= seqBefore) {
      stalePulls += 1;
      // Back off when the server seq is not advancing (stuck prompt / same poll=0 body).
      await sleep(Math.min(2500, 250 + stalePulls * 200));
    } else {
      stalePulls = 0;
      await sleep(250);
    }
  }
}

async function awaitLiveStartPromptsIfNeeded(prev, next, myId) {
  if (!liveStartPromptNeedsWait(next, myId)) return;
  // Round-scoped: only skip the wait if THIS round already performed (whole
  // pipeline resolved in one poll), not because an earlier round performed.
  if (currentRoundLogHasPerformance(next)) return;
  TCG_DEBUG.log('live', 'awaitLiveStartPromptsIfNeeded', { spectator: !!G.isSpectator });
  G._awaitingLiveStartPrompts = true;
  try {
    G.gameState = next;
    renderGame(next, { skipLog: true, skipPrompt: false });
    if (!G.isSpectator) ensurePendingPromptSurfaced(next, myId);
    // Soft-merge during this wait returns before the normal doCPU tail — nudge now
    // so a CPU Live Start skill cannot hang presentLiveRound forever.
    if (typeof nudgeCpuAfterStatePresentation === 'function') {
      nudgeCpuAfterStatePresentation(next);
    } else if (G.isCPU && typeof doCPU === 'function') {
      doCPU(next);
    }
    await waitForPipelinePromptResolution(myId, {
      targetState: next,
      isResolved: (s) => {
        if (!s) return true;
        // Spectators: wait until the server leaves the Live Start window.
        if (G.isSpectator) return !isLiveStartPromptResolutionActive(s);
        // Keep waiting while a Live Start skill is still pending (do not use
        // currentRoundLogHasPerformance — 1st performer may already have yelled).
        if (s.pending_prompt && isLiveStartPromptResolutionActive(s)) return false;
        if (s.pending_prompt && s.phase === 'live_start_effects') return false;
        return !s.pending_prompt || s.phase !== 'live_start_effects';
      },
    });
  } finally {
    G._awaitingLiveStartPrompts = false;
  }
}

/** Batched polls skip live_start_effects — show the Live Start banner before the spectacle. */
async function presentSkippedLiveStartBanners(prev, next, myId) {
  if (!prev || !next) return;
  if (liveStartPromptNeedsWait(next, myId)) return;
  const logFrom = prev.log?.length || 0;
  const slice = (next.log || []).slice(logFrom);
  if (!slice.some(e => /^=== Live Start Effects/.test(e.msg || ''))) return;
  if (G._liveStartBannerPresentedSeq === (next.seq ?? 0)) return;
  const liveStartEntry = slice.find(e => /^=== Live Start Effects/.test(e.msg || ''));
  const banner = parseLogToBanner(liveStartEntry?.msg || '=== Live Start Effects ===', 'live', next, myId, prev, logFrom);
  if (!banner) return;
  G._liveStartBannerPresentedSeq = next.seq ?? 0;
  queueCenterBanner(banner);
  await waitForBannersIdle();
}

function pickSpectacleStateForPerf(finalNext) {
  const candidates = [finalNext, G._deferredLiveState, G.gameState].filter(Boolean);
  if (!candidates.length) return finalNext;
  const hasPerfFields = (st) => !!(
    st?._live_perf_snapshot || st?.live_perf_success
    || st?._live_round_success_snapshot || st?.live_round_success
    || st?._yell_reveal_snapshot || st?.yell_reveal
  );
  let best = finalNext || candidates[0];
  for (const c of candidates) {
    const cSeq = c.seq ?? 0;
    const bestSeq = best.seq ?? 0;
    if (cSeq > bestSeq) {
      best = c;
      continue;
    }
    if (cSeq === bestSeq && hasPerfFields(c) && !hasPerfFields(best)) best = c;
  }
  return best;
}

async function awaitResolvePostLivePrompts(prev, next, myId, opts = {}) {
  if (!G._liveRoundPostSpectacleReady) return next;
  await playLiveSuccessDeferredEffects(prev, next, myId, opts.newEntries || []);
  clearLiveSuccessHandDeferral(next);
  clearDeferredPromptState();
  const latest = pickLatestStateForPlayback(G.gameState) || pickLatestStateForPlayback(next) || G.gameState || next;
  const pr = latest?.pending_prompt;
  if (!pr) {
    // Do not pass gate-entry `next` — it may still carry a resolved Live Start / Kurage prompt.
    ensurePendingPromptSurfaced(latest, myId);
    return latest;
  }
  const postLive = isPostLiveSkillPrompt(latest);
  if (!postLive) {
    ensurePendingPromptSurfaced(latest, myId);
    return latest;
  }
  TCG_DEBUG.log('live', 'awaitResolvePostLivePrompts', { type: pr.type, phase: latest.phase });
  ensurePendingPromptSurfaced(latest, myId);
  await waitForPipelinePromptResolution(myId, {
    targetState: latest,
    isResolved: (s) => {
      if (!s) return true;
      const ph = s.phase;
      if (ph === 'live_success_effects' || ph === 'live_judge') {
        return !s.pending_prompt;
      }
      if (s.pending_prompt && isPostLiveSkillPrompt(s)) return false;
      return true;
    },
  });
  const settled = pickLatestStateForPlayback(G.gameState) || G.gameState || latest;
  ensurePendingPromptSurfaced(settled, myId);
  return settled;
}

function newLogEntries(prev, next) {
  const from = prev?.log?.length || 0;
  return (next?.log || []).slice(from);
}

function newLogHasLivePerformance(prev, next) {
  return newLogEntries(prev, next).some(e => / performed Live! Blades: /.test(e.msg || ''));
}

function inferLiveShowTurn(prev, next) {
  if (prev && isLiveSetPhase(prev.phase) && prev.turn != null) return prev.turn;
  if (next?.turn != null && prev?.turn != null && next.turn > prev.turn) return prev.turn;
  if (prev?.turn != null) return prev.turn;
  return next?.turn ?? 0;
}

function liveSpectacleDoneForTurn(turn) {
  if (turn == null) return false;
  if (G._perfSpectacleDoneTurns?.has(turn)) return true;
  const doneKey = `${turn}:live_show`;
  if (G._perfSpectacleDoneKey === doneKey) return true;
  try {
    const raw = sessionStorage.getItem(PERF_SPECTACLE_DONE_STORAGE_KEY);
    if (raw) {
      const data = JSON.parse(raw);
      if (data?.roomId === G.roomId) {
        if (Array.isArray(data.keys) && data.keys.includes(doneKey)) return true;
        if (data?.key === doneKey) return true;
      }
    }
  } catch (e) {}
  return false;
}

/** Yell/heart Performance flies already ran once for this Live show turn. */
function liveShowPerformancePresentedForTurn(turn) {
  if (turn == null) return false;
  if (G._liveShowPerfPresentedTurns?.has(turn)) return true;
  if (liveSpectacleDoneForTurn(turn)) return true;
  try {
    const key = typeof LIVE_PERF_PRESENTED_STORAGE_KEY === 'string'
      ? LIVE_PERF_PRESENTED_STORAGE_KEY
      : 'tcg_live_perf_presented';
    const raw = sessionStorage.getItem(key);
    if (!raw) return false;
    const data = JSON.parse(raw);
    if (data?.roomId !== G.roomId) return false;
    const turns = Array.isArray(data.turns) ? data.turns : [];
    if (turns.includes(turn)) {
      if (!G._liveShowPerfPresentedTurns) G._liveShowPerfPresentedTurns = new Set();
      for (const t of turns) {
        if (Number.isFinite(t)) G._liveShowPerfPresentedTurns.add(t);
      }
      return true;
    }
  } catch (e) {}
  return false;
}

/** Same-turn second LIVE must not inherit the first show's "already presented" seal. */
function liveShowPerformancePresentedForBoard(board, prior = null) {
  const roundKey = liveShowRoundKey(board, prior);
  if (roundKey != null && G._liveShowPerfPresentedRounds?.has(roundKey)) return true;
  const show = board?.live_show || prior?.live_show;
  if (show?.started_at != null) {
    // Active/new show with its own started_at: turn-only seals do not apply.
    return false;
  }
  const turn = liveShowTurnFromBoards(board, prior);
  return liveShowPerformancePresentedForTurn(turn);
}

function markLiveShowPerformancePresented(turn) {
  if (turn == null || !Number.isFinite(Number(turn))) return;
  const t = Number(turn);
  if (!G._liveShowPerfPresentedTurns) G._liveShowPerfPresentedTurns = new Set();
  G._liveShowPerfPresentedTurns.add(t);
  try {
    const key = typeof LIVE_PERF_PRESENTED_STORAGE_KEY === 'string'
      ? LIVE_PERF_PRESENTED_STORAGE_KEY
      : 'tcg_live_perf_presented';
    sessionStorage.setItem(key, JSON.stringify({
      roomId: G.roomId,
      turns: [...G._liveShowPerfPresentedTurns].sort((a, b) => a - b),
    }));
  } catch (e) {}
}

function markLiveShowPerformancePresentedForBoard(board, prior = null) {
  const roundKey = liveShowRoundKey(board, prior);
  if (roundKey != null) {
    if (!G._liveShowPerfPresentedRounds) G._liveShowPerfPresentedRounds = new Set();
    G._liveShowPerfPresentedRounds.add(roundKey);
  }
  markLiveShowPerformancePresented(liveShowTurnFromBoards(board, prior));
}

/** Undo an early seal so a still-open Performance can replay yell climbs. */
function unmarkLiveShowPerformancePresented(turn) {
  if (turn == null || !Number.isFinite(Number(turn))) return;
  const t = Number(turn);
  if (G._liveShowPerfPresentedTurns) G._liveShowPerfPresentedTurns.delete(t);
  try {
    const key = typeof LIVE_PERF_PRESENTED_STORAGE_KEY === 'string'
      ? LIVE_PERF_PRESENTED_STORAGE_KEY
      : 'tcg_live_perf_presented';
    const turns = G._liveShowPerfPresentedTurns
      ? [...G._liveShowPerfPresentedTurns].sort((a, b) => a - b)
      : [];
    if (!turns.length) sessionStorage.removeItem(key);
    else {
      sessionStorage.setItem(key, JSON.stringify({ roomId: G.roomId, turns }));
    }
  } catch (e) {}
}

function markLiveShowJudgePresented(turn) {
  if (turn == null || !Number.isFinite(Number(turn))) return;
  if (!G._liveShowJudgePresentedTurns) G._liveShowJudgePresentedTurns = new Set();
  G._liveShowJudgePresentedTurns.add(Number(turn));
}

function liveShowJudgePresentedForTurn(turn) {
  if (turn == null) return false;
  return !!G._liveShowJudgePresentedTurns?.has(Number(turn));
}

/**
 * Outcomes / Win-Loss verdict still owed after Yell flies.
 * Server often clears live_show on Success (esp. 3rd Success finish) before the
 * client reaches judge — Performance-presented alone must not skip result popups (#398/#399).
 */
function liveRoundResultsPresentationOwed(prev, next) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (isEmptyLiveSkipTransition(prev, next) || isMemberOnlyLiveStorageRound(prev, next)) {
    return false;
  }
  const turn = inferLiveShowTurn(prev, next);
  if (turn == null) return false;
  if (liveShowJudgePresentedForTurn(turn)) return false;
  if (!liveRoundHadLivesPlayed(prev, next, turn)) return false;
  // Premature done seal (live_show unset mid-show) without a real judge beat.
  if (liveSpectacleDoneForTurn(turn)) return true;
  if (liveShowPerformancePresentedForTurn(turn)) return true;
  const ph = next.phase;
  const showClearedEarly = !next.live_show?.stage
    && !!prev.live_show?.stage
    && prev.live_show.stage !== 'done';
  if (next.status === 'finished' || ph === 'live_judge' || showClearedEarly
      || (typeof isMainOrActivePhase === 'function' && isMainOrActivePhase(ph))) {
    return true;
  }
  return false;
}

/** Drop a premature "spectacle done" seal so judge/results can still play. */
function clearLiveSpectacleDoneForTurn(turn) {
  if (turn == null || !Number.isFinite(Number(turn))) return;
  const t = Number(turn);
  if (G._perfSpectacleDoneTurns) G._perfSpectacleDoneTurns.delete(t);
  const doneKey = `${t}:live_show`;
  if (G._perfSpectacleDoneKey === doneKey) {
    const remaining = G._perfSpectacleDoneTurns && G._perfSpectacleDoneTurns.size
      ? [...G._perfSpectacleDoneTurns].sort((a, b) => a - b)
      : [];
    G._perfSpectacleDoneKey = remaining.length
      ? `${remaining[remaining.length - 1]}:live_show`
      : null;
  }
  try {
    if (!G.roomId) return;
    const raw = sessionStorage.getItem(PERF_SPECTACLE_DONE_STORAGE_KEY);
    if (!raw) return;
    const data = JSON.parse(raw);
    if (data?.roomId !== G.roomId) return;
    const keys = (Array.isArray(data.keys) ? data.keys : [])
      .filter((k) => k !== doneKey);
    if (!keys.length && (!data.key || data.key === doneKey)) {
      sessionStorage.removeItem(PERF_SPECTACLE_DONE_STORAGE_KEY);
      return;
    }
    sessionStorage.setItem(PERF_SPECTACLE_DONE_STORAGE_KEY, JSON.stringify({
      roomId: G.roomId,
      key: G._perfSpectacleDoneKey || keys[keys.length - 1] || data.key || null,
      keys,
    }));
  } catch (e) {}
}

function prepareLiveResultsRecovery(prev, next) {
  if (!liveRoundResultsPresentationOwed(prev, next)) return false;
  const turn = inferLiveShowTurn(prev, next);
  clearLiveSpectacleDoneForTurn(turn);
  return true;
}

/**
 * CPU live_show runner often soft-assigns finished/main + bumps lastSeq before
 * applyFinishedState runs — Win/Loss chrome never plays. Force outcomes→judge here.
 */
async function ensureLiveRoundJudgeResultsPresented(prev, next, myId) {
  if (!prev || !next) return false;
  if (!liveRoundResultsPresentationOwed(prev, next)) return false;
  prepareLiveResultsRecovery(prev, next);
  const showTurn = inferLiveShowTurn(prev, next);
  TCG_DEBUG.log('live', 'ensureLiveRoundJudgeResultsPresented', {
    showTurn,
    status: next.status,
    phase: next.phase,
    hasShow: !!next.live_show?.stage,
  });
  G.animating = true;
  try {
    const perfPrev = (typeof buildPerfSpectaclePrev === 'function'
      ? buildPerfSpectaclePrev(prev, next)
      : null) || prev;
    if (typeof runPerformanceSpectacle === 'function') {
      const ran = await runPerformanceSpectacle(perfPrev, next, myId, {
        forceShowTurn: showTurn,
      });
      if (ran) return true;
    }
    if (typeof presentLiveRound === 'function') {
      await presentLiveRound(prev, next, myId, { forceSpectacleTurn: showTurn });
      return true;
    }
  } finally {
    G.animating = false;
  }
  return false;
}

function restoreLiveShowPerformancePresented() {
  if (!G.roomId) return;
  try {
    const key = typeof LIVE_PERF_PRESENTED_STORAGE_KEY === 'string'
      ? LIVE_PERF_PRESENTED_STORAGE_KEY
      : 'tcg_live_perf_presented';
    const raw = sessionStorage.getItem(key);
    if (!raw) return;
    const data = JSON.parse(raw);
    if (data?.roomId !== G.roomId || !Array.isArray(data.turns)) return;
    G._liveShowPerfPresentedTurns = new Set(
      data.turns.map(Number).filter((n) => Number.isFinite(n))
    );
  } catch (e) {}
}

/** Prefer live_show.turn (including prior) — never post-advance board.turn alone. */
function liveShowTurnFromBoards(board, prior = null) {
  return board?.live_show?.turn
    ?? prior?.live_show?.turn
    ?? inferLiveShowTurn(prior, board);
}

/** Normalize Live instance ids (server freeze uses strings; zone cards may differ). */
function liveCardIidKey(iid) {
  if (iid == null || iid === '') return '';
  return String(iid);
}

function sameLiveIid(a, b) {
  const ka = liveCardIidKey(a);
  const kb = liveCardIidKey(b);
  return !!ka && ka === kb;
}

function normalizeLiveIidList(ids) {
  if (!Array.isArray(ids)) return [];
  const out = [];
  const seen = new Set();
  for (const iid of ids) {
    const key = liveCardIidKey(iid);
    if (!key || seen.has(key)) continue;
    seen.add(key);
    out.push(key);
  }
  return out;
}

/** Stable id for one Live show (same turn can host multiple LIVE rounds). */
function liveShowRoundKey(board, prior = null) {
  const show = board?.live_show || prior?.live_show;
  const turn = liveShowTurnFromBoards(board, prior);
  if (turn == null && !show) return null;
  if (show?.started_at != null) return `${turn ?? '?'}:s${show.started_at}`;
  const pl = show?.played_lives;
  if (pl && (pl.p1?.length || pl.p2?.length)) {
    const fp = ['p1', 'p2']
      .map((pid) => normalizeLiveIidList(pl[pid] || []).slice().sort().join(','))
      .join('|');
    return `${turn}:${fp}`;
  }
  return turn != null ? String(turn) : null;
}

function liveShowPlayedIidsFromBoard(board, pid) {
  if (!board) return [];
  // Active show: trust its freeze exclusively (empty = members-only that side).
  // Falling through to _live_played_snapshot reanimated the prior round's Live
  // (BE3FA0: Just Believe/Love U ghosted into the next same-turn Performance).
  if (board.live_show && Object.prototype.hasOwnProperty.call(board.live_show, 'played_lives')) {
    const fromShow = board.live_show.played_lives?.[pid];
    return normalizeLiveIidList(fromShow);
  }
  const snap = board._live_played_snapshot?.[pid];
  if (Array.isArray(snap) && snap.length) return normalizeLiveIidList(snap);
  return [];
}

function rememberLiveShowPlayedLives(board, prior = null) {
  const roundKey = liveShowRoundKey(board, prior);
  if (roundKey == null) return;
  if (!G._liveShowPlayedIids) G._liveShowPlayedIids = {};
  const out = { p1: [], p2: [] };
  for (const pid of ['p1', 'p2']) {
    const fromBoard = liveShowPlayedIidsFromBoard(board, pid);
    if (fromBoard.length || (board?.live_show && Object.prototype.hasOwnProperty.call(board.live_show, 'played_lives'))) {
      out[pid] = fromBoard;
      continue;
    }
    const fromPrior = liveShowPlayedIidsFromBoard(prior, pid);
    if (fromPrior.length || (prior?.live_show && Object.prototype.hasOwnProperty.call(prior.live_show, 'played_lives'))) {
      out[pid] = fromPrior;
      continue;
    }
    const zone = prior?.players?.[pid]?.live_zone || board?.players?.[pid]?.live_zone || [];
    out[pid] = normalizeLiveIidList(zone
      .filter(c => c && (typeof isLiveTypeCard === 'function' ? isLiveTypeCard(c) : c.card_type === 'ライブ'))
      .map(c => c.instance_id));
  }
  const prev = G._liveShowPlayedIids[roundKey];
  const same = prev
    && (prev.p1 || []).join(',') === out.p1.join(',')
    && (prev.p2 || []).join(',') === out.p2.join(',');
  if (same) return;
  if (out.p1.length || out.p2.length
      || (board?.live_show && Object.prototype.hasOwnProperty.call(board.live_show, 'played_lives'))) {
    G._liveShowPlayedIids[roundKey] = out;
  }
}

function liveShowPlayedIidsForPid(board, pid, prior = null) {
  // Server freeze always wins when present.
  const fromBoard = liveShowPlayedIidsFromBoard(board, pid);
  if (board?.live_show && Object.prototype.hasOwnProperty.call(board.live_show, 'played_lives')) {
    return fromBoard;
  }
  rememberLiveShowPlayedLives(board, prior);
  const roundKey = liveShowRoundKey(board, prior);
  const mem = roundKey != null ? G._liveShowPlayedIids?.[roundKey]?.[pid] : null;
  if (Array.isArray(mem) && mem.length) return normalizeLiveIidList(mem);
  if (fromBoard.length) return fromBoard;
  return liveShowPlayedIidsFromBoard(prior, pid);
}

function hydratePlayedLiveCard(state, pid, iid, extraBoards = []) {
  const want = liveCardIidKey(iid);
  if (!want) return null;
  const boards = [state, G._deferPerfSpectaclePrev, G._livePostRevealBoard, ...extraBoards];
  for (const board of boards) {
    if (!board?.players?.[pid]) continue;
    const pools = [
      board.players[pid].live_zone,
      board.players[pid].success_lives,
      board.players[pid].waiting_room,
    ];
    for (const pool of pools) {
      for (const c of pool || []) {
        if (!sameLiveIid(c?.instance_id, want)) continue;
        let card = c;
        if (typeof isLiveTypeCard === 'function' && !isLiveTypeCard(card)
            && typeof hydrateSpectacleLiveCard === 'function') {
          card = hydrateSpectacleLiveCard(state || board, pid, c) || card;
        }
        if (typeof isLiveTypeCard === 'function' && !isLiveTypeCard(card)) continue;
        return { ...card, instance_id: card.instance_id ?? want, revealed: true };
      }
    }
  }
  if (typeof perfFindRevealedLiveMeta === 'function') {
    for (const board of boards) {
      const meta = perfFindRevealedLiveMeta(board, pid, want);
      if (meta) return { ...meta, instance_id: meta.instance_id ?? want, revealed: true };
    }
  }
  return null;
}

/**
 * Resolve live_show.played_lives for spectacle. Only treat the freeze as complete
 * when every iid hydrates — a partial hit used to early-return and hide the rest
 * of the opponent's Live row during Performance.
 */
function cardsFromPlayedLiveLock(next, pid, lockIds, prev = null) {
  const ids = normalizeLiveIidList(lockIds);
  if (!ids.length) return null;
  const byIid = new Map();
  const note = (card) => {
    if (!card) return;
    const key = liveCardIidKey(card.instance_id);
    if (!key || byIid.has(key)) return;
    let resolved = card;
    if (typeof isLiveTypeCard === 'function' && !isLiveTypeCard(resolved)
        && typeof hydrateSpectacleLiveCard === 'function') {
      resolved = hydrateSpectacleLiveCard(next, pid, card) || resolved;
      if (!isLiveTypeCard(resolved) && prev) {
        resolved = hydrateSpectacleLiveCard(prev, pid, card) || resolved;
      }
    }
    if (typeof isLiveTypeCard === 'function' && !isLiveTypeCard(resolved)) {
      const meta = typeof perfFindRevealedLiveMeta === 'function'
        ? (perfFindRevealedLiveMeta(next, pid, key)
          || (prev && perfFindRevealedLiveMeta(prev, pid, key)))
        : null;
      if (!meta || (typeof isLiveTypeCard === 'function' && !isLiveTypeCard(meta))) return;
      resolved = meta;
    }
    byIid.set(key, { ...resolved, instance_id: resolved.instance_id ?? key, revealed: true });
  };
  for (const iid of ids) {
    note(hydratePlayedLiveCard(next, pid, iid, [prev]));
  }
  if (byIid.size >= ids.length) {
    return ids.map(iid => byIid.get(iid)).filter(Boolean);
  }
  const boards = [next, prev, G._deferPerfSpectaclePrev, G._livePostRevealBoard];
  for (const board of boards) {
    if (!board?.players?.[pid]) continue;
    for (const pool of [
      board.players[pid].live_zone,
      board.players[pid].success_lives,
      board.players[pid].waiting_room,
    ]) {
      for (const c of pool || []) {
        if (!ids.some(id => sameLiveIid(id, c?.instance_id))) continue;
        note(c);
      }
    }
  }
  if (byIid.size >= ids.length) {
    return ids.map(iid => byIid.get(iid)).filter(Boolean);
  }
  // Incomplete: do not return a truncated freeze (caller falls through collectors).
  return null;
}

function liveStorageRevealDoneForTurn(turn) {
  return turn != null && !!G._liveStorageRevealDoneTurns?.has(turn);
}

function markLiveStorageRevealDone(turn) {
  if (turn == null) return;
  if (!G._liveStorageRevealDoneTurns) G._liveStorageRevealDoneTurns = new Set();
  G._liveStorageRevealDoneTurns.add(turn);
}

/** Opponent live-storage flip already scheduled, animating, or face-up on the mat. */
function liveStorageRevealFlipsActive(flipKeys, myId = G.playerId) {
  if ((G._liveStorageRevealAnimCount || 0) > 0) return true;
  if (G._activeCardFlips) return true;
  if (!flipKeys?.size) return false;
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  for (const key of flipKeys) {
    if (G._liveFlipScheduled?.has(key)) return true;
    if (!String(key).startsWith(`${oppId}:`)) continue;
    const iid = String(key).slice(oppId.length + 1);
    for (let i = 0; i < 3; i++) {
      const cardEl = el(`opp-live-${i}`)?.querySelector('.lcard.live-card');
      if (cardEl?.dataset?.iid !== iid) continue;
      if (cardEl.classList.contains('revealed')
          || cardEl.classList.contains('live-storage-flip')) {
        return true;
      }
    }
  }
  return false;
}

/** Flip keys are already face-up in the DOM (animation finished). */
function liveStorageRevealDomComplete(flipKeys, myId = G.playerId) {
  if (!flipKeys?.size) return true;
  const hideBoth = typeof spectatorHandsHidden === 'function' && spectatorHandsHidden();
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  for (const key of flipKeys) {
    const keyStr = String(key);
    let pid = null;
    if (keyStr.startsWith('p1:')) pid = 'p1';
    else if (keyStr.startsWith('p2:')) pid = 'p2';
    if (!pid) continue;
    if (!hideBoth && pid !== oppId) continue;
    const iid = keyStr.slice(pid.length + 1);
    const prefix = pid === myId ? 'my' : 'opp';
    let found = false;
    for (let i = 0; i < 3; i++) {
      const cardEl = el(`${prefix}-live-${i}`)?.querySelector('.lcard.live-card');
      if (cardEl?.dataset?.iid !== iid) continue;
      // Open spectate paints faces without the `.revealed` flip class (broadcast view).
      if (cardEl.classList.contains('revealed')
          || (G.isSpectator && !hideBoth && typeof liveStorageCardShowsFace === 'function'
            && liveStorageCardShowsFace(cardEl)
            && !cardEl.classList.contains('live-storage-facedown'))) {
        found = true;
        break;
      }
    }
    if (!found) return false;
  }
  return true;
}

function candidateLiveShowTurns(prev, next) {
  const turns = new Set();
  const inferred = inferLiveShowTurn(prev, next);
  if (inferred != null) turns.add(inferred);
  if (prev?.turn != null) turns.add(prev.turn);
  if (next?.turn != null) turns.add(next.turn);
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  const dkTurn = parseInt(String(perfSpectacleTurnKey(perfPrev, next)).split(':')[0], 10);
  if (Number.isFinite(dkTurn)) turns.add(dkTurn);
  const undone = scanUndoneLiveSpectacleTurn(next, prev);
  if (undone != null) turns.add(undone);
  return [...turns].filter(t => t >= 1);
}

/** Single show-turn for this transition — avoids treating an earlier round's done-key as current. */
function primaryLiveShowTurn(prev, next) {
  const pending = detectPendingLiveSpectacleTurn(prev, next);
  if (pending != null) return pending;
  return inferLiveShowTurn(prev, next);
}

function spectacleDoneForTransition(prev, next) {
  const turn = primaryLiveShowTurn(prev, next);
  if (turn == null) return false;
  return liveSpectacleDoneForTurn(turn);
}

function parseTurnMarker(msg) {
  if (!msg) return null;
  let m = msg.match(/^--- Turn (\d+) ---$/);
  if (m) return parseInt(m[1], 10);
  m = msg.match(/^=== Turn (\d+) begins ===$/);
  if (m) return parseInt(m[1], 10);
  return null;
}

function turnAtLogIndex(s, idx) {
  let inTurn = 1;
  const log = s?.log || [];
  for (let i = 0; i <= idx && i < log.length; i++) {
    const t = parseTurnMarker(log[i]?.msg);
    if (t != null) inTurn = t;
  }
  return inTurn;
}

function logSliceHasLivePipelineSignals(slice) {
  return (slice || []).some(e => {
    const msg = e?.msg || '';
    return / performed Live! Blades: /.test(msg)
      || / is performing Live with /.test(msg)
      || msg === '=== Performance Phase ==='
      || msg === '=== Live Show ==='
      || msg === '=== Live Win/Loss Check Phase ===';
  });
}

/** Spectacle recovery only during live pipeline transitions — not main-phase baton pass, etc. */
function spectacleRecoveryContext(prev, next) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return false;
  const slice = newLogEntries(prev, next);
  if (isLeavingLiveSetPhase(prev, next) && !isEmptyLiveSkipTransition(prev, next)) return true;
  if (logSliceHasLivePipelineSignals(slice) || newLogHasLivePerformance(prev, next)) return true;
  if (isLiveSpectaclePipelinePhase(prev.phase) && isMainOrActivePhase(next.phase)) return true;
  if (isLiveSpectaclePipelinePhase(next.phase) && !isLiveSetPhase(next.phase)) return true;
  // Missed show still owed after leaving Live pipeline / catch-up — never from
  // ordinary Main→Main baton/play (see liveSpectacleStillOwedOnBoard staleMain).
  if (isMainOrActivePhase(prev.phase) && isMainOrActivePhase(next.phase)) {
    const showTurn = inferLiveShowTurn(prev, next);
    if (liveSpectacleStillOwedOnBoard(prev, next, showTurn)) return true;
  }
  return false;
}

function scanUndoneLiveSpectacleTurn(s, prev = null) {
  if (!s?.log || isSlideshowTutorial()) return null;
  // Stale main→main baton/play polls must not scan — unless recovery context says a show is still owed.
  if (prev && shouldIgnoreStaleLivePerfSignals(prev, s) && !spectacleRecoveryContext(prev, s)) return null;
  // Inline perf signals only — resolvedPerfSignalsForTransition calls this function and must not recurse.
  const perfCarryoverRecovery = prev
    && isMainOrActivePhase(s?.phase)
    && !isLiveSetPlacementOnly(prev, s)
    && resolvedPerfSignalsInline(s)
    && (newLogHasLivePerformance(prev, s)
        || isLeavingLiveSetPhase(prev, s)
        || spectacleRecoveryContext(prev, s));
  if (prev && !spectacleRecoveryContext(prev, s) && !perfCarryoverRecovery) return null;

  if (prev) {
    if (newLogHasLivePerformance(prev, s)) {
      const showTurn = inferLiveShowTurn(prev, s);
      if (showTurn != null && !liveSpectacleDoneForTurn(showTurn)) return showTurn;
    }
    if (isLeavingLiveSetPhase(prev, s) && !isEmptyLiveSkipTransition(prev, s)) {
      const showTurn = inferLiveShowTurn(prev, s);
      if (showTurn != null && !liveSpectacleDoneForTurn(showTurn)
          && logHasLivePerformanceForShowTurn(prev, s, showTurn)) {
        return showTurn;
      }
    }
  }

  const maxTurn = s.turn ?? 99;
  const candidates = new Set();
  if (s.turn != null) { candidates.add(s.turn); candidates.add(s.turn - 1); }
  let inTurn = 1;
  for (const e of s.log) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (/ performed Live! Blades: /.test(e.msg || '')) {
      candidates.add(inTurn);
      candidates.add(inTurn + 1);
    }
  }
  for (const t of [...candidates].filter(x => x >= 1 && x <= maxTurn && x >= maxTurn - 1).sort((a, b) => b - a)) {
    if (!liveSpectacleDoneForTurn(t) && logHasLivePerformanceForTurn(s, t)) return t;
  }
  return null;
}

function detectPendingLiveSpectacleTurn(prev, next) {
  if (!next || isSlideshowTutorial() || G._perfSpectacleActive) return null;
  const ph = next.phase;
  if (ph === 'coin_flip' || ph === 'setup' || ph === 'waiting') return null;
  if (typeof settledMainBlocksLiveSpectacle === 'function' && settledMainBlocksLiveSpectacle(prev, next)) {
    return null;
  }
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return null;
  if (isEmptyLiveSkipTransition(prev, next) || shouldPresentEmptyLiveRound(prev, next)) return null;

  const showTurn = inferLiveShowTurn(prev, next);
  if (showTurn != null && emptyLiveRoundAlreadyPresented(showTurn)) return null;
  // Member-only / empty LIVE rounds must never arm the Performance gate.
  if (showTurn != null
      && fullLogHasEmptyLiveSkipForTurn(next, showTurn)
      && !logHasLivePerformanceForTurn(next, showTurn)) {
    return null;
  }
  const slice = newLogEntries(prev, next);

  // Match done-key turn (state.turn during live_set) — not log --- Turn N --- markers,
  // which lag behind state.turn until after the Live round resolves.
  if (slice.some(e => / performed Live! Blades: /.test(e.msg || ''))) {
    if (!liveSpectacleDoneForTurn(showTurn) && liveRoundHadLivesPlayed(prev, next, showTurn)) {
      return showTurn;
    }
    return null;
  }

  if (isLeavingLiveSetPhase(prev, next) && liveRoundHadLivesPlayed(prev, next, showTurn)
      && !liveSpectacleDoneForTurn(showTurn)) {
    return showTurn;
  }

  // Many Live Start skills resolve across polls; the poll that finally leaves
  // live_start_effects must still arm reveal + Performance (not only leave-live_set).
  if (prev?.phase === 'live_start_effects' && ph !== 'live_start_effects'
      && showTurn != null && !liveSpectacleDoneForTurn(showTurn)) {
    const deferredHasLives = !!(G._deferPerfSpectaclePrev
      && liveRoundHasLiveCardsForRound(G._deferPerfSpectaclePrev));
    if (liveRoundHadLivesPlayed(prev, next, showTurn)
        || liveRoundBoardHasLiveCards(prev)
        || deferredHasLives
        || logHasLivePerformanceForShowTurn(prev, next, showTurn, { strict: true })
        || isLivePerformancePhase(ph)
        || ph === 'live_judge') {
      TCG_DEBUG.log('live', 'pending spectacle turn (leaving live_start_effects)', { showTurn, phase: ph });
      return showTurn;
    }
  }

  // Only scan undone turns when THIS poll carried live-pipeline log signals.
  // Do not re-arm from bare main/active polls (baton / On Enter / play member).
  if (logSliceHasLivePipelineSignals(slice)) {
    const undone = scanUndoneLiveSpectacleTurn(next, prev);
    if (undone != null && liveRoundHadLivesPlayed(prev, next, undone)
        && !liveSpectacleDoneForTurn(undone)
        && (liveSpectacleOwed(prev, next, undone)
            // Live Start skills still open — keep gate armed.
            || next.phase === 'live_start_effects')) {
      return undone;
    }
  }

  return null;
}

/** Clear done-key from the log/state turn mismatch bug so the current round can replay. */
function ensurePerfSpectacleNotStaleDone(prev, next) {
  if (!prev || !next || !newLogHasLivePerformance(prev, next)) return;
  const showTurn = inferLiveShowTurn(prev, next);
  if (showTurn == null || liveSpectacleDoneForTurn(showTurn)) return;
  restorePerfSpectacleDoneKey();
  const doneTurn = parseInt(String(G._perfSpectacleDoneKey || '').split(':')[0], 10);
  if (!Number.isFinite(doneTurn) || doneTurn === showTurn) return;
  TCG_DEBUG.log('live', 'clear stale perf done key', { doneKey: G._perfSpectacleDoneKey, showTurn });
  // Keep reveal-done markers — wiping them re-arms flip CSS on already-revealed boards.
  clearPerfSpectacleDoneKeysOnly();
}

function shouldRecoverMissedLiveSpectacle(prev, next) {
  if (!next || isSlideshowTutorial()) return false;
  if (settledMainBlocksLiveSpectacle(prev, next)) return false;
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return false;
  if (!spectacleRecoveryContext(prev, next)) return false;
  const showTurn = detectPendingLiveSpectacleTurn(prev, next)
    ?? scanUndoneLiveSpectacleTurn(next, prev)
    ?? inferLiveShowTurn(prev, next);
  if (showTurn == null) return false;
  // Performance yell flies already ran once this turn — do not re-arm legacy gate.
  if (liveShowPerformancePresentedForTurn(showTurn)) return false;
  // Strict on normal transitions; recovery on Main uses the board/log owed check.
  return liveSpectacleOwed(prev, next, showTurn)
    || liveSpectacleStillOwedOnBoard(prev, next, showTurn);
}

function isMainOrActivePhase(ph) {
  return ph === 'main_first' || ph === 'main_second' || ph === 'active_first' || ph === 'active_second';
}

/** Main → main updates (baton, play member) must not treat prior-turn perf snapshots/log as this round. */
function shouldIgnoreStaleLivePerfSignals(prev, next) {
  if (!next || isSlideshowTutorial()) return false;
  const slice = newLogEntries(prev, next);
  if (logSliceHasLivePipelineSignals(slice) || newLogHasLivePerformance(prev, next)) {
    return false;
  }
  if (isLeavingLiveSetPhase(prev, next)) return false;
  if (isLiveSpectaclePipelinePhase(next?.phase)) return false;
  if (isLiveSpectaclePipelinePhase(prev?.phase) && isMainOrActivePhase(next?.phase)) {
    return false;
  }
  return isMainOrActivePhase(prev?.phase) && isMainOrActivePhase(next?.phase);
}

/**
 * Settled Main/Active with no live_show cursor — On Enter, baton, play Member.
 * Performance splash / yell / storage flips must never start from these polls,
 * even if a leftover live_set defer board makes the transition look like leaving LIVE.
 */
function settledMainBlocksLiveSpectacle(prev, next) {
  if (!next || isSlideshowTutorial()) return false;
  if (!isMainOrActivePhase(next.phase)) return false;
  const show = next.live_show;
  if (show?.stage && show.stage !== 'done') return false;
  // In-flight show is legal only while the server is still in the live pipeline.
  if ((G._liveShowRunnerActive || G._perfSpectacleActive || G._liveRoundPlaybackActive)
      && isLiveSpectaclePipelinePhase(next.phase)) {
    return false;
  }
  if (isLeavingLiveSetPhase(prev, next)) return false;
  if (isLiveSpectaclePipelinePhase(prev?.phase) && prev.phase !== 'live_set') return false;
  const slice = newLogEntries(prev, next);
  if (logSliceHasLivePipelineSignals(slice) || newLogHasLivePerformance(prev, next)) return false;
  return isMainOrActivePhase(prev?.phase) || !isLiveSpectaclePipelinePhase(prev?.phase);
}

function sweepStaleCardFlights() {
  const layer = typeof el === 'function' ? el('card-flight-layer') : document.getElementById('card-flight-layer');
  if (!layer) return;
  layer.querySelectorAll('.card-flight').forEach((n) => n.remove());
}

function dropStaleLiveRoundPlaybackBoards(reason) {
  TCG_DEBUG.log('live', 'drop stale live-round playback boards', { reason });
  G._deferPerfSpectaclePrev = null;
  G._liveSetStorageBaseline = null;
  if (!G._liveWrDiscardInProgress) {
    G._livePostRevealBoard = null;
    G._liveStorageOutcomePending = false;
  }
  G._spectacleRecoveryPending = null;
  G._spectacleRecoveryAttempts = 0;
  cancelStalePerformancePhaseSplash();
  el('perf-splash')?.classList.remove('show', 'live-start', 'heart-check');
  // Never sweep card flights for settled-Main / baton heals — that aborted healthy
  // baton legs between sequential clones (post-0343150 regression).
  const r = String(reason || '');
  const skipFlightSweep = /settled Main|On Enter \/ baton|poll: stuck Main/i.test(r);
  if (!skipFlightSweep) sweepStaleCardFlights();
}

function liveStorageFlipPlaybackActive(flipKeys, flipKey) {
  if (flipKeys?.has(flipKey)) return true;
  if (G._liveFlipScheduled?.has(flipKey)) return true;
  if ((G._liveStorageRevealAnimCount || 0) > 0) return true;
  if (G._activeCardFlips) return true;
  if (G._liveRoundPlaybackActive && G._liveRevealFlips?.size) return true;
  if (G._perfSpectacleActive || G._liveSpectacleGateRunning) return true;
  return false;
}

/** Collapse a finished live-storage flip to a static face (or facedown shell). */
function settleLiveStorageFlipCard(cardEl, card) {
  if (!cardEl?.classList.contains('live-storage-flip')) return false;
  // A catch-up flip is turning this card: let it finish instead of snapping it to its face.
  if (typeof liveStorageCatchupFlipRunning === 'function' && liveStorageCatchupFlipRunning(cardEl)) return false;
  card = enrichCard(card);
  const inner = cardEl.querySelector('.live-flip-inner');
  if (card.revealed) {
    if (inner) {
      if (!cardEl.classList.contains('revealed')) cardEl.classList.add('revealed');
      finalizeCardFlip(cardEl);
    } else {
      cardEl.classList.remove('live-storage-flip', 'live-storage-facedown', 'revealed', 'storage-sideways-member');
      cardEl.replaceChildren();
      appendLiveStorageFace(cardEl, card);
      applyCardFoilFx(cardEl, card);
    }
    return true;
  }
  cardEl.classList.remove('live-storage-flip', 'revealed', 'storage-sideways-member');
  cardEl.replaceChildren();
  cardEl.classList.add('live-storage-facedown');
  const shell = document.createElement('div');
  shell.className = 'live-facedown-shell';
  const backFace = document.createElement('div');
  backFace.className = 'live-flip-face live-flip-back';
  // Same as board-render facedown: whole back turned 90deg.
  if (typeof appendLiveFacedownBack === 'function') {
    appendLiveFacedownBack(backFace);
  } else {
    appendLiveStorageBack(backFace, card);
  }
  shell.appendChild(backFace);
  cardEl.appendChild(shell);
  return true;
}

function settleStaleLiveStorageFlipCard(cardEl, card, s, flipKeys, flipKey) {
  if (!cardEl?.classList.contains('live-storage-flip')) return false;
  if (liveStorageFlipPlaybackActive(flipKeys, flipKey)) return false;
  if (G._liveStorageOutcomePending && !card?.revealed) return false;
  return settleLiveStorageFlipCard(cardEl, card);
}

/** Remove live-storage flip shells left over after performance / main-phase polls. */
function sweepStaleLiveStorageFlipDom(s, myId = G.playerId, opts = {}) {
  if (!s?.players || G._perfSpectacleActive || G._liveSpectacleGateRunning) return false;
  if (G._liveStorageRevealRunning) return false;
  if (G._liveRoundPlaybackActive && G._liveRevealFlips?.size) return false;
  const flipKeys = G._liveRevealFlips || new Set();
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  // Closing the performance screen: the board may already be a later state (the round
  // was settled while the results were still up) with storage empty. Cards that still
  // owe a flight to the Success zone / Waiting Room stay on the mat until it plays.
  const held = opts.keepOwedExits ? G._livePostRevealBoard : null;
  const owesExit = (pid, cardEl) => {
    const iid = cardEl?.dataset?.iid;
    if (!held || !iid) return false;
    if (typeof liveStorageStillNeedsOutcomeExits !== 'function'
        || !liveStorageStillNeedsOutcomeExits(held, s)) return false;
    if (typeof liveStorageDepartureLatched === 'function' && liveStorageDepartureLatched(iid)) return false;
    return (held.players?.[pid]?.live_zone || []).some(c => String(c?.instance_id) === String(iid));
  };
  let settled = false;
  for (const [prefix, pid] of [['my', myId], ['opp', oppId]]) {
    const zone = s.players[pid]?.live_zone || [];
    for (let i = 0; i < 3; i++) {
      const slotEl = el(`${prefix}-live-${i}`);
      const card = liveZoneCardAtSlot(zone, i);
      const cardEl = slotEl?.querySelector('.lcard.live-card');
      if (!card) {
        if (owesExit(pid, cardEl)) continue;
        if (slotEl && cardEl && !liveStorageFlipPlaybackActive(flipKeys, `${pid}:empty-${i}`)) {
          slotEl.innerHTML = '';
          settled = true;
        }
        continue;
      }
      if (!cardEl) continue;
      const flipKey = `${pid}:${card.instance_id}`;
      if (settleStaleLiveStorageFlipCard(cardEl, card, s, flipKeys, flipKey)) settled = true;
    }
    if (settled) layoutLiveSlots(prefix);
  }
  return settled;
}

function clearStaleLiveStorageFlipState(prev, next) {
  if (!next) return;
  const staleMain = isMainOrActivePhase(next.phase)
    && shouldIgnoreStaleLivePerfSignals(prev, next);
  const staleTurn = staleMain ? inferLiveShowTurn(prev, next) : null;
  const completedStaleRun = staleMain
    && staleTurn != null
    && liveSpectacleDoneForTurn(staleTurn);
  // A completed round is authoritative even if an old image/banner await still
  // has playback flags set. Invalidate its delayed flips before they can repaint Main.
  if (completedStaleRun) {
    G._liveFlipGen = (G._liveFlipGen || 0) + 1;
    G._liveRevealFlips = new Set();
    G._liveFlipScheduled = new Set();
    G._liveStorageRevealAnimCount = 0;
    G._liveStorageRevealRunning = false;
    cancelStalePerformancePhaseSplash();
    el('perf-splash')?.classList.remove('show', 'live-start', 'heart-check');
  }
  if (G._liveRoundPlaybackActive || G._perfSpectacleActive || G._liveSpectacleGateRunning) return;
  if (G._liveStorageRevealRunning) return;
  if (!isMainOrActivePhase(next.phase)) return;
  if (detectPendingLiveSpectacleTurn(prev, next) != null) return;
  // Kill sticky flip keys / ghost boards once Main is stable.
  // Do NOT markLiveStorageRevealDone here — sealing the current turn on Main→Main
  // (before Live Set) made the real pre-Performance flip skip entirely.
  G._liveFlipGen = (G._liveFlipGen || 0) + 1;
  G._liveRevealFlips = new Set();
  G._liveFlipScheduled = new Set();
  G._liveStorageRevealAnimCount = 0;
  G._liveSetStorageBaseline = null;
  if (!G._liveWrDiscardInProgress) {
    G._livePostRevealBoard = null;
    G._liveStorageOutcomePending = false;
  }
  if (staleMain) {
    G._deferPerfSpectaclePrev = null;
    if (!G._livePostRevealBoard) G._liveSetStorageBaseline = null;
    cancelStalePerformancePhaseSplash();
    el('perf-splash')?.classList.remove('show', 'live-start', 'heart-check');
  }
  sweepStaleLiveStorageFlipDom(next, G.playerId);
  // Force mat slots to match the (usually empty) server zone after leftover cleanup.
  if (typeof syncLiveStorageSlotsFromState === 'function' && !liveStorageHasCards(next)) {
    syncLiveStorageSlotsFromState(next, G.playerId);
  }
}

/** Main→main polls after a finished Live round must not replay pipeline log banners. */
function shouldSkipStaleLiveLogAnnouncements(prev, next) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (!isMainOrActivePhase(prev?.phase) || !isMainOrActivePhase(next?.phase)) return false;
  return shouldIgnoreStaleLivePerfSignals(prev, next);
}

function clearStalePerfDeferState(prev, next) {
  if (!next || G._perfSpectacleActive || G._liveSpectacleGateRunning) return;
  if (!isMainOrActivePhase(next.phase)) return;
  if (detectPendingLiveSpectacleTurn(prev, next) != null) return;

  const showTurn = inferLiveShowTurn(prev, next);
  const owed = liveSpectacleStillOwedOnBoard(prev, next, showTurn);
  // Never seal an unplayed show as done, and never drop recovery while still owed.
  if (owed || G._spectacleRecoveryPending) {
    clearStaleLiveStorageFlipState(prev, next);
    if (!G._spectacleRecoveryPending && owed) {
      G._spectacleRecoveryPending = {
        prev,
        s: next,
        newEntries: [],
        myId: G.playerId,
      };
    }
    TCG_DEBUG.log('live', 'stale clear deferred — spectacle still owed', { showTurn });
    return;
  }

  G._deferPerfSpectaclePrev = null;
  G._spectacleRecoveryPending = null;
  clearStaleLiveStorageFlipState(prev, next);
  if (shouldSkipStaleLiveLogAnnouncements(prev, next)) {
    G._announceBaseline = Math.max(G._announceBaseline ?? 0, next.log?.length ?? 0);
  }
  // Drop client-only Live Start / mid-yell prompt residue once Main has no server prompt.
  if (!next.pending_prompt) {
    const def = G._deferredPromptState?.pending_prompt;
    if (def && (def.type === 'spbp5_repeat_mill_blade'
        || def.type === 'auto_yell_mill_extra_yell'
        || def.type === 'sbp6_yell_mill_extra_yell'
        || def.type === 'auto_yell_no_live_retry'
        || def.type === 'optional_live_start'
        || isLiveSpectaclePipelinePhase(G._deferredPromptState?.phase))) {
      clearDeferredPromptState({ skipBannerRefresh: true });
    }
    if (el('overlay-prompt')?.classList.contains('open')) {
      const livePr = G.gameState?.pending_prompt;
      if (!livePr || livePr.responder !== G.playerId) closeM('overlay-prompt');
    }
  }
}

// --- LIVE round presentation / Performance spectacle ---------------------------
// Client-side replay when server batches live_set -> judge in one poll. Gating via
// runLiveSpectacleGate, liveRoundPresentationPlan, shouldTriggerPerfSpectacle, and
// performanceSpectacleReady; playback in presentLiveRound + playPerformanceSpectacle.

/** True when reveal was marked done but opponent storage is still face-down on the mat or server. */
function shouldResetLiveStorageRevealDone(prev, next, showTurn, myId) {
  if (showTurn == null || !liveStorageRevealDoneForTurn(showTurn)) return false;
  if (!liveSpectacleStillPending(prev, next, showTurn)) return false;
  // Never consult buildLiveRevealPlayback(prev) or face-down playback clones — only held/server boards.
  const held = G._livePostRevealBoard;
  if (held?.players && liveStorageHadFaceDownOppBluff(held, myId)) return true;
  if (next?.players && liveStorageHadFaceDownOppBluff(next, myId)) return true;
  return false;
}

async function runLiveSpectacleGate(prev, s, newEntries, myId) {
  if (isLiveSetPlacementOnly(prev, s) || liveSetPlacementInProgress(s)) return false;
  if (settledMainBlocksLiveSpectacle(prev, s)) {
    dropStaleLiveRoundPlaybackBoards('gate: settled Main (On Enter / baton / play)');
    return false;
  }
  const gatePrev = effectiveLiveRoundPrev(prev, s);
  const showTurn = detectPendingLiveSpectacleTurn(gatePrev, s)
    ?? detectPendingLiveSpectacleTurn(prev, s);
  if (showTurn == null) return false;
  if (G._liveSpectacleGateRunning) return false;
  if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active
      && LiveRoundDirector.isActive() && G._liveRoundPlaybackActive) {
    TCG_DEBUG.log('live', 'spectacle gate: director already active');
    return false;
  }
  let revealDone = liveStorageRevealDoneForTurn(showTurn);
  if (shouldResetLiveStorageRevealDone(gatePrev, s, showTurn, myId)) {
    G._liveStorageRevealDoneTurns?.delete(showTurn);
    revealDone = false;
    TCG_DEBUG.warn('live', 'spectacle gate: reveal-done reset — opponent storage still face-down', { showTurn });
  }
  const spectacleReady = !liveSpectacleDoneForTurn(showTurn)
    && (liveSpectacleOwed(gatePrev, s, showTurn) || shouldTriggerPerfSpectacle(gatePrev, s));
  // Multi Live Start skills: keep presentLiveRound alive so await + post-resolve
  // spectacle/flip can run. Do not bail just because reveal already finished.
  const mustAwaitLiveStart = s.phase === 'live_start_effects'
    || liveStartPromptNeedsWait(s, myId)
    || !!G._awaitingLiveStartPrompts;
  if (revealDone && !spectacleReady && !mustAwaitLiveStart) {
    if (liveSpectacleStillPending(gatePrev, s, showTurn)) {
      G._spectacleRecoveryPending = { prev: gatePrev, s, newEntries, myId };
    }
    TCG_DEBUG.log('live', 'spectacle gate: reveal done, spectacle deferred', { showTurn, phase: s.phase });
    return false;
  }
  G._liveSpectacleGateRunning = true;
  rememberPerfSpectacleBaseline(gatePrev, s);
  const perfPrev = buildPerfSpectaclePrev(gatePrev, s);
  if (perfPrev && showTurn != null) perfPrev.turn = showTurn;
  G.animating = true;
  const dirToken = (typeof LiveRoundDirector !== 'undefined')
    ? LiveRoundDirector.begin('gate')
    : 0;
  try {
    holdLivePolls();
    G._postSpectacleSplashPause = false;
    const outcome = await presentLiveRound(perfPrev ?? gatePrev, s, myId, {
      newEntries,
      forceSpectacleTurn: showTurn,
      directorToken: dirToken,
    });
    // Prefer post-playback state — gate-entry `s` may still hold a resolved Live Start / Kurage prompt.
    const after = pickLatestStateForPlayback(G.gameState) || pickLatestStateForPlayback(s) || G.gameState || s;
    if (after?.pending_prompt) ensurePendingPromptSurfaced(after, myId);
    if (outcome.spectacle || outcome.empty) return true;
    if (outcome.reveal) markLiveStorageRevealDone(showTurn);
    if (liveSpectacleDoneForTurn(showTurn)) return true;
    if (liveSpectacleStillPending(prev, after, showTurn)) {
      G._spectacleRecoveryPending = { prev, s: after, newEntries, myId };
      TCG_DEBUG.warn('live', 'spectacle gate: still pending after presentLiveRound', { showTurn, outcome });
      return false;
    }
    return true;
  } finally {
    G._liveSpectacleGateRunning = false;
    G.animating = false;
    if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active) {
      LiveRoundDirector.end('gate_finally');
    }
    const after = pickLatestStateForPlayback(G.gameState) || pickLatestStateForPlayback(s) || G.gameState || s;
    if (after?.pending_prompt?.responder === myId) ensurePendingPromptSurfaced(after, myId);
    releaseLivePollsAndFlush();
  }
}

function logHasLivePerformanceForTurn(s, turn) {
  if (!s?.log || turn == null) return false;
  let inTurn = 1;
  for (const e of s.log) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (inTurn === turn && / performed Live! Blades: /.test(e.msg || '')) return true;
  }
  return false;
}

/**
 * Log turn markers lag state.turn during LIVE — accept showTurn-1 unless { strict: true }.
 * Use strict for gating so an older round's log cannot re-arm spectacle on Main.
 */
function logHasLivePerformanceForShowTurn(prev, next, showTurn, opts = {}) {
  if (showTurn == null || !next?.log) return false;
  if (newLogHasLivePerformance(prev, next) || logTransitionHasLivePerformance(prev, next)) return true;
  if (logHasLivePerformanceForTurn(next, showTurn)) return true;
  if (!opts.strict && showTurn > 1 && logHasLivePerformanceForTurn(next, showTurn - 1)) return true;
  return false;
}

function roundHasLivePerformanceSignals(prev, next) {
  if (isEmptyLiveSkipTransition(prev, next)) return false;
  if (shouldIgnoreStaleLivePerfSignals(prev, next)) return false;
  if (currentRoundHasLivePerformance(prev, next)) return true;
  if (newLogHasLivePerformance(prev, next)) return true;
  const showTurn = inferLiveShowTurn(prev, next);
  if (!liveSpectacleDoneForTurn(showTurn) && logHasLivePerformanceForShowTurn(prev, next, showTurn)) return true;
  return false;
}

// --- Spectacle gating helpers (shouldForce, perf signals, done-key) ------------

function shouldForceLiveSpectacle(prev, next) {
  if (!prev || !next || isSlideshowTutorial() || G._perfSpectacleActive) return false;
  if (isLiveSetPlacementOnly(prev, next)) return false;
  if (shouldIgnoreStaleLivePerfSignals(prev, next)) return false;
  if (isEmptyLiveSkipTransition(prev, next)) return false;
  const showTurn = inferLiveShowTurn(prev, next);
  if (liveSpectacleDoneForTurn(showTurn)) return false;
  if (pendingPromptBlocksPerfSpectacle(next)) return false;
  if (!roundHasLivePerformanceSignals(prev, next)) return false;
  if (!perfRoundHasShow(prev, next)) return false;
  if (shouldTriggerPerfSpectacle(prev, next)) return true;
  if (isLeavingLiveSetPhase(prev, next) && performanceSpectacleReady(prev, next)) return true;
  if (newLogHasLivePerformance(prev, next)) return true;
  if (logHasLivePerformanceForShowTurn(prev, next, showTurn)) return true;
  return false;
}

/** Snapshot face-down placements for reveal/WR playback when polls batch updates. */
function stashLiveSetStorageBaseline(s, myId, selectedIds) {
  if (!s?.phase || !isLiveSetPhase(s.phase) || !selectedIds?.length) return;
  const baseline = deepCloneState(s);
  const p = baseline.players?.[myId];
  if (!p) return;
  const live = [...(p.live_zone || [])];
  const hand = [...(p.hand || [])];
  for (const iid of selectedIds) {
    if (live.some(c => c.instance_id === iid)) continue;
    const idx = hand.findIndex(c => c.instance_id === iid);
    if (idx >= 0) {
      live.push({ ...hand[idx], revealed: false, live_slot: live.length });
    }
  }
  if (!live.length) return;
  p.live_zone = live;
  p.hand = hand.filter(c => !selectedIds.includes(c.instance_id));
  G._liveSetStorageBaseline = baseline;
}

/** Keep a full live_set board (both players) for empty-round / batched-poll reveal playback. */
function refreshLiveSetStorageBaseline(s) {
  if (!s?.phase || !isLiveSetPhase(s.phase) || !liveStorageHasCards(s)) return;
  // Replace — never union with a prior-round baseline (Issue #95 ghost Lives in resolution).
  G._liveSetStorageBaseline = deepCloneState(s);
}

/** Optimistic face-down placement for LIVE confirm — updates gameState + baseline for playback. */
function applyOptimisticLiveSetPlacements(s, myId, selectedIds, preferredSlots = null) {
  if (!s?.players?.[myId] || !selectedIds?.length) return;
  const p = s.players[myId];
  const live = [...(p.live_zone || [])];
  let hand = [...(p.hand || [])];
  let placed = 0;
  for (const iid of selectedIds) {
    if (live.some(c => c.instance_id === iid)) continue;
    const idx = hand.findIndex(c => c.instance_id === iid);
    if (idx < 0) continue;
    const want = Array.isArray(preferredSlots) ? preferredSlots[placed] : null;
    let slot = -1;
    if (want != null && want >= 0 && want <= 2
        && typeof liveZoneFirstEmptySlotClient === 'function') {
      const used = new Set();
      live.forEach((c, i) => {
        if (c?.instance_id) used.add(typeof liveZoneSlot === 'function' ? liveZoneSlot(c, i) : i);
      });
      if (!used.has(want)) slot = want;
    }
    if (slot < 0) {
      slot = typeof liveZoneFirstEmptySlotClient === 'function'
        ? liveZoneFirstEmptySlotClient(live)
        : live.length;
    }
    if (slot < 0) break;
    const card = { ...hand[idx], revealed: false, live_slot: slot };
    live.push(card);
    hand.splice(idx, 1);
    placed++;
  }
  if (live.length !== (p.live_zone || []).length) {
    p.live_zone = live;
    p.hand = hand;
  }
}

function handToLiveStorageMoves(prev, next, pid = null) {
  return diffCardMoves(prev, next).filter(m => {
    if (m.from?.zone !== 'hand' || m.to?.zone !== 'live') return false;
    if (pid && m.from?.pid !== pid) return false;
    return true;
  });
}

/** Fill live slot indices on hand→live moves from the post-placement board. */
function enrichHandToLiveMoveTargets(next, moves) {
  for (const m of moves) {
    if (m.to?.zone !== 'live' || !m.iid) continue;
    const pid = m.to.pid || m.from?.pid;
    if (!pid || m.to.index != null) continue;
    const zone = next?.players?.[pid]?.live_zone || [];
    const idx = zone.findIndex(c => c.instance_id === m.iid);
    if (idx >= 0) m.to.index = liveZoneSlot(zone[idx], idx);
  }
}

/** Stage invisible live-slot destinations before flight so handoff has no blank gap. */
function primeHandToLiveStorageDestinations(prev, next, myId, moves) {
  if (!moves?.length || !prev?.players || !next?.players) return;
  enrichHandToLiveMoveTargets(next, moves);
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  const zones = {
    [myId]: [...(prev.players[myId]?.live_zone || [])],
    [oppId]: [...(prev.players[oppId]?.live_zone || [])],
  };
  for (const m of moves) {
    const pid = m.from?.pid || m.to?.pid;
    const card = findCardInState(next, m.iid, pid);
    if (!pid || !card || zones[pid].some(c => c.instance_id === m.iid)) continue;
    const slot = m.to?.index != null ? m.to.index : liveZoneFirstEmptySlotClient(zones[pid]);
    if (slot < 0) continue;
    zones[pid].push({ ...card, live_slot: slot });
    if (m.to && m.to.index == null) m.to.index = slot;
  }
  const savedState = G.gameState;
  G.gameState = {
    ...savedState,
    players: {
      ...savedState.players,
      [myId]: { ...savedState.players[myId], live_zone: zones[myId] },
      [oppId]: { ...savedState.players[oppId], live_zone: zones[oppId] },
    },
  };
  renderLiveSlots('my', zones[myId], true, myId);
  renderLiveSlots('opp', zones[oppId], false, oppId);
  G.gameState = savedState;
}

/** Face-down hand → live storage flights (live_set placement, same morph as WR discards). */
async function playHandToLiveStoragePlacements(prev, next, myId, movesOverride = null) {
  const moves = movesOverride || handToLiveStorageMoves(prev, next);
  if (!moves.length) return false;
  const prevRects = collectCardRects();
  const handBefore = collectHandSlotRects();
  captureHandShiftBaselines(moves, myId);
  captureFlightArtClones(moves, myId, prev);
  G._animHideIids = animHideIidsForMoves(prev, moves);
  const deferHand = handLayoutDeferForPlayer(moves, myId);
  const deferOpp = shouldDeferOpponentHandLayout(moves, prev, myId);
  const animPrev = logSyncPlaybackFromPrev(prev, next);
  G.gameState = animPrev;
  renderGame(animPrev, { skipLog: true, skipHand: deferHand, skipOppHand: deferOpp, skipPrompt: true });
  primeHandToLiveStorageDestinations(prev, next, myId, moves);
  layoutLiveSlots('my');
  layoutLiveSlots('opp');
  await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));
  const handAfter = (deferHand || deferOpp)
    ? projectHandSlotRects(next, myId)
    : collectHandSlotRects();
  try {
    await Promise.all(moves.map((m, i) => executeCardMoveAnimation(m, {
      myId,
      stateBefore: prev,
      stateAfter: next,
      prevRects,
      handBefore,
      handAfter,
      delayMs: i * LIVE_BLUFF_WR_STAGGER_MS,
      renderState: next,
    })));
  } finally {
    finalizeDeferredHandLayouts(next, myId, { deferMine: deferHand, deferOpp });
    clearHandShiftBaselines();
    G._animHideIids = null;
    clearHandArrivingFlags();
  }
  G.gameState = next;
  return true;
}

function shouldRevealLiveStorageForRound(prev, next, emptyRound = null) {
  if (!prev || !next) return false;
  if (liveSetPlacementInProgress(next)) return false;
  const showTurn = inferLiveShowTurn(prev, next);
  if (liveStorageRevealDoneForTurn(showTurn)) return false;
  const empty = emptyRound ?? isEmptyLiveSkipTransition(prev, next);
  // Spectators in open broadcast already see Live faces during live_set. Requiring
  // a player-style face-down→flip gate intermittently blocks Performance.
  // Hidden-hand tournament spectate follows the same reveal gate as players.
  if (G.isSpectator && !empty
      && !(typeof spectatorHandsHidden === 'function' && spectatorHandsHidden())) {
    return false;
  }
  if (empty) {
    // solo-human: own member bluffs were face-up during live_set — skip flip.
    // solo-cpu: opponent bluffs must flip before empty splash / WR.
    if (isSoloPlayerEmptyLiveRound(prev, next)) {
      const scenario = emptyLiveRoundScenario(prev, next);
      if (scenario === 'solo-human') return false;
    }
    const board = buildEmptyLiveWrPlayback(prev, next) || prev;
    return !!(board && liveStorageHasCards(board));
  }
  if (isEmptyLiveSkipTransition(prev, next)) return false;
  if (shouldRunLiveRevealSequence(prev, next)) return true;
  const revealBoard = buildLiveRevealPlayback(prev, next);
  return !!(revealBoard && liveStorageHadFaceDownOppBluff(revealBoard));
}

/** True when live storage still has hidden / redacted cards (type unknown). */
function liveStorageHasHiddenCards(s) {
  if (!s?.players) return false;
  for (const pid of ['p1', 'p2']) {
    for (const c of s.players[pid]?.live_zone || []) {
      if (!c) continue;
      if (c.card_no === '?' || c.revealed === false) return true;
    }
  }
  return false;
}

function isMemberOnlyLiveStorageRound(prev, next) {
  if (!prev || !next) return false;
  if (liveRoundBoardHasLiveCards(prev) || liveRoundBoardHasLiveCards(next)) return false;
  if (G._deferPerfSpectaclePrev && liveRoundHasLiveCardsForRound(G._deferPerfSpectaclePrev)) {
    return false;
  }
  // Redacted face-down storage has no card_type — cannot assume Member bluffs.
  // Treating them as member-only falsely seals Performance and jumps to the winner.
  for (const board of [prev, next, G._liveSetStorageBaseline, G._deferPerfSpectaclePrev]) {
    if (board && liveStorageHasHiddenCards(board)) return false;
  }
  if (liveSetPlacementInProgress(next) || liveSetPlacementInProgress(prev)) {
    if (liveStorageHasCards(prev) || liveStorageHasCards(next)) return false;
    const baseline = G._liveSetStorageBaseline;
    if (baseline && liveStorageHasCards(baseline)) return false;
  }
  if (liveStorageHasCards(prev)) return true;
  const baseline = G._liveSetStorageBaseline;
  if (baseline && liveStorageHasCards(baseline)) return true;
  const bluffBoard = liveStorageBoardForPlayback(prev) || prev;
  return collectLiveBluffDiscards(bluffBoard, next).length > 0;
}

function logTransitionHasEmptyLiveSkip(prev, next) {
  if (!next?.log) return false;
  if (liveSetPlacementInProgress(next)) return false;
  const from = prev?.log?.length || 0;
  const slice = (next.log || []).slice(from);
  if (slice.some(e => e.msg === 'No Lives played this turn.')) return true;
  // Batched poll (log+0): only match empty skip for the current LIVE show turn — not prior turns.
  if (!slice.length) {
    // Stable main-phase polls must not re-trigger empty LIVE presentation from older log lines.
    if (prev && isMainOrActivePhase(prev.phase) && isMainOrActivePhase(next.phase)
        && !isLeavingLiveSetPhase(prev, next)) {
      return false;
    }
    const showTurn = emptyLiveRoundShowTurn(prev, next) ?? inferLiveShowTurn(prev, next);
    const fromLog = emptyLiveRoundTurnFromLog(next);
    if (fromLog != null && showTurn != null && fromLog === showTurn) return true;
    if (showTurn != null && fullLogHasEmptyLiveSkipForTurn(next, showTurn)) return true;
  }
  return false;
}

function emptyLiveRoundShowTurn(prev, next) {
  if (!next?.log) return null;
  const from = prev?.log?.length || 0;
  const slice = (next.log || []).slice(from);
  for (let i = 0; i < slice.length; i++) {
    if (slice[i]?.msg === 'No Lives played this turn.') {
      return turnAtLogIndex(next, from + i);
    }
  }
  // log+0 batched poll: prev may already be main_first turn N+1 — scan full log.
  if (slice.length > 0) return null;
  const fromLog = emptyLiveRoundTurnFromLog(next);
  if (fromLog != null) return fromLog;
  const showTurn = inferLiveShowTurn(prev, next);
  if (showTurn != null && fullLogHasEmptyLiveSkipForTurn(next, showTurn)) return showTurn;
  return null;
}

/** A round with no Lives is being shown and owns the board until it ends (time-boxed). */
function emptyLiveRoundOwnsBoard() {
  return G._emptyRoundPresentingSeq != null && (G._emptyLiveRoundHoldUntil || 0) > Date.now();
}

function emptyLiveRoundAlreadyPresented(turn) {
  if (turn == null) return false;
  return !!G._emptyLiveRoundPresentedTurns?.has(turn);
}

function markEmptyLiveRoundPresented(prev, next, turn = null) {
  const t = turn ?? emptyLiveRoundShowTurn(prev, next) ?? inferLiveShowTurn(prev, next);
  if (!Number.isFinite(t)) return;
  if (!G._emptyLiveRoundPresentedTurns) G._emptyLiveRoundPresentedTurns = new Set();
  G._emptyLiveRoundPresentedTurns.add(t);
  G._liveSetStorageBaseline = null;
  // Empty LIVE skips performance — mark done so later main_second polls do not re-enter spectacle.
  if (!G._perfSpectacleDoneTurns) G._perfSpectacleDoneTurns = new Set();
  G._perfSpectacleDoneTurns.add(t);
  savePerfSpectacleDoneKey(buildPerfSpectaclePrev(prev, next) || prev, next, t);
}

function isEmptyLiveSkipTransition(prev, next) {
  if (!prev || !next) return false;
  if (liveSetPlacementInProgress(next)) return false;
  const showTurn = emptyLiveRoundShowTurn(prev, next);
  const from = prev.log?.length || 0;
  const slice = (next.log || []).slice(from);
  if (slice.some(e => e.msg === 'No Lives played this turn.')) return true;
  // Authoritative even on log+0 / soft-merged prev: this show turn recorded an empty skip
  // and never a real Performance — do not let reveal fluff cancel empty detection.
  if (showTurn != null
      && fullLogHasEmptyLiveSkipForTurn(next, showTurn)
      && !logHasLivePerformanceForTurn(next, showTurn)
      && !newLogHasLivePerformance(prev, next)) {
    const leavingLive = isLeavingLiveSetPhase(prev, next) || leavingEmptyLivePipeline(prev, next);
    if (leavingLive || isMainOrActivePhase(next.phase) || isLiveSpectaclePipelinePhase(next.phase)) {
      return true;
    }
  }
  if (logTransitionHasLivePerformance(prev, next) || newLogHasLivePerformance(prev, next)) return false;
  if (logSliceHasLivePipelineSignals(slice)) return false;
  if (slice.some(e => (e.msg || '').includes('Remaining Live storage sent to Waiting Room.')
      && (e.anim || []).some(a => a.from === 'live' && a.to === 'waiting_room'))
      && !liveRoundHasLiveCards(prev) && !liveRoundHasLiveCards(next)) {
    return true;
  }
  const memberOnly = isMemberOnlyLiveStorageRound(prev, next);
  const leavingLive = isLeavingLiveSetPhase(prev, next) || leavingEmptyLivePipeline(prev, next);
  // log+0 batched poll: full log has empty skip; zone diff / baseline still owe presentation.
  if (leavingLive && memberOnly && showTurn != null && fullLogHasEmptyLiveSkipForTurn(next, showTurn)) {
    TCG_DEBUG.log('live', 'emptyRound detect', { via: 'log+0+member', showTurn, scenario: emptyLiveRoundScenario(prev, next), ...TCG_DEBUG.trans(prev, next) });
    return true;
  }
  if (!memberOnly) return false;
  if (leavingLive) return true;
  // Batched poll: client missed live_set exit but zone diff shows bluff discards.
  const bluffBoard = liveStorageBoardForPlayback(prev) || prev;
  if (collectLiveBluffDiscards(bluffBoard, next).length > 0) {
    if (!slice.length && fullLogHasEmptyLiveSkip(next)) {
      TCG_DEBUG.log('live', 'emptyRound detect', { via: 'zone+fullLog', scenario: emptyLiveRoundScenario(prev, next), ...TCG_DEBUG.trans(prev, next) });
    }
    return true;
  }
  // Recovery: state already committed (live_zone empty) but log still records empty round.
  if (showTurn != null && !liveRoundBoardHasLiveCards(prev) && !liveRoundBoardHasLiveCards(next)
      && logHasLivePerformanceForTurn(next, showTurn) === false
      && (leavingLive || logTransitionHasEmptyLiveSkip(prev, next))
      && fullLogHasEmptyLiveSkipForTurn(next, showTurn)) {
    return true;
  }
  return false;
}

function shouldPresentEmptyLiveRound(prev, next) {
  if (!prev || !next || isSlideshowTutorial()) return false;
  if (liveSetPlacementInProgress(next)) return false;
  const ph = next?.phase;
  if (ph === 'coin_flip' || ph === 'setup' || ph === 'waiting') return false;
  const turn = emptyLiveRoundShowTurn(prev, next) ?? inferLiveShowTurn(prev, next);
  if (emptyLiveRoundAlreadyPresented(turn)) return false;
  // Unrelated main-phase polls (baton, play member, etc.) must not replay empty LIVE rounds.
  if (isMainOrActivePhase(prev?.phase) && isMainOrActivePhase(ph) && !isLeavingLiveSetPhase(prev, next)) {
    const slice = newLogEntries(prev, next);
    if (!slice.some(e => e.msg === 'No Lives played this turn.')
        && !slice.some(e => (e.anim || []).some(a => a.from === 'live' && a.to === 'waiting_room'))) {
      return false;
    }
  }
  if (logTransitionHasEmptyLiveSkip(prev, next)) return true;
  return isEmptyLiveSkipTransition(prev, next);
}

function batchHasEmptyLiveSkipEntries(entries) {
  return (entries || []).some(e => e.msg === 'No Lives played this turn.');
}

function emptyLiveRoundPresentationPending(prev, next) {
  if (!shouldPresentEmptyLiveRound(prev, next)) return false;
  const turn = emptyLiveRoundShowTurn(prev, next) ?? inferLiveShowTurn(prev, next);
  return !emptyLiveRoundAlreadyPresented(turn);
}

function filterEmptyLivePendingWrMoves(prev, moves, next) {
  const suppressLiveWr = isEmptyLiveSkipTransition(prev, next)
    || emptyLiveRoundPresentationPending(prev, next);
  if (!suppressLiveWr) return moves;
  return (moves || []).filter(m => {
    if (m.from?.zone !== 'live' || m.to?.zone !== 'waiting_room') return true;
    const pid = m.from.pid || m.to.pid;
    const pname = next?.players?.[pid]?.name || pid;
    const card = enrichCard(m.card);
    if (isLiveTypeCard(card)
        && (next?.log || []).some(e =>
          (e?.msg || '').includes(`${pname} cannot attempt a Live; Live cards in storage went to the Waiting Room.`))) {
      return true;
    }
    return !isLiveTypeCard(card);
  });
}

/** Playback board for member-only empty LIVE — prev may already have cleared live_zone. */
function buildEmptyLiveWrPlayback(prev, next) {
  let stored = liveStorageBoardForPlayback(prev);
  if (stored && prev && liveStorageHasCards(prev)) {
    stored = augmentPerfSpectaclePrev(stored, prev);
  }
  if (stored) return deepCloneState(stored);
  const deferred = G._deferPerfSpectaclePrev;
  if (deferred && liveStorageHasCards(deferred)) return deepCloneState(deferred);
  if (!next?.players) return prev ? deepCloneState(prev) : null;
  const from = prev?.log?.length || 0;
  let anims = (next.log || []).slice(from).flatMap(e => e.anim || [])
    .filter(a => a.from === 'live' && a.to === 'waiting_room' && a.iid && a.pid);
  if (!anims.length) {
    // The update can arrive with its log lines already applied. Look back, but only inside the
    // turn being shown: taking every such move of the match put Members cleared on earlier
    // turns back into Live storage, to fly out again on a round where nothing was set.
    const showTurn = emptyLiveRoundShowTurn(prev, next) ?? prev?.turn ?? null;
    if (showTurn != null) {
      let inTurn = 1;
      const ofTurn = [];
      for (const e of next.log || []) {
        const t = parseTurnMarker(e.msg);
        if (t != null) inTurn = t;
        if (inTurn === showTurn) ofTurn.push(e);
      }
      anims = ofTurn.flatMap(e => e.anim || [])
        .filter(a => a.from === 'live' && a.to === 'waiting_room' && a.iid && a.pid);
    }
  }
  if (!anims.length) return prev ? deepCloneState(prev) : null;
  const synth = deepCloneState(next);
  if (prev) {
    synth.phase = prev.phase;
    synth.turn = prev.turn;
    synth.active_player = prev.active_player;
    synth.log = (prev.log || []).slice();
    revertTurnPrepPlayerZones(synth, prev);
  } else {
    synth.phase = 'live_set';
  }
  for (const spec of anims) {
    const pid = spec.pid;
    const card = findCardInState(next, spec.iid, pid);
    if (!card || isLiveTypeCard(card)) continue;
    const p = synth.players[pid];
    if (!p) continue;
    p.waiting_room = (p.waiting_room || []).filter(c => c.instance_id !== spec.iid);
    const live = (p.live_zone || []).filter(c => c.instance_id !== spec.iid);
    live.push({ ...card, revealed: true });
    p.live_zone = live;
  }
  return liveStorageHasCards(synth) ? synth : (prev ? deepCloneState(prev) : null);
}

function shouldAnimateEmptyLiveStorageWr(prev, next) {
  if (!isEmptyLiveSkipTransition(prev, next)) return false;
  if (collectLiveBluffDiscards(prev, next).length > 0) return true;
  const wrFrom = buildEmptyLiveWrPlayback(prev, next);
  return !!(wrFrom && collectLiveBluffDiscards(wrFrom, next).length);
}

function queueMainPhaseBannerAfterEmptyLiveSkip(next, myId) {
  if (!next || !isMainOrActivePhase(next.phase)) return;
  if (shouldSkipPhaseBanner(next.phase, next)) return;
  if (phaseBannerAlreadyShown(next.phase, next)) return;
  // While the round is still being shown the director drops phase banners. Marking this one
  // as shown then lost it for good; keep it owed and show it after "Turn N" instead.
  if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.blocksPhaseBanners()) {
    G._emptyRoundMainBannerOwed = true;
    return;
  }
  const copy = phaseBannerCopy(next.phase, next, myId);
  if (!copy?.title) return;
  markPhaseBannerShown(next.phase, next);
  queueCenterBanner(centerBannerForPhase(next.phase, copy));
}

async function queueEmptyLiveRoundBanner() {
  queueCenterBanner(splashBanner({
    titleKey: 'splash.noLives',
    subtitleKey: null,
    kind: 'phase',
    duration: 1400,
  }));
  await waitForBannersIdle();
}

function clearEmptyLiveRoundPerfState() {
  G._perfYellRevealCache = null;
  G._deferPerfSpectaclePrev = null;
}

/** Drop LIVE-round playback scratch state so the next round cannot inherit stale boards. */
function clearLiveRoundTransientCaches() {
  G._liveSetStorageBaseline = null;
  G._livePostRevealBoard = null;
  G._liveStorageOutcomePending = false;
  G._perfSpectaclePrevForDraws = null;
  G._yellPerfDeferredDrawIids = null;
  G._perfYellScoreAccum = null;
  G._perfYellDrawPending = null;
  // Leftover defer boards re-armed ghost Performance on Main baton (#105).
  G._deferPerfSpectaclePrev = null;
  // Abort any banner-/image-delayed storage flips from this round.
  G._liveFlipGen = (G._liveFlipGen || 0) + 1;
  G._liveRevealFlips = new Set();
  G._liveFlipScheduled = new Set();
  G._liveStorageRevealAnimCount = 0;
  G._liveStorageRevealRunning = false;
}

/** True when live-storage flip CSS must not start (stable Main after reveal, etc.). */
function shouldSuppressLiveStorageFlipsNow(s = G.gameState) {
  // Only the director reveal step (or an in-flight reveal sequence) may run flips.
  if (typeof LiveRoundDirector !== 'undefined') {
    if (LiveRoundDirector.allowsLiveStorageFlips()) return false;
    return true;
  }
  if (G._liveStorageRevealRunning) return false;
  if ((G._liveStorageRevealAnimCount || 0) > 0) return false;
  return true;
}

/** Turn of the most recent unreplayed empty LIVE skip in the full log (log+0 batched polls). */
function emptyLiveRoundTurnFromLog(s, excludePresented = true) {
  if (!s?.log?.length) return null;
  let inTurn = 1;
  let last = null;
  for (let i = 0; i < s.log.length; i++) {
    const t = parseTurnMarker(s.log[i]?.msg);
    if (t != null) inTurn = t;
    if (s.log[i]?.msg !== 'No Lives played this turn.') continue;
    if (excludePresented && emptyLiveRoundAlreadyPresented(inTurn)) continue;
    last = inTurn;
  }
  return last;
}

/** Classify member-only empty LIVE for debug / routing (solo-human, solo-cpu, both-members). */
function emptyLiveRoundScenario(prev, next) {
  if (!prev || !next) return null;
  if (!isMemberOnlyLiveStorageRound(prev, next)) return null;
  if (!shouldPresentEmptyLiveRound(prev, next) && !isEmptyLiveSkipTransition(prev, next)) return null;
  if (!isSoloPlayerEmptyLiveRound(prev, next)) return 'both-members';
  const board = effectiveEmptyLiveRoundPrev(prev, next) || liveStorageBoardForPlayback(prev) || prev;
  const myId = G.playerId || 'p1';
  const mine = (board?.players?.[myId]?.live_zone?.length || 0) > 0;
  return mine ? 'solo-human' : 'solo-cpu';
}

/** Prompts deferred until after judge/performance spectacle completes. */
const PERF_SPECTACLE_DEFERRED_PROMPTS = new Set([
  'pick_judge_success_live',
  // Sakaku♡CROSSROADS (PL!-bp6-024-L) — optional WR Success replace after win.
  'replace_success_with_wr_live',
  // Yume Wazurai (PL!HS-pb1-027-L) — Live Success optional mill must not stall the show.
  'live_success_optional_mill_if_subunit',
]);

/** Prompts that pause spectacle after yell_opp, before live outcomes. */
const PERF_SPECTACLE_MID_PROMPTS = new Set([
  'auto_yell_no_live_retry',
  'auto_yell_mill_extra_yell',
  // MIRAI TICKET (PL!S-bp6-021-L) — same mid-Yell timing as Kurage mill (#320/#322).
  'sbp6_yell_mill_extra_yell',
]);

function isMidSpectacleYellRetryPrompt(s) {
  return PERF_SPECTACLE_MID_PROMPTS.has(s?.pending_prompt?.type);
}

/** Live Success prompts pause the server mid-performance but must not block client spectacle. */
function isDeferredLiveSuccessPrompt(next) {
  if (!next?.pending_prompt) return false;
  if (next.phase === 'live_success_effects') return true;
  if (PERF_SPECTACLE_DEFERRED_PROMPTS.has(next.pending_prompt.type)) return true;
  if (typeof isLiveSuccessDiscardPrompt === 'function' && isLiveSuccessDiscardPrompt(next)) return true;
  return false;
}

/**
 * A Yell skill's prompt on the mat during Performance (e.g. PSYCHIC FIRE's Wait pick)
 * that is not one of the mid-spectacle / deferred Live Success prompts. The server is
 * parked on it, so performance chrome (Checking hearts…) must not be open over it —
 * the player answers on the mat first, then the show continues.
 */
function isPerformanceSkillPromptOnMat(board) {
  const pr = board?.pending_prompt;
  if (!pr || board?.live_show?.stage !== 'performance') return false;
  if (isDeferredLiveSuccessPrompt(board) || isMidSpectacleYellRetryPrompt(board)) return false;
  if (typeof liveShowHeartsResolvedFromBoard === 'function'
      && liveShowHeartsResolvedFromBoard(board)) return false;
  return true;
}

function pendingPromptBlocksPerfSpectacle(next) {
  const pr = next?.pending_prompt;
  if (!pr) return false;
  if (PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type)) return false;
  if (PERF_SPECTACLE_MID_PROMPTS.has(pr.type)) return false;
  // Live Success mill/discard (Yume Wazurai, etc.): play the show, then surface the prompt.
  if (isDeferredLiveSuccessPrompt(next)) return false;
  return true;
}

function shouldSuppressLivePipelineBanner(msg, prev, next, logFrom) {
  if (!msg || msg === 'No Lives played this turn.') return false;
  if (!isLivePipelineLogBanner(msg) && msg !== '=== Performance Phase ==='
      && !/^=== Live Start Effects/.test(msg) && msg !== '=== Live Win/Loss Check Phase ===') {
    return false;
  }
  if (isEmptyLiveSkipTransition(prev, next)) return true;
  const slice = (next?.log || []).slice(logFrom ?? 0);
  if (slice.some(e => e.msg === 'No Lives played this turn.')) return true;
  return false;
}

function logTransitionHasLivePerformance(prev, next) {
  const from = prev?.log?.length || 0;
  return (next?.log || []).slice(from).some(e => / performed Live! Blades: /.test(e.msg || ''));
}

function playerHadLivePerformanceForTurn(next, pid, turn) {
  if (!next?.players?.[pid] || turn == null) return false;
  if (!logHasLivePerformanceForTurn(next, turn)) return false;
  const name = next.players[pid].name || '';
  if (!name) return false;
  let inTurn = 1;
  for (const e of next.log || []) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (inTurn !== turn) continue;
    const msg = e.msg || '';
    if (msg.startsWith(name) && (msg.includes(' performed Live! Blades: ') || msg.includes(' has no valid Live cards'))) {
      return true;
    }
  }
  return false;
}

function playerHasLiveInStorage(state, pid) {
  if (!state?.players?.[pid]) return false;
  return (state.players[pid].live_zone || []).some(c => isLiveTypeCard(c));
}

function playerHadLivePerformance(next, pid, prev = null, showTurn = null) {
  if (!next?.players?.[pid]) return false;
  if (isLiveSetPlacementOnly(prev, next)) return false;
  const turn = showTurn ?? (prev ? inferLiveShowTurn(prev, next) : null);
  if (turn != null && logHasLivePerformanceForTurn(next, turn)) {
    return playerHadLivePerformanceForTurn(next, pid, turn);
  }
  if (!shouldIgnoreStaleLivePerfSignals(prev, next)) {
    if (playerHasLiveInStorage(next, pid) || playerHasLiveInStorage(prev, pid)
        || playerHasLiveInStorage(G._deferPerfSpectaclePrev, pid)) {
      return true;
    }
  }
  const ids = perfLivePerfSuccessIds(next, pid);
  if (ids?.size) return true;
  if (prev && perfLiveSuccessCountFromLog(next, pid, prev) > 0) return true;
  if ((perfYellRevealInline(next)?.[pid]?.length || 0) > 0) return true;
  if (!prev) return false;
  const name = next.players[pid].name || '';
  if (!name) return false;
  const log = (next.log || []).slice(prev.log?.length || 0);
  return log.some(e => {
    const msg = e.msg || '';
    return msg.startsWith(name) && (msg.includes(' performed Live! Blades: ') || msg.includes(' has no valid Live cards'));
  });
}

/** Face-down Live stubs → full card from settled zones (WR / success / live). */
function hydrateSpectacleLiveCard(state, pid, card) {
  if (!card) return null;
  if (isLiveTypeCard(card)) return card;
  const want = liveCardIidKey(card.instance_id);
  if (!want || !state?.players?.[pid]) return null;
  const pools = [
    state.players[pid].live_zone,
    state.players[pid].success_lives,
    state.players[pid].waiting_room,
  ];
  for (const pool of pools) {
    for (const c of pool || []) {
      if (sameLiveIid(c?.instance_id, want) && isLiveTypeCard(c)) {
        return { ...card, ...c, revealed: true };
      }
    }
  }
  if (typeof perfFindRevealedLiveMeta === 'function') {
    const meta = perfFindRevealedLiveMeta(state, pid, want);
    if (isLiveTypeCard(meta)) return { ...card, ...meta, revealed: true };
  }
  return null;
}

function perfPerformingLiveNamesFromLog(next, pid, turn = null) {
  const name = next?.players?.[pid]?.name;
  if (!name) return [];
  const esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(`^${esc} is performing Live with (.+)\\.$`);
  let inTurn = 1;
  let names = [];
  for (const e of next.log || []) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (turn != null && inTurn !== turn) continue;
    const m = (e.msg || '').match(re);
    if (!m) continue;
    names = (m[1].match(/"([^"]+)"/g) || []).map(s => s.slice(1, -1));
  }
  return names;
}

function collectWrLivesMatchingPerformingLog(next, pid, turn = null) {
  const names = perfPerformingLiveNamesFromLog(next, pid, turn);
  if (!names.length || !next?.players?.[pid]) return [];
  const wr = [...(next.players[pid].waiting_room || [])].reverse();
  const used = new Set();
  const out = [];
  for (const nm of names) {
    const hit = wr.find(c => {
      if (!c?.instance_id || used.has(c.instance_id) || !isLiveTypeCard(c)) return false;
      return (c.name_en || c.name) === nm;
    });
    if (hit) {
      used.add(hit.instance_id);
      out.push(hit);
    }
  }
  return out;
}

function collectPerfRoundLiveCards(next, pid, prev = null, showTurn = null) {
  if (!next?.players?.[pid]) return [];
  if (isLiveSetPlacementOnly(prev, next)) return [];
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  const lockIds = typeof liveShowPlayedIidsForPid === 'function'
    ? liveShowPlayedIidsForPid(next, pid, prev)
    : [];
  if (lockIds?.length) {
    const locked = typeof cardsFromPlayedLiveLock === 'function'
      ? cardsFromPlayedLiveLock(next, pid, lockIds, prev)
      : null;
    if (locked?.length) return clampLiveZoneCards(locked);
  }
  if (!playerHadLivePerformance(next, pid, prev, turn)) return [];
  const deferred = G._deferPerfSpectaclePrev;
  const okIds = perfLivePerfSuccessIds(next, pid);
  const yellIds = new Set((perfYellRevealInline(next)?.[pid] || []).map(c => c?.instance_id).filter(Boolean));
  const roundIids = new Set();
  const performedWrIids = new Set();
  const noteZone = (zone) => {
    for (const c of zone || []) {
      if (c?.instance_id) roundIids.add(liveCardIidKey(c.instance_id));
    }
  };
  noteZone(deferred?.players?.[pid]?.live_zone);
  noteZone(prev?.players?.[pid]?.live_zone);
  noteZone(next.players[pid].live_zone);
  const byId = new Map();
  const add = (c) => {
    if (!c?.instance_id) return;
    const key = liveCardIidKey(c.instance_id);
    let card = isLiveTypeCard(c) ? c : hydrateSpectacleLiveCard(next, pid, c);
    if (!isLiveTypeCard(card) && prev) card = hydrateSpectacleLiveCard(prev, pid, c);
    if (!isLiveTypeCard(card)) return;
    if (!byId.has(key)) byId.set(key, enrichCard(card));
  };
  if (deferred?.players?.[pid]) {
    (deferred.players[pid].live_zone || []).forEach(add);
  }
  (prev?.players?.[pid]?.live_zone || []).forEach(add);
  (next.players[pid].live_zone || []).forEach(add);
  const performed = playerHadLivePerformanceForTurn(next, pid, turn)
    || playerHasPerfLogThisRound(next, pid);
  let logSuccess = perfLiveSuccessCountFromLog(next, pid, prev);
  let logFail = perfLiveFailCountFromLog(next, pid, prev);
  // log+0 / identical prev: performance lines are already in prev.log.
  if (performed && logSuccess === 0 && logFail === 0) {
    logSuccess = perfLiveSuccessCountFromLog(next, pid, null);
    logFail = perfLiveFailCountFromLog(next, pid, null);
  }
  const shouldScanSettled = !!(okIds?.size || yellIds.size || roundIids.size
    || (performed && (logSuccess > 0 || logFail > 0 || playerLiveRoundSucceeded(next, pid))));
  if (shouldScanSettled) {
    const allowSettled = (c) => !!c?.instance_id
      && (!!(okIds?.has(c.instance_id) || okIds?.has(liveCardIidKey(c.instance_id)))
        || roundIids.has(liveCardIidKey(c.instance_id))
        || yellIds.has(c.instance_id) || yellIds.has(liveCardIidKey(c.instance_id)));
    (next.players[pid].success_lives || []).forEach(c => {
      if (allowSettled(c)) add(c);
    });
    (next.players[pid].waiting_room || []).forEach(c => {
      if (okIds?.has(c.instance_id) || okIds?.has(liveCardIidKey(c.instance_id))
          || roundIids.has(liveCardIidKey(c.instance_id))
          || yellIds.has(c.instance_id) || yellIds.has(liveCardIidKey(c.instance_id))) {
        add(c);
      }
    });
    if (performed && (logFail > 0 || logSuccess > 0) && byId.size < (logFail + logSuccess)) {
      collectWrLivesMatchingPerformingLog(next, pid, turn).forEach(c => {
        if (c?.instance_id) performedWrIids.add(liveCardIidKey(c.instance_id));
        add(c);
      });
    }
  }
  let cards = [...byId.values()];
  if (okIds?.size || roundIids.size || performedWrIids.size) {
    cards = cards.filter(c => {
      const key = liveCardIidKey(c.instance_id);
      return (okIds && (okIds.has(c.instance_id) || okIds.has(key)))
        || roundIids.has(key)
        || yellIds.has(c.instance_id) || yellIds.has(key)
        // A batched poll can clear failed Lives before we captured live_zone.
        // The round's "is performing" log is authoritative for these WR cards.
        || performedWrIids.has(key);
    });
  }
  return clampLiveZoneCards(cards);
}

function synthesizePerfPrevFromNext(prev, next, showTurn = null) {
  if (!next?.players) return null;
  const turn = showTurn ?? inferLiveShowTurn(prev, next);
  const base = deepCloneState(prev || next);
  base.players = base.players || {};
  let any = false;
  for (const pid of ['p1', 'p2']) {
    const liveCards = collectPerfRoundLiveCards(next, pid, prev, turn);
    if (!liveCards.length) continue;
    any = true;
    base.players[pid] = base.players[pid] || { ...next.players[pid] };
    base.players[pid].live_zone = liveCards.map(c => ({ ...c, revealed: false }));
  }
  if (!any) return null;
  // Synthesized replay baseline must be live_set even when CPU batched main → judge in one poll.
  base.phase = 'live_set';
  base.turn = turn;
  return base;
}

function resolvedPerfSignalsInline(next) {
  if (!next) return false;
  const lps = next.live_perf_success;
  if ((lps?.p1?.length || 0) + (lps?.p2?.length || 0) > 0) return true;
  const snap = next._live_perf_snapshot;
  if ((snap?.p1?.length || 0) + (snap?.p2?.length || 0) > 0) return true;
  const yr = perfYellRevealInline(next);
  return !!yr && ((yr.p1?.length || 0) + (yr.p2?.length || 0) > 0);
}

/** Post-judge carry-over counts only for spectacle recovery — never during LIVE placement. */
function resolvedPerfSignalsForTransition(prev, next) {
  if (!resolvedPerfSignalsInline(next)) return false;
  if (isEmptyLiveSkipTransition(prev, next)) return false;
  if (isLiveSetPlacementOnly(prev, next)) return false;
  if (shouldIgnoreStaleLivePerfSignals(prev, next)) return false;
  if (isMainOrActivePhase(next?.phase)) {
    const undone = scanUndoneLiveSpectacleTurn(next, prev);
    return undone != null && !liveSpectacleDoneForTurn(undone);
  }
  return true;
}

/** Includes client yell cache — for spectacle playback after state advances, not round gating. */
function resolvedPerfSignals(next) {
  if (resolvedPerfSignalsInline(next)) return true;
  const cached = G._perfYellRevealCache;
  return !!cached && ((cached.p1?.length || 0) + (cached.p2?.length || 0) > 0);
}

function currentRoundHasLivePerformance(prev, next) {
  if (!next) return false;
  // Use log-only empty-skip detection. Calling isEmptyLiveSkipTransition here
  // recurses: isEmptyLiveSkipTransition → leavingEmptyLivePipeline →
  // perfRoundHasShow → currentRoundHasLivePerformance → …
  if (logTransitionHasEmptyLiveSkip(prev, next)) return false;
  if (shouldIgnoreStaleLivePerfSignals(prev, next)) {
    return logTransitionHasLivePerformance(prev, next);
  }
  if (!isLiveSetPlacementOnly(prev, next)) {
    if (liveRoundHasLiveCardsForRound(prev) || liveRoundHasLiveCardsForRound(next)) return true;
  } else if (isLeavingLiveSetPhase(prev, next) && liveRoundHasLiveCardsForRound(prev)) {
    return true;
  }
  if (logTransitionHasLivePerformance(prev, next)) return true;
  return resolvedPerfSignalsForTransition(prev, next);
}

function perfRoundHasShow(prev, next) {
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) return false;
  if (currentRoundHasLivePerformance(prev, next)) return true;
  const showTurn = inferLiveShowTurn(prev, next);
  if (logHasLivePerformanceForShowTurn(prev, next, showTurn)) return true;
  if (spectacleRecoveryContext(prev, next) && scanUndoneLiveSpectacleTurn(next, prev) != null) return true;
  const ph = next?.phase;
  if (isLiveSetPhase(ph)) return false;
  return false;
}

function shouldSkipPhaseBanner(phase, s) {
  if (phase === 'coin_flip' || phase === 'setup') return true;
  if (phase === 'active_first' || phase === 'active_second') return true;
  if (['live_start_effects', 'live_success_effects', 'live_judge'].includes(phase)) return true;
  if (phase === 'live_set' || phase === 'live_set_first' || phase === 'live_set_second') return false;
  if (phase === 'main_first' || phase === 'main_second') return false;
  if (phase === 'live_performance_first' || phase === 'live_performance_second') {
    return !liveRoundHasLiveCards(s);
  }
  return false;
}

/** Dedupe key for phase splashes (esp. Main) so replay cannot re-fire the same entry. */
function phaseBannerDedupeKey(phase, s) {
  if (!phase || !s) return null;
  if (phase !== 'main_first' && phase !== 'main_second'
      && phase !== 'live_set' && phase !== 'live_set_first' && phase !== 'live_set_second'
      && phase !== 'live_performance_first' && phase !== 'live_performance_second') {
    return null;
  }
  return `${s.turn || 0}:${phase}:${s.active_player || ''}`;
}

function clearPhaseBannerShownKeys() {
  G._phaseBannerShownKeys = new Set();
}

function markPhaseBannerShown(phase, s) {
  const key = phaseBannerDedupeKey(phase, s);
  if (!key) return;
  if (!G._phaseBannerShownKeys) G._phaseBannerShownKeys = new Set();
  G._phaseBannerShownKeys.add(key);
}

function markPhaseBannerShownForState(s) {
  if (!s?.phase) return;
  markPhaseBannerShown(s.phase, s);
}

function phaseBannerAlreadyShown(phase, s) {
  const key = phaseBannerDedupeKey(phase, s);
  if (!key) return false;
  return !!G._phaseBannerShownKeys?.has(key);
}

function phaseBannerAlreadyQueued(phase, copy) {
  const titleKey = copy?.titleKey;
  const title = copy?.title;
  return (G._bannerQueue || []).some((b) => {
    if (titleKey && b.titleKey === titleKey) return true;
    if (title && b.title === title) return true;
    return false;
  });
}

function hPhase(p){
  const key = 'phaseId.' + p;
  const val = t(key);
  return val !== key ? val : p;
}

function formatSidebarInfoHtml(s) {
  const ap = s.players[s.active_player];
  const fp = s.players[s.first_player];
  const turn = s.turn || 1;
  const phase = hPhase(s.phase);
  const active = ap?.name || '—';
  const first = fp?.name || '—';
  return t('game.sidebarInfo', {
    turn: `<span class="turn-k">${escapeHtmlText(t('splash.turn', { turn }))}</span>`,
    phase: `<b class="ap">${escapeHtmlText(phase)}</b>`,
    active: `<b>${escapeHtmlText(active)}</b>`,
    first: `<b>${escapeHtmlText(first)}</b>`,
  });
}

function localizeBannerSpec(spec) {
  if (!spec) return spec;
  const out = { ...spec };
  if (spec.titleKey) out.title = t(spec.titleKey, spec.titleVars);
  if (spec.subtitleKey) out.subtitle = t(spec.subtitleKey, spec.subtitleVars);
  if (spec.detailKey) out.detail = t(spec.detailKey, spec.detailVars);
  return out;
}

function splashBanner(opts) {
  return localizeBannerSpec(opts);
}

function splashPerformanceTitle() {
  return t('phaseBanner.performanceTitle');
}

function splashLivePhaseTitle() {
  return t('phaseBanner.liveTitle');
}

function isSplashPerformanceTitle(title) {
  return (title || '').trim() === splashPerformanceTitle();
}

function isSplashLivePhaseTitle(title) {
  return (title || '').trim() === splashLivePhaseTitle();
}

function isSplashTurnTitle(title) {
  const trimmed = (title || '').trim();
  if (!trimmed) return false;
  return /^Turn \d+$/.test(trimmed) || /^ターン\s*\d+$/.test(trimmed) || /^Turno \d+$/.test(trimmed);
}

function parseLivePhaseLogPlayerName(msg) {
  if (!msg) return null;
  const m = msg.match(/^(.+?)(?:'s|') Live Phase\.$/);
  return m ? m[1] : null;
}

function liveJudgeScoreDetail(sc1, sc2, n1, n2, s, myId, prev) {
  const iWin = sc1 > sc2 ? playerNameMatches(n1, s, myId) : sc2 > sc1 ? playerNameMatches(n2, s, myId) : false;
  const iLose = sc1 < sc2 ? playerNameMatches(n1, s, myId) : sc2 < sc1 ? playerNameMatches(n2, s, myId) : false;
  if (sc1 === sc2 && sc1 > 0) {
    const myBefore = (prev?.players?.[myId]?.success_lives || []).length;
    const oppId = myId === 'p1' ? 'p2' : 'p1';
    const oppBefore = (prev?.players?.[oppId]?.success_lives || []).length;
    if (myBefore >= 2 && oppBefore >= 2) return t('splash.liveJudgeTieCappedBoth');
    if (myBefore >= 2) {
      return iWin ? t('splash.liveJudgeTieYouCappedWin') : t('splash.liveJudgeTieOppEarns');
    }
    if (oppBefore >= 2) {
      return iWin ? t('splash.liveJudgeTieYouEarns') : t('splash.liveJudgeTieOppCappedWin');
    }
    return t('splash.liveJudgeTieBothSucceed');
  }
  const winName = sc1 > sc2 ? n1 : n2;
  if (iWin) return t('splash.liveJudgeYouWin');
  if (iLose) return t('splash.liveJudgeOppWin');
  return t('splash.liveJudgeNamedWin', { name: winName });
}

function isSplashTurnBanner(spec) {
  return spec?.titleKey === 'splash.turn' || isSplashTurnTitle(spec?.title);
}

function isSplashPerformanceBanner(spec) {
  return spec?.titleKey === 'phaseBanner.performanceTitle' || isSplashPerformanceTitle(spec?.title);
}

function refreshCenterBannerI18n() {
  const root = el('center-banner');
  if (!root?.classList.contains('show') || !G._lastBannerSpec) return;
  const loc = localizeBannerSpec(G._lastBannerSpec);
  setSplashTitle(el('cb-title'), loc.title || '');
  el('cb-sub').textContent = loc.subtitle || '';
  const det = el('cb-detail');
  if (loc.detail) {
    det.textContent = loc.detail;
    det.style.display = '';
  } else {
    det.textContent = '';
    det.style.display = 'none';
  }
}

function refreshBannerQueueI18n() {
  if (!G._bannerQueue?.length) return;
  G._bannerQueue = G._bannerQueue.map(b => localizeBannerSpec(b));
}

function phaseBannerMainTitle(activePid, myId, activeName) {
  const isMe = !G.isSpectator && activePid === (myId || G.playerId);
  if (isMe) return t('phaseBanner.yourMain');
  const name = activeName || '—';
  const last = name.slice(-1);
  const bannerKey = (last === 's' || last === 'S') ? 'phaseBanner.theirMainS' : 'phaseBanner.theirMain';
  return t(bannerKey, { name });
}

function phaseBannerLiveTitle(activePid, myId, activeName) {
  // Spectators are not a seat — never use "Your …" even when viewing that player's POV.
  const isMe = !G.isSpectator && activePid === (myId || G.playerId);
  if (isMe) return t('phaseBanner.yourLive');
  const name = activeName || '—';
  if (name === '—') return t('phaseBanner.liveTitle');
  const last = name.slice(-1);
  const bannerKey = (last === 's' || last === 'S') ? 'phaseBanner.theirLiveS' : 'phaseBanner.theirLive';
  return t(bannerKey, { name });
}

function livePhaseTitleForState(s, myId) {
  const activePid = s?.active_player;
  return phaseBannerLiveTitle(activePid, myId || G.playerId, s?.players?.[activePid]?.name || '');
}

function livePhaseMessage(title, text) {
  return String(text || '')
    .replace(/^LIVE Phase\s+—\s+/, `${title} — `)
    .replace(/^ライブフェイズ\s*—\s*/, `${title} — `)
    .replace(/^Fase Live\s+—\s+/, `${title} — `);
}

function phaseBarOppMainText(name) {
  if (!name) return t('phaseMsg.mainOpp', { name: '—' });
  const last = name.slice(-1);
  const key = (last === 's' || last === 'S') ? 'phaseMsg.mainOppS' : 'phaseMsg.mainOpp';
  return t(key, { name });
}

function isActiveGameplay(s) {
  const st = s?.status;
  return !!st && st !== 'waiting' && st !== 'ready' && st !== 'finished';
}

/** Allow Performance spectacle when the match ends on this Live round (3rd Success Live). */
function isSpectacleEligibleGameplay(next, prev) {
  if (isActiveGameplay(next)) return true;
  if (next?.status !== 'finished' || !prev) return false;
  if (!perfRoundHasShow(prev, next)
      && !currentRoundHasLivePerformance(prev, next)
      && !logTransitionHasLivePerformance(prev, next)
      && !liveRoundHasLiveCards(prev)) {
    return false;
  }
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  if (G._perfSpectacleDoneKey === perfSpectacleTurnKey(perfPrev, next)) return false;
  return true;
}

function possessiveName(name) {
  if (!name) return '';
  const last = name.slice(-1);
  if (last === 's' || last === 'S') return `${name}'`;
  return `${name}'s`;
}

function phaseBannerCopy(phase, s, myId) {
  const activePid = s?.active_player;
  const active = s?.players?.[activePid]?.name || '—';
  const isMe = !G.isSpectator && activePid === (myId || G.playerId);
  const last = active.slice(-1);
  const theirMainKey = (last === 's' || last === 'S') ? 'phaseBanner.theirMainS' : 'phaseBanner.theirMain';
  const mainEntry = isMe
    ? { titleKey: 'phaseBanner.yourMain' }
    : { titleKey: theirMainKey, titleVars: { name: active } };
  const theirLiveKey = (last === 's' || last === 'S') ? 'phaseBanner.theirLiveS' : 'phaseBanner.theirLive';
  const liveEntry = isMe
    ? { titleKey: 'phaseBanner.yourLive' }
    : { titleKey: theirLiveKey, titleVars: { name: active } };
  const map = {
    coin_flip: { titleKey: 'phaseBanner.coinFlipTitle', subtitleKey: 'phaseBanner.coinFlipSub' },
    setup: { titleKey: 'phaseBanner.setupTitle', subtitleKey: 'phaseBanner.setupSub' },
    active_first: { titleKey: 'phaseBanner.activeTitle', subtitleKey: 'phaseBanner.activeSub' },
    active_second: { titleKey: 'phaseBanner.activeTitle', subtitleKey: 'phaseBanner.activeSub' },
    main_first: { ...mainEntry, subtitleKey: null },
    main_second: { ...mainEntry, subtitleKey: null },
    live_set: { ...liveEntry, subtitleKey: 'phaseBanner.liveSub' },
    live_set_first: { ...liveEntry, subtitleKey: 'phaseBanner.liveSub' },
    live_set_second: { ...liveEntry, subtitleKey: 'phaseBanner.liveSub' },
    live_start_effects: { titleKey: 'phaseBanner.liveStartTitle', subtitleKey: 'phaseBanner.liveStartSub' },
    live_success_effects: { titleKey: 'phaseBanner.liveSuccessTitle', subtitleKey: 'phaseBanner.liveSuccessSub' },
    live_performance_first: { titleKey: 'phaseBanner.performanceTitle', subtitleKey: 'phaseBanner.performanceSub' },
    live_performance_second: { titleKey: 'phaseBanner.performanceTitle', subtitleKey: 'phaseBanner.performanceSub' },
    live_judge: { titleKey: 'phaseBanner.liveJudgeTitle', subtitleKey: 'phaseBanner.liveJudgeSub' },
  };
  const entry = map[phase];
  if (!entry) return splashBanner({ title: hPhase(phase), subtitle: '' });
  return splashBanner(entry);
}

function playerNameMatches(name, s, myId) {
  const me = s?.players?.[myId];
  return name === me?.name || name === s?.players?.[myId]?.name;
}

function isLivePipelineLogBanner(msg) {
  if (!msg) return false;
  if (msg === '=== Performance Phase ===') return true;
  if (/^=== Live Start Effects/.test(msg)) return true;
  if (msg === '=== Live Win/Loss Check Phase ===') return true;
  if (msg === '=== LIVE Phase ===') return true;
  if (/attempts the Live performance!/.test(msg)) return true;
  if (/ performed Live! Blades: /.test(msg)) return true;
  if (/^Live Scores: /.test(msg)) return true;
  return false;
}

function isPostLivePipelineLogBanner(msg) {
  return /^=== Turn \d+ begins ===$/.test(msg || '')
    || /^Mulligan — .+ redrew \d+, .+ redrew \d+\.$/.test(msg || '');
}

function shouldDeferLogBannerDuringLivePlayback(msg) {
  return isLivePipelineLogBanner(msg) || isPostLivePipelineLogBanner(msg);
}

function flushPostLiveLogBanners(prev, next, myId, opts = {}) {
  if (!next || (!isActiveGameplay(next) && next.status !== 'finished')) return;
  // Director may still be active until gate finally — bannersReleased means we may flush.
  if (liveSetPlacementInProgress(next)) return;
  if (G._liveRoundPlaybackActive) return;
  if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active
      && !LiveRoundDirector.bannersReleased) {
    return;
  }
  const from = prev?.log?.length || 0;
  let queuedTurnBegin = false;
  for (const entry of (next.log || []).slice(from)) {
    if (opts.emptySkip && shouldSuppressLivePipelineBanner(entry.msg, prev, next, from)) continue;
    if (!isPostLivePipelineLogBanner(entry.msg)) continue;
    const banner = parseLogToBanner(entry.msg, entry.kind, next, myId, prev, from);
    if (banner) {
      queueCenterBanner(banner);
      queuedTurnBegin = true;
    }
  }
  // A round with no Lives always ends in a new turn. When its "Turn N begins" line was not in
  // this update's log slice, the turn banner was skipped; a repeat is dropped by queueCenterBanner.
  if (opts.emptySkip && !queuedTurnBegin && prev && (next.turn ?? 0) > (prev.turn ?? 0)
      && isMainOrActivePhase(next.phase)) {
    queueTurnBeginBannerForState(next);
    queuedTurnBegin = true;
  }
  if (G._emptyRoundMainBannerOwed) {
    G._emptyRoundMainBannerOwed = false;
    queueMainPhaseBannerAfterEmptyLiveSkip(next, myId);
  }
  if (prev && prev.phase !== next.phase && !leavingEmptyLivePipeline(prev, next)) {
    if (livePlaybackBlocksMainPhaseUi(next, prev)) return;
    if (!(queuedTurnBegin && liveRoundSpectacleDone(prev, next))) {
      showPhaseTransitionBanner(next, myId, prev);
    }
  }
}

function parseLogToBanner(msg, kind, s, myId, prev = null, logFrom = 0) {
  if (!msg) return null;
  const gameplayOrFinalRound = isActiveGameplay(s)
    || (s?.status === 'finished' && (resolvedPerfSignals(s) || logTransitionHasLivePerformance(prev, s)));
  if (!gameplayOrFinalRound) return null;
  if (prev && shouldSuppressLivePipelineBanner(msg, prev, s, logFrom)) return null;
  if (shouldSuppressPostSpectacleSplash(msg, null, prev, s)) return null;
  const me = s.players?.[myId];
  const oppId = myId === 'p1' ? 'p2' : 'p1';

  let m;
  if ((m = msg.match(/^=== Turn (\d+) begins ===$/))) {
    return splashBanner({
      titleKey: 'splash.turn',
      titleVars: { turn: m[1] },
      subtitleKey: null,
      kind: 'phase',
      duration: PHASE_BANNER_MS,
    });
  }
  if ((m = msg.match(/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/))) {
    const [, aName, aN, bName, bN] = m;
    return splashBanner({
      titleKey: 'mulligan.declareTitle',
      subtitleKey: 'mulligan.declareSub',
      subtitleVars: { a: aName, aN, b: bName, bN },
      kind: 'phase',
      duration: 3200,
    });
  }
  if (/— Active Phase:|— Energy Phase:|— Draw Phase\./.test(msg)) return null;
  if ((m = msg.match(/^(.+?) — Deck refresh: shuffled (\d+) card\(s\) from Waiting Room into a new deck\./))) {
    const [, name, n] = m;
    const isMe = playerNameMatches(name, s, myId);
    return splashBanner({
      titleKey: isMe ? 'splash.deckRefresh' : 'splash.deckRefreshOpp',
      titleVars: isMe ? null : { name },
      subtitleKey: 'splash.deckRefreshSub',
      subtitleVars: { n },
      kind: 'phase',
      duration: 2600,
    });
  }
  if (msg === '=== LIVE Phase ===') {
    return null;
  }
  const livePhasePlayer = parseLivePhaseLogPlayerName(msg);
  if (livePhasePlayer !== null) {
    const isMe = !G.isSpectator && playerNameMatches(livePhasePlayer, s, myId);
    const last = livePhasePlayer.slice(-1);
    const oppKey = (last === 's' || last === 'S') ? 'phaseBanner.theirLiveS' : 'phaseBanner.theirLive';
    return splashBanner({
      titleKey: isMe ? 'phaseBanner.yourLive' : oppKey,
      titleVars: isMe ? null : { name: livePhasePlayer },
      subtitleKey: 'phaseBanner.liveSub',
      kind: 'live',
      duration: LIVE_BANNER_MS,
    });
  }
  if (/— LIVE Phase\./.test(msg) || /secretly place 0–3 cards/.test(msg)) return null;
  if (msg === '=== Performance Phase ===') {
    return null;
  }
  if (msg === 'Both players reveal Live storage simultaneously.') return null;
  if (msg === '=== Live Win/Loss Check Phase ===') {
    if (!liveRoundHasLiveCards(s)) return null;
    if (!bothPlayersClearedLiveThisRound(s)) return null;
    return splashBanner({
      titleKey: 'phaseBanner.liveJudgeTitle',
      subtitleKey: null,
      kind: 'live',
      duration: LIVE_BANNER_MS,
    });
  }
  if (msg === '=== Live Round ===') return null;
  if (/^=== Live Start Effects/.test(msg)) {
    if (!liveRoundHasLiveCards(s)) return null;
    if (G._liveStartBannerPresentedSeq === (s?.seq ?? 0)) return null;
    return splashBanner({
      titleKey: 'phaseBanner.liveStartTitle',
      subtitleKey: null,
      kind: 'live',
      duration: LIVE_BANNER_MS,
    });
  }
  if (msg === 'No Lives played this turn.') {
    if (prev) {
      const slice = (s.log || []).slice(logFrom);
      if (!slice.some(e => e.msg === 'No Lives played this turn.')) return null;
    }
    const showTurn = emptyLiveRoundShowTurn(prev, s) ?? inferLiveShowTurn(prev, s);
    if (emptyLiveRoundAlreadyPresented(showTurn)) return null;
    if (prev && isMainOrActivePhase(prev.phase) && isMainOrActivePhase(s?.phase)
        && !isLeavingLiveSetPhase(prev, s)
        && !newLogEntries(prev, s).some(e => e.msg === msg)) {
      return null;
    }
    return splashBanner({
      titleKey: 'splash.noLives',
      subtitleKey: null,
      kind: 'phase',
      duration: 1400,
    });
  }
  if (/attempts the Live performance!/.test(msg)) {
    const name = msg.replace(' attempts the Live performance!', '');
    const isMe = playerNameMatches(name, s, myId);
    return splashBanner({
      titleKey: isMe ? 'splash.youAttemptLive' : 'splash.theyAttemptLive',
      titleVars: isMe ? null : { name },
      subtitleKey: 'splash.attemptSub',
      kind: 'live-attempt',
      duration: 2300,
    });
  }
  if (/waits for a later turn/.test(msg)) {
    const name = msg.split(' waits')[0];
    const isMe = playerNameMatches(name, s, myId);
    return splashBanner({
      titleKey: isMe ? 'splash.youWait' : 'splash.theyWait',
      titleVars: isMe ? null : { name },
      subtitleKey: isMe ? 'splash.youWaitSub' : 'splash.theyWaitSub',
      kind: 'action',
      duration: 1900,
    });
  }
  if ((m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)(?: \| Round: failed \(not all Lives succeeded\))?/))) {
    const [, name, blades, , ok, fail] = m;
    const isMe = playerNameMatches(name, s, myId);
    const roundFailed = /Round: failed \(not all Lives succeeded\)/.test(msg);
    let subKey;
    let subVars;
    if (roundFailed) {
      subKey = 'splash.perfRoundFailed';
      subVars = { ok };
    } else if (fail === '0') {
      subKey = 'splash.perfCleared';
      subVars = { ok };
    } else {
      subKey = 'splash.perfMixed';
      subVars = { ok, fail };
    }
    const sub = t(subKey, subVars);
    const liveTitleVars = isMe ? null : { name: getLocale() === 'ja' ? name : possessiveName(name) };
    return splashBanner({
      titleKey: isMe ? 'splash.yourLivePerformance' : 'splash.theirLive',
      titleVars: liveTitleVars,
      subtitleKey: 'splash.perfSubYell',
      subtitleVars: { blades, sub },
      kind: 'live-perform',
      duration: 2900,
    });
  }
  if (/has no valid Live cards!/.test(msg)) return null;
  if ((m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)/))) {
    const [, n1, s1, n2, s2] = m;
    const sc1 = +s1;
    const sc2 = +s2;
    if (sc1 === 0 && sc2 === 0 && !bothPlayersClearedLiveThisRound(s)) return null;
    if (!bothPlayersClearedLiveThisRound(s)) return null;
    const myScore = playerNameMatches(n1, s, myId) ? sc1 : sc2;
    const oppScore = playerNameMatches(n1, s, myId) ? sc2 : sc1;
    const iWin = sc1 > sc2 ? playerNameMatches(n1, s, myId) : sc2 > sc1 ? playerNameMatches(n2, s, myId) : false;
    const iLose = sc1 < sc2 ? playerNameMatches(n1, s, myId) : sc2 < sc1 ? playerNameMatches(n2, s, myId) : false;
    const detail = liveJudgeScoreDetail(sc1, sc2, n1, n2, s, myId, prev);
    if (G._postSpectacleSplashPause && bothPlayersClearedLiveThisRound(s)) return null;
    if (G._perfSpectacleDoneKey && prev) {
      const perfPrev = buildPerfSpectaclePrev(prev, s) || prev;
      if (G._perfSpectacleDoneKey === perfSpectacleTurnKey(perfPrev, s)) return null;
    }
    holdLiveJudgeOverlay(
      myScore,
      oppScore,
      detail,
      iWin ? 'good' : iLose ? 'bad' : '',
      3800
    );
    return null;
  }
  if (/ wins this Live!/.test(msg)) {
    const name = msg.split(' wins this Live!')[0];
    const isMe = playerNameMatches(name, s, myId);
    return splashBanner({
      titleKey: isMe ? 'splash.successLiveYou' : 'splash.successLiveThey',
      titleVars: isMe ? null : { name },
      subtitleKey: isMe ? 'splash.successLiveSubYou' : 'splash.successLiveSubThey',
      kind: 'success',
      duration: 2800,
    });
  }
  if (msg === 'Both players wait — Live cards stay in storage.') {
    return splashBanner({
      titleKey: 'splash.bothWait',
      subtitleKey: 'splash.bothWaitSub',
      kind: 'action',
      duration: 2100,
    });
  }
  if (/ turn [—–-] Main Phase \(Active/.test(msg)) {
    return null; // covered by phase transition banner (Your / opponent Main Phase)
  }
  if (msg.startsWith('Game started!')) {
    return splashBanner({
      titleKey: 'splash.gameStart',
      subtitleKey: null,
      kind: 'phase',
      duration: PHASE_BANNER_MS,
    });
  }
  if (msg.startsWith('--- Turn ') && msg.endsWith(' ---')) {
    return null; // skip minor turn divider if Turn N begins follows
  }
  return null;
}

function isLiveJudgePhase(s) {
  return s?.phase === 'live_judge' && liveStorageHasCards(s);
}

function setJudgeHint(text, tone) {
  const hint = el('judge-hint');
  if (!hint) return;
  clearTimeout(G._judgeHintTimer);
  if (!text) {
    hint.classList.remove('show', 'good', 'bad');
    hint.textContent = '';
    return;
  }
  hint.textContent = text;
  hint.classList.add('show');
  hint.classList.toggle('good', tone === 'good');
  hint.classList.toggle('bad', tone === 'bad');
  G._judgeHintTimer = setTimeout(() => {
    hint.classList.remove('show', 'good', 'bad');
  }, 12000);
}

function holdLiveJudgeOverlay(myScore, oppScore, hint, tone, ms) {
  if (liveJudgePresentationPending() || G._skipJudgeOverlay || G._postSpectacleSplashPause) return;
  G._liveJudgeOverlayHold = true;
  G._liveJudgeScores = { my: myScore, opp: oppScore };
  el('ljo-my-scr').textContent = myScore;
  el('ljo-op-scr').textContent = oppScore;
  const root = el('live-judge-overlay');
  if (root) { root.classList.add('show'); root.hidden = false; }
  if (hint) setJudgeHint(hint, tone);
  clearTimeout(G._liveJudgeOverlayTimer);
  G._liveJudgeOverlayTimer = setTimeout(() => {
    G._liveJudgeOverlayHold = false;
    G._liveJudgeScores = null;
    if (!isLiveJudgePhase(G.gameState)) setJudgeHint('', '');
    if (G.gameState?.players) {
      const myId = G.playerId;
      const oppId = myId === 'p1' ? 'p2' : 'p1';
      updateLiveJudgeOverlay(G.gameState, G.gameState.players[myId], G.gameState.players[oppId], myId);
    } else {
      el('live-judge-overlay')?.classList.remove('show');
    }
  }, ms);
}

function clearPerfSpectacleDoneKeysOnly() {
  G._perfSpectacleDoneKey = null;
  G._perfSpectacleDoneTurns = null;
  try { sessionStorage.removeItem(PERF_SPECTACLE_DONE_STORAGE_KEY); } catch (e) {}
}

function clearPerfSpectacleDoneStorage() {
  clearPerfSpectacleDoneKeysOnly();
  G._liveStorageRevealDoneTurns = null;
  G._liveShowPerfPresentedTurns = null;
  G._liveShowPerfPresentedRounds = null;
  G._liveShowOutcomesPresentedRounds = null;
  G._liveShowOutcomesPresentedTurns = null;
  G._liveShowJudgePresentedTurns = null;
  G._liveShowPresentedKeys = null;
  try {
    if (typeof LIVE_PERF_PRESENTED_STORAGE_KEY === 'string') {
      sessionStorage.removeItem(LIVE_PERF_PRESENTED_STORAGE_KEY);
    }
  } catch (e) {}
}

function collectPerfSpectacleDoneTurnsFromLog(s) {
  const turns = new Set();
  if (!s?.log) return turns;
  let inTurn = 1;
  for (const e of s.log) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (/ performed Live! Blades: /.test(e.msg || '')) {
      turns.add(inTurn);
    }
  }
  return turns;
}

function primeReplayEmptyLivePresentedFromLog(s, owedTurn = null) {
  if (!s?.log?.length) return;
  let inTurn = 1;
  for (const e of s.log) {
    const t = parseTurnMarker(e.msg);
    if (t != null) inTurn = t;
    if (e.msg !== 'No Lives played this turn.') continue;
    // Still to be shown: leave it for presentLiveRound (it seals the turn itself).
    if (owedTurn != null && inTurn === owedTurn && !emptyLiveRoundAlreadyPresented(inTurn)) continue;
    if (!G._emptyLiveRoundPresentedTurns) G._emptyLiveRoundPresentedTurns = new Set();
    G._emptyLiveRoundPresentedTurns.add(inTurn);
    if (!G._perfSpectacleDoneTurns) G._perfSpectacleDoneTurns = new Set();
    G._perfSpectacleDoneTurns.add(inTurn);
  }
}

function primePerfSpectacleDoneKeysFromLog(s) {
  const turns = collectPerfSpectacleDoneTurnsFromLog(s);
  if (!turns.size) return;
  // Only leave the in-pipeline turn unsealed so mid-LIVE joins still get the show.
  // Refreshing into Main must seal ALL historical turns (otherwise stale flips/splash).
  const pending = detectPendingLiveSpectacleTurn(null, s);
  if (pending != null && isLiveSpectaclePipelinePhase(s?.phase)) {
    turns.delete(pending);
  }
  // Server live_show cursor is authoritative — never seal that turn from log alone
  // (Yell math writes "performed Live!" before the client has watched the beat).
  const liveShowTurn = s?.live_show?.turn;
  if (s?.live_show?.stage && s.live_show.stage !== 'done' && liveShowTurn != null) {
    turns.delete(Number(liveShowTurn));
  }
  if (!turns.size) return;
  G._perfSpectacleDoneTurns = turns;
  if (!G._liveStorageRevealDoneTurns) G._liveStorageRevealDoneTurns = new Set();
  for (const t of turns) G._liveStorageRevealDoneTurns.add(t);
  const keys = [...turns].sort((a, b) => a - b).map(t => `${t}:live_show`);
  G._perfSpectacleDoneKey = keys[keys.length - 1];
  try {
    if (G.roomId) {
      sessionStorage.setItem(PERF_SPECTACLE_DONE_STORAGE_KEY, JSON.stringify({
        roomId: G.roomId,
        key: G._perfSpectacleDoneKey,
        keys,
      }));
    }
  } catch (e) {}
}

function savePerfSpectacleDoneKey(perfPrev, next, forceTurn = null) {
  const turn = forceTurn ?? inferLiveShowTurn(perfPrev, next);
  const key = `${turn}:live_show`;
  if (Number.isFinite(turn)) {
    if (!G._perfSpectacleDoneTurns) G._perfSpectacleDoneTurns = new Set();
    G._perfSpectacleDoneTurns.add(turn);
  }
  G._perfSpectacleDoneKey = key;
  try {
    if (G.roomId) {
      const keys = G._perfSpectacleDoneTurns
        ? [...G._perfSpectacleDoneTurns].sort((a, b) => a - b).map(t => `${t}:live_show`)
        : [key];
      sessionStorage.setItem(PERF_SPECTACLE_DONE_STORAGE_KEY, JSON.stringify({
        roomId: G.roomId,
        key,
        keys,
      }));
    }
  } catch (e) {}
}

function restorePerfSpectacleDoneKey() {
  if (G._perfSpectacleDoneKey || !G.roomId) return;
  try {
    const raw = sessionStorage.getItem(PERF_SPECTACLE_DONE_STORAGE_KEY);
    if (!raw) return;
    const data = JSON.parse(raw);
    if (data?.roomId !== G.roomId) return;
    if (Array.isArray(data.keys) && data.keys.length) {
      G._perfSpectacleDoneTurns = new Set(
        data.keys
          .map(k => parseInt(String(k).split(':')[0], 10))
          .filter(n => Number.isFinite(n))
      );
      G._perfSpectacleDoneKey = data.keys[data.keys.length - 1];
      return;
    }
    if (data?.key) G._perfSpectacleDoneKey = data.key;
  } catch (e) {}
}

function prevWasInLiveSetPlacement(prev) {
  const ph = prev?.phase;
  return ph === 'live_set' || ph === 'live_set_first' || ph === 'live_set_second';
}

function spectacleAlreadyPlayedForState(next, prev = null) {
  if (!next) return false;
  const showTurn = primaryLiveShowTurn(prev, next);
  if (showTurn == null) return false;
  const doneKey = `${showTurn}:live_show`;
  if (liveSpectacleDoneForTurn(showTurn)) return true;
  if (G._perfSpectacleDoneKey === doneKey) return true;
  try {
    const raw = sessionStorage.getItem(PERF_SPECTACLE_DONE_STORAGE_KEY);
    if (raw) {
      const data = JSON.parse(raw);
      if (data?.roomId === G.roomId) {
        if (Array.isArray(data.keys) && data.keys.includes(doneKey)) {
          G._perfSpectacleDoneKey = doneKey;
          return true;
        }
        if (data?.key === doneKey) {
          G._perfSpectacleDoneKey = doneKey;
          return true;
        }
      }
    }
  } catch (e) {}
  // Only trust explicit client playback markers (memory / sessionStorage).
  // Do not infer "already played" from perf signals in state — CPU/PvP can advance
  // to live_judge before the client ever ran the spectacle (see debug H-A).
  return false;
}

function markSpectacleDoneFromState(s, prev = null) {
  if (!s || G._perfSpectacleDoneKey) return;
  if (detectPendingLiveSpectacleTurn(prev, s) != null) return;
  const showTurn = inferLiveShowTurn(prev, s);
  if (liveSpectacleOwed(prev, s, showTurn)) return;
  if (!spectacleAlreadyPlayedForState(s, prev)) return;
  savePerfSpectacleDoneKey(buildPerfSpectaclePrev(prev, s), s);
}

function perfSpectacleTurnKey(perfPrev, next) {
  return `${inferLiveShowTurn(perfPrev, next)}:live_show`;
}

function liveRoundSpectacleDone(prev, s) {
  if (!s) return false;
  return spectacleDoneForTransition(prev, s);
}

function isPostSpectaclePhaseBanner(phase) {
  return ['active_first', 'active_second', 'main_first', 'main_second',
    'live_success_effects', 'live_judge', 'live_start_effects',
    'live_performance_first', 'live_performance_second'].includes(phase);
}

function isPostSpectacleLogSplash(msg) {
  if (!msg) return false;
  if (isPostLivePipelineLogBanner(msg)) return false;
  if (/ wins this Live!/.test(msg)) return true;
  if (msg === '=== Live Win/Loss Check Phase ===') return true;
  if (/^=== Live Start Effects/.test(msg)) return true;
  if (isLivePipelineLogBanner(msg)) return true;
  return false;
}

function shouldSuppressPostSpectacleSplash(msg, phase, prev, s) {
  if (isLiveRoundPlaybackActive()) {
    if (phase && (phase.startsWith('main_') || phase === 'active_first' || phase === 'active_second')) return true;
    if (msg && /^=== Turn \d+ begins ===$/.test(msg)) return true;
  }
  if (livePlaybackBlocksMainPhaseUi(s, prev)) {
    if (phase && phase.startsWith('main_')) return true;
    if (msg && /^=== Turn \d+ begins ===$/.test(msg)) return true;
  }
  if (prev && shouldIgnoreStaleLivePerfSignals(prev, s)) return false;
  if (!G._postSpectacleSplashPause && !(prev && liveRoundSpectacleDone(prev, s))) return false;
  if (msg && isPostSpectacleLogSplash(msg)) return true;
  if (phase && isPostSpectaclePhaseBanner(phase)) return true;
  return false;
}

function queueTurnBeginBannerForState(s) {
  const turn = s?.turn;
  if (!turn) return;
  queueCenterBanner(splashBanner({
    titleKey: 'splash.turn',
    titleVars: { turn },
    subtitleKey: null,
    kind: 'phase',
    duration: PHASE_BANNER_MS,
  }));
}

function isLivePerformancePhase(phase) {
  return phase === 'live_performance_first' || phase === 'live_performance_second'
    || phase === 'live_success_effects';
}

function isLiveSpectaclePipelinePhase(phase) {
  return phase === 'live_set' || phase === 'live_start_effects'
    || isLivePerformancePhase(phase) || phase === 'live_judge';
}

function ensurePollHoldReleased(s) {
  if (!G._livePollHold) return;
  const ph = s?.phase;
  if (isLiveSpectaclePipelinePhase(ph) || ph === 'live_success_effects') return;
  if (G.animating && (ph === 'live_set' || isLiveSpectaclePipelinePhase(ph))) return;
  TCG_DEBUG.log('poll', 'release hold (left live pipeline)', { phase: ph, animating: G.animating });
  releaseLivePolls();
}

function clearCenterBannerQueue() {
  G._bannerDrainGen = (G._bannerDrainGen || 0) + 1;
  G._bannerQueue = [];
  cancelCenterBannerAutoDismiss();
  el('center-banner')?.classList.remove('show');
  resolveCenterBannerShow();
  if (G._bannerActive) {
    G._bannerActive = false;
    notifyBannerIdleWaiters();
  }
}

/** Remove only stale Performance-phase splash work; preserve queued Main banners. */
function cancelStalePerformancePhaseSplash() {
  const queued = G._bannerQueue || [];
  G._bannerQueue = queued.filter((spec) => !isSplashPerformanceBanner(spec));
  if (!performancePhaseBannerShowing()) return;
  G._bannerDrainGen = (G._bannerDrainGen || 0) + 1;
  cancelCenterBannerAutoDismiss();
  el('center-banner')?.classList.remove('show');
  resolveCenterBannerShow();
  G._bannerActive = false;
  notifyBannerIdleWaiters();
  if (G._bannerQueue.length) queueMicrotask(drainCenterBannerQueue);
}

async function waitForCenterBannersClear() {
  await waitForBannersIdle();
  clearCenterBannerQueue();
}

/** Wait for any active splash, dismiss it, but keep queued pipeline banners. */
async function prepareLiveRoundBannerSlot() {
  await waitForBannersIdle();
  dismissCenterBannerIfShowing();
}

function markPerfSplashShown(showTurn, prev, next) {
  if (!G._perfSplashShownTurns) G._perfSplashShownTurns = new Set();
  const turns = new Set(candidateLiveShowTurns(prev, next));
  if (showTurn != null) turns.add(showTurn);
  for (const t of turns) {
    if (t != null) G._perfSplashShownTurns.add(t);
  }
  if (showTurn != null) G._perfSplashShownForTurn = showTurn;
}

/** Block duplicate Performance splashes when show-turn inference oscillates (1 vs 2). */
function perfSplashAlreadyShown(showTurn, prev, next) {
  const turns = new Set(candidateLiveShowTurns(prev, next));
  if (showTurn != null) turns.add(showTurn);
  for (const t of turns) {
    if (t != null && G._perfSplashShownTurns?.has(t)) return true;
    if (t != null && G._perfSplashShownForTurn === t) return true;
  }
  return false;
}

function performancePhaseBannerShowing() {
  const root = el('center-banner');
  if (!root?.classList.contains('show')) return false;
  return isSplashPerformanceBanner(G._lastBannerSpec)
    || isSplashPerformanceTitle(el('cb-title')?.textContent);
}

function performancePhaseBannerQueued() {
  return (G._bannerQueue || []).some(b => isSplashPerformanceBanner(b));
}

async function ensurePerformancePhaseSplash(showTurn, prev, next) {
  if (!shouldShowMatchSplash()) return;
  const p = prev ?? G.gameState;
  const n = next ?? G.gameState;
  const turn = showTurn ?? primaryLiveShowTurn(p, n) ?? inferLiveShowTurn(p, n);
  if (perfSplashAlreadyShown(turn, p, n)) return;
  if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('performance_splash');
  if (typeof sfxPlay === 'function') sfxPlay('phase_performance', { volume: 0.85 });
  if (performancePhaseBannerShowing() || performancePhaseBannerQueued()) {
    await waitForBannersIdle();
    markPerfSplashShown(turn, p, n);
    return;
  }
  await showCenterBannerNow(splashBanner({
    titleKey: 'phaseBanner.performanceTitle',
    subtitleKey: null,
    kind: 'live',
    duration: LIVE_BANNER_MS,
  }));
  markPerfSplashShown(turn, p, n);
}

/** Decide reveal flip, empty-round skip, and whether to run Performance spectacle. */
function liveRoundPresentationPlan(prev, next, opts = {}) {
  if (!prev || !next) return { needsLiveReveal: false, wantsSpectacle: false, wantsEmptyRound: false, hadLives: false };
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) {
    return { needsLiveReveal: false, wantsSpectacle: false, wantsEmptyRound: false, hadLives: false, showTurn: inferLiveShowTurn(prev, next) };
  }
  rememberPerfSpectacleBaseline(prev, next);
  const leavingLiveSet = isLeavingLiveSetPhase(prev, next);
  const emptyRound = isEmptyLiveSkipTransition(prev, next);
  const needsLiveReveal = shouldRevealLiveStorageForRound(prev, next, emptyRound);
  const hadLives = roundHasLivePerformanceSignals(prev, next);
  const showTurn = opts.forceSpectacleTurn ?? inferLiveShowTurn(prev, next);
  let wantsSpectacle = emptyRound ? false : shouldTriggerPerfSpectacle(prev, next);
  if (!emptyRound && !wantsSpectacle && shouldForceLiveSpectacle(prev, next)) {
    wantsSpectacle = true;
    TCG_DEBUG.log('live', 'force spectacle (log/atomic pipeline)', TCG_DEBUG.trans(prev, next));
  }
  if (!emptyRound && !wantsSpectacle && opts.forceSpectacleTurn != null && !liveSpectacleDoneForTurn(showTurn)
      && roundHasLivePerformanceSignals(prev, next) && perfRoundHasShow(prev, next)
      && !pendingPromptBlocksPerfSpectacle(next)) {
    wantsSpectacle = true;
    TCG_DEBUG.log('live', 'force spectacle (pending turn gate)', { showTurn, ...TCG_DEBUG.trans(prev, next) });
  }
  if (!emptyRound && !wantsSpectacle && liveRoundRequiresSpectacle(prev, next, showTurn)) {
    wantsSpectacle = true;
    TCG_DEBUG.log('live', 'force spectacle (live cards in round)', { showTurn, ...TCG_DEBUG.trans(prev, next) });
  }
  const wantsEmptyRound = leavingLiveSet && emptyRound;
  return { needsLiveReveal, wantsSpectacle, wantsEmptyRound, hadLives, showTurn };
}

/** Play reveal + performance spectacle when the match ends on the same Live round (e.g. 3rd Success Live). */
async function waitForLivePresentationIdle(timeoutMs = 120000) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const busy = !!(G._liveSpectacleGateRunning || G._liveRoundPlaybackActive || G._perfSpectacleActive
      || G.animating
      || (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active));
    if (!busy) return true;
    await new Promise((r) => setTimeout(r, 50));
  }
  TCG_DEBUG.warn('live', 'waitForLivePresentationIdle timed out');
  return false;
}

/**
 * The show panel is up and nothing is running behind it: a beat this client already
 * confirmed, left on screen while it waited for the other player (a spectator: for the
 * players). Nothing is coming to close such a panel, so waiting for it to go away only
 * runs into a cap. `callerHoldsAnimating`: the caller raised G.animating itself, so that
 * flag says nothing about the panel.
 */
function liveShowPanelLeftOver(opts = {}) {
  const directorActive = typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active;
  return !!G._perfSpectacleActive
    && !G._liveSpectacleGateRunning && !G._liveRoundPlaybackActive
    && !G._liveShowRunnerActive && !directorActive
    && !(G.animating && !opts.callerHoldsAnimating);
}

async function maybePlayFinalLiveRoundPresentation(prev, next, newEntries, opts = {}) {
  if (!prev || !next) return false;
  // Drop premature Performance-only seals so match-end / cleared live_show still
  // plays outcomes + Win/Loss verdict (#398/#399).
  prepareLiveResultsRecovery(prev, next);
  // If a live round is already presenting, let it finish — do not start a second
  // spectacle (yell spam) or abort mid-animation into the win overlay.
  const directorActive = typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active;
  if (G._liveSpectacleGateRunning || G._liveRoundPlaybackActive || G._perfSpectacleActive
      || directorActive) {
    const showTurn = inferLiveShowTurn(prev, next);
    // A leftover panel (see liveShowPanelLeftOver): the round, or the match, ended while
    // this client waited on a beat it had confirmed. Waiting for that panel only ran into
    // the 15 s cap below, or the match watchdog's 12 s soft abort.
    const leftoverPanelOnly = liveShowPanelLeftOver({
      callerHoldsAnimating: !!opts.callerHoldsAnimating,
    });
    let settled = true;
    if (leftoverPanelOnly) {
      TCG_DEBUG.log('live', 'maybePlayFinalLiveRoundPresentation: leftover show panel, not waiting');
      // Win/Loss verdict on the panel that is already up, the way the Live show runner
      // plays it for the client whose confirmation ended the match. Not for a show that
      // was cut off with its stage still on the board (forfeit).
      const endStage = next.live_show?.stage;
      if ((!endStage || endStage === 'done')
          && typeof ensureLiveRoundJudgeResultsPresented === 'function') {
        await ensureLiveRoundJudgeResultsPresented(prev, next, G.playerId);
      }
    } else {
      TCG_DEBUG.log('live', 'maybePlayFinalLiveRoundPresentation: wait for in-flight presentation');
      settled = await waitForLivePresentationIdle(15000);
    }
    const resultsStillOwed = liveRoundResultsPresentationOwed(prev, next);
    if (liveSpectacleDoneForTurn(showTurn) && !resultsStillOwed) {
      // Spectators seal on judge without closing — clear chrome so finish UI is not blocked.
      if (G._perfSpectacleActive && typeof perfCloseSpectacle === 'function') perfCloseSpectacle();
      // Performance may be sealed while Live→Success flights are still owed (e.g. 3rd Success win).
      if (typeof playOwedLiveStorageOutcomesBeforeFinish === 'function') {
        G.animating = true;
        try {
          await playOwedLiveStorageOutcomesBeforeFinish(G._livePostRevealBoard || prev, next, G.playerId);
        } finally {
          G.animating = false;
        }
      }
      return true;
    }
    // Leftover panel with the round still owed: clear it, so the steps below start from
    // a closed panel as they do after the wait.
    if (leftoverPanelOnly && G._perfSpectacleActive && typeof perfCloseSpectacle === 'function') {
      perfCloseSpectacle();
    }
    if (!settled) {
      TCG_DEBUG.warn('live', 'final Live presentation still busy — recovering owed spectacle', {
        showTurn,
      });
      const recovered = typeof abortStuckLiveRoundPlayback === 'function'
        && abortStuckLiveRoundPlayback('final Live spectacle recovery');
      if (!recovered && typeof abortGameplayPresentation === 'function') {
        abortGameplayPresentation({ skipAbortFlag: true });
      }
      G._presentationAborted = false;
    }
  }
  const plan = liveRoundPresentationPlan(prev, next);
  if (!plan.wantsSpectacle && liveRoundResultsPresentationOwed(prev, next)) {
    plan.wantsSpectacle = true;
    TCG_DEBUG.log('live', 'force final Live results presentation', {
      showTurn: plan.showTurn,
      status: next.status,
      phase: next.phase,
    });
  }
  const storageOwed = typeof liveStorageStillNeedsOutcomeExits === 'function'
    && liveStorageStillNeedsOutcomeExits(G._livePostRevealBoard || prev, next);
  if (!plan.needsLiveReveal && !plan.wantsSpectacle && !plan.wantsEmptyRound && !storageOwed) return false;
  if (!plan.needsLiveReveal && !plan.wantsSpectacle && !plan.wantsEmptyRound && storageOwed) {
    G.animating = true;
    try {
      if (typeof playOwedLiveStorageOutcomesBeforeFinish === 'function') {
        await playOwedLiveStorageOutcomesBeforeFinish(G._livePostRevealBoard || prev, next, G.playerId);
      }
      return true;
    } finally {
      G.animating = false;
      releaseLivePollsAndFlush();
    }
  }
  TCG_DEBUG.log('live', 'maybePlayFinalLiveRoundPresentation', plan, TCG_DEBUG.trans(prev, next));
  G.animating = true;
  try {
    await presentLiveRound(prev, next, G.playerId, { newEntries });
    return true;
  } finally {
    G.animating = false;
    releaseLivePollsAndFlush();
  }
}

function syncLogAfterLivePresentation(next, prev) {
  catchUpGameLog(next, prev ?? G.gameState);
}

function isLiveSuccessDiscardPrompt(state) {
  const pr = state?.pending_prompt;
  if (pr?.type !== 'effect_discard_hand') return false;
  if (state?.phase === 'live_success_effects') return true;
  if (state?._performance_continue) return true;
  return isLiveSpectaclePipelinePhase(state?.phase);
}

function isPostLiveSkillPrompt(state) {
  const pr = state?.pending_prompt;
  if (!pr) return false;
  if (pr.type === 'pick_judge_success_live') return true;
  // Sakaku♡CROSSROADS replaces its successful Live from the Waiting Room.
  // It is created during Live Judge and deferred while the Performance
  // spectacle plays, then must be surfaced before polling is released.
  if (pr.type === 'replace_success_with_wr_live') return true;
  if (isLiveSuccessDiscardPrompt(state)) return true;
  if (state?.phase === 'live_success_effects' && !isMidSpectacleYellRetryPrompt(state)) return true;
  return false;
}

function shouldDeferLiveSuccessDiscardUi(s, myId) {
  if (!isLiveSuccessDiscardPrompt(s)) return false;
  if (s.pending_prompt?.responder !== myId) return false;
  // Open discard picker must stay interactive. Re-defer (deferred draw mask / anim
  // flags) used to closeM(hand-pick) mid-tap and rebuild the fan, freezing discard
  // — especially after Wait/spectacle churn (#83 item 5).
  if (el('overlay-hand-pick')?.classList.contains('open') && G.handPickCtx) return false;
  if (G._perfSpectacleActive) return true;
  // After Performance, do not keep the picker closed for lingering draw-mask IIDs.
  if (G._liveRoundPostSpectacleReady) return false;
  if (G._deferredHandDrawIids?.size) return true;
  if (G.animating) return true;
  return false;
}

function shouldDeferPromptForLivePresentation(s, myId) {
  if (shouldDeferLiveSuccessDiscardUi(s, myId)) return true;
  const pr = s?.pending_prompt;
  if (!pr || pr.responder !== myId) return false;
  // Success-Live pick must not softlock Win/Loss behind a stuck spectacle flag.
  if (pr.type === 'pick_judge_success_live') {
    const heartsDone = typeof liveShowHeartsResolvedFromBoard === 'function'
      && liveShowHeartsResolvedFromBoard(s);
    const pastPerf = typeof liveShowStageAtLeast === 'function'
      && liveShowStageAtLeast(s, 'outcomes');
    const stageGone = !s.live_show || s.live_show.stage === 'done';
    const wlrPhase = s.phase === 'live_judge' || s.phase === 'live_success_effects';
    if (heartsDone || pastPerf || stageGone || wlrPhase) {
      G._liveRoundPostSpectacleReady = true;
      if (typeof perfClearHeartCheckHold === 'function') perfClearHeartCheckHold();
      return false;
    }
    if (G._perfSpectacleActive && !G._liveRoundPostSpectacleReady) return true;
    return false;
  }
  // START:DASH / other Live Success surveil — same rule: never park forever on a
  // leftover _liveRoundPlaybackActive after the show cursor already advanced.
  if (pr.type === 'surveil_arrange'
      || pr.type === 'surveil_pick_one'
      || pr.type === 'surveil_pick_one_hand_rest_wr') {
    if (G._perfSpectacleActive && !G._liveRoundPostSpectacleReady) return true;
    return false;
  }
  // Aqours leftover Live → deck place after judge: also must surface.
  if (pr.type === 'sbp6_live_wr_deck_position') {
    if (G._perfSpectacleActive && !G._liveRoundPostSpectacleReady) return true;
    return false;
  }
  // Yume Wazurai / other Live Success yes-no: hold until Performance finishes.
  if (isDeferredLiveSuccessPrompt(s) && pr.type !== 'pick_judge_success_live') {
    if (G._perfSpectacleActive && !G._liveRoundPostSpectacleReady) return true;
    if (G._liveRoundPlaybackActive && !G._liveRoundPostSpectacleReady) return true;
    return false;
  }
  if (isMidSpectacleYellRetryPrompt(s)) {
    // Only defer while early yell spectacle is still animating. Otherwise surface
    // Yes/No (Kurage mill / no-live retry) so Performance can reach heart check.
    if (G._perfSpectacleActive) {
      const phase = G._perfSpectaclePhase || 'closed';
      if (perfPhaseIdx(phase) < perfPhaseIdx('yell_opp')) return true;
    }
    return false;
  }
  if (G._liveRoundPlaybackActive && !G._liveRoundPostSpectacleReady) {
    if (s.phase === 'live_start_effects') return false;
    if (PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type) || isLiveSuccessDiscardPrompt(s)
        || isDeferredLiveSuccessPrompt(s)) return true;
  }
  if (!PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type)) return false;
  const spectaclePrev = G._deferPerfSpectaclePrev;
  // Spectacle finished — surface pick_judge_success_live even while presentLiveRound still holds animating.
  if (liveRoundSpectacleDone(spectaclePrev, s)) {
    return false;
  }
  // Steps 7-8: judge success pick must show after spectacle segment even if replay skipped.
  if (G._liveRoundPostSpectacleReady) {
    return false;
  }
  if (G._perfSpectacleActive || G._deferredLiveState) return true;
  if (G.animating) return true;
  if (G._liveRoundPlaybackActive && spectaclePrev
      && liveRoundPresentationPlan(spectaclePrev, s).wantsSpectacle) {
    return true;
  }
  return false;
}

function clearLiveSuccessHandDeferral(s) {
  if (!isLiveSuccessDiscardPrompt(s) && !G._deferredHandDrawIids?.size) return;
  G._deferredHandDrawIids = null;
}

function collectLiveSuccessDeferredDrawIids(prev, next) {
  if (!isLiveSuccessDiscardPrompt(next) || !prev) return new Set();
  return new Set(
    diffCardMoves(prev, next)
      .filter(m => isHiddenSourceToHand(m))
      .map(m => m.iid)
      .filter(Boolean)
  );
}

function syncLiveSuccessPresentationDefer(prev, next) {
  if (!isLiveSuccessDiscardPrompt(next)) return;
  // Do not re-hide draws once the discard fan is interactive.
  if (el('overlay-hand-pick')?.classList.contains('open') && G.handPickCtx) {
    if (next.pending_prompt) G._deferredPromptState = next;
    return;
  }
  const iids = collectLiveSuccessDeferredDrawIids(prev, next);
  if (iids.size) G._deferredHandDrawIids = iids;
  if (next.pending_prompt) G._deferredPromptState = next;
}

const LIVE_PERF_LOG_RE = / performed Live! Blades: /;

function liveSuccessDeferredEffectLogEntries(prev, next, newEntries) {
  if (!isLiveSuccessDiscardPrompt(next)) return [];
  const from = prev?.log?.length || 0;
  const entries = newEntries?.length ? newEntries : (next.log || []).slice(from);
  const perfIdx = entries.findIndex(e => LIVE_PERF_LOG_RE.test(e.msg || ''));
  if (perfIdx >= 0) {
    const drawBefore = entries.slice(0, perfIdx).filter(logEntryHasDeckToHandDrawAnim);
    const after = entries.slice(perfIdx + 1);
    const drawAfter = after.filter(logEntryHasDeckToHandDrawAnim);
    const logOnlyAfter = after.filter(e => !logEntryHasDeckToHandDrawAnim(e));
    return [...drawBefore, ...drawAfter, ...logOnlyAfter];
  }
  const perfInPrev = (prev?.log || []).some(e => LIVE_PERF_LOG_RE.test(e.msg || ''));
  return perfInPrev
    ? entries.filter(e => logEntryHasDeckToHandDrawAnim(e) || !e.anim?.length)
    : entries.filter(logEntryHasDeckToHandDrawAnim);
}

function liveSuccessFollowUpLogEntries(prev, next, newEntries) {
  return liveSuccessDeferredEffectLogEntries(prev, next, newEntries);
}

async function playLiveSuccessDeferredEffects(prev, final, myId, newEntries) {
  if (isPresentationSuperseded() || final?.status === 'finished') return false;
  if (!isLiveSuccessDiscardPrompt(final)) return false;
  const effectEntries = liveSuccessDeferredEffectLogEntries(prev, final, newEntries);
  const deferIids = collectLiveSuccessDeferredDrawIids(prev, final);
  if (!effectEntries.length && !deferIids.size) {
    clearLiveSuccessHandDeferral(final);
    if (final.pending_prompt?.responder === myId) ensurePendingPromptSurfaced(final, myId);
    return false;
  }
  TCG_DEBUG.log('live', 'playLiveSuccessDeferredEffects', {
    effectEntries: effectEntries.length,
    deferDraws: deferIids.size,
  });
  if (!G._deferredPromptState?.pending_prompt) G._deferredPromptState = final;
  let playback = logSyncPlaybackFromPrev(prev, final);
  playback.phase = final.phase;
  G.gameState = playback;
  G._prevLogLen = playback.log.length;
  renderGame(playback, { skipHand: true, skipOppHand: true, skipLog: true, skipPrompt: true });
  updateOpponentSkillWaitBanner(final, myId);
  const animatedDrawIids = new Set();
  try {
    for (const entry of effectEntries) {
      if (entry.anim?.length) {
        let specs = entry.anim.filter(spec => findCardInState(final, spec.iid, spec.pid));
        specs = specs.filter(spec => {
          if (spec.to === 'hand' && ['main_deck', 'energy_deck'].includes(spec.from)) {
            if (animatedDrawIids.has(spec.iid)) return false;
            animatedDrawIids.add(spec.iid);
          }
          return true;
        });
        if (specs.length > 1) await playAnimSpecBatch(specs, playback, final, myId);
        else if (specs.length === 1) await playAnimSpec(specs[0], playback, final, myId, 0);
      }
      appendSingleLogEntry(entry);
      playback.log.push(entry);
      G._prevLogLen = playback.log.length;
      await sleep(ANIM_STEP_MS);
    }
    const pendingDrawIids = deferIids.size ? deferIids : animatedDrawIids;
    if (pendingDrawIids.size) {
      const tailMoves = pickDeferredHandDrawMoves(
        diffCardMoves(playback, final),
        pendingDrawIids
      ).filter(m => !animatedDrawIids.has(m.iid));
      if (tailMoves.length) {
        const prevRects = collectCardRects();
        const handBefore = collectHandSlotRects();
        G._animHideIids = animHideIidsForMoves(playback, tailMoves);
        await playCardMoveAnimations(playback, final, prevRects, myId, handBefore, collectHandSlotRects(), tailMoves);
        G._animHideIids = null;
      }
    }
    clearLiveSuccessHandDeferral(final);
    G.gameState = final;
    renderGame(final, {
      skipHand: final.pending_prompt?.responder !== myId && handLayoutUnchanged(prev, final, myId),
      skipLog: true,
    });
  } finally {
    G._deferredHandDrawIids = null;
    clearDeferredPromptState();
  }
  updateOpponentSkillWaitBanner(final, myId);
  if (final.pending_prompt?.responder === myId) {
    ensurePendingPromptSurfaced(final, myId);
  }
  return true;
}

/** Orchestrate live storage reveal, WR discards, and Performance spectacle for one round. */
async function presentLiveRound(prev, next, myId, opts = {}) {
  if (settledMainBlocksLiveSpectacle(prev, next)) {
    TCG_DEBUG.log('live', 'presentLiveRound skip (settled Main — no Performance outside Performance)');
    dropStaleLiveRoundPlaybackBoards('presentLiveRound: settled Main');
    return { reveal: false, spectacle: false, empty: false };
  }
  if (isLeavingLiveSetPhase(prev, next) && liveStorageHasCards(prev)) {
    refreshLiveSetStorageBaseline(prev);
  }
  prev = effectiveEmptyLiveRoundPrev(prev, next);
  if (isLiveSetPlacementOnly(prev, next) || liveSetPlacementInProgress(next)) {
    TCG_DEBUG.log('live', 'presentLiveRound skip (live_set placement open)');
    return { reveal: false, spectacle: false, empty: false };
  }
  const plan = liveRoundPresentationPlan(prev, next, opts);
  const forceEmpty = !!opts.forceEmptyRound;
  const emptySkip = plan.wantsEmptyRound || forceEmpty || isEmptyLiveSkipTransition(prev, next);
  let needsLiveReveal = plan.needsLiveReveal;
  let wantsSpectacle = plan.wantsSpectacle;
  const showTurnForReveal = opts.forceSpectacleTurn ?? plan.showTurn ?? inferLiveShowTurn(prev, next);
  rememberLiveShowPlayedLives(next, prev);
  // Sealed Main poll must not replay Performance splash + Live-storage flips.
  if (typeof isMainOrActivePhase === 'function' && isMainOrActivePhase(next?.phase)
      && showTurnForReveal != null
      && (liveShowPerformancePresentedForTurn(showTurnForReveal) || liveSpectacleDoneForTurn(showTurnForReveal))
      && !G._liveStorageOutcomePending && !G._liveWrDiscardInProgress) {
    TCG_DEBUG.log('live', 'presentLiveRound skip (Main after sealed show)', { showTurn: showTurnForReveal });
    return { reveal: false, spectacle: false, empty: false };
  }
  // Match the gate: if reveal was falsely sealed but opp storage is still face-down, re-arm flips
  // BEFORE the no-plan early return (otherwise sealed turns never recover).
  if (showTurnForReveal != null
      && liveStorageRevealDoneForTurn(showTurnForReveal)
      && shouldResetLiveStorageRevealDone(prev, next, showTurnForReveal, myId)) {
    G._liveStorageRevealDoneTurns?.delete(showTurnForReveal);
    needsLiveReveal = true;
    TCG_DEBUG.warn('live', 'presentLiveRound: reveal-done reset — opponent storage still face-down', {
      showTurn: showTurnForReveal,
    });
  }
  if (!needsLiveReveal && !emptySkip && !liveStorageRevealDoneForTurn(showTurnForReveal)
      && (wantsSpectacle || isLeavingLiveSetPhase(prev, next))) {
    const checkBoard = G._livePostRevealBoard || next;
    if (checkBoard?.players && liveStorageHadFaceDownOppBluff(checkBoard, myId)) {
      needsLiveReveal = true;
      TCG_DEBUG.log('live', 'force reveal (face-down opponent storage before spectacle/performance)');
    }
  }
  if (emptySkip) {
    clearEmptyLiveRoundPerfState();
    needsLiveReveal = shouldRevealLiveStorageForRound(prev, next, true);
    wantsSpectacle = false;
    const scenario = emptyLiveRoundScenario(prev, next);
    if (scenario === 'solo-human') {
      TCG_DEBUG.log('live', 'solo empty round: skip reveal, WR flight only', { scenario, ...TCG_DEBUG.trans(prev, next) });
    } else if (scenario === 'solo-cpu' || scenario === 'both-members') {
      TCG_DEBUG.log('live', 'empty round: reveal opponent/member bluffs before WR', { scenario, ...TCG_DEBUG.trans(prev, next) });
    }
  }
  const allowFinishedSpectacle = next?.status === 'finished' && wantsSpectacle;
  if (isPresentationSuperseded() || (next?.status === 'finished' && !allowFinishedSpectacle)) {
    if (next?.status === 'finished' && typeof playOwedLiveStorageOutcomesBeforeFinish === 'function') {
      await playOwedLiveStorageOutcomesBeforeFinish(G._livePostRevealBoard || prev, next, myId);
    }
    return { reveal: false, spectacle: false, empty: false };
  }
  if (!needsLiveReveal && !wantsSpectacle && !emptySkip) {
    const postLive = isPostLiveSkillPrompt(next)
      || (next.phase === 'live_judge'
          && next.pending_prompt?.type === 'pick_judge_success_live');
    if (postLive && next.pending_prompt) {
      G._liveRoundPostSpectacleReady = true;
      await awaitResolvePostLivePrompts(prev, next, myId, opts);
      ensurePendingPromptSurfaced(G.gameState || next, myId);
    }
    const storageOwed = typeof liveStorageStillNeedsOutcomeExits === 'function'
      && liveStorageStillNeedsOutcomeExits(G._livePostRevealBoard || prev, next);
    if (storageOwed && typeof playOwedLiveStorageOutcomesBeforeFinish === 'function') {
      await playOwedLiveStorageOutcomesBeforeFinish(G._livePostRevealBoard || prev, next, myId);
      return { reveal: false, spectacle: false, empty: false, storageOutcomes: true };
    }
    TCG_DEBUG.log('live', 'presentLiveRound skip (no plan)', plan);
    return { reveal: false, spectacle: false, empty: false };
  }

  const g = TCG_DEBUG.group('live', `presentLiveRound reveal=${needsLiveReveal} spectacle=${wantsSpectacle} empty=${emptySkip}`);
  TCG_DEBUG.log('live', 'plan', { ...plan, needsLiveReveal, wantsSpectacle, emptySkip }, TCG_DEBUG.trans(prev, next));
  // An empty round (reveal flips, "No Lives" banner, Waiting Room flights) holds the old
  // board for several seconds with no card in flight. The stuck-presentation heals read
  // that as a hang and aborted it, so the Live storage cards vanished instead of flying
  // out. Time-boxed so a round that really is stuck still heals.
  const emptyRoundHoldOwned = emptySkip && !wantsSpectacle;
  if (emptyRoundHoldOwned) G._emptyLiveRoundHoldUntil = Date.now() + 20000;
  syncLiveSuccessPresentationDefer(prev, next);
  const spectacleLogBaseline = (prev?.log || []).length;
  if (wantsSpectacle) {
    G._prevLogLen = Math.max(G._prevLogLen || 0, spectacleLogBaseline);
  } else if (!emptySkip) {
    catchUpGameLog(next, prev);
  } else {
    G._prevLogLen = Math.max(G._prevLogLen || 0, spectacleLogBaseline);
  }
  holdLivePolls();
  G._liveRoundPlaybackActive = true;
  G._liveRoundPostSpectacleReady = false;
  let directorOwnedHere = false;
  let dirToken = opts.directorToken || 0;
  if (typeof LiveRoundDirector !== 'undefined') {
    if (!LiveRoundDirector.active) {
      dirToken = LiveRoundDirector.begin('presentLiveRound');
      directorOwnedHere = true;
    } else if (!dirToken) {
      dirToken = LiveRoundDirector.token;
    }
    LiveRoundDirector.bannersReleased = false;
  }
  const presentationRunCancelled = () => !!(
    dirToken
    && typeof LiveRoundDirector !== 'undefined'
    && !LiveRoundDirector.check(dirToken)
  );
  let spectacleRan = false;
  let revealRan = false;
  let emptyWrPlayed = false;
  let spectacleFailedOwed = false;
  const showTurnForSpectacle = opts.forceSpectacleTurn ?? plan.showTurn ?? inferLiveShowTurn(prev, next);
  if (!wantsSpectacle && !emptySkip && (opts.forceSpectacleTurn != null || plan.showTurn != null)) {
    const replayPlan = liveRoundPresentationPlan(prev, next, {
      forceSpectacleTurn: opts.forceSpectacleTurn ?? plan.showTurn,
    });
    wantsSpectacle = replayPlan.wantsSpectacle && !isEmptyLiveSkipTransition(prev, next);
  }
  const spectaclePlaybackPending = !emptySkip && !liveSpectacleDoneForTurn(showTurnForSpectacle)
    && (wantsSpectacle || liveSpectacleOwed(prev, next, showTurnForSpectacle)
        || liveRoundRequiresSpectacle(prev, next, showTurnForSpectacle));
  const runStorageReveal = needsLiveReveal;
  // Empty LIVE skip always defers committing `next` — that state already includes
  // Active/Energy/Draw. Committing early shows the new hand card, then turn-prep
  // reverts and redraws it.
  const deferStorageOutcomes = spectaclePlaybackPending || emptySkip
    || (emptySkip && shouldAnimateEmptyLiveStorageWr(prev, next));
  try {
    await prepareLiveRoundBannerSlot();
    if (presentationRunCancelled()) {
      return { reveal: false, spectacle: false, empty: false, cancelled: true };
    }
    await waitForBlockingOverlaysIdle(next);
    if (presentationRunCancelled()) {
      return { reveal: false, spectacle: false, empty: false, cancelled: true };
    }

    if (runStorageReveal) {
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('reveal');
      if (liveStorageRevealDoneForTurn(showTurnForReveal)) {
        revealRan = true;
        TCG_DEBUG.log('live', 'presentLiveRound: skip reveal (already done for turn)', { showTurn: showTurnForReveal });
      } else {
        revealRan = !!(await playLivePhaseTransition(prev, next, myId, {
          deferFinal: deferStorageOutcomes,
          skipIntroBanner: wantsSpectacle || emptySkip
              || perfSplashAlreadyShown(showTurnForReveal, prev, next),
          directorToken: dirToken,
        }));
        if (!revealRan && liveStorageRevealDoneForTurn(showTurnForReveal)) {
          revealRan = true;
        }
      }
    }
    if (needsLiveReveal && !revealRan && !emptySkip && !liveStorageRevealDoneForTurn(showTurnForReveal)) {
      let revealFrom = buildLiveRevealPlayback(prev, next, myId);
      if (!revealFrom || !liveStorageHasCards(revealFrom)) {
        const synth = synthesizePerfPrevFromNext(prev, next, showTurnForReveal);
        if (synth) revealFrom = buildFaceDownLivePlayback(synth, myId);
      }
      if (revealFrom && liveStorageHasCards(revealFrom)) {
        TCG_DEBUG.warn('live', 'presentLiveRound: retry reveal after playLivePhaseTransition miss');
        revealRan = await runLiveStorageRevealSequence(revealFrom, next, myId, {
          deferWrDiscards: deferStorageOutcomes,
          skipIntroBanner: wantsSpectacle || emptySkip
              || perfSplashAlreadyShown(showTurnForReveal, prev, next),
          directorToken: dirToken,
        });
      }
      if (!revealRan && liveStorageRevealBypassOk(prev, next, showTurnForReveal, myId)) {
        TCG_DEBUG.warn('live', 'presentLiveRound: bypass reveal (batched poll / server already revealed)', {
          showTurn: showTurnForReveal,
        });
        const synthBoard = buildPerfSpectaclePrev(prev, next)
          || synthesizePerfPrevFromNext(prev, next, showTurnForReveal);
        if (synthBoard) {
          G._livePostRevealBoard = deepCloneState(synthBoard);
          G.gameState = synthBoard;
          renderGame(synthBoard, { skipLog: true });
        }
        markLiveStorageRevealDone(showTurnForReveal);
        revealRan = true;
      }
    }

    if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.pause('live_start');
    await awaitLiveStartPromptsIfNeeded(prev, next, myId);
    if (presentationRunCancelled()) {
      return { reveal: revealRan, spectacle: false, empty: false, cancelled: true };
    }
    if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.resume('live_start_done');
    await presentSkippedLiveStartBanners(prev, next, myId);
    if (presentationRunCancelled()) {
      return { reveal: revealRan, spectacle: false, empty: false, cancelled: true };
    }
    // Pick up a newer board if Live Start skills moved the match on while we waited, but
    // never step back: the board on screen here can be the reveal playback (the old seq with
    // storage still full). Taking that as the round's end left nothing to fly to the
    // Waiting Room, so the cards just vanished.
    const settledNext = pickSpectacleStateForPerf(G.gameState || next);
    if ((settledNext?.seq ?? 0) >= (next?.seq ?? 0)) next = settledNext;
    if (!emptySkip) {
      const afterStartPlan = liveRoundPresentationPlan(prev, next, {
        ...opts,
        forceSpectacleTurn: opts.forceSpectacleTurn ?? showTurnForSpectacle,
      });
      const afterTurn = afterStartPlan.showTurn ?? showTurnForSpectacle;
      wantsSpectacle = afterStartPlan.wantsSpectacle
        || (!liveSpectacleDoneForTurn(afterTurn)
            && (liveRoundRequiresSpectacle(prev, next, afterTurn)
                || liveSpectacleOwed(prev, next, afterTurn)
                // After multi-skill Live Start resolves, always play the owed show once
                // performance / Main is reached — never fall through to the no-spectacle path.
                || (liveRoundHadLivesPlayed(prev, next, afterTurn)
                    && !pendingPromptBlocksPerfSpectacle(next)
                    && next.phase !== 'live_start_effects'
                    && (isLivePerformancePhase(next.phase)
                        || next.phase === 'live_judge'
                        || isMainOrActivePhase(next.phase)
                        || liveRoundJudgeReady(next)
                        || logHasLivePerformanceForShowTurn(prev, next, afterTurn, { strict: true })))));
      if (wantsSpectacle) {
        TCG_DEBUG.log('live', 'presentLiveRound: spectacle armed after Live Start wait', {
          showTurn: afterTurn,
          phase: next.phase,
        });
      }
    }

    if (emptySkip) {
      const wrFrom = buildEmptyLiveWrPlayback(prev, next) || prev;
      if (wrFrom && liveStorageHasCards(wrFrom)) {
        G.gameState = wrFrom;
        renderGame(wrFrom, { skipLog: true });
        if (needsLiveReveal && !revealRan) {
          revealRan = await runLiveStorageRevealSequence(wrFrom, next, myId, {
            deferWrDiscards: true,
            skipIntroBanner: true,
            directorToken: dirToken,
          });
        }
      }
      await queueEmptyLiveRoundBanner();
      await waitForBannersIdle();
      const revealBoard = G._livePostRevealBoard || wrFrom;
      if (revealBoard && collectLiveStorageWrDiscards(revealBoard, next).length) {
        emptyWrPlayed = await playLiveStorageWrDiscards(revealBoard, next, myId, {
          initialDelayMs: LIVE_BLUFF_WR_DELAY_MS,
        });
      } else if (wrFrom && liveStorageHasCards(wrFrom)) {
        TCG_DEBUG.warn('live', 'empty round: no WR discards collected', TCG_DEBUG.trans(prev, next));
      }
      G._livePostRevealBoard = null;
      // Reset to post-WR / pre-turn-prep board so a premature final hand cannot linger.
      if (typeof buildPostEmptyLivePreTurnPrepState === 'function') {
        const prePrep = buildPostEmptyLivePreTurnPrepState(prev, next);
        G.gameState = prePrep;
        renderGame(prePrep, { skipLog: true });
      }
      await playEmptySkipTurnPrepSequence(prev, next, opts.newEntries || [], myId);
      G._liveRoundPostSpectacleReady = true;
      markEmptyLiveRoundPresented(prev, next);
    } else if (wantsSpectacle) {
      if (needsLiveReveal && !revealRan) {
        const heldBoard = G._livePostRevealBoard || next;
        // Spectators never need flip playback to unlock the show (faces already public).
        const canSkipFlip = !!G.isSpectator
          || (typeof liveStorageRevealBypassOk === 'function'
            && liveStorageRevealBypassOk(prev, next, showTurnForReveal, myId))
          || !(typeof liveStorageHadFaceDownOppBluff === 'function'
            && (liveStorageHadFaceDownOppBluff(heldBoard, myId)
              || liveStorageHadFaceDownOppBluff(next, myId)));
        if (canSkipFlip) {
          TCG_DEBUG.warn('live', 'presentLiveRound: skip flip — storage already resolved; run spectacle', {
            showTurn: showTurnForReveal,
          });
          markLiveStorageRevealDone(showTurnForReveal);
          revealRan = true;
        }
      }
      if (needsLiveReveal && !revealRan) {
        spectacleFailedOwed = true;
        G._spectacleRecoveryPending = {
          prev, s: next, newEntries: opts.newEntries || [], myId,
        };
        TCG_DEBUG.warn('live', 'presentLiveRound: spectacle blocked — storage reveal did not run', {
          showTurn: showTurnForSpectacle,
        });
      } else {
      G._deferredLiveState = next;
      const spectacleNext = pickSpectacleStateForPerf(next);
      const perfPrev = buildPerfSpectaclePrev(prev, spectacleNext);
      G._perfSpectaclePrevForDraws = perfPrev;
      G._yellPerfDeferredDrawIids = collectYellPerformanceDrawIids(perfPrev, next);
      if (G._yellPerfDeferredDrawIids.size) {
        G._deferredHandDrawIids = new Set(G._yellPerfDeferredDrawIids);
      }
      TCG_DEBUG.log('live', 'runPerformanceSpectacle', {
        perfPrevSeq: perfPrev?.seq,
        doneKey: G._perfSpectacleDoneKey,
        usedRevealBoard: !!G._livePostRevealBoard,
      });
      if (typeof LiveRoundDirector !== 'undefined') {
        LiveRoundDirector.setStep('spectacle');
      }
      // Only bail if presentation was hard-aborted — token bumps alone must not
      // skip an owed spectacle (that left Main stuck until refresh).
      if (typeof isPresentationSuperseded === 'function' && isPresentationSuperseded()) {
        spectacleFailedOwed = true;
        TCG_DEBUG.warn('live', 'presentLiveRound: presentation aborted before spectacle');
      } else {
      spectacleRan = await runPerformanceSpectacle(perfPrev, spectacleNext, myId, {
        forceShowTurn: opts.forceSpectacleTurn ?? plan.showTurn,
        directorToken: dirToken,
      });
      if (spectacleRan) {
        // Prefer post-mid-spectacle state (prompt cleared) over gate-entry `next`.
        holdLiveRoundBoardForPrompts(G.gameState || G._deferredLiveState || next, myId);
        G._liveRoundPostSpectacleReady = true;
      } else if (liveRoundHadLivesPlayed(prev, next, showTurnForSpectacle)) {
        spectacleFailedOwed = true;
        G._spectacleRecoveryPending = {
          prev, s: next, newEntries: opts.newEntries || [], myId,
        };
        TCG_DEBUG.warn('live', 'presentLiveRound: spectacle owed but did not run', { showTurn: showTurnForSpectacle });
      }
      }
      }
    } else if (liveRoundHadLivesPlayed(prev, next, showTurnForSpectacle)
        && !liveSpectacleDoneForTurn(showTurnForSpectacle)
        && next.phase !== 'live_start_effects'
        && !pendingPromptBlocksPerfSpectacle(next)) {
      // Safety net: never seal a Lives round as "presented" without Performance.
      spectacleFailedOwed = true;
      G._spectacleRecoveryPending = {
        prev, s: next, newEntries: opts.newEntries || [], myId,
      };
      TCG_DEBUG.warn('live', 'presentLiveRound: owed spectacle missed — arm recovery', {
        showTurn: showTurnForSpectacle,
        phase: next.phase,
      });
    } else {
      let wrAnimated = false;
      if (!runStorageReveal && shouldAnimateEmptyLiveStorageWr(prev, next)) {
        wrAnimated = await playLiveStorageWrDiscards(prev, next, myId);
      }
      G.gameState = wrAnimated ? G.gameState : next;
      renderGame(G.gameState, { skipLog: true });
      if (liveStorageHasCards(G._livePostRevealBoard || G.gameState)) {
        G._liveStorageOutcomePending = true;
        ensureLivePostRevealBoardSnapshot(G.gameState);
      }
      G._liveRoundPostSpectacleReady = true;
    }

    if (!spectacleFailedOwed) {
    // Empty-skip already ran playEmptySkipTurnPrepSequence. Non-empty Live→Main
    // still needs Energy/Draw flights — bare applyTurnPrepEntriesToState only
    // refreshes Active and then paints the final board with no flights.
    const willPlayTurnPrep = !emptySkip
      && typeof batchHasPostLiveTurnPrep === 'function'
      && batchHasPostLiveTurnPrep(prev, next, opts.newEntries || []);
    if (opts.newEntries?.length && !emptySkip && !willPlayTurnPrep) {
      applyTurnPrepEntriesToState(G.gameState || next, next, opts.newEntries);
    }

    const settledNext = await awaitResolvePostLivePrompts(prev, next, myId, opts);
    if (typeof LiveRoundDirector !== 'undefined') {
      LiveRoundDirector.setStep('post_live');
    }
    const latest = (G.gameState && (G.gameState.seq ?? 0) >= (settledNext?.seq ?? 0))
      ? G.gameState
      : (settledNext || next);

    if (!emptyWrPlayed) {
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('wr_flights');
      const storageBoard = G._livePostRevealBoard || latest;
      let storageRan = false;
      if (G._liveStorageOutcomePending) {
        storageRan = await playDeferredLiveStorageOutcomes(storageBoard, latest, myId);
        if (storageRan) {
          if (spectacleRan && G._yellPerfDeferredDrawIids?.size) {
            await playYellPerfDeferredDraws(G._perfSpectaclePrevForDraws, latest, myId);
          }
          commitLiveRoundAfterOutcomes(latest);
        } else {
          commitLiveRoundAfterOutcomes(latest);
        }
      } else if (await playDeferredLiveStorageOutcomes(storageBoard, latest, myId)) {
        if (spectacleRan && G._yellPerfDeferredDrawIids?.size) {
          await playYellPerfDeferredDraws(G._perfSpectaclePrevForDraws, latest, myId);
        }
        G._livePostRevealBoard = null;
        storageRan = true;
      } else if (spectacleRan && G._yellPerfDeferredDrawIids?.size) {
        await playYellPerfDeferredDraws(G._perfSpectaclePrevForDraws, latest, myId);
      }
      if (G._liveStorageOutcomePending && !storageRan) {
        commitLiveRoundAfterOutcomes(latest);
      }
    } else {
      if (G._liveStorageOutcomePending) commitLiveRoundAfterOutcomes(latest);
      else G._livePostRevealBoard = null;
    }

    if (willPlayTurnPrep && typeof playPostLiveTurnPrepSequence === 'function') {
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('turn_prep');
      await playPostLiveTurnPrepSequence(prev, next, opts.newEntries || [], myId);
    } else if (willPlayTurnPrep && typeof playEmptySkipTurnPrepSequence === 'function') {
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('turn_prep');
      await playEmptySkipTurnPrepSequence(prev, next, opts.newEntries || [], myId);
    }

    syncLogAfterLivePresentation(next, prev);
    if (spectacleRan) {
      surfaceLogAfterSpectacle(next, spectacleLogBaseline);
    } else if (emptySkip) {
      surfaceLogAfterSpectacle(next, spectacleLogBaseline);
    } else {
      catchUpGameLog(next, prev);
    }
    await waitForBannersIdle();
    }
  } finally {
    if (emptyRoundHoldOwned) G._emptyLiveRoundHoldUntil = 0;
    G._liveRoundPlaybackActive = false;
    if (!spectacleFailedOwed) {
      G._liveRoundPostSpectacleReady = false;
      clearLiveRoundTransientCaches();
    }
    // Always release banners ownership so Main cannot stay softlocked after empty/skip.
    if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.active) {
      LiveRoundDirector.releaseBanners();
      // end() is required — leaving active=true makes pollPresentationBlocked() true forever
      // so both clients stop syncing and hang on the pre-empty-round live_set board.
      if (directorOwnedHere) LiveRoundDirector.end('presentLiveRound-finally');
      else if (!G._liveShowRunnerActive && !G._liveSpectacleGateRunning) {
        LiveRoundDirector.end('presentLiveRound-finally-unowned');
      }
    }
    releaseLivePollsAndFlush();
    g.end();
  }

  if (!spectacleFailedOwed) {
    flushPostLiveLogBanners(prev, next, myId, { emptySkip });
    ensureLiveRoundStateCommitted(prev, next, myId);
  } else {
    // Still commit the server board so empty/failed rounds are not stuck until refresh.
    ensureLiveRoundStateCommitted(prev, next, myId);
  }
  if (directorOwnedHere && typeof LiveRoundDirector !== 'undefined') {
    LiveRoundDirector.end('presentLiveRound');
  }
  if (emptySkip) nudgeCpuAfterStatePresentation(G.gameState || next);
  TCG_DEBUG.log('live', 'presentLiveRound done', { reveal: revealRan, spectacle: spectacleRan, empty: emptySkip, spectacleFailedOwed });
  return { reveal: revealRan, spectacle: spectacleRan, empty: emptySkip, spectacleFailedOwed };
}

/** True when the server says our spectator token is gone (idle purge), not that the room is gone. */
function isSpectatorTokenGoneMessage(text) {
  const s = String(text || '');
  return /invalid spectator/i.test(s)
    || /not a spectator/i.test(s)
    || /spectator.*(expired|invalid|unknown)/i.test(s);
}

let _spectatorRejoinPromise = null;

/**
 * The server drops a spectator token after ~2 minutes without a ping/poll. A sleeping laptop, a
 * suspended phone tab or a frozen background tab trips that while the match is still live, and the
 * viewer used to be thrown out of spectating (#334). Take a fresh token for the same room and carry on.
 * Returns true when the session continues; false when the server refuses (match over, room full, …).
 */
function rejoinSpectatorSession() {
  if (_spectatorRejoinPromise) return _spectatorRejoinPromise;
  const roomId = G.roomId;
  if (!G.isSpectator || !roomId) return Promise.resolve(false);
  const now = Date.now();
  G._spectatorRejoinLog = (G._spectatorRejoinLog || []).filter((ts) => now - ts < 60000);
  if (G._spectatorRejoinLog.length >= 3) return Promise.resolve(false); // never loop on a broken server
  G._spectatorRejoinLog.push(now);
  _spectatorRejoinPromise = (async () => {
    try {
      const res = await apiPost('spectate_join', spectateJoinBody(roomId), { silent: true });
      if (!res || !res.spectator_token) return false;
      if (!G.isSpectator || G.roomId !== roomId) return false; // user already left / switched
      G.token = res.spectator_token;
      stopPoll();
      G.syncTicket = null;
      G.syncEnabled = null;
      captureSyncMeta(res);
      saveSpectatorSession();
      startPoll();
      if (typeof TCG_DEBUG !== 'undefined' && TCG_DEBUG.warn) {
        TCG_DEBUG.warn('poll', 'spectator token expired — rejoined room with a fresh token', roomId);
      }
      return true;
    } catch (e) {
      return false;
    } finally {
      _spectatorRejoinPromise = null;
    }
  })();
  return _spectatorRejoinPromise;
}

function endSpectatorSessionAfterError(text) {
  // spectacle.js is a top-level browser script (not an IIFE with `global`).
  const fallback = (typeof t === 'function')
    ? t('spectate.sessionEnded', 'Spectator session ended.')
    : ((typeof window !== 'undefined' && window.LLTCG_I18N && typeof window.LLTCG_I18N.t === 'function')
      ? window.LLTCG_I18N.t('spectate.sessionEnded')
      : 'Spectator session ended.');
  try {
    void leaveSpectatorMode({ toastMsg: text || fallback });
  } catch (e) {
    if (typeof TCG_DEBUG !== 'undefined' && TCG_DEBUG.warn) {
      TCG_DEBUG.warn('poll', 'leaveSpectatorMode failed', e);
    }
  }
}

function handleSpectatorPollError(msg) {
  if (!G.isSpectator) return false;
  const text = String(msg || '');
  // Transient get_state / delay-ring 400s during Live must not eject the viewer.
  // Only end the session when the room or spectator token is actually gone.
  const tokenGone = isSpectatorTokenGoneMessage(text);
  const fatal = /room not found/i.test(text)
    || tokenGone
    || /unauthorized/i.test(text)
    || /forbidden/i.test(text);
  if (!fatal) {
    if (typeof TCG_DEBUG !== 'undefined' && TCG_DEBUG.warn) {
      TCG_DEBUG.warn('poll', 'spectator pull non-fatal — keep watching', text);
    }
    return true;
  }
  if (tokenGone) {
    // Idle purge, not a kick: get a new token for the same room, and only leave if that is refused.
    void rejoinSpectatorSession().then((ok) => {
      if (!ok && G.isSpectator) endSpectatorSessionAfterError(text);
    });
    return true;
  }
  endSpectatorSessionAfterError(text);
  return true;
}

// pullLatestState: client/js/game-sync.js

function enteringPerformanceShow(prev, next) {
  if (!prev || !next || prev.phase === next.phase) return false;
  const from = prev.phase;
  const to = next.phase;
  if (from === 'live_set' && to !== 'live_set' && liveRoundHasLiveCards(prev)) return true;
  if (from === 'live_start_effects' && to !== 'live_start_effects') return true;
  if (isLivePerformancePhase(from) && to === 'live_judge') return true;
  if (collectLiveRevealFlips(prev, next).size > 0) return true;
  return false;
}

function rememberPerfSpectacleBaseline(prev, next) {
  if (isSlideshowTutorial() || !prev || !next) return;
  if (isEnteringLiveSetPhase(prev, next)) {
    // New Live round — drop prior outcome ownership so exits can animate again.
    G._liveStorageOutcomesPlayedKey = null;
    G._liveStorageOutcomesPlayedBluffKey = null;
    G._liveStorageOutcomesPlayedLiveKey = null;
    G._spectatorHiddenRevealBeats = null;
    G._liveShowPlayedIids = null;
    G._liveShowPerfPresentedRounds = null;
    G._liveShowOutcomesPresentedRounds = null;
    if (typeof resetMovementLedger === 'function') resetMovementLedger();
  }
  if (isLeavingLiveSetPhase(prev, next)) {
    if (isEmptyLiveSkipTransition(prev, next) || isMemberOnlyLiveStorageRound(prev, next)) {
      G._deferPerfSpectaclePrev = null;
      return;
    }
    G._deferPerfSpectaclePrev = augmentPerfSpectaclePrev(prev, next);
  } else if (prev.phase === 'live_start_effects' && next.phase !== 'live_start_effects'
      && roundHasLivePerformanceSignals(prev, next) && !G._deferPerfSpectaclePrev) {
    G._deferPerfSpectaclePrev = augmentPerfSpectaclePrev(prev, next);
  }
}

function resolvePerfSpectacleBaseline(prev, next) {
  const revealBoard = G._livePostRevealBoard;
  if (revealBoard && (liveStorageHasCards(revealBoard) || liveRoundHasLiveCards(revealBoard))) {
    return revealBoard;
  }
  const playback = G.gameState;
  if (playback && playback !== next
      && (liveStorageHasCards(playback) || liveRoundHasLiveCards(playback))) {
    return playback;
  }
  return prev;
}

function buildPerfSpectaclePrev(prev, next) {
  const baseline = resolvePerfSpectacleBaseline(prev, next);
  let base = G._deferPerfSpectaclePrev;
  if (base) {
    return augmentPerfSpectaclePrev(base, next || baseline);
  }
  if (baseline && (liveStorageHasCards(baseline) || liveRoundHasLiveCards(baseline))) {
    return augmentPerfSpectaclePrev(baseline, next || baseline);
  }
  const showTurn = inferLiveShowTurn(baseline, next);
  const synth = synthesizePerfPrevFromNext(baseline, next, showTurn);
  if (synth) return augmentPerfSpectaclePrev(synth, next || baseline);
  return baseline && next ? augmentPerfSpectaclePrev(baseline, next) : baseline;
}

/** True when server state is far enough along to play Yell / blade / success spectacle. */
function performanceSpectacleReady(prev, next) {
  const ph = next?.phase;
  if (ph === 'live_judge') return true;
  if (isLivePerformancePhase(ph) && liveRoundJudgeReady(next)) return true;
  if (ph === 'live_success_effects') return liveRoundJudgeReady(next);
  if (newLogHasLivePerformance(prev, next) && liveRoundJudgeReady(next)) return true;
  if (isLeavingLiveSetPhase(prev, next) && liveRoundHasLiveCardsForRound(prev)
      && (liveRoundJudgeReady(next) || isLivePerformancePhase(ph) || newLogHasLivePerformance(prev, next))) {
    return true;
  }
  const prevPh = prev?.phase;
  const leavingLivePipeline = (isLiveSetPhase(prevPh) || prevPh === 'live_start_effects')
    && !isLiveSetPhase(ph) && ph !== 'live_start_effects';
  if (isLiveSetPhase(prevPh) && !isLiveSetPhase(ph)) {
    if (roundHasLivePerformanceSignals(prev, next)) {
      return true;
    }
  }
  if (prevPh === 'live_start_effects' && ph !== 'live_start_effects' && !next.pending_prompt) {
    if (currentRoundHasLivePerformance(prev, next)
        || enteringPerformanceShow(prev, next)) {
      return true;
    }
  }
  if (leavingLivePipeline) {
    if (currentRoundHasLivePerformance(prev, next)) {
      return true;
    }
  }
  // Main-phase recovery only when THIS poll brought new performance evidence.
  if (isMainOrActivePhase(ph)) {
    const slice = newLogEntries(prev, next);
    if (!newLogHasLivePerformance(prev, next) && !logSliceHasLivePipelineSignals(slice)) {
      return false;
    }
    const undone = scanUndoneLiveSpectacleTurn(next, prev);
    if (undone != null && !liveSpectacleDoneForTurn(undone)
        && liveSpectacleOwed(prev, next, undone)
        && (resolvedPerfSignalsForTransition(prev, next)
            || logHasLivePerformanceForShowTurn(prev, next, undone, { strict: true }))) {
      return true;
    }
  }
  return false;
}

/** Main gate: should this poll update run the full Performance show animation? */
function shouldTriggerPerfSpectacle(prev, next) {
  if (!prev || !next || G._perfSpectacleActive || isSlideshowTutorial()) {
    return false;
  }
  if (settledMainBlocksLiveSpectacle(prev, next)) {
    return false;
  }
  if (spectacleDoneForTransition(prev, next)) {
    TCG_DEBUG.log('live', 'spectacle skip: already played this round', { showTurn: primaryLiveShowTurn(prev, next) });
    return false;
  }
  const showTurn = primaryLiveShowTurn(prev, next);
  if (showTurn != null && liveShowPerformancePresentedForTurn(showTurn)
      && !liveRoundResultsPresentationOwed(prev, next)) {
    TCG_DEBUG.log('live', 'spectacle skip: performance already presented', { showTurn });
    return false;
  }
  if (isEmptyLiveSkipTransition(prev, next) || !liveRoundHadLivesPlayed(prev, next, showTurn)) {
    TCG_DEBUG.log('live', 'spectacle skip: member-only / no Lives round');
    return false;
  }
  if (!isSpectacleEligibleGameplay(next, prev)) {
    TCG_DEBUG.log('live', 'spectacle skip: not eligible', { status: next?.status, phase: next?.phase });
    return false;
  }
  const ph = next.phase;
  if (isLiveSetPhase(ph) && !isLeavingLiveSetPhase(prev, next)) {
    return false;
  }
  // Leaving live_set with Live cards — only once performance is actually owed / logged.
  if (isLeavingLiveSetPhase(prev, next) && liveRoundHasLiveCardsForRound(prev)
      && showTurn != null && !liveSpectacleDoneForTurn(showTurn)) {
    if (next.phase === 'live_start_effects'
        || (pendingPromptBlocksPerfSpectacle(next)
            && !logHasLivePerformanceForShowTurn(prev, next, showTurn, { strict: true })
            && !newLogHasLivePerformance(prev, next))) {
      TCG_DEBUG.log('live', 'spectacle defer (leaving live_set): live_start_effects or prompt', { phase: ph });
      return false;
    }
    const ready = liveRoundJudgeReady(next)
      || isLivePerformancePhase(ph)
      || ph === 'live_judge'
      || newLogHasLivePerformance(prev, next)
      || logHasLivePerformanceForShowTurn(prev, next, showTurn, { strict: true });
    if (!ready || pendingPromptBlocksPerfSpectacle(next)) {
      TCG_DEBUG.log('live', 'spectacle defer (leaving live_set): not ready', { showTurn, phase: ph });
      return false;
    }
    TCG_DEBUG.log('live', 'spectacle trigger (leaving live_set)', { showTurn, phase: ph });
    return true;
  }
  // After multi-skill Live Start resolves, leave live_start_effects into the show.
  if (prev?.phase === 'live_start_effects' && ph !== 'live_start_effects'
      && showTurn != null && !liveSpectacleDoneForTurn(showTurn)
      && !pendingPromptBlocksPerfSpectacle(next)) {
    const deferredHasLives = !!(G._deferPerfSpectaclePrev
      && liveRoundHasLiveCardsForRound(G._deferPerfSpectaclePrev));
    if (liveRoundHadLivesPlayed(prev, next, showTurn)
        || deferredHasLives
        || liveRoundBoardHasLiveCards(prev)
        || logHasLivePerformanceForShowTurn(prev, next, showTurn, { strict: true })
        || isLivePerformancePhase(ph)
        || ph === 'live_judge'
        || liveRoundJudgeReady(next)) {
      TCG_DEBUG.log('live', 'spectacle trigger (leaving live_start_effects)', { showTurn, phase: ph });
      return true;
    }
  }
  // CPU/PvP can resolve the whole live pipeline in one poll (log has perf, phase already main_*).
  if (newLogHasLivePerformance(prev, next) && perfRoundHasShow(prev, next)) {
    if (liveRoundJudgeReady(next) && !pendingPromptBlocksPerfSpectacle(next)) {
      return true;
    }
  }
  // Live Success / judge pick prompts run after the performance spectacle replays.
  if (pendingPromptBlocksPerfSpectacle(next)) {
    TCG_DEBUG.log('live', 'spectacle skip: pending prompt', next.pending_prompt?.type);
    return false;
  }
  if (liveRoundRequiresSpectacle(prev, next, showTurn)) {
    TCG_DEBUG.log('live', 'spectacle trigger (live cards)', { showTurn, phase: ph });
    return true;
  }
  if (!performanceSpectacleReady(prev, next)) {
    TCG_DEBUG.log('live', 'spectacle skip: performance not ready yet', { phase: ph });
    return false;
  }
  if (!perfRoundHasShow(prev, next)) { TCG_DEBUG.log('live', 'spectacle skip: no show in round'); return false; }
  if (next.phase === 'live_start_effects') { TCG_DEBUG.log('live', 'spectacle skip: live_start_effects'); return false; }
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  const doneKey = perfSpectacleTurnKey(perfPrev, next);
  TCG_DEBUG.log('live', 'spectacle trigger', { doneKey, phase: next.phase });
  return true;
}

// Pending state queue + live poll hold: client/js/state-apply.js

function commitDeferredLiveState(fallback) {
  const s = G._deferredLiveState || fallback;
  G._deferredLiveState = null;
  if (!s) return;
  G.gameState = s;
  G._deferPerfSpectaclePrev = null;
  const skipPrompt = shouldDeferPromptForLivePresentation(s, G.playerId);
  renderGame(s, { skipLog: true, skipPrompt });
}

/** After empty-round skip, commit server phase so UI does not stay on optimistic live_set. */
function ensureLiveRoundStateCommitted(prev, next, myId) {
  if (!next || isPresentationSuperseded()) return;
  const cur = G.gameState;
  if (!cur) {
    G.gameState = next;
    renderGame(next, { skipLog: true });
    return;
  }
  const staleLiveSet = isLiveSetPhase(cur.phase) && !isLiveSetPhase(next.phase);
  const behindSeq = (cur.seq ?? 0) < (next.seq ?? 0);
  const turnDesync = cur.active_player !== next.active_player || cur.phase !== next.phase;
  if (!staleLiveSet && !behindSeq && !turnDesync) return;
  G.gameState = next;
  const moves = prev ? diffCardMoves(prev, next) : [];
  renderGame(next, {
    skipLog: true,
    skipHand: handLayoutDeferForPlayer(moves, myId),
    skipOppHand: shouldDeferOpponentHandLayout(moves, next, myId),
  });
}

function tryFlushSpectacleRecovery() {
  const pending = G._spectacleRecoveryPending;
  if (!pending || G.animating || G._perfSpectacleActive || G._liveSpectacleGateRunning) return;
  if (!shouldRecoverMissedLiveSpectacle(pending.prev, pending.s)) {
    G._spectacleRecoveryPending = null;
    G._spectacleRecoveryAttempts = 0;
    return;
  }
  const now = performance.now();
  const flushKey = `${pending.s?.seq ?? 0}:${detectPendingLiveSpectacleTurn(pending.prev, pending.s) ?? ''}`;
  if (G._spectacleRecoveryFlushKey === flushKey && now - (G._spectacleRecoveryFlushAt ?? 0) < 800) return;
  if (G._spectacleRecoveryFlushKey === flushKey) {
    G._spectacleRecoveryAttempts = (G._spectacleRecoveryAttempts || 0) + 1;
  } else {
    G._spectacleRecoveryAttempts = 1;
  }
  // Same owed spectacle thrashing recovery → releaseLivePolls → poll=0 storm.
  if ((G._spectacleRecoveryAttempts || 0) > 6) {
    TCG_DEBUG.warn('live', 'spectacle recovery gave up', { flushKey, attempts: G._spectacleRecoveryAttempts });
    const giveUpTurn = detectPendingLiveSpectacleTurn(pending.prev, pending.s)
      ?? inferLiveShowTurn(pending.prev, pending.s);
    if (giveUpTurn != null) {
      // Seal so Main→Main cannot keep re-arming ghost Performance playback.
      markLiveStorageRevealDone(giveUpTurn);
      savePerfSpectacleDoneKey(
        buildPerfSpectaclePrev(pending.prev, pending.s) || pending.prev,
        pending.s,
        giveUpTurn
      );
    }
    G._spectacleRecoveryPending = null;
    G._spectacleRecoveryAttempts = 0;
    G._deferPerfSpectaclePrev = null;
    clearLiveRoundTransientCaches();
    sweepStaleLiveStorageFlipDom(pending.s || G.gameState, G.playerId);
    return;
  }
  G._spectacleRecoveryFlushKey = flushKey;
  G._spectacleRecoveryFlushAt = now;
  G._spectacleRecoveryPending = null;
  void runLiveSpectacleGate(pending.prev, pending.s, pending.newEntries, pending.myId);
}

function perfSpectacleHasContent(prev, next) {
  if (!liveRoundHadLivesPlayed(prev, next)) return false;
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  if (!perfPrev || !next) return false;
  if (liveRoundRequiresSpectacle(prev, next)) return true;
  if (perfRoundHasShow(perfPrev, next)) return true;
  for (const pid of ['p1', 'p2']) {
    if (perfLiveAttempts(perfPrev, next, pid).length) return true;
  }
  return false;
}

async function runPerformanceSpectacle(perfPrev, next, myId, opts = {}) {
  if (isLiveSetPlacementOnly(perfPrev, next) || liveSetPlacementInProgress(next)) {
    TCG_DEBUG.log('live', 'spectacle skip: live_set placement open');
    return false;
  }
  const showTurn = opts.forceShowTurn ?? inferLiveShowTurn(perfPrev, next);
  // Full seal only after judge actually played — Performance flies alone still owe verdict (#398).
  if (!tutorialLiveSpectacleNeedsHold()
      && liveSpectacleDoneForTurn(showTurn)
      && liveShowJudgePresentedForTurn(showTurn)) {
    TCG_DEBUG.log('live', 'spectacle skip: already presented this turn', { showTurn });
    G._liveRoundPostSpectacleReady = true;
    G._postSpectacleSplashPause = true;
    return true;
  }
  const resumeResultsOnly = !tutorialLiveSpectacleNeedsHold()
    && liveShowPerformancePresentedForTurn(showTurn)
    && !liveShowJudgePresentedForTurn(showTurn)
    && liveRoundHadLivesPlayed(perfPrev, next, showTurn);
  // Mid-range / reduced-motion still runs the show — only shorten timings inside
  // the spectacle. Skipping here left Android spectators on "Live Start" with no Performance.
  if (tcgSpectacleReduced() && !opts.forceFullSpectacle) {
    TCG_DEBUG.log('live', 'spectacle: reduced / low-end pace (full show still runs)');
  }
  const spectacleNext = pickSpectacleStateForPerf(next);
  // Defense-in-depth: never open the spectacle while pre-performance Live Start
  // effects are still resolving this round (owner must clear their prompt first).
  if (spectacleNext?.phase === 'live_start_effects' && !currentRoundLogHasPerformance(spectacleNext)) {
    TCG_DEBUG.log('live', 'spectacle skip: live_start_effects still resolving');
    return false;
  }
  if (!perfSpectacleHasContent(perfPrev, next) && !resumeResultsOnly) {
    TCG_DEBUG.log('live', 'spectacle skip: no content');
    return false;
  }
  TCG_DEBUG.log('live', resumeResultsOnly ? 'spectacle resume results' : 'spectacle start',
    TCG_DEBUG.trans(perfPrev, next));
  if (!resumeResultsOnly) {
    perfCloseSpectacle();
    G._perfYellShownIids = { p1: new Set(), p2: new Set() };
  }
  G._skipJudgeOverlay = true;
  let ran = false;
  try {
    if (resumeResultsOnly) {
      // Yell climbs already played — paint to outcomes instantly, animate verdict only
      // (avoids #399 repeat Yell / heart animations on recovery).
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('spectacle');
      await perfSeekPhase(perfPrev, next, myId, 'outcomes', { forward: true, animate: false });
      await perfSeekPhase(perfPrev, next, myId, 'judge', { forward: true, animate: true });
      await perfSleep(500);
      ran = G._perfSpectaclePhase === 'judge' || !!G._perfSpectacleActive;
    } else {
      await ensurePerformancePhaseSplash(inferLiveShowTurn(perfPrev, next), perfPrev, next);
      if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('spectacle');
      await perfSeekPhase(perfPrev, next, myId, 'judge', { forward: true, animate: true });
      await perfSleep(500);
      ran = G._perfSpectaclePhase === 'judge';
    }
  } finally {
    const holdTut = typeof tutorialLiveSpectacleNeedsHold === 'function'
      && tutorialLiveSpectacleNeedsHold()
      && G._perfSpectaclePhase
      && G._perfSpectaclePhase !== 'closed'
      && perfPhaseIdx(G._perfSpectaclePhase) < perfPhaseIdx('judge');
    if (!holdTut) perfCloseSpectacle();
    G._skipJudgeOverlay = false;
    if (ran) {
      markLiveShowPerformancePresented(showTurn);
      markLiveShowJudgePresented(showTurn);
      markLiveShowOutcomesPresented(showTurn);
      savePerfSpectacleDoneKey(perfPrev, next, opts.forceShowTurn ?? null);
      G._postSpectacleSplashPause = true;
      G._perfYellRevealCache = null;
      G._deferPerfSpectaclePrev = null;
    }
    TCG_DEBUG.log('live', 'spectacle end', { ran, doneKey: G._perfSpectacleDoneKey, resumeResultsOnly });
  }
  return ran;
}

const BLOCKING_OVERLAY_IDS = [
  'overlay-prompt', 'overlay-mull', 'overlay-coin', 'overlay-pick',
  'overlay-hand-pick', 'overlay-heart', 'overlay-live', 'overlay-surveil',
  'modal-card', 'overlay-zone',
];

function isMyBlockingPromptOpen(s) {
  const pr = s?.pending_prompt;
  if (!pr || pr.responder !== G.playerId) return false;
  if (pr.type === 'surveil_arrange') return el('overlay-surveil')?.classList.contains('open');
  return isBlockingOverlayOpen();
}

function shouldHideOpponentLiveStorageFaces(s) {
  if (!s?.players) return false;
  // Reveal playback owns opponent face visibility — do not suppress during flip sequence.
  if (G._liveRevealFlips?.size) return false;
  if (isLiveSetPhase(s.phase) && liveSetPlacementInProgress(s)) return true;
  if (G._liveRoundPlaybackActive && !G._livePostRevealBoard && !G._liveStorageOutcomePending) return true;
  return false;
}

/**
 * Close skill/pick overlays and clear submit latches before a force-apply or stuck
 * release so an old picker cannot stay open while a newer seq paints (double prompt).
 */
function dismissLocalPromptChrome(reason) {
  if (typeof el === 'function') {
    if (el('overlay-prompt')?.classList.contains('open')) {
      if (typeof closeM === 'function') closeM('overlay-prompt');
      else el('overlay-prompt').classList.remove('open');
    }
  }
  if (typeof closeM === 'function') {
    closeM('overlay-hand-pick');
    closeM('overlay-pick');
    closeM('overlay-heart');
    closeM('overlay-surveil');
  }
  if (typeof clearPickerCardHover === 'function') clearPickerCardHover();
  G._promptSubmitKey = null;
  G._resolvePromptSentKey = null;
  // Keep _lastResolvedPromptKey — clearing it reopened the same skill after force-apply.
  G._lastSurfacedPromptKey = null;
  if (typeof clearDeferredPromptState === 'function') {
    clearDeferredPromptState({ skipBannerRefresh: true });
  }
  if (reason && typeof TCG_DEBUG !== 'undefined') {
    TCG_DEBUG.log('prompt', 'dismissLocalPromptChrome', reason);
  }
}

/** Deferred softlock snapshots must not resurrect after live board cleared the prompt. */
function maySurfaceDeferredPromptState(def, live) {
  if (!def?.pending_prompt) return false;
  const liveSeq = live?.seq ?? 0;
  const defSeq = def.seq ?? 0;
  if (defSeq < liveSeq) return false;
  const livePr = live?.pending_prompt;
  if (!livePr) {
    // Live already advanced past this prompt — never reopen from deferred.
    return false;
  }
  if (typeof promptIdentityKey === 'function') {
    return promptIdentityKey(def) === promptIdentityKey(live);
  }
  return livePr.type === def.pending_prompt.type
    && (livePr.responder || '') === (def.pending_prompt.responder || '')
    && (livePr.step || '') === (def.pending_prompt.step || '');
}

function shouldHoldStateForLocalPrompt(incoming) {
  if (G.isSpectator) return false;
  const cur = G.gameState;
  if (!cur || !isMyBlockingPromptOpen(cur)) return false;
  if (!incoming || incoming.seq <= (cur.seq ?? 0)) return false;
  const pr = cur.pending_prompt;
  if (!pr) return false;
  const inPr = incoming.pending_prompt;
  if (inPr?.type === 'pick_looked_deck_hand' && pr.responder === inPr.responder) {
    closeM('overlay-hand-pick');
    G._promptSubmitKey = null;
    return false;
  }
  if (inPr?.type === 'pay_energy_reveal_live_wr_superset'
      && (inPr.step === 'pick_wr_live' || pr.type === 'pay_energy_reveal_live_wr_superset')) {
    closeM('overlay-hand-pick');
    closeM('overlay-pick');
    G._promptSubmitKey = null;
    return false;
  }
  // Ginko PB1 / similar: yes+discard → pick_wr_live must apply immediately and drop
  // the discard hand-pick + submit latch, or the WR Live picker never opens.
  if (inPr && pr && inPr.type === pr.type
      && (inPr.step === 'pick_wr_live' || inPr.step === 'pick_wr_member' || inPr.step === 'pick_wr')
      && (pr.step || '') !== (inPr.step || '')) {
    closeM('overlay-hand-pick');
    closeM('overlay-pick');
    G._promptSubmitKey = null;
    G._resolvePromptSentKey = null;
    G._lastResolvedPromptKey = null;
    return false;
  }
  // Server cleared or replaced our prompt (e.g. phase timer auto-resolve) — apply immediately.
  if (!inPr || inPr.responder !== pr.responder) {
    closeM('overlay-surveil');
    closeM('overlay-hand-pick');
    closeM('overlay-pick');
    closeM('overlay-heart');
    el('overlay-prompt')?.classList.remove('open');
    return false;
  }
  const inSrc = inPr.source_id || inPr.card_instance_id || inPr.source_instance_id || '';
  const curSrc = pr.source_id || pr.card_instance_id || pr.source_instance_id || '';
  const chainedLiveStart = isLiveStartPromptResolutionActive(cur)
    || isLiveStartPromptResolutionActive(incoming)
    || cur.phase === 'live_success_effects'
    || incoming.phase === 'live_success_effects';
  // Multi-skill Live Start / Live Success: never hold the next skill behind the
  // previous overlay (esp. surveil staying open while submitting) — that softlocks
  // until refresh (BE3FA0).
  if (chainedLiveStart && (
    inPr.type !== pr.type
    || inSrc !== curSrc
    || (inPr.step || '') !== (pr.step || '')
    || (inPr.ability_index ?? '') !== (pr.ability_index ?? '')
  )) {
    closeM('overlay-surveil');
    closeM('overlay-hand-pick');
    closeM('overlay-pick');
    closeM('overlay-heart');
    el('overlay-prompt')?.classList.remove('open');
    G._promptSubmitKey = null;
    G._resolvePromptSentKey = null;
    G._lastResolvedPromptKey = null;
    G._lastSurfacedPromptKey = null;
    return false;
  }
  if (inPr.type !== pr.type) return true;
  if (inSrc !== curSrc) return true;
  if ((inPr.ability_index ?? '') !== (pr.ability_index ?? '')) return true;
  if (incoming.phase !== cur.phase) return true;
  if (incoming.active_player !== cur.active_player) return true;
  return false;
}

function isBlockingOverlayOpen() {
  return BLOCKING_OVERLAY_IDS.some(id => el(id)?.classList.contains('open'));
}

function hasBlockingGamePrompt(s) {
  return !!s?.pending_prompt;
}

function waitForBlockingOverlaysIdle(state) {
  if (!isBlockingOverlayOpen()) return Promise.resolve();
  return new Promise(resolve => {
    const started = performance.now();
    const tick = () => {
      if (!isBlockingOverlayOpen()) {
        resolve();
        return;
      }
      if (performance.now() - started > 120000) {
        resolve();
        return;
      }
      requestAnimationFrame(tick);
    };
    tick();
  });
}

function ensurePendingPromptSurfaced(s, myId) {
  if (!s) return;
  // Match already over — never reopen Success-Live / skill pickers over the win UI.
  if (s.status === 'finished' || G.gameState?.status === 'finished') {
    if (el('overlay-pick')?.classList.contains('open')) closeM('overlay-pick');
    if (el('overlay-prompt')?.classList.contains('open')) closeM('overlay-prompt');
    if (el('overlay-hand-pick')?.classList.contains('open')) {
      closeM('overlay-hand-pick');
      clearPickerCardHover();
    }
    clearDeferredPromptState({ skipBannerRefresh: true });
    return;
  }
  // Never re-apply an older snapshot after live-start / spectacle advanced the board.
  // (Re-surfacing gate-entry state was showing Natsumi / Kurage / Live Start prompts after Performance.)
  const live = G.gameState;
  const liveSeq = live?.seq ?? 0;
  const snapSeq = s.seq ?? 0;
  if (live && liveSeq > snapSeq) {
    s = live;
  } else if (live && liveSeq === snapSeq) {
    // Equal seq: prefer the copy that already cleared the prompt (mid-spectacle resolve).
    if (s.pending_prompt && !live.pending_prompt) {
      s = live;
    } else if (!s.pending_prompt && live.pending_prompt) {
      s = live;
    }
  }
  const pr = s?.pending_prompt;
  if (!pr || pr.responder !== myId) {
    if (!pr) {
      if (el('overlay-prompt')?.classList.contains('open')) closeM('overlay-prompt');
      if (G.animating && el('overlay-hand-pick')?.classList.contains('open')) {
        closeM('overlay-hand-pick');
        clearPickerCardHover();
      }
      clearDeferredPromptState({ skipBannerRefresh: true });
    }
    return;
  }
  // Live board already moved past this prompt (resolved / timed out / advanced phase).
  if (live && (live.seq ?? 0) >= snapSeq && !live.pending_prompt) {
    clearDeferredPromptState({ skipBannerRefresh: true });
    if (el('overlay-prompt')?.classList.contains('open')) closeM('overlay-prompt');
    if (el('overlay-hand-pick')?.classList.contains('open')) {
      closeM('overlay-hand-pick');
      clearPickerCardHover();
    }
    return;
  }
  // Do not resurrect mid-yell Kurage / retry prompts after the Performance segment finished.
  if (isMidSpectacleYellRetryPrompt(s) && !G._perfSpectacleActive
      && (G._liveRoundPostSpectacleReady || currentRoundLogHasPerformance(live || s))) {
    return;
  }
  // Live Start family must not reopen once this round has already performed —
  // except while the server is still in Live Start for another performer
  // (1st Yell can log "performed Live!" before 2nd Live Start prompts).
  if ((s.phase === 'live_start_effects' || pr.type === 'optional_live_start'
      || (typeof pr.type === 'string' && pr.type.startsWith('live_start_')))
      && currentRoundLogHasPerformance(live || s)
      && !G._perfSpectacleActive && !G._liveRoundPlaybackActive
      && !isLiveStartPromptResolutionActive(s)
      && !isLiveStartPromptResolutionActive(live)) {
    return;
  }
  if (typeof isPromptSubmitting === 'function' && isPromptSubmitting(s)) return;
  const surfKey = typeof promptIdentityKey === 'function'
    ? promptIdentityKey(s)
    : `${s.seq}:${pr.type}:${pr.step || ''}:${pr.card_instance_id || pr.source_instance_id || pr.source_id || ''}:${pr.ability_index ?? ''}`;
  if (G._lastSurfacedPromptKey === surfKey && (
    el('overlay-prompt')?.classList.contains('open')
    || el('overlay-hand-pick')?.classList.contains('open')
    || el('overlay-pick')?.classList.contains('open')
  )) return;
  // Same identity already answered this turn — do not reopen after overlay close.
  // Compare logical (turn+type+step+…) so a seq bump after resolve cannot reopen.
  // Mid-step WR picks change step and get a new logical key.
  const logicalKey = typeof promptLogicalKey === 'function' ? promptLogicalKey(s) : null;
  if (logicalKey && G._lastResolvedPromptKey === logicalKey) {
    return;
  }
  if (G._lastResolvedPromptKey === surfKey) {
    return;
  }
  G._lastSurfacedPromptKey = surfKey;
  if (isLiveSuccessDiscardPrompt(s)) clearLiveSuccessHandDeferral(s);
  if (pr.type === 'pick_judge_success_live') {
    rememberLiveShowPlayedLives(s, G.gameState);
  }
  // Never downgrade G.gameState to an older seq.
  if ((G.gameState?.seq ?? 0) > snapSeq) {
    renderPrompt(G.gameState, myId);
    updateOpponentSkillWaitBanner(G.gameState, myId);
    updatePhaseActionButton(G.gameState, myId);
    return;
  }
  if (G.gameState?.seq !== s.seq || G.gameState?.pending_prompt?.type !== pr.type) {
    G.gameState = s;
    renderGame(s, { skipLog: true });
  }
  renderPrompt(G.gameState, myId);
  updateOpponentSkillWaitBanner(G.gameState, myId);
  updatePhaseActionButton(G.gameState, myId);
}

const PERF_PHASES = ['intro', 'hearts_check', 'hearts_grey', 'live_start', 'yell_mine', 'yell_opp', 'outcomes_mine', 'outcomes', 'judge'];
function perfPhaseIdx(p) {
  if (!p || p === 'closed') return -1;
  const i = PERF_PHASES.indexOf(p);
  return i >= 0 ? i : -1;
}
function perfIsIntroFamily(p) {
  const i = perfPhaseIdx(p);
  if (G.isTutorial && p === 'live_start') return true;
  return i >= perfPhaseIdx('intro') && i < perfPhaseIdx('yell_mine') && p !== 'live_start';
}

function perfTutorialKeepsSpectacle(phase) {
  return G.isTutorial && phase === 'live_start';
}

/** Yell-only pacing: 1 below 6 blades; scales down with blade count and accelerates per card. */
function perfYellPaceScale(totalBlade, stepIndex = 0, stepCount = 1) {
  if (totalBlade < 6) return 1;
  const heavy = Math.min(1, (totalBlade - 5) / 5);
  const minScale = 0.24;
  const startScale = 0.82 - heavy * 0.38;
  const progress = stepCount > 1 ? stepIndex / (stepCount - 1) : 0;
  const accelDrop = 0.12 + heavy * 0.4;
  return Math.max(minScale, startScale * (1 - progress * accelDrop));
}

function perfSleepYell(ms, pace = 1) {
  return perfSleep(Math.max(8, Math.round(ms * pace)));
}

function perfSleep(ms) {
  return new Promise(resolve => {
    const start = performance.now();
    const tick = () => {
      if (G._perfSpectacleAborted) return resolve();
      if (performance.now() - start >= ms) return resolve();
      setTimeout(tick, Math.min(40, ms));
    };
    setTimeout(tick, Math.min(40, ms));
  });
}

async function perfFlashSplash(text, ms, variant) {
  const splash = el('perf-splash');
  const txt = el('perf-splash-txt');
  if (!splash || !txt) return;
  const coupleBanner = variant === 'live-start' && el('center-banner')?.classList.contains('show');
  if (coupleBanner) cancelCenterBannerAutoDismiss();
  setSplashTitle(txt, text);
  splash.classList.toggle('live-start', variant === 'live-start');
  splash.classList.add('show');
  if (variant === 'live-start') sfxPlaySplash('splash_live_start');
  await perfSleep(ms);
  splash.classList.remove('show', 'live-start');
  if (coupleBanner) dismissCenterBannerIfShowing();
  await perfSleep(SPLASH_FADE_MS);
  if (txt.textContent === text) setSplashTitle(txt, '');
}

function drainTutorialNavQueue() {
  const queued = G.tutorialQueuedDir;
  G.tutorialQueuedDir = 0;
  if (queued) tutorialNav(queued);
}

function perfCardEl(card, kind, opts = {}) {
  const c = enrichCard(card);
  const liveSlot = kind === 'live' || isLiveCard(c) || c.card_type === 'ライブ';
  const d = document.createElement('div');
  d.className = 'perf-card ' + (liveSlot ? 'live' : 'member');
  if (c.instance_id) d.dataset.iid = c.instance_id;
  if (liveSlot && !isLiveCard(c)) appendLiveStorageMemberFace(d, c);
  else appendCardFace(d, c, { sideways: false });
  if (!liveSlot) {
    const inWait = typeof memberInWait === 'function' ? memberInWait(c) : !!c.in_wait;
    if (inWait) {
      d.classList.add('member-in-wait');
      const wd = document.createElement('div');
      wd.className = 'wdim';
      wd.textContent = 'Wait';
      d.appendChild(wd);
    }
    const printedBlade = (typeof clientMemberPrintedBlade === 'function')
      ? clientMemberPrintedBlade(c, opts.state, opts.pid)
      : (Number(c.printed_blade_override != null ? c.printed_blade_override : c.blade) || 0);
    const bladeBonus = (typeof memberModifierBladeBonus === 'function' && opts.state && opts.pid)
      ? memberModifierBladeBonus(c, opts.state, opts.pid, opts.slot || '')
      : Number(c.live_blade_bonus || 0);
    // Wait members do not contribute blade — show 0 so the spectacle matches the board.
    if (inWait || printedBlade || bladeBonus) {
      const badge = document.createElement('div');
      badge.className = 'perf-member-blade' + (inWait ? ' perf-member-blade-wait' : '');
      badge.appendChild(mkGameIcon('icon_blade.png', 'bicon sm', 'Blade'));
      const num = document.createElement('span');
      num.className = 'perf-member-blade-num';
      num.textContent = String(inWait ? 0 : printedBlade);
      badge.appendChild(num);
      if (!inWait && bladeBonus) {
        const delta = document.createElement('span');
        delta.className = 'perf-member-blade-delta';
        delta.textContent = bladeBonus > 0 ? '+' + bladeBonus : String(bladeBonus);
        badge.appendChild(delta);
      }
      d.appendChild(badge);
    }
    const heartBonus = (typeof memberModifierHeartGroups === 'function' && opts.state && opts.pid)
      ? memberModifierHeartGroups(c, opts.state, opts.pid, opts.slot || '')
      : [];
    if (heartBonus.length && typeof appendHeartStatCounts === 'function') {
      const hr = document.createElement('div');
      hr.className = 'perf-member-hearts';
      appendHeartStatCounts(hr, c.hearts || [], {
        lg: false,
        field: true,
        bonusHearts: heartBonus,
      });
      d.appendChild(hr);
    }
    appendPerfMemberLiveCostBadge(d, c);
    appendMemberStackedMembersBadge(d, c);
  } else {
    appendPerfLiveRequiredHearts(d, c, opts.state || null, opts.pid || null);
    appendPerfLiveScoreBoostHint(d, c);
  }
  return d;
}

/** Show compact Live heart requirements (1 icon + count per color; yellow if reduced). */
function appendPerfLiveRequiredHearts(cardEl, card, state, pid) {
  if (!cardEl || !card) return;
  const printed = card.required_hearts || card.hearts || [];
  if (!printed.length && !liveCardRequirementsModified?.(card)) return;
  let req = printed;
  if (typeof effectiveLiveRequiredHearts === 'function' && state && pid) {
    req = effectiveLiveRequiredHearts(card, state, pid);
  } else if (typeof applyClientLiveHeartReductions === 'function') {
    req = applyClientLiveHeartReductions(printed, card);
  }
  if (!req?.length && !liveCardRequirementsModified?.(card)) return;
  const hr = document.createElement('div');
  const modified = typeof liveCardRequirementsModified === 'function'
    ? liveCardRequirementsModified(card)
    : false;
  hr.className = 'perf-live-req' + (modified ? ' req-modified' : '');
  if (typeof appendHeartStatCounts === 'function') {
    const printedRows = printed?.length ? printed : [];
    const deltas = typeof heartModifierDeltas === 'function'
      ? heartModifierDeltas(printedRows, req)
      : [];
    appendHeartStatCounts(hr, printedRows.length ? printedRows : (req || []), {
      lg: false,
      field: true,
      align: 'center',
      countDeltas: deltas,
    });
  } else if (typeof appendHeartIcons === 'function') {
    appendHeartIcons(hr, req?.length ? req : [], false, true);
  }
  if (modified) {
    const tipParts = [];
    const anyRed = Number(card.hearts_color_reduction?.any || 0)
      + Number(card.hearts_reduction_gray || 0)
      + Number(card.hearts_reduction || 0);
    if (anyRed > 0) tipParts.push(`−${anyRed} gray/any ♡`);
    Object.entries(card.hearts_color_reduction || {}).forEach(([color, n]) => {
      if (color === 'any' || Number(n || 0) <= 0) return;
      tipParts.push(`−${n} ${color} ♡`);
    });
    hr.title = tipParts.length
      ? `Required hearts updated (${tipParts.join(', ')})`
      : 'Required hearts updated by Live Start';
  }
  cardEl.appendChild(hr);
}

/** Early +N score hint when Live Start already boosted this Live (Birdcage). */
function appendPerfLiveScoreBoostHint(cardEl, card) {
  if (!cardEl || !card || typeof liveCardScoreInfo !== 'function') return;
  const info = liveCardScoreInfo(card);
  if (!(info.cardBonus > 0)) return;
  const badge = perfMkCardScoreBadge(card, { extraBonus: 0 });
  badge.classList.add('show', 'perf-score-live-start');
  cardEl.appendChild(badge);
}

function appendPerfMemberLiveCostBadge(cardEl, member) {
  if (!cardEl || !member || typeof stageMemberLiveCostInfo !== 'function') return;
  const info = stageMemberLiveCostInfo(member);
  if (!info.delta) return;
  const badge = document.createElement('div');
  badge.className = 'perf-member-cost' + (info.delta > 0 ? ' cost-up' : ' cost-down');
  badge.appendChild(mkGameIcon('icon_energy.png', 'bicon sm', 'Cost'));
  const num = document.createElement('span');
  num.textContent = String(info.printed);
  badge.appendChild(num);
  if (info.delta) {
    const bonus = document.createElement('span');
    bonus.className = 'perf-member-cost-delta';
    bonus.textContent = (info.delta > 0 ? '+' : '') + info.delta;
    badge.appendChild(bonus);
  }
  badge.title = `Printed ${info.printed} → ${info.effective} until Live ends`;
  cardEl.appendChild(badge);
}

function perfHeartStatKey(color) {
  // An unresolved ALL Yell heart has no heart icon of its own and is drawn with the gray one, so it shares
  // the gray row. Keyed apart it showed two gray hearts side by side ("2" and "1") (#299).
  const key = normalizeHeartColor(color || 'any');
  return key === 'all' ? 'any' : key;
}

/** Blade hearts a Yell card shows, plus PL!-bp8-023's orange heart when the server flagged the card. */
function cardYellBladeHeartsWithBp8(card) {
  const bh = Array.isArray(card?.blade_hearts) ? card.blade_hearts : [];
  if (card?.bp8_orange && !bh.includes('orange')) return [...bh, 'orange'];
  return bh;
}

function cardYellBladeHeartColors(card) {
  const colors = [];
  cardYellBladeHeartsWithBp8(card).forEach(bh => {
    if (typeof bh === 'string') {
      if (bh === 'draw' || bh === 'score') return;
      if (typeof isDoubleColorlessBladeHeart === 'function' && isDoubleColorlessBladeHeart(bh)) {
        colors.push('any', 'any');
        return;
      }
      colors.push(bh);
      return;
    }
    const t = bh?.type || bh?.color || '';
    if (t === 'draw' || t === 'score') return;
    if (typeof isDoubleColorlessBladeHeart === 'function' && isDoubleColorlessBladeHeart(t)) {
      colors.push('any', 'any');
      return;
    }
    colors.push(bh.color || bh.type || 'any');
  });
  return colors;
}

/**
 * Hearts a Yell recolor (Rin PL!-bp8-005, PL!N-bp4-025, PL!SP-bp4-023) turns into its color: the six colors
 * and ALL. Gray / double gray (all2), orange (PL!-bp8-023), draw and score stay as they are (#349).
 * Mirrors recolorYellBladeHeartsForLive on the server.
 */
function yellBladeRecolorable(raw) {
  const c = String(raw || '').toLowerCase();
  return /^(pink|red|yellow|green|blue|purple|all|all1|b_all|b_heart0[1-6]|heart0[1-6])$/.test(c);
}

/** Live Start override: yelled Blade Hearts become this color until the Live ends (VIVID WORLD). */
function yellBladeForcedColorFromState(state, pid) {
  const lm = state?.live_modifiers?.[pid] || {};
  if (lm.yell_blades_to_blue) return 'blue';
  const forced = lm.yell_blades_to_color;
  if (typeof forced === 'string' && forced) {
    const color = forced.toLowerCase();
    if (color && color !== 'draw' && color !== 'score') return color;
  }
  return null;
}

function yellBladeForcedColor(ctx, pid) {
  if (!pid) return null;
  return yellBladeForcedColorFromState(ctx?.next, pid)
    || yellBladeForcedColorFromState(ctx?.prev, pid)
    || yellBladeForcedColorFromState(ctx, pid);
}

/** Ordered yell blade-heart rows for spectacle icons + fly anims (card order, no pool grouping). */
function cardYellBladeHeartEntries(card, opts = {}) {
  const yellWildcard = !!opts.yellWildcard;
  const forced = opts.forcedBladeColor || null;
  return cardYellBladeHeartColors(card).map(raw => {
    if (forced && yellBladeRecolorable(raw)) return { raw: forced, display: forced };
    return {
      raw,
      display: yellWildcard ? 'any' : bladeHeartDisplayColor(raw),
    };
  });
}

function cardYellDrawIconCount(card) {
  let n = 0;
  (card?.blade_hearts || []).forEach(bh => {
    if (bh === 'draw' || (typeof bh === 'object' && bh?.type === 'draw')) n++;
  });
  // Prefer the catalog-hydrated flags; fall back to the printed special-heart art.
  const drawHeart = (typeof CARD_SPECIAL_HEART_DRAW !== 'undefined')
    ? CARD_SPECIAL_HEART_DRAW
    : 'icon_draw.png';
  if (card?.yell_draw_icon || card?.special_heart === drawHeart) n++;
  return n;
}

function cardYellScoreIconCount(card) {
  let n = 0;
  (card?.blade_hearts || []).forEach(bh => {
    if (bh === 'score' || (typeof bh === 'object' && bh?.type === 'score')) n++;
  });
  const scoreHeart = (typeof CARD_SPECIAL_HEART_SCORE !== 'undefined')
    ? CARD_SPECIAL_HEART_SCORE
    : 'icon_score.png';
  if (card?.yell_score_icon || card?.special_heart === scoreHeart) n++;
  return n;
}

function appendYellSpecialIcons(container, card, { lg = true } = {}) {
  if (!container || !card) return;
  if (cardYellDrawIconCount(card) > 0) {
    container.appendChild(mkGameIcon('sp_draw.png', lg ? 'hicon lg' : 'hicon fld', 'Yell draw'));
  }
  if (cardYellScoreIconCount(card) > 0) {
    container.appendChild(mkGameIcon('sp_score.png', lg ? 'hicon lg' : 'hicon fld', 'Yell score'));
  }
}

/** Draw/score icons on the yell chip itself (deck +n is the pending hand-draw total). */
function perfMarkYellSpecialIcons(chip, card) {
  if (!chip || !card) return null;
  chip.querySelector('.perf-yell-special-icons')?.remove();
  if (cardYellDrawIconCount(card) <= 0 && cardYellScoreIconCount(card) <= 0) return null;
  const wrap = document.createElement('div');
  wrap.className = 'perf-yell-special-icons';
  appendYellSpecialIcons(wrap, card, { lg: true });
  chip.appendChild(wrap);
  return wrap;
}

function buildHeartPoolFromRows(rows) {
  const pool = [];
  (rows || []).forEach(hg => {
    for (let i = 0; i < (hg.count || 1); i++) pool.push(normalizeHeartColor(hg.color));
  });
  return pool;
}

/** Inverse of buildHeartPoolFromRows — for syncing the hearts panel to a flat pool. */
function buildHeartRowsFromPool(pool) {
  const map = {};
  (pool || []).forEach((c) => {
    const key = normalizeHeartColor(c);
    map[key] = (map[key] || 0) + 1;
  });
  return sortHeartsByDisplayOrder(Object.keys(map).map((color) => ({ color, count: map[color] })));
}

function expandHeartRequirementSlotsClient(required) {
  const slots = [];
  for (const req of sortHeartRequirements(required || [])) {
    const color = normalizeHeartColor(req.color || 'any');
    const need = Number(req.count || 1);
    for (let i = 0; i < need; i++) slots.push(color);
  }
  return slots;
}

function coloredHeartDemandClient(required) {
  const demand = {};
  for (const req of required || []) {
    const color = normalizeHeartColor(req.color || 'any');
    if (color === 'any') continue;
    demand[color] = (demand[color] || 0) + Number(req.count || 1);
  }
  return demand;
}

function mergeColoredHeartDemandClient(a, b) {
  const out = { ...(a || {}) };
  Object.entries(b || {}).forEach(([color, n]) => {
    out[color] = (out[color] || 0) + Number(n || 0);
  });
  return out;
}

function isWildcardHeartColorClient(color) {
  const c = normalizeHeartColor(color || 'any');
  return c === 'any' || c === 'all';
}

function isAllBladeHeartColorClientLocal(color) {
  if (typeof isAllBladeHeartColorClient === 'function') {
    return isAllBladeHeartColorClient(color);
  }
  return normalizeHeartColor(color || '') === 'all';
}

/** Prefer exact, then ALL; for any-slots prefer surplus colors (issue #66). */
function heartSlotCandidateIndicesClient(pool, needColor, reservedColored = {}) {
  if (needColor !== 'any') {
    const indices = [];
    pool.forEach((h, i) => { if (h === needColor) indices.push(i); });
    // Only ALL may pay a chosen color. Colorless/all2 may not (#296).
    pool.forEach((h, i) => { if (isAllBladeHeartColorClientLocal(h)) indices.push(i); });
    return indices;
  }
  const counts = {};
  pool.forEach((h) => { counts[h] = (counts[h] || 0) + 1; });
  const surplusBudget = {};
  Object.entries(counts).forEach(([color, have]) => {
    if (isWildcardHeartColorClient(color)) return;
    surplusBudget[color] = Math.max(0, have - Number(reservedColored[color] || 0));
  });
  const surplus = [];
  const reserved = [];
  const wilds = [];
  pool.forEach((h, i) => {
    if (isWildcardHeartColorClient(h)) {
      wilds.push(i);
      return;
    }
    if ((surplusBudget[h] || 0) > 0) {
      surplus.push(i);
      surplusBudget[h] -= 1;
    } else {
      reserved.push(i);
    }
  });
  return [...surplus, ...wilds, ...reserved];
}

/** Greedy fill of requirement slots; returns unmet colors (grouped) + leftover pool. */
function greedyFillHeartSlotsClient(pool, required, reservedColored = {}) {
  let p = (pool || []).map(h => normalizeHeartColor(h));
  const unmet = [];
  for (const need of expandHeartRequirementSlotsClient(required)) {
    const idxs = heartSlotCandidateIndicesClient(p, need, reservedColored);
    if (!idxs.length) {
      unmet.push(need);
      continue;
    }
    p.splice(idxs[0], 1);
  }
  return {
    unmet: typeof groupHeartsByColor === 'function'
      ? groupHeartsByColor(unmet.map(color => ({ color, count: 1 })))
      : unmet.map(color => ({ color, count: 1 })),
    pool: p,
  };
}

/**
 * Spectacle UI heart check — greedy only.
 * Full server backtracking is too expensive when stage pools are large (dozens of
 * wild/"any" hearts) and would freeze the tab during Yell.
 */
function checkHeartsClient(available, required, reservedColored = {}) {
  const filled = greedyFillHeartSlotsClient(available, required, reservedColored || {});
  if (filled.unmet.length) {
    return [false, (available || []).slice(), cloneHeartCountRows(filled.unmet)];
  }
  return [true, filled.pool, []];
}

function cloneHeartCountRows(rows) {
  return (rows || []).map(h => ({
    color: normalizeHeartColor(h.color || 'any'),
    count: Number(h.count || 1),
  })).filter(h => h.count > 0);
}

function heartCountMap(rows) {
  const map = new Map();
  cloneHeartCountRows(rows).forEach((h) => {
    map.set(h.color, (map.get(h.color) || 0) + h.count);
  });
  return map;
}

/** Build / reset per-Live remaining-req trackers for spectacle clearing animation. */
function perfResetLiveReqTrackers(ctx, pid) {
  if (!G._perfLiveReqByPid) G._perfLiveReqByPid = {};
  const liveCards = perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard)
    .filter(c => isLiveTypeCard(c) || isPerfSpectacleLiveSlotCard(c, ctx.next, pid));
  const stateKey = ctx.next;
  const entries = liveCards.map((card) => {
    const printed = card.required_hearts || card.hearts || [];
    const required = (typeof effectiveLiveRequiredHearts === 'function')
      ? effectiveLiveRequiredHearts(card, stateKey, pid)
      : (typeof applyClientLiveHeartReductions === 'function'
        ? applyClientLiveHeartReductions(printed, card)
        : printed);
    const modColors = typeof liveReqModifiedColors === 'function'
      ? liveReqModifiedColors(printed, required)
      : new Set();
    return {
      iid: card.instance_id || '',
      required: cloneHeartCountRows(required),
      remaining: cloneHeartCountRows(required),
      modifiedColors: modColors,
      cardEl: typeof perfLiveCardEl === 'function'
        ? perfLiveCardEl(ctx, pid, card.instance_id)
        : null,
    };
  });
  G._perfLiveReqByPid[pid] = entries;
  G._perfLiveReqAppliedPool = G._perfLiveReqAppliedPool || {};
  G._perfLiveReqAppliedPool[pid] = [];
  entries.forEach((entry) => {
    if (!entry.cardEl && entry.iid) {
      entry.cardEl = perfLiveCardEl(ctx, pid, entry.iid);
    }
    perfPaintLiveReqRemaining(entry);
  });
  return entries;
}

function perfPaintLiveReqRemaining(entry) {
  const cardEl = entry.cardEl;
  if (!cardEl) return;
  let hr = cardEl.querySelector('.perf-live-req');
  const remaining = cloneHeartCountRows(entry.remaining);
  if (!remaining.length) {
    if (hr) {
      hr.classList.add('req-cleared');
      hr.innerHTML = '';
      hr.style.display = 'none';
    }
    return;
  }
  if (!hr) {
    hr = document.createElement('div');
    hr.className = 'perf-live-req';
    cardEl.appendChild(hr);
  }
  hr.classList.remove('req-cleared');
  hr.style.display = '';
  if (entry.modifiedColors?.size) hr.classList.add('req-modified');
  if (typeof appendHeartStatCounts === 'function') {
    appendHeartStatCounts(hr, remaining, {
      lg: false,
      field: true,
      align: 'center',
    });
  }
}

async function perfAnimateLiveReqCountTick(entry, color) {
  const cardEl = entry.cardEl;
  const hr = cardEl?.querySelector('.perf-live-req');
  const row = hr?.querySelector(`.heart-stat-row[data-color="${color}"]`);
  const countEl = row?.querySelector('.heart-stat-count');
  if (countEl) {
    countEl.classList.add('heart-stat-count-tick');
    sfxPerf('turn_tick', 0.18);
    await perfSleepYell(90, 1);
    countEl.classList.remove('heart-stat-count-tick');
  }
}

/**
 * Recompute each Live's still-needed hearts from the applied pool so far
 * (stage → continuous → Yell), then animate count changes.
 */
async function perfSyncLiveReqFromAppliedPool(ctx, pid, { animate = true } = {}) {
  const entries = G._perfLiveReqByPid?.[pid];
  if (!entries?.length) return;
  let working = (G._perfLiveReqAppliedPool?.[pid] || []).slice();
  const nextRemaining = [];
  for (let li = 0; li < entries.length; li++) {
    const required = entries[li].required;
    let reserve = {};
    for (let j = li + 1; j < entries.length; j++) {
      reserve = mergeColoredHeartDemandClient(reserve, coloredHeartDemandClient(entries[j].required));
    }
    const [ok, newPool, unmet] = checkHeartsClient(working, required, reserve);
    if (ok) {
      working = newPool;
      nextRemaining.push([]);
    } else {
      // Not fully payable yet: show greedy unmet; do not consume (server fail keeps pool).
      nextRemaining.push(cloneHeartCountRows(unmet || []));
    }
  }

  for (let li = 0; li < entries.length; li++) {
    const entry = entries[li];
    const before = heartCountMap(entry.remaining);
    const afterRows = nextRemaining[li];
    const after = heartCountMap(afterRows);
    const tickColors = [];
    for (const [color, prevCount] of before) {
      const nextCount = after.get(color) || 0;
      if (nextCount < prevCount) tickColors.push(color);
    }
    entry.remaining = afterRows;
    if (animate && tickColors.length) {
      for (const color of tickColors) {
        await perfAnimateLiveReqCountTick(entry, color);
      }
    }
    perfPaintLiveReqRemaining(entry);
    if (animate && !afterRows.length && before.size) {
      entry.cardEl?.classList.add('perf-live-req-just-cleared');
      await perfSleepYell(120, 1);
      entry.cardEl?.classList.remove('perf-live-req-just-cleared');
    }
  }
}

async function perfApplyHeartsToLiveReqs(ctx, pid, colors, { animate = true, batch = false } = {}) {
  if (!G._perfLiveReqByPid?.[pid]) perfResetLiveReqTrackers(ctx, pid);
  if (!G._perfLiveReqAppliedPool) G._perfLiveReqAppliedPool = {};
  if (!G._perfLiveReqAppliedPool[pid]) G._perfLiveReqAppliedPool[pid] = [];
  const list = Array.isArray(colors) ? colors : [colors];
  // Large stage pools must sync once — per-heart passes freeze the tab.
  const useBatch = batch || list.length > 3;
  for (const raw of list) {
    if (G._perfSpectacleAborted) return;
    G._perfLiveReqAppliedPool[pid].push(normalizeHeartColor(raw));
    if (!useBatch) {
      await perfSyncLiveReqFromAppliedPool(ctx, pid, { animate });
    }
  }
  if (useBatch) {
    await perfSyncLiveReqFromAppliedPool(ctx, pid, { animate });
  }
}

/** Force success Lives cleared / failed Lives keep leftovers at outcomes. */
function perfFinalizeLiveReqOutcomes(ctx, pid) {
  const entries = G._perfLiveReqByPid?.[pid];
  if (!entries?.length) return;
  const attempts = pid === ctx.myId ? ctx.mineAttempts : ctx.oppAttempts;
  const byIid = new Map((attempts || []).map(a => [a.card?.instance_id || a.iid, a]));
  entries.forEach((entry, li) => {
    const att = byIid.get(entry.iid);
    if (att?.success) {
      entry.remaining = [];
      perfPaintLiveReqRemaining(entry);
      entry.cardEl?.classList.add('perf-live-cleared');
      entry.cardEl?.classList.remove('perf-live-failed-req');
    } else if (att?.fail) {
      if (!entry.remaining?.length) {
        let reserve = {};
        for (let j = li + 1; j < entries.length; j++) {
          reserve = mergeColoredHeartDemandClient(
            reserve,
            coloredHeartDemandClient(entries[j].required)
          );
        }
        const pool = G._perfLiveReqAppliedPool?.[pid] || [];
        const partial = greedyFillHeartSlotsClient(pool, entry.required, reserve);
        entry.remaining = cloneHeartCountRows(partial.unmet.length ? partial.unmet : entry.required);
      }
      entry.cardEl?.classList.add('perf-live-failed-req');
      const hr = entry.cardEl?.querySelector('.perf-live-req');
      if (hr) {
        hr.classList.add('req-uncleared');
        hr.style.display = '';
      }
      perfPaintLiveReqRemaining(entry);
    }
  });
}

function perfRawStageHeartsForPlayer(ctx, pid) {
  const board = ctx?.next?.stage_board;
  const isMine = pid === ctx?.myId;
  // Prefer perf_stage_hearts after Live ends (modifiers cleared) so spectacle still
  // shows the hearts that were used; live stage_hearts is the Main/Active HUD.
  const fromPerf = isMine ? board?.mine?.perf_stage_hearts : board?.opp?.perf_stage_hearts;
  const fromBoard = isMine ? board?.mine?.stage_hearts : board?.opp?.stage_hearts;
  let stageHearts = fromPerf
    || fromBoard
    || (typeof aggregateStageHeartsFromStage === 'function'
      ? aggregateStageHeartsFromStage(ctx?.next?.players?.[pid]?.stage)
      : []);
  // Older payloads / missing stage_board: fold live_modifiers bonus hearts (Eli/Kotori).
  if (!fromPerf && !fromBoard && typeof aggregateModifierBonusHearts === 'function') {
    stageHearts = mergeHeartStatRows(stageHearts, aggregateModifierBonusHearts(ctx.next, pid));
  }
  return stageHearts || [];
}

function perfStageHeartsForPlayer(ctx, pid) {
  const stageHearts = perfRawStageHeartsForPlayer(ctx, pid);
  const continuous = perfContinuousHeartsForPlayer(ctx, pid);
  return mergeHeartStatRows(stageHearts, continuous);
}

function clientCountLiveZoneCards(p) {
  return (p?.live_zone || []).filter(c => c != null).length;
}

function clientLiveZoneHasGroupLive(p, group) {
  return (p?.live_zone || []).some(lc => lc && isLiveTypeCard(lc) && (lc.group || '') === group);
}

function appendClientContinuousHeartsFromSpec(out, spec) {
  (spec || []).forEach(h => {
    for (let i = 0; i < (h.count || 1); i++) out.push(normalizeHeartColor(h.color || 'any'));
  });
}

/** Client fallback when stage_board.continuous_heart_grants is missing. */
function computeContinuousHeartGrantsClient(state, pid) {
  const p = state?.players?.[pid];
  if (!p) return [];
  const grants = [];
  Object.entries(p.stage || {}).forEach(([slot, member]) => {
    if (!member) return;
    const memberHearts = [];
    for (const ab of member.abilities || []) {
      if ((ab.trigger || '') !== 'continuous') continue;
      const type = ab.type || '';
      if (type === 'blade_if_live_zone_group_live' && (ab.hearts || []).length) {
        const min = Number(ab.min_count ?? 3);
        const group = ab.group || 'Nijigasaki';
        if (clientCountLiveZoneCards(p) >= min && clientLiveZoneHasGroupLive(p, group)) {
          appendClientContinuousHeartsFromSpec(memberHearts, ab.hearts);
        }
      }
      if (type === 'continuous_hearts_in_slot' && (ab.slot || '') === slot) {
        appendClientContinuousHeartsFromSpec(memberHearts, ab.hearts);
      }
      if (type === 'continuous_heart_if_live_zone_group_hearts') {
        let total = 0;
        (p.live_zone || []).forEach(lc => {
          if (!lc || !isLiveTypeCard(lc) || (lc.group || '') !== (ab.group || 'Superstar')) return;
          (lc.required_hearts || lc.hearts || []).forEach(h => { total += h.count || 1; });
        });
        if (total >= Number(ab.min_required_total ?? 8)) {
          appendClientContinuousHeartsFromSpec(memberHearts, ab.hearts);
        }
      }
      // PL!HS-bp5-002 Sayaka — Always blue heart when Stage has ≥3 distinct costs (#224).
      if (type === 'wild_heart_blade_if_distinct_costs' && (ab.hearts || []).length) {
        const costs = new Set();
        Object.values(p.stage || {}).forEach((mbr) => {
          if (!mbr) return;
          costs.add(Number(mbr.cost || 0));
        });
        if (costs.size >= Number(ab.min_count ?? 3)) {
          appendClientContinuousHeartsFromSpec(memberHearts, ab.hearts);
        }
      }
    }
    if (!memberHearts.length) return;
    grants.push({
      instance_id: member.instance_id || '',
      slot,
      who: member.name_en || member.name || 'Member',
      hearts: memberHearts,
    });
  });
  return grants;
}

function perfContinuousHeartGrantsForPlayer(ctx, pid) {
  const board = ctx?.next?.stage_board;
  const isMine = pid === ctx?.myId;
  const grants = isMine
    ? board?.mine?.continuous_heart_grants
    : board?.opp?.continuous_heart_grants;
  if (grants?.length) return grants;
  return computeContinuousHeartGrantsClient(ctx?.next, pid);
}

function perfContinuousHeartsForPlayer(ctx, pid) {
  const board = ctx?.next?.stage_board;
  const isMine = pid === ctx?.myId;
  const rows = isMine ? board?.mine?.continuous_hearts : board?.opp?.continuous_hearts;
  if (rows?.length) return rows;
  const flat = [];
  perfContinuousHeartGrantsForPlayer(ctx, pid).forEach(g => flat.push(...(g.hearts || [])));
  const map = {};
  flat.forEach(c => {
    const key = normalizeHeartColor(c);
    map[key] = (map[key] || 0) + 1;
  });
  return sortHeartsByDisplayOrder(Object.keys(map).map(color => ({ color, count: map[color] })));
}

function perfMemberCardElForGrant(ctx, pid, grant) {
  const isMine = pid === ctx.myId;
  const stageRow = el(isMine ? 'perf-stage-row' : 'perf-opp-stage');
  if (!stageRow || !grant?.instance_id) return null;
  return stageRow.querySelector(`[data-iid="${grant.instance_id}"]`);
}

/** ALL blade hearts display as icon_b_all; resolve to best missing live color when applied. */
/** First colored live requirement not covered by exact matches (wildcards reserved for payment). */
function firstMissingColoredHeartForRequirements(pool, required) {
  const specifics = pool
    .map(h => normalizeHeartColor(h))
    .filter(h => h !== 'any')
    .slice();
  for (const req of sortHeartRequirements(required || [])) {
    const color = normalizeHeartColor(req.color || 'any');
    if (color === 'any') continue;
    const need = req.count || 1;
    for (let i = 0; i < need; i++) {
      const idx = specifics.indexOf(color);
      if (idx >= 0) specifics.splice(idx, 1);
      else return color;
    }
  }
  return null;
}

/** Reserve exact colored matches for one Live; mutates specifics so earlier Lives keep their hearts. */
function consumeExactColoredHeartRequirements(specifics, required) {
  for (const req of sortHeartRequirements(required || [])) {
    const color = normalizeHeartColor(req.color || 'any');
    if (color === 'any') continue;
    const need = req.count || 1;
    for (let i = 0; i < need; i++) {
      const idx = specifics.indexOf(color);
      if (idx >= 0) specifics.splice(idx, 1);
      else return color;
    }
  }
  return null;
}

function liveCardsHaveYellHeartsWildcard(liveCards) {
  for (const lc of liveCards || []) {
    for (const ab of lc.abilities || []) {
      if (ab.type === 'yell_hearts_wildcard') return true;
    }
  }
  return false;
}

/**
 * Next color for a wildcard / ALL Yell heart: missing colored requirements first across
 * all Lives in zone order (earlier Lives reserve exact matches), then any.
 */
function resolveAllBladeHeartColorForPool(pool, liveCards, state = null, pid = null) {
  const specifics = (pool || [])
    .map(h => normalizeHeartColor(h))
    .filter(h => h !== 'any' && h !== 'all');
  for (const lc of liveCards || []) {
    let req = lc.required_hearts || [];
    if (typeof effectiveLiveRequiredHearts === 'function' && state && pid) {
      req = effectiveLiveRequiredHearts(lc, state, pid);
    } else if (typeof applyClientLiveHeartReductions === 'function') {
      req = applyClientLiveHeartReductions(req, lc);
    }
    const missing = consumeExactColoredHeartRequirements(specifics, req);
    if (missing) return missing;
  }
  return 'any';
}

/** True when a Yell blade is colorless (gray / any / all2) — not ALL. */
function isYellColorlessBladeColor(color) {
  const raw = String(color || '').toLowerCase();
  // Orange (PL!-bp8-023) shows orange on the card, then joins the gray pool.
  return raw === 'gray' || raw === 'wild' || raw === 'any' || raw === 'orange'
    || (typeof isDoubleColorlessBladeHeart === 'function' && isDoubleColorlessBladeHeart(raw));
}

/**
 * Assign the next missing Live color for an ALL Yell blade, mutating opts.extraOwned
 * so a second ALL does not also paint as the first missing color (#294).
 */
function assignYellAllBladeColor(ctx, pid, opts = {}) {
  const pool = opts.extraOwned
    ? opts.extraOwned
    : buildHeartPoolFromRows(perfStageHeartsForPlayer(ctx, pid));
  const liveCards = opts.liveCards
    || perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard);
  const assigned = normalizeHeartColor(
    resolveAllBladeHeartColorForPool(pool, liveCards, ctx?.next, pid)
  );
  const token = assigned === 'any' ? 'all' : assigned;
  if (opts.extraOwned) opts.extraOwned.push(token);
  return token;
}

function resolveYellBladeHeartColor(color, ctx, pid, opts = {}) {
  const raw = String(color || 'any').toLowerCase();
  const forced = opts.forcedBladeColor || yellBladeForcedColor(ctx, pid);
  if (forced && yellBladeRecolorable(raw)) return forced;
  const pool = opts.extraOwned
    ? opts.extraOwned
    : buildHeartPoolFromRows(perfStageHeartsForPlayer(ctx, pid));
  const liveCards = opts.liveCards
    || perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard);

  if (opts.yellWildcard && raw !== 'draw') {
    return resolveAllBladeHeartColorForPool(pool, liveCards, ctx?.next, pid);
  }
  // Colorless / all2 stay gray for display and pay only gray slots (#294/#296).
  if (isYellColorlessBladeColor(raw)) return 'any';
  if (raw !== 'all') return raw;

  return resolveAllBladeHeartColorForPool(pool, liveCards, ctx?.next, pid);
}

function perfMarkYellBladeHearts(chip, card, opts = {}) {
  const entries = cardYellBladeHeartEntries(card, opts);
  chip.querySelector('.perf-yell-blade-hearts')?.remove();
  // Always paint draw/score icons even when the card has no colored blade hearts.
  perfMarkYellSpecialIcons(chip, card);
  if (!entries.length) return null;
  const wrap = document.createElement('div');
  wrap.className = 'perf-yell-blade-hearts';
  entries.forEach(({ raw, display }) => {
    const icon = mkBladeHeartIcon(display);
    icon.dataset.yellBladeRaw = raw;
    wrap.appendChild(icon);
  });
  chip.appendChild(wrap);
  return wrap;
}

function perfHeartCountEl(row) {
  if (!row) return null;
  return row.querySelector('.heart-stat-count')
    || [...row.childNodes].find(n => n.nodeType === Node.TEXT_NODE)
    || null;
}

function perfReadHeartCount(row) {
  const node = perfHeartCountEl(row);
  if (!node) return 0;
  return parseInt(node.textContent || '0', 10) || 0;
}

function perfWriteHeartCount(row, count) {
  if (!row) return;
  let node = row.querySelector('.heart-stat-count');
  if (node) {
    node.textContent = String(count);
    return;
  }
  const text = [...row.childNodes].find(n => n.nodeType === Node.TEXT_NODE);
  if (text) {
    text.textContent = String(count);
    return;
  }
  node = document.createElement('span');
  node.className = 'heart-stat-count';
  node.textContent = String(count);
  row.appendChild(node);
}

function perfGetHeartCountMap(container) {
  const map = {};
  if (!container || container.textContent === '—') return map;
  container.querySelectorAll('.heart-stat-row').forEach(row => {
    const icon = row.querySelector('.hicon');
    const key = icon?.dataset?.color || row.dataset?.color || 'any';
    map[key] = perfReadHeartCount(row);
  });
  return map;
}

function perfSetHeartCountMap(container, map) {
  if (!container) return;
  container.innerHTML = '';
  const keys = Object.keys(map).filter(k => map[k] > 0)
    .sort((a, b) => heartDisplaySortKey(a) - heartDisplaySortKey(b));
  if (!keys.length) {
    container.textContent = '—';
    return;
  }
  // Keep the same DOM shape as appendHeartStatCounts (.heart-stat-count spans).
  if (typeof appendHeartStatCounts === 'function') {
    appendHeartStatCounts(container, keys.map(color => ({ color, count: map[color] })), {
      lg: true,
      field: false,
    });
  } else {
    keys.forEach(key => {
      const row = document.createElement('span');
      row.className = 'heart-stat-row';
      row.dataset.color = key;
      row.appendChild(mkHeartIcon(key, true, false));
      perfWriteHeartCount(row, map[key]);
      container.appendChild(row);
    });
  }
}

function perfHeartRowForColor(container, color) {
  const key = perfHeartStatKey(color);
  for (const row of container.querySelectorAll('.heart-stat-row')) {
    if ((row.dataset?.color || row.querySelector('.hicon')?.dataset?.color) === key) return row;
  }
  return null;
}

function perfIncrementHeartStat(container, color) {
  const key = perfHeartStatKey(color);
  const existing = perfHeartRowForColor(container, key);
  if (existing) {
    perfWriteHeartCount(existing, perfReadHeartCount(existing) + 1);
    return existing;
  }
  if (container.textContent === '—') container.textContent = '';
  const row = document.createElement('span');
  row.className = 'heart-stat-row';
  row.dataset.color = key;
  row.appendChild(mkHeartIcon(key, true, false));
  perfWriteHeartCount(row, 1);
  container.appendChild(row);
  if (container.querySelectorAll('.heart-stat-row').length >= 4) container.classList.add('dense');
  return row;
}

/**
 * Viewport-fixed flight ghosts must live on document.body.
 * #perf-spectacle uses transform under tcg-mobile-viewport, which would make
 * position:fixed resolve against the spectacle box and flash offset art.
 */
function perfAppendViewportFlight(node) {
  document.body.appendChild(node);
}

/** Landing rect for a yell blade heart fly — panel counts stay stale until the heart arrives. */
function perfHeartFlyTargetRect(heartsEl, color) {
  const key = perfHeartStatKey(color);
  const existing = perfHeartRowForColor(heartsEl, key);
  if (existing) return existing.getBoundingClientRect();

  const map = perfGetHeartCountMap(heartsEl);
  map[key] = (map[key] || 0) + 1;
  const hostRect = heartsEl.getBoundingClientRect();
  const ghost = document.createElement('div');
  ghost.className = heartsEl.className;
  ghost.style.cssText = 'position:fixed;visibility:hidden;pointer-events:none;display:flex;flex-direction:row;flex-wrap:nowrap;align-items:center;justify-content:center;gap:6px 10px';
  ghost.style.left = hostRect.left + 'px';
  ghost.style.top = hostRect.top + 'px';
  ghost.style.width = Math.max(hostRect.width, 1) + 'px';
  document.body.appendChild(ghost);
  perfSetHeartCountMap(ghost, map);
  const targetRow = perfHeartRowForColor(ghost, key);
  const rect = targetRow?.getBoundingClientRect() || hostRect;
  ghost.remove();
  return rect;
}

function perfYellBladeHeartOrigin(fromEl, chip) {
  if (fromEl?.getBoundingClientRect) {
    const r = fromEl.getBoundingClientRect();
    if (r.width >= 1 && r.height >= 1) {
      return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
    }
  }
  const wrap = chip?.querySelector?.('.perf-yell-blade-hearts');
  if (wrap) {
    const r = wrap.getBoundingClientRect();
    return {
      x: r.left + Math.min(12, Math.max(8, r.width * 0.28)),
      y: r.top + Math.min(12, Math.max(8, r.height * 0.28)),
    };
  }
  const c = chip?.getBoundingClientRect?.();
  if (!c) return null;
  return { x: c.left + Math.min(14, c.width * 0.09), y: c.top + Math.min(12, c.height * 0.06) };
}

async function perfRevealYellCardFromDeck(chip, deckEl, isMine, pace = 1) {
  if (!chip || G._perfSpectacleAborted) return false;
  const reduced = tcgSpectacleReduced();
  if (reduced || !deckEl) {
    chip.classList.add('show');
    chip.style.visibility = '';
    return true;
  }
  const deckRect = deckEl.getBoundingClientRect();
  if (deckRect.width < 4) {
    chip.classList.add('show');
    chip.style.visibility = '';
    return true;
  }
  const yellRow = chip.parentElement;
  // Absolute stack chips need a layout pass before measuring the top slot.
  void yellRow?.offsetWidth;
  let chipW = chip.offsetWidth;
  let chipH = chip.offsetHeight;
  const rowRect = yellRow?.getBoundingClientRect?.();
  if (chipW < 4 || chipH < 4) {
    chipW = rowRect?.width >= 4 ? rowRect.width : deckRect.width;
    chipH = rowRect?.height >= 4 ? rowRect.height : deckRect.height;
  }
  const flyDur = Math.max(0.14, 0.48 * pace);
  const fadeDur = Math.max(0.1, 0.38 * pace);
  const fly = document.createElement('div');
  fly.className = 'perf-yell-card perf-yell-flying';
  fly.innerHTML = chip.innerHTML;
  fly.style.setProperty('--yell-stack-x', '0px');
  fly.style.setProperty('--yell-stack-y', '0px');
  fly.style.setProperty('--yell-stack-scale', '1');
  fly.style.width = chipW + 'px';
  fly.style.height = chipH + 'px';
  fly.style.left = (deckRect.left + deckRect.width / 2) + 'px';
  fly.style.top = (deckRect.top + deckRect.height / 2) + 'px';
  fly.style.transform = 'translate(-50%, -50%) scale(0.42) rotateY(88deg)';
  fly.style.opacity = '0';
  fly.style.transition = `transform ${flyDur}s cubic-bezier(.2,.9,.2,1), opacity ${fadeDur}s ease`;
  perfAppendViewportFlight(fly);
  chip.style.visibility = 'hidden';
  deckEl.classList.add('perf-deck-draw');
  sfxPlayCard('yell_reveal', { volume: 0.38 });
  let landed = false;
  try {
    await perfSleepYell(40, pace);
    if (G._perfSpectacleAborted) return false;
    let chipRect = chip.getBoundingClientRect();
    if (chipRect.width < 4 || chipRect.height < 4) {
      chipRect = (rowRect?.width >= 4 ? rowRect : null) || yellRow?.getBoundingClientRect?.() || deckRect;
    }
    const sx = deckRect.left + deckRect.width / 2;
    const sy = deckRect.top + deckRect.height / 2;
    const tx = chipRect.left + chipRect.width / 2;
    const ty = chipRect.top + chipRect.height / 2;
    fly.style.opacity = '1';
    fly.style.transform = `translate(calc(-50% + ${tx - sx}px), calc(-50% + ${ty - sy}px)) scale(1) rotateY(0deg)`;
    await perfSleepYell(500, pace);
    // Abort mid-flight: still finalize the slot face so we never leave a dark
    // edge-on chip (issue #183). Caller only marks shown after true.
    landed = true;
    chip.classList.add('show');
    return true;
  } finally {
    fly.remove();
    chip.style.visibility = '';
    deckEl.classList.remove('perf-deck-draw');
    if (!landed && chip.isConnected && !chip.classList.contains('show')) {
      // Incomplete reveal — drop the placeholder so onlyNew / repair can repaint.
      chip.remove();
    }
  }
}

/**
 * True when the yell row is missing faces vs yell_reveal (abort / tab mid-climb).
 * Incomplete chips (no .show) count as broken even if the iid is in the shown set.
 */
function perfYellSidePaintIncomplete(ctx, pid) {
  const yellCards = ctx?.next?.yell_reveal?.[pid] || [];
  if (!yellCards.length) return false;
  const yellRow = el(pid === ctx.myId ? 'perf-mine-yell' : 'perf-opp-yell');
  if (!yellRow) return true;
  const shownFaces = yellRow.querySelectorAll('.perf-yell-card.show').length;
  const incomplete = yellRow.querySelectorAll('.perf-yell-card:not(.show)').length;
  return incomplete > 0 || shownFaces < yellCards.length;
}

/** Snap the yell pile to final faces when a climb aborted or skipped with a broken row. */
function perfRepairYellSideIfIncomplete(ctx, pid) {
  if (!ctx || !pid || !perfYellSidePaintIncomplete(ctx, pid)) return false;
  TCG_DEBUG.warn('live', 'repair incomplete yell side paint', { pid });
  perfSetYellSideInstant(ctx, pid, true);
  return true;
}

async function perfFlyMemberHeartToPanel(fromEl, heartsEl, color, opts = {}) {
  const pace = opts.pace ?? 1;
  const flyEpoch = G._perfHeartFlyEpoch || 0;
  if (!heartsEl || G._perfSpectacleAborted) return;
  let sx;
  let sy;
  if (fromEl) {
    const r = fromEl.getBoundingClientRect();
    sx = r.left + r.width / 2;
    sy = r.top + r.height * 0.32;
  } else {
    const host = heartsEl.getBoundingClientRect();
    sx = host.left + host.width * 0.5;
    sy = host.top + host.height * 0.5;
  }
  const fly = document.createElement('div');
  fly.className = 'perf-heart-fly';
  const display = normalizeHeartColor(color || 'any');
  const flyIcon = mkHeartIcon(display, true, false);
  fly.appendChild(flyIcon);
  fly.style.left = sx + 'px';
  fly.style.top = sy + 'px';
  fly.style.transform = 'translate(-50%, -50%)';
  const heartFlyDur = Math.max(0.16, 0.56 * pace);
  const heartFadeDur = Math.max(0.08, 0.1 * pace);
  fly.style.transition = `transform ${heartFlyDur}s ease-out, opacity ${heartFadeDur}s ease`;
  perfAppendViewportFlight(fly);
  fromEl?.classList?.add('perf-member-heart-pulse');
  sfxPlayCard('hearts_gain', { volume: 0.34 });
  await perfSleepYell(40, pace);
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) {
    fly.remove();
    fromEl?.classList?.remove('perf-member-heart-pulse');
    return;
  }
  const to = perfHeartFlyTargetRect(heartsEl, display);
  const tx = to.left + to.width / 2;
  const ty = to.top + to.height / 2;
  fly.style.transform = `translate(calc(-50% + ${tx - sx}px), calc(-50% + ${ty - sy}px)) scale(1.12)`;
  await perfSleepYell(560, pace);
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) {
    fly.remove();
    fromEl?.classList?.remove('perf-member-heart-pulse');
    return;
  }
  fly.style.opacity = '0';
  await perfSleepYell(100, pace);
  fly.remove();
  fromEl?.classList?.remove('perf-member-heart-pulse');
  // Tab catch-up can clear aborted mid-flight — refuse to land on a newer paint.
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) return;
  perfIncrementHeartStat(heartsEl, display);
}

async function perfFlyBladeHeartToPanel(fromEl, heartsEl, color, chip, displayColor = null, opts = {}) {
  const pace = opts.pace ?? 1;
  const flyEpoch = G._perfHeartFlyEpoch || 0;
  if (!heartsEl || G._perfSpectacleAborted) return;
  const origin = perfYellBladeHeartOrigin(fromEl, chip);
  if (!origin) return;
  const sx = origin.x;
  const sy = origin.y;
  const fly = document.createElement('div');
  fly.className = 'perf-heart-fly';
  const resolvedDisplay = bladeHeartDisplayColor(color);
  const cardDisplay = bladeHeartDisplayColor(fromEl?.dataset?.bladeHeart || displayColor || color);
  const display = opts.flyResolvedColor ? resolvedDisplay : bladeHeartDisplayColor(displayColor || fromEl?.dataset?.bladeHeart || color);
  const flyIcon = fromEl.classList?.contains('bheart') && display === cardDisplay
    ? fromEl.cloneNode(true)
    : mkBladeHeartIcon(display, true);
  fly.appendChild(flyIcon);
  fly.style.left = sx + 'px';
  fly.style.top = sy + 'px';
  fly.style.transform = 'translate(-50%, -50%)';
  const heartFlyDur = Math.max(0.16, 0.56 * pace);
  const heartFadeDur = Math.max(0.08, 0.1 * pace);
  fly.style.transition = `transform ${heartFlyDur}s ease-out, opacity ${heartFadeDur}s ease`;
  perfAppendViewportFlight(fly);
  const bladeWrap = fromEl?.closest?.('.perf-yell-blade-hearts');
  fromEl?.remove?.();
  sfxPlayCard('hearts_gain', { volume: 0.34 });
  await perfSleepYell(40, pace);
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) { fly.remove(); return; }
  const to = perfHeartFlyTargetRect(heartsEl, color);
  const tx = to.left + to.width / 2;
  const ty = to.top + to.height / 2;
  fly.style.transform = `translate(calc(-50% + ${tx - sx}px), calc(-50% + ${ty - sy}px)) scale(1.12)`;
  await perfSleepYell(560, pace);
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) { fly.remove(); return; }
  fly.style.opacity = '0';
  await perfSleepYell(100, pace);
  fly.remove();
  if (bladeWrap && !bladeWrap.childElementCount) bladeWrap.remove();
  if (G._perfSpectacleAborted || flyEpoch !== (G._perfHeartFlyEpoch || 0)) return;
  perfIncrementHeartStat(heartsEl, color);
}

function perfMeasureRailSlotW(rail) {
  if (!rail) return 280;
  const deck = rail.querySelector('.perf-deck-pile');
  const deckW = deck?.offsetWidth || 120;
  const innerGap = parseFloat(getComputedStyle(rail).gap) || 10;
  const memberW = deckW;
  // One yell stack slot (+ peek room for layered cards), not a 3-wide grid.
  const yellFoot = memberW + 14;
  return deckW + innerGap + yellFoot;
}

function tcgMobileSpectacleLayout() {
  const root = document.documentElement;
  // Portrait-play skips the desktop inline fitter (same as phone landscape
  // frame). Portrait CSS owns live/stage card sizes + aspect ratios.
  return root.classList.contains('tcg-mobile-viewport')
    || root.classList.contains('tcg-portrait-play');
}

/** Keep portrait names on the left without crossing into the centered deck/yell rail. */
function fitPerfPortraitName(label) {
  if (!label) return;
  label.style.removeProperty('font-size');
  if (!document.documentElement.classList.contains('tcg-portrait-play')) return;
  requestAnimationFrame(() => {
    const side = label.closest('.perf-col-side');
    const col = label.closest('.perf-col');
    const rail = col?.querySelector('.perf-yell-rail');
    const sideRect = side?.getBoundingClientRect();
    const railRect = rail?.getBoundingClientRect();
    const clearW = sideRect && railRect ? railRect.left - sideRect.left - 8 : 0;
    const parentW = label.parentElement?.clientWidth || window.innerWidth - 16;
    const maxW = Math.max(56, Math.min(parentW, clearW > 0 ? clearW : parentW));
    const naturalW = label.scrollWidth;
    if (naturalW <= maxW || naturalW <= 0) return;
    const basePx = parseFloat(getComputedStyle(label).fontSize) || 28;
    label.style.fontSize = Math.max(10, basePx * maxW / naturalW).toFixed(1) + 'px';
  });
}

function fitPerfPortraitNames() {
  fitPerfPortraitName(el('perf-mine-lbl'));
  fitPerfPortraitName(el('perf-opp-lbl'));
}

function clearPerfMobileInlineLayout() {
  const root = el('perf-spectacle');
  if (!root) return;
  root.querySelectorAll('.perf-live-row, .perf-stage-row').forEach(node => {
    node.style.removeProperty('--perf-live-w');
    node.style.removeProperty('--perf-live-h');
    node.style.removeProperty('--perf-live-row-h');
    node.style.removeProperty('--perf-stage-member-w');
    node.style.removeProperty('--perf-stage-member-h');
    node.style.removeProperty('--perf-stage-row-h');
  });
  root.querySelectorAll('.perf-col-body').forEach(node => {
    node.style.removeProperty('--perf-rail-slot-w');
  });
  root.querySelectorAll('.perf-col-side, .perf-yell-row').forEach(node => {
    node.style.removeProperty('transform');
  });
}

function layoutPerfRailSlots() {
  if (tcgMobileSpectacleLayout()) {
    clearPerfMobileInlineLayout();
    return;
  }
  ['perf-col-mine', 'perf-col-opp'].forEach(id => {
    const col = el(id);
    const body = col?.querySelector('.perf-col-body');
    const rail = body?.querySelector('.perf-yell-rail');
    if (body && rail) {
      const slot = Math.min(perfMeasureRailSlotW(rail), Math.max(160, window.innerWidth * 0.44));
      body.style.setProperty('--perf-rail-slot-w', slot + 'px');
    }
  });
}

function perfLiveRowMaxW(body) {
  if (!body) return Math.max(120, window.innerWidth * 0.36);
  const stack = body.querySelector('.perf-card-stack');
  if (stack?.clientWidth > 0) return Math.max(120, stack.clientWidth);
  const bodyW = body.clientWidth;
  const rail = body.querySelector('.perf-yell-rail');
  const bodyGap = parseFloat(getComputedStyle(body).gap) || 24;
  const railW = rail ? perfMeasureRailSlotW(rail) : 400;
  return Math.max(120, bodyW - railW - bodyGap);
}

function layoutPerfLiveRow(row) {
  if (!row) return;
  const cards = row.querySelectorAll('.perf-card.live');
  const count = cards.length;
  row.classList.toggle('perf-live-multi', count >= 2);
  if (tcgMobileSpectacleLayout()) {
    row.style.removeProperty('--perf-live-w');
    row.style.removeProperty('--perf-live-h');
    row.style.removeProperty('--perf-live-row-h');
    row.style.transform = '';
    return;
  }
  if (count < 2) {
    row.style.removeProperty('--perf-live-w');
    row.style.removeProperty('--perf-live-h');
    row.style.removeProperty('--perf-live-row-h');
    row.style.transform = '';
    return;
  }

  requestAnimationFrame(() => {
    const body = row.closest('.perf-col-body');
    const availW = perfLiveRowMaxW(body) - 6;
    const baseW = Math.min(240, Math.max(168, window.innerWidth * 0.26));
    const baseH = baseW * (63 / 88);
    const gap = parseFloat(getComputedStyle(row).gap) || 8;
    const naturalW = count * baseW + (count - 1) * gap;
    let scale = count === 3 ? 0.78 : 0.88;
    if (naturalW * scale > availW) scale = Math.max(0.38, availW / naturalW);
    else if (naturalW > availW) scale = Math.max(0.38, availW / naturalW);
    scale = Math.min(1, scale);
    const cardW = baseW * scale;
    const cardH = baseH * scale;
    const wStr = cardW.toFixed(1) + 'px';
    const hStr = cardH.toFixed(1) + 'px';
    if (row.style.getPropertyValue('--perf-live-w') !== wStr) {
      row.style.setProperty('--perf-live-w', wStr);
      row.style.setProperty('--perf-live-h', hStr);
      row.style.setProperty('--perf-live-row-h', hStr);
    }
  });
}

function layoutPerfStageRow(row) {
  if (!row) return;
  const cards = row.querySelectorAll('.perf-card.member');
  const count = cards.length;
  row.classList.toggle('perf-stage-multi', count >= 3);
  if (tcgMobileSpectacleLayout()) {
    row.style.removeProperty('--perf-stage-member-w');
    row.style.removeProperty('--perf-stage-member-h');
    row.style.removeProperty('--perf-stage-row-h');
    return;
  }
  row.style.removeProperty('--perf-stage-member-w');
  row.style.removeProperty('--perf-stage-member-h');
  row.style.removeProperty('--perf-stage-row-h');
  if (count < 3) return;

  requestAnimationFrame(() => {
    const body = row.closest('.perf-col-body');
    const availW = perfLiveRowMaxW(body) - 6;
    const baseW = Math.min(136, Math.max(100, window.innerWidth * 0.16));
    const baseH = baseW * (88 / 63);
    const gap = parseFloat(getComputedStyle(row).gap) || 8;
    const naturalW = count * baseW + (count - 1) * gap;
    let scale = 0.88;
    if (naturalW * scale > availW) scale = Math.max(0.5, availW / naturalW);
    else if (naturalW > availW) scale = Math.max(0.5, availW / naturalW);
    scale = Math.min(1, scale);
    const cardW = baseW * scale;
    const cardH = baseH * scale;
    row.style.setProperty('--perf-stage-member-w', cardW.toFixed(1) + 'px');
    row.style.setProperty('--perf-stage-member-h', cardH.toFixed(1) + 'px');
    row.style.setProperty('--perf-stage-row-h', cardH.toFixed(1) + 'px');
  });
}

function layoutPerfStageRows() {
  layoutPerfStageRow(el('perf-stage-row'));
  layoutPerfStageRow(el('perf-opp-stage'));
}

/** Keep player label/outcomes left of widening live rows — shift name block left on overlap. */
function layoutPerfColSide(col) {
  if (!col) return;
  const side = col.querySelector('.perf-col-side');
  if (tcgMobileSpectacleLayout()) {
    if (side) side.style.removeProperty('transform');
    return;
  }
  const stack = col.querySelector('.perf-card-stack');
  const liveRow = col.querySelector('.perf-live-row');
  if (!side || !stack) return;

  requestAnimationFrame(() => {
    const stage = col.closest('.perf-stage');
    const stageRect = stage?.getBoundingClientRect();
    const gap = 12;
    const liveCards = liveRow?.querySelectorAll('.perf-card.live') || [];
    const target = liveCards.length ? liveRow : stack;
    const sideRect = side.getBoundingClientRect();
    const targetRect = target.getBoundingClientRect();
    let nextTransform = '';
    if (sideRect.right > targetRect.left - gap) {
      const overlap = sideRect.right - (targetRect.left - gap);
      const stageLeft = (stageRect?.left ?? 0) + 6;
      const maxShift = Math.max(0, sideRect.left - stageLeft);
      const shift = Math.min(overlap, maxShift);
      if (shift > 1) nextTransform = `translateX(-${shift.toFixed(1)}px)`;
    }
    if (side.style.transform !== nextTransform) side.style.transform = nextTransform;
  });
}

function layoutPerfColSides() {
  layoutPerfColSide(el('perf-col-mine'));
  layoutPerfColSide(el('perf-col-opp'));
}

function layoutPerfLiveRows() {
  layoutPerfRailSlots();
  layoutPerfLiveRow(el('perf-mine-lives'));
  layoutPerfLiveRow(el('perf-opp-lives'));
  layoutPerfStageRows();
  layoutPerfYellRail(el('perf-mine-yell')?.closest('.perf-yell-rail'));
  layoutPerfYellRail(el('perf-opp-yell')?.closest('.perf-yell-rail'));
  layoutPerfColSides();
  fitPerfPortraitNames();
  requestAnimationFrame(() => {
    layoutPerfRailSlots();
    layoutPerfLiveRow(el('perf-mine-lives'));
    layoutPerfLiveRow(el('perf-opp-lives'));
    layoutPerfYellRail(el('perf-mine-yell')?.closest('.perf-yell-rail'));
    layoutPerfYellRail(el('perf-opp-yell')?.closest('.perf-yell-rail'));
    layoutPerfColSides();
    fitPerfPortraitNames();
  });
}

function layoutPerfYellStack(yellRow) {
  if (!yellRow) return;
  const chips = [...yellRow.querySelectorAll('.perf-yell-card')];
  const n = chips.length;
  const maxPeek = 5;
  const step = 3;
  chips.forEach((chip, i) => {
    const depthFromTop = n - 1 - i;
    const d = Math.min(depthFromTop, maxPeek);
    chip.style.setProperty('--yell-stack-x', `${-d * step}px`);
    chip.style.setProperty('--yell-stack-y', `${d * step}px`);
    chip.style.setProperty('--yell-stack-scale', String(1 - d * 0.012));
    chip.style.zIndex = String(i + 1);
    chip.classList.toggle('perf-yell-stack-top', depthFromTop === 0);
  });
  let badge = yellRow.querySelector('.perf-yell-stack-count');
  if (n > 1) {
    if (!badge) {
      badge = document.createElement('div');
      badge.className = 'perf-yell-stack-count';
      badge.setAttribute('aria-hidden', 'true');
      yellRow.appendChild(badge);
    }
    badge.textContent = String(n);
    badge.hidden = false;
    badge.style.zIndex = String(n + 5);
  } else if (badge) {
    badge.hidden = true;
  }
}

function layoutPerfYellRail(rail) {
  if (!rail) return;
  const yellRow = rail.querySelector('.perf-yell-row');
  if (!yellRow) return;
  yellRow.classList.remove('perf-yell-many');
  yellRow.style.removeProperty('transform');
  layoutPerfYellStack(yellRow);
}

function perfFillHearts(container, hearts) {
  if (!container) return;
  container.innerHTML = '';
  container.classList.remove('dense');
  if (!hearts?.length) {
    container.textContent = '—';
    return;
  }
  appendHeartStatCounts(container, hearts, { lg: true, field: false });
  container.style.flexDirection = 'row';
  container.style.flexWrap = 'nowrap';
  container.style.alignItems = 'center';
  if (groupHeartsByColor(hearts).length >= 4) container.classList.add('dense');
}

function perfYellBladeParts(ctx, pid) {
  const total = (typeof stageYellBladeFor === 'function')
    ? stageYellBladeFor(ctx.next, pid, ctx.myId)
    : 0;
  const printed = (typeof estimateYellBladePrinted === 'function')
    ? estimateYellBladePrinted(ctx.next, pid)
    : total;
  const estimated = (typeof estimateYellBlade === 'function')
    ? estimateYellBlade(ctx.next, pid)
    : total;
  const bonus = estimated - printed;
  if (bonus) return { total: estimated, printed, bonus };
  return { total, printed: total, bonus: 0 };
}

function perfRenderBladeRow(bladeEl, totalBlade, { pending = false, printed = null, bonus = 0 } = {}) {
  if (!bladeEl) return null;
  bladeEl.hidden = false;
  bladeEl.classList.toggle('perf-blade-pending', pending);
  bladeEl.classList.toggle('perf-blade-active', !pending);
  bladeEl.innerHTML = '';
  bladeEl.appendChild(mkGameIcon('icon_blade.png', 'bicon', 'Blade'));
  const showPrinted = printed != null ? printed : totalBlade;
  const num = document.createElement('span');
  num.className = 'perf-blade-num';
  num.textContent = String(showPrinted);
  bladeEl.appendChild(num);
  if (bonus) {
    const delta = document.createElement('span');
    delta.className = 'perf-member-blade-delta';
    delta.textContent = bonus > 0 ? '+' + bonus : String(bonus);
    bladeEl.appendChild(delta);
  }
  return num;
}

function perfOutcomeLabel(att) {
  if (att.success) return '✓ Live Success';
  if (att.fail) return '✗ Live Failed';
  // Should be rare after perfFinalizeAttemptOutcomes — keep short so it does not
  // look like a truncated "Live Cleared/Failed" banner.
  return '…';
}

/** Index of this turn's Performance Phase header (includes both performers). */
function currentPerformancePhaseLogStart(next) {
  const log = next?.log || [];
  for (let i = log.length - 1; i >= 0; i--) {
    if ((log[i]?.msg || '') === '=== Performance Phase ===') return i;
  }
  for (let i = log.length - 1; i >= 0; i--) {
    if ((log[i]?.msg || '') === '=== LIVE Phase ===') return i + 1;
  }
  return 0;
}

/**
 * Latest per-performer Live Start (or Performance Phase) marker.
 * Used to wait on the 2nd performer's Live Start after the 1st already logged
 * "performed Live!". Do not use this window for round-wide success / judge copy.
 */
function currentPerformanceRoundLogStart(next) {
  const log = next?.log || [];
  for (let i = log.length - 1; i >= 0; i--) {
    const msg = log[i]?.msg || '';
    if (msg === '=== Performance Phase ===' || /^=== Live Start Effects/.test(msg)) return i;
  }
  return currentPerformancePhaseLogStart(next);
}

function playerAttemptedLiveThisRound(next, pid) {
  if (Array.isArray(next?.live_attempt)) {
    return next.live_attempt.includes(pid);
  }
  const lrs = next?.live_round_success;
  if (lrs && typeof lrs === 'object' && Object.keys(lrs).length) {
    return Object.prototype.hasOwnProperty.call(lrs, pid);
  }
  const name = next?.players?.[pid]?.name;
  if (!name) return false;
  const start = currentPerformancePhaseLogStart(next);
  for (let i = start; i < (next?.log || []).length; i++) {
    const msg = next.log[i]?.msg || '';
    if (msg.includes(`${name} is performing Live with`)) return true;
  }
  return false;
}

/** True when this player's performance result is logged for the current Live round. */
function playerHasPerfLogThisRound(next, pid) {
  const name = next?.players?.[pid]?.name;
  if (!name) return false;
  const start = currentPerformancePhaseLogStart(next);
  for (let i = start; i < (next?.log || []).length; i++) {
    const msg = next.log[i]?.msg || '';
    if (!msg.startsWith(name)) continue;
    if (msg.includes(' performed Live! Blades: ')) return true;
    if (msg.includes(' has no valid Live cards')) return true;
  }
  return false;
}

/** Both sides that attempted a Live this round have a performance log line. */
function liveRoundPerfLogsComplete(next) {
  if (!next?.players) return false;
  const attempted = ['p1', 'p2'].filter(pid => playerAttemptedLiveThisRound(next, pid));
  if (!attempted.length) {
    const start = currentPerformancePhaseLogStart(next);
    return (next.log || []).slice(start).some(e => e.msg === 'No Lives played this turn.');
  }
  return attempted.every(pid => playerHasPerfLogThisRound(next, pid));
}

/** Judge / full spectacle replay may run — all perf logs in, no mid-pipeline blocker prompt. */
function liveRoundJudgeReady(next) {
  if (!next) return false;
  if (next.phase === 'live_judge') return true;
  if (!liveRoundPerfLogsComplete(next)) return false;
  // Check Live Success phase before treating its mill/discard prompt as a blocker
  // (Yume Wazurai previously made this false and stalled Performance until refresh).
  if (next.phase === 'live_success_effects') return true;
  const pr = next.pending_prompt;
  if (pr && !PERF_SPECTACLE_DEFERRED_PROMPTS.has(pr.type)
      && !PERF_SPECTACLE_MID_PROMPTS.has(pr.type)
      && !isDeferredLiveSuccessPrompt(next)) {
    return false;
  }
  const start = currentPerformancePhaseLogStart(next);
  return (next.log || []).slice(start).some(e => /^Live Scores: /.test(e.msg || ''));
}

function perfLiveSuccessCountFromLog(next, pid, prev = null) {
  const name = next?.players?.[pid]?.name;
  if (!name) return 0;
  if (!playerAttemptedLiveThisRound(next, pid)) return 0;
  const esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(`^${esc} performed Live! Blades: \\d+ \\| Hearts: \\[[^\\]]*\\] \\| Live success: (\\d+)`);
  const start = prev ? (prev.log?.length || 0) : currentPerformancePhaseLogStart(next);
  const log = (next.log || []).slice(start);
  for (let i = log.length - 1; i >= 0; i--) {
    const m = (log[i].msg || '').match(re);
    if (m) return parseInt(m[1], 10);
  }
  return 0;
}

function perfLiveFailCountFromLog(next, pid, prev = null) {
  const name = next?.players?.[pid]?.name;
  if (!name) return 0;
  if (!playerAttemptedLiveThisRound(next, pid)) return 0;
  const esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(
    `^${esc} performed Live! Blades: \\d+ \\| Hearts: \\[[^\\]]*\\] \\| Live success: \\d+ \\| Failed: (\\d+)`
  );
  const start = prev ? (prev.log?.length || 0) : currentPerformancePhaseLogStart(next);
  const log = (next.log || []).slice(start);
  for (let i = log.length - 1; i >= 0; i--) {
    const m = (log[i].msg || '').match(re);
    if (m) return parseInt(m[1], 10);
  }
  return 0;
}

/** Once the performed-Live log exists, classify any still-pending attempts. */
function perfFinalizeAttemptOutcomes(attempts, next, pid, prev = null) {
  if (!attempts?.length) return attempts;
  const logOk = perfLiveSuccessCountFromLog(next, pid, prev);
  let okNeed = Math.max(0, logOk - attempts.filter(a => a.success).length);
  for (const a of attempts) {
    if (okNeed <= 0) break;
    if (!a.success) {
      a.success = true;
      a.fail = false;
      okNeed--;
    }
  }
  const logFail = perfLiveFailCountFromLog(next, pid, prev);
  let failNeed = Math.max(0, logFail - attempts.filter(a => a.fail).length);
  for (const a of attempts) {
    if (failNeed <= 0) break;
    if (!a.success && !a.fail) {
      a.fail = true;
      failNeed--;
    }
  }
  // Spectators / deferred WR flights: results are known from the log even when the
  // card iid is not yet present in waiting_room on the presentation board.
  if (playerHasPerfLogThisRound(next, pid)) {
    for (const a of attempts) {
      if (!a.success && !a.fail) a.fail = true;
    }
  }
  return attempts;
}

function perfLivePerfSuccessIds(next, pid) {
  const direct = next?.live_perf_success?.[pid];
  // An empty array is authoritative too: the player attempted Live, but none
  // of their Live cards succeeded. Require the matching round result so the
  // other player's initialized-but-not-yet-resolved [] is not classified early.
  const directRoundKnown = Object.prototype.hasOwnProperty.call(next?.live_round_success || {}, pid);
  if (Array.isArray(direct) && (direct.length > 0 || directRoundKnown)) return new Set(direct);
  if (isLiveSetPhase(next?.phase)) return null;
  const snap = next?._live_perf_snapshot?.[pid];
  const snapRoundKnown = Object.prototype.hasOwnProperty.call(next?._live_round_success_snapshot || {}, pid);
  if (Array.isArray(snap) && (snap.length > 0 || snapRoundKnown)) return new Set(snap);
  return null;
}

/** Overall Live round cleared (every Live card passed hearts). */
function playerLiveRoundSucceeded(next, pid) {
  if (isLiveSetPhase(next?.phase)) {
    if (next?.live_round_success && pid in next.live_round_success) {
      return !!next.live_round_success[pid];
    }
    return false;
  }
  const perfYellPhases = ['live_performance_first', 'live_performance_second'];
  if (perfYellPhases.includes(next?.phase ?? '')) {
    const snap = next?._live_round_success_snapshot;
    if (snap && pid in snap) return !!snap[pid];
    return false;
  }
  if (next?.live_round_success && pid in next.live_round_success) {
    if (playerHasPerfLogThisRound(next, pid)
        || next.phase === 'live_judge'
        || next.live_show?.stage === 'judge'
        || next.live_show?.stage === 'outcomes'
        || liveRoundPerfLogsComplete(next)) {
      return !!next.live_round_success[pid];
    }
    return false;
  }
  const snap = next?._live_round_success_snapshot;
  if (snap && pid in snap) return !!snap[pid];
  if (!playerAttemptedLiveThisRound(next, pid)) return false;
  const name = next?.players?.[pid]?.name;
  if (!name) return false;
  const esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(
    `^${esc} performed Live! Blades: \\d+ \\| Hearts: \\[[^\\]]*\\] \\| Live success: (\\d+) \\| Failed: (\\d+)(?: \\| Round: failed \\(not all Lives succeeded\\))?`
  );
  const start = currentPerformancePhaseLogStart(next);
  for (let i = (next?.log || []).length - 1; i >= start; i--) {
    const msg = next.log[i].msg || '';
    const m = msg.match(re);
    if (!m) continue;
    if (/Round: failed \(not all Lives succeeded\)/.test(msg)) return false;
    const ok = parseInt(m[1], 10);
    const fail = parseInt(m[2], 10);
    return ok > 0 && fail === 0;
  }
  return false;
}

function playerClearedLiveThisRound(next, pid) {
  return playerLiveRoundSucceeded(next, pid);
}

function bothPlayersClearedLiveThisRound(next) {
  return playerClearedLiveThisRound(next, 'p1') && playerClearedLiveThisRound(next, 'p2');
}

function perfSucceededLiveIids(next, pid, beforeZone) {
  const perfOkIds = perfLivePerfSuccessIds(next, pid);
  if (perfOkIds instanceof Set) return perfOkIds;

  const beforeLive = (beforeZone || []).filter(c => isLiveTypeCard(c));
  const liveIds = new Set((next.players?.[pid]?.live_zone || []).map(c => c.instance_id));
  const successLiveIds = new Set((next.players?.[pid]?.success_lives || []).map(c => c.instance_id));
  const fromState = new Set();
  beforeLive.forEach(c => {
    const iid = c.instance_id;
    if (!iid) return;
    if (successLiveIds.has(iid) || liveIds.has(iid)) fromState.add(iid);
  });

  const logOk = perfLiveSuccessCountFromLog(next, pid);
  if (logOk > 0) {
    let assigned = fromState.size;
    for (const c of beforeLive) {
      if (fromState.has(c.instance_id)) continue;
      if (assigned < logOk) {
        fromState.add(c.instance_id);
        assigned++;
      }
    }
    if (fromState.size) return fromState;
  }
  if (fromState.size && playerLiveRoundSucceeded(next, pid)) return fromState;

  if (!playerLiveRoundSucceeded(next, pid)) return new Set();
  const succeeded = new Set(fromState);
  beforeLive.forEach(c => {
    if (liveIds.has(c.instance_id) || successLiveIds.has(c.instance_id)) succeeded.add(c.instance_id);
  });
  if (logOk <= 0) return succeeded;
  let assigned = succeeded.size;
  for (const c of beforeLive) {
    if (succeeded.has(c.instance_id)) continue;
    if (assigned < logOk) {
      succeeded.add(c.instance_id);
      assigned++;
    }
  }
  return succeeded;
}

function perfResolveLiveAttemptCard(perfPrev, next, pid, c) {
  let raw = c;
  if (!raw?.card_no || raw.card_no === '?' || raw.score == null) {
    const revealed = perfFindRevealedLiveMeta(next, pid, c.instance_id)
      || perfFindRevealedLiveMeta(perfPrev, pid, c.instance_id);
    if (revealed) raw = { ...c, ...revealed };
  }
  const card = enrichCard({ ...raw, revealed: true });
  card.revealed = true;
  return card;
}

function perfLiveAttempts(prev, next, pid) {
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  const before = perfMergedLiveZone(perfPrev, next, pid);
  const authoritativeSuccessIds = perfLivePerfSuccessIds(next, pid);
  const succeededIds = perfSucceededLiveIids(next, pid, before);
  const hasAuthoritativeResults = authoritativeSuccessIds instanceof Set;
  const wrIds = new Set((next.players?.[pid]?.waiting_room || []).map(c => c.instance_id));
  const seen = new Set();
  const attempts = [];

  const pushAttempt = (raw, succeededOverride = null) => {
    const iid = raw?.instance_id || '';
    if (!iid || seen.has(iid)) return;
    if (!isPerfSpectacleLiveSlotCard(raw, next, pid)) {
      const meta = perfFindRevealedLiveMeta(next, pid, iid);
      if (!isLiveTypeCard(meta) && !isLiveTypeCard(raw)) return;
    }
    seen.add(iid);
    const card = perfResolveLiveAttemptCard(perfPrev, next, pid, raw);
    if (!isLiveTypeCard(card)) return;
    const inSuccessZone = (next.players?.[pid]?.success_lives || [])
      .some(c => c.instance_id === iid);
    const stillInLive = (next.players?.[pid]?.live_zone || [])
      .some(c => c.instance_id === iid);
    const succeeded = succeededOverride !== null
      ? succeededOverride
      : (succeededIds.has(iid) || inSuccessZone);
    attempts.push({
      card,
      success: succeeded,
      // Prefer WR, but also treat as fail once results are logged and the card
      // is no longer a living success (covers spectator / deferred WR boards).
      fail: !succeeded && (wrIds.has(iid)
        || hasAuthoritativeResults
        || (playerHasPerfLogThisRound(next, pid) && !stillInLive && !inSuccessZone)),
    });
  };

  before.forEach(c => {
    if (!isPerfSpectacleLiveSlotCard(c, next, pid)) return;
    pushAttempt(c);
  });
  if (!attempts.length || (playerHasPerfLogThisRound(next, pid)
      && attempts.length < (perfLiveSuccessCountFromLog(next, pid, prev)
        + perfLiveFailCountFromLog(next, pid, prev)))) {
    collectPerfRoundLiveCards(next, pid, prev, inferLiveShowTurn(prev, next)).forEach(c => {
      pushAttempt(c);
    });
  }
  for (const iid of succeededIds) {
    if (seen.has(iid)) continue;
    pushAttempt(perfLookupLiveAttemptCard(perfPrev, next, pid, iid), true);
  }
  const logOk = perfLiveSuccessCountFromLog(next, pid);
  if (logOk > attempts.filter(a => a.success).length) {
    before.forEach(c => {
      if (attempts.filter(a => a.success).length >= logOk) return;
      if (!seen.has(c.instance_id)) pushAttempt(c, true);
    });
  }
  const snapIds = next?._live_perf_snapshot?.[pid];
  if (snapIds?.length) {
    snapIds.forEach(iid => {
      if (!iid || seen.has(iid)) return;
      pushAttempt(perfLookupLiveAttemptCard(perfPrev, next, pid, iid));
    });
  }

  perfFinalizeAttemptOutcomes(attempts, next, pid, prev);

  if (TCG_DEBUG.on && TCG_DEBUG.cats.has('live')) {
    TCG_DEBUG.log('live', `attempts ${pid}`, attempts.map(a => ({
      card: a.card?.name_en || a.card?.name,
      ok: a.success,
      fail: a.fail,
      score: a.card?.score,
    })));
  }
  return attempts;
}

function perfCardSuccessScore(attempts) {
  return (attempts || []).filter(a => a.success).reduce((s, a) => {
    const c = enrichCard(a.card);
    return s + (Number(c?.score) || 0) + Number(c?.live_score_bonus || 0);
  }, 0);
}

/** True when Yell-dependent Live Score bonuses should still apply (Performance or post-Live carryover). */
function perfHasYellJudgeContext(s) {
  if (['live_performance_first', 'live_performance_second', 'live_success_effects', 'live_judge'].includes(s?.phase)) {
    return true;
  }
  return !!(s?._live_round_success_snapshot || s?._yell_reveal_snapshot || s?._yell_blade_snapshot);
}

function liveCardsHaveDrawPerYellDraw(liveCards) {
  // Kept for callers; Yell draw icons always apply (not gated on Live continuous).
  return true;
}

/** Live Score modifiers on stage (matches server getLiveScoreBonus when judge log unavailable). */
function perfLiveScoreBonusForPlayer(ctx, pid) {
  if (!playerLiveRoundSucceeded(ctx.next, pid)) return 0;
  const board = ctx?.next?.stage_board;
  const side = pid === ctx.myId ? board?.mine : board?.opp;
  const fromBoard = Number(side?.live_score_bonus ?? 0);
  if (fromBoard > 0) return fromBoard;
  return computeLiveScoreStageBonus(ctx.next, pid, { yellContext: perfHasYellJudgeContext(ctx.next) });
}

function perfJudgeScoresFromLog(next, myId) {
  if (!bothPlayersClearedLiveThisRound(next)) return null;
  const start = currentPerformancePhaseLogStart(next);
  for (let i = (next?.log || []).length - 1; i >= start; i--) {
    const m = (next.log[i].msg || '').match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)/);
    if (!m) continue;
    const [, n1, s1, n2, s2] = m;
    const sc1 = parseInt(s1, 10);
    const sc2 = parseInt(s2, 10);
    const myIsN1 = playerNameMatches(n1, next, myId);
    return { my: myIsN1 ? sc1 : sc2, opp: myIsN1 ? sc2 : sc1 };
  }
  return null;
}

/** Authoritative judge totals — prefer server log, else card scores + stage_board bonus. */
function perfJudgeTotals(ctx) {
  const fromLog = perfJudgeScoresFromLog(ctx.next, ctx.myId);
  const cardMy = perfCardSuccessScore(ctx.mineAttempts);
  const cardOpp = perfCardSuccessScore(ctx.oppAttempts);
  if (fromLog) {
    return {
      my: fromLog.my,
      opp: fromLog.opp,
      cardMy,
      cardOpp,
      bonusMy: Math.max(0, fromLog.my - cardMy),
      bonusOpp: Math.max(0, fromLog.opp - cardOpp),
      fromLog: true,
    };
  }
  const bonusMy = perfLiveScoreBonusForPlayer(ctx, ctx.myId);
  const bonusOpp = perfLiveScoreBonusForPlayer(ctx, ctx.oppId);
  return {
    my: cardMy + bonusMy,
    opp: cardOpp + bonusOpp,
    cardMy,
    cardOpp,
    bonusMy,
    bonusOpp,
    fromLog: false,
  };
}

function perfSuccessScore(attempts) {
  return perfCardSuccessScore(attempts);
}

function perfBothSucceeded(ctx) {
  return playerClearedLiveInCtx(ctx, ctx.myId) && playerClearedLiveInCtx(ctx, ctx.oppId);
}

function playerClearedLiveInCtx(ctx, pid) {
  return playerLiveRoundSucceeded(ctx.next, pid);
}

function perfLookupLiveAttemptCard(perfPrev, next, pid, instanceId) {
  const merged = perfMergedLiveZone(perfPrev, next, pid);
  const pools = [
    ...merged,
    ...(next?.players?.[pid]?.live_zone || []),
    ...(next?.players?.[pid]?.success_lives || []),
    ...(next?.players?.[pid]?.waiting_room || []),
  ];
  for (const c of pools) {
    if ((c?.instance_id || '') === instanceId) return c;
  }
  const meta = perfFindRevealedLiveMeta(next, pid, instanceId);
  return meta || { instance_id: instanceId };
}

function perfTieSuccessLiveVerdict(ctx) {
  const myBefore = (ctx.prev?.players?.[ctx.myId]?.success_lives || []).length;
  const oppBefore = (ctx.prev?.players?.[ctx.oppId]?.success_lives || []).length;
  const myCapped = myBefore >= 2;
  const oppCapped = oppBefore >= 2;
  if (myCapped && oppCapped) {
    return { text: t('splash.liveJudgeTieCappedBoth'), cls: 'tie' };
  }
  if (myCapped) {
    return { text: t('splash.liveJudgeTieOppEarns'), cls: 'tie' };
  }
  if (oppCapped) {
    return { text: t('splash.liveJudgeTieYouEarns'), cls: 'tie' };
  }
  return { text: t('splash.liveJudgeTieBothSucceed'), cls: 'tie' };
}

function perfIsObserverView() {
  return !!G.isSpectator
    || (typeof isReplayViewing === 'function' && isReplayViewing());
}

function perfBottomSeatName(ctx, fallback = 'You') {
  const name = String(ctx?.me?.name || '').trim();
  if (perfIsObserverView()) return name || fallback;
  if (typeof t === 'function') {
    const you = t('game.you');
    if (you) return you;
  }
  return 'You';
}

function perfTopSeatName(ctx, fallback = 'Opponent') {
  return String(ctx?.opp?.name || '').trim() || fallback;
}

function perfWinsLiveLine(ctx, bottomSeatWins) {
  if (bottomSeatWins) {
    if (perfIsObserverView()) {
      return t('splash.liveJudgeNamedWin', { name: perfBottomSeatName(ctx, 'Player') });
    }
    return t('splash.liveJudgeYouWin');
  }
  if (perfIsObserverView()) {
    return t('splash.liveJudgeNamedWin', { name: perfTopSeatName(ctx) });
  }
  return t('splash.liveJudgeOppWin');
}

function perfLosesLiveLine(ctx) {
  if (perfIsObserverView()) {
    return t('splash.namedLosesLive', { name: perfBottomSeatName(ctx, 'Player') });
  }
  return t('splash.youLoseLive');
}

function perfJudgeVerdict(ctx) {
  const mineOk = playerClearedLiveInCtx(ctx, ctx.myId);
  const oppOk = playerClearedLiveInCtx(ctx, ctx.oppId);
  const { my: myScore, opp: oppScore, bonusMy, bonusOpp } = perfJudgeTotals(ctx);
  const modifierNote = (bonusMy > 0 || bonusOpp > 0)
    ? t('splash.liveScoreModifiersNote')
    : '';
  if (mineOk && oppOk) {
    if (myScore > oppScore) return { text: perfWinsLiveLine(ctx, true) + modifierNote, cls: 'win' };
    if (oppScore > myScore) return { text: perfWinsLiveLine(ctx, false) + modifierNote, cls: 'lose' };
    const tieVerdict = perfTieSuccessLiveVerdict(ctx);
    return { text: tieVerdict.text + modifierNote, cls: tieVerdict.cls };
  }
  if (mineOk) {
    if (playerAttemptedLiveThisRound(ctx.next, ctx.oppId)
        && !playerHasPerfLogThisRound(ctx.next, ctx.oppId)) {
      return { text: '', cls: 'tie' };
    }
    return { text: perfWinsLiveLine(ctx, true), cls: 'win' };
  }
  if (oppOk) {
    if (!ctx.mineAttempts.length) {
      return { text: perfWinsLiveLine(ctx, false), cls: 'lose' };
    }
    return { text: perfLosesLiveLine(ctx), cls: 'lose' };
  }
  return { text: t('splash.nobodyClearsLive'), cls: 'tie' };
}

function perfMkCardScoreBadge(cardOrScore, opts = {}) {
  const card = (cardOrScore && typeof cardOrScore === 'object') ? enrichCard(cardOrScore) : null;
  const info = card
    ? liveCardScoreInfo(card, opts)
    : { base: Number(cardOrScore || 0), effective: Number(cardOrScore || 0), bonus: 0, cardBonus: 0, extraBonus: 0 };
  const wrap = document.createElement('div');
  wrap.className = 'perf-card-score';
  wrap.appendChild(mkGameIcon('sp_score.png', 'ticon', 'Score'));
  const val = document.createElement('span');
  val.className = 'perf-card-score-val';
  val.textContent = String(info.base);
  wrap.appendChild(val);
  if (info.bonus > 0) {
    const bonus = document.createElement('span');
    bonus.className = 'perf-card-score-bonus';
    bonus.textContent = '+' + info.bonus;
    wrap.appendChild(bonus);
    const tip = [`Printed ${info.base}`];
    if (info.cardBonus > 0) tip.push(`${info.cardBonus} from card effects`);
    if (info.extraBonus > 0) tip.push(`${info.extraBonus} from Live Score modifiers`);
    wrap.title = tip.join(' + ');
  }
  return wrap;
}

/** Yellow sp_score +N — one badge on the live row (adds to total judge score, not per Live). */
function perfMkYellScoreTotalBadge(amount) {
  const wrap = document.createElement('div');
  wrap.className = 'perf-card-score perf-yell-score-total';
  wrap.title = 'Adds to your total Live performance score';
  wrap.appendChild(mkGameIcon('sp_score.png', 'ticon', 'Yell score'));
  const bonus = document.createElement('span');
  bonus.className = 'perf-card-score-bonus';
  bonus.textContent = '+' + amount;
  wrap.appendChild(bonus);
  return wrap;
}

function perfResetYellEffectAccumulators() {
  G._perfYellScoreAccum = { p1: 0, p2: 0 };
  G._perfYellDrawPending = { p1: 0, p2: 0 };
}

function perfClearYellScoreTotalBadges() {
  document.querySelectorAll('.perf-yell-score-total').forEach(n => n.remove());
}

function perfClearYellDrawPendingBadges() {
  document.querySelectorAll('.perf-yell-draw-pending').forEach(n => n.remove());
}

async function perfApplyYellScoreBonus(ctx, pid, addAmount, { pace = 1, animate = true } = {}) {
  const n = Number(addAmount) || 0;
  if (n <= 0) return;
  const row = el(pid === ctx.myId ? 'perf-mine-lives' : 'perf-opp-lives');
  if (!row) return;
  if (!G._perfYellScoreAccum) perfResetYellEffectAccumulators();
  G._perfYellScoreAccum[pid] = (G._perfYellScoreAccum[pid] || 0) + n;
  const total = G._perfYellScoreAccum[pid];
  let badge = row.querySelector('.perf-yell-score-total');
  if (!badge) {
    badge = perfMkYellScoreTotalBadge(total);
    row.appendChild(badge);
  } else {
    const bonusEl = badge.querySelector('.perf-card-score-bonus');
    if (bonusEl) bonusEl.textContent = '+' + total;
  }
  if (animate) {
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    badge.classList.remove('show', 'punch');
    requestAnimationFrame(() => {
      badge.classList.add('show');
      if (!reduced) badge.classList.add('punch');
      sfxPlayCard('card_place', { volume: 0.24 });
    });
    await perfSleepYell(reduced ? 80 : 220, pace);
  } else {
    badge.classList.add('show');
  }
}

function perfBumpYellDrawPending(deckEl, pid, addAmount, { animate = true } = {}) {
  const n = Number(addAmount) || 0;
  if (n <= 0 || !deckEl) return;
  if (!G._perfYellDrawPending) perfResetYellEffectAccumulators();
  G._perfYellDrawPending[pid] = (G._perfYellDrawPending[pid] || 0) + n;
  perfPaintYellDrawPendingBadge(deckEl, G._perfYellDrawPending[pid], { animate });
}

/** Instant / restore paints must SET the draw total — bumping after a prior paint doubles (#178). */
function perfSetYellDrawPending(deckEl, pid, total, { animate = true } = {}) {
  if (!deckEl) return;
  if (!G._perfYellDrawPending) perfResetYellEffectAccumulators();
  const n = Math.max(0, Number(total) || 0);
  G._perfYellDrawPending[pid] = n;
  if (n <= 0) {
    deckEl.querySelectorAll('.perf-yell-draw-pending').forEach((node) => node.remove());
    return;
  }
  perfPaintYellDrawPendingBadge(deckEl, n, { animate });
}

function perfPaintYellDrawPendingBadge(deckEl, total, { animate = true } = {}) {
  const n = Math.max(0, Number(total) || 0);
  if (n <= 0 || !deckEl) return;
  let badge = deckEl.querySelector('.perf-yell-draw-pending');
  if (!badge) {
    badge = document.createElement('div');
    badge.className = 'perf-yell-draw-pending';
    deckEl.appendChild(badge);
  }
  badge.replaceChildren();
  badge.appendChild(mkGameIcon('sp_draw.png', 'ticon', 'Yell draw'));
  const val = document.createElement('span');
  val.className = 'perf-yell-draw-val';
  val.textContent = '+' + n;
  badge.appendChild(val);
  if (animate) {
    badge.classList.remove('show', 'punch');
    requestAnimationFrame(() => {
      badge.classList.add('show');
      if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        badge.classList.add('punch');
      }
      sfxPlayCard('card_place', { volume: 0.22 });
    });
  } else {
    badge.classList.add('show');
  }
}

/** Stage-wide Live Score bonus on the last successful Live card badge for this player. */
function perfLiveCardBadgeExtraBonus(ctx, pid, successIndex, successCount) {
  if (successIndex !== successCount - 1) return 0;
  return perfLiveScoreBonusForPlayer(ctx, pid);
}

function perfClearLiveCardScores() {
  document.querySelectorAll('.perf-card-score').forEach(n => n.remove());
}

function perfClearJudgeUi() {
  perfClearLiveCardScores();
  el('perf-judge-fx-layer') && (el('perf-judge-fx-layer').innerHTML = '');
  el('perf-judge-title')?.setAttribute('hidden', '');
  el('perf-judge-title')?.classList.remove('show');
  el('perf-judge-duel')?.setAttribute('hidden', '');
  el('perf-judge-duel')?.classList.remove('show');
  const solo = el('perf-judge-solo');
  if (solo) {
    solo.hidden = true;
    solo.classList.remove('show', 'win', 'lose', 'tie');
    solo.textContent = '';
  }
  const verdictEl = el('perf-verdict');
  if (verdictEl) {
    verdictEl.textContent = '';
    verdictEl.className = 'perf-verdict';
  }
}

function perfClearYellUi() {
  perfClearYellScoreTotalBadges();
  perfClearYellDrawPendingBadges();
  ['perf-mine-yell', 'perf-opp-yell'].forEach(id => {
    const row = el(id);
    if (!row) return;
    row.innerHTML = '';
    row.style.transform = '';
    row.classList.remove('perf-yell-many');
  });
  ['perf-mine-outcomes', 'perf-opp-outcomes'].forEach(id => {
    const node = el(id);
    if (node) node.innerHTML = '';
  });
}

function perfClearHeartsBladeUi() {
  ['perf-mine-hearts', 'perf-opp-hearts'].forEach(id => {
    const node = el(id);
    if (!node) return;
    node.innerHTML = '';
    node.textContent = '';
    node.classList.remove('dense');
  });
  ['perf-mine-blade', 'perf-opp-blade'].forEach(id => {
    const node = el(id);
    if (!node) return;
    node.hidden = true;
    node.innerHTML = '';
    node.classList.remove('perf-blade-pending', 'perf-blade-active');
  });
}

function perfLiveCardEl(ctx, pid, iid) {
  const rowId = pid === ctx.myId ? 'perf-mine-lives' : 'perf-opp-lives';
  return el(rowId)?.querySelector(`.perf-card.live[data-iid="${CSS.escape(iid)}"]`) || null;
}

function perfApplyLiveCardScores(ctx, { show = true, animate = false } = {}) {
  perfClearLiveCardScores();
  const attach = (pid, attempts) => {
    const successes = attempts.filter(a => a.success);
    successes.forEach((att, i) => {
      const cardEl = perfLiveCardEl(ctx, pid, att.card.instance_id);
      if (!cardEl) return;
      const extraBonus = perfLiveCardBadgeExtraBonus(ctx, pid, i, successes.length);
      const badge = perfMkCardScoreBadge(att.card, { extraBonus });
      cardEl.appendChild(badge);
      if (show) {
        if (animate) {
          setTimeout(() => badge.classList.add('show'), i * 140);
        } else {
          badge.classList.add('show');
        }
      }
    });
  };
  attach(ctx.myId, ctx.mineAttempts);
  attach(ctx.oppId, ctx.oppAttempts);
  requestAnimationFrame(() => layoutPerfLiveRows());
}

async function perfAnimateCount(el, from, to, ms = 420) {
  if (!el) return;
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduced || from === to) {
    el.textContent = String(to);
    return;
  }
  const start = performance.now();
  await new Promise(resolve => {
    const tick = now => {
      const t = Math.min(1, (now - start) / ms);
      const eased = 1 - Math.pow(1 - t, 3);
      el.textContent = String(Math.round(from + (to - from) * eased));
      if (t < 1) requestAnimationFrame(tick);
      else {
        el.classList.add('tick');
        sfxPerf('skill_tick', 0.3);
        setTimeout(() => el.classList.remove('tick'), 180);
        resolve();
      }
    };
    requestAnimationFrame(tick);
  });
}

async function perfFlyScoreBadges(sources, targetEl, duration = 340) {
  if (!targetEl || !sources.length) return;
  const tr = targetEl.getBoundingClientRect();
  const tx = tr.left + tr.width / 2;
  const ty = tr.top + tr.height / 2;
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduced) {
    sources.forEach(s => { s.style.opacity = '0'; });
    return;
  }
  const flies = sources.map(src => {
    const sr = src.getBoundingClientRect();
    const fly = src.cloneNode(true);
    fly.classList.add('perf-score-fly');
    fly.style.left = `${sr.left}px`;
    fly.style.top = `${sr.top}px`;
    fly.style.width = `${sr.width}px`;
    fly.style.height = `${sr.height}px`;
    perfAppendViewportFlight(fly);
    src.style.opacity = '0';
    const dx = tx - (sr.left + sr.width / 2);
    const dy = ty - (sr.top + sr.height / 2);
    requestAnimationFrame(() => {
      fly.style.transform = `translate(${dx}px, ${dy}px) scale(0.55)`;
      fly.style.opacity = '0.9';
    });
    return fly;
  });
  await perfSleep(duration);
  flies.forEach(f => f.remove());
}

function perfJudgeSoloLine(ctx) {
  const verdict = perfJudgeVerdict(ctx);
  const mineOk = playerClearedLiveInCtx(ctx, ctx.myId);
  const oppOk = playerClearedLiveInCtx(ctx, ctx.oppId);
  if (mineOk && !oppOk) return { text: perfWinsLiveLine(ctx, true), cls: 'win' };
  if (oppOk && !mineOk) return { text: verdict.text, cls: 'lose' };
  if (verdict.cls === 'win') return { text: perfWinsLiveLine(ctx, true), cls: 'win' };
  if (verdict.cls === 'lose') return { text: verdict.text, cls: 'lose' };
  return { text: verdict.text, cls: verdict.cls };
}

function bumpLiveShowRunnerEpoch() {
  G._liveShowRunnerEpoch = (G._liveShowRunnerEpoch || 0) + 1;
  // Invalidate in-flight heart flies so they cannot land on a later tab-restore paint.
  G._perfHeartFlyEpoch = (G._perfHeartFlyEpoch || 0) + 1;
  return G._liveShowRunnerEpoch;
}

function perfCloseSpectacle() {
  // Invalidate in-flight heart/yell flies before clearing panels — otherwise async
  // landings after close/reopen double heart counts (issue #135 / tab catch-up).
  const wasActive = !!G._perfSpectacleActive;
  if (wasActive) {
    G._perfHeartFlyEpoch = (G._perfHeartFlyEpoch || 0) + 1;
  }
  // Preserve an existing abort latch. Calling the abort hook below always flips
  // the flag on — without this, tab/softlock aborts cleared the latch and
  // in-flight yell/heart flies resumed over a visible playmat.
  const keepAborted = !!G._perfSpectacleAborted;
  G._perfSpectacleAbort?.();
  G._perfSpectacleAbort = null;
  G._perfSpectacleAborted = keepAborted;
  G._perfCtx = null;
  G._perfLiveReveal = null;
  G._perfSpectaclePhase = 'closed';
  G._perfSpectacleActive = false;
  G._skipJudgeOverlay = false;
  // Keep _perfYellShownIids across close→reopen within the same round recovery;
  // cleared when a new spectacle starts (runPerformanceSpectacle).
  clearTimeout(G._liveJudgeOverlayTimer);
  G._liveJudgeOverlayTimer = null;
  G._liveJudgeOverlayHold = false;
  G._liveJudgeScores = null;
  const ljo = el('live-judge-overlay');
  if (ljo) {
    ljo.classList.remove('show');
    ljo.hidden = true;
  }
  setJudgeHint('', '');
  if (G._perfLiveRowResize) {
    window.removeEventListener('resize', G._perfLiveRowResize);
    G._perfLiveRowResize = null;
  }
  document.body.classList.remove('perf-spectacle-active');
  sweepStaleLiveStorageFlipDom(G.gameState, G.playerId, { keepOwedExits: true });
  const root = el('perf-spectacle');
  if (root) {
    root.classList.remove('show');
    root.hidden = true;
  }
  el('perf-splash')?.classList.remove('show', 'live-start', 'heart-check');
  if (typeof perfClearHeartCheckHold === 'function') perfClearHeartCheckHold();
  el('perf-judge-panel')?.classList.remove('show');
  el('perf-judge-panel')?.setAttribute('hidden', '');
  perfClearJudgeUi();
  perfClearYellUi();
  perfClearHeartsBladeUi();
  G._perfYellScoreAccum = null;
  G._perfYellDrawPending = null;
  el('perf-fx-toast')?.classList.remove('show');
  el('perf-col-mine')?.classList.remove('in');
  el('perf-col-opp')?.classList.remove('in');
  document.querySelectorAll('.perf-yell-flying, .perf-heart-fly, .perf-score-fly').forEach(n => n.remove());
  ['perf-stage-row', 'perf-opp-stage', 'perf-mine-deck', 'perf-opp-deck',
    'perf-mine-lives', 'perf-opp-lives', 'perf-mine-outcomes', 'perf-opp-outcomes'].forEach(id => {
    const node = el(id);
    if (node) node.innerHTML = '';
  });
  if (G.playerId && G.gameState) {
    updateOpponentSkillWaitBanner(G.gameState, G.playerId);
  }
}

function perfOpenSpectacle() {
  // Refuse to paint Live chrome over auth/hub/menu after a cancelled reconnect.
  if (typeof isPresentationSuperseded === 'function' && isPresentationSuperseded()) return;
  const activeId = document.querySelector('.screen.active')?.id;
  if (activeId && activeId !== 'screen-game') return;
  const root = el('perf-spectacle');
  if (!root) return;
  // Intentional open clears a prior tab/abort latch so the new climb can run.
  G._perfSpectacleAborted = false;
  G._perfSpectacleActive = true;
  G._skipJudgeOverlay = true;
  document.body.classList.add('perf-spectacle-active');
  root.hidden = false;
  root.classList.add('show');
  el('opp-skill-wait')?.classList.remove('show');
  if (el('opp-skill-wait')) el('opp-skill-wait').hidden = true;
  if (!G._perfLiveRowResize) {
    G._perfLiveRowResize = () => { if (G._perfSpectacleActive) layoutPerfLiveRows(); };
    window.addEventListener('resize', G._perfLiveRowResize);
  }
  if (tcgMobileSpectacleLayout()) clearPerfMobileInlineLayout();
}

/** True when Live presentation must stop (left game screen / auth abort / softlock recovery). */
function liveShowPresentationCancelled() {
  if (typeof isPresentationSuperseded === 'function' && isPresentationSuperseded()) return true;
  if (G._perfSpectacleAborted) return true;
  const activeId = document.querySelector('.screen.active')?.id;
  if (activeId && activeId !== 'screen-game') return true;
  return false;
}

function perfBuildContext(prev, next, myId) {
  const yellReveal = perfYellRevealFor(next);
  const nextForPerf = mergePerfYellRevealState(next, yellReveal);
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  return {
    prev, next: nextForPerf, myId, oppId,
    key: `${next.seq}:${next.turn}:${next.phase}`,
    me: nextForPerf.players[myId],
    opp: nextForPerf.players[oppId],
    mineAttempts: perfLiveAttempts(prev, nextForPerf, myId),
    oppAttempts: perfLiveAttempts(prev, nextForPerf, oppId),
  };
}

function perfFirstPlayerId(ctx) {
  return ctx?.next?.first_player || ctx?.prev?.first_player || 'p1';
}

function perfSecondPlayerId(ctx) {
  const first = perfFirstPlayerId(ctx);
  return first === 'p1' ? 'p2' : 'p1';
}

function perfSecondPlayerHasYellCards(ctx) {
  const pid = perfSecondPlayerId(ctx);
  if ((ctx?.next?.yell_reveal?.[pid]?.length || 0) > 0) return true;
  return estimateYellBlade(ctx?.next, pid) > 0;
}

function perfFirstPlayerHasYellCards(ctx) {
  const pid = perfFirstPlayerId(ctx);
  if ((ctx?.next?.yell_reveal?.[pid]?.length || 0) > 0) return true;
  return estimateYellBlade(ctx?.next, pid) > 0;
}

function perfLiveZoneCards(state, pid) {
  return (state?.players?.[pid]?.live_zone || []).filter(c =>
    isLiveTypeCard(c) || isRedactedLiveZoneCard(c));
}

function perfCacheLiveReveal(state) {
  if (!state?.players) return;
  G._perfLiveReveal = G._perfLiveReveal || {};
  for (const pid of ['p1', 'p2']) {
    for (const c of perfLiveZoneCards(state, pid)) {
      const key = liveCardIidKey(c.instance_id);
      if (key && c.card_no && c.card_no !== '?') {
        G._perfLiveReveal[`${pid}:${key}`] = c;
      }
    }
  }
}

function perfFindRevealedLiveMeta(state, pid, instanceId) {
  const want = liveCardIidKey(instanceId);
  if (!state?.players?.[pid] || !want) return null;
  const cached = G._perfLiveReveal?.[`${pid}:${want}`];
  if (cached?.card_no && cached.card_no !== '?') return cached;
  const p = state.players[pid];
  const pools = [p.live_zone, p.success_lives, p.waiting_room];
  for (const pool of pools) {
    for (const c of pool || []) {
      if (sameLiveIid(c.instance_id, want) && c.card_no && c.card_no !== '?') return c;
    }
  }
  const yellIds = new Set((perfYellRevealInline(state)?.[pid] || []).map(c => liveCardIidKey(c?.instance_id)).filter(Boolean));
  if (yellIds.has(want)) {
    for (const c of p.hand || []) {
      if (sameLiveIid(c.instance_id, want) && c.card_no && c.card_no !== '?') return c;
    }
  }
  if (G.isTutorial && G.tutorialData?.steps) {
    for (const step of G.tutorialData.steps) {
      const c = (step.state?.players?.[pid]?.live_zone || []).find(
        x => sameLiveIid(x.instance_id, want) && x.card_no && x.card_no !== '?'
      );
      if (c) return c;
    }
  }
  return null;
}

function perfSpectacleLiveCards(prev, next, pid) {
  perfCacheLiveReveal(next);
  perfCacheLiveReveal(prev);
  rememberLiveShowPlayedLives(next, prev);
  const lockIds = liveShowPlayedIidsForPid(next, pid, prev);
  if (lockIds?.length) {
    const locked = cardsFromPlayedLiveLock(next, pid, lockIds, prev);
    if (locked?.length) return clampLiveZoneLive(locked);
  }
  const perfPrev = buildPerfSpectaclePrev(prev, next);
  const lockCards = perfMergedLiveZone(perfPrev, next, pid)
    .filter(c => isPerfSpectacleLiveSlotCard(c, next, pid));
  if (!lockCards.length) {
    const roundCards = collectPerfRoundLiveCards(next, pid, prev, inferLiveShowTurn(prev, next));
    if (roundCards.length) {
      return roundCards.map(c => ({ ...c, revealed: true }));
    }
    return clampLiveZoneLive(perfLiveZoneCards(next, pid));
  }
  const nextById = new Map(perfLiveZoneCards(next, pid).map(c => [liveCardIidKey(c.instance_id), c]));
  const revealed = lockCards.map(c => {
    const key = liveCardIidKey(c.instance_id);
    let meta = nextById.get(key);
    if (!meta || !meta.card_no || meta.card_no === '?') {
      meta = perfFindRevealedLiveMeta(next, pid, key)
        || perfFindRevealedLiveMeta(prev, pid, key);
    }
    if (!meta || !meta.card_no || meta.card_no === '?') {
      return { ...c, revealed: true };
    }
    return { ...c, ...meta, revealed: true };
  });
  return clampLiveZoneLive(revealed);
}

async function perfPopulateBase(ctx) {
  perfClearYellUi();
  perfClearHeartsBladeUi();
  perfResetYellEffectAccumulators();
  const { prev, next, myId, oppId, me, opp } = ctx;
  el('perf-mine-lbl').textContent = perfIsObserverView()
    ? (me?.name || 'Player')
    : (me?.name || (typeof t === 'function' ? t('game.you') : 'You') || 'You');
  el('perf-opp-lbl').textContent = opp?.name || 'Opponent';
  fitPerfPortraitName(el('perf-mine-lbl'));
  fitPerfPortraitName(el('perf-opp-lbl'));
  const mineLives = el('perf-mine-lives');
  const oppLives = el('perf-opp-lives');
  const mineStage = el('perf-stage-row');
  const oppStage = el('perf-opp-stage');
  [mineLives, oppLives, mineStage, oppStage].forEach(n => { if (n) n.innerHTML = ''; });
  const mineLiveCards = perfSpectacleLiveCards(prev, next, myId)
    .filter(c => isLiveTypeCard(enrichCard(c)) || isPerfSpectacleLiveSlotCard(c, next, myId));
  const oppLiveCards = perfSpectacleLiveCards(prev, next, oppId)
    .filter(c => isLiveTypeCard(enrichCard(c)) || isPerfSpectacleLiveSlotCard(c, next, oppId));
  const mineEnriched = mineLiveCards.map(c => enrichCard({ ...c, revealed: true }));
  const oppEnriched = oppLiveCards.map(c => enrichCard({ ...c, revealed: true }));
  await Promise.all([...mineEnriched, ...oppEnriched].map(c => ensureCardImageLoaded(c)));
  mineEnriched.forEach(c => mineLives?.appendChild(perfCardEl(c, 'live', { state: next, pid: myId })));
  oppEnriched.forEach(c => oppLives?.appendChild(perfCardEl(c, 'live', { state: next, pid: oppId })));
  Object.entries(me?.stage || {}).forEach(([slot, m]) => {
    if (m) mineStage?.appendChild(perfCardEl(enrichCard(m), 'member', { state: next, pid: myId, slot }));
  });
  Object.entries(opp?.stage || {}).forEach(([slot, m]) => {
    if (m) oppStage?.appendChild(perfCardEl(enrichCard(m), 'member', { state: next, pid: oppId, slot }));
  });
  perfSetYellSideInstant(ctx, myId, false);
  perfSetYellSideInstant(ctx, oppId, false);
  requestAnimationFrame(() => {
    layoutPerfLiveRows();
    document.querySelectorAll('#perf-spectacle .perf-card.member').forEach((cardEl) => {
      if (typeof layoutMemberUnderStack === 'function') layoutMemberUnderStack(cardEl);
    });
  });
}

function perfSetYellSideInstant(ctx, pid, showAllCards) {
  const isMine = pid === ctx.myId;
  const stageHearts = perfRawStageHeartsForPlayer(ctx, pid);
  const yellCards = ctx.next.yell_reveal?.[pid] || [];
  const totalBlade = stageYellBladeFor(ctx.next, pid, ctx.myId);
  const bladeParts = typeof perfYellBladeParts === 'function'
    ? perfYellBladeParts(ctx, pid)
    : { total: totalBlade, printed: totalBlade, bonus: 0 };
  const heartsEl = el(isMine ? 'perf-mine-hearts' : 'perf-opp-hearts');
  const bladeEl = el(isMine ? 'perf-mine-blade' : 'perf-opp-blade');
  const deckEl = el(isMine ? 'perf-mine-deck' : 'perf-opp-deck');
  const yellRow = el(isMine ? 'perf-mine-yell' : 'perf-opp-yell');
  if (!heartsEl || !bladeEl || !deckEl || !yellRow) return;

  G._perfYellShownIids = G._perfYellShownIids || { p1: new Set(), p2: new Set() };
  if (!G._perfYellShownIids[pid]) G._perfYellShownIids[pid] = new Set();

  yellRow.innerHTML = '';
  if (showAllCards) {
    // Live cards that actually performed this side — needed for wildcard/draw gating.
    // Was referenced as an undefined `liveCards` below, throwing on the instant
    // paint path (reconnect / once-per-turn skip) and aborting the runner with
    // chrome left open (stuck spectacle + partial content).
    const liveCards = perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard);
    // Seed shown iids so a later onlyNew climb cannot re-append these chips /
    // re-fly their hearts (issue #135 / #178 — doubles hearts + cards).
    G._perfYellShownIids[pid].clear();
    yellCards.forEach(card => {
      const chip = document.createElement('div');
      chip.className = 'perf-yell-card show';
      const c = enrichCard(card);
      if (c.instance_id) {
        chip.dataset.iid = c.instance_id;
        G._perfYellShownIids[pid].add(c.instance_id);
      }
      appendPerfYellCardFace(chip, c);
      perfMarkYellBladeHearts(chip, c, {
        yellWildcard: liveCardsHaveYellHeartsWildcard(liveCards),
        forcedBladeColor: yellBladeForcedColor(ctx, pid),
      });
      yellRow.appendChild(chip);
    });
    layoutPerfYellStack(yellRow);
    let yellScoreTotal = 0;
    let yellDrawTotal = 0;
    // Enrich before counting — yell_reveal rows may omit catalog icon flags.
    yellCards.forEach(raw => {
      const c = enrichCard(raw);
      yellScoreTotal += cardYellScoreIconCount(c);
      yellDrawTotal += cardYellDrawIconCount(c);
    });
    if (yellScoreTotal) {
      if (!G._perfYellScoreAccum) perfResetYellEffectAccumulators();
      G._perfYellScoreAccum[pid] = yellScoreTotal;
      const livesRow = el(isMine ? 'perf-mine-lives' : 'perf-opp-lives');
      // Tab restore / seek can call instant paint repeatedly — replace, don't stack.
      livesRow?.querySelectorAll?.('.perf-yell-score-total')?.forEach((n) => n.remove());
      const badge = perfMkYellScoreTotalBadge(yellScoreTotal);
      badge.classList.add('show');
      livesRow?.appendChild(badge);
    }
    if (liveCardsHaveDrawPerYellDraw(liveCards)) {
      // Absolute set — bumping here after a prior instant paint doubled draw (#178).
      perfSetYellDrawPending(
        deckEl,
        pid,
        yellDrawTotal,
        { animate: false }
      );
    } else {
      perfSetYellDrawPending(deckEl, pid, 0, { animate: false });
    }
    perfRenderBladeRow(bladeEl, 0, { pending: false });
    const finalHearts = mergeHeartStatRows(
      stageHearts,
      perfContinuousHeartsForPlayer(ctx, pid),
      aggregateYellBladeHeartsFromCards(yellCards, ctx, pid)
    );
    perfFillHearts(heartsEl, finalHearts);
    layoutPerfYellRail(yellRow.closest('.perf-yell-rail'));
    layoutPerfLiveRows();
  } else {
    G._perfYellShownIids[pid].clear();
    yellRow.innerHTML = '';
    yellRow.style.transform = '';
    yellRow.classList.remove('perf-yell-many');
    perfRenderBladeRow(bladeEl, bladeParts.total, {
      pending: true,
      printed: bladeParts.printed,
      bonus: bladeParts.bonus,
    });
    perfFillHearts(heartsEl, stageHearts);
  }
}

/**
 * After a mid-spectacle seq bump, perfPopulateBase wipes yell/outcomes. Restore
 * whatever the current seek phase already completed so chips do not snap away
 * before outcomes/judge.
 */
function perfRestoreSpectacleProgress(ctx, phase) {
  if (!ctx || !phase || phase === 'closed') return;
  const idx = perfPhaseIdx(phase);
  if (idx < perfPhaseIdx('yell_mine')) return;
  G._perfYellShownIids = G._perfYellShownIids || { p1: new Set(), p2: new Set() };
  const first = perfFirstPlayerId(ctx);
  const second = perfSecondPlayerId(ctx);
  const restoreSide = (pid, show) => {
    perfSetYellSideInstant(ctx, pid, show);
    if (!show) return;
    const cards = ctx.next.yell_reveal?.[pid] || [];
    if (!G._perfYellShownIids[pid]) G._perfYellShownIids[pid] = new Set();
    cards.forEach((c) => {
      if (c?.instance_id) G._perfYellShownIids[pid].add(c.instance_id);
    });
  };
  restoreSide(first, true);
  restoreSide(second, idx >= perfPhaseIdx('yell_opp'));
  if (phase === 'outcomes_mine') perfSetOutcomesInstant(ctx, true);
  else if (idx >= perfPhaseIdx('outcomes')) perfSetOutcomesInstant(ctx, false);
  if (idx >= perfPhaseIdx('judge')) perfSetJudgeInstant(ctx);
  perfEnsureColumnsVisible();
}

function perfSetOutcomesInstant(ctx, firstOnly) {
  const firstPid = perfFirstPlayerId(ctx);
  const secondPid = perfSecondPlayerId(ctx);
  const mineOut = el('perf-mine-outcomes');
  const oppOut = el('perf-opp-outcomes');
  if (mineOut) mineOut.innerHTML = '';
  if (oppOut) oppOut.innerHTML = '';
  const renderPid = (pid) => {
    const isMine = pid === ctx.myId;
    const out = isMine ? mineOut : oppOut;
    const attempts = isMine ? ctx.mineAttempts : ctx.oppAttempts;
    if (!G._perfLiveReqByPid?.[pid]) {
      perfResetLiveReqTrackers(ctx, pid);
      const hearts = mergeHeartStatRows(
        perfRawStageHeartsForPlayer(ctx, pid),
        perfContinuousHeartsForPlayer(ctx, pid),
        aggregateYellBladeHeartsFromCards(ctx.next.yell_reveal?.[pid] || [], ctx, pid)
      );
      G._perfLiveReqAppliedPool[pid] = buildHeartPoolFromRows(hearts);
      // Instant path: paint remaining without animation, then finalize vs outcomes.
      perfSyncLiveReqFromAppliedPool(ctx, pid, { animate: false });
    }
    perfFinalizeLiveReqOutcomes(ctx, pid);
    attempts.forEach(att => {
      const b = document.createElement('div');
      // Never treat "unknown / not yet classified" as a failure — that caused
      // spectacle to show Live Failed while the log later showed success.
      const cls = att.success ? 'ok' : (att.fail ? 'fail' : 'pending');
      b.className = 'perf-outcome show ' + cls;
      b.textContent = perfOutcomeLabel(att);
      out?.appendChild(b);
    });
  };
  renderPid(firstPid);
  if (!firstOnly) renderPid(secondPid);
}

function perfSetJudgeInstant(ctx) {
  const bothSucceeded = perfBothSucceeded(ctx);
  const { my: myScore, opp: oppScore } = perfJudgeTotals(ctx);
  const verdict = perfJudgeVerdict(ctx);
  el('perf-splash')?.classList.remove('show', 'live-start');
  perfClearJudgeUi();
  if (bothSucceeded) perfApplyLiveCardScores(ctx, { show: true, animate: false });
  const judgePanel = el('perf-judge-panel');
  const duelEl = el('perf-judge-duel');
  const soloEl = el('perf-judge-solo');
  const myNum = el('perf-judge-my-num');
  const oppNum = el('perf-judge-opp-num');
  el('perf-judge-my-lbl').textContent = perfBottomSeatName(ctx);
  el('perf-judge-opp-lbl').textContent = perfTopSeatName(ctx);
  const titleEl = el('perf-judge-title');
  if (bothSucceeded) {
    titleEl?.removeAttribute('hidden');
    titleEl?.classList.add('show');
    duelEl?.removeAttribute('hidden');
    duelEl?.classList.add('show');
    if (myNum) myNum.textContent = String(myScore);
    if (oppNum) oppNum.textContent = String(oppScore);
    soloEl.hidden = true;
  } else {
    titleEl?.setAttribute('hidden', '');
    titleEl?.classList.remove('show');
    duelEl?.setAttribute('hidden', '');
    duelEl?.classList.remove('show');
    const solo = perfJudgeSoloLine(ctx);
    soloEl.hidden = false;
    soloEl.textContent = solo.text;
    soloEl.className = 'perf-judge-solo show ' + solo.cls;
  }
  const verdictEl = el('perf-verdict');
  if (verdictEl) {
    if (bothSucceeded) {
      verdictEl.textContent = verdict.text;
      verdictEl.className = 'perf-verdict show ' + verdict.cls;
    } else {
      verdictEl.textContent = '';
      verdictEl.className = 'perf-verdict';
    }
  }
  judgePanel?.removeAttribute('hidden');
  judgePanel?.classList.add('show');
}

function perfApplyPhaseInstant(ctx, phase) {
  if (phase === 'live_start') {
    if (perfTutorialKeepsSpectacle(phase)) {
      el('perf-mine-outcomes').innerHTML = '';
      el('perf-opp-outcomes').innerHTML = '';
      el('perf-splash')?.classList.remove('show', 'live-start');
      el('perf-judge-panel')?.classList.remove('show');
      el('perf-judge-panel')?.setAttribute('hidden', '');
      el('perf-col-mine')?.classList.add('in');
      el('perf-col-opp')?.classList.add('in');
      perfSetYellSideInstant(ctx, ctx.myId, false);
      perfSetYellSideInstant(ctx, ctx.oppId, false);
      const toast = el('perf-fx-toast');
      if (toast) {
        toast.textContent = 'Live Start — optional effects before Yell';
        toast.classList.add('show');
      }
      return;
    }
    perfCloseSpectacle();
    return;
  }
  el('perf-fx-toast')?.classList.remove('show');
  el('perf-mine-outcomes').innerHTML = '';
  el('perf-opp-outcomes').innerHTML = '';
  el('perf-splash')?.classList.remove('show', 'live-start');
  el('perf-judge-panel')?.classList.remove('show');
  el('perf-judge-panel')?.setAttribute('hidden', '');
  el('perf-fx-toast')?.classList.remove('show');

  const showIntro = perfIsIntroFamily(phase) || phase === 'intro';
  el('perf-col-mine')?.classList.toggle('in', showIntro || perfPhaseIdx(phase) > perfPhaseIdx('intro'));
  el('perf-col-opp')?.classList.toggle('in', showIntro || perfPhaseIdx(phase) > perfPhaseIdx('intro'));

  if (phase === 'intro' || phase === 'closed' || perfIsIntroFamily(phase)) {
    perfSetYellSideInstant(ctx, ctx.myId, false);
    perfSetYellSideInstant(ctx, ctx.oppId, false);
    if (phase !== 'closed' && perfIsIntroFamily(phase)) return;
    if (phase === 'intro' || phase === 'closed') return;
  }
  perfSetYellSideInstant(ctx, perfFirstPlayerId(ctx), perfPhaseIdx(phase) >= perfPhaseIdx('yell_mine'));
  perfSetYellSideInstant(ctx, perfSecondPlayerId(ctx), perfPhaseIdx(phase) >= perfPhaseIdx('yell_opp'));
  if (phase === 'outcomes_mine') perfSetOutcomesInstant(ctx, true);
  else if (perfPhaseIdx(phase) >= perfPhaseIdx('outcomes')) perfSetOutcomesInstant(ctx, false);
  if (perfPhaseIdx(phase) >= perfPhaseIdx('judge')) perfSetJudgeInstant(ctx);
}

async function perfAnimateYellSide(ctx, pid, opts = {}) {
  const isMine = pid === ctx.myId;
  const stageHearts = perfRawStageHeartsForPlayer(ctx, pid);
  const yellCards = ctx.next.yell_reveal?.[pid] || [];
  const totalBlade = stageYellBladeFor(ctx.next, pid, ctx.myId);
  const bladeParts = typeof perfYellBladeParts === 'function'
    ? perfYellBladeParts(ctx, pid)
    : { total: totalBlade, printed: totalBlade, bonus: 0 };
  const heartsEl = el(isMine ? 'perf-mine-hearts' : 'perf-opp-hearts');
  const bladeEl = el(isMine ? 'perf-mine-blade' : 'perf-opp-blade');
  const deckEl = el(isMine ? 'perf-mine-deck' : 'perf-opp-deck');
  const yellRow = el(isMine ? 'perf-mine-yell' : 'perf-opp-yell');
  const yellRail = yellRow?.closest('.perf-yell-rail');
  if (!heartsEl || !bladeEl || !deckEl || !yellRow) return;

  G._perfYellShownIids = G._perfYellShownIids || { p1: new Set(), p2: new Set() };
  if (!G._perfYellShownIids[pid]) G._perfYellShownIids[pid] = new Set();
  const shown = G._perfYellShownIids[pid];
  const onlyNew = !!opts.onlyNew;
  let startIndex = onlyNew
    ? yellCards.findIndex((c) => c?.instance_id && !shown.has(c.instance_id))
    : 0;
  if (onlyNew && startIndex < 0) {
    // All iids marked shown — still repair if DOM faces are missing (#183).
    perfRepairYellSideIfIncomplete(ctx, pid);
    return;
  }

  const bailYellSide = () => {
    perfRepairYellSideIfIncomplete(ctx, pid);
  };

  let bladeNum = null;
  let grants = [];
  let yellSteps = Math.max(yellCards.length, totalBlade, 1);
  let ownedPool = [];
  let liveCards = [];
  let yellWildcard = false;

  if (!onlyNew) {
    shown.clear();
    perfFillHearts(heartsEl, stageHearts);
    bladeNum = perfRenderBladeRow(bladeEl, bladeParts.total, {
      pending: false,
      printed: bladeParts.printed,
      bonus: bladeParts.bonus,
    });
    yellRow.innerHTML = '';
    grants = perfContinuousHeartGrantsForPlayer(ctx, pid);
    const grantHeartCount = grants.reduce((n, g) => n + (g.hearts?.length || 0), 0);
    yellSteps = Math.max(yellCards.length, totalBlade, 1);
    const introPace = perfYellPaceScale(totalBlade, 0, yellSteps + grantHeartCount);
    sfxPerf('turn_tick', 0.48);
    await perfSleepYell(400, introPace);
    layoutPerfRailSlots();
    layoutPerfYellRail(yellRail);
    layoutPerfLiveRows();
    await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));

    ownedPool = buildHeartPoolFromRows(stageHearts);
    liveCards = perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard);
    yellWildcard = liveCardsHaveYellHeartsWildcard(liveCards);
    // Stage hearts clear Live reqs first (compact counts tick down).
    perfResetLiveReqTrackers(ctx, pid);
    if (ownedPool.length) {
      await perfApplyHeartsToLiveReqs(ctx, pid, ownedPool, { animate: true, batch: true });
    }
    for (let gi = 0; gi < grants.length; gi++) {
      if (G._perfSpectacleAborted) { bailYellSide(); return; }
      const grant = grants[gi];
      const memberEl = perfMemberCardElForGrant(ctx, pid, grant);
      const hearts = grant.hearts || [];
      for (let hi = 0; hi < hearts.length; hi++) {
        if (G._perfSpectacleAborted) { bailYellSide(); return; }
        const heartPace = introPace * (1 - (hi / Math.max(1, hearts.length)) * 0.15);
        const rawColor = hearts[hi];
        await perfFlyMemberHeartToPanel(memberEl, heartsEl, rawColor, { pace: heartPace });
        ownedPool.push(normalizeHeartColor(rawColor));
        await perfApplyHeartsToLiveReqs(ctx, pid, [rawColor], { animate: true });
        await perfSleepYell(60, heartPace);
      }
      if (hearts.length) await perfSleepYell(120, introPace);
    }
  } else {
    // Drop ghost incomplete chips so onlyNew can re-fly them (#183).
    yellRow.querySelectorAll('.perf-yell-card:not(.show)').forEach((chip) => {
      const iid = chip.getAttribute('data-iid');
      if (iid) shown.delete(iid);
      chip.remove();
    });
    startIndex = yellCards.findIndex((c) => c?.instance_id && !shown.has(c.instance_id));
    if (startIndex < 0) {
      perfRepairYellSideIfIncomplete(ctx, pid);
      return;
    }
    bladeNum = bladeEl.querySelector('.perf-blade-num') || perfRenderBladeRow(bladeEl, bladeParts.total, {
      pending: false,
      printed: bladeParts.printed,
      bonus: bladeParts.bonus,
    });
    grants = [];
    yellSteps = Math.max(yellCards.length, totalBlade, 1);
    ownedPool = buildHeartPoolFromRows(
      mergeHeartStatRows(
        stageHearts,
        perfContinuousHeartsForPlayer(ctx, pid),
        aggregateYellBladeHeartsFromCards(yellCards.slice(0, Math.max(0, startIndex)), ctx, pid)
      )
    );
    liveCards = perfSpectacleLiveCards(ctx.prev, ctx.next, pid).map(enrichCard);
    yellWildcard = liveCardsHaveYellHeartsWildcard(liveCards);
    // Catch-up req clearing for hearts already applied before this onlyNew slice.
    perfResetLiveReqTrackers(ctx, pid);
    G._perfLiveReqAppliedPool[pid] = ownedPool.slice();
    await perfSyncLiveReqFromAppliedPool(ctx, pid, { animate: false });
    // Instant paint / tab restore may already show final heart totals. Re-sync the
    // panel to the already-accounted pool so new flies only add the delta (#178).
    perfFillHearts(heartsEl, buildHeartRowsFromPool(ownedPool));
  }

  let remaining = onlyNew
    ? Math.max(0, totalBlade - Math.max(startIndex, shown.size))
    : totalBlade;
  if (bladeNum) bladeNum.textContent = String(remaining);
  const drawSteps = onlyNew ? yellCards.length : Math.max(yellCards.length, totalBlade);
  const loopStart = onlyNew ? Math.max(0, startIndex) : 0;
  for (let i = loopStart; i < drawSteps; i++) {
    if (G._perfSpectacleAborted) { bailYellSide(); return; }
    const cardPace = perfYellPaceScale(totalBlade, i, yellSteps);
    remaining = Math.max(0, totalBlade - (i + 1));
    if (bladeNum) bladeNum.textContent = String(remaining);
    const card = yellCards[i] ? enrichCard(yellCards[i]) : null;
    if (!card) {
      if (onlyNew) continue;
      deckEl?.classList.add('perf-deck-draw');
      sfxPerf('turn_tick', 0.32);
      await perfSleepYell(180, cardPace);
      deckEl?.classList.remove('perf-deck-draw');
      continue;
    }
    const iid = card.instance_id || '';
    if (onlyNew && iid && shown.has(iid)) continue;
    await ensureCardImageLoaded(card);
    const chip = document.createElement('div');
    chip.className = 'perf-yell-card';
    if (iid) chip.dataset.iid = iid;
    appendPerfYellCardFace(chip, card);
    yellRow.appendChild(chip);
    layoutPerfYellStack(yellRow);
    await perfSleepYell(60, cardPace);
    const revealed = await perfRevealYellCardFromDeck(chip, deckEl, isMine, cardPace);
    if (!revealed || !chip.isConnected || !chip.classList.contains('show')) {
      if (iid) shown.delete(iid);
      chip.remove();
      if (G._perfSpectacleAborted) { bailYellSide(); return; }
      continue;
    }
    if (iid) shown.add(iid);
    await perfSleepYell(160, cardPace);
    const scoreIcons = card ? cardYellScoreIconCount(card) : 0;
    const drawIcons = card ? cardYellDrawIconCount(card) : 0;
    // Paint draw/score icons as soon as the yell card lands (before hearts fly).
    const forcedBladeColor = yellBladeForcedColor(ctx, pid);
    const bladeEntries = card ? cardYellBladeHeartEntries(card, { yellWildcard, forcedBladeColor }) : [];
    const bladeWrap = card ? perfMarkYellBladeHearts(chip, card, { yellWildcard, forcedBladeColor }) : null;
    if (scoreIcons > 0) {
      await perfApplyYellScoreBonus(ctx, pid, scoreIcons, { pace: cardPace });
    }
    if (drawIcons > 0 && liveCardsHaveDrawPerYellDraw(liveCards)) {
      perfBumpYellDrawPending(deckEl, pid, drawIcons, { animate: true });
      await perfSleepYell(220, cardPace);
    }
    if (bladeEntries.length) {
      const icons = bladeWrap ? [...bladeWrap.querySelectorAll('.hicon.bheart')] : [];
      for (let j = 0; j < bladeEntries.length; j++) {
        if (G._perfSpectacleAborted) { bailYellSide(); return; }
        const heartPace = cardPace * (1 - (j / Math.max(1, bladeEntries.length)) * 0.22);
        const { raw: rawColor } = bladeEntries[j];
        const icon = icons[j] || null;
        const raw = String(rawColor || 'any').toLowerCase();
        let panelColor;
        let payColor;
        if (forcedBladeColor && yellBladeRecolorable(raw)) {
          panelColor = forcedBladeColor;
          payColor = forcedBladeColor;
          ownedPool.push(normalizeHeartColor(forcedBladeColor));
        } else if (yellWildcard && raw !== 'draw' && raw !== 'score') {
          // Card skill: yell hearts count as any color — pay like ALL (#296).
          const assigned = assignYellAllBladeColor(ctx, pid, {
            extraOwned: ownedPool,
            liveCards,
          });
          panelColor = assigned === 'all' ? 'any' : assigned;
          payColor = assigned;
        } else if (raw === 'all') {
          const assigned = assignYellAllBladeColor(ctx, pid, {
            extraOwned: ownedPool,
            liveCards,
          });
          panelColor = assigned === 'all' ? 'all' : assigned;
          payColor = assigned;
        } else if (isYellColorlessBladeColor(raw)) {
          // Colorless / all2: gray on the panel; pay gray slots only (#294/#296).
          panelColor = 'any';
          payColor = 'any';
          ownedPool.push('any');
        } else {
          panelColor = resolveYellBladeHeartColor(rawColor, ctx, pid, {
            extraOwned: ownedPool,
            yellWildcard,
            liveCards,
            forcedBladeColor,
          });
          payColor = panelColor;
          ownedPool.push(normalizeHeartColor(panelColor));
        }
        const flyResolved = yellWildcard || raw === 'all';
        await perfFlyBladeHeartToPanel(icon, heartsEl, panelColor, chip, rawColor, {
          flyResolvedColor: flyResolved,
          pace: heartPace,
        });
        await perfApplyHeartsToLiveReqs(ctx, pid, [payColor], { animate: true });
      }
    }
    layoutPerfYellRail(yellRail);
    await perfSleepYell(bladeEntries.length ? 80 : 180, cardPace);
  }
  const tailPace = perfYellPaceScale(totalBlade, yellCards.length, yellSteps);
  while (remaining > 0) {
    if (G._perfSpectacleAborted) { bailYellSide(); return; }
    remaining--;
    if (bladeNum) bladeNum.textContent = String(remaining);
    await perfSleepYell(90, tailPace);
  }
  const finalHearts = mergeHeartStatRows(
    stageHearts,
    perfContinuousHeartsForPlayer(ctx, pid),
    aggregateYellBladeHeartsFromCards(yellCards, ctx, pid)
  );
  perfFillHearts(heartsEl, finalHearts);
  // Final sync with full pool (covers blade-less yell tails / instant paths).
  G._perfLiveReqAppliedPool = G._perfLiveReqAppliedPool || {};
  G._perfLiveReqAppliedPool[pid] = buildHeartPoolFromRows(finalHearts);
  if (!G._perfLiveReqByPid?.[pid]) perfResetLiveReqTrackers(ctx, pid);
  await perfSyncLiveReqFromAppliedPool(ctx, pid, { animate: true });
  yellRow.querySelectorAll('.perf-yell-blade-hearts').forEach(w => w.remove());
  heartsEl.classList.add('pulse');
  sfxPerf('hearts_gain', 0.32);
  layoutPerfYellRail(yellRail);
  layoutPerfColSides();
  await perfSleepYell(350, tailPace);
  heartsEl.classList.remove('pulse');
  // Final safety: if anything still unfinished, snap faces (#183).
  perfRepairYellSideIfIncomplete(ctx, pid);
}

function perfClearHeartCheckHold() {
  G._perfHeartCheckHold = false;
  const splash = el('perf-splash');
  const txt = el('perf-splash-txt');
  splash?.classList.remove('show', 'live-start', 'heart-check');
  if (txt && G._perfHeartCheckLabel && txt.textContent === G._perfHeartCheckLabel) {
    setSplashTitle(txt, '');
  }
  G._perfHeartCheckLabel = null;
  document.querySelectorAll('.perf-card.live.perf-heart-check-pulse').forEach((c) => {
    c.classList.remove('perf-heart-check-pulse');
  });
}

/** Fill the post-yell ack/network gap so hearts → success/fail doesn't feel like dead air. */
function perfShowHeartCheckHold(labelKey = 'splash.heartCheck') {
  if (!G._perfSpectacleActive || G._perfSpectacleAborted) return;
  G._perfHeartCheckHold = true;
  const translated = (typeof t === 'function') ? t(labelKey) : null;
  const label = (translated && translated !== labelKey) ? translated : 'Checking hearts…';
  G._perfHeartCheckLabel = label;
  const splash = el('perf-splash');
  const txt = el('perf-splash-txt');
  if (splash && txt) {
    setSplashTitle(txt, label);
    splash.classList.remove('live-start');
    splash.classList.add('show', 'heart-check');
  }
  document.querySelectorAll('.perf-card.live').forEach((c) => {
    c.classList.add('perf-heart-check-pulse');
  });
}

async function perfAnimateOutcomesForPid(ctx, pid) {
  const isMine = pid === ctx.myId;
  const out = el(isMine ? 'perf-mine-outcomes' : 'perf-opp-outcomes');
  const attempts = isMine ? ctx.mineAttempts : ctx.oppAttempts;
  if (!out) return;
  perfClearHeartCheckHold();
  perfFinalizeLiveReqOutcomes(ctx, pid);
  if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('outcomes');
  for (const att of attempts) {
    const b = document.createElement('div');
    const cls = att.success ? 'ok' : (att.fail ? 'fail' : 'pending');
    b.className = 'perf-outcome ' + cls;
    b.textContent = perfOutcomeLabel(att);
    out.appendChild(b);
    await perfSleep(100);
    b.classList.add('show');
    // Quiet tick only — full whistle is reserved for judge (avoids early win spoil).
    if (att.success || att.fail) {
      sfxPlayCard('turn_tick', { volume: 0.28 });
    }
    await perfSleep(520);
  }
}

async function perfAnimateOutcomes(ctx, firstOnly) {
  const firstPid = perfFirstPlayerId(ctx);
  const secondPid = perfSecondPlayerId(ctx);
  el('perf-mine-outcomes').innerHTML = '';
  el('perf-opp-outcomes').innerHTML = '';
  await perfAnimateOutcomesForPid(ctx, firstPid);
  if (!firstOnly) await perfAnimateOutcomesForPid(ctx, secondPid);
  await perfSleep(420);
}

async function perfAnimateJudge(ctx) {
  if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.setStep('judge');
  const bothSucceeded = perfBothSucceeded(ctx);
  const { my: myScore, opp: oppScore, cardMy, cardOpp, bonusMy, bonusOpp } = perfJudgeTotals(ctx);
  const verdict = perfJudgeVerdict(ctx);
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  perfClearHeartCheckHold();

  el('perf-splash')?.classList.remove('show', 'live-start', 'heart-check');
  perfClearJudgeUi();
  el('perf-judge-panel')?.removeAttribute('hidden');
  el('perf-judge-panel')?.classList.add('show');

  el('perf-judge-my-lbl').textContent = perfBottomSeatName(ctx);
  el('perf-judge-opp-lbl').textContent = perfTopSeatName(ctx);

  const duelEl = el('perf-judge-duel');
  const titleEl = el('perf-judge-title');
  const soloEl = el('perf-judge-solo');
  const myNum = el('perf-judge-my-num');
  const oppNum = el('perf-judge-opp-num');
  const verdictEl = el('perf-verdict');

  if (!bothSucceeded) {
    titleEl?.setAttribute('hidden', '');
    titleEl?.classList.remove('show');
    duelEl?.setAttribute('hidden', '');
    const solo = perfJudgeSoloLine(ctx);
    soloEl.hidden = false;
    soloEl.textContent = solo.text;
    soloEl.className = 'perf-judge-solo ' + solo.cls;
    requestAnimationFrame(() => soloEl.classList.add('show'));
    sfxPerf(solo.cls === 'win' ? 'live_success' : 'live_fail', 0.42);
    if (verdictEl) {
      verdictEl.textContent = '';
      verdictEl.className = 'perf-verdict';
    }
    await perfSleep(reduced ? 700 : 2400);
    return;
  }

  const mineBadges = [];
  const oppBadges = [];
  const badgeStagger = reduced ? 0 : 140;
  const mineSuccesses = ctx.mineAttempts.filter(a => a.success);
  const oppSuccesses = ctx.oppAttempts.filter(a => a.success);
  mineSuccesses.forEach((att, i) => {
    const cardEl = perfLiveCardEl(ctx, ctx.myId, att.card.instance_id);
    if (!cardEl) return;
    const extraBonus = perfLiveCardBadgeExtraBonus(ctx, ctx.myId, i, mineSuccesses.length);
    const badge = perfMkCardScoreBadge(att.card, { extraBonus });
    cardEl.appendChild(badge);
    mineBadges.push(badge);
    setTimeout(() => {
      badge.classList.add('show');
      if (!reduced) badge.classList.add('punch');
      sfxPlayCard('card_place', { volume: 0.26 });
    }, reduced ? 0 : i * badgeStagger);
  });
  oppSuccesses.forEach((att, i) => {
    const cardEl = perfLiveCardEl(ctx, ctx.oppId, att.card.instance_id);
    if (!cardEl) return;
    const extraBonus = perfLiveCardBadgeExtraBonus(ctx, ctx.oppId, i, oppSuccesses.length);
    const badge = perfMkCardScoreBadge(att.card, { extraBonus });
    cardEl.appendChild(badge);
    oppBadges.push(badge);
    setTimeout(() => {
      badge.classList.add('show');
      if (!reduced) badge.classList.add('punch');
      sfxPlayCard('card_place', { volume: 0.26 });
    }, reduced ? 0 : i * badgeStagger);
  });

  const staggerMs = reduced ? 0 : Math.max(mineBadges.length, oppBadges.length) * badgeStagger + 280;
  await perfSleep(staggerMs);

  titleEl?.removeAttribute('hidden');
  titleEl?.classList.remove('show');
  duelEl?.removeAttribute('hidden');
  duelEl?.classList.remove('show');
  soloEl.hidden = true;
  if (myNum) myNum.textContent = '0';
  if (oppNum) oppNum.textContent = '0';
  if (verdictEl) {
    verdictEl.textContent = '';
    verdictEl.className = 'perf-verdict';
  }
  requestAnimationFrame(() => {
    titleEl?.classList.add('show');
    duelEl?.classList.add('show');
  });
  sfxPerf('skill_tick', 0.38);
  await perfSleep(reduced ? 80 : 480);

  if (mineBadges.length || oppBadges.length) sfxPlayCard('card_fly', { volume: 0.32 });
  await Promise.all([
    perfFlyScoreBadges(mineBadges, myNum, reduced ? 1 : 520),
    perfFlyScoreBadges(oppBadges, oppNum, reduced ? 1 : 520),
  ]);
  const cardPhaseMy = cardMy;
  const cardPhaseOpp = cardOpp;
  await Promise.all([
    perfAnimateCount(myNum, 0, cardPhaseMy, reduced ? 1 : 780),
    perfAnimateCount(oppNum, 0, cardPhaseOpp, reduced ? 1 : 780),
  ]);
  // Let the final totals sit before any bonus tick / verdict.
  await perfSleep(reduced ? 80 : 420);
  if (bonusMy > 0 || bonusOpp > 0) {
    await perfSleep(reduced ? 40 : 220);
    if (bonusMy > 0 && myNum) {
      myNum.classList.add('tick');
      await perfAnimateCount(myNum, cardPhaseMy, myScore, reduced ? 1 : 460);
      myNum.classList.remove('tick');
    }
    if (bonusOpp > 0 && oppNum) {
      oppNum.classList.add('tick');
      await perfAnimateCount(oppNum, cardPhaseOpp, oppScore, reduced ? 1 : 460);
      oppNum.classList.remove('tick');
    }
    await perfSleep(reduced ? 60 : 360);
  }
  await perfSleep(reduced ? 80 : 520);
  if (verdictEl) {
    verdictEl.textContent = verdict.text;
    verdictEl.className = 'perf-verdict show ' + verdict.cls;
    sfxPerf(verdict.cls === 'win' ? 'live_success' : (verdict.cls === 'lose' ? 'live_fail' : 'turn_tick'), 0.4);
  }
  await perfSleep(reduced ? 500 : 1800);
}

function perfYellRevealSignature(state, pid) {
  return (state?.yell_reveal?.[pid] || []).map(c => c?.instance_id || '').join(',');
}

/** Drop yell chips that left yell_reveal (e.g. Kurage mill → WR) so extras do not stack on ghosts. */
function perfPruneYellRowToReveal(yellRow, yellCards, shownSet) {
  const keep = new Set(
    (yellCards || []).map(c => c?.instance_id).filter(Boolean)
  );
  yellRow?.querySelectorAll('.perf-yell-card[data-iid]')?.forEach((chip) => {
    const iid = chip.getAttribute('data-iid');
    if (iid && !keep.has(iid)) {
      chip.remove();
      shownSet?.delete(iid);
    }
  });
  if (shownSet) {
    for (const iid of [...shownSet]) {
      if (!keep.has(iid)) shownSet.delete(iid);
    }
  }
  if (yellRow) layoutPerfYellStack(yellRow);
}

async function perfReAnimateYellSideIfChanged(ctx, nextState, pid, prevSig) {
  const newSig = perfYellRevealSignature(nextState, pid);
  if (newSig === prevSig) return ctx;
  Object.assign(ctx, perfBuildContext(ctx.prev, nextState, ctx.myId));
  // Seed already-shown iids from the DOM so a cleared Set cannot re-fly the whole stack.
  G._perfYellShownIids = G._perfYellShownIids || { p1: new Set(), p2: new Set() };
  if (!G._perfYellShownIids[pid]) G._perfYellShownIids[pid] = new Set();
  const yellRow = el(pid === ctx.myId ? 'perf-mine-yell' : 'perf-opp-yell');
  yellRow?.querySelectorAll('.perf-yell-card.show[data-iid]')?.forEach((chip) => {
    const iid = chip.getAttribute('data-iid');
    if (iid) G._perfYellShownIids[pid].add(iid);
  });
  // Drop unfinished placeholders before delta climb (#183).
  yellRow?.querySelectorAll('.perf-yell-card:not(.show)')?.forEach((chip) => {
    const iid = chip.getAttribute('data-iid');
    if (iid) G._perfYellShownIids[pid].delete(iid);
    chip.remove();
  });
  const yellCards = ctx.next.yell_reveal?.[pid] || [];
  // Kurage mill removes cards from yell_reveal; without pruning, milled chips stay and
  // extras append on top — looking like ~2–3× as many Yells as the real pool.
  perfPruneYellRowToReveal(yellRow, yellCards, G._perfYellShownIids[pid]);
  // Delta-only: append newly drawn yell cards — never clear and replay the whole side.
  await perfAnimateYellSide(ctx, pid, { onlyNew: true });
  // If delta climb aborted mid-first-card, snap the full pile (#183).
  perfRepairYellSideIfIncomplete(ctx, pid);
  return ctx;
}

async function awaitMidSpectacleYellRetryPrompts(ctx, myId) {
  let workCtx = ctx;
  if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.pause('mid_yell_prompt');
  const pickCur = () => {
    // Never prefer a stale gate-entry deferred snapshot that still carries the prompt
    // after pullSkillResolutionState / onState already advanced past it.
    const latest = (typeof pickLatestStateForPlayback === 'function'
      ? pickLatestStateForPlayback(workCtx.next)
      : null) || G.gameState || G._deferredLiveState || workCtx.next;
    return latest || workCtx.next;
  };
  let cur = pickCur();
  while (isMidSpectacleYellRetryPrompt(cur)) {
    const pr = cur.pending_prompt;
    const owner = pr.owner || pr.responder;
    const sigBefore = perfYellRevealSignature(cur, owner);
    const seqBefore = cur.seq ?? 0;
    // Keep deferred aligned with the board we are actually waiting on.
    G.gameState = cur;
    G._deferredLiveState = cur;
    ensurePendingPromptSurfaced(cur, myId);
    await waitForPipelinePromptResolution(myId, {
      targetState: cur,
      isResolved: (s) => {
        if (!s) return false;
        if ((s.seq ?? 0) > seqBefore && !isMidSpectacleYellRetryPrompt(s)) return true;
        if (!s.pending_prompt) return true;
        if (s.pending_prompt.type !== 'auto_yell_no_live_retry'
            && s.pending_prompt.type !== 'auto_yell_mill_extra_yell'
            && s.pending_prompt.type !== 'sbp6_yell_mill_extra_yell') return true;
        return false;
      },
    });
    cur = pickCur();
    // Drop stale deferred that still has the mill/retry prompt after a newer clear.
    if (G._deferredLiveState && isMidSpectacleYellRetryPrompt(G._deferredLiveState)
        && cur && !isMidSpectacleYellRetryPrompt(cur)
        && (cur.seq ?? 0) >= (G._deferredLiveState.seq ?? 0)) {
      G._deferredLiveState = cur;
    }
    G.gameState = cur;
    if (G._deferredLiveState) G._deferredLiveState = cur;
    if (isMidSpectacleYellRetryPrompt(cur)) {
      // Wait timed out or softlocked on the same prompt — do not tight-loop.
      TCG_DEBUG.warn('live', 'mid-spectacle yell prompt still pending after wait', {
        type: cur.pending_prompt?.type, seq: cur.seq,
      });
      break;
    }
    workCtx = await perfReAnimateYellSideIfChanged(workCtx, cur, owner, sigBefore);
    G._perfSpectaclePhase = owner === perfFirstPlayerId(workCtx) ? 'yell_mine' : 'yell_opp';
  }
  const final = pickCur();
  if (final && final !== workCtx.next) {
    Object.assign(workCtx, perfBuildContext(workCtx.prev, final, workCtx.myId));
  }
  G.gameState = final || G.gameState;
  G._deferredLiveState = final || G._deferredLiveState;
  if (typeof LiveRoundDirector !== 'undefined') LiveRoundDirector.resume('mid_yell_done');
  return workCtx;
}

/** Stage/live cards live under .perf-col (opacity 0 until .in). Yell/heart flies do not. */
function perfEnsureColumnsVisible() {
  el('perf-col-mine')?.classList.add('in');
  el('perf-col-opp')?.classList.add('in');
}

async function perfSeekPhase(prev, next, myId, targetPhase, { forward = true, animate = true } = {}) {
  if (targetPhase === 'closed' || !targetPhase) {
    perfCloseSpectacle();
    return;
  }
  if (targetPhase === 'live_start') {
    if (perfTutorialKeepsSpectacle(targetPhase)) {
      const ctxKey = `${next.seq}:${next.turn}:${next.phase}`;
      if (!G._perfCtx || G._perfCtx.key !== ctxKey) {
        G._perfCtx = perfBuildContext(prev, next, myId);
        await perfPopulateBase(G._perfCtx);
      }
      perfApplyPhaseInstant(G._perfCtx, 'live_start');
      G._perfSpectaclePhase = 'live_start';
      perfOpenSpectacle();
      return;
    }
    // Playmat Live Start beat — do not leave a seek cursor past intro, or the
    // next yell_opp seek skips .perf-col.in and cards stay invisible.
    perfCloseSpectacle();
    G._perfSpectaclePhase = 'closed';
    return;
  }
  const ctxKey = `${next.seq}:${next.turn}:${next.phase}`;
  const yellTotal = (perfYellRevealFor(next)?.p1?.length || 0) + (perfYellRevealFor(next)?.p2?.length || 0);
  const ctxYellTotal = (G._perfCtx?.next?.yell_reveal?.p1?.length || 0)
    + (G._perfCtx?.next?.yell_reveal?.p2?.length || 0);
  if (!G._perfCtx || G._perfCtx.key !== ctxKey || yellTotal > ctxYellTotal) {
    const prevPhase = G._perfSpectaclePhase || 'closed';
    const midSpectacle = !!G._perfSpectacleActive && prevPhase !== 'closed';
    G._perfCtx = perfBuildContext(prev, next, myId);
    await perfPopulateBase(G._perfCtx);
    // Seq bumps between performance → outcomes → judge used to wipe Yell chips
    // via populateBase, then skip re-paint on the animated climb. Restore them.
    if (midSpectacle) perfRestoreSpectacleProgress(G._perfCtx, prevPhase);
  }
  let ctx = G._perfCtx;
  let cur = G._perfSpectaclePhase || 'closed';
  let curIdx = perfPhaseIdx(cur);
  const tgtIdx = perfPhaseIdx(targetPhase);
  const yellOppIdx = perfPhaseIdx('yell_opp');
  const showTurn = liveShowTurnFromBoards(next, prev);
  const tutHoldIntro = typeof tutorialLiveSpectacleNeedsHold === 'function'
    && tutorialLiveSpectacleNeedsHold();
  const perfYellDone = !tutHoldIntro && (liveShowPerformancePresentedForTurn(showTurn)
    || liveSpectacleDoneForTurn(showTurn));
  // Once-per-turn Performance: chrome close / later stage seeks must not re-fly yells.
  if (animate && perfYellDone && tgtIdx >= yellOppIdx && (cur === 'closed' || curIdx < yellOppIdx)) {
    TCG_DEBUG.log('live', 'perfSeek skip yell climb (already presented)', {
      showTurn, targetPhase, cur,
    });
    perfOpenSpectacle();
    perfEnsureColumnsVisible();
    perfApplyPhaseInstant(ctx, 'yell_opp');
    G._perfSpectaclePhase = 'yell_opp';
    cur = 'yell_opp';
    curIdx = yellOppIdx;
    if (tgtIdx <= yellOppIdx) return;
  }
  const needsOppYellAnim = forward && perfSecondPlayerHasYellCards(ctx)
    && (cur === 'outcomes_mine' || curIdx < yellOppIdx)
    && tgtIdx >= yellOppIdx
    && cur !== 'yell_opp'
    && !perfYellDone;
  if (!animate || (cur !== 'closed' && tgtIdx <= curIdx)) {
    if (needsOppYellAnim && targetPhase === 'yell_opp') {
      perfOpenSpectacle();
      perfEnsureColumnsVisible();
      if (G.isTutorial) {
        const step = G.tutorialData?.steps?.[G.tutorialStep];
        const hl = step?.highlights || [];
        renderTutorialSpotlight(hl);
        positionTutorialBubble(hl);
      }
      await perfAnimateYellSide(ctx, perfSecondPlayerId(ctx));
      G._perfSpectaclePhase = 'yell_opp';
      if (G.isTutorial) {
        repositionTutorialPerfYellBubble(G.tutorialData?.steps?.[G.tutorialStep]);
      }
      return;
    }
    perfApplyPhaseInstant(ctx, targetPhase);
    G._perfSpectaclePhase = targetPhase;
    perfOpenSpectacle();
    if (tgtIdx >= perfPhaseIdx('intro')) perfEnsureColumnsVisible();
    if (targetPhase === 'intro' && cur === 'closed') {
      void perfFlashSplash(t('splash.liveStartFlash'), 1300, 'live-start');
      if (G.isTutorial) {
        const step = G.tutorialData?.steps?.[G.tutorialStep];
        if (tutorialPerfIntroPlaymatStep(step)) {
          requestAnimationFrame(() => positionTutorialBubble(step.highlights || []));
        }
      }
    }
    return;
  }
  perfOpenSpectacle();
  let aborted = false;
  // New animated climb — drop any heart flies still resolving from a prior close/seek.
  G._perfHeartFlyEpoch = (G._perfHeartFlyEpoch || 0) + 1;
  G._perfSpectacleAborted = false;
  G._perfSpectacleAbort = () => {
    aborted = true;
    G._perfSpectacleAborted = true;
  };
  // After playmat live_start the cursor used to stick past intro, so yell seek
  // skipped .perf-col.in (flies still showed — fixed-position outside columns).
  const colsMissingIn = !el('perf-col-mine')?.classList.contains('in')
    || !el('perf-col-opp')?.classList.contains('in');
  const needsIntroReveal = !perfYellDone && tgtIdx >= perfPhaseIdx('intro') && (
    curIdx < perfPhaseIdx('intro')
    || cur === 'closed'
    || cur === 'live_start'
  );
  if (needsIntroReveal) {
    el('perf-col-mine')?.classList.remove('in');
    el('perf-col-opp')?.classList.remove('in');
    const splashP = animate
      ? perfFlashSplash(t('splash.liveStartFlash'), 1300, 'live-start')
      : Promise.resolve();
    requestAnimationFrame(() => {
      perfEnsureColumnsVisible();
    });
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      if (tutorialPerfIntroPlaymatStep(step)) {
        positionTutorialBubble(step.highlights || []);
      }
    }
    if (aborted) return;
    await splashP;
    if (aborted) return;
    perfApplyPhaseInstant(ctx, 'intro');
    G._perfSpectaclePhase = 'intro';
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      if (tutorialPerfIntroPlaymatStep(step)) {
        positionTutorialBubble(step.highlights || []);
      }
    }
    await awaitTutorialLiveSpectacleGate('intro');
    await awaitTutorialLiveSpectacleGate('hearts');
    await awaitTutorialLiveSpectacleGate('hearts2');
    if (aborted) return;
  } else if (colsMissingIn && tgtIdx >= perfPhaseIdx('intro')) {
    perfEnsureColumnsVisible();
  }
  if (tgtIdx >= perfPhaseIdx('intro') && tgtIdx < perfPhaseIdx('yell_mine') && tgtIdx > perfPhaseIdx(G._perfSpectaclePhase || 'closed')) {
    perfApplyPhaseInstant(ctx, targetPhase);
    G._perfSpectaclePhase = targetPhase;
    if (tgtIdx < perfPhaseIdx('yell_mine')) return;
    if (aborted) return;
  }
  if (!perfYellDone && curIdx < perfPhaseIdx('yell_mine') && tgtIdx >= perfPhaseIdx('yell_mine')) {
    await awaitTutorialLiveSpectacleGate('pre_yell');
    if (aborted) return;
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      const hl = step?.highlights || [];
      renderTutorialSpotlight(hl);
      positionTutorialBubble(hl);
    }
    await perfAnimateYellSide(ctx, perfFirstPlayerId(ctx));
    G._perfSpectaclePhase = 'yell_mine';
    if (G.isTutorial) {
      repositionTutorialPerfYellBubble(G.tutorialData?.steps?.[G.tutorialStep]);
    }
    if (aborted) return;
  }
  if (needsOppYellAnim) {
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      const hl = step?.highlights || [];
      renderTutorialSpotlight(hl);
      positionTutorialBubble(hl);
    }
    await perfAnimateYellSide(ctx, perfSecondPlayerId(ctx));
    G._perfSpectaclePhase = 'yell_opp';
    if (G.isTutorial) {
      repositionTutorialPerfYellBubble(G.tutorialData?.steps?.[G.tutorialStep]);
    }
    if (aborted) return;
    if (tgtIdx <= yellOppIdx) return;
  } else if (curIdx < yellOppIdx && tgtIdx > yellOppIdx) {
    // Solo / empty second-player Yell — still mark yell_opp so Kurage / retry can surface.
    G._perfSpectaclePhase = 'yell_opp';
  }
  // Always pause for mid-spectacle Yell prompts when advancing past yell_opp
  // (do not gate on second-player Yell cards — Kurage often fires on the first side).
  if (tgtIdx > yellOppIdx
      && perfPhaseIdx(G._perfSpectaclePhase || 'closed') >= yellOppIdx) {
    ctx = await awaitMidSpectacleYellRetryPrompts(ctx, myId);
    G._perfCtx = ctx;
    if (aborted) return;
  }
  if (curIdx < perfPhaseIdx('outcomes_mine') && tgtIdx >= perfPhaseIdx('outcomes_mine') && tgtIdx < perfPhaseIdx('outcomes')) {
    await perfAnimateOutcomes(ctx, true);
    G._perfSpectaclePhase = 'outcomes_mine';
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      if (step?.id === 't1_success') {
        renderTutorialSpotlight(step.highlights || []);
        positionTutorialBubble(step.highlights || []);
      }
    }
    if (aborted) return;
  }
  if (curIdx < perfPhaseIdx('outcomes') && tgtIdx >= perfPhaseIdx('outcomes')) {
    if (G._perfSpectaclePhase === 'yell_opp') {
      el('perf-mine-outcomes').innerHTML = '';
      el('perf-opp-outcomes').innerHTML = '';
      await perfAnimateOutcomesForPid(ctx, perfFirstPlayerId(ctx));
      await perfAnimateOutcomesForPid(ctx, perfSecondPlayerId(ctx));
    } else if (G._perfSpectaclePhase === 'outcomes_mine') {
      await perfAnimateOutcomesForPid(ctx, perfSecondPlayerId(ctx));
    } else {
      await perfAnimateOutcomes(ctx, false);
    }
    G._perfSpectaclePhase = 'outcomes';
    if (G.isTutorial) {
      const step = G.tutorialData?.steps?.[G.tutorialStep];
      if (step?.spectacle === 'outcomes') {
        renderTutorialSpotlight(step.highlights || []);
        positionTutorialBubble(step.highlights || []);
      }
    }
    if (aborted) return;
  }
  if (curIdx < perfPhaseIdx('judge') && tgtIdx >= perfPhaseIdx('judge')) {
    await perfAnimateJudge(ctx);
    G._perfSpectaclePhase = 'judge';
  }
}

const TUTORIAL_PERF_LOCK = {
  t1_perf_intro: 't1_live_p2',
  t1_hearts_check: 't1_live_p2',
  t1_hearts_grey: 't1_live_p2',
  t1_yell: 't1_live_p2',
  t1_yell_hearts: 't1_live_p2',
  t1_success: 't1_live_p2',
  t1_yell_opp: 't1_live_p2',
  t1_fail: 't1_live_p2',
  t1_judge: 't1_live_p2',
  t2_perf_intro: 't2_live_p2',
  t2_live_start_offer: 't2_live_p2',
  t2_yell_mine: 't2_live_p2',
  t2_yell_opp: 't2_live_p2',
  t2_outcomes: 't2_live_p2',
  t2_judge: 't2_live_p2',
  t3_perf_intro: 't3_live2',
  t3_yell_mine: 't3_live2',
  t3_yell_opp: 't3_live2',
  t3_outcomes: 't3_live2',
  t3_judge: 't3_live2',
};

function findTutorialPerfPrevState(stepId) {
  const lockId = TUTORIAL_PERF_LOCK[stepId];
  if (!lockId || !G.tutorialData?.steps) return null;
  const lockStep = G.tutorialData.steps.find(s => s.id === lockId);
  return lockStep?.state ? prepareTutorialState(lockStep.state) : null;
}

async function syncTutorialSpectacle(prev, next, step, forward, myId) {
  const phase = step?.spectacle;
  if (!phase) {
    G._perfSpectacleAbort?.();
    if (G._perfSpectaclePhase && G._perfSpectaclePhase !== 'closed') perfCloseSpectacle();
    return;
  }
  const perfPrev = findTutorialPerfPrevState(step.id) || prev;
  const curIdx = perfPhaseIdx(G._perfSpectaclePhase || 'closed');
  const tgtIdx = perfPhaseIdx(phase);
  const animate = forward && tgtIdx > curIdx;
  if (animate && phase !== 'live_start' && phase !== 'intro') {
    await waitForBannersIdle();
    await waitForBlockingOverlaysIdle(next);
  }
  if (forward && phase === 'intro' && (G._perfSpectaclePhase || 'closed') === 'closed') {
    queuePerformancePhaseBanner();
  }
  await perfSeekPhase(perfPrev, next, myId, phase, { forward, animate });
  if (phase === 'judge' && forward) {
    savePerfSpectacleDoneKey(perfPrev, next);
    G._postSpectacleSplashPause = true;
  }
}

const LIVE_SHOW_TO_PERF_PHASE = {
  // reveal/live_start stay on the playmat — opening #perf-spectacle early left
  // _perfSpectacleActive set and blocked all polls (CPU freeze after Live Start).
  reveal: null,
  live_start: null,
  performance: 'yell_opp',
  outcomes: 'outcomes',
  judge: 'judge',
};

/** True when live_show chrome should stay up (Performance / outcomes / judge). */
function liveShowSpectacleChromeStage(stage) {
  return stage === 'performance' || stage === 'outcomes' || stage === 'judge';
}

/**
 * After alt-tab / focus catch-up: keep stage chrome. Replay yell climbs when they
 * never finished — sealing "performance presented" too early jumped straight to
 * Checking hearts on brief visibility flickers (inconsistent skip reports).
 *
 * @param {object} board
 * @param {string} myId
 * @param {{ forceSkipYells?: boolean, hiddenMs?: number }} [opts]
 */
async function restoreLiveShowSpectacleAfterTabVisible(board, myId, opts = {}) {
  const stage = board?.live_show?.stage;
  if (!liveShowSpectacleChromeStage(stage)) {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    G._perfSpectacleAborted = false;
    return;
  }
  // Server is parked on a Yell skill prompt (PSYCHIC FIRE Wait pick): do not rebuild
  // the Checking hearts chrome over it after alt-tab — answer on the mat first.
  if (isPerformanceSkillPromptOnMat(board)) {
    if (G._perfSpectacleActive) {
      perfClearHeartCheckHold();
      perfCloseSpectacle();
    }
    G._perfSpectacleAborted = false;
    return;
  }
  // Invalidate any heart-fly promises from the aborted climb before reopening chrome.
  G._perfHeartFlyEpoch = (G._perfHeartFlyEpoch || 0) + 1;
  G._perfSpectacleAborted = false;
  const showTurn = liveShowTurnFromBoards(board, null);
  const phasePastYells = typeof perfPhaseIdx === 'function'
    && G._perfSpectaclePhase
    && G._perfSpectaclePhase !== 'closed'
    && perfPhaseIdx(G._perfSpectaclePhase) >= perfPhaseIdx('yell_opp');
  const forceSkipYells = !!opts.forceSkipYells
    || stage === 'outcomes'
    || stage === 'judge';

  // Still on Performance and the climb never finished this paint: replay yells.
  // Ignore a sticky sessionStorage seal from an earlier bad catch-up.
  if (stage === 'performance' && !phasePastYells && !forceSkipYells) {
    TCG_DEBUG.log('live', 'tab restore: replay performance yell climb', {
      showTurn,
      hiddenMs: opts.hiddenMs || 0,
      phase: G._perfSpectaclePhase || 'closed',
      hadSeal: liveShowPerformancePresentedForTurn(showTurn),
    });
    if (typeof unmarkLiveShowPerformancePresented === 'function') {
      unmarkLiveShowPerformancePresented(showTurn);
    } else if (G._liveShowPerfPresentedTurns && showTurn != null) {
      G._liveShowPerfPresentedTurns.delete(showTurn);
    }
    const key = liveShowBeatKey(board.live_show);
    if (key && G._liveShowPresentedKeys) G._liveShowPresentedKeys.delete(key);
    if (G._liveShowPresentedKey === key) G._liveShowPresentedKey = null;
    G._perfSpectaclePhase = 'closed';
    await presentOneLiveShowBeat(board, board, myId, 'performance');
    if (!document.body.classList.contains('perf-spectacle-active')) {
      perfOpenSpectacle();
    }
    return;
  }

  // Past yells (or intentional long-freeze skip): snap chrome to the cursor.
  const yellsDone = liveShowPerformancePresentedForTurn(showTurn) || phasePastYells;
  if ((forceSkipYells || yellsDone) && showTurn != null
      && typeof markLiveShowPerformancePresented === 'function') {
    markLiveShowPerformancePresented(showTurn);
  }
  const target = LIVE_SHOW_TO_PERF_PHASE[stage];
  if (!target) return;
  const perfPrev = buildPerfSpectaclePrev(board, board) || board;
  await perfSeekPhase(perfPrev, board, myId, target, { forward: true, animate: false });
  if (stage === 'performance') {
    const isObserver = !!G.isSpectator
      || (typeof isReplayViewing === 'function' && isReplayViewing());
    if (isObserver || liveShowHeartsResolvedFromBoard(board)) {
      perfClearHeartCheckHold();
    } else {
      perfShowHeartCheckHold();
    }
  } else {
    perfClearHeartCheckHold();
  }
  if (!document.body.classList.contains('perf-spectacle-active')) {
    perfOpenSpectacle();
  }
}

function liveShowBeatKey(show) {
  if (!show) return null;
  return `${show.turn}:${show.stage_seq}:${show.stage}`;
}

function sealLiveShowSpectacleTurn(board, prior = null) {
  // Prefer live_show.turn (incl. prior) — board.turn is often already advanced after unset(live_show).
  rememberLiveShowPlayedLives(board, prior);
  const turn = liveShowTurnFromBoards(board, prior);
  if (turn == null && !liveShowRoundKey(board, prior)) return;
  markLiveShowPerformancePresentedForBoard(board, prior);
  // Only persist "done" after the Win/Loss verdict has actually played. Premature
  // seals when live_show unsets mid-show skipped result popups (#398/#399).
  if (liveShowJudgePresentedForTurn(turn)) {
    savePerfSpectacleDoneKey(prior || board, board, turn);
  }
  G._liveRoundPostSpectacleReady = true;
  // Drop prior-round Live boards so Main baton/play cannot re-arm ghost Performance (#105).
  G._deferPerfSpectaclePrev = null;
}

/** Preserve pre-outcome storage before painting a server board that removed cards. */
function holdLiveShowStorageBeforeOutcomePaint(prior, board) {
  rememberLiveShowPlayedLives(board, prior);
  const stage = board?.live_show?.stage;
  if (!['outcomes', 'judge', 'done'].includes(stage)) return;
  if (!prior || typeof liveStorageHasCards !== 'function' || !liveStorageHasCards(prior)) return;
  if (typeof ensureLivePostRevealBoardSnapshot === 'function') {
    ensureLivePostRevealBoardSnapshot(prior);
  }
  G._liveStorageOutcomePending = true;
  // Keep WR/Success destinations blank until post-judge flights hand off — otherwise
  // the outcomes paint shows chips at dest while held live storage still shows sources.
  if (typeof prepareLiveStorageExitDestPending === 'function') {
    prepareLiveStorageExitDestPending(prior, board);
  } else if (typeof prepareWrPileAnimPending === 'function') {
    prepareWrPileAnimPending(prior, board);
  }
}

/**
 * The server sends a performer's Member cards from Live storage to the Waiting Room
 * as their Live Start begins (reveal → live_start), before the performance screen
 * opens. Fly them out from the previous board here; otherwise the next paint just
 * empties the slots.
 */
async function playLiveShowEarlyStorageExits(prior, board, myId) {
  // A poll and the stage runner can both reach the same board; the second caller
  // waits for the flights instead of painting the slots empty underneath them.
  if (G._liveShowEarlyExitPromise) {
    try { await G._liveShowEarlyExitPromise; } catch (e) { /* first caller reports */ }
    return false;
  }
  const stage = board?.live_show?.stage;
  if (!stage || ['outcomes', 'judge', 'done'].includes(stage)) return false;
  if (!prior || document.hidden) return false;
  if (typeof liveStorageHasCards !== 'function' || !liveStorageHasCards(prior)) return false;
  if (typeof collectLiveStorageWrDiscards !== 'function'
      || typeof playLiveStorageWrDiscards !== 'function') return false;
  const latched = iid => typeof liveStorageDepartureLatched === 'function'
    && liveStorageDepartureLatched(iid);
  if (!collectLiveStorageWrDiscards(prior, board).some(m => !latched(m.iid))) return false;
  const run = playLiveStorageWrDiscards(prior, board, myId, { skipInitialRender: true });
  G._liveShowEarlyExitPromise = run;
  try {
    return await run;
  } catch (e) {
    if (typeof TCG_DEBUG !== 'undefined') TCG_DEBUG.log('live', 'early storage exits failed', e);
    return false;
  } finally {
    G._liveShowEarlyExitPromise = null;
  }
}

/**
 * Every card leaves Live storage only when the server leaves judge (ack → done).
 * Play Member→WR and Live→Success/WR once from the held storage board after
 * the winner / no-success verdict and spectacle chrome have finished.
 */
async function playLiveShowPostJudgeStorageExits(fromBoard, toBoard, myId) {
  if (!fromBoard || !toBoard || typeof playDeferredLiveStorageOutcomes !== 'function') {
    return false;
  }
  if (typeof liveStorageOutcomesAlreadyPlayed === 'function'
      && liveStorageOutcomesAlreadyPlayed(toBoard)) {
    if (typeof commitLiveRoundAfterOutcomes === 'function') {
      commitLiveRoundAfterOutcomes(toBoard);
    }
    return false;
  }
  const storageBoard = G._livePostRevealBoard || fromBoard;
  const ran = await playDeferredLiveStorageOutcomes(storageBoard, toBoard, myId, {
    kinds: 'all',
    skipInitialRender: true,
  });
  const sealed = typeof liveStorageOutcomesAlreadyPlayed === 'function'
    && liveStorageOutcomesAlreadyPlayed(toBoard);
  const stillNeeds = typeof liveStorageStillNeedsOutcomeExits === 'function'
    && liveStorageStillNeedsOutcomeExits(G._livePostRevealBoard || storageBoard, toBoard);
  if (ran || sealed || !stillNeeds) {
    if (typeof commitLiveRoundAfterOutcomes === 'function') {
      commitLiveRoundAfterOutcomes(toBoard);
    } else {
      G._liveStorageOutcomePending = false;
      G._livePostRevealBoard = null;
    }
  }
  return ran;
}

async function fetchLiveShowStateNow(opts = {}) {
  if (!G.roomId || !G.token || typeof parseGameApiResponse !== 'function') return null;
  try {
    // Must follow the room's locked origin (overflow VPS vs Hostinger). Bare `API`
    // stays on Hostinger and misses ranked/casual Redis rooms — both players then
    // stall mid-spectacle ("Checking hearts…") until a later safety poll.
    // Default resume=1 avoids heavy side-effects; allowHeal runs timeouts so a
    // parked "Checking hearts…" wait can still advance when an ack is missing.
    const allowHeal = !!opts.allowHeal;
    const base = (typeof tcgGameApiUrl === 'function')
      ? tcgGameApiUrl()
      : (typeof API !== 'undefined' ? API : './api.php');
    const resumeQ = allowHeal ? '' : '&resume=1';
    const r = await fetch(
      `${base}?action=get_state&room_id=${encodeURIComponent(G.roomId)}`
      + `&token=${encodeURIComponent(G.token)}&seq=0&poll=0${resumeQ}`
    );
    let d = await parseGameApiResponse(r);
    if (d?.error) return null;
    if (typeof alignSpectatorStageBoard === 'function') {
      d = alignSpectatorStageBoard(d);
    }
    return d;
  } catch (e) {
    TCG_DEBUG.warn('live', 'fetchLiveShowStateNow failed', e);
    return null;
  }
}

/** True once both performers finished Yell draws (safe to animate performance beat). */
function liveShowPerformanceYellReady(board) {
  if (!board) return false;
  if (board._perf_yell_both_done) return true;
  const stage = board.live_show?.stage;
  if (stage === 'outcomes' || stage === 'judge' || stage === 'done') return true;
  // 2nd performer Live Start runs after 1st Yell while live_show stays on performance.
  if (board.phase === 'live_start_effects') return false;
  if (board.pending_prompt) return false;
  const attempting = Array.isArray(board.live_attempt) ? board.live_attempt : [];
  const yr = (typeof perfYellRevealFor === 'function' ? perfYellRevealFor(board) : null)
    || board.yell_reveal
    || board._yell_reveal_snapshot
    || {};
  if (attempting.length === 0) {
    return ((yr.p1?.length || 0) + (yr.p2?.length || 0)) > 0;
  }
  return attempting.every((pid) => (yr[pid]?.length || 0) > 0);
}

/**
 * Server may log "performed Live!" and open a Live Success prompt while
 * live_show.stage is still `performance` (hearts resolved before outcomes).
 * Detect that so we never leave "Checking hearts…" up forever.
 */
function liveShowHeartsResolvedFromBoard(board) {
  if (!board) return false;
  const resolved = board._perf_hearts_resolved;
  if (resolved && typeof resolved === 'object' && Object.keys(resolved).length > 0) {
    return true;
  }
  if (board.phase === 'live_success_effects') return true;
  if (typeof tutorialLiveSpectacleNeedsHold === 'function' && tutorialLiveSpectacleNeedsHold()) {
    return false;
  }
  if (typeof liveRoundPerfLogsComplete === 'function' && liveRoundPerfLogsComplete(board)) {
    return true;
  }
  const start = typeof currentPerformanceRoundLogStart === 'function'
    ? currentPerformanceRoundLogStart(board)
    : 0;
  return (board.log || []).slice(start).some(e => / performed Live! Blades: /.test(e.msg || ''));
}

function liveShowOutcomesPresentedForTurn(turn) {
  if (turn == null) return false;
  return !!G._liveShowOutcomesPresentedTurns?.has(Number(turn));
}

function liveShowOutcomesPresentedForBoard(board, prior = null) {
  const roundKey = liveShowRoundKey(board, prior);
  if (roundKey != null && G._liveShowOutcomesPresentedRounds?.has(roundKey)) return true;
  const show = board?.live_show || prior?.live_show;
  if (show?.started_at != null) return false;
  return liveShowOutcomesPresentedForTurn(liveShowTurnFromBoards(board, prior));
}

function markLiveShowOutcomesPresented(turn) {
  if (turn == null || !Number.isFinite(Number(turn))) return;
  if (!G._liveShowOutcomesPresentedTurns) G._liveShowOutcomesPresentedTurns = new Set();
  G._liveShowOutcomesPresentedTurns.add(Number(turn));
}

function markLiveShowOutcomesPresentedForBoard(board, prior = null) {
  const roundKey = liveShowRoundKey(board, prior);
  if (roundKey != null) {
    if (!G._liveShowOutcomesPresentedRounds) G._liveShowOutcomesPresentedRounds = new Set();
    G._liveShowOutcomesPresentedRounds.add(roundKey);
  }
  markLiveShowOutcomesPresented(liveShowTurnFromBoards(board, prior));
}

/**
 * Hearts already in the log / Live Success prompt parked on performance —
 * play outcomes from the current board, then release chrome so the prompt can show.
 */
async function presentLiveShowOutcomesWhileSuccessPrompt(prior, board, myId) {
  const showTurn = liveShowTurnFromBoards(board, prior);
  perfClearHeartCheckHold();
  if (!liveShowOutcomesPresentedForBoard(board, prior)) {
    await presentOneLiveShowBeat(prior, board, myId, 'outcomes');
    markLiveShowOutcomesPresentedForBoard(board, prior);
  } else {
    const perfPrev = buildPerfSpectaclePrev(prior, board) || prior || board;
    await perfSeekPhase(perfPrev, board, myId, 'outcomes', { forward: true, animate: false });
    perfClearHeartCheckHold();
  }
  sealLiveShowSpectacleTurn(board, prior);
  if (G._perfSpectacleActive) perfCloseSpectacle();
  G.gameState = board;
  if (typeof ensurePendingPromptSurfaced === 'function') {
    ensurePendingPromptSurfaced(board, myId);
  }
}

/**
 * Hidden-hand spectators: flip the current performer's Live storage like an
 * in-game opponent reveal (both seats stay face-down until their turn).
 */
async function presentSpectatorHiddenLiveReveal(board, performer, myId) {
  if (!board?.players?.[performer] || typeof spectatorHandsHidden !== 'function' || !spectatorHandsHidden()) {
    await perfSleep(700);
    return;
  }
  const show = board.live_show;
  const beatKey = show
    ? `${show.turn}:${show.stage_seq}:reveal:${performer}`
    : `reveal:${performer}`;
  const flipGen = G._liveFlipGen || 0;
  const runnerEpoch = G._liveShowRunnerEpoch || 0;
  const revealStillCurrent = () => {
    if (flipGen !== (G._liveFlipGen || 0)) return false;
    if (runnerEpoch !== (G._liveShowRunnerEpoch || 0)) return false;
    const current = G.gameState?.live_show;
    if (!current) return false;
    return `${current.turn}:${current.stage_seq}:reveal:${current.performer}` === beatKey;
  };
  if (!G._spectatorHiddenRevealBeats) G._spectatorHiddenRevealBeats = new Set();
  if (G._spectatorHiddenRevealBeats.has(beatKey)) {
    await perfSleep(400);
    return;
  }
  const zone = board.players[performer].live_zone || [];
  const flipKeys = new Set();
  const preload = [];
  const playback = deepCloneState(board);
  playback.players[performer].live_zone = zone.map((c) => {
    if (!c?.instance_id || !isLiveStorageRevealCard(c)) return c ? { ...c } : c;
    const face = enrichCard({ ...c, revealed: true });
    flipKeys.add(`${performer}:${c.instance_id}`);
    preload.push(ensureCardImageLoaded(face));
    // Force face-down so render builds the flip shell even though the server
    // already marked these revealed for this performer's beat.
    return { ...face, revealed: false };
  });
  if (!flipKeys.size) {
    G._spectatorHiddenRevealBeats.add(beatKey);
    await perfSleep(700);
    return;
  }
  G._liveStorageRevealRunning = true;
  G._liveFlipScheduled = new Set();
  G._liveStorageRevealAnimCount = 0;
  G._liveRevealFlips = flipKeys;
  const prevState = G.gameState;
  try {
    G.gameState = playback;
    if (typeof renderGame === 'function') {
      renderGame(playback, { skipLog: true, skipPrompt: true });
    }
    if (typeof flushLiveStorageFlipScheduling === 'function') {
      flushLiveStorageFlipScheduling(myId);
    }
    await Promise.all(preload);
    if (!revealStillCurrent()) return;
    if (typeof flushLiveStorageFlipScheduling === 'function') {
      flushLiveStorageFlipScheduling(myId);
    }
    const flipWait = (typeof LIVE_STORAGE_FLIP_MS === 'number' ? LIVE_STORAGE_FLIP_MS : 520)
      + Math.max(0, flipKeys.size - 1)
      * (typeof LIVE_STORAGE_FLIP_STAGGER_MS === 'number' ? LIVE_STORAGE_FLIP_STAGGER_MS : 90);
    await perfSleep(Math.max(700, flipWait));
    if (!revealStillCurrent()) return;
    if (typeof waitForCardFlipsIdle === 'function') await waitForCardFlipsIdle();
  } finally {
    const stillCurrent = revealStillCurrent();
    if (flipGen === (G._liveFlipGen || 0)) {
      G._liveStorageRevealRunning = false;
      G._liveRevealFlips = new Set();
      G._liveFlipScheduled = new Set();
    }
    if (stillCurrent) {
      G._spectatorHiddenRevealBeats.add(beatKey);
      G.gameState = board || prevState;
      if (typeof renderGame === 'function') {
        renderGame(G.gameState, { skipLog: true, skipPrompt: true });
      }
    } else if (G.gameState && typeof sweepStaleLiveStorageFlipDom === 'function') {
      sweepStaleLiveStorageFlipDom(G.gameState, myId);
    }
  }
}

async function presentOneLiveShowBeat(prev, next, myId, stage) {
  if (liveShowPresentationCancelled()) {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    return;
  }
  if (stage === 'reveal') {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    // Per-performer reveal: board-render flips newly revealed storage; short readable beat.
    const who = next?.live_show?.performer;
    TCG_DEBUG.log('live', 'live_show reveal beat', { performer: who || null });
    if (typeof spectatorHandsHidden === 'function' && spectatorHandsHidden() && who) {
      await presentSpectatorHiddenLiveReveal(next, who, myId);
    } else {
      await perfSleep(700);
    }
    return;
  }
  if (stage === 'live_start') {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    // Keep seek cursor at closed so performance → yell_opp still fades columns in.
    G._perfSpectaclePhase = 'closed';
    await perfSleep(350);
    return;
  }
  const target = LIVE_SHOW_TO_PERF_PHASE[stage];
  if (!target) return;
  if (liveShowPresentationCancelled()) return;
  const showTurn = liveShowTurnFromBoards(next, prev);
  const perfPrev = buildPerfSpectaclePrev(prev, next) || prev || next;
  // Performance yell/hearts: once per show. Later outcomes/judge still animate.
  if (stage === 'performance' && liveShowPerformancePresentedForBoard(next, prev)) {
    const phasePastYells = G._perfSpectaclePhase
      && G._perfSpectaclePhase !== 'closed'
      && perfPhaseIdx(G._perfSpectaclePhase) >= perfPhaseIdx('yell_opp');
    // Sticky seal without a completed climb → unmark and play yells (skip→hearts bug).
    if (!phasePastYells && !liveShowHeartsResolvedFromBoard(next)) {
      TCG_DEBUG.log('live', 'performance seal without yell climb — replaying', { showTurn });
      if (typeof unmarkLiveShowPerformancePresented === 'function') {
        unmarkLiveShowPerformancePresented(showTurn);
      } else if (G._liveShowPerfPresentedTurns && showTurn != null) {
        G._liveShowPerfPresentedTurns.delete(showTurn);
      }
      const roundKey = typeof liveShowRoundKey === 'function' ? liveShowRoundKey(next, prev) : null;
      if (roundKey != null && G._liveShowPerfPresentedRounds) {
        G._liveShowPerfPresentedRounds.delete(roundKey);
      }
      // Fall through to animated climb below.
    } else {
      TCG_DEBUG.log('live', 'skip duplicate performance beat', { showTurn });
      await perfSeekPhase(perfPrev, next, myId, 'yell_opp', { forward: true, animate: false });
      // Hearts may already be logged (Live Success prompt parked on performance).
      // Re-arming Checking hearts here softlocks the splash against the log.
      const isObserver = !!G.isSpectator
        || (typeof isReplayViewing === 'function' && isReplayViewing());
      if (isObserver || liveShowHeartsResolvedFromBoard(next)) {
        perfClearHeartCheckHold();
      } else {
        perfShowHeartCheckHold();
      }
      return;
    }
  }
  // Outcomes already shown while a Live Success prompt held stage=performance.
  if (stage === 'outcomes' && liveShowOutcomesPresentedForBoard(next, prev)) {
    TCG_DEBUG.log('live', 'skip duplicate outcomes beat', { showTurn });
    await perfSeekPhase(perfPrev, next, myId, 'outcomes', { forward: true, animate: false });
    perfClearHeartCheckHold();
    return;
  }
  // The server has resolved Member bluffs at outcomes, but presentation keeps
  // every card latched in storage through the winner / no-success verdict.
  if (stage === 'outcomes'
      && typeof playDeferredLiveStorageOutcomes === 'function') {
    if (typeof ensureLivePostRevealBoardSnapshot === 'function') {
      ensureLivePostRevealBoardSnapshot(prev);
    }
    G._liveStorageOutcomePending = true;
  }
  await perfSeekPhase(perfPrev, next, myId, target, { forward: true, animate: true });
  if (liveShowPresentationCancelled()) {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    return;
  }
  if (stage === 'performance') {
    markLiveShowPerformancePresentedForBoard(next, prev);
    // Heart resolution happens on the server only after this beat is acked — keep
    // the spectacle alive with a readable "Checking hearts…" hold so the gap
    // before success/fail (and PvP opponent-ack wait) isn't dead air.
    // Spectators / replay never ack — parking on Checking hearts softlocks until refresh.
    const isObserver = !!G.isSpectator
      || (typeof isReplayViewing === 'function' && isReplayViewing());
    if (isObserver || liveShowHeartsResolvedFromBoard(next)) {
      perfClearHeartCheckHold();
    } else {
      perfShowHeartCheckHold();
    }
  }
  if (stage === 'outcomes') {
    perfClearHeartCheckHold();
    markLiveShowOutcomesPresentedForBoard(next, prev);
  }
  if (stage === 'judge') {
    perfClearHeartCheckHold();
    markLiveShowJudgePresented(showTurn);
    sealLiveShowSpectacleTurn(next, perfPrev);
    G._postSpectacleSplashPause = true;
    // Observers never ack through to stage=done, so close after the final beat.
    if (G.isSpectator || (typeof isReplayViewing === 'function' && isReplayViewing())) {
      if (G._perfSpectacleActive) perfCloseSpectacle();
    }
  }
}

/**
 * Drive the persisted server live_show cursor. Chains player acks inline so a
 * still-open spectacle cannot block the poll loop and freeze CPU matches.
 * Spectators seek the current beat only (they do not ack).
 */
async function presentServerLiveShowStage(prev, next, myId) {
  if (G._liveShowRunnerActive) return false;
  // New intentional run — clear sticky abort from a prior tab catch-up close.
  G._perfSpectacleAborted = false;
  if (liveShowPresentationCancelled()) {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    return false;
  }
  const initial = next?.live_show;
  if (!initial?.stage) return false;
  if (initial.stage === 'done') {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    sealLiveShowSpectacleTurn(next, prev);
    return false;
  }
  // Judge already presented + acked by this client — the server is just waiting
  // for the opponent (up to 25s). Don't re-enter the runner / re-hold polls each
  // poll; keep chrome closed and let normal polling carry us to stage=done.
  if (initial.stage === 'judge'
      && !G.isSpectator
      && G._liveShowAckedKey === liveShowBeatKey(initial)) {
    if (G._perfSpectacleActive) perfCloseSpectacle();
    sealLiveShowSpectacleTurn(next, prev);
    return false;
  }

  const runnerEpoch = bumpLiveShowRunnerEpoch();
  G._liveShowRunnerActive = true;
  G._liveRoundPlaybackActive = true;
  holdLivePolls();
  let board = next;
  let prior = prev;
  // Set once this runner knows the match ended inside the show; see holdShowForFinish.
  let finishHeld = false;
  // From the moment the runner holds a finished board until applyFinishedState takes it
  // over, the poll gate has to leave the show alone. For a finished G.gameState the gate
  // closes the show panel, clears the presentation flags and lets a poll through unless
  // this flag is up, and the verdict / storage steps below make the finished board
  // current as they commit. Seen in a CPU match without the hold: the gate cut in mid
  // verdict, the poll delivered the same finished board with a finished "previous"
  // board, and the final Success celebration was skipped.
  // The board is also registered with the match watchdog the way onState registers a
  // finished state, so its "finished, no win screen" net covers this stretch too.
  const holdShowForFinish = (finishedBoard) => {
    finishHeld = true;
    G._finishLivePresentationActive = true;
    G._finishedSeenState = finishedBoard;
    G._finishedSeenRoom = G.roomId;
  };
  // A replay follows recorded frames and opens its end screen by its own "last step" rule
  // (finished-replay branch of applyStateUpdateInner). A finished frame is taken in like
  // any other board there and never handed to applyFinishedState.
  const replayViewing = () => typeof isReplayViewing === 'function' && isReplayViewing();
  try {
    for (let step = 0; step < 10; step++) {
      if (runnerEpoch !== G._liveShowRunnerEpoch) {
        // Tab catch-up / newer runner superseded us — leave chrome alone.
        break;
      }
      if (liveShowPresentationCancelled()) {
        if (G._perfSpectacleActive) perfCloseSpectacle();
        break;
      }
      // A match-ending board is never presented, acked or made current in this loop.
      // Its verdict is played after the loop and the finally block hands it to
      // applyFinishedState (see both).
      if (board?.status === 'finished') break;
      const show = board?.live_show;
      if (!show?.stage || show.stage === 'done') {
        // live_show cleared / done before this client painted judge (common on CPU
        // when a single human ack advances the cursor). Play Win/Loss chrome first.
        if (typeof ensureLiveRoundJudgeResultsPresented === 'function') {
          await ensureLiveRoundJudgeResultsPresented(prior || next, board, myId);
        }
        if (G._perfSpectacleActive) perfCloseSpectacle();
        sealLiveShowSpectacleTurn(board, prior);
        break;
      }

      // Skills (Live Start / Yell / Success) must resolve on the mat first.
      if (board.pending_prompt) {
        if (G._perfSpectacleActive
            && (show.stage === 'reveal' || show.stage === 'live_start')) {
          perfCloseSpectacle();
        } else if (G._perfSpectacleActive && isPerformanceSkillPromptOnMat(board)) {
          // Yell skill (PSYCHIC FIRE Wait pick…) must resolve on the mat before hearts.
          perfClearHeartCheckHold();
          perfCloseSpectacle();
        } else if (
          G._perfSpectacleActive
          && show.stage === 'performance'
          && isDeferredLiveSuccessPrompt(board)
          && liveShowHeartsResolvedFromBoard(board)
        ) {
          // Hearts already logged; stage stays on performance until Live Success
          // prompts finish. Present outcomes now so visuals match the log, then
          // release chrome so the prompt is not deferred forever behind Checking hearts.
          TCG_DEBUG.log('live', 'live_show outcomes while Live Success prompt', {
            prompt: board.pending_prompt?.type,
            phase: board.phase,
          });
          await presentLiveShowOutcomesWhileSuccessPrompt(prior, board, myId);
          break;
        } else if (G._perfHeartCheckHold) {
          // Don't leave Checking hearts up when breaking for other prompts.
          perfClearHeartCheckHold();
        }
        G.gameState = board;
        break;
      }

      // Performance cursor parks after the 1st Yell while the 2nd performer still
      // runs Live Start → Yell. Wait until both Yell draws exist before animating.
      if (show.stage === 'performance' && !liveShowPerformanceYellReady(board)) {
        TCG_DEBUG.log('live', 'live_show performance waiting for both Yells', {
          phase: board.phase,
          bothDone: !!board._perf_yell_both_done,
        });
        G.gameState = board;
        break;
      }

      const key = liveShowBeatKey(show);
      if (!G._liveShowPresentedKeys) G._liveShowPresentedKeys = new Set();
      if (G._liveShowPresentedKey !== key && !G._liveShowPresentedKeys.has(key)) {
        await presentOneLiveShowBeat(prior, board, myId, show.stage);
        if (runnerEpoch !== G._liveShowRunnerEpoch || liveShowPresentationCancelled()) {
          if (runnerEpoch === G._liveShowRunnerEpoch && G._perfSpectacleActive) {
            perfCloseSpectacle();
          }
          break;
        }
        G._liveShowPresentedKey = key;
        G._liveShowPresentedKeys.add(key);
      }

      // Spectators / replay follow the cursor; players advance it.
      // Keep observing via polls (pollPresentationBlocked allows live_show sync).
      if (G.isSpectator || (typeof isReplayViewing === 'function' && isReplayViewing())) {
        G.gameState = board;
        // Terminal beat: observers leave chrome open forever without this close
        // (they break before the player ack loop that reaches stage=done).
        if (show.stage === 'judge' || show.stage === 'done') {
          if (G._perfSpectacleActive) perfCloseSpectacle();
          break;
        }
        if (show.stage === 'performance') {
          // Never park observers on Checking hearts — they cannot live_show_ack.
          perfClearHeartCheckHold();
          // Catch up if players already advanced while we animated Performance.
          let advanced = await fetchLiveShowStateNow();
          const waitStart = performance.now();
          while (
            advanced
            && advanced.status !== 'finished'
            && advanced.live_show?.stage === 'performance'
            && !liveShowHeartsResolvedFromBoard(advanced)
            && !G._perfSpectacleAborted
            && (performance.now() - waitStart < 2500)
          ) {
            await perfSleep(150);
            const again = await fetchLiveShowStateNow({
              allowHeal: performance.now() - waitStart > 900,
            });
            if (again && (again.seq ?? 0) >= (advanced.seq ?? 0)) advanced = again;
          }
          if (advanced && (advanced.seq ?? 0) >= (board.seq ?? 0)) {
            if (advanced.status === 'finished' && !replayViewing()) {
              // Match over: keep it out of G.gameState / lastSeq; the finally block hands it on.
              prior = board;
              board = advanced;
              break;
            }
            const nextStage = advanced.live_show?.stage;
            const mainish = ['main_first', 'main_second', 'active_first', 'active_second']
              .includes(String(advanced.phase || ''));
            if (nextStage && nextStage !== 'performance' && nextStage !== 'done') {
              prior = board;
              board = advanced;
              G.gameState = board;
              G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);
              if (typeof renderGame === 'function') {
                renderGame(board, { skipLog: true, skipPrompt: true });
              }
              continue;
            }
            if (!nextStage || nextStage === 'done' || mainish) {
              prior = board;
              board = advanced;
              G.gameState = board;
              G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);
              if (G._perfSpectacleActive) perfCloseSpectacle();
              sealLiveShowSpectacleTurn(board, prior);
              if (typeof renderGame === 'function') {
                renderGame(board, { skipLog: true, skipPrompt: true });
              }
              break;
            }
          }
        }
        break;
      }

      if (G._liveShowAckedKey === key) {
        // Already acked this beat — wait for the next polled stage.
        // Judge is the final beat: the verdict was shown + acked, so don't hold
        // #perf-spectacle open waiting for the opponent's ack / ~25s server timeout.
        if (show.stage === 'judge') {
          // Already acked this judge beat — only seal if chrome actually played.
          // Never mark judge presented here alone (that skipped Win/Loss recovery).
          perfClearHeartCheckHold();
          if (G._perfSpectacleActive) perfCloseSpectacle();
          if (liveShowJudgePresentedForTurn(liveShowTurnFromBoards(board, prior))) {
            sealLiveShowSpectacleTurn(board, prior);
          }
        } else if (show.stage === 'performance') {
          // Still waiting on opponent (or heart resolution) — keep the bridge up
          // only until hearts are actually logged. Live Success prompts park on
          // performance after hearts resolve; re-holding Checking hearts softlocks.
          if (G._perfSpectacleActive) {
            perfEnsureColumnsVisible();
            if (liveShowHeartsResolvedFromBoard(board)) {
              perfClearHeartCheckHold();
            } else {
              perfShowHeartCheckHold();
            }
          }
        } else if (G._perfSpectacleActive) {
          perfEnsureColumnsVisible();
        }
        G.gameState = board;
        break;
      }

      G._liveShowAckedKey = key;
      if (show.stage === 'performance') {
        if (!liveShowHeartsResolvedFromBoard(board)) {
          perfShowHeartCheckHold();
        } else {
          perfClearHeartCheckHold();
        }
      }
      try {
        await apiPost('action', {
          room_id: G.roomId,
          token: G.token,
          type: 'live_show_ack',
          data: { stage_seq: show.stage_seq },
        }, { silent: true });
      } catch (e) {
        const msg = String(e?.message || e || '');
        // Stale ack after server cleared live_show — pull and continue (no error popup).
        if (/no live show is active/i.test(msg)) {
          TCG_DEBUG.warn('live', 'live_show_ack stale — already cleared', e);
          const healed = await fetchLiveShowStateNow({ allowHeal: true });
          if (healed && (healed.seq ?? 0) >= (board.seq ?? 0)) {
            prior = board;
            board = healed;
            // (Kept as a defence: the current server answers a stale ack without an
            // error.) A finished board stays out of G.gameState / lastSeq; the finally
            // block hands it on.
            if (board.status !== 'finished') {
              G.gameState = board;
              G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);
            }
          }
          G._liveShowAckedKey = null;
          break;
        }
        TCG_DEBUG.warn('live', 'live_show_ack failed', e);
        G._liveShowAckedKey = null;
        break;
      }

      // Judge just presented + acked. Give a short readable beat, then stop
      // holding chrome open — server still waits for the opponent, but the player
      // should not be stuck on the spectacle until both ack / the 25s timeout.
      if (show.stage === 'judge') {
        markLiveShowJudgePresented(liveShowTurnFromBoards(board, prior));
        await perfSleep(1400);
        if (G._perfSpectacleActive) perfCloseSpectacle();
        sealLiveShowSpectacleTurn(board, prior);
        // Opponent may still be on judge; fetch once so Success/WR flights can start
        // as soon as winners are applied (stage=done / live_show unset).
        const afterJudge = await fetchLiveShowStateNow({ allowHeal: true });
        if (afterJudge && (afterJudge.seq ?? 0) >= (board.seq ?? 0)) {
          const nextStage = afterJudge.live_show?.stage;
          if (!nextStage || nextStage === 'done') {
            // The storage exits commit afterJudge as the current board.
            if (afterJudge.status === 'finished') holdShowForFinish(afterJudge);
            await playLiveShowPostJudgeStorageExits(board, afterJudge, myId);
            prior = board;
            board = afterJudge;
            // Match-ending 3rd Success: never soft-bump lastSeq on finished — that
            // skips applyFinishedState (win triumph / owed result recovery). It is not
            // called from here either: the finish path waits for the Live presentation
            // to go idle, and this runner still holds "playback" until its finally block.
            if (board.status === 'finished') break;
            G.gameState = board;
            G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);
          }
        }
        break;
      }

      // After performance, poll briefly while the heart-check bridge is up so a
      // fast CPU/Hostinger advance doesn't leave a blank gap before outcomes.
      let advanced = await fetchLiveShowStateNow();
      // Reveal / Live Start: retry fetch so a transient miss cannot softlock (#397).
      if (!advanced && (show.stage === 'reveal' || show.stage === 'live_start')) {
        for (let retry = 0; retry < 3 && !advanced; retry++) {
          await perfSleep(120);
          advanced = await fetchLiveShowStateNow({ allowHeal: retry === 2 });
        }
      }
      if (show.stage === 'performance') {
        const waitStart = performance.now();
        const minBridgeMs = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 280 : 650;
        // Allow server heal / opponent ack enough time — 4s was cutting into PvP
        // softlocks when hearts were slow to land.
        while (
          !G._perfSpectacleAborted
          && advanced
          // A forfeit can finish the room and leave the stage on the board.
          && advanced.status !== 'finished'
          && (advanced.live_show?.stage === 'performance')
          && (performance.now() - waitStart < 8000)
        ) {
          await perfSleep(120);
          const again = await fetchLiveShowStateNow({
            // After ~1s still on performance, allow server live_show timeout heal
            // (resume=1 alone skipped applyPhaseTimeouts and softlocked PvP).
            allowHeal: performance.now() - waitStart > 1000,
          });
          if (again && (again.seq ?? 0) >= (advanced.seq ?? 0)) advanced = again;
          if (advanced?.status === 'finished') break;
          if (['outcomes', 'judge', 'done'].includes(advanced?.live_show?.stage)) break;
          if (liveShowHeartsResolvedFromBoard(advanced)) break;
          // Win/Loss Success pick parked on performance — stop waiting on hearts splash.
          if (advanced?.pending_prompt?.type === 'pick_judge_success_live') break;
        }
        const elapsed = performance.now() - waitStart;
        if (elapsed < minBridgeMs) await perfSleep(minBridgeMs - elapsed);
        if (advanced && liveShowHeartsResolvedFromBoard(advanced)) {
          perfClearHeartCheckHold();
          G._liveRoundPostSpectacleReady = true;
        }
        if (advanced?.pending_prompt?.type === 'pick_judge_success_live'
            && advanced.pending_prompt.responder === myId) {
          perfClearHeartCheckHold();
          G._liveRoundPostSpectacleReady = true;
          if (typeof ensurePendingPromptSurfaced === 'function') {
            ensurePendingPromptSurfaced(advanced, myId);
          }
        }
      }
      if (!advanced) break;
      if ((advanced.seq ?? 0) < (board.seq ?? 0)) break;
      prior = board;
      board = advanced;
      // Match over (a third Success Live is finished by the server on this very fetch).
      // Storing a finished board here and moving lastSeq past it hid it from the poll
      // loop, so the win screen waited for the 30 s watchdog. The finally block hands
      // it to applyFinishedState instead.
      if (board.status === 'finished') break;
      if (typeof playLiveShowEarlyStorageExits === 'function') {
        await playLiveShowEarlyStorageExits(prior, board, myId);
      }
      G.gameState = board;
      G.lastSeq = Math.max(G.lastSeq ?? 0, board.seq ?? 0);

      // Paint between beats so Live Start prompts / mat updates are visible.
      if (typeof renderGame === 'function') {
        holdLiveShowStorageBeforeOutcomePaint(prior, board);
        renderGame(board, {
          skipLog: true,
          skipPrompt: !!board.pending_prompt && board.pending_prompt.responder !== myId,
        });
      }
    }
    // The match ended inside this show. Play the verdict this client still owes while
    // the runner owns the show (flags up, polls held): a third Success Live is finished
    // by the server on the fetch after the outcomes beat, so the judge beat is never
    // served and this is the only place Win/Loss is painted for it (#398 / #399).
    // A resigned match has no verdict, and a forfeit that left a stale stage on the
    // board never reached one.
    if (board?.status === 'finished'
        && !replayViewing()
        && runnerEpoch === G._liveShowRunnerEpoch
        && !liveShowPresentationCancelled()) {
      holdShowForFinish(board);
      const endStage = board.live_show?.stage;
      const resigned = typeof gameResignedBy === 'function' && !!gameResignedBy(board);
      if (!resigned
          && (!endStage || endStage === 'done')
          && typeof ensureLiveRoundJudgeResultsPresented === 'function') {
        await ensureLiveRoundJudgeResultsPresented(prior || next, board, myId);
      }
    }
  } finally {
    // An applyFinishedState that is already running got the finished state some other
    // way (push, forced pull); it is waiting for this runner and opens the win screen.
    const finishApplyRunning = (G._finishApplyInFlight || 0) > 0;
    // A finished board that belongs to applyFinishedState (never a replay frame).
    const finishForApply = board?.status === 'finished' && !replayViewing();
    if (runnerEpoch === G._liveShowRunnerEpoch) {
      G._liveShowRunnerActive = false;
      G._liveRoundPlaybackActive = false;
    }
    if (runnerEpoch !== G._liveShowRunnerEpoch) {
      // Superseded by tab catch-up / a newer runner — leave chrome alone.
    } else if (liveShowPresentationCancelled()) {
      if (G._perfSpectacleActive) perfCloseSpectacle();
    } else {
      const stage = board?.live_show?.stage;
      const isObserver = !!G.isSpectator
        || (typeof isReplayViewing === 'function' && isReplayViewing());
      // Judge is the final on-screen beat. Once it has been presented (and, for
      // players, acked), close — don't leave chrome up waiting for stage=done,
      // which only arrives after both acks or the 25s server timeout.
      const judgePresentedAndAcked = stage === 'judge'
        && (isObserver || G._liveShowAckedKey === liveShowBeatKey(board?.live_show));
      // Cursor gone / done without a painted verdict — recover before seal (CPU).
      if ((!stage || stage === 'done')
          && board
          && !finishForApply
          && typeof ensureLiveRoundJudgeResultsPresented === 'function'
          && liveRoundResultsPresentationOwed(prior || next, board)) {
        await ensureLiveRoundJudgeResultsPresented(prior || next, board, myId);
      }
      // The match ended inside this Live show. This is the one place the runner hands
      // the finished board to applyFinishedState (win screen, final Success celebration):
      //  - after the runner flags above are cleared. The finish path waits for the Live
      //    presentation to go idle, and waited 12-15 s on this very runner when it was
      //    called from inside the loop;
      //  - never when applyFinishedState is already running (finishApplyRunning above).
      // There is no await between here and the call, so the poll gate gets no turn
      // between the runner letting go and applyFinishedState raising its own flag.
      // G.gameState is deliberately not consulted: the verdict and the post-judge
      // storage exits commit the finished board before this point, and the loop used
      // to store it as well, which made this check skip the finish (#398 / #399 follow-up).
      const finishOwed = finishForApply
        && !finishApplyRunning
        && typeof applyFinishedState === 'function';
      // A finished match has no show left to wait for: leave the round the way a
      // finished state from the poll loop finds it (chrome closed, turn sealed). Also when
      // a finish is already being applied: it is waiting for this panel to go away.
      if (finishForApply || !stage || stage === 'done' || stage === 'reveal' || stage === 'live_start'
          || judgePresentedAndAcked) {
        if (G._perfSpectacleActive) perfCloseSpectacle();
      }
      if (!stage || stage === 'done' || judgePresentedAndAcked) {
        sealLiveShowSpectacleTurn(board || next, prior);
      }
      if (finishOwed) {
        await applyFinishedState(board, prior || next);
      } else if ((!stage || stage === 'done') && board && prior && !finishForApply) {
        // (A finished board is left to the applyFinishedState that is already running;
        // it plays the storage exits it still owes.)
        await playLiveShowPostJudgeStorageExits(prior, board, myId);
      }
    }
    // Let go of the hold when nothing took the finish over (cancelled, superseded).
    // applyFinishedState lowers the flag itself when it ends.
    if (finishHeld && !((G._finishApplyInFlight || 0) > 0)) {
      G._finishLivePresentationActive = false;
    }
    if (runnerEpoch === G._liveShowRunnerEpoch) {
      releaseLivePollsAndFlush();
    }
    // If we exited while still owed a reveal/live_start ack (no prompt), re-enter
    // immediately — CPU solo used to sit until the 90s stall heal (#397 / #383).
    if (runnerEpoch === G._liveShowRunnerEpoch
        && !G.isSpectator
        && !(typeof isReplayViewing === 'function' && isReplayViewing())) {
      const stuck = board?.live_show || G.gameState?.live_show;
      const stuckStage = stuck?.stage;
      if (stuckStage
          && (stuckStage === 'reveal' || stuckStage === 'live_start')
          && !board?.pending_prompt
          && !G.gameState?.pending_prompt
          && G._liveShowAckedKey !== liveShowBeatKey(stuck)) {
        setTimeout(() => {
          if (G._liveShowRunnerActive) return;
          const s = G.gameState;
          if (!s?.live_show?.stage) return;
          if (s.live_show.stage !== 'reveal' && s.live_show.stage !== 'live_start') return;
          if (s.pending_prompt) return;
          if (G._liveShowAckedKey === liveShowBeatKey(s.live_show)) return;
          TCG_DEBUG.warn('live', 're-enter live_show runner for stuck early beat', {
            stage: s.live_show.stage,
            stage_seq: s.live_show.stage_seq,
          });
          void presentServerLiveShowStage(s, s, G.playerId);
        }, 80);
      }
    }
  }
  return true;
}

function shouldSuppressLiveJudgeMatOverlay(s) {
  if (!s || !bothPlayersClearedLiveThisRound(s)) return false;
  if (liveJudgePresentationPending(s)) return true;
  if (G._postSpectacleSplashPause) return true;
  if (G._perfSpectacleDoneKey) {
    const perfPrev = buildPerfSpectaclePrev(null, s);
    if (perfPrev && G._perfSpectacleDoneKey === perfSpectacleTurnKey(perfPrev, s)) return true;
  }
  return false;
}

function updateLiveJudgeOverlay(s, me, opp, myId) {
  const root = el('live-judge-overlay');
  if (!root || !me || !opp) return;
  if (liveJudgePresentationPending(s) || G._skipJudgeOverlay) {
    root.classList.remove('show');
    root.hidden = true;
    return;
  }
  if (shouldSuppressLiveJudgeMatOverlay(s)) {
    root.classList.remove('show');
    root.hidden = true;
    return;
  }
  const bothCleared = bothPlayersClearedLiveThisRound(s);
  const show = (G._liveJudgeOverlayHold && bothCleared)
    || (isLiveJudgePhase(s) && bothCleared);
  root.classList.toggle('show', show);
  root.hidden = !show;
  if (!show) return;
  const cached = G._liveJudgeOverlayHold && G._liveJudgeScores;
  const oppId = myId === 'p1' ? 'p2' : 'p1';
  el('ljo-my-scr').textContent = cached ? G._liveJudgeScores.my : judgeLiveTotalScore(s, myId, me.live_zone);
  el('ljo-op-scr').textContent = cached ? G._liveJudgeScores.opp : judgeLiveTotalScore(s, oppId, opp.live_zone);
  const myLbl = el('ljo-my-lbl');
  const opLbl = el('ljo-op-lbl');
  if (myLbl || opLbl) {
    if (perfIsObserverView()) {
      if (myLbl) myLbl.textContent = String(me?.name || 'Player').trim() || 'Player';
      if (opLbl) opLbl.textContent = String(opp?.name || 'Player').trim() || 'Player';
    } else {
      if (myLbl) myLbl.textContent = (typeof t === 'function' ? t('live.yourScore') : null) || 'Your Score';
      if (opLbl) opLbl.textContent = (typeof t === 'function' ? t('live.oppScore') : null) || 'Opp Score';
    }
  }
}

function notifyBannerIdleWaiters() {
  const waiters = G._bannerIdleWaiters || [];
  G._bannerIdleWaiters = [];
  waiters.forEach(r => r());
}

/** Soft-clear a drained-but-stuck banner pump so waiters cannot hang forever. */
function ensureBannerPumpNotStuck(reason = 'idle-check') {
  if (!G._bannerActive) return false;
  if ((G._bannerQueue || []).length > 0) return false;
  const root = el('center-banner');
  const showing = !!root?.classList.contains('show');
  // Active with nothing queued and no visible splash = abandoned drain
  // (often from an overwritten showCenterBannerNow promise).
  if (!showing) {
    TCG_DEBUG.warn('banner', 'clear stuck _bannerActive', reason);
    cancelCenterBannerAutoDismiss();
    resolveCenterBannerShow();
    G._bannerActive = false;
    notifyBannerIdleWaiters();
    return true;
  }
  return false;
}

function waitForBannersIdle(timeoutMs = 8000) {
  ensureBannerPumpNotStuck('wait-enter');
  if (!G._bannerActive && G._bannerQueue.length === 0) return Promise.resolve();
  return new Promise(resolve => {
    let settled = false;
    const done = () => {
      if (settled) return;
      settled = true;
      resolve();
    };
    G._bannerIdleWaiters = G._bannerIdleWaiters || [];
    G._bannerIdleWaiters.push(done);
    const started = performance.now();
    const tick = () => {
      if (settled) return;
      ensureBannerPumpNotStuck('wait-tick');
      if (!G._bannerActive && (G._bannerQueue || []).length === 0) {
        done();
        return;
      }
      if (performance.now() - started >= timeoutMs) {
        TCG_DEBUG.warn('banner', 'waitForBannersIdle timeout — force clear', {
          active: G._bannerActive,
          queued: (G._bannerQueue || []).length,
        });
        clearCenterBannerQueue();
        done();
        return;
      }
      setTimeout(tick, 120);
    };
    setTimeout(tick, 120);
  });
}

function scheduleLiveStorageFlip(cardEl, flipKey, flipKeys, staggerMs = 0, layoutPrefix = 'opp') {
  if (shouldSuppressLiveStorageFlipsNow()) return;
  if (flipKeys && !flipKeys.has(flipKey)) return;
  scheduleCardFlipReveal(cardEl, flipKey, flipKeys, {
    staggerMs,
    durationMs: LIVE_STORAGE_FLIP_MS,
    requireLiveStorageFlip: true,
  });
}

function ensureLiveStorageFlipScheduled(cardEl, card, flipKey, flipKeys, staggerMs, prefix) {
  if (!cardEl || cardEl.classList.contains('revealed')) return;
  if (!cardEl.classList.contains('live-storage-flip')) return;
  if (shouldSuppressLiveStorageFlipsNow()) return;
  if (flipKeys && !flipKeys.has(flipKey)) return;
  G._liveFlipScheduled = G._liveFlipScheduled || new Set();
  if (G._liveFlipScheduled.has(flipKey)) return;
  const flipGen = G._liveFlipGen || 0;
  ensureCardImageLoaded(card).finally(() => {
    if (flipGen !== (G._liveFlipGen || 0)) return;
    if (shouldSuppressLiveStorageFlipsNow()) return;
    if (flipKeys && !flipKeys.has(flipKey)) return;
    if (!cardEl.isConnected || cardEl.classList.contains('revealed')) return;
    if (!cardEl.classList.contains('live-storage-flip')) return;
    requestAnimationFrame(() => {
      if (flipGen !== (G._liveFlipGen || 0) || shouldSuppressLiveStorageFlipsNow()) return;
      layoutLiveSlots(prefix);
      requestAnimationFrame(() => {
        if (flipGen !== (G._liveFlipGen || 0) || shouldSuppressLiveStorageFlipsNow()) return;
        scheduleLiveStorageFlip(cardEl, flipKey, flipKeys, staggerMs, prefix);
      });
    });
  });
}

function scheduleStageFlipReveal(cardEl, flipKey, flipKeys) {
  scheduleCardFlipReveal(cardEl, flipKey, flipKeys, {
    durationMs: STAGE_FLIP_MS,
    settleOnAbort: true,
  });
}

function shouldShowMatchSplash() {
  if (G.isTutorial) return false;
  if (!G.roomId) return false;
  if (G._presentationAborted) return false;
  if (!el('screen-game')?.classList.contains('active')) return false;
  return true;
}

function queueCenterBanner(opts) {
  if (!opts?.title && !opts?.titleKey) return;
  if (!shouldShowMatchSplash()) return;
  // Hard gate: Main / turn-begin / Live Set splashes cannot enqueue while the director owns the round.
  if (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.blocksPhaseBanners()) {
    const key = String(opts.titleKey || '');
    const title = String(opts.title || '');
    const kind = String(opts.kind || '');
    const isPerfSplash = key === 'phaseBanner.performanceTitle'
      || /performance/i.test(title);
    const isMainOrTurn = kind === 'phase'
      || /phaseBanner\.(your|their)Main/.test(key)
      || /phaseBanner\.(your|their)Live/.test(key)
      || /Main Phase|Live Phase|Turn \d+/i.test(title)
      || key === 'splash.turn';
    // "No Lives played this turn" is the round's own banner, not one cutting into it. Held
    // back with the rest, the round passed without a word.
    if (isMainOrTurn && !isPerfSplash && key !== 'splash.noLives') {
      TCG_DEBUG.log('banner', 'blocked by director', key || title, LiveRoundDirector.step);
      return;
    }
  }
  // "Turn N" is announced from the log line and from the turn-start path; when an update is
  // slow both can fire for the same turn. Show it once.
  if (opts.titleKey === 'splash.turn' && opts.titleVars?.turn != null) {
    const turnKey = `${G.roomId || ''}:${opts.titleVars.turn}`;
    if (G._turnSplashKey === turnKey && Date.now() - (G._turnSplashAt || 0) < 8000) {
      TCG_DEBUG.log('banner', 'skip repeated turn splash', turnKey);
      return;
    }
    G._turnSplashKey = turnKey;
    G._turnSplashAt = Date.now();
  }
  const loc = localizeBannerSpec(opts);
  TCG_DEBUG.log('banner', 'queue', loc.title, loc.subtitle || '', `(q=${(G._bannerQueue?.length || 0) + 1})`);
  G._bannerQueue.push({ ...opts, title: loc.title, subtitle: loc.subtitle, detail: loc.detail });
  if (!G._bannerActive) drainCenterBannerQueue();
}

function drainCenterBannerQueue() {
  const gen = G._bannerDrainGen || 0;
  G._bannerActive = true;
  const next = () => {
    if (gen !== (G._bannerDrainGen || 0)) {
      G._bannerActive = false;
      notifyBannerIdleWaiters();
      return;
    }
    const b = G._bannerQueue.shift();
    if (!b) {
      G._bannerActive = false;
      notifyBannerIdleWaiters();
      return;
    }
    showCenterBannerNow(b).then(() => {
      if (gen !== (G._bannerDrainGen || 0)) {
        // clearCenterBannerQueue already handled idle notify for the new gen.
        return;
      }
      setTimeout(next, 70);
    }).catch((e) => {
      TCG_DEBUG.warn('banner', 'showCenterBannerNow failed', e);
      if (gen !== (G._bannerDrainGen || 0)) return;
      G._bannerActive = false;
      notifyBannerIdleWaiters();
      setTimeout(() => {
        if (gen === (G._bannerDrainGen || 0) && (G._bannerQueue || []).length) {
          drainCenterBannerQueue();
        }
      }, 70);
    });
  };
  next();
}

function cancelCenterBannerAutoDismiss() {
  clearTimeout(G._cbTimer);
  G._cbTimer = null;
}

function resolveCenterBannerShow() {
  const resolve = G._cbResolve;
  if (!resolve) return;
  G._cbResolve = null;
  resolve();
}

function dismissCenterBannerIfShowing() {
  const root = el('center-banner');
  cancelCenterBannerAutoDismiss();
  root?.classList.remove('show');
  resolveCenterBannerShow();
}

function shouldLogPerformancePhaseDivider(title, titleKey) {
  if (titleKey !== 'phaseBanner.performanceTitle' && !isSplashPerformanceTitle(title)) return true;
  if (G._perfSpectacleActive) return true;
  const s = G.gameState;
  const ph = s?.phase;
  if (liveSetPlacementInProgress(s)) return false;
  if (isLiveSetPhase(ph)) return false;
  return isLiveSpectaclePipelinePhase(ph);
}

function showCenterBannerNow(spec) {
  const banner = localizeBannerSpec(spec);
  const { title, subtitle, detail, kind = 'phase', duration = PHASE_BANNER_MS, judgeClass = '' } = banner;
  const titleKey = spec?.titleKey;
  return new Promise(resolve => {
    // Never orphan a prior show promise — overwriting _cbResolve left the banner
    // pump with _bannerActive=true and an empty queue (empty LIVE round softlock).
    resolveCenterBannerShow();
    const root = el('center-banner');
    if (!root) { resolve(); return; }
    if (!String(title || '').trim()) { resolve(); return; }
    if (!shouldShowMatchSplash()) { resolve(); return; }
    G._lastBannerSpec = { ...spec };
    sfxPlaySplash(sfxSplashForBanner({ kind, title }));
    setSplashTitle(el('cb-title'), title || '');
    el('cb-sub').textContent = subtitle || '';
    const det = el('cb-detail');
    if (detail) {
      det.textContent = detail;
      det.style.display = '';
    } else {
      det.textContent = '';
      det.style.display = 'none';
    }
    root.classList.remove('show', 'kind-phase', 'kind-live', 'kind-live-attempt', 'kind-live-perform',
      'kind-judge', 'kind-success', 'kind-action', 'win-me', 'lose-me');
    root.classList.add('show', `kind-${kind}`);
    if (judgeClass) root.classList.add(judgeClass);
    if ((kind === 'phase' || (kind === 'live' && phaseLabelFromBannerTitle(title))) && shouldLogPerformancePhaseDivider(title, titleKey)) {
      appendPhaseLogDivider(title);
    }
    cancelCenterBannerAutoDismiss();
    G._cbResolve = resolve;
    G._cbTimer = setTimeout(() => {
      root.classList.remove('show');
      if (isSplashTurnBanner({ titleKey, title })) {
        G._postSpectacleSplashPause = false;
      }
      setTimeout(resolveCenterBannerShow, SPLASH_FADE_MS);
    }, Math.max(400, Number(duration) || PHASE_BANNER_MS));
  });
}

function isLivePipelinePhase(phase) {
  return isLiveSpectaclePipelinePhase(phase) || phase === 'live_success_effects';
}

function leavingEmptyLivePipeline(prev, next) {
  if (!prev || !next) return false;
  if (liveSetPlacementInProgress(next)) return false;
  const fromLive = prev.phase === 'live_set' || isLivePipelinePhase(prev.phase);
  if (!fromLive) return false;
  if (isLivePipelinePhase(next.phase) || next.phase === 'live_set') return false;
  if (liveRoundBoardHasLiveCards(prev) || liveRoundBoardHasLiveCards(next)) return false;
  const from = prev.log?.length || 0;
  const slice = (next.log || []).slice(from);
  if (slice.some(e => e.msg === 'No Lives played this turn.')) return true;
  if (!slice.length && fullLogHasEmptyLiveSkip(next)) return true;
  const showTurn = emptyLiveRoundShowTurn(prev, next) ?? inferLiveShowTurn(prev, next);
  if (!slice.length && showTurn != null && fullLogHasEmptyLiveSkipForTurn(next, showTurn)) return true;
  // Do not call perfRoundHasShow / currentRoundHasLivePerformance — those call
  // isEmptyLiveSkipTransition, which calls this function (stack overflow).
  if (logTransitionHasLivePerformance(prev, next) || newLogHasLivePerformance(prev, next)) return false;
  if (showTurn != null && logHasLivePerformanceForTurn(next, showTurn)) return false;
  if (resolvedPerfSignalsForTransition(prev, next)) return false;
  return true;
}

function centerBannerForPhase(phase, copy) {
  const livePhases = ['live_set', 'live_set_first', 'live_set_second',
    'live_performance_first', 'live_performance_second'];
  const liveKind = livePhases.includes(phase)
    || copy?.titleKey === 'phaseBanner.liveTitle'
    || copy?.titleKey === 'phaseBanner.yourLive'
    || copy?.titleKey === 'phaseBanner.theirLive'
    || copy?.titleKey === 'phaseBanner.theirLiveS'
    || copy?.titleKey === 'phaseBanner.livePlayer'
    || copy?.titleKey === 'phaseBanner.livePlayerS'
    || copy?.titleKey === 'phaseBanner.performanceTitle';
  if (liveKind) {
    return { ...copy, kind: 'live', duration: LIVE_BANNER_MS, subtitle: copy?.subtitle || '' };
  }
  return { ...copy, kind: 'phase', duration: PHASE_BANNER_MS };
}

function queuePerformancePhaseBanner(showTurn, prev, next) {
  const p = prev ?? G.gameState;
  const n = next ?? G.gameState;
  if (settledMainBlocksLiveSpectacle(p, n)) return;
  const turn = showTurn ?? primaryLiveShowTurn(p, n) ?? inferLiveShowTurn(p, n);
  if (perfSplashAlreadyShown(turn, p, n)) return;
  if (performancePhaseBannerShowing() || performancePhaseBannerQueued()) return;
  queueCenterBanner(splashBanner({
    titleKey: 'phaseBanner.performanceTitle',
    subtitleKey: null,
    kind: 'live',
    duration: LIVE_BANNER_MS,
  }));
  markPerfSplashShown(turn, p, n);
}

function showPhaseTransitionBanner(s, myId, prev) {
  if (livePlaybackBlocksMainPhaseUi(s, prev)) return;
  if (prev && leavingEmptyLivePipeline(prev, s)) {
    queueMainPhaseBannerAfterEmptyLiveSkip(s, myId);
    return;
  }
  if (shouldSuppressPostSpectacleSplash(null, s.phase, prev, s)) return;
  if (shouldSkipPhaseBanner(s.phase, s)) return;
  if (phaseBannerAlreadyShown(s.phase, s)) return;
  const copy = phaseBannerCopy(s.phase, s, myId);
  if (!copy?.title) return;
  if (phaseBannerAlreadyQueued(s.phase, copy)) {
    markPhaseBannerShown(s.phase, s);
    return;
  }
  markPhaseBannerShown(s.phase, s);
  queueCenterBanner(centerBannerForPhase(s.phase, copy));
}

function queueStateAnnouncements(prev, s, myId, opts = {}) {
  if (!s || !isActiveGameplay(s)) return;
  if (document.querySelector('#screen-game')?.classList.contains('active') === false) return;
  if (isReplayViewing() && !opts.replayForward) return;
  const holdLivePlayback = !!opts.holdLivePlayback || isLiveRoundPlaybackActive();
  const placementOpen = liveSetPlacementInProgress(s);
  const enteringLiveSet = isEnteringLiveSetPhase(prev, s);
  const blockBanners = holdLivePlayback || livePlaybackBlocksMainPhaseUi(s, prev)
    || (typeof LiveRoundDirector !== 'undefined' && LiveRoundDirector.blocksPhaseBanners());

  if (prev && prev.phase !== s.phase && !blockBanners && (!placementOpen || enteringLiveSet)) {
    if (!shouldSkipStaleLiveLogAnnouncements(prev, s)) {
      showPhaseTransitionBanner(s, myId, prev);
    }
    G._lastPhase = s.phase;
  } else if (prev && prev.phase !== s.phase && !blockBanners) {
    G._lastPhase = s.phase;
  } else if (G._lastPhase == null && !blockBanners) {
    G._lastPhase = s.phase;
  }
  // When banners are blocked, do NOT advance _lastPhase — flushPostLiveLogBanners
  // must still be able to show the correct Main/Live splash for the settled board.

  const baseline = G._announceBaseline ?? 0;
  let from = Math.max(prev?.log?.length || 0, baseline);
  if (shouldSkipStaleLiveLogAnnouncements(prev, s)) {
    from = s.log?.length || from;
  }
  const entries = (s.log || []).slice(from);
  const emptyLiveSkip = opts.emptyLiveSkip || isEmptyLiveSkipTransition(prev, s);
  // Batched polls can jump past live_set before the phase splash ran — honor log marker.
  if (!enteringLiveSet && !blockBanners && !placementOpen
      && entries.some(e => e.msg === '=== LIVE Phase ===')
      && typeof phaseBannerCopy === 'function') {
    const liveCopy = phaseBannerCopy('live_set', s, myId);
    if (liveCopy?.title && !phaseBannerAlreadyShown('live_set', s)) {
      markPhaseBannerShown('live_set', s);
      queueCenterBanner(centerBannerForPhase('live_set', liveCopy));
    }
  }
  for (const entry of entries) {
    if (holdLivePlayback && shouldDeferLogBannerDuringLivePlayback(entry.msg)) continue;
    if (blockBanners && shouldDeferLogBannerDuringLivePlayback(entry.msg)) continue;
    if (placementOpen && (shouldDeferLogBannerDuringLivePlayback(entry.msg) || isPostLivePipelineLogBanner(entry.msg))) continue;
    if (emptyLiveSkip && shouldSuppressLivePipelineBanner(entry.msg, prev, s, from)) continue;
    const banner = parseLogToBanner(entry.msg, entry.kind, s, myId, prev, from);
    if (banner) {
      if (entry.msg === 'No Lives played this turn.') markEmptyLiveRoundPresented(prev, s);
      queueCenterBanner(banner);
    }
  }
}

function processGameAnnouncements(prev, s, myId) {
  queueStateAnnouncements(prev, s, myId);
}

function announceLogEntry(entry, s, myId) {
  if (isReplayViewing() && !G._replayForwardApply) return;
  const prev = G.gameState;
  if (shouldSkipStaleLiveLogAnnouncements(prev, s)) return;
  const from = prev?.log?.length || 0;
  const banner = parseLogToBanner(entry.msg, entry.kind, s, myId, prev, from);
  if (banner) {
    if (entry.msg === 'No Lives played this turn.') markEmptyLiveRoundPresented(prev, s);
    queueCenterBanner(banner);
  }
}
/** Resolve catalog card by no, accepting ASCII + and fullwidth ＋ (#246/#249). */
function clientCatalogCardByNo(cardNo) {
  const no = String(cardNo || '');
  if (!no || typeof G === 'undefined' || !G.allCards) return null;
  if (G.allCards[no]) return G.allCards[no];
  const ascii = no.replace(/＋/g, '+');
  const fullwidth = ascii.replace(/\+/g, '＋');
  return G.allCards[ascii] || G.allCards[fullwidth] || null;
}

/**
 * Prefer live catalog abilities over stale room copies so Always/Activated
 * oracle updates (Kotori play-cost Wait discount) show without a new match (#246).
 */
function clientCatalogAbilities(card) {
  const cat = clientCatalogCardByNo(card?.card_no);
  if (cat?.abilities?.length) return cat.abilities;
  return card?.abilities || [];
}

/** Mirror subunits.php inferMemberSubunitFromName for client Stage/WR checks (#230/#246/#249). */
function inferMemberSubunitFromNameClient(card) {
  if (!card) return '';
  const typeEn = card.card_type_en || '';
  const typeJp = card.card_type || '';
  if (typeEn !== 'Member' && typeJp !== 'メンバー') return '';
  const nameEn = String(card.name_en || '').trim();
  const nameJp = String(card.name || '').trim();
  if (!nameEn && !nameJp) return '';
  for (const label of [nameEn, nameJp]) {
    if (label && (/[&＆／]/.test(label) || label.includes(' & '))) return '';
  }
  const map = {
    'Honoka Kosaka': 'Printemps', 'Kotori Minami': 'Printemps', 'Hanayo Koizumi': 'Printemps',
    '高坂穂乃果': 'Printemps', '南ことり': 'Printemps', '小泉花陽': 'Printemps',
    'Umi Sonoda': 'lily white', 'Rin Hoshizora': 'lily white', 'Nozomi Tojo': 'lily white',
    '園田海未': 'lily white', '星空凛': 'lily white', '星空 凛': 'lily white',
    '東條希': 'lily white', '東條 希': 'lily white',
    'Eli Ayase': 'BiBi', 'Maki Nishikino': 'BiBi', 'Nico Yazawa': 'BiBi',
    '絢瀬絵里': 'BiBi', '西木野真姫': 'BiBi', '矢澤にこ': 'BiBi',
    'Chika Takami': 'CYaRon!', 'You Watanabe': 'CYaRon!', 'Ruby Kurosawa': 'CYaRon!',
    '高海千歌': 'CYaRon!', '渡辺曜': 'CYaRon!', '黒澤ルビィ': 'CYaRon!',
    'Kanan Matsuura': 'AZALEA', 'Dia Kurosawa': 'AZALEA', 'Hanamaru Kunikida': 'AZALEA',
    '松浦果南': 'AZALEA', '黒澤ダイヤ': 'AZALEA', '国木田花丸': 'AZALEA',
    'Riko Sakurauchi': 'Guilty Kiss', 'Yoshiko Tsushima': 'Guilty Kiss', 'Mari Ohara': 'Guilty Kiss',
    '桜内梨子': 'Guilty Kiss', '津島善子': 'Guilty Kiss', '小原鞠莉': 'Guilty Kiss',
  };
  if (nameEn && map[nameEn]) return map[nameEn];
  if (nameJp && map[nameJp]) return map[nameJp];
  const compact = nameJp.replace(/\s+/g, '');
  if (compact && map[compact]) return map[compact];
  return '';
}
function effectiveCost(card, hand){
  let base=card.cost||0;
  const s = (typeof G !== 'undefined') ? (G.gameState || G.state || null) : null;
  const myId = (typeof G !== 'undefined')
    ? (G.playerId || G.myId || s?.my_id || null)
    : null;
  const me = (s && myId) ? (s.players?.[myId] || null) : null;
  if(card.abilities?.length && hand?.length){
    const others=hand.filter(c=>c.instance_id!==card.instance_id).length;
    for(const ab of card.abilities){
      if(ab.trigger==='continuous'&&ab.type==='hand_cost_reduction')
        base=Math.max(0,base-others*(ab.per_other_card||1));
    }
  }
  // Hime bp6-006: −2 per matching subunit Member on Stage.
  if (me?.stage && card.abilities?.length) {
    for (const ab of card.abilities) {
      if (ab.trigger !== 'continuous' || ab.type !== 'hand_cost_reduction_per_stage_subunit') continue;
      const sub = ab.subunit || '';
      let n = 0;
      for (const m of Object.values(me.stage)) {
        if (m && typeof cardMatchesSubunit === 'function' && cardMatchesSubunit(m, sub)) n++;
      }
      base = Math.max(0, base - n * (ab.per_member || 2));
    }
  }
  // Emma Verde PB1 etc.: −2 while a Wait Nijigasaki Member is on Stage.
  if (me?.stage && card.abilities?.length) {
    for (const ab of card.abilities) {
      if (ab.trigger !== 'continuous' || ab.type !== 'hand_cost_reduction_if_wait_group') continue;
      const group = ab.group || 'Nijigasaki';
      const hasWait = Object.values(me.stage).some(m => {
        if (!m || (m.group || '') !== group) return false;
        if (typeof memberInWait === 'function') return memberInWait(m);
        return !!m.in_wait || m.active === false;
      });
      if (hasWait) base = Math.max(0, base - (ab.amount || 2));
    }
  }
  // Shizuku SD2: −2 while a matching group Live is in Success.
  if (card.abilities?.length) {
    for (const ab of card.abilities) {
      if (ab.trigger !== 'continuous' || ab.type !== 'hand_cost_reduction_if_success_live_group') continue;
      if (!ab.require_success_has_group) continue;
      const group = ab.group || "μ's";
      const hasGroup = (me?.success_lives || []).some(lc => lc && (lc.group || '') === group);
      if (!hasGroup) continue;
      if ((card.group || '') !== group) continue;
      if (Number(card.cost || 0) < Number(ab.min_original_cost ?? 0)) continue;
      base = Math.max(0, base - (ab.amount || 2));
    }
  }
  // Music S.T.A.R.T!! etc.: Success Live aura (−2 for μ's Members cost ≥17; does not stack).
  let bestLiveReduce = 0;
  for (const lc of (me?.success_lives || [])) {
    const liveAbs = clientCatalogAbilities(lc);
    if (!liveAbs.length) continue;
    for (const ab of liveAbs) {
      if (ab.trigger !== 'continuous' || ab.type !== 'hand_cost_reduction_if_success_live_group') continue;
      if (ab.require_success_has_group) continue;
      const group = ab.group || "μ's";
      if ((card.group || '') !== group) continue;
      if (Number(card.cost || 0) < Number(ab.min_original_cost ?? 17)) continue;
      bestLiveReduce = Math.max(bestLiveReduce, Number(ab.amount || 2));
    }
  }
  if (bestLiveReduce > 0) base = Math.max(0, base - bestLiveReduce);
  // Mirror the PHP hand-cost helpers the client was missing (#267). Without these the hand,
  // play-slot buttons and affordability checks showed the unreduced cost.
  if (me?.stage) {
    for (const stageMbr of Object.values(me.stage)) {
      if (!stageMbr) continue;
      const stageAbs = stageMbr.abilities?.length ? stageMbr.abilities : clientCatalogAbilities(stageMbr);
      for (const ab of stageAbs) {
        if (ab.trigger !== 'continuous') continue;
        // Chisato SP-bp5-003: −N for printed-cost-X Members of the group played from hand.
        if (ab.type === 'hand_cost_reduction_group_target_cost') {
          const isMember = card.card_type === 'メンバー' || card.card_type_en === 'Member';
          if (Number(card.cost || 0) === Number(ab.target_cost ?? 10)
              && (card.group || '') === (ab.group || 'Superstar') && isMember) {
            base = Math.max(0, base - Number(ab.amount ?? 2));
          }
        }
        // Sunshine bp5-001: −N for Members that have no abilities.
        if (ab.type === 'aura_hand_cost_reduction_no_ability' && !card.abilities?.length) {
          base = Math.max(0, base - Number(ab.amount ?? 1));
        }
      }
    }
  }
  for (const ab of (card.abilities || [])) {
    if (ab.trigger !== 'continuous') continue;
    // SP-bp5-017: −N while a group Member on Stage moved this turn.
    if (ab.type === 'hand_cost_reduction_if_group_moved') {
      const group = ab.group || 'Superstar';
      const moved = Object.values(me?.stage || {}).some(m => m && (m.group || '') === group && m.moved_this_turn);
      if (moved) base = Math.max(0, base - Number(ab.amount ?? 2));
    }
    // PB1-014: −N while a Success Live has the subunit.
    if (ab.type === 'hand_cost_reduction_if_success_subunit') {
      const sub = ab.subunit || '';
      const has = (me?.success_lives || []).some(c => c && typeof cardMatchesSubunit === 'function' && cardMatchesSubunit(c, sub));
      if (has) base = Math.max(0, base - Number(ab.amount ?? 0));
    }
    // PL!S-pb2-013 Dia: −N while AZALEA Stage Members have ≥min green hearts (#393).
    if (ab.type === 'hand_cost_reduce_if_stage_subunit_heart_color_min') {
      const sub = ab.subunit || '';
      const color = ab.color || 'green';
      const min = Number(ab.min ?? 0);
      let total = 0;
      for (const m of Object.values(me?.stage || {})) {
        if (!m || typeof cardMatchesSubunit !== 'function' || !cardMatchesSubunit(m, sub)) continue;
        for (const hg of (m.hearts || [])) {
          if ((hg.color || '') === color) total += Number(hg.count || 1);
        }
        for (const bh of (m.bonus_hearts || [])) {
          const c = typeof bh === 'string' ? bh : (bh?.color || '');
          const n = typeof bh === 'string' ? 1 : Number(bh?.count || 1);
          if (c === color) total += n;
        }
      }
      if (total >= min) base = Math.max(0, base - Number(ab.reduce ?? ab.amount ?? 0));
    }
    // PL!N-bp8-005 Ai: +1 per card in the Energy deck while in hand.
    if (ab.type === 'bp8_hand_cost_plus_per_energy_deck') {
      const deckN = Array.isArray(me?.energy_deck) ? me.energy_deck.length : Number(me?.energy_deck_count || 0);
      base += deckN * Number(ab.amount ?? 1);
    }
  }
  return base;
}

/** PL!-bp8-013 Umi: card effects read the Success total +2 while the zone has a card. */
function bp8ClientSuccessSumBonus(me) {
  if (!me?.success_lives?.length) return 0;
  let bonus = 0;
  Object.values(me.stage || {}).forEach((m) => {
    (m?.abilities || []).forEach((ab) => {
      if (ab?.trigger === 'continuous' && ab?.type === 'bp8_success_sum_bonus') bonus += Number(ab.amount ?? 2);
    });
  });
  return bonus;
}

/** PL!-bp8-003 Kotori: a Waiting μ's Member Baton Touched by a μ's Member reduces by its cost + 1. */
function bp8ClientBatonExtraReduction(me, incoming, occupant) {
  if (!me || !incoming || !occupant) return 0;
  const inWait = typeof memberInWait === 'function' ? memberInWait(occupant) : (!!occupant.in_wait || occupant.active === false);
  if (!inWait) return 0;
  let extra = 0;
  Object.values(me.stage || {}).forEach((m) => {
    (m?.abilities || []).forEach((ab) => {
      if (ab?.trigger !== 'continuous' || ab?.type !== 'bp8_grant_group_wait_baton_cost_plus') return;
      const g = ab.group || '';
      if ((occupant.group || '') === g && (incoming.group || '') === g) extra = Math.max(extra, Number(ab.bonus ?? 1));
    });
  });
  return extra;
}
/**
 * Energy a Baton Touch saves: the occupant's cost, plus PL!-bp8-003 Kotori's +1 when it applies (#348).
 * Mirrors computeMemberPlayCostWithBaton on the server — use it for every client baton cost check.
 */
function batonCostReduction(occupant, me, incoming) {
  if (!occupant) return 0;
  return stageMemberEffectiveCost(occupant, me) + bp8ClientBatonExtraReduction(me, incoming, occupant);
}
function memberBlocksBaton(card){
  return (card.abilities||[]).some(ab=>ab.trigger==='continuous'&&ab.type==='no_baton');
}
/** Live reprints sometimes omit subunit while another printing of the same song has it. */
function catalogLiveSubunitFromSiblingPrints(card) {
  const src = (typeof G !== 'undefined') ? G.allCards : null;
  if (!card || !src) return '';
  const isLive = (c) => c && (c.card_type === 'ライブ' || c.card_type_en === 'Live');
  if (!isLive(card)) {
    const cat0 = typeof clientCatalogCardByNo === 'function' ? clientCatalogCardByNo(card.card_no) : null;
    if (!isLive(cat0)) return '';
  }
  if (catalogLiveSubunitFromSiblingPrints._src !== src) {
    const map = {};
    for (const c of Object.values(src)) {
      if (!isLive(c)) continue;
      const sub = String(c.subunit || '').trim();
      if (!sub || sub === '-') continue;
      for (const key of [c.name_en, c.name]) {
        const n = String(key || '').trim();
        if (!n) continue;
        if (map[n] == null) map[n] = sub;
        else if (map[n] !== sub) map[n] = '';
      }
    }
    catalogLiveSubunitFromSiblingPrints._src = src;
    catalogLiveSubunitFromSiblingPrints._map = map;
  }
  const map = catalogLiveSubunitFromSiblingPrints._map || {};
  const names = [card.name_en, card.name];
  const cat = typeof clientCatalogCardByNo === 'function' ? clientCatalogCardByNo(card.card_no) : null;
  if (cat) names.push(cat.name_en, cat.name);
  for (const n of names) {
    const key = String(n || '').trim();
    if (key && map[key]) return map[key];
  }
  return '';
}
function cardMatchesSubunit(card, subunit) {
  if (!card || !subunit) return false;
  const want = canonicalSubunitKey(subunit);
  if (!want) return false;
  const sub = String(card.subunit || '').trim();
  if (sub && sub !== '-' && canonicalSubunitKey(sub) === want) return true;
  if ((card.subunits || []).some(s => canonicalSubunitKey(s) === want)) return true;
  // Catalog / name inference — Stage/WR copies often omit subunit (#230/#246/#249).
  const cat = typeof clientCatalogCardByNo === 'function'
    ? clientCatalogCardByNo(card.card_no)
    : null;
  if (cat && cat !== card) {
    const catSub = String(cat.subunit || '').trim();
    if (catSub && catSub !== '-' && canonicalSubunitKey(catSub) === want) return true;
    if ((cat.subunits || []).some(s => canonicalSubunitKey(s) === want)) return true;
  }
  const inferred = typeof inferMemberSubunitFromNameClient === 'function'
    ? inferMemberSubunitFromNameClient(card)
    : '';
  if (inferred && canonicalSubunitKey(inferred) === want) return true;
  if (cat && cat !== card) {
    const inferredCat = typeof inferMemberSubunitFromNameClient === 'function'
      ? inferMemberSubunitFromNameClient(cat)
      : '';
    if (inferredCat && canonicalSubunitKey(inferredCat) === want) return true;
  }
  const sibling = catalogLiveSubunitFromSiblingPrints(card);
  if (sibling && canonicalSubunitKey(sibling) === want) return true;
  return false;
}
function memberBatonRestricted(member, batonFrom) {
  for (const ab of member?.abilities || []) {
    if (ab.type === 'no_baton_except_subunit') {
      const allowed = ab.subunit || '';
      if (!batonFrom || !cardMatchesSubunit(batonFrom, allowed)) return true;
    }
    if (ab.trigger === 'continuous' && ab.type === 'no_baton') return true;
  }
  return false;
}
function stageMemberEnteredThisTurn(member, turn) {
  if (!member) return false;
  return Number(member.entered_turn || 0) === Number(turn || 1);
}
function handCostAllowsBaton(card, me) {
  return effectiveCost(card, me?.hand || []) >= 1;
}
function maybeResetBatonTouchToggle(prev, s) {
  if (prev && s && prev.turn !== s.turn) {
    G.batonTouchEnabled = true;
    syncBatonTouchToggleUi();
  }
}
function shouldShowBatonTouchToggle(s, myId) {
  if (!s || !myId) return false;
  const ph = s.phase;
  if (ph !== 'main_first' && ph !== 'main_second') return false;
  if (s.active_player !== myId) return false;
  if (isLiveRoundPlaybackActive()) return false;
  return true;
}
function syncBatonTouchToggleUi() {
  const wrap = el('baton-touch-toggle-wrap');
  const btn = el('baton-touch-toggle');
  if (!btn) return;
  const s = G.gameState;
  const myId = G.playerId;
  const show = shouldShowBatonTouchToggle(s, myId);
  if (wrap) {
    wrap.hidden = !show;
    wrap.classList.toggle('show', show);
    wrap.setAttribute('aria-hidden', show ? 'false' : 'true');
  }
  const on = G.batonTouchEnabled !== false;
  btn.setAttribute('aria-pressed', on ? 'true' : 'false');
  btn.classList.toggle('baton-on', on);
  btn.classList.toggle('baton-off', !on);
  btn.title = on ? t('game.batonToggleOn') : t('game.batonToggleOff');
  btn.textContent = t('game.baton');
}
function toggleBatonTouchMode() {
  G.batonTouchEnabled = !G.batonTouchEnabled;
  syncBatonTouchToggleUi();
  const s = G.gameState;
  const myId = G.playerId;
  if (!s || !myId) return;
  syncMyStagePlayHints(s, myId);
  updatePlayTargetChrome(s, myId);
  const card = getPlayPreviewCard(s, myId);
  if (card) refreshHandPreviewPanel(card, s, myId);
}
function memberPlayModeForSlot(card, slot, s, myId) {
  const me = s?.players?.[myId];
  const exist = me?.stage?.[slot];
  if (!exist) return 'empty';
  if (stageMemberEnteredThisTurn(exist, s?.turn)) return null;
  if (memberBlocksBaton(exist) || memberBatonRestricted(exist, card)) {
    return 'overplay';
  }
  if (!handCostAllowsBaton(card, me)) {
    return 'overplay';
  }
  if (G.batonTouchEnabled !== false) {
    return 'baton';
  }
  return 'overplay';
}
function stageMemberEffectiveCost(member, me) {
  let base = (member?.cost || 0) + Number(member?.live_cost_bonus || 0);
  if (!member?.abilities?.length || !me) return base;
  const successLives = me.success_lives || [];
  const successScore = successLives.reduce((s, c) => s + (c.score || 0), 0) + bp8ClientSuccessSumBonus(me);
  const zoneCount = (me.energy_zone || []).length;
  for (const ab of member.abilities) {
    if (ab.trigger !== 'continuous') continue;
    if (ab.type === 'self_stage_cost_bonus' && successScore >= (ab.min_success_score_sum || 0)) {
      base += ab.amount || 0;
    }
    if (ab.type === 'self_stage_cost_per_success') {
      base += successLives.length * (ab.amount || 1);
    }
    if (ab.type === 'cost_bonus_if_min_energy' && zoneCount >= (ab.min_energy || 10)) {
      base += ab.amount || 0;
    }
    // PL!-bp8-009 Nico: +2 per distinct cost among Member cards under it.
    if (ab.type === 'bp8_bonus_per_distinct_stacked_cost') {
      const costs = new Set((member.stacked_members || []).filter(Boolean).map(c => Number(c.cost || 0)));
      base += costs.size * Number(ab.cost_per ?? 2);
    }
  }
  return base;
}
function memberStackedEnergyIds(member) {
  if (member?.stacked_energy_ids?.length) return member.stacked_energy_ids;
  return (member?.stacked_energy || []).map(e => e.instance_id).filter(Boolean);
}
function countMemberStackedEnergy(me, member) {
  if (!member) return 0;
  if (Array.isArray(member.stacked_energy) && member.stacked_energy.length) {
    return member.stacked_energy.length;
  }
  const ids = memberStackedEnergyIds(member);
  if (ids.length && me) {
    const zoneIds = new Set((me.energy_zone || []).map(e => e.instance_id).filter(Boolean));
    return ids.filter(id => zoneIds.has(id)).length;
  }
  return 0;
}
function appendMemberStackedEnergyBadge(slotEl, member, me) {
  const count = countMemberStackedEnergy(me, member);
  if (count <= 0) return;
  const stack = member.stacked_energy || [];
  const sample = stack[0] || { card_no: 'LL-E-001-SD', name_en: 'Energy' };
  const wrap = document.createElement('div');
  wrap.className = 'member-stacked-energy';
  wrap.title = `${count} Energy stacked under this Member`;
  const chip = document.createElement('div');
  chip.className = 'echip used';
  syncEnergyChipFace(chip, sample, true);
  wrap.appendChild(chip);
  if (count > 1) {
    const badge = document.createElement('span');
    badge.className = 'stacked-energy-count';
    badge.textContent = '×' + count;
    wrap.appendChild(badge);
  }
  slotEl.appendChild(wrap);
}
function countMemberStackedMembers(member) {
  if (!member) return 0;
  const stack = member.stacked_members;
  return Array.isArray(stack) ? stack.length : 0;
}
function layoutMemberUnderStack(hostEl) {
  const stack = hostEl?.querySelector?.('.member-under-stack');
  if (!stack || !hostEl) return;
  const hostW = hostEl.clientWidth;
  const hostH = hostEl.clientHeight;
  if (hostW < 8 || hostH < 8) return;
  const chips = [...stack.querySelectorAll('.under-chip')];
  const n = Math.max(1, chips.length);
  const metrics = typeof memberUnderStackMetrics === 'function'
    ? memberUnderStackMetrics(hostW, hostH, n)
    : (() => {
      let chipH = hostW;
      if (chipH > hostH) chipH = hostH;
      const chipW = chipH * (88 / 63);
      const peek = Math.max(10, Math.min(hostW * 0.3, chipW * 0.2));
      const span = Math.max(0, hostH - chipH);
      const step = n > 1 ? span / (n - 1) : 0;
      const startY = n > 1 ? 0 : Math.max(0, (hostH - chipH) / 2);
      return { chipW, chipH, peek, step, startY };
    })();
  chips.forEach((chip, i) => {
    chip.style.width = metrics.chipW + 'px';
    chip.style.height = metrics.chipH + 'px';
    chip.style.left = (hostW - metrics.chipW + metrics.peek) + 'px';
    chip.style.top = ((metrics.startY || 0) + i * metrics.step) + 'px';
    chip.style.zIndex = String(i + 1);
  });
  const badge = stack.querySelector('.stacked-cards-count');
  if (badge) {
    badge.style.left = (hostW + metrics.peek + 2) + 'px';
    badge.style.top = Math.max(0, hostH / 2 - 9) + 'px';
  }
}

function appendMemberStackedMembersBadge(slotEl, member) {
  const stackCards = member.stacked_members || [];
  const count = stackCards.length;
  if (count <= 0) return;
  const names = stackCards
    .map(c => (c && (c.name_en || c.name || c.card_no)) || '?')
    .filter(Boolean);
  const wrap = document.createElement('div');
  wrap.className = 'member-under-stack';
  wrap.title = names.length
    ? `${count} under: ${names.join(', ')}`
    : `${count} card${count === 1 ? '' : 's'} stacked under this Member`;
  stackCards.forEach((raw) => {
    const c = typeof enrichCard === 'function' ? enrichCard(raw) : raw;
    const chip = document.createElement('div');
    chip.className = 'under-chip';
    if (c?.instance_id) chip.dataset.iid = c.instance_id;
    chip.classList.toggle('card-arriving', !!(G._animHideIids?.has(c?.instance_id)));
    if (typeof appendLiveStorageMemberFace === 'function') appendLiveStorageMemberFace(chip, c);
    else if (typeof appendCardFace === 'function') appendCardFace(chip, c, { sideways: true });
    else if (typeof appendCardFaceFill === 'function') appendCardFaceFill(chip, c);
    // Visual-only: inspect goes through the main stage Member (hover / tap / long-press),
    // then stack arrows in the card modal. Under-chips must not steal pointer events.
    wrap.appendChild(chip);
  });
  const badge = document.createElement('span');
  badge.className = 'stacked-cards-count';
  badge.textContent = '(x' + count + ')';
  wrap.appendChild(badge);
  slotEl.insertBefore(wrap, slotEl.firstChild);
  requestAnimationFrame(() => layoutMemberUnderStack(slotEl));
}
function estimateBatonWrEnergyActivation(me, occupant, incomingCard) {
  if (!me || !occupant || !incomingCard) return 0;
  const occ = enrichCard(occupant);
  const inc = enrichCard(incomingCard);
  for (const ab of occ.abilities || []) {
    if (ab.trigger !== 'on_leave_stage') continue;
    const type = ab.type || '';
    if (type !== 'activate_if_baton_to_wr'
        && type !== 'auto_on_leave_stage_if_baton_min_cost_energy') continue;
    const isMember = inc.card_type === 'メンバー' || inc.card_type_en === 'Member';
    if (!isMember) continue;
    if (ab.group) {
      if (type === 'auto_on_leave_stage_if_baton_min_cost_energy') {
        if ((inc.group || '') !== ab.group) continue;
      } else if ((inc.group || '') !== ab.group) {
        continue;
      }
    }
    const defaultMin = type === 'auto_on_leave_stage_if_baton_min_cost_energy' ? 15 : 10;
    if ((inc.cost || 0) < (ab.min_baton_cost || defaultMin)) continue;
    const want = ab.count || ab.energy || 2;
    const inactive = (me.energy_zone || []).filter(e => !energyChipActive(e)).length;
    return Math.min(want, inactive);
  }
  return 0;
}
function affordableEnergyForBatonPlay(me, occupant, incomingCard = null) {
  return (me?.energy_zone || []).filter(energyChipActive).length;
  }
function sumSc(z){ return (z||[]).reduce((s,c)=>s+(Number(c.score)||0)+Number(c.live_score_bonus||0),0); }

function judgeLiveTotalScore(s, pid, zone) {
  if (!zone?.length) return 0;
  const cardSum = sumSc(zone);
  const myId = G.playerId;
  const board = s?.stage_board;
  const side = pid === myId ? board?.mine : board?.opp;
  return cardSum + Number(side?.live_score_bonus ?? 0);
}

