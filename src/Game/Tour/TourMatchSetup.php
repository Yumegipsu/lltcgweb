<?php
/**
 * Live Tour — building the room for a stop.
 *
 * Everything on the board comes from the run document (deck, plan, stop, attempt). Nothing is read
 * from the request. The builders return a complete room state and do not save it.
 *
 * Seeds: the match seed is "<code>#<stop>#<attempt>". Opening order uses the streams
 * "open:p1:main", "open:p1:energy", "open:p2:main", "open:p2:energy" and "spot", each from counter 0,
 * so the same run, stop and attempt always give the same opening hands and deck order. The room keeps
 * the seed in $state['rng'] for the shuffles made later (the mulligan).
 *
 * Room fields set here (all read by hooks that do nothing when the field is absent):
 *   tour               {run_id, stop, attempt, kind, venue, total, passive_cpu, goal_live}
 *   rng                {v, seed, c}            never sent to a client
 *   turn_limit, turn_limit_loser               Encore only
 *   _missions_applied  true                    the room pays no per-match rewards
 *   cpu_solo, cpu_difficulty, game_mode
 *
 * Needs the rules engine (api.php) to be loaded.
 */

require_once __DIR__ . '/../SeededRng.php';
require_once __DIR__ . '/TourRun.php';

/** Cards dealt as the opening hand. The newest drafted card is placed among them. */
require_once __DIR__ . '/TourCharmMatch.php';

const TOUR_OPENING_HAND = 6;
/** Cards the Stage Fright item takes out of the opponent's opening hand. */
const TOUR_ITEM_STAGE_FRIGHT_CARDS = 2;
/** Main-deck cards of the player in an Encore room: 12 stacked cards and 40 below them. */
const TOUR_ENCORE_DECK_SIZE = 52;
const TOUR_ENCORE_TURN = 3;

/**
 * The player's name as it is kept in the run: no control characters, at most 24 characters, NOT
 * escaped. A name the engine would read as a CPU seat (it contains "CPU" or starts with "COM")
 * becomes "Player", otherwise the room would stop being a CPU solo match.
 */
function tourCleanName(string $raw): string {
    if (function_exists('mb_scrub')) {
        $raw = mb_scrub($raw, 'UTF-8');
    }
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw) ?? '');
    $name = trim(function_exists('mb_substr') ? mb_substr($name, 0, 24, 'UTF-8') : substr($name, 0, 24));
    if ($name === '' || isCpuPlayer(['name' => $name, 'deck_choice' => 'x'])
        || isCpuPlayer(['name' => htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'deck_choice' => 'x'])) {
        return 'Player';
    }
    return $name;
}

/**
 * Display name for the human seat of a room, from the name kept in the run: HTML-escaped once, like
 * every other room name.
 */
function tourSafeName(string $raw): string {
    return htmlspecialchars(tourCleanName($raw), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * "<code>#<stop>#<attempt>", plus "#r<n>" once the stop was restarted n times with a new shuffle
 * (its room was lost long after it started; see tourRunSettle).
 */
function tourMatchSeed(array $run, int $stop, int $attempt): string {
    // Stops are numbered per map, so a later map adds its number: no two stops share a shuffle.
    $leg = tourRunLeg($run);
    $seed = (string)$run['seed'] . ($leg > 0 ? '~m' . $leg : '') . '#' . $stop . '#' . $attempt;
    $reroll = intval($run['reroll'][$stop] ?? 0);
    return $reroll > 0 ? $seed . '#r' . $reroll : $seed;
}

/** Catalog card for a card_no (either spelling of the plus sign), or null. */
function tourCatalogCard(array $cardMap, string $cardNo): ?array {
    foreach (tcgCardNoLookupKeys($cardNo) as $key) {
        if (isset($cardMap[$key]) && is_array($cardMap[$key])) {
            return $cardMap[$key];
        }
    }
    return null;
}

/**
 * Take $count Live cards out of a deck list to start the match as Success Lives. With a seed the
 * pick is random (stream $stream), so any Live of the deck can be the one set aside and an upgrade
 * on a low-score Live is not wasted; without one it is lowest printed score first, ties by position.
 * The list keeps its order.
 *
 * @param array $list        card_no list, changed in place
 * @param array $keepIndexes positions to pass over while other Lives are available (the newest
 *                           drafted card, so it stays in the deck)
 * @return array<int,string> the card_no taken, in the order they were chosen
 */
function tourBankSuccessLives(array &$list, int $count, array $cardMap, array $keepIndexes = [], ?string $seed = null, string $stream = 'bank'): array {
    $list = array_values($list);
    if ($count <= 0) {
        return [];
    }
    $keep = array_flip(array_map('intval', $keepIndexes));
    $cands = [];
    foreach ($list as $i => $no) {
        $card = tourCatalogCard($cardMap, (string)$no);
        if ($card !== null && ($card['card_type'] ?? '') === 'ライブ') {
            $cands[] = [isset($keep[$i]) ? 1 : 0, intval($card['score'] ?? 0), $i];
        }
    }
    if ($seed !== null) {
        // Random order among the Lives; the ones to keep still go last.
        $c = 0;
        tcgRngShuffle($cands, $seed, $stream, $c);
        usort($cands, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    } else {
        usort($cands, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
    }
    $taken = [];
    $drop = [];
    foreach (array_slice($cands, 0, $count) as [, , $i]) {
        $taken[] = (string)$list[$i];
        $drop[$i] = true;
    }
    if (count($taken) < $count) {
        throw new RuntimeException('Tour room: the deck has too few Live cards to start with');
    }
    $rest = [];
    foreach ($list as $i => $no) {
        if (!isset($drop[$i])) {
            $rest[] = $no;
        }
    }
    $list = $rest;
    return $taken;
}

/** A Member the player starts with on Stage costs at most this much. */
const TOUR_PLAYER_STAGE_MAX_COST = 4;

/**
 * The Members the player starts a match with on Stage, taken out of $list (the deck list, changed in
 * place): one in the centre with the Opening Act run upgrade, and one more when this match's
 * Rehearsal roll succeeds (stream "pstage:roll", the account's chance when the run began). Each is a
 * seeded pick (stream "pstage") among the deck's Members costing at most TOUR_PLAYER_STAGE_MAX_COST,
 * or among its cheapest Members when it has none. The newest drafted card ($keepNo) is passed over
 * while another Member is available.
 *
 * @return array<string,string> slot => card_no
 */
function tourPlayerStageCards(array $run, array &$list, array $cardMap, string $seed, ?string $keepNo): array {
    $count = tourRunHasPerk($run, 'opening_act') ? 1 : 0;
    $pct = TOUR_META_REHEARSAL_PCT[tourMetaLevels($run['meta'] ?? [])['rehearsal']];
    if ($pct > 0) {
        $c = 0;
        if (tcgRngDraw($seed, 'pstage:roll', $c, 100) < $pct) {
            $count++;
        }
    }
    $out = [];
    $c = 0;
    for ($n = 0; $n < $count; $n++) {
        $list = array_values($list);
        $costs = [];
        foreach ($list as $i => $no) {
            $card = tourCatalogCard($cardMap, (string)$no);
            if ($card !== null && ($card['card_type'] ?? '') === 'メンバー') {
                $costs[$i] = intval($card['cost'] ?? 0);
            }
        }
        if (!$costs) {
            break;
        }
        $cap = max(TOUR_PLAYER_STAGE_MAX_COST, min($costs));
        $cands = array_keys(array_filter($costs, static fn(int $cost): bool => $cost <= $cap));
        $free = array_values(array_filter($cands, static fn(int $i): bool => $keepNo === null || (string)$list[$i] !== $keepNo));
        $cands = $free ?: $cands;
        $at = $cands[tcgRngDraw($seed, 'pstage', $c, count($cands))];
        $out[TOUR_PLAN_STAGE_SLOTS[$n]] = (string)$list[$at];
        array_splice($list, $at, 1);
    }
    return $out;
}

/** Build card instances and fail loudly when a number is not in the catalog (buildDeck skips it). */
function tourMakeCards(array $allCards, array $nos): array {
    $nos = array_values($nos);
    $built = buildDeck($allCards, $nos);
    if (count($built) !== count($nos)) {
        throw new RuntimeException('Tour room references a card that is not in the catalog');
    }
    return $built;
}

/** Seeded shuffle of a list from counter 0 of one stream. */
function tourShuffled(array $list, string $seed, string $stream): array {
    $c = 0;
    tcgRngShuffle($list, $seed, $stream, $c);
    return $list;
}

/** The plan of the run's current stop. */
function tourCurrentStopPlan(array $run): array {
    $stop = intval($run['stop'] ?? 0);
    $ps = $run['plan']['stops'][$stop] ?? null;
    if (!is_array($ps)) {
        throw new RuntimeException('Tour run has no plan for this stop');
    }
    return $ps;
}

/** A seat array for initGameState / addSecondPlayer / initPlayerState. */
function tourSeat(string $pid, string $token, string $name, string $deckChoice, string $deckLabel, array $main, array $energy, array $mainNos, array $energyNos): array {
    return [
        'id' => $pid,
        'token' => $token,
        'name' => $name,
        'deck_choice' => $deckChoice,
        'deck_label' => $deckLabel,
        'main_deck' => $main,
        'energy_deck' => $energy,
        'sleeve_id' => '',
        'playmat_id' => '',
        'playmat_brightness' => 1.0,
        'deck_snapshot' => [
            'main_nos' => array_values($mainNos),
            'energy_nos' => array_values($energyNos),
        ],
    ];
}

/** Room fields shared by every Tour room. */
function tourApplyRoomFields(array $state, array $run, array $ps, bool $passiveCpu, ?string $goalLive): array {
    $stop = intval($run['stop'] ?? 0);
    $attempt = intval($run['attempt'] ?? 0);
    $diff = normalizeCpuDifficulty($ps['cpu_difficulty'] ?? 'easy');
    $state['tour'] = [
        'run_id' => (string)$run['run_id'],
        'stop' => $stop,
        'attempt' => $attempt,
        'kind' => (string)($ps['kind'] ?? ''),
        'venue' => (string)($ps['venue'] ?? ''),
        'total' => count($run['plan']['stops'] ?? []),
        'leg' => tourRunLeg($run),
        'legs' => tourRunLegs($run),
        'passive_cpu' => $passiveCpu,
        'goal_live' => $goalLive,
        // On the first map the opponent puts only Members in Live storage on turn 1, unless the Spotlight
        // level allows Lives. Later maps allow them, except against the Hasunosora deck (its deck bonus).
        'cpu_holds_lives' => tourStarterCpuHoldsLives($run),
    ];
    // Deck bonus: the player's Yell reveals more cards on the first turns (computeYellRevealCount).
    $yell = tourStarterYell($run, (string)($ps['kind'] ?? ''));
    if ($yell !== null) {
        $state['tour']['yell_bonus'] = $yell;
    }
    $state['rng'] = ['v' => 1, 'seed' => tourMatchSeed($run, $stop, $attempt), 'c' => []];
    // No per-match Coins, missions, Event Points or bundle post: the finish paths skip a room that
    // already carries this flag. A run pays once, when it ends.
    $state['_missions_applied'] = true;
    $state['cpu_solo'] = true;
    $state['cpu_difficulty'] = $diff;
    require_once __DIR__ . '/../../../game_mode.php';
    $state['game_mode'] = tcgNormalizeGameMode(TCG_GAME_MODE_STANDARD);
    foreach (['p1', 'p2'] as $pid) {
        unset($state['players'][$pid]['discord_id']);
    }
    return $state;
}

/**
 * Build the room for the run's current stop and attempt.
 *
 * Sprint, head start and boss are ordinary first-to-3 matches that start with some Success Lives
 * already placed (taken out of each seat's own deck list, lowest score first). The opponent starts
 * with the Members its node names already on Stage, and the boss with one extra Energy. The player's
 * run upgrades apply here: a Member on Stage, one extra Energy, one more card in the opening hand. The Encore stop is delegated to
 * tourBuildEncoreRoom.
 *
 * @param array $cardsData ['cards' => [...]] as from tcgLoadCardsData()
 * @return array{state:array, room_id:string, p1_token:string, cpu_token:string}
 */
function tourBuildRoom(array $run, array $cardsData): array {
    $ps = tourCurrentStopPlan($run);
    if (($ps['kind'] ?? '') === 'encore') {
        return tourBuildEncoreRoom($run, $cardsData);
    }
    require_once __DIR__ . '/../../../deck_validate.php';
    $allCards = $cardsData['cards'] ?? [];
    $cardMap = tcgBuildCardMap($cardsData);
    $stop = intval($run['stop'] ?? 0);
    $attempt = intval($run['attempt'] ?? 0);
    $seed = tourMatchSeed($run, $stop, $attempt);
    $opp = $ps['opp'] ?? [];
    $isBoss = ($ps['kind'] ?? '') === 'boss';

    $p1Main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    $p1Energy = array_values(array_map('strval', $run['deck']['energy'] ?? []));
    $p2Main = array_values(array_map('strval', $opp['main'] ?? []));
    $p2Energy = array_values(array_map('strval', $opp['energy'] ?? []));

    // Spotlight: the newest drafted card starts in the opening hand, so it is never banked.
    $spot = null;
    $keep = [];
    $swaps = array_values($run['swaps'] ?? []);
    if ($swaps) {
        $lastSwap = $swaps[count($swaps) - 1];
        $spot = (string)($lastSwap['in'] ?? '');
        $idx = intval($lastSwap['index'] ?? -1);
        if ($spot !== '' && ($p1Main[$idx] ?? null) === $spot) {
            $keep[] = $idx;
        }
    }

    $banked = [
        'p1' => tourBankSuccessLives($p1Main, intval($ps['head']['p1'] ?? 0), $cardMap, $keep, $seed, 'bank:p1'),
        'p2' => tourBankSuccessLives($p2Main, intval($ps['head']['p2'] ?? 0), $cardMap, [], $seed, 'bank:p2'),
    ];

    // Items set against this opponent: Late Arrival keeps its last starting Member in the deck.
    $armed = tourRunArmed($run);
    $oppStage = array_values($ps['stage'] ?? []);
    if (in_array('late_arrival', $armed, true) && $oppStage) {
        array_pop($oppStage);
    }
    // Members the opponent starts with on Stage leave its deck list.
    $p2Stage = [];
    foreach ($oppStage as $st) {
        $no = (string)($st['card'] ?? '');
        $slot = (string)($st['slot'] ?? '');
        $at = $no !== '' ? array_search($no, $p2Main, true) : false;
        if ($at === false || !in_array($slot, TOUR_PLAN_STAGE_SLOTS, true) || isset($p2Stage[$slot])) {
            throw new RuntimeException('Tour room: a starting Stage Member is not in the opponent deck');
        }
        array_splice($p2Main, $at, 1);
        $p2Stage[$slot] = $no;
    }
    // The player's own head start: one Member with the Opening Act upgrade, one more when the
    // Rehearsal roll of this match succeeds. They leave the deck list too.
    $p1Stage = tourPlayerStageCards($run, $p1Main, $cardMap, $seed, $spot);

    $p1Main = tourShuffled($p1Main, $seed, 'open:p1:main');
    $p1Energy = tourShuffled($p1Energy, $seed, 'open:p1:energy');
    $p2Main = tourShuffled($p2Main, $seed, 'open:p2:main');
    $p2Energy = tourShuffled($p2Energy, $seed, 'open:p2:energy');

    if ($spot !== null && $spot !== '') {
        $at = array_search($spot, $p1Main, true);
        if ($at !== false && $at >= TOUR_OPENING_HAND) {
            $c = 0;
            $to = tcgRngDraw($seed, 'spot', $c, TOUR_OPENING_HAND);
            $tmp = $p1Main[$to];
            $p1Main[$to] = $p1Main[$at];
            $p1Main[$at] = $tmp;
        }
    }

    $roomId = strtoupper(bin2hex(random_bytes(4)));
    $p1Token = generateToken();
    $cpuToken = generateToken();
    $diff = normalizeCpuDifficulty($ps['cpu_difficulty'] ?? 'easy');
    $first = ($ps['first'] ?? 'p1') === 'p2' ? 'p2' : 'p1';

    $state = initGameState($roomId, tourSeat(
        'p1', $p1Token, tourSafeName((string)($run['name'] ?? '')), (string)$run['starter'], (string)$run['deck_label'],
        tourMakeCards($allCards, $p1Main), tourMakeCards($allCards, $p1Energy),
        $run['deck']['main'] ?? [], $run['deck']['energy'] ?? []
    ));
    // The first-player override skips the coin flip: the room opens on the mulligan with six cards
    // and three Energy dealt to each seat.
    $state = addSecondPlayer($state, tourSeat(
        'p2', $cpuToken, 'CPU (' . ucfirst($diff) . ')', 'cpu:' . $diff, (string)($opp['deck_label'] ?? ''),
        tourMakeCards($allCards, $p2Main), tourMakeCards($allCards, $p2Energy),
        $opp['main'] ?? [], $opp['energy'] ?? []
    ), $first);

    foreach (['p1', 'p2'] as $pid) {
        $state['players'][$pid]['success_lives'] = tourMakeCards($allCards, $banked[$pid]);
    }
    foreach (['p1' => $p1Stage, 'p2' => $p2Stage] as $pid => $onStage) {
        foreach ($onStage as $slot => $no) {
            $member = tourMakeCards($allCards, [$no])[0];
            if (!isMemberCard($member)) {
                throw new RuntimeException('Tour room: a starting Stage card is not a Member');
            }
            $member['active'] = true;
            $state['players'][$pid]['stage'][$slot] = $member;
        }
    }
    $unitTier = tourRunSets($run)['tier'];
    $extraEnergy = [
        'p1' => (tourRunHasPerk($run, 'extra_energy') ? 1 : 0) + ($unitTier >= 2 ? 1 : 0),
        'p2' => ($isBoss ? max(0, intval($ps['boss']['extra_energy'] ?? 0)) : 0)
            + (tourRunSpotHas($run, 'strong_opp') ? 1 : 0) + (tourRunHasCurse($run, 'stage_nerves') ? 1 : 0),
    ];
    foreach ($extraEnergy as $pid => $extra) {
        [$drawn, $rest] = drawCards($state['players'][$pid]['energy_deck'], $extra);
        $state['players'][$pid]['energy_deck'] = $rest;
        foreach ($drawn as $e) {
            $e['active'] = true;
            $state['players'][$pid]['energy_zone'][] = $e;
        }
    }
    $extraHand = (tourRunHasPerk($run, 'big_hand') ? 1 : 0) + ($unitTier >= 1 ? 1 : 0);
    if ($extraHand > 0) {
        [$drawn, $rest] = drawCards($state['players']['p1']['main_deck'], $extraHand);
        $state['players']['p1']['main_deck'] = $rest;
        foreach ($drawn as $card) {
            $state['players']['p1']['hand'][] = $card;
        }
    }
    // Stage Fright: two cards of the opponent's opening hand go back under its deck. Power Cut: it
    // starts with one Energy less.
    if (in_array('stage_fright', $armed, true)) {
        $back = array_splice($state['players']['p2']['hand'], -min(TOUR_ITEM_STAGE_FRIGHT_CARDS, count($state['players']['p2']['hand'])));
        foreach ($back as $card) {
            $state['players']['p2']['main_deck'][] = $card;
        }
    }
    if (in_array('power_cut', $armed, true) && !empty($state['players']['p2']['energy_zone'])) {
        $e = array_pop($state['players']['p2']['energy_zone']);
        $state['players']['p2']['energy_deck'][] = $e;
    }
    // Heckler (relic): one card of the opponent's opening hand goes back under its deck. Sore Throat
    // (curse): one of the player's does.
    foreach (['p2' => tourRunHasRelic($run, 'heckler'), 'p1' => tourRunHasCurse($run, 'sore_throat')] as $pid => $on) {
        if ($on && count($state['players'][$pid]['hand']) > 1) {
            $state['players'][$pid]['main_deck'][] = array_pop($state['players'][$pid]['hand']);
        }
    }
    // The CPU keeps its seeded opening hand; the match starts when the player has mulliganed.
    $state['players']['p2']['ready_mulligan'] = true;
    $state['players']['p2']['mulligan_redrawn'] = 0;
    tourApplyRunMods($state['players']['p1'], $run);
    // Cheer Squad (relic): every cheap Member of the player has one more Blade.
    if (tourRunHasRelic($run, 'cheer_squad')) {
        $cheer = static function (array &$card): void {
            if (isMemberCard($card) && intval($card['cost'] ?? 0) <= TOUR_RELIC_CHEER_MAX_COST) {
                tourApplyCardMod($card, ['type' => 'blade', 'value' => 1, 'color' => '']);
            }
        };
        foreach (['main_deck', 'hand'] as $zone) {
            foreach ($state['players']['p1'][$zone] as $i => $card) {
                $cheer($state['players']['p1'][$zone][$i]);
            }
        }
        foreach ($state['players']['p1']['stage'] as $slot => $card) {
            if (is_array($card)) {
                $cheer($state['players']['p1']['stage'][$slot]);
            }
        }
    }

    $state = tourApplyRoomFields($state, $run, $ps, false, null);
    // The match's Stage Rule, for both seats: extra Energy or cards, and cost changes on the Members.
    $state = tourStageRuleRoomSetup($state, isset($ps['rule']) ? (string)$ps['rule'] : null);
    $state = tourCharmRoomSetup($state, $run, $ps, $allCards, $seed);
    $state = tourMetaRoomSetup($state, $run);
    $state['seq']++;

    return ['state' => $state, 'room_id' => $roomId, 'p1_token' => $p1Token, 'cpu_token' => $cpuToken];
}

/**
 * Apply one change of the run to a card instance. The engine reads cost, Blades, Hearts and score
 * from the instance, so the change holds wherever the card goes. "tour_mods" is what the client
 * draws as the card's badges.
 */
function tourApplyCardMod(array &$card, array $mod): void {
    $type = (string)($mod['type'] ?? '');
    $value = max(1, intval($mod['value'] ?? 1));
    $color = (string)($mod['color'] ?? '');
    $bump = static function (array $hearts, string $color, int $by): array {
        $out = [];
        $done = false;
        foreach ($hearts as $h) {
            if (!$done && is_array($h) && (string)($h['color'] ?? '') === $color) {
                $h['count'] = intval($h['count'] ?? 0) + $by;
                $done = true;
            }
            if (!is_array($h) || intval($h['count'] ?? 0) > 0) {
                $out[] = $h;
            }
        }
        if (!$done && $by > 0) {
            $out[] = ['color' => $color, 'count' => $by];
        }
        return $out;
    };
    if ($type === 'blade' && isMemberCard($card)) {
        $card['blade'] = intval($card['blade'] ?? 0) + $value;
    } elseif ($type === 'heart' && isMemberCard($card) && $color !== '') {
        $card['hearts'] = $bump(is_array($card['hearts'] ?? null) ? $card['hearts'] : [], $color, $value);
    } elseif ($type === 'discount' && isMemberCard($card)) {
        $card['cost'] = max(0, intval($card['cost'] ?? 0) - $value);
    } elseif ($type === 'score' && !isMemberCard($card)) {
        $card['score'] = intval($card['score'] ?? 0) + $value;
    } elseif ($type === 'easier' && !isMemberCard($card) && $color !== '') {
        foreach (['required_hearts', 'hearts'] as $key) {
            if (is_array($card[$key] ?? null)) {
                $card[$key] = $bump($card[$key], $color, -1);
            }
        }
    } elseif ($type === 'skill' && isMemberCard($card) && empty($card['tour_grafts'])) {
        // A grafted skill: the engine keeps "tour_grafts" at the end of the copy's abilities.
        $g = tourGraftPool()[(string)($mod['skill'] ?? '')] ?? null;
        if ($g === null) {
            return;
        }
        // The English line the skill was copied from, for the prompts it raises (the play copy of the catalog has no text).
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string)(tcgCatalogCardByNo($g['src'])['text'] ?? ''))), 'strlen'));
        $card['tour_grafts'] = [['id' => $g['id'], 'ability' => ['tour_src' => $g['src'], 'tour_line' => $g['line'], 'tour_text' => (string)($lines[$g['line']] ?? '')] + $g['ability']]];
        tcgApplyCardGrafts($card);
        $card['tour_mods'][] = ['type' => 'skill', 'value' => 1, 'color' => '', 'skill' => $g['id'], 'src' => $g['src'], 'line' => $g['line']];
        return;
    } else {
        return;
    }
    $card['tour_mods'][] = ['type' => $type, 'value' => $value, 'color' => $color];
}

/**
 * Put the run's card changes on the player's cards, wherever the room has placed them. A change
 * belongs to one deck position; copies of a card are alike, so each changed position takes one
 * instance of its card that no other position has taken.
 */
function tourApplyRunMods(array &$player, array $run): void {
    $byIndex = [];
    foreach (is_array($run['mods'] ?? null) ? $run['mods'] : [] as $mod) {
        if (is_array($mod) && (string)($run['deck']['main'][intval($mod['index'] ?? -1)] ?? '') === (string)($mod['no'] ?? '')) {
            $byIndex[intval($mod['index'])][] = $mod;
        }
    }
    if (!$byIndex) {
        return;
    }
    $taken = [];
    $apply = static function (array &$card) use (&$byIndex, &$taken): void {
        $id = (string)($card['instance_id'] ?? '');
        if ($id === '' || isset($taken[$id])) {
            return;
        }
        foreach ($byIndex as $index => $mods) {
            if (tcgCardNoLookupKeys((string)$mods[0]['no'])[0] !== tcgCardNoLookupKeys((string)($card['card_no'] ?? ''))[0]) {
                continue;
            }
            foreach ($mods as $mod) {
                tourApplyCardMod($card, $mod);
            }
            $taken[$id] = true;
            unset($byIndex[$index]);
            return;
        }
    };
    foreach (['main_deck', 'hand', 'success_lives'] as $zone) {
        foreach ($player[$zone] ?? [] as $i => $card) {
            if (is_array($card)) {
                $apply($player[$zone][$i]);
            }
        }
    }
    foreach ($player['stage'] ?? [] as $slot => $card) {
        if (is_array($card)) {
            $apply($player['stage'][$slot]);
        }
    }
}

/**
 * Build the Encore room: one prepared turn.
 *
 * The player has two Members on Stage (left and right), four cards in hand (one Live and three
 * Members), exactly the Energy the plan gives, two Success Lives, and a 52-card deck whose top twelve
 * cards are the plan's stacked cards. The CPU went first, has an empty hand and Stage, and takes no
 * part: it is turn 3, the player's Main Phase. Clearing the Live places the third Success Live and
 * wins; anything else ends the room at the turn limit as a loss.
 *
 * @return array{state:array, room_id:string, p1_token:string, cpu_token:string}
 */
function tourBuildEncoreRoom(array $run, array $cardsData): array {
    $ps = tourCurrentStopPlan($run);
    $enc = $ps['encore'] ?? null;
    if (($ps['kind'] ?? '') !== 'encore' || !is_array($enc) || empty($enc['live'])) {
        throw new RuntimeException('Tour run has no Encore board for this stop');
    }
    $allCards = $cardsData['cards'] ?? [];
    $stop = intval($run['stop'] ?? 0);
    $attempt = intval($run['attempt'] ?? 0);
    $seed = tourMatchSeed($run, $stop, $attempt);
    $opp = $ps['opp'] ?? [];
    $diff = normalizeCpuDifficulty($ps['cpu_difficulty'] ?? 'easy');

    $stack = array_values(array_map('strval', $enc['yell_stack'] ?? []));
    $filler = tourShuffled(array_values(array_map('strval', $run['deck']['main'] ?? [])), $seed, 'open:p1:main');
    $filler = array_slice($filler, 0, max(0, TOUR_ENCORE_DECK_SIZE - count($stack)));
    $p1Energy = tourShuffled(array_values(array_map('strval', $run['deck']['energy'] ?? [])), $seed, 'open:p1:energy');
    $p2Main = tourShuffled(array_values(array_map('strval', $opp['main'] ?? [])), $seed, 'open:p2:main');
    $p2Energy = tourShuffled(array_values(array_map('strval', $opp['energy'] ?? [])), $seed, 'open:p2:energy');

    $roomId = strtoupper(bin2hex(random_bytes(4)));
    $p1Token = generateToken();
    $cpuToken = generateToken();
    $name = tourSafeName((string)($run['name'] ?? ''));

    $p1Seat = tourSeat(
        'p1', $p1Token, $name, (string)$run['starter'], (string)$run['deck_label'],
        array_merge(tourMakeCards($allCards, $stack), tourMakeCards($allCards, $filler)),
        tourMakeCards($allCards, $p1Energy),
        $run['deck']['main'] ?? [], $run['deck']['energy'] ?? []
    );
    $p2Seat = tourSeat(
        'p2', $cpuToken, 'CPU (' . ucfirst($diff) . ')', 'cpu:' . $diff, (string)($opp['deck_label'] ?? ''),
        tourMakeCards($allCards, $p2Main), tourMakeCards($allCards, $p2Energy),
        $opp['main'] ?? [], $opp['energy'] ?? []
    );

    $state = initGameState($roomId, $p1Seat);
    $p1 = $state['players']['p1'];
    $p2 = initPlayerState($p2Seat);

    foreach (['left', 'right'] as $slot) {
        $no = (string)($enc['stage'][$slot] ?? '');
        if ($no === '') {
            continue;
        }
        $card = tourMakeCards($allCards, [$no])[0];
        if (!isMemberCard($card)) {
            throw new RuntimeException('Tour Encore puts a non-Member on Stage');
        }
        $card['active'] = true;
        $p1['stage'][$slot] = $card;
    }
    $p1['hand'] = tourMakeCards($allCards, array_map('strval', $enc['hand'] ?? []));
    $p1['success_lives'] = tourMakeCards($allCards, array_map('strval', $enc['banked'] ?? []));
    $energy = max(0, min(count($p1['energy_deck']), intval($enc['energy'] ?? 0)));
    [$drawn, $rest] = drawCards($p1['energy_deck'], $energy);
    $p1['energy_deck'] = $rest;
    foreach ($drawn as $e) {
        $e['active'] = true;
        $p1['energy_zone'][] = $e;
    }
    [$drawn, $rest] = drawCards($p2['energy_deck'], 3);
    $p2['energy_deck'] = $rest;
    foreach ($drawn as $e) {
        $e['active'] = true;
        $p2['energy_zone'][] = $e;
    }
    $p1['ready_mulligan'] = true;
    $p1['mulligan_redrawn'] = 0;
    $p2['ready_mulligan'] = true;
    $p2['mulligan_redrawn'] = 0;

    $state['players']['p1'] = $p1;
    $state['players']['p2'] = $p2;
    $state['status'] = 'playing';
    $state['turn'] = TOUR_ENCORE_TURN;
    $state['first_player'] = 'p2';
    $state['active_player'] = 'p1';
    // The second player's Main Phase: the CPU never gets a Main Phase on this board.
    $state['phase'] = 'main_second';
    $state['turn_limit'] = TOUR_ENCORE_TURN;
    $state['turn_limit_loser'] = 'p1';
    $state = tourApplyRoomFields($state, $run, $ps, true, (string)$enc['live']);
    $state = tourCharmRoomSetup($state, $run, $ps, $allCards, '', true);
    $state = addLog($state, '--- Turn ' . TOUR_ENCORE_TURN . ' ---');
    $state = addLog($state, possessiveName($name) . ' turn — Main Phase (Active · Energy · Draw complete).');
    $state['seq']++;

    return ['state' => $state, 'room_id' => $roomId, 'p1_token' => $p1Token, 'cpu_token' => $cpuToken];
}
