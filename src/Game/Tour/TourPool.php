<?php
/**
 * Live Tour card pool.
 *
 * Everything a code generates (opponents, draft offers, the Encore board) is drawn from a frozen,
 * checked-in file, tour_pool_v<gen>.json, built once by scripts/build_tour_pool.php. Cards added to
 * cards.json later therefore cannot change what an existing code produces. Changing the data of a
 * card the pool names (cost, hearts, Blade, name, ...) still can: tour_pool_v<gen>.lock.json pins that
 * data and a few whole plans, and the JSON validator and the tests fail when it drifts (see
 * TourPoolLock.php). A rules change ships a new file (v2) and codes that start with "2"; the v1 file
 * stays so "1" codes keep working.
 *
 * File shape:
 *   gen            int
 *   starter_order  [starter key, ...]            same order as TOUR_SEED_STARTERS (deck index in a code)
 *   starters       { key: { group, label, main[60], energy[12],
 *                           weak_members[index into main, weakest first],
 *                           weak_lives[index into main, weakest first],
 *                           member_colors[heart colours the deck's Members print],
 *                           aces[3 card_no] } }
 *   groups         { group: { starters[key, ...],
 *                             members[{no, q}]              best first (q desc, then no asc),
 *                             lives[{no, q, colors[...]}]   same sort; colors = non-wild required colours,
 *                             vanilla_members[card_no], vanilla_lives[card_no],
 *                             encore_fallback{live, stage{left,right}, hand[4], energy, yell_stack[12],
 *                                             banked[2], solution{card, slot}} } }
 */

function tourPoolPath(int $gen): string {
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tour_pool_v' . $gen . '.json';
}

/**
 * Load the frozen pool for one generation (cached for the life of the process).
 *
 * @throws RuntimeException when the file is missing or is not a pool of that generation
 */
function tourPoolLoad(int $gen): array {
    static $cache = [];
    if (isset($cache[$gen])) {
        return $cache[$gen];
    }
    if ($gen < 1 || $gen > 31) {
        throw new RuntimeException('Unknown Tour pool generation');
    }
    $path = tourPoolPath($gen);
    $raw = is_file($path) ? file_get_contents($path) : false;
    if ($raw === false) {
        throw new RuntimeException('Tour pool file is missing: ' . basename($path));
    }
    $pool = json_decode($raw, true);
    if (!is_array($pool)
        || intval($pool['gen'] ?? 0) !== $gen
        || !is_array($pool['starter_order'] ?? null)
        || !is_array($pool['starters'] ?? null)
        || !is_array($pool['groups'] ?? null)) {
        throw new RuntimeException('Tour pool file is not readable: ' . basename($path));
    }
    $cache[$gen] = $pool;
    return $pool;
}

/** Group names in the pool's stored order (the order every seeded group pick indexes into). */
function tourPoolGroupOrder(array $pool): array {
    return array_map('strval', array_keys($pool['groups'] ?? []));
}
