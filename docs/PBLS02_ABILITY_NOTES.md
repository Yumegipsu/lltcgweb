# PBLS02 ability IR notes

Module: `pl_s_pb2_abilities.py`  
Group filter: `Sunshine` · subunits: `CYaRon！` / `AZALEA` / `Guilty Kiss`

## Status

| Bases with EN text | 41 (000–033, 036–042) |
| Vanillas | 034, 035 |
| Energy | E00–E15 |
| Reprints | reuse `s_bp2` / `s_bp3` / `s_bp5` / `s_pb1` / `s_sd1` / `s_pr` |

Many new bases reuse existing types (`draw_and_discard`, `leave_stage_add_from_wr`, `optional_discard_look_reveal`, `optional_pay_energy` + `grant_bonus_hearts`, `allows_double_baton`, …).

## Novel types (need PHP handlers)

Marked `# NOVEL:` in `pl_s_pb2_abilities.py`. Priority for playability:

| Type | Cards |
|------|-------|
| `opp_draw_cards` | 009, 010, 019 |
| `optional_discard_look_reveal` (extend for `required_heart_color`) | 024–027, 031–032 |
| `wr_lives_to_deck_top_if_double_baton_group` | 000 |
| `auto_stack_own_live_from_live_zone_under` / `unstack_lives_to_deck_top_blade_per` | 001 |
| `wr_lives_deck_bottom_activate_energy_per` | 002 |
| `declare_group_name_mill_bottom_add_blade` | 003 |
| `look_top_equal_chosen_member_top_heart_color` | 004 |
| `auto_extra_yell_if_revealed_group_live` / `draw_if_yell_revealed_min` | 005 |
| `opp_hand_to_deck_top_or_bottom_if_hand_min` | 006 |
| `play_yell_member_max_cost_if_all_group` | 007 |
| `grant_hearts_if_behind_success_or_hand` | 008 |
| `draw_per_other_subunit_then_discard` | 010 |
| `blade_equal_waiting_side_group_if_live_zone_all_subunit` / `wait_opp_lower_blade_than_self` | 011 |
| `hand_cost_reduce_if_stage_subunit_heart_color_min` / `add_from_wr_if_stage_subunit_heart_color_min` | 013 |
| `look_reveal_per_other_subunit` | 015 |
| `energy_wait_from_deck_if_stage_subunit_heart_color_min` | 016 |
| `choose_draw_or_blue_heart_surplus_wipe_if_other_subunit` | 017 |
| `add_wr_subunit_lives_then_opp_add_wr_lives` | 018 |
| `mill_same_unit_choose_heart_color` | 020 |
| `blade_if_stage_subunit_heart_color_min` / `self_printed_hearts_become_color` | 021 |
| `blade_if_live_zone_subunit` | 023 |
| `wr_distinct_subunit_deck_bottom_wait_opp_max_printed_blade` | 026 |
| `auto_yell_grant_hearts_if_live_revealed` | 033 |
| `draw_and_deck_bottom` | 036 |
| `active_all_own_members_max_cost` | 037 |
| `draw_if_yell_revealed_group_live` / `score_if_yell_bladeless_group_members_min` | 038 |
| `draw_if_stage_same_subunit_group_trio` | 039 |
| `score_and_hearts_if_subunit_hand_energy_thresholds` | 040 |
| `wr_subunit_member_deck_bottom_reduce_green_hearts` | 041 |
| `wait_distinct_subunit_score_then_resolve_on_enter` | 042 |

Ship cards + EN text first; implement novel handlers in batches (reuse EffectRegistry patterns from muse DUO / BP8).
