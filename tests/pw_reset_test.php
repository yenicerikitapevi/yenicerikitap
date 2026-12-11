<?php
/**
 * "Şifremi unuttum" (_pw_reset.php) HTTP testi: geçici SQLite + php -S, çerezler curl ile elle taşınır.
 *   php tests/pw_reset_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/pwreset-test-' . bin2hex(random_bytes(6));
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

$suser = 'hatirla' . bin2hex(random_bytes(3));
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status, email) VALUES (?, ?, ?, ?, 1, 'approved', ?)",
    ['Hatırla Sahaf', $suser, $suser, password_hash('gizli-sifre', PASSWORD_DEFAULT), $suser . '@example.com']);
$sid = (int)db_last_id();
$cmail = 'm' . bin2hex(random_bytes(3)) . '@example.com';
db_query("INSERT INTO users (name, email, password_hash, role, status) VALUES ('Müşteri Deneme', ?, ?, 'customer', 'active')",
    [$cmail, password_hash('musteri-sifre', PASSWORD_DEFAULT)]);
$uid = (int)db_last_id();

$port = 18000 + random_int(4001, 6000);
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
/** Satıcı girişi: önce formu açıp CSRF anahtarını alır */
function slogin(array &$jar, array $post): array {
    $r = req($jar, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    return req($jar, '/satici/login.php', $post + ['csrf' => $m[1] ?? '']);
}
function drop_session(array &$jar): void { unset($jar['PHPSESSID']); } // tarayıcı kapandı / oturum düştü


function form(array &$jar, string $path): string {
    $r = req($jar, $path);
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    return $m[1] ?? '';
}
$admin = db_fetch("SELECT * FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");

try {
    // --- İstek: hesap var / yok aynı mesaj, yalnızca var olana bağlantı kaydı ---
    $b = [];
    $r = req($b, '/satici/sifre.php');
    check($r['code'] === 200 && strpos($r['body'], 'name="ident"') !== false, 'satıcı şifremi unuttum sayfası açılıyor');
    $c = form($b, '/satici/sifre.php');
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => strtoupper($suser)]);
    $msg_ok = strpos($r['body'], 'şifre yenileme bağlantısı gönderildi') !== false;
    $row = db_fetch("SELECT reset_token_hash, reset_expires FROM stores WHERE id = ?", [$sid]);
    check($msg_ok && !empty($row['reset_token_hash']) && strtotime($row['reset_expires']) > time() + 3500, 'kullanıcı adıyla istek: 1 saatlik bağlantı oluşturuldu');
    $first = $row['reset_token_hash'];
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => $suser . '@example.com']);
    check(db_fetch("SELECT reset_token_hash FROM stores WHERE id = ?", [$sid])['reset_token_hash'] === $first, '2 dakika içinde ikinci istek yeni e-posta göndermiyor');
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'olmayan-kullanici']);
    check(strpos($r['body'], 'şifre yenileme bağlantısı gönderildi') !== false, 'olmayan hesapta da aynı mesaj (hesap varlığı belli edilmez)');
    $r = req($b, '/satici/sifre.php', ['csrf' => 'yanlis', 'ident' => $suser]);
    check(strpos($r['body'], 'Oturum süresi doldu') !== false, 'CSRF anahtarı olmadan istek reddedildi');
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'x1']);
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'x2']);
    $r = req($b, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'x3']);
    check(strpos($r['body'], 'Çok fazla deneme') !== false, 'aynı oturumdan 5 istekten sonra sınır');

    // Pasif mağazaya bağlantı gönderilmez
    db_query("UPDATE stores SET is_active = 0, reset_token_hash = NULL, reset_expires = NULL WHERE id = ?", [$sid]);
    $b2 = [];
    $c2 = form($b2, '/satici/sifre.php');
    req($b2, '/satici/sifre.php', ['csrf' => $c2, 'ident' => $suser]);
    check(empty(db_fetch("SELECT reset_token_hash FROM stores WHERE id = ?", [$sid])['reset_token_hash']), 'pasif mağazaya bağlantı oluşturulmadı');
    db_query("UPDATE stores SET is_active = 1 WHERE id = ?", [$sid]);

    // --- Yeni şifre ---
    // Başka bir yerde açık kalmış satıcı oturumu (ör. şifreyi bilen biri)
    $live = [];
    $r = req($live, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    req($live, '/satici/login.php', ['csrf' => $m[1], 'username' => $suser, 'password' => 'gizli-sifre']);
    $r = req($live, '/satici/index.php');
    check($r['code'] === 200, 'eski şifreyle açılmış satıcı oturumu çalışıyor');
    $raw = bin2hex(random_bytes(24));
    db_query("UPDATE stores SET reset_token_hash = ?, reset_expires = ? WHERE id = ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() + 3600), $sid]);
    $b = [];
    $r = req($b, '/satici/sifre.php?t=' . $raw);
    check(strpos($r['body'], 'name="password2"') !== false, 'geçerli bağlantı yeni şifre formunu açıyor');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    $r = req($b, '/satici/sifre.php?t=' . $raw, ['csrf' => $m[1], 't' => $raw, 'password' => 'kisa', 'password2' => 'kisa']);
    check(strpos($r['body'], 'en az 8') !== false, 'kısa şifre reddedildi');
    $r = req($b, '/satici/sifre.php?t=' . $raw, ['csrf' => $m[1], 't' => $raw, 'password' => 'yepyeni-sifre', 'password2' => 'yepyeni-sifre']);
    $st = db_fetch("SELECT * FROM stores WHERE id = ?", [$sid]);
    check(strpos($r['body'], 'Yeni şifreniz kaydedildi') !== false && password_verify('yepyeni-sifre', $st['password_hash']) && empty($st['reset_token_hash']), 'yeni şifre kaydedildi, bağlantı silindi');
    $r = req($b, '/satici/sifre.php?t=' . $raw);
    check(strpos($r['body'], 'süresi dolmuş ya da daha önce kullanılmış') !== false, 'bağlantı ikinci kez kullanılamıyor');
    $l = [];
    $r = req($l, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    $r = req($l, '/satici/login.php', ['csrf' => $m[1], 'username' => $suser, 'password' => 'yepyeni-sifre']);
    check($r['code'] === 302, 'yeni şifreyle satıcı girişi çalışıyor');
    $r = req($live, '/satici/index.php');
    check($r['code'] === 302 && strpos($r['loc'], 'login.php') !== false, 'şifre yenilenince eski satıcı oturumu düştü');
    $r = req($l, '/satici/index.php');
    check($r['code'] === 200, 'yeni şifreyle açılan oturum açık kalıyor');

    // Süresi geçmiş bağlantı
    $raw = bin2hex(random_bytes(24));
    db_query("UPDATE stores SET reset_token_hash = ?, reset_expires = ? WHERE id = ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() - 5), $sid]);
    $r = req($b, '/satici/sifre.php?t=' . $raw);
    check(strpos($r['body'], 'süresi dolmuş') !== false && strpos($r['body'], 'name="password2"') === false, 'süresi geçmiş bağlantı form açmıyor');

    // --- Yönetici ---
    db_query("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash('yonetici-eski-1', PASSWORD_DEFAULT), $admin['id']]);
    $al = [];
    $r = req($al, '/admin/login.php', ['email' => $admin['email'], 'password' => 'yonetici-eski-1']);
    $r = req($al, '/admin/index.php?p=FrontPage');
    check($r['code'] === 200, 'yönetici oturumu açık');
    $a = [];
    $r = req($a, '/admin/login.php');
    check(strpos($r['body'], 'href="sifre.php"') !== false, 'yönetici girişinde "Şifremi unuttum" bağlantısı var');
    $c = form($a, '/admin/sifre.php');
    req($a, '/admin/sifre.php', ['csrf' => $c, 'ident' => $admin['email']]);
    check(!empty(db_fetch("SELECT reset_token_hash FROM users WHERE id = ?", [$admin['id']])['reset_token_hash']), 'yönetici e-postasıyla istek: bağlantı oluşturuldu');
    $raw = bin2hex(random_bytes(24));
    db_query("UPDATE users SET reset_token_hash = ?, reset_expires = ? WHERE id = ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() + 3600), $admin['id']]);
    $r = req($a, '/admin/sifre.php?t=' . $raw);
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    req($a, '/admin/sifre.php?t=' . $raw, ['csrf' => $m[1], 't' => $raw, 'password' => 'yonetici-yeni-1', 'password2' => 'yonetici-yeni-1']);
    check(password_verify('yonetici-yeni-1', db_fetch("SELECT password_hash FROM users WHERE id = ?", [$admin['id']])['password_hash']), 'yönetici yeni şifresi kaydedildi');
    $r = req($al, '/admin/index.php?p=FrontPage');
    check($r['code'] === 302 && strpos($r['loc'], 'login.php') !== false, 'şifre yenilenince eski yönetici oturumu düştü');
    // Müşteri bağlantısı yönetici sayfasında işe yaramaz
    $raw = bin2hex(random_bytes(24));
    db_query("UPDATE users SET reset_token_hash = ?, reset_expires = ? WHERE id = ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() + 3600), $uid]);
    $r = req($a, '/admin/sifre.php?t=' . $raw);
    check(strpos($r['body'], 'name="password2"') === false, 'müşteri bağlantısı yönetici şifre sayfasında geçersiz');
} finally {
    proc_terminate($srv);
}

echo $fails ? "\n{$fails} denetim KALDI\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
