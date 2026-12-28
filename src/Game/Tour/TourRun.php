<?php
/**
 * Live Tour — the run: creation, the view sent to the client, the route, settling a finished stop,
 * the draft and the shop.
 *
 * A run is one path through a seeded map (TourPlan.php): layer after layer, the player picks one of
 * the nodes the last one leads to. A match node is played with the run's deck: winning earns Coins,
 * Tour Medals and a draft pick; losing costs 1 Stamina and the run moves on (the last node is retried
 * while Stamina remains). A shop sells cards, Stamina and run upgrades for Tour Medals. A rest stop
 * gives 1 Stamina back. The run document is the only source of truth: results are read from the
 * finished room on the server (tourRunSettle), never reported by the client.
 *
 * Run document fields:
 *   v (2), run_id (12 hex), token (bearer secret, never in a view), seq, status
 *   ("active"|"cleared"|"failed"|"abandoned"), seed, gen, uid (account id or null), name, starter,
 *   group, deck_label, stamina, stamina_max, stop (the layer the run stands on), attempt, stage
 *   ("route"|"ready"|"match"|"draft"|"shop"|"done"), deck{main[60], energy[12]},
 *   swaps[{stop,in,out,index}],
 *   plan{layers[layer][lane] = node, stops[layer] = the node taken there (kind "route" until chosen)},
 *   path[layer] = lane taken,
 *   room (null | {room_id, p1_token, cpu_token, stop, attempt, started_at}),
 *   reroll (stop => how often that stop was restarted with a new shuffle after its room was lost),
 *   results[{stop, attempt, kind, won, turns, end_reason, room_id, at}],
 *   last_result (null | {stop, kind, won, stamina_delta, coins_delta, medals_delta, turns, voided}),
 *   coins{earned, state ("none"|"guest"|"pending"|"paid"), granted, capped, balance},
 *   wallet{advance, earned, spent}   Tour Medals of this run: in hand = advance + earned - spent
 *   bank{amount, granted, balance}   Medals kept when the run ends (delivered with the Coins)
 *   perks[id]                        run upgrades bought in shops
 *   meta{rehearsal, stamina, advance} the account's permanent upgrade levels when the run began
 *   shop (null | {stop, bought{item: true}}), created_at, updated_at
 *
 * Needs the rules engine (api.php) to be loaded. Lock order: see TourRunStore.php.
 */

require_once __DIR__ . '/../SeededRng.php';
require_once __DIR__ . '/TourSeed.php';
require_once __DIR__ . '/TourPool.php';
require_once __DIR__ . '/TourPlan.php';
require_once __DIR__ . '/TourRunStore.php';
require_once __DIR__ . '/TourMeta.php';
require_once __DIR__ . '/TourStops.php';
require_once __DIR__ . '/TourRelics.php';
require_once __DIR__ . '/TourGrafts.php';
require_once __DIR__ . '/TourCharms.php';
require_once __DIR__ . '/TourCharmRun.php';
require_once __DIR__ . '/TourMetaRun.php';
require_once __DIR__ . '/TourReroll.php';
require_once __DIR__ . '/TourStarter.php';

/** Generation of codes and pool file this server creates. */
const TOUR_GEN = 1;
const TOUR_STAMINA = 3;
/** Most Coins one run can pay, and most a single account can receive from runs in 24 hours. */
const TOUR_COIN_RUN_CAP = 600;
const TOUR_COIN_DAY_CAP = 600;
/** Tour Medals a rest stop gives instead when Stamina is already full. */
const TOUR_REST_MEDALS = 20;
/** Tour Medals to play a lost stop again (free with the Challenge Flag charm). The headliner is always replayed for free. */
const TOUR_RETRY_PRICE = 25;

/** Backstage (between two maps): Tour Medals given, and how many cards and changes are offered. */
const TOUR_BACKSTAGE_MEDALS = 30;
const TOUR_MOD_OFFER_CARDS = 3;
const TOUR_MOD_OFFER_CHOICES = 2;
/** Changes one card can carry, and rerolls a run starts with (one more for every map cleared). */
const TOUR_MOD_MAX_PER_CARD = 2;
const TOUR_MOD_REROLLS = 1;
/** Items a run can carry at once. */
const TOUR_ITEM_MAX = 3;
/** A deck keeps at least this many Members: no card can be taken out below it. */
const TOUR_REMOVE_MIN_MEMBERS = 40;
/** What a workshop charges for each kind of change (Tour Medals). */
const TOUR_WORKSHOP_PRICES = ['blade' => 60, 'heart' => 60, 'discount' => 70, 'score' => 90, 'easier' => 80];
/** Gacha rarities: chance in 100 and the share of the best-first list the card comes from. */
const TOUR_GACHA_TIERS = [
    'top' => ['weight' => 10, 'band' => [0.00, 0.10]],
    'rare' => ['weight' => 30, 'band' => [0.10, 0.35]],
    'common' => ['weight' => 60, 'band' => [0.35, 1.00]],
];
/** One roll in this many (percent) is a guest: a Member of another group. One own-group roll in four is a Live. */
const TOUR_GACHA_GUEST_PCT = 20;
/** Event numbers. */
const TOUR_EVENT_LETTER_MEDALS = 25;
const TOUR_EVENT_OVERTIME_MEDALS = 20;
const TOUR_EVENT_VENDOR_PRICE = 30;
const TOUR_EVENT_WAGER_STAKE = 40;
const TOUR_EVENT_WAGER_WIN = 100;
const TOUR_EVENT_CLEAROUT_MEDALS = 15;
const TOUR_MOD_HEART_COLORS = ['pink', 'red', 'yellow', 'green', 'blue', 'purple'];

/** A room lost within this many seconds of its start is rebuilt with the same opening. */
const TOUR_VOID_SAME_OPENING_SEC = 600;

/**
 * An expected failure of a Tour action. ->tourCode is the API failure code (run_not_found, run_over,
 * stage_mismatch, stop_in_progress, stop_settled, pick_invalid, replace_invalid, deck_required,
 * room_busy, tour_unavailable);
 * ->run, when set, is the run document to show with it.
 */
class TourFail extends Exception {
    public string $tourCode;
    public ?array $run;

    public function __construct(string $tourCode, ?array $run = null) {
        parent::__construct($tourCode);
        $this->tourCode = $tourCode;
        $this->run = $run;
    }
}

/** card_no => card for the whole catalog (cached for the life of the process). */
function tourCardMap(): array {
    static $map = null;
    if ($map === null) {
        require_once __DIR__ . '/../../../deck_validate.php';
        $map = tcgBuildCardMap(tcgLoadCardsData());
    }
    return $map;
}

/** Maps a new run plays (TOUR_MAPS; TCG_TOUR_MAPS=1..3 overrides it for tests and local play). */
function tourMapCount(): int {
    $env = getenv('TCG_TOUR_MAPS');
    if (is_string($env) && preg_match('/^[1-9]$/', trim($env))) {
        return min(TOUR_MAPS, intval(trim($env)));
    }
    return TOUR_MAPS;
}

/** The map the run is on (0 = the first) and how many it plays. A run from before maps has one. */
function tourRunLeg(array $run): int {
    return max(0, intval($run['leg'] ?? 0));
}

function tourRunLegs(array $run): int {
    return max(1, intval($run['legs'] ?? 1));
}

/** A fresh Coins block of a run. */
function tourRunCoinsBlank(): array {
    return ['earned' => 0, 'state' => 'none', 'granted' => 0, 'capped' => false, 'balance' => null];
}

/** Tour Medals the run has in hand. */
function tourRunWallet(array $run): int {
    $w = is_array($run['wallet'] ?? null) ? $run['wallet'] : [];
    return max(0, intval($w['advance'] ?? 0) + intval($w['earned'] ?? 0) - intval($w['spent'] ?? 0));
}

/**
 * Tour Medals the run keeps when it ends: what was earned and not spent. The advance is spent first
 * and is never kept itself.
 */
function tourRunBankAmount(array $run): int {
    $w = is_array($run['wallet'] ?? null) ? $run['wallet'] : [];
    $fromEarned = max(0, intval($w['spent'] ?? 0) - intval($w['advance'] ?? 0));
    return max(0, intval($w['earned'] ?? 0) - $fromEarned);
}

function tourRunHasPerk(array $run, string $id): bool {
    return in_array($id, array_map('strval', $run['perks'] ?? []), true);
}

/** Lanes of layer $stop the run can step onto: all of layer 0, else where the node before leads. */
function tourRunOptions(array $run, int $stop): array {
    $layers = $run['plan']['layers'] ?? [];
    if (!isset($layers[$stop])) {
        return [];
    }
    if ($stop === 0) {
        return array_keys($layers[0]);
    }
    $prev = $run['path'][$stop - 1] ?? null;
    $node = $prev === null ? null : ($layers[$stop - 1][intval($prev)] ?? null);
    return is_array($node) ? array_values(array_map('intval', $node['next'] ?? [])) : [];
}

/**
 * The run arrives at layer $stop: the player chooses the node (stage "route"), except for the first
 * and the last layer, whose single node is taken at once.
 */
function tourRunEnter(array &$run, int $stop): void {
    $run['stop'] = $stop;
    $run['attempt'] = 0;
    $run['shop'] = null;
    $run['visit'] = null;
    unset($run['retry'], $run['draft2']);
    $options = tourRunOptions($run, $stop);
    // Only the first and the last node are stepped onto without asking; everywhere else the player
    // confirms the step on the map, also when a single path leads on.
    if (count($options) === 1 && ($stop === 0 || $stop >= count($run['plan']['layers'] ?? []) - 1)) {
        tourRunTakeNode($run, $stop, $options[0]);
        return;
    }
    $run['stage'] = 'route';
}

/** Step onto a node. A rest stop is used up at once and the run moves on. */
function tourRunTakeNode(array &$run, int $stop, int $lane): void {
    $node = $run['plan']['layers'][$stop][$lane] ?? null;
    if (!is_array($node)) {
        throw new TourFail('route_invalid');
    }
    $run['path'][$stop] = $lane;
    $run['plan']['stops'][$stop] = $node;
    $kind = (string)($node['kind'] ?? '');
    // Second Charm Pocket: the switch a rest stop allows ends when the run moves on.
    unset($run['rest_switch']);
    tourCharmOnVisit($run, $kind);
    tourMetaOnVisit($run, $kind, $stop);
    if ($kind === 'shop') {
        $run['stage'] = 'shop';
        $run['shop'] = ['stop' => $stop, 'bought' => []];
        return;
    }
    if (in_array($kind, TOUR_PLAN_VISIT_KINDS, true)) {
        // The run stays here until it leaves (gacha, workshop) or has chosen (event).
        $run['stage'] = $kind;
        $run['visit'] = ['stop' => $stop, 'kind' => $kind, 'rolls' => 0, 'card' => null, 'bought' => 0];
        return;
    }
    if ($kind === 'rest') {
        $staminaDelta = 0;
        $medalsDelta = 0;
        // Rice Ball (charm): a rest can lift Stamina one above its maximum.
        if (intval($run['stamina'] ?? 0) < intval($run['stamina_max'] ?? TOUR_STAMINA) + tourCharmP($run, 'hanayo', 'over')) {
            $run['stamina'] = intval($run['stamina'] ?? 0) + 1;
            $staminaDelta = 1;
        } else {
            $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + TOUR_REST_MEDALS;
            $medalsDelta = TOUR_REST_MEDALS;
        }
        $restExtra = tourCharmOnRest($run);
        $medalsDelta += $restExtra;
        $run['last_result'] = [
            'stop' => $stop, 'kind' => 'rest', 'won' => true, 'stamina_delta' => $staminaDelta,
            'coins_delta' => 0, 'medals_delta' => $medalsDelta, 'turns' => 0, 'voided' => false,
        ];
        if ($restExtra > 0) {
            $run['last_result']['charm'] = ['medals' => $restExtra];
        }
        tourRunEnter($run, $stop + 1);
        if (tourMetaSpare($run) !== null) {
            $run['rest_switch'] = 1;
        }
        return;
    }
    $run['stage'] = 'ready';
}

/**
 * The player's choice of the next node.
 *
 * A request for a layer the run has already left changes nothing and does not fail.
 *
 * @throws TourFail stage_mismatch (no choice is due for that layer), route_invalid
 */
function tourRunChoose(array &$run, int $stop, int $lane): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'route' || $stop !== intval($run['stop'] ?? 0)) {
        if (tourRunIsActive($run) && $stop === intval($run['stop'] ?? 0) && intval($run['path'][$stop] ?? -1) === $lane) {
            return;
        }
        throw new TourFail('stage_mismatch');
    }
    if (!in_array($lane, tourRunOptions($run, $stop), true)) {
        // Sailor Cap (charm): any stop of the row, while it has a use left on this map.
        if (!in_array($lane, tourCharmFreeLanes($run, $stop), true)) {
            throw new TourFail('route_invalid');
        }
        tourCharmSpend($run);
    }
    tourRunTakeNode($run, $stop, $lane);
}

/** @internal tests fix the code the next new Tours get (null: a random code again). */
function tourRunPinCode(?string $code): void {
    $GLOBALS['__tcg_tour_pin_code'] = $code;
}

/**
 * Create and save a run.
 *
 * $body: seed (optional code in any spelling), deck (starter key, needed without a seed), name.
 * With a seed the deck comes from the code. The account, when the request carries a login, is bound
 * here once and never changed.
 *
 * @return array the full run document (including its token)
 * @throws TourSeedError seed_invalid | seed_checksum | seed_version
 * @throws TourFail deck_required
 */
function tourRunNew(array $body): array {
    $pool = tourPoolLoad(TOUR_GEN);
    $rawSeed = is_scalar($body['seed'] ?? null) ? trim((string)$body['seed']) : '';
    if ($rawSeed !== '') {
        $seed = tourSeedDecode($rawSeed)['code'];
    } else {
        $deck = is_scalar($body['deck'] ?? null) ? strtolower(trim((string)$body['deck'])) : '';
        if ($deck === '' || !in_array($deck, $pool['starter_order'], true)) {
            throw new TourFail('deck_required');
        }
        // Tests pin the code of a new Tour (tourRunPinCode); it is never read from the request.
        $pinned = $GLOBALS['__tcg_tour_pin_code'] ?? null;
        $seed = is_string($pinned) && $pinned !== ''
            ? tourSeedDecode($pinned)['code']
            : tourSeedEncode(TOUR_GEN, $deck, random_int(0, TOUR_SEED_N_MAX));
    }

    $uid = null;
    try {
        tcgRequireAuthLoader();
        $uid = tcgOptionalAuthUserId($body);
    } catch (Throwable $e) {
        $uid = null;
    }

    // A signed-in run starts with the account's permanent upgrades. When they cannot be read the run
    // is not created, so an upgrade is never silently missing from a run.
    $meta = tourMetaLevels([]);
    $charm = null;
    $wantCharm = is_scalar($body['charm'] ?? null) ? trim((string)$body['charm']) : '';
    // Second Charm Pocket (permanent upgrade): a spare charm to switch to at a rest stop.
    $spare = null;
    $wantSpare = is_scalar($body['charm2'] ?? null) ? trim((string)$body['charm2']) : '';
    if ($uid !== null && $uid !== '') {
        $fetched = tourMetaFetch((string)$uid);
        if ($fetched === null) {
            throw new TourFail('tour_unavailable');
        }
        $meta = $fetched['upgrades'];
        // The charm taken along: one the account has unlocked, at the level it has reached.
        if ($wantCharm !== '') {
            if (!tourCharmUnlocked($fetched['charms'], $wantCharm)) {
                throw new TourFail('charm_invalid');
            }
            $charm = ['id' => $wantCharm, 'lv' => tourCharmLevelFor(intval($fetched['charms']['use'][$wantCharm] ?? 0))];
        }
        if ($wantSpare !== '') {
            if ($meta['charm_pocket'] <= 0 || $wantSpare === $wantCharm || !tourCharmUnlocked($fetched['charms'], $wantSpare)) {
                throw new TourFail('charm_invalid');
            }
            $spare = ['id' => $wantSpare, 'lv' => tourCharmLevelFor(intval($fetched['charms']['use'][$wantSpare] ?? 0))];
        }
    } elseif ($wantCharm !== '' || $wantSpare !== '') {
        throw new TourFail('charm_invalid');
    }

    $cardsData = tcgLoadCardsData();
    $plan = tourPlanBuild($seed, $pool, $cardsData);
    // Every card the run will ever put on the table must exist in the catalog now. Otherwise the run
    // would be created and then fail when its match is built.
    $catalog = tcgBuildCardMap($cardsData);
    if (tourPlanMissingCards($plan, $catalog)) {
        throw new TourFail('tour_unavailable');
    }
    // The later maps are planned now too and kept in the run, so a run never depends on a later build.
    $legs = tourMapCount();
    $later = [];
    for ($m = 1; $m < $legs; $m++) {
        $next = tourPlanBuild($seed, $pool, $cardsData, null, $m);
        if (tourPlanMissingCards($next, $catalog)) {
            throw new TourFail('tour_unavailable');
        }
        $later[] = $next['layers'];
    }

    // Spotlight: handicaps chosen for this run. They are part of the run, not of its code.
    $spot = tourSpotlightParse($body['spotlight'] ?? null);
    if (in_array('cpu_up', $spot, true)) {
        tourSpotlightRaiseCpu($plan['layers']);
        foreach ($later as $m => $layers) {
            tourSpotlightRaiseCpu($later[$m]);
        }
    }
    $stamina = max(1, TOUR_STAMINA + $meta['stamina'] - (in_array('low_stamina', $spot, true) ? 1 : 0)
        + (($charm['id'] ?? '') === 'kanan' ? 1 : 0) - (($charm['id'] ?? '') === 'setsuna' ? 1 : 0));
    $unitCounts = tourUnitCounts(array_values(array_map('strval', $plan['deck']['main'])));

    require_once __DIR__ . '/TourMatchSetup.php';
    $now = time();
    $run = [
        'v' => 2,
        'run_id' => '',
        'token' => generateToken(),
        'seq' => 0,
        'status' => 'active',
        'seed' => $seed,
        // Started from a code the player entered: the map is known beforehand, so nothing leaves this run.
        'from_code' => $rawSeed !== '',
        'gen' => TOUR_GEN,
        'uid' => ($uid !== null && $uid !== '') ? (string)$uid : null,
        'name' => tourCleanName(is_scalar($body['name'] ?? null) ? (string)$body['name'] : ''),
        'starter' => $plan['starter'],
        'group' => $plan['group'],
        'deck_label' => $plan['deck_label'],
        'stamina' => $stamina,
        'stamina_max' => $stamina,
        'stop' => 0,
        'attempt' => 0,
        'stage' => 'route',
        'deck' => $plan['deck'] + ['origin' => array_keys($plan['deck']['main'])],
        'swaps' => [],
        'plan' => [
            'layers' => $plan['layers'],
            'stops' => array_map(static fn(int $i): array => ['index' => $i, 'kind' => 'route', 'venue' => ''], array_keys($plan['layers'])),
        ],
        'path' => [],
        'room' => null,
        'results' => [],
        'last_result' => null,
        'coins' => tourRunCoinsBlank(),
        'wallet' => ['advance' => TOUR_META_ADVANCE[$meta['advance']], 'earned' => 0, 'spent' => 0],
        'bank' => ['amount' => 0, 'granted' => 0, 'balance' => null],
        'perks' => [],
        'meta' => $meta,
        'shop' => null,
        'leg' => 0,
        'legs' => $legs,
        'later' => $later,
        'mods' => [],
        'mod_rerolls' => in_array('no_reroll', $spot, true) ? 0 : TOUR_MOD_REROLLS,
        'mod' => null,
        'items' => [],
        'armed' => [],
        'visit' => null,
        'relics' => [],
        'curses' => [],
        'spotlight' => $spot,
        'set_base' => $unitCounts ? max($unitCounts) : 0,
        'charm' => $charm,
        'charm_spare' => $spare,
        'charm_st' => [],
        'charm_mods' => [],
        'charm_wins' => [],
        'bond' => [],
        'charms' => '',
        'charm_news' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ];
    tourMetaRunStart($run);
    tourCharmRunStart($run);
    tourRunEnter($run, 0);
    for ($try = 0; $try < 8; $try++) {
        $id = strtoupper(bin2hex(random_bytes(6)));
        if (tourRunStore()->load($id) === null) {
            $run['run_id'] = $id;
            break;
        }
    }
    if ($run['run_id'] === '') {
        throw new RuntimeException('Could not allocate a Tour run id');
    }
    tourRunSave($run);
    return $run;
}

/**
 * Load a run and check its bearer secret.
 *
 * @throws TourFail run_not_found for an unknown run and for a wrong secret alike
 */
function tourRunAuth(string $runId, string $runToken): array {
    $runId = strtoupper(trim($runId));
    $run = tourRunLoad($runId);
    $stored = is_array($run) ? (string)($run['token'] ?? '') : '';
    if ($run === null || $stored === '' || $runToken === '' || !hash_equals($stored, $runToken)) {
        throw new TourFail('run_not_found');
    }
    return $run;
}

function tourRunIsActive(array $run): bool {
    return ($run['status'] ?? '') === 'active';
}

/** Index of the last stop of the run's plan. */
function tourRunLastStop(array $run): int {
    return max(0, count($run['plan']['stops'] ?? []) - 1);
}

/**
 * What the client may see of a run. Never holds the run secret, room tokens, opponent deck lists,
 * offers of stops not yet won, or the Encore answer.
 */
function tourRunView(array $run): array {
    $stopNow = intval($run['stop'] ?? 0);
    $active = tourRunIsActive($run);
    $stage = (string)($run['stage'] ?? 'ready');
    $planStops = array_values($run['plan']['stops'] ?? []);

    $leg = tourRunLeg($run);
    $byStop = [];
    foreach ($run['results'] ?? [] as $res) {
        // Stops are numbered per map: only this map's results belong on its rows.
        if (intval($res['leg'] ?? 0) === $leg) {
            $byStop[intval($res['stop'] ?? -1)][] = $res;
        }
    }

    $stops = [];
    foreach ($planStops as $i => $ps) {
        $results = $byStop[$i] ?? [];
        $won = false;
        $lost = 0;
        foreach ($results as $res) {
            if (!empty($res['won'])) {
                $won = true;
            } else {
                $lost++;
            }
        }
        $rowKind = (string)($ps['kind'] ?? '');
        if ($won) {
            $state = 'won';
        } elseif ($i < $stopNow) {
            $state = tourPlanIsMatchKind($rowKind) ? 'lost' : 'visited';
        } elseif ($i === $stopNow && $active) {
            $state = 'current';
        } elseif ($i === $stopNow && $lost > 0) {
            $state = 'lost';
        } else {
            $state = 'locked';
        }
        $row = [
            'index' => $i,
            'kind' => (string)($ps['kind'] ?? ''),
            'venue' => (string)($ps['venue'] ?? ''),
            'state' => $state,
        ];
        if (($state === 'won' || $state === 'lost') && $results) {
            $row['turns'] = intval($results[count($results) - 1]['turns'] ?? 0);
        }
        if ($state === 'current' && tourPlanIsMatchKind($rowKind)) {
            $row['pay'] = [
                'coins' => tourCharmCoinsFor($run, intval($ps['pay']['coins'] ?? 0)),
                'medals' => tourRunMedalsFor($run, intval($ps['pay']['medals'] ?? 0), $rowKind),
            ];
            $row['stage'] = [];
            foreach ($ps['stage'] ?? [] as $st) {
                $row['stage'][] = ['slot' => (string)($st['slot'] ?? ''), 'card' => (string)($st['card'] ?? '')];
            }
            // The player's own head start (never on the prepared Encore board).
            $row['my_stage'] = $rowKind === 'encore'
                ? ['sure' => false, 'chance' => 0]
                : ['sure' => tourRunHasPerk($run, 'opening_act'), 'chance' => TOUR_META_REHEARSAL_PCT[tourMetaLevels($run['meta'] ?? [])['rehearsal']]];
            $row['cpu_difficulty'] = (string)($ps['cpu_difficulty'] ?? 'easy');
            $row['head'] = [
                'p1' => intval($ps['head']['p1'] ?? 0),
                'p2' => intval($ps['head']['p2'] ?? 0),
            ];
            if ($row['kind'] === 'encore') {
                $row['encore'] = ['live' => (string)($ps['encore']['live'] ?? '')];
            } else {
                $opp = $ps['opp'] ?? [];
                $row['opp'] = [
                    'group' => (string)($opp['group'] ?? ''),
                    'starter' => (string)($opp['starter'] ?? ''),
                    'deck_label' => (string)($opp['deck_label'] ?? ''),
                    'aces' => array_values(array_map('strval', $opp['aces'] ?? [])),
                ];
            }
            if ($row['kind'] === 'elite') {
                $row['elite'] = ['item' => (string)($ps['elite']['item'] ?? '')];
            }
            if (isset($ps['rule']) && isset(TOUR_STAGE_RULES[(string)$ps['rule']])) {
                $row['rule'] = ['id' => (string)$ps['rule']] + TOUR_STAGE_RULES[(string)$ps['rule']];
            }
            if ($row['kind'] === 'boss') {
                $row['boss'] = [
                    'stage_card' => (string)($ps['boss']['stage_card'] ?? ''),
                    'extra_energy' => intval($ps['boss']['extra_energy'] ?? 0),
                ];
                $row['attempts_lost'] = $lost;
            }
        }
        $stops[] = $row;
    }

    $room = null;
    if ($active && $stage === 'match' && is_array($run['room'] ?? null)) {
        $room = [
            'room_id' => (string)($run['room']['room_id'] ?? ''),
            'stop' => intval($run['room']['stop'] ?? 0),
            'attempt' => intval($run['room']['attempt'] ?? 0),
            'status' => 'playing',
        ];
    }

    $last = null;
    if (is_array($run['last_result'] ?? null)) {
        $lr = $run['last_result'];
        $last = [
            'stop' => intval($lr['stop'] ?? 0),
            'kind' => (string)($lr['kind'] ?? ''),
            'won' => !empty($lr['won']),
            'stamina_delta' => intval($lr['stamina_delta'] ?? 0),
            'coins_delta' => intval($lr['coins_delta'] ?? 0),
            'medals_delta' => intval($lr['medals_delta'] ?? 0),
            'turns' => intval($lr['turns'] ?? 0),
            'voided' => !empty($lr['voided']),
        ];
        // What an event or an elite win gave, when it gave something.
        if (is_array($lr['gain'] ?? null)) {
            $last['gain'] = $lr['gain'];
        }
        // What the run's charm added to this result ({medals, stamina, notes[]}).
        if (is_array($lr['charm'] ?? null)) {
            $last['charm'] = $lr['charm'];
        }
        if (!empty($lr['skipped'])) {
            $last['skipped'] = true;
        }
    }

    // The map: every node with where it leads and how it stands for this run.
    //   done     taken earlier ("won" tells how a match went)      current  the run stands on it
    //   open     can be chosen now                                  ahead    can still be reached
    //   off      can no longer be reached
    $layers = array_values($run['plan']['layers'] ?? []);
    $path = is_array($run['path'] ?? null) ? $run['path'] : [];
    $options = ($active && $stage === 'route') ? tourRunOptions($run, $stopNow) : [];
    // Sailor Cap (charm): the other stops of the row can be stepped onto too, for one use each.
    $freeLanes = ($active && $stage === 'route') ? tourCharmFreeLanes($run, $stopNow) : [];
    $options = array_values(array_merge($options, $freeLanes));
    // Compass (charm): what lies beyond the next row is not shown.
    $hideFrom = tourCharmLv($run, 'karin') > 0 && $active ? $stopNow + ($stage === 'route' ? 1 : 2) : PHP_INT_MAX;
    $reach = [];
    if (isset($path[$stopNow])) {
        $reach[$stopNow] = [intval($path[$stopNow]) => true];
    } else {
        $reach[$stopNow] = array_fill_keys($options, true);
    }
    for ($i = $stopNow; $i < count($layers) - 1; $i++) {
        foreach (array_keys($reach[$i] ?? []) as $lane) {
            foreach ($layers[$i][$lane]['next'] ?? [] as $to) {
                $reach[$i + 1][intval($to)] = true;
            }
        }
    }
    $map = [];
    foreach ($layers as $i => $nodes) {
        $rowOut = [];
        foreach (array_values($nodes) as $lane => $node) {
            $kind = (string)($node['kind'] ?? '');
            $taken = isset($path[$i]) && intval($path[$i]) === $lane;
            if ($taken && ($i < $stopNow || !$active)) {
                $nodeState = 'done';
            } elseif ($taken) {
                $nodeState = 'current';
            } elseif (!$active || $i < $stopNow || !isset($reach[$i][$lane])) {
                $nodeState = 'off';
            } elseif ($i === $stopNow) {
                $nodeState = 'open';
            } else {
                $nodeState = 'ahead';
            }
            $hidden = $i >= $hideFrom && $i < count($layers) - 1 && !$taken;
            $n = [
                'id' => (string)($node['id'] ?? ($i . '-' . $lane)),
                'index' => $i,
                'lane' => $lane,
                'kind' => $hidden ? 'hidden' : $kind,
                'venue' => $hidden ? '' : (string)($node['venue'] ?? ''),
                'next' => array_values(array_map('intval', $node['next'] ?? [])),
                'state' => $nodeState,
            ];
            if ($nodeState === 'open' && in_array($lane, $freeLanes, true)) {
                $n['free'] = true;
            }
            if ($taken && tourPlanIsMatchKind($kind)) {
                $n['won'] = false;
                foreach ($byStop[$i] ?? [] as $res) {
                    $n['won'] = $n['won'] || !empty($res['won']);
                }
            }
            // Scout Report (permanent upgrade): the map names the opponent of every match still ahead.
            if ($nodeState === 'ahead' && !$hidden && $kind !== 'encore' && tourPlanIsMatchKind($kind) && tourMetaLv($run, 'scout') > 0) {
                $n['opp'] = [
                    'group' => (string)($node['opp']['group'] ?? ''),
                    'deck_label' => (string)($node['opp']['deck_label'] ?? ''),
                ];
            }
            if ($nodeState === 'open' && tourPlanIsMatchKind($kind)) {
                $n['cpu_difficulty'] = (string)($node['cpu_difficulty'] ?? 'easy');
                $n['head'] = ['p1' => intval($node['head']['p1'] ?? 0), 'p2' => intval($node['head']['p2'] ?? 0)];
                $n['pay'] = ['coins' => tourCharmCoinsFor($run, intval($node['pay']['coins'] ?? 0)), 'medals' => tourRunMedalsFor($run, intval($node['pay']['medals'] ?? 0), $kind)];
                if ($kind !== 'encore') {
                    $n['opp'] = [
                        'group' => (string)($node['opp']['group'] ?? ''),
                        'deck_label' => (string)($node['opp']['deck_label'] ?? ''),
                    ];
                    $n['stage_count'] = count($node['stage'] ?? []);
                }
                if ($kind === 'elite') {
                    $n['elite'] = ['item' => (string)($node['elite']['item'] ?? '')];
                }
            }
            // A match's Stage Rule shows on the map as soon as the stop itself does, so a route can be planned around it.
            if (!$hidden && tourPlanIsMatchKind($kind) && isset($node['rule']) && isset(TOUR_STAGE_RULES[(string)$node['rule']])) {
                $n['rule'] = ['id' => (string)$node['rule']] + TOUR_STAGE_RULES[(string)$node['rule']];
            }
            $rowOut[] = $n;
        }
        $map[] = $rowOut;
    }

    $wallet = is_array($run['wallet'] ?? null) ? $run['wallet'] : [];
    $bank = is_array($run['bank'] ?? null) ? $run['bank'] : [];
    $meta = tourMetaLevels($run['meta'] ?? []);

    $swaps = [];
    foreach ($run['swaps'] ?? [] as $sw) {
        $swaps[] = [
            'stop' => intval($sw['stop'] ?? 0),
            'in' => (string)($sw['in'] ?? ''),
            'out' => (string)($sw['out'] ?? ''),
            'index' => intval($sw['index'] ?? 0),
        ];
    }

    $coins = is_array($run['coins'] ?? null) ? $run['coins'] : [];
    $fromCode = !empty($run['from_code']);
    // The code of a new Tour stays hidden until the run is over: nobody restarts a map they have seen
    // for its rewards. A run started from a code shows it (its player typed it in).
    $seed = ((string)($run['status'] ?? 'active') !== 'active' || $fromCode) ? (string)($run['seed'] ?? '') : '';

    return [
        'run_id' => (string)($run['run_id'] ?? ''),
        'status' => (string)($run['status'] ?? 'active'),
        'seed' => $seed,
        'seed_display' => $seed !== '' ? tourSeedDisplay($seed) : '',
        'from_code' => $fromCode,
        'gen' => intval($run['gen'] ?? TOUR_GEN),
        'signed_in' => !empty($run['uid']),
        // False when the request comes from another login than the one the run pays (see tourViewerSet).
        'mine' => tourViewerOwns($run),
        'starter' => (string)($run['starter'] ?? ''),
        'group' => (string)($run['group'] ?? ''),
        'deck_label' => (string)($run['deck_label'] ?? ''),
        'stamina' => max(0, intval($run['stamina'] ?? 0)),
        'stamina_max' => intval($run['stamina_max'] ?? TOUR_STAMINA),
        'stop' => $stopNow,
        'attempt' => intval($run['attempt'] ?? 0),
        'stage' => $stage,
        'total' => count($planStops),
        'leg' => $leg,
        'legs' => tourRunLegs($run),
        'mods' => tourRunModsView($run),
        'mod_rerolls' => max(0, intval($run['mod_rerolls'] ?? 0)),
        'backstage' => tourRunBackstageView($run),
        'stops' => $stops,
        'map' => ['layers' => $map],
        'route' => ($active && $stage === 'route') ? ['stop' => $stopNow, 'options' => $options] + ($freeLanes ? ['free' => $freeLanes] : []) : null,
        'shop' => tourRunShopView($run),
        'gacha' => tourRunGachaView($run),
        'workshop' => tourRunWorkshopView($run),
        'studio' => tourRunStudioView($run),
        'event' => tourRunEventView($run),
        'items' => tourRunItems($run),
        'armed' => tourRunArmed($run),
        'relics' => tourRunRelics($run),
        'curses' => tourRunCurses($run),
        'spotlight' => ['levels' => tourRunSpot($run), 'pct' => tourRunSpotPct($run)],
        'sets' => tourRunSets($run),
        // The idol charm the run carries, what it last did outside a match, and after the run has
        // ended what it earned ('' | 'pending' | 'saved', and the news of the delivery).
        'charm' => tourCharmRunView($run),
        'charm_pop' => is_array($run['charm_pop'] ?? null) ? $run['charm_pop'] : null,
        'charm_can' => tourCharmCanView($run),
        // The stop just lost, when it can be played again: its price in Tour Medals.
        'retry' => tourRunRetryView($run),
        'charms' => (string)($run['charms'] ?? ''),
        'charm_news' => is_array($run['charm_news'] ?? null) ? $run['charm_news'] : null,
        'bond' => tourCharmBondView($run),
        'item_max' => tourRunItemMax($run),
        'wallet' => [
            'have' => tourRunWallet($run),
            'earned' => intval($wallet['earned'] ?? 0),
            'spent' => intval($wallet['spent'] ?? 0),
            'advance' => intval($wallet['advance'] ?? 0),
        ],
        // Medals kept from this run: "amount" is what it would keep if it ended now.
        'bank' => [
            'amount' => $active ? tourRunBankAmount($run) : intval($bank['amount'] ?? 0),
            'granted' => intval($bank['granted'] ?? 0),
            'balance' => isset($bank['balance']) ? intval($bank['balance']) : null,
        ],
        'perks' => array_values(array_map('strval', $run['perks'] ?? [])),
        // "rerolls": Reroll Tokens left.
        'meta' => $meta + ['rehearsal_pct' => TOUR_META_REHEARSAL_PCT[$meta['rehearsal']], 'rerolls' => tourMetaTokens($run)],
        'deck' => [
            'main' => array_values(array_map('strval', $run['deck']['main'] ?? [])),
            'energy' => array_values(array_map('strval', $run['deck']['energy'] ?? [])),
        ],
        'swaps' => $swaps,
        'draft' => tourRunDraftView($run),
        'room' => $room,
        'last_result' => $last,
        'coins' => [
            'earned' => intval($coins['earned'] ?? 0),
            'state' => (string)($coins['state'] ?? 'none'),
            'granted' => intval($coins['granted'] ?? 0),
            'capped' => !empty($coins['capped']),
            'balance' => isset($coins['balance']) ? intval($coins['balance']) : null,
            'run_cap' => TOUR_COIN_RUN_CAP,
        ],
        // '' (nothing to keep), 'pending' (a completed Tour still to be saved) or 'saved'.
        'archive' => (string)($run['archive'] ?? ''),
        'created_at' => intval($run['created_at'] ?? 0),
        'updated_at' => intval($run['updated_at'] ?? 0),
    ];
}

/**
 * What is kept of a completed Tour: the build that got there and how each match went. Made from
 * the run view (so it holds nothing the player could not already see) plus every map's results.
 */
function tourRunArchiveEntry(array $run): array {
    $view = tourRunView($run);
    $results = [];
    foreach ($run['results'] ?? [] as $res) {
        if (!is_array($res)) {
            continue;
        }
        $results[] = [
            'leg' => intval($res['leg'] ?? 0),
            'stop' => intval($res['stop'] ?? 0),
            'kind' => (string)($res['kind'] ?? ''),
            'won' => !empty($res['won']),
            'turns' => max(0, intval($res['turns'] ?? 0)),
        ];
    }
    $entry = ['v' => 1, 'ended_at' => intval($run['updated_at'] ?? 0) ?: time(), 'results' => $results];
    foreach (['run_id', 'seed', 'seed_display', 'from_code', 'starter', 'group', 'deck_label', 'legs', 'stamina',
        'stamina_max', 'mods', 'relics', 'curses', 'spotlight', 'sets', 'items', 'perks', 'meta', 'wallet', 'bank',
        'deck', 'swaps', 'created_at'] as $key) {
        $entry[$key] = $view[$key] ?? null;
    }
    $entry['status'] = 'cleared';
    $entry['coins'] = ['earned' => intval($view['coins']['earned'] ?? 0), 'granted' => intval($view['coins']['granted'] ?? 0)];
    return $entry;
}

/**
 * Save a completed run to its account's archive when that is still "pending". Call it with NO lock
 * held (the account host is asked over HTTP on a two-host install). Never throws. Returns the run
 * as stored afterwards, or null when nothing was done.
 */
function tourRunDeliverArchive(string $runId): ?array {
    try {
        $run = tourRunLoad($runId);
        $uid = is_array($run) ? trim((string)($run['uid'] ?? '')) : '';
        if ($run === null || $uid === '' || ($run['archive'] ?? '') !== 'pending' || ($run['status'] ?? '') !== 'cleared') {
            return null;
        }
        $res = tourMetaCall(['op' => 'archive_put', 'discord_id' => $uid, 'run_id' => $runId, 'entry' => tourRunArchiveEntry($run)]);
        if (!is_array($res) || empty($res['success'])) {
            return null;
        }
        return tourRunWithLock($runId, static function () use ($runId): ?array {
            $fresh = tourRunLoad($runId);
            if ($fresh !== null && ($fresh['archive'] ?? '') === 'pending') {
                $fresh['archive'] = 'saved';
                tourRunSave($fresh);
            }
            return $fresh;
        });
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Who is asking, for the "mine" flag of the run view. The Tour API sets it once per request to the
 * signed-in account id ('' for a guest). Left unset (tools, tests), every run counts as the asker's.
 */
function tourViewerSet(?string $uid): void {
    $GLOBALS['__tcg_tour_viewer'] = $uid;
}

/** A run pays the account that started it. True when that is the asker (or the run has no account). */
function tourViewerOwns(array $run): bool {
    $owner = trim((string)($run['uid'] ?? ''));
    if ($owner === '' || !array_key_exists('__tcg_tour_viewer', $GLOBALS) || $GLOBALS['__tcg_tour_viewer'] === null) {
        return true;
    }
    return (string)$GLOBALS['__tcg_tour_viewer'] === $owner;
}

/**
 * A run has just ended: note what it is owed. No request and no database write happens here, because
 * this runs inside the run lock and, at the end of a match, inside the room lock of the finishing
 * action. A signed-in run with Coins earned or Tour Medals to keep becomes "pending";
 * tourRunDeliverPayout delivers both.
 */
function tourRunMarkPayoutDue(array &$run): void {
    if (!is_array($run['coins'] ?? null)) {
        $run['coins'] = tourRunCoinsBlank();
    }
    // A completed Tour of a signed-in player is kept in the account's archive (tourRunDeliverArchive).
    if (($run['status'] ?? '') === 'cleared' && trim((string)($run['uid'] ?? '')) !== '' && empty($run['archive'])) {
        $run['archive'] = 'pending';
    }
    // What the run earned towards idol charms is delivered too, however it ended (tourRunDeliverCharms).
    tourCharmMarkDue($run);
    if (($run['coins']['state'] ?? '') === 'paid') {
        return;
    }
    $run['bank'] = ['amount' => tourRunBankAmount($run), 'granted' => 0, 'balance' => null];
    if (!empty($run['from_code'])) {
        // A run started from a code pays nothing outside the run: no Coins, no Tour Medals kept.
        $run['bank']['amount'] = 0;
        $run['coins']['earned'] = 0;
        $run['coins']['state'] = 'code';
    } elseif (trim((string)($run['uid'] ?? '')) === '') {
        $run['coins']['state'] = 'guest';
    } elseif (intval($run['coins']['earned'] ?? 0) <= 0 && $run['bank']['amount'] <= 0) {
        $run['coins']['state'] = 'none';
    } else {
        $run['coins']['state'] = 'pending';
    }
}

/**
 * Pay an ended run whose Coins are still "pending". Call it with NO lock held: the slow step (a
 * request to the account host) runs unlocked, then the outcome is written under the run lock to a
 * fresh copy of the run. Never throws. Returns the run as stored afterwards (null if it is gone).
 */
function tourRunDeliverPayout(string $runId): ?array {
    try {
        $run = tourRunLoad($runId);
        if ($run === null || tourRunIsActive($run) || ($run['coins']['state'] ?? '') !== 'pending') {
            return $run;
        }
        require_once __DIR__ . '/../../../tour_payout.php';
        $outcome = tcgTourPayoutOutcome($run);
        if ($outcome === null) {
            return $run;
        }
        return tourRunWithLock($runId, static function () use ($runId, $outcome): ?array {
            $fresh = tourRunLoad($runId);
            if ($fresh === null) {
                return null;
            }
            if (!tourRunIsActive($fresh) && ($fresh['coins']['state'] ?? '') === 'pending') {
                tcgTourRecordPayout($fresh, $outcome);
                tourRunSave($fresh);
            }
            return $fresh;
        });
    } catch (Throwable $e) {
        return tourRunLoad($runId);
    }
}

/** Keep the account's owed list in step with an ended run: listed while its Coins are pending. */
function tourRunSyncOwed(?array $run): void {
    if (!is_array($run) || tourRunIsActive($run)) {
        return;
    }
    $uid = trim((string)($run['uid'] ?? ''));
    if ($uid !== '') {
        tourOwedSet($uid, (string)($run['run_id'] ?? ''), ($run['coins']['state'] ?? '') === 'pending');
    }
}

/**
 * Try to pay the other ended runs this account is still owed for (not $exceptRunId). Call it with NO
 * lock held. Stops at the first delivery that fails, so a down account host costs one timeout.
 */
function tourRunDeliverOwed(string $uid, string $exceptRunId = '', int $max = 2): void {
    try {
        $done = 0;
        foreach (tourOwedList($uid) as $runId) {
            if ($runId === $exceptRunId) {
                continue;
            }
            if ($done++ >= $max) {
                break;
            }
            $run = tourRunDeliverPayout($runId);
            if ($run === null) {
                // The run document has expired: nothing can be paid from it any more.
                tourOwedSet($uid, $runId, false);
                continue;
            }
            tourRunSyncOwed($run);
            if (($run['coins']['state'] ?? '') === 'pending') {
                break;
            }
        }
    } catch (Throwable $e) {
        // Tried again on the next Tour call.
    }
}

/**
 * Apply the result of the current stop: the only place Stamina, Coins earned and progress change.
 * $result = [stop, attempt, kind, won, turns, end_reason, room_id, at].
 */
function tourRunApplyResult(array &$run, array $result): void {
    $stop = intval($result['stop']);
    $won = !empty($result['won']);
    $skipped = $won && !empty($result['skipped']);
    $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
    unset($result['stats']);
    $leg = tourRunLeg($run);
    $kind = (string)($result['kind'] ?? '');
    $isLast = $stop >= tourRunLastStop($run);
    $result['leg'] = $leg;
    // What the charm does with this result ({medals, stamina, notes}); shown with the result.
    $charm = ['medals' => 0, 'stamina' => 0, 'notes' => []];
    // Bond, uses spent in the room and a card taken from the opponent come from the room itself.
    tourCharmTakeStats($run, $stats, $kind, $stop);
    $before = is_array($run['results'] ?? null) ? $run['results'] : [];
    $run['results'][] = $result;
    // A match won counts towards the level of the charm carried at the time.
    $carried = tourCharm($run);
    if ($won && empty($result['skipped']) && $carried !== null) {
        $run['charm_wins'][$carried['id']] = intval($run['charm_wins'][$carried['id']] ?? 0) + 1;
    }
    $run['room'] = null;
    unset($run['retry']);
    $staminaDelta = 0;
    $coinsDelta = 0;
    $medalsDelta = 0;
    $gain = null;
    $moveOn = false;
    // Items set against this opponent are used up, whatever the result.
    $run['armed'] = [];
    if ($won) {
        $pay = $run['plan']['stops'][$stop]['pay'] ?? [];
        $coinsDelta = empty($run['from_code']) ? tourCharmCoinsFor($run, intval($pay['coins'] ?? 0)) : 0;
        $medalsDelta = tourRunMedalsFor($run, intval($pay['medals'] ?? 0), $kind);
        // Encore Tips (permanent upgrade).
        if ($kind === 'encore') {
            $medalsDelta += tourMetaVal($run, 'encore_tips');
        }
        if ($skipped) {
            // Pillow (charm): a match slept through pays no Coins and a share of its Medals.
            $coinsDelta = 0;
            $medalsDelta = (int)round($medalsDelta * tourCharmP($run, 'kanata', 'pct') / 100);
            $charm['notes'][] = 'skip';
        } else {
            $medalsDelta += tourCharmWinMedals($run, $before, $result, $stats, $charm);
        }
        $run['coins']['earned'] = intval($run['coins']['earned'] ?? 0) + $coinsDelta;
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $medalsDelta;
        $prize = (string)($run['plan']['stops'][$stop]['elite']['item'] ?? '');
        if (!$skipped && $prize !== '' && tourRunGiveItem($run, $prize)) {
            $gain = ['item' => $prize];
        }
        if (!$skipped) {
            tourCharmAfterWin($run, $before, $kind, $charm);
        }
        if ($isLast) {
            // The map is cleared: what a charm pays for that comes before Backstage.
            $extra = tourCharmMapClear($run, $charm);
            $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $extra;
            $medalsDelta += $extra;
            if (tourRunLeg($run) < tourRunLegs($run) - 1) {
                // A map is cleared and another follows: Backstage first.
                tourRunBackstageOpen($run);
            } else {
                $run['status'] = 'cleared';
                $run['stage'] = 'done';
            }
        } elseif ($skipped && tourCharmP($run, 'kanata', 'draft') <= 0) {
            tourRunEnter($run, $stop + 1);
        } else {
            tourCharmExtendOffer($run, $stop);
            tourMetaExtendOffer($run, $stop);
            tourStarterExtendOffer($run, $stop);
            $run['stage'] = 'draft';
        }
    } else {
        // Second Wind: the first loss on each map costs no Stamina.
        if (tourRunHasRelic($run, 'second_wind') && !in_array($leg, array_map('intval', is_array($run['second_wind'] ?? null) ? $run['second_wind'] : []), true)) {
            $run['second_wind'][] = $leg;
            $gain = ['saved' => 'second_wind'];
        } else {
            $staminaDelta = -tourCharmLossCost($run, $kind, $isLast, $stats, $charm);
            $run['stamina'] = intval($run['stamina'] ?? 0) + $staminaDelta;
        }
        tourCharmAfterLoss($run, $charm);
        // Game Console (charm): once per Tour, the Tour goes on when Stamina has run out.
        if ($run['stamina'] <= 0 && tourCharmLv($run, 'ren') > 0 && tourCharmCount($run, 'revived') <= 0) {
            $run['charm_st']['revived'] = 1;
            $back = tourCharmP($run, 'ren', 'n') - intval($run['stamina']);
            $run['stamina'] = tourCharmP($run, 'ren', 'n');
            $staminaDelta += $back;
            $bonus = tourCharmP($run, 'ren', 'medals');
            $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $bonus;
            $medalsDelta += $bonus;
            $charm['medals'] += $bonus;
            $charm['notes'][] = 'revive';
        }
        if ($run['stamina'] <= 0 || ($isLast && tourRunSpotHas($run, 'no_retry'))) {
            // Out of Stamina, or the headliner match of a run that gave up its second try.
            $run['stamina'] = max(0, intval($run['stamina']));
            $run['status'] = 'failed';
            $run['stage'] = 'done';
        } elseif ($isLast) {
            // The last stop is played again, with a new seeded shuffle.
            $run['attempt'] = intval($run['attempt'] ?? 0) + 1;
            $run['stage'] = 'ready';
        } else {
            $moveOn = true;
        }
    }
    // Pink Ribbon (charm): surplus Hearts of the Lives won pay Medals, win or lose.
    $ribbon = tourCharmSurplusMedals($run, $stats);
    if ($ribbon > 0) {
        $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + $ribbon;
        $medalsDelta += $ribbon;
        $charm['medals'] += $ribbon;
        $charm['notes'][] = 'hearts';
    }
    if ($moveOn) {
        $free = tourCharmLv($run, 'kosuzu') > 0;
        if (($result['end_reason'] ?? '') !== 'forfeit' && ($free || tourRunPrice($run, TOUR_RETRY_PRICE) <= tourRunWallet($run))) {
            // The stop can be played again for Tour Medals, or passed up (tourRunForfeitCurrent).
            $run['attempt'] = intval($run['attempt'] ?? 0) + 1;
            $run['stage'] = 'ready';
            $run['retry'] = ['stop' => $stop, 'leg' => $leg, 'paid' => false];
            if ($free) {
                $charm['notes'][] = 'retry';
            }
        } else {
            tourRunEnter($run, $stop + 1);
        }
    }
    $run['last_result'] = [
        'stop' => $stop,
        'leg' => intval($result['leg']),
        'kind' => $kind,
        'won' => $won,
        'stamina_delta' => $staminaDelta,
        'coins_delta' => $coinsDelta,
        'medals_delta' => $medalsDelta,
        'turns' => intval($result['turns'] ?? 0),
        'voided' => false,
    ];
    if ($skipped) {
        $run['last_result']['skipped'] = true;
    }
    if ($gain !== null) {
        $run['last_result']['gain'] = $gain;
    }
    if ($charm['medals'] !== 0 || $charm['stamina'] !== 0 || $charm['notes']) {
        $run['last_result']['charm'] = $charm;
    }
    if (!tourRunIsActive($run)) {
        tourRunMarkPayoutDue($run);
    }
}

/**
 * A finished Tour room counts as a won stop only when the player (p1) won it by play: a natural
 * finish (the same rule ordinary matches use before they pay Coins), never a resign or a
 * disconnect. The client holds the CPU seat's token, so "the CPU seat gave up" proves nothing.
 */
function tourRoomIsPlayerWin(array $room): bool {
    if (($room['status'] ?? '') !== 'finished' || ($room['winner'] ?? null) !== 'p1') {
        return false;
    }
    if (($room['resigned_by'] ?? null) === 'p2' && ($room['natural_win_locked'] ?? null) !== 'p1') {
        return false;
    }
    if (function_exists('tcgCoinsNaturalFinish')) {
        return tcgCoinsNaturalFinish($room);
    }
    if (($room['natural_win_locked'] ?? null) === 'p1') {
        return true;
    }
    $reason = strtolower(trim((string)($room['end_reason'] ?? '')));
    return $reason === '' || $reason === 'game';
}

/**
 * Bring a run up to date with its open room. Idempotent. Returns true when $run changed (the caller
 * saves it). Call inside the run lock.
 *
 *  - no open room: nothing
 *  - the room no longer exists: the stop starts over, nothing is lost (last_result.voided)
 *  - the room is not finished, or is not this run's room for this stop and attempt: nothing
 *  - finished: p1 winning is a win; anything else (loss, resign, the turn limit) is a loss
 *
 * @param array|null $roomState the room when the caller already holds it (the finish hook)
 */
function tourRunSettle(array &$run, ?array $roomState = null): bool {
    $ref = $run['room'] ?? null;
    if (!is_array($ref) || empty($ref['room_id'])) {
        return false;
    }
    $roomId = (string)$ref['room_id'];
    $stop = intval($ref['stop'] ?? 0);
    $attempt = intval($ref['attempt'] ?? 0);
    $kind = (string)($run['plan']['stops'][$stop]['kind'] ?? '');

    if (!tourRunIsActive($run)) {
        $run['room'] = null;
        return true;
    }

    $room = ($roomState !== null && (string)($roomState['room_id'] ?? '') === $roomId)
        ? $roomState
        : tourLoadRoomSurely($roomId);
    if (!is_array($room)) {
        // The room is gone (expired, or lost with the store): the stop starts over, no Stamina lost.
        // A room that had been open for a while restarts with a different shuffle, so leaving a
        // losing match until its room expires does not replay an opening that was already seen.
        if (time() - intval($ref['started_at'] ?? 0) >= TOUR_VOID_SAME_OPENING_SEC) {
            if (!is_array($run['reroll'] ?? null)) {
                $run['reroll'] = [];
            }
            $run['reroll'][$stop] = intval($run['reroll'][$stop] ?? 0) + 1;
        }
        $run['room'] = null;
        $run['stage'] = 'ready';
        $run['last_result'] = [
            'stop' => $stop,
            'kind' => $kind,
            'won' => false,
            'stamina_delta' => 0,
            'coins_delta' => 0,
            'medals_delta' => 0,
            'turns' => 0,
            'voided' => true,
        ];
        return true;
    }
    if (($room['status'] ?? '') !== 'finished') {
        return false;
    }
    $tour = $room['tour'] ?? null;
    if (!is_array($tour)
        || (string)($tour['run_id'] ?? '') !== (string)($run['run_id'] ?? '')
        || intval($tour['stop'] ?? -1) !== $stop
        || intval($tour['attempt'] ?? -1) !== $attempt) {
        return false;
    }
    if (intval($run['stop'] ?? 0) !== $stop || intval($run['attempt'] ?? 0) !== $attempt) {
        // A room of an earlier stop: it can no longer count.
        $run['room'] = null;
        return true;
    }

    tourRunApplyResult($run, [
        'stop' => $stop,
        'attempt' => $attempt,
        'kind' => $kind,
        'won' => tourRoomIsPlayerWin($room),
        'turns' => intval($room['turn'] ?? 0),
        'end_reason' => (string)($room['end_reason'] ?? ''),
        'room_id' => $roomId,
        'at' => time(),
        'stats' => tourCharmRoomStats($room),
    ]);
    return true;
}

/**
 * Read a room, and do not take one failed read for "the room is gone": the file store reads without
 * a lock, so a read that lands in the middle of a write comes back empty.
 */
function tourLoadRoomSurely(string $roomId): ?array {
    for ($try = 0; $try < 4; $try++) {
        if ($try > 0) {
            usleep(60000);
        }
        $room = loadGame($roomId);
        if (is_array($room)) {
            return $room;
        }
    }
    return null;
}

/**
 * Finish hook: a Tour room has just finished and been saved. Takes the run lock (the caller holds the
 * room lock, which is the allowed order) and settles the run.
 */
function tourRunSettleByRoom(array $state): void {
    $runId = strtoupper(trim((string)($state['tour']['run_id'] ?? '')));
    if (!tourRunIdValid($runId) || ($state['status'] ?? '') !== 'finished') {
        return;
    }
    $ended = tourRunWithLock($runId, static function () use ($runId, $state): ?array {
        $run = tourRunLoad($runId);
        if ($run === null) {
            return null;
        }
        if (tourRunSettle($run, $state)) {
            tourRunSave($run);
        }
        return tourRunIsActive($run) ? null : $run;
    });
    // The run ended here: note the Coins on the account's owed list (a local write, no request).
    tourRunSyncOwed($ended);
}

/** Whether the run stands at a stop it lost and may play again. */
function tourRunRetryOpen(array $run): bool {
    return tourRunIsActive($run) && ($run['stage'] ?? '') === 'ready' && empty($run['room'])
        && is_array($run['retry'] ?? null) && intval($run['retry']['stop'] ?? -1) === intval($run['stop'] ?? 0);
}

/** Tour Medals the next try of a lost stop costs: 0 with the Challenge Flag, or when already paid. */
function tourRunRetryPrice(array $run): int {
    if (!empty($run['retry']['paid']) || tourCharmLv($run, 'kosuzu') > 0) {
        return 0;
    }
    return tourRunPrice($run, TOUR_RETRY_PRICE);
}

/** The lost stop on offer for another try, or null. */
function tourRunRetryView(array $run): ?array {
    if (!tourRunRetryOpen($run)) {
        return null;
    }
    return ['price' => tourRunRetryPrice($run), 'paid' => !empty($run['retry']['paid'])];
}

/** Pay for the next try of a lost stop. Paid once: a room that vanished is started again for free. @throws TourFail medals_short */
function tourRunRetryPay(array &$run): void {
    if (tourRunRetryOpen($run) && empty($run['retry']['paid'])) {
        tourRunPay($run, tourRunRetryPrice($run));
        $run['retry']['paid'] = true;
    }
}

/**
 * Give up the current stop without a room: it counts as a loss. Returns false (and changes nothing)
 * unless the run is active and waiting to start a stop.
 */
function tourRunForfeitCurrent(array &$run): bool {
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'ready' || !empty($run['room'])) {
        return false;
    }
    $stop = intval($run['stop'] ?? 0);
    // Passing up another try of a lost stop costs nothing, the run just moves on.
    if (tourRunRetryOpen($run)) {
        tourRunEnter($run, $stop + 1);
        return true;
    }
    tourRunApplyResult($run, [
        'stop' => $stop,
        'attempt' => intval($run['attempt'] ?? 0),
        'kind' => (string)($run['plan']['stops'][$stop]['kind'] ?? ''),
        'won' => false,
        'turns' => 0,
        'end_reason' => 'forfeit',
        'room_id' => '',
        'at' => time(),
    ]);
    return true;
}

function tourCardIsLive(?array $card): bool {
    return is_array($card) && ($card['card_type'] ?? '') === 'ライブ';
}

function tourCardIsMember(?array $card): bool {
    return is_array($card) && ($card['card_type'] ?? '') === 'メンバー';
}

/**
 * The pending draft of a run, or null when no pick is due.
 *
 * @return array{stop:int, offer:array<int,string>, suggest:array<int,?int>, legal:array<int,array<int,int>>}|null
 *   legal[i]    every deck.main index offer i may replace: a card of the same type (Member or Live);
 *               when the deck already holds four copies of the offered card, only those copies
 *   suggest[i]  the index proposed for offer i: the starter's weakest card of that type that was not
 *               drafted earlier in this run (null only when nothing is legal)
 */
function tourRunDraftView(array $run): ?array {
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft') {
        return null;
    }
    $stop = intval($run['stop'] ?? 0);
    $offer = $run['plan']['stops'][$stop]['offer'] ?? null;
    if (!is_array($offer) || !$offer) {
        return null;
    }
    $offer = array_values(array_map('strval', $offer));
    [$legal, $suggest] = tourRunSwapOptions($run, $offer);
    // "second": this is the second card of the same offer (Edelweiss charm).
    $second = intval($run['draft2'] ?? -1) === $stop;
    // "again": what other cards would cost (tour_stop_act "draft_reroll"). "reroll" is the Reroll Tokens
    // left, read by pages opened before "again" existed.
    $again = $second ? null : tourDraftRerollTerms($run);
    return ['stop' => $stop, 'offer' => $offer, 'suggest' => $suggest, 'legal' => $legal]
        + ($second ? ['second' => true] : [])
        + ($again !== null && $again['left'] > 0 && tourMetaTokens($run) > 0 ? ['reroll' => tourMetaTokens($run)] : [])
        + ($again !== null ? ['again' => $again] : []);
}

/**
 * Where each of some new cards may go in the run's deck.
 *
 * @param array<int,string> $offer card_no list
 * @return array{0: array<int,array<int,int>>, 1: array<int,?int>} [legal, suggest], see tourRunDraftView
 */
function tourRunSwapOptions(array $run, array $offer): array {
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));
    $cardMap = tourCardMap();

    $copies = [];
    foreach ($main as $no) {
        $id = tcgDeckCopyIdentity($no);
        $copies[$id] = ($copies[$id] ?? 0) + 1;
    }
    $replaced = [];
    foreach ($run['swaps'] ?? [] as $sw) {
        $replaced[intval($sw['index'] ?? -1)] = true;
    }
    $starter = [];
    try {
        $starter = tourPoolLoad(intval($run['gen'] ?? TOUR_GEN))['starters'][(string)($run['starter'] ?? '')] ?? [];
    } catch (Throwable $e) {
        $starter = [];
    }

    $legal = [];
    $suggest = [];
    foreach ($offer as $i => $no) {
        $card = $cardMap[$no] ?? null;
        $isLive = tourCardIsLive($card);
        $id = tcgDeckCopyIdentity($no);
        $full = ($copies[$id] ?? 0) >= 4;
        $rows = [];
        foreach ($main as $idx => $deckNo) {
            $deckCard = $cardMap[$deckNo] ?? null;
            if ($card === null || ($isLive ? !tourCardIsLive($deckCard) : !tourCardIsMember($deckCard))) {
                continue;
            }
            if ($full && tcgDeckCopyIdentity($deckNo) !== $id) {
                continue;
            }
            $rows[] = $idx;
        }
        $legal[$i] = $rows;

        $pick = null;
        // The starter names its weak cards by their first position; cards taken out since move the rest up.
        $weak = [];
        foreach (array_map('intval', $starter[$isLive ? 'weak_lives' : 'weak_members'] ?? []) as $at) {
            $now = tourRunOriginIndex($run, $at);
            if ($now !== null) {
                $weak[] = $now;
            }
        }
        foreach ($weak as $idx) {
            if (!isset($replaced[$idx]) && in_array($idx, $rows, true)) {
                $pick = $idx;
                break;
            }
        }
        if ($pick === null) {
            foreach ($rows as $idx) {
                if (!isset($replaced[$idx])) {
                    $pick = $idx;
                    break;
                }
            }
        }
        if ($pick === null && $rows) {
            $pick = $rows[0];
        }
        $suggest[$i] = $pick;
    }
    return [$legal, $suggest];
}

/**
 * Put a new card into the run's deck in place of the card at $replaceIndex.
 *
 * @param array<int,int> $legal the positions this card may take
 * @throws TourFail replace_invalid
 */
function tourRunSwapIn(array &$run, int $stop, string $in, int $replaceIndex, array $legal): void {
    if (!in_array($replaceIndex, $legal, true)) {
        throw new TourFail('replace_invalid');
    }
    $main = array_values($run['deck']['main']);
    $out = (string)$main[$replaceIndex];
    $main[$replaceIndex] = $in;
    require_once __DIR__ . '/../../../deck_validate.php';
    // A deck that had cards taken out is smaller than a full one: everything else is still checked.
    $check = tcgValidateDeckLists($main, array_values($run['deck']['energy']), tourCardMap(), null, count($main) < TCG_MAIN_DECK_SIZE);
    if (empty($check['valid'])) {
        throw new TourFail('replace_invalid');
    }
    $run['deck']['main'] = $main;
    $run['swaps'][] = ['stop' => $stop, 'in' => $in, 'out' => $out, 'index' => $replaceIndex];
    // The changes made to a card leave the deck with it.
    foreach (['mods', 'charm_mods'] as $key) {
        $run[$key] = array_values(array_filter(
            is_array($run[$key] ?? null) ? $run[$key] : [],
            static fn($m): bool => is_array($m) && intval($m['index'] ?? -1) !== $replaceIndex
        ));
    }
    // Matching Set: another copy of a card the Workshop changed comes in changed too.
    tourWorkshopMatchNewCopy($run, $replaceIndex);
}

/** The changes the run has made to its cards, as the client may see them. */
function tourRunModsView(array $run): array {
    $out = [];
    // The changes a charm gave are shown with the others; they do not count against a card's limit.
    foreach (array_merge(is_array($run['mods'] ?? null) ? $run['mods'] : [], is_array($run['charm_mods'] ?? null) ? $run['charm_mods'] : []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $row = [
            'index' => intval($m['index'] ?? -1),
            'no' => (string)($m['no'] ?? ''),
            'type' => (string)($m['type'] ?? ''),
            'value' => intval($m['value'] ?? 0),
            'color' => (string)($m['color'] ?? ''),
        ];
        if (!empty($m['charm'])) {
            $row['charm'] = true;
        }
        // A learned skill also names the card and the line its text is read from.
        if ($row['type'] === 'skill') {
            $graft = tourGraftPool()[(string)($m['skill'] ?? '')] ?? null;
            $row += ['skill' => (string)($m['skill'] ?? ''), 'src' => (string)($graft['src'] ?? ''), 'line' => intval($graft['line'] ?? 0)];
        }
        $out[] = $row;
    }
    return $out;
}

/** The changes already made to the deck card at $index. */
function tourRunModsAt(array $run, int $index): array {
    return array_values(array_filter(
        is_array($run['mods'] ?? null) ? $run['mods'] : [],
        static fn($m): bool => is_array($m) && intval($m['index'] ?? -1) === $index
    ));
}

/**
 * Every change that could be offered for one deck card: a Member can gain a Blade, a Heart or cost
 * less; a Live can score more or need one Heart less. A kind of change the card already has is not
 * offered again. Colours and amounts are drawn by the caller.
 *
 * @param array<int,string> $have kinds of change the card already carries
 * @return array<int,string>
 */
function tourModKindsFor(array $card, array $have): array {
    $kinds = [];
    if (tourCardIsMember($card)) {
        $kinds = ['blade', 'heart'];
        if (intval($card['cost'] ?? 0) >= 2) {
            $kinds[] = 'discount';
        }
    } elseif (tourCardIsLive($card)) {
        $kinds = ['score'];
        $need = 0;
        foreach (is_array($card['required_hearts'] ?? null) ? $card['required_hearts'] : [] as $h) {
            $need += intval($h['count'] ?? 0);
        }
        if ($need >= 2) {
            $kinds[] = 'easier';
        }
    }
    return array_values(array_diff($kinds, $have));
}

/** Heart colours worth adding to a Member: the ones the deck's own Lives ask for. */
function tourRunHeartColors(array $run): array {
    $cardMap = tourCardMap();
    $colors = [];
    foreach ($run['deck']['main'] ?? [] as $no) {
        $card = $cardMap[(string)$no] ?? null;
        if (!tourCardIsLive($card)) {
            continue;
        }
        foreach (is_array($card['required_hearts'] ?? null) ? $card['required_hearts'] : [] as $h) {
            $col = (string)($h['color'] ?? '');
            if (in_array($col, TOUR_MOD_HEART_COLORS, true)) {
                $colors[$col] = true;
            }
        }
    }
    return array_values(array_intersect(TOUR_MOD_HEART_COLORS, array_keys($colors))) ?: TOUR_MOD_HEART_COLORS;
}

/**
 * The cards and changes Backstage offers (stream "mod:<map>:<roll>" of the run code, so the same run
 * and the same choices always see the same offer): two Members and one Live of the deck where it
 * has them, each a different card that can still take a change, with two changes to choose from.
 *
 * @return array<int,array{index:int, no:string, mods:array<int,array{type:string, value:int, color:string}>}>
 */
function tourRunModRoll(array $run, int $roll): array {
    $seed = (string)($run['seed'] ?? '');
    $stream = 'mod:' . tourRunLeg($run) . ':' . $roll;
    $c = 0;
    $cardMap = tourCardMap();
    $main = array_values(array_map('strval', $run['deck']['main'] ?? []));

    $colors = tourRunHeartColors($run);

    $pools = ['member' => [], 'live' => []];
    foreach ($main as $idx => $no) {
        $card = $cardMap[$no] ?? null;
        if ($card === null) {
            continue;
        }
        $have = tourRunModKindsAt($run, $idx);
        if (count($have) >= TOUR_MOD_MAX_PER_CARD || !tourModKindsFor($card, $have)) {
            continue;
        }
        $pools[tourCardIsLive($card) ? 'live' : 'member'][] = $idx;
    }
    tcgRngShuffle($pools['member'], $seed, $stream, $c);
    tcgRngShuffle($pools['live'], $seed, $stream, $c);
    $picked = [];
    $seen = [];
    // Book (charm): more cards are offered, and at its top level one more change for each.
    $offerCards = TOUR_MOD_OFFER_CARDS + tourCharmP($run, 'hanamaru', 'n');
    $offerChoices = TOUR_MOD_OFFER_CHOICES + tourCharmP($run, 'hanamaru', 'more');
    $take = static function (array $from, int $count) use (&$picked, &$seen, $main, $offerCards): void {
        foreach ($from as $idx) {
            if ($count <= 0 || count($picked) >= $offerCards) {
                return;
            }
            $id = tcgDeckCopyIdentity($main[$idx]);
            // A card that already carries a change is its own choice, apart from its plain copies.
            if (isset($seen[$id]) || in_array($idx, $picked, true)) {
                continue;
            }
            $seen[$id] = true;
            $picked[] = $idx;
            $count--;
        }
    };
    $take($pools['member'], $offerCards - 1);
    $take($pools['live'], 1);
    $take($pools['member'], $offerCards);
    $take($pools['live'], $offerCards);

    $offer = [];
    foreach ($picked as $idx) {
        $card = $cardMap[$main[$idx]];
        $have = tourRunModKindsAt($run, $idx);
        $kinds = tourModKindsFor($card, $have);
        tcgRngShuffle($kinds, $seed, $stream, $c);
        $mods = [];
        foreach (array_slice($kinds, 0, $offerChoices) as $kind) {
            $mod = ['type' => $kind, 'value' => 1, 'color' => ''];
            if ($kind === 'heart') {
                $mod['color'] = $colors[tcgRngDraw($seed, $stream, $c, count($colors))];
            } elseif ($kind === 'discount') {
                // One time in four a Member costing 4 or more gets the bigger discount.
                $big = tcgRngDraw($seed, $stream, $c, 4) === 0;
                $mod['value'] = ($big && intval($card['cost'] ?? 0) >= 4) ? 2 : 1;
            } elseif ($kind === 'easier') {
                $need = [];
                foreach ($card['required_hearts'] as $h) {
                    if (intval($h['count'] ?? 0) > 0) {
                        $need[] = (string)($h['color'] ?? '');
                    }
                }
                $mod['color'] = $need[tcgRngDraw($seed, $stream, $c, count($need))];
            }
            $mods[] = $mod;
        }
        $offer[] = ['index' => $idx, 'no' => $main[$idx], 'mods' => $mods];
    }
    return $offer;
}

/**
 * A map is cleared and another follows: the run goes Backstage. It gets 1 Stamina back (when not
 * full), some Tour Medals and one more reroll, and is offered one change to a card of its deck.
 */
function tourRunBackstageOpen(array &$run): void {
    $staminaDelta = 0;
    if (intval($run['stamina'] ?? 0) < intval($run['stamina_max'] ?? TOUR_STAMINA)) {
        $run['stamina'] = intval($run['stamina'] ?? 0) + 1;
        $staminaDelta = 1;
    }
    $run['wallet']['earned'] = intval($run['wallet']['earned'] ?? 0) + TOUR_BACKSTAGE_MEDALS;
    $run['mod_rerolls'] = max(0, intval($run['mod_rerolls'] ?? 0))
        + (tourRunSpotHas($run, 'no_reroll') ? 0 : 1) + (tourRunHasRelic($run, 'lucky_coin') ? 1 : 0)
        + tourStarterModRerolls($run);
    $run['stage'] = 'mod';
    $run['mod'] = [
        'leg' => tourRunLeg($run),
        // The headliner's gift: one of these relics goes with the run.
        'relics' => tourRunRelicDraw($run, 'relic:' . tourRunLeg($run), TOUR_RELIC_OFFER + tourCharmRelicExtra($run)),
        'rolls' => 0,
        'stamina_delta' => $staminaDelta,
        'medals_delta' => TOUR_BACKSTAGE_MEDALS,
        'offer' => tourRunModRoll($run, 0),
    ];
}

/** What Backstage offers right now, or null when the run is not there. */
function tourRunBackstageView(array $run): ?array {
    $mod = $run['mod'] ?? null;
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'mod' || !is_array($mod)) {
        return null;
    }
    $offer = [];
    foreach (is_array($mod['offer'] ?? null) ? $mod['offer'] : [] as $row) {
        $mods = [];
        foreach ($row['mods'] ?? [] as $m) {
            $mods[] = ['type' => (string)($m['type'] ?? ''), 'value' => intval($m['value'] ?? 0), 'color' => (string)($m['color'] ?? '')];
        }
        $offer[] = ['index' => intval($row['index'] ?? -1), 'no' => (string)($row['no'] ?? ''), 'mods' => $mods];
    }
    return [
        'leg' => intval($mod['leg'] ?? 0),
        'rolls' => intval($mod['rolls'] ?? 0),
        'rerolls' => max(0, intval($run['mod_rerolls'] ?? 0)),
        // What a reroll costs when none of those is used: free by Second Look, else Tour Medals.
        'again' => tourModRerollTerms($run),
        'stamina_delta' => intval($mod['stamina_delta'] ?? 0),
        'medals_delta' => intval($mod['medals_delta'] ?? 0),
        'offer' => $offer,
        // A signed-in run may carry another charm on the next map (tour_mod_pick "charm").
        'charm_swap' => tourCharmEarns($run),
        'relics' => array_values(array_filter(array_map('strval', is_array($mod['relics'] ?? null) ? $mod['relics'] : []), static fn(string $id): bool => in_array($id, TOUR_RELICS, true))),
    ];
}

/** True when the run stands Backstage after map $leg. @throws TourFail stage_mismatch otherwise */
function tourRunBackstageCheck(array $run, int $leg): void {
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'mod' || $leg !== tourRunLeg($run) || !is_array($run['mod'] ?? null)) {
        throw new TourFail('stage_mismatch');
    }
}

/**
 * Take one of the offered changes ($card = position in the offer, $choice = which of its changes),
 * or none with $card = -1, and start the next map. A request for a map the run has already left
 * changes nothing and does not fail.
 *
 * @throws TourFail stage_mismatch, pick_invalid
 */
function tourRunModPick(array &$run, int $leg, int $card, int $choice, int $relic = 0, ?array $swap = null): void {
    if ($leg >= 0 && $leg < tourRunLeg($run)) {
        return;
    }
    tourRunBackstageCheck($run, $leg);
    // The relic ($relic = its position among those offered; the first when none is named).
    $relics = tourRunBackstageView($run)['relics'];
    if ($relics && !isset($relics[$relic])) {
        throw new TourFail('pick_invalid');
    }
    if ($card !== -1) {
        $row = $run['mod']['offer'][$card] ?? null;
        $mod = is_array($row) ? ($row['mods'][$choice] ?? null) : null;
        $index = is_array($row) ? intval($row['index'] ?? -1) : -1;
        if (!is_array($mod) || (string)($run['deck']['main'][$index] ?? '') !== (string)($row['no'] ?? '')) {
            throw new TourFail('pick_invalid');
        }
        $run['mods'][] = [
            'index' => $index,
            'no' => (string)$row['no'],
            'type' => (string)$mod['type'],
            'value' => intval($mod['value']),
            'color' => (string)($mod['color'] ?? ''),
            'leg' => $leg,
        ];
    }
    // The next map: its plan was made with the run. Stops are numbered from 0 again.
    $layers = array_shift($run['later']);
    if (!is_array($layers) || !$layers) {
        throw new TourFail('tour_unavailable');
    }
    if ($relics) {
        tourRunGiveRelic($run, $relics[$relic]);
    }
    $run['leg'] = $leg + 1;
    $run['plan'] = [
        'layers' => $layers,
        'stops' => array_map(static fn(int $i): array => ['index' => $i, 'kind' => 'route', 'venue' => ''], array_keys($layers)),
    ];
    $run['path'] = [];
    $run['reroll'] = [];
    $run['mod'] = null;
    // The charm for the next map ($swap = ['id' => '' for none, 'lv' => n]), then what it does as a map begins.
    if ($swap !== null) {
        $carried = tourCharm($run);
        tourCharmSwap($run, ($swap['id'] ?? '') === '' ? null : $swap);
        // The spare was taken up: what was carried goes into the pocket.
        if (!empty($swap['from_spare'])) {
            $run['charm_spare'] = $carried;
        }
    }
    unset($run['rest_switch']);
    tourCharmMapStart($run);
    tourRunEnter($run, 0);
}

/**
 * Backstage offers other cards and changes: free by Second Look, else for a reroll the run holds,
 * else for Tour Medals.
 *
 * @throws TourFail stage_mismatch, pick_invalid (no reroll left), medals_short
 */
function tourRunModReroll(array &$run, int $leg): void {
    tourRunBackstageCheck($run, $leg);
    $terms = tourModRerollTerms($run);
    if (empty($terms['look']) && intval($run['mod_rerolls'] ?? 0) > 0) {
        $run['mod_rerolls'] = intval($run['mod_rerolls']) - 1;
    } elseif ($terms['left'] <= 0) {
        throw new TourFail('pick_invalid');
    } else {
        tourRerollPay($run, $terms);
        if (empty($terms['look'])) {
            $run['mod']['paid'] = intval($run['mod']['paid'] ?? 0) + 1;
        }
    }
    $run['mod']['rolls'] = intval($run['mod']['rolls'] ?? 0) + 1;
    $run['mod']['offer'] = tourRunModRoll($run, $run['mod']['rolls']);
}

/**
 * Take a draft pick (or skip it with $pick = -1) and move on to the next stop.
 *
 * A request for a stop that was already picked ($stop below the run's stop) changes nothing and
 * does not fail, so a repeated request is harmless.
 *
 * @throws TourFail stage_mismatch (no pick is due for that stop), pick_invalid, replace_invalid
 */
function tourRunDraftPick(array &$run, int $stop, int $pick, int $replaceIndex): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'draft' || $stop !== intval($run['stop'] ?? 0)) {
        throw new TourFail('stage_mismatch');
    }
    $draft = tourRunDraftView($run);
    if ($pick !== -1) {
        if ($draft === null || $pick < 0 || !isset($draft['offer'][$pick])) {
            throw new TourFail('pick_invalid');
        }
        tourRunSwapIn($run, $stop, $draft['offer'][$pick], $replaceIndex, $draft['legal'][$pick]);
        // Edelweiss (charm): one more card of the same offer, while it has a use left on this map.
        $second = intval($run['draft2'] ?? -1) === $stop;
        if ($second) {
            tourCharmSpend($run);
        } elseif (tourCharmLv($run, 'ceras') > 0 && tourCharmUses($run)[1] > 0 && count($draft['offer']) > 1) {
            $rest = $draft['offer'];
            array_splice($rest, $pick, 1);
            $run['plan']['stops'][$stop]['offer'] = $rest;
            $run['draft2'] = $stop;
            return;
        }
    }
    tourRunEnter($run, $stop + 1);
}

/**
 * The shop the run stands in, or null. "bought" lists the items bought here. Items are named "card0".."card2", "perk0", "perk1",
 * "look" (Second Look), "stamina", "tool", "reroll" and "remove". "sold" marks an item that cannot be bought any more (bought here, an upgrade the run
 * already has, Stamina that is full); cards carry "legal" and "suggest" like a draft offer.
 */
function tourRunShopView(array $run): ?array {
    $stop = intval($run['stop'] ?? 0);
    $stock = $run['plan']['stops'][$stop]['stock'] ?? null;
    if (!tourRunIsActive($run) || ($run['stage'] ?? '') !== 'shop' || !is_array($stock)) {
        return null;
    }
    $bought = is_array($run['shop']['bought'] ?? null) ? $run['shop']['bought'] : [];
    $nos = array_map(static fn(array $it): string => (string)($it['no'] ?? ''), array_values($stock['cards'] ?? []));
    [$legal, $suggest] = tourRunSwapOptions($run, $nos);
    $cards = [];
    foreach (array_values($stock['cards'] ?? []) as $i => $it) {
        $cards[] = [
            'item' => 'card' . $i,
            'no' => (string)($it['no'] ?? ''),
            'price' => tourCharmShopCardPrice($run, tourRunPrice($run, intval($it['price'] ?? 0)), $bought),
            'sold' => !empty($bought['card' . $i]) || !$legal[$i],
            'legal' => $legal[$i],
            'suggest' => $suggest[$i],
        ];
    }
    $perks = [];
    foreach (array_values($stock['perks'] ?? []) as $i => $it) {
        $perks[] = [
            'item' => 'perk' . $i,
            'id' => (string)($it['id'] ?? ''),
            'price' => tourRunPrice($run, intval($it['price'] ?? 0)),
            'sold' => tourRunHasPerk($run, (string)($it['id'] ?? '')),
        ];
    }
    // Second Look is always for sale: it is not part of the random stock.
    $perks[] = [
        'item' => 'look',
        'id' => TOUR_LOOK_PERK,
        'price' => tourRunPrice($run, TOUR_LOOK_PRICE),
        'sold' => tourRunHasPerk($run, TOUR_LOOK_PERK),
    ];
    $out = [
        'stop' => $stop,
        'bought' => array_values(array_map('strval', array_keys(array_filter($bought)))),
        'cards' => $cards,
        'perks' => $perks,
        'stamina' => [
            'item' => 'stamina',
            'price' => tourRunPrice($run, intval($stock['stamina'] ?? 0)),
            'sold' => !empty($bought['stamina']) || intval($run['stamina'] ?? 0) >= intval($run['stamina_max'] ?? TOUR_STAMINA),
        ],
    ];
    // A shop planned before these existed simply does not stock them.
    if (is_array($stock['item'] ?? null) && isset(TOUR_PLAN_ITEMS[(string)($stock['item']['id'] ?? '')])) {
        $out['tool'] = [
            'item' => 'tool',
            'tool' => (string)$stock['item']['id'],
            'price' => tourRunPrice($run, intval($stock['item']['price'] ?? 0)),
            'sold' => !empty($bought['tool']) || count(tourRunItems($run)) + count(tourRunArmed($run)) >= tourRunItemMax($run),
        ];
    }
    if (isset($stock['reroll'])) {
        // Sketch Board (charm): rerolls cost less here.
        $out['reroll'] = ['item' => 'reroll', 'price' => tourRerollPrice($run, intval($stock['reroll']), tourCharmP($run, 'rina', 'pct')), 'sold' => !empty($bought['reroll'])];
    }
    if (isset($stock['remove'])) {
        $removable = tourRunRemovable($run);
        $out['remove'] = [
            'item' => 'remove',
            'price' => tourRunPrice($run, intval($stock['remove'])),
            'sold' => !empty($bought['remove']) || !$removable,
            'removable' => $removable,
        ];
    }
    // Other stock for the random rows (tour_stop_act "shop_restock").
    $out['restock'] = tourShopRestockTerms($run);
    return $out;
}

/**
 * Buy one item of the shop the run stands in.
 *
 * @throws TourFail stage_mismatch (the run is not in that shop), item_invalid (unknown or sold),
 *                  medals_short, replace_invalid (a card needs a legal deck position)
 */
function tourRunShopBuy(array &$run, int $stop, string $item, int $replaceIndex): void {
    $shop = tourRunShopView($run);
    if ($shop === null || $stop !== $shop['stop']) {
        throw new TourFail('stage_mismatch');
    }
    $row = null;
    $rows = array_merge($shop['cards'], $shop['perks'], [$shop['stamina']]);
    foreach (['tool', 'reroll', 'remove'] as $extra) {
        if (isset($shop[$extra])) {
            $rows[] = $shop[$extra];
        }
    }
    foreach ($rows as $it) {
        if ($it['item'] === $item) {
            $row = $it;
        }
    }
    if ($row === null || !empty($row['sold'])) {
        throw new TourFail('item_invalid');
    }
    if ($row['price'] > tourRunWallet($run)) {
        throw new TourFail('medals_short');
    }
    if (isset($row['no'])) {
        tourRunSwapIn($run, $stop, $row['no'], $replaceIndex, $row['legal']);
    } elseif (isset($row['id'])) {
        $run['perks'][] = $row['id'];
    } elseif (isset($row['tool'])) {
        if (!tourRunGiveItem($run, $row['tool'])) {
            throw new TourFail('item_invalid');
        }
    } elseif ($item === 'reroll') {
        $run['mod_rerolls'] = max(0, intval($run['mod_rerolls'] ?? 0)) + 1;
    } elseif ($item === 'remove') {
        if (!in_array($replaceIndex, $row['removable'], true)) {
            throw new TourFail('replace_invalid');
        }
        tourRunRemoveCard($run, $replaceIndex);
    } else {
        $run['stamina'] = min(intval($run['stamina_max'] ?? TOUR_STAMINA), intval($run['stamina'] ?? 0) + 1);
    }
    $run['shop']['bought'][$item] = true;
    $run['wallet']['spent'] = intval($run['wallet']['spent'] ?? 0) + $row['price'];
}

/**
 * Leave the shop and move on. A request for a layer the run has already left changes nothing.
 *
 * @throws TourFail stage_mismatch
 */
function tourRunShopLeave(array &$run, int $stop): void {
    if ($stop >= 0 && $stop < intval($run['stop'] ?? 0)) {
        return;
    }
    if (!tourRunIsActive($run) || !in_array($run['stage'] ?? '', ['shop', 'gacha', 'workshop', 'studio'], true) || $stop !== intval($run['stop'] ?? 0)) {
        throw new TourFail('stage_mismatch');
    }
    tourRunEnter($run, $stop + 1);
}

/**
 * End a run early. What was earned so far is owed (tourRunDeliverPayout pays it). The caller resigns an open room afterwards
 * (outside the run lock); that room no longer belongs to the run, so it is not counted.
 */
function tourRunAbandon(array &$run): void {
    if (!tourRunIsActive($run)) {
        return;
    }
    $run['status'] = 'abandoned';
    $run['stage'] = 'done';
    $run['room'] = null;
    tourRunMarkPayoutDue($run);
}
