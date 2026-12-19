<?php
/**
 * nk_seen_record temizliği: 14 günden eski taramalar silinir, süren taramanın kendi sayfaları korunur
 * (eskiden aynı taramanın yeni sayfaları da siliniyordu; Kuş Ene eşitlemesi "90/194 sayfa görüldü" kalıyordu).
 *   php tests/nk_seen_purge_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = sys_get_temp_dir() . '/nk-purge-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';
$fails = 0;
function check($ok, string $msg): void { global $fails; echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n"; if (!$ok) $fails++; }

db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, nadirkitap_code) VALUES ('Purge Sahaf', 'purge-sahaf', 'purge', 'x', 1, '555')");
$sid = (int)db_last_id();
$cur = 'ynb_' . $sid . '_20261201_000000_aaaaaa';
$other = 'ynb_' . $sid . '_20261101_000000_bbbbbb';
nk_run_start($cur, $sid, false, '*', 'yerimi');
nk_run_start($other, $sid, false, '*', 'yerimi');
$old = date('Y-m-d H:i:s', time() - 20 * 86400);
for ($p = 1; $p <= 3; $p++) {
    nk_seen_record($cur, $sid, 'BOOK', $p, 5, ['10' . $p], '555');
    nk_seen_record($other, $sid, 'BOOK', $p, 5, ['20' . $p], '555');
}
db_query("UPDATE nk_seen_pages SET seen_at = ?", [$old]); // ikisinin de sayfaları 20 gün önce görülmüş gibi
nk_seen_record($cur, $sid, 'BOOK', 4, 5, ['104'], '555');
$pages = array_map('intval', array_column(db_fetch_all("SELECT page FROM nk_seen_pages WHERE run_id = ? ORDER BY page", [$cur]), 'page'));
check($pages === [1, 2, 3, 4], 'süren taramanın eski sayfaları korundu (1-4)');
check((int)db_fetch("SELECT COUNT(*) AS c FROM nk_seen_pages WHERE run_id = ?", [$other])['c'] === 0, 'başka eski tarama silindi');
check((int)db_fetch("SELECT COUNT(*) AS c FROM nk_seen_codes WHERE run_id = ?", [$cur])['c'] === 4, 'süren taramanın kodları korundu');
exec('rm -rf ' . escapeshellarg($root));
echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nHEPSİ GEÇTİ\n";
exit($fails ? 1 : 0);
