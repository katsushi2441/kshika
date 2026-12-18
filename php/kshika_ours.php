<?php
// kshika の当社の公開先（kurage.exbridge.jp）でだけ読む部分。配布 ZIP には入れない（make_zip.py の FILES に無い）。
// 当社の計測・当社への案内・会社概要を配布版に混ぜないため、kshika.php 本体から分けた（2026-12-19）。

/** 当社の計測（simpletrack） */
function ks_ours_head() {
    echo '<script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script>';
}

function ks_ours_partner_bar() {
    echo '<script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
}

/** ページの最後：関連するブログ記事（kurage.exbridge.jp の vibeblog_related.php） */
function ks_ours_foot() {
    if (@include_once __DIR__ . '/vibeblog_related.php') { echo vb_related(array('歯科', '医療', 'オープンデータ', '公開データ'), 'kshika'); }
}

/** ヘッダー右の当社への案内 */
function ks_ours_header_cta() {
    global $path;
    $hr = 'kshika-head';
    $op = preg_match('#^clinic/#', (string)$path) ? '#for-clinic'
        : 'https://exbridge.jp/contact.php?subject=' . rawurlencode('歯科医院の掲載・ITの相談') . '&amp;ref=' . $hr . '-contact#form';
    echo '<span class="hcta"><a class="hot"' . (strpos($op, 'contact.php') !== false ? ' rel="nofollow"' : '') . ' href="' . $op . '">医院の方へ</a>'
       . '<a href="https://exbridge.jp/ai-it-komon.html?ref=' . $hr . '-komon">AI-IT顧問</a>'
       . '<a href="https://kurage.exbridge.jp/reseller.html?ref=' . $hr . '-reseller">販売代理店募集</a></span>';
}

/** 医院ページ「この医院の方へ」の当社への案内 */
function ks_ours_clinic($c) {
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
