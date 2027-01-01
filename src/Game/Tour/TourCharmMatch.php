<?php
/**
 * Live Tour — what the charm of a run does in a match: how the room starts (tourCharmRoomSetup,
 * called when the room is built) and the charms the player uses during the match
 * (tourCharmMatchAction, the room action "tour_charm").
 *
 * The room keeps under $state['tour']:
 *   head    {p1, p2}   Success Lives each seat started with
 *   bond    {name: n}  Lives the player won with a Member of that name on Stage
 *   surplus n          surplus Hearts of the rounds in which the player won a Live
 *   charm   {id, lv, active, left, used, swaps[]}  the charm, when the run carries one
 */

/** Stage slots of a seat that hold no Member. */
function tourCharmFreeSlots(array $player): array {
    $out = [];
    foreach (TOUR_PLAN_STAGE_SLOTS as $slot) {
        if (!is_array($player['stage'][$slot] ?? null)) {
            $out[] = $slot;
        }
    }
    return $out;
}

/** Run $fn on every card of a seat that is in its deck, hand or on its Stage. */
function tourCharmEachCard(array &$player, callable $fn): void {
    foreach (['main_deck', 'hand'] as $zone) {
        foreach ($player[$zone] ?? [] as $i => $card) {
            if (is_array($card)) {
                $fn($player[$zone][$i]);
            }
        }
    }
    foreach ($player['stage'] ?? [] as $slot => $card) {
        if (is_array($card)) {
            $fn($player['stage'][$slot]);
        }
    }
}

/** Move the Member of the deck at $at onto a free Stage slot. False when there is no room. */
function tourCharmDeckToStage(array &$player, int $at): bool {
    $free = tourCharmFreeSlots($player);
    if (!$free || !isset($player['main_deck'][$at]) || !isMemberCard($player['main_deck'][$at])) {
        return false;
    }
    $card = $player['main_deck'][$at];
    array_splice($player['main_deck'], $at, 1);
    $card['active'] = true;
    $player['stage'][$free[0]] = $card;
    return true;
}

/** Deck positions of the seat's Members, most expensive first (ties: nearer the top first). */
function tourCharmDeckMembersByCost(array $player, string $zone = 'main_deck'): array {
    $costs = [];
    foreach ($player[$zone] ?? [] as $i => $card) {
        if (is_array($card) && isMemberCard($card)) {
            $costs[$i] = intval($card['cost'] ?? 0);
        }
    }
    arsort($costs);
    // arsort is not stable across equal values on every PHP build: order ties by position.
    $keys = array_keys($costs);
    usort($keys, static fn(int $a, int $b): int => ($costs[$b] <=> $costs[$a]) ?: ($a <=> $b));
    return $keys;
}

/** True when $card is a Member a charm's second effect is about. */
function tourCharmSubFits(array $card, array $sub): bool {
    if (!isMemberCard($card) || intval($card['cost'] ?? 0) < intval($sub['min'] ?? 0)) {
        return false;
    }
    if (isset($sub['unit'])) {
        return tourUnitKey((string)($card['subunit'] ?? '')) === $sub['unit'];
    }
    return in_array($sub['group'], array_merge([(string)($card['group'] ?? '')],
        array_map('strval', is_array($card['extra_groups'] ?? null) ? $card['extra_groups'] : [])), true);
}

/** The charm's second effect on a fresh room. $energy(seat, n) readies n more Energy for the seat. */
function tourCharmSubSetup(array &$p1, array $sub, callable $energy): void {
    $fits = static fn(array $card): bool => tourCharmSubFits($card, $sub);
    switch ($sub['t']) {
        case 'blade':
        case 'bladeBig':
        case 'cost':
        case 'costBig':
            $mod = ['type' => strncmp($sub['t'], 'blade', 5) === 0 ? 'blade' : 'discount', 'value' => 1, 'color' => ''];
            tourCharmEachCard($p1, static function (array &$card) use ($fits, $mod): void {
                if ($fits($card)) {
                    tourApplyCardMod($card, $mod);
                }
            });
            break;
        case 'hand':
        case 'handBig':
            // Each one missing trades places with another Member of the hand (never with a Live).
            for ($have = count(array_filter($p1['hand'], $fits)); $have < $sub['n']; $have++) {
                $from = null;
                foreach ($p1['main_deck'] as $i => $card) {
                    if ($fits($card)) {
                        $from = $i;
                        break;
                    }
                }
                $to = null;
                foreach ($p1['hand'] as $i => $card) {
                    if (isMemberCard($card) && !$fits($card) && empty($card['tour_guest'])) {
                        $to = $i;
                    }
                }
                if ($from === null || $to === null) {
                    break;
                }
                [$p1['hand'][$to], $p1['main_deck'][$from]] = [$p1['main_deck'][$from], $p1['hand'][$to]];
            }
            break;
        case 'energy':
            if (count(array_filter($p1['hand'], $fits)) >= $sub['n']) {
                $energy($p1, 1);
            }
            break;
    }
}

/**
 * Apply the run's charm to a freshly built room and note what the match must remember.
 * Call it last, after tourApplyRoomFields.
 */
function tourCharmRoomSetup(array $state, array $run, array $ps, array $allCards, string $seed, bool $encore = false): array {
    $c = tourCharm($run);
    $p1 = &$state['players']['p1'];
    $p2 = &$state['players']['p2'];
    $kind = (string)($ps['kind'] ?? '');
    if ($c !== null && !$encore) {
        $lv = $c['lv'];
        $n = 0;
        $P = static fn(string $key): int => tourCharmP($run, $c['id'], $key);
        // 1 = ordinary opponents only, 2 = strong ones too, 3 = headliners too.
        $reach = static fn(int $r): bool => $r >= 3 || ($r === 2 && $kind !== 'boss') || ($r === 1 && !in_array($kind, ['boss', 'elite'], true));
        $draw = static function (array &$p, int $count): void {
            [$drawn, $rest] = drawCards($p['main_deck'], $count);
            $p['main_deck'] = $rest;
            foreach ($drawn as $card) {
                $p['hand'][] = $card;
            }
        };
        $energy = static function (array &$p, int $count): void {
            [$drawn, $rest] = drawCards($p['energy_deck'], $count);
            $p['energy_deck'] = $rest;
            foreach ($drawn as $e) {
                $e['active'] = true;
                $p['energy_zone'][] = $e;
            }
        };
        switch ($c['id']) {
            case 'honoka':
                if (intval($run['stamina'] ?? 0) <= 1) {
                    $energy($p1, 1);
                    $draw($p1, $P('cards'));
                    if ($P('stage') > 0) {
                        foreach (tourCharmDeckMembersByCost($p1) as $at) {
                            if (intval($p1['main_deck'][$at]['cost'] ?? 0) <= TOUR_PLAYER_STAGE_MAX_COST) {
                                tourCharmDeckToStage($p1, $at);
                                break;
                            }
                        }
                    }
                }
                break;
            case 'maki':
                $lives = [];
                foreach (['main_deck', 'hand'] as $zone) {
                    foreach ($p1[$zone] as $i => $card) {
                        if (is_array($card) && !isMemberCard($card) && isset($card['score'])) {
                            $lives[] = [$zone, $i, intval($card['score'])];
                        }
                    }
                }
                usort($lives, static fn(array $a, array $b): int => $b[2] <=> $a[2]);
                foreach (array_slice($lives, 0, $P('n')) as [$zone, $i]) {
                    tourApplyCardMod($p1[$zone][$i], ['type' => 'score', 'value' => 1, 'color' => '']);
                }
                break;
            case 'dia':
                // The opponent's most expensive Members sink to the bottom of its deck.
                $at = array_slice(tourCharmDeckMembersByCost($p2), 0, $P('n'));
                $sunk = [];
                foreach ($at as $i) {
                    $sunk[] = $p2['main_deck'][$i];
                    unset($p2['main_deck'][$i]);
                }
                $p2['main_deck'] = array_merge(array_values($p2['main_deck']), $sunk);
                break;
            case 'kasumi':
                $at = array_slice(tourCharmDeckMembersByCost($p2, 'hand'), 0, $P('n'));
                $back = [];
                foreach ($at as $i) {
                    $back[] = $p2['hand'][$i];
                    unset($p2['hand'][$i]);
                }
                $p2['hand'] = array_values($p2['hand']);
                $draw($p2, count($back));
                $p2['main_deck'] = array_merge($p2['main_deck'], $back);
                break;
            case 'setsuna':
                $min = $P('cost');
                tourCharmEachCard($p1, static function (array &$card) use ($min): void {
                    if (isMemberCard($card) && intval($card['cost'] ?? 0) >= $min) {
                        tourApplyCardMod($card, ['type' => 'blade', 'value' => 1, 'color' => '']);
                    }
                });
                break;
            case 'shioriko':
                // The opening hand is sure to hold a Live, and from level 2 cheap Members: each one
                // missing trades places with a hand card that is not needed.
                $isLive = static fn(array $card): bool => !isMemberCard($card);
                $isCheap = static fn(array $card): bool => isMemberCard($card) && intval($card['cost'] ?? 0) <= TOUR_PLAYER_STAGE_MAX_COST;
                $ensure = static function (callable $want, int $count, callable $keep) use (&$p1): void {
                    $have = count(array_filter($p1['hand'], $want));
                    for (; $have < $count; $have++) {
                        $from = null;
                        foreach ($p1['main_deck'] as $i => $card) {
                            if ($want($card)) {
                                $from = $i;
                                break;
                            }
                        }
                        $to = null;
                        $kept = 0;
                        for ($i = count($p1['hand']) - 1; $i >= 0; $i--) {
                            if ($want($p1['hand'][$i]) || ($keep($p1['hand'][$i]) && $kept++ < 1)) {
                                continue;
                            }
                            $to = $i;
                            break;
                        }
                        if ($from === null || $to === null) {
                            return;
                        }
                        $tmp = $p1['hand'][$to];
                        $p1['hand'][$to] = $p1['main_deck'][$from];
                        $p1['main_deck'][$from] = $tmp;
                    }
                };
                $ensure($isLive, 1, static fn(array $card): bool => false);
                $ensure($isCheap, $P('members'), $isLive);
                break;
            case 'mia':
                $min = $P('cost');
                $big = $P('big') > 0;
                tourCharmEachCard($p1, static function (array &$card) use ($min, $big): void {
                    $cost = intval($card['cost'] ?? 0);
                    if (isMemberCard($card) && $cost >= $min) {
                        tourApplyCardMod($card, ['type' => 'discount', 'value' => ($big && $cost >= 15) ? 2 : 1, 'color' => '']);
                    }
                });
                break;
            case 'keke':
                $group = (string)($run['group'] ?? '');
                $blade = $P('blade') > 0;
                tourCharmEachCard($p1, static function (array &$card) use ($group, $blade): void {
                    $groups = array_merge([(string)($card['group'] ?? '')], array_map('strval', is_array($card['extra_groups'] ?? null) ? $card['extra_groups'] : []));
                    if (!isMemberCard($card) || $group === '' || in_array($group, $groups, true)) {
                        return;
                    }
                    if (intval($card['cost'] ?? 0) >= 2) {
                        tourApplyCardMod($card, ['type' => 'discount', 'value' => 1, 'color' => '']);
                    }
                    if ($blade) {
                        tourApplyCardMod($card, ['type' => 'blade', 'value' => 1, 'color' => '']);
                    }
                });
                break;
            case 'sumire':
                $max = $P('cost');
                foreach (tourCharmDeckMembersByCost($p1) as $at) {
                    if (intval($p1['main_deck'][$at]['cost'] ?? 0) <= $max) {
                        tourCharmDeckToStage($p1, $at);
                        break;
                    }
                }
                break;
            case 'mei':
                if ($reach($P('reach')) && count($p2['energy_zone']) > 1) {
                    $p2['energy_deck'][] = array_pop($p2['energy_zone']);
                }
                break;
            case 'rurino':
                $charge = tourCharmCount($run, 'charge');
                $energy($p1, $P(['a', 'b', 'c'][$charge] ?? 'none'));
                break;
            case 'tsuzuri':
                $at = [];
                foreach ($p1['hand'] as $i => $card) {
                    if (is_array($card) && isMemberCard($card) && intval($card['cost'] ?? 0) >= 2) {
                        $at[] = $i;
                    }
                }
                if ($at) {
                    $i = $at[tcgRngDraw($seed, 'charm:palette', $n, count($at))];
                    tourApplyCardMod($p1['hand'][$i], ['type' => 'discount', 'value' => min($P('n'), intval($p1['hand'][$i]['cost'])), 'color' => '']);
                }
                break;
            case 'anju':
                // A copy of the opponent's most expensive Member, for this match only.
                $best = null;
                foreach (array_merge($p2['main_deck'], $p2['hand'], array_values(array_filter($p2['stage'], 'is_array'))) as $card) {
                    if (is_array($card) && isMemberCard($card) && ($best === null || intval($card['cost'] ?? 0) > intval($best['cost'] ?? 0))) {
                        $best = $card;
                    }
                }
                if ($best !== null) {
                    $copy = tourMakeCards($allCards, [(string)$best['card_no']])[0] ?? null;
                    if (is_array($copy)) {
                        tourApplyCardMod($copy, ['type' => 'discount', 'value' => min($P('n'), intval($copy['cost'] ?? 0)), 'color' => '']);
                        $copy['tour_guest'] = true;
                        $p1['hand'][] = $copy;
                    }
                }
                break;
            case 'erena':
                if ($reach($P('reach'))) {
                    $left = $P('n');
                    foreach (array_reverse(TOUR_PLAN_STAGE_SLOTS) as $slot) {
                        if ($left > 0 && is_array($p2['stage'][$slot] ?? null)) {
                            $card = $p2['stage'][$slot];
                            unset($card['active']);
                            $p2['stage'][$slot] = null;
                            $p2['main_deck'][] = $card;
                            $left--;
                        }
                    }
                }
                break;
            case 'leah':
                $by = $P('by');
                $left = $P('n');
                foreach ($p2['hand'] as $i => $card) {
                    if ($left > 0 && is_array($card) && isMemberCard($card)) {
                        $p2['hand'][$i]['cost'] = intval($card['cost'] ?? 0) + $by;
                        $left--;
                    }
                }
                break;
            case 'tsubasa':
                // Both seats start one Success Live nearer the end (never more than two).
                foreach (['p1', 'p2'] as $pid) {
                    $p = &$state['players'][$pid];
                    if (count($p['success_lives']) >= 2) {
                        continue;
                    }
                    // The deck is already shuffled, so the Live nearest the bottom is a random one
                    // (not the lowest score: an upgraded low-score Live must stay worth having).
                    $pick = null;
                    foreach ($p['main_deck'] as $i => $card) {
                        if (is_array($card) && !isMemberCard($card)) {
                            $pick = $i;
                        }
                    }
                    if ($pick !== null) {
                        $p['success_lives'][] = $p['main_deck'][$pick];
                        array_splice($p['main_deck'], $pick, 1);
                    }
                    unset($p);
                }
                break;
            case 'kosuzu':
                if ($P('card') > 0 && is_array($run['retry'] ?? null)) {
                    $draw($p1, $P('card'));
                }
                break;
        }
        unset($lv);
        $sub = tourCharmSub($run);
        if ($sub !== null) {
            tourCharmSubSetup($p1, $sub, $energy);
        }
    }
    // What the charm's own card changes gave earlier in the Tour (kept apart from bought changes).
    if (!$encore && !empty($run['charm_mods'])) {
        tourApplyRunMods($p1, ['mods' => $run['charm_mods']] + $run);
    }
    unset($p1, $p2);
    $state['tour']['head'] = [
        'p1' => count($state['players']['p1']['success_lives'] ?? []),
        'p2' => count($state['players']['p2']['success_lives'] ?? []),
    ];
    $state['tour']['bond'] = [];
    $state['tour']['surplus'] = 0;
    if ($c !== null) {
        $active = $encore ? '' : (string)(TOUR_CHARMS[$c['id']]['active'] ?? '');
        $left = 0;
        if ($active !== '') {
            $left = $c['id'] === 'nozomi' ? tourCharmP($run, 'nozomi', 'match_uses') : tourCharmUses($run)[1];
        }
        $state['tour']['charm'] = ['id' => $c['id'], 'lv' => $c['lv'], 'active' => $active, 'left' => $left, 'used' => 0, 'swaps' => []];
    }
    return $state;
}

/**
 * A Live was won in a Tour room: remember who stood on the player's Stage (bond) and the surplus
 * Hearts of the round (once a turn). Called by the Live judge for every Live placed.
 */
function tourCharmNoteLiveWon(array &$state, string $winnerId): void {
    if ($winnerId !== 'p1' || !is_array($state['tour'] ?? null) || ($state['tour']['kind'] ?? '') === 'encore') {
        return;
    }
    foreach ($state['players']['p1']['stage'] ?? [] as $card) {
        if (!is_array($card)) {
            continue;
        }
        $name = tourCharmNameKey((string)($card['name'] ?? ''));
        if ($name !== '') {
            $state['tour']['bond'][$name] = intval($state['tour']['bond'][$name] ?? 0) + 1;
        }
    }
    $turn = intval($state['turn'] ?? 0);
    if (intval($state['tour']['surplus_turn'] ?? -1) !== $turn) {
        $state['tour']['surplus_turn'] = $turn;
        $state['tour']['surplus'] = intval($state['tour']['surplus'] ?? 0) + max(0, intval($state['_live_excess_hearts']['p1'] ?? 0));
    }
}

/**
 * The room action "tour_charm": the player uses the run's charm, in their own Main Phase with no
 * choice open. $data['slot'] names the Stage position for the charms that need one.
 *
 * @throws Exception with a plain message when it cannot be used now
 */
function tourCharmMatchAction(array $state, string $pid, array $data): array {
    $ch = $state['tour']['charm'] ?? null;
    if ($pid !== 'p1' || !is_array($ch) || ($ch['active'] ?? '') === '') {
        throw new Exception('No charm to use');
    }
    validateTurn($state, $pid, 'main');
    assertNoPendingPromptForPhaseAdvance($state);
    if (intval($ch['left'] ?? 0) <= 0) {
        throw new Exception('The charm has no use left');
    }
    $id = (string)$ch['id'];
    $lv = max(1, min(3, intval($ch['lv'] ?? 1)));
    $P = static fn(string $key): int => intval(TOUR_CHARMS[$id]['p'][$key][$lv - 1] ?? 0);
    $slot = (string)($data['slot'] ?? '');
    $me = &$state['players']['p1'];
    $opp = &$state['players']['p2'];
    $name = (string)($me['name'] ?? '');
    $cardName = static fn(array $card): string => (string)($card['name_en'] ?? $card['name'] ?? '');
    switch ($id) {
        case 'umi':
            if (!in_array($slot, TOUR_PLAN_STAGE_SLOTS, true) || !is_array($opp['stage'][$slot] ?? null)) {
                throw new Exception('Choose a Member on the opponent\'s Stage');
            }
            $card = stripStageWaitState($opp['stage'][$slot]);
            $opp['stage'][$slot] = null;
            $opp['hand'][] = $card;
            $msg = $name . ' used a charm: "' . $cardName($card) . '" returns to its owner\'s hand.';
            break;
        case 'shizuku':
            if (!in_array($slot, TOUR_PLAN_STAGE_SLOTS, true) || !is_array($me['stage'][$slot] ?? null) || !is_array($opp['stage'][$slot] ?? null)) {
                throw new Exception('Both Stages need a Member in that position');
            }
            $mine = stripStageWaitState($me['stage'][$slot]);
            $theirs = stripStageWaitState($opp['stage'][$slot]);
            if (!empty($mine['tour_guest'])) {
                throw new Exception('That Member cannot be traded');
            }
            $mine['active'] = true;
            $theirs['active'] = true;
            $state['tour']['charm']['swaps'][] = ['give' => (string)($mine['card_no'] ?? ''), 'take' => (string)($theirs['card_no'] ?? '')];
            // The card given keeps nothing of the run: its changes stay behind.
            if ($P('blade') > 0) {
                tourApplyCardMod($theirs, ['type' => 'blade', 'value' => 1, 'color' => '']);
            }
            $me['stage'][$slot] = $theirs;
            $opp['stage'][$slot] = $mine;
            $msg = $name . ' used a charm: "' . $cardName($mine) . '" and "' . $cardName($theirs) . '" trade places.';
            break;
        case 'nozomi':
            $count = count($me['hand']);
            if ($count <= 0) {
                throw new Exception('No cards in hand');
            }
            $hand = $me['hand'];
            $me['hand'] = [];
            unset($me, $opp);
            putCardsOnMainDeckBottom($state, 'p1', $hand);
            drawCardsForPlayer($state, 'p1', $count + $P('extra'));
            $msg = $name . ' used a charm: the hand goes under the deck and ' . ($count + $P('extra')) . ' cards are drawn.';
            break;
        case 'sayaka':
            $n = activateEnergyForPlayer($me, $P('n'));
            if ($n <= 0) {
                throw new Exception('No used Energy to ready');
            }
            $msg = $name . ' used a charm: ' . $n . ' Energy readied.';
            break;
        default:
            throw new Exception('No charm to use');
    }
    unset($me, $opp);
    $state['tour']['charm']['left'] = intval($ch['left']) - 1;
    $state['tour']['charm']['used'] = intval($ch['used'] ?? 0) + 1;
    // Like every action that changes the board: without this the players' screens see "nothing new".
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    return addLog($state, $msg, 'good');
}
