<?php
/**
 * Kitapların Efendisi'nin kitaplarını bir dükkâna taşıma ve geri alma (yönetim paneli → Alt Dükkanlar).
 *   php tests/store_transfer_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/xfer-test-' . bin2hex(random_bytes(6));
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

db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);
// Örnek verideki kitaplar temizlenir; senaryo kendi kitaplarıyla kurulur
db_query("DELETE FROM book_showcase");
db_query("DELETE FROM books");
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$mkstore = function ($name, $user, $active, $status) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES (?, ?, ?, 'x', ?, ?)", [$name, $user, $user, $active, $status]);
    return (int)db_last_id();
};
$yen = $mkstore('Yeniçeri Kitabevi', 'yenicerikitabevi', 0, 'pending');
$umay = $mkstore('Umay Sahaf', 'umay', 1, 'approved');
$mk = function ($title, $store, $active, $cond) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id, condition_text) VALUES (?, ?, ?, 100, 3, 'x.jpg', ?, ?, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $active, $store, $cond]);
    return (int)db_last_id();
};
$h1 = $mk('Ev Kitabı Bir', null, 1, null);
$h2 = $mk('Ev Kitabı İki', null, 1, 'İyi');
$h3 = $mk('Ev Kitabı Pasif', null, 0, null);
$u1 = $mk('Umay Kitabı', $umay, 1, 'İyi');
db_query("INSERT INTO book_questions (store_id, book_id, name, email, message) VALUES (NULL, ?, 'A', 'a@x.com', 'Var mı?')", [$h1]);
$qid = (int)db_last_id();
db_query("INSERT INTO book_questions (store_id, book_id, name, email, message, reply) VALUES (NULL, ?, 'B', 'b@x.com', 'Eski soru', 'Var')", [$h1]);
$qold = (int)db_last_id();
db_query("INSERT INTO campaigns (name, type, scope_type, value, is_active) VALUES ('Ana mağaza %10', 'percent', 'main_store', 10, 1)");
get_settings(true);

// Kitap kartındaki başlık (Sahaflarımız bölümündeki kapak alt yazısı sayılmaz)
$card = function ($html, $title) { return (bool)preg_match('/>\s*' . preg_quote($title, '/') . '\s*</u', $html); };
$book = function ($id) { return db_fetch("SELECT store_id, condition_text, is_active FROM books WHERE id = ?", [$id]); };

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


$field = function ($html, $name) { return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m) ? html_entity_decode($m[1]) : ''; };

try {
    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);

    // Onaysız dükkâna taşınmaz
    $r = req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen);
    check($r['code'] === 200 && str_contains($r['body'], 'onaylı ve aktif değil'), 'onaysız dükkân için uyarı gösterildi');
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'TAŞI']);
    check($book($h1)['store_id'] === null, 'onaysız dükkâna kitap taşınmadı');

    // Ana sayfa taşımadan önce ev kitabını gösteriyor
    $v = [];
    $home = req($v, '/index.php')['body'];
    check($card($home, 'Ev Kitabı Bir') && !$card($home, 'Umay Kitabı'), 'taşımadan önce ana sayfa: yalnızca ana mağaza kitapları');

    db_query("UPDATE stores SET is_active = 1, approval_status = 'approved' WHERE id = ?", [$yen]);
    $r = req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen);
    check(str_contains($r['body'], '<b>2</b> satıştaki kitap taşınacak') && str_contains($r['body'], '<b>1</b> kitap şimdiye kadar yeni'), 'önizleme: 2 satıştaki kitap, 1 kondisyonsuz');
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'yanlış']);
    check($book($h1)['store_id'] === null, 'onay yazısı yanlışsa taşınmadı');

    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'taşı']);
    get_settings(true);
    check((int)$book($h1)['store_id'] === $yen && (int)$book($h2)['store_id'] === $yen, 'satıştaki iki kitap Yeniçeri Kitabevi\'ne taşındı');
    check($book($h3)['store_id'] === null, 'satışta olmayan kitap yerinde kaldı');
    check((int)$book($u1)['store_id'] === $umay, 'başka dükkânın kitabına dokunulmadı');
    check($book($h1)['condition_text'] === 'Yeni' && $book($h2)['condition_text'] === 'İyi', 'kondisyonsuz kitaba "Yeni" yazıldı, kondisyonlu korundu');
    check((int)db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qid])['store_id'] === $yen
        && db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qold])['store_id'] === null, 'yanıt bekleyen soru dükkâna geçti, yanıtlanmış soru yerinde');
    check(home_store_id() === $yen, 'dükkân ana dükkân oldu');

    $home = req($v, '/index.php')['body'];
    check($card($home, 'Ev Kitabı Bir') && !$card($home, 'Umay Kitabı'), 'taşımadan sonra ana sayfa aynı kitapları gösteriyor, diğer sahaflar yok');
    $bk = db_fetch("SELECT id, title, price, stock, store_id, category_id, author_id, publisher_id FROM books WHERE id = ?", [$h1]);
    $camp = db_fetch("SELECT * FROM campaigns WHERE scope_type = 'main_store'");
    check(campaign_matches($camp, $bk) && !campaign_matches($camp, db_fetch("SELECT * FROM books WHERE id = ?", [$u1])), '"ana mağaza" kampanyası taşınan kitaplara uygulanmaya devam ediyor');
    $r = req($v, '/category.php?satici=yeniceri');
    check(str_contains($r['body'], 'Ev Kitabı Bir') && !str_contains($r['body'], 'Umay Kitabı'), 'kategori filtresi: "Kitapların Efendisi" taşınan kitapları içeriyor');
    $r = req($v, '/category.php?satici=sahaf');
    check(!str_contains($r['body'], 'Ev Kitabı Bir') && str_contains($r['body'], 'Umay Kitabı'), 'kategori filtresi: "Sahaflar" yalnızca diğer dükkânlar');

    // Dükkân kapatılırsa ana sayfadan da düşer
    db_query("UPDATE stores SET is_active = 0 WHERE id = ?", [$yen]);
    $home = req($v, '/index.php')['body'];
    check(!$card($home, 'Ev Kitabı Bir'), 'pasif ana dükkânın kitapları ana sayfada görünmez');
    db_query("UPDATE stores SET is_active = 1 WHERE id = ?", [$yen]);

    // Geri al
    $r = req($a, '/admin/index.php?p=Stores');
    check(str_contains($r['body'], 'Taşımayı geri al'), 'listede geri alma seçeneği var');
    db_query("UPDATE books SET condition_text = 'Çok İyi' WHERE id = ?", [$h2]); // sahaf bu arada değiştirmiş olsun
    req($a, '/admin/index.php?p=Stores&action=transfer_undo', ['batch' => 'uydurma']);
    check((int)$book($h1)['store_id'] === $yen, 'yanlış toplu işlem kimliğiyle geri alınmadı');
    req($a, '/admin/index.php?p=Stores&action=transfer_undo', ['batch' => $field($r['body'], 'batch')]);
    get_settings(true);
    check($book($h1)['store_id'] === null && $book($h2)['store_id'] === null, 'geri alındı: kitaplar Kitapların Efendisi\'ne döndü');
    check($book($h1)['condition_text'] === null && $book($h2)['condition_text'] === 'Çok İyi', 'yazdığımız "Yeni" silindi, sonradan değişen kondisyon korundu');
    check(db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qid])['store_id'] === null, 'soru geri döndü');
    check(home_store_id() === 0, 'ana dükkân kaldırıldı');
    $r = req($a, '/admin/index.php?p=Stores');
    check(!str_contains($r['body'], 'Taşımayı geri al'), 'geri alındıktan sonra seçenek kayboldu');

    // Pasifleri de taşı
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'TAŞI', 'include_inactive' => '1']);
    check((int)$book($h3)['store_id'] === $yen && (int)$book($h3)['is_active'] === 0, 'isteğe bağlı: satışta olmayan kitap da taşındı (pasif kaldı)');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
