/**
 * CPU Live odds (Hard / Expert).
 *
 * 1. Own Live: the chance each set of Lives clears, from the real remaining deck (as an unordered
 *    pile: the order is never read), not from an average Yell.
 * 2. Opponent Live: a score estimate from public cards only (Stage, Blade, Waiting Room, Success
 *    Lives, number of set cards). Never the opponent's hand or deck.
 *
 * The pick maximises the chance to win the match, using the judge rules: every set Live must clear
 * from one shared Heart pool, higher score wins the round, a tie gives both a Success Live except
 * to a player who already has two.
 */
(function (global) {
  'use strict';

  const SAMPLES = { expert: 400, hard: 160 };
  /** Share of a match win lost per Live card that ends in the Waiting Room. */
  const LIVE_CARD_COST = 0.012;
  const OPP_PRIOR_CARDS = 8;
  const OPP_PRIOR_HEART_RATE = 0.55;
  const GENERIC_OPP_LIVES = [
    { score: 1, req: [{ color: 'any', count: 3 }] },
    { score: 2, req: [{ color: 'any', count: 5 }] },
    { score: 3, req: [{ color: 'any', count: 7 }] },
  ];

  function rng(seed) {
    let a = (seed >>> 0) || 0x9e3779b9;
    return function () {
      a = (a + 0x6d2b79f5) >>> 0;
      let t = a;
      t = Math.imul(t ^ (t >>> 15), t | 1);
      t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function hashStr(str) {
    let h = 2166136261;
    for (let i = 0; i < str.length; i++) {
      h ^= str.charCodeAt(i);
      h = Math.imul(h, 16777619);
    }
    return h >>> 0;
  }

  const norm = (c) => (typeof global.normalizeHeartColor === 'function'
    ? global.normalizeHeartColor(c)
    : String(c || 'any').toLowerCase());

  function isLive(c) {
    return !!c && (c.card_type === 'ライブ' || c.card_type_en === 'Live');
  }

  /** Blade Hearts and score icons one card shows when revealed by a Yell. */
  function yellFace(card) {
    const src = typeof global.cpuLookupYellCard === 'function' ? global.cpuLookupYellCard(card) : card;
    let colors = [];
    if (typeof global.cpuCardBladeHeartColors === 'function') {
      colors = global.cpuCardBladeHeartColors(src) || [];
    } else {
      (src?.blade_hearts || []).forEach((bh) => {
        const t = typeof bh === 'string' ? bh : (bh?.color || bh?.type || '');
        if (t && t !== 'draw' && t !== 'score') colors.push(norm(t));
      });
    }
    let score = 0;
    if (typeof global.cardYellScoreIconCount === 'function') {
      score = global.cardYellScoreIconCount(src) || 0;
    } else {
      (src?.blade_hearts || []).forEach((bh) => {
        if (bh === 'score' || bh?.type === 'score') score++;
      });
    }
    return { colors: colors.map(norm), score };
  }

  function emptyPool() {
    return { colors: {}, wild: 0, total: 0, score: 0 };
  }

  function addHeart(pool, color) {
    const c = norm(color);
    pool.total++;
    if (c === 'all') pool.wild++;
    else if (c !== 'any') pool.colors[c] = (pool.colors[c] || 0) + 1;
  }

  function poolFromColors(list) {
    const pool = emptyPool();
    (list || []).forEach((c) => addHeart(pool, c));
    return pool;
  }

  /** Every Live in the set is paid from one pool; "all" Hearts pay any colour, gray Hearts only "any". */
  function poolClears(pool, reqLists) {
    const need = {};
    let totalNeed = 0;
    reqLists.forEach((req) => (req || []).forEach((r) => {
      const n = Number(r.count || 1);
      const c = norm(r.color);
      totalNeed += n;
      if (c !== 'any' && c !== 'all') need[c] = (need[c] || 0) + n;
    }));
    if (pool.total < totalNeed) return false;
    let deficit = 0;
    Object.keys(need).forEach((c) => {
      deficit += Math.max(0, need[c] - (pool.colors[c] || 0));
    });
    return deficit <= pool.wild;
  }

  /** Stage pool plus one Yell sample, with the set's own Yell rules applied. */
  function mergePool(base, yell, rule) {
    const pool = { colors: { ...base.colors }, wild: base.wild, total: base.total + yell.total, score: yell.score };
    if (rule.wild) {
      pool.wild += yell.total;
    } else if (rule.forced) {
      pool.colors[rule.forced] = (pool.colors[rule.forced] || 0) + yell.total;
    } else {
      pool.wild += yell.wild;
      Object.keys(yell.colors).forEach((c) => {
        pool.colors[c] = (pool.colors[c] || 0) + yell.colors[c];
      });
    }
    return pool;
  }

  /** Draw `count` faces without replacement; when the pile runs out the refill pile is used. */
  function sampleYell(faces, refill, count, rand) {
    const pool = emptyPool();
    let left = count;
    [faces, refill].forEach((pile) => {
      if (left <= 0 || !pile.length) return;
      const idx = pile.map((_, i) => i);
      const take = Math.min(left, idx.length);
      for (let i = 0; i < take; i++) {
        const j = i + Math.floor(rand() * (idx.length - i));
        const tmp = idx[i]; idx[i] = idx[j]; idx[j] = tmp;
        const f = pile[idx[i]];
        f.colors.forEach((c) => addHeart(pool, c));
        pool.score += f.score;
      }
      left -= take;
    });
    return pool;
  }

  function revealCount(s, pid) {
    const blades = typeof global.estimateYellBlade === 'function' ? global.estimateYellBlade(s, pid) : 0;
    const lm = s?.live_modifiers?.[pid] || {};
    return Math.max(0, blades - Number(lm.yell_reveal_reduction || 0) + Number(lm.extra_yell_reveal || 0));
  }

  function liveReq(live, s, pid) {
    if (typeof global.effectiveLiveRequiredHearts === 'function') {
      return global.effectiveLiveRequiredHearts(live, s, pid);
    }
    return live?.required_hearts || live?.hearts || [];
  }

  function setRule(lives, s, pid) {
    let forced = null;
    let wild = false;
    lives.forEach((l) => {
      if (typeof global.cpuLiveHasYellWildcard === 'function' && global.cpuLiveHasYellWildcard(l)) wild = true;
      if (!forced && typeof global.cpuYellBladesForcedColor === 'function') {
        const f = global.cpuYellBladesForcedColor(s, pid, l);
        if (f) forced = norm(f);
      }
    });
    return { forced, wild };
  }

  /**
   * Own Yell samples from the real remaining deck. Null when the deck contents are not available.
   * @returns {{base:object, yells:object[]}|null}
   */
  function ownSamples(cpu, s, pid, n) {
    // Own-seat view: the deck itself. Solo CPU view: the server sends the card numbers left, sorted.
    let deck = Array.isArray(cpu?.main_deck) ? cpu.main_deck.filter((c) => c && c.card_no) : [];
    if (!deck.length && Array.isArray(cpu?.main_deck_cards)) {
      deck = cpu.main_deck_cards.filter(Boolean).map((no) => ({ card_no: String(no) }));
    }
    if (!deck.length) return null;
    const faces = deck.map(yellFace);
    const refill = (cpu.waiting_room || []).filter(Boolean).map(yellFace);
    const count = revealCount(s, pid);
    const stage = typeof global.stageHeartPool === 'function' ? global.stageHeartPool(cpu) : [];
    const skill = typeof global.cpuLiveStartSkillHeartPool === 'function' ? global.cpuLiveStartSkillHeartPool(cpu) : [];
    const base = poolFromColors(stage.concat(skill));
    const rand = rng(hashStr(`${s?.room_id || ''}|${s?.turn}|${pid}|${deck.length}|${count}`));
    const yells = [];
    for (let i = 0; i < n; i++) yells.push(sampleYell(faces, refill, count, rand));
    return { base, yells };
  }

  /** Per-sample score of a set of own Lives: 0 when it fails, else Live scores plus score icons. */
  function setScores(samples, lives, s, pid) {
    const reqs = lives.map((l) => liveReq(l, s, pid));
    const rule = setRule(lives, s, pid);
    const printed = lives.reduce((t, l) => t + Number(l.score || 0), 0);
    return samples.yells.map((y) => {
      const pool = mergePool(samples.base, y, rule);
      return poolClears(pool, reqs) ? Math.max(1, printed + pool.score) : 0;
    });
  }

  function subsets(items, maxSize) {
    const out = [[]];
    const n = Math.min(items.length, 8);
    for (let mask = 1; mask < (1 << n); mask++) {
      const pick = [];
      for (let i = 0; i < n; i++) if (mask & (1 << i)) pick.push(items[i]);
      if (pick.length <= maxSize) out.push(pick);
    }
    return out;
  }

  // -------------------------------------------------------------------------------------------
  // Opponent read (public information only)
  // -------------------------------------------------------------------------------------------

  /**
   * Chance of each opponent Live score this round. Key 0 = no Live or a failed Live.
   * @returns {Object<number,number>}
   */
  function oppScoreDist(s, cpuPid, read, n) {
    const oppId = cpuPid === 'p1' ? 'p2' : 'p1';
    const opp = s?.players?.[oppId];
    if (!opp) return { 0: 1 };
    const setCount = (opp.live_zone || []).filter(Boolean).length;
    const oppDone = !!s?.live_ready?.[oppId];
    if (oppDone && setCount === 0) return { 0: 1 };

    const seen = []
      .concat(opp.waiting_room || [], Object.values(opp.stage || {}), opp.success_lives || [])
      .filter((c) => c && c.card_no);
    const seenFaces = seen.map(yellFace);
    const stageColors = (read?.stageHearts || (typeof global.stageHeartPool === 'function' ? global.stageHeartPool(opp) : []))
      .map(norm);
    const fallbackColors = stageColors.filter((c) => c !== 'any' && c !== 'all');
    const base = poolFromColors(stageColors);
    const count = revealCount(s, oppId);
    const rand = rng(hashStr(`opp|${s?.room_id || ''}|${s?.turn}|${count}|${seen.length}`));
    const pSeen = seenFaces.length / (seenFaces.length + OPP_PRIOR_CARDS);
    const pools = [];
    for (let i = 0; i < n; i++) {
      const y = emptyPool();
      for (let k = 0; k < count; k++) {
        if (seenFaces.length && rand() < pSeen) {
          const f = seenFaces[Math.floor(rand() * seenFaces.length)];
          f.colors.forEach((c) => addHeart(y, c));
          y.score += f.score;
        } else if (rand() < OPP_PRIOR_HEART_RATE) {
          addHeart(y, fallbackColors.length ? fallbackColors[Math.floor(rand() * fallbackColors.length)] : 'any');
        }
      }
      pools.push(mergePool(base, y, { forced: null, wild: false }));
    }

    const known = [];
    const seenNo = new Set();
    seen.concat((opp.live_zone || []).filter((c) => c && c.card_no && c.name)).forEach((c) => {
      if (!isLive(c) || seenNo.has(c.card_no)) return;
      seenNo.add(c.card_no);
      known.push({ score: Number(c.score || 0), req: liveReq(c, s, oppId) });
    });
    const cands = known.length >= 3 ? known : known.concat(GENERIC_OPP_LIVES);
    const maxSize = oppDone ? Math.min(3, setCount) : 2;

    // What they would set from what they can see: the highest score that clears at least half the time.
    const options = [];
    subsets(cands, maxSize).forEach((pick) => {
      if (!pick.length) return;
      const reqs = pick.map((l) => l.req);
      const printed = pick.reduce((t, l) => t + l.score, 0);
      let clears = 0;
      let iconSum = 0;
      pools.forEach((p) => {
        if (poolClears(p, reqs)) { clears++; iconSum += p.score; }
      });
      const pClear = clears / pools.length;
      if (pClear <= 0) return;
      options.push({ printed, pClear, icons: clears ? Math.round(iconSum / clears) : 0 });
    });
    const likely = options.filter((o) => o.pClear >= 0.5).sort((a, b) => b.printed - a.printed || b.pClear - a.pClear);
    const ranked = likely.length
      ? likely
      : options.sort((a, b) => b.pClear - a.pClear).slice(0, 1);
    const byScore = [];
    ranked.forEach((o) => {
      if (!byScore.some((x) => x.printed === o.printed)) byScore.push(o);
    });

    // They may hold no Live they can clear, and may not hold the best one. Measured in CPU duels a player
    // clears a Live in about half of all rounds, so the chance of a real attempt is kept near that.
    const hand = Number(read?.handCount ?? (opp.hand || []).length ?? 0);
    const real = oppDone ? 0.75 : 0.7 * (1 - Math.pow(0.8, Math.max(0, hand)));
    const tiers = byScore.slice(0, 3);
    const weights = [0.5, 0.3, 0.2].slice(0, tiers.length);
    const wSum = weights.reduce((t, w) => t + w, 0) || 1;
    const dist = { 0: 0 };
    let left = 1;
    tiers.forEach((o, i) => {
      const p = real * weights[i] / wSum;
      left -= p;
      const sc = Math.max(1, o.printed + o.icons);
      dist[sc] = (dist[sc] || 0) + p * o.pClear;
      dist[0] += p * (1 - o.pClear);
    });
    dist[0] += left;
    return dist;
  }

  // -------------------------------------------------------------------------------------------
  // Match value
  // -------------------------------------------------------------------------------------------

  let valueTable = null;

  /** Chance to win the match from (my Success Lives, their Success Lives) for evenly matched players. */
  function matchValue(my, opp) {
    if (!valueTable) {
      const pMe = 0.3, pOpp = 0.3, pTie = 0.2;
      const V = [];
      for (let m = 0; m <= 3; m++) {
        V.push([]);
        for (let o = 0; o <= 3; o++) V[m].push(m >= 3 ? 1 : o >= 3 ? 0 : 0.5);
      }
      for (let it = 0; it < 200; it++) {
        for (let m = 2; m >= 0; m--) {
          for (let o = 2; o >= 0; o--) {
            const tm = m < 2 ? m + 1 : m;
            const to = o < 2 ? o + 1 : o;
            const stay = (1 - pMe - pOpp - pTie) + (tm === m && to === o ? pTie : 0);
            const move = pMe * V[m + 1][o] + pOpp * V[m][o + 1] + (tm === m && to === o ? 0 : pTie * V[tm][to]);
            V[m][o] = move / (1 - stay);
          }
        }
      }
      valueTable = V;
    }
    return valueTable[Math.min(3, Math.max(0, my))][Math.min(3, Math.max(0, opp))];
  }

  function roundValue(my, opp, myScore, oppScore) {
    if (myScore <= 0 && oppScore <= 0) return matchValue(my, opp);
    if (myScore > oppScore) return matchValue(my + 1, opp);
    if (oppScore > myScore) return matchValue(my, opp + 1);
    return matchValue(my < 2 ? my + 1 : my, opp < 2 ? opp + 1 : opp);
  }

  // -------------------------------------------------------------------------------------------
  // Pick
  // -------------------------------------------------------------------------------------------

  global.cpuLiveOddsEnabled = function cpuLiveOddsEnabled(tier, pid) {
    if (tier !== 'hard' && tier !== 'expert') return false;
    if (global.CPU_LIVE_ODDS_OFF === true) return false;
    if (global.__cpuLiveOddsSeatOff && global.__cpuLiveOddsSeatOff[pid]) return false;
    return true;
  };

  /**
   * Best set of Lives to add to Live storage.
   * @param {object} ctx cpuCtx
   * @param {object[]} liveInHand Lives in hand
   * @param {object[]} stored Lives already in Live storage
   * @param {number} canAdd free Live storage slots
   * @returns {{lives:object[], rows:object[], oppDist:object}|null} null when the odds cannot be worked out
   */
  global.cpuPickLiveSetByOdds = function cpuPickLiveSetByOdds(ctx, liveInHand, stored, canAdd) {
    const { s, cpu, cpuId, tier, read } = ctx || {};
    if (!s || !cpu || !global.cpuLiveOddsEnabled(tier, cpuId)) return null;
    const n = SAMPLES[tier] || 160;
    const samples = ownSamples(cpu, s, cpuId, n);
    if (!samples) return null;
    const oppDist = oppScoreDist(s, cpuId, read, n);
    const oppScores = Object.keys(oppDist).map(Number);
    const my = (cpu.success_lives || []).length;
    const oppWins = read?.successCount ?? 0;
    const fixed = (stored || []).filter(isLive);
    const noise = tier === 'hard' ? 0.02 : 0;
    const rows = [];
    let best = null;
    subsets(liveInHand || [], Math.max(0, canAdd)).forEach((add) => {
      const lives = fixed.concat(add);
      const scores = lives.length ? setScores(samples, lives, s, cpuId) : samples.yells.map(() => 0);
      let value = 0;
      let clears = 0;
      let wasted = 0;
      scores.forEach((sc) => {
        if (sc > 0) clears++;
        let wonRound = 0;
        oppScores.forEach((os) => {
          const p = oppDist[os];
          value += p * roundValue(my, oppWins, sc, os);
          if (sc > 0 && sc >= os && !(sc === os && my >= 2)) wonRound += p;
        });
        wasted += lives.length - wonRound;
      });
      value /= scores.length;
      wasted /= scores.length;
      const row = {
        ids: add.map((c) => c.instance_id),
        score: lives.reduce((t, l) => t + Number(l.score || 0), 0),
        pClear: lives.length ? clears / scores.length : 0,
        value: value - wasted * LIVE_CARD_COST + (noise ? (Math.random() - 0.5) * noise : 0),
      };
      rows.push(row);
      if (!best || row.value > best.row.value) best = { row, add };
    });
    rows.sort((a, b) => b.value - a.value);
    return { lives: best ? best.add : [], rows, oppDist };
  };

  global.cpuLiveOddsInternals = {
    poolFromColors, poolClears, mergePool, sampleYell, subsets, matchValue, roundValue, oppScoreDist, ownSamples, setScores, rng,
  };
})(typeof window !== 'undefined' ? window : globalThis);
