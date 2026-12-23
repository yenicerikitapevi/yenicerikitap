<?php
/**
 * YER İMİ (BOOKMARKLET) AKTARIM UÇ NOKTASI
 * Sahafın NadirKitap sayfasında çalışan yer imi (nk/aktar.js) buraya JSON gönderir:
 *   POST /nk/api.php  — Authorization: Bearer ynk_...  — gövde {"op": "...", ...}
 * op: hello | sold | run_start | page | books | run_finish  (sözleşme: yer imi aktarımı ortak sözleşmesi)
 *  - CORS yalnızca https://www.nadirkitap.com ve https://nadirkitap.com; çerez/oturum kullanılmaz.
 *  - Kimlik: satıcı panelinde oluşturulan aktarım anahtarı (_nk_token.php, nk_token_verify).
 *  - Aynı mağaza için aynı anda tek istek işlenir (dosya kilidi; doluysa 409 BUSY, istemci bekleyip yeniden dener).
 *  - Satılanları düşürme ve "tam taramada görülmeyenler onaya düşer" mantığı _nk_sync.php'deki işlevlerle aynıdır;
 *    kitap kaydı masaüstü uygulamasıyla aynı işlevle (nk_save_items) yapılır.
 *  - Alıcı adı/adresi gibi kişisel veriler istenmez ve saklanmaz; sipariş numarası yalnızca özet (SHA-256) olarak tutulur.
 */
define('NK_NO_SESSION', true); // config.php oturum açmasın (çerez yok)
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();

const NKB_ORIGINS   = ['https://www.nadirkitap.com', 'https://nadirkitap.com'];
const NKB_MAX_BODY  = 2 * 1024 * 1024;   // gövde en çok 2 MB
const NKB_MAX_SOLD  = 1000;              // sold: en çok öğe
const NKB_MAX_ROWS  = 100;               // page: en çok satır
const NKB_MAX_BOOKS = 5;                 // books: en çok kitap
const NKB_MAX_PHOTOS = 5;                // books: kitap başına en çok fotoğraf
const NKB_REOPEN_GUARD_DAYS = 3;         // Sattıklarım'dan düşürülen kitap bu süre içinde liste sayfasıyla yeniden açılmaz

$GLOBALS['nkb_sent'] = false;

/** JSON yanıt: araya giren çıktı atılır, loga yazılır */
function nkb_out(array $data, int $status = 200) {
    $stray = '';
    while (ob_get_level()) $stray .= (string)ob_get_clean();
    if (trim($stray) !== '') {
        error_log('[nk/api] JSON öncesi çıktı atıldı: ' . mb_substr(trim(strip_tags($stray)), 0, 500, 'UTF-8'));
    }
    $GLOBALS['nkb_sent'] = true;
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function nkb_fail(int $status, string $code, string $msg, array $extra = []) {
    nkb_out(array_merge(['ok' => false, 'error' => $msg, 'code' => $code], $extra), $status);
}

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true) && empty($GLOBALS['nkb_sent'])) {
        while (ob_get_level()) ob_end_clean();
        error_log('[nk/api] Ölümcül hata: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')');
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'Sunucuda beklenmeyen bir hata oluştu. Biraz sonra yeniden deneyin.', 'code' => 'SERVER'], JSON_UNESCAPED_UNICODE);
    }
});

// --- CORS: yalnızca NadirKitap kökenleri ---
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
header('Vary: Origin');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (in_array($origin, NKB_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Max-Age: 600');
}
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    while (ob_get_level()) ob_end_clean();
    http_response_code(204);
    exit;
}
if ($method !== 'POST') {
    nkb_fail(405, 'INPUT', 'Bu adres yalnızca yer imi düğmesinin isteklerini kabul eder.');
}

// --- Gövde (en çok 2 MB) ---
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > NKB_MAX_BODY) {
    nkb_fail(400, 'INPUT', 'Gönderilen veri çok büyük (en çok 2 MB).');
}
$raw = (string)file_get_contents('php://input', false, null, 0, NKB_MAX_BODY + 1);
if (strlen($raw) > NKB_MAX_BODY) {
    nkb_fail(400, 'INPUT', 'Gönderilen veri çok büyük (en çok 2 MB).');
}
$body = json_decode($raw, true);
if (!is_array($body)) {
    nkb_fail(400, 'INPUT', 'İstek okunamadı (geçersiz JSON).');
}
$op = is_string($body['op'] ?? null) ? $body['op'] : '';
if (!in_array($op, ['hello', 'summary', 'sold', 'run_start', 'page', 'books', 'run_finish'], true)) {
    nkb_fail(400, 'INPUT', 'Bilinmeyen işlem.');
}

// --- Anahtar ---
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($auth === '' && function_exists('getallheaders')) {
    foreach ((array)getallheaders() as $k => $v) {
        if (strcasecmp((string)$k, 'Authorization') === 0) { $auth = (string)$v; break; }
    }
}
$token = preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $am) ? $am[1] : '';

set_time_limit($op === 'books' ? 90 : 30);

// Erken kilit (veritabanından önce): aynı yer iminden gelen eşzamanlı ikinci istek SQLite yazma kilidinde beklemek yerine
// hemen 409 alır. Dosya adı anahtar özetinin ilk 3 hanesi (en çok 4096 dosya; nadir çakışmada istemci yeniden dener).
$lock_dir = rtrim(sys_get_temp_dir(), '/\\');
$early_fp = null;
if ($op !== 'hello' && preg_match('/^ynk_[A-Za-z0-9_-]{43}$/', $token)) {
    $early_fp = @fopen($lock_dir . '/ynk_bm_t_' . substr(hash('sha256', $token), 0, 3) . '.lock', 'c');
    if ($early_fp && !flock($early_fp, LOCK_EX | LOCK_NB)) {
        nkb_fail(409, 'BUSY', 'Mağazanız için başka bir aktarım isteği sürüyor; birkaç saniye sonra yeniden denenecek.');
    }
}

try {
    require_once __DIR__ . '/../config.php';
} catch (Throwable $e) {
    error_log('[nk/api] config: ' . $e->getMessage());
    nkb_fail(500, 'SERVER', 'Sunucu şu anda yanıt veremiyor. Biraz sonra yeniden deneyin.');
}

$store = $token !== '' ? nk_token_verify($token) : null;
if (!$store) {
    nkb_fail(401, 'TOKEN', 'Yer imi anahtarı geçersiz, süresi dolmuş ya da iptal edilmiş. Kitapların Efendisi Satıcı Paneli > "Yer İmi Düğmesi" sayfasından yeni düğme oluşturup eskisinin yerine ekleyin.');
}
$store_id = (int)$store['id'];
$store_name = (string)$store['name'];
$store_nk = trim((string)($store['nadirkitap_code'] ?? ''));

// --- Satılanlar tablosu: (mağaza, sipariş özeti, ürün kodu) bir kez işlenir ---
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS nk_bm_sold (id INTEGER PRIMARY KEY AUTOINCREMENT, store_id INTEGER NOT NULL, order_key TEXT NOT NULL DEFAULT '',
        code TEXT NOT NULL, qty INTEGER NOT NULL DEFAULT 1, action TEXT, created_at DATETIME NOT NULL, UNIQUE (store_id, order_key, code))");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_nk_bm_sold_code ON nk_bm_sold (store_id, code)");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS nk_bm_sold (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, order_key VARCHAR(64) NOT NULL DEFAULT '',
        code VARCHAR(40) NOT NULL, qty INT NOT NULL DEFAULT 1, action VARCHAR(10) NULL, created_at DATETIME NOT NULL,
        UNIQUE KEY ux_nk_bm_sold (store_id, order_key, code), INDEX ix_nk_bm_sold_code (store_id, code)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

/** NadirKitap ürün kodu: yalnızca rakam (nk_seen_record ile aynı kural) */
function nkb_code($v): string {
    if (!is_string($v) && !is_int($v)) return '';
    $v = trim((string)$v);
    return preg_match('/^\d{1,20}$/', $v) ? $v : '';
}

function nkb_str($v, int $max): string {
    if (!is_scalar($v)) return '';
    $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', (string)$v) ?? '');
    return mb_substr($s, 0, $max, 'UTF-8');
}

function nkb_int($v, int $min, int $max, int $default): int {
    if (is_int($v) || (is_string($v) && preg_match('/^\s*-?\d{1,9}\s*$/', $v)) || (is_float($v) && is_finite($v))) {
        return max($min, min($max, (int)$v));
    }
    return $default;
}

function nkb_is_placeholder($cover): bool {
    $c = trim((string)$cover);
    return $c === '' || basename($c) === 'book_placeholder.svg';
}

/**
 * Kitaplarım listesindeki fiyat: istemci sayı olarak gönderir (yeni aktar.js); eski istemci ekrandaki metni ("1.250 TL")
 * gönderebilir. Türkçe biçim: nokta binlik, virgül ondalık ayıracı. Dönüş: [fiyat, tam_sayı_mı (liste kuruş göstermez)].
 */
function nkb_list_price($v): array {
    if (is_int($v) || (is_float($v) && is_finite($v))) {
        $p = max(0.0, round((float)$v, 2));
        return [$p, abs($p - floor($p)) < 0.005];
    }
    $s = nkb_str($v, 40);
    if ($s === '') return [0.0, false];
    $p = nk_parse_price($s);
    $t = str_ireplace(['TL', '₺', ' ', "\u{00A0}"], '', $s);
    return [$p, !preg_match('/[.,]\d{1,2}$/', $t) || abs($p - floor($p)) < 0.005];
}

/** Yalnızca https://*.nadirkitap.com adresleri */
function nkb_nk_url($v): string {
    $u = nkb_str($v, 1000);
    if ($u === '') return '';
    $p = parse_url($u);
    $host = strtolower((string)($p['host'] ?? ''));
    if (($p['scheme'] ?? '') !== 'https' || !preg_match('/^([a-z0-9-]+\.)*nadirkitap\.com$/', $host) || isset($p['user']) || isset($p['port'])) return '';
    return $u;
}

/** Bu çalıştırma (runId) bu mağazanın yer imi eşitlemesi mi */
function nkb_run($run_id, int $store_id): ?array {
    $run_id = is_string($run_id) ? trim($run_id) : '';
    if (!preg_match('/^ynb_\d+_\d{8}_\d{6}_[0-9a-f]{6}$/', $run_id)) return null;
    return db_fetch("SELECT * FROM nk_runs WHERE run_id = ? AND store_id = ?", [$run_id, $store_id]) ?: null;
}

/** Çalıştırmanın liste sayfası kapsamı: [görülen sayfa sayısı, toplam sayfa] */
function nkb_run_coverage(string $run_id): array {
    $rows = db_fetch_all("SELECT page, total_pages FROM nk_seen_pages WHERE run_id = ? AND ptype = 'BOOK' ORDER BY seen_at ASC", [$run_id]);
    $pages = [];
    $total = 0;
    foreach ($rows as $r) {
        $pages[(int)$r['page']] = true;
        if ((int)$r['total_pages'] > 0) $total = (int)$r['total_pages'];
    }
    $seen = 0;
    for ($p = 1; $p <= $total; $p++) {
        if (isset($pages[$p])) $seen++;
    }
    return [$seen, $total];
}

// --- hello: kilitsiz (yalnızca okur) ---
if ($op === 'hello') {
    $cnt = (int)(db_fetch("SELECT COUNT(*) AS cnt FROM books WHERE store_id = ? AND is_active = 1", [$store_id])['cnt'] ?? 0);
    $lo = max(2000, min(10000, (int)setting('nk_request_interval_ms', '2000')));
    nkb_out([
        'ok' => true,
        'store' => ['name' => $store_name, 'nkCode' => $store_nk, 'bookCount' => $cnt],
        'delayMs' => [$lo, $lo + 3000],
        'maxPagesNew' => 40,
        'booksPerRequest' => NKB_MAX_BOOKS,
    ]);
}

// --- summary: kilitsiz (yalnızca okur); tam eşitlemenin kitap aktarımı bittikten sonraki durum ---
if ($op === 'summary') {
    $u = nk_seen_candidates($store_id);
    nkb_out([
        'ok' => true,
        'complete' => $u !== null && !empty($u['complete']),
        'candidates' => $u !== null && !empty($u['complete']) ? count($u['candidates'] ?? []) : 0,
        'uncoded' => $u !== null && !empty($u['complete']) ? count($u['uncoded'] ?? []) : 0,
    ]);
}

// --- Mağaza başına kilit: aynı anda tek istek ---
$lock_fp = @fopen($lock_dir . '/ynk_bm_' . $store_id . '.lock', 'c');
if (!$lock_fp) {
    nkb_fail(500, 'SERVER', 'Sunucu şu anda yanıt veremiyor (kilit). Biraz sonra yeniden deneyin.');
}
if (!flock($lock_fp, LOCK_EX | LOCK_NB)) {
    nkb_fail(409, 'BUSY', 'Mağazanız için başka bir aktarım isteği sürüyor; birkaç saniye sonra yeniden denenecek.');
}

try {
    // ================= sold: Sattıklarım'dan satılanlar =================
    if ($op === 'sold') {
        $items = $body['items'] ?? null;
        if (!is_array($items) || count($items) > NKB_MAX_SOLD) {
            nkb_fail(400, 'INPUT', 'Satılanlar listesi hatalı ya da çok uzun (en çok ' . NKB_MAX_SOLD . ' satır).');
        }
        $statuses = ['odemebekleyen', 'kargobekleyen', 'onaybekleyen', 'transfer', 'tamamlanan'];
        $res = ['dropped' => 0, 'decremented' => 0, 'already' => 0, 'unknown' => 0, 'stocked' => 0, 'ignored' => 0];
        $recheck = [];
        $drop_ids = [];
        $now = date('Y-m-d H:i:s');
        $cache = [];
        $pdo->beginTransaction(); // tek işlem: hızlı ve yarıda kalırsa hiçbir şey yazılmaz
        foreach ($items as $it) {
            if (!is_array($it)) { $res['ignored']++; continue; }
            $code = nkb_code($it['code'] ?? '');
            $status = nkb_str($it['status'] ?? '', 20);
            if ($code === '' || ($status !== '' && !in_array($status, $statuses, true))) { $res['ignored']++; continue; }
            $order = nkb_str($it['order'] ?? '', 100);
            $qty = nkb_int($it['qty'] ?? 1, 1, 1000, 1);
            $okey = $order !== '' ? hash('sha256', $order) : '';

            $book = $cache[$code] ?? ($cache[$code] = db_fetch("SELECT id, stock, is_active FROM books WHERE store_id = ? AND nadirkitap_code = ? ORDER BY is_active DESC, id DESC LIMIT 1", [$store_id, $code]) ?: false);
            if (!$book) { $res['unknown']++; continue; }
            $bid = (int)$book['id'];
            $stock = (int)$book['stock'];

            if ($okey !== '' && db_fetch("SELECT id FROM nk_bm_sold WHERE store_id = ? AND order_key = ? AND code = ?", [$store_id, $okey, $code])) {
                $res['already']++;
                continue;
            }
            if ($stock <= 1 || isset($drop_ids[$bid])) {
                // Tek stoklu kitap: satıştan düşürülür (nk_drop_unseen, aşağıda toplu)
                if ((int)$book['is_active'] === 1 && !isset($drop_ids[$bid])) {
                    $drop_ids[$bid] = true;
                    $res['dropped']++;
                } else {
                    $res['already']++;
                }
                if ($okey === '') db_query("DELETE FROM nk_bm_sold WHERE store_id = ? AND order_key = '' AND code = ?", [$store_id, $code]);
                db_query("INSERT INTO nk_bm_sold (store_id, order_key, code, qty, action, created_at) VALUES (?, ?, ?, ?, 'drop', ?)", [$store_id, $okey, $code, $qty, $now]);
                $cache[$code]['is_active'] = 0;
                continue;
            }
            // Çok stoklu kitap: stok burada AZALTILMAZ. Sattıklarım geçmiş siparişleri de (tamamlanan) gösterir ve bu satışlar
            // NadirKitap'taki stokta zaten düşülmüştür; liste sayfası (page) ya da masaüstü uygulaması o stoğu siteye yazmış
            // olabilir. Sipariş bir kez kaydedilir ve kod istemciye "recheck" olarak döner: istemci kitabın güncel stoğunu
            // Kitaplarım'dan (Ürün Kodu araması) okuyup page ile gönderir. Böylece aynı satış iki kez düşülmez.
            if ($okey === '') { $res['stocked']++; continue; }
            db_query("INSERT INTO nk_bm_sold (store_id, order_key, code, qty, action, created_at) VALUES (?, ?, ?, ?, 'chk', ?)", [$store_id, $okey, $code, $qty, $now]);
            $recheck[$code] = true;
        }
        if ($drop_ids) {
            nk_drop_unseen($store_id, array_keys($drop_ids), 'sold');
        }
        $pdo->commit();
        $parts = [];
        if ($res['dropped']) $parts[] = $res['dropped'] . ' kitap satıştan kaldırıldı';
        if ($res['decremented']) $parts[] = $res['decremented'] . ' kitabın stoğu azaltıldı';
        if ($recheck) $parts[] = count($recheck) . ' çok stoklu kitabın güncel stoğu NadirKitap\'tan okunacak';
        if ($res['already']) $parts[] = $res['already'] . ' satış daha önce işlenmişti';
        if ($res['stocked']) $parts[] = $res['stocked'] . ' çok stoklu kitabın sipariş numarası okunamadığı için stoğuna dokunulmadı';
        if ($res['unknown']) $parts[] = $res['unknown'] . ' ürün sitede bu mağazada yok';
        $msg = $parts ? implode('; ', $parts) . '.' : 'İşlenecek satış bulunamadı.';
        log_action('Yer İmi: Satılanlar', 'Stores', $store_id, "{$store_name}: " . count($items) . " satır; {$msg}");
        nkb_out(array_merge(['ok' => true], $res, ['recheck' => array_map('strval', array_keys($recheck)), 'message' => $msg]));
    }

    // ================= run_start: tam eşitleme başlangıcı =================
    if ($op === 'run_start') {
        if (($body['mode'] ?? '') !== 'full') {
            nkb_fail(400, 'INPUT', 'Eşitleme türü hatalı.');
        }
        $run_id = 'ynb_' . $store_id . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        nk_run_start($run_id, $store_id, false, '*', 'yerimi');
        log_action('Yer İmi: Tam Eşitleme Başladı', 'Stores', $store_id, "{$store_name}, RunID: {$run_id}");
        nkb_out(['ok' => true, 'runId' => $run_id]);
    }

    // ================= page: Kitaplarım liste sayfası =================
    if ($op === 'page') {
        $rows = $body['rows'] ?? null;
        $mode = ($body['mode'] ?? '') === 'full' ? 'full' : 'new';
        if (!is_array($rows) || count($rows) > NKB_MAX_ROWS) {
            nkb_fail(400, 'INPUT', 'Sayfa satırları hatalı ya da çok fazla (en çok ' . NKB_MAX_ROWS . ').');
        }
        $page = nkb_int($body['page'] ?? 0, 0, 100000, 0);
        $total_pages = nkb_int($body['totalPages'] ?? 0, 0, 100000, 0);
        $run = null;
        if ($mode === 'full') {
            $run = nkb_run($body['runId'] ?? '', $store_id);
            if (!$run) {
                nkb_fail(400, 'INPUT', 'Eşitleme oturumu bulunamadı; "Tüm mağazayı eşitle" ile yeniden başlatın.');
            }
            if ($page < 1) {
                nkb_fail(400, 'INPUT', 'Sayfa numarası hatalı.');
            }
        }
        $clean = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $code = nkb_code($r['code'] ?? '');
            if ($code === '' || isset($clean[$code])) continue;
            $stock = $r['stock'] ?? null;
            $clean[$code] = [
                'price' => nkb_list_price($r['price'] ?? ''), // [fiyat, liste kuruşsuz mu]
                'stock' => $stock === null || $stock === '' ? null : nkb_int($stock, 0, 100000, -1),
                'shelf' => nkb_str($r['shelf'] ?? '', 100),
            ];
        }
        $known = [];
        if ($clean) {
            $codes = array_keys($clean);
            $codes = array_map('strval', $codes);
            $in = implode(',', array_fill(0, count($codes), '?'));
            foreach (db_fetch_all("SELECT id, nadirkitap_code, price, stock, shelf_code, is_active, cover_image FROM books WHERE store_id = ? AND nadirkitap_code IN ({$in}) ORDER BY id ASC", array_merge([$store_id], $codes)) as $b) {
                $known[trim((string)$b['nadirkitap_code'])] = $b; // aynı koddan birden çok varsa en yenisi
            }
        }
        $guard_from = date('Y-m-d H:i:s', time() - NKB_REOPEN_GUARD_DAYS * 86400);
        // Sitede satılan adetler NadirKitap stoğundan düşülür: satılan nüsha eşitlemeyle yeniden satışa açılmaz
        $site_sold = nk_site_sold_qty(array_column($known, 'id'));
        $updated = 0;
        $pdo->beginTransaction();
        $unknown = [];
        $missing = []; // yalnızca sitede hiç olmayanlar (unknown'un alt kümesi; kapaksızlar hariç)
        foreach ($clean as $code => $r) {
            $code = (string)$code;
            $b = $known[$code] ?? null;
            if (!$b) { $unknown[] = $code; $missing[] = $code; continue; }
            $set = [];
            $args = [];
            [$price, $whole] = $r['price'];
            $old_price = (float)$b['price'];
            $price_changed = $price > 0 && abs($price - $old_price) >= 0.005
                // Liste kuruş göstermez ("14 TL"): sitedeki 14,50 TL her eşitlemede 14'e/15'e çevrilmez
                && !($whole && $price >= floor($old_price) - 0.005 && $price <= ceil($old_price) + 0.005)
                // Ayrıştırma koruması: fiyat bir anda yüzde birinin altına inmez (ör. "1.250" → 1,25)
                && !($old_price > 0 && $price < $old_price / 100);
            if ($price_changed) { $set[] = 'price = ?'; $args[] = $price; }
            $active_after = (int)$b['is_active'] === 1;
            if ($r['stock'] !== null && $r['stock'] >= 0) {
                $eff_stock = max(0, (int)$r['stock'] - ($site_sold[(int)$b['id']] ?? 0));
                if ($eff_stock !== (int)$b['stock']) { $set[] = 'stock = ?'; $args[] = $eff_stock; }
                if ($eff_stock > 0 && (int)$b['is_active'] !== 1 && ($price > 0 || (float)$b['price'] > 0)
                    && !db_fetch("SELECT id FROM nk_bm_sold WHERE store_id = ? AND code = ? AND action = 'drop' AND created_at >= ? LIMIT 1", [$store_id, $code, $guard_from])) {
                    $set[] = 'is_active = 1'; // NadirKitap'ta yeniden satışta: sitede de satışa açılır
                    $active_after = true;
                }
            }
            if ($r['shelf'] !== '' && $r['shelf'] !== trim((string)$b['shelf_code'])) { $set[] = 'shelf_code = ?'; $args[] = $r['shelf']; }
            // Kapaksız kitap fotoğraf için tam aktarıma (books) gönderilir; satıştan kalkmış (satılmış) kitap gönderilmez,
            // yoksa books onu yeniden satışa açardı.
            if ($active_after && nkb_is_placeholder($b['cover_image'])) $unknown[] = $code;
            if ($set) {
                $args[] = (int)$b['id'];
                $args[] = $store_id;
                db_query("UPDATE books SET " . implode(', ', $set) . " WHERE id = ? AND store_id = ?", $args);
                book_touch((int)$b['id']);
                $updated++;
            }
        }
        $seen = false;
        if ($run) {
            // Kitaplarım listesi tüm ürün türlerini birlikte gösterir: sayfalar "BOOK" türüne yazılır (bkz. run_finish)
            $seen_codes = array_map('strval', array_keys($clean));
            if (!empty($body['merge'])) {
                // Sayfa kayması nedeniyle yeniden okunan sayfa: önceki okumada görülen kodlar korunur
                foreach (db_fetch_all("SELECT code FROM nk_seen_codes WHERE run_id = ? AND ptype = 'BOOK' AND page = ?", [$run['run_id'], $page]) as $sc) {
                    $seen_codes[] = (string)$sc['code'];
                }
            }
            // Hiç kod içermeyen sayfa "görüldü" sayılmaz: okunamayan (boş gelen) bir sayfa kapsamı tamamlatıp
            // üzerindeki satılmamış kitapları aday yapmasın. Liste sayfasında her zaman en az bir ürün olur.
            if ($seen_codes) $seen = nk_seen_record($run['run_id'], $store_id, 'BOOK', $page, $total_pages, $seen_codes, $store_nk);
        }
        $pdo->commit();
        nkb_out(['ok' => true, 'updated' => $updated, 'unknown' => array_values(array_unique($unknown)), 'missing' => array_values(array_unique($missing)), 'seen' => (bool)$seen]);
    }

    // ================= books: tam kitap aktarımı (fotoğraflar sunucuda indirilir) =================
    if ($op === 'books') {
        $items = $body['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > NKB_MAX_BOOKS) {
            nkb_fail(400, 'INPUT', 'Kitap listesi hatalı (bir istekte en çok ' . NKB_MAX_BOOKS . ' kitap).');
        }
        $items = array_values($items);
        $deadline = microtime(true) + 55; // fotoğraflar için toplam süre; kalan fotoğraflar atlanır
        $results = [];
        $saved = 0;
        $photo_total = 0;
        // Bütün kitapların fotoğrafları birlikte hazırlanır: aynı anda indirilir, filigranlar tek temizleyici çalıştırmasıyla
        // temizlenir (eskiden fotoğraf başına ayrı Java başlıyordu; 5 kitaplık istek ~1 dakika sürüyordu).
        $photo_lists = [];
        $bad_counts = [];
        $dup = [];
        $pre_codes = [];
        foreach ($items as $ix => $it) {
            $photo_lists[$ix] = [];
            $bad_counts[$ix] = 0;
            $mi = is_array($it) && is_array($it['meta'] ?? null) ? $it['meta'] : null;
            $pc = $mi ? nkb_code($mi['sourceProductCode'] ?? '') : '';
            if ($pc === '' || trim(nkb_str($mi['name'] ?? '', 300)) === '') continue;
            if (isset($pre_codes[$pc])) { $dup[$ix] = true; continue; } // aynı kitap iki kez: fotoğrafları bir kez indirilir
            $pre_codes[$pc] = true;
            foreach (array_slice(is_array($it['photos'] ?? null) ? $it['photos'] : [], 0, NKB_MAX_PHOTOS) as $u) {
                $u = nkb_nk_url($u);
                if ($u !== '') $photo_lists[$ix][] = $u;
                else $bad_counts[$ix]++;
            }
        }
        $prepared = nk_photos_to_images_many($photo_lists, $deadline);
        foreach ($items as $ix => $it) {
            $meta_in = is_array($it) && is_array($it['meta'] ?? null) ? $it['meta'] : null;
            $code = $meta_in ? nkb_code($meta_in['sourceProductCode'] ?? '') : '';
            if (!$meta_in || $code === '') {
                $results[] = ['code' => $meta_in ? nkb_str($meta_in['sourceProductCode'] ?? '', 40) : '', 'ok' => false, 'photos' => 0, 'cleaned' => 0, 'error' => 'Ürün kodu okunamadı.'];
                continue;
            }
            // Yalnızca bilinen meta anahtarları, düz metin olarak
            $meta = [];
            foreach (['name' => 300, 'author' => 200, 'publisher' => 200, 'price' => 40, 'stockCount' => 10, 'pageCount' => 10, 'year' => 10, 'isbn' => 40,
                      'sellerShelfCode' => 100, 'condition' => 200, 'cover' => 100, 'language' => 100, 'publishPlace' => 150, 'width' => 20, 'height' => 20,
                      'translator' => 200, 'preparer' => 200, 'description' => 20000, 'category1' => 150, 'category2' => 150] as $k => $max) {
                if (isset($meta_in[$k])) $meta[$k] = nkb_str($meta_in[$k], $max);
            }
            $meta['sourceProductCode'] = $code;
            // NadirKitap kategori numarası (düzenleme sayfasındaki T_kat) tabloda varsa kategori üst kategorisiyle birlikte
            // oluşturulur/eşlenir (uygulamanın numarayla gönderdiği yol); ad yalnızca numara tanınmazsa kullanılır.
            $cat_code = nkb_code($meta_in['categoryCode'] ?? '');
            if ($cat_code !== '' && nk_category_label($cat_code) !== '' && nk_category_ensure($cat_code)) {
                $meta['category1'] = '';
                $meta['category2'] = nk_category_label($cat_code);
            }
            $meta['sourceUrl'] = nkb_nk_url($meta_in['sourceUrl'] ?? '');
            if (trim($meta['name'] ?? '') === '') {
                $results[] = ['code' => $code, 'ok' => false, 'photos' => 0, 'cleaned' => 0, 'error' => 'Kitap adı okunamadı.'];
                continue;
            }
            if (!empty($dup[$ix])) {
                $results[] = ['code' => $code, 'ok' => false, 'photos' => 0, 'cleaned' => 0, 'error' => 'Bu kitap aynı istekte iki kez gönderildi.'];
                continue;
            }
            $photos = $photo_lists[$ix];
            $bad_urls = $bad_counts[$ix];
            if ($photos) $meta['photoUrls'] = $photos; // NadirKitap görsel adları (Excel/Toplu Görsel eşleştirmesi için)
            $stats = $prepared[$ix]['stats'];
            $images = $prepared[$ix]['images'];
            unset($prepared[$ix]); // bellek: kaydedilen kitabın görselleri tutulmaz
            $res = ['code' => $code, 'ok' => false, 'photos' => count($images), 'cleaned' => (int)($stats['cleaned'] ?? 0)];
            $perr = [];
            if ($bad_urls) $perr[] = $bad_urls . ' fotoğraf adresi geçersiz (yalnızca https://…nadirkitap.com)';
            if (!empty($stats['failed'])) {
                $perr[] = $stats['failed'] . ' fotoğraf alınamadı' . (!empty($stats['errors'][0]) ? ' (' . mb_substr((string)$stats['errors'][0], 0, 160, 'UTF-8') . ')' : '');
            }
            if ($perr) $res['photoError'] = implode('; ', $perr) . '.';
            // Satıştan kalkmış kitap books ile yeniden açılmaz: nk_save_items her zaman is_active=1 ve stok>=1 yazar.
            // Son NKB_REOPEN_GUARD_DAYS günde Sattıklarım'dan düşürülen ya da NadirKitap'ta stoğu 0 görünen kitabın
            // yalnızca bilgileri/fotoğrafları güncellenir; satış durumu ve stoğu kayıttan sonra eski hâline döndürülür.
            $nk_stock0 = isset($meta['stockCount']) && preg_match('/^\s*0+\s*$/', $meta['stockCount']);
            $prev = db_fetch("SELECT id, stock, is_active FROM books WHERE store_id = ? AND nadirkitap_code = ? ORDER BY id DESC LIMIT 1", [$store_id, $code]);
            $hold = null; // [stock, is_active] kayıttan sonra yazılacak
            if ($prev && (int)$prev['is_active'] !== 1 && ($nk_stock0
                || db_fetch("SELECT id FROM nk_bm_sold WHERE store_id = ? AND code = ? AND action = 'drop' AND created_at >= ? LIMIT 1",
                    [$store_id, $code, date('Y-m-d H:i:s', time() - NKB_REOPEN_GUARD_DAYS * 86400)]))) {
                $hold = [(int)$prev['stock'], 0];
            } elseif ($nk_stock0) {
                $hold = [0, $prev ? (int)$prev['is_active'] : 0]; // NadirKitap'ta stok yok: sitede satın alınamaz
            }
            try {
                // false: Yeniçeri'nin kendi (mağazasız) kitapları yer imi anahtarıyla asla devralınmaz
                $r = nk_save_items($store_id, [['meta' => $meta, 'images' => $images]], false);
                if ($hold && !empty($r['book_ids'])) {
                    db_query("UPDATE books SET stock = ?, is_active = ? WHERE id = ? AND store_id = ?", [$hold[0], $hold[1], (int)$r['book_ids'][0], $store_id]);
                    book_touch((int)$r['book_ids'][0]);
                    $res['held'] = true;
                }
                $res['ok'] = $r['saved'] > 0;
                if ($res['ok']) { $saved++; $photo_total += count($images); }
                else $res['error'] = 'Kitap kaydedilemedi.';
            } catch (Throwable $e) {
                error_log('[nk/api] books ' . $code . ': ' . $e->getMessage());
                $res['error'] = 'Kitap kaydedilirken sunucu hatası oluştu.';
            }
            $results[] = $res;
        }
        log_action('Yer İmi: Kitap Aktarımı', 'Stores', $store_id, "{$store_name}: " . count($items) . " kitaptan {$saved} kaydedildi, {$photo_total} fotoğraf.");
        nkb_out(['ok' => true, 'saved' => $saved, 'results' => $results]);
    }

    // ================= run_finish: tam eşitleme sonu =================
    if ($op === 'run_finish') {
        $run = nkb_run($body['runId'] ?? '', $store_id);
        if (!$run) {
            nkb_fail(400, 'INPUT', 'Eşitleme oturumu bulunamadı.');
        }
        $run_id = (string)$run['run_id'];
        $error = nkb_str($body['error'] ?? '', 500);
        $total = nkb_int($body['total'] ?? 0, 0, 10000000, 0);
        nk_run_finish($run_id, $store_id, $total, $error);
        [$seen_pages, $total_pages] = nkb_run_coverage($run_id);
        $run_complete = $error === '' && $total_pages > 0 && $seen_pages === $total_pages;
        $candidates = 0;
        if ($run_complete) {
            // Kitaplarım listesi Kitap & Dergi ile Sanat & Koleksiyon'u birlikte gösterdiği için ikinci tür ayrıca taranmaz:
            // bu çalıştırmada "kapsandı" olarak işaretlenir (boş, 1/1 sayfa). Böylece nk_seen_candidates iki türü de tamam sayar.
            nk_seen_record($run_id, $store_id, 'EPHEMERA', 1, 1, [], $store_nk);
            $u = nk_seen_candidates($store_id);
            if ($u !== null && !empty($u['complete'])) {
                $candidates = count($u['candidates']);
                $msg = $candidates
                    ? "Tam eşitleme bitti ({$total_pages} sayfa). NadirKitap'ta artık görünmeyen {$candidates} kitap Satıcı Paneli'nde \"Satılanları Düşür\" bölümünde onayınızı bekliyor."
                    : "Tam eşitleme bitti ({$total_pages} sayfa). Sitedeki tüm NadirKitap kitaplarınız NadirKitap'ta görüldü; düşürülecek kitap yok.";
                $nu = count($u['uncoded'] ?? []);
                if ($nu) $msg .= " Ayrıca NadirKitap kodu olmayan ve NadirKitap'ta karşılığı bulunmayan {$nu} kitap aynı bölümde ayrı listelendi; kaldırılacakları seçebilirsiniz.";
            } elseif ($u !== null && !empty($u['too_many'])) {
                $msg = "Tam eşitleme bitti ama sitedeki kitapların çok büyük kısmı NadirKitap'ta görünmedi; bu taramanın hatalı olduğunu gösteriyor. Hiçbir kitap düşürülmedi; eşitlemeyi yeniden çalıştırın, sorun sürerse yöneticiye bildirin.";
            } else {
                $msg = "Tam eşitleme bitti ama tarama kapsamı tamamlanmış görünmüyor; hiçbir kitap düşürülmedi. Eşitlemeyi yeniden çalıştırın.";
            }
        } else {
            $msg = $error !== ''
                ? "Eşitleme yarıda kaldı ({$seen_pages}/" . ($total_pages ?: '?') . " sayfa). Kaldığı yerden devam edebilirsiniz; tüm sayfalar görülmeden hiçbir kitap satılmış sayılmaz."
                : "Eşitleme tamamlanmadı ({$seen_pages}/" . ($total_pages ?: '?') . " sayfa görüldü). Tüm sayfalar görülmeden hiçbir kitap satılmış sayılmaz.";
        }
        log_action('Yer İmi: Tam Eşitleme Bitti', 'Stores', $store_id, "{$store_name}, RunID: {$run_id}, sayfa {$seen_pages}/{$total_pages}, ürün {$total}, aday {$candidates}" . ($error !== '' ? ", hata: {$error}" : ''));
        nkb_out(['ok' => true, 'message' => $msg, 'candidates' => $candidates, 'complete' => $run_complete, 'pages' => $seen_pages, 'totalPages' => $total_pages]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[nk/api] ' . $op . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    nkb_fail(500, 'SERVER', 'Sunucuda bir hata oluştu. Biraz sonra yeniden deneyin; sorun sürerse yöneticiye bildirin.');
}

nkb_fail(400, 'INPUT', 'Bilinmeyen işlem.');
