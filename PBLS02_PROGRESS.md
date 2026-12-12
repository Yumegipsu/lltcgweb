# PBLS02 — Premium Booster Sunshine!! DUO

Official expansion: **PBLS02**  
JP name: `プレミアムブースター ラブライブ！サンシャイン!! DUO`  
EN name: **Premium Booster Sunshine!! DUO**  
Booster box id: **`pb_sunshine_duo`** · kind: **`pb_duo`** (not gacha)

Official list: https://llofficial-cardgame.com/cardlist/searchresults/?expansion=PBLS02  
Product: https://llofficial-cardgame.com/products/pbls_duo/  
Scrape API: `manage/card-list-user/list?expansion=PBLS02` (114 cards)

## Tooling

- `tools/scrape_expansion_v2.py PBLS02` → Chiichan `all_cards_pbls02_*.json`
- `tools/import_pbll02_from_scrape.py --expansion PBLS02` → `cards.json`
- `tools/dump_pbls02_skills.py` → `docs/PBLS02_SKILLS_JP.md`
- Abilities: `pl_s_pb2_abilities.py` + handlers as needed

## Totals

| Scope | Count | Status |
|-------|------:|--------|
| Official expansion | 114 | listed |
| Scraped | 114 | ✅ `all_cards_pbls02_20261211_213727.json` |
| In `cards.json` with DUO booster_pack | **114/114** | ✅ |
| New `PL!S-pb2-*` | 79 | ✅ |
| Reprints (bp2/bp3/bp5/pb1/sd1/PR SRL/SECL) | 35 | ✅ |
| Ability-bearing bases wired (EN + IR) | 41 | ✅ (many novel types stubbed) |
| Vanilla / energy (no skill) | E00–E15, 034, 035 | ✅ |

## Checklist

### Infra

- [x] Scrape JSON
- [x] Skills JP dump
- [x] Booster box `pb_sunshine_duo` in `booster.php`
- [x] Box art `assets/packs/boxes/pb_sunshine_duo.webp`
- [x] Pack art placeholder `assets/packs/pb_sunshine_duo-a.jpg` (local/gitignored)
- [x] Import → `cards.json`
- [x] EN translations + ability IR (`pl_s_pb2_abilities.py`)
- [x] Novel PHP module (`pl_s_pb2_effects.php`) — simple handlers + stubs
- [ ] Locales es/ko/zh/th/pt/fr (MT in progress)
- [ ] Validate + Hostinger deploy + VPS pull
- [ ] Deep novel handlers (see `docs/PBLS02_ABILITY_NOTES.md`)

### Reprints (ability reuse)

- [x] PL!S-bp2 / bp3 / bp5 / pb1 / sd1 / PR SRL-SECL rows in pool (abilities via existing Sunshine modules)
