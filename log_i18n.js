/* Client-side game log / skill-prompt localization (English server text → ja / es / ko / zh / th / pt / fr) */
(function (global) {
  'use strict';

  var namePairs = null;
  var namePairsKo = null;
  var namePairsZh = null;
  var namePairsTh = null;

  var SKILL_BRACKETS = {
    'On Enter': '登場時',
    'On Leave': '退場時',
    'Live Start': 'ライブ開始',
    'Live Success': 'ライブ成功',
    'Activated': '起動',
    'Always': '常時',
    'Automatic': '自動',
    'Auto': '自動',
    'Once per turn': 'ターン1回',
    'Twice per turn': 'ターン2回',
    'Twice per Turn': 'ターン2回',
    'Center': 'センター',
    'Yell': 'エール',
  };

  var SKILL_BRACKETS_ES = {
    'On Enter': 'Al entrar',
    'On Leave': 'Al salir',
    'Live Start': 'Inicio de Live',
    'Live Success': 'Éxito de Live',
    'Activated': 'Activada',
    'Always': 'Siempre',
    'Automatic': 'Automático',
    'Auto': 'Automático',
    'Once per turn': 'Una vez por turno',
    'Twice per turn': 'Dos veces por turno',
    'Twice per Turn': 'Dos veces por turno',
    'Center': 'Centro',
    'Yell': 'Yell',
  };

  var SKILL_BRACKETS_KO = {
    'On Enter': '등장 시',
    'On Leave': '퇴장 시',
    'Live Start': '라이브 개시',
    'Live Success': '라이브 성공',
    'Activated': '기동',
    'Always': '상시',
    'Automatic': '자동',
    'Auto': '자동',
    'Once per turn': '턴에 1회',
    'Twice per turn': '턴당 2회',
    'Twice per Turn': '턴당 2회',
    'Center': '센터',
    'Yell': 'Yell',
  };

  var SKILL_BRACKETS_ZH = {
    'On Enter': '入场时',
    'On Leave': '离场时',
    'Live Start': '现场开始',
    'Live Success': '现场成功',
    'Activated': '起动',
    'Always': '永续',
    'Automatic': '自动',
    'Auto': '自动',
    'Once per turn': '每回合1次',
    'Twice per turn': '每回合2次',
    'Twice per Turn': '每回合2次',
    'Center': '中央',
    'Yell': 'Yell',
    'Left Side': '左侧',
    'Right Side': '右侧',
  };

  var SKILL_BRACKETS_TH = {
    'On Enter': 'เมื่อเข้าสนาม',
    'On Leave': 'เมื่อออกจากสนาม',
    'Live Start': 'เริ่ม Live',
    'Live Success': 'Live สำเร็จ',
    'Activated': 'เปิดใช้',
    'Always': 'ต่อเนื่อง',
    'Continuous': 'ต่อเนื่อง',
    'Automatic': 'อัตโนมัติ',
    'Auto': 'อัตโนมัติ',
    'Once per turn': 'เทิร์นละ 1 ครั้ง',
    'Twice per turn': 'เทิร์นละ 2 ครั้ง',
    'Twice per Turn': 'เทิร์นละ 2 ครั้ง',
    'Center': 'เซ็นเตอร์',
    'Yell': 'Yell',
    'Left Side': 'ฝั่งซ้าย',
    'Right Side': 'ฝั่งขวา',
  };

  var SLOT_JA = { left: '左', center: 'センター', right: '右' };

  var SLOT_KO = { left: '왼쪽', center: '센터', right: '오른쪽' };
  var SLOT_ZH = { left: '左侧', center: '中央', right: '右侧' };
  var SLOT_TH = { left: 'ซ้าย', center: 'เซ็นเตอร์', right: 'ขวา' };
  var SKILL_BRACKETS_PT = {
    'On Enter': 'Ao Entrar',
    'On Leave': 'Ao Sair',
    'Live Start': 'Início de Live',
    'Live Success': 'Live Bem-Sucedida',
    'Activated': 'Ativado',
    'Always': 'Sempre',
    'Automatic': 'Automático',
    'Auto': 'Automático',
    'Once per turn': 'Uma vez por turno',
    'Twice per turn': 'Duas vezes por turno',
    'Twice per Turn': 'Duas vezes por turno',
    'Center': 'Centro',
    'Yell': 'Grito',
    'Left Side': 'Lado Esquerdo',
    'Right Side': 'Lado Direito',
  };

  var SLOT_PT = { left: 'esquerda', center: 'centro', right: 'direita' };

  var SKILL_BRACKETS_FR = {
    'On Enter': 'À l\'entrée',
    'On Leave': 'À la sortie',
    'Live Start': 'Début de Live',
    'Live Success': 'Live réussi',
    'Activated': 'Activé',
    'Always': 'Permanent',
    'Automatic': 'Automatique',
    'Auto': 'Automatique',
    'Once per turn': 'Une fois par tour',
    'Once per Turn': 'Une fois par tour',
    'Twice per turn': 'Deux fois par tour',
    'Twice per Turn': 'Deux fois par tour',
    'Center': 'Centre',
    'Yell': 'Yell',
    'Left Side': 'Côté gauche',
    'Right Side': 'Côté droit',
  };

  var SLOT_FR = { left: 'gauche', center: 'centre', right: 'droite' };



  var HEART_COLOR_JA = {
    red: '赤',
    blue: '青',
    green: '緑',
    yellow: '黄',
    purple: '紫',
    pink: 'ピンク',
    any: '任意',
  };

  /** English server message → i18n.js log key (exact match before regex). */
  var EXACT_LOG_KEYS = {
    'Game started! Coin flip — winner chooses who goes first.': 'log.gameStartedCoinFlip',
    'Preparation: each player drew 6 cards and placed 3 Energy in storage.': 'log.preparationDrawEnergy',
    'Preparation — Mulligan: you may replace any number of opening hand cards once.': 'log.preparationMulligan',
    'LIVE Phase: place 0–3 cards (Live or Member) face-down in Live storage (draw 1 per card placed), then end LIVE Phase.': 'log.livePhaseIntro',
    'Both players reveal Live storage simultaneously.': 'log.bothRevealLive',
    'No Lives played this turn.': 'log.noLivesThisTurn',
    'Remaining Live storage sent to Waiting Room.': 'log.remainingLiveToWr',
    'Neither player had cards in hand to put into the Waiting Room.': 'log.neitherWrFromHand',
    'Neither player could draw (deck empty).': 'log.neitherCouldDraw',
    'Neither player succeeds — no Live winner this turn.': 'log.neitherLiveWinner',
    'Coin flip — continued automatically (player did not respond in time).': 'log.coinFlipAuto',
    '=== LIVE Phase ===': 'log.dividerLive',
    '=== Performance Phase ===': 'log.dividerPerformance',
    '=== Live Show ===': 'log.dividerLiveShow',
    '=== Live Win/Loss Check Phase ===': 'log.dividerLiveJudge',
    '=== Live Win/Loss Check ===': 'log.dividerLiveJudge',
    'The turn is over. The Live was not cleared.': 'log.tourEncoreTimeUp',
  };

  function tLog(key, vars) {
    var i18n = global.LLTCG_I18N;
    if (i18n && typeof i18n.t === 'function') return i18n.t(key, vars);
    return key;
  }

  function translateExact(msg) {
    var key = EXACT_LOG_KEYS[msg];
    if (key) return tLog(key);
    var cpu = msg.match(/^CPU deck: (.+)$/);
    if (cpu) return translateOpponentLabels(tLog('log.cpuDeck', { label: cpu[1] }));
    var turnBegin = msg.match(/^=== Turn (\d+) begins ===$/);
    if (turnBegin) return tLog('log.dividerTurnBegin', { turn: turnBegin[1] });
    var turnDash = msg.match(/^--- Turn (\d+) ---$/);
    if (turnDash) return tLog('log.dividerTurn', { turn: turnDash[1] });
    var disc = msg.match(/^(.+) disconnected\. (.+) wins!$/);
    if (disc) return tLog('log.disconnectedWin', { loser: disc[1], winner: disc[2] });
    return null;
  }

  function translateHeartList(raw) {
    if (!raw || !raw.trim()) return raw;
    return raw.split(/\s*,\s*/).map(function (part) {
      var p = part.trim().toLowerCase();
      return HEART_COLOR_JA[p] || part;
    }).join(', ');
  }

  function translateStructuredLine(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | ラウンド失敗（全ライブ成功が必要）' : '';
      return m[1] + ' ライブ披露！ 刃: ' + m[2] +
        ' | ハート: [' + translateHeartList(m[3]) + ']' +
        ' | ライブ成功: ' + m[4] + ' | 失敗: ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'ライブスコア: ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + ' のライブ勝利 — ' + m[2] + 'は失敗。';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + ' このライブ勝利！「' + m[2] + '」を成功ライブに追加。';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 コイントス：' + m[1] + ' の勝ち — 時間切れのため先攻を自動選択。';

    return null;
  }

  function translateStructuredLineEs(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | Ronda fallida (no todos los Lives tuvieron éxito)' : '';
      return m[1] + ' presentó Live. Cuchillas: ' + m[2] +
        ' | Corazones: [' + m[3] + ']' +
        ' | Live exitoso: ' + m[4] + ' | Fallidos: ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'Puntuaciones Live: ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + ' gana el Live — ' + m[2] + ' falló.';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + ' gana este Live. "' + m[2] + '" añadido a los éxitos.';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 Lanzamiento de moneda: ' + m[1] + ' ganó — primer jugador elegido automáticamente (tiempo agotado).';

    return null;
  }

  function translateStructuredLinePt(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | Rodada falhou (nem todas as Lives tiveram sucesso)' : '';
      return m[1] + ' realizou Live! Blades: ' + m[2] +
        ' | Corações: [' + m[3] + ']' +
        ' | Live bem-sucedida: ' + m[4] + ' | Falhas: ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'Pontuações Live: ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + ' venceu a Live — ' + m[2] + ' falhou.';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + ' venceu esta Live! "' + m[2] + '" adicionada aos bem-sucedidos.';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 Cara ou coroa: ' + m[1] + ' venceu — primeiro jogador escolhido automaticamente (tempo esgotado).';

    return null;
  }

  function translateStructuredLineFr(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | Manche échouée (toutes les Lives n\'ont pas réussi)' : '';
      return m[1] + ' a réalisé une Live ! Blades : ' + m[2] +
        ' | Cœurs : [' + m[3] + ']' +
        ' | Live réussi : ' + m[4] + ' | Échecs : ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'Scores Live : ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + ' remporte la Live — ' + m[2] + ' a échoué.';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + ' remporte cette Live ! "' + m[2] + '" ajoutée aux réussites.';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 Pile ou face : ' + m[1] + ' a gagné — premier joueur choisi automatiquement (temps écoulé).';

    return null;
  }

  function translateStructuredLineKo(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | 라운드 실패 (모든 Live가 성공하지 못함)' : '';
      return m[1] + ' Live 진행! 블레이드: ' + m[2] +
        ' | 하트: [' + m[3] + ']' +
        ' | Live 성공: ' + m[4] + ' | 실패: ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'Live 점수: ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + '의 Live 승리 — ' + m[2] + ' 실패.';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + '이 이 Live에서 승리! "' + m[2] + '"이(가) 성공 Live에 추가됨.';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 코인 던지기: ' + m[1] + ' 승리 — 시간 초과로 선공이 자동 선택됨.';

    return null;
  }

  function translateStructuredLineZh(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | 回合失败（未能全部Live成功）' : '';
      return m[1] + ' 进行了Live！Blade：' + m[2] +
        ' | 心形：[' + m[3] + ']' +
        ' | Live成功：' + m[4] + ' | 失败：' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'Live分数：' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + '取得Live胜利 — ' + m[2] + '失败。';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + '赢得本次Live！"' + m[2] + '"已加入成功Live。';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 抛硬币：' + m[1] + '获胜 — 超时，已自动决定先攻。';

    return null;
  }

  function translateStructuredLineTh(msg) {
    var m;

    m = msg.match(/^(.+?) performed Live! Blades: (\d+) \| Hearts: \[([^\]]*)\] \| Live success: (\d+) \| Failed: (\d+)( \| Round: failed \(not all Lives succeeded\))?$/);
    if (m) {
      var roundNote = m[6] ? ' | รอบล้มเหลว (Live ไม่สำเร็จครบทุกใบ)' : '';
      return m[1] + ' ทำการแสดง Live! เบลด: ' + m[2] +
        ' | หัวใจ: [' + m[3] + ']' +
        ' | Live สำเร็จ: ' + m[4] + ' | ล้มเหลว: ' + m[5] + roundNote;
    }

    m = msg.match(/^Live Scores: (.+?) = (\d+) \| (.+?) = (\d+)$/);
    if (m) return 'คะแนน Live: ' + m[1] + ' = ' + m[2] + ' | ' + m[3] + ' = ' + m[4];

    m = msg.match(/^(.+?) wins the Live — (.+) failed\.$/);
    if (m) return m[1] + ' ชนะ Live — ' + m[2] + ' ล้มเหลว';

    m = msg.match(/^(.+?) wins this Live! "(.+)" added to successes\.$/);
    if (m) return m[1] + ' ชนะ Live นี้! "' + m[2] + '" ถูกเพิ่มเป็น Live สำเร็จ';

    m = msg.match(/^(.+) has no valid Live cards!$/);
    if (m) return m[1] + tLog('log.hasNoValidLive');

    m = msg.match(/^(.+) — choose a Live card for Success Live\.$/);
    if (m) return m[1] + tLog('log.chooseSuccessLive');

    if (msg.endsWith(' — score tied; Success Live blocked; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied; Success Live blocked; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedBlocked');
    }
    if (msg.endsWith(' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.')) {
      return msg.slice(0, -' — score tied, but already has 2 Success Lives; Live cards sent to Waiting Room.'.length) +
        tLog('log.scoreTiedCap');
    }

    m = msg.match(/^🪙 Coin flip: (.+) won — first player chosen automatically \(time expired\)\.$/);
    if (m) return '🪙 โยนเหรียญ: ' + m[1] + ' ชนะ — หมดเวลา จึงเลือกผู้เล่นก่อนอัตโนมัติ';

    return null;
  }

  var DIFFICULTY_JA = {
    Easy: 'イージー', Normal: 'ノーマル', Hard: 'ハード',
    easy: 'イージー', normal: 'ノーマル', hard: 'ハード',
  };

  /** CPU opponent label + difficulty (player names in log lines). */
  function translateOpponentLabels(msg) {
    return String(msg)
      .replace(/\bCPU\s*\((Easy|Normal|Hard)\)/g, function (_m, d) {
        return 'COM（' + (DIFFICULTY_JA[d] || d) + '）';
      })
      .replace(/\bCPU\b/g, 'COM')
      .replace(/\b(Easy|Normal|Hard)\b/g, function (m) { return DIFFICULTY_JA[m] || m; });
  }

  /**
   * Phase / system phrases that contain the card name "Energy" — must run before
   * replaceCardNames (catalog has name_en "Energy" → エネルギー).
   */
  var STRUCTURAL_PHRASE_RULES = [
    [/^=== LIVE Phase ===$/, '=== ライブフェイズ ==='],
    [/^=== Performance Phase ===$/, '=== パフォーマンスフェイズ ==='],
    [/^=== Live Show ===$/, '=== ライブショー ==='],
    [/^=== Live Win\/Loss Check Phase ===$/, '=== ライブ勝敗判定 ==='],
    [/^=== Live Win\/Loss Check ===$/, '=== ライブ勝敗判定 ==='],
    [/^=== Turn (\d+) begins ===$/, '=== ターン$1 開始 ==='],
    [/^--- Turn (\d+) ---$/, '--- ターン $1 ---'],
    [/^Game started! Coin flip — winner chooses who goes first\.$/, 'ゲーム開始！コイントス — 勝者が先攻を選びます。'],
    [/^Preparation: each player drew 6 cards and placed 3 Energy in storage\.$/, '準備：各プレイヤーは6枚引き、エネルギー3枚を置きました。'],
    [/^Preparation — Mulligan: you may replace any number of opening hand cards once\.$/, '準備 — マリガン：初手を任意枚数、1回だけ入れ替えできます。'],
    [/^LIVE Phase: place 0–3 cards \(Live or Member\) face-down in Live storage \(draw 1 per card placed\), then end LIVE Phase\.$/, 'ライブフェイズ：ライブ置き場に0〜3枚（ライブまたはメンバー）を裏向きで置き（1枚につき1枚ドロー）、ライブフェイズを終了。'],
    [/^Both players reveal Live storage simultaneously\.$/, '両プレイヤーが同時にライブ置き場を公開。'],
    [/^No Lives played this turn\.$/, 'このターンはライブなし。'],
    [/^Remaining Live storage sent to Waiting Room\.$/, '残りのライブ置き場のカードを控え室へ。'],
    [/^Neither player had cards in hand to put into the Waiting Room\.$/, '手札を控え室に置けるカードがどちらもありませんでした。'],
    [/^Neither player could draw \(deck empty\)\.$/, 'どちらもドローできませんでした（デッキが空）。'],
    [/^Neither player succeeds — no Live winner this turn\.$/, 'どちらも成功せず — このターンのライブ勝者なし。'],
    [/^Coin flip — continued automatically \(player did not respond in time\)\.$/, 'コイントス — 時間切れのため自動続行。'],
    [/^CPU deck: (.+)$/, 'COMデッキ：$1'],
    [/ — End Main Phase\.$/, ' — メインフェイズ終了。'],
    [/ completed mulligan\.$/, ' マリガン完了。'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' マリガン：$1枚引き直し。'],
    [/ mulliganed: kept hand\.$/, ' マリガン：手札キープ。'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, 'マリガン — $1 が$2枚、$3 が$4枚引き直し。'],
    [/ resigned\. (.+) wins!$/, ' リタイア。$1 の勝利！'],
    [/ WINS with 3 successful Lives!$/, ' ライブ3回成功で勝利！'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' バトンタッチ！コストが$1に減少。'],
    [/ — (\d+) Energy under \[(.+)\] returned to the Energy deck\.$/, ' — [$2]の下のエネルギー$1枚をエネルギーデッキに置いた。'],
    [/ used Baton Touch! Cost reduced to (\d+)\. \((\d+) Energy under replaced Member carried over\.\)$/, ' バトンタッチ！コストが$1に減少。（置き換えメンバー下のエネルギー$2枚を引き継ぎ）'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' 2枚目のバトンタッチ！コストが$1に減少。'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' $1枚を置き場に裏向きでセット（$2/3）。'],
    [/ placed card\(s\) in Live storage\.$/, ' ライブ置き場にカードをセット。'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — ライブ選択を確定（置き場$1枚）。'],
    [/ — locked in LIVE selection\.$/, ' — ライブ選択を確定。'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — ドローフェイズ：ドロー不可（デッキと控え室が空）。'],
    [/ — Draw Phase\.$/, ' — ドローフェイズ。'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — アクティブフェイズ：エネルギーとメンバーをアクティブに。'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — エネルギーフェイズ：置き場満杯（$1/$2）、エネルギー追加なし。'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — エネルギーフェイズ：エネルギーデッキにカードなし。'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — エネルギーフェイズ：エネルギー$1枚を置き場に（$2/$3）。'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, 'ステージルール：オープニングセール終了。メンバーのコストが元に戻ります。'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — メインフェイズ時間切れ（自動終了）。'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — ライブフェイズ時間切れ（自動確定）。'],
    [/ — Yell retry: drew (\d+) card\(s\) for Blade\.$/, ' — エール再試行：刃分$1枚ドロー。'],
    [/ — Yell retry reduced by (\d+) \(drew 0 of (\d+) Blade\)\.$/, ' — エール再試行：$1減少（刃$2枚中0枚ドロー）。'],
    [/ — Deck bonus: Yell reveals (\d+) more card\(s\)\.$/, ' — デッキボーナス：エールの公開枚数 +$1。'],
    [/ — Yell reduced by (\d+) \(drew (\d+) of (\d+) Blade\)\.$/, ' — エール：$1減少（刃$3枚中$2枚ドロー）。'],
    [/ — Support LIVE \(Yell\): drew (\d+) card\(s\) for Blade\.$/, ' — サポートライブ（エール）：刃分$1枚ドロー。'],
    [/ — Drew (\d+) card\(s\) from Yell draw icon\(s\)\.$/, ' — エールドローアイコンから$1枚ドロー。'],
    [/ — (\d+) non-Live card\(s\) from storage sent to Waiting Room\.$/, ' — 置き場の非ライブカード$1枚を控え室へ。'],
    [/ — (\d+) other successful Live\(s\) in storage cannot be placed \(only 1 Success Live per Judge win\); sent to Waiting Room\.$/, ' — 置き場の他の成功ライブ$1枚は追加不可（判定勝利ごとに成功ライブ1枚）、控え室へ。'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] $2枚ドロー（アクティブ→ウェイト）。'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] スキルをスキップ。'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] 起動。'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] ライブ開始スキップ。'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] ライブ成功スキップ。'],
    [/ — \[([^\]]+)\] Yell cards to Waiting Room; Yell again \(Blade hearts from prior Yell lost\)\.$/, ' — [$1] エールカードを控え室へ、再エール（前回エールの刃ハート消失）。'],
    [/put 1 Energy from Energy deck into Wait\./, 'エネルギーデッキからエネルギー1枚をウェイトに。'],
    [/put 1 Energy from Energy deck into Wait \(excess hearts\)\./, 'エネルギーデッキからエネルギー1枚をウェイトに（余剰ハート）。'],
    [/put 1 Energy from Energy deck into Wait \(fewer Energy\)\./, 'エネルギーデッキからエネルギー1枚をウェイトに（エネルギー不足）。'],
    [/put 1 Energy from Energy deck into Wait \(Yell revealed Live\)\./, 'エネルギーデッキからエネルギー1枚をウェイトに（エールで公開したライブ）。'],
    [/could not put Energy into Wait \(Energy deck empty\)\./, 'エネルギーをウェイトに置けません（エネルギーデッキが空）。'],
    [/added (\d+) Member cards? from Waiting Room to hand\./, '控え室からメンバーカード$1枚を手札に加えた。'],
    [/no Member card in Waiting Room to add to hand\./, '控え室に手札へ加えるメンバーカードがない。'],
    [/Live SUCCESS/, 'ライブ成功'],
    [/Live FAIL/, 'ライブ失敗'],
    [/Live failed/, 'ライブ失敗'],
    [/Live succeeded/, 'ライブ成功'],
    [/ is activating a skill \(([^)]+)\)…$/, ' がスキルを発動中（$1）…'],
    [/ is activating a skill…$/, ' がスキルを発動中…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 コイントス：$1 の勝ち — 自分が先攻！'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 コイントス：$1 の勝ち — $2 が先攻！'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 ライブ3回成功で勝利！'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1のターン — メインフェイズ（アクティブ・エネルギー・ドロー完了）。'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1のターン — メインフェイズ（アクティブ・エネルギー・ドロー完了）。'],
    [/^(.+) turn — Main Phase…$/, '$1のターン — メインフェイズ…'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, '両プレイヤーが手札$1枚を控え室に置きました。'],
    [/Both players drew \(([^)]+)\)\.$/, '両プレイヤーがドロー（$1）。'],
    [/Both players' Stage Members gain \+(\d+) Blade\.?$/, '両プレイヤーのステージのメンバー全員が刃+$1。'],
    [/put (\d+) opponent Stage Member\(s\) into Wait\.?$/, '相手ステージのメンバー$1体をウェイトに。'],
    [/ had no card in hand to discard\.$/, ' 手札に捨てるカードがなかった。'],
    [/ had no cards in hand to discard\.$/, ' 手札に捨てるカードがなかった。'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' $1枚ドローしたが手札に捨てるカードがなかった。'],
    [/ disconnected\. (.+) wins!$/, ' 切断。$1 の勝利！'],
    [/ wins the Live — (.+) failed\.$/, ' のライブ勝利 — $1は失敗。'],
    [/ wins this Live! "/, ' このライブ勝利！「'],
    [/" added to successes\.$/, '」を成功ライブに追加。'],
    [/Live Scores: /, 'ライブスコア: '],
    [/ — Active Phase: エネルギー and Members refreshed\.$/, ' — アクティブフェイズ：エネルギーとメンバーをアクティブに。'],
    [/ — エネルギー Phase: placed 1 エネルギー in storage \((\d+)\/(\d+)\)\.$/, ' — エネルギーフェイズ：エネルギー1枚を置き場に（$1/$2）。'],
    [/^(.+)'s turn — メインフェイズ \(Active · エネルギー · Draw complete\)\.$/, '$1のターン — メインフェイズ（アクティブ・エネルギー・ドロー完了）。'],
    [/^(.+) turn — メインフェイズ \(Active · エネルギー · Draw complete\)\.$/, '$1のターン — メインフェイズ（アクティブ・エネルギー・ドロー完了）。'],
  ];

  /** Regex rules applied after card-name swap (order matters). */
  var PHRASE_RULES = [
    [/ overplayed onto (.+)\.$/, ' $1の上に上書きプレイ。'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' ' + card + 'を' + (SLOT_JA[slot] || slot) + 'エリアにプレイ。';
    }],
    [/ is performing Live with (.+)\.$/, ' がライブを披露：$1。'],
    [/Waiting Room/g, '控え室'],
    [/Live storage/g, 'ライブ置き場'],
    [/Success Live card storage/g, '成功ライブ置き場'],
    [/Success Live/g, '成功ライブ'],
    [/Energy deck/g, 'エネルギーデッキ'],
    [/Main Deck/g, 'メインデッキ'],
    [/Stage Member/g, 'ステージのメンバー'],
    [/Baton Touch/g, 'バトンタッチ'],
  ];

  /** Core structural phrases for Spanish (high-frequency turn / phase / Live lines). */
  var STRUCTURAL_PHRASE_RULES_ES = [
    [/ — End Main Phase\.$/, ' — Fin de la Fase principal.'],
    [/ completed mulligan\.$/, ' completó el muligan.'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' hizo muligan: volvió a robar $1 carta(s).'],
    [/ mulliganed: kept hand\.$/, ' hizo muligan: conservó la mano.'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, 'Muligan — $1 robó de nuevo $2, $3 robó de nuevo $4.'],
    [/ resigned\. (.+) wins!$/, ' se rindió. ¡$1 gana!'],
    [/ WINS with 3 successful Lives!$/, ' GANA con 3 Lives exitosos.'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' usó Baton Touch. Costo reducido a $1.'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' usó un segundo Baton Touch. Costo reducido a $1.'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' colocó $1 carta(s) boca abajo en almacenamiento ($2/3).'],
    [/ placed card\(s\) in Live storage\.$/, ' colocó carta(s) en almacenamiento de Live.'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — selección Live confirmada ($1 carta(s) en almacenamiento).'],
    [/ — locked in LIVE selection\.$/, ' — selección Live confirmada.'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — Fase de robo: no pudo robar (mazo y Sala de espera vacíos).'],
    [/ — Draw Phase\.$/, ' — Fase de robo.'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — Fase activa: Energía y Miembros renovados.'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — Fase de Energía: almacenamiento lleno ($1/$2), no se añadió Energía.'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — Fase de Energía: no quedan cartas en el mazo de Energía.'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — Fase de Energía: colocó $1 de Energía en almacenamiento ($2/$3).'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, 'Regla de escenario: la oferta de apertura terminó. Los Miembros vuelven a costar lo normal.'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — Fase principal: tiempo agotado (fin automático).'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — Fase Live: tiempo agotado (confirmación automática).'],
    [/^(.+?)(?:'s|') Live Phase\.$/, 'Fase Live de $1.'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] robó $2 (Activo → Espera).'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] habilidad opcional omitida.'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] activada.'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] Live Start omitido.'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] Live Success omitido.'],
    [/Live SUCCESS/, 'Live EXITOSO'],
    [/Live FAIL/, 'Live FALLIDO'],
    [/Live failed/, 'Live fallido'],
    [/Live succeeded/, 'Live exitoso'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Turno de $1 — Fase principal (Activa · Energía · Robo completos).'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Turno de $1 — Fase principal (Activa · Energía · Robo completos).'],
    [/^(.+) turn — Main Phase…$/, 'Turno de $1 — Fase principal…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 Lanzamiento de moneda: $1 ganó y eligió ir primero.'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 Lanzamiento de moneda: $1 ganó y eligió que $2 vaya primero.'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 ¡$1 GANA con 3 Lives exitosos!'],
    [/ disconnected\. (.+) wins!$/, ' se desconectó. ¡$1 gana!'],
    [/ had no card in hand to discard\.$/, ' no tenía carta en mano para descartar.'],
    [/ had no cards in hand to discard\.$/, ' no tenía cartas en mano para descartar.'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' robó $1 pero no tenía cartas en mano para descartar.'],
    [/ is performing Live with (.+)\.$/, ' está presentando Live con $1.'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, 'Ambos jugadores pusieron $1 carta(s) en la Sala de espera.'],
    [/Both players drew \(([^)]+)\)\.$/, 'Ambos jugadores robaron ($1).'],
  ];

  /** Core structural phrases for Korean (high-frequency turn / phase / Live lines). */
  var STRUCTURAL_PHRASE_RULES_KO = [
    [/ — End Main Phase\.$/, ' — 메인 페이즈 종료.'],
    [/ completed mulligan\.$/, ' 멀리건 완료.'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' 멀리건: $1장 다시 뽑음.'],
    [/ mulliganed: kept hand\.$/, ' 멀리건: 패 유지.'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, '멀리건 — $1 $2장, $3 $4장 다시 뽑음.'],
    [/ resigned\. (.+) wins!$/, ' 기권. $1 승리!'],
    [/ WINS with 3 successful Lives!$/, ' Live 3회 성공으로 승리!'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' 바톤 터치 사용! 코스트가 $1(으)로 감소.'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' 두 번째 바톤 터치 사용! 코스트가 $1(으)로 감소.'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' 카드 $1장을 뒤집어 보관함에 배치 ($2/3).'],
    [/ placed card\(s\) in Live storage\.$/, ' Live 보관함에 카드를 배치.'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — Live 선택 확정 (보관함 $1장).'],
    [/ — locked in LIVE selection\.$/, ' — Live 선택 확정.'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — 드로우 페이즈: 드로우 불가 (덱과 대기실이 비어 있음).'],
    [/ — Draw Phase\.$/, ' — 드로우 페이즈.'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — 액티브 페이즈: 에너지와 멤버가 리프레시됨.'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — 에너지 페이즈: 보관함이 가득 차 ($1/$2), 에너지가 추가되지 않음.'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — 에너지 페이즈: 에너지 덱에 카드가 남아 있지 않음.'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — 에너지 페이즈: 에너지 $1장을 보관함에 배치 ($2/$3).'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, '스테이지 규칙: 오프닝 세일이 끝났어요. 멤버의 코스트가 원래대로 돌아와요.'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — 메인 페이즈 시간 초과 (자동 종료).'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — Live 페이즈 시간 초과 (자동 확정).'],
    [/^(.+?)(?:'s|') Live Phase\.$/, '$1의 Live 페이즈.'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] $2장 드로우 (액티브 → 웨이트).'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] 선택 스킬 건너뜀.'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] 발동.'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] 라이브 개시 건너뜀.'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] 라이브 성공 건너뜀.'],
    [/Live SUCCESS/, 'Live 성공'],
    [/Live FAIL/, 'Live 실패'],
    [/Live failed/, 'Live 실패'],
    [/Live succeeded/, 'Live 성공'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1의 턴 — 메인 페이즈 (액티브 · 에너지 · 드로우 완료).'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1의 턴 — 메인 페이즈 (액티브 · 에너지 · 드로우 완료).'],
    [/^(.+) turn — Main Phase…$/, '$1의 턴 — 메인 페이즈…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 코인 던지기: $1 승리 — 선공을 선택함!'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 코인 던지기: $1 승리 — $2 를 선공으로 선택함!'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 Live 3회 성공으로 승리!'],
    [/ disconnected\. (.+) wins!$/, ' 연결 끊김. $1 승리!'],
    [/ had no card in hand to discard\.$/, ' 손에 버릴 카드가 없었음.'],
    [/ had no cards in hand to discard\.$/, ' 손에 버릴 카드가 없었음.'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' $1장 드로우했지만 손에 버릴 카드가 없었음.'],
    [/ is performing Live with (.+)\.$/, ' 이 $1로 Live 진행 중.'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, '두 플레이어 모두 $1장을 대기실로 보냄.'],
    [/Both players drew \(([^)]+)\)\.$/, '두 플레이어 모두 드로우함 ($1).'],
  ];


  var STRUCTURAL_PHRASE_RULES_ZH = [
    [/ — End Main Phase\.$/, ' — 主要阶段结束。'],
    [/ completed mulligan\.$/, ' 完成换牌。'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' 调度：重抽 $1 张。'],
    [/ mulliganed: kept hand\.$/, ' 调度：保留手牌。'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, '调度 — $1 重抽 $2，$3 重抽 $4。'],
    [/ resigned\. (.+) wins!$/, ' 投降。$1 获胜！'],
    [/ WINS with 3 successful Lives!$/, ' 以3次成功Live获胜！'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' 使用了接棒！费用降至 $1。'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' 使用了第二次接棒！费用降至 $1。'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' 将 $1 张卡正面朝下放入存放区（$2/3）。'],
    [/ placed card\(s\) in Live storage\.$/, ' 将卡放入Live存放区。'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — 已锁定Live选择（存放区 $1 张）。'],
    [/ — locked in LIVE selection\.$/, ' — 已锁定Live选择。'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — 抽牌阶段：无法抽牌（牌组与等候室均为空）。'],
    [/ — Draw Phase\.$/, ' — 抽牌阶段。'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — 激活阶段：能量与成员已重整。'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — 能量阶段：存放区已满（$1/$2），未添加能量。'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — 能量阶段：能量牌组中没有卡。'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — 能量阶段：将$1张能量放入存放区（$2/$3）。'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, '舞台规则：开场特惠结束，成员费用恢复原价。'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — 主要阶段超时（自动结束）。'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — Live阶段超时（自动锁定）。'],
    [/^(.+?)(?:'s|') Live Phase\.$/, '$1的Live阶段。'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] 抽了 $2 张（激活 → Wait）。'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] 跳过了可选技能。'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] 发动。'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] 跳过了Live开始。'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] 跳过了Live成功。'],
    [/Live SUCCESS/, 'Live成功'],
    [/Live FAIL/, 'Live失败'],
    [/Live failed/, 'Live失败'],
    [/Live succeeded/, 'Live成功'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1的回合 — 主要阶段（激活 · 能量 · 抽牌完成）。'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, '$1的回合 — 主要阶段（激活 · 能量 · 抽牌完成）。'],
    [/^(.+) turn — Main Phase…$/, '$1的回合 — 主要阶段…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 抛硬币：$1 获胜 — 选择先攻！'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 抛硬币：$1 获胜 — 选择 $2 先攻！'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 以3次成功Live获胜！'],
    [/ disconnected\. (.+) wins!$/, ' 断线。$1 获胜！'],
    [/ had no card in hand to discard\.$/, ' 手牌没有可弃置的卡。'],
    [/ had no cards in hand to discard\.$/, ' 手牌没有可弃置的卡。'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' 抽了 $1 张但手牌没有可弃置的卡。'],
    [/ is performing Live with (.+)\.$/, ' 正在用 $1 进行Live。'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, '双方各将 $1 张卡放入等候室。'],
    [/Both players drew \(([^)]+)\)\.$/, '双方都抽了牌（$1）。'],
  ];

  var STRUCTURAL_PHRASE_RULES_TH = [
    [/ — End Main Phase\.$/, ' — จบเฟสหลัก'],
    [/ completed mulligan\.$/, ' มัลลิแกนเสร็จแล้ว'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' มัลลิแกน: จั่วใหม่ $1 ใบ'],
    [/ mulliganed: kept hand\.$/, ' มัลลิแกน: เก็บมือ'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, 'มัลลิแกน — $1 จั่วใหม่ $2, $3 จั่วใหม่ $4'],
    [/ resigned\. (.+) wins!$/, ' ยอมแพ้ $1 ชนะ!'],
    [/ WINS with 3 successful Lives!$/, ' ชนะด้วย Live สำเร็จ 3 ครั้ง!'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' ใช้บาตองทัช! ต้นทุนลดเหลือ $1'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' ใช้บาตองทัชครั้งที่สอง! ต้นทุนลดเหลือ $1'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' วางการ์ด $1 ใบคว่ำหน้าในที่เก็บ ($2/3)'],
    [/ placed card\(s\) in Live storage\.$/, ' วางการ์ดในที่เก็บ Live'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — ล็อกการเลือก Live แล้ว (ที่เก็บ $1 ใบ)'],
    [/ — locked in LIVE selection\.$/, ' — ล็อกการเลือก Live แล้ว'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — เฟสจั่ว: จั่วไม่ได้ (เด็คและห้องรอว่าง)'],
    [/ — Draw Phase\.$/, ' — เฟสจั่ว'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — เฟสแอคทีฟ: พลังงานและสมาชิกถูกรีเฟรชแล้ว'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — เฟสพลังงาน: ที่เก็บเต็ม ($1/$2) ไม่ได้เพิ่มพลังงาน'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — เฟสพลังงาน: ไม่มีการ์ดเหลือในเด็คพลังงาน'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — เฟสพลังงาน: วางพลังงาน $1 ใบในที่เก็บ ($2/$3)'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, 'กติกาเวที: ลดราคาเปิดงานจบแล้ว คอสต์ของสมาชิกกลับเป็นปกติ'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — เฟสหลักหมดเวลา (จบอัตโนมัติ)'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — เฟส Live หมดเวลา (ล็อกอัตโนมัติ)'],
    [/^(.+?)(?:'s|') Live Phase\.$/, 'เฟส Live ของ $1'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] จั่ว $2 (แอคทีฟ → Wait)'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] ข้ามสกิลทางเลือก'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] เปิดใช้'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] ข้ามเริ่ม Live'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] ข้าม Live สำเร็จ'],
    [/Live SUCCESS/, 'Live สำเร็จ'],
    [/Live FAIL/, 'Live ล้มเหลว'],
    [/Live failed/, 'Live ล้มเหลว'],
    [/Live succeeded/, 'Live สำเร็จ'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'เทิร์นของ $1 — เฟสหลัก (แอคทีฟ · พลังงาน · จั่ว เสร็จแล้ว)'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'เทิร์นของ $1 — เฟสหลัก (แอคทีฟ · พลังงาน · จั่ว เสร็จแล้ว)'],
    [/^(.+) turn — Main Phase…$/, 'เทิร์นของ $1 — เฟสหลัก…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 โยนเหรียญ: $1 ชนะ — เลือกไปก่อน!'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 โยนเหรียญ: $1 ชนะ — เลือกให้ $2 ไปก่อน!'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 ชนะด้วย Live สำเร็จ 3 ครั้ง!'],
    [/ disconnected\. (.+) wins!$/, ' ตัดการเชื่อมต่อ $1 ชนะ!'],
    [/ had no card in hand to discard\.$/, ' ไม่มีการ์ดในมือให้ทิ้ง'],
    [/ had no cards in hand to discard\.$/, ' ไม่มีการ์ดในมือให้ทิ้ง'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' จั่ว $1 แต่ไม่มีการ์ดในมือให้ทิ้ง'],
    [/ is performing Live with (.+)\.$/, ' กำลังแสดง Live ด้วย $1'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, 'ผู้เล่นทั้งสองวางการ์ด $1 ใบลงห้องรอ'],
    [/Both players drew \(([^)]+)\)\.$/, 'ผู้เล่นทั้งสองจั่วแล้ว ($1)'],
  ];

  /** Term replacement for Spanish (order matters; Baton Touch stays English). */
  var PHRASE_RULES_ES = [
    [/Success Live card storage/g, 'almacenamiento de Live exitoso'],
    [/Live storage/g, 'almacenamiento de Live'],
    [/Success Live/g, 'Live exitoso'],
    [/Waiting Room/g, 'Sala de espera'],
    [/Energy deck/g, 'mazo de Energía'],
    [/Main Deck/g, 'mazo principal'],
    [/from your hand/g, 'de tu mano'],
    [/your hand/g, 'tu mano'],
    [/your deck/g, 'tu mazo'],
    [/your Stage/g, 'tu Escenario'],
    [/Member card/g, 'carta de Miembro'],
    [/Live card/g, 'carta Live'],
    [/Energy/g, 'Energía'],
    [/Member/g, 'Miembro'],
    [/ overplayed onto (.+)\.$/, ' sobrescribió sobre $1.'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      var slots = { left: 'izquierda', center: 'centro', right: 'derecha' };
      return ' jugó ' + card + ' en el área ' + (slots[slot] || slot) + '.';
    }],
  ];

  /** Term replacement for Brazilian Portuguese (order matters). */
  var PHRASE_RULES_PT = [
    [/Success Live card storage/g, 'Zona de Lives Bem-Sucedidas'],
    [/Live storage/g, 'Zona de Live'],
    [/Success Live/g, 'Live Bem-Sucedida'],
    [/Waiting Room/g, 'Sala de Espera'],
    [/Energy deck/g, 'Deck de Energia'],
    [/Main Deck/g, 'Deck Principal'],
    [/from your hand/g, 'da sua mão'],
    [/your hand/g, 'sua mão'],
    [/your deck/g, 'seu deck'],
    [/your Stage/g, 'seu Palco'],
    [/Member card/g, 'carta Membro'],
    [/Live card/g, 'carta Live'],
    [/Energy/g, 'Energia'],
    [/Member/g, 'Membro'],
    [/ overplayed onto (.+)\.$/, ' sobrescreveu em $1.'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' jogou ' + card + ' na área ' + (SLOT_PT[slot] || slot) + '.';
    }],
  ];

  /** Term replacement for French (order matters). */
  var PHRASE_RULES_FR = [
    [/Success Live card storage/g, 'Zone de Lives réussies'],
    [/Live storage/g, 'Zone Live'],
    [/Success Live/g, 'Live réussi'],
    [/Waiting Room/g, 'Salle d\'attente'],
    [/Energy deck/g, 'Deck d\'Énergie'],
    [/Main Deck/g, 'Deck principal'],
    [/from your hand/g, 'de votre main'],
    [/your hand/g, 'votre main'],
    [/your deck/g, 'votre deck'],
    [/your Stage/g, 'votre Scène'],
    [/Member card/g, 'carte Membre'],
    [/Live card/g, 'carte Live'],
    [/Energy/g, 'Énergie'],
    [/Member/g, 'Membre'],
    [/ overplayed onto (.+)\.$/, ' a été superposé sur $1.'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' a joué ' + card + ' dans la zone ' + (SLOT_FR[slot] || slot) + '.';
    }],
  ];

  /** Core structural phrases for Brazilian Portuguese. */
  var STRUCTURAL_PHRASE_RULES_PT = [
    [/ — End Main Phase\.$/, ' — Fim da Fase Principal.'],
    [/ completed mulligan\.$/, ' concluiu o mulligan.'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' fez mulligan: comprou novamente $1 carta(s).'],
    [/ mulliganed: kept hand\.$/, ' fez mulligan: manteve a mão.'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, 'Mulligan — $1 comprou novamente $2, $3 comprou novamente $4.'],
    [/ resigned\. (.+) wins!$/, ' desistiu. $1 venceu!'],
    [/ WINS with 3 successful Lives!$/, ' VENCEU com 3 Lives Bem-Sucedidas!'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' usou Passe de Bastão! Custo reduzido para $1.'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' usou um segundo Passe de Bastão! Custo reduzido para $1.'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' colocou $1 carta(s) viradas para baixo na zona ($2/3).'],
    [/ placed card\(s\) in Live storage\.$/, ' colocou carta(s) na zona de Live.'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — seleção de Live confirmada ($1 carta(s) na zona).'],
    [/ — locked in LIVE selection\.$/, ' — seleção de Live confirmada.'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — Fase de Compra: não pôde comprar (deck e Sala de Espera vazios).'],
    [/ — Draw Phase\.$/, ' — Fase de Compra.'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — Fase Ativa: Energia e Membros renovados.'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — Fase de Energia: zona cheia ($1/$2), nenhuma Energia adicionada.'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — Fase de Energia: não restam cartas no deck de Energia.'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — Fase de Energia: colocou $1 de Energia na zona ($2/$3).'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, 'Regra de palco: a promoção de abertura acabou. Os Membros voltam a custar o normal.'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — Fase Principal: tempo esgotado (fim automático).'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — Fase de LIVE: tempo esgotado (confirmação automática).'],
    [/^(.+?)(?:'s|') Live Phase\.$/, 'Fase de Live de $1.'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] comprou $2 (Ativo → Repouso).'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] habilidade opcional ignorada.'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] ativada.'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] Início de Live ignorado.'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] Live Bem-Sucedida ignorada.'],
    [/Live SUCCESS/, 'Live BEM-SUCEDIDA'],
    [/Live FAIL/, 'Live FALHOU'],
    [/Live failed/, 'Live falhou'],
    [/Live succeeded/, 'Live bem-sucedida'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Turno de $1 — Fase Principal (Ativa · Energia · Compra concluídas).'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Turno de $1 — Fase Principal (Ativa · Energia · Compra concluídas).'],
    [/^(.+) turn — Main Phase…$/, 'Turno de $1 — Fase Principal…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 Cara ou coroa: $1 venceu e escolheu ir primeiro!'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 Cara ou coroa: $1 venceu e escolheu $2 para ir primeiro!'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 VENCEU com 3 Lives Bem-Sucedidas!'],
    [/ disconnected\. (.+) wins!$/, ' desconectou. $1 venceu!'],
    [/ had no card in hand to discard\.$/, ' não tinha carta na mão para descartar.'],
    [/ had no cards in hand to discard\.$/, ' não tinha cartas na mão para descartar.'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' comprou $1 mas não tinha cartas na mão para descartar.'],
    [/ is performing Live with (.+)\.$/, ' está realizando Live com $1.'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, 'Ambos os jogadores colocaram $1 carta(s) na Sala de Espera.'],
    [/Both players drew \(([^)]+)\)\.$/, 'Ambos os jogadores compraram ($1).'],
  ];

  /** Core structural phrases for French. */
  var STRUCTURAL_PHRASE_RULES_FR = [
    [/ — End Main Phase\.$/, ' — Fin de la Phase principale.'],
    [/ completed mulligan\.$/, ' a terminé le mulligan.'],
    [/ mulliganed: redrew (\d+) card\(s\)\.$/, ' a fait un mulligan : a pioché à nouveau $1 carte(s).'],
    [/ mulliganed: kept hand\.$/, ' a fait un mulligan : a gardé sa main.'],
    [/^Mulligan — (.+) redrew (\d+), (.+) redrew (\d+)\.$/, 'Mulligan — $1 a pioché à nouveau $2, $3 a pioché à nouveau $4.'],
    [/ resigned\. (.+) wins!$/, ' a abandonné. $1 gagne !'],
    [/ WINS with 3 successful Lives!$/, ' GAGNE avec 3 Lives réussies !'],
    [/ used Baton Touch! Cost reduced to (\d+)\.$/, ' a utilisé Baton Touch ! Coût réduit à $1.'],
    [/ used second Baton Touch! Cost reduced to (\d+)\.$/, ' a utilisé un second Baton Touch ! Coût réduit à $1.'],
    [/ placed (\d+) card\(s\) face-down in storage \((\d+)\/3\)\.$/, ' a placé $1 carte(s) face cachée dans la zone ($2/3).'],
    [/ placed card\(s\) in Live storage\.$/, ' a placé des carte(s) dans la zone Live.'],
    [/ — locked in LIVE selection \((\d+) card\(s\) in storage\)\.$/, ' — sélection Live confirmée ($1 carte(s) dans la zone).'],
    [/ — locked in LIVE selection\.$/, ' — sélection Live confirmée.'],
    [/ — Draw Phase: could not draw \(deck and Waiting Room empty\)\.$/, ' — Phase de pioche : impossible de piocher (deck et Salle d\'attente vides).'],
    [/ — Draw Phase\.$/, ' — Phase de pioche.'],
    [/ — Active Phase: Energy and Members refreshed\.$/, ' — Phase active : Énergie et Membres restaurés.'],
    [/ — Energy Phase: storage full \((\d+)\/(\d+)\), no Energy added\.$/, ' — Phase d\'Énergie : zone pleine ($1/$2), aucune Énergie ajoutée.'],
    [/ — Energy Phase: no cards left in Energy deck\.$/, ' — Phase d\'Énergie : plus de cartes dans le deck d\'Énergie.'],
    [/ — Energy Phase: placed (\d+) Energy in storage \((\d+)\/(\d+)\)\.$/, ' — Phase d\'Énergie : a placé $1 Énergie(s) dans la zone ($2/$3).'],
    [/^Stage Rule: the opening sale is over\. Members cost their usual amount again\.$/, 'Règle de scène : la promo d\'ouverture est terminée. Les Membres retrouvent leur coût habituel.'],
    [/ — Main Phase time expired \(auto end\)\.$/, ' — Phase principale : temps écoulé (fin automatique).'],
    [/ — LIVE Phase time expired \(auto lock-in\)\.$/, ' — Phase LIVE : temps écoulé (confirmation automatique).'],
    [/^(.+?)(?:'s|') Live Phase\.$/, 'Phase Live de $1.'],
    [/ — \[([^\]]+)\] drew (\d+) \(Active → Wait\)\.$/, ' — [$1] a pioché $2 (Actif → Wait).'],
    [/ — \[([^\]]+)\] optional skill skipped\.$/, ' — [$1] compétence optionnelle ignorée.'],
    [/ — \[([^\]]+)\] activated\.$/, ' — [$1] activée.'],
    [/ — \[([^\]]+)\] Live Start skipped\.$/, ' — [$1] Début de Live ignoré.'],
    [/ — \[([^\]]+)\] Live Success skipped\.$/, ' — [$1] Live réussi ignoré.'],
    [/Live SUCCESS/, 'Live RÉUSSI'],
    [/Live FAIL/, 'Live ÉCHOUÉ'],
    [/Live failed/, 'Live échoué'],
    [/Live succeeded/, 'Live réussi'],
    [/^(.+)'s turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Tour de $1 — Phase principale (Active · Énergie · Pioche terminées).'],
    [/^(.+) turn — Main Phase \(Active · Energy · Draw complete\)\.$/, 'Tour de $1 — Phase principale (Active · Énergie · Pioche terminées).'],
    [/^(.+) turn — Main Phase…$/, 'Tour de $1 — Phase principale…'],
    [/^🪙 Coin flip: (.+) won and chose to go first!$/, '🪙 Pile ou face : $1 a gagné et a choisi de commencer !'],
    [/^🪙 Coin flip: (.+) won and chose (.+) to go first!$/, '🪙 Pile ou face : $1 a gagné et a choisi $2 pour commencer !'],
    [/^🎉 (.+) WINS with 3 successful Lives!$/, '🎉 $1 GAGNE avec 3 Lives réussies !'],
    [/ disconnected\. (.+) wins!$/, ' s\'est déconnecté. $1 gagne !'],
    [/ had no card in hand to discard\.$/, ' n\'avait aucune carte en main à défausser.'],
    [/ had no cards in hand to discard\.$/, ' n\'avait aucune carte en main à défausser.'],
    [/ drew (\d+) but had no cards in hand to discard\.$/, ' a pioché $1 mais n\'avait aucune carte en main à défausser.'],
    [/ is performing Live with (.+)\.$/, ' réalise une Live avec $1.'],
    [/Both players put (\d+) cards? into the Waiting Room\.$/, 'Les deux joueurs ont envoyé $1 carte(s) en Salle d\'attente.'],
    [/Both players drew \(([^)]+)\)\.$/, 'Les deux joueurs ont pioché ($1).'],
  ];

  /** Term replacement for Korean (order matters; Baton Touch stays English). */
  var PHRASE_RULES_KO = [
    [/Success Live card storage/g, '성공 Live 카드 보관함'],
    [/Live storage/g, 'Live 보관함'],
    [/Success Live/g, '성공 Live'],
    [/Waiting Room/g, '대기실'],
    [/Energy deck/g, '에너지 덱'],
    [/Main Deck/g, '메인 덱'],
    [/Stage Member/g, '스테이지 멤버'],
    [/from your hand/g, '손패에서'],
    [/your hand/g, '손패'],
    [/your deck/g, '덱'],
    [/your Stage/g, '스테이지'],
    [/Member card/g, '멤버 카드'],
    [/Live card/g, 'Live 카드'],
    [/Energy/g, '에너지'],
    [/Member/g, '멤버'],
    [/ overplayed onto (.+)\.$/, ' $1 위에 겹쳐 플레이함.'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' ' + card + '를 ' + (SLOT_KO[slot] || slot) + ' 구역에 플레이함.';
    }],
  ];

  /** Shared yes/no skill-prompt templates (server pending_prompt.prompt). */
  var PROMPT_QUESTION_RULES_JA = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      '手札1枚を控え室に置く：デッキの上から$1枚を見て、1枚を手札に加え、残りを控え室に置く。'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      '手札1枚を控え室に置く：控え室から$1を1枚手札に加える。'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/,
      '手札1枚を控え室に置く：エネルギーを$1枚追加する。'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member' ? 'メンバーカード' : kind === 'Live' ? 'ライブカード' : 'カード';
        return '控え室から' + (upTo ? count + '枚までの' : count + '枚の') + type + 'を選び、手札に加える。';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      '控え室から手札に加えるカードを1枚選んでください。'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      '控え室から$2カードを$1枚選び、手札に加える。'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member ' ? 'メンバーカード' : kind === 'Live ' ? 'ライブカード' : 'カード';
        return '控え室から' + (upTo ? count + '枚までの' : count + '枚の') + type + 'を選び、手札に加える。';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      '控え室からカードを1枚選んで手札に加え、残りを控え室に置く。'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'エールで公開したカードを1枚選び、手札に加える。'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, '自分のステージのメンバーを$1体まで選ぶ。'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, '手札から$1枚選び、控え室に置く。'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, '手札を$1枚捨てる。'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, 'デッキの上から$1枚を見る。'],
    [/^Choose (?:an effect|one effect|one):?$/, '効果を1つ選ぶ。'],
    [/^Choose a heart color\.?$/, 'ハートの色を選ぶ。'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, '自分または相手を選ぶ。'],
    [/^Choose a Live card for Success Live\.?$/, '成功ライブにするライブカードを選ぶ。'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, 'カードを1枚選んで手札に加え、残りを控え室に置く。'],
    [/^Ask your opponent: "(.+)"$/, '相手に質問：「$1」'],
  ];

  /**
   * Engine / client fallback "Choose …" prompts (group names like Aqours stay Latin).
   * Applied before per-locale PROMPT_QUESTION_RULES to avoid PHRASE_RULES word-swap leaks
   * (e.g. English "Choose" + Spanish "Miembro").
   */
  var PROMPT_CHOOSE_PATTERNS = [
    [/^Choose 1 (.+?) Member for \+Blade until Live ends\.?$/, {
      ja: 'ライブ終了まで$1メンバー1体を選び、刃+1。',
      es: 'Elige 1 Miembro $1 para +Blade hasta que termine el Live.',
      pt: 'Escolha 1 Membro $1 para +Blade até o fim desta Live.',
      fr: 'Choisissez 1 Membre $1 para +Blade jusqu\'à la fin de cette Live.',
      ko: 'Live가 끝날 때까지 $1 멤버 1명을 선택해 +Blade.',
      zh: '选择1名$1成员，直到Live结束前+刃。',
      th: 'เลือกสมาชิก $1 1 คนเพื่อ +Blade จน Live จบ',
    }],
    [/^Choose 1 (.+?) Member for \+(\d+) Blade\.?$/, {
      ja: '$1メンバー1体を選び、刃+$2。',
      es: 'Elige 1 Miembro $1 para +$2 Blade.',
      pt: 'Escolha 1 Membro $1 para +$2 Blade.',
      fr: 'Choisissez 1 Membre $1 para +$2 Blade.',
      ko: '$1 멤버 1명을 선택해 +$2 Blade.',
      zh: '选择1名$1成员，+刃$2。',
      th: 'เลือกสมาชิก $1 1 คนเพื่อ +Blade $2',
    }],
    [/^Choose 1 other (.+?) Member for \+Blade\.?$/, {
      ja: '他の$1メンバー1体を選び、刃+1。',
      es: 'Elige 1 otro Miembro $1 para +Blade.',
      pt: 'Escolha 1 outro Membro $1 para +Blade.',
      fr: 'Choisissez 1 autre Membre $1 para +Blade.',
      ko: '다른 $1 멤버 1명을 선택해 +Blade.',
      zh: '选择1名其他$1成员，+刃。',
      th: 'เลือกสมาชิก $1 อีก 1 คนเพื่อ +Blade',
    }],
    [/^Choose 1 other (.+?) Member for bonus hearts\.?$/, {
      ja: '他の$1メンバー1体を選び、ボーナスハート。',
      es: 'Elige 1 otro Miembro $1 para corazones extra.',
      pt: 'Escolha 1 outro Membro $1 para corações extras.',
      fr: 'Choisissez 1 autre Membre $1 para cœurs bonus.',
      ko: '다른 $1 멤버 1명을 선택해 보너스 하트.',
      zh: '选择1名其他$1成员，获得额外心形。',
      th: 'เลือกสมาชิก $1 อีก 1 คนเพื่อหัวใจโบนัส',
    }],
    [/^Choose 1 other (.+?) Member to put into WR\.?$/, {
      ja: '他の$1メンバー1体を選び、控え室へ。',
      es: 'Elige 1 otro Miembro $1 para enviarlo a la Sala de espera.',
      pt: 'Escolha 1 outro Membro $1 para colocar na Sala de Espera.',
      fr: 'Choisissez 1 autre Membre $1 à placer dans la Salle d\'attente.',
      ko: '다른 $1 멤버 1명을 선택해 대기실로 보냅니다.',
      zh: '选择1名其他$1成员放入等候室。',
      th: 'เลือกสมาชิก $1 อีก 1 คนเพื่อส่งไปห้องรอ',
    }],
    [/^Choose 1 other Liella! Member for \+Blade\.?$/, {
      ja: '他のLiella!メンバー1体を選び、刃+1。',
      es: 'Elige 1 otro Miembro Liella! para +Blade.',
      pt: 'Escolha 1 outro Membro Liella! para +Blade.',
      fr: 'Choisissez 1 autre Membre Liella! para +Blade.',
      ko: '다른 Liella! 멤버 1명을 선택해 +Blade.',
      zh: '选择1名其他Liella!成员，+刃。',
      th: 'เลือกสมาชิก Liella! อีก 1 คนเพื่อ +Blade',
    }],
    [/^Choose 1 other Liella! Member for bonus hearts\.?$/, {
      ja: '他のLiella!メンバー1体を選び、ボーナスハート。',
      es: 'Elige 1 otro Miembro Liella! para corazones extra.',
      pt: 'Escolha 1 outro Membro Liella! para corações extras.',
      fr: 'Choisissez 1 autre Membre Liella! para cœurs bonus.',
      ko: '다른 Liella! 멤버 1명을 선택해 보너스 하트.',
      zh: '选择1名其他Liella!成员，获得额外心形。',
      th: 'เลือกสมาชิก Liella! อีก 1 คนเพื่อหัวใจโบนัส',
    }],
    [/^Choose 1 (.+?) Member to position-change\.?$/i, {
      ja: '$1メンバー1体を選び、ポジションチェンジ。',
      es: 'Elige 1 Miembro $1 para cambiar de posición.',
      pt: 'Escolha 1 Membro $1 para mudar de posição.',
      fr: 'Choisissez 1 Membre $1 para mudar de position.',
      ko: '$1 멤버 1명을 선택해 포지션 체인지.',
      zh: '选择1名$1成员进行位置变更。',
      th: 'เลือกสมาชิก $1 1 คนเพื่อเปลี่ยนตำแหน่ง',
    }],
    [/^Choose 1 Saint Snow Member to position-change\.?$/i, {
      ja: 'Saint Snowメンバー1体を選び、ポジションチェンジ。',
      es: 'Elige 1 Miembro Saint Snow para cambiar de posición.',
      pt: 'Escolha 1 Membro Saint Snow para mudar de posição.',
      fr: 'Choisissez 1 Membre Saint Snow para mudar de position.',
      ko: 'Saint Snow 멤버 1명을 선택해 포지션 체인지.',
      zh: '选择1名Saint Snow成员进行位置变更。',
      th: 'เลือกสมาชิก Saint Snow 1 คนเพื่อเปลี่ยนตำแหน่ง',
    }],
    [/^Choose 1 Member in Wait to activate \(\+Blade until Live ends\)\.?$/, {
      ja: 'ウェイトのメンバー1体を選び、起動（ライブ終了まで刃+1）。',
      es: 'Elige 1 Miembro en Espera para activar (+Blade hasta que termine el Live).',
      pt: 'Escolha 1 Membro em Repouso para ativar (+Blade até o fim desta Live).',
      fr: 'Choisissez 1 Membre en Wait pour activer (+Blade jusqu\'à la fin de cette Live).',
      ko: 'Wait 상태 멤버 1명을 선택해 발동(+Blade, Live 종료까지).',
      zh: '选择1名Wait成员发动（直到Live结束前+刃）。',
      th: 'เลือกสมาชิกใน Wait 1 คนเพื่อเปิดใช้ (+Blade จน Live จบ)',
    }],
    [/^Choose 1 Stage Member to gain \+(\d+) Blade until this Live ends\.?$/, {
      ja: 'ステージのメンバー1体を選び、このライブ終了まで刃+$1。',
      es: 'Elige 1 Miembro en el Escenario para ganar +$1 Blade hasta que termine este Live.',
      pt: 'Escolha 1 Membro no Palco para ganhar +$1 Blade até o fim desta Live.',
      fr: 'Choisissez 1 Membre sur le Scène pour gagner +$1 Blade jusqu\'à la fin de cette Live.',
      ko: '스테이지 멤버 1명을 선택해 이번 Live 종료까지 +$1 Blade.',
      zh: '选择1名舞台成员，直到本次Live结束前+刃$1。',
      th: 'เลือกสมาชิกบนเวที 1 คนเพื่อ +Blade $1 จน Live นี้จบ',
    }],
    [/^Choose 1 active Member on your Stage to put into Wait\.?$/, {
      ja: 'ステージのアクティブなメンバー1体を選び、ウェイトに。',
      es: 'Elige 1 Miembro activo en tu Escenario para ponerlo en Espera.',
      pt: 'Escolha 1 Membro ativo no seu Palco para colocar em Repouso.',
      fr: 'Choisissez 1 Membre actif sur le votre Scène à placer en Wait.',
      ko: '스테이지의 액티브 멤버 1명을 선택해 Wait로 보냅니다.',
      zh: '选择你舞台上1名活跃成员放入Wait。',
      th: 'เลือกสมาชิก Active บนเวที 1 คนเพื่อใส่ Wait',
    }],
    [/^Choose 1 Member on your Stage\.?$/, {
      ja: '自分のステージのメンバー1体を選ぶ。',
      es: 'Elige 1 Miembro en tu Escenario.',
      pt: 'Escolha 1 Membro no seu Palco.',
      fr: 'Choisissez 1 Membre sur le votre Scène.',
      ko: '자신의 스테이지에서 멤버 1명을 선택합니다.',
      zh: '选择你舞台上的1名成员。',
      th: 'เลือกสมาชิกบนเวที 1 คน',
    }],
    [/^Choose a Member on your Stage\.?$/, {
      ja: '自分のステージのメンバー1体を選ぶ。',
      es: 'Elige un Miembro en tu Escenario.',
      pt: 'Escolha um Membro no seu Palco.',
      fr: 'Choisissez un Membre sur le votre Scène.',
      ko: '자신의 스테이지에서 멤버를 선택합니다.',
      zh: '选择你舞台上的一名成员。',
      th: 'เลือกสมาชิกบนเวที',
    }],
    [/^Choose 1 Member to Position Change\.?$/i, {
      ja: 'メンバー1体を選び、ポジションチェンジ。',
      es: 'Elige 1 Miembro para cambiar de posición.',
      pt: 'Escolha 1 Membro para mudar de posição.',
      fr: 'Choisissez 1 Membre para mudar de position.',
      ko: '멤버 1명을 선택해 포지션 체인지.',
      zh: '选择1名成员进行位置变更。',
      th: 'เลือกสมาชิก 1 คนเพื่อเปลี่ยนตำแหน่ง',
    }],
    [/^Choose an area to Position Change into\.?$/i, {
      ja: 'ポジションチェンジ先のエリアを選ぶ。',
      es: 'Elige un área a la que cambiar de posición.',
      pt: 'Escolha uma área para mudar de posição.',
      fr: 'Choisissez une zone para mudar de position.',
      ko: '포지션 체인지할 구역을 선택합니다.',
      zh: '选择要进行位置变更的区域。',
      th: 'เลือกพื้นที่เพื่อเปลี่ยนตำแหน่ง',
    }],
    [/^Choose an area to position-change this Member to\.?$/i, {
      ja: 'このメンバーのポジションチェンジ先エリアを選ぶ。',
      es: 'Elige un área a la que mover este Miembro.',
      pt: 'Escolha uma área mover este Membro.',
      fr: 'Choisissez une zone déplacer ce Membre.',
      ko: '이 멤버를 포지션 체인지할 구역을 선택합니다.',
      zh: '选择要将此成员移动到的区域。',
      th: 'เลือกพื้นที่เพื่อย้ายสมาชิกคนนี้',
    }],
    [/^Choose an area for this Member\.?$/, {
      ja: 'このメンバーのエリアを選ぶ。',
      es: 'Elige un área para este Miembro.',
      pt: 'Escolha uma área para este Membro.',
      fr: 'Choisissez une zone para este Membre.',
      ko: '이 멤버의 구역을 선택합니다.',
      zh: '为此成员选择一个区域。',
      th: 'เลือกพื้นที่สำหรับสมาชิกคนนี้',
    }],
    [/^Choose 1 (.+?) Member from your Waiting Room\.?$/, {
      ja: '控え室から$1メンバー1体を選ぶ。',
      es: 'Elige 1 Miembro $1 de tu Sala de espera.',
      pt: 'Escolha 1 Membro $1 da sua Sala de Espera.',
      fr: 'Choisissez 1 Membre $1 da votre Salle d\'attente.',
      ko: '대기실에서 $1 멤버 1명을 선택합니다.',
      zh: '从你的等候室选择1名$1成员。',
      th: 'เลือกสมาชิก $1 1 คนจากห้องรอ',
    }],
    [/^Choose 1 Member from your Waiting Room\.?$/, {
      ja: '控え室からメンバー1体を選ぶ。',
      es: 'Elige 1 Miembro de tu Sala de espera.',
      pt: 'Escolha 1 Membro da sua Sala de Espera.',
      fr: 'Choisissez 1 Membre da votre Salle d\'attente.',
      ko: '대기실에서 멤버 1명을 선택합니다.',
      zh: '从你的等候室选择1名成员。',
      th: 'เลือกสมาชิก 1 คนจากห้องรอ',
    }],
    [/^Choose 1 Live card in your Live\.?$/, {
      ja: '自分のライブ置き場のライブカード1枚を選ぶ。',
      es: 'Elige 1 carta Live en tu Live.',
      pt: 'Escolha 1 carta Live na sua Live.',
      fr: 'Choisissez 1 carta Live dans la votre Live.',
      ko: 'Live에 있는 Live 카드 1장을 선택합니다.',
      zh: '选择你Live中的1张Live卡。',
      th: 'เลือกการ์ด Live 1 ใบใน Live ของคุณ',
    }],
    [/^Choose 1 Live card from your hand\.?$/, {
      ja: '手札からライブカード1枚を選ぶ。',
      es: 'Elige 1 carta Live de tu mano.',
      pt: 'Escolha 1 carta Live da sua mão.',
      fr: 'Choisissez 1 carta Live da votre main.',
      ko: '손패에서 Live 카드 1장을 선택합니다.',
      zh: '从手牌选择1张Live卡。',
      th: 'เลือกการ์ด Live 1 ใบจากมือ',
    }],
    [/^Choose 1 Live card from your hand to reveal\.?$/, {
      ja: '手札からライブカード1枚を選び、公開する。',
      es: 'Elige 1 carta Live de tu mano para revelarla.',
      pt: 'Escolha 1 carta Live da sua mão para revelar.',
      fr: 'Choisissez 1 carta Live da votre main pour révéler.',
      ko: '손패에서 Live 카드 1장을 선택해 공개합니다.',
      zh: '从手牌选择1张Live卡并公开。',
      th: 'เลือกการ์ด Live 1 ใบจากมือเพื่อเปิดเผย',
    }],
    [/^Choose 1 Live from Waiting Room for Success\.?$/, {
      ja: '控え室から成功ライブ用のライブ1枚を選ぶ。',
      es: 'Elige 1 Live de la Sala de espera para el Live exitoso.',
      pt: 'Escolha 1 Live da Sala de Espera para ser colocada nas Lives Bem-Sucedidas.',
      fr: 'Choisissez 1 Live da Salle d\'attente para ser colocada nas Lives réussies.',
      ko: '대기실에서 성공 Live용 Live 1장을 선택합니다.',
      zh: '从等候室选择1张Live作为成功Live。',
      th: 'เลือก Live 1 ใบจากห้องรอสำหรับ Live สำเร็จ',
    }],
    [/^Choose 1 ability to activate\.?$/, {
      ja: '発動する能力を1つ選ぶ。',
      es: 'Elige 1 habilidad para activar.',
      pt: 'Escolha 1 habilidade para ativar.',
      fr: 'Choisissez 1 compétence pour activer.',
      ko: '발동할 능력 1개를 선택합니다.',
      zh: '选择1个要发动的能力。',
      th: 'เลือกความสามารถ 1 อย่างเพื่อเปิดใช้',
    }],
    [/^Position-change this Member\?$/i, {
      ja: 'このメンバーをポジションチェンジしますか？',
      es: '¿Cambiar de posición a este Miembro?',
      pt: 'Mudar de posição com este Membro?',
      fr: 'Mudar de position com este Membre?',
      ko: '이 멤버를 포지션 체인지하시겠습니까?',
      zh: '要对此成员进行位置变更吗？',
      th: 'เปลี่ยนตำแหน่งสมาชิกคนนี้ไหม?',
    }],
    [/^Optional Wait effect$/, {
      ja: '任意のウェイト効果',
      es: 'Efecto de Espera opcional',
      pt: 'Efeito de Repouso opcional',
      fr: 'Effet Wait optionnel',
      ko: '선택적 Wait 효과',
      zh: '可选Wait效果',
      th: 'เอฟเฟกต์ Wait ทางเลือก',
    }],
    [/^Choose a card\.?$/, {
      ja: 'カードを1枚選ぶ。',
      es: 'Elige una carta.',
      pt: 'Escolha uma carta.',
      fr: 'Choisissez une carta.',
      ko: '카드를 선택합니다.',
      zh: '选择一张卡。',
      th: 'เลือกการ์ด',
    }],
    [/^Discard from hand\.?$/, {
      ja: '手札から捨てる。',
      es: 'Descarta de la mano.',
      pt: 'Descarte de sua mão.',
      fr: 'Défaussez de votre main.',
      ko: '손패에서 버립니다.',
      zh: '从手牌弃置。',
      th: 'ทิ้งจากมือ',
    }],
    [/^Choose 1 card from your Waiting Room to put on top of your deck\.?$/, {
      ja: '控え室からカード1枚を選び、デッキの上に置く。',
      es: 'Elige 1 carta de tu Sala de espera para ponerla en la parte superior de tu mazo.',
      pt: 'Escolha 1 carta da sua Sala de Espera para colocar no topo do seu deck.',
      fr: 'Choisissez 1 carta da votre Salle d\'attente à placer sur le dessus do votre deck.',
      ko: '대기실에서 카드 1장을 선택해 덱 위에 둡니다.',
      zh: '从等候室选择1张卡放到牌组顶。',
      th: 'เลือกการ์ด 1 ใบจากห้องรอเพื่อวางบนสุดของเด็ค',
    }],
    [/^Choose a card to send to the Waiting Room\.?$/, {
      ja: '控え室に送るカードを選ぶ。',
      es: 'Elige una carta para enviarla a la Sala de espera.',
      pt: 'Escolha uma carta para colocar na Sala de Espera.',
      fr: 'Choisissez une carta à placer dans la Salle d\'attente.',
      ko: '대기실로 보낼 카드를 선택합니다.',
      zh: '选择一张卡放入等候室。',
      th: 'เลือกการ์ดเพื่อส่งไปห้องรอ',
    }],
    [/^Choose 1 card to send to the Waiting Room\.?$/, {
      ja: '控え室に送るカード1枚を選ぶ。',
      es: 'Elige 1 carta para enviarla a la Sala de espera.',
      pt: 'Escolha 1 carta para colocar na Sala de Espera.',
      fr: 'Choisissez 1 carta à placer dans la Salle d\'attente.',
      ko: '대기실로 보낼 카드 1장을 선택합니다.',
      zh: '选择1张卡放入等候室。',
      th: 'เลือกการ์ด 1 ใบเพื่อส่งไปห้องรอ',
    }],
    [/^Choose card\(s\) to send to the Waiting Room\.?$/, {
      ja: '控え室に送るカードを選ぶ。',
      es: 'Elige carta(s) para enviarlas a la Sala de espera.',
      pt: 'Escolha carta(s) para colocar na Sala de Espera.',
      fr: 'Choisissez carta(s) à placer dans la Salle d\'attente.',
      ko: '대기실로 보낼 카드를 선택합니다.',
      zh: '选择要放入等候室的卡。',
      th: 'เลือกการ์ดเพื่อส่งไปห้องรอ',
    }],
    [/^Choose a matching Member from your hand to stack under this Member\.?$/, {
      ja: '手札から一致するメンバー1体を選び、このメンバーの下に重ねる。',
      es: 'Elige un Miembro coincidente de tu mano para apilarlo bajo este Miembro.',
      pt: 'Escolha um Membro correspondente da sua mão para colocar debaixo deste Membro.',
      fr: 'Choisissez un Membre correspondente da votre main à placer sous ce Membre.',
      ko: '손패에서 일치하는 멤버를 선택해 이 멤버 아래에 쌓습니다.',
      zh: '从手牌选择1名匹配成员叠在此成员下方。',
      th: 'เลือกสมาชิกที่ตรงกันจากมือเพื่อวางใต้สมาชิกคนนี้',
    }],
    [/^Choose a Member from your Waiting Room to stack under this Member\.?$/, {
      ja: '控え室からメンバー1体を選び、このメンバーの下に重ねる。',
      es: 'Elige un Miembro de tu Sala de espera para apilarlo bajo este Miembro.',
      pt: 'Escolha um Membro da sua Sala de Espera para colocar debaixo deste Membro.',
      fr: 'Choisissez un Membre da votre Salle d\'attente à placer sous ce Membre.',
      ko: '대기실에서 멤버를 선택해 이 멤버 아래에 쌓습니다.',
      zh: '从等候室选择1名成员叠在此成员下方。',
      th: 'เลือกสมาชิกจากห้องรอเพื่อวางใต้สมาชิกคนนี้',
    }],
    [/^Choose 1 card without looking\.?$/, {
      ja: '見ずにカード1枚を選ぶ。',
      es: 'Elige 1 carta sin mirar.',
      pt: 'Escolha 1 carta sem olhar.',
      fr: 'Choisissez 1 carta sans regarder.',
      ko: '보지 않고 카드 1장을 선택합니다.',
      zh: '不查看地选择1张卡。',
      th: 'เลือกการ์ด 1 ใบโดยไม่ดู',
    }],
    [/^Choose a Member with stacked Energy to return\.?$/, {
      ja: 'エネルギーが重なったメンバー1体を選び、返す。',
      es: 'Elige un Miembro con Energía apilada para devolverla.',
      pt: 'Escolha um Membro com Energia embaixo dele para retornar.',
      fr: 'Choisissez un Membre com Énergie embaixo dele para retornar.',
      ko: '겹쳐진 에너지가 있는 멤버를 선택해 반환합니다.',
      zh: '选择1名有叠放能量的成员并返还。',
      th: 'เลือกสมาชิกที่มีพลังงานซ้อนเพื่อคืน',
    }],
    [/^Add to hand or play to an empty Stage area\?$/, {
      ja: '手札に加えるか、空のステージエリアにプレイしますか？',
      es: '¿Añadir a la mano o jugar en un área vacía del Escenario?',
      pt: 'Adicionar à mão ou jogar em uma área vazia do Palco?',
      fr: 'Ajouter à la main ou jouer dans une zone vide de la Scène ?',
      ko: '손패에 추가하거나 빈 스테이지 구역에 플레이하시겠습니까?',
      zh: '加入手牌或打到一个空的舞台区域？',
      th: 'เพิ่มเข้ามือหรือเล่นลงพื้นที่เวทีว่าง?',
    }],
    [/^What do you like\?$/, {
      ja: '好きなものは？',
      es: '¿Qué te gusta?',
      pt: 'Do que você mais gosta?',
      fr: 'Qu\'est-ce que vous aimez le plus ?',
      ko: '무엇을 좋아하나요?',
      zh: '你喜欢什么？',
      th: 'คุณชอบอะไร?',
    }],
    [/^Choose 1 Kasumi Nakasu card revealed\.?$/, {
      ja: '公開された「中須かすみ」のカード1枚を選ぶ。',
      es: 'Elige 1 carta de Kasumi Nakasu revelada.',
      pt: 'Escolha 1 carta Kasumi Nakasu revelada.',
      fr: 'Choisissez 1 carta Kasumi Nakasu revelada.',
      ko: '공개된 「나카스 카스미」 카드 1장을 선택합니다.',
      zh: '选择1张已公开的「中须霞」卡。',
      th: 'เลือกการ์ด "คาสึมิ นากาสุ" ที่เปิดเผย 1 ใบ',
    }],
    [/^Choose 1 Kasumi Nakasu on your Stage to gain hearts\.?$/, {
      ja: 'ステージの「中須かすみ」1人を選び、ハートを得る。',
      es: 'Elige 1 Kasumi Nakasu en tu Escenario para obtener corazones.',
      pt: 'Escolha 1 Kasumi Nakasu no seu Palco para ganhar corações.',
      fr: 'Choisissez 1 Kasumi Nakasu sur le votre Scène pour gagner cœurs.',
      ko: '스테이지의 「나카스 카스미」 1명을 골라 하트를 얻습니다.',
      zh: '选择你舞台上的1名「中须霞」获得心形。',
      th: 'เลือก "คาสึมิ นากาสุ" 1 คนบนเวทีเพื่อรับหัวใจ',
    }],
    [/^Choose another Live \(or confirm done\)\.?$/, {
      ja: '別のライブを選ぶ（または完了を確認）。',
      es: 'Elige otro Live (o confirma que terminaste).',
      pt: 'Escolha outra Live (ou confirme que terminou).',
      fr: 'Choisissez une autre Live (ou confirmez que vous avez terminé).',
      ko: '다른 Live를 선택하거나 완료를 확인합니다.',
      zh: '选择另一张Live（或确认完成）。',
      th: 'เลือก Live อื่น (หรือยืนยันว่าเสร็จแล้ว)',
    }],
    [/^Choose 1 heart color for Members that moved this turn\.?$/, {
      ja: 'このターンに移動したメンバーのハート色を1つ選ぶ。',
      es: 'Elige 1 color de corazón para los Miembros que se movieron este turno.',
      pt: 'Escolha 1 cor de coração para os Membros que se moveram este turno.',
      fr: 'Choisissez 1 cor de cœur para os Membres qui se sont déplacés ce tour.',
      ko: '이번 턴에 이동한 멤버의 하트 색 1개를 선택합니다.',
      zh: '为本回合移动的成员选择1种心形颜色。',
      th: 'เลือกสีหัวใจ 1 สีสำหรับสมาชิกที่ย้ายในเทิร์นนี้',
    }],
    [/^Choose a heart color for non-Aqours Members that entered this turn\.?$/, {
      ja: 'このターンに登場したAqours以外のメンバーのハート色を選ぶ。',
      es: 'Elige un color de corazón para los Miembros que no son Aqours que entraron este turno.',
      pt: 'Escolha uma cor de coração para os Membros Não-Aqours que entraram neste turno.',
      fr: 'Choisissez une cor de cœur para os Membres non-Aqours qui sont entrés ce tour.',
      ko: '이번 턴에 등장한 Aqours가 아닌 멤버의 하트 색을 선택합니다.',
      zh: '为本回合登场的非Aqours成员选择心形颜色。',
      th: 'เลือกสีหัวใจสำหรับสมาชิกที่ไม่ใช่ Aqours ที่เข้าในเทิร์นนี้',
    }],
    [/^Choose an area with an Aqours or Saint Snow Member to move to\.?$/, {
      ja: 'AqoursまたはSaint Snowメンバーがいるエリアへ移動先を選ぶ。',
      es: 'Elige un área con un Miembro Aqours o Saint Snow al que moverte.',
      pt: 'Escolha uma área com um Membro Aqours ou Saint Snow para mover esta carta.',
      fr: 'Choisissez une zone avec un Membre Aqours ou Saint Snow pour déplacer cette carte.',
      ko: 'Aqours 또는 Saint Snow 멤버가 있는 구역으로 이동할 곳을 선택합니다.',
      zh: '选择要移动到有Aqours或Saint Snow成员的区域。',
      th: 'เลือกพื้นที่ที่มีสมาชิก Aqours หรือ Saint Snow เพื่อย้ายไป',
    }],
    [/^Choose 1 card to add to hand \(rest to Waiting Room\)\.?$/, {
      ja: '手札に加えるカード1枚を選ぶ（残りは控え室へ）。',
      es: 'Elige 1 carta para añadir a la mano (el resto a la Sala de espera).',
      pt: 'Escolha 1 carta para adicionar à mão (restante ficará na Sala de Espera).',
      fr: 'Choisissez 1 carta à ajouter à main (restante ficará dans la Salle d\'attente).',
      ko: '손패에 추가할 카드 1장을 선택합니다(나머지는 대기실).',
      zh: '选择1张卡加入手牌（其余放入等候室）。',
      th: 'เลือกการ์ด 1 ใบเพื่อเพิ่มเข้ามือ (ที่เหลือไปห้องรอ)',
    }],
    [/^Choose any number of subunit Members to discard, then draw that many \+1\.?$/, {
      ja: '任意枚数のサブユニットメンバーを捨て、その枚数+1枚ドローする。',
      es: 'Elige cualquier cantidad de Miembros del subgrupo para descartar y roba esa cantidad +1.',
      pt: 'Escolha qualquer quantidade de Membros da Subunit para descartar, e então comprar esta mesma quantidade +1.',
      fr: 'Choisissez n\'importe quel nombre de Membres de la Subunit à défausser, puis piochez ce même nombre +1.',
      ko: '임의의 서브유닛 멤버를 버리고 그 수+1장 드로우합니다.',
      zh: '选择任意数量的子团体成员弃置，然后抽该数量+1张。',
      th: 'เลือกสมาชิกย่อยจำนวนเท่าใดก็ได้เพื่อทิ้ง แล้วจั่วเพิ่มอีก 1 ใบ',
    }],
    [/^Choose a number \(0 or higher\), then reveal your deck top\.?$/, {
      ja: '0以上の数字を選び、デッキの上を公開する。',
      es: 'Elige un número (0 o más) y revela la parte superior de tu mazo.',
      pt: 'Escolha um número (0 ou mais) e revele o topo do seu deck.',
      fr: 'Choisissez un número (0 ou mais) e revele o dessus do votre deck.',
      ko: '0 이상의 숫자를 선택한 뒤 덱 위를 공개합니다.',
      zh: '选择一个数字（0或更高），然后公开牌组顶。',
      th: 'เลือกตัวเลข (0 ขึ้นไป) แล้วเปิดเผยการ์ดบนสุดของเด็ค',
    }],
    [/^Select Member cards to reveal from hand\.?$/, {
      ja: '手札から公開するメンバーカードを選ぶ。',
      es: 'Selecciona cartas de Miembro de tu mano para revelarlas.',
      pt: 'Escolha cartas Membro da sua mão para revelar.',
      fr: 'Choisissez cartas Membre da votre main pour révéler.',
      ko: '손패에서 공개할 멤버 카드를 선택합니다.',
      zh: '从手牌选择要公开的成员卡。',
      th: 'เลือกการ์ดสมาชิกจากมือเพื่อเปิดเผย',
    }],
    [/^Choose a matching Member to add to your hand, or skip\.?$/, {
      ja: '一致するメンバーを手札に加えるか、スキップする。',
      es: 'Elige un Miembro coincidente para añadir a tu mano, u omite.',
      pt: 'Escolha um Membro correspondente para adicionar à sua mão, ou pular.',
      fr: 'Choisissez un Membre correspondente à ajouter à votre main, ou pular.',
      ko: '일치하는 멤버를 손패에 추가하거나 건너뜁니다.',
      zh: '选择1名匹配成员加入手牌，或跳过。',
      th: 'เลือกสมาชิกที่ตรงกันเพื่อเพิ่มเข้ามือ หรือข้าม',
    }],
    [/^Choose 1 (.+?) Member on Stage to grant bonus hearts\.?$/, {
      ja: 'ステージの$1メンバー1体を選び、ボーナスハートを付与。',
      es: 'Elige 1 Miembro $1 en el Escenario para conceder corazones extra.',
      pt: 'Escolha 1 Membro $1 no Palco para conceder corações extras.',
      fr: 'Choisissez 1 Membre $1 sur le Scène pour accorder des cœurs bonus.',
      ko: '스테이지의 $1 멤버 1명을 선택해 보너스 하트를 부여합니다.',
      zh: '选择舞台上1名$1成员给予额外心形。',
      th: 'เลือกสมาชิก $1 บนเวที 1 คนเพื่อให้หัวใจโบนัส',
    }],
    [/^Choose 1 Member card from your Waiting Room to add to your hand\.?$/, {
      ja: '控え室からメンバーカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta de Miembro de tu Sala de espera para añadirla a tu mano.',
      pt: 'Escolha 1 carta de Membro da seu Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carte Membre da votre Salle d\'attente à ajouter à votre main.',
      ko: '대기실에서 멤버 카드 1장을 선택해 손패에 추가합니다.',
      zh: '从等候室选择1张成员卡加入手牌。',
      th: 'เลือกการ์ดสมาชิก 1 ใบจากห้องรอเพื่อเพิ่มเข้ามือ',
    }],
    [/^Choose 1 matching Live card from your Waiting Room to add to your hand\.?$/, {
      ja: '控え室から一致するライブカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta Live coincidente de tu Sala de espera para añadirla a tu mano.',
      pt: 'Escolha 1 carta Live correspondente da sua Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carte Live correspondante da votre Salle d\'attente à ajouter à votre main.',
      ko: '대기실에서 일치하는 Live 카드 1장을 선택해 손패에 추가합니다.',
      zh: '从等候室选择1张匹配的Live卡加入手牌。',
      th: 'เลือกการ์ด Live ที่ตรงกัน 1 ใบจากห้องรอเพื่อเพิ่มเข้ามือ',
    }],
    [/^Choose 1 (.+?) Live card from your Waiting Room to add to your hand\.?$/, {
      ja: '控え室から$1ライブカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta Live $1 de tu Sala de espera para añadirla a tu mano.',
      pt: 'Escolha 1 carta Live $1 da sua Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carta Live $1 da votre Salle d\'attente à ajouter à votre main.',
      ko: '대기실에서 $1 Live 카드 1장을 선택해 손패에 추가합니다.',
      zh: '从等候室选择1张$1 Live卡加入手牌。',
      th: 'เลือกการ์ด Live $1 1 ใบจากห้องรอเพื่อเพิ่มเข้ามือ',
    }],
    [/^Choose 1 Live card from your Waiting Room\.?$/, {
      ja: '控え室からライブカード1枚を選ぶ。',
      es: 'Elige 1 carta Live de tu Sala de espera.',
      pt: 'Escolha 1 carta Live da sua Sala de Espera.',
      fr: 'Choisissez 1 carta Live da votre Salle d\'attente.',
      ko: '대기실에서 Live 카드 1장을 선택합니다.',
      zh: '从等候室选择1张Live卡。',
      th: 'เลือกการ์ด Live 1 ใบจากห้องรอ',
    }],
    [/^Choose 1 card just put into your Waiting Room\.?$/, {
      ja: '控え室に置いたばかりのカード1枚を選ぶ。',
      es: 'Elige 1 carta que acabas de poner en tu Sala de espera.',
      pt: 'Escolha 1 carta que acabou de ser colocada na sua Sala de Espera.',
      fr: 'Choisissez 1 carta qui vient d\'être placée dans la votre Salle d\'attente.',
      ko: '방금 대기실에 둔 카드 1장을 선택합니다.',
      zh: '选择刚放入等候室的1张卡。',
      th: 'เลือกการ์ด 1 ใบที่เพิ่งวางลงห้องรอ',
    }],
    [/^Choose 1 μ's Member to put into the Waiting Room\.?$/, {
      ja: 'μ\'sメンバー1体を選び、控え室へ。',
      es: 'Elige 1 Miembro μ\'s para enviarlo a la Sala de espera.',
      pt: 'Escolha 1 Membro μ\'s para colocar na Sala de Espera.',
      fr: 'Choisissez 1 Membre μ\'s à placer dans la Salle d\'attente.',
      ko: 'μ\'s 멤버 1명을 선택해 대기실로 보냅니다.',
      zh: '选择1名μ\'s成员放入等候室。',
      th: 'เลือกสมาชิก μ\'s 1 คนเพื่อส่งไปห้องรอ',
    }],
    [/^Choose 1 (.+?) Member to put into Wait\.?$/, {
      ja: '$1メンバー1体を選び、ウェイトに。',
      es: 'Elige 1 Miembro $1 para ponerlo en Espera.',
      pt: 'Escolha 1 Membro $1 para colocar em Repouso.',
      fr: 'Choisissez 1 Membre $1 à placer en Wait.',
      ko: '$1 멤버 1명을 선택해 Wait로 보냅니다.',
      zh: '选择1名$1成员放入Wait。',
      th: 'เลือกสมาชิก $1 1 คนเพื่อใส่ Wait',
    }],
    [/^Choose an empty Stage area\.?$/, {
      ja: '空のステージエリアを選ぶ。',
      es: 'Elige un área vacía del Escenario.',
      pt: 'Escolha uma área vazia do Palco.',
      fr: 'Choisissez une zone vazia do Scène.',
      ko: '빈 스테이지 구역을 선택합니다.',
      zh: '选择一个空的舞台区域。',
      th: 'เลือกพื้นที่เวทีว่าง',
    }],
    [/^Choose 1 (.+?) Member \(cost ≤(\d+)\) from your Waiting Room\.?$/, {
      ja: '控え室からコスト$2以下の$1メンバー1体を選ぶ。',
      es: 'Elige 1 Miembro $1 (coste ≤$2) de tu Sala de espera.',
      pt: 'Escolha 1 Membro $1 (coste ≤$2) da sua Sala de Espera.',
      fr: 'Choisissez 1 Membre $1 (coût ≤$2) da votre Salle d\'attente.',
      ko: '대기실에서 코스트 $2 이하의 $1 멤버 1명을 선택합니다.',
      zh: '从等候室选择1名费用≤$2的$1成员。',
      th: 'เลือกสมาชิก $1 (Cost ≤$2) 1 คนจากห้องรอ',
    }],
    [/^Choose 1 Member with Red, Green, and Blue hearts to add to hand\.?$/, {
      ja: '赤・緑・青ハートを持つメンバー1体を選び、手札に加える。',
      es: 'Elige 1 Miembro con corazones Rojo, Verde y Azul para añadir a la mano.',
      pt: 'Escolha 1 Membro com corações Vermelho, Verde e Azul para adicionar à sua mão.',
      fr: 'Choisissez 1 Membre avec des cœurs Rouge, Vert et Bleu à ajouter à votre main.',
      ko: '빨강·초록·파랑 하트를 가진 멤버 1명을 선택해 손패에 추가합니다.',
      zh: '选择1名拥有红、绿、蓝心的成员加入手牌。',
      th: 'เลือกสมาชิกที่มีหัวใจแดง เขียว และน้ำเงิน 1 คนเพื่อเพิ่มเข้ามือ',
    }],
    [/^Choose 1 (.+?) Member that entered via Baton Touch this turn to gain 1 Red heart\.?$/, {
      ja: 'このターンにバトンタッチで登場した$1メンバー1体を選び、赤ハート1つ。',
      es: 'Elige 1 Miembro $1 que entró por Baton Touch este turno para ganar 1 corazón Rojo.',
      pt: 'Escolha 1 Membro $1 que entrou via Passe de Bastão neste turno para ganhar 1 Coração Vermelho.',
      fr: 'Choisissez 1 Membre $1 que entrou via Baton Touch neste tursur le pour gagner 1 Coração Vermelho.',
      ko: '이번 턴 Baton Touch로 등장한 $1 멤버 1명을 선택해 빨간 하트 1개.',
      zh: '选择本回合通过Baton Touch登场的1名$1成员，获得1颗红心。',
      th: 'เลือกสมาชิก $1 ที่เข้าผ่าน Baton Touch ในเทิร์นนี้ 1 คนเพื่อได้หัวใจแดง 1',
    }],
    [/^Choose a Member on your Stage to swap with Waiting Room\.?$/, {
      ja: '控え室と入れ替えるステージのメンバー1体を選ぶ。',
      es: 'Elige un Miembro en tu Escenario para intercambiarlo con la Sala de espera.',
      pt: 'Escolha um Membro no seu Palco para revezar da Sala de Espera.',
      fr: 'Choisissez un Membre sur le votre Scène à échanger depuis la Salle d\'attente.',
      ko: '대기실과 교환할 스테이지 멤버를 선택합니다.',
      zh: '选择舞台上1名成员与等候室交换。',
      th: 'เลือกสมาชิกบนเวทีเพื่อสลับกับห้องรอ',
    }],
    [/^Choose a Stage Member and how many stacked Energy to return to your Energy deck\.?$/, {
      ja: 'ステージのメンバー1体と、エネルギーデッキに戻す重ねエネルギー枚数を選ぶ。',
      es: 'Elige un Miembro del Escenario y cuánta Energía apilada devolver al mazo de Energía.',
      pt: 'Escolha um Membro do Palco e quantas Energias empilhadas para retornar ao seu Deck de Energia.',
      fr: 'Choisissez un Membre de la Scène et combien d\'Énergies empilées à renvoyer dans votre Deck d\'Énergie.',
      ko: '스테이지 멤버와 에너지 덱으로 돌릴 겹쳐진 에너지 수를 선택합니다.',
      zh: '选择1名舞台成员以及要返还到能量牌组的叠放能量数量。',
      th: 'เลือกสมาชิกบนเวทีและจำนวนพลังงานที่ซ้อนเพื่อคืนไปเด็คพลังงาน',
    }],
    [/^Choose one effect:$/, {
      ja: '効果を1つ選ぶ：',
      es: 'Elige un efecto:',
      pt: 'Escolha um efeito:',
      fr: 'Choisissez un efeito:',
      ko: '효과를 하나 선택:',
      zh: '选择一个效果：',
      th: 'เลือกเอฟเฟกต์หนึ่งอย่าง:',
    }],
    [/^Choose an effect:$/, {
      ja: '効果を1つ選ぶ：',
      es: 'Elige un efecto:',
      pt: 'Escolha um efeito:',
      fr: 'Choisissez un efeito:',
      ko: '효과를 하나 선택:',
      zh: '选择一个效果：',
      th: 'เลือกเอฟเฟกต์หนึ่งอย่าง:',
    }],
  ];


  /* BP08 (Magical Treat) prompt copy. Templates: {1}/{2} = raw capture, {G1} = capture 1 as a
   * localized group/subunit name, [[...]] = kept only when capture 1 is non-empty. */
  var BP8_GROUP_NAMES = {
    ja: { 'Nijigasaki': '虹ヶ咲', 'Hasunosora': '蓮ノ空', 'Cerise Bouquet': 'スリーズブーケ', 'Mira-Cra Park!': 'みらくらぱーく！' },
    ko: { 'Nijigasaki': '니지가사키', 'Hasunosora': '하스노소라', 'Cerise Bouquet': '스리즈부케', 'Mira-Cra Park!': '미라클파크!' },
    zh: { 'Nijigasaki': '虹咲', 'Hasunosora': '莲之空' },
    th: { 'Nijigasaki': 'นิจิกะซากิ', 'Hasunosora': 'ฮาซุโนะโซระ', 'Cerise Bouquet': 'ซูรีซึบูเกะ', 'Mira-Cra Park!': 'มิรากุระปาคุ!' },
  };

  function bp8Tpl(loc, tpl) {
    return function () {
      var caps = Array.prototype.slice.call(arguments, 1);
      var g = caps[0] != null ? String(caps[0]) : '';
      var map = BP8_GROUP_NAMES[loc] || {};
      var out = String(tpl).replace(/\[\[([\s\S]*?)\]\]/g, function (_m, inner) { return g ? inner : ''; });
      return out.replace(/\{(G?)(\d)\}/g, function (_m, isGroup, n) {
        var v = caps[Number(n) - 1];
        v = v != null ? String(v) : '';
        return isGroup ? (map[v] || v) : v;
      });
    };
  }

  function bp8Row(re, langs) {
    var row = {};
    Object.keys(langs).forEach(function (loc) { row[loc] = bp8Tpl(loc, langs[loc]); });
    return [re, row];
  }

  var BP8_PROMPT_PATTERNS = [
    bp8Row(/^Choose (\d+) card\(s\) from your Waiting Room to put on the bottom of your deck, in order \(first chosen goes in first\)\.$/, {
      ja: '控え室からカードを{1}枚選び、好きな順番でデッキの一番下に置く（先に選んだカードから置かれる）。',
      es: 'Elige {1} carta(s) de tu Sala de espera para colocarlas en la parte inferior de tu mazo, en orden (la primera elegida va primero).',
      ko: '대기실에서 덱 맨 아래에 놓을 카드 {1}장을 순서대로 선택하세요 (먼저 선택한 카드부터 놓입니다).',
      zh: '从等候室选择{1}张卡，按顺序放置到牌组底部（先选的先放）。',
      th: 'เลือกการ์ด {1} ใบจากห้องรอเพื่อวางไว้ที่ด้านล่างสุดของเด็คตามลำดับ (ใบที่เลือกก่อนจะถูกวางก่อน)',
      pt: 'Escolha {1} carta(s) da sua Sala de Espera para colocar no fundo do seu deck, em ordem (a primeira escolhida vai primeiro).',
      fr: 'Choisissez {1} carte(s) de votre Salle d\'attente à placer en dessous de votre deck, dans l\'ordre (la première choisie est placée en premier).',
    }),
    bp8Row(/^Choose (\d+) Members\.$/, {
      ja: 'メンバーを{1}人選ぶ。', es: 'Elige {1} Miembros.', ko: '멤버 {1}명을 선택하세요.', zh: '选择{1}名成员。',
      th: 'เลือกสมาชิก {1} คน', pt: 'Escolha {1} Membros.', fr: 'Choisissez {1} Membres.',
    }),
    bp8Row(/^Choose (\d+) card\(s\) from your hand to put into the Waiting Room \(down to (\d+)\)\.$/, {
      ja: '手札からカードを{1}枚選び、控え室に置く（手札{2}枚まで）。',
      es: 'Elige {1} carta(s) de tu mano para colocarlas en la Sala de espera (hasta quedarte con {2}).',
      ko: '대기실에 놓을 패 {1}장을 선택하세요 (패 {2}장이 될 때까지).',
      zh: '从手牌选择{1}张卡放入等候室（直到剩余{2}张）。',
      th: 'เลือกการ์ด {1} ใบจากมือเพื่อนำไปไว้ในห้องรอ (จนเหลือ {2} ใบ)',
      pt: 'Escolha {1} carta(s) da sua mão para colocar na Sala de Espera (até ficar com {2}).',
      fr: 'Choisissez {1} carte(s) de votre main à placer dans la Salle d\'attente (jusqu\'à en avoir {2}).',
    }),
    bp8Row(/^Choose (\d+) card\(s\)\.$/, {
      ja: 'カードを{1}枚選ぶ。', es: 'Elige {1} carta(s).', ko: '카드 {1}장을 선택하세요.', zh: '选择{1}张卡。',
      th: 'เลือกการ์ด {1} ใบ', pt: 'Escolha {1} carta(s).', fr: 'Choisissez {1} carte(s).',
    }),
    bp8Row(/^Choose 1 (.+?) Member card with cost (\d+) from your hand to play to an empty area \(its \[On Enter\] does not trigger\)\.$/, {
      ja: '手札からコスト{2}の{G1}のメンバーカード1枚を選び、空いているエリアに登場させる（[On Enter]は発動しない）。',
      es: 'Elige 1 carta de Miembro de {G1} con coste {2} de tu mano para jugarla en un área vacía (su [On Enter] no se activa).',
      ko: '패에서 코스트 {2}인 {G1} 멤버 카드 1장을 선택해 빈 영역에 등장시키세요 ([On Enter]는 발동하지 않습니다).',
      zh: '从手牌选择1张费用为{2}的{G1}成员卡登场到空区域（其[On Enter]不会发动）。',
      th: 'เลือกการ์ดสมาชิก {G1} ที่มีค่าใช้จ่าย {2} 1 ใบจากมือเพื่อให้เข้าสนามในพื้นที่ว่าง ([On Enter] จะไม่ทำงาน)',
      pt: 'Escolha 1 carta Membro {G1} de custo {2} da sua mão para jogar em uma área vazia (seu [On Enter] não é ativado).',
      fr: 'Choisissez 1 carte Membre {G1} de coût {2} de votre main à jouer dans une zone vide (son [On Enter] ne se déclenche pas).',
    }),
    bp8Row(/^Choose 1 (?:(.+?) )?Live card from your Waiting Room to place face up in your Live storage\.$/, {
      ja: '控え室から[[{G1}の]]ライブカード1枚を選び、表向きでライブカード置き場に置く。',
      es: 'Elige 1 carta Live[[ de {G1}]] de tu Sala de espera para colocarla boca arriba en tu zona de Lives.',
      ko: '대기실에서 앞면으로 라이브 카드 영역에 놓을 [[{G1} ]]라이브 카드 1장을 선택하세요.',
      zh: '从等候室选择1张[[{G1}]]Live卡以正面朝上放置到Live区。',
      th: 'เลือกการ์ด Live[[ ของ{G1}]] 1 ใบจากห้องรอเพื่อวางแบบหงายหน้าในพื้นที่ Live',
      pt: 'Escolha 1 carta Live[[ {G1}]] da sua Sala de Espera para colocar virada para cima na sua zona de Lives.',
      fr: 'Choisissez 1 carte Live[[ {G1}]] de votre Salle d\'attente à placer face visible dans votre zone de Lives.',
    }),
    bp8Row(/^Choose 1 Live card in your Live storage to put on top of your deck\.$/, {
      ja: 'ライブカード置き場からデッキの一番上に置くライブカード1枚を選ぶ。',
      es: 'Elige 1 carta Live de tu zona de Lives para colocarla en la parte superior de tu mazo.',
      ko: '라이브 카드 영역에서 덱 맨 위에 놓을 라이브 카드 1장을 선택하세요.',
      zh: '从Live区选择1张Live卡放置到牌组顶。',
      th: 'เลือกการ์ด Live 1 ใบในพื้นที่ Live เพื่อวางไว้ที่ด้านบนสุดของเด็ค',
      pt: 'Escolha 1 carta Live na sua zona de Lives para colocar no topo do seu deck.',
      fr: 'Choisissez 1 carte Live de votre zone de Lives à placer au-dessus de votre deck.',
    }),
    bp8Row(/^Choose 1 Member card from your hand to put under this Member\.$/, {
      ja: '手札からこのメンバーの下に置くメンバーカード1枚を選ぶ。',
      es: 'Elige 1 carta de Miembro de tu mano para colocarla debajo de este Miembro.',
      ko: '패에서 이 멤버의 아래에 놓을 멤버 카드 1장을 선택하세요.',
      zh: '从手牌选择1张成员卡放置到该成员下方。',
      th: 'เลือกการ์ดสมาชิก 1 ใบจากมือเพื่อวางไว้ใต้สมาชิกคนนี้',
      pt: 'Escolha 1 carta Membro da sua mão para colocar debaixo deste Membro.',
      fr: 'Choisissez 1 carte Membre de votre main à placer sous ce Membre.',
    }),
    bp8Row(/^Choose 1 Member card with Blade Hearts from your Waiting Room to add to your hand\.$/, {
      ja: '控え室からブレードハートを持つメンバーカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta de Miembro con corazones de Blade de tu Sala de espera para añadirla a tu mano.',
      ko: '대기실에서 패에 추가할 블레이드 하트를 가진 멤버 카드 1장을 선택하세요.',
      zh: '从等候室选择1张拥有刀刃心形的成员卡加入手牌。',
      th: 'เลือกการ์ดสมาชิกที่มีหัวใจเบลด 1 ใบจากห้องรอเพื่อเพิ่มขึ้นมือ',
      pt: 'Escolha 1 carta Membro com corações de Blade da sua Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carte Membre avec des cœurs de Blade de votre Salle d\'attente à ajouter à votre main.',
    }),
    bp8Row(/^Choose 1 Member in Wait to activate\.$/, {
      ja: 'アクティブにするウェイト状態のメンバー1人を選ぶ。',
      es: 'Elige 1 Miembro en estado Wait para activarlo.',
      ko: '액티브로 만들 Wait 상태의 멤버 1명을 선택하세요.',
      zh: '选择1名处于等待状态的成员变为活跃状态。',
      th: 'เลือกสมาชิกที่อยู่ในสถานะ Wait 1 คนเพื่อทำให้เป็น Active',
      pt: 'Escolha 1 Membro em Wait para ativar.',
      fr: 'Choisissez 1 Membre en Wait à activer.',
    }),
    bp8Row(/^Choose 1 (?:(.+?) )?Member on your Stage\.$/, {
      ja: 'ステージの[[{G1}の]]メンバー1人を選ぶ。',
      es: 'Elige 1 Miembro[[ de {G1}]] de tu Escenario.',
      ko: '스테이지의 [[{G1} ]]멤버 1명을 선택하세요.',
      zh: '选择你舞台上的1名[[{G1}]]成员。',
      th: 'เลือกสมาชิก[[ {G1}]] 1 คนบนเวทีของคุณ',
      pt: 'Escolha 1 Membro[[ {G1}]] no seu Palco.',
      fr: 'Choisissez 1 Membre[[ {G1}]] de votre Scène.',
    }),
    bp8Row(/^Choose 1 (.+?) Member to put into the Waiting Room and play again\.$/, {
      ja: '控え室に置いて再び登場させる{G1}のメンバー1人を選ぶ。',
      es: 'Elige 1 Miembro de {G1} para colocarlo en la Sala de espera y volver a jugarlo.',
      ko: '대기실에 놓고 다시 등장시킬 {G1} 멤버 1명을 선택하세요.',
      zh: '选择1名{G1}成员放入等候室并重新登场。',
      th: 'เลือกสมาชิก {G1} 1 คนเพื่อนำไปไว้ในห้องรอแล้วให้เข้าสนามอีกครั้ง',
      pt: 'Escolha 1 Membro {G1} para colocar na Sala de Espera e jogar de novo.',
      fr: 'Choisissez 1 Membre {G1} à placer dans la Salle d\'attente puis à rejouer.',
    }),
    bp8Row(/^Choose 1 (.+?) Member card from your Waiting Room to add to your hand\.$/, {
      ja: '控え室から{G1}のメンバーカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta de Miembro de {G1} de tu Sala de espera para añadirla a tu mano.',
      ko: '대기실에서 패에 추가할 {G1} 멤버 카드 1장을 선택하세요.',
      zh: '从等候室选择1张{G1}成员卡加入手牌。',
      th: 'เลือกการ์ดสมาชิก {G1} 1 ใบจากห้องรอเพื่อเพิ่มขึ้นมือ',
      pt: 'Escolha 1 carta Membro {G1} da sua Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carte Membre {G1} de votre Salle d\'attente à ajouter à votre main.',
    }),
    bp8Row(/^Choose 1 (.+?) Live card from your Waiting Room to add to your hand\.$/, {
      ja: '控え室から{G1}のライブカード1枚を選び、手札に加える。',
      es: 'Elige 1 carta Live de {G1} de tu Sala de espera para añadirla a tu mano.',
      ko: '대기실에서 패에 추가할 {G1} 라이브 카드 1장을 선택하세요.',
      zh: '从等候室选择1张{G1}Live卡加入手牌。',
      th: 'เลือกการ์ด Live ของ{G1} 1 ใบจากห้องรอเพื่อเพิ่มขึ้นมือ',
      pt: 'Escolha 1 carta Live {G1} da sua Sala de Espera para adicionar à sua mão.',
      fr: 'Choisissez 1 carte Live {G1} de votre Salle d\'attente à ajouter à votre main.',
    }),
    bp8Row(/^Choose 1 Member to gain the heart\.$/, {
      ja: 'ハートを得るメンバー1人を選ぶ。', es: 'Elige 1 Miembro que gane el corazón.',
      ko: '하트를 얻을 멤버 1명을 선택하세요.', zh: '选择1名获得心形的成员。',
      th: 'เลือกสมาชิก 1 คนที่จะได้รับหัวใจ', pt: 'Escolha 1 Membro para ganhar o coração.',
      fr: 'Choisissez 1 Membre qui gagne le cœur.',
    }),
    bp8Row(/^Choose 1 \[On Enter\] ability to gain and trigger\.$/, {
      ja: '得て発動する[On Enter]能力を1つ選ぶ。', es: 'Elige 1 habilidad [On Enter] para obtenerla y activarla.',
      ko: '얻고 발동시킬 [On Enter] 능력 1개를 선택하세요.', zh: '选择1个要获得并发动的[On Enter]能力。',
      th: 'เลือกความสามารถ [On Enter] 1 อย่างเพื่อรับและใช้', pt: 'Escolha 1 habilidade [On Enter] para ganhar e ativar.',
      fr: 'Choisissez 1 capacité [On Enter] à gagner et déclencher.',
    }),
    bp8Row(/^Choose 1 card from your Waiting Room to put on the bottom of your deck\.$/, {
      ja: '控え室からデッキの一番下に置くカード1枚を選ぶ。',
      es: 'Elige 1 carta de tu Sala de espera para colocarla en la parte inferior de tu mazo.',
      ko: '대기실에서 덱 맨 아래에 놓을 카드 1장을 선택하세요.',
      zh: '从等候室选择1张卡放置到牌组底部。',
      th: 'เลือกการ์ด 1 ใบจากห้องรอเพื่อวางไว้ที่ด้านล่างสุดของเด็ค',
      pt: 'Escolha 1 carta da sua Sala de Espera para colocar no fundo do seu deck.',
      fr: 'Choisissez 1 carte de votre Salle d\'attente à placer en dessous de votre deck.',
    }),
    bp8Row(/^Choose 1 card from your Waiting Room to put on top of your deck\.$/, {
      ja: '控え室からデッキの一番上に置くカード1枚を選ぶ。',
      es: 'Elige 1 carta de tu Sala de espera para colocarla en la parte superior de tu mazo.',
      ko: '대기실에서 덱 맨 위에 놓을 카드 1장을 선택하세요.',
      zh: '从等候室选择1张卡放置到牌组顶。',
      th: 'เลือกการ์ด 1 ใบจากห้องรอเพื่อวางไว้ที่ด้านบนสุดของเด็ค',
      pt: 'Escolha 1 carta da sua Sala de Espera para colocar no topo do seu deck.',
      fr: 'Choisissez 1 carte de votre Salle d\'attente à placer au-dessus de votre deck.',
    }),
    bp8Row(/^Choose 1 card from your hand to put on the bottom of your deck\.$/, {
      ja: '手札からデッキの一番下に置くカード1枚を選ぶ。',
      es: 'Elige 1 carta de tu mano para colocarla en la parte inferior de tu mazo.',
      ko: '패에서 덱 맨 아래에 놓을 카드 1장을 선택하세요.',
      zh: '从手牌选择1张卡放置到牌组底部。',
      th: 'เลือกการ์ด 1 ใบจากมือเพื่อวางไว้ที่ด้านล่างสุดของเด็ค',
      pt: 'Escolha 1 carta da sua mão para colocar no fundo do seu deck.',
      fr: 'Choisissez 1 carte de votre main à placer en dessous de votre deck.',
    }),
    bp8Row(/^Choose 1 card in your Live storage: its score \+1 and its Required Hearts increase\.$/, {
      ja: 'ライブカード置き場のカード1枚を選ぶ：スコア+1、必要ハートが増える。',
      es: 'Elige 1 carta de tu zona de Lives: su puntuación +1 y sus Corazones requeridos aumentan.',
      ko: '라이브 카드 영역의 카드 1장을 선택하세요: 스코어 +1, 필요 하트가 늘어납니다.',
      zh: '选择Live区中的1张卡：分数+1，所需心形增加。',
      th: 'เลือกการ์ด 1 ใบในพื้นที่ Live: คะแนน +1 และหัวใจที่ต้องการเพิ่มขึ้น',
      pt: 'Escolha 1 carta na sua zona de Lives: pontuação +1 e o Requisito de Corações aumenta.',
      fr: 'Choisissez 1 carte de votre zone de Lives : score +1 et ses Cœurs requis augmentent.',
    }),
    bp8Row(/^Choose 1 card to add to your hand\. The rest go to the Waiting Room\.$/, {
      ja: '手札に加えるカード1枚を選ぶ。残りは控え室に置く。',
      es: 'Elige 1 carta para añadirla a tu mano. El resto va a la Sala de espera.',
      ko: '패에 추가할 카드 1장을 선택하세요. 나머지는 대기실에 놓입니다.',
      zh: '选择1张卡加入手牌。其余放入等候室。',
      th: 'เลือกการ์ด 1 ใบเพื่อเพิ่มขึ้นมือ ที่เหลือจะไปที่ห้องรอ',
      pt: 'Escolha 1 carta para adicionar à sua mão. O restante vai para a Sala de Espera.',
      fr: 'Choisissez 1 carte à ajouter à votre main. Le reste va dans la Salle d\'attente.',
    }),
    bp8Row(/^Choose a heart color to gain until this Live ends\.$/, {
      ja: 'このライブ終了時まで得るハートの色を選ぶ。',
      es: 'Elige un color de corazón para ganarlo hasta que termine este Live.',
      ko: '이 라이브가 끝날 때까지 얻을 하트의 색을 선택하세요.',
      zh: '选择直到本场Live结束获得的心形颜色。',
      th: 'เลือกสีหัวใจที่จะได้รับจนกว่า Live นี้จะจบ',
      pt: 'Escolha uma cor de coração para ganhar até o fim desta Live.',
      fr: 'Choisissez une couleur de cœur à gagner jusqu\'à la fin de ce Live.',
    }),
    bp8Row(/^Choose an empty area to play the Member to\.$/, {
      ja: 'メンバーを登場させる空いているエリアを選ぶ。', es: 'Elige un área vacía en la que jugar al Miembro.',
      ko: '멤버를 등장시킬 빈 영역을 선택하세요.', zh: '选择成员登场的空区域。',
      th: 'เลือกพื้นที่ว่างที่จะให้สมาชิกเข้าสนาม', pt: 'Escolha uma área vazia para jogar o Membro.',
      fr: 'Choisissez une zone vide où jouer le Membre.',
    }),
    bp8Row(/^Have your opponent draw 1 card\?$/, {
      ja: '相手にカードを1枚引かせますか？', es: '¿Hacer que tu rival robe 1 carta?',
      ko: '상대가 카드 1장을 드로우하게 하시겠습니까?', zh: '要让对手抽1张卡吗？',
      th: 'ให้ฝ่ายตรงข้ามจั่วการ์ด 1 ใบหรือไม่?', pt: 'Fazer seu oponente comprar 1 carta?',
      fr: 'Faire piocher 1 carte à votre adversaire ?',
    }),
    bp8Row(/^Look at the top (\d+) cards of your deck and arrange them\.$/, {
      ja: 'デッキの上から{1}枚を見て、並べ替える。', es: 'Mira las {1} cartas superiores de tu mazo y ordénalas.',
      ko: '덱 위에서 {1}장을 보고 정렬합니다.', zh: '查看牌组顶的{1}张卡并排列。',
      th: 'ดูการ์ด {1} ใบบนสุดของเด็คแล้วจัดเรียง', pt: 'Olhe as {1} cartas do topo do seu deck e organize-as.',
      fr: 'Regardez les {1} cartes du dessus de votre deck et réorganisez-les.',
    }),
    bp8Row(/^Put 1 Energy from your Energy storage under this Member\?$/, {
      ja: 'エネルギー置き場のエネルギー1枚をこのメンバーの下に置きますか？',
      es: '¿Colocar 1 Energía de tu zona de Energía debajo de este Miembro?',
      ko: '에너지 영역의 에너지 1장을 이 멤버의 아래에 놓으시겠습니까?',
      zh: '要将能量区的1张能量放置到该成员下方吗？',
      th: 'วางพลังงาน 1 ใบจากพื้นที่พลังงานไว้ใต้สมาชิกคนนี้หรือไม่?',
      pt: 'Colocar 1 Energia da sua zona de Energia debaixo deste Membro?',
      fr: 'Placer 1 Énergie de votre zone d\'Énergie sous ce Membre ?',
    }),
    bp8Row(/^Put 1 card from your hand into the Waiting Room to add 1 (.+?) card revealed by Yell to your hand\?$/, {
      ja: '手札1枚を控え室に置き、エールで公開された{G1}のカード1枚を手札に加えますか？',
      es: '¿Colocar 1 carta de tu mano en la Sala de espera para añadir a tu mano 1 carta de {G1} revelada por Yell?',
      ko: '패 1장을 대기실에 놓고 Yell로 공개된 {G1} 카드 1장을 패에 추가하시겠습니까?',
      zh: '要将1张手牌放入等候室，并将1张通过Yell公开的{G1}卡加入手牌吗？',
      th: 'นำการ์ด 1 ใบจากมือไปไว้ในห้องรอเพื่อเพิ่มการ์ด {G1} 1 ใบที่เปิดเผยโดย Yell ขึ้นมือหรือไม่?',
      pt: 'Colocar 1 carta da sua mão na Sala de Espera para adicionar à sua mão 1 carta {G1} revelada por Yell?',
      fr: 'Placer 1 carte de votre main dans la Salle d\'attente pour ajouter à votre main 1 carte {G1} révélée par Yell ?',
    }),
    bp8Row(/^Put the bottom card of your deck into the Waiting Room\?$/, {
      ja: 'デッキの一番下のカードを控え室に置きますか？', es: '¿Colocar la carta inferior de tu mazo en la Sala de espera?',
      ko: '덱 맨 아래의 카드를 대기실에 놓으시겠습니까?', zh: '要将牌组底部的卡放入等候室吗？',
      th: 'นำการ์ดใบล่างสุดของเด็คไปไว้ในห้องรอหรือไม่?', pt: 'Colocar a carta do fundo do seu deck na Sala de Espera?',
      fr: 'Placer la carte du dessous de votre deck dans la Salle d\'attente ?',
    }),
    bp8Row(/^Put the top (\d+) cards of your deck into the Waiting Room\?$/, {
      ja: 'デッキの上から{1}枚を控え室に置きますか？', es: '¿Colocar las {1} cartas superiores de tu mazo en la Sala de espera?',
      ko: '덱 위에서 {1}장을 대기실에 놓으시겠습니까?', zh: '要将牌组顶的{1}张卡放入等候室吗？',
      th: 'นำการ์ด {1} ใบบนสุดของเด็คไปไว้ในห้องรอหรือไม่?', pt: 'Colocar as {1} cartas do topo do seu deck na Sala de Espera?',
      fr: 'Placer les {1} cartes du dessus de votre deck dans la Salle d\'attente ?',
    }),
    bp8Row(/^Put this card on the bottom of your deck\?$/, {
      ja: 'このカードをデッキの一番下に置きますか？', es: '¿Colocar esta carta en la parte inferior de tu mazo?',
      ko: '이 카드를 덱 맨 아래에 놓으시겠습니까?', zh: '要将这张卡放置到牌组底部吗？',
      th: 'วางการ์ดใบนี้ไว้ที่ด้านล่างสุดของเด็คหรือไม่?', pt: 'Colocar esta carta no fundo do seu deck?',
      fr: 'Placer cette carte en dessous de votre deck ?',
    }),
    bp8Row(/^Pay (\d+) Energy to shuffle all Member cards with cost (\d+) or less from your Waiting Room to the deck bottom\?$/, {
      ja: 'エネルギーを{1}支払い、控え室のコスト{2}以下のメンバーカードをすべてシャッフルしてデッキの一番下に置きますか？',
      es: '¿Pagar {1} Energía para barajar todas las cartas de Miembro de coste {2} o menos de tu Sala de espera y colocarlas en la parte inferior del mazo?',
      ko: '에너지 {1}장을 지불하고 대기실의 코스트 {2} 이하 멤버 카드를 모두 섞어 덱 맨 아래에 놓으시겠습니까?',
      zh: '要支付{1}能量，将等候室中所有费用为{2}以下的成员卡洗切后放置到牌组底部吗？',
      th: 'จ่ายพลังงาน {1} เพื่อสับการ์ดสมาชิกที่มีค่าใช้จ่าย {2} หรือน้อยกว่าทั้งหมดในห้องรอแล้ววางไว้ที่ด้านล่างสุดของเด็คหรือไม่?',
      pt: 'Pagar {1} Energia para embaralhar todas as cartas Membro de custo {2} ou menos da sua Sala de Espera e colocá-las no fundo do deck?',
      fr: 'Payer {1} Énergie pour mélanger toutes les cartes Membre de coût {2} ou moins de votre Salle d\'attente et les placer en dessous du deck ?',
    }),
    bp8Row(/^Put (\d+) cards from your hand into the Waiting Room to add 1 matching Live card from your Waiting Room\?$/, {
      ja: '手札{1}枚を控え室に置き、控え室から条件に合うライブカード1枚を手札に加えますか？',
      es: '¿Colocar {1} cartas de tu mano en la Sala de espera para añadir a tu mano 1 carta Live válida de tu Sala de espera?',
      ko: '패 {1}장을 대기실에 놓고 대기실에서 조건에 맞는 라이브 카드 1장을 패에 추가하시겠습니까?',
      zh: '要将{1}张手牌放入等候室，并从等候室将1张符合条件的Live卡加入手牌吗？',
      th: 'นำการ์ด {1} ใบจากมือไปไว้ในห้องรอเพื่อเพิ่มการ์ด Live ที่ตรงเงื่อนไข 1 ใบจากห้องรอขึ้นมือหรือไม่?',
      pt: 'Colocar {1} cartas da sua mão na Sala de Espera para adicionar à sua mão 1 carta Live válida da sua Sala de Espera?',
      fr: 'Placer {1} cartes de votre main dans la Salle d\'attente pour ajouter à votre main 1 carte Live valide de votre Salle d\'attente ?',
    }),
    bp8Row(/^You may choose (\d+) Members on your Stage to put into Wait\.$/, {
      ja: 'ステージのメンバー{1}人を選んでウェイトにしてもよい。',
      es: 'Puedes elegir {1} Miembros de tu Escenario para ponerlos en Wait.',
      ko: '스테이지의 멤버 {1}명을 선택해 Wait로 만들 수 있습니다.',
      zh: '你可以选择舞台上的{1}名成员置于等待状态。',
      th: 'คุณสามารถเลือกสมาชิก {1} คนบนเวทีเพื่อทำให้เป็น Wait',
      pt: 'Você pode escolher {1} Membros do seu Palco para colocar em Wait.',
      fr: 'Vous pouvez choisir {1} Membres de votre Scène à mettre en Wait.',
    }),
    bp8Row(/^You may choose a Member: put 1 Energy card from under it into your Energy storage in Wait\.$/, {
      ja: 'メンバー1人を選んでもよい：その下のエネルギーカード1枚をウェイト状態でエネルギー置き場に置く。',
      es: 'Puedes elegir un Miembro: coloca 1 carta de Energía de debajo de él en tu zona de Energía en estado Wait.',
      ko: '멤버 1명을 선택할 수 있습니다: 그 아래의 에너지 카드 1장을 Wait 상태로 에너지 영역에 놓습니다.',
      zh: '你可以选择1名成员：将其下方的1张能量卡以等待状态放置到能量区。',
      th: 'คุณสามารถเลือกสมาชิก 1 คน: นำการ์ดพลังงาน 1 ใบที่อยู่ใต้สมาชิกคนนั้นไปวางในพื้นที่พลังงานในสถานะ Wait',
      pt: 'Você pode escolher um Membro: coloque 1 carta de Energia de debaixo dele na sua zona de Energia em estado Wait.',
      fr: 'Vous pouvez choisir un Membre : placez 1 carte Énergie se trouvant dessous dans votre zone d\'Énergie en état Wait.',
    }),
    bp8Row(/^You may choose another (.+?) Member to put 1 Energy under\.$/, {
      ja: 'エネルギー1枚を下に置く他の{G1}のメンバー1人を選んでもよい。',
      es: 'Puedes elegir otro Miembro de {G1} para colocar 1 Energía debajo de él.',
      ko: '에너지 1장을 아래에 놓을 다른 {G1} 멤버 1명을 선택할 수 있습니다.',
      zh: '你可以选择另1名{G1}成员，在其下方放置1张能量。',
      th: 'คุณสามารถเลือกสมาชิก {G1} อีก 1 คนเพื่อวางพลังงาน 1 ใบไว้ด้านล่าง',
      pt: 'Você pode escolher outro Membro {G1} para colocar 1 Energia debaixo dele.',
      fr: 'Vous pouvez choisir un autre Membre {G1} sous lequel placer 1 Énergie.',
    }),
    bp8Row(/^You may put 1 (?:(.+?) )?card from your hand into the Waiting Room\.$/, {
      ja: '手札から[[{G1}の]]カード1枚を控え室に置いてもよい。',
      es: 'Puedes colocar 1 carta[[ de {G1}]] de tu mano en la Sala de espera.',
      ko: '패에서 [[{G1} ]]카드 1장을 대기실에 놓을 수 있습니다.',
      zh: '你可以将1张[[{G1}]]手牌放入等候室。',
      th: 'คุณสามารถนำการ์ด[[ {G1}]] 1 ใบจากมือไปไว้ในห้องรอ',
      pt: 'Você pode colocar 1 carta[[ {G1}]] da sua mão na Sala de Espera.',
      fr: 'Vous pouvez placer 1 carte[[ {G1}]] de votre main dans la Salle d\'attente.',
    }),
    bp8Row(/^You may put 1 Member card with cost (\d+) or less from your Waiting Room on top of your deck\.$/, {
      ja: '控え室からコスト{1}以下のメンバーカード1枚をデッキの一番上に置いてもよい。',
      es: 'Puedes colocar 1 carta de Miembro de coste {1} o menos de tu Sala de espera en la parte superior de tu mazo.',
      ko: '대기실에서 코스트 {1} 이하인 멤버 카드 1장을 덱 맨 위에 놓을 수 있습니다.',
      zh: '你可以从等候室将1张费用为{1}以下的成员卡放置到牌组顶。',
      th: 'คุณสามารถวางการ์ดสมาชิกที่มีค่าใช้จ่าย {1} หรือน้อยกว่า 1 ใบจากห้องรอไว้ที่ด้านบนสุดของเด็ค',
      pt: 'Você pode colocar 1 carta Membro de custo {1} ou menos da sua Sala de Espera no topo do seu deck.',
      fr: 'Vous pouvez placer 1 carte Membre de coût {1} ou moins de votre Salle d\'attente au-dessus de votre deck.',
    }),
    bp8Row(/^You may put 1 Member card with no Blade Hearts from your Waiting Room on the bottom of your deck\.$/, {
      ja: '控え室からブレードハートを持たないメンバーカード1枚をデッキの一番下に置いてもよい。',
      es: 'Puedes colocar 1 carta de Miembro sin corazones de Blade de tu Sala de espera en la parte inferior de tu mazo.',
      ko: '대기실에서 블레이드 하트를 가지지 않은 멤버 카드 1장을 덱 맨 아래에 놓을 수 있습니다.',
      zh: '你可以从等候室将1张没有刀刃心形的成员卡放置到牌组底部。',
      th: 'คุณสามารถวางการ์ดสมาชิกที่ไม่มีหัวใจเบลด 1 ใบจากห้องรอไว้ที่ด้านล่างสุดของเด็ค',
      pt: 'Você pode colocar 1 carta Membro sem corações de Blade da sua Sala de Espera no fundo do seu deck.',
      fr: 'Vous pouvez placer 1 carte Membre sans cœurs de Blade de votre Salle d\'attente en dessous de votre deck.',
    }),
    bp8Row(/^You may return 1 (.+?) Member on your Stage to your hand\.$/, {
      ja: 'ステージの{G1}のメンバー1人を手札に戻してもよい。',
      es: 'Puedes devolver a tu mano 1 Miembro de {G1} de tu Escenario.',
      ko: '스테이지의 {G1} 멤버 1명을 패로 되돌릴 수 있습니다.',
      zh: '你可以将舞台上的1名{G1}成员返回手牌。',
      th: 'คุณสามารถนำสมาชิก {G1} 1 คนบนเวทีกลับขึ้นมือ',
      pt: 'Você pode devolver à sua mão 1 Membro {G1} do seu Palco.',
      fr: 'Vous pouvez renvoyer dans votre main 1 Membre {G1} de votre Scène.',
    }),
    bp8Row(/^You may reveal 1 Member card with no Blade Hearts from your hand to put it on the bottom of your deck\.$/, {
      ja: '手札からブレードハートを持たないメンバーカード1枚を公開し、デッキの一番下に置いてもよい。',
      es: 'Puedes revelar 1 carta de Miembro sin corazones de Blade de tu mano para colocarla en la parte inferior de tu mazo.',
      ko: '패에서 블레이드 하트를 가지지 않은 멤버 카드 1장을 공개하여 덱 맨 아래에 놓을 수 있습니다.',
      zh: '你可以公开1张手牌中没有刀刃心形的成员卡并放置到牌组底部。',
      th: 'คุณสามารถเปิดเผยการ์ดสมาชิกที่ไม่มีหัวใจเบลด 1 ใบจากมือเพื่อวางไว้ที่ด้านล่างสุดของเด็ค',
      pt: 'Você pode revelar 1 carta Membro sem corações de Blade da sua mão para colocá-la no fundo do seu deck.',
      fr: 'Vous pouvez révéler 1 carte Membre sans cœurs de Blade de votre main pour la placer en dessous de votre deck.',
    }),
    bp8Row(/^You may reveal 1 matching Member card from your hand to put it on the bottom of your deck\.$/, {
      ja: '手札から条件に合うメンバーカード1枚を公開し、デッキの一番下に置いてもよい。',
      es: 'Puedes revelar 1 carta de Miembro válida de tu mano para colocarla en la parte inferior de tu mazo.',
      ko: '패에서 조건에 맞는 멤버 카드 1장을 공개하여 덱 맨 아래에 놓을 수 있습니다.',
      zh: '你可以公开1张手牌中符合条件的成员卡并放置到牌组底部。',
      th: 'คุณสามารถเปิดเผยการ์ดสมาชิกที่ตรงเงื่อนไข 1 ใบจากมือเพื่อวางไว้ที่ด้านล่างสุดของเด็ค',
      pt: 'Você pode revelar 1 carta Membro válida da sua mão para colocá-la no fundo do seu deck.',
      fr: 'Vous pouvez révéler 1 carte Membre valide de votre main pour la placer en dessous de votre deck.',
    }),
    bp8Row(/^You may reveal 1 (.+?) Member card from your hand to put it on top of your deck\.$/, {
      ja: '手札から{G1}のメンバーカード1枚を公開し、デッキの一番上に置いてもよい。',
      es: 'Puedes revelar 1 carta de Miembro de {G1} de tu mano para colocarla en la parte superior de tu mazo.',
      ko: '패에서 {G1} 멤버 카드 1장을 공개하여 덱 맨 위에 놓을 수 있습니다.',
      zh: '你可以公开1张手牌中的{G1}成员卡并放置到牌组顶。',
      th: 'คุณสามารถเปิดเผยการ์ดสมาชิก {G1} 1 ใบจากมือเพื่อวางไว้ที่ด้านบนสุดของเด็ค',
      pt: 'Você pode revelar 1 carta Membro {G1} da sua mão para colocá-la no topo do seu deck.',
      fr: 'Vous pouvez révéler 1 carte Membre {G1} de votre main pour la placer au-dessus de votre deck.',
    }),
    bp8Row(/^You may reveal 1 Member card and put it under this Member\. The rest go to the Waiting Room\.$/, {
      ja: 'メンバーカード1枚を公開してこのメンバーの下に置いてもよい。残りは控え室に置く。',
      es: 'Puedes revelar 1 carta de Miembro y colocarla debajo de este Miembro. El resto va a la Sala de espera.',
      ko: '멤버 카드 1장을 공개하여 이 멤버의 아래에 놓을 수 있습니다. 나머지는 대기실에 놓입니다.',
      zh: '你可以公开1张成员卡并放置到该成员下方。其余放入等候室。',
      th: 'คุณสามารถเปิดเผยการ์ดสมาชิก 1 ใบและวางไว้ใต้สมาชิกคนนี้ ที่เหลือจะไปที่ห้องรอ',
      pt: 'Você pode revelar 1 carta Membro e colocá-la debaixo deste Membro. O restante vai para a Sala de Espera.',
      fr: 'Vous pouvez révéler 1 carte Membre et la placer sous ce Membre. Le reste va dans la Salle d\'attente.',
    }),
    bp8Row(/^You may reveal 1 card and add it to your hand\. The rest go to the Waiting Room\.$/, {
      ja: 'カード1枚を公開して手札に加えてもよい。残りは控え室に置く。',
      es: 'Puedes revelar 1 carta y añadirla a tu mano. El resto va a la Sala de espera.',
      ko: '카드 1장을 공개하여 패에 추가할 수 있습니다. 나머지는 대기실에 놓입니다.',
      zh: '你可以公开1张卡并加入手牌。其余放入等候室。',
      th: 'คุณสามารถเปิดเผยการ์ด 1 ใบและเพิ่มขึ้นมือ ที่เหลือจะไปที่ห้องรอ',
      pt: 'Você pode revelar 1 carta e adicioná-la à sua mão. O restante vai para a Sala de Espera.',
      fr: 'Vous pouvez révéler 1 carte et l\'ajouter à votre main. Le reste va dans la Salle d\'attente.',
    }),
    bp8Row(/^You need a (.+?) Member on your Stage to play this card\.$/, {
      ja: 'このカードをプレイするには、ステージに{G1}のメンバーが必要です。',
      es: 'Necesitas un Miembro de {G1} en tu Escenario para jugar esta carta.',
      ko: '이 카드를 플레이하려면 스테이지에 {G1} 멤버가 필요합니다.',
      zh: '你的舞台上需要有{G1}成员才能使用这张卡。',
      th: 'ต้องมีสมาชิก {G1} บนเวทีจึงจะเล่นการ์ดใบนี้ได้',
      pt: 'Você precisa de um Membro {G1} no seu Palco para jogar esta carta.',
      fr: 'Vous avez besoin d\'un Membre {G1} sur votre Scène pour jouer cette carte.',
    }),
    bp8Row(/^You need a (.+?) Member on your Stage\.$/, {
      ja: 'ステージに{G1}のメンバーが必要です。', es: 'Necesitas un Miembro de {G1} en tu Escenario.',
      ko: '스테이지에 {G1} 멤버가 필요합니다.', zh: '你的舞台上需要有{G1}成员。',
      th: 'ต้องมีสมาชิก {G1} บนเวที', pt: 'Você precisa de um Membro {G1} no seu Palco.',
      fr: 'Vous avez besoin d\'un Membre {G1} sur votre Scène.',
    }),
    bp8Row(/^You need another (.+?) Member on your Stage\.$/, {
      ja: 'ステージに他の{G1}のメンバーが必要です。', es: 'Necesitas otro Miembro de {G1} en tu Escenario.',
      ko: '스테이지에 다른 {G1} 멤버가 필요합니다.', zh: '你的舞台上需要有其他{G1}成员。',
      th: 'ต้องมีสมาชิก {G1} คนอื่นบนเวที', pt: 'Você precisa de outro Membro {G1} no seu Palco.',
      fr: 'Vous avez besoin d\'un autre Membre {G1} sur votre Scène.',
    }),
    bp8Row(/^You need a card in hand to discard\.$/, {
      ja: '捨てるための手札が必要です。', es: 'Necesitas una carta en la mano para descartar.',
      ko: '버릴 패가 필요합니다.', zh: '需要有可弃置的手牌。', th: 'ต้องมีการ์ดในมือเพื่อทิ้ง',
      pt: 'Você precisa de uma carta na mão para descartar.', fr: 'Vous avez besoin d\'une carte en main à défausser.',
    }),
    bp8Row(/^You need (\d+) cards in hand to discard\.$/, {
      ja: '捨てるための手札が{1}枚必要です。', es: 'Necesitas {1} cartas en la mano para descartar.',
      ko: '버릴 패가 {1}장 필요합니다.', zh: '需要有{1}张可弃置的手牌。', th: 'ต้องมีการ์ดในมือ {1} ใบเพื่อทิ้ง',
      pt: 'Você precisa de {1} cartas na mão para descartar.', fr: 'Vous avez besoin de {1} cartes en main à défausser.',
    }),
    bp8Row(/^You need a card in hand\.$/, {
      ja: '手札が必要です。', es: 'Necesitas una carta en la mano.', ko: '패가 필요합니다.', zh: '需要有手牌。',
      th: 'ต้องมีการ์ดในมือ', pt: 'Você precisa de uma carta na mão.', fr: 'Vous avez besoin d\'une carte en main.',
    }),
    bp8Row(/^You have no Member card in hand\.$/, {
      ja: '手札にメンバーカードがありません。', es: 'No tienes cartas de Miembro en la mano.', ko: '패에 멤버 카드가 없습니다.',
      zh: '手牌中没有成员卡。', th: 'ไม่มีการ์ดสมาชิกในมือ', pt: 'Você não tem cartas Membro na mão.',
      fr: 'Vous n\'avez aucune carte Membre en main.',
    }),
    bp8Row(/^This Member is already in Wait\.$/, {
      ja: 'このメンバーはすでにウェイト状態です。', es: 'Este Miembro ya está en Wait.', ko: '이 멤버는 이미 Wait 상태입니다.',
      zh: '该成员已处于等待状态。', th: 'สมาชิกคนนี้อยู่ในสถานะ Wait แล้ว', pt: 'Este Membro já está em Wait.',
      fr: 'Ce Membre est déjà en Wait.',
    }),
    bp8Row(/^No matching Live card in your Waiting Room\.$/, {
      ja: '控え室に条件に合うライブカードがありません。', es: 'No hay ninguna carta Live válida en tu Sala de espera.',
      ko: '대기실에 조건에 맞는 라이브 카드가 없습니다.', zh: '等候室中没有符合条件的Live卡。',
      th: 'ไม่มีการ์ด Live ที่ตรงเงื่อนไขในห้องรอ', pt: 'Não há carta Live válida na sua Sala de Espera.',
      fr: 'Aucune carte Live valide dans votre Salle d\'attente.',
    }),
    bp8Row(/^No matching Member card in your Waiting Room\.$/, {
      ja: '控え室に条件に合うメンバーカードがありません。', es: 'No hay ninguna carta de Miembro válida en tu Sala de espera.',
      ko: '대기실에 조건에 맞는 멤버 카드가 없습니다.', zh: '等候室中没有符合条件的成员卡。',
      th: 'ไม่มีการ์ดสมาชิกที่ตรงเงื่อนไขในห้องรอ', pt: 'Não há carta Membro válida na sua Sala de Espera.',
      fr: 'Aucune carte Membre valide dans votre Salle d\'attente.',
    }),
    bp8Row(/^No Member card with Blade Hearts in your Waiting Room\.$/, {
      ja: '控え室にブレードハートを持つメンバーカードがありません。',
      es: 'No hay cartas de Miembro con corazones de Blade en tu Sala de espera.',
      ko: '대기실에 블레이드 하트를 가진 멤버 카드가 없습니다.', zh: '等候室中没有拥有刀刃心形的成员卡。',
      th: 'ไม่มีการ์ดสมาชิกที่มีหัวใจเบลดในห้องรอ', pt: 'Não há cartas Membro com corações de Blade na sua Sala de Espera.',
      fr: 'Aucune carte Membre avec des cœurs de Blade dans votre Salle d\'attente.',
    }),
    bp8Row(/^Not enough Member cards with no Blade Hearts in your Waiting Room\.$/, {
      ja: '控え室にブレードハートを持たないメンバーカードが足りません。',
      es: 'No hay suficientes cartas de Miembro sin corazones de Blade en tu Sala de espera.',
      ko: '대기실에 블레이드 하트를 가지지 않은 멤버 카드가 부족합니다.', zh: '等候室中没有刀刃心形的成员卡数量不足。',
      th: 'การ์ดสมาชิกที่ไม่มีหัวใจเบลดในห้องรอไม่พอ',
      pt: 'Não há cartas Membro sem corações de Blade suficientes na sua Sala de Espera.',
      fr: 'Pas assez de cartes Membre sans cœurs de Blade dans votre Salle d\'attente.',
    }),
    bp8Row(/^Left$/, { ja: '左', es: 'Izquierda', ko: '왼쪽', zh: '左侧', th: 'ซ้าย', pt: 'Esquerda', fr: 'Gauche' }),
    bp8Row(/^Center$/, { ja: 'センター', es: 'Centro', ko: '센터', zh: '中央', th: 'เซ็นเตอร์', pt: 'Centro', fr: 'Centre' }),
    bp8Row(/^Right$/, { ja: '右', es: 'Derecha', ko: '오른쪽', zh: '右侧', th: 'ขวา', pt: 'Direita', fr: 'Droite' }),
  ];


  /* BP08 (Magical Treat) log lines ("Player — [Card] …"). Rules match the tail after "] " and run
   * before the shared rules, so card/player names are still localized afterwards.
   * Extra template tokens: {Hn} heart label ("Yellow heart"), {Cn} colour list ("Red and Blue"),
   * {Sn} stage slot (left/center/right). */
  var BP8_COLOR_NAMES = {
    ja: { pink: 'ピンク', red: '赤', yellow: '黄', green: '緑', blue: '青', purple: '紫', orange: 'オレンジ', gray: '灰' },
    es: { pink: 'rosa', red: 'rojo', yellow: 'amarillo', green: 'verde', blue: 'azul', purple: 'morado', orange: 'naranja', gray: 'gris' },
    ko: { pink: '핑크', red: '레드', yellow: '옐로', green: '그린', blue: '블루', purple: '퍼플', orange: '오렌지', gray: '그레이' },
    zh: { pink: '粉色', red: '红色', yellow: '黄色', green: '绿色', blue: '蓝色', purple: '紫色', orange: '橙色', gray: '灰色' },
    th: { pink: 'ชมพู', red: 'แดง', yellow: 'เหลือง', green: 'เขียว', blue: 'น้ำเงิน', purple: 'ม่วง', orange: 'ส้ม', gray: 'เทา' },
    pt: { pink: 'rosa', red: 'vermelho', yellow: 'amarelo', green: 'verde', blue: 'azul', purple: 'roxo', orange: 'laranja', gray: 'cinza' },
    fr: { pink: 'rose', red: 'rouge', yellow: 'jaune', green: 'vert', blue: 'bleu', purple: 'violet', orange: 'orange', gray: 'gris' },
  };
  var BP8_HEART_FMT = { ja: '{c}ハート', es: 'corazón {c}', ko: '{c} 하트', zh: '{c}心形', th: 'หัวใจสี{c}', pt: 'coração {c}', fr: 'cœur {c}' };
  var BP8_AND = { ja: 'と', es: ' y ', ko: '와 ', zh: '和', th: 'และ', pt: ' e ', fr: ' et ' };
  var BP8_SLOT_NAMES = {
    ja: { left: '左', center: 'センター', right: '右' },
    es: { left: 'izquierda', center: 'centro', right: 'derecha' },
    ko: { left: '왼쪽', center: '센터', right: '오른쪽' },
    zh: { left: '左侧', center: '中央', right: '右侧' },
    th: { left: 'ซ้าย', center: 'เซ็นเตอร์', right: 'ขวา' },
    pt: { left: 'esquerda', center: 'centro', right: 'direita' },
    fr: { left: 'gauche', center: 'centre', right: 'droite' },
  };

  function bp8Color(loc, word) {
    var k = String(word || '').trim().toLowerCase();
    var m = BP8_COLOR_NAMES[loc] || {};
    return m[k] || word;
  }

  function bp8LogTpl(loc, tpl) {
    var base = bp8Tpl(loc, tpl);
    return function () {
      var caps = Array.prototype.slice.call(arguments, 1);
      var out = base.apply(null, arguments);
      return out.replace(/\{([HCS])(\d)\}/g, function (_m, kind, n) {
        var v = caps[Number(n) - 1];
        v = v != null ? String(v) : '';
        if (kind === 'S') return (BP8_SLOT_NAMES[loc] || {})[v.toLowerCase()] || v;
        if (kind === 'H') {
          var color = v.replace(/\s*heart$/i, '');
          return String(BP8_HEART_FMT[loc] || '{c} heart').replace('{c}', bp8Color(loc, color));
        }
        return v.split(/\s+and\s+/).map(function (w) { return bp8Color(loc, w); }).join(BP8_AND[loc] || ' and ');
      });
    };
  }

  function bp8LogRow(re, langs) {
    var row = {};
    Object.keys(langs).forEach(function (loc) { row[loc] = bp8LogTpl(loc, langs[loc]); });
    return [re, row];
  }

  var BP8_LOG_RULES = [
    bp8LogRow(/\] no opponent Member can be put into Wait\.$/, {
      ja: '] ウェイトにできる相手のメンバーがいない。', es: '] ningún Miembro rival puede ponerse en Wait.',
      ko: '] Wait로 만들 수 있는 상대 멤버가 없다.', zh: '] 没有可置于等待状态的对手成员。',
      th: '] ไม่มีสมาชิกฝ่ายตรงข้ามที่ทำให้เป็น Wait ได้', pt: '] nenhum Membro oponente pode ser colocado em Wait.',
      fr: '] aucun Membre adverse ne peut être mis en Wait.',
    }),
    bp8LogRow(/ — (.+) was put into Wait \(\[(.+)\]\)\.$/, {
      ja: ' — {1}がウェイトになった（[{2}]）。', es: ' — {1} se puso en Wait ([{2}]).', ko: ' — {1}이(가) Wait 상태가 되었다 ([{2}]).',
      zh: ' — {1}被置于等待状态（[{2}]）。', th: ' — {1} ถูกทำให้เป็น Wait ([{2}])', pt: ' — {1} foi colocado em Wait ([{2}]).',
      fr: ' — {1} a été mis en Wait ([{2}]).',
    }),
    bp8LogRow(/\] played (.+) from the Waiting Room to the (\w+) area\.$/, {
      ja: '] {1}を控え室から{S2}エリアに登場させた。', es: '] jugó a {1} desde la Sala de espera en el área {S2}.',
      ko: '] {1}을(를) 대기실에서 {S2} 영역에 등장시켰다.', zh: '] 将{1}从等候室登场到{S2}区域。',
      th: '] ให้ {1} เข้าสนามจากห้องรอในพื้นที่{S2}', pt: '] jogou {1} da Sala de Espera na área {S2}.',
      fr: '] a joué {1} depuis la Salle d\'attente dans la zone {S2}.',
    }),
    bp8LogRow(/\] played (.+) from hand to the (\w+) area \(\[On Enter\] does not trigger\)\.$/, {
      ja: '] {1}を手札から{S2}エリアに登場させた（[On Enter]は発動しない）。',
      es: '] jugó a {1} desde la mano en el área {S2} (su [On Enter] no se activa).',
      ko: '] {1}을(를) 패에서 {S2} 영역에 등장시켰다 ([On Enter]는 발동하지 않음).',
      zh: '] 将{1}从手牌登场到{S2}区域（[On Enter]不会发动）。',
      th: '] ให้ {1} เข้าสนามจากมือในพื้นที่{S2} ([On Enter] ไม่ทำงาน)',
      pt: '] jogou {1} da mão na área {S2} (seu [On Enter] não é ativado).',
      fr: '] a joué {1} depuis la main dans la zone {S2} (son [On Enter] ne se déclenche pas).',
    }),
    bp8LogRow(/\] a Waiting Room card was put into the deck: \+(\d+) Blade until this Live ends\.$/, {
      ja: '] 控え室のカードがデッキに置かれた：このライブ終了時までブレード+{1}。',
      es: '] una carta de la Sala de espera se colocó en el mazo: +{1} Blade hasta que termine este Live.',
      ko: '] 대기실의 카드가 덱에 놓였다: 이 라이브가 끝날 때까지 블레이드 +{1}.',
      zh: '] 等候室的卡被放置到牌组：直到本场Live结束刀刃+{1}。',
      th: '] การ์ดจากห้องรอถูกวางลงในเด็ค: Blade +{1} จนกว่า Live นี้จะจบ',
      pt: '] uma carta da Sala de Espera foi colocada no deck: +{1} Blade até o fim desta Live.',
      fr: '] une carte de la Salle d\'attente a été placée dans le deck : +{1} Blade jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] no other (.+?) Member on the Stage: put into the Waiting Room\.$/, {
      ja: '] ステージに他の{G1}のメンバーがいない：控え室に置いた。',
      es: '] no hay otro Miembro de {G1} en el Escenario: se colocó en la Sala de espera.',
      ko: '] 스테이지에 다른 {G1} 멤버가 없다: 대기실에 놓았다.', zh: '] 舞台上没有其他{G1}成员：已放入等候室。',
      th: '] ไม่มีสมาชิก {G1} คนอื่นบนเวที: นำไปไว้ในห้องรอ', pt: '] não há outro Membro {G1} no Palco: colocado na Sala de Espera.',
      fr: '] aucun autre Membre {G1} sur la Scène : placé dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] deck refreshed: draw (\d+), then put (\d+) card\(s\) from hand into the Waiting Room\.$/, {
      ja: '] デッキがリフレッシュされた：{1}枚引き、手札{2}枚を控え室に置く。',
      es: '] el mazo se recargó: roba {1} y coloca {2} carta(s) de la mano en la Sala de espera.',
      ko: '] 덱이 리프레시되었다: {1}장 드로우하고 패 {2}장을 대기실에 놓는다.',
      zh: '] 牌组已刷新：抽{1}张，然后将{2}张手牌放入等候室。',
      th: '] เด็คถูกรีเฟรช: จั่ว {1} ใบ แล้วนำการ์ด {2} ใบจากมือไปไว้ในห้องรอ',
      pt: '] o deck foi renovado: compre {1} e coloque {2} carta(s) da mão na Sala de Espera.',
      fr: '] le deck a été renouvelé : piochez {1}, puis placez {2} carte(s) de la main dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put (\d+) card\(s\) from hand into the Waiting Room\.$/, {
      ja: '] 手札{1}枚を控え室に置いた。', es: '] colocó {1} carta(s) de la mano en la Sala de espera.',
      ko: '] 패 {1}장을 대기실에 놓았다.', zh: '] 将{1}张手牌放入等候室。', th: '] นำการ์ด {1} ใบจากมือไปไว้ในห้องรอ',
      pt: '] colocou {1} carta(s) da mão na Sala de Espera.', fr: '] a placé {1} carte(s) de la main dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put (\d+) card\(s\) from hand on the bottom of the deck\.$/, {
      ja: '] 手札{1}枚をデッキの一番下に置いた。', es: '] colocó {1} carta(s) de la mano en la parte inferior del mazo.',
      ko: '] 패 {1}장을 덱 맨 아래에 놓았다.', zh: '] 将{1}张手牌放置到牌组底部。', th: '] วางการ์ด {1} ใบจากมือไว้ที่ด้านล่างสุดของเด็ค',
      pt: '] colocou {1} carta(s) da mão no fundo do deck.', fr: '] a placé {1} carte(s) de la main en dessous du deck.',
    }),
    bp8LogRow(/\] put (\d+) card\(s\) from the Waiting Room on the bottom of the deck\.$/, {
      ja: '] 控え室のカード{1}枚をデッキの一番下に置いた。', es: '] colocó {1} carta(s) de la Sala de espera en la parte inferior del mazo.',
      ko: '] 대기실의 카드 {1}장을 덱 맨 아래에 놓았다.', zh: '] 将等候室的{1}张卡放置到牌组底部。',
      th: '] วางการ์ด {1} ใบจากห้องรอไว้ที่ด้านล่างสุดของเด็ค', pt: '] colocou {1} carta(s) da Sala de Espera no fundo do deck.',
      fr: '] a placé {1} carte(s) de la Salle d\'attente en dessous du deck.',
    }),
    bp8LogRow(/\] put (\d+) card\(s\) from the deck top into the Waiting Room; a (.+?) Live card was among them\.$/, {
      ja: '] デッキの上から{1}枚を控え室に置いた。その中に{G2}のライブカードがあった。',
      es: '] colocó {1} carta(s) de la parte superior del mazo en la Sala de espera; había una carta Live de {G2} entre ellas.',
      ko: '] 덱 위에서 {1}장을 대기실에 놓았다. 그중에 {G2} 라이브 카드가 있었다.',
      zh: '] 将牌组顶的{1}张卡放入等候室；其中有{G2}的Live卡。',
      th: '] นำการ์ด {1} ใบบนสุดของเด็คไปไว้ในห้องรอ มีการ์ด Live ของ{G2}อยู่ในนั้น',
      pt: '] colocou {1} carta(s) do topo do deck na Sala de Espera; havia uma carta Live {G2} entre elas.',
      fr: '] a placé {1} carte(s) du dessus du deck dans la Salle d\'attente ; une carte Live {G2} se trouvait parmi elles.',
    }),
    bp8LogRow(/\] put (\d+) card\(s\) from the deck top into the Waiting Room\.$/, {
      ja: '] デッキの上から{1}枚を控え室に置いた。', es: '] colocó {1} carta(s) de la parte superior del mazo en la Sala de espera.',
      ko: '] 덱 위에서 {1}장을 대기실에 놓았다.', zh: '] 将牌组顶的{1}张卡放入等候室。', th: '] นำการ์ด {1} ใบบนสุดของเด็คไปไว้ในห้องรอ',
      pt: '] colocou {1} carta(s) do topo do deck na Sala de Espera.', fr: '] a placé {1} carte(s) du dessus du deck dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] no cards to look at\.$/, {
      ja: '] 見るカードがない。', es: '] no hay cartas que mirar.', ko: '] 볼 카드가 없다.', zh: '] 没有可查看的卡。',
      th: '] ไม่มีการ์ดให้ดู', pt: '] não há cartas para olhar.', fr: '] aucune carte à regarder.',
    }),
    bp8LogRow(/\] looked at (\d+) card\(s\); none could be chosen\. They went to the Waiting Room\.$/, {
      ja: '] {1}枚を見たが、選べるカードはなかった。控え室に置いた。',
      es: '] miró {1} carta(s); no se podía elegir ninguna. Fueron a la Sala de espera.',
      ko: '] {1}장을 봤지만 선택할 수 있는 카드가 없었다. 대기실에 놓였다.',
      zh: '] 查看了{1}张卡，没有可选择的卡。已放入等候室。',
      th: '] ดูการ์ด {1} ใบ แต่ไม่มีใบที่เลือกได้ นำไปไว้ในห้องรอ',
      pt: '] olhou {1} carta(s); nenhuma podia ser escolhida. Foram para a Sala de Espera.',
      fr: '] a regardé {1} carte(s) ; aucune ne pouvait être choisie. Elles sont allées dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] this card is no longer in the Waiting Room\.$/, {
      ja: '] このカードはもう控え室にない。', es: '] esta carta ya no está en la Sala de espera.', ko: '] 이 카드는 더 이상 대기실에 없다.',
      zh: '] 这张卡已不在等候室。', th: '] การ์ดใบนี้ไม่อยู่ในห้องรอแล้ว', pt: '] esta carta não está mais na Sala de Espera.',
      fr: '] cette carte n\'est plus dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put this Member into Wait\.$/, {
      ja: '] このメンバーをウェイトにした。', es: '] puso a este Miembro en Wait.', ko: '] 이 멤버를 Wait로 만들었다.',
      zh: '] 将该成员置于等待状态。', th: '] ทำให้สมาชิกคนนี้เป็น Wait', pt: '] colocou este Membro em Wait.', fr: '] a mis ce Membre en Wait.',
    }),
    bp8LogRow(/\] fewer than (\d+) matching Member cards in the Waiting Room\.$/, {
      ja: '] 控え室の条件に合うメンバーカードが{1}枚未満。', es: '] hay menos de {1} cartas de Miembro válidas en la Sala de espera.',
      ko: '] 대기실에 조건에 맞는 멤버 카드가 {1}장 미만이다.', zh: '] 等候室中符合条件的成员卡少于{1}张。',
      th: '] การ์ดสมาชิกที่ตรงเงื่อนไขในห้องรอน้อยกว่า {1} ใบ', pt: '] há menos de {1} cartas Membro válidas na Sala de Espera.',
      fr: '] moins de {1} cartes Membre valides dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] no Live card with (\w+ heart) in its Required Hearts in the Waiting Room\.$/, {
      ja: '] 控え室に必要ハートに{H1}を含むライブカードがない。', es: '] no hay cartas Live con {H1} en sus Corazones requeridos en la Sala de espera.',
      ko: '] 대기실에 필요 하트에 {H1}를 포함하는 라이브 카드가 없다.', zh: '] 等候室中没有所需心形含有{H1}的Live卡。',
      th: '] ไม่มีการ์ด Live ที่มี{H1}ในหัวใจที่ต้องการอยู่ในห้องรอ', pt: '] não há carta Live com {H1} no Requisito de Corações na Sala de Espera.',
      fr: '] aucune carte Live avec {H1} dans ses Cœurs requis dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put this card from the Waiting Room on the bottom of the deck\.$/, {
      ja: '] このカードを控え室からデッキの一番下に置いた。', es: '] colocó esta carta de la Sala de espera en la parte inferior del mazo.',
      ko: '] 이 카드를 대기실에서 덱 맨 아래에 놓았다.', zh: '] 将这张卡从等候室放置到牌组底部。',
      th: '] วางการ์ดใบนี้จากห้องรอไว้ที่ด้านล่างสุดของเด็ค', pt: '] colocou esta carta da Sala de Espera no fundo do deck.',
      fr: '] a placé cette carte de la Salle d\'attente en dessous du deck.',
    }),
    bp8LogRow(/\] put this card from hand into the Waiting Room\.$/, {
      ja: '] このカードを手札から控え室に置いた。', es: '] colocó esta carta de la mano en la Sala de espera.',
      ko: '] 이 카드를 패에서 대기실에 놓았다.', zh: '] 将这张卡从手牌放入等候室。', th: '] นำการ์ดใบนี้จากมือไปไว้ในห้องรอ',
      pt: '] colocou esta carta da mão na Sala de Espera.', fr: '] a placé cette carte de la main dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put this card on the bottom of the deck\.$/, {
      ja: '] このカードをデッキの一番下に置いた。', es: '] colocó esta carta en la parte inferior del mazo.',
      ko: '] 이 카드를 덱 맨 아래에 놓았다.', zh: '] 将这张卡放置到牌组底部。', th: '] วางการ์ดใบนี้ไว้ที่ด้านล่างสุดของเด็ค',
      pt: '] colocou esta carta no fundo do deck.', fr: '] a placé cette carte en dessous du deck.',
    }),
    bp8LogRow(/\] kept this card in the Waiting Room\.$/, {
      ja: '] このカードを控え室に残した。', es: '] dejó esta carta en la Sala de espera.', ko: '] 이 카드를 대기실에 남겼다.',
      zh: '] 将这张卡留在等候室。', th: '] เก็บการ์ดใบนี้ไว้ในห้องรอ', pt: '] manteve esta carta na Sala de Espera.',
      fr: '] a laissé cette carte dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] revealed this card from hand and put it on the bottom of the deck\.$/, {
      ja: '] このカードを手札から公開し、デッキの一番下に置いた。', es: '] reveló esta carta de la mano y la colocó en la parte inferior del mazo.',
      ko: '] 이 카드를 패에서 공개하여 덱 맨 아래에 놓았다.', zh: '] 从手牌公开这张卡并放置到牌组底部。',
      th: '] เปิดเผยการ์ดใบนี้จากมือแล้ววางไว้ที่ด้านล่างสุดของเด็ค', pt: '] revelou esta carta da mão e a colocou no fundo do deck.',
      fr: '] a révélé cette carte de la main et l\'a placée en dessous du deck.',
    }),
    bp8LogRow(/\] returned this card to hand\.$/, {
      ja: '] このカードを手札に戻した。', es: '] devolvió esta carta a la mano.', ko: '] 이 카드를 패로 되돌렸다.',
      zh: '] 将这张卡返回手牌。', th: '] นำการ์ดใบนี้กลับขึ้นมือ', pt: '] devolveu esta carta à mão.', fr: '] a renvoyé cette carte dans la main.',
    }),
    bp8LogRow(/\] no matching card to add\.$/, {
      ja: '] 加えられるカードがない。', es: '] no hay ninguna carta válida que añadir.', ko: '] 추가할 수 있는 카드가 없다.',
      zh: '] 没有可加入的卡。', th: '] ไม่มีการ์ดที่ตรงเงื่อนไขให้เพิ่ม', pt: '] não há carta válida para adicionar.',
      fr: '] aucune carte valide à ajouter.',
    }),
    bp8LogRow(/\] no matching card in the Waiting Room\.$/, {
      ja: '] 控え室に条件に合うカードがない。', es: '] no hay ninguna carta válida en la Sala de espera.', ko: '] 대기실에 조건에 맞는 카드가 없다.',
      zh: '] 等候室中没有符合条件的卡。', th: '] ไม่มีการ์ดที่ตรงเงื่อนไขในห้องรอ', pt: '] não há carta válida na Sala de Espera.',
      fr: '] aucune carte valide dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] no card to put into the Waiting Room\.$/, {
      ja: '] 控え室に置くカードがない。', es: '] no hay ninguna carta que colocar en la Sala de espera.', ko: '] 대기실에 놓을 카드가 없다.',
      zh: '] 没有可放入等候室的卡。', th: '] ไม่มีการ์ดที่จะนำไปไว้ในห้องรอ', pt: '] não há carta para colocar na Sala de Espera.',
      fr: '] aucune carte à placer dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] no cards in the Waiting Room\.$/, {
      ja: '] 控え室にカードがない。', es: '] no hay cartas en la Sala de espera.', ko: '] 대기실에 카드가 없다.', zh: '] 等候室中没有卡。',
      th: '] ไม่มีการ์ดในห้องรอ', pt: '] não há cartas na Sala de Espera.', fr: '] aucune carte dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] no Member card in hand\.$/, {
      ja: '] 手札にメンバーカードがない。', es: '] no hay cartas de Miembro en la mano.', ko: '] 패에 멤버 카드가 없다.', zh: '] 手牌中没有成员卡。',
      th: '] ไม่มีการ์ดสมาชิกในมือ', pt: '] não há cartas Membro na mão.', fr: '] aucune carte Membre en main.',
    }),
    bp8LogRow(/\] no Energy to place\.$/, {
      ja: '] 置けるエネルギーがない。', es: '] no hay Energía que colocar.', ko: '] 놓을 에너지가 없다.', zh: '] 没有可放置的能量。',
      th: '] ไม่มีพลังงานให้วาง', pt: '] não há Energia para colocar.', fr: '] aucune Énergie à placer.',
    }),
    bp8LogRow(/\] no matching Member in Wait on the Stage\.$/, {
      ja: '] ステージにウェイト状態の条件に合うメンバーがいない。', es: '] no hay ningún Miembro válido en Wait en el Escenario.',
      ko: '] 스테이지에 Wait 상태인 조건에 맞는 멤버가 없다.', zh: '] 舞台上没有处于等待状态的符合条件的成员。',
      th: '] ไม่มีสมาชิกที่ตรงเงื่อนไขในสถานะ Wait บนเวที', pt: '] não há Membro válido em Wait no Palco.',
      fr: '] aucun Membre valide en Wait sur la Scène.',
    }),
    bp8LogRow(/\] no matching Member on the Stage\.$/, {
      ja: '] ステージに条件に合うメンバーがいない。', es: '] no hay ningún Miembro válido en el Escenario.', ko: '] 스테이지에 조건에 맞는 멤버가 없다.',
      zh: '] 舞台上没有符合条件的成员。', th: '] ไม่มีสมาชิกที่ตรงเงื่อนไขบนเวที', pt: '] não há Membro válido no Palco.',
      fr: '] aucun Membre valide sur la Scène.',
    }),
    bp8LogRow(/\] no (.+?) Member with Energy under it; no hearts gained\.$/, {
      ja: '] 下にエネルギーがある{G1}のメンバーがいない。ハートは得られない。',
      es: '] no hay ningún Miembro de {G1} con Energía debajo; no se gana ningún corazón.',
      ko: '] 아래에 에너지가 있는 {G1} 멤버가 없다. 하트를 얻지 못한다.', zh: '] 没有下方有能量的{G1}成员；未获得心形。',
      th: '] ไม่มีสมาชิก {G1} ที่มีพลังงานอยู่ด้านล่าง ไม่ได้รับหัวใจ', pt: '] não há Membro {G1} com Energia debaixo; nenhum coração ganho.',
      fr: '] aucun Membre {G1} avec de l\'Énergie dessous ; aucun cœur gagné.',
    }),
    bp8LogRow(/\] no (.+?) Member on the Stage; no Wait\.$/, {
      ja: '] ステージに{G1}のメンバーがいない。ウェイトにしない。', es: '] no hay ningún Miembro de {G1} en el Escenario; no se pone a nadie en Wait.',
      ko: '] 스테이지에 {G1} 멤버가 없다. Wait로 만들지 않는다.', zh: '] 舞台上没有{G1}成员；不置于等待状态。',
      th: '] ไม่มีสมาชิก {G1} บนเวที ไม่ทำให้เป็น Wait', pt: '] não há Membro {G1} no Palco; ninguém é colocado em Wait.',
      fr: '] aucun Membre {G1} sur la Scène ; personne n\'est mis en Wait.',
    }),
    bp8LogRow(/\] no (.+?) Member on the Stage\.$/, {
      ja: '] ステージに{G1}のメンバーがいない。', es: '] no hay ningún Miembro de {G1} en el Escenario.', ko: '] 스테이지에 {G1} 멤버가 없다.',
      zh: '] 舞台上没有{G1}成员。', th: '] ไม่มีสมาชิก {G1} บนเวที', pt: '] não há Membro {G1} no Palco.', fr: '] aucun Membre {G1} sur la Scène.',
    }),
    bp8LogRow(/\] fewer than (\d+) (.+?) Members on the Stage; no heart gained\.$/, {
      ja: '] ステージの{G2}のメンバーが{1}人未満。ハートは得られない。',
      es: '] hay menos de {1} Miembros de {G2} en el Escenario; no se gana ningún corazón.',
      ko: '] 스테이지의 {G2} 멤버가 {1}명 미만이다. 하트를 얻지 못한다.', zh: '] 舞台上的{G2}成员少于{1}名；未获得心形。',
      th: '] สมาชิก {G2} บนเวทีน้อยกว่า {1} คน ไม่ได้รับหัวใจ', pt: '] há menos de {1} Membros {G2} no Palco; nenhum coração ganho.',
      fr: '] moins de {1} Membres {G2} sur la Scène ; aucun cœur gagné.',
    }),
    bp8LogRow(/\] Success Live total score is (\d+) \(needs (\d+)\); no effect\.$/, {
      ja: '] 成功ライブカードのスコア合計は{1}（{2}以上が必要）。効果なし。',
      es: '] la puntuación total de Lives exitosos es {1} (se necesita {2}); sin efecto.',
      ko: '] 성공 라이브 카드의 스코어 합계는 {1} ({2} 이상 필요). 효과 없음.', zh: '] 成功Live的分数合计为{1}（需要{2}）；无效果。',
      th: '] คะแนนรวมของ Live สำเร็จคือ {1} (ต้องการ {2}) ไม่มีผล', pt: '] a pontuação total das Lives Bem-Sucedidas é {1} (precisa de {2}); sem efeito.',
      fr: '] le score total des Lives réussis est de {1} (il faut {2}) ; aucun effet.',
    }),
    bp8LogRow(/\] (\d+) Yell card\(s\) with a (\w+) heart Blade heart \(needs (\d+)\)\.$/, {
      ja: '] {C2}のブレードハートを持つエールのカードは{1}枚（{3}枚必要）。',
      es: '] {1} carta(s) de Yell con corazón de Blade {C2} (se necesitan {3}).',
      ko: '] {C2} 블레이드 하트를 가진 Yell 카드 {1}장 ({3}장 필요).', zh: '] 拥有{C2}刀刃心形的Yell卡有{1}张（需要{3}张）。',
      th: '] การ์ด Yell ที่มีหัวใจเบลดสี{C2} {1} ใบ (ต้องการ {3} ใบ)', pt: '] {1} carta(s) de Yell com coração de Blade {C2} (precisa de {3}).',
      fr: '] {1} carte(s) de Yell avec un cœur de Blade {C2} (il en faut {3}).',
    }),
    bp8LogRow(/\] Yell Member cards with cost (\d+) or less and no Blade Hearts have an orange Blade heart until this Live ends\.$/, {
      ja: '] このライブ終了時まで、エールで公開されたコスト{1}以下でブレードハートを持たないメンバーカードはオレンジのブレードハートを持つ。',
      es: '] hasta que termine este Live, las cartas de Miembro de Yell de coste {1} o menos y sin corazones de Blade tienen un corazón de Blade naranja.',
      ko: '] 이 라이브가 끝날 때까지 코스트 {1} 이하이며 블레이드 하트가 없는 Yell 멤버 카드는 오렌지 블레이드 하트를 가진다.',
      zh: '] 直到本场Live结束，费用为{1}以下且没有刀刃心形的Yell成员卡拥有橙色刀刃心形。',
      th: '] จนกว่า Live นี้จะจบ การ์ดสมาชิก Yell ที่มีค่าใช้จ่าย {1} หรือน้อยกว่าและไม่มีหัวใจเบลดจะมีหัวใจเบลดสีส้ม',
      pt: '] até o fim desta Live, as cartas Membro de Yell de custo {1} ou menos e sem corações de Blade têm um coração de Blade laranja.',
      fr: '] jusqu\'à la fin de ce Live, les cartes Membre de Yell de coût {1} ou moins et sans cœurs de Blade ont un cœur de Blade orange.',
    }),
    bp8LogRow(/\] (\d+) Member card\(s\) with no Blade Hearts revealed by Yell: Live total score \+(\d+)\.$/, {
      ja: '] エールで公開されたブレードハートを持たないメンバーカード{1}枚：ライブの合計スコア+{2}。',
      es: '] {1} carta(s) de Miembro sin corazones de Blade reveladas por Yell: puntuación total del Live +{2}.',
      ko: '] Yell로 공개된 블레이드 하트가 없는 멤버 카드 {1}장: 라이브 합계 스코어 +{2}.',
      zh: '] 通过Yell公开的没有刀刃心形的成员卡{1}张：Live合计分数+{2}。',
      th: '] การ์ดสมาชิกที่ไม่มีหัวใจเบลดซึ่งเปิดเผยโดย Yell {1} ใบ: คะแนนรวมของ Live +{2}',
      pt: '] {1} carta(s) Membro sem corações de Blade reveladas por Yell: pontuação total da Live +{2}.',
      fr: '] {1} carte(s) Membre sans cœurs de Blade révélée(s) par Yell : score total du Live +{2}.',
    }),
    bp8LogRow(/\] put (\d+) Energy under this Member\.$/, {
      ja: '] このメンバーの下にエネルギー{1}枚を置いた。', es: '] colocó {1} Energía debajo de este Miembro.',
      ko: '] 이 멤버의 아래에 에너지 {1}장을 놓았다.', zh: '] 在该成员下方放置了{1}张能量。', th: '] วางพลังงาน {1} ใบไว้ใต้สมาชิกคนนี้',
      pt: '] colocou {1} Energia debaixo deste Membro.', fr: '] a placé {1} Énergie sous ce Membre.',
    }),
    bp8LogRow(/\] put 1 Energy from under (.+) into the Energy storage in Wait\.$/, {
      ja: '] {1}の下のエネルギー1枚をウェイト状態でエネルギー置き場に置いた。',
      es: '] colocó 1 Energía de debajo de {1} en la zona de Energía en estado Wait.',
      ko: '] {1}의 아래에 있는 에너지 1장을 Wait 상태로 에너지 영역에 놓았다.', zh: '] 将{1}下方的1张能量以等待状态放置到能量区。',
      th: '] นำพลังงาน 1 ใบจากใต้ {1} ไปวางในพื้นที่พลังงานในสถานะ Wait', pt: '] colocou 1 Energia de debaixo de {1} na zona de Energia em estado Wait.',
      fr: '] a placé 1 Énergie se trouvant sous {1} dans la zone d\'Énergie en état Wait.',
    }),
    bp8LogRow(/\] put 1 Energy under (.+)\.$/, {
      ja: '] {1}の下にエネルギー1枚を置いた。', es: '] colocó 1 Energía debajo de {1}.', ko: '] {1}의 아래에 에너지 1장을 놓았다.',
      zh: '] 在{1}下方放置了1张能量。', th: '] วางพลังงาน 1 ใบไว้ใต้ {1}', pt: '] colocou 1 Energia debaixo de {1}.', fr: '] a placé 1 Énergie sous {1}.',
    }),
    bp8LogRow(/\] drew (\d+) card\(s\)\.$/, {
      ja: '] {1}枚引いた。', es: '] robó {1} carta(s).', ko: '] {1}장 드로우했다.', zh: '] 抽了{1}张卡。', th: '] จั่วการ์ด {1} ใบ',
      pt: '] comprou {1} carta(s).', fr: '] a pioché {1} carte(s).',
    }),
    bp8LogRow(/ drew 1 card \(\[(.+)\]\)\.$/, {
      ja: 'がカードを1枚引いた（[{1}]）。', es: ' robó 1 carta ([{1}]).', ko: '이(가) 카드 1장을 드로우했다 ([{1}]).',
      zh: '抽了1张卡（[{1}]）。', th: ' จั่วการ์ด 1 ใบ ([{1}])', pt: ' comprou 1 carta ([{1}]).', fr: ' a pioché 1 carte ([{1}]).',
    }),
    bp8LogRow(/\] put (.+) into the Waiting Room \(not a Member card\)\.$/, {
      ja: '] {1}を控え室に置いた（メンバーカードではない）。', es: '] colocó {1} en la Sala de espera (no es una carta de Miembro).',
      ko: '] {1}을(를) 대기실에 놓았다 (멤버 카드가 아님).', zh: '] 将{1}放入等候室（不是成员卡）。',
      th: '] นำ {1} ไปไว้ในห้องรอ (ไม่ใช่การ์ดสมาชิก)', pt: '] colocou {1} na Sala de Espera (não é uma carta Membro).',
      fr: '] a placé {1} dans la Salle d\'attente (ce n\'est pas une carte Membre).',
    }),
    bp8LogRow(/\] put (.+) into the Waiting Room; its heart colors are not all on your Stage\.$/, {
      ja: '] {1}を控え室に置いた。そのハートの色はすべてはステージにない。',
      es: '] colocó {1} en la Sala de espera; no todos sus colores de corazón están en tu Escenario.',
      ko: '] {1}을(를) 대기실에 놓았다. 그 하트의 색이 모두 스테이지에 있지는 않다.', zh: '] 将{1}放入等候室；其心形颜色并非全部在你的舞台上。',
      th: '] นำ {1} ไปไว้ในห้องรอ สีหัวใจของการ์ดนั้นไม่ได้อยู่บนเวทีครบทุกสี',
      pt: '] colocou {1} na Sala de Espera; nem todas as suas cores de coração estão no seu Palco.',
      fr: '] a placé {1} dans la Salle d\'attente ; toutes ses couleurs de cœur ne sont pas sur votre Scène.',
    }),
    bp8LogRow(/\] put (.+) into the Waiting Room: required hearts reduced by (\d+) \(one per shared color\)\.$/, {
      ja: '] {1}を控え室に置いた：必要ハートを{2}減らす（共通する色1つにつき1）。',
      es: '] colocó {1} en la Sala de espera: Corazones requeridos reducidos en {2} (uno por color compartido).',
      ko: '] {1}을(를) 대기실에 놓았다: 필요 하트를 {2} 줄인다 (공통 색 1개당 1).', zh: '] 将{1}放入等候室：所需心形减少{2}（每种相同颜色1个）。',
      th: '] นำ {1} ไปไว้ในห้องรอ: ลดหัวใจที่ต้องการลง {2} (สีที่ตรงกันสีละ 1)',
      pt: '] colocou {1} na Sala de Espera: Requisito de Corações reduzido em {2} (um por cor em comum).',
      fr: '] a placé {1} dans la Salle d\'attente : Cœurs requis réduits de {2} (un par couleur commune).',
    }),
    bp8LogRow(/\] put (.+) from the deck bottom into the Waiting Room\.$/, {
      ja: '] デッキの一番下の{1}を控え室に置いた。', es: '] colocó {1} de la parte inferior del mazo en la Sala de espera.',
      ko: '] 덱 맨 아래의 {1}을(를) 대기실에 놓았다.', zh: '] 将牌组底部的{1}放入等候室。', th: '] นำ {1} จากด้านล่างสุดของเด็คไปไว้ในห้องรอ',
      pt: '] colocou {1} do fundo do deck na Sala de Espera.', fr: '] a placé {1} du dessous du deck dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] put (.+) from the Waiting Room on top of the deck\.$/, {
      ja: '] {1}を控え室からデッキの一番上に置いた。', es: '] colocó {1} de la Sala de espera en la parte superior del mazo.',
      ko: '] {1}을(를) 대기실에서 덱 맨 위에 놓았다.', zh: '] 将{1}从等候室放置到牌组顶。', th: '] วาง {1} จากห้องรอไว้ที่ด้านบนสุดของเด็ค',
      pt: '] colocou {1} da Sala de Espera no topo do deck.', fr: '] a placé {1} de la Salle d\'attente au-dessus du deck.',
    }),
    bp8LogRow(/\] put (.+) from Live storage on top of the deck\.$/, {
      ja: '] {1}をライブカード置き場からデッキの一番上に置いた。', es: '] colocó {1} de la zona de Lives en la parte superior del mazo.',
      ko: '] {1}을(를) 라이브 카드 영역에서 덱 맨 위에 놓았다.', zh: '] 将{1}从Live区放置到牌组顶。', th: '] วาง {1} จากพื้นที่ Live ไว้ที่ด้านบนสุดของเด็ค',
      pt: '] colocou {1} da zona de Lives no topo do deck.', fr: '] a placé {1} de la zone de Lives au-dessus du deck.',
    }),
    bp8LogRow(/\] put (.+) from hand under this Member\.$/, {
      ja: '] {1}を手札からこのメンバーの下に置いた。', es: '] colocó {1} de la mano debajo de este Miembro.',
      ko: '] {1}을(를) 패에서 이 멤버의 아래에 놓았다.', zh: '] 将{1}从手牌放置到该成员下方。', th: '] วาง {1} จากมือไว้ใต้สมาชิกคนนี้',
      pt: '] colocou {1} da mão debaixo deste Membro.', fr: '] a placé {1} de la main sous ce Membre.',
    }),
    bp8LogRow(/\] put (.+) on the deck bottom: \+(\d+) Blade until this Live ends\.$/, {
      ja: '] {1}をデッキの一番下に置いた：このライブ終了時までブレード+{2}。',
      es: '] colocó {1} en la parte inferior del mazo: +{2} Blade hasta que termine este Live.',
      ko: '] {1}을(를) 덱 맨 아래에 놓았다: 이 라이브가 끝날 때까지 블레이드 +{2}.', zh: '] 将{1}放置到牌组底部：直到本场Live结束刀刃+{2}。',
      th: '] วาง {1} ไว้ที่ด้านล่างสุดของเด็ค: Blade +{2} จนกว่า Live นี้จะจบ',
      pt: '] colocou {1} no fundo do deck: +{2} Blade até o fim desta Live.',
      fr: '] a placé {1} en dessous du deck : +{2} Blade jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] put (.+) into the Waiting Room\.$/, {
      ja: '] {1}を控え室に置いた。', es: '] colocó {1} en la Sala de espera.', ko: '] {1}을(를) 대기실에 놓았다.', zh: '] 将{1}放入等候室。',
      th: '] นำ {1} ไปไว้ในห้องรอ', pt: '] colocou {1} na Sala de Espera.', fr: '] a placé {1} dans la Salle d\'attente.',
    }),
    bp8LogRow(/\] revealed (.+) and put it under this Member\.$/, {
      ja: '] {1}を公開し、このメンバーの下に置いた。', es: '] reveló {1} y lo colocó debajo de este Miembro.',
      ko: '] {1}을(를) 공개하여 이 멤버의 아래에 놓았다.', zh: '] 公开{1}并放置到该成员下方。', th: '] เปิดเผย {1} แล้ววางไว้ใต้สมาชิกคนนี้',
      pt: '] revelou {1} e o colocou debaixo deste Membro.', fr: '] a révélé {1} et l\'a placé sous ce Membre.',
    }),
    bp8LogRow(/\] revealed (.+) and put it on the bottom of the deck\.$/, {
      ja: '] {1}を公開し、デッキの一番下に置いた。', es: '] reveló {1} y lo colocó en la parte inferior del mazo.',
      ko: '] {1}을(를) 공개하여 덱 맨 아래에 놓았다.', zh: '] 公开{1}并放置到牌组底部。', th: '] เปิดเผย {1} แล้ววางไว้ที่ด้านล่างสุดของเด็ค',
      pt: '] revelou {1} e o colocou no fundo do deck.', fr: '] a révélé {1} et l\'a placé en dessous du deck.',
    }),
    bp8LogRow(/\] revealed (.+) and put it on top of the deck\.$/, {
      ja: '] {1}を公開し、デッキの一番上に置いた。', es: '] reveló {1} y lo colocó en la parte superior del mazo.',
      ko: '] {1}을(를) 공개하여 덱 맨 위에 놓았다.', zh: '] 公开{1}并放置到牌组顶。', th: '] เปิดเผย {1} แล้ววางไว้ที่ด้านบนสุดของเด็ค',
      pt: '] revelou {1} e o colocou no topo do deck.', fr: '] a révélé {1} et l\'a placé au-dessus du deck.',
    }),
    bp8LogRow(/\] added (.+) from the Waiting Room to hand\.$/, {
      ja: '] {1}を控え室から手札に加えた。', es: '] añadió {1} de la Sala de espera a la mano.', ko: '] {1}을(를) 대기실에서 패에 추가했다.',
      zh: '] 将{1}从等候室加入手牌。', th: '] เพิ่ม {1} จากห้องรอขึ้นมือ', pt: '] adicionou {1} da Sala de Espera à mão.',
      fr: '] a ajouté {1} de la Salle d\'attente à la main.',
    }),
    bp8LogRow(/\] added (.+) from Yell to hand\.$/, {
      ja: '] エールから{1}を手札に加えた。', es: '] añadió {1} del Yell a la mano.', ko: '] Yell에서 {1}을(를) 패에 추가했다.',
      zh: '] 从Yell将{1}加入手牌。', th: '] เพิ่ม {1} จาก Yell ขึ้นมือ', pt: '] adicionou {1} do Yell à mão.', fr: '] a ajouté {1} du Yell à la main.',
    }),
    bp8LogRow(/\] added (.+) to hand\.$/, {
      ja: '] {1}を手札に加えた。', es: '] añadió {1} a la mano.', ko: '] {1}을(를) 패에 추가했다.', zh: '] 将{1}加入手牌。',
      th: '] เพิ่ม {1} ขึ้นมือ', pt: '] adicionou {1} à mão.', fr: '] a ajouté {1} à la main.',
    }),
    bp8LogRow(/\] returned (.+) to hand\.$/, {
      ja: '] {1}を手札に戻した。', es: '] devolvió {1} a la mano.', ko: '] {1}을(를) 패로 되돌렸다.', zh: '] 将{1}返回手牌。',
      th: '] นำ {1} กลับขึ้นมือ', pt: '] devolveu {1} à mão.', fr: '] a renvoyé {1} dans la main.',
    }),
    bp8LogRow(/\] did not put the cards on the deck bottom\.$/, {
      ja: '] カードをデッキの一番下に置かなかった。', es: '] no colocó las cartas en la parte inferior del mazo.',
      ko: '] 카드를 덱 맨 아래에 놓지 않았다.', zh: '] 没有将卡放置到牌组底部。', th: '] ไม่ได้วางการ์ดไว้ที่ด้านล่างสุดของเด็ค',
      pt: '] não colocou as cartas no fundo do deck.', fr: '] n\'a pas placé les cartes en dessous du deck.',
    }),
    bp8LogRow(/\] lost all surplus hearts\.$/, {
      ja: '] 余剰ハートをすべて失った。', es: '] perdió todos los corazones sobrantes.', ko: '] 잉여 하트를 모두 잃었다.', zh: '] 失去了所有剩余心形。',
      th: '] เสียหัวใจส่วนเกินทั้งหมด', pt: '] perdeu todos os corações excedentes.', fr: '] a perdu tous les cœurs excédentaires.',
    }),
    bp8LogRow(/\] no single Member has the most hearts; no effect\.$/, {
      ja: '] 最も多くハートを持つメンバーが1人に決まらない。効果なし。', es: '] ningún Miembro tiene por sí solo la mayor cantidad de corazones; sin efecto.',
      ko: '] 가장 많은 하트를 가진 멤버가 1명이 아니다. 효과 없음.', zh: '] 没有唯一拥有最多心形的成员；无效果。',
      th: '] ไม่มีสมาชิกคนเดียวที่มีหัวใจมากที่สุด ไม่มีผล', pt: '] nenhum Membro sozinho tem mais corações; sem efeito.',
      fr: '] aucun Membre n\'a seul le plus de cœurs ; aucun effet.',
    }),
    bp8LogRow(/\] (.+) has the most hearts \((\d+)\): its owner's Live total score \+(\d+)\.$/, {
      ja: '] {1}が最も多くのハートを持つ（{2}）：その持ち主のライブの合計スコア+{3}。',
      es: '] {1} tiene la mayor cantidad de corazones ({2}): puntuación total del Live de su dueño +{3}.',
      ko: '] {1}이(가) 가장 많은 하트를 가졌다 ({2}): 그 주인의 라이브 합계 스코어 +{3}.',
      zh: '] {1}拥有最多心形（{2}）：其持有者的Live合计分数+{3}。',
      th: '] {1} มีหัวใจมากที่สุด ({2}): คะแนนรวมของ Live ของเจ้าของ +{3}',
      pt: '] {1} tem mais corações ({2}): pontuação total da Live do dono +{3}.',
      fr: '] {1} a le plus de cœurs ({2}) : score total du Live de son propriétaire +{3}.',
    }),
    bp8LogRow(/\] all were (.+?) cards: activated (\d+) Energy\.$/, {
      ja: '] すべて{G1}のカードだった：エネルギー{2}枚をアクティブにした。', es: '] todas eran cartas de {G1}: activó {2} Energía.',
      ko: '] 모두 {G1} 카드였다: 에너지 {2}장을 액티브로 만들었다.', zh: '] 全部是{G1}的卡：将{2}张能量变为活跃状态。',
      th: '] ทั้งหมดเป็นการ์ด {G1}: ทำให้พลังงาน {2} ใบเป็น Active', pt: '] todas eram cartas {G1}: ativou {2} Energia.',
      fr: '] toutes étaient des cartes {G1} : a activé {2} Énergie.',
    }),
    bp8LogRow(/\] shuffled (\d+) Member card\(s\) from the Waiting Room to the deck bottom \((\d+) (.+?)\)\.$/, {
      ja: '] 控え室のメンバーカード{1}枚をシャッフルしてデッキの一番下に置いた（{G3}は{2}枚）。',
      es: '] barajó {1} carta(s) de Miembro de la Sala de espera y las colocó en la parte inferior del mazo ({2} de {G3}).',
      ko: '] 대기실의 멤버 카드 {1}장을 섞어 덱 맨 아래에 놓았다 ({G3} {2}장).',
      zh: '] 将等候室的{1}张成员卡洗切后放置到牌组底部（{G3}{2}张）。',
      th: '] สับการ์ดสมาชิก {1} ใบจากห้องรอแล้ววางไว้ที่ด้านล่างสุดของเด็ค ({G3} {2} ใบ)',
      pt: '] embaralhou {1} carta(s) Membro da Sala de Espera e as colocou no fundo do deck ({2} {G3}).',
      fr: '] a mélangé {1} carte(s) Membre de la Salle d\'attente et les a placées en dessous du deck ({2} {G3}).',
    }),
    bp8LogRow(/\] paid (\d+) Energy and shuffled (\d+) Member card\(s\) from the Waiting Room to the deck bottom\.$/, {
      ja: '] エネルギーを{1}支払い、控え室のメンバーカード{2}枚をシャッフルしてデッキの一番下に置いた。',
      es: '] pagó {1} Energía y barajó {2} carta(s) de Miembro de la Sala de espera en la parte inferior del mazo.',
      ko: '] 에너지 {1}장을 지불하고 대기실의 멤버 카드 {2}장을 섞어 덱 맨 아래에 놓았다.',
      zh: '] 支付{1}能量，将等候室的{2}张成员卡洗切后放置到牌组底部。',
      th: '] จ่ายพลังงาน {1} แล้วสับการ์ดสมาชิก {2} ใบจากห้องรอไว้ที่ด้านล่างสุดของเด็ค',
      pt: '] pagou {1} Energia e embaralhou {2} carta(s) Membro da Sala de Espera no fundo do deck.',
      fr: '] a payé {1} Énergie et mélangé {2} carte(s) Membre de la Salle d\'attente en dessous du deck.',
    }),
    bp8LogRow(/\] gained hearts until this Live ends\.$/, {
      ja: '] このライブ終了時までハートを得た。', es: '] ganó corazones hasta que termine este Live.', ko: '] 이 라이브가 끝날 때까지 하트를 얻었다.',
      zh: '] 直到本场Live结束获得了心形。', th: '] ได้รับหัวใจจนกว่า Live นี้จะจบ', pt: '] ganhou corações até o fim desta Live.',
      fr: '] a gagné des cœurs jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] gained (\d+) (\w+ heart)\(s\) until this Live ends\.$/, {
      ja: '] このライブ終了時まで{H2}を{1}つ得た。', es: '] ganó {H2} ×{1} hasta que termine este Live.',
      ko: '] 이 라이브가 끝날 때까지 {H2} {1}개를 얻었다.', zh: '] 直到本场Live结束获得了{1}个{H2}。',
      th: '] ได้รับ{H2} {1} ดวงจนกว่า Live นี้จะจบ', pt: '] ganhou {H2} ×{1} até o fim desta Live.',
      fr: '] a gagné {H2} ×{1} jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] gained 1 (\w+ heart) until this Live ends\.$/, {
      ja: '] このライブ終了時まで{H1}を1つ得た。', es: '] ganó 1 {H1} hasta que termine este Live.', ko: '] 이 라이브가 끝날 때까지 {H1} 1개를 얻었다.',
      zh: '] 直到本场Live结束获得了1个{H1}。', th: '] ได้รับ{H1} 1 ดวงจนกว่า Live นี้จะจบ', pt: '] ganhou 1 {H1} até o fim desta Live.',
      fr: '] a gagné 1 {H1} jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] (\w+ heart) is already on your Stage; no heart gained\.$/, {
      ja: '] {H1}はすでにステージにある。ハートは得られない。', es: '] el {H1} ya está en tu Escenario; no se gana ningún corazón.',
      ko: '] {H1}는 이미 스테이지에 있다. 하트를 얻지 못한다.', zh: '] {H1}已在你的舞台上；未获得心形。',
      th: '] มี{H1}อยู่บนเวทีแล้ว ไม่ได้รับหัวใจ', pt: '] o {H1} já está no seu Palco; nenhum coração ganho.',
      fr: '] le {H1} est déjà sur votre Scène ; aucun cœur gagné.',
    }),
    bp8LogRow(/\] Live storage is not 2\+ (.+?) cards; no effect\.$/, {
      ja: '] ライブカード置き場が2枚以上の{G1}のカードではない。効果なし。',
      es: '] la zona de Lives no tiene 2 o más cartas, todas de {G1}; sin efecto.',
      ko: '] 라이브 카드 영역이 2장 이상의 {G1} 카드가 아니다. 효과 없음.', zh: '] Live区不是2张以上的{G1}卡；无效果。',
      th: '] พื้นที่ Live ไม่ได้มีการ์ด {G1} 2 ใบขึ้นไป ไม่มีผล', pt: '] a zona de Lives não tem 2 ou mais cartas, todas {G1}; sem efeito.',
      fr: '] la zone de Lives ne contient pas 2 cartes {G1} ou plus ; aucun effet.',
    }),
    bp8LogRow(/\] Live storage is not empty; no Live card placed\.$/, {
      ja: '] ライブカード置き場が空ではない。ライブカードは置かれない。', es: '] la zona de Lives no está vacía; no se coloca ninguna carta Live.',
      ko: '] 라이브 카드 영역이 비어 있지 않다. 라이브 카드를 놓지 않는다.', zh: '] Live区不为空；不放置Live卡。',
      th: '] พื้นที่ Live ไม่ว่าง ไม่ได้วางการ์ด Live', pt: '] a zona de Lives não está vazia; nenhuma carta Live colocada.',
      fr: '] la zone de Lives n\'est pas vide ; aucune carte Live placée.',
    }),
    bp8LogRow(/\] no matching Live card in Live storage\.$/, {
      ja: '] ライブカード置き場に条件に合うライブカードがない。', es: '] no hay ninguna carta Live válida en la zona de Lives.',
      ko: '] 라이브 카드 영역에 조건에 맞는 라이브 카드가 없다.', zh: '] Live区中没有符合条件的Live卡。',
      th: '] ไม่มีการ์ด Live ที่ตรงเงื่อนไขในพื้นที่ Live', pt: '] não há carta Live válida na zona de Lives.',
      fr: '] aucune carte Live valide dans la zone de Lives.',
    }),
    bp8LogRow(/\] placed a Live card from the Waiting Room face up in Live storage\.$/, {
      ja: '] 控え室のライブカードを表向きでライブカード置き場に置いた。', es: '] colocó boca arriba en la zona de Lives una carta Live de la Sala de espera.',
      ko: '] 대기실의 라이브 카드를 앞면으로 라이브 카드 영역에 놓았다.', zh: '] 将等候室的Live卡以正面朝上放置到Live区。',
      th: '] วางการ์ด Live จากห้องรอแบบหงายหน้าในพื้นที่ Live', pt: '] colocou uma carta Live da Sala de Espera virada para cima na zona de Lives.',
      fr: '] a placé face visible dans la zone de Lives une carte Live de la Salle d\'attente.',
    }),
    bp8LogRow(/\] condition not met \((\d+) cards in deck\)\.$/, {
      ja: '] 条件未達成（デッキ{1}枚）。', es: '] condición no cumplida ({1} cartas en el mazo).', ko: '] 조건 미충족 (덱 {1}장).',
      zh: '] 未满足条件（牌组{1}张）。', th: '] ไม่ตรงเงื่อนไข (การ์ดในเด็ค {1} ใบ)', pt: '] condição não cumprida ({1} cartas no deck).',
      fr: '] condition non remplie ({1} cartes dans le deck).',
    }),
    bp8LogRow(/\] required hearts increased\.$/, {
      ja: '] 必要ハートが増えた。', es: '] los Corazones requeridos aumentaron.', ko: '] 필요 하트가 늘었다.', zh: '] 所需心形增加了。',
      th: '] หัวใจที่ต้องการเพิ่มขึ้น', pt: '] o Requisito de Corações aumentou.', fr: '] les Cœurs requis ont augmenté.',
    }),
    bp8LogRow(/\] activated this Member and drew 1 card\.$/, {
      ja: '] このメンバーをアクティブにし、カードを1枚引いた。', es: '] activó a este Miembro y robó 1 carta.',
      ko: '] 이 멤버를 액티브로 만들고 카드 1장을 드로우했다.', zh: '] 将该成员变为活跃状态并抽了1张卡。',
      th: '] ทำให้สมาชิกคนนี้เป็น Active และจั่วการ์ด 1 ใบ', pt: '] ativou este Membro e comprou 1 carta.', fr: '] a activé ce Membre et pioché 1 carte.',
    }),
    bp8LogRow(/\] activated (.+)\.$/, {
      ja: '] {1}をアクティブにした。', es: '] activó a {1}.', ko: '] {1}을(를) 액티브로 만들었다.', zh: '] 将{1}变为活跃状态。',
      th: '] ทำให้ {1} เป็น Active', pt: '] ativou {1}.', fr: '] a activé {1}.',
    }),
    bp8LogRow(/\] (.+) gains \+(\d+) Blade until this Live ends\.$/, {
      ja: '] {1}はこのライブ終了時までブレード+{2}。', es: '] {1} gana +{2} Blade hasta que termine este Live.',
      ko: '] {1}은(는) 이 라이브가 끝날 때까지 블레이드 +{2}.', zh: '] {1}直到本场Live结束刀刃+{2}。',
      th: '] {1} ได้รับ Blade +{2} จนกว่า Live นี้จะจบ', pt: '] {1} ganha +{2} Blade até o fim desta Live.',
      fr: '] {1} gagne +{2} Blade jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] \+(\d+) Blade until this Live ends\.$/, {
      ja: '] このライブ終了時までブレード+{1}。', es: '] +{1} Blade hasta que termine este Live.', ko: '] 이 라이브가 끝날 때까지 블레이드 +{1}.',
      zh: '] 直到本场Live结束刀刃+{1}。', th: '] Blade +{1} จนกว่า Live นี้จะจบ', pt: '] +{1} Blade até o fim desta Live.',
      fr: '] +{1} Blade jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] (.+) does not lead in hearts, Blade, or cost\.$/, {
      ja: '] {1}はハート・ブレード・コストのいずれでも最多ではない。', es: '] {1} no supera a los demás en corazones, Blade ni coste.',
      ko: '] {1}은(는) 하트, 블레이드, 코스트 어느 것도 가장 많지 않다.', zh: '] {1}在心形、刀刃、费用上都不是最多。',
      th: '] {1} ไม่ได้มากที่สุดทั้งหัวใจ Blade และค่าใช้จ่าย', pt: '] {1} não lidera em corações, Blade nem custo.',
      fr: '] {1} ne domine ni en cœurs, ni en Blade, ni en coût.',
    }),
    bp8LogRow(/\] (.+) gains hearts until this Live ends\.$/, {
      ja: '] {1}はこのライブ終了時までハートを得る。', es: '] {1} gana corazones hasta que termine este Live.',
      ko: '] {1}은(는) 이 라이브가 끝날 때까지 하트를 얻는다.', zh: '] {1}直到本场Live结束获得心形。',
      th: '] {1} ได้รับหัวใจจนกว่า Live นี้จะจบ', pt: '] {1} ganha corações até o fim desta Live.', fr: '] {1} gagne des cœurs jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] (.+)'s ([A-Za-z]+(?: and [A-Za-z]+)*) hearts become (\w+) \((\d+) heart\(s\)\)\.$/, {
      ja: '] {1}の{C2}のハートが{C3}になった（{4}個）。', es: '] los corazones {C2} de {1} se vuelven {C3} ({4} corazón(es)).',
      ko: '] {1}의 {C2} 하트가 {C3}가 되었다 ({4}개).', zh: '] {1}的{C2}心形变为{C3}（{4}个）。',
      th: '] หัวใจสี{C2}ของ {1} กลายเป็นสี{C3} ({4} ดวง)', pt: '] os corações {C2} de {1} se tornam {C3} ({4} coração(ões)).',
      fr: '] les cœurs {C2} de {1} deviennent {C3} ({4} cœur(s)).',
    }),
    bp8LogRow(/\] (.+)'s cost \+(\d+) until this Live ends\.$/, {
      ja: '] {1}のコストはこのライブ終了時まで+{2}。', es: '] el coste de {1} +{2} hasta que termine este Live.',
      ko: '] {1}의 코스트는 이 라이브가 끝날 때까지 +{2}.', zh: '] {1}的费用直到本场Live结束+{2}。',
      th: '] ค่าใช้จ่ายของ {1} +{2} จนกว่า Live นี้จะจบ', pt: '] o custo de {1} +{2} até o fim desta Live.',
      fr: '] le coût de {1} +{2} jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] cost \+(\d+) until this Live ends\.$/, {
      ja: '] このライブ終了時までコスト+{1}。', es: '] coste +{1} hasta que termine este Live.', ko: '] 이 라이브가 끝날 때까지 코스트 +{1}.',
      zh: '] 直到本场Live结束费用+{1}。', th: '] ค่าใช้จ่าย +{1} จนกว่า Live นี้จะจบ', pt: '] custo +{1} até o fim desta Live.',
      fr: '] coût +{1} jusqu\'à la fin de ce Live.',
    }),
    bp8LogRow(/\] cost \+(\d+) \(now (\d+)\)\.$/, {
      ja: '] コスト+{1}（現在{2}）。', es: '] coste +{1} (ahora {2}).', ko: '] 코스트 +{1} (현재 {2}).', zh: '] 费用+{1}（现在为{2}）。',
      th: '] ค่าใช้จ่าย +{1} (ตอนนี้ {2})', pt: '] custo +{1} (agora {2}).', fr: '] coût +{1} (maintenant {2}).',
    }),
    bp8LogRow(/\] Stage cost total is (\d+) \(needs (\d+)\); nothing added\.$/, {
      ja: '] ステージのコスト合計は{1}（{2}以上が必要）。手札に加えない。',
      es: '] el coste total del Escenario es {1} (se necesita {2}); no se añade nada.',
      ko: '] 스테이지 코스트 합계는 {1} ({2} 이상 필요). 추가하지 않는다.', zh: '] 舞台费用合计为{1}（需要{2}）；未加入手牌。',
      th: '] ค่าใช้จ่ายรวมบนเวทีคือ {1} (ต้องการ {2}) ไม่ได้เพิ่มการ์ด', pt: '] o custo total do Palco é {1} (precisa de {2}); nada adicionado.',
      fr: '] le coût total de la Scène est de {1} (il faut {2}) ; rien n\'est ajouté.',
    }),
    bp8LogRow(/\] Stage cost total is (\d+) \(needs (\d+)\)\.$/, {
      ja: '] ステージのコスト合計は{1}（{2}以上が必要）。', es: '] el coste total del Escenario es {1} (se necesita {2}).',
      ko: '] 스테이지 코스트 합계는 {1} ({2} 이상 필요).', zh: '] 舞台费用合计为{1}（需要{2}）。',
      th: '] ค่าใช้จ่ายรวมบนเวทีคือ {1} (ต้องการ {2})', pt: '] o custo total do Palco é {1} (precisa de {2}).',
      fr: '] le coût total de la Scène est de {1} (il faut {2}).',
    }),
    bp8LogRow(/\] (.+) is not a matching Member card; no ability gained\.$/, {
      ja: '] {1}は条件に合うメンバーカードではない。能力は得られない。', es: '] {1} no es una carta de Miembro válida; no se gana ninguna habilidad.',
      ko: '] {1}은(는) 조건에 맞는 멤버 카드가 아니다. 능력을 얻지 못한다.', zh: '] {1}不是符合条件的成员卡；未获得能力。',
      th: '] {1} ไม่ใช่การ์ดสมาชิกที่ตรงเงื่อนไข ไม่ได้รับความสามารถ', pt: '] {1} não é uma carta Membro válida; nenhuma habilidade ganha.',
      fr: '] {1} n\'est pas une carte Membre valide ; aucune capacité gagnée.',
    }),
    bp8LogRow(/\] (.+) has no \[On Enter\] ability\.$/, {
      ja: '] {1}は[On Enter]能力を持っていない。', es: '] {1} no tiene ninguna habilidad [On Enter].', ko: '] {1}은(는) [On Enter] 능력이 없다.',
      zh: '] {1}没有[On Enter]能力。', th: '] {1} ไม่มีความสามารถ [On Enter]', pt: '] {1} não tem habilidade [On Enter].',
      fr: '] {1} n\'a aucune capacité [On Enter].',
    }),
    bp8LogRow(/\] gained an \[On Enter\] ability of (.+) and triggers it\.$/, {
      ja: '] {1}の[On Enter]能力を得て発動した。', es: '] obtuvo una habilidad [On Enter] de {1} y la activa.',
      ko: '] {1}의 [On Enter] 능력을 얻어 발동시켰다.', zh: '] 获得{1}的[On Enter]能力并发动。',
      th: '] ได้รับความสามารถ [On Enter] ของ {1} และใช้ความสามารถนั้น', pt: '] ganhou uma habilidade [On Enter] de {1} e a ativa.',
      fr: '] a gagné une capacité [On Enter] de {1} et la déclenche.',
    }),
    bp8LogRow(/\] put (\d+) Members into Wait \(they do not activate next Active Phase\): required hearts reduced by (\d+)\.$/, {
      ja: '] メンバー{1}人をウェイトにした（次のアクティブフェイズにアクティブにならない）：必要ハートを{2}減らした。',
      es: '] puso {1} Miembros en Wait (no se activan en la próxima Fase activa): Corazones requeridos reducidos en {2}.',
      ko: '] 멤버 {1}명을 Wait로 만들었다 (다음 액티브 페이즈에 액티브가 되지 않음): 필요 하트를 {2} 줄였다.',
      zh: '] 将{1}名成员置于等待状态（下个活跃阶段不会变为活跃）：所需心形减少{2}。',
      th: '] ทำให้สมาชิก {1} คนเป็น Wait (จะไม่เป็น Active ในเฟส Active ครั้งถัดไป): ลดหัวใจที่ต้องการลง {2}',
      pt: '] colocou {1} Membros em Wait (não são ativados na próxima Fase Ativa): Requisito de Corações reduzido em {2}.',
      fr: '] a mis {1} Membres en Wait (ils ne s\'activent pas lors de la prochaine Phase active) : Cœurs requis réduits de {2}.',
    }),
    bp8LogRow(/\] (.+): score \+(\d+), Required Hearts \+(\d+)\.$/, {
      ja: '] {1}：スコア+{2}、必要ハート+{3}。', es: '] {1}: puntuación +{2}, Corazones requeridos +{3}.',
      ko: '] {1}: 스코어 +{2}, 필요 하트 +{3}.', zh: '] {1}：分数+{2}，所需心形+{3}。',
      th: '] {1}: คะแนน +{2} หัวใจที่ต้องการ +{3}', pt: '] {1}: pontuação +{2}, Requisito de Corações +{3}.',
      fr: '] {1} : score +{2}, Cœurs requis +{3}.',
    }),
  ];

  var bp8LogNameSet = null;
  var bp8LogNameSetSrc = null;
  function bp8LogNames(catalog) {
    if (bp8LogNameSet && bp8LogNameSetSrc === catalog) return bp8LogNameSet;
    var set = {};
    var list = [];
    if (Array.isArray(catalog)) list = catalog;
    else if (catalog && Array.isArray(catalog.cards)) list = catalog.cards;
    else if (catalog && typeof catalog === 'object') list = Object.keys(catalog).map(function (k) { return catalog[k]; });
    list.forEach(function (c) {
      if (!c || !/-bp8-/.test(String(c.card_no || ''))) return;
      if (c.name_en) set[c.name_en] = true;
      if (c.name) set[c.name] = true;
    });
    bp8LogNameSet = set;
    bp8LogNameSetSrc = catalog;
    return set;
  }

  /** Only lines whose [source] is a BP08 card, so older sets keep their existing wording. */
  function applyBp8LogRules(msg, loc, catalog) {
    var out = String(msg);
    var names = bp8LogNames(catalog);
    var re = /\[([^\]]+)\]/g;
    var m;
    var hit = false;
    while ((m = re.exec(out))) {
      if (names[m[1]]) { hit = true; break; }
    }
    if (!hit) return out;
    for (var i = 0; i < BP8_LOG_RULES.length; i++) {
      var row = BP8_LOG_RULES[i];
      var tpl = row[1][loc];
      if (!tpl || !row[0].test(out)) continue;
      return out.replace(row[0], tpl);
    }
    return out;
  }

  function applyPromptChoosePatterns(msg, loc) {
    var out = String(msg);
    // BP08 rows are anchored full-string matches, so run them before the older partial rows.
    BP8_PROMPT_PATTERNS.concat(PROMPT_CHOOSE_PATTERNS).forEach(function (row) {
      var tpl = row[1][loc];
      if (!tpl) return;
      out = out.replace(row[0], function () {
        var args = arguments;
        if (typeof tpl === 'function') return tpl.apply(null, args);
        return String(tpl).replace(/\$(\d+)/g, function (_m, n) {
          var idx = Number(n);
          return args[idx] != null ? args[idx] : '';
        });
      });
    });
    return out;
  }

  var PROMPT_QUESTION_RULES_ES = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      'Pon 1 carta de tu mano en la Sala de espera: mira las $1 cartas superiores de tu mazo, añade 1 a tu mano y pon el resto en la Sala de espera?'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      'Pon 1 carta de tu mano en la Sala de espera: añade 1 $1 de tu Sala de espera a tu mano.'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, 'Pon 1 carta de tu mano en la Sala de espera: añade $1 Energía.'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member' ? (plural ? 'cartas de Miembro' : 'carta de Miembro') :
          kind === 'Live' ? (plural ? 'cartas Live' : 'carta Live') : (plural ? 'cartas' : 'carta');
        return 'Elige ' + (upTo ? 'hasta ' : '') + count + ' ' + type + ' de tu Sala de espera y añádela(s) a tu mano.';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      'Elige una carta de tu Sala de espera para añadirla a tu mano.'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      'Elige $1 carta(s) $2 de tu Sala de espera y añádela(s) a tu mano.'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member ' ? (plural ? 'cartas de Miembro' : 'carta de Miembro') :
          kind === 'Live ' ? (plural ? 'cartas Live' : 'carta Live') : (plural ? 'cartas' : 'carta');
        return 'Elige ' + (upTo ? 'hasta ' : '') + count + ' ' + type + ' de tu Sala de espera y añádela(s) a tu mano.';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      'Elige 1 carta de tu Sala de espera para añadirla a tu mano; el resto va a la Sala de espera.'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'Elige 1 carta revelada por Yell para añadirla a tu mano.'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, 'Elige hasta $1 Miembro(s) en tu Escenario.'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, 'Elige $1 carta(s) de tu mano para ponerla(s) en la Sala de espera.'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, 'Descarta $1 carta(s) de tu mano.'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, 'Mira las $1 cartas superiores de tu mazo.'],
    [/^Choose (?:an effect|one effect|one):?$/, 'Elige un efecto.'],
    [/^Choose a heart color\.?$/, 'Elige un color de corazón.'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, 'Elígete a ti o a tu oponente.'],
    [/^Choose a Live card for Success Live\.?$/, 'Elige una carta Live para el Live exitoso.'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, 'Elige 1 carta para añadirla a tu mano; el resto va a la Sala de espera.'],
    [/^Ask your opponent: "(.+)"$/, 'Pregunta a tu oponente: «$1»'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, '¿Pones 1 carta de tu mano en la Sala de espera?'],
    [/^Use optional Live Start effect\?$/, '¿Usar este efecto de Inicio de Live?'],
    [/^Use optional effect\?$/, '¿Usar este efecto?'],
  ];

  var PROMPT_QUESTION_RULES_PT = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      'Coloque 1 carta da sua mão na Sala de Espera: olhar as $1 cartas do topo de seu deck, adicionar 1 a sua mão e colocar o restante na Sala de Espera?'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      'Coloque 1 carta da sua mão na Sala de Espera: adicione 1 $1 de sua Sala de Espera à sua mão.'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, 'Coloque 1 carta da sua mão na Sala de Espera: adicione $1 Energia.'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member' ? (plural ? 'cartas Membro' : 'carta Membro') :
          kind === 'Live' ? (plural ? 'cartas Live' : 'carta Live') : (plural ? 'cartas' : 'carta');
        return 'Escolha ' + (upTo ? 'até ' : '') + count + ' ' + type + ' de sua Sala de Espera e adicione-as a sua mão.';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      'Escolha uma carta da sua Sala de Espera para adicionar à sua mão.'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      'Escolha $1 carta(s) $2 da sua Sala de Espera e adicione-as à sua mão.'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member ' ? (plural ? 'cartas Membro' : 'carta Membro') :
          kind === 'Live ' ? (plural ? 'cartas Live' : 'carta Live') : (plural ? 'cartas' : 'carta');
        return 'Escolha ' + (upTo ? 'até ' : '') + count + ' ' + type + ' da sua Sala de Espera e adicione-as à sua mão.';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      'Escolha 1 carta da sua Sala de Espera para adicionar à sua mão; o restante irá para a Sala de Espera.'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'Escolha 1 carta revelada pelo Grito para adicionar à sua mão.'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, 'Escolha até $1 Membro(s) no seu Palco.'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, 'Escolha $1 carta(s) da sua mão para colocar na Sala de Espera.'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, 'Descarte $1 carta(s) da sua mão.'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, 'Olhe as $1 cartas do topo do seu deck.'],
    [/^Choose (?:an effect|one effect|one):?$/, 'Escolha um efeito.'],
    [/^Choose a heart color\.?$/, 'Escolha uma cor de coração.'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, 'Escolha você mesmo ou seu adversário.'],
    [/^Choose a Live card for Success Live\.?$/, 'Escolha uma carta Live para colocar na Zona de Lives Bem-Sucedidas.'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, 'Escolha 1 carta para adicionar à sua mão; o restante irá para a Sala de Espera.'],
    [/^Ask your opponent: "(.+)"$/, 'Pergunte ao seu adversário: "$1"'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, 'Colocar 1 carta da sua mão na Sala de Espera?'],
    [/^Use optional Live Start effect\?$/, 'Usar este efeito de Início de Live?'],
    [/^Use optional effect\?$/, 'Usar este efeito?'],
  ];

  var PROMPT_QUESTION_RULES_FR = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      'Placez 1 carte de votre main dans la Salle d\'attente : regardez les $1 cartes du dessus de votre deck, ajoutez-en 1 à votre main et placez le reste dans la Salle d\'attente ?'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      'Placez 1 carte de votre main dans la Salle d\'attente : ajoutez 1 $1 de votre Salle d\'attente à votre main.'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, 'Placez 1 carte de votre main dans la Salle d\'attente : ajoutez $1 Énergie.'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member' ? (plural ? 'cartes Membre' : 'carte Membre') :
          kind === 'Live' ? (plural ? 'cartes Live' : 'carte Live') : (plural ? 'cartes' : 'carte');
        return 'Choisissez ' + (upTo ? "jusqu'à " : '') + count + ' ' + type + ' de votre Salle d\'attente et ajoutez-les à votre main.';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      'Choisissez une carte de votre Salle d\'attente à ajouter à votre main.'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      'Choisissez $1 carte(s) $2 de votre Salle d\'attente et ajoutez-les à votre main.'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var plural = count !== '1';
        var type = kind === 'Member ' ? (plural ? 'cartes Membre' : 'carte Membre') :
          kind === 'Live ' ? (plural ? 'cartes Live' : 'carte Live') : (plural ? 'cartes' : 'carte');
        return 'Choisissez ' + (upTo ? "jusqu'à " : '') + count + ' ' + type + ' de votre Salle d\'attente et ajoutez-les à votre main.';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      'Choisissez 1 carte de votre Salle d\'attente à ajouter à votre main ; le reste ira en Salle d\'attente.'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'Choisissez 1 carte révélée par Yell à ajouter à votre main.'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, 'Choisissez jusqu\'à $1 Membre(s) sur votre Scène.'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, 'Choisissez $1 carte(s) de votre main à placer en Salle d\'attente.'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, 'Défaussez $1 carte(s) de votre main.'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, 'Regardez les $1 cartes du dessus de votre deck.'],
    [/^Choose (?:an effect|one effect|one):?$/, 'Choisissez un effet.'],
    [/^Choose a heart color\.?$/, 'Choisissez une couleur de cœur.'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, 'Choisissez vous-même ou votre adversaire.'],
    [/^Choose a Live card for Success Live\.?$/, 'Choisissez une carte Live pour la zone de Lives réussies.'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, 'Choisissez 1 carte à ajouter à votre main ; le reste ira en Salle d\'attente.'],
    [/^Ask your opponent: "(.+)"$/, 'Demandez à votre adversaire : "$1"'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, 'Placer 1 carte de votre main en Salle d\'attente ?'],
    [/^Use optional Live Start effect\?$/, 'Utiliser cet effet de Début de Live ?'],
    [/^Use optional effect\?$/, 'Utiliser cet effet ?'],
  ];

  var PROMPT_QUESTION_RULES_KO = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      '손패 1장을 대기실에 두고: 덱 위 $1장을 보고 1장을 손으로, 나머지를 대기실로 보낼까요?'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      '손패 1장을 대기실에 두고: 대기실의 $1 1장을 손패에 추가합니다.'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, '손패 1장을 대기실에 두고: 에너지를 $1장 추가합니다.'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member' ? '멤버 카드' : kind === 'Live' ? 'Live 카드' : '카드';
        return '대기실에서 ' + type + ' ' + count + '장' + (upTo ? '까지 선택하여' : '을 선택하여') + ' 손패에 추가합니다.';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      '대기실에서 손패에 추가할 카드를 선택하세요.'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      '대기실에서 $2 카드 $1장을 선택하여 손패에 추가합니다.'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member ' ? '멤버 카드' : kind === 'Live ' ? 'Live 카드' : '카드';
        return '대기실에서 ' + type + ' ' + count + '장' + (upTo ? '까지 선택하여' : '을 선택하여') + ' 손패에 추가합니다.';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      '대기실에서 카드 1장을 선택하여 손패에 추가하고, 나머지는 대기실로 보냅니다.'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'Yell로 공개된 카드 1장을 선택하여 손패에 추가합니다.'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, '자신의 스테이지에서 멤버를 $1명까지 선택합니다.'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, '손패에서 카드 $1장을 선택하여 대기실로 보냅니다.'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, '손패에서 카드 $1장을 버립니다.'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, '덱 위에서 $1장을 봅니다.'],
    [/^Choose (?:an effect|one effect|one):?$/, '효과를 하나 선택합니다.'],
    [/^Choose a heart color\.?$/, '하트 색을 선택합니다.'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, '자신 또는 상대를 선택합니다.'],
    [/^Choose a Live card for Success Live\.?$/, '성공 Live로 할 Live 카드를 선택합니다.'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, '카드 1장을 선택하여 손패에 추가하고, 나머지는 대기실로 보냅니다.'],
    [/^Ask your opponent: "(.+)"$/, '상대에게 질문: "$1"'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, '손패 1장을 대기실에 둘까요?'],
    [/^Use optional Live Start effect\?$/, '이 라이브 개시 효과를 사용하시겠습니까?'],
    [/^Use optional effect\?$/, '이 효과를 사용하시겠습니까?'],
  ];

  var PROMPT_QUESTION_RULES_ZH = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      '将1张手牌放入等候室：查看牌组顶$1张卡，将1张加入手牌，其余放入等候室？'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      '将1张手牌放入等候室：将等候室中的1张$1加入手牌。'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, '将1张手牌放入等候室：添加$1点能量。'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member' ? '成员卡' : kind === 'Live' ? 'Live卡' : '卡';
        return '从等候室选择' + (upTo ? '至多' : '') + count + '张' + type + '加入手牌。';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      '从你的等候室中选择一张卡添加到你的手上。'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      '从等候室选择$1张$2卡加入手牌。'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member ' ? '成员卡' : kind === 'Live ' ? 'Live卡' : '卡';
        return '从等候室选择' + (upTo ? '至多' : '') + count + '张' + type + '加入手牌。';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      '从等候室选择1张卡加入手牌，其余放入等候室。'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, '选择Yell公开的1张卡加入手牌。'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, '选择你舞台上的至多$1名成员。'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, '从手牌选择$1张卡放入等候室。'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, '弃置$1张手牌。'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, '查看牌组顶的$1张卡。'],
    [/^Choose (?:an effect|one effect|one):?$/, '选择一个效果。'],
    [/^Choose a heart color\.?$/, '选择一种心形颜色。'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, '选择你自己或对手。'],
    [/^Choose a Live card for Success Live\.?$/, '选择1张Live卡作为成功Live。'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, '选择1张卡加入手牌，其余放入等候室。'],
    [/^Ask your opponent: "(.+)"$/, '询问对手：“$1”'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, '将1张手牌放入等候室？'],
    [/^Use optional Live Start effect\?$/, '使用此Live开始效果吗？'],
    [/^Use optional effect\?$/, '使用此效果吗？'],
  ];

  var PROMPT_QUESTION_RULES_TH = [
    [/^Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room[?.]?$/,
      'วางการ์ด 1 ใบจากมือลงห้องรอ: ดูการ์ดบนสุดของเด็ค $1 ใบ เพิ่ม 1 ใบเข้ามือ และที่เหลือไปห้องรอ?'],
    [/^Put 1 card from your hand into the Waiting Room: add 1 (.+?) from your Waiting Room to your hand[?.]?$/,
      'วางการ์ด 1 ใบจากมือลงห้องรอ: เพิ่ม $1 1 ใบจากห้องรอเข้ามือ'],
    [/^Put 1 card from your hand into the Waiting Room: add (\d+) Energy[?.]?$/, 'วางการ์ด 1 ใบจากมือลงห้องรอ: เพิ่มพลังงาน $1'],
    [/^Choose (up to )?(\d+) (Member|Live|card) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member' ? 'การ์ดสมาชิก' : kind === 'Live' ? 'การ์ด Live' : 'การ์ด';
        return 'เลือก' + type + ' จากห้องรอ' + (upTo ? 'ได้สูงสุด ' : ' ') + count + ' ใบเพื่อเพิ่มเข้ามือ';
      }],
    [/^Choose a (?:matching )?(?:Member )?card from your Waiting Room to add to your hand\.?$/,
      'เลือกการ์ดจากห้องรอเพื่อเพิ่มเข้ามือ'],
    [/^Choose (\d+) (.+?) card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      'เลือกการ์ด $2 จากห้องรอ $1 ใบเพื่อเพิ่มเข้ามือ'],
    [/^Choose (up to )?(\d+) (Member |Live )?card(?:s|\(s\))? from your Waiting Room to add to your hand(?:,? or skip)?\.?$/,
      function (_m, upTo, count, kind) {
        var type = kind === 'Member ' ? 'การ์ดสมาชิก' : kind === 'Live ' ? 'การ์ด Live' : 'การ์ด';
        return 'เลือก' + type + ' จากห้องรอ' + (upTo ? 'ได้สูงสุด ' : ' ') + count + ' ใบเพื่อเพิ่มเข้ามือ';
      }],
    [/^Choose 1 card from your Waiting Room to add to your hand \(the rest go to the Waiting Room\)\.?$/,
      'เลือกการ์ด 1 ใบจากห้องรอเพื่อเพิ่มเข้ามือ และนำที่เหลือไปห้องรอ'],
    [/^Choose 1 card revealed by Yell to add to your hand\.?$/, 'เลือกการ์ดที่ Yell เปิดเผย 1 ใบเพื่อเพิ่มเข้ามือ'],
    [/^Choose (?:up to )?(\d+) Member(?:s)? on your Stage\.?$/, 'เลือกสมาชิกบนเวทีของคุณได้สูงสุด $1 คน'],
    [/^Choose (\d+) card(?:s|\(s\))? from your hand to (?:send to|put into) the Waiting Room\.?$/, 'เลือกการ์ดจากมือ $1 ใบเพื่อนำไปห้องรอ'],
    [/^Discard (\d+) card(?:s|\(s\))? from your hand\.?$/, 'ทิ้งการ์ดจากมือ $1 ใบ'],
    [/^Look at the top (\d+) cards? of your deck\.?$/, 'ดูการ์ดบนสุดของเด็ค $1 ใบ'],
    [/^Choose (?:an effect|one effect|one):?$/, 'เลือกเอฟเฟกต์หนึ่งอย่าง'],
    [/^Choose a heart color\.?$/, 'เลือกสีหัวใจ'],
    [/^Choose (?:yourself|you) or your opponent\.?$/, 'เลือกตัวคุณหรือคู่ต่อสู้'],
    [/^Choose a Live card for Success Live\.?$/, 'เลือกการ์ด Live สำหรับ Live สำเร็จ'],
    [/^Choose 1 card to add to your hand \(the rest go to the Waiting Room\)\.?$/, 'เลือกการ์ด 1 ใบเพื่อเพิ่มเข้ามือ และนำที่เหลือไปห้องรอ'],
    [/^Ask your opponent: "(.+)"$/, 'ถามคู่ต่อสู้: "$1"'],
    [/^Put 1 card from your hand into the Waiting Room\?$/, 'วางการ์ด 1 ใบจากมือลงห้องรอ?'],
    [/^Use optional Live Start effect\?$/, 'ใช้เอฟเฟกต์เริ่ม Live ทางเลือกนี้ไหม?'],
    [/^Use optional effect\?$/, 'ใช้เอฟเฟกต์นี้ไหม?'],
  ];

  /** Effect-detail suffix rules for Spanish (draw / discard / play). */
  var EFFECT_RULES_ES = [
    [/drew a card\./, 'robó una carta.'],
    [/drew (.+)\./, 'robó $1.'],
    [/discarded a card\./, 'descartó una carta.'],
    [/put (.+) into the Waiting Room\./, 'envió $1 a la Sala de espera.'],
    [/put a card into the Waiting Room\./, 'envió una carta a la Sala de espera.'],
    [/optional Live Start \(choose\)\./, 'Live Start opcional (elige).'],
    [/optional Live Start effect \(choose\)\./, 'efecto Live Start opcional (elige).'],
    [/Live Success choice\./, 'elección de Live Success.'],
  ].concat(PROMPT_QUESTION_RULES_ES);
  /** Effect-detail suffix rules for Brazilian Portuguese. */
  var EFFECT_RULES_PT = [
    [/drew a card\./, 'comprou uma carta.'],
    [/drew (.+)\./, 'comprou $1.'],
    [/discarded a card\./, 'descartou uma carta.'],
    [/put (.+) into the Waiting Room\./, 'enviou $1 para a Sala de Espera.'],
    [/put a card into the Waiting Room\./, 'enviou uma carta para a Sala de Espera.'],
    [/optional Live Start \(choose\)\./, 'Início de Live opcional (escolha).'],
    [/optional Live Start effect \(choose\)\./, 'efeito de Início de Live opcional (escolha).'],
    [/Live Success choice\./, 'escolha de Live Bem-Sucedida.'],
  ].concat(PROMPT_QUESTION_RULES_PT);
  /** Effect-detail suffix rules for French. */
  var EFFECT_RULES_FR = [
    [/drew a card\./, 'a pioché une carte.'],
    [/drew (.+)\./, 'a pioché $1.'],
    [/discarded a card\./, 'a défaussé une carte.'],
    [/put (.+) into the Waiting Room\./, 'a envoyé $1 en Salle d\'attente.'],
    [/put a card into the Waiting Room\./, 'a envoyé une carte en Salle d\'attente.'],
    [/optional Live Start \(choose\)\./, 'Début de Live optionnel (choix).'],
    [/optional Live Start effect \(choose\)\./, 'effet de Début de Live optionnel (choix).'],
    [/Live Success choice\./, 'choix de Live réussi.'],
  ].concat(PROMPT_QUESTION_RULES_FR);



  /** Effect-detail suffix rules for Korean (draw / discard / play). */
  var EFFECT_RULES_KO = [
    [/drew a card\./, '카드 1장을 드로우함.'],
    [/drew (.+)\./, '$1을(를) 드로우함.'],
    [/discarded a card\./, '카드 1장을 버림.'],
    [/put (.+) into the Waiting Room\./, '$1을(를) 대기실로 보냄.'],
    [/put a card into the Waiting Room\./, '카드 1장을 대기실로 보냄.'],
    [/optional Live Start \(choose\)\./, '선택적 라이브 개시 (선택).'],
    [/optional Live Start effect \(choose\)\./, '선택적 라이브 개시 효과 (선택).'],
    [/Live Success choice\./, '라이브 성공 선택.'],
  ].concat(PROMPT_QUESTION_RULES_KO);

  /** Effect-detail suffix rules (after card names are localized). */
  var EFFECT_RULES = [
    [/gained \+(\d+) Blade until Live ends \(Yell\)\./, 'ライブ終了まで刃+$1（エール）。'],
    [/gained \+(\d+) Blade until Live ends \(Baton Touch\)\./, 'ライブ終了まで刃+$1（バトンタッチ）。'],
    [/gained \+(\d+) Blade until Live ends \(moved in slot\)\./, 'ライブ終了まで刃+$1（スロット移動）。'],
    [/gained \+(\d+) Blade until Live ends\./, 'ライブ終了まで刃+$1。'],
    [/gained \+(\d+) Blade until this Live ends\./, 'このライブ終了まで刃+$1。'],
    [/gained \+(\d+) Blade \(moved\)\./, '刃+$1（移動）。'],
    [/gained \+(\d+) bonus heart\(s\) \(all milled Members matched\)\./, 'ボーナスハート+$1（ミルした全メンバー一致）。'],
    [/gained \+(\d+) Blade \(all milled cards were Members\)\./, '刃+$1（ミルした全カードがメンバー）。'],
    [/condition not met \(deck had only (\d+) card\(s\)\); no bonus\./, '条件未達（デッキは$1枚のみ）。効果なし。'],
    [/condition not met \(not all were Member cards with (\w+) hearts\); no bonus\./, '条件未達（全てが$1ハートのメンバーではない）。効果なし。'],
    [/condition not met \(not all were Member cards\); no bonus\./, '条件未達（全てがメンバーではない）。効果なし。'],
    [/gained \+(\d+) Blade \(all milled Members had hearts\)\./, '刃+$1（ミルした全メンバーにハート）。'],
    [/gains \+(\d+) Blade until this Live ends\./, 'このライブ終了まで刃+$1。'],
    [/gains \+(\d+) total Live Score until this Live ends\./, 'このライブ終了まで合計ライブスコア+$1。'],
    [/Live total score \+(\d+) until Live ends\./, 'ライブ終了まで合計スコア+$1。'],
    [/(\d+) other Member\(s\) gained \+(\d+) Blade until Live ends\./, '他メンバー$1体がライブ終了まで刃+$2。'],
    [/(\d+) Member\(s\) gained \+(\d+) Blade until Live ends\./, 'メンバー$1体がライブ終了まで刃+$2。'],
    [/score \+(\d+) until Live ends\./, 'ライブ終了までスコア+$1。'],
    [/score \+(\d+) \(([^)]+)\)\./, 'スコア+$1（$2）。'],
    [/score \+(\d+)\./, 'スコア+$1。'],
    [/score set to (\d+)\./, 'スコアを$1に設定。'],
    [/revealed Live; score \+(\d+)\./, 'ライブ公開、スコア+$1。'],
    [/revealed top of deck \(not a Live card\)\./, 'デッキトップ公開（ライブカードではない）。'],
    [/revealed (.+) from deck top\./, '$1をデッキトップから公開。'],
    [/revealed a card from deck top\./, 'デッキトップから1枚公開。'],
    [/looked at (\d+) card\(s\); none eligible\./, '$1枚確認、対象なし。'],
    [/looked at (\d+) card\(s\) \(choose\)\./, '$1枚確認（選択）。'],
    [/looked at top (\d+) — arrange them\./, '上$1枚確認 — 順序を決定。'],
    [/looked at deck top \(empty\)\./, 'デッキトップ確認（空）。'],
    [/drew (\d+) \(opponent active Member put into Wait by your effect\)\./, '$1枚ドロー（相手アクティブメンバーをウェイトに）。'],
    [/drew a card\./, '1枚ドロー。'],
    [/drew (.+)\./, '$1をドロー。'],
    [/put (.+) into the Waiting Room\./, '$1を控え室へ。'],
    [/put a card into the Waiting Room\./, '1枚を控え室へ。'],
    [/put (\d+) card\(s\) from deck top into Waiting Room: (.+)\./, 'デッキトップ$1枚を控え室へ：$2。'],
    [/put (\d+) card\(s\) from deck top into Waiting Room\./, 'デッキトップ$1枚を控え室へ。'],
    [/put (\d+) card\(s\) into Waiting Room\./, '$1枚を控え室へ。'],
    [/put (\d+) opponent Stage Member(s?) into Wait\./, '相手ステージのメンバー$1体をウェイトに。'],
    [/Put 1 opponent Stage Member with cost (\d+) or less into Wait\./, 'コスト$1以下の相手ステージメンバー1体をウェイトに。'],
    [/Put all opponent Stage Members with cost (\d+) or less into Wait\./, 'コスト$1以下の相手ステージメンバー全員をウェイトに。'],
    [/from Waiting Room onto Stage in Wait\./, '控え室からステージへ（ウェイト）。'],
    [/from Waiting Room onto Stage\./, '控え室からステージへ。'],
    [/added (.+) from Yell to hand\./, 'エールから$1を手札に加えた。'],
    [/added (.+) from Baton Touch to hand\./, 'バトンタッチから$1を手札に加えた。'],
    [/added 1 card from surveil to hand\./, '見た1枚を手札に加えた。'],
    [/added a card from Waiting Room to hand\./, '控え室から1枚を手札に加えた。'],
    [/added a card on top of deck\./, '1枚をデッキトップに加えた。'],
    [/discarded a card\./, '1枚を捨てた。'],
    [/discarded (\d+); (\d+) Member\(s\) gained \+(\d+) Blade\./, '$1枚捨て、メンバー$2体が刃+$3。'],
    [/paid (\d+) Energy; placed Live card from Waiting Room into storage\./, 'エネルギー$1支払い、控え室のライブを置き場へ。'],
    [/activated (\d+) (.+?) Member\(s\)\./, '$2メンバー$1体をアクティブに。'],
    [/optional Live Start \(choose\)\./, 'ライブ開始（任意・選択）。'],
    [/optional Live Start effect \(choose\)\./, 'ライブ開始効果（任意・選択）。'],
    [/optional On Enter \(pay Energy\)\./, '登場時（任意・エネルギー支払い）。'],
    [/optional On Enter \(choose\)\./, '登場時（任意・選択）。'],
    [/optional On Enter \(choose Member\)\./, '登場時（任意・メンバー選択）。'],
    [/optional On Enter effect \(choose\)\./, '登場時効果（任意・選択）。'],
    [/optional On Enter skipped \(no cards left in deck\)\./, '登場時スキップ（デッキ残りなし）。'],
    [/optional On Enter skipped \(no legal targets\)\./, '登場時スキップ（対象なし）。'],
    [/optional Wait skipped \(no legal targets\)\./, 'ウェイト効果スキップ（対象なし）。'],
    [/choice skipped \(no legal targets\)\./, '選択スキップ（対象なし）。'],
    [/applied the only remaining choice\./, '残った効果のみ適用。'],
    [/optional Wait effect \(choose\)\./, 'ウェイト効果（任意・選択）。'],
    [/optional effect \(choose\)\./, '任意効果（選択）。'],
    [/optional Stage reposition \(choose\)\./, 'ステージ移動（任意・選択）。'],
    [/optional position change \(choose\)\./, '位置変更（任意・選択）。'],
    [/optional Success \/ WR Live swap \(choose\)\./, '成功ライブ／控え室ライブ入替（任意・選択）。'],
    [/effect skipped \(need (\d+)\+ Energy\)\./, '効果スキップ（エネルギー$1以上必要）。'],
    [/Baton Touch effect resolved\./, 'バトンタッチ効果解決。'],
    [/Live Start: choose a heart color\./, 'ライブ開始：ハート色を選択。'],
    [/Live Start: choose a heart for a μ's Member\./, 'ライブ開始：μ\'sメンバーのハートを選択。'],
    [/Live Start: choose a player\./, 'ライブ開始：プレイヤーを選択。'],
    [/Live Start: choose an effect\./, 'ライブ開始：効果を選択。'],
    [/Live Success choice\./, 'ライブ成功：選択。'],
    [/Live Success \(optional deck bottom\)\./, 'ライブ成功（任意・デッキ底）。'],
    [/choose a Live card from Waiting Room\./, '控え室からライブカードを選択。'],
    [/choose a Live card\./, 'ライブカードを選択。'],
    [/choose a Yell card\./, 'エールカードを選択。'],
    [/choose a heart color to waive\./, '免除するハート色を選択。'],
    [/choose a heart color\./, 'ハート色を選択。'],
    [/choose required heart pattern\./, '必要なハートパターンを選択。'],
    [/choose Members for \+Blade\./, '刃+対象メンバーを選択。'],
    [/choose Waiting Room Lives for opponent to pick\./, '相手に選ばせる控え室ライブを選択。'],
    [/opponent must choose an effect\./, '相手が効果を選択。'],
    [/choose one effect\./, '効果を1つ選択。'],
    [/asks opponent: "/, '相手に確認：「'],
    [/Waited a μ's Member for bonus hearts\./, 'μ\'sメンバー1体をウェイトにしてボーナスハート。'],
    [/Yell Blade hearts become Blue until Live ends\./, 'エール刃ハートが青扱いになる（ライブ終了まで）。'],
    [/Yell reveal count reduced by (\d+) until Live ends\./, 'エール公開枚数-$1（ライブ終了まで）。'],
    [/\+1 Blade per (\d+) cards in hand until Live ends\./, '手札$1枚ごとに刃+1（ライブ終了まで）。'],
    [/Optional effect — see card text\./, '任意効果 — カードテキスト参照。'],
    [/Live Success ability negated \(Aqours stage hearts\)\./, 'ライブ成功能力無効（Aqoursステージハート）。'],
    [/if Live scores tie, neither player adds Success Lives this turn\./, 'ライブスコア同点のため、双方成功ライブ追加なし。'],
    [/arranged (\d+) looked card\(s\)\./, '確認した$1枚の順序を決定。'],
    [/granted bonus hearts to /, 'ボーナスハート付与：'],
    [/granted \+(\d+) Blade to /, '刃+$1付与：'],
    [/Center Blade/g, 'センター刃'],
    [/Success score/g, '成功スコア'],
    [/deck refreshed this turn/g, 'このターンにデッキ再構築'],
    [/fewer Success Lives/g, '成功ライブが少ない'],
    [/more cards in hand/g, '手札が多い'],
    [/all heart colors in Yell/g, 'エールの全ハート色'],
    [/Aqours stage hearts/g, 'Aqoursステージハート'],
    [/Aqours hearts \+ opponent no excess/g, 'Aqoursハート＋相手余剰なし'],
    [/stage \+ Waiting Room Live name/g, 'ステージ＋控え室ライブ名'],
    [/lily white only, no Success Lives/g, 'リリーホワイトのみ、成功ライブなし'],
    [/named Members in position/g, '指定メンバーが配置'],
    [/distinct Members/g, '異なるメンバー'],
    [/turn 1/g, 'ターン1'],
    [/Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room\?$/,
      '手札1枚を控え室に：デッキ上$1枚を見て1枚を手札に加え、残りを控え室へ？'],
    [/Put 1 card from your hand into the Waiting Room: look at the top (\d+) cards of your deck, add 1 to your hand, and put the rest into the Waiting Room\./,
      '手札1枚を控え室に：デッキ上$1枚を見て1枚を手札に加え、残りを控え室へ。'],
    [/Use optional Live Start effect\?/, 'このライブ開始時効果を使いますか？'],
    [/Use optional effect\?/, 'この効果を使いますか？'],
  ].concat(PROMPT_QUESTION_RULES_JA);


  var PHRASE_RULES_ZH = [
    [/Success Live card storage/g, '成功Live卡区'],
    [/Live storage/g, 'Live存放区'],
    [/Success Live/g, '成功Live'],
    [/Waiting Room/g, '等候室'],
    [/Energy deck/g, '能量牌组'],
    [/Main Deck/g, '主牌组'],
    [/Stage Member/g, '舞台成员'],
    [/from your hand/g, '从你的手牌'],
    [/your hand/g, '你的手牌'],
    [/your deck/g, '你的牌组'],
    [/your Stage/g, '你的舞台'],
    [/Member card/g, '成员卡'],
    [/Live card/g, 'Live卡'],
    [/Energy/g, '能量'],
    [/Member/g, '成员'],
    [/ overplayed onto (.+)\.$/, ' 叠放在 $1 上。'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' 将 ' + card + ' 打到' + (SLOT_ZH[slot] || slot) + '区域。';
    }],
  ];

  var EFFECT_RULES_ZH = [
    [/drew a card\./, '抽了1张卡。'],
    [/drew (.+)\./, '抽了 $1。'],
    [/discarded a card\./, '弃置了1张卡。'],
    [/put (.+) into the Waiting Room\./, '将 $1 放入等候室。'],
    [/put a card into the Waiting Room\./, '将1张卡放入等候室。'],
    [/optional Live Start \(choose\)\./, '可选的Live开始（选择）。'],
    [/optional Live Start effect \(choose\)\./, '可选的Live开始效果（选择）。'],
    [/Live Success choice\./, 'Live成功选择。'],
  ].concat(PROMPT_QUESTION_RULES_ZH);

  var PHRASE_RULES_TH = [
    [/Success Live card storage/g, 'ที่เก็บการ์ด Live สำเร็จ'],
    [/Live storage/g, 'ที่เก็บ Live'],
    [/Success Live/g, 'Live สำเร็จ'],
    [/Waiting Room/g, 'ห้องรอ'],
    [/Energy deck/g, 'เด็คพลังงาน'],
    [/Main Deck/g, 'เด็คหลัก'],
    [/Stage Member/g, 'สมาชิกบนเวที'],
    [/from your hand/g, 'จากมือของคุณ'],
    [/your hand/g, 'มือของคุณ'],
    [/your deck/g, 'เด็คของคุณ'],
    [/your Stage/g, 'เวทีของคุณ'],
    [/Member card/g, 'การ์ดสมาชิก'],
    [/Live card/g, 'การ์ด Live'],
    [/Energy/g, 'พลังงาน'],
    [/Member/g, 'สมาชิก'],
    [/Baton Touch/g, 'บาตองทัช'],
    [/ overplayed onto (.+)\.$/, ' วางทับบน $1'],
    [/ played (.+) to (left|center|right) area\.$/, function (_m, card, slot) {
      return ' เล่น ' + card + ' ลงพื้นที่' + (SLOT_TH[slot] || slot);
    }],
  ];

  var EFFECT_RULES_TH = [
    [/drew a card\./, 'จั่วการ์ด 1 ใบ'],
    [/drew (.+)\./, 'จั่ว $1'],
    [/discarded a card\./, 'ทิ้งการ์ด 1 ใบ'],
    [/put (.+) into the Waiting Room\./, 'วาง $1 ลงห้องรอ'],
    [/put a card into the Waiting Room\./, 'วางการ์ด 1 ใบลงห้องรอ'],
    [/optional Live Start \(choose\)\./, 'เริ่ม Live ทางเลือก (เลือก)'],
    [/optional Live Start effect \(choose\)\./, 'เอฟเฟกต์เริ่ม Live ทางเลือก (เลือก)'],
    [/Live Success choice\./, 'ตัวเลือก Live สำเร็จ'],
  ].concat(PROMPT_QUESTION_RULES_TH);

  function clearLogNameCache() {
    namePairs = null;
    namePairsKo = null;
    namePairsZh = null;
    namePairsTh = null;
  }

  function buildNamePairs(catalog) {
    if (!catalog) return [];
    var pairs = [];
    var seen = Object.create(null);
    Object.keys(catalog).forEach(function (no) {
      var c = catalog[no];
      if (!c) return;
      var en = String(c.name_en || '').trim();
      var jp = String(c.name || '').trim();
      if (!en || !jp || en === jp) return;
      var key = en.toLowerCase();
      if (seen[key]) return;
      seen[key] = 1;
      pairs.push([en, jp]);
    });
    pairs.sort(function (a, b) { return b[0].length - a[0].length; });
    return pairs;
  }

  function getNamePairs(catalog) {
    if (!namePairs) namePairs = buildNamePairs(catalog);
    return namePairs;
  }

  function replaceCardNames(msg, catalog) {
    if (!msg) return msg;
    getNamePairs(catalog).forEach(function (pair) {
      if (msg.indexOf(pair[0]) === -1) return;
      msg = msg.split(pair[0]).join(pair[1]);
    });
    return msg;
  }

  /**
   * English name → Korean name pairs, built from `LLTCG_I18N.cardLocaleName()`
   * (KO_NAME_MAP / KO_SONG_MAP). Cards with no Korean mapping fall back to their
   * English name inside `cardLocaleName`, so they are skipped here (no-op).
   */
  function buildNamePairsKo(catalog) {
    if (!catalog) return [];
    var i18n = global.LLTCG_I18N;
    if (!i18n || typeof i18n.cardLocaleName !== 'function') return [];
    var pairs = [];
    var seen = Object.create(null);
    Object.keys(catalog).forEach(function (no) {
      var c = catalog[no];
      if (!c) return;
      var en = String(c.name_en || '').trim();
      if (!en) return;
      var ko = String(i18n.cardLocaleName(c) || '').trim();
      if (!ko || ko === en) return;
      var key = en.toLowerCase();
      if (seen[key]) return;
      seen[key] = 1;
      pairs.push([en, ko]);
    });
    pairs.sort(function (a, b) { return b[0].length - a[0].length; });
    return pairs;
  }

  function getNamePairsKo(catalog) {
    if (!namePairsKo) namePairsKo = buildNamePairsKo(catalog);
    return namePairsKo;
  }

  function replaceCardNamesKo(msg, catalog) {
    if (!msg) return msg;
    getNamePairsKo(catalog).forEach(function (pair) {
      if (msg.indexOf(pair[0]) === -1) return;
      msg = msg.split(pair[0]).join(pair[1]);
    });
    return msg;
  }

  function buildNamePairsZh(catalog) {
    if (!catalog) return [];
    var i18n = global.LLTCG_I18N;
    if (!i18n || typeof i18n.cardLocaleName !== 'function') return [];
    var pairs = [];
    var seen = Object.create(null);
    Object.keys(catalog).forEach(function (no) {
      var c = catalog[no];
      if (!c) return;
      var en = String(c.name_en || '').trim();
      if (!en) return;
      var zh = String(i18n.cardLocaleName(c) || '').trim();
      if (!zh || zh === en) return;
      var key = en.toLowerCase();
      if (seen[key]) return;
      seen[key] = 1;
      pairs.push([en, zh]);
    });
    pairs.sort(function (a, b) { return b[0].length - a[0].length; });
    return pairs;
  }

  function getNamePairsZh(catalog) {
    if (!namePairsZh) namePairsZh = buildNamePairsZh(catalog);
    return namePairsZh;
  }

  function replaceCardNamesZh(msg, catalog) {
    if (!msg) return msg;
    getNamePairsZh(catalog).forEach(function (pair) {
      if (msg.indexOf(pair[0]) === -1) return;
      msg = msg.split(pair[0]).join(pair[1]);
    });
    return msg;
  }

  /**
   * English name → Thai name pairs, built from `LLTCG_I18N.cardLocaleName()`
   * (TH_NAME_MAP / TH_SONG_MAP). Cards with no Thai mapping fall back to their
   * English name inside `cardLocaleName`, so they are skipped here (no-op).
   */
  function buildNamePairsTh(catalog) {
    if (!catalog) return [];
    var i18n = global.LLTCG_I18N;
    if (!i18n || typeof i18n.cardLocaleName !== 'function') return [];
    var pairs = [];
    var seen = Object.create(null);
    Object.keys(catalog).forEach(function (no) {
      var c = catalog[no];
      if (!c) return;
      var en = String(c.name_en || '').trim();
      if (!en) return;
      var th = String(i18n.cardLocaleName(c) || '').trim();
      if (!th || th === en) return;
      var key = en.toLowerCase();
      if (seen[key]) return;
      seen[key] = 1;
      pairs.push([en, th]);
    });
    pairs.sort(function (a, b) { return b[0].length - a[0].length; });
    return pairs;
  }

  function getNamePairsTh(catalog) {
    if (!namePairsTh) namePairsTh = buildNamePairsTh(catalog);
    return namePairsTh;
  }

  function replaceCardNamesTh(msg, catalog) {
    if (!msg) return msg;
    getNamePairsTh(catalog).forEach(function (pair) {
      if (msg.indexOf(pair[0]) === -1) return;
      msg = msg.split(pair[0]).join(pair[1]);
    });
    return msg;
  }

  function replaceSkillBrackets(msg, map) {
    var brackets = map || SKILL_BRACKETS;
    return msg.replace(/\[([^\]]+)\]/g, function (full, inner) {
      var trimmed = inner.trim();
      if (brackets[trimmed]) return '[' + brackets[trimmed] + ']';
      return full;
    });
  }

  function applyRules(msg, rules) {
    var out = msg;
    rules.forEach(function (rule) {
      var re = rule[0];
      var rep = rule[1];
      if (typeof rep === 'function') {
        out = out.replace(re, rep);
      } else {
        out = out.replace(re, rep);
      }
    });
    return out;
  }

  function localizePromptTextJa(msg, catalog) {
    if (!msg) return msg;
    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'ja');
    out = replaceCardNames(out, catalog);
    out = replaceSkillBrackets(out);
    out = applyRules(out, PROMPT_QUESTION_RULES_JA);
    out = applyRules(out, PHRASE_RULES);
    out = applyRules(out, EFFECT_RULES);
    return out;
  }

  function localizePromptTextEs(msg, catalog) {
    if (!msg) return msg;
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'es');
    out = replaceSkillBrackets(out, SKILL_BRACKETS_ES);
    out = applyRules(out, PROMPT_QUESTION_RULES_ES);
    out = applyRules(out, PHRASE_RULES_ES);
    out = applyRules(out, EFFECT_RULES_ES);
    return out;
  }

  function localizePromptTextKo(msg, catalog) {
    if (!msg) return msg;
    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'ko');
    out = replaceCardNamesKo(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_KO);
    out = applyRules(out, PROMPT_QUESTION_RULES_KO);
    out = applyRules(out, PHRASE_RULES_KO);
    out = applyRules(out, EFFECT_RULES_KO);
    return out;
  }

  function localizePromptTextZh(msg, catalog) {
    if (!msg) return msg;
    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'zh');
    out = replaceCardNamesZh(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_ZH);
    out = applyRules(out, PROMPT_QUESTION_RULES_ZH);
    out = applyRules(out, PHRASE_RULES_ZH);
    out = applyRules(out, EFFECT_RULES_ZH);
    return out;
  }

  function localizePromptTextTh(msg, catalog) {
    if (!msg) return msg;
    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'th');
    out = replaceCardNamesTh(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_TH);
    out = applyRules(out, PROMPT_QUESTION_RULES_TH);
    out = applyRules(out, PHRASE_RULES_TH);
    out = applyRules(out, EFFECT_RULES_TH);
    return out;
  }


  function localizePromptTextPt(msg, catalog) {
    if (!msg) return msg;
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'pt');
    out = replaceSkillBrackets(out, SKILL_BRACKETS_PT);
    out = applyRules(out, PROMPT_QUESTION_RULES_PT);
    out = applyRules(out, PHRASE_RULES_PT);
    out = applyRules(out, EFFECT_RULES_PT);
    return out;
  }

  function localizeLogMessagePt(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLinePt(msg);
    if (structured != null) return structured;

    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_PT);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_PT);
    out = applyRules(out, PHRASE_RULES_PT);
    out = applyRules(out, EFFECT_RULES_PT);
    return out;
  }


  function localizePromptTextFr(msg, catalog) {
    if (!msg) return msg;
    var out = String(msg);
    out = applyPromptChoosePatterns(out, 'fr');
    out = replaceSkillBrackets(out, SKILL_BRACKETS_FR);
    out = applyRules(out, PROMPT_QUESTION_RULES_FR);
    out = applyRules(out, PHRASE_RULES_FR);
    out = applyRules(out, EFFECT_RULES_FR);
    return out;
  }

  function localizeLogMessageFr(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLineFr(msg);
    if (structured != null) return structured;

    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_FR);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_FR);
    out = applyRules(out, PHRASE_RULES_FR);
    out = applyRules(out, EFFECT_RULES_FR);
    return out;
  }

  function localizePromptText(msg, catalog) {
    if (!msg) return msg;
    var i18n = global.LLTCG_I18N;
    if (!i18n) return msg;
    var loc = i18n.getLocale();
    if (loc === 'en') return msg;
    if (loc === 'ja') return localizePromptTextJa(msg, catalog);
    if (loc === 'es') return localizePromptTextEs(msg, catalog);
    if (loc === 'ko') return localizePromptTextKo(msg, catalog);
    if (loc === 'zh') return localizePromptTextZh(msg, catalog);
    if (loc === 'th') return localizePromptTextTh(msg, catalog);
    if (loc === 'pt') return localizePromptTextPt(msg, catalog);
    if (loc === 'fr') return localizePromptTextFr(msg, catalog);
    return msg;
  }

  function localizeLogMessageJa(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLine(msg);
    if (structured != null) return translateOpponentLabels(structured);

    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES);
    out = translateOpponentLabels(out);
    out = replaceCardNames(out, catalog);
    out = replaceSkillBrackets(out);
    out = applyRules(out, PHRASE_RULES);
    out = applyRules(out, EFFECT_RULES);
    out = translateOpponentLabels(out);
    return out;
  }

  function localizeLogMessageEs(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLineEs(msg);
    if (structured != null) return structured;

    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_ES);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_ES);
    out = applyRules(out, PHRASE_RULES_ES);
    out = applyRules(out, EFFECT_RULES_ES);
    return out;
  }

  function localizeLogMessageKo(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLineKo(msg);
    if (structured != null) return structured;

    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_KO);
    out = replaceCardNamesKo(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_KO);
    out = applyRules(out, PHRASE_RULES_KO);
    out = applyRules(out, EFFECT_RULES_KO);
    return out;
  }

  function localizeLogMessageZh(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLineZh(msg);
    if (structured != null) return structured;

    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_ZH);
    out = replaceCardNamesZh(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_ZH);
    out = applyRules(out, PHRASE_RULES_ZH);
    out = applyRules(out, EFFECT_RULES_ZH);
    return out;
  }

  function localizeLogMessageTh(msg, catalog) {
    if (!msg) return msg;

    var exact = translateExact(msg);
    if (exact != null) return exact;

    var structured = translateStructuredLineTh(msg);
    if (structured != null) return structured;

    catalog = catalog || (global.G && global.G.allCards);
    var out = String(msg);
    out = applyRules(out, STRUCTURAL_PHRASE_RULES_TH);
    out = replaceCardNamesTh(out, catalog);
    out = replaceSkillBrackets(out, SKILL_BRACKETS_TH);
    out = applyRules(out, PHRASE_RULES_TH);
    out = applyRules(out, EFFECT_RULES_TH);
    return out;
  }

  function localizeLogMessage(msg, catalog) {
    if (!msg) return msg;
    var i18n = global.LLTCG_I18N;
    if (!i18n) return msg;
    var loc = i18n.getLocale();
    if (loc === 'en') return msg;
    msg = applyBp8LogRules(msg, loc, catalog || (global.G && global.G.allCards));
    if (loc === 'ja') return localizeLogMessageJa(msg, catalog);
    if (loc === 'es') return localizeLogMessageEs(msg, catalog);
    if (loc === 'ko') return localizeLogMessageKo(msg, catalog);
    if (loc === 'zh') return localizeLogMessageZh(msg, catalog);
    if (loc === 'th') return localizeLogMessageTh(msg, catalog);
    if (loc === 'pt') return localizeLogMessagePt(msg, catalog);
    if (loc === 'fr') return localizeLogMessageFr(msg, catalog);
    return msg;
  }

  global.LLTCG_LOG_I18N = {
    clearLogNameCache: clearLogNameCache,
    localizeLogMessage: localizeLogMessage,
    localizePromptText: localizePromptText,
  };
})(typeof window !== 'undefined' ? window : globalThis);
