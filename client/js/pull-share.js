/**
 * Share a pull (booster pack/box or gacha) from the pull results screen.
 *
 * Builds one PNG of every card in the pull on a canvas, then offers:
 *  - the phone's own share sheet (image + message) where the browser supports sharing files,
 *  - X, Bluesky, Threads and Facebook post windows with the message filled in,
 *  - copy image / save image, for anywhere else.
 * Post windows cannot take an image from a link, so the image is copied to the clipboard when one opens
 * and the modal says to paste it. Card art is only drawn from same-origin copies or CORS-enabled
 * images, so the canvas can never be "tainted"; a card that cannot be loaded is drawn as a name plate.
 */
(function (global) {
  'use strict';

  var SITE = 'loveliveradio.ca/tcg';
  var state = { blob: null, url: '', building: false, observer: null };

  function el(id) { return document.getElementById(id); }

  function tt(key, fallback, vars) {
    var I = global.LLTCG_I18N;
    if (I && typeof I.tt === 'function') return I.tt(key, fallback, vars || {});
    var v = I && typeof I.t === 'function' ? I.t(key, vars || {}) : key;
    return v && v !== key ? v : String(fallback).replace(/\{(\w+)\}/g, function (m, k) { return vars && vars[k] != null ? vars[k] : m; });
  }

  function toastMsg(m, ms) {
    if (typeof global.toast === 'function') global.toast(m, ms || 2600);
  }

  function defaultMessage() {
    return tt('pullShare.defaultText', 'I just got this pull in Loveca Web Sim!\n\n' + SITE, { site: SITE });
  }

  /** Pure: columns and card width for n cards (keeps the image a sensible size for a 60-card box). */
  function layoutFor(n) {
    var cols = n <= 5 ? Math.max(1, n) : (n <= 10 ? 5 : (n <= 24 ? 6 : 8));
    var cardW = n > 24 ? 150 : (n > 10 ? 190 : 240);
    return { cols: cols, cardW: cardW, cardH: Math.round(cardW * 88 / 63) };
  }

  function loadImage(url, cors) {
    return new Promise(function (resolve) {
      if (!url) return resolve(null);
      var img = new Image();
      if (cors) img.crossOrigin = 'anonymous';
      var done = false;
      var timer = setTimeout(function () { if (!done) { done = true; resolve(null); } }, 8000);
      img.onload = function () { if (!done) { done = true; clearTimeout(timer); resolve(img); } };
      img.onerror = function () { if (!done) { done = true; clearTimeout(timer); resolve(null); } };
      img.src = url;
    });
  }

  /** Same-origin cached copy first, then the card's own image only if the server allows CORS. */
  async function loadCardArt(card) {
    var cachedUrl = '';
    try {
      if (card.card_no && typeof global.cachedCardImgUrl === 'function') cachedUrl = global.cachedCardImgUrl(card.card_no, 0);
    } catch (e) { /* ignore */ }
    var img = await loadImage(cachedUrl, false);
    if (!img && card.image) img = await loadImage(card.image, true);
    return img;
  }

  function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
  }

  function cardsForShare() {
    var raw = (global.A && global.A.lastPackCards) || [];
    return raw.map(function (c) {
      return typeof global.enrichCard === 'function' ? global.enrichCard(c) : c;
    }).map(function (c, i) { return Object.assign({}, c, { converted: !!raw[i].converted }); });
  }

  var CHASE = { SECE: 1, SEC: 1, SECL: 1, 'SEC+': 1, LLE: 1 };

  function fitText(ctx, text, maxW) {
    text = String(text || '');
    if (ctx.measureText(text).width <= maxW) return text;
    while (text.length > 1 && ctx.measureText(text + '…').width > maxW) text = text.slice(0, -1);
    return text + '…';
  }

  /**
   * Draws the pack screen the way the game shows it: sky background (tile, cloud art, feather), logo,
   * pink-to-white title, and the dark card panel with each card's name above and rarity below.
   */
  async function buildImage() {
    var cards = cardsForShare();
    if (!cards.length) return null;
    var assets = await Promise.all([
      loadImage('bg/ptn.png', false), loadImage('bg/bg_lower.png', false),
      loadImage('bg/deco_lower.png', false), loadImage('tcglogo.png', false),
    ]);
    var ptn = assets[0], clouds = assets[1], feather = assets[2], logo = assets[3];
    var L = layoutFor(cards.length);
    var gap = 16, panelPad = 28, outer = 44;
    var rows = Math.ceil(cards.length / L.cols);
    var cols = Math.min(L.cols, cards.length);
    var nameH = 30, rarH = 38;
    var gridW = cols * L.cardW + (cols - 1) * gap;
    var panelW = Math.max(gridW + panelPad * 2, 560);
    var width = panelW + outer * 2;
    var logoW = Math.min(440, width - 120);
    var logoH = logo ? Math.round(logoW * logo.naturalHeight / logo.naturalWidth) : 0;
    var titleTop = 36 + logoH + 22;
    var panelTop = titleTop + 112;
    var panelH = panelPad * 2 + rows * (nameH + L.cardH + rarH) + (rows - 1) * gap;
    var height = panelTop + panelH + 34 + 64;

    var canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    var ctx = canvas.getContext('2d');

    try {
      if (global.document.fonts && global.document.fonts.load) {
        await Promise.all([global.document.fonts.load('500 44px Kalnia'), global.document.fonts.load('800 18px Nunito')]);
      }
    } catch (e) { /* fonts fall back */ }

    // Sky: gradient, tiled pattern, cloud art, feather (same layers as the page background).
    var sky = ctx.createLinearGradient(0, 0, width, 0);
    sky.addColorStop(0, '#4ec5ff');
    sky.addColorStop(1, '#329dff');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, width, height);
    if (ptn) {
      ctx.fillStyle = ctx.createPattern(ptn, 'repeat');
      ctx.fillRect(0, 0, width, height);
    }
    if (clouds) {
      ctx.globalAlpha = 0.92;
      ctx.drawImage(clouds, 0, 0, width, Math.round(width * clouds.naturalHeight / clouds.naturalWidth));
      ctx.globalAlpha = 1;
    }
    if (feather) {
      var fw = Math.min(width * 0.32, 420), fh = Math.round(fw * feather.naturalHeight / feather.naturalWidth);
      ctx.drawImage(feather, width - fw + 6, Math.round(height * 0.06), fw, fh);
    }

    if (logo) ctx.drawImage(logo, (width - logoW) / 2, 36, logoW, logoH);

    // Title + subtitle, left aligned like the screen.
    var titleEl = el('pack-results-title');
    var title = ((titleEl && titleEl.textContent) || '').trim() || 'Pack Opened';
    var subEl = el('pack-results-sub');
    var sub = ((subEl && subEl.textContent) || '').trim();
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';
    ctx.font = '500 46px Kalnia, Georgia, serif';
    var tg = ctx.createLinearGradient(outer, 0, outer + Math.min(ctx.measureText(title).width, panelW), 0);
    tg.addColorStop(0, '#ffcbe1');
    tg.addColorStop(0.18, '#ffffff');
    tg.addColorStop(1, '#ffffff');
    ctx.fillStyle = tg;
    ctx.fillText(fitText(ctx, title, panelW), outer, titleTop + 44);
    if (sub) {
      ctx.font = '600 20px Nunito, system-ui, sans-serif';
      ctx.fillStyle = '#ffffff';
      ctx.shadowColor = 'rgba(40,70,130,.45)';
      ctx.shadowBlur = 6;
      ctx.fillText(fitText(ctx, sub, panelW), outer, titleTop + 84);
      ctx.shadowBlur = 0;
    }

    // Card panel.
    roundRect(ctx, outer, panelTop, panelW, panelH, 14);
    ctx.fillStyle = 'rgba(6,14,32,.78)';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,.18)';
    ctx.lineWidth = 2;
    ctx.stroke();

    var arts = await Promise.all(cards.map(loadCardArt));
    cards.forEach(function (c, i) {
      var col = i % L.cols, row = Math.floor(i / L.cols);
      var inRow = row === rows - 1 ? cards.length - row * L.cols : L.cols;
      var rowW = inRow * L.cardW + (inRow - 1) * gap;
      var x = outer + (panelW - rowW) / 2 + col * (L.cardW + gap);
      var y = panelTop + panelPad + row * (nameH + L.cardH + rarH + gap);
      var cy = y + nameH;
      ctx.textAlign = 'center';
      var name = (typeof global.cardLocaleName === 'function' ? global.cardLocaleName(c) : '') || c.card_no || '';
      ctx.fillStyle = '#ffffff';
      ctx.font = '700 ' + (L.cardW > 200 ? 16 : 13) + 'px Nunito, system-ui, sans-serif';
      ctx.fillText(fitText(ctx, name, L.cardW + gap - 4), x + L.cardW / 2, y + 20);

      var art = arts[i];
      ctx.save();
      roundRect(ctx, x, cy, L.cardW, L.cardH, 8);
      ctx.clip();
      if (art) {
        if (art.naturalWidth > art.naturalHeight * 1.1) {
          // Landscape Live art: turned upright the same way the pack screen shows it.
          ctx.translate(x + L.cardW / 2, cy + L.cardH / 2);
          ctx.rotate(Math.PI / 2);
          ctx.drawImage(art, -L.cardH / 2, -L.cardW / 2, L.cardH, L.cardW);
        } else {
          ctx.drawImage(art, x, cy, L.cardW, L.cardH);
        }
      } else {
        ctx.fillStyle = 'rgba(255,255,255,.12)';
        ctx.fillRect(x, cy, L.cardW, L.cardH);
        ctx.fillStyle = '#fff';
        ctx.font = '600 15px Nunito, system-ui, sans-serif';
        ctx.fillText(fitText(ctx, name, L.cardW - 16), x + L.cardW / 2, cy + L.cardH / 2);
      }
      if (c.converted) {
        ctx.fillStyle = 'rgba(0,0,0,.55)';
        ctx.fillRect(x, cy, L.cardW, L.cardH);
        ctx.fillStyle = '#fff';
        ctx.font = '800 ' + Math.round(L.cardW / 9) + 'px Nunito, system-ui, sans-serif';
        ctx.fillText(tt('pullShare.converted', 'Duplicate'), x + L.cardW / 2, cy + L.cardH / 2);
      }
      ctx.restore();

      var rar = String(c.rarity || '');
      ctx.font = '900 ' + (L.cardW > 200 ? 26 : 20) + 'px Nunito, system-ui, sans-serif';
      ctx.fillStyle = CHASE[rar.toUpperCase()] ? '#ffd76a' : '#ffffff';
      ctx.fillText(rar, x + L.cardW / 2, cy + L.cardH + 28);
    });

    ctx.textAlign = 'center';
    ctx.fillStyle = '#ffffff';
    ctx.shadowColor = 'rgba(40,70,130,.55)';
    ctx.shadowBlur = 8;
    ctx.font = '800 30px Nunito, system-ui, sans-serif';
    ctx.fillText(SITE, width / 2, height - 30);
    ctx.shadowBlur = 0;

    return new Promise(function (resolve) {
      try {
        canvas.toBlob(function (b) { resolve(b || null); }, 'image/png');
      } catch (e) {
        resolve(null);
      }
    });
  }

  function intentUrls(text) {
    var q = encodeURIComponent(text);
    return {
      x: 'https://twitter.com/intent/tweet?text=' + q,
      bluesky: 'https://bsky.app/intent/compose?text=' + q,
      threads: 'https://www.threads.net/intent/post?text=' + q,
      facebook: 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent('https://' + SITE) + '&quote=' + q,
    };
  }

  function messageText() {
    var ta = el('pull-share-text');
    return ta && ta.value.trim() ? ta.value : defaultMessage();
  }

  async function copyImage() {
    if (!state.blob) return false;
    try {
      if (global.navigator.clipboard && global.ClipboardItem) {
        await global.navigator.clipboard.write([new global.ClipboardItem({ 'image/png': state.blob })]);
        return true;
      }
    } catch (e) { /* fall through */ }
    return false;
  }

  function saveImage() {
    if (!state.url) return;
    var a = document.createElement('a');
    a.href = state.url;
    a.download = 'loveca-pull.png';
    document.body.appendChild(a);
    a.click();
    a.remove();
    toastMsg(tt('pullShare.saved', 'Image saved'));
  }

  function openPost(kind) {
    var url = intentUrls(messageText())[kind];
    if (!url) return;
    // Open first (needs the click), then copy: the image cannot ride along in a link.
    global.open(url, '_blank', 'noopener');
    copyImage().then(function (ok) {
      toastMsg(ok
        ? tt('pullShare.copiedPaste', 'Image copied: paste it into your post')
        : tt('pullShare.saveAttach', 'Save the image, then attach it to your post'), 4200);
    });
  }

  async function nativeShare() {
    if (!state.blob) return;
    var file = new File([state.blob], 'loveca-pull.png', { type: 'image/png' });
    try {
      await global.navigator.share({ files: [file], text: messageText() });
    } catch (e) {
      if (e && e.name !== 'AbortError') toastMsg(tt('pullShare.failed', 'Could not open sharing'));
    }
  }

  function canShareFiles() {
    try {
      if (!global.navigator.share || !global.navigator.canShare || !state.blob) return false;
      return global.navigator.canShare({ files: [new File([state.blob], 'loveca-pull.png', { type: 'image/png' })] });
    } catch (e) { return false; }
  }

  function closeModal() {
    var m = el('pull-share-overlay');
    if (m) m.remove();
    if (state.url) { URL.revokeObjectURL(state.url); state.url = ''; }
    state.blob = null;
  }

  function btn(label, cls, onClick) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = cls;
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
  }

  function openModal() {
    closeModal();
    var ov = document.createElement('div');
    ov.id = 'pull-share-overlay';
    ov.className = 'llc-menu-screen pull-share-overlay';
    ov.setAttribute('role', 'dialog');
    ov.setAttribute('aria-modal', 'true');
    var shell = document.createElement('div');
    shell.className = 'account-shell pull-share-shell';
    var panel = document.createElement('div');
    panel.className = 'panel account-panel pull-share-panel';
    var head = document.createElement('div');
    head.className = 'account-screen-head';
    var h = document.createElement('h2');
    h.textContent = tt('pullShare.title', 'Share your pull');
    head.appendChild(btn(tt('pullShare.close', 'Close'), 'btn-ghost', closeModal));
    head.appendChild(h);
    var img = document.createElement('img');
    img.className = 'pull-share-preview';
    img.alt = '';
    var ta = document.createElement('textarea');
    ta.id = 'pull-share-text';
    ta.className = 'pull-share-text';
    ta.rows = 3;
    ta.value = defaultMessage();
    ta.setAttribute('aria-label', tt('pullShare.messageLabel', 'Message'));
    var hint = document.createElement('p');
    hint.className = 'pull-share-hint';
    hint.textContent = tt('pullShare.hint', 'Post windows cannot attach the picture for you. The image is copied when one opens: paste it into your post.');
    var row = document.createElement('div');
    row.className = 'pull-share-row';
    panel.appendChild(head);
    panel.appendChild(img);
    panel.appendChild(ta);
    panel.appendChild(row);
    panel.appendChild(hint);
    shell.appendChild(panel);
    ov.appendChild(shell);
    ov.addEventListener('click', function (e) { if (e.target === ov) closeModal(); });
    document.body.appendChild(ov);
    return { img: img, row: row };
  }

  async function onShareClick() {
    if (state.building) return;
    state.building = true;
    var b = el('btn-pack-share');
    if (b) b.disabled = true;
    try {
      var blob = await buildImage();
      if (!blob) {
        toastMsg(tt('pullShare.failed', 'Could not build the share image'), 3200);
        return;
      }
      var ui = openModal();
      state.blob = blob;
      state.url = URL.createObjectURL(blob);
      ui.img.src = state.url;
      if (canShareFiles()) ui.row.appendChild(btn(tt('pullShare.native', 'Share…'), 'btn-grad', nativeShare));
      ui.row.appendChild(btn('X', 'btn-out', function () { openPost('x'); }));
      ui.row.appendChild(btn('Bluesky', 'btn-out', function () { openPost('bluesky'); }));
      ui.row.appendChild(btn('Threads', 'btn-out', function () { openPost('threads'); }));
      ui.row.appendChild(btn('Facebook', 'btn-out', function () { openPost('facebook'); }));
      ui.row.appendChild(btn(tt('pullShare.copyImage', 'Copy image'), 'btn-out', function () {
        copyImage().then(function (ok) {
          toastMsg(ok ? tt('pullShare.copied', 'Image copied') : tt('pullShare.copyFailed', 'Copy is not supported here: use Save image'));
        });
      }));
      ui.row.appendChild(btn(tt('pullShare.saveImage', 'Save image'), 'btn-out', saveImage));
    } finally {
      state.building = false;
      if (b) b.disabled = false;
    }
  }

  /** Simulated gacha pulls never reach the player's collection, so they are not shareable as real pulls. */
  function shareable() {
    var A = global.A || {};
    var cards = A.lastPackCards;
    return !!(cards && cards.length && cards !== A._packSimulatedCards);
  }

  function syncButton() {
    var b = el('btn-pack-share');
    if (b) b.hidden = !shareable();
  }

  function init() {
    var actions = document.querySelector('#screen-pack-results .pack-results-actions');
    var scr = el('screen-pack-results');
    if (!actions || !scr || el('btn-pack-share')) return;
    var b = btn(tt('pullShare.button', 'Share pull'), 'btn-out', onShareClick);
    b.id = 'btn-pack-share';
    b.hidden = true;
    var hub = el('btn-pack-hub');
    actions.insertBefore(b, hub || null);
    if (typeof global.MutationObserver === 'function') {
      state.observer = new global.MutationObserver(function () {
        if (scr.classList.contains('active')) {
          b.textContent = tt('pullShare.button', 'Share pull');
          syncButton();
        }
      });
      state.observer.observe(scr, { attributes: true, attributeFilter: ['class'] });
    }
  }

  global.TCGPullShare = { layoutFor: layoutFor, intentUrls: intentUrls, buildImage: buildImage, shareable: shareable };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})(window);
