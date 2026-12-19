<?php
/**
 * Mağazayı sıfırlama: satıştaki bütün kitaplar satıştan kalkar (silinmez); ardından "Tüm mağazayı eşitle"nin page
 * isteği NadirKitap'ta stokta görünen kodlu kitapları yeniden açar, kodsuz (Excel) ve NadirKitap'ta olmayanlar kapalı
 * kalır; aynı koddan iki kayıt varsa yalnızca biri açılır; son sıfırlama geri alınabilir.
 *   php tests/nk_store_reset_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = sys_get_temp_dir() . '/nk-reset-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';
$fails = 0;
function check($ok, string $msg): void { global $fails; echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n"; if (!$ok) $fails++; }

db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, nadirkitap_code) VALUES ('Sıfır Sahaf', 'sifir-sahaf', 'sifir', 'x', 1, '556')");
$sid = (int)db_last_id();
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, nadirkitap_code) VALUES ('Öbür Sahaf', 'obur-sahaf', 'obur', 'x', 1, '557')");
$other = (int)db_last_id();
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$au = (int)db_fetch("SELECT id FROM authors LIMIT 1")['id'];
$pu = (int)db_fetch("SELECT id FROM publishers LIMIT 1")['id'];
$mk = function ($store, $code, $title, $active = 1) use ($cat, $au, $pu) {
    db_query("INSERT INTO books (store_id, title, author_id, publisher_id, category_id, price, stock, cover_image, is_active, nadirkitap_code, created_at) VALUES (?, ?, ?, ?, ?, 20, 1, 'x.jpg', ?, ?, '2026-01-01 00:00:00')",
        [$store, $title, $au, $pu, $cat, $active, $code]);
    return (int)db_last_id();
};
$a = $mk($sid, '900001', 'NK kitabı A');
$b = $mk($sid, '900002', 'NK kitabı B (NK\'da artık yok)');
$x = $mk($sid, null, 'Excel kitabı');
$d1 = $mk($sid, '900003', 'Mükerrer eski');
$d2 = $mk($sid, '900003', 'Mükerrer yeni');
$old = $mk($sid, '900004', 'Zaten satış dışı', 0);
$o = $mk($other, '900001', 'Öbür mağazanın kitabı');
$act = function ($id) { return (int)db_fetch("SELECT is_active FROM books WHERE id = ?", [$id])['is_active']; };

nk_run_start('ynb_' . $sid . '_20261201_000000_cccccc', $sid, false, '*', 'yerimi'); // yarım kalmış eşitleme
$n = nk_store_reset($sid);
check(!db_fetch("SELECT run_id FROM nk_runs WHERE store_id = ? AND finished_at IS NULL", [$sid]), 'sıfırlama: yarım kalan eşitleme sürdürülemez');
check($n === 5, 'sıfırlama: satıştaki 5 kitap kaldırıldı');
check(!$act($a) && !$act($b) && !$act($x) && !$act($d1) && !$act($d2), 'sıfırlama: hepsi satış dışında');
check($act($o) === 1, 'sıfırlama: başka mağazaya dokunulmadı');
check((int)db_fetch("SELECT COUNT(*) AS c FROM books WHERE store_id = ?", [$sid])['c'] === 6, 'sıfırlama: hiçbir kayıt silinmedi');
check((int)(nk_store_reset_last($sid)['n'] ?? 0) === 5, 'sıfırlama: geri alma kaydı tutuldu');

// "Tüm mağazayı eşitle": NadirKitap'ta 900001 ve 900003 stokta görünüyor
$port = 20000 + random_int(0, 2000);
$env = ['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => $root . '/x.db', 'UPLOAD_DIR' => $root . '/up', 'PATH' => getenv('PATH')];
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/srv.log', 'w'], 2 => ['file', $root . '/srv.log', 'a']], $pipes, null, $env);
usleep(700000);
$token = nk_token_create($sid, 'test');
$api = function ($body) use ($port, $token) {
    $ch = curl_init('http://127.0.0.1:' . $port . '/nk/api.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Origin: https://www.nadirkitap.com', 'Authorization: Bearer ' . $token], CURLOPT_POSTFIELDS => json_encode($body)]);
    $out = (string)curl_exec($ch);
    curl_close($ch);
    return json_decode($out, true) ?: [];
};
try {
    $run = $api(['op' => 'run_start', 'mode' => 'full'])['runId'] ?? '';
    $r = $api(['op' => 'page', 'mode' => 'full', 'runId' => $run, 'page' => 1, 'totalPages' => 1,
        'rows' => [['code' => '900001', 'price' => '20 TL', 'stock' => 1], ['code' => '900003', 'price' => '20 TL', 'stock' => 2]]]);
    check(!empty($r['ok']), 'eşitleme: sayfa gönderildi');
    check($act($a) === 1, 'eşitleme: NadirKitap\'ta stokta olan kodlu kitap yeniden satışta');
    check($act($b) === 0 && $act($x) === 0, 'eşitleme: NadirKitap\'ta olmayan ve kodsuz kitap satış dışında kaldı');
    check($act($d2) === 1 && $act($d1) === 0, 'eşitleme: mükerrer koddan yalnızca biri açıldı');
    check((int)db_fetch("SELECT COUNT(*) AS c FROM books WHERE store_id = ? AND is_active = 1", [$sid])['c'] === 2, 'eşitleme: satıştaki sayı NadirKitap\'takiyle aynı (2)');
} finally {
    proc_terminate($srv);
}

$u = nk_store_reset_undo($sid);
check($u === 3 && $act($b) === 1 && $act($x) === 1 && $act($d1) === 1 && $act($old) === 0, 'geri alma: sıfırlamada kaldırılanlar açıldı, önceden satış dışı olan kapalı kaldı');
check(nk_store_reset_last($sid) === null, 'geri alma: ikinci kez geri alınamaz');
exec('rm -rf ' . escapeshellarg($root));
echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nHEPSİ GEÇTİ\n";
exit($fails ? 1 : 0);
