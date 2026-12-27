<?php
/**
 * Live Tour — what an account keeps between runs: its Tour Medal balance and its permanent upgrades.
 *
 * The data lives on the account host (tour_payout.php, table tcg_tour_meta). This file holds the
 * upgrade table, which both hosts need, and the bridge the match host uses to read and change it.
 *
 *   rehearsal  chance per match to start with a Member from your deck on Stage
 *   stamina    more Stamina for every run
 *   advance    Tour Medals in hand at the start of every run (they cannot be banked unspent)
 *
 * Small, cheap steps:
 *   fan_mail      after a Tour with 3 or more match wins: bond with random idols you already know
 *   loose_change  the first shop of a Tour is cheaper
 *   encore_tips   an Encore win pays more Tour Medals
 *   collector     match wins pay more Tour Medals
 *   warmup        extra cards in the opening hand of the first match (of the Tour, then of each map)
 * One or two levels:
 *   charm_pocket  a spare charm to switch to at a rest stop
 *   reroll_token  free rerolls: a card offer, a shop's stock, a paid gacha roll or a studio reroll
 *   reroll_deal   every reroll costs fewer Tour Medals
 *   matching_set  a Workshop change goes on more copies of the card, at the top level on all of them
 *   trainee       the first card offer of a Tour holds one more card
 *   souvenir      start with random items
 *   scout         the map names the opponent of every match on it
 *   polish        charm wins count for more towards charm levels
 *
 * What they do inside a run is in TourMetaRun.php.
 */

/** id => Tour Medal cost of each level, in order. */
const TOUR_META_UPGRADES = [
    'rehearsal' => [150, 300, 500],
    'stamina' => [400],
    'advance' => [100, 200, 300],
    'fan_mail' => [40, 60, 80, 100, 120],
    'loose_change' => [50, 75, 100, 125],
    'encore_tips' => [40, 60, 80, 100],
    'collector' => [60, 90, 120, 150, 180],
    'warmup' => [80, 120, 160],
    'charm_pocket' => [300],
    'reroll_token' => [150, 250],
    'reroll_deal' => [250, 400, 600],
    'matching_set' => [250, 400, 600],
    'trainee' => [200],
    'souvenir' => [150, 250],
    'scout' => [200],
    'polish' => [500, 700],
];
/** The number a level gives, where that is not the level itself (index = level, 0 = not bought). */
const TOUR_META_VALUES = [
    'rehearsal' => [0, 25, 50, 75],
    'advance' => [0, 20, 40, 60],
    'loose_change' => [0, 5, 10, 15, 20],
    'encore_tips' => [0, 5, 10, 15, 20],
    'collector' => [0, 3, 6, 9, 12, 15],
    'reroll_deal' => [0, 20, 40, 60],
    'polish' => [0, 25, 50],
];
/** Fan Mail counts for a Tour with at least this many match wins. */
const TOUR_META_FAN_WINS = 3;
/** What each level gives (index = level, 0 = not bought). */
const TOUR_META_REHEARSAL_PCT = [0, 25, 50, 75];
const TOUR_META_ADVANCE = [0, 20, 40, 60];

/** Levels for every upgrade id from any stored value: unknown ids dropped, levels clamped. */
function tourMetaLevels($raw): array {
    $out = [];
    foreach (TOUR_META_UPGRADES as $id => $costs) {
        $lv = is_array($raw) ? intval($raw[$id] ?? 0) : 0;
        $out[$id] = max(0, min(count($costs), $lv));
    }
    return $out;
}

/** Cost of the next level of an upgrade, or null when it is at its top level (or unknown). */
function tourMetaNextCost(array $levels, string $id): ?int {
    $costs = TOUR_META_UPGRADES[$id] ?? null;
    $lv = intval($levels[$id] ?? 0);
    return (is_array($costs) && isset($costs[$lv])) ? intval($costs[$lv]) : null;
}

/** What level $lv of an upgrade gives: its number from TOUR_META_VALUES, or the level itself. */
function tourMetaValueAt(string $id, int $lv): int {
    return isset(TOUR_META_VALUES[$id]) ? intval(TOUR_META_VALUES[$id][$lv] ?? 0) : $lv;
}

/** What the client sees of an account's Tour progress. */
function tourMetaView(int $balance, array $levels): array {
    $levels = tourMetaLevels($levels);
    $rows = [];
    foreach (TOUR_META_UPGRADES as $id => $costs) {
        $lv = $levels[$id];
        $row = ['id' => $id, 'level' => $lv, 'max' => count($costs), 'cost' => tourMetaNextCost($levels, $id)];
        $row['now'] = tourMetaValueAt($id, $lv);
        $row['next'] = $lv < count($costs) ? tourMetaValueAt($id, $lv + 1) : null;
        $rows[] = $row;
    }
    return ['balance' => max(0, $balance), 'upgrades' => $rows];
}

/**
 * Ask the account host. $payload carries "op" ("meta_get" | "meta_buy"), "discord_id" and, for a
 * purchase, "id". Returns the host's answer ({"success": true, "balance", "upgrades"} or
 * {"success": false, "code"}), or null when it could not be reached. Call with no lock held.
 */
function tourMetaCall(array $payload): ?array {
    try {
        require_once __DIR__ . '/../../../match_bridge.php';
        if (tcgMissionShouldWriteOnHostinger()) {
            // Tests replace the HTTP call with a callable so no request ever leaves the process.
            $post = $GLOBALS['__tcg_tour_payout_post'] ?? null;
            $reply = is_callable($post)
                ? $post($payload)
                : tcgMatchBridgeHttpPostJson(tcgHostingerAccountActionUrl('tour_apply_result'), $payload, 12);
            return is_array($reply) ? $reply : null;
        }
        require_once __DIR__ . '/../../../tour_payout.php';
        return tcgTourMetaOp($payload);
    } catch (Throwable $e) {
        return null;
    }
}

/** ['balance' => int, 'upgrades' => levels] of an account, or null when it could not be read. */
function tourMetaFetch(string $uid): ?array {
    $res = tourMetaCall(['op' => 'meta_get', 'discord_id' => $uid]);
    if (!is_array($res) || empty($res['success'])) {
        return null;
    }
    return [
        'balance' => max(0, intval($res['balance'] ?? 0)),
        'upgrades' => tourMetaLevels($res['upgrades'] ?? []),
        // What the account has earned towards idol charms (empty from an account host that knows none yet).
        'charms' => tourCharmDataClean($res['charms'] ?? null),
    ];
}
