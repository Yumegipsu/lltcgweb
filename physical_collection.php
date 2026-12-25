<?php
/**
 * Physical collection: the real-life cards a player says they own, shown on their profile.
 *
 * Kept in its own tables (tcg_physical_collection, tcg_physical_log). Nothing here reads or
 * writes tcg_collection, so these cards never count for deck legality, boosters, or matches.
 *
 * One entry per catalog card number, so each printing / rarity is tracked on its own, with a
 * quantity of 1-99. Every add writes a log row; the profile timeline groups log rows that
 * follow each other within TCG_PHYSICAL_GROUP_GAP_SEC into one entry. The log always sums to
 * the held quantity: lowering a quantity or removing a card trims its newest log rows.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/cards_data.php';
require_once __DIR__ . '/deck_validate.php';

const TCG_PHYSICAL_MAX_ENTRIES = 5000;
const TCG_PHYSICAL_MAX_QTY = 99;
const TCG_PHYSICAL_MAX_BATCH = 100;
const TCG_PHYSICAL_MAX_BODY_BYTES = 32768;
const TCG_PHYSICAL_GROUP_GAP_SEC = 1800;
const TCG_PHYSICAL_TIMELINE_PAGE = 20;
const TCG_PHYSICAL_TIMELINE_CARDS = 12;
const TCG_PHYSICAL_PROFILE_RECENT = 6;

/** @return array<string,array<string,mixed>> catalog keyed by card number (both + and ＋ forms) */
function tcgPhysicalCardMap(): array {
    static $map = null;
    if ($map === null) {
        $map = tcgBuildCardMap(tcgLoadCardsData());
    }
    return $map;
}

/** Catalog spelling of a card number, or null when the card is not in the catalog. */
function tcgPhysicalResolveCardNo(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 64) {
        return null;
    }
    $map = tcgPhysicalCardMap();
    foreach ([$raw, str_replace('＋', '+', $raw), str_replace('+', '＋', $raw)] as $key) {
        if (isset($map[$key])) {
            return (string)($map[$key]['card_no'] ?? $key);
        }
    }
    return null;
}

/** @return array{unique:int,total:int} */
function tcgPhysicalSummary(string $uid): array {
    $stmt = tcgDb()->prepare('SELECT COUNT(*), COALESCE(SUM(qty), 0) FROM tcg_physical_collection WHERE discord_id = ?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
    return ['unique' => (int)$row[0], 'total' => (int)$row[1]];
}

/** @return array<string,int> card number => quantity */
function tcgPhysicalMap(string $uid): array {
    $stmt = tcgDb()->prepare('SELECT card_no, qty FROM tcg_physical_collection WHERE discord_id = ?');
    $stmt->execute([$uid]);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $out[(string)$row['card_no']] = (int)$row['qty'];
    }
    return $out;
}

/** @return list<array{card_no:string,qty:int,added_at:int}> newest first */
function tcgPhysicalCards(string $uid): array {
    $stmt = tcgDb()->prepare(
        'SELECT card_no, qty, added_at FROM tcg_physical_collection
         WHERE discord_id = ? ORDER BY updated_at DESC, card_no ASC'
    );
    $stmt->execute([$uid]);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $out[] = [
            'card_no' => (string)$row['card_no'],
            'qty' => (int)$row['qty'],
            'added_at' => (int)$row['added_at'],
        ];
    }
    return $out;
}

/**
 * Turn a request's card list into [catalog card number => quantity to add].
 *
 * @param mixed $items list of card numbers or of {card_no, qty}
 * @return array<string,int>
 */
function tcgPhysicalNormalizeItems(mixed $items): array {
    if (!is_array($items) || !$items) {
        throw new Exception('Choose at least one card', 400);
    }
    if (count($items) > TCG_PHYSICAL_MAX_BATCH) {
        throw new Exception('Add up to ' . TCG_PHYSICAL_MAX_BATCH . ' different cards at a time', 400);
    }
    $out = [];
    foreach ($items as $item) {
        $rawNo = is_array($item) ? ($item['card_no'] ?? '') : $item;
        $qty = is_array($item) ? intval($item['qty'] ?? 1) : 1;
        if (!is_scalar($rawNo)) {
            throw new Exception('Unknown card', 400);
        }
        $no = tcgPhysicalResolveCardNo((string)$rawNo);
        if ($no === null) {
            throw new Exception('Unknown card: ' . mb_substr((string)$rawNo, 0, 40), 400);
        }
        if ($qty < 1 || $qty > TCG_PHYSICAL_MAX_QTY) {
            throw new Exception('Quantity must be 1 to ' . TCG_PHYSICAL_MAX_QTY, 400);
        }
        $out[$no] = min(TCG_PHYSICAL_MAX_QTY, ($out[$no] ?? 0) + $qty);
    }
    return $out;
}

/**
 * Add copies. Quantities stop at TCG_PHYSICAL_MAX_QTY per card.
 *
 * @param mixed $items see tcgPhysicalNormalizeItems
 * @return array{added:int,rows:list<array{card_no:string,qty:int,added_at:int}>}
 */
function tcgPhysicalAdd(string $uid, mixed $items, ?int $now = null, ?int $maxEntries = null): array {
    $want = tcgPhysicalNormalizeItems($items);
    $now = $now ?? time();
    $maxEntries = $maxEntries ?? TCG_PHYSICAL_MAX_ENTRIES;
    $db = tcgDb();
    $db->beginTransaction();
    try {
        $have = tcgPhysicalMap($uid);
        $newEntries = 0;
        foreach ($want as $no => $qty) {
            if (!isset($have[$no])) {
                $newEntries++;
            }
        }
        if (count($have) + $newEntries > $maxEntries) {
            throw new Exception('Physical collection is full (' . $maxEntries . ' different cards)', 400);
        }
        $up = $db->prepare(
            'INSERT INTO tcg_physical_collection (discord_id, card_no, qty, added_at, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(discord_id, card_no) DO UPDATE SET qty = excluded.qty, updated_at = excluded.updated_at'
        );
        $log = $db->prepare('INSERT INTO tcg_physical_log (discord_id, card_no, qty, created_at) VALUES (?, ?, ?, ?)');
        $added = 0;
        $changed = [];
        foreach ($want as $no => $qty) {
            $cur = $have[$no] ?? 0;
            $next = min(TCG_PHYSICAL_MAX_QTY, $cur + $qty);
            $delta = $next - $cur;
            if ($delta < 1) {
                continue;
            }
            $up->execute([$uid, $no, $next, $now, $now]);
            $log->execute([$uid, $no, $delta, $now]);
            $added += $delta;
            $changed[] = $no;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return ['added' => $added, 'rows' => tcgPhysicalRowsFor($uid, $changed)];
}

/**
 * Set one card's quantity. 0 removes it. Raising it counts as an add (new timeline row);
 * lowering it trims that card's newest timeline rows so the timeline still sums to what is held.
 *
 * @return array{added:int,removed:int,rows:list<array{card_no:string,qty:int,added_at:int}>,card_no:string}
 */
function tcgPhysicalSetQty(string $uid, string $rawCardNo, int $qty, ?int $now = null, ?int $maxEntries = null): array {
    $no = tcgPhysicalResolveCardNo($rawCardNo);
    if ($no === null) {
        // A card dropped from the catalog can still be removed by its stored number.
        $no = trim($rawCardNo);
        if ($qty !== 0 || $no === '' || strlen($no) > 64) {
            throw new Exception('Unknown card', 400);
        }
    }
    if ($qty < 0 || $qty > TCG_PHYSICAL_MAX_QTY) {
        throw new Exception('Quantity must be 0 to ' . TCG_PHYSICAL_MAX_QTY, 400);
    }
    $db = tcgDb();
    $stmt = $db->prepare('SELECT qty FROM tcg_physical_collection WHERE discord_id = ? AND card_no = ?');
    $stmt->execute([$uid, $no]);
    $cur = (int)($stmt->fetchColumn() ?: 0);
    if ($qty > $cur) {
        $res = tcgPhysicalAdd($uid, [['card_no' => $no, 'qty' => $qty - $cur]], $now, $maxEntries);
        return ['added' => $res['added'], 'removed' => 0, 'rows' => $res['rows'], 'card_no' => $no];
    }
    if ($qty === $cur) {
        return ['added' => 0, 'removed' => 0, 'rows' => tcgPhysicalRowsFor($uid, [$no]), 'card_no' => $no];
    }
    $now = $now ?? time();
    $db->beginTransaction();
    try {
        if ($qty === 0) {
            $db->prepare('DELETE FROM tcg_physical_collection WHERE discord_id = ? AND card_no = ?')->execute([$uid, $no]);
            $db->prepare('DELETE FROM tcg_physical_log WHERE discord_id = ? AND card_no = ?')->execute([$uid, $no]);
        } else {
            $db->prepare('UPDATE tcg_physical_collection SET qty = ?, updated_at = ? WHERE discord_id = ? AND card_no = ?')
                ->execute([$qty, $now, $uid, $no]);
            tcgPhysicalTrimLog($db, $uid, $no, $qty);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return ['added' => 0, 'removed' => $cur - $qty, 'rows' => tcgPhysicalRowsFor($uid, [$no]), 'card_no' => $no];
}

/**
 * Remove several cards outright (every copy, and their timeline rows). Used by the checklist,
 * which sends its unticked rows together. Cards not held are ignored.
 *
 * @param mixed $cardNos list of card numbers
 * @return array{removed:int,card_nos:list<string>}
 */
function tcgPhysicalRemoveMany(string $uid, mixed $cardNos): array {
    if (!is_array($cardNos) || !$cardNos) {
        throw new Exception('Choose at least one card', 400);
    }
    if (count($cardNos) > TCG_PHYSICAL_MAX_BATCH) {
        throw new Exception('Remove up to ' . TCG_PHYSICAL_MAX_BATCH . ' different cards at a time', 400);
    }
    $want = [];
    foreach ($cardNos as $raw) {
        if (!is_scalar($raw)) {
            throw new Exception('Unknown card', 400);
        }
        $raw = trim((string)$raw);
        if ($raw === '' || strlen($raw) > 64) {
            throw new Exception('Unknown card', 400);
        }
        // Stored numbers are catalog spellings; a card since dropped from the catalog keeps its own.
        $want[tcgPhysicalResolveCardNo($raw) ?? $raw] = true;
    }
    $db = tcgDb();
    $have = tcgPhysicalMap($uid);
    $removed = 0;
    $gone = [];
    $db->beginTransaction();
    try {
        $delCard = $db->prepare('DELETE FROM tcg_physical_collection WHERE discord_id = ? AND card_no = ?');
        $delLog = $db->prepare('DELETE FROM tcg_physical_log WHERE discord_id = ? AND card_no = ?');
        foreach (array_keys($want) as $no) {
            $no = (string)$no;
            if (!isset($have[$no])) {
                continue;
            }
            $delCard->execute([$uid, $no]);
            $delLog->execute([$uid, $no]);
            $removed += $have[$no];
            $gone[] = $no;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return ['removed' => $removed, 'card_nos' => $gone];
}

/**
 * Set several cards to exact quantities in one request (0 removes). The checklist saves its
 * ticks and quantity edits through this. The whole list is checked before anything is written.
 *
 * @param mixed $items list of {card_no, qty}
 * @return array{added:int,removed:int,rows:list<array{card_no:string,qty:int,added_at:int}>,gone:list<string>}
 */
function tcgPhysicalSetMany(string $uid, mixed $items, ?int $now = null, ?int $maxEntries = null): array {
    if (!is_array($items) || !$items) {
        throw new Exception('Choose at least one card', 400);
    }
    if (count($items) > TCG_PHYSICAL_MAX_BATCH) {
        throw new Exception('Change up to ' . TCG_PHYSICAL_MAX_BATCH . ' different cards at a time', 400);
    }
    $want = [];
    foreach ($items as $item) {
        if (!is_array($item) || !is_scalar($item['card_no'] ?? null) || !is_numeric($item['qty'] ?? null)) {
            throw new Exception('card_no and qty required', 400);
        }
        $qty = intval($item['qty']);
        if ($qty < 0 || $qty > TCG_PHYSICAL_MAX_QTY) {
            throw new Exception('Quantity must be 0 to ' . TCG_PHYSICAL_MAX_QTY, 400);
        }
        $raw = trim((string)$item['card_no']);
        $no = tcgPhysicalResolveCardNo($raw);
        if ($no === null) {
            if ($qty !== 0 || $raw === '' || strlen($raw) > 64) {
                throw new Exception('Unknown card: ' . mb_substr($raw, 0, 40), 400);
            }
            $no = $raw;
        }
        $want[$no] = $qty;
    }
    $maxEntries = $maxEntries ?? TCG_PHYSICAL_MAX_ENTRIES;
    $have = tcgPhysicalMap($uid);
    $after = count($have);
    foreach ($want as $no => $qty) {
        $held = isset($have[$no]);
        if ($qty > 0 && !$held) {
            $after++;
        } elseif ($qty === 0 && $held) {
            $after--;
        }
    }
    if ($after > $maxEntries && $after > count($have)) {
        throw new Exception('Physical collection is full (' . $maxEntries . ' different cards)', 400);
    }
    $added = 0;
    $removed = 0;
    $changed = [];
    $gone = [];
    // Removals first, so a full collection can swap cards in one save.
    asort($want);
    foreach ($want as $no => $qty) {
        $res = tcgPhysicalSetQty($uid, (string)$no, $qty, $now, $maxEntries);
        $added += $res['added'];
        $removed += $res['removed'];
        if ($qty === 0) {
            $gone[] = (string)$no;
        } else {
            $changed[] = (string)$no;
        }
    }
    return ['added' => $added, 'removed' => $removed, 'rows' => tcgPhysicalRowsFor($uid, $changed), 'gone' => $gone];
}

/** Drop the newest log quantity for a card until its log sums to $keep. */
function tcgPhysicalTrimLog(PDO $db, string $uid, string $cardNo, int $keep): void {
    $stmt = $db->prepare('SELECT id, qty FROM tcg_physical_log WHERE discord_id = ? AND card_no = ? ORDER BY id DESC');
    $stmt->execute([$uid, $cardNo]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $excess = array_sum(array_map(static fn($r) => (int)$r['qty'], $rows)) - $keep;
    foreach ($rows as $row) {
        if ($excess < 1) {
            break;
        }
        $q = (int)$row['qty'];
        if ($q <= $excess) {
            $db->prepare('DELETE FROM tcg_physical_log WHERE id = ?')->execute([(int)$row['id']]);
            $excess -= $q;
        } else {
            $db->prepare('UPDATE tcg_physical_log SET qty = ? WHERE id = ?')->execute([$q - $excess, (int)$row['id']]);
            $excess = 0;
        }
    }
}

/**
 * @param list<string> $cardNos
 * @return list<array{card_no:string,qty:int,added_at:int}> rows that still exist
 */
function tcgPhysicalRowsFor(string $uid, array $cardNos): array {
    $out = [];
    $stmt = tcgDb()->prepare('SELECT card_no, qty, added_at FROM tcg_physical_collection WHERE discord_id = ? AND card_no = ?');
    foreach ($cardNos as $no) {
        $stmt->execute([$uid, $no]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $out[] = ['card_no' => (string)$row['card_no'], 'qty' => (int)$row['qty'], 'added_at' => (int)$row['added_at']];
        }
    }
    return $out;
}

/**
 * Timeline of adds, newest first. Log rows that follow each other within
 * TCG_PHYSICAL_GROUP_GAP_SEC form one entry, so a sitting of adding cards reads as one
 * "added N cards" line and a lone add stays its own entry.
 *
 * @return array{entries:list<array<string,mixed>>,next_before:?int}
 */
function tcgPhysicalTimeline(string $uid, int $beforeId = 0, ?int $limit = null): array {
    $limit = max(1, min(50, $limit ?? TCG_PHYSICAL_TIMELINE_PAGE));
    $db = tcgDb();
    $cursor = $beforeId > 0 ? $beforeId : PHP_INT_MAX;
    $groups = [];
    $exhausted = false;
    $lastRowId = null;
    $stmt = $db->prepare(
        'SELECT id, card_no, qty, created_at FROM tcg_physical_log
         WHERE discord_id = ? AND id < ? ORDER BY id DESC LIMIT 400'
    );
    for ($chunk = 0; $chunk < 20 && count($groups) <= $limit; $chunk++) {
        $stmt->execute([$uid, $cursor]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            $exhausted = true;
            break;
        }
        foreach ($rows as $row) {
            $at = (int)$row['created_at'];
            $last = count($groups) - 1;
            if ($last < 0 || abs($groups[$last]['from'] - $at) > TCG_PHYSICAL_GROUP_GAP_SEC) {
                if (count($groups) > $limit) {
                    break 2;
                }
                $groups[] = ['id' => (int)$row['id'], 'at' => $at, 'from' => $at, 'last_id' => (int)$row['id'], 'cards' => []];
                $last++;
            }
            $groups[$last]['from'] = $at;
            $groups[$last]['last_id'] = (int)$row['id'];
            $no = (string)$row['card_no'];
            $groups[$last]['cards'][$no] = ($groups[$last]['cards'][$no] ?? 0) + (int)$row['qty'];
            $lastRowId = (int)$row['id'];
        }
        $cursor = (int)$rows[count($rows) - 1]['id'];
        if (count($rows) < 400) {
            $exhausted = true;
            break;
        }
    }
    $next = null;
    if (count($groups) > $limit) {
        $groups = array_slice($groups, 0, $limit);
        $next = $groups[$limit - 1]['last_id'];
    } elseif (!$exhausted && $lastRowId !== null) {
        $next = $lastRowId;
    }
    $entries = [];
    foreach ($groups as $g) {
        $cards = [];
        foreach ($g['cards'] as $no => $qty) {
            if (count($cards) >= TCG_PHYSICAL_TIMELINE_CARDS) {
                break;
            }
            $cards[] = ['card_no' => (string)$no, 'qty' => (int)$qty];
        }
        $entries[] = [
            'id' => $g['id'],
            'at' => $g['at'],
            'from' => $g['from'],
            'count' => array_sum($g['cards']),
            'unique' => count($g['cards']),
            'cards' => $cards,
        ];
    }
    return ['entries' => $entries, 'next_before' => $next];
}

/** Small block for the profile payload: counts and the most recently added cards. */
function tcgPhysicalProfileSummary(string $uid): array {
    $sum = tcgPhysicalSummary($uid);
    $recent = [];
    if ($sum['unique'] > 0) {
        $stmt = tcgDb()->prepare(
            'SELECT card_no FROM tcg_physical_collection WHERE discord_id = ?
             ORDER BY updated_at DESC, card_no ASC LIMIT ' . TCG_PHYSICAL_PROFILE_RECENT
        );
        $stmt->execute([$uid]);
        $recent = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    return ['unique' => $sum['unique'], 'total' => $sum['total'], 'recent' => $recent];
}

/** Request guard shared by the write actions. */
function tcgPhysicalAssertRequestSize(): void {
    $len = intval($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > TCG_PHYSICAL_MAX_BODY_BYTES) {
        throw new Exception('Request too large', 413);
    }
}

/**
 * Whose collection a request is about. Same rule as the profile itself (social_profile):
 * any signed-in player may look at any existing player.
 *
 * @return array{0:string,1:array<string,mixed>} target id and tcg_users row
 */
function tcgPhysicalTarget(array $body, string $viewer): array {
    $raw = $body['user_id'] ?? $body['discord_id'] ?? $viewer;
    $target = is_scalar($raw) ? trim((string)$raw) : '';
    if ($target === '') {
        $target = $viewer;
    }
    $stmt = tcgDb()->prepare('SELECT discord_id, username, avatar_url FROM tcg_users WHERE discord_id = ?');
    $stmt->execute([$target]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        throw new Exception('Player not found', 404);
    }
    return [$target, $user];
}

function tcgPhysicalLimits(): array {
    return [
        'max_entries' => TCG_PHYSICAL_MAX_ENTRIES,
        'max_qty' => TCG_PHYSICAL_MAX_QTY,
        'max_batch' => TCG_PHYSICAL_MAX_BATCH,
    ];
}

function tcgApiPhysicalGet(array $body): array {
    $viewer = tcgRequireAuthUser($body);
    tcgRateLimitForAction('physical_read', $body);
    tcgEnsureUser($viewer, tcgAuthUserProfile($viewer));
    [$target, $user] = tcgPhysicalTarget($body, $viewer);
    return [
        'success' => true,
        'is_self' => $viewer === $target,
        'owner' => ['id' => $target, 'username' => (string)($user['username'] ?? 'Player')],
        'summary' => tcgPhysicalSummary($target),
        'cards' => tcgPhysicalCards($target),
        'timeline' => tcgPhysicalTimeline($target),
        'limits' => tcgPhysicalLimits(),
    ];
}

function tcgApiPhysicalTimeline(array $body): array {
    $viewer = tcgRequireAuthUser($body);
    tcgRateLimitForAction('physical_read', $body);
    [$target] = tcgPhysicalTarget($body, $viewer);
    return ['success' => true, 'timeline' => tcgPhysicalTimeline($target, intval($body['before'] ?? 0))];
}

function tcgApiPhysicalAdd(array $body): array {
    $uid = tcgRequireAuthUser($body);
    tcgPhysicalAssertRequestSize();
    tcgRateLimitForAction('physical_write', $body);
    tcgEnsureUser($uid, tcgAuthUserProfile($uid));
    $res = tcgPhysicalAdd($uid, $body['cards'] ?? null);
    return [
        'success' => true,
        'added' => $res['added'],
        'rows' => $res['rows'],
        'summary' => tcgPhysicalSummary($uid),
        'timeline' => tcgPhysicalTimeline($uid),
    ];
}

function tcgApiPhysicalSet(array $body): array {
    $uid = tcgRequireAuthUser($body);
    tcgPhysicalAssertRequestSize();
    tcgRateLimitForAction('physical_write', $body);
    tcgEnsureUser($uid, tcgAuthUserProfile($uid));
    $rawNo = $body['card_no'] ?? '';
    if (!is_scalar($rawNo) || !is_numeric($body['qty'] ?? null)) {
        throw new Exception('card_no and qty required', 400);
    }
    $res = tcgPhysicalSetQty($uid, (string)$rawNo, intval($body['qty']));
    return [
        'success' => true,
        'card_no' => $res['card_no'],
        'added' => $res['added'],
        'removed' => $res['removed'],
        'rows' => $res['rows'],
        'summary' => tcgPhysicalSummary($uid),
        'timeline' => tcgPhysicalTimeline($uid),
    ];
}

function tcgApiPhysicalRemove(array $body): array {
    $uid = tcgRequireAuthUser($body);
    tcgPhysicalAssertRequestSize();
    tcgRateLimitForAction('physical_write', $body);
    tcgEnsureUser($uid, tcgAuthUserProfile($uid));
    $res = tcgPhysicalRemoveMany($uid, $body['cards'] ?? null);
    return [
        'success' => true,
        'removed' => $res['removed'],
        'card_nos' => $res['card_nos'],
        'summary' => tcgPhysicalSummary($uid),
        'timeline' => tcgPhysicalTimeline($uid),
    ];
}

function tcgApiPhysicalSetMany(array $body): array {
    $uid = tcgRequireAuthUser($body);
    tcgPhysicalAssertRequestSize();
    tcgRateLimitForAction('physical_write', $body);
    tcgEnsureUser($uid, tcgAuthUserProfile($uid));
    $res = tcgPhysicalSetMany($uid, $body['cards'] ?? null);
    return [
        'success' => true,
        'added' => $res['added'],
        'removed' => $res['removed'],
        'rows' => $res['rows'],
        'gone' => $res['gone'],
        'summary' => tcgPhysicalSummary($uid),
        'timeline' => tcgPhysicalTimeline($uid),
    ];
}
