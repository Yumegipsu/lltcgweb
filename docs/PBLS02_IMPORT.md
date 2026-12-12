# PBLS02 — Premium Booster Sunshine!! DUO

Official expansion code: **PBLS02**  
JP product name: `プレミアムブースター ラブライブ！サンシャイン!! DUO`  
EN product name: **Premium Booster Sunshine!! DUO**  
Booster box id: **`pb_sunshine_duo`** · kind: **`pb_duo`**

Card list: https://llofficial-cardgame.com/cardlist/searchresults/?expansion=PBLS02  
Product: https://llofficial-cardgame.com/products/pbls_duo/  
JSON API: `https://llofficial-cardgame.com/manage/card-list-user/list?expansion=PBLS02` (**114** cards)

## Card prefixes

| Prefix | Role |
|--------|------|
| `PL!S-pb2-*` | New DUO cards (members, lives, energy, parallels) |
| `PL!S-bp2/3/5-*`, `PL!S-pb1-*`, `PL!S-sd1-*`, `PL!S-PR-*` | SRL / SECL reprints |

Image folder: **`PBLS02/`** on official CDN. Box art: `LLC_-PB08_box_image.png`.

## Tooling

```bash
python tools/scrape_expansion_v2.py PBLS02
python tools/dump_pbls02_skills.py
python tools/import_pbll02_from_scrape.py --expansion PBLS02
# abilities: pl_s_pb2_abilities.py → abilities_for_pl_s_pb2()
```

Reprints reuse existing Sunshine handlers (`abilities_for_s_bp2` / `s_bp3` / `s_bp5` / `s_pb1` / `s_sd1` / `s_pr`).

## Booster

Same DUO structure as `pb_muse_duo` / `pb_superstar_duo`: 3 cards × 20 packs, kind `pb_duo`.  
Excluded from gacha (`booster_pack` contains `プレミアムブースター`).

Assets:

- `assets/packs/boxes/pb_sunshine_duo.webp`
- `assets/packs/pb_sunshine_duo-a.jpg` (pack art placeholder until official pack wrapper ships)

## Deploy

Hostinger `tcg/...` paths + VPS pull when engine/`cards.json` abilities change.
