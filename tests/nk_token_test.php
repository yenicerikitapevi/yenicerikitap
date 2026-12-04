<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/nk_token_test.php  (geçici bir SQLite veritabanında config.php kurulur; gerçek veriye dokunmaz)
$root = sys_get_temp_dir() . '/nk-token-test-' . bin2hex(random_bytes(8));
mkdir($root); mkdir($root . '/uploads');
putenv('DB_DRIVER=sqlite'); putenv('SQLITE_PATH=' . $root . '/t.db'); putenv('UPLOAD_DIR=' . $root . '/uploads');
require __DIR__ . '/../config.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

try {
    // Tohum mağazada açık şifre yok, bilinen bir şifre de çalışmaz
    $seed = db_fetch("SELECT * FROM stores ORDER BY id LIMIT 1");
    check($seed && ($seed['plain_hint'] === null || $seed['plain_hint'] === ''), 'Seed store has no plain password');
    check(setting('sec_plain_hint_cleared') === '1' || db_fetch("SELECT setting_value FROM settings WHERE setting_key = 'sec_plain_hint_cleared'")['setting_value'] === '1', 'Plain-hint migration flag set');

    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active) VALUES ('Deneme A', 'deneme-a', 'denemea', ?, 1)", [password_hash('x', PASSWORD_DEFAULT)]);
    $a = (int)db_last_id();
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active) VALUES ('Deneme B', 'deneme-b', 'denemeb', ?, 1)", [password_hash('x', PASSWORD_DEFAULT)]);
    $b = (int)db_last_id();

    $t = nk_token_create($a, "Chrome\x01 dizüstü");
    check((bool)preg_match('/^ynk_[A-Za-z0-9_-]{43}$/', $t), 'Token format ynk_ + base64url(32 bytes)');
    $row = db_fetch("SELECT * FROM nk_tokens WHERE store_id = ?", [$a]);
    check($row['token_hash'] === hash('sha256', $t) && strpos(json_encode($row), substr($t, 4)) === false, 'Only SHA-256 stored, never the token');
    check(strpos($row['label'], "\x01") === false, 'Control characters stripped from label');
    $exp = strtotime($row['expires_at']) - strtotime($row['created_at']);
    check($exp === 180 * 86400, 'Expires after 180 days');

    $s = nk_token_verify($t);
    check($s && (int)$s['id'] === $a, 'Valid token returns store row');
    check(nk_token_verify(' ' . $t . "\n") !== null, 'Surrounding whitespace tolerated');
    check(nk_token_verify($t . 'x') === null && nk_token_verify('ynk_' . str_repeat('A', 43)) === null && nk_token_verify('') === null, 'Unknown/malformed tokens rejected');
    $flip = 'ynk_' . strtr(substr($t, 4), 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz');
    check($flip === $t || nk_token_verify($flip) === null, 'Token is case-sensitive');

    // last_used_at: dakikada bir
    $lu1 = db_fetch("SELECT last_used_at FROM nk_tokens WHERE id = ?", [$row['id']])['last_used_at'];
    check($lu1 !== null, 'last_used_at set on first use');
    db_query("UPDATE nk_tokens SET last_used_at = ? WHERE id = ?", [nk_token_now(-30), $row['id']]);
    nk_token_verify($t);
    $before = db_fetch("SELECT last_used_at FROM nk_tokens WHERE id = ?", [$row['id']])['last_used_at'];
    check(strtotime($before) < time() - 20, 'last_used_at throttled (<= 1 write per minute)');
    db_query("UPDATE nk_tokens SET last_used_at = ? WHERE id = ?", [nk_token_now(-120), $row['id']]);
    nk_token_verify($t);
    check(strtotime(db_fetch("SELECT last_used_at FROM nk_tokens WHERE id = ?", [$row['id']])['last_used_at']) >= time() - 5, 'last_used_at refreshed after a minute');

    // Mağaza durumu
    db_query("UPDATE stores SET is_active = 0 WHERE id = ?", [$a]);
    check(nk_token_verify($t) === null, 'Inactive store rejected');
    db_query("UPDATE stores SET is_active = 1, approval_status = 'pending' WHERE id = ?", [$a]);
    check(nk_token_verify($t) === null, 'Unapproved store rejected');
    db_query("UPDATE stores SET approval_status = 'approved' WHERE id = ?", [$a]);
    check(nk_token_verify($t) !== null, 'Approved active store accepted again');

    // Süre dolumu
    db_query("UPDATE nk_tokens SET expires_at = ? WHERE id = ?", [nk_token_now(-1), $row['id']]);
    check(nk_token_verify($t) === null, 'Expired token rejected');
    check(nk_token_list($a)[0]['active'] === false, 'Expired token listed as inactive');
    db_query("UPDATE nk_tokens SET expires_at = ? WHERE id = ?", [nk_token_now(3600), $row['id']]);

    // Liste özetsiz
    $list = nk_token_list($a);
    check(count($list) === 1 && !array_key_exists('token_hash', $list[0]) && $list[0]['active'] === true, 'List omits hash and shows active flag');

    // Başka mağaza iptal edemez
    check(nk_token_revoke($b, (int)$row['id']) === false && nk_token_verify($t) !== null, 'Other store cannot revoke');
    check(nk_token_revoke($a, (int)$row['id']) === true && nk_token_verify($t) === null, 'Revoked token rejected');
    check(nk_token_revoke($a, (int)$row['id']) === false, 'Double revoke returns false');

    // En çok 5 etkin anahtar: en eski iptal edilir
    $tokens = [];
    for ($i = 0; $i < 7; $i++) { $tokens[] = nk_token_create($a, "k$i"); }
    $active = array_values(array_filter(nk_token_list($a), fn($r) => $r['active']));
    check(count($active) === 5, 'At most 5 active tokens per store');
    check(nk_token_verify($tokens[0]) === null && nk_token_verify($tokens[1]) === null && nk_token_verify($tokens[6]) !== null && nk_token_verify($tokens[2]) !== null, 'Oldest tokens revoked first');
    $tb = nk_token_create($b);
    check(nk_token_verify($tb) && (int)nk_token_verify($tb)['id'] === $b, 'Tokens are per store');

    check(nk_token_revoke_all($a) === 5 && nk_token_verify($tokens[6]) === null, 'Revoke all revokes every active token');
    check(nk_token_verify($tb) !== null, 'Revoke all does not touch other stores');
    check(nk_token_revoke_all($a) === 0, 'Revoke all is idempotent');
    echo "OK\n";
} finally {
    array_map('unlink', glob($root . '/*.db*') ?: []);
    @rmdir($root . '/uploads'); @rmdir($root);
}
