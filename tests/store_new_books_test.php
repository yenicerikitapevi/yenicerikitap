<?php
/**
 * Sahafın yeni (sıfır) / ikinci el kitapları: ekleme formu, Excel kondisyonu, dükkân sayfasında "Yeni Kitaplar" bölümü.
 *   php tests/store_new_books_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/newbk-test-' . bin2hex(random_bytes(6));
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

require_once __DIR__ . '/../admin/isbn_helper/lib.php';
require_once __DIR__ . '/../_store_import.php';

// Birim: yeni kitap tanıma ve Excel kondisyon eşlemesi
check(book_is_new('Yeni') && book_is_new(' SIFIR ') && book_is_new('sıfır kitap') && book_is_new('YENİ'), 'book_is_new: Yeni / SIFIR / sıfır kitap / YENİ');
check(!book_is_new('Yeni Gibi') && !book_is_new('') && !book_is_new(null) && !book_is_new('Çok İyi'), 'book_is_new: Yeni Gibi ve ikinci el kondisyonları yeni değil');
check(si_condition('sıfır') === 'Yeni' && si_condition('YENİ') === 'Yeni', 'Excel: "sıfır"/"YENİ" → Yeni');
check(si_condition('yeni gibi') === 'Yeni Gibi' && si_condition('cok iyi') === 'Çok İyi' && si_condition('orta') === 'İyi', 'Excel: ikinci el kondisyonları eskisi gibi');
check(book_condition_choices()[0] === 'Yeni' && in_array('Zayıf', book_condition_choices(), true), 'seçenekler: Yeni + ikinci el kondisyonları');

$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$mkstore = function ($name, $user) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES (?, ?, ?, ?, 1, 'approved')", [$name, $user, $user, password_hash('sahaf-sifre', PASSWORD_DEFAULT)]);
    return (int)db_last_id();
};
$sid = $mkstore('Deneme Sahaf', 'denemesahaf');
$sid2 = $mkstore('Eski Sahaf', 'eskisahaf');
$mkbook = function ($title, $store, $cond) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id, condition_text) VALUES (?, ?, ?, 100, 1, 'x.jpg', 1, ?, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $store, $cond]);
    return (int)db_last_id();
};
$mkbook('Eski Basım Roman', $sid, 'İyi');
$mkbook('Koşulsuz Kitap', $sid, null);
$mkbook('NK Sıfır Kitap', $sid, 'SIFIR');          // NadirKitap'tan gelmiş eski yazım da yeni sayılır
$mkbook('Yeni Gibi Kitap', $sid, 'Yeni Gibi');
$mkbook('Başka Dükkân Kitabı', $sid2, 'İyi');
// Eski yazımlar: sunucu ilk açıldığında bir kerelik "Yeni"ye çevrilir
$mkbook('Eski Yazım New', $sid2, 'New');
$mkbook('Eski Yazım Sıfır Kitap', $sid2, 'SIFIR KİTAP');
db_query("DELETE FROM settings WHERE setting_key = 'cond_new_normalized'");
$cat2 = (int)db_fetch("SELECT id FROM categories WHERE id <> ? LIMIT 1", [$cat])['id'];
db_query("UPDATE books SET category_id = ? WHERE title = 'Eski Basım Roman'", [$cat2]);

$port = 18000 + random_int(6001, 8000);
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

$field = function ($html, $name) { return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m) ? html_entity_decode($m[1]) : ''; };
$cond_of = function ($title) { $r = db_fetch("SELECT condition_text FROM books WHERE title = ?", [$title]); return $r ? $r['condition_text'] : 'YOK'; };

try {
    $j = [];
    $r = req($j, '/satici/login.php');
    req($j, '/satici/login.php', ['csrf' => $field($r['body'], 'csrf'), 'username' => 'denemesahaf', 'password' => 'sahaf-sifre']);
    $r = req($j, '/satici/kitap.php');
    check($r['code'] === 200 && strpos($r['body'], 'id="kindNew"') !== false && strpos($r['body'], 'id="kindUsed" value="ikinci" checked') !== false, 'ekleme formunda Yeni / İkinci El seçimi var (varsayılan İkinci El)');
    $tok = $field($r['body'], 'token');
    $base = ['token' => $tok, 'author' => 'Yazar Bir', 'publisher' => '', 'category_id' => $cat, 'isbn' => '', 'price' => '150', 'old_price' => '', 'stock' => '2', 'is_active' => '1'];

    $r = req($j, '/satici/kitap.php', $base + ['title' => 'Sıfır Roman', 'kind' => 'yeni', 'condition_text' => 'İyi']);
    check($r['code'] === 302 && $cond_of('Sıfır Roman') === 'Yeni', 'Yeni seçilince kondisyon "Yeni" yazıldı (ikinci el kondisyonu yok sayıldı)');
    check(strpos($r['loc'], 'tur=yeni') !== false, 'sonraki ekleme formu Yeni seçili açılıyor');
    $r = req($j, '/satici/kitap.php?kat=' . $cat . '&tur=yeni');
    check(strpos($r['body'], 'id="kindNew" value="yeni" checked') !== false && preg_match('/id="condBox"\s+hidden/', $r['body']) === 1, 'Yeni seçiliyken kondisyon kutusu gizli');

    req($j, '/satici/kitap.php', $base + ['title' => 'Okunmuş Roman', 'kind' => 'ikinci', 'condition_text' => 'Çok İyi']);
    check($cond_of('Okunmuş Roman') === 'Çok İyi', 'İkinci El + kondisyon kaydedildi');
    $r = req($j, '/satici/kitap.php', $base + ['title' => 'Hileli Roman', 'kind' => 'ikinci', 'condition_text' => 'Yeni']);
    check($cond_of('Hileli Roman') === null, 'İkinci El seçiliyken "Yeni" kondisyonu kabul edilmez');
    $r = req($j, '/satici/kitap.php', $base + ['title' => 'Türsüz Roman', 'kind' => 'bilinmez', 'condition_text' => '']);
    check($cond_of('Türsüz Roman') === 'YOK' && strpos($r['body'], 'yeni mi ikinci el mi') !== false, 'geçersiz tür: kaydedilmedi, uyarı gösterildi');

    $nid = (int)db_fetch("SELECT id FROM books WHERE title = 'Sıfır Roman'")['id'];
    $r = req($j, '/satici/kitap.php?id=' . $nid);
    check(strpos($r['body'], 'id="kindNew" value="yeni" checked') !== false, 'düzenlemede yeni kitap Yeni seçili açılıyor');
    req($j, '/satici/kitap.php?id=' . $nid, ['id' => $nid, 'title' => 'Sıfır Roman', 'kind' => 'ikinci', 'condition_text' => 'Yeni Gibi'] + $base);
    check($cond_of('Sıfır Roman') === 'Yeni Gibi', 'düzenlemede İkinci El\'e çevrilebiliyor');
    req($j, '/satici/kitap.php?id=' . $nid, ['id' => $nid, 'title' => 'Sıfır Roman', 'kind' => 'yeni', 'condition_text' => 'Yeni Gibi'] + $base);
    check($cond_of('Sıfır Roman') === 'Yeni', 'düzenlemede tekrar Yeni yapılabiliyor');

    // Dükkân sayfası
    $v = [];
    $r = req($v, '/magaza.php?s=denemesahaf');
    check(strpos($r['body'], 'Yeni Kitaplar') !== false && strpos($r['body'], 'İkinci El Kitaplar') !== false, 'dükkân sayfasında Yeni Kitaplar / İkinci El bölümleri');
    check(preg_match('/Yeni Kitaplar<\/span>\s*<span class="badge bg-success">2</', $r['body']) === 1, 'Yeni Kitaplar sayısı 2 (formdan + NK "SIFIR")');
    check(substr_count($r['body'], '<i class="bi bi-stars me-1"></i>Yeni</span>') === 2, 'kartlarda 2 "Yeni" etiketi');
    $r = req($v, '/magaza.php?s=denemesahaf&tur=yeni');
    check(strpos($r['body'], 'Sıfır Roman') !== false && strpos($r['body'], 'NK Sıfır Kitap') !== false && strpos($r['body'], 'Eski Basım Roman') === false
        && strpos($r['body'], 'Yeni Gibi Kitap') === false && strpos($r['body'], 'Okunmuş Roman') === false, 'Yeni Kitaplar: yalnızca yeni kitaplar (Yeni Gibi hariç)');
    check(strpos($r['body'], 'noindex') !== false && strpos($r['body'], 'name="tur" value="yeni"') !== false, 'Yeni Kitaplar: noindex, arama formu bölümü koruyor');
    $r = req($v, '/magaza.php?s=denemesahaf&tur=ikinci');
    check(strpos($r['body'], 'Eski Basım Roman') !== false && strpos($r['body'], 'Koşulsuz Kitap') !== false && strpos($r['body'], 'Yeni Gibi Kitap') !== false
        && strpos($r['body'], 'Sıfır Roman') === false && strpos($r['body'], 'NK Sıfır Kitap') === false, 'İkinci El: kondisyonsuz ve Yeni Gibi dahil, yeniler hariç');
    $r = req($v, '/magaza.php?s=denemesahaf&tur=yeni&q=' . rawurlencode('roman'));
    check(strpos($r['body'], 'Sıfır Roman') !== false && strpos($r['body'], 'NK Sıfır Kitap') === false, 'Yeni Kitaplar içinde arama');
    check(db_fetch("SELECT condition_text FROM books WHERE title = 'Eski Yazım New'")['condition_text'] === 'Yeni'
        && db_fetch("SELECT condition_text FROM books WHERE title = 'Eski Yazım Sıfır Kitap'")['condition_text'] === 'Yeni'
        && db_fetch("SELECT condition_text FROM books WHERE title = 'Eski Basım Roman'")['condition_text'] === 'İyi', 'eski yeni-kitap yazımları bir kerelik "Yeni" yapıldı, diğerleri değişmedi');
    $r = req($v, '/magaza.php?s=eskisahaf&tur=yeni');
    check(strpos($r['body'], 'Eski Yazım New') !== false && strpos($r['body'], 'Başka Dükkân Kitabı') === false, 'düzeltilen eski yazımlar Yeni Kitaplar\'da');
    $mk3 = $mkstore('Boş Sahaf', 'bossahaf');
    $mkbook('Tek Kitap', $mk3, 'İyi');
    $r = req($v, '/magaza.php?s=bossahaf');
    check(strpos($r['body'], 'Kitap Türü') === false, 'yeni kitabı olmayan dükkânda bölüm gösterilmiyor');
    // Kategori seçiliyken sayılar o kategoriye göre; kategoride yeni yoksa dükkân geneli (kategorisiz bağlantı)
    $r = req($v, '/magaza.php?s=denemesahaf&cat=' . $cat);
    check(preg_match('/Yeni Kitaplar<\/span>\s*<span class="badge bg-success">2</', $r['body']) === 1 && preg_match('/tur=yeni&amp;cat=' . $cat . '/', $r['body']) === 1, 'kategori seçili: sayı ve bağlantı o kategoriye göre');
    $r = req($v, '/magaza.php?s=denemesahaf&cat=' . $cat2 . '&q=roman&sort=price_asc');
    check(preg_match('/href="magaza.php\?s=denemesahaf&amp;tur=yeni&amp;q=roman&amp;sort=price_asc"/', $r['body']) === 1, 'kategoride yeni yok: dükkân geneli bağlantı, arama ve sıralama korunuyor');
    $r = req($v, '/magaza.php?s=denemesahaf&tur=xyz');
    check($r['code'] === 200 && strpos($r['body'], 'Eski Basım Roman') !== false && strpos($r['body'], 'Sıfır Roman') !== false, 'geçersiz tür: bütün kitaplar');

    // Kitap sayfası
    $page_of = function ($id) use (&$v) { return req($v, '/detail.php?slug=' . rawurlencode(db_fetch("SELECT slug FROM books WHERE id = ?", [$id])['slug'])); };
    $r = $page_of($nid);
    check(strpos($r['body'], 'Yeni / Sıfır</span>') !== false && strpos($r['body'], 'KONDİSYON DURUMUNA DİKKAT') === false, 'yeni kitap sayfası: "Yeni / Sıfır" etiketi, kondisyon rehberi yok');
    check(strpos($r['body'], 'schema.org/NewCondition') !== false && strpos($r['body'], 'UsedCondition') === false, 'yeni sahaf kitabı yapısal veride NewCondition');
    $uid = (int)db_fetch("SELECT id FROM books WHERE title = 'Eski Basım Roman'")['id'];
    $r = $page_of($uid);
    check(strpos($r['body'], 'Yeni / Sıfır</span>') === false && strpos($r['body'], '>İkinci El') !== false && strpos($r['body'], 'KONDİSYON DURUMUNA DİKKAT') !== false && strpos($r['body'], 'schema.org/UsedCondition') !== false, 'ikinci el kitap sayfası eskisi gibi (UsedCondition)');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
