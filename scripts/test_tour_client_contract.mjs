#!/usr/bin/env node
/**
 * Live Tour: client <-> server contract check, without a browser.
 *
 * Loads client/js/tour-mode.js into a small stand-in page (the real Tour mounts and menu buttons
 * cut out of index.html, the real text packs, the real card catalog) and answers its requests with
 * the fixtures in tests/fixtures/tour/. Those fixtures are real answers of the server's Tour
 * functions, written by scripts/make_tour_fixtures.php. Every step goes through the module's own
 * code paths (TourMode.open, clicks on what it rendered, TourMode.onMatchFinished) and checks:
 *   - the screen that comes up for each answer (route choice / ready / match / draft / shop /
 *     boss retry / cleared / failed / ended early / room lost, and every failure code),
 *   - the map (every node of map.layers, its state, which nodes can be chosen), the shop (items,
 *     prices, why an item cannot be bought), Tour Medals, and the account's Upgrades screen,
 *   - that what it rendered is well-formed and has no blank label, text key, unfilled {placeholder},
 *     internal id, "undefined" or "NaN",
 *   - that every request uses one of the ten actions, sends only body keys the server reads, never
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

/** Text of a key in one pack, with its placeholders filled. */
function textIn(pack, keyPath, vars) {
  let v = keyPath.split('.').reduce((o, k) => (o && typeof o === 'object' ? o[k] : undefined), pack);
  if (typeof v !== 'string') throw new Error('the text pack has no key ' + keyPath);
  Object.keys(vars || {}).forEach((k) => { v = v.split('{' + k + '}').join(String(vars[k])); });
  return v;
}
/** English text of a key, with its placeholders filled. */
const T = (keyPath, vars) => textIn(enPack, keyPath, vars);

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
  'fail_seed_invalid', 'fail_charm_invalid', 'fail_seed_checksum', 'fail_seed_version', 'fail_deck_required', 'fail_run_not_found', 'fail_run_over',
  'fail_stage_mismatch', 'fail_stop_in_progress', 'fail_stop_settled', 'fail_pick_invalid', 'fail_replace_invalid',
  'fail_room_busy', 'fail_tour_unavailable',
  'tour_state_route', 'tour_route_pick', 'tour_route_pick_rest', 'fail_route_invalid',
  'tour_state_shop', 'tour_shop_restock', 'tour_shop_buy_card', 'tour_shop_buy_perk', 'tour_shop_buy_stamina', 'tour_shop_leave',
  'fail_item_invalid', 'fail_medals_short', 'tour_meta', 'tour_meta_buy', 'fail_upgrade_maxed', 'fail_sign_in_required',
  'tour_state_backstage', 'tour_mod_reroll', 'tour_mod_pick',
  'tour_state_gacha', 'tour_gacha_roll', 'tour_gacha_take', 'tour_state_workshop', 'tour_workshop_buy', 'tour_state_event', 'tour_event_pick',
  'tour_state_items', 'tour_item_use', 'tour_state_elite_won',
  'tour_state_promoter', 'tour_promoter_pick', 'tour_state_relics',
  'tour_state_retry', 'tour_match_start_retry', 'tour_forfeit_stop_retry', 'tour_new_code', 'tour_abandon_code', 'tour_state_studio', 'tour_studio_roll', 'tour_studio_take', 'tour_studio_leave', 'tour_state_skill',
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
const ACTIONS = ['tour_new', 'tour_state', 'tour_match_start', 'tour_draft_pick', 'tour_forfeit_stop', 'tour_abandon',
  'tour_route_pick', 'tour_shop_buy', 'tour_shop_leave', 'tour_meta', 'tour_archive', 'tour_mod_pick', 'tour_mod_reroll', 'tour_stop_act', 'tour_item_use'];
/** tour_new starts a run and tour_meta is about the login: neither carries a run id or its secret. */
const ACTIONS_WITHOUT_RUN = ['tour_new', 'tour_meta', 'tour_archive'];
const SERVER_FAIL_CODES = ['charm_invalid', 'seed_invalid', 'seed_checksum', 'seed_version', 'deck_required', 'run_not_found', 'run_over',
  'stage_mismatch', 'stop_in_progress', 'stop_settled', 'pick_invalid', 'replace_invalid', 'room_busy', 'tour_unavailable',
  'route_invalid', 'item_invalid', 'medals_short', 'upgrade_invalid', 'upgrade_maxed', 'sign_in_required'];
const MATCH_KINDS = ['sprint', 'head', 'encore', 'boss', 'elite'];
const VISIT_KINDS = ['shop', 'rest', 'gacha', 'workshop', 'event', 'studio'];
const TOOLS = ['stage_fright', 'power_cut', 'late_arrival'];
const EVENTS = ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'];
const RELICS = ['fan_club', 'backstage_pass', 'second_wind', 'cheer_squad', 'heckler', 'stage_lights', 'lucky_coin'];
const CURSES = ['sore_throat', 'debt', 'stage_nerves', 'short_pay'];
const SPOTLIGHT = { cpu_up: 20, low_stamina: 15, no_retry: 25, pricey: 10, no_reroll: 10, strong_opp: 20, early_lives: 15 };
const LOCALES = ['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'];
const BODY_KEYS = {
  tour_new: ['deck', 'name', 'seed', 'spotlight'],
  tour_state: ['run_id', 'run_token'],
  tour_match_start: ['run_id', 'run_token', 'name'],
  tour_draft_pick: ['run_id', 'run_token', 'stop', 'pick', 'replace_index'],
  tour_forfeit_stop: ['run_id', 'run_token', 'stop', 'attempt'],
  tour_abandon: ['run_id', 'run_token'],
  tour_route_pick: ['run_id', 'run_token', 'stop', 'lane'],
  tour_shop_buy: ['run_id', 'run_token', 'stop', 'item', 'replace_index'],
  tour_shop_leave: ['run_id', 'run_token', 'stop'],
  tour_mod_pick: ['run_id', 'run_token', 'leg', 'card', 'choice', 'relic'],
  tour_mod_reroll: ['run_id', 'run_token', 'leg'],
  tour_stop_act: ['run_id', 'run_token', 'stop', 'act', 'replace_index', 'card', 'choice'],
  tour_item_use: ['run_id', 'run_token', 'stop', 'item'],
  tour_meta: ['buy'],
  tour_archive: ['run'],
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
  const re = /<\/([a-zA-Z0-9]+)\s*>|<([a-zA-Z0-9]+)((?:\s+[^\s=>\/]+(?:="[^"]*")?)*)\s*(\/?)>|([^<]+)/g;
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
      // "/>" closes an element only inside <svg> (foreign content: <line .../>, <path .../>). On an
      // HTML element a browser ignores the slash, so there it would leave the element open.
      const inSvg = !!el.closest('svg');
      if (m[4] && !inSvg && !VOID_TAGS.has(el.tagName)) page.errors.push('<' + m[2] + ' .../> does not close an HTML element');
      if (!VOID_TAGS.has(el.tagName) && !(m[4] && inSvg)) cur = el;
    } else if (m[5]) {
      const t = new TextNode(decodeEntities(m[5]));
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
  + cut(/<div id="tour-match-pill"[^\n]*<\/div>/, 'the match pill mount')
  + cut(/<button type="button" class="btn-ghost" id="btn-tour-leave"[^\n]*<\/button>/, 'the leave button of a match');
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
  if (!ACTIONS_WITHOUT_RUN.includes(action)) {
    ok(/^[0-9A-F]{12}$/.test(String(body.run_id || '')), action + ' sends the run id');
    ok(typeof body.run_token === 'string' && body.run_token.length >= 16, action + ' sends the run secret as run_token');
  } else {
    ok(!('run_id' in body) && !('run_token' in body), action + ' sends no run id or secret');
  }
  ['stop', 'lane', 'pick', 'replace_index', 'attempt'].forEach((k) => {
    if (k in body) ok(Number.isInteger(body[k]), action + ' sends "' + k + '" as a whole number (' + JSON.stringify(body[k]) + ')');
  });
  ['item', 'buy'].forEach((k) => {
    if (k in body) ok(typeof body[k] === 'string' && body[k] !== '', action + ' sends "' + k + '" as a name (' + JSON.stringify(body[k]) + ')');
  });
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
const KEY_PATHS = new Set();
(function collect(node, prefix) {
  Object.keys(node).forEach((k) => {
    if (node[k] && typeof node[k] === 'object') collect(node[k], prefix + k + '.');
    else KEY_PATHS.add(prefix + k);
  });
})(enPack, '');

/** What is wrong with a piece of text the player would read ('' when nothing is). */
function copyFault(text) {
  const t = String(text == null ? '' : text);
  if (/undefined|NaN|\[object |(^|[^\w])null($|[^\w])/.test(t)) return 'a leaked value';
  if (/\{[A-Za-z_]+\}/.test(t)) return 'an unfilled {placeholder}';
  if (KEY_PATHS.has(t.trim())) return 'a text key instead of its text';
  if (/(^|[^A-Za-z0-9])[a-z]+(?:_[a-z]+)+($|[^A-Za-z0-9])/.test(t)) return 'an internal id';
  return '';
}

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
      el.children.filter((c) => c.nodeType === 3).forEach((c) => {
        const fault = copyFault(c.data);
        ok(!fault, where + ': <' + el.tagName.toLowerCase() + ' class="' + el.className + '"> shows ' + fault + ' — ' + c.data.slice(0, 60));
      });
      ['aria-label', 'title'].forEach((a) => {
        const fault = a in el.attrs ? copyFault(el.attrs[a]) : '';
        ok(!fault, where + ': ' + a + ' of <' + el.tagName.toLowerCase() + ' class="' + el.className + '"> has ' + fault + ' — ' + String(el.attrs[a]).slice(0, 60));
      });
      const act = el.getAttribute('data-tour-act');
      if (act != null) ok(HANDLED_ACTS.has(act), where + ': control "' + act + '" is handled by the module');
      ['aria-label', 'placeholder', 'alt'].forEach((a) => {
        if (a === 'alt') return;
        if (a in el.attrs) ok(el.attrs[a].trim() !== '' && !/: $/.test(el.attrs[a]), where + ': <' + el.tagName.toLowerCase() + ' class="' + el.className + '"> has an empty ' + a);
      });
      if (el.elements.length === 0 && el.textContent.trim() === '') {
        // A drawn shape (<path>, <line> inside an <svg>) has no text of its own.
        const decorative = el.getAttribute('aria-hidden') === 'true' || !!el.closest('svg') || quiet.some((c) => el.classList.contains(c));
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
  world.toasts.forEach((m) => {
    const fault = m.trim() === '' ? 'no text' : copyFault(m);
    ok(!fault, 'a message to the player has ' + fault + ' — ' + m.slice(0, 60));
  });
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
/** The server's Stage Rule table (src/Game/TourStageRule.php), so the numbers shown are the numbers played. */
const STAGE_RULES = (() => {
  const src = read('src/Game/TourStageRule.php');
  const block = (src.match(/const TOUR_STAGE_RULES = \[([\s\S]*?)\n\];/) || [])[1] || '';
  const out = {};
  for (const m of block.matchAll(/'([a-z_]+)'\s*=>\s*\[([^\]]*)\]/g)) {
    out[m[1]] = {};
    for (const kv of m[2].matchAll(/'([a-z_]+)'\s*=>\s*(\d+)/g)) out[m[1]][kv[1]] = Number(kv[2]);
  }
  return out;
})();
const stageRule = (id) => Object.assign({ id }, STAGE_RULES[id]);
const ruleVars = (id) => {
  const r = STAGE_RULES[id];
  return { n: r.energy || r.energy_turn || r.draw || r.sale_by || r.big_by || r.yell || r.cards, until: r.sale_until || 0, min: r.big_min || 0 };
};
/** The English line of a skill copied from another card. */
const skillLine = (src, line) => { const c = ALL_CARDS[src]; return c ? (String(c.text || '').split('\n').map((l) => l.trim()).filter(Boolean)[line] || '') : ''; };
const cardName = (no) => { const c = ALL_CARDS[no]; return (c && (c.name_en || c.name)) || no; };
const deckLabel = (key) => catalog.starter_decks[key].name_en;
const finished = (fx) => clone(fx);

// ── What a screen must show for a run view ───────────

/** The words a map node is announced with, as the pack has them. */
function nodeStateText(node, tr) {
  if (node.state === 'done') {
    if (!MATCH_KINDS.includes(node.kind)) return tr('map.stateVisited');
    return node.won === true ? tr('route.stateWon') : tr('route.stateLost');
  }
  return { current: tr('map.stateCurrent'), open: tr('map.stateOpen'), off: tr('map.stateOff'), ahead: tr('route.stateLocked') }[node.state];
}

/**
 * The map on screen against run.map.layers: one node per entry, in its place, with its state and kind,
 * a button exactly where the run lets the player choose, and one line per way on.
 */
function checkMap(run, where, canChoose, tr) {
  tr = tr || T;
  const layers = run.map.layers;
  const flat = layers.flat();
  const nodes = rootEl().querySelectorAll('.tour-node');
  if (!eq(nodes.length, flat.length, where + ': one map node per entry of map.layers')) return;
  const choosing = !!canChoose && run.status === 'active' && run.stage === 'route';
  flat.forEach((n, k) => {
    const el = nodes[k];
    const at = where + ': node ' + n.id;
    const isMatch = MATCH_KINDS.includes(n.kind);
    ok(el.classList.contains('is-' + n.state), at + ' has the state class is-' + n.state + ' (class="' + el.className + '")');
    ['done', 'current', 'open', 'ahead', 'off'].filter((st) => st !== n.state).forEach((st) => ok(!el.classList.contains('is-' + st), at + ' has no other state class (is-' + st + ')'));
    ok(el.classList.contains('is-kind-' + n.kind), at + ' has the kind class is-kind-' + n.kind);
    eq(el.classList.contains('is-won'), n.state === 'done' && isMatch && n.won === true, at + ' is marked won');
    eq(el.classList.contains('is-lost'), n.state === 'done' && isMatch && n.won !== true, at + ' is marked lost');
    const button = choosing && n.state === 'open';
    eq(el.tagName, button ? 'BUTTON' : 'DIV', at + (button ? ' can be chosen: a button' : ' cannot be chosen: not a button'));
    if (button) {
      eq(el.getAttribute('data-tour-act') + '/' + el.getAttribute('data-tour-i'), 'node/' + n.lane, at + ' names its lane');
      ok(['true', 'false'].includes(el.getAttribute('aria-pressed')), at + ' says whether it is the chosen one');
    } else {
      ok(el.getAttribute('data-tour-act') === null && el.getAttribute('role') === 'img', at + ' is a picture, not a control');
    }
    eq(el.getAttribute('aria-current'), n.state === 'current' ? 'step' : null, at + ' aria-current');
    // A Stage Rule on a match node: a star on the node, and the rule's name in what is announced.
    const ruleName = n.rule ? tr('ruleName.' + n.rule.id) : '';
    eq(!!el.querySelector('.tour-node-rule'), !!n.rule, at + (n.rule ? ' wears the Stage Rule star' : ' has no Stage Rule star'));
    eq(el.classList.contains('has-rule'), !!n.rule, at + ' has-rule class');
    eq(el.getAttribute('aria-label'), tr('map.nodeAria', { venue: tr('venue.' + n.venue), kind: tr('kind.' + n.kind), state: nodeStateText(n, tr) }) + (n.rule ? ' \u00b7 ' + tr('rule.mapMark', { name: ruleName }) : ''), at + ' is announced with venue, kind and state');
    eq(textOf(el.querySelector('.tour-node-name')), tr('venue.' + n.venue), at + ' shows its venue');
    ok(String(el.getAttribute('style')).includes('left:' + ((n.lane + 0.5) / layers[n.index].length * 100).toFixed(2) + '%'), at + ' stands in its lane');
    ok(!!el.querySelector('svg') && !!el.querySelector('path'), at + ' has its drawn icon');
  });
  const ways = layers.reduce((sum, row, i) => sum + (i + 1 < layers.length ? row.reduce((x, n) => x + n.next.length, 0) : 0), 0);
  eq(rootEl().querySelectorAll('line').length, ways, where + ': one line per way on');
  const lanes = rootEl().querySelectorAll('[data-tour-act="node"]').map((b) => Number(b.getAttribute('data-tour-i')));
  eq(JSON.stringify(lanes), JSON.stringify(choosing ? run.route.options : []), where + ': the nodes that can be chosen are route.options');
}

/** Stamina, Tour Medals in hand and the run upgrades owned, as the run view has them. */
function checkHud(run, where, tr) {
  tr = tr || T;
  const box = rootEl().querySelector('.tour-status');
  if (!ok(!!box, where + ': the status box is on screen')) return;
  eq(box.querySelectorAll('.tour-heart').length + '/' + box.querySelectorAll('.tour-heart.is-on').length, run.stamina_max + '/' + run.stamina, where + ': Stamina (hearts / lit)');
  const wallet = box.querySelector('.tour-wallet');
  if (ok(!!wallet, where + ': Tour Medals are shown')) {
    eq(textOf(wallet.querySelector('.tour-medals-n')), String(run.wallet.have), where + ': Tour Medals in hand');
    eq(wallet.getAttribute('aria-label'), tr('route.medalsAria', { n: run.wallet.have }), where + ': Tour Medals are announced');
    ok(has(wallet, tr('route.medals')), where + ': Tour Medals are labeled');
  }
  const chips = box.querySelectorAll('.tour-perk').filter((chip) => !chip.classList.contains('tour-bag-item'));
  eq(JSON.stringify(chips.map(textOf)), JSON.stringify(run.perks.map((id) => tr('upgradeName.' + id))), where + ': the upgrades owned this Tour');
  chips.forEach((chip, i) => eq(chip.getAttribute('title'), tr('upgradeDesc.' + run.perks[i]), where + ': an owned upgrade says what it does'));
  const bag = box.querySelectorAll('.tour-bag-item');
  eq(JSON.stringify(bag.map(textOf)), JSON.stringify((run.items || []).map((id) => tr('toolName.' + id))), where + ': the items the run carries');
  bag.forEach((chip, i) => eq(chip.getAttribute('title'), tr('toolDesc.' + run.items[i]), where + ': a carried item says what it does'));
  const tips = (cls) => box.querySelectorAll('.' + cls);
  eq(JSON.stringify(tips('tour-relic').map(textOf)), JSON.stringify((run.relics || []).map((id) => tr('relicName.' + id))), where + ': the relics of the run');
  tips('tour-relic').forEach((chip, i) => eq(chip.getAttribute('data-tour-tip'), tr('relicDesc.' + run.relics[i]), where + ': a relic says what it does'));
  eq(JSON.stringify(tips('tour-curse').map(textOf)), JSON.stringify((run.curses || []).map((id) => tr('curseName.' + id))), where + ': the curses on the run');
  tips('tour-curse').forEach((chip, i) => ok(chip.getAttribute('data-tour-tip').indexOf(tr('curseDesc.' + run.curses[i])) === 0, where + ': a curse says what it does'));
  const levels = run.spotlight ? run.spotlight.levels : [];
  eq(JSON.stringify(tips('tour-spotchip').map(textOf)), JSON.stringify(levels.length ? levels.map((id) => tr('spotName.' + id)).concat(tr('spotlight.bonus', { n: run.spotlight.pct })) : []), where + ': the Spotlight levels and their bonus');
  const sets = run.sets;
  if (sets && sets.unit) {
    const chip = tips('tour-setchip')[0];
    ok(!!chip && has(chip, sets.unit) && has(chip, sets.count + '/' + sets.need[Math.min(sets.tier, 1)]) && chip.classList.contains('is-on') === (sets.tier > 0), where + ': the unit bonus shows the unit and how far it is');
  }
}

/** The Upgrades screen against a "meta" answer. */
function checkMeta(meta, where, tr) {
  tr = tr || T;
  const wallet = rootEl().querySelector('.tour-wallet');
  if (ok(!!wallet, where + ': the kept Tour Medals are shown')) {
    eq(textOf(wallet.querySelector('.tour-medals-n')), String(meta.balance), where + ': Tour Medals kept');
    eq(wallet.getAttribute('aria-label'), tr('meta.balanceAria', { n: meta.balance }), where + ': Tour Medals kept are announced');
  }
  const rows = rootEl().querySelectorAll('.tour-upgrade');
  if (!eq(rows.length, meta.upgrades.length, where + ': one row per upgrade')) return;
  meta.upgrades.forEach((u, i) => {
    const row = rows[i];
    const at = where + ': ' + u.id;
    const name = tr('upgradeName.' + u.id);
    ok(has(row, name) && has(row, tr('upgradeDesc.' + u.id)), at + ' is named and described');
    eq(row.querySelectorAll('.tour-pip').length + '/' + row.querySelectorAll('.tour-pip.is-on').length, u.max + '/' + u.level, at + ' level (steps / reached)');
    eq(row.querySelector('.tour-pips').getAttribute('aria-label'), tr('meta.levelAria', { n: u.level, max: u.max }), at + ' level is announced');
    ok(has(row, tr('meta.now')) && has(row, u.level > 0 ? tr('upgradeEffect.' + (u.id === 'warmup' || u.id === 'matching_set' ? u.id + u.now : u.id), { n: u.now }) : tr('meta.notOwned')), at + ' says what it gives now');
    const btn = row.querySelector('[data-tour-act="meta-buy"]');
    if (u.cost === null) {
      ok(!btn && has(row, tr('meta.max')) && !has(row, tr('meta.next')), at + ' is at its top level: no price, nothing to buy');
      return;
    }
    ok(has(row, tr('meta.next')) && has(row, tr('upgradeEffect.' + (u.id === 'warmup' || u.id === 'matching_set' ? u.id + u.next : u.id), { n: u.next })), at + ' says what the next level gives');
    if (!ok(!!btn, at + ' can be bought')) return;
    eq(btn.getAttribute('data-tour-item'), u.id, at + ' buy button names the upgrade');
    eq(textOf(btn.querySelector('.tour-medals-n')), String(u.cost), at + ' price');
    eq(textOf(btn.querySelector('.tour-shop-buy-word')), u.level > 0 ? tr('meta.levelUp') : tr('shop.buy'), at + ' buy word');
    eq(btn.getAttribute('aria-label'), tr('shop.buyAria', { name, n: u.cost }), at + ' buy button is announced with name and price');
    const short = u.cost > meta.balance;
    eq(btn.disabled, short, at + (short ? ' costs more than is kept: disabled' : ' is affordable: enabled'));
    eq(has(row, tr('shop.short')), short, at + ' "not enough" note');
  });
}

/** One row of the shop's "Stamina and upgrades" list: price, and why it cannot be bought ('' when it can). */
function checkShopRow(row, item, name, desc, why, where) {
  ok(has(row, name) && has(row, desc), where + ': named and described');
  const btn = row.querySelector('[data-tour-act="shop-buy"]');
  if (!ok(!!btn, where + ': has its buy button')) return;
  eq(btn.getAttribute('data-tour-item'), item.item, where + ': the button names the item');
  eq(textOf(btn.querySelector('.tour-medals-n')), String(item.price), where + ': price');
  eq(btn.getAttribute('aria-label'), T('shop.buyAria', { name, n: item.price }), where + ': announced with name and price');
  eq(btn.disabled, why !== '', where + (why ? ': cannot be bought' : ': can be bought'));
  eq(textOf(row.querySelector('.tour-shop-why')), why, where + ': the reason shown');
  eq(row.classList.contains('is-sold'), !!item.sold, where + ': sold look');
}

/** One card of the shop: name, price, and why it cannot be bought ('' when it can). */
function checkShopCard(offer, card, why, where) {
  const name = cardName(card.no);
  const pick = offer.querySelector('.tour-offer-pick');
  ok(has(offer, name) && !!offer.querySelector('[data-tour-card="' + card.no + '"]'), where + ': named, with its details button');
  eq(textOf(offer.querySelector('.tour-medals-n')), String(card.price), where + ': price');
  eq(pick.getAttribute('aria-label'), T('shop.cardAria', { name, n: card.price }) + (why ? ' ' + why : ''), where + ': announced with name, price and state');
  eq(pick.disabled, why !== '', where + (why ? ': cannot be chosen' : ': can be chosen'));
  eq(textOf(offer.querySelector('.tour-shop-why')), why, where + ': the reason shown');
  eq(offer.classList.contains('is-sold'), !!card.sold, where + ': sold look');
}

const sentTo = (action) => world.net.log.filter((l) => l.action === action);

// ── Fixture sanity (the room side of the contract) ───

async function fixtureChecks() {
  await scenario('fixtures: shapes the client relies on', async () => {
    const RUN_KEYS = ['run_id', 'status', 'seed', 'seed_display', 'from_code', 'gen', 'signed_in', 'mine', 'starter', 'group', 'deck_label', 'stamina', 'stamina_max',
      'stop', 'attempt', 'stage', 'total', 'leg', 'legs', 'mods', 'mod_rerolls', 'backstage', 'stops', 'map', 'route', 'shop', 'gacha', 'workshop', 'studio', 'event', 'items', 'armed', 'relics', 'curses', 'spotlight', 'sets', 'charm', 'charm_pop', 'charm_can', 'retry', 'charms', 'charm_news', 'bond', 'item_max', 'wallet', 'bank', 'perks', 'meta', 'deck', 'swaps', 'draft', 'room',
      'last_result', 'coins', 'archive', 'created_at', 'updated_at'];
    const whole = (v) => Number.isInteger(v) && v >= 0;
    const named = (family, id) => typeof (enPack[family] || {})[id] === 'string';
    const swapOk = (name, what, main, legal, suggest) => {
      ok(Array.isArray(legal) && legal.every((x) => Number.isInteger(x) && x >= 0 && x < main.length), name + ': ' + what + ' legal are deck positions');
      ok(suggest == null || legal.includes(suggest), name + ': ' + what + ' suggest is legal');
    };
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
      if (fx.meta) {
        ok(!fx.run, name + ': an Upgrades answer carries no run');
        ok(whole(fx.meta.balance), name + ': meta.balance');
        ok(Array.isArray(fx.meta.upgrades) && fx.meta.upgrades.length > 0, name + ': meta.upgrades');
        fx.meta.upgrades.forEach((u) => {
          eq(Object.keys(u).join(','), 'id,level,max,cost,now,next', name + ': upgrade keys');
          ok(named('upgradeName', u.id) && named('upgradeDesc', u.id) && named('upgradeEffect', u.id === 'warmup' || u.id === 'matching_set' ? u.id + '1' : u.id), name + ': upgrade "' + u.id + '" has a name, a description and an effect line in the text pack');
          ok(whole(u.level) && whole(u.max) && u.level <= u.max, name + ': ' + u.id + ' level');
          eq(u.cost === null, u.level === u.max, name + ': ' + u.id + ' has no price exactly at its top level');
          eq(u.next === null, u.level === u.max, name + ': ' + u.id + ' has no next level exactly at its top level');
          ok(u.cost === null || (whole(u.cost) && u.cost > 0), name + ': ' + u.id + ' price');
        });
      }
      if (fx.run) {
        eq(Object.keys(fx.run).join(','), RUN_KEYS.join(','), name + ': run view keys');
        const r = fx.run;
        const active = r.status === 'active';
        ok(['active', 'cleared', 'failed', 'abandoned'].includes(r.status), name + ': status');
        ok(['route', 'ready', 'match', 'draft', 'shop', 'mod', 'gacha', 'workshop', 'studio', 'event', 'done'].includes(r.stage), name + ': stage');
        // The Intermission fixtures come from a run on maps of one boss each.
        // So do the fixtures of the other stops: a map of five single nodes.
        const shortMap = /^tour_(state_backstage|mod_)/.test(name) ? 1 : (/^tour_(state_gacha|gacha_|state_workshop|workshop_|state_event|event_|state_items|item_|state_elite)/.test(name) ? 5 : (/^tour_(state_promoter|promoter_|state_relics|state_studio|studio_|state_skill)/.test(name) ? 3 : 0));
        ok(whole(r.leg) && whole(r.legs) && r.legs >= 1 && r.leg < r.legs && whole(r.mod_rerolls) && Array.isArray(r.mods), name + ': maps, rerolls and card changes');
        eq(r.backstage !== null, active && r.stage === 'mod', name + ': the Intermission offer is present exactly while the run stands there');
        r.mods.forEach((m) => {
          eq(Object.keys(m).join(','), m.type === 'skill' ? 'index,no,type,value,color,skill,src,line' : 'index,no,type,value,color', name + ': card change keys');
          if (m.type === 'skill') ok(skillLine(m.src, m.line) !== '' && ALL_CARDS[m.no].card_type_en === 'Member', name + ': a learned skill names a line of a catalog card and sits on a Member');
          ok(r.deck.main[m.index] === m.no && named('mod', m.type) && (!m.color || named('color', m.color === 'gray' ? 'any' : m.color)), name + ': a card change names a deck card and has its text');
        });
        if (r.backstage) {
          eq(Object.keys(r.backstage).join(','), 'leg,rolls,rerolls,again,stamina_delta,medals_delta,offer,charm_swap,relics', name + ': Intermission keys');
          ok(r.backstage.relics.length <= 3 && r.backstage.relics.every((id) => named('relicName', id) && named('relicDesc', id) && !r.relics.includes(id)), name + ': every offered relic is new and has its text');
          ok(r.backstage.offer.length > 0 && r.backstage.offer.every((row) => r.deck.main[row.index] === row.no && row.mods.length > 0
            && row.mods.every((m) => named('mod', m.type) && (!m.color || named('color', m.color === 'gray' ? 'any' : m.color)))), name + ': every offered change is for a deck card and has its text');
        }
        ok(['none', 'guest', 'pending', 'paid', 'code'].includes(r.coins.state), name + ': coins.state');
        // A new Tour keeps its code to itself until it is over; a Tour started from a code shows it and pays nothing.
        eq(r.seed !== '', r.status !== 'active' || r.from_code, name + ': the code is sent only once the run is over, or when the player typed it');
        if (r.from_code) ok(r.coins.earned === 0 && (r.status === 'active' || (r.coins.state === 'code' && r.bank.amount === 0)), name + ': a Tour from a code earns nothing outside the run');
        const realMap = /cleared_guest|_code$/.test(name);
        eq(r.total, shortMap || (realMap ? 10 : 7), name + ': layers');
        eq(r.stops.length, r.total, name + ': one row per layer');
        ok([3, 4].includes(r.stamina_max) && whole(r.stamina) && r.stamina <= r.stamina_max, name + ': Stamina');
        eq(r.deck.main.length, 60, name + ': 60 main-deck cards');
        ok(r.deck.main.every((no) => !!ALL_CARDS[no]), name + ': every deck card is in the catalog');
        eq(r.room !== null, active && r.stage === 'match', name + ': room is present exactly while a match is open');
        eq(r.draft !== null, active && r.stage === 'draft', name + ': draft is present exactly while a pick is due');
        eq(r.route !== null, active && r.stage === 'route', name + ': route is present exactly while a route choice is due');
        eq(r.shop !== null, active && r.stage === 'shop', name + ': shop is present exactly while the run stands in a shop');
        eq((r.status !== 'active') === (r.stage === 'done'), true, name + ': a run that is over is in stage done');
        eq(Object.keys(r.wallet).join(','), 'have,earned,spent,advance', name + ': wallet keys');
        ok(Object.values(r.wallet).every(whole), name + ': wallet amounts');
        eq(Object.keys(r.bank).join(','), 'amount,granted,balance', name + ': bank keys');
        ok(whole(r.bank.amount) && whole(r.bank.granted) && (r.bank.balance === null || whole(r.bank.balance)), name + ': bank amounts');
        ok(r.coins.state === 'paid' || r.bank.balance === null, name + ': the account total is only known once paid');
        ok(Array.isArray(r.perks) && r.perks.every((id) => named('upgradeName', id) && named('upgradeDesc', id)), name + ': every run upgrade owned has a name and a description in the text pack');
        eq(Object.keys(r.meta).join(','), 'rehearsal,stamina,advance,fan_mail,loose_change,encore_tips,collector,warmup,charm_pocket,reroll_token,reroll_deal,matching_set,trainee,souvenir,scout,polish,rehearsal_pct,rerolls', name + ': meta keys');
        if (r.last_result) {
          eq(Object.keys(r.last_result).filter((k) => k !== 'gain').join(','), 'stop,kind,won,stamina_delta,coins_delta,medals_delta,turns,voided', name + ': last_result keys');
          ok(MATCH_KINDS.concat('rest', 'event').includes(r.last_result.kind), name + ': last_result.kind');
          const gain = r.last_result.gain;
          if (gain) {
            ok(Object.keys(gain).every((k) => ['event', 'choice', 'reroll', 'item', 'card', 'change', 'removed', 'wager', 'relic', 'curse', 'saved'].includes(k)), name + ': last_result.gain keys');
            ok((!gain.item || named('toolName', gain.item)) && (!gain.event || named('eventTitle', gain.event)) && (!gain.card || !!ALL_CARDS[gain.card]), name + ': what was gained has a name');
          }
        }
        r.stops.forEach((st, i) => {
          eq(st.index, i, name + ': stop index');
          ok(['won', 'lost', 'visited', 'current', 'locked'].includes(st.state), name + ': stop state "' + st.state + '"');
          if (st.kind === 'route') {
            ok(st.venue === '' && ['current', 'locked'].includes(st.state), name + ': a layer with no node chosen yet has no venue');
            return;
          }
          ok(named('venue', st.venue), name + ': venue "' + st.venue + '" has a name in the text pack');
          ok(named('kind', st.kind), name + ': kind "' + st.kind + '" has a name in the text pack');
          const isMatch = MATCH_KINDS.includes(st.kind);
          if (isMatch) ok(named('stakes', st.kind), name + ': kind "' + st.kind + '" has a stakes line in the text pack');
          else ok(VISIT_KINDS.includes(st.kind) && ['visited', 'current'].includes(st.state), name + ': a shop or rest row');
          if (st.kind === 'elite' && st.state === 'current') ok(!!st.elite && named('toolName', st.elite.item) && named('toolDesc', st.elite.item), name + ': an elite row names its prize');
          if (st.state === 'current' && isMatch) {
            ok(named('difficulty', st.cpu_difficulty), name + ': difficulty "' + st.cpu_difficulty + '" has a name in the text pack');
            ok(whole(st.pay.coins) && whole(st.pay.medals), name + ': what the stop pays');
            ok(Array.isArray(st.stage) && st.stage.every((x) => typeof x.slot === 'string' && !!ALL_CARDS[x.card]), name + ': the opponent\'s starting Stage is cards of the catalog');
            ok(typeof st.my_stage.sure === 'boolean' && whole(st.my_stage.chance) && st.my_stage.chance <= 75, name + ': my_stage');
            if (st.kind === 'encore') ok(!!ALL_CARDS[st.encore.live] && !st.opp, name + ': a current Encore names its Live and no opponent');
            else ok(!!catalog.starter_decks[st.opp.starter] && st.opp.aces.every((no) => !!ALL_CARDS[no]) && st.stage.length >= 1, name + ': opponent starter, aces and Stage are known');
            if (st.kind === 'boss') ok(st.boss.stage_card === st.stage[0].card && typeof st.attempts_lost === 'number', name + ': boss row');
          }
        });
        eq(r.stops.filter((st) => st.state === 'current').length, active && r.stage !== 'draft' && r.stage !== 'mod' ? 1 : 0, name + ': one current row while a stop is to be chosen or played');
        // The map.
        const layers = r.map.layers;
        eq(layers.map((row) => row.length).join(','), shortMap ? Array(shortMap).fill(1).join(',') : (/cleared_guest|_code$/.test(name) ? '1,3,3,3,3,3,3,3,2,1' : '1,3,3,3,3,2,1'), name + ': nodes per layer');
        layers.forEach((row, i) => row.forEach((n, lane) => {
          const at = name + ': node ' + i + '-' + lane;
          ok(n.id === i + '-' + lane && n.index === i && n.lane === lane, at + ' id, index, lane');
          ok(named('kind', n.kind) && named('venue', n.venue), at + ' kind and venue have names in the text pack');
          ok(['done', 'current', 'open', 'ahead', 'off'].includes(n.state), at + ' state "' + n.state + '"');
          ok(Array.isArray(n.next) && n.next.every((to) => i + 1 < layers.length && Number.isInteger(to) && to >= 0 && to < layers[i + 1].length), at + ' leads to lanes of the next layer');
          eq(n.next.length > 0, i + 1 < layers.length, at + ' leads on, except the last');
          const isMatch = MATCH_KINDS.includes(n.kind);
          if (isMatch && (n.state === 'done' || n.state === 'current')) ok(typeof n.won === 'boolean', at + ' says whether it was won');
          if (n.state === 'open' && isMatch) {
            ok(named('difficulty', n.cpu_difficulty) && whole(n.pay.coins) && whole(n.pay.medals), at + ' names its difficulty and pay');
            if (n.kind !== 'encore') ok(typeof n.opp.deck_label === 'string' && n.opp.deck_label !== '' && whole(n.stage_count), at + ' names its opponent and Stage count');
          }
        }));
        const open = layers.flat().filter((n) => n.state === 'open');
        eq(JSON.stringify(open.map((n) => n.lane)), JSON.stringify(r.route ? r.route.options : []), name + ': the open nodes are route.options');
        if (r.route) ok(r.route.stop === r.stop && r.route.options.length > 0 && open.every((n) => n.index === r.stop), name + ': route names the layer the run stands on');
        r.stops.forEach((st, i) => {
          if (st.kind === 'route') return;
          const taken = layers[i].filter((n) => n.state === 'done' || n.state === 'current');
          ok(taken.length === 1 && taken[0].kind === st.kind && taken[0].venue === st.venue, name + ': the row of layer ' + i + ' is the node taken there');
        });
        if (r.shop) {
          const shop = r.shop;
          eq(Object.keys(shop).join(','), 'stop,bought,cards,perks,stamina,tool,reroll,remove,restock', name + ': shop keys');
          eq(Object.keys(shop.tool).join(','), 'item,tool,price,sold', name + ': shop item keys');
          ok(shop.tool.item === 'tool' && named('toolName', shop.tool.tool) && named('toolDesc', shop.tool.tool) && whole(shop.tool.price) && shop.tool.price > 0, name + ': the shop item has a name and a price');
          eq(Object.keys(shop.reroll).join(','), 'item,price,sold', name + ': shop reroll keys');
          eq(Object.keys(shop.remove).join(','), 'item,price,sold,removable', name + ': shop removal keys');
          ok(shop.remove.removable.every((x) => Number.isInteger(x) && x >= 0 && x < r.deck.main.length && ALL_CARDS[r.deck.main[x]].card_type !== 'ライブ'), name + ': only Members of the deck can be removed');
          eq(shop.stop, r.stop, name + ': shop.stop');
          eq(shop.cards.length + '/' + shop.perks.length, '3/3', name + ': three cards, two upgrades and Second Look');
          shop.cards.forEach((c, i) => {
            eq(Object.keys(c).join(','), 'item,no,price,sold,legal,suggest', name + ': shop card keys');
            ok(!!ALL_CARDS[c.no] && whole(c.price) && c.price > 0 && typeof c.sold === 'boolean', name + ': shop card ' + i);
            swapOk(name, 'shop card ' + i, r.deck.main, c.legal, c.suggest);
          });
          shop.perks.forEach((p) => {
            eq(Object.keys(p).join(','), 'item,id,price,sold', name + ': shop upgrade keys');
            ok(named('upgradeName', p.id) && named('upgradeDesc', p.id) && whole(p.price) && p.price > 0, name + ': shop upgrade "' + p.id + '"');
          });
          eq(Object.keys(shop.stamina).join(','), 'item,price,sold', name + ': shop Stamina keys');
          const items = shop.cards.concat(shop.perks, [shop.stamina, shop.tool, shop.reroll, shop.remove]);
          eq(new Set(items.map((it) => it.item)).size, items.length, name + ': shop item names are unique');
          ok(shop.bought.every((id) => items.some((it) => it.item === id && it.sold)), name + ': everything bought here is an item of the shop, marked sold');
        }
        eq(r.gacha !== null, active && r.stage === 'gacha', name + ': gacha is present exactly while the run stands there');
        eq(r.workshop !== null, active && r.stage === 'workshop', name + ': workshop is present exactly while the run stands there');
        eq(r.event !== null, active && r.stage === 'event', name + ': event is present exactly while the run stands there');
        eq(r.studio !== null, active && r.stage === 'studio', name + ': studio is present exactly while the run stands there');
        if (r.studio) {
          eq(Object.keys(r.studio).join(','), 'stop,done,left,price,offer,cards', name + ': studio keys');
          ok(r.studio.stop === r.stop && typeof r.studio.done === 'boolean' && whole(r.studio.left) && whole(r.studio.price) && r.studio.price > 0, name + ': studio numbers');
          ok(r.studio.done ? (r.studio.offer.length === 0 && r.studio.cards.length === 0 && r.studio.left === 0) : r.studio.offer.length === 3, name + ': a studio shows three skills until one is taught');
          r.studio.offer.forEach((o) => {
            eq(Object.keys(o).join(','), 'id,tier,src,line,trigger,price', name + ': studio skill keys');
            ok(named('tier', o.tier) && skillLine(o.src, o.line) !== '' && whole(o.price) && o.price > 0, name + ': every offered skill has a rarity name, a line of a catalog card and a price');
          });
          r.studio.cards.forEach((row) => {
            eq(Object.keys(row).join(','), 'index,no', name + ': studio card keys');
            ok(r.deck.main[row.index] === row.no && ALL_CARDS[row.no].card_type_en === 'Member' && !r.mods.some((m) => m.index === row.index && m.type === 'skill'), name + ': a studio card is a deck Member without a skill');
          });
        }
        ok(Array.isArray(r.relics) && r.relics.every((id) => named('relicName', id) && named('relicDesc', id)), name + ': every relic has its text');
        ok(Array.isArray(r.curses) && r.curses.every((id) => named('curseName', id) && named('curseDesc', id)), name + ': every curse has its text');
        eq(Object.keys(r.spotlight).join(','), 'levels,pct', name + ': Spotlight keys');
        eq(r.spotlight.pct, r.spotlight.levels.reduce((sum, id) => sum + SPOTLIGHT[id], 0), name + ': the Spotlight bonus is the sum of its levels');
        eq(Object.keys(r.sets).join(','), 'unit,count,need,tier,units', name + ': unit bonus keys');
        ok(typeof r.sets.unit === 'string' && whole(r.sets.count) && r.sets.need.length === 2 && r.sets.need[0] < r.sets.need[1] && [0, 1, 2].includes(r.sets.tier)
          && r.sets.tier === r.sets.need.filter((n) => r.sets.count >= n).length && r.sets.units.every((u) => Object.keys(u).join(',') === 'unit,count'), name + ': the unit bonus counts Members of one unit');
        ok(Array.isArray(r.items) && Array.isArray(r.armed) && r.items.concat(r.armed).every((id) => named('toolName', id) && named('toolDesc', id)) && r.items.length + r.armed.length <= 3, name + ': every item carried or set has its text');
        if (r.gacha) {
          eq(Object.keys(r.gacha).join(','), 'stop,rolls,left,price,card', name + ': gacha keys');
          ok(r.gacha.stop === r.stop && whole(r.gacha.rolls) && whole(r.gacha.left) && whole(r.gacha.price), name + ': gacha numbers');
          eq(r.gacha.price === 0, r.gacha.rolls === 0, name + ': only the first roll is free');
          if (r.gacha.card) {
            eq(Object.keys(r.gacha.card).join(','), 'no,tier,guest,legal,suggest', name + ': gacha card keys');
            ok(!!ALL_CARDS[r.gacha.card.no] && named('tier', r.gacha.card.tier) && typeof r.gacha.card.guest === 'boolean', name + ': the rolled card is in the catalog and its rarity has a name');
            swapOk(name, 'gacha card', r.deck.main, r.gacha.card.legal, r.gacha.card.suggest);
          }
        }
        if (r.workshop) {
          eq(Object.keys(r.workshop).join(','), 'stop,bought,left,cards', name + ': workshop keys');
          ok(r.workshop.stop === r.stop && whole(r.workshop.bought) && whole(r.workshop.left), name + ': workshop numbers');
          r.workshop.cards.forEach((row) => {
            eq(Object.keys(row).join(','), 'index,no,mods', name + ': workshop card keys');
            ok(r.deck.main[row.index] === row.no && row.mods.length > 0 && row.mods.every((m) => Object.keys(m).join(',') === 'type,value,color,price' && named('mod', m.type) && whole(m.price) && m.price > 0
              && (!m.color || named('color', m.color === 'gray' ? 'any' : m.color))), name + ': every workshop change is for a deck card, has its text and a price');
          });
        }
        if (r.event) {
          eq(Object.keys(r.event).join(','), 'stop,id,options', name + ': event keys');
          ok(r.event.stop === r.stop && EVENTS.includes(r.event.id) && ['eventTitle', 'eventText', 'eventA', 'eventB'].every((f) => named(f, r.event.id)), name + ': the event has its text');
          eq(r.event.options.map((o) => o.id).join(','), 'a,b', name + ': two options');
          r.event.options.forEach((o) => {
            eq(Object.keys(o).join(','), 'id,can,card,item,relic,curse,n,prize', name + ': event option keys');
            ok(typeof o.can === 'boolean' && (o.card === '' || !!ALL_CARDS[o.card]) && (o.item === '' || named('toolName', o.item)) && (o.relic === '' || named('relicName', o.relic)) && (o.curse === '' || named('curseName', o.curse)) && whole(o.n) && whole(o.prize), name + ': event option ' + o.id);
          });
        }
        if (r.draft) {
          eq(r.draft.offer.length, 3, name + ': three offers');
          r.draft.offer.forEach((no, i) => {
            ok(!!ALL_CARDS[no], name + ': offer ' + i + ' is in the catalog');
            swapOk(name, 'offer ' + i, r.deck.main, r.draft.legal[i], r.draft.suggest[i]);
          });
        }
      }
    }
    for (const name of Object.keys(FX).filter((n) => n.startsWith('room_state'))) {
      const s = FX[name];
      // head, bond, surplus: what the idol charms read when the match ends (surplus_turn and charm come and go).
      eq(Object.keys(s.tour).filter((k) => k !== 'surplus_turn' && k !== 'charm').join(','), 'run_id,stop,attempt,kind,venue,total,leg,legs,passive_cpu,goal_live,cpu_holds_lives,head,bond,surplus', name + ': s.tour fields');
      ok(/^[0-9A-F]{12}$/.test(s.tour.run_id) && s.tour.total === 7, name + ': s.tour.run_id and total');
      ok(typeof enPack.venue[s.tour.venue] === 'string', name + ': s.tour.venue has a name');
      eq(s.tour.kind === 'encore' ? !!ALL_CARDS[s.tour.goal_live] : s.tour.goal_live === null, true, name + ': goal_live is a card only in an Encore');
      ok(!s._fixture.top_keys.includes('rng'), name + ': no "rng" among the keys the player is sent');
      eq(s._fixture.rng_paths.join(','), '', name + ': no "rng" anywhere in what the player is sent');
      ok(s.room_id && s.my_id === 'p1' && s.cpu_solo === true, name + ': room id, seat and CPU flag');
      ok(/^cpu:/.test(s.players.p2.deck_choice) && /^CPU \(/.test(s.players.p2.name), name + ': the second seat reads as a CPU');
      if (s.status === 'finished') ok(['p1', 'p2'].includes(s.winner) && !!s.end_reason, name + ': a finished room names its winner');
    }
    eq(FX.room_state_sprint.players.p1.success_lives + ':' + FX.room_state_sprint.players.p2.success_lives, '2:2', 'Sprint starts at 2 Success Lives each');
    eq(FX.room_state_boss.players.p1.success_lives + ':' + FX.room_state_boss.players.p2.success_lives, '0:0', 'the last stop of the first map starts level');
    eq(FX.room_state_encore_lost.end_reason, 'turn_limit', 'a missed Encore ends at the turn limit');
    const start = FX.tour_match_start;
    eq(Object.keys(start).join(','), 'success,room_id,player_token,cpu_token,player_id,cpu_difficulty,run,sync_enabled', 'tour_match_start keys');
    eq(start.room_id, start.run.room.room_id, 'tour_match_start names the run\'s open room');
    eq(Object.keys(FX.tour_new).join(','), 'success,run_token,run', 'tour_new keys');
    eq(Object.keys(FX.tour_meta).join(','), 'success,meta', 'tour_meta keys');
    ok(!FX.fail_sign_in_required.meta && !!FX.fail_upgrade_maxed.meta, 'sign_in_required carries no list; upgrade_maxed still does');
    // Every text the server can select by a value has an entry, in every language.
    for (const loc of LOCALES) {
      const pack = JSON.parse(read('tour_' + loc + '.json'));
      const want = { venue: ['street', 'livehouse', 'hall', 'arena', 'stadium', 'dome', 'encore'].concat(VISIT_KINDS), kind: MATCH_KINDS.concat(VISIT_KINDS),
        tier: ['common', 'rare', 'top'], eventTitle: EVENTS, eventText: EVENTS, eventA: EVENTS, eventB: EVENTS, toolName: TOOLS, toolDesc: TOOLS, relicName: RELICS, relicDesc: RELICS, curseName: CURSES, curseDesc: CURSES,
        spotName: Object.keys(SPOTLIGHT), spotDesc: Object.keys(SPOTLIGHT),
        stakes: MATCH_KINDS.concat('bossRetry', 'bossNoRetry'), difficulty: ['easy', 'normal', 'hard'], upgradeName: ['opening_act', 'extra_energy', 'big_hand', 'second_look', 'rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set', 'trainee', 'souvenir', 'scout', 'polish'],
        upgradeDesc: ['opening_act', 'extra_energy', 'big_hand', 'second_look', 'rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set', 'trainee', 'souvenir', 'scout', 'polish'], upgradeEffect: ['rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup1', 'warmup2', 'warmup3', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set1', 'matching_set2', 'matching_set3', 'trainee', 'souvenir', 'scout', 'polish'] };
      Object.keys(want).forEach((family) => want[family].forEach((id) => {
        const v = (pack[family] || {})[id];
        ok(typeof v === 'string' && v.trim() !== '', 'tour_' + loc + '.json has ' + family + '.' + id);
      }));
    }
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
    ok(has(rootEl(), T('home.start')) && has(rootEl(), T('home.guestNote')) && ['how1', 'how2', 'how3', 'how4', 'how5'].every((k) => has(rootEl(), T('home.' + k))), 'Home text for a guest');
    ok(!findAct('to-meta'), 'a guest has no Upgrades to look at');
    audit('home');
    click('to-setup');
    eq(view(), 'setup', 'Setup is shown');
    eq(rootEl().querySelectorAll('.tour-starter').length, 7, 'seven starter tiles');
    ok(rootEl().querySelectorAll('.tour-starter').every((b) => textOf(b) !== ''), 'every tile is named');
    const spotOpts = () => rootEl().querySelectorAll('.tour-spot-opt');
    eq(JSON.stringify(spotOpts().map((b) => b.getAttribute('data-tour-key'))), JSON.stringify(Object.keys(SPOTLIGHT)), 'every Spotlight level can be chosen');
    ok(spotOpts().every((b) => b.getAttribute('aria-checked') === 'false' && has(b, T('spotName.' + b.getAttribute('data-tour-key'))) && has(b, T('spotDesc.' + b.getAttribute('data-tour-key')))
      && has(b, T('spotlight.bonus', { n: SPOTLIGHT[b.getAttribute('data-tour-key')] }))), 'each level is named, described, priced and off');
    eq(textOf($id('tour-spot-total')), T('spotlight.none'), 'no level is chosen at first');
    click('spot', { 'data-tour-key': 'pricey' });
    click('spot', { 'data-tour-key': 'cpu_up' });
    eq(textOf($id('tour-spot-total')), T('spotlight.total', { n: 30 }), 'the bonus of the chosen levels is added up');
    click('spot', { 'data-tour-key': 'pricey' });
    eq(spotOpts().filter((b) => b.getAttribute('aria-checked') === 'true').map((b) => b.getAttribute('data-tour-key')).join(','), 'cpu_up', 'a level is turned off again by a second tap');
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
    eq(JSON.stringify(sent.spotlight), JSON.stringify(['cpu_up']), 'tour_new body: the chosen Spotlight levels');
    eq(view(), 'route', 'Route after Begin');
    const ptr = storedPointer();
    ok(ptr && ptr.run_id === fx.run.run_id && ptr.run_token === fx.run_token && ptr.seed === fx.run.seed && ptr.room_id === null, 'the run is remembered on this device');
    ok(fx.run.seed === '' && !findAct('copy') && !has(rootEl(), T('route.seed')), 'a new Tour does not show its code while it is played');
    checkMap(fx.run, 'route', true);
    ok(has(rootEl(), T('map.title')) && has(rootEl(), T('map.progress', { n: 1, total: 7 })), 'the map is titled and says how far the run is');
    eq(rootEl().querySelectorAll('.tour-stop').length, 1, 'the stop to play has its card');
    const cur = currentStop(fx.run);
    const stopCard = rootEl().querySelector('.tour-stop');
    ok(has(stopCard, T('venue.' + cur.venue)) && has(stopCard, T('route.stop', { n: 1 })) && has(stopCard, T('route.stateCurrent')), 'the card names the venue, the stop and its state');
    // A guest earns no Coins: the reward line names the Tour Medals only.
    ok(has(rootEl(), T('stakes.sprint')) && has(rootEl(), T('reward.winPayGuest', { cards: 3, medals: cur.pay.medals })) && has(rootEl(), T('reward.lose')), 'stakes and rewards of the current stop');
    ok(!has(rootEl(), T('reward.winPay', { cards: 3, coins: cur.pay.coins, medals: cur.pay.medals })), 'no Coin amount is promised to a guest');
    ok(has(rootEl(), deckLabel(cur.opp.starter)) && has(rootEl(), T('difficulty.' + cur.cpu_difficulty)), 'opponent deck and difficulty');
    cur.opp.aces.forEach((no) => ok(!!rootEl().querySelector('[data-tour-card="' + no + '"]'), 'card to watch ' + no + ' is shown'));
    ok(cur.stage.length > 0 && has(rootEl(), T('route.bossStage')), 'the opponent\'s starting Stage is announced');
    cur.stage.forEach((x) => ok(!!rootEl().querySelector('[data-tour-card="' + x.card + '"]') && has(rootEl(), cardName(x.card)), 'the Member on the opponent\'s Stage (' + x.card + ') is shown by name'));
    ok(!has(rootEl(), T('route.myStageSure')) && !rootEl().querySelector('.tour-headstart'), 'no head start is promised without an upgrade');
    eq(textOf($id('tour-start')), T('route.start'), 'main button reads Start');
    ok(!$id('tour-go') && !$id('tour-preview'), 'no route choice while a stop is to be played');
    ok(!findAct('forfeit') && !!rootEl().querySelector('[data-tour-act="abandon"]'), 'no "give up" entry before a match is open');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, 3, 'three Stamina');
    checkHud(fx.run, 'route');
    // A guest earns no Coins, so the Route shows no running total for them.
    ok(!rootEl().querySelector('.tour-coins'), 'no Coins total for a guest');
    eq(textOf($id('btn-hub-tour').querySelector('.llc-menu-item-title')), T('home.continue'), 'menu tile reads Continue Tour');
    eq(textOf($id('btn-auth-tour').querySelector('.llc-menu-item-sub')), T('home.continueSub', { n: 1, total: 7 }), 'menu tile names the stop');
    audit('route');
    click('deck');
    const sheet = $id('tour-sheet');
    ok(sheet && sheet.shown && has(sheet, T('deck.members', { n: 48 })) && has(sheet, T('deck.lives', { n: 12 })), 'deck sheet lists 48 Members and 12 Lives');
    audit('deck sheet');
    click('sheet-close');
    ok(!$id('tour-sheet').shown, 'deck sheet closes');
    click('card', { 'data-tour-card': cur.opp.aces[0] });
    ok(world.calls.includes('card:' + cur.opp.aces[0]), 'a card face opens the card view');
    click('leave');
    ok($id('screen-auth').classList.contains('active'), 'Back to menu returns a guest to the first screen');
    ok(storedPointer() !== null, 'leaving the Route keeps the run');
  });

  await scenario('a Tour started from a code: the code shows, it can be copied, and nothing leaves the run', async () => {
    const fx = FX.tour_new_code;
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'route', 'Route');
    ok(fx.run.from_code && has(rootEl(), fx.run.seed_display) && has(rootEl(), T('route.fromCode')), 'the code and the note that this Tour pays nothing outside itself');
    ok(!has(rootEl(), T('route.coins', { n: 0 })) && !rootEl().querySelector('.tour-coins'), 'no Coins counter');
    click('copy');
    await idle();
    ok(world.calls.includes('clipboard:' + fx.run.seed_display) && lastToast() === T('route.copied'), 'the code is copied in its display form');
    audit('route from a code');
    endScenario();
    const over = FX.tour_abandon_code;
    await openWithRun(over, { signedIn: true });
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.coinsCode')) && !has(rootEl(), T('summary.coinsPending')) && !has(rootEl(), T('summary.medalsNone')) && !rootEl().querySelector('.tour-medals-main'), 'the Summary says why there are no Coins and no Tour Medals to keep');
    audit('summary from a code');
  });

  await scenario('tour_new failures', async () => {
    const good = FX.tour_state_cleared.run.seed_display;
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
    eq(world.net.log[0].body.seed, FX.tour_state_cleared.run.seed, 'the code is sent in its canonical form');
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
    const cur = currentStop(fx.run);
    ok(has(rootEl().querySelector('.tour-stop'), T('route.stateCurrent')), 'the stop to play reads Next stop');
    checkMap(fx.run, 'route ready', true);
    checkHud(fx.run, 'route ready');
    ok(has(rootEl(), T('reward.winPay', { cards: 3, coins: cur.pay.coins, medals: cur.pay.medals })) && has(rootEl(), T('route.coins', { n: 0 })), 'a signed-in player is told the Coins and Tour Medals of a win');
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
    checkMap(fx.run, 'route with a match open', true);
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
    ok(has(rootEl(), T('stakes.bossEven')) && has(rootEl(), T('stakes.bossRetry')) && has(rootEl(), T('reward.winBossPay', { coins: cur.pay.coins, medals: cur.pay.medals })), 'stakes of the last stop');
    ok(cur.attempts_lost > 0 && has(rootEl(), T('route.attempt', { n: cur.attempts_lost + 1 })), 'the attempt is numbered');
    ok(has(rootEl(), T('route.bossStage')) && !!rootEl().querySelector('[data-tour-card="' + cur.boss.stage_card + '"]'), 'the Member already on Stage is shown');
    eq(cur.stage.length, 2, 'the fixture has two Members on the opponent\'s Stage');
    cur.stage.forEach((x) => ok(!!rootEl().querySelector('[data-tour-card="' + x.card + '"]'), 'Stage Member ' + x.card + ' is shown'));
    // The run owns Opening Act: the player's own head start is certain.
    ok(cur.my_stage.sure === true && textOf(rootEl().querySelector('.tour-headstart')) === T('route.myStageSure'), 'the player\'s own Member on Stage is announced');
    eq(rootEl().querySelectorAll('.tour-heart.is-on').length, fx.run.stamina, 'Stamina left');
    eq(rootEl().querySelectorAll('.tour-node.is-won').length, 3, 'three matches won on the map');
    eq(rootEl().querySelectorAll('.tour-node.is-done').length, 6, 'six stops behind the run, shops and rest stops included');
    checkMap(fx.run, 'route boss retry', true);
    checkHud(fx.run, 'route boss retry');
    ok(has(rootEl(), T('route.coins', { n: fx.run.coins.earned })), 'Coins earned so far');
    audit('route boss retry');
  });

  await scenario('tour_state: cleared (signed in, Coins paid)', async () => {
    const fx = FX.tour_state_cleared;
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.clearedTitle')) && has(rootEl(), T('summary.stopsWon', { n: 4 })), 'title and matches won');
    ok(fx.run.coins.granted > 0 && has(rootEl(), T('summary.coinsPaid', { n: fx.run.coins.granted })), 'Coins paid');
    ok(fx.run.bank.granted > 0 && has(rootEl(), T('summary.medalsPaid', { n: fx.run.bank.granted })) && has(rootEl(), T('summary.medalsBalance', { n: fx.run.bank.balance })), 'Tour Medals kept, and the account total');
    ok(!has(rootEl(), T('summary.medalsKept', { n: fx.run.bank.amount })) && !has(rootEl(), T('summary.medalsNone')), 'one line for the Medals of this Tour');
    eq(textOf(findAct('to-meta')), T('summary.toUpgrades'), 'the way to the Upgrades screen is offered');
    checkMap(fx.run, 'summary cleared', false);
    ok(!rootEl().querySelector('.tour-status') && !findAct('start-stop') && !findAct('route-go'), 'a finished run has no status box and nothing to start');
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
    ok(has(rootEl(), T('summary.medalsGuest')) && !has(rootEl(), T('summary.medalsKept', { n: FX.tour_state_cleared_guest.run.bank.amount })) && !findAct('to-meta'), 'a guest keeps no Tour Medals and is told how to');
    checkMap(FX.tour_state_cleared_guest.run, 'summary cleared guest', false);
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
    ok(has(rootEl(), T('summary.failedTitle')) && has(rootEl(), T('summary.stopsWon', { n: 0 })), 'title and matches won');
    eq(rootEl().querySelectorAll('.tour-node.is-lost').length, 3, 'three lost stops on the map');
    checkMap(fx.run, 'summary failed', false);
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
    checkMap(fx.run, 'route voided', true);
    checkHud(fx.run, 'route voided');
    audit('route voided');
  });

  await scenario('tour_state: ended early', async () => {
    await openWithRun(FX.tour_abandon);
    eq(view(), 'summary', 'Summary');
    ok(has(rootEl(), T('summary.abandonedTitle')), 'title');
    ok(!world.toasts.includes(T('route.restarted')), 'a finished run says nothing about a lost room');
    checkMap(FX.tour_abandon.run, 'summary ended early', false);
    eq(rootEl().querySelectorAll('.tour-node.is-off').length, FX.tour_abandon.run.map.layers.flat().filter((n) => n.state === 'off').length, 'the stops never reached are shown as off the route');
    audit('summary ended early');
  });

  await scenario('Coins on the way, then paid; daily limit (answers changed by hand)', async () => {
    const paid = FX.tour_state_cleared.run;
    const pending = clone(FX.tour_state_cleared);
    Object.assign(pending.run.coins, { state: 'pending', granted: 0, balance: null });
    Object.assign(pending.run.bank, { granted: 0, balance: null });
    await openWithRun(pending, { signedIn: true });
    ok(view() === 'summary' && has(rootEl(), T('summary.coinsPending')), 'Coins on the way');
    // Until the payout lands the Summary names what the run keeps, not an account total.
    ok(has(rootEl(), T('summary.medalsKept', { n: pending.run.bank.amount })) && !has(rootEl(), T('summary.medalsPaid', { n: paid.bank.granted })) && !findAct('to-meta'), 'Tour Medals to be kept, no account total yet');
    ok(!world.calls.some((c) => c.startsWith('coins:')), 'no balance refresh yet');
    audit('summary pending');
    prepare('tour_state', FX.tour_state_cleared);
    await advance(3000);
    ok(has(rootEl(), T('summary.coinsPaid', { n: paid.coins.granted })) && world.calls.some((c) => c.startsWith('coins:')), 'asked again after a moment: paid');
    ok(has(rootEl(), T('summary.medalsPaid', { n: paid.bank.granted })) && has(rootEl(), T('summary.medalsBalance', { n: paid.bank.balance })) && !!findAct('to-meta'), 'the Tour Medals arrived with the Coins');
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
      ['fail_replace_invalid', 'error.replaceInvalid', 'draft'],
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
    const shared = FX.tour_state_cleared.run;
    makeWorld({ signedIn: true, local: { tcg_cpu_difficulty: 'hard' }, search: '?debug&tour=' + shared.seed });
    await advance(700);
    eq(view(), 'setup', 'a shared link opens Setup');
    eq($id('tour-seed-input').value, shared.seed_display, 'with the code filled in');
    eq(world.net.log.length, 0, 'and starts nothing');
    prepare('tour_new', fx);
    click('begin');
    await idle();
    eq(world.net.log[0].body.seed, shared.seed, 'tour_new carries the code');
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
    ok(!pill.hidden && has(pill, T('match.pill', { n: 1, total: 7 })), 'the pill names the stop');
    ok(!pill.querySelector('.tour-pill-rule'), 'a match without a Stage Rule shows none in the pill');
    audit('match pill');
    // The same match with a Stage Rule: the pill names it and says what it does, and drops it when the room has none.
    for (const id of Object.keys(STAGE_RULES)) {
      G.gameState = clone(FX.room_state_sprint);
      G.gameState.tour.rule = stageRule(id);
      await advance(1000);
      const line = pill.querySelector('.tour-pill-rule');
      ok(!!line && has(line, T('ruleName.' + id)) && has(line, T('ruleDesc.' + id, ruleVars(id))) && !/[{}]/.test(textOf(line)), 'the pill names the Stage Rule ' + id + ' and its effect');
    }
    audit('match pill with a Stage Rule');
    G.gameState = clone(FX.room_state_sprint);
    G.gameState.tour.rule = { id: 'not_a_rule' };
    await advance(1000);
    ok(!pill.querySelector('.tour-pill-rule'), 'a rule this client does not know is not shown');
    G.gameState = clone(FX.room_state_sprint);
    await advance(1000);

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
    const won = FX.tour_state_draft.run.last_result;
    ok(has(card, T('result.winTitle')) && has(card, T('result.coins', { n: won.coins_delta })) && has(card, T('venue.street')) && has(card, T('route.stop', { n: 1 })), 'result card: stop cleared, Coins, venue');
    ok(won.medals_delta > 0 && textOf(card.querySelector('.tour-result-medals')) === T('result.medals', { n: won.medals_delta }), 'result card: the Tour Medals of the win');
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
    const next = FX.tour_draft_pick.run;
    ok(has(rootEl(), T('route.coins', { n: next.coins.earned })), 'Coins earned so far');
    eq(rootEl().querySelectorAll('.tour-node.is-won').length, 1, 'one stop cleared');
    // After the pick the run stands before a choice of ways on.
    ok(has(rootEl(), T('map.choose')) && textOf($id('tour-go')) === T('map.go') && !$id('tour-start'), 'the Route asks for the next stop');
    checkMap(next, 'route after the draft', true);
    checkHud(next, 'route after the draft');
    eq(textOf($id('btn-hub-tour').querySelector('.llc-menu-item-sub')), T('home.continueSub', { n: 2, total: 7 }), 'menu tile names the next stop');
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
    const next = FX.tour_draft_pick_skip.run;
    ok(has(rootEl(), T('map.choose')) && has(rootEl(), T('map.progress', { n: 3, total: 7 })), 'the Route asks for the third stop');
    checkMap(next, 'route after keeping the deck', true);
    eq(rootEl().querySelectorAll('[data-tour-act="node"]').length, 2, 'two of the three nodes of the layer can still be reached');
    eq(rootEl().querySelectorAll('.tour-node.is-won').length, 2, 'two stops cleared');
    // The row lists every card added so far; keeping the deck adds none and marks none as just added.
    eq(rootEl().querySelector('.tour-new').querySelectorAll('[data-tour-act="card"]').length, FX.tour_draft_pick_skip.run.swaps.length, 'the new-card row still lists the earlier pick only');
    ok(!rootEl().querySelector('.is-fresh') && world.toasts.length === 0, 'nothing is announced as just added');
    audit('route after keeping the deck');
  });

  await scenario('Encore: route, match pill, cleared', async () => {
    // The Encore stop as it stands before its match (the start answer, with its room taken out again).
    const ready = { success: true, run: clone(FX.tour_match_start_encore.run) };
    ready.run.room = null;
    ready.run.stage = 'ready';
    const cur = currentStop(ready.run);
    await openWithRun(ready);
    eq(view(), 'route', 'Route');
    ok(has(rootEl(), T('stakes.encore')) && has(rootEl(), T('route.encoreLive')) && !!rootEl().querySelector('[data-tour-card="' + cur.encore.live + '"]'), 'the Encore names its Live');
    ok(!has(rootEl(), T('route.opponent')) && !has(rootEl(), T('route.watchFor')) && !has(rootEl(), T('route.bossStage')), 'no opponent line for the Encore');
    ok(has(rootEl().querySelector('.tour-stop'), T('venue.encore')) && has(rootEl(), T('reward.winPayGuest', { cards: 3, medals: cur.pay.medals })), 'the Encore card names its venue and its Tour Medals');
    checkMap(ready.run, 'route encore', true);
    audit('route encore');
    prepare('tour_match_start', FX.tour_match_start_encore);
    click('start-stop');
    await idle();
    eq(lastToast(), T('stakes.encore'), 'stakes');
    world.w.G.gameState = clone(FX.room_state_encore);
    await advance(1000);
    const pill = $id('tour-match-pill');
    ok(has(pill, T('match.pill', { n: 2, total: 7 })) && has(pill, T('match.encoreGoal', { live: cardName(cur.encore.live) })), 'the pill names the Live to clear');
    audit('encore pill');
    world.w.G.gameState = finished(FX.room_state_encore_cleared);
    prepare('tour_state', FX.tour_state_encore_won);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    const won = FX.tour_state_encore_won.run.last_result;
    ok(has(card, T('result.encoreWinTitle')) && has(card, T('venue.encore')) && has(card, T('route.stop', { n: 2 })), 'result card: Encore cleared');
    // This Tour is a guest's: the Tour Medals are shown, a Coin amount is not.
    eq(JSON.stringify(card.querySelectorAll('.tour-result-coins').map(textOf)), JSON.stringify([T('result.medals', { n: won.medals_delta })]), 'result card: Tour Medals only for a guest');
    eq(textOf(findAct('result-continue')), T('result.toDraft'), 'the button leads to the draft');
    audit('result encore win');
    click('result-continue');
    eq(view(), 'draft', 'Draft');
  });

  await scenario('Encore missed with the last Stamina: result, then Summary (last result changed by hand)', async () => {
    // The fixture run lost its Encore at the second stop and ran out of Stamina one stop later. Here
    // the Encore is the stop that ended it, so the run's last result is the Encore's.
    const fx = clone(FX.tour_state_failed);
    fx.run.last_result = { stop: FX.room_state_encore_lost.tour.stop, kind: 'encore', won: false, stamina_delta: -1, coins_delta: 0, medals_delta: 0, turns: 1, voided: false };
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
    eq(card.querySelectorAll('.tour-result-coins').length, 0, 'a lost stop shows no Coins and no Tour Medals');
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
    eq(lastToast(), T('stakes.bossEven'), 'stakes');
    world.w.G.gameState = finished(FX.room_state_boss_lost);
    prepare('tour_state', FX.tour_state_boss_retry);
    eq(TM().onMatchFinished(world.w.G.gameState, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.loseTitle')) && has(card, T('result.staminaLost')) && has(card, T('result.staminaLeft', { n: 2 })) && has(card, T('stakes.bossRetry')), 'result card: lost, Stamina, try again note');
    ok(!!card.querySelector('.tour-heart.is-losing'), 'the lost Stamina is marked');
    eq(textOf(findAct('result-continue')), T('result.continue'), 'Continue');
    eq(card.querySelectorAll('.tour-result-coins').length, 0, 'a lost stop shows no Coins and no Tour Medals');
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
    const last = FX.tour_state_cleared.run.last_result;
    ok(has(card, T('summary.clearedTitle')) && !has(card, T('result.winTitle')) && has(card, T('result.coins', { n: last.coins_delta })), 'result card: the last stop says the Tour is complete, with its Coins');
    eq(textOf(card.querySelector('.tour-result-medals')), T('result.medals', { n: last.medals_delta }), 'result card: the Tour Medals of the last stop');
    eq(textOf(findAct('result-continue')), T('result.toSummary'), 'the button leads to the Summary');
    audit('result boss won');
    click('result-continue');
    ok(view() === 'summary' && has(rootEl(), T('summary.clearedTitle')) && has(rootEl(), T('summary.coinsPaid', { n: FX.tour_state_cleared.run.coins.granted })), 'Summary: Tour complete, Coins paid');
    audit('summary after the last stop');
  });

  await scenario('a lost stop: result card, then the choice of the next stop (finished room changed by hand)', async () => {
    // The fixtures have no finished room for a lost first stop: the won one, for the guest run, with the CPU as winner.
    const start = FX.tour_match_start_guest;
    const before = { success: true, run: clone(start.run) };
    before.run.room = null;
    before.run.stage = 'ready';
    await openWithRun(before);
    prepare('tour_match_start', start);
    click('start-stop');
    await idle();
    const lostRoom = finished(FX.room_state_sprint_finished);
    lostRoom.room_id = start.room_id;
    lostRoom.tour.run_id = start.run.run_id;
    lostRoom.winner = 'p2';
    world.w.G.gameState = lostRoom;
    const after = FX.tour_forfeit_stop;
    prepare('tour_state', after);
    eq(TM().onMatchFinished(lostRoom, {}), true, 'taken over');
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.loseTitle')) && has(card, T('result.staminaLost')) && has(card, T('result.staminaLeft', { n: after.run.stamina })), 'result card: lost, Stamina');
    eq(card.querySelectorAll('.tour-result-coins').length, 0, 'no Coins and no Tour Medals for a lost stop');
    eq(textOf(findAct('result-continue')), T('result.toRoute'), 'the button leads to the choice of the next stop');
    audit('result lost, route choice next');
    click('result-continue');
    ok(view() === 'route' && has(rootEl(), T('map.choose')) && textOf($id('tour-go')) === T('map.go'), 'the Route asks for the next stop');
    checkMap(after.run, 'route after a lost stop', true);
    checkHud(after.run, 'route after a lost stop');
    audit('route after a lost stop');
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

  await scenario('a lost stop: play it again for Tour Medals, or move on', async () => {
    const after = FX.tour_state_retry;
    // The first try of the same run, laid out by hand from the guest fixture.
    const start = clone(FX.tour_match_start_guest);
    start.run.run_id = after.run.run_id;
    const before = { success: true, run: clone(start.run) };
    before.run.room = null;
    before.run.stage = 'ready';
    await openWithRun(before);
    prepare('tour_match_start', start);
    click('start-stop');
    await idle();
    const lostRoom = finished(FX.room_state_sprint_finished);
    lostRoom.room_id = start.room_id;
    lostRoom.tour.run_id = start.run.run_id;
    lostRoom.winner = 'p2';
    world.w.G.gameState = lostRoom;
    const price = after.run.retry.price;
    ok(price > 0 && after.run.stage === 'ready', 'the server offers the stop again for Tour Medals');
    prepare('tour_state', after);
    TM().onMatchFinished(lostRoom, {});
    await idle();
    const card = $id('overlay-tour-result');
    ok(has(card, T('result.loseTitle')) && has(card, T('route.retryPay', { n: price })), 'result card: lost, with what another try costs');
    eq(textOf(findAct('result-continue')), T('result.continue'), 'Continue');
    audit('result lost, another try');
    click('result-continue');
    eq(view(), 'route', 'Route');
    eq(textOf($id('tour-start')), T('route.replayFor', { n: price }), 'the main button names the price');
    ok(has(rootEl().querySelector('.tour-retry'), T('route.retryPay', { n: price })) && textOf($id('tour-move-on')) === T('route.moveOn'), 'Move on is offered next to it');
    checkMap(after.run, 'route with another try', true);
    audit('route with another try');
    prepare('tour_match_start', FX.tour_match_start_retry);
    click('start-stop');
    await idle();
    eq(world.w.G.roomId, FX.tour_match_start_retry.room_id, 'the match opens');
    eq(FX.tour_match_start_retry.run.wallet.have, after.run.wallet.have - price, 'the server took the price once');
  });

  await scenario('a lost stop: moving on, the free try of a charm, a try already paid', async () => {
    const fx = FX.tour_state_retry;
    await openWithRun(fx);
    prepare('tour_forfeit_stop', FX.tour_forfeit_stop_retry);
    click('move-on');
    await idle();
    const sent = sentTo('tour_forfeit_stop');
    ok(sent.length === 1 && sent[0].body.stop === fx.run.stop && sent[0].body.attempt === fx.run.attempt, 'Move on names the stop and the try');
    ok(view() === 'route' && !$id('tour-move-on') && textOf($id('tour-go')) === T('map.go'), 'the next stop is chosen');
    eq(world.toasts.length, 0, 'no Stamina is lost, so nothing is said');
    audit('route after moving on');
    for (const [paid, key] of [[false, 'charms.retry'], [true, 'route.retryPaid']]) {
      const free = clone(fx);
      free.run.retry = { price: 0, paid };
      await openWithRun(free);
      eq(textOf($id('tour-start')), T('route.replay'), 'no price on the button');
      ok(has(rootEl().querySelector('.tour-retry'), T(key)), key);
      audit('route with a free try');
    }
  });

  await scenario('leave a match and resume it', async () => {
    await openWithRun(FX.tour_state_ready, { signedIn: true, local: { tcg_cpu_difficulty: 'hard' } });
    const leave = $id('btn-tour-leave');
    ok(leave.hidden, 'no leave button outside a match');
    const st = FX.tour_match_start;
    prepare('tour_match_start', st);
    click('start-stop');
    await idle();
    world.w.G.gameState = clone(FX.room_state_sprint);
    await advance(1000);
    ok(!leave.hidden && textOf(leave) === T('match.leave'), 'the board offers to leave and resume later');
    prepare('tour_state', FX.tour_state_match);
    leave.click();
    await idle();
    ok($id('screen-tour').classList.contains('active') && view() === 'route', 'the Tour screen');
    eq(textOf($id('tour-start')), T('route.resume'), 'the match can be resumed');
    eq(lastToast(), T('match.left'), 'the player is told how to go on');
    ok(leave.hidden && !world.w.G.roomId && storedPointer().room_id === null && !!storedPointer().run_id, 'the board is let go, the run stays');
    eq(world.storage.local.tcg_cpu_difficulty, 'hard', 'the player\'s own CPU difficulty is put back');
    ok(sentTo('tour_forfeit_stop').length === 0 && sentTo('tour_abandon').length === 0, 'nothing is given up');
    audit('route after leaving a match');
    prepare('tour_match_start', st);
    click('start-stop');
    await idle();
    eq(world.w.G.roomId, st.room_id, 'the same match opens again');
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
    eq(rootEl().querySelectorAll('.tour-node.is-lost').length, 1, 'the stop is lost');
    ok(!$id('tour-start') && textOf($id('tour-go')) === T('map.go') && rootEl().querySelectorAll('[data-tour-act="node"]').length === FX.tour_forfeit_stop.run.route.options.length, 'the next stop can be chosen');
    checkMap(FX.tour_forfeit_stop.run, 'route after giving up', true);
    ok(!findAct('forfeit'), 'nothing left to give up');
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
    const good = FX.tour_state_cleared.run.seed;
    makeWorld({ search: '?tour=' + good + 'X' });
    await TM().open();
    await idle();
    eq(view(), 'setup', 'Setup opens with the code from the link');
    eq($id('tour-seed-input').value, good + 'X', 'the code is shown as it came');
    ok(has($id('tour-seed-status'), T('setup.seedBad')) && $id('tour-begin').disabled, 'it is refused, not shortened');
    makeWorld({ search: '?tour=' + good.toLowerCase() });
    await TM().open();
    await idle();
    eq($id('tour-seed-input').value, FX.tour_state_cleared.run.seed_display, 'a proper code is shown the usual way');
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

  await scenario('Stage Rules: the star on the map, the rule before the stop is chosen and on the stop itself, in every language', async () => {
    const ids = Object.keys(STAGE_RULES);
    eq(ids.length, 7, 'the server table has seven rules');
    ids.forEach((id) => ok(Object.keys(STAGE_RULES[id]).length > 0 && Object.values(ruleVars(id)).every((v) => Number.isFinite(v)) && ruleVars(id).n > 0, id + ' has its numbers'));
    for (const loc of LOCALES) {
      const pack = loc === 'en' ? enPack : JSON.parse(read('tour_' + loc + '.json'));
      const tr = (keyPath, vars) => textIn(pack, keyPath, vars);
      for (const id of ids) {
        ok(typeof (pack.ruleName || {})[id] === 'string' && pack.ruleName[id] !== '' && typeof (pack.ruleDesc || {})[id] === 'string', loc + ': ' + id + ' has a name and a description');
        const said = tr('ruleDesc.' + id, ruleVars(id));
        ok(said !== '' && !/[{}]/.test(said) && said.includes(String(ruleVars(id).n)), loc + ': ' + id + ' says its number and leaves no blank: ' + said);
        if (loc !== 'en') ok(said !== T('ruleDesc.' + id, ruleVars(id)), loc + ': ' + id + ' is translated');
      }
      ok(tr('rule.label') !== '' && tr('rule.guide') !== '' && tr('rule.mapMark', { name: 'X' }).includes('X'), loc + ': label, guide line and map mark exist');
    }
    for (const [k, id] of ids.entries()) {
      const loc = LOCALES[k % LOCALES.length];
      const pack = loc === 'en' ? enPack : JSON.parse(read('tour_' + loc + '.json'));
      const tr = (keyPath, vars) => textIn(pack, keyPath, vars);
      const fx = clone(FX.tour_state_route);
      const r = fx.run;
      const row = r.map.layers[r.route.stop];
      row[1].rule = stageRule(id);
      // A match further up the map carries one too: its star shows before the stop can be chosen.
      const ahead = r.map.layers.flat().find((n) => n.state === 'ahead' && MATCH_KINDS.includes(n.kind) && n.kind !== 'encore');
      if (ahead) ahead.rule = stageRule(ids[(k + 1) % ids.length]);
      await openWithRun(fx, { signedIn: true, locale: loc });
      checkMap(r, loc + ' map with Stage Rule ' + id, true, tr);
      eq(rootEl().querySelectorAll('.tour-node-rule').length, ahead ? 2 : 1, loc + ' ' + id + ': one star per match with a rule');
      ok(!rootEl().querySelector('.tour-rule'), loc + ' ' + id + ': no rule text before a stop is looked at');
      click('node', { 'data-tour-i': 1 });
      const pv = $id('tour-preview');
      const line = pv && pv.querySelector('.tour-rule');
      ok(!!line && has(line, tr('rule.label')) && has(line, tr('ruleName.' + id)) && has(line, tr('ruleDesc.' + id, ruleVars(id))), loc + ' ' + id + ': the preview names the rule and its effect before the stop is chosen');
      ok(has(pv, tr('stakes.' + row[1].kind)) && has(pv, tr('reward.winPay', { cards: 3, ...row[1].pay })), loc + ' ' + id + ': stakes and pay are still there');
      audit(loc + ' route choice with Stage Rule ' + id);
      // Another open node without a rule shows none.
      const other = row.findIndex((n, i) => i !== 1 && !n.rule);
      if (other >= 0) {
        click('node', { 'data-tour-i': other });
        ok(!$id('tour-preview').querySelector('.tour-rule'), loc + ' ' + id + ': a stop without a rule shows none');
      }
      endScenario();

      // The stop the run stands on, before Start.
      const ready = clone(FX.tour_state_ready);
      const cur = currentStop(ready.run);
      cur.rule = stageRule(id);
      await openWithRun(ready, { signedIn: true, locale: loc });
      const box = rootEl().querySelector('.tour-stop-detail');
      const detail = box && box.querySelector('.tour-rule');
      ok(!!detail && has(detail, tr('ruleName.' + id)) && has(detail, tr('ruleDesc.' + id, ruleVars(id))), loc + ' ' + id + ': the stop names its rule before Start');
      audit(loc + ' ready stop with Stage Rule ' + id);
      endScenario();
    }
    // A rule id this client does not know: no star, no text, nothing broken.
    const odd = clone(FX.tour_state_route);
    odd.run.map.layers[odd.run.route.stop][1].rule = { id: 'not_a_rule' };
    await openWithRun(odd, { signedIn: true });
    eq(rootEl().querySelectorAll('.tour-node-rule').length, 0, 'an unknown rule shows no star');
    click('node', { 'data-tour-i': 1 });
    ok(!$id('tour-preview').querySelector('.tour-rule') && has($id('tour-preview'), T('stakes.' + odd.run.map.layers[odd.run.route.stop][1].kind)), 'and no rule line, with the rest of the preview intact');
  });

  await scenario('map: look at the stops that can be chosen, change, then confirm one', async () => {
    const fx = FX.tour_state_route;
    const r = fx.run;
    const row = r.map.layers[r.route.stop];
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'route', 'Route');
    ok(has(rootEl(), T('map.choose')) && has(rootEl(), T('map.progress', { n: r.stop + 1, total: 7 })), 'the map asks for the next stop and says how far the run is');
    checkMap(r, 'route choice', true);
    checkHud(r, 'route choice');
    const go = $id('tour-go');
    ok(!!go && go.disabled && textOf(go) === T('map.go'), 'Go here waits for a choice');
    ok(has(rootEl(), T('map.hint')) && !$id('tour-preview') && !rootEl().querySelector('.tour-node.is-on'), 'with several ways on, none is chosen for the player');
    ok(!$id('tour-start') && !findAct('start-stop') && !rootEl().querySelector('.tour-stop'), 'there is no match to start yet');
    eq(world.toasts.length, 0, 'no message');
    audit('route choice');
    fire(go, 'click');
    await idle();
    eq(sentTo('tour_route_pick').length, 0, 'Go here without a choice sends nothing');

    // A match node: what it takes, what it pays, who waits there.
    click('node', { 'data-tour-i': 1 });
    const n1 = row[1];
    const chosen = findAct('node', { 'data-tour-i': 1 });
    ok(chosen.classList.contains('is-on') && chosen.getAttribute('aria-pressed') === 'true', 'the tapped node is marked as chosen');
    eq(rootEl().querySelectorAll('.tour-node.is-on').length, 1, 'one node is chosen at a time');
    let pv = $id('tour-preview');
    ok(!!pv && has(pv, T('venue.' + n1.venue)) && has(pv, T('kind.' + n1.kind)) && has(pv, T('stakes.' + n1.kind)), 'the preview names venue, kind and stakes');
    ok(has(pv, T('reward.winPay', { cards: 3, ...n1.pay })) && has(pv, T('reward.lose')), 'the preview names what a win pays and what a loss costs');
    ok(has(pv, n1.opp.deck_label) && has(pv, T('difficulty.' + n1.cpu_difficulty)), 'the preview names the opponent deck and the CPU difficulty');
    ok(has(pv, n1.stage_count === 1 ? T('map.oppStageOne') : T('map.oppStage', { n: n1.stage_count })), 'the preview says how many Members the opponent starts with');
    ok(!$id('tour-go').disabled && !has(rootEl(), T('map.hint')), 'Go here is enabled');
    checkMap(r, 'route choice with a node chosen', true);
    audit('route choice with a match node chosen');

    // The shop node of the same layer.
    click('node', { 'data-tour-i': 2 });
    pv = $id('tour-preview');
    const n2 = row[2];
    ok(VISIT_KINDS.includes(n2.kind), 'the third node of this layer is a stop without a match (' + n2.kind + ')');
    ok(has(pv, T('venue.' + n2.venue)) && has(pv, T('kind.' + n2.kind)) && has(pv, T('map.' + n2.kind + 'Desc')) && !pv.querySelector('.tour-rewards'), 'the preview of a stop without a match says what it is for, and promises no match reward');
    eq(findAct('node', { 'data-tour-i': 1 }).getAttribute('aria-pressed') + '/' + findAct('node', { 'data-tour-i': 2 }).getAttribute('aria-pressed'), 'false/true', 'the choice moved to the other node');
    audit('route choice with the shop chosen');
    eq(sentTo('tour_route_pick').length, 0, 'looking at nodes sends nothing');

    click('node', { 'data-tour-i': 0 });
    prepare('tour_route_pick', (body) => {
      eq(JSON.stringify([body.stop, body.lane]), JSON.stringify([r.route.stop, 0]), 'tour_route_pick names the layer and the lane of the chosen node');
      eq(Object.keys(body).sort().join(','), 'lane,run_id,run_token,stop', 'tour_route_pick body keys');
      return FX.tour_route_pick;
    });
    click('route-go');
    tapAgain('route-go');
    await idle();
    eq(sentTo('tour_route_pick').length, 1, 'a double tap on Go here sends one choice');
    const after = FX.tour_route_pick.run;
    const stop = currentStop(after);
    eq(view(), 'route', 'Route');
    eq(textOf($id('tour-start')), T('route.start'), 'the chosen match stop can be started');
    ok(!$id('tour-go') && !$id('tour-preview'), 'the route choice is over');
    const card = rootEl().querySelector('.tour-stop');
    ok(has(card, T('venue.' + stop.venue)) && has(card, T('route.stop', { n: after.stop + 1 })) && has(card, deckLabel(stop.opp.starter)), 'the stop card is the chosen node');
    checkMap(after, 'route after choosing', true);
    eq(rootEl().querySelectorAll('.tour-node.is-off').length, after.map.layers.flat().filter((n) => n.state === 'off').length, 'the ways not taken are shown as off the route');
    eq(world.toasts.length, 0, 'no message');
    audit('route after choosing');
  });

  await scenario('map: a rest stop is entered by choosing it and says once what it gave; a single way on is selected from the start', async () => {
    const fx = FX.tour_draft_pick_skip;
    const r = fx.run;
    const lane = r.route.options.find((l) => r.map.layers[r.route.stop][l].kind === 'rest');
    await openWithRun(fx, { signedIn: true });
    if (!ok(lane !== undefined, 'the fixture offers a rest stop')) return;
    click('node', { 'data-tour-i': lane });
    const pv = $id('tour-preview');
    ok(has(pv, T('venue.rest')) && has(pv, T('kind.rest')) && has(pv, T('map.restDesc')), 'the preview of a rest stop says what it gives');
    prepare('tour_route_pick', (body) => {
      eq(JSON.stringify([body.stop, body.lane]), JSON.stringify([r.route.stop, lane]), 'tour_route_pick names the rest stop');
      return FX.tour_route_pick_rest;
    });
    click('route-go');
    await idle();
    const after = FX.tour_route_pick_rest.run;
    const lr = after.last_result;
    ok(lr.kind === 'rest' && lr.stamina_delta === 0 && lr.medals_delta > 0, 'the fixture rested at full Stamina: Tour Medals instead');
    const gave = T('rest.medals', { n: lr.medals_delta });
    eq(view(), 'route', 'the run moved on: Route');
    eq(world.toasts.filter((m) => m === gave).length, 1, 'what the rest stop gave is said once');
    eq(textOf(rootEl().querySelector('.tour-rested')), gave, 'and stays readable on the Route');
    checkHud(after, 'route after the rest stop');
    checkMap(after, 'route after the rest stop', true);
    // One way on: still the player's tap, but it is selected from the start.
    eq(after.route.options.length, 1, 'the fixture has a single way on');
    const only = after.route.options[0];
    const node = after.map.layers[after.route.stop][only];
    const btn = findAct('node', { 'data-tour-i': only });
    ok(!!btn && btn.classList.contains('is-on') && btn.getAttribute('aria-pressed') === 'true', 'the single option is selected from the start');
    ok(has($id('tour-preview'), T('venue.' + node.venue)) && has($id('tour-preview'), T('stakes.' + node.kind)) && !has(rootEl(), T('map.hint')), 'its preview is open');
    ok(!$id('tour-go').disabled, 'Go here is enabled');
    eq(sentTo('tour_route_pick').length, 1, 'nothing is sent for it until the player confirms');
    audit('route after the rest stop');

    // Opening the Tour again does not repeat the message.
    world.toasts.length = 0;
    prepare('tour_state', FX.tour_route_pick_rest);
    await TM().open();
    await idle();
    ok(world.toasts.length === 0 && textOf(rootEl().querySelector('.tour-rested')) === gave, 'opened again: not said a second time, the line stays');
    eq(storedPointer().rest_seen, String(lr.stop), 'the device remembers which rest stop it announced');

    prepare('tour_route_pick', (body) => {
      eq(JSON.stringify([body.stop, body.lane]), JSON.stringify([after.route.stop, only]), 'confirming sends the preselected node');
      return { httpError: 503 };
    });
    click('route-go');
    await idle();
    ok(lastToast() === T('error.network') && view() === 'route', 'a request that fails: connection message, Route stays');
    ok(findAct('node', { 'data-tour-i': only }).classList.contains('is-on') && !$id('tour-go').disabled, 'the single option is selected again and can be confirmed again');
    endScenario();

    // The same answer with Stamina given back (changed by hand: the fixture run rested at full Stamina).
    const healed = clone(FX.tour_route_pick_rest);
    Object.assign(healed.run.last_result, { stamina_delta: 1, medals_delta: 0 });
    await openWithRun(healed, { signedIn: true });
    eq(world.toasts.filter((m) => m === T('rest.stamina')).length, 1, 'Stamina back: said once');
    eq(textOf(rootEl().querySelector('.tour-rested')), T('rest.stamina'), 'Stamina back: the line on the Route');
    audit('route after a rest stop that gave Stamina');
    endScenario();

    // A rest stop that is further back is no longer on the Route.
    await openWithRun(FX.tour_shop_leave, { signedIn: true });
    ok(FX.tour_shop_leave.run.last_result.kind === 'rest' && view() === 'route' && !rootEl().querySelector('.tour-rested'), 'an older rest stop has no line on the Route');
  });

  await scenario('tour_route_pick failures', async () => {
    const cases = [
      ['fail_route_invalid', 'error.routeInvalid', 'route'],
      ['fail_stage_mismatch', 'error.stageMismatch', 'draft'],
    ];
    for (const [fxName, msg, wantView] of cases) {
      await openWithRun(FX.tour_state_route, { signedIn: true });
      click('node', { 'data-tour-i': 1 });
      prepare('tour_route_pick', FX[fxName]);
      click('route-go');
      await idle();
      eq(lastToast(), T(msg), fxName + ': message');
      eq(view(), wantView, fxName + ': the screen follows the run in the answer');
      if (wantView === 'route') {
        ok($id('tour-go').disabled && !rootEl().querySelector('.tour-node.is-on') && !$id('tour-preview'), fxName + ': the refused choice is cleared');
        ok(rootEl().querySelectorAll('[data-tour-act="node"]').every((b) => !b.disabled), fxName + ': the nodes can be chosen again');
        checkMap(FX[fxName].run, fxName, true);
      }
      audit(fxName);
      endScenario();
    }
    for (const [status, msg] of [[429, 'error.busy'], [503, 'error.network']]) {
      await openWithRun(FX.tour_state_route, { signedIn: true });
      click('node', { 'data-tour-i': 0 });
      prepare('tour_route_pick', { httpError: status });
      click('route-go');
      await idle();
      ok(lastToast() === T(msg) && view() === 'route', 'HTTP ' + status + ': message, Route stays');
      ok(rootEl().querySelectorAll('[data-tour-act="node"]').length === 3 && rootEl().querySelectorAll('[data-tour-act="node"]').every((b) => !b.disabled), 'HTTP ' + status + ': the nodes can be chosen again');
      endScenario();
    }
    await openWithRun(FX.tour_state_route, { signedIn: true });
    click('node', { 'data-tour-i': 0 });
    prepare('tour_route_pick', FX.fail_run_not_found);
    click('route-go');
    await idle();
    ok(lastToast() === T('error.runMissing') && view() === 'home' && storedPointer() === null, 'run_not_found: message, Home, run forgotten');
  });

  await scenario('shop: items, prices and why an item cannot be bought', async () => {
    const fx = FX.tour_state_shop;
    const shop = fx.run.shop;
    await openWithRun(fx, { signedIn: true });
    eq(view(), 'shop', 'Shop');
    ok(textOf(rootEl().querySelector('.tour-title')) === T('venue.shop') && has(rootEl(), T('shop.sub')), 'the shop is titled with its venue');
    ok(has(rootEl(), T('shop.cards')) && has(rootEl(), T('shop.cardsHint')) && has(rootEl(), T('shop.extras')), 'both sections are titled');
    checkHud(fx.run, 'shop');
    ok(!rootEl().querySelector('.tour-coins'), 'the shop shows Tour Medals, not the Coin total');
    const offers = () => rootEl().querySelectorAll('.tour-offer');
    const rows = () => rootEl().querySelectorAll('.tour-shop-item');
    eq(offers().length + '/' + rows().length, shop.cards.length + '/' + (4 + shop.perks.length), 'three cards; the Stamina refill, three upgrades, an item, a reroll and a card removal');
    const xr = 1 + shop.perks.length;
    checkShopRow(rows()[xr], shop.tool, T('toolName.' + shop.tool.tool), T('toolDesc.' + shop.tool.tool), '', 'shop item');
    checkShopRow(rows()[xr + 1], shop.reroll, T('shop.rerollName'), T('shop.rerollDesc', { n: fx.run.mod_rerolls }), '', 'shop reroll');
    checkShopRow(rows()[xr + 2], shop.remove, T('shop.removeName'), T('shop.removeDesc'), '', 'shop card removal');
    shop.cards.forEach((c, i) => checkShopCard(offers()[i], c, '', 'shop card ' + i));
    // Stamina is full: the refill is marked sold by the server without having been bought.
    eq(fx.run.stamina + '/' + shop.stamina.sold, fx.run.stamina_max + '/true', 'the fixture run has full Stamina');
    checkShopRow(rows()[0], shop.stamina, T('shop.staminaName'), T('shop.staminaDesc'), T('shop.staminaFull'), 'shop Stamina refill');
    shop.perks.forEach((p, i) => checkShopRow(rows()[1 + i], p, T('upgradeName.' + p.id), T('upgradeDesc.' + p.id), '', 'shop upgrade ' + p.id));
    ok(!rootEl().querySelector('.tour-swap') && !rootEl().querySelector('.tour-offer.is-on'), 'no card is chosen yet');
    eq(textOf(findAct('shop-leave')), T('shop.leave'), 'the main button leaves the shop');
    ok(!findAct('start-stop') && !findAct('route-go'), 'nothing to start or choose from inside the shop');
    audit('shop');

    // States the fixtures do not hold (changed by hand from the answer after two purchases).
    const odd = clone(FX.tour_shop_buy_perk);
    odd.run.shop.bought = ['card0'];
    odd.run.shop.cards[1].sold = true;
    odd.run.shop.perks[1].sold = true;
    odd.run.wallet.have = 500;
    await openWithRun(odd, { signedIn: true });
    const s2 = odd.run.shop;
    checkShopCard(offers()[0], s2.cards[0], T('shop.sold'), 'a card bought here');
    checkShopCard(offers()[1], s2.cards[1], T('shop.noRoom'), 'a card no deck card can make room for');
    checkShopCard(offers()[2], s2.cards[2], '', 'a card that can still be bought');
    checkShopRow(rows()[1], s2.perks[0], T('upgradeName.' + s2.perks[0].id), T('upgradeDesc.' + s2.perks[0].id), T('shop.owned'), 'an upgrade the run already owns');
    checkShopRow(rows()[2], s2.perks[1], T('upgradeName.' + s2.perks[1].id), T('upgradeDesc.' + s2.perks[1].id), T('shop.sold'), 'an upgrade that is sold');
    audit('shop with owned and sold items');
    const sentBefore = sentTo('tour_shop_buy').length;
    rootEl().querySelectorAll('[data-tour-act="shop-buy"]').concat(rootEl().querySelectorAll('[data-tour-act="shop-card"]')).filter((b) => b.disabled).forEach((b) => fire(b, 'click'));
    await idle();
    ok(sentTo('tour_shop_buy').length === sentBefore && !rootEl().querySelector('.tour-swap'), 'an item that cannot be bought sends nothing and cannot be chosen');
  });

  await scenario('shop: buy a card through the replace picker, buy an upgrade, leave', async () => {
    const fx = FX.tour_state_shop;
    const shop = fx.run.shop;
    const main = fx.run.deck.main;
    const offers = () => rootEl().querySelectorAll('.tour-offer');
    const rows = () => rootEl().querySelectorAll('.tour-shop-item');
    await openWithRun(fx, { signedIn: true });
    const card = shop.cards[0];
    click('shop-card', { 'data-tour-i': 0 });
    ok(offers()[0].classList.contains('is-on') && findAct('shop-card', { 'data-tour-i': 0 }).getAttribute('aria-pressed') === 'true', 'the tapped card is chosen');
    let swap = rootEl().querySelector('.tour-swap');
    ok(!!swap && has(swap, T('draft.swapOut')) && has(swap, cardName(main[card.suggest])), 'the suggested card to replace is shown');
    const buyCard = findAct('shop-buy-card');
    ok(!!buyCard && has(buyCard, T('shop.buyCard')) && textOf(buyCard.querySelector('.tour-medals-n')) === String(card.price), 'Buy this card names its price');
    eq(sentTo('tour_shop_buy').length, 0, 'choosing a card sends nothing');
    audit('shop with a card chosen');

    click('change');
    const sheet = $id('tour-sheet');
    ok(sheet.shown && has(sheet, T('draft.pickOut')) && has(sheet, T('draft.suggested')), 'the sheet of cards that may be replaced');
    const tiles = () => $id('tour-sheet').querySelectorAll('[data-tour-act="out"]');
    ok(tiles().length > 1 && tiles().every((b) => card.legal.includes(Number(b.getAttribute('data-tour-i')))), 'only cards the shop card may replace are offered');
    eq(Number(tiles()[0].getAttribute('data-tour-i')), card.suggest, 'the suggestion comes first');
    audit('shop replace sheet');
    const otherIdx = Number(tiles()[1].getAttribute('data-tour-i'));
    fire(tiles()[1], 'click');
    swap = rootEl().querySelector('.tour-swap');
    ok(!$id('tour-sheet').shown && has(swap, cardName(main[otherIdx])) && main[otherIdx] !== main[card.suggest], 'another card to replace can be chosen');
    // Back to the suggestion: the fixture answer is the purchase that replaced it.
    click('change');
    fire(tiles()[0], 'click');
    ok(has(rootEl().querySelector('.tour-swap'), cardName(main[card.suggest])), 'and changed back');
    eq(sentTo('tour_shop_buy').length, 0, 'the picker sends nothing');
    const boughtSwap = FX.tour_shop_buy_card.run.swaps[FX.tour_shop_buy_card.run.swaps.length - 1];
    eq(boughtSwap.in + '/' + boughtSwap.index, card.no + '/' + card.suggest, 'the fixture purchase is this card over the suggested position');
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.stop, body.item, body.replace_index]), JSON.stringify([shop.stop, card.item, card.suggest]), 'tour_shop_buy names the shop, the item and the deck position to replace');
      eq(Object.keys(body).sort().join(','), 'item,replace_index,run_id,run_token,stop', 'tour_shop_buy body keys for a card');
      return FX.tour_shop_buy_card;
    });
    click('shop-buy-card');
    tapAgain('shop-buy-card');
    await idle();
    eq(sentTo('tour_shop_buy').length, 1, 'a double tap on Buy this card sends one purchase');
    let now = FX.tour_shop_buy_card.run;
    eq(lastToast(), T('draft.added', { in: cardName(boughtSwap.in), out: cardName(boughtSwap.out) }), 'the swap is announced by card name');
    eq(view(), 'shop', 'still in the shop');
    checkHud(now, 'shop after the card');
    checkShopCard(offers()[0], now.shop.cards[0], T('shop.sold'), 'the bought card');
    checkShopCard(offers()[1], now.shop.cards[1], '', 'another card after the purchase');
    ok(!rootEl().querySelector('.tour-swap') && !rootEl().querySelector('.tour-offer.is-on'), 'the choice is spent');
    audit('shop after the card');
    click('deck');
    ok(has($id('tour-sheet'), T('deck.newBadge')) && !!$id('tour-sheet').querySelector('[data-tour-card="' + card.no + '"]'), 'the deck sheet has the bought card');
    click('sheet-close');

    // A run upgrade: no deck position.
    const perk = now.shop.perks[0];
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.stop, body.item]) + '/' + ('replace_index' in body), JSON.stringify([shop.stop, perk.item]) + '/false', 'an upgrade is bought by item name, with no deck position');
      return FX.tour_shop_buy_perk;
    });
    click('shop-buy', { 'data-tour-item': perk.item });
    tapAgain('shop-buy', { 'data-tour-item': perk.item });
    await idle();
    eq(sentTo('tour_shop_buy').length, 2, 'a double tap on Buy sends one purchase');
    now = FX.tour_shop_buy_perk.run;
    eq(lastToast(), T('shop.bought', { name: T('upgradeName.' + perk.id) }), 'the upgrade is announced by name');
    checkHud(now, 'shop after the upgrade');
    ok(now.perks.includes(perk.id), 'the fixture run now owns the upgrade');
    // 10 Tour Medals left: everything still for sale costs more.
    checkShopRow(rows()[1], now.shop.perks[0], T('upgradeName.' + perk.id), T('upgradeDesc.' + perk.id), T('shop.sold'), 'the bought upgrade');
    checkShopRow(rows()[2], now.shop.perks[1], T('upgradeName.' + now.shop.perks[1].id), T('upgradeDesc.' + now.shop.perks[1].id), T('shop.short'), 'an upgrade that costs more than is left');
    checkShopRow(rows()[0], now.shop.stamina, T('shop.staminaName'), T('shop.staminaDesc'), T('shop.staminaFull'), 'the Stamina refill at full Stamina');
    checkShopCard(offers()[1], now.shop.cards[1], T('shop.short'), 'a card that costs more than is left');
    checkShopCard(offers()[2], now.shop.cards[2], T('shop.short'), 'the Live that costs more than is left');
    audit('shop after the upgrade');

    // Leaving after a purchase is not asked about.
    prepare('tour_shop_leave', (body) => {
      eq(JSON.stringify(body.stop), JSON.stringify(shop.stop), 'tour_shop_leave names the shop');
      eq(Object.keys(body).sort().join(','), 'run_id,run_token,stop', 'tour_shop_leave body keys');
      return FX.tour_shop_leave;
    });
    click('shop-leave');
    tapAgain('shop-leave');
    await idle();
    eq(sentTo('tour_shop_leave').length, 1, 'a double tap on Leave shop sends one request');
    ok(!$id('overlay-tour-confirm')?.classList.contains('open'), 'no question after a purchase');
    const after = FX.tour_shop_leave.run;
    eq(view(), 'route', 'Route');
    ok(textOf($id('tour-start')) === T('route.start') && has(rootEl().querySelector('.tour-stop'), T('venue.dome')) && has(rootEl(), T('stakes.bossEven')), 'the Dome is the stop to play');
    checkMap(after, 'route after the shop', true);
    checkHud(after, 'route after the shop');
    audit('route after the shop');
  });

  await scenario('shop: Stamina refill (answer before the purchase made by hand)', async () => {
    // The fixture is the answer to buying the refill. The state before it: one Stamina less, the price in hand.
    const after = FX.tour_shop_buy_stamina;
    const before = clone(after);
    before.run.stamina = after.run.stamina - 1;
    Object.assign(before.run.wallet, { have: after.run.shop.stamina.price, spent: 0 });
    before.run.shop.bought = [];
    before.run.shop.stamina.sold = false;
    const rows = () => rootEl().querySelectorAll('.tour-shop-item');
    await openWithRun(before);
    eq(view(), 'shop', 'Shop');
    checkHud(before.run, 'shop before the refill');
    checkShopRow(rows()[0], before.run.shop.stamina, T('shop.staminaName'), T('shop.staminaDesc'), '', 'the Stamina refill with a Stamina missing');
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.stop, body.item]) + '/' + ('replace_index' in body), JSON.stringify([before.run.shop.stop, 'stamina']) + '/false', 'the refill is bought by item name, with no deck position');
      return after;
    });
    click('shop-buy', { 'data-tour-item': 'stamina' });
    tapAgain('shop-buy', { 'data-tour-item': 'stamina' });
    await idle();
    eq(sentTo('tour_shop_buy').length, 1, 'a double tap sends one purchase');
    eq(lastToast(), T('shop.boughtStamina'), 'the Stamina is announced');
    checkHud(after.run, 'shop after the refill');
    checkShopRow(rows()[0], after.run.shop.stamina, T('shop.staminaName'), T('shop.staminaDesc'), T('shop.sold'), 'the refill bought here');
    after.run.shop.perks.forEach((p, i) => checkShopRow(rows()[1 + i], p, T('upgradeName.' + p.id), T('upgradeDesc.' + p.id), T('shop.short'), 'upgrade ' + p.id + ' with no Tour Medals left'));
    audit('shop after the refill');
  });

  await scenario('shop: leaving with Tour Medals that could buy something is asked about once', async () => {
    const fx = FX.tour_state_shop;
    await openWithRun(fx, { signedIn: true });
    click('shop-leave');
    const box = $id('overlay-tour-confirm');
    ok(!!box && box.classList.contains('open') && has(box, T('shop.leaveTitle')) && has(box, T('shop.leaveBody')) && has(box, T('shop.stay')) && has(box, T('shop.leave')), 'asks first');
    audit('leave shop confirm');
    click('confirm-no');
    await idle();
    ok(!box.classList.contains('open') && sentTo('tour_shop_leave').length === 0 && view() === 'shop', 'Keep shopping sends nothing');
    click('shop-leave');
    prepare('tour_shop_leave', (body) => {
      eq(JSON.stringify(body.stop), JSON.stringify(fx.run.shop.stop), 'tour_shop_leave names the shop');
      return FX.tour_shop_leave;
    });
    click('confirm-yes');
    await idle();
    ok(sentTo('tour_shop_leave').length === 1 && view() === 'route' && textOf($id('tour-start')) === T('route.start'), 'Leave shop: one request, then the Route with the next stop');
    endScenario();

    // The match of a shop stop cannot be given up (there is none), the Tour can still be ended.
    await openWithRun(fx, { signedIn: true });
    click('menu');
    ok(!findAct('forfeit') && !!findAct('abandon'), 'the shop menu offers End Tour only');
    click('abandon');
    ok(has($id('overlay-tour-confirm'), T('route.abandonConfirmBodyCoins')), 'ending from the shop names the Coins and Tour Medals');
    click('confirm-no');
  });

  await scenario('Intermission: what the map gave, choose a change, reroll, apply, skip', async () => {
    const fx = FX.tour_state_backstage;
    const b = fx.run.backstage;
    await openWithRun(fx, {});
    eq(view(), 'backstage', 'a run between two maps opens on the Intermission');
    ok(has(rootEl(), T('intermission.title')) && has(rootEl(), T('intermission.sub', { n: 1, total: fx.run.legs })), 'title and which map was cleared');
    ok(has(rootEl(), T('intermission.gainMedals', { n: b.medals_delta })) && has(rootEl(), T('intermission.gainStamina')) === (b.stamina_delta > 0), 'what the map gave');
    eq(rootEl().querySelectorAll('.tour-modcard').length, b.offer.length, 'one tile per offered card');
    eq(rootEl().querySelectorAll('.tour-modpick').length, b.offer.reduce((n, row) => n + row.mods.length, 0), 'one button per offered change');
    const modLine = (m) => T('mod.' + m.type, { n: m.value, color: m.color ? T('color.' + (m.color === 'gray' ? 'any' : m.color)) : '' });
    b.offer.forEach((row) => row.mods.forEach((m) => ok(has(rootEl(), modLine(m)), 'the change "' + modLine(m) + '" is named')));
    ok(findAct('mod-apply').disabled && has(rootEl(), T('intermission.hint')), 'nothing can be applied before a choice');
    const relicBtns = () => rootEl().querySelectorAll('.tour-relic-opt');
    eq(relicBtns().length, b.relics.length, 'one button per offered relic');
    ok(b.relics.length > 1 && b.relics.every((id, i) => has(relicBtns()[i], T('relicName.' + id)) && has(relicBtns()[i], T('relicDesc.' + id))), 'each relic is named and described');
    eq(relicBtns().map((x) => x.getAttribute('aria-checked')).join(','), b.relics.map((id, i) => String(i === 0)).join(','), 'the first relic is chosen until another is');
    click('relic-choose', { 'data-tour-i': '1' });
    eq(relicBtns().map((x) => x.getAttribute('aria-checked')).join(','), b.relics.map((id, i) => String(i === 1)).join(','), 'a tapped relic is the chosen one');
    eq(textOf(findAct('mod-reroll')), T('intermission.reroll', { n: b.rerolls }), 'the reroll button says how many are left');
    audit('intermission');

    click('mod-choose', { 'data-tour-i': '1', 'data-tour-j': '0' });
    ok(!findAct('mod-apply').disabled && findAct('mod-choose', { 'data-tour-i': '1', 'data-tour-j': '0' }).getAttribute('aria-pressed') === 'true', 'a chosen change is marked and can be applied');
    eq(sentTo('tour_mod_pick').length, 0, 'choosing sends nothing');

    prepare('tour_mod_reroll', (body) => {
      eq(JSON.stringify(body.leg), JSON.stringify(b.leg), 'tour_mod_reroll names the map');
      return FX.tour_mod_reroll;
    });
    click('mod-reroll');
    await idle();
    const b2 = FX.tour_mod_reroll.run.backstage;
    ok(view() === 'backstage' && findAct('mod-apply').disabled, 'a new offer starts without a choice');
    eq(relicBtns().map((x) => x.getAttribute('aria-checked')).join(','), b2.relics.map((id, i) => String(i === 1)).join(','), 'the chosen relic stays chosen through a reroll');
    eq(textOf(findAct('mod-reroll')), T('intermission.reroll', { n: b2.rerolls }), 'one reroll fewer');
    ok(!has(rootEl(), T('studio.left', { n: b2.again.left })), 'nothing is for sale while a reroll is held');
    b2.offer.forEach((row) => row.mods.forEach((m) => ok(has(rootEl(), modLine(m)), 'after the reroll "' + modLine(m) + '" is named')));
    audit('intermission after a reroll');

    click('mod-choose', { 'data-tour-i': '0', 'data-tour-j': '0' });
    prepare('tour_mod_pick', (body) => {
      eq(JSON.stringify([body.leg, body.card, body.choice, body.relic]), JSON.stringify([b2.leg, 0, 0, 1]), 'tour_mod_pick names the map, the card, the change and the relic');
      return FX.tour_mod_pick;
    });
    click('mod-apply');
    await idle();
    const after = FX.tour_mod_pick.run;
    ok(view() === 'route' && has(rootEl(), T('map.leg', { n: 2, total: after.legs })), 'then the Route of the second map');
    click('deck');
    ok(!!$id('tour-sheet').querySelector('.tour-mod.is-' + after.mods[0].type), 'the changed card carries its badge in the deck list');
    click('sheet-close');
    endScenario();

    await openWithRun(fx, {});
    prepare('tour_mod_pick', (body) => {
      eq(JSON.stringify([body.leg, body.card]), JSON.stringify([b.leg, -1]), 'skipping sends card -1');
      return FX.tour_mod_pick;
    });
    click('mod-skip');
    await idle();
    ok(sentTo('tour_mod_pick').length === 1 && view() === 'route', 'Continue without a change: one request, then the Route');
    endScenario();

    await openWithRun(fx, {});
    click('mod-choose', { 'data-tour-i': '0', 'data-tour-j': '0' });
    prepare('tour_mod_pick', Object.assign({}, FX.fail_pick_invalid, { run: fx.run }));
    click('mod-apply');
    await idle();
    ok(view() === 'backstage' && findAct('mod-apply').disabled, 'a refused change leaves the Intermission open, with nothing chosen');
  });

  await scenario('rerolls for Tour Medals: a shop, a card offer, the Intermission', async () => {
    const free = (fx, where, terms) => { Object.assign(where(fx.run), terms); return fx; };
    // One reroll button: its price, how many are left, why it is free, and when it cannot be used.
    const check = (act, terms, have, where) => {
      const btn = findAct(act);
      if (!ok(!!btn, where + ': the reroll button is there')) return;
      eq(textOf(btn.querySelector('.tour-medals-n')), String(terms.price), where + ': price');
      eq(btn.disabled, terms.left <= 0 || terms.price > have, where + ': usable while one is left and the Medals reach');
      ok(has(rootEl(), T('studio.left', { n: terms.left })), where + ': how many are left');
      eq(has(rootEl(), T('meta.lookFree')), !!terms.look, where + ': free with Second Look is said');
      eq(has(rootEl(), T('meta.tokenFree')), !!terms.token, where + ': free with a Reroll Token is said');
    };
    const spots = [
      ['shop', 'tour_state_shop', 'shop-restock', (r) => r.shop.restock],
      ['draft', 'tour_state_draft', 'draft-reroll', (r) => r.draft.again],
      ['backstage', 'tour_state_backstage', 'mod-reroll', (r) => r.backstage.again],
    ];
    for (const [name, fixture, act, at] of spots) {
      for (const terms of [{ left: 2, price: 30 }, { left: 1, price: 0, look: true }, { left: 1, price: 0, token: true }, { left: 0, price: 30 }, { left: 1, price: 9999 }]) {
        if (name === 'backstage' && (terms.token || !terms.left)) continue;
        const fx = free(clone(FX[fixture]), at, terms);
        fx.run.wallet.have = 100;
        if (name === 'backstage') fx.run.backstage.rerolls = 0;
        await openWithRun(fx, {});
        eq(view(), name, name + ' is open');
        check(act, at(fx.run), 100, name + ' ' + JSON.stringify(terms));
        audit(name + ' reroll');
        endScenario();
      }
    }
    // None held and none for sale: the button says so.
    const out = clone(FX.tour_state_backstage);
    out.run.backstage.rerolls = 0;
    out.run.backstage.again = { left: 0, price: 45 };
    await openWithRun(out, {});
    ok(findAct('mod-reroll').disabled && textOf(findAct('mod-reroll')) === T('intermission.rerollNone'), 'no reroll left at the Intermission');
    endScenario();

    // What each one sends.
    await openWithRun(FX.tour_state_shop, { signedIn: true });
    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act]), JSON.stringify([FX.tour_state_shop.run.shop.stop, 'shop_restock']), 'the restock names the shop');
      return FX.tour_shop_restock;
    });
    click('shop-restock');
    await idle();
    const shelf = FX.tour_shop_restock.run.shop;
    ok(view() === 'shop' && shelf.cards.every((c) => has(rootEl(), cardName(c.no))) && has(rootEl(), T('toolName.' + shelf.tool.tool)), 'the new stock is shown');
    checkHud(FX.tour_shop_restock.run, 'shop after a restock');
    endScenario();
    const dfx = clone(FX.tour_state_draft);
    dfx.run.wallet.have = 100;
    await openWithRun(dfx, {});
    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act]), JSON.stringify([dfx.run.draft.stop, 'draft_reroll']), 'the reroll names the card offer');
      return dfx;
    });
    click('draft-reroll');
    await idle();
    eq(sentTo('tour_stop_act').length, 1, 'one request');
    endScenario();
    const bfx = clone(FX.tour_state_backstage);
    bfx.run.wallet.have = 100;
    bfx.run.backstage.rerolls = 0;
    await openWithRun(bfx, {});
    prepare('tour_mod_reroll', FX.tour_mod_reroll);
    click('mod-reroll');
    await idle();
    eq(sentTo('tour_mod_reroll').length, 1, 'a paid reroll at the Intermission is sent');
  });

  await scenario('shop: buy the item and the reroll; take a card out of the deck', async () => {
    const fx = clone(FX.tour_state_shop);
    fx.run.wallet.have = 500;
    fx.run.wallet.earned = 500 + fx.run.wallet.spent;
    const shop = fx.run.shop;
    await openWithRun(fx, { signedIn: true });
    const after = clone(fx);
    after.run.shop.tool.sold = true;
    after.run.shop.bought = ['tool'];
    after.run.items = [shop.tool.tool];
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.stop, body.item]) + '/' + ('replace_index' in body), JSON.stringify([shop.stop, 'tool']) + '/false', 'the item is bought by item name, with no deck position');
      return after;
    });
    click('shop-buy', { 'data-tour-item': 'tool' });
    await idle();
    ok(view() === 'shop' && has(rootEl().querySelector('.tour-bag'), T('toolName.' + shop.tool.tool)), 'the bought item is in the bag shown with the run');
    audit('shop after buying an item');

    // Removal: the picker lists the Members that can go, then asks once.
    click('shop-buy', { 'data-tour-item': 'remove' });
    await idle();
    const sheet = $id('tour-sheet');
    ok(sheet.shown && has(sheet, T('shop.removePick')), 'the picker for the card to take out opens');
    const picks = sheet.querySelectorAll('[data-tour-act="remove-pick"]');
    eq(picks.length > 0 && picks.length <= shop.remove.removable.length, true, 'it lists removable cards');
    eq(sentTo('tour_shop_buy').length, 1, 'opening the picker sends nothing');
    audit('shop removal picker');
    const idx = Number(picks[0].getAttribute('data-tour-i'));
    ok(shop.remove.removable.includes(idx), 'a tile names a deck position the server allows');
    fire(picks[0], 'click');
    await idle();
    ok($id('overlay-tour-confirm').shown && has($id('overlay-tour-confirm'), T('shop.removeTitle')), 'taking a card out is asked about');
    audit('shop removal question');
    const gone = clone(after);
    gone.run.shop.remove.sold = true;
    gone.run.shop.bought = ['tool', 'remove'];
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.stop, body.item, body.replace_index]), JSON.stringify([shop.stop, 'remove', idx]), 'the removal names the shop and the deck position');
      return gone;
    });
    click('confirm-yes');
    await idle();
    ok(view() === 'shop' && sentTo('tour_shop_buy').length === 2, 'one request, and the shop stays open');
    eq(textOf(rootEl().querySelectorAll('.tour-shop-item')[3 + shop.perks.length].querySelector('.tour-shop-why')), T('shop.sold'), 'the removal is marked sold');
    audit('shop after a removal');
  });

  await scenario('gacha: free roll, take the card, paid roll, leave', async () => {
    const fx = FX.tour_state_gacha;
    await openWithRun(fx, {});
    eq(view(), 'gacha', 'a run on a gacha stop opens there');
    ok(textOf(rootEl().querySelector('.tour-title')) === T('venue.gacha') && has(rootEl(), T('gacha.sub')) && has(rootEl(), T('gacha.hint')), 'title, purpose and hint');
    ok(has(findAct('gacha-roll'), T('gacha.rollFree')) && !findAct('gacha-roll').disabled && !findAct('gacha-take'), 'the first roll is free; nothing to take yet');
    ok(has(rootEl(), T('gacha.left', { n: fx.run.gacha.left })), 'how many rolls are left');
    checkHud(fx.run, 'gacha');
    audit('gacha');

    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act]), JSON.stringify([fx.run.gacha.stop, 'gacha_roll']), 'tour_stop_act names the stop and the roll');
      eq(Object.keys(body).sort().join(','), 'act,run_id,run_token,stop', 'a roll sends nothing else');
      return FX.tour_gacha_roll;
    });
    click('gacha-roll');
    await idle();
    const g = FX.tour_gacha_roll.run.gacha;
    ok(view() === 'gacha' && has(rootEl(), T('tier.' + g.card.tier)) && has(rootEl().querySelector('.tour-gacha-card'), cardName(g.card.no)), 'the rolled card and its rarity are shown');
    ok(has(findAct('gacha-roll'), T('gacha.rollAgain')) && textOf(findAct('gacha-roll').querySelector('.tour-medals-n')) === String(g.price), 'the next roll shows its price');
    eq(findAct('gacha-roll').disabled, g.price > FX.tour_gacha_roll.run.wallet.have, 'and can be bought exactly when the Medals are there');
    ok(has(rootEl().querySelector('.tour-swap'), cardName(FX.tour_gacha_roll.run.deck.main[g.card.suggest])), 'the suggested card to replace is shown');
    audit('gacha with a card');

    // Leaving with the card on the table is asked about.
    click('stop-leave');
    ok($id('overlay-tour-confirm').shown && has($id('overlay-tour-confirm'), T('gacha.leaveTitle')), 'leaving a rolled card is asked about');
    eq(sentTo('tour_shop_leave').length, 0, 'nothing sent yet');
    audit('gacha leave question');
    click('confirm-no');

    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act, body.replace_index]), JSON.stringify([g.stop, 'gacha_take', g.card.suggest]), 'taking names the stop and the deck position to replace');
      return FX.tour_gacha_take;
    });
    click('gacha-take');
    await idle();
    ok(view() === 'gacha' && !findAct('gacha-take') && has(rootEl(), T('gacha.again')), 'after taking, the stop is still open for another roll');
    ok(lastToast() === T('draft.added', { in: cardName(g.card.no), out: cardName(FX.tour_gacha_roll.run.deck.main[g.card.suggest]) }), 'the swap is said once');
    audit('gacha after taking');

    prepare('tour_shop_leave', (body) => {
      eq(JSON.stringify(body.stop), JSON.stringify(g.stop), 'leaving names the stop');
      return FX.tour_state_workshop;
    });
    click('stop-leave');
    await idle();
    eq(view(), 'workshop', 'the next stop of this short map is the workshop');
    endScenario();

    // No rolls left, and a roll the run cannot pay for.
    const dry = clone(FX.tour_gacha_take);
    dry.run.gacha.left = 0;
    await openWithRun(dry, {});
    ok(findAct('gacha-roll').disabled && has(rootEl(), T('gacha.none')), 'with no roll left the button is off and says so');
    endScenario();
    const poor = clone(FX.tour_gacha_take);
    poor.run.wallet.have = 0;
    await openWithRun(poor, {});
    ok(findAct('gacha-roll').disabled, 'a roll that costs more than the run has is off');
    endScenario();
    await openWithRun(fx, {});
    prepare('tour_stop_act', Object.assign({}, FX.fail_medals_short, { run: fx.run }));
    click('gacha-roll');
    await idle();
    ok(view() === 'gacha' && lastToast() === T('error.medalsShort'), 'a refused roll says why and stays');
  });

  await scenario('workshop: choose a card, choose a change, buy, leave', async () => {
    const fx = FX.tour_state_workshop;
    const w = fx.run.workshop;
    await openWithRun(fx, {});
    eq(view(), 'workshop', 'a run on a workshop stop opens there');
    ok(textOf(rootEl().querySelector('.tour-title')) === T('venue.workshop') && has(rootEl(), T('workshop.sub')) && has(rootEl(), T('workshop.left', { n: w.left })), 'title, purpose and how many changes are left');
    eq(rootEl().querySelectorAll('[data-tour-act="work-card"]').length, w.cards.length, 'one tile per card that can be changed');
    ok(findAct('work-buy').disabled && !rootEl().querySelector('.tour-workpanel'), 'nothing to buy before a card is chosen');
    checkHud(fx.run, 'workshop');
    audit('workshop');

    click('work-card', { 'data-tour-i': '0' });
    const row = w.cards[0];
    const modLine = (m) => T('mod.' + m.type, { n: m.value, color: m.color ? T('color.' + (m.color === 'gray' ? 'any' : m.color)) : '' });
    const picks = rootEl().querySelectorAll('[data-tour-act="work-choose"]');
    eq(picks.length, row.mods.length, 'one button per change of the chosen card');
    row.mods.forEach((m, j) => {
      ok(has(picks[j], modLine(m)) && textOf(picks[j].querySelector('.tour-medals-n')) === String(m.price), 'the change "' + modLine(m) + '" is named with its price');
      eq(picks[j].disabled, m.price > fx.run.wallet.have, 'and can be chosen exactly when the Medals are there');
    });
    ok(findAct('work-buy').disabled, 'a card alone cannot be bought');
    audit('workshop with a card chosen');
    click('work-choose', { 'data-tour-i': '0' });
    ok(!findAct('work-buy').disabled && findAct('work-choose', { 'data-tour-i': '0' }).getAttribute('aria-pressed') === 'true', 'a chosen change is marked and can be bought');
    eq(sentTo('tour_stop_act').length, 0, 'choosing sends nothing');

    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act, body.card, body.choice]), JSON.stringify([w.stop, 'workshop', row.index, 0]), 'the purchase names the stop, the deck position and the change');
      eq(Object.keys(body).sort().join(','), 'act,card,choice,run_id,run_token,stop', 'workshop body keys');
      return FX.tour_workshop_buy;
    });
    click('work-buy');
    await idle();
    const after = FX.tour_workshop_buy.run;
    ok(view() === 'workshop' && has(rootEl(), T('workshop.left', { n: after.workshop.left })) && findAct('work-buy').disabled, 'one change fewer, and nothing chosen');
    eq(lastToast(), T('intermission.applied', { card: cardName(row.no), change: modLine(row.mods[0]) }), 'the change is said once');
    ok(rootEl().querySelectorAll('[data-tour-act="work-card"]').some((el) => !!el.querySelector('.tour-mod.is-' + after.mods[0].type)), 'the changed card carries its badge');
    audit('workshop after a purchase');

    const done = clone(FX.tour_workshop_buy);
    done.run.workshop.left = 0;
    await openWithRun(done, {});
    ok(has(rootEl(), T('workshop.none')) && !findAct('work-card') && findAct('work-buy').disabled, 'with no change left the cards are gone and the stop says so');
    prepare('tour_shop_leave', FX.tour_state_event);
    click('stop-leave');
    await idle();
    eq(sentTo('tour_shop_leave').length + '/' + view(), '1/event', 'leaving is one request; the next stop of this map is the event');
  });

  await scenario('studio: three skills, see three others, teach one to a Member, the deck names it, leave', async () => {
    const fx = FX.tour_state_studio;
    const st = fx.run.studio;
    await openWithRun(fx, {});
    eq(view(), 'studio', 'a run on a studio stop opens there');
    ok(textOf(rootEl().querySelector('.tour-title')) === T('venue.studio') && has(rootEl(), T('studio.sub')) && has(rootEl(), T('studio.hint')) && has(rootEl(), T('studio.left', { n: st.left })), 'title, purpose, what to do and how many rerolls are left');
    const shown = (offer, where) => {
      const picks = rootEl().querySelectorAll('[data-tour-act="studio-skill"]');
      eq(picks.length, offer.length, where + ': one button per skill');
      offer.forEach((o, j) => {
        ok(has(picks[j], skillLine(o.src, o.line)) && has(picks[j], T('tier.' + o.tier)) && textOf(picks[j].querySelector('.tour-medals-n')) === String(o.price), where + ': skill ' + o.id + ' shows its card text, rarity and price');
        eq(picks[j].disabled, o.price > fx.run.wallet.have, where + ': and can be chosen exactly when the Medals are there');
      });
    };
    shown(st.offer, 'studio');
    eq(rootEl().querySelectorAll('[data-tour-act="studio-card"]').length, st.cards.length, 'one tile per Member that can learn a skill');
    ok(findAct('studio-buy').disabled, 'nothing to teach before a skill and a Member are chosen');
    ok(textOf(findAct('studio-roll')) === T('studio.reroll', { n: st.price }) && !findAct('studio-roll').disabled, 'seeing three others names its price');
    checkHud(fx.run, 'studio');
    audit('studio');
    click('studio-skill', { 'data-tour-i': '0' });
    ok(findAct('studio-buy').disabled && findAct('studio-skill', { 'data-tour-i': '0' }).getAttribute('aria-pressed') === 'true', 'a skill alone cannot be taught');
    click('studio-card', { 'data-tour-i': '0' });
    ok(!findAct('studio-buy').disabled && findAct('studio-card', { 'data-tour-i': '0' }).getAttribute('aria-pressed') === 'true', 'a skill and a Member can');
    eq(sentTo('tour_stop_act').length, 0, 'choosing sends nothing');
    audit('studio with a skill and a Member chosen');

    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act]), JSON.stringify([st.stop, 'studio_roll']), 'the reroll names the stop');
      eq(Object.keys(body).sort().join(','), 'act,run_id,run_token,stop', 'studio reroll body keys');
      return FX.tour_studio_roll;
    });
    click('studio-roll');
    await idle();
    const rolled = FX.tour_studio_roll.run.studio;
    ok(view() === 'studio' && has(rootEl(), T('studio.left', { n: rolled.left })) && findAct('studio-buy').disabled, 'three other skills, one reroll fewer, nothing chosen');
    shown(rolled.offer, 'studio after a reroll');

    click('studio-skill', { 'data-tour-i': '0' });
    click('studio-card', { 'data-tour-i': '0' });
    const row = rolled.cards[0];
    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act, body.card, body.choice]), JSON.stringify([st.stop, 'studio_take', row.index, 0]), 'the purchase names the stop, the deck position and the skill');
      eq(Object.keys(body).sort().join(','), 'act,card,choice,run_id,run_token,stop', 'studio purchase body keys');
      return FX.tour_studio_take;
    });
    click('studio-buy');
    tapAgain('studio-buy');
    await idle();
    eq(sentTo('tour_stop_act').length, 2, 'a double tap teaches once');
    ok(view() === 'studio' && has(rootEl(), T('studio.done')) && !findAct('studio-skill') && !findAct('studio-card') && findAct('studio-buy').disabled && findAct('studio-roll').disabled, 'after teaching the studio is done');
    eq(lastToast(), T('studio.learned', { card: cardName(row.no) }), 'the Member is named once');
    audit('studio after teaching');

    prepare('tour_shop_leave', FX.tour_studio_leave);
    click('stop-leave');
    await idle();
    eq(sentTo('tour_shop_leave').length + '/' + view(), '1/route', 'leaving is one request; the way on is chosen next');
    endScenario();

    // The next match: the deck sheet names the learned skill under the Member's tile.
    const next = FX.tour_state_skill;
    const m = next.run.mods[0];
    await openWithRun(next, {});
    click('deck');
    const sheet = $id('tour-sheet');
    ok(has(sheet, T('studio.deckTitle')) && has(sheet.querySelector('.tour-skilllist'), cardName(m.no)) && has(sheet.querySelector('.tour-skilllist'), skillLine(m.src, m.line)), 'the deck sheet lists the learned skill with its Member and its text');
    ok(!!sheet.querySelector('.tour-mod.is-skill') && sheet.querySelector('.tour-mods').getAttribute('aria-label') === T('intermission.modsAria', { list: T('mod.skill') }), 'the Member tile carries the skill badge, read out as a learned skill');
    audit('deck sheet with a learned skill');
  });

  await scenario('event: two options, one chosen, what it gave', async () => {
    const fx = FX.tour_state_event;
    const ev = fx.run.event;
    await openWithRun(fx, {});
    eq(view(), 'event', 'a run on an event stop opens there');
    ok(textOf(rootEl().querySelector('.tour-title')) === T('venue.event') && has(rootEl(), T('eventTitle.' + ev.id)) && has(rootEl(), T('eventText.' + ev.id)), 'the event is named and told');
    const opts = rootEl().querySelectorAll('.tour-event-opt');
    eq(opts.length, 2, 'two options');
    const vars = (o) => ({ n: o.n, prize: o.prize, item: o.item ? T('toolName.' + o.item) : '', card: o.card ? cardName(o.card) : '',
      relic: o.relic ? T('relicName.' + o.relic) : '', curse: o.curse ? T('curseName.' + o.curse) : '' });
    ok(has(opts[0], T('eventA.' + ev.id, vars(ev.options[0]))) && has(opts[1], T('eventB.' + ev.id, vars(ev.options[1]))), 'each option says what it does');
    ok(!findAct('stop-leave') && !findAct('start-stop'), 'an event is left by choosing');
    checkHud(fx.run, 'event');
    audit('event');

    prepare('tour_stop_act', (body) => {
      eq(JSON.stringify([body.stop, body.act, body.choice]), JSON.stringify([ev.stop, 'event', 0]), 'the choice names the stop and the option');
      eq(Object.keys(body).sort().join(','), 'act,choice,run_id,run_token,stop', 'event body keys');
      return FX.tour_event_pick;
    });
    click('event-pick', { 'data-tour-i': '0' });
    await idle();
    const lr = FX.tour_event_pick.run.last_result;
    eq(view(), 'route', 'then the Route');
    ok(world.toasts.length === 1 && has({ textContent: lastToast() }, T('event.lostStamina')) && has({ textContent: lastToast() }, cardName(lr.gain.card)), 'what the event did is said once (' + lastToast() + ')');
    audit('route after an event');
    endScenario();

    // An option that cannot be taken, and each event in turn.
    for (const id of EVENTS) {
      const odd = clone(fx);
      odd.run.event.id = id;
      odd.run.event.options[0] = { id: 'a', can: false, card: id === 'clearout' ? fx.run.deck.main[0] : '', item: id === 'vendor' ? 'late_arrival' : '', n: 40, prize: 100 };
      odd.run.event.options[1] = { id: 'b', can: true, card: '', item: '', n: 20, prize: 0 };
      await openWithRun(odd, {});
      ok(has(rootEl(), T('eventTitle.' + id)) && findAct('event-pick', { 'data-tour-i': '0' }).disabled && !findAct('event-pick', { 'data-tour-i': '1' }).disabled, id + ': an option that cannot be taken is off');
      ok(has(rootEl(), T('event.cannot')), id + ': and says so');
      audit('event ' + id);
      endScenario();
    }
  });

  await scenario('relics, a curse, Spotlight and the unit bonus: a promoter, then the Route', async () => {
    const fx = FX.tour_state_promoter;
    const ev = fx.run.event;
    const o = ev.options[0];
    await openWithRun(fx, {});
    eq(view(), 'event', 'the run opens on the promoter');
    ok(RELICS.includes(o.relic) && CURSES.includes(o.curse) && o.can, 'the first option carries a relic and a curse');
    const opt = rootEl().querySelectorAll('.tour-event-opt')[0];
    ok(has(opt, T('eventA.promoter', { relic: T('relicName.' + o.relic), curse: T('curseName.' + o.curse) })) && has(opt, T('relicDesc.' + o.relic)) && has(opt, T('curseDesc.' + o.curse)) && has(opt, T('relics.curseEnds')),
      'the option names the relic and the curse and says what each does');
    checkHud(fx.run, 'promoter');
    audit('promoter');
    prepare('tour_stop_act', FX.tour_promoter_pick);
    click('event-pick', { 'data-tour-i': '0' });
    await idle();
    const toast = { textContent: lastToast() };
    ok(has(toast, T('relics.got', { name: T('relicName.' + o.relic) })) && has(toast, T('relics.cursed', { name: T('curseName.' + o.curse) })), 'what the promoter gave is said (' + lastToast() + ')');
    endScenario();

    const fx2 = FX.tour_state_relics;
    await openWithRun(fx2, {});
    eq(view(), 'route', 'the run with relics opens on the Route');
    ok(fx2.run.relics.length === 2 && fx2.run.curses.length === 1 && fx2.run.spotlight.levels.length === 2 && fx2.run.sets.tier === 1, 'the fixture has relics, a curse, Spotlight levels and a unit bonus');
    checkHud(fx2.run, 'route with relics');
    click('tip', { 'data-tour-tip': T('relicDesc.' + fx2.run.relics[0]) });
    eq(lastToast(), T('relicDesc.' + fx2.run.relics[0]), 'tapping a relic says what it does');
    audit('route with relics');
    endScenario();

    // One shot: the headliner stop says that a loss ends the Tour.
    const boss = JSON.parse(JSON.stringify(FX.tour_state_boss_retry));
    await openWithRun(boss, {});
    ok(has(rootEl(), T('stakes.bossRetry')) && !has(rootEl(), T('stakes.bossNoRetry')), 'a headliner can be tried again');
    endScenario();
    boss.run.spotlight = { levels: ['no_retry'], pct: 25 };
    await openWithRun(boss, {});
    ok(has(rootEl(), T('stakes.bossNoRetry')) && !has(rootEl(), T('stakes.bossRetry')), 'with One shot the stop says a loss ends the Tour');
  });

  await scenario('items: set one against the opponent, take it back; elite prize', async () => {
    const fx = FX.tour_state_items;
    await openWithRun(fx, {});
    eq(view(), 'route', 'a match stop is on the Route');
    const st = fx.run.stops[fx.run.stop];
    eq(st.kind, 'elite', 'the fixture stands before an elite match');
    ok(has(rootEl(), T('kind.elite')), 'the elite match is named');
    ok(has(rootEl(), T('stakes.elite')), 'the elite match names its stakes');
    ok(has(rootEl(), T('reward.elitePrize', { name: T('toolName.' + st.elite.item) })), 'the elite match names its prize');
    const panel = rootEl().querySelector('.tour-tools');
    ok(!!panel && has(panel, T('items.title')) && has(panel, T('items.sub')), 'the items panel is shown before the match');
    const id = fx.run.items[0];
    const btn = findAct('item-toggle', { 'data-tour-item': id });
    ok(!!btn && btn.getAttribute('aria-pressed') === 'false' && has(btn, T('toolName.' + id)) && has(btn, T('toolDesc.' + id)) && has(btn, T('items.use')), 'an item is named, described and off');
    audit('route with items');

    prepare('tour_item_use', (body) => {
      eq(JSON.stringify([body.stop, body.item]), JSON.stringify([fx.run.stop, id]), 'tour_item_use names the stop and the item');
      eq(Object.keys(body).sort().join(','), 'item,run_id,run_token,stop', 'tour_item_use body keys');
      return FX.tour_item_use;
    });
    click('item-toggle', { 'data-tour-item': id });
    await idle();
    const on = findAct('item-toggle', { 'data-tour-item': id });
    ok(view() === 'route' && on.getAttribute('aria-pressed') === 'true' && has(on, T('items.on')), 'the item is set against this opponent');
    ok(!!findAct('start-stop') && !findAct('start-stop').disabled, 'the match can still be started');
    audit('route with an item set');
    prepare('tour_item_use', fx);
    click('item-toggle', { 'data-tour-item': id });
    await idle();
    eq(findAct('item-toggle', { 'data-tour-item': id }).getAttribute('aria-pressed'), 'false', 'a second tap takes it back');
    endScenario();

    // After the win: the draft, and the prize is in the bag.
    const won = FX.tour_state_elite_won;
    await openWithRun(won, {});
    eq(view(), 'draft', 'a won elite match is followed by the draft');
    ok(won.run.items.includes(won.run.last_result.gain.item), 'the prize is among the items of the run');
    audit('draft after an elite win');
  });

  await scenario('tour_shop_buy and tour_shop_leave failures', async () => {
    const fx = FX.tour_state_shop;
    for (const [fxName, msg] of [['fail_item_invalid', 'error.itemInvalid'], ['fail_medals_short', 'error.medalsShort']]) {
      await openWithRun(fx, { signedIn: true });
      prepare('tour_shop_buy', FX[fxName]);
      click('shop-buy', { 'data-tour-item': 'perk1' });
      await idle();
      eq(lastToast(), T(msg), fxName + ': message');
      eq(view(), 'shop', fxName + ': the shop stays');
      // The answer carries the run as it stands: the screen is drawn from it.
      checkHud(FX[fxName].run, fxName);
      eq(textOf(rootEl().querySelectorAll('.tour-shop-item')[2].querySelector('.tour-shop-why')), T('shop.short'), fxName + ': the item now says why it cannot be bought');
      audit(fxName);
      endScenario();
    }
    // A card with a deck position the server refuses (answer made by hand from the shop as it stands).
    await openWithRun(fx, { signedIn: true });
    click('shop-card', { 'data-tour-i': 1 });
    click('change');
    const tile = $id('tour-sheet').querySelectorAll('[data-tour-act="out"]')[2];
    const idx = Number(tile.getAttribute('data-tour-i'));
    fire(tile, 'click');
    prepare('tour_shop_buy', (body) => {
      eq(JSON.stringify([body.item, body.replace_index]), JSON.stringify([fx.run.shop.cards[1].item, idx]), 'the deck position chosen in the picker is the one sent');
      ok(idx !== fx.run.shop.cards[1].suggest, 'and it is not the suggestion');
      return { success: false, code: 'replace_invalid', run: clone(fx.run) };
    });
    click('shop-buy-card');
    await idle();
    eq(lastToast(), T('error.replaceInvalid'), 'replace_invalid: message');
    ok(view() === 'shop' && !rootEl().querySelector('.tour-swap') && !rootEl().querySelector('.tour-offer.is-on'), 'replace_invalid: the refused choice is cleared');
    ok(!findAct('shop-card', { 'data-tour-i': 1 }).disabled, 'replace_invalid: the card can be chosen again');
    audit('replace_invalid in the shop');
    endScenario();

    for (const [status, msg] of [[429, 'error.busy'], [503, 'error.network']]) {
      await openWithRun(fx, { signedIn: true });
      prepare('tour_shop_buy', { httpError: status });
      click('shop-buy', { 'data-tour-item': 'perk0' });
      await idle();
      ok(lastToast() === T(msg) && view() === 'shop' && !findAct('shop-buy', { 'data-tour-item': 'perk0' }).disabled, 'buying, HTTP ' + status + ': message, the shop stays usable');
      endScenario();
    }
    // The run has moved on elsewhere (another tab left the shop): the answer's run decides the screen.
    await openWithRun(FX.tour_shop_buy_perk, { signedIn: true });
    prepare('tour_shop_leave', { success: false, code: 'stage_mismatch', run: clone(FX.tour_shop_leave.run) });
    click('shop-leave');
    await idle();
    ok(lastToast() === T('error.stageMismatch') && view() === 'route' && textOf($id('tour-start')) === T('route.start'), 'leaving, stage_mismatch: message, then the Route of the run in the answer');
    endScenario();
    await openWithRun(FX.tour_shop_buy_perk, { signedIn: true });
    prepare('tour_shop_leave', { httpError: 503 });
    click('shop-leave');
    await idle();
    ok(lastToast() === T('error.network') && view() === 'shop' && !findAct('shop-leave').disabled, 'leaving, no answer: message, the shop stays usable');
    endScenario();
    await openWithRun(fx, { signedIn: true });
    prepare('tour_shop_buy', FX.fail_run_not_found);
    click('shop-buy', { 'data-tour-item': 'perk0' });
    await idle();
    ok(lastToast() === T('error.runMissing') && view() === 'home' && storedPointer() === null, 'run_not_found: message, Home, run forgotten');
  });

  await scenario('Tour Medals on the Summary (kept, nothing kept, another account); the way to Upgrades', async () => {
    const paid = FX.tour_state_cleared;
    // Paid, but the run kept nothing (answers changed by hand).
    const none = clone(paid);
    Object.assign(none.run.bank, { amount: 0, granted: 0, balance: 1000 });
    await openWithRun(none, { signedIn: true });
    ok(has(rootEl(), T('summary.medalsNone')) && has(rootEl(), T('summary.medalsBalance', { n: 1000 })) && !has(rootEl(), T('summary.medalsPaid', { n: 0 })), 'nothing kept: said so, with the account total');
    ok(!!findAct('to-meta'), 'Tour Medals on the account: the way to Upgrades is offered');
    audit('summary with no Medals kept');
    const empty = clone(paid);
    Object.assign(empty.run.bank, { amount: 0, granted: 0, balance: 0 });
    await openWithRun(empty, { signedIn: true });
    ok(has(rootEl(), T('summary.medalsNone')) && has(rootEl(), T('summary.medalsBalance', { n: 0 })) && !findAct('to-meta'), 'no Tour Medals at all: no way to Upgrades');
    audit('summary with no Medals at all');
    // A Tour started on another account: its Medals are not this player's.
    const theirs = clone(paid);
    theirs.run.mine = false;
    await openWithRun(theirs, { signedIn: true });
    ok(rootEl().querySelectorAll('.tour-medals-main').length === 0 && !has(rootEl(), T('summary.medalsBalance', { n: paid.run.bank.balance })) && !findAct('to-meta'), 'another account: no Medal amounts, no way to Upgrades');
    // A signed-in Tour looked at while signed out: nothing to spend from here.
    await openWithRun(paid, { signedIn: false });
    ok(has(rootEl(), T('summary.medalsPaid', { n: paid.run.bank.granted })) && !findAct('to-meta'), 'signed out: the amounts of the Tour, no way to Upgrades');

    // From the Summary to Upgrades and back.
    await openWithRun(paid, { signedIn: true });
    prepare('tour_meta', FX.tour_meta);
    click('to-meta');
    await idle();
    eq(view(), 'meta', 'Upgrades');
    eq(FX.tour_meta.meta.balance, paid.run.bank.balance, 'the fixtures agree on the account total');
    checkMeta(FX.tour_meta.meta, 'upgrades from the Summary');
    ok(storedPointer() !== null && TM()._debug.run.run_id === paid.run.run_id, 'the finished run is kept while Upgrades is open');
    click('meta-back');
    ok(view() === 'summary' && has(rootEl(), T('summary.clearedTitle')), 'Back returns to the Summary');
  });

  await scenario('Upgrades: list, buy, top level reached elsewhere, not enough Tour Medals', async () => {
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    eq(textOf(findAct('to-meta')), T('home.upgrades'), 'Home offers Upgrades to a signed-in player');
    prepare('tour_meta', (body) => {
      eq(JSON.stringify(body), '{}', 'asking for the list sends an empty body');
      return FX.tour_meta;
    });
    click('to-meta');
    ok(view() === 'meta' && textOf(rootEl().querySelector('.tour-title')) === T('meta.title') && has(rootEl(), T('common.loading')), 'Upgrades opens at once and says it is loading');
    audit('upgrades loading');
    await idle();
    ok(!has(rootEl(), T('common.loading')) && has(rootEl(), T('meta.sub')) && has(rootEl(), T('meta.balance')), 'the list is shown');
    checkMeta(FX.tour_meta.meta, 'upgrades');
    eq(world.toasts.length, 0, 'no message');
    audit('upgrades');

    prepare('tour_meta', (body) => {
      eq(JSON.stringify(body), '{"buy":"stamina"}', 'buying sends the upgrade id as "buy" and nothing else');
      return FX.tour_meta_buy;
    });
    click('meta-buy', { 'data-tour-item': 'stamina' });
    tapAgain('meta-buy', { 'data-tour-item': 'stamina' });
    await idle();
    eq(sentTo('tour_meta').filter((l) => 'buy' in l.body).length, 1, 'a double tap on Buy sends one purchase');
    eq(lastToast(), T('meta.bought', { name: T('upgradeName.stamina') }), 'the purchase is announced by name');
    checkMeta(FX.tour_meta_buy.meta, 'upgrades after buying');
    ok(FX.tour_meta_buy.meta.upgrades.some((u) => u.cost === null), 'the fixture has an upgrade at its top level');
    audit('upgrades after buying');
    click('meta-back');
    eq(view(), 'home', 'Back returns to the first screen');
    endScenario();

    // The upgrade reached its top level elsewhere (another tab): the answer still carries the list.
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    prepare('tour_meta', FX.tour_meta);
    click('to-meta');
    await idle();
    prepare('tour_meta', FX.fail_upgrade_maxed);
    click('meta-buy', { 'data-tour-item': 'stamina' });
    await idle();
    eq(lastToast(), T('error.upgradeMaxed'), 'upgrade_maxed: message');
    eq(view(), 'meta', 'upgrade_maxed: Upgrades stays');
    checkMeta(FX.fail_upgrade_maxed.meta, 'upgrades after upgrade_maxed');
    audit('upgrades after upgrade_maxed');

    // Not enough Tour Medals after all (answer made by hand: the fixture list with a smaller total).
    const poor = { success: false, code: 'medals_short', meta: clone(FX.tour_meta.meta) };
    poor.meta.balance = 120;
    prepare('tour_meta', poor);
    click('meta-buy', { 'data-tour-item': 'advance' });
    await idle();
    eq(lastToast(), T('error.medalsShort'), 'medals_short: message');
    checkMeta(poor.meta, 'upgrades after medals_short');
    ok(poor.meta.upgrades.some((u) => u.cost > 120) && poor.meta.upgrades.some((u) => u.cost !== null && u.cost <= 120), 'that list has an upgrade that can be afforded and one that cannot');
    audit('upgrades after medals_short');
    const asked = sentTo('tour_meta').length;
    fire(rootEl().querySelectorAll('[data-tour-act="meta-buy"]').find((b) => b.disabled), 'click');
    await idle();
    eq(sentTo('tour_meta').length, asked, 'an upgrade that costs too much sends nothing');

    for (const [answer, msg, what] of [[{ httpError: 503 }, 'error.network', 'no answer'], [{ httpError: 429 }, 'error.busy', 'HTTP 429'],
      [{ success: false, code: 'upgrade_invalid', meta: clone(poor.meta) }, 'error.generic', 'upgrade_invalid']]) {
      prepare('tour_meta', answer);
      click('meta-buy', { 'data-tour-item': 'advance' });
      await idle();
      ok(lastToast() === T(msg) && view() === 'meta', 'buying, ' + what + ': message, Upgrades stays');
      checkMeta(poor.meta, 'upgrades after ' + what);
    }
  });

  await scenario('Upgrades: sign-in needed, list cannot be loaded', async () => {
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    prepare('tour_meta', FX.fail_sign_in_required);
    click('to-meta');
    await idle();
    const note = rootEl().querySelector('.tour-note');
    ok(view() === 'meta' && !!note && textOf(note) === T('meta.signIn'), 'sign_in_required: the screen says to sign in');
    ok(rootEl().querySelectorAll('.tour-upgrade').length === 0 && !findAct('meta-buy') && !findAct('meta-retry') && !rootEl().querySelector('.tour-wallet'), 'sign_in_required: no list, no total, nothing to buy');
    audit('upgrades, sign-in needed');
    click('meta-back');
    eq(view(), 'home', 'Back returns to the first screen');

    // The login ran out between the list and a purchase.
    prepare('tour_meta', FX.tour_meta);
    click('to-meta');
    await idle();
    prepare('tour_meta', FX.fail_sign_in_required);
    click('meta-buy', { 'data-tour-item': 'advance' });
    await idle();
    ok(view() === 'meta' && has(rootEl(), T('meta.signIn')) && rootEl().querySelectorAll('.tour-upgrade').length === 0, 'sign_in_required on a purchase: the list gives way to the sign-in note');
    audit('upgrades, sign-in needed on a purchase');
    click('meta-back');

    // The list cannot be loaded.
    prepare('tour_meta', { httpError: 503 });
    click('to-meta');
    await idle();
    ok(view() === 'meta' && has(rootEl(), T('error.network')) && textOf(findAct('meta-retry')) === T('common.retry') && rootEl().querySelectorAll('.tour-upgrade').length === 0, 'no answer: says so, with Try again');
    audit('upgrades, no answer');
    prepare('tour_meta', FX.fail_tour_unavailable);
    click('meta-retry');
    await idle();
    ok(has(rootEl(), T('error.tourUnavailable')) && !!findAct('meta-retry'), 'tour_unavailable: says so');
    prepare('tour_meta', { httpError: 429 });
    click('meta-retry');
    await idle();
    ok(has(rootEl(), T('error.busy')) && !!findAct('meta-retry'), 'HTTP 429: says so');
    prepare('tour_meta', FX.tour_meta);
    click('meta-retry');
    await idle();
    checkMeta(FX.tour_meta.meta, 'upgrades after Try again');
    eq(world.toasts.length, 0, 'the screen itself said what was wrong: no extra message');
    audit('upgrades after Try again');
  });

  await scenario('Past Tours: list, one Tour in full, back, sign-in needed, cannot be loaded', async () => {
    const list = FX.tour_archive;
    const one = FX.tour_archive_one;
    const e = one.entry;
    eq(list.archive.length, 1, 'the fixture account keeps one Tour');
    eq(list.archive[0].run_id, e.run_id, 'the fixtures are about the same Tour');
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    eq(textOf(findAct('to-archive')), T('archive.title'), 'Home offers Past Tours to a signed-in player');
    prepare('tour_archive', (body) => {
      eq(JSON.stringify(body), '{}', 'asking for the list sends an empty body');
      return list;
    });
    click('to-archive');
    ok(view() === 'archive' && textOf(rootEl().querySelector('.tour-title')) === T('archive.title') && has(rootEl(), T('common.loading')), 'Past Tours opens at once and says it is loading');
    await idle();
    const rows = rootEl().querySelectorAll('.tour-arch-row');
    eq(rows.length, 1, 'one row per kept Tour');
    ok(has(rows[0], T('archive.rowLine', { won: list.archive[0].won, lost: list.archive[0].lost, n: list.archive[0].legs })), 'the row says how the Tour went');
    audit('past tours list');
    prepare('tour_archive', (body) => {
      eq(JSON.stringify(body), JSON.stringify({ run: e.run_id }), 'opening one sends its id only');
      return one;
    });
    click('arch-open', { 'data-tour-run': e.run_id });
    eq(view(), 'archive-one', 'one Tour opens');
    await idle();
    const root = rootEl();
    for (const key of ['archive.won', 'archive.lost', 'archive.turns', 'archive.medalsEarned', 'archive.medalsSpent', 'archive.swapped', 'archive.changed', 'archive.matches', 'archive.deck']) {
      ok(has(root, T(key)), 'one Tour shows: ' + key);
    }
    const deckBox = root.querySelector('.tour-arch-deck');
    const shown = [...deckBox.querySelectorAll('.tour-cardbtn')].reduce((n, b) => {
      const c = b.querySelector('.tour-count');
      return n + (c ? Number(textOf(c).replace(/\D/g, '')) : 1);
    }, 0);
    eq(shown, e.deck.main.length, 'every card of the final deck is shown');
    eq(root.querySelectorAll('.tour-arch-kind').length, e.results.length, 'one line per match');
    eq(root.querySelectorAll('.is-won').length, e.results.filter((r) => r.won).length, 'won matches are marked');
    for (const id of e.relics) ok(has(root, T('relicName.' + id)), 'relic shown: ' + id);
    ok(has(root, e.seed_display), 'the code of the Tour is shown');
    ok(TM()._debug.run === null, 'looking at a past Tour does not become the current run');
    audit('one past tour');
    click('arch-list');
    ok(view() === 'archive' && rootEl().querySelectorAll('.tour-arch-row').length === 1, 'Back returns to the list without asking again');
    click('arch-back');
    eq(view(), 'home', 'Back from the list returns Home');
    endScenario();

    // Nothing kept yet.
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    prepare('tour_archive', { success: true, archive: [] });
    click('to-archive');
    await idle();
    ok(has(rootEl(), T('archive.empty')), 'an empty archive says so');
    endScenario();

    // The server no longer knows the login, and a list that cannot be loaded.
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    prepare('tour_archive', { success: false, code: 'sign_in_required' });
    click('to-archive');
    await idle();
    ok(view() === 'archive' && has(rootEl(), T('archive.signIn')), 'sign-in needed: said so');
    endScenario();
    makeWorld({ signedIn: true });
    await TM().open();
    await idle();
    prepare('tour_archive', { httpError: 503 });
    click('to-archive');
    await idle();
    ok(has(rootEl(), T('error.network')) && !!findAct('arch-retry'), 'no answer: message and Try again');
    prepare('tour_archive', list);
    click('arch-retry');
    await idle();
    eq(rootEl().querySelectorAll('.tour-arch-row').length, 1, 'Try again loads the list');
    endScenario();

    // A guest is not offered Past Tours; a completed Tour says where it is kept.
    makeWorld({ signedIn: false });
    await TM().open();
    await idle();
    ok(!findAct('to-archive'), 'a guest is not offered Past Tours');
    endScenario();
    await openWithRun(FX.tour_state_cleared, { signedIn: true });
    ok(has(rootEl(), T('archive.saved')) && !!findAct('to-archive'), 'the Summary of a completed Tour says it is saved and links to Past Tours');
    await openWithRun(FX.tour_state_cleared_guest, { signedIn: false });
    ok(has(rootEl(), T('archive.savedGuest')) && !findAct('to-archive'), 'a guest is told to sign in to keep completed Tours');
    await openWithRun(FX.tour_state_failed, { signedIn: true });
    ok(!has(rootEl(), T('archive.saved')) && !has(rootEl(), T('archive.saving')), 'a lost Tour is not said to be saved');
  });

  await scenario('every locale pack loads and names every screen', async () => {
    for (const loc of LOCALES) {
      const pack = JSON.parse(read('tour_' + loc + '.json'));
      const tr = (keyPath, vars) => textIn(pack, keyPath, vars);
      await openWithRun(FX.tour_state_boss_retry, { locale: loc, signedIn: true });
      ok(world.calls.some((c) => c.includes('tour_' + loc + '.json')), loc + ': its pack is requested');
      ok(has(rootEl(), pack.stakes.bossEven) && has(rootEl(), pack.venue.dome) && textOf($id('tour-start')) === pack.route.retryBoss, loc + ': Route is in that language');
      checkMap(FX.tour_state_boss_retry.run, loc + ' route', true, tr);
      checkHud(FX.tour_state_boss_retry.run, loc + ' route', tr);
      audit(loc + ' route');
      await openWithRun(FX.tour_state_draft, { locale: loc });
      ok(has(rootEl(), pack.draft.title) && has(rootEl(), pack.draft.skip), loc + ': Draft is in that language');
      audit(loc + ' draft');

      const routeRun = FX.tour_state_route.run;
      await openWithRun(FX.tour_state_route, { locale: loc, signedIn: true });
      click('node', { 'data-tour-i': 1 });
      const n1 = routeRun.map.layers[routeRun.route.stop][1];
      ok(has(rootEl(), pack.map.choose) && textOf($id('tour-go')) === pack.map.go, loc + ': the route choice is in that language');
      ok(has($id('tour-preview'), tr('kind.' + n1.kind)) && has($id('tour-preview'), tr('stakes.' + n1.kind)) && has($id('tour-preview'), tr('reward.winPay', { cards: 3, ...n1.pay })), loc + ': the node preview is in that language');
      checkMap(routeRun, loc + ' route choice', true, tr);
      audit(loc + ' route choice');

      const rested = FX.tour_route_pick_rest.run;
      await openWithRun(FX.tour_route_pick_rest, { locale: loc, signedIn: true });
      eq(JSON.stringify(world.toasts), JSON.stringify([tr('rest.medals', { n: rested.last_result.medals_delta })]), loc + ': the rest stop notice is in that language');
      eq(textOf(rootEl().querySelector('.tour-rested')), tr('rest.medals', { n: rested.last_result.medals_delta }), loc + ': and so is its line on the Route');
      audit(loc + ' route after a rest stop');

      const shopRun = FX.tour_shop_buy_perk.run;
      await openWithRun(FX.tour_shop_buy_perk, { locale: loc, signedIn: true });
      ok(textOf(rootEl().querySelector('.tour-title')) === pack.venue.shop && has(rootEl(), pack.shop.sub) && textOf(findAct('shop-leave')) === pack.shop.leave, loc + ': the shop is in that language');
      ok(['sold', 'short', 'staminaFull'].every((k) => rootEl().querySelectorAll('.tour-shop-why').some((el) => textOf(el) === pack.shop[k])), loc + ': the reasons an item cannot be bought are in that language');
      ok(shopRun.shop.perks.every((p) => has(rootEl(), tr('upgradeName.' + p.id)) && has(rootEl(), tr('upgradeDesc.' + p.id))), loc + ': the upgrades are named and described in that language');
      checkHud(shopRun, loc + ' shop', tr);
      audit(loc + ' shop');
      await openWithRun(FX.tour_state_shop, { locale: loc, signedIn: true });
      click('shop-card', { 'data-tour-i': 0 });
      ok(has(rootEl().querySelector('.tour-swap'), pack.draft.swapOut) && has(findAct('shop-buy-card'), pack.shop.buyCard), loc + ': buying a card is in that language');
      audit(loc + ' shop with a card chosen');

      const done = FX.tour_state_cleared.run;
      await openWithRun(FX.tour_state_cleared, { locale: loc, signedIn: true });
      ok(has(rootEl(), pack.summary.clearedTitle) && has(rootEl(), tr('summary.coinsPaid', { n: done.coins.granted })), loc + ': Summary is in that language');
      ok(has(rootEl(), tr('summary.medalsPaid', { n: done.bank.granted })) && has(rootEl(), tr('summary.medalsBalance', { n: done.bank.balance })) && textOf(findAct('to-meta')) === pack.summary.toUpgrades, loc + ': the Tour Medals on the Summary are in that language');
      checkMap(done, loc + ' summary', false, tr);
      audit(loc + ' summary');

      prepare('tour_meta', FX.tour_meta);
      click('to-meta');
      await idle();
      ok(textOf(rootEl().querySelector('.tour-title')) === pack.meta.title && has(rootEl(), pack.meta.sub), loc + ': Upgrades is in that language');
      checkMeta(FX.tour_meta.meta, loc + ' upgrades', tr);
      audit(loc + ' upgrades');
      prepare('tour_meta', FX.fail_sign_in_required);
      click('meta-buy', { 'data-tour-item': 'advance' });
      await idle();
      ok(has(rootEl(), pack.meta.signIn), loc + ': the sign-in note is in that language');
      audit(loc + ' upgrades, sign-in needed');
      endScenario();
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
