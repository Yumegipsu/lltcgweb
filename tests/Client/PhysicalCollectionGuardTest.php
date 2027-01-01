<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/** Wiring guard for the profile's physical collection (client/js/physical-collection.js). */
final class PhysicalCollectionGuardTest extends TestCase
{
    private function read(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testModuleAndStylesAreLoadedBeforeTheProfileCode(): void
    {
        $h = $this->read('index.html');
        $this->assertMatchesRegularExpression('~<link rel="stylesheet" href="client/css/physical-collection\.css\?v=\d+">~', $h);
        $this->assertMatchesRegularExpression('~<script src="client/js/physical-collection\.js\?v=\d+"></script>~', $h);
        $this->assertLessThan(
            strpos($h, 'client/js/social.js?v='),
            strpos($h, 'client/js/physical-collection.js?v='),
            'the profile renderer needs TCGPhysical to exist'
        );
        // The feature lives in its module, not in the page shell.
        $this->assertStringNotContainsString('physical_add', $h);
        $this->assertStringNotContainsString('overlay-physical', $h);
    }

    public function testProfileRendersAndBindsTheSection(): void
    {
        $social = $this->read('client/js/social.js');
        $this->assertStringContainsString('global.TCGPhysical.profileSectionHtml(p, self)', $social);
        $this->assertStringContainsString('global.TCGPhysical.bindProfileSection(root, p)', $social);
    }

    public function testModuleUsesOnlyItsOwnServerActions(): void
    {
        $js = $this->read('client/js/physical-collection.js');
        preg_match_all("/accountPost\('([a-z_]+)'/", $js, $m);
        $actions = array_values(array_unique($m[1]));
        sort($actions);
        $this->assertSame(['physical_add', 'physical_get', 'physical_set', 'physical_set_many', 'physical_timeline'], $actions);
        $account = $this->read('account.php');
        foreach ($actions as $action) {
            $this->assertStringContainsString("case '" . $action . "':", $account, $action);
        }
        // Never reads or writes the in-game collection, so it cannot leak into deck building.
        foreach (['A.collection', 'collectionMap', 'refreshCollection', 'deck_save', "accountPost('collection'"] as $needle) {
            $this->assertStringNotContainsString($needle, preg_replace('~/\*.*?\*/~s', '', $js), $needle);
        }
        // Only the owner gets edit controls; a visitor's view is read-only.
        $this->assertStringContainsString("S.tab === 'add' && S.self", $js);
        $this->assertStringContainsString('edit: S.self && S.editing', $js);
        $this->assertMatchesRegularExpression('/async function setQty\(no, qty\) \{\s*if \(_busy \|\| !S \|\| !S\.self\) return;/', $js);
        $this->assertMatchesRegularExpression('/async function commitStaged\(\) \{\s*if \(_busy \|\| !S \|\| !S\.self/', $js);
        // Checklist: a visitor's boxes are disabled and ticks never save for them.
        $this->assertStringContainsString("\${S.self ? '' : 'disabled'}", $js);
        $this->assertMatchesRegularExpression('/function setSheetQty\(no, qty\) \{\s*if \(!S \|\| !S\.self\) return;/', $js);
        $this->assertStringContainsString("if (!st || !st.self || !st.pend.size) return;", $js);
        // Several copies of one card: a stepper and a number box on the checklist, in Cards edit mode and when adding.
        foreach (['data-phys-sheet-step="1"', 'data-phys-sheet-qty=', 'data-phys-qty-input=', 'data-phys-stage-qty='] as $control) {
            $this->assertStringContainsString($control, $js, $control);
        }
        $this->assertStringContainsString('next = Math.max(0, Math.min(S.maxQty, next));', $js);
        // Ticks are saved in batches the server accepts.
        $this->assertStringContainsString('const SAVE_BATCH = 100;', $js);
        $this->assertStringContainsString('const TCG_PHYSICAL_MAX_BATCH = 100;', $this->read('physical_collection.php'));
        // Another player with nothing recorded shows no section at all.
        $this->assertStringContainsString("if (!self && !(Number(physical.unique || 0) > 0)) return '';", $js);
    }

    /** Every start deck offers its random parallels, and the pool is exactly what the official box lists. */
    public function testEveryStarterDeckHasItsRandomPool(): void
    {
        $js = $this->read('client/js/physical-collection.js');
        $data = json_decode($this->read('cards.json'), true);
        $known = array_flip(array_column($data['cards'], 'card_no'));
        $start = strpos($js, 'const DECK_RANDOM_POOLS = {');
        $this->assertNotFalse($start);
        $block = substr($js, $start, strpos($js, "};", $start) - $start);
        $sizes = ['nijigasaki' => 12, 'muse' => 9, 'sunshine' => 9, 'liella' => 11, 'hasunosora' => 8, 'superstar_cheer' => 11, 'nijigasaki_cheer' => 11];
        $this->assertEqualsCanonicalizing(array_keys($data['starter_decks']), array_keys($sizes), 'a new start deck needs its random pool');
        foreach ($sizes as $id => $size) {
            $this->assertSame(1, preg_match('/^\s{4}' . $id . ': \[(.*?)\],?$(?=\s*(?:^\s{4}\w+:|\z))/ms', $block, $m), $id);
            $pool = [];
            if (preg_match("/\['([^']+)', (\d+), (\d+)\]/", $m[1], $run)) {
                for ($n = (int)$run[2]; $n <= (int)$run[3]; $n++) {
                    $pool[] = $run[1] . str_pad((string)$n, 3, '0', STR_PAD_LEFT) . '-P';
                }
            } else {
                preg_match_all("/'([^']+)'/", $m[1], $all);
                $pool = $all[1];
            }
            $this->assertCount($size, array_unique($pool), $id);
            foreach ($pool as $no) {
                $this->assertArrayHasKey($no, $known, $no);
                $this->assertNotContains($no, $data['starter_decks'][$id]['main_deck'], $no);
            }
        }
        $this->assertMatchesRegularExpression('/async function commitDeck\(\) \{\s*if \(_busy \|\| !S \|\| !S\.self/', $js);
    }

    public function testCardListViewGreysOutCardsNotOwned(): void
    {
        $js = (string)file_get_contents(dirname(__DIR__, 2) . '/client/js/physical-collection.js');
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/client/css/physical-collection.css');
        // A tab of its own, open to visitors too, grouped by set with a count per set.
        $this->assertStringContainsString("tabBtn('binder', tt('physical.tabBinder', 'Card list'))", $js);
        $this->assertStringContainsString("else if (S.tab === 'binder') tab = binderTabHtml();", $js);
        $this->assertStringContainsString('data-phys-set-head=', $js);
        // Owned tiles are marked; everything else in that view is greyed out.
        $this->assertStringContainsString("class=\"phys-tile\${qty > 0 ? ' is-owned' : ''}\" data-row=", $js);
        $this->assertMatchesRegularExpression('/\.phys-bind \.phys-tile:not\(\.is-owned\) \.phys-card img \{[^}]*grayscale/', $css);
        // Quantity controls there are for the owner in Edit mode only.
        $this->assertStringContainsString('const controls = S.self && S.editing ?', $js);
    }

    public function testEveryStringExistsInAllEightLocales(): void
    {
        $node = trim((string) @shell_exec('node -v 2>&1'));
        if (!str_starts_with($node, 'v')) {
            $this->markTestSkipped('node not available');
        }
        $script = tempnam(sys_get_temp_dir(), 'i18n') . '.js';
        file_put_contents($script, 'const fs=require("fs"),vm=require("vm");const c={};c.window=c;vm.createContext(c);'
            . 'vm.runInContext(fs.readFileSync(process.argv[2],"utf8"),c);const o={};'
            . 'for(const l of Object.keys(c.LLTCG_I18N.STRINGS))o[l]=c.LLTCG_I18N.STRINGS[l].physical||null;'
            . 'process.stdout.write(JSON.stringify(o));');
        $out = (string) shell_exec('node ' . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/i18n.js'));
        @unlink($script);
        $strings = json_decode($out, true);
        $this->assertIsArray($strings);
        $this->assertSame(['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'], array_keys($strings));

        $js = $this->read('client/js/physical-collection.js');
        preg_match_all("/tt\('physical\.([A-Za-z]+)'/", $js, $m);
        $used = array_values(array_unique($m[1]));
        $this->assertGreaterThan(20, count($used));
        $missing = [];
        foreach ($strings as $loc => $pack) {
            foreach ($used as $key) {
                if (!is_string($pack[$key] ?? null) || trim($pack[$key]) === '') {
                    $missing[] = "$loc: physical.$key";
                }
            }
        }
        $this->assertSame([], $missing, implode("\n", $missing));
        // Translated, not English copied into each pack, and placeholders survive translation.
        foreach (['ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'] as $loc) {
            foreach (['title', 'addCards', 'note', 'addedMany', 'owned', 'missing', 'colName', 'saved'] as $key) {
                $this->assertNotSame($strings['en'][$key], $strings[$loc][$key], "$loc $key");
            }
            foreach ($strings['en'] as $key => $en) {
                preg_match_all('/\{\w+\}/', $en, $want);
                foreach ($want[0] as $ph) {
                    $this->assertStringContainsString($ph, $strings[$loc][$key], "$loc $key $ph");
                }
            }
        }
        // No unused keys left behind.
        $this->assertSame([], array_values(array_diff(array_keys($strings['en']), $used)));
    }
}
