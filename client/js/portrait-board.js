/**
 * Portrait board mount — reparents existing game nodes into a mockup CSS grid.
 * Keeps board-render IDs intact; only changes DOM ancestry under #screen-game.
 * Supports unmount so web portrait auto-mode can restore landscape DOM on rotate.
 */
(function (global) {
  'use strict';

  /** @type {Map<string, { parent: Element, next: ChildNode|null }>} */
  const homeMap = new Map();
  let homeSeq = 0;
  let resizeBound = false;
  let fanScrollBound = false;
  let fanScrollRaf = 0;
  let fanScrollIdleTimer = 0;

  function portraitActive() {
    return !!(global.document?.documentElement?.classList.contains('tcg-portrait-play')
      || global.document?.documentElement?.dataset?.tcgPortraitPlay === '1');
  }

  function el(id) {
    return global.document.getElementById(id);
  }

  function wrap(cls) {
    const d = global.document.createElement('div');
    d.className = cls;
    return d;
  }

  function labelZone(node, text) {
    if (!node) return;
    node.dataset.portraitLabel = text;
  }

  function matMountNode(id) {
    const node = el(id);
    if (!node) return null;
    // Overhaul wraps #game-stage in <ll-stage-board> (display:inline by default) —
    // move the host so the field fills the grid cell.
    return node.closest('ll-stage-board') || node;
  }

  function rememberHome(node) {
    if (!node || node.dataset.portraitHomeId) return;
    const id = 'ph' + (++homeSeq);
    node.dataset.portraitHomeId = id;
    homeMap.set(id, {
      parent: node.parentElement,
      next: node.nextSibling,
    });
  }

  function restoreHome(node) {
    if (!node) return;
    const id = node.dataset.portraitHomeId;
    if (!id) return;
    const home = homeMap.get(id);
    delete node.dataset.portraitHomeId;
    homeMap.delete(id);
    if (!home?.parent || !home.parent.isConnected) return;
    try {
      if (home.next && home.next.parentNode === home.parent) {
        home.parent.insertBefore(node, home.next);
      } else {
        home.parent.appendChild(node);
      }
    } catch (_) {
      try { home.parent.appendChild(node); } catch (__) { /* ignore */ }
    }
  }

  function placeHudCornerNames() {
    const board = el('portrait-board');
    const wins = board?.querySelector('.pb-wins-row');
    if (!wins) return;
    const mySide = wins.querySelector('.pb-side.mine');
    const oppSide = wins.querySelector('.pb-side.opp');
    const myHost = el('portrait-my-name-host');
    const oppHost = el('portrait-opp-name-host');
    // Keep names in-flow under each side's energy/wins chips so they never
    // overlap the opponent stats (absolute corner anchors used to collide).
    if (myHost && mySide && myHost.parentElement !== mySide) mySide.appendChild(myHost);
    if (oppHost && oppSide && oppHost.parentElement !== oppSide) oppSide.appendChild(oppHost);
    const myName = el('my-name');
    const oppName = el('opp-name');
    if (myName && myHost && myName.parentElement !== myHost) myHost.appendChild(myName);
    if (oppName && oppHost && oppName.parentElement !== oppHost) oppHost.appendChild(oppName);
  }

  function ensureFieldHosts() {
    const board = el('portrait-board');
    if (!board) return false;
    const myField = board.querySelector('.pb-my-field');
    const oppField = board.querySelector('.pb-opp-field');
    const myHand = board.querySelector('.pb-my-hand');
    const myMat = matMountNode('game-stage');
    const oppMat = el('opp-stage');
    const handStrip = document.querySelector('#portrait-board .my-hand-strip')
      || document.querySelector('.my-hand-strip');
    if (myField && myMat && myMat.parentElement !== myField) myField.appendChild(myMat);
    if (oppField && oppMat && oppMat.parentElement !== oppField) oppField.appendChild(oppMat);
    if (myHand && handStrip && handStrip.parentElement !== myHand) myHand.appendChild(handStrip);
    // Info sheet must leave the hidden landscape wrap or the scrim shows with no panel.
    const cardHover = el('card-hover-panel');
    const game = el('screen-game');
    if (cardHover && game && cardHover.parentElement !== game) game.appendChild(cardHover);
    placeHudCornerNames();
    return true;
  }

  function mount() {
    if (!portraitActive()) return false;
    if (el('portrait-board')) {
      ensureFieldHosts();
      syncHandVars();
      try {
        if (typeof global.tcgPortraitEnsurePhaseMenu === 'function') {
          global.tcgPortraitEnsurePhaseMenu();
        }
        if (typeof global.tcgPortraitBindZonePreviews === 'function') {
          global.tcgPortraitBindZonePreviews();
        }
        if (typeof global.tcgPortraitEnsureDeckDrawers === 'function') {
          global.tcgPortraitEnsureDeckDrawers();
        }
      } catch (_) { /* ignore */ }
      return true;
    }

    const viewport = el('game-viewport-frame');
    const wide = viewport?.querySelector?.('.game-wide-wrap');
    if (!viewport || !wide) return false;

    const oppHand = wide.querySelector('.opp-hand-strip');
    const oppMat = el('opp-stage');
    const myMat = matMountNode('game-stage');
    const myHand = wide.querySelector('.my-hand-strip');
    const phase = wide.querySelector('.phase-panel');
    const stats = wide.querySelector('.players-stats-panel');
    const stageBoard = wide.querySelector('.stage-board-panel');
    const phaseBar = el('phase-action-bar');
    const sbfoot = wide.querySelector('.sbfoot');
    const playCost = el('play-cost-hud');
    const liveScore = el('live-score-hud');
    const cardHover = el('card-hover-panel');
    const myNrgPill = wide.querySelector('.player-stat-strip.mine .cpill.nrg');
    const oppNrgPill = wide.querySelector('.player-stat-strip.opp .cpill.nrg');
    const myName = el('my-name');
    const oppName = el('opp-name');

    if (!oppHand || !oppMat || !myMat || !myHand) return false;

    [
      oppHand, oppMat, myMat, myHand, phase, stats, stageBoard, phaseBar, sbfoot,
      playCost, liveScore, cardHover, myNrgPill, oppNrgPill, myName, oppName,
    ].forEach(rememberHome);

    const board = wrap('portrait-board');
    board.id = 'portrait-board';

    const oppHandSec = wrap('pb-opp-hand');
    const oppFieldSec = wrap('pb-opp-field');
    const hudSec = wrap('pb-hud');
    const myFieldSec = wrap('pb-my-field');
    const myHandSec = wrap('pb-my-hand');
    const chromeSec = wrap('pb-chrome');

    // Mockup top HUD: [energy][wins] / names | phase | [wins][energy] / names
    const wins = wrap('pb-wins-row');
    wins.innerHTML =
      '<div class="pb-side mine">' +
        '<div class="pb-side-top">' +
          '<span class="pb-nrg" id="portrait-my-nrg-host"></span>' +
          '<span class="pb-win-val" id="portrait-my-wins">0/3</span>' +
        '</div>' +
        '<div class="pb-name-host" id="portrait-my-name-host"></div>' +
      '</div>' +
      '<div class="pb-win-center" id="portrait-hud-center"></div>' +
      '<div class="pb-side opp">' +
        '<div class="pb-side-top">' +
          '<span class="pb-win-val" id="portrait-opp-wins">0/3</span>' +
          '<span class="pb-nrg" id="portrait-opp-nrg-host"></span>' +
        '</div>' +
        '<div class="pb-name-host" id="portrait-opp-name-host"></div>' +
      '</div>';

    oppHandSec.appendChild(oppHand);
    oppFieldSec.appendChild(oppMat);

    hudSec.appendChild(wins);
    const myHost = wins.querySelector('#portrait-my-nrg-host');
    const oppHost = wins.querySelector('#portrait-opp-nrg-host');
    if (myNrgPill && myHost) myHost.appendChild(myNrgPill);
    if (oppNrgPill && oppHost) oppHost.appendChild(oppNrgPill);

    if (myName) wins.querySelector('#portrait-my-name-host')?.appendChild(myName);
    if (oppName) wins.querySelector('#portrait-opp-name-host')?.appendChild(oppName);

    if (phase) wins.querySelector('#portrait-hud-center')?.appendChild(phase);
    if (stats) {
      stats.classList.add('portrait-stats-shell');
      hudSec.appendChild(stats);
    }
    if (stageBoard) hudSec.appendChild(stageBoard);
    if (phaseBar) hudSec.appendChild(phaseBar);
    if (playCost) hudSec.appendChild(playCost);
    if (liveScore) hudSec.appendChild(liveScore);
    placeHudCornerNames();

    myFieldSec.appendChild(myMat);
    myHandSec.appendChild(myHand);
    if (sbfoot) chromeSec.appendChild(sbfoot);

    if (cardHover && cardHover.parentElement !== el('screen-game')) {
      el('screen-game')?.appendChild(cardHover);
    }

    board.appendChild(oppHandSec);
    board.appendChild(oppFieldSec);
    board.appendChild(hudSec);
    board.appendChild(myFieldSec);
    board.appendChild(myHandSec);
    board.appendChild(chromeSec);

    viewport.insertBefore(board, wide);
    wide.classList.add('portrait-wide-hidden');
    wide.setAttribute('aria-hidden', 'true');

    // Zone labels (mockup copy, shortened for phone)
    labelZone(el('opp-stage-right'), 'Right side area');
    labelZone(el('opp-stage-center'), 'Center area');
    labelZone(el('opp-stage-left'), 'Left side area');
    labelZone(el('my-stage-left'), 'Left side area');
    labelZone(el('my-stage-center'), 'Center area');
    labelZone(el('my-stage-right'), 'Right side area');
    labelZone(el('opp-live-0'), 'Live card storage');
    labelZone(el('opp-live-1'), 'Live card storage');
    labelZone(el('opp-live-2'), 'Live card storage');
    labelZone(el('my-live-0'), 'Live card storage');
    labelZone(el('my-live-1'), 'Live card storage');
    labelZone(el('my-live-2'), 'Live card storage');

    oppMat.querySelector('.playmat-img')?.classList.remove('playmat-img-flipped');

    document.documentElement.classList.add('tcg-portrait-board-mounted');
    syncHandVars();
    try {
      // Portrait hides .playmat-img; re-apply so CSS-var ::before mats paint after remount.
      if (typeof global.LLTCG_PLAYMATS?.applyMatchPlaymats === 'function'
          && global.G?.gameState) {
        global.LLTCG_PLAYMATS.applyMatchPlaymats(global.G.gameState, {
          myId: global.G.playerId,
        });
      }
    } catch (_) { /* ignore */ }
    try {
      if (typeof global.tcgPortraitEnsurePhaseMenu === 'function') {
        global.tcgPortraitEnsurePhaseMenu();
      }
      if (typeof global.tcgPortraitBindZonePreviews === 'function') {
        global.tcgPortraitBindZonePreviews();
      }
      if (typeof global.tcgPortraitEnsureDeckDrawers === 'function') {
        global.tcgPortraitEnsureDeckDrawers();
      }
    } catch (_) { /* ignore */ }
    // Relayout hands after reparent so strip width / centering settle (avoids start-of-match jumps).
    try {
      requestAnimationFrame(function () {
        syncHandVars();
        if (typeof global.layoutHandFan === 'function') {
          global.layoutHandFan(el('hand-row'), { animate: false });
          global.layoutHandFan(el('opp-hand-zone'), { animate: false });
        }
        bindHandFanScroll();
      });
    } catch (_) { /* ignore */ }
    if (!resizeBound) {
      resizeBound = true;
      try {
        global.addEventListener('resize', () => {
          syncHandVars();
          scheduleHandFanAngles();
        }, { passive: true });
      } catch (_) { /* ignore */ }
    }
    bindHandFanScroll();
    return true;
  }

  function unmount() {
    const board = el('portrait-board');
    const viewport = el('game-viewport-frame');
    const wide = viewport?.querySelector?.('.game-wide-wrap');
    if (!board && !document.documentElement.classList.contains('tcg-portrait-board-mounted')) {
      return false;
    }

    const nodes = Array.from(document.querySelectorAll('[data-portrait-home-id]'));
    nodes.forEach(restoreHome);

    // Fallback restores if home map was lost after a hot reload.
    const stack = el('playmat-mat-stack');
    const sideLeft = document.querySelector('#screen-game .side-panel.side-left');
    const oppHand = document.querySelector('.opp-hand-strip');
    const myHand = document.querySelector('.my-hand-strip');
    const oppMat = el('opp-stage');
    const myMat = matMountNode('game-stage');
    const seam = stack?.querySelector('.mat-seam');
    if (stack && oppHand && oppHand.parentElement !== stack) {
      stack.insertBefore(oppHand, stack.firstChild);
    }
    if (stack && oppMat && oppMat.parentElement !== stack) {
      const after = oppHand?.nextSibling || stack.firstChild;
      stack.insertBefore(oppMat, after);
    }
    if (stack && myMat && myMat.parentElement !== stack) {
      stack.insertBefore(myMat, seam ? seam.nextSibling : null);
    }
    if (stack && myHand && myHand.parentElement !== stack) {
      stack.appendChild(myHand);
    }
    const cardHover = el('card-hover-panel');
    if (sideLeft && cardHover && cardHover.parentElement !== sideLeft) {
      sideLeft.appendChild(cardHover);
    }

    board?.remove();
    if (wide) {
      wide.classList.remove('portrait-wide-hidden');
      wide.removeAttribute('aria-hidden');
    }
    oppMat?.querySelector('.playmat-img')?.classList.add('playmat-img-flipped');

    document.documentElement.classList.remove('tcg-portrait-board-mounted');
    const root = document.documentElement;
    root.style.removeProperty('--p-card-w');
    root.style.removeProperty('--p-card-h');
    root.style.removeProperty('--p-hand-mine');
    root.style.removeProperty('--p-hand-opp');
    root.style.removeProperty('--p-card-w-opp');
    root.style.removeProperty('--p-hand-visible');
    root.style.removeProperty('--p-hand-fan-keep');
    root.style.removeProperty('--p-hand-fan-spread');
    root.style.removeProperty('--p-hand-fan-lift');
    root.style.removeProperty('--p-hand-opp-fan-keep');
    root.style.removeProperty('--p-hand-opp-fan-spread');
    unbindHandFanScroll();

    try {
      if (typeof global.tcgPortraitRemoveDeckDrawers === 'function') {
        global.tcgPortraitRemoveDeckDrawers();
      }
    } catch (_) { /* ignore */ }

    try {
      if (typeof global.tcgPortraitUnmountDeckChrome === 'function') {
        global.tcgPortraitUnmountDeckChrome();
      }
    } catch (_) { /* ignore */ }

    try {
      if (typeof global.layoutHandFan === 'function') {
        global.layoutHandFan(el('hand-row'), { animate: false });
        global.layoutHandFan(el('opp-hand-zone'), { animate: false });
      }
      if (global.G?.gameState && typeof global.renderGame === 'function') {
        global.renderGame(global.G.gameState, { skipLog: true });
      }
    } catch (_) { /* ignore */ }
    return true;
  }

  /**
   * Circular arc hand fan (scroll-linked):
   * - Layout positions are measured without the fan transform (offsetLeft chain)
   * - Each card is placed on a circle under the viewport center: rotate + (x,y)
   * - Upright at the middle; sides lower and tilted — smooth travel along the arc
   * - Arc span reaches past the viewport edge so cards don't flatten/rise while
   *   still on-screen, then continue a bit further as they scroll off.
   */
  function syncHandFanAngles() {
    if (!portraitActive()) return;
    const scroller = document.querySelector('#portrait-board .pb-my-hand');
    const fan = el('hand-row');
    if (!scroller || !fan) return;
    const strip = fan.parentElement;
    const cards = [...fan.querySelectorAll('.hcard')].filter((c) => {
      return !c.classList.contains('dragging-source') && !c.classList.contains('card-arriving');
    });
    if (!cards.length) return;

    const rootStyle = global.getComputedStyle(document.documentElement);
    const spreadRaw = parseFloat(rootStyle.getPropertyValue('--p-hand-fan-spread'));
    const liftRaw = parseFloat(rootStyle.getPropertyValue('--p-hand-fan-lift'));
    const maxDeg = Number.isFinite(spreadRaw) ? Math.abs(spreadRaw) : 15;
    const maxRad = maxDeg * Math.PI / 180;
    const sampleW = cards[0].offsetWidth || 48;
    // Designed ±1 of the arc should cover center → past the screen edge (not
    // ~0.46·width, which saturated early and made edge cards slide "up" out of
    // the smile before leaving the viewport).
    const maxDist = Math.max(scroller.clientWidth * 0.5 + sampleW * 0.4, 64);
    // Radius such that ±maxDeg spans ±maxDist on the arc (circular geometry).
    const R = maxDist / Math.max(Math.sin(maxRad), 0.08);
    const edgeDropCap = Number.isFinite(liftRaw) && liftRaw > 0 ? Math.abs(liftRaw) : 22;
    // Scale the whole arc so edge drop matches the lift budget — never flatten
    // mid-path with a hard dy clamp (that also reads as rising off the arc).
    const dyAtEdge = R * (1 - Math.cos(maxRad));
    const dyScale = (dyAtEdge > 0.01 && dyAtEdge > edgeDropCap)
      ? (edgeDropCap / dyAtEdge)
      : 1;
    // Keep traveling the circle a bit past the designed edge while exiting.
    const tLimit = 1.35;
    const n = cards.length;

    // Content X of viewport center (layout space, ignores fan transforms).
    const viewMid = scroller.scrollLeft + scroller.clientWidth * 0.5;
    const stripLeft = strip ? strip.offsetLeft : 0;
    const fanLeft = fan.offsetLeft;

    cards.forEach((c, i) => {
      const w = c.offsetWidth || 1;
      // offsetLeft is pre-transform — avoids feedback from translate/rotate.
      const cardMid = stripLeft + fanLeft + c.offsetLeft + w * 0.5;
      const linearX = cardMid - viewMid;
      const tRaw = linearX / maxDist;
      const t = Math.max(-tLimit, Math.min(tLimit, tRaw));
      const θ = t * maxRad;
      const rot = θ * (180 / Math.PI);
      const arcX = R * Math.sin(θ);
      const dy = R * (1 - Math.cos(θ)) * dyScale; // 0 at center, down toward edges
      // Pair dx with the same clamped t as θ/dy so far-off cards don't get
      // yanked sideways; within ±tLimit this still tracks the circle vs layout.
      const dx = arcX - t * maxDist;
      c.style.setProperty('--p-fan-rot', rot.toFixed(2) + 'deg');
      c.style.setProperty('--p-fan-x', dx.toFixed(2) + 'px');
      c.style.setProperty('--p-fan-y', dy.toFixed(2) + 'px');
      c.style.removeProperty('--p-fan-lift');
      // Stable L→R stacking (left under right). Raised/selected card jumps on top.
      if (c.classList.contains('play-sel')) {
        c.style.zIndex = String(n + 40);
      } else {
        c.style.zIndex = String(i + 1);
      }
    });
  }

  function scheduleHandFanAngles() {
    if (fanScrollRaf) return;
    fanScrollRaf = global.requestAnimationFrame(() => {
      fanScrollRaf = 0;
      syncHandFanAngles();
    });
  }

  function onHandFanScroll() {
    const fan = el('hand-row');
    if (fan) fan.classList.add('is-fan-scrolling');
    if (fanScrollIdleTimer) global.clearTimeout(fanScrollIdleTimer);
    fanScrollIdleTimer = global.setTimeout(() => {
      fanScrollIdleTimer = 0;
      fan?.classList.remove('is-fan-scrolling');
    }, 120);
    scheduleHandFanAngles();
  }

  function bindHandFanScroll() {
    const scroller = document.querySelector('#portrait-board .pb-my-hand');
    if (!scroller || scroller.dataset.pbFanScrollBound === '1') {
      scheduleHandFanAngles();
      return;
    }
    scroller.dataset.pbFanScrollBound = '1';
    scroller.addEventListener('scroll', onHandFanScroll, { passive: true });
    fanScrollBound = true;
    scheduleHandFanAngles();
  }

  function unbindHandFanScroll() {
    const scroller = document.querySelector('#portrait-board .pb-my-hand')
      || document.querySelector('.pb-my-hand');
    if (scroller && scroller.dataset.pbFanScrollBound === '1') {
      scroller.removeEventListener('scroll', onHandFanScroll);
      delete scroller.dataset.pbFanScrollBound;
    }
    fanScrollBound = false;
    if (fanScrollRaf) {
      global.cancelAnimationFrame(fanScrollRaf);
      fanScrollRaf = 0;
    }
    if (fanScrollIdleTimer) {
      global.clearTimeout(fanScrollIdleTimer);
      fanScrollIdleTimer = 0;
    }
    const fan = el('hand-row');
    fan?.classList.remove('is-fan-scrolling');
    fan?.querySelectorAll('.hcard').forEach((c) => {
      c.style.removeProperty('--p-fan-rot');
      c.style.removeProperty('--p-fan-x');
      c.style.removeProperty('--p-fan-y');
      c.style.removeProperty('--p-fan-lift');
    });
  }

  function syncHandVars() {
    const board = el('portrait-board');
    if (!board) return;
    const root = document.documentElement;
    const size = root.dataset.tcgPortraitSize || 'phone';
    const rawW = global.visualViewport?.width || global.innerWidth || board.clientWidth || 360;
    // Tablets: keep a phone-like column so the mat does not stretch edge-to-edge.
    const layoutW = size === 'tablet' ? Math.min(rawW, 720) : rawW;
    let uiScale = 1;
    if (size === 'phone') {
      const rawScale = root.dataset.tcgPortraitUiScale
        || root.style.getPropertyValue('--p-ui-scale')
        || global.getComputedStyle?.(root)?.getPropertyValue('--p-ui-scale');
      const parsed = parseFloat(String(rawScale || '').trim());
      if (Number.isFinite(parsed) && parsed > 0) uiScale = parsed;
    }
    // Phone/touch: large cards in a readable arc fan. Extras scroll off-screen
    // instead of packing into unreadable slivers.
    let cardMul = 1.08;
    let cardSlots = 3.15;
    let fanKeep = 0.56;
    let fanSpreadDeg = 11;
    let mineFrac = 0.76;
    // Opp card backs: smaller than yours, still readable; rail hugs the card.
    let oppScale = 0.58;
    let oppRailFrac = 0.92;
    let oppFanKeep = 0.38;
    let oppFanSpreadDeg = 4;
    const handCount = (() => {
      try {
        const s = global.G?.gameState;
        const pid = global.G?.playerId;
        const n = s?.players?.[pid]?.hand?.length;
        return Number.isFinite(n) ? n : 0;
      } catch (_) {
        return 0;
      }
    })();
    if (size === 'square') {
      cardMul = 1.05;
      cardSlots = 3.4;
      fanKeep = 0.58;
      fanSpreadDeg = 12;
      mineFrac = 0.50;
      oppScale = 0.52;
      oppRailFrac = 0.88;
      oppFanKeep = 0.36;
      oppFanSpreadDeg = 3;
    } else if (size === 'tablet') {
      cardMul = 1.16;
      cardSlots = 4.0;
      fanKeep = 0.60;
      fanSpreadDeg = 12;
      mineFrac = 0.54;
      oppScale = 0.55;
      oppRailFrac = 0.90;
      oppFanKeep = 0.38;
      oppFanSpreadDeg = 4;
    } else {
      cardMul = 1.08 * (0.96 + 0.04 * uiScale);
      cardSlots = 3.15;
      fanKeep = 0.56;
      fanSpreadDeg = 16;
      mineFrac = 0.76 * (0.94 + 0.06 * uiScale);
      oppScale = 0.58;
      oppRailFrac = 0.92;
      if (handCount >= 8) {
        mineFrac = Math.min(0.82, mineFrac + 0.04);
        // Wider hands: a bit more arc so the fan still reads while scrolling.
        fanSpreadDeg = Math.min(18, fanSpreadDeg + 1.5);
      }
    }
    const cardW = Math.max(48, (layoutW / cardSlots) * cardMul);
    const cardH = cardW * (88 / 63);
    const oppW = Math.max(28, cardW * oppScale);
    const oppH = oppW * (88 / 63);
    root.style.setProperty('--p-card-w', cardW.toFixed(2) + 'px');
    root.style.setProperty('--p-card-h', cardH.toFixed(2) + 'px');
    root.style.setProperty('--p-hand-mine', (cardH * mineFrac).toFixed(2) + 'px');
    root.style.setProperty('--p-hand-opp', (oppH * oppRailFrac).toFixed(2) + 'px');
    root.style.setProperty('--p-card-w-opp', oppW.toFixed(2) + 'px');
    root.style.setProperty('--p-hand-visible', String(cardSlots));
    root.style.setProperty('--p-hand-fan-keep', String(fanKeep));
    root.style.setProperty('--p-hand-fan-spread', fanSpreadDeg.toFixed(2) + 'deg');
    // Soft edge drop for the circular arc (center stays on the baseline).
    root.style.setProperty('--p-hand-fan-lift', Math.max(16, Math.min(24, cardH * 0.11)).toFixed(1) + 'px');
    root.style.setProperty('--p-hand-opp-fan-keep', String(oppFanKeep));
    root.style.setProperty('--p-hand-opp-fan-spread', oppFanSpreadDeg.toFixed(2) + 'deg');
    if (size === 'tablet') {
      root.style.setProperty('--p-board-max-w', '720px');
    } else {
      root.style.removeProperty('--p-board-max-w');
    }
  }

  function onRender(s, myId) {
    if (!portraitActive()) {
      if (document.documentElement.classList.contains('tcg-portrait-board-mounted')) unmount();
      return;
    }
    mount();
    ensureFieldHosts();
    syncHandVars();
    try {
      if (typeof global.tcgPortraitBindZonePreviews === 'function') {
        global.tcgPortraitBindZonePreviews();
      }
      if (typeof global.tcgPortraitEnsureDeckDrawers === 'function') {
        global.tcgPortraitEnsureDeckDrawers();
      }
      if (typeof global.tcgPortraitSyncDeckDrawers === 'function') {
        global.tcgPortraitSyncDeckDrawers(s, myId);
      }
    } catch (_) { /* ignore */ }
    const me = s.players[myId];
    const oppId = myId === 'p1' ? 'p2' : 'p1';
    const opp = s.players[oppId];
    if (typeof global.tcgPortraitSyncWinCounts === 'function') {
      global.tcgPortraitSyncWinCounts(s, myId);
    } else {
      const myWins = el('portrait-my-wins');
      const oppWins = el('portrait-opp-wins');
      if (myWins) myWins.textContent = String((me?.success_lives || []).length) + '/3';
      if (oppWins) oppWins.textContent = String((opp?.success_lives || []).length) + '/3';
    }

    try {
      if (typeof global.layoutHandFan === 'function') {
        global.layoutHandFan(el('hand-row'), { animate: false });
        global.layoutHandFan(el('opp-hand-zone'), { animate: false });
      }
      bindHandFanScroll();
      scheduleHandFanAngles();
    } catch (_) { /* ignore */ }
  }

  function boot() {
    if (!portraitActive()) return;
    const tryMount = () => {
      if (mount()) return;
      setTimeout(tryMount, 200);
    };
    tryMount();
  }

  global.tcgPortraitMountBoard = mount;
  global.tcgPortraitUnmountBoard = unmount;
  global.tcgPortraitSyncHandVars = syncHandVars;
  global.tcgPortraitSyncHandFanAngles = syncHandFanAngles;
  global.tcgPortraitBindHandFanScroll = bindHandFanScroll;
  global.tcgPortraitOnRender = onRender;

  if (global.document.readyState === 'loading') {
    global.document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(typeof window !== 'undefined' ? window : globalThis);
