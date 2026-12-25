#!/usr/bin/env php
<?php
/**
 * Write tour_pool_v<gen>.lock.json: the card data and golden plans a Tour generation is pinned to
 * (see src/Game/Tour/TourPoolLock.php).
 *
 * usage: php scripts/build_tour_pool_lock.php [--gen=1] [--accept] [--check]
 *
 *   --check    only compare, print the differences, exit 1 when there are any
 *   --accept   overwrite an existing lock. Do this only after deciding that codes of this
 *              generation may give a different Tour from now on.
 */
$root = dirname(__DIR__);
$gen = 1;
$accept = false;
$checkOnly = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--gen=(\d+)$/', $arg, $m)) {
        $gen = intval($m[1]);
    } elseif ($arg === '--accept') {
        $accept = true;
    } elseif ($arg === '--check') {
        $checkOnly = true;
    } else {
        fwrite(STDERR, "unknown argument: $arg\n");
        exit(2);
    }
}
ini_set('memory_limit', '2G');
// The plan builder runs on the rules engine. Load it the way the tests do, with every runtime
// directory pointed at a throwaway temp dir so nothing under data/ or games/ is touched.
$tmp = sys_get_temp_dir() . '/lltcgweb_tourlock_' . getmypid();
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
require_once $root . '/deck_validate.php';
require_once $root . '/src/Game/Tour/TourPoolLock.php';

$cardsData = tcgLoadCardsData();
$path = tourPoolLockPath($gen);
if ($checkOnly || (is_file($path) && !$accept)) {
    $problems = tourPoolLockCheck($gen, $cardsData);
    foreach ($problems as $line) {
        fwrite(STDERR, $line . "\n");
    }
    if ($problems) {
        exit(1);
    }
    echo basename($path) . ": card data and golden codes match\n";
    exit(0);
}
$lock = tourPoolLockBuild($gen, $cardsData);
$json = json_encode($lock, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
file_put_contents($path, str_replace("\r\n", "\n", $json) . "\n");
echo 'wrote ' . basename($path) . ': ' . count($lock['cards']) . ' cards, ' . count($lock['plans']) . " golden codes\n";
