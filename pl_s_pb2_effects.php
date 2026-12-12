<?php
/**
 * Sunshine!! Premium Booster DUO (PL!S-pb2-*) effect types and handlers.
 * Included by effects.php. Novel types are registered here for IR lint;
 * simple ones are implemented; complex ones log and no-op until fleshed out.
 */

function plSPb2EffectTypes(): array {
    return [
        'wr_lives_to_deck_top_if_double_baton_group',
        'auto_stack_own_live_from_live_zone_under',
        'unstack_lives_to_deck_top_blade_per',
        'wr_lives_deck_bottom_activate_energy_per',
        'declare_group_name_mill_bottom_add_blade',
        'look_top_equal_chosen_member_top_heart_color',
        'auto_extra_yell_if_revealed_group_live',
        'draw_if_yell_revealed_min',
        'opp_hand_to_deck_top_or_bottom_if_hand_min',
        'play_yell_member_max_cost_if_all_group',
        'grant_hearts_if_behind_success_or_hand',
        'opp_draw_cards',
        'draw_per_other_subunit_then_discard',
        'blade_equal_waiting_side_group_if_live_zone_all_subunit',
        'wait_opp_lower_blade_than_self',
        'if_stage_subunit_distinct_names',
        'hand_cost_reduce_if_stage_subunit_heart_color_min',
        'add_from_wr_if_stage_subunit_heart_color_min',
        'look_reveal_per_other_subunit',
        'energy_wait_from_deck_if_stage_subunit_heart_color_min',
        'choose_draw_or_blue_heart_surplus_wipe_if_other_subunit',
        'add_wr_subunit_lives_then_opp_add_wr_lives',
        'mill_same_unit_choose_heart_color',
        'blade_if_stage_subunit_heart_color_min',
        'self_printed_hearts_become_color',
        'blade_if_live_zone_subunit',
        'wr_distinct_subunit_deck_bottom_wait_opp_max_printed_blade',
        'optional_discard_look_reveal',
        'auto_yell_grant_hearts_if_live_revealed',
        'active_all_own_members_max_cost',
        'draw_if_yell_revealed_group_live',
        'score_if_yell_bladeless_group_members_min',
        'draw_if_stage_same_subunit_group_trio',
        'score_and_hearts_if_subunit_hand_energy_thresholds',
        'wr_subunit_member_deck_bottom_reduce_green_hearts',
        'wait_distinct_subunit_score_then_resolve_on_enter',
    ];
}

function plSPb2IsEffectType(string $type): bool {
    return in_array($type, plSPb2EffectTypes(), true);
}

function plSPb2SubunitEquals(string $a, string $b): bool {
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    $na = function_exists('subunitDisplayEn') ? subunitDisplayEn($a) : str_replace('！', '!', $a);
    $nb = function_exists('subunitDisplayEn') ? subunitDisplayEn($b) : str_replace('！', '!', $b);
    return $na === $nb;
}

function plSPb2ResolveEffect(array $state, string $pid, array $source, array $ab, array $ctx = []): array {
    $type = (string)($ab['type'] ?? '');
    $name = $source['name_en'] ?? $source['name'] ?? 'Card';
    $opp = $pid === 'p1' ? 'p2' : 'p1';

    switch ($type) {
        case 'opp_draw_cards': {
            $n = max(0, intval($ab['count'] ?? 1));
            if ($n > 0 && function_exists('drawCardsForPlayer')) {
                drawCardsForPlayer($state, $opp, $n);
                $state = addLog($state, ($state['players'][$opp]['name'] ?? 'Opponent') .
                    " draws $n — [$name].");
            }
            if (!empty($ab['then']) && is_array($ab['then'])) {
                $state = resolveAbilityEffect($state, $pid, $source, $ab['then'], $ctx);
            }
            break;
        }

        case 'active_all_own_members_max_cost': {
            $max = intval($ab['max_cost'] ?? 4);
            $n = 0;
            foreach (['left', 'center', 'right'] as $slot) {
                $m = &$state['players'][$pid]['stage'][$slot];
                if (!is_array($m)) {
                    continue;
                }
                if (intval($m['cost'] ?? 0) <= $max && memberIsInWait($m)) {
                    $m['waiting'] = false;
                    unset($m['wait']);
                    $n++;
                }
                unset($m);
            }
            if ($n > 0) {
                $state = addLog($state, ($state['players'][$pid]['name'] ?? 'Player') .
                    " — [$name] Active $n Member(s) with cost ≤ $max.");
            }
            break;
        }

        case 'blade_if_live_zone_subunit': {
            $subunit = (string)($ab['subunit'] ?? '');
            $amount = intval($ab['amount'] ?? 1);
            $ok = false;
            foreach ($state['players'][$pid]['live_zone'] ?? [] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                if (plSPb2SubunitEquals((string)($c['subunit'] ?? ''), $subunit)) {
                    $ok = true;
                    break;
                }
            }
            if ($ok && $amount > 0) {
                $srcId = (string)($source['instance_id'] ?? '');
                foreach (['left', 'center', 'right'] as $slot) {
                    $m = &$state['players'][$pid]['stage'][$slot];
                    if (!is_array($m)) {
                        continue;
                    }
                    if ($srcId !== '' && (string)($m['instance_id'] ?? '') === $srcId) {
                        $m['live_blade_bonus'] = intval($m['live_blade_bonus'] ?? 0) + $amount;
                        $state = addLog($state, ($state['players'][$pid]['name'] ?? 'Player') .
                            " — [$name] +$amount Blade (Live Zone has $subunit).");
                        break;
                    }
                    unset($m);
                }
                unset($m);
            }
            break;
        }

        case 'optional_discard_look_reveal': {
            if (!empty($ab['subunit'])) {
                $mapped = $ab;
                $mapped['type'] = 'optional_discard_look_reveal_subunit';
                $state = resolveAbilityEffect($state, $pid, $source, $mapped, $ctx);
                break;
            }
            if (!empty($ab['filter']) && $ab['filter'] === 'live') {
                $mapped = $ab;
                $mapped['type'] = 'optional_discard_live_look_reveal';
                $state = resolveAbilityEffect($state, $pid, $source, $mapped, $ctx);
                break;
            }
            $mapped = $ab;
            $mapped['type'] = 'look_reveal_filter';
            $state = resolveAbilityEffect($state, $pid, $source, $mapped, $ctx);
            break;
        }

        default: {
            $state = addLog($state, ($state['players'][$pid]['name'] ?? 'Player') .
                " — [$name] effect \"$type\" (pending implementation).");
            break;
        }
    }

    return $state;
}
