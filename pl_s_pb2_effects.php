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
