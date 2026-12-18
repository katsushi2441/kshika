#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""kshika を heteml（kurage.exbridge.jp）へ上げる。kghome の deploy.py と同じ型。

  /usr/bin/python3 scripts/deploy.py           # 全部
  /usr/bin/python3 scripts/deploy.py --php     # PHP だけ（SQLite を送らない）
  /usr/bin/python3 scripts/deploy.py --extra <ローカル>:<リモート>   # ついでに1本送る

**FTP は1接続にまとめる。** 短時間に接続を重ねると、うちのIPが全ポートで
15〜20分遮断される（[[reference_heteml_ftp_block]]）。確認は HTTPS で行う。

置き場所:
  /web/kurage_exbridge_jp/kshika.php
  /web/kurage_exbridge_jp/kshika_ours.php            … 当社の公開先だけの計測・案内（配布 ZIP には入れない）
  /web/kurage_exbridge_jp/kshika_data/kshika.sqlite … .htaccess で直読み禁止
  /web/kurage_exbridge_jp/kshika_data/.htaccess
  /web/kurage_exbridge_jp/images/ogp/kshika.png     … OGP（kshika_data 配下は拒否なので別の場所）

ヘッダーのマスコット（/images/kurage-mascot-cutout-300.webp）は kurage.exbridge.jp に置いてあるものを使う（送らない）。
kurage.exbridge.jp のルートの .htaccess は既に PHP 8 を指定している（kghome と同じ階層）。
"""
import ftplib
import os
import sys
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BASE = "https://kurage.exbridge.jp"
REMOTE = "/web/kurage_exbridge_jp"
PHP_ONLY = "--php" in sys.argv
EXTRA = []
if "--extra" in sys.argv:
    for spec in sys.argv[sys.argv.index("--extra") + 1:]:
        if spec.startswith("--"):
            break
        local, remote = spec.split(":", 1)
        EXTRA.append((local, remote if remote.startswith("/") else f"{REMOTE}/{remote}"))

# kshika_ours.php（当社の公開先だけの計測・案内）を本体より先に置く。配布 ZIP には入れない
FILES = [(f"{ROOT}/php/kshika_ours.php", f"{REMOTE}/kshika_ours.php"),
         (f"{ROOT}/php/kshika.php", f"{REMOTE}/kshika.php"),
         (f"{ROOT}/php/kshika_data/.htaccess", f"{REMOTE}/kshika_data/.htaccess"),
         (f"{ROOT}/outputs/kshika_1200x630.png", f"{REMOTE}/images/ogp/kshika.png")]
if not PHP_ONLY:
    FILES.insert(2, (f"{ROOT}/php/kshika_data/kshika.sqlite", f"{REMOTE}/kshika_data/kshika.sqlite"))
FILES += EXTRA


def env():
    for line in open("/home/kojima/work/aixec/.env", encoding="utf-8"):
        if "=" in line and not line.startswith("#"):
            k, v = line.rstrip("\n").split("=", 1)
            os.environ.setdefault(k, v.strip().strip('"').strip("'"))


def main() -> int:
    for local, _ in FILES:
        if not os.path.exists(local):
            print(f"! 無い: {local}", file=sys.stderr)
            return 2
    env()
    f = ftplib.FTP(os.environ["FTP_HOST"], timeout=600)
    f.login(os.environ["FTP_USER"], os.environ["FTP_PASS"])
    for local, remote in FILES:
        d = os.path.dirname(remote)
        try:
            f.cwd(d)
        except ftplib.error_perm:
            f.mkd(d)
            f.cwd(d)
        size = os.path.getsize(local)
        with open(local, "rb") as fh:
            f.storbinary("STOR " + os.path.basename(remote), fh, blocksize=1 << 18)
        print(f"  {remote}  {size/1024:.0f}KB")
    f.quit()

    # 確認は HTTPS（FTP を再接続しない）。200 だけでなく本文の先頭も見る
    for path in ("/kshika.php/", "/kshika.php/about", "/kshika.php/pref/%E6%9D%B1%E4%BA%AC%E9%83%BD",
                 "/kshika.php/sitemap.xml", "/kshika.php/robots.txt", "/images/ogp/kshika.png"):
        req = urllib.request.Request(BASE + path, headers={"User-Agent": "kshika-deploy/1.0"})
        try:
            with urllib.request.urlopen(req, timeout=90) as r:
                body = r.read(600)
                t = body.decode("utf-8", "replace")
                mark = t[t.find("<title>"):t.find("</title>")][7:80] if "<title>" in t else t[:60].replace("\n", " ")
                print(f"  {r.status} {BASE}{path}  {mark}")
        except Exception as e:
            print(f"  ! {BASE}{path}: {e}")
    try:
        with urllib.request.urlopen(BASE + "/kshika_data/kshika.sqlite", timeout=60) as r:
            print(f"  ! SQLite が直接読めてしまう: {r.status}")
    except urllib.error.HTTPError as e:
        print(f"  {e.code} SQLite の直読みは拒否されている（想定どおり）")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
