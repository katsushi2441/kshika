#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""厚生労働省「医療情報ネットのオープンデータ」から、歯科診療所の2票を落とす。

  /usr/bin/python3 scripts/fetch.py            # いちばん新しい時点だけ
  /usr/bin/python3 scripts/fetch.py --all      # ページに載っている全時点
  /usr/bin/python3 scripts/fetch.py --tp 20251201

置き場所: /mnt/data/kshika/raw/<時点 YYYYMMDD>/（配布 ZIP を展開した形では data/raw/<時点>/。KSHIKA_RAW_DIR で変えられる）
  03-1_dental_facility_info_<時点>.zip      … 歯科診療所（施設票）
  03-2_dental_speciality_hours_<時点>.zip   … 歯科診療所（診療科・診療時間票）
  terms.txt                                  … 取得日・URL・利用規約（PDL1.0）の記録

ファイル名は時点で付け方が違う（2026-06-01 は `.csv.zip`、それより前は `.zip`）。
推測で URL を組み立てず、配布ページのリンクを読んで決める。
利用規約は公共データ利用規約（第1.0版）（PDL1.0・CC BY 4.0 と互換）。
"""
from __future__ import annotations

import datetime as dt
import os
import re
import sys
import urllib.request
from pathlib import Path

PAGE = "https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/kenkou_iryou/iryou/newpage_43373.html"
BASE = "https://www.mhlw.go.jp"
_ROOT = Path(__file__).resolve().parent.parent
# 配布 ZIP を展開した形（php/ が無い）では、置いた場所の data/raw に落とす
RAW = Path(os.environ.get("KSHIKA_RAW_DIR", str(_ROOT / "data" / "raw") if not (_ROOT / "php").is_dir() else "/mnt/data/kshika/raw"))
UA = {"User-Agent": "Mozilla/5.0 (kshika fetch)"}
PAT = re.compile(r'href="(/content/[^"]*?(03-[12]_dental_[a-z_]+?)_(\d{8})(?:\.csv)?\.zip)"')


def get(url: str) -> bytes:
    with urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=300) as r:
        return r.read()


def main() -> int:
    page = get(PAGE).decode("utf-8", "replace")
    links: dict[str, list[tuple[str, str]]] = {}
    for href, stem, tp in PAT.findall(page):
        links.setdefault(tp, []).append((href, stem))
    if not links:
        print("配布ページに歯科診療所のリンクが見つからない（ページの作りが変わった？）", file=sys.stderr)
        return 2
    tps = sorted(links)
    if "--all" in sys.argv:
        want = tps
    elif "--tp" in sys.argv:
        want = [sys.argv[sys.argv.index("--tp") + 1]]
    else:
        want = [tps[-1]]
    print("配布ページの時点:", ", ".join(tps))
    for tp in want:
        if tp not in links:
            print(f"  ! {tp} は配布ページに無い", file=sys.stderr)
            continue
        d = RAW / tp
        d.mkdir(parents=True, exist_ok=True)
        for href, stem in sorted(set(links[tp])):
            out = d / f"{stem}_{tp}.zip"
            if out.exists() and out.stat().st_size > 0:
                print(f"  済み {out} ({out.stat().st_size/1048576:.1f}MB)")
                continue
            body = get(BASE + href)
            if body[:2] != b"PK":
                print(f"  ! ZIP ではない: {BASE + href}", file=sys.stderr)
                return 3
            out.write_bytes(body)
            print(f"  {out} ({len(body)/1048576:.1f}MB)  ← {BASE + href}")
        (d / "terms.txt").write_text(
            f"取得日: {dt.date.today().isoformat()}\n"
            f"配布ページ: {PAGE}\n"
            "提供: 厚生労働省「医療情報ネットのオープンデータ」\n"
            "利用規約: 公共データ利用規約（第1.0版）（PDL1.0）"
            " https://www.digital.go.jp/resources/open_data/public_data_license_v1.0\n"
            "  CC BY 4.0 と互換。出典の記載・加工した旨と主体の記載が条件。\n"
            "  加工した情報を国が作成した未加工のものであるかのように公表しない。\n"
            "留意事項（配布ページ）: CSV は UTF-8-BOM。データ内の改行は「（改行）」に置換済み。\n",
            encoding="utf-8")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
