/**
 * Live Tour: a run against the CPU along a branching map, with one deck that changes on the way.
 *
 * The server owns the run (map, results, deck, Coins, Tour Medals, upgrades). This module shows the
 * run view that every Tour action returns (map, route choice, match stop, draft, shop, summary) and
 * starts each stop's match from it; it never reports a result. The account's permanent upgrades have
 * their own screen (tour_meta), reached from the Tour's first screen.
 * Every word shown to the player lives in tour_<locale>.json.
 *
 * Nothing about a run is kept on window.G: that object is wiped between matches. The run is
 * found again after a reload through the small pointer in localStorage (POINTER_KEY).
 */
(function (global) {
  'use strict';

  const PACK_VERSION = 20;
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
  /** Spotlight levels (handicaps chosen before a run) and the percent of Tour Medals each adds. The server holds the same table. */
  const SPOTLIGHT = { cpu_up: 20, low_stamina: 15, no_retry: 25, pricey: 10, no_reroll: 10, strong_opp: 20, early_lives: 15 };
  let setupUi = { starter: null, code: '', check: null, serverCode: '', spot: [], charm: '', spare: '' };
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
  let missionsSyncedFor = null;
  let catalogWait = null;
  let catalogFailed = false;
  let autoOpenTimer = null;
  /** The node the player is looking at while a route choice is due: { runId, stop, lane }. */
  let routeUi = null;
  /** The shop card being bought: { runId, stop, pick, replace }. */
  let shopUi = null;
  /** The gacha card on the table: { runId, stop, rolls, no, pick, replace }. */
  let gachaUi = null;
  /** The workshop choice so far: { runId, stop, bought, card, choice }. */
  let workUi = null;
  /** The Skill Studio choice so far: { runId, stop, key, skill, card }. */
  let studioUi = null;
  /** The Upgrades screen: state 'idle' | 'loading' | 'ready' | 'signin' | 'error'; data = the last "meta" answer. */
  let metaUi = { state: 'idle', data: null, code: '' };
  let metaSeq = 0;
  // Past Tours: the list, and the one being looked at.
  let archUi = { state: 'idle', list: null, entry: null, code: '' };
  let archSeq = 0;
  let lastMapKey = '';
  /** The change being chosen at the Intermission: { runId, leg, rolls, card, choice }. */
  let modUi = null;
  /** The screen the Charms list was opened from. */
  let charmsFrom = '';

  const MATCH_KINDS = ['sprint', 'head', 'encore', 'boss', 'elite'];
  const MAP_ROW_PX = 88;
  const MAP_TOP_PX = 32;
  /** One 24x24 path per kind of stop: drawn shapes, no picture files. */
  const KIND_ICONS = {
    sprint: 'M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z',
    head: 'M12 14c1.66 0 3-1.34 3-3V5c0-1.66-1.34-3-3-3S9 3.34 9 5v6c0 1.66 1.34 3 3 3zm5.3-3c0 3-2.54 5.1-5.3 5.1S6.7 14 6.7 11H5c0 3.41 2.72 6.23 6 6.72V21h2v-3.28c3.28-.48 6-3.3 6-6.72h-1.7z',
    encore: 'M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z',
    boss: 'M3 18h18v2H3v-2zM3 7l4.5 4L12 4l4.5 7L21 7l-1.5 9h-15L3 7z',
    shop: 'M18 6h-2c0-2.21-1.79-4-4-4S8 3.79 8 6H6c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-6-2c1.1 0 2 .9 2 2h-4c0-1.1.9-2 2-2zm0 9c-2.21 0-4-1.79-4-4h2c0 1.1.9 2 2 2s2-.9 2-2h2c0 2.21-1.79 4-4 4z',
    rest: 'M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z',
    elite: 'M7 2v11h3v9l7-12h-4l4-8z',
    gacha: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM7.5 18c-.83 0-1.5-.67-1.5-1.5S6.67 15 7.5 15s1.5.67 1.5 1.5S8.33 18 7.5 18zm0-9C6.67 9 6 8.33 6 7.5S6.67 6 7.5 6 9 6.67 9 7.5 8.33 9 7.5 9zm4.5 4.5c-.83 0-1.5-.67-1.5-1.5s.67-1.5 1.5-1.5 1.5.67 1.5 1.5-.67 1.5-1.5 1.5zm4.5 4.5c-.83 0-1.5-.67-1.5-1.5s.67-1.5 1.5-1.5 1.5.67 1.5 1.5-.67 1.5-1.5 1.5zm0-9c-.83 0-1.5-.67-1.5-1.5S15.67 6 16.5 6s1.5.67 1.5 1.5S17.33 9 16.5 9z',
    workshop: 'M22.7 19l-9.1-9.1c.9-2.3.4-5-1.5-6.9-2-2-5-2.4-7.4-1.3L9 6 6 9 1.6 4.7C.4 7.1.9 10.1 2.9 12.1c1.9 1.9 4.6 2.4 6.9 1.5l9.1 9.1c.4.4 1 .4 1.4 0l2.3-2.3c.5-.4.5-1.1.1-1.4z',
    studio: 'M19 9l1.25-2.75L23 5l-2.75-1.25L19 1l-1.25 2.75L15 5l2.75 1.25L19 9zm-7.5.5L9 4 6.5 9.5 1 12l5.5 2.5L9 20l2.5-5.5L17 12l-5.5-2.5zM19 15l-1.25 2.75L15 19l2.75 1.25L19 23l1.25-2.75L23 19l-2.75-1.25L19 15z',
    hidden: 'M11 18h2v-2h-2v2zm1-16C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0-14c-2.21 0-4 1.79-4 4h2c0-1.1.9-2 2-2s2 .9 2 2c0 2-3 1.75-3 5h2c0-2.25 3-2.5 3-5 0-2.21-1.79-4-4-4z',
    event: 'M11 18h2v-2h-2v2zm1-16C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm0-14c-2.21 0-4 1.79-4 4h2c0-1.1.9-2 2-2s2 .9 2 2c0 2-3 1.75-3 5h2c0-2.25 3-2.5 3-5 0-2.21-1.79-4-4-4z',
  };

  /** The game's own icon for each kind of card change (icons/), the Hearts by colour, and each badge's glow. */
  const MOD_ICONS = { blade: 'icon_blade.png', heart: '', discount: 'icon_energy.png', score: 'sp_score.png', easier: '', skill: '' };
  const MOD_HEARTS = { pink: 'heart01.png', red: 'heart02.png', yellow: 'heart03.png', green: 'heart04.png', blue: 'heart05.png', purple: 'heart06.png', any: 'heart00.png' };
  const MOD_COLORS = { pink: '#ff7eb6', red: '#ff5a5a', yellow: '#ffd23f', green: '#4cd97b', blue: '#4aa8ff', purple: '#b47cff', any: '#d5dbe6' };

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
    routeUi = null;
    shopUi = null;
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
    routeUi = null;
    shopUi = null;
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
    noteRest();
    noteEvent();
    if (packReady() && !result) charms()?.notePop(run);
    syncHubTiles();
  }

  function restText(lr) {
    if (!lr || lr.kind !== 'rest') return '';
    if (Number(lr.stamina_delta) > 0) return tx(['rest', 'stamina']);
    if (Number(lr.medals_delta) > 0) return tx(['rest', 'medals'], { n: Number(lr.medals_delta) });
    return '';
  }

  /** A rest stop is only ever entered by a route choice: say once what it gave. */
  function noteRest() {
    if (!run || !pointer) return;
    const lr = run.last_result;
    if (!lr || lr.kind !== 'rest') return;
    const key = String(lr.stop);
    if (pointer.rest_seen === key) return;
    pointer.rest_seen = key;
    savePointer();
    if (run.status === 'active' && !result && packReady()) notifyOk(restText(lr), 4200);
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
      case 'route_invalid': return tx(['error', 'routeInvalid']);
      case 'item_invalid': return tx(['error', 'itemInvalid']);
      case 'medals_short': return tx(['error', 'medalsShort']);
      case 'replace_invalid': return tx(['error', 'replaceInvalid']);
      case 'upgrade_maxed': return tx(['error', 'upgradeMaxed']);
      case 'charm_invalid': return tx(['error', 'charmInvalid']);
      case 'pick_invalid': return (view === 'backstage' || view === 'workshop' || view === 'gacha' || view === 'event' || view === 'studio') ? tx(['error', 'pickInvalid']) : tx(['error', 'generic']);
      case 'sign_in_required': return tx(['meta', 'signIn']);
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
      + (o.mods && o.mods.length ? modBadgesHtml(o.mods) : '')
      + (o.badge ? '<span class="tour-badge">' + esc(o.badge) + '</span>' : '')
      + (o.count > 1 ? '<span class="tour-count" aria-hidden="true">×' + o.count + '</span>' : '')
      + (o.withName ? '<span class="tour-cardname">' + esc(name) + '</span>' : '')
      + '</button>';
  }

  // ── Card changes (made at the Intermission, for this Tour only) ──

  function modColor(m) {
    const c = String(m && m.color || '');
    return c === 'gray' ? 'any' : c;
  }

  /** "+1 Blade", "Costs 2 less", ... */
  function modText(m) {
    if (!m) return '';
    const color = modColor(m);
    return tx(['mod', String(m.type || '')], { n: Math.max(1, Number(m.value) || 1), color: color ? tx(['color', color]) : '' });
  }

  function modShort(m) {
    const n = Math.max(1, Number(m && m.value) || 1);
    return (m.type === 'discount' || m.type === 'easier' ? '\u2212' : '+') + n;
  }

  /** One glowing badge: the drawn icon of the change and its amount. */
  function modBadgeHtml(m) {
    const type = String(m && m.type || '');
    if (!(type in MOD_ICONS)) return '';
    // A learned skill has no icon in the game: a drawn spark.
    if (type === 'skill') {
      return '<span class="tour-mod is-skill" aria-hidden="true"><svg class="tour-mod-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="' + KIND_ICONS.studio + '"/></svg></span>';
    }
    const tint = MOD_COLORS[modColor(m)] || '';
    return '<span class="tour-mod is-' + esc(type) + '"' + (tint ? ' style="--tour-mod-c:' + tint + '"' : '') + ' aria-hidden="true">'
      + '<img class="tour-mod-ico" src="icons/' + (MOD_ICONS[type] || MOD_HEARTS[modColor(m)] || MOD_HEARTS.any) + '" alt="" decoding="async">'
      + '<span class="tour-mod-n">' + modShort(m) + '</span></span>';
  }

  /** The badges of a card's changes, read out as one sentence. */
  function modBadgesHtml(mods, cls) {
    const list = (Array.isArray(mods) ? mods : []).filter((m) => m && (String(m.type || '') in MOD_ICONS));
    if (!list.length) return '';
    const said = packReady() ? tx(['intermission', 'modsAria'], { list: list.map(modText).join(', ') }) : '';
    return '<span class="tour-mods' + (cls ? ' ' + cls : '') + '" role="img" aria-label="' + esc(said) + '" title="' + esc(said) + '">'
      + list.map(modBadgeHtml).join('') + '</span>';
  }

  // ── Learned skills (a skill of another card, taught at a Skill Studio) ──

  /** The printed line of a skill: the text of the card it comes from, in the player's language. */
  function skillText(src, line) {
    const c = cardOf(src);
    if (!c) { wantCatalog(); return ''; }
    const lines = (t) => String(t || '').split('\n').map((l) => l.trim()).filter(Boolean);
    const en = lines(c.text);
    const loc = locale();
    const own = loc === 'en' ? en : lines(c[loc === 'ja' ? 'text_jp' : 'text_' + loc]);
    return (own.length === en.length ? own[line] : '') || en[line] || '';
  }

  /** A place for a skill's text. paintSkillTexts draws the game's own icons into it. */
  function skillTextHtml(src, line) {
    return '<span class="tour-skilltext" data-tour-src="' + esc(src) + '" data-tour-line="' + (Number(line) || 0) + '">' + esc(skillText(src, Number(line) || 0)) + '</span>';
  }

  function paintSkillTexts(scope) {
    if (!scope || typeof scope.querySelectorAll !== 'function') return;
    scope.querySelectorAll('.tour-skilltext[data-tour-src]').forEach((el) => {
      const text = skillText(el.getAttribute('data-tour-src'), Number(el.getAttribute('data-tour-line')) || 0);
      if (!text) return;
      try {
        if (typeof global.renderCardRulesText === 'function') { global.renderCardRulesText(text, el); return; }
      } catch (e) { /* plain text below */ }
      el.textContent = text;
    });
  }

  /** For a prompt raised by a learned skill: its text in the player's language. */
  function graftPromptText(ability) {
    return ability && ability.tour_graft && ability.tour_src ? skillText(String(ability.tour_src), Number(ability.tour_line) || 0) : '';
  }

  /** "Name: text" for every learned skill among some card changes. */
  function skillLinesHtml(rows) {
    const list = [];
    rows.forEach((r) => (r.mods || []).forEach((m) => { if (m && m.type === 'skill' && m.src) list.push({ no: r.no, m }); }));
    if (!list.length) return '';
    return '<h4 class="tour-h4">' + esc(tx(['studio', 'deckTitle'])) + '</h4><ul class="tour-skilllist">'
      + list.map((x) => '<li>' + modBadgeHtml(x.m) + '<span><b>' + esc(cardName(x.no)) + '</b> ' + skillTextHtml(x.m.src, x.m.line) + '</span></li>').join('')
      + '</ul>';
  }

  /** The changes this Tour has made to the deck card at a position. */
  function modsAt(index) {
    return (run && Array.isArray(run.mods) ? run.mods : []).filter((m) => m && Number(m.index) === index);
  }

  /** For the match board: the badges of a card that carries Tour changes, or null. */
  function cardBadgesEl(card) {
    const mods = card && Array.isArray(card.tour_mods) ? card.tour_mods : null;
    if (!mods || !mods.length) return null;
    const html = modBadgesHtml(mods, 'tour-mods--board');
    if (!html) return null;
    const box = document.createElement('div');
    box.innerHTML = html;
    return box.firstChild;
  }

  /** For the card details panel of a match: one line per change, under the card's numbers. */
  function fillCardMods(prefix, card) {
    const stats = $(prefix + '-stats');
    if (!stats || !stats.parentNode) return;
    const id = prefix + '-tour-mods';
    let box = $(id);
    const mods = card && Array.isArray(card.tour_mods) ? card.tour_mods.filter((m) => m && (String(m.type || '') in MOD_ICONS)) : [];
    if (!mods.length || !packReady()) { if (box) box.remove(); return; }
    if (!box) {
      box = document.createElement('div');
      box.id = id;
      box.className = 'tour-modlines';
      stats.parentNode.insertBefore(box, stats.nextSibling);
    }
    box.innerHTML = '<span class="tour-modlines-h">' + esc(tx(['intermission', 'modsLabel'])) + '</span>'
      + mods.map((m) => '<span class="tour-modline">' + modBadgeHtml(m) + '<span>' + esc(modText(m))
        + (m.type === 'skill' && m.src ? ': ' + skillTextHtml(m.src, m.line) : '') + '</span></span>').join('');
    paintSkillTexts(box);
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

  /** The idol charm screens and pieces (client/js/tour-charms.js), or null when that file did not load. */
  function charms() {
    return global.TourCharms || null;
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
    // A new Tour's code is shown once the Tour is over; until then the server does not send it.
    if (!run.seed) return '';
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
    const total = Number(r.total) || 7;
    return Math.min(total, (Number(r.stop) || 0) + 1 + (r.stage === 'draft' ? 1 : 0));
  }

  function isMatchKind(kind) {
    return MATCH_KINDS.indexOf(String(kind || '')) >= 0;
  }

  /** The stop the run stands on, once one is chosen (while a route choice is due there is none). */
  function currentStop() {
    return (run && run.stops || []).find((s) => s && s.state === 'current' && s.kind !== 'route') || null;
  }

  function stopsWon() {
    return (run && run.stops || []).filter((s) => s && s.state === 'won').length;
  }

  function mapLayers() {
    const layers = run && run.map && run.map.layers;
    return Array.isArray(layers) ? layers : [];
  }

  function walletHave() {
    return Math.max(0, Number(run && run.wallet && run.wallet.have) || 0);
  }

  /** Coins only reach a signed-in player on their own Tour. */
  function earnsCoins() {
    return !!run && run.signed_in !== false && run.mine !== false && !run.from_code;
  }

  function venueName(venue, kind) {
    return tx(['venue', String(venue || '')]) || tx(['kind', String(kind || '')]);
  }

  function iconHtml(kind) {
    const d = KIND_ICONS[String(kind || '')] || KIND_ICONS.sprint;
    return '<svg class="tour-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' + d + '"/></svg>';
  }

  /** A Tour Medal amount: a drawn coin and the number. The words around it come from the caller. */
  function medalHtml(n) {
    return '<span class="tour-medals"><span class="tour-medal" aria-hidden="true"></span>'
      + '<span class="tour-medals-n">' + esc(String(Math.max(0, Number(n) || 0))) + '</span></span>';
  }

  function upgradeName(id) {
    return tx(['upgradeName', String(id || '')]) || String(id || '');
  }

  /** Stamina, Tour Medals in hand and the run upgrades owned: shown wherever the run's state is. */
  function hudHtml(withCoins) {
    const coins = run.coins && Number(run.coins.earned) || 0;
    const have = walletHave();
    let h = '<div class="tour-status-row">'
      + '<span class="tour-stamina"><span class="tour-label">' + esc(tx(['route', 'stamina'])) + '</span>'
      + heartsHtml(run.stamina, run.stamina_max, false) + '</span>'
      + '<span class="tour-wallet" role="img" aria-label="' + esc(tx(['route', 'medalsAria'], { n: have })) + '">'
      + '<span class="tour-label" aria-hidden="true">' + esc(tx(['route', 'medals'])) + '</span>' + medalHtml(have) + '</span>'
      + (withCoins && earnsCoins() ? '<span class="tour-coins">' + esc(tx(['route', 'coins'], { n: coins })) + '</span>' : '')
      + '</div>';
    const deckBonus = run.starter ? tx(['deckBonus', String(run.starter)]) : '';
    if (deckBonus) h += '<p class="tour-note tour-deckbonus-line"><span class="tour-label">' + esc(tx(['setup', 'bonus'])) + '</span> ' + esc(deckBonus) + '</p>';
    const perks = Array.isArray(run.perks) ? run.perks.filter(Boolean) : [];
    if (perks.length) {
      h += '<div class="tour-perks"><span class="tour-label">' + esc(tx(['route', 'perks'])) + '</span>'
        + '<ul class="tour-perk-list">' + perks.map((id) => '<li class="tour-chip tour-perk" title="' + esc(tx(['upgradeDesc', String(id)])) + '">'
          + esc(upgradeName(id)) + '</li>').join('') + '</ul></div>';
    }
    const bag = runArmed().concat(runItems());
    if (bag.length) {
      h += '<div class="tour-perks tour-bag"><span class="tour-label">' + esc(tx(['items', 'bag'])) + '</span>'
        + '<ul class="tour-perk-list">' + bag.map((id) => '<li class="tour-chip tour-perk tour-bag-item" title="' + esc(tx(['toolDesc', String(id)])) + '">'
          + esc(toolName(id)) + '</li>').join('') + '</ul></div>';
    }
    h += tipRowHtml(tx(['relics', 'label']), 'tour-relic', runRelics().map((id) => ({ text: tx(['relicName', String(id)]), tip: tx(['relicDesc', String(id)]) })));
    h += tipRowHtml(tx(['relics', 'curses']), 'tour-curse', runCurses().map((id) => ({ text: tx(['curseName', String(id)]), tip: tx(['curseDesc', String(id)]) + ' ' + tx(['relics', 'curseEnds']) })));
    const spot = runSpot();
    if (spot.length) {
      const chips = spot.map((id) => ({ text: tx(['spotName', String(id)]), tip: tx(['spotDesc', String(id)]) }));
      chips.push({ text: tx(['spotlight', 'bonus'], { n: Number(run.spotlight.pct) || 0 }), tip: tx(['spotlight', 'total'], { n: Number(run.spotlight.pct) || 0 }) });
      h += tipRowHtml(tx(['spotlight', 'label']), 'tour-spotchip', chips);
    }
    h += charms()?.hudHtml(run) || '';
    const sets = run.sets;
    const need = sets && Array.isArray(sets.need) ? sets.need.map(Number) : [];
    if (sets && sets.unit && need.length === 2 && need[0] > 0) {
      const tier = Number(sets.tier) || 0;
      const vars = { unit: String(sets.unit), n: Number(sets.count) || 0, need: need[Math.min(tier, 1)], a: need[0], b: need[1] };
      const text = tx(['sets', 'chip'], vars) + (tier >= 2 ? ' \u00b7 ' + tx(['sets', 'on2']) : (tier === 1 ? ' \u00b7 ' + tx(['sets', 'on1']) : ''));
      h += tipRowHtml(tx(['sets', 'label']), 'tour-setchip' + (tier > 0 ? ' is-on' : ''), [{ text, tip: tx(['sets', 'tip'], vars) }]);
    }
    return h;
  }

  /** Cards in the offer after a won match: three, one more with the Nijigasaki deck's bonus. */
  function offerCards() {
    return run && run.starter === 'nijigasaki' ? 4 : 3;
  }

  function runRelics() {
    return run && Array.isArray(run.relics) ? run.relics.filter(Boolean) : [];
  }

  function runCurses() {
    return run && Array.isArray(run.curses) ? run.curses.filter(Boolean) : [];
  }

  function runSpot() {
    return run && run.spotlight && Array.isArray(run.spotlight.levels) ? run.spotlight.levels.filter(Boolean) : [];
  }

  /** A labelled row of chips; tapping a chip says what it does. */
  function tipRowHtml(label, cls, chips) {
    if (!chips.length) return '';
    return '<div class="tour-perks tour-tips"><span class="tour-label">' + esc(label) + '</span>'
      + '<ul class="tour-perk-list">' + chips.map((c) => '<li><button type="button" class="tour-chip tour-tipchip ' + cls + '"'
        + ' data-tour-act="tip" data-tour-tip="' + esc(c.tip) + '" title="' + esc(c.tip) + '">' + esc(c.text) + '</button></li>').join('') + '</ul></div>';
  }

  /** The Spotlight levels chosen on Setup, in table order. */
  function setupSpot() {
    const on = Array.isArray(setupUi.spot) ? setupUi.spot : [];
    return Object.keys(SPOTLIGHT).filter((id) => on.indexOf(id) >= 0);
  }

  /** What winning and losing a match stop bring. */
  function rewardHtml(kind, pay) {
    const boss = kind === 'boss';
    const coins = pay ? Number(pay.coins) || 0 : 0;
    const medals = pay ? Number(pay.medals) || 0 : 0;
    let win;
    if (coins <= 0 && medals <= 0) win = boss ? tx(['reward', 'winBoss']) : tx(['reward', 'win'], { cards: offerCards() });
    else if (earnsCoins() && coins > 0) win = boss ? tx(['reward', 'winBossPay'], { coins, medals }) : tx(['reward', 'winPay'], { coins, medals, cards: offerCards() });
    else win = boss ? tx(['reward', 'winBossPayGuest'], { medals }) : tx(['reward', 'winPayGuest'], { medals, cards: offerCards() });
    return '<ul class="tour-rewards">'
      + '<li class="is-win">' + esc(win) + '</li>'
      + '<li class="is-lose">' + esc(tx(['reward', 'lose'])) + '</li>'
      + '</ul>';
  }

  function oppHtml(opp, tier) {
    if (!opp || typeof opp !== 'object') return '';
    const name = opp.starter ? deckName(opp.starter, opp.deck_label) : String(opp.deck_label || opp.group || '');
    return '<p class="tour-opp"><span class="tour-label">' + esc(tx(['route', 'opponent'])) + '</span>'
      + '<span class="tour-opp-name">' + esc(name) + '</span>'
      + (tier ? '<span class="tour-chip">' + esc(tx(['difficulty', String(tier)]) || tier) + '</span>' : '')
      + '</p>';
  }

  /** What a match is played for. A boss that starts level with the player (the first map) reads differently. */
  function stakesText(st) {
    const kind = String((st && st.kind) || '');
    if (kind === 'boss' && st.head && !(Number(st.head.p2) > 0)) return tx(['stakes', 'bossEven']) || tx(['stakes', kind]);
    return tx(['stakes', kind]);
  }

  /** Name and effect of a match's Stage Rule ({id, numbers...}), in the player's language. */
  function ruleText(rule) {
    const id = String((rule && rule.id) || '');
    const name = id ? tx(['ruleName', id]) : '';
    if (!name) return null;
    const vars = {
      n: rule.energy || rule.energy_turn || rule.draw || rule.sale_by || rule.big_by || rule.yell || rule.cards || 0,
      until: rule.sale_until || 0,
      min: rule.big_min || 0,
    };
    return { name: name, desc: tx(['ruleDesc', id], vars) };
  }

  function ruleHtml(rule) {
    const r = ruleText(rule);
    if (!r) return '';
    return '<p class="tour-note tour-rule"><span class="tour-chip tour-chip--rule">\u2605 ' + esc(tx(['rule', 'label'])) + '</span> '
      + '<strong class="tour-rule-name">' + esc(r.name) + '</strong> <span class="tour-rule-desc">' + esc(r.desc) + '</span></p>';
  }

  function stopDetailHtml(st) {
    const kind = String(st.kind || '');
    let h = '<div class="tour-stop-detail">';
    const stakes = stakesText(st);
    if (stakes) h += '<p class="tour-stakes">' + esc(stakes) + '</p>';
    h += ruleHtml(st.rule);
    if (kind === 'boss') {
      h += '<p class="tour-note">' + esc(runSpot().indexOf('no_retry') >= 0 ? tx(['stakes', 'bossNoRetry']) : tx(['stakes', 'bossRetry']));
      const lost = Number(st.attempts_lost) || 0;
      if (lost > 0) h += ' <span class="tour-chip">' + esc(tx(['route', 'attempt'], { n: lost + 1 })) + '</span>';
      h += '</p>';
    }
    h += rewardHtml(kind, st.pay);
    if (st.elite && st.elite.item) h += '<p class="tour-note tour-prize">' + esc(tx(['reward', 'elitePrize'], { name: toolName(st.elite.item) })) + '</p>';
    const mine = st.my_stage;
    if (mine && mine.sure) h += '<p class="tour-headstart">' + esc(tx(['route', 'myStageSure'])) + '</p>';
    else if (mine && Number(mine.chance) > 0) h += '<p class="tour-headstart">' + esc(tx(['route', 'myStageChance'], { n: Number(mine.chance) })) + '</p>';
    const opp = st.opp;
    h += oppHtml(opp, String(st.cpu_difficulty || ''));
    // Every opponent starts with Members on Stage; an older answer only named the Dome's one.
    const onStage = Array.isArray(st.stage) ? st.stage.map((s) => s && s.card).filter(Boolean) : [];
    if (!onStage.length && st.boss && st.boss.stage_card) onStage.push(st.boss.stage_card);
    if (onStage.length) {
      h += '<p class="tour-label">' + esc(tx(['route', 'bossStage'])) + '</p>'
        + '<div class="tour-faces">' + onStage.map((no) => cardBtnHtml(no, { withName: true })).join('') + '</div>';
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

  /** The match stop the run stands on: what it takes, what it pays, who waits there. */
  function stopCardHtml(st) {
    const n = (Number(st.index) || 0) + 1;
    return '<section class="tour-stop tour-stop--card is-current" aria-current="step">'
      + '<span class="tour-stop-mark" aria-hidden="true">' + iconHtml(st.kind) + '</span>'
      + '<div class="tour-stop-body">'
      + '<p class="tour-stop-head">'
      + '<span class="tour-stop-venue">' + esc(venueName(st.venue, st.kind) || tx(['route', 'stop'], { n })) + '</span>'
      + '<span class="tour-stop-num">' + esc(tx(['route', 'stop'], { n })) + '</span>'
      + (st.kind === 'elite' ? '<span class="tour-chip tour-chip--elite">' + esc(tx(['kind', 'elite'])) + '</span>' : '')
      + '<span class="tour-stop-state">' + esc(run.room ? tx(['route', 'stateLive']) : tx(['route', 'stateCurrent'])) + '</span>'
      + '</p>'
      + stopDetailHtml(st)
      + '</div></section>';
  }

  /** A plain list of the stops taken. Only for a run that has no map (one from before the map existed). */
  function stopsHtml(expand) {
    let h = '<ol class="tour-stops">';
    (run.stops || []).forEach((st) => {
      if (!st || st.kind === 'route') return;
      const n = (Number(st.index) || 0) + 1;
      const state = String(st.state || 'locked');
      const open = state === 'current' && !!run.room;
      let mark = String(n);
      let label = tx(['route', 'stateLocked']);
      if (state === 'won') { mark = '✓'; label = tx(['route', 'stateWon']); }
      else if (state === 'lost') { mark = '✕'; label = tx(['route', 'stateLost']); }
      else if (state === 'visited') { mark = '✓'; label = tx(['map', 'stateVisited']); }
      else if (state === 'current') label = open ? tx(['route', 'stateLive']) : tx(['route', 'stateCurrent']);
      h += '<li class="tour-stop is-' + esc(state) + '"' + (state === 'current' ? ' aria-current="step"' : '') + '>'
        + '<span class="tour-stop-mark" aria-hidden="true">' + esc(mark) + '</span>'
        + '<div class="tour-stop-body">'
        + '<p class="tour-stop-head">'
        + '<span class="tour-stop-venue">' + esc(venueName(st.venue, st.kind) || tx(['route', 'stop'], { n })) + '</span>'
        + '<span class="tour-stop-num">' + esc(tx(['route', 'stop'], { n })) + '</span>'
        + '<span class="tour-stop-state">' + esc(label) + '</span>'
        + '</p>'
        + (expand && state === 'current' && isMatchKind(st.kind) ? stopDetailHtml(st) : '')
        + '</div></li>';
    });
    return h + '</ol>';
  }

  // ── Map ──────────────────────────────────────────────

  /** Keep the looked-at node only while the same route choice is still due. */
  function syncRouteUi() {
    const r = run && run.stage === 'route' ? run.route : null;
    if (!r) { routeUi = null; return; }
    const options = Array.isArray(r.options) ? r.options : [];
    if (!routeUi || routeUi.runId !== run.run_id || routeUi.stop !== r.stop) routeUi = { runId: run.run_id, stop: r.stop, lane: null };
    if (routeUi.lane != null && options.indexOf(routeUi.lane) < 0) routeUi.lane = null;
    // A single way on is still confirmed by the player: it is selected from the start.
    if (routeUi.lane == null && options.length === 1) routeUi.lane = options[0];
  }

  function routeNode() {
    if (!routeUi || routeUi.lane == null) return null;
    const row = mapLayers()[routeUi.stop];
    const node = Array.isArray(row) ? row[routeUi.lane] : null;
    return node && node.state === 'open' ? node : null;
  }

  /**
   * The run's map: one row per layer, the first match at the bottom and the Dome at the top, a line
   * for every way on. While a route choice is due (interactive), the nodes that can be chosen are buttons.
   */
  function mapHtml(interactive) {
    const layers = mapLayers();
    const count = layers.length;
    if (!count) return '';
    const yOf = (i) => (count - 1 - i) * MAP_ROW_PX + MAP_TOP_PX;
    const xOf = (i, lane) => (lane + 0.5) / Math.max(1, layers[i].length) * 100;
    const choosing = !!interactive && run.stage === 'route' && !!routeUi;
    const lines = { off: '', ahead: '', open: '', taken: '' };
    let nodes = '';
    layers.forEach((row, i) => {
      if (!Array.isArray(row)) return;
      const upper = Array.isArray(layers[i + 1]) ? layers[i + 1] : [];
      row.forEach((node, lane) => {
        if (!node) return;
        const state = String(node.state || 'ahead');
        const kind = String(node.kind || '');
        const x = xOf(i, lane);
        const y = yOf(i);
        (Array.isArray(node.next) ? node.next : []).forEach((to) => {
          const b = upper[to];
          if (!b) return;
          const bs = String(b.state || 'ahead');
          const here = state === 'done' || state === 'current';
          let cls = 'ahead';
          if (state === 'off' || bs === 'off') cls = 'off';
          else if (here && (bs === 'done' || bs === 'current')) cls = 'taken';
          else if (bs === 'open') cls = 'open';
          lines[cls] += '<line class="is-' + cls + '" x1="' + x.toFixed(2) + '" y1="' + y + '" x2="' + xOf(i + 1, to).toFixed(2)
            + '" y2="' + yOf(i + 1) + '" vector-effect="non-scaling-stroke"/>';
        });
        const name = venueName(node.venue, kind);
        let cls = 'tour-node is-' + esc(state) + ' is-kind-' + esc(kind) + (node.free ? ' is-free' : '');
        let stateText = tx(['route', 'stateLocked']);
        let badge = '';
        if (state === 'done') {
          if (isMatchKind(kind)) {
            cls += node.won ? ' is-won' : ' is-lost';
            stateText = node.won ? tx(['route', 'stateWon']) : tx(['route', 'stateLost']);
            badge = '<span class="tour-node-badge" aria-hidden="true">' + (node.won ? '✓' : '✕') + '</span>';
          } else {
            stateText = tx(['map', 'stateVisited']);
            badge = '<span class="tour-node-badge" aria-hidden="true">✓</span>';
          }
        } else if (state === 'current') stateText = tx(['map', 'stateCurrent']);
        else if (state === 'open') stateText = tx(['map', 'stateOpen']);
        else if (state === 'off') stateText = tx(['map', 'stateOff']);
        const nodeRule = ruleText(node.rule);
        if (nodeRule) cls += ' has-rule';
        const label = tx(['map', 'nodeAria'], { venue: name, kind: tx(['kind', kind]) || name, state: stateText })
          + (nodeRule ? ' \u00b7 ' + tx(['rule', 'mapMark'], { name: nodeRule.name }) : '');
        const inner = '<span class="tour-node-mark">' + iconHtml(kind) + badge
          + (nodeRule ? '<span class="tour-node-rule" aria-hidden="true">\u2605</span>' : '') + '</span>'
          + '<span class="tour-node-name" aria-hidden="true">' + esc(name) + '</span>';
        const place = ' style="left:' + x.toFixed(2) + '%;top:' + (y - 24) + 'px"';
        if (choosing && state === 'open') {
          const on = routeUi.lane === lane;
          nodes += '<button type="button" class="' + cls + (on ? ' is-on' : '') + '"' + place
            + ' data-tour-act="node" data-tour-i="' + lane + '" data-tour-lock aria-pressed="' + (on ? 'true' : 'false') + '"'
            + ' aria-label="' + esc(label) + '">' + inner + '</button>';
        } else {
          nodes += '<div class="' + cls + '"' + place + ' role="img" aria-label="' + esc(label) + '"'
            + (state === 'current' ? ' aria-current="step"' : '') + '>' + inner + '</div>';
        }
      });
    });
    const height = count * MAP_ROW_PX;
    return '<div class="tour-map-scroll" tabindex="0" role="group" aria-label="' + esc(tx(['map', 'title'])) + '">'
      + '<div class="tour-map" style="height:' + height + 'px">'
      + '<svg class="tour-map-lines" viewBox="0 0 100 ' + height + '" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
      + lines.off + lines.ahead + lines.open + lines.taken + '</svg>'
      + nodes
      + '</div></div>';
  }

  /**
   * Bring the layer the run stands on into view, or keep the map where the player had scrolled it.
   * On a phone the map has no scroll area of its own (it is as tall as its layers), so with "page" set
   * the screen itself moves: a Tour starts at the bottom of the map, and that is what must show first.
   */
  function placeMap(keepTop, page) {
    const root = $('tour-root');
    const box = root?.querySelector('.tour-map-scroll');
    if (!box) return;
    const own = (Number(box.scrollHeight) || 0) > (Number(box.clientHeight) || 0) + 1;
    if (keepTop != null) { if (own) box.scrollTop = keepTop; return; }
    let target = box.querySelector('.tour-node.is-current, .tour-node.is-open');
    if (!target) {
      const done = box.querySelectorAll('.tour-node.is-done');
      target = done.length ? done[done.length - 1] : null;
    }
    if (!target) return;
    if (own) { box.scrollTop = Math.max(0, target.offsetTop + 24 - box.clientHeight / 2); return; }
    const scroller = $('screen-tour');
    if (!page || !scroller || typeof target.getBoundingClientRect !== 'function') return;
    try {
      const bar = root.querySelector('.tour-bar');
      const seen = scroller.clientHeight - (bar ? bar.offsetHeight : 0);
      const at = target.getBoundingClientRect();
      const mid = at.top - scroller.getBoundingClientRect().top + scroller.scrollTop + at.height / 2;
      scroller.scrollTop = Math.max(0, Math.round(mid - seen / 2));
    } catch (e) { /* the screen stays where it is */ }
  }

  /** Scout Report (permanent upgrade): the opponents of the matches further along the map. */
  function scoutHtml() {
    const rows = [];
    mapLayers().forEach((row, i) => {
      const lanes = Array.isArray(row) ? row : [];
      lanes.forEach((node, lane) => {
        if (!node || node.state !== 'ahead' || !node.opp) return;
        // Where the stop sits in its row on the map, when the row has several.
        const side = lanes.length < 2 ? '' : (lane === 0 ? '\u2190 ' : (lane === lanes.length - 1 ? '\u2192 ' : '\u2191 '));
        const who = node.opp.starter ? deckName(node.opp.starter, node.opp.deck_label) : String(node.opp.deck_label || node.opp.group || '');
        rows.push('<li><span class="tour-label">' + side + esc(tx(['map', 'scoutStop'], { n: i + 1 })) + ' \u00b7 ' + esc(tx(['kind', String(node.kind || '')])) + '</span> '
          + '<span class="tour-opp-name">' + esc(who) + '</span></li>');
      });
    });
    if (!rows.length) return '';
    return '<section class="tour-card tour-scout"><h3 class="tour-h3">' + esc(tx(['map', 'scout'])) + '</h3><ul class="tour-scout-list">' + rows.join('') + '</ul></section>';
  }

  /** What waits on the node the player is looking at, before they commit to it. */
  function routePreviewHtml() {
    const node = routeNode();
    if (!node) return '<p class="tour-hint tour-hint--center">' + esc(tx(['map', 'hint'])) + '</p>';
    const kind = String(node.kind || '');
    let body = '';
    if (isMatchKind(kind)) {
      const stakes = stakesText(node);
      if (stakes) body += '<p class="tour-stakes">' + esc(stakes) + '</p>';
      body += ruleHtml(node.rule);
      body += rewardHtml(kind, node.pay);
      if (node.elite && node.elite.item) body += '<p class="tour-note tour-prize">' + esc(tx(['reward', 'elitePrize'], { name: toolName(node.elite.item) })) + '</p>';
      const tier = String(node.cpu_difficulty || '');
      if (node.opp) body += oppHtml(node.opp, tier);
      else if (tier) {
        body += '<p class="tour-opp"><span class="tour-label">' + esc(tx(['map', 'difficulty'])) + '</span>'
          + '<span class="tour-chip">' + esc(tx(['difficulty', tier]) || tier) + '</span></p>';
      }
      const onStage = Number(node.stage_count) || 0;
      if (onStage === 1) body += '<p class="tour-note">' + esc(tx(['map', 'oppStageOne'])) + '</p>';
      else if (onStage > 1) body += '<p class="tour-note">' + esc(tx(['map', 'oppStage'], { n: onStage })) + '</p>';
    } else if (kind === 'shop') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'shopDesc'])) + '</p>';
    } else if (kind === 'rest') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'restDesc'])) + '</p>';
    } else if (kind === 'gacha') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'gachaDesc'])) + '</p>';
    } else if (kind === 'workshop') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'workshopDesc'])) + '</p>';
    } else if (kind === 'studio') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'studioDesc'])) + '</p>';
    } else if (kind === 'event') {
      body += '<p class="tour-stakes">' + esc(tx(['map', 'eventDesc'])) + '</p>';
    }
    // A stop the Sailor Cap charm lets the run step onto: say that it costs a use.
    if (node.free && run.charm) body = '<p class="tour-note tour-prize">' + esc((charms()?.name(run.charm.id) || '') + ' \u00b7 ' + tx(['charms', 'usesLeft'], { n: Number(run.charm.uses && run.charm.uses.left) || 0 })) + '</p>' + body;
    return '<section class="tour-stop tour-stop--card tour-preview" id="tour-preview" aria-live="polite">'
      + '<span class="tour-stop-mark" aria-hidden="true">' + iconHtml(kind) + '</span>'
      + '<div class="tour-stop-body">'
      + '<p class="tour-stop-head">'
      + '<span class="tour-stop-venue">' + esc(venueName(node.venue, kind)) + '</span>'
      + '<span class="tour-stop-state">' + esc(tx(['kind', kind]) || kind) + '</span>'
      + '</p>'
      + '<div class="tour-stop-detail">' + body + '</div>'
      + '</div></section>';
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
      + '<li>' + esc(tx(['home', 'how4'])) + '</li>'
      + '<li>' + esc(tx(['home', 'how6'], { n: 3 })) + '</li>'
      + '<li>' + esc(tx(['home', 'how7'])) + '</li>'
      + '<li>' + esc(tx(['home', 'how5'])) + '</li>'
      + '<li>' + esc(tx(['home', 'how8'])) + '</li>'
      + '</ol>' + guideBtnHtml() + '</section>'
      + (signedIn() ? '' : '<p class="tour-note">' + esc(tx(['home', 'guestNote'])) + '</p>')
      // Permanent upgrades belong to an account: a guest has none to look at.
      + (signedIn() ? '<section class="tour-card tour-home-up"><span class="tour-medal tour-medal--lg" aria-hidden="true"></span>'
        + '<p class="tour-note">' + esc(tx(['meta', 'sub'])) + '</p>'
        + btnHtml(tx(['home', 'upgrades']), 'to-meta', 'ghost') + '</section>'
        + (charms() ? '<section class="tour-card tour-home-up tour-home-charms">' + charms().iconHtml('chika', 'is-md') + '<p class="tour-note">' + esc(tx(['charms', 'homeSub'])) + '</p>'
          + btnHtml(tx(['charms', 'title']), 'to-charms', 'ghost') + '</section>' : '')
        + '<section class="tour-card tour-home-up"><p class="tour-note">' + esc(tx(['archive', 'sub'])) + '</p>'
        + btnHtml(tx(['archive', 'title']), 'to-archive', 'ghost') + '</section>' : '')
      + '<div class="tour-bar">'
      + btnHtml(tx(['home', 'start']), 'to-setup', 'primary') + '</div>'
      + '</div>';
  }

  function startSetup(code) {
    const raw = String(code || '');
    setupUi = { starter: setupUi.starter || null, code: raw, check: seedNormalize(raw) ? seedCheck(raw) : null, serverCode: '', spot: setupUi.spot || [], charm: setupUi.charm || '', spare: setupUi.spare || '' };
    void charms()?.load();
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
        + (charms()?.deckCleared(key) ? '<span class="tour-chip tour-starter-done" title="' + esc(tx(['setup', 'clearedTip'])) + '">' + esc(tx(['setup', 'cleared'])) + '</span>' : '')
        + '</button>';
    });
    return '<div class="tour-view tour-view--setup">'
      + headHtml(tx(['setup', 'title']), 'to-home', tx(['setup', 'back']))
      + (catalogFailed
        ? '<p class="tour-note is-bad" role="alert">' + esc(tx(['error', 'cards'])) + ' '
          + '<button type="button" class="tour-link" data-tour-act="cards-retry">' + esc(tx(['common', 'retry'])) + '</button></p>'
        : '')
      + '<div class="tour-starters" role="radiogroup" aria-label="' + esc(tx(['setup', 'title'])) + '">' + tiles + '</div>'
      + '<section class="tour-card tour-deckbonus"><h3 class="tour-h3">' + esc(tx(['setup', 'bonus'])) + '</h3>'
      + '<p class="tour-note" id="tour-deck-bonus" role="status" aria-live="polite"></p></section>'
      + '<div class="tour-field">'
      + '<label class="tour-label" for="tour-seed-input">' + esc(tx(['setup', 'seedLabel'])) + '</label>'
      + '<input id="tour-seed-input" class="tour-seed-input" type="text" inputmode="text" autocapitalize="characters"'
      + ' autocomplete="off" autocorrect="off" spellcheck="false" maxlength="24"'
      + ' placeholder="' + esc(tx(['setup', 'seedPlaceholder'])) + '" value="' + esc(setupUi.code) + '"'
      + ' aria-describedby="tour-seed-hint tour-seed-status">'
      + '<p class="tour-hint" id="tour-seed-hint">' + esc(tx(['setup', 'seedHint'])) + '</p>'
      + '<p class="tour-seed-status" id="tour-seed-status" role="status" aria-live="polite"></p>'
      + '</div>'
      + '<section class="tour-card tour-spot">'
      + '<h3 class="tour-h3">' + esc(tx(['spotlight', 'title'])) + '</h3>'
      + '<p class="tour-note">' + esc(tx(['spotlight', 'sub'])) + '</p>'
      + '<ul class="tour-spot-list">' + Object.keys(SPOTLIGHT).map((id) => '<li><button type="button" class="tour-spot-opt" role="switch" aria-checked="false"'
        + ' data-tour-act="spot" data-tour-key="' + esc(id) + '">'
        + '<span class="tour-spot-text"><span class="tour-spot-name">' + esc(tx(['spotName', id])) + '</span>'
        + '<span class="tour-spot-desc">' + esc(tx(['spotDesc', id])) + '</span></span>'
        + '<span class="tour-chip tour-spot-pct">' + esc(tx(['spotlight', 'bonus'], { n: SPOTLIGHT[id] })) + '</span>'
        + '</button></li>').join('') + '</ul>'
      + '<p class="tour-spot-total" id="tour-spot-total" role="status" aria-live="polite"></p>'
      + '</section>'
      + (charms()?.pickerHtml(setupUi.charm) || '')
      // Second Charm Pocket (permanent upgrade): a spare to switch to at a rest stop.
      + (charms() && charms().upgradeLevel('charm_pocket') > 0 ? charms().pickerHtml(setupUi.spare, 'spare', setupUi.charm) : '')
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
    const bonus = $('tour-deck-bonus');
    if (bonus) bonus.textContent = setupUi.starter ? tx(['deckBonus', String(setupUi.starter)]) : tx(['setup', 'bonusHint']);
    const spot = setupSpot();
    root.querySelectorAll('.tour-spot-opt').forEach((btn) => {
      const on = spot.indexOf(btn.getAttribute('data-tour-key')) >= 0;
      btn.classList.toggle('is-on', on);
      btn.setAttribute('aria-checked', on ? 'true' : 'false');
    });
    const total = $('tour-spot-total');
    if (total) {
      const pct = spot.reduce((sum, id) => sum + SPOTLIGHT[id], 0);
      total.textContent = pct > 0 ? tx(['spotlight', 'total'], { n: pct }) : tx(['spotlight', 'none']);
      total.classList.toggle('is-on', pct > 0);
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

  /** The "more" menu of a run screen: give up the open match, end the Tour. */
  function moreHtml() {
    return '<div class="tour-more">'
      + '<button type="button" class="tour-more-btn" data-tour-act="menu" aria-haspopup="true" aria-expanded="false"'
      + ' aria-controls="tour-menu" aria-label="' + esc(tx(['route', 'more'])) + '"><span aria-hidden="true">⋯</span></button>'
      + '<div class="tour-menu" id="tour-menu" hidden>'
      + (run.room ? '<button type="button" class="tour-menu-item" data-tour-act="forfeit" data-tour-lock>' + esc(tx(['route', 'forfeit'])) + '</button>' : '')
      + '<button type="button" class="tour-menu-item" data-tour-act="abandon" data-tour-lock>' + esc(tx(['route', 'abandon'])) + '</button>'
      + '</div></div>';
  }

  /** A lost stop that can be played again: what that costs, and that the run may go on instead. */
  function retryText() {
    const r = run.retry;
    if (r.paid) return tx(['route', 'retryPaid']);
    if (Number(r.price) > 0) return tx(['route', 'retryPay'], { n: Number(r.price) });
    return tx(['charms', 'retry']);
  }

  function renderRoute() {
    wantCatalog();
    syncRouteUi();
    const stage = String(run.stage || '');
    const hasMap = mapLayers().length > 0;
    const choosing = hasMap && stage === 'route' && !!routeUi;
    const cur = currentStop();
    const playing = !!cur && isMatchKind(cur.kind) && (stage === 'ready' || stage === 'match');
    let primary;
    if (choosing) {
      primary = btnHtml(tx(['map', 'go']), 'route-go', 'primary', ' id="tour-go"' + (routeNode() ? '' : ' data-tour-off disabled'));
    } else if (playing) {
      let label = tx(['route', 'start']);
      if (run.room) label = tx(['route', 'resume']);
      else if (run.retry) label = Number(run.retry.price) > 0 ? tx(['route', 'replayFor'], { n: Number(run.retry.price) }) : tx(['route', 'replay']);
      else if (cur.kind === 'boss' && ((Number(run.attempt) || 0) > 0 || (Number(cur.attempts_lost) || 0) > 0)) label = tx(['route', 'retryBoss']);
      primary = btnHtml(label, 'start-stop', 'primary', ' id="tour-start"');
    } else {
      // A stage this screen has nothing to offer for: ask the server again.
      primary = btnHtml(tx(['common', 'retry']), 'reload', 'primary');
    }
    const swaps = Array.isArray(run.swaps) ? run.swaps : [];
    let fresh = '';
    if (swaps.length) {
      fresh = '<section class="tour-card tour-new">'
        + '<h3 class="tour-h3">' + esc(tx(['route', 'newCards'])) + '</h3>'
        + '<div class="tour-faces">'
        + swaps.map((sw) => cardBtnHtml(sw.in, { badge: tx(['deck', 'newBadge']), cls: sw.in === freshIn ? 'is-fresh' : '' })).join('')
        + '</div></section>';
    }
    // The rest stop just behind the run: what it gave stays readable until the next stop is over.
    const lr = run.last_result;
    const rested = lr && lr.kind === 'rest' && Number(lr.stop) === (Number(run.stop) || 0) - 1 ? restText(lr) : '';
    let middle;
    if (hasMap) {
      middle = '<section class="tour-card tour-mapbox">'
        + '<div class="tour-map-head"><h3 class="tour-h3">' + esc(choosing ? tx(['map', 'choose']) : tx(['map', 'title'])) + '</h3>'
        + '<span class="tour-stop-num">' + (legsTotal() > 1 ? esc(tx(['map', 'leg'], { n: legNumber(), total: legsTotal() })) + ' \u00b7 ' : '')
        + esc(tx(['map', 'progress'], { n: stopNumber(run), total: Number(run.total) || mapLayers().length })) + '</span></div>'
        + mapHtml(true)
        + guideBtnHtml()
        + '</section>'
        + (choosing ? routePreviewHtml() : '')
        + (playing ? stopCardHtml(cur) + itemsPanelHtml(cur) : '')
        + (playing && run.charm_can && run.charm_can.skip ? '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="charm-skip" data-tour-lock>'
          + esc(tx(['charms', 'skip'])) + '</button></p>' : '')
        + (run.charm_can && run.charm_can.switch && run.charm_can.spare ? '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="charm-switch" data-tour-lock>'
          + esc(tx(['charms', 'switchTo'], { name: charms()?.name(run.charm_can.spare.id) || '' })) + '</button></p>' : '')
        + scoutHtml();
    } else {
      middle = stopsHtml(true);
    }
    return '<div class="tour-view tour-view--route">'
      + headHtml(tx(['title']), 'leave', tx(['route', 'back']))
      + '<section class="tour-card tour-status">'
      + codeHtml()
      + (run.from_code ? '<p class="tour-note">' + esc(tx(['route', 'fromCode'])) + '</p>' : '')
      + hudHtml(true)
      + (run.mine === false ? '<p class="tour-note">' + esc(tx(['route', 'notYours'])) + '</p>' : '')
      + '</section>'
      + (rested ? '<p class="tour-note tour-rested" role="status">' + esc(rested) + '</p>' : '')
      + (playing && run.retry && !run.room ? '<section class="tour-card tour-retry" role="status"><p>' + esc(retryText()) + '</p>'
        + btnHtml(tx(['route', 'moveOn']), 'move-on', 'ghost', ' id="tour-move-on"') + '</section>' : '')
      + middle
      + fresh
      + '<div class="tour-bar">'
      + moreHtml()
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + primary
      + '</div>'
      + '</div>';
  }

  function deckMain() {
    return run && run.deck && Array.isArray(run.deck.main) ? run.deck.main : [];
  }

  /** The map the run is on (1 = the first) and how many maps it plays. */
  function legNumber() {
    return (run ? Math.max(0, Number(run.leg) || 0) : 0) + 1;
  }

  function legsTotal() {
    return run ? Math.max(1, Number(run.legs) || 1) : 1;
  }

  // ── Intermission (between two maps) ──────────────────

  function modOffer() {
    const b = run && run.backstage;
    return b && Array.isArray(b.offer) ? b.offer : [];
  }

  function modChosen() {
    if (!modUi || modUi.card == null) return null;
    const row = modOffer()[modUi.card];
    const mod = row && Array.isArray(row.mods) ? row.mods[modUi.choice] : null;
    return mod ? { row, mod } : null;
  }

  function renderBackstage() {
    wantCatalog();
    const b = run.backstage;
    const rolls = Number(b.rolls) || 0;
    if (!modUi || modUi.runId !== run.run_id || modUi.leg !== b.leg || modUi.rolls !== rolls) {
      const same = modUi && modUi.runId === run.run_id && modUi.leg === b.leg;
      const keep = same ? modUi.relic : 0;
      // The charm for the next map: the one carried now until the player picks another.
      modUi = { runId: run.run_id, leg: b.leg, rolls, card: null, choice: null, relic: keep || 0, charm: same ? modUi.charm : (run.charm ? String(run.charm.id) : '') };
    }
    // The account's charms: the ones to swap to, and whose bond is already full.
    if (b.charm_swap || signedIn()) void charms()?.load();
    const relics = Array.isArray(b.relics) ? b.relics.filter(Boolean) : [];
    if (!relics[modUi.relic]) modUi.relic = 0;
    let relicBox = '';
    if (relics.length) {
      relicBox = '<section class="tour-card tour-relicbox">'
        + '<h3 class="tour-h3">' + esc(tx(['relics', 'choose'])) + '</h3>'
        + '<p class="tour-note">' + esc(tx(['relics', 'chooseSub'])) + '</p>'
        + '<div class="tour-relic-opts" role="radiogroup" aria-label="' + esc(tx(['relics', 'choose'])) + '">'
        + relics.map((id, i) => '<button type="button" class="tour-relic-opt' + (modUi.relic === i ? ' is-on' : '') + '" role="radio"'
          + ' aria-checked="' + (modUi.relic === i ? 'true' : 'false') + '" data-tour-act="relic-choose" data-tour-i="' + i + '" data-tour-lock>'
          + '<span class="tour-spot-name">' + esc(tx(['relicName', String(id)])) + '</span>'
          + '<span class="tour-spot-desc">' + esc(tx(['relicDesc', String(id)])) + '</span></button>').join('')
        + '</div></section>';
    }
    const offer = modOffer();
    const rerolls = Math.max(0, Number(b.rerolls) || 0);
    // Free by Second Look first, then the rerolls the run holds, then for Tour Medals.
    const again = b.again && (b.again.look || (!rerolls && Number(b.again.left) > 0)) && offer.length ? b.again : null;
    let gains = '';
    if (Number(b.stamina_delta) > 0) gains += '<li class="tour-chip tour-gain">' + esc(tx(['intermission', 'gainStamina'])) + '</li>';
    if (Number(b.medals_delta) > 0) gains += '<li class="tour-chip tour-gain">' + esc(tx(['intermission', 'gainMedals'], { n: Number(b.medals_delta) })) + '</li>';
    if (runSpot().indexOf('no_reroll') < 0) gains += '<li class="tour-chip tour-gain">' + esc(tx(['intermission', 'gainReroll'])) + '</li>';
    let cards = '';
    offer.forEach((row, i) => {
      const no = row.no;
      const name = cardName(no);
      const had = modsAt(Number(row.index));
      let picks = '';
      (Array.isArray(row.mods) ? row.mods : []).forEach((m, j) => {
        const on = modUi.card === i && modUi.choice === j;
        picks += '<button type="button" class="tour-modpick' + (on ? ' is-on' : '') + '" data-tour-act="mod-choose" data-tour-i="' + i + '" data-tour-j="' + j + '"'
          + ' data-tour-lock aria-pressed="' + (on ? 'true' : 'false') + '">'
          + modBadgeHtml(m) + '<span class="tour-modpick-text">' + esc(modText(m)) + '</span></button>';
      });
      cards += '<div class="tour-modcard' + (cardIsLive(no) ? ' is-live' : '') + (modUi.card === i ? ' is-on' : '') + '">'
        + cardBtnHtml(no, { mods: had, cls: 'tour-modcard-face' })
        + '<span class="tour-modcard-name">' + esc(name) + '</span>'
        + '<div class="tour-modpicks" role="group" aria-label="' + esc(name) + '">' + picks + '</div>'
        + '</div>';
    });
    const body = offer.length
      ? '<div class="tour-modcards">' + cards + '</div>'
        + (modChosen() ? '' : '<p class="tour-hint tour-hint--center">' + esc(tx(['intermission', 'hint'])) + '</p>')
      : '<p class="tour-hint tour-hint--center">' + esc(tx(['intermission', 'none'])) + '</p>';
    return '<div class="tour-view tour-view--backstage">'
      + '<div class="tour-head tour-head--plain"><h2 class="tour-title" tabindex="-1">' + esc(tx(['intermission', 'title'])) + '</h2></div>'
      + '<p class="tour-tagline">' + esc(tx(['intermission', 'sub'], { n: (Number(b.leg) || 0) + 1, total: legsTotal() })) + '</p>'
      + '<section class="tour-card tour-status"><ul class="tour-gains">' + gains + '</ul>' + hudHtml(false) + '</section>'
      + relicBox
      + (charms()?.bondHtml(run) || '')
      + (b.charm_swap ? (charms()?.pickerHtml(modUi.charm, 'swap') || '') : '')
      + '<section class="tour-card tour-modbox">'
      + '<h3 class="tour-h3">' + esc(tx(['intermission', 'choose'])) + '</h3>'
      + '<p class="tour-note">' + esc(tx(['intermission', 'chooseSub'])) + '</p>'
      + body
      + (again ? rerollHtml(again, tx(['shop', 'rerollName']), 'mod-reroll') : '<p class="tour-modreroll">' + btnHtml(rerolls > 0 ? tx(['intermission', 'reroll'], { n: rerolls }) : tx(['intermission', 'rerollNone']),
        'mod-reroll', 'ghost', rerolls > 0 && offer.length ? '' : ' data-tour-off disabled') + '</p>')
      + '</section>'
      + '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="mod-skip" data-tour-lock>'
      + esc(tx(['intermission', 'skip'])) + '</button></p>'
      + '<div class="tour-bar">'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['intermission', 'apply']), 'mod-apply', 'primary', modChosen() ? '' : ' data-tour-off disabled')
      + '</div>'
      + '</div>';
  }

  function modChoose(i, j) {
    if (busy || view !== 'backstage' || !modUi) return;
    const row = modOffer()[i];
    if (!row || !Array.isArray(row.mods) || !row.mods[j]) return;
    modUi.card = i;
    modUi.choice = j;
    render();
  }

  /** Apply the chosen change (or none) and move on to the next map. */
  async function modPick(skip) {
    if (busy || view !== 'backstage' || !run || !run.backstage || !modUi) return;
    const picked = skip ? null : modChosen();
    if (!skip && !picked) return;
    const body = { leg: run.backstage.leg, card: skip ? -1 : modUi.card, choice: skip ? 0 : modUi.choice, relic: Number(modUi.relic) || 0 };
    // Another charm for the next map (only one the account has; '' carries none).
    const wantCharm = String(modUi.charm || '');
    if (run.backstage.charm_swap && wantCharm !== (run.charm ? String(run.charm.id) : '') && (wantCharm === '' || charms()?.isUnlocked(wantCharm))) body.charm = wantCharm;
    const relicId = Array.isArray(run.backstage.relics) ? run.backstage.relics[body.relic] : null;
    const said = [relicId ? tx(['relics', 'got'], { name: tx(['relicName', String(relicId)]) }) : '',
      picked ? tx(['intermission', 'applied'], { card: cardName(picked.row.no), change: modText(picked.mod) }) : ''].filter(Boolean).join(' \u00b7 ');
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_mod_pick', body);
      modUi = null;
      if (!res.ok) { await recover(res); return; }
      if (said) notifyOk(said, 4600);
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  async function modReroll() {
    if (busy || view !== 'backstage' || !run || !run.backstage) return;
    const again = run.backstage.again;
    if ((Number(run.backstage.rerolls) || 0) <= 0 && !(again && Number(again.left) > 0 && (Number(again.price) || 0) <= walletHave())) return;
    setBusy(true);
    try {
      const res = await call('tour_mod_reroll', { leg: run.backstage.leg });
      // A new offer: the card choice is gone, the relic chosen stays.
      if (modUi) modUi.rolls = -1;
      if (!res.ok) { await recover(res); return; }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  /**
   * The cards being chosen from right now, and the choice made so far: a draft's three offers or the
   * shop's cards. Both replace a deck card the same way (legal positions and a suggestion per card).
   */
  function swapSource() {
    if (!run) return null;
    if (view === 'gacha' && run.gacha && run.gacha.card) {
      const c = run.gacha.card;
      return { ui: gachaUi, offer: [c.no], legal: [c.legal], suggest: [c.suggest] };
    }
    if (view === 'shop' && run.shop) {
      const cards = Array.isArray(run.shop.cards) ? run.shop.cards : [];
      return { ui: shopUi, offer: cards.map((c) => c && c.no), legal: cards.map((c) => c && c.legal), suggest: cards.map((c) => c && c.suggest) };
    }
    if (run.draft) {
      const d = run.draft;
      return { ui: draftUi, offer: Array.isArray(d.offer) ? d.offer : [], legal: Array.isArray(d.legal) ? d.legal : [], suggest: Array.isArray(d.suggest) ? d.suggest : [] };
    }
    return null;
  }

  function draftLegal(i) {
    const src = swapSource();
    const legal = src ? src.legal[i] : null;
    return Array.isArray(legal) ? legal : [];
  }

  function draftDefaultOut(i) {
    const legal = draftLegal(i);
    const src = swapSource();
    const sug = src ? src.suggest[i] : null;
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
      + '<p class="tour-tagline">' + esc(d.second ? tx(['charms', 'second']) : tx(['draft', 'sub'])) + '</p>'
      + '<div class="tour-offers" role="group" aria-label="' + esc(tx(['draft', 'title'])) + '">' + cards + '</div>'
      + swap
      + (d.again ? rerollHtml(d.again, tx(['draft', 'again']), 'draft-reroll') : '')
      + '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="draft-skip" data-tour-lock>'
      + esc(tx(['draft', 'skip'])) + '</button></p>'
      + '<div class="tour-bar">'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['draft', 'confirm']), 'draft-confirm', 'primary', ready ? '' : ' data-tour-off disabled')
      + '</div>'
      + '</div>';
  }

  // ── Shop ─────────────────────────────────────────────

  function shopCards() {
    return run && run.shop && Array.isArray(run.shop.cards) ? run.shop.cards : [];
  }

  /** Every item of the shop the run stands in: the cards, the Stamina refill, the run upgrades. */
  function shopItems() {
    if (!run || !run.shop) return [];
    const perks = Array.isArray(run.shop.perks) ? run.shop.perks : [];
    return shopCards().concat(run.shop.stamina ? [run.shop.stamina] : [], perks, [run.shop.tool, run.shop.reroll, run.shop.remove]).filter(Boolean);
  }

  function syncShopUi() {
    const shop = run && run.shop;
    if (!shop) { shopUi = null; return; }
    if (!shopUi || shopUi.runId !== run.run_id || shopUi.stop !== shop.stop) {
      shopUi = { runId: run.run_id, stop: shop.stop, pick: null, replace: null };
    }
    const card = shopUi.pick != null ? shopCards()[shopUi.pick] : null;
    if (shopUi.pick != null && (!card || shopBlock(card))) { shopUi.pick = null; shopUi.replace = null; }
  }

  /** The items bought in the shop the run stands in, as the server lists them. */
  function shopBought() {
    return run && run.shop && Array.isArray(run.shop.bought) ? run.shop.bought : [];
  }

  /** Why an item cannot be bought right now ('' when it can). */
  function shopBlock(item) {
    if (!item) return tx(['shop', 'sold']);
    if (item.sold) {
      if (shopBought().indexOf(item.item) >= 0) return tx(['shop', 'sold']);
      // Sold without being bought here: the run already has it, or it has no use right now.
      if (item.id) return (Array.isArray(run.perks) ? run.perks : []).indexOf(item.id) >= 0 ? tx(['shop', 'owned']) : tx(['shop', 'sold']);
      if (item.no) return tx(['shop', 'noRoom']);
      if (item.item === 'stamina') return tx(['shop', 'staminaFull']);
      if (item.item === 'tool') return tx(['shop', 'bagFull']);
      if (item.item === 'remove') return tx(['shop', 'removeNone']);
      return tx(['shop', 'sold']);
    }
    if ((Number(item.price) || 0) > walletHave()) return tx(['shop', 'short']);
    return '';
  }

  function shopBoughtAny() {
    return shopBought().length > 0;
  }

  function shopCanAfford() {
    return shopItems().some((it) => !shopBlock(it));
  }

  function priceHtml(price) {
    return '<span class="tour-price">' + medalHtml(price) + '</span>';
  }

  // Item art for the Stamina refill ("refill") and for each run or permanent upgrade, by id.
  const ITEM_ICONS = {
    refill: 1, opening_act: 1, extra_energy: 1, big_hand: 1, rehearsal: 1, stamina: 1, advance: 1,
    fan_mail: 1, loose_change: 1, encore_tips: 1, collector: 1, warmup: 1, charm_pocket: 1,
    reroll_token: 1, trainee: 1, souvenir: 1, scout: 1, polish: 1, second_look: 1, reroll_deal: 1,
    matching_set: 1,
  };

  function itemIconHtml(id) {
    const key = String(id || '');
    if (!Object.prototype.hasOwnProperty.call(ITEM_ICONS, key)) return '';
    return '<img class="tour-item-icon" src="assets/ui/tour/item-' + key + '.png" alt="" aria-hidden="true" width="48" height="48" loading="lazy">';
  }

  /** Why a reroll costs nothing right now ('' when it is paid for, or free by a charm). */
  function rerollFreeText(terms) {
    if (terms.deck) return tx(['meta', 'deckFree']);
    if (terms.look) return tx(['meta', 'lookFree']);
    return terms.token ? tx(['meta', 'tokenFree']) : '';
  }

  /** A reroll with its price ({ left, price, look, token }), how many are left here and why it is free. */
  function rerollHtml(terms, label, act, desc) {
    const left = Math.max(0, Number(terms.left) || 0);
    const price = Number(terms.price) || 0;
    const can = left > 0 && price <= walletHave();
    const note = [desc, tx(['studio', 'left'], { n: left }), left > 0 ? rerollFreeText(terms) : ''].filter(Boolean).join(' ');
    return '<div class="tour-reroll"><button type="button" class="tl-btn tl-btn-ghost tour-btn tour-shop-buy" data-tour-act="' + act + '" data-tour-lock'
      + (can ? '' : ' data-tour-off disabled') + '><span>' + esc(label) + '</span>' + priceHtml(price) + '</button>'
      + '<p class="tour-note">' + esc(note) + '</p></div>';
  }

  function shopRowHtml(item, name, desc, icon, iconRaw) {
    const block = shopBlock(item);
    const price = Number(item.price) || 0;
    return '<li class="tour-shop-item' + (item.sold ? ' is-sold' : '') + '">'
      + (iconRaw || itemIconHtml(icon))
      + '<div class="tour-shop-text">'
      + '<span class="tour-shop-name">' + esc(name) + '</span>'
      + '<span class="tour-note">' + esc(desc) + '</span>'
      + (block ? '<span class="tour-shop-why">' + esc(block) + '</span>' : '')
      + '</div>'
      + '<button type="button" class="tl-btn tl-btn-primary tour-btn tour-shop-buy" data-tour-act="shop-buy" data-tour-item="' + esc(item.item) + '"'
      + ' data-tour-lock' + (block ? ' data-tour-off disabled' : '')
      + ' aria-label="' + esc(tx(['shop', 'buyAria'], { name, n: price })) + '">'
      + '<span class="tour-shop-buy-word">' + esc(tx(['shop', 'buy'])) + '</span>' + priceHtml(price) + '</button>'
      + '</li>';
  }

  function renderShop() {
    wantCatalog();
    syncShopUi();
    const shop = run.shop;
    const main = deckMain();
    let cards = '';
    shopCards().forEach((c, i) => {
      if (!c) return;
      const on = shopUi.pick === i;
      const block = shopBlock(c);
      const name = cardName(c.no);
      const price = Number(c.price) || 0;
      cards += '<div class="tour-offer' + (cardIsLive(c.no) ? ' is-live' : '') + (on ? ' is-on' : '') + (c.sold ? ' is-sold' : '') + '">'
        + '<button type="button" class="tour-offer-pick" data-tour-act="shop-card" data-tour-i="' + i + '" data-tour-lock'
        + (block ? ' data-tour-off disabled' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '"'
        + ' aria-label="' + esc(tx(['shop', 'cardAria'], { name, n: price }) + (block ? ' ' + block : '')) + '">'
        + faceHtml(c.no)
        + '<span class="tour-offer-name" aria-hidden="true">' + esc(name) + '</span>'
        + priceHtml(price)
        + (block ? '<span class="tour-shop-why" aria-hidden="true">' + esc(block) + '</span>' : '')
        + '</button>'
        + '<button type="button" class="tour-info" data-tour-act="card" data-tour-card="' + esc(c.no) + '"'
        + ' aria-label="' + esc(tx(['draft', 'details']) + ': ' + name) + '"><span aria-hidden="true">i</span></button>'
        + '</div>';
    });
    let swap = '';
    const picked = shopUi.pick != null ? shopCards()[shopUi.pick] : null;
    if (picked && shopUi.replace != null) {
      swap = '<section class="tour-card tour-swap">'
        + '<span class="tour-label">' + esc(tx(['draft', 'swapOut'])) + '</span>'
        + '<div class="tour-swap-row">'
        + cardBtnHtml(main[shopUi.replace], { withName: true, cls: 'tour-swap-out' })
        + (draftOutChoices(shopUi.pick).length > 1 ? btnHtml(tx(['draft', 'change']), 'change', 'ghost') : '')
        + '</div>'
        + '<button type="button" class="tl-btn tl-btn-primary tour-btn tour-shop-buycard" data-tour-act="shop-buy-card" data-tour-lock>'
        + '<span>' + esc(tx(['shop', 'buyCard'])) + '</span>' + priceHtml(picked.price) + '</button>'
        + '</section>';
    }
    let extras = '';
    if (shop.stamina) extras += shopRowHtml(shop.stamina, tx(['shop', 'staminaName']), tx(['shop', 'staminaDesc']), 'refill');
    (Array.isArray(shop.perks) ? shop.perks : []).forEach((it) => {
      if (it) extras += shopRowHtml(it, upgradeName(it.id), tx(['upgradeDesc', String(it.id || '')]), it.id);
    });
    if (shop.tool) extras += shopRowHtml(shop.tool, toolName(shop.tool.tool), tx(['toolDesc', String(shop.tool.tool || '')]), '', toolIconHtml(shop.tool.tool));
    if (shop.reroll) extras += shopRowHtml(shop.reroll, tx(['shop', 'rerollName']), tx(['shop', 'rerollDesc'], { n: Math.max(0, Number(run.mod_rerolls) || 0) }), '', toolIconHtml('reroll'));
    if (shop.remove) extras += shopRowHtml(shop.remove, tx(['shop', 'removeName']), tx(['shop', 'removeDesc']), '', toolIconHtml('remove'));
    return '<div class="tour-view tour-view--shop">'
      + headHtml(tx(['venue', 'shop']), 'leave', tx(['route', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['shop', 'sub'])) + '</p>'
      + '<section class="tour-card tour-status">' + hudHtml(false) + '</section>'
      + (cards
        ? '<h3 class="tour-h3 tour-h3--section">' + esc(tx(['shop', 'cards'])) + '</h3>'
          + '<p class="tour-hint">' + esc(tx(['shop', 'cardsHint'])) + '</p>'
          + '<div class="tour-offers" role="group" aria-label="' + esc(tx(['shop', 'cards'])) + '">' + cards + '</div>'
          + swap
        : '')
      + (shop.restock ? rerollHtml(shop.restock, tx(['shop', 'restock']), 'shop-restock', tx(['shop', 'restockDesc'])) : '')
      + (extras
        ? '<h3 class="tour-h3 tour-h3--section">' + esc(tx(['shop', 'extras'])) + '</h3>'
          + '<ul class="tour-shop-list">' + extras + '</ul>'
        : '')
      + '<div class="tour-bar">'
      + moreHtml()
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['shop', 'leave']), 'shop-leave', 'primary')
      + '</div>'
      + '</div>';
  }

  // ── Items (single-use, against one opponent) ─────────

  /** Drawn shapes for the items the game has no icon for (cards, a clock). Power Cut uses the Energy icon. */
  const TOOL_ICONS = {
    stage_fright: 'M3 7h10v14H3V7zm12-4h6v14h-4V5h-2V3z',
    late_arrival: 'M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 5v5.4l3.6 2.1-1 1.7L11 13V7h2z',
    // Shop rows that are not items: a reroll, and taking a card out.
    reroll: 'M12 5V2L7 6l5 4V7a5 5 0 1 1-4.9 6H5.07A7 7 0 1 0 12 5z',
    remove: 'M5 3h10v4H7v12h8v-3h2v5H5V3zm9.6 5.2L17 10.6l2.4-2.4 1.4 1.4L18.4 12l2.4 2.4-1.4 1.4L17 13.4l-2.4 2.4-1.4-1.4 2.4-2.4-2.4-2.4 1.4-1.4z',
  };

  function toolName(id) {
    return tx(['toolName', String(id || '')]) || String(id || '');
  }

  function toolIconHtml(id) {
    if (id === 'power_cut') return '<img class="tour-tool-ico" src="icons/icon_energy.png" alt="" aria-hidden="true" width="32" height="32" loading="lazy">';
    const d = TOOL_ICONS[String(id || '')];
    return d ? '<svg class="tour-tool-ico tour-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' + d + '"/></svg>' : '';
  }

  function runItems() {
    return run && Array.isArray(run.items) ? run.items.filter(Boolean) : [];
  }

  function runArmed() {
    return run && Array.isArray(run.armed) ? run.armed.filter(Boolean) : [];
  }

  /** Before a match: the items the run carries, each a switch that sets it against this opponent. */
  function itemsPanelHtml(st) {
    const have = runItems();
    const armed = runArmed();
    if (!st || st.kind === 'encore' || run.stage !== 'ready' || (!have.length && !armed.length)) return '';
    const noStage = !(Array.isArray(st.stage) && st.stage.length);
    const row = (id, on) => {
      const off = !on && ((id === 'late_arrival' && noStage) || armed.indexOf(id) >= 0);
      return '<li><button type="button" class="tour-toolbtn' + (on ? ' is-on' : '') + '" data-tour-act="item-toggle" data-tour-item="' + esc(id) + '" data-tour-lock'
        + (off ? ' data-tour-off disabled' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '">'
        + toolIconHtml(id)
        + '<span class="tour-toolbtn-text"><span class="tour-shop-name">' + esc(toolName(id)) + '</span>'
        + '<span class="tour-note">' + esc(tx(['toolDesc', String(id)])) + '</span></span>'
        + '<span class="tour-chip">' + esc(on ? tx(['items', 'on']) : tx(['items', 'use'])) + '</span></button></li>';
    };
    return '<section class="tour-card tour-tools"><h3 class="tour-h3">' + esc(tx(['items', 'title'])) + '</h3>'
      + '<p class="tour-note">' + esc(tx(['items', 'sub'])) + '</p>'
      + '<ul class="tour-tool-list">' + armed.map((id) => row(id, true)).join('') + have.map((id) => row(id, false)).join('') + '</ul></section>';
  }

  async function itemToggle(id) {
    if (busy || view !== 'route' || !run || run.stage !== 'ready') return;
    setBusy(true);
    try {
      const res = await call('tour_item_use', { stop: Number(run.stop) || 0, item: String(id || '') });
      if (!res.ok) { await recover(res); return; }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  /** What an event or an elite win gave, in words. */
  function gainText(lr) {
    const g = lr && lr.gain;
    if (!g) return '';
    const parts = [];
    if (g.wager) parts.push(g.wager === 'win' ? tx(['event', 'wagerWin']) : tx(['event', 'wagerLose']));
    const st = Number(lr.stamina_delta) || 0;
    const md = Number(lr.medals_delta) || 0;
    if (st > 0) parts.push(tx(['event', 'gotStamina']));
    else if (st < 0) parts.push(tx(['event', 'lostStamina']));
    if (md > 0) parts.push(tx(['event', 'gotMedals'], { n: md }));
    else if (md < 0) parts.push(tx(['event', 'lostMedals'], { n: -md }));
    if (g.reroll) parts.push(tx(['intermission', 'gainReroll']));
    if (g.item) parts.push(tx(['event', 'gotItem'], { name: toolName(g.item) }));
    if (g.relic) parts.push(tx(['relics', 'got'], { name: tx(['relicName', String(g.relic)]) }));
    if (g.curse) parts.push(tx(['relics', 'cursed'], { name: tx(['curseName', String(g.curse)]) }));
    if (g.card && g.change) parts.push(tx(['intermission', 'applied'], { card: cardName(g.card), change: modText(g.change) }));
    if (g.removed) parts.push(tx(['shop', 'removed'], { card: cardName(g.removed) }));
    return parts.filter(Boolean).join(' \u00b7 ');
  }

  /** An event is over as soon as it is chosen: say once what it did. */
  function noteEvent() {
    if (!run || !pointer) return;
    const lr = run.last_result;
    if (!lr || lr.kind !== 'event') return;
    const key = (Number(run.leg) || 0) + ':' + lr.stop;
    if (pointer.event_seen === key) return;
    pointer.event_seen = key;
    savePointer();
    const text = gainText(lr);
    if (text && run.status === 'active' && !result && packReady()) notifyOk(text, 5200);
  }

  function askRemove(index) {
    if (busy || view !== 'shop' || !run || !run.shop || !run.shop.remove) return;
    const no = deckMain()[index];
    if (no == null) return;
    closeSheet();
    askConfirm(tx(['shop', 'removeTitle']), tx(['shop', 'removeBody'], { card: cardName(no) }), tx(['shop', 'removeYes']), tx(['shop', 'removeNo']),
      () => shopBuy('remove', index));
  }

  // ── Gacha, Workshop and Event stops ──────────────────

  async function stopAct(body, after) {
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_stop_act', body);
      if (!res.ok) { await recover(res); return false; }
      if (typeof after === 'function') after();
      if (tourActive()) showRunView();
      return true;
    } finally {
      setBusy(false);
    }
  }

  function syncGachaUi() {
    const g = run && run.gacha;
    if (!g) { gachaUi = null; return; }
    const no = g.card ? g.card.no : null;
    if (!gachaUi || gachaUi.runId !== run.run_id || gachaUi.stop !== g.stop || gachaUi.rolls !== g.rolls || gachaUi.no !== no) {
      gachaUi = { runId: run.run_id, stop: g.stop, rolls: g.rolls, no, pick: no ? 0 : null, replace: null };
      if (no) gachaUi.replace = draftDefaultOut(0);
    }
  }

  function renderGacha() {
    wantCatalog();
    syncGachaUi();
    const g = run.gacha;
    const c = g.card;
    const left = Math.max(0, Number(g.left) || 0);
    const price = Math.max(0, Number(g.price) || 0);
    let table;
    if (c) {
      const tier = String(c.tier || 'common');
      table = '<div class="tour-gacha-card is-tier-' + esc(tier) + '">'
        + '<p class="tour-gacha-tier"><span class="tour-chip tour-tier">' + esc(tx(['tier', tier]) || tier) + '</span>'
        + (c.guest ? '<span class="tour-chip">' + esc(tx(['gacha', 'guest'])) + '</span>' : '') + '</p>'
        + cardBtnHtml(c.no, { withName: true, cls: 'tour-gacha-face' })
        + '</div>';
      if (gachaUi.replace != null) {
        table += '<section class="tour-card tour-swap">'
          + '<span class="tour-label">' + esc(tx(['draft', 'swapOut'])) + '</span>'
          + '<div class="tour-swap-row">'
          + cardBtnHtml(deckMain()[gachaUi.replace], { withName: true, cls: 'tour-swap-out' })
          + (draftOutChoices(0).length > 1 ? btnHtml(tx(['draft', 'change']), 'change', 'ghost') : '')
          + '</div>'
          + btnHtml(tx(['gacha', 'take']), 'gacha-take', 'primary')
          + '</section>';
      } else {
        table += '<p class="tour-hint tour-hint--center">' + esc(tx(['shop', 'noRoom'])) + '</p>';
      }
    } else {
      table = '<p class="tour-hint tour-hint--center">' + esc(g.rolls ? tx(['gacha', 'again']) : tx(['gacha', 'hint'])) + '</p>';
    }
    const canRoll = left > 0 && price <= walletHave();
    let rollLabel = '<span>' + esc(price > 0 ? (g.rolls ? tx(['gacha', 'rollAgain']) : tx(['gacha', 'roll'])) : tx(['gacha', 'rollFree'])) + '</span>';
    if (price > 0) rollLabel += priceHtml(price);
    return '<div class="tour-view tour-view--gacha">'
      + headHtml(tx(['venue', 'gacha']), 'leave', tx(['route', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['gacha', 'sub'])) + '</p>'
      + '<section class="tour-card tour-status">' + hudHtml(false) + '</section>'
      + '<section class="tour-card tour-gachabox">'
      + table
      + '<p class="tour-gacha-roll"><button type="button" class="tl-btn tl-btn-' + (c ? 'ghost' : 'primary') + ' tour-btn tour-shop-buy" data-tour-act="gacha-roll" data-tour-lock'
      + (canRoll ? '' : ' data-tour-off disabled') + '>' + rollLabel + '</button></p>'
      + (rerollFreeText(g) ? '<p class="tour-note tour-hint--center tour-prize">' + esc(rerollFreeText(g)) + '</p>' : '')
      + '<p class="tour-note tour-hint--center">' + esc(left > 0 ? tx(['gacha', 'left'], { n: left }) : tx(['gacha', 'none']))
      + (c && left > 0 ? ' ' + esc(tx(['gacha', 'rollNote'])) : '') + '</p>'
      + '</section>'
      + '<div class="tour-bar">'
      + moreHtml()
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['gacha', 'leave']), 'stop-leave', c ? 'ghost' : 'primary')
      + '</div>'
      + '</div>';
  }

  async function gachaRoll() {
    if (busy || view !== 'gacha' || !run || !run.gacha) return;
    const g = run.gacha;
    if ((Number(g.left) || 0) <= 0 || (Number(g.price) || 0) > walletHave()) return;
    gachaUi = null;
    await stopAct({ stop: g.stop, act: 'gacha_roll' });
  }

  async function gachaTake() {
    if (busy || view !== 'gacha' || !run || !run.gacha || !run.gacha.card || !gachaUi || gachaUi.replace == null) return;
    if (draftLegal(0).indexOf(gachaUi.replace) < 0) return;
    const inNo = run.gacha.card.no;
    const outNo = deckMain()[gachaUi.replace];
    const body = { stop: run.gacha.stop, act: 'gacha_take', replace_index: gachaUi.replace };
    gachaUi = null;
    await stopAct(body, () => notifyOk(tx(['draft', 'added'], { in: cardName(inNo), out: cardName(outNo) }), 3600));
  }

  /** Leave a gacha or workshop stop. */
  async function stopLeave() {
    const at = run && (run.gacha || run.workshop || run.studio);
    if (busy || !at) return;
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_shop_leave', { stop: at.stop });
      gachaUi = null;
      workUi = null;
      studioUi = null;
      if (!res.ok) { await recover(res); return; }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  /** Leaving a card that was rolled and not taken is asked about once. */
  function askLeaveStop() {
    if (busy || !run || (view !== 'gacha' && view !== 'workshop' && view !== 'studio')) return;
    if (view === 'gacha' && run.gacha && run.gacha.card) {
      askConfirm(tx(['gacha', 'leaveTitle']), tx(['gacha', 'leaveBody']), tx(['gacha', 'leave']), tx(['gacha', 'stay']), stopLeave);
      return;
    }
    void stopLeave();
  }

  function workCards() {
    return run && run.workshop && Array.isArray(run.workshop.cards) ? run.workshop.cards : [];
  }

  function workChosen() {
    if (!workUi || workUi.card == null) return null;
    const row = workCards()[workUi.card];
    if (!row) return null;
    const mod = workUi.choice != null && Array.isArray(row.mods) ? row.mods[workUi.choice] : null;
    return { row, mod: mod || null };
  }

  /** On how many copies of the card a Workshop change goes (Matching Set), or ''. */
  function workCopiesText(m) {
    const n = Number(m && m.copies) || 1;
    return n > 1 ? tx(['workshop', 'copies'], { n: n }) : '';
  }

  function workCopiesHtml(m) {
    const text = workCopiesText(m);
    return text ? ' <span class="tour-modpick-copies">' + esc(text) + '</span>' : '';
  }

  function renderWorkshop() {
    wantCatalog();
    const w = run.workshop;
    const bought = Number(w.bought) || 0;
    if (!workUi || workUi.runId !== run.run_id || workUi.stop !== w.stop || workUi.bought !== bought) {
      workUi = { runId: run.run_id, stop: w.stop, bought, card: null, choice: null };
    }
    const left = Math.max(0, Number(w.left) || 0);
    const rows = workCards();
    const tile = (row, i) => {
      const name = cardName(row.no);
      const on = workUi.card === i;
      const mods = modsAt(Number(row.index));
      return '<button type="button" class="tour-cardbtn tour-out' + (on ? ' is-on' : '') + '" data-tour-act="work-card" data-tour-i="' + i + '" data-tour-lock'
        + ' aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + esc(name) + '">'
        + faceHtml(row.no)
        + (mods.length ? modBadgesHtml(mods) : '')
        + '<span class="tour-cardname" aria-hidden="true">' + esc(name) + '</span>'
        + '</button>';
    };
    let grids = '';
    if (left > 0 && rows.length) {
      const members = [];
      const lives = [];
      rows.forEach((row, i) => { if (row) (cardIsLive(row.no) ? lives : members).push(tile(row, i)); });
      if (lives.length) grids += '<div class="tour-grid tour-grid--live">' + lives.join('') + '</div>';
      if (members.length) grids += '<div class="tour-grid">' + members.join('') + '</div>';
    }
    const picked = workChosen();
    let panel = '';
    if (picked && left > 0) {
      let picks = '';
      (Array.isArray(picked.row.mods) ? picked.row.mods : []).forEach((m, j) => {
        const on = workUi.choice === j;
        const short = (Number(m.price) || 0) > walletHave();
        picks += '<button type="button" class="tour-modpick' + (on ? ' is-on' : '') + '" data-tour-act="work-choose" data-tour-i="' + j + '" data-tour-lock'
          + (short ? ' data-tour-off disabled' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '">'
          + modBadgeHtml(m) + '<span class="tour-modpick-text">' + esc(modText(m)) + workCopiesHtml(m) + '</span>' + priceHtml(m.price) + '</button>';
      });
      const name = cardName(picked.row.no);
      panel = '<section class="tour-card tour-workpanel" id="tour-workpanel">'
        + '<div class="tour-modcard is-on' + (cardIsLive(picked.row.no) ? ' is-live' : '') + '">'
        + cardBtnHtml(picked.row.no, { mods: modsAt(Number(picked.row.index)), cls: 'tour-modcard-face' })
        + '<span class="tour-modcard-name">' + esc(name) + '</span>'
        + '<div class="tour-modpicks" role="group" aria-label="' + esc(name) + '">' + picks + '</div>'
        + '</div></section>';
    }
    let body;
    if (left <= 0) body = '<p class="tour-hint tour-hint--center">' + esc(tx(['workshop', 'none'])) + '</p>';
    else if (!rows.length) body = '<p class="tour-hint tour-hint--center">' + esc(tx(['intermission', 'none'])) + '</p>';
    else body = '<p class="tour-note">' + esc(tx(['workshop', 'left'], { n: left })) + ' ' + esc(tx(['workshop', 'hint'])) + '</p>' + panel + grids;
    return '<div class="tour-view tour-view--workshop">'
      + headHtml(tx(['venue', 'workshop']), 'leave', tx(['route', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['workshop', 'sub'])) + '</p>'
      + '<section class="tour-card tour-status">' + hudHtml(false) + '</section>'
      + '<section class="tour-card tour-workbox">' + body + '</section>'
      + '<div class="tour-bar">'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['workshop', 'leave']), 'stop-leave', 'ghost')
      + btnHtml(tx(['workshop', 'buy']), 'work-buy', 'primary', picked && picked.mod && left > 0 ? '' : ' data-tour-off disabled')
      + '</div>'
      + '</div>';
  }

  /** Choose the card to change (i) or the change for the chosen card (j). */
  function workPick(i, j) {
    if (busy || view !== 'workshop' || !workUi) return;
    if (i != null) {
      if (!workCards()[i]) return;
      workUi.card = i;
      workUi.choice = null;
    } else {
      const picked = workChosen();
      const mod = picked && Array.isArray(picked.row.mods) ? picked.row.mods[j] : null;
      if (!mod || (Number(mod.price) || 0) > walletHave()) return;
      workUi.choice = j;
    }
    render();
    if (i != null) {
      try { $('tour-root')?.querySelector('#tour-workpanel')?.scrollIntoView({ block: 'nearest', behavior: reducedMotion() ? 'auto' : 'smooth' }); } catch (e) { /* ignore */ }
    }
  }

  async function workBuy() {
    if (busy || view !== 'workshop' || !run || !run.workshop) return;
    const picked = workChosen();
    if (!picked || !picked.mod || (Number(picked.mod.price) || 0) > walletHave()) return;
    const body = { stop: run.workshop.stop, act: 'workshop', card: Number(picked.row.index), choice: workUi.choice };
    const said = [tx(['intermission', 'applied'], { card: cardName(picked.row.no), change: modText(picked.mod) }), workCopiesText(picked.mod)].filter(Boolean).join(' · ');
    workUi = null;
    await stopAct(body, () => notifyOk(said, 3600));
  }

  // ── Skill Studio ─────────────────────────────────────

  function studioOffer() {
    return run && run.studio && Array.isArray(run.studio.offer) ? run.studio.offer : [];
  }

  function studioCards() {
    return run && run.studio && Array.isArray(run.studio.cards) ? run.studio.cards : [];
  }

  function studioChosen() {
    if (!studioUi) return { skill: null, row: null };
    return { skill: studioUi.skill != null ? studioOffer()[studioUi.skill] || null : null, row: studioUi.card != null ? studioCards()[studioUi.card] || null : null };
  }

  function renderStudio() {
    wantCatalog();
    const st = run.studio;
    const offer = studioOffer();
    const key = offer.map((o) => o && o.id).join(',');
    if (!studioUi || studioUi.runId !== run.run_id || studioUi.stop !== st.stop || studioUi.key !== key) {
      studioUi = { runId: run.run_id, stop: st.stop, key, skill: null, card: null };
    }
    const rows = studioCards();
    const left = Math.max(0, Number(st.left) || 0);
    const picked = studioChosen();
    let body;
    if (st.done) body = '<p class="tour-hint tour-hint--center">' + esc(tx(['studio', 'done'])) + '</p>';
    else if (!rows.length || !offer.length) body = '<p class="tour-hint tour-hint--center">' + esc(tx(['studio', 'none'])) + '</p>';
    else {
      let picks = '';
      offer.forEach((o, i) => {
        if (!o) return;
        const on = studioUi.skill === i;
        const short = (Number(o.price) || 0) > walletHave();
        picks += '<button type="button" class="tour-skillpick' + (on ? ' is-on' : '') + ' is-' + esc(String(o.tier || 'common')) + '" data-tour-act="studio-skill" data-tour-i="' + i + '" data-tour-lock'
          + (short ? ' data-tour-off disabled' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '">'
          + '<span class="tour-chip tour-tier">' + esc(tx(['tier', String(o.tier || 'common')])) + '</span>'
          + skillTextHtml(o.src, o.line) + priceHtml(o.price) + '</button>';
      });
      const tiles = rows.map((row, i) => {
        const name = cardName(row.no);
        const on = studioUi.card === i;
        const mods = modsAt(Number(row.index));
        return '<button type="button" class="tour-cardbtn tour-out' + (on ? ' is-on' : '') + '" data-tour-act="studio-card" data-tour-i="' + i + '" data-tour-lock'
          + ' aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + esc(name) + '">'
          + faceHtml(row.no)
          + (mods.length ? modBadgesHtml(mods) : '')
          + '<span class="tour-cardname" aria-hidden="true">' + esc(name) + '</span>'
          + '</button>';
      }).join('');
      body = '<p class="tour-note">' + esc(tx(['studio', 'hint'])) + ' ' + esc(tx(['studio', 'left'], { n: left })) + (rerollFreeText(st) ? ' ' + esc(rerollFreeText(st)) : '') + '</p>'
        + '<div class="tour-skillpicks" role="group" aria-label="' + esc(tx(['venue', 'studio'])) + '">' + picks + '</div>'
        + '<div class="tour-grid">' + tiles + '</div>';
    }
    const canRoll = !st.done && left > 0 && rows.length && (Number(st.price) || 0) <= walletHave();
    const canBuy = !st.done && picked.skill && picked.row && (Number(picked.skill.price) || 0) <= walletHave();
    return '<div class="tour-view tour-view--studio">'
      + headHtml(tx(['venue', 'studio']), 'leave', tx(['route', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['studio', 'sub'])) + '</p>'
      + '<section class="tour-card tour-status">' + hudHtml(false) + '</section>'
      + '<section class="tour-card tour-workbox">' + body + '</section>'
      // Four actions do not fit one row on a phone: the purchase sits above the other three.
      + '<div class="tour-bar tour-bar--stack">'
      + btnHtml(tx(['studio', 'buy']), 'studio-buy', 'primary', canBuy ? '' : ' data-tour-off disabled')
      + '<div class="tour-bar-row">'
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + btnHtml(tx(['studio', 'leave']), 'stop-leave', 'ghost')
      + btnHtml(tx(['studio', 'reroll'], { n: Number(st.price) || 0 }), 'studio-roll', 'ghost', canRoll ? '' : ' data-tour-off disabled')
      + '</div></div>'
      + '</div>';
  }

  /** Choose the skill (i) or the Member who learns it (j). */
  function studioPick(i, j) {
    if (busy || view !== 'studio' || !studioUi) return;
    if (i != null) {
      const o = studioOffer()[i];
      if (!o || (Number(o.price) || 0) > walletHave()) return;
      studioUi.skill = i;
    } else {
      if (!studioCards()[j]) return;
      studioUi.card = j;
    }
    render();
  }

  async function studioRoll() {
    const st = run && run.studio;
    if (busy || view !== 'studio' || !st || st.done || !(Number(st.left) > 0) || (Number(st.price) || 0) > walletHave()) return;
    studioUi = null;
    await stopAct({ stop: st.stop, act: 'studio_roll' });
  }

  async function studioBuy() {
    if (busy || view !== 'studio' || !run || !run.studio || run.studio.done) return;
    const picked = studioChosen();
    if (!picked.skill || !picked.row || (Number(picked.skill.price) || 0) > walletHave()) return;
    const body = { stop: run.studio.stop, act: 'studio_take', card: Number(picked.row.index), choice: studioUi.skill };
    const said = tx(['studio', 'learned'], { card: cardName(picked.row.no) });
    studioUi = null;
    await stopAct(body, () => notifyOk(said, 3600));
  }

  function renderEvent() {
    wantCatalog();
    const ev = run.event;
    const id = String(ev.id || '');
    let opts = '';
    (Array.isArray(ev.options) ? ev.options : []).forEach((o, i) => {
      if (!o) return;
      const vars = { n: Number(o.n) || 0, prize: Number(o.prize) || 0, item: o.item ? toolName(o.item) : '', card: o.card ? cardName(o.card) : '',
        relic: o.relic ? tx(['relicName', String(o.relic)]) : '', curse: o.curse ? tx(['curseName', String(o.curse)]) : '' };
      const label = i === 0 ? tx(['eventA', id], vars) : tx(['eventB', id], vars);
      opts += '<li class="tour-event-opt' + (o.can ? '' : ' is-off') + '">'
        + (o.card ? cardBtnHtml(o.card, { cls: 'tour-event-face' }) : '')
        + '<div class="tour-event-body"><span class="tour-shop-name">' + esc(label) + '</span>'
        + (o.item ? '<span class="tour-note">' + esc(tx(['toolDesc', String(o.item)])) + '</span>' : '')
        + (o.relic ? '<span class="tour-note">' + esc(vars.relic + ': ' + tx(['relicDesc', String(o.relic)])) + '</span>' : '')
        + (o.curse ? '<span class="tour-note tour-curse-note">' + esc(vars.curse + ': ' + tx(['curseDesc', String(o.curse)]) + ' ' + tx(['relics', 'curseEnds'])) + '</span>' : '')
        + (o.can ? '' : '<span class="tour-shop-why">' + esc(tx(['event', 'cannot'])) + '</span>')
        + '</div>'
        + '<button type="button" class="tl-btn tl-btn-primary tour-btn" data-tour-act="event-pick" data-tour-i="' + i + '" data-tour-lock'
        + (o.can ? '' : ' data-tour-off disabled') + ' aria-label="' + esc(label) + '">' + esc(tx(['event', 'choose'])) + '</button>'
        + '</li>';
    });
    return '<div class="tour-view tour-view--event">'
      + headHtml(tx(['venue', 'event']), 'leave', tx(['route', 'back']))
      + '<section class="tour-card tour-status">' + hudHtml(false) + '</section>'
      + '<section class="tour-card tour-eventbox">'
      + '<h3 class="tour-h3">' + esc(tx(['eventTitle', id])) + '</h3>'
      + '<p class="tour-stakes">' + esc(tx(['eventText', id])) + '</p>'
      + '<ul class="tour-event-opts">' + opts + '</ul>'
      + '</section>'
      + '<div class="tour-bar">'
      + moreHtml()
      + btnHtml(tx(['route', 'viewDeck']), 'deck', 'ghost')
      + '</div>'
      + '</div>';
  }

  async function eventPick(i) {
    if (busy || view !== 'event' || !run || !run.event) return;
    const o = Array.isArray(run.event.options) ? run.event.options[i] : null;
    if (!o || !o.can) return;
    await stopAct({ stop: run.event.stop, act: 'event', choice: i });
  }

  // ── Upgrades (the account's permanent ones) ──────────

  function metaEffect(id, value) {
    const n = Number(value) || 0;
    // These say something else at each level, so each level has its own line.
    const key = id === 'warmup' || id === 'matching_set' ? id + n : String(id || '');
    return tx(['upgradeEffect', key], { n: n });
  }

  function renderMeta() {
    const st = metaUi.state;
    const data = metaUi.data;
    let body;
    let bar = '';
    if (st === 'signin') {
      body = '<p class="tour-note" role="status">' + esc(tx(['meta', 'signIn'])) + '</p>';
    } else if (st === 'error' || (st !== 'loading' && !data)) {
      body = '<div class="tour-wait" role="alert"><p>' + esc(failText(metaUi.code || 'generic')) + '</p></div>';
      bar = '<div class="tour-bar">' + btnHtml(tx(['common', 'retry']), 'meta-retry', 'primary') + '</div>';
    } else if (!data) {
      body = '<div class="tour-wait" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
        + '<span>' + esc(tx(['common', 'loading'])) + '</span></div>';
    } else {
      const balance = Math.max(0, Number(data.balance) || 0);
      let rows = '';
      (Array.isArray(data.upgrades) ? data.upgrades : []).forEach((u) => {
        if (!u || !u.id) return;
        const id = String(u.id);
        const level = Math.max(0, Number(u.level) || 0);
        const max = Math.max(level, Number(u.max) || 0);
        const name = upgradeName(id);
        let pips = '<span class="tour-pips" role="img" aria-label="' + esc(tx(['meta', 'levelAria'], { n: level, max })) + '">';
        for (let i = 0; i < max; i++) pips += '<span class="tour-pip' + (i < level ? ' is-on' : '') + '" aria-hidden="true"></span>';
        pips += '</span>';
        const top = u.cost == null || level >= max;
        const cost = Number(u.cost) || 0;
        const short = !top && cost > balance;
        rows += '<li class="tour-card tour-upgrade">'
          + '<div class="tour-upgrade-head">' + itemIconHtml(id) + '<h3 class="tour-h3">' + esc(name) + '</h3>' + pips + '</div>'
          + '<p class="tour-note">' + esc(tx(['upgradeDesc', id])) + '</p>'
          + '<p class="tour-upgrade-line"><span class="tour-label">' + esc(tx(['meta', 'now'])) + '</span>'
          + '<span>' + esc(level > 0 ? metaEffect(id, u.now) : tx(['meta', 'notOwned'])) + '</span></p>'
          + (top || u.next == null ? '' : '<p class="tour-upgrade-line"><span class="tour-label">' + esc(tx(['meta', 'next'])) + '</span>'
            + '<span>' + esc(metaEffect(id, u.next)) + '</span></p>')
          + '<div class="tour-upgrade-buy">'
          + (top
            ? '<span class="tour-chip">' + esc(tx(['meta', 'max'])) + '</span>'
            : (short ? '<span class="tour-shop-why">' + esc(tx(['shop', 'short'])) + '</span>' : '')
              + '<button type="button" class="tl-btn tl-btn-primary tour-btn tour-shop-buy" data-tour-act="meta-buy" data-tour-item="' + esc(id) + '"'
              + ' data-tour-lock' + (short ? ' data-tour-off disabled' : '')
              + ' aria-label="' + esc(tx(['shop', 'buyAria'], { name, n: cost })) + '">'
              + '<span class="tour-shop-buy-word">' + esc(level > 0 ? tx(['meta', 'levelUp']) : tx(['shop', 'buy'])) + '</span>' + priceHtml(cost) + '</button>')
          + '</div>'
          + '</li>';
      });
      body = '<section class="tour-card tour-status"><div class="tour-status-row">'
        + '<span class="tour-wallet" role="img" aria-label="' + esc(tx(['meta', 'balanceAria'], { n: balance })) + '">'
        + '<span class="tour-label" aria-hidden="true">' + esc(tx(['meta', 'balance'])) + '</span>' + medalHtml(balance) + '</span>'
        + '</div></section>'
        + '<ul class="tour-upgrades">' + rows + '</ul>';
    }
    return '<div class="tour-view tour-view--meta">'
      + headHtml(tx(['meta', 'title']), 'meta-back', tx(['setup', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['meta', 'sub'])) + '</p>'
      + body
      + bar
      + '</div>';
  }

  /** tour_meta is about the login, not a run: it goes out without the run's id and secret. */
  async function loadMeta(buy) {
    if (buy && busy) return;
    const mine = ++metaSeq;
    if (buy) setBusy(true);
    let d = null;
    let code = '';
    try {
      if (typeof global.apiPost !== 'function') throw new Error('api client missing');
      d = await global.apiPost('tour_meta', buy ? { buy: buy } : {}, { silent: true });
    } catch (e) {
      code = Number(e && e.httpStatus) === 429 ? 'busy' : 'network';
    } finally {
      if (buy) setBusy(false);
    }
    if (mine !== metaSeq) return;
    if (!code && (!d || typeof d !== 'object')) code = 'generic';
    if (!code && d.success !== true) code = String(d.code || 'generic');
    if (d && d.meta && typeof d.meta === 'object') metaUi.data = d.meta;
    if (!code) {
      metaUi.state = 'ready';
      metaUi.code = '';
      if (buy) {
        notifyOk(tx(['meta', 'bought'], { name: upgradeName(buy) }), 3200);
        void syncMissions();
      }
    } else if (code === 'sign_in_required') {
      metaUi.state = 'signin';
      metaUi.data = null;
    } else if (metaUi.data && (buy || metaUi.state === 'ready')) {
      // The list is still good (not enough Medals, already at the top level, a hiccup): say why and keep it.
      metaUi.state = 'ready';
      notify(failText(code), 4200);
    } else {
      metaUi.state = 'error';
      metaUi.code = code;
    }
    if (tourActive() && view === 'meta') render();
  }

  function openMeta() {
    if (busy) return;
    closeSheet();
    view = 'meta';
    metaUi = { state: 'loading', data: null, code: '' };
    render();
    void loadMeta('');
  }

  // ── Past Tours (completed Tours kept for the account) ─────────

  function archDate(sec) {
    const t = Number(sec) || 0;
    if (!t) return '';
    try { return new Date(t * 1000).toLocaleDateString(locale() || undefined, { year: 'numeric', month: 'short', day: 'numeric' }); }
    catch (e) { return new Date(t * 1000).toISOString().slice(0, 10); }
  }

  /** Draw with a kept Tour standing in for the run, so the deck and chip helpers read it. */
  function withRun(entry, fn) {
    const keep = run;
    run = entry;
    try { return fn(); } finally { run = keep; }
  }

  function archStat(label, valueHtml) {
    return '<li class="tour-arch-stat"><span class="tour-label">' + esc(label) + '</span><span class="tour-arch-val">' + valueHtml + '</span></li>';
  }

  function archWait() {
    return '<div class="tour-wait" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
      + '<span>' + esc(tx(['common', 'loading'])) + '</span></div>';
  }

  function renderArchive() {
    const st = archUi.state;
    const list = archUi.list;
    let body;
    let bar = '';
    if (st === 'signin') {
      body = '<p class="tour-note" role="status">' + esc(tx(['archive', 'signIn'])) + '</p>';
    } else if (st === 'error') {
      body = '<div class="tour-wait" role="alert"><p>' + esc(failText(archUi.code || 'generic')) + '</p></div>';
      bar = '<div class="tour-bar">' + btnHtml(tx(['common', 'retry']), 'arch-retry', 'primary') + '</div>';
    } else if (!list) {
      body = archWait();
    } else if (!list.length) {
      body = '<p class="tour-note" role="status">' + esc(tx(['archive', 'empty'])) + '</p>';
    } else {
      body = '<ul class="tour-arch-list">' + list.map((r) => {
        const name = deckName(r.starter, r.deck_label);
        const line = tx(['archive', 'rowLine'], { won: Number(r.won) || 0, lost: Number(r.lost) || 0, n: Number(r.legs) || 1 });
        return '<li><button type="button" class="tour-card tour-arch-row" data-tour-act="arch-open" data-tour-run="' + esc(r.run_id) + '" data-tour-lock>'
          + '<span class="tour-arch-row-main"><span class="tour-arch-name">' + esc(name) + '</span>'
          + '<span class="tour-arch-date">' + esc(archDate(r.ended_at)) + '</span></span>'
          + '<span class="tour-note">' + esc(line) + '</span>'
          + '<span class="tour-arch-row-foot">' + heartsHtml(r.stamina, r.stamina_max, false)
          + (r.from_code ? '<span class="tour-chip">' + esc(tx(['archive', 'fromCode'])) + '</span>' : '')
          + (r.seed_display ? '<span class="tour-arch-code">' + esc(r.seed_display) + '</span>' : '')
          + '</span></button></li>';
      }).join('') + '</ul>';
    }
    return '<div class="tour-view tour-view--archive">'
      + headHtml(tx(['archive', 'title']), 'arch-back', tx(['setup', 'back']))
      + '<p class="tour-tagline">' + esc(tx(['archive', 'sub'])) + '</p>'
      + body + bar + '</div>';
  }

  function renderArchiveOne() {
    const e = archUi.entry;
    let body;
    let bar = '';
    if (archUi.state === 'error') {
      body = '<div class="tour-wait" role="alert"><p>' + esc(archUi.code === 'run_not_found' ? tx(['archive', 'notFound']) : failText(archUi.code || 'generic')) + '</p></div>';
    } else if (!e) {
      body = archWait();
    } else {
      wantCatalog();
      body = withRun(e, () => {
        const results = Array.isArray(e.results) ? e.results.filter(Boolean) : [];
        const won = results.filter((r) => r.won).length;
        const lost = results.length - won;
        const turns = results.reduce((n, r) => n + (Number(r.turns) || 0), 0);
        const wallet = e.wallet || {};
        const swaps = Array.isArray(e.swaps) ? e.swaps : [];
        const mods = Array.isArray(e.mods) ? e.mods : [];
        const coins = Number(e.coins && e.coins.granted) || 0;
        let h = '<section class="tour-card"><ul class="tour-arch-stats">'
          + archStat(tx(['archive', 'date']), esc(archDate(e.ended_at)))
          + archStat(tx(['archive', 'won']), esc(String(won)))
          + archStat(tx(['archive', 'lost']), esc(String(lost)))
          + archStat(tx(['archive', 'turns']), esc(String(turns)))
          + archStat(tx(['route', 'stamina']), heartsHtml(e.stamina, e.stamina_max, false))
          + archStat(tx(['archive', 'medalsEarned']), medalHtml(Number(wallet.earned) || 0))
          + archStat(tx(['archive', 'medalsSpent']), medalHtml(Number(wallet.spent) || 0))
          + (coins > 0 ? archStat(tx(['archive', 'coins']), esc(String(coins))) : '')
          + archStat(tx(['archive', 'swapped']), esc(String(swaps.length)))
          + archStat(tx(['archive', 'changed']), esc(String(mods.length)))
          + '</ul>'
          + (e.seed_display ? '<p class="tour-note tour-arch-codeline"><span class="tour-label">' + esc(tx(['route', 'seed'])) + '</span> '
            + '<span class="tour-arch-code">' + esc(e.seed_display) + '</span>'
            + (e.from_code ? ' <span class="tour-chip">' + esc(tx(['archive', 'fromCode'])) + '</span>' : '') + '</p>' : '')
          + '</section>';
        // What the build was made of besides cards.
        let kit = tipRowHtml(tx(['relics', 'label']), 'tour-relic', runRelics().map((id) => ({ text: tx(['relicName', String(id)]), tip: tx(['relicDesc', String(id)]) })));
        const spot = runSpot();
        if (spot.length) {
          kit += tipRowHtml(tx(['spotlight', 'label']), 'tour-spotchip', spot.map((id) => ({ text: tx(['spotName', String(id)]), tip: tx(['spotDesc', String(id)]) })));
        }
        const perks = Array.isArray(e.perks) ? e.perks.filter(Boolean) : [];
        if (perks.length) {
          kit += tipRowHtml(tx(['route', 'perks']), 'tour-perk', perks.map((id) => ({ text: upgradeName(id), tip: tx(['upgradeDesc', String(id)]) })));
        }
        const meta = e.meta && typeof e.meta === 'object' ? e.meta : {};
        const ups = Object.keys(meta).filter((id) => id !== 'rehearsal_pct' && Number(meta[id]) > 0 && tx(['upgradeName', id]));
        if (ups.length) {
          kit += tipRowHtml(tx(['archive', 'upgrades']), 'tour-perk', ups.map((id) => ({
            text: upgradeName(id) + ' ' + tx(['archive', 'level'], { n: Number(meta[id]) }), tip: tx(['upgradeDesc', id]),
          })));
        }
        if (kit) h += '<section class="tour-card tour-arch-kit">' + kit + '</section>';
        // Every match, map by map.
        if (results.length) {
          const legs = {};
          results.forEach((r) => { const k = Number(r.leg) || 0; (legs[k] = legs[k] || []).push(r); });
          h += '<section class="tour-card"><h3 class="tour-h3">' + esc(tx(['archive', 'matches'])) + '</h3>';
          Object.keys(legs).map(Number).sort((a, b) => a - b).forEach((k) => {
            h += '<h4 class="tour-h4">' + esc(tx(['archive', 'map'], { n: k + 1 })) + '</h4><ul class="tour-arch-results">'
              + legs[k].map((r) => '<li class="' + (r.won ? 'is-won' : 'is-lost') + '">' + iconHtml(r.kind)
                + '<span class="tour-arch-kind">' + esc(tx(['kind', String(r.kind || '')]) || String(r.kind || '')) + '</span>'
                + '<span class="tour-chip">' + esc(r.won ? tx(['archive', 'resultWon']) : tx(['archive', 'resultLost'])) + '</span>'
                + (Number(r.turns) > 0 ? '<span class="tour-note">' + esc(tx(['archive', 'turnsN'], { n: Number(r.turns) })) + '</span>' : '')
                + '</li>').join('') + '</ul>';
          });
          h += '</section>';
        }
        // The deck that finished the Tour.
        const g = deckGroups();
        const grid = (rows, live) => '<div class="tour-grid' + (live ? ' tour-grid--live' : '') + '">' + rows.map((r) => cardBtnHtml(r.no, {
          count: r.count, badge: r.fresh ? tx(['deck', 'newBadge']) : '', mods: r.mods,
        })).join('') + '</div>';
        h += '<section class="tour-card tour-arch-deck"><h3 class="tour-h3">' + esc(tx(['archive', 'deck'])) + '</h3>';
        if (!catalogLoaded()) {
          h += grid(g.members.concat(g.lives), false);
        } else {
          h += '<h4 class="tour-h4">' + esc(tx(['deck', 'members'], { n: g.memberCount })) + '</h4>' + grid(g.members, false);
          if (g.lives.length) h += '<h4 class="tour-h4">' + esc(tx(['deck', 'lives'], { n: g.liveCount })) + '</h4>' + grid(g.lives, true);
          h += skillLinesHtml(g.members);
        }
        h += '</section>';
        if (swaps.length) {
          h += '<section class="tour-card"><h3 class="tour-h3">' + esc(tx(['summary', 'changes'])) + '</h3><ul class="tour-changes">'
            + swaps.map((sw) => '<li>' + cardBtnHtml(sw.in, { cls: 'tour-change-face' })
              + '<span class="tour-change-text">' + esc(tx(['summary', 'swapLine'], { in: cardName(sw.in), out: cardName(sw.out) })) + '</span></li>').join('')
            + '</ul></section>';
        }
        return h;
      });
    }
    const title = e ? deckName(e.starter, e.deck_label) : tx(['archive', 'title']);
    return '<div class="tour-view tour-view--archive tour-view--archive-one">'
      + headHtml(title, 'arch-list', tx(['setup', 'back']))
      + body + bar + '</div>';
  }

  /** tour_archive is about the login, not a run. With a run id it reads one kept Tour in full. */
  async function loadArchive(runId) {
    const mine = ++archSeq;
    let d = null;
    let code = '';
    try {
      if (typeof global.apiPost !== 'function') throw new Error('api client missing');
      d = await global.apiPost('tour_archive', runId ? { run: runId } : {}, { silent: true });
    } catch (e) {
      code = Number(e && e.httpStatus) === 429 ? 'busy' : 'network';
    }
    if (mine !== archSeq) return;
    if (!code && (!d || typeof d !== 'object')) code = 'generic';
    if (!code && d.success !== true) code = String(d.code || 'generic');
    if (!code && runId && !(d.entry && typeof d.entry === 'object')) code = 'run_not_found';
    if (code === 'sign_in_required') {
      archUi = { state: 'signin', list: null, entry: null, code: '' };
      view = 'archive';
    } else if (code) {
      archUi.state = 'error';
      archUi.code = code;
    } else if (runId) {
      archUi.state = 'ready';
      archUi.entry = d.entry;
    } else {
      archUi.state = 'ready';
      archUi.list = Array.isArray(d.archive) ? d.archive.filter((r) => r && r.run_id) : [];
    }
    if (tourActive() && (view === 'archive' || view === 'archive-one')) render();
  }

  function openArchive() {
    if (busy) return;
    closeSheet();
    view = 'archive';
    archUi = { state: 'loading', list: null, entry: null, code: '' };
    render();
    void loadArchive('');
  }

  function openArchiveOne(runId) {
    if (busy || !runId) return;
    view = 'archive-one';
    archUi.state = 'loading';
    archUi.entry = null;
    archUi.code = '';
    render();
    void loadArchive(String(runId));
  }

  /** Tour Medals a finished run keeps on the account. */
  function medalsLines() {
    const c = run.coins || {};
    const bank = run.bank || {};
    if (run.mine === false || !run.wallet || run.from_code || c.state === 'code') return [];
    if (run.signed_in === false || c.state === 'guest') return [{ text: tx(['summary', 'medalsGuest']), note: true }];
    const lines = [];
    if (c.state === 'paid') {
      const granted = Number(bank.granted) || 0;
      if (granted > 0) lines.push({ text: tx(['summary', 'medalsPaid'], { n: granted }) });
      else lines.push({ text: tx(['summary', 'medalsNone']), note: true });
      if (bank.balance != null) lines.push({ text: tx(['summary', 'medalsBalance'], { n: Number(bank.balance) || 0 }), note: true });
    } else {
      const amount = Number(bank.amount) || 0;
      if (amount > 0) lines.push({ text: tx(['summary', 'medalsKept'], { n: amount }) });
      else lines.push({ text: tx(['summary', 'medalsNone']), note: true });
    }
    return lines;
  }

  function coinsHtml() {
    const c = run.coins || {};
    const granted = Number(c.granted) || 0;
    const lines = [];
    // Started under another login: its Coins go to that account, so no amount is shown here.
    if (run.mine === false) lines.push(tx(['route', 'notYours']));
    else if (run.from_code || c.state === 'code') lines.push(tx(['summary', 'coinsCode']));
    else if (c.state === 'pending') lines.push(tx(['summary', 'coinsPending']));
    else if (c.state === 'guest') lines.push(tx(['summary', 'coinsGuest']));
    else if (c.state === 'paid' && granted > 0) lines.push(tx(['summary', 'coinsPaid'], { n: granted }));
    else if (!c.capped) lines.push(tx(['summary', 'coinsNone']));
    if (c.capped && run.mine !== false) lines.push(tx(['summary', 'coinsCapped']));
    const medals = medalsLines();
    const paidUp = c.state === 'paid' && run.mine !== false && run.signed_in !== false;
    return '<section class="tour-card tour-coinsbox" aria-live="polite">'
      + lines.map((l, i) => '<p class="' + (i === 0 ? 'tour-coins-main' : 'tour-note') + '">' + esc(l) + '</p>').join('')
      + medals.map((l) => '<p class="' + (l.note ? 'tour-note' : 'tour-coins-main tour-medals-main') + '">' + esc(l.text) + '</p>').join('')
      + (paidUp && signedIn() && Number(run.bank && run.bank.balance) > 0
        ? '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="to-meta">' + esc(tx(['summary', 'toUpgrades'])) + '</button></p>'
        : '')
      + '</section>';
  }

  /** On the summary of a completed Tour: where its build is kept. */
  function archiveNoteHtml() {
    if (!run || run.status !== 'cleared') return '';
    if (run.signed_in === false) return '<p class="tour-note">' + esc(tx(['archive', 'savedGuest'])) + '</p>';
    if (run.mine === false || !run.archive) return '';
    return '<section class="tour-card tour-home-up"><p class="tour-note">'
      + esc(run.archive === 'saved' ? tx(['archive', 'saved']) : tx(['archive', 'saving'])) + '</p>'
      + (run.archive === 'saved' ? btnHtml(tx(['archive', 'title']), 'to-archive', 'ghost') : '') + '</section>';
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
      + '<p class="tour-tagline">' + esc(tx(['summary', 'stopsWon'], { n: stopsWon() })) + '</p>'
      // A run from before the map existed comes back ended and has only its list of stops.
      + (mapLayers().length
        ? '<section class="tour-card tour-mapbox"><h3 class="tour-h3">' + esc(tx(['map', 'title'])) + '</h3>' + mapHtml(false) + '</section>'
        : stopsHtml(false))
      + coinsHtml()
      + archiveNoteHtml()
      + (charms()?.summaryHtml(run) || '')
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
    // The bond the Tour earned has arrived: show what it unlocked, once, with its sound.
    if (run.charm_news && !result) charms()?.celebrate(run);
    if ((c.state === 'pending' || run.charms === 'pending') && summaryPolls.n < 3) {
      const forRun = run.run_id;
      summaryTimer = setTimeout(async () => {
        summaryTimer = null;
        if (!tourActive() || view !== 'summary' || !run || run.run_id !== forRun) return;
        summaryPolls.n++;
        await refreshState();
        if (tourActive() && view === 'summary') showRunView();
      }, 3000);
    }
    // Missions first: the profile request behind syncCoins would complete them without a word.
    const missionKey = [run.run_id, c.state, run.charms, run.archive].join('|');
    let missions = Promise.resolve();
    if (signedIn() && c.state !== 'pending' && missionsSyncedFor !== missionKey) {
      missionsSyncedFor = missionKey;
      missions = syncMissions();
    }
    if (c.state === 'paid' && coinsSyncedFor !== run.run_id) {
      coinsSyncedFor = run.run_id;
      void missions.then(() => syncCoins(c.balance));
    }
  }

  /** Complete the Live Tour missions this account has reached (first clear, charms, upgrades). */
  async function syncMissions() {
    try { await global.TCGMissions?.syncProgress?.(true); } catch (e) { /* missions are optional */ }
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
    if (run.stage === 'shop' && run.shop) return 'shop';
    if (run.stage === 'mod' && run.backstage) return 'backstage';
    if (run.stage === 'gacha' && run.gacha) return 'gacha';
    if (run.stage === 'workshop' && run.workshop) return 'workshop';
    if (run.stage === 'studio' && run.studio) return 'studio';
    if (run.stage === 'event' && run.event) return 'event';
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
    const stopView = view === 'gacha' || view === 'workshop' || view === 'event' || view === 'studio';
    if ((view === 'route' || view === 'draft' || view === 'shop' || view === 'backstage' || view === 'summary' || stopView) && !run) view = pointer ? 'error' : 'home';
    if (view === 'draft' && !(run.draft && Array.isArray(run.draft.offer))) view = viewForRun();
    if (view === 'shop' && !run.shop) view = viewForRun();
    if (view === 'backstage' && !run.backstage) view = viewForRun();
    if (stopView && !run[view]) view = viewForRun();
    if (!(sheetKind === 'guide' && view === 'home') && view !== 'draft' && view !== 'route' && view !== 'shop' && view !== 'backstage' && view !== 'gacha' && view !== 'workshop' && view !== 'event' && view !== 'studio') closeSheet();
    let html;
    try {
      switch (view) {
        case 'loading': html = renderLoading(); break;
        case 'error': html = renderError(); break;
        case 'setup': html = renderSetup(); break;
        case 'route': html = renderRoute(); break;
        case 'draft': html = renderDraft(); break;
        case 'shop': html = renderShop(); break;
        case 'backstage': html = renderBackstage(); break;
        case 'gacha': html = renderGacha(); break;
        case 'workshop': html = renderWorkshop(); break;
        case 'studio': html = renderStudio(); break;
        case 'event': html = renderEvent(); break;
        case 'meta': html = renderMeta(); break;
        case 'charms': html = charms() ? charms().galleryHtml() : renderHome(); break;
        case 'archive': html = renderArchive(); break;
        case 'archive-one': html = renderArchiveOne(); break;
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
    // The map scrolls on its own: keep its place while the run stands still, else show the current layer.
    const mapKey = run ? [run.run_id, run.stop, run.stage, run.status].join('|') : '';
    const oldMap = root.querySelector('.tour-map-scroll');
    const mapTop = same && oldMap && mapKey === lastMapKey ? oldMap.scrollTop : null;
    lastMapKey = mapKey;
    const typing = same && view === 'setup' && document.activeElement && document.activeElement.id === 'tour-seed-input'
      ? { start: document.activeElement.selectionStart, end: document.activeElement.selectionEnd }
      : null;
    root.innerHTML = html;
    paintSkillTexts(root);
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
    if (view === 'route' || view === 'summary') placeMap(mapTop, view === 'route');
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
    // A copy this Tour has changed is its own tile, with its badges.
    main.forEach((no, i) => {
      const mods = modsAt(i);
      const key = no + (mods.length ? '|' + i : '');
      if (!counts[key]) { counts[key] = { no, n: 0, mods }; order.push(key); }
      counts[key].n++;
    });
    const rows = order.map((key) => ({ no: counts[key].no, count: counts[key].n, mods: counts[key].mods, fresh: !!drafted[counts[key].no] }));
    rows.sort((a, b) => (a.fresh === b.fresh ? 0 : (a.fresh ? -1 : 1)));
    const lives = rows.filter((r) => cardIsLive(r.no));
    const members = rows.filter((r) => !cardIsLive(r.no));
    const total = (list) => list.reduce((n, r) => n + r.count, 0);
    return { members, lives, memberCount: total(members), liveCount: total(lives) };
  }

  /** What each icon on the map stands for: matches first, then the other stops. */
  const GUIDE_KINDS = [['matches', ['sprint', 'head', 'elite', 'encore', 'boss']], ['others', ['shop', 'rest', 'gacha', 'workshop', 'studio', 'event']]];
  /** The names a kind of stop goes by on the map, when it is not just its own (the rows of TOUR_PLAN_LAYERS). */
  const GUIDE_VENUES = {
    sprint: ['street', 'livehouse', 'hall', 'arena'],
    head: ['livehouse', 'hall', 'arena', 'stadium'],
    elite: ['arena', 'stadium'],
    boss: ['dome'],
  };

  function guideHtml() {
    const say = (kind) => {
      if (kind === 'boss') return [tx(['guide', 'boss']), tx(['stakes', 'bossEven']), tx(['guide', 'bossLater']), tx(['rule', 'guide'])];
      if (kind === 'elite') return [tx(['stakes', kind]), tx(['guide', 'elite']), tx(['rule', 'guide'])];
      if (kind === 'encore') return [tx(['stakes', kind]), tx(['guide', 'encore'])];
      if (isMatchKind(kind)) return [tx(['stakes', kind]), tx(['rule', 'guide'])];
      return [{
        shop: tx(['map', 'shopDesc']), rest: tx(['map', 'restDesc']), gacha: tx(['map', 'gachaDesc']),
        workshop: tx(['map', 'workshopDesc']), studio: tx(['map', 'studioDesc']), event: tx(['map', 'eventDesc']),
      }[kind]];
    };
    return GUIDE_KINDS.map(([head, kinds]) => '<h4 class="tour-h4">' + esc(head === 'matches' ? tx(['guide', 'matches']) : tx(['guide', 'others'])) + '</h4>'
      + (head === 'matches' ? '<p class="tour-note">' + esc(tx(['guide', 'matchesSub'], { cards: offerCards() })) + ' ' + esc(tx(['guide', 'venues'])) + '</p>' : '')
      + '<ul class="tour-guide">' + kinds.map((kind) => {
        const name = tx(['kind', kind]);
        const names = (GUIDE_VENUES[kind] || [kind]).map((v) => tx(['venue', v]));
        return '<li class="tour-guide-row"><span class="tour-stop-mark" aria-hidden="true">' + iconHtml(kind) + '</span>'
          + '<div><p class="tour-guide-name">' + names.map((v) => '<span class="tour-guide-venue">' + esc(v) + '</span>').join(' \u00b7 ')
          + (names[0] !== name ? ' <span class="tour-guide-kind">' + esc(name) + '</span>' : '') + '</p>'
          + '<p class="tour-note">' + say(kind).filter(Boolean).map(esc).join(' ') + '</p></div></li>';
      }).join('') + '</ul>').join('');
  }

  function guideBtnHtml() {
    return '<button type="button" class="tour-link tour-guide-btn" data-tour-act="guide">' + esc(tx(['guide', 'open'])) + '</button>';
  }

  function renderSheet() {
    const box = sheetBox();
    if (!sheetKind || (!run && sheetKind !== 'guide') || !packReady()) { closeSheet(); return; }
    let title;
    let body = '';
    if (sheetKind === 'guide') {
      title = tx(['guide', 'title']);
      body = guideHtml();
    } else if (sheetKind === 'deck') {
      title = tx(['deck', 'title']);
      const g = deckGroups();
      const grid = (rows, live) => '<div class="tour-grid' + (live ? ' tour-grid--live' : '') + '">' + rows.map((r) => cardBtnHtml(r.no, {
        count: r.count, badge: r.fresh ? tx(['deck', 'newBadge']) : '', mods: r.mods,
      })).join('') + '</div>';
      if (!catalogLoaded()) {
        // Without the catalog a Member cannot be told from a Live: one plain list until it arrives.
        body = grid(g.members.concat(g.lives), false);
      } else {
        body = '<h4 class="tour-h4">' + esc(tx(['deck', 'members'], { n: g.memberCount })) + '</h4>' + grid(g.members, false);
        if (g.lives.length) body += '<h4 class="tour-h4">' + esc(tx(['deck', 'lives'], { n: g.liveCount })) + '</h4>' + grid(g.lives, true);
        body += skillLinesHtml(g.members);
      }
    } else if (sheetKind === 'remove') {
      const rm = run.shop && run.shop.remove;
      const list = rm && Array.isArray(rm.removable) ? rm.removable : [];
      if (view !== 'shop' || !list.length) { closeSheet(); return; }
      title = tx(['shop', 'removePick']);
      const main = deckMain();
      const seen = {};
      const rows = [];
      list.forEach((idx) => {
        const no = main[idx];
        const mods = modsAt(idx);
        const key = no + (mods.length ? '|' + idx : '');
        if (no == null) return;
        if (!seen[key]) { seen[key] = { index: idx, no, mods, count: 0 }; rows.push(seen[key]); }
        seen[key].count++;
      });
      body = '<div class="tour-grid">' + rows.map((c) => {
        const name = cardName(c.no);
        return '<button type="button" class="tour-cardbtn tour-out" data-tour-act="remove-pick" data-tour-i="' + c.index + '" aria-label="' + esc(name) + '">'
          + faceHtml(c.no)
          + (c.mods.length ? modBadgesHtml(c.mods) : '')
          + (c.count > 1 ? '<span class="tour-count" aria-hidden="true">×' + c.count + '</span>' : '')
          + '<span class="tour-cardname" aria-hidden="true">' + esc(name) + '</span>'
          + '</button>';
      }).join('') + '</div>';
    } else {
      const src = (view === 'draft' || view === 'shop' || view === 'gacha') ? swapSource() : null;
      const ui = src && src.ui;
      if (!ui || ui.pick == null) { closeSheet(); return; }
      title = tx(['draft', 'pickOut']);
      const first = draftDefaultOut(ui.pick);
      const offerNo = src.offer[ui.pick];
      body = '<div class="tour-grid' + (cardIsLive(offerNo) ? ' tour-grid--live' : '') + '">' + draftOutChoices(ui.pick).map((c) => {
        const name = cardName(c.no);
        const on = c.index === ui.replace || deckMain()[ui.replace] === c.no;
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
    paintSkillTexts(box);
    const wasHidden = box.hidden;
    box.hidden = false;
    document.body.classList.add('tour-sheet-open');
    if (wasHidden) {
      try { box.querySelector('.tour-sheet-close')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
  }

  function openSheet(kind) {
    if (!run && kind !== 'guide') return;
    // Remember which control opened the sheet, so focus can go back to it.
    if (!sheetKind) sheetOpener = kind === 'deck' || kind === 'guide' ? kind : 'change';
    sheetKind = kind;
    if (kind !== 'guide') wantCatalog();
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
      const spot = setupSpot();
      if (spot.length) body.spotlight = spot;
      // The charm taken along: the one chosen on Setup, or for "same code again" the one this Tour carried.
      const charm = seedAgain ? String((run && run.charm && run.charm.id) || '') : String(setupUi.charm || '');
      if (charm && signedIn()) body.charm = charm;
      const spare = seedAgain ? String((run && run.charm_can && run.charm_can.spare && run.charm_can.spare.id) || '') : String(setupUi.spare || '');
      if (spare && spare !== charm && signedIn() && (seedAgain || charms()?.upgradeLevel('charm_pocket') > 0)) body.charm2 = spare;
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
      setupUi = { starter: null, code: '', check: null, serverCode: '', spot: [], charm: '', spare: '' };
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
    // Only a match stop has a room; a route choice or a shop is handled on its own screen.
    if (!cur || !isMatchKind(cur.kind) || (run.stage !== 'ready' && run.stage !== 'match')) return;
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
      const stakes = cur ? stakesText(cur) : '';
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

  async function endFromRoute(action, extra) {
    if (busy || !run || !pointer) return;
    const openRoom = run.room && run.room.room_id;
    const staminaBefore = Number(run.stamina) || 0;
    setBusy(true);
    try {
      const res = await call(action, extra || {});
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
    const src = (view === 'draft' || view === 'shop' || view === 'gacha') ? swapSource() : null;
    const ui = src && src.ui;
    if (busy || !ui || ui.pick == null) return;
    if (draftLegal(ui.pick).indexOf(index) < 0) return;
    ui.replace = index;
    closeSheet();
    render();
  }

  // ── Route choice and shop actions ────────────────────

  function selectNode(lane) {
    if (busy || view !== 'route' || !run || run.stage !== 'route' || !run.route) return;
    syncRouteUi();
    if (!routeUi || (Array.isArray(run.route.options) ? run.route.options : []).indexOf(lane) < 0) return;
    routeUi.lane = lane;
    render();
    const root = $('tour-root');
    try {
      root.querySelector('.tour-node[aria-pressed="true"]')?.focus({ preventScroll: true });
      root.querySelector('#tour-preview')?.scrollIntoView({ block: 'nearest', behavior: reducedMotion() ? 'auto' : 'smooth' });
    } catch (e) { /* ignore */ }
  }

  async function routePick() {
    if (busy || view !== 'route' || !run || run.stage !== 'route' || !run.route || !routeNode()) return;
    const body = { stop: run.route.stop, lane: routeUi.lane };
    setBusy(true);
    try {
      const res = await call('tour_route_pick', body);
      routeUi = null;
      if (!res.ok) { await recover(res); return; }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  function shopPickCard(i) {
    if (busy || view !== 'shop' || !run || !run.shop || !shopUi) return;
    const card = shopCards()[i];
    if (!card || shopBlock(card) || !draftLegal(i).length) return;
    shopUi.pick = i;
    shopUi.replace = draftDefaultOut(i);
    render();
  }

  /** Buy one shop item. A card also names the deck card it replaces. */
  async function shopBuy(itemId, removeIndex) {
    if (busy || view !== 'shop' || !run || !run.shop || !shopUi) return;
    const item = shopItems().find((it) => it.item === itemId);
    if (!item || shopBlock(item)) return;
    const body = { stop: run.shop.stop, item: itemId };
    let inNo = null;
    let outNo = null;
    if (itemId === 'remove') {
      // Which card goes is chosen first; the choice comes back here with its deck position.
      if (removeIndex == null) { openSheet('remove'); return; }
      if ((Array.isArray(item.removable) ? item.removable : []).indexOf(removeIndex) < 0) return;
      body.replace_index = removeIndex;
      outNo = deckMain()[removeIndex];
    }
    if (item.no) {
      const i = shopCards().indexOf(item);
      if (shopUi.pick !== i || shopUi.replace == null || draftLegal(i).indexOf(shopUi.replace) < 0) return;
      body.replace_index = shopUi.replace;
      inNo = item.no;
      outNo = deckMain()[shopUi.replace];
    }
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_shop_buy', body);
      if (shopUi) { shopUi.pick = null; shopUi.replace = null; }
      // A refusal comes with the run as it stands: recover() says why and draws the shop from it.
      if (!res.ok) { await recover(res); return; }
      if (item.no) notifyOk(tx(['draft', 'added'], { in: cardName(inNo), out: cardName(outNo) }), 3600);
      else if (item.id) notifyOk(tx(['shop', 'bought'], { name: upgradeName(item.id) }), 3200);
      else if (item.tool) notifyOk(tx(['shop', 'bought'], { name: toolName(item.tool) }), 3200);
      else if (itemId === 'reroll') notifyOk(tx(['shop', 'boughtReroll']), 3200);
      else if (itemId === 'remove') notifyOk(tx(['shop', 'removed'], { card: cardName(outNo) }), 3600);
      else notifyOk(tx(['shop', 'boughtStamina']), 3200);
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  async function shopLeave() {
    if (busy || !run || !run.shop) return;
    const body = { stop: run.shop.stop };
    setBusy(true);
    try {
      closeSheet();
      const res = await call('tour_shop_leave', body);
      shopUi = null;
      if (!res.ok) { await recover(res); return; }
      if (tourActive()) showRunView();
    } finally {
      setBusy(false);
    }
  }

  /** Walking out with Medals that could have bought something is asked about once. */
  function askLeaveShop() {
    if (busy || view !== 'shop' || !run || !run.shop) return;
    if (!shopBoughtAny() && shopCanAfford()) {
      askConfirm(tx(['shop', 'leaveTitle']), tx(['shop', 'leaveBody']), tx(['shop', 'leave']), tx(['shop', 'stay']), shopLeave);
      return;
    }
    void shopLeave();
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
      else if (won && result.kind === 'boss') title = run && run.stage === 'mod' ? tx(['result', 'mapClearedTitle']) : tx(['summary', 'clearedTitle']);
      else title = won ? tx(['result', 'winTitle']) : tx(['result', 'loseTitle']);
      const lost = !!(lr && Number(lr.stamina_delta) < 0);
      const left = run ? Number(run.stamina) || 0 : 0;
      const coins = lr ? Number(lr.coins_delta) || 0 : 0;
      const medals = lr ? Number(lr.medals_delta) || 0 : 0;
      const ended = !run || run.status !== 'active' || run.stage === 'done';
      let next = tx(['result', 'continue']);
      if (ended) next = tx(['result', 'toSummary']);
      else if (run.stage === 'draft') next = tx(['result', 'toDraft']);
      else if (run.stage === 'route') next = tx(['result', 'toRoute']);
      else if (run.stage === 'shop') next = tx(['result', 'toShop']);
      else if (run.stage === 'mod') next = tx(['result', 'toIntermission']);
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
      if (medals > 0 && run) body += '<p class="tour-result-coins tour-result-medals">' + esc(tx(['result', 'medals'], { n: medals })) + '</p>';
      if (won && lr && lr.gain && lr.gain.item) body += '<p class="tour-result-coins tour-result-medals">' + esc(tx(['event', 'gotItem'], { name: toolName(lr.gain.item) })) + '</p>';
      if (!won && lr && lr.gain && lr.gain.saved) body += '<p class="tour-result-coins tour-result-medals">' + esc(tx(['relics', 'saved'])) + '</p>';
      if (run && lr) body += charms()?.resultHtml(run, lr) || '';
      if (!won && !ended && result.kind === 'boss') body += '<p class="tour-result-text">' + esc(tx(['stakes', 'bossRetry'])) + '</p>';
      // The Route behind the card has both ways on: play the stop again, or move on.
      if (!won && !ended && run.retry && Number(run.retry.price) > 0) body += '<p class="tour-result-text">' + esc(tx(['route', 'retryPay'], { n: Number(run.retry.price) })) + '</p>';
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

  /**
   * Leave an open match without giving it up: the board goes away, the room stays, and the Route
   * offers "Resume match" (also after a reload or later on, while the room exists).
   */
  function leaveMatch() {
    const btn = $('btn-tour-leave');
    if (!pointer || !pointer.room_id || resultOpen() || !btn || btn.hidden) return;
    teardownMatch();
    hidePill();
    if (typeof global.showScr === 'function') global.showScr('tour');
    lastRendered = null;
    view = 'loading';
    render();
    notifyOk(tx(['match', 'left']), 4200);
    void refreshState().then((ok) => {
      if (!tourActive()) return;
      if (!ok && pointer && !run) { errorTries++; view = 'error'; render(); return; }
      showRunView();
    });
  }

  // ── In-match pill ────────────────────────────────────

  function hidePill() {
    const pill = $('tour-match-pill');
    if (pill) pill.hidden = true;
    const leave = $('btn-tour-leave');
    if (leave) leave.hidden = true;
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
      const total = Number(info.total) || (run && Number(run.total)) || 7;
      const stop = info.stop != null ? Number(info.stop) : (run ? Number(run.stop) || 0 : 0);
      let html = '<span class="tour-pill-main">' + esc(tx(['match', 'pill'], { n: stop + 1, total })) + '</span>';
      if (info.goal_live) html += '<span class="tour-pill-goal">' + esc(tx(['match', 'encoreGoal'], { live: cardName(info.goal_live) })) + '</span>';
      const pillRule = ruleText(info.rule);
      if (pillRule) html += '<span class="tour-pill-goal tour-pill-rule">\u2605 ' + esc(pillRule.name) + ': ' + esc(pillRule.desc) + '</span>';
      if (pill.innerHTML !== html) pill.innerHTML = html;
      pill.hidden = false;
      const leave = $('btn-tour-leave');
      if (leave) {
        const text = tx(['match', 'leave']);
        if (leave.textContent !== text) leave.textContent = text;
        leave.hidden = !!(g.gameState && g.gameState.status === 'finished');
      }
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

  /** With a run under way the menu tile reads "Continue Tour · Stop n of 7". */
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
        sub.textContent = tx(['home', 'continueSub'], { n: stopNumber(run), total: Number(run.total) || 7 });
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
    // The Upgrades screen is not about the run: it stays until the player goes back.
    if (view === 'meta' || view === 'archive' || view === 'archive-one') return;
    if (!pointer || runSignature() !== before || view === 'loading' || view === 'error') showRunView();
  }

  function runSignature() {
    if (!run) return '';
    return [run.run_id, run.status, run.stage, run.stop, run.attempt, run.stamina,
      (run.swaps || []).length, run.coins && run.coins.state, run.room && run.room.room_id,
      run.wallet && run.wallet.have, (run.perks || []).length, run.bank && run.bank.balance].join('|');
  }

  function onAuthReady() {
    // Whose upgrades these are may have changed with the login.
    if (view === 'meta' && tourActive() && !busy) { metaUi = { state: 'loading', data: null, code: '' }; render(); void loadMeta(''); }
    charms()?.forget();
    if ((view === 'charms' || view === 'setup') && tourActive()) { void charms()?.load(true); render(); }
    // So may whose Past Tours these are.
    if ((view === 'archive' || view === 'archive-one') && tourActive() && !busy) openArchive();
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
      case 'to-charms':
        if (!busy) {
          // Remember where the list was opened from, so Back returns there (the break between maps, the setup screen).
          if (view !== 'charms') charmsFrom = view;
          closeSheet(); view = 'charms'; render(); void charms()?.load();
        }
        break;
      case 'charms-back':
        if (busy) break;
        if (charmsFrom === 'setup') { view = 'setup'; render(); }
        else if (charmsFrom && charmsFrom !== 'home' && run && tourActive()) showRunView();
        else { view = 'home'; render(); }
        charmsFrom = '';
        break;
      case 'charms-retry': void charms()?.load(true); render(); break;
      case 'charm-pick': if (!busy) { setupUi.charm = btn.getAttribute('data-tour-key') || ''; if (setupUi.spare === setupUi.charm) setupUi.spare = ''; render(); } break;
      case 'charm-spare': if (!busy) { setupUi.spare = btn.getAttribute('data-tour-key') || ''; render(); } break;
      case 'charm-switch':
        if (busy || !run || !run.charm_can || !run.charm_can.switch || !run.charm_can.spare) break;
        {
          const to = charms()?.name(run.charm_can.spare.id) || '';
          void stopAct({ stop: Number(run.stop) || 0, act: 'charm_switch' }, () => { notifyOk(tx(['charms', 'switched'], { name: to }), 3200); });
        }
        break;
      case 'draft-reroll':
        if (busy || view !== 'draft' || !run || !run.draft || !run.draft.again) break;
        void stopAct({ stop: Number(run.draft.stop) || 0, act: 'draft_reroll' }, () => { draftUi = null; });
        break;
      case 'charm-swap': if (!busy && view === 'backstage' && modUi) { modUi.charm = btn.getAttribute('data-tour-key') || ''; render(); } break;
      case 'charm-skip':
        if (busy || !run || !run.charm_can || !run.charm_can.skip) break;
        askConfirm(tx(['charms', 'skipTitle']), tx(['charms', 'skipBody']), tx(['charms', 'skipYes']), tx(['charms', 'cancel']),
          () => { void stopAct({ stop: Number(run.stop) || 0, act: 'charm_skip' }); });
        break;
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
      case 'spot': {
        if (busy) break;
        const id = btn.getAttribute('data-tour-key');
        if (!Object.prototype.hasOwnProperty.call(SPOTLIGHT, id)) break;
        const on = setupSpot();
        const at = on.indexOf(id);
        if (at >= 0) on.splice(at, 1);
        else on.push(id);
        setupUi.spot = on;
        syncSetupUi();
        break;
      }
      case 'tip': notify(btn.getAttribute('data-tour-tip') || '', 5200); break;
      case 'relic-choose':
        if (busy || view !== 'backstage' || !modUi) break;
        modUi.relic = Number(btn.getAttribute('data-tour-i')) || 0;
        render();
        break;
      case 'begin': void beginTour(); break;
      case 'card': openCard(btn.getAttribute('data-tour-card')); break;
      case 'copy': void copyCode(); break;
      case 'share': void shareCode(); break;
      case 'menu': toggleMenu(); break;
      case 'deck': openSheet('deck'); break;
      case 'guide': openSheet('guide'); break;
      case 'sheet-close': closeSheet(); break;
      case 'start-stop': void startStop(); break;
      case 'forfeit':
        askConfirm(tx(['route', 'forfeit']), tx(['route', 'forfeitConfirm']), tx(['route', 'forfeit']), tx(['route', 'abandonNo']),
          () => endFromRoute('tour_forfeit_stop'));
        break;
      case 'move-on':
        if (busy || !run || !run.retry) break;
        void endFromRoute('tour_forfeit_stop', { stop: Number(run.stop) || 0, attempt: Number(run.attempt) || 0 });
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
      case 'node': selectNode(Number(btn.getAttribute('data-tour-i'))); break;
      case 'route-go': void routePick(); break;
      case 'shop-card': shopPickCard(Number(btn.getAttribute('data-tour-i'))); break;
      case 'shop-buy-card': {
        const card = shopUi && shopUi.pick != null ? shopCards()[shopUi.pick] : null;
        if (card) void shopBuy(card.item);
        break;
      }
      case 'shop-buy': void shopBuy(btn.getAttribute('data-tour-item')); break;
      case 'shop-leave': askLeaveShop(); break;
      case 'to-meta': openMeta(); break;
      case 'to-archive': openArchive(); break;
      case 'arch-retry': openArchive(); break;
      case 'arch-open': openArchiveOne(btn.getAttribute('data-tour-run')); break;
      case 'arch-list':
        // Back from one Tour to the list (kept as loaded).
        archSeq++;
        view = 'archive';
        archUi.entry = null;
        if (!archUi.list) { openArchive(); break; }
        archUi.state = 'ready';
        render();
        break;
      case 'arch-back':
        if (busy) break;
        archSeq++;
        lastRendered = null;
        if (run) showRunView();
        else { view = 'home'; render(); }
        break;
      case 'meta-retry': metaUi = { state: 'loading', data: null, code: '' }; render(); void loadMeta(''); break;
      case 'meta-buy': void loadMeta(btn.getAttribute('data-tour-item')); break;
      case 'meta-back':
        if (busy) break;
        metaSeq++;
        lastRendered = null;
        if (run) showRunView();
        else { view = 'home'; render(); }
        break;
      case 'mod-choose': modChoose(Number(btn.getAttribute('data-tour-i')), Number(btn.getAttribute('data-tour-j'))); break;
      case 'mod-apply': void modPick(false); break;
      case 'mod-skip': void modPick(true); break;
      case 'mod-reroll': void modReroll(); break;
      case 'shop-restock':
        if (busy || view !== 'shop' || !run || !run.shop || !run.shop.restock) break;
        void stopAct({ stop: Number(run.shop.stop) || 0, act: 'shop_restock' }, () => { shopUi = null; });
        break;
      case 'item-toggle': void itemToggle(btn.getAttribute('data-tour-item')); break;
      case 'remove-pick': askRemove(Number(btn.getAttribute('data-tour-i'))); break;
      case 'gacha-roll': void gachaRoll(); break;
      case 'gacha-take': void gachaTake(); break;
      case 'stop-leave': askLeaveStop(); break;
      case 'work-card': workPick(Number(btn.getAttribute('data-tour-i')), null); break;
      case 'work-choose': workPick(null, Number(btn.getAttribute('data-tour-i'))); break;
      case 'work-buy': void workBuy(); break;
      case 'studio-skill': studioPick(Number(btn.getAttribute('data-tour-i')), null); break;
      case 'studio-card': studioPick(null, Number(btn.getAttribute('data-tour-i'))); break;
      case 'studio-roll': void studioRoll(); break;
      case 'studio-buy': void studioBuy(); break;
      case 'event-pick': void eventPick(Number(btn.getAttribute('data-tour-i'))); break;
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
    charms()?.bind({ tx, esc, btnHtml, headHtml, toolName, notifyOk, signedIn, rerender: () => { if (tourActive() && (view === 'charms' || view === 'setup' || view === 'home' || view === 'summary' || view === 'route' || view === 'backstage')) render(); } });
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
    $('btn-tour-leave')?.addEventListener('click', leaveMatch);
    $('btn-auth-tour')?.addEventListener('click', () => { void open(); });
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

  // The match board asks for these by name, so the page itself holds no Tour logic.
  global.tcgCardRunBadgesEl = cardBadgesEl;
  global.tcgFillCardRunMods = fillCardMods;
  global.tcgTourGraftText = graftPromptText;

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
