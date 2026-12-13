<?php
/**
 * Activated ability handler — extracted from effects.php.
 */

// ─────────────────────────────────────────────
// [Activated] abilities on stage Members
// ─────────────────────────────────────────────


/**
 * #360: several set modules (e.g. Superstar BP5 Ren's mill) return a resolved activation without bumping
 * seq, so clients treated the new state (mill, opened prompt) as unchanged and never showed it.
 * A successful activation always changes the game, so it always advances seq.
 */
function actionActivateAbility(array $state, string $pid, array $data): array {
    $seqBefore = intval($state['seq'] ?? 0);
    $out = actionActivateAbilityCore($state, $pid, $data);
    if (intval($out['seq'] ?? 0) <= $seqBefore) {
        $out['seq'] = $seqBefore + 1;
    }
    return $out;
}

function actionActivateAbilityCore(array $state, string $pid, array $data): array {
    $onEnterWr = !empty($data['_on_enter_wr_activate']);
    if (!$onEnterWr) {
        validateTurn($state, $pid, 'main');
        assertNoPendingPromptForPlayerAction($state, $pid);
    }

    $instanceId = $data['card_id'] ?? '';

    $p = &$state['players'][$pid];
    $found = findActivatedAbilitySource($p, $instanceId);
    if (!$found) throw new Exception('Card not found on Stage or in Waiting Room');

    $slot = $found['slot'] ?? null;
    $zone = $found['zone'] ?? 'stage';
    $wrIndex = $found['wr_index'] ?? null;
    if ($zone === 'stage' && $slot !== null && !empty($p['stage'][$slot])) {
        $member = &$p['stage'][$slot];
    } elseif ($zone === 'waiting_room' && $wrIndex !== null && isset($p['waiting_room'][$wrIndex])) {
        $member = &$p['waiting_room'][$wrIndex];
    } elseif ($zone === 'hand' && isset($found['hand_index'], $p['hand'][$found['hand_index']])) {
        $member = &$p['hand'][$found['hand_index']];
    } else {
        $member = $found['card'];
    }
    mergeCardCatalogFields($member);

    $resolved = spBp2ResolveActivatedAbilityIndex($member, $data['ability_index'] ?? 0);
    if ($resolved === null) {
        // Preserve legacy on-enter-from-WR path which may target non-activated abilities.
        $abilities = $member['abilities'] ?? [];
        $abilityIdx = intval($data['ability_index'] ?? 0);
        if (!isset($abilities[$abilityIdx])) {
            throw new Exception('Invalid ability');
        }
        $ab = $abilities[$abilityIdx];
        $markKey = $abilityIdx;
    } else {
        $ab = $resolved['ab'];
        $abilityIdx = $resolved['mark_key'];
        $markKey = $resolved['mark_key'];
    }
    $trigger = $ab['trigger'] ?? '';
    if ($zone === 'stage' && spBp2StageMemberAbilitiesSuppressed($state, $pid)) {
        throw new Exception('Member abilities are currently suppressed');
    }
    if ($onEnterWr && $trigger === 'on_enter') {
        $state = logAbilityChain($state, $pid, $member, 'on_enter');
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'  => $slot ?? '',
            'phase' => 'on_enter',
            'from_wr' => true,
        ]);
        markAbilityUsed($member, $markKey);
        return $state;
    }
    if ($trigger !== 'activated') throw new Exception('Not an activated ability');
    if (!empty($ab['from_wr_only']) && $zone !== 'waiting_room') {
        throw new Exception('This ability can only be used from the Waiting Room');
    }
    if (empty($ab['from_wr_only']) && $zone !== 'stage' && empty($ab['from_hand_only'])) {
        if (!$onEnterWr || activatedAbilityRequiresStageSlot($ab)) {
            throw new Exception('Member not on stage');
        }
    }
    if (!empty($ab['once_per_turn']) && isAbilityUsed($member, $markKey)) {
        throw new Exception('Ability already used this turn');
    }
    // PL!HS-bp8-007 Ceras: cost ≤4 Members cannot use [Activated] while an active Izumi is out.
    $bp8Lock = bp8ActivatedLockReason($state, $pid, $member, $zone);
    if ($bp8Lock !== null) {
        throw new Exception($bp8Lock);
    }

    $wrBlock = activatedAbilityWrBlockReason($p, $ab);
    if ($wrBlock !== null) {
        return fizzleActivatedAbilityNoWr($state, $pid, $member, $wrBlock);
    }
    if (($ab['type'] ?? '') === 'discard_cost_add_live_subunit') {
        $subunit = $ab['require_other_subunit'] ?? '';
        if ($subunit !== '' && !stageHasOtherSubunitMember($p, $subunit, $member['instance_id'] ?? '')) {
            return fizzleActivatedAbilityNoWr($state, $pid, $member,
                'needs another ' . $subunit . ' Member on Stage.');
        }
    }

    $state = logAbilityChain($state, $pid, $member, 'activated');

    $nijiActivated = nijiResolveActivatedEffect($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($nijiActivated !== null) {
        return $nijiActivated;
    }

    $cl1Activated = hsCl1ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx);
    if ($cl1Activated !== null) {
        return $cl1Activated;
    }

    $nBp5Activated = nBp5ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($nBp5Activated !== null) {
        return $nBp5Activated;
    }

    $sBp5Activated = sBp5ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($sBp5Activated !== null) {
        return $sBp5Activated;
    }

    $sBp6Activated = sBp6ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($sBp6Activated !== null) {
        return $sBp6Activated;
    }

    $sSd1Activated = sSd1ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($sSd1Activated !== null) {
        return $sSd1Activated;
    }

    $spBp5Activated = spBp5ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($spBp5Activated !== null) {
        return $spBp5Activated;
    }

    $bp8Activated = bp8ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data, $zone);
    if ($bp8Activated !== null) {
        return $bp8Activated;
    }

    $bp7Activated = bp7ResolveActivatedAbility($state, $pid, $p, $member, $slot, $ab, $abilityIdx, $data);
    if ($bp7Activated !== null) {
        return $bp7Activated;
    }

    if (($ab['type'] ?? '') === 'hand_discard_named_blade') {
        if ($zone !== 'hand') throw new Exception('Activate from hand only');
        return hsResolveHandDiscardNamedBlade($state, $pid, $p, $ab, $data);
    }
    if (($ab['type'] ?? '') === 'hand_discard_for_stage_blade') {
        if ($zone !== 'hand') throw new Exception('Activate from hand only');
        return nijiResolveHandDiscardForStageBlade($state, $pid, $p, $ab, $data);
    }

    if (($ab['type'] ?? '') === 'shuffle_named_from_waiting') {
        $names = $ab['names'] ?? [];
        $max = intval($ab['max_total'] ?? 6);
        $candidates = [];
        foreach ($p['waiting_room'] as &$c) {
            hydrateWrCardForPick($c);
            if (($c['card_type'] ?? '') === 'メンバー' && cardMatchesNames($c, $names)) {
                $candidates[] = $c;
            }
        }
        unset($c);
        if (empty($candidates)) throw new Exception('No matching Members in Waiting Room');
        $pickedIds = $data['wr_ids'] ?? $data['card_ids'] ?? [];
        if (empty($pickedIds)) {
            $p['stage'][$slot] = $member;
            $state['pending_prompt'] = [
                'type'          => 'shuffle_named_from_waiting_pick',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot,
                'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                'ability_index' => $abilityIdx,
                'ability'       => $ab,
                'max_pick'      => $max,
                'candidates'    => array_map('cardPromptSummary', $candidates),
                'prompt'        => "Choose up to $max matching Member card(s) from your Waiting Room to shuffle into your deck.",
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . '] choose matching Waiting Room Members.');
        } else {
            if (count($pickedIds) > $max) {
                throw new Exception("Choose at most $max matching Member(s)");
            }
            $picked = [];
            $rest = [];
            $seen = [];
            foreach ($p['waiting_room'] as $c) {
                $cid = $c['instance_id'] ?? '';
                if ($cid !== '' && in_array($cid, $pickedIds, true)) {
                    if (isset($seen[$cid])) {
                        throw new Exception('Duplicate Waiting Room card selected');
                    }
                    if (($c['card_type'] ?? '') !== 'メンバー' || !cardMatchesNames($c, $names)) {
                        throw new Exception('Invalid Waiting Room card');
                    }
                    $picked[] = $c;
                    $seen[$cid] = true;
                } else {
                    $rest[] = $c;
                }
            }
            if (empty($picked)) throw new Exception('No matching Members in Waiting Room');
            if (count($picked) !== count($pickedIds)) {
                throw new Exception('Invalid Waiting Room card');
            }
            shuffle($picked);
            $p['waiting_room'] = $rest;
            $p['main_deck'] = array_merge($p['main_deck'], $picked);
            $activated = activateEnergyForPlayer($p, intval($ab['then']['max'] ?? 6));
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . '] shuffled ' . count($picked) .
                " Member(s) to deck bottom and activated $activated Energy.");
        }
    } elseif (($ab['type'] ?? '') === 'activated_pay_energy_mill') {
        $cost = intval($ab['cost'] ?? 2);
        if (!payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $n = intval($ab['count'] ?? 10);
        $milled = takeFromMainDeckTop($state, $pid, $n);
        if (!empty($milled)) {
            $p['waiting_room'] = array_merge($p['waiting_room'], $milled);
            $state = spBp5NotifyCardsToWr($state, $pid, $milled);
        }
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] paid $cost Energy; put " .
            count($milled) . ' card(s) from deck top into Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'discard_hand_add_live_from_wr') {
        $need = intval($ab['discard'] ?? 2);
        if (!empty($ab['min_success_score_sum'])) {
            $scoreSum = sumSuccessLiveScores($p);
            $minScore = intval($ab['min_success_score_sum']);
            if ($scoreSum < $minScore) {
                throw new Exception("Need Success Live total score $minScore+ to use this ability (have $scoreSum)");
            }
        }
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need cards from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $cfg = wrPickCfgFromAbility($ab);
        if (empty($ab['group'])) {
            $cfg['filter'] = 'live';
            if (isset($ab['min_required_hearts'])) {
                $cfg['min_required_hearts'] = intval($ab['min_required_hearts']);
            }
            if (!empty($ab['min_required_heart_color'])) {
                $cfg['min_required_heart_color'] = (string)$ab['min_required_heart_color'];
            }
        }
        startPickWrToHandPrompt($state, $pid, $member, $slot, $abilityIdx, $ab, $cfg);
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose a card from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'leave_stage_add_from_wr') {
        $cfg = wrPickCfgForLeaveStageAbility($ab);
        startPickWrToHandPrompt($state, $pid, $member, $slot, $abilityIdx, $ab, $cfg, true);
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] choose a card from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'leave_stage_add_live_activate_per_success_group') {
        // PL!-pb2-007 Nozomi: leave Stage → add μ's Live from WR → activate 1 Energy
        // per μ's card in Success Live. Refs #223.
        $group = $ab['group'] ?? "μ's";
        $cfg = [
            'group' => $group,
            'filter' => $ab['filter'] ?? 'live',
        ];
        $ab['then_activate_energy'] = plMusePb2CountSuccessGroup($p, $group, $member);
        startPickWrToHandPrompt($state, $pid, $member, $slot, $abilityIdx, $ab, $cfg, true);
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] choose a card from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'reveal_live_opp_discard_or_blade') {
        // reveal_card_id / _reveal_live_id = Live in hand; card_id must stay the Stage Member.
        $revealId = (string)($data['reveal_card_id'] ?? $data['_reveal_live_id'] ?? '');
        $revealed = null;
        foreach ($p['hand'] as $c) {
            if (($c['instance_id'] ?? '') !== $revealId) {
                continue;
            }
            if (isLiveTypeCard($c) || ($c['card_type'] ?? '') === 'ライブ') {
                $revealed = $c;
                break;
            }
        }
        if (!$revealed) {
            throw new Exception('Choose a Live card from your hand to reveal');
        }
        $opp = ($pid === 'p1') ? 'p2' : 'p1';
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state['pending_prompt'] = [
            'type'          => 'reveal_live_opp_discard_or_blade',
            'owner'         => $pid,
            'responder'     => $opp,
            'source_id'     => $member['instance_id'] ?? '',
            'source_slot'   => $slot,
            'ability_index' => $abilityIdx,
            'source_name'   => $mName,
            'revealed'      => cardPromptSummary($revealed),
            'prompt'        => 'Opponent revealed ' . cardDisplayName($revealed) .
                '. Put 1 card from your hand into the Waiting Room? (If not, they gain +4 Blade.)',
            'choices'       => ['yes', 'no'],
            'choice_labels' => ['Yes — Discard 1', 'No — Opponent gains Blade'],
            'ability'       => $ab,
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — [$mName] revealed " . cardDisplayName($revealed) . ' from hand.');
        $state = queuePublicSkillReveal($state, $pid, [$revealed], $mName, 'hand');
    } elseif (($ab['type'] ?? '') === 'wait_pick_member_grant_live_score') {
        if (!empty($ab['center_only']) && $slot !== 'center') {
            throw new Exception('This ability can only be used from the Center position');
        }
        $candidates = [];
        foreach ($p['stage'] as $s => $mbr) {
            if (!$mbr) continue;
            // Already Waiting Members cannot pay the Wait cost again.
            if (!($mbr['active'] ?? true)) continue;
            $candidates[] = array_merge(cardPromptSummary($mbr), ['slot' => $s]);
        }
        if (empty($candidates)) throw new Exception('No active Member on Stage to put into Wait');
        $state['pending_prompt'] = [
            'type'          => 'wait_pick_member_grant_live_score',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $member['instance_id'] ?? '',
            'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
            'candidates'    => $candidates,
            'amount'        => intval($ab['amount'] ?? 1),
            'prompt'        => 'Choose 1 Member to put into Wait: that Member gains "[Always] +1 Live total score" until this Live ends.',
        ];
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose a Member to Wait.');
    } elseif (($ab['type'] ?? '') === 'player_choice_wr_live_deck_bottom_draw') {
        $cost = intval($ab['energy_cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $opp = ($pid === 'p1') ? 'p2' : 'p1';
        $selfLives = array_values(array_filter(
            $p['waiting_room'],
            fn($c) => isLiveTypeCard($c)
        ));
        $oppLives = array_values(array_filter(
            $state['players'][$opp]['waiting_room'],
            fn($c) => isLiveTypeCard($c)
        ));
        if (empty($selfLives) && empty($oppLives)) {
            throw new Exception('No Live card in either Waiting Room');
        }
        $choices = [];
        $labels = [];
        if (!empty($selfLives)) {
            $choices[] = 'self';
            $labels[] = 'Yourself';
        }
        if (!empty($oppLives)) {
            $choices[] = 'opponent';
            $labels[] = 'Opponent';
        }
        $state['pending_prompt'] = [
            'type'          => 'player_choice_wr_live_deck_bottom_draw',
            'step'          => 'pick_player',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
            'prompt'        => 'Choose yourself or your opponent: put 1 Live from that player\'s Waiting Room on the bottom of their deck (then draw ' .
                intval($ab['draw'] ?? 1) . ').',
            'choices'       => $choices,
            'choice_labels' => $labels,
            'ability'       => $ab,
        ];
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] activated: choose a player.');
    } elseif (($ab['type'] ?? '') === 'wait_self_discard_draw') {
        waitMember($member, $state);
        $need = intval($ab['discard'] ?? 1);
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need card(s) from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
        if (!empty($ab['once_per_turn'])) markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] Waited, discarded $need, drew $drawn.");
    } elseif (($ab['type'] ?? '') === 'wait_own_member_discard_draw') {
        $waitSlot = (string)($data['wait_slot'] ?? $data['target_slot'] ?? '');
        $ids = $data['discard_ids'] ?? [];
        $need = intval($ab['discard'] ?? 1);
        if ($waitSlot !== '' && is_array($ids) && count($ids) === $need) {
            if (empty($p['stage'][$waitSlot]) || memberIsInWait($p['stage'][$waitSlot])) {
                throw new Exception('Choose a valid Stage Member to Wait');
            }
            waitMember($p['stage'][$waitSlot], $state);
            discardFromHandByIds($p, $ids, $state, $pid);
            $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
            if (!empty($ab['once_per_turn'])) {
                markAbilityUsed($member, $abilityIdx);
            }
            $p['stage'][$slot] = $member;
            $wName = $p['stage'][$waitSlot]['name_en'] ?? $p['stage'][$waitSlot]['name'] ?? 'Member';
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) .
                "] Waited $wName, discarded $need, drew $drawn.");
        } else {
            $state = prVol9BeginWaitOwnMemberDiscardDraw($state, $pid, $member, $ab, [
                'ability_index' => $abilityIdx,
                'slot'          => $slot,
            ]);
            if ($slot !== null && isset($p['stage'][$slot])) {
                $p['stage'][$slot] = $member;
            }
        }
    } elseif (($ab['type'] ?? '') === 'wait_self_discard_reveal_until') {
        if (!empty($ab['center_only']) && $slot !== 'center') {
            throw new Exception('This ability can only be used from the Center position');
        }
        $filterKey = $data['reveal_filter'] ?? '';
        $choices = $ab['reveal_choices'] ?? [];
        if (!isset($choices[$filterKey])) {
            throw new Exception('Choose Live or Member (cost 10+) to search for');
        }
        waitMember($member, $state);
        $need = intval($ab['discard'] ?? 1);
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need card(s) from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $found = revealFromDeckUntil($p, $choices[$filterKey], $state, $pid);
        $revealedPile = $p['_deck_until_revealed'] ?? [];
        unset($p['_deck_until_revealed']);
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        if (!empty($revealedPile)) {
            $state = queuePublicSkillReveal($state, $pid, $revealedPile, $mName, 'deck_to_wr');
        }
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        if ($found) {
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . $mName . '] revealed ' .
                ($found['name_en'] ?? $found['name']) . ' from deck and added it to hand.');
        } else {
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . $mName . '] searched the deck; no matching card found.');
        }
    } elseif (($ab['type'] ?? '') === 'wait_self_draw_discard_activate') {
        waitMember($member, $state);
        $p['stage'][$slot] = $member;
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] put self into Wait.');
        $drawnCards = drawCardInstances($p, intval($ab['draw'] ?? 1));
        foreach ($drawnCards as $c) {
            $state = logEffectDraw($state, $pid, $mName, $c,
                [animSpec($c['instance_id'], 'main_deck', 'hand', $pid)]);
        }
        $discardNeed = intval($ab['discard'] ?? 1);
        $activateThen = [
            'type'  => 'activate_members',
            'max'   => intval($ab['activate_members'] ?? 1),
        ];
        if ($discardNeed > 0 && !empty($p['hand'])) {
            $state = startEffectDiscardHandPrompt($state, $pid, $mName, $discardNeed, '', [
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot ?? '',
                'ability_index' => $abilityIdx,
                'ability'       => $ab,
                'then'          => $activateThen,
            ]);
        } else {
            $state = resolveAbilityEffect($state, $pid, $member, $activateThen, ['slot' => $slot ?? '']);
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
            if ($discardNeed > 0 && empty($p['hand'])) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$mName] drew " . count($drawnCards) . ' but had no cards in hand to discard.');
            }
        }
    } elseif (($ab['type'] ?? '') === 'wait_self_draw_discard') {
        waitMember($member, $state);
        $p['stage'][$slot] = $member;
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] put self into Wait.');
        $state = applyDrawThenDiscard(
            $state,
            $pid,
            $p,
            $mName,
            intval($ab['draw'] ?? 1),
            intval($ab['discard'] ?? 1)
        );
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt'] = array_merge($state['pending_prompt'], [
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot ?? '',
                'ability_index' => $abilityIdx,
                'ability'       => $ab,
            ]);
        } else {
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
        }
    } elseif (($ab['type'] ?? '') === 'wait_self_draw_discard_if_stage_names') {
        $groupA = $ab['names_group_a'] ?? [];
        $groupB = $ab['names_group_b'] ?? [];
        $anyNames = array_values(array_unique(array_merge($groupA, $groupB, $ab['names_any'] ?? [])));
        $hasA = false;
        $hasB = false;
        foreach ($p['stage'] as $sm) {
            if (!$sm) {
                continue;
            }
            if (!$hasA && !empty($groupA) && cardMatchesNames($sm, $groupA)) {
                $hasA = true;
            }
            if (!$hasB && !empty($groupB) && cardMatchesNames($sm, $groupB)) {
                $hasB = true;
            }
            if (empty($groupA) && empty($groupB) && !empty($anyNames) && cardMatchesNames($sm, $anyNames)) {
                $hasA = true;
            }
        }
        if (!$hasA && !$hasB) {
            throw new Exception('Need Rin or Hanayo on your Stage');
        }
        waitMember($member, $state);
        $p['stage'][$slot] = $member;
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] put self into Wait.');
        if ($hasA && $hasB) {
            activateMemberFully($member);
            $p['stage'][$slot] = $member;
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$mName] Active again (Rin and Hanayo on Stage).");
        }
        $state = applyDrawThenDiscard(
            $state,
            $pid,
            $p,
            $mName,
            intval($ab['draw'] ?? 2),
            intval($ab['discard'] ?? 1)
        );
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt'] = array_merge($state['pending_prompt'], [
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot ?? '',
                'ability_index' => $abilityIdx,
                'ability'       => $ab,
            ]);
        } else {
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
        }
    } elseif (($ab['type'] ?? '') === 'wait_self_draw') {
        // PL!SP-bp7-008: Wait is the cost, the draw has no discard follow-up.
        waitMember($member, $state);
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . '] put self into Wait.');
        $drawnCards = drawCardInstances($p, intval($ab['draw'] ?? 1));
        foreach ($drawnCards as $c) {
            $state = logEffectDraw($state, $pid, $mName, $c,
                [animSpec($c['instance_id'], 'main_deck', 'hand', $pid)]);
        }
    } elseif (($ab['type'] ?? '') === 'discard_cost_add_live_subunit') {
        $need = max(
            0,
            intval($ab['base_discard'] ?? 3) -
                count($p['success_lives'] ?? []) * intval($ab['reduce_per_success'] ?? 1)
        );
        if ($need > 0) {
            $ids = $data['discard_ids'] ?? [];
            if (count($ids) !== $need) {
                throw new Exception("Must discard exactly $need card(s) from hand");
            }
            discardFromHandByIds($p, $ids, $state, $pid);
        }
        $subunit = $ab['require_other_subunit'] ?? '';
        if ($subunit !== '' && !stageHasOtherSubunitMember($p, $subunit, $member['instance_id'] ?? '')) {
            throw new Exception("Need another $subunit Member on your Stage");
        }
        startPickWrToHandPrompt(
            $state,
            $pid,
            $member,
            $slot,
            $abilityIdx,
            $ab,
            wrPickCfgFromAbility($ab)
        );
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose a card from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'wait_self_add_wr') {
        waitMember($member, $state);
        startPickWrToHandPrompt(
            $state,
            $pid,
            $member,
            $slot,
            $abilityIdx,
            $ab,
            wrPickCfgFromAbility($ab)
        );
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose a card from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'wait_self_choose_heart') {
        $choices = $ab['heart_choices'] ?? ['yellow', 'pink', 'purple'];
        $color = $data['heart_choice'] ?? '';
        if (!in_array($color, $choices, true)) {
            throw new Exception('Must choose a heart color: ' . implode(', ', $choices));
        }
        waitMember($member, $state);
        addBonusHeartsToModifier($state, $pid, [['color' => $color, 'count' => 1]]);
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] Waited; gained 1 $color ♡ until Live ends.");
    } elseif (($ab['type'] ?? '') === 'pay_energy_opp_pick_hand_reveal') {
        $cost = intval($ab['cost'] ?? 2);
        if (!payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        if (empty($p['hand'])) {
            throw new Exception('No cards in hand');
        }
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $opp = ($pid === 'p1') ? 'p2' : 'p1';
        $state['pending_prompt'] = [
            'type'        => 'opp_pick_hidden_hand',
            'owner'       => $pid,
            'responder'   => $opp,
            'source_id'   => $member['instance_id'] ?? '',
            'source_name' => $member['name_en'] ?? $member['name'] ?? 'Member',
            'ability'     => $ab,
            'hand_slots'  => array_map(
                fn($c) => ['instance_id' => $c['instance_id'] ?? ''],
                $p['hand']
            ),
            'prompt'      => 'Choose 1 card from opponent\'s hand without looking.',
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] paid $cost Energy; opponent chooses a hand card.");
    } elseif (($ab['type'] ?? '') === 'pay_energy_add_from_wr') {
        $cfg = wrPickCfgFromAbility($ab);
        if (wrPickMatchCount($p, $cfg, max(1, intval($ab['count'] ?? 1))) < 1) {
            throw new Exception('No matching card in Waiting Room');
        }
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        startPickWrToHandPrompt($state, $pid, $member, $slot, $abilityIdx, $ab, $cfg);
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . $mName . "] paid $cost Energy; choose a card from Waiting Room.");
    } elseif (($ab['type'] ?? '') === 'pay_energy_energy_wait_from_deck') {
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $placed = 0;
        $n = intval($ab['count'] ?? 1);
        for ($i = 0; $i < $n; $i++) {
            if (putEnergyFromDeckInWait($p, $state, $pid)) {
                $placed++;
            }
        }
        if ($placed < 1) {
            throw new Exception('No Energy card in Energy deck');
        }
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] paid $cost Energy; put $placed Energy into Wait.");
    } elseif (($ab['type'] ?? '') === 'pay_energy_draw') {
        $cost = intval($ab['cost'] ?? 0);
        if (!payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $drawn = drawCardsForPlayer($state, $pid, intval($ab['draw'] ?? 1));
        markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] paid $cost Energy; drew $drawn.");
    } elseif (($ab['type'] ?? '') === 'pay_energy_play_wr_empty') {
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && countActiveEnergyInZone($p) < $cost) {
            throw new Exception("Need $cost active Energy");
        }
        $cfg = [
            'filter'   => 'member',
            'max_cost' => intval($ab['max_cost'] ?? 2),
            'group'    => $ab['group'] ?? '',
            'subunit'  => $ab['subunit'] ?? '',
        ];
        $eligible = wrCandidatesMatching($p, $cfg);
        $emptySlots = array_values(array_filter(
            ['left', 'center', 'right'],
            fn($targetSlot) => empty($p['stage'][$targetSlot])
        ));
        if (empty($eligible) || empty($emptySlots)) {
            throw new Exception('No matching Member in Waiting Room or no empty Stage area');
        }
        $p['stage'][$slot] = $member;
        $state['pending_prompt'] = [
            'type'          => 'ssd1_play_wr_empty',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $member['instance_id'] ?? '',
            'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
            'source_slot'   => $slot,
            'ability_index' => $abilityIdx,
            'step'          => 'pick_wr',
            'candidates'    => array_map('cardPromptSummary', $eligible),
            'slots'         => $emptySlots,
            'pay_cost'      => $cost,
            'ability'       => $ab,
            'prompt'        => 'Pay ' . $cost . ' Energy: choose 1 ' . ($ab['group'] ?? '') .
                ' Member (cost <= ' . intval($ab['max_cost'] ?? 2) . ') from your Waiting Room.',
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose WR Member to play.');
    } elseif (($ab['type'] ?? '') === 'pay_energy_reveal_live_wr_superset') {
        $lives = array_values(array_filter(
            $p['hand'] ?? [],
            fn($c) => ($c['card_type'] ?? '') === 'ライブ'
        ));
        if (empty($lives)) throw new Exception('Need a Live card in hand');
        $state['pending_prompt'] = [
            'type'         => 'pay_energy_reveal_live_wr_superset',
            'owner'        => $pid,
            'responder'    => $pid,
            'source_id'    => $member['instance_id'] ?? '',
            'source_name'  => $member['name_en'] ?? $member['name'] ?? 'Member',
            'ability_idx'  => $abilityIdx,
            'slot'         => $slot,
            'step'         => 'reveal_hand_live',
            'pay_cost'     => intval($ab['cost'] ?? 2),
            'candidates'   => array_map('cardPromptSummary', $lives),
            'prompt'       => 'Pay ' . intval($ab['cost'] ?? 2) .
                ' Energy and reveal 1 Live card from your hand: add 1 Live from Waiting Room whose name contains it?',
        ];
        $p['stage'][$slot] = $member;
    } elseif (($ab['type'] ?? '') === 'pay_leave_stage_play_wr_member') {
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $cfg = [
            'filter'   => 'member',
            'group'    => $ab['group'] ?? '',
            'max_cost' => intval($ab['max_cost'] ?? 99),
        ];
        $preferId = trim((string)($data['wr_card_id'] ?? $data['target_id'] ?? ''));
        $eligible = wrCandidatesMatching($p, $cfg);
        if (empty($eligible)) {
            throw new Exception('No matching Member in Waiting Room');
        }
        // Multiple WR targets: open a pick prompt (energy already paid).
        // Always open the pick, even with one candidate (player input / immersion).
        if ($preferId === '' && count($eligible) >= 1) {
            $state['pending_prompt'] = [
                'type'          => 'hs_leave_play_wr_slot',
                'step'          => 'pick',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot,
                'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                'ability'       => $ab,
                'ability_index' => $abilityIdx,
                'cost_prepaid'  => true,
                'candidates'    => array_map('cardPromptSummary', $eligible),
                'wr_pick_cfg'   => $cfg,
                'prompt'        => 'Choose 1 '
                    . (($ab['group'] ?? '') !== '' ? ($ab['group'] . ' ') : '')
                    . 'Member (cost ' . intval($ab['max_cost'] ?? 15)
                    . ' or less) from your Waiting Room to play to this area.',
            ];
            $p['stage'][$slot] = $member;
            $state['seq']++;
            return $state;
        }
        if ($preferId === '' && count($eligible) === 1) {
            $preferId = (string)($eligible[0]['instance_id'] ?? '');
        }
        $leavingMember = $member;
        $played = takeWrMemberToStageSlot($p, $cfg, $slot, $preferId);
        if (!$played) {
            throw new Exception('No matching Member in Waiting Room');
        }
        $p['waiting_room'][] = stripStageWaitState($leavingMember);
        $state = resolveOnLeaveStageAbilities($state, $pid, $leavingMember);
        // Rebind: $state reassignment detaches prior &$p.
        $p = &$state['players'][$pid];
        clearMemberWait($played);
        $played['entered_turn'] = intval($state['turn'] ?? 1);
        $p['stage'][$slot] = $played;
        // Stage play counted inside resolveOnEnterAbilities → notifyMemberEnteredStage.
        $state = resolveOnEnterAbilities($state, $pid, $played, $slot);
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($leavingMember['name_en'] ?? $leavingMember['name']) . '] left Stage; played ' .
            cardDisplayName($played) . ' from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'pay_energy_add_live_zone_from_wr') {
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $cfg = [
            'group' => $ab['group'] ?? '',
            'filter' => $ab['filter'] ?? 'live',
        ];
        if (isset($ab['max_live_score'])) {
            $cfg['max_live_score'] = intval($ab['max_live_score']);
        }
        $eligible = wrCandidatesMatching($p, $cfg);
        if (empty($eligible)) {
            throw new Exception('No matching Live card in Waiting Room or Live storage is full');
        }
        // activate card_id is the source Member — never treat it as the WR Live.
        $preferId = trim((string)($data['wr_card_id'] ?? $data['target_id'] ?? ''));
        // Always open the pick, even with one candidate (player input / immersion).
        if ($preferId === '' && count($eligible) >= 1) {
            $state['pending_prompt'] = [
                'type'          => 'hs_pick_wr_live_to_zone',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot,
                'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                'ability'       => $ab,
                'ability_index' => $abilityIdx,
                'cost_prepaid'  => true,
                'candidates'    => array_map('cardPromptSummary', $eligible),
                'wr_pick_cfg'   => $cfg,
                'prompt'        => 'Choose 1 '
                    . (($ab['group'] ?? '') !== '' ? ($ab['group'] . ' ') : '')
                    . 'Live card from your Waiting Room to place face-up in Live storage.',
            ];
            $p['stage'][$slot] = $member;
            $state['seq']++;
            return $state;
        }
        if ($preferId === '' && count($eligible) === 1) {
            $preferId = (string)($eligible[0]['instance_id'] ?? '');
        }
        $state = applyPayEnergyAddLiveZoneFromWr(
            $state,
            $pid,
            $member,
            $slot,
            $abilityIdx,
            $ab,
            $preferId
        );
    } elseif (($ab['type'] ?? '') === 'discard_play_self_from_wr') {
        $cost = intval($ab['cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $need = intval($ab['discard'] ?? 1);
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need card(s) from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $targetSlot = $data['slot'] ?? '';
        if (!in_array($targetSlot, ['left', 'center', 'right'], true)) {
            $targetSlot = null;
            foreach (['left', 'center', 'right'] as $s) {
                if (empty($p['stage'][$s])) {
                    $targetSlot = $s;
                    break;
                }
            }
        }
        if ($targetSlot === null || !empty($p['stage'][$targetSlot])) {
            throw new Exception('No empty Stage area');
        }
        $wrIdx = $found['wr_index'] ?? null;
        if ($wrIdx === null) throw new Exception('Card not in Waiting Room');
        $played = $member;
        array_splice($p['waiting_room'], $wrIdx, 1);
        // A Member put onto the Stage enters Active (it used to enter rested, so its Blades did not count that turn: #305).
        clearMemberWait($played);
        $played['entered_turn'] = intval($state['turn'] ?? 1);
        $played['entered_from_wr'] = true;
        unset($played['entered_from_hand'], $played['entered_via_baton']);
        $p['stage'][$targetSlot] = $played;
        $state = resolveOnEnterAbilities($state, $pid, $played, $targetSlot);
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($played['name_en'] ?? $played['name']) . '] entered Stage from Waiting Room.');
    } elseif (($ab['type'] ?? '') === 'discard_hand_activate_pick') {
        $need = intval($ab['discard'] ?? 1);
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need card(s) from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $pick = $data['pick'] ?? '';
        if ($pick === 'energy') {
            $activated = activateEnergyForPlayer($p, 1);
            if ($activated > 0 && (cardInGroup($member, 'Nijigasaki') || cardInGroup($ab, 'Nijigasaki'))) {
                $p['_niji_turn_flags']['activated_wait_energy'] = true;
            }
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . "] discarded $need; activated $activated Energy.");
        } elseif ($pick === 'member') {
            $mid = $data['member_id'] ?? '';
            $activated = 0;
            foreach ($p['stage'] as &$mbr) {
                if ($mbr && ($mbr['instance_id'] ?? '') === $mid
                    && cardInGroup($mbr, ($ab['group'] ?? 'Nijigasaki'))
                    && memberIsInWait($mbr)) {
                    clearMemberWait($mbr);
                    $activated = 1;
                    break;
                }
            }
            unset($mbr);
            if ($activated < 1) {
                throw new Exception('Choose a Nijigasaki Member in Wait to activate');
            }
            if (cardInGroup($member, 'Nijigasaki') || cardInGroup($ab, 'Nijigasaki')) {
                $p['_niji_turn_flags']['activated_wait_member'] = true;
            }
            markAbilityUsed($member, $abilityIdx);
            $p['stage'][$slot] = $member;
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . "] discarded $need; activated 1 Member.");
        } else {
            throw new Exception('Choose Energy or Member to activate');
        }
    } elseif (($ab['type'] ?? '') === 'discard_activate_energy_if_group_entered') {
        $need = intval($ab['discard'] ?? 1);
        $ids = $data['discard_ids'] ?? [];
        if (count($ids) !== $need) {
            throw new Exception("Must discard exactly $need card(s) from hand");
        }
        discardFromHandByIds($p, $ids, $state, $pid);
        $turn = intval($state['turn'] ?? 1);
        $group = $ab['group'] ?? '';
        $activated = 0;
        if (groupMemberEnteredThisTurn($p, $group, $turn)) {
            $activated = activateEnergyForPlayer($p, intval($ab['count'] ?? 2));
        }
        markAbilityUsed($member, $abilityIdx);
        if ($zone === 'stage') {
            $p['stage'][$slot] = $member;
        }
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] discarded $need; activated $activated Energy.");
    } elseif (($ab['type'] ?? '') === 'wait_self_energy_wait') {
        $energyCost = intval($ab['energy_cost'] ?? 0);
        if ($energyCost > 0 && !payEnergyCost($p, $energyCost)) {
            throw new Exception("Need $energyCost active Energy");
        }
        waitMember($member, $state);
        $n = intval($ab['count'] ?? 1);
        for ($i = 0; $i < $n; $i++) {
            putEnergyFromDeckInWait($p, $state, $pid);
        }
        if (!empty($ab['once_per_turn'])) markAbilityUsed($member, $abilityIdx);
        $p['stage'][$slot] = $member;
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . "] Waited self; put $n Energy into Wait.");
    } elseif (($ab['type'] ?? '') === 'activated_swap_area_member') {
        $cost = intval($ab['cost'] ?? 0);
        $energyCost = intval($ab['energy_cost'] ?? 0);
        if ($energyCost > 0 && !payEnergyCost($p, $energyCost)) {
            throw new Exception("Need $energyCost active Energy");
        }
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        $slots = ['left', 'center', 'right'];
        $choices = array_values(array_filter($slots, fn($s) => $s !== $slot));
        $state['pending_prompt'] = [
            'type'          => 'activated_swap_area_pick',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $member['instance_id'] ?? '',
            'source_slot'   => $slot,
            'ability_index' => $abilityIdx,
            'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
            'choices'       => $choices,
            'choice_labels' => array_map(fn($s) => ucfirst($s) . ' area', $choices),
            'prompt'        => 'Choose an area to move this Member to (swap with occupant if any).',
            'ability'       => $ab,
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose area to swap.');
    } elseif (($ab['type'] ?? '') === 'activated_discard_trigger_on_enter') {
        // Prefer explicit hand_card_id (skill audit / legacy). Otherwise open a hand pick
        // so the player can select a matching Member (issue #86 Kinako BP2).
        $handId = (string)($data['hand_card_id'] ?? '');
        if ($handId === '') {
            $eligible = spBp2EligibleDiscardTriggerOnEnterFromHand($p['hand'] ?? [], $ab);
            if (empty($eligible)) {
                $grp = groupPromptLabel($ab['group'] ?? '');
                $max = intval($ab['max_cost'] ?? 4);
                throw new Exception(
                    "No $grp Member with cost $max or less and an [On Enter] ability in hand"
                );
            }
            $grp = groupPromptLabel($ab['group'] ?? '');
            $max = intval($ab['max_cost'] ?? 4);
            $state['pending_prompt'] = [
                'type'          => 'activated_discard_trigger_on_enter',
                'owner'         => $pid,
                'responder'     => $pid,
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot ?? '',
                'ability_index' => $abilityIdx,
                'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                'group'         => $ab['group'] ?? '',
                'max_cost'      => $max,
                'candidates'    => array_map('cardPromptSummary', $eligible),
                'prompt'        => "Put 1 $grp Member with cost $max or less from your hand into the Waiting Room: activate 1 of that Member's [On Enter] abilities.",
                'ability'       => $ab,
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name']) . '] choose a Member from hand.');
        } else {
            $state = spBp2ApplyDiscardTriggerOnEnter(
                $state,
                $pid,
                $slot ?? '',
                $abilityIdx,
                $ab,
                $handId,
                $member['name_en'] ?? $member['name'] ?? 'Member',
                $member['instance_id'] ?? ''
            );
        }
    } elseif (($ab['type'] ?? '') === 'wait_swap_wr_member_center') {
        if (!empty($ab['center_only']) && $slot !== 'center') {
            throw new Exception('This ability can only be used from the Center position');
        }
        if (empty($p['hand'])) {
            throw new Exception('Need at least 1 card in hand to discard');
        }
        $group = $ab['group'] ?? '';
        $bonus = intval($ab['cost_bonus'] ?? 2);
        if (!waitSwapHasValidTarget($p, $group, $bonus, $slot)) {
            throw new Exception('No valid Stage Member and Waiting Room swap available');
        }
        waitMember($member, $state);
        $p['stage'][$slot] = $member;
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $state['pending_prompt'] = [
            'type'          => 'wait_swap_wr_member_center',
            'step'          => 'discard_hand',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $member['instance_id'] ?? '',
            'source_slot'   => $slot,
            'ability_index' => $abilityIdx,
            'source_name'   => $mName,
            'ability'       => $ab,
            'prompt'        => 'Discard 1 card from your hand to the Waiting Room.',
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            " — [$mName] put self into Wait; discard 1 from hand.");
    } elseif (($ab['type'] ?? '') === 'draw_and_discard') {
        $energyCost = intval($ab['energy_cost'] ?? 0);
        if ($energyCost > 0 && !payEnergyCost($p, $energyCost)) {
            throw new Exception("Need $energyCost active Energy");
        }
        $state = applyDrawThenDiscard(
            $state,
            $pid,
            $p,
            $member['name_en'] ?? $member['name'] ?? 'Member',
            intval($ab['draw'] ?? 1),
            intval($ab['discard'] ?? 1)
        );
        // Energy is already paid, so the ability has been played even while the discard prompt is open (#364:
        // PL!SP-bp1-009 Natsumi could repeat it every time the discard finished).
        if (empty($state['pending_prompt']) || $energyCost > 0) {
            markAbilityUsed($member, $abilityIdx);
            persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        }
    } elseif (($ab['type'] ?? '') === 'discard_add_from_wr') {
        $need = intval($ab['discard'] ?? 2);
        if (count($p['hand'] ?? []) < $need) {
            throw new Exception("Need at least $need card(s) in hand");
        }
        $cfg = wrPickCfgFromAbility($ab);
        if (wrPickMatchCount($p, $cfg, max(1, intval($ab['count'] ?? 1))) < 1) {
            return fizzleActivatedAbilityNoWr($state, $pid, $member, 'no matching card in Waiting Room.');
        }
        if ($zone === 'stage' && $slot !== null) {
            $p['stage'][$slot] = $member;
        }
        $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
        $ids = normalizeDiscardIds($data['discard_ids'] ?? []);
        // Client activate UI may already lock in discards — honor them and advance
        // straight to the Waiting Room pick (never re-prompt the same discard step).
        if (!empty($ids)) {
            if (count($ids) !== $need) {
                throw new Exception("Must discard exactly $need cards from hand");
            }
            $moved = discardHandCardsByIds($p, $ids, $state, $pid);
            if (count($moved) !== $need) {
                throw new Exception("Must discard exactly $need cards from hand");
            }
            foreach ($moved as $c) {
                $state = logEffectPutWr(
                    $state,
                    $pid,
                    $mName,
                    $c,
                    [animSpec($c['instance_id'], 'hand', 'waiting_room', $pid)]
                );
            }
            $wrSlot = ($slot !== null && $slot !== '')
                ? (string) $slot
                : (findMemberSlot($p, $member['instance_id'] ?? '') ?: 'center');
            startPickWrToHandPrompt(
                $state,
                $pid,
                $member,
                $wrSlot,
                $abilityIdx,
                $ab,
                $cfg,
                false,
                max(1, intval($ab['count'] ?? 1))
            );
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$mName] discarded $need; choose a card from Waiting Room.");
        } else {
            $state = startEffectDiscardHandPrompt($state, $pid, $mName, $need, '', [
                'source_id'     => $member['instance_id'] ?? '',
                'source_slot'   => $slot ?? '',
                'ability_index' => $abilityIdx,
                'ability'       => $ab,
            ]);
            return $state;
        }
    } elseif (($ab['type'] ?? '') === 'activated_discard_liella_choose_energy_or_hearts') {
        if (count($p['hand'] ?? []) < 1) {
            throw new Exception('Need at least 1 card in hand');
        }
        $group = $ab['group'] ?? 'Superstar';
        $state['pending_prompt'] = [
            'type'          => 'spbp2_discard_liella_choice',
            'step'          => 'pick_hand',
            'owner'         => $pid,
            'responder'     => $pid,
            'source_id'     => $member['instance_id'] ?? '',
            'source_slot'   => $slot ?? '',
            'ability_index' => $abilityIdx,
            'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
            'group'         => $group,
            'prompt'        => "Put 1 $group card from your hand into the Waiting Room.",
            'ability'       => $ab,
        ];
        $state = addLog($state, $state['players'][$pid]['name'] .
            ' — [' . ($member['name_en'] ?? $member['name']) . '] choose Liella! card to discard.');
        return $state;
    } elseif (($ab['type'] ?? '') === 'reveal_hand_named_stack_under') {
        // Before plMuseGap catch-all: Sayaka (names) uses hs_pb1; Kotori (group/max_cost) uses muse.
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
        } elseif (empty($state['pending_prompt'])) {
            markAbilityUsed($member, $abilityIdx);
            persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        }
    } elseif (plMuseGapIsEffectType($ab['type'] ?? '')) {
        if (($ab['type'] ?? '') === 'mandatory_discard_color_threshold_reveal5') {
            $need = intval($ab['discard'] ?? 1);
            if (count($p['hand'] ?? []) < $need) {
                throw new Exception('Not enough cards in hand');
            }
            $ids = normalizeDiscardIds($data['discard_ids'] ?? []);
            if (count($ids) < $need) {
                if (!empty($ab['once_per_turn'])) {
                    markAbilityUsed($member, $abilityIdx);
                    persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
                }
                $state['pending_prompt'] = [
                    'type'          => 'mandatory_discard_color_threshold_reveal5',
                    'owner'         => $pid,
                    'responder'     => $pid,
                    'source_id'     => $member['instance_id'] ?? '',
                    'source_slot'   => $slot ?? '',
                    'ability_index' => $abilityIdx,
                    'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                    'discard_count' => $need,
                    'max_pick'      => $need,
                    'min_pick'      => $need,
                    'prompt'        => "Put $need card(s) from your hand into the Waiting Room, then choose a heart color.",
                    'ability'       => $ab,
                ];
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . ($member['name_en'] ?? $member['name'] ?? 'Member') .
                    '] choose card(s) to discard.');
                $state['seq']++;
                return $state;
            }
            $state = plMuseGapResolveEffect($state, $pid, $member, $ab, [
                'slot'          => $slot ?? '',
                'phase'         => 'activated',
                'ability_index' => $abilityIdx,
                'discard_ids'   => $ids,
            ]);
            if (!empty($ab['once_per_turn'])) {
                markAbilityUsed($member, $abilityIdx);
                persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
            }
        } elseif (($ab['type'] ?? '') === 'mandatory_discard_group_branch') {
            $cost = intval($ab['cost'] ?? $ab['energy_cost'] ?? 0);
            if ($cost > 0 && !payEnergyCost($p, $cost)) {
                throw new Exception("Need $cost active Energy");
            }
            $need = intval($ab['discard'] ?? 1);
            if (count($p['hand'] ?? []) < $need) {
                throw new Exception('Not enough cards in hand');
            }
            $ids = normalizeDiscardIds($data['discard_ids'] ?? []);
            if (count($ids) < $need) {
                if (!empty($ab['once_per_turn'])) {
                    markAbilityUsed($member, $abilityIdx);
                    persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
                }
                $state['pending_prompt'] = [
                    'type'          => 'mandatory_discard_group_branch',
                    'owner'         => $pid,
                    'responder'     => $pid,
                    'source_id'     => $member['instance_id'] ?? '',
                    'source_slot'   => $slot ?? '',
                    'ability_index' => $abilityIdx,
                    'source_name'   => $member['name_en'] ?? $member['name'] ?? 'Member',
                    'discard_count' => $need,
                    'max_pick'      => $need,
                    'min_pick'      => $need,
                    'prompt'        => "Put $need card(s) from your hand into the Waiting Room.",
                    'ability'       => $ab,
                    'energy_paid'   => $cost,
                ];
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . ($member['name_en'] ?? $member['name'] ?? 'Member') .
                    ($cost > 0 ? "] paid $cost Energy; choose card(s) to discard." : '] choose card(s) to discard.'));
                $state['seq']++;
                return $state;
            }
            discardFromHandByIds($p, array_slice($ids, 0, $need), $state, $pid);
            $discarded = array_slice($p['waiting_room'] ?? [], -$need);
            $last = $discarded[count($discarded) - 1] ?? null;
            $isGroup = $last && cardInGroup($last, ($ab['group'] ?? "μ's"));
            if ($isGroup) {
                $then = [
                    'type'   => 'look_reveal_filter',
                    'look'   => intval($ab['look'] ?? 4),
                    'filter' => '',
                    'pick'   => intval($ab['pick'] ?? 2),
                ];
            } else {
                $then = [
                    'type'   => 'add_from_wr',
                    'filter' => $ab['else_filter'] ?? 'live',
                    'count'  => intval($ab['else_count'] ?? 1),
                ];
            }
            $state = resolveAbilityEffect($state, $pid, $member, $then, [
                'slot'          => $slot ?? '',
                'phase'         => 'activated',
                'ability_index' => $abilityIdx,
            ]);
            if (!empty($ab['once_per_turn'])) {
                markAbilityUsed($member, $abilityIdx);
                persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
            }
        } else {
            if (($ab['type'] ?? '') === 'activated_wait_opp_reduce_cost_per_group') {
                $baseEnergy = intval($ab['energy_cost'] ?? 4);
                $reduce = plMuseGapCountDistinctGroupsOnStage($p);
                $cost = max(0, $baseEnergy - $reduce);
                if ($cost > 0 && !payEnergyCost($p, $cost)) {
                    throw new Exception("Need $cost active Energy");
                }
            }
            $state = plMuseGapResolveEffect($state, $pid, $member, $ab, ['slot' => $slot ?? '']);
            if (($ab['type'] ?? '') === 'leave_stage_wait_opp_max_cost') {
                // Source Member is already in Waiting Room — never write it back to Stage.
                $state['seq']++;
                return $state;
            }
            // PL!-bp5-004 Umi pays Energy before the opponent pick opens: played, even with the pick open (#364).
            if (empty($state['pending_prompt'])
                || ($ab['type'] ?? '') === 'activated_wait_opp_reduce_cost_per_group') {
                markAbilityUsed($member, $abilityIdx);
                persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
            }
        }
    } elseif (($ab['type'] ?? '') === 'reveal_hand_look_live_if_no_live') {
        // PL!N-PR-003 / 008 / 010 — Activated once-per-turn hand reveal → optional Live look.
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
            persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
            $state['pending_prompt']['source_id'] = $member['instance_id'] ?? '';
        }
    } elseif (($ab['type'] ?? '') === 'reveal_hand_member_cost_live_score') {
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
        } elseif (empty($state['pending_prompt'])) {
            markAbilityUsed($member, $abilityIdx);
            persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        }
    } elseif (($ab['type'] ?? '') === 'mandatory_discard_look_reveal') {
        $cost = intval($ab['energy_cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        if ($cost > 0) {
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name'] ?? 'Member') . "] paid $cost Energy.");
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
        }
        // The discard is mandatory and any Energy is paid: played now (#364: PL!SP-bp1-010 Wien repeated).
        markAbilityUsed($member, $abilityIdx);
        persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
    } elseif (($ab['type'] ?? '') === 'optional_discard_prompt') {
        if (!optionalCostAbilityShouldOpen($state, $pid, $ab)) {
            if (!optionalAbilityHasAffordableEnergy($p, $ab)) {
                throw new Exception('Need ' . optionalAbilityEnergyCost($ab) . ' active Energy');
            }
            throw new Exception('No legal targets for this effect');
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
        } elseif (empty($state['pending_prompt'])) {
            markAbilityUsed($member, $abilityIdx);
            persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        }
    } elseif (($ab['type'] ?? '') === 'activated_wait_printemps_live_from_wr') {
        // PL!-pb2-012 Kotori: Wait self + (discard 2 OR Wait 2 other Printemps) → Printemps Live from WR.
        // Refs #232/#242 — additional Wait cost is 2 other Active Printemps (self already Waited).
        $srcId = (string)($member['instance_id'] ?? '');
        if (!plMusePb2KotoriCanPayExtraCost($p, $ab, $srcId)) {
            throw new Exception('Need 2 cards in hand or 2 other Active Printemps Members to Wait');
        }
        if (memberIsInWait($member)) {
            throw new Exception('Member is already in Wait');
        }
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        if ($slot !== null && $zone === 'stage') {
            $p['stage'][$slot] = $member;
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
            $state['pending_prompt']['source_id'] = $srcId;
        }
    } elseif (($ab['type'] ?? '') === 'optional_wait_self_discard_wait_opp_max_printed_hearts') {
        // PL!-pb2-006 Maki: Wait self + discard 1 → Wait opp Member with ≤N printed hearts.
        // Was listed in collectActivatableAbilities but ActivateAbility threw
        // "Ability type not implemented" — button looked like a no-op (#250).
        if (memberIsInWait($member)) {
            throw new Exception('Member is already in Wait');
        }
        $need = intval($ab['discard'] ?? 1);
        if ($need > 0 && count($p['hand'] ?? []) < $need) {
            throw new Exception("Need $need card(s) in hand");
        }
        $maxH = intval($ab['max_printed_hearts'] ?? 1);
        $oppId = ($pid === 'p1') ? 'p2' : 'p1';
        $hasOpp = false;
        foreach ($state['players'][$oppId]['stage'] ?? [] as $om) {
            if ($om && !memberIsInWait($om) && plMusePb2PrintedHeartCount($om) <= $maxH) {
                $hasOpp = true;
                break;
            }
        }
        if (!$hasOpp) {
            throw new Exception(
                'No opponent Stage Member with ' . $maxH . ' or fewer printed hearts'
            );
        }
        $srcId = (string)($member['instance_id'] ?? '');
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        if ($slot !== null && $zone === 'stage') {
            $p['stage'][$slot] = $member;
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (empty($state['pending_prompt'])) {
            throw new Exception('Could not start Wait ability');
        }
        $state['pending_prompt']['ability_index'] = $abilityIdx;
        $state['pending_prompt']['source_slot'] = $slot ?? '';
        $state['pending_prompt']['source_id'] = $srcId;
        // Activation is the opt-in (Live Start still shows yes/no). Skip to discard.
        $state = actionResolvePrompt($state, $pid, ['choice' => 'yes']);
    } elseif (($ab['type'] ?? '') === 'optional_wait_self_discard_look_reveal') {
        // PL!-pb2-026 Hanayo: Wait self + discard 1 → look at top 3, may add 1 Printemps Member.
        // Was in the pb2 effect table but not here, so the Activate button threw
        // "Ability type not implemented" and looked like a no-op (#262).
        if (memberIsInWait($member)) {
            throw new Exception('Member is already in Wait');
        }
        $need = intval($ab['discard'] ?? 1);
        if ($need > 0 && count($p['hand'] ?? []) < $need) {
            throw new Exception("Need $need card(s) in hand");
        }
        if (count($p['main_deck'] ?? []) < 1 && count($p['waiting_room'] ?? []) < 1) {
            throw new Exception('No cards to look at');
        }
        $srcId = (string)($member['instance_id'] ?? '');
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        if ($slot !== null && $zone === 'stage') {
            $p['stage'][$slot] = $member;
        }
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (empty($state['pending_prompt'])) {
            throw new Exception('Could not start Wait ability');
        }
        $state['pending_prompt']['ability_index'] = $abilityIdx;
        $state['pending_prompt']['source_slot'] = $slot ?? '';
        $state['pending_prompt']['source_id'] = $srcId;
        // Activation is the opt-in; go straight to the discard step.
        $state = actionResolvePrompt($state, $pid, ['choice' => 'yes']);
    } elseif (($ab['type'] ?? '') === 'optional_pay_energy') {
        // As an [Activated] ability the opt-in is the activation itself, so the
        // Energy is paid up front rather than behind a yes/no prompt.
        if (!optionalCostAbilityShouldOpen($state, $pid, $ab)) {
            $cost = optionalAbilityEnergyCost($ab);
            if ($cost > 0 && countActiveEnergyInZone($p) < $cost) {
                throw new Exception("Need $cost active Energy");
            }
            throw new Exception('No legal targets for this effect');
        }
        $cost = intval($ab['cost'] ?? $ab['energy_cost'] ?? 0);
        if ($cost > 0 && !payEnergyCost($p, $cost)) {
            throw new Exception("Need $cost active Energy");
        }
        if ($cost > 0) {
            $state = addLog($state, $state['players'][$pid]['name'] .
                ' — [' . ($member['name_en'] ?? $member['name'] ?? 'Member') . "] paid $cost Energy.");
        }
        markAbilityUsed($member, $abilityIdx);
        persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        if (is_array($ab['then'] ?? null)) {
            $state = resolveAbilityEffect($state, $pid, $member, $ab['then'], [
                'slot'          => $slot ?? '',
                'phase'         => 'activated',
                'ability_index' => $abilityIdx,
            ]);
        }
        if (!empty($state['pending_prompt'])) {
            $state['pending_prompt']['ability_index'] = $abilityIdx;
            $state['pending_prompt']['source_slot'] = $slot ?? '';
        }
    } elseif (($ab['type'] ?? '') === 'wr_lives_deck_bottom_activate_energy_per') {
        // PL!S-pb2-002 Riko (#388) — Activated once/turn.
        $group = (string)($ab['group'] ?? 'Sunshine');
        $has = false;
        foreach ($p['waiting_room'] ?? [] as $c) {
            if (is_array($c) && isLiveTypeCard($c) && cardInGroup($c, $group)) {
                $has = true;
                break;
            }
        }
        if (!$has) {
            throw new Exception("No $group Live cards in Waiting Room");
        }
        if (!empty($ab['once_per_turn'])) {
            markAbilityUsed($member, $abilityIdx);
        }
        persistActivatedMemberAfterUse($p, $member, $slot, $zone, $wrIndex);
        $state = resolveAbilityEffect($state, $pid, $member, $ab, [
            'slot'          => $slot ?? '',
            'phase'         => 'activated',
            'ability_index' => $abilityIdx,
        ]);
        if (empty($state['pending_prompt'])) {
            throw new Exception('Could not start Waiting Room Live ability');
        }
        $state['pending_prompt']['ability_index'] = $abilityIdx;
        $state['pending_prompt']['source_slot'] = $slot ?? '';
    } else {
        throw new Exception('Ability type not implemented');
    }

    if ($onEnterWr && $zone === 'waiting_room' && isset($p['stage'][''])) {
        unset($p['stage']['']);
    }

    $state['seq']++;
    if (empty($state['pending_prompt']) && function_exists('bp7FlushPendingAllyWaits')) {
        $state = bp7FlushPendingAllyWaits($state);
    }
    return $state;
}
