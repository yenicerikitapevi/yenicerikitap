<?php
/**
 * Site raporu düzeltmeleri: kategori sıralama, sayfalama, kargo satırı, alt bilgi, sahaf başvuru bağlantısı, başlık kısaltma.
 *   php tests/site_fixes_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/sitefix-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
mkdir($root . '/sess', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';

$fails = 0;
function check($ok, string $msg): void {
    global $fails;
    echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n";
    if (!$ok) $fails++;
}

// Birim: başlık kelime ortasında kesilmez
$t = seo_title('Osmanlı İmparatorluğunda Gündelik Hayat ve Kültürel Dönüşümler Üzerine');
$main = mb_substr($t, 0, mb_strpos($t, '…'));
check(mb_strlen($t) <= 60 && str_ends_with($t, '| ' . SEO_BRAND), 'seo_title 60 karakteri aşmaz: ' . $t);
check(str_contains('Osmanlı İmparatorluğunda Gündelik Hayat ve Kültürel Dönüşümler Üzerine ', $main . ' '), 'seo_title kelime sınırında keser: "' . $main . '"');
$ru = seo_title('Толковый словарь и новый мир: Энциклопедический справочник');
$fr = seo_title('Dictionnaire de la langue française À Ó Encyclopédique complète');
check(mb_check_encoding($ru, 'UTF-8') && mb_check_encoding($fr, 'UTF-8'), 'seo_title çok baytlı harfleri bozmaz');
check(str_starts_with(seo_title(str_repeat('—', 70)), '—'), 'seo_title yalnızca tirelerden oluşan başlıkta boş kalmaz');
check(seo_title('Kısa Başlık') === 'Kısa Başlık | ' . SEO_BRAND, 'kısa başlık olduğu gibi');

// Veri: bir kategori, fiyat ve indirimleri farklı kitaplar
db_query("INSERT INTO categories (name, slug) VALUES ('Test Sıralama', 'test-siralama')");
$cat = (int)db_last_id();
$mk = function ($title, $price, $old) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, old_price, stock, cover_image, is_active) VALUES (?, ?, ?, ?, ?, 1, 'x.jpg', 1)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $price, $old]);
    return (int)db_last_id();
};
$mk('Bravo Kitap', 50, null);
$mk('Alfa Kitap', 200, 250);    // %20 indirim
$mk('Charlie Kitap', 120, 240); // %50 indirim
$mk('Şeker Portakalı', 60, null);
$mk('Zaman Kitap', 61, null);
$mk('çiçek Kitap', 62, null);
$mk('Cem Kitap', 63, null);
for ($i = 0; $i < 40; $i++) $mk('Zz Dolgu ' . $i, 300 + $i, null);
db_query("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('shipping_options', ?)", [json_encode([['carrier' => 'ptt', 'price' => 100]])]);
db_query("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('shipping_free_limit', '750')");

$port = 18000 + random_int(8001, 9500);
$env = ['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => $root . '/x.db', 'UPLOAD_DIR' => $root . '/up', 'PHP_CLI_SERVER_WORKERS' => '2', 'PATH' => getenv('PATH')];
$srv = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sess', '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/srv.log', 'w'], 2 => ['file', $root . '/srv.log', 'a']], $pipes, null, $env);
usleep(700000);

/** Basit tarayıcı: çerezleri (ad → değer) tutar; yol kısıtını test için önemsemez, yalnızca Set-Cookie'yi uygular */
function req(array &$jar, string $path, ?array $post = null): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $cookie = implode('; ', array_map(fn($k, $v) => $k . '=' . $v, array_keys($jar), $jar));
    $set = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $cookie !== '' ? ['Cookie: ' . $cookie] : [],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$set) {
            if (stripos($l, 'set-cookie:') === 0) $set[] = trim(substr($l, 11));
            return strlen($l);
        }]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    foreach ($set as $sc) {
        [$kv] = explode(';', $sc, 2);
        [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
        if ($v === '' || $v === 'deleted' || preg_match('/expires=[^;]*1970|max-age=0\b/i', $sc)) unset($jar[$k]); else $jar[$k] = urldecode($v);
    }
    return ['code' => $code, 'body' => $body, 'loc' => $loc, 'set' => $set];
}


$order = function ($html) { preg_match_all('/(Alfa|Bravo|Charlie) Kitap/u', $html, $m); return implode(',', array_values(array_unique($m[1]))); };

try {
    $j = [];
    $r = req($j, '/category.php?slug=test-siralama&sirala=fiyat-artan');
    check($r['code'] === 200 && str_starts_with($order($r['body']), 'Bravo,Charlie,Alfa'), 'fiyat artan: Bravo, Charlie, Alfa (' . $order($r['body']) . ')');
    check(str_contains($r['body'], 'noindex'), 'sıralı sayfa noindex');
    check(str_contains($r['body'], '<option value="fiyat-artan" selected'), 'seçili sıralama işaretli');
    check(preg_match('/<span class="page-link[^"]*">&laquo; Önceki<\/span>/', $r['body']) && str_contains($r['body'], 'sirala=fiyat-artan&amp;page=2" rel="next"'), 'ilk sayfada Önceki bağlantı değil; Sonraki sıralamayı korur');
    $r = req($j, '/category.php?slug=test-siralama&sirala=indirim');
    check(str_starts_with($order($r['body']), 'Charlie,Alfa'), 'indirim oranı: Charlie (%50), Alfa (%20)');
    $r = req($j, '/category.php?slug=test-siralama&sirala=ad');
    preg_match_all('/(Şeker Portakalı|Zaman Kitap|çiçek Kitap|Cem Kitap)/u', $r['body'], $m);
    $tro = implode(',', array_values(array_unique($m[1])));
    check($tro === 'Cem Kitap,çiçek Kitap,Şeker Portakalı,Zaman Kitap', 'A-Z Türkçe alfabeye göre: ' . $tro);
    $r = req($j, '/category.php?slug=test-siralama&sirala=ad&page=2');
    check(preg_match('/<span class="page-link[^"]*">Sonraki &raquo;<\/span>/', $r['body']) && str_contains($r['body'], 'rel="prev"'), 'son sayfada Sonraki bağlantı değil');
    $r = req($j, '/category.php?slug=test-siralama&sirala=gecersiz');
    check($r['code'] === 200 && !str_contains($r['body'], 'noindex'), 'geçersiz sıralama yok sayılır');
    $r = req($j, '/category.php?id=' . $cat . '&q=Kitap&sirala=fiyat-azalan');
    check(str_contains($r['body'], 'name="id" value="' . $cat . '"'), 'kategori içi aramada sıralama formu kategoriyi korur');

    // Alt bilgi, kategori menüsü, ödeme rozetleri
    $r = req($j, '/index.php');
    check(!str_contains($r['body'], 'saf PHP'), 'alt bilgide "saf PHP e-ticaret" yazısı yok');
    check(!str_contains($r['body'], 'Eşleşen kategori yok.</div>'), '"Eşleşen kategori yok" metni sayfada hazır durmuyor');
    check(!str_contains($r['body'], 'Havale / EFT') && str_contains($r['body'], '256-bit SSL'), 'ödeme rozetleri anasayfada (Havale/EFT kapalıyken rozeti yok)');
    $r = req($j, '/blog.php');
    check(str_contains($r['body'], '256-bit SSL') && !str_contains($r['body'], 'saf PHP'), 'ödeme rozetleri ortak alt bilgide (blog)');
    $r = req($j, '/magaza.php');
    check(substr_count($r['body'], 'href="satici/kayit.php"') >= 2, 'sahaflar sayfasında başvuru bağlantıları');


    // Ürün sayfası kargo satırı
    $bid = (int)db_fetch("SELECT id FROM books WHERE title = 'Bravo Kitap'")['id'];
    $r = req($j, '/detail.php?slug=' . rawurlencode(db_fetch("SELECT slug FROM books WHERE id = ?", [$bid])['slug']));
    check(str_contains($r['body'], 'Kargo ₺100,00 (PTT Kargo) · <b>₺750,00 ve üzeri ücretsiz</b>'), 'kargo satırı: ücret, firma ve ücretsiz sınırı');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
