<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * Reloading the page on the CPU's turn froze the match for good: the restored board started the poll
 * loop, but the CPU only moves when a newer state arrives and no newer state comes on its own turn.
 * Runs the real reconnectToGame() and startPoll() with stubs around them.
 */
final class CpuReconnectTurnTest extends TestCase
{
    /** @return array<string,mixed> */
    private function run_(): array
    {
        $found = preg_split('/\R/', trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
        $node = trim((string) ($found[0] ?? ''));
        if ($node === '') {
            $this->markTestSkipped('node not available');
        }
        $js = <<<'JS'
const fs = require('fs'), vm = require('vm'), root = process.argv[2];
const html = fs.readFileSync(root + '/index.html', 'utf8').replace(/\r\n/g, '\n');
const at = html.indexOf('async function reconnectToGame(');
const fn = html.slice(at, html.indexOf('\n}\n', at) + 3);

// A context where anything not defined is a harmless no-op.
function context(over) {
  const noop = () => undefined;
  const base = Object.assign({
    console, Promise, JSON, Math, Date, Number, String, Object, Array, Set, Map, Boolean, Error, RegExp,
    setTimeout: () => 1, clearTimeout: noop, setInterval: () => 1, clearInterval: noop,
    document: { addEventListener: noop, querySelector: () => null, getElementById: () => null, visibilityState: 'visible' },
    addEventListener: noop, location: { href: 'http://localhost/', search: '' }, navigator: {},
    TCG_DEBUG: new Proxy({}, { get: () => noop }),
  }, over);
  base.window = base; base.globalThis = base; base.global = base;
  return vm.createContext(base);
}

async function reconnect(state, saved) {
  const calls = [];
  const G = {};
  const noop = () => undefined;
  const c = context({
    G, calls, TCG_MATCH_API_PRIMARY: false, el: () => ({}), t: k => k, toast: noop,
    fetchGameStateForReconnectWithFallback: async () => ({ state, apiOrigin: 'hostinger' }),
    abandonReconnectSessionIfTerminal: async () => false, isReconnectRoomMissing: () => false,
    isRoomGoneError: () => false, syncCpuDifficultyFromState: noop, prepareClientReconnectState: noop,
    tournamentIdFromGameState: () => null, applyReplayStateFromPoll: noop, showScr: noop, renderGame: noop,
    isReplayViewing: () => !!G.replayMode, updateOpponentSkillWaitBanner: noop, hasRestoredMatchUi: () => true,
    rollbackFailedReconnect: noop, restoreFinishedMatchUi: async () => {}, clearActiveGameSession: noop,
    ensurePendingPromptSurfaced: noop, clearLiveSuccessHandDeferral: noop, getAuthToken: () => '',
    startPoll: () => calls.push('startPoll'), doCPU: (s) => calls.push('doCPU:' + s.phase),
  });
  vm.runInContext(fn, c);
  const ok = await c.reconnectToGame(Object.assign({ roomId: 'AAAA1111', token: 'x', playerId: 'p1', screen: 'game' }, saved));
  return { ok, calls };
}

function startPoll(G) {
  const armed = [];
  const c = context({ G: Object.assign({ roomId: 'AAAA1111', token: 'x', playerId: 'p1' }, G),
    armWatchdog: s => armed.push(s.seq), saveActiveGameSession: () => {}, saveSpectatorSession: () => {},
    isReplayViewing: () => false, fetch: () => new Promise(() => {}), apiPost: () => new Promise(() => {}) });
  vm.runInContext(fs.readFileSync(root + '/client/js/game-sync.js', 'utf8'), c);
  try { c.startPoll(); } catch (e) { armed.push('threw ' + e.message); }
  return armed;
}

(async () => {
  const st = (o) => Object.assign({ room_id: 'AAAA1111', my_id: 'p1', status: 'playing', seq: 58, phase: 'main_first', active_player: 'p2' }, o);
  const cpu = { isCPU: true, cpuToken: 'y' };
  console.log(JSON.stringify({
    cpuMain: await reconnect(st({}), cpu),
    cpuLiveSet: await reconnect(st({ phase: 'live_set' }), cpu),
    pvp: await reconnect(st({}), { isCPU: false }),
    finished: await reconnect(st({ status: 'finished' }), cpu),
    replay: await reconnect(st({}), Object.assign({ replayMode: true }, cpu)),
    pollCpu: startPoll({ isCPU: true, gameState: st({}) }),
    pollPvp: startPoll({ isCPU: false, gameState: st({}) }),
    pollNoBoard: startPoll({ isCPU: true, gameState: null }),
    pollOldRoom: startPoll({ isCPU: true, gameState: st({ room_id: 'BBBB2222' }) }),
    pollFinished: startPoll({ isCPU: true, gameState: st({ status: 'finished' }) }),
  }));
  process.exit(0);
})();
JS;
        $tmp = tempnam(sys_get_temp_dir(), 'cpurec') . '.js';
        file_put_contents($tmp, $js);
        $out = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg(dirname(__DIR__, 2)) . ' 2>&1');
        @unlink($tmp);
        $data = json_decode(trim($out), true);
        $this->assertIsArray($data, $out);
        return $data;
    }

    public function testReloadOnTheCpuTurnTellsTheCpuToCarryOn(): void
    {
        $r = $this->run_();
        $this->assertSame(['ok' => true, 'calls' => ['startPoll', 'doCPU:main_first']], $r['cpuMain']);
        $this->assertSame(['ok' => true, 'calls' => ['startPoll', 'doCPU:live_set']], $r['cpuLiveSet']);
        // Not for a match between two players, a finished match or a replay.
        $this->assertSame(['startPoll'], $r['pvp']['calls']);
        $this->assertSame([], $r['finished']['calls']);
        $this->assertSame(['startPoll'], $r['replay']['calls']);
    }

    public function testStartingThePollLoopKeepsTheCpuWatchdogRunning(): void
    {
        $r = $this->run_();
        $this->assertSame([58], $r['pollCpu']);
        $this->assertSame([], $r['pollPvp']);
        $this->assertSame([], $r['pollNoBoard']);
        $this->assertSame([], $r['pollOldRoom']);
        $this->assertSame([], $r['pollFinished']);
    }
}
