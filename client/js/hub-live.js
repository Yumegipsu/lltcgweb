/**
 * Main-menu live counters: players online and players in Ranked, shown above the Ranked button.
 *
 * While the hub is on screen and the tab is visible this sends one small `hub_stats` request about
 * every minute. The request doubles as an anonymous heartbeat: `client_id` is a random id kept in
 * this browser only (never tied to an account), and the server counts distinct ids seen recently.
 * Nothing is requested while the tab is hidden or another screen is open, and a failed request just
 * hides the line, so the hub never shows a wrong number or an error.
 */
(function (global) {
  'use strict';

  var CLIENT_ID_KEY = 'tcg_hub_live_client_id';
  var POLL_MS = 60000;
  var MIN_GAP_MS = 15000;

  var state = { timer: null, inFlight: false, lastAt: 0, data: null, observer: null };

  function el(id) {
    return document.getElementById(id);
  }

  function isHubActive() {
    var hub = el('screen-hub');
    return !!(hub && hub.classList.contains('active'));
  }

  function t(key, vars) {
    var fn = global.LLTCG_I18N && global.LLTCG_I18N.t;
    return typeof fn === 'function' ? fn(key, vars || {}) : key;
  }

  function clientId() {
    var id = '';
    try { id = global.localStorage.getItem(CLIENT_ID_KEY) || ''; } catch (e) { /* storage blocked */ }
    if (/^[A-Za-z0-9_-]{8,64}$/.test(id)) return id;
    var bytes = new Uint8Array(12);
    if (global.crypto && global.crypto.getRandomValues) {
      global.crypto.getRandomValues(bytes);
    } else {
      for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
    }
    id = Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    try { global.localStorage.setItem(CLIENT_ID_KEY, id); } catch (e) { /* session-only id is fine */ }
    return id;
  }

  function isCount(n) {
    return typeof n === 'number' && isFinite(n) && n >= 0;
  }

  /** Pure: which pieces of the line to show for a server payload. */
  function describe(data) {
    var out = { online: null, playing: null, searching: null };
    if (!data || typeof data !== 'object') return out;
    if (isCount(data.online)) out.online = Math.floor(data.online);
    var r = data.ranked;
    if (r && typeof r === 'object') {
      if (isCount(r.playing)) out.playing = Math.floor(r.playing);
      if (isCount(r.searching)) out.searching = Math.floor(r.searching);
    }
    return out;
  }

  function render() {
    var box = el('hub-live-stats');
    if (!box) return;
    var d = describe(state.data);
    var onlineEl = el('hub-live-online');
    var rankedEl = el('hub-live-ranked');
    var show = d.online !== null || d.playing !== null;
    box.hidden = !show;
    if (!show) return;
    if (onlineEl) {
      onlineEl.hidden = d.online === null;
      if (d.online !== null) onlineEl.textContent = t('hub.live.online', { n: d.online });
    }
    if (rankedEl) {
      rankedEl.hidden = d.playing === null;
      if (d.playing !== null) {
        var text = t('hub.live.ranked', { n: d.playing });
        if (d.searching) text += ' · ' + t('hub.live.searching', { n: d.searching });
        rankedEl.textContent = text;
      }
    }
  }

  function refresh(force) {
    if (state.inFlight || !isHubActive() || global.document.hidden) return Promise.resolve();
    if (!force && Date.now() - state.lastAt < MIN_GAP_MS) return Promise.resolve();
    if (typeof global.accountGet !== 'function') return Promise.resolve();
    state.inFlight = true;
    state.lastAt = Date.now();
    return global.accountGet('hub_stats', { client_id: clientId() })
      .then(function (d) {
        state.data = d && d.success ? d : null;
      })
      .catch(function () {
        state.data = null;
      })
      .then(function () {
        state.inFlight = false;
        render();
      });
  }

  function tick() {
    if (isHubActive() && !global.document.hidden) refresh(false);
  }

  function start() {
    if (state.timer) return;
    state.timer = global.setInterval(tick, POLL_MS);
  }

  function stop() {
    if (state.timer) global.clearInterval(state.timer);
    state.timer = null;
  }

  function onHubMaybeShown() {
    if (isHubActive()) {
      render();
      start();
      refresh(false);
    } else {
      stop();
    }
  }

  function init() {
    var hub = el('screen-hub');
    if (!hub) return;
    if (typeof global.MutationObserver === 'function') {
      state.observer = new global.MutationObserver(onHubMaybeShown);
      state.observer.observe(hub, { attributes: true, attributeFilter: ['class'] });
    }
    global.document.addEventListener('visibilitychange', function () {
      if (!global.document.hidden) onHubMaybeShown();
    });
    onHubMaybeShown();
  }

  global.TCGHubLive = { refresh: refresh, render: render, describe: describe, clientId: clientId };

  if (global.document.readyState === 'loading') {
    global.document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})(window);
