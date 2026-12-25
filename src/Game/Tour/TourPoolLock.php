<?php
/**
 * Live Tour: what a generation's codes depend on besides the pool file, pinned.
 *
 * A code's plan (opponents, draft offers, boss Stage Member, Encore board) is built from the frozen
 * pool file AND from the live card data of the pool's cards: card type, cost, hearts, Blade, Blade
 * Hearts, required hearts, score, name, deck points, and (for the Encore cards) "has no abilities".
 * A later card-data fix to one of those cards would silently change what an existing code produces.
 *
 * tour_pool_v<gen>.lock.json records, for one generation:
 *   cards   card_no => short hash of exactly those fields, for every card the pool names
 *   config  hash of the deck-point table
 *   plans   code => hash of the whole plan, for two fixed codes per starter deck (golden vectors)
 *
 * tourPoolLockCheck() compares the live data with it. scripts/validate_json.php and the test suite
 * run it, so a change that would alter existing codes is seen before it ships and is a decision:
 * restore the card data, ship a new generation, or accept the change for this generation by
 * rewriting the lock (php scripts/build_tour_pool_lock.php --accept).
 *
 * Nothing here runs while the game is served.
 */

require_once __DIR__ . '/TourSeed.php';
require_once __DIR__ . '/TourPool.php';
require_once __DIR__ . '/TourPlan.php';

/** Card fields a plan can depend on. */
const TOUR_POOL_LOCK_FIELDS = [
    'card_type', 'name', 'group', 'extra_groups', 'cost', 'blade', 'hearts', 'blade_hearts',
    'score', 'required_hearts', 'special_heart', 'yell_draw_icon', 'yell_score_icon', 'loveca_point',
];
/** N of the two golden codes of every starter deck. */
const TOUR_POOL_LOCK_GOLDEN_N = [4242, 99001];

function tourPoolLockPath(int $gen): string {
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tour_pool_v' . $gen . '.lock.json';
}

/** @return array{0: array<int,string>, 1: array<string,bool>} [every card_no the pool names, set of the ability-less ones] */
function tourPoolLockCardNos(array $pool): array {
    $all = [];
    $plain = [];
    $add = static function ($list) use (&$all): void {
        foreach (is_array($list) ? $list : [] as $item) {
            $no = is_array($item) ? (string)($item['no'] ?? '') : (string)$item;
            if ($no !== '') {
                $all[$no] = true;
            }
        }
    };
    foreach ($pool['starters'] ?? [] as $starter) {
        $add($starter['main'] ?? []);
        $add($starter['energy'] ?? []);
        $add($starter['aces'] ?? []);
    }
    foreach ($pool['groups'] ?? [] as $group) {
        $add($group['members'] ?? []);
        $add($group['lives'] ?? []);
        foreach (['vanilla_members', 'vanilla_lives'] as $key) {
            $add($group[$key] ?? []);
            foreach ($group[$key] ?? [] as $no) {
                $plain[(string)$no] = true;
            }
        }
        $fb = $group['encore_fallback'] ?? [];
        $add(array_merge(
            [$fb['live'] ?? ''],
            array_values(is_array($fb['stage'] ?? null) ? $fb['stage'] : []),
            is_array($fb['hand'] ?? null) ? $fb['hand'] : [],
            is_array($fb['yell_stack'] ?? null) ? $fb['yell_stack'] : [],
            is_array($fb['banked'] ?? null) ? $fb['banked'] : [],
            [$fb['solution']['card'] ?? '']
        ));
    }
    $nos = array_keys($all);
    sort($nos, SORT_STRING);
    return [array_map('strval', $nos), $plain];
}

/** Short hash of the fields of one card a plan can depend on ("missing" when the catalog lacks it). */
function tourPoolLockCardPrint(?array $card, bool $mustBePlain): string {
    if ($card === null) {
        return 'missing';
    }
    $pick = [];
    foreach (TOUR_POOL_LOCK_FIELDS as $field) {
        $pick[$field] = $card[$field] ?? null;
    }
    if ($mustBePlain) {
        $pick['plain'] = empty($card['abilities']) && trim((string)($card['text'] ?? '')) === '';
    }
    return substr(sha1((string)json_encode($pick, JSON_UNESCAPED_UNICODE)), 0, 12);
}

function tourPoolLockLookup(array $cardMap, string $no): ?array {
    $keys = function_exists('tcgCardNoLookupKeys') ? tcgCardNoLookupKeys($no) : [$no];
    foreach ($keys as $key) {
        if (isset($cardMap[$key]) && is_array($cardMap[$key])) {
            return $cardMap[$key];
        }
    }
    return null;
}

function tourPoolLockConfigPrint(): string {
    $file = dirname(__DIR__, 3) . '/config/loveca_points.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    return substr(sha1((string)json_encode($data, JSON_UNESCAPED_UNICODE)), 0, 12);
}

/** The golden codes of a generation: two per starter deck. */
function tourPoolLockGoldenCodes(int $gen): array {
    $codes = [];
    foreach (TOUR_SEED_STARTERS as $starter) {
        foreach (TOUR_POOL_LOCK_GOLDEN_N as $n) {
            $codes[] = tourSeedEncode($gen, $starter, $n);
        }
    }
    return $codes;
}

function tourPoolLockPlanPrint(string $code, array $pool, array $cardsData): string {
    return hash('sha256', (string)json_encode(tourPlanBuild($code, $pool, $cardsData), JSON_UNESCAPED_UNICODE));
}

/** What the lock file of a generation should hold for the given card data. */
function tourPoolLockBuild(int $gen, array $cardsData): array {
    $pool = tourPoolLoad($gen);
    $cardMap = tcgBuildCardMap($cardsData);
    [$nos, $plain] = tourPoolLockCardNos($pool);
    $cards = [];
    foreach ($nos as $no) {
        $cards[$no] = tourPoolLockCardPrint(tourPoolLockLookup($cardMap, $no), isset($plain[$no]));
    }
    $plans = [];
    foreach (tourPoolLockGoldenCodes($gen) as $code) {
        $plans[$code] = tourPoolLockPlanPrint($code, $pool, $cardsData);
    }
    return [
        'gen' => $gen,
        // Hash of the decoded file, so line endings of a checkout do not matter.
        'pool' => substr(sha1((string)json_encode($pool, JSON_UNESCAPED_UNICODE)), 0, 12),
        'fields' => TOUR_POOL_LOCK_FIELDS,
        'config' => ['loveca_points' => tourPoolLockConfigPrint()],
        'cards' => $cards,
        'plans' => $plans,
    ];
}

/**
 * Compare the live data with the lock file of a generation.
 *
 * @return array<int,string> one line per difference (empty when the generation's codes are intact)
 */
function tourPoolLockCheck(int $gen, array $cardsData): array {
    $path = tourPoolLockPath($gen);
    $lock = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    if (!is_array($lock) || intval($lock['gen'] ?? 0) !== $gen || !is_array($lock['cards'] ?? null)) {
        return [basename($path) . ' is missing or unreadable (php scripts/build_tour_pool_lock.php writes it)'];
    }
    $now = tourPoolLockBuild($gen, $cardsData);
    $out = [];
    if (($lock['pool'] ?? '') !== $now['pool']) {
        $out[] = 'tour_pool_v' . $gen . '.json itself was changed';
    }
    if (($lock['fields'] ?? []) !== $now['fields']) {
        $out[] = 'the list of pinned card fields changed';
    }
    if (($lock['config']['loveca_points'] ?? '') !== $now['config']['loveca_points']) {
        $out[] = 'config/loveca_points.json changed (deck points decide which decks a plan may build)';
    }
    $changed = [];
    foreach ($now['cards'] as $no => $print) {
        $was = $lock['cards'][$no] ?? null;
        if ($was !== $print) {
            $changed[] = $no . ($print === 'missing' ? ' (no longer in cards.json)' : ($was === null ? ' (not in the lock)' : ''));
        }
    }
    foreach (array_slice($changed, 0, 12) as $line) {
        $out[] = 'card data changed: ' . $line;
    }
    if (count($changed) > 12) {
        $out[] = '... and ' . (count($changed) - 12) . ' more cards';
    }
    $plans = 0;
    foreach ($now['plans'] as $code => $print) {
        if (($lock['plans'][$code] ?? null) !== $print) {
            $plans++;
            if ($plans <= 4) {
                $out[] = 'code ' . tourSeedDisplay($code) . ' now builds a different Tour';
            }
        }
    }
    if ($plans > 4) {
        $out[] = '... and ' . ($plans - 4) . ' more of the ' . count($now['plans']) . ' golden codes';
    }
    if ($out) {
        $out[] = 'Data used by Tour generation ' . $gen . ' changed, so codes already shared no longer give the same Tour. '
            . 'Restore it, or ship generation ' . ($gen + 1) . ', or accept the change for generation ' . $gen
            . ' with: php scripts/build_tour_pool_lock.php --accept';
    }
    return $out;
}
