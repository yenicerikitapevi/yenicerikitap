<?php
/**
 * SATICI PANELİ: Excel'den Toplu Ekle – satırları kaydeden uç nokta (satici/excel.php sayfası çağırır).
 * POST: token (CSRF), options (JSON: default_category_id, dup_mode 'skip'|'stock', lookup, is_active, default_stock, default_condition, update_existing),
 *       rows (JSON dizi, en fazla 60 satır: n, isbn, image_2/3, translator, preparer, publish_place, dimensions, language, cover_type, feature, summary2-4, title, author, publisher, price, old_price, stock, category, shelf_code, condition, year, pages, summary, image_url)
 * Güvenlik: sahaf oturumu + aktif dükkân + CSRF zorunlu. Kitaplar HER ZAMAN oturumdaki sahafın store_id'siyle eklenir;
 * istemciden gelen store_id yok sayılır.
 * Çıktı: {ok, results: [{n, status: added|stock|skipped|error, message, id}], counts, limit_hit, lookups_left}
 */
error_reporting(0);
ini_set('display_errors', '0');
@set_time_limit(120);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../admin/isbn_helper/lib.php';

function sbi_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['store_user']['id'])) sbi_out(['ok' => false, 'message' => 'Oturum kapalı, yeniden giriş yapın.'], 401);
$store = db_fetch("SELECT id, name, is_active FROM stores WHERE id = ?", [(int)$_SESSION['store_user']['id']]);
if (!$store || !$store['is_active']) sbi_out(['ok' => false, 'message' => 'Dükkânınız aktif değil.'], 403);
$store_id = (int)$store['id'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['store_form_token']) || !hash_equals($_SESSION['store_form_token'], (string)($_POST['token'] ?? ''))) {
    sbi_out(['ok' => false, 'message' => 'Geçersiz istek. Sayfayı yenileyin.'], 403);
}
si_run_id((string)($_POST['run'] ?? ''));
session_write_close(); // uzun aramalar panelin diğer sayfalarını kilitlemesin

$rows = json_decode((string)($_POST['rows'] ?? ''), true);
$opt  = json_decode((string)($_POST['options'] ?? ''), true);
if (!is_array($rows) || !$rows || !is_array($opt)) sbi_out(['ok' => false, 'message' => 'Satır verisi okunamadı.'], 400);
if (count($rows) > SI_MAX_ROWS_PER_REQUEST) sbi_out(['ok' => false, 'message' => 'Tek istekte en fazla ' . SI_MAX_ROWS_PER_REQUEST . ' satır gönderilebilir.'], 400);

$o = [
    'default_category_id' => (int)($opt['default_category_id'] ?? 0),
    'dup_mode'            => ($opt['dup_mode'] ?? '') === 'stock' ? 'stock' : 'skip',
    'lookup'              => !empty($opt['lookup']),
    'is_active'           => !empty($opt['is_active']),
    'default_stock'       => max(0, min(100000, (int)($opt['default_stock'] ?? 1))),
    'default_condition'   => (string)($opt['default_condition'] ?? ''),
    'update_existing'     => !empty($opt['update_existing']),
];

$fields = ['isbn', 'title', 'author', 'publisher', 'price', 'old_price', 'stock', 'category', 'shelf_code', 'condition', 'year', 'pages', 'summary', 'image_url',
    'image_2', 'image_3', 'translator', 'preparer', 'publish_place', 'dimensions', 'language', 'cover_type', 'feature', 'summary2', 'summary3', 'summary4', 'dupf', 'dupn'];
$results = [];
$counts = ['added' => 0, 'stock' => 0, 'skipped' => 0, 'error' => 0, 'updated' => 0, 'copies' => 0];
$limit_hit = false;
foreach ($rows as $row) {
    $n = (int)($row['n'] ?? 0);
    if (!is_array($row)) { $counts['error']++; $results[] = ['n' => $n, 'status' => 'error', 'message' => 'Satır okunamadı']; continue; }
    $clean = [];
    foreach ($fields as $f) $clean[$f] = is_scalar($row[$f] ?? null) ? (string)$row[$f] : '';
    try {
        $r = si_process_row($store_id, $clean, $o);
    } catch (Throwable $ex) {
        $r = ['status' => 'error', 'message' => 'Kaydedilemedi (sunucu hatası)', 'id' => null, 'limit_hit' => false];
    }
    if (!empty($r['limit_hit'])) { $limit_hit = true; $o['lookup'] = false; } // sınır dolunca bu istekteki diğer satırlarda arama denenmez
    // 'updated' (yalnız raf/görsel güncellendi) ve stok artırırken ayrıca güncellenenler "güncellendi" sayacında
    $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
    if (!empty($r['copy'])) $counts['copies']++;
    if (!empty($r['upd']) && $r['status'] !== 'updated') $counts['updated']++;
    $results[] = ['n' => $n, 'status' => $r['status'], 'message' => $r['message'], 'id' => $r['id'] ?? null, 'upd' => !empty($r['upd']), 'copy' => !empty($r['copy'])];
}

log_action('Sahaf Excel ile Kitap Ekledi', 'Products', null,
    $store['name'] . ': ' . count($rows) . ' satır — ' . $counts['added'] . ' eklendi, ' . $counts['stock'] . ' stok artırıldı, ' . $counts['skipped'] . ' atlandı, ' . $counts['updated'] . ' raf/görsel güncellendi, ' . $counts['error'] . ' hatalı');

$limit = si_hourly_limit();
sbi_out(['ok' => true, 'results' => $results, 'counts' => $counts, 'limit_hit' => $limit_hit,
    'lookups_left' => $limit > 0 ? max(0, $limit - si_lookups_last_hour($store_id)) : 0]);
