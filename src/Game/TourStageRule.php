<?php
/**
 * Live Tour "Stage Rules": a twist some matches carry that changes how the match plays for BOTH
 * seats (never a head start for one side). The plan names the rule on the node ("rule" => id); the
 * room keeps it in $state['tour']['rule'] and the engine reads it at four points: the Energy step,
 * the draw step, the Yell count and the start of a turn. Everything else is done to the card
 * instances when the room is built, so the client and the CPU read plain costs.
 *
 * Loaded by effects.php, so the engine functions exist in every room; a room without the field is
 * untouched.
 */

declare(strict_types=1);

/**
 * id => numbers. Keys:
 *   energy       extra Energy each seat starts with
 *   energy_turn  Energy placed in each Energy step
 *   draw         cards drawn in each draw step
 *   yell         extra cards a Yell reveals (only when the seat has Blades)
 *   cards        extra cards in each opening hand
 *   sale_by / sale_until   Members cost this much less through this turn (never below TOUR_RULE_MIN_COST)
 *   big_min / big_by       Members costing at least big_min cost big_by less all match
 */
const TOUR_STAGE_RULES = [
    'full_charge'  => ['energy' => 3],
    'double_time'  => ['energy_turn' => 2],
    'fan_rush'     => ['draw' => 2],
    'opening_sale' => ['sale_by' => 2, 'sale_until' => 2],
    'big_stage'    => ['big_min' => 10, 'big_by' => 2],
    'loud_crowd'   => ['yell' => 2],
    'full_hands'   => ['cards' => 2],
];

/** A discounted Member never costs less than this. */
const TOUR_RULE_MIN_COST = 1;

/** Match kinds that can carry a rule (the Encore is a prepared one-turn puzzle). */
const TOUR_RULE_KINDS = ['sprint', 'head', 'elite', 'boss'];

/** An ordinary match carries a rule this often, out of 100. The headliner always does from the second map on. */
const TOUR_RULE_CHANCE = 34;

/**
 * The rule of one planned match node, or null (stream "rule:<tag>" of the map's plan seed).
 * The first map's headliner has none, so a first run meets the plain match there. Any other value
 * of TCG_TOUR_RULES than a rule id plans no rule.
 */
function tourStageRulePick(string $seed, string $tag, string $kind, int $map): ?string {
    if (!in_array($kind, TOUR_RULE_KINDS, true)) {
        return null;
    }
    // Operator switch TCG_TOUR_RULES: "off" plans no rule at all; a rule id puts that rule on every
    // match that can carry one (balance simulations and checks). Unset in normal play.
    $env = getenv('TCG_TOUR_RULES');
    if (is_string($env) && $env !== '') {
        return isset(TOUR_STAGE_RULES[$env]) ? $env : null;
    }
    $c = 0;
    if ($kind === 'boss') {
        if ($map <= 0) {
            return null;
        }
    } elseif (tcgRngDraw($seed, 'rule:' . $tag, $c, 100) >= TOUR_RULE_CHANCE) {
        return null;
    }
    $ids = array_keys(TOUR_STAGE_RULES);
    return (string)$ids[tcgRngDraw($seed, 'rule:' . $tag, $c, count($ids))];
}

/** The room's rule as ['id' => ..., numbers...], or null. */
function tourStageRule(array $state): ?array {
    $r = $state['tour']['rule'] ?? null;
    return is_array($r) && isset(TOUR_STAGE_RULES[(string)($r['id'] ?? '')]) ? $r : null;
}

/** One number of the room's rule, or $default. */
function tourStageRuleNum(array $state, string $key, int $default = 0): int {
    $r = tourStageRule($state);
    return $r !== null && isset($r[$key]) ? intval($r[$key]) : $default;
}

/** Energy placed in an Energy step. */
function tourRuleEnergyPerTurn(array $state): int {
    return max(1, tourStageRuleNum($state, 'energy_turn', 1));
}

/** Cards drawn in a draw step. */
function tourRuleDrawPerTurn(array $state): int {
    return max(1, tourStageRuleNum($state, 'draw', 1));
}

/** Extra Yell cards for either seat. */
function tourRuleYellBonus(array $state): int {
    return max(0, tourStageRuleNum($state, 'yell', 0));
}

/** Lower a Member's cost on the instance and note it for the card's badge. Returns what was taken off. */
function tourRuleDiscountCard(array &$card, int $by, string $mark): int {
    if (!isMemberCard($card) || isset($card[$mark])) {
        return 0;
    }
    $cost = intval($card['cost'] ?? 0);
    $take = min($by, max(0, $cost - TOUR_RULE_MIN_COST));
    if ($take <= 0) {
        return 0;
    }
    $card['cost'] = $cost - $take;
    $card[$mark] = $take;
    $card['tour_mods'][] = ['type' => 'discount', 'value' => $take, 'color' => '', 'rule' => $mark];
    return $take;
}

/**
 * Put the node's rule on a freshly built room: the field the engine reads, and everything that
 * happens once (extra Energy, extra opening cards, the cost changes on the Members of both decks).
 * Call it before the opening hand is final, so extra cards are part of the mulligan.
 */
function tourStageRuleRoomSetup(array $state, ?string $id): array {
    if ($id === null || !isset(TOUR_STAGE_RULES[$id])) {
        return $state;
    }
    $rule = ['id' => $id] + TOUR_STAGE_RULES[$id];
    $state['tour']['rule'] = $rule;
    foreach (['p1', 'p2'] as $pid) {
        $p = &$state['players'][$pid];
        $extraEnergy = intval($rule['energy'] ?? 0);
        if ($extraEnergy > 0) {
            $room = defined('ENERGY_ZONE_MAX') ? max(0, ENERGY_ZONE_MAX - count($p['energy_zone'] ?? [])) : $extraEnergy;
            [$drawn, $rest] = drawCards($p['energy_deck'], min($extraEnergy, $room));
            $p['energy_deck'] = $rest;
            foreach ($drawn as $e) {
                $e['active'] = true;
                $p['energy_zone'][] = $e;
            }
        }
        $extraCards = intval($rule['cards'] ?? 0);
        if ($extraCards > 0) {
            [$drawn, $rest] = drawCards($p['main_deck'], $extraCards);
            $p['main_deck'] = $rest;
            foreach ($drawn as $card) {
                $p['hand'][] = $card;
            }
        }
        $saleBy = intval($rule['sale_by'] ?? 0);
        $bigBy = intval($rule['big_by'] ?? 0);
        $bigMin = intval($rule['big_min'] ?? 0);
        foreach (['main_deck', 'hand'] as $zone) {
            foreach ($p[$zone] as $i => $card) {
                if (!is_array($card) || !isMemberCard($card)) {
                    continue;
                }
                if ($saleBy > 0) {
                    tourRuleDiscountCard($p[$zone][$i], $saleBy, 'tour_sale');
                }
                if ($bigBy > 0 && intval($card['cost'] ?? 0) >= $bigMin) {
                    tourRuleDiscountCard($p[$zone][$i], $bigBy, 'tour_big');
                }
            }
        }
        unset($p);
    }
    return $state;
}

/** Give a card its sale discount back, wherever it is. */
function tourRuleEndSaleIn(array &$node): void {
    if (isset($node['tour_sale']) && isset($node['instance_id'])) {
        $node['cost'] = intval($node['cost'] ?? 0) + intval($node['tour_sale']);
        unset($node['tour_sale']);
        if (is_array($node['tour_mods'] ?? null)) {
            $node['tour_mods'] = array_values(array_filter($node['tour_mods'], static fn($m) => !is_array($m) || ($m['rule'] ?? '') !== 'tour_sale'));
            if (!$node['tour_mods']) {
                unset($node['tour_mods']);
            }
        }
    }
    foreach ($node as $k => $v) {
        if (is_array($v)) {
            tourRuleEndSaleIn($node[$k]);
        }
    }
}

/**
 * Called when the turn number goes up. The opening sale ends after its last turn: every Member gets
 * its cost back, in every zone of both seats.
 */
function tourStageRuleOnTurn(array $state): array {
    $until = tourStageRuleNum($state, 'sale_until', 0);
    if ($until <= 0 || intval($state['turn'] ?? 1) !== $until + 1 || !empty($state['tour']['rule']['sale_over'])) {
        return $state;
    }
    foreach (['p1', 'p2'] as $pid) {
        if (is_array($state['players'][$pid] ?? null)) {
            tourRuleEndSaleIn($state['players'][$pid]);
        }
    }
    $state['tour']['rule']['sale_over'] = true;
    return addLog($state, 'Stage Rule: the opening sale is over. Members cost their usual amount again.');
}
