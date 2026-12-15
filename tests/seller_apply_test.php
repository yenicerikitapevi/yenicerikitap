<?php
/**
 * Sahaf başvurusu: aynı vergi / TC numarasıyla ikinci dükkân başvurusu yapılabilir; aynı ad + numarayla bekleyen başvuru tekrarlanamaz.
 *   php tests/seller_apply_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/sapply-test-' . bin2hex(random_bytes(6));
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


// Geçerli test numaraları üret (sağlama haneleri hesaplanır)
function make_vkn(string $nine): string {
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $t = ((int)$nine[$i] + 9 - $i) % 10;
        $p = ($t * (2 ** (9 - $i))) % 9;
        if ($t !== 0 && $p === 0) $p = 9;
        $sum += $p;
    }
    return $nine . ((10 - ($sum % 10)) % 10);
}
function make_iban(string $bban): string { // TR + 2 kontrol + 22 hane
    $num = '';
    foreach (str_split($bban . 'TR00') as $ch) $num .= ctype_alpha($ch) ? (string)(ord($ch) - 55) : $ch;
    $mod = 0;
    foreach (str_split($num) as $d) $mod = ($mod * 10 + (int)$d) % 97;
    return 'TR' . str_pad((string)(98 - $mod), 2, '0', STR_PAD_LEFT) . $bban;
}
$vkn = make_vkn('123456789');
$iban = make_iban('0006200000000000000001');
db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);

$port = 18000 + random_int(8001, 9999);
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

$apply = function ($name, $user) use ($vkn, $iban) {
    $j = [];
    $r = req($j, '/satici/kayit.php');
    $tok = preg_match('/name="token" value="([^"]+)"/', $r['body'], $m) ? $m[1] : '';
    return req($j, '/satici/kayit.php', ['token' => $tok, 'website' => '', 'name' => $name, 'company_type' => 'limited', 'company_title' => 'Deneme Kitap Ltd. Şti.',
        'contact_name' => 'Ali Veli', 'tax_office' => 'Etimesgut', 'tax_number' => $vkn, 'email' => $user . '@example.com', 'phone' => '0312 000 00 00',
        'city' => 'Ankara', 'address' => 'Deneme Mahallesi Deneme Sokak No 1', 'iban' => $iban, 'nadirkitap_input' => '', 'username' => $user,
        'password' => 'cok-gizli-sifre', 'password2' => 'cok-gizli-sifre', 'accept_terms' => '1']);
};
$cnt = function () use ($vkn) { return (int)db_fetch("SELECT COUNT(*) c FROM stores WHERE tax_number = ?", [$vkn])['c']; };

try {
    $r = $apply('Birinci Sahaf', 'birincisahaf');
    check($cnt() === 1, 'ilk başvuru alındı' . ($cnt() === 1 ? '' : ': ' . strip_tags(preg_match('/alert-danger.*?<\/div>/s', $r['body'], $m) ? $m[0] : '')));
    db_query("UPDATE stores SET approval_status = 'approved', is_active = 1 WHERE username = 'birincisahaf'");
    $r = $apply('İkinci Sahaf', 'ikincisahaf');
    check($cnt() === 2 && strpos($r['body'], 'zaten var') === false, 'aynı vergi numarasıyla ikinci dükkân başvurusu alındı (birincisi onaylıyken)');
    $r = $apply('Üçüncü Sahaf', 'ucuncusahaf');
    check($cnt() === 3, 'aynı numarayla üçüncü başvuru da alındı (ikincisi beklerken)');
    $r = $apply('  ikinci sahaf ', 'ikincisahaf2');
    check($cnt() === 3 && strpos($r['body'], 'bekleyen bir başvurunuz zaten var') !== false, 'aynı ad + aynı numarayla bekleyen başvuru tekrar gönderilemedi');

    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);
    $r = req($a, '/admin/index.php?p=Stores');
    check(strpos($r['body'], 'Bu numarayla başka dükkân da var: Üçüncü Sahaf (bekliyor), Birinci Sahaf') !== false, 'yönetici onay ekranında aynı numaralı diğer dükkânlar gösteriliyor');
    db_query("UPDATE stores SET approval_status = 'rejected' WHERE username = 'ucuncusahaf'");
    $r = req($a, '/admin/index.php?p=Stores');
    check(strpos($r['body'], 'Üçüncü Sahaf (REDDEDİLDİ)') !== false, 'reddedilmiş aynı numaralı dükkân "REDDEDİLDİ" diye gösteriliyor');

    // Aynı e-postalı iki onaylı dükkân: e-postayla şifre yenileme ikisine de ayrı bağlantı gönderir; kullanıcı adıyla yalnızca biri
    db_query("UPDATE stores SET approval_status = 'approved', is_active = 1, email = 'firma@example.com' WHERE username IN ('birincisahaf', 'ikincisahaf')");
    $tokens = function () { return array_column(db_fetch_all("SELECT username, reset_token_hash FROM stores WHERE username IN ('birincisahaf', 'ikincisahaf')"), 'reset_token_hash', 'username'); };
    $p = [];
    $r = req($p, '/satici/sifre.php');
    $c = preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m) ? $m[1] : '';
    req($p, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'ikincisahaf']);
    $t = $tokens();
    check(!empty($t['ikincisahaf']) && empty($t['birincisahaf']), 'kullanıcı adıyla şifre yenileme: yalnızca o dükkân');
    db_query("UPDATE stores SET reset_token_hash = NULL, reset_expires = NULL");
    req($p, '/satici/sifre.php', ['csrf' => $c, 'ident' => 'FIRMA@example.com']);
    $t = $tokens();
    check(!empty($t['ikincisahaf']) && !empty($t['birincisahaf']) && $t['ikincisahaf'] !== $t['birincisahaf'], 'ortak e-postayla şifre yenileme: iki dükkâna ayrı bağlantı');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
