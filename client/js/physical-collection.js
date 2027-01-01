/**
 * Physical collection: the real-life cards a player records on their profile.
 * Separate from the in-game collection (A.collection); nothing here feeds decks or matches.
 *
 * social.js asks this module for the profile section; the full view (cards, timeline, add by
 * search) is its own overlay built here.
 */
(function (global) {
  'use strict';

  const OVERLAY_ID = 'overlay-physical';
  const SEARCH_MIN_CHARS = 2;
  const SEARCH_MAX_RESULTS = 60;
  const GRID_PAGE = 120;
  const MAX_QTY = 99;
  const SHEET_PAGE = 150;
  const SAVE_BATCH = 100;
  const SAVE_DELAY_MS = 900;

  /**
   * Random parallels packed in each real start deck box: 2 per box, drawn from this pool (official product pages;
   * the pool sizes there are 12 / 9 / 9 / 11 / 8 / 11 / 11). [card number prefix, first number, last number] is a
   * run of -P cards; anything else is a full card number.
   */
  const DECK_RANDOM_PICKS = 2;
  const DECK_RANDOM_POOLS = {
    nijigasaki: [['PL!N-sd1-', 29, 40]],
    muse: [['PL!-sd1-', 23, 31]],
    sunshine: [['PL!S-sd1-', 23, 31]],
    liella: [['PL!SP-sd1-', 27, 37]],
    hasunosora: [['PL!HS-sd1-', 21, 28]],
    superstar_cheer: [
      'PL!SP-sd2-000-P', 'PL!SP-sd2-002-P',
      'PL!SP-sd1-003-P', 'PL!SP-sd1-011-P', 'PL!SP-sd1-019-P', 'PL!SP-sd1-020-P', 'PL!SP-sd1-024-P',
      'PL!SP-sd2-023-P', 'PL!SP-sd2-024-P', 'PL!SP-sd2-025-P', 'PL!SP-sd2-000-SECS',
    ],
    nijigasaki_cheer: [
      'PL!N-sd2-000-P', 'PL!N-sd2-007-P',
      'PL!N-sd1-001-P', 'PL!N-sd1-004-P', 'PL!N-sd1-006-P', 'PL!N-sd1-008-P', 'PL!N-sd1-026-P',
      'PL!N-sd2-025-P', 'PL!N-sd2-026-P', 'PL!N-sd2-027-P', 'PL!N-sd2-000-SECS',
    ],
  };

  /** View state for the open overlay. */
  let S = null;
  let _busy = false;
  let _catalog = null;

  function tt(key, fallback, vars) {
    const fn = global.LLTCG_I18N && global.LLTCG_I18N.tt;
    if (typeof fn === 'function') return fn(key, fallback, vars);
    return String(fallback || key).replace(/\{(\w+)\}/g, (m, k) => (vars && vars[k] != null ? vars[k] : m));
  }
  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }
  function accountPost(action, body) {
    return global.accountPost(action, body || {});
  }
  function myId() {
    const A = global.A || {};
    return String((A.user && A.user.id) || (A.profile && A.profile.user && A.profile.user.id) || '');
  }
  function cardImg(no, width) {
    const w = width == null ? 180 : width;
    if (typeof global.cachedCardImgUrl === 'function') return global.cachedCardImgUrl(no, w);
    const base = global.CARDIMG || './cardimg.php';
    return `${base}?card_no=${encodeURIComponent(no)}${w ? `&w=${w}` : ''}`;
  }
  function lookupCard(no) {
    const all = (global.G && global.G.allCards) || {};
    const key = String(no || '');
    const ascii = key.replace(/＋/g, '+');
    const fullwidth = ascii.replace(/\+/g, '＋');
    return all[key] || all[ascii] || all[fullwidth] || { card_no: key, name: key };
  }
  function cardName(no) {
    const c = lookupCard(no);
    const fn = global.cardLocaleName || (global.LLTCG_I18N && global.LLTCG_I18N.cardLocaleName);
    return (typeof fn === 'function' ? fn(c) : '') || c.name_en || c.name || String(no);
  }
  function isLive(no) {
    const c = lookupCard(no);
    return String(c.card_type_en || '').toLowerCase() === 'live' || String(c.card_type || '') === 'ライブ';
  }
  function faceHtml(no, width) {
    const img = `<img src="${esc(cardImg(no, width))}" alt="" loading="lazy">`;
    return isLive(no) ? `<span class="social-live-art">${img}</span>` : img;
  }
  function inspectCard(no) {
    if (!no || typeof global.showCard !== 'function') return;
    global.showCard(lookupCard(no), null, global.G && global.G.gameState, global.G && global.G.playerId);
  }
  function fmtDate(ts) {
    const d = new Date(Number(ts || 0) * 1000);
    let loc = 'en';
    try { loc = (global.LLTCG_I18N && global.LLTCG_I18N.getLocale && global.LLTCG_I18N.getLocale()) || 'en'; } catch (e) { /* keep en */ }
    try {
      return d.toLocaleDateString(loc, { year: 'numeric', month: 'short', day: 'numeric' });
    } catch (e) {
      return d.toLocaleDateString();
    }
  }
  function summaryText(sum) {
    return tt('physical.summary', '{unique} different cards · {total} in total', {
      unique: Number((sum && sum.unique) || 0),
      total: Number((sum && sum.total) || 0),
    });
  }

  /* ── Catalog search ─────────────────────────────────────────────────── */

  function packName(pack) {
    if (typeof global.cardListPackDisplayName === 'function') {
      try { return String(global.cardListPackDisplayName(pack) || pack || ''); } catch (e) { /* fall through */ }
    }
    return String(pack || '');
  }
  function typeName(card) {
    const fn = global.LLTCG_I18N && global.LLTCG_I18N.cardLocaleType;
    return (typeof fn === 'function' ? fn(card) : '') || card.card_type_en || card.card_type || '';
  }

  async function ensureCatalog() {
    const G = global.G || {};
    if (!Object.keys(G.allCards || {}).length && typeof global.loadCards === 'function') {
      await global.loadCards();
    }
    const all = (global.G && global.G.allCards) || {};
    const seen = new Set();
    const list = [];
    Object.keys(all).forEach((k) => {
      const c = all[k];
      const no = c && String(c.card_no || '');
      if (!no || seen.has(no)) return;
      seen.add(no);
      const pack = String(c.booster_pack || '');
      list.push({
        no,
        pack,
        packName: packName(pack),
        hay: [c.name_en, c.name, no, no.replace(/＋/g, '+'), c.rarity, c.group, pack, packName(pack), c.card_type_en]
          .filter(Boolean).join(' ').toLowerCase(),
      });
    });
    const packKey = (pk) => (typeof global.cardListPackSortKey === 'function' ? global.cardListPackSortKey(pk) : 0);
    list.sort((a, b) => (packKey(a.pack) - packKey(b.pack)) || a.pack.localeCompare(b.pack) || a.no.localeCompare(b.no));
    _catalog = list;
    return list;
  }

  /** Every word of the query must appear in the card's name, number, rarity, group or set. */
  function searchCatalog(query) {
    const words = String(query || '').trim().toLowerCase().replace(/＋/g, '+').split(/\s+/).filter(Boolean);
    if (!words.length || words.join('').length < SEARCH_MIN_CHARS) return { rows: [], total: 0, short: true };
    const hits = (_catalog || []).filter((row) => words.every((w) => row.hay.includes(w)));
    hits.sort((a, b) => a.no.localeCompare(b.no));
    return { rows: hits.slice(0, SEARCH_MAX_RESULTS).map((r) => r.no), total: hits.length, short: false };
  }

  /* ── Profile section (rendered inside social.js renderProfile) ───────── */

  function profileSectionInner(physical, self) {
    const sum = physical || { unique: 0, total: 0, recent: [] };
    const has = Number(sum.unique || 0) > 0;
    const strip = (sum.recent || []).map((no) =>
      `<button type="button" class="social-card-thumb phys-thumb${isLive(no) ? ' is-live' : ''}" data-phys-inspect="${esc(no)}" title="${esc(cardName(no))}">${faceHtml(no)}</button>`
    ).join('');
    return `
      <h4>${esc(tt('physical.title', 'Physical collection'))}</h4>
      ${has
        ? `<p class="phys-summary">${esc(summaryText(sum))}</p><div class="social-showcase phys-strip">${strip}</div>`
        : `<p class="social-vis-hint">${esc(tt('physical.profileHint', 'Keep track of the real-life cards you own. They show on your profile and are separate from your in-game cards.'))}</p>`}
      <div class="social-picker-actions">
        ${has ? `<button type="button" class="btn-ghost" data-phys-open="cards">${esc(tt('physical.view', 'View collection'))}</button>` : ''}
        ${has || self ? `<button type="button" class="btn-ghost" data-phys-open="checklist">${esc(tt('physical.tabChecklist', 'Checklist'))}</button>` : ''}
        ${self ? `<button type="button" class="btn-ghost" data-phys-open="add">${esc(tt('physical.addCards', 'Add cards'))}</button>` : ''}
      </div>`;
  }

  /** HTML for the profile. Empty for another player who has recorded nothing. */
  function profileSectionHtml(profile, self) {
    const physical = profile && profile.physical;
    if (!physical) return '';
    if (!self && !(Number(physical.unique || 0) > 0)) return '';
    return `<div class="phys-profile" id="profile-physical" data-owner="${esc(profile.id || '')}" data-self="${self ? '1' : '0'}">${profileSectionInner(physical, self)}</div>`;
  }

  function bindProfileSection(root, profile) {
    const box = (root || document).querySelector('#profile-physical');
    if (!box) return;
    box.addEventListener('click', (ev) => {
      const open = ev.target.closest('[data-phys-open]');
      if (open) {
        openCollection(box.getAttribute('data-owner') || (profile && profile.id), open.getAttribute('data-phys-open'));
        return;
      }
      const card = ev.target.closest('[data-phys-inspect]');
      if (card) inspectCard(card.getAttribute('data-phys-inspect'));
    });
  }

  /** After an edit, bring the profile underneath back in step with the overlay. */
  function refreshProfileSection() {
    const box = document.getElementById('profile-physical');
    if (!box || !S || !S.self || box.getAttribute('data-owner') !== S.ownerId) return;
    box.innerHTML = profileSectionInner({
      unique: S.summary.unique,
      total: S.summary.total,
      recent: S.order.slice(0, 6),
    }, true);
  }

  /* ── Overlay ────────────────────────────────────────────────────────── */

  function ensureOverlay() {
    let el = document.getElementById(OVERLAY_ID);
    if (el) return el;
    el = document.createElement('div');
    el.id = OVERLAY_ID;
    el.className = 'llc-menu-screen social-overlay phys-overlay';
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', 'physical-panel-title');
    el.setAttribute('aria-hidden', 'true');
    el.innerHTML = `
      <div class="account-shell social-shell">
        <div class="panel account-panel social-panel-shell">
          <div class="account-screen-head">
            <button type="button" class="btn-ghost" id="btn-physical-close">${esc(tt('social.close', 'Close'))}</button>
            <h2 id="physical-panel-title">${esc(tt('physical.title', 'Physical collection'))}</h2>
          </div>
          <div class="social-scroll" id="physical-body"></div>
        </div>
      </div>`;
    const anchor = document.getElementById('overlay-profile');
    if (anchor && anchor.parentNode) anchor.parentNode.appendChild(el);
    else document.body.appendChild(el);
    el.querySelector('#btn-physical-close').addEventListener('click', closeCollection);
    const body = el.querySelector('#physical-body');
    body.addEventListener('click', onBodyClick);
    body.addEventListener('input', onBodyInput);
    body.addEventListener('change', onBodyChange);
    return el;
  }

  function closeCollection() {
    flushChecklist();
    if (typeof global.closeSocialOverlay === 'function') global.closeSocialOverlay(OVERLAY_ID);
  }

  async function openCollection(userId, tab) {
    const uid = String(userId || myId());
    if (!uid || !myId()) return;
    const el = ensureOverlay();
    el.querySelector('#btn-physical-close').textContent = tt('social.close', 'Close');
    el.querySelector('#physical-panel-title').textContent = tt('physical.title', 'Physical collection');
    const body = el.querySelector('#physical-body');
    body.innerHTML = `<p>${esc(tt('social.loading', 'Loading…'))}</p>`;
    S = null;
    if (typeof global.openSocialOverlay === 'function') global.openSocialOverlay(OVERLAY_ID);
    try {
      const [data] = await Promise.all([
        accountPost('physical_get', { user_id: uid }),
        ensureCatalog().catch(() => []),
      ]);
      const cards = new Map();
      const order = [];
      (data.cards || []).forEach((row) => {
        const no = String(row.card_no || '');
        if (!no) return;
        cards.set(no, Number(row.qty || 0));
        order.push(no);
      });
      const self = !!data.is_self;
      S = {
        ownerId: String((data.owner && data.owner.id) || uid),
        ownerName: String((data.owner && data.owner.username) || ''),
        self,
        cards,
        order,
        summary: data.summary || { unique: order.length, total: 0 },
        timeline: {
          entries: (data.timeline && data.timeline.entries) || [],
          next: (data.timeline && data.timeline.next_before) || null,
        },
        maxQty: Number((data.limits && data.limits.max_qty) || MAX_QTY),
        tab: tab === 'add' && self ? 'add' : (['timeline', 'checklist', 'binder'].includes(tab) ? tab : 'cards'),
        check: { q: '', set: '', show: 'all', shown: SHEET_PAGE, bindShown: GRID_PAGE, setsOpen: false },
        pend: new Map(),
        stash: new Map(),
        saveTimer: null,
        saveState: '',
        editing: false,
        filter: '',
        shown: GRID_PAGE,
        query: '',
        staged: new Map(),
        deck: '',
        deckPicks: new Map(),
        notice: '',
        error: '',
      };
      render();
    } catch (e) {
      body.textContent = (e && e.message) || tt('social.error', 'Something went wrong');
    }
  }

  function tabBtn(id, label) {
    return `<button type="button" class="btn-ghost" data-phys-tab="${id}" aria-selected="${S.tab === id ? 'true' : 'false'}">${esc(label)}</button>`;
  }

  function tileHtml(no, opts) {
    const o = opts || {};
    const qty = S.cards.get(no) || 0;
    const staged = S.staged.get(no) || 0;
    const live = isLive(no) ? ' is-live' : '';
    const name = cardName(no);
    let badges = '';
    if (qty > 0) badges += `<span class="phys-qty">×${qty}</span>`;
    if (o.add && staged > 0) badges += `<span class="phys-staged">+${staged}</span>`;
    let controls = '';
    if (o.edit) {
      controls = `<div class="phys-step">
        <button type="button" class="btn-ghost" data-phys-set="${esc(no)}" data-qty="${qty - 1}" aria-label="${esc(tt('physical.less', 'One fewer'))}">−</button>
        <input type="number" inputmode="numeric" min="0" max="${S.maxQty}" step="1" value="${qty}" data-phys-qty-input="${esc(no)}" aria-label="${esc(tt('physical.colQty', 'Qty') + ' ' + no)}">
        <button type="button" class="btn-ghost" data-phys-set="${esc(no)}" data-qty="${qty + 1}" ${qty >= S.maxQty ? 'disabled' : ''} aria-label="${esc(tt('physical.more', 'One more'))}">+</button>
      </div>`;
    } else if (o.add && staged > 0) {
      controls = `<div class="phys-step">
        <button type="button" class="btn-ghost" data-phys-unstage="${esc(no)}" aria-label="${esc(tt('physical.less', 'One fewer'))}">−</button>
        <input type="number" inputmode="numeric" min="0" max="${S.maxQty - qty}" step="1" value="${staged}" data-phys-stage-qty="${esc(no)}" aria-label="${esc(tt('physical.colQty', 'Qty') + ' ' + no)}">
        <button type="button" class="btn-ghost" data-phys-stage="${esc(no)}" ${staged >= S.maxQty - qty ? 'disabled' : ''} aria-label="${esc(tt('physical.more', 'One more'))}">+</button>
      </div>`;
    }
    const action = o.add ? `data-phys-stage="${esc(no)}"` : `data-phys-inspect="${esc(no)}"`;
    return `<div class="phys-tile${o.add && staged > 0 ? ' is-staged' : ''}">
      <button type="button" class="phys-card${live}" ${action} title="${esc(name)}">${faceHtml(no)}${badges}</button>
      <div class="phys-cap" title="${esc(name)}"><span class="phys-cap-name">${esc(name)}</span><span class="phys-cap-no">${esc(no)}</span></div>
      ${controls}
    </div>`;
  }

  function cardsTabHtml() {
    if (!S.order.length) {
      return `<p class="social-picker-empty">${esc(S.self
        ? tt('physical.emptySelf', 'You have not added any cards yet.')
        : tt('physical.empty', 'No cards yet.'))}</p>`;
    }
    const q = S.filter.trim().toLowerCase();
    const list = !q ? S.order : S.order.filter((no) => {
      const c = lookupCard(no);
      return [no, no.replace(/＋/g, '+'), c.name_en, c.name, cardName(no), c.rarity, c.group, c.booster_pack]
        .filter(Boolean).join(' ').toLowerCase().includes(q);
    });
    const shown = list.slice(0, S.shown);
    return `
      <div class="phys-toolbar">
        <div class="field"><label for="physical-filter">${esc(tt('physical.filter', 'Search this collection'))}</label>
          <input id="physical-filter" type="search" autocomplete="off" value="${esc(S.filter)}"></div>
        ${S.self ? `<button type="button" class="btn-ghost" data-phys-edit>${esc(S.editing ? tt('physical.done', 'Done') : tt('profile.edit', 'Edit'))}</button>` : ''}
      </div>
      ${list.length
        ? `<div class="phys-grid" id="physical-grid">${shown.map((no) => tileHtml(no, { edit: S.self && S.editing })).join('')}</div>`
        : `<p class="social-picker-empty">${esc(tt('physical.noResults', 'No cards match.'))}</p>`}
      ${list.length > shown.length ? `<button type="button" class="btn-ghost" data-phys-more>${esc(tt('physical.showMore', 'Show more'))}</button>` : ''}`;
  }

  function timelineEntryHtml(entry) {
    const cards = entry.cards || [];
    const count = Number(entry.count || 0);
    const unique = Number(entry.unique || cards.length);
    let text;
    if (unique === 1 && cards[0]) {
      const name = cardName(cards[0].card_no);
      text = count > 1
        ? tt('physical.addedOneQty', 'Added {name} ×{n}', { name, n: count })
        : tt('physical.addedOne', 'Added {name}', { name });
    } else {
      text = tt('physical.addedMany', 'Added {n} cards', { n: count });
    }
    const more = unique - cards.length;
    const thumbs = cards.map((c) =>
      `<button type="button" class="social-card-thumb phys-thumb${isLive(c.card_no) ? ' is-live' : ''}" data-phys-inspect="${esc(c.card_no)}" title="${esc(cardName(c.card_no))}">${faceHtml(c.card_no)}${Number(c.qty) > 1 ? `<span class="phys-qty">×${Number(c.qty)}</span>` : ''}</button>`
    ).join('');
    return `<li class="phys-tl-entry">
      <div class="phys-tl-head"><span class="phys-tl-text">${esc(text)}</span><time class="phys-tl-date">${esc(fmtDate(entry.at))}</time></div>
      <div class="phys-tl-cards">${thumbs}${more > 0 ? `<span class="phys-tl-more">${esc(tt('physical.moreCards', '+{n} more', { n: more }))}</span>` : ''}</div>
    </li>`;
  }

  function timelineTabHtml() {
    const entries = S.timeline.entries;
    if (!entries.length) {
      return `<p class="social-picker-empty">${esc(tt('physical.timelineEmpty', 'Nothing here yet.'))}</p>`;
    }
    return `<ol class="phys-timeline">${entries.map(timelineEntryHtml).join('')}</ol>
      ${S.timeline.next ? `<button type="button" class="btn-ghost" data-phys-tl-more>${esc(tt('physical.loadMore', 'Load more'))}</button>` : ''}`;
  }

  function stagedTotal() {
    let n = 0;
    S.staged.forEach((v) => { n += v; });
    return n;
  }

  function addResultsHtml() {
    const res = searchCatalog(S.query);
    if (res.short) {
      return `<p class="social-picker-empty">${esc(tt('physical.searchHint', 'Type at least 2 characters to search.'))}</p>`;
    }
    if (!res.rows.length) {
      return `<p class="social-picker-empty">${esc(tt('physical.noResults', 'No cards match.'))}</p>`;
    }
    return `${res.total > res.rows.length
      ? `<p class="social-vis-hint">${esc(tt('physical.tooMany', 'Showing the first {n} matches. Keep typing to narrow it down.', { n: res.rows.length }))}</p>` : ''}
      <div class="phys-grid">${res.rows.map((no) => tileHtml(no, { add: true })).join('')}</div>`;
  }

  function addTrayHtml() {
    const n = stagedTotal();
    return `<span class="phys-tray-count">${esc(tt('physical.selected', '{n} selected', { n }))}</span>
      <button type="button" class="btn-grad" data-phys-commit ${n > 0 && !_busy ? '' : 'disabled'}>${esc(tt('physical.addSelected', 'Add to collection'))}</button>
      <button type="button" class="btn-ghost" data-phys-clear ${n > 0 ? '' : 'disabled'}>${esc(tt('physical.clear', 'Clear'))}</button>`;
  }

  /* ── Add a whole starter deck: its fixed cards plus the random parallels from the box ─── */

  function starterDecks() {
    return (global.G && global.G.starterDecks) || {};
  }
  function starterDeckName(id) {
    const fn = global.LLTCG_I18N && global.LLTCG_I18N.deckLocaleName;
    const deck = starterDecks()[id];
    return (typeof fn === 'function' ? fn(deck, id) : '') || (deck && (deck.name_en || deck.name)) || id;
  }
  function deckRandomPool(id) {
    const out = [];
    (DECK_RANDOM_POOLS[id] || []).forEach((entry) => {
      if (typeof entry === 'string') { out.push(entry); return; }
      for (let n = entry[1]; n <= entry[2]; n++) out.push(`${entry[0]}${String(n).padStart(3, '0')}-P`);
    });
    const known = new Set((_catalog || []).map((row) => row.no));
    return out.filter((no) => known.has(no));
  }
  function deckPickTotal() {
    let n = 0;
    S.deckPicks.forEach((v) => { n += v; });
    return n;
  }
  /** card number -> copies for the chosen deck, with the picked random cards included. */
  function deckAddItems() {
    const deck = starterDecks()[S.deck];
    const want = new Map();
    if (!deck) return want;
    (deck.main_deck || []).concat(deck.energy_deck || []).forEach((no) => want.set(no, (want.get(no) || 0) + 1));
    S.deckPicks.forEach((qty, no) => want.set(no, (want.get(no) || 0) + qty));
    return want;
  }

  function deckPickTileHtml(no) {
    const n = S.deckPicks.get(no) || 0;
    const name = cardName(no);
    return `<div class="phys-tile${n > 0 ? ' is-staged' : ''}">
      <button type="button" class="phys-card${isLive(no) ? ' is-live' : ''}" data-phys-deck-pick="${esc(no)}" aria-pressed="${n > 0 ? 'true' : 'false'}" title="${esc(name)}">${faceHtml(no)}${n > 0 ? `<span class="phys-staged">+${n}</span>` : ''}</button>
      <div class="phys-cap" title="${esc(name)}"><span class="phys-cap-name">${esc(name)}</span><span class="phys-cap-no">${esc(no)}</span></div>
      ${n > 0 ? `<div class="phys-step"><button type="button" class="btn-ghost" data-phys-deck-unpick="${esc(no)}" aria-label="${esc(tt('physical.less', 'One fewer') + ' ' + no)}">−</button><span>${n}</span></div>` : ''}
    </div>`;
  }

  function deckPanelHtml() {
    const ids = Object.keys(starterDecks());
    if (!ids.length) return '';
    const deck = starterDecks()[S.deck];
    let detail = '';
    if (deck) {
      const pool = deckRandomPool(S.deck);
      let total = 0;
      deckAddItems().forEach((v) => { total += v; });
      detail = `
        <p class="social-vis-hint">${esc(tt('physical.deckContents', '{main} deck cards and {energy} energy cards', { main: (deck.main_deck || []).length, energy: (deck.energy_deck || []).length }))}</p>
        ${pool.length ? `<p class="phys-deck-random"><b>${esc(tt('physical.deckRandom', 'Random cards: {n} of {max} picked', { n: deckPickTotal(), max: DECK_RANDOM_PICKS }))}</b><br>
          ${esc(tt('physical.deckRandomHint', 'Each box also has {max} random cards from this list. Tap the ones you got (tap twice for two of the same), or leave them out and add them later.', { max: DECK_RANDOM_PICKS }))}</p>
        <div class="phys-grid">${pool.map(deckPickTileHtml).join('')}</div>` : ''}
        <button type="button" class="btn-grad" data-phys-deck-add ${_busy ? 'disabled' : ''}>${esc(tt('physical.deckAddBtn', 'Add this deck ({n} cards)', { n: total }))}</button>`;
    }
    return `<h3>${esc(tt('physical.deckTitle', 'Add a starter deck'))}</h3>
      <div class="field"><label for="physical-deck">${esc(tt('physical.deckLabel', 'Starter deck you own'))}</label>
        <span class="llc-select-wrap"><select id="physical-deck">
          <option value="">${esc(tt('physical.deckChoose', 'Choose a deck'))}</option>
          ${ids.map((id) => `<option value="${esc(id)}"${id === S.deck ? ' selected' : ''}>${esc(starterDeckName(id))}</option>`).join('')}
        </select></span></div>
      ${detail}`;
  }

  function renderDeckPanel() {
    const box = document.getElementById('physical-deck-panel');
    if (box) box.innerHTML = deckPanelHtml();
  }

  function pickDeckCard(no, step) {
    const cur = S.deckPicks.get(no) || 0;
    if (step > 0 && deckPickTotal() >= DECK_RANDOM_PICKS) return;
    const next = cur + step;
    if (next > 0) S.deckPicks.set(no, next); else S.deckPicks.delete(no);
    renderDeckPanel();
  }

  async function commitDeck() {
    if (_busy || !S || !S.self || !starterDecks()[S.deck]) return;
    const st = S;
    const name = starterDeckName(st.deck);
    const cards = Array.from(deckAddItems(), ([no, qty]) => ({ card_no: no, qty }));
    _busy = true;
    st.error = '';
    st.notice = '';
    renderDeckPanel();
    try {
      const res = await accountPost('physical_add', { cards });
      if (S === st) {
        st.deck = '';
        st.deckPicks = new Map();
        applyWrite(res);
        st.notice = tt('physical.deckAdded', '{name}: added {n} cards.', { name, n: Number(res.added || 0) });
      }
    } catch (e) {
      st.error = (e && e.message) || tt('social.error', 'Something went wrong');
    }
    _busy = false;
    if (S === st) {
      render();
      const msg = document.getElementById(st.error ? 'physical-err' : 'physical-notice');
      if (msg && msg.scrollIntoView) msg.scrollIntoView({ block: 'nearest' });
    }
  }

  function addTabHtml() {
    return `
      <section class="phys-deck-panel" id="physical-deck-panel">${deckPanelHtml()}</section>
      <p class="social-vis-hint">${esc(tt('physical.addHint', 'Tap a card once for each copy you own, or type the number, then add them all together.'))}</p>
      <div class="field"><label for="physical-search">${esc(tt('physical.searchCatalog', 'Search all cards by name or card number'))}</label>
        <input id="physical-search" type="search" autocomplete="off" value="${esc(S.query)}"></div>
      <div class="phys-tray" id="physical-tray">${addTrayHtml()}</div>
      <div id="physical-results">${addResultsHtml()}</div>`;
  }

  /* ── Checklist: every card in the game as a sheet, ticked when owned ─── */

  function pct(owned, total) {
    if (!total) return '0';
    const v = (owned / total) * 100;
    return v > 0 && v < 10 ? v.toFixed(1) : String(Math.round(v));
  }

  /** Owned / total for the whole catalog and for each set. */
  function checklistStats() {
    const sets = new Map();
    let owned = 0;
    (_catalog || []).forEach((row) => {
      let st = sets.get(row.pack);
      if (!st) { st = { pack: row.pack, name: row.packName, total: 0, owned: 0 }; sets.set(row.pack, st); }
      st.total++;
      if (S.cards.has(row.no)) { st.owned++; owned++; }
    });
    return { owned, total: (_catalog || []).length, sets: Array.from(sets.values()) };
  }

  function barHtml(owned, total) {
    const w = total ? Math.max(0, Math.min(100, (owned / total) * 100)) : 0;
    return `<span class="phys-bar"><span class="phys-bar-fill" style="width:${w.toFixed(2)}%"></span></span>`;
  }

  function checklistRows() {
    const c = S.check;
    const words = c.q.trim().toLowerCase().replace(/＋/g, '+').split(/\s+/).filter(Boolean);
    return (_catalog || []).filter((row) => {
      if (c.set && row.pack !== c.set) return false;
      const has = S.cards.has(row.no);
      if (c.show === 'owned' && !has) return false;
      if (c.show === 'missing' && has) return false;
      return words.every((w) => row.hay.includes(w));
    });
  }

  function statsHtml() {
    const st = checklistStats();
    const line = (label, owned, total) => `<div class="phys-stat">
        <span class="phys-stat-label">${esc(label)}</span>
        <span class="phys-stat-num">${esc(tt('physical.statsOwned', 'Owned {owned} / {total} ({pct}%)', { owned, total, pct: pct(owned, total) }))}</span>
        ${barHtml(owned, total)}
      </div>`;
    const cur = S.check.set ? st.sets.find((x) => x.pack === S.check.set) : null;
    const saving = S.saveState === 'saving'
      ? tt('physical.saving', 'Saving…')
      : (S.saveState === 'saved' ? tt('physical.saved', 'All changes saved') : '');
    return `${line(tt('physical.allCards', 'All cards'), st.owned, st.total)}
      ${cur ? line(cur.name, cur.owned, cur.total) : ''}
      <details class="phys-sets" id="physical-sets"${S.check.setsOpen ? ' open' : ''}>
        <summary>${esc(tt('physical.bySet', 'By set'))}</summary>
        <table class="phys-sheet phys-set-table"><tbody>
          ${st.sets.map((x) => `<tr class="${x.owned >= x.total ? 'is-owned' : ''}">
            <td><button type="button" class="phys-link" data-phys-pick-set="${esc(x.pack)}">${esc(x.name)}</button></td>
            <td class="phys-num">${x.owned} / ${x.total}</td>
            <td class="phys-num">${pct(x.owned, x.total)}%</td>
            <td class="phys-bar-cell">${barHtml(x.owned, x.total)}</td>
          </tr>`).join('')}
        </tbody></table>
      </details>
      <p class="phys-save-state" id="physical-save-state" aria-live="polite">${esc(saving)}</p>`;
  }

  function sheetRowHtml(row) {
    const c = lookupCard(row.no);
    const qty = S.cards.get(row.no) || 0;
    const name = cardName(row.no);
    return `<tr class="${qty > 0 ? 'is-owned' : ''}" data-row="${esc(row.no)}">
      <td class="phys-check-cell"><input type="checkbox" data-phys-check="${esc(row.no)}" ${qty > 0 ? 'checked' : ''} ${S.self ? '' : 'disabled'} aria-label="${esc(name + ' ' + row.no)}"></td>
      ${S.self
        ? `<td class="phys-qty-cell"><span class="phys-qty-edit">
            <button type="button" class="btn-ghost" data-phys-sheet-step="-1" data-no="${esc(row.no)}" ${qty > 0 ? '' : 'disabled'} aria-label="${esc(tt('physical.less', 'One fewer'))}">−</button>
            <input type="number" inputmode="numeric" min="0" max="${S.maxQty}" step="1" value="${qty}" data-phys-sheet-qty="${esc(row.no)}" aria-label="${esc(tt('physical.colQty', 'Qty') + ' ' + row.no)}">
            <button type="button" class="btn-ghost" data-phys-sheet-step="1" data-no="${esc(row.no)}" ${qty >= S.maxQty ? 'disabled' : ''} aria-label="${esc(tt('physical.more', 'One more'))}">+</button>
          </span></td>`
        : `<td class="phys-num">${qty > 0 ? qty : ''}</td>`}
      <td class="phys-mono">${esc(row.no)}</td>
      <td><button type="button" class="phys-link" data-phys-inspect="${esc(row.no)}">${esc(name)}</button></td>
      <td>${esc(row.packName)}</td>
      <td>${esc(c.group || '—')}</td>
      <td>${esc(typeName(c))}</td>
      <td>${esc(c.rarity || '')}</td>
    </tr>`;
  }

  function sheetHtml() {
    const rows = checklistRows();
    const shown = rows.slice(0, S.check.shown);
    if (!rows.length) return `<p class="social-picker-empty">${esc(tt('physical.noResults', 'No cards match.'))}</p>`;
    return `<p class="social-vis-hint">${esc(tt('physical.rowsShown', 'Showing {shown} of {total}', { shown: shown.length, total: rows.length }))}</p>
      <div class="phys-sheet-wrap"><table class="phys-sheet">
        <thead><tr>
          <th>${esc(tt('physical.owned', 'Owned'))}</th>
          <th>${esc(tt('physical.colQty', 'Qty'))}</th>
          <th>${esc(tt('physical.colId', 'Card ID'))}</th>
          <th>${esc(tt('physical.colName', 'Name'))}</th>
          <th>${esc(tt('physical.colSet', 'Set'))}</th>
          <th>${esc(tt('physical.colGroup', 'Group'))}</th>
          <th>${esc(tt('physical.colType', 'Type'))}</th>
          <th>${esc(tt('physical.colRarity', 'Rarity'))}</th>
        </tr></thead>
        <tbody>${shown.map(sheetRowHtml).join('')}</tbody>
      </table></div>
      ${rows.length > shown.length ? `<button type="button" class="btn-ghost" data-phys-sheet-more>${esc(tt('physical.showMore', 'Show more'))}</button>` : ''}`;
  }

  function checklistTabHtml() {
    const st = checklistStats();
    const opt = (v, label, cur) => `<option value="${esc(v)}"${v === cur ? ' selected' : ''}>${esc(label)}</option>`;
    return `
      ${S.self ? `<p class="social-vis-hint">${esc(tt('physical.checkHint', 'Tick the cards you own and set how many copies you have. Unticking a card removes every copy of it.'))}</p>` : ''}
      <div class="phys-stats" id="physical-stats">${statsHtml()}</div>
      <div class="phys-toolbar">
        <div class="field"><label for="physical-check-q">${esc(tt('physical.searchChecklist', 'Search by name, card number, set or rarity'))}</label>
          <input id="physical-check-q" type="search" autocomplete="off" value="${esc(S.check.q)}"></div>
        <div class="field phys-field-sm"><label for="physical-check-set">${esc(tt('physical.colSet', 'Set'))}</label>
          <span class="llc-select-wrap"><select id="physical-check-set">
            ${opt('', tt('physical.allSets', 'All sets'), S.check.set)}
            ${st.sets.map((x) => opt(x.pack, x.name, S.check.set)).join('')}
          </select></span></div>
        <div class="field phys-field-sm"><label for="physical-check-show">${esc(tt('physical.owned', 'Owned'))}</label>
          <span class="llc-select-wrap"><select id="physical-check-show">
            ${opt('all', tt('physical.all', 'All'), S.check.show)}
            ${opt('owned', tt('physical.owned', 'Owned'), S.check.show)}
            ${opt('missing', tt('physical.missing', 'Missing'), S.check.show)}
          </select></span></div>
      </div>
      <div id="physical-sheet-area">${sheetHtml()}</div>`;
  }

  /* ── Card list: every card as art, grouped by set; cards not owned are greyed out ─── */

  function bindTileHtml(no) {
    const qty = S.cards.get(no) || 0;
    const live = isLive(no) ? ' is-live' : '';
    const name = cardName(no);
    const controls = S.self && S.editing ? `<div class="phys-step">
        <button type="button" class="btn-ghost" data-phys-sheet-step="-1" data-no="${esc(no)}" ${qty > 0 ? '' : 'disabled'} aria-label="${esc(tt('physical.less', 'One fewer'))}">−</button>
        <input type="number" inputmode="numeric" min="0" max="${S.maxQty}" step="1" value="${qty}" data-phys-sheet-qty="${esc(no)}" aria-label="${esc(tt('physical.colQty', 'Qty') + ' ' + no)}">
        <button type="button" class="btn-ghost" data-phys-sheet-step="1" data-no="${esc(no)}" ${qty >= S.maxQty ? 'disabled' : ''} aria-label="${esc(tt('physical.more', 'One more'))}">+</button>
      </div>` : '';
    return `<div class="phys-tile${qty > 0 ? ' is-owned' : ''}" data-row="${esc(no)}">
      <button type="button" class="phys-card${live}" data-phys-inspect="${esc(no)}" title="${esc(name)}">${faceHtml(no)}<span class="phys-qty" data-phys-badge${qty > 0 ? '' : ' hidden'}>×${qty}</span></button>
      <div class="phys-cap" title="${esc(name)}"><span class="phys-cap-name">${esc(name)}</span><span class="phys-cap-no">${esc(no)}</span></div>
      ${controls}
    </div>`;
  }

  function bindSetCount(st) {
    return tt('physical.statsOwned', 'Owned {owned} / {total} ({pct}%)', { owned: st.owned, total: st.total, pct: pct(st.owned, st.total) });
  }

  function binderGridHtml() {
    const rows = checklistRows();
    if (!rows.length) return `<p class="social-picker-empty">${esc(tt('physical.noResults', 'No cards match.'))}</p>`;
    const shown = rows.slice(0, S.check.bindShown);
    const stats = new Map(checklistStats().sets.map((x) => [x.pack, x]));
    const groups = [];
    shown.forEach((row) => {
      const last = groups[groups.length - 1];
      if (last && last.pack === row.pack) last.rows.push(row);
      else groups.push({ pack: row.pack, name: row.packName, rows: [row] });
    });
    return `<p class="social-vis-hint">${esc(tt('physical.rowsShown', 'Showing {shown} of {total}', { shown: shown.length, total: rows.length }))}</p>
      ${groups.map((g) => {
        const st = stats.get(g.pack) || { owned: 0, total: 0 };
        return `<section class="phys-bind-set">
          <h3 class="phys-bind-head${st.total && st.owned >= st.total ? ' is-complete' : ''}" data-phys-set-head="${esc(g.pack)}">
            <span class="phys-bind-name">${esc(g.name || '—')}</span>
            <span class="phys-bind-count">${esc(bindSetCount(st))}</span>
            ${barHtml(st.owned, st.total)}
          </h3>
          <div class="phys-grid">${g.rows.map((r) => bindTileHtml(r.no)).join('')}</div>
        </section>`;
      }).join('')}
      ${rows.length > shown.length ? `<button type="button" class="btn-ghost" data-phys-bind-more>${esc(tt('physical.showMore', 'Show more'))}</button>` : ''}`;
  }

  function binderStatsHtml() {
    const st = checklistStats();
    const saving = S.saveState === 'saving'
      ? tt('physical.saving', 'Saving…')
      : (S.saveState === 'saved' ? tt('physical.saved', 'All changes saved') : '');
    return `<div class="phys-stat">
        <span class="phys-stat-label">${esc(tt('physical.allCards', 'All cards'))}</span>
        <span class="phys-stat-num">${esc(bindSetCount(st))}</span>
        ${barHtml(st.owned, st.total)}
      </div>
      <p class="phys-save-state" aria-live="polite">${esc(saving)}</p>`;
  }

  function binderTabHtml() {
    const st = checklistStats();
    const opt = (v, label, cur) => `<option value="${esc(v)}"${v === cur ? ' selected' : ''}>${esc(label)}</option>`;
    return `
      <p class="social-vis-hint">${esc(tt('physical.binderHint', 'Every card, grouped by set. Owned cards are in full colour; the rest are greyed out.'))}</p>
      <div class="phys-stats" id="physical-bind-stats">${binderStatsHtml()}</div>
      <div class="phys-toolbar">
        <div class="field"><label for="physical-bind-q">${esc(tt('physical.searchChecklist', 'Search by name, card number, set or rarity'))}</label>
          <input id="physical-bind-q" type="search" autocomplete="off" value="${esc(S.check.q)}"></div>
        <div class="field phys-field-sm"><label for="physical-bind-set">${esc(tt('physical.colSet', 'Set'))}</label>
          <span class="llc-select-wrap"><select id="physical-bind-set">
            ${opt('', tt('physical.allSets', 'All sets'), S.check.set)}
            ${st.sets.map((x) => opt(x.pack, x.name, S.check.set)).join('')}
          </select></span></div>
        <div class="field phys-field-sm"><label for="physical-bind-show">${esc(tt('physical.owned', 'Owned'))}</label>
          <span class="llc-select-wrap"><select id="physical-bind-show">
            ${opt('all', tt('physical.all', 'All'), S.check.show)}
            ${opt('owned', tt('physical.owned', 'Owned'), S.check.show)}
            ${opt('missing', tt('physical.missing', 'Missing'), S.check.show)}
          </select></span></div>
        ${S.self ? `<button type="button" class="btn-ghost" data-phys-edit>${esc(S.editing ? tt('physical.done', 'Done') : tt('profile.edit', 'Edit'))}</button>` : ''}
      </div>
      <div class="phys-bind" id="physical-bind-area">${binderGridHtml()}</div>`;
  }

  function renderBinderGrid() {
    const area = document.getElementById('physical-bind-area');
    if (area) area.innerHTML = binderGridHtml();
  }

  /** Refresh the card-list totals and the one set heading a quantity change touched. */
  function renderBinderStats(no) {
    const box = document.getElementById('physical-bind-stats');
    if (!box) return;
    box.innerHTML = binderStatsHtml();
    const sum = document.querySelector('#physical-body > .phys-summary');
    if (sum) sum.textContent = summaryText(S.summary);
    if (!no) return;
    const row = (_catalog || []).find((r) => r.no === no);
    if (!row) return;
    const st = checklistStats().sets.find((x) => x.pack === row.pack);
    const head = Array.from(document.querySelectorAll('#physical-bind-area [data-phys-set-head]'))
      .find((h) => h.getAttribute('data-phys-set-head') === row.pack);
    if (!st || !head) return;
    head.classList.toggle('is-complete', st.owned >= st.total);
    head.querySelector('.phys-bind-count').textContent = bindSetCount(st);
    const fill = head.querySelector('.phys-bar-fill');
    if (fill) fill.style.width = `${(st.total ? (st.owned / st.total) * 100 : 0).toFixed(2)}%`;
  }

  function renderStats() {
    const box = document.getElementById('physical-stats');
    if (!box) return;
    const det = document.getElementById('physical-sets');
    if (det) S.check.setsOpen = det.open;
    box.innerHTML = statsHtml();
    const sum = document.querySelector('#physical-body > .phys-summary');
    if (sum) sum.textContent = summaryText(S.summary);
  }
  function renderSheet() {
    const area = document.getElementById('physical-sheet-area');
    if (area) area.innerHTML = sheetHtml();
  }

  function recountSummary() {
    let total = 0;
    S.cards.forEach((q) => { total += q; });
    S.summary = { unique: S.cards.size, total };
  }

  /**
   * Change how many copies of one card are held (0 = none): update the view now, save shortly
   * after together with the other changes. Ticking a box is "1 copy"; the stepper and the number
   * box set any amount up to the per-card maximum.
   */
  function setSheetQty(no, qty) {
    if (!S || !S.self) return;
    let next = Math.round(Number(qty));
    if (!Number.isFinite(next)) next = 0;
    next = Math.max(0, Math.min(S.maxQty, next));
    const cur = S.cards.get(no) || 0;
    if (next !== cur) {
      if (next > 0) {
        S.cards.set(no, next);
        S.order = [no].concat(S.order.filter((x) => x !== no));
      } else {
        S.stash.set(no, cur);
        S.cards.delete(no);
        S.order = S.order.filter((x) => x !== no);
      }
      S.pend.set(no, next);
      S.saveState = 'saving';
      recountSummary();
    }
    syncSheetRow(no);
    renderStats();
    renderBinderStats(no);
    refreshProfileSection();
    if (S.pend.size) {
      clearTimeout(S.saveTimer);
      S.saveTimer = setTimeout(flushChecklist, SAVE_DELAY_MS);
    }
  }

  /** Ticking gives one copy (or the amount held before an untick that is not saved yet). */
  function toggleCheck(no, on) {
    if (!S || !S.self) return;
    setSheetQty(no, on ? (S.stash.get(no) || 1) : 0);
  }

  function syncSheetRow(no) {
    const tr = Array.from(document.querySelectorAll('#physical-body [data-row]')).find((r) => r.getAttribute('data-row') === no);
    if (!tr) return;
    const qty = S.cards.get(no) || 0;
    tr.classList.toggle('is-owned', qty > 0);
    const box = tr.querySelector('[data-phys-check]');
    if (box) box.checked = qty > 0;
    const input = tr.querySelector('[data-phys-sheet-qty]');
    if (input) input.value = String(qty);
    const less = tr.querySelector('[data-phys-sheet-step="-1"]');
    const more = tr.querySelector('[data-phys-sheet-step="1"]');
    if (less) less.disabled = qty <= 0;
    if (more) more.disabled = qty >= S.maxQty;
    const badge = tr.querySelector('[data-phys-badge]');
    if (badge) { badge.textContent = `×${qty}`; badge.hidden = qty <= 0; }
  }

  /** Send queued quantity changes, at most SAVE_BATCH cards per request. */
  async function flushChecklist() {
    const st = S;
    if (!st || !st.self || !st.pend.size) return;
    clearTimeout(st.saveTimer);
    if (_busy) { st.saveTimer = setTimeout(flushChecklist, 300); return; }
    _busy = true;
    const batch = Array.from(st.pend.entries()).slice(0, SAVE_BATCH);
    batch.forEach(([no]) => st.pend.delete(no));
    try {
      const res = await accountPost('physical_set_many', { cards: batch.map(([no, qty]) => ({ card_no: no, qty })) });
      batch.forEach(([no]) => st.stash.delete(no));
      if (res && res.timeline) {
        st.timeline = { entries: res.timeline.entries || [], next: res.timeline.next_before || null };
      }
      _busy = false;
      if (st.pend.size) {
        flushChecklist();
      } else if (S === st) {
        st.saveState = 'saved';
        renderStats();
        renderBinderStats();
      }
    } catch (e) {
      _busy = false;
      // The view may now be ahead of the server: reload what is really saved.
      const msg = (e && e.message) || tt('social.error', 'Something went wrong');
      if (S === st) {
        await openCollection(st.ownerId, st.tab === 'binder' ? 'binder' : 'checklist');
        if (S) { S.error = msg; render(); }
      }
    }
  }

  function render() {
    const body = document.getElementById('physical-body');
    if (!body || !S) return;
    const owner = S.self
      ? ''
      : `<p class="phys-owner">${esc(tt('physical.ownerTitle', "{name}'s physical collection", { name: S.ownerName || 'Player' }))}</p>`;
    let tab = '';
    if (S.tab === 'timeline') tab = timelineTabHtml();
    else if (S.tab === 'add' && S.self) tab = addTabHtml();
    else if (S.tab === 'checklist') tab = checklistTabHtml();
    else if (S.tab === 'binder') tab = binderTabHtml();
    else tab = cardsTabHtml();
    body.innerHTML = `
      ${owner}
      <p class="phys-summary">${esc(summaryText(S.summary))}</p>
      <p class="social-vis-hint">${esc(tt('physical.note', 'Real-life cards only. These cannot be used in decks or matches.'))}</p>
      <div class="social-tabs phys-tabs" role="tablist">
        ${tabBtn('cards', tt('physical.tabCards', 'Cards'))}
        ${tabBtn('binder', tt('physical.tabBinder', 'Card list'))}
        ${tabBtn('checklist', tt('physical.tabChecklist', 'Checklist'))}
        ${tabBtn('timeline', tt('physical.tabTimeline', 'Timeline'))}
        ${S.self ? tabBtn('add', tt('physical.addCards', 'Add cards')) : ''}
      </div>
      <p class="social-err" id="physical-err">${esc(S.error)}</p>
      ${S.notice ? `<p class="phys-notice" id="physical-notice">${esc(S.notice)}</p>` : ''}
      <div class="phys-tab-body">${tab}</div>`;
  }

  /** Re-render only the search results and tray, so the search box keeps focus while typing. */
  function renderAddParts() {
    const results = document.getElementById('physical-results');
    const tray = document.getElementById('physical-tray');
    if (results) results.innerHTML = addResultsHtml();
    if (tray) tray.innerHTML = addTrayHtml();
  }

  /** Fold a write response into the view state. */
  function applyWrite(res, removedNo) {
    (res.rows || []).forEach((row) => {
      const no = String(row.card_no || '');
      if (!no) return;
      S.cards.set(no, Number(row.qty || 0));
      S.order = [no].concat(S.order.filter((x) => x !== no));
    });
    if (removedNo && !(res.rows || []).some((r) => String(r.card_no) === removedNo)) {
      S.cards.delete(removedNo);
      S.order = S.order.filter((x) => x !== removedNo);
    }
    if (res.summary) S.summary = res.summary;
    if (res.timeline) {
      S.timeline = { entries: res.timeline.entries || [], next: res.timeline.next_before || null };
    }
    refreshProfileSection();
  }

  async function commitStaged() {
    if (_busy || !S || !S.self || !stagedTotal()) return;
    const cards = [];
    S.staged.forEach((qty, no) => cards.push({ card_no: no, qty }));
    _busy = true;
    S.error = '';
    S.notice = '';
    renderAddParts();
    try {
      const res = await accountPost('physical_add', { cards });
      S.staged = new Map();
      applyWrite(res);
      S.notice = tt('physical.added', 'Added {n} cards.', { n: Number(res.added || 0) });
    } catch (e) {
      S.error = (e && e.message) || tt('social.error', 'Something went wrong');
    }
    _busy = false;
    render();
  }

  async function setQty(no, qty) {
    if (_busy || !S || !S.self) return;
    const next = Math.max(0, Math.min(S.maxQty, Number(qty)));
    _busy = true;
    S.error = '';
    S.notice = '';
    try {
      const res = await accountPost('physical_set', { card_no: no, qty: next });
      applyWrite(res, next === 0 ? no : null);
    } catch (e) {
      S.error = (e && e.message) || tt('social.error', 'Something went wrong');
    }
    _busy = false;
    render();
  }

  async function loadMoreTimeline() {
    if (_busy || !S || !S.timeline.next) return;
    _busy = true;
    try {
      const res = await accountPost('physical_timeline', { user_id: S.ownerId, before: S.timeline.next });
      const tl = res.timeline || {};
      S.timeline.entries = S.timeline.entries.concat(tl.entries || []);
      S.timeline.next = tl.next_before || null;
    } catch (e) {
      S.error = (e && e.message) || tt('social.error', 'Something went wrong');
    }
    _busy = false;
    render();
  }

  function onBodyClick(ev) {
    if (!S) return;
    const t = ev.target;
    const tab = t.closest('[data-phys-tab]');
    if (tab) {
      flushChecklist();
      S.tab = tab.getAttribute('data-phys-tab');
      S.error = '';
      S.notice = '';
      S.shown = GRID_PAGE;
      S.check.shown = SHEET_PAGE;
      S.check.bindShown = GRID_PAGE;
      render();
      return;
    }
    const setBtn = t.closest('[data-phys-set]');
    if (setBtn) { setQty(setBtn.getAttribute('data-phys-set'), setBtn.getAttribute('data-qty')); return; }
    const unstage = t.closest('[data-phys-unstage]');
    if (unstage) {
      const no = unstage.getAttribute('data-phys-unstage');
      const n = (S.staged.get(no) || 0) - 1;
      if (n > 0) S.staged.set(no, n); else S.staged.delete(no);
      renderAddParts();
      return;
    }
    const stage = t.closest('[data-phys-stage]');
    if (stage) {
      const no = stage.getAttribute('data-phys-stage');
      const room = S.maxQty - (S.cards.get(no) || 0);
      const n = Math.min(room, (S.staged.get(no) || 0) + 1);
      if (n > 0) S.staged.set(no, n);
      renderAddParts();
      return;
    }
    const deckPick = t.closest('[data-phys-deck-pick]');
    if (deckPick) { pickDeckCard(deckPick.getAttribute('data-phys-deck-pick'), 1); return; }
    const deckUnpick = t.closest('[data-phys-deck-unpick]');
    if (deckUnpick) { pickDeckCard(deckUnpick.getAttribute('data-phys-deck-unpick'), -1); return; }
    if (t.closest('[data-phys-deck-add]')) { commitDeck(); return; }
    if (t.closest('[data-phys-commit]')) { commitStaged(); return; }
    if (t.closest('[data-phys-clear]')) { S.staged = new Map(); renderAddParts(); return; }
    if (t.closest('[data-phys-edit]')) { S.editing = !S.editing; render(); return; }
    if (t.closest('[data-phys-more]')) { S.shown += GRID_PAGE; render(); return; }
    if (t.closest('[data-phys-tl-more]')) { loadMoreTimeline(); return; }
    const step = t.closest('[data-phys-sheet-step]');
    if (step) {
      const no = step.getAttribute('data-no');
      setSheetQty(no, (S.cards.get(no) || 0) + Number(step.getAttribute('data-phys-sheet-step')));
      return;
    }
    if (t.closest('[data-phys-bind-more]')) { S.check.bindShown += GRID_PAGE; renderBinderGrid(); return; }
    if (t.closest('[data-phys-sheet-more]')) { S.check.shown += SHEET_PAGE; renderSheet(); return; }
    const pick = t.closest('[data-phys-pick-set]');
    if (pick) {
      S.check.set = pick.getAttribute('data-phys-pick-set');
      S.check.shown = SHEET_PAGE;
      const det = document.getElementById('physical-sets');
      if (det) S.check.setsOpen = det.open;
      render();
      return;
    }
    const card = t.closest('[data-phys-inspect]');
    if (card) inspectCard(card.getAttribute('data-phys-inspect'));
  }

  function onBodyInput(ev) {
    if (!S) return;
    if (ev.target.id === 'physical-search') {
      S.query = ev.target.value;
      renderAddParts();
    } else if (ev.target.id === 'physical-check-q') {
      S.check.q = ev.target.value;
      S.check.shown = SHEET_PAGE;
      renderSheet();
    } else if (ev.target.id === 'physical-bind-q') {
      S.check.q = ev.target.value;
      S.check.bindShown = GRID_PAGE;
      renderBinderGrid();
    } else if (ev.target.id === 'physical-filter') {
      S.filter = ev.target.value;
      S.shown = GRID_PAGE;
      const pos = ev.target.selectionStart;
      render();
      const again = document.getElementById('physical-filter');
      if (again) {
        again.focus();
        try { again.setSelectionRange(pos, pos); } catch (e) { /* search inputs may refuse */ }
      }
    }
  }

  function onBodyChange(ev) {
    if (!S) return;
    const el = ev.target;
    if (el.id === 'physical-deck') {
      S.deck = el.value;
      S.deckPicks = new Map();
      renderDeckPanel();
      return;
    }
    const no = el.getAttribute && el.getAttribute('data-phys-check');
    if (no) { toggleCheck(no, !!el.checked); return; }
    const sheetNo = el.getAttribute && el.getAttribute('data-phys-sheet-qty');
    if (sheetNo) {
      setSheetQty(sheetNo, el.value === '' ? 0 : el.value);
      el.value = String(S.cards.get(sheetNo) || 0);
      return;
    }
    const cardNo = el.getAttribute && el.getAttribute('data-phys-qty-input');
    if (cardNo) { setQty(cardNo, el.value === '' ? 0 : Math.round(Number(el.value) || 0)); return; }
    const stageNo = el.getAttribute && el.getAttribute('data-phys-stage-qty');
    if (stageNo) {
      const room = S.maxQty - (S.cards.get(stageNo) || 0);
      const n = Math.max(0, Math.min(room, Math.round(Number(el.value) || 0)));
      if (n > 0) S.staged.set(stageNo, n); else S.staged.delete(stageNo);
      renderAddParts();
      return;
    }
    if (el.id === 'physical-bind-set' || el.id === 'physical-bind-show') {
      if (el.id === 'physical-bind-set') S.check.set = el.value;
      else S.check.show = el.value;
      S.check.bindShown = GRID_PAGE;
      renderBinderGrid();
      return;
    }
    if (el.id === 'physical-check-set' || el.id === 'physical-check-show') {
      if (el.id === 'physical-check-set') S.check.set = el.value;
      else S.check.show = el.value;
      S.check.shown = SHEET_PAGE;
      renderStats();
      renderSheet();
    }
  }

  global.TCGPhysical = {
    profileSectionHtml,
    bindProfileSection,
    open: openCollection,
    close: closeCollection,
    searchCatalog,
  };
})(window);
