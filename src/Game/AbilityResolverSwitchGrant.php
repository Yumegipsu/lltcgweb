<?php
/**
 * Grant hearts/blade/score to members — extracted from AbilityResolverSwitch.php.
 */

function tryResolveAbilityEffectSwitchGrant(
    array $state,
    string $pid,
    array $source,
    array $ab,
    array $ctx,
    string $type,
    array &$p,
    string $name
): array {
    switch ($type) {
        // grant_hearts / grant_live_score_if_success → EffectHandlers via EffectRegistry

        case 'grant_bonus_hearts':
            // Until-this-Live hearts on the source Member (Setsuna N-sd2-019, Rina N-pb1-009).
            // Must not fall through the grant_* prefix as a silent no-op (#147).
            if (!empty($ab['requires_live_storage_member_without_blade_heart'])) {
                // Rina PL!N-pb1-009 (#402): only if a Member without a Blade Heart went from
                // Live storage to the Waiting Room this turn; then draw, then gain the hearts.
                if (!function_exists('liveStorageMemberWithoutBladeHeartToWrThisTurn')
                    || !liveStorageMemberWithoutBladeHeartToWrThisTurn($state, $pid)) {
                    $state = addLog($state, $state['players'][$pid]['name'] .
                        ' — [' . $name . '] no Member without a Blade Heart was put from Live storage into the Waiting Room this turn; nothing happens.');
                    break;
                }
                $draw = intval($ab['draw'] ?? 0);
                if ($draw > 0) {
                    drawCardsForPlayerWithEffectLog($state, $pid, $name, $draw);
                }
            }
            $state = applyModifierEffect($state, $pid, $ab, $source);
            if (!empty($ab['hearts'])) {
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . $name . '] gained bonus heart(s) until this Live ends.');
            }
            break;

        case 'grant_hearts_if_slot_blade_hearts':
            $slot = $ab['slot'] ?? 'left';
            $mbr = $p['stage'][$slot] ?? null;
            if ($mbr && cardInGroup($mbr, ($ab['group'] ?? ''))
                && memberBladeHeartCount($mbr) >= intval($ab['min_blade_hearts'] ?? 3)) {
                addBonusHeartsToMember($mbr, $ab['hearts'] ?? [], 1);
                $p['stage'][$slot] = $mbr;
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . $name . '] granted bonus hearts to ' .
                    ($mbr['name_en'] ?? $mbr['name']) . '.');
            }
            break;
        case 'grant_blade_if_slot_colored_hearts':
            $slot = $ab['slot'] ?? 'left';
            $mbr = $p['stage'][$slot] ?? null;
            $color = $ab['heart_color'] ?? 'red';
            if ($mbr && cardInGroup($mbr, ($ab['group'] ?? ''))
                && memberHeartColorCount($mbr, $color) >= intval($ab['min_hearts'] ?? 3)) {
                $amt = intval($ab['blade'] ?? 2);
                $mbr['live_blade_bonus'] = intval($mbr['live_blade_bonus'] ?? 0) + $amt;
                $p['stage'][$slot] = $mbr;
                $state = addLog($state, $state['players'][$pid]['name'] .
                    ' — [' . $name . '] granted +' . $amt . ' Blade to ' .
                    ($mbr['name_en'] ?? $mbr['name']) . '.');
            }
            break;
        case 'grant_named_members_blade':
            $n = applyNamedMemberBladeBonus($state, $pid, $ab['grants'] ?? []);
            if ($n > 0) {
                $alsoHearts = false;
                foreach ($ab['grants'] ?? [] as $g) {
                    if (!empty($g['hearts'])) {
                        $alsoHearts = true;
                        break;
                    }
                }
                $state = addLog($state, $state['players'][$pid]['name'] .
                    " — [$name] $n named Member(s) gained Blade"
                    . ($alsoHearts ? ' and hearts' : '')
                    . ' until Live ends.');
            }
            break;

        case 'pick_group_member_grant_hearts':
        case 'pick_member_grant_hearts':
            if (!empty($state['pending_prompt'])) {
                break;
            }
            $group = (string)($ab['group'] ?? '');
            $minBlade = intval($ab['min_blade'] ?? 0);
            $excludeSelf = !empty($ab['exclude_self']);
            $selfId = (string)($source['instance_id'] ?? '');
            $candidates = [];
            foreach ($p['stage'] as $slot => $mbr) {
                if (!$mbr) {
                    continue;
                }
                if ($excludeSelf && $selfId !== '' && ($mbr['instance_id'] ?? '') === $selfId) {
                    continue;
                }
                if ($group !== '' && !cardInGroup($mbr, $group)) {
                    continue;
                }
                $blade = memberBladeIconCount($mbr) + intval($mbr['live_blade_bonus'] ?? 0);
                if ($blade < $minBlade) {
                    continue;
                }
                $candidates[] = array_merge(cardPromptSummary($mbr), ['slot' => $slot]);
            }
            if (empty($candidates)) {
                break;
            }
            $hearts = $ab['hearts'] ?? [];
            $otherLabel = $excludeSelf ? ' other' : '';
            // Always open the pick, even with one candidate (player input / immersion).
            $state['pending_prompt'] = [
                'type'        => 'pick_member_grant_hearts',
                'owner'       => $pid,
                'responder'   => $pid,
                'source_id'   => $source['instance_id'] ?? '',
                'source_name' => $name,
                'candidates'  => $candidates,
                'hearts'      => $hearts,
                'prompt'      => $group !== ''
                    ? "Choose 1{$otherLabel} $group Member"
                        . ($minBlade > 0 ? " with Blade $minBlade or more" : '')
                        . ' for bonus hearts until Live ends.'
                    : "Choose 1{$otherLabel} Member for bonus hearts until Live ends.",
                'ability'     => $ab,
            ];
            $state = addLog($state, $state['players'][$pid]['name'] .
                " — [$name] choose a Member for bonus hearts.");
            break;
    }
    return $state;
}
