<?php
/**
 * Monthly seasonal ladder beside lifetime Elo.
 *
 * Season 1 starts 2026-10-01 00:00 UTC. One ladder for standard ranked only.
 * Rollover is lazy (next account or ranked request after the month flips). Peak-rank
 * season-end rewards and (from Season 2) one-time rank-up rewards are published as
 * per-player Gifts — claimed from the hub Gifts menu, not paid into the wallet instantly.
 * Pink S is the live top 10 who have filled Green S, not a permanent promotion.
 *
 * Ladder points are independent of all-time Elo. Match win deltas use each
 * player's current seasonal step only (same-step ≈ 16; upsets vs higher steps
 * pay more). Loss deltas use that same base, then scale down by the loser's
 * step so early ranks bleed much less than they gain.
 *
 * Rule sets: Season 1 (2026-10) keeps its original curve. From Season 2 on
 * (every later season id) losses cost nothing below A Green, A Green is the
 * floor once reached, losses from A up are softer, and each tier pays a
 * one-time rank-up reward the first time it is reached in a season.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/game_mode.php';

const TCG_SEASON_EPOCH = 1790812800; // 2026-10-01 00:00:00 UTC
const TCG_SEASON_POINTS = 100;
const TCG_SEASON_GREEN_S_STEP = 6;
const TCG_SEASON_PINK_S_STEP = 7;
/** Players who have filled Green S. Only this many hold Pink S at once. */
const TCG_SEASON_PINK_S_SLOTS = 10;

/** @var list<array{key:string,letter:string,tone:string}> */
const TCG_SEASON_STEPS = [
    ['key' => 'c-green', 'letter' => 'C', 'tone' => 'green'],
    ['key' => 'c-pink', 'letter' => 'C', 'tone' => 'pink'],
    ['key' => 'b-green', 'letter' => 'B', 'tone' => 'green'],
    ['key' => 'b-pink', 'letter' => 'B', 'tone' => 'pink'],
    ['key' => 'a-green', 'letter' => 'A', 'tone' => 'green'],
    ['key' => 'a-pink', 'letter' => 'A', 'tone' => 'pink'],
    ['key' => 's-green', 'letter' => 'S', 'tone' => 'green'],
    ['key' => 's-pink', 'letter' => 'S', 'tone' => 'pink'],
];

/** @var array<int,array{coins:int,gems:int,packs:int}> */
const TCG_SEASON_REWARDS = [
    0 => ['coins' => 400, 'gems' => 150, 'packs' => 0],
    1 => ['coins' => 600, 'gems' => 200, 'packs' => 0],
    2 => ['coins' => 1200, 'gems' => 400, 'packs' => 0],
    3 => ['coins' => 1800, 'gems' => 600, 'packs' => 0],
    4 => ['coins' => 2500, 'gems' => 800, 'packs' => 2],
    5 => ['coins' => 3500, 'gems' => 1000, 'packs' => 3],
    6 => ['coins' => 4500, 'gems' => 1300, 'packs' => 4],
    7 => ['coins' => 6000, 'gems' => 2000, 'packs' => 5],
];

/**
 * Extra Scouting Tickets in the season-end reward from Season 2 on, by the highest rank reached.
 *
 * @var array<int,array{ticket_sr:int,ticket_ur:int}>
 */
const TCG_SEASON_END_TICKETS = [
    3 => ['ticket_sr' => 1, 'ticket_ur' => 0],
    4 => ['ticket_sr' => 1, 'ticket_ur' => 0],
    5 => ['ticket_sr' => 2, 'ticket_ur' => 0],
    6 => ['ticket_sr' => 2, 'ticket_ur' => 1],
    7 => ['ticket_sr' => 2, 'ticket_ur' => 2],
];

/** Season ids after this one use rule set 2. */
const TCG_SEASON_RULES_V2_AFTER = '2026-10';

/** Season ids after this one (January 2027 on) use rule set 3: small losses at B, softer rematches, better A / S rank-ups. */
const TCG_SEASON_RULES_V3_AFTER = '2026-12';

/**
 * Loss scale by the loser's step (Pink S scores as Green S), per rule set.
 * Same-step base is 16, so e.g. v2 A Green loses about 5, A Pink 7, S 10.
 *
 * @var array<int,array<int,float>>
 */
const TCG_SEASON_LOSS_SCALES = [
    1 => [0 => 0.0, 1 => 0.0, 2 => 0.25, 3 => 0.40, 4 => 0.60, 5 => 0.80, 6 => 1.0],
    2 => [0 => 0.0, 1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.30, 5 => 0.45, 6 => 0.60],
    3 => [0 => 0.0, 1 => 0.0, 2 => 0.15, 3 => 0.25, 4 => 0.30, 5 => 0.45, 6 => 0.60],
];

/**
 * One-time rewards the first time a tier is reached in a season (rule set 2 only).
 * Step 7 (Pink S) pays when the top-10 slot is first held.
 *
 * @var array<int,array{coins:int,gems:int,tickets:int,ticket_sr:int}>
 */
const TCG_SEASON_RANKUP_REWARDS = [
    1 => ['coins' => 100, 'gems' => 0, 'tickets' => 0, 'ticket_sr' => 0],
    2 => ['coins' => 200, 'gems' => 50, 'tickets' => 0, 'ticket_sr' => 0],
    3 => ['coins' => 300, 'gems' => 100, 'tickets' => 0, 'ticket_sr' => 0],
    4 => ['coins' => 500, 'gems' => 150, 'tickets' => 5, 'ticket_sr' => 0],
    5 => ['coins' => 750, 'gems' => 200, 'tickets' => 5, 'ticket_sr' => 1],
    6 => ['coins' => 1000, 'gems' => 300, 'tickets' => 10, 'ticket_sr' => 1],
    7 => ['coins' => 1500, 'gems' => 500, 'tickets' => 10, 'ticket_sr' => 2],
];

/**
 * Rank-up rewards that replace the ones above from rule set 3 on. packs = cards in one PR pack
 * (a normal ranked PR pack has 3).
 *
 * @var array<int,array{coins:int,gems:int,tickets:int,ticket_sr:int,packs:int}>
 */
const TCG_SEASON_RANKUP_REWARDS_V3 = [
    4 => ['coins' => 750, 'gems' => 300, 'tickets' => 5, 'ticket_sr' => 0, 'packs' => 3],
    5 => ['coins' => 1000, 'gems' => 400, 'tickets' => 5, 'ticket_sr' => 1, 'packs' => 3],
    6 => ['coins' => 1500, 'gems' => 600, 'tickets' => 10, 'ticket_sr' => 1, 'packs' => 4],
    7 => ['coins' => 2000, 'gems' => 800, 'tickets' => 10, 'ticket_sr' => 2, 'packs' => 5],
];

/** The season whose first rank-up gifts went out before the rule set 3 amounts did. */
const TCG_SEASON_RANKUP_TOPUP_SEASON = '2027-01';

/** @return array<string,int>|null the one-time reward for reaching a step under a rule set */
function tcgSeasonRankUpReward(int $step, int $rulesVersion): ?array {
    if ($rulesVersion < 2) {
        return null;
    }
    if ($rulesVersion >= 3 && isset(TCG_SEASON_RANKUP_REWARDS_V3[$step])) {
        return TCG_SEASON_RANKUP_REWARDS_V3[$step];
    }
    return TCG_SEASON_RANKUP_REWARDS[$step] ?? null;
}

/** Rule set for a season id (default: the current season). 1 = Season 1, 2 = Nov-Dec 2026, 3 = January 2027 onward. */
function tcgSeasonRulesVersion(?string $seasonId = null): int {
    if ($seasonId === null) {
        $clock = tcgSeasonClockInfo();
        $seasonId = !empty($clock['active']) ? (string)($clock['id'] ?? '') : '';
    }
    if ($seasonId === '' || !preg_match('/^\d{4}-\d{2}$/', $seasonId)) {
        return 1;
    }
    if (strcmp($seasonId, TCG_SEASON_RULES_V3_AFTER) > 0) {
        return 3;
    }
    return strcmp($seasonId, TCG_SEASON_RULES_V2_AFTER) > 0 ? 2 : 1;
}

/**
 * protect_below: steps under this lose no points. floor: a loss can never demote below this step.
 * win_k / win_min / win_max: the win-side point scale (Season 2 pays about 25% more). Loss amounts are
 * always scaled from the original Season 1 win scale (see tcgSeasonPointDelta $lossBase), so raising wins
 * does not raise losses.
 *
 * @return array{version:int,protect_below:int,floor:int,win_k:int,win_min:int,win_max:int}
 */
function tcgSeasonRules(?int $version = null): array {
    $version = $version ?? tcgSeasonRulesVersion();
    if ($version >= 3) {
        // C loses nothing. B loses a little but never falls back to C; A can fall to B.
        return ['version' => 3, 'protect_below' => 2, 'floor' => 2, 'win_k' => 40, 'win_min' => 10, 'win_max' => 40];
    }
    if ($version === 2) {
        return ['version' => 2, 'protect_below' => 4, 'floor' => 4, 'win_k' => 40, 'win_min' => 10, 'win_max' => 40];
    }
    return ['version' => 1, 'protect_below' => 2, 'floor' => 1, 'win_k' => 32, 'win_min' => 8, 'win_max' => 32];
}

function tcgSeasonNow(): int {
    if (isset($GLOBALS['TCG_SEASON_NOW']) && is_numeric($GLOBALS['TCG_SEASON_NOW'])) {
        return (int)$GLOBALS['TCG_SEASON_NOW'];
    }
    return time();
}

function tcgSeasonEnsureSchema(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS tcg_season_rank (
        discord_id TEXT NOT NULL,
        game_mode TEXT NOT NULL,
        season_id TEXT NOT NULL,
        step INTEGER NOT NULL DEFAULT 0,
        points INTEGER NOT NULL DEFAULT 0,
        peak_step INTEGER NOT NULL DEFAULT 0,
        wins INTEGER NOT NULL DEFAULT 0,
        losses INTEGER NOT NULL DEFAULT 0,
        updated_at INTEGER NOT NULL,
        PRIMARY KEY (discord_id, game_mode),
        FOREIGN KEY (discord_id) REFERENCES tcg_users(discord_id) ON DELETE CASCADE
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS tcg_season_history (
        discord_id TEXT NOT NULL,
        game_mode TEXT NOT NULL,
        season_id TEXT NOT NULL,
        season_number INTEGER NOT NULL,
        step INTEGER NOT NULL,
        points INTEGER NOT NULL,
        peak_step INTEGER NOT NULL,
        wins INTEGER NOT NULL DEFAULT 0,
        losses INTEGER NOT NULL DEFAULT 0,
        coins INTEGER NOT NULL DEFAULT 0,
        star_gems INTEGER NOT NULL DEFAULT 0,
        pr_packs INTEGER NOT NULL DEFAULT 0,
        packs_granted INTEGER NOT NULL DEFAULT 0,
        title_id TEXT,
        closed_at INTEGER NOT NULL,
        PRIMARY KEY (discord_id, game_mode, season_id),
        FOREIGN KEY (discord_id) REFERENCES tcg_users(discord_id) ON DELETE CASCADE
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tcg_season_rank_board
        ON tcg_season_rank(game_mode, season_id, step, points)');
    // One row per tier reached in a season (rank-up rewards are paid once). notified = shown to the player.
    $db->exec('CREATE TABLE IF NOT EXISTS tcg_season_rankup (
        discord_id TEXT NOT NULL,
        game_mode TEXT NOT NULL,
        season_id TEXT NOT NULL,
        step INTEGER NOT NULL,
        granted_at INTEGER NOT NULL,
        notified INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (discord_id, game_mode, season_id, step),
        FOREIGN KEY (discord_id) REFERENCES tcg_users(discord_id) ON DELETE CASCADE
    )');
    tcgDbEnsureColumn($db, 'tcg_match_queue', 'season_step', 'INTEGER NOT NULL DEFAULT -1');
}

/**
 * Year and within-year season number for a YYYY-MM id.
 * October 2026 is 2026 Season 1. January 2027 is 2027 Season 1.
 * A full calendar year is seasons 1 through 12.
 *
 * @return array{year:int,number:int}|null
 */
function tcgSeasonLabelParts(string $seasonId): ?array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $seasonId, $m)) {
        return null;
    }
    $year = (int)$m[1];
    $month = (int)$m[2];
    if ($month < 1 || $month > 12 || $year < 2026) {
        return null;
    }
    if ($year === 2026 && $month < 10) {
        return null;
    }
    $number = ($year === 2026) ? ($month - 9) : $month;
    return ['year' => $year, 'number' => $number];
}

function tcgSeasonNumberFromId(string $seasonId): int {
    $parts = tcgSeasonLabelParts($seasonId);
    return $parts['number'] ?? 0;
}

function tcgSeasonLabel(string $seasonId): string {
    $parts = tcgSeasonLabelParts($seasonId);
    if ($parts === null) {
        return 'Season';
    }
    return $parts['year'] . ' Season ' . $parts['number'];
}

/**
 * @return array{active:bool,id?:string,number?:int,label?:string,starts_at?:int,ends_at?:int,now:int}
 */
function tcgSeasonClockInfo(): array {
    $now = tcgSeasonNow();
    if ($now < TCG_SEASON_EPOCH) {
        return ['active' => false, 'now' => $now];
    }
    $year = (int)gmdate('Y', $now);
    $month = (int)gmdate('n', $now);
    $id = sprintf('%04d-%02d', $year, $month);
    $number = tcgSeasonNumberFromId($id);
    return [
        'active' => true,
        'id' => $id,
        'number' => $number,
        'label' => tcgSeasonLabel($id),
        'starts_at' => gmmktime(0, 0, 0, $month, 1, $year),
        'ends_at' => gmmktime(0, 0, 0, $month + 1, 1, $year),
        'now' => $now,
    ];
}

function tcgSeasonClampDelta(int $delta, ?int $rulesVersion = null): int {
    $rules = tcgSeasonRules($rulesVersion);
    $n = abs($delta);
    if ($n < $rules['win_min']) {
        $n = $rules['win_min'];
    }
    if ($n > $rules['win_max']) {
        $n = $rules['win_max'];
    }
    return $n;
}

/**
 * Cap a loss amount without the win-side floor of 8, so soft early-rank losses
 * (e.g. −4 at Green B) are not forced back up to −8.
 */
function tcgSeasonClampLossDelta(int $delta): int {
    $n = abs($delta);
    if ($n > 32) {
        $n = 32;
    }
    return $n;
}

/**
 * Points exchanged for a ranked seasonal win from seasonal steps only.
 * Pink S scores as Green S. Same-step matches yield 16; beating a higher
 * seasonal rank yields more (up to 32), beating a lower one less (floor 8).
 */
function tcgSeasonPointDelta(int $winnerStep, int $loserStep, ?int $rulesVersion = null, bool $lossBase = false): int {
    $w = tcgSeasonClampStep($winnerStep);
    $l = tcgSeasonClampStep($loserStep);
    if ($w >= TCG_SEASON_PINK_S_STEP) {
        $w = TCG_SEASON_GREEN_S_STEP;
    }
    if ($l >= TCG_SEASON_PINK_S_STEP) {
        $l = TCG_SEASON_GREEN_S_STEP;
    }
    // $lossBase: the original (Season 1) scale, which the loser's loss is taken from in every season.
    $version = $lossBase ? 1 : tcgSeasonRules($rulesVersion)['version'];
    $k = tcgSeasonRules($version)['win_k'];
    // Scale 2 across 0–6 steps: ±2 ranks ≈ underdog ~29 / favorite floor 8 (Season 2 win scale: 37 / 10).
    $expectedW = 1 / (1 + pow(10, ($l - $w) / 2));
    return tcgSeasonClampDelta((int)round($k * (1 - $expectedW)), $version);
}

/**
 * Loss severity vs the win-side base, by the loser's seasonal step.
 * C is fully protected in tcgSeasonMovePoints (scale 0). B starts soft and
 * ramps to full parity at Green S / Pink S.
 *
 * Same-step base 16 → approx loss: B−4, B+−6, A−10, A+−13, S−16.
 */
function tcgSeasonLossScale(int $loserStep, ?int $rulesVersion = null): float {
    $step = tcgSeasonClampStep($loserStep);
    if ($step >= TCG_SEASON_PINK_S_STEP) {
        $step = TCG_SEASON_GREEN_S_STEP;
    }
    $version = tcgSeasonRules($rulesVersion)['version'];
    return TCG_SEASON_LOSS_SCALES[$version][$step] ?? 1.0;
}

/**
 * Apply the loser's step soft-loss curve to a win-side base delta.
 */
function tcgSeasonLossDelta(int $baseDelta, int $loserStep, ?int $rulesVersion = null): int {
    $base = tcgSeasonClampDelta($baseDelta, 1);
    $scale = tcgSeasonLossScale($loserStep, $rulesVersion);
    if ($scale <= 0) {
        return 0;
    }
    $scaled = (int)round($base * $scale);
    // Soft floor so a scaled loss still moves the bar a little at B+.
    if ($scaled < 2) {
        $scaled = 2;
    }
    return tcgSeasonClampLossDelta(min($base, $scaled));
}

/**
 * Resolve a player's seasonal step for delta math (0 if no row yet).
 */
function tcgSeasonStepForDelta(string $discordId, string $gameMode): int {
    $row = tcgSeasonLoadRow($discordId, $gameMode);
    if (!$row) {
        return 0;
    }
    $clock = tcgSeasonClockInfo();
    if (!empty($clock['active']) && (string)$row['season_id'] !== (string)$clock['id']) {
        return 0;
    }
    return tcgSeasonClampStep((int)$row['step']);
}

function tcgSeasonClampStep(int $step): int {
    if ($step < 0) {
        return 0;
    }
    if ($step > 7) {
        return 7;
    }
    return $step;
}

/**
 * Win adds points (and promotes through Green S). A loss on C does nothing.
 * Everywhere else, losses drain the bar and demote into lower ranks when the
 * bar goes negative (remainder carries into the new tier — never clamp a
 * mid-bar loss to 0 while staying on the same tier). Demotion stops at Pink C;
 * once on C, further losses stay protected.
 * Pink S is not earned by filling the bar. Points on Green S keep climbing
 * and the top 10 qualified players are assigned Pink S separately.
 *
 * @return array{step:int,points:int}
 */
function tcgSeasonMovePoints(
    int $step,
    int $points,
    int $delta,
    bool $win,
    ?int $rulesVersion = null,
    bool $allowBelowWinMin = false
): array {
    $step = tcgSeasonClampStep($step);
    if ($step >= TCG_SEASON_PINK_S_STEP) {
        $step = TCG_SEASON_GREEN_S_STEP;
    }
    $points = max(0, $points);
    if (!$win) {
        $rules = tcgSeasonRules($rulesVersion);
        // Soft-scaled loss amounts may be below the win floor of 8.
        $delta = tcgSeasonClampLossDelta($delta);
        // Protected ranks (rule sets 1 and 3: C; rule set 2: C and B): no point loss, no demotion.
        if ($step < $rules['protect_below']) {
            return ['step' => $step, 'points' => $points];
        }
        $points -= $delta;
        // Demote while the bar is overdrawn, never below the floor (rule set 1: Pink C; 2: A Green; 3: B Green).
        // Land on the lower tier with the remainder (e.g. 10 − 32 → 78), never wipe to 0 in place.
        while ($points < 0 && $step > $rules['floor']) {
            $step--;
            $points += TCG_SEASON_POINTS;
        }
        if ($points < 0) {
            $points = 0;
        }
        return ['step' => $step, 'points' => $points];
    }
    // Explicit 0 (rematch dampening) must not be re-floored to win_min.
    if ($delta <= 0) {
        return ['step' => $step, 'points' => $points];
    }
    if ($allowBelowWinMin) {
        // Rematch-scaled wins may sit under win_min; still cap at win_max.
        $rules = tcgSeasonRules($rulesVersion);
        if ($delta > $rules['win_max']) {
            $delta = $rules['win_max'];
        }
    } else {
        $delta = tcgSeasonClampDelta($delta, $rulesVersion);
    }
    $points += $delta;
    while ($points >= TCG_SEASON_POINTS && $step < TCG_SEASON_GREEN_S_STEP) {
        $points -= TCG_SEASON_POINTS;
        $step++;
    }
    return ['step' => $step, 'points' => $points];
}

/**
 * Reverse one seasonal win. Pink S is scored as Green S, matching move().
 *
 * @return array{step:int,points:int}
 */
function tcgSeasonUndoWin(int $step, int $points, int $delta): array {
    $step = tcgSeasonClampStep($step);
    if ($step >= TCG_SEASON_PINK_S_STEP) {
        $step = TCG_SEASON_GREEN_S_STEP;
    }
    $points = max(0, $points) - max(0, $delta);
    while ($points < 0 && $step > 0) {
        $step--;
        $points += TCG_SEASON_POINTS;
    }
    if ($points < 0) {
        $points = 0;
    }
    return ['step' => $step, 'points' => $points];
}

/**
 * Reverse one seasonal loss. A zero delta is a protected C loss and changes nothing.
 *
 * @return array{step:int,points:int}
 */
function tcgSeasonUndoLoss(int $step, int $points, int $delta): array {
    $step = tcgSeasonClampStep($step);
    if ($step >= TCG_SEASON_PINK_S_STEP) {
        $step = TCG_SEASON_GREEN_S_STEP;
    }
    $points = max(0, $points);
    $delta = max(0, $delta);
    if ($delta === 0) {
        return ['step' => $step, 'points' => $points];
    }
    $points += $delta;
    while ($points >= TCG_SEASON_POINTS && $step < TCG_SEASON_GREEN_S_STEP) {
        $points -= TCG_SEASON_POINTS;
        $step++;
    }
    return ['step' => $step, 'points' => $points];
}

/**
 * Pink S is the current top 10 players in this mode who have filled Green S
 * (100 points on that step). A higher score takes the slot and the previous
 * 10th returns to Green S. The Pink S peak is live: only the current holders
 * keep it for the end-of-season reward.
 */
function tcgSeasonAssignPinkSlots(string $gameMode, string $seasonId): array {
    if ($gameMode === '' || $seasonId === '') {
        return [];
    }
    $db = tcgDb();
    $banExclude = '';
    if (function_exists('tcgBanEnsureSchema') && function_exists('tcgBanLeaderboardExcludeSql')) {
        tcgBanEnsureSchema();
        // Must qualify the outer table — bare "discord_id" resolves to b.discord_id
        // inside the NOT EXISTS, so any active ban empties the Pink S pool.
        $banExclude = tcgBanLeaderboardExcludeSql('tcg_season_rank.discord_id');
    }
    $stmt = $db->prepare('SELECT discord_id FROM tcg_season_rank
        WHERE game_mode = ? AND season_id = ? AND step >= ? AND points >= ?' . $banExclude . '
        ORDER BY points DESC, wins DESC, updated_at ASC, discord_id ASC');
    $stmt->execute([$gameMode, $seasonId, TCG_SEASON_GREEN_S_STEP, TCG_SEASON_POINTS]);
    $keep = [];
    while ($id = $stmt->fetchColumn()) {
        $keep[] = (string)$id;
        if (count($keep) >= TCG_SEASON_PINK_S_SLOTS) {
            break;
        }
    }
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE tcg_season_rank
            SET step = ?,
                peak_step = CASE WHEN peak_step > ? THEN ? ELSE peak_step END
            WHERE game_mode = ? AND season_id = ? AND step >= ?')
            ->execute([
                TCG_SEASON_GREEN_S_STEP,
                TCG_SEASON_GREEN_S_STEP,
                TCG_SEASON_GREEN_S_STEP,
                $gameMode,
                $seasonId,
                TCG_SEASON_PINK_S_STEP,
            ]);
        if ($keep !== []) {
            $placeholders = implode(',', array_fill(0, count($keep), '?'));
            $promote = $db->prepare('UPDATE tcg_season_rank
                SET step = ?, peak_step = ?
                WHERE game_mode = ? AND season_id = ? AND discord_id IN (' . $placeholders . ')');
            $promote->execute(array_merge(
                [TCG_SEASON_PINK_S_STEP, TCG_SEASON_PINK_S_STEP, $gameMode, $seasonId],
                $keep
            ));
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    // Rank-up reward for holding Pink S (paid once per season; not unpaid again if the slot is lost and regained).
    $paid = [];
    foreach ($keep as $id) {
        $reward = tcgSeasonGrantRankUp($id, $gameMode, $seasonId, TCG_SEASON_PINK_S_STEP, false);
        if ($reward !== null) {
            $paid[$id] = $reward;
        }
    }
    return $paid;
}

/**
 * Turn a season / rank-up reward array into gift reward rows (coins, gems, tickets, PR pack).
 *
 * @param array<string,mixed> $reward
 * @return list<array<string,mixed>>
 */
function tcgSeasonRewardToGiftItems(array $reward): array {
    $out = [];
    $coins = max(0, (int)($reward['coins'] ?? 0));
    $gems = max(0, (int)($reward['gems'] ?? $reward['star_gems'] ?? 0));
    $tickets = max(0, (int)($reward['tickets'] ?? 0));
    $sr = max(0, (int)($reward['ticket_sr'] ?? 0));
    $ur = max(0, (int)($reward['ticket_ur'] ?? 0));
    $packs = max(0, (int)($reward['packs'] ?? $reward['pr_packs'] ?? 0));
    if ($coins > 0) {
        $out[] = ['type' => 'coins', 'amount' => $coins];
    }
    if ($gems > 0) {
        $out[] = ['type' => 'star_gems', 'amount' => $gems];
    }
    if ($tickets > 0) {
        $out[] = ['type' => 'scouting_ticket', 'amount' => $tickets];
    }
    if ($sr > 0) {
        $out[] = ['type' => 'scouting_ticket_sr', 'amount' => $sr];
    }
    if ($ur > 0) {
        $out[] = ['type' => 'scouting_ticket_ur', 'amount' => $ur];
    }
    if ($packs > 0) {
        $out[] = ['type' => 'pr_pack', 'amount' => max(1, min(15, $packs))];
    }
    return $out;
}

function tcgSeasonGiftIdShortMode(string $gameMode): string {
    return $gameMode === 'starters' ? 'starters' : 'standard';
}

/**
 * Offer (or re-offer) a per-player gift. Returns the gift id when the gift row exists after the call.
 *
 * @param list<array<string,mixed>> $items
 */
function tcgSeasonOfferRewardGift(
    string $discordId,
    string $giftId,
    string $titleEn,
    string $bodyEn,
    array $items,
    string $titleKey = '',
    string $image = ''
): ?string {
    if ($items === []) {
        return null;
    }
    if (!function_exists('tcgGiftsOfferToUser')) {
        require_once __DIR__ . '/gifts.php';
    }
    tcgGiftsOfferToUser($discordId, $giftId, $titleEn, $bodyEn, $items, $titleKey, $image, null);
    return $giftId;
}

/**
 * Record the one-time rank-up and publish a Gifts-menu claim (rule set 2). Currencies are not
 * added to the wallet until the player claims. Returns the reward payload when newly offered,
 * or null (already offered, rule set 1, or no reward).
 *
 * @return array<string,mixed>|null
 */
function tcgSeasonGrantRankUp(string $discordId, string $gameMode, string $seasonId, int $step, bool $notified): ?array {
    $reward = tcgSeasonRankUpReward($step, tcgSeasonRulesVersion($seasonId));
    if ($reward === null) {
        return null;
    }
    $db = tcgDb();
    // notified=1 always: the hub Gifts badge is the notice (no instant wallet toast).
    $ins = $db->prepare('INSERT OR IGNORE INTO tcg_season_rankup
        (discord_id, game_mode, season_id, step, granted_at, notified) VALUES (?, ?, ?, ?, ?, 1)');
    $ins->execute([$discordId, $gameMode, $seasonId, $step, tcgSeasonNow()]);
    $def = tcgSeasonStepDef($step);
    $rankLabel = trim($def['letter'] . ' ' . ucfirst($def['tone']));
    $giftId = 'season-rankup-' . $seasonId . '-' . tcgSeasonGiftIdShortMode($gameMode) . '-' . $discordId . '-s' . $step;
    if ($ins->rowCount() < 1) {
        tcgSeasonTopUpRankUpGift($discordId, $seasonId, $step, $giftId, $reward, $rankLabel);
        return null;
    }
    $items = tcgSeasonRewardToGiftItems($reward);
    // title_key left empty so the personalized title/body (rank + season) are shown as-is.
    tcgSeasonOfferRewardGift(
        $discordId,
        $giftId,
        tcgSeasonLabel($seasonId) . ' — Rank-up (' . $rankLabel . ')',
        'You reached ' . $rankLabel . ' for the first time this season. Claim your rank-up rewards in Gifts.',
        $items,
        '',
        tcgSeasonIconUrl($step)
    );
    return [
        'step' => $step,
        'key' => $def['key'],
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'via_gift' => true,
        'gift_id' => $giftId,
    ] + $reward;
}

/**
 * Players who reached a rank on January 1 before the raised amounts went live got the old gift.
 * Offer the difference once as its own gift; the original may already be claimed.
 *
 * @param array<string,int> $reward the current reward for the step
 */
function tcgSeasonTopUpRankUpGift(
    string $discordId,
    string $seasonId,
    int $step,
    string $giftId,
    array $reward,
    string $rankLabel
): void {
    if ($seasonId !== TCG_SEASON_RANKUP_TOPUP_SEASON || !isset(TCG_SEASON_RANKUP_REWARDS_V3[$step])) {
        return;
    }
    if (!function_exists('tcgGiftsOfferToUser')) {
        require_once __DIR__ . '/gifts.php';
    }
    tcgGiftsEnsureSchema();
    $st = tcgDb()->prepare('SELECT rewards FROM tcg_gifts WHERE id = ?');
    $st->execute([$giftId]);
    $raw = $st->fetchColumn();
    $given = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($given)) {
        return;
    }
    $had = [];
    foreach ($given as $row) {
        $had[(string)($row['type'] ?? '')] = (int)($row['amount'] ?? 0);
    }
    $missing = [];
    foreach (tcgSeasonRewardToGiftItems($reward) as $item) {
        $diff = (int)$item['amount'] - ($had[$item['type']] ?? 0);
        if ($diff > 0) {
            $missing[] = ['type' => $item['type'], 'amount' => $diff];
        }
    }
    tcgSeasonOfferRewardGift(
        $discordId,
        $giftId . '-topup',
        tcgSeasonLabel($seasonId) . ' — Rank-up bonus (' . $rankLabel . ')',
        'Rank-up rewards for ' . $rankLabel . ' were raised this season. Here is the difference.',
        $missing,
        '',
        tcgSeasonIconUrl($step)
    );
}

/**
 * Legacy: rank-ups used to toast from here. Rewards now sit in Gifts, so this always returns [].
 * Kept so /me callers stay compatible.
 *
 * @return list<array<string,mixed>>
 */
function tcgSeasonTakePendingRankUps(string $discordId): array {
    if ($discordId !== '') {
        tcgDb()->prepare('UPDATE tcg_season_rankup SET notified = 1 WHERE discord_id = ? AND notified = 0')
            ->execute([$discordId]);
    }
    return [];
}

function tcgSeasonSoftResetStep(int $finalStep): int {
    return max(0, tcgSeasonClampStep($finalStep) - 3);
}

/**
 * Soft-reset (and any mid-ladder start) drops the player onto a step without climbing
 * through lower tiers. Offer the one-time rank-up gifts for every tier through $throughStep
 * (Green S max; Pink S is still paid only when a top-10 slot is held). Idempotent via
 * INSERT OR IGNORE inside tcgSeasonGrantRankUp.
 *
 * @return list<array<string,mixed>> newly offered rewards (empty when already granted / not v2)
 */
function tcgSeasonGrantEntryRankUpsThrough(
    string $discordId,
    string $gameMode,
    string $seasonId,
    int $throughStep
): array {
    if ($discordId === '' || tcgSeasonRulesVersion($seasonId) < 2) {
        return [];
    }
    $max = min(tcgSeasonClampStep($throughStep), TCG_SEASON_GREEN_S_STEP);
    if ($max < 1) {
        return [];
    }
    $offered = [];
    for ($s = 1; $s <= $max; $s++) {
        $reward = tcgSeasonGrantRankUp($discordId, $gameMode, $seasonId, $s, true);
        if ($reward !== null) {
            $offered[] = $reward;
        }
    }
    return $offered;
}

/** @return array{coins:int,gems:int,packs:int} */
function tcgSeasonRewardForStep(int $step, ?string $seasonId = null): array {
    $step = tcgSeasonClampStep($step);
    $reward = TCG_SEASON_REWARDS[$step] + ['ticket_sr' => 0, 'ticket_ur' => 0];
    if (tcgSeasonRulesVersion($seasonId) >= 2 && isset(TCG_SEASON_END_TICKETS[$step])) {
        $reward = TCG_SEASON_END_TICKETS[$step] + $reward;
    }
    return $reward;
}

/** @return array{key:string,letter:string,tone:string} */
function tcgSeasonStepDef(int $step): array {
    return TCG_SEASON_STEPS[tcgSeasonClampStep($step)];
}

function tcgSeasonIconUrl(int $step): string {
    return 'client/img/ranks/' . tcgSeasonStepDef($step)['key'] . '.png';
}

function tcgSeasonLadderSteps(): array {
    $out = [];
    foreach (TCG_SEASON_STEPS as $i => $def) {
        $out[] = [
            'step' => $i,
            'letter' => $def['letter'],
            'tone' => $def['tone'],
            'key' => $def['key'],
            'icon' => tcgSeasonIconUrl($i),
        ];
    }
    return $out;
}

/**
 * Before the first season, everyone sits on the lowest rank so the icon can still show.
 *
 * @return array<string,mixed>
 */
function tcgSeasonPreviewPublic(): array {
    $def = tcgSeasonStepDef(0);
    $clock = tcgSeasonClockInfo();
    $firstStarts = TCG_SEASON_EPOCH;
    $firstEnds = gmmktime(0, 0, 0, 11, 1, 2026);
    return [
        'active' => false,
        'started' => false,
        'has_row' => false,
        'season_id' => '2026-10',
        'season_number' => 1,
        'label' => tcgSeasonLabel('2026-10'),
        'starts_at' => $firstStarts,
        'ends_at' => $firstEnds,
        'now' => (int)($clock['now'] ?? tcgSeasonNow()),
        'step' => 0,
        'points' => 0,
        'progress' => 0,
        'peak_step' => 0,
        'wins' => 0,
        'losses' => 0,
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'key' => $def['key'],
        'icon' => tcgSeasonIconUrl(0),
        'peak_letter' => $def['letter'],
        'peak_tone' => $def['tone'],
        'peak_icon' => tcgSeasonIconUrl(0),
        'steps' => tcgSeasonLadderSteps(),
    ];
}

function tcgSeasonTitleId(string $seasonId, int $step): string {
    return 'season-' . $seasonId . '-' . tcgSeasonStepDef($step)['key'];
}

/** On-disk relative path (no query string). */
function tcgSeasonTitleImagePath(string $titleId): string {
    return 'client/img/titles/' . $titleId . '.png';
}

/**
 * Public image URL for a season title.
 * Cache-bust so rewritten Season 1 art ("2026 Season 1") refreshes for equipped titles.
 */
function tcgSeasonTitleImageUrl(string $titleId): string {
    return tcgSeasonTitleImagePath($titleId) . '?v=20261204';
}

function tcgSeasonTitleDefFromId(string $id): ?array {
    if (!preg_match('/^season-(\d{4}-\d{2})-([cbas])-(green|pink)$/', $id, $m)) {
        return null;
    }
    $seasonId = $m[1];
    $number = tcgSeasonNumberFromId($seasonId);
    if ($number < 1) {
        return null;
    }
    $key = $m[2] . '-' . $m[3];
    $step = null;
    foreach (TCG_SEASON_STEPS as $i => $def) {
        if ($def['key'] === $key) {
            $step = $i;
            break;
        }
    }
    if ($step === null) {
        return null;
    }
    $def = tcgSeasonStepDef($step);
    return [
        'id' => $id,
        'tier' => 'season',
        'style' => 'wide',
        'name' => tcgSeasonLabel($seasonId),
        'idol' => '',
        'idol_short' => '',
        'unit' => '',
        'image' => tcgSeasonTitleImageUrl($id),
        'unlock' => 'season',
        'unlock_plays' => 0,
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'season_id' => $seasonId,
        'season_number' => $number,
        'step' => $step,
        'sort' => 1,
    ];
}

function tcgSeasonTitleOwned(string $discordId, string $titleId): bool {
    if ($discordId === '' || $titleId === '') {
        return false;
    }
    $stmt = tcgDb()->prepare(
        'SELECT 1 FROM tcg_season_history WHERE discord_id = ? AND title_id = ? LIMIT 1'
    );
    $stmt->execute([$discordId, $titleId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Season titles this player has earned (one row per title id).
 *
 * @return list<array<string,mixed>>
 */
function tcgSeasonTitleDefsForUser(string $discordId): array {
    $stmt = tcgDb()->prepare(
        'SELECT title_id FROM tcg_season_history
         WHERE discord_id = ? AND title_id IS NOT NULL AND title_id != ""
         GROUP BY title_id
         ORDER BY season_id DESC, title_id ASC'
    );
    $stmt->execute([$discordId]);
    $out = [];
    while ($id = $stmt->fetchColumn()) {
        $def = tcgSeasonTitleDefFromId((string)$id);
        if ($def) {
            $out[] = $def;
        }
    }
    return $out;
}

/**
 * @param array<string,mixed>|null $row
 * @param array<string,mixed> $clock
 * @return array<string,mixed>
 */
function tcgSeasonFormatPublic(?array $row, array $clock): array {
    if (empty($clock['active'])) {
        return ['active' => false];
    }
    $step = $row ? tcgSeasonClampStep((int)$row['step']) : 0;
    $points = $row ? max(0, (int)$row['points']) : 0;
    $peak = $row ? tcgSeasonClampStep((int)$row['peak_step']) : $step;
    $def = tcgSeasonStepDef($step);
    $peakDef = tcgSeasonStepDef($peak);
    $progress = (int)max(0, min(100, $points));
    return [
        'active' => true,
        'has_row' => $row !== null,
        'season_id' => (string)$clock['id'],
        'season_number' => (int)$clock['number'],
        'label' => (string)$clock['label'],
        'starts_at' => (int)($clock['starts_at'] ?? 0),
        'ends_at' => (int)($clock['ends_at'] ?? 0),
        'now' => (int)($clock['now'] ?? tcgSeasonNow()),
        'step' => $step,
        'points' => $points,
        'progress' => $progress,
        'peak_step' => $peak,
        'wins' => $row ? (int)$row['wins'] : 0,
        'losses' => $row ? (int)$row['losses'] : 0,
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'key' => $def['key'],
        'icon' => tcgSeasonIconUrl($step),
        'peak_letter' => $peakDef['letter'],
        'peak_tone' => $peakDef['tone'],
        'peak_icon' => tcgSeasonIconUrl($peak),
    ];
}

function tcgSeasonRankedMode(string $gameMode): ?string {
    $mode = tcgNormalizeGameMode($gameMode);
    if ($mode !== TCG_GAME_MODE_STANDARD) {
        return null;
    }
    return $mode;
}

/** @return array<string,mixed>|null */
function tcgSeasonLoadRow(string $discordId, string $gameMode): ?array {
    $stmt = tcgDb()->prepare('SELECT * FROM tcg_season_rank WHERE discord_id = ? AND game_mode = ?');
    $stmt->execute([$discordId, $gameMode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Close a finished season once, pay the peak, and soft-reset into the current month.
 *
 * @return array<string,mixed>|null reward payload when this call paid coins/gems
 */
function tcgSeasonSettle(string $discordId, string $gameMode): ?array {
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null || $discordId === '') {
        return null;
    }
    $clock = tcgSeasonClockInfo();
    if (empty($clock['active'])) {
        return null;
    }
    $row = tcgSeasonLoadRow($discordId, $mode);
    $granted = null;
    if ($row && (string)$row['season_id'] !== (string)$clock['id']) {
        $granted = tcgSeasonCloseRow($discordId, $mode, $row, $clock);
    }
    // Soft-reset entry lands on a mid ladder step with peak already set — grant the
    // skipped lower rank-up gifts (and backfill anyone who soft-reset before this fix).
    $current = tcgSeasonLoadRow($discordId, $mode);
    if ($current && (string)$current['season_id'] === (string)$clock['id']) {
        $through = max((int)$current['step'], (int)$current['peak_step']);
        tcgSeasonGrantEntryRankUpsThrough($discordId, $mode, (string)$clock['id'], $through);
    }
    tcgSeasonFinishPendingPacks($discordId, $mode);
    return $granted;
}

/**
 * @param array<string,mixed> $row
 * @param array<string,mixed> $clock
 * @return array<string,mixed>|null
 */
function tcgSeasonCloseRow(string $discordId, string $gameMode, array $row, array $clock): ?array {
    $oldId = (string)$row['season_id'];
    $finalStep = tcgSeasonClampStep((int)$row['step']);
    $peak = tcgSeasonClampStep(max($finalStep, (int)$row['peak_step']));
    $reward = tcgSeasonRewardForStep($peak, $oldId);
    $titleId = tcgSeasonTitleId($oldId, $peak);
    $number = tcgSeasonNumberFromId($oldId);
    tcgSeasonEnsureTitleFile($oldId, $peak);
    $resetStep = tcgSeasonSoftResetStep($finalStep);
    $now = tcgSeasonNow();
    $db = tcgDb();
    $paid = false;
    $db->beginTransaction();
    try {
        $have = $db->prepare('SELECT 1 FROM tcg_season_history WHERE discord_id = ? AND game_mode = ? AND season_id = ?');
        $have->execute([$discordId, $gameMode, $oldId]);
        if ($have->fetchColumn()) {
            $db->prepare('UPDATE tcg_season_rank
                SET season_id = ?, step = ?, points = 0, peak_step = ?, wins = 0, losses = 0, updated_at = ?
                WHERE discord_id = ? AND game_mode = ? AND season_id = ?')
                ->execute([$clock['id'], $resetStep, $resetStep, $now, $discordId, $gameMode, $oldId]);
            $db->commit();
            // History already closed — still ensure soft-reset entry gifts for the new season.
            tcgSeasonGrantEntryRankUpsThrough($discordId, $gameMode, (string)$clock['id'], $resetStep);
            return null;
        }
        // packs_granted=1: PR packs (if any) ship inside the gift claim, not via FinishPendingPacks.
        $ins = $db->prepare('INSERT INTO tcg_season_history (
            discord_id, game_mode, season_id, season_number, step, points, peak_step,
            wins, losses, coins, star_gems, pr_packs, packs_granted, title_id, closed_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
        $ins->execute([
            $discordId,
            $gameMode,
            $oldId,
            $number,
            $finalStep,
            max(0, (int)$row['points']),
            $peak,
            (int)$row['wins'],
            (int)$row['losses'],
            $reward['coins'],
            $reward['gems'],
            $reward['packs'],
            $titleId,
            $now,
        ]);
        $paid = $ins->rowCount() > 0;
        $db->prepare('UPDATE tcg_season_rank
            SET season_id = ?, step = ?, points = 0, peak_step = ?, wins = 0, losses = 0, updated_at = ?
            WHERE discord_id = ? AND game_mode = ? AND season_id = ?')
            ->execute([$clock['id'], $resetStep, $resetStep, $now, $discordId, $gameMode, $oldId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'constraint')) {
            $db->prepare('UPDATE tcg_season_rank
                SET season_id = ?, step = ?, points = 0, peak_step = ?, wins = 0, losses = 0, updated_at = ?
                WHERE discord_id = ? AND game_mode = ? AND season_id = ?')
                ->execute([$clock['id'], $resetStep, $resetStep, $now, $discordId, $gameMode, $oldId]);
            tcgSeasonGrantEntryRankUpsThrough($discordId, $gameMode, (string)$clock['id'], $resetStep);
            return null;
        }
        throw $e;
    }
    if (!$paid) {
        return null;
    }
    $peakDef = tcgSeasonStepDef($peak);
    $rankLabel = trim($peakDef['letter'] . ' ' . ucfirst($peakDef['tone']));
    $giftId = 'season-end-' . $oldId . '-' . tcgSeasonGiftIdShortMode($gameMode) . '-' . $discordId;
    $items = tcgSeasonRewardToGiftItems($reward);
    // title_key left empty so the personalized title/body (peak rank + season) are shown as-is.
    tcgSeasonOfferRewardGift(
        $discordId,
        $giftId,
        tcgSeasonLabel($oldId) . ' — ' . $rankLabel . ' rewards',
        'Season over! Your peak rank was ' . $rankLabel . '. Claim your end-of-season rewards in Gifts.',
        $items,
        '',
        tcgSeasonIconUrl($peak)
    );
    // Soft-reset into the new season at $resetStep — grant rank-up gifts for the skipped tiers.
    tcgSeasonGrantEntryRankUpsThrough($discordId, $gameMode, (string)$clock['id'], $resetStep);
    return [
        'game_mode' => $gameMode,
        'season_id' => $oldId,
        'season_number' => $number,
        'label' => tcgSeasonLabel($oldId),
        'peak_step' => $peak,
        'coins' => $reward['coins'],
        'gems' => $reward['gems'],
        'pr_packs' => $reward['packs'],
        'ticket_sr' => $reward['ticket_sr'],
        'ticket_ur' => $reward['ticket_ur'],
        'title_id' => $titleId,
        'via_gift' => true,
        'gift_id' => $giftId,
        'soft_reset_step' => $resetStep,
    ];
}

function tcgSeasonFinishPendingPacks(string $discordId, string $gameMode): void {
    $stmt = tcgDb()->prepare('SELECT season_id, pr_packs FROM tcg_season_history
        WHERE discord_id = ? AND game_mode = ? AND pr_packs > 0 AND packs_granted = 0');
    $stmt->execute([$discordId, $gameMode]);
    $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$pending) {
        return;
    }
    if (!function_exists('tcgGrantPrPackCards')) {
        require_once __DIR__ . '/ranked_pr_rewards.php';
    }
    foreach ($pending as $hist) {
        $packs = max(0, (int)$hist['pr_packs']);
        if ($packs <= 0) {
            continue;
        }
        // One PR pack whose size is this number (2, 3, 4, or 5 cards).
        $cards = max(1, min(15, $packs));
        try {
            tcgGrantPrPackCards($discordId, $cards);
            tcgDb()->prepare('UPDATE tcg_season_history SET packs_granted = 1
                WHERE discord_id = ? AND game_mode = ? AND season_id = ?')
                ->execute([$discordId, $gameMode, $hist['season_id']]);
        } catch (Throwable $e) {
            error_log('tcgSeasonFinishPendingPacks: ' . $e->getMessage());
        }
    }
}

function tcgSeasonEnsureTitleFile(string $seasonId, int $step): void {
    $titleId = tcgSeasonTitleId($seasonId, $step);
    $path = __DIR__ . '/' . tcgSeasonTitleImagePath($titleId);
    if (is_file($path)) {
        return;
    }
    $gen = __DIR__ . '/scripts/generate_season_titles.php';
    if (!is_file($gen)) {
        return;
    }
    require_once $gen;
    if (function_exists('tcgSeasonGenerateTitlePng')) {
        tcgSeasonGenerateTitlePng($seasonId, $step, $path);
    }
}

/**
 * Slim season snapshot for match-end UI (radial bar + promo/demo text).
 *
 * @return array{step:int,points:int,progress:int,key:string,letter:string,tone:string,icon:string}
 */
function tcgSeasonChangeSide(int $step, int $points): array {
    $step = tcgSeasonClampStep($step);
    $points = max(0, $points);
    $def = tcgSeasonStepDef($step);
    return [
        'step' => $step,
        'points' => $points,
        'progress' => (int)max(0, min(100, $points)),
        'key' => $def['key'],
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'icon' => tcgSeasonIconUrl($step),
    ];
}

/**
 * @return array<string,mixed>|null change payload for the match-end radial UI
 */
function tcgSeasonBump(
    string $discordId,
    string $gameMode,
    int $delta,
    bool $win,
    bool $allowBelowWinMin = false
): ?array {
    $clock = tcgSeasonClockInfo();
    if (empty($clock['active'])) {
        return null;
    }
    $row = tcgSeasonLoadRow($discordId, $gameMode);
    $now = tcgSeasonNow();
    if (!$row || (string)$row['season_id'] !== (string)$clock['id']) {
        tcgSeasonSettle($discordId, $gameMode);
        $row = tcgSeasonLoadRow($discordId, $gameMode);
    }
    $step = $row ? (int)$row['step'] : 0;
    $points = $row ? (int)$row['points'] : 0;
    $peak = $row ? (int)$row['peak_step'] : 0;
    $wins = $row ? (int)$row['wins'] : 0;
    $losses = $row ? (int)$row['losses'] : 0;
    $before = tcgSeasonChangeSide($step, $points);
    $rulesVersion = tcgSeasonRulesVersion((string)$clock['id']);
    $rules = tcgSeasonRules($rulesVersion);
    $moved = tcgSeasonMovePoints($step, $points, $delta, $win, $rulesVersion, $allowBelowWinMin);
    $oldPeak = $peak;
    if ($win) {
        $wins++;
    } else {
        $losses++;
    }
    $peak = max($peak, $moved['step']);
    if ($peak > TCG_SEASON_GREEN_S_STEP) {
        $peak = TCG_SEASON_GREEN_S_STEP;
    }
    $db = tcgDb();
    $db->prepare('INSERT INTO tcg_season_rank
        (discord_id, game_mode, season_id, step, points, peak_step, wins, losses, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(discord_id, game_mode) DO UPDATE SET
            season_id = excluded.season_id,
            step = excluded.step,
            points = excluded.points,
            peak_step = excluded.peak_step,
            wins = excluded.wins,
            losses = excluded.losses,
            updated_at = excluded.updated_at')
        ->execute([
            $discordId,
            $gameMode,
            $clock['id'],
            $moved['step'],
            $moved['points'],
            $peak,
            $wins,
            $losses,
            $now,
        ]);
    // Rank-up rewards for tiers reached for the first time this season (Pink S is paid in the slot assignment).
    $rankUps = [];
    if ($win && $rulesVersion >= 2) {
        for ($s = $oldPeak + 1; $s <= min($moved['step'], TCG_SEASON_GREEN_S_STEP); $s++) {
            $reward = tcgSeasonGrantRankUp($discordId, $gameMode, (string)$clock['id'], $s, true);
            if ($reward !== null) {
                $rankUps[] = $reward;
            }
        }
    }
    $pinkPaid = tcgSeasonAssignPinkSlots($gameMode, (string)$clock['id']);
    if (isset($pinkPaid[$discordId])) {
        // Shown in this match's result instead of waiting for the next profile load.
        $db->prepare('UPDATE tcg_season_rankup SET notified = 1
            WHERE discord_id = ? AND game_mode = ? AND season_id = ? AND step = ?')
            ->execute([$discordId, $gameMode, (string)$clock['id'], TCG_SEASON_PINK_S_STEP]);
        $rankUps[] = $pinkPaid[$discordId];
    }
    $afterRow = tcgSeasonLoadRow($discordId, $gameMode);
    $afterStep = $afterRow ? (int)$afterRow['step'] : $moved['step'];
    $afterPoints = $afterRow ? (int)$afterRow['points'] : $moved['points'];
    $after = tcgSeasonChangeSide($afterStep, $afterPoints);
    // Rematch dampening may pass delta=0 or a scaled win under win_min — do not re-floor.
    if ($win) {
        if ($delta <= 0) {
            $reportedDelta = 0;
        } elseif ($allowBelowWinMin) {
            $reportedDelta = min($delta, $rules['win_max']);
        } else {
            $reportedDelta = tcgSeasonClampDelta($delta, $rulesVersion);
        }
    } else {
        $reportedDelta = tcgSeasonClampLossDelta($delta);
    }
    return [
        'before' => $before,
        'after' => $after,
        'delta' => $reportedDelta,
        'win' => $win,
        'promoted' => $after['step'] > $before['step'],
        'demoted' => $after['step'] < $before['step'],
        // A loss on a protected rank (no points lost) — lets the result screen say so.
        'protected' => !$win && $before['step'] < $rules['protect_below'],
        'rankup_rewards' => $rankUps,
    ];
}

/** Rolling window for same-opponent season-point dampening (rematch / smurf farming). */
const TCG_SEASON_REMATCH_WINDOW_SEC = 43200; // 12 hours

/**
 * How many finished ranked matches these two players already have in the rematch window.
 * Call before the current match is marked done so it is not counted.
 */
function tcgSeasonPriorPairMatchCount(string $aId, string $bId, string $gameMode, ?int $now = null): int {
    if ($aId === '' || $bId === '' || $aId === $bId) {
        return 0;
    }
    $now = $now ?? tcgSeasonNow();
    $since = $now - TCG_SEASON_REMATCH_WINDOW_SEC;
    $mode = tcgNormalizeGameMode($gameMode);
    try {
        $stmt = tcgDb()->prepare(
            'SELECT COUNT(*) FROM tcg_ranked_matches
             WHERE status = \'done\' AND game_mode = ? AND created_at >= ?
               AND ((p1_id = ? AND p2_id = ?) OR (p1_id = ? AND p2_id = ?))'
        );
        $stmt->execute([$mode, $since, $aId, $bId, $bId, $aId]);
        return max(0, (int)$stmt->fetchColumn());
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * How many consecutive wins $winnerId already has against $loserId in the rematch window
 * (most recent first). Only back-to-back meetings count: a win by the other player, a
 * draw/unknown winner, leaving the window, or either player finishing a ranked match
 * against someone else in between breaks the streak. Call before the current match is
 * marked done.
 */
function tcgSeasonPriorConsecutiveWins(
    string $winnerId,
    string $loserId,
    string $gameMode,
    ?int $now = null
): int {
    if ($winnerId === '' || $loserId === '' || $winnerId === $loserId) {
        return 0;
    }
    $now = $now ?? tcgSeasonNow();
    $since = $now - TCG_SEASON_REMATCH_WINDOW_SEC;
    $mode = tcgNormalizeGameMode($gameMode);
    try {
        $db = tcgDb();
        // The latest ranked match either player finished against a third player (any mode):
        // meetings before it are no longer back-to-back, so they do not count.
        $other = $db->prepare(
            'SELECT MAX(created_at) FROM tcg_ranked_matches
             WHERE status = \'done\' AND created_at >= ?
               AND (p1_id IN (?, ?) OR p2_id IN (?, ?))
               AND NOT ((p1_id = ? AND p2_id = ?) OR (p1_id = ? AND p2_id = ?))'
        );
        $other->execute([$since, $winnerId, $loserId, $winnerId, $loserId, $winnerId, $loserId, $loserId, $winnerId]);
        $cut = $other->fetchColumn();
        if ($cut !== false && $cut !== null) {
            $since = max($since, (int)$cut + 1);
        }
        $stmt = $db->prepare(
            'SELECT p1_id, p2_id, winner_pid FROM tcg_ranked_matches
             WHERE status = \'done\' AND game_mode = ? AND created_at >= ?
               AND ((p1_id = ? AND p2_id = ?) OR (p1_id = ? AND p2_id = ?))
             ORDER BY created_at DESC
             LIMIT 32'
        );
        $stmt->execute([$mode, $since, $winnerId, $loserId, $loserId, $winnerId]);
        $streak = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $seat = (string)($row['winner_pid'] ?? '');
            if ($seat === 'p1') {
                $matchWinner = (string)($row['p1_id'] ?? '');
            } elseif ($seat === 'p2') {
                $matchWinner = (string)($row['p2_id'] ?? '');
            } else {
                break;
            }
            if ($matchWinner !== $winnerId) {
                break;
            }
            $streak++;
        }
        return $streak;
    } catch (Throwable $e) {
        return 0;
    }
}

/** Rule set 3: share of the points paid by the 1st, 2nd, 3rd and 4th+ win in a row over one opponent. */
const TCG_SEASON_REMATCH_SCALES_V3 = [1.0, 1.0, 0.75, 0.5];

/** Rule set 3: after this many wins over one opponent in 24 hours, further wins pay the lowest rematch share. */
const TCG_SEASON_REMATCH_DAILY_FULL_WINS = 6;

/** Rule set 3: a favorite on a streak who is upset loses at most this many times what their next win would have paid. */
const TCG_SEASON_STREAK_UPSET_CAP = 1.5;

/** Wins by $winnerId over $loserId in the last 24 hours, whoever else they played in between. */
function tcgSeasonRecentWinsOver(string $winnerId, string $loserId, string $gameMode, ?int $now = null): int {
    $now = $now ?? tcgSeasonNow();
    try {
        $stmt = tcgDb()->prepare(
            'SELECT COUNT(*) FROM tcg_ranked_matches
             WHERE status = \'done\' AND game_mode = ? AND created_at >= ?
               AND ((p1_id = ? AND p2_id = ? AND winner_pid = \'p1\')
                 OR (p1_id = ? AND p2_id = ? AND winner_pid = \'p2\'))'
        );
        $stmt->execute([tcgNormalizeGameMode($gameMode), $now - 86400, $winnerId, $loserId, $loserId, $winnerId]);
        return max(0, (int)$stmt->fetchColumn());
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Season point multiplier for a continuing win streak vs the same opponent.
 * Elo is never dampened. Streak breaks (the other player wins) reset to full.
 * Rule sets 1-2: 1st win = full, 2nd = half, 3rd = quarter, 4th+ = small floor (never zero).
 * Rule set 3: full, full, 75%, then 50%.
 *
 * @param int $priorConsecutiveWins how many times this winner already beat this loser in a row
 */
function tcgSeasonRematchPointScale(int $priorConsecutiveWins, int $rulesVersion = 2): float {
    if ($rulesVersion >= 3) {
        $last = count(TCG_SEASON_REMATCH_SCALES_V3) - 1;
        return TCG_SEASON_REMATCH_SCALES_V3[max(0, min($last, $priorConsecutiveWins))];
    }
    if ($priorConsecutiveWins <= 0) {
        return 1.0;
    }
    if ($priorConsecutiveWins === 1) {
        return 0.5;
    }
    if ($priorConsecutiveWins === 2) {
        return 0.25;
    }
    // Keep a trickle of season points so results never show a confusing +0.
    return 0.1;
}

function tcgSeasonScaleDelta(int $delta, float $scale): int {
    if ($delta <= 0 || $scale >= 1.0) {
        return max(0, $delta);
    }
    if ($scale <= 0.0) {
        return 0;
    }
    // Rematch floor scales can round to 0 on tiny bases — keep at least 1 pt when dampening.
    $n = (int)round($delta * $scale);
    if ($n < 1 && $scale > 0.0) {
        $n = 1;
    }
    return $n;
}

/**
 * @return array<string,array<string,mixed>>|null discord_id => change
 */
function tcgSeasonApplyResult(string $winnerId, string $loserId, bool $isDraw, string $gameMode): ?array {
    if ($isDraw) {
        return null;
    }
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null || empty(tcgSeasonClockInfo()['active'])) {
        return null;
    }
    tcgSeasonSettle($winnerId, $mode);
    tcgSeasonSettle($loserId, $mode);
    $winnerStep = tcgSeasonStepForDelta($winnerId, $mode);
    $loserStep = tcgSeasonStepForDelta($loserId, $mode);
    $rulesVersion = tcgSeasonRulesVersion();
    $winDelta = tcgSeasonPointDelta($winnerStep, $loserStep, $rulesVersion);
    $lossDelta = tcgSeasonLossDelta(
        tcgSeasonPointDelta($winnerStep, $loserStep, $rulesVersion, true),
        $loserStep,
        $rulesVersion
    );
    // Same-opponent win-streak farming: dampen season points (not Elo).
    // Only consecutive wins by this winner count — a streak break resets to full.
    $prior = tcgSeasonPriorConsecutiveWins($winnerId, $loserId, $mode);
    $scale = tcgSeasonRematchPointScale($prior, $rulesVersion);
    if ($rulesVersion >= 3) {
        if (tcgSeasonRecentWinsOver($winnerId, $loserId, $mode) >= TCG_SEASON_REMATCH_DAILY_FULL_WINS) {
            $scale = min($scale, tcgSeasonRematchPointScale(PHP_INT_MAX, $rulesVersion));
        }
        // The loser was on a streak over this winner: keep the loss in line with what their next win would have paid.
        $brokenStreak = tcgSeasonPriorConsecutiveWins($loserId, $winnerId, $mode);
        if ($brokenStreak > 0 && $lossDelta > 0) {
            $nextWin = tcgSeasonScaleDelta(
                tcgSeasonPointDelta($loserStep, $winnerStep, $rulesVersion),
                tcgSeasonRematchPointScale($brokenStreak, $rulesVersion)
            );
            $lossDelta = min($lossDelta, (int)ceil($nextWin * TCG_SEASON_STREAK_UPSET_CAP));
        }
    }
    $winDelta = tcgSeasonScaleDelta($winDelta, $scale);
    $lossDelta = tcgSeasonScaleDelta($lossDelta, $scale);
    $out = [];
    // Scaled wins may sit under win_min; keep the dampened amount instead of re-flooring.
    $allowBelow = $scale < 1.0;
    $wChange = tcgSeasonBump($winnerId, $mode, $winDelta, true, $allowBelow);
    $lChange = tcgSeasonBump($loserId, $mode, $lossDelta, false);
    if (is_array($wChange)) {
        $wChange['rematch_prior'] = $prior;
        $wChange['rematch_scale'] = $scale;
        $out[$winnerId] = $wChange;
    }
    if (is_array($lChange)) {
        $lChange['rematch_prior'] = $prior;
        $lChange['rematch_scale'] = $scale;
        $out[$loserId] = $lChange;
    }
    return $out === [] ? null : $out;
}

/** @return array{step:int,points:int} */
function tcgSeasonQueueProfile(string $discordId, string $gameMode): array {
    $clock = tcgSeasonClockInfo();
    if (empty($clock['active'])) {
        return ['step' => -1, 'points' => 0];
    }
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null) {
        return ['step' => -1, 'points' => 0];
    }
    tcgSeasonSettle($discordId, $mode);
    $row = tcgSeasonLoadRow($discordId, $mode);
    if (!$row || (string)$row['season_id'] !== (string)$clock['id']) {
        return ['step' => 0, 'points' => 0];
    }
    return [
        'step' => tcgSeasonClampStep((int)$row['step']),
        'points' => max(0, min(TCG_SEASON_POINTS, (int)$row['points'])),
    ];
}

/**
 * Steps the searcher will prefer, best first. Empty when the season is off.
 *
 * @return list<int>
 */
function tcgSeasonQueueAcceptSteps(int $step, int $points): array {
    if ($step < 0) {
        return [];
    }
    $step = tcgSeasonClampStep($step);
    $out = [$step];
    if ($points >= 75 && $step < 7) {
        $out[] = $step + 1;
    }
    if ($points <= 25 && $step > 0) {
        $out[] = $step - 1;
    }
    return $out;
}

/** @return array<string,mixed> */
/**
 * English display name for a seasonal step (e.g. "Pink S").
 *
 * @param array<string,mixed> $season
 */
function tcgSeasonRankDisplayName(array $season): string {
    $tone = trim((string)($season['tone'] ?? ''));
    $letter = trim((string)($season['letter'] ?? ''));
    if ($tone === '' || $letter === '') {
        return '';
    }
    return ucfirst(strtolower($tone)) . ' ' . $letter;
}

/**
 * 1-based overall placement on the current seasonal ladder (same order as rank_stats board=season).
 * Null when the season is inactive or the player has no seasonal games yet.
 */
function tcgSeasonOverallPlacement(string $discordId, string $gameMode): ?int {
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null || $discordId === '') {
        return null;
    }
    $clock = tcgSeasonClockInfo();
    if (empty($clock['active'])) {
        return null;
    }
    $row = tcgSeasonLoadRow($discordId, $mode);
    if (!$row || (string)$row['season_id'] !== (string)$clock['id']) {
        return null;
    }
    if (((int)$row['wins'] + (int)$row['losses']) <= 0) {
        return null;
    }
    $db = tcgDb();
    if (function_exists('tcgBanEnsureSchema')) {
        tcgBanEnsureSchema();
    }
    $banExclude = function_exists('tcgBanLeaderboardExcludeSql')
        ? tcgBanLeaderboardExcludeSql('s.discord_id')
        : '';
    $step = (int)$row['step'];
    $points = (int)$row['points'];
    $wins = (int)$row['wins'];
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tcg_season_rank s
         WHERE s.game_mode = ? AND s.season_id = ? AND (s.wins + s.losses) > 0' . $banExclude . '
         AND (
            s.step > ?
            OR (s.step = ? AND s.points > ?)
            OR (s.step = ? AND s.points = ? AND s.wins > ?)
         )'
    );
    $stmt->execute([$mode, $clock['id'], $step, $step, $points, $step, $points, $wins]);
    return (int)$stmt->fetchColumn() + 1;
}

/**
 * What the Season ranks screen shows: point rates and rewards per rank for the current rule set.
 * loss.* are the point losses at that rank (min = beaten by a much higher rank, same = same rank,
 * max = upset by a much lower rank). protected ranks lose nothing. matrix = the full chart
 * (win[you][opponent] gained, loss[you][opponent] lost).
 *
 * @return array<string,mixed>
 */
function tcgSeasonRatesPayload(?string $seasonId = null): array {
    $version = tcgSeasonRulesVersion($seasonId);
    $rules = tcgSeasonRules($version);
    if ($seasonId === null) {
        $clock = tcgSeasonClockInfo();
        $rewardSeasonId = !empty($clock['active']) ? (string)($clock['id'] ?? '') : '2026-10';
    } else {
        $rewardSeasonId = $seasonId;
    }
    $rows = [];
    foreach (TCG_SEASON_STEPS as $i => $def) {
        $scoreStep = min($i, TCG_SEASON_GREEN_S_STEP);
        $protected = $i < $rules['protect_below'];
        $row = [
            'step' => $i,
            'protected' => $protected,
            'loss_min' => $protected ? 0 : tcgSeasonLossDelta(8, $scoreStep, $version),
            'loss_same' => $protected ? 0 : tcgSeasonLossDelta(16, $scoreStep, $version),
            'loss_max' => $protected ? 0 : tcgSeasonLossDelta(32, $scoreStep, $version),
            'season_reward' => tcgSeasonRewardForStep($i, $rewardSeasonId),
            'rankup_reward' => tcgSeasonRankUpReward($i, $version),
        ];
        $rows[] = $row;
    }
    // Points by rank pairing, rows = your step, columns = the opponent's step (0–6; Pink S scores as Green S).
    $win = [];
    $loss = [];
    for ($a = 0; $a <= TCG_SEASON_GREEN_S_STEP; $a++) {
        for ($b = 0; $b <= TCG_SEASON_GREEN_S_STEP; $b++) {
            $win[$a][$b] = tcgSeasonPointDelta($a, $b, $version);
            $loss[$a][$b] = $a < $rules['protect_below']
                ? 0
                : tcgSeasonLossDelta(tcgSeasonPointDelta($b, $a, $version, true), $a, $version);
        }
    }
    // End-of-season → start-of-next mapping (final step − 3, floored at Green C).
    $softReset = [];
    foreach (TCG_SEASON_STEPS as $i => $_def) {
        $softReset[] = [
            'from' => $i,
            'to' => tcgSeasonSoftResetStep($i),
        ];
    }
    return [
        'rules_version' => $version,
        'matrix' => ['win' => $win, 'loss' => $loss],
        'soft_reset' => $softReset,
        'win_min' => $rules['win_min'],
        'win_same' => (int)round($rules['win_k'] / 2),
        'win_max' => $rules['win_max'],
        'protect_below' => $rules['protect_below'],
        'floor_step' => $rules['floor'],
        'rematch' => $version >= 3 ? [
            'percents' => array_map(static fn(float $s): int => (int)round($s * 100), TCG_SEASON_REMATCH_SCALES_V3),
            'daily_full_wins' => TCG_SEASON_REMATCH_DAILY_FULL_WINS,
        ] : null,
        'pink_s_slots' => TCG_SEASON_PINK_S_SLOTS,
        'steps' => $rows,
    ];
}

function tcgSeasonPublic(string $discordId, string $gameMode): array {
    $clock = tcgSeasonClockInfo();
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null) {
        return ['active' => false];
    }
    if (empty($clock['active'])) {
        $preview = tcgSeasonPreviewPublic();
        $preview['game_mode'] = $mode;
        $preview['rates'] = tcgSeasonRatesPayload('2026-10');
        return $preview;
    }
    $row = tcgSeasonLoadRow($discordId, $mode);
    if ($row && (string)$row['season_id'] !== (string)$clock['id']) {
        $row = null;
    }
    $public = tcgSeasonFormatPublic($row, $clock);
    $public['game_mode'] = $mode;
    $public['started'] = true;
    $public['steps'] = tcgSeasonLadderSteps();
    $public['rates'] = tcgSeasonRatesPayload((string)$clock['id']);
    $public['rank_name'] = tcgSeasonRankDisplayName($public);
    $public['overall_rank'] = tcgSeasonOverallPlacement($discordId, $mode);
    return $public;
}

/**
 * @return array{season:array<string,mixed>,seasons:array<string,array<string,mixed>>,season_rewards:list<array<string,mixed>>}
 */
function tcgSeasonBundleForUser(string $discordId): array {
    $mode = TCG_GAME_MODE_STANDARD;
    $grant = tcgSeasonSettle($discordId, $mode);
    $season = tcgSeasonPublic($discordId, $mode);
    return [
        'season' => $season,
        'seasons' => [$mode => $season],
        'season_rewards' => $grant ? [$grant] : [],
        'season_rankups' => tcgSeasonTakePendingRankUps($discordId),
    ];
}

/**
 * @return list<array<string,mixed>>
 */
function tcgSeasonHistoryForUser(string $discordId): array {
    $stmt = tcgDb()->prepare('SELECT * FROM tcg_season_history
        WHERE discord_id = ? AND game_mode = ? ORDER BY season_id DESC');
    $stmt->execute([$discordId, TCG_GAME_MODE_STANDARD]);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $final = tcgSeasonClampStep((int)$row['step']);
        $peak = tcgSeasonClampStep((int)$row['peak_step']);
        $finalDef = tcgSeasonStepDef($final);
        $peakDef = tcgSeasonStepDef($peak);
        $number = (int)$row['season_number'];
        $out[] = [
            'season_id' => (string)$row['season_id'],
            'season_number' => $number,
            'label' => tcgSeasonLabel((string)$row['season_id']),
            'game_mode' => (string)$row['game_mode'],
            'step' => $final,
            'points' => (int)$row['points'],
            'letter' => $finalDef['letter'],
            'tone' => $finalDef['tone'],
            'icon' => tcgSeasonIconUrl($final),
            'peak_step' => $peak,
            'peak_letter' => $peakDef['letter'],
            'peak_tone' => $peakDef['tone'],
            'peak_icon' => tcgSeasonIconUrl($peak),
            'wins' => (int)$row['wins'],
            'losses' => (int)$row['losses'],
            'title_id' => $row['title_id'] ?? null,
        ];
    }
    return $out;
}

/**
 * @return array<string,array<string,mixed>>
 */
function tcgSeasonMapForMode(string $gameMode, string $seasonId): array {
    $stmt = tcgDb()->prepare('SELECT * FROM tcg_season_rank WHERE game_mode = ? AND season_id = ?');
    $stmt->execute([$gameMode, $seasonId]);
    $clock = tcgSeasonClockInfo();
    $map = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $map[(string)$row['discord_id']] = tcgSeasonFormatPublic($row, $clock);
    }
    return $map;
}

/** True when $seasonId is a YYYY-MM before the live season (or any closed id while seasons are active). */
function tcgSeasonIdIsArchived(string $seasonId, ?array $clock = null): bool {
    if (!preg_match('/^\d{4}-\d{2}$/', $seasonId)) {
        return false;
    }
    $clock = $clock ?? tcgSeasonClockInfo();
    if (empty($clock['active'])) {
        return false;
    }
    return strcmp($seasonId, (string)$clock['id']) < 0;
}

/**
 * Clock-shaped payload for a finished season (badges / meta; not a live countdown).
 *
 * @return array{active:bool,archived:bool,id:string,number:int,label:string,starts_at:int,ends_at:int,now:int}
 */
function tcgSeasonArchivedClock(string $seasonId): array {
    $year = (int)substr($seasonId, 0, 4);
    $month = (int)substr($seasonId, 5, 2);
    $starts = gmmktime(0, 0, 0, $month, 1, $year);
    $ends = gmmktime(0, 0, 0, $month + 1, 1, $year);
    return [
        'active' => false,
        'archived' => true,
        'id' => $seasonId,
        'number' => tcgSeasonNumberFromId($seasonId),
        'label' => tcgSeasonLabel($seasonId),
        'starts_at' => $starts,
        'ends_at' => $ends,
        'now' => tcgSeasonNow(),
    ];
}

/**
 * Seasons with a preserved final board (history and/or unsettled live rows), newest first.
 * Excludes the live season id.
 *
 * @return list<array{season_id:string,season_number:int,label:string}>
 */
function tcgSeasonPastSeasonsList(string $gameMode = TCG_GAME_MODE_STANDARD): array {
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null) {
        return [];
    }
    $clock = tcgSeasonClockInfo();
    $current = !empty($clock['active']) ? (string)$clock['id'] : '';
    $ids = [];
    $db = tcgDb();
    foreach ($db->query(
        'SELECT DISTINCT season_id, season_number FROM tcg_season_history WHERE game_mode = '
        . $db->quote($mode)
    )->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (string)($row['season_id'] ?? '');
        if ($id === '' || ($current !== '' && $id === $current)) {
            continue;
        }
        $ids[$id] = (int)($row['season_number'] ?? tcgSeasonNumberFromId($id));
    }
    // Players who have not settled yet still hold the old season_id on the live row.
    $stmt = $db->prepare('SELECT DISTINCT season_id FROM tcg_season_rank WHERE game_mode = ?');
    $stmt->execute([$mode]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $id = (string)($row['season_id'] ?? '');
        if ($id === '' || ($current !== '' && $id === $current) || !preg_match('/^\d{4}-\d{2}$/', $id)) {
            continue;
        }
        if (!isset($ids[$id])) {
            $ids[$id] = tcgSeasonNumberFromId($id);
        }
    }
    krsort($ids, SORT_STRING);
    $out = [];
    foreach ($ids as $id => $number) {
        $out[] = [
            'season_id' => $id,
            'season_number' => $number,
            'label' => tcgSeasonLabel($id),
        ];
    }
    return $out;
}

/**
 * Final (or still-unsettled) standings for a past season_id.
 * History rows win; live rows with that season_id fill gaps until each player settles.
 *
 * @return list<array<string,mixed>>
 */
function tcgSeasonArchivedBoardRows(string $gameMode, string $seasonId): array {
    $mode = tcgSeasonRankedMode($gameMode);
    if ($mode === null || !preg_match('/^\d{4}-\d{2}$/', $seasonId)) {
        return [];
    }
    $db = tcgDb();
    $byId = [];
    $hist = $db->prepare('SELECT discord_id, wins, losses, step, points, peak_step, season_id
        FROM tcg_season_history
        WHERE game_mode = ? AND season_id = ? AND (wins + losses) > 0');
    $hist->execute([$mode, $seasonId]);
    while ($row = $hist->fetch(PDO::FETCH_ASSOC)) {
        $byId[(string)$row['discord_id']] = $row;
    }
    $live = $db->prepare('SELECT discord_id, wins, losses, step, points, peak_step, season_id
        FROM tcg_season_rank
        WHERE game_mode = ? AND season_id = ? AND (wins + losses) > 0');
    $live->execute([$mode, $seasonId]);
    while ($row = $live->fetch(PDO::FETCH_ASSOC)) {
        $id = (string)$row['discord_id'];
        if (!isset($byId[$id])) {
            $byId[$id] = $row;
        }
    }
    $rows = array_values($byId);
    usort($rows, static function (array $a, array $b): int {
        $cmp = tcgSeasonClampStep((int)$b['step']) <=> tcgSeasonClampStep((int)$a['step']);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = (int)$b['points'] <=> (int)$a['points'];
        if ($cmp !== 0) {
            return $cmp;
        }
        return (int)$b['wins'] <=> (int)$a['wins'];
    });
    return $rows;
}

/**
 * Badge payload for an archived board row (active=true so the client still paints the icon).
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function tcgSeasonFormatArchivedPublic(array $row, string $seasonId): array {
    $arch = tcgSeasonArchivedClock($seasonId);
    $step = tcgSeasonClampStep((int)($row['step'] ?? 0));
    $points = max(0, (int)($row['points'] ?? 0));
    $peak = tcgSeasonClampStep(max($step, (int)($row['peak_step'] ?? $step)));
    $def = tcgSeasonStepDef($step);
    $peakDef = tcgSeasonStepDef($peak);
    return [
        'active' => true,
        'archived' => true,
        'has_row' => true,
        'season_id' => $seasonId,
        'season_number' => $arch['number'],
        'label' => $arch['label'],
        'starts_at' => $arch['starts_at'],
        'ends_at' => $arch['ends_at'],
        'now' => $arch['now'],
        'step' => $step,
        'points' => $points,
        'progress' => (int)max(0, min(100, $points)),
        'peak_step' => $peak,
        'wins' => (int)($row['wins'] ?? 0),
        'losses' => (int)($row['losses'] ?? 0),
        'letter' => $def['letter'],
        'tone' => $def['tone'],
        'key' => $def['key'],
        'icon' => tcgSeasonIconUrl($step),
        'peak_letter' => $peakDef['letter'],
        'peak_tone' => $peakDef['tone'],
        'peak_icon' => tcgSeasonIconUrl($peak),
    ];
}
