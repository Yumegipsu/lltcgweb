<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Locking in Live cards: "end LIVE Phase" must never be sent before the chosen cards.
 *
 * While the cards fly to storage the local board already shows them there. A redraw in that window
 * made the stuck-lock-in helper end the phase first, so the server saw 0 cards, the round passed
 * with no Lives, and the cards came back to hand.
 */
final class LiveLockInOrderGuardTest extends TestCase
{
    private function html(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/index.html');
    }

    private function fn(string $name): string
    {
        $this->assertSame(1, preg_match('/^(?:async )?function ' . $name . '\(.*?^\}/ms', $this->html(), $m), $name);
        return $m[0];
    }

    /** @return array<string, mixed> */
    private function runNode(string $script): array
    {
        $file = tempnam(sys_get_temp_dir(), 'lock');
        file_put_contents($file, $script);
        exec('node ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        unlink($file);
        if ($code === 127 || $code === 9009) {
            $this->markTestSkipped('node is not available');
        }
        $this->assertSame(0, $code, implode("\n", $out));
        return (array) json_decode((string) end($out), true);
    }

    public function testARedrawWhileCardsAreFlyingDoesNotEndThePhaseFirst(): void
    {
        $r = $this->runNode($this->harness('lock(true)'));
        $this->assertSame(['set_live_cards:2', 'end_live_set'], $r['sent']);
        $this->assertFalse($r['busy'], 'the in-progress mark must be cleared afterwards');
    }

    public function testRefusedCardsGoBackToHandWithoutEndingThePhase(): void
    {
        $r = $this->runNode($this->harness('(refuse = true, lock(true))'));
        $this->assertSame(['set_live_cards:2'], $r['sent']);
        $this->assertFalse($r['busy']);
        $this->assertSame(2, $r['hand']);
    }

    /** After a reload the cards can be in storage with the phase still open: the helper must finish it. */
    public function testCardsAlreadyStoredStillFinishThePhase(): void
    {
        $r = $this->runNode($this->harness(
            "(G.gameState.players.p1.live_zone = [{instance_id: 'a'}], redraw(), new Promise(r => setTimeout(r, 5)))"
        ));
        $this->assertSame(['end_live_set'], $r['sent']);
    }

    private function harness(string $run): string
    {
        $code = '';
        foreach (['liveZonePlacedThisSetCount', 'isLiveSetLockedIn', 'maybeHealStuckLiveSetPlacement',
            'isLiveSetSelecting', 'confirmLiveSetFromHand', 'runLiveSetConfirmFromHand'] as $f) {
            $code .= $this->fn($f) . "\n";
        }
        return <<<JS
const sent = []; let refuse = false;
const G = { playerId: 'p1', liveSel: ['a', 'b'], polling: false, gameState: { phase: 'live_set', active_player: 'p1', live_ready: {},
  players: { p1: { hand: [{instance_id: 'a'}, {instance_id: 'b'}], live_zone: [] }, p2: { hand: [], live_zone: [] } } } };
const document = { querySelectorAll: () => [] };
const nop = () => {};
const isReplayViewing = () => false, isLiveHandSelectable = () => true, findHand = () => null, liveSlotsLeft = () => 3;
const liveSlotFillOrder = () => [0, 1, 2], deepCloneState = (s) => JSON.parse(JSON.stringify(s));
const clearLiveStorageSlotPick = nop, setLiveSelMultiPreviewVisible = nop, clearAndroidLivePlaceAction = nop, clearHoverCardPreview = nop;
const syncHandSelectionClasses = nop, updateLiveScoreHud = nop, renderPhaseBar = nop, syncLiveStorageSlotsFromState = nop;
const syncHandDomAfterDeferredLayout = nop, refreshLiveSetStorageBaseline = nop, liveStorageHasCards = () => true, toast = nop, tt = (k, d) => d;
const pullLatestState = async () => {};
const redraw = () => maybeHealStuckLiveSetPlacement(G.gameState, 'p1');
const updateLiveSetButton = redraw, renderGame = redraw;
const applyOptimisticLiveSetPlacements = (s, pid, ids) => { const p = s.players[pid];
  p.live_zone = p.hand.filter((c) => ids.includes(c.instance_id)); p.hand = p.hand.filter((c) => !ids.includes(c.instance_id)); };
const handToLiveStorageMoves = (b, a) => a.players.p1.live_zone;
let redrawMidFlight = false;
// The first card lands: the finished board becomes the current one while the second still flies.
const playHandToLiveStoragePlacements = async (b, next) => { G.gameState = next; if (redrawMidFlight) redraw();
  await new Promise((r) => setTimeout(r, 10)); if (redrawMidFlight) redraw(); G.gameState = next; };
const sendAct = async (type, data) => { sent.push(type + (data.card_ids ? ':' + data.card_ids.length : ''));
  await new Promise((r) => setTimeout(r, 2)); return refuse ? undefined : { ok: true }; };
$code
const lock = async (mid) => { redrawMidFlight = mid; await confirmLiveSetFromHand(); await new Promise((r) => setTimeout(r, 10)); };
(async () => { await ($run);
  console.log(JSON.stringify({ sent, busy: !!G._liveSetConfirmInFlight, hand: G.gameState.players.p1.hand.length })); })();
JS;
    }
}
