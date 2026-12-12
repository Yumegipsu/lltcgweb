#!/usr/bin/env python3
"""Fill PBLS02 English skill bodies into es/ko/zh/th/pt/fr via MyMemory (same pattern as PBLL02)."""
from __future__ import annotations

import json
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
sys.path.insert(0, str(ROOT / "tools"))

from fill_pbll02_locale_texts import (  # type: ignore
    MM_LANG,
    is_english_skill,
    looks_like_en,
    mt,
    protect_brackets,
    restore_brackets,
)

PACK = "プレミアムブースター ラブライブ！サンシャイン!! DUO"
CARDS = ROOT / "cards.json"
CACHE = ROOT / "locales" / "pbls02_mt_cache.json"


def main() -> int:
    data = json.loads(CARDS.read_text(encoding="utf-8"))
    cache: dict[str, str] = {}
    if CACHE.is_file():
        raw = json.loads(CACHE.read_text(encoding="utf-8"))
        cache = {k: v for k, v in raw.items() if v and not looks_like_en(v)}

    unique_en: dict[str, list[dict]] = {}
    for card in data["cards"]:
        if card.get("booster_pack") != PACK:
            continue
        # Normalize fullwidth ampersand in display names
        for key in ("name_en", "name"):
            if key in card and isinstance(card[key], str):
                card[key] = card[key].replace("＆", "&").replace(" ＆ ", " & ")
        en = (card.get("text") or "").strip()
        if not is_english_skill(en):
            continue
        unique_en.setdefault(en, []).append(card)

    print(f"unique EN skill strings: {len(unique_en)}", flush=True)
    filled = {k: 0 for k in MM_LANG}
    for i, (en, cards) in enumerate(unique_en.items(), 1):
        body, toks = protect_brackets(en)
        for field, (lang, localize) in MM_LANG.items():
            need = any(
                looks_like_en(c.get(field) or "") or not (c.get(field) or "").strip()
                for c in cards
            )
            if not need:
                continue
            force = any(looks_like_en(c.get(field) or "") for c in cards)
            translated = mt(body, lang, cache, force=force)
            loc = localize(restore_brackets(translated, toks))
            for c in cards:
                c[field] = loc
                filled[field] += 1
        if i % 3 == 0:
            print(f"  … {i}/{len(unique_en)} cache={len(cache)}", flush=True)
            CACHE.write_text(json.dumps(cache, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
            CARDS.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    CACHE.write_text(json.dumps(cache, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    CARDS.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print("updated", filled, "cache", len(cache), flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
