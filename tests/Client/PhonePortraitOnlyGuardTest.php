<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Phones only have the portrait layout; tablets keep landscape. */
final class PhonePortraitOnlyGuardTest extends TestCase
{
    private static function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path));
    }

    public function testPhonesAlwaysResolveToPortrait(): void
    {
        $html = self::read('index.html');
        $this->assertStringContainsString("fromQueryOn || native || tcgIsPhone() || ls === '1'", $html);
        $this->assertStringContainsString("fromQueryOn || fromUa || fromCap || phone || ls === '1'", $html);
        $this->assertStringContainsString('!fromQueryOn && !phone;', $html);
        // Both gates must agree on what a phone is, or the layout flips after load.
        $this->assertSame(2, substr_count($html, 'Math.min(scr.width || 9999, scr.height || 9999) <= 520'));
    }

    public function testSidewaysPhoneShowsTheUprightMessage(): void
    {
        $this->assertStringContainsString('const showHint = portraitBlock || phoneSideways;', self::read('index.html'));
        $this->assertStringContainsString(
            'html.tcg-portrait-play.tcg-phone-sideways #tcg-mobile-rotate-hint.show{',
            self::read('client/css/shell-all.css')
        );
        $this->assertSame(8, substr_count(self::read('i18n.js'), '"rotatePortraitTitle": "'));
    }

    public function testFullScreenButtonHidesBehindDialogs(): void
    {
        $this->assertStringContainsString(
            'body:has(.overlay.open) #tcg-phone-fs-btn{display:none!important}',
            self::read('client/css/shell-all.css')
        );
    }
}
