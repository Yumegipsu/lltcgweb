#!/usr/bin/env php
<?php
/**
 * Build the frozen Live Tour pool file, tour_pool_v<gen>.json (shape: src/Game/Tour/TourPool.php).
 *
 * usage: php scripts/build_tour_pool.php [--gen=1] [--out=<path>] [--force] [--explain]
 *
 *   --out      write somewhere else (default: tour_pool_v<gen>.json in the repo root)
 *   --force    overwrite an existing file
 *   --explain  print each group's fallback Encore board with its heart arithmetic, for a hand check
 *
 * The file is checked in and is what a Tour code is generated from. Once codes of a generation have
 * been shared, never overwrite that generation's file: later card data would change what those codes
 * produce. Ship a new generation (--gen=2, codes starting with "2") instead. The script refuses to
 * overwrite without --force for that reason.
 *
 * Pools per group (a group is a school group from the starter decks):
 *   members / lives   draft and opponent-upgrade cards: Member or Live cards of the group, one printing
 *                     per card (the first in cards.json order), without cards that carry a deck-point
 *                     cost, cards of a starter deck (any printing of a card that has an SD / SD2
 *                     printing, or that a starter lists), Energy, cards without a group, A-RISE.
 *                     q = deckgenMemberBuildScore, or deckgenLiveBuildScore against the Member colours
 *                     of the group's first starter. Sorted q descending, then card_no ascending.
 *   vanilla_members   Encore cards: Members without abilities whose Blade Hearts are plain colours
 *                     (cost 1 or more). Starter printings are allowed here; deck-point cards are not.
 *   vanilla_lives     Lives without abilities that need 4..9 hearts in total.
 *   encore_fallback   one generated Encore board per group, used when a code's own attempts all fail.
 *
 * No random call is used: the same cards.json gives the same file.
 */

$root = dirname(__DIR__);
$opts = ['gen' => 1, 'out' => '', 'force' => false, 'explain' => false];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--gen=(\d+)$/', $arg, $m)) {
        $opts['gen'] = intval($m[1]);
    } elseif (preg_match('/^--out=(.+)$/', $arg, $m)) {
        $opts['out'] = $m[1];
    } elseif ($arg === '--force') {
        $opts['force'] = true;
    } elseif ($arg === '--explain') {
        $opts['explain'] = true;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
$gen = $opts['gen'];
$outPath = $opts['out'] !== '' ? $opts['out'] : $root . '/tour_pool_v' . $gen . '.json';
if (is_file($outPath) && !$opts['force']) {
    fwrite(STDERR, "Refusing to overwrite " . basename($outPath) . " (frozen once codes are shared). Use --force or --out.\n");
    exit(1);
}

// The Encore generator runs on the rules engine. Load it the way the tests do, with every runtime
// directory pointed at a throwaway temp dir so nothing under data/ or games/ is touched.
$tmp = sys_get_temp_dir() . '/lltcgweb_tourpool_' . getmypid();
foreach (['', '/data', '/games', '/experiment_decks', '/cardimg', '/data/rate_limits'] as $sub) {
    @mkdir($tmp . $sub, 0755, true);
}
putenv('TCG_DATA_DIR=' . $tmp . '/data');
putenv('TCG_GAMES_DIR=' . $tmp . '/games');
putenv('TCG_EXPERIMENT_DECKS_DIR=' . $tmp . '/experiment_decks');
putenv('TCG_CARDIMG_DIR=' . $tmp . '/cardimg');
putenv('TCG_RATE_LIMIT_DIR=' . $tmp . '/data/rate_limits/');
putenv('TCG_CARDS_FILE=' . $root . '/cards.json');
putenv('TCG_SYNC_ENABLED=0');
register_shutdown_function(static function () use ($tmp): void {
    $rm = static function (string $dir) use (&$rm): void {
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $rm($path) : @unlink($path);
        }
        @rmdir($dir);
    };
    $rm($tmp);
});
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
define('TCG_API_LIB_ONLY', true);
require_once $root . '/api.php';
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);
require_once $root . '/deck_validate.php';
require_once $root . '/src/Game/Tour/TourSeed.php';
require_once $root . '/src/Game/Tour/TourPool.php';
require_once $root . '/src/Game/Tour/TourEncore.php';

const TOUR_POOL_WILD = ['', 'any', 'gray', 'all', 'wild', 'all2'];
const TOUR_POOL_COLORS = ['pink', 'red', 'yellow', 'green', 'blue', 'purple'];
const TOUR_POOL_FALLBACK_TRIES = 500;

function tourPoolFail(string $msg): void {
    fwrite(STDERR, "build_tour_pool: $msg\n");
    exit(1);
}

$data = json_decode((string)file_get_contents($root . '/cards.json'), true);
if (!is_array($data) || empty($data['cards']) || empty($data['starter_decks'])) {
    tourPoolFail('cards.json is missing or unreadable');
}
$cardMap = tcgBuildCardMap($data);
$isMember = static fn(array $c): bool => ($c['card_type'] ?? '') === 'メンバー';
$isLive = static fn(array $c): bool => ($c['card_type'] ?? '') === 'ライブ';
$hasPoint = static fn(array $c): bool => !empty($c['loveca_point']) || tcgGetLovecaPointForCardNo((string)$c['card_no']) > 0;

/** Non-wild colours a Live requires, in the fixed colour order. */
$liveColors = static function (array $card): array {
    $seen = [];
    foreach ($card['required_hearts'] ?? [] as $h) {
        $color = strtolower(trim((string)($h['color'] ?? '')));
        if (!in_array($color, TOUR_POOL_WILD, true)) {
            $seen[$color] = true;
        }
    }
    $known = array_values(array_filter(TOUR_POOL_COLORS, static fn($c) => isset($seen[$c])));
    $other = array_values(array_diff(array_keys($seen), TOUR_POOL_COLORS));
    sort($other);
    return array_merge($known, $other);
};

// ── Starters ────────────────────────────────────────────────────────────────────────────────
$starters = [];
$groups = [];
$starterIds = [];
foreach (TOUR_SEED_STARTERS as $key) {
    $deck = $data['starter_decks'][$key] ?? null;
    if (!is_array($deck)) {
        tourPoolFail("starter deck '$key' is missing from cards.json");
    }
    $main = array_values(array_map('strval', $deck['main_deck'] ?? []));
    $energy = array_values(array_map('strval', $deck['energy_deck'] ?? []));
    $check = tcgValidateDeckLists($main, $energy, $cardMap, null);
    if (!$check['valid']) {
        tourPoolFail("starter deck '$key' is not a legal deck: " . implode('; ', $check['errors']));
    }
    $group = '';
    foreach ($main as $no) {
        $g = (string)($cardMap[$no]['group'] ?? '');
        if ($group === '') {
            $group = $g;
        } elseif ($g !== $group) {
            tourPoolFail("starter deck '$key' mixes groups ($group / $g)");
        }
        $starterIds[tcgDeckCopyIdentity($no)] = true;
    }
    if ($group === '') {
        tourPoolFail("starter deck '$key' has no group");
    }
    $colorCounts = deckgenColorCountsFromMain($main, $cardMap);
    $memberQ = [];
    $liveQ = [];
    $printed = [];
    foreach ($main as $i => $no) {
        $card = $cardMap[$no];
        if ($isMember($card)) {
            $memberQ[$i] = deckgenMemberBuildScore($card);
            foreach ($card['hearts'] ?? [] as $h) {
                $color = strtolower(trim((string)($h['color'] ?? '')));
                if (!in_array($color, TOUR_POOL_WILD, true)) {
                    $printed[$color] = true;
                }
            }
        } else {
            $liveQ[$i] = deckgenLiveBuildScore($card, $colorCounts);
        }
    }
    // Weakest first: q ascending, then list position.
    $weakest = static function (array $q): array {
        $idx = array_keys($q);
        usort($idx, static fn($a, $b) => ($q[$a] <=> $q[$b]) ?: ($a <=> $b));
        return $idx;
    };
    // Aces: the three best different Members, best first.
    $best = array_keys($memberQ);
    usort($best, static fn($a, $b) => ($memberQ[$b] <=> $memberQ[$a]) ?: ($a <=> $b));
    $aces = [];
    $aceIds = [];
    foreach ($best as $i) {
        $id = tcgDeckCopyIdentity($main[$i]);
        if (isset($aceIds[$id])) {
            continue;
        }
        $aceIds[$id] = true;
        $aces[] = $main[$i];
        if (count($aces) >= 3) {
            break;
        }
    }
    $starters[$key] = [
        'group' => $group,
        'label' => (string)($deck['name_en'] ?? $deck['name'] ?? $key),
        'main' => $main,
        'energy' => $energy,
        'weak_members' => $weakest($memberQ),
        'weak_lives' => $weakest($liveQ),
        'member_colors' => array_values(array_filter(TOUR_POOL_COLORS, static fn($c) => isset($printed[$c]))),
        'aces' => $aces,
    ];
    $groups[$group]['starters'][] = $key;
}

// ── Cards per identity: which ones are out of the draft pool ────────────────────────────────
$idHasPoint = [];
$idIsStarter = $starterIds;
foreach ($data['cards'] as $card) {
    if (!$isMember($card) && !$isLive($card)) {
        continue;
    }
    $id = tcgDeckCopyIdentity((string)$card['card_no']);
    if ($hasPoint($card)) {
        $idHasPoint[$id] = true;
    }
    if (in_array((string)($card['rarity'] ?? ''), ['SD', 'SD2'], true)) {
        $idIsStarter[$id] = true;
    }
}

// ── Group pools ─────────────────────────────────────────────────────────────────────────────
foreach (array_keys($groups) as $group) {
    $firstStarter = $starters[$groups[$group]['starters'][0]];
    $colorCounts = deckgenColorCountsFromMain($firstStarter['main'], $cardMap);
    $members = [];
    $lives = [];
    $vanillaMembers = [];
    $vanillaLives = [];
    $seenDraft = [];
    $seenVanilla = [];
    foreach ($data['cards'] as $card) {
        $no = (string)($card['card_no'] ?? '');
        if ($no === '' || (!$isMember($card) && !$isLive($card))) {
            continue;
        }
        $cardGroup = (string)($card['group'] ?? '');
        if ($cardGroup === '' || $cardGroup === 'A-RISE' || !deckgenCardMatchesGroupFilter($card, $group)) {
            continue;
        }
        $id = tcgDeckCopyIdentity($no);
        if (isset($idHasPoint[$id])) {
            continue;
        }

        if (!isset($idIsStarter[$id]) && !isset($seenDraft[$id])) {
            $seenDraft[$id] = true;
            if ($isMember($card)) {
                $members[] = ['no' => $no, 'q' => deckgenMemberBuildScore($card)];
            } else {
                $lives[] = ['no' => $no, 'q' => deckgenLiveBuildScore($card, $colorCounts), 'colors' => $liveColors($card)];
            }
        }

        // Encore cards belong to this group itself (no crossover printings) and have no abilities.
        if ($cardGroup !== $group || isset($seenVanilla[$id])) {
            continue;
        }
        $seenVanilla[$id] = true;
        if (!empty($card['abilities'])) {
            continue;
        }
        if ($isMember($card)) {
            $plain = intval($card['cost'] ?? 0) >= 1;
            foreach ($card['blade_hearts'] ?? [] as $bh) {
                if (!is_string($bh) || !in_array($bh, TOUR_POOL_COLORS, true)) {
                    $plain = false;
                }
            }
            if ($plain) {
                $vanillaMembers[] = $no;
            }
        } else {
            $need = 0;
            foreach ($card['required_hearts'] ?? [] as $h) {
                $need += intval($h['count'] ?? 1);
            }
            if ($need >= 4 && $need <= 9) {
                $vanillaLives[] = $no;
            }
        }
    }
    $byQuality = static fn(array $a, array $b): int => ($b['q'] <=> $a['q']) ?: strcmp($a['no'], $b['no']);
    usort($members, $byQuality);
    usort($lives, $byQuality);
    $groups[$group]['members'] = $members;
    $groups[$group]['lives'] = $lives;
    $groups[$group]['vanilla_members'] = $vanillaMembers;
    $groups[$group]['vanilla_lives'] = $vanillaLives;
}

// ── Fallback Encore boards ──────────────────────────────────────────────────────────────────
$groupIndex = 0;
foreach (array_keys($groups) as $group) {
    $board = null;
    for ($k = 0; $k < TOUR_POOL_FALLBACK_TRIES && $board === null; $k++) {
        $board = tourEncoreGenerate('FALLBACK#' . $gen . '#' . $groupIndex . '#' . $k, $groups[$group], $cardMap);
    }
    if ($board === null) {
        tourPoolFail("no Encore board could be generated for $group");
    }
    $state = tourEncoreScratchState($board, $cardMap);
    $solution = ['play' => ['card' => $board['solution']['card'], 'slot' => $board['solution']['slot']], 'extras' => []];
    if (!tourEncoreLineClears($state, $solution) || tourEncoreLineClears($state, ['play' => null, 'extras' => []])) {
        tourPoolFail("generated Encore board for $group does not hold");
    }
    $groups[$group]['encore_fallback'] = $board;
    $groupIndex++;

    if ($opts['explain']) {
        $name = static fn(string $no): string => $no . ' ' . (string)($cardMap[$no]['name_en'] ?? $cardMap[$no]['name'] ?? '');
        $hearts = static function (array $list): string {
            return implode(' ', array_map(static fn($h) => $h['color'] . 'x' . intval($h['count'] ?? 1), $list));
        };
        $member = static fn(string $no): string => sprintf(
            '%s | cost %d | blade %d | hearts %s | blade hearts %s',
            $name($no),
            intval($cardMap[$no]['cost'] ?? 0),
            intval($cardMap[$no]['blade'] ?? 0),
            $hearts($cardMap[$no]['hearts'] ?? []),
            implode(',', $cardMap[$no]['blade_hearts'] ?? []) ?: '-'
        );
        echo "== $group fallback ==\n";
        echo '  Live   ' . $name($board['live']) . ' | needs ' . $hearts($cardMap[$board['live']]['required_hearts'] ?? []) . "\n";
        echo '  Left   ' . $member($board['stage']['left']) . "\n";
        echo '  Right  ' . $member($board['stage']['right']) . "\n";
        echo '  Energy ' . $board['energy'] . "\n";
        foreach ($board['hand'] as $no) {
            if ($no !== $board['live']) {
                echo '  Hand   ' . $member($no) . ($no === $board['solution']['card'] ? '   <- solution (centre)' : '') . "\n";
            }
        }
        foreach ($board['yell_stack'] as $i => $no) {
            echo sprintf("  Deck %2d %s | blade hearts %s\n", $i + 1, $name($no), implode(',', $cardMap[$no]['blade_hearts'] ?? []) ?: '-');
        }
        foreach (tourEncoreEnumerateLines($state) as $line) {
            $o = tourEncoreLineOutcome($state, $line);
            echo sprintf(
                "  %-5s play %-34s extras %d | cost %d | draws %d | yell %d | hearts [%s]\n",
                $o['clears'] ? 'CLEAR' : 'miss',
                $line['play'] ? $line['play']['card'] . ' -> ' . $line['play']['slot'] . ($line['play']['baton'] ? ' (baton)' : '') : '(none)',
                count($line['extras']),
                $o['cost'],
                $o['draws'],
                $o['yell'],
                implode(',', $o['hearts'])
            );
        }
    }
}

$pool = [
    'gen' => $gen,
    'starter_order' => TOUR_SEED_STARTERS,
    'starters' => $starters,
    'groups' => $groups,
];

/**
 * JSON with one line per card entry: objects are broken over lines, lists of plain values and the
 * {"no","q"} entries stay on one line. Keeps the checked-in file reviewable.
 */
function tourPoolEncode($value, int $depth = 0): string {
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $pad = str_repeat('  ', $depth + 1);
    $end = str_repeat('  ', $depth);
    if (!is_array($value)) {
        return json_encode($value, $flags);
    }
    $isList = array_is_list($value);
    $allScalar = true;
    foreach ($value as $v) {
        if (is_array($v)) {
            $allScalar = false;
            break;
        }
    }
    if ($isList && $allScalar) {
        return json_encode($value, $flags);
    }
    if ($isList) {
        $rows = array_map(static fn($v) => $pad . json_encode($v, $flags), $value);
        return "[\n" . implode(",\n", $rows) . "\n" . $end . ']';
    }
    $rows = [];
    foreach ($value as $k => $v) {
        $rows[] = $pad . json_encode((string)$k, $flags) . ': ' . tourPoolEncode($v, $depth + 1);
    }
    return "{\n" . implode(",\n", $rows) . "\n" . $end . '}';
}

$json = tourPoolEncode($pool) . "\n";
if (json_decode($json, true) !== json_decode(json_encode($pool), true)) {
    tourPoolFail('encoder round-trip failed');
}
if (file_put_contents($outPath, $json) === false) {
    tourPoolFail('could not write ' . $outPath);
}

echo 'Wrote ' . $outPath . ' (' . strlen($json) . " bytes)\n";
foreach ($groups as $group => $g) {
    echo sprintf(
        "  %-11s starters %-28s members %3d  lives %3d  vanilla members %2d  vanilla lives %2d\n",
        $group,
        implode(',', $g['starters']),
        count($g['members']),
        count($g['lives']),
        count($g['vanilla_members']),
        count($g['vanilla_lives'])
    );
}
