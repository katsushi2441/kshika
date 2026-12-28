#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""医療情報ネットのオープンデータ（歯科診療所の2票）から、画面が読む SQLite を作る。

  /usr/bin/python3 scripts/build_db.py               # 座標の無い医院は国土地理院の住所検索で補う（キャッシュあり）
  /usr/bin/python3 scripts/build_db.py --no-geocode  # 住所検索をしない（キャッシュにある分だけ使う）
  → php/kshika_data/kshika.sqlite（配布 ZIP を展開した形では kshika_data/kshika.sqlite）

入力は scripts/fetch.py が /mnt/data/kshika/raw/<時点>/（配布版は data/raw/<時点>/）に落とした ZIP。
  03-1_dental_facility_info_<時点>.zip      … 施設票（1医院1行）
  03-2_dental_speciality_hours_<時点>.zip   … 診療科・診療時間票（1医院 × 診療科 × 時間帯1〜3）

**CSV は UTF-8（BOM付き）。** 配布ページの留意事項にそう書いてあり、実測でも先頭が EF BB BF。
cp932 で読むと列名が化ける。データ内の改行は「（改行）」という文字列に置き換えられている。

**電話番号はオープンデータに無い。**（定義書の歯科診療所_施設票 57項目に電話の列が無い。実測）
だから画面にも電話番号を出さない。推測でも埋めない。

**緯度経度は 0.0 のものがある**（2026-06-01 時点で 54,637 件中 3,253 件）。
0.0 は「無い」として扱い、住所から国土地理院の住所検索（無償・キー不要）で補う。
結果は /mnt/data/kshika/geocode_cache.json に貯め、作り直しで同じ住所を何度も引かない。
補った座標は geo_src='gsi' と印を付け、医院ページに「住所から求めた位置」と書く。

**市区町村は住所の文字列から切らない。** 「四日市市」「市川市」「十日町市」のように名前の中に
市・町・村が入るので正規表現で割ると誤る。都道府県コード＋市区町村コード（JIS）を
国土地理院の市区町村表（maps.gsi.go.jp/js/muni.js）で名前に引く。表に無い番号だけ住所から切る。
"""
from __future__ import annotations

import csv
import datetime as dt
import html
import io
import json
import os
import re
import sqlite3
import sys
import time
import unicodedata
import urllib.parse
import urllib.request
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
# 当社の作業場（php/ がある）と、配布 ZIP を展開した形（kshika.php と scripts/ が同じ階層）の両方で動くようにする
DIST = not (ROOT / "php").is_dir()
RAW = Path(os.environ.get("KSHIKA_RAW_DIR", str(ROOT / "data" / "raw") if DIST else "/mnt/data/kshika/raw"))
GEO_CACHE = RAW.parent / "geocode_cache.json"
MUNI_JS = RAW.parent / "muni.js"
MUNI_URL = "https://maps.gsi.go.jp/js/muni.js"
GSI = "https://msearch.gsi.go.jp/address-search/AddressSearch"
OUT_DIR = ROOT / "kshika_data" if DIST else ROOT / "php" / "kshika_data"
OUT = OUT_DIR / "kshika.sqlite"
SRC_URL = "https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/kenkou_iryou/iryou/newpage_43373.html"
LICENSE_URL = "https://www.digital.go.jp/resources/open_data/public_data_license_v1.0"
UA = {"User-Agent": "kshika-build/1.0"}

PREFS = ("北海道 青森県 岩手県 宮城県 秋田県 山形県 福島県 茨城県 栃木県 群馬県 埼玉県 千葉県 東京都 "
         "神奈川県 新潟県 富山県 石川県 福井県 山梨県 長野県 岐阜県 静岡県 愛知県 三重県 滋賀県 京都府 "
         "大阪府 兵庫県 奈良県 和歌山県 鳥取県 島根県 岡山県 広島県 山口県 徳島県 香川県 愛媛県 高知県 "
         "福岡県 佐賀県 長崎県 熊本県 大分県 宮崎県 鹿児島県 沖縄県").split()
DAYS = ["月", "火", "水", "木", "金", "土", "日", "祝"]
# 標準の診療科（定義書の診療科目コード 08001〜08005）。08991 などは医院が自由に書いた名前。
STD_SPECS = {"08001": "歯科", "08002": "矯正歯科", "08003": "歯科口腔外科", "08004": "小児歯科", "08005": "小児矯正歯科"}
# 自由記載のうち、診療科として意味を持たないもの
SPEC_SKIP = {"なし", "その他", "その他（歯科系）", "歯科系その他", "無し", "-", "－", "ー"}
CORP_TYPES = r"(?:医療法人社団|医療法人財団|社会医療法人|医療法人|一般社団法人|一般財団法人|公益社団法人|公益財団法人|社会福祉法人)"


def read_csv(path: Path) -> list[dict]:
    with zipfile.ZipFile(path) as z:
        raw = z.read(z.namelist()[0])
    if raw[:3] != b"\xef\xbb\xbf":
        # 配布ページは UTF-8-BOM と明記。違ったら作りが変わっているので止める（cp932 で黙って読まない）
        raise SystemExit(f"{path}: 先頭に UTF-8 の BOM が無い。配布形式が変わった可能性がある")
    return list(csv.DictReader(io.StringIO(raw.decode("utf-8-sig"))))


def clean(s: str) -> str:
    """「（改行）」を空白に、全角の数値文字参照（＆＃１３４０７１；＝𠮷）を文字に戻す。"""
    s = (s or "").replace("（改行）", " ").strip()
    if "＃" in s or "&#" in s:
        s = re.sub(r"[＆&][＃#]([０-９0-9]+)[；;]",
                   lambda m: html.unescape("&#" + unicodedata.normalize("NFKC", m.group(1)) + ";"), s)
    return re.sub(r"[ 　]{2,}", "　", s)


def display_name(formal: str) -> str:
    """題名に使う医院名。「医療法人社団健歯会　青木歯科医院」→「青木歯科医院」。

    検索する人は法人名ではなく医院名で探す。正式名称は医院ページに別に出す。
    法人名を落とせないとき（「医療法人柳沢歯科医院」のように法人の種類だけが付く形）は種類だけ外す。
    """
    s = formal.strip()
    if not re.match(CORP_TYPES, s):
        return s
    toks = [t for t in re.split(r"[ 　]+", s) if t]
    if len(toks) >= 2:
        # 先頭の「医療法人社団」「医療法人社団◯◯会」「◯◯会」を外す
        i = 0
        while i < len(toks) - 1:
            t = toks[i]
            if (i == 0 and re.fullmatch(CORP_TYPES + r"[^歯]{0,15}", t)) or \
               (i >= 1 and t.endswith("会") and "歯" not in t and len(t) <= 12):
                i += 1
                continue
            break
        rest = "　".join(toks[i:])
        if i > 0 and re.search(r"歯|デンタル|クリニック|医院|診療所", rest):
            return rest
    m = re.match(CORP_TYPES + r"([^　 ]{1,12}?会)(?=.*(?:歯|デンタル|クリニック|医院))", s)
    if m and "歯" not in m.group(1):
        return s[m.end():].strip(" 　") or s
    rest = re.sub("^" + CORP_TYPES, "", s).strip(" 　")
    return rest if ("歯" in rest or "デンタル" in rest) else s


def load_muni() -> dict[str, tuple[str, str]]:
    """国土地理院の市区町村表。'01101' → ('札幌市', '札幌市中央区')。"""
    if not MUNI_JS.exists():
        with urllib.request.urlopen(urllib.request.Request(MUNI_URL, headers=UA), timeout=60) as r:
            MUNI_JS.write_bytes(r.read())
    out = {}
    for code, pc, pname, mc, mname in re.findall(r"\[\"(\d+)\"\]\s*=\s*'(\d+),([^,]+),(\d+),([^']+)'",
                                                 MUNI_JS.read_text(encoding="utf-8")):
        key = f"{int(mc):05d}"
        parts = mname.split("　")
        if len(parts) == 2:       # 政令市の区「札幌市　中央区」
            out[key] = (parts[0], parts[0] + parts[1])
        else:
            out[key] = (mname, mname)
    return out


def split_from_address(addr_after_pref: str) -> tuple[str, str]:
    """表に無い番号のときだけ使う。政令市は（市, 市+区）、東京23区は区。"""
    m = re.match(r"^(.+?市)(.+?区)", addr_after_pref)
    if m:
        return m.group(1), m.group(1) + m.group(2)
    m = re.match(r"^(?:.+?郡)?(.+?[市町村])", addr_after_pref) or re.match(r"^(.+?区)", addr_after_pref)
    return (m.group(1), m.group(1)) if m else ("", "")


def geocode(addr: str, pref: str, cache: dict) -> tuple[float, float] | None:
    q = unicodedata.normalize("NFKC", addr)
    if q in cache:
        v = cache[q]
        return (v[0], v[1]) if v else None
    url = GSI + "?q=" + urllib.parse.quote(q)
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=20) as r:
            items = json.loads(r.read().decode("utf-8"))
    except Exception:
        return None  # 落ちたらキャッシュに入れない（次の作り直しで引き直す）
    best = None
    for it in items or []:
        t = it.get("properties", {}).get("title", "")
        if t.startswith(pref):
            best = it
            break
    res = None
    if best:
        lon, lat = best["geometry"]["coordinates"][:2]
        if 20 < lat < 46 and 122 < lon < 154:
            res = (round(float(lat), 6), round(float(lon), 6))
    cache[q] = list(res) if res else None
    time.sleep(0.25)
    return res


def hours_groups(by_spec: dict[str, list[dict]]) -> list[dict]:
    """診療科ごとの時間を、同じ時間の科でまとめる。ほとんどの医院は全科同じ時間なので1組になる
    （科ごとにそのまま持つと SQLite が 27MB ふくらむ。実測）。"""
    out: list[dict] = []
    for spec, bands in by_spec.items():
        for g in out:
            if g["b"] == bands:
                g["s"].append(spec)
                break
        else:
            out.append({"s": [spec], "b": bands})
    return out


def schema(conn: sqlite3.Connection) -> None:
    conn.executescript("""
    DROP TABLE IF EXISTS clinics;
    CREATE TABLE clinics (
      id TEXT PRIMARY KEY,           -- 医療情報ネットの ID（13桁）。URL に使う（時点をまたいで同じ）
      name TEXT NOT NULL,            -- 題名に使う医院名（法人名を外したもの）
      formal TEXT NOT NULL,          -- 正式名称
      kana TEXT, short TEXT,
      pref TEXT NOT NULL, city TEXT NOT NULL, city_key TEXT NOT NULL,  -- city=札幌市中央区 / city_key=札幌市
      muni_code TEXT,
      addr TEXT NOT NULL,            -- 所在地（データのまま。都道府県から）
      url TEXT,
      lat REAL, lon REAL, geo_src TEXT,  -- mhlw=データの座標 / gsi=住所から国土地理院で求めた / NULL=無い
      open_days TEXT,                -- 毎週の診療日 JSON {"月":1,...}（1=診療 0=休診 null=記載なし）
      nth_closed TEXT,               -- 決まった週の休診 JSON {"第1週":["火"],...}
      holiday_open INTEGER,          -- 祝日 1=診療 0=休診 NULL=記載なし（定義書「祝日に休診」0：休診 1：診療）
      other_closed TEXT,             -- その他の休診日（GW・お盆など）
      specs TEXT,                    -- 標準の診療科 JSON ["歯科","小児歯科",...]
      specs_free TEXT,               -- 医院が自由に書いた診療科名 JSON
      hours TEXT,                    -- 診療時間 JSON（下の行に続く）
      en_name TEXT,                  -- 医院が届け出た英語表記（ローマ字）。データのまま
      dmask INTEGER,                 -- 診療する曜日の印（月=1,火=2,…日=64,祝=128）。休みの日に開いている近くの医院を探すのに使う
      wd_end INTEGER,                -- 平日の診療の終わりの、いちばん遅い時刻（0時からの分）
      uke TEXT);                     -- 曜日ごとの外来受付の終わり JSON {"月":"18:30",...}
    -- 診療時間 JSON の形 [{"s":["歯科","小児歯科"],"b":[{"月":"09:00-12:00",...},…時間帯2,3]}]
    CREATE INDEX clinics_city ON clinics(pref, city_key, city);
    CREATE INDEX clinics_geo ON clinics(lat, lon);
    CREATE INDEX clinics_place ON clinics(pref, city);
    DROP TABLE IF EXISTS spec_idx;
    CREATE TABLE spec_idx (id TEXT NOT NULL, spec TEXT NOT NULL);
    CREATE INDEX spec_idx_s ON spec_idx(spec, id);
    CREATE INDEX spec_idx_id ON spec_idx(id, spec);  -- 都道府県・市区町村ごとの科の件数（無いと東京都で60秒超。実測）
    DROP TABLE IF EXISTS holidays;
    CREATE TABLE holidays (d TEXT PRIMARY KEY, name TEXT);  -- 内閣府「国民の祝日」。休診日の暦に使う
    DROP TABLE IF EXISTS meta;
    CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT);
    """)


# ── 休診日の暦・休みの日に開いている医院のための列（2026-12-29）────────────────
HOLIDAY_URL = "https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv"
HOLIDAY_CSV = RAW.parent / "syukujitsu.csv"


def load_holidays(conn) -> int:
    """内閣府の「国民の祝日」CSV（cp932）。取れなければ前に取った写しを使う。"""
    try:
        with urllib.request.urlopen(urllib.request.Request(HOLIDAY_URL, headers=UA), timeout=30) as r:
            raw = r.read()
        if b"," in raw:
            HOLIDAY_CSV.write_bytes(raw)
    except Exception as e:
        print(f"  ! 祝日の表を取れなかった（{e}）。前の写しを使う")
    if not HOLIDAY_CSV.exists():
        return 0
    rows = []
    for ln in HOLIDAY_CSV.read_bytes().decode("cp932").splitlines()[1:]:
        m = re.match(r"(\d{4})/(\d{1,2})/(\d{1,2}),(.+)", ln.strip())
        if m:
            rows.append((f"{int(m[1]):04d}-{int(m[2]):02d}-{int(m[3]):02d}", m[4].strip()))
    conn.executemany("INSERT OR REPLACE INTO holidays VALUES (?,?)", rows)
    return len(rows)


def to_min(t: str):
    m = re.match(r"^(\d{1,2}):(\d{2})$", (t or "").strip())
    return int(m[1]) * 60 + int(m[2]) if m else None


def day_cols(open_days: dict, hol: str, bands: list[dict]) -> tuple[int, object]:
    """(診療する曜日の印, 平日のいちばん遅い終わり)。毎週休診と届けた曜日は、時間の記載があっても休みにする。"""
    mask = 0
    for j, d in enumerate(DAYS):
        has = any(b.get(d) and b[d].split("-")[0] for b in bands)
        if d == "祝":
            ok = hol == "1" or (has and hol != "0")
        else:
            ok = (open_days.get(d) == 1 or has) and open_days.get(d) != 0
        if ok:
            mask |= 1 << j
    ends = [to_min(b[d].split("-")[-1]) for b in bands for d in DAYS[:5] if b.get(d) and (mask >> DAYS.index(d)) & 1]
    ends = [e for e in ends if e is not None]
    return mask, (max(ends) if ends else None)


# 廃止が自治体の公報・告示で確かめられた歯科診療所（data/closed.json）。公表データは更新の間があくので、廃止が載るまで遅れる。
# 告示など公の資料で確かめたものだけを足す（申し出だけでは足さない）。clinics から closed へ移すので、
# 一覧・検索・サイトマップから外れ、1件のページは「廃止されました」の画面になる（2026-12-28）。
# 1件の形: {"id": "医療情報ネットの13桁", "closed_on": "2026-10-01", "source": "◯◯県告示第◯号（…）", "source_url": "https://…"}
CLOSED = Path(__file__).resolve().parent.parent / "data" / "closed.json"


def apply_closed(db) -> int:
    """meta の集計より前に呼ぶ（件数の表示も外したあとの数になる）"""
    db.execute("DROP TABLE IF EXISTS closed")
    db.execute("""CREATE TABLE closed (
      id TEXT PRIMARY KEY, kind TEXT, name TEXT NOT NULL, corp TEXT, pref TEXT, city TEXT, city_key TEXT,
      lat REAL, lon REAL, closed_on TEXT NOT NULL, source TEXT NOT NULL, source_url TEXT)""")
    n = 0
    for c in json.loads(CLOSED.read_text(encoding="utf-8")) if CLOSED.exists() else []:
        hit = db.execute("INSERT INTO closed SELECT id,'歯科診療所',name,'',pref,city,city_key,lat,lon,?,?,? FROM clinics WHERE id=?",
                         (c["closed_on"], c["source"], c.get("source_url", ""), c["id"])).rowcount
        if not hit:
            print(f"  closed.json の {c} は、いまの公表データに無い")
        db.execute("DELETE FROM clinics WHERE id=?", (c["id"],))
        db.execute("DELETE FROM spec_idx WHERE id=?", (c["id"],))
        n += hit
    return n


def main() -> int:
    tps = sorted(d.name for d in RAW.iterdir() if d.is_dir() and re.fullmatch(r"\d{8}", d.name)) if RAW.exists() else []
    if not tps:
        print(f"生データが無い。先に scripts/fetch.py を実行する（{RAW}）", file=sys.stderr)
        return 2
    tp = tps[-1]
    fac = RAW / tp / f"03-1_dental_facility_info_{tp}.zip"
    spc = RAW / tp / f"03-2_dental_speciality_hours_{tp}.zip"
    F = read_csv(fac)
    S = read_csv(spc)
    muni = load_muni()
    cache = json.loads(GEO_CACHE.read_text(encoding="utf-8")) if GEO_CACHE.exists() else {}
    do_geo = "--no-geocode" not in sys.argv

    # 診療科・診療時間（1医院 × 診療科 × 時間帯1〜3）を医院ごとにまとめる
    specs: dict[str, list[str]] = {}
    free: dict[str, list[str]] = {}
    hours: dict[str, dict[str, list[dict]]] = {}
    uke: dict[str, dict[str, str]] = {}
    for r in S:
        i = r["ID"]
        code = r["診療科目コード"].strip()
        nm = clean(r["診療科目名"])
        label = STD_SPECS.get(code, nm)
        if code in STD_SPECS:
            if label not in specs.setdefault(i, []):
                specs[i].append(label)
        elif nm and nm not in SPEC_SKIP and nm not in STD_SPECS.values():
            if nm not in free.setdefault(i, []):
                free[i].append(nm)
        for d in DAYS:
            ue = r[f"{d}_外来受付終了時間"].strip()
            if to_min(ue) is not None and (to_min(ue) or 0) > (to_min(uke.setdefault(i, {}).get(d, "")) or -1):
                uke[i][d] = ue
        band = {}
        for d in DAYS:
            a, b = r[f"{d}_診療開始時間"].strip(), r[f"{d}_診療終了時間"].strip()
            if a or b:
                band[d] = f"{a}-{b}"
        if band and label:
            hours.setdefault(i, {}).setdefault(label, []).append(band)

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    tmp = OUT.with_suffix(".sqlite.tmp")
    if tmp.exists():
        tmp.unlink()
    conn = sqlite3.connect(tmp)
    schema(conn)
    n = n_geo_mhlw = n_geo_gsi = n_geo_none = n_muni_miss = 0
    for r in F:
        i = r["ID"].strip()
        pc = int(r["都道府県コード"])
        pref = PREFS[pc - 1]
        addr = clean(r["所在地"])
        mcode = f"{pc:02d}{r['市区町村コード'].strip():0>3}"
        if mcode in muni:
            city_key, city = muni[mcode]
        else:
            n_muni_miss += 1
            after = addr[len(pref):] if addr.startswith(pref) else addr
            city_key, city = split_from_address(after)
        if not addr.startswith(pref):
            addr = pref + addr
        try:
            lat, lon = float(r["所在地座標（緯度）"] or 0), float(r["所在地座標（経度）"] or 0)
        except ValueError:
            lat = lon = 0.0
        src = None
        if lat and lon and 20 < lat < 46 and 122 < lon < 154:
            src = "mhlw"
            n_geo_mhlw += 1
        else:
            lat = lon = None
            g = geocode(addr, pref, cache) if do_geo else (
                tuple(cache[unicodedata.normalize("NFKC", addr)]) if cache.get(unicodedata.normalize("NFKC", addr)) else None)
            if g:
                lat, lon = g
                src = "gsi"
                n_geo_gsi += 1
            else:
                n_geo_none += 1
            if do_geo and (n_geo_gsi + n_geo_none) % 200 == 0:
                GEO_CACHE.write_text(json.dumps(cache, ensure_ascii=False), encoding="utf-8")
                print(f"  住所検索 {n_geo_gsi + n_geo_none}件目…", flush=True)
        open_days = {}
        for j, d in enumerate(DAYS[:7]):
            v = r[f"毎週決まった曜日に休診（{d}）"].strip()
            open_days[d] = int(v) if v in ("0", "1") else None
        nth = {}
        for w in range(1, 6):
            closed = [d for d in DAYS[:7] if r[f"決まった週に休診（定期週）第{w}週（{d}）"].strip() == "0"
                      and open_days.get(d) != 0]  # 毎週休みの曜日は重ねて書かない
            if closed:
                nth[f"第{w}週"] = closed
        hol = r["祝日に休診"].strip()
        formal = clean(r["正式名称"])
        all_bands = [b for bl in hours.get(i, {}).values() for b in bl]
        mask, wd_end = day_cols(open_days, hol, all_bands)
        conn.execute("INSERT INTO clinics VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", (
            i, display_name(formal), formal, clean(r["正式名称（フリガナ）"]), clean(r["略称"]),
            pref, city, city_key, mcode, addr, r["案内用ホームページアドレス"].strip(),
            lat, lon, src,
            json.dumps(open_days, ensure_ascii=False, separators=(",", ":")), json.dumps(nth, ensure_ascii=False) if nth else None,
            int(hol) if hol in ("0", "1") else None, clean(r["その他の休診日（gw、お盆等）"]),
            json.dumps(specs.get(i, []), ensure_ascii=False), json.dumps(free.get(i, []), ensure_ascii=False),
            json.dumps(hours_groups(hours.get(i, {})), ensure_ascii=False, separators=(",", ":")),
            clean(r["英語表記（ローマ字表記）"]) or None, mask, wd_end,
            json.dumps(uke[i], ensure_ascii=False, separators=(",", ":")) if uke.get(i) else None))
        for s in specs.get(i, []):
            conn.execute("INSERT INTO spec_idx VALUES (?,?)", (i, s))
        n += 1
    if do_geo:
        GEO_CACHE.write_text(json.dumps(cache, ensure_ascii=False), encoding="utf-8")

    print(f"祝日の表 {load_holidays(conn)}日")
    asof = f"{tp[:4]}-{tp[4:6]}-{tp[6:]}"
    n_closed = apply_closed(conn)
    print(f"廃止を確かめて外した歯科診療所 {n_closed}")
    meta = {
        "tp": tp, "asof": asof,
        "asof_label": f"{int(tp[:4])}年{int(tp[4:6])}月{int(tp[6:])}日時点",
        "clinics": str(n - n_closed), "source_url": SRC_URL, "license_url": LICENSE_URL,
        "attribution": "出典: 厚生労働省「医療情報ネットのオープンデータ」（歯科診療所の施設票・診療科・診療時間票）"
                       "をもとに株式会社エクスブリッジが加工して作成",
        "built_at": dt.datetime.now().strftime("%Y-%m-%d %H:%M"),
    }
    conn.executemany("INSERT INTO meta (k,v) VALUES (?,?)", list(meta.items()))
    conn.commit()

    # 検算と件数
    assert n == len(F), (n, len(F))
    print(f"時点 {meta['asof_label']} / 歯科診療所 {n:,}件（施設票の行数 {len(F):,}）")
    print(f"  座標: データのまま {n_geo_mhlw:,} / 住所から求めた {n_geo_gsi:,} / 求められなかった {n_geo_none:,}")
    print(f"  市区町村コードが国土地理院の表に無い: {n_muni_miss}件（住所から切った）")
    print(f"  市区町村: {conn.execute('SELECT count(DISTINCT pref||city_key) FROM clinics').fetchone()[0]:,}"
          f"（政令市の区を分けると {conn.execute('SELECT count(DISTINCT pref||city) FROM clinics').fetchone()[0]:,}）")
    print("  都道府県別の上位:")
    for p, c in conn.execute("SELECT pref, count(*) c FROM clinics GROUP BY pref ORDER BY c DESC LIMIT 10"):
        print(f"    {p:　<4} {c:>6,}")
    print("  診療科（標準の5科）:")
    for s, c in conn.execute("SELECT spec, count(*) c FROM spec_idx GROUP BY spec ORDER BY c DESC"):
        print(f"    {s:　<6} {c:>6,}")
    n_url = conn.execute("SELECT count(*) FROM clinics WHERE url<>''").fetchone()[0]
    n_noh = conn.execute("SELECT count(*) FROM clinics WHERE hours='[]'").fetchone()[0]
    print(f"  ホームページあり {n_url:,} / 診療時間の記載なし {n_noh:,}")
    conn.execute("VACUUM")
    conn.close()
    tmp.replace(OUT)
    print(f"→ {OUT} ({OUT.stat().st_size/1048576:.1f}MB)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
