<?php
/**
 * /google-merchant.xml — Google Merchant Center ürün feed'i (içerik: _merchant_feed.php)
 * Feed en çok saatte bir üretilip geçici klasörde saklanır. Yarım kalmış ya da boş feed ASLA sunulmaz: Google feed'de
 * bulamadığı ürünleri kaldırır. Üretim başarısızsa son sağlam dosya, o da yoksa 503 verilir (Google sonra yeniden dener).
 */
define('NK_NO_SESSION', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_merchant_feed.php';

$with_seller = ($_GET['satici'] ?? '') === '1';
// Kanonik adres dosya adına girer: alan adı ayarı değişirse eski adresli feed sunulmaz
$cache = sys_get_temp_dir() . '/gmc-' . substr(sha1(__DIR__ . '|' . SQLITE_PATH . '|' . CANONICAL_URL), 0, 12) . ($with_seller ? '-satici' : '') . '.xml';
$fresh = function () use ($cache) { clearstatcache(true, $cache); return is_file($cache) && time() - filemtime($cache) < 3600; };

if (!$fresh()) {
    @set_time_limit(180);
    $lock = fopen($cache . '.lock', 'c');
    // Eski dosya varsa beklemeden o sunulur; yoksa üreten isteğin bitmesi beklenir
    if ($lock && flock($lock, is_file($cache) ? LOCK_EX | LOCK_NB : LOCK_EX)) {
        if (!$fresh()) {
            $tmp = $cache . '.tmp';
            try {
                if (gmc_write_feed($tmp, $with_seller) < 1) throw new RuntimeException('Feed boş');
                if (!rename($tmp, $cache)) throw new RuntimeException('Feed dosyası taşınamadı');
            } catch (Throwable $e) {
                error_log('[Merchant feed] ' . $e->getMessage());
                @unlink($tmp);
            }
        }
        flock($lock, LOCK_UN);
    }
    if ($lock) fclose($lock);
}

clearstatcache(true, $cache);
if (!is_file($cache)) {
    http_response_code(503);
    header('Retry-After: 600');
    header('Cache-Control: no-store');
    exit;
}
header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=3600');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($cache);
