<?php
/**
 * Ziyaret kaydı uç noktası (navigator.sendBeacon ile çağrılır)
 *  a=view&p=..&b=..&s=..&r=.. → sayfa görüntülemesini kaydeder (sayfa tarayıcıda açılınca JavaScript gönderir);
 *                               yanıt: {"id": kayıt kimliği} — süre güncellemeleri bu kimlikle gelir
 *  a=time&id=..&s=..  → sayfada kalma süresini günceller (yalnızca aynı ziyaretçinin kaydı)
 *  a=cart&book=..     → sepete ekleme olayı
 */
require_once __DIR__ . '/config.php';

http_response_code(204);
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !analytics_should_track()) {
    exit;
}

if (($_POST['a'] ?? '') === 'view') {
    // Yalnızca sitenin kendi sayfalarından gelen istek (tarayıcı Origin başlığını gönderir; başka sitelerden sayım şişirilmesin)
    // Origin yoksa ya da 'null' ise (korumalı iframe, başka sitedeki form) Referer'a bakılır; ikisi de yoksa sayılmaz.
    $src = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($src === '' || $src === 'null') {
        $src = (string)($_SERVER['HTTP_REFERER'] ?? '');
    }
    $origin = (string)parse_url($src, PHP_URL_HOST);
    $allowed = array_filter([preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')), (string)parse_url(SITE_URL, PHP_URL_HOST)]);
    $ok = false;
    foreach ($allowed as $h) {
        if ($origin !== '' && strcasecmp($origin, $h) === 0) { $ok = true; break; }
    }
    if (!$ok) {
        exit;
    }
    $id = analytics_record_view((string)($_POST['p'] ?? ''), (int)($_POST['b'] ?? 0), (int)($_POST['s'] ?? 0), substr((string)($_POST['r'] ?? ''), 0, 500));
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['id' => $id]);
    exit;
}

if (empty($_COOKIE['yk_vid'])) {
    exit;
}

$ids = analytics_ids();
$action = $_POST['a'] ?? '';

try {
    if ($action === 'time') {
        $id = (int)($_POST['id'] ?? 0);
        $sec = min(1800, max(0, (int)($_POST['s'] ?? 0)));
        if ($id > 0) {
            db_query("UPDATE analytics_events SET duration_sec = ? WHERE id = ? AND visitor_hash = ? AND event_type = 'view' AND duration_sec < ?", [$sec, $id, $ids['visitor'], $sec]);
        }
    } elseif ($action === 'cart') {
        if (!analytics_write_allowed($ids['session'])) {
            exit;
        }
        $book = db_fetch("SELECT id, store_id FROM books WHERE id = ?", [(int)($_POST['book'] ?? 0)]);
        if ($book) {
            db_query(
                "INSERT INTO analytics_events (event_type, book_id, store_id, visitor_hash, session_hash, created_at) VALUES ('cart_add', ?, ?, ?, ?, ?)",
                [$book['id'], $book['store_id'] ?: null, $ids['visitor'], $ids['session'], gmdate('Y-m-d H:i:s')]
            );
        }
    }
} catch (Throwable $e) {
}
