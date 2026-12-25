<?php
/**
 * Seeded random numbers for modes that must replay identically from a shared code.
 *
 * The generator is a SHA-256 counter stream: value i of a stream is the first 28 bits of
 * sha256("<seed>|<stream>|<i>"). It does not touch mt_srand / mt_rand / shuffle(), so it cannot
 * disturb, or be disturbed by, any other random call in the same request, and it gives the same
 * numbers on every PHP version.
 *
 * - A "seed" names the thing being generated (a run code, or "<code>#<stop>#<attempt>" for a match).
 * - A "stream" names one purpose inside that seed ("open:p1:main", "offer:2", ...). Each stream has
 *   its own counter starting at 0, so adding draws to one stream never shifts another.
 *
 * The two tcgState* helpers are the engine entry points: on a room without $state['rng'] they fall
 * back to the ordinary unseeded calls, so every existing room behaves exactly as before.
 */

/** Largest range tcgRngDraw can serve (28 bits). */
const TCG_RNG_SPACE = 0x10000000;

/**
 * Uniform integer in 0 .. $n-1. Advances $counter by the number of hashes used (at least 1,
 * more when a value is rejected to remove modulo bias). $n <= 1 returns 0 and consumes nothing.
 */
function tcgRngDraw(string $seed, string $stream, int &$counter, int $n): int {
    if ($n <= 1) {
        return 0;
    }
    if ($n > TCG_RNG_SPACE) {
        throw new InvalidArgumentException('tcgRngDraw range too large');
    }
    $limit = intdiv(TCG_RNG_SPACE, $n) * $n;
    do {
        $v = hexdec(substr(hash('sha256', $seed . '|' . $stream . '|' . $counter), 0, 7));
        $counter++;
    } while ($v >= $limit);
    return $v % $n;
}

/** Fisher-Yates shuffle driven by tcgRngDraw. Re-indexes $list to 0..n-1. */
function tcgRngShuffle(array &$list, string $seed, string $stream, int &$counter): void {
    $list = array_values($list);
    for ($i = count($list) - 1; $i >= 1; $i--) {
        $j = tcgRngDraw($seed, $stream, $counter, $i + 1);
        $tmp = $list[$i];
        $list[$i] = $list[$j];
        $list[$j] = $tmp;
    }
}

/**
 * Shuffle a list that belongs to a room. Rooms carrying $state['rng'] = ['v'=>1,'seed'=>..,'c'=>[..]]
 * use the seeded stream and persist its counter in $state['rng']['c'][$stream]; all other rooms
 * use shuffle() as they always did.
 */
function tcgStateShuffle(array &$state, array &$list, string $stream): void {
    if (empty($state['rng']['seed'])) {
        shuffle($list);
        return;
    }
    $c = intval($state['rng']['c'][$stream] ?? 0);
    tcgRngShuffle($list, (string)$state['rng']['seed'], $stream, $c);
    if (!isset($state['rng']['c']) || !is_array($state['rng']['c'])) {
        $state['rng']['c'] = [];
    }
    $state['rng']['c'][$stream] = $c;
}

/** Integer in 0 .. $n-1 for a room: seeded when the room carries $state['rng'], else random_int. */
function tcgStateRandInt(array &$state, string $stream, int $n): int {
    if ($n <= 1) {
        return 0;
    }
    if (empty($state['rng']['seed'])) {
        return random_int(0, $n - 1);
    }
    $c = intval($state['rng']['c'][$stream] ?? 0);
    $v = tcgRngDraw((string)$state['rng']['seed'], $stream, $c, $n);
    if (!isset($state['rng']['c']) || !is_array($state['rng']['c'])) {
        $state['rng']['c'] = [];
    }
    $state['rng']['c'][$stream] = $c;
    return $v;
}
