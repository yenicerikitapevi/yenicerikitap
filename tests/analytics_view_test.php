<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/analytics_view_test.php  (geçici SQLite veritabanında; gerçek veriye dokunmaz)
// Ziyaret sayımı: sayfa isteği veritabanına YAZMAZ (JavaScript çalıştırmayan botlar sayılmasın);
// kayıt yalnızca tarayıcının gönderdiği a=view isteğiyle (analytics_record_view) yazılır.
$root = sys_get_temp_dir() . '/analytics-view-test-' . bin2hex(random_bytes(8));
mkdir($root); mkdir($root . '/uploads'); mkdir($root . '/sess');
putenv('DB_DRIVER=sqlite'); putenv('SQLITE_PATH=' . $root . '/t.db'); putenv('UPLOAD_DIR=' . $root . '/uploads');
putenv('ANALYTICS_ENABLED=1');
ini_set('session.save_path', $root . '/sess');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
require __DIR__ . '/../config.php';

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fail++; }
function rows() { global $pdo; return (int)$pdo->query("SELECT COUNT(*) FROM analytics_events")->fetchColumn(); }

$pdo->exec('DELETE FROM analytics_events');

// Kaynak alan adı
$own = ['kitaplarinefendisi.com', 'www.yenicerikitabevi.com'];
check(analytics_referrer_host('', $own) === '', 'referrer: empty -> direct');
check(analytics_referrer_host('not a url', $own) === '', 'referrer: garbage -> direct');
check(analytics_referrer_host('https://www.kitaplarinefendisi.com/kitap/x', $own) === '(site)', 'referrer: own www host -> (site)');
check(analytics_referrer_host('https://yenicerikitabevi.com/', $own) === '(site)', 'referrer: old domain without www -> (site)');
check(analytics_referrer_host('https://WWW.Google.com.tr/search?q=a', $own) === 'www.google.com.tr', 'referrer: external host lowercased');

// Sayfa isteği: yalnızca hazırlar, yazmaz
track_view('detail', 1, null);
check(rows() === 0, 'track_view writes nothing to the database');
check(($GLOBALS['yk_track_view']['p'] ?? '') === 'detail' && $GLOBALS['yk_track_view']['b'] === 1, 'track_view prepares the pending view');
$js = track_script();
check(strpos($js, "a: 'view'") !== false && strpos($js, '"p":"detail"') !== false, 'track_script sends the view from the browser');
check(track_script() === '', 'track_script is emitted once per page');
track_view('unknown-type');
check($GLOBALS['yk_track_view'] === null, 'unknown page type is not prepared');

// Tarayıcıdan gelen kayıt
$book = $pdo->query("SELECT id, store_id FROM books LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$id = analytics_record_view('detail', (int)$book['id'], 999999, 'https://www.google.com/');
check($id > 0 && rows() === 1, 'record_view writes one row');
$r = $pdo->query("SELECT * FROM analytics_events WHERE id = " . (int)$id)->fetch(PDO::FETCH_ASSOC);
check($r['page_type'] === 'detail' && (int)$r['book_id'] === (int)$book['id'], 'record_view stores page type and book');
check((int)$r['store_id'] === (int)$book['store_id'], 'record_view takes the store from the book, not the client');
check($r['referrer_host'] === 'www.google.com', 'record_view stores the referrer host');
check(analytics_record_view('detail', 987654321, 0, '') === 0 && rows() === 1, 'record_view rejects a non-existent book');
check(analytics_record_view('zzz', 0, 0, '') === 0 && rows() === 1, 'record_view rejects an unknown page type');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Bytespider; https://zhanzhang.toutiao.com/)';
check(analytics_record_view('home', 0, 0, '') === 0 && rows() === 1, 'record_view ignores bots');

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
