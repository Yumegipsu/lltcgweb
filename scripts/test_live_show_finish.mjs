#!/usr/bin/env node
/**
 * A match that ends while the Live show runner is presenting must reach the win screen at once.
 *
 *   node scripts/test_live_show_finish.mjs
 *
 * Runs the real presentServerLiveShowStage (client/js/spectacle.js) with every helper it calls
 * replaced by a recording stand-in, and checks the things that went wrong before:
 *
 *  1. Lost finish. The runner stored the final board itself and moved lastSeq past it, then skipped
 *     its own "match finished" step because the board was already current. The poll loop had nothing
 *     newer to deliver, so the win screen waited for the 30 second watchdog.
 *  2. Self wait. The runner called applyFinishedState while still holding its own "playback" flag.
 *     The finish path waits for the Live presentation to go idle, so it waited on the runner that
 *     was waiting on it until a watchdog cut in 12 to 15 seconds later.
 *  3. Cut verdict, lost celebration. While the runner played the last verdict, the finished board
 *     was already current and nothing told the poll gate to keep out. The gate closed the show,
 *     a poll delivered the same finished board with a finished "previous" board, and the final
 *     Success celebration (which needs the board from before the finish) was skipped.
 *
 *  4. Leftover panel. In a two-player match the player who confirms the results first leaves the
 *     runner with the show panel still up, waiting for the other player. When the match ends the
 *     finished board comes in by poll, and the finish path waited for that panel to close. Nothing
 *     was running that would close it, so it sat there until the 15 second cap (spectators) or the
 *     watchdog's 12 second soft abort (players).
 *
 *  5. Round settled, match goes on. The same leftover panel, but the other player's confirmation
 *     only ended the round. The next board arrived with the show cleared, and the code applying it
 *     raised its own "animating" flag, which made the leftover panel look busy: 15 seconds frozen
 *     on the results, then no verdict.
 *  6. Resignation. The other player resigns while this client waits on a confirmed panel. A
 *     resigned match skips the end-of-round step, so the finish path sat on the panel for 12 s.
 *  7. A finish already being applied (forced pull) waits for the panel while the runner gets the
 *     same finished board, with the stage still on it, from its own fetch and kept the panel up.
 *  8. The safety nets around all this: the match watchdog (forced win screen after 30 s, soft
 *     abort after 12 s without progress), the poll gate, the ranked follow-up poll and its
 *     15 second timer, which must never stop the polling of a match the player moved on to.
 *
 * What is real here and what is not: the runner (presentServerLiveShowStage), the end-of-round
 * step (maybePlayFinalLiveRoundPresentation with liveShowPanelLeftOver and
 * waitForLivePresentationIdle), the poll gate (pollPresentationBlocked), all of state-apply.js
 * (onState, applyFinishedState, applyStateUpdate, the watchdog) and presentation-guards.js are
 * the shipped sources, cut out of the client files and run. Everything they call on the page
 * (animations, DOM, network) is a recording stand-in, and time is virtual.
 *
 * Because the real sources are used, a helper they start calling without a `typeof` guard fails
 * here with "x is not a function": add a stand-in for it in the world that runs that source.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const spectacleSrc = fs.readFileSync(path.join(root, 'client/js/spectacle.js'), 'utf8').replace(/\r\n/g, '\n');
const applySrc = fs.readFileSync(path.join(root, 'client/js/state-apply.js'), 'utf8').replace(/\r\n/g, '\n');
const syncSrc = fs.readFileSync(path.join(root, 'client/js/game-sync.js'), 'utf8').replace(/\r\n/g, '\n');
const guardsSrc = fs.readFileSync(path.join(root, 'client/js/presentation-guards.js'), 'utf8').replace(/\r\n/g, '\n');

let failed = 0;
let passed = 0;
let current = '';
function ok(cond, name) {
  if (cond) { passed++; return; }
  failed++;
  console.error(`FAIL [${current}] ${name}`);
}
function eq(got, want, name) {
  ok(JSON.stringify(got) === JSON.stringify(want), `${name} (got ${JSON.stringify(got)}, want ${JSON.stringify(want)})`);
}

/** Source of one top-level function, found by its header and the header of the function after it. */
function sliceFunction(src, header, nextHeader) {
  const a = src.indexOf(header);
  const b = src.indexOf(nextHeader, a + header.length);
  if (a < 0 || b < 0) throw new Error(`cannot find ${header}`);
  // Drop the doc comment of the next function, if any.
  let body = src.slice(a, b);
  const lastClose = body.lastIndexOf('\n}\n');
  if (lastClose < 0) throw new Error(`cannot find the end of ${header}`);
  body = body.slice(0, lastClose + 3);
  return body;
}

const runnerSrc = sliceFunction(
  spectacleSrc,
  'async function presentServerLiveShowStage(prev, next, myId) {',
  '\nfunction shouldSuppressLiveJudgeMatOverlay(',
);

const finalRoundSrc = sliceFunction(
  spectacleSrc,
  // With the "leftover panel" helper that sits right above it (older sources have no helper).
  spectacleSrc.includes('\nfunction liveShowPanelLeftOver(')
    ? '\nfunction liveShowPanelLeftOver('
    : '\nasync function maybePlayFinalLiveRoundPresentation(',
  '\nfunction syncLogAfterLivePresentation(',
);

// The same step together with the idle wait that sits above it, for the world that runs the
// real state-apply.js.
const finalStepSrc = sliceFunction(
  spectacleSrc,
  '\nasync function waitForLivePresentationIdle(',
  '\nfunction syncLogAfterLivePresentation(',
);

// The poll gate, cut out of the IIFE it lives in.
const gateSrc = (() => {
  const a = syncSrc.indexOf('global.pollPresentationBlocked = function pollPresentationBlocked() {');
  const b = syncSrc.indexOf('\n  global.scheduleDeferredSyncPull', a);
  if (a < 0 || b < 0) throw new Error('cannot find pollPresentationBlocked');
  return syncSrc.slice(a, b);
})();

/** The real presentation-guards.js, loaded without touching this process's globals. */
const realGuards = (() => {
  const mod = { exports: {} };
  const fakeRoot = {};
  // eslint-disable-next-line no-new-func
  new Function('module', 'globalThis', guardsSrc).call(fakeRoot, mod, fakeRoot);
  if (typeof mod.exports.presentationStallAction !== 'function') throw new Error('presentation-guards.js did not load');
  return mod.exports;
})();

const ROOM = 'ROOM0001';

/**
 * The real poll gate over a given G, with the real presentation-guards.js. Returns the gate
 * function. `hooks.teardown` is called when the gate closes or clears something of the show,
 * `hooks.runnerRestart(board)` when it restarts the Live show runner.
 * Optional, for the scenarios that follow the gate over time: `hooks.now()` is the clock the
 * gate reads, `hooks.flights()` the number of cards in flight on the page and
 * `hooks.render(board)` is called when the gate repaints the board.
 */
function loadRealGate(G, hooks = {}) {
  const global = { LLTCG_PRESENTATION_GUARDS: realGuards };
  global.forceAbortStuckPostLivePresentation = () => { if (hooks.teardown) hooks.teardown('force-abort'); };
  const scope = {
    G, global,
    TCG_DEBUG: { log() {}, warn() {} },
    document: {
      querySelectorAll: (sel) => (hooks.flights && /card-flight/.test(String(sel))
        ? Array.from({ length: hooks.flights() }) : []),
    },
    // Like the real one, closing the panel also takes the "Checking hearts" hold down.
    perfCloseSpectacle: () => {
      G._perfSpectacleActive = false;
      G._perfHeartCheckHold = false;
      if (hooks.teardown) hooks.teardown('close');
    },
    perfClearHeartCheckHold: () => { G._perfHeartCheckHold = false; },
    releaseLivePolls: () => {
      G._livePollHold = false;
      if (hooks.teardown) hooks.teardown('release');
    },
    presentServerLiveShowStage: async (prev, board) => {
      if (hooks.runnerRestart) hooks.runnerRestart(board);
      return false;
    },
  };
  if (hooks.now) scope.Date = class extends Date { static now() { return hooks.now(); } };
  if (hooks.render) scope.renderGame = (board) => { hooks.render(board); };
  const env = new Proxy(scope, {
    has: () => true,
    get: (t, k) => {
      if (k === Symbol.unscopables) return undefined;
      if (k in t) return t[k];
      return k in globalThis ? globalThis[k] : undefined;
    },
  });
  // eslint-disable-next-line no-new-func
  new Function('env', `with (env) { ${gateSrc}\n }`)(env);
  if (typeof global.pollPresentationBlocked !== 'function') throw new Error('pollPresentationBlocked did not load');
  return global.pollPresentationBlocked;
}

function beatKey(show) { return show ? `${show.turn}:${show.stage_seq}:${show.stage}` : ''; }

function playing(seq, stage, extra) {
  const s = Object.assign({
    room_id: ROOM, status: 'playing', seq, turn: 3, phase: 'live_performance_second', my_id: 'p1',
    players: { p1: {}, p2: {} }, log: [],
  }, extra || {});
  if (stage) s.live_show = { stage, stage_seq: seq, turn: 3 };
  return s;
}
function finishedBoard(seq, extra) {
  return Object.assign({
    room_id: ROOM, status: 'finished', seq, turn: 3, phase: 'live_judge', my_id: 'p1', winner: 'p1',
    players: { p1: {}, p2: {} }, log: [],
  }, extra || {});
}

/**
 * One fresh page-like world around the runner.
 * `script` = boards fetchLiveShowStateNow returns, in order (a function is called for its board).
 */
function makeWorld(opts = {}) {
  // Time is virtual: perfSleep moves this clock, and the runner's own waits read it.
  const clock = { t: 0 };
  const calls = [];
  const finishCalls = [];
  const verdictRecs = [];
  const exitRecs = [];
  const G = Object.assign({
    roomId: ROOM, token: 'seat', playerId: 'p1', _gameSessionEpoch: 7, lastSeq: 0, gameState: null,
    isSpectator: false, _liveShowRunnerEpoch: 0,
  }, opts.G || {});
  /**
   * A poll tick: the real poll gate (pollPresentationBlocked, client/js/game-sync.js) looks at
   * this world. For a finished current board it keeps out while the finish flag is up, otherwise
   * it closes the show and clears the presentation flags so a poll can run; on a show board
   * whose runner is gone it restarts the runner, unless a finished match is being presented.
   * Called from the stand-ins at the points where the real helpers are in the middle of an
   * animation or a wait. Anything the gate does to the show is recorded.
   */
  const gateTick = loadRealGate(G, {
    teardown: () => { calls.push('gate-teardown'); },
    runnerRestart: () => { calls.push('gate-runner-reentry'); },
  });
  const fetches = (opts.fetches || []).slice();
  let lastFetched = null;
  const judgePresented = new Set(opts.judgePresented || []);
  const scope = {
    G,
    window: { matchMedia: () => ({ matches: true }) },
    document: { querySelector: () => ({ id: 'screen-game' }) },
    TCG_DEBUG: { log() {}, warn() {}, snap: (s) => s, trans: () => ({}) },
    setTimeout: (fn) => { calls.push('timer'); return 0; },
    perfSleep: async (ms) => { clock.t += (ms || 0); },
    performance: { now: () => clock.t },
    bumpLiveShowRunnerEpoch: () => { G._liveShowRunnerEpoch = (G._liveShowRunnerEpoch || 0) + 1; return G._liveShowRunnerEpoch; },
    liveShowPresentationCancelled: () => (typeof opts.cancelled === 'function' ? !!opts.cancelled(G) : !!opts.cancelled),
    gameResignedBy: (s) => s?.resigned_by || null,
    isReplayViewing: () => !!opts.replay,
    holdLivePolls: () => { G._livePollHold = true; calls.push('hold'); },
    releaseLivePollsAndFlush: () => { G._livePollHold = false; calls.push('release'); },
    // Like the real one, closing the panel also takes the "Checking hearts" hold down.
    perfCloseSpectacle: () => { G._perfSpectacleActive = false; G._perfHeartCheckHold = false; calls.push('close'); },
    perfClearHeartCheckHold: () => { G._perfHeartCheckHold = false; },
    perfShowHeartCheckHold: () => { G._perfHeartCheckHold = true; },
    perfEnsureColumnsVisible: () => {},
    sealLiveShowSpectacleTurn: () => { calls.push('seal'); },
    liveShowBeatKey: beatKey,
    liveShowTurnFromBoards: (b, p) => b?.live_show?.turn ?? p?.live_show?.turn ?? b?.turn ?? null,
    liveShowPerformanceYellReady: () => true,
    // Same rule as the real one for the boards used here. A finished board is NOT "hearts
    // resolved" by itself: a forfeit can end the match before the hearts were ever checked.
    liveShowHeartsResolvedFromBoard: (b) => {
      if (!b) return false;
      const resolved = b._perf_hearts_resolved;
      if (resolved && typeof resolved === 'object' && Object.keys(resolved).length > 0) return true;
      if (b.phase === 'live_success_effects') return true;
      return (b.log || []).some((e) => / performed Live! Blades: /.test(e.msg || ''));
    },
    isPerformanceSkillPromptOnMat: () => false,
    isDeferredLiveSuccessPrompt: () => false,
    presentLiveShowOutcomesWhileSuccessPrompt: async () => {},
    presentOneLiveShowBeat: async (prior, board, myId, stage) => {
      calls.push(`beat:${stage}`);
      G._perfSpectacleActive = stage === 'performance' || stage === 'outcomes' || stage === 'judge';
      if (opts.onBeat) await opts.onBeat(stage, G);
    },
    markLiveShowJudgePresented: (turn) => { judgePresented.add(Number(turn)); },
    liveShowJudgePresentedForTurn: (turn) => judgePresented.has(Number(turn)),
    liveRoundResultsPresentationOwed: (prev, next) => !!prev && !!next && !judgePresented.has(3),
    ensureLiveRoundJudgeResultsPresented: async (prev, next, myId) => {
      if (!prev || !next || judgePresented.has(3)) return false;
      calls.push('verdict');
      verdictRecs.push({
        status: next.status,
        prevSeq: prev.seq,
        nextSeq: next.seq,
        myId: myId ?? null,
        finishFlag: !!G._finishLivePresentationActive,
        runner: !!G._liveShowRunnerActive,
        playback: !!G._liveRoundPlaybackActive,
      });
      G.animating = true;
      await null;
      // The real one commits the board it presents (without moving lastSeq) and keeps animating.
      if (opts.verdictCommits) G.gameState = next;
      gateTick();
      if (opts.onVerdict) await opts.onVerdict(next, G);
      await null;
      gateTick();
      judgePresented.add(3);
      G._perfSpectacleActive = false;
      G.animating = false;
      return true;
    },
    holdLiveShowStorageBeforeOutcomePaint: () => {},
    renderGame: (board) => { calls.push(`render:${board.seq}`); },
    ensurePendingPromptSurfaced: () => {},
    playLiveShowPostJudgeStorageExits: async (from, to) => {
      calls.push(`exits:${to.seq}`);
      exitRecs.push({
        seq: to.seq,
        finishFlag: !!G._finishLivePresentationActive,
        // What the match watchdog would find if it looked right now.
        seenByWatchdog: G._finishedSeenState === to && G._finishedSeenRoom === G.roomId,
        watchdogHoldsABoard: G._finishedSeenState != null,
      });
      // The real one commits the board it was given once the cards have left Live storage.
      if (opts.exitsCommit) G.gameState = to;
      await null;
      gateTick();
      if (opts.onExits) await opts.onExits(to, G);
      return true;
    },
    apiPost: async (action, body) => {
      calls.push(`ack:${body?.data?.stage_seq}`);
      if (opts.ackError) throw new Error(opts.ackError);
      return { success: true };
    },
    fetchLiveShowStateNow: async () => {
      calls.push('fetch');
      // The server keeps answering with its last board once the script has run out.
      const next = fetches.length ? fetches.shift() : (opts.serverRepeatsLastBoard ? lastFetched : null);
      const board = typeof next === 'function' ? await next(G) : next;
      if (board) lastFetched = board;
      return board || null;
    },
    /** Stand-in for the real one: records what was busy when it was entered, then makes the board current. */
    applyFinishedState: async (s, prev) => {
      const rec = {
        seq: s?.seq,
        prevSeq: prev?.seq ?? null,
        playback: !!G._liveRoundPlaybackActive,
        gate: !!G._liveSpectacleGateRunning,
        animating: !!G.animating,
        spectacle: !!G._perfSpectacleActive,
        heartHold: !!G._perfHeartCheckHold,
        currentWasFinished: G.gameState?.status === 'finished',
        lastSeqBefore: G.lastSeq,
        pollsHeld: !!G._livePollHold,
        finishFlagHeld: !!G._finishLivePresentationActive,
        prevStatus: prev?.status ?? null,
        runner: !!G._liveShowRunnerActive,
        seenByWatchdog: G._finishedSeenState === s && G._finishedSeenRoom === G.roomId,
      };
      finishCalls.push(rec);
      calls.push(`finish:${s?.seq}`);
      // Same bookkeeping as the real applyFinishedState (checked against its source below).
      G._finishApplyInFlight = (G._finishApplyInFlight || 0) + 1;
      G._finishLivePresentationActive = true;
      try {
        // The real one waits here (end of the round, idle wait) with the runner's flags down and,
        // often, the last show board still current. Polls tick meanwhile.
        await null;
        gateTick();
        if (opts.onFinish) await opts.onFinish(s, G);
        // The real finish path plays the verdict itself when it is still owed and the match
        // was not resigned (maybePlayFinalLiveRoundPresentation), so "once" below counts both.
        if (!s.resigned_by && !s.live_show?.stage && prev && !judgePresented.has(3)) {
          calls.push('verdict');
          judgePresented.add(3);
        }
        await null;
        G.lastSeq = s.seq;
        G.gameState = s;
        // The real one ends every Live presentation here, which retires the runner that called it.
        G._liveShowRunnerEpoch += 1;
        G._liveShowRunnerActive = false;
        G._liveRoundPlaybackActive = false;
        G._livePollHold = false;
        calls.push('win');
      } finally {
        G._finishApplyInFlight = Math.max(0, (G._finishApplyInFlight || 0) - 1);
        if (!G._finishApplyInFlight) G._finishLivePresentationActive = false;
      }
    },
  };
  const env = new Proxy(scope, {
    has: () => true,
    get: (t, k) => {
      if (k === Symbol.unscopables) return undefined;
      if (k in t) return t[k];
      return k in globalThis ? globalThis[k] : undefined;
    },
  });
  // eslint-disable-next-line no-new-func
  const run = new Function('env', `with (env) { ${runnerSrc}\n return presentServerLiveShowStage; }`)(env);
  return { G, calls, finishCalls, verdictRecs, exitRecs, run, scope, clock };
}

async function scenario(name, fn) {
  current = name;
  const before = failed;
  try {
    await fn();
  } catch (e) {
    failed++;
    console.error(`FAIL [${name}] threw: ${e && e.stack ? e.stack.split('\n').slice(0, 4).join(' | ') : e}`);
  }
  if (failed === before) console.log(`ok ${name}`);
}

/** Common checks for "the runner handed this finished board over, once, with nothing of its own still held". */
function expectHandedOverOnce(w, seq, label) {
  eq(w.finishCalls.length, 1, `${label}: applyFinishedState is called exactly once`);
  const c = w.finishCalls[0] || {};
  eq(c.seq, seq, `${label}: with the finished board`);
  eq(c.playback, false, `${label}: the runner's own playback hold is released before the finish path starts`);
  eq(c.runner, false, `${label}: and so is its runner flag`);
  eq(c.seenByWatchdog, true, `${label}: the match watchdog knows about the finished board (its 30 s net covers this finish)`);
  eq(c.animating, false, `${label}: nothing is animating when the finish path starts`);
  eq(w.calls.filter((x) => x === 'win').length, 1, `${label}: the win screen opens once`);
  eq(w.G._liveShowRunnerActive, false, `${label}: the runner flag is cleared afterwards`);
  eq(w.G._liveRoundPlaybackActive, false, `${label}: the playback flag is cleared afterwards`);
  eq(w.G._livePollHold, false, `${label}: polls are released afterwards`);
  eq(c.prevStatus, 'playing', `${label}: the board from before the finish is passed along (the Success celebration needs it)`);
  eq(c.finishFlagHeld, true, `${label}: the poll gate is kept out right up to the hand-over`);
  eq(c.pollsHeld, true, `${label}: and polls are still held, so no waiting board is let in before the finish path has taken over`);
  ok(!w.calls.slice(0, w.calls.indexOf(`finish:${seq}`)).includes('release'), `${label}: nothing releases them before the hand-over`);
  eq(w.G._finishLivePresentationActive, false, `${label}: the finish flag is down once the result is open`);
  eq(w.G._finishApplyInFlight || 0, 0, `${label}: no finish is left marked as running`);
  ok(!w.calls.includes('gate-teardown'), `${label}: the poll gate never tore the show down`);
  ok(!w.calls.includes('gate-runner-reentry'), `${label}: the poll gate never restarted the runner`);
}

await scenario('third Success Live: the board fetched after the outcomes ack is already finished', async () => {
  // What the server does: the fetch after the outcomes ack settles the winners and finishes
  // the room. No judge beat is ever served; live_show is gone; phase stays live_judge.
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  const w = makeWorld({ fetches: [fin], verdictCommits: true });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  const ret = await w.run(playing(8, 'performance'), start, 'p1');
  eq(ret, true, 'the runner ran');
  expectHandedOverOnce(w, 11, 'win');
  const c = w.finishCalls[0] || {};
  eq(c.lastSeqBefore, 9, 'the runner did not move lastSeq past the finished board by itself');
  eq(c.prevSeq, 9, 'the outcomes board is the "previous" board of the finish');
  ok(w.calls.indexOf('verdict') >= 0 && w.calls.indexOf('verdict') < w.calls.indexOf('finish:11'),
    'the Win/Loss verdict that was still owed plays before the finish path');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'and it plays once');
  const v = w.verdictRecs[0] || {};
  eq(v.finishFlag, true, 'the poll gate is kept out while the verdict plays');
  eq(v.runner && v.playback, true, 'and the runner still owns the show while it plays');
  eq([v.prevSeq, v.nextSeq, v.myId], [9, 11, 'p1'],
    'it shows the step from the results board to the finished board, as seen from this player\'s seat');
  ok(!w.calls.includes('ack:11'), 'nothing is acked on the finished board');
  ok(!w.calls.includes('beat:judge'), 'no beat is presented for it');
});

await scenario('the whole show: performance, outcomes, then the finished board', async () => {
  const start = playing(8, 'performance');
  const outcomes = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  const w = makeWorld({ fetches: [outcomes, fin], verdictCommits: true });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  expectHandedOverOnce(w, 11, 'show');
  const c = w.finishCalls[0] || {};
  eq(c.prevSeq, 9, 'the "previous" board of the finish is the last board before it (outcomes), not the one the runner started on');
  eq(c.lastSeqBefore, 9, 'lastSeq followed the show up to the outcomes board and no further');
  ok(w.calls.includes('beat:performance') && w.calls.includes('beat:outcomes'), 'both beats were presented');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'the verdict plays once, runner and finish path together');
  const v = w.verdictRecs[0] || {};
  eq([v.prevSeq, v.nextSeq, v.myId], [9, 11, 'p1'],
    'the runner plays it from the last board before the finish (the results), not from the board the show started on, and for this player\'s seat');
  eq(v.finishFlag, true, 'with the poll gate kept out');
});

await scenario('a forfeit while the show panel is up: the stage is still on the finished board', async () => {
  const start = playing(9, 'outcomes');
  const stale = finishedBoard(11, { end_reason: 'disconnect', live_show: { stage: 'outcomes', stage_seq: 9, turn: 3 } });
  const w = makeWorld({ fetches: [stale] });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  ok(w.calls.includes('beat:outcomes'), 'the outcomes beat was presented, so the show panel is up');
  eq(w.finishCalls.length, 1, 'the finish is handed over once');
  eq((w.finishCalls[0] || {}).spectacle, false, 'the panel is closed first, or the finish path waits on it for 12 to 15 s');
  eq((w.finishCalls[0] || {}).prevSeq, 9, 'with the board from before the forfeit');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no Win/Loss verdict is played for it');
});

await scenario('the player leaves the match screen while the last fetch is under way', async () => {
  const start = playing(9, 'outcomes');
  let left = false;
  const w = makeWorld({
    fetches: [async () => { left = true; return finishedBoard(11); }],
    cancelled: () => left,
  });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no verdict is played on a screen that is gone');
  eq(w.finishCalls.length, 0, 'and no finish is started');
  eq(!!w.G._finishLivePresentationActive, false, 'the finish flag is not raised');
  eq(w.G.lastSeq, 9, 'lastSeq still lets the poll loop deliver the finished board');
});

await scenario('replay viewer: a finished frame is taken in like any other frame', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], replay: true, judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.finishCalls.length, 0, 'the match-finish path is not run inside a replay');
  eq(!!w.G._finishLivePresentationActive, false, 'and the finish flag is never raised');
  eq(w.G.gameState?.seq, 12, 'the frame is current, as before');
  eq(w.G.lastSeq, 12, 'and lastSeq follows it');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'a replay never acks');
  eq(w.G._liveShowRunnerActive, false, 'the runner flag is cleared');
  eq(w.G._livePollHold, false, 'polls are released');
});

await scenario('the verdict does not make the finished board current: nothing is stored by the runner', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  expectHandedOverOnce(w, 12, 'win');
  const c = w.finishCalls[0] || {};
  eq(c.currentWasFinished, false, 'the runner did not make the finished board current by itself');
  eq(c.lastSeqBefore, 8, 'the runner did not move lastSeq past the finished board by itself');
});

await scenario('a resigned match has no verdict to recover', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(10, { phase: 'live_performance_second', resigned_by: 'p2', end_reason: 'resign' });
  const w = makeWorld({ fetches: [fin] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  expectHandedOverOnce(w, 10, 'resign');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no Win/Loss verdict is played for a resignation');
});

await scenario('CPU match: finished after outcomes, verdict already shown', async () => {
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  expectHandedOverOnce(w, 12, 'win');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no second verdict');
});

await scenario('judge acked, then the room is finished (PvP order)', async () => {
  const start = playing(10, 'judge');
  const fin = finishedBoard(12);
  // The storage exits commit the board they are given, exactly like the real helper.
  const w = makeWorld({ fetches: [fin], exitsCommit: true });
  w.G.gameState = start;
  w.G.lastSeq = 10;
  await w.run(playing(9, 'outcomes'), start, 'p1');
  expectHandedOverOnce(w, 12, 'judge');
  ok(w.calls.includes('beat:judge'), 'the judge beat was presented');
  ok(w.calls.includes('exits:12'), 'the cards left Live storage first');
  eq(w.calls.filter((x) => x === 'exits:12').length, 1, 'and only once');
  eq((w.exitRecs[0] || {}).finishFlag, true, 'the poll gate is kept out while they leave (they commit the finished board)');
  eq((w.exitRecs[0] || {}).seenByWatchdog, true,
    'and the match watchdog already knows the finished board while they leave (if the cards never land, its 30 s net opens the result)');
  eq((w.finishCalls[0] || {}).lastSeqBefore, 10, 'the runner did not move lastSeq past the finished board on this path either');
  eq((w.finishCalls[0] || {}).prevSeq, 10, 'the judge board is the "previous" board of the finish');
});

// The current server answers a stale ack without an error, so this branch is a defence only.
await scenario('ack refused because the Live show is over: the healed board is finished', async () => {
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], ackError: 'No live show is active', judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  expectHandedOverOnce(w, 12, 'healed');
  eq((w.finishCalls[0] || {}).lastSeqBefore, 9, 'lastSeq was not moved past the finished board');
  eq((w.finishCalls[0] || {}).prevSeq, 9,
    'the board whose confirmation was refused is the "previous" board of the finish, not the one before it');
});

await scenario('spectator: the catch-up fetch during Performance is finished', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], G: { isSpectator: true }, judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.finishCalls.length, 1, 'applyFinishedState is called exactly once');
  eq((w.finishCalls[0] || {}).seq, 12, 'with the finished board');
  eq((w.finishCalls[0] || {}).lastSeqBefore, 8, 'lastSeq was not moved past the finished board');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'a spectator never acks');
});

await scenario('spectator: the match ends on the catch-up fetch and the Win/Loss verdict has not been shown yet', async () => {
  // A third Success Live: no verdict beat is ever served, so the runner owes it to a spectator
  // exactly as it does to a player.
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], G: { isSpectator: true }, verdictCommits: true });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.verdictRecs.length, 1, 'the spectator sees the Win/Loss verdict, once');
  const v = w.verdictRecs[0] || {};
  eq(v.finishFlag, true, 'with the poll gate kept out while it plays');
  eq(v.runner && v.playback, true, 'while the runner still owns the show');
  eq([v.prevSeq, v.nextSeq, v.myId], [8, 12, 'p1'], 'from the last board before the finish, for the seat being watched');
  ok(w.calls.indexOf('verdict') >= 0 && w.calls.indexOf('verdict') < w.calls.indexOf('finish:12'), 'before the result');
  expectHandedOverOnce(w, 12, 'spectator');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'and the finish path does not play it a second time');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'a spectator never acks');
});

await scenario('the match ends and the finished board says the show reached its last stage ("done")', async () => {
  // The server normally clears the show when it settles the last round; "done" is the same
  // moment (a disconnect while the server sits on that stage produces such a board).
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11, { live_show: { stage: 'done', stage_seq: 10, turn: 3 } });
  const w = makeWorld({ fetches: [fin], verdictCommits: true });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.verdictRecs.length, 1, 'the Win/Loss verdict is still played by the runner, once');
  const v = w.verdictRecs[0] || {};
  eq(v.finishFlag, true, 'with the poll gate kept out while it plays');
  eq([v.prevSeq, v.nextSeq, v.myId], [9, 11, 'p1'], 'from the results board, for this player\'s seat');
  ok(w.calls.indexOf('verdict') < w.calls.indexOf('finish:11'), 'before the result');
  expectHandedOverOnce(w, 11, 'done');
  eq((w.finishCalls[0] || {}).spectacle, false, 'the show panel is closed before the finish path starts');
  ok(w.calls.indexOf('seal') >= 0 && w.calls.indexOf('seal') < w.calls.indexOf('finish:11'), 'and the turn is sealed');
});

await scenario('the finish path is already running: the runner does not start it again', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  // A finished state reached applyFinishedState by another road (a push or a forced pull). It
  // is waiting for this runner to go idle and opens the win screen itself.
  w.G._finishApplyInFlight = 1;
  w.G._finishLivePresentationActive = true;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.finishCalls.length, 0, 'no second finish');
  eq(w.G.lastSeq, 8, 'the finished board is left to the path that owns it');
  ok(w.G.gameState?.status !== 'finished', 'and is not made current by the runner');
  eq(w.G._liveRoundPlaybackActive, false, 'the runner lets go, so the waiting finish path can continue');
  eq(w.G._liveShowRunnerActive, false, 'the runner flag is cleared');
  eq(w.G._livePollHold, false, 'polls are released');
  eq(w.G._finishLivePresentationActive, true, 'the finish flag stays with the finish path that is still running');
  ok(!w.calls.some((x) => x.startsWith('exits:')), 'the storage exits are left to that finish path as well');
});

await scenario('the same, with the verdict still owed: the runner plays it and still does not start a second finish', async () => {
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  const w = makeWorld({ fetches: [fin], verdictCommits: true });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  w.G._finishApplyInFlight = 1;
  w.G._finishLivePresentationActive = true;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'the verdict plays once');
  eq(w.finishCalls.length, 0, 'no second finish');
  eq(w.G._finishLivePresentationActive, true, 'the finish flag stays with the finish path that is still running');
  ok(!w.calls.includes('gate-teardown'), 'the poll gate never tore the show down');
});

await scenario('the finished state also arrives by push while the runner plays the last verdict: the finish that started meanwhile is the only one', async () => {
  // Real order: the runner's own fetch returns the finished board, the verdict plays for a few
  // seconds, the same finished state comes in by push and applyFinishedState starts and waits
  // for the runner. A second finish would open the result and the celebration twice.
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  const w = makeWorld({
    fetches: [fin],
    verdictCommits: true,
    onVerdict: async (next, G) => { G._finishApplyInFlight = 1; G._finishLivePresentationActive = true; },
  });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'the verdict plays once');
  eq(w.finishCalls.length, 0, 'the runner does not start a second finish');
  eq(w.calls.filter((x) => x === 'win').length, 0, 'and opens no result of its own');
  eq(w.G._finishLivePresentationActive, true, 'the finish flag stays with the finish that is running');
  eq(w.G._finishApplyInFlight, 1, 'and so does its count');
  ok(!w.calls.some((x) => x.startsWith('exits:')), 'the Lives are left to that finish');
  eq(w.G.lastSeq, 9, 'and so is lastSeq');
  eq(w.G._liveShowRunnerActive, false, 'the runner lets go, so the waiting finish can continue');
  eq(w.G._liveRoundPlaybackActive, false, 'with its playback flag');
  eq(w.G._perfSpectacleActive, false, 'and the show panel is closed');
  eq(w.G._livePollHold, false, 'polls are released');
  ok(!w.calls.includes('gate-teardown'), 'the poll gate never tore the show down');
});

await scenario('tab catch-up takes the show over while the runner plays the last verdict: the hold on the poll gate is let go', async () => {
  // The runner raised the hold for the finished board and is then superseded. Nobody else owns
  // that hold: left up, the poll gate keeps the finished state out until the 30 second watchdog.
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  const w = makeWorld({
    fetches: [fin],
    verdictCommits: true,
    onVerdict: async (next, G) => { G._liveShowRunnerEpoch += 1; },
  });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq((w.verdictRecs[0] || {}).finishFlag, true, 'the hold was up while the verdict played');
  eq(w.finishCalls.length, 0, 'a runner that no longer owns the show does not start the finish');
  eq(w.G._finishLivePresentationActive, false, 'the finish flag is not left up');
  eq(w.G.lastSeq, 9, 'lastSeq still lets the poll loop deliver the finished board');
  ok(!w.calls.includes('release') && !w.calls.includes('close'), 'polls and the panel are left to the new owner of the show');
});

await scenario('tab catch-up takes the show over while the Lives leave the mat after the verdict beat: the hold is let go as well', async () => {
  const start = playing(10, 'judge');
  const fin = finishedBoard(12);
  const w = makeWorld({
    fetches: [fin],
    exitsCommit: true,
    onExits: async (to, G) => { G._liveShowRunnerEpoch += 1; },
  });
  w.G.gameState = start;
  w.G.lastSeq = 10;
  await w.run(playing(9, 'outcomes'), start, 'p1');
  eq(w.calls.filter((x) => x === 'exits:12').length, 1, 'the Lives left the mat');
  eq((w.exitRecs[0] || {}).finishFlag, true, 'with the hold up (they make the finished board current)');
  eq(w.G.gameState?.status, 'finished', 'so a finished board is on screen');
  eq(w.finishCalls.length, 0, 'a runner that no longer owns the show does not start the finish');
  eq(w.G._finishLivePresentationActive, false, 'the finish flag is not left up: the next poll may deliver the finished state');
  eq(w.G.lastSeq, 10, 'and lastSeq still lets it');
});

await scenario('the show is cancelled while the verdict plays: the hold on the poll gate is let go', async () => {
  const start = playing(9, 'outcomes');
  const fin = finishedBoard(11);
  let left = false;
  const w = makeWorld({
    fetches: [fin],
    verdictCommits: true,
    cancelled: () => left,
    onVerdict: async () => { left = true; }, // the player left the match screen
  });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.finishCalls.length, 0, 'no finish is started for a screen that is gone');
  eq(w.G._finishLivePresentationActive, false, 'the finish flag is not left up');
  eq(w.G._liveShowRunnerActive, false, 'the runner flag is cleared');
  eq(w.G._livePollHold, false, 'polls are released');
  eq(w.G.lastSeq, 9, 'lastSeq still lets the poll loop deliver the finished board');
});

await scenario('the runner is entered with a board that is already finished (stale show left by a forfeit)', async () => {
  const stale = finishedBoard(12, { live_show: { stage: 'performance', stage_seq: 8, turn: 3 } });
  const w = makeWorld({ fetches: [], judgePresented: [3] });
  w.G.gameState = playing(8, 'performance');
  w.G.lastSeq = 8;
  await w.run(playing(8, 'performance'), stale, 'p1');
  ok(!w.calls.some((x) => x.startsWith('beat:')), 'no beat is presented for a finished match');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'and none is acked');
  eq(w.finishCalls.length, 1, 'the finish is handed over once');
  eq((w.finishCalls[0] || {}).spectacle, false, 'with the show panel closed');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'the runner plays no verdict for a forfeit in the middle of the show');
  eq(w.G._finishLivePresentationActive, false, 'the finish flag is down afterwards');
});

await scenario('a forfeit in the middle of the show, verdict never reached', async () => {
  const stale = finishedBoard(12, { live_show: { stage: 'performance', stage_seq: 8, turn: 3 } });
  const w = makeWorld({ fetches: [] });
  w.G.gameState = playing(8, 'performance');
  w.G.lastSeq = 8;
  await w.run(playing(8, 'performance'), stale, 'p1');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'the runner does not invent a Win/Loss verdict for it');
  eq(w.finishCalls.length, 1, 'the finish is handed over once');
});

await scenario('the show panel is closed before the finish path starts', async () => {
  // The verdict cannot be recovered (stand-in reports nothing owed) and the panel is still up from Performance.
  const start = playing(8, 'performance');
  const w = makeWorld({ fetches: [finishedBoard(12)], judgePresented: [3] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  expectHandedOverOnce(w, 12, 'panel');
  eq((w.finishCalls[0] || {}).spectacle, false, 'the panel is closed, so the finish path has nothing to wait for');
  ok(w.calls.indexOf('seal') >= 0 && w.calls.indexOf('seal') < w.calls.indexOf('finish:12'), 'and the turn is sealed first');
});

await scenario('a runner that was superseded leaves the finished board to the poll loop', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({
    fetches: [async (G) => { G._liveShowRunnerEpoch += 1; return fin; }], // tab catch-up took over
  });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.finishCalls.length, 0, 'it does not start the finish itself');
  eq(w.G.lastSeq, 8, 'lastSeq still lets the poll loop deliver the finished board');
  ok(w.G.gameState?.status !== 'finished', 'the finished board was not made current');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'it plays nothing on a show it no longer owns');
  eq(!!w.G._finishLivePresentationActive, false, 'and never raises the finish flag');
});

await scenario('a match that goes on: boards are still taken in by the runner', async () => {
  const start = playing(9, 'outcomes');
  const judge = playing(10, 'judge', { phase: 'live_judge' });
  const main = playing(12, null, { phase: 'main_first', turn: 4 });
  const w = makeWorld({ fetches: [judge, main] });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.finishCalls.length, 0, 'no finish');
  eq(w.G.lastSeq, 12, 'lastSeq follows the fetched boards');
  eq(w.G.gameState?.seq, 12, 'the last board is current');
  ok(w.calls.includes('beat:outcomes') && w.calls.includes('beat:judge'), 'both beats were presented');
  ok(w.calls.includes('exits:12'), 'the cards left Live storage');
  eq((w.exitRecs[0] || {}).finishFlag, false, 'with the poll gate left alone: nothing is finishing');
  eq((w.exitRecs[0] || {}).watchdogHoldsABoard, false, 'and no board is reported to the match watchdog as a finished match');
  eq(w.G._finishedSeenState ?? null, null, 'not afterwards either');
  eq(w.G._liveShowRunnerActive, false, 'the runner flag is cleared');
  eq(w.G._livePollHold, false, 'polls are released');
  eq(!!w.G._finishLivePresentationActive, false, 'the finish flag is never raised for a match that goes on');
});

// A forfeit (disconnect, third inactivity timeout) finishes the room and leaves the show's
// stage on the board. The hearts were never checked, so the "wait for the hearts" loops
// must stop on the finished board by themselves.
await scenario('player: the opponent forfeits during Performance and the finished board still says "performance"', async () => {
  const start = playing(8, 'performance');
  const stale = finishedBoard(12, { end_reason: 'disconnect', live_show: { stage: 'performance', stage_seq: 8, turn: 3 } });
  const w = makeWorld({ fetches: [stale], serverRepeatsLastBoard: true });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.calls.filter((x) => x === 'fetch').length, 1, 'the runner asks the server once: a finished match has no hearts to wait for');
  ok(w.clock.t < 1000, `no 8 second wait on "Checking hearts" (waited ${w.clock.t} ms)`);
  expectHandedOverOnce(w, 12, 'forfeit');
  const c = w.finishCalls[0] || {};
  eq(c.spectacle, false, 'the show panel is closed before the finish path starts');
  eq(c.heartHold, false, 'and "Checking hearts" is gone with it');
  eq(c.prevSeq, 8, 'with the Performance board as the board from before the finish');
  eq(c.lastSeqBefore, 8, 'lastSeq was not moved past the finished board');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no Win/Loss verdict is invented for a show that was cut off');
});

await scenario('spectator: the same forfeit during Performance', async () => {
  const start = playing(8, 'performance');
  const stale = finishedBoard(12, { end_reason: 'disconnect', live_show: { stage: 'performance', stage_seq: 8, turn: 3 } });
  const w = makeWorld({ fetches: [stale], serverRepeatsLastBoard: true, G: { isSpectator: true } });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.calls.filter((x) => x === 'fetch').length, 1, 'the runner asks the server once');
  ok(w.clock.t < 500, `no 2.5 second catch-up wait on a finished match (waited ${w.clock.t} ms)`);
  expectHandedOverOnce(w, 12, 'forfeit');
  const c = w.finishCalls[0] || {};
  eq(c.spectacle, false, 'the show panel is closed before the finish path starts');
  eq(c.prevSeq, 8, 'with the Performance board as the board from before the finish');
  eq(c.lastSeqBefore, 8, 'lastSeq was not moved past the finished board');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'a spectator never acks');
  eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no Win/Loss verdict is invented for a show that was cut off');
});

await scenario('a match that goes on: the wait for the hearts still waits', async () => {
  // The other side of the two scenarios above: the same loops, a board that is not finished.
  const start = playing(8, 'performance');
  const stillPerformance = playing(8, 'performance');
  const outcomes = playing(9, 'outcomes');
  const w = makeWorld({ fetches: [stillPerformance, stillPerformance, stillPerformance, outcomes, null] });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  ok(w.calls.filter((x) => x === 'fetch').length >= 4, 'the runner keeps asking until the hearts are in');
  ok(w.calls.includes('beat:outcomes'), 'and then presents the outcomes');
  eq(w.finishCalls.length, 0, 'no finish');
});

await scenario('replay viewer: the finished last frame still gets its Win/Loss verdict and the Lives leave the mat', async () => {
  const start = playing(8, 'performance');
  const fin = finishedBoard(12);
  const w = makeWorld({ fetches: [fin], replay: true });
  w.G.gameState = start;
  w.G.lastSeq = 8;
  await w.run(playing(6, 'live_start'), start, 'p1');
  eq(w.finishCalls.length, 0, 'the match-finish path is not run inside a replay');
  eq(w.calls.filter((x) => x === 'verdict').length, 1, 'the verdict of the last round is shown, once');
  eq((w.verdictRecs[0] || {}).finishFlag, false, 'without the "match is finishing" hold on the poll gate');
  eq((w.verdictRecs[0] || {}).status, 'finished', 'for the finished frame');
  eq(w.calls.filter((x) => x === 'exits:12').length, 1, 'and the Lives leave the mat, once');
  eq((w.exitRecs[0] || {}).finishFlag, false, 'also without that hold');
  eq(w.G._finishedSeenState ?? null, null, 'the match watchdog is never told about a replay frame');
  eq(w.G.gameState?.seq, 12, 'the frame is current');
  eq(w.G.lastSeq, 12, 'and lastSeq follows it');
  eq(!!w.G._finishLivePresentationActive, false, 'the finish flag is down afterwards');
  ok(!w.calls.some((x) => x.startsWith('ack:')), 'a replay never acks');
});

// A finish that came in by another road (a forced pull, a poll that was already under way) is
// being applied and waits for the show panel to go away. The runner then gets the same finished
// board from its own fetch. A forfeit leaves the stage on that board, and the runner used to
// keep the panel up for such a stage: the waiting finish sat on it for 12 to 15 seconds.
for (const [label, startStage, staleStage, staleSeq, spectator] of [
  ['player, forfeit during Performance', 'performance', 'performance', 8, false],
  ['player, forfeit on the results', 'outcomes', 'outcomes', 9, false],
  ['player, forfeit before the verdict beat was confirmed', 'outcomes', 'judge', 10, false],
  ['spectator, forfeit during Performance', 'performance', 'performance', 8, true],
]) {
  await scenario(`a finish is already being applied and waits for the panel (${label})`, async () => {
    const start = playing(staleSeq === 8 ? 8 : 9, startStage);
    const stale = finishedBoard(12, { end_reason: 'disconnect', live_show: { stage: staleStage, stage_seq: staleSeq, turn: 3 } });
    const w = makeWorld({ fetches: [stale], serverRepeatsLastBoard: true, G: { isSpectator: spectator } });
    w.G.gameState = start;
    w.G.lastSeq = start.seq;
    w.G._finishApplyInFlight = 1;
    w.G._finishLivePresentationActive = true;
    await w.run(playing(6, 'live_start'), start, 'p1');
    ok(w.calls.includes(`beat:${startStage}`), 'the beat was presented, so the show panel was up');
    eq(w.G._perfSpectacleActive, false, 'the runner closes the panel: the waiting finish can go on at once');
    ok(w.calls.includes('close'), 'through the normal close');
    eq(w.finishCalls.length, 0, 'it does not start a second finish');
    eq(w.calls.filter((x) => x === 'win').length, 0, 'and opens no result of its own');
    eq(w.calls.filter((x) => x === 'verdict').length, 0, 'no verdict is played for a show that was cut off');
    ok(!w.calls.some((x) => x.startsWith('exits:')), 'the Lives are left to the finish that is running');
    eq(w.G.lastSeq, start.seq, 'the finished board is left to the finish that owns it');
    ok(w.G.gameState?.status !== 'finished', 'and is not made current by the runner');
    eq(w.G._liveShowRunnerActive, false, 'the runner flag is cleared');
    eq(w.G._liveRoundPlaybackActive, false, 'and the playback flag');
    eq(w.G._livePollHold, false, 'polls are released');
    eq(w.G._finishLivePresentationActive, true, 'the finish flag stays with the finish that is still running');
    eq(w.G._finishApplyInFlight, 1, 'and so does its count');
  });
}

await scenario('no finish involved: a confirmed beat keeps its panel while the other player is awaited', async () => {
  // The other side of the scenarios above. This is the "leftover panel" the finish path meets later.
  const start = playing(9, 'outcomes');
  const w = makeWorld({ fetches: [playing(9, 'outcomes')] });
  w.G.gameState = start;
  w.G.lastSeq = 9;
  await w.run(playing(8, 'performance'), start, 'p1');
  eq(w.G._perfSpectacleActive, true, 'the results stay on screen');
  ok(!w.calls.includes('close'), 'nothing closes them');
  eq(w.G._liveShowRunnerActive, false, 'while the runner itself is gone');
  eq(w.G._liveRoundPlaybackActive, false, 'with its playback flag');
  eq(w.finishCalls.length, 0, 'no finish');
});

/**
 * The finish path's "play what is left of the Live round" step (maybePlayFinalLiveRoundPresentation),
 * real source, over stand-ins. Time is virtual: waitForLivePresentationIdle resolves at once and
 * records how long it would have waited.
 */
function makeFinalWorld(opts = {}) {
  const calls = [];
  let waited = 0;
  const judgePresented = new Set(opts.judgePresented || []);
  const doneTurns = new Set(opts.doneTurns || []);
  const G = Object.assign({
    roomId: ROOM, playerId: 'p1',
    animating: false,
    _perfSpectacleActive: false, _liveSpectacleGateRunning: false,
    _liveRoundPlaybackActive: false, _liveShowRunnerActive: false,
    _livePostRevealBoard: null, _presentationAborted: false,
  }, opts.G || {});
  const director = { active: !!opts.director };
  const busyNow = () => !!(G._liveSpectacleGateRunning || G._liveRoundPlaybackActive
    || G._perfSpectacleActive || G.animating || director.active);
  const env = {
    G,
    LiveRoundDirector: director,
    TCG_DEBUG: { log() {}, warn() {}, trans: () => ({}) },
    prepareLiveResultsRecovery: () => { calls.push('prepare'); },
    inferLiveShowTurn: () => 3,
    liveSpectacleDoneForTurn: (t) => doneTurns.has(t),
    liveRoundResultsPresentationOwed: () => !judgePresented.has(3),
    waitForLivePresentationIdle: async (ms) => {
      calls.push(`wait:${ms}`);
      // Whatever is running finishes (opts.settles), or nothing ever does and the cap is hit.
      if (opts.settles) {
        opts.settles(G, director, { judgePresented, doneTurns });
        return !busyNow();
      }
      if (busyNow()) { waited += ms; return false; }
      return true;
    },
    ensureLiveRoundJudgeResultsPresented: async (prev, next, myId) => {
      if (judgePresented.has(3)) return false;
      calls.push('verdict');
      env.verdictRec = {
        panelUp: !!G._perfSpectacleActive, prevSeq: prev?.seq, nextSeq: next?.seq, myId,
      };
      G.animating = true;
      await null;
      G.animating = false;
      judgePresented.add(3);
      doneTurns.add(3);
      return true;
    },
    perfCloseSpectacle: () => { calls.push('close'); G._perfSpectacleActive = false; },
    playOwedLiveStorageOutcomesBeforeFinish: async () => {
      calls.push('storage');
      env.storagePanelUp = !!G._perfSpectacleActive;
    },
    abortStuckLiveRoundPlayback: () => {
      calls.push('abort');
      G._perfSpectacleActive = false; G._liveRoundPlaybackActive = false;
      G._liveSpectacleGateRunning = false; G.animating = false; director.active = false;
      return true;
    },
    abortGameplayPresentation: () => { calls.push('hard-abort'); },
    liveRoundPresentationPlan: () => ({
      needsLiveReveal: false, wantsSpectacle: !judgePresented.has(3), wantsEmptyRound: false, showTurn: 3,
    }),
    liveStorageStillNeedsOutcomeExits: () => !!opts.storageOwed,
    presentLiveRound: async () => {
      calls.push('round');
      env.roundPanelUp = !!G._perfSpectacleActive;
      judgePresented.add(3);
    },
    releaseLivePollsAndFlush: () => { calls.push('release'); },
    verdictRec: null, storagePanelUp: null, roundPanelUp: null,
  };
  // eslint-disable-next-line no-new-func
  const run = new Function('env', `with (env) { ${finalRoundSrc}\nreturn maybePlayFinalLiveRoundPresentation; }`)(env);
  return { G, env, calls, run, director, waited: () => waited };
}

await scenario('two players: the finished board arrives while a confirmed results panel is still up', async () => {
  const prev = playing(20, 'outcomes');
  const fin = finishedBoard(22);
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true } });
  const played = await w.run(prev, fin, []);
  eq(w.waited(), 0, 'no time is spent waiting for a panel that nothing is going to close');
  ok(!w.calls.some((c) => c.startsWith('wait:')), 'the idle wait is not entered at all');
  eq(w.calls.filter((c) => c === 'verdict').length, 1, 'the Win/Loss verdict is played once');
  eq(w.env.verdictRec, { panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p1' },
    'on the panel that is already up, from the last board before the finish');
  ok(!w.calls.includes('round'), 'the round is not played a second time');
  ok(!w.calls.includes('abort') && !w.calls.includes('hard-abort'), 'nothing has to be aborted');
  ok(w.calls.includes('storage') && w.env.storagePanelUp === false, 'the panel is closed before the Lives leave the mat');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed when the step returns');
  eq(w.G.animating, false, 'nothing is left marked as animating');
  eq(played, true, 'the step reports that it played the end of the round');
});

await scenario('spectator watching from the second seat: the leftover panel gets the verdict as seen from that seat', async () => {
  // A spectator's boards carry no seat of their own (my_id is null); the seat is the one being watched.
  const prev = playing(20, 'outcomes', { my_id: null, view_as: 'p1' });
  const fin = finishedBoard(22, { my_id: null, view_as: 'p1' });
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true, isSpectator: true, playerId: 'p2' } });
  const played = await w.run(prev, fin, []);
  eq(w.waited(), 0, 'no wait');
  eq(w.calls.filter((c) => c === 'verdict').length, 1, 'the Win/Loss verdict is played once');
  eq(w.env.verdictRec, { panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p2' }, 'for the seat the spectator is watching from');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed when the step returns');
  eq(played, true, 'the step reports that it played the end of the round');
});

await scenario('the same, verdict already shown before the other player confirmed', async () => {
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true }, judgePresented: [3], doneTurns: [3] });
  const played = await w.run(playing(20, 'outcomes'), finishedBoard(22), []);
  eq(w.waited(), 0, 'no wait');
  eq(w.calls.filter((c) => c === 'verdict' || c === 'round').length, 0, 'nothing is replayed');
  eq(w.G._perfSpectacleActive, false, 'the leftover panel is closed');
  eq(played, true, 'and the step is done');
});

await scenario('a leftover panel and a forfeit that left the stage on the finished board', async () => {
  const fin = finishedBoard(22, { end_reason: 'disconnect', live_show: { stage: 'outcomes', stage_seq: 20, turn: 3 } });
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true } });
  await w.run(playing(20, 'outcomes'), fin, []);
  eq(w.waited(), 0, 'no wait');
  eq(w.calls.filter((c) => c === 'verdict').length, 0, 'no verdict is played on the leftover panel for a show that was cut off');
  ok(w.calls.includes('round') && w.env.roundPanelUp === false,
    'the round step that follows starts from a closed panel, as it does after the wait');
  ok(!w.calls.includes('abort') && !w.calls.includes('hard-abort'),
    'nothing was stuck, so nothing is aborted on the way (the abort is for a presentation that outlived the wait)');
  eq(w.calls.filter((c) => c === 'close').length, 1, 'the leftover panel is closed once');
});

await scenario('a leftover panel and a finished board whose show reached its last stage ("done")', async () => {
  // The server normally clears the show when a round is settled; "done" is the same moment.
  const fin = finishedBoard(22, { live_show: { stage: 'done', stage_seq: 21, turn: 3 } });
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true } });
  const played = await w.run(playing(20, 'outcomes'), fin, []);
  eq(w.waited(), 0, 'no wait');
  eq(w.calls.filter((c) => c === 'verdict').length, 1, 'the Win/Loss verdict is played once');
  eq(w.env.verdictRec, { panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p1' }, 'on the panel that is already up');
  ok(!w.calls.includes('round'), 'the round is not played a second time');
  ok(!w.calls.includes('abort') && !w.calls.includes('hard-abort'), 'nothing has to be aborted');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed when the step returns');
  eq(played, true, 'the step reports that it played the end of the round');
});

// A round that ends WITHOUT ending the match. The player who confirmed the results first is
// left on the results panel; the other player's confirmation settles the round on the server
// (no verdict beat is served) and the next board arrives by poll with the show cleared. The
// code that applies that board raises G.animating itself before it asks for the end of the
// round to be played, and that flag used to make the leftover panel look busy: 15 seconds
// frozen on the results, then no verdict at all.
await scenario('the round ends, the match goes on: the caller\'s own "animating" flag does not hide a leftover panel', async () => {
  const prev = playing(20, 'outcomes');
  const next = playing(22, null, { phase: 'main_first', turn: 4 });
  const w = makeFinalWorld({ G: { _perfSpectacleActive: true, animating: true } });
  const played = await w.run(prev, next, [], { callerHoldsAnimating: true });
  eq(w.waited(), 0, 'no time is spent waiting');
  ok(!w.calls.some((c) => c.startsWith('wait:')), 'the idle wait is not entered at all');
  eq(w.calls.filter((c) => c === 'verdict').length, 1, 'the Win/Loss verdict is played once');
  eq(w.env.verdictRec, { panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p1' },
    'on the results panel that is still up, from the results board to the board after the round');
  ok(!w.calls.includes('round'), 'the round is not played a second time');
  ok(!w.calls.includes('abort') && !w.calls.includes('hard-abort'), 'nothing is aborted');
  ok(w.calls.includes('storage') && w.env.storagePanelUp === false, 'the panel is closed before the Lives leave the mat');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed when the step returns');
  eq(played, true, 'the step reports that it played the end of the round');
});

await scenario('the same board, but an animation was already running when it arrived: the old wait is kept', async () => {
  for (const [label, opts] of [
    ['no option given', undefined],
    ['the caller says the flag is not its own', { callerHoldsAnimating: false }],
  ]) {
    const prev = playing(20, 'outcomes');
    const next = playing(22, null, { phase: 'main_first', turn: 4 });
    const w = makeFinalWorld({ G: { _perfSpectacleActive: true, animating: true } });
    const played = opts ? await w.run(prev, next, [], opts) : await w.run(prev, next, []);
    eq(w.calls.filter((c) => c === 'wait:15000').length, 1, `${label}: the running animation is waited for`);
    eq(w.waited(), 15000, `${label}: up to the 15 second cap when it never ends`);
    eq(w.calls.filter((c) => c === 'verdict').length, 0, `${label}: no verdict is started on top of it`);
    ok(w.calls.indexOf('abort') > w.calls.indexOf('wait:15000'), `${label}: the stuck presentation is cleared only after the cap`);
    eq(w.calls.filter((c) => c === 'round').length, 1, `${label}: and the end of the round is then played by the usual step`);
    eq(played, true, `${label}: which is reported`);
  }
});

await scenario('the caller\'s own flag excuses only that flag: a runner, a gate, playback or the director is still waited for', async () => {
  for (const [label, flags, director] of [
    ['playback', { _perfSpectacleActive: true, animating: true, _liveRoundPlaybackActive: true }, false],
    ['gate', { _perfSpectacleActive: true, animating: true, _liveSpectacleGateRunning: true }, false],
    ['runner', { _perfSpectacleActive: true, animating: true, _liveShowRunnerActive: true }, false],
    ['director', { _perfSpectacleActive: true, animating: true }, true],
  ]) {
    const w = makeFinalWorld({ G: flags, director });
    await w.run(playing(20, 'outcomes'), playing(22, null, { phase: 'main_first', turn: 4 }), [], { callerHoldsAnimating: true });
    eq(w.calls.filter((c) => c === 'wait:15000').length, 1, `${label}: waited for`);
    eq(w.calls.filter((c) => c === 'verdict').length, 0, `${label}: no verdict is started on top of it`);
  }
});

await scenario('a presentation that is really running is still waited for', async () => {
  // The other paths of #398/#399: a runner, a gate, a director or an animation is at work.
  for (const [label, flags, director] of [
    ['playback', { _perfSpectacleActive: true, _liveRoundPlaybackActive: true }, false],
    ['gate', { _perfSpectacleActive: true, _liveSpectacleGateRunning: true }, false],
    ['runner', { _perfSpectacleActive: true, _liveShowRunnerActive: true }, false],
    ['animating', { _perfSpectacleActive: true, animating: true }, false],
    ['director', { _perfSpectacleActive: true }, true],
    ['playback without the panel', { _liveRoundPlaybackActive: true }, false],
  ]) {
    const w = makeFinalWorld({
      G: flags,
      director,
      settles: (G, d, sets) => {
        // It finishes on its own: verdict shown, panel closed, flags down.
        G._perfSpectacleActive = false; G._liveRoundPlaybackActive = false;
        G._liveSpectacleGateRunning = false; G._liveShowRunnerActive = false;
        G.animating = false; d.active = false;
        sets.judgePresented.add(3); sets.doneTurns.add(3);
      },
    });
    const played = await w.run(playing(20, 'outcomes'), finishedBoard(22), []);
    eq(w.calls.filter((c) => c === 'wait:15000').length, 1, `${label}: the finish path waits for it`);
    eq(w.calls.filter((c) => c === 'verdict' || c === 'round').length, 0, `${label}: and does not start a second show over it`);
    eq(played, true, `${label}: the step reports the round as played`);
  }
});

await scenario('nothing on screen: the last round is played as before', async () => {
  const w = makeFinalWorld({});
  const played = await w.run(playing(20, 'outcomes'), finishedBoard(22), []);
  ok(!w.calls.some((c) => c.startsWith('wait:')), 'no wait');
  eq(w.calls.filter((c) => c === 'round').length, 1, 'the round is presented by the usual step');
  eq(played, true, 'and reported');
});

await scenario('the results were already shown and only the Lives are still on the mat: they leave, and the round is not played again', async () => {
  const w = makeFinalWorld({ judgePresented: [3], doneTurns: [3], storageOwed: true });
  const played = await w.run(playing(20, 'outcomes'), finishedBoard(22), []);
  eq(w.calls.filter((c) => c === 'storage').length, 1, 'the Lives leave the mat, once');
  eq(w.calls.filter((c) => c === 'round' || c === 'verdict').length, 0, 'the round and its verdict are not shown a second time');
  ok(!w.calls.some((c) => c.startsWith('wait:')), 'no wait');
  ok(w.calls.indexOf('release') > w.calls.indexOf('storage'), 'polls are released afterwards');
  eq(w.G.animating, false, 'nothing is left marked as animating');
  eq(played, true, 'and the step reports that it played something');
});

await scenario('nothing of the last round is owed: the step plays nothing and says so', async () => {
  const w = makeFinalWorld({ judgePresented: [3], doneTurns: [3] });
  const played = await w.run(playing(20, 'outcomes'), finishedBoard(22), []);
  eq(w.calls.filter((c) => c === 'storage' || c === 'round' || c === 'verdict').length, 0, 'nothing is played');
  eq(played, false, 'and the caller is told, so it paints the finished board itself');
});

/**
 * The real client/js/state-apply.js, loaded whole into a page-like world: onState,
 * applyFinishedState, applyStateUpdate and the match watchdog below are the shipped code, not
 * copies. Around it: recording stand-ins for the page, the real presentation-guards.js, and the
 * real "end of the Live round" step, idle wait and "leftover panel" test from spectacle.js.
 * Time is virtual: Date.now and setTimeout run on a clock that only `settle` and `tick` move.
 */
const T0 = 1000000;
function makeApplyWorld(opts = {}) {
  const clock = { t: T0 };
  const at = () => clock.t - T0;
  const calls = [];
  const log = [];
  const note = (name) => { calls.push(name); log.push({ name, at: at() }); };
  const shows = [];
  const timers = [];
  let timerSeq = 0;
  const judgePresented = new Set(opts.judgePresented || []);
  const doneTurns = new Set(opts.doneTurns || []);
  // Lives of the last round that are still in Live storage (opts.storageOwed) until they are
  // shown leaving the mat.
  let livesOnMat = !!opts.storageOwed;
  const G = Object.assign({
    roomId: ROOM, token: 'seat', playerId: 'p1', _gameSessionEpoch: 7, lastSeq: 0, gameState: null,
    isSpectator: false, polling: true, _liveShowRunnerEpoch: 0,
  }, opts.G || {});
  const page = { winOpen: !!opts.winOpen, screen: 'screen-game' };
  const winOverlay = {
    classList: {
      contains: (c) => c === 'open' && page.winOpen,
      remove: (c) => { if (c === 'open') page.winOpen = false; },
    },
  };
  class VirtualDate extends Date { static now() { return clock.t; } }
  const director = {
    active: !!opts.director,
    end() { this.active = false; },
    abort() { this.active = false; },
  };
  const noop = () => {};
  const win = {
    G,
    Date: VirtualDate,
    LiveRoundDirector: director,
    LLTCG_PRESENTATION_GUARDS: realGuards,
    TCG_DEBUG: { log() {}, logOnce() {}, warn() {}, snap: (s) => s, trans: () => ({}) },
    document: {
      hidden: false,
      getElementById: (id) => (id === 'overlay-win' ? winOverlay : null),
      querySelector: (sel) => (sel === '.screen.active' ? { id: page.screen } : null),
      querySelectorAll: () => [],
      addEventListener: noop,
    },
    sessionStorage: { getItem: () => null, setItem: noop },
    addEventListener: noop,
    setInterval: () => 0,
    clearInterval: noop,
    setTimeout: (fn, ms) => {
      const id = ++timerSeq;
      timers.push({ id, at: clock.t + (Number(ms) || 0), ms: Number(ms) || 0, fn });
      return id;
    },
    clearTimeout: (id) => {
      const i = timers.findIndex((t) => t.id === id);
      if (i >= 0) timers.splice(i, 1);
    },

    // --- the page around the finish path -------------------------------------------------
    showScr: (name) => { page.screen = `screen-${name}`; },
    closeM: noop,
    clearDeferredPromptState: noop,
    clearPvPWatchdog: noop,
    resetMovementLedger: noop,
    catchUpGameLog: noop,
    flushPostLiveLogBanners: noop,
    renderGame: (board) => { note(`render:${board?.seq}`); },
    stopPoll: () => { G.polling = false; note('stopPoll'); },
    resumePollingTick: (ms) => { note(`resume:${ms}`); },
    showWin: (s, o) => {
      note('showWin');
      shows.push({
        at: at(),
        seq: s?.seq,
        boardIsCurrent: G.gameState === s,
        currentStatus: G.gameState?.status ?? null,
        currentSeq: G.gameState?.seq ?? null,
        lastSeq: G.lastSeq,
        panelUp: !!G._perfSpectacleActive,
        expectRoomId: o?.expectRoomId,
        expectEpoch: o?.expectEpoch,
      });
      page.winOpen = true;
    },
    syncWinRankedPrReward: (s, won) => { note(`pr:${won}`); },
    syncWinSeasonChange: (s) => { note(`season:${s?.seq}`); },
    // Same rule as the real one (index.html) for the boards used here.
    gameResignedBy: (s) => (s && (s.end_reason === 'resign' || s.resigned_by) ? (s.resigned_by || true) : null),
    // Same rule as the real one (index.html): the winner's third Success Live came with this
    // finished board, judged against the board from BEFORE the finish. Asked with a finished
    // "previous" board it answers no, which is how the celebration used to get lost.
    shouldPlaySuccessLiveTriumph: (prev, s) => {
      if (!s || s.status !== 'finished') return false;
      if (win.gameResignedBy(s)) return false;
      if (prev?.status === 'finished') return false;
      if (!s.winner) return false;
      if ((s.players?.[s.winner]?.success_lives || []).length !== 3) return false;
      return (prev?.players?.[s.winner]?.success_lives || []).length < 3;
    },
    playSuccessLiveTriumphCelebration: async (s, myId) => {
      note('triumph');
      win.triumphRec = {
        at: at(), seq: s?.seq, myId, animating: !!G.animating, boardIsCurrent: G.gameState === s,
        panelUp: !!G._perfSpectacleActive, winOpen: page.winOpen,
      };
      if (opts.onTriumph) await opts.onTriumph(G);
    },
    // Like the real one: nothing happens when no Live of the round is left in Live storage.
    playOwedLiveStorageOutcomesBeforeFinish: async (from, final, myId) => {
      if (!livesOnMat) return false;
      note('storage');
      win.storageRecs.push({
        at: at(), fromSeq: from?.seq ?? null, toSeq: final?.seq ?? null, myId,
        animating: !!G.animating, panelUp: !!G._perfSpectacleActive, winOpen: page.winOpen,
      });
      if (opts.onStorage) await opts.onStorage(G);
      livesOnMat = false;
      return true;
    },
    triumphRec: null,
    storageRecs: [],
    // Like the real one: ends every presentation (panel, flags, poll hold) and retires a runner.
    abortGameplayPresentation: (o = {}) => {
      note(o.skipAbortFlag ? 'abort:soft' : 'abort:all');
      G._liveShowRunnerEpoch = (G._liveShowRunnerEpoch || 0) + 1;
      director.active = false;
      G._perfSpectacleActive = false;
      G._perfHeartCheckHold = false;
      G._liveShowRunnerActive = false;
      G.animating = false;
      G._livePollHold = false;
      G._liveRoundPlaybackActive = false;
      G._liveSpectacleGateRunning = false;
    },
    abortStuckLiveRoundPlayback: () => { note('abort:stuck'); return false; },
    perfCloseSpectacle: () => {
      note('close');
      G._perfSpectacleActive = false;
      G._perfHeartCheckHold = false;
      G._perfSpectaclePhase = 'closed';
    },
    perfClearHeartCheckHold: () => { G._perfHeartCheckHold = false; },

    // --- what the real "end of the Live round" step calls ---------------------------------
    // First thing the end-of-round step does: note what the page looked like when it started.
    prepareLiveResultsRecovery: () => { win.stepEntry = { animating: !!G.animating, panelUp: !!G._perfSpectacleActive }; },
    inferLiveShowTurn: () => 3,
    liveSpectacleDoneForTurn: (t) => doneTurns.has(Number(t)),
    liveRoundResultsPresentationOwed: (prev, next) => !!prev && !!next && !judgePresented.has(3),
    ensureLiveRoundJudgeResultsPresented: async (prev, next, myId) => {
      if (!prev || !next || judgePresented.has(3)) return false;
      note('verdict');
      win.verdictRec = { at: at(), panelUp: !!G._perfSpectacleActive, prevSeq: prev.seq, nextSeq: next.seq, myId };
      // The real one holds "animating" while it shows the verdict on the panel, then closes the
      // panel and marks the turn done.
      G.animating = true;
      // It also makes the board it presents the current one, without moving lastSeq.
      if (opts.verdictCommits) G.gameState = next;
      await null;
      G._perfSpectacleActive = false;
      G.animating = false;
      judgePresented.add(3);
      doneTurns.add(3);
      return true;
    },
    liveRoundPresentationPlan: () => ({
      needsLiveReveal: false, wantsSpectacle: !judgePresented.has(3), wantsEmptyRound: false, showTurn: 3,
    }),
    liveStorageStillNeedsOutcomeExits: () => livesOnMat,
    presentLiveRound: async () => {
      note('round');
      judgePresented.add(3);
      doneTurns.add(3);
    },
    verdictRec: null,
    stepEntry: null,

    // --- what applying an ordinary board calls on the way to the Live show branches ---------
    syncPromptSubmitState: noop,
    clearStaleOpponentSkillWaitIfResolved: noop,
    restorePerfSpectacleDoneKey: noop,
    markSpectacleDoneFromState: noop,
    isLiveSetPhase: (ph) => ph === 'live_set' || ph === 'live_set_first' || ph === 'live_set_second',
    syncDeferredHandDrawMask: noop,
    syncLiveSuccessPresentationDefer: noop,
    refreshLiveSetStorageBaseline: noop,
    logWasTruncated: () => false,
    resyncGameLogFromState: noop,
    ensurePerfSpectacleNotStaleDone: noop,
    maybeToastWrFizzleFromLog: noop,
    maybeResetBatonTouchToggle: noop,
    applyReplayStateFromPoll: noop,
    stashPerfYellRevealCache: noop,
    isActiveGameplay: (s) => s?.status === 'playing',
    effectiveEmptyLiveRoundPrev: () => null,
    liveSetPlacementInProgress: () => false,
    shouldPresentEmptyLiveRound: () => false,
    emptyLiveRoundAlreadyPresented: () => true,
    emptyLiveRoundShowTurn: () => null,
    detectPendingLiveSpectacleTurn: () => null,
    sealLiveShowSpectacleTurn: (board) => { note(`seal:${board?.seq}`); },
    playLiveShowPostJudgeStorageExits: async (from, to) => { note(`exits:${to?.seq}`); },
    ensurePendingPromptSurfaced: (board) => { note(`prompt:${board?.seq}`); },
    doCPU: (board) => { note(`cpu:${board?.seq}`); },
    armWatchdog: noop,
    clearHandArrivingFlags: noop,
    presentServerLiveShowStage: async (prev, s) => {
      note(`runner:${s?.seq}`);
      if (opts.onRunner) await opts.onRunner(G, s);
      return true;
    },
  };
  const env = new Proxy(win, {
    has: () => true,
    get: (t, k) => {
      if (k === Symbol.unscopables) return undefined;
      if (k in t) return t[k];
      if (k === 'window' || k === 'globalThis' || k === 'self') return env;
      return k in globalThis ? globalThis[k] : undefined;
    },
    set: (t, k, v) => { t[k] = v; return true; },
  });
  // The real idle wait, "leftover panel" test and end-of-round step.
  // eslint-disable-next-line no-new-func
  const real = new Function('env', `with (env) { ${finalStepSrc}\n return { waitForLivePresentationIdle, liveShowPanelLeftOver, maybePlayFinalLiveRoundPresentation }; }`)(env);
  win.waitForLivePresentationIdle = real.waitForLivePresentationIdle;
  win.liveShowPanelLeftOver = real.liveShowPanelLeftOver;
  win.maybePlayFinalLiveRoundPresentation = opts.finalRound
    ? (async (prev, s, entries, o) => { note('final-round'); return opts.finalRound(G, prev, s, o); })
    : real.maybePlayFinalLiveRoundPresentation;
  // The real state-apply.js. It is an IIFE over `window`, and `window` is this world here.
  // eslint-disable-next-line no-new-func
  new Function('env', `with (env) { ${applySrc}\n }`)(env);

  /** Let everything that is ready run, without moving the clock. */
  const drain = () => new Promise((r) => setImmediate(r));
  /**
   * Wait for `promise`, moving the clock from timer to timer while it is not done. Only timers
   * the awaited code is waiting on fire: once the promise is done, later timers stay armed.
   */
  async function settle(promise, limitMs = 120000) {
    let done = false;
    let error = null;
    Promise.resolve(promise).then(() => { done = true; }, (e) => { done = true; error = e; });
    const start = clock.t;
    for (;;) {
      await drain();
      if (done) break;
      const next = timers.slice().sort((a, b) => a.at - b.at || a.id - b.id)[0];
      if (!next) throw new Error('stuck: still waiting, and no timer is left that could end the wait');
      if (next.at - start > limitMs) throw new Error(`stuck: still waiting after ${limitMs} ms`);
      timers.splice(timers.indexOf(next), 1);
      clock.t = Math.max(clock.t, next.at);
      next.fn();
    }
    if (error) throw error;
  }
  /** Fire one armed timer by its delay (the ranked follow-up timer is the 15000 one). */
  async function fireTimer(ms) {
    const t = timers.find((x) => x.ms === ms);
    if (!t) return false;
    timers.splice(timers.indexOf(t), 1);
    clock.t = Math.max(clock.t, t.at);
    t.fn();
    await drain();
    return true;
  }
  /** One second passes and the match watchdog looks at the page, `seconds` times. */
  function tick(seconds = 1) {
    for (let i = 0; i < seconds; i++) {
      clock.t += 1000;
      win.matchWatchdogTick();
    }
  }
  return {
    G, win, env, calls, log, shows, timers, page, clock, director, at, settle, fireTimer, tick, drain,
    judgePresented, doneTurns,
    timeOf: (name) => (log.find((x) => x.name === name) || {}).at ?? null,
    count: (name) => calls.filter((x) => x === name).length,
    hasTimer: (ms) => timers.some((x) => x.ms === ms),
  };
}

const RESIGNED = { end_reason: 'resign', resigned_by: 'p2', phase: 'live_judge' };

// --- applyFinishedState: its own bookkeeping (the runner world's stand-in copies it) -----------

await scenario('applyFinishedState: it marks itself as "a finish is running" before anything can wait, and lets go at the end', async () => {
  const prev = playing(20, 'outcomes');
  const fin = finishedBoard(22);
  let release;
  const gateOpen = new Promise((r) => { release = r; });
  const w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 20 },
    judgePresented: [3], doneTurns: [3],
    finalRound: async () => { await gateOpen; return false; },
  });
  const p = w.win.applyFinishedState(fin, prev);
  // Nothing has been awaited yet: this is what a poll gate or a runner sees from the first moment.
  eq(w.G._finishApplyInFlight, 1, 'it counts itself as a running finish at once');
  eq(w.G._finishLivePresentationActive, true, 'and raises the "finish is presenting" flag at once');
  await w.drain();
  eq(w.count('showWin'), 0, 'the result is not open while the end of the round is still playing');
  eq(w.G._finishLivePresentationActive, true, 'and the flag is still up');
  release();
  await w.settle(p);
  eq(w.count('showWin'), 1, 'the result opens once');
  eq(w.G._finishApplyInFlight, 0, 'it stops counting itself when it is done');
  eq(w.G._finishLivePresentationActive, false, 'and lowers the flag');
  ok(w.calls.indexOf('abort:all') >= 0 && w.calls.indexOf('abort:all') < w.calls.indexOf('showWin'),
    'before the result opens it ends every Live presentation, which retires the runner that called it');
  eq(w.at(), 0, 'no time was spent waiting');
});

await scenario('applyFinishedState: two finishes overlap, the flag stays up until the last one ends', async () => {
  const prev = playing(20, 'outcomes');
  const fin = finishedBoard(22);
  const gates = [];
  const w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 20 },
    judgePresented: [3], doneTurns: [3],
    finalRound: () => new Promise((r) => { gates.push(() => r(false)); }),
  });
  const first = w.win.applyFinishedState(fin, prev);
  const second = w.win.applyFinishedState(fin, prev);
  eq(w.G._finishApplyInFlight, 2, 'both are counted');
  await w.drain();
  gates[0]();
  await w.settle(first);
  eq(w.G._finishApplyInFlight, 1, 'one is still running');
  eq(w.G._finishLivePresentationActive, true, 'so the poll gate is still kept out');
  gates[1]();
  await w.settle(second);
  eq(w.G._finishApplyInFlight, 0, 'none is running');
  eq(w.G._finishLivePresentationActive, false, 'and the flag is down');
});

await scenario('applyFinishedState: it fails part-way and still lets go of the flag', async () => {
  const prev = playing(20, 'outcomes');
  const w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 20 },
    finalRound: async () => { throw new Error('presentation blew up'); },
  });
  let threw = false;
  try { await w.settle(w.win.applyFinishedState(finishedBoard(22), prev)); } catch (e) { threw = true; }
  eq(threw, true, 'the error is not swallowed');
  eq(w.G._finishApplyInFlight, 0, 'no finish is left marked as running');
  eq(w.G._finishLivePresentationActive, false, 'and the poll gate is not kept out for ever');
});

for (const spectator of [false, true]) {
  const who = spectator ? 'spectator' : 'player';
  await scenario(`applyFinishedState (${who}): once the result is up, the finished board is the current one`, async () => {
    // The end-of-round step can report "played" without storing the finished board, and a
    // presentation can leave lastSeq on the board it started from.
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator },
      finalRound: async (G) => { G.lastSeq = 20; return true; },
    });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.shows.length, 1, 'the result opens once');
    const shown = w.shows[0] || {};
    eq(shown.seq, 22, 'for the finished board');
    eq(shown.boardIsCurrent, true, 'which is the current board when the result opens (rematch and ranked follow-up polls read it)');
    eq(shown.lastSeq, 22, 'and lastSeq is on it, so the same board is not applied a second time');
    eq([shown.expectRoomId, shown.expectEpoch], [ROOM, 7], 'the result is tied to this room and session');
    ok(w.calls.indexOf('abort:all') >= 0 && w.calls.indexOf('abort:all') < w.calls.indexOf('showWin'),
      'every Live presentation is ended before the result opens');
    eq(w.count('stopPoll'), 1, 'polling stops for an ordinary match');
  });

  await scenario(`applyFinishedState (${who}): a finished board the presentation already made current is left alone`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    const committed = finishedBoard(22, { committedByPresentation: true });
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator },
      finalRound: async (G) => { G.gameState = committed; return true; },
    });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.shows.length, 1, 'the result opens once');
    ok(w.G.gameState === committed, 'the board the presentation stored is still the current one');
    eq((w.shows[0] || {}).currentStatus, 'finished', 'and it is a finished board');
  });

  await scenario(`applyFinishedState (${who}): the player went to another match during the end of the round`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    const other = playing(3, null, { room_id: 'ROOM0002', phase: 'main_first' });
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator },
      // The other match is in a Live show of its own: a results panel is up there.
      finalRound: async (G) => {
        G.roomId = 'ROOM0002'; G.gameState = other; G.lastSeq = 3; G._perfSpectacleActive = true;
        return true;
      },
    });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.count('showWin'), 0, 'no result is opened over the other match');
    eq(w.count('close'), 0, 'its show panel is not closed');
    eq(w.G._perfSpectacleActive, true, 'and stays up');
    eq(w.count('abort:all') + w.count('abort:soft'), 0, 'nothing of its presentation is aborted');
    eq(w.at(), 0, 'and the old finish does not sit waiting on it');
    ok(w.G.gameState === other, 'its board is not replaced by the old finished board');
    eq(w.G.lastSeq, 3, 'and its lastSeq is not moved');
    eq(w.count('stopPoll'), 0, 'and its polling is not stopped');
    eq(w.G._finishLivePresentationActive, false, 'the finish flag is not left up');
  });
}

// --- round 3, E: the opponent resigns while this client's confirmed panel is still up ------------

for (const spectator of [false, true]) {
  const who = spectator ? 'spectator' : 'player';
  await scenario(`resignation with a leftover show panel (${who}): the result opens at once`, async () => {
    // This client confirmed a beat and waits for the other player; the runner is gone and only
    // the panel is left. The other player resigns. A resigned match skips the end-of-round
    // step, and the finish path used to sit on the panel for its full 12 second wait.
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22, RESIGNED);
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true, _perfHeartCheckHold: true },
    });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.count('showWin'), 1, 'the result opens');
    eq((w.shows[0] || {}).at, 0, 'with no wait at all');
    eq((w.shows[0] || {}).panelUp, false, 'on a closed show panel');
    eq(w.count('close'), 1, 'the leftover panel is closed once, the normal way');
    eq(w.G._perfHeartCheckHold, false, 'which also takes "Checking hearts" down');
    eq(w.count('abort:soft'), 0, 'nothing had to be cut off');
    eq(w.count('verdict') + w.count('round') + w.count('final-round'), 0, 'no Win/Loss verdict is played for a resignation');
    eq((w.shows[0] || {}).boardIsCurrent, true, 'the finished board is current when the result opens');
  });

  await scenario(`resignation while something is still running on the panel (${who}): the wait is kept`, async () => {
    for (const [label, flags, director] of [
      ['Live show runner', { _liveShowRunnerActive: true }, false],
      ['playback', { _liveRoundPlaybackActive: true }, false],
      ['spectacle gate', { _liveSpectacleGateRunning: true }, false],
      ['an animation', { animating: true }, false],
      ['the round director', {}, true],
    ]) {
      const prev = playing(20, 'outcomes');
      const fin = finishedBoard(22, RESIGNED);
      const w = makeApplyWorld({
        G: Object.assign({ gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true }, flags),
        director,
      });
      const p = w.win.applyFinishedState(fin, prev);
      await w.drain();
      eq(w.count('close'), 0, `${label}: the panel is not pulled away from under it`);
      eq(w.count('showWin'), 0, `${label}: and the result waits`);
      await w.settle(p);
      eq(w.count('showWin'), 1, `${label}: the result still opens`);
      eq((w.shows[0] || {}).at, 12000, `${label}: after the 12 second cap when it never ends`);
      ok(w.calls.indexOf('abort:soft') >= 0 && w.calls.indexOf('abort:soft') < w.calls.indexOf('showWin'),
        `${label}: which is when the stuck presentation is cut off`);
    }
  });

  await scenario(`resignation while something is running, and it ends by itself (${who})`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22, RESIGNED);
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true, _liveShowRunnerActive: true, _liveRoundPlaybackActive: true },
    });
    // The runner finishes its beat three seconds later and closes the panel itself.
    w.win.setTimeout(() => {
      w.G._liveShowRunnerActive = false;
      w.G._liveRoundPlaybackActive = false;
      w.G._perfSpectacleActive = false;
    }, 3000);
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.count('showWin'), 1, 'the result opens');
    ok((w.shows[0] || {}).at >= 3000 && (w.shows[0] || {}).at < 3200, `right after the runner is done (opened at ${(w.shows[0] || {}).at} ms)`);
    eq(w.count('close'), 0, 'the finish path never closed the panel itself');
    eq(w.count('abort:soft'), 0, 'and nothing had to be cut off');
  });

  await scenario(`resignation with nothing on screen (${who}): the result opens at once, as before`, async () => {
    const prev = playing(20, 'outcomes');
    const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, isSpectator: spectator } });
    await w.settle(w.win.applyFinishedState(finishedBoard(22, RESIGNED), prev));
    eq((w.shows[0] || {}).at, 0, 'no wait');
    eq(w.count('close'), 0, 'and no panel to close');
  });

  // Header item 4, end to end: the real finish path over the real end-of-round step.
  await scenario(`the match ends while a confirmed results panel is still up (${who}): verdict, then the result, no wait`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true } });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.count('verdict'), 1, 'the Win/Loss verdict is played once');
    eq(w.win.verdictRec && w.win.verdictRec.panelUp, true, 'on the panel that is already up');
    eq(w.win.verdictRec && w.win.verdictRec.at, 0, 'at once');
    eq(w.count('round'), 0, 'the round is not played a second time');
    eq(w.count('showWin'), 1, 'then the result opens');
    eq((w.shows[0] || {}).at, 0, 'with no 12 or 15 second wait');
    eq((w.shows[0] || {}).panelUp, false, 'on a closed show panel');
    ok(w.calls.indexOf('verdict') < w.calls.indexOf('showWin'), 'the verdict comes first');
    eq(w.count('abort:soft') + w.count('abort:stuck'), 0, 'nothing had to be cut off');
    eq(w.count('triumph'), 0, 'no Success celebration for a match that did not end on a third Success Live');
  });

  // The other side of the scenario above: something IS still running on that panel.
  await scenario(`the match ends on a results panel while an animation is really running (${who}): it is waited for, no verdict on top of it`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true, animating: true },
    });
    const p = w.win.applyFinishedState(fin, prev);
    await w.drain();
    eq(w.count('verdict') + w.count('round'), 0, 'nothing is started on top of the running animation');
    eq(w.count('close'), 0, 'the panel is not pulled away from under it');
    eq(w.count('showWin'), 0, 'and the result waits');
    await w.settle(p);
    eq(w.count('verdict'), 0, 'no verdict is played on the leftover panel later either');
    eq(w.timeOf('abort:stuck'), 15000, 'the wait runs to its 15 second cap when the animation never ends');
    eq(w.timeOf('round'), 15000, 'then the end of the round is played by the usual step');
    eq(w.count('showWin'), 1, 'and the result opens once');
    eq((w.shows[0] || {}).at, 15000, 'right after it');
    eq((w.shows[0] || {}).boardIsCurrent, true, 'with the finished board current');
    eq(w.G.animating, false, 'nothing is left marked as animating');
    eq(w.G._finishLivePresentationActive, false, 'and the finish flag is down');
  });

  // Header item 3 on the real finish path. The verdict makes the finished board the current
  // one, so the celebration must be decided from the board that was passed in as "previous".
  await scenario(`a third Success Live ends the match on a confirmed results panel (${who}): verdict, Success celebration, then the result`, async () => {
    const prev = playing(20, 'outcomes', { players: { p1: { success_lives: [{}, {}] }, p2: {} } });
    const fin = finishedBoard(22, { players: { p1: { success_lives: [{}, {}, {}] }, p2: {} } });
    let finishCelebration;
    const celebrating = new Promise((r) => { finishCelebration = r; });
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator, _perfSpectacleActive: true },
      verdictCommits: true,
      onTriumph: () => celebrating,
    });
    const p = w.win.applyFinishedState(fin, prev);
    await w.drain();
    eq(w.count('verdict'), 1, 'the Win/Loss verdict is played');
    eq(w.count('triumph'), 1, 'then the Success celebration starts, although the verdict already made the finished board current');
    eq(w.win.triumphRec, { at: 0, seq: 22, myId: 'p1', animating: true, boardIsCurrent: true, panelUp: false, winOpen: false },
      'at once, for the finished board, on a closed show panel, with the page marked as animating');
    eq(w.count('showWin'), 0, 'the result does not open over the celebration');
    eq(w.G._finishLivePresentationActive, true, 'and the poll gate is still kept out');
    finishCelebration();
    await w.settle(p);
    eq(w.count('showWin'), 1, 'the result opens when the celebration is over');
    eq(w.count('triumph'), 1, 'the celebration played once');
    ok(w.calls.indexOf('verdict') < w.calls.indexOf('triumph') && w.calls.indexOf('triumph') < w.calls.indexOf('showWin'),
      'in the order verdict, celebration, result');
    eq((w.shows[0] || {}).boardIsCurrent, true, 'the finished board is current when the result opens');
    eq(w.G.animating, false, 'nothing is left marked as animating');
    eq(w.at(), 0, 'and no time was spent waiting');
  });

  await scenario(`the results were already shown and the Lives are still on the mat when the match ends (${who}): they leave, then the result`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    let landed;
    const leaving = new Promise((r) => { landed = r; });
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator },
      judgePresented: [3], doneTurns: [3],
      storageOwed: true,
      onStorage: () => leaving,
    });
    const p = w.win.applyFinishedState(fin, prev);
    await w.drain();
    eq(w.count('storage'), 1, 'the Lives start leaving the mat');
    eq(w.win.storageRecs[0], { at: 0, fromSeq: 20, toSeq: 22, myId: 'p1', animating: true, panelUp: false, winOpen: false },
      'at once, from the last board before the finish to the finished board, with the page marked as animating');
    eq(w.count('round') + w.count('verdict'), 0, 'the round that was already shown is not played again');
    eq(w.count('showWin'), 0, 'the result waits for them');
    landed();
    await w.settle(p);
    eq(w.count('showWin'), 1, 'then the result opens');
    eq(w.count('storage'), 1, 'the Lives left once');
    eq(w.count('round') + w.count('verdict'), 0, 'and nothing else was replayed');
    eq(w.G.animating, false, 'nothing is left marked as animating');
    eq(w.at(), 0, 'no time was spent waiting');
  });

  await scenario(`the last round is played at the end of the match and its Lives are still on the mat afterwards (${who}): they leave before the result opens`, async () => {
    const prev = playing(20, 'outcomes');
    const fin = finishedBoard(22);
    let landed;
    const leaving = new Promise((r) => { landed = r; });
    const w = makeApplyWorld({
      G: { gameState: prev, lastSeq: 20, isSpectator: spectator },
      storageOwed: true,
      onStorage: () => leaving,
    });
    const p = w.win.applyFinishedState(fin, prev);
    await w.drain();
    eq(w.count('round'), 1, 'the end of the round is played');
    eq(w.count('storage'), 1, 'then the Lives start leaving the mat');
    ok(w.calls.indexOf('round') < w.calls.indexOf('storage'), 'in that order');
    eq(w.win.storageRecs[0], { at: 0, fromSeq: 20, toSeq: 22, myId: 'p1', animating: false, panelUp: false, winOpen: false },
      'from the last board before the finish to the finished board, before any result is open');
    eq(w.count('showWin'), 0, 'the result waits for them');
    eq(w.G._finishLivePresentationActive, true, 'with the poll gate kept out');
    landed();
    await w.settle(p);
    eq(w.count('showWin'), 1, 'then the result opens');
    eq(w.count('storage'), 1, 'the Lives left once');
    eq(w.count('round'), 1, 'and the round was played once');
  });

  await scenario(`a resigned match (${who}): the Lives on the mat are not played out and nothing is celebrated`, async () => {
    const prev = playing(20, 'outcomes', { players: { p1: { success_lives: [{}, {}] }, p2: {} } });
    const fin = finishedBoard(22, Object.assign({ players: { p1: { success_lives: [{}, {}, {}] }, p2: {} } }, RESIGNED));
    const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, isSpectator: spectator }, storageOwed: true });
    await w.settle(w.win.applyFinishedState(fin, prev));
    eq(w.count('storage') + w.count('triumph') + w.count('round') + w.count('verdict'), 0, 'nothing of the Live round is played');
    eq((w.shows[0] || {}).at, 0, 'the result opens at once');
  });
}

// --- round 3, C: the ranked follow-up timer must not reach into another match --------------------

const RANKED = { mode: 'ranked' };

await scenario('ranked: the result is not on the finished board yet, so short polls go on for up to 15 seconds', async () => {
  const prev = playing(20, 'outcomes');
  const fin = finishedBoard(22, RANKED);
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20 }, judgePresented: [3], doneTurns: [3] });
  await w.settle(w.win.applyFinishedState(fin, prev));
  eq(w.count('showWin'), 1, 'the result is open');
  eq(w.G._rankedFinishRecovering, true, 'the client is waiting for the ranked result');
  eq(w.count('stopPoll'), 0, 'so polling has not stopped');
  ok(w.calls.includes('resume:800'), 'and the next poll is scheduled');
  eq(w.hasTimer(15000), true, 'with a 15 second limit');
  eq(await w.fireTimer(15000), true, 'the limit passes with no ranked result');
  eq(w.count('stopPoll'), 1, 'polling stops, as before');
  eq(w.G._rankedFinishRecovering, false, 'and the client stops waiting for the ranked result');
});

await scenario('ranked: a rematch vote is being waited for when the 15 seconds pass', async () => {
  const prev = playing(20, 'outcomes');
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20 }, judgePresented: [3], doneTurns: [3] });
  await w.settle(w.win.applyFinishedState(finishedBoard(22, RANKED), prev));
  w.G.rematchWaiting = true;
  await w.fireTimer(15000);
  eq(w.count('stopPoll'), 0, 'the rematch polls are left running');
  eq(w.G._rankedFinishRecovering, false, 'the wait for the ranked result is over');
});

for (const [label, leave] of [
  ['is in another room', (G) => { G.roomId = 'ROOM0002'; }],
  ['left and started a new session', (G) => { G._gameSessionEpoch += 1; }],
  ['is in another room in a new session', (G) => { G.roomId = 'ROOM0002'; G._gameSessionEpoch += 1; }],
]) {
  await scenario(`ranked: by the time the 15 seconds pass the player ${label}`, async () => {
    const prev = playing(20, 'outcomes');
    const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20 }, judgePresented: [3], doneTurns: [3] });
    await w.settle(w.win.applyFinishedState(finishedBoard(22, RANKED), prev));
    eq(w.hasTimer(15000), true, 'the 15 second timer of the old match is armed');
    // "Find another match": the globals are reset in place and the new match is polling. It has
    // just ended as well and is waiting for its own ranked result.
    leave(w.G);
    w.G.polling = true;
    w.G._rankedFinishRecovering = true;
    w.G.gameState = playing(4, null, { room_id: 'ROOM0002', phase: 'main_first' });
    const stopsBefore = w.count('stopPoll');
    await w.fireTimer(15000);
    eq(w.count('stopPoll'), stopsBefore, 'the old timer does not stop the new match\'s polling (it froze until a refresh)');
    eq(w.G.polling, true, 'the new match keeps receiving the opponent\'s moves');
    eq(w.G._rankedFinishRecovering, true, 'and its own wait for a ranked result is untouched');
  });
}

// --- the ranked follow-up poll (real onState) ---------------------------------------------------

await scenario('ranked: the follow-up poll brings the result and the open win screen is repainted once', async () => {
  for (const [label, winner, won] of [['a loss', 'p2', false], ['a win', 'p1', true]]) {
    const shown = finishedBoard(22, { mode: 'ranked', winner });
    const followUp = finishedBoard(23, { mode: 'ranked', winner, ranked: { applied: true } });
    const w = makeApplyWorld({ G: { gameState: shown, lastSeq: 22, _rankedFinishRecovering: true }, winOpen: true });
    w.G._rankedFinishRecoverTimer = w.win.setTimeout(() => { w.calls.push('old-15s-timer'); }, 15000);
    await w.settle(Promise.resolve(w.win.onState(followUp)));
    // The two lines are separate parts of the win screen: which is painted first does not matter.
    eq(w.calls.filter((c) => c.startsWith('pr:') || c.startsWith('season:')).sort(), [`pr:${won}`, 'season:23'],
      `${label}: the PR pack line is painted as ${won ? 'won' : 'lost'} and the rank change is painted, once each, from the new board`);
    eq(w.G._rankedFinishRecovering, false, `${label}: the client stops waiting for the ranked result`);
    eq(w.count('stopPoll'), 1, `${label}: polling stops`);
    eq(w.hasTimer(15000), false, `${label}: the 15 second limit is cancelled`);
    eq(w.G.gameState?.seq, 23, `${label}: the follow-up board is current`);
    eq(w.G.lastSeq, 23, `${label}: and lastSeq follows it`);
    eq(w.count('showWin'), 0, `${label}: the win screen is not opened a second time`);
  }
});

await scenario('ranked: a follow-up poll that still has no result changes nothing on screen', async () => {
  const shown = finishedBoard(22, { mode: 'ranked', winner: 'p2' });
  const w = makeApplyWorld({ G: { gameState: shown, lastSeq: 22, _rankedFinishRecovering: true }, winOpen: true });
  await w.settle(Promise.resolve(w.win.onState(finishedBoard(23, { mode: 'ranked', winner: 'p2' }))));
  eq(w.calls.filter((c) => c.startsWith('pr:') || c.startsWith('season:')), [], 'nothing is painted');
  eq(w.G._rankedFinishRecovering, true, 'the client keeps waiting');
  eq(w.count('stopPoll'), 0, 'and keeps polling');
  eq(w.G.lastSeq, 23, 'lastSeq follows the poll');
  eq(w.count('showWin'), 0, 'the win screen is not opened a second time');
});

await scenario('ranked: the follow-up result is not painted where it does not belong', async () => {
  const followUp = () => finishedBoard(23, { mode: 'ranked', winner: 'p2', ranked: { applied: true } });
  const painted = (w) => w.calls.filter((c) => c.startsWith('pr:') || c.startsWith('season:'));
  // The win screen is not open (the player already left it for the hub).
  let w = makeApplyWorld({
    G: { gameState: finishedBoard(22, { mode: 'ranked', winner: 'p2' }), lastSeq: 22, _rankedFinishRecovering: true },
    winOpen: false,
  });
  await w.settle(Promise.resolve(w.win.onState(followUp())));
  eq(painted(w), [], 'win screen closed: nothing is painted');
  eq([w.G._rankedFinishRecovering, w.count('stopPoll')], [false, 1], 'win screen closed: the wait still ends and polling stops');
  // The win screen was built from a board that already had the result.
  w = makeApplyWorld({
    G: { gameState: finishedBoard(22, { mode: 'ranked', winner: 'p2', ranked: { applied: true } }), lastSeq: 22, _rankedFinishRecovering: true },
    winOpen: true,
  });
  await w.settle(Promise.resolve(w.win.onState(followUp())));
  eq(painted(w), [], 'result already shown: nothing is painted twice');
  // A spectator's result screen has its own lines.
  w = makeApplyWorld({
    G: { gameState: finishedBoard(22, { mode: 'ranked', winner: 'p2' }), lastSeq: 22, _rankedFinishRecovering: true, isSpectator: true },
    winOpen: true,
  });
  await w.settle(Promise.resolve(w.win.onState(followUp())));
  eq(painted(w), [], 'spectator: nothing is painted');
});

// --- the safety nets and the finish flag (real watchdog code, real presentation-guards.js) -------

const BUSY_SHOW = {
  _liveShowRunnerActive: true, _liveRoundPlaybackActive: true, _perfSpectacleActive: true,
  _livePollHold: true, _perfSpectaclePhase: 'outcomes',
};

await scenario('soft abort of a stuck presentation: a finish flag nobody owns is lowered, a running finish keeps its flag', async () => {
  let w = makeApplyWorld({ G: Object.assign({ gameState: playing(20, 'outcomes'), lastSeq: 20, _finishLivePresentationActive: true }, BUSY_SHOW) });
  w.win.forceAbortStuckPostLivePresentation('test');
  eq(w.G._finishLivePresentationActive, false, 'orphan hold: the flag is lowered, so later polls on this board get through');
  eq([w.G._perfSpectacleActive, w.G._liveShowRunnerActive, w.G._livePollHold], [false, false, false], 'and the presentation is cleared');
  w = makeApplyWorld({ G: Object.assign({ gameState: playing(20, 'outcomes'), lastSeq: 20, _finishLivePresentationActive: true, _finishApplyInFlight: 1 }, BUSY_SHOW) });
  w.win.forceAbortStuckPostLivePresentation('test');
  eq(w.G._finishLivePresentationActive, true, 'running finish: the flag stays with the applyFinishedState that is still running');
  eq(w.G._finishApplyInFlight, 1, 'and so does its count');
  // The case the release exists for: the last verdict made the finished board current and then
  // hung. With the flag up the poll gate keeps every poll out of a finished board.
  const fin = finishedBoard(22);
  w = makeApplyWorld({ G: Object.assign({ gameState: fin, lastSeq: 20, _finishLivePresentationActive: true }, BUSY_SHOW) });
  eq(loadRealGate(w.G)(), true, 'finished board on screen, orphan hold: the poll gate keeps polls out while the flag is up');
  w.win.forceAbortStuckPostLivePresentation('test');
  eq(w.G._finishLivePresentationActive, false, 'finished board on screen, orphan hold: the flag is lowered here too');
  eq(loadRealGate(w.G)(), false, 'and polls get through again (rematch, ranked follow-up)');
  w = makeApplyWorld({ G: Object.assign({ gameState: fin, lastSeq: 20, _finishLivePresentationActive: true, _finishApplyInFlight: 1 }, BUSY_SHOW) });
  w.win.forceAbortStuckPostLivePresentation('test');
  eq(w.G._finishLivePresentationActive, true, 'finished board on screen, running finish: the flag stays with it');
});

await scenario('match watchdog: a finished match whose win screen never opens is forced open after 30 seconds', async () => {
  for (const [label, inFlight, flagAfter] of [
    ['the hold has no owner (the runner never came back)', 0, false],
    ['an applyFinishedState is still running', 1, true],
  ]) {
    const fin = finishedBoard(22);
    // Nothing is marked busy, so only the "finished, no win screen" net can act here.
    const w = makeApplyWorld({
      G: {
        gameState: playing(20, 'outcomes'), lastSeq: 20,
        _finishedSeenState: fin, _finishedSeenRoom: ROOM,
        _finishLivePresentationActive: true, _finishApplyInFlight: inFlight,
      },
    });
    w.win.matchWatchdogTick();
    w.tick(29);
    eq(w.count('showWin'), 0, `${label}: nothing is forced before the 30 seconds are over`);
    eq(w.G._finishLivePresentationActive, true, `${label}: and the flag is left alone until then`);
    w.tick(2);
    eq(w.count('showWin'), 1, `${label}: then the win screen is forced open, once`);
    eq((w.shows[0] || {}).seq, 22, `${label}: for the finished board the runner was holding`);
    eq((w.shows[0] || {}).boardIsCurrent, true, `${label}: which is made the current board`);
    eq(w.G.lastSeq, 22, `${label}: with lastSeq on it`);
    eq(w.G._finishLivePresentationActive, flagAfter,
      `${label}: the finish flag is ${flagAfter ? 'kept for that finish' : 'lowered (rematch and ranked follow-up polls must get through)'}`);
    w.tick(5);
    eq(w.count('showWin'), 1, `${label}: and it is not forced a second time`);
  }
  // The same, when the last verdict had already made the finished board the current one.
  for (const [label, inFlight, flagAfter] of [
    ['finished board already on screen, the hold has no owner', 0, false],
    ['finished board already on screen, an applyFinishedState is still running', 1, true],
  ]) {
    const fin = finishedBoard(22);
    const w = makeApplyWorld({
      G: {
        gameState: fin, lastSeq: 20,
        _finishedSeenState: fin, _finishedSeenRoom: ROOM,
        _finishLivePresentationActive: true, _finishApplyInFlight: inFlight,
      },
    });
    w.win.matchWatchdogTick();
    w.tick(29);
    eq(w.count('showWin'), 0, `${label}: nothing is forced before the 30 seconds are over`);
    eq(w.G._finishLivePresentationActive, true, `${label}: and the flag is left alone until then`);
    w.tick(2);
    eq(w.count('showWin'), 1, `${label}: then the win screen is forced open, once`);
    eq((w.shows[0] || {}).boardIsCurrent, true, `${label}: for the board on screen`);
    eq(w.G._finishLivePresentationActive, flagAfter,
      `${label}: the finish flag is ${flagAfter ? 'kept for that finish' : 'lowered (rematch and ranked follow-up polls must get through)'}`);
    eq(loadRealGate(w.G)(), flagAfter, `${label}: so the poll gate ${flagAfter ? 'still keeps polls out' : 'lets polls through again'}`);
  }
});

// --- round 3, B: the runner's hold on a finished board counts as progress ------------------------

await scenario('match watchdog: the runner takes hold of a finished board after a slow last fetch, and the verdict gets its full 12 seconds', async () => {
  const w = makeApplyWorld({ G: Object.assign({ gameState: playing(20, 'outcomes'), lastSeq: 20 }, BUSY_SHOW) });
  w.win.matchWatchdogTick();
  // 13 seconds on the last confirmation and fetch: the show is busy and nothing on the page moves.
  w.tick(13);
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'a show that is still in flight on the server is left alone');
  // The fetch comes back finished. The runner raises its hold exactly the way the real one does:
  // the board is not current yet and lastSeq has not moved.
  const fin = finishedBoard(22);
  w.G._finishLivePresentationActive = true;
  w.G._finishedSeenState = fin;
  w.G._finishedSeenRoom = ROOM;
  w.tick(1);
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'the hold is progress: the watchdog does not cut the verdict off on its next look');
  eq(w.G._finishLivePresentationActive, true, 'the poll gate is still kept out');
  eq([w.G._perfSpectacleActive, w.G._liveShowRunnerActive], [true, true], 'and the show is still up');
  w.tick(10);
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'eleven seconds into the verdict it is still left alone');
  // The stall clock was restarted, not switched off: a verdict that really hangs is still cleared.
  w.tick(2);
  eq(w.count('abort:stuck'), 1, 'after a full 12 seconds with nothing moving, the stuck presentation is cleared');
  eq([w.G._perfSpectacleActive, w.G._liveShowRunnerActive, w.G._livePollHold], [false, false, false], 'with the show taken down');
  eq(w.G._finishLivePresentationActive, false, 'and the hold nobody owns any more is let go');
});

await scenario('match watchdog: a presentation that is busy with nothing moving on a settled board is still cleared after 12 seconds', async () => {
  // Control for the scenario above: the same page with no hold coming in.
  const main = playing(24, null, { phase: 'main_first', turn: 4 });
  const w = makeApplyWorld({ G: Object.assign({ gameState: main, lastSeq: 24 }, BUSY_SHOW) });
  w.win.matchWatchdogTick();
  w.tick(11);
  eq(w.count('abort:stuck'), 0, 'not before 12 seconds');
  w.tick(2);
  eq(w.count('abort:stuck'), 1, 'cleared once the 12 seconds are over');
});

// --- round 3, D: the real "the show was cleared on the next board" branch ------------------------

await scenario('the round is settled while this player waits on the results panel: verdict at once, then the next turn', async () => {
  const prev = playing(20, 'outcomes');
  const next = playing(22, null, { phase: 'main_first', turn: 4 });
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, _perfSpectacleActive: true } });
  await w.settle(w.win.applyStateUpdate(next));
  eq(w.count('verdict'), 1, 'the Win/Loss verdict is played once');
  eq(w.win.verdictRec, { at: 0, panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p1' },
    'at once, on the results panel that is still up');
  eq(w.at(), 0, 'no 15 seconds frozen on the results');
  eq(w.win.stepEntry, { animating: true, panelUp: true },
    'while the end of the round is played the page counts as animating, so polls and incoming boards wait their turn');
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'nothing is cut off');
  eq(w.count('round'), 0, 'and the round is not played a second time');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed');
  ok(w.calls.indexOf('verdict') < w.calls.indexOf('seal:22') && w.calls.indexOf('seal:22') < w.calls.indexOf('exits:22'),
    'then the turn is sealed and the Lives leave the mat');
  ok(w.G.gameState === next, 'and the next board is on screen');
  eq(w.G.lastSeq, 22, 'with lastSeq on it');
  eq(w.G.animating, false, 'nothing is left marked as animating');
});

await scenario('the round is settled while a spectator watches the results panel: the spectator gets the verdict at once as well', async () => {
  // A spectator's boards carry no seat of their own; the verdict is shown for the seat being watched.
  const prev = playing(20, 'outcomes', { my_id: null, view_as: 'p2' });
  const next = playing(22, null, { phase: 'main_first', turn: 4, my_id: null, view_as: 'p2' });
  const w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 20, isSpectator: true, spectatorViewAs: 'p2', playerId: 'p2', _perfSpectacleActive: true },
  });
  await w.settle(w.win.applyStateUpdate(next));
  eq(w.count('verdict'), 1, 'the Win/Loss verdict is played once');
  eq(w.win.verdictRec, { at: 0, panelUp: true, prevSeq: 20, nextSeq: 22, myId: 'p2' },
    'at once, on the results panel that is still up, for the seat the spectator is watching from');
  eq(w.at(), 0, 'no 15 seconds frozen on the results');
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'nothing is cut off');
  eq(w.count('round'), 0, 'and the round is not played a second time');
  eq(w.G._perfSpectacleActive, false, 'the panel is closed');
  ok(w.G.gameState === next, 'and the next board is on screen');
  eq(w.G.lastSeq, 22, 'with lastSeq on it');
  eq(w.G.animating, false, 'nothing is left marked as animating');
});

await scenario('the round is settled and nothing of the show is on screen any more: the end of the round is played at once', async () => {
  // No panel, no runner: only the flag the code applying the board raises itself. That flag
  // must not be taken for a presentation that is still running.
  const prev = playing(20, 'outcomes');
  const next = playing(22, null, { phase: 'main_first', turn: 4 });
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20 } });
  await w.settle(w.win.applyStateUpdate(next));
  eq(w.count('round'), 1, 'the end of the round is played, once');
  eq(w.timeOf('round'), 0, 'at once: no 15 second wait on the flag this code raised itself');
  eq(w.at(), 0, 'and no time is spent anywhere else');
  eq(w.count('abort:stuck') + w.count('abort:soft'), 0, 'nothing is cut off');
  eq(w.win.stepEntry, { animating: true, panelUp: false }, 'the page counts as animating while it plays');
  ok(w.calls.indexOf('round') < w.calls.indexOf('seal:22') && w.calls.indexOf('seal:22') < w.calls.indexOf('exits:22'),
    'then the turn is sealed and the Lives leave the mat');
  ok(w.G.gameState === next, 'and the next board is on screen');
  eq(w.G.animating, false, 'nothing is left marked as animating');
});

await scenario('the same board arrives while another animation is running: that animation is waited for, as before', async () => {
  const prev = playing(20, 'outcomes');
  const next = playing(22, null, { phase: 'main_first', turn: 4 });
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, _perfSpectacleActive: true, animating: true } });
  const p = w.win.applyStateUpdate(next);
  await w.drain();
  eq(w.count('verdict'), 0, 'no verdict is started on top of the running animation');
  await w.settle(p);
  eq(w.count('verdict'), 0, 'not later either');
  eq(w.timeOf('abort:stuck'), 15000, 'the wait runs to its 15 second cap when the animation never ends');
  eq(w.timeOf('round'), 15000, 'and the end of the round is then played by the usual step');
  ok(w.G.gameState === next, 'the next board is on screen afterwards');
  eq(w.G.animating, false, 'and nothing is left marked as animating (polls and the CPU would stay blocked until a watchdog)');
});

await scenario('the show was cleared and nothing is owed: the leftover panel is simply closed', async () => {
  const prev = playing(20, 'outcomes');
  const next = playing(22, null, { phase: 'main_first', turn: 4 });
  const w = makeApplyWorld({ G: { gameState: prev, lastSeq: 20, _perfSpectacleActive: true }, judgePresented: [3], doneTurns: [3] });
  await w.settle(w.win.applyStateUpdate(next));
  eq(w.count('verdict') + w.count('round'), 0, 'nothing is replayed');
  eq(w.count('close'), 1, 'the panel is closed');
  eq(w.at(), 0, 'with no wait');
  ok(w.G.gameState === next, 'and the next board is on screen');
  eq(!!w.G.animating, false, 'nothing is left marked as animating');
});

// --- after the runner: a match that ended inside the show ---------------------------------------

await scenario('the match ends inside the show: applying the board stops right after the runner', async () => {
  const prev = playing(8, 'performance');
  const show = playing(9, 'outcomes');
  // A forfeit can leave a skill pick on the finished board.
  const fin = finishedBoard(12, { pending_prompt: { type: 'pick_judge_success_live', responder: 'p1' } });
  let w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 8, isCPU: true },
    onRunner: async (G) => { G.gameState = fin; G.lastSeq = 12; },
  });
  await w.settle(w.win.applyStateUpdate(show));
  eq(w.count('runner:9'), 1, 'the runner was started for the show board');
  eq(w.calls.filter((c) => c.startsWith('prompt:')), [], 'no pick is opened over the win screen');
  eq(w.calls.filter((c) => c.startsWith('cpu:')), [], 'and no CPU move is scheduled for a finished match');
  // The other side: the show goes on and stops at a pick for this player.
  const pick = playing(10, 'performance', { pending_prompt: { type: 'pick_judge_success_live', responder: 'p1' } });
  w = makeApplyWorld({
    G: { gameState: prev, lastSeq: 8, isCPU: true },
    onRunner: async (G) => { G.gameState = pick; G.lastSeq = 10; },
  });
  await w.settle(w.win.applyStateUpdate(show));
  eq(w.calls.filter((c) => c.startsWith('prompt:')), ['prompt:10'], 'a match that goes on: the pick is opened');
  eq(w.calls.filter((c) => c.startsWith('cpu:')), ['cpu:10'], 'a match that goes on: the CPU is asked to move');
});

// --- the poll gate (real pollPresentationBlocked, real presentation-guards.js) ------------------

function makeGateWorld(Ginit) {
  const calls = [];
  // Boards the gate painted itself, kept apart from what it closed or released (`calls`).
  const painted = [];
  const G = Object.assign({ roomId: ROOM, playerId: 'p1', polling: true }, Ginit);
  // Virtual time and the page's card flights, for the scenarios that follow the gate over time.
  const clock = { t: T0 };
  const page = { flights: 0 };
  const gate = loadRealGate(G, {
    teardown: (what) => { calls.push(what); },
    runnerRestart: (board) => { calls.push(`runner:${board?.seq}`); },
    now: () => clock.t,
    flights: () => page.flights,
    render: (board) => { painted.push(`render:${board?.seq}`); },
  });
  return {
    G, calls, gate, clock, page,
    pass: (ms) => { clock.t += ms; },
    /**
     * The "stuck Main" clean-up ran: it is the one place where the gate paints the board itself
     * (it also drops the animating mark and releases polls, which the scenarios check as well).
     */
    healed: () => painted.length > 0,
    renders: () => painted.slice(),
  };
}

await scenario('poll gate: a runner that is gone is restarted on a show board, but never while a finished match is being presented', async () => {
  // The board on screen is still the last show board (the finished one is not current yet) and
  // the results panel is up.
  const showBoard = playing(9, 'outcomes', { phase: 'live_judge' });
  let w = makeGateWorld({ gameState: showBoard, _perfSpectacleActive: true });
  w.gate();
  eq(w.calls.filter((c) => c.startsWith('runner:')), ['runner:9'], 'no finish: the gate restarts the runner (a dead runner froze Win/Loss)');
  w = makeGateWorld({ gameState: showBoard, _perfSpectacleActive: true, _finishLivePresentationActive: true });
  const blocked = w.gate();
  eq(w.calls.filter((c) => c.startsWith('runner:')), [], 'finish flag up: no runner is started under the final presentation');
  eq(w.calls, [], 'and the show is not torn down');
  eq(w.G._perfSpectacleActive, true, 'the panel stays');
  eq(blocked, false, 'polls on the show board are still let through, as before');
});

await scenario('poll gate: a finished board is current', async () => {
  const fin = finishedBoard(12);
  let w = makeGateWorld({ gameState: fin, _perfSpectacleActive: true, animating: true, _liveShowRunnerActive: true, _finishLivePresentationActive: true });
  eq(w.gate(), true, 'finish flag up: polls are kept out');
  eq([w.G._perfSpectacleActive, w.G.animating, w.G._liveShowRunnerActive], [true, true, true], 'and the final presentation is left alone');
  eq(w.calls, [], 'nothing of it is closed or released');
  w = makeGateWorld({ gameState: fin, _perfSpectacleActive: true, animating: true, _liveShowRunnerActive: true });
  eq(w.gate(), false, 'no finish flag: polls get through');
  eq([w.G._perfSpectacleActive, w.G.animating, w.G._liveShowRunnerActive], [false, false, false], 'and leftover chrome is cleared so the win screen can open');
});

// --- the poll gate's "stuck Main" heal and a verdict played over a board that is back in Main ----
//
// The gate repaints the board and drops every "animating" mark when a Main-phase board has been
// busy with no card in flight for 1.8 s (0.7 s once cards are hidden for a flight). It never does
// so under the show panel. But when the round is settled while this client waits on the results
// panel, the Win/Loss verdict plays for about three seconds with the NEXT turn's board already
// current, and that time used to count: the moment the panel closed, before the first Live had
// taken off, a poll tick painted the next turn early.

const MAIN_BOARD = () => playing(22, null, { phase: 'main_first', turn: 4 });

for (const [label, hiddenForFlight, startedBefore] of [
  ['nothing hidden for a flight yet', false, false],
  ['the first Live already hidden for its flight', true, false],
  ['an animation was already running on that board before the panel came up', false, true],
]) {
  await scenario(`poll gate: the verdict plays over the next turn's board, then the panel closes and no card is in flight yet (${label})`, async () => {
    const w = makeGateWorld({ gameState: MAIN_BOARD(), lastSeq: 22, animating: true, _perfSpectacleActive: !startedBefore });
    if (startedBefore) {
      // 400 ms of an ordinary animation on the Main board, then the show panel comes up over it.
      w.gate(); w.pass(400); w.gate();
      w.G._perfSpectacleActive = true;
    }
    // The verdict: 3.2 seconds on the panel, the poll loop asking every 400 ms.
    const blockedUnderPanel = [];
    for (let i = 0; i < 8; i++) { blockedUnderPanel.push(w.gate()); w.pass(400); }
    eq(blockedUnderPanel.every((b) => b === true), true, 'polls are kept out for the whole verdict');
    eq(w.healed(), false, 'nothing is cleared under the panel');
    eq(w.G._perfSpectacleActive, true, 'and the panel stays up');
    // The verdict ends: the panel closes and the Lives are about to leave the mat. The page is
    // still marked as animating and the first card has not taken off yet.
    w.G._perfSpectacleActive = false;
    if (hiddenForFlight) w.G._animHideIids = new Set(['live-1']);
    w.pass(5);
    const blocked = w.gate();
    eq(w.healed(), false, 'the gate does not run its "stuck Main" clean-up on the first tick after the panel closes');
    eq(w.G.animating, true, 'the page stays marked as animating');
    eq(w.renders(), [], 'and the gate does not paint the next turn\'s board over the Lives that are about to fly');
    eq(blocked, true, 'polls are still kept out');
    if (hiddenForFlight) eq(w.G._animHideIids instanceof Set && w.G._animHideIids.size, 1, 'the card hidden for its flight stays hidden');
    ok(!w.calls.includes('release') && !w.calls.includes('close') && !w.calls.includes('force-abort'), 'nothing else is released or torn down');
    // The first Live takes off: with a card in flight the gate leaves the page alone, however long it flies.
    w.page.flights = 1;
    for (let i = 0; i < 6; i++) { w.pass(400); w.gate(); }
    eq(w.healed(), false, 'while a card is in flight nothing is cleared');
    eq(w.G.animating, true, 'and the page stays marked as animating');
  });

  await scenario(`poll gate: the same, but no card ever takes off (${label}): the clean-up still comes, after its usual wait counted from the panel closing`, async () => {
    const waitMs = hiddenForFlight ? 700 : 1800;
    const w = makeGateWorld({ gameState: MAIN_BOARD(), lastSeq: 22, animating: true, _perfSpectacleActive: !startedBefore });
    if (startedBefore) {
      w.gate(); w.pass(400); w.gate();
      w.G._perfSpectacleActive = true;
    }
    for (let i = 0; i < 8; i++) { w.gate(); w.pass(400); }
    w.G._perfSpectacleActive = false;
    if (hiddenForFlight) w.G._animHideIids = new Set(['live-1']);
    w.pass(5);
    w.gate();
    w.pass(waitMs - 100);
    w.gate();
    eq(w.healed(), false, `not yet ${waitMs - 100} ms after the panel closed`);
    eq(w.G.animating, true, 'the page is still marked as animating');
    w.pass(100);
    const blocked = w.gate();
    eq(w.healed(), true, `${waitMs} ms after the panel closed with nothing in flight, the stuck page is cleared`);
    eq(w.G.animating, false, 'the animating mark is dropped');
    eq(w.renders(), ['render:22'], 'the board is painted, once');
    ok(w.calls.includes('release'), 'polls are released');
    eq(blocked, false, 'and the next poll gets through');
  });
}

await scenario('poll gate: a Main board that is stuck with nothing in flight and no show panel is cleared after 1.8 seconds, as before', async () => {
  const w = makeGateWorld({ gameState: MAIN_BOARD(), lastSeq: 22, animating: true });
  const blockedBefore = [];
  for (let i = 0; i < 4; i++) { blockedBefore.push(w.gate()); w.pass(400); } // looks at 0, 400, 800, 1200 ms
  w.pass(100);
  blockedBefore.push(w.gate()); // 1700 ms
  eq(w.healed(), false, 'not before 1.8 seconds: an ordinary gap between two animations is left alone');
  eq(blockedBefore.every((b) => b === true), true, 'polls are kept out meanwhile');
  eq(w.G.animating, true, 'and the page stays marked as animating');
  w.pass(100);
  const blocked = w.gate(); // 1800 ms
  eq(w.healed(), true, 'at 1.8 seconds the stuck page is cleared');
  eq(w.G.animating, false, 'the animating mark is dropped');
  eq(w.renders(), ['render:22'], 'the board is painted, once');
  ok(w.calls.includes('release'), 'polls are released');
  eq(blocked, false, 'and the next poll gets through');
});

await scenario('poll gate: a Main board with a card in flight is never cleared, however long the flight takes', async () => {
  const w = makeGateWorld({ gameState: MAIN_BOARD(), lastSeq: 22, animating: true });
  w.page.flights = 1;
  for (let i = 0; i < 12; i++) { w.gate(); w.pass(400); }
  eq(w.healed(), false, 'nothing is cleared while the card flies');
  eq(w.G.animating, true, 'the page stays marked as animating');
  eq(w.renders(), [], 'and the board is not painted over the flight');
});

// --- source pins: structure that cannot be seen by running the code -----------------------------

/**
 * Source with every comment blanked: whole-line and trailing // comments and block comments.
 * Strings, template literals and regex literals are left as they are. A word or a brace in a
 * comment can then neither satisfy nor break a pin, and line breaks stay where they were.
 */
function codeOnly(src) {
  let out = '';
  let lastCode = ''; // last non-blank character of code so far: tells a regex literal from a division
  const n = src.length;
  let i = 0;
  while (i < n) {
    const c = src[i];
    const d = src[i + 1];
    if (c === '/' && d === '/') {
      while (i < n && src[i] !== '\n') i++;
      continue;
    }
    if (c === '/' && d === '*') {
      const close = src.indexOf('*/', i + 2);
      const end = close < 0 ? n : close + 2;
      out += src.slice(i, end).replace(/[^\n]/g, '');
      i = end;
      continue;
    }
    if (c === '"' || c === "'" || c === '`') {
      let j = i + 1;
      while (j < n && src[j] !== c) j += src[j] === '\\' ? 2 : 1;
      out += src.slice(i, j + 1);
      i = j + 1;
      lastCode = c;
      continue;
    }
    if (c === '/' && (lastCode === '' || '(,=:[!&|?{};'.includes(lastCode))) {
      // A regex literal: up to the closing slash on the same line, classes and escapes skipped.
      let j = i + 1;
      let inClass = false;
      while (j < n && src[j] !== '\n' && (inClass || src[j] !== '/')) {
        if (src[j] === '\\') j++;
        else if (src[j] === '[') inClass = true;
        else if (src[j] === ']') inClass = false;
        j++;
      }
      if (src[j] === '/') {
        out += src.slice(i, j + 1);
        i = j + 1;
        lastCode = '/';
        continue;
      }
    }
    out += c;
    if (!/\s/.test(c)) lastCode = c;
    i++;
  }
  return out;
}

/** Position of the last match of `re` (a global regex) that starts before `pos`, or -1. */
function lastMatchBefore(re, text, pos) {
  let found = -1;
  for (const m of text.matchAll(re)) {
    if (m.index >= pos) break;
    found = m.index;
  }
  return found;
}

// The comment stripper itself, on the shapes that used to trip the pins.
current = 'pins read code, not comments';
{
  const before = failed;
  eq(codeOnly('a(); // applyFinishedState( in a trailing comment\nb();'), 'a(); \nb();', 'a trailing comment is dropped');
  eq(codeOnly('  // a whole line { with a brace\nb();'), '  \nb();', 'a whole-line comment is dropped');
  eq(codeOnly('try {\n  /* clean-up {see\n the notes} */\n  x();\n}'), 'try {\n  \n\n  x();\n}', 'a block comment is dropped, its line breaks kept');
  eq(codeOnly("const u = 'http://x/*y*/'; // tail"), "const u = 'http://x/*y*/'; ", 'comment marks inside a string are text');
  eq(codeOnly('if (/no \\/\\/ show [/]x/i.test(m)) y(); // z'), 'if (/no \\/\\/ show [/]x/i.test(m)) y(); ', 'and so are slashes inside a regex');
  eq(codeOnly('const r = a / b; // half\nconst s = c / d;'), 'const r = a / b; \nconst s = c / d;', 'a division is not taken for a regex');
  eq(codeOnly('const t = `a // ${b} /* c */`;'), 'const t = `a // ${b} /* c */`;', 'a template literal is text too');
  if (failed === before) console.log('ok pins read code, not comments');
}

current = 'applyFinishedState source';
{
  const before = failed;
  const a = applySrc.indexOf('global.applyFinishedState = async function applyFinishedState(s, prev) {');
  // Up to the function that follows it in the file (its doc comment goes with the other comments).
  const z = applySrc.indexOf('async function applyStateUpdateInner(s) {', a);
  ok(a > 0 && z > a, 'applyFinishedState found');
  const body = codeOnly(applySrc.slice(a, z));
  // "Stop here unless ...": written on one line or with braces.
  const showRe = /if \(!showWinIfCurrent\(\)\)\s*\{?\s*return;/g;
  const checkRe = /if \(!finishStillCurrent\(\)\)\s*\{?\s*return;/g;
  // The order below cannot be told apart by running it: the triumph branch stores the board too.
  let from = 0;
  let places = 0;
  for (;;) {
    showRe.lastIndex = from;
    const hit = showRe.exec(body);
    const show = hit ? hit.index : -1;
    if (show < 0) break;
    places++;
    const made = body.lastIndexOf('makeFinishedBoardCurrent();', show);
    const check = lastMatchBefore(checkRe, body, show);
    ok(made > from, `result ${places}: the finished board is made current before the result opens`);
    ok(check > from && check < made, `result ${places}: and only after the last "is this still the same match" check`);
    ok(check > from && !/\bawait\b/.test(body.slice(check, show)), `result ${places}: with nothing awaited between that check and the result`);
    from = show + 1;
  }
  ok(places >= 2, 'both branches (spectator and player) open the result this way');
  eq(places, (body.match(/showWinIfCurrent\(\)/g) || []).length, 'and the result is opened nowhere else in the finish path');
  if (failed === before) console.log('ok applyFinishedState source');
}

// The runner itself: one hand-over, and no finished board stored along the way.
current = 'runner source';
{
  const before = failed;
  const code = codeOnly(runnerSrc);
  eq((code.match(/applyFinishedState\(/g) || []).length, 1, 'the runner calls applyFinishedState in exactly one place');
  // The clean-up block of the runner starts by reading whether a finish is already running.
  const cleanup = code.indexOf('const finishApplyRunning = (G._finishApplyInFlight || 0) > 0;');
  ok(cleanup > 0, 'it reads "a finish is already running" from the count, not from the flag it raises itself');
  eq(code.indexOf('const finishApplyRunning =', cleanup + 1), -1, 'in one place');
  const fin = code.lastIndexOf('} finally {', cleanup);
  ok(fin > 0 && !/[{}]/.test(code.slice(fin + '} finally {'.length, cleanup)),
    'and it does so directly inside its finally block, which is where the runner cleans up');
  const call = code.indexOf('await applyFinishedState(');
  ok(cleanup > 0 && call > cleanup, 'the hand-over is in that finally block');
  ok(!/G\.gameState\?\.status !== 'finished'/.test(code), 'the hand-over does not depend on what is current in G.gameState');
  const flagsDown = code.indexOf('G._liveRoundPlaybackActive = false;', cleanup);
  ok(flagsDown > cleanup && flagsDown < call, 'its own flags are cleared before the hand-over');
  const decided = code.indexOf('const finishOwed =', cleanup);
  ok(decided > cleanup && decided < call && !/\bawait\b/.test(code.slice(decided, call)),
    'and nothing is awaited between deciding to hand over and the call');
  if (failed === before) console.log('ok runner source');
}

if (failed) {
  console.error(`\n${failed} check(s) failed, ${passed} passed`);
  process.exit(1);
}
console.log(`all passed (${passed} checks)`);
