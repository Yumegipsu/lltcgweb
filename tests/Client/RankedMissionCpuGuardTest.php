<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Guard: long ranked queue can offer mission-only CPU (no Elo). */
final class RankedMissionCpuGuardTest extends TestCase
{
    public function testClientOffersMissionCpuAfterLongWait(): void
    {
        $h = (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $this->assertStringContainsString('RANKED_MISSION_CPU_WAIT_SEC = 600', $h);
        $this->assertStringContainsString('id="ranked-mission-cpu-offer"', $h);
        $this->assertStringContainsString('id="btn-ranked-mission-cpu"', $h);
        $this->assertStringContainsString('function startRankedMissionCpu', $h);
        $this->assertStringContainsString('mission_queue_cpu: 1', $h);
        $this->assertStringContainsString("G.missionQueueCpu = true", $h);
    }

    public function testServerFlagsMissionQueueCpuAndCreditsDaily(): void
    {
        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/api.php');
        $missions = (string) file_get_contents(dirname(__DIR__, 2) . '/missions.php');
        $bridge = (string) file_get_contents(dirname(__DIR__, 2) . '/match_bridge.php');
        $account = (string) file_get_contents(dirname(__DIR__, 2) . '/account.php');
        $stamps = (string) file_get_contents(dirname(__DIR__, 2) . '/client/js/stamps.js');
        $this->assertStringContainsString("\$state['mission_queue_cpu'] = true", $api);
        $this->assertStringContainsString('$missionQueueCpu = !empty($state[\'mission_queue_cpu\'])', $missions);
        $this->assertStringContainsString('if ($isRanked || $isTournament || $missionQueueCpu)', $missions);
        // Hostinger finish webhook must keep the flag or daily_ranked_match never credits on match-primary.
        $this->assertStringContainsString("'mission_queue_cpu' => !empty(\$state['mission_queue_cpu'])", $bridge);
        $this->assertStringContainsString("'mission_queue_cpu' => !empty(\$body['mission_queue_cpu'])", $account);
        // Stamps allowed for mission-queue CPU (daily_use_stamp).
        $this->assertStringContainsString('isMissionQueueCpuMatch', $stamps);
        $this->assertStringContainsString('mission_queue_cpu', $api);
        $this->assertStringContainsString('Long ranked-queue mission CPU', $api);
    }

    public function testI18nKeysExistInAllLocales(): void
    {
        $i18n = (string) file_get_contents(dirname(__DIR__, 2) . '/i18n.js');
        $this->assertSame(8, preg_match_all('/"missionCpu":\s*"[^"]+"/', $i18n));
        $this->assertSame(8, preg_match_all('/"missionCpuHint":\s*"[^"]+"/', $i18n));
    }
}
