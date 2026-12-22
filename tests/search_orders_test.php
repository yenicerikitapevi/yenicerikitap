<?php
/**
 * Arama (Türkçe harf duyarsız, _search.php), yazar sayfası arama çubuğu ve yönetici siparişlerinde dükkân rozeti/süzgeci.
 *   php tests/search_orders_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/search-test-' . bin2hex(random_bytes(6));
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

// Veri: Kitapların Efendisi kitabı + iki sahaf kitabı, Türkçe harfli yazar
db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
db_query("INSERT INTO authors (name, slug) VALUES ('İsmet Özel', 'ismet-ozel')");
$ia = (int)db_last_id();
db_query("INSERT INTO publishers (name, slug) VALUES ('Şule Yayınları', 'sule-yayinlari')");
$ip = (int)db_last_id();
$mkstore = function ($name) {
    $u = 'st' . bin2hex(random_bytes(3));
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES (?, ?, ?, 'x', 1, 'approved')", [$name, $u, $u]);
    return (int)db_last_id();
};
$s_umay = $mkstore('Umay Sahaf');
$s_kus = $mkstore('KUŞ ENE SAHAF');
$mkbook = function ($title, $store, $author = null, $pub = null, $isbn = null) use ($cat) {
    db_query("INSERT INTO books (title, slug, author_id, publisher_id, category_id, price, stock, cover_image, is_active, store_id, isbn) VALUES (?, ?, ?, ?, ?, 100, 1, 'x.jpg', 1, ?, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $author, $pub, $cat, $store, $isbn]);
    return (int)db_last_id();
};
$b1 = $mkbook('Cuma Mektupları I', $s_umay, $ia);
$b2 = $mkbook('Üç Mesele', null, $ia, $ip, '978-975-0001-11-1');
$b3 = $mkbook('Kalın Türk', $s_kus, $ia);
$b4 = $mkbook('Başka Kitap', $s_kus);
$b5 = $mkbook('Преступление и наказание', null);
$b6 = $mkbook('Gece &Ouml;yk&uuml;leri', null);
$mkorder = function ($no, array $books) {
    db_query("INSERT INTO orders (order_number, user_id, total_amount, status, payment_method) VALUES (?, 2, 100, 'Hazırlanıyor', 'Kredi Kartı')", [$no]);
    $oid = (int)db_last_id();
    foreach ($books as $b) db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 100, 100, (SELECT store_id FROM books WHERE id = ?))", [$oid, $b, $b]); // satıcı sipariş anında yazılır (checkout.php)
    return $oid;
};
$mkorder('YNC-TEST-UMAY', [$b1]);
$mkorder('YNC-TEST-EV', [$b2]);
$mkorder('YNC-TEST-KARMA', [$b2, $b3]);

$port = 18000 + random_int(2001, 4000);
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
    $b = [];
    $count = function ($html) { preg_match_all('/data-book-id="(\d+)"|href="[^"]*\/kitap\/b-[0-9a-f]+/', $html, $m); return count($m[0]); };
    foreach (['ismet özel', 'İSMET ÖZEL', 'ismet ozel', 'Ismet Ozel', 'ismet  özel!'] as $q) {
        $r = req($b, '/category.php?q=' . rawurlencode($q) . '&type=all');
        check($r['code'] === 200 && strpos($r['body'], 'Cuma Mektupları I') !== false && strpos($r['body'], 'Kalın Türk') !== false && strpos($r['body'], 'Üç Mesele') !== false
            && strpos($r['body'], 'Başka Kitap') === false, "arama \"{$q}\": İsmet Özel'in 3 kitabı, başka kitap yok");
    }
    $r = req($b, '/category.php?q=' . rawurlencode('özel kalın') . '&type=all');
    check(strpos($r['body'], 'Kalın Türk') !== false && strpos($r['body'], 'Cuma Mektupları') === false, 'arama: kelimeler birlikte (yazar + kitap adı)');
    $r = req($b, '/category.php?q=' . rawurlencode('cuma mektuplari') . '&type=book');
    check(strpos($r['body'], 'Cuma Mektupları I') !== false && strpos($r['body'], 'Kalın Türk') === false, 'arama: kitap adı türü, aksansız yazım');
    $r = req($b, '/category.php?q=' . rawurlencode('sule') . '&type=publisher');
    check(strpos($r['body'], 'Üç Mesele') !== false && strpos($r['body'], 'Kalın Türk') === false, 'arama: yayınevi türü');
    $r = req($b, '/category.php?q=' . rawurlencode('9789750001111') . '&type=all');
    check(strpos($r['body'], 'Üç Mesele') !== false, 'arama: tiresiz ISBN');
    $r = req($b, '/category.php?q=' . rawurlencode('ismet') . '&type=author');
    check(strpos($r['body'], 'Kalın Türk') !== false, 'arama: yazar türü, küçük harf');
    $r = req($b, '/category.php?q=' . rawurlencode('özel') . '&satici=yeniceri');
    check(strpos($r['body'], 'Üç Mesele') !== false && strpos($r['body'], 'Kalın Türk') === false, 'arama: satıcı süzgeci (Kitapların Efendisi) ile');
    $sl = db_fetch("SELECT slug FROM stores WHERE id = ?", [$s_kus])['slug'];
    $r = req($b, '/magaza.php?s=' . rawurlencode($sl) . '&q=' . rawurlencode('kalin turk'));
    check(strpos($r['body'], 'Kalın Türk') !== false && strpos($r['body'], 'Başka Kitap') === false, 'dükkân içi arama: Türkçe harf duyarsız');

    $r = req($b, '/category.php?q=' . rawurlencode('наказание'));
    check(strpos($r['body'], 'Преступление') !== false && strpos($r['body'], 'Kalın Türk') === false, 'arama: Kiril harfli kitap adı (bütün katalog değil)');
    $r = req($b, '/category.php?q=' . rawurlencode('!!!'));
    check($r['code'] === 200 && strpos($r['body'], 'Kalın Türk') === false && strpos($r['body'], 'Başka Kitap') === false, 'arama: yalnızca noktalama hiçbir kitap getirmiyor');
    $r = req($b, '/category.php?q=' . rawurlencode('öykü'));
    check(strpos($r['body'], 'Gece') !== false, 'arama: HTML varlıklı kayıt (&Ouml;) bulunuyor');
    $r = req($b, '/category.php?q=' . rawurlencode('cuma mektupları i'));
    check(strpos($r['body'], 'Cuma Mektupları I') !== false && strpos($r['body'], 'Kalın Türk') === false, 'arama: tek harfli kelime sonucu genişletmiyor');
    $r = req($b, '/category.php?q[]=x');
    check($r['code'] === 200, 'arama: dizi parametresi hata vermiyor');

    $r = req($b, '/yazar.php?slug=ismet-ozel');
    check($r['code'] === 200 && strpos($r['body'], 'name="q"') !== false && strpos($r['body'], 'action="category.php"') !== false, 'yazar sayfasında arama çubuğu var');
    check(strpos($r['body'], 'Kalın Türk') !== false, 'yazar sayfası kitapları gösteriyor');

    // Yönetici: siparişlerde dükkân rozetleri ve süzgeç
    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);
    $r = req($a, '/admin/index.php?p=Orders');
    check(preg_match('/class="nav-link active[^"]*"[^>]*href="index\.php\?p=Orders&status=%C3%96deme\+Bekliyor/', $r['body']) === 1
        && strpos($r['body'], 'href="index.php?p=Orders&status=all"') !== false, 'siparişler ilk açılışta "Ödeme Bekliyor" sekmesinde; "Tüm Siparişler" status=all');
    $r = req($a, '/admin/index.php?p=Orders&status=all');
    check($r['code'] === 200 && strpos($r['body'], 'YNC-TEST-KARMA') !== false, 'siparişler listesi açıldı');
    $row = function ($html, $no) { $i = strpos($html, $no); return $i === false ? '' : substr($html, $i, 1800); };
    $k = $row($r['body'], 'YNC-TEST-KARMA');
    check(strpos($k, 'KUŞ ENE SAHAF') !== false && strpos($k, 'Kitapların Efendisi') !== false, 'karma sipariş: iki dükkân rozeti');
    check(strpos($row($r['body'], 'YNC-TEST-UMAY'), 'Umay Sahaf') !== false, 'sahaf siparişi: dükkân rozeti');
    $r = req($a, '/admin/index.php?p=Orders&status=all&store=' . $s_kus);
    check(strpos($r['body'], 'YNC-TEST-KARMA') !== false && strpos($r['body'], 'YNC-TEST-UMAY') === false && strpos($r['body'], 'YNC-TEST-EV') === false, 'süzgeç: yalnızca Kuş Ene siparişleri');
    check(strpos($r['body'], '&amp;store=' . $s_kus) !== false || strpos($r['body'], '&store=' . $s_kus) !== false, 'süzgeç: durum sekmeleri dükkânı koruyor');
    $r = req($a, '/admin/index.php?p=Orders&status=all&store=house');
    check(strpos($r['body'], 'YNC-TEST-EV') !== false && strpos($r['body'], 'YNC-TEST-KARMA') !== false && strpos($r['body'], 'YNC-TEST-UMAY') === false, 'süzgeç: Kitapların Efendisi siparişleri');
    $r = req($a, '/admin/index.php?p=Orders&status=all&store=abc');
    check(strpos($r['body'], 'YNC-TEST-UMAY') !== false, 'süzgeç: geçersiz değer yok sayıldı');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
