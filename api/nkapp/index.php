<?php
/**
 * YENİÇERİ KİTABEVİ - Alt Dükkan & NadirKitap Aktarım API Uç Noktası
 * Desteklenen rotalar:
 *   POST /api/nkapp/conn
 *   GET  /api/nkapp/store-info
 *   GET  /api/nkapp/existing-product-codes
 *   POST /api/nkapp/pbatch/{storeCode}/start
 *   POST /api/nkapp/pbatch/{storeCode}/{productType}/{page}
 *   POST /api/nkapp/pbatch/{storeCode}/finish
 *   POST /api/nkapp/pbatch/{storeCode}/error-report
 *   POST /api/nkapp/client-logs
 */
// Uygulama yalnızca JSON okur: PHP uyarıları/hataları yanıta karışmasın (sunucu loguna yazılır).
// Araya giren her çıktı tamponda tutulur ve JSON gönderilmeden önce atılır; ölümcül hatada da JSON döner.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true) && empty($GLOBALS['nk_json_sent'])) {
        while (ob_get_level()) ob_end_clean();
        error_log('[nkapp] Ölümcül hata: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')');
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'messageList' => ['Sunucu hatası: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')'],
            // Uygulama hata penceresinde 'error' alanını gösteriyor: gerçek sebep orada görünsün
            'success' => false, 'payload' => null, 'error' => 'Sunucu hatası: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

require_once __DIR__ . '/../../config.php';

header('Content-Type: application/json; charset=utf-8');

function nk_json_response($payload = null, $success = true, $messages = [], $error = null, $status = 200) {
    // Yanıttan önce basılmış istenmeyen çıktı (uyarı, boşluk, BOM) atılır ve loga yazılır
    $stray = '';
    while (ob_get_level()) $stray .= (string)ob_get_clean();
    if (trim($stray) !== '') {
        error_log('[nkapp] JSON öncesi çıktı atıldı: ' . mb_substr(trim(strip_tags($stray)), 0, 500, 'UTF-8'));
    }
    $GLOBALS['nk_json_sent'] = true;
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo json_encode([
        'messageList' => array_values($messages),
        'success'     => (bool)$success,
        'payload'     => $payload,
        'error'       => $error
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Rota tespiti (.htaccess ?route=... veya REQUEST_URI üzerinden)
$route = $_GET['route'] ?? '';
if ($route === '') {
    $uri_path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (preg_match('#/api/nkapp(?:/index\.php)?(/.*)?$#i', $uri_path, $m)) {
        $route = $m[1] ?? '/';
    } else {
        $route = $uri_path;
    }
}
$route = '/' . ltrim($route, '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// İstemci logları her zaman kabul edilir
if ($route === '/client-logs' || strpos($route, '/client-logs') === 0) {
    // Uygulamanın kendi günlüğü: panelde (Disk Kullanımı → Aktarım günlüğü) görmek için diske yazılır
    try {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $entries = is_array($in['entries'] ?? null) ? $in['entries'] : [];
        $who = '';
        $hk = trim($_SERVER['HTTP_X_API_KEY'] ?? '');
        if (stripos($hk, 'YNCAUTH:') === 0) {
            $j = json_decode((string)base64_decode(strtr(substr($hk, 8), '-_', '+/')), true);
            $who = is_array($j) ? (string)($j['username'] ?? '') : '';
        }
        $who = preg_replace('/[^\p{L}\p{N}_.@-]/u', '', $who) ?: '?';
        $ver = preg_replace('/[^0-9A-Za-z._-]/', '', (string)($in['appVersion'] ?? ''));
        $dir = nk_client_log_dir();
        if ($entries && (is_dir($dir) || @mkdir($dir, 0775, true))) {
            $file = $dir . '/' . date('Ymd') . '.log';
            if (@filesize($file) < 15 * 1024 * 1024) {
                $out = '';
                foreach (array_slice($entries, 0, 2000) as $e) {
                    if (!is_array($e)) continue;
                    $ts = (int)(($e['timestamp'] ?? 0) / 1000) ?: time();
                    $msg = str_replace(["\r", "\n"], ' ', mb_substr((string)($e['message'] ?? ''), 0, 1000));
                    $st = trim((string)($e['stackTrace'] ?? ''));
                    if ($st !== '') $msg .= ' | ' . str_replace(["\r", "\n", "\t"], ' ', mb_substr($st, 0, 600));
                    $out .= date('d.m H:i:s', $ts) . ' ' . str_pad(substr((string)($e['level'] ?? ''), 0, 5), 5) . " [{$who} v{$ver}] " . $msg . "\n";
                }
                @file_put_contents($file, $out, FILE_APPEND | LOCK_EX);
            }
            foreach (glob($dir . '/*.log') ?: [] as $old) {
                if (@filemtime($old) < time() - 4 * 86400) @unlink($old);
            }
        }
    } catch (Throwable $e) {
    }
    nk_json_response(null, true);
}

// Gövdeyi JSON olarak oku
$raw_body = file_get_contents('php://input');
$body = $raw_body ? json_decode($raw_body, true) : [];
if (!is_array($body)) {
    $body = [];
}

// Kimlik doğrulama: X-Api-Key (YNCAUTH:<base64_json> veya username:password:nkInput) veya JSON gövdesi
$api_key = trim($_SERVER['HTTP_X_API_KEY'] ?? '');
$username = trim((string)($body['username'] ?? ''));
$password = (string)($body['password'] ?? '');
$nk_input = trim((string)($body['nkInput'] ?? $body['nadirkitap'] ?? ''));
$force_update_flag = !empty($body['forceUpdate']) || !empty($_GET['force']);

if (stripos($api_key, 'YNCAUTH:') === 0) {
    $b64 = substr($api_key, 8);
    $b64_std = strtr($b64, '-_', '+/');
    $pad = strlen($b64_std) % 4;
    if ($pad > 0) {
        $b64_std .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($b64_std, true);
    if ($decoded !== false) {
        $auth_data = json_decode($decoded, true);
        if (is_array($auth_data)) {
            $username          = trim((string)($auth_data['username'] ?? $username));
            $password          = (string)($auth_data['password'] ?? $password);
            $nk_input          = trim((string)($auth_data['nkInput'] ?? $nk_input));
            $force_update_flag = $force_update_flag || !empty($auth_data['forceUpdate']);
        }
    }
} elseif ($username === '' && strpos($api_key, ':') !== false) {
    $parts = explode(':', $api_key, 3);
    $username = trim($parts[0] ?? '');
    $password = $parts[1] ?? '';
    if (isset($parts[2])) {
        $nk_input = trim($parts[2]);
    }
}

$authenticated_store = null;
$store_code = '';

if ($username !== '') {
    $store_row = db_fetch("SELECT * FROM stores WHERE LOWER(username) = LOWER(?)", [$username]);
    if (!$store_row) {
        nk_json_response(null, false, ['Kullanıcı adı bulunamadı. Lütfen kullanıcı adınızı kontrol edin.'], 'INVALID_CREDENTIALS', 401);
    }
    if (($store_row['approval_status'] ?? 'approved') !== 'approved') {
        nk_json_response(null, false, ['Sahaf üyelik başvurunuz henüz onaylanmadı. Onaylandıktan sonra kitap aktarabilirsiniz.'], 'STORE_NOT_APPROVED', 403);
    }
    if ((int)$store_row['is_active'] !== 1) {
        nk_json_response(null, false, ['Bu alt dükkan hesabı şu anda pasif durumdadır.'], 'STORE_INACTIVE', 403);
    }
    $pass_ok = password_verify($password, $store_row['password_hash']) || ($store_row['plain_hint'] !== null && $store_row['plain_hint'] !== '' && hash_equals((string)$store_row['plain_hint'], $password));
    if (!$pass_ok) {
        nk_json_response(null, false, ['Şifre hatalı. Lütfen şifrenizi kontrol edin.'], 'INVALID_CREDENTIALS', 401);
    }
    $authenticated_store = $store_row;

    $extracted = extract_nadirkitap_code($nk_input);
    if ($extracted !== '') {
        $store_code = $extracted;
        $nk_url = (stripos($nk_input, 'http') === 0) ? $nk_input : ($store_row['nadirkitap_url'] ?: "https://www.nadirkitap.com/kitapara.php?satici={$store_code}");
        if ($store_row['nadirkitap_code'] !== $store_code || ($nk_input !== '' && stripos($nk_input, 'http') === 0 && $store_row['nadirkitap_url'] !== $nk_input)) {
            db_query("UPDATE stores SET nadirkitap_code = ?, nadirkitap_url = ? WHERE id = ?", [$store_code, $nk_url, $store_row['id']]);
            $authenticated_store['nadirkitap_code'] = $store_code;
            $authenticated_store['nadirkitap_url']  = $nk_url;
        }
    } else {
        $store_code = trim((string)($store_row['nadirkitap_code'] ?? ''));
    }

    if ($store_code === '') {
        nk_json_response(null, false, ['Kitapların çekileceği adres tanınamadı. Lütfen NadirKitap mağaza adresinizi girin.'], 'MISSING_NK_CODE', 400);
    }
} else {
    // Geriye dönük anahtar desteği (varsayılan ilk alt dükkan). Yalnızca panelde açıkça tanımlanmış anahtar kabul edilir;
    // mağaza kodu herkese açık olduğundan kod veya koddan türetilen sabit anahtarlar kimlik doğrulama sayılmaz.
    $configured_key = trim((string)setting('nk_api_key', ''));
    $default_store  = setting('nk_store_code', '348635');
    $key_ok = $configured_key !== '' && strlen($configured_key) >= 16 && $api_key !== '' && hash_equals($configured_key, $api_key);

    if ($key_ok) {
        $authenticated_store = db_fetch("SELECT * FROM stores ORDER BY id ASC LIMIT 1");
        $store_code = $authenticated_store['nadirkitap_code'] ?? $default_store;
    } else {
        nk_json_response(null, false, ['Lütfen Kullanıcı Adı ve Şifreniz ile giriş yapın.'], 'UNAUTHORIZED', 401);
    }
}

$auth_store_id   = $authenticated_store ? (int)$authenticated_store['id'] : null;
$auth_store_name = $authenticated_store['name'] ?? 'Alt Dükkan';
$auth_store_slug = $authenticated_store['slug'] ?? '';

// 1. POST /conn -> NadirKitap Mağaza Kodu döndürür
if ($route === '/conn') {
    nk_json_response(
        (string)$store_code,
        true,
        ["{$auth_store_name} alt dükkanına başarıyla bağlanıldı (Kaynak: {$store_code})."]
    );
}

// 1b. GET /store-info -> Masaüstü uygulaması için Alt Dükkan detaylarını döndürür
if ($route === '/store-info') {
    $book_cnt = $auth_store_id ? (int)(db_fetch("SELECT COUNT(*) as cnt FROM books WHERE store_id = ?", [$auth_store_id])['cnt'] ?? 0) : 0;
    nk_json_response([
        'storeId'     => $auth_store_id,
        'storeName'   => $auth_store_name,
        'storeSlug'   => $auth_store_slug,
        'storeUrl'    => SITE_URL . '/magaza.php?s=' . urlencode($auth_store_slug),
        'nkStoreCode' => (string)$store_code,
        'bookCount'   => $book_cnt
    ], true);
}

// 2. GET /existing-product-codes -> Mükerrer kontrolü için bu alt dükkandaki mevcut NadirKitap ürün kodlarını döndürür
if ($route === '/existing-product-codes') {
    $force_reupload = $force_update_flag || setting('nk_force_update', '0') === '1';
    if ($force_reupload) {
        nk_json_response([], true);
    }
    if ($auth_store_id) {
        $rows = db_fetch_all("SELECT nadirkitap_code, cover_image FROM books WHERE store_id = ? AND nadirkitap_code IS NOT NULL AND nadirkitap_code != ''", [$auth_store_id]);
    } else {
        $rows = db_fetch_all("SELECT nadirkitap_code, cover_image FROM books WHERE nadirkitap_code IS NOT NULL AND nadirkitap_code != ''");
    }
    // "Görselleri yenile" sonrası: fotoğrafı o tarihten eski kitaplar listeye konmaz, uygulama onları yeniden gönderir
    $refresh_at = (int)setting('nk_image_refresh_at', '0');
    $codes = [];
    foreach ($rows as $r) {
        $c = trim((string)$r['nadirkitap_code']);
        if ($refresh_at > 0) {
            $cv = basename((string)$r['cover_image']);
            if ($cv !== '' && $cv !== 'book_placeholder.svg' && strncmp($cv, 'bulk_', 5) !== 0 && !preg_match('#^https?://#i', (string)$r['cover_image'])) { // bulk_: Toplu Görsel Yükleme'nin özgün fotoğrafları korunur
                $mt = @filemtime(UPLOAD_DIR . '/' . $cv);
                if ($mt !== false && $mt < $refresh_at) continue;
            }
        }
        if ($c !== '') {
            $codes[] = $c;
        }
    }
    nk_json_response(array_values(array_unique($codes)), true);
}

// 3. POST /pbatch/{storeCode}/start
if (preg_match('#^/pbatch/([^/]+)/start$#i', $route, $m)) {
    $page_spec = trim((string)($body['pageSpec'] ?? '*'));
    $start_page = 1;
    if (preg_match('/^(\d+)/', $page_spec, $pm)) {
        $start_page = max(1, (int)$pm[1]);
    }
    $run_id = 'ync_' . ($auth_store_id ?: 0) . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
    // "Yeniden güncelle" açıkken uygulama her kitabı gönderir: görülen kodlar satılanları düşürmek için kaydedilir
    nk_run_start($run_id, $auth_store_id, $force_update_flag || setting('nk_force_update', '0') === '1', $page_spec, (string)($body['productType'] ?? ''));
    nk_json_response([
        'runId'                 => $run_id,
        'batchStatus'           => 'ALL',
        'maxBookProductCode'    => null,
        'maxNonBookProductCode' => null,
        'productStatus'         => 'ALL',
        'startPage'             => $start_page,
        'blockedCategories'     => [],
        // NadirKitap çok sık istekte bilgisayarı geçici engelliyor (Cloudflare 429): istekler arası bekleme
        'requestIntervalMs'     => max(800, (int)setting('nk_request_interval_ms', '2000'))
    ], true);
}

// 4. POST /pbatch/{storeCode}/finish
if (preg_match('#^/pbatch/([^/]+)/finish$#i', $route, $m)) {
    $total = (int)($body['totalProducts'] ?? 0);
    $run_id = sanitize($body['runId'] ?? '');
    nk_run_finish($run_id, $auth_store_id, $total, (string)($body['error'] ?? ''));
    log_action('Alt Dükkan NadirKitap Aktarımı', 'Stores', $auth_store_id, "Alt Dükkan: {$auth_store_name}, RunID: {$run_id}, Aktarılan Ürün: {$total}");
    nk_json_response(null, true, ["{$auth_store_name} alt dükkanına toplam {$total} ürün başarıyla aktarıldı."]);
}

// 4b. POST /sync-sold veya POST /pbatch/{storeCode}/sync-sold -> Satılan kitapları tespit edip düşürür
if ($route === '/sync-sold' || preg_match('#^/pbatch/([^/]+)/sync-sold$#i', $route)) {
    $active_codes = $body['activeCodes'] ?? $body['activeProductCodes'] ?? [];
    if (!is_array($active_codes) || empty($active_codes)) {
        // İstemci kod göndermedi (1.4.13 "Satılanları Kontrol Et" taraması sonrası): panel düğmesiyle aynı mantık.
        // Tam taramada adaylar onaysız düşürülmez, Satıcı Paneli'nde onay bekler; tarama yoksa sunucu taraması (nk_server_scan
        // kapalıyken) denenmez, adım adım yönlendirme döner.
        $res = nk_sold_sync($auth_store_id, false);
        nk_json_response(['droppedCount' => (int)($res['dropped'] ?? 0)], true, ["{$auth_store_name}: " . $res['message']]);
    } else {
        $dropped = nk_drop_sold_books($auth_store_id, $active_codes);
        $count = count($dropped);
        log_action('Satılan Kitapları Düşürme (API)', 'Stores', $auth_store_id, "{$auth_store_name}: {$count} adet satılan kitap düşürüldü.");
        nk_json_response([
            'droppedCount' => $count,
            'droppedBooks' => $dropped
        ], true, ["{$auth_store_name} alt dükkanından {$count} adet satılan kitap başarıyla düşürüldü."]);
    }
}

// 5. POST /pbatch/{storeCode}/error-report
if (preg_match('#^/pbatch/([^/]+)/error-report$#i', $route, $m)) {
    // Uygulama bunu yalnızca NadirKitap (Cloudflare) istekleri sınırladığında gönderir; panel günlüğüne yazılır
    try {
        $dir = nk_client_log_dir();
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            $f = fn($k) => str_replace(["\r", "\n"], ' ', mb_substr((string)($body[$k] ?? ''), 0, 500));
            $line = date('d.m H:i:s') . ' HATA  [' . ($username !== '' ? preg_replace('/[^\p{L}\p{N}_.@-]/u', '', $username) : '?') . '] '
                . 'NADİRKİTAP ERİŞİMİ SINIRLADI (' . $f('errorType') . ') HTTP ' . $f('httpStatus') . ', Retry-After: ' . ($f('retryAfterHeader') ?: '-')
                . ', istek sayısı: ' . $f('totalRequestCount') . ', adres: ' . $f('url') . ' | ' . $f('message') . ' ' . $f('details') . "\n";
            @file_put_contents($dir . '/' . date('Ymd') . '.log', $line, FILE_APPEND | LOCK_EX);
        }
        // Engel bitene kadar uygulama sayfa aralarında bekletilir (nk_hourly_pause_minutes): NadirKitap'ın
        // Retry-After süresi (saniye), yoksa 15 dakika; en az 5, en çok 120 dakika
        if ($auth_store_id) {
            $ra = (int)preg_replace('/\D/', '', (string)($body['retryAfterHeader'] ?? ''));
            $mins = min(120, max(5, $ra > 0 ? (int)ceil($ra / 60) : 15));
            $key = 'nk_block_until_' . (int)$auth_store_id;
            $until = max(time() + $mins * 60, (int)(db_fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$key])['setting_value'] ?? 0));
            db_query("DELETE FROM settings WHERE setting_key = ?", [$key]);
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, (string)$until]);
        }
    } catch (Throwable $e) {
    }
    nk_json_response(null, true);
}

/**
 * Saatlik aktarım sınırı (NadirKitap uygulamayı engellemesin diye).
 * Mağaza başına 1 saatlik pencerede gelen kitap sayısı sayılır; sınır dolunca pencerenin bitmesine kalan dakika döner.
 * Uygulama (1.4.6+) bu sayfa yanıtındaki sayıyı "bekle" süresi olarak kullanır, bekler ve kaldığı sayfadan devam eder.
 * Eski sürümler bu sayıyı yok sayar. Ayar: nk_hourly_limit (0 = kapalı).
 */
function nk_hourly_pause_minutes($store_id, $n) {
    return max(nk_block_pause_minutes($store_id), nk_hourly_limit_minutes($store_id, $n));
}

/** NadirKitap engel bildirdiyse (error-report) engelin bitmesine kalan dakika; yoksa 0 */
function nk_block_pause_minutes($store_id) {
    try {
        $until = (int)(db_fetch("SELECT setting_value FROM settings WHERE setting_key = ?", ['nk_block_until_' . (int)$store_id])['setting_value'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
    $left = $until - time();
    return $left > 0 ? min(120, (int)ceil($left / 60)) : 0;
}

function nk_hourly_limit_minutes($store_id, $n) {
    $limit = (int)setting('nk_hourly_limit', '1000');
    if ($limit <= 0 || $n <= 0) return 0;
    $key = 'nk_hour_win_' . (int)$store_id;
    $now = time();
    $row = db_fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
    [$start, $count] = array_map('intval', array_pad(explode(':', (string)($row['setting_value'] ?? '')), 2, 0));
    $wait = 0;
    if ($start > $now) {
        // Bekleme sürerken uygulama yeniden başlatılmış: bekleme bitene kadar beklemesi söylenir
        $count += (int)$n;
        $wait = max(1, (int)ceil(($start - $now) / 60));
    } else {
        if ($start <= 0 || $now - $start >= 3600) {
            $start = $now;
            $count = 0;
        }
        $count += (int)$n;
    }
    if ($wait === 0 && $count >= $limit) {
        $wait = max(1, (int)ceil(($start + 3600 - $now) / 60));
        // Bekleme bitince yeni pencere başlar
        $start = $start + 3600;
        $count = 0;
    }
    try {
        db_query("DELETE FROM settings WHERE setting_key = ?", [$key]);
        db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, $start . ':' . $count]);
    } catch (Throwable $e) {
        return 0;
    }
    if ($wait > 0) {
        $dir = nk_client_log_dir();
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            @file_put_contents($dir . '/' . date('Ymd') . '.log', date('d.m H:i:s') . " BİLGİ [mağaza {$store_id}] Saatlik sınır ({$limit} kitap) doldu: uygulama {$wait} dakika bekleyip kaldığı yerden devam edecek (" . date('H:i', $now + $wait * 60) . ").\n", FILE_APPEND | LOCK_EX);
        }
    }
    return $wait;
}

// 5b. POST /pbatch/{storeCode}/seen/{BOOK|EPHEMERA}/{page} -> uygulamanın (1.4.9+) bu liste sayfasında gördüğü TÜM
// ürün kodları (sitede olup atlananlar dahil) ve NadirKitap'ın bildirdiği toplam sayfa. Satılanları bulmak için (_nk_sync.php).
if (preg_match('#^/pbatch/([^/]+)/seen/([A-Za-z]+)/(\d+)$#', $route, $m)) {
    $codes = is_array($body['codes'] ?? null) ? array_map('strval', $body['codes']) : [];
    $ok = nk_seen_record((string)($body['runId'] ?? ''), $auth_store_id, strtoupper($m[2]), (int)$m[3], (int)($body['totalPages'] ?? 0), $codes, urldecode($m[1]));
    nk_json_response($ok ? count($codes) : 0, true);
}

// 6. POST /pbatch/{storeCode}/{productType}/{page} -> Sayfadaki ürünleri kullanıcının Alt Dükkanına kaydet
if (preg_match('#^/pbatch/([^/]+)/([^/]+)/(\d+)$#i', $route, $m)) {
    $items = $body['items'] ?? [];
    if (!is_array($items) || empty($items)) {
        nk_json_response(0, true);
    }
    // Bu sayfada NadirKitap'ta görülen ürün kodları (tam aktarımla satılanları düşürmek için)
    nk_run_page((string)($body['runId'] ?? ''), $auth_store_id, (int)$m[3], array_map(function ($it) {
        return is_array($it) && is_array($it['meta'] ?? null) ? (string)($it['meta']['sourceProductCode'] ?? '') : '';
    }, $items));

    try {
        nk_save_items($auth_store_id, $items);
    } catch (Throwable $e) {
        $why = 'Ürün kaydı sırasında sunucu hatası: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        nk_json_response(null, false, [$why], $why, 500);
    }

    // Yanıt: uygulamanın beklemesi gereken dakika (0 = beklemeden devam). Eski sürümler bu sayıyı kullanmaz.
    nk_json_response(nk_hourly_pause_minutes($auth_store_id, count($items)), true);
}

nk_json_response(null, false, ['Bilinmeyen API uç noktası: ' . $route], 'NOT_FOUND', 404);
