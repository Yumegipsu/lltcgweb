#!/usr/bin/env python3
"""One-shot: finish PL!HS-PR-044-PR / 047-PR after official API import."""
from __future__ import annotations

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CARDS = ROOT / "cards.json"

EN = (
    "[Always] As long as a Member with cost 13 or higher is on your Stage, "
    "this Member's printed <blade> count becomes 3."
)


def main() -> None:
    data = json.loads(CARDS.read_text(encoding="utf-8"))
    for c in data["cards"]:
        no = c.get("card_no")
        if no == "PL!HS-PR-044-PR":
            c["text"] = EN
            c["text_jp"] = (
                "[常時] 自分のステージにコスト13以上のメンバーがいるかぎり、"
                "このメンバーが元々持つブレードの数は3つになる。"
            )
            c["text_es"] = (
                "[Siempre] Mientras haya un Miembro de coste 13 o más en tu Escenario, "
                "el número de <blade> impresos de este Miembro pasa a ser 3."
            )
            c["text_ko"] = (
                "[상시] 자신의 스테이지에 코스트 13 이상인 멤버가 있는 한, "
                "이 멤버가 원래 가진 <blade>의 수는 3개가 된다."
            )
            c["text_zh"] = (
                "[常时] 只要你的舞台上有费用13以上的成员，"
                "该成员原本持有的<blade>数量变为3。"
            )
            c["text_th"] = (
                "[เสมอ] ตราบใดที่มีสมาชิกต้นทุน 13 ขึ้นไปบนเวทีของคุณ "
                "จำนวน <blade> ที่พิมพ์ไว้ของสมาชิกคนนี้จะกลายเป็น 3"
            )
            c["text_fr"] = (
                "[Toujours] Tant qu'un Membre de coût 13 ou plus est sur votre Scène, "
                "le nombre de <blade> imprimés de ce Membre devient 3."
            )
            c["text_pt"] = (
                "[Sempre] Enquanto houver um Membro de custo 13 ou mais no seu Palco, "
                "a quantidade de <blade> impressos deste Membro passa a ser 3."
            )
            c["abilities"] = [
                {
                    "trigger": "continuous",
                    "type": "set_printed_blade_if_stage_min_cost",
                    "min_cost": 13,
                    "blade": 3,
                }
            ]
        elif no == "PL!HS-PR-047-PR":
            c.setdefault("text", "")
            c.setdefault("text_jp", "")
    CARDS.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print("patched PL!HS-PR-044-PR and PL!HS-PR-047-PR")


if __name__ == "__main__":
    main()
