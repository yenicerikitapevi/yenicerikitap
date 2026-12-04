<?php
/**
 * Yer imi (bookmarklet) DENEMESİ: NadirKitap sayfasından bu siteye doğrudan veri gönderilebiliyor mu?
 * Yalnızca https://www.nadirkitap.com ve https://nadirkitap.com kökenine CORS izni verir.
 * Hiçbir şey kaydetmez, veritabanına dokunmaz, çerez/oturum kullanmaz; gelen gövdeden yalnızca "test" alanını geri yansıtır.
 */
$allowed = ['https://www.nadirkitap.com', 'https://nadirkitap.com'];

/**
 * Deneme: sunucumuz bir NadirKitap fotoğrafını indirebiliyor mu? Yalnızca https ve yalnızca nadirkitap.com alan adları;
 * yönlendirme izlenmez, en çok 8 MB ve 15 sn. İndirilen veri saklanmaz, yalnızca boyutu ve türü bildirilir.
 */
function nkp_fetch_photo($url) {
    $p = parse_url($url);
    $host = strtolower((string)($p['host'] ?? ''));
    if (($p['scheme'] ?? '') !== 'https' || !preg_match('/^([a-z0-9-]+\.)*nadirkitap\.com$/', $host) || isset($p['user']) || isset($p['port'])) {
        return ['ok' => false, 'msg' => 'geçersiz adres'];
    }
    if (!function_exists('curl_init')) return ['ok' => false, 'msg' => 'sunucuda curl yok'];
    $max = 8 * 1024 * 1024;
    $buf = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/*,*/*;q=0.8'],
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, $max) {
            $buf .= $d;
            return strlen($buf) > $max ? 0 : strlen($d);
        },
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code === 0) return ['ok' => false, 'msg' => 'bağlanılamadı' . ($err !== '' ? ' (' . substr($err, 0, 80) . ')' : '')];
    $img = strlen($buf) > 1000 && @getimagesizefromstring($buf) !== false;
    $msg = $host . ', HTTP ' . $code . ', ' . round(strlen($buf) / 1024) . ' KB' . ($type !== '' ? ', ' . substr($type, 0, 40) : '');
    if (!$img && $code === 200) $msg .= ', görsel değil (engel sayfası olabilir)';
    return ['ok' => $code === 200 && $img, 'msg' => $msg];
}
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
$foto = null;
if ($test === 'nk-foto') {
    $foto = nkp_fetch_photo((string)($body['url'] ?? ''));
}
echo json_encode([
    'ok' => true,
    'test' => substr($test, 0, 32),
    'foto_ok' => $foto ? $foto['ok'] : null,
    'foto' => $foto ? $foto['msg'] : null,
    'origin_ok' => in_array($origin, $allowed, true),
    'time' => gmdate('c'),
]);
