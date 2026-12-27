<?php

declare(strict_types=1);

namespace LLTCG\Tests\Missions;

use PHPUnit\Framework\TestCase;

/** One-time milestones for the tutorials and for Live Tour. */
final class TourTutorialMissionsTest extends TestCase
{
    private string $uid;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        $root = dirname(__DIR__, 2);
        require_once $root . '/missions.php';
        require_once $root . '/seals.php';
        require_once $root . '/tour_payout.php';
        $this->uid = 'test_tt_' . bin2hex(random_bytes(4));
        tcgEnsureUser($this->uid, ['username' => 'Tour Test']);
        tcgTourMetaEnsureSchema();
        tcgTourCharmEnsureSchema();
        tcgTourArchiveEnsureSchema();
    }

    private function learn(string ...$lessons): array
    {
        foreach ($lessons as $id) {
            tcgMissionEventOnce($this->uid, 'tutorial:' . $id);
        }
        return $this->ids(tcgMissionCheckTourTutorial($this->uid));
    }

    private function ids(array $completions): array
    {
        return array_column($completions, 'id');
    }

    private function upgrades(array $levels): array
    {
        tcgDb()->prepare('INSERT OR REPLACE INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, 0, ?, 0)')
            ->execute([$this->uid, json_encode($levels)]);
        return $this->ids(tcgMissionCheckTourTutorial($this->uid));
    }

    private function charms(int $n): array
    {
        $bond = [];
        foreach (array_slice(array_keys(TOUR_CHARMS), 0, $n) as $id) {
            $bond[$id] = TOUR_CHARMS[$id]['need'];
        }
        tcgDb()->prepare('INSERT OR REPLACE INTO tcg_tour_charms (discord_id, data, updated_at) VALUES (?, ?, 0)')
            ->execute([$this->uid, json_encode(['bond' => $bond])]);
        return $this->ids(tcgMissionCheckTourTutorial($this->uid));
    }

    public function testEveryTutorialSectionHasAMilestoneAndTheLastLessonFinishesAll(): void
    {
        $sections = tcgTutorialSections();
        $this->assertSame(['start', 'effects', 'plays', 'collection'], array_keys($sections));
        $this->assertSame([], tcgMissionCheckTourTutorial($this->uid));
        foreach ($sections as $id => $lessons) {
            $last = array_pop($lessons);
            $this->assertSame([], $this->learn(...$lessons), "$id is not finished yet");
            $want = ['ms_tutorial_' . $id];
            if ($id === 'collection') {
                $want[] = 'ms_tutorial_all';
            }
            $this->assertSame($want, $this->learn($last));
            $this->assertSame([], $this->learn($last), 'once');
        }
    }

    public function testClearingToursCountsTheKeptOnes(): void
    {
        $seen = [];
        for ($i = 1; $i <= 52; $i++) {
            $runId = strtoupper(substr(hash('sha256', $this->uid . $i), 0, 12));
            $this->assertTrue(tcgTourArchivePut($this->uid, $runId, ['status' => 'cleared', 'ended_at' => 1000 + $i])['success']);
            foreach ($this->ids(tcgMissionCheckTourTutorial($this->uid)) as $id) {
                $seen[$id] = $i;
            }
        }
        $this->assertSame(['ms_tour_play' => 1, 'ms_tour_clear_1' => 1, 'ms_tour_clear_3' => 3, 'ms_tour_clear_10' => 10, 'ms_tour_clear_25' => 25, 'ms_tour_clear_50' => 50], $seen);
        foreach (tcgTourTutorialMissionDefinitions() as $def) {
            if ($def['track'] === 'tour_cleared') {
                $this->assertLessThanOrEqual(TOUR_ARCHIVE_KEEP, $def['threshold'], 'only that many completed Tours are kept');
            }
        }
    }

    public function testATourThatWasNotClearedCountsAsPlayed(): void
    {
        tcgTourApplyPayout('ABCDEF012345', $this->uid, 10, 30);
        $this->assertSame(['ms_tour_play'], $this->ids(tcgMissionCheckTourTutorial($this->uid)));
    }

    public function testCharmsAndUpgrades(): void
    {
        $this->assertSame([], $this->charms(0));
        $this->assertSame(['ms_tour_charm_1'], $this->charms(9));
        $this->assertSame(['ms_tour_charm_10', 'ms_tour_charm_30'], $this->charms(30));
        $this->assertSame([], $this->charms(count(TOUR_CHARMS) - 1));
        $this->assertSame(['ms_tour_charm_all'], $this->charms(count(TOUR_CHARMS)));

        $all = array_map('count', TOUR_META_UPGRADES);
        $this->assertSame(['ms_tour_upgrade_1'], $this->upgrades(['stamina' => 1]));
        $short = $all;
        $short['rehearsal']--;
        $this->assertSame(['ms_tour_upgrade_10', 'ms_tour_upgrade_25'], $this->upgrades($short));
        $this->assertSame(['ms_tour_upgrade_all'], $this->upgrades($all));
    }

    public function testTheListShowsProgressAndAClaimPaysOnce(): void
    {
        $this->learn('fx_enter', 'fx_live');
        $list = array_column(tcgMissionListForUser($this->uid), null, 'id');
        $this->assertSame([2, 4, 'active'], [$list['ms_tutorial_effects']['progress'], $list['ms_tutorial_effects']['threshold'], $list['ms_tutorial_effects']['status']]);
        $this->assertSame([0, 1], [$list['ms_tour_clear_1']['progress'], $list['ms_tour_clear_1']['threshold']]);

        tcgTourArchivePut($this->uid, 'ABCDEF012346', ['status' => 'cleared', 'ended_at' => 5]);
        tcgMissionCheckTourTutorial($this->uid);
        $gems = tcgGetStarGems($this->uid);
        $tickets = tcgGetScoutingTickets($this->uid);
        $res = tcgMissionClaim($this->uid, 'ms_tour_clear_1');
        $this->assertSame([$gems + 500, $tickets + 5], [$res['star_gems'], $res['scouting_tickets']]);
        $this->expectExceptionMessage('already claimed');
        tcgMissionClaim($this->uid, 'ms_tour_clear_1');
    }

    public function testIdsAreUniqueAndRewardsArePayable(): void
    {
        $ids = array_column(tcgMissionDefinitions(), 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertCount(19, tcgTourTutorialMissionDefinitions());
        foreach (tcgTourTutorialMissionDefinitions() as $def) {
            foreach ($def['rewards'] as $r) {
                $this->assertContains($r['type'], ['gems', 'tickets', 'ticket_sr', 'ticket_ur'], $def['id']);
                $this->assertGreaterThan(0, $r['amount']);
            }
            $this->assertGreaterThan(0, $def['threshold']);
        }
    }
}
