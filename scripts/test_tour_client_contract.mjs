#!/usr/bin/env node
/**
 * Live Tour: client <-> server contract check, without a browser.
 *
 * Loads client/js/tour-mode.js into a small stand-in page (the real Tour mounts and menu buttons
 * cut out of index.html, the real text packs, the real card catalog) and answers its requests with
 * the fixtures in tests/fixtures/tour/. Those fixtures are real answers of the server's Tour
 * functions, written by scripts/make_tour_fixtures.php. Every step goes through the module's own
 * code paths (TourMode.open, clicks on what it rendered, TourMode.onMatchFinished) and checks:
 *   - the screen that comes up for each answer (ready / match / draft / boss retry / cleared /
 *     failed / ended early / room lost, and every failure code),
 *   - that what it rendered is well-formed and has no blank label, "undefined" or "NaN",
 *   - that every request uses one of the six actions, sends only body keys the server reads, never
 *     a key named "token", and always asks for a silent request.
 *
 *   node scripts/test_tour_client_contract.mjs [fixture dir]
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const fxDir = process.argv[2] ? path.resolve(process.argv[2]) : path.join(root, 'tests', 'fixtures', 'tour');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const moduleSrc = read('client/js/tour-mode.js');
const indexHtml = read('index.html');
const enPack = JSON.parse(read('tour_en.json'));
const catalog = JSON.parse(read('cards.json'));

let fails = 0;
let passes = 0;
let scenarioName = '';
function ok(cond, msg) {
  if (cond) { passes++; return true; }
  fails++;
  console.log('FAIL [' + scenarioName + '] ' + msg);
  return false;
}
function eq(got, want, msg) {
  return ok(got === want, msg + ' (got ' + JSON.stringify(got) + ', want ' + JSON.stringify(want) + ')');
}
const clone = (v) => (v === undefined ? undefined : JSON.parse(JSON.stringify(v)));
const realTimeout = setTimeout;
const pause = (ms) => new Promise((r) => realTimeout(r, ms));

/** English text of a key, with its placeholders filled. */
function T(keyPath, vars) {
  let v = keyPath.split('.').reduce((o, k) => (o && typeof o === 'object' ? o[k] : undefined), enPack);
  if (typeof v !== 'string') throw new Error('tour_en.json has no key ' + keyPath);
  Object.keys(vars || {}).forEach((k) => { v = v.split('{' + k + '}').join(String(vars[k])); });
  return v;
}

// ── Fixtures ─────────────────────────────────────────

const FX = {};
for (const file of fs.readdirSync(fxDir)) {
  if (file.endsWith('.json')) FX[file.slice(0, -5)] = JSON.parse(fs.readFileSync(path.join(fxDir, file), 'utf8'));
}
const NEEDED = [
  'tour_new', 'tour_new_guest', 'tour_state_ready', 'tour_state_match', 'tour_state_match_guest', 'tour_state_draft', 'tour_state_draft_second',
  'tour_state_encore_won', 'tour_state_boss_retry', 'tour_state_cleared', 'tour_state_cleared_guest', 'tour_state_failed',
  'tour_state_voided', 'tour_match_start', 'tour_match_start_guest', 'tour_match_start_encore', 'tour_match_start_boss',
  'tour_match_start_boss_retry', 'tour_draft_pick', 'tour_draft_pick_skip', 'tour_forfeit_stop', 'tour_abandon',
  'room_state_sprint', 'room_state_sprint_finished', 'room_state_encore', 'room_state_encore_cleared', 'room_state_encore_lost',
  'room_state_boss', 'room_state_boss_lost', 'room_state_boss_won',
  'fail_seed_invalid', 'fail_seed_checksum', 'fail_seed_version', 'fail_deck_required', 'fail_run_not_found', 'fail_run_over',
  'fail_stage_mismatch', 'fail_stop_in_progress', 'fail_stop_settled', 'fail_pick_invalid', 'fail_replace_invalid',
  'fail_room_busy', 'fail_tour_unavailable',
];
const missingFx = NEEDED.filter((n) => !FX[n]);
if (missingFx.length) {
  console.log('Missing fixtures in ' + fxDir + ': ' + missingFx.join(', '));
  console.log('Write them with: php -d memory_limit=3G scripts/make_tour_fixtures.php');
  process.exit(1);
}

// ── What the server reads (taken from its source, so a renamed key is noticed) ──

const serverSrc = ['src/Game/Tour/TourApi.php', 'src/Game/Tour/TourRun.php', 'config/rate_limit.php'].map(read).join('\n');
const SERVER_BODY_KEYS = new Set([...serverSrc.matchAll(/\$body\['(\w+)'\]/g)].map((m) => m[1]));
const ACTIONS = ['tour_new', 'tour_state', 'tour_match_start', 'tour_draft_pick', 'tour_forfeit_stop', 'tour_abandon'];
const SERVER_FAIL_CODES = ['seed_invalid', 'seed_checksum', 'seed_version', 'deck_required', 'run_not_found', 'run_over',
  'stage_mismatch', 'stop_in_progress', 'stop_settled', 'pick_invalid', 'replace_invalid', 'room_busy', 'tour_unavailable'];
const BODY_KEYS = {
  tour_new: ['deck', 'name', 'seed'],
  tour_state: ['run_id', 'run_token'],
  tour_match_start: ['run_id', 'run_token', 'name'],
  tour_draft_pick: ['run_id', 'run_token', 'stop', 'pick', 'replace_index'],
  tour_forfeit_stop: ['run_id', 'run_token', 'stop', 'attempt'],
  tour_abandon: ['run_id', 'run_token'],
};

// ── A very small DOM ─────────────────────────────────

const VOID_TAGS = new Set(['IMG', 'INPUT', 'BR', 'HR']);
const decodeEntities = (s) => String(s).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&');

class TextNode {
  constructor(data) { this.nodeType = 3; this.data = data; this.parent = null; }
  get textContent() { return this.data; }
}

function compileSelector(sel, page) {
  return String(sel).split(',').map((one) => {
    const s = one.trim();
    const parts = [];
    const re = /([a-zA-Z][a-zA-Z0-9]*)|#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:="([^"]*)")?\]/y;
    let pos = 0;
    while (pos < s.length) {
      re.lastIndex = pos;
      const m = re.exec(s);
      if (!m) {
        page.errors.push('selector not supported by the test page: ' + sel);
        return null;
      }
      pos = re.lastIndex;
      parts.push(m);
    }
    return parts;
  }).filter(Boolean);
}

function matchesCompiled(el, compiled) {
  return compiled.some((parts) => parts.every((m) => {
    if (m[1]) return el.tagName === m[1].toUpperCase();
    if (m[2]) return el.id === m[2];
    if (m[3]) return el.classList.contains(m[3]);
    return (m[4] in el.attrs) && (m[5] === undefined || el.attrs[m[4]] === m[5]);
  }));
}

class El {
  constructor(page, tag) {
    this.nodeType = 1;
    this.page = page;
    this.tagName = String(tag).toUpperCase();
    this.attrs = {};
    this.children = [];
    this.parent = null;
    this.listeners = {};
    this.dataset = {};
    this.scrollTop = 0;
    this.value = '';
    this.selectionStart = null;
    this.selectionEnd = null;
    this.naturalWidth = 0;
    this.naturalHeight = 0;
    this._html = null;
  }
  get id() { return this.attrs.id || ''; }
  set id(v) { this.attrs.id = String(v); }
  get className() { return this.attrs.class || ''; }
  set className(v) { this.attrs.class = String(v); }
  get classList() {
    const el = this;
    const get = () => (el.attrs.class || '').split(/\s+/).filter(Boolean);
    const set = (list) => { el.attrs.class = list.join(' '); };
    return {
      contains: (c) => get().includes(c),
      add: (...cs) => { const l = get(); cs.forEach((c) => { if (!l.includes(c)) l.push(c); }); set(l); },
      remove: (...cs) => set(get().filter((c) => !cs.includes(c))),
      toggle: (c, force) => {
        const has = get().includes(c);
        const on = force === undefined ? !has : !!force;
        if (on && !has) set(get().concat(c));
        if (!on && has) set(get().filter((x) => x !== c));
        return on;
      },
    };
  }
  get hidden() { return 'hidden' in this.attrs; }
  set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; }
  get disabled() { return 'disabled' in this.attrs; }
  set disabled(v) { if (v) this.attrs.disabled = ''; else delete this.attrs.disabled; }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  removeAttribute(k) { delete this.attrs[k]; }
  hasAttribute(k) { return k in this.attrs; }
  get elements() { return this.children.filter((c) => c.nodeType === 1); }
  get textContent() { return this.children.map((c) => c.textContent).join(''); }
  set textContent(v) {
    this.children = [];
    this._html = null;
    if (String(v) !== '') { const t = new TextNode(String(v)); t.parent = this; this.children.push(t); }
  }
  get innerHTML() { return this._html != null ? this._html : this.children.map((c) => (c.nodeType === 3 ? c.data : '<' + c.tagName.toLowerCase() + '>')).join(''); }
  set innerHTML(v) {
    this._html = String(v);
    this.children = [];
    parseInto(this, this._html, this.page);
  }
  walk(fn) { this.elements.forEach((c) => { fn(c); c.walk(fn); }); }
  querySelectorAll(sel) {
    const compiled = compileSelector(sel, this.page);
    const out = [];
    this.walk((el) => { if (matchesCompiled(el, compiled)) out.push(el); });
    return out;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  closest(sel) {
    const compiled = compileSelector(sel, this.page);
    for (let n = this; n; n = n.parent) if (n.nodeType === 1 && matchesCompiled(n, compiled)) return n;
    return null;
  }
  addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
  appendChild(child) { child.parent = this; this.children.push(child); this._html = null; return child; }
  replaceWith(node) {
    if (!this.parent) return;
    const at = this.parent.children.indexOf(this);
    if (at >= 0) { node.parent = this.parent; this.parent.children[at] = node; }
  }
  focus() { this.page.document.activeElement = this; }
  click() { if (!this.disabled) fire(this, 'click'); }
  contains(node) { for (let n = node; n; n = n.parent) if (n === this) return true; return false; }
  setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; }
  /** Shown to the player: neither it nor any ancestor is hidden. */
  get shown() { for (let n = this; n; n = n.parent) if (n.nodeType === 1 && n.hidden) return false; return true; }
}

function parseInto(parentEl, html, page) {
  const re = /<\/([a-zA-Z0-9]+)\s*>|<([a-zA-Z0-9]+)((?:\s+[^\s=>\/]+(?:="[^"]*")?)*)\s*\/?>|([^<]+)/g;
  let cur = parentEl;
  let last = 0;
  let m;
  while ((m = re.exec(html))) {
    if (m.index !== last) page.errors.push('markup the page cannot read: ' + html.slice(last, m.index + 30));
    last = re.lastIndex;
    if (m[1]) {
      const tag = m[1].toUpperCase();
      if (cur === parentEl || cur.tagName !== tag) page.errors.push('mismatched </' + m[1] + '> inside <' + cur.tagName.toLowerCase() + '>');
      else cur = cur.parent;
    } else if (m[2]) {
      const el = new El(page, m[2]);
      for (const a of (m[3] || '').matchAll(/([^\s=>\/]+)(?:="([^"]*)")?/g)) el.attrs[a[1]] = a[2] === undefined ? '' : decodeEntities(a[2]);
      if ('value' in el.attrs) el.value = el.attrs.value;
      el.parent = cur;
      cur.children.push(el);
      if (!VOID_TAGS.has(el.tagName)) cur = el;
    } else if (m[4]) {
      const t = new TextNode(decodeEntities(m[4]));
      t.parent = cur;
      cur.children.push(t);
    }
  }
  if (last !== html.length) page.errors.push('markup the page cannot read: ' + html.slice(last, last + 60));
  if (cur !== parentEl) page.errors.push('unclosed <' + cur.tagName.toLowerCase() + '>');
}

// ── The page the module runs in ──────────────────────

function cut(re, what) {
  const m = indexHtml.match(re);
  if (!m) throw new Error('index.html: ' + what + ' not found');
  return m[0];
}
const MOUNTS = cut(/<div id="screen-tour"[^\n]*<\/div><\/div>/, 'the Tour screen mount')
  + cut(/<div id="overlay-tour-result"[^\n]*<\/div>/, 'the result overlay mount')
  + cut(/<div id="tour-match-pill"[^\n]*<\/div>/, 'the match pill mount');
const HUB_BUTTON = cut(/<button class="[^"]*" id="btn-hub-tour"[\s\S]*?<\/button>/, 'the menu button');
const AUTH_BUTTON = cut(/<button class="[^"]*" id="btn-auth-tour"[\s\S]*?<\/button>/, 'the guest menu button');
const HANDLED_ACTS = new Set([...moduleSrc.slice(moduleSrc.indexOf('function onClick(')).matchAll(/case '([a-z-]+)':/g)].map((m) => m[1]));

const ALL_CARDS = {};
for (const c of catalog.cards) ALL_CARDS[c.card_no] = c;

let world = null;

function makeWorld(opts) {
  const o = Object.assign({ local: {}, session: {}, search: '', signedIn: false, debug: true, locale: 'en', cards: true }, opts || {});
  const page = { errors: [], document: null };
  const body = new El(page, 'body');
  const docListeners = {};
  const winListeners = {};
  page.document = {
    readyState: 'complete',
    body,
    activeElement: null,
    getElementById(id) { let hit = null; body.walk((el) => { if (!hit && el.id === id) hit = el; }); return hit; },
    querySelector: (sel) => body.querySelector(sel),
    querySelectorAll: (sel) => body.querySelectorAll(sel),
    addEventListener(type, fn) { (docListeners[type] = docListeners[type] || []).push(fn); },
    createElement: (tag) => new El(page, tag),
  };
  if (o.debug) body.classList.add('tcg-debug-on');
  body.innerHTML = '<div id="screen-auth" class="screen active"><p id="auth-status" data-auth-boot="done"></p>' + AUTH_BUTTON + '</div>'
    + '<div id="screen-hub" class="screen" hidden>' + HUB_BUTTON + '</div>'
    + '<div id="screen-game" class="screen" hidden></div>'
    + '<input id="inp-name" value="">'
    + MOUNTS;
  body._html = null;

  const mkStore = (data) => ({
    getItem: (k) => (k in data ? data[k] : null),
    setItem: (k, v) => { data[k] = String(v); },
    removeItem: (k) => { delete data[k]; },
  });
  const timers = [];
  let timerSeq = 0;
  const net = { queue: [], log: [], unexpected: [], inflight: 0 };
  const toasts = [];
  const calls = [];
  const warnings = [];
  const localeListeners = [];
  const state = { locale: o.locale };

  const w = {
    console: { log() {}, info() {}, debug() {}, error: (...a) => warnings.push(a.map(String).join(' ')), warn: (...a) => warnings.push(a.map(String).join(' ')) },
    setTimeout: (fn, ms) => { timers.push({ id: ++timerSeq, fn, ms: Number(ms) || 0, repeat: false }); return timerSeq; },
    clearTimeout: (id) => { const i = timers.findIndex((t) => t.id === id); if (i >= 0) timers.splice(i, 1); },
    setInterval: (fn, ms) => { timers.push({ id: ++timerSeq, fn, ms: Number(ms) || 0, repeat: true }); return timerSeq; },
    clearInterval: (id) => { const i = timers.findIndex((t) => t.id === id); if (i >= 0) timers.splice(i, 1); },
    URL, URLSearchParams, Date, JSON, Math, Promise,
    document: page.document,
    localStorage: mkStore(o.local),
    sessionStorage: mkStore(o.session),
    location: { href: 'http://localhost/index.html' + o.search, search: o.search, origin: 'http://localhost', pathname: '/index.html', hash: '' },
    history: { state: null, replaceState(_s, _t, url) { w.location.search = String(url).includes('?') ? String(url).slice(String(url).indexOf('?')) : ''; w.location.href = 'http://localhost' + url; } },
    navigator: { clipboard: { writeText: async (text) => { calls.push('clipboard:' + text); } } },
    matchMedia: () => ({ matches: true }),
    fetch: async (url) => {
      const m = String(url).match(/tour_([a-z]+)\.json/);
      const file = m ? path.join(root, 'tour_' + m[1] + '.json') : '';
      calls.push('fetch:' + String(url));
      if (o.packDown) return { ok: false, status: 503, json: async () => ({}) };
      if (!m || !fs.existsSync(file)) return { ok: false, status: 404, json: async () => ({}) };
      return { ok: true, status: 200, json: async () => JSON.parse(fs.readFileSync(file, 'utf8')) };
    },
    addEventListener(type, fn) { (winListeners[type] = winListeners[type] || []).push(fn); },
    A: { profile: o.signedIn ? { coins: 5 } : null, user: o.signedIn ? { username: 'Aki' } : null },
    G: { allCards: o.cards ? ALL_CARDS : {}, starterDecks: o.cards ? catalog.starter_decks : {} },
    LLTCG_I18N: {
      getLocale: () => state.locale,
      t: (k) => k,
      cardLocaleName: (c) => c.name_en || c.name || '',
      deckLocaleName: (d) => d.name_en || d.name || '',
      onLocaleChange: (fn) => { localeListeners.push(fn); },
      applyI18n() {},
    },
    showScr(n) {
      body.querySelectorAll('.screen').forEach((s) => { s.classList.remove('active'); s.hidden = true; });
      const target = page.document.getElementById('screen-' + n);
      if (target) { target.hidden = false; target.classList.add('active'); }
      calls.push('showScr:' + n);
    },
    toast: (m) => { toasts.push(String(m)); },
    toastSuccess: (m) => { toasts.push(String(m)); },
    openM: (id) => page.document.getElementById(id).classList.add('open'),
    closeM: (id) => page.document.getElementById(id).classList.remove('open'),
    enterHub() { w.showScr('hub'); },
    showGuestAuth() { w.showScr('auth'); },
    loadCards: async () => { w.G.allCards = ALL_CARDS; w.G.starterDecks = catalog.starter_decks; },
    cachedCardImgUrl: (no, width) => './cardimg.php?card_no=' + encodeURIComponent(no) + '&w=' + width,
    showCatalogCard: (c) => calls.push('card:' + c.card_no),
    setCpuDifficulty(diff, { persist = true } = {}) { w.G.cpuDifficulty = diff; if (persist) w.localStorage.setItem('tcg_cpu_difficulty', diff); return diff; },
    endGameSession() { w.G.apiOrigin = null; calls.push('endGameSession'); },
    resetGameGlobalsInPlace() { for (const k of Object.keys(w.G)) if (k !== 'allCards' && k !== 'starterDecks') delete w.G[k]; },
    stopPoll() { calls.push('stopPoll'); },
    startPoll() { calls.push('startPoll'); },
    /** Stand-in for the shell's reconnect: the path a running room must be entered through. */
    reconnectToGame: async (saved) => {
      calls.push('reconnect:' + saved.roomId);
      if (o.reconnectFails) return false;
      Object.assign(w.G, { roomId: saved.roomId, token: saved.token, playerId: saved.playerId, isCPU: !!saved.isCPU,
        cpuToken: saved.cpuToken || null, cpuPlayerId: 'p2', cpuDifficulty: saved.cpuDifficulty, gameState: { room_id: saved.roomId } });
      w.showScr('game');
      calls.push('startPoll');
      return true;
    },
    captureSyncMeta(r) { calls.push('captureSyncMeta:' + String(r && r.sync_enabled)); },
    tcgLockApiOrigin(origin) { w.G.apiOrigin = origin; },
    tcgClearApiOriginLock() { w.G.apiOrigin = null; },
    clearActiveGameSession() { w.localStorage.removeItem('tcg_active_game'); w.sessionStorage.removeItem('tcg_active_game'); },
    saveActiveGameSession() { if (w.G.roomId) w.localStorage.setItem('tcg_active_game', JSON.stringify({ roomId: w.G.roomId, savedAt: Date.now() })); },
    dismissAllGameplayOverlays() {},
    perfCloseSpectacle() {},
    isReplayViewing: () => false,
    /** Stand-in for the shell's own recovery of a wedged finish: it ends in the win screen, which asks the Tour first. */
    forceAbortStuckPostLivePresentation(reason) { calls.push('recover:' + reason); if (w.G.gameState && w.G.gameState.status === 'finished') w.TourMode.onMatchFinished(w.G.gameState, {}); },
    tcgIsSmallPhone: () => false,
    defaultPlayerName: () => 'Player 1',
    syncCoinsFromProfile: (p) => calls.push('coins:' + JSON.stringify(p)),
    accountGet: async () => ({ coins: 265 }),
    /** Stand-in for the shared request helper: same call shape, answers come from the scenario. */
    apiPost: async (action, reqBody, reqOpts) => {
      const sent = clone(reqBody);
      net.log.push({ action, body: sent, opts: reqOpts });
      net.inflight++;
      try {
        await pause(1);
        checkRequest(action, sent, reqOpts);
        const at = net.queue.findIndex((q) => q.action === action);
        if (at < 0) {
          net.unexpected.push(action);
          const e = new Error('no answer prepared'); e.httpStatus = 0; throw e;
        }
        const q = net.queue.splice(at, 1)[0];
        const answer = typeof q.answer === 'function' ? q.answer(sent) : q.answer;
        if (answer && answer.httpError != null) { const e = new Error('http'); e.httpStatus = answer.httpError; throw e; }
        // What the real helper does with a Tour answer: an answer that names a room pins the match server.
        if (answer && (answer.room_id || answer.ok || answer.token || answer.player_token)) w.tcgLockApiOrigin('hostinger');
        return clone(answer);
      } finally {
        net.inflight--;
      }
    },
  };
  w.window = w;
  w.globalThis = w;
  vm.createContext(w);
  const made = { opts: o, w, page, body, net, toasts, calls, warnings, timers, state, localeListeners, winListeners, docListeners, storage: { local: o.local, session: o.session } };
  world = made;
  vm.runInContext(moduleSrc, w, { filename: 'client/js/tour-mode.js' });
  return made;
}

function checkRequest(action, body, opts) {
  ok(ACTIONS.includes(action), 'request uses a Tour action (' + action + ')');
  ok(!!opts && opts.silent === true, action + ' is sent as a silent request (the module shows its own messages)');
  ok(!('token' in body), action + ' never sends a body key named "token"');
  const allowed = BODY_KEYS[action] || [];
  Object.keys(body).forEach((k) => {
    ok(allowed.includes(k), action + ' body key "' + k + '" is one the action takes');
    ok(SERVER_BODY_KEYS.has(k), action + ' body key "' + k + '" is read by the server');
  });
  if (action !== 'tour_new') {
    ok(/^[0-9A-F]{12}$/.test(String(body.run_id || '')), action + ' sends the run id');
    ok(typeof body.run_token === 'string' && body.run_token.length >= 16, action + ' sends the run secret as run_token');
  } else {
    ok(!('run_id' in body) && !('run_token' in body), 'tour_new sends no run id or secret');
  }
}

// ── Driving the page ─────────────────────────────────

const TM = () => world.w.TourMode;
const view = () => TM()._debug.view;
const $id = (id) => world.page.document.getElementById(id);
const rootEl = () => $id('tour-root');
const textOf = (el) => (el ? el.textContent.replace(/\s+/g, ' ').trim() : '');
const has = (el, str) => textOf(el).includes(str);
const lastToast = () => world.toasts[world.toasts.length - 1];
const storedPointer = () => { const raw = world.storage.local.lltcg_tour_v1; return raw ? JSON.parse(raw) : null; };

function prepare(action, answer) { world.net.queue.push({ action, answer }); }

/** Let requests finish and short timers (a class added a moment later) run. Long timers wait for advance(). */
async function idle() {
  for (let round = 0; round < 6; round++) {
    await pause(3);
    while (world.net.inflight > 0) await pause(3);
    const due = world.timers.filter((t) => !t.repeat && t.ms <= 50);
    due.forEach((t) => { const i = world.timers.indexOf(t); if (i >= 0) world.timers.splice(i, 1); });
    due.forEach((t) => t.fn());
  }
}

/** Let `ms` of page time pass: every timeout up to that long fires, every interval up to that long ticks once. */
async function advance(ms) {
  const due = world.timers.filter((t) => t.ms <= ms);
  due.filter((t) => !t.repeat).forEach((t) => { const i = world.timers.indexOf(t); if (i >= 0) world.timers.splice(i, 1); });
  due.forEach((t) => t.fn());
  await idle();
}

function fire(el, type, init) {
  const ev = Object.assign({ type, target: el, preventDefault() {} }, init || {});
  for (let n = el; n; n = n.parent) (n.listeners[type] || []).forEach((fn) => fn(ev));
  (world.docListeners[type] || []).forEach((fn) => fn(ev));
}

function findAct(act, attrs, within) {
  const scopes = within ? [within] : [rootEl(), $id('overlay-tour-result'), $id('tour-sheet'), $id('overlay-tour-confirm')].filter(Boolean);
  for (const scope of scopes) {
    if (!scope.shown) continue;
    const hit = scope.querySelectorAll('[data-tour-act="' + act + '"]').find((el) => Object.keys(attrs || {}).every((k) => el.getAttribute(k) === String(attrs[k])));
    if (hit) return hit;
  }
  return null;
}

/** Click a control the module rendered. A missing or disabled control is a failure. */
function click(act, attrs) {
  const el = findAct(act, attrs);
  if (!ok(!!el, 'a "' + act + '" control is on screen')) return false;
  if (!ok(!el.disabled, 'the "' + act + '" control is enabled')) return false;
  fire(el, 'click');
  return true;
}

/** A second tap: goes through only when the control is still enabled, as in a browser. */
function tapAgain(act, attrs) {
  const el = findAct(act, attrs);
  if (el && !el.disabled) fire(el, 'click');
}

function typeCode(value) {
  const input = $id('tour-seed-input');
  if (!ok(!!input, 'the code field is on screen')) return;
  input.value = value;
  fire(input, 'input');
}

/** Checks on everything the module has on screen right now. */
function audit(where) {
  const page = world.page;
  ok(page.errors.length === 0, where + ': markup is well-formed' + (page.errors.length ? ' — ' + page.errors.slice(0, 3).join(' | ') : ''));
  page.errors.length = 0;
  const boxes = ['tour-root', 'overlay-tour-result', 'tour-sheet', 'overlay-tour-confirm', 'tour-match-pill'].map($id).filter((b) => b && b.shown);
  const quiet = ['tour-seed-status', 'tour-heart', 'tour-spinner', 'tour-face'];
  for (const box of boxes) {
    const raw = box.innerHTML;
    const leak = raw.match(/.{0,50}(undefined|NaN|\[object |>null<|="null").{0,30}/);
    ok(!leak, where + ' #' + box.id + ': no leaked value' + (leak ? ' — ' + leak[0] : ''));
    box.walk((el) => {
      if (el.tagName === 'IMG' || el.tagName === 'INPUT') return;
      const act = el.getAttribute('data-tour-act');
      if (act != null) ok(HANDLED_ACTS.has(act), where + ': control "' + act + '" is handled by the module');
      ['aria-label', 'placeholder', 'alt'].forEach((a) => {
        if (a === 'alt') return;
        if (a in el.attrs) ok(el.attrs[a].trim() !== '' && !/: $/.test(el.attrs[a]), where + ': <' + el.tagName.toLowerCase() + ' class="' + el.className + '"> has an empty ' + a);
      });
      if (el.elements.length === 0 && el.textContent.trim() === '') {
        const decorative = el.getAttribute('aria-hidden') === 'true' || quiet.some((c) => el.classList.contains(c));
        ok(decorative, where + ': <' + el.tagName.toLowerCase() + ' class="' + el.className + '"> is empty (a text key that is missing?)');
      }
    });
  }
  const stray = world.warnings.filter((m) => /\[tour\]/.test(m));
  ok(stray.length === 0, where + ': the module logged no warning' + (stray.length ? ' — ' + stray[0] : ''));
  world.warnings.length = 0;
}

function endScenario() {
  ok(world.net.queue.length === 0, 'every prepared answer was asked for (left: ' + world.net.queue.map((q) => q.action).join(', ') + ')');
  ok(world.net.unexpected.length === 0, 'no request without a prepared answer (' + world.net.unexpected.join(', ') + ')');
  ok(world.page.errors.length === 0, 'no page error left over' + (world.page.errors.length ? ' — ' + world.page.errors[0] : ''));
  const onG = Object.keys(world.w.G).filter((k) => /tour|run_/i.test(k));
  ok(onG.length === 0, 'nothing about the run is kept on G (' + onG.join(', ') + ')');
}

async function scenario(name, fn) {
  scenarioName = name;
  const before = fails;
  try {
    await fn();
    if (world) endScenario();
  } catch (e) {
    fails++;
    console.log('FAIL [' + name + '] threw: ' + (e && e.stack ? e.stack.split('\n').slice(0, 4).join('\n  ') : e));
  }
  console.log((fails === before ? 'ok   ' : 'FAIL ') + name);
  world = null;
}

const SECRET = '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a';
function pointerFor(fx, extra) {
  return JSON.stringify(Object.assign({
    run_id: fx.run.run_id, run_token: SECRET, seed: fx.run.seed, room_id: null,
    prev_cpu_diff: null, room_cpu_diff: null, void_seen: null, saved_at: Date.now(),
  }, extra || {}));
}

/** Page load with a saved run: the module asks once on load, then again when the Tour screen is opened. */
async function openWithRun(fx, opts) {
  const o = Object.assign({ local: {} }, opts || {});
  o.local.lltcg_tour_v1 = pointerFor(fx, o.pointer);
  makeWorld(o);
  prepare('tour_state', fx);
  await idle();
  prepare('tour_state', fx);
  await TM().open();
  await idle();
}

const currentStop = (run) => run.stops.find((s) => s.state === 'current');
const cardName = (no) => { const c = ALL_CARDS[no]; return (c && (c.name_en || c.name)) || no; };
const deckLabel = (key) => catalog.starter_decks[key].name_en;
const finished = (fx) => clone(fx);

// ── Fixture sanity (the room side of the contract) ───

async function fixtureChecks() {
  await scenario('fixtures: shapes the client relies on', async () => {
    const RUN_KEYS = ['run_id', 'status', 'seed', 'seed_display', 'gen', 'signed_in', 'mine', 'starter', 'group', 'deck_label', 'stamina', 'stamina_max',
      'stop', 'attempt', 'stage', 'total', 'stops', 'deck', 'swaps', 'draft', 'room', 'last_result', 'coins', 'created_at', 'updated_at'];
    for (const [name, fx] of Object.entries(FX)) {
      if (name.startsWith('room_state') || name.startsWith('tour_apply_result')) continue;
      const walk = (node, at) => {
        if (!node || typeof node !== 'object') return;
        Object.keys(node).forEach((k) => {
          ok(k !== 'ok' && k !== 'token' && k !== 'error', name + ': no key "' + k + '" at ' + at);
          if (k === 'player_token' || k === 'cpu_token') ok(at === '' && name.startsWith('tour_match_start'), name + ': "' + k + '" only at the top of tour_match_start');
          walk(node[k], at + '/' + k);
        });
      };
      walk(fx, '');
      if (name.startsWith('fail_')) {
        eq(fx.success, false, name + ': success is false');
        ok(SERVER_FAIL_CODES.includes(fx.code), name + ': a documented failure code');
        eq(fx.code, name.slice(5), name + ': the code the file is named after');
      } else {
        eq(fx.success, true, name + ': success is true');
      }
      if (fx.run) {
        eq(Object.keys(fx.run).join(','), RUN_KEYS.join(','), name + ': run view keys');
        const r = fx.run;
        ok(['active', 'cleared', 'failed', 'abandoned'].includes(r.status), name + ': status');
        ok(['ready', 'match', 'draft', 'done'].includes(r.stage), name + ': stage');
        ok(['none', 'guest', 'pending', 'paid'].includes(r.coins.state), name + ': coins.state');
        eq(r.stops.length, r.total, name + ': one row per stop');
        eq(r.deck.main.length, 60, name + ': 60 main-deck cards');
        ok(r.deck.main.every((no) => !!ALL_CARDS[no]), name + ': every deck card is in the catalog');
        eq(r.room !== null, r.status === 'active' && r.stage === 'match', name + ': room is present exactly while a match is open');
        eq(r.draft !== null, r.status === 'active' && r.stage === 'draft', name + ': draft is present exactly while a pick is due');
        eq((r.status !== 'active') === (r.stage === 'done'), true, name + ': a run that is over is in stage done');
        r.stops.forEach((st) => {
          ok(['won', 'lost', 'current', 'locked'].includes(st.state), name + ': stop state');
          ok(typeof enPack.venue[st.venue] === 'string', name + ': venue "' + st.venue + '" has a name in the text pack');
          ok(typeof enPack.stakes[st.kind] === 'string', name + ': kind "' + st.kind + '" has a stakes line in the text pack');
          if (st.state === 'current') {
            ok(typeof enPack.difficulty[st.cpu_difficulty] === 'string', name + ': difficulty "' + st.cpu_difficulty + '" has a name in the text pack');
            if (st.kind === 'encore') ok(!!ALL_CARDS[st.encore.live] && !st.opp, name + ': a current Encore names its Live and no opponent');
            else ok(!!catalog.starter_decks[st.opp.starter] && st.opp.aces.every((no) => !!ALL_CARDS[no]), name + ': opponent starter and aces are known');
            if (st.kind === 'boss') ok(!!ALL_CARDS[st.boss.stage_card] && typeof st.attempts_lost === 'number', name + ': boss row');
          }
        });
        eq(r.stops.filter((st) => st.state === 'current').length, r.status === 'active' && r.stage !== 'draft' ? 1 : 0, name + ': one current stop while a stop is to be played');
        if (r.draft) {
          eq(r.draft.offer.length, 3, name + ': three offers');
          r.draft.offer.forEach((no, i) => {
            ok(!!ALL_CARDS[no], name + ': offer ' + i + ' is in the catalog');
            ok(r.draft.legal[i].every((x) => Number.isInteger(x) && x >= 0 && x < 60), name + ': legal[' + i + '] are deck positions');
            ok(r.draft.suggest[i] == null || r.draft.legal[i].includes(r.draft.suggest[i]), name + ': suggest[' + i + '] is legal');
          });
        }
      }
    }
    for (const name of Object.keys(FX).filter((n) => n.startsWith('room_state'))) {
      const s = FX[name];
      eq(Object.keys(s.tour).join(','), 'run_id,stop,attempt,kind,venue,total,passive_cpu,goal_live', name + ': s.tour fields');
      ok(/^[0-9A-F]{12}$/.test(s.tour.run_id) && s.tour.total === 5, name + ': s.tour.run_id and total');
      ok(typeof enPack.venue[s.tour.venue] === 'string', name + ': s.tour.venue has a name');
      eq(s.tour.kind === 'encore' ? !!ALL_CARDS[s.tour.goal_live] : s.tour.goal_live === null, true, name + ': goal_live is a card only in an Encore');
      ok(!s._fixture.top_keys.includes('rng'), name + ': no "rng" among the keys the player is sent');
      eq(s._fixture.rng_paths.join(','), '', name + ': no "rng" anywhere in what the player is sent');
      ok(s.room_id && s.my_id === 'p1' && s.cpu_solo === true, name + ': room id, seat and CPU flag');
      ok(/^cpu:/.test(s.players.p2.deck_choice) && /^CPU \(/.test(s.players.p2.name), name + ': the second seat reads as a CPU');
      if (s.status === 'finished') ok(['p1', 'p2'].includes(s.winner) && !!s.end_reason, name + ': a finished room names its winner');
    }
    eq(FX.room_state_sprint.players.p1.success_lives + ':' + FX.room_state_sprint.players.p2.success_lives, '2:2', 'Sprint starts at 2 Success Lives each');
    eq(FX.room_state_boss.players.p1.success_lives + ':' + FX.room_state_boss.players.p2.success_lives, '0:1', 'the last stop starts at 0 against 1');
    eq(FX.room_state_encore_lost.end_reason, 'turn_limit', 'a missed Encore ends at the turn limit');
    const start = FX.tour_match_start;
    eq(Object.keys(start).join(','), 'success,room_id,player_token,cpu_token,player_id,cpu_difficulty,run,sync_enabled', 'tour_match_start keys');
    eq(start.room_id, start.run.room.room_id, 'tour_match_start names the run\'s open room');
    eq(Object.keys(FX.tour_new).join(','), 'success,run_token,run', 'tour_new keys');
  });
}

// ── Scenarios ────────────────────────────────────────

async function run() {
  await fixtureChecks();

  await scenario('open with no run: Home, Setup, Begin (guest, new code)', async () => {
    const fx = FX.tour_new_guest;
    makeWorld({ local: { tcg_cpu_difficulty: 'hard' } });
    await idle();
    eq(world.net.log.length, 0, 'nothing is asked of the server on page load without a saved run');
    eq(TM().onMatchFinished(finished(FX.room_state_sprint_finished), {}), false, 'without a saved run a finished Tour room is left to the normal win screen');
    await TM().open();
    await idle();
    eq(view(), 'home', 'Home is shown');
    ok($id('screen-tour').classList.contains('active'), 'the Tour screen is the active screen');
    ok(has(rootEl(), T('home.start')) && has(rootEl(), T('home.guestNote')) && has(rootEl(), T('home.how3')), 'Home text for a guest');
    audit('home');
    click('to-setup');
    eq(view(), 'setup', 'Setup is shown');
    eq(rootEl().querySelectorAll('.tour-starter').length, 7, 'seven starter tiles');
    ok(rootEl().querySelectorAll('.tour-starter').every((b) => textOf(b) !== ''), 'every tile is named');
    audit('setup');
    click('begin');
    await idle();
    ok(lastToast() === T('error.deck') && world.net.log.length === 0, 'Begin without a deck asks for one and sends nothing');
    click('starter', { 'data-tour-key': fx.run.starter });
    eq(rootEl().querySelector('.tour-starter.is-on')?.getAttribute('data-tour-key'), fx.run.starter, 'the tapped tile is selected');
    prepare('tour_new', fx);
    click('begin');
    tapAgain('begin');
    await idle();
    eq(world.net.log.filter((l) => l.action === 'tour_new').length, 1, 'a double tap on Begin starts one Tour');
    const sent = world.net.log[0].body;
    ok(sent.deck === fx.run.starter && !('seed' in sent) && typeof sent.name === 'string' && sent.name !== '', 'tour_new body: deck and name, no code');
    eq(view(), 'route', 'Route after Begin');
    const ptr = storedPointer();
    ok(ptr && ptr.run_id === fx.run.run_id && ptr.run_token === fx.run_token && ptr.seed === fx.run.seed && ptr.room_id === null, 'the run is remembered on this device');
    ok(has(rootEl(), fx.run.seed_display), 'the code is shown');
    eq(rootEl().querySelectorAll('.tour-stop').length, 5, 'five stops');
    const cur = currentStop(fx.run);
    ok(has(rootEl(), T('stakes.sprint')) && has(rootEl(), T('reward.win')) && has(rootEl(), T('reward.lose')), 'stakes and rewards of the current stop');
    ok(has(rootEl(), deckLabel(cur.opp.starter)) && has(rootEl(), T('difficulty.' + cur.cpu_difficulty)), 'opponent deck and difficulty');
    cur.opp.aces.forEach((no) => ok(!!rootEl().querySelector('[data-tour-card="' + no + '"]'), 'card to watch ' + no + ' is shown'));
    ['street', 'livehouse', 'encore', 'arena', 'dome'].forEach((v) => ok(has(rootEl(), T('venue.' + v)), 'venue ' + v + ' is named'));
    eq(textOf($id('tour-start')), T('route.start'), 'main button reads Start');
    ok(!findAct('forfeit') && !!rootEl().querySelector('[data-tour-act="abandon"]'), 'no "give up" entry before a match is open');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, 3, 'three Stamina');
    // A guest earns no Coins, so the Route shows no running total for them.
    ok(!rootEl().querySelector('.tour-coins'), 'no Coins total for a guest');
    eq(textOf($id('btn-hub-tour').querySelector('.llc-menu-item-title')), T('home.continue'), 'menu tile reads Continue Tour');
    eq(textOf($id('btn-auth-tour').querySelector('.llc-menu-item-sub')), T('home.continueSub', { n: 1, total: 5 }), 'menu tile names the stop');
    audit('route');
    click('deck');
    const sheet = $id('tour-sheet');
    ok(sheet && sheet.shown && has(sheet, T('deck.members', { n: 48 })) && has(sheet, T('deck.lives', { n: 12 })), 'deck sheet lists 48 Members and 12 Lives');
    audit('deck sheet');
    click('sheet-close');
    ok(!$id('tour-sheet').shown, 'deck sheet closes');
    click('copy');
    await idle();
    ok(world.calls.includes('clipboard:' + fx.run.seed_display) && lastToast() === T('route.copied'), 'the code is copied in its display form');
    click('card', { 'data-tour-card': cur.opp.aces[0] });
    ok(world.calls.includes('card:' + cur.opp.aces[0]), 'a card face opens the card view');
    click('leave');
    ok($id('screen-auth').classList.contains('active'), 'Back to menu returns a guest to the first screen');
    ok(storedPointer() !== null, 'leaving the Route keeps the run');
  });

  await scenario('tour_new failures', async () => {
    const good = FX.tour_new.run.seed_display;
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    ok(!has(rootEl(), T('home.guestNote')), 'no guest note for a signed-in player');
    click('to-setup');
    typeCode('1c15-nm7');
    ok(has($id('tour-seed-status'), T('setup.seedBad')) && $id('tour-begin').disabled, 'an incomplete code is refused on the page');
    typeCode('2C15-NM77');
    ok(has($id('tour-seed-status'), T('setup.seedVersion')), 'a code of another generation gets its own line');
    typeCode(good.toLowerCase());
    ok(has($id('tour-seed-status'), T('setup.seedOk', { deck: deckLabel('liella') })), 'a good code names its deck');
    eq(rootEl().querySelector('.tour-starter.is-on')?.getAttribute('data-tour-key'), 'liella', 'the code selects its deck');
    eq(rootEl().querySelectorAll('.tour-starter').filter((b) => b.disabled).length, 6, 'the other decks are locked');
    audit('setup with a code');
    for (const [fxName, line] of [['fail_seed_checksum', 'setup.seedBad'], ['fail_seed_invalid', 'setup.seedBad'], ['fail_seed_version', 'setup.seedVersion']]) {
      prepare('tour_new', FX[fxName]);
      click('begin');
      await idle();
      eq(view(), 'setup', fxName + ': Setup stays');
      ok(has($id('tour-seed-status'), T(line)) && $id('tour-seed-status').classList.contains('is-bad'), fxName + ': the line under the field says why');
      eq(storedPointer(), null, fxName + ': no run is remembered');
      typeCode(good);
    }
    eq(world.net.log[0].body.seed, FX.tour_new.run.seed, 'the code is sent in its canonical form');
    prepare('tour_new', FX.fail_deck_required);
    click('begin');
    await idle();
    ok(view() === 'setup' && lastToast() === T('error.deck'), 'deck_required: asks for a deck');
    prepare('tour_new', { httpError: 429 });
    click('begin');
    await idle();
    ok(view() === 'setup' && lastToast() === T('error.busy'), 'HTTP 429: too many requests');
    prepare('tour_new', { httpError: 503 });
    click('begin');
    await idle();
    ok(view() === 'setup' && lastToast() === T('error.network'), 'a request that fails: connection message');
    prepare('tour_new', FX.fail_tour_unavailable);
    click('begin');
    await idle();
    ok(view() === 'setup' && lastToast() === T('error.tourUnavailable') && storedPointer() === null, 'tour_unavailable: says so, nothing is remembered');
    ok(!$id('tour-begin').disabled, 'Begin is usable again after a failure');
    audit('setup after failures');
  });

  await scenario('tour_state: ready', async () => {
    const fx = FX.tour_state_ready;
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'route', 'Route');
    eq(textOf($id('tour-start')), T('route.start'), 'main button reads Start');
    ok(has(rootEl(), T('route.stateCurrent')) && has(rootEl(), T('route.stateLocked')), 'stop states');
    ok(!findAct('forfeit'), 'no "give up" entry');
    eq(world.toasts.length, 0, 'no message');
    audit('route ready');
    click('leave');
    ok($id('screen-hub').classList.contains('active'), 'Back to menu returns a signed-in player to the menu');
  });

  await scenario('tour_state: match open', async () => {
    const fx = FX.tour_state_match;
    await openWithRun(fx);
    eq(view(), 'route', 'Route');
    eq(textOf($id('tour-start')), T('route.resume'), 'main button reads Resume match');
    ok(has(rootEl(), T('route.stateLive')), 'the stop reads Match in progress');
    click('menu');
    ok(!$id('tour-menu').hidden && !!findAct('forfeit') && !!findAct('abandon'), 'the menu offers Give up this stop and End Tour');
    audit('route with a match open');
  });

  await scenario('tour_state: draft (choose, change, nothing sent)', async () => {
    const fx = FX.tour_state_draft;
    const d = fx.run.draft;
    await openWithRun(fx);
    eq(view(), 'draft', 'Draft');
    eq(rootEl().querySelectorAll('.tour-offer').length, 3, 'three offers');
    d.offer.forEach((no) => ok(has(rootEl(), cardName(no)), 'offer ' + no + ' is named'));
    ok(findAct('draft-confirm').disabled && has(rootEl(), T('draft.hint')), 'nothing chosen yet');
    audit('draft');
    click('offer', { 'data-tour-i': 1 });
    const out1 = fx.run.deck.main[d.suggest[1]];
    ok(has(rootEl().querySelector('.tour-swap'), T('draft.swapOut')) && has(rootEl().querySelector('.tour-swap'), cardName(out1)), 'the suggested card to replace is shown');
    ok(!findAct('draft-confirm').disabled, 'Add to deck is enabled');
    audit('draft with a choice');
    click('change');
    const sheet = $id('tour-sheet');
    ok(sheet.shown && has(sheet, T('draft.pickOut')) && has(sheet, T('draft.suggested')), 'the sheet of cards that may be replaced');
    const tiles = sheet.querySelectorAll('[data-tour-act="out"]');
    ok(tiles.length > 1 && tiles.every((b) => d.legal[1].includes(Number(b.getAttribute('data-tour-i')))), 'only legal cards are offered');
    eq(Number(tiles[0].getAttribute('data-tour-i')), d.suggest[1], 'the suggestion comes first');
    audit('draft change sheet');
    const other = tiles[1];
    fire(other, 'click');
    ok(!$id('tour-sheet').shown && has(rootEl().querySelector('.tour-swap'), cardName(fx.run.deck.main[Number(other.getAttribute('data-tour-i'))])), 'another card to replace can be chosen');
    eq(world.net.log.filter((l) => l.action === 'tour_draft_pick').length, 0, 'choosing sends nothing');
  });

  await scenario('tour_state: last stop again after a loss', async () => {
    const fx = FX.tour_state_boss_retry;
    const cur = currentStop(fx.run);
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'route', 'Route');
    eq(textOf($id('tour-start')), T('route.retryBoss'), 'main button reads Try again');
    ok(has(rootEl(), T('stakes.boss')) && has(rootEl(), T('stakes.bossRetry')) && has(rootEl(), T('reward.winBoss')), 'stakes of the last stop');
    ok(has(rootEl(), T('route.attempt', { n: cur.attempts_lost + 1 })), 'the attempt is numbered');
    ok(has(rootEl(), T('route.bossStage')) && !!rootEl().querySelector('[data-tour-card="' + cur.boss.stage_card + '"]'), 'the Member already on Stage is shown');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, fx.run.stamina, 'Stamina left');
    eq(rootEl().querySelectorAll('.tour-stop.is-won').length, 4, 'four stops cleared');
    ok(has(rootEl(), T('route.coins', { n: fx.run.coins.earned })), 'Coins earned so far');
    audit('route boss retry');
  });

  await scenario('tour_state: cleared (signed in, Coins paid)', async () => {
    const fx = FX.tour_state_cleared;
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.clearedTitle')) && has(rootEl(), T('summary.stopsWon', { n: 5, total: 5 })), 'title and stops cleared');
    ok(has(rootEl(), T('summary.coinsPaid', { n: fx.run.coins.granted })), 'Coins paid');
    fx.run.swaps.forEach((sw) => ok(has(rootEl(), T('summary.swapLine', { in: cardName(sw.in), out: cardName(sw.out) })), 'deck change is listed'));
    ok(fx.run.swaps.length > 0, 'the fixture has a deck change');
    ok(world.calls.some((c) => c.startsWith('coins:')), 'the Coin balance on the page is refreshed');
    ok(!!findAct('again') && !!findAct('new-tour') && !!findAct('summary-menu'), 'three ways on');
    eq(textOf($id('btn-hub-tour').querySelector('.llc-menu-item-title')), 'Live Tour', 'menu tile is back to its own text');
    audit('summary cleared');
    click('summary-menu');
    eq(storedPointer(), null, 'leaving a finished run forgets it');
    ok($id('screen-hub').classList.contains('active'), 'back on the menu');
  });

  await scenario('tour_state: cleared (guest)', async () => {
    await openWithRun(FX.tour_state_cleared_guest);
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.clearedTitle')) && has(rootEl(), T('summary.coinsGuest')) && has(rootEl(), T('summary.noChanges')), 'guest summary');
    ok(!world.calls.some((c) => c.startsWith('coins:')), 'no Coin refresh for a guest');
    audit('summary cleared guest');
    click('new-tour');
    eq(view(), 'setup', 'New Tour opens Setup');
    eq(storedPointer(), null, 'the finished run is forgotten');
  });

  await scenario('tour_state: failed', async () => {
    const fx = FX.tour_state_failed;
    await openWithRun(fx);
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.failedTitle')) && has(rootEl(), T('summary.stopsWon', { n: 0, total: 5 })), 'title and stops cleared');
    eq(rootEl().querySelectorAll('.tour-stop.is-lost').length, 3, 'three lost stops');
    audit('summary failed');
    // Play this Tour again: the same code, a new run.
    prepare('tour_new', FX.tour_new);
    click('again');
    await idle();
    eq(world.net.log[world.net.log.length - 1].body.seed, fx.run.seed, 'the same code is sent');
    ok(view() === 'route' && storedPointer().run_id === FX.tour_new.run.run_id, 'the new run replaces the old one');
  });

  await scenario('tour_state: room lost, the stop starts over', async () => {
    const fx = FX.tour_state_voided;
    await openWithRun(fx);
    eq(view(), 'route', 'Route');
    eq(world.toasts.filter((m) => m === T('route.restarted')).length, 1, 'said once that the stop starts over');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, 3, 'no Stamina lost');
    eq(textOf($id('tour-start')), T('route.start'), 'main button reads Start');
    audit('route voided');
  });

  await scenario('tour_state: ended early', async () => {
    await openWithRun(FX.tour_abandon);
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.abandonedTitle')), 'title');
    ok(!world.toasts.includes(T('route.restarted')), 'a finished run says nothing about a lost room');
    audit('summary ended early');
  });

  await scenario('Coins on the way, then paid; daily limit (answers changed by hand)', async () => {
    const pending = clone(FX.tour_state_cleared);
    Object.assign(pending.run.coins, { state: 'pending', granted: 0, balance: null });
    await openWithRun(pending, { signedIn: true });
    ok(view() === 'summary' && has(rootEl(), T('summary.coinsPending')), 'Coins on the way');
    ok(!world.calls.some((c) => c.startsWith('coins:')), 'no balance refresh yet');
    audit('summary pending');
    prepare('tour_state', FX.tour_state_cleared);
    await advance(3000);
    ok(has(rootEl(), T('summary.coinsPaid', { n: 260 })) && world.calls.some((c) => c.startsWith('coins:')), 'asked again after a moment: paid');
    const capped = clone(FX.tour_state_cleared);
    Object.assign(capped.run.coins, { state: 'paid', granted: 0, capped: true });
    await openWithRun(capped, { signedIn: true });
    ok(has(rootEl(), T('summary.coinsCapped')) && !has(rootEl(), T('summary.coinsNone')), 'the daily limit line');
    audit('summary capped');
    const still = clone(pending);
    await openWithRun(still, { signedIn: true });
    click('summary-menu');
    ok(storedPointer() !== null, 'a run whose Coins are still on the way is kept when leaving for the menu');
  });

  await scenario('run_not_found', async () => {
    const fx = FX.tour_state_ready;
    makeWorld({ local: { lltcg_tour_v1: pointerFor(fx) } });
    prepare('tour_state', FX.fail_run_not_found);
    await idle();
    eq(storedPointer(), null, 'on page load: the run is forgotten');
    await TM().open();
    await idle();
    eq(view(), 'home', 'Home is shown');
    audit('home after a lost run');

    makeWorld({ local: { lltcg_tour_v1: pointerFor(fx) } });
    prepare('tour_state', { httpError: 503 });
    await idle();
    ok(storedPointer() !== null, 'a failed request does not forget the run');
    prepare('tour_state', { httpError: 503 });
    await TM().open();
    await idle();
    eq(view(), 'error', 'no answer at all: the retry screen');
    ok(has(rootEl(), T('error.network')) && has(rootEl(), T('common.retry')), 'retry screen text');
    audit('retry screen');
    prepare('tour_state', FX.fail_run_not_found);
    click('reload');
    await idle();
    ok(view() === 'home' && storedPointer() === null && lastToast() === T('error.runMissing'), 'Try again, run gone: message, Home, run forgotten');
  });

  await scenario('tour_match_start failures', async () => {
    const cases = [
      ['fail_run_over', 'error.runOver', 'summary'],
      ['fail_stage_mismatch', 'error.stageMismatch', 'draft'],
      ['fail_stop_settled', 'error.stageMismatch', 'summary'],
    ];
    for (const [fxName, msg, wantView] of cases) {
      await openWithRun(FX.tour_state_ready, { signedIn: true });
      prepare('tour_match_start', FX[fxName]);
      click('start-stop');
      await idle();
      eq(lastToast(), T(msg), fxName + ': message');
      eq(view(), wantView, fxName + ': the screen follows the run in the answer');
      ok(!world.w.G.roomId && !world.calls.includes('startPoll'), fxName + ': no match is entered');
      audit(fxName);
      endScenario();
    }
    await openWithRun(FX.tour_state_ready);
    prepare('tour_match_start', FX.fail_run_not_found);
    click('start-stop');
    await idle();
    ok(lastToast() === T('error.runMissing') && view() === 'home' && storedPointer() === null, 'run_not_found: message, Home, run forgotten');
    endScenario();
    for (const [status, msg] of [[429, 'error.busy'], [503, 'error.network'], [0, 'error.network']]) {
      await openWithRun(FX.tour_state_ready);
      prepare('tour_match_start', { httpError: status });
      click('start-stop');
      await idle();
      ok(lastToast() === T(msg) && view() === 'route' && !$id('tour-start').disabled, 'HTTP ' + status + ': message, Route stays usable');
      endScenario();
    }
    // An answer with a code this build does not know still ends on a usable screen.
    await openWithRun(FX.tour_state_ready);
    prepare('tour_match_start', { success: false, code: 'something_new' });
    prepare('tour_state', FX.tour_state_ready);
    click('start-stop');
    await idle();
    ok(lastToast() === T('error.generic') && view() === 'route', 'an unknown code: general message, run reloaded');
  });

  await scenario('tour_draft_pick failures', async () => {
    const cases = [
      ['fail_pick_invalid', 'error.generic', 'draft'],
      ['fail_replace_invalid', 'error.generic', 'draft'],
      ['fail_stage_mismatch', 'error.stageMismatch', 'draft'],
      ['fail_stop_in_progress', 'error.stageMismatch', 'route'],
    ];
    for (const [fxName, msg, wantView] of cases) {
      await openWithRun(FX.tour_state_draft);
      click('offer', { 'data-tour-i': 0 });
      prepare('tour_draft_pick', FX[fxName]);
      click('draft-confirm');
      await idle();
      eq(lastToast(), T(msg), fxName + ': message');
      eq(view(), wantView, fxName + ': screen');
      if (wantView === 'draft') ok(findAct('draft-confirm').disabled && !rootEl().querySelector('.tour-offer.is-on'), fxName + ': the refused choice is cleared');
      else eq(textOf($id('tour-start')), T('route.resume'), fxName + ': the open match can be resumed');
      audit(fxName);
      endScenario();
    }
  });

  await scenario('full first stop: Begin with a code, match, result, draft pick (signed in)', async () => {
    const fx = FX.tour_new;
    makeWorld({ signedIn: true, local: { tcg_cpu_difficulty: 'hard' }, search: '?debug&tour=' + fx.run.seed });
    await advance(700);
    eq(view(), 'setup', 'a shared link opens Setup');
    eq($id('tour-seed-input').value, fx.run.seed_display, 'with the code filled in');
    eq(world.net.log.length, 0, 'and starts nothing');
    prepare('tour_new', fx);
    click('begin');
    await idle();
    eq(world.net.log[0].body.seed, fx.run.seed, 'tour_new carries the code');
    eq(view(), 'route', 'Route');
    ok(!world.w.location.search.includes('tour='), 'the code is taken out of the address');

    prepare('tour_match_start', FX.tour_match_start);
    click('start-stop');
    tapAgain('start-stop');
    await idle();
    eq(world.net.log.filter((l) => l.action === 'tour_match_start').length, 1, 'a double tap on Start opens one room');
    const G = world.w.G;
    const st = FX.tour_match_start;
    ok(G.roomId === st.room_id && G.token === st.player_token && G.playerId === 'p1' && G.isCPU === true && G.cpuToken === st.cpu_token && G.cpuPlayerId === 'p2', 'the board is given the room, both seat secrets and the CPU seat');
    eq(G.cpuDifficulty, st.cpu_difficulty, 'the CPU plays at the stop\'s difficulty');
    eq(G.apiOrigin, 'hostinger', 'the match server stays pinned for the room');
    ok($id('screen-game').classList.contains('active') && world.calls.includes('startPoll') && world.calls.includes('captureSyncMeta:false'), 'the board is shown and polling');
    eq(lastToast(), T('stakes.sprint'), 'the stakes are said once more');
    eq(storedPointer().room_id, st.room_id, 'the room is remembered');
    G.gameState = clone(FX.room_state_sprint);
    await advance(1000);
    const pill = $id('tour-match-pill');
    ok(!pill.hidden && has(pill, T('match.pill', { n: 1, total: 5 })), 'the pill names the stop');
    audit('match pill');

    G.replayMode = true;
    eq(TM().onMatchFinished(finished(FX.room_state_sprint_finished), {}), false, 'a replay is ignored');
    G.replayMode = false;
    G.isSpectator = true;
    eq(TM().onMatchFinished(finished(FX.room_state_sprint_finished), {}), false, 'a spectator is ignored');
    G.isSpectator = false;
    const foreign = finished(FX.room_state_sprint_finished);
    foreign.tour.run_id = 'AAAAAAAAAAAA';
    eq(TM().onMatchFinished(foreign, {}), false, 'a room of another run is ignored');
    const plain = finished(FX.room_state_sprint_finished);
    delete plain.tour;
    eq(TM().onMatchFinished(plain, {}), false, 'an ordinary room is ignored');

    G.gameState = finished(FX.room_state_sprint_finished);
    prepare('tour_state', FX.tour_state_draft);
    eq(TM().onMatchFinished(G.gameState, {}), true, 'the finished stop is taken over');
    const card = $id('overlay-tour-result');
    ok(!card.hidden && has(card, T('result.settling')), 'result card: saving');
    ok($id('screen-game').classList.contains('active'), 'the board stays up under the card');
    audit('result saving');
    eq(TM().onMatchFinished(G.gameState, {}), true, 'a second finish call for the same room changes nothing');
    await idle();
    eq(world.net.log.filter((l) => l.action === 'tour_state').length, 1, 'the result is asked for once');
    ok(has(card, T('result.winTitle')) && has(card, T('result.coins', { n: 30 })) && has(card, T('venue.street')) && has(card, T('route.stop', { n: 1 })), 'result card: stop cleared, Coins, venue');
    eq(textOf(findAct('result-continue')), T('result.toDraft'), 'the button leads to the draft');
    ok(pill.hidden, 'the pill is gone');
    audit('result win');
    click('result-continue');
    ok($id('screen-tour').classList.contains('active') && card.hidden, 'Continue leaves the board for the Tour screen');
    eq(view(), 'draft', 'Draft');
    ok(storedPointer().room_id === null && !G.roomId, 'the room is let go');
    eq(world.storage.local.tcg_cpu_difficulty, 'hard', 'the player\'s own CPU difficulty is put back');

    const d = FX.tour_state_draft.run.draft;
    click('offer', { 'data-tour-i': 0 });
    prepare('tour_draft_pick', FX.tour_draft_pick);
    click('draft-confirm');
    tapAgain('draft-confirm');
    await idle();
    const picks = world.net.log.filter((l) => l.action === 'tour_draft_pick');
    eq(picks.length, 1, 'a double tap on Add to deck sends one pick');
    eq(JSON.stringify([picks[0].body.stop, picks[0].body.pick, picks[0].body.replace_index]), JSON.stringify([d.stop, 0, d.suggest[0]]), 'the pick names the stop, the offer and the deck position');
    const sw = FX.tour_draft_pick.run.swaps[0];
    eq(lastToast(), T('draft.added', { in: cardName(sw.in), out: cardName(sw.out) }), 'the swap is announced by card name');
    eq(view(), 'route', 'Route');
    ok(has(rootEl(), T('route.newCards')) && !!rootEl().querySelector('.tour-new')?.querySelector('[data-tour-card="' + sw.in + '"]') && has(rootEl(), T('deck.newBadge')), 'the new card is shown on the Route');
    ok(has(rootEl(), T('route.coins', { n: 30 })), 'Coins earned so far');
    eq(rootEl().querySelectorAll('.tour-stop.is-won').length, 1, 'one stop cleared');
    audit('route after the draft');
    click('deck');
    ok(has($id('tour-sheet'), T('deck.newBadge')) && $id('tour-sheet').querySelector('.tour-cardbtn').getAttribute('data-tour-card') === sw.in, 'the deck sheet lists the new card first');
    audit('deck sheet after the draft');
  });

  await scenario('draft: keep the deck', async () => {
    await openWithRun(FX.tour_state_draft_second);
    eq(view(), 'draft', 'Draft after the second stop');
    prepare('tour_draft_pick', (body) => {
      eq(JSON.stringify(body.pick) + '/' + JSON.stringify(body.stop) + '/' + ('replace_index' in body), '-1/1/false', 'keeping the deck sends pick -1 for the stop and no position');
      return FX.tour_draft_pick_skip;
    });
    click('draft-skip');
    await idle();
    eq(view(), 'route', 'Route');
    ok(has(rootEl(), T('route.encoreLive')) && has(rootEl(), T('stakes.encore')), 'the Route shows the Encore as the next stop');
    eq(rootEl().querySelectorAll('.tour-stop.is-won').length, 2, 'two stops cleared');
    // The row lists every card added so far; keeping the deck adds none and marks none as just added.
    eq(rootEl().querySelector('.tour-new').querySelectorAll('[data-tour-act="card"]').length, FX.tour_draft_pick_skip.run.swaps.length, 'the new-card row still lists the earlier pick only');
    ok(!rootEl().querySelector('.is-fresh') && world.toasts.length === 0, 'nothing is announced as just added');
    audit('route after keeping the deck');
  });

  await scenario('Encore: route, match pill, cleared', async () => {
    const ready = FX.tour_draft_pick_skip;
    const cur = currentStop(ready.run);
    await openWithRun(ready, { signedIn: true });
    eq(view(), 'route', 'Route');
    ok(has(rootEl(), T('stakes.encore')) && has(rootEl(), T('route.encoreLive')) && !!rootEl().querySelector('[data-tour-card="' + cur.encore.live + '"]'), 'the Encore names its Live');
    ok(!has(rootEl(), T('route.opponent')) && !has(rootEl(), T('route.watchFor')), 'no opponent line for the Encore');
    audit('route encore');
    prepare('tour_match_start', FX.tour_match_start_encore);
    click('start-stop');
    await idle();
    eq(lastToast(), T('stakes.encore'), 'stakes');
    world.w.G.gameState = clone(FX.room_state_encore);
    await advance(1000);
    const pill = $id('tour-match-pill');
    ok(has(pill, T('match.pill', { n: 3, total: 5 })) && has(pill, T('match.encoreGoal', { live: cardName(cur.encore.live) })), 'the pill names the Live to clear');
    audit('encore pill');
    world.w.G.gameState = finished(FX.room_state_encore_cleared);
    prepare('tour_state', FX.tour_state_encore_won);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.encoreWinTitle')) && has(card, T('result.coins', { n: 30 })) && has(card, T('venue.encore')), 'result card: Encore cleared');
    eq(textOf(findAct('result-continue')), T('result.toDraft'), 'the button leads to the draft');
    audit('result encore win');
    click('result-continue');
    eq(view(), 'draft', 'Draft');
  });

  await scenario('Encore missed with the last Stamina: result, then Summary', async () => {
    const fx = FX.tour_state_failed;
    const room = FX.room_state_encore_lost;
    makeWorld({ local: { lltcg_tour_v1: pointerFor(fx, { room_id: room.room_id }), tcg_active_game: JSON.stringify({ roomId: room.room_id, savedAt: Date.now() }) } });
    // A reload on the finished room: the board restores it and hands the finish to the module before any run view is known.
    world.w.showScr('game');
    world.w.G.roomId = room.room_id;
    world.w.G.playerId = 'p1';
    world.w.G.gameState = finished(room);
    // Two requests follow: the module's own on page load, and the one that settles the finished room.
    prepare('tour_state', fx);
    prepare('tour_state', fx);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over after a reload');
    await idle();
    eq(world.net.log.filter((l) => l.action === 'tour_state').length, 2, 'asked on load and once for the result');
    ok($id('screen-game').classList.contains('active'), 'the page-load answer does not pull the board away from under the card');
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.encoreLoseTitle')) && has(card, T('result.staminaLost')) && has(card, T('result.staminaLeft', { n: 0 })), 'result card: the Live was not cleared, Stamina lost');
    eq(card.querySelectorAll('.tour-heart.is-on').length, 0, 'no Stamina left');
    eq(textOf(findAct('result-continue')), T('result.toSummary'), 'the button leads to the Summary');
    audit('result encore lost');
    click('result-continue');
    ok(view() === 'summary' && has(rootEl(), T('summary.failedTitle')), 'Summary: out of Stamina');
    audit('summary after the result');
  });

  await scenario('last stop: lost (try again), then won (Summary)', async () => {
    const before = clone(FX.tour_match_start_boss);
    before.run.room = null;
    before.run.stage = 'ready';
    await openWithRun({ success: true, run: before.run }, { signedIn: true });
    eq(textOf($id('tour-start')), T('route.start'), 'first attempt: Start');
    prepare('tour_match_start', FX.tour_match_start_boss);
    click('start-stop');
    await idle();
    eq(world.w.G.cpuDifficulty, 'hard', 'hard CPU');
    eq(lastToast(), T('stakes.boss'), 'stakes');
    world.w.G.gameState = finished(FX.room_state_boss_lost);
    prepare('tour_state', FX.tour_state_boss_retry);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.loseTitle')) && has(card, T('result.staminaLost')) && has(card, T('result.staminaLeft', { n: 2 })) && has(card, T('stakes.bossRetry')), 'result card: lost, Stamina, try again note');
    ok(!!card.querySelector('.tour-heart.is-losing'), 'the lost Stamina is marked');
    eq(textOf(findAct('result-continue')), T('result.continue'), 'Continue');
    audit('result boss lost');
    click('result-continue');
    ok(view() === 'route' && textOf($id('tour-start')) === T('route.retryBoss'), 'Route offers Try again');

    prepare('tour_match_start', FX.tour_match_start_boss_retry);
    click('start-stop');
    await idle();
    eq(world.w.G.roomId, FX.tour_match_start_boss_retry.room_id, 'a new room for the next attempt');
    world.w.G.gameState = finished(FX.room_state_boss_won);
    prepare('tour_state', FX.tour_state_cleared);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    ok(has(card, T('summary.clearedTitle')) && !has(card, T('result.winTitle')) && has(card, T('result.coins', { n: 120 })), 'result card: the last stop says the Tour is complete, with its Coins');
    eq(textOf(findAct('result-continue')), T('result.toSummary'), 'the button leads to the Summary');
    audit('result boss won');
    click('result-continue');
    ok(view() === 'summary' && has(rootEl(), T('summary.clearedTitle')) && has(rootEl(), T('summary.coinsPaid', { n: 260 })), 'Summary: Tour complete, Coins paid');
    audit('summary after the last stop');
  });

  await scenario('result could not be saved yet, then saved', async () => {
    await openWithRun(FX.tour_state_ready, { signedIn: true });
    prepare('tour_match_start', FX.tour_match_start);
    click('start-stop');
    await idle();
    world.w.G.gameState = finished(FX.room_state_sprint_finished);
    prepare('tour_state', { httpError: 503 });
    TM().onMatchFinished(world.w.G.gameState, {});
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.settleFailed')) && !!findAct('result-retry') && !!findAct('result-leave'), 'no answer: could not be saved yet, with Try again');
    audit('result not saved');
    // The server answers, but its copy of the room is still open.
    prepare('tour_state', FX.tour_state_match);
    click('result-retry');
    await idle();
    ok(has(card, T('result.settleFailed')), 'room still open on the server: still not saved');
    prepare('tour_state', FX.tour_state_draft);
    click('result-retry');
    await idle();
    ok(has(card, T('result.winTitle')), 'Try again: saved');
    audit('result saved after retry');
  });

  await scenario('give up a stop from the Route', async () => {
    const fx = FX.tour_state_match_guest;
    const room = fx.run.room.room_id;
    await openWithRun(fx, { pointer: { room_id: room, prev_cpu_diff: 'normal', room_cpu_diff: 'easy' }, local: { tcg_cpu_difficulty: 'easy', tcg_active_game: JSON.stringify({ roomId: room, savedAt: Date.now() }) } });
    eq(textOf($id('tour-start')), T('route.resume'), 'Resume match');
    click('menu');
    click('forfeit');
    const box = $id('overlay-tour-confirm');
    ok(box.classList.contains('open') && has(box, T('route.forfeitConfirm')), 'asks first');
    audit('give up confirm');
    click('confirm-no');
    ok(!box.classList.contains('open') && world.net.log.filter((l) => l.action === 'tour_forfeit_stop').length === 0, 'Keep playing sends nothing');
    click('menu');
    click('forfeit');
    prepare('tour_forfeit_stop', FX.tour_forfeit_stop);
    click('confirm-yes');
    await idle();
    eq(view(), 'route', 'Route');
    eq(lastToast(), T('result.staminaLost'), 'the lost Stamina is said');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, 2, 'two Stamina left');
    eq(rootEl().querySelectorAll('.tour-stop.is-lost').length, 1, 'the stop is lost');
    eq(textOf($id('tour-start')), T('route.start'), 'the next stop can be started');
    ok(storedPointer().room_id === null && !world.storage.local.tcg_active_game, 'the given-up room is let go');
    eq(world.storage.local.tcg_cpu_difficulty, 'normal', 'the player\'s own CPU difficulty is put back');
    audit('route after giving up');
  });

  await scenario('resume a match after a reload on another screen', async () => {
    const fx = FX.tour_state_match_guest;
    await openWithRun(fx);
    prepare('tour_match_start', FX.tour_match_start_guest);
    click('start-stop');
    await idle();
    eq(world.w.G.roomId, fx.run.room.room_id, 'Resume match enters the same room');
    ok(world.calls.includes('reconnect:' + fx.run.room.room_id), 'a running room is entered through the reconnect path');
    eq(world.w.G.cpuToken, FX.tour_match_start_guest.cpu_token, 'with the CPU seat');
    eq(world.w.G.cpuDifficulty, FX.tour_match_start_guest.cpu_difficulty, 'and the stop\'s CPU level');
    ok($id('screen-game').classList.contains('active'), 'the board is shown');

    // The room could not be read back: the plain start still gets the player in.
    await openWithRun(fx, { reconnectFails: true });
    prepare('tour_match_start', FX.tour_match_start_guest);
    click('start-stop');
    await idle();
    eq(world.w.G.roomId, fx.run.room.room_id, 'reconnect failed: the plain start enters the room');
    ok(world.calls.includes('startPoll'), 'and polls for it');

    // A stop that had no room yet is a new match: no reconnect.
    await openWithRun(FX.tour_state_ready);
    prepare('tour_match_start', FX.tour_match_start);
    click('start-stop');
    await idle();
    ok(!world.calls.some((c) => c.startsWith('reconnect:')), 'a new match does not go through reconnect');
    eq(world.w.G.roomId, FX.tour_match_start.room_id, 'new match entered');
  });

  await scenario('Coins still on the way when the player starts over: asked for again later', async () => {
    const pending = clone(FX.tour_state_cleared);
    Object.assign(pending.run.coins, { state: 'pending', granted: 0, balance: null });
    await openWithRun(pending, { signedIn: true });
    const owedOf = () => JSON.parse(world.storage.local.lltcg_tour_owed_v1 || '[]');
    // The push that goes out on leaving fails (answer: still on the way).
    prepare('tour_state', pending);
    click('new-tour');
    await idle();
    ok(storedPointer() === null && view() === 'setup', 'New Tour leaves the finished run');
    eq(owedOf().length, 1, 'the run with unpaid Coins is kept on the owed list');
    eq(owedOf()[0].run_id, pending.run.run_id, 'by its id');
    const asked = world.net.log.filter((l) => l.action === 'tour_state' && l.body.run_id === pending.run.run_id).length;
    // Opening the Tour again asks once more; this time the Coins arrive.
    prepare('tour_state', FX.tour_state_cleared);
    await TM().open();
    await idle();
    ok(world.net.log.filter((l) => l.action === 'tour_state' && l.body.run_id === pending.run.run_id).length > asked, 'asked again on the next visit');
    eq(owedOf().length, 0, 'paid: nothing is owed any more');
    ok(world.calls.some((c) => c.startsWith('coins:')), 'the Coin counter is refreshed');

    // A run the server no longer knows is taken off the list too.
    const local = { lltcg_tour_owed_v1: JSON.stringify([{ run_id: pending.run.run_id, run_token: 'a'.repeat(32), at: Date.now() }]) };
    makeWorld({ local, signedIn: true });
    await idle();
    prepare('tour_state', FX.fail_run_not_found);
    await TM().open();
    await idle();
    eq(JSON.parse(world.storage.local.lltcg_tour_owed_v1 || '[]').length, 0, 'a run that is gone is dropped from the owed list');
  });

  await scenario('end the Tour from the Route', async () => {
    await openWithRun(FX.tour_state_voided);
    click('menu');
    click('abandon');
    const box = $id('overlay-tour-confirm');
    ok(has(box, T('route.abandonConfirmTitle')) && has(box, T('route.abandonConfirmBody')) && has(box, T('route.abandonYes')) && has(box, T('route.abandonNo')), 'asks first');
    ok(!has(box, T('route.abandonConfirmBodyCoins')), 'a guest is not told about Coins');
    audit('end Tour confirm');
    prepare('tour_abandon', FX.tour_abandon);
    click('confirm-yes');
    await idle();
    ok(view() === 'summary' && has(rootEl(), T('summary.abandonedTitle')) && has(rootEl(), T('summary.coinsGuest')), 'Summary: Tour ended');
    audit('summary after ending');
  });

  await scenario('give up a stop while the match is still closing: nothing is let go', async () => {
    const fx = FX.tour_state_match_guest;
    const room = fx.run.room.room_id;
    await openWithRun(fx, { pointer: { room_id: room, prev_cpu_diff: 'normal', room_cpu_diff: 'easy' }, local: { tcg_cpu_difficulty: 'easy', tcg_active_game: JSON.stringify({ roomId: room, savedAt: Date.now() }) } });
    click('menu');
    click('forfeit');
    const busy = clone(FX.fail_room_busy);
    busy.run = clone(fx.run);
    prepare('tour_forfeit_stop', busy);
    click('confirm-yes');
    await idle();
    eq(lastToast(), T('error.roomBusy'), 'the player is told to wait and try again');
    ok(view() === 'route' && textOf($id('tour-start')) === T('route.resume'), 'the match can still be resumed');
    ok(storedPointer().room_id === room && !!world.storage.local.tcg_active_game, 'the room and its saved session are kept');
    eq(world.storage.local.tcg_cpu_difficulty, 'easy', 'the CPU difficulty of the match stays');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, Number(fx.run.stamina), 'no Stamina is shown as lost');
    audit('route after a give-up that did not land');
  });

  await scenario('another tab starts a new Tour: this tab follows it and never removes it', async () => {
    const other = clone(FX.tour_state_ready);
    other.run.run_id = 'ABCDEF012345';
    // A tab on the Summary of a finished run leaves it after another tab has started a new Tour.
    await openWithRun(FX.tour_state_cleared, { signedIn: true });
    eq(view(), 'summary', 'Summary of the finished run');
    const theirs = pointerFor(other);
    world.storage.local.lltcg_tour_v1 = theirs;
    click('summary-menu');
    await idle();
    eq(world.storage.local.lltcg_tour_v1, theirs, 'leaving the old run does not remove the new Tour');

    // A tab on the Route is told about the change and shows the new Tour.
    await openWithRun(FX.tour_state_ready);
    world.storage.local.lltcg_tour_v1 = theirs;
    prepare('tour_state', other);
    world.winListeners.storage.forEach((fn) => fn({ key: 'lltcg_tour_v1' }));
    await idle();
    eq(TM()._debug.pointer.run_id, other.run.run_id, 'this tab now follows the other tab\'s Tour');
    eq(TM()._debug.run.run_id, other.run.run_id, 'and shows it');
    eq(world.storage.local.lltcg_tour_v1, theirs, 'without rewriting what the other tab stored');
    audit('route after another tab changed the Tour');

    // The other tab ended the Tour: this tab goes back to Home.
    delete world.storage.local.lltcg_tour_v1;
    world.winListeners.storage.forEach((fn) => fn({ key: 'lltcg_tour_v1' }));
    await idle();
    ok(TM()._debug.pointer === null && view() === 'home', 'no Tour stored any more: Home');

    // A change that was not announced: this tab still never overwrites the other tab's Tour.
    await openWithRun(FX.tour_state_ready);
    world.storage.local.lltcg_tour_v1 = theirs;
    prepare('tour_match_start', FX.tour_match_start);
    click('start-stop');
    await idle();
    eq(world.storage.local.lltcg_tour_v1, theirs, 'starting a stop here does not overwrite the other tab\'s Tour');
  });

  await scenario('the result card keeps the finish after the Tour could not be found', async () => {
    const before = clone(FX.tour_match_start);
    before.run.room = null;
    before.run.stage = 'ready';
    await openWithRun({ success: true, run: before.run });
    prepare('tour_match_start', FX.tour_match_start);
    click('start-stop');
    await idle();
    world.w.G.gameState = finished(FX.room_state_sprint_finished);
    prepare('tour_state', FX.fail_run_not_found);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    ok(storedPointer() === null && TM()._debug.pointer === null, 'the run is forgotten');
    ok($id('overlay-tour-result').shown && has($id('overlay-tour-result'), T('error.runMissing')), 'the card says the Tour can no longer be found');
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'a second finish report for that room still belongs to the card (no ordinary win screen under it)');
    audit('result card for a run that is gone');
    const elsewhere = finished(FX.room_state_sprint_finished);
    elsewhere.room_id = 'ZZZZ9999';
    eq(TM().onMatchFinished(elsewhere, {}), false, 'another room is not taken over');
  });

  await scenario('a saved Tour that will not load: after two tries, start a new one', async () => {
    const fx = FX.tour_state_ready;
    makeWorld({ local: { lltcg_tour_v1: pointerFor(fx) } });
    prepare('tour_state', { httpError: 503 });
    await idle();
    prepare('tour_state', { httpError: 503 });
    await TM().open();
    await idle();
    ok(view() === 'error' && !findAct('forget-run'), 'first failure: only Try again');
    prepare('tour_state', { httpError: 503 });
    click('reload');
    await idle();
    ok(view() === 'error' && !!findAct('forget-run'), 'second failure: Start a new Tour is offered');
    eq(textOf(findAct('forget-run')), T('error.startNew'), 'its label');
    audit('retry screen with the way out');
    click('forget-run');
    const box = $id('overlay-tour-confirm');
    ok(box.classList.contains('open') && has(box, T('error.forgetTitle')) && has(box, T('error.forgetBody')) && has(box, T('error.forgetNo')), 'asks first');
    audit('start new confirm');
    click('confirm-no');
    ok(storedPointer() !== null && view() === 'error', 'Keep my Tour changes nothing');
    click('forget-run');
    // The left-behind run is ended on the server when it can be reached (here it cannot yet).
    prepare('tour_abandon', { httpError: 503 });
    click('confirm-yes');
    await idle();
    ok(storedPointer() === null && view() === 'home', 'the saved Tour is let go and Home is shown');
    const owed = JSON.parse(world.storage.local.lltcg_tour_owed_v1 || '[]');
    ok(owed.length === 1 && owed[0].run_id === fx.run.run_id && owed[0].end === true, 'the run is kept on the list to be ended later');
    ok(world.net.log.some((l) => l.action === 'tour_abandon' && l.body.run_id === fx.run.run_id), 'ending it was tried at once');
    prepare('tour_abandon', FX.tour_abandon);
    await TM().open();
    await idle();
    eq(JSON.parse(world.storage.local.lltcg_tour_owed_v1 || '[]').length, 0, 'ended on the next visit: nothing is left to do');
    audit('home after starting over');
  });

  await scenario('a shared link with a code that is too long is not cut down to a valid one', async () => {
    const good = FX.tour_new.run.seed;
    makeWorld({ search: '?tour=' + good + 'X' });
    await TM().open();
    await idle();
    eq(view(), 'setup', 'Setup opens with the code from the link');
    eq($id('tour-seed-input').value, good + 'X', 'the code is shown as it came');
    ok(has($id('tour-seed-status'), T('setup.seedBad')) && $id('tour-begin').disabled, 'it is refused, not shortened');
    makeWorld({ search: '?tour=' + good.toLowerCase() });
    await TM().open();
    await idle();
    eq($id('tour-seed-input').value, FX.tour_new.run.seed_display, 'a proper code is shown the usual way');
    ok(has($id('tour-seed-status'), T('setup.seedOk', { deck: deckLabel(FX.tour_new.run.starter) })), 'and accepted');
  });

  await scenario('a Tour started on another account: no Coin amounts, and it says whose they are', async () => {
    const fx = clone(FX.tour_state_ready);
    fx.run.mine = false;
    fx.run.signed_in = true;
    fx.run.coins.earned = 60;
    await openWithRun(fx, { signedIn: true });
    ok(has(rootEl(), T('route.notYours')) && !has(rootEl(), T('route.coins', { n: 60 })), 'Route: the note, no Coins line');
    click('menu');
    click('abandon');
    const box = $id('overlay-tour-confirm');
    ok(has(box, T('route.abandonConfirmBody')) && !has(box, T('route.abandonConfirmBodyCoins')), 'End Tour does not promise Coins');
    click('confirm-no');
    audit('route of a Tour from another account');
    const done = clone(FX.tour_state_cleared);
    done.run.mine = false;
    await openWithRun(done, { signedIn: true });
    ok(view() === 'summary' && has(rootEl(), T('route.notYours')), 'Summary: the note');
    ok(!has(rootEl(), T('summary.coinsPaid', { n: done.run.coins.granted })) && !world.calls.some((c) => c.startsWith('coins:')), 'no amount, and the Coin counter is left alone');
    audit('summary of a Tour from another account');

    const mineFx = clone(FX.tour_state_ready);
    mineFx.run.signed_in = true;
    await openWithRun(mineFx, { signedIn: true });
    click('menu');
    click('abandon');
    ok(has($id('overlay-tour-confirm'), T('route.abandonConfirmBodyCoins')), 'the owner is told the Coins are added up');
    click('confirm-no');
  });

  await scenario('result card while the Tour text cannot be loaded: waits, then fills in', async () => {
    const fx = FX.tour_state_match;
    const room = fx.run.room.room_id;
    makeWorld({ packDown: true, local: { lltcg_tour_v1: pointerFor(fx, { room_id: room }) } });
    await idle();
    Object.assign(world.w.G, { roomId: room, gameState: finished(FX.room_state_sprint_finished) });
    world.w.G.gameState.room_id = room;
    world.w.G.gameState.tour = Object.assign({}, world.w.G.gameState.tour, { run_id: fx.run.run_id });
    const after = clone(FX.tour_state_draft);
    prepare('tour_state', after);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    ok(card.shown && card.querySelectorAll('[data-tour-act]').length === 0, 'no unlabeled button while the text is missing');
    ok(!!card.querySelector('[role="status"]'), 'a waiting note is shown instead');
    world.opts.packDown = false;
    await advance(3000);
    ok(card.querySelectorAll('[data-tour-act]').length > 0 && textOf(findAct('result-continue')) !== '', 'once the text loads the card has its labeled button');
    audit('result card after the text arrived');
  });

  await scenario('keyboard: Tab stays inside the deck sheet, focus returns, arrows choose a deck', async () => {
    await openWithRun(FX.tour_state_ready);
    click('deck');
    const sheet = $id('tour-sheet');
    ok(sheet.shown, 'the deck sheet is open');
    const items = sheet.querySelectorAll('button').filter((b) => !b.disabled);
    ok(items.length >= 2, 'the sheet has controls');
    let stopped = 0;
    const key = (k, extra) => fire(world.page.document.body, 'keydown', Object.assign({ key: k, preventDefault() { stopped++; } }, extra || {}));
    items[items.length - 1].focus();
    key('Tab');
    ok(world.page.document.activeElement === items[0] && stopped === 1, 'Tab on the last control goes to the first');
    key('Tab', { shiftKey: true });
    ok(world.page.document.activeElement === items[items.length - 1], 'Shift+Tab on the first goes to the last');
    rootEl().querySelector('[data-tour-act="start-stop"]').focus();
    key('Tab');
    ok(sheet.querySelectorAll('button').includes(world.page.document.activeElement), 'focus that was behind the sheet is brought into it');
    key('Escape');
    ok(!sheet.shown && world.page.document.activeElement === rootEl().querySelector('[data-tour-act="deck"]'), 'closing the sheet puts focus back on View deck');

    makeWorld({});
    await TM().open();
    await idle();
    click('to-setup');
    const tiles = () => rootEl().querySelectorAll('.tour-starter');
    eq(tiles().filter((b) => b.getAttribute('tabindex') === '0').length, 1, 'the deck group is one Tab stop');
    fire(tiles()[0], 'click');
    fire(tiles()[0], 'keydown', { key: 'ArrowRight' });
    eq(tiles().findIndex((b) => b.getAttribute('aria-checked') === 'true'), 1, 'Right arrow chooses the next deck');
    fire(tiles()[1], 'keydown', { key: 'ArrowLeft' });
    fire(tiles()[0], 'keydown', { key: 'ArrowLeft' });
    eq(tiles().findIndex((b) => b.getAttribute('aria-checked') === 'true'), tiles().length - 1, 'Left arrow from the first wraps to the last');
    eq(tiles().filter((b) => b.getAttribute('tabindex') === '0').length, 1, 'still one Tab stop, on the chosen deck');
  });

  await scenario('a stop that ended without its result card: the board is nudged after three idle ticks', async () => {
    const before = clone(FX.tour_match_start_encore);
    before.run.room = null;
    before.run.stage = 'ready';
    await openWithRun({ success: true, run: before.run });
    prepare('tour_match_start', FX.tour_match_start_encore);
    click('start-stop');
    await idle();
    const recovers = () => world.calls.filter((c) => c.startsWith('recover:')).length;
    await advance(1000);
    await advance(1000);
    await advance(1000);
    await advance(1000);
    eq(recovers(), 0, 'a match that is still being played is left alone');
    // The Live show took the final board in by itself: the room is finished, nothing opened.
    world.w.G.gameState = finished(FX.room_state_encore_cleared);
    world.w.G._perfSpectaclePhase = 'judge';
    for (let i = 0; i < 8; i++) await advance(1000);
    eq(recovers(), 0, 'never while the Live show panel is still up');
    world.w.G._perfSpectaclePhase = 'closed';
    await advance(1000);
    await advance(1000);
    eq(recovers(), 0, 'not before three idle ticks');
    prepare('tour_state', FX.tour_state_encore_won);
    await advance(1000);
    eq(recovers(), 1, 'after three idle ticks the shell is asked to recover');
    ok($id('overlay-tour-result').shown && has($id('overlay-tour-result'), T('result.encoreWinTitle')), 'the result card is up');
    await advance(1000);
    await advance(1000);
    await advance(1000);
    await advance(1000);
    eq(recovers(), 1, 'and it is not asked again while the card is open');
    audit('result card after the nudge');

    // A lost Encore: the show is closed but the shell still holds its "running" flag (it waits on itself).
    const lostFx = FX.tour_state_failed;
    const lostRoom = FX.room_state_encore_lost;
    makeWorld({ local: { lltcg_tour_v1: pointerFor(lostFx, { room_id: lostRoom.room_id }), tcg_active_game: JSON.stringify({ roomId: lostRoom.room_id, savedAt: Date.now() }) } });
    prepare('tour_state', lostFx);
    await idle();
    world.w.showScr('game');
    Object.assign(world.w.G, { roomId: lostRoom.room_id, playerId: 'p1', gameState: finished(lostRoom), _liveShowRunnerActive: true });
    for (let i = 0; i < 5; i++) await advance(1000);
    eq(recovers(), 0, 'held by the shell with nothing moving: not before six ticks');
    prepare('tour_state', lostFx);
    await advance(1000);
    eq(recovers(), 1, 'after six quiet ticks the shell is asked to recover');
    ok($id('overlay-tour-result').shown && has($id('overlay-tour-result'), T('result.encoreLoseTitle')), 'the result card is up');
  });

  await scenario('every locale pack loads and names every screen', async () => {
    for (const loc of ['ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr']) {
      const pack = JSON.parse(read('tour_' + loc + '.json'));
      await openWithRun(FX.tour_state_boss_retry, { locale: loc, signedIn: true });
      ok(world.calls.some((c) => c.includes('tour_' + loc + '.json')), loc + ': its pack is requested');
      ok(has(rootEl(), pack.stakes.boss) && has(rootEl(), pack.venue.dome) && textOf($id('tour-start')) === pack.route.retryBoss, loc + ': Route is in that language');
      audit(loc + ' route');
      await openWithRun(FX.tour_state_draft, { locale: loc });
      ok(has(rootEl(), pack.draft.title) && has(rootEl(), pack.draft.skip), loc + ': Draft is in that language');
      audit(loc + ' draft');
      await openWithRun(FX.tour_state_cleared, { locale: loc, signedIn: true });
      ok(has(rootEl(), pack.summary.clearedTitle) && has(rootEl(), pack.summary.coinsPaid.split('{n}').join('260')), loc + ': Summary is in that language');
      audit(loc + ' summary');
    }
  });

  await scenario('card data arrives late', async () => {
    const fx = FX.tour_state_ready;
    await openWithRun(fx, { cards: false });
    eq(view(), 'route', 'Route');
    const cur = currentStop(fx.run);
    await idle();
    ok(has(rootEl(), deckLabel(cur.opp.starter)), 'the opponent deck is named once card data is there');
    audit('route after card data');
  });
}

await run();
console.log('');
console.log(fails ? fails + ' check(s) failed, ' + passes + ' passed' : 'all passed (' + passes + ' checks)');
process.exit(fails ? 1 : 0);
