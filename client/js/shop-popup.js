/**
 * "New in the Shop" popup: shown once on the hub after sleeves or playmats with a catalog
 * `added_at` are added. Separate from the "New!" badges (shop-new.js), which stay until the
 * idol's grid is opened. Announced ids are kept per device in localStorage.
 */
(function (global) {
  'use strict';

  const ANNOUNCED_KEY = 'lltcg.shop.cosmeticsAnnounced';
  /** A device with no record yet only hears about items this recent, not the whole back catalog. */
  const FIRST_RUN_DAYS = 14;
  const MAX_TILES = 12;
  const KINDS = ['sleeves', 'playmats'];
  let _generations = null;
  let _timer = null;

  function t(key, vars) {
    const fn = global.LLTCG_I18N && global.LLTCG_I18N.t;
    return typeof fn === 'function' ? fn(key, vars) : key;
  }

  function readAnnounced() {
    try {
      const parsed = JSON.parse(localStorage.getItem(ANNOUNCED_KEY) || 'null');
      if (parsed && typeof parsed === 'object') {
        return { sleeves: { ...(parsed.sleeves || {}) }, playmats: { ...(parsed.playmats || {}) } };
      }
    } catch (e) { /* ignore */ }
    return null;
  }

  function writeAnnounced(data) {
    try {
      localStorage.setItem(ANNOUNCED_KEY, JSON.stringify(data));
      return true;
    } catch (e) {
      return false;
    }
  }

  /** Every dated item of a kind, once each (an item can sit under several idols). */
  function datedItems(kind, generations) {
    const byId = new Map();
    (generations || []).forEach((g) => (g.characters || []).forEach((c) => (c[kind] || []).forEach((it) => {
      const id = String(it?.id || '');
      if (id && it.added_at && !byId.has(id)) byId.set(id, it);
    })));
    return [...byId.values()];
  }

  /** Items to announce now, newest first. */
  function pendingItems(generations, now) {
    const announced = readAnnounced();
    const cutoff = (now || Date.now()) - FIRST_RUN_DAYS * 86400000;
    const out = [];
    KINDS.forEach((kind) => datedItems(kind, generations[kind]).forEach((it) => {
      if (it.owned) return;
      if (announced ? announced[kind][String(it.id)] : !(Date.parse(it.added_at) >= cutoff)) return;
      // Already looked at in the shop.
      if (global.LLTCG_SHOP_NEW && !global.LLTCG_SHOP_NEW.itemIsNew(kind, it)) return;
      out.push({ kind, item: it });
    }));
    return out.sort((a, b) => String(b.item.added_at).localeCompare(String(a.item.added_at)));
  }

  function markAllAnnounced(generations) {
    const data = readAnnounced() || { sleeves: {}, playmats: {} };
    KINDS.forEach((kind) => datedItems(kind, generations[kind]).forEach((it) => {
      data[kind][String(it.id)] = 1;
    }));
    return writeAnnounced(data);
  }

  function displayName(kind, item) {
    const mod = kind === 'sleeves' ? global.LLTCG_SLEEVES : global.LLTCG_PLAYMATS;
    return (mod && typeof mod.displayName === 'function' && mod.displayName(item)) || item.name || item.id;
  }

  function button(className, text, onClick) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = className;
    b.textContent = text;
    b.addEventListener('click', onClick);
    return b;
  }

  function onKey(e) {
    if (e.key === 'Escape') close();
  }

  function close() {
    document.getElementById('overlay-shop-popup')?.remove();
    document.removeEventListener('keydown', onKey);
  }

  function makeTile({ kind, item }) {
    const tile = button('shop-popup-tile shop-popup-tile--' + kind, '', () => {
      close();
      void global.openCosmeticInShop?.(kind, item.id);
    });
    const img = document.createElement('img');
    img.src = String(item.src || '');
    img.alt = '';
    img.decoding = 'async';
    const type = document.createElement('span');
    type.className = 'shop-popup-type';
    type.textContent = t(kind === 'sleeves' ? 'shop.newSleeve' : 'shop.newPlaymat');
    const name = document.createElement('span');
    name.className = 'shop-popup-name';
    name.textContent = displayName(kind, item);
    tile.append(img, type, name);
    return tile;
  }

  function open(items) {
    close();
    const ov = document.createElement('div');
    ov.id = 'overlay-shop-popup';
    ov.setAttribute('role', 'dialog');
    ov.setAttribute('aria-modal', 'true');
    ov.setAttribute('aria-labelledby', 'shop-popup-title');
    const shell = document.createElement('div');
    shell.className = 'shop-popup-shell';
    const title = document.createElement('h2');
    title.id = 'shop-popup-title';
    title.textContent = t('shop.newTitle');
    const lead = document.createElement('p');
    lead.className = 'shop-popup-lead';
    lead.textContent = t('shop.newLead');
    const grid = document.createElement('div');
    grid.className = 'shop-popup-grid';
    items.slice(0, MAX_TILES).forEach((entry) => grid.appendChild(makeTile(entry)));
    shell.append(title, lead, grid);
    if (items.length > MAX_TILES) {
      const more = document.createElement('p');
      more.className = 'shop-popup-lead';
      more.textContent = t('shop.newMore', { count: items.length - MAX_TILES });
      shell.appendChild(more);
    }
    const actions = document.createElement('div');
    actions.className = 'shop-popup-actions';
    const closeBtn = button('btn-ghost', t('news.close'), close);
    actions.append(closeBtn, button('btn-grad', t('shop.newOpen'), () => {
      close();
      void global.loadShopHubScreen?.();
    }));
    shell.appendChild(actions);
    ov.appendChild(shell);
    ov.addEventListener('click', (e) => { if (e.target === ov) close(); });
    document.body.appendChild(ov);
    document.addEventListener('keydown', onKey);
    closeBtn.focus({ preventScroll: true });
    try { global.LLTCG_SFX?.play?.('screen_open', { volume: 0.75 }); } catch (e) { /* ignore */ }
  }

  /** Login bonus, pack reveals and any other window on the hub go first. */
  function hubIsClear() {
    if (!document.getElementById('screen-hub')?.classList.contains('active')) return false;
    if (global.TCGLoginBonus?.isBusy?.()) return false;
    if (global.hasPendingRankedPrReward?.()) return false;
    return !document.querySelector(
      '.overlay.open, .llc-menu-screen.open, #overlay-news.open, #overlay-ranked-pr-reward.active, #overlay-pack-open.active'
    );
  }

  /** Call on hub enter with the shop catalogs: { sleeves: generations, playmats: generations }. */
  function schedule(generations) {
    // A catalog that failed to load must not be recorded as announced.
    if (!generations || !generations.sleeves || !generations.playmats) return;
    _generations = generations;
    if (_timer) return;
    let clearChecks = 0;
    const attempt = () => {
      _timer = null;
      if (typeof global.isSignedInAccount === 'function' && !global.isSignedInAccount()) return;
      const items = pendingItems(_generations);
      if (!items.length) {
        markAllAnnounced(_generations);
        return;
      }
      clearChecks = hubIsClear() ? clearChecks + 1 : 0;
      if (clearChecks < 2) {
        _timer = setTimeout(attempt, 500);
        return;
      }
      // Without storage it would come back on every hub visit, so skip it.
      if (markAllAnnounced(_generations)) open(items);
    };
    _timer = setTimeout(attempt, 500);
  }

  global.LLTCG_SHOP_POPUP = { schedule, pendingItems, close };
})(window);
