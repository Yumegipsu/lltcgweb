<?php
/**
 * Sunshine!! Premium Booster DUO (PL!S-pb2-*) effect types and handlers.
 * Included by effects.php.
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

function plSPb2WrLiveCandidates(array $p, string $group = '', string $subunit = ''): array {
    $out = [];
    foreach ($p['waiting_room'] ?? [] as $c) {
        if (!is_array($c) || !isLiveTypeCard($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        if ($group !== '' && !cardInGroup($c, $group)) {
            continue;
        }
        if ($subunit !== '' && !cardMatchesSubunit($c, $subunit)) {
            continue;
        }
        $out[] = $c;
    }
    return $out;
}

function plSPb2DoubleBatonGroupOk(array $source, array $ab): bool {
    $min = intval($ab['min_baton'] ?? 2);
    if (intval($source['baton_count'] ?? 0) < $min) {
        return false;
    }
    $group = (string)($ab['group'] ?? 'Sunshine');
    $batonGroups = $source['baton_member_groups'] ?? [];
    $groupCount = 0;
    foreach ($batonGroups as $g) {
        $g = (string)$g;
        if ($g === $group || ($g !== '' && cardInGroup(['group' => $g, 'card_type' => 'メンバー'], $group))) {
            $groupCount++;
        }
    }
    // Fallback: count baton snapshots when groups weren't recorded.
    if ($groupCount < $min && !empty($source['baton_wr_members']) && is_array($source['baton_wr_members'])) {
        $groupCount = 0;
        foreach ($source['baton_wr_members'] as $m) {
            if (is_array($m) && cardInGroup($m, $group)) {
                $groupCount++;
            }
        }
    }
    return $groupCount >= $min;
}

function plSPb2TakeWrLivesByIds(array &$p, array $ids): array {
    $picked = [];
    foreach ($ids as $id) {
        $id = (string)$id;
        if ($id === '') {
            continue;
        }
        foreach ($p['waiting_room'] as $i => $c) {
            if (!is_array($c) || (string)($c['instance_id'] ?? '') !== $id) {
                continue;
            }
            if (!isLiveTypeCard($c)) {
                throw new Exception('Choose Live cards from the Waiting Room');
            }
            $picked[] = $c;
            array_splice($p['waiting_room'], $i, 1);
            break;
        }
    }
    return $picked;
}

/** True when every Stage Member matches $subunit (empty Stage = false). */
function plSPb2StageOnlySubunit(array $p, string $subunit): bool {
    $any = false;
    foreach ($p['stage'] ?? [] as $m) {
        if (!is_array($m)) {
            continue;
        }
        $any = true;
        if (!cardMatchesSubunit($m, $subunit)) {
            return false;
        }
    }
    return $any;
}

/** Distinct Stage Member names matching $subunit. */
function plSPb2StageSubunitDistinctNames(array $p, string $subunit): int {
    $names = [];
    foreach ($p['stage'] ?? [] as $m) {
        if (!is_array($m) || !cardMatchesSubunit($m, $subunit)) {
            continue;
        }
        $key = cardNameKey($m);
        if ($key === '') {
            continue;
        }
        $names[$key] = true;
    }
    return count($names);
}

/**
 * Printed + bonus hearts of $color on Stage Members matching $subunit.
 * Dia / Hanamaru PBLS02 gates count “hearts Members have” including grants.
 */
function plSPb2StageSubunitHeartColorTotal(array $p, string $subunit, string $color): int {
    $n = 0;
    foreach ($p['stage'] ?? [] as $m) {
        if (!is_array($m) || !cardMatchesSubunit($m, $subunit)) {
            continue;
        }
        $n += memberHeartColorCount($m, $color);
        if (function_exists('memberBonusHeartCount')) {
            $n += memberBonusHeartCount($m, $color);
        }
    }
    return $n;
}

function plSPb2StageSubunitHeartColorOk(array $p, array $ab): bool {
    $subunit = (string)($ab['subunit'] ?? '');
    $color = (string)($ab['color'] ?? 'green');
    $min = max(0, intval($ab['min'] ?? 0));
    if ($subunit === '' || $min <= 0) {
        return false;
    }
    return plSPb2StageSubunitHeartColorTotal($p, $subunit, $color) >= $min;
}

function plSPb2TakeWrMembersByIds(array &$p, array $ids, string $subunit = '', int $maxCost = 0): array {
    $picked = [];
    foreach ($ids as $id) {
        $id = (string)$id;
        if ($id === '') {
            continue;
        }
        foreach ($p['waiting_room'] as $i => $c) {
            if (!is_array($c) || (string)($c['instance_id'] ?? '') !== $id) {
                continue;
            }
            mergeCardCatalogFields($c);
            if (!isMemberCard($c)) {
                throw new Exception('Choose a Member card from the Waiting Room');
            }
            if ($subunit !== '' && !cardMatchesSubunit($c, $subunit)) {
                throw new Exception("Choose a $subunit Member from the Waiting Room");
            }
            if ($maxCost > 0 && intval($c['cost'] ?? 0) > $maxCost) {
                throw new Exception("Choose a Member with cost ≤ $maxCost");
            }
            $picked[] = $c;
            array_splice($p['waiting_room'], $i, 1);
            break;
        }
    }
    return $picked;
}

/** Continuous Dia discount — used by getEffectiveHandCost / client mirror. */
function plSPb2ApplyHandCostReduction(array $state, string $pid, array $card, int $base): int {
    if (!cardHasAbilities($card)) {
        return $base;
    }
    $p = $state['players'][$pid] ?? [];
    foreach ($card['abilities'] as $ab) {
        if (($ab['trigger'] ?? '') !== 'continuous') {
            continue;
        }
        if (($ab['type'] ?? '') !== 'hand_cost_reduce_if_stage_subunit_heart_color_min') {
            continue;
        }
        if (!plSPb2StageSubunitHeartColorOk($p, $ab)) {
            continue;
        }
        $base = max(0, $base - intval($ab['reduce'] ?? $ab['amount'] ?? 0));
    }
    return $base;
}

/** Resume chain: controller WR Live adds, then opponent. */
function plSPb2ContinueWrLiveAdds(
    array $state,
    array $source,
    array $ab,
    array $ctx,
    string $name,
    array $steps
): array {
    foreach (array_values($steps) as $i => $step) {
        if (!is_array($step)) {
            continue;
        }
        $who = (string)($step['pid'] ?? '');
        if ($who === '' || !isset($state['players'][$who])) {
            continue;
        }
        $cfg = [
            'group' => (string)($step['group'] ?? ''),
            'filter' => 'live',
            'subunit' => (string)($step['subunit'] ?? ''),
        ];
        // Strip empty subunit so wrCandidatesMatching does not over-filter.
        if ($cfg['subunit'] === '') {
            unset($cfg['subunit']);
        }
        if ($cfg['group'] === '') {
            unset($cfg['group']);
        }
        $count = max(1, intval($step['count'] ?? 1));
        $added = addFromWaitingRoomWithChoice($state, $who, $source, $ab, $ctx, $cfg, $count);
        if ($added === null) {
            $rest = array_values(array_slice($steps, $i + 1));
            $state['_resume_plspb2_wr_lives'] = [
                'source' => $source,
                'ability' => $ab,
                'ctx' => $ctx,
                'name' => $name,
                'steps' => $rest,
            ];
            $label = $cfg['subunit'] ?? ($cfg['group'] ?? 'Live');
            $state = addLog($state, $state['players'][$who]['name'] .
                " — [$name] choose up to $count $label Live card(s) from Waiting Room.");
            return $state;
        }
    }
    unset($state['_resume_plspb2_wr_lives']);
    return $state;
}

function plSPb2ResolveEffect(array $state, string $pid, array $source, array $ab, array $ctx = []): array {
    $type = (string)($ab['type'] ?? '');
    $name = $source['name_en'] ?? $source['name'] ?? 'Card';
    $opp = $pid === 'p1' ? 'p2' : 'p1';
    $p = &$state['players'][$pid];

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
            // Discard cost is any hand card. `filter` only limits the looked-at pick (#404).
            if (!empty($state['pending_prompt'])) {
                break;
            }
            if (empty($p['hand'])) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] no card in hand to discard.");
                break;
            }
            $look = max(1, intval($ab['look'] ?? 5));
            $state['pending_prompt'] = [
                'type'          => 'plspb2_optional_discard_look',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $source['instance_id'] ?? '',
                'source_name'   => $name,
                'ability'       => $ab,
                'prompt'        => 'Put 1 card from your hand into the Waiting Room to look at the top ' .
                    $look . ' cards of your deck?',
                'choices'       => ['yes', 'no'],
                'choice_labels' => ['Yes', 'No — Skip'],
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$name] optional On Enter (choose).");
            break;
        }

        // PL!S-pb2-000 Kanamari — Live Start after double Aqours Baton: up to 2 Aqours Lives → deck top.
        case 'wr_lives_to_deck_top_if_double_baton_group': {
            if (!plSPb2DoubleBatonGroupOk($source, $ab)) {
                break;
            }
            if (!empty($state['pending_prompt'])) {
                break;
            }
            $group = (string)($ab['group'] ?? 'Sunshine');
            $max = max(1, intval($ab['count'] ?? 2));
            $cands = plSPb2WrLiveCandidates($p, $group);
            if ($cands === []) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] no $group Live cards in Waiting Room.");
                break;
            }
            $state['pending_prompt'] = [
                'type'          => 'plspb2_wr_lives_deck_top',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $source['instance_id'] ?? '',
                'source_name'   => $name,
                'ability'       => $ab,
                'candidates'    => array_map('cardPromptSummary', $cands),
                'pick_count'    => $max,
                'up_to'         => true,
                'allow_skip'    => true,
                'prompt'        => "Put up to $max $group Live cards from your Waiting Room on top of your deck (pick order = deck order).",
                'choices'       => ['pick', 'skip'],
                'choice_labels' => ['Choose Live cards', 'Skip'],
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$name] Live Start: choose Waiting Room Lives for deck top.");
            break;
        }

        // PL!S-pb2-002 Riko — Activated: up to 2 Aqours Lives → deck bottom; activate 1 Energy each.
        case 'wr_lives_deck_bottom_activate_energy_per': {
            if (!empty($state['pending_prompt'])) {
                break;
            }
            $group = (string)($ab['group'] ?? 'Sunshine');
            $max = max(1, intval($ab['max'] ?? 2));
            $cands = plSPb2WrLiveCandidates($p, $group);
            if ($cands === []) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] no $group Live cards in Waiting Room.");
                break;
            }
            $state['pending_prompt'] = [
                'type'          => 'plspb2_wr_lives_deck_bottom_energy',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $source['instance_id'] ?? '',
                'source_name'   => $name,
                'ability'       => $ab,
                'candidates'    => array_map('cardPromptSummary', $cands),
                'pick_count'    => $max,
                'up_to'         => true,
                'allow_skip'    => true,
                'prompt'        => "Put up to $max $group Live cards from your Waiting Room on the bottom of your deck: activate 1 Energy for each.",
                'choices'       => ['pick', 'skip'],
                'choice_labels' => ['Choose Live cards', 'Skip'],
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$name] choose Waiting Room Lives for deck bottom.");
            break;
        }

        // PL!S-pb2-018 Ruby — On Enter: up to 2 CYaRon! Lives to hand, then opp up to 2 Lives.
        case 'add_wr_subunit_lives_then_opp_add_wr_lives': {
            $steps = [
                [
                    'pid' => $pid,
                    'subunit' => (string)($ab['subunit'] ?? 'CYaRon！'),
                    'count' => max(1, intval($ab['count'] ?? 2)),
                ],
                [
                    'pid' => $opp,
                    'count' => max(1, intval($ab['opp_count'] ?? 2)),
                ],
            ];
            $state = plSPb2ContinueWrLiveAdds($state, $source, $ab, $ctx, $name, $steps);
            break;
        }

        // Continuous cost — applied in getEffectiveHandCost / plSPb2ApplyHandCostReduction.
        case 'hand_cost_reduce_if_stage_subunit_heart_color_min': {
            break;
        }

        // PL!S-pb2-016 Hanamaru — On Enter: ≥N green on AZALEA Stage → Energy Wait from deck.
        case 'energy_wait_from_deck_if_stage_subunit_heart_color_min': {
            if (!plSPb2StageSubunitHeartColorOk($p, $ab)) {
                break;
            }
            $n = max(1, intval($ab['count'] ?? 1));
            $placed = 0;
            for ($i = 0; $i < $n; $i++) {
                if (putEnergyFromDeckInWait($p, $state, $pid)) {
                    $placed++;
                }
            }
            if ($placed > 0) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] put $placed Energy into Wait.");
            }
            break;
        }

        // PL!S-pb2-013 Dia — On Enter: ≥N green on AZALEA Stage → add AZALEA Live from WR.
        case 'add_from_wr_if_stage_subunit_heart_color_min': {
            if (!plSPb2StageSubunitHeartColorOk($p, $ab)) {
                break;
            }
            if (!empty($state['pending_prompt'])) {
                break;
            }
            $cfg = [
                'filter' => (string)($ab['filter'] ?? 'live'),
            ];
            $groupOrSub = (string)($ab['group_or_subunit'] ?? $ab['subunit'] ?? '');
            if ($groupOrSub !== '') {
                // Prefer subunit match for AZALEA / CYaRon! style gates.
                $cfg['subunit'] = $groupOrSub;
            }
            $count = max(1, intval($ab['count'] ?? 1));
            $added = addFromWaitingRoomWithChoice($state, $pid, $source, $ab, $ctx, $cfg, $count);
            if ($added === null) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] choose a Waiting Room card to add to hand.");
            }
            break;
        }

        // PL!S-pb2-012 Kanan — Live Success: 3 distinct AZALEA names → Energy Wait from deck.
        case 'if_stage_subunit_distinct_names': {
            $subunit = (string)($ab['subunit'] ?? '');
            $need = max(1, intval($ab['count'] ?? 3));
            if (plSPb2StageSubunitDistinctNames($p, $subunit) < $need) {
                break;
            }
            if (!empty($ab['then']) && is_array($ab['then'])) {
                $state = resolveAbilityEffect($state, $pid, $source, $ab['then'], $ctx);
            }
            break;
        }

        // PL!S-pb2-041 Amazing Travel DNA — Live Start: all AZALEA Stage → WR Member bottom, −green.
        case 'wr_subunit_member_deck_bottom_reduce_green_hearts': {
            $subunit = (string)($ab['subunit'] ?? 'AZALEA');
            if (!plSPb2StageOnlySubunit($p, $subunit)) {
                break;
            }
            if (!empty($state['pending_prompt'])) {
                break;
            }
            $maxCost = max(0, intval($ab['max_cost'] ?? 20));
            $cands = [];
            foreach ($p['waiting_room'] ?? [] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                mergeCardCatalogFields($c);
                if (!isMemberCard($c)) {
                    continue;
                }
                if ($subunit !== '' && !cardMatchesSubunit($c, $subunit)) {
                    continue;
                }
                if ($maxCost > 0 && intval($c['cost'] ?? 0) > $maxCost) {
                    continue;
                }
                $cands[] = $c;
            }
            if ($cands === []) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] no matching $subunit Member in Waiting Room.");
                break;
            }
            $liveId = (string)($source['instance_id'] ?? $ctx['live_id'] ?? '');
            $state['pending_prompt'] = [
                'type'          => 'plspb2_wr_member_deck_bottom_green',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $liveId,
                'source_name'   => $name,
                'ability'       => $ab,
                'candidates'    => array_map('cardPromptSummary', $cands),
                'pick_count'    => 1,
                'up_to'         => true,
                'allow_skip'    => true,
                'live_id'       => $liveId,
                'prompt'        => "You may put 1 $subunit Member (cost ≤ $maxCost) from your Waiting Room on the bottom of your deck: reduce this Live's Green hearts by that Member's Green hearts.",
                'choices'       => ['pick', 'skip'],
                'choice_labels' => ['Choose Member', 'Skip'],
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$name] Live Start: choose a Waiting Room Member for deck bottom.");
            break;
        }

        case 'auto_stack_own_live_from_live_zone_under': {
            // Fired from the Live Zone → Waiting Room hook, not as a normal resolve.
            break;
        }

        case 'unstack_lives_to_deck_top_blade_per': {
            $state = plSPb2UnstackLivesToDeckTop($state, $pid, $source, $ab, $ctx);
            break;
        }

        case 'score_and_hearts_if_subunit_hand_energy_thresholds': {
            $state = plSPb2BraveheartLiveStart($state, $pid, $source, $ab);
            break;
        }

        case 'draw_if_stage_same_subunit_group_trio': {
            $state = plSPb2HopLiveSuccess($state, $pid, $source, $ab, $ctx);
            break;
        }

        case 'wr_distinct_subunit_deck_bottom_wait_opp_max_printed_blade': {
            $state = plSPb2MariWrBottomOffer($state, $pid, $source, $ab);
            break;
        }

        case 'blade_equal_waiting_side_group_if_live_zone_all_subunit': {
            // Continuous — applied in getMemberBlade / client mirror.
            break;
        }

        case 'wait_opp_lower_blade_than_self': {
            $state = plSPb2WaitOppLowerBlade($state, $pid, $source, $ab, $ctx);
            break;
        }

        case 'choose_draw_or_blue_heart_surplus_wipe_if_other_subunit': {
            $state = plSPb2Mari017Offer($state, $pid, $source, $ab);
            break;
        }

        case 'wait_distinct_subunit_score_then_resolve_on_enter': {
            $state = plSPb2SailorsLiveStart($state, $pid, $source, $ab);
            break;
        }

        // PL!S-pb2-015 Yoshiko — On Enter: for each other Guilty Kiss, look 2 add 1.
        case 'look_reveal_per_other_subunit': {
            $state = plSPb2LookRevealPerOtherSubunit($state, $pid, $source, $ab);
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

function plSPb2ResolvePrompt(array $state, string $owner, array $prompt, string $choice, array $data): ?array {
    $type = (string)($prompt['type'] ?? '');
    if (!str_starts_with($type, 'plspb2_')) {
        return null;
    }
    $ownerP = &$state['players'][$owner];
    $name = (string)($prompt['source_name'] ?? 'Member');
    $ab = is_array($prompt['ability'] ?? null) ? $prompt['ability'] : [];

    $novel = plSPb2ResolveNovelPrompt($state, $owner, $prompt, $choice, $data);
    if ($novel !== null) {
        return $novel;
    }

    if ($choice === 'skip' || $choice === 'no') {
        unset($state['pending_prompt']);
        $state['seq']++;
        if (($state['phase'] ?? '') === 'live_start_effects' && function_exists('finishLiveStartEffects')) {
            return finishLiveStartEffects($state);
        }
        return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
    }

    $pickIds = $data['card_ids'] ?? null;
    if (!is_array($pickIds)) {
        $pickIds = [];
        if (($data['card_id'] ?? '') !== '') {
            $pickIds = [$data['card_id']];
        }
    }
    $pickIds = array_values(array_filter(array_map('strval', $pickIds), static fn($id) => $id !== ''));
    $max = max(1, intval($prompt['pick_count'] ?? 2));
    if (count($pickIds) > $max) {
        throw new Exception("Select at most $max card(s)");
    }

    // "Choose Live cards" / "Choose Member" without a picker payload must not
    // silently finish the prompt (#395) — keep waiting for a real pick/skip.
    if ($choice === 'pick' && $pickIds === []) {
        throw new Exception('Select card(s) from the Waiting Room, or Skip');
    }

    if ($type === 'plspb2_wr_lives_deck_top') {
        $picked = plSPb2TakeWrLivesByIds($ownerP, $pickIds);
        $n = count($picked);
        if ($n > 0) {
            // Keep selection order: first picked stays on top of the deck.
            $ownerP['main_deck'] = array_merge($picked, $ownerP['main_deck']);
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] put $n Live card(s) from Waiting Room on top of the deck.");
        }
        unset($state['pending_prompt']);
        $state['seq']++;
        if (($state['phase'] ?? '') === 'live_start_effects' && function_exists('finishLiveStartEffects')) {
            return finishLiveStartEffects($state);
        }
        return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
    }

    if ($type === 'plspb2_wr_lives_deck_bottom_energy') {
        $picked = plSPb2TakeWrLivesByIds($ownerP, $pickIds);
        $n = count($picked);
        if ($n > 0) {
            foreach ($picked as $c) {
                $ownerP['main_deck'][] = $c;
            }
            $activated = activateEnergyForPlayer($ownerP, $n);
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] put $n Live card(s) on the bottom of the deck and activated $activated Energy.");
        }
        unset($state['pending_prompt']);
        $state['seq']++;
        return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
    }

    // Amazing Travel DNA: optional WR Member → deck bottom; −green on this Live.
    if ($type === 'plspb2_wr_member_deck_bottom_green') {
        $ab = is_array($prompt['ability'] ?? null) ? $prompt['ability'] : [];
        $subunit = (string)($ab['subunit'] ?? 'AZALEA');
        $maxCost = max(0, intval($ab['max_cost'] ?? 20));
        if ($pickIds === []) {
            // up_to Confirm with nothing selected = skip
            unset($state['pending_prompt']);
            $state['seq']++;
            if (($state['phase'] ?? '') === 'live_start_effects' && function_exists('finishLiveStartEffects')) {
                return finishLiveStartEffects($state);
            }
            return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
        }
        $picked = plSPb2TakeWrMembersByIds($ownerP, $pickIds, $subunit, $maxCost);
        if ($picked === []) {
            throw new Exception('Choose a Member from the Waiting Room');
        }
        $member = $picked[0];
        $ownerP['main_deck'][] = $member;
        $green = memberHeartColorCount($member, 'green');
        if (function_exists('memberBonusHeartCount')) {
            $green += memberBonusHeartCount($member, 'green');
        }
        $liveId = (string)($prompt['live_id'] ?? $prompt['source_id'] ?? '');
        if ($green > 0 && $liveId !== '' && function_exists('bumpLiveCardColorReduction')) {
            bumpLiveCardColorReduction($state, $owner, $liveId, 'green', $green);
        }
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$owner]['name'] .
            " — [$name] put $mName on the bottom of the deck" .
            ($green > 0 ? " (-$green Green heart requirement)." : '.'));
        unset($state['pending_prompt']);
        $state['seq']++;
        if (($state['phase'] ?? '') === 'live_start_effects' && function_exists('finishLiveStartEffects')) {
            return finishLiveStartEffects($state);
        }
        return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
    }

    return null;
}

function plSPb2FinishPrompt(array $state): array {
    unset($state['pending_prompt']);
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    if (($state['phase'] ?? '') === 'live_start_effects' && function_exists('finishLiveStartEffects')) {
        return finishLiveStartEffects($state);
    }
    return function_exists('finishPromptEffects') ? finishPromptEffects($state) : $state;
}

function plSPb2LiveStillInZone(array $state, string $pid, string $liveId): bool {
    if ($liveId === '') {
        return false;
    }
    foreach ($state['players'][$pid]['live_zone'] ?? [] as $c) {
        if (is_array($c) && (string)($c['instance_id'] ?? '') === $liveId) {
            return true;
        }
    }
    return false;
}

function plSPb2ApplyContinuousBlade(
    int $blade,
    array $member,
    array $state,
    string $pid,
    array $ab,
    string $slot = ''
): int {
    if (($ab['trigger'] ?? '') !== 'continuous') {
        return $blade;
    }
    if (($ab['type'] ?? '') !== 'blade_equal_waiting_side_group_if_live_zone_all_subunit') {
        return $blade;
    }
    $slots = $ab['slots'] ?? ['center'];
    if ($slot === '') {
        $slot = findMemberSlot($state['players'][$pid] ?? [], (string)($member['instance_id'] ?? ''));
    }
    if (!in_array($slot, $slots, true)) {
        return $blade;
    }
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    foreach ($state['players'][$pid]['live_zone'] ?? [] as $c) {
        if (!is_array($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        if ($subunit !== '' && !cardMatchesSubunit($c, $subunit)) {
            return $blade;
        }
    }
    $group = (string)($ab['group'] ?? 'Sunshine');
    $sum = 0;
    foreach (['left', 'right'] as $side) {
        $m = $state['players'][$pid]['stage'][$side] ?? null;
        if (!is_array($m) || !memberIsInWait($m) || !cardInGroup($m, $group)) {
            continue;
        }
        $sum += getMemberBlade($m, $state, $pid, $side);
    }
    return $blade + $sum;
}

function plSPb2UnstackLivesToDeckTop(array $state, string $pid, array $source, array $ab, array $ctx): array {
    $slot = (string)($ctx['slot'] ?? findMemberSlot($state['players'][$pid], (string)($source['instance_id'] ?? '')));
    if ($slot === '' || empty($state['players'][$pid]['stage'][$slot])) {
        return $state;
    }
    $group = (string)($ab['group'] ?? 'Sunshine');
    $stacked = [];
    foreach ($state['players'][$pid]['stage'][$slot]['stacked_members'] ?? [] as $c) {
        if (!is_array($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        if (isLiveTypeCard($c) && ($group === '' || cardInGroup($c, $group))) {
            $stacked[] = $c;
        }
    }
    $name = $source['name_en'] ?? $source['name'] ?? 'Member';
    if ($stacked === []) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] no Aqours Live cards under this Member.");
    }
    if (count($stacked) === 1) {
        return plSPb2PlaceUnstackedLives($state, $pid, (string)($source['instance_id'] ?? ''), $slot, $stacked, intval($ab['blade_per'] ?? 1), $name);
    }
    $state['pending_prompt'] = [
        'type'          => 'plspb2_unstack_lives_deck_top',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $source['instance_id'] ?? '',
        'source_slot'   => $slot,
        'source_name'   => $name,
        'ability'       => $ab,
        'candidates'    => array_map('cardPromptSummary', $stacked),
        'pick_count'    => count($stacked),
        'prompt'        => 'Put the Aqours Live cards under this Member on top of your deck. Pick order is deck order.',
        'choices'       => ['pick'],
        'choice_labels' => ['Choose order'],
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$name] Live Start: choose deck order for stacked Lives.");
}

function plSPb2PlaceUnstackedLives(
    array $state,
    string $pid,
    string $sourceId,
    string $slot,
    array $ordered,
    int $bladePer,
    string $name
): array {
    $ids = array_map(static fn($c) => (string)($c['instance_id'] ?? ''), $ordered);
    $kept = [];
    foreach ($state['players'][$pid]['stage'][$slot]['stacked_members'] ?? [] as $c) {
        if (!is_array($c) || in_array((string)($c['instance_id'] ?? ''), $ids, true)) {
            continue;
        }
        $kept[] = $c;
    }
    $state['players'][$pid]['stage'][$slot]['stacked_members'] = $kept;
    // First picked card ends on top of the deck.
    $state['players'][$pid]['main_deck'] = array_merge($ordered, $state['players'][$pid]['main_deck']);
    $n = count($ordered);
    $gain = $n * max(0, $bladePer);
    if ($gain > 0) {
        $state['players'][$pid]['stage'][$slot]['live_blade_bonus'] =
            intval($state['players'][$pid]['stage'][$slot]['live_blade_bonus'] ?? 0) + $gain;
    }
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$name] put $n Live card(s) on top of the deck (+$gain Blade until Live ends).");
}

function plSPb2BraveheartLiveStart(array $state, string $pid, array $source, array $ab): array {
    $opp = $pid === 'p1' ? 'p2' : 'p1';
    $subunit = (string)($ab['subunit'] ?? 'CYaRon！');
    $need = max(1, intval($ab['min_subunit'] ?? 2));
    $n = 0;
    foreach ($state['players'][$pid]['stage'] ?? [] as $m) {
        if (is_array($m) && cardMatchesSubunit($m, $subunit)) {
            $n++;
        }
    }
    $name = $source['name_en'] ?? $source['name'] ?? 'Live';
    if ($n < $need) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] needs $need $subunit Members.");
    }
    $hands = count($state['players'][$pid]['hand'] ?? []) + count($state['players'][$opp]['hand'] ?? []);
    $energy = function_exists('countCombinedEnergy')
        ? countCombinedEnergy($state)
        : (count($state['players']['p1']['energy_zone'] ?? []) + count($state['players']['p2']['energy_zone'] ?? []));
    $bumps = 0;
    if ($hands >= intval($ab['hand_total_min'] ?? 12)) {
        $bumps++;
    }
    if ($energy >= intval($ab['energy_total_min'] ?? 15)) {
        $bumps++;
    }
    if ($bumps <= 0) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] hand/Energy thresholds not met.");
    }
    $liveId = (string)($source['instance_id'] ?? '');
    $score = max(0, intval($ab['score'] ?? 1)) * $bumps;
    $hearts = max(0, intval($ab['heart_count'] ?? 1)) * $bumps;
    $color = (string)($ab['heart_color'] ?? 'red');
    if ($score > 0) {
        bumpLiveCardScore($state, $pid, $liveId, $score);
    }
    if ($hearts > 0 && $liveId !== '') {
        foreach ($state['players'][$pid]['live_zone'] as &$lc) {
            if (!$lc || (string)($lc['instance_id'] ?? '') !== $liveId) {
                continue;
            }
            if (!isset($lc['hearts_color_increase']) || !is_array($lc['hearts_color_increase'])) {
                $lc['hearts_color_increase'] = [];
            }
            $lc['hearts_color_increase'][$color] = intval($lc['hearts_color_increase'][$color] ?? 0) + $hearts;
            unset($lc);
            break;
        }
        unset($lc);
    }
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$name] score +$score and required $color hearts +$hearts.");
}

function plSPb2HopLiveSuccess(array $state, string $pid, array $source, array $ab, array $ctx): array {
    $group = (string)($ab['group'] ?? 'Sunshine');
    $need = max(1, intval($ab['count'] ?? 3));
    $members = [];
    foreach ($state['players'][$pid]['stage'] ?? [] as $m) {
        if (is_array($m) && cardInGroup($m, $group)) {
            $members[] = $m;
        }
    }
    $name = $source['name_en'] ?? $source['name'] ?? 'Live';
    if (count($members) < $need) {
        return $state;
    }
    $members = array_slice($members, 0, $need);
    $subs = [];
    foreach ($members as $m) {
        $matched = '';
        foreach (cardEffectiveSubunits($m) as $sub) {
            $matched = (string)$sub;
            break;
        }
        if ($matched === '') {
            return $state;
        }
        $subs[] = $matched;
    }
    $same = true;
    for ($i = 1, $c = count($subs); $i < $c; $i++) {
        if (!subunitNamesMatch($subs[0], $subs[$i]) && !plSPb2SubunitEquals($subs[0], $subs[$i])) {
            $same = false;
            break;
        }
    }
    if (!$same) {
        return $state;
    }
    $drawn = drawCardsForPlayer($state, $pid, 1);
    $state = addLog($state, $state['players'][$pid]['name'] .
        " — [$name] drew $drawn (3 $group Members share a unit name).");
    $names = [];
    foreach ($members as $m) {
        $names[cardNameKey($m)] = true;
    }
    $then = $ab['then_if_distinct_names'] ?? null;
    if (count($names) >= $need && is_array($then)) {
        // "1 Aqours card" is any card type — add_from_wr defaults to Members otherwise.
        if (!array_key_exists('filter', $then)) {
            $then['filter'] = '';
        }
        $state = resolveAbilityEffect($state, $pid, $source, $then, $ctx);
    }
    return $state;
}

function plSPb2MariWrBottomOffer(array $state, string $pid, array $source, array $ab): array {
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    $need = max(1, intval($ab['count'] ?? 3));
    $cands = [];
    $names = [];
    foreach ($state['players'][$pid]['waiting_room'] ?? [] as $c) {
        if (!is_array($c)) {
            continue;
        }
        mergeCardCatalogFields($c);
        if (!isMemberCard($c) || !cardMatchesSubunit($c, $subunit)) {
            continue;
        }
        $cands[] = $c;
        $names[cardNameKey($c)] = true;
    }
    $label = $source['name_en'] ?? $source['name'] ?? 'Member';
    if (count($names) < $need) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$label] needs $need differently named $subunit Members in the Waiting Room.");
    }
    $state['pending_prompt'] = [
        'type'          => 'plspb2_mari_wr_bottom',
        'step'          => 'confirm',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $source['instance_id'] ?? '',
        'source_name'   => $label,
        'ability'       => $ab,
        'candidates'    => array_map('cardPromptSummary', $cands),
        'pick_count'    => $need,
        'prompt'        => "Put $need differently named $subunit Members from your Waiting Room on the bottom of your deck?",
        'choices'       => ['yes', 'no'],
        'choice_labels' => ['Yes', 'No — Skip'],
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$label] optional On Enter (choose).");
}

function plSPb2WaitOppLowerBlade(array $state, string $pid, array $source, array $ab, array $ctx): array {
    $opp = $pid === 'p1' ? 'p2' : 'p1';
    $slot = (string)($ctx['slot'] ?? findMemberSlot($state['players'][$pid], (string)($source['instance_id'] ?? '')));
    $selfBlade = getMemberBlade($source, $state, $pid, $slot);
    $cands = [];
    foreach (['left', 'center', 'right'] as $s) {
        $m = $state['players'][$opp]['stage'][$s] ?? null;
        if (!is_array($m)) {
            continue;
        }
        if (getMemberBlade($m, $state, $opp, $s) < $selfBlade) {
            $cands[] = array_merge(cardPromptSummary($m), ['slot' => $s, 'owner' => $opp]);
        }
    }
    $name = $source['name_en'] ?? $source['name'] ?? 'Member';
    if ($cands === []) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] no opponent Member with fewer Blade.");
    }
    $choices = [];
    $labels = [];
    foreach ($cands as $c) {
        $choices[] = (string)$c['instance_id'];
        $labels[] = (string)($c['name_en'] ?? 'Member');
    }
    $state['pending_prompt'] = [
        'type'          => 'plspb2_pick_opp_member',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_name'   => $name,
        'ability'       => $ab,
        'candidates'    => $cands,
        'prompt'        => 'Put 1 opponent Member with fewer Blade than this Member into Wait.',
        'choices'       => $choices,
        'choice_labels' => $labels,
        'then'          => 'wait',
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$name] choose an opponent Member to Wait.");
}

function plSPb2Mari017Offer(array $state, string $pid, array $source, array $ab): array {
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    $selfId = (string)($source['instance_id'] ?? '');
    if (countOtherSubunitOnStage($state['players'][$pid], $subunit, $selfId) < 1) {
        return $state;
    }
    $name = $source['name_en'] ?? $source['name'] ?? 'Member';
    $state['pending_prompt'] = [
        'type'          => 'plspb2_mari_choice',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $selfId,
        'source_name'   => $name,
        'ability'       => $ab,
        'prompt'        => 'Choose 1: draw 1 card, or gain 1 Blue heart and wipe the opponent\'s surplus hearts.',
        'choices'       => ['draw', 'heart'],
        'choice_labels' => ['Draw 1', 'Blue heart + surplus wipe'],
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$name] choose an On Enter effect.");
}

function plSPb2SailorsLiveStart(array $state, string $pid, array $source, array $ab): array {
    return plSPb2SailorsOfferWait($state, $pid, $source, $ab);
}

function plSPb2GkStageMembers(array $p, string $subunit): array {
    $out = [];
    foreach (['left', 'center', 'right'] as $slot) {
        $m = $p['stage'][$slot] ?? null;
        if (!is_array($m)) {
            continue;
        }
        mergeCardCatalogFields($m);
        if (cardMatchesSubunit($m, $subunit)) {
            $out[] = array_merge(cardPromptSummary($m), ['slot' => $slot]);
        }
    }
    return $out;
}

function plSPb2SailorsOfferWait(array $state, string $pid, array $source, array $ab): array {
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    $need = max(1, intval($ab['count'] ?? 2));
    $cands = plSPb2GkStageMembers($state['players'][$pid], $subunit);
    $names = [];
    foreach ($cands as $c) {
        $names[(string)($c['name_en'] ?? '')] = true;
    }
    $label = $source['name_en'] ?? $source['name'] ?? 'Live';
    if (count($cands) < $need || count($names) < $need) {
        return plSPb2SailorsOfferOnEnter($state, $pid, $source, $ab);
    }
    $state['pending_prompt'] = [
        'type'          => 'plspb2_sailors',
        'step'          => 'wait_confirm',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $source['instance_id'] ?? '',
        'source_name'   => $label,
        'ability'       => $ab,
        'candidates'    => $cands,
        'pick_count'    => $need,
        'prompt'        => "Put $need differently named $subunit Members into Wait: this Live gets score +1?",
        'choices'       => ['yes', 'no'],
        'choice_labels' => ['Yes', 'No — Skip'],
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$label] Live Start: optional Wait for score.");
}

function plSPb2SailorsOfferOnEnter(array $state, string $pid, array $source, array $ab): array {
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    $cands = [];
    foreach (plSPb2GkStageMembers($state['players'][$pid], $subunit) as $c) {
        $slot = (string)($c['slot'] ?? '');
        $m = $state['players'][$pid]['stage'][$slot] ?? null;
        if (!is_array($m)) {
            continue;
        }
        mergeCardCatalogFields($m);
        foreach ($m['abilities'] ?? [] as $idx => $memberAb) {
            if (($memberAb['trigger'] ?? '') === 'on_enter') {
                $cands[] = $c;
                break;
            }
        }
    }
    $label = $source['name_en'] ?? $source['name'] ?? 'Live';
    if ($cands === []) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$label] no Guilty Kiss On Enter to resolve.");
    }
    $choices = [];
    $labels = [];
    foreach ($cands as $c) {
        $choices[] = (string)$c['instance_id'];
        $labels[] = (string)($c['name_en'] ?? 'Member');
    }
    $choices[] = 'skip';
    $labels[] = 'Skip';
    $state['pending_prompt'] = [
        'type'          => 'plspb2_sailors',
        'step'          => 'on_enter',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $source['instance_id'] ?? '',
        'source_name'   => $label,
        'ability'       => $ab,
        'candidates'    => $cands,
        'prompt'        => 'Resolve 1 On Enter ability of 1 Guilty Kiss Member on your Stage?',
        'choices'       => $choices,
        'choice_labels' => $labels,
    ];
    return addLog($state, $state['players'][$pid]['name'] .
        " — [$label] Live Start: optional On Enter.");
}

function plSPb2ResolveAutoOnLiveWr(array $state, string $pid, array $liveCard): array {
    if (!empty($state['pending_prompt'])) {
        return $state;
    }
    mergeCardCatalogFields($liveCard);
    if (!isLiveTypeCard($liveCard) || !cardInGroup($liveCard, 'Sunshine')) {
        return $state;
    }
    $liveId = (string)($liveCard['instance_id'] ?? '');
    if (!empty($state['_plspb2_chika_done'][$liveId])) {
        return $state;
    }
    $asked = $state['_plspb2_chika_asked'][$liveId] ?? [];
    foreach (['left', 'center', 'right'] as $slot) {
        $m = $state['players'][$pid]['stage'][$slot] ?? null;
        if (!is_array($m)) {
            continue;
        }
        mergeCardCatalogFields($m);
        $mid = (string)($m['instance_id'] ?? '');
        if ($mid === '' || in_array($mid, $asked, true)) {
            continue;
        }
        $has = false;
        foreach ($m['abilities'] ?? [] as $ab) {
            if (($ab['trigger'] ?? '') === 'auto'
                && ($ab['type'] ?? '') === 'auto_stack_own_live_from_live_zone_under') {
                $has = true;
                break;
            }
        }
        if (!$has) {
            continue;
        }
        $mName = $m['name_en'] ?? $m['name'] ?? 'Member';
        $liveName = $liveCard['name_en'] ?? $liveCard['name'] ?? 'Live';
        $state['pending_prompt'] = [
            'type'          => 'plspb2_chika_stack',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $mid,
            'source_slot'   => $slot,
            'source_name'   => $mName,
            'live_id'       => $liveId,
            'live_card'     => $liveCard,
            'prompt'        => "Put $liveName under $mName?",
            'choices'       => ['yes', 'no'],
            'choice_labels' => ['Yes', 'No — Skip'],
        ];
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$mName] may put the Live under this Member.");
    }
    return $state;
}

function plSPb2TakeLiveById(array &$state, string $pid, string $liveId): ?array {
    foreach (['live_zone', 'waiting_room'] as $zone) {
        foreach ($state['players'][$pid][$zone] ?? [] as $i => $c) {
            if (!is_array($c) || (string)($c['instance_id'] ?? '') !== $liveId) {
                continue;
            }
            array_splice($state['players'][$pid][$zone], $i, 1);
            return $c;
        }
    }
    return null;
}

/** Other Stage Members matching $subunit, excluding $sourceId. */
function plSPb2CountOtherStageSubunit(array $p, string $subunit, string $sourceId): int {
    $n = 0;
    foreach ($p['stage'] ?? [] as $m) {
        if (!is_array($m)) {
            continue;
        }
        mergeCardCatalogFields($m);
        if ($sourceId !== '' && (string)($m['instance_id'] ?? '') === $sourceId) {
            continue;
        }
        if ($subunit !== '' && !cardMatchesSubunit($m, $subunit)) {
            continue;
        }
        $n++;
    }
    return $n;
}

function plSPb2LookRevealPerOtherSubunit(array $state, string $pid, array $source, array $ab): array {
    $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
    $sourceId = (string)($source['instance_id'] ?? '');
    $others = plSPb2CountOtherStageSubunit($state['players'][$pid], $subunit, $sourceId);
    $name = $source['name_en'] ?? $source['name'] ?? 'Member';
    if ($others <= 0) {
        return addLog($state, $state['players'][$pid]['name'] .
            " — [$name] no other $subunit Member on Stage.");
    }
    $state['_plspb2_look_repeat'] = [
        'pid' => $pid,
        'name' => $name,
        'look' => max(1, intval($ab['look'] ?? 2)),
        'pick' => max(1, intval($ab['pick'] ?? 1)),
        'remaining' => $others,
    ];
    return plSPb2ContinueLookRevealRepeat($state);
}

/** Start the next look-2 / add-1 step, or clear the repeat when none remain. */
function plSPb2ContinueLookRevealRepeat(array $state): array {
    if (!empty($state['pending_prompt'])) {
        return $state;
    }
    $repeat = $state['_plspb2_look_repeat'] ?? null;
    if (!is_array($repeat)) {
        return $state;
    }
    $pid = (string)($repeat['pid'] ?? '');
    $remaining = intval($repeat['remaining'] ?? 0);
    if ($pid === '' || !isset($state['players'][$pid]) || $remaining <= 0) {
        unset($state['_plspb2_look_repeat']);
        return $state;
    }
    $state['_plspb2_look_repeat']['remaining'] = $remaining - 1;
    $name = (string)($repeat['name'] ?? 'Member');
    $cfg = [
        'type' => 'look_reveal_filter',
        'look' => max(1, intval($repeat['look'] ?? 2)),
        'pick' => max(1, intval($repeat['pick'] ?? 1)),
        'optional_pick' => false,
        'filter' => '',
    ];
    $p = &$state['players'][$pid];
    $state = beginLookRevealPick($state, $pid, $name, $p, $cfg);
    unset($p);
    if (empty($state['pending_prompt'])) {
        return plSPb2ContinueLookRevealRepeat($state);
    }
    return $state;
}

function plSPb2FlushLiveWrRest(array $state): array {
    $rest = $state['_plspb2_live_wr_rest'] ?? null;
    unset($state['_plspb2_live_wr_rest']);
    if (!is_array($rest)) {
        return $state;
    }
    $pid = (string)($rest['pid'] ?? '');
    $lives = array_values($rest['lives'] ?? []);
    if ($pid === '' || !isset($state['players'][$pid])) {
        return $state;
    }
    foreach ($lives as $i => $live) {
        if (!is_array($live)) {
            continue;
        }
        if (!empty($state['pending_prompt'])) {
            $state['_plspb2_live_wr_rest'] = [
                'pid' => $pid,
                'lives' => array_values(array_slice($lives, $i)),
            ];
            return $state;
        }
        $state = plSPb2ResolveAutoOnLiveWr($state, $pid, $live);
        if (!empty($state['pending_prompt'])) {
            $state['_plspb2_live_wr_rest'] = [
                'pid' => $pid,
                'lives' => array_values(array_slice($lives, $i + 1)),
            ];
            return $state;
        }
        if (function_exists('sBp6ResolveAutoOnLiveWr')) {
            $state = sBp6ResolveAutoOnLiveWr($state, $pid, $live);
        }
    }
    return $state;
}

function plSPb2WipeSurplusAtPerformanceEnd(array $state, string $performedPid): array {
    $owner = $performedPid === 'p1' ? 'p2' : 'p1';
    if (empty($state['_plspb2_opp_surplus_wipe'][$owner])) {
        return $state;
    }
    $lost = intval($state['_live_excess_hearts'][$performedPid] ?? 0);
    $state['_live_excess_hearts'][$performedPid] = 0;
    $state['_live_excess_heart_colors'][$performedPid] = [];
    $state['_live_success_no_excess'][$performedPid] = true;
    if ($lost > 0) {
        $state = addLog($state, ($state['players'][$performedPid]['name'] ?? 'Opponent') .
            " loses $lost surplus heart(s).");
    }
    return $state;
}

function plSPb2OppWaitCandidates(array $state, string $pid, int $maxPrinted): array {
    $opp = $pid === 'p1' ? 'p2' : 'p1';
    $cands = [];
    foreach (['left', 'center', 'right'] as $slot) {
        $m = $state['players'][$opp]['stage'][$slot] ?? null;
        if (!is_array($m)) {
            continue;
        }
        mergeCardCatalogFields($m);
        if (intval($m['blade'] ?? 0) <= $maxPrinted) {
            $cands[] = array_merge(cardPromptSummary($m), ['slot' => $slot, 'owner' => $opp]);
        }
    }
    return $cands;
}

function plSPb2OpenOppWaitPick(array $state, string $pid, array $prompt, array $cands): array {
    $choices = [];
    $labels = [];
    foreach ($cands as $c) {
        $choices[] = (string)$c['instance_id'];
        $labels[] = (string)($c['name_en'] ?? 'Member');
    }
    $state['pending_prompt'] = [
        'type'          => 'plspb2_pick_opp_member',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_name'   => $prompt['source_name'] ?? 'Member',
        'ability'       => $prompt['ability'] ?? [],
        'candidates'    => $cands,
        'prompt'        => 'Put 1 opponent Member with 2 or fewer printed Blade into Wait.',
        'choices'       => $choices,
        'choice_labels' => $labels,
        'then'          => 'wait',
    ];
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    return $state;
}

function plSPb2ResolveNovelPrompt(array $state, string $owner, array $prompt, string $choice, array $data): ?array {
    $type = (string)($prompt['type'] ?? '');
    $known = [
        'plspb2_optional_discard_look',
        'plspb2_chika_stack',
        'plspb2_unstack_lives_deck_top',
        'plspb2_mari_wr_bottom',
        'plspb2_pick_opp_member',
        'plspb2_mari_choice',
        'plspb2_sailors',
    ];
    if (!in_array($type, $known, true)) {
        return null;
    }
    $ownerP = &$state['players'][$owner];
    $name = (string)($prompt['source_name'] ?? 'Member');
    $ab = is_array($prompt['ability'] ?? null) ? $prompt['ability'] : [];

    if ($type === 'plspb2_optional_discard_look') {
        if ($choice === 'no' || $choice === 'skip') {
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] skipped optional On Enter effect.");
            return plSPb2FinishPrompt($state);
        }
        if ($choice !== 'yes') {
            throw new Exception('Invalid choice');
        }
        $ids = $data['discard_ids'] ?? [];
        if (!is_array($ids) || count($ids) !== 1) {
            throw new Exception('Must select exactly 1 card to discard');
        }
        discardFromHandByIds($ownerP, $ids, $state, $owner);
        unset($state['pending_prompt']);
        $cfg = [
            'type' => 'look_reveal_filter',
            'look' => intval($ab['look'] ?? 5),
            'pick' => intval($ab['pick'] ?? 1),
            'optional_pick' => true,
            'filter' => (string)($ab['filter'] ?? ''),
            'group' => (string)($ab['group'] ?? ''),
            'subunit' => (string)($ab['subunit'] ?? ''),
            'required_heart_color' => (string)($ab['required_heart_color'] ?? ''),
            'no_blade_heart' => !empty($ab['no_blade_heart']),
        ];
        $state = beginLookRevealPick($state, $owner, $name, $ownerP, $cfg);
        if (!empty($state['pending_prompt'])) {
            $state['seq'] = intval($state['seq'] ?? 0) + 1;
            return $state;
        }
        return plSPb2FinishPrompt($state);
    }

    if ($type === 'plspb2_chika_stack') {
        $liveId = (string)($prompt['live_id'] ?? '');
        $asked = $state['_plspb2_chika_asked'][$liveId] ?? [];
        $asked[] = (string)($prompt['source_id'] ?? '');
        $state['_plspb2_chika_asked'][$liveId] = $asked;
        if ($choice === 'yes') {
            $card = plSPb2TakeLiveById($state, $owner, $liveId);
            $slot = (string)($prompt['source_slot'] ?? '');
            if ($card && $slot !== '' && !empty($state['players'][$owner]['stage'][$slot])) {
                if (!isset($state['players'][$owner]['stage'][$slot]['stacked_members'])) {
                    $state['players'][$owner]['stage'][$slot]['stacked_members'] = [];
                }
                $state['players'][$owner]['stage'][$slot]['stacked_members'][] = $card;
                $state = addLog($state, $state['players'][$owner]['name'] .
                    " — [$name] put a Live under this Member.");
                unset($state['_plspb2_chika_asked'][$liveId]);
                $state['_plspb2_chika_done'][$liveId] = true;
                return plSPb2FinishPrompt($state);
            }
        }
        $live = is_array($prompt['live_card'] ?? null) ? $prompt['live_card'] : ['instance_id' => $liveId, 'card_type' => 'ライブ', 'group' => 'Sunshine'];
        unset($state['pending_prompt']);
        $state = plSPb2ResolveAutoOnLiveWr($state, $owner, $live);
        if (!empty($state['pending_prompt'])) {
            $state['seq'] = intval($state['seq'] ?? 0) + 1;
            return $state;
        }
        unset($state['_plspb2_chika_asked'][$liveId]);
        $state['_plspb2_chika_done'][$liveId] = true;
        if (function_exists('sBp6ResolveAutoOnLiveWr')) {
            $state = sBp6ResolveAutoOnLiveWr($state, $owner, $live);
            if (!empty($state['pending_prompt'])) {
                $state['seq'] = intval($state['seq'] ?? 0) + 1;
                return $state;
            }
        }
        return plSPb2FinishPrompt($state);
    }

    if ($type === 'plspb2_unstack_lives_deck_top') {
        $ids = $data['card_ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [];
        }
        $slot = (string)($prompt['source_slot'] ?? '');
        $need = max(1, intval($prompt['pick_count'] ?? 1));
        if (count($ids) !== $need) {
            throw new Exception("Choose all $need stacked Live cards in deck order");
        }
        $byId = [];
        foreach ($state['players'][$owner]['stage'][$slot]['stacked_members'] ?? [] as $c) {
            if (is_array($c)) {
                $byId[(string)($c['instance_id'] ?? '')] = $c;
            }
        }
        $ordered = [];
        foreach ($ids as $id) {
            $id = (string)$id;
            if (!isset($byId[$id])) {
                throw new Exception('Choose the Live cards stacked under this Member');
            }
            $ordered[] = $byId[$id];
        }
        $state = plSPb2PlaceUnstackedLives(
            $state,
            $owner,
            (string)($prompt['source_id'] ?? ''),
            $slot,
            $ordered,
            intval($ab['blade_per'] ?? 1),
            $name
        );
        return plSPb2FinishPrompt($state);
    }

    if ($type === 'plspb2_mari_wr_bottom') {
        $step = (string)($prompt['step'] ?? 'confirm');
        if ($choice === 'no' || $choice === 'skip') {
            return plSPb2FinishPrompt($state);
        }
        if ($step === 'confirm') {
            if ($choice !== 'yes' && $choice !== 'pick') {
                throw new Exception('Invalid choice');
            }
            $ids = $data['card_ids'] ?? [];
            if (!is_array($ids) || $ids === []) {
                $prompt['step'] = 'pick';
                $prompt['choices'] = ['pick', 'skip'];
                $prompt['choice_labels'] = ['Choose Members', 'Skip'];
                $state['pending_prompt'] = $prompt;
                $state['seq'] = intval($state['seq'] ?? 0) + 1;
                return $state;
            }
        }
        $ids = array_values(array_filter(array_map('strval', $data['card_ids'] ?? [])));
        $need = max(1, intval($ab['count'] ?? 3));
        if (count($ids) !== $need) {
            throw new Exception("Choose $need Members");
        }
        $subunit = (string)($ab['subunit'] ?? 'Guilty Kiss');
        $picked = plSPb2TakeWrMembersByIds($ownerP, $ids, $subunit, 0);
        $names = [];
        foreach ($picked as $c) {
            $names[cardNameKey($c)] = true;
        }
        if (count($picked) !== $need || count($names) !== $need) {
            foreach ($picked as $c) {
                $ownerP['waiting_room'][] = $c;
            }
            throw new Exception("Choose $need differently named $subunit Members");
        }
        foreach ($picked as $c) {
            $ownerP['main_deck'][] = $c;
        }
        $state = addLog($state, $state['players'][$owner]['name'] .
            " — [$name] put $need Members on the bottom of the deck.");
        unset($state['pending_prompt']);
        $cands = plSPb2OppWaitCandidates($state, $owner, intval($ab['max_printed_blade'] ?? 2));
        if ($cands === []) {
            return plSPb2FinishPrompt($state);
        }
        return plSPb2OpenOppWaitPick($state, $owner, $prompt, $cands);
    }

    if ($type === 'plspb2_pick_opp_member') {
        if ($choice === 'skip' || $choice === 'no') {
            return plSPb2FinishPrompt($state);
        }
        $opp = $owner === 'p1' ? 'p2' : 'p1';
        $target = $choice !== '' ? $choice : (string)($data['card_id'] ?? '');
        $found = false;
        foreach (['left', 'center', 'right'] as $slot) {
            $m = &$state['players'][$opp]['stage'][$slot];
            if (is_array($m) && (string)($m['instance_id'] ?? '') === $target) {
                waitMember($m, $state);
                $found = true;
                unset($m);
                break;
            }
            unset($m);
        }
        if (!$found) {
            throw new Exception('Choose an opponent Stage Member');
        }
        $state = addLog($state, $state['players'][$owner]['name'] .
            " — [$name] put an opponent Member into Wait.");
        return plSPb2FinishPrompt($state);
    }

    if ($type === 'plspb2_mari_choice') {
        if ($choice === 'draw') {
            $drawn = drawCardsForPlayer($state, $owner, 1);
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] drew $drawn.");
            return plSPb2FinishPrompt($state);
        }
        if ($choice === 'heart') {
            addBonusHeartsToModifier($state, $owner, [['color' => 'blue', 'count' => 1]]);
            $state['_plspb2_opp_surplus_wipe'][$owner] = true;
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] gained 1 Blue heart until Live ends.");
            return plSPb2FinishPrompt($state);
        }
        throw new Exception('Invalid choice');
    }

    if ($type === 'plspb2_sailors') {
        $step = (string)($prompt['step'] ?? '');
        $source = [
            'instance_id' => $prompt['source_id'] ?? '',
            'name_en' => $name,
        ];
        if ($step === 'wait_confirm') {
            if ($choice === 'no' || $choice === 'skip') {
                unset($state['pending_prompt']);
                $state = plSPb2SailorsOfferOnEnter($state, $owner, $source, $ab);
                if (!empty($state['pending_prompt'])) {
                    $state['seq'] = intval($state['seq'] ?? 0) + 1;
                    return $state;
                }
                return plSPb2FinishPrompt($state);
            }
            $ids = $data['card_ids'] ?? [];
            if (!is_array($ids) || $ids === []) {
                $prompt['step'] = 'wait_pick';
                $prompt['choices'] = ['pick', 'skip'];
                $prompt['choice_labels'] = ['Choose Members', 'Skip'];
                $state['pending_prompt'] = $prompt;
                $state['seq'] = intval($state['seq'] ?? 0) + 1;
                return $state;
            }
            $choice = 'pick';
            $step = 'wait_pick';
        }
        if ($step === 'wait_pick') {
            if ($choice === 'no' || $choice === 'skip') {
                unset($state['pending_prompt']);
                $state = plSPb2SailorsOfferOnEnter($state, $owner, $source, $ab);
                if (!empty($state['pending_prompt'])) {
                    $state['seq'] = intval($state['seq'] ?? 0) + 1;
                    return $state;
                }
                return plSPb2FinishPrompt($state);
            }
            $ids = array_values(array_filter(array_map('strval', $data['card_ids'] ?? [])));
            $need = max(1, intval($ab['count'] ?? 2));
            if (count($ids) !== $need) {
                throw new Exception("Choose $need Members");
            }
            $names = [];
            foreach ($ids as $id) {
                $slot = findMemberSlot($ownerP, $id);
                $m = $slot !== '' ? ($ownerP['stage'][$slot] ?? null) : null;
                if (!is_array($m) || !cardMatchesSubunit($m, (string)($ab['subunit'] ?? 'Guilty Kiss'))) {
                    throw new Exception('Choose Guilty Kiss Members on your Stage');
                }
                $names[cardNameKey($m)] = true;
            }
            if (count($names) !== $need) {
                throw new Exception('Choose differently named Members');
            }
            foreach ($ids as $id) {
                $slot = findMemberSlot($state['players'][$owner], $id);
                if ($slot !== '') {
                    waitMember($state['players'][$owner]['stage'][$slot], $state);
                }
            }
            bumpLiveCardScore($state, $owner, (string)($prompt['source_id'] ?? ''), intval($ab['score'] ?? 1));
            $state = addLog($state, $state['players'][$owner]['name'] .
                " — [$name] Waited $need Members: score +1.");
            unset($state['pending_prompt']);
            $state = plSPb2SailorsOfferOnEnter($state, $owner, $source, $ab);
            if (!empty($state['pending_prompt'])) {
                $state['seq'] = intval($state['seq'] ?? 0) + 1;
                return $state;
            }
            return plSPb2FinishPrompt($state);
        }
        if ($step === 'on_enter') {
            if ($choice === 'skip' || $choice === 'no') {
                return plSPb2FinishPrompt($state);
            }
            $slot = findMemberSlot($ownerP, $choice);
            $member = $slot !== '' ? ($ownerP['stage'][$slot] ?? null) : null;
            if (!is_array($member)) {
                throw new Exception('Choose a Guilty Kiss Member on your Stage');
            }
            mergeCardCatalogFields($member);
            $onEnter = [];
            foreach ($member['abilities'] ?? [] as $memberAb) {
                if (($memberAb['trigger'] ?? '') === 'on_enter') {
                    $onEnter[] = $memberAb;
                }
            }
            if ($onEnter === []) {
                throw new Exception('That Member has no On Enter ability');
            }
            unset($state['pending_prompt']);
            // Resolve only this Member's On Enter list — do not re-fire enter listeners.
            $state = continueOnEnterAbilityList($state, $owner, $member, $slot, [$onEnter[0]], true);
            if (!empty($state['pending_prompt'])) {
                $state['seq'] = intval($state['seq'] ?? 0) + 1;
                return $state;
            }
            return plSPb2FinishPrompt($state);
        }
    }

    return null;
}
