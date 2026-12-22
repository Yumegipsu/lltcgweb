<?php
/**
 * Guided lessons — start a CPU room on a prepared board.
 *
 * The client only names a lesson id. The board itself (stage, hand, energy, deck order)
 * is read from tutorial_lessons.json on the server, so a caller cannot seed arbitrary states.
 * Rooms carry no account id on either seat: nothing played here counts for missions or rank.
 */

const TUTORIAL_LESSONS_FILE = __DIR__ . '/../../tutorial_lessons.json';

function tutorialLessonLoadScenario(string $lessonId): array {
    if (!preg_match('/^[a-z0-9_]{1,40}$/', $lessonId)) {
        throw new Exception('Unknown lesson');
    }
    $raw = @file_get_contents(TUTORIAL_LESSONS_FILE);
    $data = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        throw new Exception('Lessons are unavailable right now');
    }
    foreach ($data['lessons'] ?? [] as $lesson) {
        if (($lesson['id'] ?? '') === $lessonId && is_array($lesson['scenario'] ?? null)) {
            return $lesson['scenario'];
        }
    }
    throw new Exception('Unknown lesson');
}

/** Normalize a stage slot spec: "CARD_NO" or {"card": "CARD_NO", "wait": true}. */
function tutorialLessonStageSpec($raw): ?array {
    if (is_string($raw) && $raw !== '') {
        return ['card' => $raw, 'wait' => false];
    }
    if (is_array($raw) && !empty($raw['card'])) {
        return ['card' => (string)$raw['card'], 'wait' => !empty($raw['wait'])];
    }
    return null;
}

/** @return string[] */
function tutorialLessonCardList($raw): array {
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $no) {
        $no = trim((string)$no);
        if ($no !== '') {
            $out[] = $no;
        }
    }
    return $out;
}

function tutorialLessonMakeCards(array $allCards, array $nos): array {
    $built = buildDeck($allCards, $nos);
    if (count($built) !== count($nos)) {
        throw new Exception('Lesson board references an unknown card');
    }
    return $built;
}

/**
 * Build one seat from its scenario block. Every seeded zone comes first; the rest of the
 * 60-card main deck is starter filler in list order (never shuffled) so draws and Yell
 * reveals are the same every time.
 */
function tutorialLessonBuildPlayer(
    array $cardsData,
    array $spec,
    string $pid,
    string $token,
    string $name,
    bool $isCpu,
    int $turn
): array {
    $allCards = $cardsData['cards'] ?? [];
    $starter = (string)($spec['deck'] ?? 'nijigasaki');
    $lists = resolvePlayerDeckLists($cardsData, $starter);

    $handNos = tutorialLessonCardList($spec['hand'] ?? []);
    $wrNos = tutorialLessonCardList($spec['waiting_room'] ?? []);
    $successNos = tutorialLessonCardList($spec['success_lives'] ?? []);
    $topNos = tutorialLessonCardList($spec['deck_top'] ?? []);
    $stageSpecs = [];
    foreach (['left', 'center', 'right'] as $slot) {
        $s = tutorialLessonStageSpec($spec['stage'][$slot] ?? null);
        if ($s) {
            $stageSpecs[$slot] = $s;
        }
    }

    $seeded = count($handNos) + count($wrNos) + count($successNos) + count($topNos) + count($stageSpecs);
    $fillCount = max(0, 60 - $seeded);
    $fillerNos = array_slice($lists['main_nos'], 0, $fillCount);
    $mainDeck = array_merge(
        tutorialLessonMakeCards($allCards, $topNos),
        buildDeck($allCards, $fillerNos)
    );
    $energyDeck = buildDeck($allCards, $lists['energy_nos']);

    $player = initPlayerState([
        'id' => $pid,
        'token' => $token,
        'name' => $name,
        'deck_choice' => $isCpu ? 'cpu:lesson' : $lists['deck_choice'],
        'deck_label' => $lists['deck_label'],
        'main_deck' => $mainDeck,
        'energy_deck' => $energyDeck,
    ]);
    unset($player['discord_id']);

    $player['hand'] = tutorialLessonMakeCards($allCards, $handNos);
    $player['waiting_room'] = tutorialLessonMakeCards($allCards, $wrNos);
    $player['success_lives'] = tutorialLessonMakeCards($allCards, $successNos);

    foreach ($stageSpecs as $slot => $s) {
        $card = tutorialLessonMakeCards($allCards, [$s['card']])[0];
        if (!isMemberCard($card)) {
            throw new Exception('Lesson board puts a non-Member on Stage');
        }
        $card['active'] = true;
        if ($s['wait']) {
            $card['in_wait'] = true;
            $card['active'] = false;
            $card['waited_turn'] = $turn;
            $card['waited_active_player'] = $pid;
        }
        $player['stage'][$slot] = $card;
    }

    $energyTotal = max(0, min(12, intval($spec['energy'] ?? 3)));
    $energyActive = array_key_exists('energy_active', $spec)
        ? max(0, min($energyTotal, intval($spec['energy_active'])))
        : $energyTotal;
    [$drawn, $rest] = drawCards($player['energy_deck'], $energyTotal);
    $player['energy_deck'] = $rest;
    foreach ($drawn as $i => $e) {
        $e['active'] = $i < $energyActive;
        $player['energy_zone'][] = $e;
    }

    $player['ready_mulligan'] = true;
    $player['mulligan_redrawn'] = 0;
    return $player;
}

function apiTutorialLessonStart(array $body): array {
    tcgRateLimitForAction('create_room', $body);
    $lessonId = trim((string)($body['lesson'] ?? ''));
    $sc = tutorialLessonLoadScenario($lessonId);
    $cardsData = tcgLoadCardsData();

    $roomId = strtoupper(bin2hex(random_bytes(4)));
    $p1Token = generateToken();
    $p2Token = generateToken();
    $turn = max(1, intval($sc['turn'] ?? 1));
    $first = ($sc['first_player'] ?? 'p1') === 'p2' ? 'p2' : 'p1';
    $phaseKind = in_array($sc['phase'] ?? 'main', ['setup', 'live'], true) ? $sc['phase'] : 'main';
    $active = ($sc['active'] ?? 'p1') === 'p2' ? 'p2' : 'p1';

    $p1Name = htmlspecialchars((string)($body['name'] ?? 'You'), ENT_QUOTES);
    $p1 = tutorialLessonBuildPlayer($cardsData, $sc['p1'] ?? [], 'p1', $p1Token, $p1Name, false, $turn);
    $p2 = tutorialLessonBuildPlayer($cardsData, $sc['p2'] ?? [], 'p2', $p2Token, 'Player2', true, $turn);

    $state = initGameState($roomId, [
        'id' => 'p1', 'token' => $p1Token, 'name' => $p1Name,
        'deck_choice' => $p1['deck_choice'], 'deck_label' => $p1['deck_label'],
        'main_deck' => [], 'energy_deck' => [],
    ]);
    $state['players']['p1'] = $p1;
    $state['players']['p2'] = $p2;
    $state['turn'] = $turn;
    $state['first_player'] = $first;
    $state['tutorial_guide'] = true;
    $state['tutorial_lesson'] = $lessonId;
    $state['cpu_solo'] = true;
    $state['cpu_difficulty'] = 'easy';
    require_once __DIR__ . '/../../game_mode.php';
    $state['game_mode'] = tcgNormalizeGameMode(TCG_GAME_MODE_STANDARD);

    if ($phaseKind === 'setup') {
        // Opening hand decision: the learner still has the mulligan to make.
        $state['status'] = 'setup';
        $state['phase'] = 'setup';
        $state['active_player'] = $first;
        $state['players']['p1']['ready_mulligan'] = false;
        $state['players']['p1']['mulligan_redrawn'] = null;
        $state = addLog($state, 'Preparation — Mulligan: you may replace any number of opening hand cards once.');
    } elseif ($phaseKind === 'live') {
        // Both Main Phases are over: the first player chooses Live cards first.
        $state['status'] = 'playing';
        $state['phase'] = 'live_set';
        $state['live_ready'] = ['p1' => false, 'p2' => false];
        $state['active_player'] = $first;
        $state = addLog($state, '--- Turn ' . $turn . ' ---');
        $state = addLog($state, '=== LIVE Phase ===');
        $state = addLog($state, 'LIVE Phase: place 0–3 cards (Live or Member) face-down in Live storage (draw 1 per card placed), then end LIVE Phase.');
    } else {
        $state['status'] = 'playing';
        $state['active_player'] = $active;
        $state['phase'] = ($active === $first) ? 'main_first' : 'main_second';
        $state = addLog($state, '--- Turn ' . $turn . ' ---');
        $state = addLog($state, possessiveName($state['players'][$active]['name']) . ' turn — Main Phase (Active · Energy · Draw complete).');
    }
    $state['seq']++;
    saveGame($roomId, $state);

    return tcgSyncAttachMeta([
        'room_id' => $roomId,
        'player_token' => $p1Token,
        'cpu_token' => $p2Token,
        'player_id' => 'p1',
        'lesson' => $lessonId,
    ], $roomId, $p1Token);
}
