<?php
/**
 * Blog yapay zekâ taslakları - zamanlayıcı uç noktası.
 * Render'da cron yok; cron-job.org gibi bir servis saatte bir POST atar.
 *   POST /api/blog_cron.php   başlık: X-Cron-Secret: <BLOG_CRON_SECRET>  (ya da form alanı secret=...)
 * BLOG_CRON_SECRET ortam değişkeni tanımlı değilse uç nokta kapalıdır (404).
 */
require_once __DIR__ . '/../config.php';
header('Cache-Control: no-store, max-age=0');
header('Content-Type: application/json; charset=utf-8');

$secret = (string)getenv('BLOG_CRON_SECRET');
if (strlen($secret) < 16) { http_response_code(404); echo json_encode(['ok' => false, 'msg' => 'Kapalı.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); echo json_encode(['ok' => false]); exit; }
$sent = (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ($_POST['secret'] ?? ''));
if ($sent === '' || !hash_equals($secret, $sent)) { http_response_code(403); echo json_encode(['ok' => false, 'msg' => 'Yetkisiz.']); exit; }

session_write_close();
ignore_user_abort(true);
@set_time_limit(600);
echo json_encode(blogai_cron_tick(), JSON_UNESCAPED_UNICODE);
