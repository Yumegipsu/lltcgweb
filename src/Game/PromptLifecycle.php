<?php
/**
 * Prompt lifecycle helpers extracted from effects.php.
 */

/** Whether the phase timer should run while this prompt is pending. */
function promptUsesPhaseTimer(array $prompt): bool {
    return in_array($prompt['responder'] ?? '', ['p1', 'p2'], true);
}

/** Coerce client discard_ids payloads to a string[] (PHP 8.2+ count() fatals on strings). */
function normalizeDiscardIds(mixed $raw): array {
    if ($raw === null || $raw === '') {
        return [];
    }
    if (is_string($raw)) {
        return [$raw];
    }
    if (!is_array($raw)) {
        return [];
    }
    return array_values(array_filter(
        $raw,
        static fn($id) => is_string($id) && $id !== ''
    ));
}

function promptTimerKey(?array $prompt): string {
    if (!$prompt) {
        return '';
    }
    return implode('|', [
        $prompt['type'] ?? '',
        $prompt['responder'] ?? '',
        $prompt['step'] ?? '',
        $prompt['source_id'] ?? '',
        $prompt['prompt'] ?? '',
    ]);
}

/** After deck→WR look/mill: keep Mia self-mill prompt if it just opened. */
function finishAfterDeckCardsToWaitingRoom(array $state): array {
    unset($state['surveil_stash']);
    if (($state['pending_prompt']['bp7_action'] ?? '') === 'self_milled_recover') {
        $state['seq'] = intval($state['seq'] ?? 0) + 1;
        return $state;
    }
    unset($state['pending_prompt']);
    $state['seq'] = intval($state['seq'] ?? 0) + 1;
    return finishPromptEffects($state);
}

function finishPromptEffects(array $state): array {
    // PL!S-bp7-005 partner [On Enter] waits for a non-bp7 first [On Enter] prompt too (#274).
    if (empty($state['pending_prompt']) && !empty($state['_bp7_deferred_on_enter'])
        && function_exists('bp7RunDeferredOnEnter')) {
        $state = bp7RunDeferredOnEnter($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    if (empty($state['pending_prompt']) && function_exists('flushDeferredAutoAreaMoves')) {
        $state = flushDeferredAutoAreaMoves($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    if (empty($state['pending_prompt']) && function_exists('bp7FlushPendingAllyWaits')) {
        $state = bp7FlushPendingAllyWaits($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    if (empty($state['pending_prompt']) && function_exists('bp8FlushPendingAutos')) {
        $state = bp8FlushPendingAutos($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    if (empty($state['pending_prompt']) && function_exists('plMusePb2FlushPendingOppWaitAutos')) {
        $state = plMusePb2FlushPendingOppWaitAutos($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume PL!-pb1-018 (etc.) after a summoned Member's [On Enter] prompt chain (#70).
    if (empty($state['pending_prompt']) && !empty($state['_resume_both_wr_member_to_empty_stage'])) {
        $r = $state['_resume_both_wr_member_to_empty_stage'];
        unset($state['_resume_both_wr_member_to_empty_stage']);
        $state = continueBothWrMemberToEmptyStage(
            $state,
            (string)($r['effect_owner'] ?? ''),
            (string)($r['source_name'] ?? 'Member'),
            is_array($r['ability'] ?? null) ? $r['ability'] : [],
            array_values($r['remaining'] ?? []),
            (string)($r['source_id'] ?? '')
        );
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume Setsuna Yuki (PL!N-bp4-007) — opponent still needs a WR Live pick.
    if (empty($state['pending_prompt']) && !empty($state['_resume_both_add_wr_live'])) {
        $r = $state['_resume_both_add_wr_live'];
        unset($state['_resume_both_add_wr_live']);
        $state = continueBothAddWrLiveToHand(
            $state,
            is_array($r['source'] ?? null) ? $r['source'] : [],
            is_array($r['ability'] ?? null) ? $r['ability'] : [],
            is_array($r['ctx'] ?? null) ? $r['ctx'] : [],
            (string)($r['name'] ?? 'Member'),
            array_values($r['remaining'] ?? [])
        );
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume remaining Live Zone → Waiting Room autos (Chika stack / Riko deck place).
    if (empty($state['pending_prompt']) && !empty($state['_plspb2_live_wr_rest'])
        && function_exists('plSPb2FlushLiveWrRest')) {
        $state = plSPb2FlushLiveWrRest($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume PBLS02 Ruby-style sequential WR Live adds (controller then opponent).
    if (empty($state['pending_prompt']) && !empty($state['_resume_plspb2_wr_lives'])
        && function_exists('plSPb2ContinueWrLiveAdds')) {
        $r = $state['_resume_plspb2_wr_lives'];
        unset($state['_resume_plspb2_wr_lives']);
        $state = plSPb2ContinueWrLiveAdds(
            $state,
            is_array($r['source'] ?? null) ? $r['source'] : [],
            is_array($r['ability'] ?? null) ? $r['ability'] : [],
            is_array($r['ctx'] ?? null) ? $r['ctx'] : [],
            (string)($r['name'] ?? 'Member'),
            array_values($r['steps'] ?? [])
        );
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume Yoshiko PBLS02 look-2 / add-1 for each remaining other Guilty Kiss (#412).
    if (empty($state['pending_prompt']) && !empty($state['_plspb2_look_repeat'])
        && function_exists('plSPb2ContinueLookRevealRepeat')) {
        $state = plSPb2ContinueLookRevealRepeat($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume remaining On Enter abilities interrupted by an earlier prompt (#256).
    if (empty($state['pending_prompt']) && !empty($state['_resume_on_enter_abilities'])
        && function_exists('resumeOnEnterAbilityList')) {
        $state = resumeOnEnterAbilityList($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Resume deferred On Enter after an On Leave prompt (Position Change, etc.) (#104).
    if (empty($state['pending_prompt']) && !empty($state['_resume_on_enter'])) {
        $r = $state['_resume_on_enter'];
        unset($state['_resume_on_enter']);
        $pid = (string)($r['pid'] ?? '');
        $enteredId = (string)($r['entered_id'] ?? '');
        $slot = (string)($r['slot'] ?? '');
        $entered = null;
        if ($pid !== '' && $enteredId !== '') {
            if ($slot !== '' && isset($state['players'][$pid]['stage'][$slot])
                && (($state['players'][$pid]['stage'][$slot]['instance_id'] ?? '') === $enteredId)) {
                $entered = $state['players'][$pid]['stage'][$slot];
            } else {
                foreach (['left', 'center', 'right'] as $s) {
                    $mbr = $state['players'][$pid]['stage'][$s] ?? null;
                    if ($mbr && ($mbr['instance_id'] ?? '') === $enteredId) {
                        $entered = $mbr;
                        $slot = $s;
                        break;
                    }
                }
            }
        }
        if ($entered !== null) {
            $state = resolveOnEnterAbilities($state, $pid, $entered, $slot);
            if (!empty($state['pending_prompt'])) {
                return $state;
            }
        }
    }
    // Resume remaining Ceras (bp6-007) Auto waits after opponent picks (#78).
    if (empty($state['pending_prompt']) && !empty($state['_resume_hs_auto_on_other_enter'])) {
        $r = $state['_resume_hs_auto_on_other_enter'];
        unset($state['_resume_hs_auto_on_other_enter']);
        $pid = (string)($r['pid'] ?? '');
        $enteredId = (string)($r['entered_id'] ?? '');
        $entered = null;
        if ($pid !== '' && $enteredId !== '') {
            foreach (($state['players'][$pid]['stage'] ?? []) as $mbr) {
                if ($mbr && ($mbr['instance_id'] ?? '') === $enteredId) {
                    $entered = $mbr;
                    break;
                }
            }
        }
        if ($entered !== null) {
            $state = hsResolveAutoOnOtherMemberEnter($state, $pid, $entered);
            if (!empty($state['pending_prompt'])) {
                return $state;
            }
        }
    }
    $phase = $state['phase'] ?? '';
    if ($phase === 'live_success_effects') {
        return finishLiveSuccessEffects($state);
    }
    if ($phase === 'live_start_effects') {
        return finishLiveStartEffects($state);
    }
    // Prompts raised during the Yell step (auto Yell abilities and their chained
    // mill/search prompts) park the Performance chain on _performance_continue.
    // Generic resolvers end here, so without this the round stalls after the Yell:
    // live_show stays on `performance`, hearts never resolve, no winner is judged.
    if ($phase === 'live_performance_first' || $phase === 'live_performance_second') {
        $pid = $state['_performance_continue'] ?? null;
        if (is_string($pid) && isset($state['players'][$pid])
            && function_exists('continuePerformanceAfterYellAbilities')) {
            unset($state['_performance_continue']);
            // A Live card's auto Yell prompt (PSYCHIC FIRE Wait pick) ended the Yell
            // pass early — resolve the Live cards after it (a 2nd copy) before moving on.
            $resume = $state['_auto_yell_resume'] ?? null;
            if (is_array($resume) && ($resume['pid'] ?? '') === $pid
                && function_exists('resumeAutoYellLiveZoneAbilities')) {
                $state = resumeAutoYellLiveZoneAbilities($state, $pid, $resume);
                if (!empty($state['pending_prompt'])) {
                    $state['_performance_continue'] = $pid;
                    return $state;
                }
            }
            return continuePerformanceAfterYellAbilities($state, $pid);
        }
    }
    return $state;
}

/**
 * True when pending_prompt is still the place-prompt that was just answered
 * (or its pick_slot continuation), not a new chained On Enter prompt.
 */
function promptIsCompletedPlaceParent(array $pending, array $answered): bool {
    if (($pending['type'] ?? '') !== ($answered['type'] ?? '')) {
        return false;
    }
    $pSrc = (string)($pending['source_id'] ?? $pending['source_instance_id'] ?? '');
    $aSrc = (string)($answered['source_id'] ?? $answered['source_instance_id'] ?? '');
    if ($pSrc !== '' && $aSrc !== '' && $pSrc !== $aSrc) {
        return false;
    }
    if (isset($answered['ability_index']) || isset($pending['ability_index'])) {
        $pIdx = $pending['ability_index'] ?? -999;
        $aIdx = $answered['ability_index'] ?? -999;
        if (is_string($pIdx) || is_string($aIdx)) {
            if ((string)$pIdx !== (string)$aIdx) {
                return false;
            }
        } elseif (intval($pIdx) !== intval($aIdx)) {
            return false;
        }
    }
    return true;
}

/**
 * After placing a Member from a prompt: keep chained On Enter prompts.
 * Pass $answeredPrompt so a leftover parent (same type/source) is cleared instead of
 * reopening the same option UI (issue #48 double/triple prompting).
 */
function returnAfterPlacedMemberEnter(
    array $state,
    bool $finishLiveStart = false,
    ?array $answeredPrompt = null
): array {
    $pending = $state['pending_prompt'] ?? null;
    if (!empty($pending)) {
        $clearParent = false;
        if ($answeredPrompt !== null) {
            $clearParent = promptIsCompletedPlaceParent($pending, $answeredPrompt);
        } elseif (($pending['step'] ?? '') === 'pick_slot') {
            // Legacy safety for callers that omit $answeredPrompt.
            $clearParent = true;
        }
        if ($clearParent) {
            unset($state['pending_prompt']);
            $state['seq']++;
            return $finishLiveStart ? finishLiveStartEffects($state) : finishPromptEffects($state);
        }
        // Different chained prompt (child On Enter, etc.) — keep it.
        $state['seq']++;
        return $state;
    }
    unset($state['pending_prompt']);
    $state['seq']++;
    return $finishLiveStart ? finishLiveStartEffects($state) : finishPromptEffects($state);
}

/**
 * Player chooses which Waiting Room card to add to hand (never auto-first-match).
 * Sets pending_prompt pick_wr_to_hand or pick_wr_leave_stage_add.
 */
function wrPickExtraFiltersFromCfg(array $cfg): array {
    $extra = [];
    foreach ([
        'min_score',
        'min_live_score',
        'subunit',
        'min_required_hearts',
        'min_required_heart_color',
        'max_live_score',
    ] as $key) {
        if (!array_key_exists($key, $cfg) || $cfg[$key] === '' || $cfg[$key] === null) {
            continue;
        }
        $extra[$key] = $cfg[$key];
    }
    return $extra;
}

/**
 * Add matching WR card(s) to hand. When any cards qualify, opens pick_wr_to_hand
 * so the player always chooses (never auto-first-match). count > 1 means "up to N".
 *
 * @return int|null Cards added immediately, or null when a pick prompt was opened.
 */
function addFromWaitingRoomWithChoice(
    array &$state,
    string $pid,
    array $source,
    array $ab,
    array $ctx,
    array $cfg,
    int $count = 1,
    bool $leaveStage = false
): ?int {
    if ($count < 1) {
        return 0;
    }
    $p = &$state['players'][$pid];
    $candidates = wrCandidatesMatching($p, $cfg);
    if (empty($candidates)) {
        return 0;
    }
    $slot = (string)($ctx['slot'] ?? findMemberSlot($p, $source['instance_id'] ?? ''));
    // Live / off-stage sources: findMemberSlot returns '' — do not invent a Stage write.
    $onStage = $slot !== '' && !empty($p['stage'][$slot]);
    $member = $onStage ? $p['stage'][$slot] : $source;
    $abilityIdx = intval($ctx['ability_index'] ?? $ctx['ability_idx'] ?? 0);
    $skipWrite = !empty($ctx['skip_stage_writeback']) || !$onStage;
    startPickWrToHandPrompt(
        $state,
        $pid,
        $member,
        $onStage ? $slot : '',
        $abilityIdx,
        $ab,
        $cfg,
        $leaveStage,
        $count,
        $skipWrite
    );
    return null;
}

function startPickWrToHandPrompt(
    array &$state,
    string $pid,
    array &$member,
    string $slot,
    int|string $abilityIdx,
    array $ab,
    array $cfg,
    bool $leaveStage = false,
    int $count = 1,
    bool $skipStageWriteback = false
): void {
    $p = &$state['players'][$pid];
    $candidates = wrCandidatesMatching($p, $cfg);
    if ($count > 0 && empty($candidates)) {
        throw new Exception('No matching card in Waiting Room');
    }
    $mName = $member['name_en'] ?? $member['name'] ?? 'Member';
    $filter = $cfg['filter'] ?? 'member';
    if (!empty($ab['once_per_turn'])) {
        markAbilityUsed($member, $abilityIdx);
    }
    // Only write back when the source is a Stage Member (never park a Live on stage['']).
    if (!$skipStageWriteback && $slot !== '' && array_key_exists($slot, $p['stage'] ?? [])) {
        $p['stage'][$slot] = $member;
    }
    $promptType = $leaveStage ? 'pick_wr_leave_stage_add' : 'pick_wr_to_hand';
    $upTo = $count > 1;
    $state['pending_prompt'] = [
        'type'          => $promptType,
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $member['instance_id'] ?? '',
        'source_slot'   => $slot,
        'source_name'   => $mName,
        'ability_index' => $abilityIdx,
        'prompt'        => $upTo
            ? ('Choose up to ' . $count . ' ' . wrPickFilterLabel($filter) .
                ' card(s) from your Waiting Room to add to your hand.')
            : ('Choose ' . max(0, $count) . ' ' . wrPickFilterLabel($filter) .
                ' card from your Waiting Room to add to your hand.'),
        'candidates'    => array_map('cardPromptSummary', $candidates),
        'ability'       => $ab,
        'wr_pick_cfg'   => $cfg,
        'pick_count'    => $count,
        'up_to'         => $upTo,
    ];
}

function startEffectDiscardHandPrompt(
    array $state,
    string $pid,
    string $name,
    int $count,
    string $msg = '',
    array $extra = []
): array {
    if ($count < 1) {
        return $state;
    }
    $prompt = array_merge([
        'type'        => 'effect_discard_hand',
        'owner'       => $pid,
        'responder'   => $pid,
        'source_name' => $name,
        'count'       => $count,
        'prompt'      => $msg !== '' ? $msg : (
            $count === 1
                ? 'Choose a card to send to the Waiting Room.'
                : "Choose $count cards to send to the Waiting Room."
        ),
        'pick_mode'   => 'hand_discard',
    ], $extra);
    if (!empty($prompt['ability'])) {
        $prompt = enrichAbilityContextPrompt($state, $prompt);
    }
    $state['pending_prompt'] = $prompt;
    $state = logEffectStep($state, $pid, $name,
        'choose ' . $count . ' card(s) to put into the Waiting Room.');
    $state['seq']++;
    return $state;
}

function finishAfterBranchChoicePrompt(array $state, array $prompt): array {
    // Wait picks during Live Start used to jump straight to resumeLiveStartEffectPhase
    // and drop deferred Center-leave chooses (Tomari pb2 after bp4 Wait) (#160).
    if (empty($state['pending_prompt']) && function_exists('flushDeferredAutoAreaMoves')) {
        $state = flushDeferredAutoAreaMoves($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Remaining On Enter abilities after an earlier optional prompt (#256 / Yume no Tobira Nico).
    if (empty($state['pending_prompt']) && !empty($state['_resume_on_enter_abilities'])
        && function_exists('resumeOnEnterAbilityList')) {
        $state = resumeOnEnterAbilityList($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Angelic Angel Maki etc. — BiBi Wait autos queued during wait pick (#251).
    if (empty($state['pending_prompt']) && function_exists('plMusePb2FlushPendingOppWaitAutos')) {
        $state = plMusePb2FlushPendingOppWaitAutos($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    if (empty($state['pending_prompt']) && function_exists('bp7FlushPendingAllyWaits')) {
        $state = bp7FlushPendingAllyWaits($state);
        if (!empty($state['pending_prompt'])) {
            return $state;
        }
    }
    // Multi-Ceras Auto waits (bp6-007) are queued on _resume_hs_auto_on_other_enter.
    // Main-phase Wait resolution goes through finishPromptEffects (which drains that
    // resume). Live Start used resumeLiveStartEffectPhase instead and skipped the
    // second copy after Retrofuture WR plays (#196 / #78).
    if (empty($state['pending_prompt']) && !empty($state['_resume_hs_auto_on_other_enter'])
        && function_exists('hsResolveAutoOnOtherMemberEnter')) {
        $r = $state['_resume_hs_auto_on_other_enter'];
        unset($state['_resume_hs_auto_on_other_enter']);
        $pid = (string)($r['pid'] ?? '');
        $enteredId = (string)($r['entered_id'] ?? '');
        $entered = null;
        if ($pid !== '' && $enteredId !== '') {
            foreach (($state['players'][$pid]['stage'] ?? []) as $mbr) {
                if ($mbr && ($mbr['instance_id'] ?? '') === $enteredId) {
                    $entered = $mbr;
                    break;
                }
            }
        }
        if ($entered !== null) {
            $state = hsResolveAutoOnOtherMemberEnter($state, $pid, $entered);
            if (!empty($state['pending_prompt'])) {
                return $state;
            }
        }
    }
    if (!empty($state['pending_prompt'])) {
        // e.g. Angelic Angel Maki choice opened during Wait resolution (#251).
        return $state;
    }
    if (($state['phase'] ?? '') === 'live_start_effects' || !empty($prompt['live_start'])) {
        return resumeLiveStartEffectPhase($state);
    }
    return finishPromptEffects($state);
}

function surveilArrangePromptText(int $count, bool $returnAll = false): string {
    $n = max(1, $count);
    if ($returnAll) {
        if ($n === 1) {
            return 'Look at the top card of your deck and put it back on top.';
        }
        return "Look at the top {$n} cards of your deck and put them back on top in any order.";
    }
    if ($n === 1) {
        return 'Look at the top card of your deck. You may put it on top of your deck or put it into the Waiting Room.';
    }
    return "Look at the top {$n} cards of your deck. You may put any number of them on top of your deck in any order and put the rest into the Waiting Room.";
}

function startSurveilArrangePrompt(
    array $state,
    string $pid,
    string $name,
    array $looked,
    ?array $chain = null,
    ?string $sourceId = null,
    bool $returnAll = false
): array {
    $state['surveil_stash'] = $looked;
    if ($chain !== null) {
        $state['_surveil_chain'] = $chain;
    }
    $state['pending_prompt'] = [
        'type'          => 'surveil_arrange',
        'owner'         => $pid,
        'responder'     => $pid,
        'source_id'     => $sourceId ?? ($chain['source_id'] ?? ''),
        'source_name'   => $name,
        'prompt'        => surveilArrangePromptText(count($looked), $returnAll),
        'looked_cards'  => array_map('cardPromptSummary', $looked),
        'return_all'    => $returnAll,
    ];
    return $state;
}
