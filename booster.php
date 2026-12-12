<?php
/**
 * Booster box definitions and pack-opening simulation.
 * Standard BP: 5 cards × 10 packs/box (2×N, 1×R, 1× base, 1× foil).
 * Premium PB: 3 cards × 20 packs/box (N/R/L + member kira + one special insert; 2 all-holo packs/box).
 * God Pack: all 5× LLE (~1/160 packs ≈ 1/16 BP boxes). RM ~1/box via pity.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/deck_validate.php';

/** Official standard booster: 10 packs per box. */
const TCG_PACKS_PER_BOX = 10;
const TCG_PACK_SIZE = 5;
/** Official premium booster defaults. */
const TCG_PB_PACK_SIZE = 3;
const TCG_PB_PACKS_PER_BOX = 20;
/** Daily booster opens (JST): welcome day vs normal days. */
const TCG_DAILY_PACK_LIMIT = 5;
const TCG_WELCOME_DAY_PACK_LIMIT = 10;
/** ~1 God Pack per 16 standard booster boxes (10 packs each). */
const TCG_GOD_PACK_ODDS = 160;
/** Random Parallel (P) character Energy inserts included with a physical start deck. */
const TCG_STARTER_PARALLEL_PROMO_COUNT = 2;

/**
 * Booster box catalog.
 * - image: small local JPEG thumb for the box picker grid (assets/packs/boxes/).
 *   Never point `image` at the multi‑MB official WordPress PNGs.
 * - image_full: optional original official URL (reference only; picker must not load it).
 * - pack_images / pack_image: flat pack wrapper art for open animation.
 *   Never use image/image_full for pack-open animation.
 */
function tcgBoosterBoxes(): array {
    return [
        ['id' => 'bp_vol1', 'name_en' => 'Booster Pack vol.1', 'name_jp' => 'ブースターパック vol.1',
         'filter' => 'ブースターパック vol.1', 'kind' => 'bp',
         'release_date' => '2025-02-08',
         'image' => 'assets/packs/boxes/bp_vol1.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2024/12/28162156/L_TCG_-BP_vol1_box_image_250220.png',
         'pack_style' => 'photo',
         'pack_images' => [
             'assets/packs/bp_vol1-a.jpg',
             'assets/packs/bp_vol1-b.jpg',
             'assets/packs/bp_vol1-c.jpg',
         ]],
        ['id' => 'bp_next', 'name_en' => 'Booster Pack NEXT STEP', 'name_jp' => 'ブースターパック NEXT STEP',
         'filter' => 'ブースターパック NEXT STEP', 'kind' => 'bp',
         'release_date' => '2025-05-31',
         'image' => 'assets/packs/boxes/bp_next.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/01/28114813/L_TCG_-BP_vol2_box_image.png',
         'pack_style' => 'promo',
         'pack_images' => ['assets/packs/bp_next-promo.png']],
        ['id' => 'bp_summer', 'name_en' => 'Booster Pack: Summer, Beginning', 'name_jp' => 'ブースターパック　夏、はじまる。',
         'filter' => 'ブースターパック　夏、はじまる。', 'kind' => 'bp',
         'release_date' => '2025-08-15',
         'image' => 'assets/packs/boxes/bp_summer.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/07/02143841/L_TCG_-BP_vol3_box_image.png',
         'pack_style' => 'promo',
         'pack_images' => ['assets/packs/bp_summer-promo.png']],
        ['id' => 'bp_sapphire', 'name_en' => 'Booster Pack SAPPHIRE MOON', 'name_jp' => 'ブースターパック SAPPHIRE MOON',
         'filter' => 'ブースターパック SAPPHIRE MOON', 'kind' => 'bp',
         'release_date' => '2025-11-22',
         'image' => 'assets/packs/boxes/bp_sapphire.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/07/26224902/L_TCG_-BP_vol4_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => [
             'assets/packs/bp_sapphire-a.jpg',
             'assets/packs/bp_sapphire-b.jpg',
             'assets/packs/bp_sapphire-c.jpg',
         ]],
        ['id' => 'bp_anniv', 'name_en' => 'Booster Pack Anniversary 2026', 'name_jp' => 'ブースターパック Anniversary 2026',
         'filter' => 'ブースターパック Anniversary 2026', 'kind' => 'bp',
         'release_date' => '2026-02-28',
         'image' => 'assets/packs/boxes/bp_anniv.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/10/05190851/L_TCG_-BP_vol4_box_image-1.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/bp_anniv-a.jpg']],
        ['id' => 'bp_royal', 'name_en' => 'Booster Pack Royal Holiday', 'name_jp' => 'ブースターパック Royal Holiday',
         'filter' => 'ブースターパック Royal Holiday', 'kind' => 'bp',
         'release_date' => '2026-05-30',
         'image' => 'assets/packs/boxes/bp_royal.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/02/27171602/LLC_-BP06_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => [
             'assets/packs/bp_royal-a.png',
             'assets/packs/bp_royal-b.png',
             'assets/packs/bp_royal-c.png',
         ]],
        ['id' => 'bp_mellow', 'name_en' => 'Booster Pack MELLOW MOMENT', 'name_jp' => 'ブースターパック MELLOW MOMENT',
         'filter' => 'ブースターパック MELLOW MOMENT', 'kind' => 'bp',
         'release_date' => '2026-08-08',
         'image' => 'assets/packs/boxes/bp_mellow.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/02/19180756/LLC_-BP07_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => [
             'assets/packs/bp_mellow-a.png',
             'assets/packs/bp_mellow-b.png',
             'assets/packs/bp_mellow-c.png',
         ]],
        ['id' => 'bp_magical', 'name_en' => 'Booster Pack Magical Treat', 'name_jp' => 'ブースターパック まじかる♡とり～と',
         'filter' => 'ブースターパック まじかる♡とり～と', 'kind' => 'bp',
         'release_date' => '2026-11-14',
         'image' => 'assets/packs/boxes/bp_magical.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/06/25175428/LLC_-BP08_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => [
             'assets/packs/bp_magical-a.png',
             'assets/packs/bp_magical-b.png',
             'assets/packs/bp_magical-c.png',
         ]],
        ['id' => 'pb_muse', 'name_en' => "Premium Booster μ's", 'name_jp' => 'プレミアムブースター ラブライブ！',
         'filter' => 'プレミアムブースター ラブライブ！', 'kind' => 'pb',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_muse.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/05/26224815/L_TCG_-PBP_03_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_muse-a.jpg']],
        ['id' => 'pb_niji', 'name_en' => 'Premium Booster Nijigasaki', 'name_jp' => 'プレミアムブースター ラブライブ！虹ヶ咲学園スクールアイドル同好会',
         'filter' => 'プレミアムブースター ラブライブ！虹ヶ咲学園スクールアイドル同好会', 'kind' => 'pb',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_niji.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/08/01160806/L_TCG_-PBP_04_box_image.png',
         'pack_style' => 'promo',
         'pack_images' => ['assets/packs/pb_niji-promo.png']],
        ['id' => 'pb_sunshine', 'name_en' => 'Premium Booster Sunshine!!', 'name_jp' => 'プレミアムブースター ラブライブ！サンシャイン!!',
         'filter' => 'プレミアムブースター ラブライブ！サンシャイン!!', 'kind' => 'pb',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_sunshine.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/02/28161326/L_TCG_-PBP_02_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_sunshine-a.jpg']],
        ['id' => 'pb_superstar', 'name_en' => 'Premium Booster Superstar!!', 'name_jp' => 'プレミアムブースター ラブライブ！スーパースター!!',
         'filter' => 'プレミアムブースター ラブライブ！スーパースター!!', 'kind' => 'pb',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_superstar.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/01/28114915/L_TCG_-PBP_01_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_superstar-a.jpg']],
        ['id' => 'pb_superstar_duo', 'name_en' => 'Premium Booster Superstar!! DUO', 'name_jp' => 'プレミアムブースター ラブライブ！スーパースター!! DUO',
         'filter' => 'プレミアムブースター ラブライブ！スーパースター!! DUO', 'kind' => 'pb_duo',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_superstar_duo.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/02/27171531/LLC_-PB06_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_superstar_duo-a.jpg']],
        ['id' => 'pb_muse_duo', 'name_en' => "Premium Booster Love Live! DUO", 'name_jp' => 'プレミアムブースター ラブライブ！DUO',
         'filter' => 'プレミアムブースター ラブライブ！DUO', 'kind' => 'pb_duo',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_muse_duo.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/06/25175443/LLC_-PB07_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_muse_duo-a2.jpg']],
        ['id' => 'pb_sunshine_duo', 'name_en' => 'Premium Booster Sunshine!! DUO', 'name_jp' => 'プレミアムブースター ラブライブ！サンシャイン!! DUO',
         'filter' => 'プレミアムブースター ラブライブ！サンシャイン!! DUO', 'kind' => 'pb_duo',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_sunshine_duo.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/07/24160713/LLC_-PB08_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_sunshine_duo-a.jpg']],
        ['id' => 'pb_hasunosora', 'name_en' => 'Premium Booster Hasunosora', 'name_jp' => 'プレミアムブースター 蓮ノ空女学院スクールアイドルクラブ',
         'filter' => 'プレミアムブースター 蓮ノ空女学院スクールアイドルクラブ', 'kind' => 'pb',
         'pack_size' => TCG_PB_PACK_SIZE,
         'packs_per_box' => TCG_PB_PACKS_PER_BOX,
         'image' => 'assets/packs/boxes/pb_hasunosora.webp',
         'image_full' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/11/17105656/L_TCG_-PBP_06_box_image.png',
         'pack_style' => 'photo',
         'pack_images' => ['assets/packs/pb_hasunosora-a.jpg']],
    ];
}

/** PR pool for ranked win rewards (not sold as a booster box). */
function tcgPrCardPoolBox(): array {
    return [
        'id' => 'pr_cards',
        'filter' => 'PRカード',
        'kind' => 'pr',
    ];
}

function tcgBoosterBoxById(string $boxId): ?array {
    foreach (tcgBoosterBoxes() as $box) {
        if ($box['id'] === $boxId) {
            return $box;
        }
    }
    return null;
}

function tcgPickPackWrapper(array $box): ?string {
    $images = $box['pack_images'] ?? [];
    if (is_array($images) && count($images) > 0) {
        return $images[array_rand($images)];
    }
    $single = $box['pack_image'] ?? null;
    if (is_string($single) && $single !== '') {
        return $single;
    }
    // Do not fall back to box picker image (official 3D box render).
    return null;
}

function tcgStarterDecks(): array {
    return [
        ['id' => 'muse', 'label' => "μ's Start Deck",
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/04/09153747/L_TCG_SD02_BOX_image.png'],
        ['id' => 'hasunosora', 'label' => 'Hasunosora Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/10/20192829/L_TCG_SD03_BOX_image-_02.png'],
        ['id' => 'nijigasaki', 'label' => 'Nijigasaki Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2024/12/24144340/L_TCG_SD_02_BOX_image.png'],
        ['id' => 'sunshine', 'label' => 'Sunshine!! Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2025/10/20192128/L_TCG_SD03_BOX_image-_01.png'],
        ['id' => 'liella', 'label' => 'Liella! Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2024/12/24145933/L_TCG_SD_01_BOX_image.png'],
        ['id' => 'superstar_cheer', 'label' => 'Superstar!! cheer Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/02/27171518/LLC_SD04_BOX_image.png'],
        ['id' => 'nijigasaki_cheer', 'label' => 'Nijigasaki cheer Start Deck',
         'image' => 'https://llofficial-cardgame.com/wordpress/wp-content/uploads/2026/02/19180821/LLC_SD05_BOX_image.png'],
    ];
}

function tcgStarterDeckKeys(): array {
    return array_column(tcgStarterDecks(), 'id');
}

function tcgStarterLabel(string $key): string {
    foreach (tcgStarterDecks() as $deck) {
        if ($deck['id'] === $key) {
            return $deck['label'];
        }
    }
    return $key;
}

/** Decode legacy deck names stored with htmlspecialchars (e.g. μ&#039;s → μ's). */
function tcgNormalizeDeckPresetName(?string $name): string {
    if ($name === null || $name === '') {
        return '';
    }
    return html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcgStarterImage(string $key): string {
    foreach (tcgStarterDecks() as $deck) {
        if ($deck['id'] === $key) {
            return $deck['image'];
        }
    }
    return '';
}

function tcgBaseSlotRarityWeights(): array {
    return [
        ['r' => 'N', 'w' => 400],
        ['r' => 'R', 'w' => 350],
        ['r' => 'L', 'w' => 180],
        ['r' => 'R+', 'w' => 70],
        ['r' => 'PR', 'w' => 30],
        ['r' => 'PR+', 'w' => 20],
    ];
}

function tcgFoilSlotRarityWeights(): array {
    return [
        ['r' => 'SECE', 'w' => 3],
        ['r' => 'SEC', 'w' => 4],
        ['r' => 'SECL', 'w' => 4],
        ['r' => 'SEC+', 'w' => 2],
        ['r' => 'LLE', 'w' => 2],
        ['r' => 'AR', 'w' => 8],
        ['r' => 'PE+', 'w' => 25],
        ['r' => 'P+', 'w' => 80],
        ['r' => 'SRE', 'w' => 40],
        ['r' => 'RM', 'w' => 33],
        ['r' => 'P', 'w' => 5000],
        ['r' => 'PE', 'w' => 2000],
        ['r' => 'RE', 'w' => 1500],
        ['r' => 'L+', 'w' => 70],
    ];
}

function tcgBoxPackSize(array $box): int {
    $kind = (string)($box['kind'] ?? '');
    if (!isset($box['pack_size']) && ($kind === 'pb' || $kind === 'pb_duo')) {
        return TCG_PB_PACK_SIZE;
    }
    return max(1, intval($box['pack_size'] ?? TCG_PACK_SIZE));
}

function tcgBoxPacksPerBox(array $box): int {
    $kind = (string)($box['kind'] ?? '');
    if (!isset($box['packs_per_box']) && ($kind === 'pb' || $kind === 'pb_duo')) {
        return TCG_PB_PACKS_PER_BOX;
    }
    return max(1, intval($box['packs_per_box'] ?? TCG_PACKS_PER_BOX));
}

/** Star Gem cost for one pack of this box (20 gems × cards per pack). */
function tcgStarGemsPackCost(array $box): int {
    return tcgBoxPackSize($box) * TCG_STAR_GEMS_PER_CARD;
}

/** Star Gem cost for a full box (pack cost × packs per box). */
function tcgStarGemsBoxCost(array $box): int {
    return tcgBoxPacksPerBox($box) * tcgStarGemsPackCost($box);
}

/** Public catalog fields: sizes + gem costs always present. */
function tcgEnrichBoosterBoxPublic(array $box): array {
    $box['pack_size'] = tcgBoxPackSize($box);
    $box['packs_per_box'] = tcgBoxPacksPerBox($box);
    $box['star_gems_pack_cost'] = tcgStarGemsPackCost($box);
    $box['star_gems_box_cost'] = tcgStarGemsBoxCost($box);
    // Do not expose multi‑MB official URLs to the client picker.
    unset($box['image_full']);
    return $box;
}

/** Map fullwidth + / card-number suffixes into pool rarity keys. */
function tcgNormalizePoolRarity(string $rarity, string $cardNo = ''): string {
    $r = str_replace(['＋', '　'], ['+', ''], $rarity);
    if ($cardNo !== '' && preg_match('/-(DUO|PP|SRL|SECS|SECL|SECE|PE2|P2)$/', $cardNo, $m)) {
        $suffix = $m[1];
        if ($suffix === 'P2') {
            return 'P+';
        }
        if ($suffix === 'PE2') {
            return 'PE+';
        }
        return $suffix;
    }
    // Collection Clear Pocket cards (rarity "CL") roll from the PR bucket.
    if ($r === 'CL') {
        return 'PR';
    }
    return $r;
}

/**
 * Premium pack slot 1 — basic rarity (official: 1 of 3).
 * R is the most common pull overall because the third slot often replaces an N.
 */
function tcgPbCommonSlotRarityWeights(): array {
    return [
        ['r' => 'R', 'w' => 55],
        ['r' => 'N', 'w' => 35],
        ['r' => 'L', 'w' => 10],
    ];
}

/** @deprecated Use tcgPbCommonSlotRarityWeights() */
function tcgPbDuoCommonSlotRarityWeights(): array {
    return tcgPbCommonSlotRarityWeights();
}

/**
 * Premium pack slot 2 — member / frame-kira slot.
 * Bulk is R (premium foil members); true parallels (P+/PP/…) stay scarce.
 */
function tcgPbMemberHoloSlotRarityWeights(): array {
    return [
        ['r' => 'SECE', 'w' => 2],
        ['r' => 'SECS', 'w' => 1],
        ['r' => 'DUO', 'w' => 3],
        ['r' => 'SEC', 'w' => 3],
        ['r' => 'SEC+', 'w' => 2],
        ['r' => 'AR', 'w' => 6],
        ['r' => 'RM', 'w' => 25],
        ['r' => 'L+', 'w' => 35],
        ['r' => 'PP', 'w' => 55],
        ['r' => 'P+', 'w' => 70],
        ['r' => 'P', 'w' => 400],
        ['r' => 'L', 'w' => 250],
        ['r' => 'N', 'w' => 800],
        ['r' => 'R', 'w' => 6500],
    ];
}

/**
 * Premium pack slot 3 — single special insert (Energy / SRE / SRL / chase).
 * Usually an N (the "replaced N"); SRE/SRL land ~3+/box, PE ~1/box.
 * Only one of these slots exists so triple Energy/SRL packs cannot occur.
 */
function tcgPbSpecialHoloSlotRarityWeights(bool $allowBasicFiller = true): array {
    $weights = [
        ['r' => 'SECS', 'w' => 2],
        ['r' => 'SECE', 'w' => 4],
        ['r' => 'SEC', 'w' => 3],
        ['r' => 'SEC+', 'w' => 2],
        ['r' => 'SECL', 'w' => 8],
        ['r' => 'LLE', 'w' => 12],
        ['r' => 'PE+', 'w' => 35],
        ['r' => 'L+', 'w' => 45],
        ['r' => 'RE', 'w' => 120],
        ['r' => 'PE', 'w' => 260],
        ['r' => 'SRE', 'w' => 900],
        ['r' => 'SRL', 'w' => 900],
    ];
    if ($allowBasicFiller) {
        // Common outcome: third card stays a basic N (sometimes R).
        array_push($weights, ['r' => 'R', 'w' => 900], ['r' => 'N', 'w' => 5200]);
    } else {
        // All-holo packs: no basic filler — member parallels fill instead.
        array_push(
            $weights,
            ['r' => 'PP', 'w' => 350],
            ['r' => 'P+', 'w' => 400],
            ['r' => 'P', 'w' => 1800],
            ['r' => 'L', 'w' => 400]
        );
    }
    return $weights;
}

/**
 * @deprecated Dual identical holo slots inflated Energy/SRL. Use member + special slots.
 */
function tcgPbDuoHoloSlotRarityWeights(): array {
    return tcgPbSpecialHoloSlotRarityWeights(false);
}

/** Two pack indices per 20-pack DUO box where all three cards are holo. */
function tcgPbDuoAllHoloPackIndices(string $discordId, string $boxId, int $boxNumber, int $packsPerBox): array {
    $seed = crc32($discordId . '|' . $boxId . '|' . $boxNumber);
    mt_srand($seed);
    $indices = range(1, $packsPerBox);
    shuffle($indices);
    mt_srand();
    return [$indices[0], $indices[1]];
}

/**
 * @param bool $advanceBoxPity Box guarantees count once per pack (member+special share one advance).
 * @param string $slot 'member' | 'special'
 * @param bool $allowBasicFiller Special slot may roll N/R on normal packs.
 */
function tcgPickPbSlot(
    array $pools,
    array &$progress,
    int $packsPerBox,
    string $slot,
    bool $advanceBoxPity = true,
    bool $allowBasicFiller = true
): ?string {
    if ($advanceBoxPity) {
        $progress['pplus_pity'] = intval($progress['pplus_pity']) + 1;
        $progress['pe_pity'] = intval($progress['pe_pity']) + 1;
        $progress['sec_pity'] = intval($progress['sec_pity']) + 1;
        $progress['rm_pity'] = intval($progress['rm_pity'] ?? 0) + 1;
        $progress['sre_pity'] = intval($progress['sre_pity'] ?? 0) + 1;
    }

    // Official: >=3 SRE (or DUO SRL) per box -> soft pity every ~1/3 box.
    $sreInterval = max(1, intdiv($packsPerBox, 3));
    if ($advanceBoxPity && $slot === 'special' && $progress['sre_pity'] >= $sreInterval) {
        $srePool = array_merge($pools['SRE'] ?? [], $pools['SRL'] ?? []);
        if (!empty($srePool)) {
            $progress['sre_pity'] = 0;
            $picked = tcgPickFromPool($srePool);
            if ($picked) {
                tcgApplyFoilPityReset(tcgRarityForCardNo($picked, $pools) ?? 'SRE', $progress);
            }
            return $picked;
        }
    }

    if ($advanceBoxPity && $progress['rm_pity'] >= $packsPerBox && !empty($pools['RM'])) {
        $progress['rm_pity'] = 0;
        return tcgPickFromPool($pools['RM']);
    }
    if ($advanceBoxPity && $progress['sec_pity'] >= $packsPerBox * 10) {
        $secPool = array_merge(
            $pools['SECE'] ?? [],
            $pools['SEC'] ?? [],
            $pools['SECL'] ?? [],
            $pools['SEC+'] ?? [],
            $pools['SECS'] ?? [],
            $pools['DUO'] ?? []
        );
        if (!empty($secPool)) {
            $progress['sec_pity'] = 0;
            $picked = tcgPickFromPool($secPool);
            if ($picked) {
                tcgApplyFoilPityReset(tcgRarityForCardNo($picked, $pools) ?? 'SEC', $progress);
            }
            return $picked;
        }
    }
    // Official: >=1 PE per box (fallback PE+ on DUO sets that lack PE).
    if ($advanceBoxPity && $slot === 'special' && $progress['pe_pity'] >= $packsPerBox) {
        if (!empty($pools['PE'])) {
            $progress['pe_pity'] = 0;
            return tcgPickFromPool($pools['PE']);
        }
        if (!empty($pools['PE+'])) {
            $progress['pe_pity'] = 0;
            return tcgPickFromPool($pools['PE+']);
        }
    }
    if ($advanceBoxPity && $progress['pplus_pity'] >= $packsPerBox * 4 && !empty($pools['P+'])) {
        $progress['pplus_pity'] = 0;
        return tcgPickFromPool($pools['P+']);
    }

    $weights = $slot === 'member'
        ? tcgPbMemberHoloSlotRarityWeights()
        : tcgPbSpecialHoloSlotRarityWeights($allowBasicFiller);
    $picked = tcgPickWeightedRarity($pools, $weights);
    if (!$picked) {
        $fallback = $slot === 'member'
            ? ['R', 'N', 'P+', 'PP', 'P', 'L']
            : ['N', 'R', 'SRE', 'SRL', 'PE', 'PE+', 'L'];
        foreach ($fallback as $r) {
            if (!empty($pools[$r])) {
                return tcgPickFromPool($pools[$r]);
            }
        }
        return null;
    }

    $rarity = tcgRarityForCardNo($picked, $pools);
    if ($rarity) {
        tcgApplyFoilPityReset($rarity, $progress);
    }
    return $picked;
}

/** @deprecated */
function tcgPickPbDuoHolo(array $pools, array &$progress, int $packsPerBox, bool $advanceBoxPity = true): ?string {
    return tcgPickPbSlot($pools, $progress, $packsPerBox, 'special', $advanceBoxPity, false);
}

/**
 * @deprecated Dual holo weights — kept for callers that still name it.
 */
function tcgPbHoloSlotRarityWeights(): array {
    return tcgPbSpecialHoloSlotRarityWeights(false);
}

/** @deprecated */
function tcgPickPbHolo(array $pools, array &$progress, int $packsPerBox, bool $advanceBoxPity = true): ?string {
    return tcgPickPbSlot($pools, $progress, $packsPerBox, 'special', $advanceBoxPity, false);
}

function tcgRollPbDuoPack(array $pools, array &$progress, int $packsPerBox, bool $allHoloPack): array {
    return tcgRollPbPack($pools, $progress, $packsPerBox, $allHoloPack);
}

/**
 * Premium pack: common + member kira + one special insert.
 * Energy / SRE / SRL only appear in the special slot (never triple).
 */
function tcgRollPbPack(array $pools, array &$progress, int $packsPerBox, bool $allHoloPack): array {
    $slots = [];
    if ($allHoloPack) {
        $slots[] = tcgPickPbSlot($pools, $progress, $packsPerBox, 'member', true, false);
        $slots[] = tcgPickPbSlot($pools, $progress, $packsPerBox, 'member', false, false);
        $slots[] = tcgPickPbSlot($pools, $progress, $packsPerBox, 'special', false, false);
    } else {
        $slots[] = tcgPickWeightedRarity($pools, tcgPbCommonSlotRarityWeights())
            ?: tcgPickFromPool($pools['R']) ?: tcgPickFromPool($pools['N']);
        $slots[] = tcgPickPbSlot($pools, $progress, $packsPerBox, 'member', true, true);
        $slots[] = tcgPickPbSlot($pools, $progress, $packsPerBox, 'special', false, true);
    }
    return array_values(array_filter($slots));
}

function tcgPrFifthSlotRarityWeights(): array {
    return [
        ['r' => 'PR', 'w' => 925],
        ['r' => 'PR+', 'w' => 75],
    ];
}

function tcgWeightedRarityWeightTotal(array $pools, array $weights): int {
    $total = 0;
    foreach ($weights as $entry) {
        if (!empty($pools[$entry['r']])) {
            $total += $entry['w'];
        }
    }
    return $total;
}

/** Per-pull probability for one card from a uniform pool slot. */
function tcgCardProbUniformPool(array $pool, string $cardNo): float {
    if (empty($pool) || !in_array($cardNo, $pool, true)) {
        return 0.0;
    }
    return 1.0 / count($pool);
}

/** Per-pull probability for one card from a rarity-weighted slot (no pity). */
function tcgCardProbWeightedSlot(array $pools, array $weights, string $cardNo): float {
    $rarity = tcgRarityForCardNo($cardNo, $pools);
    if (!$rarity || empty($pools[$rarity]) || !in_array($cardNo, $pools[$rarity], true)) {
        return 0.0;
    }
    $total = tcgWeightedRarityWeightTotal($pools, $weights);
    if ($total <= 0) {
        return 0.0;
    }
    $w = 0;
    foreach ($weights as $entry) {
        if ($entry['r'] === $rarity) {
            $w = $entry['w'];
            break;
        }
    }
    if ($w <= 0) {
        return 0.0;
    }
    return ($w / $total) / count($pools[$rarity]);
}

/** Per-pull rarity chance in a weighted slot (before splitting within rarity). */
function tcgRarityProbWeightedSlot(array $pools, array $weights, string $rarity): float {
    if (empty($pools[$rarity])) {
        return 0.0;
    }
    $total = tcgWeightedRarityWeightTotal($pools, $weights);
    if ($total <= 0) {
        return 0.0;
    }
    foreach ($weights as $entry) {
        if ($entry['r'] === $rarity) {
            return $entry['w'] / $total;
        }
    }
    return 0.0;
}

function tcgPrPackCommonSlotPool(array $pools): array {
    $prPool = $pools['PR'] ?? [];
    if (!empty($prPool)) {
        return $prPool;
    }
    return $pools['PR+'] ?? [];
}

/**
 * Approximate pull rates for one pack (no pity counters).
 * Card percent = chance the card appears at least once in the 5-card pack.
 * Rarity percent = expected share of pack slots for that rarity (sums to ~100%).
 */
function tcgComputeBoosterPackRates(array $box, array $cardsData): array {
    $pools = tcgBuildBoxPools($cardsData, $box);
    $packSize = tcgBoxPackSize($box);
    $cardMap = [];
    foreach ($cardsData['cards'] ?? [] as $c) {
        $no = $c['card_no'] ?? '';
        if ($no !== '') {
            $cardMap[$no] = $c;
        }
    }

    $allNos = [];
    foreach ($pools as $nos) {
        foreach ($nos as $no) {
            $allNos[$no] = true;
        }
    }

    $slotCardProbs = [];
    $slotRarityProbs = [];
    $notes = [];

    if (($box['kind'] ?? '') === 'pr') {
        $commonPool = tcgPrPackCommonSlotPool($pools);
        $fifthWeights = tcgPrFifthSlotRarityWeights();
        for ($i = 0; $i < TCG_PACK_SIZE - 1; $i++) {
            $slotCardProbs[$i] = [];
            foreach ($commonPool as $no) {
                $slotCardProbs[$i][$no] = tcgCardProbUniformPool($commonPool, $no);
            }
            $slotRarityProbs[$i] = [];
            foreach (['PR', 'PR+'] as $r) {
                if (!empty($pools[$r])) {
                    $slotRarityProbs[$i][$r] = count(array_intersect($commonPool, $pools[$r])) / count($commonPool);
                }
            }
        }
        $last = TCG_PACK_SIZE - 1;
        $slotCardProbs[$last] = [];
        $slotRarityProbs[$last] = [];
        foreach (array_keys($allNos) as $no) {
            $p = tcgCardProbWeightedSlot($pools, $fifthWeights, $no);
            if ($p > 0) {
                $slotCardProbs[$last][$no] = $p;
            }
        }
        foreach (['PR', 'PR+'] as $r) {
            $rp = tcgRarityProbWeightedSlot($pools, $fifthWeights, $r);
            if ($rp > 0) {
                $slotRarityProbs[$last][$r] = $rp;
            }
        }
        $notes[] = 'Slots 1–4 pull uniformly from the PR pool. Slot 5 uses PR / PR+ rarity weights.';
        if (($box['filter'] ?? '') === 'PRカード') {
            $notes[] = 'Starter-deck basic energy cards (LL-E-*-SD) and plain PR energies (LL-E-002-PR, LL-E-004-PR) are excluded from this pool.';
        }
    } elseif (($box['kind'] ?? '') === 'pb_duo') {
        $commonWeights = tcgPbCommonSlotRarityWeights();
        $memberWeights = tcgPbMemberHoloSlotRarityWeights();
        $specialWeights = tcgPbSpecialHoloSlotRarityWeights(true);
        $slotDefs = [
            ['weights' => $commonWeights],
            ['weights' => $memberWeights],
            ['weights' => $specialWeights],
        ];
        foreach ($slotDefs as $i => $def) {
            $slotCardProbs[$i] = [];
            $slotRarityProbs[$i] = [];
            foreach (array_keys($allNos) as $no) {
                $p = tcgCardProbWeightedSlot($pools, $def['weights'], $no);
                if ($p > 0) {
                    $slotCardProbs[$i][$no] = $p;
                }
            }
            foreach ($def['weights'] as $entry) {
                $rp = tcgRarityProbWeightedSlot($pools, $def['weights'], $entry['r']);
                if ($rp > 0) {
                    $slotRarityProbs[$i][$entry['r']] = $rp;
                }
            }
        }
        $notes[] = 'DUO premium pack: 3 cards. Slot 1 N/R/L; slot 2 member kira (mostly R); slot 3 one special insert (N, or SRL/Energy/chase).';
        $notes[] = sprintf(
            'Each %d-pack box also contains 2 all-holo packs (not reflected in per-pack percentages).',
            tcgBoxPacksPerBox($box)
        );
        $notes[] = 'Approximate rates without box pity counters.';
        $notes[] = 'Box pity advances once per pack: ~3 SRL/box, ~1 PE+/box when no PE pool, scarce P+.';
    } elseif (($box['kind'] ?? '') === 'pb') {
        $commonWeights = tcgPbCommonSlotRarityWeights();
        $memberWeights = tcgPbMemberHoloSlotRarityWeights();
        $specialWeights = tcgPbSpecialHoloSlotRarityWeights(true);
        $slotDefs = [
            ['weights' => $commonWeights],
            ['weights' => $memberWeights],
            ['weights' => $specialWeights],
        ];
        foreach ($slotDefs as $i => $def) {
            $slotCardProbs[$i] = [];
            $slotRarityProbs[$i] = [];
            foreach (array_keys($allNos) as $no) {
                $p = tcgCardProbWeightedSlot($pools, $def['weights'], $no);
                if ($p > 0) {
                    $slotCardProbs[$i][$no] = $p;
                }
            }
            foreach ($def['weights'] as $entry) {
                $rp = tcgRarityProbWeightedSlot($pools, $def['weights'], $entry['r']);
                if ($rp > 0) {
                    $slotRarityProbs[$i][$entry['r']] = $rp;
                }
            }
        }
        $notes[] = 'Premium pack: 3 cards. Slot 1 N/R/L; slot 2 member kira (mostly R); slot 3 one special insert (N, or SRE/PE/chase).';
        $notes[] = sprintf(
            'Each %d-pack box also contains 2 all-holo packs (not reflected in per-pack percentages).',
            tcgBoxPacksPerBox($box)
        );
        $notes[] = 'Approximate rates without box pity counters.';
        $notes[] = 'Box pity advances once per pack: ~3 SRE/box, ~1 PE/box, scarce P+ — Energy/SRL cannot appear in every slot.';
    } else {
        $nPool = $pools['N'] ?? [];
        $rPool = $pools['R'] ?? [];
        $baseWeights = tcgBaseSlotRarityWeights();
        $foilWeights = tcgFoilSlotRarityWeights();
        $slotDefs = [
            ['pool' => $nPool],
            ['pool' => $nPool],
            ['pool' => $rPool],
            ['weights' => $baseWeights],
            ['weights' => $foilWeights],
        ];
        foreach ($slotDefs as $i => $def) {
            $slotCardProbs[$i] = [];
            $slotRarityProbs[$i] = [];
            if (isset($def['pool'])) {
                foreach ($def['pool'] as $no) {
                    $slotCardProbs[$i][$no] = tcgCardProbUniformPool($def['pool'], $no);
                }
                $rarity = tcgRarityForCardNo($def['pool'][0] ?? '', $pools);
                if ($rarity) {
                    $slotRarityProbs[$i][$rarity] = 1.0;
                }
            } else {
                foreach (array_keys($allNos) as $no) {
                    $p = tcgCardProbWeightedSlot($pools, $def['weights'], $no);
                    if ($p > 0) {
                        $slotCardProbs[$i][$no] = $p;
                    }
                }
                foreach ($def['weights'] as $entry) {
                    $rp = tcgRarityProbWeightedSlot($pools, $def['weights'], $entry['r']);
                    if ($rp > 0) {
                        $slotRarityProbs[$i][$entry['r']] = $rp;
                    }
                }
            }
        }
        $notes[] = 'Approximate rates without box pity counters. Slot 5 foil pity may improve premium pulls over many packs.';
        $notes[] = sprintf(
            'Box opens (%d packs) share pity with single packs for this set: ~1 RM / box, ~1 PE+ / box when available, Live pity after dry packs, rarer SEC/P+ over multiple boxes — similar to real Loveca box guarantees.',
            tcgBoxPacksPerBox($box)
        );
        if (!empty($pools['LLE'])) {
            $godPct = round(100 / TCG_GOD_PACK_ODDS, 4);
            $notes[] = sprintf('God Pack (~%s%%): all five cards are LLE when triggered.', rtrim(rtrim(number_format($godPct, 4, '.', ''), '0'), '.'));
        }
    }

    $rarityExpected = [];
    foreach ($slotRarityProbs as $byRarity) {
        foreach ($byRarity as $r => $p) {
            $rarityExpected[$r] = ($rarityExpected[$r] ?? 0.0) + $p;
        }
    }
    $rarityRates = [];
    foreach ($rarityExpected as $r => $expected) {
        $rarityRates[] = [
            'rarity' => $r,
            'percent' => round($expected / $packSize * 100, 4),
        ];
    }
    usort($rarityRates, static function ($a, $b) {
        return $b['percent'] <=> $a['percent'] ?: strcmp($a['rarity'], $b['rarity']);
    });

    $cardsOut = [];
    foreach (array_keys($allNos) as $no) {
        $pAny = 0.0;
        foreach ($slotCardProbs as $byCard) {
            $pSlot = $byCard[$no] ?? 0.0;
            if ($pSlot > 0) {
                $pAny = 1.0 - (1.0 - $pAny) * (1.0 - $pSlot);
            }
        }
        if ($pAny <= 0) {
            continue;
        }
        $c = $cardMap[$no] ?? ['card_no' => $no];
        $cardsOut[] = [
            'card_no' => $no,
            'name_en' => $c['name_en'] ?? $c['name'] ?? $no,
            'rarity' => $c['rarity'] ?? tcgRarityForCardNo($no, $pools) ?? '?',
            'image' => $c['image'] ?? null,
            'percent' => round($pAny * 100, 4),
        ];
    }
    usort($cardsOut, static function ($a, $b) {
        return $b['percent'] <=> $a['percent'] ?: strcmp($a['card_no'], $b['card_no']);
    });

    return [
        'box' => [
            'id' => $box['id'],
            'name_en' => $box['name_en'] ?? $box['id'],
            'pack_size' => $packSize,
            'packs_per_box' => tcgBoxPacksPerBox($box),
            'star_gems_pack_cost' => tcgStarGemsPackCost($box),
            'star_gems_box_cost' => tcgStarGemsBoxCost($box),
        ],
        'pack_size' => $packSize,
        'pool_size' => count($allNos),
        'rarity_rates' => $rarityRates,
        'cards' => $cardsOut,
        'notes' => $notes,
    ];
}

function tcgBuildBoxPools(array $cardsData, array $box): array {
    $filter = $box['filter'];
    $pools = [
        'N' => [], 'R' => [], 'R+' => [], 'P' => [], 'P+' => [], 'PP' => [],
        'L' => [], 'L+' => [], 'LLE' => [], 'PE' => [], 'PE+' => [],
        'SEC' => [], 'SECL' => [], 'SEC+' => [], 'SECE' => [], 'SECS' => [],
        'SRE' => [], 'SRL' => [], 'DUO' => [], 'AR' => [], 'RM' => [],
        'PR' => [], 'PR+' => [],
    ];
    foreach ($cardsData['cards'] ?? [] as $c) {
        if ($filter === 'PRカード') {
            // PR pool membership is decided by eligibility, not an exact booster_pack
            // match, so extra sets (e.g. CLHS01 clear pocket) can roll as PR cards.
            if (!tcgCardEligibleForPrBoosterPool($c)) {
                continue;
            }
        } elseif (($c['booster_pack'] ?? '') !== $filter) {
            continue;
        }
        $cardNo = $c['card_no'] ?? '';
        $r = tcgNormalizePoolRarity($c['rarity'] ?? 'N', $cardNo);
        if (!isset($pools[$r])) {
            $pools[$r] = [];
        }
        $pools[$r][] = $cardNo;
    }
    return $pools;
}

function tcgPickFromPool(array $pool): ?string {
    if (empty($pool)) {
        return null;
    }
    return $pool[array_rand($pool)];
}

function tcgPickWeightedRarity(array $pools, array $weights): ?string {
    $options = [];
    $total = 0;
    foreach ($weights as $entry) {
        $r = $entry['r'];
        if (!empty($pools[$r])) {
            $options[] = $entry;
            $total += $entry['w'];
        }
    }
    if ($total <= 0) {
        return null;
    }
    $roll = mt_rand(1, $total);
    $acc = 0;
    $chosenR = $options[0]['r'];
    foreach ($options as $opt) {
        $acc += $opt['w'];
        if ($roll <= $acc) {
            $chosenR = $opt['r'];
            break;
        }
    }
    return tcgPickFromPool($pools[$chosenR]);
}

function tcgPickBaseSlot(array $pools, ?array &$progress = null): ?string {
    if ($progress !== null) {
        $forced = tcgMaybeForceLivePick($pools, $progress);
        if ($forced !== null) {
            return $forced;
        }
    }
    $picked = tcgPickWeightedRarity($pools, tcgBaseSlotRarityWeights())
        ?: tcgPickFromPool($pools['N']) ?: tcgPickFromPool($pools['R']);
    return $picked;
}

function tcgIsLiveRarity(?string $rarity): bool {
    return in_array($rarity, ['L', 'L+', 'LLE'], true);
}

function tcgPickForcedLiveCard(array $pools): ?string {
    foreach (['L', 'L+', 'LLE'] as $r) {
        if (!empty($pools[$r])) {
            return tcgPickFromPool($pools[$r]);
        }
    }
    return null;
}

function tcgMaybeForceLivePick(array $pools, array &$progress): ?string {
    if (intval($progress['live_pity'] ?? 0) < 9) {
        return null;
    }
    $forced = tcgPickForcedLiveCard($pools);
    if ($forced !== null) {
        $progress['live_pity'] = 0;
    }
    return $forced;
}

function tcgNoteLivePullInPack(array $pulled, array $pools, array &$progress): void {
    foreach ($pulled as $no) {
        if (!$no) {
            continue;
        }
        if (tcgIsLiveRarity(tcgRarityForCardNo($no, $pools))) {
            $progress['live_pity'] = 0;
            return;
        }
    }
    $progress['live_pity'] = intval($progress['live_pity'] ?? 0) + 1;
}

function tcgApplyFoilPityReset(string $rarity, array &$progress): void {
    if ($rarity === 'P+') {
        $progress['pplus_pity'] = 0;
    }
    if ($rarity === 'PE' || $rarity === 'PE+') {
        $progress['pe_pity'] = 0;
    }
    if ($rarity === 'SRE' || $rarity === 'SRL') {
        $progress['sre_pity'] = 0;
    }
    if (in_array($rarity, ['SEC', 'SECL', 'SECE', 'SEC+', 'SECS', 'DUO'], true)) {
        $progress['sec_pity'] = 0;
    }
    if ($rarity === 'RM') {
        $progress['rm_pity'] = 0;
    }
    if (tcgIsLiveRarity($rarity)) {
        $progress['live_pity'] = 0;
    }
}

function tcgRarityForCardNo(string $cardNo, array $pools): ?string {
    foreach ($pools as $rarity => $nos) {
        if (in_array($cardNo, $nos, true)) {
            return $rarity;
        }
    }
    return null;
}

/** Tier 3 standard pack foils + Tier 2 premium + Tier 1 master chases (slot 5). */
function tcgPickGuaranteedFoil(array $pools, array &$progress, int $packsPerBox = TCG_PACKS_PER_BOX): ?string {
    $forced = tcgMaybeForceLivePick($pools, $progress);
    if ($forced !== null) {
        return $forced;
    }
    $progress['pplus_pity'] = intval($progress['pplus_pity']) + 1;
    $progress['pe_pity'] = intval($progress['pe_pity']) + 1;
    $progress['sec_pity'] = intval($progress['sec_pity']) + 1;
    $progress['rm_pity'] = intval($progress['rm_pity']) + 1;

    if ($progress['rm_pity'] >= $packsPerBox && !empty($pools['RM'])) {
        $progress['rm_pity'] = 0;
        return tcgPickFromPool($pools['RM']);
    }
    if ($progress['sec_pity'] >= $packsPerBox * 12) {
        $secPool = array_merge(
            $pools['SECE'] ?? [],
            $pools['SEC'] ?? [],
            $pools['SECL'] ?? [],
            $pools['SEC+'] ?? []
        );
        if (!empty($secPool)) {
            $progress['sec_pity'] = 0;
            $picked = tcgPickFromPool($secPool);
            if ($picked) {
                tcgApplyFoilPityReset(tcgRarityForCardNo($picked, $pools) ?? 'SEC', $progress);
            }
            return $picked;
        }
    }
    if ($progress['pe_pity'] >= $packsPerBox && !empty($pools['PE+'])) {
        $progress['pe_pity'] = 0;
        return tcgPickFromPool($pools['PE+']);
    }
    if ($progress['pplus_pity'] >= $packsPerBox * 5 && !empty($pools['P+'])) {
        $progress['pplus_pity'] = 0;
        return tcgPickFromPool($pools['P+']);
    }

    $picked = tcgPickWeightedRarity($pools, tcgFoilSlotRarityWeights());

    if (!$picked) {
        foreach (['P', 'PE', 'RE', 'L+', 'P+', 'PE+'] as $r) {
            if (!empty($pools[$r])) {
                return tcgPickFromPool($pools[$r]);
            }
        }
        return null;
    }

    $rarity = tcgRarityForCardNo($picked, $pools);
    if ($rarity) {
        tcgApplyFoilPityReset($rarity, $progress);
    }
    return $picked;
}

function tcgGodPackLleLineup(string $boxId, array $llePool): array {
    $lineups = [
        'bp_vol1' => [
            'PL!-bp1-000-LLE',
            'PL!HS-bp1-000-LLE',
            'PL!N-bp1-000-LLE',
            'PL!S-bp1-000-LLE',
            'PL!SP-bp1-000-LLE',
        ],
    ];
    if (isset($lineups[$boxId])) {
        $set = array_values(array_filter($lineups[$boxId], static fn($no) => in_array($no, $llePool, true)));
        if (count($set) >= TCG_PACK_SIZE) {
            return array_slice($set, 0, TCG_PACK_SIZE);
        }
    }
    $pool = $llePool;
    shuffle($pool);
    return array_slice($pool, 0, min(TCG_PACK_SIZE, count($pool)));
}

function tcgRollGodPack(array $pools, string $boxId): ?array {
    if (empty($pools['LLE'])) {
        return null;
    }
    if (mt_rand(1, TCG_GOD_PACK_ODDS) !== 1) {
        return null;
    }
    $slots = tcgGodPackLleLineup($boxId, $pools['LLE']);
    if (count($slots) < TCG_PACK_SIZE) {
        return null;
    }
    return $slots;
}

/** PR Card Pack — five promo pulls (no commons/foil structure; pool is PR / PR+ only). */
function tcgRollPrPack(array $pools): array {
    $prPool = $pools['PR'] ?? [];
    $prPlusPool = $pools['PR+'] ?? [];
    if (empty($prPool) && empty($prPlusPool)) {
        throw new Exception('PR card pool is empty');
    }
    $fallback = static function () use ($prPool, $prPlusPool): ?string {
        return tcgPickFromPool($prPool) ?: tcgPickFromPool($prPlusPool);
    };
    $slots = [];
    for ($i = 0; $i < TCG_PACK_SIZE - 1; $i++) {
        $slots[] = $fallback();
    }
    $slots[] = tcgPickWeightedRarity($pools, tcgPrFifthSlotRarityWeights()) ?: $fallback();
    return array_values(array_filter($slots));
}

function tcgGetBoxProgress(string $discordId, string $boxId): array {
    $db = tcgDb();
    $stmt = $db->prepare('SELECT * FROM tcg_box_progress WHERE discord_id = ? AND box_id = ?');
    $stmt->execute([$discordId, $boxId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $row['rm_pity'] = intval($row['rm_pity'] ?? 0);
        $row['live_pity'] = intval($row['live_pity'] ?? 0);
        $row['sre_pity'] = intval($row['sre_pity'] ?? 0);
        return $row;
    }
    $db->prepare('INSERT INTO tcg_box_progress (discord_id, box_id) VALUES (?, ?)')
        ->execute([$discordId, $boxId]);
    return [
        'discord_id' => $discordId,
        'box_id' => $boxId,
        'packs_in_box' => 0,
        'boxes_opened' => 0,
        'pe_pity' => 0,
        'pplus_pity' => 0,
        'sec_pity' => 0,
        'rm_pity' => 0,
        'live_pity' => 0,
        'sre_pity' => 0,
    ];
}

function tcgSaveBoxProgress(array $progress): void {
    $db = tcgDb();
    // Belt-and-suspenders: new pity columns must exist before INSERT lists them.
    tcgDbEnsureColumn($db, 'tcg_box_progress', 'rm_pity', 'INTEGER NOT NULL DEFAULT 0');
    tcgDbEnsureColumn($db, 'tcg_box_progress', 'live_pity', 'INTEGER NOT NULL DEFAULT 0');
    tcgDbEnsureColumn($db, 'tcg_box_progress', 'sre_pity', 'INTEGER NOT NULL DEFAULT 0');
    $db->prepare('INSERT INTO tcg_box_progress
        (discord_id, box_id, packs_in_box, boxes_opened, pe_pity, pplus_pity, sec_pity, rm_pity, live_pity, sre_pity)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(discord_id, box_id) DO UPDATE SET
            packs_in_box = excluded.packs_in_box,
            boxes_opened = excluded.boxes_opened,
            pe_pity = excluded.pe_pity,
            pplus_pity = excluded.pplus_pity,
            sec_pity = excluded.sec_pity,
            rm_pity = excluded.rm_pity,
            live_pity = excluded.live_pity,
            sre_pity = excluded.sre_pity')
        ->execute([
            $progress['discord_id'],
            $progress['box_id'],
            intval($progress['packs_in_box']),
            intval($progress['boxes_opened']),
            intval($progress['pe_pity']),
            intval($progress['pplus_pity']),
            intval($progress['sec_pity']),
            intval($progress['rm_pity'] ?? 0),
            intval($progress['live_pity'] ?? 0),
            intval($progress['sre_pity'] ?? 0),
        ]);
}

function tcgSyncWelcomeBonusState(string $discordId, array $row, string $today): array {
    $db = tcgDb();
    $lastDate = $row['last_open_date'] ?? null;
    $openedToday = ($lastDate === $today) ? intval($row['packs_opened_today']) : 0;
    $flagUsed = intval($row['first_day_bonus_used']) === 1;

    // Welcome = up to TCG_WELCOME_DAY_PACK_LIMIT on the first calendar day you open boosters only.
    $welcomeEligible = !$flagUsed && ($lastDate === null || $lastDate === $today);

    $markUsed = false;
    if (!$flagUsed) {
        if ($lastDate !== null && $lastDate !== $today) {
            // A prior JST day already passed — welcome window closed even if they opened < quota then.
            $welcomeEligible = false;
            $markUsed = true;
        } elseif ($lastDate === $today && $openedToday >= TCG_WELCOME_DAY_PACK_LIMIT) {
            // Finished (or exceeded) welcome quota today.
            $welcomeEligible = false;
            $markUsed = true;
        }
    }

    if ($markUsed) {
        $db->prepare('UPDATE tcg_daily_state SET first_day_bonus_used = 1 WHERE discord_id = ?')
            ->execute([$discordId]);
    }

    $limit = $welcomeEligible ? TCG_WELCOME_DAY_PACK_LIMIT : TCG_DAILY_PACK_LIMIT;
    return [
        'date_jst' => $today,
        'date_utc' => $today, // legacy key; value is JST calendar date
        'limit' => $limit,
        'opened_today' => $openedToday,
        'remaining' => max(0, $limit - $openedToday),
        'first_day_bonus' => $welcomeEligible,
    ];
}

function tcgDailyOpenAllowance(string $discordId): array {
    $db = tcgDb();
    $today = tcgTodayJst();
    $stmt = $db->prepare('SELECT * FROM tcg_daily_state WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $db->prepare('INSERT INTO tcg_daily_state (discord_id) VALUES (?)')->execute([$discordId]);
        $row = ['last_open_date' => null, 'packs_opened_today' => 0, 'first_day_bonus_used' => 0];
    }
    return tcgSyncWelcomeBonusState($discordId, $row, $today);
}

function tcgRecordDailyOpen(string $discordId): void {
    $db = tcgDb();
    $today = tcgTodayJst();
    $allow = tcgDailyOpenAllowance($discordId);
    if ($allow['remaining'] <= 0) {
        throw new Exception('No booster packs remaining today', 400);
    }
    $opened = $allow['opened_today'] + 1;
    $markFirstDone = ($allow['first_day_bonus'] && $opened >= $allow['limit']) ? 1 : 0;
    if ($allow['opened_today'] === 0) {
        $db->prepare('UPDATE tcg_daily_state SET last_open_date = ?, packs_opened_today = 1,
            first_day_bonus_used = CASE WHEN ? = 1 THEN 1 ELSE first_day_bonus_used END
            WHERE discord_id = ?')
            ->execute([$today, $markFirstDone, $discordId]);
    } else {
        $db->prepare('UPDATE tcg_daily_state SET packs_opened_today = packs_opened_today + 1,
            first_day_bonus_used = CASE WHEN ? = 1 THEN 1 ELSE first_day_bonus_used END
            WHERE discord_id = ?')
            ->execute([$markFirstDone, $discordId]);
    }
    if ($markFirstDone) {
        $db->prepare('UPDATE tcg_daily_state SET first_day_bonus_used = 1 WHERE discord_id = ?')
            ->execute([$discordId]);
    }
}

/** Undo one daily open charge for the current JST day (failed open after charge). */
function tcgRefundDailyOpen(string $discordId): void {
    $db = tcgDb();
    $today = tcgTodayJst();
    $stmt = $db->prepare('SELECT last_open_date, packs_opened_today FROM tcg_daily_state WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['last_open_date'] ?? null) !== $today) {
        return;
    }
    $opened = max(0, intval($row['packs_opened_today'] ?? 0) - 1);
    $db->prepare('UPDATE tcg_daily_state SET packs_opened_today = ? WHERE discord_id = ?')
        ->execute([$opened, $discordId]);
}

/** Roll one booster pack (pity/box progress persisted; no collection or daily charge). */
function tcgRollBoosterPack(string $discordId, string $boxId, array $cardsData): array {
    $box = tcgBoosterBoxById($boxId);
    if (!$box) {
        throw new Exception('Unknown booster box', 400);
    }
    $pools = tcgBuildBoxPools($cardsData, $box);
    $progress = tcgGetBoxProgress($discordId, $boxId);
    $packsPerBox = tcgBoxPacksPerBox($box);
    $godPack = false;
    $slots = [];

    if (($box['kind'] ?? '') === 'pr') {
        $slots = tcgRollPrPack($pools);
    } elseif (($box['kind'] ?? '') === 'pb_duo' || ($box['kind'] ?? '') === 'pb') {
        $packIndex = intval($progress['packs_in_box']) + 1;
        $boxNumber = intval($progress['boxes_opened']) + 1;
        [$holoA, $holoB] = tcgPbDuoAllHoloPackIndices($discordId, $boxId, $boxNumber, $packsPerBox);
        $allHoloPack = ($packIndex === $holoA || $packIndex === $holoB);
        $slots = (($box['kind'] ?? '') === 'pb_duo')
            ? tcgRollPbDuoPack($pools, $progress, $packsPerBox, $allHoloPack)
            : tcgRollPbPack($pools, $progress, $packsPerBox, $allHoloPack);
    } else {
        $godSlots = tcgRollGodPack($pools, $boxId);
        if ($godSlots !== null) {
            $godPack = true;
            $slots = $godSlots;
        } else {
            for ($i = 0; $i < 2; $i++) {
                $slots[] = tcgPickFromPool($pools['N']) ?: tcgPickFromPool($pools['R']);
            }
            $slots[] = tcgPickFromPool($pools['R']) ?: tcgPickFromPool($pools['N']);
            $slots[] = tcgPickBaseSlot($pools, $progress);
            $foil = tcgPickGuaranteedFoil($pools, $progress, $packsPerBox);
            $slots[] = $foil ?: tcgPickFromPool($pools['P']) ?: tcgPickFromPool($pools['PE']);
        }
    }

    $progress['packs_in_box'] = intval($progress['packs_in_box']) + 1;
    if ($progress['packs_in_box'] >= $packsPerBox) {
        $progress['packs_in_box'] = 0;
        $progress['boxes_opened'] = intval($progress['boxes_opened']) + 1;
    }

    $pulled = [];
    foreach ($slots as $no) {
        if ($no) {
            $pulled[] = $no;
        }
    }
    if (($box['kind'] ?? '') !== 'pr' && ($box['kind'] ?? '') !== 'pb_duo' && ($box['kind'] ?? '') !== 'pb' && !$godPack) {
        tcgNoteLivePullInPack($pulled, $pools, $progress);
    }
    tcgSaveBoxProgress($progress);

    return [
        'box' => ['id' => $box['id'], 'name_en' => $box['name_en']],
        'card_nos' => $pulled,
        'god_pack' => $godPack,
        'pack_wrapper' => tcgPickPackWrapper($box),
        'pack_style' => $box['pack_style'] ?? 'photo',
        'box_progress' => [
            'packs_in_box' => intval($progress['packs_in_box']),
            'boxes_opened' => intval($progress['boxes_opened']),
        ],
    ];
}

function tcgFormatBoosterOpenCards(array $cardNos, array $pullMeta, array $cardMap): array {
    $cardsOut = [];
    foreach ($cardNos as $i => $no) {
        $meta = $pullMeta[$i] ?? ['converted' => false, 'star_gems' => 0];
        $base = $cardMap[$no] ?? ['card_no' => $no];
        $cardsOut[] = array_merge($base, [
            'converted' => !empty($meta['converted']),
            'star_gems' => intval($meta['star_gems'] ?? 0),
            'seal_tier' => isset($meta['seal_tier']) ? (string)$meta['seal_tier'] : null,
            'seals' => intval($meta['seals'] ?? 0),
        ]);
    }
    return $cardsOut;
}

function tcgOpenBoosterPack(string $discordId, string $boxId, array $cardsData, string $payment = 'daily', string $dupeReward = 'gems'): array {
    $box = tcgBoosterBoxById($boxId);
    if (!$box) {
        throw new Exception('Unknown booster box', 400);
    }
    $cardMap = tcgBuildCardMap($cardsData);
    $payment = trim(strtolower($payment));
    if ($payment === '' || $payment === 'auto') {
        $allow = tcgDailyOpenAllowance($discordId);
        $payment = ($allow['remaining'] > 0) ? 'daily' : 'gems';
    }

    if ($payment === 'gems_box') {
        return tcgOpenBoosterBoxWithGems($discordId, $boxId, $cardsData, $dupeReward);
    }

    // Pre-check payment before rolling so a roll/schema failure cannot burn a daily.
    $gemsSpent = 0;
    $packCost = 0;
    if ($payment === 'daily') {
        $allow = tcgDailyOpenAllowance($discordId);
        if ($allow['remaining'] <= 0) {
            throw new Exception('No booster packs remaining today', 400);
        }
    } elseif ($payment === 'gems') {
        $packCost = tcgStarGemsPackCost($box);
        if (tcgGetStarGems($discordId) < $packCost) {
            throw new Exception('Not enough Star Gems', 400);
        }
    } else {
        throw new Exception('Invalid booster payment mode', 400);
    }

    $roll = tcgRollBoosterPack($discordId, $boxId, $cardsData);

    if ($payment === 'daily') {
        tcgRecordDailyOpen($discordId);
    } else {
        tcgDeductStarGems($discordId, $packCost);
        $gemsSpent = $packCost;
    }

    try {
        $gemResult = tcgDbRetry(function () use ($discordId, $roll, $cardMap, $dupeReward) {
            return tcgApplyBoosterPullWithGems($discordId, $roll['card_nos'], $cardMap, $dupeReward);
        });
    } catch (Throwable $e) {
        if ($payment === 'daily') {
            tcgRefundDailyOpen($discordId);
        } elseif ($gemsSpent > 0) {
            tcgAddStarGems($discordId, $gemsSpent);
        }
        throw $e;
    }

    return [
        'box' => $roll['box'],
        'cards' => tcgFormatBoosterOpenCards($roll['card_nos'], $gemResult['pulls'], $cardMap),
        'card_nos' => $roll['card_nos'],
        'pulls' => $gemResult['pulls'],
        'god_pack' => $roll['god_pack'],
        'pack_wrapper' => $roll['pack_wrapper'],
        'pack_style' => $roll['pack_style'],
        'payment' => $payment,
        'star_gems_spent' => $gemsSpent,
        'star_gems_earned' => $gemResult['star_gems_earned'],
        'star_gems' => $gemResult['star_gems'],
        'dupe_reward' => tcgNormalizeDupeReward($dupeReward),
        'seals_earned' => $gemResult['seals_earned'] ?? [],
        'seals' => $gemResult['seals'] ?? null,
        'daily' => tcgDailyOpenAllowance($discordId),
        'box_progress' => $roll['box_progress'],
        'mode' => 'pack',
    ];
}

/**
 * A booster box open (10 packs standard, 20 premium) always holds at least one PE or PE+.
 * The rolling pe_pity counter alone can carry over between opens, so if none landed,
 * the last plain foil (P / RE) in a non-God pack becomes a PE+ (PE when the set has none).
 */
function tcgEnsureBoxOpenPeGuarantee(array &$rolls, array $pools, string $discordId, string $boxId): void {
    $pePool = !empty($pools['PE+']) ? $pools['PE+'] : ($pools['PE'] ?? []);
    if ($pePool === []) {
        return;
    }
    foreach ($rolls as $roll) {
        foreach ($roll['card_nos'] as $no) {
            $r = tcgRarityForCardNo($no, $pools);
            if ($r === 'PE' || $r === 'PE+') {
                return;
            }
        }
    }
    $target = null;
    for ($p = count($rolls) - 1; $p >= 0 && $target === null; $p--) {
        if (!empty($rolls[$p]['god_pack']) || $rolls[$p]['card_nos'] === []) {
            continue;
        }
        $slot = count($rolls[$p]['card_nos']) - 1;
        $r = tcgRarityForCardNo($rolls[$p]['card_nos'][$slot], $pools);
        if ($r === 'P' || $r === 'RE') {
            $target = [$p, $slot];
        }
    }
    if ($target === null) {
        // No plain foil to swap: take the last non-God pack's Normal/Rare slot instead.
        for ($p = count($rolls) - 1; $p >= 0 && $target === null; $p--) {
            if (empty($rolls[$p]['god_pack']) && $rolls[$p]['card_nos'] !== []) {
                $target = [$p, 0];
            }
        }
    }
    if ($target === null) {
        return;
    }
    $picked = tcgPickFromPool($pePool);
    if (!$picked) {
        return;
    }
    [$p, $slot] = $target;
    $rolls[$p]['card_nos'][$slot] = $picked;
    $progress = tcgGetBoxProgress($discordId, $boxId);
    $progress['pe_pity'] = min(intval($progress['pe_pity']), count($rolls) - 1 - $p);
    tcgSaveBoxProgress($progress);
}

function tcgOpenBoosterBoxWithGems(string $discordId, string $boxId, array $cardsData, string $dupeReward = 'gems'): array {
    $box = tcgBoosterBoxById($boxId);
    if (!$box) {
        throw new Exception('Unknown booster box', 400);
    }
    if (($box['kind'] ?? '') === 'pr') {
        throw new Exception('PR Card Pack cannot be opened as a full booster box');
    }
    $boxCost = tcgStarGemsBoxCost($box);
    if (tcgGetStarGems($discordId) < $boxCost) {
        throw new Exception('Not enough Star Gems', 400);
    }
    $cardMap = tcgBuildCardMap($cardsData);
    $packsPerBox = tcgBoxPacksPerBox($box);

    // Roll + apply every pack before charging so a schema/roll/apply failure cannot burn gems.
    $rolls = [];
    for ($p = 0; $p < $packsPerBox; $p++) {
        $rolls[] = tcgRollBoosterPack($discordId, $boxId, $cardsData);
    }
    tcgEnsureBoxOpenPeGuarantee($rolls, tcgBuildBoxPools($cardsData, $box), $discordId, $boxId);

    $packsOut = [];
    $allCardNos = [];
    $allPullMeta = [];
    $totalGemsEarned = 0;
    $totalSealsEarned = [];
    $lastSeals = null;
    $godPackCount = 0;

    foreach ($rolls as $p => $roll) {
        if (!empty($roll['god_pack'])) {
            $godPackCount++;
        }
        $gemResult = tcgDbRetry(function () use ($discordId, $roll, $cardMap, $dupeReward) {
            return tcgApplyBoosterPullWithGems($discordId, $roll['card_nos'], $cardMap, $dupeReward);
        });
        $totalGemsEarned += $gemResult['star_gems_earned'];
        foreach ($gemResult['seals_earned'] ?? [] as $sealTier => $sealAmount) {
            $totalSealsEarned[$sealTier] = ($totalSealsEarned[$sealTier] ?? 0) + intval($sealAmount);
        }
        $lastSeals = $gemResult['seals'] ?? $lastSeals;
        $packCards = tcgFormatBoosterOpenCards($roll['card_nos'], $gemResult['pulls'], $cardMap);
        $packsOut[] = [
            'index' => $p + 1,
            'cards' => $packCards,
            'card_nos' => $roll['card_nos'],
            'pulls' => $gemResult['pulls'],
            'god_pack' => $roll['god_pack'],
            'pack_wrapper' => $roll['pack_wrapper'],
            'pack_style' => $roll['pack_style'],
        ];
        foreach ($roll['card_nos'] as $i => $no) {
            $allCardNos[] = $no;
            $allPullMeta[] = $gemResult['pulls'][$i] ?? ['converted' => false, 'star_gems' => 0];
        }
    }

    tcgDeductStarGems($discordId, $boxCost);

    $progress = tcgGetBoxProgress($discordId, $boxId);

    return [
        'box' => ['id' => $box['id'], 'name_en' => $box['name_en']],
        'mode' => 'box',
        'packs' => $packsOut,
        'cards' => tcgFormatBoosterOpenCards($allCardNos, $allPullMeta, $cardMap),
        'card_nos' => $allCardNos,
        'pulls' => $allPullMeta,
        'god_pack' => $godPackCount > 0,
        'god_pack_count' => $godPackCount,
        'payment' => 'gems_box',
        'star_gems_spent' => $boxCost,
        'star_gems_earned' => $totalGemsEarned,
        'star_gems' => tcgGetStarGems($discordId),
        'dupe_reward' => tcgNormalizeDupeReward($dupeReward),
        'seals_earned' => $totalSealsEarned,
        'seals' => $lastSeals,
        'daily' => tcgDailyOpenAllowance($discordId),
        'box_progress' => [
            'packs_in_box' => intval($progress['packs_in_box']),
            'boxes_opened' => intval($progress['boxes_opened']),
        ],
    ];
}

function tcgGetStarterDeckLists(string $starterKey, array $cardsData): array {
    if (!in_array($starterKey, tcgStarterDeckKeys(), true)) {
        throw new Exception('Invalid starter deck');
    }
    $deck = $cardsData['starter_decks'][$starterKey] ?? null;
    if (!$deck) {
        throw new Exception('Starter deck not found in card data');
    }
    return [
        'main_deck' => array_values($deck['main_deck'] ?? []),
        'energy_deck' => array_values($deck['energy_deck'] ?? []),
        'name' => tcgStarterLabel($starterKey),
    ];
}

/** JP booster_pack label for an official start-deck product (from a main-deck catalog row). */
function tcgStarterDeckBoosterPack(string $starterKey, array $cardsData): string {
    try {
        $lists = tcgGetStarterDeckLists($starterKey, $cardsData);
    } catch (Throwable $e) {
        return '';
    }
    $map = [];
    foreach ($cardsData['cards'] ?? [] as $c) {
        $no = (string)($c['card_no'] ?? '');
        if ($no !== '') {
            $map[$no] = $c;
        }
    }
    foreach ($lists['main_deck'] ?? [] as $no) {
        $pack = trim((string)($map[$no]['booster_pack'] ?? ''));
        if ($pack !== '') {
            return $pack;
        }
    }
    return '';
}

/**
 * Parallel P character Energy cards printed with a start deck (retail random inserts).
 * @return list<string>
 */
function tcgStarterParallelPromoCardNos(string $starterKey, array $cardsData): array {
    $pack = tcgStarterDeckBoosterPack($starterKey, $cardsData);
    if ($pack === '') {
        return [];
    }
    $nos = [];
    foreach ($cardsData['cards'] ?? [] as $c) {
        if (!is_array($c)) {
            continue;
        }
        if (($c['booster_pack'] ?? '') !== $pack) {
            continue;
        }
        if (($c['card_type'] ?? '') !== 'エネルギー') {
            continue;
        }
        $r = tcgNormalizePoolRarity((string)($c['rarity'] ?? ''), (string)($c['card_no'] ?? ''));
        if ($r !== 'P' && $r !== 'P+') {
            continue;
        }
        $no = trim((string)($c['card_no'] ?? ''));
        if ($no !== '') {
            $nos[$no] = true;
        }
    }
    $list = array_keys($nos);
    sort($list);
    return $list;
}

/**
 * Fixed start-deck list plus Parallel P Energies (sticker shop / seal convert).
 * @return list<string>
 */
function tcgStarterShopCardNos(string $starterKey, array $cardsData): array {
    $lists = tcgGetStarterDeckLists($starterKey, $cardsData);
    $nos = [];
    foreach (array_merge($lists['main_deck'] ?? [], $lists['energy_deck'] ?? []) as $no) {
        $no = (string)$no;
        if ($no !== '') {
            $nos[$no] = true;
        }
    }
    foreach (tcgStarterParallelPromoCardNos($starterKey, $cardsData) as $no) {
        $nos[$no] = true;
    }
    return array_keys($nos);
}

/**
 * Pick distinct random Parallel P Energies (no replacement). Fewer if the pool is smaller.
 * @return list<string>
 */
function tcgPickStarterParallelPromos(
    string $starterKey,
    array $cardsData,
    int $count = TCG_STARTER_PARALLEL_PROMO_COUNT
): array {
    $pool = tcgStarterParallelPromoCardNos($starterKey, $cardsData);
    if ($pool === [] || $count <= 0) {
        return [];
    }
    if (count($pool) <= $count) {
        shuffle($pool);
        return array_values($pool);
    }
    $picks = [];
    $remaining = $pool;
    for ($i = 0; $i < $count; $i++) {
        $idx = array_rand($remaining);
        $picks[] = $remaining[$idx];
        array_splice($remaining, (int)$idx, 1);
    }
    return $picks;
}

/** @return list<string> card nos added */
function tcgGrantStarterParallelPromos(string $discordId, string $starterKey, array $cardsData): array {
    $picks = tcgPickStarterParallelPromos($starterKey, $cardsData);
    if ($picks !== []) {
        tcgAddCardsToCollection($discordId, $picks);
    }
    return $picks;
}

function tcgReadCardsDataFile(): array {
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }
    $path = __DIR__ . '/cards.json';
    if (!file_exists($path)) {
        $cached = ['cards' => [], 'starter_decks' => []];
        return $cached;
    }
    $cached = json_decode(file_get_contents($path), true) ?: ['cards' => [], 'starter_decks' => []];
    return $cached;
}

function tcgUserUsesRankedStarterEquip(string $discordId): bool {
    $db = tcgDb();
    $stmt = $db->prepare('SELECT ranked_equipped_starter, starter_deck, ranked_starter_key FROM tcg_users WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || intval($row['ranked_equipped_starter'] ?? 0) !== 1) {
        return false;
    }
    $key = trim((string)($row['ranked_starter_key'] ?? ''));
    if ($key === '') {
        $key = trim((string)($row['starter_deck'] ?? ''));
    }
    return $key !== '';
}

function tcgClearRankedStarterEquip(string $discordId): void {
    tcgDb()->prepare('UPDATE tcg_users SET ranked_equipped_starter = 0, ranked_starter_key = NULL, updated_at = ? WHERE discord_id = ?')
        ->execute([time(), $discordId]);
}

function tcgSetRankedStarterEquip(string $discordId, ?string $starterKey = null): void {
    $db = tcgDb();
    $stmt = $db->prepare('SELECT starter_deck FROM tcg_users WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $primary = trim((string)($row['starter_deck'] ?? ''));
    $key = $starterKey !== null && $starterKey !== '' ? trim($starterKey) : $primary;
    if ($key === '') {
        throw new Exception('No starter deck on this account');
    }
    require_once __DIR__ . '/game_mode.php';
    if (!in_array($key, tcgStarterDeckKeys(), true)) {
        throw new Exception('Unknown starter deck');
    }
    if (!in_array($key, tcgOwnedStarterKeys($discordId), true)) {
        throw new Exception('You do not own that starter deck');
    }
    $db->prepare('UPDATE tcg_deck_presets SET equipped = 0 WHERE discord_id = ?')->execute([$discordId]);
    $db->prepare('UPDATE tcg_users SET ranked_equipped_starter = 1, ranked_starter_key = ?, updated_at = ? WHERE discord_id = ?')
        ->execute([$key, time(), $discordId]);
}

/** Ranked loadout: equipped preset, or owned starter when ranked_equipped_starter is set. */
function tcgGetEquippedDeckRow(string $discordId): ?array {
    if (tcgUserUsesRankedStarterEquip($discordId)) {
        $db = tcgDb();
        $stmt = $db->prepare('SELECT starter_deck, ranked_starter_key FROM tcg_users WHERE discord_id = ?');
        $stmt->execute([$discordId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $key = trim((string)($user['ranked_starter_key'] ?? ''));
        if ($key === '') {
            $key = trim((string)($user['starter_deck'] ?? ''));
        }
        if ($key === '') {
            return null;
        }
        $lists = tcgGetStarterDeckLists($key, tcgReadCardsDataFile());
        return [
            'slot' => null,
            'name' => $lists['name'],
            'main_deck' => json_encode(array_values($lists['main_deck'])),
            'energy_deck' => json_encode(array_values($lists['energy_deck'])),
            'equipped' => 1,
            'source' => 'starter',
            'starter_key' => $key,
        ];
    }
    $db = tcgDb();
    $stmt = $db->prepare('SELECT * FROM tcg_deck_presets WHERE discord_id = ? AND equipped = 1 LIMIT 1');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $row['source'] = 'preset';
    return $row;
}

/**
 * If the equipped custom preset is no longer legal (copy limits, size, ownership),
 * clear it so the player can edit. Starter loadouts are left equipped.
 */
function tcgUnequipIllegalEquippedLoadout(string $discordId): bool {
    $row = tcgGetEquippedDeckRow($discordId);
    if (!$row || (($row['source'] ?? '') === 'starter')) {
        return false;
    }
    $main = json_decode((string)($row['main_deck'] ?? '[]'), true) ?: [];
    $energy = json_decode((string)($row['energy_deck'] ?? '[]'), true) ?: [];
    $owned = tcgGetCollectionMap($discordId);
    $v = tcgValidateDeckLists($main, $energy, tcgBuildCardMap(tcgLoadCardsData()), $owned);
    if ($v['valid']) {
        return false;
    }
    tcgDb()->prepare('UPDATE tcg_deck_presets SET equipped = 0 WHERE discord_id = ?')->execute([$discordId]);
    return true;
}

function tcgWriteDeckPreset(string $discordId, int $slot, string $name, array $main, array $energy, ?bool $equip = null): void {
    if (!defined('TCG_MAX_DECK_PRESETS')) {
        define('TCG_MAX_DECK_PRESETS', 10);
    }
    if ($slot < 1 || $slot > TCG_MAX_DECK_PRESETS) {
        throw new Exception('Deck slot must be 1–' . TCG_MAX_DECK_PRESETS, 400);
    }
    tcgDbRetry(function () use ($discordId, $slot, $name, $main, $energy, $equip) {
        $db = tcgDb();
        $now = time();
        $equipFlag = $equip;
        if ($equipFlag === null) {
            $stmt = $db->prepare('SELECT equipped FROM tcg_deck_presets WHERE discord_id = ? AND slot = ?');
            $stmt->execute([$discordId, $slot]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $equipFlag = $row ? (intval($row['equipped']) === 1) : ($slot === 1);
        }
        if ($equipFlag) {
            $db->prepare('UPDATE tcg_deck_presets SET equipped = 0 WHERE discord_id = ?')->execute([$discordId]);
            tcgClearRankedStarterEquip($discordId);
        }
        $db->prepare('INSERT INTO tcg_deck_presets (discord_id, slot, name, main_deck, energy_deck, equipped, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(discord_id, slot) DO UPDATE SET
                name = excluded.name,
                main_deck = excluded.main_deck,
                energy_deck = excluded.energy_deck,
                equipped = excluded.equipped,
                updated_at = excluded.updated_at')
            ->execute([
                $discordId, $slot, $name,
                json_encode(array_values($main)),
                json_encode(array_values($energy)),
                $equipFlag ? 1 : 0,
                $now,
            ]);
    });
}

function tcgSaveStarterPreset(string $discordId, string $starterKey, array $cardsData, int $slot = 1, bool $equip = true): void {
    $lists = tcgGetStarterDeckLists($starterKey, $cardsData);
    $cardMap = tcgBuildCardMap($cardsData);
    // Official starter catalog lists — do not require current collection ownership.
    $validation = tcgValidateDeckLists($lists['main_deck'], $lists['energy_deck'], $cardMap, null);
    if (!$validation['valid']) {
        throw new Exception('Starter deck validation failed: ' . implode('; ', $validation['errors']));
    }
    tcgWriteDeckPreset($discordId, $slot, $lists['name'], $lists['main_deck'], $lists['energy_deck'], $equip);
}

function tcgEnsureStarterPresetSlot1(string $discordId, string $starterKey, array $cardsData): bool {
    if ($starterKey === '') {
        return false;
    }
    $db = tcgDb();
    $stmt = $db->prepare('SELECT slot, main_deck, energy_deck FROM tcg_deck_presets WHERE discord_id = ? AND slot = 1');
    $stmt->execute([$discordId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $main = json_decode($row['main_deck'], true) ?: [];
        $energy = json_decode($row['energy_deck'], true) ?: [];
        if (count($main) + count($energy) > 0) {
            return false;
        }
    }
    tcgSaveStarterPreset($discordId, $starterKey, $cardsData, 1, true);
    return true;
}

function tcgGrantStarterDeck(string $discordId, string $starterKey, array $cardsData): array {
    if (!in_array($starterKey, tcgStarterDeckKeys(), true)) {
        throw new Exception('Invalid starter deck');
    }
    $deck = $cardsData['starter_decks'][$starterKey] ?? null;
    if (!$deck) {
        throw new Exception('Starter deck not found in card data');
    }
    $all = array_merge($deck['main_deck'] ?? [], $deck['energy_deck'] ?? []);
    tcgAddCardsToCollection($discordId, $all);
    $promos = tcgGrantStarterParallelPromos($discordId, $starterKey, $cardsData);
    tcgSaveStarterPreset($discordId, $starterKey, $cardsData, 1);
    $db = tcgDb();
    $db->prepare('UPDATE tcg_users SET starter_deck = ?, updated_at = ? WHERE discord_id = ?')
        ->execute([$starterKey, time(), $discordId]);
    tcgRecordStarterOwned($discordId, $starterKey, 'initial');
    return [
        'starter_deck' => $starterKey,
        'label' => $deck['name_en'] ?? $deck['name'] ?? $starterKey,
        'cards_granted' => count($all) + count($promos),
        'promo_cards' => $promos,
        'preset_slot' => 1,
    ];
}

/** Seed ownership from legacy tcg_users.starter_deck when the owned table is empty for that key. */
function tcgEnsureStarterOwnedSeeded(string $discordId): void {
    $db = tcgDb();
    $stmt = $db->prepare('SELECT starter_deck FROM tcg_users WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $key = trim((string)($stmt->fetchColumn() ?: ''));
    if ($key === '' || !in_array($key, tcgStarterDeckKeys(), true)) {
        return;
    }
    tcgRecordStarterOwned($discordId, $key, 'initial');
}

function tcgRecordStarterOwned(string $discordId, string $starterKey, string $source = 'initial', ?string $missionId = null): void {
    if (!in_array($starterKey, tcgStarterDeckKeys(), true)) {
        return;
    }
    $db = tcgDb();
    $db->prepare('INSERT OR IGNORE INTO tcg_starter_owned (discord_id, starter_key, source, mission_id, granted_at)
        VALUES (?, ?, ?, ?, ?)')
        ->execute([$discordId, $starterKey, $source, $missionId, time()]);
}

/** @return list<string> */
function tcgOwnedStarterKeys(string $discordId): array {
    tcgEnsureStarterOwnedSeeded($discordId);
    $db = tcgDb();
    $stmt = $db->prepare('SELECT starter_key FROM tcg_starter_owned WHERE discord_id = ? ORDER BY granted_at ASC, starter_key ASC');
    $stmt->execute([$discordId]);
    $keys = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $key = (string)($row['starter_key'] ?? '');
        if ($key !== '' && in_array($key, tcgStarterDeckKeys(), true)) {
            $keys[] = $key;
        }
    }
    return array_values(array_unique($keys));
}

/** @return list<string> */
function tcgUnownedStarterKeys(string $discordId): array {
    $owned = array_fill_keys(tcgOwnedStarterKeys($discordId), true);
    $out = [];
    foreach (tcgStarterDeckKeys() as $key) {
        if (!isset($owned[$key])) {
            $out[] = $key;
        }
    }
    return $out;
}

/** @return list<array{id: string, label: string, image: string, owned: bool}> */
function tcgStarterOptionsWithOwned(string $discordId): array {
    $owned = array_fill_keys(tcgOwnedStarterKeys($discordId), true);
    $out = [];
    foreach (tcgStarterDecks() as $deck) {
        $id = (string)($deck['id'] ?? '');
        $out[] = [
            'id' => $id,
            'label' => (string)($deck['label'] ?? $id),
            'image' => (string)($deck['image'] ?? ''),
            'owned' => isset($owned[$id]),
        ];
    }
    return $out;
}

function tcgNextFreeDeckPresetSlot(string $discordId): ?int {
    if (!defined('TCG_MAX_DECK_PRESETS')) {
        define('TCG_MAX_DECK_PRESETS', 10);
    }
    $db = tcgDb();
    $stmt = $db->prepare('SELECT slot, main_deck, energy_deck FROM tcg_deck_presets WHERE discord_id = ?');
    $stmt->execute([$discordId]);
    $occupied = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $slot = intval($row['slot'] ?? 0);
        $main = json_decode($row['main_deck'] ?? '[]', true) ?: [];
        $energy = json_decode($row['energy_deck'] ?? '[]', true) ?: [];
        if ($slot >= 1 && (count($main) + count($energy)) > 0) {
            $occupied[$slot] = true;
        }
    }
    for ($slot = 1; $slot <= TCG_MAX_DECK_PRESETS; $slot++) {
        if (!isset($occupied[$slot])) {
            return $slot;
        }
    }
    return null;
}

/**
 * Grant a starter the player does not already own (milestone reward).
 * Adds cards and saves into the next free preset slot without changing primary starter_deck.
 */
function tcgGrantAdditionalStarterDeck(string $discordId, string $starterKey, array $cardsData, ?string $missionId = null): array {
    if (!in_array($starterKey, tcgStarterDeckKeys(), true)) {
        throw new Exception('Invalid starter deck');
    }
    tcgEnsureStarterOwnedSeeded($discordId);
    if (in_array($starterKey, tcgOwnedStarterKeys($discordId), true)) {
        throw new Exception('You already own that starter deck');
    }
    $deck = $cardsData['starter_decks'][$starterKey] ?? null;
    if (!$deck) {
        throw new Exception('Starter deck not found in card data');
    }
    $all = array_merge($deck['main_deck'] ?? [], $deck['energy_deck'] ?? []);
    tcgAddCardsToCollection($discordId, $all);
    $promos = tcgGrantStarterParallelPromos($discordId, $starterKey, $cardsData);
    tcgRecordStarterOwned($discordId, $starterKey, 'milestone', $missionId);
    $slot = tcgNextFreeDeckPresetSlot($discordId);
    if ($slot !== null) {
        tcgSaveStarterPreset($discordId, $starterKey, $cardsData, $slot, false);
    }
    return [
        'starter_deck' => $starterKey,
        'label' => $deck['name_en'] ?? $deck['name'] ?? tcgStarterLabel($starterKey),
        'cards_granted' => count($all) + count($promos),
        'promo_cards' => $promos,
        'preset_slot' => $slot,
        'mission_id' => $missionId,
    ];
}
