<?php
/**
 * Kurage 歯科医院ナビ（kshika）— PHP 1枚 + SQLite で動く。
 *
 * 住所を入れると、近くの歯科診療所を近い順に返す。住所・診療時間・休診日・診療科つき。
 * 都道府県・市区町村ごとの一覧と、医院ごとのページを持つ。
 *
 * 出どころは厚生労働省「医療情報ネットのオープンデータ」（歯科診療所の施設票と診療科・診療時間票）。
 * 公共データ利用規約（第1.0版）（PDL1.0・CC BY 4.0 と互換）。出典と、加工したことを必ず書く。
 *
 * **このシステムが言えること／言えないこと**
 *   言える … 医療情報ネットに報告されている歯科診療所と、その所在地・診療時間・休診日・診療科
 *   言えない … **電話番号**。オープンデータに電話番号の項目が無い（定義書・実測）。推測で埋めない
 *   言えない … 予約の空き・料金・評判・腕の良し悪し。順位づけ（おすすめ・良い歯医者）もしない
 *   言えない … 報告の後に変わった診療時間（報告の時点のまま。最新とは限らないと配布元も明記）
 *
 * 置き方:
 *   kshika.php                   … このファイル
 *   kshika_data/kshika.sqlite    … データ（scripts/build_db.py が作る）
 *   kshika_data/.htaccess        … データ直読みの禁止
 *
 * heteml に置くときは、その階層の .htaccess に `AddHandler php-script .php` が要る（既定はPHP5.6）。
 */

// ── 設定 ───────────────────────────────────────────────
$SITE = 'Kurage 歯科医院ナビ';
$DATA_DIR = __DIR__ . '/kshika_data';
$DB_PATH = $DATA_DIR . '/kshika.sqlite';
$SELF = strtok($_SERVER['SCRIPT_NAME'], '?');           // 例: /kshika.php
$GSI = 'https://msearch.gsi.go.jp/address-search/AddressSearch';
$OGP = 'https://kurage.exbridge.jp/images/ogp/kshika.png';
// ヘッダーのマスコット。kghome などと同じ画像（265×300）。縦横比を変えない（width は auto）
$MASCOT = '/images/kurage-mascot-cutout-300.webp';
$SPECS = array('歯科', '小児歯科', '矯正歯科', '歯科口腔外科', '小児矯正歯科');
$DAYS = array('月', '火', '水', '木', '金', '土', '日', '祝');
$PREFS = array('北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県', '茨城県', '栃木県', '群馬県',
    '埼玉県', '千葉県', '東京都', '神奈川県', '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県',
    '岐阜県', '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県',
    '鳥取県', '島根県', '岡山県', '広島県', '山口県', '徳島県', '香川県', '愛媛県', '高知県',
    '福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県');

try {
    $db = new PDO('sqlite:' . $DB_PATH);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $META = array();
    foreach ($db->query('SELECT k,v FROM meta') as $r) { $META[$r['k']] = $r['v']; }
} catch (Exception $e) {
    http_response_code(500); echo 'データを読み込めませんでした'; exit;
}
$ASOF = $META['asof_label'];                 // 2026年6月1日時点
$OURS = (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp');

// ── 小さな道具 ─────────────────────────────────────────
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function n($v) { return number_format((int)$v); }
function u_pref($p) { global $SELF; return $SELF . '/pref/' . rawurlencode($p); }
function u_city($p, $ck, $ward = '') { global $SELF; return $SELF . '/city/' . rawurlencode($p) . '/' . rawurlencode($ck) . ($ward && $ward !== $ck ? '/' . rawurlencode($ward) : ''); }
function u_clinic($id) { global $SELF; return $SELF . '/clinic/' . rawurlencode($id); }

/** 医院1件の JSON 列をほどく。 */
function unpack_clinic($r) {
    foreach (array('open_days', 'nth_closed', 'specs', 'specs_free', 'hours') as $k) {
        $r[$k] = $r[$k] ? json_decode($r[$k], true) : array();
        if (!is_array($r[$k])) { $r[$k] = array(); }
    }
    return $r;
}

/** 毎週の休診日（祝日を含む）。データに記載が無い曜日は数えない。 */
function closed_days($c) {
    global $DAYS;
    $out = array();
    foreach (array_slice($DAYS, 0, 7) as $d) { if (isset($c['open_days'][$d]) && $c['open_days'][$d] === 0) { $out[] = $d; } }
    if ($c['holiday_open'] !== null && (int)$c['holiday_open'] === 0) { $out[] = '祝'; }
    return $out;
}
function open_days_list($c) {
    global $DAYS;
    $out = array();
    foreach (array_slice($DAYS, 0, 7) as $d) { if (isset($c['open_days'][$d]) && $c['open_days'][$d] === 1) { $out[] = $d; } }
    return $out;
}
/** 決まった週の休診「第2・第4週の土」 */
function nth_text($c) {
    if (!$c['nth_closed']) return '';
    $by = array();
    foreach ($c['nth_closed'] as $w => $ds) { foreach ($ds as $d) { $by[$d][] = str_replace(array('第', '週'), '', $w); } }
    $parts = array();
    foreach ($by as $d => $ws) {
        if (count($ws) >= 5) { continue; }  // 全週なら毎週の休診と同じ
        $parts[] = '第' . implode('・第', $ws) . '週の' . $d . '曜';
    }
    return implode('、', $parts);
}
/** 一覧・説明文に使う一言の休診表記。 */
function closed_text($c) {
    $cd = closed_days($c);
    $wk = array_values(array_diff($cd, array('祝')));
    $parts = array();
    if ($wk) { $parts[] = implode('・', $wk) . '曜'; }
    if (in_array('祝', $cd, true)) { $parts[] = '祝日'; }
    $t = implode('・', $parts);
    $nt = nth_text($c);
    if ($nt) { $t .= ($t ? '、' : '') . $nt; }
    return $t;
}
/** 診療科の表示順をそろえる（標準の5科＋医院が自由に書いた名前）。 */
function spec_list($c) { return array_merge($c['specs'], $c['specs_free']); }

/** 診療時間の表を作る元。診療科ごとに時間が違うときだけ科ごとに分ける。 */
function hours_groups($c) {
    $g = array();
    foreach ($c['hours'] as $x) { if (!empty($x['b'])) { $g[] = array('specs' => $x['s'], 'bands' => $x['b']); } }
    return $g;
}

/** 題名と説明文。kghome と同じ形にそろえる。
 *  ただし**電話番号はオープンデータに無い**ので、題名に「電話番号」と書かず、説明文も住所から始める
 *  （載っていない情報を題名で約束しない）。データに電話が入ったら、ここだけ直せば全ページに効く。 */
function clinic_title($c) {
    return $c['name'] . '（歯科・' . $c['pref'] . $c['city'] . '）の住所・診療時間・休診日';
}
function clinic_desc($c) {
    global $ASOF;
    $d = '「' . $c['name'] . '」の住所は' . $c['addr'] . '。';
    $od = open_days_list($c);
    if ($od) { $d .= '診療日は' . implode('・', $od) . '曜'; }
    $ct = closed_text($c);
    if ($ct) { $d .= ($od ? '、' : '') . '休診は' . $ct; }
    if ($od || $ct) { $d .= '。'; }
    $sp = spec_list($c);
    if ($sp) { $d .= '診療科は' . implode('・', array_slice($sp, 0, 6)) . '。'; }
    $d .= '曜日ごとの診療時間と近くの歯科も載せています（医療情報ネット ' . $ASOF . 'の公表データ）。';
    return $d;
}

/** 国土地理院の住所検索。表記をそろえ、緯度経度も取る。落ちたら座標なしで続ける。 */
function geocode($q, $GSI) {
    $out = array('title' => $q, 'lat' => null, 'lon' => null, 'ok' => false);
    $ctx = stream_context_create(array('http' => array('timeout' => 6, 'header' => "User-Agent: kshika/1.0\r\n")));
    $raw = @file_get_contents($GSI . '?q=' . rawurlencode($q), false, $ctx);
    if ($raw === false) return $out;
    $items = json_decode($raw, true);
    if (!is_array($items) || !count($items)) return $out;
    $best = null; $bestScore = -1;
    foreach ($items as $it) {
        $t = isset($it['properties']['title']) ? $it['properties']['title'] : '';
        $score = (mb_strpos($t, $q) !== false ? 2 : 0) + (mb_strpos($t, $q) === 0 ? 1 : 0);
        if ($score > $bestScore) { $bestScore = $score; $best = $it; }
    }
    $out['title'] = isset($best['properties']['title']) ? $best['properties']['title'] : $q;
    if (isset($best['geometry']['coordinates'][1])) {
        $out['lon'] = (float)$best['geometry']['coordinates'][0];
        $out['lat'] = (float)$best['geometry']['coordinates'][1];
        $out['ok'] = true;
    }
    return $out;
}

function hav($lat1, $lon1, $lat2, $lon2) {
    $p = M_PI / 180;
    $a = 0.5 - cos(($lat2 - $lat1) * $p) / 2 + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p)) / 2;
    return 6371.0 * 2 * asin(sqrt($a));
}

/** 近い医院を距離順に。bbox で粗く絞ってから距離を計る（SQLite に三角関数が無いため）。 */
function nearby($db, $lat, $lon, $km, $spec = '', $day = '', $limit = 40) {
    $dlat = $km / 111.0;
    $dlon = $km / (111.0 * max(cos($lat * M_PI / 180), 0.01));
    $sql = 'SELECT c.* FROM clinics c WHERE c.lat BETWEEN ? AND ? AND c.lon BETWEEN ? AND ?';
    $args = array($lat - $dlat, $lat + $dlat, $lon - $dlon, $lon + $dlon);
    if ($spec) { $sql .= ' AND c.id IN (SELECT id FROM spec_idx WHERE spec = ?)'; $args[] = $spec; }
    $st = $db->prepare($sql); $st->execute($args);
    $rows = array();
    foreach ($st as $r) {
        $d = hav($lat, $lon, (float)$r['lat'], (float)$r['lon']);
        if ($d > $km) continue;
        $r = unpack_clinic($r);
        if ($day === '祝') { if ($r['holiday_open'] === null || (int)$r['holiday_open'] !== 1) continue; }
        elseif ($day !== '') { if (!isset($r['open_days'][$day]) || $r['open_days'][$day] !== 1) continue; }
        $r['km'] = $d;
        $rows[] = $r;
    }
    usort($rows, function ($a, $b) { return $a['km'] < $b['km'] ? -1 : ($a['km'] > $b['km'] ? 1 : 0); });
    return array_slice($rows, 0, $limit);
}

/** 住所を 都道府県 と 市区町村（政令市は市） に割る。入力住所の検索結果の案内に使う。 */
function split_address($addr) {
    if (!$addr || !preg_match('/^(北海道|東京都|京都府|大阪府|.{2,3}?県)/u', $addr, $m)) return array(null, null);
    $pref = $m[1];
    $rest = mb_substr($addr, mb_strlen($pref, 'UTF-8'), null, 'UTF-8');
    if (preg_match('/^(.+?市)/u', $rest, $m2)) return array($pref, $m2[1]);
    if (preg_match('/^(?:.+?郡)?(.+?[町村])/u', $rest, $m3)) return array($pref, $m3[1]);
    if (preg_match('/^(.+?区)/u', $rest, $m4)) return array($pref, $m4[1]);
    return array($pref, null);
}

// ── 画面の部品 ─────────────────────────────────────────
function head_html($title, $desc, $canon, $ld_extra = null) {
    global $SELF, $SITE, $OGP, $META, $ASOF, $OURS, $MASCOT, $path;
    $base = 'https://kurage.exbridge.jp' . $SELF;
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . '</title>';
    echo '<meta name="description" content="' . h($desc) . '">';
    echo '<link rel="canonical" href="' . h($base . $canon) . '">';
    echo '<meta property="og:title" content="' . h($title) . '"><meta property="og:description" content="' . h($desc) . '"><meta property="og:type" content="website">';
    echo '<meta property="og:image" content="' . h($OGP) . '">';
    echo '<meta property="og:site_name" content="' . h($SITE) . '"><meta property="og:url" content="' . h($base . $canon) . '">';
    echo '<meta property="og:locale" content="ja_JP">';
    echo '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="' . h($OGP) . '">';
    echo '<link rel="icon" href="' . h($MASCOT) . '">';
    echo '<style>'
       . ':root{--ink:#12202f;--mut:#5d6b7a;--teal:#0a9a8f;--teal-d:#087f76;--line:#dfe7ec;--bg:#f5f8fa;--red-l:#fdecea;--amber-l:#fdf6e3;--blue:#2c6fbb;--blue-l:#eaf2fb}'
       . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.8 "Noto Sans JP",system-ui,sans-serif;overflow-wrap:anywhere}'
       . 'a{color:var(--teal-d)}.wrap{width:min(960px,100% - 32px);margin:0 auto}'
       . 'header{background:#fff;border-bottom:1px solid var(--line)}.hrow{display:flex;align-items:center;justify-content:space-between;gap:6px 10px;flex-wrap:wrap}.hcta{display:flex;gap:6px;flex-wrap:wrap;padding:8px 0 4px}.hcta a{display:inline-block;font-size:12.5px;font-weight:700;text-decoration:none;border-radius:999px;padding:5px 11px;border:1px solid var(--line);color:var(--teal-d);background:#fff;white-space:nowrap}.hcta a.hot{background:var(--teal);border-color:var(--teal);color:#fff}@media(max-width:400px){.hcta{gap:4px}.hcta a{font-size:11.5px;padding:4px 8px}}'
       . '.brand{display:flex;align-items:center;gap:8px;padding:10px 0 6px;font-weight:800;font-size:18px;text-decoration:none;color:var(--ink)}.brand img{height:38px;width:auto;display:block}'
       . '.menu{display:flex;gap:14px;flex-wrap:wrap;padding-bottom:12px;font-size:14px}.menu a{text-decoration:none;color:var(--mut)}'
       . 'main{padding:22px 0 40px}h1{font-size:26px;line-height:1.4;margin:0 0 10px}h2{font-size:20px;margin:26px 0 10px}h3{font-size:16px;margin:18px 0 8px}.lead{color:var(--mut)}'
       . '.panel{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;margin:14px 0}'
       . '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}'
       . '.card{border:1px solid var(--line);border-radius:12px;padding:14px;background:#fff;min-width:0}'
       . '.card .k{font-size:12px;color:var(--mut)}.card .v{font-size:22px;font-weight:800;margin-top:4px}.card .s{font-size:12px;color:var(--mut);margin-top:4px}'
       . '.form{display:flex;gap:10px;flex-wrap:wrap;align-items:center}'
       . '.src{font-size:12.5px;color:var(--mut);line-height:1.8}'
       . '.btn{display:inline-block;background:var(--teal);color:#fff;border:0;border-radius:10px;padding:12px 20px;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}'
       . '.btn.ghost{background:#fff;color:var(--teal-d);border:1px solid var(--line)}'
       . 'input[type=text]{flex:1 1 260px;min-width:0;font-size:17px;padding:12px 14px;border:2px solid var(--line);border-radius:10px}'
       . 'select{font:inherit;padding:10px 12px;border:2px solid var(--line);border-radius:10px;background:#fff;max-width:100%}'
       . '.tscroll{overflow-x:auto}table.t{width:100%;border-collapse:collapse;font-size:14px}'
       . 'table.t th,table.t td{border-bottom:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}'
       . 'table.t th{color:var(--mut);font-size:12px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums}td.off{color:#b4452f;font-weight:700}'
       . '.off{border:1px solid var(--line);border-radius:12px;padding:14px;background:#fff;margin:10px 0}'
       . '.off .nm{font-weight:700;font-size:17px;line-height:1.5}.off .meta{font-size:13.5px;color:var(--mut);margin-top:4px}'
       . '.tag{display:inline-block;font-size:12px;font-weight:700;border-radius:999px;padding:2px 10px;border:1px solid var(--line);background:var(--bg);color:var(--mut);margin:0 6px 4px 0}'
       . '.tag.a{background:#eaf7f5;border-color:#a9ddd6;color:var(--teal-d)}.tag.b{background:var(--blue-l);border-color:#bcd4ef;color:var(--blue)}'
       . '.km{font-weight:800;color:var(--teal-d);font-variant-numeric:tabular-nums}'
       . '.cols{columns:3 200px;column-gap:18px}.cols a{display:block;break-inside:avoid}'
       . 'footer{border-top:1px solid var(--line);padding:22px 0 40px;color:var(--mut);font-size:13px;background:#fff}ul.plain{margin:0;padding-left:20px}'
       . '</style>';
    // 当社の計測は当社の公開先でだけ読む（配布版を置いたサイトから当社へ通信しない）
    if ($OURS) echo '<script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script>';
    $graph = array(
        array('@type' => 'WebApplication', 'name' => $SITE, 'url' => $base . '/',
              'applicationCategory' => 'HealthApplication', 'operatingSystem' => 'Web', 'inLanguage' => 'ja',
              'description' => '住所を入れると、近くの歯科診療所を近い順に表示します。住所・診療時間・休診日・診療科つき。厚生労働省「医療情報ネットのオープンデータ」を加工して作成。',
              'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
        array('@type' => 'Dataset',
              'name' => '医療情報ネット 歯科診療所（' . $ASOF . '）を加工したもの',
              'description' => '全国' . n($META['clinics']) . 'の歯科診療所の所在地・緯度経度・診療時間・休診日・診療科。電話番号はオープンデータに含まれないため含みません。',
              'url' => $base . '/about', 'inLanguage' => 'ja', 'temporalCoverage' => $META['asof'],
              'creator' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ（加工）'),
              'isBasedOn' => $META['source_url'], 'license' => $META['license_url']),
    );
    if ($ld_extra) {
        if (isset($ld_extra['@type'])) { $graph[] = $ld_extra; }
        else { foreach ($ld_extra as $x) { $graph[] = $x; } }
    }
    echo '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@graph' => $graph), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
    if ($OURS) echo '<script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</head><body><header><div class="wrap"><div class="hrow">';
    echo '<a class="brand" href="' . h($SELF) . '/"><img src="' . h($MASCOT) . '" width="265" height="300" alt="Kurage のマスコット">' . h($SITE) . '</a>';
    if ($OURS) {
        $hr = 'kshika-head';
        $op = preg_match('#^clinic/#', (string)$path) ? '#for-clinic'
            : 'https://exbridge.jp/contact.php?subject=' . rawurlencode('歯科医院の掲載・ITの相談') . '&amp;ref=' . $hr . '-contact#form';
        echo '<span class="hcta"><a class="hot"' . (strpos($op, 'contact.php') !== false ? ' rel="nofollow"' : '') . ' href="' . $op . '">医院の方へ</a>'
           . '<a href="https://exbridge.jp/ai-it-komon.html?ref=' . $hr . '-komon">AI-IT顧問</a>'
           . '<a href="https://kurage.exbridge.jp/reseller.html?ref=' . $hr . '-reseller">販売代理店募集</a></span>';
    }
    echo '</div><nav class="menu">';
    foreach (array('/' => '住所から探す', '/prefs' => '都道府県から探す', '/about' => 'このサイトについて') as $u => $t) {
        echo '<a href="' . h($SELF . $u) . '">' . h($t) . '</a>';
    }
    echo '</nav></div></header><main><div class="wrap">';
}

// 「エクスブリッジについて」の欄（正本は kurage_web/exbridge-about.html。kghome と同じ文面）。
// 当社のサイトで動いているときだけ出す。お客さまが自社に置いた版には、当社の会社概要を出さない。
function exb_about_html() {
    $host = strtolower(isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '');
    $host = (string)preg_replace('/:\d+$/', '', $host);
    if (strpos($host, 'www.') === 0) $host = substr($host, 4);
    if (!in_array($host, array('kurage.exbridge.jp', 'proto.exbridge.jp', 'exbridge.jp'), true)) return '';
    return <<<'EXB_ABOUT'
<section class="exb-about" style="max-width:1080px;margin:32px auto 0;padding:18px 16px 8px;border-top:1px solid #d6dde3;font-size:13.5px;line-height:1.75;color:#33414d;background:transparent;box-sizing:border-box;text-align:left">
  <h2 style="font-size:15px;line-height:1.5;margin:0 0 6px;color:#1f2d38;font-weight:700">エクスブリッジについて</h2>
  <p style="margin:0 0 8px">このページは、名古屋のシステム開発会社・株式会社エクスブリッジが運営しています。AIを使って中小企業の業務システムを作り、保守契約・月額のシステム利用料・要件定義なしで使える買い切りの業務システムを <a href="https://kappstore.exbridge.jp/#ref=exb-about-kshika">Kurage App Store</a> で販売しています。</p>
  <dl style="display:grid;grid-template-columns:auto 1fr;gap:2px 12px;margin:0 0 8px">
    <dt style="font-weight:700">会社名</dt><dd style="margin:0">株式会社エクスブリッジ（EXBRIDGE, Inc.）</dd>
    <dt style="font-weight:700">所在地</dt><dd style="margin:0">愛知県名古屋市瑞穂区内浜町34-9 305</dd>
    <dt style="font-weight:700">設立</dt><dd style="margin:0">2004年4月</dd>
    <dt style="font-weight:700">資本金</dt><dd style="margin:0">1億250万円</dd>
    <dt style="font-weight:700">代表取締役</dt><dd style="margin:0">小嶋 篤</dd>
    <dt style="font-weight:700">法人番号</dt><dd style="margin:0">4180001056508</dd>
    <dt style="font-weight:700">事業</dt><dd style="margin:0">AIを使った業務システムの開発、Kurage App Store の運営、AI-IT顧問</dd>
  </dl>
  <p style="margin:0"><a href="https://exbridge.jp/profile.html#ref=exb-about-kshika">会社概要</a>　<a href="https://exbridge.jp/vibeblog/2026-11-03-exbridge-yameta-3tsu-hoshu-getsugaku-youken.html#ref=exb-about-kshika">エクスブリッジがやめた3つ</a>　<a href="https://exbridge.jp/ai-it-komon.html#ref=exb-about-kshika">AI-IT顧問</a>　<a href="https://exbridge.jp/contact.php#ref=exb-about-kshika">お問い合わせ</a></p>
</section>
<!-- xd-line -->
<p style="max-width:1080px;margin:0 auto;padding:6px 16px 10px;font-size:13.5px;line-height:1.75;color:#33414d;box-sizing:border-box;text-align:left">エクスブリッジは、工具・計測機器の通販 <a href="https://www.exdirect.net/#ref=xd-line-kshika">X-Direct（エックスダイレクト）</a> も運営しています。</p>
<!-- /xd-line -->
EXB_ABOUT;
}

function foot_html() {
    global $META, $ASOF, $OURS;
    echo '</div></main><footer><div class="wrap">';
    // PDL1.0 の条件: 出典の記載＋加工したことと加工の主体。国が作った未加工のデータのように見せない。
    echo '<p class="src">出典: <a href="' . h($META['source_url']) . '" rel="nofollow">厚生労働省「医療情報ネットのオープンデータ」</a>（歯科診療所 施設票・診療科・診療時間票、' . h($ASOF) . '）、'
       . '<a href="' . h($META['license_url']) . '" rel="nofollow">公共データ利用規約（第1.0版）</a>。'
       . 'このサイトの表示は、上記のデータを株式会社エクスブリッジが加工して作成したもので、厚生労働省が作成・公表しているものではありません。<br>'
       . '医療情報ネットの内容は医療機関からの報告をもとにしており、最新でない場合や誤りを含む場合があります。受診の前に医院へご確認ください。'
       . '電話番号・予約の空き・料金はオープンデータに含まれないため、このサイトでは表示しません。</p>';
    echo exb_about_html();
    echo '</div></footer>';
    if ($OURS && @include_once __DIR__ . '/vibeblog_related.php') { echo vb_related(array('歯科', '医療', 'オープンデータ', '公開データ'), 'kshika'); }
    echo '</body></html>';
}

/** 住所の入力欄。 */
function search_form($q = '', $spec = '', $day = '', $km = 3) {
    global $SELF, $SPECS;
    echo '<form class="form" method="get" action="' . h($SELF) . '/">';
    echo '<input type="text" name="q" value="' . h($q) . '" placeholder="住所を入れる（例: 名古屋市中区三の丸3-1-1）" aria-label="住所">';
    echo '<select name="spec" aria-label="診療科"><option value="">すべての診療科</option>';
    foreach ($SPECS as $s) { echo '<option value="' . h($s) . '"' . ($spec === $s ? ' selected' : '') . '>' . h($s) . '</option>'; }
    echo '</select>';
    echo '<select name="day" aria-label="診療している曜日"><option value="">曜日を問わない</option>';
    foreach (array('土' => '土曜に診療', '日' => '日曜に診療', '祝' => '祝日に診療') as $v => $t) { echo '<option value="' . h($v) . '"' . ($day === $v ? ' selected' : '') . '>' . h($t) . '</option>'; }
    echo '</select>';
    echo '<select name="km" aria-label="範囲">';
    foreach (array(1, 3, 5, 10) as $v) { echo '<option value="' . $v . '"' . ((int)$km === $v ? ' selected' : '') . '>' . $v . 'km以内</option>'; }
    echo '</select>';
    echo '<button class="btn" type="submit">探す</button></form>';
}

/** 医院1件のカード。 */
function clinic_card($c, $show_km = true) {
    echo '<div class="off">';
    echo '<div class="nm"><a href="' . h(u_clinic($c['id'])) . '">' . h($c['name']) . '</a>'
       . ($show_km && isset($c['km']) ? ' <span class="km">' . number_format($c['km'], 1) . ' km</span>' : '') . '</div>';
    echo '<div class="meta">' . h($c['addr']) . '</div>';
    $ct = closed_text($c);
    $od = open_days_list($c);
    if ($od || $ct) { echo '<div class="meta">' . ($od ? '診療 ' . h(implode('・', $od)) . '曜' : '') . ($ct ? ($od ? '／' : '') . '休診 ' . h($ct) : '') . '</div>'; }
    $sp = spec_list($c);
    if ($sp) {
        echo '<div class="meta">';
        foreach (array_slice($sp, 0, 6) as $s) { echo '<span class="tag' . ($s === '歯科' ? ' a' : '') . '">' . h($s) . '</span>'; }
        echo '</div>';
    }
    echo '</div>';
}

/** 診療時間の表。行=曜日、列=時間帯。毎週の休診日は「休診」。 */
function hours_table($c, $bands) {
    global $DAYS;
    echo '<div class="tscroll"><table class="t"><thead><tr><th>曜日</th><th>診療時間</th></tr></thead><tbody>';
    foreach ($DAYS as $d) {
        $closed = ($d === '祝') ? ($c['holiday_open'] !== null && (int)$c['holiday_open'] === 0)
                                : (isset($c['open_days'][$d]) && $c['open_days'][$d] === 0);
        $ts = array();
        foreach ($bands as $b) { if (!empty($b[$d])) { $ts[] = $b[$d]; } }
        $label = $d === '祝' ? '祝日' : $d . '曜';
        if ($closed && !$ts) { echo '<tr><th>' . h($label) . '</th><td class="off">休診</td></tr>'; continue; }
        echo '<tr><th>' . h($label) . '</th><td>' . ($ts ? h(implode('　', array_map(function ($t) { return str_replace('-', '〜', $t); }, $ts))) : '記載なし') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function breadcrumb_ld($items) {
    $list = array(); $i = 1;
    foreach ($items as $name => $url) { $list[] = array('@type' => 'ListItem', 'position' => $i++, 'name' => $name, 'item' => 'https://kurage.exbridge.jp' . $url); }
    return array('@type' => 'BreadcrumbList', 'itemListElement' => $list);
}
function crumbs($items) {
    $o = array();
    foreach ($items as $name => $url) { $o[] = '<a href="' . h($url) . '">' . h($name) . '</a>'; }
    echo '<p class="src" style="margin:0 0 8px">' . implode(' › ', $o) . '</p>';
}

function not_found($msg) {
    global $SITE;
    http_response_code(404);
    head_html('見つかりません｜' . $SITE, $msg, '/');
    echo '<h1>見つかりません</h1><p class="lead">' . h($msg) . '</p><div class="panel">'; search_form(); echo '</div>';
    foot_html(); exit;
}

// ── ルーティング（PATH_INFO でページを決める） ──────────────────
$path = isset($_SERVER['PATH_INFO']) ? trim($_SERVER['PATH_INFO'], '/') : '';
$base = 'https://kurage.exbridge.jp' . $SELF;

// サイトマップの lastmod は**データの時点**（2026-06-01 など）。毎回 now を入れない。1970年より前は出さない。
$LASTMOD = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $META['asof']) && $META['asof'] >= '1970-01-01') ? $META['asof'] : '';
$SM_PER = 40000;   // 1ファイル5万URLの上限より少なく
$N_CLINICS = (int)$META['clinics'];
$SM_FILES = (int)ceil($N_CLINICS / $SM_PER);

if ($path === 'robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\nAllow: /\nSitemap: $base/sitemap.xml\n";
    for ($i = 0; $i < $SM_FILES; $i++) { echo "Sitemap: $base/sitemap-$i.xml\n"; }
    exit;
}

/* サイトマップ。
 *   /sitemap.xml      … urlset。トップ・このサイトについて・都道府県・市区町村（政令市の区も）のページ
 *   /sitemap-0.xml…   … urlset。医院ページを4万件ずつ（医院は5万件を超えるので分ける）
 *   /sitemap-index.xml … 上の全部を並べた sitemapindex（Search Console に1本で出したいとき用）
 * robots.txt に全部の Sitemap 行を書く。 */
function sm_url($loc, $lastmod, $freq) {
    return '<url><loc>' . h($loc) . '</loc>' . ($lastmod ? '<lastmod>' . $lastmod . '</lastmod>' : '') . '<changefreq>' . $freq . '</changefreq></url>';
}
if ($path === 'sitemap-index.xml') {
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    $all = array($base . '/sitemap.xml');
    for ($i = 0; $i < $SM_FILES; $i++) { $all[] = $base . '/sitemap-' . $i . '.xml'; }
    foreach ($all as $u) { echo '<sitemap><loc>' . h($u) . '</loc>' . ($LASTMOD ? '<lastmod>' . $LASTMOD . '</lastmod>' : '') . '</sitemap>'; }
    echo '</sitemapindex>';
    exit;
}
if ($path === 'sitemap.xml') {
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach (array('/', '/prefs', '/about') as $u) { echo sm_url($base . $u, $LASTMOD, 'monthly'); }
    foreach ($PREFS as $pp) { echo sm_url('https://kurage.exbridge.jp' . u_pref($pp), $LASTMOD, 'monthly'); }
    foreach ($db->query('SELECT DISTINCT pref, city_key FROM clinics ORDER BY pref, city_key') as $r) {
        echo sm_url('https://kurage.exbridge.jp' . u_city($r['pref'], $r['city_key']), $LASTMOD, 'monthly');
    }
    foreach ($db->query('SELECT DISTINCT pref, city_key, city FROM clinics WHERE city <> city_key ORDER BY pref, city_key, city') as $r) {
        echo sm_url('https://kurage.exbridge.jp' . u_city($r['pref'], $r['city_key'], $r['city']), $LASTMOD, 'monthly');
    }
    echo '</urlset>';
    exit;
}
if (preg_match('#^sitemap-(\d+)\.xml$#', $path, $sm)) {
    $i = (int)$sm[1];
    if ($i >= $SM_FILES) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "not found\n"; exit; }
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    $st = $db->prepare('SELECT id FROM clinics ORDER BY id LIMIT ? OFFSET ?');
    $st->execute(array($SM_PER, $i * $SM_PER));
    foreach ($st as $r) { echo sm_url('https://kurage.exbridge.jp' . u_clinic($r['id']), $LASTMOD, 'yearly'); }
    echo '</urlset>';
    exit;
}

if ($path === 'llms.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "# $SITE\n\n";
    echo "住所から、全国の歯科診療所を近い順に探せます。住所・診療時間・休診日・診療科つき。\n";
    echo "出どころは厚生労働省「医療情報ネットのオープンデータ」（歯科診療所の施設票・診療科・診療時間票、$ASOF）。株式会社エクスブリッジが加工して作成。\n\n";
    echo "## 収録\n- 歯科診療所 " . n($N_CLINICS) . "件\n\n";
    echo "## 載せていないこと\n- 電話番号（オープンデータに項目が無い）\n- 予約の空き・料金・評判・おすすめの順位\n\n";
    echo "## 使い方\n- 画面: $base/?q=住所&spec=小児歯科&day=土&km=3\n- API : $base/api?q=住所&spec=小児歯科&km=3 （JSON）\n";
    echo "- 都道府県: $base/pref/{都道府県}\n- 市区町村: $base/city/{都道府県}/{市区町村}（政令市は .../{市}/{市+区}）\n- 医院: $base/clinic/{医療情報ネットのID}\n";
    exit;
}

// JSON API。住所を渡すと、近い医院を返す。
if ($path === 'api') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    $spec = isset($_GET['spec']) && in_array($_GET['spec'], $SPECS, true) ? $_GET['spec'] : '';
    $day = isset($_GET['day']) && in_array($_GET['day'], array('土', '日', '祝'), true) ? $_GET['day'] : '';
    $km = isset($_GET['km']) ? max(1, min(20, (int)$_GET['km'])) : 3;
    if ($q === '') { http_response_code(400); echo json_encode(array('error' => '住所（q）を指定してください'), JSON_UNESCAPED_UNICODE); exit; }
    $g = geocode($q, $GSI);
    $res = array('query' => $q, 'address' => $g['title'], 'as_of' => $ASOF, 'source' => $META['source_url'],
                 'license' => $META['license_url'], 'geocoded' => $g['ok'], 'clinics' => array(),
                 'note' => '電話番号・予約の空き・料金はオープンデータに含まれないため返しません。');
    if ($g['ok']) {
        foreach (nearby($db, $g['lat'], $g['lon'], $km, $spec, $day) as $c) {
            $res['clinics'][] = array('id' => $c['id'], 'name' => $c['name'], 'formal_name' => $c['formal'], 'address' => $c['addr'],
                'specialties' => spec_list($c), 'closed' => closed_text($c), 'url' => $c['url'] ?: null,
                'page' => $base . '/clinic/' . $c['id'], 'km' => round($c['km'], 2));
        }
    } else {
        http_response_code(422);
        $res['error'] = '住所から場所を特定できませんでした（国土地理院の住所検索）。';
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// ── 医院ページ ─────────────────────────────────────────
if (preg_match('#^clinic/(\d{6,20})$#', $path, $m)) {
    $st = $db->prepare('SELECT * FROM clinics WHERE id = ?');
    $st->execute(array($m[1]));
    $c = $st->fetch();
    if (!$c) { not_found('この番号の歯科診療所は、いまの公表データにありません。'); }
    $c = unpack_clinic($c);
    $title = clinic_title($c);
    $desc = clinic_desc($c);
    $ld = array('@type' => 'Dentist', '@id' => $base . '/clinic/' . $c['id'], 'name' => $c['name'],
                'address' => array('@type' => 'PostalAddress', 'addressRegion' => $c['pref'], 'addressLocality' => $c['city'],
                                   'streetAddress' => $c['addr'], 'addressCountry' => 'JP'),
                'url' => $base . '/clinic/' . $c['id']);
    if ($c['formal'] !== $c['name']) { $ld['legalName'] = $c['formal']; }
    if ($c['lat'] !== null) { $ld['geo'] = array('@type' => 'GeoCoordinates', 'latitude' => (float)$c['lat'], 'longitude' => (float)$c['lon']); }
    if ($c['url']) { $ld['sameAs'] = $c['url']; }
    $groups = hours_groups($c);
    if ($groups) {
        $map = array('月' => 'Monday', '火' => 'Tuesday', '水' => 'Wednesday', '木' => 'Thursday', '金' => 'Friday', '土' => 'Saturday', '日' => 'Sunday');
        $spec_ld = array();
        foreach ($groups[0]['bands'] as $b) {
            foreach ($map as $d => $en) {
                if (empty($b[$d]) || !preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', $b[$d], $tm)) { continue; }
                if (isset($c['open_days'][$d]) && $c['open_days'][$d] === 0) { continue; }
                $spec_ld[] = array('@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $en, 'opens' => $tm[1], 'closes' => $tm[2]);
            }
        }
        if ($spec_ld) { $ld['openingHoursSpecification'] = $spec_ld; }
    }
    $bc = array('トップ' => $SELF . '/', $c['pref'] => u_pref($c['pref']), $c['city_key'] => u_city($c['pref'], $c['city_key']));
    if ($c['city'] !== $c['city_key']) { $bc[$c['city']] = u_city($c['pref'], $c['city_key'], $c['city']); }
    $bc[$c['name']] = u_clinic($c['id']);
    head_html($title . '｜' . $SITE, $desc, '/clinic/' . $c['id'], array($ld, breadcrumb_ld($bc)));
    crumbs($bc);
    echo '<h1>' . h($c['name']) . '</h1>';
    echo '<p class="lead">' . h($c['addr']) . '</p>';
    echo '<div class="panel"><div class="grid">';
    $ct = closed_text($c);
    echo '<div class="card"><div class="k">休診日</div><div class="v" style="font-size:18px">' . ($ct ? h($ct) : '記載なし') . '</div>'
       . '<div class="s">毎週の休診' . ($c['holiday_open'] !== null ? '・祝日' : '') . '（届出のとおり）</div></div>';
    $sp = spec_list($c);
    echo '<div class="card"><div class="k">診療科</div><div class="v" style="font-size:16px">' . ($sp ? h(implode('・', $sp)) : '記載なし') . '</div>'
       . '<div class="s">医療情報ネットに届け出ている科目</div></div>';
    echo '<div class="card"><div class="k">電話番号</div><div class="v" style="font-size:16px">公表データになし</div>'
       . '<div class="s">' . ($c['url'] ? '医院のホームページでご確認ください' : 'オープンデータに電話の項目がありません') . '</div></div>';
    echo '</div>';
    if ($c['formal'] !== $c['name']) { echo '<p class="src" style="margin:12px 0 0">正式名称: ' . h($c['formal']) . ($c['kana'] ? '（' . h($c['kana']) . '）' : '') . '</p>'; }
    if ($c['url']) { echo '<p style="margin:12px 0 0"><a class="btn ghost" href="' . h($c['url']) . '" rel="nofollow noopener" target="_blank">医院のホームページを開く</a></p>'; }
    echo '</div>';

    echo '<h2>診療時間</h2><div class="panel">';
    if (!$groups) {
        echo '<p>診療時間は医療情報ネットに記載がありません。</p>';
    } elseif (count($groups) === 1) {
        hours_table($c, $groups[0]['bands']);
    } else {
        foreach (array_slice($groups, 0, 6) as $g) { echo '<h3>' . h(implode('・', $g['specs'])) . '</h3>'; hours_table($c, $g['bands']); }
    }
    $nt = nth_text($c);
    if ($nt) { echo '<p style="margin:12px 0 0">決まった週の休診: ' . h($nt) . '</p>'; }
    if ($c['other_closed']) { echo '<p style="margin:8px 0 0">その他の休診日: ' . h($c['other_closed']) . '</p>'; }
    echo '<p class="src" style="margin:10px 0 0">' . h($ASOF) . 'に医療情報ネットへ報告されている時間です。祝日・年末年始・臨時の休診は変わることがあるので、受診の前に医院へご確認ください。</p></div>';

    echo '<h2>場所</h2><div class="panel"><p style="margin:0">' . h($c['addr']) . '</p>';
    if ($c['lat'] !== null) {
        echo '<p style="margin:8px 0 0"><a href="https://maps.gsi.go.jp/#17/' . h(sprintf('%.6f/%.6f', $c['lat'], $c['lon'])) . '/" rel="nofollow noopener" target="_blank">地理院地図で場所を見る</a></p>';
        if ($c['geo_src'] === 'gsi') { echo '<p class="src" style="margin:6px 0 0">この医院は公表データに座標が無かったため、住所から国土地理院の住所検索で求めた位置です。番地まで合っていないことがあります。</p>'; }
    }
    echo '</div>';

    // 近くのほかの歯科（距離順。順位づけではない）
    echo '<h2>近くのほかの歯科</h2>';
    $shown = 0;
    if ($c['lat'] !== null) {
        foreach (nearby($db, (float)$c['lat'], (float)$c['lon'], 2, '', '', 12) as $r) {
            if ($r['id'] === $c['id']) { continue; }
            clinic_card($r); if (++$shown >= 8) { break; }
        }
    }
    if (!$shown) {
        $st = $db->prepare('SELECT * FROM clinics WHERE pref=? AND city=? AND id<>? ORDER BY kana LIMIT 8');
        $st->execute(array($c['pref'], $c['city'], $c['id']));
        foreach ($st as $r) { clinic_card(unpack_clinic($r), false); $shown++; }
    }
    if (!$shown) { echo '<p class="lead">近くに、ほかの歯科診療所は公表データにありません。</p>'; }
    echo '<p class="src">距離の近い順に並べています。おすすめの順ではありません。</p>';
    echo '<p><a class="btn ghost" href="' . h(u_city($c['pref'], $c['city_key'], $c['city'])) . '">' . h($c['pref'] . $c['city']) . 'の歯科医院をすべて見る</a></p>';

    echo '<section id="for-clinic" class="panel" style="border:2px solid var(--teal);background:#f3fbfa">';
    echo '<h2 style="margin:0 0 6px">この医院の方へ</h2>';
    echo '<p style="margin:0 0 10px">このページの内容は、医院が都道府県に報告し、厚生労働省の「医療情報ネット」で公表されているデータ（オープンデータ）をもとにしています。'
       . '内容を直すときは、医療情報ネット（医療機能情報提供制度）での報告内容を更新してください。当サイトはオープンデータの更新にあわせて作り直します。</p>';
    if ($OURS) {
        $r = 'kshika-clinic';
        echo '<div class="grid">';
        echo '<div class="card"><div style="font-size:16px;font-weight:800">掲載・ITのご相談</div><div class="s" style="margin:4px 0 10px">このページについてのご質問や、予約・問診・連絡の手間をシステムで減らしたいご相談を受け付けます（株式会社エクスブリッジ）。</div>'
           . '<a class="btn" rel="nofollow" href="https://exbridge.jp/contact.php?subject=' . rawurlencode($c['name'] . 'の掲載・ITの相談') . '&amp;ref=' . $r . '-contact#form">相談する</a></div>';
        echo '<div class="card"><div style="font-size:16px;font-weight:800">AI-IT顧問契約</div><div class="s" style="margin:4px 0 10px">月16時間・税別16万円で、医院の情報システム担当を引き受けます。愛知県内の法人が対象です。</div>'
           . '<a class="btn" href="https://exbridge.jp/ai-it-komon.html?ref=' . $r . '-komon">AI-IT顧問契約を見る</a></div>';
        echo '<div class="card"><div style="font-size:16px;font-weight:800">販売代理店募集</div><div class="s" style="margin:4px 0 10px">取引先に当社のAI・業務システムを紹介するだけで報酬が出ます（最大30%）。営業や導入の作業は当社が行います。</div>'
           . '<a class="btn ghost" href="https://kurage.exbridge.jp/reseller.html?ref=' . $r . '-reseller">販売代理店の条件を見る</a></div>';
        echo '</div>';
    }
    echo '</section>';
    foot_html();
    exit;
}

// ── 都道府県の一覧 ─────────────────────────────────────
function pref_counts($db) {
    $cnt = array();
    foreach ($db->query('SELECT pref, count(*) n FROM clinics GROUP BY pref') as $r) { $cnt[$r['pref']] = (int)$r['n']; }
    return $cnt;
}
function pref_links($db) {
    global $PREFS;
    $cnt = pref_counts($db);
    echo '<div class="panel"><div class="cols">';
    foreach ($PREFS as $pp) { if (isset($cnt[$pp])) { echo '<a href="' . h(u_pref($pp)) . '">' . h($pp) . '（' . n($cnt[$pp]) . '）</a>'; } }
    echo '</div></div>';
}
if ($path === 'prefs') {
    head_html('都道府県から歯科医院を探す｜' . $SITE,
        '全国' . n($N_CLINICS) . 'の歯科診療所を都道府県・市区町村から探せます。住所・診療時間・休診日・診療科つき（医療情報ネット ' . $ASOF . 'の公表データ）。', '/prefs');
    echo '<h1>都道府県から歯科医院を探す</h1>';
    echo '<p class="lead">かっこ内は、医療情報ネットに載っている歯科診療所の数です（' . h($ASOF) . '）。</p>';
    pref_links($db);
    foot_html();
    exit;
}

// ── 都道府県ページ ─────────────────────────────────────
if (preg_match('#^pref/([^/]+)$#', $path, $m)) {
    $pref = rawurldecode($m[1]);
    if (!in_array($pref, $PREFS, true)) { not_found('指定された都道府県はありません。'); }
    $st = $db->prepare('SELECT city_key, count(*) n FROM clinics WHERE pref=? GROUP BY city_key');
    $st->execute(array($pref));
    $rows = array(); $total = 0;
    foreach ($st as $r) { $rows[$r['city_key']] = array('n' => (int)$r['n']); $total += (int)$r['n']; }
    if (!$total) { not_found($pref . 'の歯科診療所は公表データにありません。'); }
    $st = $db->prepare('SELECT c.city_key, s.spec, count(*) n FROM spec_idx s JOIN clinics c ON c.id=s.id WHERE c.pref=? AND s.spec<>? GROUP BY c.city_key, s.spec');
    $st->execute(array($pref, '歯科'));
    foreach ($st as $r) { $rows[$r['city_key']][$r['spec']] = (int)$r['n']; }
    uasort($rows, function ($x, $y) { return $y['n'] - $x['n']; });
    $title = $pref . 'の歯科医院一覧（市区町村別・' . n($total) . '件）';
    $desc = $pref . 'の歯科診療所' . n($total) . '件を市区町村別にまとめました。住所・診療時間・休診日・診療科（小児歯科・矯正歯科・歯科口腔外科など）つき。医療情報ネット ' . $ASOF . 'の公表データ。';
    $bc = array('トップ' => $SELF . '/', $pref => u_pref($pref));
    head_html($title . '｜' . $SITE, $desc, '/pref/' . rawurlencode($pref), breadcrumb_ld($bc));
    crumbs($bc);
    echo '<h1>' . h($pref) . 'の歯科医院</h1>';
    echo '<p class="lead">' . h($ASOF) . 'に医療情報ネットに載っている' . h($pref) . 'の歯科診療所は<strong>' . n($total) . '件</strong>です。市区町村を選ぶと、医院ごとの住所・休診日・診療科が見られます。</p>';
    echo '<div class="panel"><div class="tscroll"><table class="t"><thead><tr><th>市区町村</th><th class="n">歯科診療所</th><th class="n">小児歯科</th><th class="n">矯正歯科</th><th class="n">口腔外科</th></tr></thead><tbody>';
    foreach ($rows as $ck => $v) {
        echo '<tr><td><a href="' . h(u_city($pref, $ck)) . '">' . h($ck) . '</a></td><td class="n">' . n($v['n']) . '</td>'
           . '<td class="n">' . (isset($v['小児歯科']) ? n($v['小児歯科']) : '—') . '</td>'
           . '<td class="n">' . (isset($v['矯正歯科']) ? n($v['矯正歯科']) : '—') . '</td>'
           . '<td class="n">' . (isset($v['歯科口腔外科']) ? n($v['歯科口腔外科']) : '—') . '</td></tr>';
    }
    echo '</tbody></table></div><p class="src">右の3列は、その診療科を届け出ている医院の数です（口腔外科＝歯科口腔外科）。</p></div>';
    echo '<h2>住所から近い歯科を探す</h2><div class="panel">'; search_form($pref); echo '</div>';
    foot_html();
    exit;
}

// ── 市区町村ページ ─────────────────────────────────────
if (preg_match('#^city/([^/]+)/([^/]+)(?:/([^/]+))?$#', $path, $m)) {
    $pref = rawurldecode($m[1]); $ck = rawurldecode($m[2]);
    $ward = isset($m[3]) ? rawurldecode($m[3]) : '';
    $spec = isset($_GET['spec']) && in_array($_GET['spec'], $SPECS, true) ? $_GET['spec'] : '';
    $where = 'pref=? AND city_key=?'; $args = array($pref, $ck);
    if ($ward) { $where .= ' AND city=?'; $args[] = $ward; }
    $st = $db->prepare("SELECT count(*) FROM clinics WHERE $where");
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    if (!$total) { not_found($pref . ($ward ?: $ck) . 'の歯科診療所は、いまの公表データにありません。'); }
    $place = $pref . ($ward ?: $ck);
    $sc = array();
    $st = $db->prepare("SELECT s.spec, count(*) n FROM spec_idx s JOIN clinics c ON c.id=s.id WHERE " . ('c.pref=? AND c.city_key=?' . ($ward ? ' AND c.city=?' : '')) . " GROUP BY s.spec");
    $st->execute($args);
    foreach ($st as $r) { $sc[$r['spec']] = (int)$r['n']; }
    $nsat = 0; $nsun = 0;
    $st = $db->prepare("SELECT * FROM clinics WHERE $where ORDER BY city, kana");
    $st->execute($args);
    $list = array();
    foreach ($st as $r) {
        $r = unpack_clinic($r);
        if (isset($r['open_days']['土']) && $r['open_days']['土'] === 1) { $nsat++; }
        if (isset($r['open_days']['日']) && $r['open_days']['日'] === 1) { $nsun++; }
        if ($spec && !in_array($spec, $r['specs'], true)) { continue; }
        $list[] = $r;
    }
    $canon = '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck) . ($ward ? '/' . rawurlencode($ward) : '');
    $title = $place . 'の歯科医院一覧（' . n($total) . '件）住所・診療時間・休診日';
    $desc = $place . 'の歯科診療所' . n($total) . '件の一覧です。'
          . (isset($sc['小児歯科']) ? '小児歯科' . n($sc['小児歯科']) . '件、' : '') . (isset($sc['矯正歯科']) ? '矯正歯科' . n($sc['矯正歯科']) . '件、' : '')
          . '土曜に診療' . n($nsat) . '件、日曜に診療' . n($nsun) . '件。住所・休診日・診療科つき（医療情報ネット ' . $ASOF . 'の公表データ）。';
    $bc = array('トップ' => $SELF . '/', $pref => u_pref($pref), $ck => u_city($pref, $ck));
    if ($ward) { $bc[$ward] = u_city($pref, $ck, $ward); }
    $items = array(); $i = 1;
    foreach (array_slice($list, 0, 100) as $r) { $items[] = array('@type' => 'ListItem', 'position' => $i++, 'url' => 'https://kurage.exbridge.jp' . u_clinic($r['id']), 'name' => $r['name']); }
    head_html($title . '｜' . $SITE, $desc, $canon, array(breadcrumb_ld($bc), array('@type' => 'ItemList', 'name' => $place . 'の歯科医院', 'numberOfItems' => $total, 'itemListElement' => $items)));
    crumbs($bc);
    echo '<h1>' . h($place) . 'の歯科医院</h1>';
    echo '<p class="lead">' . h($ASOF) . 'に医療情報ネットに載っている' . h($place) . 'の歯科診療所は<strong>' . n($total) . '件</strong>です。'
       . 'うち土曜に診療しているのは' . n($nsat) . '件、日曜に診療しているのは' . n($nsun) . '件（毎週の診療日の届出による）。</p>';
    echo '<div class="panel"><div class="grid">';
    foreach ($SPECS as $s) {
        $v = isset($sc[$s]) ? $sc[$s] : 0;
        echo '<a class="card" style="text-decoration:none;color:inherit' . ($spec === $s ? ';border-color:var(--teal);background:#f3fbfa' : '') . '" href="' . h(u_city($pref, $ck, $ward) . ($spec === $s ? '' : '?spec=' . rawurlencode($s))) . '">'
           . '<div class="k">' . h($s) . '</div><div class="v">' . n($v) . '<span style="font-size:14px">件</span></div><div class="s">' . ($spec === $s ? 'しぼり込み中（押すと解除）' : 'この科でしぼり込む') . '</div></a>';
    }
    echo '</div></div>';
    $wards = array();
    if (!$ward) {
        $st = $db->prepare('SELECT city, count(*) n FROM clinics WHERE pref=? AND city_key=? AND city<>city_key GROUP BY city ORDER BY city');
        $st->execute(array($pref, $ck));
        $wards = $st->fetchAll();
        if ($wards) {
            echo '<h2>区から選ぶ</h2><div class="panel"><div class="cols">';
            foreach ($wards as $w) { echo '<a href="' . h(u_city($pref, $ck, $w['city'])) . '">' . h($w['city']) . '（' . n($w['n']) . '）</a>'; }
            echo '</div></div>';
        }
    }
    if (!$ward && !empty($wards) && !$spec) {
        // 政令市の市ページは区の一覧まで（全件を1枚に並べると名古屋市で 400KB を超える）。医院は区のページに並ぶ
        echo '<p class="lead">医院の一覧は区ごとのページにあります。診療科を選ぶと、市全体でしぼり込んだ一覧が出ます。</p>';
    } else {
        echo '<h2>' . h($place) . 'の歯科医院' . ($spec ? '（' . h($spec) . '）' : '') . ' ' . n(count($list)) . '件</h2>';
        echo '<p class="src">名前の読みの順です。おすすめの順ではありません。</p>';
        foreach ($list as $r) { clinic_card($r, false); }
    }
    echo '<h2>住所から近い歯科を探す</h2><div class="panel">'; search_form($place); echo '</div>';
    foot_html();
    exit;
}

// ── このサイトについて ──────────────────────────────────
if ($path === 'about') {
    head_html('このサイトについて｜' . $SITE,
        'データの出どころ（厚生労働省「医療情報ネットのオープンデータ」）、載せていること、載せていないことを書いています。電話番号・予約の空き・料金はオープンデータに含まれません。', '/about');
    $nogeo = (int)$db->query("SELECT count(*) FROM clinics WHERE geo_src='gsi'")->fetchColumn();
    $none = (int)$db->query('SELECT count(*) FROM clinics WHERE lat IS NULL')->fetchColumn();
    echo '<h1>このサイトについて</h1>';
    echo '<div class="panel"><h3>載せていること</h3><ul class="plain">'
       . '<li>全国' . n($N_CLINICS) . 'の歯科診療所の名前・所在地</li>'
       . '<li>曜日ごとの診療時間、毎週の休診日、決まった週の休診（第2・第4土曜など）、祝日の診療の有無、その他の休診日（年末年始・お盆など）</li>'
       . '<li>届け出ている診療科（歯科・小児歯科・矯正歯科・歯科口腔外科・小児矯正歯科と、医院が書いた科目名）</li>'
       . '<li>医院のホームページ（届出があるものだけ）</li></ul></div>';
    echo '<div class="panel"><h3>載せていないこと</h3><ul class="plain">'
       . '<li><strong>電話番号。</strong>医療情報ネットのオープンデータに電話番号の項目がありません。推測で埋めることもしません。</li>'
       . '<li><strong>予約の空き・料金・口コミ・評判。</strong>公表データに無いからです。</li>'
       . '<li><strong>「おすすめ」「良い歯医者」の順位。</strong>このサイトは順位をつけません。並び順は距離か名前の読みの順です。</li>'
       . '<li>治療についての助言。症状や治療のことは歯科医師にご相談ください。</li></ul></div>';
    echo '<div class="panel"><h3>場所（緯度経度）の扱い</h3>'
       . '<p>位置はオープンデータに入っている座標を使っています。座標が入っていなかった医院（' . n($nogeo + $none) . '件）は、住所から国土地理院の住所検索で位置を求めました（' . n($nogeo) . '件）。'
       . 'こうして求めた位置は番地まで合っていないことがあるので、医院ページに書き添えています。'
       . ($none ? '位置を求められなかった' . n($none) . '件は、近い順の検索には出ず、市区町村の一覧にだけ出ます。' : '') . '</p>'
       . '<p class="src">入力された住所の位置も、国土地理院の住所検索で求めています。</p></div>';
    echo '<div class="panel"><h3>データの出どころと利用条件</h3>'
       . '<p>厚生労働省が公開している<a href="' . h($META['source_url']) . '" rel="nofollow">「医療情報ネットのオープンデータ」</a>のうち、歯科診療所の施設票と診療科・診療時間票（' . h($ASOF) . '）を使っています。'
       . '利用条件は<a href="' . h($META['license_url']) . '" rel="nofollow">公共データ利用規約（第1.0版）</a>（CC BY 4.0 と互換）で、出典を書くこと、加工したことと加工した者を書くことが条件です。</p>'
       . '<p>このサイトの表示は、上記のデータを<strong>株式会社エクスブリッジが加工して作成</strong>したものです。厚生労働省が作成したものではありません（取り込み ' . h($META['built_at']) . '）。</p>'
       . '<p class="src">医療情報ネットの内容は医療機関からの報告をそのまま載せたもので、最新でない場合や、報告の誤りを含む場合があると配布元が明記しています。受診の前に医院へご確認ください。</p></div>';
    foot_html();
    exit;
}

// ここまでに当たらないパスは 404（トップを別の URL で返さない）
if ($path !== '') { not_found('このページはありません。'); }

// ── トップ（住所から探す） ──────────────────────────────
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$spec = isset($_GET['spec']) && in_array($_GET['spec'], $SPECS, true) ? $_GET['spec'] : '';
$day = isset($_GET['day']) && in_array($_GET['day'], array('土', '日', '祝'), true) ? $_GET['day'] : '';
$km = isset($_GET['km']) ? max(1, min(20, (int)$_GET['km'])) : 3;
$g = null; $list = array(); $pref = null; $ck = null;
if ($q !== '') {
    $g = geocode($q, $GSI);
    list($pref, $ck) = split_address($g['title']);
    if ($g['ok']) { $list = nearby($db, $g['lat'], $g['lon'], $km, $spec, $day); }
}
if ($q !== '' && $pref && $ck) {
    $title = $pref . $ck . 'の歯科医院を住所から探す（近い順）';
    $desc = $pref . $ck . 'の近くにある歯科診療所を、住所・休診日・診療科つきで距離の近い順に表示しました。医療情報ネット ' . $ASOF . 'の公表データ。';
} else {
    $title = '歯科医院を住所から探す（近い順）';
    $desc = '住所を入れると、近くの歯科医院を距離の近い順に表示します。全国' . n($N_CLINICS) . 'の歯科診療所の住所・診療時間・休診日・診療科（小児歯科・矯正歯科・歯科口腔外科）つき。厚生労働省「医療情報ネットのオープンデータ」を加工して作成。';
}
head_html($title . '｜' . $SITE, $desc, '/');
echo '<h1>' . ($q !== '' ? h(($pref && $ck) ? $pref . $ck . 'の近くの歯科医院' : '検索結果') : '歯科医院を住所から探す') . '</h1>';
if ($q === '') {
    echo '<p class="lead">住所を入れると、近くの歯科医院を距離の近い順に出します。診療科（小児歯科・矯正歯科など）や、土曜・日曜・祝日に診療しているかでしぼり込めます。'
       . '厚生労働省が公開している医療情報ネットのデータ（' . h($ASOF) . '）を使っています。</p>';
}
echo '<div class="panel">'; search_form($q, $spec, $day, $km); echo '</div>';
if ($q !== '') {
    if (!$g['ok']) {
        echo '<div class="panel"><p><strong>住所から場所を特定できませんでした。</strong>国土地理院の住所検索が応答しなかったか、住所の表記が見つかりませんでした。'
           . '市区町村名だけ（例: 名古屋市中区）でもう一度お試しください。</p></div>';
    } else {
        echo '<p class="lead">' . h($g['title']) . ' から ' . (int)$km . 'km 以内' . ($spec ? '／' . h($spec) : '') . ($day ? '／' . h($day === '祝' ? '祝日' : $day . '曜') . 'に診療' : '')
           . '：<strong>' . n(count($list)) . '件</strong>' . (count($list) >= 40 ? '（近い順に40件まで）' : '') . '</p>';
        if (!count($list)) { echo '<div class="panel"><p>この範囲には、条件に合う歯科診療所が公表データにありません。範囲を広げるか、条件を外してお試しください。</p></div>'; }
        foreach ($list as $r) { clinic_card($r); }
        echo '<p class="src">距離の近い順です。おすすめの順ではありません。</p>';
    }
    if ($pref && $ck) {
        $st = $db->prepare('SELECT city_key FROM clinics WHERE pref=? AND (city_key=? OR city=?) LIMIT 1');
        $st->execute(array($pref, $ck, $ck));
        $hit = $st->fetchColumn();
        if ($hit) { echo '<p><a class="btn ghost" href="' . h(u_city($pref, $hit)) . '">' . h($pref . $hit) . 'の歯科医院をすべて見る</a></p>'; }
    }
} else {
    $sc = array();
    foreach ($db->query('SELECT spec, count(*) n FROM spec_idx GROUP BY spec') as $r) { $sc[$r['spec']] = (int)$r['n']; }
    echo '<h2>全国の歯科診療所</h2><div class="panel"><div class="grid">';
    echo '<div class="card"><div class="k">歯科診療所</div><div class="v">' . n($N_CLINICS) . '<span style="font-size:14px">件</span></div><div class="s">' . h($ASOF) . '</div></div>';
    foreach (array('小児歯科', '矯正歯科', '歯科口腔外科') as $s) {
        echo '<div class="card"><div class="k">' . h($s) . 'を届け出ている</div><div class="v">' . n(isset($sc[$s]) ? $sc[$s] : 0) . '<span style="font-size:14px">件</span></div><div class="s">1つの医院が複数の科を届け出ます</div></div>';
    }
    echo '</div><p class="src">医療情報ネットに報告している歯科診療所の数です。報告していない診療所は含まれません。</p></div>';
    echo '<h2>都道府県から探す</h2>';
    pref_links($db);
}
foot_html();
