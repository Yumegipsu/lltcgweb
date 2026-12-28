<?php
/**
 * One-time milestones for the tutorials and for Live Tour (part of missions.php).
 *
 * Tutorials: the browser reports the lessons it has finished (tutorial_sync); each is remembered
 * once per account in tcg_mission_events ("tutorial:<lesson>"). A milestone per section of
 * tutorial_lessons.json, and one for all of them.
 *
 * Live Tour: nothing extra is stored. The counts come from what the account already has: Tours
 * paid out or that earned bond, the completed Tours kept (the newest 50, so no milestone may ask
 * for more), the charms unlocked and the upgrade levels bought.
 *
 * Every definition carries "track" (what is counted) and "threshold".
 */

require_once __DIR__ . '/src/Game/Tour/TourMeta.php';
require_once __DIR__ . '/src/Game/Tour/TourCharms.php';

/** @return array<string, list<string>> tutorial section => its lessons */
function tcgTutorialSections(): array {
    static $sections = null;
    if ($sections === null) {
        $sections = [];
        $raw = json_decode((string)@file_get_contents(__DIR__ . '/tutorial_lessons.json'), true);
        foreach (is_array($raw['sections'] ?? null) ? $raw['sections'] : [] as $s) {
            $ids = array_values(array_unique(array_filter(array_map('strval', $s['lessons'] ?? []), 'strlen')));
            if ($ids && (string)($s['id'] ?? '') !== '') {
                $sections[(string)$s['id']] = $ids;
            }
        }
    }
    return $sections;
}

/** @return list<array<string,mixed>> */
function tcgTourTutorialMissionDefinitions(): array {
    static $defs = null;
    if ($defs !== null) {
        return $defs;
    }
    $gems = static fn(int $n): array => ['type' => 'gems', 'amount' => $n];
    $tickets = static fn(int $n): array => ['type' => 'tickets', 'amount' => $n];
    $sr = ['type' => 'ticket_sr', 'amount' => 1];
    $ur = ['type' => 'ticket_ur', 'amount' => 1];
    $defs = [];
    $add = static function (string $id, string $track, int $threshold, int $sort, string $key, array $rewards) use (&$defs): void {
        $defs[] = [
            'id' => $id, 'type' => 'milestone', 'reward' => $rewards[0]['amount'], 'reward_type' => 'multi', 'rewards' => $rewards,
            'sort' => $sort, 'i18n_key' => 'missions.milestone.' . $key, 'i18n_vars' => ['n' => $threshold],
            'track' => $track, 'threshold' => $threshold,
        ];
    };

    $sections = tcgTutorialSections();
    $sectionRewards = ['start' => 300, 'effects' => 300, 'plays' => 500, 'collection' => 200];
    $sort = 60;
    foreach ($sectionRewards as $section => $amount) {
        if (isset($sections[$section])) {
            $add('ms_tutorial_' . $section, 'tutorial:' . $section, count($sections[$section]), $sort++, 'tutorial' . ucfirst($section), [$gems($amount)]);
        }
    }
    if ($sections) {
        $add('ms_tutorial_all', 'tutorial', count(array_unique(array_merge(...array_values($sections)))), $sort, 'tutorialAll', [$gems(1000), $tickets(10)]);
    }

    $add('ms_tour_play', 'tour_played', 1, 70, 'tourPlay', [$gems(200)]);
    foreach ([[1, [$gems(500), $tickets(5)]], [3, [$gems(500), $tickets(5)]], [10, [$gems(1000), $tickets(10)]], [25, [$gems(2000), $sr]], [50, [$gems(3000), $ur]]] as $i => [$n, $rewards]) {
        $add('ms_tour_clear_' . $n, 'tour_cleared', $n, 71 + $i, $n === 1 ? 'tourClear1' : 'tourClear', $rewards);
    }
    // One per starter deck, and one for all of them (kept once reached, see tcgTourDecksCleared).
    $decks = array_keys(TCG_TOUR_DECK_MISSIONS);
    foreach ($decks as $i => $deck) {
        $add('ms_tour_deck_' . $deck, 'tour_deck:' . $deck, 1, 100 + $i, 'tourDeck', [$gems(300), $tickets(3)]);
        $defs[count($defs) - 1]['i18n_vars']['deck'] = $deck;
    }
    $add('ms_tour_deck_all', 'tour_decks', count($decks), 100 + count($decks), 'tourDeckAll', [$gems(3000), $ur]);
    foreach ([[1, [$gems(200)]], [10, [$gems(500), $tickets(5)]], [30, [$gems(1000), $tickets(10)]]] as $i => [$n, $rewards]) {
        $add('ms_tour_charm_' . $n, 'tour_charms', $n, 80 + $i, $n === 1 ? 'tourCharm1' : 'tourCharm', $rewards);
    }
    $add('ms_tour_charm_all', 'tour_charms', count(TOUR_CHARMS), 83, 'tourCharmAll', [$gems(3000), $ur]);
    foreach ([[1, [$gems(100)]], [10, [$gems(500)]], [25, [$gems(1000), $tickets(10)]]] as $i => [$n, $rewards]) {
        $add('ms_tour_upgrade_' . $n, 'tour_upgrades', $n, 90 + $i, $n === 1 ? 'tourUpgrade1' : 'tourUpgrade', $rewards);
    }
    $add('ms_tour_upgrade_all', 'tour_upgrades', array_sum(array_map('count', TOUR_META_UPGRADES)), 93, 'tourUpgradeAll', [$gems(3000), $ur]);
    return $defs;
}

/** First column of the first row, or null (also when the account host has no such table yet). */
function tcgTourMissionValue(string $sql, string $discordId) {
    try {
        $stmt = tcgDb()->prepare($sql);
        $stmt->execute([$discordId]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : $val;
    } catch (Throwable $e) {
        return null;
    }
}

/** The starter decks a Live Tour can begin with, in the order of the deck screen. */
const TCG_TOUR_DECK_MISSIONS = ['muse' => 1, 'sunshine' => 1, 'nijigasaki' => 1, 'liella' => 1, 'hasunosora' => 1, 'nijigasaki_cheer' => 1, 'superstar_cheer' => 1];

/**
 * The starter decks an account has cleared a Tour with. Only the newest completed Tours are kept, so
 * a deck whose milestone was reached before still counts after its Tour has left the archive.
 *
 * @return list<string>
 */
function tcgTourDecksCleared(string $discordId): array {
    $have = [];
    foreach (array_keys(TCG_TOUR_DECK_MISSIONS) as $deck) {
        // The archive is written by json_encode: one "starter" per entry, without spaces.
        if (tcgTourMissionValue("SELECT 1 FROM tcg_tour_archive WHERE discord_id = ? AND instr(data, '\"starter\":\"" . $deck . "\"') > 0 LIMIT 1", $discordId) !== null
            || tcgTourMissionValue("SELECT 1 FROM tcg_mission_progress WHERE discord_id = ? AND mission_id = 'ms_tour_deck_" . $deck . "' AND completed_at > 0 LIMIT 1", $discordId) !== null) {
            $have[] = $deck;
        }
    }
    return $have;
}

/** Every count the milestones track, for one account: track => n. */
function tcgTourTutorialCounts(string $discordId): array {
    $done = [];
    $stmt = tcgDb()->prepare("SELECT event_key FROM tcg_mission_events WHERE discord_id = ? AND event_key LIKE 'tutorial:%'");
    $stmt->execute([$discordId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
        $done[substr((string)$key, 9)] = true;
    }
    $counts = [];
    $all = [];
    foreach (tcgTutorialSections() as $section => $lessons) {
        $have = array_intersect($lessons, array_map('strval', array_keys($done)));
        $counts['tutorial:' . $section] = count($have);
        $all += array_flip($have);
    }
    $counts['tutorial'] = count($all);

    $charms = tourCharmDataClean(json_decode((string)tcgTourMissionValue('SELECT data FROM tcg_tour_charms WHERE discord_id = ?', $discordId), true));
    $counts['tour_charms'] = count(array_filter(array_keys(TOUR_CHARMS), static fn($id): bool => tourCharmUnlocked($charms, (string)$id)));
    $counts['tour_upgrades'] = array_sum(tourMetaLevels(json_decode((string)tcgTourMissionValue('SELECT upgrades FROM tcg_tour_meta WHERE discord_id = ?', $discordId), true)));
    $counts['tour_cleared'] = intval(tcgTourMissionValue('SELECT COUNT(*) FROM tcg_tour_archive WHERE discord_id = ?', $discordId));
    $decks = tcgTourDecksCleared($discordId);
    foreach (array_keys(TCG_TOUR_DECK_MISSIONS) as $deck) {
        $counts['tour_deck:' . $deck] = in_array($deck, $decks, true) ? 1 : 0;
    }
    $counts['tour_decks'] = count($decks);
    $played = $counts['tour_cleared'] > 0 || $charms['runs']
        || tcgTourMissionValue("SELECT 1 FROM tcg_coin_grants WHERE discord_id = ? AND room_id LIKE 'TOUR%' LIMIT 1", $discordId) !== null;
    $counts['tour_played'] = $played ? 1 : 0;
    return $counts;
}

/** Complete every tutorial and Live Tour milestone the account has reached. @return list<array<string,mixed>> the new ones */
function tcgMissionCheckTourTutorial(string $discordId): array {
    $counts = tcgTourTutorialCounts($discordId);
    $out = [];
    foreach (tcgTourTutorialMissionDefinitions() as $def) {
        if (($counts[$def['track']] ?? 0) >= $def['threshold']) {
            $out = array_merge($out, tcgMissionMarkCompleted($discordId, $def['id']));
        }
    }
    return $out;
}

/**
 * tutorial_sync — remember finished lessons and complete what they (and Live Tour) have reached.
 * Request:  {"lessons": ["basics", "ui_tour"]}   (may be empty; unknown ids are ignored)
 * Response: {"success": true, "claimable_count": 2, "mission_completions": [...]}
 */
function tcgApiTutorialSync(array $body): array {
    $uid = tcgRequireAuthUser($body);
    tcgEnsureUser($uid, tcgAuthUserProfile($uid));
    $sections = tcgTutorialSections();
    $known = $sections ? array_merge(...array_values($sections)) : [];
    $sent = array_filter(is_array($body['lessons'] ?? null) ? $body['lessons'] : [], 'is_string');
    foreach (array_intersect($known, $sent) as $id) {
        tcgMissionEventOnce($uid, 'tutorial:' . $id);
    }
    return tcgMissionAttachCompletions(['success' => true], tcgMissionCheckTourTutorial($uid))
        + ['claimable_count' => tcgMissionClaimableCount($uid)];
}
