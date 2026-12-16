<?php
/**
 * Site kontrol raporu (16.12.2026) düzeltmeleri: ürün sayfasında Yeni / İkinci El rozeti, boş dükkân listede yok,
 * iletişim formunda KVKK satırı, teslimat sayfasında kargo firması ve doğru kargo ücreti.
 *   php tests/site_report_fixes_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = sys_get_temp_dir() . '/rep-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
mkdir($root . '/sess', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';
$fails = 0;
function check($ok, string $msg): void { global $fails; echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n"; if (!$ok) $fails++; }
function set_setting($k, $v) {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$k])) db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$v, $k]);
    else db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$k, $v]);
}
set_setting('shipping_options', json_encode([['carrier' => 'ptt', 'price' => 100]]));
set_setting('flat_shipping_cost', '29.90');
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES ('Dolu Sahaf', 'dolu', 'dolu', 'x', 1, 'approved')");
$dolu = (int)db_last_id();
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES ('Boş Test Dükkânı', 'bos', 'bos', 'x', 1, 'approved')");
$mk = function ($title, $store, $cond) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id, condition_text) VALUES (?, ?, ?, 100, 3, 'x.jpg', 1, ?, ?)", [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $store, $cond]);
    return db_fetch("SELECT slug FROM books WHERE id = ?", [db_last_id()])['slug'];
};
$house = $mk('Ev Kitabı', null, null);
$used = $mk('Sahaf İkinci El', $dolu, 'Çok İyi');
$new = $mk('Sahaf Sıfır', $dolu, 'Yeni');
$house_used = $mk('Ev İkinci El', null, 'Çok İyi');
get_settings(true);

$port = 18000 + random_int(14001, 15500);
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

try {
    $j = [];
    $r = req($j, '/detail.php?slug=' . rawurlencode($house));
    check(strpos($r['body'], 'Yeni / Sıfır</span>') !== false && strpos($r['body'], '>İkinci El') === false, 'Kitapların Efendisi kitabında "Yeni / Sıfır" rozeti');
    $r = req($j, '/detail.php?slug=' . rawurlencode($used));
    check(strpos($r['body'], 'İkinci El · Çok İyi</span>') !== false && strpos($r['body'], 'Yeni / Sıfır</span>') === false, 'Sahafın ikinci el kitabında "İkinci El · kondisyon" rozeti');
    $r = req($j, '/detail.php?slug=' . rawurlencode($new));
    check(strpos($r['body'], 'Yeni / Sıfır</span>') !== false, 'Sahafın yeni kitabında "Yeni / Sıfır" rozeti');
    $r = req($j, '/detail.php?slug=' . rawurlencode($house_used));
    check(strpos($r['body'], 'İkinci El · Çok İyi</span>') !== false && strpos($r['body'], 'Yeni / Sıfır</span>') === false, 'Kondisyonu "Çok İyi" girilmiş ev kitabı "Yeni" görünmez');
    $r = req($j, '/magaza.php');
    check(strpos($r['body'], 'Dolu Sahaf') !== false && strpos($r['body'], 'Boş Test Dükkânı') === false, 'Kitabı olmayan dükkân sahaflar listesinde görünmez');
    $r = req($j, '/magaza.php?s=bos');
    check($r['code'] === 200 && strpos($r['body'], 'Boş Test Dükkânı') !== false, 'Boş dükkânın kendi sayfası açık');
    $r = req($j, '/contact.php');
    check(strpos($r['body'], 'href="legal.php?p=kvkk"') !== false, 'İletişim formunda KVKK Aydınlatma Metni bağlantısı');
    $r = req($j, '/legal.php?p=teslimat-iade');
    check(strpos($r['body'], 'PTT Kargo ile yapılır') !== false && strpos($r['body'], '₺100,00 (PTT Kargo)') !== false && strpos($r['body'], '29,90') === false, 'Teslimat sayfası: kargo firması ve gerçek kargo ücreti');
    $r = req($j, '/legal.php?p=mesafeli-satis');
    check(strpos($r['body'], '₺100,00 (PTT Kargo)') !== false && strpos($r['body'], '29,90') === false, 'Sözleşmede gerçek kargo ücreti (eski sabit ücret değil)');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
    exec('rm -rf ' . escapeshellarg($root));
}
echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nHEPSİ GEÇTİ\n";
exit($fails ? 1 : 0);
