<?php

declare(strict_types=1);

namespace LLTCG\Tests\Client;

use PHPUnit\Framework\TestCase;

/**
 * Text guards for the Live Tour client (client/js/tour-mode.js and its mounts): the things that
 * break quietly when one side of a twin is edited without the other.
 */
final class TourModeGuardTest extends TestCase
{
    private const ACTIONS = ['tour_new', 'tour_state', 'tour_match_start', 'tour_draft_pick', 'tour_forfeit_stop', 'tour_abandon',
        'tour_route_pick', 'tour_shop_buy', 'tour_shop_leave', 'tour_meta', 'tour_archive', 'tour_mod_pick', 'tour_mod_reroll', 'tour_stop_act', 'tour_item_use'];
    /** Members of the text families that are looked up by a value the server sends. */
    /** Every idol with a charm (src/Game/Tour/TourCharms.php). */
    private const CHARMS = ['honoka', 'eli', 'kotori', 'umi', 'rin', 'maki', 'nozomi', 'hanayo', 'nico', 'chika', 'riko', 'kanan', 'dia', 'you', 'yoshiko', 'hanamaru', 'mari', 'ruby', 'ayumu', 'kasumi', 'shizuku', 'karin', 'ai', 'kanata', 'setsuna', 'emma', 'rina', 'shioriko', 'mia', 'lanzhu', 'kanon', 'keke', 'chisato', 'sumire', 'ren', 'kinako', 'mei', 'shiki', 'natsumi', 'margarete', 'tomari', 'kaho', 'sayaka', 'rurino', 'kozue', 'tsuzuri', 'megumi', 'ginko', 'kosuzu', 'hime', 'ceras', 'izumi', 'tsubasa', 'anju', 'erena', 'sarah', 'leah', 'mao', 'yuna'];

    private const SERVER_VALUES = [
        'venue' => ['street', 'livehouse', 'hall', 'arena', 'stadium', 'dome', 'encore', 'shop', 'rest', 'gacha', 'workshop', 'studio', 'event'],
        'charmName' => self::CHARMS, 'charmDesc' => self::CHARMS, 'idol' => self::CHARMS,
        'charmL2' => ['nozomi', 'hanayo', 'chika', 'ruby', 'shizuku', 'shioriko', 'kanon', 'keke', 'ren', 'mei', 'margarete', 'ginko', 'kosuzu', 'erena'],
        'charmL3' => ['honoka', 'kotori', 'riko', 'hanamaru', 'mari', 'kanata', 'mia', 'lanzhu', 'kanon', 'keke', 'mei', 'ginko', 'erena', 'leah'],
        'charmSub' => ['blade', 'cost', 'costBig', 'hand', 'energy', 'medals', 'bladeBig', 'handBig'],
        'charmNote' => ['medals', 'stamina', 'grow', 'close', 'encore', 'double', 'revive', 'retry', 'skip'],
        'kind' => ['sprint', 'head', 'encore', 'boss', 'shop', 'rest', 'elite', 'gacha', 'workshop', 'studio', 'event', 'hidden'],
        'stakes' => ['sprint', 'head', 'encore', 'boss', 'bossEven', 'bossRetry', 'bossNoRetry', 'elite'],
        'tier' => ['common', 'rare', 'top'],
        'eventTitle' => ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'],
        'eventText' => ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'],
        'eventA' => ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'],
        'eventB' => ['fan_letter', 'overtime', 'vendor', 'wager', 'clearout', 'promoter', 'charm'],
        'toolName' => ['stage_fright', 'power_cut', 'late_arrival'],
        'toolDesc' => ['stage_fright', 'power_cut', 'late_arrival'],
        'relicName' => ['fan_club', 'backstage_pass', 'second_wind', 'cheer_squad', 'heckler', 'stage_lights', 'lucky_coin'],
        'relicDesc' => ['fan_club', 'backstage_pass', 'second_wind', 'cheer_squad', 'heckler', 'stage_lights', 'lucky_coin'],
        'curseName' => ['sore_throat', 'debt', 'stage_nerves', 'short_pay'],
        'curseDesc' => ['sore_throat', 'debt', 'stage_nerves', 'short_pay'],
        'spotName' => ['cpu_up', 'low_stamina', 'no_retry', 'pricey', 'no_reroll', 'strong_opp', 'early_lives'],
        'spotDesc' => ['cpu_up', 'low_stamina', 'no_retry', 'pricey', 'no_reroll', 'strong_opp', 'early_lives'],
        'ruleName' => ['full_charge', 'double_time', 'fan_rush', 'opening_sale', 'big_stage', 'loud_crowd', 'full_hands'],
        'ruleDesc' => ['full_charge', 'double_time', 'fan_rush', 'opening_sale', 'big_stage', 'loud_crowd', 'full_hands'],
        'difficulty' => ['easy', 'normal', 'hard'],
        'deckBonus' => ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'],
        'mod' => ['blade', 'heart', 'discount', 'score', 'easier', 'skill'],
        'color' => ['pink', 'red', 'yellow', 'green', 'blue', 'purple', 'any'],
        'upgradeName' => ['opening_act', 'extra_energy', 'big_hand', 'second_look', 'rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set', 'trainee', 'souvenir', 'scout', 'polish'],
        'upgradeDesc' => ['opening_act', 'extra_energy', 'big_hand', 'second_look', 'rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set', 'trainee', 'souvenir', 'scout', 'polish'],
        'upgradeEffect' => ['rehearsal', 'stamina', 'advance', 'fan_mail', 'loose_change', 'encore_tips', 'collector', 'warmup1', 'warmup2', 'warmup3', 'charm_pocket', 'reroll_token', 'reroll_deal', 'matching_set1', 'matching_set2', 'matching_set3', 'trainee', 'souvenir', 'scout', 'polish'],
    ];
    private const LOCALES = ['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'];
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const WEIGHTS_RE = '/\[\s*3\s*,\s*5\s*,\s*7\s*,\s*11\s*,\s*13\s*,\s*17\s*,\s*19\s*\]/';
    private const STARTERS_RE = '/\[\s*[\'"]muse[\'"]\s*,\s*[\'"]sunshine[\'"]\s*,\s*[\'"]nijigasaki[\'"]\s*,\s*[\'"]liella[\'"]\s*,'
        . '\s*[\'"]hasunosora[\'"]\s*,\s*[\'"]nijigasaki_cheer[\'"]\s*,\s*[\'"]superstar_cheer[\'"]\s*\]/';

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function read(string $rel): string
    {
        $path = $this->root() . '/' . $rel;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function module(): string
    {
        return $this->read('client/js/tour-mode.js');
    }

    /** @return array<string, mixed> */
    private function pack(string $locale): array
    {
        $data = json_decode($this->read('tour_' . $locale . '.json'), true);
        $this->assertIsArray($data, 'tour_' . $locale . '.json must be a JSON object');

        return $data;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed> dotted path => leaf value
     */
    private function leaves(array $node, string $prefix = ''): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $out += $this->leaves($value, $prefix . $key . '.');
            } else {
                $out[$prefix . $key] = $value;
            }
        }

        return $out;
    }

    /** The body of a top-level `function name(...) { ... }` in index.html, up to the next top-level function. */
    private function functionBody(string $src, string $name): string
    {
        $start = strpos($src, "\nfunction " . $name . '(');
        $this->assertNotFalse($start, $name . ' not found in index.html');
        $next = preg_match('/\n(?:async )?function \w+\(/', $src, $m, PREG_OFFSET_CAPTURE, $start + 10) ? $m[0][1] : strlen($src);

        return substr($src, $start, $next - $start);
    }

    public function testSeedAlphabetWeightsAndDeckOrderMatchTheServer(): void
    {
        $js = $this->module();
        $this->assertStringContainsString("'" . self::ALPHABET . "'", $js, 'code alphabet');
        $this->assertMatchesRegularExpression(self::WEIGHTS_RE, $js, 'checksum weights');
        $this->assertMatchesRegularExpression(self::STARTERS_RE, $js, 'deck order');
        // The helpers are evaluated on their own by scripts/test_tour_seed.mjs: the markers must stay.
        $this->assertMatchesRegularExpression('~// <tour-seed-helpers>.*function seedNormalize\(.*function seedCheck\(.*function seedFormat\(.*// </tour-seed-helpers>~s', $js);

        $php = $this->read('src/Game/Tour/TourSeed.php');
        $this->assertStringContainsString("'" . self::ALPHABET . "'", $php, 'server alphabet differs from the client');
        $this->assertMatchesRegularExpression(self::WEIGHTS_RE, $php, 'server weights differ from the client');
        $this->assertMatchesRegularExpression(self::STARTERS_RE, $php, 'server deck order differs from the client');
    }

    public function testTheRunSecretIsNeverSentAsToken(): void
    {
        // apiPost fills an empty body key "token" with the login: a Tour call that used that name would
        // send the login as the run secret (or the run secret as a login).
        $js = $this->module();
        $this->assertSame(0, preg_match('/(?<![\w.$])token\s*:/', $js), 'no object key named token');
        $this->assertSame(0, preg_match('/[\'"]token[\'"]/', $js), 'no quoted key named token');
        $this->assertSame(0, preg_match('/\b(?:payload|body|data|params)\.token\b/', $js), 'no body.token assignment');
        $this->assertStringContainsString('payload.run_token = pointer.run_token', $js);
        $this->assertStringContainsString('payload.run_id = pointer.run_id', $js);
        // The Upgrades call is about the login, not a run: it carries the upgrade to buy and nothing else.
        $this->assertStringContainsString("global.apiPost('tour_meta', buy ? { buy: buy } : {}, { silent: true })", $js);
    }

    public function testNoRunStateIsKeptOnTheMatchGlobals(): void
    {
        // G is wiped between matches; a run kept there would be lost at the first stop.
        $js = $this->module();
        $this->assertSame(0, preg_match('/\bg0?\.(?:tour\w*|run\w*)\s*=[^=]/i', $js), 'nothing Tour-related is written to G');
        $this->assertSame(0, preg_match('/\bglobal\.G\.\w+\s*=[^=]/', $js));
    }

    public function testEveryTourActionIsRoutedToTheMatchHost(): void
    {
        $api = $this->read('client/js/api-client.js');
        $this->assertSame(1, preg_match('/MATCHMAKE_GAME\s*=\s*\{(.*?)\};/s', $api, $m), 'MATCHMAKE_GAME map not found');
        foreach (self::ACTIONS as $action) {
            $this->assertMatchesRegularExpression('/\b' . $action . '\s*:\s*1\b/', $m[1], $action . ' missing from MATCHMAKE_GAME');
        }
        $js = $this->module();
        foreach (self::ACTIONS as $action) {
            $this->assertStringContainsString("'" . $action . "'", $js, 'the module never calls ' . $action);
        }
        // The server routes all ten, and every one of them is rate limited (four buckets: giving up a
        // stop, ending a run, a route choice, the shop and the Upgrades screen share the draft bucket).
        $server = $this->read('api.php');
        foreach (self::ACTIONS as $action) {
            $this->assertStringContainsString("'" . $action . "' => true", $server, 'api.php does not list ' . $action . ' as a known action');
            $this->assertStringContainsString("case '" . $action . "':", $server, 'api.php does not route ' . $action);
        }
        $limits = $this->read('config/rate_limit.php');
        preg_match_all('/case \'(tour_\w+)\':/', $limits, $buckets);
        $this->assertSame(['tour_new', 'tour_state', 'tour_match_start', 'tour_draft_pick'], $buckets[1], 'the Tour buckets of config/rate_limit.php');
        $tourApi = $this->read('src/Game/Tour/TourApi.php');
        preg_match_all('/tcgRateLimitForAction\(\'(tour_\w+)\', \$body\)/', $tourApi, $limited);
        $this->assertSame(9, count($limited[1]), 'every Tour action checks its rate limit');
        $this->assertSame([], array_values(array_diff($limited[1], $buckets[1])), 'a Tour action asks for a bucket config/rate_limit.php does not have');
        // Seven functions check a limit themselves; the route choice and the two shop actions do it
        // through their shared step helper.
        $limitOf = [
            'apiTourNew' => 'tour_new', 'apiTourState' => 'tour_state', 'apiTourMatchStart' => 'tour_match_start',
            'apiTourDraftPick' => 'tour_draft_pick', 'apiTourForfeitStop' => 'tour_draft_pick', 'apiTourAbandon' => 'tour_draft_pick',
            'tourApiStep' => 'tour_draft_pick', 'apiTourMeta' => 'tour_draft_pick', 'apiTourArchive' => 'tour_draft_pick',
        ];
        foreach ($limitOf as $fn => $bucket) {
            $this->assertMatchesRegularExpression('/\bfunction ' . $fn . '\([^{]*\{\s*tcgRateLimitForAction\(\'' . $bucket . '\', \$body\);/', $tourApi, $fn . ' must start with its rate limit (' . $bucket . ')');
        }
        foreach (['apiTourRoutePick', 'apiTourShopBuy', 'apiTourShopLeave', 'apiTourModPick', 'apiTourModReroll'] as $fn) {
            $this->assertSame(1, preg_match('/\bfunction ' . $fn . '\(array \$body\): array \{(.*?)\R\}/s', $tourApi, $fm), $fn . ' not found in TourApi.php');
            $this->assertMatchesRegularExpression('/\btourApiStep\(\$body,/', $fm[1], $fn . ' must go through tourApiStep (which checks the rate limit)');
        }
    }

    public function testShowWinAsksTheTourAfterItsOwnStaleRoomGuards(): void
    {
        $body = $this->functionBody($this->read('index.html'), 'showWin');
        $hook = strpos($body, 'window.TourMode?.onMatchFinished?.(s, opts)');
        $this->assertNotFalse($hook, 'showWin must hand a finished Tour stop to TourMode');
        $this->assertSame(1, substr_count($body, 'TourMode'), 'one hook only');
        $this->assertStringContainsString('opts.expectRoomId', $body);
        foreach (['session epoch changed', 'room changed', 'finished payload room mismatch', 'no active room session'] as $guard) {
            $at = strpos($body, $guard);
            $this->assertNotFalse($at, 'guard "' . $guard . '" not found in showWin');
            $this->assertLessThan($hook, $at, 'the Tour hook must come after the "' . $guard . '" guard');
        }
        $first = strpos($body, 'dismissAllGameplayOverlays');
        $this->assertNotFalse($first);
        $this->assertLessThan($first, $hook, 'the Tour hook must come before showWin starts changing the screen');
    }

    public function testIndexMountsAreThinAndComplete(): void
    {
        $html = $this->read('index.html');
        foreach (['id="screen-tour"', 'id="tour-root"', 'id="overlay-tour-result"', 'id="tour-match-pill"', 'id="btn-hub-tour"', 'id="btn-auth-tour"'] as $mount) {
            $this->assertSame(1, substr_count($html, $mount), $mount . ' must appear exactly once');
        }
        $this->assertMatchesRegularExpression('~<link rel="stylesheet" href="client/css/tour-mode\.css\?v=\d+">~', $html);
        $this->assertMatchesRegularExpression('~<script src="client/js/tutorial-lessons\.js\?v=\d+"></script>\s*<script src="client/js/tour-mode\.js\?v=\d+"></script>~', $html, 'tour-mode.js loads right after tutorial-lessons.js');
        // The Tour is open to everyone: both menu tiles show, for guests and signed-in players.
        foreach (['btn-hub-tour', 'btn-auth-tour'] as $id) {
            $this->assertSame(1, preg_match('~<button class="([^"]*)" id="' . $id . '"([^>]*)>(.*?)</button>~s', $html, $m), $id . ' markup');
            $this->assertStringNotContainsString('tcg-debug-only', $m[1], $id . ' must not show under ?debug');
            $this->assertDoesNotMatchRegularExpression('/\\shidden\\b/', $m[2], $id . ' must show on the menu');
            $m[2] = $m[3];
            $this->assertStringContainsString('data-i18n="hub.liveTour.title"', $m[2]);
            $this->assertStringContainsString('data-i18n="hub.liveTour.sub"', $m[2]);
        }
        $this->assertStringNotContainsString('btn-admin-tour', $html, 'the Admin screen no longer needs its own Tour entry');
        $this->assertSame(2, substr_count($html, '<span class="llc-menu-item-sub" data-i18n="hub.liveTour.sub">Experimental single-player mode</span>'));
        // The how-it-works list says what does and does not reach the main game.
        $this->assertStringContainsString("esc(tx(['home', 'how8']))", $this->module());
        $this->assertStringContainsString('The Coins you earn and the rewards of Live Tour missions reach the main game.', $this->read('tour_en.json'));
        $this->assertStringContainsString('#btn-hub-tour[hidden],#btn-auth-tour[hidden]{display:none!important}', $this->read('client/css/tour-mode.css'), 'the hidden attribute alone loses to .llc-menu-item{display:flex}');
        // Nothing un-hides the tiles.
        $this->assertSame(0, preg_match('/btn-(?:hub|auth)-tour[^\\n]*\\.hidden\\s*=|removeAttribute\\(\'hidden\'\\)/', $this->module()), 'tour-mode.js must not un-hide the menu tiles');
        // No Tour logic inline: the page only names the module in the showWin hook.
        $this->assertSame(1, substr_count($html, 'TourMode'), 'index.html may mention TourMode once (the showWin hook)');
    }

    public function testEnglishPackIsCompleteForTheModule(): void
    {
        $leaves = $this->leaves($this->pack('en'));
        $this->assertNotEmpty($leaves);
        foreach ($leaves as $path => $value) {
            $this->assertIsString($value, $path . ' must be a string');
            $this->assertNotSame('', trim($value), $path . ' must not be empty');
        }

        // The idol charm screens are part of the module's text too (client/js/tour-charms.js).
        $js = $this->module() . "\n" . file_get_contents(dirname(__DIR__, 2) . '/client/js/tour-charms.js');
        $this->assertGreaterThan(50, preg_match_all('/\btx\(\[([^\]]*)\]/', $js, $calls));
        $used = [];
        $families = [];
        foreach ($calls[1] as $args) {
            $parts = array_map('trim', explode(',', $args));
            $literal = [];
            foreach ($parts as $part) {
                if (preg_match('/^\'([A-Za-z0-9_]+)\'$/', $part, $pm)) {
                    $literal[] = $pm[1];
                } else {
                    $literal = null;
                    break;
                }
            }
            if ($literal !== null) {
                $used[implode('.', $literal)] = true;
                continue;
            }
            // A looked-up member: only the last part may vary, and only in a known family.
            $this->assertSame(1, preg_match('/^\'([A-Za-z0-9_]+)\'$/', $parts[0], $pm), 'unreadable key path: tx([' . $args . '])');
            $this->assertCount(2, $parts, 'unreadable key path: tx([' . $args . '])');
            $families[$pm[1]] = true;
        }
        foreach (array_keys($used) as $path) {
            $this->assertArrayHasKey($path, $leaves, 'tour-mode.js shows "' . $path . '" but tour_en.json has no such key');
        }
        ksort($families);
        $this->assertSame(['charmDesc', 'charmL2', 'charmL3', 'charmName', 'charmNote', 'charmSub', 'color', 'curseDesc', 'curseName', 'deckBonus', 'difficulty', 'eventA', 'eventB', 'eventText', 'eventTitle', 'idol', 'kind', 'mod', 'relicDesc', 'relicName', 'ruleDesc', 'ruleName', 'spotDesc', 'spotName', 'stakes', 'tier', 'toolDesc', 'toolName', 'upgradeDesc', 'upgradeEffect', 'upgradeName', 'venue'], array_keys($families), 'key families looked up by a server value');
        $expected = array_keys(self::SERVER_VALUES);
        sort($expected);
        $this->assertSame($expected, array_keys($families), 'SERVER_VALUES lists every family looked up by a server value');

        // Every member a server value can select must exist, and a family holds nothing else (a member
        // no value selects would never be shown).
        foreach (self::SERVER_VALUES as $family => $members) {
            foreach ($members as $member) {
                $this->assertArrayHasKey($family . '.' . $member, $leaves, 'tour_en.json has no ' . $family . '.' . $member);
            }
            $have = [];
            foreach (array_keys($leaves) as $path) {
                if (strpos($path, $family . '.') === 0) {
                    $have[] = substr($path, strlen($family) + 1);
                }
            }
            $this->assertSame([], array_values(array_diff($have, $members)), 'tour_en.json has ' . $family . ' entries no server value selects');
        }

        // No key that nothing shows.
        foreach (array_keys($leaves) as $path) {
            $family = strstr($path, '.', true);
            $this->assertTrue(isset($used[$path]) || isset($families[$family]), 'tour_en.json key "' . $path . '" is not used by tour-mode.js');
        }
    }

    public function testEveryLocalePackHasTheEnglishKeySet(): void
    {
        $english = $this->leaves($this->pack('en'));
        $this->assertCount(8, self::LOCALES);
        foreach (self::LOCALES as $locale) {
            if ($locale === 'en') {
                continue;
            }
            // All eight packs are required: a missing file or key would show English in that language.
            $leaves = $this->leaves($this->pack($locale));
            $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($leaves))), 'tour_' . $locale . '.json is missing keys');
            $this->assertSame([], array_values(array_diff(array_keys($leaves), array_keys($english))), 'tour_' . $locale . '.json has keys English does not');
            $this->assertSame(array_keys($english), array_keys($leaves), 'tour_' . $locale . '.json lists its keys in another order than English');
            foreach ($leaves as $path => $value) {
                $this->assertIsString($value, $locale . ':' . $path);
                $this->assertNotSame('', trim($value), $locale . ':' . $path . ' must not be empty');
                // The same {placeholders} as English, or the sentence loses a number or a name.
                preg_match_all('/\{\w+\}/', (string) $english[$path], $want);
                preg_match_all('/\{\w+\}/', $value, $got);
                sort($want[0]);
                sort($got[0]);
                $this->assertSame($want[0], $got[0], $locale . ':' . $path . ' placeholders');
            }
        }
    }

    public function testEveryPermanentUpgradeHasItemArt(): void
    {
        $this->assertSame(1, preg_match('/const TOUR_META_UPGRADES\s*=\s*\[(.*?)\n\];/s', $this->read('src/Game/Tour/TourMeta.php'), $m), 'the upgrade list');
        preg_match_all("/^\s*'(\w+)'\s*=>/m", $m[1], $ids);
        $this->assertGreaterThanOrEqual(14, count($ids[1]));
        $this->assertSame(1, preg_match('/const ITEM_ICONS = \{(.*?)\};/s', $this->module(), $icons));
        foreach ($ids[1] as $id) {
            $this->assertMatchesRegularExpression('/\b' . $id . ': 1\b/', $icons[1], $id);
            $size = getimagesize($this->root() . '/assets/ui/tour/item-' . $id . '.png');
            $this->assertSame([128, 128], [$size[0] ?? 0, $size[1] ?? 0], $id);
        }
    }

    public function testTheStopNamesAreTranslated(): void
    {
        $en = $this->pack('en')['venue'];
        $sameWord = ['es' => ['encore', 'arena'], 'pt' => ['arena'], 'fr' => ['arena', 'event']];
        foreach (['ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'] as $loc) {
            $same = array_keys(array_intersect_assoc($this->pack($loc)['venue'], $en));
            $this->assertSame([], array_values(array_diff($same, $sameWord[$loc] ?? [])), $loc . ' shows English stop names');
        }
    }

    public function testTheMapGuideExplainsEveryKindOfStop(): void
    {
        $js = str_replace("\r", '', $this->module());
        preg_match('/const GUIDE_KINDS = (.*);/', $js, $guide);
        preg_match('/const KIND_ICONS = \{(.*?)\n  \};/s', $js, $icons);
        preg_match_all('/^    (\w+): /m', $icons[1] ?? '', $kinds);
        $this->assertGreaterThanOrEqual(12, count($kinds[1]));
        foreach (array_diff($kinds[1], ['hidden']) as $kind) {
            $this->assertStringContainsString("'" . $kind . "'", $guide[1] ?? '', $kind);
        }
        // Matches go by the names the map gives them: the venues of the rows each kind can stand in.
        require_once $this->root() . '/src/Game/Tour/TourPlan.php';
        $venues = [];
        for ($map = 0; $map < TOUR_MAPS; $map++) {
            foreach (tourPlanMapLayers($map) as $row) {
                foreach ($row['fixed'] ?? array_keys($row['types']) as $kind) {
                    if (tourPlanIsMatchKind($kind) && $kind !== 'encore') {
                        $venues[$kind][$row['venue']] = true;
                    }
                }
            }
        }
        foreach ($venues as $kind => $names) {
            $this->assertStringContainsString($kind . ": ['" . implode("', '", array_keys($names)) . "']", $js, 'names of ' . $kind);
        }
        // From the Live Tour menu and from the map.
        $this->assertSame(3, substr_count($js, 'guideBtnHtml()'));
        $this->assertStringContainsString("case 'guide': openSheet('guide'); break;", $js);
        foreach (['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'] as $loc) {
            $pack = json_decode($this->read('tour_' . $loc . '.json'), true);
            foreach (['title', 'open', 'matches', 'matchesSub', 'venues', 'others', 'elite', 'encore', 'boss', 'bossLater'] as $key) {
                $this->assertNotSame('', trim((string) ($pack['guide'][$key] ?? '')), $loc . ' ' . $key);
            }
        }
    }

    public function testTheClientContractCheckAndItsFixturesAreInPlace(): void
    {
        // scripts/test_tour_client_contract.mjs runs the module against real server answers.
        $script = $this->read('scripts/test_tour_client_contract.mjs');
        $this->assertStringContainsString('client/js/tour-mode.js', $script);
        $fixtures = glob($this->root() . '/tests/fixtures/tour/*.json') ?: [];
        $this->assertGreaterThanOrEqual(60, count($fixtures), 'write the fixtures with scripts/make_tour_fixtures.php');
        // The answers of the map, the shop and the Upgrades screen.
        foreach (['tour_state_route', 'tour_route_pick', 'tour_route_pick_rest', 'fail_route_invalid', 'tour_state_shop', 'tour_shop_buy_card',
            'tour_shop_buy_perk', 'tour_shop_buy_stamina', 'tour_shop_leave', 'fail_item_invalid', 'fail_medals_short', 'tour_meta', 'tour_meta_buy',
            'fail_upgrade_maxed', 'fail_sign_in_required'] as $name) {
            $this->assertFileExists($this->root() . '/tests/fixtures/tour/' . $name . '.json');
            $this->assertStringContainsString("'" . $name . "'", $script, 'the contract check does not use ' . $name);
        }
        foreach (self::ACTIONS as $action) {
            $this->assertStringContainsString("'" . $action . "'", $script, 'the contract check does not know ' . $action);
        }
        // The module loads its text from tour_<locale>.json next to the page.
        $this->assertMatchesRegularExpression('/tour_[\'"]\s*\+\s*\w+\s*\+\s*[\'"]\.json/', $this->module(), 'the pack file name the module asks for');
    }
}
