<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * The seeded generator behind Live Tour (src/Game/SeededRng.php): fixed vectors, per-room counters,
 * and the guarantee that a room without $state['rng'] behaves exactly as before.
 */
final class TourRngTest extends TestCase
{
    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/src/Game/SeededRng.php';
    }

    public function testDrawVector(): void {
        $c = 0;
        $got = [];
        for ($i = 0; $i < 5; $i++) {
            $got[] = tcgRngDraw('1C15NM7R', 'open:p1:main', $c, 60);
        }
        $this->assertSame([21, 11, 1, 17, 43], $got);
        $this->assertSame(5, $c);
    }

    public function testShuffleVector(): void {
        $list = range(0, 9);
        $c = 0;
        tcgRngShuffle($list, '1C15NM77#0#0', 'open:p1:main', $c);
        $this->assertSame([3, 8, 5, 7, 2, 1, 6, 9, 4, 0], $list);
        $this->assertSame(9, $c);
    }

    public function testDrawOfOneOrLessConsumesNothing(): void {
        $c = 4;
        $this->assertSame(0, tcgRngDraw('s', 'x', $c, 1));
        $this->assertSame(0, tcgRngDraw('s', 'x', $c, 0));
        $this->assertSame(0, tcgRngDraw('s', 'x', $c, -3));
        $this->assertSame(4, $c);

        $one = ['only'];
        tcgRngShuffle($one, 's', 'x', $c);
        $this->assertSame(['only'], $one);
        $this->assertSame(4, $c);
    }

    public function testDrawStaysInRangeWhenValuesAreRejected(): void {
        // 3 * 2^26 leaves a quarter of the 28-bit space unusable, so some hashes must be skipped.
        $n = 3 * (1 << 26);
        $c = 0;
        for ($i = 0; $i < 200; $i++) {
            $v = tcgRngDraw('reject', 'big', $c, $n);
            $this->assertGreaterThanOrEqual(0, $v);
            $this->assertLessThan($n, $v);
        }
        $this->assertGreaterThan(200, $c, 'rejected values still advance the counter');

        $this->expectException(\InvalidArgumentException::class);
        tcgRngDraw('reject', 'big', $c, (1 << 28) + 1);
    }

    public function testShuffleKeepsEveryElementAndReindexes(): void {
        $list = [5 => 'a', 9 => 'b', 2 => 'c', 7 => 'd', 11 => 'e'];
        $c = 0;
        tcgRngShuffle($list, 'seed', 'stream', $c);
        $this->assertSame([0, 1, 2, 3, 4], array_keys($list));
        $sorted = $list;
        sort($sorted);
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $sorted);
    }

    public function testSeedAndStreamSelectDifferentSequences(): void {
        $draws = static function (string $seed, string $stream): array {
            $c = 0;
            $out = [];
            for ($i = 0; $i < 12; $i++) {
                $out[] = tcgRngDraw($seed, $stream, $c, 1000);
            }
            return $out;
        };
        $this->assertSame($draws('A', 'x'), $draws('A', 'x'));
        $this->assertNotSame($draws('A', 'x'), $draws('B', 'x'));
        $this->assertNotSame($draws('A', 'x'), $draws('A', 'y'));
        // Seed and stream are separate fields: moving text from one to the other changes the sequence.
        $this->assertNotSame($draws('1C15NM77#1', '0'), $draws('1C15NM77', '1#0'));
    }

    public function testGeneratorLeavesTheGlobalGeneratorAlone(): void {
        mt_srand(12345);
        $first = mt_rand();
        $second = mt_rand();

        mt_srand(12345);
        $this->assertSame($first, mt_rand());
        $list = range(1, 60);
        $c = 0;
        tcgRngShuffle($list, 'seed', 'stream', $c);
        $state = ['rng' => ['v' => 1, 'seed' => 'S#0#0', 'c' => []]];
        tcgStateShuffle($state, $list, 'mull:p1');
        tcgStateRandInt($state, 'spot', 6);
        $this->assertSame($second, mt_rand(), 'seeded calls must not consume or reseed mt_rand');
        mt_srand();
    }

    public function testStateShuffleWithoutRngIsThePlainShuffle(): void {
        $state = ['room_id' => 'ABCD1234', 'turn' => 1];
        $before = $state;
        $list = range(1, 60);
        tcgStateShuffle($state, $list, 'mull:p1');
        $this->assertSame($before, $state, 'a room without rng gains no counters');
        $this->assertNotSame(range(1, 60), $list, 'the list is still shuffled');
        $sorted = $list;
        sort($sorted);
        $this->assertSame(range(1, 60), $sorted);

        // An empty seed is the same as no rng block.
        $state = ['rng' => ['v' => 1, 'seed' => '', 'c' => []]];
        $before = $state;
        $list = range(1, 60);
        tcgStateShuffle($state, $list, 'mull:p1');
        $this->assertSame($before, $state);

        // The plain path follows mt_srand like shuffle() always did.
        $state = [];
        mt_srand(99);
        $a = range(1, 20);
        tcgStateShuffle($state, $a, 'x');
        mt_srand(99);
        $b = range(1, 20);
        shuffle($b);
        mt_srand();
        $this->assertSame($b, $a);
    }

    public function testStateShuffleWithRngIsSeededAndCounted(): void {
        $make = static fn(): array => ['rng' => ['v' => 1, 'seed' => '1C15NM77#0#0', 'c' => []]];

        $s1 = $make();
        $a = range(0, 9);
        tcgStateShuffle($s1, $a, 'open:p1:main');
        $this->assertSame([3, 8, 5, 7, 2, 1, 6, 9, 4, 0], $a, 'same numbers as tcgRngShuffle');
        $this->assertSame(9, $s1['rng']['c']['open:p1:main']);

        // Two identical states give identical orders, and the counter carries on between calls.
        $s2 = $make();
        $b = range(0, 9);
        tcgStateShuffle($s2, $b, 'open:p1:main');
        $this->assertSame($a, $b);
        $this->assertSame($s1, $s2);

        $a2 = range(0, 9);
        $b2 = range(0, 9);
        tcgStateShuffle($s1, $a2, 'open:p1:main');
        tcgStateShuffle($s2, $b2, 'open:p1:main');
        $this->assertSame($a2, $b2);
        $this->assertNotSame($a, $a2, 'the second shuffle continues the stream instead of repeating it');
        $this->assertGreaterThan(9, $s1['rng']['c']['open:p1:main']);
    }

    public function testStreamsAreIndependent(): void {
        $make = static fn(): array => ['rng' => ['v' => 1, 'seed' => '1C15NM77#3#1', 'c' => []]];

        // mull:p2 alone ...
        $alone = $make();
        $x = range(1, 40);
        tcgStateShuffle($alone, $x, 'mull:p2');

        // ... equals mull:p2 after any amount of mull:p1 activity.
        $busy = $make();
        for ($i = 0; $i < 3; $i++) {
            $junk = range(1, 55);
            tcgStateShuffle($busy, $junk, 'mull:p1');
        }
        $y = range(1, 40);
        tcgStateShuffle($busy, $y, 'mull:p2');
        $this->assertSame($x, $y);
        $this->assertSame($alone['rng']['c']['mull:p2'], $busy['rng']['c']['mull:p2']);
        $this->assertArrayHasKey('mull:p1', $busy['rng']['c']);
        $this->assertArrayNotHasKey('mull:p1', $alone['rng']['c']);

        // A different match seed gives a different order.
        $other = ['rng' => ['v' => 1, 'seed' => '1C15NM77#3#2', 'c' => []]];
        $z = range(1, 40);
        tcgStateShuffle($other, $z, 'mull:p2');
        $this->assertNotSame($x, $z);
    }

    public function testStateRandInt(): void {
        $plain = ['turn' => 2];
        for ($i = 0; $i < 50; $i++) {
            $v = tcgStateRandInt($plain, 'spot', 6);
            $this->assertGreaterThanOrEqual(0, $v);
            $this->assertLessThan(6, $v);
        }
        $this->assertSame(['turn' => 2], $plain);
        $this->assertSame(0, tcgStateRandInt($plain, 'spot', 1));

        $s1 = ['rng' => ['v' => 1, 'seed' => '1C15NM7R', 'c' => []]];
        $got = [];
        for ($i = 0; $i < 5; $i++) {
            $got[] = tcgStateRandInt($s1, 'open:p1:main', 60);
        }
        $this->assertSame([21, 11, 1, 17, 43], $got, 'same numbers as tcgRngDraw');
        $this->assertSame(5, $s1['rng']['c']['open:p1:main']);
        $this->assertSame(0, tcgStateRandInt($s1, 'open:p1:main', 1));
        $this->assertSame(5, $s1['rng']['c']['open:p1:main']);
    }

    public function testUniformitySmoke(): void {
        $buckets = array_fill(0, 6, 0);
        $c = 0;
        for ($i = 0; $i < 6000; $i++) {
            $buckets[tcgRngDraw('uniformity', 'smoke', $c, 6)]++;
        }
        $this->assertSame(6000, array_sum($buckets));
        foreach ($buckets as $face => $count) {
            $this->assertGreaterThanOrEqual(850, $count, "bucket $face");
            $this->assertLessThanOrEqual(1150, $count, "bucket $face");
        }
    }

    public function testShufflePositionsAreSpreadOut(): void {
        // Where does element 0 of a 6-card list land over 3000 seeded shuffles? Each slot about 500 times.
        $slots = array_fill(0, 6, 0);
        for ($i = 0; $i < 3000; $i++) {
            $list = [0, 1, 2, 3, 4, 5];
            $c = 0;
            tcgRngShuffle($list, 'spread#' . $i, 'open:p1:main', $c);
            $slots[array_search(0, $list, true)]++;
        }
        foreach ($slots as $slot => $count) {
            $this->assertGreaterThanOrEqual(400, $count, "slot $slot");
            $this->assertLessThanOrEqual(600, $count, "slot $slot");
        }
    }
}
