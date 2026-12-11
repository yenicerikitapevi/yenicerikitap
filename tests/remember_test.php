<?php
/**
 * "Beni hatırla" (_remember.php) HTTP testi: geçici SQLite + php -S, çerezler curl ile elle taşınır.
 *   php tests/remember_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/remember-test-' . bin2hex(random_bytes(6));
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
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES (?, ?, ?, ?, 1, 'approved')",
    ['Hatırla Sahaf', $suser, $suser, password_hash('gizli-sifre', PASSWORD_DEFAULT)]);
$sid = (int)db_last_id();
$cmail = 'm' . bin2hex(random_bytes(3)) . '@example.com';
db_query("INSERT INTO users (name, email, password_hash, role, status) VALUES ('Müşteri Deneme', ?, ?, 'customer', 'active')",
    [$cmail, password_hash('musteri-sifre', PASSWORD_DEFAULT)]);
$uid = (int)db_last_id();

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
/** Satıcı girişi: önce formu açıp CSRF anahtarını alır */
function slogin(array &$jar, array $post): array {
    $r = req($jar, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    return req($jar, '/satici/login.php', $post + ['csrf' => $m[1] ?? '']);
}
function drop_session(array &$jar): void { unset($jar['PHPSESSID']); } // tarayıcı kapandı / oturum düştü

try {
    // --- Satıcı ---
    $b = [];
    $r = req($b, '/satici/login.php');
    check(strpos($r['body'], 'href="sifre.php"') !== false, 'satıcı girişinde "Şifremi unuttum" bağlantısı var');
    check(strpos($r['body'], 'name="remember"') !== false && strpos($r['body'], 'Beni hatırla') !== false, 'satıcı girişinde "Beni hatırla" kutucuğu var');
    check(strpos($r['body'], 'id="remember" checked') === false, 'kutucuk varsayılan olarak işaretsiz');

    $r = slogin($b, ['username' => $suser, 'password' => 'gizli-sifre']);
    check($r['code'] === 302 && !isset($b['yk_rs']), 'işaretsiz giriş: kalıcı çerez yok');
    drop_session($b);
    $r = req($b, '/satici/index.php');
    check($r['code'] === 302 && strpos($r['loc'], 'login.php') !== false, 'işaretsiz: oturum düşünce yeniden giriş istenir');

    $b = [];
    $r = slogin($b, ['username' => $suser, 'password' => 'gizli-sifre', 'remember' => '1']);
    $sc = implode("\n", $r['set']);
    check(isset($b['yk_rs']) && preg_match('/^[0-9a-f]{24}:[0-9a-f]{64}$/', $b['yk_rs']), 'işaretli giriş: kalıcı çerez verildi');
    check(stripos($sc, 'yk_rs=') !== false && stripos($sc, 'httponly') !== false && stripos($sc, 'path=/satici/') !== false && stripos($sc, 'samesite=lax') !== false, 'çerez HttpOnly, SameSite=Lax, yalnızca /satici/');
    $row = db_fetch("SELECT * FROM remember_tokens WHERE kind = 'store' AND subject_id = ?", [$sid]);
    check($row && strpos($b['yk_rs'], $row['validator_hash']) === false && $row['validator_hash'] === hash('sha256', explode(':', $b['yk_rs'])[1]), 'veritabanında yalnızca doğrulayıcının özeti var');

    drop_session($b);
    $r = req($b, '/satici/index.php');
    check($r['code'] === 200 && strpos($r['body'], 'Hatırla Sahaf') !== false, 'oturum düşse de "beni hatırla" ile panel açılıyor');
    check(isset($b['PHPSESSID']), 'otomatik girişte yeni oturum açıldı');
    $saved = $b['yk_rs'];

    // İki sekme aynı anda: doğrulayıcı dönmediği için ikisi de girer
    $b2 = ['yk_rs' => $saved];
    $r = req($b2, '/satici/index.php');
    check($r['code'] === 200 && strpos($r['body'], 'Hatırla Sahaf') !== false, 'aynı çerezle ikinci sekme de giriyor');

    // Sahte doğrulayıcı
    $bad = ['yk_rs' => explode(':', $saved)[0] . ':' . str_repeat('0', 64)];
    $r = req($bad, '/satici/index.php');
    check($r['code'] === 302 && !isset($bad['yk_rs']), 'yanlış doğrulayıcı reddedildi, çerez silindi');
    check((bool)db_fetch("SELECT id FROM remember_tokens WHERE selector = ?", [explode(':', $saved)[0]]), 'yanlış deneme gerçek kaydı silmedi');

    // Mağaza pasif → otomatik giriş yok
    db_query("UPDATE stores SET is_active = 0 WHERE id = ?", [$sid]);
    $p = ['yk_rs' => $saved];
    $r = req($p, '/satici/index.php');
    check($r['code'] === 302 && !isset($p['yk_rs']), 'pasif mağaza: otomatik giriş yapılmadı, kayıt silindi');
    db_query("UPDATE stores SET is_active = 1 WHERE id = ?", [$sid]);

    // Şifre değişince eski kayıt geçersiz
    $b = [];
    slogin($b, ['username' => $suser, 'password' => 'gizli-sifre', 'remember' => '1']);
    $tok = $b['yk_rs'];
    db_query("UPDATE stores SET password_hash = ? WHERE id = ?", [password_hash('yeni-sifre', PASSWORD_DEFAULT), $sid]);
    $p = ['yk_rs' => $tok];
    $r = req($p, '/satici/index.php');
    check($r['code'] === 302, 'şifre değişince "beni hatırla" geçersiz');
    db_query("UPDATE stores SET password_hash = ? WHERE id = ?", [password_hash('gizli-sifre', PASSWORD_DEFAULT), $sid]);

    // Çıkış kaydı ve çerezi siler
    $b = [];
    slogin($b, ['username' => $suser, 'password' => 'gizli-sifre', 'remember' => '1']);
    $tok = $b['yk_rs'];
    $r = req($b, '/satici/logout.php');
    check(!isset($b['yk_rs']) && !db_fetch("SELECT id FROM remember_tokens WHERE selector = ?", [explode(':', $tok)[0]]), 'çıkış: çerez ve kayıt silindi');
    $p = ['yk_rs' => $tok];
    $r = req($p, '/satici/index.php');
    check($r['code'] === 302, 'çıkıştan sonra eski çerez giriş yaptırmıyor');

    // --- Müşteri ---
    $c = [];
    $r = req($c, '/hesap.php?a=giris');
    preg_match('/name="token" value="([^"]+)"/', $r['body'], $m);
    check(strpos($r['body'], 'name="remember"') !== false, 'müşteri girişinde "Beni hatırla" kutucuğu var');
    $r = req($c, '/hesap.php?a=giris', ['token' => $m[1] ?? '', 'email' => $cmail, 'password' => 'musteri-sifre', 'remember' => '1']);
    check($r['code'] === 302 && isset($c['yk_rc']), 'müşteri işaretli giriş: kalıcı çerez verildi');
    drop_session($c);
    $r = req($c, '/hesap.php');
    check($r['code'] === 200 && strpos($r['body'], $cmail) !== false, 'müşteri: oturum düşse de hesabım açılıyor');
    $r = req($c, '/hesap.php?a=cikis');
    check(!isset($c['yk_rc']) && !db_fetch("SELECT id FROM remember_tokens WHERE kind = 'customer' AND subject_id = ?", [$uid]), 'müşteri çıkışı: çerez ve kayıt silindi');
    drop_session($c);
    $r = req($c, '/hesap.php');
    check(strpos($r['body'], $cmail) === false, 'müşteri çıkıştan sonra girişli değil');

    // CSRF: başka siteden gelen (anahtarsız) satıcı girişi reddedilir, çerez verilmez
    $evil = [];
    $r = req($evil, '/satici/login.php', ['username' => $suser, 'password' => 'gizli-sifre', 'remember' => '1']);
    check($r['code'] === 200 && !isset($evil['yk_rs']) && strpos($r['body'], 'Oturum süresi doldu') !== false, 'anahtarsız (başka siteden) satıcı girişi reddedildi');

    // Aynı cihazda başka hesapla "beni hatırla"sız giriş eski çerezi siler
    $b = [];
    slogin($b, ['username' => $suser, 'password' => 'gizli-sifre', 'remember' => '1']);
    req($b, '/satici/logout.php');
    $b['yk_rs'] = $saved; // eski hesabın çerezi duruyor say
    slogin($b, ['username' => $suser, 'password' => 'gizli-sifre']);
    check(!isset($b['yk_rs']), 'işaretsiz girişte cihazdaki eski "beni hatırla" çerezi silindi');

    // Satıcı çerezi müşteri girişi yaptırmaz (tür ayrımı)
    $x = ['yk_rc' => $saved];
    $r = req($x, '/hesap.php');
    check(strpos($r['body'], $cmail) === false, 'satıcı çerezi müşteri hesabı açmıyor');
} finally {
    proc_terminate($srv);
}

echo $fails ? "\n{$fails} denetim KALDI\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
