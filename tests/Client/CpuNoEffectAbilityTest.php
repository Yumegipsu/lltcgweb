<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * The server accepts an [Activated] ability without a valid target, changes nothing and leaves it
 * unused. A CPU whose page thinks the ability is usable then repeats it forever.
 */
final class CpuNoEffectAbilityTest extends TestCase
{
    private const HARNESS = <<<'JS'
const fs = require('fs'), [,, root, input] = process.argv;
const html = fs.readFileSync(root + '/index.html', 'utf8').replace(/\r/g, ''), loop = fs.readFileSync(root + '/client/js/cpu-loop.js', 'utf8').replace(/\r/g, '');
const fn = (src, name) => { const m = src.match(new RegExp('^function ' + name + '\\([\\s\\S]*?^}', 'm')); if (!m) throw new Error('no ' + name); return m[0]; };
const isLiveTypeCard = c => c.card_type === 'ライブ', isMemberCard = c => c.card_type === 'メンバー', subunitNamesMatch = (a, b) => a === b;
eval(['countRequiredHearts', 'cardMatchesWrPickClient', 'wrPickMatchCountClient', 'abilityWrBlockReason'].map(n => fn(html, n)).join('\n')
  + '\n;globalThis.rule = abilityWrBlockReason;');
const G = {}, dropped = [], cpuBlacklistAbility = (c, i) => dropped.push([c, i]);
eval(['cpuBoardSignature', 'cpuNoteActivate', 'cpuDropActivateWithoutEffect'].map(n => fn(loop, n)).join('\n')
  + '\n;globalThis.note = cpuNoteActivate; globalThis.drop = cpuDropActivateWithoutEffect;');
const st = (seq, hand, log, turn = 3) => ({ seq, turn, log, players: { p2: { stage: { center: { instance_id: 'u' } }, hand: hand.map(i => ({ instance_id: i })) } } });
const run = (a, b) => { dropped.length = 0; note(a, { card_id: 'u', ability_index: 0 }); drop(b); return dropped.length; };
const cases = JSON.parse(fs.readFileSync(input, 'utf8'));
console.log(JSON.stringify({ rules: cases.map(c => rule(c.p, c.ab, c.member) === null), net: [
  run(st(4, ['a', 'b'], []), st(5, ['a', 'b'], ['no matching'])), run(st(4, ['a', 'b'], []), st(5, ['a'], ['x'])),
  run(st(4, ['a'], []), st(4, ['a'], [])), run(st(4, ['a'], []), st(9, ['a'], [], 5))] }));
JS;

    private static array $cards = [];

    private function card(string $no, string $id): array
    {
        self::$cards = self::$cards ?: array_column(json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/cards.json'), true)['cards'], null, 'card_no');
        $this->assertArrayHasKey($no, self::$cards);
        return ['instance_id' => $id, 'active' => true] + self::$cards[$no];
    }

    /** A real card that fits $test. */
    private function find(callable $test, string $id): array
    {
        $this->card('PL!-PR-004-PR', 'x');
        foreach (self::$cards as $no => $c) {
            if ($test($c)) {
                return $this->card((string) $no, $id);
            }
        }
        $this->fail("no card for $id");
    }

    public function testThePageAndTheServerAgreeOnWhenAnAbilityHasATarget(): void
    {
        require_once dirname(__DIR__, 2) . '/effects.php';
        $node = trim((string) @shell_exec('node -v 2>&1'));
        if (!str_starts_with($node, 'v')) {
            $this->markTestSkipped('node not available');
        }
        $pink = static fn(array $c): int => array_sum(array_map(static fn($h) => ($h['color'] ?? '') === 'pink' ? intval($h['count'] ?? 0) : 0, $c['required_hearts'] ?? []));
        $total = static fn(array $c): int => array_sum(array_map(static fn($h) => intval($h['count'] ?? 0), $c['required_hearts'] ?? []));
        $isLive = static fn(array $c): bool => $c['card_type'] === 'ライブ';
        $hasEnter = static fn(array $c): bool => in_array('on_enter', array_column($c['abilities'] ?? [], 'trigger'), true);
        $otherLive = $this->find(static fn($c) => $isLive($c) && $total($c) >= 5 && $pink($c) < 3, 'l1');
        $pinkLive = $this->find(static fn($c) => $isLive($c) && $pink($c) >= 3, 'l2');
        $nijiLive = $this->find(static fn($c) => $isLive($c) && ($c['group'] ?? '') === 'Nijigasaki', 'l3');
        $nijiMember = $this->find(static fn($c) => !$isLive($c) && ($c['group'] ?? '') === 'Nijigasaki', 'm1');
        $enter = $this->find(static fn($c) => ($c['card_type'] ?? '') === 'メンバー' && ($c['group'] ?? '') === 'Sunshine' && $hasEnter($c), 'm2');
        $plain = $this->find(static fn($c) => ($c['card_type'] ?? '') === 'メンバー' && ($c['group'] ?? '') === 'Sunshine' && !$hasEnter($c), 'm3');

        // card, Waiting Room, another Member on Stage, usable
        $rows = [
            ['PL!-PR-004-PR', [$otherLive], null, false],
            ['PL!-PR-004-PR', [$otherLive, $pinkLive], null, true],
            ['PL!-PR-004-PR', [], null, false],
            ['PL!N-pb1-011-P＋', [$nijiMember, $otherLive], null, false],
            ['PL!N-pb1-011-P＋', [$nijiLive], null, true],
            ['PL!S-bp7-005-P', [], $plain, false],
            ['PL!S-bp7-005-P', [], $enter, true],
            ['PL!-pb1-007-P＋', [$pinkLive], null, false],
        ];
        $cases = [];
        $server = [];
        foreach ($rows as [$no, $wr, $other, $want]) {
            $member = $this->card($no, 'self');
            $ab = array_values(array_filter($member['abilities'], static fn($a) => ($a['trigger'] ?? '') === 'activated'))[0];
            $p = ['name' => 'CPU', 'stage' => ['left' => $other, 'center' => $member, 'right' => null], 'waiting_room' => $wr,
                'hand' => [$plain, $enter, $nijiMember], 'energy_zone' => [], 'live_zone' => [], 'success_lives' => []];
            $ok = \activatedAbilityWrBlockReason($p, $ab) === null
                && !(($ab['require_other_subunit'] ?? '') !== '' && !\stageHasOtherSubunitMember($p, $ab['require_other_subunit'], 'self'));
            $this->assertSame($want, $ok, "server: $no");
            $server[] = $want;
            $cases[] = ['p' => $p, 'ab' => $ab, 'member' => $member];
        }
        $js = tempnam(sys_get_temp_dir(), 'cpu') . '.js';
        $in = tempnam(sys_get_temp_dir(), 'cpu') . '.json';
        file_put_contents($js, self::HARNESS);
        file_put_contents($in, json_encode($cases, JSON_UNESCAPED_UNICODE));
        $out = json_decode((string) shell_exec('node ' . escapeshellarg($js) . ' ' . escapeshellarg(dirname(__DIR__, 2)) . ' ' . escapeshellarg($in)), true);
        @unlink($js);
        @unlink($in);
        $this->assertIsArray($out);
        $this->assertSame($server, $out['rules'], 'page');
        // Nothing changed: dropped. A card was discarded, no answer yet, or another turn: kept.
        $this->assertSame([1, 0, 0, 0], $out['net']);
    }

    public function testEveryCpuActivateIsCheckedForAnEffect(): void
    {
        $src = str_replace("\r", '', (string) file_get_contents(dirname(__DIR__, 2) . '/client/js/cpu-loop.js'));
        $this->assertStringContainsString("cpuClearAbilityBlacklistIfNewTurn(s);\n  cpuDropActivateWithoutEffect(s);", $src);
        $this->assertStringContainsString('const dropped = cpuDropActivateWithoutEffect(G.gameState);', $src);
        $this->assertStringContainsString('cpuNoteActivate(G.gameState, data);', $src);
    }
}
