# -*- coding: utf-8 -*-
"""Insert Season 3 feedback news post at the top of news.json."""
from __future__ import annotations

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NEWS = ROOT / "news.json"

GH = "https://github.com/Yumegipsu/lltcgweb/issues"

POST = {
    "id": "2026-12-season-3",
    "date": "2026-12-04",
    "publishedAt": "2026-12-04T23:50:00Z",
    "banner": "news/loveca-season-3-2026.webp",
    "bannerStyle": "full",
    "title": {
        "en": "Welcome to 2026 Season 3!",
        "ja": "2026シーズン3へようこそ！",
        "es": "¡Bienvenidos a la Temporada 3 de 2026!",
        "ko": "2026 시즌 3에 오신 것을 환영합니다!",
        "zh": "欢迎来到 2026 第 3 赛季！",
        "th": "ยินดีต้อนรับสู่ซีซัน 3 ปี 2026!",
        "pt": "Bem-vindos à Temporada 3 de 2026!",
        "fr": "Bienvenue dans la Saison 3 de 2026 !",
    },
    "body": {
        "en": (
            "Welcome to the final season of 2026! This update is coming a few days late due to unforeseen "
            "circumstances (my SSD died), I hope you've enjoyed the new season so far. Here are the updates "
            "based on season 2 feedback:\n\n"
            "**From your Season 2 feedback**\n"
            "- **Mobile match play:** hold the Board button to peek zones while prompts are open, long-press a "
            "hand card to read its text, and large hands (7+) are easier to read on phones\n"
            "- **Deck Builder on mobile:** overlapping buttons and accidentally removing cards while scrolling "
            "are fixed\n"
            "- **Deck Builder tools:** filter by cost and by Member / Live, search by individual idol, and view "
            "deck composition charts inside the builder (you can hide them)\n"
            "- **Soft-reset gifts:** when a new season soft-resets you into a lower rank, you still receive the "
            "rank-up gifts for ranks you skipped on the way back up\n"
            "- **Rematch season points:** farming the same opponent now only dampens **consecutive wins** — if "
            "you break their streak, you get full points again, and a win streak never drops all the way to +0\n"
            "- **Quiet queues:** after waiting a while in Ranked you can play CPU for missions with no Elo change; "
            "monthly missions no longer require a tournament; CPU can use custom decks, not only starters\n"
            "- **Season titles:** Season 1 titles now say **2026 Season 1**, matching Season 2's naming\n"
            "- **Card & filter fixes:** crossover Members show under every group they belong to, and several "
            "ability bugs (including Kinako's activated effect and 17c Ginko copying On Enter without re-paying "
            "the cost) are patched\n\n"
            "Lastly, while all feedback has been useful and appreciated, it should be noted that the season "
            "feedback forms are specifically for season feedback, not general bug reports. For reporting bugs, "
            f"please create an issue on the project's ([GitHub page]({GH})). To make this easier, a button linking "
            "to GitHub has been added to the homepage beside the Discord button. You can create a **New Issue** "
            "there (making an account is required) and then include as much relevant data as possible for "
            "troubleshooting — information, screenshots, and saved replay files. Thank you for playing!"
        ),
        "ja": (
            "2026年最後のシーズンへようこそ！想定外の出来事（SSDが壊れてしまいました）で更新が数日遅れてしまいましたが、"
            "新シーズンを楽しんでいただけていれば嬉しいです。シーズン2のフィードバックを反映した更新はこちらです：\n\n"
            "**シーズン2のフィードバックから**\n"
            "- **モバイル対戦：** プロンプト表示中でもボードボタンを長押ししてゾーンを確認でき、手札を長押しするとテキストを読めます。"
            "手札が多い（7枚以上）ときもスマホで見やすくなりました\n"
            "- **モバイルのデッキビルダー：** ボタンの重なりや、スクロール中にカードが消えてしまう不具合を修正しました\n"
            "- **デッキビルダーの機能：** コストやメンバー／ライブで絞り込み、アイドル名で検索でき、ビルダー内でデッキ構成グラフを表示"
            "できます（非表示にもできます）\n"
            "- **ソフトリセットの贈り物：** 新シーズンのソフトリセットで低いランクに戻っても、戻る途中で飛ばしたランクの"
            "ランクアップ報酬はそのまま受け取れます\n"
            "- **リマッチのシーズンポイント：** 同じ相手への連勝だけが減衰します。連勝を止めればフルポイントに戻り、"
            "減衰しても+0にはなりません\n"
            "- **マッチ待ちが長いとき：** ランク待ちが続くと、Eloの変動なしでミッション用のCPU戦を選べます。"
            "マンスリーミッションに大会は不要になり、CPUはスターター以外のカスタムデッキも使えます\n"
            "- **シーズンドタイトル：** シーズン1の称号が **2026 Season 1** と表示され、シーズン2と同じ表記になりました\n"
            "- **カード／フィルター修正：** 複数グループのメンバーが所属するすべてのグループで表示され、"
            "きなこの起動効果や17コスト銀子の登場時コピー（コスト再支払いなし）など、いくつかの能力バグを修正しました\n\n"
            "最後に、いただいたフィードバックはすべて役立ち感謝していますが、シーズンフィードバックフォームは"
            "シーズンに関する意見専用であり、一般的なバグ報告用ではありません。バグを報告する場合は、"
            f"プロジェクトの（[GitHubページ]({GH})）でIssueを作成してください。ホームページのDiscordボタンの横に"
            "GitHubへ飛ぶボタンも追加しました。そこで **New Issue** を作成し（アカウントが必要です）、"
            "情報・スクリーンショット・保存したリプレイなど、調査に役立つデータをできるだけ付けてください。"
            "プレイしてくださりありがとうございます！"
        ),
        "es": (
            "¡Bienvenidos a la última temporada de 2026! Esta actualización llega unos días tarde por imprevistos "
            "(se me murió el SSD); espero que hayáis disfrutado la nueva temporada hasta ahora. Estos son los "
            "cambios basados en las opiniones de la Temporada 2:\n\n"
            "**A partir de vuestras opiniones de la Temporada 2**\n"
            "- **Partidas en móvil:** mantén pulsado el botón Tablero para mirar zonas con prompts abiertos, "
            "mantén pulsada una carta de la mano para leer su texto, y las manos grandes (7+) se leen mejor en el teléfono\n"
            "- **Constructor de mazos en móvil:** se corrigieron botones superpuestos y quitar cartas por accidente al desplazarte\n"
            "- **Herramientas del constructor:** filtra por coste y por Miembro / Live, busca por ídolo y mira "
            "gráficos de composición dentro del constructor (puedes ocultarlos)\n"
            "- **Regalos del soft-reset:** si la nueva temporada te baja de rango, sigues recibiendo los regalos "
            "de subida de rango de los rangos que te saltaste al volver a subir\n"
            "- **Puntos de temporada en revanchas:** solo se reduce una **racha de victorias** contra el mismo rival; "
            "si rompes su racha recuperas los puntos completos, y nunca llega a +0\n"
            "- **Colas tranquilas:** tras esperar un rato en Clasificatoria puedes jugar vs CPU para misiones sin Elo; "
            "las misiones mensuales ya no exigen un torneo; la CPU puede usar mazos personalizados, no solo starters\n"
            "- **Títulos de temporada:** los títulos de la Temporada 1 ahora dicen **2026 Season 1**, como la Temporada 2\n"
            "- **Cartas y filtros:** los Miembros crossover aparecen en cada grupo al que pertenecen, y se han "
            "corregido varios bugs de habilidades (incluido el efecto activado de Kinako y 17c Ginko al copiar "
            "Al entrar sin volver a pagar el coste)\n\n"
            "Por último, aunque todo el feedback ha sido útil y se agradece, los formularios de opiniones de temporada "
            "son solo para feedback de temporada, no para reportes generales de bugs. Para reportar bugs, crea un issue "
            f"en la ([página de GitHub]({GH})) del proyecto. Para facilitarlo, se ha añadido un botón a GitHub en la "
            "página de inicio junto al de Discord. Puedes crear un **New Issue** allí (hace falta una cuenta) e incluir "
            "toda la información posible: datos, capturas y archivos de replay guardados. ¡Gracias por jugar!"
        ),
        "ko": (
            "2026년 마지막 시즌에 오신 것을 환영합니다! 예상치 못한 일(SSD가 고장 났습니다) 때문에 업데이트가 며칠 늦어졌어요. "
            "새 시즌을 지금까지 즐기고 계셨길 바랍니다. 시즌 2 피드백을 반영한 업데이트는 다음과 같아요:\n\n"
            "**시즌 2 피드백 반영**\n"
            "- **모바일 대전:** 프롬프트가 떠 있어도 Board 버튼을 길게 눌러 존을 볼 수 있고, 손패를 길게 누르면 텍스트를 읽을 수 있어요. "
            "손패가 많을 때(7장 이상)도 폰에서 더 잘 보여요\n"
            "- **모바일 덱 빌더:** 버튼이 겹치거나 스크롤하다 카드가 지워지던 문제를 고쳤어요\n"
            "- **덱 빌더 도구:** 코스트·멤버/라이브로 필터하고, 아이돌별로 검색하며, 빌더 안에서 덱 구성 차트를 볼 수 있어요(숨길 수도 있어요)\n"
            "- **소프트 리셋 선물:** 새 시즌 소프트 리셋으로 낮은 랭크가 되어도, 다시 올라갈 때 건너뛴 랭크의 랭크업 선물은 그대로 받아요\n"
            "- **리매치 시즌 포인트:** 같은 상대에게 **연승**할 때만 포인트가 줄어들어요. 연승을 끊으면 다시 풀 포인트를 받고, "
            "+0까지는 내려가지 않아요\n"
            "- **대기열이 길 때:** 랭크 대기가 길어지면 Elo 변동 없이 미션용 CPU전을 할 수 있어요. 월간 미션에 대회가 필요 없고, "
            "CPU는 스타터뿐 아니라 커스텀 덱도 쓸 수 있어요\n"
            "- **시즌 타이틀:** 시즌 1 타이틀이 **2026 Season 1**로 표기되어 시즌 2와 맞춰졌어요\n"
            "- **카드·필터 수정:** 여러 그룹에 속한 멤버가 해당 그룹마다 보이고, 키나코 발동 효과·17코스트 긴코의 등장 시 복사"
            "(비용 재지불 없음) 등 여러 능력 버그를 고쳤어요\n\n"
            "마지막으로, 모든 피드백에 감사드리지만 시즌 피드백 양식은 시즌에 대한 의견용이며 일반 버그 제보용이 아닙니다. "
            f"버그를 제보하려면 프로젝트 ([GitHub 페이지]({GH}))에서 이슈를 만들어 주세요. 홈페이지 Discord 버튼 옆에 "
            "GitHub 버튼도 추가했어요. 거기서 **New Issue**를 만들고(계정 필요) 정보, 스크린샷, 저장한 리플레이 등 "
            "조사에 도움이 되는 자료를 최대한 넣어 주세요. 플레이해 주셔서 감사합니다!"
        ),
        "zh": (
            "欢迎来到 2026 年的最后一个赛季！由于意外情况（我的 SSD 坏了），这次更新晚了几天，希望你们已经玩得开心。"
            "以下是根据第 2 赛季反馈所做的更新：\n\n"
            "**来自第 2 赛季反馈**\n"
            "- **手机对局：** 提示打开时仍可长按棋盘按钮查看区域，长按手牌可读技能文本，手牌较多（7 张以上）时在手机上更易阅读\n"
            "- **手机牌组构筑：** 修复了按钮重叠，以及滑动时误删卡牌的问题\n"
            "- **构筑工具：** 可按费用、成员/舞台过滤，按偶像搜索，并在构筑器内查看牌组构成图表（可隐藏）\n"
            "- **软重置礼物：** 新赛季软重置把你降到更低段位时，回升过程中跳过的段位升段礼物仍会发放\n"
            "- **重赛赛季分：** 仅对同一对手的**连胜**衰减；打断对方连胜后恢复满分，且不会衰减到 +0\n"
            "- **排队较久时：** 排位等待一段时间后可打 CPU 做任务且不影响 Elo；月度任务不再要求锦标赛；"
            "CPU 可使用自制牌组，不只是新手牌组\n"
            "- **赛季称号：** 第 1 赛季称号现显示为 **2026 Season 1**，与第 2 赛季命名一致\n"
            "- **卡牌与筛选修复：** 跨组合成员会出现在所属的每个组合筛选下；并修复了若干技能问题"
            "（包括绮南子的启动效果，以及 17c 银子复制登场效果时不再重复支付费用）\n\n"
            "最后，虽然所有反馈都很有价值、非常感谢，但请注意赛季反馈表单仅用于赛季相关意见，而不是一般的 bug 报告。"
            f"若要报告 bug，请在项目的（[GitHub 页面]({GH})）创建 Issue。为方便起见，主页 Discord 按钮旁已新增 GitHub 按钮。"
            "你可以在那里创建 **New Issue**（需要账号），并尽量附上排查所需的信息、截图与已保存的回放文件。"
            "感谢游玩！"
        ),
        "th": (
            "ยินดีต้อนรับสู่ซีซันสุดท้ายของปี 2026! อัปเดตนี้มาช้าไปสองสามวันเพราะเหตุการณ์ไม่คาดคิด (SSD ของผมเสีย) "
            "หวังว่าคุณสนุกกับซีซันใหม่จนถึงตอนนี้ นี่คืออัปเดตจากความคิดเห็นของซีซัน 2:\n\n"
            "**จากความคิดเห็นซีซัน 2**\n"
            "- **เล่นบนมือถือ:** กดค้างปุ่ม Board เพื่อดูโซนขณะมีพรอมต์ กดค้างการ์ดในมือเพื่ออ่านข้อความ "
            "และมือที่มีการ์ดเยอะ (7+) อ่านง่ายขึ้นบนโทรศัพท์\n"
            "- **ตัวสร้างเด็คบนมือถือ:** แก้ปุ่มทับกันและปัญหาลบการ์ดโดยไม่ตั้งใจตอนเลื่อน\n"
            "- **เครื่องมือสร้างเด็ค:** กรองตามต้นทุนและสมาชิก/ไลฟ์ ค้นหาตามไอดอล และดูกราฟองค์ประกอบเด็คในตัวสร้าง "
            "(ซ่อนได้)\n"
            "- **ของขวัญ soft-reset:** เมื่อซีซันใหม่ soft-reset ให้คุณลงแรงก์ต่ำลง คุณยังได้ของขวัญเลื่อนแรงก์ของแรงก์ที่ข้ามไปตอนไต่กลับขึ้น\n"
            "- **แต้มซีซันตอนรีแมตช์:** ลดเฉพาะ**ชนะติดต่อกัน**กับคู่เดิม — ถ้าตัดสตรีคของเขาได้จะได้แต้มเต็มอีกครั้ง "
            "และไม่ลดจนเป็น +0\n"
            "- **คิวเงียบ:** รอแรงก์นานแล้วสามารถเล่น CPU เพื่อภารกิจโดยไม่กระทบ Elo; "
            "ภารกิจรายเดือนไม่ต้องมีทัวร์นาเมนต์แล้ว; CPU ใช้เด็คกำหนดเองได้ ไม่ใช่แค่สตาร์ทเตอร์\n"
            "- **ฉายาซีซัน:** ฉายาซีซัน 1 แสดงเป็น **2026 Season 1** ให้สอดคล้องกับซีซัน 2\n"
            "- **แก้การ์ดและตัวกรอง:** สมาชิกข้ามกลุ่มโชว์ในทุกกลุ่มที่เป็นสมาชิก และแก้บั๊กสกิลหลายจุด "
            "(รวมเอฟเฟกต์เปิดใช้ของคินาโกะ และ 17c กิงโกะคัดลอกตอนเข้าโดยไม่จ่ายต้นทุนซ้ำ)\n\n"
            "สุดท้าย แม้ความคิดเห็นทั้งหมดจะมีประโยชน์และขอบคุณมาก แต่แบบฟอร์มความคิดเห็นประจำซีซันมีไว้สำหรับความคิดเห็นเรื่องซีซันเท่านั้น "
            f"ไม่ใช่รายงานบั๊กทั่วไป หากจะรายงานบั๊ก กรุณาสร้าง Issue บน ([หน้า GitHub]({GH})) ของโปรเจกต์ "
            "เพื่อความสะดวก ปุ่มลิงก์ไป GitHub ถูกเพิ่มไว้ที่หน้าแรกข้างปุ่ม Discord คุณสามารถสร้าง **New Issue** ได้ที่นั่น "
            "(ต้องมีบัญชี) แล้วแนบข้อมูลที่เกี่ยวข้องให้มากที่สุด เช่น รายละเอียด ภาพหน้าจอ และไฟล์รีเพลย์ที่บันทึกไว้ "
            "ขอบคุณที่เล่น!"
        ),
        "pt": (
            "Bem-vindos à última temporada de 2026! Esta atualização vem alguns dias atrasada por imprevistos "
            "(meu SSD morreu); espero que estejam gostando da nova temporada até agora. Aqui estão as atualizações "
            "com base no feedback da Temporada 2:\n\n"
            "**A partir do feedback da Temporada 2**\n"
            "- **Partidas no celular:** segure o botão Board para espiar zonas com prompts abertos, pressione e "
            "segure uma carta da mão para ler o texto, e mãos grandes (7+) ficam mais legíveis no telefone\n"
            "- **Montador de decks no celular:** corrigidos botões sobrepostos e remoção acidental de cartas ao rolar\n"
            "- **Ferramentas do montador:** filtre por custo e por Membro / Live, busque por idol e veja gráficos "
            "de composição dentro do montador (você pode ocultá-los)\n"
            "- **Presentes do soft-reset:** quando a nova temporada te coloca num rank menor, você ainda recebe os "
            "presentes de rank-up dos ranks que pulou no caminho de volta\n"
            "- **Pontos de temporada em revanche:** só uma **sequência de vitórias** contra o mesmo oponente é "
            "reduzida — se você quebrar a sequência dele, volta a ganhar pontos cheios, e nunca cai até +0\n"
            "- **Filas tranquilas:** depois de esperar um pouco no Ranqueado, você pode jogar CPU para missões sem Elo; "
            "missões mensais não exigem mais torneio; a CPU pode usar decks personalizados, não só starters\n"
            "- **Títulos de temporada:** os títulos da Temporada 1 agora dizem **2026 Season 1**, como a Temporada 2\n"
            "- **Cartas e filtros:** Membros crossover aparecem em cada grupo a que pertencem, e vários bugs de "
            "habilidade foram corrigidos (incluindo o efeito ativado da Kinako e a 17c Ginko copiando Ao Entrar "
            "sem pagar o custo de novo)\n\n"
            "Por fim, embora todo o feedback tenha sido útil e apreciado, os formulários de feedback de temporada "
            "são só para feedback de temporada, não para relatos gerais de bugs. Para reportar bugs, crie uma issue "
            f"na ([página do GitHub]({GH})) do projeto. Para facilitar, um botão para o GitHub foi adicionado à "
            "página inicial ao lado do Discord. Você pode criar um **New Issue** lá (é preciso ter uma conta) e "
            "incluir o máximo de dados úteis: informações, capturas de tela e arquivos de replay salvos. Obrigado por jogar!"
        ),
        "fr": (
            "Bienvenue dans la dernière saison de 2026 ! Cette mise à jour arrive avec quelques jours de retard à cause "
            "d'imprévus (mon SSD est mort) ; j'espère que vous avez apprécié la nouvelle saison jusqu'ici. Voici les "
            "mises à jour basées sur les retours de la Saison 2 :\n\n"
            "**Issu de vos retours de la Saison 2**\n"
            "- **Parties sur mobile :** maintenez le bouton Board pour regarder les zones pendant les invites, "
            "appuyez longuement sur une carte en main pour lire son texte, et les grandes mains (7+) sont plus lisibles "
            "sur téléphone\n"
            "- **Constructeur de decks sur mobile :** boutons qui se chevauchaient et suppression accidentelle de cartes "
            "en faisant défiler sont corrigés\n"
            "- **Outils du constructeur :** filtrez par coût et par Membre / Live, cherchez par idol, et voyez les "
            "graphiques de composition dans le constructeur (vous pouvez les masquer)\n"
            "- **Cadeaux du soft-reset :** quand la nouvelle saison vous replace à un rang plus bas, vous recevez "
            "toujours les cadeaux de montée de rang pour les rangs sautés en remontant\n"
            "- **Points de saison en revanche :** seule une **série de victoires** contre le même adversaire est "
            "réduite — si vous cassez sa série, vous retrouvez les points complets, et cela ne tombe jamais à +0\n"
            "- **Files calmes :** après avoir attendu un moment en Classé, vous pouvez jouer contre le CPU pour les "
            "missions sans Elo ; les missions mensuelles n'exigent plus de tournoi ; le CPU peut utiliser des decks "
            "personnalisés, pas seulement les starters\n"
            "- **Titres de saison :** les titres de la Saison 1 affichent désormais **2026 Season 1**, comme la Saison 2\n"
            "- **Cartes et filtres :** les Membres crossover apparaissent dans chaque groupe auquel ils appartiennent, "
            "et plusieurs bugs de capacités sont corrigés (dont l'effet activé de Kinako et 17c Ginko qui copie "
            "À l'entrée sans repayer le coût)\n\n"
            "Enfin, même si tous les retours ont été utiles et appréciés, les formulaires de retours de saison sont "
            "spécifiquement pour les retours de saison, pas pour les signalements de bugs généraux. Pour signaler un bug, "
            f"créez une issue sur la ([page GitHub]({GH})) du projet. Pour faciliter, un bouton vers GitHub a été "
            "ajouté à la page d'accueil à côté de Discord. Vous pouvez y créer un **New Issue** (un compte est requis) "
            "et inclure autant de données utiles que possible : informations, captures d'écran et fichiers de replay "
            "enregistrés. Merci de jouer !"
        ),
    },
}


def main() -> None:
    data = json.loads(NEWS.read_text(encoding="utf-8"))
    posts = data.get("posts") or []
    posts = [p for p in posts if p.get("id") != POST["id"]]
    data["posts"] = [POST] + posts
    NEWS.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print("inserted", POST["id"], "posts=", len(data["posts"]))


if __name__ == "__main__":
    main()
