<?php
/**
 * Blog yapay zekâ taslakları - yönetici arka plan uç noktası (POST, CSRF'li)
 *   action=run [queue_id]  -> isteği HEMEN yanıtlar (Cloudflare 100 sn sınırına takılmasın), üretim arka planda sürer
 *   action=status          -> son çalışma durumu (sayfa yoklar)
 * mod_php'de fastcgi_finish_request yok: yanıt Content-Length + Connection: close ile gönderilip ignore_user_abort ile devam edilir.
 */
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!blog_is_admin()) { http_response_code(403); echo json_encode(['ok' => false, 'msg' => 'Yetkisiz.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !blog_csrf_ok()) { http_response_code(403); echo json_encode(['ok' => false, 'msg' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyin.']); exit; }
blogai_ensure_schema();
$action = (string)($_POST['action'] ?? '');

if ($action === 'status') {
    session_write_close();
    $run = db_fetch("SELECT id, status, error, gate_note, post_id, created_at FROM blog_ai_runs ORDER BY id DESC LIMIT 1");
    echo json_encode(['ok' => true, 'busy' => blogai_busy(), 'run' => $run ?: null], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'run') {
    session_write_close();
    if (!blogai_enabled()) { echo json_encode(['ok' => false, 'msg' => 'Özellik kapalı. Önce ayarlardan açın.']); exit; }
    if (blogai_busy()) { echo json_encode(['ok' => false, 'msg' => 'Başka bir üretim sürüyor.']); exit; }
    $queueId = (int)($_POST['queue_id'] ?? 0);

    ignore_user_abort(true);
    @set_time_limit(0);
    $body = json_encode(['ok' => true, 'started' => true, 'msg' => 'Taslak yazımı arka planda başladı.'], JSON_UNESCAPED_UNICODE);
    while (ob_get_level() > 0) @ob_end_clean();
    header('Connection: close');
    header('Content-Length: ' . strlen($body));
    echo $body;
    flush();
    blogai_generate('elle', $queueId);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'msg' => 'Bilinmeyen işlem.']);
