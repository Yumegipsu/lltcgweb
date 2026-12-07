<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** #378: after a signed-in VS CPU match, replay archive must not block Play Again. */
final class Issue378CpuRematchGuardTest extends TestCase
{
    public function testFinishedRoomMissKeepsTheEndScreen(): void
    {
        $root = dirname(__DIR__, 2);
        $api = (string) file_get_contents($root . '/client/js/api-client.js');
        $sync = (string) file_get_contents($root . '/client/js/game-sync.js');
        $replay = (string) file_get_contents($root . '/client/js/replay-debug.js');
        $html = (string) file_get_contents($root . '/index.html');

        $this->assertStringContainsString('Finished rooms can disappear after replay archive. Stay on the end screen.', $sync);
        $this->assertStringContainsString('late', $api);
        $this->assertStringContainsString("overlay-win')?.classList.contains('open')", $api);
        $this->assertMatchesRegularExpression(
            '/exportReplayPayload = async function exportReplayPayload\(creds\) \{[\s\S]*apiPost\(\'replay_export\', \{[\s\S]*\}, \{ silent: true \}\)/',
            $replay
        );
        $this->assertStringContainsString('Keep the end', $html);
        $this->assertStringContainsString('client/js/api-client.js?v=49', $html);
        $this->assertStringContainsString('client/js/game-sync.js?v=75', $html);
        $this->assertStringContainsString('client/js/replay-debug.js?v=16', $html);
    }
}
