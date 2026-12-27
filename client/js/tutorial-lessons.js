/**
 * Tutorials page: the list of lessons, the guide reader, and the pass / retry flow
 * around scripted lesson matches.
 *
 * Lesson scripts live in tutorial_lessons.json (steps, boards, win/fail checks) and
 * every word shown to the player lives in tutorial_lessons_<locale>.json. The match
 * itself is driven by TutorialInteractive.bootLesson on the normal game screen.
 */
(function (global) {
  'use strict';

  const DEFS_URL = './tutorial_lessons.json?v=5';
  const PACK_VERSION = 5;
  const PROGRESS_KEY = 'lltcg_tutorial_progress_v1';

  let defs = null;
  let enPack = null;
  let pack = null;
  let packLocale = null;
  let loading = null;
  let fromPage = false;
  let guideState = null;
  let busy = false;

  const $ = (id) => document.getElementById(id);
  const G = () => global.G;

  function locale() {
    try { return global.LLTCG_I18N?.getLocale?.() || 'en'; } catch (e) { return 'en'; }
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /** Escape, then allow **bold** only. */
  function rich(s) {
    return esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
  }

  function dig(obj, path) {
    let cur = obj;
    for (const k of path) {
      if (cur == null || typeof cur !== 'object') return undefined;
      cur = cur[k];
    }
    return cur;
  }

  /** Look a string up in the active pack, then in English. */
  function tx(path, vars) {
    let v = dig(pack, path);
    if (v == null) v = dig(enPack, path);
    if (typeof v !== 'string') return v == null ? '' : v;
    if (vars) Object.keys(vars).forEach((k) => { v = v.split('{' + k + '}').join(String(vars[k])); });
    return v;
  }

  async function fetchJson(url) {
    const r = await fetch(url, { cache: 'no-cache' });
    if (!r.ok) throw new Error('HTTP ' + r.status);
    return r.json();
  }

  async function ensureLoaded() {
    const loc = locale();
    if (defs && enPack && packLocale === loc) return;
    if (loading) { await loading; if (packLocale === locale()) return; }
    loading = (async () => {
      if (!defs) defs = await fetchJson(DEFS_URL);
      if (!enPack) enPack = await fetchJson('./tutorial_lessons_en.json?v=' + PACK_VERSION);
      if (loc === 'en') {
        pack = enPack;
      } else {
        try {
          pack = await fetchJson('./tutorial_lessons_' + loc + '.json?v=' + PACK_VERSION);
        } catch (e) {
          pack = enPack;
        }
      }
      packLocale = loc;
    })();
    try { await loading; } finally { loading = null; }
  }

  function readProgress() {
    try {
      const raw = JSON.parse(localStorage.getItem(PROGRESS_KEY) || '{}');
      return raw && typeof raw === 'object' ? raw : {};
    } catch (e) { return {}; }
  }

  function markDone(id) {
    const p = readProgress();
    p[id] = 1;
    try { localStorage.setItem(PROGRESS_KEY, JSON.stringify(p)); } catch (e) { /* private mode */ }
    try { void global.TCGMissions?.syncProgress?.(false); } catch (e) { /* missions are optional */ }
  }

  /** Lessons finished in this browser. */
  function doneIds() {
    const p = readProgress();
    return Object.keys(p).filter((id) => p[id]);
  }

  function lessonDef(id) {
    return (defs?.lessons || []).find((l) => l.id === id) || null;
  }

  function orderedIds() {
    const out = [];
    (defs?.sections || []).forEach((s) => (s.lessons || []).forEach((id) => { if (lessonDef(id)) out.push(id); }));
    return out;
  }

  function nextLessonId(id) {
    const ids = orderedIds();
    const i = ids.indexOf(id);
    return i >= 0 && i < ids.length - 1 ? ids[i + 1] : null;
  }

  // ── Page ─────────────────────────────────────────────

  function leavePage() {
    guideState = null;
    try {
      if (typeof A !== 'undefined' && A.profile && typeof enterHub === 'function') return enterHub(A.profile);
    } catch (e) { /* fall through */ }
    if (typeof global.showGuestAuth === 'function') return global.showGuestAuth(null, 'auth.guestPlayHint');
    if (typeof global.showScr === 'function') global.showScr('auth');
  }

  function renderList() {
    const root = $('tl-root');
    if (!root) return;
    guideState = null;
    const tag = $('tl-tagline');
    if (tag) tag.textContent = tx(['ui', 'tagline']);
    const prog = readProgress();
    const ids = orderedIds();
    const doneCount = ids.filter((id) => prog[id]).length;
    const startHere = ids.find((id) => !prog[id]) || null;

    let html = '<div class="tl-head">'
      + '<button type="button" class="tl-back" data-tl-act="leave">' + esc(tx(['ui', 'back'])) + '</button>'
      + '<h2 class="tl-title">' + esc(tx(['ui', 'title'])) + '</h2>'
      + '<span class="tl-progress">' + esc(tx(['ui', 'progress'], { done: doneCount, total: ids.length })) + '</span>'
      + '</div>'
      + '<div class="tl-bar" aria-hidden="true"><span style="width:' + (ids.length ? Math.round(doneCount * 100 / ids.length) : 0) + '%"></span></div>'
      + '<div class="tl-sections">';

    let n = 0;
    (defs.sections || []).forEach((sec) => {
      html += '<section class="tl-section">'
        + '<h3 class="tl-section-title">' + esc(tx(['sections', sec.id, 'title'])) + '</h3>'
        + '<p class="tl-section-desc">' + esc(tx(['sections', sec.id, 'desc'])) + '</p>'
        + '<div class="tl-cards">';
      (sec.lessons || []).forEach((id) => {
        const def = lessonDef(id);
        if (!def) return;
        n++;
        const isDone = !!prog[id];
        const isGuide = def.kind === 'guide';
        const cta = isGuide
          ? tx(['ui', isDone ? 'reread' : 'read'])
          : tx(['ui', isDone ? 'replay' : 'start']);
        html += '<button type="button" class="tl-card' + (isDone ? ' is-done' : '') + (id === startHere ? ' is-next' : '') + '"'
          + ' data-tl-act="start" data-tl-id="' + esc(id) + '">'
          + '<span class="tl-card-num" aria-hidden="true">' + (isDone ? '✓' : n) + '</span>'
          + '<span class="tl-card-main">'
          + '<span class="tl-card-title">' + esc(tx(['lessons', id, 'title']))
          + (id === startHere ? ' <span class="tl-badge">' + esc(tx(['ui', 'startHere'])) + '</span>' : '')
          + '</span>'
          + '<span class="tl-card-desc">' + esc(tx(['lessons', id, 'desc'])) + '</span>'
          + '<span class="tl-card-meta">'
          + '<span class="tl-chip ' + (isGuide ? 'tl-chip-read' : 'tl-chip-play') + '">' + esc(tx(['ui', isGuide ? 'kindRead' : 'kindPlay'])) + '</span>'
          + '<span class="tl-chip">' + esc(tx(['ui', 'minutes'], { n: def.minutes || 3 })) + '</span>'
          + (isDone ? '<span class="tl-chip tl-chip-done">' + esc(tx(['ui', 'done'])) + '</span>' : '')
          + '</span>'
          + '</span>'
          + '<span class="tl-card-cta">' + esc(cta) + '</span>'
          + '</button>';
      });
      html += '</div></section>';
    });
    html += '</div>';
    root.innerHTML = html;
    root.scrollTop = 0;
  }

  // ── Guide pictures (tutorial_lessons.json "figures": cards, cost chips, icons) ──

  function catalogCard(no) {
    const all = G()?.allCards;
    if (!all || !no) return null;
    const ascii = String(no).replace(/＋/g, '+');
    return all[no] || all[ascii] || all[ascii.replace(/\+/g, '＋')] || null;
  }

  function figCardName(no) {
    const c = catalogCard(no);
    if (!c) return '';
    let name = '';
    try { if (typeof global.cardLocaleName === 'function') name = global.cardLocaleName(c) || ''; } catch (e) { /* fall back */ }
    return name || c.name_en || c.name || '';
  }

  function figCard(no, badge, withName) {
    const src = typeof global.cachedCardImgUrl === 'function'
      ? global.cachedCardImgUrl(no, 256)
      : './cardimg.php?card_no=' + encodeURIComponent(no) + '&w=256';
    const name = figCardName(no);
    const c = catalogCard(no);
    let badgeHtml = '';
    if (badge === 'points' && c && Number(c.loveca_point) > 0) {
      badgeHtml = '<span class="tl-fig-badge">' + esc(String(c.loveca_point)) + '</span>';
    }
    return '<button type="button" class="tl-fig-card" data-tl-act="card" data-tl-card="' + esc(no) + '"'
      + (name ? ' aria-label="' + esc(name) + '"' : '') + '>'
      + '<span class="tl-fig-card-face"><img src="' + esc(src) + '" alt="" loading="lazy" decoding="async">' + badgeHtml + '</span>'
      + (withName ? '<span class="tl-fig-card-name">' + esc(name) + '</span>' : '')
      + '</button>';
  }

  /** [[4],[9],[15]] reads "4 → 9 → 15"; [[2,2],[7]] reads "2 + 2 → 7". */
  function figChips(blk) {
    const icon = blk.icon ? '<img src="' + esc(blk.icon) + '" alt="">' : '';
    return '<span class="tl-chips">' + blk.chips.map((grp) => (Array.isArray(grp) ? grp : [grp])
      .map((n) => '<span class="tl-cost">' + icon + esc(String(n)) + '</span>').join('<span class="tl-chips-op">+</span>'))
      .join('<span class="tl-chips-op">→</span>') + '</span>';
  }

  function figDeck(parts) {
    const [members, lives, energy] = parts.map((n) => Number(n) || 0);
    return '<div class="tl-fig tl-fig-deck" aria-hidden="true">'
      + '<span class="tl-deck-main">'
      + '<span class="tl-deck-seg tl-deck-m" style="flex:' + members + '">' + members + '</span>'
      + '<span class="tl-deck-seg tl-deck-l" style="flex:' + lives + '">' + lives + '</span>'
      + '</span>'
      + '<span class="tl-deck-seg tl-deck-e"><img src="icons/icon_energy.png" alt="">' + energy + '</span>'
      + '</div>';
  }

  let catalogWait = null;
  /** Card names, point badges and the tap-to-read view need the catalog; load it once if the page opened first. */
  function ensureCatalogForFigures() {
    const all = G()?.allCards;
    if (all && Object.keys(all).length) return;
    if (catalogWait || typeof global.loadCards !== 'function') return;
    catalogWait = Promise.resolve().then(() => global.loadCards()).catch(() => {}).then(() => {
      catalogWait = null;
      const loaded = G()?.allCards;
      if (guideState && loaded && Object.keys(loaded).length && $('screen-tutorials')?.classList.contains('active')) {
        const top = $('tl-root')?.scrollTop || 0;
        renderGuide();
        if ($('tl-root')) $('tl-root').scrollTop = top;
      }
    });
  }

  function openFigureCard(no) {
    const c = catalogCard(no);
    if (!c || typeof global.showCatalogCard !== 'function') return;
    global.showCatalogCard(c);
  }

  function renderGuide() {
    const root = $('tl-root');
    if (!root || !guideState) return;
    const { id, page } = guideState;
    const pages = tx(['lessons', id, 'pages']) || [];
    const total = pages.length;
    const pg = pages[page] || { title: '', body: [] };
    const last = page >= total - 1;

    const fig = (lessonDef(id)?.figures || [])[page] || null;
    let listFigs = fig && Array.isArray(fig.list) ? fig.list : null;
    let hasCards = false;
    let body = '';
    (pg.body || []).forEach((b) => {
      if (typeof b === 'string') body += '<p>' + rich(b) + '</p>';
      else if (b && Array.isArray(b.list)) {
        const figs = listFigs;
        listFigs = null; // pictures belong to the page's first list
        if (!figs) {
          body += '<ul>' + b.list.map((x) => '<li>' + rich(x) + '</li>').join('') + '</ul>';
          return;
        }
        body += '<ul class="tl-ul-fig">' + b.list.map((x, i) => {
          const f = figs[i] || null;
          if (f && f.card) {
            hasCards = true;
            return '<li class="tl-li-fig"><span class="tl-li-thumb">' + figCard(f.card, null, false) + '</span><span>' + rich(x) + '</span></li>';
          }
          if (f && f.chips) return '<li class="tl-li-chips"><span>' + rich(x) + '</span>' + figChips(f) + '</li>';
          return '<li class="tl-li-fig"><span class="tl-li-thumb"></span><span>' + rich(x) + '</span></li>';
        }).join('') + '</ul>';
      }
    });
    (fig && Array.isArray(fig.after) ? fig.after : []).forEach((blk) => {
      if (!blk) return;
      if (Array.isArray(blk.cards)) {
        hasCards = true;
        body += '<div class="tl-fig tl-fig-cards">' + blk.cards.map((no) => figCard(no, blk.badge, true)).join('') + '</div>';
      } else if (Array.isArray(blk.chips)) {
        body += '<div class="tl-fig">' + figChips(blk) + '</div>';
      } else if (Array.isArray(blk.icons)) {
        body += '<div class="tl-fig tl-fig-icons tl-fig-icons-' + esc(blk.size || 'md') + '">'
          + blk.icons.map((src) => '<img src="' + esc(src) + '" alt="" loading="lazy" decoding="async">').join('') + '</div>';
      } else if (Array.isArray(blk.deck)) {
        body += figDeck(blk.deck);
      }
    });
    if (hasCards) {
      body += '<p class="tl-fig-hint">' + esc(tx(['ui', 'cardHint'])) + '</p>';
      ensureCatalogForFigures();
    }
    if (last) {
      const outro = tx(['lessons', id, 'done']);
      if (outro) body += '<p class="tl-guide-outro">' + rich(outro) + '</p>';
    }

    let dots = '';
    for (let i = 0; i < total; i++) dots += '<span class="tl-dot' + (i === page ? ' on' : '') + '"></span>';

    root.innerHTML = '<div class="tl-head">'
      + '<button type="button" class="tl-back" data-tl-act="list">' + esc(tx(['ui', 'back'])) + '</button>'
      + '<h2 class="tl-title">' + esc(tx(['lessons', id, 'title'])) + '</h2>'
      + '<span class="tl-progress">' + esc(tx(['ui', 'page'], { n: page + 1, total })) + '</span>'
      + '</div>'
      + '<div class="tl-guide">'
      + '<img class="tl-guide-portrait" src="assets/kanon.png" alt="">'
      + '<div class="tl-guide-bubble">'
      + '<p class="tl-guide-speaker">' + esc(tx(['ui', 'speaker'])) + '</p>'
      + '<h3 class="tl-guide-title">' + esc(pg.title || '') + '</h3>'
      + '<div class="tl-guide-body">' + body + '</div>'
      + '</div>'
      + '</div>'
      + '<div class="tl-guide-nav">'
      + '<button type="button" class="tl-btn tl-btn-ghost" data-tl-act="guide-prev"' + (page <= 0 ? ' disabled' : '') + '>' + esc(tx(['ui', 'guidePrev'])) + '</button>'
      + '<span class="tl-dots" aria-hidden="true">' + dots + '</span>'
      + '<button type="button" class="tl-btn tl-btn-primary" data-tl-act="guide-next">' + esc(tx(['ui', last ? 'guideDone' : 'guideNext'])) + '</button>'
      + '</div>';
    root.scrollTop = 0;
  }

  function showPage() {
    hideResult();
    if (typeof global.showScr === 'function') global.showScr('tutorials');
    if (guideState) renderGuide();
    else renderList();
  }

  async function open() {
    fromPage = false;
    try {
      await ensureLoaded();
    } catch (e) {
      if (typeof global.toast === 'function') global.toast('Could not load tutorials', 4000);
      return;
    }
    guideState = null;
    showPage();
  }

  // ── Starting things ──────────────────────────────────

  function buildMatchDef(def) {
    const id = def.id;
    const portrait = typeof global.tcgPortraitPlayActive === 'function' && !!global.tcgPortraitPlayActive();
    return {
      id,
      retry_from: def.retry_from || null,
      // Phones use a different board layout: a step may swap its highlights or text there
      // ("portrait": {...}, pack key steps_portrait), or drop out ("portrait": {"skip": true}).
      steps: (def.steps || []).filter((s) => !(portrait && s.portrait && s.portrait.skip)).map((s) => {
        const copy = Object.assign({}, s, portrait && s.portrait ? s.portrait : null);
        delete copy.portrait;
        if (s.kind !== 'check') {
          copy.lesson_text = (portrait && tx(['lessons', id, 'steps_portrait', s.id]))
            || tx(['lessons', id, 'steps', s.id]) || '';
        }
        return copy;
      }),
    };
  }

  /** Drop the current lesson room without bouncing through the menu. */
  function teardownMatch() {
    hideResult();
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    try { if (typeof global.perfCloseSpectacle === 'function') global.perfCloseSpectacle(); } catch (e) { /* ignore */ }
    try { if (typeof global.dismissAllGameplayOverlays === 'function') global.dismissAllGameplayOverlays(); } catch (e) { /* ignore */ }
    try { if (typeof global.closeTutorialChrome === 'function') global.closeTutorialChrome(); } catch (e) { /* ignore */ }
    try { if (typeof global.clearTutorialCardPreview === 'function') global.clearTutorialCardPreview(); } catch (e) { /* ignore */ }
    try { if (typeof global.clearActiveGameSession === 'function') global.clearActiveGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.endGameSession === 'function') global.endGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.resetGameGlobalsInPlace === 'function') global.resetGameGlobalsInPlace(); } catch (e) { /* ignore */ }
    const retryBtn = $('btn-tut-retry');
    if (retryBtn) retryBtn.hidden = true;
  }

  async function startMatch(id, fromRetry) {
    if (busy) return;
    const def = lessonDef(id);
    if (!def || !global.TutorialInteractive?.bootLesson) return;
    busy = true;
    try {
      teardownMatch();
      const ok = await global.TutorialInteractive.bootLesson(buildMatchDef(def), fromRetry ? def.retry_from : null);
      if (!ok && !G()?.tutorialLesson) showPage();
    } catch (e) {
      teardownMatch();
      showPage();
      if (typeof global.toast === 'function') global.toast(tx(['ui', 'loadError']), 5000);
    } finally {
      busy = false;
    }
  }

  async function start(id) {
    try { await ensureLoaded(); } catch (e) { return; }
    const def = lessonDef(id);
    if (!def) return;
    if (def.kind === 'guide') {
      guideState = { id, page: 0 };
      showPage();
      return;
    }
    if (def.kind === 'basics') {
      fromPage = true;
      if (typeof global.startTutorial === 'function') return global.startTutorial();
      return;
    }
    return startMatch(id, false);
  }

  // ── Result card (pass / fail) ────────────────────────

  function hideResult() {
    const box = $('overlay-lesson-result');
    if (!box) return;
    box.hidden = true;
    box.classList.remove('show');
    document.body.classList.remove('tl-result-open');
    box.innerHTML = '';
  }

  function showResult(kind, id, text) {
    const box = $('overlay-lesson-result');
    if (!box) return;
    const pass = kind === 'pass';
    const nextId = pass ? nextLessonId(id) : null;
    let buttons = '';
    if (pass) {
      if (nextId) {
        buttons += '<button type="button" class="tl-btn tl-btn-primary" data-tl-act="result-next" data-tl-id="' + esc(nextId) + '">'
          + esc(tx(['ui', 'nextLesson'], { title: tx(['lessons', nextId, 'title']) })) + '</button>';
      }
      buttons += '<button type="button" class="tl-btn ' + (nextId ? 'tl-btn-ghost' : 'tl-btn-primary') + '" data-tl-act="result-list">' + esc(tx(['ui', 'toList'])) + '</button>';
    } else {
      buttons += '<button type="button" class="tl-btn tl-btn-primary" data-tl-act="result-retry" data-tl-id="' + esc(id) + '">' + esc(tx(['ui', 'retry'])) + '</button>'
        + '<button type="button" class="tl-btn tl-btn-ghost" data-tl-act="result-list">' + esc(tx(['ui', 'toList'])) + '</button>';
    }
    box.innerHTML = '<div class="tl-result-card ' + (pass ? 'is-pass' : 'is-fail') + '" role="dialog" aria-modal="true">'
      + '<img class="tl-result-portrait" src="assets/kanon.png" alt="">'
      + '<div class="tl-result-body">'
      + '<p class="tl-result-title">' + esc(tx(['ui', pass ? 'passTitle' : 'failTitle'])) + '</p>'
      + '<p class="tl-result-text">' + rich(text || '') + '</p>'
      + '<div class="tl-result-actions">' + buttons + '</div>'
      + '</div></div>';
    box.hidden = false;
    document.body.classList.add('tl-result-open');
    // Next frame so the fade-in transition runs.
    setTimeout(() => box.classList.add('show'), 20);
    const first = box.querySelector('button');
    if (first) { try { first.focus({ preventScroll: true }); } catch (e) { /* ignore */ } }
  }

  function onFail(id, reason) {
    const text = tx(['lessons', id, 'fail', reason]) || tx(['ui', 'failTitle']);
    const retryBtn = $('btn-tut-retry');
    if (retryBtn) { retryBtn.textContent = tx(['ui', 'retry']); retryBtn.hidden = false; }
    // Let the board settle for a moment so the player sees what went wrong first.
    setTimeout(() => {
      if (G()?.tutorialLesson?.id === id && G().tutorialLesson.failed) showResult('fail', id, text);
    }, 900);
  }

  function onComplete(id) {
    markDone(id);
    showResult('pass', id, tx(['lessons', id, 'done']));
  }

  /** Called by the tutorial layer whenever the step chrome refreshes. */
  /**
   * Kanon's text can be taller than her bubble (phones, longer translations). Mark the
   * bubble while there is more to scroll to, and start every new step from the top.
   */
  let hintBody = null;
  let hintStep = null;
  function syncScrollHint() {
    const body = document.querySelector('#overlay-tutorial .tut-body');
    if (!body) return;
    const more = body.scrollHeight - body.clientHeight - body.scrollTop > 6;
    body.classList.toggle('tut-more', more);
    const bar = body.closest('.tut-bar');
    bar?.classList.toggle('tut-more-below', more);
    // Prompts and card views on a phone start right below the bubble, however tall it is.
    if (bar) {
      const bottom = Math.round(bar.getBoundingClientRect().bottom);
      if (bottom > 0) document.body.style.setProperty('--tl-bubble-bottom', (bottom + 8) + 'px');
    }
  }
  function watchScrollHint() {
    const body = document.querySelector('#overlay-tutorial .tut-body');
    if (!body) return;
    if (hintBody !== body) {
      hintBody = body;
      body.addEventListener('scroll', syncScrollHint, { passive: true });
      if (typeof ResizeObserver === 'function') {
        const ro = new ResizeObserver(syncScrollHint);
        ro.observe(body);
        const text = body.querySelector('.tut-text');
        if (text) ro.observe(text);
        const bar = body.closest('.tut-bar');
        if (bar) ro.observe(bar);
      }
      global.addEventListener('resize', syncScrollHint);
    }
    const stepKey = (G()?.tutorialLesson?.id || 'basics') + ':' + (G()?.tutorialStep ?? '');
    if (hintStep !== stepKey) {
      hintStep = stepKey;
      body.scrollTop = 0;
    }
    syncScrollHint();
    setTimeout(syncScrollHint, 350);
  }

  function syncChrome() {
    watchScrollHint();
    const exitBtn = $('btn-tut-exit');
    const L = G()?.tutorialLesson;
    if (exitBtn) {
      if (L || fromPage) exitBtn.textContent = tx(['ui', 'exitLesson']) || exitBtn.textContent;
      else if (typeof global.t === 'function') exitBtn.textContent = global.t('tut.exit');
    }
    const retryBtn = $('btn-tut-retry');
    if (retryBtn) retryBtn.hidden = !(L && L.failed);
  }

  /** The beginner match reached its last line. */
  function onBasicsFinished() {
    markDone('basics');
  }

  /** After any tutorial match closes: come back here when it was started from this page. */
  function afterExit(wasLesson) {
    hideResult();
    if (!wasLesson && !fromPage) return false;
    fromPage = false;
    guideState = null;
    if (defs && enPack) showPage();
    else void open();
    return true;
  }

  // ── "Try it" flags (inspect a card, open a pile) ─────

  function noteUi(flag) {
    const L = G()?.tutorialLesson;
    if (!L || L.failed || L.done) return;
    const st = (G().tutorialData?.steps || [])[G().tutorialStep || 0];
    if (st?.goal?.type !== 'ui' || st.goal.flag !== flag) return;
    L.ui[flag] = true;
    setTimeout(() => { try { global.TutorialInteractive?.checkGoalNow?.(); } catch (e) { /* ignore */ } }, 700);
  }

  function wrapGlobal(name, flag) {
    const orig = global[name];
    if (typeof orig !== 'function' || orig._tlWrapped) return;
    const wrapped = function () {
      const out = orig.apply(this, arguments);
      try { noteUi(flag); } catch (e) { /* ignore */ }
      return out;
    };
    wrapped._tlWrapped = true;
    global[name] = wrapped;
  }

  // ── Wiring ───────────────────────────────────────────

  function onClick(ev) {
    const btn = ev.target.closest?.('[data-tl-act]');
    if (!btn) return;
    const act = btn.getAttribute('data-tl-act');
    const id = btn.getAttribute('data-tl-id');
    switch (act) {
      case 'leave': leavePage(); break;
      case 'list': guideState = null; renderList(); break;
      case 'start': void start(id); break;
      case 'card': openFigureCard(btn.getAttribute('data-tl-card')); break;
      case 'guide-prev':
        if (guideState && guideState.page > 0) { guideState.page--; renderGuide(); }
        break;
      case 'guide-next': {
        if (!guideState) break;
        const pages = tx(['lessons', guideState.id, 'pages']) || [];
        if (guideState.page < pages.length - 1) { guideState.page++; renderGuide(); }
        else { markDone(guideState.id); guideState = null; renderList(); }
        break;
      }
      case 'result-retry': void startMatch(id, true); break;
      case 'result-next':
        teardownMatch();
        void start(id).then(() => { if (!G()?.tutorialLesson && !guideState) showPage(); });
        break;
      case 'result-list':
        teardownMatch();
        showPage();
        break;
      default: break;
    }
  }

  function init() {
    $('tl-root')?.addEventListener('click', onClick);
    $('overlay-lesson-result')?.addEventListener('click', onClick);
    $('btn-tut-retry')?.addEventListener('click', () => {
      const L = G()?.tutorialLesson;
      if (L) void startMatch(L.id, true);
    });
    wrapGlobal('showCard', 'card_inspected');
    wrapGlobal('viewZone', 'zone_viewed');
    try {
      global.LLTCG_I18N?.onLocaleChange?.(() => {
        if (!$('screen-tutorials')?.classList.contains('active')) { packLocale = null; return; }
        packLocale = null;
        ensureLoaded().then(() => { if (guideState) renderGuide(); else renderList(); }).catch(() => {});
      });
    } catch (e) { /* ignore */ }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  global.TutorialLessons = {
    open,
    start,
    onFail,
    onComplete,
    onBasicsFinished,
    afterExit,
    syncChrome,
    markDone,
    doneIds,
    isOpen: () => !!$('screen-tutorials')?.classList.contains('active'),
  };
})(typeof window !== 'undefined' ? window : globalThis);
