<?php

declare(strict_types=1);

namespace LLTCG\Tests\Account;

use LLTCG\Tests\Engine\TourTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Live Tour — idol charms of an account: bond earned in a Tour is kept when the Tour ends (won,
 * lost or given up), a full bond unlocks the charm, an unlocked charm can be taken along, and the
 * wins made with it raise its level.
 */
final class TourCharmAccountTest extends TestCase
{
    use TourTestKit;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension required');
        }
        self::tourBoot();
        tcgRequireAuthLoader();
        $this->tourFreshIp();
        $this->tourSignedOut();
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_TCG_INTERNAL_SECRET']);
        $this->tourSignedOut();
        $this->tourRestoreIp();
    }

    private function wipe(string $uid): void
    {
        tcgTourCharmEnsureSchema();
        tcgDb()->prepare('DELETE FROM tcg_tour_charms WHERE discord_id = ?')->execute([$uid]);
    }

    public function testBondIsKeptWhenATourEndsAndUnlocksACharm(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;

        $meta = apiTourMeta($auth);
        $this->assertTrue($meta['success']);
        $this->assertCount(59, $meta['meta']['charms']);
        $this->assertSame([], array_filter($meta['meta']['charms'], static fn(array $c): bool => $c['unlocked']));

        // A locked charm cannot be taken along.
        $no = $this->tourApiNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kotori'] + $auth);
        $this->assertSame([false, 'charm_invalid'], [$no['success'], $no['code']]);

        [$cred] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki']);
        $this->tourPlayStop($cred, true);
        $run = $this->tourRun($cred);
        $this->assertNotEmpty($run['bond'], 'winning a Live with Members on Stage earns bond');
        $this->assertSame(3, array_sum($run['bond']));
        $this->assertSame('', $run['charms'], 'nothing is delivered while the Tour is being played');
        $earned = $run['bond'];

        // The Tour is given up: the bond is still kept.
        $end = apiTourAbandon($cred + $auth);
        $this->assertTrue($end['success'], json_encode($end));
        $view = $end['run'];
        $this->assertSame('saved', $view['charms']);
        $this->assertSame([], $view['charm_news']['unlocked']);
        $this->assertSame(array_merge(array_keys($earned), ['anju']), array_column($view['charm_news']['bond'], 'id'));
        $data = tcgTourCharmData($uid);
        $this->assertSame($earned, array_intersect_key($data['bond'], $earned));
        $this->assertSame(1, intval($data['bond']['anju'] ?? 0), 'a match won with this deck counts for the rival');
        $this->assertSame([$cred['run_id']], $data['runs']);

        // Asking again adds nothing.
        $again = apiTourState($cred + $auth)['run'];
        $this->assertSame('saved', $again['charms']);
        $this->assertSame($data, tcgTourCharmData($uid));
        $rep = tcgTourMetaOp(['op' => 'charm_put', 'discord_id' => $uid, 'run_id' => $cred['run_id'], 'delta' => ['bond' => $earned]]);
        $this->assertSame(['bond' => [], 'unlocked' => [], 'level' => []], $rep['news']);
        $this->assertSame($data, tcgTourCharmData($uid));

        // Enough bond unlocks the charm; it can then be taken along at level 1.
        $idol = (string)array_key_first($earned);
        $put = tcgTourCharmPut($uid, 'AAAAAAAAAAAA', ['bond' => [$idol => 60]]);
        $this->assertSame([$idol], $put['news']['unlocked']);
        $rows = array_column(apiTourMeta($auth)['meta']['charms'], null, 'id');
        $this->assertSame([true, 1], [$rows[$idol]['unlocked'], $rows[$idol]['lv']]);

        $this->tourFreshIp();
        [$c2, $resp] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => $idol]);
        $this->assertSame([$idol, 1], [$resp['run']['charm']['id'], $resp['run']['charm']['lv']]);
        $this->tourPlayStop($c2, true);
        $end = apiTourAbandon($c2 + $auth);
        $this->assertSame('saved', $end['run']['charms']);
        $this->assertSame(1, tcgTourCharmData($uid)['use'][$idol], 'the win made with the charm counts towards its level');

        // Eight wins with it make level 2: the next Tour carries it at that level.
        $up = tcgTourCharmPut($uid, 'BBBBBBBBBBBB', ['use' => [$idol => 7]]);
        $this->assertSame([['id' => $idol, 'lv' => 2]], $up['news']['level']);
        $this->tourFreshIp();
        [, $resp] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => $idol]);
        $this->assertSame(2, $resp['run']['charm']['lv']);
        $this->wipe($uid);
    }

    /** Second Charm Pocket: the spare needs the upgrade, an unlocked charm, and not the one carried. */
    public function testASpareCharmNeedsTheUpgrade(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;
        tcgTourMetaEnsureSchema();
        $level = static function (int $lv) use ($uid): void {
            tcgDb()->prepare('INSERT INTO tcg_tour_meta (discord_id, balance, upgrades, updated_at) VALUES (?, 0, ?, ?)
                ON CONFLICT(discord_id) DO UPDATE SET upgrades = excluded.upgrades')
                ->execute([$uid, json_encode(['charm_pocket' => $lv]), time()]);
        };
        tcgTourCharmPut($uid, 'EEEEEEEEEEEE', ['bond' => ['kanan' => 60, 'kotori' => 60]]);
        $new = ['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kanan'];
        try {
            $level(0);
            $this->assertSame('charm_invalid', $this->tourApiNew($new + ['charm2' => 'kotori'] + $auth)['code']);
            $level(1);
            foreach (['kanan', 'umi', 'nobody'] as $bad) {
                $this->tourFreshIp();
                $this->assertSame('charm_invalid', $this->tourApiNew($new + ['charm2' => $bad] + $auth)['code'], $bad);
            }
            $this->tourFreshIp();
            [$cred, $resp] = $this->tourNew($new + ['charm2' => 'kotori']);
            $this->assertSame(['id' => 'kotori', 'lv' => 1], $resp['run']['charm_can']['spare']);
            // Between maps the spare can be taken up too; the other one goes into the pocket.
            $this->tourPatchRun($cred, static function (array &$run): void {
                $run['later'] = [$run['plan']['layers']];
                tourRunBackstageOpen($run);
            });
            $leg = apiTourState($cred + $auth)['run']['backstage']['leg'];
            $ok = apiTourModPick($cred + $auth + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => 'kotori']);
            $this->assertTrue($ok['success'], json_encode($ok['code'] ?? null));
            $this->assertSame(['kotori', 'kanan'], [$ok['run']['charm']['id'], $ok['run']['charm_can']['spare']['id']]);
        } finally {
            $level(0);
            $this->wipe($uid);
        }
    }

    public function testTheCharmCanBeChangedBetweenMaps(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;
        tcgTourCharmPut($uid, 'CCCCCCCCCCCC', ['bond' => ['kanan' => 60, 'kotori' => 60]]);
        tcgTourCharmPut($uid, 'DDDDDDDDDDDD', ['use' => ['kotori' => 8]]);

        // Backstage after the first map of a signed-in Tour carrying Kanan's charm.
        [$cred, $resp] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kanan']);
        $max = $resp['run']['stamina_max'];
        $this->tourPatchRun($cred, static function (array &$run): void {
            $run['charm_wins'] = ['kanan' => 2];
            $run['bond'] = ['umi' => 2];
            $run['stamina'] = $run['stamina_max'];
            $run['later'] = [$run['plan']['layers']];
            tourRunBackstageOpen($run);
        });
        $view = apiTourState($cred + $auth)['run'];
        $this->assertSame('mod', $view['stage']);
        $this->assertTrue($view['backstage']['charm_swap']);
        // Between maps the bond is only shown; it is added to the account when the Tour ends.
        $this->assertSame(['', 2], [$view['charms'], $view['bond']['umi']]);
        $this->assertArrayNotHasKey('umi', tcgTourCharmData($uid)['bond']);
        $leg = $view['backstage']['leg'];

        // A charm the account does not have is refused and nothing moves.
        $no = apiTourModPick($cred + $auth + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => 'umi']);
        $this->assertSame([false, 'charm_invalid'], [$no['success'], $no['code']]);
        $this->assertSame('mod', $this->tourRun($cred)['stage']);
        // Someone else holding the run's keys cannot change it either.
        $this->tourSignedOut();
        $no = apiTourModPick($cred + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => 'kotori']);
        $this->assertSame([false, 'charm_invalid'], [$no['success'], $no['code']]);
        $this->tourLogin(2);

        $ok = apiTourModPick($cred + $auth + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => 'kotori']);
        $this->assertTrue($ok['success'], json_encode($ok['code'] ?? null));
        $run = $ok['run'];
        $this->assertSame(['kotori', 2], [$run['charm']['id'], $run['charm']['lv']], 'at the level the account has reached');
        $this->assertSame($leg + 1, $run['leg']);
        // (Stage Lights, when the seed offers it here, gives one of its own.)
        $left = $max - 1 + (tourRunHasRelic($this->tourRun($cred), 'stage_lights') ? 1 : 0);
        $this->assertSame([$left, $left], [$run['stamina_max'], $run['stamina']], 'the Stamina the Diving Mask gave leaves with it');
        // A repeat of the same request changes nothing.
        $again = apiTourModPick($cred + $auth + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => 'kanan']);
        $this->assertTrue($again['success']);
        $this->assertSame('kotori', $again['run']['charm']['id']);

        // Wins count for the charm carried when they were made.
        if ($this->tourRun($cred)['stage'] === 'route') {
            $this->tourRoute($cred, $this->tourPickLane($this->tourRun($cred), ['sprint', 'head', 'elite']));
        }
        $this->tourPlayStop($cred, true);
        $stored = $this->tourRun($cred);
        $this->assertSame(['kanan' => 2, 'kotori' => 1], $stored['charm_wins']);
        $this->assertSame(['kanan' => 2, 'kotori' => 1], tourCharmRunDelta($stored)['use']);
        $end = apiTourAbandon($cred + $auth);
        $this->assertSame('saved', $end['run']['charms']);
        $this->assertSame(['kotori' => 9, 'kanan' => 2], tcgTourCharmData($uid)['use']);
        $this->assertGreaterThanOrEqual(2, tcgTourCharmData($uid)['bond']['umi']);

        // "No charm" is a choice too.
        $this->tourFreshIp();
        [$c2] = $this->tourNew(['deck' => 'muse', 'name' => 'Aki', 'charm' => 'kotori']);
        $this->tourPatchRun($c2, static function (array &$run): void {
            $run['later'] = [$run['plan']['layers']];
            tourRunBackstageOpen($run);
        });
        $leg = $this->tourRun($c2)['leg'];
        $none = apiTourModPick($c2 + $auth + ['leg' => $leg, 'card' => -1, 'choice' => 0, 'charm' => '']);
        $this->assertTrue($none['success']);
        $this->assertNull($none['run']['charm']);
        $this->wipe($uid);
    }

    public function testATourFromACodeEarnsNoBond(): void
    {
        [$uid] = $this->tourLogin(2);
        tcgEnsureUser($uid, ['username' => 'LocalDev2']);
        $this->wipe($uid);
        $auth = $this->tourActionExtra;
        [$cred] = $this->tourNew(['seed' => \tourSeedEncode(1, 'muse', 77), 'typed' => true, 'name' => 'Aki']);
        $this->tourPlayStop($cred, true);
        $this->assertSame([], $this->tourRun($cred)['bond']);
        $end = apiTourAbandon($cred + $auth);
        $this->assertSame('', $end['run']['charms']);
        $this->assertSame([], tcgTourCharmData($uid)['bond']);
    }
}
