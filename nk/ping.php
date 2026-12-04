<?php
/**
 * Yer imi (bookmarklet) DENEMESİ: NadirKitap sayfasından bu siteye doğrudan veri gönderilebiliyor mu?
 * Yalnızca https://www.nadirkitap.com ve https://nadirkitap.com kökenine CORS izni verir.
 * Hiçbir şey kaydetmez, veritabanına dokunmaz, çerez/oturum kullanmaz; gelen gövdeden yalnızca "test" alanını geri yansıtır.
 */
$allowed = ['https://www.nadirkitap.com', 'https://nadirkitap.com'];
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
header('Vary: Origin');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (in_array($origin, $allowed, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Yalnızca POST']);
    exit;
}
$raw = (string)file_get_contents('php://input', false, null, 0, 4096);
$body = json_decode($raw, true);
$test = is_array($body) ? preg_replace('/[^a-z0-9\-]/', '', strtolower((string)($body['test'] ?? ''))) : '';
echo json_encode([
    'ok' => true,
    'test' => substr($test, 0, 32),
    'origin_ok' => in_array($origin, $allowed, true),
    'time' => gmdate('c'),
]);
