<?php
/**
 * Blog görsellerini kalıcı diskten sunar: blog_img.php?f=2026/12/<16 hex>.jpg
 * Yol katı bir kalıpla doğrulanır (üst klasöre çıkılamaz); dosya adları benzersiz olduğundan uzun süre önbelleğe alınır.
 */
require_once __DIR__ . '/config.php';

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
// Oturum başlığı (Set-Cookie, Pragma, Expires) görselin önbelleğe alınmasını engellemesin
header_remove('Set-Cookie'); header_remove('Pragma'); header_remove('Expires');
header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
readfile($path);
