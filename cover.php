<?php
/**
 * Kalıcı diskteki yüklenmiş kapak resimlerini sunar (cover.php?f=dosya.jpg)
 * cover.php?f=dosya.jpg&fmt=webp → WebP sürümü (ilk istekte üretilip diskte saklanır; <picture> ile kullanılır)
 *
 * config.php BİLEREK yüklenmez: veritabanı, tablo denetimleri ve oturum (Set-Cookie) gerekmez. Bu dosya her kitap
 * kartında ve botlarca çok sık istenir; yanıt çerezsiz ve uzun önbelleklidir (tarayıcı önbelleği + ETag/304).
 * DİKKAT: Cloudflare .php uzantısını varsayılan olarak ÖNBELLEĞE ALMAZ (cf-cache-status: DYNAMIC). Kenar önbelleği
 * için panelde Cache Rule gerekir: URI yolu /cover.php veya /blog_img.php → "Eligible for cache", Edge TTL "origin
 * Cache-Control'a uy", Cache Key → Query string: yalnızca f ve fmt (önemsiz parametrelerle önbellek atlatılamasın).
 * Doğrulama: curl -sI 'https://<alan>/cover.php?f=<dosya>.jpg' iki kez → cf-cache-status: HIT. Ayrıntı: _img_serve.php
 */
require_once __DIR__ . '/_img_serve.php';
if (!defined('UPLOAD_DIR')) define('UPLOAD_DIR', nk_upload_dir());

$name = basename($_GET['f'] ?? '');
$path = UPLOAD_DIR . '/' . $name;
$types = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif'
];
$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

if ($name === '' || !isset($types[$ext]) || !is_file($path)) {
    http_response_code(404);
    exit;
}

if (($_GET['fmt'] ?? '') === 'webp' && in_array($ext, ['jpg', 'jpeg', 'png'], true) && function_exists('imagewebp')) {
    $webp = UPLOAD_DIR . '/webp/' . pathinfo($name, PATHINFO_FILENAME) . '.webp';
    if (!is_file($webp) || filemtime($webp) < filemtime($path)) {
        $im = @imagecreatefromstring((string)file_get_contents($path));
        if ($im) {
            if (!is_dir(dirname($webp))) {
                @mkdir(dirname($webp), 0775, true);
            }
            imagepalettetotruecolor($im);
            imagealphablending($im, true);
            imagesavealpha($im, true);
            // Geçici dosyaya yazıp atomik rename: eşzamanlı istek yarım yazılmış WebP'yi (1 yıl immutable) sunmasın
            $tmp = $webp . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@imagewebp($im, $tmp, 80) && is_file($tmp) && filesize($tmp) > 0) {
                @rename($tmp, $webp);
            }
            if (is_file($tmp)) @unlink($tmp);
            imagedestroy($im);
        }
    }
    if (is_file($webp) && filesize($webp) > 0) {
        $path = $webp;
        $ext = 'webp';
    }
}

// Dosya adları benzersiz, içerik değişmez: 1 yıl + immutable, ETag/Last-Modified ve 304
nk_send_image($path, $types[$ext]);
