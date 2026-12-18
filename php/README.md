# Kurage 歯科医院ナビ（kshika）

住所を入れると、近くの**歯科診療所**を距離の近い順に返します。住所・曜日ごとの診療時間・休診日・
診療科（歯科・小児歯科・矯正歯科・歯科口腔外科・小児矯正歯科）つき。都道府県・市区町村（政令市は区）の一覧と、
医院ごとのページも最初から入っています。

デモ: <https://kurage.exbridge.jp/kshika.php/>

## 置き方

PHP が動くレンタルサーバーに、次のものを置くだけです。データベースサーバーも常駐プロセスもポートも要りません。

```
kshika.php
kshika_data/kshika.sqlite              ← 約60MB
kshika_data/.htaccess                  ← SQLite の直読みを止める
images/ogp/kshika.png                  ← OGP画像（kshika_data 配下は拒否するので別の場所に置く）
images/kurage-mascot-cutout-300.webp   ← ヘッダーの画像
```

必要なのは **PHP 8 と PDO SQLite** だけです。書き込み権限も要りません。
heteml をお使いの場合は、置いた階層の `.htaccess` に `AddHandler php-script .php` が要ります
（無いと PHP 5.6 で動いてエラーになります）。

`kshika.php` の先頭にある設定を、ご自分のサイトに合わせて書き換えてください。

| 変数 | 中身 |
|---|---|
| `$SITE` | 表示名 |
| `$BASE` | 置いたサイトの URL（canonical・サイトマップ・JSON-LD に使います） |
| `$OGP` | OGP画像の URL |
| `$MASCOT` | ヘッダーの画像の場所 |

## 画面

| URL | 中身 |
|---|---|
| `/kshika.php/` | 住所から探す（`?q=住所&spec=小児歯科&day=土&km=3`） |
| `/kshika.php/prefs` | 都道府県の一覧 |
| `/kshika.php/pref/{都道府県}` | 市区町村ごとの件数（小児歯科・矯正歯科・口腔外科の件数つき） |
| `/kshika.php/city/{都道府県}/{市区町村}` | 医院の一覧（政令市は区ごと） |
| `/kshika.php/clinic/{ID}` | 医院ページ（ID は医療情報ネットの13桁） |
| `/kshika.php/about` | 出典・利用条件・載せていないこと |
| `/kshika.php/api?q=住所` | JSON |
| `/kshika.php/sitemap.xml` `sitemap-0.xml` `sitemap-1.xml` `sitemap-index.xml` | 検索エンジン向け |
| `/kshika.php/robots.txt` `/kshika.php/llms.txt` | 検索エンジン・AI検索向け |

医院の位置は最初からデータに入っているので、外部のジオコーディングサービスは要りません。
入力された住所の位置だけ国土地理院の住所検索で求めます。つながらない環境では「取得できませんでした」と出して止まり、
「医院がありません」とは書きません。

## このシステムが言えること／言えないこと

| | |
|---|---|
| 言える | 医療情報ネットに報告されている歯科診療所と、その所在地・曜日ごとの診療時間・休診日・診療科 |
| **言えない** | **電話番号**（オープンデータに項目がありません。推測で埋めません） |
| **言えない** | **予約の空き・料金・評判**（公表データにありません。並び順は距離か名前の読みだけで、おすすめ順にはしません） |
| **言えない** | **報告の後に変わった診療時間**（報告の時点のままです。配布元も最新とは限らないと明記しています） |

医療情報ネットに報告していない診療所は入らないため、全国の歯科診療所の総数（医療施設調査）とは一致しません。

## データを新しくする

厚生労働省は医療情報ネットのオープンデータを **年2回（6月1日時点・12月1日時点）** 公開しています。
配布ページへの掲載は、時点から2週間〜2か月ほど後です（2025年12月1日時点は12月12日、2026年6月1日時点は7月31日）。

```bash
python3 scripts/fetch.py        # いちばん新しい時点の2票を data/raw/<時点>/ に落とす
python3 scripts/build_db.py     # → kshika_data/kshika.sqlite
```

できた `kshika_data/kshika.sqlite` を置き換えれば、画面の件数・時点の表示・サイトマップの日付も新しくなります。
データに緯度経度が入っていない医院（2026年6月1日時点で約6%）は、`build_db.py` が国土地理院の住所検索で補います
（結果は `data/geocode_cache.json` に貯めるので、2回目からは速くなります）。補った位置は医院ページにその旨を出します。

## 出典と利用条件

厚生労働省「[医療情報ネットのオープンデータ](https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/kenkou_iryou/iryou/newpage_43373.html)」
（歯科診療所の施設票・診療科・診療時間票）。
[公共データ利用規約（第1.0版）（PDL1.0）](https://www.digital.go.jp/resources/open_data/public_data_license_v1.0)のもとで公開されています。
画面のフッターと「このサイトについて」に出している出典の表記・加工したことの表記は外さずにお使いください。

## ライセンス

コードは MIT License（`LICENSE`）。データは PDL1.0 に従います。
