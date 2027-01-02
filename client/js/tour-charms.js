/**
 * Live Tour — idol charms (client).
 *
 * Every idol has one charm: an object with her face in it. An account unlocks a charm by building
 * bond with the idol, takes one along when a Tour starts, and levels it up by winning with it.
 * The rules and numbers live on the server (src/Game/Tour/TourCharms.php); this file only draws:
 * the charm icons, the picker on the Setup screen, the gallery, the chip on the run screens, the
 * lines on the result card and the Summary, the "Use charm" button on the match board, and the
 * message with a sound when a charm is unlocked or levels up after a Tour.
 *
 * tour-mode.js owns the screens and calls in here; it hands over its own helpers with bind().
 */
(function (global) {
  'use strict';

  const ART_VERSION = 1;
  const GROUPS = ['muse', 'aqours', 'niji', 'liella', 'hasu', 'rival'];
  const SLOTS = ['left', 'center', 'right'];
  const SEEN_KEY = 'lltcg_tour_charm_news_v1';

  let env = null;
  let art = null;
  let artLoading = null;
  let clipSeq = 0;
  /** What the account has: {state: idle|loading|ready|signin|error, rows: [...]}. */
  let acct = { state: 'idle', rows: [] };
  /** The account's permanent upgrade levels ({id: level}), read with the charms. */
  let upLevels = {};
  let decks = [];
  let acctSeq = 0;
  let newsQueue = [];
  let matchTimer = null;
  let matchMenuOpen = false;

  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const tx = (path, vars) => (env ? env.tx(path, vars) : '');

  function bind(helpers) {
    env = helpers;
    void loadArt();
  }

  function loadArt() {
    if (art) return Promise.resolve(art);
    if (!artLoading) {
      artLoading = fetch('./tour_charms_art.json?v=' + ART_VERSION, { cache: 'force-cache' })
        .then((r) => (r.ok ? r.json() : {}))
        .then((d) => { art = d || {}; if (env && env.rerender) env.rerender(); return art; })
        .catch(() => { artLoading = null; return {}; });
    }
    return artLoading;
  }

  // ── Words ────────────────────────────────────────────

  function groupLabel(g) {
    switch (g) {
      case 'muse': return tx(['charms', 'gMuse']);
      case 'aqours': return tx(['charms', 'gAqours']);
      case 'niji': return tx(['charms', 'gNiji']);
      case 'liella': return tx(['charms', 'gLiella']);
      case 'hasu': return tx(['charms', 'gHasu']);
      default: return tx(['charms', 'gRival']);
    }
  }

  /** The group whose deck a rival's bond is earned with (the server names it by its pool group). */
  function deckLabel(deck) {
    if (deck === 'Sunshine') return groupLabel('aqours');
    if (deck === 'Superstar') return groupLabel('liella');
    return groupLabel('muse');
  }

  function slotLabel(slot) {
    if (slot === 'left') return tx(['charms', 'slotLeft']);
    if (slot === 'right') return tx(['charms', 'slotRight']);
    return tx(['charms', 'slotCenter']);
  }

  function name(id) {
    return tx(['charmName', String(id || '')]) || String(id || '');
  }

  /** The numbers of level lv, as the placeholders of a description. */
  function varsAt(p, lv) {
    const out = {};
    Object.keys(p || {}).forEach((k) => {
      const row = p[k];
      out[k] = Array.isArray(row) ? row[Math.max(0, Math.min(row.length - 1, lv - 1))] : row;
    });
    return out;
  }

  /** What a charm does at level lv; the lines later levels add are listed under it. */
  function descHtml(row, lv) {
    const id = String(row.id);
    const at = Math.max(1, Number(lv) || 1);
    let h = '<p class="tour-charm-desc">' + esc(tx(['charmDesc', id], varsAt(row.p, at))) + '</p>';
    const v2 = varsAt(row.p, Math.max(at, 2));
    const v3 = varsAt(row.p, Math.max(at, 3));
    // A level without a line of its own raises a number of the description: say which, as "15 \u2192 20".
    const raw = String(tx(['charmDesc', id]) || '');
    const raw2 = String(tx(['charmL2', id]) || '');
    const steps = (L) => {
      const a = varsAt(row.p, L - 1);
      const b = varsAt(row.p, L);
      const out = [];
      // Level 3 may also raise a number that the level 2 line introduced.
      (L === 3 ? raw + ' ' + raw2 : raw).replace(/\{([A-Za-z0-9_]+)\}(%?)/g, (m, k, pct) => {
        if (k in a && a[k] !== b[k]) out.push(a[k] + pct + ' \u2192 ' + b[k] + pct);
        return m;
      });
      return out.join(', ');
    };
    const more = [[2, tx(['charmL2', id], v2)], [3, tx(['charmL3', id], v3)]]
      .map((m) => [m[0], [steps(m[0]), m[1]].filter(Boolean).join(' \u00b7 ')])
      .filter((m) => m[1]);
    const sub = row.sub;
    if (sub && sub.t) {
      const g = { Sunshine: 'aqours', Superstar: 'liella' }[sub.group] || 'muse';
      const unit = sub.unit ? (global.LLTCG_I18N && global.LLTCG_I18N.subunitLocaleName ? global.LLTCG_I18N.subunitLocaleName(sub.unit) : String(sub.unit)) : groupLabel(g);
      more.push([Number(sub.lv) || 3, tx(['charmSub', String(sub.t)], { unit, min: sub.min, n: sub.n, medals: sub.medals }), tx(['charms', 'maxBonus'])]);
    }
    if (more.length) {
      h += '<ul class="tour-charm-more">' + more.map((m) => '<li class="' + (at >= m[0] ? 'is-on' : 'is-off') + '">'
        + '<span class="tour-charm-lvtag">' + esc(m[2] || tx(['charms', 'atLevel'], { n: m[0] })) + '</span> ' + esc(m[1]) + '</li>').join('') + '</ul>';
    }
    return h;
  }

  function levelText(lv) {
    return tx(['charms', 'level'], { n: Math.max(1, Number(lv) || 1) });
  }

  // ── Icon ─────────────────────────────────────────────

  /** The charm: its object with the idol's face in the window. */
  function iconHtml(id, cls) {
    const key = String(id || '');
    const a = art && art[key];
    const face = './assets/tour/charms/' + encodeURIComponent(key) + '.webp';
    const klass = 'tour-charm-ico' + (cls ? ' ' + cls : '');
    if (!a || !Array.isArray(a.win)) {
      return '<span class="' + klass + ' is-plain" aria-hidden="true"><img src="' + face + '" alt="" loading="lazy"></span>';
    }
    const cx = Number(a.win[0]) || 50;
    const cy = Number(a.win[1]) || 50;
    const r = Number(a.win[2]) || 24;
    const clip = 'tcc' + (++clipSeq);
    return '<svg class="' + klass + '" viewBox="0 0 100 100" aria-hidden="true" focusable="false">'
      + String(a.back || '')
      + '<clipPath id="' + clip + '"><circle cx="' + cx + '" cy="' + cy + '" r="' + r + '"/></clipPath>'
      + '<circle cx="' + cx + '" cy="' + cy + '" r="' + r + '" fill="#fff"/>'
      + '<image href="' + face + '" x="' + (cx - r) + '" y="' + (cy - r) + '" width="' + (2 * r) + '" height="' + (2 * r) + '"'
      + ' clip-path="url(#' + clip + ')" preserveAspectRatio="xMidYMid slice"/>'
      + String(a.front || '')
      + '</svg>';
  }

  // ── The account's charms ─────────────────────────────

  function signedIn() {
    return !!(env && env.signedIn && env.signedIn());
  }

  /** Ask the server for the account's charms (bond, levels). Redraws the screen when they arrive. */
  async function load(force) {
    if (!signedIn()) { acct = { state: 'signin', rows: [] }; return; }
    if (!force && (acct.state === 'ready' || acct.state === 'loading')) return;
    // Screens ask while they draw, and an answer draws them again: after a failure, wait a little.
    if (!force && acct.state === 'error' && Date.now() - acct.at < 15000) return;
    const mine = ++acctSeq;
    acct = { state: 'loading', rows: acct.rows };
    let rows = null;
    try {
      const d = await global.apiPost('tour_meta', {}, { silent: true });
      // A server from before charms answers without the list: that reads as "none yet", not as an error.
      if (d && d.success === true && d.meta) rows = Array.isArray(d.meta.charms) ? d.meta.charms : [];
      if (rows) {
        decks = Array.isArray(d.meta.decks) ? d.meta.decks.map(String) : [];
        upLevels = {};
        (Array.isArray(d.meta.upgrades) ? d.meta.upgrades : []).forEach((u) => { if (u && u.id) upLevels[String(u.id)] = Number(u.level) || 0; });
      }
    } catch (e) { /* shown as an error below */ }
    if (mine !== acctSeq) return;
    acct = rows ? { state: 'ready', rows } : { state: 'error', rows: [], at: Date.now() };
    if (env && env.rerender) env.rerender();
  }

  /** True when the account has cleared a Tour with this starter deck. */
  function deckCleared(key) {
    return signedIn() && decks.indexOf(String(key)) >= 0;
  }

  function forget() {
    acctSeq++;
    decks = [];
    acct = { state: 'idle', rows: [] };
  }

  function rowOf(id) {
    return acct.rows.find((r) => r && String(r.id) === String(id)) || null;
  }

  function unlockedRows() {
    return acct.rows.filter((r) => r && r.unlocked);
  }

  function waitHtml() {
    return '<div class="tour-wait" role="status"><span class="tour-spinner" aria-hidden="true"></span>'
      + '<span>' + esc(tx(['common', 'loading'])) + '</span></div>';
  }

  // ── Setup: the charm taken along ─────────────────────

  /** The charm choice of the setup screen, or (mode 'swap') of the break between maps. */
  function pickerHtml(selected, mode, exclude) {
    const swap = mode === 'swap';
    const spare = mode === 'spare';
    const act = swap ? 'charm-swap' : (spare ? 'charm-spare' : 'charm-pick');
    const title = swap ? tx(['charms', 'swapTitle']) : (spare ? tx(['charms', 'spareTitle']) : tx(['charms', 'pick']));
    // The spare pocket is only offered once there is something to put in it.
    if (spare && (acct.state !== 'ready' || !signedIn() || unlockedRows().filter((r) => String(r.id) !== String(exclude || '')).length === 0)) return '';
    let body;
    if (acct.state === 'signin' || !signedIn()) {
      body = '<p class="tour-note">' + esc(tx(['charms', 'pickSignIn'])) + '</p>';
    } else if (acct.state === 'loading' || acct.state === 'idle') {
      body = waitHtml();
    } else if (acct.state === 'error') {
      body = '<p class="tour-note is-bad" role="alert">' + esc(tx(['error', 'network'])) + ' '
        + '<button type="button" class="tour-link" data-tour-act="charms-retry">' + esc(tx(['common', 'retry'])) + '</button></p>';
    } else {
      const rows = unlockedRows().filter((r) => !spare || String(r.id) !== String(exclude || ''));
      if (!rows.length) {
        body = '<p class="tour-note">' + esc(tx(['charms', 'pickEmpty'])) + '</p>';
      } else {
        const sel = rows.some((r) => String(r.id) === String(selected)) ? String(selected) : '';
        body = '<p class="tour-note">' + esc(swap ? tx(['charms', 'swapHint']) : (spare ? tx(['charms', 'spareHint']) : tx(['charms', 'pickHint']))) + '</p>'
          + '<div class="tour-charm-picks" role="radiogroup" aria-label="' + esc(title) + '">'
          + '<button type="button" class="tour-charm-pick is-none' + (sel === '' ? ' is-on' : '') + '" role="radio" aria-checked="' + (sel === '' ? 'true' : 'false') + '"'
          + ' data-tour-act="' + act + '" data-tour-key=""><span class="tour-charm-ico is-empty" aria-hidden="true"></span>'
          + '<span class="tour-charm-pick-name">' + esc(tx(['charms', 'pickNone'])) + '</span></button>'
          + rows.map((r) => {
            const on = sel === String(r.id);
            return '<button type="button" class="tour-charm-pick' + (on ? ' is-on' : '') + '" role="radio" aria-checked="' + (on ? 'true' : 'false') + '"'
              + ' data-tour-act="' + act + '" data-tour-key="' + esc(r.id) + '" aria-label="' + esc(name(r.id) + ', ' + levelText(r.lv)) + '">'
              + iconHtml(r.id)
              + '<span class="tour-charm-pick-name" aria-hidden="true">' + esc(name(r.id)) + '</span>'
              + '<span class="tour-chip tour-charm-lv" aria-hidden="true">' + esc(levelText(r.lv)) + '</span></button>';
          }).join('') + '</div>';
        const row = sel ? rowOf(sel) : null;
        if (row) {
          body += '<div class="tour-charm-chosen" aria-live="polite"><p class="tour-charm-name">' + esc(name(row.id)) + ' <span class="tour-chip tour-charm-lv">' + esc(levelText(row.lv)) + '</span></p>'
            + descHtml(row, row.lv) + '</div>';
        }
      }
    }
    return '<section class="tour-card tour-charm-setup"><h3 class="tour-h3">' + esc(title) + '</h3>'
      + body
      + (signedIn() ? '<p class="tour-skip"><button type="button" class="tour-link" data-tour-act="to-charms">' + esc(tx(['charms', 'all'])) + '</button></p>' : '')
      + '</section>';
  }

  // ── Gallery ──────────────────────────────────────────

  function howText(row) {
    const deck = deckLabel(String(row.deck || ''));
    if (row.by === 'boss') return tx(['charms', 'howBoss'], { deck });
    if (row.by === 'elite') return tx(['charms', 'howElite'], { deck });
    if (row.by === 'match') return tx(['charms', 'howMatch'], { deck });
    const idol = tx(['idol', String(row.id)]) || String(row.id);
    return tx(['charms', 'howStage'], { idol });
  }

  function barHtml(n, need, label) {
    const pct = need > 0 ? Math.max(0, Math.min(100, Math.round(n / need * 100))) : 0;
    return '<div class="tour-charm-bar" role="img" aria-label="' + esc(label) + '"><span style="width:' + pct + '%"></span></div>';
  }

  function cardHtml(row) {
    const id = String(row.id);
    const need = Number(row.need) || 0;
    const bond = Math.min(need, Number(row.bond) || 0);
    let foot;
    if (row.unlocked) {
      foot = '<p class="tour-charm-foot">' + esc(row.next == null
        ? tx(['charms', 'levelMax'])
        : tx(['charms', 'toNext'], { n: Math.max(0, Number(row.next) - (Number(row.use) || 0)) })) + '</p>';
    } else {
      const label = tx(['charms', 'bond'], { n: bond, need });
      foot = barHtml(bond, need, label)
        + '<p class="tour-charm-foot"><span class="tour-charm-bondn">' + esc(label) + '</span> ' + esc(howText(row)) + '</p>';
    }
    return '<li class="tour-charm-card' + (row.unlocked ? ' is-open' : ' is-locked') + '">'
      + '<div class="tour-charm-art">' + iconHtml(id) + '</div>'
      + '<div class="tour-charm-body">'
      + '<p class="tour-charm-name">' + esc(name(id)) + ' <span class="tour-chip tour-charm-lv">'
      + esc(row.unlocked ? levelText(row.lv) : tx(['charms', 'locked'])) + '</span></p>'
      + descHtml(row, row.unlocked ? row.lv : 1)
      + foot
      + '</div></li>';
  }

  function galleryHtml() {
    const head = env.headHtml(tx(['charms', 'title']), 'charms-back', tx(['setup', 'back']));
    let body;
    if (acct.state === 'signin' || !signedIn()) {
      body = '<p class="tour-note" role="status">' + esc(tx(['charms', 'pickSignIn'])) + '</p>';
    } else if (acct.state === 'error') {
      body = '<div class="tour-wait" role="alert"><p>' + esc(tx(['error', 'network'])) + '</p></div>'
        + '<div class="tour-bar">' + env.btnHtml(tx(['common', 'retry']), 'charms-retry', 'primary') + '</div>';
    } else if (acct.state !== 'ready') {
      body = waitHtml();
    } else {
      const open = unlockedRows().length;
      body = '<p class="tour-tagline">' + esc(tx(['charms', 'sub'])) + ' ' + esc(tx(['charms', 'when'])) + '</p>'
        + '<p class="tour-charm-count"><span class="tour-chip">' + esc(tx(['charms', 'count'], { n: open, total: acct.rows.length })) + '</span></p>';
      GROUPS.forEach((g) => {
        const rows = acct.rows.filter((r) => r && r.g === g);
        if (!rows.length) return;
        body += '<section class="tour-card tour-charm-group"><h3 class="tour-h3">' + esc(groupLabel(g)) + '</h3>'
          + '<ul class="tour-charm-list">' + rows.map(cardHtml).join('') + '</ul></section>';
      });
    }
    return '<div class="tour-view tour-view--charms">' + head + body + '</div>';
  }

  // ── On a run ─────────────────────────────────────────

  /** The row a run's charm needs for its words: the run view carries id, level and numbers. */
  function runRow(run) {
    const c = run && run.charm;
    return c && c.id ? { id: String(c.id), lv: Number(c.lv) || 1, p: c.p || {}, sub: c.sub || null } : null;
  }

  function hudHtml(run) {
    const row = runRow(run);
    if (!row) return '';
    const uses = run.charm.uses;
    const tip = tx(['charmDesc', row.id], varsAt(row.p, row.lv));
    return '<div class="tour-perks tour-charm-hud"><span class="tour-label">' + esc(tx(['charms', 'pick'])) + '</span>'
      + '<span class="tour-charm-chipbox" title="' + esc(tip) + '">' + iconHtml(row.id, 'is-sm')
      + '<span class="tour-charm-hudname">' + esc(name(row.id)) + '</span>'
      + '<span class="tour-chip tour-charm-lv">' + esc(levelText(row.lv)) + '</span>'
      + (uses ? '<span class="tour-chip">' + esc(tx(['charms', 'usesLeft'], { n: Number(uses.left) || 0 })) + '</span>' : '')
      + '</span></div>';
  }

  /** The lines a charm adds to the result card of a match (or of a rest). */
  function resultHtml(run, lr) {
    const row = runRow(run);
    const c = lr && lr.charm;
    if (!row || !c) return '';
    const nm = name(row.id);
    const lines = [];
    const notes = Array.isArray(c.notes) ? c.notes.map(String) : [];
    if (Number(c.medals) > 0) lines.push(tx(['charmNote', 'medals'], { name: nm, n: Number(c.medals) }));
    if (Number(c.stamina) > 0) lines.push(tx(['charmNote', 'stamina'], { name: nm, n: Number(c.stamina) }));
    ['grow', 'close', 'encore', 'double', 'revive', 'retry', 'skip'].forEach((k) => {
      if (notes.indexOf(k) >= 0) lines.push(tx(['charmNote', k], { name: nm }));
    });
    return lines.filter(Boolean).map((t) => '<p class="tour-result-coins tour-result-charm">' + esc(t) + '</p>').join('');
  }

  /** What the charm just did outside a match (an item, a curse, Medals), as one line, or ''. */
  function popText(run) {
    const row = runRow(run);
    const pop = run && run.charm_pop;
    if (!row || !pop) return '';
    const nm = name(row.id);
    if (Number(pop.medals) > 0) return tx(['charms', 'popMedals'], { name: nm, n: Number(pop.medals) });
    if (pop.item) return tx(['charms', 'popItem'], { name: nm, item: env.toolName(pop.item) });
    if (pop.curse) {
      const curse = tx(['curseName', String(pop.curse)]);
      return tx(['charms', 'popCurse'], { name: nm, curse });
    }
    if (Array.isArray(pop.changed) && pop.changed.length) return tx(['charms', 'popChanged'], { name: nm });
    return '';
  }

  /** Say what the charm just did, once for each time it did something. */
  function notePop(run) {
    const pop = run && run.charm_pop;
    if (!pop || !pop.n || !run.run_id) return;
    const key = 'lltcg_tour_charm_pop_' + run.run_id;
    let seen = 0;
    try { seen = Number(global.sessionStorage.getItem(key)) || 0; } catch (e) { /* ignore */ }
    if (Number(pop.n) <= seen) return;
    try { global.sessionStorage.setItem(key, String(pop.n)); } catch (e) { /* ignore */ }
    const text = popText(run);
    if (text && run.status === 'active' && env.notifyOk) env.notifyOk(text, 4200);
  }

  /** Intermission: the bond earned so far, one chip for each idol. It is added when the Tour ends. */
  function bondHtml(run) {
    if (!run || run.mine === false) return '';
    let body;
    if (run.signed_in === false) {
      body = '<p class="tour-note">' + esc(tx(['charms', 'bondGuest'])) + '</p>';
    } else if (run.from_code) {
      body = '<p class="tour-note">' + esc(tx(['charms', 'bondCode'])) + '</p>';
    } else {
      // An idol whose charm is unlocked has all the bond there is.
      const got = run.bond || {};
      const ids = Object.keys(got).filter((id) => Number(got[id]) > 0 && !unlockedRows().some((r) => String(r.id) === id));
      if (!ids.length) return '';
      body = '<ul class="tour-bond-chips">' + ids.map((id) => '<li class="tour-bond-chip" title="' + esc(name(id)) + '">' + iconHtml(id, 'is-sm')
        + '<span class="tour-bond-who">' + esc(name(id)) + '</span> <span class="tour-bond-n">+' + Number(got[id]) + '</span></li>').join('') + '</ul>'
        + '<p class="tour-note">' + esc(tx(['charms', 'bondLater'])) + '</p>';
    }
    return '<section class="tour-card tour-bond"><h3 class="tour-h3">' + esc(tx(['charms', 'bondTitle'])) + '</h3>' + body + '</section>';
  }

  /** Summary: the bond this Tour earned, idol by idol. */
  function summaryHtml(run) {
    if (!run) return '';
    let body;
    const news = run.charm_news;
    if (run.signed_in === false) {
      body = '<p class="tour-note">' + esc(tx(['charms', 'bondGuest'])) + '</p>';
    } else if (run.from_code) {
      body = '<p class="tour-note">' + esc(tx(['charms', 'bondCode'])) + '</p>';
    } else if (run.charms === 'pending') {
      body = '<p class="tour-note" role="status"><span class="tour-spinner" aria-hidden="true"></span> ' + esc(tx(['charms', 'bondSaving'])) + '</p>';
    } else if (news && Array.isArray(news.bond) && news.bond.length) {
      body = '<ul class="tour-bond-list">' + news.bond.map((b) => {
        const need = Number(b.need) || 0;
        const to = Math.min(need, Number(b.to) || 0);
        const label = tx(['charms', 'bond'], { n: to, need });
        const done = to >= need;
        return '<li class="tour-bond-row' + (done ? ' is-done' : '') + '">' + iconHtml(b.id, 'is-sm')
          + '<span class="tour-bond-text"><span class="tour-bond-name">' + esc(name(b.id)) + '</span>'
          + barHtml(to, need, label) + '</span>'
          + '<span class="tour-chip">' + esc(done ? tx(['charms', 'unlockedTitle']) : label) + '</span></li>';
      }).join('') + '</ul>';
    } else {
      body = '<p class="tour-note">' + esc(tx(['charms', 'bondNone'])) + '</p>';
    }
    return '<section class="tour-card tour-bond"><h3 class="tour-h3">' + esc(tx(['charms', 'bondTitle'])) + '</h3>' + body + '</section>';
  }

  // ── Unlocked / level up: the message after a Tour ────

  function seenNews(runId) {
    try { return (JSON.parse(global.localStorage.getItem(SEEN_KEY) || '[]') || []).indexOf(runId) >= 0; } catch (e) { return false; }
  }

  function markNews(runId) {
    try {
      const list = JSON.parse(global.localStorage.getItem(SEEN_KEY) || '[]') || [];
      list.push(runId);
      global.localStorage.setItem(SEEN_KEY, JSON.stringify(list.slice(-40)));
    } catch (e) { /* ignore */ }
  }

  function sfx(id) {
    try { global.LLTCG_SFX?.play(id); } catch (e) { /* ignore */ }
  }

  function newsBox() {
    let box = $('overlay-tour-charm');
    if (!box) {
      box = document.createElement('div');
      box.id = 'overlay-tour-charm';
      box.className = 'tour-charm-pop';
      box.hidden = true;
      box.addEventListener('click', (ev) => {
        if (ev.target.closest && ev.target.closest('[data-charm-ok]')) nextNews();
      });
      document.body.appendChild(box);
    }
    return box;
  }

  function showNews() {
    const box = newsBox();
    const item = newsQueue[0];
    if (!item) {
      box.classList.remove('show');
      box.hidden = true;
      box.innerHTML = '';
      document.body.classList.remove('tour-charm-open');
      return;
    }
    const row = { id: item.id, lv: item.lv, p: item.p || (rowOf(item.id) || {}).p || {} };
    const unlocked = item.kind === 'unlock';
    box.innerHTML = '<div class="tour-charm-popcard is-' + (unlocked ? 'unlock' : 'level') + '" role="alertdialog" aria-modal="true" aria-labelledby="tour-charm-poptitle">'
      + '<div class="tour-charm-rays" aria-hidden="true"></div>'
      + '<p class="tour-charm-popkick" id="tour-charm-poptitle">' + esc(unlocked ? tx(['charms', 'unlockedTitle']) : tx(['charms', 'levelTitle'])) + '</p>'
      + '<div class="tour-charm-popart">' + iconHtml(item.id, 'is-xl') + '</div>'
      + '<p class="tour-charm-popname">' + esc(name(item.id)) + ' <span class="tour-chip tour-charm-lv">' + esc(levelText(item.lv)) + '</span></p>'
      + (Object.keys(row.p).length ? descHtml(row, item.lv) : '')
      + (unlocked ? '<p class="tour-note">' + esc(tx(['charms', 'unlockedSub'])) + '</p>' : '')
      + '<div class="tour-result-actions"><button type="button" class="tl-btn tl-btn-primary tour-btn" data-charm-ok>'
      + esc(tx(['charms', 'ok'])) + '</button></div>'
      + '</div>';
    box.hidden = false;
    document.body.classList.add('tour-charm-open');
    // Restart the entrance animation for each charm in the queue.
    box.classList.remove('show');
    void box.offsetWidth;
    box.classList.add('show');
    sfx(unlocked ? 'gacha_spot_ur' : 'gacha_spot_sr');
    try { box.querySelector('button')?.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
  }

  function nextNews() {
    newsQueue.shift();
    showNews();
  }

  /**
   * A Tour has ended and its bond was delivered: show each charm it unlocked, then each level-up,
   * one after the other, once for a run.
   */
  function celebrate(run) {
    const news = run && run.charm_news;
    if (!news || !run.run_id || run.mine === false || seenNews(run.run_id)) return;
    const items = [];
    (Array.isArray(news.unlocked) ? news.unlocked : []).forEach((id) => items.push({ kind: 'unlock', id: String(id), lv: 1 }));
    (Array.isArray(news.level) ? news.level : []).forEach((l) => {
      if (l && l.id) items.push({ kind: 'level', id: String(l.id), lv: Number(l.lv) || 2, p: run.charm && run.charm.id === l.id ? run.charm.p : null });
    });
    markNews(run.run_id);
    if (!items.length) return;
    const start = () => {
      const idle = newsQueue.length === 0;
      newsQueue = newsQueue.concat(items);
      if (idle) showNews();
    };
    // The numbers of a newly unlocked charm come with the account's list.
    forget();
    Promise.resolve(load(true)).then(start, start);
  }

  function celebrating() {
    return newsQueue.length > 0;
  }

  // ── The match board: use the charm ───────────────────

  function matchState() {
    const G = global.G;
    const s = G && G.gameState;
    const ch = s && s.tour && s.tour.charm;
    if (!ch || !ch.active || G.isSpectator || G.playerId !== 'p1') return null;
    const screen = $('screen-game');
    if (!screen || screen.hidden || s.status !== 'playing') return null;
    return { s, ch };
  }

  function slotChoices(m) {
    const mine = (m.s.players && m.s.players.p1 && m.s.players.p1.stage) || {};
    const theirs = (m.s.players && m.s.players.p2 && m.s.players.p2.stage) || {};
    return SLOTS.filter((slot) => theirs[slot] && (m.ch.active !== 'slot_both' || mine[slot])).map((slot) => ({
      slot,
      text: (m.ch.active === 'slot_both' ? (mine[slot].name_en || mine[slot].name || '') + ' ⇄ ' : '') + (theirs[slot].name_en || theirs[slot].name || ''),
    }));
  }

  function matchBox() {
    let box = $('tour-charm-match');
    if (!box) {
      box = document.createElement('div');
      box.id = 'tour-charm-match';
      box.className = 'tour-charm-match';
      box.hidden = true;
      box.addEventListener('click', onMatchClick);
      document.body.appendChild(box);
    }
    return box;
  }

  function onMatchClick(ev) {
    const btn = ev.target.closest && ev.target.closest('[data-charm-act]');
    if (!btn || btn.disabled) return;
    const act = btn.getAttribute('data-charm-act');
    if (act === 'open') { matchMenuOpen = !matchMenuOpen; paintMatch(true); return; }
    if (act === 'cancel') { matchMenuOpen = false; paintMatch(true); return; }
    if (act === 'use') {
      matchMenuOpen = false;
      const slot = btn.getAttribute('data-charm-slot') || '';
      paintMatch(true);
      if (typeof global.sendAct === 'function') void global.sendAct('tour_charm', slot ? { slot } : {});
    }
  }

  let lastMatchKey = '';

  function paintMatch(force) {
    const box = matchBox();
    const m = env ? matchState() : null;
    if (!m || (Number(m.ch.left) || 0) <= 0) {
      if (!box.hidden) { box.hidden = true; box.innerHTML = ''; }
      matchMenuOpen = false;
      lastMatchKey = '';
      return;
    }
    const phase = String(m.s.phase || '');
    const ready = m.s.active_player === 'p1' && (phase === 'main_first' || phase === 'main_second') && !m.s.pending_prompt;
    if (!ready) matchMenuOpen = false;
    const choices = m.ch.active === 'none' ? [] : slotChoices(m);
    const canUse = ready && (m.ch.active === 'none' || choices.length > 0);
    const key = [m.ch.id, m.ch.left, canUse, matchMenuOpen, choices.map((c) => c.slot + c.text).join('|')].join('~');
    if (!force && key === lastMatchKey && !box.hidden) return;
    lastMatchKey = key;
    const row = { id: String(m.ch.id), lv: Number(m.ch.lv) || 1 };
    let menu = '';
    if (matchMenuOpen && canUse) {
      menu = '<div class="tour-charm-menu" role="dialog" aria-label="' + esc(name(row.id)) + '">'
        + '<p class="tour-charm-menuname">' + esc(name(row.id)) + '</p>'
        + (choices.length
          ? '<p class="tour-charm-menuhint">' + esc(tx(['charms', 'chooseSlot'])) + '</p>' + choices.map((c) =>
            '<button type="button" class="tl-btn tl-btn-primary tour-btn" data-charm-act="use" data-charm-slot="' + c.slot + '">'
            + esc(slotLabel(c.slot) + ': ' + c.text) + '</button>').join('')
          : '<button type="button" class="tl-btn tl-btn-primary tour-btn" data-charm-act="use">' + esc(tx(['charms', 'use'])) + '</button>')
        + '<button type="button" class="tl-btn tl-btn-ghost tour-btn" data-charm-act="cancel">' + esc(tx(['charms', 'cancel'])) + '</button>'
        + '</div>';
    }
    box.innerHTML = menu
      + '<button type="button" class="tour-charm-fab' + (canUse ? ' is-ready' : '') + '" data-charm-act="open"' + (canUse ? '' : ' disabled')
      + ' aria-label="' + esc(tx(['charms', 'use']) + ': ' + name(row.id) + '. ' + tx(['charms', 'usesLeft'], { n: Number(m.ch.left) || 0 })) + '">'
      + iconHtml(row.id) + '<span class="tour-charm-fabn" aria-hidden="true">' + esc(String(Number(m.ch.left) || 0)) + '</span></button>';
    box.hidden = false;
  }

  function startMatchWatch() {
    if (matchTimer) return;
    matchTimer = setInterval(() => { try { paintMatch(false); } catch (e) { /* ignore */ } }, 500);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startMatchWatch);
  else startMatchWatch();

  global.TourCharms = {
    bind, load, forget, deckCleared, name, iconHtml, pickerHtml, galleryHtml, hudHtml, resultHtml, bondHtml, summaryHtml, notePop, celebrate, celebrating,
    isUnlocked: (id) => unlockedRows().some((r) => String(r.id) === String(id)),
    upgradeLevel: (id) => Number(upLevels[String(id)]) || 0,
    _debug: { get acct() { return acct; }, get queue() { return newsQueue.slice(); }, paintMatch },
  };
})(typeof window !== 'undefined' ? window : globalThis);
