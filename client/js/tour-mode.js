/**
 * Live Tour: a five-stop run against the CPU with one deck that changes between stops.
 *
 * The server owns the run (plan, results, deck, Coins). This module shows the run view that
 * every Tour action returns and starts each stop's match from it; it never reports a result.
 * Every word shown to the player lives in tour_<locale>.json.
 *
 * Nothing about a run is kept on window.G: that object is wiped between matches. The run is
 * found again after a reload through the small pointer in localStorage (POINTER_KEY).
 */
(function (global) {
  'use strict';

  const PACK_VERSION = 1;
  const POINTER_KEY = 'lltcg_tour_v1';
  /** Finished runs this device has left while their Coins were still on the way. */
  const OWED_KEY = 'lltcg_tour_owed_v1';
  const OWED_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
  const ACTIVE_GAME_KEY = 'tcg_active_game';
  const CPU_DIFF_KEY = 'tcg_cpu_difficulty';
  const STATE_FRESH_MS = 30000;
  /** The board forgets a saved match after six hours; so does the check below. */
  const ACTIVE_GAME_MAX_AGE_MS = 6 * 60 * 60 * 1000;

  // <tour-seed-helpers>
  // Twins of tourSeedNormalize / tourSeedDecode (src/Game/Tour/TourSeed.php). Keep both in step.
  const SEED_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
  const SEED_WEIGHTS = [3, 5, 7, 11, 13, 17, 19];
  const SEED_STARTERS = ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'];

  /** Uppercase, drop everything that is not A-Z or 0-9, then read the look-alikes O, I, L, U as 0, 1, 1, V. */
  function seedNormalize(raw) {
    return String(raw == null ? '' : raw)
      .replace(/[a-z]/g, function (ch) { return ch.toUpperCase(); })
      .replace(/[^A-Z0-9]/g, '')
      .replace(/O/g, '0')
      .replace(/[IL]/g, '1')
      .replace(/U/g, 'V');
  }

  /** Check character for the first seven characters of a code. */
  function seedChecksum(first7) {
    let sum = 0;
    for (let i = 0; i < 7; i++) sum += SEED_WEIGHTS[i] * SEED_ALPHABET.indexOf(first7.charAt(i));
    return SEED_ALPHABET.charAt(sum % 32);
  }

  /** { ok: true, code, starter } for a playable code, otherwise { ok: false, reason } with the server's failure code. */
  function seedCheck(raw) {
    const code = seedNormalize(raw);
    if (code.length !== 8) return { ok: false, reason: 'seed_invalid' };
    for (let i = 0; i < 8; i++) {
      if (SEED_ALPHABET.indexOf(code.charAt(i)) < 0) return { ok: false, reason: 'seed_invalid' };
    }
    if (code.charAt(0) === '0') return { ok: false, reason: 'seed_invalid' };
    if (code.charAt(0) !== '1') return { ok: false, reason: 'seed_version' };
    if (seedChecksum(code.slice(0, 7)) !== code.charAt(7)) return { ok: false, reason: 'seed_checksum' };
    // The deck index is the top 3 bits of the 30-bit payload, so the top 3 bits of the second character.
    const deckIndex = SEED_ALPHABET.indexOf(code.charAt(1)) >> 2;
    if (deckIndex >= SEED_STARTERS.length) return { ok: false, reason: 'seed_invalid' };
    return { ok: true, code: code, starter: SEED_STARTERS[deckIndex] };
  }

  /** "1C15NM77" reads "1C15-NM77". Shorter input is returned normalised, without the dash. */
  function seedFormat(code) {
    const c = seedNormalize(code).slice(0, 8);
    return c.length > 4 ? c.slice(0, 4) + '-' + c.slice(4) : c;
  }
  // </tour-seed-helpers>

  // ── State ────────────────────────────────────────────

  let enPack = null;
  let pack = null;
  let packLocale = null;
  let loading = null;

  /** { run_id, run_token, seed, room_id, prev_cpu_diff, room_cpu_diff, void_seen, saved_at } */
  let pointer = null;
  /** The last run view the server sent for the pointer's run. */
  let run = null;
  let view = 'home';
  let lastRendered = null;
  let busy = false;
  let opening = false;
  let stateFetch = null;
  let owedBusy = false;
  let errorTries = 0;
  let stateAuth = '';
  let sheetOpener = '';
  let confirmOpener = null;
  let resultPackTimer = null;
  let finishIdleTicks = 0;
  let finishQuietTicks = 0;
  let lastStateAt = 0;
  let pendingCode = '';
  let setupUi = { starter: null, code: '', check: null, serverCode: '' };
  let draftUi = null;
  let freshIn = null;
  let sheetKind = null;
  let confirmYes = null;
  let result = null;
  let resultSeq = 0;
  let pillTimer = null;
  let summaryTimer = null;
  let summaryPolls = { runId: null, n: 0 };
  let coinsSyncedFor = null;
  let catalogWait = null;
  let catalogFailed = false;
  let autoOpenTimer = null;

  const $ = (id) => document.getElementById(id);
  const G = () => global.G;

  function locale() {
    try { return global.LLTCG_I18N?.getLocale?.() || 'en'; } catch (e) { return 'en'; }
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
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
    if (typeof v !== 'string') v = dig(enPack, path);
    if (typeof v !== 'string') return '';
    if (vars) Object.keys(vars).forEach((k) => { v = v.split('{' + k + '}').join(String(vars[k])); });
    return v;
  }

  async function fetchJson(url) {
    const r = await fetch(url, { cache: 'no-cache' });
    if (!r.ok) throw new Error('HTTP ' + r.status);
    return r.json();
  }

  function leafPaths(obj, prefix, out) {
    Object.keys(obj || {}).forEach((k) => {
      const v = obj[k];
      if (v && typeof v === 'object') leafPaths(v, prefix + k + '.', out);
      else out.push(prefix + k);
    });
    return out;
  }

  function debugOn() {
    try { return document.body.classList.contains('tcg-debug-on'); } catch (e) { return false; }
  }

  async function ensureLoaded() {
    const loc = locale();
    if (enPack && packLocale === loc) return;
    if (loading) { await loading; if (packLocale === locale()) return; }
    loading = (async () => {
      if (!enPack) enPack = await fetchJson('./tour_en.json?v=' + PACK_VERSION);
      if (loc === 'en') {
        pack = enPack;
      } else {
        try {
          pack = await fetchJson('./tour_' + loc + '.json?v=' + PACK_VERSION);
        } catch (e) {
          pack = enPack;
        }
        if (debugOn() && pack !== enPack) {
          // tx() shows English for a missing key, so say which ones the pack still needs.
          const missing = leafPaths(enPack, '', []).filter((p) => typeof dig(pack, p.split('.')) !== 'string');
          if (missing.length) console.warn('[tour] tour_' + loc + '.json is missing ' + missing.length + ' key(s):', missing.join(', '));
        }
      }
      packLocale = loc;
    })();
    try { await loading; } finally { loading = null; }
  }

  function packReady() {
    return !!enPack;
  }

  function notify(msg, ms) {
    if (msg && typeof global.toast === 'function') global.toast(msg, ms || 3200);
  }

  function notifyOk(msg, ms) {
    if (!msg) return;
    if (typeof global.toastSuccess === 'function') global.toastSuccess(msg, ms || 2600);
    else notify(msg, ms);
  }

  function tourActive() {
    return !!$('screen-tour')?.classList.contains('active');
  }

  function signedIn() {
    return !!(global.A && global.A.profile);
  }

  /** Which login this page has right now ('' for a guest). Only compared, never sent. */
  function authKey() {
    const u = global.A && global.A.user;
    return u ? String(u.id || u.username || '1') : '';
  }

  function playerName() {
    const typed = String($('inp-name')?.value || '').trim();
    if (typed) return typed;
    const user = global.A && global.A.user && global.A.user.username;
    if (user) return String(user);
    try { if (typeof global.defaultPlayerName === 'function') return global.defaultPlayerName(1); } catch (e) { /* fall through */ }
    return '';
  }

  // ── Pointer (the only thing kept between page loads) ──

  function readPointer() {
    try {
      const raw = JSON.parse(localStorage.getItem(POINTER_KEY) || 'null');
      if (raw && typeof raw === 'object' && raw.run_id && raw.run_token) return raw;
    } catch (e) { /* private mode or damaged entry */ }
    return null;
  }

  /** The run id the stored entry names right now ('' when there is none). Another tab may have changed it. */
  function storedRunId() {
    const stored = readPointer();
    return stored ? String(stored.run_id) : '';
  }

  /**
   * Write this tab's run to the device. When another tab has started a different Tour since, the
   * stored entry is theirs and is left alone (isNew: this tab is the one starting a Tour).
   */
  function savePointer(isNew) {
    if (!pointer) return;
    if (!isNew) {
      const other = storedRunId();
      if (other && other !== String(pointer.run_id)) return;
    }
    pointer.saved_at = Date.now();
    try { localStorage.setItem(POINTER_KEY, JSON.stringify(pointer)); } catch (e) { /* private mode */ }
  }

  /** Forget the run on this device. The run itself stays on the server. */
  function dropRun() {
    restoreCpuDifficulty();
    const mine = pointer ? String(pointer.run_id) : '';
    pointer = null;
    run = null;
    draftUi = null;
    freshIn = null;
    // Only this tab's own run is removed: another tab may have started a new Tour in the meantime.
    if (mine) {
      const other = storedRunId();
      if (!other || other === mine) {
        try { localStorage.removeItem(POINTER_KEY); } catch (e) { /* private mode */ }
      }
    }
    stopPillWatch();
    syncHubTiles();
  }

  /** Another tab changed the stored run: follow it, unless this tab is in the middle of a stop. */
  function onStorage(ev) {
    if (ev && ev.key != null && ev.key !== POINTER_KEY) return;
    const next = readPointer();
    const mine = pointer ? String(pointer.run_id) : '';
    const theirs = next ? String(next.run_id) : '';
    if (mine === theirs || busy || opening || result) return;
    const g = G();
    if (pointer && pointer.room_id && g && String(g.roomId || '').toUpperCase() === String(pointer.room_id).toUpperCase()) return;
    noteOwed();
    clearSummaryTimer();
    closeSheet();
    closeConfirm();
    stopPillWatch();
    pointer = next;
    run = null;
    draftUi = null;
    freshIn = null;
    syncHubTiles();
    if (tourActive()) void open();
    else if (pointer) void resumeQuiet();
  }

  /**
   * A Tour room saves its own CPU difficulty as the player's lobby choice (the board does that
   * for every CPU room). Put the player's choice back once the room is behind us, unless they
   * picked something else in the meantime.
   */
  function restoreCpuDifficulty() {
    if (!pointer || pointer.prev_cpu_diff == null) return;
    const prev = String(pointer.prev_cpu_diff);
    const mine = pointer.room_cpu_diff ? String(pointer.room_cpu_diff) : '';
    pointer.prev_cpu_diff = null;
    pointer.room_cpu_diff = null;
    savePointer();
    let cur = null;
    try { cur = localStorage.getItem(CPU_DIFF_KEY); } catch (e) { return; }
    if (mine && cur !== mine) return;
    try {
      if (prev) localStorage.setItem(CPU_DIFF_KEY, prev);
      else localStorage.removeItem(CPU_DIFF_KEY);
    } catch (e) { /* private mode */ }
    const g = G();
    if (g && !g.roomId && typeof global.setCpuDifficulty === 'function') {
      try { global.setCpuDifficulty(prev || 'easy', { persist: false }); } catch (e) { /* ignore */ }
    }
  }

  function savedSessionIsFor(roomId) {
    const want = String(roomId || '').toUpperCase();
    if (!want) return false;
    const stores = [];
    try { stores.push(sessionStorage.getItem(ACTIVE_GAME_KEY)); } catch (e) { /* ignore */ }
    try { stores.push(localStorage.getItem(ACTIVE_GAME_KEY)); } catch (e) { /* ignore */ }
    return stores.some((raw) => {
      if (!raw) return false;
      try {
        const saved = JSON.parse(raw);
        if (String(saved.roomId || '').toUpperCase() !== want) return false;
        return !saved.savedAt || Date.now() - Number(saved.savedAt) < ACTIVE_GAME_MAX_AGE_MS;
      } catch (e) { return false; }
    });
  }

  // ── Server calls ─────────────────────────────────────

  /**
   * One Tour action. Resolves { ok, code, data } and never throws. The run secret travels as
   * run_token: the shared request helper fills the usual secret field with the login.
   */
  async function call(action, body) {
    const payload = Object.assign({}, body || {});
    const isNew = action === 'tour_new';
    if (!isNew) {
      if (!pointer) return { ok: false, code: 'run_not_found', data: null };
      payload.run_id = pointer.run_id;
      payload.run_token = pointer.run_token;
    }
    const sentFor = pointer ? pointer.run_id : null;
    let d = null;
    try {
      if (typeof global.apiPost !== 'function') throw new Error('api client missing');
      d = await global.apiPost(action, payload, { silent: true });
    } catch (e) {
      const status = Number(e && e.httpStatus) || 0;
      return { ok: false, code: status === 429 ? 'busy' : 'network', data: null };
    }
    if (!d || typeof d !== 'object') return { ok: false, code: 'generic', data: null };
    if (!isNew) {
      // An answer for a run this device has left since (new Tour started meanwhile) is dropped.
      if (!pointer || pointer.run_id !== sentFor) return { ok: false, code: 'stale', data: null };
      if (d.run && typeof d.run === 'object') adoptRun(d.run);
    }
    if (d.success !== true) return { ok: false, code: String(d.code || 'generic'), data: d };
    return { ok: true, code: '', data: d };
  }

  function adoptRun(next) {
    if (!next || typeof next !== 'object' || !pointer) return;
    if (String(next.run_id || '') !== String(pointer.run_id)) return;
    run = next;
    lastStateAt = Date.now();
    stateAuth = authKey();
    errorTries = 0;
    if (next.seed && pointer.seed !== next.seed) { pointer.seed = next.seed; savePointer(); }
    noteVoided();
    syncHubTiles();
  }

  /** The room behind a stop was lost: say once that the stop starts over. */
  function noteVoided() {
    if (!run || !pointer) return;
    const lr = run.last_result;
    const key = run.stop + ':' + run.attempt;
    if (lr && lr.voided && run.status === 'active') {
      if (pointer.void_seen === key) return;
      pointer.void_seen = key;
      savePointer();
      if (!result && packReady()) notify(tx(['route', 'restarted']), 5200);
    } else if (pointer.void_seen && pointer.void_seen !== key) {
      pointer.void_seen = null;
      savePointer();
    }
  }

  /** Ask the server where the run stands. Resolves true when a run view arrived. */
  function refreshState() {
    if (!pointer) return Promise.resolve(false);
    if (stateFetch) return stateFetch;
    stateFetch = (async () => {
      const res = await call('tour_state', {});
      if (res.ok) return true;
      if (res.code === 'run_not_found') dropRun();
      return false;
    })();
    const mine = stateFetch;
    const done = () => { if (stateFetch === mine) stateFetch = null; };
    mine.then(done, done);
    return mine;
  }

  function failText(code) {
    switch (code) {
      case 'run_not_found': return tx(['error', 'runMissing']);
      case 'run_over': return tx(['error', 'runOver']);
      case 'stage_mismatch':
      case 'stop_settled':
      case 'stop_in_progress':
        return tx(['error', 'stageMismatch']);
      case 'deck_required': return tx(['error', 'deck']);
      case 'seed_version': return tx(['setup', 'seedVersion']);
      case 'seed_invalid':
      case 'seed_checksum':
        return tx(['setup', 'seedBad']);
      case 'room_busy': return tx(['error', 'roomBusy']);
      case 'tour_unavailable': return tx(['error', 'tourUnavailable']);
      case 'network': return tx(['error', 'network']);
      case 'busy': return tx(['error', 'busy']);
      default: return tx(['error', 'generic']);
    }
  }

  /** After a failed action: say why, bring the run view up to date, and show the screen that fits it. */
  async function recover(res) {
    const code = res.code;
    if (code === 'stale') return;
    notify(failText(code), 4200);
    if (code === 'run_not_found') {
      dropRun();
    } else if (code !== 'network' && code !== 'busy' && !(res.data && res.data.run)) {
      await refreshState();
    }
    if (tourActive()) showRunView();
  }

  // ── Cards ────────────────────────────────────────────

  function catalogLoaded() {
    const all = G()?.allCards;
    return !!(all && Object.keys(all).length);
  }

  function cardOf(no) {
    const all = G()?.allCards;
    if (!all || !no) return null;
    const ascii = String(no).replace(/＋/g, '+');
    return all[no] || all[ascii] || all[ascii.replace(/\+/g, '＋')] || null;
  }

  function cardName(no) {
    const c = cardOf(no);
    if (!c) return String(no || '');
    let name = '';
    try { name = global.LLTCG_I18N?.cardLocaleName?.(c) || ''; } catch (e) { /* fall back */ }
    return name || c.name_en || c.name || String(no);
  }

  function cardIsLive(no) {
    const c = cardOf(no);
    return !!c && (c.card_type === 'ライブ' || c.card_type_en === 'Live');
  }

  function cardIsMember(no) {
    const c = cardOf(no);
    return !!c && (c.card_type === 'メンバー' || c.card_type_en === 'Member');
  }

  /** Names, card types and the tap-to-read view need the catalog. Resolves true once it is there. */
  async function ensureCatalog() {
    if (catalogLoaded()) return true;
    if (typeof global.loadCards !== 'function') return false;
    if (!catalogWait) {
      catalogWait = Promise.resolve().then(() => global.loadCards()).catch(() => {}).then(() => { catalogWait = null; });
    }
    await catalogWait;
    catalogFailed = !catalogLoaded();
    return !catalogFailed;
  }

  /** Paint now with what is known; paint again when the catalog arrives while the same screen is up. */
  function wantCatalog() {
    if (catalogLoaded() || catalogFailed) return;
    const at = view;
    void ensureCatalog().then((ok) => {
      if (ok && tourActive() && view === at) render();
      if (ok && sheetKind) renderSheet();
    });
  }

  function deckName(key, fallback) {
    const deck = G()?.starterDecks?.[key];
    try {
      if (deck && global.LLTCG_I18N?.deckLocaleName) {
        const n = global.LLTCG_I18N.deckLocaleName(deck, key);
        if (n) return n;
      }
      const path = 'deck.starters.' + key;
      const mapped = global.LLTCG_I18N?.t?.(path);
      if (mapped && mapped !== path) return mapped;
    } catch (e) { /* fall through */ }
    // No translated name: the catalog's own name reads better than the deck's internal key.
    if (deck && (deck.name_en || deck.name)) return String(deck.name_en || deck.name).trim();
    return fallback || String(key || '');
  }

  /** The face shown on a starter tile: that deck's highest-cost Member. */
  function starterCover(key) {
    const deck = G()?.starterDecks?.[key];
    let best = null;
    let bestCost = -1;
    (deck && deck.main_deck || []).forEach((no) => {
      if (!cardIsMember(no)) return;
      const cost = Number(cardOf(no).cost) || 0;
      if (cost > bestCost) { best = no; bestCost = cost; }
    });
    return best;
  }

  function faceHtml(no) {
    if (!no) return '<span class="tour-face tour-face--empty" aria-hidden="true"></span>';
    const src = typeof global.cachedCardImgUrl === 'function'
      ? global.cachedCardImgUrl(no, 256)
      : './cardimg.php?card_no=' + encodeURIComponent(no) + '&w=256';
    return '<span class="tour-face' + (cardIsLive(no) ? ' is-live' : '') + '" data-tour-no="' + esc(no) + '">'
      + '<img src="' + esc(src) + '" alt="" loading="lazy" decoding="async"></span>';
  }

  /** A card face that opens the card's details. */
  function cardBtnHtml(no, opts) {
    const o = opts || {};
    const name = cardName(no);
    return '<button type="button" class="tour-cardbtn' + (o.cls ? ' ' + o.cls : '') + '" data-tour-act="card" data-tour-card="' + esc(no) + '"'
      + ' aria-label="' + esc(tx(['draft', 'details']) + ': ' + name) + '">'
      + faceHtml(no)
      + (o.badge ? '<span class="tour-badge">' + esc(o.badge) + '</span>' : '')
      + (o.count > 1 ? '<span class="tour-count" aria-hidden="true">×' + o.count + '</span>' : '')
      + (o.withName ? '<span class="tour-cardname">' + esc(name) + '</span>' : '')
      + '</button>';
  }

  function openCard(no) {
    const c = cardOf(no);
    if (!c) { wantCatalog(); return; }
    if (typeof global.showCatalogCard === 'function') global.showCatalogCard(c);
  }

  /** Lives are printed sideways: let a face whose picture turned out wide lie down. A failed picture shows the name. */
  function onImgLoad(ev) {
    const img = ev.target;
    if (!img || img.tagName !== 'IMG') return;
    const face = img.closest?.('.tour-face');
    if (face && img.naturalWidth > img.naturalHeight * 1.1) {
      face.classList.add('is-live');
      face.closest('.tour-offer')?.classList.add('is-live');
    }
  }

  function onImgError(ev) {
    const img = ev.target;
    if (!img || img.tagName !== 'IMG') return;
    const face = img.closest?.('.tour-face');
    if (!face) return;
    const no = face.getAttribute('data-tour-no');
    if (no && !img.dataset.tourRetry) {
      img.dataset.tourRetry = '1';
      img.src = './cardimg.php?card_no=' + encodeURIComponent(no) + '&w=256';
      return;
    }
    const label = document.createElement('span');
    label.className = 'tour-face-fallback';
    label.textContent = cardName(face.getAttribute('data-tour-no'));
    img.replaceWith(label);
  }

  // ── Shared markup ────────────────────────────────────

  function headHtml(title, backAct, backLabel) {
    return '<div class="tour-head">'
      + '<button type="button" class="tour-back" data-tour-act="' + backAct + '" aria-label="' + esc(backLabel) + '">'
      + '<span aria-hidden="true">‹</span></button>'
      + '<h2 class="tour-title" tabindex="-1">' + esc(title) + '</h2>'
      + '</div>';
  }

  function btnHtml(label, act, kind, extra) {
    return '<button type="button" class="tl-btn ' + (kind === 'ghost' ? 'tl-btn-ghost' : 'tl-btn-primary') + ' tour-btn"'
      + ' data-tour-act="' + act + '" data-tour-lock' + (extra || '') + '>' + esc(label) + '</button>';
  }

  function heartsHtml(n, max, losing) {
    const have = Math.max(0, Number(n) || 0);
    const cap = Math.max(have, Number(max) || 0);
    let h = '<span class="tour-hearts" role="img" aria-label="' + esc(tx(['route', 'staminaAria'], { n: have, max: cap })) + '">';
    for (let i = 0; i < cap; i++) {
      h += '<span class="tour-heart' + (i < have ? ' is-on' : '') + (losing && i === have ? ' is-losing' : '') + '" aria-hidden="true"></span>';
    }
    return h + '</span>';
  }

  function canShare() {
    return typeof navigator !== 'undefined' && typeof navigator.share === 'function';
  }

  function codeHtml() {
    const code = run.seed_display || seedFormat(run.seed);
    return '<div class="tour-code">'
      + '<span class="tour-label">' + esc(tx(['route', 'seed'])) + '</span>'
      + '<span class="tour-code-row">'
      + '<button type="button" class="tour-chip-btn tour-chip-code" data-tour-act="copy">'
      + '<span class="tour-code-text">' + esc(code) + '</span>'
      + '<span class="tour-code-copy">' + esc(tx(['route', 'copy'])) + '</span></button>'
      + (canShare() ? '<button type="button" class="tour-chip-btn" data-tour-act="share">' + esc(tx(['route', 'share'])) + '</button>' : '')
      + '</span></div>';
  }

  function stopNumber(r) {
    const total = Number(r.total) || 5;
    return Math.min(total, (Number(r.stop) || 0) + 1 + (r.stage === 'draft' ? 1 : 0));
  }

  function currentStop() {
    return (run && run.stops || []).find((s) => s && s.state === 'current') || null;
  }

  function stopsWon() {
    return (run && run.stops || []).filter((s) => s && s.state === 'won').length;
  }

  function stopDetailHtml(st) {
    const kind = String(st.kind || '');
    let h = '<div class="tour-stop-detail">';
    const stakes = tx(['stakes', kind]);
    if (stakes) h += '<p class="tour-stakes">' + esc(stakes) + '</p>';
    if (kind === 'boss') {
      h += '<p class="tour-note">' + esc(tx(['stakes', 'bossRetry']));
      const lost = Number(st.attempts_lost) || 0;
      if (lost > 0) h += ' <span class="tour-chip">' + esc(tx(['route', 'attempt'], { n: lost + 1 })) + '</span>';
      h += '</p>';
    }
    h += '<ul class="tour-rewards">'
      + '<li class="is-win">' + esc(kind === 'boss' ? tx(['reward', 'winBoss']) : tx(['reward', 'win'])) + '</li>'
      + '<li class="is-lose">' + esc(tx(['reward', 'lose'])) + '</li>'
      + '</ul>';
    const opp = st.opp;
    if (opp && typeof opp === 'object') {
      const tier = String(st.cpu_difficulty || '');
      h += '<p class="tour-opp"><span class="tour-label">' + esc(tx(['route', 'opponent'])) + '</span>'
        + '<span class="tour-opp-name">' + esc(deckName(opp.starter, opp.deck_label)) + '</span>'
        + (tier ? '<span class="tour-chip">' + esc(tx(['difficulty', tier]) || tier) + '</span>' : '')
        + '</p>';
    }
    if (st.boss && st.boss.stage_card) {
      h += '<p class="tour-label">' + esc(tx(['route', 'bossStage'])) + '</p>'
        + '<div class="tour-faces">' + cardBtnHtml(st.boss.stage_card, { withName: true }) + '</div>';
    }
    if (st.encore && st.encore.live) {
      h += '<p class="tour-label">' + esc(tx(['route', 'encoreLive'])) + '</p>'
        + '<div class="tour-faces">' + cardBtnHtml(st.encore.live, { withName: true }) + '</div>';
    }
    const aces = opp && Array.isArray(opp.aces) ? opp.aces.filter(Boolean) : [];
    if (aces.length) {
      h += '<p class="tour-label">' + esc(tx(['route', 'watchFor'])) + '</p>'
        + '<div class="tour-faces">' + aces.map((no) => cardBtnHtml(no)).join('') + '</div>';
    }
    return h + '</div>';
  }

  function stopsHtml(expand) {
    let h = '<ol class="tour-stops">';
    (run.stops || []).forEach((st) => {
      if (!st) return;
      const n = (Number(st.index) || 0) + 1;
      const state = String(st.state || 'locked');
      const open = state === 'current' && !!run.room;
      let mark = String(n);
      let label = tx(['route', 'stateLocked']);
      if (state === 'won') { mark = '✓'; label = tx(['route', 'stateWon']); }
      else if (state === 'lost') { mark = '✕'; label = tx(['route', 'stateLost']); }
      else if (state === 'current') label = open ? tx(['route', 'stateLive']) : tx(['route', 'stateCurrent']);
      h += '<li class="tour-stop is-' + esc(state) + '"' + (state === 'current' ? ' aria-current="step"' : '') + '>'
        + '<span class="tour-stop-mark" aria-hidden="true">' + esc(mark) + '</span>'
        + '<div class="tour-stop-body">'
        + '<p class="tour-stop-head">'
        + '<span class="tour-stop-venue">' + esc(tx(['venue', String(st.venue || '')]) || tx(['route', 'stop'], { n })) + '</span>'
        + '<span class="tour-stop-num">' + esc(tx(['route', 'stop'], { n })) + '</span>'
        + '<span class="tour-stop-state">' + esc(label) + '</span>'
        + '</p>'
        + (expand && state === 'current' ? stopDetailHtml(st) : '')
        + '</div></li>';
    });
    return h + '</ol>';
  }

  // ── Screens ──────────────────────────────────────────

  function renderLoading() {
    return '<div class="tour-view tour-view--wait">'
      + headHtml(tx(['title']), 'leave', tx(['home', 'back']))
      + '<div class="tour-wait" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
      + '<span>' + esc(tx(['common', 'loading'])) + '</span></div>'
      + '</div>';
  }

  function renderError() {
    return '<div class="tour-view tour-view--wait">'
      + headHtml(tx(['title']), 'leave', tx(['home', 'back']))
      + '<div class="tour-wait" role="alert"><p>' + esc(tx(['error', 'network'])) + '</p></div>'
      + '<div class="tour-bar tour-bar--stack">' + btnHtml(tx(['common', 'retry']), 'reload', 'primary')
      // The saved Tour keeps failing to load: offer the way out to a new one.
      + (errorTries >= 2 && pointer ? btnHtml(tx(['error', 'startNew']), 'forget-run', 'ghost') : '')
      + '</div>'
      + '</div>';
  }

  function renderHome() {
    return '<div class="tour-view tour-view--home">'
      + headHtml(tx(['title']), 'leave', tx(['home', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['tagline'])) + '</p>'
      + '<section class="tour-card">'
      + '<h3 class="tour-h3">' + esc(tx(['home', 'howTitle'])) + '</h3>'
      + '<ol class="tour-how">'
      + '<li>' + esc(tx(['home', 'how1'])) + '</li>'
      + '<li>' + esc(tx(['home', 'how2'])) + '</li>'
      + '<li>' + esc(tx(['home', 'how3'])) + '</li>'
      + '</ol></section>'
      + (signedIn() ? '' : '<p class="tour-note">' + esc(tx(['home', 'guestNote'])) + '</p>')
      + '<div class="tour-bar">' + btnHtml(tx(['home', 'start']), 'to-setup', 'primary') + '</div>'
      + '</div>';
  }

  function startSetup(code) {
    const raw = String(code || '');
    setupUi = { starter: setupUi.starter || null, code: raw, check: seedNormalize(raw) ? seedCheck(raw) : null, serverCode: '' };
    if (setupUi.check && setupUi.check.ok) setupUi.starter = setupUi.check.starter;
    view = 'setup';
  }

  function renderSetup() {
    wantCatalog();
    let tiles = '';
    SEED_STARTERS.forEach((key) => {
      const cover = starterCover(key);
      tiles += '<button type="button" class="tour-starter" role="radio" aria-checked="false"'
        + ' data-tour-act="starter" data-tour-key="' + esc(key) + '">'
        + faceHtml(cover)
        + '<span class="tour-starter-name">' + esc(deckName(key)) + '</span>'
        + '</button>';
    });
    return '<div class="tour-view tour-view--setup">'
      + headHtml(tx(['setup', 'title']), 'to-home', tx(['setup', 'back']))
      + (catalogFailed
        ? '<p class="tour-note is-bad" role="alert">' + esc(tx(['error', 'cards'])) + ' '
          + '<button type="button" class="tour-link" data-tour-act="cards-retry">' + esc(tx(['common', 'retry'])) + '</button></p>'
        : '')
      + '<div class="tour-starters" role="radiogroup" aria-label="' + esc(tx(['setup', 'title'])) + '">' + tiles + '</div>'
      + '<div class="tour-field">'
      + '<label class="tour-label" for="tour-seed-input">' + esc(tx(['setup', 'seedLabel'])) + '</label>'
      + '<input id="tour-seed-input" class="tour-seed-input" type="text" inputmode="text" autocapitalize="characters"'
      + ' autocomplete="off" autocorrect="off" spellcheck="false" maxlength="24"'
      + ' placeholder="' + esc(tx(['setup', 'seedPlaceholder'])) + '" value="' + esc(setupUi.code) + '"'
      + ' aria-describedby="tour-seed-hint tour-seed-status">'
      + '<p class="tour-hint" id="tour-seed-hint">' + esc(tx(['setup', 'seedHint'])) + '</p>'
      + '<p class="tour-seed-status" id="tour-seed-status" role="status" aria-live="polite"></p>'
      + '</div>'
      + '<div class="tour-bar">' + btnHtml(tx(['setup', 'begin']), 'begin', 'primary', ' id="tour-begin"') + '</div>'
      + '</div>';
  }

  /** Update the Setup screen in place, so typing in the code field never loses the cursor. */
  function syncSetupUi() {
    const root = $('tour-root');
    if (!root || view !== 'setup') return;
    const check = setupUi.check;
    const locked = check && check.ok ? check.starter : null;
    let tabStop = false;
    root.querySelectorAll('.tour-starter').forEach((btn) => {
      const key = btn.getAttribute('data-tour-key');
      const on = key === setupUi.starter;
      btn.classList.toggle('is-on', on);
      btn.setAttribute('aria-checked', on ? 'true' : 'false');
      btn.disabled = !!locked && key !== locked;
      // One Tab stop for the group (the chosen deck); the arrow keys move inside it.
      btn.setAttribute('tabindex', on ? '0' : '-1');
      if (on) tabStop = true;
    });
    if (!tabStop) {
      const firstFree = Array.prototype.find.call(root.querySelectorAll('.tour-starter'), (b) => !b.disabled);
      if (firstFree) firstFree.setAttribute('tabindex', '0');
    }
    const status = $('tour-seed-status');
    if (status) {
      let text = '';
      let cls = '';
      if (setupUi.serverCode) {
        text = failText(setupUi.serverCode);
        cls = 'is-bad';
      } else if (check && check.ok) {
        text = tx(['setup', 'seedOk'], { deck: deckName(check.starter) });
        cls = 'is-ok';
      } else if (check) {
        text = check.reason === 'seed_version' ? tx(['setup', 'seedVersion']) : tx(['setup', 'seedBad']);
        cls = 'is-bad';
      }
      status.textContent = text;
      status.className = 'tour-seed-status' + (cls ? ' ' + cls : '');
    }
    const input = $('tour-seed-input');
    if (input) input.setAttribute('aria-invalid', check && !check.ok ? 'true' : 'false');
    const begin = $('tour-begin');
    if (begin) {
      const off = !!(check && !check.ok);
      if (off) begin.setAttribute('data-tour-off', '');
      else begin.removeAttribute('data-tour-off');
      begin.disabled = off || busy;
    }
  }

  function onSeedInput(value) {
    setupUi.code = String(value || '');
    setupUi.serverCode = '';
    setupUi.check = seedNormalize(setupUi.code) ? seedCheck(setupUi.code) : null;
    if (setupUi.check && setupUi.check.ok) setupUi.starter = setupUi.check.starter;
    syncSetupUi();
  }

  function renderRoute() {
    wantCatalog();
    const cur = currentStop();
    const coins = run.coins && Number(run.coins.earned) || 0;
    let primary = tx(['route', 'start']);
    if (run.room) primary = tx(['route', 'resume']);
    else if (cur && cur.kind === 'boss' && ((Number(run.attempt) || 0) > 0 || (Number(cur.attempts_lost) || 0) > 0)) primary = tx(['route', 'retryBoss']);
    const swaps = Array.isArray(run.swaps) ? run.swaps : [];
    let fresh = '';
    if (swaps.length) {
      fresh = '<section class="tour-card tour-new">'
        + '<h3 class="tour-h3">' + esc(tx(['route', 'newCards'])) + '</h3>'
        + '<div class="tour-faces">'
        + swaps.map((sw) => cardBtnHtml(sw.in, { badge: tx(['deck', 'newBadge']), cls: sw.in === freshIn ? 'is-fresh' : '' })).join('')
        + '</div></section>';
    }
    return '<div class="tour-view tour-view--route">'
      + headHtml(tx(['title']), 'leave', tx(['route', 'back']))
      + '<section class="tour-card tour-status">'
      + codeHtml()
      + '<div class="tour-status-row">'
      + '<span class="tour-stamina"><span class="tour-label">' + esc(tx(['route', 'stamina'])) + '</span>'
      + heartsHtml(run.stamina, run.stamina_max, false) + '</span>'
      + (run.signed_in === false || run.mine === false ? '' : '<span class="tour-coins">' + esc(tx(['route', 'coins'], { n: coins })) + '</span>')
      + '</div>'
      + (run.mine === false ? '<p class="tour-note">' + esc(tx(['route', 'notYours'])) + '</p>' : '')
      + '</section>'
      + stopsHtml(true)
      + fresh
      + '<div class="tour-bar">'
      + '<div class="tour-more">'
      + '<button type="button" class="tour-more-btn" data-tour-act="menu" aria-haspopup="true" aria-expanded="false"'
      + ' aria-controls="tour-menu" aria-label="' + esc(tx(['route', 'more'])) + '"><span aria-hidden="true">⋯</span></button>'
      + '<div class="tour-menu" id="tour-menu" hidden>'
      + (run.room ? '<button type="button" class="tour-menu-item" data-tour-act="forfeit" data-tour-lock>' + esc(tx(['route', 'forfeit'])) + '</button>' : '')
      + '<button type="button" class="tour-menu-item" data-tour-act="abandon" data-tour-lock>' + esc(tx(['route', 'abandon'])) + '</button>'
      + '</div></div>'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(primary, 'start-stop', 'primary', ' id="tour-start"')
      + '</div>'
      + '</div>';
  }

  function deckMain() {
    return run && run.deck && Array.isArray(run.deck.main) ? run.deck.main : [];
  }

  function draftLegal(i) {
    const legal = run && run.draft && Array.isArray(run.draft.legal) ? run.draft.legal[i] : null;
    return Array.isArray(legal) ? legal : [];
  }

  function draftDefaultOut(i) {
    const legal = draftLegal(i);
    const sug = run.draft && Array.isArray(run.draft.suggest) ? run.draft.suggest[i] : null;
    if (sug != null && legal.indexOf(sug) >= 0) return sug;
    return legal.length ? legal[0] : null;
  }

  /** The deck cards an offer may replace, one tile per card, the server's suggestion first. */
  function draftOutChoices(i) {
    const main = deckMain();
    const first = draftDefaultOut(i);
    const order = first == null ? [] : [first].concat(draftLegal(i).filter((x) => x !== first));
    const seen = {};
    const out = [];
    order.forEach((idx) => {
      const no = main[idx];
      if (no == null || seen[no]) return;
      seen[no] = true;
      out.push({ index: idx, no, count: main.filter((x) => x === no).length });
    });
    return out;
  }

  function renderDraft() {
    wantCatalog();
    const d = run.draft;
    if (!draftUi || draftUi.runId !== run.run_id || draftUi.stop !== d.stop) {
      draftUi = { runId: run.run_id, stop: d.stop, pick: null, replace: null };
    }
    const offers = Array.isArray(d.offer) ? d.offer : [];
    const main = deckMain();
    let cards = '';
    offers.forEach((no, i) => {
      const on = draftUi.pick === i;
      const usable = draftLegal(i).length > 0;
      const name = cardName(no);
      cards += '<div class="tour-offer' + (cardIsLive(no) ? ' is-live' : '') + (on ? ' is-on' : '') + '">'
        + '<button type="button" class="tour-offer-pick" data-tour-act="offer" data-tour-i="' + i + '" data-tour-lock'
        + (usable ? '' : ' data-tour-off disabled') + ' aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + esc(name) + '">'
        + faceHtml(no)
        + '<span class="tour-offer-name" aria-hidden="true">' + esc(name) + '</span>'
        + '</button>'
        + '<button type="button" class="tour-info" data-tour-act="card" data-tour-card="' + esc(no) + '"'
        + ' aria-label="' + esc(tx(['draft', 'details']) + ': ' + name) + '"><span aria-hidden="true">i</span></button>'
        + '</div>';
    });
    let swap;
    if (draftUi.pick != null && draftUi.replace != null) {
      const outNo = main[draftUi.replace];
      swap = '<section class="tour-card tour-swap">'
        + '<span class="tour-label">' + esc(tx(['draft', 'swapOut'])) + '</span>'
        + '<div class="tour-swap-row">'
        + cardBtnHtml(outNo, { withName: true, cls: 'tour-swap-out' })
        + (draftOutChoices(draftUi.pick).length > 1 ? btnHtml(tx(['draft', 'change']), 'change', 'ghost') : '')
        + '</div></section>';
    } else {
      swap = '<p class="tour-hint tour-hint--center">' + esc(tx(['draft', 'hint'])) + '</p>';
    }
    const ready = draftUi.pick != null && draftUi.replace != null;
    return '<div class="tour-view tour-view--draft">'
      + '<div class="tour-head tour-head--plain"><h2 class="tour-title" tabindex="-1">' + esc(tx(['draft', 'title'])) + '</h2></div>'
      + '<p class="tour-tagline">' + esc(tx(['draft', 'sub'])) + '</p>'
      + '<div class="tour-offers" role="group" aria-label="' + esc(tx(['draft', 'title'])) + '">' + cards + '</div>'
      + swap
      + '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="draft-skip" data-tour-lock>'
      + esc(tx(['draft', 'skip'])) + '</button></p>'
      + '<div class="tour-bar">'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['draft', 'confirm']), 'draft-confirm', 'primary', ready ? '' : ' data-tour-off disabled')
      + '</div>'
      + '</div>';
  }

  function coinsHtml() {
    const c = run.coins || {};
    const granted = Number(c.granted) || 0;
    const lines = [];
    // Started under another login: its Coins go to that account, so no amount is shown here.
    if (run.mine === false) lines.push(tx(['route', 'notYours']));
    else if (c.state === 'pending') lines.push(tx(['summary', 'coinsPending']));
    else if (c.state === 'guest') lines.push(tx(['summary', 'coinsGuest']));
    else if (c.state === 'paid' && granted > 0) lines.push(tx(['summary', 'coinsPaid'], { n: granted }));
    else if (!c.capped) lines.push(tx(['summary', 'coinsNone']));
    if (c.capped && run.mine !== false) lines.push(tx(['summary', 'coinsCapped']));
    return '<section class="tour-card tour-coinsbox" aria-live="polite">'
      + lines.map((l, i) => '<p class="' + (i === 0 ? 'tour-coins-main' : 'tour-note') + '">' + esc(l) + '</p>').join('')
      + '</section>';
  }

  function renderSummary() {
    wantCatalog();
    let title = tx(['summary', 'abandonedTitle']);
    if (run.status === 'cleared') title = tx(['summary', 'clearedTitle']);
    else if (run.status === 'failed') title = tx(['summary', 'failedTitle']);
    const swaps = Array.isArray(run.swaps) ? run.swaps : [];
    let changes = '<section class="tour-card"><h3 class="tour-h3">' + esc(tx(['summary', 'changes'])) + '</h3>';
    if (!swaps.length) {
      changes += '<p class="tour-note">' + esc(tx(['summary', 'noChanges'])) + '</p>';
    } else {
      changes += '<ul class="tour-changes">' + swaps.map((sw) => '<li>'
        + cardBtnHtml(sw.in, { cls: 'tour-change-face' })
        + '<span class="tour-change-text">' + esc(tx(['summary', 'swapLine'], { in: cardName(sw.in), out: cardName(sw.out) })) + '</span>'
        + '</li>').join('') + '</ul>';
    }
    changes += '</section>';
    return '<div class="tour-view tour-view--summary is-' + esc(String(run.status || '')) + '">'
      + '<div class="tour-head tour-head--plain"><h2 class="tour-title" tabindex="-1">' + esc(title) + '</h2></div>'
      + '<p class="tour-tagline">' + esc(tx(['summary', 'stopsWon'], { n: stopsWon(), total: Number(run.total) || 5 })) + '</p>'
      + stopsHtml(false)
      + coinsHtml()
      + changes
      + '<section class="tour-card">' + codeHtml() + '</section>'
      + '<div class="tour-bar tour-bar--stack">'
      + btnHtml(tx(['summary', 'sameSeed']), 'again', 'primary')
      + '<div class="tour-bar-row">'
      + btnHtml(tx(['summary', 'newTour']), 'new-tour', 'ghost')
      + btnHtml(tx(['summary', 'menu']), 'summary-menu', 'ghost')
      + '</div></div>'
      + '</div>';
  }

  function clearSummaryTimer() {
    if (summaryTimer) { clearTimeout(summaryTimer); summaryTimer = null; }
  }

  /** Coins that are still on the way: ask again a few times. Coins that arrived: refresh the balance once. */
  function afterSummaryRender() {
    if (!run) return;
    const c = run.coins || {};
    if (summaryPolls.runId !== run.run_id) summaryPolls = { runId: run.run_id, n: 0 };
    if (run.mine === false) return;
    if (c.state === 'pending' && summaryPolls.n < 3) {
      const forRun = run.run_id;
      summaryTimer = setTimeout(async () => {
        summaryTimer = null;
        if (!tourActive() || view !== 'summary' || !run || run.run_id !== forRun) return;
        summaryPolls.n++;
        await refreshState();
        if (tourActive() && view === 'summary') showRunView();
      }, 3000);
    }
    if (c.state === 'paid' && coinsSyncedFor !== run.run_id) {
      coinsSyncedFor = run.run_id;
      void syncCoins(c.balance);
    }
  }

  async function syncCoins(balance) {
    if (typeof global.syncCoinsFromProfile !== 'function') return;
    try {
      const me = typeof global.accountGet === 'function' ? await global.accountGet('me') : null;
      if (me) { global.syncCoinsFromProfile(me); return; }
    } catch (e) { /* use the balance the run reported */ }
    if (balance != null) {
      try { global.syncCoinsFromProfile({ coins: Number(balance) || 0 }); } catch (e) { /* ignore */ }
    }
  }

  function viewForRun() {
    if (!run) return pointer ? 'error' : 'home';
    if (run.status !== 'active' || run.stage === 'done') return 'summary';
    if (run.stage === 'draft' && run.draft && Array.isArray(run.draft.offer)) return 'draft';
    return 'route';
  }

  /** Show whichever screen the current run view calls for. */
  function showRunView() {
    view = viewForRun();
    render();
  }

  function applyBusy() {
    ['tour-root', 'tour-sheet', 'overlay-tour-confirm', 'overlay-tour-result'].forEach((id) => {
      const box = $(id);
      if (!box) return;
      if (id === 'tour-root') box.classList.toggle('is-busy', busy);
      box.querySelectorAll('[data-tour-lock]').forEach((btn) => {
        btn.disabled = busy || btn.hasAttribute('data-tour-off');
      });
    });
  }

  function setBusy(v) {
    busy = !!v;
    applyBusy();
  }

  function render() {
    const root = $('tour-root');
    if (!root || !packReady()) return;
    clearSummaryTimer();
    // A run screen is never painted without a run view.
    if ((view === 'route' || view === 'draft' || view === 'summary') && !run) view = pointer ? 'error' : 'home';
    if (view === 'draft' && !(run.draft && Array.isArray(run.draft.offer))) view = viewForRun();
    if (view !== 'draft' && view !== 'route') closeSheet();
    let html;
    try {
      switch (view) {
        case 'loading': html = renderLoading(); break;
        case 'error': html = renderError(); break;
        case 'setup': html = renderSetup(); break;
        case 'route': html = renderRoute(); break;
        case 'draft': html = renderDraft(); break;
        case 'summary': html = renderSummary(); break;
        default: view = 'home'; html = renderHome(); break;
      }
    } catch (e) {
      // A run view this build cannot read must not leave an empty screen: offer Try again and Back.
      console.warn('[tour] could not draw the ' + view + ' screen', e);
      view = 'error';
      html = renderError();
    }
    const scroller = $('screen-tour');
    const same = lastRendered === view;
    const top = same && scroller ? scroller.scrollTop : 0;
    const typing = same && view === 'setup' && document.activeElement && document.activeElement.id === 'tour-seed-input'
      ? { start: document.activeElement.selectionStart, end: document.activeElement.selectionEnd }
      : null;
    root.innerHTML = html;
    if (scroller) scroller.scrollTop = top;
    if (typing) {
      // Redrawn while the player is typing a code (card data arrived, language changed): keep the cursor.
      const input = $('tour-seed-input');
      try {
        input.focus({ preventScroll: true });
        if (typing.start != null) input.setSelectionRange(typing.start, typing.end);
      } catch (e) { /* ignore */ }
    } else if (!same && tourActive()) {
      try { root.querySelector('.tour-title')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
    lastRendered = view;
    if (view !== 'route') freshIn = null;
    applyBusy();
    if (view === 'setup') syncSetupUi();
    if (view === 'summary') afterSummaryRender();
  }

  // ── Sheet (deck list, card to replace) ───────────────

  function sheetBox() {
    let box = $('tour-sheet');
    if (box) return box;
    box = document.createElement('div');
    box.id = 'tour-sheet';
    box.className = 'tour-sheet';
    box.hidden = true;
    document.body.appendChild(box);
    box.addEventListener('click', (ev) => {
      if (ev.target === box) { closeSheet(); return; }
      onClick(ev);
    });
    box.addEventListener('load', onImgLoad, true);
    box.addEventListener('error', onImgError, true);
    return box;
  }

  function deckGroups() {
    const main = deckMain();
    const drafted = {};
    (run && run.swaps || []).forEach((sw) => { if (sw && sw.in) drafted[sw.in] = true; });
    const counts = {};
    const order = [];
    main.forEach((no) => {
      if (!counts[no]) { counts[no] = 0; order.push(no); }
      counts[no]++;
    });
    const rows = order.map((no) => ({ no, count: counts[no], fresh: !!drafted[no] }));
    rows.sort((a, b) => (a.fresh === b.fresh ? 0 : (a.fresh ? -1 : 1)));
    const lives = rows.filter((r) => cardIsLive(r.no));
    const members = rows.filter((r) => !cardIsLive(r.no));
    const total = (list) => list.reduce((n, r) => n + r.count, 0);
    return { members, lives, memberCount: total(members), liveCount: total(lives) };
  }

  function renderSheet() {
    const box = sheetBox();
    if (!sheetKind || !run || !packReady()) { closeSheet(); return; }
    let title;
    let body = '';
    if (sheetKind === 'deck') {
      title = tx(['deck', 'title']);
      const g = deckGroups();
      const grid = (rows, live) => '<div class="tour-grid' + (live ? ' tour-grid--live' : '') + '">' + rows.map((r) => cardBtnHtml(r.no, {
        count: r.count, badge: r.fresh ? tx(['deck', 'newBadge']) : '',
      })).join('') + '</div>';
      if (!catalogLoaded()) {
        // Without the catalog a Member cannot be told from a Live: one plain list until it arrives.
        body = grid(g.members.concat(g.lives), false);
      } else {
        body = '<h4 class="tour-h4">' + esc(tx(['deck', 'members'], { n: g.memberCount })) + '</h4>' + grid(g.members, false);
        if (g.lives.length) body += '<h4 class="tour-h4">' + esc(tx(['deck', 'lives'], { n: g.liveCount })) + '</h4>' + grid(g.lives, true);
      }
    } else {
      if (view !== 'draft' || !draftUi || draftUi.pick == null || !run.draft) { closeSheet(); return; }
      title = tx(['draft', 'pickOut']);
      const first = draftDefaultOut(draftUi.pick);
      const offerNo = Array.isArray(run.draft.offer) ? run.draft.offer[draftUi.pick] : null;
      body = '<div class="tour-grid' + (cardIsLive(offerNo) ? ' tour-grid--live' : '') + '">' + draftOutChoices(draftUi.pick).map((c) => {
        const name = cardName(c.no);
        const on = c.index === draftUi.replace || deckMain()[draftUi.replace] === c.no;
        return '<button type="button" class="tour-cardbtn tour-out' + (on ? ' is-on' : '') + '" data-tour-act="out" data-tour-i="' + c.index + '"'
          + ' aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + esc(name) + '">'
          + faceHtml(c.no)
          + (c.index === first ? '<span class="tour-badge">' + esc(tx(['draft', 'suggested'])) + '</span>' : '')
          + (c.count > 1 ? '<span class="tour-count" aria-hidden="true">×' + c.count + '</span>' : '')
          + '<span class="tour-cardname" aria-hidden="true">' + esc(name) + '</span>'
          + '</button>';
      }).join('') + '</div>';
    }
    box.innerHTML = '<div class="tour-sheet-panel" role="dialog" aria-modal="true" aria-labelledby="tour-sheet-title">'
      + '<div class="tour-sheet-head">'
      + '<h3 class="tour-h3" id="tour-sheet-title">' + esc(title) + '</h3>'
      + '<button type="button" class="tl-btn tl-btn-ghost tour-btn tour-sheet-close" data-tour-act="sheet-close">' + esc(tx(['deck', 'close'])) + '</button>'
      + '</div>'
      + '<div class="tour-sheet-body">' + body + '</div>'
      + '</div>';
    const wasHidden = box.hidden;
    box.hidden = false;
    document.body.classList.add('tour-sheet-open');
    if (wasHidden) {
      try { box.querySelector('.tour-sheet-close')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
  }

  function openSheet(kind) {
    if (!run) return;
    // Remember which control opened the sheet, so focus can go back to it.
    if (!sheetKind) sheetOpener = kind === 'deck' ? 'deck' : 'change';
    sheetKind = kind;
    wantCatalog();
    renderSheet();
  }

  function closeSheet() {
    const wasOpen = !!sheetKind;
    sheetKind = null;
    const box = $('tour-sheet');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.body.classList.remove('tour-sheet-open');
    if (wasOpen && sheetOpener) {
      try { $('tour-root')?.querySelector('[data-tour-act="' + sheetOpener + '"]')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
    sheetOpener = '';
  }

  /** The Tour dialog that is on top right now (the shell's own card viewer, when open, keeps the keys). */
  function topDialog() {
    try {
      if ($('modal-card')?.classList.contains('open')) return null;
      const confirm = $('overlay-tour-confirm');
      if (confirm && confirm.classList.contains('open')) return confirm;
      const sheet = $('tour-sheet');
      if (sheet && !sheet.hidden) return sheet;
      const res = $('overlay-tour-result');
      if (res && !res.hidden) return res;
    } catch (e) { /* ignore */ }
    return null;
  }

  /** Tab and Shift+Tab stay inside the open Tour dialog instead of reaching the page behind it. */
  function onDialogTab(ev) {
    if (ev.key !== 'Tab') return;
    const box = topDialog();
    if (!box) return;
    const items = Array.prototype.filter.call(
      box.querySelectorAll('button, [href], input, select, textarea, [tabindex]'),
      (el) => !el.disabled && !el.hidden && el.getAttribute('tabindex') !== '-1'
    );
    if (!items.length) { ev.preventDefault(); return; }
    const first = items[0];
    const last = items[items.length - 1];
    const cur = document.activeElement;
    if (!box.contains(cur)) { ev.preventDefault(); first.focus(); return; }
    if (ev.shiftKey && cur === first) { ev.preventDefault(); last.focus(); }
    else if (!ev.shiftKey && cur === last) { ev.preventDefault(); first.focus(); }
  }

  /** Arrow keys move through the starter decks like a group of radio buttons. */
  function onStarterKey(ev) {
    const cur = ev.target && ev.target.closest ? ev.target.closest('.tour-starter') : null;
    if (!cur) return;
    let step = 0;
    if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') step = 1;
    else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') step = -1;
    else if (ev.key !== 'Home' && ev.key !== 'End') return;
    const all = Array.prototype.filter.call($('tour-root').querySelectorAll('.tour-starter'), (b) => !b.disabled);
    if (!all.length) return;
    let i = all.indexOf(cur);
    if (ev.key === 'Home') i = 0;
    else if (ev.key === 'End') i = all.length - 1;
    else i = (i + step + all.length) % all.length;
    ev.preventDefault();
    all[i].focus();
    if (all[i] !== cur) all[i].click();
  }

  // ── Confirm box (give up a stop, end the Tour) ───────

  function confirmBox() {
    let box = $('overlay-tour-confirm');
    if (box) return box;
    box = document.createElement('div');
    box.id = 'overlay-tour-confirm';
    box.className = 'overlay tour-confirm-overlay';
    document.body.appendChild(box);
    box.addEventListener('click', (ev) => {
      if (ev.target === box) { closeConfirm(); return; }
      onClick(ev);
    });
    return box;
  }

  function askConfirm(title, body, yes, no, onYes) {
    const box = confirmBox();
    confirmYes = onYes;
    try { confirmOpener = document.activeElement || null; } catch (e) { confirmOpener = null; }
    box.innerHTML = '<div class="mbox tour-confirm" role="alertdialog" aria-modal="true" aria-labelledby="tour-confirm-title" aria-describedby="tour-confirm-body">'
      + '<h3 class="tour-h3" id="tour-confirm-title">' + esc(title) + '</h3>'
      + '<p class="tour-confirm-body" id="tour-confirm-body">' + esc(body) + '</p>'
      + '<div class="tour-confirm-actions">'
      + '<button type="button" class="tl-btn tl-btn-ghost tour-btn" data-tour-act="confirm-no">' + esc(no) + '</button>'
      + '<button type="button" class="tl-btn tour-btn tour-btn-danger" data-tour-act="confirm-yes" data-tour-lock>' + esc(yes) + '</button>'
      + '</div></div>';
    if (typeof global.openM === 'function') global.openM('overlay-tour-confirm');
    else box.classList.add('open');
    applyBusy();
    try { box.querySelector('[data-tour-act="confirm-no"]')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
  }

  function closeConfirm() {
    confirmYes = null;
    const box = $('overlay-tour-confirm');
    if (!box) return;
    const wasOpen = box.classList.contains('open');
    if (typeof global.closeM === 'function') global.closeM('overlay-tour-confirm');
    else box.classList.remove('open');
    box.innerHTML = '';
    // Back to the control that asked (a menu entry closes with its menu: then its menu button).
    const back = confirmOpener;
    confirmOpener = null;
    if (!wasOpen) return;
    try {
      if (back && back.isConnected !== false && !back.closest('[hidden]')) back.focus({ preventScroll: true });
      else $('tour-root')?.querySelector('.tour-more-btn')?.focus({ preventScroll: true });
    } catch (e) { /* ignore */ }
  }

  function toggleMenu(force) {
    const menu = $('tour-menu');
    const btn = $('tour-root')?.querySelector('.tour-more-btn');
    if (!menu || !btn) return;
    const open = force != null ? !!force : menu.hidden;
    menu.hidden = !open;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  // ── Actions ──────────────────────────────────────────

  /** A match that is not on screen may have left the match server pinned: Tour calls start clean. */
  function dropStaleMatchLock() {
    const g = G();
    if (g && g.roomId) return;
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    try { if (typeof global.tcgClearApiOriginLock === 'function') global.tcgClearApiOriginLock(); } catch (e) { /* ignore */ }
  }

  function leaveToMenu() {
    closeSheet();
    closeConfirm();
    clearSummaryTimer();
    try {
      if (global.A && global.A.profile && typeof global.enterHub === 'function') return global.enterHub(global.A.profile);
    } catch (e) { /* fall through */ }
    if (typeof global.showGuestAuth === 'function') return global.showGuestAuth(null, 'auth.guestPlayHint');
    if (typeof global.showScr === 'function') global.showScr('auth');
  }

  async function open() {
    if (opening || busy) return;
    opening = true;
    try {
      try {
        await ensureLoaded();
      } catch (e) {
        let msg = '';
        try { msg = global.LLTCG_I18N?.t?.('apiError.connectionFailed') || ''; } catch (e2) { /* ignore */ }
        notify(msg, 4000);
        return;
      }
      if (autoOpenTimer) { clearInterval(autoOpenTimer); autoOpenTimer = null; }
      dropStaleMatchLock();
      if (typeof global.showScr === 'function') global.showScr('tour');
      void settleOwed();
      lastRendered = null;
      if (!pointer) {
        run = null;
        if (pendingCode) startSetup(pendingCode);
        else view = 'home';
        render();
        return;
      }
      view = run ? viewForRun() : 'loading';
      render();
      const ok = await refreshState();
      if (!tourActive()) return;
      if (!ok && pointer && !run) { errorTries++; view = 'error'; render(); return; }
      if (!pointer) notify(tx(['error', 'runMissing']), 4200);
      showRunView();
    } finally {
      opening = false;
    }
  }

  function stripTourParam() {
    try {
      const url = new URL(global.location.href);
      if (!url.searchParams.has('tour')) return;
      url.searchParams.delete('tour');
      global.history.replaceState(global.history.state, '', url.pathname + url.search + url.hash);
    } catch (e) { /* ignore */ }
  }

  /** Start a run: from the Setup screen, or again from a finished run's code. */
  async function beginTour(seedAgain) {
    if (busy) return;
    const check = seedAgain ? seedCheck(seedAgain) : setupUi.check;
    if (check && !check.ok) {
      // On Setup the line under the field already says why. Anywhere else, say it now.
      if (seedAgain) notify(failText(check.reason), 4200);
      return;
    }
    const starter = check ? check.starter : setupUi.starter;
    if (!starter) { notify(tx(['error', 'deck'])); return; }
    setBusy(true);
    try {
      dropStaleMatchLock();
      const body = { deck: starter, name: playerName() };
      if (check) body.seed = check.code;
      const res = await call('tour_new', body);
      const d = res.data;
      if (!res.ok) {
        const code = res.code;
        if (view === 'setup' && (code === 'seed_invalid' || code === 'seed_checksum' || code === 'seed_version')) {
          setupUi.serverCode = code;
          syncSetupUi();
        } else {
          notify(failText(code), 4200);
        }
        return;
      }
      if (!d.run || !d.run.run_id || !d.run_token) { notify(tx(['error', 'generic']), 4200); return; }
      forgetRun();
      pointer = {
        run_id: String(d.run.run_id), run_token: String(d.run_token), seed: String(d.run.seed || ''),
        room_id: null, prev_cpu_diff: null, room_cpu_diff: null, void_seen: null, saved_at: Date.now(),
      };
      savePointer(true);
      adoptRun(d.run);
      pendingCode = '';
      stripTourParam();
      setupUi = { starter: null, code: '', check: null, serverCode: '' };
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  /** Put the stop's room on the board, the way any CPU match starts from one server answer. Returns the CPU difficulty the board stored. */
  function enterMatch(r) {
    const g0 = G();
    const origin = g0 ? g0.apiOrigin : null;
    try { if (typeof global.endGameSession === 'function') global.endGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.resetGameGlobalsInPlace === 'function') global.resetGameGlobalsInPlace(); } catch (e) { /* ignore */ }
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    // Ending the old session dropped the server pin this start request just set: put it back.
    try {
      if (origin && typeof global.tcgLockApiOrigin === 'function') global.tcgLockApiOrigin(origin);
      else if (typeof global.tcgClearApiOriginLock === 'function') global.tcgClearApiOriginLock();
    } catch (e) { /* ignore */ }
    const g = G();
    g.roomId = r.room_id;
    g.token = r.player_token;
    g.playerId = r.player_id || 'p1';
    g.isCPU = true;
    g.missionQueueCpu = false;
    g.cpuToken = r.cpu_token || null;
    g.cpuPlayerId = g.playerId === 'p1' ? 'p2' : 'p1';
    let applied = '';
    if (typeof global.setCpuDifficulty === 'function') applied = global.setCpuDifficulty(r.cpu_difficulty || 'normal') || '';
    if (typeof global.captureSyncMeta === 'function') global.captureSyncMeta(r);
    global.showScr('game');
    global.startPoll();
    return String(applied || '');
  }

  /**
   * Put a room that is already running back on the board ("Resume match"). A running room has a
   * history, so it has to go through the same preparation a page reload uses; the new-match path
   * would treat the whole log as new and replay an old Live round over the current turn.
   */
  async function resumeMatch(r) {
    if (typeof global.reconnectToGame !== 'function') return enterMatch(r);
    const g0 = G();
    const origin = g0 ? g0.apiOrigin : null;
    try { if (typeof global.endGameSession === 'function') global.endGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.resetGameGlobalsInPlace === 'function') global.resetGameGlobalsInPlace(); } catch (e) { /* ignore */ }
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    try {
      if (origin && typeof global.tcgLockApiOrigin === 'function') global.tcgLockApiOrigin(origin);
      else if (typeof global.tcgClearApiOriginLock === 'function') global.tcgClearApiOriginLock();
    } catch (e) { /* ignore */ }
    if (typeof global.captureSyncMeta === 'function') global.captureSyncMeta(r);
    const saved = {
      roomId: r.room_id,
      playerId: r.player_id || 'p1',
      isCPU: true,
      missionQueueCpu: false,
      cpuToken: r.cpu_token || null,
      cpuDifficulty: r.cpu_difficulty || 'normal',
      screen: 'game',
    };
    if (origin === 'overflow' || origin === 'hostinger') saved.apiOrigin = origin;
    let ok = false;
    // The seat secret of the room, for the shell's reconnect only. It is set by name here, never as a
    // key of an object literal: a request body with that key would be filled with the login.
    saved.token = r.player_token;
    try { ok = !!(await global.reconnectToGame(saved, {})); } catch (e) { ok = false; }
    // The room could not be read back just now: fall back to the plain start, which polls for it.
    if (!ok) return enterMatch(r);
    let applied = '';
    try { applied = String((G() && G().cpuDifficulty) || ''); } catch (e) { /* ignore */ }
    return applied;
  }

  async function startStop() {
    if (busy || !run || !pointer) return;
    if (typeof global.showScr !== 'function' || typeof global.startPoll !== 'function') return;
    const cur = currentStop();
    // "Resume match": the stop's room was already open before this tap.
    const resuming = !!(run.room && run.room.room_id);
    setBusy(true);
    try {
      // Asked for inside the tap, before the request: phones only allow full screen from a gesture.
      try { if (global.tcgIsSmallPhone?.() && typeof global.tcgRequestFullscreen === 'function') global.tcgRequestFullscreen(); } catch (e) { /* ignore */ }
      dropStaleMatchLock();
      let savedDiff = '';
      try { savedDiff = localStorage.getItem(CPU_DIFF_KEY) || ''; } catch (e) { /* private mode */ }
      const res = await call('tour_match_start', { name: playerName() });
      if (!res.ok) { await recover(res); return; }
      const r = res.data;
      if (!r.room_id || !r.player_token) { notify(tx(['error', 'generic']), 4200); return; }
      // The player went elsewhere while the room was being prepared: it waits under "Resume match".
      if (!tourActive() || !pointer) { dropStaleMatchLock(); return; }
      if (pointer.prev_cpu_diff == null) pointer.prev_cpu_diff = savedDiff;
      pointer.room_cpu_diff = String(r.cpu_difficulty || 'normal');
      pointer.room_id = String(r.room_id).toUpperCase();
      savePointer();
      result = null;
      closeSheet();
      const applied = resuming ? await resumeMatch(r) : enterMatch(r);
      // The player left while the board was being restored.
      if (!pointer) return;
      if (applied && pointer.room_cpu_diff !== applied) { pointer.room_cpu_diff = applied; savePointer(); }
      startPillWatch();
      const stakes = cur ? tx(['stakes', String(cur.kind || '')]) : '';
      if (stakes) notify(stakes, 3500);
    } catch (e) {
      console.warn('[tour] could not start the stop', e);
      notify(tx(['error', 'generic']), 4200);
    } finally {
      setBusy(false);
    }
  }

  /** The room of a stop that was given up or ended from the Route screen is no longer this device's match. */
  function forgetLocalRoom(roomId) {
    if (roomId && savedSessionIsFor(roomId)) {
      try { if (typeof global.clearActiveGameSession === 'function') global.clearActiveGameSession(); } catch (e) { /* ignore */ }
    }
    if (pointer && pointer.room_id) {
      restoreCpuDifficulty();
      pointer.room_id = null;
      savePointer();
      stopPillWatch();
    }
  }

  async function endFromRoute(action) {
    if (busy || !run || !pointer) return;
    const openRoom = run.room && run.room.room_id;
    const staminaBefore = Number(run.stamina) || 0;
    setBusy(true);
    try {
      const res = await call(action, {});
      if (!res.ok) { await recover(res); return; }
      forgetLocalRoom(openRoom);
      if (action === 'tour_forfeit_stop' && run && (Number(run.stamina) || 0) < staminaBefore) {
        notify(tx(['result', 'staminaLost']), 2600);
      }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  function pickOffer(i) {
    if (busy || view !== 'draft' || !run || !run.draft || !draftUi) return;
    if (!draftLegal(i).length) return;
    draftUi.pick = i;
    draftUi.replace = draftDefaultOut(i);
    render();
  }

  function pickOut(index) {
    if (busy || view !== 'draft' || !run || !run.draft || !draftUi || draftUi.pick == null) return;
    if (draftLegal(draftUi.pick).indexOf(index) < 0) return;
    draftUi.replace = index;
    closeSheet();
    render();
  }

  function reducedMotion() {
    try { return !!global.matchMedia?.('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; }
  }

  async function draftPick(skip) {
    if (busy || view !== 'draft' || !run || !run.draft || !draftUi) return;
    const d = run.draft;
    const body = { stop: d.stop, pick: -1 };
    let inNo = null;
    let outNo = null;
    if (!skip) {
      if (draftUi.pick == null || draftUi.replace == null) return;
      body.pick = draftUi.pick;
      body.replace_index = draftUi.replace;
      if (draftLegal(draftUi.pick).indexOf(draftUi.replace) < 0) return;
      inNo = Array.isArray(d.offer) ? d.offer[draftUi.pick] : null;
      outNo = deckMain()[draftUi.replace];
    }
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_draft_pick', body);
      // Whatever the answer, the choice made on the old offer is spent.
      draftUi = null;
      if (!res.ok) { await recover(res); return; }
      if (!skip) {
        notifyOk(tx(['draft', 'added'], { in: cardName(inNo), out: cardName(outNo) }), 3600);
        freshIn = inNo;
        if (tourActive() && view === 'draft' && !reducedMotion()) {
          $('tour-root')?.querySelector('.tour-view--draft')?.classList.add('is-swapping');
          await new Promise((done) => setTimeout(done, 650));
        }
      }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  function shareUrl() {
    try {
      const url = new URL(global.location.href);
      return url.origin + url.pathname + '?tour=' + encodeURIComponent(run.seed);
    } catch (e) { return ''; }
  }

  async function copyCode() {
    if (!run) return;
    const code = run.seed_display || seedFormat(run.seed);
    try {
      await navigator.clipboard.writeText(code);
      notifyOk(tx(['route', 'copied']));
    } catch (e) {
      // No clipboard access: show the code so it can be copied by hand.
      notify(code, 6000);
    }
  }

  async function shareCode() {
    if (!run || !canShare()) return;
    const code = run.seed_display || seedFormat(run.seed);
    try {
      await navigator.share({ title: tx(['title']), text: tx(['route', 'shareText'], { code }), url: shareUrl() });
    } catch (e) { /* closed by the player */ }
  }

  function readOwed() {
    try {
      const raw = JSON.parse(localStorage.getItem(OWED_KEY) || '[]');
      if (!Array.isArray(raw)) return [];
      return raw.filter((o) => o && o.run_id && o.run_token && Date.now() - Number(o.at || 0) < OWED_MAX_AGE_MS);
    } catch (e) { return []; }
  }

  function writeOwed(list) {
    try {
      if (list.length) localStorage.setItem(OWED_KEY, JSON.stringify(list.slice(-10)));
      else localStorage.removeItem(OWED_KEY);
    } catch (e) { /* private mode */ }
  }

  /**
   * Ask once more for each finished run whose Coins had not arrived when this device left it. A
   * state request is what delivers them. A run stays on the list until the server says its Coins
   * are settled (or that the run no longer exists).
   */
  async function settleOwed() {
    if (owedBusy || typeof global.apiPost !== 'function') return;
    const list = readOwed();
    if (!list.length) { writeOwed(list); return; }
    owedBusy = true;
    try {
      let paid = null;
      for (const o of list) {
        let d = null;
        try {
          // A run that was left behind while still under way is ended first; that pays what it earned.
          d = await global.apiPost(o.end ? 'tour_abandon' : 'tour_state', { run_id: o.run_id, run_token: o.run_token }, { silent: true });
        } catch (e) { break; }
        if (!d || typeof d !== 'object') break;
        const c = d.run && d.run.coins;
        const settled = d.success === true
          ? !!(d.run && d.run.status !== 'active' && c && c.state !== 'pending')
          : d.code === 'run_not_found';
        if (!settled) continue;
        if (c && c.state === 'paid' && d.run.mine !== false) paid = c;
        writeOwed(readOwed().filter((x) => x.run_id !== o.run_id));
      }
      if (paid) void syncCoins(paid.balance);
    } finally {
      owedBusy = false;
    }
  }

  /**
   * Before this device lets go of its run: if Coins may still be owed for it, put it on the owed
   * list. That is a finished run whose Coins are still on the way, or (end: true) a run that is
   * left behind while under way, which is ended so that what it earned is paid.
   */
  function noteOwed(end) {
    if (!pointer) return false;
    const pending = !!(run && run.status !== 'active' && run.coins && run.coins.state === 'pending');
    if (!pending && !end) return false;
    const owed = { run_id: pointer.run_id, run_token: pointer.run_token, at: Date.now() };
    if (end && !pending) owed.end = true;
    writeOwed(readOwed().filter((x) => x.run_id !== owed.run_id).concat([owed]));
    return true;
  }

  /** Forget a finished run. If its Coins are still on the way, keep asking for them from the owed list. */
  function forgetRun() {
    clearSummaryTimer();
    const owed = noteOwed();
    dropRun();
    if (owed) void settleOwed();
  }

  /** The saved run cannot be loaded and the player chose to start over: let go of it on this device. */
  function forgetBrokenRun() {
    clearSummaryTimer();
    noteOwed(true);
    dropRun();
    errorTries = 0;
    void settleOwed();
    view = 'home';
    render();
  }

  /** Leave a finished run's Summary for the menu. The run is kept while its Coins are still on the way. */
  function leaveSummary(keepIfPending) {
    clearSummaryTimer();
    if (keepIfPending && run && run.coins && run.coins.state === 'pending') return;
    forgetRun();
  }

  // ── Stop result (over the board) ─────────────────────

  function resultOpen() {
    const box = $('overlay-tour-result');
    return !!(box && !box.hidden);
  }

  function hideResult() {
    const box = $('overlay-tour-result');
    if (!box) return;
    box.hidden = true;
    box.classList.remove('show');
    box.innerHTML = '';
    document.body.classList.remove('tour-result-open');
  }

  function renderResult() {
    const box = $('overlay-tour-result');
    if (!box || !result) return;
    if (!packReady()) {
      // The Tour's text is not here yet: say so with the shell's own words and keep trying, instead
      // of a card with no title and an unlabeled button.
      let wait = '';
      try { wait = global.LLTCG_I18N?.t?.('apiError.connectionFailed') || ''; } catch (e) { /* ignore */ }
      if (wait === 'apiError.connectionFailed') wait = '';
      box.innerHTML = '<div class="tour-result-card is-wait" role="dialog" aria-modal="true">'
        + '<p class="tour-result-text" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
        + '<span>' + esc(wait) + '</span></p></div>';
      box.hidden = false;
      document.body.classList.add('tour-result-open');
      setTimeout(() => { if (result) box.classList.add('show'); }, 20);
      if (!resultPackTimer) {
        resultPackTimer = setTimeout(() => {
          resultPackTimer = null;
          if (!result) return;
          ensureLoaded().then(() => { if (result) renderResult(); }, () => { if (result) renderResult(); });
        }, 3000);
      }
      return;
    }
    const st = result.state;
    const n = (Number(result.stop) || 0) + 1;
    const kicker = [tx(['venue', String(result.venue || '')]), tx(['route', 'stop'], { n })].filter(Boolean)
      .map((part) => '<span>' + esc(part) + '</span>').join('');
    let cls = 'is-wait';
    let body;
    if (st === 'settling') {
      body = '<p class="tour-result-text" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
        + '<span>' + esc(tx(['result', 'settling'])) + '</span></p>';
    } else if (st === 'failed') {
      body = '<p class="tour-result-text" role="alert">' + esc(tx(['result', 'settleFailed'])) + '</p>'
        + '<div class="tour-result-actions">'
        + btnHtml(tx(['result', 'retry']), 'result-retry', 'primary')
        + btnHtml(tx(['route', 'back']), 'result-leave', 'ghost')
        + '</div>';
    } else if (st === 'gone') {
      body = '<p class="tour-result-text" role="alert">' + esc(tx(['error', 'runMissing'])) + '</p>'
        + '<div class="tour-result-actions">' + btnHtml(tx(['result', 'continue']), 'result-continue', 'primary') + '</div>';
    } else if (st === 'voided') {
      body = '<p class="tour-result-text">' + esc(tx(['route', 'restarted'])) + '</p>'
        + '<div class="tour-result-actions">' + btnHtml(tx(['result', 'continue']), 'result-continue', 'primary') + '</div>';
    } else {
      const won = !!result.won;
      const lr = result.lr;
      cls = won ? 'is-win' : 'is-lose';
      let title;
      if (result.kind === 'encore') title = won ? tx(['result', 'encoreWinTitle']) : tx(['result', 'encoreLoseTitle']);
      else if (won && result.kind === 'boss') title = tx(['summary', 'clearedTitle']);
      else title = won ? tx(['result', 'winTitle']) : tx(['result', 'loseTitle']);
      const lost = !!(lr && Number(lr.stamina_delta) < 0);
      const left = run ? Number(run.stamina) || 0 : 0;
      const coins = lr ? Number(lr.coins_delta) || 0 : 0;
      const ended = !run || run.status !== 'active' || run.stage === 'done';
      let next = tx(['result', 'continue']);
      if (ended) next = tx(['result', 'toSummary']);
      else if (run.stage === 'draft') next = tx(['result', 'toDraft']);
      body = '<h3 class="tour-result-title" id="tour-result-title">' + esc(title) + '</h3>';
      if (run) {
        body += '<p class="tour-result-stamina">' + heartsHtml(left, run.stamina_max, lost)
          + (lost ? '<span class="tour-result-lost">' + esc(tx(['result', 'staminaLost'])) + '</span>'
            + '<span class="tour-result-left">' + esc(left === 1 ? tx(['result', 'staminaLeftOne']) : tx(['result', 'staminaLeft'], { n: left })) + '</span>' : '')
          + '</p>';
      }
      // On the last stop the Coin limit may already have cut the payout: the Summary gives the real number.
      const cut = !!(ended && run && run.coins && run.coins.capped);
      if (coins > 0 && !cut && run && run.signed_in !== false && run.mine !== false) body += '<p class="tour-result-coins">' + esc(tx(['result', 'coins'], { n: coins })) + '</p>';
      if (!won && !ended && result.kind === 'boss') body += '<p class="tour-result-text">' + esc(tx(['stakes', 'bossRetry'])) + '</p>';
      body += '<div class="tour-result-actions">' + btnHtml(next, 'result-continue', 'primary') + '</div>';
    }
    box.innerHTML = '<div class="tour-result-card ' + cls + '" role="dialog" aria-modal="true" aria-label="' + esc(tx(['title'])) + '">'
      + '<p class="tour-result-kicker">' + kicker + '</p>'
      + body
      + '</div>';
    box.hidden = false;
    document.body.classList.add('tour-result-open');
    setTimeout(() => { if (result) box.classList.add('show'); }, 20);
    applyBusy();
    try { box.querySelector('button')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
  }

  /** Ask the server what the finished room did to the run, then fill the result card from its answer. */
  async function settleResult() {
    if (!result) return;
    const mine = ++resultSeq;
    const roomId = result.roomId;
    result.state = 'settling';
    renderResult();
    try { await ensureLoaded(); } catch (e) { /* the text could not be loaded; the request below still decides what the card shows */ }
    const res = await call('tour_state', {});
    if (!result || resultSeq !== mine || result.roomId !== roomId) return;
    if (!res.ok) {
      if (res.code === 'run_not_found') { dropRun(); result.state = 'gone'; }
      else result.state = 'failed';
      renderResult();
      return;
    }
    // The server has not seen the finish yet (its copy of the room is still open).
    if (run && run.room && String(run.room.room_id || '').toUpperCase() === roomId) {
      result.state = 'failed';
      renderResult();
      return;
    }
    const lr = run && run.last_result;
    const match = !!(lr && Number(lr.stop) === Number(result.stop));
    if (match && lr.voided) {
      result.state = 'voided';
    } else {
      result.lr = match ? lr : null;
      result.won = match ? !!lr.won : !!result.wonHint;
      result.state = 'done';
    }
    renderResult();
  }

  /**
   * Called from showWin for every finished match, after its own stale-room checks. Returns true
   * when the match is a stop of this device's run: the normal win screen then stays closed and
   * the Tour result card is shown over the board. The board stays up until its button is pressed
   * (a reload on a finished room needs the game screen to still be the active one).
   */
  function onMatchFinished(s) {
    let roomId = '';
    try {
      const g = G();
      if (!s || !g) return false;
      roomId = String(s.room_id || g.roomId || '').toUpperCase();
      // A Tour card that is already up for this room owns its finish, also after the run itself
      // was forgotten ("This Tour can no longer be found"): no ordinary win screen opens under it.
      if (roomId && result && result.roomId === roomId && resultOpen()) return true;
      if (!s.tour || !pointer) return false;
      if (String(s.tour.run_id || '') !== String(pointer.run_id)) return false;
      if (g.replayMode || g.isSpectator) return false;
      if (String(s.mode || '') === 'replay_view') return false;
      if (typeof global.isReplayViewing === 'function' && global.isReplayViewing()) return false;
      if (!roomId) return false;
    } catch (e) {
      return false;
    }
    try { if (typeof global.dismissAllGameplayOverlays === 'function') global.dismissAllGameplayOverlays(); } catch (e) { /* ignore */ }
    try { if (typeof global.perfCloseSpectacle === 'function') global.perfCloseSpectacle(); } catch (e) { /* ignore */ }
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    // Keep the saved session, so a reload comes back to this card instead of the menu.
    try { if (typeof global.saveActiveGameSession === 'function') global.saveActiveGameSession(); } catch (e) { /* ignore */ }
    if (pointer.room_id !== roomId) { pointer.room_id = roomId; savePointer(); }
    const myId = s.my_id || G().playerId || 'p1';
    result = {
      roomId,
      state: 'settling',
      stop: Number(s.tour.stop) || 0,
      kind: String(s.tour.kind || ''),
      venue: String(s.tour.venue || ''),
      wonHint: !!(s.winner && s.winner === myId),
      won: false,
      lr: null,
    };
    hidePill();
    void settleResult();
    return true;
  }

  /** Drop the stop's room without bouncing through the menu. */
  function teardownMatch() {
    hideResult();
    try { if (typeof global.stopPoll === 'function') global.stopPoll(); } catch (e) { /* ignore */ }
    try { if (typeof global.perfCloseSpectacle === 'function') global.perfCloseSpectacle(); } catch (e) { /* ignore */ }
    try { if (typeof global.dismissAllGameplayOverlays === 'function') global.dismissAllGameplayOverlays(); } catch (e) { /* ignore */ }
    try { if (typeof global.clearActiveGameSession === 'function') global.clearActiveGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.endGameSession === 'function') global.endGameSession(); } catch (e) { /* ignore */ }
    try { if (typeof global.resetGameGlobalsInPlace === 'function') global.resetGameGlobalsInPlace(); } catch (e) { /* ignore */ }
    restoreCpuDifficulty();
    if (pointer && pointer.room_id) { pointer.room_id = null; savePointer(); }
    stopPillWatch();
  }

  function continueFromResult(toMenu) {
    if (!result) return;
    result = null;
    resultSeq++;
    teardownMatch();
    if (toMenu) { leaveToMenu(); return; }
    if (typeof global.showScr === 'function') global.showScr('tour');
    lastRendered = null;
    if (pointer && !run) {
      view = 'loading';
      render();
      void refreshState().then(() => { if (tourActive()) showRunView(); });
      return;
    }
    showRunView();
  }

  // ── In-match pill ────────────────────────────────────

  function hidePill() {
    const pill = $('tour-match-pill');
    if (pill) pill.hidden = true;
  }

  /**
   * Backstop: a stop that has ended on the server while the board shows no result. An Encore ends
   * inside its Live show. The shell's show used to either skip its own "match finished" step (a win)
   * or wait on itself (a loss), leaving the result to safety nets that take 12 to 30 seconds; it now
   * hands the finished board over itself, and this no longer fires on that path. It stays for any
   * other way a finished stop is left without its result: once nothing has been playing for three
   * ticks, or the show panel has been closed with nothing moving for six, ask the shell for its own
   * recovery now. Never while the show panel is still up.
   */
  function nudgeStalledFinish(g) {
    const s = g && g.gameState;
    if (!s || s.status !== 'finished' || !s.tour || resultOpen()) { finishIdleTicks = 0; finishQuietTicks = 0; return; }
    let showUp = false;
    try { showUp = document.body.classList.contains('perf-spectacle-active'); } catch (e) { /* ignore */ }
    // The verdict of the last Live plays with the show panel open and none of the other flags set.
    const moving = g.animating || g._perfSpectacleActive || g._logSyncInFlight
      || showUp || (g._perfSpectaclePhase && g._perfSpectaclePhase !== 'closed');
    const held = g._liveShowRunnerActive || g._liveRoundPlaybackActive
      || g._liveSpectacleGateRunning || g._finishLivePresentationActive;
    if (moving) { finishIdleTicks = 0; finishQuietTicks = 0; return; }
    finishQuietTicks++;
    finishIdleTicks = held ? 0 : finishIdleTicks + 1;
    if (finishIdleTicks < 3 && finishQuietTicks < 6) return;
    finishIdleTicks = 0;
    finishQuietTicks = 0;
    try {
      if (typeof global.forceAbortStuckPostLivePresentation === 'function') {
        global.forceAbortStuckPostLivePresentation('tour: stop finished, result not shown');
      } else if (typeof global.showWin === 'function') {
        global.showWin(s, { expectRoomId: g.roomId, expectEpoch: g._gameSessionEpoch });
      }
    } catch (e) { /* the shell's own safety net still follows */ }
  }

  function pillTick() {
    if (!pointer || !pointer.room_id) { hidePill(); stopPillWatch(); return; }
    const pill = $('tour-match-pill');
    const g = G();
    const inRoom = !!g && String(g.roomId || '').toUpperCase() === String(pointer.room_id).toUpperCase();
    const onBoard = !!$('screen-game')?.classList.contains('active');
    if (inRoom && onBoard && !g.replayMode && !g.isSpectator) nudgeStalledFinish(g);
    else { finishIdleTicks = 0; finishQuietTicks = 0; }
    if (inRoom && onBoard && !g.replayMode && !g.isSpectator && !resultOpen() && packReady()) {
      if (!pill) return;
      const info = (g.gameState && g.gameState.tour) || {};
      const total = Number(info.total) || (run && Number(run.total)) || 5;
      const stop = info.stop != null ? Number(info.stop) : (run ? Number(run.stop) || 0 : 0);
      let html = '<span class="tour-pill-main">' + esc(tx(['match', 'pill'], { n: stop + 1, total })) + '</span>';
      if (info.goal_live) html += '<span class="tour-pill-goal">' + esc(tx(['match', 'encoreGoal'], { live: cardName(info.goal_live) })) + '</span>';
      if (pill.innerHTML !== html) pill.innerHTML = html;
      pill.hidden = false;
      return;
    }
    hidePill();
    // The player left this match some other way and nothing will bring it back on its own.
    if (!inRoom && !resultOpen() && !savedSessionIsFor(pointer.room_id)) {
      restoreCpuDifficulty();
      pointer.room_id = null;
      savePointer();
      stopPillWatch();
    }
  }

  function startPillWatch() {
    if (pillTimer || !pointer || !pointer.room_id) return;
    pillTimer = setInterval(pillTick, 1000);
    pillTick();
  }

  function stopPillWatch() {
    if (pillTimer) { clearInterval(pillTimer); pillTimer = null; }
    hidePill();
  }

  // ── Menu tiles ───────────────────────────────────────

  /** With a run under way the menu tile reads "Continue Tour · Stop n of 5". */
  function syncHubTiles() {
    const active = !!(pointer && run && run.status === 'active' && packReady());
    ['btn-hub-tour', 'btn-auth-tour'].forEach((id) => {
      const btn = $(id);
      const title = btn?.querySelector('.llc-menu-item-title');
      const sub = btn?.querySelector('.llc-menu-item-sub');
      if (!title || !sub) return;
      if (active) {
        [title, sub].forEach((node) => {
          const key = node.getAttribute('data-i18n');
          if (!key) return;
          node.dataset.tourI18n = key;
          node.dataset.tourText = node.textContent;
          node.removeAttribute('data-i18n');
        });
        title.textContent = tx(['home', 'continue']);
        sub.textContent = tx(['home', 'continueSub'], { n: stopNumber(run), total: Number(run.total) || 5 });
      } else if (title.dataset.tourI18n || sub.dataset.tourI18n) {
        [title, sub].forEach((node) => {
          if (!node.dataset.tourI18n) return;
          node.setAttribute('data-i18n', node.dataset.tourI18n);
          node.textContent = node.dataset.tourText || '';
          delete node.dataset.tourI18n;
          delete node.dataset.tourText;
        });
        try { global.LLTCG_I18N?.applyI18n?.(btn); } catch (e) { /* ignore */ }
      }
    });
  }

  /** Find out quietly where a saved run stands (page load, signing in, coming back to the menu). */
  async function resumeQuiet() {
    if (!pointer || busy || opening) return;
    try { await ensureLoaded(); } catch (e) { return; }
    const before = runSignature();
    await refreshState();
    syncHubTiles();
    if (!tourActive() || busy || opening || result) return;
    if (!pointer || runSignature() !== before || view === 'loading' || view === 'error') showRunView();
  }

  function runSignature() {
    if (!run) return '';
    return [run.run_id, run.status, run.stage, run.stop, run.attempt, run.stamina,
      (run.swaps || []).length, run.coins && run.coins.state, run.room && run.room.room_id].join('|');
  }

  function onAuthReady() {
    if (!pointer) return;
    // A different login than the one the run view was fetched under: whose run it is may have changed.
    if (run && Date.now() - lastStateAt < STATE_FRESH_MS && stateAuth === authKey()) { syncHubTiles(); return; }
    void resumeQuiet();
  }

  // ── Wiring ───────────────────────────────────────────

  function onClick(ev) {
    const btn = ev.target.closest?.('[data-tour-act]');
    if (!btn || btn.disabled) return;
    const act = btn.getAttribute('data-tour-act');
    if (act !== 'menu') toggleMenu(false);
    switch (act) {
      case 'leave': leaveToMenu(); break;
      case 'reload': void open(); break;
      case 'forget-run':
        if (busy || !pointer) break;
        askConfirm(tx(['error', 'forgetTitle']), tx(['error', 'forgetBody']), tx(['error', 'startNew']), tx(['error', 'forgetNo']), forgetBrokenRun);
        break;
      case 'to-setup': startSetup(pendingCode); render(); break;
      case 'to-home': if (!busy) { view = 'home'; render(); } break;
      case 'cards-retry':
        catalogFailed = false;
        void ensureCatalog().then(() => { if (tourActive() && view === 'setup') render(); });
        break;
      case 'starter': {
        if (busy) break;
        const key = btn.getAttribute('data-tour-key');
        if (SEED_STARTERS.indexOf(key) < 0) break;
        if (setupUi.check && setupUi.check.ok && setupUi.check.starter !== key) break;
        setupUi.starter = key;
        syncSetupUi();
        break;
      }
      case 'begin': void beginTour(); break;
      case 'card': openCard(btn.getAttribute('data-tour-card')); break;
      case 'copy': void copyCode(); break;
      case 'share': void shareCode(); break;
      case 'menu': toggleMenu(); break;
      case 'deck': openSheet('deck'); break;
      case 'sheet-close': closeSheet(); break;
      case 'start-stop': void startStop(); break;
      case 'forfeit':
        askConfirm(tx(['route', 'forfeit']), tx(['route', 'forfeitConfirm']), tx(['route', 'forfeit']), tx(['route', 'abandonNo']),
          () => endFromRoute('tour_forfeit_stop'));
        break;
      case 'abandon':
        askConfirm(tx(['route', 'abandonConfirmTitle']),
          // Only a signed-in player on their own Tour has Coins coming; nobody else is told about them.
          run && run.signed_in !== false && run.mine !== false ? tx(['route', 'abandonConfirmBodyCoins']) : tx(['route', 'abandonConfirmBody']),
          tx(['route', 'abandonYes']), tx(['route', 'abandonNo']),
          () => endFromRoute('tour_abandon'));
        break;
      case 'confirm-no': closeConfirm(); break;
      case 'confirm-yes': {
        const go = confirmYes;
        closeConfirm();
        if (typeof go === 'function') void go();
        break;
      }
      case 'offer': pickOffer(Number(btn.getAttribute('data-tour-i'))); break;
      case 'change': if (!busy) openSheet('out'); break;
      case 'out': pickOut(Number(btn.getAttribute('data-tour-i'))); break;
      case 'draft-confirm': void draftPick(false); break;
      case 'draft-skip': void draftPick(true); break;
      case 'again': {
        if (busy || !run) break;
        const seed = run.seed;
        void beginTour(seed);
        break;
      }
      case 'new-tour':
        if (busy) break;
        leaveSummary(false);
        startSetup(pendingCode);
        render();
        break;
      case 'summary-menu':
        if (busy) break;
        leaveSummary(true);
        leaveToMenu();
        break;
      case 'result-retry': void settleResult(); break;
      case 'result-continue': continueFromResult(false); break;
      case 'result-leave': continueFromResult(true); break;
      default: break;
    }
  }

  function readUrlCode() {
    try {
      const raw = new URLSearchParams(global.location.search).get('tour');
      if (!raw) return '';
      // Exactly a code: shown the usual way. Anything longer or shorter is kept as it came, so Setup
      // says the code is wrong instead of quietly using its first eight characters.
      return seedNormalize(raw).length === 8 ? seedFormat(raw) : String(raw).trim().slice(0, 24);
    } catch (e) { return ''; }
  }

  /** A shared link (?tour=CODE) opens Setup with the code filled in, once the menu is up. It never starts a run. */
  function scheduleAutoOpen() {
    let tries = 0;
    autoOpenTimer = setInterval(() => {
      tries++;
      const active = document.querySelector('.screen.active')?.id || '';
      const g = G();
      const menuUp = active === 'screen-hub'
        || (active === 'screen-auth' && $('auth-status')?.getAttribute('data-auth-boot') === 'done');
      const giveUp = tries > 60 || pointer || active === 'screen-game' || active === 'screen-tour' || (g && g.roomId);
      if (!menuUp && !giveUp) return;
      clearInterval(autoOpenTimer);
      autoOpenTimer = null;
      if (menuUp && !giveUp) void open();
    }, 700);
  }

  function init() {
    pointer = readPointer();
    pendingCode = readUrlCode();
    const root = $('tour-root');
    if (root) {
      root.addEventListener('click', onClick);
      root.addEventListener('input', (ev) => {
        if (ev.target && ev.target.id === 'tour-seed-input') onSeedInput(ev.target.value);
      });
      root.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' && ev.target && ev.target.id === 'tour-seed-input') { ev.preventDefault(); void beginTour(); }
        else onStarterKey(ev);
      });
      root.addEventListener('load', onImgLoad, true);
      root.addEventListener('error', onImgError, true);
    }
    $('overlay-tour-result')?.addEventListener('click', onClick);
    $('btn-hub-tour')?.addEventListener('click', () => { void open(); });
    $('btn-auth-tour')?.addEventListener('click', () => { void open(); });
    // For now the only way in: the Admin screen (the menu tiles above stay hidden, and the
    // server answers every Tour action with tour_unavailable for anyone but the owner).
    $('btn-admin-tour')?.addEventListener('click', () => { void open(); });
    document.addEventListener('click', (ev) => {
      if (!ev.target.closest?.('.tour-more')) toggleMenu(false);
    });
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Tab') { try { onDialogTab(ev); } catch (e) { /* ignore */ } return; }
      if (ev.key !== 'Escape') return;
      if ($('modal-card')?.classList.contains('open')) return;
      if ($('overlay-tour-confirm')?.classList.contains('open')) closeConfirm();
      else if (sheetKind) closeSheet();
      else toggleMenu(false);
    });
    try {
      global.LLTCG_I18N?.onLocaleChange?.(() => {
        packLocale = null;
        if (!packReady() && !pointer) return;
        ensureLoaded().then(() => {
          syncHubTiles();
          if (tourActive()) render();
          if (sheetKind) renderSheet();
          if (result) renderResult();
          if (pillTimer) pillTick();
        }).catch(() => {});
      });
    } catch (e) { /* ignore */ }
    global.addEventListener('tcg:auth-ready', onAuthReady);
    global.addEventListener('storage', onStorage);
    if (pointer) {
      if (pointer.room_id) startPillWatch();
      void resumeQuiet();
    } else if (pendingCode && debugOn()) {
      scheduleAutoOpen();
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  global.TourMode = {
    open,
    onMatchFinished,
    isOpen: tourActive,
    _debug: {
      get run() { return run; },
      get pointer() { return pointer ? Object.assign({}, pointer) : null; },
      get view() { return view; },
      get result() { return result ? Object.assign({}, result) : null; },
      refresh: () => refreshState(),
      seedNormalize,
      seedCheck,
      seedFormat,
    },
  };
})(typeof window !== 'undefined' ? window : globalThis);
