<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * #381 Shiki PL!SP-pb2-041-N (and sibling Keke PL!SP-pb2-035-N):
 * printed Always/[Side] is +2 Blade, not a bonus colored heart.
 */
final class Issue381Pbsp02SlotBladeTest extends TestCase
{
    private function catalog(string $no): array
    {
        $c = \tcgCatalogCardByNo($no);
        $this->assertIsArray($c, $no);
        return $c;
    }

    private function member(string $no, string $id): array
    {
        $c = $this->catalog($no);
        $c['instance_id'] = $id;
        $c['active'] = true;
        return $c;
    }

    public function testShikiCatalogIsRightSideBladeNotBlueHeart(): void
    {
        $c = $this->catalog('PL!SP-pb2-041-N');
        $this->assertStringContainsString('2<blade>', (string) ($c['text'] ?? ''));
        $this->assertStringNotContainsString('<blueH>', (string) ($c['text'] ?? ''));
        $ab = $c['abilities'][0] ?? null;
        $this->assertIsArray($ab);
        $this->assertSame('continuous_blade_in_slot', $ab['type'] ?? null);
        $this->assertSame('right', $ab['slot'] ?? null);
        $this->assertSame(2, (int) ($ab['amount'] ?? 0));
    }

    public function testKekeSiblingCatalogIsLeftSideBladeNotRedHeart(): void
    {
        $c = $this->catalog('PL!SP-pb2-035-N');
        $this->assertStringContainsString('2<blade>', (string) ($c['text'] ?? ''));
        $this->assertStringNotContainsString('<redH>', (string) ($c['text'] ?? ''));
        $ab = $c['abilities'][0] ?? null;
        $this->assertIsArray($ab);
        $this->assertSame('continuous_blade_in_slot', $ab['type'] ?? null);
        $this->assertSame('left', $ab['slot'] ?? null);
        $this->assertSame(2, (int) ($ab['amount'] ?? 0));
    }

    public function testShikiGainsTwoBladeOnlyOnRight(): void
    {
        $shiki = $this->member('PL!SP-pb2-041-N', 'shiki');
        $filler = $this->member('PL!SP-pb2-042-N', 'natsumi');
        $p1 = [
            'id' => 'p1', 'name' => 'P1', 'hand' => [],
            'stage' => ['left' => null, 'center' => $filler, 'right' => $shiki],
            'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
            'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
        ];
        $state = [
            'room_id' => 'T381A', 'status' => 'playing', 'seq' => 1, 'turn' => 2,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => [
                'id' => 'p2', 'name' => 'P2', 'hand' => [],
                'stage' => ['left' => null, 'center' => null, 'right' => null],
                'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
                'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
            ]],
        ];
        $this->assertSame(4, \getMemberBlade($shiki, $state, 'p1', 'right'));
        $this->assertSame(4, \stageMemberTotalHeartCount($state, 'p1', $shiki, 'right'));
        $this->assertSame(0, \stageMemberHeartColorCount($state, 'p1', $shiki, 'right', 'blue'));

        $p1['stage'] = ['left' => $shiki, 'center' => $filler, 'right' => null];
        $state['players']['p1'] = $p1;
        $this->assertSame(2, \getMemberBlade($shiki, $state, 'p1', 'left'));
    }

    public function testKekeGainsTwoBladeOnlyOnLeft(): void
    {
        $keke = $this->member('PL!SP-pb2-035-N', 'keke');
        $filler = $this->member('PL!SP-pb2-042-N', 'natsumi');
        $p1 = [
            'id' => 'p1', 'name' => 'P1', 'hand' => [],
            'stage' => ['left' => $keke, 'center' => $filler, 'right' => null],
            'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
            'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
        ];
        $state = [
            'room_id' => 'T381B', 'status' => 'playing', 'seq' => 1, 'turn' => 2,
            'phase' => 'main_first', 'first_player' => 'p1', 'active_player' => 'p1', 'log' => [],
            'players' => ['p1' => $p1, 'p2' => [
                'id' => 'p2', 'name' => 'P2', 'hand' => [],
                'stage' => ['left' => null, 'center' => null, 'right' => null],
                'waiting_room' => [], 'energy_zone' => [], 'main_deck' => [],
                'energy_deck' => [], 'live_zone' => [], 'success_lives' => [],
            ]],
        ];
        $this->assertSame(4, \getMemberBlade($keke, $state, 'p1', 'left'));
        $this->assertSame(4, \stageMemberTotalHeartCount($state, 'p1', $keke, 'left'));
        $this->assertSame(1, \stageMemberHeartColorCount($state, 'p1', $keke, 'left', 'red'));

        $p1['stage'] = ['left' => null, 'center' => $filler, 'right' => $keke];
        $state['players']['p1'] = $p1;
        $this->assertSame(2, \getMemberBlade($keke, $state, 'p1', 'right'));
    }
}
