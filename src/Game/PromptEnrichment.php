<?php
/**
 * Prompt UI enrichment, PvP timeout / anti-softlock, and optional discard resolution.
 * Extracted from effects.php (Issue #36 Phase 15).
 */

/** Internal yes/no shell for optional_discard_prompt resolution (never omit choices). */
function buildInternalOptionalDiscardConfirmPrompt(
    array $state,
    string $owner,
    array $source,
    array $ab,
    string $sourceName,
    bool $liveStart
): array {
    return enrichSelfActivationPrompt($state, [
        'type'          => 'optional_discard_prompt',
        'owner'         => $owner,
        'responder'     => $owner,
        'source_id'     => $source['instance_id'] ?? '',
        'source_name'   => $sourceName,
        'prompt'        => $ab['prompt'] ?? ($liveStart ? 'Use optional Live Start effect?' : 'Use optional effect?'),
        'choices'       => ['yes', 'no'],
        'choice_labels' => ['Yes', 'No — Skip'],
        'ability'       => $ab,
        'live_start'    => $liveStart,
    ]);
}

function extractAbilityLineFromCardText(string $text, string $triggerLabel): ?string {
    foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (stripos($line, '[' . $triggerLabel . ']') !== false) {
            return $line;
        }
    }
    return null;
}

function describeThenEffect(array $then): string {
    if (empty($then)) {
        return '';
    }
    $type = $then['type'] ?? '';
    if ($type === 'blade_bonus') {
        return 'gain +' . intval($then['amount'] ?? 1) . ' Blade until this Live ends';
    }
    if ($type === 'blade_bonus_per_live_zone') {
        return 'gain +' . intval($then['amount'] ?? 1) . ' Blade for each Live card in your Live zone until this Live ends';
    }
    if ($type === 'live_score_bonus') {
        return 'gain +' . intval($then['amount'] ?? 1) . ' Live Score';
    }
    if ($type === 'draw') {
        return 'draw ' . intval($then['count'] ?? 1) . ' card(s)';
    }
    if ($type === 'look_reveal_filter' || $type === 'look_reveal_named') {
        $look = intval($then['look'] ?? 3);
        $pick = intval($then['pick'] ?? 1);
        return "look at the top $look cards of your deck and add $pick to your hand";
    }
    if ($type === 'activate_energy') {
        $max = intval($then['max'] ?? $then['count'] ?? 1);
        return 'activate up to ' . $max . ' Energy';
    }
    if ($type === 'add_from_waiting_room') {
        $filter = $then['filter'] ?? 'member';
        $count = intval($then['count'] ?? 1);
        return "add $count $filter card(s) from your Waiting Room to your hand";
    }
    return '';
}

function synthesizeAbilityEffectText(array $ab): string {
    $trigger = abilityTriggerLabel($ab['trigger'] ?? '');
    $type = $ab['type'] ?? '';
    $bracket = "[$trigger]";

    if ($type === 'optional_pay_energy') {
        $cost = intval($ab['cost'] ?? 0);
        $thenDesc = describeThenEffect($ab['then'] ?? []);
        return $thenDesc !== ''
            ? "$bracket You may pay $cost Energy: $thenDesc."
            : "$bracket You may pay $cost Energy for this effect.";
    }
    if ($type === 'optional_pay_energy_on_enter' || $type === 'optional_pay_energy_if_baton') {
        $cost = intval($ab['cost'] ?? 0);
        $thenDesc = describeThenEffect($ab['then'] ?? []);
        return $thenDesc !== ''
            ? "$bracket You may pay $cost Energy: $thenDesc."
            : "$bracket You may pay $cost Energy for this On Enter effect.";
    }
    if ($type === 'optional_discard_hand') {
        $n = intval($ab['discard'] ?? 1);
        $thenDesc = describeThenEffect($ab['then'] ?? []);
        return $thenDesc !== ''
            ? "$bracket Put $n card(s) from your hand into the Waiting Room: $thenDesc."
            : "$bracket Put $n card(s) from your hand into the Waiting Room.";
    }
    if (!empty($ab['prompt']) && is_string($ab['prompt'])) {
        return $bracket . ' ' . trim($ab['prompt']);
    }
    return $bracket . ' Optional effect — see card text.';
}

function abilityEffectTextFromSource(?array $source, array $ab, ?int $abilityIndex = null): string {
    // A grafted skill (Live Tour) is not in its card's own text: it carries the line it was copied from.
    if (!empty($ab['tour_graft']) && is_string($ab['tour_text'] ?? null) && $ab['tour_text'] !== '') {
        return $ab['tour_text'];
    }
    if (!$source) {
        return synthesizeAbilityEffectText($ab);
    }
    $text = trim($source['text'] ?? '');
    if ($text === '') {
        return synthesizeAbilityEffectText($ab);
    }
    $trigger = $ab['trigger'] ?? 'live_start';
    $labels = [abilityTriggerLabel($trigger)];
    if ($trigger === 'on_enter_or_live_start') {
        $labels = ['Live Start', 'On Enter'];
    }
    foreach ($labels as $label) {
        $line = extractAbilityLineFromCardText($text, $label);
        if ($line !== null) {
            return $line;
        }
    }
    if ($abilityIndex !== null && !empty($source['abilities'][$abilityIndex]['prompt'])) {
        return '[' . abilityTriggerLabel($trigger) . '] ' . trim($source['abilities'][$abilityIndex]['prompt']);
    }
    return synthesizeAbilityEffectText($ab);
}

function isSelfActivationPromptType(string $type): bool {
    static $types = [
        'optional_live_start',
        'optional_pay_energy_on_enter',
        'optional_pay_energy_live_start',
        'optional_pay_energy_if_baton',
        'optional_pay_energy_live_success',
        'optional_pay_energy_add_from_wr',
        'optional_pay_energy_up_to',
        'optional_discard_hand',
        'optional_discard_surveil',
        'optional_discard_add_from_wr',
        'optional_discard_named',
        'optional_discard_same_group',
        'optional_discard_prompt',
        'optional_discard_mill_wr_add_member',
        'optional_discard_blade_draw_if_live',
        'optional_wait_self_wait_opp',
        'optional_wait_self_add_wr',
        'optional_wait_self',
        'optional_wait_self_center_blade',
        'optional_wr_member_reenter',
        'optional_pay_play_hand_member',
        'optional_negate_member_live_start_add_wr',
        'optional_reveal_live_deck_bottom_surveil',
        'optional_wr_member_deck_top_blade',
        'optional_success_live_swap',
        'optional_success_wr_live_swap',
        'optional_named_live_zone_from_hand',
        'optional_return_member_energy',
        'optional_wait_subunit_opp_pick_active',
        'optional_wait_group_member_draw_discard',
        'optional_wait_group_member_blade',
        'optional_wait_mus_hearts',
        'optional_wait_up_to_group_live_score',
        'wait_other_group_draw',
        'auto_on_ally_wait_activate_blade',
        'optional_position_change_all_muse',
        'optional_formation_change_group',
        'live_start_pay_or_discard',
    ];
    return in_array($type, $types, true);
}

function enrichSelfActivationPrompt(array $state, array $prompt): array {
    return enrichAbilityContextPrompt($state, $prompt, true);
}

function enrichAbilityContextPrompt(array $state, array $prompt, bool $selfActivationOnly = false): array {
    $type = $prompt['type'] ?? '';
    $owner = $prompt['owner'] ?? '';
    $responder = $prompt['responder'] ?? '';
    if ($owner === '' || $responder !== $owner) {
        return $prompt;
    }
    if ($selfActivationOnly && !isSelfActivationPromptType($type)) {
        return $prompt;
    }
    if (!empty($prompt['effect_text'])) {
        return $prompt;
    }
    $ab = $prompt['ability'] ?? [];
    if (empty($ab)) {
        return $prompt;
    }
    $sourceId = $prompt['source_id'] ?? '';
    $source = $sourceId !== '' ? findSourceCard($state, $owner, $sourceId) : null;
    if (!$source && $sourceId !== '') {
        $source = findLiveStartSourceCard($state, $owner, $sourceId);
    }
    if (!$source && $sourceId !== '') {
        $p = $state['players'][$owner] ?? [];
        foreach (array_merge(
            $p['hand'] ?? [],
            $p['waiting_room'] ?? [],
            array_values(array_filter($p['stage'] ?? [])),
            $p['live_zone'] ?? []
        ) as $c) {
            if (($c['instance_id'] ?? '') === $sourceId) {
                $source = $c;
                break;
            }
        }
    }
    $prompt['effect_text'] = abilityEffectTextFromSource(
        $source,
        $ab,
        isset($prompt['ability_index']) ? intval($prompt['ability_index']) : null
    );
    $prompt['trigger_label'] = abilityTriggerLabel($ab['trigger'] ?? '');
    return $prompt;
}

/** Prompt types that are always optional (no mandatory phase timer). */
function isOptionalPromptType(string $type): bool {
    if (str_starts_with($type, 'optional_')) {
        return true;
    }
    static $optionalTypes = [
        'look_top_optional_wr',
        'opp_may_discard_or_modifier',
        'reveal_live_opp_discard_or_blade',
        'pick_surveil_heart_threshold',
    ];
    return in_array($type, $optionalTypes, true);
}

/** True when a pending prompt must be answered (not skip/no-only optional activation). */
function isMandatorySkillPrompt(array $prompt): bool {
    if (!empty($prompt['optional'])) {
        return false;
    }
    $type = $prompt['type'] ?? '';
    if (isOptionalPromptType($type)) {
        return false;
    }
    $choices = $prompt['choices'] ?? [];
    if (!empty($choices)) {
        $mandatory = array_values(array_diff($choices, ['skip', 'no', 'cancel']));
        if (empty($mandatory) && (in_array('skip', $choices, true) || in_array('no', $choices, true))) {
            return false;
        }
    }
    return true;
}

/** Default resolution when a PvP phase timer expires during a pending skill prompt. */
function buildTimeoutPromptResolution(array $state, string $pid, array $prompt): array {
    $type = $prompt['type'] ?? '';
    $owner = $prompt['owner'] ?? $pid;
    $ownerP = $state['players'][$owner] ?? $state['players'][$pid];

    switch ($type) {
        case 'surveil_arrange':
            $looked = $state['surveil_stash'] ?? [];
            $ids = array_column($looked, 'instance_id');
            if (empty($ids)) {
                $ids = array_column($prompt['looked_cards'] ?? [], 'instance_id');
            }
            return ['choice' => 'confirm', 'top_ids' => $ids, 'wr_ids' => []];

        case 'live_success_order_sources':
        case 'live_start_order_sources':
            return [
                'card_ids' => array_values(array_filter(array_map(
                    static fn($c) => is_array($c) ? (string)($c['instance_id'] ?? '') : '',
                    $prompt['candidates'] ?? []
                ))),
            ];

        case 'look_top_optional_wr':
            return ['choice' => 'no'];

        case 'optional_wait_group_member_draw_discard':
            if (($prompt['step'] ?? '') === 'pick_member') {
                $id = $prompt['stage_members'][0]['instance_id'] ?? '';
                return $id !== '' ? ['member_id' => $id] : ['choice' => 'no'];
            }
            return ['choice' => 'no'];

        case 'wait_own_member_discard_draw':
            $id = $prompt['stage_members'][0]['instance_id'] ?? '';
            return $id !== '' ? ['member_id' => $id] : ['choice' => 'skip'];

        case 'wait_other_group_draw':
            $id = $prompt['stage_members'][0]['instance_id'] ?? '';
            return $id !== '' ? ['member_id' => $id] : ['choice' => 'skip'];

        case 'effect_discard_hand':
            $need = intval($prompt['count'] ?? 1);
            $hand = $ownerP['hand'] ?? [];
            $ids = array_slice(array_column($hand, 'instance_id'), 0, $need);
            if (($prompt['pick_mode'] ?? '') === 'deck_top') {
                return ['card_ids' => $ids];
            }
            return ['discard_ids' => $ids];

        case 'mandatory_discard_look_reveal':
        case 'mandatory_discard_group_branch':
        case 'mandatory_discard_color_threshold_reveal5':
        case 'sbp5_draw_deck_bottom':
        case 'sbp6_discard_after_draw':
        case 'bp5_discard_pay_wr_live_score':
            if ($type === 'bp5_discard_pay_wr_live_score' && ($prompt['step'] ?? '') === 'pick_live') {
                return ['choice' => 'skip'];
            }
            $need = intval($prompt['count'] ?? $prompt['bottom_count'] ?? $prompt['discard_count'] ?? 1);
            $ids = array_slice(array_column($ownerP['hand'] ?? [], 'instance_id'), 0, $need);
            return ['discard_ids' => $ids];

        case 'maki_reveal5_choose_color':
            $choices = $prompt['choices'] ?? ['pink'];
            return ['choice' => $choices[0] ?? 'pink'];

        case 'maki_reveal5_pick_mus':
            $id = $prompt['candidates'][0]['instance_id'] ?? '';
            return $id !== '' ? ['card_id' => $id] : [];

        case 'optional_live_start':
            return ['choice' => 'no'];

        case 'spbp5_repeat_mill_blade':
        case 'spbp5_energy_wait_opp_draw':
        case 'spbp5_wr_pay_add_hand':
            return ['choice' => 'no'];

        case 'optional_discard_prompt':
        case 'optional_discard_mill_wr_add_member':
        case 'optional_discard_mill_add_wr_subunit_live':
        case 'optional_discard_add_cb_member_hs_live':
        case 'optional_pay_energy_on_enter':
        case 'optional_pay_energy_live_start':
        case 'optional_pay_energy_if_baton':
        case 'optional_pay_energy_live_success':
        case 'optional_pay_energy_add_from_wr':
        case 'optional_pay_play_hand_member':
        case 'optional_discard_blade_draw_if_live':
        case 'optional_success_live_swap':
        case 'pick_surveil_heart_threshold':
        case 'spbp5_pay_energy_score':
        case 'live_success_pay_choice_wr_add':
            if (($prompt['step'] ?? '') === 'pick_wr_live'
                || ($prompt['step'] ?? '') === 'pick_wr_member'
                || ($prompt['step'] ?? '') === 'pick_wr') {
                $id = $prompt['candidates'][0]['instance_id'] ?? null;
                return $id ? ['card_id' => $id] : ['choice' => 'no'];
            }
            if (($prompt['step'] ?? '') === 'confirm') {
                return ['choice' => 'no'];
            }
            if (($prompt['step'] ?? '') === 'pick') {
                $keys = array_keys($prompt['choice_map'] ?? ($prompt['choices'] ?? []));
                if ($keys === [] && is_array($prompt['choices'] ?? null)) {
                    $keys = array_values($prompt['choices']);
                }
                return ['choice' => (string)($keys[0] ?? 'no')];
            }
            return ['choice' => 'no'];

        case 'blade_per_discarded_pick_member':
            $id = $prompt['candidates'][0]['instance_id'] ?? null;
            return $id ? ['card_id' => $id] : ['choice' => 'skip'];

        case 'pick_judge_success_live': {
            $cands = $prompt['candidates'] ?? [];
            usort($cands, fn($a, $b) => intval($b['score'] ?? 0) <=> intval($a['score'] ?? 0));
            $id = $cands[0]['instance_id'] ?? null;
            return $id ? ['card_id' => $id] : [];
        }

        case 'pick_live_match_success_heart': {
            // Shioriko Live Start — mandatory Live pick; never leave CPU/timer with no payload.
            $id = (string)($prompt['candidates'][0]['instance_id'] ?? '');
            if ($id === '') {
                foreach ($ownerP['live_zone'] ?? [] as $lc) {
                    if ($lc && ($lc['instance_id'] ?? '') !== '') {
                        $id = (string)$lc['instance_id'];
                        break;
                    }
                }
            }
            return $id !== '' ? ['card_id' => $id] : [];
        }

        case 'pick_looked_deck_hand':
            if (!empty($prompt['optional'])) {
                return ['choice' => 'skip'];
            }
            $id = ($prompt['eligible_ids'] ?? [])[0] ?? null;
            return $id ? ['card_id' => $id] : ['choice' => 'skip'];

        case 'pick_wr_to_hand':
        case 'pick_wr_leave_stage_add': {
            $ability = $prompt['ability'] ?? [];
            $cfg = $prompt['wr_pick_cfg'] ?? (
                ($prompt['type'] ?? '') === 'pick_wr_leave_stage_add'
                    ? wrPickCfgForLeaveStageAbility($ability)
                    : wrPickCfgFromAbility($ability)
            );
            $filter = (string)($cfg['filter'] ?? 'member');
            $cands = $prompt['candidates'] ?? [];
            $pool = $cands;
            if ($filter === 'member') {
                $members = array_values(array_filter(
                    $cands,
                    fn($c) => ($c['card_type'] ?? '') === 'メンバー' || ($c['card_type_en'] ?? '') === 'Member'
                ));
                if (!empty($members)) {
                    $pool = $members;
                }
            } elseif ($filter === 'live') {
                $lives = array_values(array_filter(
                    $cands,
                    fn($c) => ($c['card_type'] ?? '') === 'ライブ' || ($c['card_type_en'] ?? '') === 'Live'
                ));
                if (!empty($lives)) {
                    $pool = $lives;
                }
            }
            $need = intval($prompt['pick_count'] ?? 1);
            if ($need > 1) {
                $ids = [];
                foreach ($pool as $c) {
                    if (count($ids) >= $need) {
                        break;
                    }
                    $cid = $c['instance_id'] ?? null;
                    if ($cid) {
                        $ids[] = $cid;
                    }
                }
                return ['card_ids' => $ids];
            }
            $id = $pool[count($pool) - 1]['instance_id'] ?? $pool[0]['instance_id'] ?? null;
            return $id ? ['card_id' => $id] : [];
        }

        case 'optional_success_wr_live_swap':
            if (($prompt['step'] ?? '') === 'confirm') {
                return ['choice' => 'no'];
            }
            $cands = $prompt['candidates'] ?? [];
            if (($prompt['step'] ?? '') === 'pick_success_live') {
                usort($cands, fn($a, $b) => intval($a['score'] ?? 0) <=> intval($b['score'] ?? 0));
            } else {
                usort($cands, fn($a, $b) => intval($b['score'] ?? 0) <=> intval($a['score'] ?? 0));
            }
            $id = $cands[0]['instance_id'] ?? null;
            return $id ? ['card_id' => $id] : ['choice' => 'skip'];

        case 'optional_success_live_swap':
            if (!empty($prompt['optional'])) {
                return ['choice' => 'skip'];
            }
            $id = ($prompt['eligible_ids'] ?? [])[0] ?? ($prompt['candidates'][0]['instance_id'] ?? null);
            return $id ? ['card_id' => $id] : ['choice' => 'skip'];

        case 'optional_wr_live_deck_bottom':
        case 'live_success_yell_live_deck_bottom':
            return ['choice' => 'skip'];

        case 'live_start_pay_or_discard':
            $choices = $prompt['choices'] ?? ['pay', 'discard'];
            foreach ($choices as $choiceKey) {
                if ($choiceKey === 'pay') {
                    $cost = intval($prompt['pay_cost'] ?? 2);
                    $ae = count(array_filter($ownerP['energy_zone'] ?? [], 'energyChipActive'));
                    if ($ae >= $cost) {
                        return ['choice' => 'pay'];
                    }
                    continue;
                }
                if ($choiceKey === 'discard') {
                    $need = intval($prompt['discard_count'] ?? 2);
                    $ids = array_slice(array_column($ownerP['hand'] ?? [], 'instance_id'), 0, $need);
                    return ['choice' => 'discard', 'discard_ids' => $ids];
                }
            }
            return ['choice' => $choices[0] ?? 'pay'];

        case 'opp_may_discard_or_modifier':
        case 'reveal_live_opp_discard_or_blade':
            return ['choice' => 'no'];

        case 'player_choice':
            $keys = $prompt['choices'] ?? [];
            return ['choice' => $keys[0] ?? 'skip'];

        case 'wait_opponent_stage_pick':
            $pickCount = intval($prompt['pick_count'] ?? 1);
            $cands = $prompt['candidates'] ?? [];
            if ($pickCount > 1 || !empty($prompt['up_to'])) {
                $slots = [];
                foreach (array_slice($cands, 0, $pickCount) as $cand) {
                    if (!empty($cand['slot'])) {
                        $slots[] = $cand['slot'];
                    }
                }
                return ['slots' => $slots];
            }
            $slot = $cands[0]['slot'] ?? '';
            return $slot !== '' ? ['slot' => $slot] : ['choice' => 'skip'];

        case 'pb2_printemps_wait_members': {
            // Kotori additional Wait cost — exactly N other Printemps (#242).
            $need = max(2, intval($prompt['pick_count'] ?? $prompt['min'] ?? 2));
            $slots = [];
            foreach ($prompt['candidates'] ?? [] as $cand) {
                if (count($slots) >= $need) {
                    break;
                }
                if (!empty($cand['slot'])) {
                    $slots[] = $cand['slot'];
                }
            }
            if (count($slots) >= $need) {
                return ['slots' => array_slice($slots, 0, $need)];
            }
            return ['choice' => 'skip', 'slots' => []];
        }

        case 'pick_wr_members_deck_top':
        case 'plspb2_wr_lives_deck_top':
        case 'plspb2_wr_lives_deck_bottom_energy':
            $need = intval($prompt['pick_count'] ?? 2);
            $ids = [];
            foreach (array_slice($prompt['candidates'] ?? [], 0, $need) as $cand) {
                $id = (string)($cand['instance_id'] ?? '');
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
            return ['card_ids' => $ids];

        case 'live_start_edel_play_wr':
            $id = $prompt['candidates'][0]['instance_id'] ?? null;
            return $id ? ['card_id' => $id] : ['choice' => 'skip'];

        case 'live_start_edel_choice':
            $keys = $prompt['choices'] ?? [];
            // Prefer reduce on timeout rather than softlocking on WR play UI.
            if (in_array('reduce', $keys, true)) {
                return ['choice' => 'reduce'];
            }
            return ['choice' => $keys[0] ?? 'skip'];

        case 'pos_change_opp_front_pick':
            // Controller times out: move the highest-cost opponent Member into the facing area.
            $bestSlot = '';
            $bestCost = -1;
            foreach ($prompt['candidates'] ?? [] as $cand) {
                $slot = (string) ($cand['slot'] ?? '');
                if ($slot === '') {
                    continue;
                }
                $cost = intval($cand['cost'] ?? 0);
                if ($cost > $bestCost) {
                    $bestCost = $cost;
                    $bestSlot = $slot;
                }
            }
            return $bestSlot !== '' ? ['slot' => $bestSlot] : ['choice' => 'skip'];

        case 'opp_pick_stage_active':
            foreach ($prompt['stage_members'] ?? [] as $candidate) {
                $id = $candidate['instance_id'] ?? '';
                if ($id === '') continue;
                $slot = findMemberSlot($state['players'][$pid] ?? [], $id);
                $member = $slot !== '' ? ($state['players'][$pid]['stage'][$slot] ?? null) : null;
                if ($member && ($member['active'] ?? true) && !memberIsInWait($member)) {
                    return ['member_id' => $id];
                }
            }
            return ['choice' => 'confirm'];

        default:
            // Shape-based defaults for unknown / new prompt types (CPU + PvP timer).
            $needDiscard = intval(
                $prompt['count']
                ?? $prompt['bottom_count']
                ?? $prompt['discard_count']
                ?? $prompt['ability']['discard']
                ?? $prompt['ability']['max_discard']
                ?? 0
            );
            if ($needDiscard > 0) {
                $ids = array_slice(array_column($ownerP['hand'] ?? [], 'instance_id'), 0, $needDiscard);
                if (($prompt['pick_mode'] ?? '') === 'deck_top') {
                    return ['card_ids' => $ids];
                }
                return ['discard_ids' => $ids];
            }
            $looked = $prompt['looked_cards'] ?? $prompt['look_cards'] ?? [];
            if (($type === 'surveil_arrange' || str_starts_with((string)$type, 'surveil_')) && !empty($looked)) {
                $ids = array_values(array_filter(array_column($looked, 'instance_id')));
                return ['choice' => 'confirm', 'top_ids' => $ids, 'wr_ids' => []];
            }
            if (!isMandatorySkillPrompt($prompt)) {
                $choices = $prompt['choices'] ?? [];
                if (in_array('skip', $choices, true)) {
                    return ['choice' => 'skip'];
                }
                if (in_array('no', $choices, true)) {
                    return ['choice' => 'no'];
                }
            }
            $choices = $prompt['choices'] ?? [];
            if (!empty($choices)) {
                return ['choice' => $choices[0]];
            }
            $pickNeed = intval($prompt['pick_count'] ?? $prompt['max_pick'] ?? 0);
            if ($pickNeed > 1) {
                $ids = [];
                foreach ($prompt['candidates'] ?? $prompt['look_cards'] ?? [] as $cand) {
                    if (count($ids) >= $pickNeed) {
                        break;
                    }
                    $cid = (string)($cand['instance_id'] ?? '');
                    if ($cid !== '') {
                        $ids[] = $cid;
                    }
                }
                if ($ids !== []) {
                    return ['card_ids' => $ids, 'card_id' => $ids[0]];
                }
            }
            if (!empty($prompt['eligible_ids'][0])) {
                return ['card_id' => $prompt['eligible_ids'][0]];
            }
            if (!empty($prompt['candidates'][0]['instance_id'])) {
                $cand = $prompt['candidates'][0];
                $payload = ['card_id' => $cand['instance_id']];
                if (!empty($cand['slot'])) {
                    $payload['slot'] = $cand['slot'];
                }
                return $payload;
            }
            if (!empty($prompt['self_candidates'][0]['slot'])) {
                return ['slot' => $prompt['self_candidates'][0]['slot']];
            }
            if (!empty($prompt['target_slots'][0])) {
                return ['slot' => $prompt['target_slots'][0]];
            }
            if (!empty($prompt['stage_members'][0]['instance_id'])) {
                return ['member_id' => $prompt['stage_members'][0]['instance_id']];
            }
            return ['choice' => 'confirm'];
    }
}

/**
 * Ordered resolve payloads to try when the CPU (or anti-softlock) does not know
 * a prompt type — cycle choices/candidates before force-dismiss.
 *
 * @return list<array<string,mixed>>
 */
function enumerateSoftlockPromptPayloads(array $state, string $pid, array $prompt): array {
    $out = [];
    $seen = [];
    $push = static function (array $data) use (&$out, &$seen): void {
        if ($data === []) {
            return;
        }
        $key = json_encode($data);
        if ($key === false || isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $out[] = $data;
    };

    try {
        $push(buildTimeoutPromptResolution($state, $pid, $prompt));
    } catch (Throwable $ignored) {
    }

    $choices = $prompt['choices'] ?? [];
    foreach (['skip', 'no', 'cancel', 'confirm'] as $prefer) {
        if (in_array($prefer, $choices, true)) {
            $push(['choice' => $prefer]);
        }
    }
    foreach ($choices as $choice) {
        if ($choice === null || $choice === '') {
            continue;
        }
        $push(['choice' => $choice]);
    }

    $needDiscard = intval(
        $prompt['count']
        ?? $prompt['bottom_count']
        ?? $prompt['discard_count']
        ?? $prompt['ability']['discard']
        ?? $prompt['ability']['max_discard']
        ?? 0
    );
    if ($needDiscard > 0) {
        $owner = $prompt['owner'] ?? $pid;
        $hand = $state['players'][$owner]['hand'] ?? $state['players'][$pid]['hand'] ?? [];
        $ids = array_values(array_filter(array_column($hand, 'instance_id')));
        if (count($ids) >= $needDiscard) {
            $slice = array_slice($ids, 0, $needDiscard);
            if (($prompt['pick_mode'] ?? '') === 'deck_top') {
                $push(['card_ids' => $slice]);
            } else {
                $push(['discard_ids' => $slice]);
            }
            if (in_array('yes', $choices, true)) {
                $push(['choice' => 'yes', 'discard_ids' => $slice]);
            }
        }
    }

    $candLists = [
        $prompt['candidates'] ?? [],
        $prompt['look_cards'] ?? [],
        $prompt['looked_cards'] ?? [],
        $prompt['self_candidates'] ?? [],
        $prompt['stage_members'] ?? [],
    ];
    foreach ($candLists as $list) {
        foreach ($list as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            $id = (string)($cand['instance_id'] ?? '');
            $slot = (string)($cand['slot'] ?? '');
            if ($id !== '') {
                $payload = ['card_id' => $id];
                if ($slot !== '') {
                    $payload['slot'] = $slot;
                }
                $push($payload);
                $push(['member_id' => $id]);
                $push(['pick_id' => $id]);
            }
            if ($slot !== '') {
                $push(['slot' => $slot]);
                $push(['target_slot' => $slot]);
            }
        }
    }
    foreach ($prompt['eligible_ids'] ?? [] as $eid) {
        if ($eid !== '' && $eid !== null) {
            $push(['card_id' => (string)$eid]);
        }
    }
    foreach ($prompt['target_slots'] ?? $prompt['slots'] ?? [] as $slot) {
        if ($slot !== '' && $slot !== null) {
            $push(['slot' => (string)$slot]);
        }
    }

    // Exact multi-slot picks (Kotori Wait 2) — single-slot tries softlock as leftmost-only (#242).
    $needSlots = intval($prompt['pick_count'] ?? $prompt['min'] ?? 0);
    if ($needSlots > 1 || ($prompt['type'] ?? '') === 'pb2_printemps_wait_members') {
        if ($needSlots < 2 && ($prompt['type'] ?? '') === 'pb2_printemps_wait_members') {
            $needSlots = 2;
        }
        $multi = [];
        foreach ($prompt['candidates'] ?? [] as $cand) {
            if (!is_array($cand) || empty($cand['slot'])) {
                continue;
            }
            $multi[] = (string)$cand['slot'];
            if (count($multi) >= $needSlots) {
                break;
            }
        }
        if (count($multi) >= $needSlots) {
            $push(['slots' => array_slice($multi, 0, $needSlots)]);
        }
    }

    $looked = $prompt['looked_cards'] ?? $prompt['look_cards'] ?? [];
    if (!empty($looked)) {
        $ids = array_values(array_filter(array_column($looked, 'instance_id')));
        if ($ids !== []) {
            $push(['choice' => 'confirm', 'top_ids' => $ids, 'wr_ids' => []]);
            $push(['card_ids' => $ids, 'card_id' => $ids[0]]);
        }
    }

    return $out;
}

/**
 * Try each softlock payload until the prompt clears or changes for this responder.
 */
function tryResolvePromptPayloadsUntilCleared(array $state, string $pid, array $prompt, array $payloads): ?array {
    $type = (string)($prompt['type'] ?? '');
    $step = (string)($prompt['step'] ?? '');
    $src = (string)($prompt['source_id'] ?? '');
    foreach ($payloads as $data) {
        if (!is_array($data) || $data === []) {
            continue;
        }
        try {
            $next = actionResolvePrompt($state, $pid, $data);
            $np = $next['pending_prompt'] ?? null;
            if (!$np || ($np['responder'] ?? '') !== $pid) {
                return $next;
            }
            // Advanced to a different step/type — treat as progress.
            if ((string)($np['type'] ?? '') !== $type
                || (string)($np['step'] ?? '') !== $step
                || (string)($np['source_id'] ?? '') !== $src) {
                return $next;
            }
        } catch (Throwable $ignored) {
        }
    }
    return null;
}

function autoResolvePendingPromptForTimeout(array $state, string $pid): array {
    $prompt = $state['pending_prompt'] ?? null;
    if (!$prompt || ($prompt['responder'] ?? '') !== $pid) {
        return $state;
    }
    try {
        $data = buildTimeoutPromptResolution($state, $pid, $prompt);
        $src = $prompt['source_name'] ?? ($prompt['type'] ?? 'effect');
        $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
            " — Time expired; auto-resolved [{$src}].", 'info');
        $state = actionResolvePrompt($state, $pid, $data);
        // #315: a live_show beat acked while this prompt was open advances now, not at the stall heal.
        if (empty($state['pending_prompt']) && function_exists('liveShowAdvanceAfterPrompt')) {
            $state = liveShowAdvanceAfterPrompt($state);
        }
        return $state;
    } catch (Throwable $e) {
        return $state;
    }
}

/** Force-clear a stuck skill prompt and advance the effect phase queue (no effect applied). */
function forceDismissPendingPromptForPlayer(array $state, string $pid, string $logPrefix = 'Dismissed'): array {
    $prompt = $state['pending_prompt'] ?? null;
    if (!$prompt || ($prompt['responder'] ?? '') !== $pid) {
        return $state;
    }
    $src = $prompt['source_name'] ?? ($prompt['type'] ?? 'effect');
    $ptype = (string)($prompt['type'] ?? '');
    // Order-of-activation prompts must apply a default order. Bare dismiss → finish
    // reopens the same Order window forever (#165 Colorful Dreams softlock).
    if ($ptype === 'live_success_order_sources' || $ptype === 'live_start_order_sources') {
        try {
            $data = buildTimeoutPromptResolution($state, $pid, $prompt);
            if (!empty($data['card_ids'])) {
                $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
                    " — {$logPrefix} [{$src}]; using default activation order.", 'info');
                return actionResolvePrompt($state, $pid, $data);
            }
        } catch (Throwable $ignored) {
        }
    }
    // Success Live pick: bare dismiss left _live_judge_ctx + lives in storage forever.
    if ($ptype === 'pick_judge_success_live') {
        try {
            $data = buildTimeoutPromptResolution($state, $pid, $prompt);
            if (!empty($data['card_id'])) {
                $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
                    " — {$logPrefix} [{$src}]; auto-picking highest Live Score.", 'info');
                return actionResolvePrompt($state, $pid, $data);
            }
        } catch (Throwable $ignored) {
        }
    }
    if ($ptype === 'optional_live_start'
        && ($state['phase'] ?? '') === 'live_start_effects') {
        $state = markLiveStartOptionalResolved(
            $state,
            $prompt['owner'] ?? $pid,
            $prompt['source_id'] ?? '',
            intval($prompt['ability_index'] ?? 0)
        );
    }
    $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
        " — {$logPrefix} [{$src}] (no effect).", 'info');
    unset($state['pending_prompt'], $state['surveil_stash'], $state['_surveil_chain']);
    $state['seq']++;
    return finishPromptEffects($state);
}

function playerLooksLikeCpu(array $player): bool {
    $name = (string)($player['name'] ?? '');
    return str_contains($name, 'CPU') || str_contains($name, '🤖');
}

/**
 * True when a seat may use softlock skip / force timeout.
 * New matches set status=playing in startTurn; older Redis rooms stayed on setup.
 */
function tcgMatchInProgress(array $state): bool {
    $st = (string)($state['status'] ?? '');
    if ($st === 'playing') {
        return true;
    }
    if ($st === 'finished' || $st === 'waiting') {
        return false;
    }
    $ph = (string)($state['phase'] ?? '');
    return $ph !== '' && !in_array($ph, ['setup', 'coin_flip', 'choose_first', 'waiting'], true);
}

/** Anti-softlock: cycle legal resolutions, then force-dismiss the skill dialogue. */
function actionAntiSoftlockSkipPrompt(array $state, string $pid): array {
    if (!tcgMatchInProgress($state)) {
        throw new Exception('Game is not in progress');
    }
    if (($state['status'] ?? '') === 'setup') {
        $state['status'] = 'playing';
    }
    $prompt = $state['pending_prompt'] ?? null;
    if (!$prompt || ($prompt['responder'] ?? '') !== $pid) {
        throw new Exception('No skill prompt to skip');
    }
    $isCpu = playerLooksLikeCpu($state['players'][$pid] ?? []);
    $dismissLabel = $isCpu ? 'CPU hung on skill; auto-skipped' : 'Anti-softlock';

    // Universal: try timeout defaults + every choice/candidate before dismissing.
    $payloads = enumerateSoftlockPromptPayloads($state, $pid, $prompt);
    $resolved = tryResolvePromptPayloadsUntilCleared($state, $pid, $prompt, $payloads);
    if ($resolved !== null) {
        $src = $prompt['source_name'] ?? ($prompt['type'] ?? 'effect');
        return addLog($resolved, ($resolved['players'][$pid]['name'] ?? $pid) .
            ($isCpu
                ? " — CPU hung on skill; auto-resolved [{$src}]."
                : " — Anti-softlock: auto-resolved [{$src}]."), 'info');
    }

    // Legacy targeted attempts (kept as extra coverage for known hang-prone types).
    if (($prompt['type'] ?? '') === 'opp_pick_stage_active') {
        try {
            $data = buildTimeoutPromptResolution($state, $pid, $prompt);
            if (!empty($data['member_id'])) {
                return actionResolvePrompt($state, $pid, $data);
            }
        } catch (Throwable $ignored) {
        }
    }
    if (in_array($prompt['type'] ?? '', [
            'pick_wr_to_hand',
            'pick_wr_leave_stage_add',
            'pick_live_match_success_heart',
        ], true)
        || in_array($prompt['step'] ?? '', ['pick_wr_live', 'pick_wr_member', 'pick_wr'], true)) {
        foreach ($prompt['candidates'] ?? [] as $cand) {
            $id = $cand['instance_id'] ?? '';
            if ($id === '') {
                continue;
            }
            try {
                return actionResolvePrompt($state, $pid, ['card_id' => $id]);
            } catch (Throwable $ignored) {
            }
        }
        if (($prompt['type'] ?? '') === 'pick_live_match_success_heart') {
            try {
                $data = buildTimeoutPromptResolution($state, $pid, $prompt);
                if (!empty($data['card_id'])) {
                    return actionResolvePrompt($state, $pid, $data);
                }
            } catch (Throwable $ignored) {
            }
        }
    }
    $handPickTypes = [
        'sbp5_draw_deck_bottom',
        'sbp6_discard_after_draw',
        'mandatory_discard_after_draw',
        'mandatory_discard_look_reveal',
        'effect_discard_hand',
        'bp5_discard_pay_wr_live_score',
    ];
    if (in_array($prompt['type'] ?? '', $handPickTypes, true)) {
        try {
            $data = buildTimeoutPromptResolution($state, $pid, $prompt);
            $need = intval(
                $prompt['count']
                ?? $prompt['bottom_count']
                ?? $prompt['discard_count']
                ?? 1
            );
            $ids = $data['discard_ids'] ?? $data['card_ids'] ?? [];
            if ($need <= 0 || count($ids) >= $need) {
                $handResolved = actionResolvePrompt($state, $pid, $data);
                if (empty($handResolved['pending_prompt'])
                    || ($handResolved['pending_prompt']['responder'] ?? '') !== $pid) {
                    $handResolved = addLog($handResolved, ($handResolved['players'][$pid]['name'] ?? $pid) .
                        ($isCpu
                            ? ' — CPU hung on skill; auto-resolved hand pick.'
                            : ' — Anti-softlock: auto-resolved hand pick.'), 'info');
                    return $handResolved;
                }
            }
        } catch (Throwable $ignored) {
        }
    }
    $choices = $prompt['choices'] ?? [];
    $skipChoices = [];
    if (in_array('skip', $choices, true)) {
        $skipChoices[] = 'skip';
    }
    if (in_array('no', $choices, true)) {
        $skipChoices[] = 'no';
    }
    if ($skipChoices === [] && !empty($prompt['optional'])) {
        $skipChoices = ['skip', 'no'];
    }
    foreach ($skipChoices as $skipChoice) {
        try {
            $state = actionResolvePrompt($state, $pid, ['choice' => $skipChoice]);
            if (empty($state['pending_prompt']) || ($state['pending_prompt']['responder'] ?? '') !== $pid) {
                $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
                    ($isCpu
                        ? ' — CPU hung on skill; auto-skipped optional effect.'
                        : ' — Anti-softlock: skipped optional skill.'), 'info');
                return $state;
            }
        } catch (Throwable $ignored) {
        }
    }
    if (!isMandatorySkillPrompt($prompt)) {
        try {
            $state = actionResolvePrompt($state, $pid, ['choice' => 'no']);
            if (empty($state['pending_prompt']) || ($state['pending_prompt']['responder'] ?? '') !== $pid) {
                $state = addLog($state, ($state['players'][$pid]['name'] ?? $pid) .
                    ($isCpu
                        ? ' — CPU hung on skill; auto-skipped optional effect.'
                        : ' — Anti-softlock: skipped optional skill.'), 'info');
                return $state;
            }
        } catch (Throwable $ignored) {
        }
    }
    // Last resort: close the skill dialogue without applying the effect.
    return forceDismissPendingPromptForPlayer($state, $pid, $dismissLabel);
}

/**
 * If a pending optional_discard_prompt was opened with stale ability IR (no then),
 * refill then/filter/discard from the current catalog copy of the source Member.
 */
function refreshOptionalDiscardAbilityFromCatalog(array $ability, array $state, string $owner, array $prompt): array {
    $then = $ability['then'] ?? null;
    if (is_array($then) && ($then['type'] ?? '') !== '') {
        return $ability;
    }
    $src = findSourceCard($state, $owner, (string)($prompt['source_id'] ?? ''));
    if (!$src) {
        $no = (string)($ability['card_no'] ?? $prompt['source_card_no'] ?? '');
        if ($no !== '') {
            $src = tcgCatalogCardByNo($no);
        }
    } else {
        mergeCardCatalogFields($src);
    }
    if (!$src) {
        return $ability;
    }
    $wantFilter = (string)($ability['filter'] ?? '');
    foreach ($src['abilities'] ?? [] as $ab) {
        if (($ab['type'] ?? '') !== 'optional_discard_prompt') {
            continue;
        }
        if ($wantFilter !== '' && ($ab['filter'] ?? '') !== '' && ($ab['filter'] ?? '') !== $wantFilter) {
            continue;
        }
        if (empty($ab['then']['type'])) {
            continue;
        }
        $ability['then'] = $ab['then'];
        if ($wantFilter === '' && !empty($ab['filter'])) {
            $ability['filter'] = $ab['filter'];
        }
        if (empty($ability['discard']) && !empty($ab['discard'])) {
            $ability['discard'] = $ab['discard'];
        }
        break;
    }
    return $ability;
}

/**
 * Resolve optional_discard_prompt (yes/no + discard_ids). Shared by actionResolvePrompt,
 * optional_live_start, and resolveAbilityEffect confirm paths.
 * When $deferFinish is true, caller must run finishLiveStartEffects / finishPromptEffects.
 */
function resolveOptionalDiscardPromptChoice(
    array $state,
    string $owner,
    array $prompt,
    string $choice,
    array $data,
    bool $deferFinish = false
): array {
    $promptAbility = refreshOptionalDiscardAbilityFromCatalog(
        $prompt['ability'] ?? [],
        $state,
        $owner,
        $prompt
    );
    $ownerP = &$state['players'][$owner];

        if ($choice === 'skip' || $choice === 'cancel') {
            $choice = 'no';
        }
        if (!isset(['yes' => true, 'no' => true][$choice])) {
            throw new Exception('Invalid choice');
        }
        if ($choice === 'yes') {
            $freeCost = !empty($promptAbility['free_cost']) || !empty($prompt['free_cost']);
            $energyCost = $freeCost ? 0 : intval($promptAbility['energy_cost'] ?? 0);
            if ($energyCost > 0 && !payEnergyCost($ownerP, $energyCost)) {
                throw new Exception("Need $energyCost active Energy");
            }
            if ($energyCost > 0) {
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] paid $energyCost Energy.");
            }
            $then = $promptAbility['then'] ?? [];
            if (!optionalDiscardThenViable($ownerP, $then)) {
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . '] skipped optional effect (deck empty).');
                unset($state['pending_prompt']);
                if (!$deferFinish) {
                    $state['seq']++;
                    if (!empty($prompt['live_start'])) {
                        return finishLiveStartEffects($state);
                    }
                    $state = finishPromptEffects($state);
                }
                return $state;
            }
            $maxDiscard = $freeCost ? 0 : intval($promptAbility['max_discard'] ?? 0);
            $need = $freeCost ? 0 : ($maxDiscard > 0 ? $maxDiscard : intval($promptAbility['discard'] ?? 1));
            $ids = $data['discard_ids'] ?? [];
            if ($maxDiscard > 0) {
                if (count($ids) > $maxDiscard) {
                    throw new Exception("Must select at most $maxDiscard card(s) to discard");
                }
            } elseif ($need > 0 && count($ids) !== $need) {
                throw new Exception("Must select exactly $need card(s) to discard");
            }
            $discardFilter = (string)($promptAbility['filter'] ?? '');
            if ($discardFilter === 'live' || $discardFilter === 'member') {
                foreach ($ids as $id) {
                    $found = null;
                    foreach ($ownerP['hand'] ?? [] as $hc) {
                        if (($hc['instance_id'] ?? '') === $id) {
                            $found = $hc;
                            break;
                        }
                    }
                    if (!$found) {
                        throw new Exception('Invalid discarded card');
                    }
                    if ($discardFilter === 'live' && !isLiveTypeCard($found)) {
                        throw new Exception('Must discard a Live card');
                    }
                    if ($discardFilter === 'member' && !isMemberCard($found)) {
                        throw new Exception('Must discard a Member card');
                    }
                }
            }
            // "Put 1 μ's card from your hand…" (Umi PL!-pb2-031): the discard itself must be of that group.
            // Only a real optional_discard_prompt ability (or an explicit discard_group) restricts the discard; on
            // other abilities `group` belongs to another clause (Proof Kosuzu's stage-cost check, #341).
            $discardGroup = (string)($promptAbility['discard_group']
                ?? (($promptAbility['type'] ?? '') === 'optional_discard_prompt' ? ($promptAbility['group'] ?? '') : ''));
            if ($discardGroup !== '') {
                foreach ($ids as $id) {
                    $found = null;
                    foreach ($ownerP['hand'] ?? [] as $hc) {
                        if (($hc['instance_id'] ?? '') === $id) {
                            $found = $hc;
                            break;
                        }
                    }
                    if (!$found) {
                        throw new Exception('Invalid discarded card');
                    }
                    if (!cardInGroup($found, $discardGroup)) {
                        throw new Exception('Must discard a ' . groupPromptLabel($discardGroup) . ' card');
                    }
                }
            }
            if (!empty($ids)) {
                $discardedCards = takeDiscardedHandCards($ownerP, $ids, $state, $owner);
            } else {
                $discardedCards = [];
            }
            $then = $promptAbility['then'] ?? [];
            if (($then['type'] ?? '') === 'draw_cards') {
                $drawn = drawCardsForPlayer($state, $owner, intval($then['count'] ?? $then['draw'] ?? 1));
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded " .
                    count($discardedCards) . " and drew $drawn.");
            } elseif (($then['type'] ?? '') === 'draw_equal_discarded') {
                $drawn = drawCardsForPlayer($state, $owner, count($ids));
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded " . count($ids) .
                    " and drew $drawn.");
            } elseif (($then['type'] ?? '') === 'wait_opponent_stage_max_cost') {
                // Player (or opp) must choose targets when pick_count is set (e.g. Izumi "up to 2").
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded $need.");
                $state = beginWaitOpponentStagePick(
                    $state,
                    $owner,
                    $prompt['source_name'] ?? 'Member',
                    $then,
                    $prompt['source_id'] ?? '',
                    !empty($prompt['live_start'])
                        || ($state['phase'] ?? '') === 'live_start_effects'
                );
                // Only stop when a new wait pick opened; auto-wait leaves the answered discard shell.
                if (($state['pending_prompt']['type'] ?? '') === 'wait_opponent_stage_pick') {
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'look_reveal_group_bladeless') {
                $srcId = (string)($prompt['source_id'] ?? '');
                $src = null;
                foreach (['left', 'center', 'right'] as $slot) {
                    $mbr = $ownerP['stage'][$slot] ?? null;
                    if ($mbr && ($mbr['instance_id'] ?? '') === $srcId) {
                        $src = $mbr;
                        break;
                    }
                }
                if ($src === null) {
                    $src = [
                        'instance_id' => $srcId,
                        'name_en' => $prompt['source_name'] ?? 'Member',
                        'name' => $prompt['source_name'] ?? 'Member',
                    ];
                }
                unset($state['pending_prompt']);
                $state = resolveAbilityEffect($state, $owner, $src, $then, [
                    'phase' => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                    'ability_index' => intval($prompt['ability_index'] ?? 0),
                ]);
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'look_reveal_filter'
                || ($then['type'] ?? '') === 'look_reveal_group'
                || ($then['type'] ?? '') === 'look_reveal_named'
                || ($then['type'] ?? '') === 'look_reveal_heart_threshold') {
                $state = beginLookRevealPick(
                    $state,
                    $owner,
                    $prompt['source_name'] ?? 'Member',
                    $ownerP,
                    $then
                );
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'look_reveal_distinct_groups') {
                // Mei PL!SP-bp5-007 — discard already paid; open shared deck look (1 per group).
                unset($state['pending_prompt']);
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded $need.");
                $state = beginLookRevealPick(
                    $state,
                    $owner,
                    $prompt['source_name'] ?? 'Member',
                    $ownerP,
                    [
                        'type'            => 'look_reveal_distinct_groups',
                        'look'            => intval($then['look'] ?? 5),
                        'pick'            => intval($then['max_pick'] ?? $then['pick'] ?? 3),
                        'optional_pick'   => true,
                        'distinct_groups' => true,
                    ]
                );
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'look_reveal_live_score_plus') {
                // Honoka bp5-001 — discard already paid; run Live score+bonus look.
                unset($state['pending_prompt']);
                $src = findSourceCard($state, $owner, $prompt['source_id'] ?? '')
                    ?: [
                        'instance_id' => $prompt['source_id'] ?? '',
                        'name_en' => $prompt['source_name'] ?? 'Member',
                        'name' => $prompt['source_name'] ?? 'Member',
                    ];
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded $need.");
                if (function_exists('plMuseGapExecuteLookRevealLiveScorePlus')) {
                    $state = plMuseGapExecuteLookRevealLiveScorePlus($state, $owner, $then, $src);
                }
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'blade_bonus') {
                $src = ['instance_id' => (string)($prompt['source_id'] ?? '')];
                $state = applyModifierEffect($state, $owner, $then, $src);
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . '] gained +' .
                    intval($then['amount'] ?? 0) . ' Blade until Live ends.');
            } elseif (($then['type'] ?? '') === 'blade_bonus_named_extra') {
                $src = ['instance_id' => (string)($prompt['source_id'] ?? '')];
                $state = applyModifierEffect($state, $owner, ['type' => 'blade_bonus', 'amount' => intval($then['amount'] ?? 1)], $src);
                $named = $then['named'] ?? '';
                foreach ($discardedCards as $dc) {
                    if (cardNameKey($dc) === $named || str_contains(cardNameKey($dc), $named)) {
                        $state = applyModifierEffect($state, $owner, [
                            'type'   => 'blade_bonus',
                            'amount' => intval($then['extra_amount'] ?? 1),
                        ], $src);
                        break;
                    }
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . '] gained Blade until Live ends.');
            } elseif (($then['type'] ?? '') === 'live_start_self_cost_plus_check') {
                $srcId = $prompt['source_id'] ?? '';
                foreach ($ownerP['stage'] as $s => &$mbr) {
                    if ($mbr && ($mbr['instance_id'] ?? '') === $srcId) {
                        $mbr['live_cost_bonus'] = intval($mbr['live_cost_bonus'] ?? 0) + intval($then['amount'] ?? 6);
                        break;
                    }
                }
                unset($mbr);
                $mySum = sumStageMemberCost($ownerP, $state, $owner);
                $opp = ($owner === 'p1') ? 'p2' : 'p1';
                $oppSum = sumStageMemberCost($state['players'][$opp], $state, $opp);
                if ($mySum > $oppSum) {
                    $heartColor = $then['heart_color'] ?? $promptAbility['heart_color'] ?? 'pink';
                    addBonusHeartsToModifier($state, $owner, [['color' => $heartColor, 'count' => 1]]);
                    $state = applyModifierEffect($state, $owner, ['type' => 'blade_bonus', 'amount' => 1], [
                        'instance_id' => (string)($prompt['source_id'] ?? ''),
                    ]);
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . '] cost increased until Live ends.');
            } elseif (($then['type'] ?? '') === 'pick_subunit_member_heart'
                || ($then['type'] ?? '') === 'pick_group_member_heart') {
                $candidates = [];
                foreach ($ownerP['stage'] as $slot => $mbr) {
                    if (!$mbr) continue;
                    $ok = ($then['type'] ?? '') === 'pick_subunit_member_heart'
                        ? cardMatchesSubunit($mbr, $then['subunit'] ?? '')
                        : (cardInGroup($mbr, ($then['group'] ?? '')));
                    if ($ok) {
                        $candidates[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
                    }
                }
                if (empty($candidates)) {
                    $state = addLog($state, $state['players'][$owner]['name'] .
                        ' — [' . ($prompt['source_name'] ?? 'Member') . '] no matching Member on Stage.');
                } else {
                    // Always open the pick, even with one candidate (player input / immersion).
                    $state['pending_prompt'] = [
                        'type'        => 'pick_member_grant_hearts',
                        'owner'       => $owner,
                        'responder'   => $owner,
                        'source_name' => $prompt['source_name'] ?? 'Member',
                        'candidates'  => $candidates,
                        'hearts'      => $then['hearts'] ?? [],
                        'prompt'      => 'Choose 1 Member for bonus hearts until Live ends.',
                    ];
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'pick_member_heart_blade') {
                $candidates = [];
                foreach ($ownerP['stage'] as $slot => $mbr) {
                    if ($mbr) {
                        $candidates[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
                    }
                }
                // Always open the pick, even with one candidate (player input / immersion).
                if (count($candidates) >= 1) {
                    $state['pending_prompt'] = [
                        'type'        => 'pick_member_grant_hearts',
                        'owner'       => $owner,
                        'responder'   => $owner,
                        'source_name' => $prompt['source_name'] ?? 'Member',
                        'candidates'  => $candidates,
                        'hearts'      => $then['hearts'] ?? [],
                        'blade'       => intval($then['blade'] ?? 1),
                        'prompt'      => 'Choose 1 Member for bonus hearts and Blade.',
                    ];
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'add_live_and_member_from_wr') {
                $state = hsStartPickWrLiveAndMemberPrompt(
                    $state,
                    $owner,
                    $prompt['source_name'] ?? 'Member',
                    (string)($prompt['source_id'] ?? '')
                );
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            } elseif (($then['type'] ?? '') === 'add_from_wr') {
                // Re-bind after prior mutations; prefer choice helper so WR picks stay consistent.
                $ownerP = &$state['players'][$owner];
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '')
                    ?: [
                        'instance_id' => $prompt['source_id'] ?? '',
                        'name_en' => $prompt['source_name'] ?? 'Member',
                        'name' => $prompt['source_name'] ?? 'Member',
                    ];
                $cfg = [
                    'group' => (string)($then['group'] ?? ''),
                    'filter' => (string)($then['filter'] ?? ''),
                ];
                if (!empty($then['subunit'])) {
                    $cfg['subunit'] = (string)$then['subunit'];
                }
                $addedOrPrompt = addFromWaitingRoomWithChoice(
                    $state,
                    $owner,
                    $source,
                    array_merge($promptAbility, $then),
                    [
                        'phase' => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                    ],
                    $cfg,
                    intval($then['count'] ?? 1)
                );
                $ownerP = &$state['players'][$owner];
                if ($addedOrPrompt === null) {
                    $state['seq']++;
                    return $state;
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] added $addedOrPrompt card(s) from Waiting Room.");
            } elseif (($then['type'] ?? '') === 'reveal_deck_until_live') {
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '');
                if ($source) {
                    unset($state['pending_prompt']);
                    $state = resolveAbilityEffect($state, $owner, $source, $then, [
                        'phase' => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                    ]);
                    if (!empty($state['pending_prompt'])) {
                        $state['seq']++;
                        return $state;
                    }
                }
            } elseif (sSd1IsEffectType($then['type'] ?? '')) {
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '');
                if ($source) {
                    $state = sSd1ResolveEffect($state, $owner, $source, $then, []);
                    if (!empty($state['pending_prompt'])) {
                        $state['seq']++;
                        return $state;
                    }
                }
            } elseif (($then['type'] ?? '') === 'member_blade_bonus') {
                if (!empty($then['all_other'])) {
                    $then['max_members'] = 99;
                    $then['exclude_source_id'] = $prompt['source_id'] ?? '';
                }
                $applied = 0;
                $state = applyOrPromptMemberBladeBonus(
                    $state,
                    $owner,
                    $then,
                    [
                        'source_name' => $prompt['source_name'] ?? 'Member',
                        'source_id'   => $prompt['source_id'] ?? '',
                        'live_start'  => !empty($prompt['live_start']),
                    ],
                    $applied
                );
                if ($applied === null) {
                    $state = addLog($state, $state['players'][$owner]['name'] .
                        ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded $need; choose a Stage Member for +" .
                        intval($then['amount'] ?? 0) . ' Blade.');
                    return $state;
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Member') . "] discarded $need; $applied Member(s) gained +" .
                    intval($then['amount'] ?? 0) . ' Blade.');
            } elseif (($then['type'] ?? '') === 'other_member_heart') {
                $n = applyOtherMemberHeartBonus(
                    $state,
                    $owner,
                    $prompt['source_id'] ?? '',
                    $then['color'] ?? 'yellow',
                    intval($then['max_members'] ?? 1)
                );
                $state = addLog($state, $state['players'][$owner]['name'] .
                    " — [" . ($prompt['source_name'] ?? 'Member') . "] discarded $need; $n Member(s) gained a heart.");
            } elseif (($then['type'] ?? '') === 'pick_yell_member') {
                $yellPool = $ownerP['_pending_yell_wr'] ?? [];
                $candidates = array_values(array_filter(
                    $yellPool,
                    fn($c) => cardMatchesYellPick($c, $then)
                ));
                if (!empty($candidates)) {
                    $pickPrompt = ($then['filter'] ?? '') === 'member_or_live'
                        ? 'Choose 1 Member (cost ≤2) or Live (score ≤2) revealed by Yell to add to your hand.'
                        : 'Choose 1 μ\'s Member revealed by Yell to add to your hand.';
                    $state['pending_prompt'] = [
                        'type'        => 'pick_yell_member',
                        'owner'       => $owner,
                        'responder'   => $owner,
                        'source_name' => $prompt['source_name'] ?? 'Live',
                        'prompt'      => $pickPrompt,
                        'candidates'  => array_map('cardPromptSummary', $candidates),
                        'ability'     => $then,
                    ];
                    $state['seq']++;
                    return $state;
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    ' — [' . ($prompt['source_name'] ?? 'Live') . '] no μ\'s Members among Yell cards.');
            } elseif (($then['type'] ?? '') === 'buff_named_stage_member') {
                $discardedMember = null;
                foreach ($discardedCards as $c) {
                    if (($c['card_type'] ?? '') === 'メンバー') {
                        $discardedMember = $c;
                        break;
                    }
                }
                if ($discardedMember) {
                    $nameKey = cardNameKey($discardedMember);
                    $candidates = stageMembersMatchingName($ownerP, $nameKey);
                    // Always open the pick, even with one candidate (player input / immersion).
                    if (count($candidates) >= 1) {
                        $state['pending_prompt'] = [
                            'type'          => 'pick_same_name_member',
                            'owner'         => $owner,
                            'responder'     => $owner,
                            'source_name'   => $prompt['source_name'] ?? 'Member',
                            'prompt'        => 'Choose 1 Member on your Stage with the same name as the discarded Member.',
                            'stage_members' => $candidates,
                            'ability'       => $then,
                        ];
                        $state['seq']++;
                        return $state;
                    } else {
                        $state = addLog($state, $state['players'][$owner]['name'] .
                            ' — [' . ($prompt['source_name'] ?? 'Member') .
                            '] no matching-name Member on Stage.');
                    }
                } else {
                    $state = addLog($state, $state['players'][$owner]['name'] .
                        ' — [' . ($prompt['source_name'] ?? 'Member') .
                        '] discarded card was not a Member.');
                }
            } elseif (($then['type'] ?? '') === 'buff_member_matching_discarded_group') {
                $discGroup = '';
                foreach ($discardedCards as $dc) {
                    $discGroup = $dc['group'] ?? '';
                    if ($discGroup !== '') break;
                }
                if ($discGroup === '') {
                    $state = addLog($state, $state['players'][$owner]['name'] .
                        ' — [' . ($prompt['source_name'] ?? 'Member') . '] could not match discarded group.');
                } else {
                    $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '');
                    if ($source) {
                        // Clear parent discard prompt so the nested Stage pick can open
                        // (otherwise resolveAbilityEffect no-ops on non-empty pending_prompt
                        // and we softlock on the already-answered discard UI — issue #67).
                        unset($state['pending_prompt']);
                        $state = resolveAbilityEffect($state, $owner, $source, $then, [
                            'discarded_group' => $discGroup,
                            'phase'           => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                        ]);
                        if (!empty($state['pending_prompt'])
                            && ($state['pending_prompt']['type'] ?? '') !== 'optional_discard_prompt') {
                            $state['seq']++;
                            return $state;
                        }
                    }
                }
            } elseif (($then['type'] ?? '') === 'live_cost_from_subunit_pick') {
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '');
                if ($source) {
                    // Clear parent discard prompt so nested Stage pick can open (#76 / #67).
                    unset($state['pending_prompt']);
                    $state = resolveAbilityEffect($state, $owner, $source, $then, [
                        'phase' => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                    ]);
                    if (!empty($state['pending_prompt'])) {
                        $state['seq']++;
                        return $state;
                    }
                }
            } elseif (($then['type'] ?? '') === 'energy_wait_from_deck') {
                $placed = 0;
                for ($i = 0; $i < intval($then['count'] ?? 1); $i++) {
                    if (putEnergyFromDeckInWait($ownerP, $state, $owner)) $placed++;
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    " — [" . ($prompt['source_name'] ?? 'Member') . "] put $placed Energy into Wait.");
            } elseif (($then['type'] ?? '') === 'draw_until_hand') {
                $target = intval($then['target'] ?? 5);
                $drawn = 0;
                while (count($ownerP['hand']) < $target && !empty($ownerP['main_deck'])) {
                    $ownerP['hand'][] = array_shift($ownerP['main_deck']);
                    $drawn++;
                }
                $state = addLog($state, $state['players'][$owner]['name'] .
                    " — [" . ($prompt['source_name'] ?? 'Member') . "] drew $drawn (hand size " .
                    count($ownerP['hand']) . ').');
            } elseif (($then['type'] ?? '') === 'choose_heart_other_member') {
                $choices = $then['heart_choices'] ?? ['yellow', 'pink', 'purple', 'green', 'blue', 'red'];
                $state['pending_prompt'] = [
                    'type'            => 'choose_heart_other_member',
                    'owner'           => $owner,
                    'responder'       => $owner,
                    'source_id'       => $prompt['source_id'] ?? '',
                    'source_name'     => $prompt['source_name'] ?? 'Member',
                    'prompt'          => 'Choose a heart color for another Member on your Stage.',
                    'choices'         => $choices,
                    'choice_labels'   => array_map(fn($c) => ucfirst($c) . ' ♡', $choices),
                    'ability'         => $then,
                    'after_live_start'=> !empty($prompt['live_start']),
                ];
                $state['seq']++;
                return $state;
            } elseif (in_array($then['type'] ?? '', [
                'add_wr_blade_member_and_heart_live',
                'add_wr_heart_member_and_heart_live',
            ], true)) {
                $state = plMuseGapOpenWrPickSequence(
                    $state,
                    $owner,
                    $prompt['source_name'] ?? 'Member',
                    $prompt['source_id'] ?? '',
                    $then['steps'] ?? []
                );
                if (empty($state['pending_prompt'])) {
                    $state = addLog($state, $state['players'][$owner]['name'] .
                        ' — [' . ($prompt['source_name'] ?? 'Member') .
                        '] no matching card in Waiting Room.');
                }
            } elseif (($then['type'] ?? '') === 'blade_per_discarded_pick_member') {
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '');
                if ($source) {
                    // Clear parent discard prompt so nested Stage Blade pick can open (#76).
                    unset($state['pending_prompt']);
                    $state = resolveAbilityEffect($state, $owner, $source, $then, [
                        'discarded_count' => count($ids),
                        'phase'           => !empty($prompt['live_start']) ? 'live_start' : ($prompt['phase'] ?? ''),
                    ]);
                    if (!empty($state['pending_prompt'])) {
                        $state['seq']++;
                        return $state;
                    }
                }
            } elseif (($then['type'] ?? '') !== '' && ($then['type'] ?? '') !== 'optional_play_wr_empty_slot') {
                // Any other follow-up goes through the normal effect resolver. Without this the discard was paid and the
                // effect silently dropped: Umi PL!-pb2-031 (grant_bonus_hearts, #317), Keke PL!SP-bp5-013
                // (look_reveal_subunit_or_blade_group), Honoka PL!-bp5-010 (mill_then_add_wr_group).
                $source = findSourceCard($state, $owner, $prompt['source_id'] ?? '')
                    ?: [
                        'instance_id' => $prompt['source_id'] ?? '',
                        'name_en' => $prompt['source_name'] ?? 'Member',
                        'name' => $prompt['source_name'] ?? 'Member',
                    ];
                unset($state['pending_prompt']);
                $state = resolveAbilityEffect($state, $owner, $source, $then, [
                    'phase'           => !empty($prompt['live_start']) ? 'live_start' : 'on_enter',
                    'ability_index'   => intval($prompt['ability_index'] ?? 0),
                    'discarded_count' => count($ids),
                ]);
                $ownerP = &$state['players'][$owner];
                if (!empty($state['pending_prompt'])) {
                    $state['seq']++;
                    return $state;
                }
            }
        } else {
            $state = addLog($state, $state['players'][$owner]['name'] .
                ' — [' . ($prompt['source_name'] ?? 'Member') . '] skipped optional effect.');
        }
        if (!empty($state['pending_prompt'])
            && ($state['pending_prompt']['type'] ?? '') !== 'optional_discard_prompt') {
            if (!$deferFinish) {
                $state['seq']++;
            }
            return $state;
        }
        unset($state['pending_prompt']);
        if (isset($prompt['ability_index'])) {
            $slot = $prompt['source_slot'] ?? '';
            if ($slot !== '' && !empty($ownerP['stage'][$slot])) {
                markAbilityUsed($ownerP['stage'][$slot], abilityMarkKey($prompt['ability_index']));
            }
        }
        if ($deferFinish) {
            return $state;
        }
        $state['seq']++;
        if (!empty($prompt['live_start'])) {
            return finishLiveStartEffects($state);
        }
        $state = finishPromptEffects($state);
        return $state;

}
