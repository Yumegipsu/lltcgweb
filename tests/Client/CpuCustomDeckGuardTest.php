<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Guard: CPU practice can use a player's custom preset deck. */
final class CpuCustomDeckGuardTest extends TestCase
{
    public function testClientHasCpuDeckSelectAndPayload(): void
    {
        $h = (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $this->assertStringContainsString('id="sel-cpu-deck"', $h);
        $this->assertStringContainsString('function renderCpuDeckOptions', $h);
        $this->assertStringContainsString('function cpuCustomDeckPayloadFromSelect', $h);
        $this->assertStringContainsString('cpu_main_deck', $h);
        $this->assertStringContainsString('cpu_energy_deck', $h);
    }

    public function testServerResolvesFixedCpuLists(): void
    {
        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/api.php');
        $deckgen = (string) file_get_contents(dirname(__DIR__, 2) . '/deckgen.php');
        $this->assertStringContainsString('resolveCpuFixedDeckLists($body, $cards)', $api);
        $this->assertStringContainsString('function resolveCpuFixedDeckLists', $deckgen);
        $this->assertStringContainsString("\$body['cpu_main_deck']", $deckgen);
    }
}
