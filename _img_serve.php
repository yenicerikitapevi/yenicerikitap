<?php
/**
 * GÖRSEL SUNUMU İÇİN HAFİF YARDIMCILAR — veritabanı / oturum gerektirmez (cover.php config.php'yi hiç yüklemez).
 * Testi: tests/bot_block_test.php
 *
 * Neden: cover.php her kitap kartında çağrılır; botlar saniyede onlarca kez ister. Eskiden her istek tüm config.php
 * açılışını (SQLite, tablo denetimleri, oturum) çalıştırıyor ve oturumdan gelen Set-Cookie yüzünden Cloudflare
 * yanıtı önbelleğe alamıyordu. Artık: oturum yok, Set-Cookie yok, ETag/Last-Modified ile 304 yanıtı var.
 */

/**
 * Yüklenen dosyaların klasörü (config.php'deki UPLOAD_DIR de buradan gelir; tek kaynak).
 * Render'da veritabanının yanındaki kalıcı disk: /var/data/uploads
 */
function nk_upload_dir() {
    return getenv('UPLOAD_DIR') ?: (getenv('SQLITE_PATH') ? dirname(getenv('SQLITE_PATH')) . '/uploads' : __DIR__ . '/uploads');
}

/**
 * Dosyanın ETag değeri (boyut + değiştirilme zamanı; dosya içeriği okunmaz, ucuzdur). Tırnak işaretleriyle döner.
 */
function nk_img_etag($size, $mtime) {
    return '"' . dechex((int)$size) . '-' . dechex((int)$mtime) . '"';
}

/**
 * Tarayıcının / Cloudflare'in elindeki kopya hâlâ geçerli mi? (304 Not Modified gönderilebilir mi?)
 * If-None-Match varsa yalnızca ona bakılır (RFC 9110); yoksa If-Modified-Since tarihine bakılır.
 */
function nk_img_not_modified($etag, $mtime, $if_none_match, $if_modified_since) {
    $inm = trim((string)$if_none_match);
    if ($inm !== '') {
        if ($inm === '*') return true;
        foreach (explode(',', $inm) as $tag) {
            $tag = trim($tag);
            if (strncmp($tag, 'W/', 2) === 0) $tag = substr($tag, 2); // zayıf karşılaştırma (sıkıştırma katmanları W/ ekleyebilir)
            if ($tag === $etag) return true;
        }
        return false;
    }
    $ims = trim((string)$if_modified_since);
    if ($ims !== '') {
        $t = strtotime($ims);
        return $t !== false && (int)$mtime <= $t;
    }
    return false;
}

/**
 * Görseli önbellek başlıklarıyla gönderir; istemcinin kopyası güncelse yalnızca 304 döner (gövde yok).
 * Dosya adları benzersiz (cover_<tarih>_<rastgele>, nk_..._<md5>, bulk_..._<md5>, blog <16 hex>) ve içerikleri
 * değişmediği için 1 yıl + immutable verilir. Oturumdan kalmış olabilecek başlıklar (Set-Cookie, Pragma, Expires)
 * silinir: Cloudflare Set-Cookie içeren yanıtı önbelleğe almaz.
 */
function nk_send_image($path, $content_type) {
    $size = (int)filesize($path);
    $mtime = (int)filemtime($path);
    $etag = nk_img_etag($size, $mtime);
    header_remove('Set-Cookie');
    header_remove('Pragma');
    header_remove('Expires');
    header('Cache-Control: public, max-age=31536000, immutable');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    if (nk_img_not_modified($etag, $mtime, $_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) {
        http_response_code(304);
        return;
    }
    header('Content-Type: ' . $content_type);
    header('Content-Length: ' . $size);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        readfile($path);
    }
}
