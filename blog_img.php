<?php
/**
 * Blog görsellerini kalıcı diskten sunar: blog_img.php?f=2026/12/<16 hex>.jpg
 * Yol katı bir kalıpla doğrulanır (üst klasöre çıkılamaz); dosya adları benzersiz olduğundan uzun süre önbelleğe alınır.
 */
define('NK_NO_SESSION', true); // görsel için oturum açılmaz (Set-Cookie olursa Cloudflare önbelleğe almaz)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_img_serve.php';

$f = (string)($_GET['f'] ?? '');
if (!preg_match(BLOG_IMG_RE, $f)) {
    http_response_code(404);
    exit;
}
$path = blog_img_dir() . '/' . $f;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}
$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
// 1 yıl + immutable, ETag/Last-Modified ve 304; Set-Cookie/Pragma/Expires silinir (_img_serve.php)
nk_send_image($path, $types[pathinfo($f, PATHINFO_EXTENSION)]);
