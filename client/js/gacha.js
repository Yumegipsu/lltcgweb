/**
 * Scout general gacha — menu, Star Gem pulls, SIFAS-style spotlight reveal.
 */
(function (global) {
  'use strict';

  function tt(key, fallback, vars) {
    const fn = global.LLTCG_I18N && global.LLTCG_I18N.tt;
    return typeof fn === 'function' ? fn(key, fallback, vars) : (fallback || key);
  }
  function accountPost(action, body) {
    return global.accountPost(action, body || {});
  }
  function el(id) {
    return document.getElementById(id);
  }
  function sfx(id) {
    try {
      if (global.LLTCG_SFX && typeof global.LLTCG_SFX.play === 'function') {
        global.LLTCG_SFX.play(id);
      } else if (typeof global.sfxPlay === 'function') {
        global.sfxPlay(id);
      }
    } catch (_) { /* ignore */ }
  }
  function cardImg(no, w) {
    if (!no) return '';
    if (typeof global.cachedCardImgUrl === 'function') return global.cachedCardImgUrl(no, w || 280);
    const base = global.CARDIMG || './cardimg.php';
    return `${base}?card_no=${encodeURIComponent(no)}&w=${w || 280}`;
  }
  function showScr(n) {
    if (typeof global.showScr === 'function') global.showScr(n);
  }
  function toast(msg, ms) {
    if (typeof global.toast === 'function') global.toast(msg, ms);
  }

  let _info = null;
  let _idolMap = null;
  let _pullBusy = false;
  let _lastMode = 'single';
  let _lastTicketCount = 1;
  let _unlocked = false;
  let _ratesCache = {};
  let _bannerId = 'standard';
  let _ticketQty = 1;
  /** 'tickets' | 'ticket_sr' | 'ticket_ur' — which currency the qty picker spends. */
  let _ticketPickerCurrency = 'tickets';

  function isUnlocked() {
    if (_info && typeof _info.unlocked === 'boolean') return !!_info.unlocked;
    return _unlocked;
  }

  function syncScoutTileLock(unlocked) {
    _unlocked = !!unlocked;
    const tile = el('btn-scout-gacha');
    if (!tile) return;
    tile.classList.toggle('is-locked', !_unlocked);
    tile.setAttribute('aria-disabled', _unlocked ? 'false' : 'true');
    const sub = tile.querySelector('.shop-hub-tile__sub');
    if (sub) {
      sub.textContent = _unlocked
        ? tt('scout.gachaSub', 'General Scout pulls')
        : tt('scout.gachaSubLocked', 'Coming soon');
    }
    const label = tile.querySelector('.shop-hub-tile__label');
    if (label && !_unlocked) {
      // Keep title; locked state is on the tile + sub.
      label.setAttribute('data-gacha-locked', '1');
    } else if (label) {
      label.removeAttribute('data-gacha-locked');
    }
  }

  async function refreshGachaAccess() {
    try {
      _info = await accountPost('gacha_info', {});
      syncScoutTileLock(!!_info.unlocked);
      return !!_info.unlocked;
    } catch (_) {
      syncScoutTileLock(false);
      return false;
    }
  }

  async function loadIdolMap() {
    if (_idolMap) return _idolMap;
    try {
      const res = await fetch('./gacha_idol_map.json?v=2', { cache: 'no-store' });
      _idolMap = res.ok ? await res.json() : {};
    } catch (_) {
      _idolMap = {};
    }
    return _idolMap;
  }

  function idolMeta(pull) {
    const map = _idolMap || {};
    const key = String(pull.idol_key || '').toLowerCase();
    const entry = map[key] || null;
    const name = (entry && (entry.name_en || entry.first)) || pull.name_en || '';
    const render = entry && entry.render
      ? entry.render
      : (key ? `assets/gacha/renders/${key}.png` : '');
    const icon = (entry && entry.portrait) || '';
    return { key, name, render, icon };
  }

  function syncGems(n) {
    const gems = Number.isFinite(Number(n)) ? Number(n) : (_info && _info.star_gems) || 0;
    if (global.A) {
      global.A.starGems = gems;
      if (global.A.profile) global.A.profile.star_gems = gems;
    }
    const node = el('gacha-gems');
    if (node) node.textContent = gems.toLocaleString();
    if (typeof global.refreshStarGemsUi === 'function') global.refreshStarGemsUi();
    else {
      const hub = el('hub-star-gems-count');
      if (hub) hub.textContent = gems.toLocaleString();
    }
  }

  function ticketBalance() {
    if (Number.isFinite(Number(global.A?.scoutingTickets))) {
      return Math.max(0, Number(global.A.scoutingTickets));
    }
    return Math.max(0, Number((_info && _info.scouting_tickets) || 0));
  }

  function pickerTicketBalance() {
    if (_ticketPickerCurrency === 'ticket_sr') return tierTicketBalance('sr');
    if (_ticketPickerCurrency === 'ticket_ur') return tierTicketBalance('ur');
    return ticketBalance();
  }

  function ticketMaxSpend() {
    return Math.max(1, Math.min(20, pickerTicketBalance() || 1));
  }

  function clampTicketQty(n) {
    const max = ticketMaxSpend();
    const v = Math.floor(Number(n) || 1);
    return Math.max(1, Math.min(max, v));
  }

  function syncTicketQtyUi() {
    _ticketQty = clampTicketQty(_ticketQty);
    const input = el('gacha-ticket-qty');
    if (input) {
      input.value = String(_ticketQty);
      input.max = String(ticketMaxSpend());
      input.min = '1';
    }
    const dec = el('btn-gacha-ticket-dec');
    const inc = el('btn-gacha-ticket-inc');
    if (dec) dec.disabled = _ticketQty <= 1;
    if (inc) inc.disabled = _ticketQty >= ticketMaxSpend();
    const have = el('gacha-ticket-have');
    if (have) {
      have.textContent = tt('gacha.ticketHave', 'You have {n}', { n: pickerTicketBalance() });
    }
    const hint = el('gacha-ticket-qty-hint');
    if (hint) {
      hint.textContent = tt('gacha.ticketQtyHint', 'Scout ×{n} · {n} ticket(s)', { n: _ticketQty });
    }
    const title = el('gacha-ticket-modal-title');
    if (title) {
      if (_ticketPickerCurrency === 'ticket_sr') {
        title.textContent = tt('gacha.ticketModalTitleSr', 'Use SR+ Tickets');
      } else if (_ticketPickerCurrency === 'ticket_ur') {
        title.textContent = tt('gacha.ticketModalTitleUr', 'Use UR+ Tickets');
      } else {
        title.textContent = tt('gacha.ticketModalTitle', 'Use Scouting Tickets');
      }
    }
    const confirm = el('btn-gacha-ticket-confirm');
    if (confirm) {
      confirm.disabled = pickerTicketBalance() < 1;
      const icon = confirm.querySelector('img');
      if (icon) {
        icon.src = _ticketPickerCurrency === 'ticket_sr'
          ? 'assets/Scout_Ticket_SR.webp'
          : (_ticketPickerCurrency === 'ticket_ur'
            ? 'assets/Scout_Ticket_UR.webp'
            : 'assets/Scout_Ticket.webp');
      }
    }
  }

  function openTicketPicker(currency) {
    const cur = currency === 'ticket_sr' || currency === 'ticket_ur' ? currency : 'tickets';
    _ticketPickerCurrency = cur;
    if (cur !== 'tickets' && _bannerId !== 'standard') {
      toast(tt('gacha.tierTicketStandardOnly', 'SR+ and UR+ Tickets can only be used on the Standard Gacha.'), 2400);
      return;
    }
    if (pickerTicketBalance() < 1) {
      toast(
        cur === 'tickets'
          ? tt('gacha.noTickets', 'No Scouting Tickets')
          : tt('gacha.noTierTickets', 'No tickets of that kind'),
        2200
      );
      return;
    }
    const lastCur = (global.A && global.A._gachaLastCurrency) || '';
    const reuseLast = lastCur === cur || (cur === 'tickets' && lastCur === 'tickets');
    _ticketQty = clampTicketQty(reuseLast ? (_lastTicketCount || 1) : 1);
    syncTicketQtyUi();
    if (typeof global.openM === 'function') global.openM('modal-gacha-tickets');
    else {
      const modal = el('modal-gacha-tickets');
      if (modal) modal.classList.add('open');
    }
  }

  function closeTicketPicker() {
    if (typeof global.closeM === 'function') global.closeM('modal-gacha-tickets');
    else {
      const modal = el('modal-gacha-tickets');
      if (modal) modal.classList.remove('open');
    }
  }

  function syncTickets(n) {
    const tickets = Number.isFinite(Number(n))
      ? Number(n)
      : ((_info && _info.scouting_tickets) || 0);
    if (global.A) {
      global.A.scoutingTickets = tickets;
      if (global.A.profile) global.A.profile.scouting_tickets = tickets;
      if (global.A.user) global.A.user.scouting_tickets = tickets;
    }
    const node = el('gacha-tickets');
    if (node) node.textContent = tickets.toLocaleString();
    const bar = el('gacha-tickets-bar');
    const actions = el('gacha-ticket-actions');
    const show = tickets > 0;
    if (bar) bar.hidden = !show;
    if (actions) actions.hidden = !show;
    const useBtn = el('btn-gacha-use-tickets');
    if (useBtn) {
      const label = useBtn.querySelector('span') || useBtn;
      label.textContent = tt('gacha.useTickets', 'Use Scouting Tickets');
      useBtn.disabled = !show;
    }
    if (el('modal-gacha-tickets')?.classList.contains('open')) {
      syncTicketQtyUi();
    }
  }

  // SR / UR tickets: rarity-guaranteed pulls (1 ticket = 1 pull), standard banner only.
  const TIER_TICKETS = ['sr', 'ur'];

  function tierTicketBalance(kind) {
    const key = kind === 'ur' ? 'scoutingTicketsUr' : 'scoutingTicketsSr';
    if (global.A && Number.isFinite(Number(global.A[key]))) return Math.max(0, Number(global.A[key]));
    const infoKey = kind === 'ur' ? 'scouting_tickets_ur' : 'scouting_tickets_sr';
    return Math.max(0, Number((_info && _info[infoKey]) || 0));
  }

  function syncTierTickets(sr, ur) {
    const next = { sr, ur };
    TIER_TICKETS.forEach((kind) => {
      const infoKey = 'scouting_tickets_' + kind;
      const n = Number.isFinite(Number(next[kind])) ? Math.max(0, Number(next[kind])) : tierTicketBalance(kind);
      if (global.A) global.A[kind === 'ur' ? 'scoutingTicketsUr' : 'scoutingTicketsSr'] = n;
      if (_info) _info[infoKey] = n;
      const owned = n > 0;
      const pill = el('gacha-' + kind + '-tickets-bar');
      const count = el('gacha-' + kind + '-tickets');
      if (pill) pill.hidden = !owned;
      if (count) count.textContent = n.toLocaleString();
      const btn = el('btn-gacha-use-' + kind + '-ticket');
      if (btn) {
        const label = btn.querySelector('span') || btn;
        label.textContent = kind === 'ur'
          ? tt('gacha.useUrTicket', 'Scout with UR+ Ticket (×{n})', { n })
          : tt('gacha.useSrTicket', 'Scout with SR+ Ticket (×{n})', { n });
        btn.hidden = !owned;
        btn.disabled = !owned || _bannerId !== 'standard';
      }
    });
    const anyOwned = TIER_TICKETS.some((kind) => tierTicketBalance(kind) > 0);
    const wrap = el('gacha-tier-ticket-actions');
    if (wrap) wrap.hidden = !anyOwned;
    const note = el('gacha-tier-ticket-note');
    if (note) note.hidden = _bannerId === 'standard';
  }

  /** μ's Premium banner selected: only its ticket button shows (gems and other tickets don't apply). */
  function syncMuseUi() {
    const onMuse = isMuseBanner(bannerById(_bannerId));
    const screen = el('screen-gacha');
    if (screen) screen.classList.toggle('is-muse-banner', onMuse);
    const n = museTicketBalance();
    const pill = el('gacha-muse-tickets-bar');
    if (pill) pill.hidden = n < 1;
    const count = el('gacha-muse-tickets');
    if (count) count.textContent = n.toLocaleString();
    const btn = el('btn-gacha-use-muse-ticket');
    if (btn) {
      const label = btn.querySelector('span') || btn;
      label.textContent = tt('gacha.useMuseTicket', 'Scout 10 with Premium Ticket (×{n})', { n });
      btn.disabled = n < 1;
    }
    document.querySelectorAll('.gacha-banner--muse .gacha-banner__ticket-num').forEach((node) => {
      node.textContent = '×' + n.toLocaleString();
    });
  }

  /** Ticket count changed (pull / claim): update state and drop the banner once the last ticket is spent. */
  function applyMuseTickets(n) {
    const v = Number.isFinite(Number(n)) ? Math.max(0, Number(n)) : museTicketBalance();
    if (global.A) global.A.musePremiumTickets = v;
    if (_info) {
      _info.muse_premium_tickets = v;
      if (Array.isArray(_info.banners)) {
        const had = _info.banners.some((b) => isMuseBanner(b));
        if (v < 1) _info.banners = _info.banners.filter((b) => !isMuseBanner(b));
        else _info.banners.forEach((b) => { if (isMuseBanner(b)) b.tickets = v; });
        // renderBanners() falls back to Standard when the selected banner is gone.
        if (had && v < 1) renderBanners();
      }
    }
    syncMuseUi();
  }

  function updateRateCopy(info) {
    const ratesEl = el('gacha-rates');
    if (ratesEl) {
      ratesEl.textContent = tt(
        'gacha.ratesLead',
        'Tap Info for rarity rates and card odds'
      );
    }
    const pool = info.pool || {};
    const poolEl = el('gacha-pool-info');
    if (poolEl) {
      const sel = bannerById(_bannerId);
      poolEl.textContent = tt(
        'gacha.poolInfo',
        '{total} cards in pool',
        { total: (sel && sel.pool_total != null ? sel.pool_total : pool.total) || 0 }
      );
    }
    const single = el('btn-gacha-single');
    const multi = el('btn-gacha-multi');
    const sc = info.single_cost || 20;
    const mc = info.multi_cost || 200;
    if (single) {
      single.textContent = tt('gacha.single', 'Scout ×1 ({n})', { n: sc });
    }
    if (multi) {
      multi.textContent = tt('gacha.multi', 'Scout 10+1 ({n})', { n: mc });
    }
    syncTickets(info.scouting_tickets);
    syncTierTickets(info.scouting_tickets_sr, info.scouting_tickets_ur);
    if (global.A) global.A.musePremiumTickets = Number(info.muse_premium_tickets) || 0;
    syncMuseUi();
  }

  function formatRatePercent(n) {
    if (typeof global.formatPackRatePercent === 'function') {
      return global.formatPackRatePercent(n);
    }
    const v = Number(n);
    if (!Number.isFinite(v) || v <= 0) return '0%';
    if (v >= 10) return v.toFixed(2).replace(/\.?0+$/, '') + '%';
    if (v >= 1) return v.toFixed(3).replace(/\.?0+$/, '') + '%';
    return v.toFixed(4).replace(/\.?0+$/, '') + '%';
  }

  function packDisplayName(row) {
    const id = String(row && row.id || '');
    if (id === 'starters') return tt('gacha.packStarters', 'Starter decks');
    if (id === 'pr_cards') return tt('gacha.packPr', 'PR cards');
    const loc = (global.LLTCG_I18N && global.LLTCG_I18N.getLocale)
      ? String(global.LLTCG_I18N.getLocale() || 'en')
      : 'en';
    if (loc === 'ja' && row && row.name_jp) return String(row.name_jp);
    return String((row && (row.name_en || row.id)) || '');
  }

  function appendPackList(parent, title, rows, emptyLabel) {
    const wrap = document.createElement('div');
    wrap.className = 'gacha-rates-packs';
    const h = document.createElement('h3');
    h.textContent = title;
    wrap.appendChild(h);
    const ul = document.createElement('ul');
    ul.className = 'gacha-rates-packlist';
    const list = Array.isArray(rows) ? rows : [];
    if (!list.length) {
      const li = document.createElement('li');
      li.className = 'gacha-rates-pack gacha-rates-pack--empty';
      li.textContent = emptyLabel;
      ul.appendChild(li);
    } else {
      list.forEach((row) => {
        const li = document.createElement('li');
        li.className = 'gacha-rates-pack';
        li.textContent = packDisplayName(row);
        ul.appendChild(li);
      });
    }
    wrap.appendChild(ul);
    parent.appendChild(wrap);
  }

  function cardLocaleNameSafe(row) {
    if (typeof global.cardLocaleName === 'function') return global.cardLocaleName(row) || row.card_no || '?';
    if (global.LLTCG_I18N && typeof global.LLTCG_I18N.cardLocaleName === 'function') {
      return global.LLTCG_I18N.cardLocaleName(row) || row.card_no || '?';
    }
    return row.name_en || row.card_no || '?';
  }

  function isMuseBanner(b) {
    return !!(b && b.type === 'muse_premium');
  }

  function ratesTitleFor(banner) {
    if (isMuseBanner(banner)) {
      return tt('gacha.museRatesTitle', "μ's Premium 10-Pull");
    }
    if (banner && banner.type === 'birthday') {
      return tt('gacha.birthdayRatesTitle', 'Birthday Gacha — {name}', { name: banner.name_en });
    }
    return tt('gacha.ratesTitle', 'Standard Gacha');
  }

  function renderGachaRatesModal(rates, banner) {
    const body = el('gacha-rates-body');
    if (!body) return;
    body.replaceChildren();

    const title = el('gacha-rates-title');
    if (title) title.textContent = ratesTitleFor(banner);
    const lead = el('gacha-rates-lead');
    if (lead) {
      lead.textContent = tt(
        'gacha.ratesLeadDetail',
        'Per pull · tap a card for details'
      );
    }

    const rarityWrap = document.createElement('div');
    rarityWrap.className = 'booster-rates-rarity';
    const rarityTitle = document.createElement('h3');
    rarityTitle.textContent = tt('gacha.ratesSection', 'Rarity rates');
    rarityWrap.appendChild(rarityTitle);
    const rarityGrid = document.createElement('div');
    rarityGrid.className = 'booster-rates-rarity-grid';
    (rates?.rarity_rates || []).forEach((row) => {
      const chip = document.createElement('span');
      chip.className = 'booster-rarity-chip';
      if (row.count != null) {
        chip.title = tt('gacha.rarityCount', '{n} cards', { n: row.count });
      }
      chip.innerHTML = `${row.rarity}<span class="brp">${formatRatePercent(row.percent)}</span>`;
      rarityGrid.appendChild(chip);
    });
    if (!rarityGrid.childElementCount) {
      const empty = document.createElement('p');
      empty.className = 'booster-rates-lead';
      empty.style.margin = '0';
      empty.textContent = tt('gacha.ratesEmpty', 'No rarity data for this pool.');
      rarityGrid.appendChild(empty);
    }
    rarityWrap.appendChild(rarityGrid);
    body.appendChild(rarityWrap);

    const pool = rates.pool || {};
    const poolWrap = document.createElement('div');
    poolWrap.className = 'gacha-rates-pool';
    const poolTitle = document.createElement('h3');
    poolTitle.textContent = tt('gacha.poolSection', 'Pool size');
    poolWrap.appendChild(poolTitle);
    const poolLine = document.createElement('p');
    poolLine.className = 'booster-rates-lead';
    poolLine.style.margin = '0';
    poolLine.textContent = tt(
      'gacha.poolInfo',
      '{total} cards in pool',
      { total: pool.total || 0 }
    );
    poolWrap.appendChild(poolLine);
    body.appendChild(poolWrap);

    const cardsWrap = document.createElement('div');
    cardsWrap.className = 'booster-rates-cards';
    const cardsTitle = document.createElement('h3');
    cardsTitle.textContent = tt('gacha.cardsSection', 'Card pull rates');
    cardsWrap.appendChild(cardsTitle);
    const scroll = document.createElement('div');
    scroll.className = 'booster-rates-scroll';
    const list = document.createElement('ul');
    list.className = 'booster-rates-cardlist';
    const G = global.G || {};
    const allCards = G.allCards || {};
    (rates?.cards || []).forEach((row) => {
      const li = document.createElement('li');
      li.className = 'booster-rates-card';
      const thumbBtn = document.createElement('button');
      thumbBtn.type = 'button';
      thumbBtn.className = 'booster-rates-thumb';
      thumbBtn.title = tt('gacha.viewCard', 'View card details');
      const base = allCards[row.card_no] || row;
      const cardObj = typeof global.enrichCard === 'function' ? global.enrichCard(base) : base;
      if (typeof global.appendCardFace === 'function') {
        global.appendCardFace(thumbBtn, cardObj, {
          sideways: typeof global.isLiveCard === 'function' ? global.isLiveCard(cardObj) : false,
          lazy: true,
          thumbWidth: 96,
        });
      } else {
        const img = document.createElement('img');
        img.src = cardImg(row.card_no, 96);
        img.alt = '';
        img.loading = 'lazy';
        thumbBtn.appendChild(img);
      }
      thumbBtn.addEventListener('click', (ev) => {
        ev.stopPropagation();
        if (typeof global.showCatalogCard === 'function') global.showCatalogCard(cardObj);
      });
      const meta = document.createElement('div');
      meta.className = 'booster-rates-meta';
      const idEl = document.createElement('div');
      idEl.className = 'booster-rates-id';
      idEl.textContent = row.card_no || '';
      const nameEl = document.createElement('div');
      nameEl.className = 'booster-rates-name';
      nameEl.textContent = cardLocaleNameSafe(row);
      const subEl = document.createElement('div');
      subEl.className = 'booster-rates-sub';
      subEl.textContent = row.rarity || '';
      meta.appendChild(idEl);
      meta.appendChild(nameEl);
      meta.appendChild(subEl);
      const pct = document.createElement('div');
      pct.className = 'booster-rates-pct';
      pct.textContent = formatRatePercent(row.percent);
      li.appendChild(thumbBtn);
      li.appendChild(meta);
      li.appendChild(pct);
      list.appendChild(li);
    });
    if (!list.childElementCount) {
      const empty = document.createElement('p');
      empty.className = 'booster-rates-loading';
      empty.textContent = tt('gacha.cardsEmpty', 'No cards in this pool.');
      scroll.appendChild(empty);
    } else {
      scroll.appendChild(list);
    }
    cardsWrap.appendChild(scroll);
    body.appendChild(cardsWrap);

    appendPackList(
      body,
      tt('gacha.includedSection', 'Included packs'),
      rates.packs_included,
      '—'
    );
    appendPackList(
      body,
      tt('gacha.excludedSection', 'Not included'),
      rates.packs_excluded,
      '—'
    );

    const notes = isMuseBanner(banner) ? [
      tt('gacha.museNoteTicket', "One μ's Premium 10-Pull Ticket = one 10-pull on this banner."),
      tt('gacha.museNotePool', "Only μ's Member cards are in this pool (no PR cards)."),
      tt('gacha.museNoteBoost', "Honoka's cards are 4× as likely as other cards in their rarity band."),
      tt('gacha.museNoteEqual', 'Each pull first rolls a scout band, then picks one card from that band.'),
      tt('gacha.museNoteFinal', 'The 10th pull is always an SR+ Honoka card (gold, with rainbow staying rare).'),
    ] : [
      tt('gacha.noteEqual', 'Each pull first rolls a scout band, then picks one card uniformly from that band.'),
      tt('gacha.notePerPull', 'Percents are chance per single Scout ×1 pull.'),
      tt('gacha.noteGuarantee', 'Scout 10+1 guarantees at least one SR+ (gold/rainbow); UR within that guarantee stays rare.'),
      tt('gacha.noteBands', 'Grey: N/R/L/PE… · Gold: P/SRE/RM… · Rainbow: SEC/LLE.'),
      tt('gacha.noteNoPrDuo', 'PR, DUO, and Premium Booster cards are not in this pool.'),
      tt('gacha.noteNewSetEmbargo', 'New standard booster packs join this pool one month after release.'),
    ];
    const notesEl = document.createElement('ul');
    notesEl.className = 'booster-rates-notes';
    notes.forEach((text) => {
      const li = document.createElement('li');
      li.textContent = text;
      notesEl.appendChild(li);
    });
    body.appendChild(notesEl);
  }

  async function openGachaRates(bannerId) {
    const id = bannerId || 'standard';
    const banner = bannerById(id);
    const body = el('gacha-rates-body');
    if (body) {
      body.replaceChildren();
      const loading = document.createElement('p');
      loading.className = 'booster-rates-loading';
      loading.textContent = tt('gacha.ratesLoading', 'Loading rates…');
      body.appendChild(loading);
    }
    const title = el('gacha-rates-title');
    if (title) title.textContent = ratesTitleFor(banner);
    const lead = el('gacha-rates-lead');
    if (lead) lead.textContent = tt('gacha.ratesLoading', 'Loading rates…');
    if (typeof global.openM === 'function') global.openM('modal-gacha-rates');
    else {
      const modal = el('modal-gacha-rates');
      if (modal) modal.classList.add('open');
    }
    try {
      if (!_ratesCache[id]) {
        const res = await accountPost('gacha_rates', { banner: id });
        _ratesCache[id] = res.rates || res;
      }
      renderGachaRatesModal(_ratesCache[id], banner);
    } catch (e) {
      if (body) {
        body.replaceChildren();
        const err = document.createElement('p');
        err.className = 'booster-rates-loading';
        err.textContent = e.message || tt('gacha.ratesError', 'Could not load gacha rates');
        body.appendChild(err);
      }
    }
  }

  function closeGachaRates() {
    if (typeof global.closeM === 'function') global.closeM('modal-gacha-rates');
    else {
      const modal = el('modal-gacha-rates');
      if (modal) modal.classList.remove('open');
    }
  }

  /** School idols currently featured in Loveca (excludes Bluebird / rivals / side units). */
  const SCOUT_RENDER_UNITS = {
    "µ's": 1,
    Aqours: 1,
    Nijigasaki: 1,
    'Liella!': 1,
    Hasunosora: 1,
  };

  async function pickRandomRenderUrl() {
    const map = await loadIdolMap();
    const urls = Object.keys(map || {})
      .map((k) => map[k])
      .filter((e) => e && SCOUT_RENDER_UNITS[e.unit] && typeof e.render === 'string' && e.render)
      .map((e) => e.render);
    if (!urls.length) return '';
    return urls[Math.floor(Math.random() * urls.length)];
  }

  async function refreshScoutGachaTileArt() {
    const render = el('scout-hub-gacha-render');
    if (!render) return;
    const url = await pickRandomRenderUrl();
    if (!url) {
      render.removeAttribute('src');
      render.hidden = true;
      return;
    }
    render.hidden = false;
    render.src = String(url);
  }

  // ── Banners: Standard + limited Birthday banner(s) ───────────────────────────
  function bannerList() {
    return (_info && Array.isArray(_info.banners) && _info.banners.length)
      ? _info.banners
      : [{ id: 'standard', type: 'standard' }];
  }

  function bannerById(id) {
    return bannerList().find((b) => b.id === id) || null;
  }

  function museTicketBalance() {
    if (global.A && Number.isFinite(Number(global.A.musePremiumTickets))) {
      return Math.max(0, Number(global.A.musePremiumTickets));
    }
    return Math.max(0, Number((_info && _info.muse_premium_tickets) || 0));
  }

  function buildMuseBanner(b) {
    const root = document.createElement('div');
    root.className = 'gacha-banner gacha-banner--muse';
    root.dataset.bannerId = b.id;
    root.setAttribute('role', 'radio');
    root.setAttribute('aria-checked', 'false');
    root.tabIndex = -1;
    const title = tt('gacha.museTitle', "μ's Premium 10-Pull");
    root.setAttribute('aria-label', title);

    const info = document.createElement('button');
    info.type = 'button';
    info.className = 'box-info-btn gacha-banner-info-btn';
    info.textContent = tt('gacha.infoBtn', 'Info');
    info.setAttribute('aria-label', tt('gacha.infoAria', 'Gacha rates and pool'));
    info.setAttribute('aria-haspopup', 'dialog');
    info.setAttribute('aria-controls', 'modal-gacha-rates');
    root.appendChild(info);

    const copy = document.createElement('span');
    copy.className = 'gacha-banner__copy';
    const chip = document.createElement('span');
    chip.className = 'gacha-banner__premium';
    chip.textContent = tt('gacha.museChip', 'Premium');
    const label = document.createElement('span');
    label.className = 'gacha-banner__label';
    label.textContent = title;
    const sub = document.createElement('span');
    sub.className = 'gacha-banner__sub';
    sub.textContent = tt('gacha.museSub', "μ's only · boosted Honoka · SR+ Honoka guaranteed");
    copy.append(chip, label, sub);
    root.appendChild(copy);

    const visual = document.createElement('span');
    visual.className = 'gacha-banner__visual';
    visual.setAttribute('aria-hidden', 'true');
    const img = document.createElement('img');
    img.className = 'gacha-banner__render';
    img.alt = '';
    img.decoding = 'async';
    img.src = b.art || 'assets/gacha/renders/muse_honoka_full.png';
    img.addEventListener('error', () => { img.hidden = true; });
    visual.appendChild(img);
    root.appendChild(visual);

    const count = document.createElement('span');
    count.className = 'gacha-banner__ticket-count';
    const ico = document.createElement('img');
    ico.src = 'assets/Muse_Premium_Ticket.webp';
    ico.alt = '';
    ico.width = 22;
    ico.height = 22;
    const num = document.createElement('span');
    num.className = 'gacha-banner__ticket-num';
    num.textContent = '×' + Number(b.tickets || museTicketBalance()).toLocaleString();
    count.append(ico, num);
    root.appendChild(count);
    return root;
  }

  function birthdayArtUrl(b) {
    return 'assets/gacha/renders/' + encodeURIComponent(b.idol_key) + '.png';
  }

  function buildBirthdayBanner(b) {
    const root = document.createElement('div');
    root.className = 'gacha-banner gacha-banner--birthday';
    root.dataset.bannerId = b.id;
    root.setAttribute('role', 'radio');
    root.setAttribute('aria-checked', 'false');
    root.tabIndex = -1;
    root.style.setProperty('--bday-bg', b.bg || '#333');
    root.style.setProperty('--bday-fg', b.fg || '#fff');
    const title = tt('gacha.birthdayTitle', 'Birthday Gacha');
    const dateLabel = b.date_label || (b.month + '.' + b.day);
    root.setAttribute('aria-label', title + ' — ' + b.name_en + ' ' + dateLabel);

    const info = document.createElement('button');
    info.type = 'button';
    info.className = 'box-info-btn gacha-banner-info-btn';
    info.textContent = tt('gacha.infoBtn', 'Info');
    info.setAttribute('aria-label', tt('gacha.infoAria', 'Gacha rates and pool'));
    info.setAttribute('aria-haspopup', 'dialog');
    info.setAttribute('aria-controls', 'modal-gacha-rates');
    root.appendChild(info);

    const copy = document.createElement('span');
    copy.className = 'gacha-banner__copy';
    const label = document.createElement('span');
    label.className = 'gacha-banner__label';
    label.textContent = title;
    const sub = document.createElement('span');
    sub.className = 'gacha-banner__sub';
    sub.textContent = b.name_en + ' ' + dateLabel;
    copy.appendChild(label);
    copy.appendChild(sub);
    root.appendChild(copy);

    const visual = document.createElement('span');
    visual.className = 'gacha-banner__visual';
    visual.setAttribute('aria-hidden', 'true');
    const img = document.createElement('img');
    img.className = 'gacha-banner__render';
    img.alt = '';
    img.decoding = 'async';
    img.src = birthdayArtUrl(b);
    // No render in the art folder (e.g. Wien, Yu): fall back to one of the idol's card faces.
    img.addEventListener('error', () => {
      if (img.dataset.fallback || !b.art_card_no) {
        img.hidden = true;
        return;
      }
      img.dataset.fallback = '1';
      img.classList.add('is-card-art');
      img.src = typeof global.cachedCardImgUrl === 'function'
        ? global.cachedCardImgUrl(b.art_card_no, 256)
        : './cardimg.php?card_no=' + encodeURIComponent(b.art_card_no);
    });
    visual.appendChild(img);
    root.appendChild(visual);
    return root;
  }

  const CHEVRON_SVG = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

  /** Wrap the strip once: edge fades + prev/next arrows overlay it (the strip keeps its id and scroll-snap). */
  function ensureBannerWrap(strip) {
    let wrap = strip.parentElement;
    if (wrap && wrap.classList.contains('gacha-banners-wrap')) return wrap;
    wrap = document.createElement('div');
    wrap.className = 'gacha-banners-wrap';
    strip.parentNode.insertBefore(wrap, strip);
    wrap.appendChild(strip);
    ['prev', 'next'].forEach((dir) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'gacha-banners-arrow gacha-banners-arrow--' + dir;
      b.setAttribute('aria-label', dir === 'next' ? 'Next banner' : 'Previous banner');
      b.innerHTML = CHEVRON_SVG;
      b.addEventListener('click', (ev) => {
        ev.preventDefault();
        ev.stopPropagation();
        const ids = [...strip.querySelectorAll('.gacha-banner')].map((n) => n.dataset.bannerId);
        const i = ids.indexOf(_bannerId);
        const j = dir === 'next' ? Math.min(ids.length - 1, i + 1) : Math.max(0, i - 1);
        if (j !== i && ids[j]) selectBanner(ids[j]);
      });
      wrap.appendChild(b);
    });
    strip.addEventListener('scroll', () => syncBannerEdges(), { passive: true });
    global.addEventListener('resize', () => syncBannerEdges());
    return wrap;
  }

  /** Show the fade + arrow only on the side that still has banners to scroll to. */
  function syncBannerEdges() {
    const strip = el('gacha-banners');
    const wrap = strip && strip.parentElement;
    if (!wrap || !wrap.classList.contains('gacha-banners-wrap')) return;
    const max = strip.scrollWidth - strip.clientWidth;
    const multi = strip.classList.contains('gacha-banners--multi') && max > 4;
    wrap.classList.toggle('can-prev', multi && strip.scrollLeft > 4);
    wrap.classList.toggle('can-next', multi && strip.scrollLeft < max - 4);
  }

  function renderBanners() {
    const strip = el('gacha-banners');
    if (!strip) return;
    strip.querySelectorAll('.gacha-banner--birthday, .gacha-banner--muse').forEach((n) => n.remove());
    const specials = bannerList().filter((b) => b.type === 'muse_premium');
    specials.forEach((b) => strip.appendChild(buildMuseBanner(b)));
    const birthdays = bannerList().filter((b) => b.type === 'birthday');
    birthdays.forEach((b) => strip.appendChild(buildBirthdayBanner(b)));
    strip.classList.toggle('gacha-banners--multi', birthdays.length + specials.length > 0);
    ensureBannerWrap(strip);
    selectBanner(bannerById(_bannerId) ? _bannerId : 'standard', { scroll: false });
    syncBannerEdges();
    // Layout settles after the new banners are in the DOM (and images/fonts load).
    global.requestAnimationFrame(() => syncBannerEdges());
  }

  function selectBanner(id, opts) {
    const strip = el('gacha-banners');
    const target = bannerById(id) ? id : 'standard';
    _bannerId = target;
    if (global.A) global.A._gachaBanner = target;
    if (strip) {
      strip.querySelectorAll('.gacha-banner').forEach((n) => {
        const on = n.dataset.bannerId === target;
        n.classList.toggle('is-selected', on);
        n.setAttribute('aria-checked', on ? 'true' : 'false');
        n.tabIndex = on ? 0 : -1;
        if (on && !(opts && opts.scroll === false) && typeof n.scrollIntoView === 'function') {
          n.scrollIntoView({ behavior: 'smooth', inline: 'start', block: 'nearest' });
        }
      });
    }
    if (_info) updateRateCopy(_info);
  }

  async function refreshGachaBanners() {
    try {
      _info = await accountPost('gacha_info', {});
      _ratesCache = {};
      renderBanners();
    } catch (_) { /* keep the current strip */ }
  }

  async function loadGachaScreen() {
    const err = el('gacha-err');
    if (err) err.textContent = '';
    await loadIdolMap();
    try {
      _info = await accountPost('gacha_info', {});
      syncScoutTileLock(!!_info.unlocked);
      if (!_info.unlocked) {
        toast(tt('gacha.lockedToast', 'Gacha is not available yet.'), 2800);
        if (typeof global.loadScoutHubScreen === 'function') {
          void global.loadScoutHubScreen();
        } else {
          showScr('scout');
        }
        return;
      }
      showScr('gacha');
      syncGems(_info.star_gems);
      syncTickets(_info.scouting_tickets);
      _ratesCache = {};
      renderBanners();
      updateRateCopy(_info);
      syncSimPanel(_info);
    } catch (e) {
      showScr('gacha');
      if (err) err.textContent = e.message || tt('gacha.loadError', 'Could not load gacha');
    }
  }

  function isAdminSim() {
    // Owner-only pull simulator (server: tcgSocialIsOwner → sim_available).
    return !!(
      (_info && _info.sim_available)
      || (global.A && global.A.user && global.A.user.is_owner)
    );
  }

  function syncSimPanel(info) {
    const panel = el('gacha-sim-panel');
    if (!panel) return;
    const show = !!(info && info.sim_available);
    panel.hidden = !show;
  }

  function simCount() {
    const sel = el('gacha-sim-count');
    const n = sel ? Number(sel.value) : 11;
    return Number.isFinite(n) && n > 0 ? Math.min(20, Math.floor(n)) : 11;
  }

  async function runGachaSim(force) {
    if (_pullBusy) return;
    if (!isAdminSim()) {
      toast(tt('gacha.simDenied', 'Admin only'), 2200);
      return;
    }
    const err = el('gacha-err');
    if (err) err.textContent = '';
    _pullBusy = true;
    const count = simCount();
    const body = {
      count,
      mode: count > 1 ? 'multi' : 'single',
      force: force === 'custom' ? 'custom' : 'random',
    };
    if (body.force === 'custom') {
      body.ur_count = Math.max(0, Number(el('gacha-sim-ur')?.value || 0));
      body.sr_count = Math.max(0, Number(el('gacha-sim-sr')?.value || 0));
    }
    try {
      sfx('screen_open');
      const res = await accountPost('gacha_sim', body);
      await loadIdolMap();
      const pulls = res.pulls || [];
      await playSpectacle(pulls);
      await showGachaResults(res, { simulated: true });
    } catch (e) {
      closeGachaOverlay();
      if (err) err.textContent = e.message || tt('gacha.pullError', 'Could not scout');
      toast(e.message || tt('gacha.pullError', 'Could not scout'), 2800);
    } finally {
      _pullBusy = false;
    }
  }

  function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
  }

  function closeGachaOverlay() {
    const ov = el('overlay-gacha-pull');
    if (global.GachaSpotlight) global.GachaSpotlight.stop();
    if (ov) {
      ov.hidden = true;
      ov.setAttribute('aria-hidden', 'true');
    }
    document.body.classList.remove('gacha-pull-open');
  }

  async function flySpotlightCardsToResults() {
    const minis = typeof global.GachaSpotlight?.getSlotMinis === 'function'
      ? global.GachaSpotlight.getSlotMinis()
      : [];
    const targets = Array.from(document.querySelectorAll('#pack-results-grid .pack-results-card'));
    if (!minis.length || !targets.length) return;
    const reduce = !!global.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
    const clones = [];
    minis.forEach((mini, i) => {
      if (!mini || !targets[i]) return;
      const from = mini.getBoundingClientRect();
      const face = mini.querySelector('.gacha-spot-face');
      const live = mini.classList.contains('is-live')
        || !!(face && face.classList.contains('card-live-hand'));
      const clone = document.createElement('div');
      clone.className = 'gacha-fly-clone' + (live ? ' is-live' : '');
      if (live && face) {
        clone.appendChild(face.cloneNode(true));
      } else {
        const img = mini.querySelector('img');
        if (img && img.src) {
          const im = document.createElement('img');
          im.src = img.src;
          im.alt = '';
          clone.appendChild(im);
        }
      }
      Object.assign(clone.style, {
        left: `${from.left}px`,
        top: `${from.top}px`,
        width: `${from.width}px`,
        height: `${from.height}px`,
        opacity: '1',
      });
      document.body.appendChild(clone);
      // Hide source so only the flying clone is visible.
      mini.style.opacity = '0';
      clones.push({ clone, target: targets[i], item: targets[i].closest('.pack-results-item') });
    });
    if (!clones.length) return;
    await sleep(reduce ? 16 : 32);
    clones.forEach(({ clone, target }) => {
      const to = target.getBoundingClientRect();
      clone.style.left = `${to.left}px`;
      clone.style.top = `${to.top}px`;
      clone.style.width = `${to.width}px`;
      clone.style.height = `${to.height}px`;
    });
    await sleep(reduce ? 40 : 580);
    clones.forEach(({ clone, item }) => {
      clone.style.opacity = '0';
      if (item) {
        item.classList.remove('is-awaiting-fly');
        item.classList.add('is-fly-landed');
      }
    });
    await sleep(reduce ? 20 : 160);
    clones.forEach(({ clone }) => clone.remove());
    sfx('screen_open');
  }

  async function playSpectacle(pulls) {
    const ov = el('overlay-gacha-pull');
    const spot = el('gacha-spot');
    if (!ov || !spot || !global.GachaSpotlight) return;

    ov.hidden = false;
    ov.setAttribute('aria-hidden', 'false');
    document.body.classList.add('gacha-pull-open');

    const results = global.GachaSpotlight.fromPulls(pulls, (p) => cardImg(p.card_no, 0));
    await global.GachaSpotlight.play(results, {
      root: spot,
      sfx,
      labels: {
        skip: tt('gacha.skip', 'Skip'),
        hint: tt('gacha.tapContinue', 'Tap to continue'),
      },
    });
  }

  function toResultCards(pulls) {
    return (pulls || []).map((p) => ({
      card_no: p.card_no,
      rarity: p.rarity,
      converted: !!p.converted,
      star_gems: p.star_gems || 0,
      seal_tier: p.seal_tier || null,
      seals: p.seals || 0,
      name_en: p.name_en,
    }));
  }

  function gemBalance() {
    if (Number.isFinite(Number(global.A?.starGems))) {
      return Math.max(0, Number(global.A.starGems));
    }
    return Math.max(0, Number((_info && _info.star_gems) || 0));
  }

  function gachaAgainCost() {
    const cur = (global.A && global.A._gachaLastCurrency) || 'star_gems';
    const mode = (global.A && global.A._gachaLastMode) || _lastMode || 'single';
    if (cur === 'muse_ticket') {
      return {
        kind: cur,
        amount: 1,
        canAfford: museTicketBalance() >= 1 && isMuseBanner(bannerById(_bannerId)),
      };
    }
    if (cur === 'ticket_sr' || cur === 'ticket_ur') {
      const kind = cur === 'ticket_ur' ? 'ur' : 'sr';
      const n = Math.max(1, Number((global.A && global.A._gachaLastTicketCount) || _lastTicketCount || 1));
      return {
        kind: cur,
        amount: n,
        canAfford: tierTicketBalance(kind) >= n && _bannerId === 'standard',
      };
    }
    if (cur === 'tickets') {
      const n = Math.max(1, Number((global.A && global.A._gachaLastTicketCount) || _lastTicketCount || 1));
      return { kind: 'tickets', amount: n, canAfford: ticketBalance() >= n };
    }
    const amount = mode === 'multi'
      ? Number((_info && _info.multi_cost) || 200)
      : Number((_info && _info.single_cost) || 20);
    return { kind: 'gems', amount, canAfford: gemBalance() >= amount };
  }

  function updateGachaAgainButton(opts) {
    const again = el('btn-pack-again');
    if (!again) return;
    const simulated = !!(opts && opts.simulated);
    if (simulated || !(global.A && global.A._fromGacha)) {
      if (simulated) {
        again.hidden = true;
        again.disabled = true;
      }
      return;
    }
    const cost = gachaAgainCost();
    again.hidden = false;
    again.disabled = !cost.canAfford;
    const label = tt('gacha.scoutAgain', 'Scout again');
    if (cost.kind === 'muse_ticket') {
      again.textContent = tt('gacha.scoutAgainMuseTicket', "Scout again · Premium Ticket");
    } else if (cost.kind === 'ticket_sr' || cost.kind === 'ticket_ur') {
      again.textContent = cost.kind === 'ticket_ur'
        ? tt('gacha.scoutAgainUrTicket', 'Scout again · {n} UR+ Ticket(s)', { n: cost.amount })
        : tt('gacha.scoutAgainSrTicket', 'Scout again · {n} SR+ Ticket(s)', { n: cost.amount });
    } else if (cost.kind === 'tickets') {
      again.textContent = tt(
        'gacha.scoutAgainTickets',
        'Scout again · {n} ticket(s)',
        { n: cost.amount }
      );
    } else if (typeof global.starGemCostHtml === 'function') {
      again.innerHTML = label + ' · ' + global.starGemCostHtml(cost.amount);
    } else {
      again.textContent = tt('gacha.scoutAgainGems', 'Scout again · {n}', { n: cost.amount });
    }
  }

  async function showGachaResults(res, opts) {
    const pulls = res.pulls || [];
    const cards = toResultCards(pulls);
    const simulated = !!(opts && opts.simulated) || !!res.simulated;
    global.A = global.A || {};
    global.A._fromGacha = true;
    global.A._gachaLastMode = res.mode || _lastMode;
    global.A._gachaLastCurrency = res.currency === 'scouting_tickets'
      ? 'tickets'
      : (res.currency === 'scouting_ticket_sr' ? 'ticket_sr'
        : (res.currency === 'scouting_ticket_ur' ? 'ticket_ur'
          : (res.currency === 'muse_premium_ticket' ? 'muse_ticket' : 'star_gems')));
    if ((res.currency === 'scouting_tickets'
        || res.currency === 'scouting_ticket_sr'
        || res.currency === 'scouting_ticket_ur')
      && Number(res.count) > 0) {
      global.A._gachaLastTicketCount = Number(res.count);
      _lastTicketCount = Number(res.count);
    }
    if (res.cost != null) global.A._gachaLastCost = Number(res.cost);
    syncGems(res.star_gems);
    syncTickets(res.scouting_tickets);
    syncTierTickets(res.scouting_tickets_sr, res.scouting_tickets_ur);
    if (res.muse_premium_tickets != null) global.A.musePremiumTickets = Number(res.muse_premium_tickets) || 0;
    if (typeof global.showPackResults !== 'function') {
      closeGachaOverlay();
      showScr('gacha');
      return;
    }
    // Ticket pulls can return 6–9 cards (or 12–20). Those must use the multi-row
    // results grid; the single-pack row does not wrap and scrolls sideways.
    const isMulti = (res.mode || _lastMode) === 'multi' || cards.length > 5;
    const title = simulated
      ? tt('gacha.simResultsTitle', 'Gacha (simulation)')
      : (String(res.banner || '').startsWith('birthday:')
        ? tt('gacha.birthdayTitle', 'Birthday Gacha')
        : (res.banner === 'muse10'
          ? tt('gacha.museTitle', "μ's Premium 10-Pull")
          : tt('gacha.title', 'Gacha')));
    // A simulation never reaches the collection, so the pull screen must not offer to share it.
    global.A._packSimulatedCards = simulated ? cards : null;
    // Build results under the overlay, then fly spotlight cards into place.
    global.showPackResults(cards, title, {
      godPack: false,
      starGemsEarned: simulated ? 0 : (res.star_gems_earned || 0),
      gachaMulti: isMulti,
      awaitingFly: true,
      skipRevealSfx: true,
    });
    if (simulated) {
      const sub = el('pack-results-sub');
      if (sub) {
        sub.textContent = tt(
          'gacha.simResultsSub',
          'Simulation only — cards were not added to your collection.'
        );
      }
    }
    await flySpotlightCardsToResults();
    closeGachaOverlay();
    const another = el('btn-pack-another');
    updateGachaAgainButton({ simulated });
    if (another) {
      another.textContent = tt('gacha.backToGacha', 'Back to Gacha');
    }
  }

  async function openGacha(mode, currency, count) {
    if (_pullBusy) return;
    if (!isUnlocked()) {
      toast(tt('gacha.lockedToast', 'Gacha is not available yet.'), 2800);
      return;
    }
    const err = el('gacha-err');
    if (err) err.textContent = '';
    _pullBusy = true;
    const museWasSelected = isMuseBanner(bannerById(_bannerId));
    const payWith = currency === 'tickets' || currency === 'ticket_sr' || currency === 'ticket_ur'
      || currency === 'muse_ticket'
      ? currency
      : 'star_gems';
    const body = {
      currency: payWith,
      banner: _bannerId,
      dupe_reward: typeof global.getDupeRewardPref === 'function' ? global.getDupeRewardPref() : 'gems',
    };
    if (payWith === 'muse_ticket') {
      if (museTicketBalance() < 1 || !isMuseBanner(bannerById(_bannerId))) {
        _pullBusy = false;
        toast(tt('gacha.noMuseTickets', "No μ's Premium 10-Pull Tickets"), 2400);
        if (global.A && global.A._fromGacha) updateGachaAgainButton();
        return;
      }
      body.currency = 'muse_ticket';
      body.count = 10;
      body.mode = 'multi';
      _lastMode = 'multi';
    } else if (payWith === 'ticket_sr' || payWith === 'ticket_ur') {
      const kind = payWith === 'ticket_ur' ? 'ur' : 'sr';
      _ticketPickerCurrency = payWith;
      const n = clampTicketQty(count != null ? count : (_lastTicketCount || 1));
      if (tierTicketBalance(kind) < n || _bannerId !== 'standard') {
        _pullBusy = false;
        toast(
          _bannerId !== 'standard'
            ? tt('gacha.tierTicketStandardOnly', 'SR+ and UR+ Tickets can only be used on the Standard Gacha.')
            : tt('gacha.noTierTickets', 'No tickets of that kind'),
          2400
        );
        if (global.A && global.A._fromGacha) updateGachaAgainButton();
        return;
      }
      body.count = n;
      body.mode = n >= 10 ? 'multi' : 'single';
      _lastMode = body.mode;
      _lastTicketCount = n;
    } else if (payWith === 'tickets') {
      _ticketPickerCurrency = 'tickets';
      const n = clampTicketQty(count != null ? count : (_lastTicketCount || 1));
      if (ticketBalance() < n) {
        _pullBusy = false;
        toast(tt('gacha.noTickets', 'No Scouting Tickets'), 2200);
        if (global.A && global.A._fromGacha) updateGachaAgainButton();
        return;
      }
      body.count = n;
      body.mode = n >= 10 ? 'multi' : 'single';
      _lastMode = body.mode;
      _lastTicketCount = n;
    } else {
      body.mode = mode === 'multi' ? 'multi' : 'single';
      _lastMode = body.mode;
    }
    if (global.A) {
      global.A._gachaLastMode = _lastMode;
      global.A._gachaLastCurrency = payWith;
      global.A._gachaLastTicketCount = _lastTicketCount;
    }
    try {
      closeTicketPicker();
      sfx('screen_open');
      const res = await accountPost('open_gacha', body);
      if (res.seals && typeof global.syncSealsFromPayload === 'function') {
        global.syncSealsFromPayload({ seals: res.seals });
      }
      await loadIdolMap();
      const pulls = res.pulls || [];
      await playSpectacle(pulls);
      await showGachaResults(res);
      _info = {
        ...(_info || {}),
        star_gems: res.star_gems,
        scouting_tickets: res.scouting_tickets,
        scouting_tickets_sr: res.scouting_tickets_sr,
        scouting_tickets_ur: res.scouting_tickets_ur,
      };
      syncGems(res.star_gems);
      syncTickets(res.scouting_tickets);
      syncTierTickets(res.scouting_tickets_sr, res.scouting_tickets_ur);
      applyMuseTickets(res.muse_premium_tickets);
    } catch (e) {
      closeGachaOverlay();
      if (/no longer active/i.test(String(e && e.message))) {
        _bannerId = 'standard';
        void refreshGachaBanners();
        toast(museWasSelected
          ? tt('gacha.museEnded', "That banner needs a μ's Premium 10-Pull Ticket.")
          : tt('gacha.bannerEnded', 'That birthday banner has ended.'), 3200);
        return;
      }
      if (err) err.textContent = e.message || tt('gacha.pullError', 'Could not scout');
      toast(e.message || tt('gacha.pullError', 'Could not scout'), 2800);
    } finally {
      _pullBusy = false;
      if (global.A && global.A._fromGacha) updateGachaAgainButton();
    }
  }

  function wirePackResultsForGacha() {
    const again = el('btn-pack-again');
    const another = el('btn-pack-another');
    const hub = el('btn-pack-hub');
    if (again && !again.dataset.gachaBound) {
      again.dataset.gachaBound = '1';
      again.addEventListener('click', (ev) => {
        if (!(global.A && global.A._fromGacha)) return;
        ev.preventDefault();
        ev.stopImmediatePropagation();
        if (again.disabled || _pullBusy) return;
        const cost = gachaAgainCost();
        if (!cost.canAfford) {
          toast(
            cost.kind === 'tickets' || cost.kind === 'ticket_sr' || cost.kind === 'ticket_ur'
              ? tt('gacha.noTickets', 'No Scouting Tickets')
              : tt('gacha.notEnoughGems', 'Not enough Star Gems'),
            2200
          );
          updateGachaAgainButton();
          return;
        }
        again.disabled = true;
        const cur = global.A._gachaLastCurrency || 'star_gems';
        const mode = global.A._gachaLastMode || 'single';
        const ticketN = global.A._gachaLastTicketCount || 1;
        // Keep _fromGacha set until the next results screen rewrites it.
        if (cur === 'ticket_sr' || cur === 'ticket_ur' || cur === 'tickets') {
          void openGacha('single', cur, ticketN);
        } else if (cur === 'muse_ticket') {
          void openGacha('multi', 'muse_ticket');
        } else {
          void openGacha(mode, 'star_gems');
        }
      }, true);
    }
    if (another && !another.dataset.gachaBound) {
      another.dataset.gachaBound = '1';
      another.addEventListener('click', (ev) => {
        if (!(global.A && global.A._fromGacha)) return;
        ev.stopImmediatePropagation();
        global.A._fromGacha = false;
        void loadGachaScreen();
      }, true);
    }
    if (hub && !hub.dataset.gachaBound) {
      hub.dataset.gachaBound = '1';
      hub.addEventListener('click', () => {
        if (global.A) global.A._fromGacha = false;
      }, true);
    }
  }

  function bind() {
    el('btn-gacha-back')?.addEventListener('click', () => {
      if (typeof global.loadScoutHubScreen === 'function') global.loadScoutHubScreen();
      else showScr('scout');
    });
    el('btn-gacha-single')?.addEventListener('click', () => openGacha('single', 'star_gems'));
    el('btn-gacha-multi')?.addEventListener('click', () => openGacha('multi', 'star_gems'));
    el('btn-gacha-use-tickets')?.addEventListener('click', () => openTicketPicker('tickets'));
    el('btn-gacha-use-muse-ticket')?.addEventListener('click', () => openGacha('multi', 'muse_ticket'));
    el('btn-gacha-use-sr-ticket')?.addEventListener('click', () => openTicketPicker('ticket_sr'));
    el('btn-gacha-use-ur-ticket')?.addEventListener('click', () => openTicketPicker('ticket_ur'));
    el('btn-gacha-tickets-close')?.addEventListener('click', () => closeTicketPicker());
    el('modal-gacha-tickets')?.addEventListener('click', (e) => {
      if (e.target === el('modal-gacha-tickets')) closeTicketPicker();
    });
    el('btn-gacha-ticket-dec')?.addEventListener('click', () => {
      _ticketQty = clampTicketQty(_ticketQty - 1);
      syncTicketQtyUi();
    });
    el('btn-gacha-ticket-inc')?.addEventListener('click', () => {
      _ticketQty = clampTicketQty(_ticketQty + 1);
      syncTicketQtyUi();
    });
    el('gacha-ticket-qty')?.addEventListener('input', () => {
      _ticketQty = clampTicketQty(el('gacha-ticket-qty')?.value);
      syncTicketQtyUi();
    });
    el('btn-gacha-ticket-confirm')?.addEventListener('click', () => {
      void openGacha('single', _ticketPickerCurrency || 'tickets', _ticketQty);
    });
    el('btn-gacha-sim-random')?.addEventListener('click', () => void runGachaSim('random'));
    el('btn-gacha-sim-forced')?.addEventListener('click', () => void runGachaSim('custom'));
    el('btn-gacha-rates')?.addEventListener('click', (ev) => {
      ev.preventDefault();
      ev.stopPropagation();
      void openGachaRates();
    });
    const strip = el('gacha-banners');
    strip?.addEventListener('click', (ev) => {
      const banner = ev.target.closest && ev.target.closest('.gacha-banner');
      if (!banner) return;
      if (ev.target.closest('.gacha-banner-info-btn')) {
        ev.preventDefault();
        ev.stopPropagation();
        void openGachaRates(banner.dataset.bannerId);
        return;
      }
      selectBanner(banner.dataset.bannerId);
    });
    strip?.addEventListener('keydown', (ev) => {
      const banner = ev.target.closest && ev.target.closest('.gacha-banner');
      if (!banner || ev.target.closest('.gacha-banner-info-btn')) return;
      const ids = [...strip.querySelectorAll('.gacha-banner')].map((n) => n.dataset.bannerId);
      const i = ids.indexOf(banner.dataset.bannerId);
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        selectBanner(banner.dataset.bannerId);
      } else if ((ev.key === 'ArrowRight' || ev.key === 'ArrowLeft') && ids.length > 1) {
        ev.preventDefault();
        const next = ids[(i + (ev.key === 'ArrowRight' ? 1 : ids.length - 1)) % ids.length];
        selectBanner(next);
        const node = strip.querySelector('.gacha-banner[data-banner-id="' + next + '"]');
        if (node) node.focus();
      }
    });
    el('btn-gacha-rates-close')?.addEventListener('click', () => closeGachaRates());
    el('modal-gacha-rates')?.addEventListener('click', (e) => {
      if (e.target === el('modal-gacha-rates')) closeGachaRates();
    });
    wirePackResultsForGacha();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }

  global.loadGachaScreen = loadGachaScreen;
  global.openGachaPull = openGacha;
  global.refreshGachaAccess = refreshGachaAccess;
  global.refreshScoutGachaTileArt = refreshScoutGachaTileArt;
  global.syncGachaScoutTile = syncScoutTileLock;
})(typeof window !== 'undefined' ? window : globalThis);
