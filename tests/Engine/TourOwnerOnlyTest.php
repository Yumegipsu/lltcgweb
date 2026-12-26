<?php

declare(strict_types=1);

namespace LLTCG\Tests\Engine;

use PHPUnit\Framework\TestCase;

/**
 * Live Tour is open to everyone. TCG_TOUR_ACCESS=owner closes it again: every Tour action then
 * answers tour_unavailable to a guest and to any other signed-in account.
 */
final class TourOwnerOnlyTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
    }

    protected function tearDown(): void
    {
        putenv('TCG_TOUR_ACCESS=all');
        \tourViewerSet(null);
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    public function testOnlyTheOwnerIdIsLetIn(): void
    {
        // Nothing set: open to everyone, signed in or not.
        putenv('TCG_TOUR_ACCESS');
        $this->assertTrue(\tourApiAccessAllowed(\TOUR_OWNER_ID));
        $this->assertTrue(\tourApiAccessAllowed(''), 'a guest');
        $this->assertTrue(\tourApiAccessAllowed('1'), 'another account');
        putenv('TCG_TOUR_ACCESS=all');
        $this->assertTrue(\tourApiAccessAllowed(''));
        // The switch that closes it again.
        putenv('TCG_TOUR_ACCESS=owner');
        $this->assertTrue(\tourApiAccessAllowed(\TOUR_OWNER_ID));
        $this->assertFalse(\tourApiAccessAllowed(''), 'a guest');
        $this->assertFalse(\tourApiAccessAllowed('1'), 'another account');
        $this->assertFalse(\tourApiAccessAllowed(\TOUR_OWNER_ID . '0'));
        $social = (string)file_get_contents(dirname(__DIR__, 2) . '/social.php');
        $this->assertStringContainsString("const TCG_SOCIAL_OWNER_ID = '" . \TOUR_OWNER_ID . "';", $social, 'the Tour owner is the account that sees the Admin menu');
    }

    public function testEveryActionIsRefusedForGuestsAndOtherAccountsWhileClosed(): void
    {
        [$cred] = $this->tourNew(['deck' => 'muse']);
        putenv('TCG_TOUR_ACCESS=owner');
        $calls = [
            'tour_new' => static fn(array $x) => \apiTourNew(['deck' => 'muse'] + $x),
            'tour_state' => static fn(array $x) => \apiTourState($cred + $x),
            'tour_match_start' => static fn(array $x) => \apiTourMatchStart($cred + ['name' => 'Aki'] + $x),
            'tour_draft_pick' => static fn(array $x) => \apiTourDraftPick($cred + ['pick' => 0] + $x),
            'tour_forfeit_stop' => static fn(array $x) => \apiTourForfeitStop($cred + $x),
            'tour_abandon' => static fn(array $x) => \apiTourAbandon($cred + $x),
            'tour_route_pick' => static fn(array $x) => \apiTourRoutePick($cred + ['stop' => 1, 'lane' => 0] + $x),
            'tour_shop_buy' => static fn(array $x) => \apiTourShopBuy($cred + ['stop' => 0, 'item' => 'stamina'] + $x),
            'tour_shop_leave' => static fn(array $x) => \apiTourShopLeave($cred + ['stop' => 0] + $x),
            'tour_meta' => static fn(array $x) => \apiTourMeta($x),
            'tour_meta (buy)' => static fn(array $x) => \apiTourMeta(['buy' => 'rehearsal'] + $x),
        ];
        $before = $this->tourRun($cred);
        foreach (['a guest', 'another account'] as $who) {
            $this->tourSignedOut();
            if ($who !== 'a guest') {
                $this->tourLogin(1);
            }
            foreach ($calls as $name => $call) {
                $resp = $call($this->tourActionExtra);
                $this->assertSame(['success' => false, 'code' => 'tour_unavailable'], $resp, $name . ' as ' . $who);
            }
        }
        // (The owner getting through is covered by testOnlyTheOwnerIdIsLetIn: local fake logins
        // only exist for the two test accounts.)
        $this->tourSignedOut();
        // Nothing above touched the run: it is still there, untouched, once the Tour is open again.
        putenv('TCG_TOUR_ACCESS=all');
        $state = \apiTourState($cred + $this->tourActionExtra);
        $this->assertTrue($state['success'] ?? false);
        $this->assertSame('active', $state['run']['status'] ?? null);
        $this->assertSame($before, $this->tourRun($cred));
    }
}
