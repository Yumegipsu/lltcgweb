<?php
/**
 * Live Tour — the Encore stop: one prepared turn on a stacked board.
 *
 * The player gets two Members on Stage (left and right, centre empty), four cards in hand (one
 * Live and three Members), exactly enough Energy to play the intended Member, and a deck whose top
 * twelve cards are known. Playing the right Member to the centre and setting the Live clears it;
 * setting the Live without a play does not. Only ability-less cards with plain-colour Blade Hearts
 * are used, so the result of every line can be worked out from the printed cards.
 *
 * Needs the rules engine (api.php / effects.php) and src/Game/SeededRng.php to be loaded.
 *
 * ── Prepared state the predictor reads ───────────────────────────────────────────────────────
 * tourEncoreLineOutcome / tourEncoreLineClears / tourEncoreEnumerateLines take a normal room state
 * (the real Encore room, or the minimal one from tourEncoreScratchState) and look only at seat p1:
 *   $state['turn']                              int; a Member with entered_turn === turn cannot be replaced
 *   $state['tour']['goal_live']                 optional card_no of the Live to clear; without it the
 *                                               first Live card in the hand is the goal
 *   $state['players']['p1']['hand']             list of cards; each has card_no and instance_id
 *   $state['players']['p1']['stage']            ['left' => card|null, 'center' => card|null, 'right' => card|null]
 *   $state['players']['p1']['energy_zone']      list of Energy cards; 'active' => true ones can pay
 *   $state['players']['p1']['main_deck']        list of cards, TOP FIRST: index 0 is drawn first. The
 *                                               first twelve are the plan's yell_stack, in order
 *   $state['players']['p1']['waiting_room'], ['live_zone'], ['success_lives']   lists (may be empty)
 *   $state['players']['p2']                     a full seat array (engine helpers read the other Stage)
 * The state is taken by value and never saved: every function here works on its own scratch copy.
 * For the real room the engine additionally needs status "playing", phase "main_second",
 * active_player "p1", first_player "p2" (see tourEncoreScratchState for a complete example).
 *
 * ── A "line" (one way to spend the turn) ─────────────────────────────────────────────────────
 *   [
 *     'play'   => null,                          // no Member is played, or:
 *                 ['card' => card_no, 'slot' => 'left'|'center'|'right', 'baton' => bool],
 *     'extras' => [card_no, ...],                // 0..2 other hand Members set face-down with the Live
 *     'live'   => card_no,                       // the Live that is set (optional: defaults to the goal)
 *   ]
 * A line with several plays in a row carries them in 'plays' => [play, play, ...] instead (then
 * 'play' is null); see tourEncoreEnumerateMultiLines.
 * 'baton' true means the play is a Baton Touch on the Member in that slot (cost reduced by its cost);
 * it defaults to true when the slot is occupied. Cards are named by card_no; a generated board never
 * holds two hand cards with the same card_no.
 *
 * To play a line through the real engine, as p1:
 *   1. when 'play' is set: applyAction($state, 'p1', 'play_member', ['card_id' => <instance_id of the
 *      hand card>, 'slot' => <slot>, 'baton_id' => <instance_id of the Stage Member in that slot when
 *      'baton' is true, else null>])
 *   2. applyAction($state, 'p1', 'end_main', [])
 *   3. applyAction($state, 'p1', 'set_live_cards', ['card_ids' => [<Live instance_id>, <extras...>]])
 *   4. applyAction($state, 'p1', 'end_live_set', []), then acknowledge the Live show for both seats
 *      until the room is finished.
 * The line clears when the room finishes with winner p1.
 */

/** Board attempts per code before the stored fallback board is used. */
const TOUR_ENCORE_ATTEMPTS = 40;
/** Known cards on top of the deck. Every line must draw and Yell inside them. */
const TOUR_ENCORE_STACK = 12;
/** The two Members that start on Stage cost at most this much. */
const TOUR_ENCORE_STAGE_MAX_COST = 9;
/** Cost range of the Member that solves the board (also the Energy the player is given). */
const TOUR_ENCORE_SOLVER_MIN_COST = 2;
const TOUR_ENCORE_SOLVER_MAX_COST = 8;
/** How many wrong-answer Members one attempt considers when it pairs them up. */
const TOUR_ENCORE_DECOY_CANDIDATES = 7;
/**
 * The solving play must pay the Live with the hearts printed on the Stage alone. The player cannot
 * see the deck, so a board whose answer depended on the Yell would be a guess; with this rule the
 * answer can always be found by counting hearts. (The other lines may still hit or miss on the Yell.)
 */
const TOUR_ENCORE_SOLUTION_WITHOUT_YELL = true;
/** Seat that plays the Encore. */
const TOUR_ENCORE_PID = 'p1';
const TOUR_ENCORE_SLOTS = ['left', 'center', 'right'];

/**
 * The Encore plan for one run: a generated board, or the group's stored fallback board when no
 * attempt is accepted. Stream "encore" of the run seed, one counter.
 *
 * @param array $pool    the frozen pool (tourPoolLoad)
 * @param string $group  the run's group (the board uses that group's ability-less cards)
 * @param array $cardMap card_no => card (tcgBuildCardMap)
 * @param array|null $info set to ['fallback' => bool, 'attempts' => int] for diagnostics
 * @return array{live:string, stage:array{left:string,right:string}, hand:array<int,string>, energy:int,
 *               yell_stack:array<int,string>, banked:array<int,string>, solution:array{card:string,slot:string}}
 */
function tourEncorePlan(string $seed, array $pool, string $group, array $cardMap, ?array &$info = null): array {
    $groupPool = $pool['groups'][$group] ?? null;
    if (!is_array($groupPool)) {
        throw new RuntimeException('Tour Encore: unknown group');
    }
    $attempts = 0;
    $board = tourEncoreGenerate($seed, $groupPool, $cardMap, TOUR_ENCORE_ATTEMPTS, $attempts);
    $info = ['fallback' => $board === null, 'attempts' => $attempts];
    if ($board !== null) {
        return $board;
    }
    $fallback = $groupPool['encore_fallback'] ?? null;
    if (!is_array($fallback) || empty($fallback['live']) || empty($fallback['solution']['card'])) {
        throw new RuntimeException('Tour Encore: no board for this group');
    }
    return $fallback;
}

/**
 * Try to generate a board. Returns null when none of the attempts is accepted.
 *
 * One attempt:
 *  1. Live L, Stage Members A (left) and B (right) with cost <= 9, and twelve stacked deck cards
 *     (at most 4 per card) are drawn from the group's ability-less cards.
 *  2. Rejected when setting L without a play already clears (with 0, 1 or 2 extra cards set).
 *  3. C1 = first of the remaining Members (seeded order) with cost 2..8 for which "play C1 to the
 *     centre, set L" clears with Energy = its cost, on the Stage hearts alone
 *     (TOUR_ENCORE_SOLUTION_WITHOUT_YELL).
 *  4. Wrong answers: the next Members (up to TOUR_ENCORE_DECOY_CANDIDATES) that can be played
 *     somewhere with that Energy and do not clear from any slot on their own.
 *  5. The first pair of them for which the board is accepted: at least 4 single-play lines, at most
 *     half of them clear, no line draws or Yells past the twelve stacked cards, and no line (with
 *     one, two or three plays) clears without playing C1 (tourEncoreBoardNeedsAnswer).
 *
 * @param array $groupPool one entry of $pool['groups'] (reads vanilla_members and vanilla_lives)
 * @param int|null $attemptsUsed set to the number of attempts made
 */
function tourEncoreGenerate(
    string $seed,
    array $groupPool,
    array $cardMap,
    int $maxAttempts = TOUR_ENCORE_ATTEMPTS,
    ?int &$attemptsUsed = null
): ?array {
    $stream = 'encore';
    $c = 0;
    $attemptsUsed = 0;
    $members = array_values(array_map('strval', $groupPool['vanilla_members'] ?? []));
    $lives = array_values(array_map('strval', $groupPool['vanilla_lives'] ?? []));
    $cost = [];
    $ident = [];
    foreach ($members as $no) {
        if (!isset($cardMap[$no])) {
            return null;
        }
        $cost[$no] = intval($cardMap[$no]['cost'] ?? 0);
        $ident[$no] = tcgDeckCopyIdentity($no);
    }
    foreach ($lives as $no) {
        if (!isset($cardMap[$no])) {
            return null;
        }
    }
    $stageable = array_values(array_filter($members, static fn($no) => $cost[$no] <= TOUR_ENCORE_STAGE_MAX_COST));
    if (count($lives) < 1 || count($stageable) < 2 || count($members) < 5) {
        return null;
    }

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $attemptsUsed = $attempt;
        $live = $lives[tcgRngDraw($seed, $stream, $c, count($lives))];
        $ai = tcgRngDraw($seed, $stream, $c, count($stageable));
        $a = $stageable[$ai];
        $others = $stageable;
        array_splice($others, $ai, 1);
        $b = $others[tcgRngDraw($seed, $stream, $c, count($others))];

        $copies = [];
        $copies[$ident[$a]] = 1;
        $copies[$ident[$b]] = ($copies[$ident[$b]] ?? 0) + 1;
        $stack = [];
        for ($guard = 0; count($stack) < TOUR_ENCORE_STACK && $guard < 400; $guard++) {
            $pick = $members[tcgRngDraw($seed, $stream, $c, count($members))];
            if (($copies[$ident[$pick]] ?? 0) >= 4) {
                continue;
            }
            $copies[$ident[$pick]] = ($copies[$ident[$pick]] ?? 0) + 1;
            $stack[] = $pick;
        }
        if (count($stack) < TOUR_ENCORE_STACK) {
            continue;
        }

        $cands = array_values(array_filter(
            $members,
            static fn($no) => $no !== $a && $no !== $b && ($copies[$ident[$no]] ?? 0) < 4
        ));
        if (count($cands) < 3) {
            continue;
        }
        tcgRngShuffle($cands, $seed, $stream, $c);

        $base = [
            'live' => $live,
            'stage' => ['left' => $a, 'right' => $b],
            'hand' => [$live, $cands[0], $cands[1]],
            'energy' => 0,
            'yell_stack' => $stack,
            'banked' => [],
        ];

        // Setting the Live without a play must fail however many extra cards go down with it.
        $state = tourEncoreScratchState($base, $cardMap);
        $passiveFails = true;
        foreach ([[], [$cands[0]], [$cands[0], $cands[1]]] as $extras) {
            $o = tourEncoreLineOutcome($state, ['play' => null, 'extras' => $extras]);
            if (!$o['legal'] || !$o['deck_ok'] || $o['clears']) {
                $passiveFails = false;
                break;
            }
        }
        if (!$passiveFails) {
            continue;
        }

        $solver = null;
        $solverIdx = -1;
        $energy = 0;
        foreach ($cands as $i => $no) {
            if ($cost[$no] < TOUR_ENCORE_SOLVER_MIN_COST || $cost[$no] > TOUR_ENCORE_SOLVER_MAX_COST) {
                continue;
            }
            $try = $base;
            $try['hand'] = [$live, $no];
            $try['energy'] = $cost[$no];
            $o = tourEncoreLineOutcome(
                tourEncoreScratchState($try, $cardMap),
                ['play' => ['card' => $no, 'slot' => 'center'], 'extras' => []]
            );
            if ($o['legal'] && $o['deck_ok'] && $o['clears'] && $o['cost'] === $cost[$no]
                && ($o['clears_on_stage'] || !TOUR_ENCORE_SOLUTION_WITHOUT_YELL)) {
                $solver = $no;
                $solverIdx = $i;
                $energy = $cost[$no];
                break;
            }
        }
        if ($solver === null) {
            continue;
        }

        // Wrong answers: Members that can be played with that Energy and never clear on their own,
        // whichever slot they go to. The first few in seeded order are kept as candidates.
        $singles = [];
        $order = array_merge(array_slice($cands, $solverIdx + 1), array_slice($cands, 0, $solverIdx));
        foreach ($order as $no) {
            if (count($singles) >= TOUR_ENCORE_DECOY_CANDIDATES) {
                break;
            }
            if ($ident[$no] === $ident[$solver]) {
                continue;
            }
            $try = $base;
            $try['hand'] = [$live, $no];
            $try['energy'] = $energy;
            $state = tourEncoreScratchState($try, $cardMap);
            $playable = false;
            $clearsAlone = false;
            foreach (TOUR_ENCORE_SLOTS as $slot) {
                $o = tourEncoreLineOutcome($state, ['play' => ['card' => $no, 'slot' => $slot], 'extras' => []]);
                if (!$o['legal']) {
                    continue;
                }
                $playable = true;
                if ($o['clears']) {
                    $clearsAlone = true;
                    break;
                }
            }
            if ($playable && !$clearsAlone) {
                $singles[] = $no;
            }
        }

        // The first pair of them that makes a board which needs its answer.
        $hand = null;
        for ($i = 0, $n = count($singles); $i < $n && $hand === null; $i++) {
            for ($j = $i + 1; $j < $n && $hand === null; $j++) {
                if ($ident[$singles[$i]] === $ident[$singles[$j]]) {
                    continue;
                }
                $tryHand = [$live, $solver, $singles[$i], $singles[$j]];
                $board = $base;
                $board['hand'] = $tryHand;
                $board['energy'] = $energy;
                if (tourEncoreBoardNeedsAnswer(tourEncoreScratchState($board, $cardMap), $solver)) {
                    $hand = $tryHand;
                }
            }
        }
        if ($hand === null) {
            continue;
        }

        tcgRngShuffle($hand, $seed, $stream, $c);
        $otherLives = array_values(array_filter($lives, static fn($no) => $no !== $live));
        if (count($otherLives) >= 2) {
            $bi = tcgRngDraw($seed, $stream, $c, count($otherLives));
            $first = $otherLives[$bi];
            array_splice($otherLives, $bi, 1);
            $banked = [$first, $otherLives[tcgRngDraw($seed, $stream, $c, count($otherLives))]];
        } elseif (count($otherLives) === 1) {
            $banked = [$otherLives[0], $otherLives[0]];
        } else {
            $banked = [$live, $live];
        }

        return [
            'live' => $live,
            'stage' => ['left' => $a, 'right' => $b],
            'hand' => $hand,
            'energy' => $energy,
            'yell_stack' => $stack,
            'banked' => $banked,
            'solution' => ['card' => $solver, 'slot' => 'center'],
        ];
    }
    return null;
}

/**
 * The acceptance rule of a finished board (p1's hand holds the Live, the solving Member and two
 * wrong answers):
 *  - at least 4 single-play lines, at least one of them clears and at most half of them do
 *  - no line draws or Yells past the twelve stacked cards
 *  - no line clears without playing the solving card, also not with two or three plays in a row
 *    (Baton Touch discounts often pay for more than one play)
 */
function tourEncoreBoardNeedsAnswer(array $state, string $solver): bool {
    $lines = tourEncoreEnumerateLines($state);
    if (count($lines) < 4) {
        return false;
    }
    $clearing = 0;
    foreach ($lines as $line) {
        $o = tourEncoreLineOutcome($state, $line);
        if (!$o['legal'] || !$o['deck_ok'] || ($o['clears'] && !tourEncoreLinePlaysCard($line, $solver))) {
            return false;
        }
        if ($o['clears']) {
            $clearing++;
        }
    }
    if ($clearing < 1 || $clearing * 2 > count($lines)) {
        return false;
    }
    foreach (tourEncoreEnumerateMultiLines($state) as $line) {
        $o = tourEncoreLineOutcome($state, $line);
        if (!$o['legal'] || !$o['deck_ok'] || ($o['clears'] && !tourEncoreLinePlaysCard($line, $solver))) {
            return false;
        }
    }
    return true;
}

/**
 * Minimal room state for an Encore plan block (plan.stops[2].encore or a pool encore_fallback):
 * turn 3, CPU went first, it is p1's Main Phase. The deck holds only the twelve stacked cards.
 * Instance ids are "enc_<n>" in a fixed order, so two calls give identical states.
 */
function tourEncoreScratchState(array $encore, array $cardMap): array {
    $n = 0;
    $make = static function (string $no) use ($cardMap, &$n): array {
        $card = $cardMap[$no] ?? null;
        if (!is_array($card)) {
            throw new RuntimeException('Tour Encore: unknown card ' . $no);
        }
        $card['instance_id'] = 'enc_' . (++$n);
        return $card;
    };
    $seat = static fn(string $pid, string $name): array => [
        'id' => $pid,
        'token' => '',
        'name' => $name,
        'deck_choice' => $pid === 'p2' ? 'cpu:easy' : 'tour',
        'deck_label' => null,
        'main_deck' => [],
        'energy_deck' => [],
        'hand' => [],
        'energy_zone' => [],
        'stage' => ['left' => null, 'center' => null, 'right' => null],
        'live_zone' => [],
        'success_lives' => [],
        'waiting_room' => [],
        'score' => 0,
        'ready_mulligan' => true,
        'mulligan_redrawn' => 0,
    ];

    $p1 = $seat('p1', 'Player');
    foreach (['left', 'right'] as $slot) {
        $no = (string)($encore['stage'][$slot] ?? '');
        if ($no === '') {
            continue;
        }
        $card = $make($no);
        $card['active'] = true;
        $p1['stage'][$slot] = $card;
    }
    foreach ($encore['hand'] ?? [] as $no) {
        $p1['hand'][] = $make((string)$no);
    }
    foreach ($encore['yell_stack'] ?? [] as $no) {
        $p1['main_deck'][] = $make((string)$no);
    }
    foreach ($encore['banked'] ?? [] as $no) {
        $p1['success_lives'][] = $make((string)$no);
    }
    $energy = max(0, intval($encore['energy'] ?? 0));
    for ($i = 1; $i <= $energy; $i++) {
        $p1['energy_zone'][] = [
            'instance_id' => 'enc_e' . $i,
            'card_no' => '',
            'card_type' => 'エネルギー',
            'active' => true,
        ];
    }

    return [
        'room_id' => 'ENCORE',
        'status' => 'playing',
        'seq' => 1,
        'turn' => 3,
        'phase' => 'main_second',
        'first_player' => 'p2',
        'active_player' => 'p1',
        'log' => [],
        'tour' => ['goal_live' => (string)($encore['live'] ?? '')],
        'players' => ['p1' => $p1, 'p2' => $seat('p2', 'CPU (Easy)')],
    ];
}

/** card_no comparison that ignores the ASCII / fullwidth plus spelling. */
function tourEncoreSameCardNo(string $a, string $b): bool {
    return str_replace('＋', '+', trim($a)) === str_replace('＋', '+', trim($b));
}

/** Index of the first hand card with that card_no, or -1. */
function tourEncoreHandIndex(array $hand, string $cardNo): int {
    foreach ($hand as $i => $card) {
        if (is_array($card) && tourEncoreSameCardNo((string)($card['card_no'] ?? ''), $cardNo)) {
            return (int)$i;
        }
    }
    return -1;
}

/** The Live this board is about: $state['tour']['goal_live'], else the first Live card in hand. */
function tourEncoreGoalLive(array $state): string {
    $goal = (string)($state['tour']['goal_live'] ?? '');
    if ($goal !== '') {
        return $goal;
    }
    foreach ($state['players'][TOUR_ENCORE_PID]['hand'] ?? [] as $card) {
        if (is_array($card) && isLiveTypeCard($card)) {
            return (string)($card['card_no'] ?? '');
        }
    }
    return '';
}

/**
 * Can p1 make this play right now, and what does it cost? Mirrors the checks of actionPlayMember
 * with the engine's own cost and restriction functions.
 *
 * @param array $play ['card' => card_no, 'slot' => 'left'|'center'|'right', 'baton' => bool (optional)]
 * @return array{legal:bool, reason:string, cost:int, baton:bool, index:int}
 */
function tourEncorePlayCheck(array $state, array $play): array {
    $pid = TOUR_ENCORE_PID;
    $out = ['legal' => false, 'reason' => '', 'cost' => 0, 'baton' => false, 'index' => -1];
    $p = $state['players'][$pid] ?? [];
    $slot = (string)($play['slot'] ?? '');
    if (!in_array($slot, TOUR_ENCORE_SLOTS, true)) {
        $out['reason'] = 'slot';
        return $out;
    }
    $idx = tourEncoreHandIndex($p['hand'] ?? [], (string)($play['card'] ?? ''));
    if ($idx < 0) {
        $out['reason'] = 'not_in_hand';
        return $out;
    }
    $out['index'] = $idx;
    $card = $p['hand'][$idx];
    if (!isMemberCard($card)) {
        $out['reason'] = 'not_member';
        return $out;
    }
    $occupant = $p['stage'][$slot] ?? null;
    $baton = false;
    if ($occupant) {
        $baton = array_key_exists('baton', $play) ? !empty($play['baton']) : true;
        if (stageMemberEnteredThisTurn($occupant, $state)) {
            $out['reason'] = 'entered_this_turn';
            return $out;
        }
        if (!$baton && stageSlotBlocksAdditionalEnterThisTurn($occupant, $state)) {
            $out['reason'] = 'slot_blocked';
            return $out;
        }
    }
    $out['baton'] = $baton;
    if ($baton) {
        if (hsMemberBatonRestricted($occupant, $card) || memberBlocksBaton($occupant)) {
            $out['reason'] = 'baton_restricted';
            return $out;
        }
        if (getEffectiveHandCost($state, $pid, $card) < 1) {
            $out['reason'] = 'baton_cost_zero';
            return $out;
        }
        $cost = computeMemberPlayCostWithBaton($state, $pid, $card, $occupant);
    } else {
        $cost = getEffectiveHandCost($state, $pid, $card);
    }
    $out['cost'] = $cost;
    if ($cost > countActiveEnergyInZone($p)) {
        $out['reason'] = 'energy';
        return $out;
    }
    $out['legal'] = true;
    return $out;
}

/** The plays of a line, in order: 'plays' when given, else the single 'play'. */
function tourEncoreLinePlays(array $line): array {
    if (is_array($line['plays'] ?? null)) {
        return array_values(array_filter($line['plays'], 'is_array'));
    }
    return is_array($line['play'] ?? null) ? [$line['play']] : [];
}

/** True when one of the line's plays is that card. */
function tourEncoreLinePlaysCard(array $line, string $cardNo): bool {
    foreach (tourEncoreLinePlays($line) as $play) {
        if (tourEncoreSameCardNo((string)($play['card'] ?? ''), $cardNo)) {
            return true;
        }
    }
    return false;
}

/**
 * Make one play on $state as the engine does: the replaced Member goes to the Waiting Room, Energy
 * is paid, the card enters the slot. $state is changed only when the play is legal.
 *
 * @return array the tourEncorePlayCheck result
 */
function tourEncoreApplyPlay(array &$state, array $play): array {
    $pid = TOUR_ENCORE_PID;
    $check = tourEncorePlayCheck($state, $play);
    if (!$check['legal']) {
        return $check;
    }
    $slot = (string)$play['slot'];
    $card = $state['players'][$pid]['hand'][$check['index']];
    $occupant = $state['players'][$pid]['stage'][$slot] ?? null;
    if ($occupant) {
        if (!is_array($state['players'][$pid]['waiting_room'] ?? null)) {
            $state['players'][$pid]['waiting_room'] = [];
        }
        $state['players'][$pid]['waiting_room'][] = $occupant;
    }
    payEnergyCostIds($state['players'][$pid], $check['cost']);
    $card['entered_turn'] = intval($state['turn'] ?? 1);
    $card['entered_from_hand'] = true;
    clearMemberWait($card);
    $state['players'][$pid]['stage'][$slot] = $card;
    array_splice($state['players'][$pid]['hand'], $check['index'], 1);
    return $check;
}

/** card_no of every Member in p1's hand, each once, in hand order. */
function tourEncoreHandMembers(array $state): array {
    $members = [];
    foreach ($state['players'][TOUR_ENCORE_PID]['hand'] ?? [] as $card) {
        if (!is_array($card) || !isMemberCard($card)) {
            continue;
        }
        $no = (string)($card['card_no'] ?? '');
        if ($no !== '' && !in_array($no, $members, true)) {
            $members[] = $no;
        }
    }
    return $members;
}

/**
 * Every line with two or more plays in a row (up to $maxPlays), each combined with 0, 1 or 2 of the
 * Members still in hand set face-down beside the Live. The Energy is the solving Member's cost, but
 * Baton Touch discounts often leave room for a second play, so these lines are real: a board is
 * only a puzzle when none of them clears without the solving card.
 *
 * @return array<int,array{play:null, plays:array<int,array>, extras:array<int,string>, live:string}>
 */
function tourEncoreEnumerateMultiLines(array $state, int $maxPlays = 3): array {
    $pid = TOUR_ENCORE_PID;
    $live = tourEncoreGoalLive($state);
    $lines = [];
    $walk = static function (array $st, array $seq) use (&$walk, &$lines, $live, $maxPlays, $pid): void {
        $members = tourEncoreHandMembers($st);
        if (count($seq) >= 2) {
            $sets = [[]];
            foreach ($members as $no) {
                $sets[] = [$no];
            }
            for ($i = 0, $n = count($members); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $sets[] = [$members[$i], $members[$j]];
                }
            }
            foreach ($sets as $extras) {
                $lines[] = ['play' => null, 'plays' => $seq, 'extras' => $extras, 'live' => $live];
            }
        }
        if (count($seq) >= $maxPlays) {
            return;
        }
        foreach ($members as $no) {
            foreach (TOUR_ENCORE_SLOTS as $slot) {
                $occupied = !empty($st['players'][$pid]['stage'][$slot]);
                foreach ($occupied ? [true, false] : [false] as $baton) {
                    $play = ['card' => $no, 'slot' => $slot, 'baton' => $baton];
                    $next = $st;
                    if (tourEncoreApplyPlay($next, $play)['legal']) {
                        $walk($next, array_merge($seq, [$play]));
                        break;
                    }
                }
            }
        }
    };
    $walk($state, []);
    return $lines;
}

/**
 * Every line of the board: no play, or one legal play (each hand Member to each Stage slot; an
 * occupied slot is a Baton Touch, or a plain replacement when Baton Touch is not allowed), each
 * combined with 0, 1 or 2 of the remaining hand Members set face-down beside the Live.
 *
 * @return array<int,array{play:?array, extras:array<int,string>, live:string}>
 */
function tourEncoreEnumerateLines(array $state): array {
    $pid = TOUR_ENCORE_PID;
    $live = tourEncoreGoalLive($state);
    $members = [];
    foreach ($state['players'][$pid]['hand'] ?? [] as $card) {
        if (!is_array($card) || !isMemberCard($card)) {
            continue;
        }
        $no = (string)($card['card_no'] ?? '');
        if ($no !== '' && !in_array($no, $members, true)) {
            $members[] = $no;
        }
    }

    $plays = [null];
    foreach ($members as $no) {
        foreach (TOUR_ENCORE_SLOTS as $slot) {
            $occupied = !empty($state['players'][$pid]['stage'][$slot]);
            foreach ($occupied ? [true, false] : [false] as $baton) {
                $check = tourEncorePlayCheck($state, ['card' => $no, 'slot' => $slot, 'baton' => $baton]);
                if ($check['legal']) {
                    $plays[] = ['card' => $no, 'slot' => $slot, 'baton' => $baton];
                    break;
                }
            }
        }
    }

    $lines = [];
    foreach ($plays as $play) {
        $rest = array_values(array_filter(
            $members,
            static fn($no) => $play === null || $no !== $play['card']
        ));
        $sets = [[]];
        foreach ($rest as $no) {
            $sets[] = [$no];
        }
        for ($i = 0, $n = count($rest); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $sets[] = [$rest[$i], $rest[$j]];
            }
        }
        foreach ($sets as $extras) {
            $lines[] = ['play' => $play, 'extras' => $extras, 'live' => $live];
        }
    }
    return $lines;
}

/**
 * Work one line out on a scratch copy of the prepared state, with the engine's own functions:
 * play cost (computeMemberPlayCostWithBaton / getEffectiveHandCost), Yell size
 * (computeYellRevealCount), the Stage heart pool (collectStageHeartPoolForYellResolve), Blade Heart
 * icons (getHeartIconsFromBladeHeart), the Live's requirement (liveHeartRequirementsForCheck) and
 * the heart check itself (checkHearts).
 *
 * Sequence, as the engine does it: each play (the replaced Member goes to the Waiting Room, Energy is
 * paid); the Live and each extra card leave the hand and one card is drawn per card set
 * (d = 1 + extras); extra Members leave Live storage for the Waiting Room; the next n deck cards are
 * revealed for Yell; the Stage hearts plus the Yell cards' Blade Hearts must pay the Live.
 *
 * @return array{legal:bool, clears:bool, clears_on_stage:bool, reason:string, cost:int, draws:int,
 *               yell:int, deck_ok:bool, hearts:array<int,string>, required:array}
 *   legal    false when the line cannot be played (then clears is false and reason says why)
 *   clears_on_stage  true when the Stage hearts alone pay the Live, whatever the Yell reveals
 *   deck_ok  false when the line draws or Yells past the end of main_deck; the engine would refresh
 *            the deck from the Waiting Room there, which this predictor does not model
 */
function tourEncoreLineOutcome(array $state, array $line): array {
    $pid = TOUR_ENCORE_PID;
    $out = [
        'legal' => false, 'clears' => false, 'clears_on_stage' => false, 'reason' => '', 'cost' => 0,
        'draws' => 0, 'yell' => 0, 'deck_ok' => true, 'hearts' => [], 'required' => [],
    ];
    if (!is_array($state['players'][$pid] ?? null)) {
        $out['reason'] = 'no_player';
        return $out;
    }
    foreach (['hand', 'energy_zone', 'main_deck', 'waiting_room', 'live_zone'] as $zone) {
        if (!is_array($state['players'][$pid][$zone] ?? null)) {
            $state['players'][$pid][$zone] = [];
        }
        $state['players'][$pid][$zone] = array_values($state['players'][$pid][$zone]);
    }

    // 1. The play, or the plays in order.
    foreach (tourEncoreLinePlays($line) as $play) {
        $check = tourEncoreApplyPlay($state, $play);
        $out['cost'] += $check['cost'];
        if (!$check['legal']) {
            $out['reason'] = $check['reason'];
            return $out;
        }
    }

    // 2. The Live and the extra cards go into Live storage; one draw per card set.
    $liveNo = (string)($line['live'] ?? '');
    if ($liveNo === '') {
        $liveNo = tourEncoreGoalLive($state);
    }
    $liveIdx = tourEncoreHandIndex($state['players'][$pid]['hand'], $liveNo);
    if ($liveNo === '' || $liveIdx < 0 || !isLiveTypeCard($state['players'][$pid]['hand'][$liveIdx])) {
        $out['reason'] = 'no_live';
        return $out;
    }
    $live = $state['players'][$pid]['hand'][$liveIdx];
    array_splice($state['players'][$pid]['hand'], $liveIdx, 1);
    $live['live_slot'] = 0;
    $state['players'][$pid]['live_zone'][] = $live;

    $extras = array_values($line['extras'] ?? []);
    if (count($extras) > 2) {
        $out['reason'] = 'storage_full';
        return $out;
    }
    foreach ($extras as $no) {
        $idx = tourEncoreHandIndex($state['players'][$pid]['hand'], (string)$no);
        if ($idx < 0 || !isMemberCard($state['players'][$pid]['hand'][$idx])) {
            $out['reason'] = 'extra_not_in_hand';
            return $out;
        }
        // A Member set as a bluff is revealed and goes to the Waiting Room before the Yell.
        $state['players'][$pid]['waiting_room'][] = $state['players'][$pid]['hand'][$idx];
        array_splice($state['players'][$pid]['hand'], $idx, 1);
    }
    $out['legal'] = true;

    $draws = 1 + count($extras);
    $out['draws'] = $draws;
    $deck = $state['players'][$pid]['main_deck'];
    $drawn = array_slice($deck, 0, $draws);
    if (count($drawn) < $draws) {
        $out['deck_ok'] = false;
    }
    $deck = array_slice($deck, count($drawn));
    $state['players'][$pid]['hand'] = array_merge($state['players'][$pid]['hand'], $drawn);
    $state['players'][$pid]['main_deck'] = $deck;

    // 3. Yell.
    $yellCount = computeYellRevealCount($state, $pid);
    $out['yell'] = $yellCount;
    $yell = array_slice($deck, 0, $yellCount);
    if (count($yell) < $yellCount) {
        $out['deck_ok'] = false;
    }

    // 4. Hearts.
    $hearts = collectStageHeartPoolForYellResolve($state, $pid);
    $stageHearts = $hearts;
    foreach ($yell as $yc) {
        foreach ($yc['blade_hearts'] ?? [] as $bh) {
            $type = is_string($bh) ? $bh : (string)($bh['type'] ?? '');
            if ($type === 'draw' || $type === 'score') {
                continue;
            }
            $hearts = array_merge($hearts, getHeartIconsFromBladeHeart($bh));
        }
    }
    $required = liveHeartRequirementsForCheck($state, $pid, $live);
    $out['hearts'] = $hearts;
    $out['required'] = $required;
    $out['clears'] = (bool)checkHearts($hearts, $required)[0];
    $out['clears_on_stage'] = (bool)checkHearts($stageHearts, $required)[0];
    return $out;
}

/** True when the line can be played and the Live is cleared. See tourEncoreLineOutcome. */
function tourEncoreLineClears(array $state, array $line): bool {
    $o = tourEncoreLineOutcome($state, $line);
    return $o['legal'] && $o['clears'];
}
