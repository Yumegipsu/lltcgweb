<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** #379: clicking a Stage Member to Baton Pass must not also open card info. */
final class Issue379BatonInspectGuardTest extends TestCase
{
    public function testPlaySlotAndShowCardSuppressInspectAfterBatonClick(): void
    {
        $html = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/index.html'));
        $this->assertStringContainsString('G._boardCardLongPressSuppressClickUntil = Date.now() + 700;', $html);
        $this->assertMatchesRegularExpression(
            '/function playToSlot\(card, slot, s, myId, existing\) \{\n  G\._boardCardLongPressSuppressClickUntil = Date\.now\(\) \+ 700;/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/function showCard\(card, iid, s, myId, forceSlot\) \{\n  if \(Date\.now\(\) < \(G\._boardCardLongPressSuppressClickUntil \|\| 0\)\) return;/',
            $html
        );
    }
}
