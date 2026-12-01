<?php
/**
 * Blog yönetimi JSON uç noktaları (yalnızca yönetici, CSRF korumalı)
 *   POST blog_api.php?a=upload  (alan: image)  → {"url": "/blog_img.php?f=..."}
 *   GET  blog_api.php?a=books&q=arama          → [{id, title, author, price, stock, image}]
 */
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function blog_api_out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!blog_is_admin()) blog_api_out(['error' => 'Oturum kapalı. Yeniden giriş yapın.'], 401);
blog_ensure_schema();
$a = (string)($_GET['a'] ?? '');

if ($a === 'upload') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') blog_api_out(['error' => 'Geçersiz istek.'], 405);
    if (!blog_csrf_ok()) blog_api_out(['error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyin.'], 403);
    try {
        $f = blog_save_image($_FILES['image'] ?? [], 1400);
        log_action('Blog Görseli Yüklendi', 'Blog', null, $f);
        blog_api_out(['url' => blog_img_url($f)]);
    } catch (RuntimeException $ex) {
        blog_api_out(['error' => $ex->getMessage()], 400);
    }
}

if ($a === 'books') {
    $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80, 'UTF-8'));
    if (mb_strlen($q, 'UTF-8') < 2 && !ctype_digit($q)) blog_api_out([]);
    $out = [];
    foreach (blog_book_search($q, 12) as $b) {
        $out[] = [
            'id'     => (int)$b['id'],
            'title'  => (string)$b['title'],
            'author' => (string)($b['author_name'] ?? ''),
            'price'  => format_price($b['price']),
            'stock'  => (int)$b['stock'],
            'image'  => '/' . ltrim(cover_url($b['cover_image'] ?? ''), '/'),
        ];
    }
    blog_api_out($out);
}

blog_api_out(['error' => 'Bilinmeyen işlem.'], 404);
