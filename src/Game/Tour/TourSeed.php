<?php
/**
 * Live Tour codes.
 *
 * A code is 8 characters of Crockford base32 (no I, L, O, U), shown as XXXX-XXXX:
 *   c0      generation version (value 1..31; "1" today)
 *   c1..c6  30-bit payload, big-endian: (deckIndex << 27) | N, deckIndex 0..6, N 0..134217727
 *   c7      checksum = sum(W[i] * value(c_i), i = 0..6) mod 32, W = [3,5,7,11,13,17,19]
 * The deck index is a position in TOUR_SEED_STARTERS, so a shared code reproduces the whole run
 * including the starting deck. The same alphabet, weights and starter order are mirrored in
 * client/js/tour-mode.js.
 */

const TOUR_SEED_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
const TOUR_SEED_WEIGHTS = [3, 5, 7, 11, 13, 17, 19];
const TOUR_SEED_STARTERS = ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'];
/** Generation this server creates and accepts. */
const TOUR_SEED_GEN = 1;
/** Largest N (27 bits). */
const TOUR_SEED_N_MAX = 134217727;

/** Thrown for an unusable code. ->tourCode is the API failure code: seed_invalid | seed_checksum | seed_version. */
class TourSeedError extends Exception {
    public string $tourCode;

    public function __construct(string $tourCode, string $message = '') {
        parent::__construct($message !== '' ? $message : $tourCode);
        $this->tourCode = $tourCode;
    }
}

/**
 * Clean up what a player typed: uppercase, drop everything that is not A-Z or 0-9 (spaces, the
 * dash), and read the look-alikes O as 0, I and L as 1, U as V. Never throws; the result is the
 * canonical form when it is a valid code, which tourSeedDecode decides.
 */
function tourSeedNormalize(string $raw): string {
    $s = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '';
    return strtr($s, ['O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V']);
}

/** Checksum character for the first seven characters of a normalised code. */
function tourSeedChecksumChar(string $first7): string {
    $sum = 0;
    for ($i = 0; $i < 7; $i++) {
        $sum += TOUR_SEED_WEIGHTS[$i] * intval(strpos(TOUR_SEED_ALPHABET, $first7[$i]));
    }
    return TOUR_SEED_ALPHABET[$sum % 32];
}

/**
 * Decode a code (raw input is normalised first).
 *
 * Check order: shape (8 characters, version not "0") -> seed_invalid; version other than this
 * server's -> seed_version; checksum -> seed_checksum; deck index 7 -> seed_invalid.
 *
 * @return array{gen:int, starter:string, n:int, deck_index:int, code:string}
 * @throws TourSeedError
 */
function tourSeedDecode(string $code): array {
    $code = tourSeedNormalize($code);
    if (strlen($code) !== 8) {
        throw new TourSeedError('seed_invalid');
    }
    $vals = [];
    for ($i = 0; $i < 8; $i++) {
        $v = strpos(TOUR_SEED_ALPHABET, $code[$i]);
        if ($v === false) {
            throw new TourSeedError('seed_invalid');
        }
        $vals[] = $v;
    }
    if ($vals[0] === 0) {
        throw new TourSeedError('seed_invalid');
    }
    if ($vals[0] !== TOUR_SEED_GEN) {
        throw new TourSeedError('seed_version');
    }
    if (tourSeedChecksumChar(substr($code, 0, 7)) !== $code[7]) {
        throw new TourSeedError('seed_checksum');
    }
    $payload = 0;
    for ($i = 1; $i <= 6; $i++) {
        $payload = ($payload << 5) | $vals[$i];
    }
    $deckIndex = $payload >> 27;
    if (!isset(TOUR_SEED_STARTERS[$deckIndex])) {
        throw new TourSeedError('seed_invalid');
    }
    return [
        'gen' => $vals[0],
        'starter' => TOUR_SEED_STARTERS[$deckIndex],
        'n' => $payload & TOUR_SEED_N_MAX,
        'deck_index' => $deckIndex,
        'code' => $code,
    ];
}

/**
 * Build the canonical 8-character code. $gen may be any version value 1..31 (only TOUR_SEED_GEN
 * decodes here; other values exist so a later generation can share this encoder).
 *
 * @throws TourSeedError seed_invalid for an unknown starter or an out-of-range number
 */
function tourSeedEncode(int $gen, string $starter, int $n): string {
    $deckIndex = array_search($starter, TOUR_SEED_STARTERS, true);
    if ($deckIndex === false || $gen < 1 || $gen > 31 || $n < 0 || $n > TOUR_SEED_N_MAX) {
        throw new TourSeedError('seed_invalid');
    }
    $payload = ($deckIndex << 27) | $n;
    $out = TOUR_SEED_ALPHABET[$gen];
    for ($shift = 25; $shift >= 0; $shift -= 5) {
        $out .= TOUR_SEED_ALPHABET[($payload >> $shift) & 31];
    }
    return $out . tourSeedChecksumChar($out);
}

/** "1C15NM77" -> "1C15-NM77". Anything that is not 8 characters is returned normalised, unsplit. */
function tourSeedDisplay(string $code): string {
    $code = tourSeedNormalize($code);
    if (strlen($code) !== 8) {
        return $code;
    }
    return substr($code, 0, 4) . '-' . substr($code, 4);
}
