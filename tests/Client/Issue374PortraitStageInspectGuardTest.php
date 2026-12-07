<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** #374: portrait hand-fan overhang must not steal Stage taps used for details / activated skills. */
final class Issue374PortraitStageInspectGuardTest extends TestCase
{
    public function testPortraitHandChromeLetsStageTapsThrough(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/client/css/portrait.css'));
        $this->assertMatchesRegularExpression(
            '/html\.tcg-portrait-play \.pb-my-hand,\nhtml\.tcg-portrait-play \.pb-my-hand \.my-hand-strip,[\s\S]*pointer-events:none;/',
            $css
        );
        $this->assertMatchesRegularExpression(
            '/html\.tcg-portrait-play \.pb-my-hand \.hcard\{\n  pointer-events:auto;/',
            $css
        );
        $html = (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $this->assertStringContainsString('client/css/portrait.css?v=135', $html);
    }
}
