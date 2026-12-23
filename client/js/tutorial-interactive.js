/**
 * Interactive beginner tutorial — live CPU match with guided goals.
 * Loaded before inline game script; hooks via window.TutorialInteractive.
 */
(function (global) {
  'use strict';

  const G = () => global.G;

  function steps() {
    return G()?.tutorialData?.steps || [];
  }

  function step() {
    return steps()[G()?.tutorialStep ?? 0];
  }

  function isLive() {
    return !!(G()?.isTutorial && G()?.tutorialLive);
  }

  function cfg() {
    return G()?.tutorialData?.config || {};
  }

  function findHandCardNo(s, myId, cardNo) {
    return (s?.players?.[myId]?.hand || []).find(c => c.card_no === cardNo);
  }

  function findStageCardNo(s, myId, slot, cardNo) {
    const m = s?.players?.[myId]?.stage?.[slot];
    return m && m.card_no === cardNo ? m : null;
  }

  function liveZoneHasCardNo(s, myId, cardNo) {
    return (s?.players?.[myId]?.live_zone || []).some(c => c.card_no === cardNo);
  }

  function bothCoinReady(s) {
    const flip = s?.coin_flip;
    return !!(flip?.ready?.p1 && flip?.ready?.p2);
  }

  /** Guided lesson in progress (prepared board from tutorial_lessons.json), or null. */
  function lesson() {
    return G()?.tutorialLesson || null;
  }

  function stageCards(pl) {
    return ['left', 'center', 'right'].map(k => pl?.stage?.[k]).filter(Boolean);
  }

  function activeEnergy(pl) {
    return (pl?.energy_zone || []).filter(e => e && e.active !== false).length;
  }

  function isLiveCard(c) {
    return !!c && (c.card_type_en === 'Live' || c.card_type === 'ライブ');
  }

  function myMainPhase(s, myId) {
    return (s.phase === 'main_first' || s.phase === 'main_second') && s.active_player === myId;
  }

  function roundFinished(s) {
    // A Live that wins the match ends it: the round is over then, whatever the phase says.
    const atJudge = s.status === 'finished'
      || s.phase === 'live_judge' || s.phase === 'main_first' || s.phase === 'main_second';
    if (!atJudge) {
      if (G()) G()._tutJudgeWaitSince = 0;
      return false;
    }
    if (G()?.tutorialLive) {
      // Wait out the Performance show — server may already be on live_judge
      // while the client spectacle is still playing.
      // While the show runs the board is a playback copy that lags the server (older seq,
      // results not in yet). Judging that copy failed lessons the player had passed, so wait
      // for the real board. A full show with skills and both players' Yells runs well past
      // ten seconds; the cap is only a guard against a presentation that never lets go.
      const busy = !!(G()._perfSpectacleActive || G()._liveRoundPlaybackActive
          || G()._liveSpectacleGateRunning || G()._livePollHold)
          || (s.seq ?? 0) < (G().lastSeq ?? 0);
      if (busy) {
        const now = Date.now();
        if (!G()._tutJudgeWaitSince) G()._tutJudgeWaitSince = now;
        if (now - G()._tutJudgeWaitSince < 90000) return false;
      } else {
        G()._tutJudgeWaitSince = 0;
      }
    }
    return true;
  }

  /**
   * A skill's prompt reaches the client a moment after the play that caused it. "No prompt
   * open" only counts once every action the player sent has been answered and applied, so a
   * step never moves on while a choice is still on its way.
   */
  let actsInFlight = 0;
  let actsSettledAt = 0;
  function trackActions() {
    const orig = global.sendAct;
    if (typeof orig !== 'function' || orig.__tutTracked) return;
    const wrapped = async function () {
      actsInFlight++;
      try { return await orig.apply(this, arguments); }
      finally { actsInFlight = Math.max(0, actsInFlight - 1); actsSettledAt = Date.now(); }
    };
    wrapped.__tutTracked = true;
    global.sendAct = wrapped;
  }
  function actionsSettled() {
    if (actsInFlight > 0) return false;
    return Date.now() - actsSettledAt >= 900;
  }

  /**
   * Lesson conditions — used for step goals, fail checks and pass checks.
   * Returns null when the type is not a lesson condition (legacy goal types).
   */
  function lessonPred(p, s, myId) {
    const me = s.players?.[myId];
    const opp = s.players?.[myId === 'p1' ? 'p2' : 'p1'];
    const base = lesson()?.base || {};
    switch (p.type) {
      case 'all':
        return (p.of || []).every(q => condMet(q, s, myId));
      case 'any':
        return (p.of || []).some(q => condMet(q, s, myId));
      case 'not':
        return !condMet(p.of, s, myId);
      case 'on_stage':
        return p.slot
          ? me?.stage?.[p.slot]?.card_no === p.card_no
          : stageCards(me).some(c => c.card_no === p.card_no);
      case 'in_hand':
        return (me?.hand || []).some(c => c.card_no === p.card_no);
      case 'no_prompt':
        return !s.pending_prompt && actionsSettled();
      case 'main_over':
        return !myMainPhase(s, myId);
      case 'energy_active_below':
        return activeEnergy(me) < (p.n || 0);
      case 'live_zone_has':
        return (me?.live_zone || []).some(c => c && c.card_no === p.card_no);
      case 'live_zone_lives': {
        const n = (me?.live_zone || []).filter(isLiveCard).length;
        return n >= (p.min ?? 0) && n <= (p.max ?? 99);
      }
      case 'live_locked':
        return !!s.live_ready?.[myId] || (s.phase !== 'live_set' && !myMainPhase(s, myId)
          && s.phase !== 'main_first' && s.phase !== 'main_second');
      case 'success_gained':
        return ((me?.success_lives || []).length - (base.mySuccess || 0)) >= (p.n ?? 1);
      case 'opp_success_gained':
        return ((opp?.success_lives || []).length - (base.oppSuccess || 0)) >= (p.n ?? 1);
      case 'live_set_was': {
        // Exactly these Live cards were set for the last Performance (order does not matter).
        const want = (p.cards || []).slice().sort().join('|');
        return (lesson()?.liveSet || []).join('|') === want;
      }
      case 'opp_member_waiting':
        return stageCards(opp).some(c => !!c.in_wait);
      case 'mulligan_done':
        return !!me?.ready_mulligan;
      case 'mulligan_kept': {
        const ids = base.handIds || {};
        const hand = new Set((me?.hand || []).map(c => c.instance_id));
        return (p.cards || []).every(no => (ids[no] || []).some(id => hand.has(id)));
      }
      case 'mulligan_redrawn': {
        // Opening-hand cards that are no longer in hand were sent back.
        const hand = new Set((me?.hand || []).map(c => c.instance_id));
        let gone = 0;
        Object.values(base.handIds || {}).forEach(list => list.forEach((id) => { if (!hand.has(id)) gone++; }));
        return gone >= (p.min ?? 0) && gone <= (p.max ?? 99);
      }
      case 'round_done':
        return roundFinished(s);
      case 'ui':
        return !!lesson()?.ui?.[p.flag];
      default:
        return null;
    }
  }

  function condMet(p, s, myId) {
    if (!p || !s) return false;
    const r = lessonPred(p, s, myId);
    return r === null ? goalMet(p, s, myId, s) : r;
  }

  function goalMet(goal, s, myId, prev) {
    if (!goal || !s) return false;
    const me = s.players?.[myId];
    const viaLesson = lessonPred(goal, s, myId);
    if (viaLesson !== null) return viaLesson;
    switch (goal.type) {
      case 'ack_coin_flip':
        if (G()?.tutorialLive) {
          // Live tutorial keeps one bubble through flip + choose; do not advance
          // on ack alone (goal is choose_first_player on the same step).
          return false;
        }
        return !!(s.coin_flip?.ready?.[myId]) || s.phase !== 'coin_flip';
      case 'choose_first_player':
        if (G()?.tutorialLive) return !!G()?._tutChooseFirstDone;
        return s.phase === 'setup' && s.first_player != null;
      case 'mulligan':
        if (G()?.tutorialLive) return !!G()?._tutMulliganDone;
        return !!me?.ready_mulligan;
      case 'play_member': {
        const slot = goal.slot || 'center';
        const onStage = findStageCardNo(s, myId, slot, goal.card_no);
        return !!onStage;
      }
      case 'end_main':
        return s.phase === 'live_set' || s.phase === 'performance' || s.phase === 'live_judge'
          || (s.phase === 'main_second' && myId === 'p1');
      case 'set_live':
        return liveZoneHasCardNo(s, myId, goal.card_no);
      case 'end_live_set':
        return !!s.live_ready?.[myId] || s.phase === 'performance' || s.phase === 'live_judge';
      case 'live_judge_reached':
        return roundFinished(s);
      default:
        return false;
    }
  }

  /** Lesson steps list what the player may do as groups (`"allow": ["play", "end_main"]`). */
  const LESSON_ALLOW = {
    play: ['hand', 'play_member'],
    ability: ['activate_ability'],
    end_main: ['end_main'],
    live: ['hand', 'set_live_cards', 'confirm_live_set', 'end_live_set'],
    mulligan: ['mulligan'],
  };

  function allows(action) {
    if (!isLive()) return false;
    const st = step();
    if (!st) return false;
    if (action === 'resolve_prompt' || action === 'anti_softlock_skip') return true;
    if (lesson()) {
      // Skill prompts and Performance acknowledgements always go through.
      if (action === 'live_start_choice' || action === 'confirm_live' || action === 'live_show_ack') return true;
      if (lesson().failed) return false;
      // Set Live Cards sends two actions (place, then lock in). The step can advance on the
      // optimistic lock between them, so the lock-in must still go through or the round hangs.
      if (action === 'end_live_set' && G()._liveSetLockPid && G()._liveSetLockPid === (G().playerId || 'p1')) return true;
    }
    if (st.kind === 'info' || st.kind === 'watch' || st.kind === 'check') return false;
    if (Array.isArray(st.allow)) {
      return st.allow.some(group => (LESSON_ALLOW[group] || []).includes(action));
    }
    const g = st.goal;
    if (!g) return true;
    switch (action) {
      case 'hand':
      case 'play_member':
        return g.type === 'play_member' || g.type === 'set_live' || g.type === 'end_live_set';
      case 'end_main':
        return g.type === 'end_main';
      case 'end_live_set':
      case 'set_live_cards':
      case 'confirm_live_set':
        return g.type === 'set_live' || g.type === 'end_live_set';
      case 'mulligan':
        return g.type === 'mulligan';
      case 'ack_coin_flip':
        // Same coin step covers flip ack + first-player choice.
        return g.type === 'ack_coin_flip' || g.type === 'choose_first_player';
      case 'choose_first_player':
        return g.type === 'choose_first_player' || g.type === 'ack_coin_flip';
      case 'resolve_prompt':
      case 'anti_softlock_skip':
        // Watch/info steps still hide Next; prompts (failed-Yell retry, etc.) must resolve.
        return true;
      default:
        return false;
    }
  }

  function tutBlocks(action) {
    if (!G()?.isTutorial) return false;
    if (!G().tutorialLive) return true;
    return !allows(action);
  }

  function handCardAllowed(card) {
    if (!isLive()) return true;
    const st = step();
    const g = st?.goal;
    if (Array.isArray(st?.hand_cards)) return st.hand_cards.includes(card?.card_no);
    if (Array.isArray(st?.allow)) return true;
    if (!g) return st?.kind !== 'info';
    if (g.type === 'play_member' && g.card_no) {
      return card?.card_no === g.card_no;
    }
    if ((g.type === 'set_live' || g.type === 'end_live_set') && st.select_hand) {
      return card?.card_no === st.select_hand;
    }
    return true;
  }

  /**
   * Hand cards a later step tells the player to use. A skill that asks for a discard must not
   * take them, or that later step could never be completed. Returns null when holding them
   * back would leave too few cards to choose from.
   */
  function keptPickIds(pool, minPick) {
    if (!isLive() || !lesson() || !Array.isArray(pool)) return null;
    const list = steps();
    const needed = new Set();
    for (let i = G().tutorialStep ?? 0; i < list.length; i++) {
      const st = list[i];
      if (st?.goal?.type === 'play_member' && st.goal.card_no) needed.add(st.goal.card_no);
      if (st?.select_hand) needed.add(st.select_hand);
    }
    if (!needed.size) return null;
    const myId = G().playerId || 'p1';
    const inHand = new Set((G().gameState?.players?.[myId]?.hand || []).map(c => c.instance_id));
    const kept = new Set();
    const seen = new Set();
    pool.forEach((c) => {
      // One copy per needed card is enough; spare copies stay free to discard.
      if (!c || !inHand.has(c.instance_id) || !needed.has(c.card_no) || seen.has(c.card_no)) return;
      seen.add(c.card_no);
      kept.add(c.instance_id);
    });
    if (!kept.size || pool.length - kept.size < Math.max(1, minPick || 1)) return null;
    return kept;
  }

  /** When the guide rails a specific stage slot, only that slot is a valid drop/tap target. */
  function playSlotAllowed(slot) {
    if (!isLive()) return true;
    const g = step()?.goal;
    if (g?.type === 'play_member' && g.slot) return slot === g.slot;
    return true;
  }

  /**
   * Steps that teach a phase before it plays out (Live set → Performance rules) mark
   * themselves `hold_cpu` so the opponent waits until the player has read them.
   */
  function applyStepCpuHold() {
    if (!isLive() || G()._tutCpuScriptRunning) return;
    const st = step();
    if (lesson()) {
      // Lessons script the opponent: it only moves on its own while a Performance plays out.
      G().tutorialHoldCpu = lesson().failed || lesson().done
        ? true
        : (st?.hold_cpu != null ? !!st.hold_cpu : (st?.kind !== 'watch' || lessonRoundOver()));
      return;
    }
    G().tutorialHoldCpu = !!st?.hold_cpu;
  }

  /** The Performance a watch step is showing has resolved and the next turn has begun. */
  function lessonRoundOver() {
    const ph = G()?.gameState?.phase;
    return ph === 'main_first' || ph === 'main_second';
  }

  let lessonWatchdog = null;
  function stopLessonWatchdog() {
    if (lessonWatchdog) clearInterval(lessonWatchdog);
    lessonWatchdog = null;
  }
  /**
   * Goals are normally checked when a state arrives. A goal that only becomes true once an
   * animation ends (a Performance finishing, a pile viewer closing) has no state to ride on,
   * so lessons re-check on a slow tick and can never wait forever.
   */
  function startLessonWatchdog() {
    stopLessonWatchdog();
    trackActions();
    lessonWatchdog = setInterval(() => {
      if (!isLive()) { stopLessonWatchdog(); return; }
      reviveStalledCpuLive();
      const st = step();
      if (!lesson()) {
        // How to Play: only the "watch the Performance" step waits on an animation.
        if (st?.kind === 'watch') checkGoalNow();
        return;
      }
      if (!st || st.kind === 'info' || st.kind === 'check') return;
      if (lesson().failed || lesson().done) return;
      applyStepCpuHold();
      checkGoalNow();
    }, 1000);
  }

  function syncStepUi() {
    applyStepCpuHold();
    const st = step();
    const nextBtn = global.el?.('btn-tut-next');
    const backBtn = global.el?.('btn-tut-back');
    if (!nextBtn) return;
    const isInfo = !st || st.kind === 'info';
    const isWatch = st?.kind === 'watch' || st?.kind === 'check';
    if (global.TutorialLessons?.syncChrome) global.TutorialLessons.syncChrome();
    nextBtn.hidden = !isInfo;
    nextBtn.disabled = !!G()?.tutorialAdvancing;
    if (backBtn) {
      const idx = G()?.tutorialStep ?? 0;
      const prevKind = steps()[idx - 1]?.kind;
      backBtn.disabled = idx <= 0 || !!G()?.tutorialAdvancing || (!!lesson() && prevKind !== 'info');
    }
    const liveAction = isLive() && !isInfo && !isWatch;
    document.body.classList.toggle('tutorial-live-action', liveAction);
    // Belt-and-suspenders: never let the dialogue layer eat hand/stage hits.
    const ovl = global.el?.('overlay-tutorial');
    if (ovl) {
      if (liveAction) {
        ovl.style.pointerEvents = 'none';
        ovl.querySelectorAll('.tut-exit, .tut-nav, .tut-nav *').forEach((n) => {
          n.style.pointerEvents = 'auto';
        });
      } else {
        ovl.style.pointerEvents = '';
        ovl.querySelectorAll('.tut-exit, .tut-nav, .tut-nav *').forEach((n) => {
          n.style.pointerEvents = '';
        });
      }
    }
    const phaseBtn = global.el?.('btn-phase-primary');
    if (phaseBtn) {
      const g = st?.goal?.type;
      const lock = Array.isArray(st?.allow)
        ? isLive() && !(allows('end_main') || allows('end_live_set'))
        : isLive() && !isInfo && g !== 'end_main' && g !== 'end_live_set';
      phaseBtn.classList.toggle('tut-locked', lock);
    }
    if (liveAction && typeof global.reapplyTutorialHandGuide === 'function') {
      global.reapplyTutorialHandGuide();
      requestAnimationFrame(() => global.reapplyTutorialHandGuide());
    }
  }

  function renderCurrentStep(opts = {}) {
    const st = step();
    if (!st || typeof global.renderTutorialStep !== 'function') return;
    if (!isLive() && !G()?.isTutorial) return;
    // While board presentation is playing, refresh dialogue immediately but defer
    // spotlight/board chrome until animations finish (onStateApplied).
    const textOnly = opts.textOnly != null ? !!opts.textOnly : !!G()?.animating;
    if (textOnly) G()._tutNeedsStepChrome = true;
    global.renderTutorialStep(G().tutorialStep, { textOnly });
    syncStepUi();
  }

  async function sleep(ms) {
    return new Promise(r => setTimeout(r, ms));
  }

  async function tutorialCpuAct(type, data) {
    const r = await fetch(`${global.API}?action=action`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        room_id: G().roomId,
        token: G().cpuToken,
        type,
        data,
      }),
    });
    const d = await r.json();
    if (d.error) throw new Error(d.error);
    if (typeof global.pullLatestState === 'function') await global.pullLatestState();
  }

  function resolveCardId(s, pid, cardNo) {
    const hand = s?.players?.[pid]?.hand || [];
    const c = hand.find(x => x.card_no === cardNo);
    return c?.instance_id || null;
  }

  /**
   * Guided Live-set steps name the card to set (`select_hand`). If the player locks in with
   * nothing raised, that card is set for them: locking in zero cards would skip the whole
   * Performance the next steps explain.
   */
  function liveSetFallback(s, pid) {
    if (!isLive()) return null;
    const no = step()?.select_hand;
    if (!no || s?.phase !== 'live_set') return null;
    return resolveCardId(s, pid, no);
  }

  /**
   * The player's lock-in shows on the board before the server has answered it. A scripted
   * opponent Live sent in that gap was refused as "not your turn", and the opponent then
   * locked in with nothing. Wait until the server has really passed the Live Phase over.
   */
  async function waitCpuLiveTurn(cpuId) {
    const t0 = Date.now();
    while (isLive() && Date.now() - t0 < 20000) {
      const s = G().gameState;
      // No board yet (the lesson has only just started): keep waiting for it.
      if (s && s.phase !== 'live_set') return;
      if (s && s.active_player === cpuId && !G()._liveSetLockPid) return;
      await sleep(300);
      if (Date.now() - t0 > 2500 && typeof global.pullLatestState === 'function') {
        try { await global.pullLatestState(); } catch (_) {}
      }
    }
  }

  /** The opponent's last scripted Live Phase, kept so a stalled one can be sent again. */
  /** True from the moment a tutorial match starts loading until its board is ready (kept
   *  here, not on G: starting a match resets G's transient fields). */
  let bootingNow = false;
  let lastCpuLiveScript = null;
  let lastCpuLiveScriptStep = -1;
  let cpuLiveStallSince = 0;

  async function runCpuScript(actions, revive) {
    if (!actions?.length || !G().cpuToken) return;
    if (!revive && actions.some(a => a.type === 'end_live_set')) {
      lastCpuLiveScript = actions;
      lastCpuLiveScriptStep = G().tutorialStep ?? 0;
    }
    G().tutorialHoldCpu = true;
    G()._tutCpuScriptRunning = true;
    try {
      for (const act of actions) {
        await sleep(400);
        const cpuId = G().cpuPlayerId || 'p2';
        const type = act.type;
        const liveAct = type === 'set_live_cards' || type === 'end_live_set';
        // A refused or unsendable move is tried again on a fresh board: a scripted opponent
        // that silently skips its Live leaves the lesson with nothing to show, or stuck.
        for (let attempt = 0; attempt < 4; attempt++) {
          if (attempt) {
            await sleep(900);
            if (typeof global.pullLatestState === 'function') {
              try { await global.pullLatestState(); } catch (_) {}
            }
          }
          if (liveAct) await waitCpuLiveTurn(cpuId);
          if (!isLive()) return;
          const s = G().gameState;
          let data = act.data ? { ...act.data } : {};
          if (type === 'play_member' && act.card_no) {
            const cid = resolveCardId(s, cpuId, act.card_no);
            if (!cid) continue;
            data = { card_id: cid, slot: act.slot || 'center' };
          } else if (type === 'set_live_cards' && act.card_no) {
            // Already past the Live Phase, or the card is already set: nothing left to send.
            if (s && (s.phase !== 'live_set' || liveZoneHasCardNo(s, cpuId, act.card_no))) break;
            const cid = resolveCardId(s, cpuId, act.card_no);
            if (!cid) continue;
            data = { card_ids: [cid] };
          } else if (type === 'mulligan') {
            data = { card_ids: act.card_ids || [] };
          }
          // The opponent may already have taken this action on its own; a rejected
          // scripted action must not stop the guide from advancing.
          try {
            await tutorialCpuAct(type, data);
            break;
          } catch (e) {
            if (global.TCG_DEBUG?.warn) global.TCG_DEBUG.warn('tutorial', 'cpu script step failed', type, e);
          }
        }
        await sleep(350);
      }
    } finally {
      G()._tutCpuScriptRunning = false;
      G().tutorialHoldCpu = false;
    }
  }

  /**
   * Last line of defence against a stuck Live Phase: the opponent is held, it is its turn to
   * set Live cards, and nothing is on its way. After a few seconds its script is sent again.
   */
  function reviveStalledCpuLive() {
    const s = G()?.gameState;
    const cpuId = G()?.cpuPlayerId || 'p2';
    const stalled = !!s && isLive() && !!lastCpuLiveScript && s.phase === 'live_set'
      && (G().tutorialStep ?? 0) > lastCpuLiveScriptStep && !bootingNow
      && s.active_player === cpuId && !s.live_ready?.[cpuId]
      && !!G().tutorialHoldCpu && !G()._tutCpuScriptRunning && !G().tutorialAdvancing
      && !lesson()?.failed && !lesson()?.done;
    if (!stalled) { cpuLiveStallSince = 0; return; }
    const now = Date.now();
    if (!cpuLiveStallSince) { cpuLiveStallSince = now; return; }
    if (now - cpuLiveStallSince < 5000) return;
    cpuLiveStallSince = 0;
    void runCpuScript(lastCpuLiveScript, true).then(() => { applyStepCpuHold(); checkGoalNow(); });
  }

  async function advanceStep(dir, freshState) {
    // While a lesson (or a Try again) is still loading, the old bubble's buttons do nothing:
    // a step taken now would script the opponent against a board that is not there yet.
    if (G()?.tutorialAdvancing || bootingNow) return;
    const list = steps();
    const nextIdx = (G().tutorialStep ?? 0) + dir;
    if (nextIdx < 0 || nextIdx >= list.length) {
      if (dir > 0) {
        if (lesson()) finishLesson();
        else {
          if (global.TutorialLessons?.onBasicsFinished) global.TutorialLessons.onBasicsFinished();
          exitTutorial();
        }
      }
      return;
    }
    // Back never crosses a step the player acted on — the board cannot be rewound.
    if (dir < 0 && lesson() && list[nextIdx]?.kind !== 'info') return;
    G().tutorialAdvancing = true;
    try {
      const prevStep = list[G().tutorialStep];
      if (dir > 0 && prevStep?.cpu_after?.length) {
        await runCpuScript(prevStep.cpu_after);
      }
      if (!isLive()) return;
      let idx = nextIdx;
      // Check steps judge the outcome on the spot: pass moves on, miss ends the attempt.
      while (dir > 0 && list[idx]?.kind === 'check') {
        // A goal can be met by a state the board has not finished applying yet; judge that one.
        if (!condMet(list[idx].pass, freshState || G().gameState, G().playerId || 'p1')) {
          G().tutorialStep = idx;
          failLesson(list[idx].reason);
          return;
        }
        idx++;
        if (idx >= list.length) {
          finishLesson();
          return;
        }
      }
      G().tutorialStep = idx;
      // Card and pile viewers the player opened must not cover the next step.
      if (lesson() && !list[idx]?.keep_overlay && typeof global.closeM === 'function') {
        ['modal-card', 'overlay-zone'].forEach((id) => {
          if (document.getElementById(id)?.classList.contains('open')) {
            try { global.closeM(id); } catch (_) {}
          }
        });
      }
      // A "tap this" step only counts taps made while it is the current step.
      if (lesson()?.ui && list[idx]?.goal?.type === 'ui' && list[idx].goal.flag) {
        delete lesson().ui[list[idx].goal.flag];
      }
      renderCurrentStep();
      checkGoalNow();
    } finally {
      G().tutorialAdvancing = false;
      syncStepUi();
    }
  }

  async function onGoalMaybeMet(s, prev) {
    if (!isLive() || G().tutorialAdvancing || G()._tutGoalPending || bootingNow) return;
    const st = step();
    if (!st || st.kind === 'info') return;
    const myId = G().playerId || 'p1';
    if (lesson()?.failed || lesson()?.done) return;
    if (!goalMet(st.goal, s, myId, prev)) {
      const miss = (st.fail || []).find(f => condMet(f.when, s, myId));
      if (miss) failLesson(miss.reason);
      return;
    }
    G()._tutGoalPending = true;
    try {
      if (G()._tutCoinGoalRetry) {
        clearTimeout(G()._tutCoinGoalRetry);
        G()._tutCoinGoalRetry = null;
      }
      // Watch steps keep a short beat; action goals advance dialogue immediately so
      // players can read the next tip while board animations are still playing.
      if (st.kind === 'watch') {
        await sleep(1200);
        if (!isLive()) return;
        if (!goalMet(st.goal, G().gameState || s, myId, prev)) return;
      }
      if (!isLive()) return;
      await advanceStep(1, st.kind === 'watch' ? (G().gameState || s) : s);
    } finally {
      G()._tutGoalPending = false;
    }
  }

  /** Peek incoming server state before presentation finishes — update guide text ASAP. */
  function onIncomingState(s, prev) {
    if (!isLive() || !s) return;
    captureLessonBase(s);
    noteLiveSet(s);
    void onGoalMaybeMet(s, prev);
  }

  /** Remember which Live cards the player set; the zone is emptied once the round is judged. */
  function noteLiveSet(s) {
    const L = lesson();
    if (!L || !s?.players) return;
    const nos = (s.players[G().playerId || 'p1']?.live_zone || [])
      .filter(isLiveCard).map(c => c.card_no).sort();
    if (nos.length) L.liveSet = nos;
  }

  /**
   * A lesson can end the match (third Success Live). The lesson shows its own result, so the
   * normal win screen stays closed. Returns true when the lesson took the finish.
   */
  function onMatchFinished(s) {
    if (!isLive() || !lesson()) return false;
    if (s) void onGoalMaybeMet(s, s);
    return true;
  }

  function captureLessonBase(s) {
    const L = lesson();
    if (!L || L.base || !s?.players) return;
    const myId = G().playerId || 'p1';
    const me = s.players[myId];
    const opp = s.players[myId === 'p1' ? 'p2' : 'p1'];
    const handIds = {};
    (me?.hand || []).forEach((c) => {
      (handIds[c.card_no] = handIds[c.card_no] || []).push(c.instance_id);
    });
    L.base = {
      mySuccess: (me?.success_lives || []).length,
      oppSuccess: (opp?.success_lives || []).length,
      handIds,
    };
  }

  function failLesson(reason) {
    const L = lesson();
    if (!L || L.failed || L.done) return;
    L.failed = true;
    G().tutorialHoldCpu = true;
    syncStepUi();
    if (global.TutorialLessons?.onFail) global.TutorialLessons.onFail(L.id, reason);
  }

  function finishLesson() {
    const L = lesson();
    if (!L || L.done) return;
    L.done = true;
    G().tutorialHoldCpu = true;
    if (global.TutorialLessons?.onComplete) global.TutorialLessons.onComplete(L.id);
  }

  function onStateApplied(s, prev) {
    noteLiveSet(s);
    if (!isLive()) return;
    captureLessonBase(s);
    syncStepUi();
    if (G()._tutNeedsStepChrome && !G()?.animating) {
      G()._tutNeedsStepChrome = false;
      renderCurrentStep({ textOnly: false });
    }
    if (step()?.id === 'coin' && s?.phase === 'coin_flip') {
      if (typeof global.syncCoinFlipChoiceUi === 'function') {
        global.syncCoinFlipChoiceUi(s, G().playerId || 'p1');
      }
      if (!bothCoinReady(s) && G().isCPU && typeof global.doCPU === 'function') {
        global.doCPU(s);
        if (typeof global.armWatchdog === 'function') global.armWatchdog(s);
      }
      if (typeof global.repositionTutorialBubbleForLiveModal === 'function') {
        requestAnimationFrame(() => global.repositionTutorialBubbleForLiveModal());
      }
    }
    if (step()?.id === 'mulligan' && s?.phase === 'setup') {
      const myId = G().playerId || 'p1';
      const me = s.players?.[myId];
      if (me && !me.ready_mulligan && typeof global.openMull === 'function') {
        const opts = typeof global.tutorialMulliganOpenOpts === 'function'
          ? global.tutorialMulliganOpenOpts({ force: true })
          : { readonly: true, force: true };
        global.openMull(me.hand || [], opts);
      }
      if (typeof global.repositionTutorialBubbleForLiveModal === 'function') {
        requestAnimationFrame(() => global.repositionTutorialBubbleForLiveModal());
      }
    }
    void onGoalMaybeMet(s, prev);
  }

  function checkGoalNow() {
    if (!isLive() || G().tutorialAdvancing) return;
    void onGoalMaybeMet(G().gameState, G().gameState);
  }

  function deckPayload(orderKey, deckKey) {
    const c = cfg();
    const payload = {
      deck: c[deckKey] || deckKey,
      shuffle: false,
      phase_timer_enabled: false,
    };
    if (c[orderKey]) payload[orderKey.replace('_order', '_order')] = c[orderKey];
    const mainKey = orderKey;
    const nrgKey = orderKey.replace('main_order', 'energy_order');
    if (c[mainKey]) payload.main_order = c[mainKey];
    if (c[nrgKey]) payload.energy_order = c[nrgKey];
    return payload;
  }

  /**
   * Every locale pack must be in memory before the first bubble renders, otherwise
   * non-English players see the English `dialogue` fallback on the opening steps.
   */
  async function loadTutorialLocalePacks() {
    const loaders = ['loadTutorialJa', 'loadTutorialEs', 'loadTutorialKo', 'loadTutorialZh', 'loadTutorialTh', 'loadTutorialPt', 'loadTutorialFr'];
    for (const name of loaders) {
      const fn = global.LLTCG_I18N?.[name] || global[name];
      if (typeof fn !== 'function') continue;
      try {
        await fn();
      } catch (e) {
        if (global.TCG_DEBUG?.warn) global.TCG_DEBUG.warn('tutorial', name + ' failed', e);
      }
    }
  }

  async function boot() {
    if (G()._tutorialBooting) return;
    try {
      if (typeof global.closeApiErrorPopup === 'function') global.closeApiErrorPopup();
      if (typeof global.dismissAllGameplayOverlays === 'function') global.dismissAllGameplayOverlays();
      if (typeof global.resetMatchTransientState === 'function') global.resetMatchTransientState();
      G()._tutorialBooting = true;
      bootingNow = true;
      const bootEpoch = G()._gameSessionEpoch;
      const g = G();
      await loadTutorialLocalePacks();
      const r = await fetch('./tutorial_guide.json?v=20', { cache: 'no-store' });
      if (!r.ok) throw new Error('Could not load tutorial guide (HTTP ' + r.status + ')');
      const data = await r.json();
      if (!data?.steps?.length) throw new Error('Tutorial guide has no steps');

      G().tutorialData = data;
      G().tutorialLabels = typeof global.tutorialInitialLabels === 'function'
        ? global.tutorialInitialLabels(data.initial_labels)
        : { p1: 'You', p2: 'Player2' };
      lastCpuLiveScript = null;
      lastCpuLiveScriptStep = -1;
      cpuLiveStallSince = 0;
      G().isTutorial = true;
      G().tutorialLive = true;
      startLessonWatchdog();
      G().tutorialStep = 0;
      G().tutorialAdvancing = false;
      G().tutorialHoldCpu = false;
      G()._tutCpuScriptRunning = false;
      G()._tutChooseFirstDone = false;
      G()._tutMulliganDone = false;
      G()._tutGoalPending = false;
      G()._tutNeedsStepChrome = false;
      if (G()._tutCoinGoalRetry) {
        clearTimeout(G()._tutCoinGoalRetry);
        G()._tutCoinGoalRetry = null;
      }
      G().isCPU = true;
      G().cpuDifficulty = 'easy';
      G().playerId = 'p1';
      G().polling = false;

      document.body.classList.add('tutorial-mode', 'tutorial-live-mode');

      const p1Payload = {
        name: 'You',
        ...deckPayload('p1_main_order', 'p1_deck'),
      };
      const r1 = await global.apiPost('create_room', p1Payload);
      if (bootEpoch !== G()._gameSessionEpoch || !G().isTutorial) return;
      G().roomId = r1.room_id;
      G().token = r1.player_token;
      if (typeof global.captureSyncMeta === 'function') global.captureSyncMeta(r1);

      const p2Payload = {
        room_id: G().roomId,
        name: 'Player2',
        deck: 'cpu',
        cpu_difficulty: 'easy',
        cpu_group_hint: cfg().p2_deck || 'muse',
        shuffle: false,
        main_order: cfg().p2_main_order,
        energy_order: cfg().p2_energy_order,
        phase_timer_enabled: false,
      };
      if (cfg().coin_flip_winner === 'p1' || cfg().coin_flip_winner === 'p2') {
        p2Payload.coin_flip_winner = cfg().coin_flip_winner;
      }
      p2Payload.tutorial_guide = true;
      const r2 = await global.apiPost('join_room', p2Payload);
      if (bootEpoch !== G()._gameSessionEpoch || !G().isTutorial) return;
      G().cpuToken = r2.player_token;
      G().cpuPlayerId = 'p2';
      if (typeof global.captureSyncMeta === 'function') global.captureSyncMeta(r2);

      global.showScr('game');
      if (bootEpoch !== G()._gameSessionEpoch || !G().isTutorial) return;
      global.el('overlay-tutorial')?.classList.add('open');

      if (!G()._tutResizeBound) {
        G()._tutResizeBound = true;
        global.addEventListener('resize', () => {
          if (!G().isTutorial) return;
          const hl = step()?.highlights || [];
          if (typeof global.renderTutorialSpotlight === 'function') global.renderTutorialSpotlight(hl);
          if (typeof global.positionTutorialBubble === 'function') global.positionTutorialBubble(hl);
        });
      }

      if (typeof global.startPoll === 'function') global.startPoll();
      renderCurrentStep();
    } catch (e) {
      G().isTutorial = false;
      G().tutorialLive = false;
      document.body.classList.remove('tutorial-mode', 'tutorial-live-mode');
      if (typeof global.toast === 'function') global.toast('Tutorial error: ' + e.message, 6000);
    } finally {
      bootingNow = false;
      if (G()) G()._tutorialBooting = false;
    }
  }

  /**
   * Start a lesson on its prepared board. `def.steps` already carry localized dialogue.
   * `startAt` jumps straight to a step id (used by Try again to skip the opening talk).
   */
  async function bootLesson(def, startAt) {
    if (G()._tutorialBooting) return false;
    G()._tutorialBooting = true;
    bootingNow = true;
    try {
      if (typeof global.closeApiErrorPopup === 'function') global.closeApiErrorPopup();
      if (typeof global.dismissAllGameplayOverlays === 'function') global.dismissAllGameplayOverlays();
      if (typeof global.resetMatchTransientState === 'function') global.resetMatchTransientState();
      const bootEpoch = G()._gameSessionEpoch;
      let startIdx = 0;
      if (startAt) {
        const i = def.steps.findIndex(x => x.id === startAt);
        if (i > 0) startIdx = i;
      }
      G().tutorialData = { steps: def.steps, config: {}, lesson: def.id };
      G().tutorialLabels = typeof global.tutorialInitialLabels === 'function'
        ? global.tutorialInitialLabels(null)
        : { p1: 'You', p2: 'Player2' };
      G().tutorialLesson = { id: def.id, base: null, ui: {}, failed: false, done: false };
      lastCpuLiveScript = null;
      lastCpuLiveScriptStep = -1;
      cpuLiveStallSince = 0;
      G().tutorialFree = true;
      G().isTutorial = true;
      G().tutorialLive = true;
      G().tutorialStep = startIdx;
      G().tutorialAdvancing = false;
      G().tutorialHoldCpu = true;
      G()._tutCpuScriptRunning = false;
      G()._tutChooseFirstDone = true;
      G()._tutMulliganDone = false;
      G()._tutGoalPending = false;
      G()._tutNeedsStepChrome = false;
      G().isCPU = true;
      G().cpuDifficulty = 'easy';
      G().playerId = 'p1';
      G().polling = false;
      document.body.classList.add('tutorial-mode', 'tutorial-live-mode', 'tutorial-lesson-mode');

      const r = await global.apiPost('tutorial_lesson_start', { lesson: def.id, name: 'You' });
      if (bootEpoch !== G()._gameSessionEpoch || !G().isTutorial) return false;
      G().roomId = r.room_id;
      G().token = r.player_token;
      G().cpuToken = r.cpu_token;
      G().cpuPlayerId = 'p2';
      if (typeof global.captureSyncMeta === 'function') global.captureSyncMeta(r);

      global.showScr('game');
      if (bootEpoch !== G()._gameSessionEpoch || !G().isTutorial) return false;
      global.el('overlay-tutorial')?.classList.add('open');
      if (!G()._tutResizeBound) {
        G()._tutResizeBound = true;
        global.addEventListener('resize', () => {
          if (!G().isTutorial) return;
          const hl = step()?.highlights || [];
          if (typeof global.renderTutorialSpotlight === 'function') global.renderTutorialSpotlight(hl);
          if (typeof global.positionTutorialBubble === 'function') global.positionTutorialBubble(hl);
        });
      }
      if (typeof global.startPoll === 'function') global.startPoll();
      renderCurrentStep();
      startLessonWatchdog();
      return true;
    } catch (e) {
      stopLessonWatchdog();
      G().isTutorial = false;
      G().tutorialLive = false;
      G().tutorialLesson = null;
      G().tutorialFree = false;
      document.body.classList.remove('tutorial-mode', 'tutorial-live-mode', 'tutorial-lesson-mode');
      throw e;
    } finally {
      bootingNow = false;
      if (G()) G()._tutorialBooting = false;
    }
  }

  function exitTutorial() {
    if (G()._tutCoinGoalRetry) {
      clearTimeout(G()._tutCoinGoalRetry);
      G()._tutCoinGoalRetry = null;
    }
    if (typeof global.exitTutorial === 'function' && !G().tutorialLive) {
      global.exitTutorial();
      return;
    }
    const wasLesson = !!lesson();
    stopLessonWatchdog();
    G().tutorialLive = false;
    document.body.classList.remove('tutorial-live-mode', 'tutorial-lesson-mode');
    if (typeof global.stopPoll === 'function') global.stopPoll();
    if (typeof global.exitTutorial === 'function') global.exitTutorial();
    else if (typeof global.resetLobby === 'function') global.resetLobby();
    if (global.TutorialLessons?.afterExit) global.TutorialLessons.afterExit(wasLesson);
  }

  function tutorialNav(dir) {
    if (!isLive()) {
      if (typeof global.tutorialNav === 'function') return global.tutorialNav(dir);
      return;
    }
    const st = step();
    if (st?.kind === 'info') void advanceStep(dir);
  }

  const MODAL_IDS = ['overlay-coin', 'overlay-mull', 'overlay-prompt', 'overlay-pick', 'overlay-hand-pick', 'overlay-live'];
  const MODAL_CONTROLS = 'button, [role="button"], input, select, .hand-pick-card, .pickcard, .hcard, .mullcard';

  function overlapArea(a, b) {
    const w = Math.min(a.left + a.width, b.left + b.width) - Math.max(a.left, b.left);
    const h = Math.min(a.top + a.height, b.top + b.height) - Math.max(a.top, b.top);
    return w > 0 && h > 0 ? w * h : 0;
  }

  /**
   * On a small phone a choice window (first player, mulligan, a skill prompt) can leave no
   * free space for the speech bubble. It then goes where it hides the least of what the
   * player has to tap, instead of landing on the buttons.
   */
  function bubbleSpotClearOfControls(bubbleW, bubbleH, margin, vw, vh) {
    const controls = [];
    const boxes = [];
    MODAL_IDS.forEach((id) => {
      const ovl = document.getElementById(id);
      if (!ovl || !ovl.classList.contains('open')) return;
      const box = (ovl.querySelector('.mbox') || ovl).getBoundingClientRect();
      if (box.width >= 2 && box.height >= 2) boxes.push({ left: box.left, top: box.top, width: box.width, height: box.height });
      ovl.querySelectorAll(MODAL_CONTROLS).forEach((n) => {
        if (n.disabled || n.hidden || getComputedStyle(n).pointerEvents === 'none') return;
        const r = n.getBoundingClientRect();
        if (r.width < 2 || r.height < 2) return;
        controls.push({ left: r.left - 6, top: r.top - 6, width: r.width + 12, height: r.height + 12 });
      });
    });
    if (!boxes.length) return null;
    const lefts = [Math.max(margin, (vw - bubbleW) / 2), margin, Math.max(margin, vw - bubbleW - margin)];
    const tops = [margin, Math.max(margin, vh - bubbleH - margin)];
    let best = null;
    tops.forEach((top) => lefts.forEach((left) => {
      const b = { left, top, width: bubbleW, height: bubbleH };
      const hit = controls.reduce((sum, c) => sum + overlapArea(b, c), 0);
      const cover = boxes.reduce((sum, c) => sum + overlapArea(b, c), 0);
      if (!best || hit < best.hit || (hit === best.hit && cover < best.cover)) best = { left, top, hit, cover };
    }));
    return best;
  }
  global.tutorialBubbleSpotClearOfControls = bubbleSpotClearOfControls;

  global.TutorialInteractive = {
    boot,
    bootLesson,
    lesson,
    condMet,
    allows,
    tutBlocks,
    liveSetFallback,
    handCardAllowed,
    keptPickIds,
    onMatchFinished,
    playSlotAllowed,
    onStateApplied,
    onIncomingState,
    checkGoalNow,
    tutorialNav,
    exitTutorial,
    isLive,
    syncStepUi,
  };
  global.tutBlocks = tutBlocks;
})(typeof window !== 'undefined' ? window : globalThis);
