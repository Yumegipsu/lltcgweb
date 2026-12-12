#!/usr/bin/env python3
"""Dump unique PBLS02 skill texts for ability authoring."""
from __future__ import annotations

import json
import re
from collections import OrderedDict
from pathlib import Path

CHIICHAN = Path(__file__).resolve().parents[1].parent / "Chiichan"


def newest_scrape() -> Path:
    files = sorted(CHIICHAN.glob("all_cards_pbls02_*.json"))
    if not files:
        raise SystemExit("No PBLS02 scrape JSON found")
    return files[-1]


def base_no(card_no: str) -> str:
    # PL!S-pb2-010-P+ / PL!S-pb2-E01-PE+ → keep E## or ###
    m = re.match(r"(PL!S-pb2-(?:E\d+|\d+))", card_no)
    return m.group(1) if m else "-".join(card_no.split("-")[:3])


def strip_html(src: str) -> str:
    if not src:
        return "(none)"
    out = re.sub(
        r'<img[^>]*\salt=["\']([^"\']*)["\'][^>]*>',
        lambda m: f"【{(m.group(1) or '').strip()}】",
        src,
        flags=re.I,
    )
    out = re.sub(r"<br\s*/?>", "\n", out, flags=re.I)
    out = re.sub(r"<[^>]+>", "", out)
    out = (
        out.replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&amp;", "&")
        .replace("&quot;", '"')
        .replace("&#039;", "'")
    )
    lines = [" ".join(line.split()) for line in out.splitlines()]
    return "\n".join(line for line in lines if line).strip() or "(none)"


def main() -> None:
    path = newest_scrape()
    data = json.loads(path.read_text(encoding="utf-8"))
    cards = data["cards"]
    out_lines = [
        f"# Source: {path.name}",
        f"# Total rows: {len(cards)}",
        f"# Expansion: {data.get('expansion_name')}",
        "",
    ]

    pb2: OrderedDict[str, dict] = OrderedDict()
    reprints = []
    for c in cards:
        no = c["card_number"]
        if "-pb2-" in no:
            b = base_no(no)
            if b not in pb2:
                pb2[b] = c
        else:
            reprints.append(c)

    out_lines.append(f"## New DUO bases ({len(pb2)})")
    out_lines.append("")
    for base, c in pb2.items():
        skill = strip_html(c.get("special_ability") or c.get("special_info") or "")
        out_lines.append(f"### {base} — {c['card_name']} [{c['card_type']}]")
        out_lines.append(
            f"cost={c.get('cost')} blade={c.get('blade_value')} score={c.get('score')} "
            f"rarity_sample={c.get('rarity')} subunit={c.get('participating_units')!r} "
            f"hearts={c.get('hearts')}"
        )
        out_lines.append("")
        out_lines.append(skill)
        out_lines.append("")
        out_lines.append("---")
        out_lines.append("")

    out_lines.append(f"## Reprints / SRL ({len(reprints)} rows)")
    for c in reprints:
        out_lines.append(f"- {c['card_number']} {c['card_name']}")

    out = Path(__file__).resolve().parents[1] / "docs" / "PBLS02_SKILLS_JP.md"
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text("\n".join(out_lines), encoding="utf-8")
    print(f"Wrote {out} ({len(pb2)} bases, {len(reprints)} reprints)")


if __name__ == "__main__":
    main()
