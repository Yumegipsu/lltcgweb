<?php
/**
 * Live Tour — idol charms.
 *
 * Every idol has one charm. An account earns "bond" with an idol by winning Lives in Tour matches
 * while she is on its Stage (the rival groups, who are in no Tour deck, by feats with the deck of
 * the group they rival). Enough bond unlocks her charm for good. One unlocked charm can be taken
 * along when a Tour starts; winning matches with it raises its level (1 to 3).
 *
 * This file is pure data and arithmetic: both hosts load it. The account host keeps what an
 * account has earned (tour_payout.php, table tcg_tour_charms); the match host applies the charm
 * of a run (TourRun.php, TourMatchSetup.php, TourCharmMatch.php) and reports what the run earned
 * when it ends, whatever its result.
 *
 * Run document fields:
 *   charm      null | {id, lv}                the charm taken along
 *   charm_st   {used: {map: n}, ...}          per-charm counters of this run
 *   bond       {idol: Lives won with her on Stage}
 *   charms     '' | 'pending' | 'saved'       whether the run's bond is still to be delivered
 *   charm_news null | {bond, unlocked, level} what the delivery changed, for the end screen
 *
 * A charm row: g (group), jp (the name on her cards, without spaces), by (how bond is earned:
 * "stage", or "boss" | "elite" | "match" wins with the deck of group "deck"), need (bond that
 * unlocks it), p (numbers per level, index 0 = level 1).
 */

/** Matches won with a charm equipped that make it level 1, 2 and 3. */
const TOUR_CHARM_LV_NEED = [0, 8, 24];
/** Most bond one run can add to one idol. */
const TOUR_CHARM_RUN_BOND_CAP = 60;
/** Run ids an account remembers, so a run's bond is added once. */
const TOUR_CHARM_RUNS_KEPT = 80;

const TOUR_CHARMS = [
    // ── μ's ──
    'honoka' => ['g' => 'muse', 'jp' => '高坂穂乃果', 'by' => 'stage', 'need' => 12, 'p' => ['cards' => [1, 2, 2], 'stage' => [0, 0, 1]]],
    'eli' => ['g' => 'muse', 'jp' => '絢瀬絵里', 'by' => 'stage', 'need' => 12, 'p' => ['medals' => [15, 20, 25]]],
    'kotori' => ['g' => 'muse', 'jp' => '南ことり', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [30, 40, 50], 'more' => [0, 0, 1]]],
    'umi' => ['g' => 'muse', 'jp' => '園田海未', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 2, 3]], 'active' => 'slot_opp'],
    'rin' => ['g' => 'muse', 'jp' => '星空凛', 'by' => 'stage', 'need' => 12, 'p' => ['turn' => [7, 8, 8], 'medals' => [10, 15, 20]]],
    'maki' => ['g' => 'muse', 'jp' => '西木野真姫', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'nozomi' => ['g' => 'muse', 'jp' => '東條希', 'by' => 'stage', 'need' => 12, 'p' => ['extra' => [0, 1, 1], 'match_uses' => [1, 1, 2]], 'active' => 'none'],
    'hanayo' => ['g' => 'muse', 'jp' => '小泉花陽', 'by' => 'stage', 'need' => 12, 'p' => ['medals' => [15, 25, 35], 'over' => [0, 1, 1]]],
    'nico' => ['g' => 'muse', 'jp' => '矢澤にこ', 'by' => 'stage', 'need' => 12, 'p' => ['per' => [2, 3, 4], 'cap' => [16, 24, 32], 'cut' => [30, 25, 20]]],
    // ── Aqours ──
    'chika' => ['g' => 'aqours', 'jp' => '高海千歌', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 1, 2], 'top' => [0, 1, 1]]],
    'riko' => ['g' => 'aqours', 'jp' => '桜内梨子', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [25, 35, 50], 'free' => [0, 0, 1]]],
    'kanan' => ['g' => 'aqours', 'jp' => '松浦果南', 'by' => 'stage', 'need' => 12, 'p' => ['cut' => [25, 15, 5]]],
    'dia' => ['g' => 'aqours', 'jp' => '黒澤ダイヤ', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [2, 4, 8]]],
    'you' => ['g' => 'aqours', 'jp' => '渡辺曜', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 2, 3]]],
    'yoshiko' => ['g' => 'aqours', 'jp' => '津島善子', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [30, 40, 50]]],
    'hanamaru' => ['g' => 'aqours', 'jp' => '国木田花丸', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 2], 'more' => [0, 0, 1]]],
    'mari' => ['g' => 'aqours', 'jp' => '小原鞠莉', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [20, 25, 30], 'free' => [0, 0, 1]]],
    'ruby' => ['g' => 'aqours', 'jp' => '黒澤ルビィ', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 1, 2], 'medals' => [0, 15, 15]]],
    // ── Nijigasaki ──
    'ayumu' => ['g' => 'niji', 'jp' => '上原歩夢', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [2, 3, 4]]],
    'kasumi' => ['g' => 'niji', 'jp' => '中須かすみ', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'shizuku' => ['g' => 'niji', 'jp' => '桜坂しずく', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 1, 2], 'blade' => [0, 1, 1]], 'active' => 'slot_both'],
    'karin' => ['g' => 'niji', 'jp' => '朝香果林', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [10, 15, 20]]],
    'ai' => ['g' => 'niji', 'jp' => '宮下愛', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'kanata' => ['g' => 'niji', 'jp' => '近江彼方', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 1, 1], 'pct' => [0, 50, 100], 'draft' => [0, 0, 1]]],
    'setsuna' => ['g' => 'niji', 'jp' => '優木せつ菜', 'by' => 'stage', 'need' => 12, 'p' => ['cost' => [9, 4, 1]]],
    'emma' => ['g' => 'niji', 'jp' => 'エマ・ヴェルデ', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [4, 3, 2]]],
    'rina' => ['g' => 'niji', 'jp' => '天王寺璃奈', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3], 'pct' => [50, 50, 100]]],
    'shioriko' => ['g' => 'niji', 'jp' => '三船栞子', 'by' => 'stage', 'need' => 12, 'p' => ['members' => [0, 1, 2]]],
    'mia' => ['g' => 'niji', 'jp' => 'ミア・テイラー', 'by' => 'stage', 'need' => 12, 'p' => ['cost' => [13, 11, 11], 'big' => [0, 0, 1]]],
    'lanzhu' => ['g' => 'niji', 'jp' => '鐘嵐珠', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [50, 100, 100], 'relic' => [0, 0, 1]]],
    // ── Liella! ──
    'kanon' => ['g' => 'liella', 'jp' => '澁谷かのん', 'by' => 'stage', 'need' => 12, 'p' => ['maps' => [0, 1, 1], 'bag' => [0, 0, 1]]],
    'keke' => ['g' => 'liella', 'jp' => '唐可可', 'by' => 'stage', 'need' => 12, 'p' => ['blade' => [0, 1, 1], 'guest' => [0, 0, 50]]],
    'chisato' => ['g' => 'liella', 'jp' => '嵐千砂都', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [50, 75, 100]]],
    'sumire' => ['g' => 'liella', 'jp' => '平安名すみれ', 'by' => 'stage', 'need' => 12, 'p' => ['cost' => [4, 7, 9]]],
    'ren' => ['g' => 'liella', 'jp' => '葉月恋', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 1, 2], 'medals' => [0, 20, 20]]],
    'kinako' => ['g' => 'liella', 'jp' => '桜小路きな子', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'mei' => ['g' => 'liella', 'jp' => '米女メイ', 'by' => 'stage', 'need' => 12, 'p' => ['reach' => [1, 2, 3]]],
    'shiki' => ['g' => 'liella', 'jp' => '若菜四季', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'natsumi' => ['g' => 'liella', 'jp' => '鬼塚夏美', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [15, 20, 25], 'cap' => [30, 45, 60]]],
    'margarete' => ['g' => 'liella', 'jp' => 'ウィーン・マルガレーテ', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [50, 75, 100], 'stamina' => [0, 1, 1]]],
    'tomari' => ['g' => 'liella', 'jp' => '鬼塚冬毬', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [8, 12, 16]]],
    // ── Hasunosora ──
    'kaho' => ['g' => 'hasu', 'jp' => '日野下花帆', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [3, 2, 1]]],
    'sayaka' => ['g' => 'hasu', 'jp' => '村野さやか', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [2, 3, 4], 'uses' => [1, 1, 2]], 'active' => 'none'],
    'rurino' => ['g' => 'hasu', 'jp' => '大沢瑠璃乃', 'by' => 'stage', 'need' => 12, 'p' => ['a' => [2, 2, 3], 'b' => [1, 2, 2], 'c' => [0, 1, 1]]],
    'kozue' => ['g' => 'hasu', 'jp' => '乙宗梢', 'by' => 'stage', 'need' => 6, 'p' => ['medals' => [30, 45, 60]]],
    'tsuzuri' => ['g' => 'hasu', 'jp' => '夕霧綴理', 'by' => 'stage', 'need' => 6, 'p' => ['n' => [2, 3, 5]]],
    'megumi' => ['g' => 'hasu', 'jp' => '藤島慈', 'by' => 'stage', 'need' => 6, 'p' => ['pct' => [20, 30, 40]]],
    'ginko' => ['g' => 'hasu', 'jp' => '百生吟子', 'by' => 'stage', 'need' => 12, 'p' => ['stall' => [0, 30, 30], 'start' => [0, 0, 1]]],
    'kosuzu' => ['g' => 'hasu', 'jp' => '徒町小鈴', 'by' => 'stage', 'need' => 12, 'p' => ['card' => [0, 1, 2]]],
    'hime' => ['g' => 'hasu', 'jp' => '安養寺姫芽', 'by' => 'stage', 'need' => 12, 'p' => ['n' => [4, 6, 8]]],
    'ceras' => ['g' => 'hasu', 'jp' => 'セラス柳田リリエンフェルト', 'by' => 'stage', 'need' => 12, 'p' => ['uses' => [1, 2, 3]]],
    'izumi' => ['g' => 'hasu', 'jp' => '桂城泉', 'by' => 'stage', 'need' => 12, 'p' => ['pct' => [25, 50, 100]]],
    // ── Rival groups: bond comes from feats with the deck of the group they rival ──
    'tsubasa' => ['g' => 'rival', 'jp' => '綺羅ツバサ', 'by' => 'boss', 'deck' => "μ's", 'need' => 3, 'p' => ['pct' => [10, 20, 30]]],
    'anju' => ['g' => 'rival', 'jp' => '優木あんじゅ', 'by' => 'match', 'deck' => "μ's", 'need' => 12, 'p' => ['n' => [1, 2, 3]]],
    'erena' => ['g' => 'rival', 'jp' => '統堂英玲奈', 'by' => 'elite', 'deck' => "μ's", 'need' => 3, 'p' => ['reach' => [1, 3, 3], 'n' => [1, 1, 2]]],
    'sarah' => ['g' => 'rival', 'jp' => '鹿角聖良', 'by' => 'boss', 'deck' => 'Sunshine', 'need' => 3, 'p' => ['medals' => [40, 60, 80]]],
    'leah' => ['g' => 'rival', 'jp' => '鹿角理亞', 'by' => 'match', 'deck' => 'Sunshine', 'need' => 12, 'p' => ['n' => [2, 4, 6], 'by' => [1, 1, 2]]],
    'mao' => ['g' => 'rival', 'jp' => '柊摩央', 'by' => 'boss', 'deck' => 'Superstar', 'need' => 3, 'p' => ['medals' => [6, 9, 12]]],
    'yuna' => ['g' => 'rival', 'jp' => '聖澤悠奈', 'by' => 'match', 'deck' => 'Superstar', 'need' => 12, 'p' => ['pct' => [50, 100, 150]]],
];

/** The level at which a charm's second effect starts to work. */
const TOUR_CHARM_SUB_LV = 3;
/** Numbers of the second effects: what each type gives, and the cost its Members need. */
const TOUR_CHARM_SUB_P = [
    'blade' => ['min' => 0],
    'cost' => ['min' => 2],
    'hand' => ['min' => 0, 'n' => 2],
    'energy' => ['n' => 2],
    'medals' => ['medals' => 8],
    'bladeBig' => ['min' => 11],
    'costBig' => ['min' => 11],
    'handBig' => ['min' => 11, 'n' => 1],
];
/**
 * The second effect of every charm, at the top level. It favors the idol's own unit ("unit", spelled
 * as tourUnitKey gives it), or for the rival groups the expensive Members of the group they rival
 * ("group", as the cards name it):
 *   blade / bladeBig  those Members have 1 more Blade
 *   cost / costBig    those Members cost 1 less
 *   hand / handBig    the opening hand always holds n of them
 *   energy            an opening hand with n of them starts the match with 1 more Energy
 *   medals            a won match in which one of them was on Stage for a won Live pays more
 */
const TOUR_CHARM_SUB = [
    // ── Printemps ──
    'honoka' => ['t' => 'blade', 'unit' => 'Printemps'],
    'kotori' => ['t' => 'energy', 'unit' => 'Printemps'],
    'hanayo' => ['t' => 'hand', 'unit' => 'Printemps'],
    // ── lily white ──
    'umi' => ['t' => 'energy', 'unit' => 'lily white'],
    'rin' => ['t' => 'blade', 'unit' => 'lily white'],
    'nozomi' => ['t' => 'cost', 'unit' => 'lily white'],
    // ── BiBi ──
    'eli' => ['t' => 'cost', 'unit' => 'BiBi'],
    'maki' => ['t' => 'blade', 'unit' => 'BiBi'],
    'nico' => ['t' => 'energy', 'unit' => 'BiBi'],
    // ── CYaRon! ──
    'chika' => ['t' => 'blade', 'unit' => 'CYaRon!'],
    'you' => ['t' => 'energy', 'unit' => 'CYaRon!'],
    'ruby' => ['t' => 'cost', 'unit' => 'CYaRon!'],
    // ── AZALEA ──
    'kanan' => ['t' => 'blade', 'unit' => 'AZALEA'],
    'dia' => ['t' => 'energy', 'unit' => 'AZALEA'],
    'hanamaru' => ['t' => 'hand', 'unit' => 'AZALEA'],
    // ── Guilty Kiss ──
    'riko' => ['t' => 'blade', 'unit' => 'Guilty Kiss'],
    'yoshiko' => ['t' => 'cost', 'unit' => 'Guilty Kiss'],
    'mari' => ['t' => 'energy', 'unit' => 'Guilty Kiss'],
    // ── A・ZU・NA ──
    'ayumu' => ['t' => 'blade', 'unit' => 'A・ZU・NA'],
    'shizuku' => ['t' => 'hand', 'unit' => 'A・ZU・NA'],
    'setsuna' => ['t' => 'cost', 'unit' => 'A・ZU・NA'],
    // ── QU4RTZ ──
    'kasumi' => ['t' => 'cost', 'unit' => 'QU4RTZ'],
    'kanata' => ['t' => 'energy', 'unit' => 'QU4RTZ'],
    'emma' => ['t' => 'blade', 'unit' => 'QU4RTZ'],
    'rina' => ['t' => 'hand', 'unit' => 'QU4RTZ'],
    // ── DiverDiva ──
    'karin' => ['t' => 'blade', 'unit' => 'DiverDiva'],
    'ai' => ['t' => 'cost', 'unit' => 'DiverDiva'],
    // ── R3BIRTH ──
    'shioriko' => ['t' => 'cost', 'unit' => 'R3BIRTH'],
    'mia' => ['t' => 'blade', 'unit' => 'R3BIRTH'],
    'lanzhu' => ['t' => 'energy', 'unit' => 'R3BIRTH'],
    // ── CatChu! ──
    'kanon' => ['t' => 'blade', 'unit' => 'CatChu!'],
    'sumire' => ['t' => 'energy', 'unit' => 'CatChu!'],
    'mei' => ['t' => 'cost', 'unit' => 'CatChu!'],
    // ── KALEIDOSCORE ──
    'keke' => ['t' => 'hand', 'unit' => 'KALEIDOSCORE'],
    'ren' => ['t' => 'energy', 'unit' => 'KALEIDOSCORE'],
    'margarete' => ['t' => 'blade', 'unit' => 'KALEIDOSCORE'],
    // ── 5yncri5e! ──
    'chisato' => ['t' => 'energy', 'unit' => '5yncri5e!'],
    'kinako' => ['t' => 'blade', 'unit' => '5yncri5e!'],
    'shiki' => ['t' => 'cost', 'unit' => '5yncri5e!'],
    'natsumi' => ['t' => 'medals', 'unit' => '5yncri5e!'],
    'tomari' => ['t' => 'hand', 'unit' => '5yncri5e!'],
    // ── Cerise Bouquet ──
    'kaho' => ['t' => 'blade', 'unit' => 'Cerise Bouquet'],
    'kozue' => ['t' => 'medals', 'unit' => 'Cerise Bouquet'],
    'ginko' => ['t' => 'energy', 'unit' => 'Cerise Bouquet'],
    // ── DOLLCHESTRA ──
    'sayaka' => ['t' => 'cost', 'unit' => 'DOLLCHESTRA'],
    'tsuzuri' => ['t' => 'blade', 'unit' => 'DOLLCHESTRA'],
    'kosuzu' => ['t' => 'energy', 'unit' => 'DOLLCHESTRA'],
    // ── Mira-Cra Park! ──
    'rurino' => ['t' => 'blade', 'unit' => 'Mira-Cra Park!'],
    'megumi' => ['t' => 'medals', 'unit' => 'Mira-Cra Park!'],
    'hime' => ['t' => 'cost', 'unit' => 'Mira-Cra Park!'],
    // ── Edel Note ──
    'ceras' => ['t' => 'blade', 'unit' => 'Edel Note'],
    'izumi' => ['t' => 'energy', 'unit' => 'Edel Note'],
    // ── Rivals of μ's ──
    'tsubasa' => ['t' => 'bladeBig', 'group' => "μ's"],
    'anju' => ['t' => 'costBig', 'group' => "μ's"],
    'erena' => ['t' => 'handBig', 'group' => "μ's"],
    // ── Rivals of Sunshine ──
    'sarah' => ['t' => 'bladeBig', 'group' => "Sunshine"],
    'leah' => ['t' => 'costBig', 'group' => "Sunshine"],
    // ── Rivals of Superstar ──
    'mao' => ['t' => 'bladeBig', 'group' => "Superstar"],
    'yuna' => ['t' => 'costBig', 'group' => "Superstar"],
];

/** The second effect of charm $id with its numbers, or null. */
function tourCharmSubOf(string $id): ?array {
    $s = TOUR_CHARM_SUB[$id] ?? null;
    return $s === null ? null : $s + TOUR_CHARM_SUB_P[$s['t']] + ['lv' => TOUR_CHARM_SUB_LV];
}

/** The second effect the run's charm has now, or null (none carried, or its level is too low). */
function tourCharmSub(array $run): ?array {
    $c = tourCharm($run);
    return ($c !== null && $c['lv'] >= TOUR_CHARM_SUB_LV) ? tourCharmSubOf($c['id']) : null;
}

/** The level a charm has after $use matches won with it. */
function tourCharmLevelFor(int $use): int {
    $lv = 1;
    foreach (TOUR_CHARM_LV_NEED as $i => $need) {
        if ($use >= $need) {
            $lv = $i + 1;
        }
    }
    return $lv;
}

/** What an account has earned, from any stored value: {bond{id:n}, use{id:n}, runs[ids]}. */
function tourCharmDataClean($raw): array {
    $out = ['bond' => [], 'use' => [], 'runs' => []];
    if (!is_array($raw)) {
        return $out;
    }
    foreach (['bond', 'use'] as $key) {
        foreach (is_array($raw[$key] ?? null) ? $raw[$key] : [] as $id => $n) {
            if (isset(TOUR_CHARMS[$id]) && intval($n) > 0) {
                $out[$key][(string)$id] = min(1000000, intval($n));
            }
        }
    }
    foreach (is_array($raw['runs'] ?? null) ? $raw['runs'] : [] as $runId) {
        if (is_string($runId) && $runId !== '') {
            $out['runs'][] = $runId;
        }
    }
    $out['runs'] = array_slice(array_values(array_unique($out['runs'])), -TOUR_CHARM_RUNS_KEPT);
    return $out;
}

/** True when the account has unlocked this charm. */
function tourCharmUnlocked(array $data, string $id): bool {
    return isset(TOUR_CHARMS[$id]) && intval($data['bond'][$id] ?? 0) >= TOUR_CHARMS[$id]['need'];
}

/**
 * Every charm as the client may see it for an account: where its bond stands, whether it is
 * unlocked, its level and the numbers of each level.
 */
function tourCharmAccountView(array $data): array {
    $data = tourCharmDataClean($data);
    $rows = [];
    foreach (TOUR_CHARMS as $id => $c) {
        $bond = intval($data['bond'][$id] ?? 0);
        $use = intval($data['use'][$id] ?? 0);
        $unlocked = $bond >= $c['need'];
        $lv = $unlocked ? tourCharmLevelFor($use) : 0;
        $rows[] = [
            'id' => (string)$id,
            'g' => $c['g'],
            'by' => $c['by'],
            'deck' => (string)($c['deck'] ?? ''),
            'need' => $c['need'],
            'bond' => min($bond, $c['need']),
            'unlocked' => $unlocked,
            'lv' => $lv,
            'use' => $use,
            // Wins that reach the next level, or null at the top level (or while locked).
            'next' => ($unlocked && $lv < count(TOUR_CHARM_LV_NEED)) ? TOUR_CHARM_LV_NEED[$lv] : null,
            'active' => (string)($c['active'] ?? ''),
            'p' => $c['p'],
            'sub' => tourCharmSubOf((string)$id),
        ];
    }
    return $rows;
}

/**
 * Add what one run earned to an account's data. Pure: the caller stores the result.
 *
 * @param array $delta {bond: {id: n}, use: {id: n} (matches won while carrying each charm)}
 * @return array{0: array, 1: array} [the new data, news {bond: [{id, from, to, need}], unlocked: [ids], level: [{id, lv}]}]
 */
function tourCharmApply(array $data, string $runId, array $delta): array {
    $data = tourCharmDataClean($data);
    $news = ['bond' => [], 'unlocked' => [], 'level' => []];
    if ($runId === '' || in_array($runId, $data['runs'], true)) {
        return [$data, $news];
    }
    $bondDelta = is_array($delta['bond'] ?? null) ? $delta['bond'] : [];
    // Fan Mail: each point goes to an idol the account has bond with but has not unlocked yet,
    // picked from the run id so a repeat of the same request picks the same.
    $fan = max(0, min(5, intval($delta['fan'] ?? 0)));
    $known = [];
    foreach ($data['bond'] as $id => $n) {
        if (isset(TOUR_CHARMS[$id]) && intval($n) > 0 && intval($n) < TOUR_CHARMS[$id]['need']) {
            $known[] = (string)$id;
        }
    }
    sort($known);
    for ($i = 0; $i < $fan && $known; $i++) {
        $pick = $known[hexdec(substr(hash('sha256', $runId . ':fan:' . $i), 0, 7)) % count($known)];
        $bondDelta[$pick] = intval($bondDelta[$pick] ?? 0) + 1;
    }
    foreach ($bondDelta as $id => $n) {
        $n = max(0, min(TOUR_CHARM_RUN_BOND_CAP, intval($n)));
        if (!isset(TOUR_CHARMS[$id]) || $n <= 0) {
            continue;
        }
        $need = TOUR_CHARMS[$id]['need'];
        $from = intval($data['bond'][$id] ?? 0);
        if ($from >= $need) {
            // Already unlocked: bond is full and stays full.
            continue;
        }
        $to = min($need, $from + $n);
        $data['bond'][$id] = $to;
        $news['bond'][] = ['id' => (string)$id, 'from' => $from, 'to' => $to, 'need' => $need];
        if ($to >= $need) {
            $news['unlocked'][] = (string)$id;
        }
    }
    $use = is_array($delta['use'] ?? null) ? $delta['use'] : [];
    if (is_string($delta['charm'] ?? null) && $delta['charm'] !== '') {
        $use[$delta['charm']] = intval($use[$delta['charm']] ?? 0) + intval($delta['wins'] ?? 0);
    }
    foreach ($use as $charm => $wins) {
        $charm = (string)$charm;
        $wins = max(0, min(100, intval($wins)));
        // A charm levels only when the account really has it (it had it when the run carried it).
        if ($wins <= 0 || !isset(TOUR_CHARMS[$charm]) || in_array($charm, $news['unlocked'], true) || !tourCharmUnlocked($data, $charm)) {
            continue;
        }
        $before = intval($data['use'][$charm] ?? 0);
        $data['use'][$charm] = $before + $wins;
        $lv = tourCharmLevelFor($before + $wins);
        if ($lv > tourCharmLevelFor($before)) {
            $news['level'][] = ['id' => $charm, 'lv' => $lv];
        }
    }
    $data['runs'][] = $runId;
    $data['runs'] = array_slice($data['runs'], -TOUR_CHARM_RUNS_KEPT);
    return [$data, $news];
}

// ── The charm of a run ───────────────────────────────

/** The charm a run carries: ['id' => ..., 'lv' => 1..3], or null. */
function tourCharm(array $run): ?array {
    $c = $run['charm'] ?? null;
    if (!is_array($c) || !isset(TOUR_CHARMS[(string)($c['id'] ?? '')])) {
        return null;
    }
    return ['id' => (string)$c['id'], 'lv' => max(1, min(count(TOUR_CHARM_LV_NEED), intval($c['lv'] ?? 1)))];
}

/** The level of charm $id on this run, 0 when the run does not carry it. */
function tourCharmLv(array $run, string $id): int {
    $c = tourCharm($run);
    return ($c !== null && $c['id'] === $id) ? $c['lv'] : 0;
}

/** Number $key of charm $id at the run's level; $default when the run does not carry the charm. */
function tourCharmP(array $run, string $id, string $key, int $default = 0): int {
    $lv = tourCharmLv($run, $id);
    if ($lv <= 0) {
        return $default;
    }
    $row = TOUR_CHARMS[$id]['p'][$key] ?? null;
    return is_array($row) ? intval($row[$lv - 1] ?? $default) : $default;
}

/** A per-run counter of the charm ("" when none): read. */
function tourCharmCount(array $run, string $key): int {
    return max(0, intval($run['charm_st'][$key] ?? 0));
}

/** Uses per map of the run's charm, and how many are left on the map it is on (0, 0 when it has none). */
function tourCharmUses(array $run): array {
    $c = tourCharm($run);
    if ($c === null) {
        return [0, 0];
    }
    $max = tourCharmP($run, $c['id'], 'uses');
    if ($max <= 0) {
        return [0, 0];
    }
    // Counted per map and per charm (a run can carry a spare and change charms between maps).
    $key = max(0, intval($run['leg'] ?? 0)) . ':' . $c['id'];
    // A Tour begun before that kept one count per map.
    $used = max(0, intval($run['charm_st']['used'][$key] ?? 0))
        + max(0, intval($run['charm_st']['used'][max(0, intval($run['leg'] ?? 0))] ?? 0));
    return [$max, max(0, $max - $used)];
}

/** Spend uses of the run's charm on the map it is on. */
function tourCharmSpend(array &$run, int $n = 1): void {
    if ($n <= 0) {
        return;
    }
    $c = tourCharm($run);
    if ($c === null) {
        return;
    }
    $key = max(0, intval($run['leg'] ?? 0)) . ':' . $c['id'];
    if (!is_array($run['charm_st'] ?? null)) {
        $run['charm_st'] = [];
    }
    if (!is_array($run['charm_st']['used'] ?? null)) {
        $run['charm_st']['used'] = [];
    }
    $run['charm_st']['used'][$key] = max(0, intval($run['charm_st']['used'][$key] ?? 0)) + $n;
}

/** A card name as one key for all its spellings (no spaces of any width). */
function tourCharmNameKey(string $name): string {
    return str_replace([' ', '　', "\t"], '', trim($name));
}

/** The idols a card name stands for (a card can name two or three). */
function tourCharmIdolsOfName(string $name): array {
    static $byName = null;
    if ($byName === null) {
        $byName = [];
        foreach (TOUR_CHARMS as $id => $c) {
            $byName[tourCharmNameKey($c['jp'])] = (string)$id;
        }
    }
    $out = [];
    foreach (preg_split('/[&＆]/u', $name) ?: [] as $part) {
        $id = $byName[tourCharmNameKey((string)$part)] ?? null;
        if ($id !== null) {
            $out[$id] = true;
        }
    }
    return array_keys($out);
}

/**
 * What a run that has ended earned: bond per idol and the wins of the charm it carried.
 * A run started from a code, and a run of no account, earn nothing.
 *
 * @return array{bond: array<string,int>, charm: string, wins: int}
 */
function tourCharmRunDelta(array $run): array {
    $bond = [];
    foreach (is_array($run['bond'] ?? null) ? $run['bond'] : [] as $id => $n) {
        if (isset(TOUR_CHARMS[$id]) && TOUR_CHARMS[$id]['by'] === 'stage' && intval($n) > 0) {
            $bond[(string)$id] = intval($n);
        }
    }
    $feats = ['match' => 0, 'boss' => 0, 'elite' => 0];
    foreach (is_array($run['results'] ?? null) ? $run['results'] : [] as $res) {
        // A match the run slept through is no win of its own.
        if (!is_array($res) || empty($res['won']) || !empty($res['skipped'])) {
            continue;
        }
        $feats['match']++;
        $kind = (string)($res['kind'] ?? '');
        if (isset($feats[$kind])) {
            $feats[$kind]++;
        }
    }
    $group = (string)($run['group'] ?? '');
    foreach (TOUR_CHARMS as $id => $c) {
        if ($c['by'] !== 'stage' && (string)($c['deck'] ?? '') === $group && $feats[$c['by']] > 0) {
            $bond[(string)$id] = $feats[$c['by']];
        }
    }
    $pct = tourCharmP($run, 'yuna', 'pct');
    foreach ($bond as $id => $n) {
        $bond[$id] = min(TOUR_CHARM_RUN_BOND_CAP, (int)ceil($n * (100 + $pct) / 100));
    }
    // Matches won while carrying each charm (the charm can be changed between maps).
    $use = [];
    foreach (is_array($run['charm_wins'] ?? null) ? $run['charm_wins'] : [] as $id => $n) {
        if (isset(TOUR_CHARMS[$id]) && intval($n) > 0) {
            $use[(string)$id] = intval($n);
        }
    }
    // Charm Polish (permanent upgrade): wins count for more.
    $polish = function_exists('tourMetaVal') ? tourMetaVal($run, 'polish') : 0;
    if ($polish > 0) {
        foreach ($use as $id => $n) {
            $use[$id] = (int)round($n * (100 + $polish) / 100);
        }
    }
    // Fan Mail (permanent upgrade): bond with random idols the account already knows, after a Tour
    // with enough match wins. The account host picks the idols (tourCharmApply).
    $fan = (function_exists('tourMetaLv') && $feats['match'] >= TOUR_META_FAN_WINS) ? tourMetaLv($run, 'fan_mail') : 0;
    return ['bond' => $bond, 'use' => $use] + ($fan > 0 ? ['fan' => $fan] : []);
}

/** What the client may see of the run's charm, or null. */
function tourCharmRunView(array $run): ?array {
    $c = tourCharm($run);
    if ($c === null) {
        return null;
    }
    [$max, $left] = tourCharmUses($run);
    $out = ['id' => $c['id'], 'lv' => $c['lv'], 'active' => (string)(TOUR_CHARMS[$c['id']]['active'] ?? ''), 'p' => TOUR_CHARMS[$c['id']]['p'], 'sub' => tourCharmSubOf($c['id'])];
    if ($max > 0) {
        $out['uses'] = ['max' => $max, 'left' => $left];
    }
    if ($c['id'] === 'rurino') {
        $out['charge'] = tourCharmCount($run, 'charge');
    }
    if ($c['id'] === 'ren') {
        $out['spent'] = tourCharmCount($run, 'revived') > 0;
    }
    return $out;
}
