<?php
/**
 * Live Tour: grafted skills. A Skill Studio stop lets the run copy one skill from a fixed pool onto
 * a Member of its deck. The skill is one printed ability of another card (the pool names the card
 * and the ability's position), so the engine runs it exactly as it runs it on its own card, and the
 * client shows that card's own text for it in every language.
 *
 * tour_grafts_v1.json: {"gen": 1, "skills": [{id, tier, src, line, trigger, type}]}
 *   tier     "common" | "rare" | "top"
 *   src      card number the ability is printed on
 *   line     position of the ability on that card (abilities and text lines are in the same order)
 *   trigger, type   what the ability was when the pool was made: an entry whose card has changed
 *                   since is not offered and not applied
 *
 * A graft is stored with the run's other card changes as {type: "skill", skill: <id>}, so it moves
 * and leaves with its card like they do. A card takes one skill, on top of its other changes.
 * Included by TourRun.php.
 */

/** Studio stop: what a skill of each tier costs, how many are shown, what showing three others costs and how often. */
const TOUR_GRAFT_PRICES = ['common' => 40, 'rare' => 60, 'top' => 85];
const TOUR_GRAFT_OFFER = 3;
const TOUR_GRAFT_REROLL = ['price' => 25, 'max' => 2];
/** Tier weights of a studio offer on each map (later maps show better skills). */
const TOUR_GRAFT_WEIGHTS = [
    ['common' => 60, 'rare' => 32, 'top' => 8],
    ['common' => 45, 'rare' => 38, 'top' => 17],
    ['common' => 30, 'rare' => 42, 'top' => 28],
];

/**
 * The usable skills of the pool, by id: {id, tier, src, line, trigger, ability}.
 * An entry is usable while its card still prints that ability at that position.
 */
function tourGraftPool(): array {
    static $pool = null;
    if ($pool !== null) {
        return $pool;
    }
    $pool = [];
    $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tour_grafts_v1.json';
    $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    $cardMap = tourCardMap();
    foreach (is_array($data['skills'] ?? null) ? $data['skills'] : [] as $row) {
        $id = is_array($row) ? (string)($row['id'] ?? '') : '';
        $tier = (string)($row['tier'] ?? '');
        $src = (string)($row['src'] ?? '');
        $line = intval($row['line'] ?? -1);
        $ab = $cardMap[$src]['abilities'][$line] ?? null;
        if ($id === '' || !isset(TOUR_GRAFT_PRICES[$tier]) || !is_array($ab)
            || (string)($ab['trigger'] ?? '') !== (string)($row['trigger'] ?? '')
            || (string)($ab['type'] ?? '') !== (string)($row['type'] ?? '')) {
            continue;
        }
        $pool[$id] = ['id' => $id, 'tier' => $tier, 'src' => $src, 'line' => $line, 'trigger' => (string)$ab['trigger'], 'ability' => $ab];
    }
    return $pool;
}

/** The skill grafted onto the deck card at $index, or null. */
function tourRunSkillAt(array $run, int $index): ?string {
    foreach (tourRunModsAt($run, $index) as $m) {
        if ((string)($m['type'] ?? '') === 'skill') {
            return (string)($m['skill'] ?? '');
        }
    }
    return null;
}

/** Kinds of the plain changes (everything but a grafted skill) the deck card at $index carries. */
function tourRunModKindsAt(array $run, int $index): array {
    $have = [];
    foreach (tourRunModsAt($run, $index) as $m) {
        if ((string)($m['type'] ?? '') !== 'skill') {
            $have[] = (string)($m['type'] ?? '');
        }
    }
    return $have;
}

/**
 * The skills a studio shows after $roll rerolls (stream "studio:<map>:<stop>:<roll>"): a tier by the
 * map's weights, then a skill of that tier, never the same skill twice.
 *
 * @return array<int,string> skill ids
 */
function tourGraftDraw(array $run, int $stop, int $roll): array {
    $byTier = [];
    foreach (tourGraftPool() as $id => $g) {
        $byTier[$g['tier']][] = (string)$id;
    }
    $weights = TOUR_GRAFT_WEIGHTS[min(tourRunLeg($run), count(TOUR_GRAFT_WEIGHTS) - 1)];
    $seed = (string)($run['seed'] ?? '');
    $stream = 'studio:' . tourRunLeg($run) . ':' . $stop . ':' . $roll;
    $c = 0;
    $out = [];
    while (count($out) < TOUR_GRAFT_OFFER) {
        $open = array_filter($weights, static fn($w, $t): bool => !empty($byTier[$t]), ARRAY_FILTER_USE_BOTH);
        if (!$open) {
            break;
        }
        $r = tcgRngDraw($seed, $stream, $c, array_sum($open));
        $tier = (string)array_key_first($open);
        foreach ($open as $t => $w) {
            if ($r < $w) {
                $tier = (string)$t;
                break;
            }
            $r -= $w;
        }
        $at = tcgRngDraw($seed, $stream, $c, count($byTier[$tier]));
        $out[] = $byTier[$tier][$at];
        array_splice($byTier[$tier], $at, 1);
    }
    return $out;
}

/**
 * The studio the run stands at, or null. "offer" is the skills shown (src and line name the card
 * text the client shows), "cards" the deck Members that can take one: one row for all plain copies
 * of a card and one for each changed copy. "done" once a skill was taken here.
 */
function tourRunStudioView(array $run): ?array {
    $visit = tourRunVisit($run, 'studio');
    if ($visit === null) {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $rolls = intval($visit['rolls'] ?? 0);
    $done = intval($visit['bought'] ?? 0) > 0;
    $pool = tourGraftPool();
    $offer = [];
    foreach ($done ? [] : tourGraftDraw($run, $stop, $rolls) as $id) {
        $g = $pool[$id];
        $offer[] = [
            'id' => $id,
            'tier' => $g['tier'],
            'src' => $g['src'],
            'line' => $g['line'],
            'trigger' => $g['trigger'],
            // Sketchbook (charm): skills cost less.
            'price' => (int)(round(tourRunPrice($run, TOUR_GRAFT_PRICES[$g['tier']]) * (100 - tourCharmP($run, 'riko', 'pct')) / 100 / 5) * 5),
        ];
    }
    $cards = [];
    $seen = [];
    $cardMap = tourCardMap();
    foreach (array_values(array_map('strval', $run['deck']['main'] ?? [])) as $idx => $no) {
        if (!tourCardIsMember($cardMap[$no] ?? null) || tourRunSkillAt($run, $idx) !== null) {
            continue;
        }
        $key = tourRunModsAt($run, $idx) ? $no . '|' . $idx : $no;
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $cards[] = ['index' => $idx, 'no' => $no];
        }
    }
    $left = $done ? 0 : max(0, TOUR_GRAFT_REROLL['max'] - $rolls);
    $price = tourCharmP($run, 'riko', 'free') > 0 ? 0 : tourRunPrice($run, TOUR_GRAFT_REROLL['price']);
    // Reroll Token (permanent upgrade): seeing other skills is free while a token is left.
    $token = $price > 0 && $left > 0 && tourMetaTokens($run) > 0;
    return [
        'stop' => $stop,
        'done' => $done,
        'left' => $left,
        'price' => $token ? 0 : $price,
        'offer' => $offer,
        'cards' => $done ? [] : $cards,
    ] + ($token ? ['token' => true] : []);
}

/**
 * Pay to see three other skills.
 *
 * @throws TourFail stage_mismatch, item_invalid (no reroll left, or a skill was taken), medals_short
 */
function tourRunStudioRoll(array &$run, int $stop): void {
    if (!tourRunVisitCheck($run, 'studio', $stop)) {
        return;
    }
    $view = tourRunStudioView($run);
    if ($view['left'] <= 0) {
        throw new TourFail('item_invalid');
    }
    tourRunPay($run, $view['price']);
    if (!empty($view['token'])) {
        tourMetaSpendToken($run);
    }
    $run['visit']['rolls'] = intval($run['visit']['rolls'] ?? 0) + 1;
}

/**
 * Buy offered skill $choice for the deck Member at $index.
 *
 * @throws TourFail stage_mismatch, item_invalid (a skill was taken here already), pick_invalid, medals_short
 */
function tourRunStudioTake(array &$run, int $stop, int $index, int $choice): void {
    if (!tourRunVisitCheck($run, 'studio', $stop)) {
        return;
    }
    $view = tourRunStudioView($run);
    if ($view['done']) {
        throw new TourFail('item_invalid');
    }
    $skill = $view['offer'][$choice] ?? null;
    $no = (string)($run['deck']['main'][$index] ?? '');
    if (!is_array($skill) || !tourCardIsMember(tourCardMap()[$no] ?? null) || tourRunSkillAt($run, $index) !== null) {
        throw new TourFail('pick_invalid');
    }
    tourRunPay($run, $skill['price']);
    $run['mods'][] = [
        'index' => $index,
        'no' => $no,
        'type' => 'skill',
        'value' => 1,
        'color' => '',
        'skill' => $skill['id'],
        'leg' => tourRunLeg($run),
    ];
    $run['visit']['bought'] = 1;
}
