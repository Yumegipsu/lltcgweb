<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;
use TourSeedError;

/**
 * Live Tour codes: 8 characters of Crockford base32, version first, deck index in the payload,
 * weighted checksum last. The vectors here are shared with the client's seed helpers.
 */
final class TourSeedTest extends TestCase
{
    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/src/Game/SeededRng.php';
        require_once dirname(__DIR__, 2) . '/src/Game/Tour/TourSeed.php';
    }

    private function failureCode(string $code): string {
        try {
            tourSeedDecode($code);
        } catch (TourSeedError $e) {
            return $e->tourCode;
        }
        return '';
    }

    /** A code with the given version value and deck index whose checksum is correct. */
    private function rawCode(int $version, int $deckIndex, int $n): string {
        $payload = ($deckIndex << 27) | $n;
        $out = TOUR_SEED_ALPHABET[$version];
        for ($shift = 25; $shift >= 0; $shift -= 5) {
            $out .= TOUR_SEED_ALPHABET[($payload >> $shift) & 31];
        }
        return $out . tourSeedChecksumChar($out);
    }

    public function testSharedConstants(): void {
        $this->assertSame('0123456789ABCDEFGHJKMNPQRSTVWXYZ', TOUR_SEED_ALPHABET);
        $this->assertSame([3, 5, 7, 11, 13, 17, 19], TOUR_SEED_WEIGHTS);
        $this->assertSame(
            ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'],
            TOUR_SEED_STARTERS
        );
    }

    public function testEncodeVectors(): void {
        $this->assertSame('1C15NM77', tourSeedEncode(1, 'liella', 1234567));
        $this->assertSame('10000003', tourSeedEncode(1, 'muse', 0));
        $this->assertSame('1VZZZZZ7', tourSeedEncode(1, 'superstar_cheer', 134217727));
    }

    public function testDecodeVectors(): void {
        $d = tourSeedDecode('1C15NM77');
        $this->assertSame(1, $d['gen']);
        $this->assertSame('liella', $d['starter']);
        $this->assertSame(1234567, $d['n']);
        $this->assertSame(3, $d['deck_index']);
        $this->assertSame('1C15NM77', $d['code']);

        $d = tourSeedDecode('10000003');
        $this->assertSame(['muse', 0], [$d['starter'], $d['n']]);
        $d = tourSeedDecode('1VZZZZZ7');
        $this->assertSame(['superstar_cheer', 134217727], [$d['starter'], $d['n']]);
    }

    public function testRoundTripForTwoHundredInputs(): void {
        $c = 0;
        for ($i = 0; $i < 200; $i++) {
            $starter = TOUR_SEED_STARTERS[tcgRngDraw('tour-seed-test', 'deck', $c, count(TOUR_SEED_STARTERS))];
            $n = tcgRngDraw('tour-seed-test', 'n', $c, TOUR_SEED_N_MAX + 1);
            $code = tourSeedEncode(1, $starter, $n);
            $this->assertMatchesRegularExpression('/^1[0-9A-HJKMNP-TV-Z]{7}$/', $code);
            $d = tourSeedDecode($code);
            $this->assertSame([1, $starter, $n, $code], [$d['gen'], $d['starter'], $d['n'], $d['code']], $code);
            // The spelling a player sees decodes to the same run.
            $shown = tourSeedDisplay($code);
            $this->assertSame(9, strlen($shown));
            $this->assertSame('-', $shown[4]);
            $this->assertSame($code, tourSeedDecode(strtolower($shown))['code']);
        }
    }

    public function testNormalisationAcceptsWhatPlayersType(): void {
        $want = tourSeedDecode('1C15NM77');
        foreach (['1c15-nm77', ' 1C15 NM77 ', "1c15\tnm77\n", 'IC15NM77', 'LCL5NM77', 'lci5-nm77', '1C15–NM77'] as $typed) {
            $this->assertSame('1C15NM77', tourSeedNormalize($typed), $typed);
            $this->assertSame($want, tourSeedDecode($typed), $typed);
        }
        // O reads as 0 and U as V.
        $this->assertSame('10000003', tourSeedNormalize('IOOO-OOO3'));
        $this->assertSame('muse', tourSeedDecode('loooooo3')['starter']);
        $this->assertSame('1VZZZZZ7', tourSeedNormalize('1uzz-zzz7'));
        $this->assertSame(134217727, tourSeedDecode('1UZZZZZ7')['n']);
    }

    public function testDisplay(): void {
        $this->assertSame('1C15-NM77', tourSeedDisplay('1C15NM77'));
        $this->assertSame('1C15-NM77', tourSeedDisplay('1c15-nm77'));
        $this->assertSame('1C15', tourSeedDisplay('1c15'));
    }

    public function testEverySingleCharacterSubstitutionIsRejected(): void {
        $good = '1C15NM77';
        $tested = 0;
        for ($pos = 0; $pos < 8; $pos++) {
            for ($v = 0; $v < 32; $v++) {
                $ch = TOUR_SEED_ALPHABET[$v];
                if ($ch === $good[$pos]) {
                    continue;
                }
                $bad = substr_replace($good, $ch, $pos, 1);
                $code = $this->failureCode($bad);
                $tested++;
                // The checksum itself catches every single wrong character, the first one included.
                $this->assertNotSame($bad[7], tourSeedChecksumChar(substr($bad, 0, 7)), $bad);
                if ($pos === 0) {
                    // A different first character is another generation (or the invalid "0").
                    $this->assertSame($v === 0 ? 'seed_invalid' : 'seed_version', $code, $bad);
                } else {
                    $this->assertSame('seed_checksum', $code, $bad);
                }
            }
        }
        $this->assertSame(8 * 31, $tested);
    }

    public function testVersionLengthAndDeckIndexFailures(): void {
        // Another generation with a correct checksum is "seed_version", not a typo.
        $v2 = tourSeedEncode(2, 'liella', 1234567);
        $this->assertSame('2', $v2[0]);
        $this->assertSame('seed_version', $this->failureCode($v2));
        $this->assertSame('seed_version', $this->failureCode($this->rawCode(31, 0, 0)));

        $this->assertSame('seed_invalid', $this->failureCode('1C15NM7'));
        $this->assertSame('seed_invalid', $this->failureCode('1C15NM777'));
        $this->assertSame('seed_invalid', $this->failureCode(''));
        $this->assertSame('seed_invalid', $this->failureCode('--------'));
        $this->assertSame('seed_invalid', $this->failureCode($this->rawCode(0, 3, 1234567)));

        // Deck index 7 does not exist; the checksum of this code is correct.
        $deck7 = $this->rawCode(1, 7, 42);
        $this->assertSame('seed_invalid', $this->failureCode($deck7));
        // Index 6 right below it is fine.
        $this->assertSame('superstar_cheer', tourSeedDecode($this->rawCode(1, 6, 42))['starter']);
    }

    public function testEncodeRejectsBadInput(): void {
        foreach ([[1, 'nobody', 0], [1, 'liella', -1], [1, 'liella', 134217728], [0, 'liella', 1], [32, 'liella', 1]] as [$gen, $starter, $n]) {
            try {
                tourSeedEncode($gen, $starter, $n);
                $this->fail("encode accepted $gen/$starter/$n");
            } catch (TourSeedError $e) {
                $this->assertSame('seed_invalid', $e->tourCode);
            }
        }
    }
}
