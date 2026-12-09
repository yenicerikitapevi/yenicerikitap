<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/perf_session_test.php  (geçici bir SQLite veritabanında config.php kurulur; gerçek veriye dokunmaz)
// Yönetim paneli hız düzeltmeleri: oturum kilidinin erken bırakılması (geç yazmalar kaybolmaz), SQLite WAL ve indeksler,
// ziyaret kayıtlarının parça parça temizlenmesi, rapor önbelleği.
$root = sys_get_temp_dir() . '/perf-session-test-' . bin2hex(random_bytes(8));
mkdir($root); mkdir($root . '/uploads'); mkdir($root . '/sess');
putenv('DB_DRIVER=sqlite'); putenv('SQLITE_PATH=' . $root . '/t.db'); putenv('UPLOAD_DIR=' . $root . '/uploads');
putenv('ANALYTICS_ENABLED=1'); putenv('ANALYTICS_MAX_ROWS=10000'); putenv('ANALYTICS_RETENTION_DAYS=90');
putenv('SQLITE_WAL');
ini_set('session.save_path', $root . '/sess');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
require __DIR__ . '/../config.php';

// --- Oturum: uçtan uca (çıktı başlamadan önce; CLI'da ilk çıktı "başlıklar gönderildi" sayılır) ---
$sid = session_id();
$_SESSION['admin_user'] = ['id' => 1, 'name' => 'A', 'role' => 'admin'];
$_SESSION['flash_msg'] = ['type' => 'info', 'text' => 'eski'];
$_SESSION['last_added_book'] = 5;
session_write_close();
session_id($sid);
session_start();
$e2e = [];
$e2e['released'] = session_release_for_read();
$e2e['closed'] = session_status() !== PHP_SESSION_ACTIVE;
// Kapalıyken başka bir sekme oturuma yazar (ör. bir POST'un set_flash'ı)
session_id($sid); session_start(); $_SESSION['other_tab'] = 'x'; session_write_close();
// Bu istek kapandıktan sonra değişiklik yapar: yeni anahtar, değişen anahtar, silinen anahtar
$_SESSION = $GLOBALS['nk_session_snapshot'];
$_SESSION['bulk_images_token'] = 'tok';
$_SESSION['flash_msg'] = ['type' => 'success', 'text' => 'yeni'];
unset($_SESSION['last_added_book']);
session_flush_late_writes();
session_id($sid); session_start(); $e2e['stored'] = $_SESSION; session_write_close();
// Geç yazma, kapalıyken başka bir isteğin değiştirdiği anahtarı ezmez/silmez (en yeni yazan kazanır)
$e2e['race'] = (function () use ($sid) {
    session_id($sid); session_start();
    $_SESSION['last_added_book'] = 5; $_SESSION['race_set'] = 'a';
    session_release_for_read();
    session_id($sid); session_start(); $_SESSION['last_added_book'] = 6; $_SESSION['race_set'] = 'b'; session_write_close();
    $_SESSION = $GLOBALS['nk_session_snapshot'];
    unset($_SESSION['last_added_book']);
    $_SESSION['race_set'] = 'stale';
    session_flush_late_writes();
    session_id($sid); session_start(); $out = $_SESSION;
    unset($_SESSION['last_added_book'], $_SESSION['race_set']); session_write_close();
    return $out;
})();
$e2e['no_change_noop'] = (function () use ($sid) {
    session_id($sid); session_start();
    session_release_for_read();
    $mtime_before = @filemtime(session_save_path() . '/sess_' . $sid);
    session_flush_late_writes();
    clearstatcache();
    return session_status() !== PHP_SESSION_ACTIVE && @filemtime(session_save_path() . '/sess_' . $sid) === $mtime_before;
})();

function check($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

try {
    // --- Oturum ---
    check($e2e['released'] && $e2e['closed'], 'session_release_for_read closes the session (lock released)');
    check(($e2e['stored']['bulk_images_token'] ?? null) === 'tok', 'Key added after close is persisted at end of request');
    check(($e2e['stored']['flash_msg']['text'] ?? null) === 'yeni', 'Key changed after close (set_flash) is persisted');
    check(!array_key_exists('last_added_book', $e2e['stored']), 'Key unset after close is removed from the stored session');
    check(($e2e['stored']['other_tab'] ?? null) === 'x', 'Writes from another tab while closed are not overwritten');
    check(($e2e['stored']['admin_user']['id'] ?? null) === 1, 'Untouched keys stay');
    check(($e2e['race']['last_added_book'] ?? null) === 6, 'Late unset does not delete a value another request wrote meanwhile');
    check(($e2e['race']['race_set'] ?? null) === 'b', 'Late set does not overwrite a value another request changed meanwhile');
    check($e2e['no_change_noop'], 'No changes after close: session is not reopened or rewritten');

    $d = session_late_changes(['a' => 1, 'b' => [1, 2], 'c' => 'x'], ['a' => 1, 'b' => [1, 3], 'd' => null]);
    check($d['set'] === ['b' => [1, 3], 'd' => null] && $d['unset'] === ['c'], 'session_late_changes: changed, added (even null) and removed keys');
    check(session_late_changes(['a' => [1]], ['a' => [1]]) === ['set' => [], 'unset' => []], 'session_late_changes: identical sessions -> no changes');
    check(session_late_changes(['a' => '1'], ['a' => 1])['set'] === ['a' => 1], 'session_late_changes: type change counts as change');

    // --- SQLite ayarları ve indeksler ---
    global $pdo;
    check(sqlite_desired_journal_mode(false) === 'wal' && sqlite_desired_journal_mode('1') === 'wal' && sqlite_desired_journal_mode('0') === 'delete', 'Journal mode: WAL by default, SQLITE_WAL=0 is the escape hatch');
    check(strtolower($pdo->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'New database runs in WAL mode');
    check((int)$pdo->query('PRAGMA synchronous')->fetchColumn() === 2, 'synchronous stays FULL in WAL mode (committed payments survive power loss)');
    check((int)$pdo->query('PRAGMA journal_size_limit')->fetchColumn() === 67108864, 'journal_size_limit=64 MB (WAL file shrinks after checkpoint)');
    check((int)$pdo->query('PRAGMA busy_timeout')->fetchColumn() === 10000, 'busy_timeout=10000');
    check((int)$pdo->query('PRAGMA cache_size')->fetchColumn() === -8000 && (int)$pdo->query('PRAGMA temp_store')->fetchColumn() === 0, 'cache_size=-8000, temp_store stays file-backed (VACUUM not in RAM)');
    $idx = array_column($pdo->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(), 'name');
    foreach (['idx_books_author', 'idx_books_publisher', 'idx_books_category', 'idx_orders_user', 'idx_order_items_order', 'idx_order_items_book', 'idx_cm_is_read'] as $want) {
        check(in_array($want, $idx, true), "Index exists: $want");
    }
    $plan = implode(' ', array_column($pdo->query("EXPLAIN QUERY PLAN SELECT a.id, (SELECT COUNT(*) FROM books b WHERE b.author_id = a.id) FROM authors a")->fetchAll(), 'detail'));
    check(strpos($plan, 'idx_books_author') !== false, 'Catalog per-author book count uses the index');
    // Bootstrap'ı tekrar çalıştırmak (yeni istek) hata vermez: indeksler ve WAL değişmeden kalır
    sqlite_tune_connection($pdo);
    check(strtolower($pdo->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'Re-running tuning on an existing WAL DB is a no-op');

    // --- Ziyaret kaydı temizliği ---
    check(ANALYTICS_MAX_ROWS === 10000 && ANALYTICS_RETENTION_DAYS === 90, 'Analytics limits read from env');
    check(analytics_prune_excess(100, 300) === 0 && analytics_prune_excess(300, 300) === 0, 'prune_excess: at or below cap -> nothing');
    check(analytics_prune_excess(1000000, 300000) === 730000, 'prune_excess: excess + 10% headroom');
    check(analytics_prune_due('', 100) && analytics_prune_due('abc', 100), 'prune_due: no/invalid schedule -> due');
    check(!analytics_prune_due('200', 100) && analytics_prune_due('100', 100) && analytics_prune_due('50', 100), 'prune_due: waits until the scheduled time');

    $pdo->exec('DELETE FROM analytics_events');
    $ins = $pdo->prepare("INSERT INTO analytics_events (event_type, page_type, visitor_hash, session_hash, created_at) VALUES ('view', 'home', 'v', 's', ?)");
    $pdo->beginTransaction();
    for ($i = 0; $i < 3000; $i++) $ins->execute([gmdate('Y-m-d H:i:s', time() - 120 * 86400 + $i)]); // 120 gün önce
    for ($i = 0; $i < 12000; $i++) $ins->execute([gmdate('Y-m-d H:i:s', time() - 10 * 86400 + $i)]);  // 10 gün önce
    $pdo->commit();
    $more = analytics_prune(30.0, 500);
    $left = (int)$pdo->query('SELECT COUNT(*) FROM analytics_events')->fetchColumn();
    $old_left = (int)$pdo->query("SELECT COUNT(*) FROM analytics_events WHERE created_at < '" . gmdate('Y-m-d H:i:s', time() - 90 * 86400) . "'")->fetchColumn();
    check(!$more && $old_left === 0, 'Rows older than 90 days are deleted');
    check($left === 12000 - (12000 - 10000 + 1000), 'Row cap: oldest rows beyond cap (+10% headroom) deleted (' . $left . ' left)');
    $min_left = (int)$pdo->query('SELECT MIN(id) FROM analytics_events')->fetchColumn();
    check($min_left === 3000 + 3000 + 1, 'Cap prune removes the OLDEST rows only');
    // Süre sınırı: çok küçük bütçe ile iş yarıda kalır ve "devam edecek" der
    $pdo->beginTransaction();
    for ($i = 0; $i < 5000; $i++) $ins->execute([gmdate('Y-m-d H:i:s', time() - 200 * 86400 + $i)]);
    $pdo->commit();
    check(analytics_prune(0.0, 100) === true, 'Time budget exhausted -> returns true (more work, resumes later)');
    check(analytics_prune(30.0, 100) === false && (int)$pdo->query("SELECT COUNT(*) FROM analytics_events WHERE created_at < '" . gmdate('Y-m-d H:i:s', time() - 90 * 86400) . "'")->fetchColumn() === 0, 'Resumed prune finishes the job');
    // Ziyaret kaydı tablosu varken idx_ae_cover kurulur; sonraki istekte gereksiz idx_ae_created silinir
    $have_cover = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'idx_ae_cover'")->fetchColumn();
    check($have_cover, 'Covering analytics index exists');
    $plan = implode(' ', array_column($pdo->query("EXPLAIN QUERY PLAN SELECT id FROM analytics_events WHERE created_at < '2026-01-01' ORDER BY created_at LIMIT 10")->fetchAll(), 'detail'));
    check(strpos($plan, 'idx_ae_cover') !== false || strpos($plan, 'idx_ae_created') !== false, 'Age prune reads oldest rows from an index');

    // --- Rapor önbelleği ---
    $k1 = reports_cache_key(['seller' => 0, 'store' => 0, 'from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 00:00:00', 'single' => 0]);
    $k2 = reports_cache_key(['store' => 0, 'seller' => 0, 'single' => 0, 'to' => '2026-01-31 00:00:00', 'from' => '2026-01-01 00:00:00']);
    $k3 = reports_cache_key(['seller' => 0, 'store' => 5, 'from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 00:00:00', 'single' => 0]);
    $k4 = reports_cache_key(['seller' => 1, 'store' => 5, 'from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 00:00:00', 'single' => 0]);
    check($k1 === $k2, 'Cache key does not depend on parameter order');
    check($k1 !== $k3 && $k3 !== $k4, 'Cache key differs per store and per admin/seller view');
    check(preg_match('/^r1_[a-f0-9]{40}$/', $k1) === 1, 'Cache key is filename-safe');
    check(reports_cache_fresh(1000, 1599) && !reports_cache_fresh(1000, 1600) && !reports_cache_fresh(2000, 1000) && !reports_cache_fresh('1000', 1100), 'Cache freshness: 10 minutes, future/invalid timestamps rejected');
    check(strpos(reports_cache_dir(), $root) === 0, 'Cache dir is under the data dir (next to the DB, outside the web root)');
    $data = ['summary' => ['views' => 3, 'avg_sec' => 12.0], 'daily' => ['00' => ['views' => 1], '2026-01-01' => ['views' => 2]], 'books_report' => [7 => ['revenue' => 10.5]], 'store_page' => null];
    check(reports_cache_get($k1) === null, 'Cache miss before write');
    check(reports_cache_put($k1, $data), 'Cache write');
    $got = reports_cache_get($k1);
    check($got !== null && $got['data'] === $data, 'Cache round-trip keeps values and types identical');
    check(reports_cache_get($k1, 0) === null, 'Expired entry is ignored');
    file_put_contents(reports_cache_dir() . '/' . $k3 . '.cache', 'O:8:"stdClass":0:{}');
    check(reports_cache_get($k3) === null, 'Corrupt/object payload is ignored');

    echo "ALL PASS\n";
} finally {
    $pdo = null;
    $rm = function ($dir) use (&$rm) {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (in_array(basename($f), ['.', '..'], true)) continue;
            is_dir($f) ? $rm($f) : @unlink($f);
        }
        @rmdir($dir);
    };
    $rm($root);
}
