<?php
/**
 * Ana sayfa bölümleri: sahaflardan yeni eklenenler, sahaf şeridi (logolu), dergiler, kategori kartları, alt bilgi.
 *   php tests/home_sections_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/home-test-' . bin2hex(random_bytes(6));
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

require_once __DIR__ . '/../_home_sections.php';

// Saf fonksiyonlar
$rows = [];
foreach ([1, 1, 1, 2, 3, 1] as $i => $sid) $rows[] = ['id' => $i, 'store_id' => $sid];
$pick = home_diverse_pick($rows, 4, 2);
check(array_column($pick, 'id') === [0, 1, 3, 4], 'çeşitli seçim: aynı sahaftan en fazla 2');
check(count(home_diverse_pick($rows, 6, 1)) === 6, 'az sahaf varsa liste kalanlarla tamamlanır');
check(showcase_mix_ids([1, 2, 3, 4, 5, 6, 7], [1 => 9, 2 => 9, 3 => 9, 4 => 9, 5 => 0, 6 => 8, 7 => 9], 2) === [1, 2, 5, 6, 3, 4, 7], 'vitrin karıştırma: satıcılar sırayla');
check(home_store_initials('Umay Sahaf') === 'US' && home_store_initials('kuş') === 'K' && home_store_initials('ilk ışık') === 'İI' && home_store_initials('') === '?', 'baş harfler');

db_query("DELETE FROM book_showcase");
db_query("DELETE FROM books");
db_query("INSERT INTO categories (name, slug, parent_id) VALUES ('Dergiler', 'dergiler-t', NULL)");
$mag = (int)db_last_id();
db_query("INSERT INTO categories (name, slug, parent_id) VALUES ('Edebiyat (Dergi)', 'edebiyat-dergi-t', ?)", [$mag]);
$mag_sub = (int)db_last_id();
db_query("INSERT INTO categories (name, slug, parent_id) VALUES ('Tarihçe Ana', 'tarihce-ana-t', NULL)");
$tar = (int)db_last_id();
db_query("INSERT INTO categories (name, slug, parent_id) VALUES ('Osmanlı Alt', 'osmanli-alt-t', ?)", [$tar]);
$tar_sub = (int)db_last_id();
$mkstore = function ($name, $slug, $logo) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status, logo) VALUES (?, ?, ?, 'x', 1, 'approved', ?)", [$name, $slug, $slug, $logo]);
    return (int)db_last_id();
};
file_put_contents($root . '/up/logo_t.png', 'x');
$umay = $mkstore('Umay Sahaf', 'umay', 'logo_t.png');
$kus = $mkstore('Kuş Ene', 'kusene', null);
$mk = function ($title, $store, $cat, $cover = 'c.jpg') {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id) VALUES (?, ?, ?, 50, 1, ?, 1, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $cover, $store]);
};
$mk('Ev Kitabı', null, $tar);
$mk('Umay Romanı', $umay, $tar_sub);
$mk('Kuş Ene Kitabı', $kus, $tar_sub);
$mk('Kapaksız Sahaf Kitabı', $kus, $tar_sub, '');
$mk('Hayat Dergisi 1970', $umay, $mag_sub);
get_settings(true);

$port = 18000 + random_int(9501, 11000);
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
    $v = [];
    $r = req($v, '/index.php');
    $h = $r['body'];
    check($r['code'] === 200, 'ana sayfa açıldı');
    $sec = function ($id) use ($h) { $i = strpos($h, 'id="' . $id . '"'); if ($i === false) return ''; $j = strpos($h, '</section>', $i); return substr($h, $i, $j - $i); };
    $s1 = $sec('sahaflardan');
    check(str_contains($s1, 'Sahaflardan Yeni Eklenenler') && str_contains($s1, 'Umay Romanı') && str_contains($s1, 'Kuş Ene Kitabı'), 'sahaflardan yeni eklenenler şeridi');
    check(!str_contains($s1, 'Ev Kitabı<') && !str_contains($s1, 'Kapaksız Sahaf Kitabı'), 'şeritte ana mağaza ve kapaksız kitap yok');
    $s2 = $sec('dergiler');
    check(str_contains($s2, 'Hayat Dergisi 1970') && !str_contains($s2, 'Umay Romanı') && str_contains($s2, 'kategori/dergiler-t'), 'dergiler şeridi (alt kategori dahil)');
    check(str_contains($h, 'store-rail-track') && str_contains($h, 'alt="Umay Sahaf logosu"') && str_contains($h, 'cover.php?f=logo_t.png') && str_contains($h, '<span class="store-rail-initials">KE</span>'), 'sahaf şeridi: logo ve baş harfler');
    check(str_contains($h, 'Kategorileri Keşfedin') && str_contains($h, 'kategori/tarihce-ana-t') && str_contains($h, 'kategori/osmanli-alt-t') && str_contains($h, 'Daha Fazla'), 'kategori kartları alt kategorilerle');
    check(str_contains($h, 'Alıcı Rehberi') && str_contains($h, 'Satıcı Rehberi') && str_contains($h, 'satici/kayit.php') && str_contains($h, 'siparis-takip.php'), 'alt bilgi rehber sütunları');
    check(!preg_match('/Alt Dükkan/u', $h) && str_contains($h, '</i> Sahaflar</a>'), 'menüde "Alt Dükkan" yok, "Sahaflar" var');
    $m = req($v, '/magaza.php')['body'];
    check(!preg_match('/Alt Dükkan/u', $m), 'sahaflar sayfasında "Alt Dükkan" yok');
    // Önbellek: ikinci istek de aynı bölümleri gösterir
    check(str_contains(req($v, '/index.php')['body'], 'Umay Romanı'), 'önbellekten ikinci istek');
    // Vitrinler varsayılan olarak karışık: sahaf kitapları da (vitrin bölümünde)
    $vi = strpos($h, '<!-- KE-VITRIN-BASLA -->'); $vt = substr($h, $vi, strpos($h, '<!-- KE-VITRIN-BITIS -->') - $vi);
    check(str_contains($vt, 'Ev Kitabı') && preg_match('/(Umay Romanı|Kuş Ene Kitabı|Hayat Dergisi)/u', $vt), 'vitrinlerde ana mağaza ve sahaf kitapları karışık');
    // Önbellekteki kitap satılınca (stok 0) ana sayfada görünmez
    db_query("UPDATE books SET stock = 0 WHERE title = 'Umay Romanı'");
    $h2 = req($v, '/index.php')['body'];
    $i2 = strpos($h2, 'id="sahaflardan"'); $h2 = substr($h2, $i2, strpos($h2, '</section>', $i2) - $i2);
    check(!str_contains($h2, 'Umay Romanı') && str_contains($h2, 'Kuş Ene Kitabı'), 'satılan kitap önbellekten düşüldü');
    // Bir sahafın toplu aktarımı şeridi doldurmaz: sahaf başına en fazla 2
    for ($i = 0; $i < 6; $i++) $mk('Toplu Kuş ' . $i, $kus, $tar_sub);
    $rows = home_sections_build()['store_books'];
    $per = array_count_values(array_map(fn($r) => (int)$r['store_id'], $rows));
    check(($per[$kus] ?? 0) === 2 && isset($per[$umay]), 'sahaf başına en fazla 2 kitap');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
    exec('rm -rf ' . escapeshellarg($root));
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
