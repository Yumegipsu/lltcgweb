/**
 * Keeps the page's text up to date.
 *
 * A tab left open over an update, or a cached i18n.js, lacks the strings of whatever the server
 * added since, and would show the raw key ("missions.milestone.xyz"). This fetches the current
 * i18n.js and merges its strings into the ones in use:
 *   - at load, when i18n.js is not the version index.html asked for (LLTCG_I18N.VERSION)
 *   - ensure(keys), before showing text whose keys came from the server
 */
(function (global) {
  'use strict';

  const RETRY_MS = 60000;
  let pending = null;
  let lastTry = 0;

  function has(key) {
    const I18N = global.LLTCG_I18N;
    return !key || !I18N || I18N.t(key) !== key;
  }

  function merge(into, from) {
    Object.keys(from).forEach((k) => {
      if (from[k] && typeof from[k] === 'object' && into[k] && typeof into[k] === 'object') merge(into[k], from[k]);
      else into[k] = from[k];
    });
  }

  /** Fetch the current strings. Resolves true when they were merged; at most one try a minute. */
  function refresh() {
    if (pending) return pending;
    const inUse = global.LLTCG_I18N;
    if (!inUse || !inUse.STRINGS || (lastTry && Date.now() - lastTry < RETRY_MS)) return Promise.resolve(false);
    lastTry = Date.now();
    pending = new Promise((resolve) => {
      const s = document.createElement('script');
      const done = (ok) => {
        clearTimeout(timer);
        pending = null;
        s.remove();
        resolve(ok);
      };
      const timer = setTimeout(() => done(false), 8000); // a later arrival is still merged
      s.onload = () => {
        const fresh = global.LLTCG_I18N;
        // Everything already holds the first object (locale, listeners): keep it, take the strings.
        global.LLTCG_I18N = inUse;
        if (!fresh || fresh === inUse || !fresh.STRINGS) { done(false); return; }
        merge(inUse.STRINGS, fresh.STRINGS);
        try { inUse.applyI18n(document); } catch (e) { /* the strings are in place all the same */ }
        done(true);
      };
      s.onerror = () => done(false);
      s.src = './i18n.js?fresh=' + Date.now();
      document.head.appendChild(s);
    });
    return pending;
  }

  /** Make sure these keys have text before they are shown. Never rejects. */
  async function ensure(keys) {
    if ((keys || []).every(has)) return true;
    await refresh();
    return (keys || []).every(has);
  }

  global.LLTCGI18nRefresh = { ensure, refresh, has };

  const tag = document.querySelector('script[src*="i18n.js?v="]:not([src*="log_i18n"])');
  const wanted = tag && (tag.getAttribute('src').match(/[?&]v=(\d+)/) || [])[1];
  if (wanted && global.LLTCG_I18N && String(global.LLTCG_I18N.VERSION || '') !== wanted) void refresh();
})(window);
