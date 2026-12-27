#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""配布ZIP（kappstore 同梱物）を作る。

  /usr/bin/python3 scripts/make_zip.py

**同梱の LICENSE と README は必ずこのプロジェクトのもの（php/LICENSE・php/README.md）を入れる。**
他製品からコピーしたまま末尾の注意書きが別製品になっていた前例がある（kgakudo）。
当社の公開先でだけ使う部分（計測・当社への案内・会社概要・関連記事）は php/kshika_ours.php に分けてあり、
ここには入れない。最後に中身を並べて、目でも確かめられるように出力する。
"""
from __future__ import annotations

import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TOP = "kurage-shika-navi"
OUT = ROOT / "outputs" / f"{TOP}.zip"

FILES = [
    (ROOT / "php" / "LICENSE", "LICENSE"),
    (ROOT / "php" / "README.md", "README.md"),
    (ROOT / "php" / "kshika.php", "kshika.php"),
    (ROOT / "php" / "kshika_data" / "kshika.sqlite", "kshika_data/kshika.sqlite"),
    (ROOT / "php" / "kshika_data" / ".htaccess", "kshika_data/.htaccess"),
    (ROOT / "outputs" / "kshika_1200x630.png", "images/ogp/kshika.png"),
    (ROOT / "php" / "images" / "kurage-mascot-cutout-300.webp", "images/kurage-mascot-cutout-300.webp"),
    (ROOT / "scripts" / "fetch.py", "scripts/fetch.py"),
    (ROOT / "scripts" / "build_db.py", "scripts/build_db.py"),
    (ROOT / "data" / "closed.json", "data/closed.json"),
]

# 別製品の名前と、当社の公開先だけで使うもの。テキストのファイルに1つでもあれば ZIP を作らない。
BAD = (
    # 別製品
    "kghome", "kkaigo", "khoudei", "kshuro", "khokan", "kgakudo", "kshuisho",
    "グループホーム", "訪問介護", "放課後等デイ", "就労継続支援", "土砂災害", "X-Direct", "exdirect",
    # 当社の公開先だけ（kshika_ours.php に分けたもの）
    "simpletrack", "partner-bar", "reseller", "ai-it-komon", "AI-IT顧問",
    "kappstore", "Kurage App Store", "vibeblog", "exb-about", "contact.php",
    # 社内の機械
    "192.168.",
)


def main() -> int:
    for src, _ in FILES:
        if not src.exists():
            print(f"! {src} が無い", file=sys.stderr)
            return 1
    ng = 0
    for src, dst in FILES:
        if src.suffix in (".md", ".py", ".php", ".htaccess") or src.name in ("LICENSE", ".htaccess"):
            text = src.read_text(encoding="utf-8", errors="replace")
            hit = [w for w in BAD if w in text]
            if hit:
                print(f"! {dst} に入れてはいけない語: {hit}", file=sys.stderr)
                ng += 1
    if ng:
        return 1
    OUT.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(OUT, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for src, dst in FILES:
            z.write(src, f"{TOP}/{dst}")
    with zipfile.ZipFile(OUT) as z:
        for i in z.infolist():
            print(f"  {i.file_size:>11,}  {i.filename}")
    print(f"→ {OUT} ({OUT.stat().st_size/1048576:.1f}MB)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
