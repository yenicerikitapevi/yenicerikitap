<?php
/**
 * ADMIN MODULE: Orders (p=Orders)
 */
if (!defined('SITE_URL')) exit;

$order_statuses = [
    'Ödeme Bekliyor' => 'bg-info text-dark',
    'Hazırlanıyor'   => 'bg-warning text-dark',
    'Kargolandı'     => 'bg-dark text-white',
    'Tamamlandı'     => 'bg-success text-white',
    'İptal'          => 'bg-danger text-white',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_order_status'])) {
    $order_id = (int)$_POST['order_id'];
    $new_status = sanitize($_POST['status'] ?? '');
    $tracking_number = sanitize($_POST['tracking_number'] ?? '');
    $carrier = array_key_exists($_POST['shipping_carrier'] ?? '', shipping_carriers()) ? $_POST['shipping_carrier'] : null;
    $tracking_url = trim((string)($_POST['tracking_url'] ?? ''));
    $tracking_url_bad = $tracking_url !== '' && !preg_match('#^https://#i', $tracking_url);
    $tracking_url = preg_match('#^https://#i', $tracking_url) ? mb_substr($tracking_url, 0, 500, 'UTF-8') : null;
    $send_ship_mail = !empty($_POST['send_ship_mail']);

    $ord = db_fetch("SELECT order_number, status FROM orders WHERE id = ?", [$order_id]);
    if (!$ord) {
        set_flash('danger', 'Sipariş bulunamadı (silinmiş olabilir). Sayfayı yenileyip tekrar deneyin.');
    } elseif (!isset($order_statuses[$new_status])) {
        set_flash('danger', 'Geçersiz sipariş durumu seçildi; değişiklik kaydedilmedi.');
    }
    if ($ord && isset($order_statuses[$new_status])) {
        $old_status = $ord['status'];
        global $pdo;
        $pdo->beginTransaction();
        try {

        // İptal edilen siparişin kitapları stoğa geri döner; iptalden geri alınırsa tekrar düşülür
        if ($new_status === 'İptal' && $old_status !== 'İptal') {
            db_query("UPDATE books SET stock = stock + (SELECT COALESCE(SUM(quantity), 0) FROM order_items WHERE order_id = ? AND book_id = books.id) WHERE id IN (SELECT book_id FROM order_items WHERE order_id = ?)", [$order_id, $order_id]);
            db_query("UPDATE transactions SET status = 'İptal' WHERE order_id = ?", [$order_id]);
        } elseif ($old_status === 'İptal' && $new_status !== 'İptal') {
            db_query("UPDATE books SET stock = stock - (SELECT COALESCE(SUM(quantity), 0) FROM order_items WHERE order_id = ? AND book_id = books.id) WHERE id IN (SELECT book_id FROM order_items WHERE order_id = ?)", [$order_id, $order_id]);
            db_query("UPDATE transactions SET status = ? WHERE order_id = ?", [$new_status === 'Ödeme Bekliyor' ? 'Bekliyor' : 'Onaylandı', $order_id]);
        } elseif ($old_status === 'Ödeme Bekliyor' && $new_status !== 'Ödeme Bekliyor') {
            // Ödeme beklenen sipariş ilerletildiyse havale alınmış demektir
            db_query("UPDATE transactions SET status = 'Onaylandı', gateway_response = 'Havale/EFT ödemesi yönetici tarafından onaylandı' WHERE order_id = ?", [$order_id]);
        }

        // Puanla ödenen siparişte: iptalde puan iade edilir; iptalden geri alınırsa yeniden düşülür (bakiye yetmezse uyarı + kayıt)
        $pts_warn = '';
        if ($new_status === 'İptal' && $old_status !== 'İptal') {
            $rf = bp_refund_order($order_id);
            if ($rf > 0) log_action('Puan İade', 'Orders', $order_id, "{$ord['order_number']} iptal edildi; {$rf} puan üyeye iade edildi.");
        } elseif ($old_status === 'İptal' && $new_status !== 'İptal') {
            $rd = bp_redebit_order($order_id);
            if ($rd['done']) {
                log_action('Puan Yeniden Düşme', 'Orders', $order_id, "{$ord['order_number']} yeniden açıldı; {$rd['points']} puan tekrar düşüldü." . ($rd['shortfall'] > 0 ? " UYARI: bakiye yetersizdi, {$rd['shortfall']} puan eksiye geçti." : ''));
                if ($rd['shortfall'] > 0) $pts_warn = " UYARI: Sipariş puanla ödenmişti; üyenin bakiyesi yetersiz olduğundan {$rd['shortfall']} puan eksiye geçti (puan kayıtlarına bakın).";
            }
        }
        db_query("UPDATE orders SET status = ?, tracking_number = ?, shipping_carrier = ?, tracking_url = ?, shipped_at = CASE WHEN ? = 'Kargolandı' AND shipped_at IS NULL THEN ? ELSE shipped_at END WHERE id = ?",
            [$new_status, $tracking_number, $carrier, $tracking_url, $new_status, date('Y-m-d H:i:s'), $order_id]);
        $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[Yeniceri] Sipariş durumu kaydedilemedi: ' . $e->getMessage());
            set_flash('danger', "Sipariş #{$ord['order_number']} kaydedilemedi, hiçbir şey değişmedi. Biraz sonra tekrar deneyin (" . mb_substr($e->getMessage(), 0, 160, 'UTF-8') . ').');
            $ord = null;
        }
    }
    if ($ord && isset($order_statuses[$new_status])) {
        log_action('Sipariş Durumu Güncellendi', 'Orders', $order_id, "Sipariş {$ord['order_number']} durumu '{$new_status}' olarak değiştirildi. Kargo: " . (shipping_carriers()[$carrier]['name'] ?? '-') . " / {$tracking_number}");
        $msg = "Sipariş #{$ord['order_number']} durumu güncellendi." . $pts_warn;
        if ($tracking_url_bad) $msg .= ' Takip bağlantısı https:// ile başlamadığı için kaydedilmedi; bağlantı kargo firmasına göre otomatik oluşturulur.';
        // Kargolandı + takip numarası → müşteriye "kargoya verildi" e-postası (işaretliyse)
        if ($send_ship_mail && $new_status === 'Kargolandı' && $tracking_number !== '') {
            try { $sent = send_order_shipped($order_id, true); } catch (Throwable $e) { $sent = false; error_log('[Yeniceri] Kargo e-postası: ' . $e->getMessage()); }
            $msg .= $sent ? ' Müşteriye kargo e-postası gönderildi.' : ' Kargo e-postası gönderilemedi (Site Ayarları → E-posta kaydını kontrol edin).';
        }
        // Ödemesi alınan siparişte kitabı olan sahaflara "kargolayın" e-postası (her sahafa bir kez)
        if (in_array($new_status, so_paid_statuses(), true)) {
            try {
                $ns = so_notify_new_order($order_id);
                if ($ns) $msg .= " {$ns} sahafa sipariş e-postası gönderildi.";
            } catch (Throwable $e) {
                error_log('[Yeniceri] Sahaf bildirimi: ' . $e->getMessage());
            }
        }
        if (!empty($_POST['resend_confirm_mail'])) {
            mail_claim_release($order_id, 'mail_confirm_sent_at');
            try { $resent = send_order_confirmation($order_id); } catch (Throwable $e) { $resent = false; error_log('[Yeniceri] Sipariş e-postası: ' . $e->getMessage()); }
            $msg .= $resent ? ' Sipariş e-postası müşteriye gönderildi.' : ' Sipariş e-postası gönderilemedi (Site Ayarları → E-posta kaydına bakın).';
            if (!$resent) $sent = false;
        }
        set_flash(($send_ship_mail && $new_status === 'Kargolandı' && $tracking_number !== '' && empty($sent)) || (isset($resent) && !$resent) || $pts_warn !== '' || $tracking_url_bad ? 'warning' : 'success', $msg);
    }
    // Form gönderildiği listeye (sekme + sayfa) geri dön; düzenlenen sipariş görünür kalsın
    $back = ['p' => 'Orders'];
    if (is_string($_GET['status'] ?? null) && $_GET['status'] !== '') $back['status'] = $_GET['status'];
    if ((int)($_GET['page'] ?? 0) > 1) $back['page'] = (int)$_GET['page'];
    if (is_string($_GET['store'] ?? null) && $_GET['store'] !== '') $back['store'] = $_GET['store'];
    redirect('index.php?' . http_build_query($back));
}

paytr_expire_pending_orders();
$auto_done = 0;
try {
    $auto_done = orders_autocomplete_delivered();
} catch (Throwable $e) {
    error_log('[Yeniceri] Otomatik tamamlama: ' . $e->getMessage());
}

// Sayfa ilk açıldığında "Ödeme Bekliyor" sekmesi gösterilir; "Tüm Siparişler" sekmesi status=all ile açılır
$status_filter = isset($_GET['status']) ? sanitize((string)$_GET['status']) : 'Ödeme Bekliyor';
if ($status_filter === 'all') $status_filter = '';
$where = "1=1";
$params = [];

if (!empty($status_filter)) {
    $where .= " AND o.status = ?";
    $params[] = $status_filter;
} else {
    $where .= " AND o.status != 'İptal'"; // iptal edilenler yalnızca İptal sekmesinde
}
// Dükkân süzgeci: 'house' = Kitapların Efendisi'nin kendi kitapları, sayı = sahaf (alt dükkân). Kitap silinmiş olsa da
// sahaf gönderisi (order_shipments) kaydından bulunur.
$store_filter = is_string($_GET['store'] ?? null) ? $_GET['store'] : '';
$store_where = '';
$store_params = [];
if ($store_filter === 'house') {
    $store_where = " AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.store_id IS NULL)";
} elseif (ctype_digit($store_filter) && (int)$store_filter > 0) {
    $store_where = " AND (EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.store_id = ?)
                     OR EXISTS (SELECT 1 FROM order_shipments sh WHERE sh.order_id = o.id AND sh.store_id = ?))";
    $store_params = [(int)$store_filter, (int)$store_filter];
} else {
    $store_filter = '';
}
$where .= $store_where;
$params = array_merge($params, $store_params);
$filter_stores = db_fetch_all("SELECT id, name FROM stores ORDER BY name");
$status_counts = array_column(db_fetch_all("SELECT o.status, COUNT(*) as cnt FROM orders o WHERE 1=1{$store_where} GROUP BY o.status", $store_params), 'cnt', 'status');
$store_q = $store_filter !== '' ? '&store=' . urlencode($store_filter) : '';

require_once __DIR__ . '/_pager.php';

// Sayfa başına 50 sipariş (en yeni önce); filtre LIMIT'ten önce uygulanır
$pg = admin_pager_state(db_fetch("SELECT COUNT(*) as cnt FROM orders o WHERE {$where}", $params)['cnt'] ?? 0, 50);
$orders = db_fetch_all("SELECT o.*, u.name as customer_name, u.email as customer_email, u.phone as customer_phone 
                        FROM orders o 
                        LEFT JOIN users u ON o.user_id = u.id 
                        WHERE {$where} 
                        ORDER BY o.created_at DESC, o.id DESC
                        LIMIT {$pg['per_page']} OFFSET {$pg['offset']}", $params);

// Siparişlerin kitapları (tek sorgu): ad, ISBN, raf kodu, satıcı (Kitapların Efendisi / sahaf)
$items_by_order = [];
$shipments_by_order = [];
if ($orders) {
    $oids = array_map('intval', array_column($orders, 'id'));
    foreach (db_fetch_all("SELECT oi.*, b.title, b.isbn, " . so_shelf_sql() . " AS shelf_code, b.cover_image, b.nadirkitap_code, oi.store_id AS book_store_id, s.name AS store_name, s.phone AS store_phone
                           FROM order_items oi
                           LEFT JOIN books b ON b.id = oi.book_id
                           LEFT JOIN stores s ON s.id = oi.store_id
                           WHERE oi.order_id IN (" . implode(',', $oids) . ") ORDER BY oi.id") as $it) {
        $items_by_order[(int)$it['order_id']][] = $it;
    }
    // Sahaf gönderileri (tek sorgu; so_shipments() ile aynı alanlar) — sipariş başına ayrı sorgu yerine
    foreach (db_fetch_all("SELECT sh.*, s.name AS store_name, s.phone AS store_phone
                           FROM order_shipments sh
                           LEFT JOIN stores s ON s.id = sh.store_id
                           WHERE sh.order_id IN (" . implode(',', $oids) . ") ORDER BY sh.id") as $sh) {
        $shipments_by_order[(int)$sh['order_id']][] = $sh;
    }
}
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h5 class="fw-bold text-dark mb-1">Sipariş Operasyonları & Kargo Yönetimi</h5>
        <a class="btn btn-sm btn-outline-primary my-2" href="ptt-ortak-barkod.php">PTT Gönderi Hazırlığı</a>
        <p class="text-muted fs-7 mb-0">Müşteri siparişlerini inceleyebilir, kargo takip numarası girip durumlarını güncelleyebilirsiniz.</p>
    </div>
</div>

<?php if ($auto_done): ?>
    <div class="alert alert-info fs-7 py-2"><i class="bi bi-house-check me-1"></i><?= (int)$auto_done ?> kargolanmış sipariş, kargoya verilişinin üzerinden <?= (int)setting('order_autocomplete_days', (string)ORDER_AUTOCOMPLETE_DAYS_DEFAULT) ?> gün geçtiği için "Tamamlandı" yapıldı.</div>
<?php endif; ?>
<ul class="nav nav-pills mb-4 bg-white p-2 rounded-4 shadow-sm border">
    <li class="nav-item">
        <a class="nav-link <?= empty($status_filter) ? 'active bg-danger text-white' : 'text-secondary' ?> fw-semibold" href="index.php?p=Orders&status=all<?= $store_q ?>">Tüm Siparişler <span class="badge bg-light text-dark ms-1"><?= array_sum($status_counts) - (int)($status_counts['İptal'] ?? 0) ?></span></a>
    </li>
    <?php foreach ($order_statuses as $st => $st_class): ?>
        <li class="nav-item">
            <a class="nav-link <?= $status_filter === $st ? 'active ' . $st_class : 'text-secondary' ?> fw-semibold" href="index.php?p=Orders&status=<?= urlencode($st) ?><?= $store_q ?>"><?= e($st) ?> <span class="badge bg-light text-dark ms-1"><?= (int)($status_counts[$st] ?? 0) ?></span></a>
        </li>
    <?php endforeach; ?>
</ul>

<form method="GET" action="index.php" class="d-flex align-items-center gap-2 mb-3 flex-wrap">
    <input type="hidden" name="p" value="Orders">
    <input type="hidden" name="status" value="<?= e($status_filter !== '' ? $status_filter : 'all') ?>">
    <label for="ordStore" class="fw-semibold fs-7 text-secondary mb-0"><i class="bi bi-shop me-1"></i>Dükkân:</label>
    <select id="ordStore" name="store" class="form-select form-select-sm" style="max-width: 260px;" onchange="this.form.submit()">
        <option value="">Tümü</option>
        <option value="house" <?= $store_filter === 'house' ? 'selected' : '' ?>>Kitapların Efendisi</option>
        <?php foreach ($filter_stores as $fs): ?>
            <option value="<?= (int)$fs['id'] ?>" <?= $store_filter === (string)$fs['id'] ? 'selected' : '' ?>><?= e($fs['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <noscript><button type="submit" class="btn btn-sm btn-outline-secondary">Süz</button></noscript>
</form>

<div class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light fs-7">
                    <tr>
                        <th class="ps-4">Sipariş No & Tarih</th>
                        <th>Müşteri</th>
                        <th>Kitaplar</th>
                        <th>Ödeme Yöntemi</th>
                        <th>Tutar</th>
                        <th>Durum</th>
                        <th>Kargo Takip No</th>
                        <th class="text-end pe-4">İşlemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">Seçilen filtrelere ait sipariş bulunamadı.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $o): ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold text-dark fs-7"><?= e($o['order_number']) ?></div>
                                    <small class="text-muted fs-8"><?= date('d.m.Y H:i', strtotime($o['created_at'])) ?></small>
                                    <?php
                                    // Siparişin dükkânları: kitapların satıcısı (sahaf ya da Kitapların Efendisi); kitap silinmişse sahaf gönderisinden
                                    $o_stores = [];
                                    foreach ($items_by_order[(int)$o['id']] ?? [] as $it) {
                                        if (!empty($it['store_name'])) $o_stores[$it['store_name']] = 'sahaf';
                                        elseif (!empty($it['book_store_id'])) $o_stores['Dükkân #' . (int)$it['book_store_id']] = 'sahaf'; // dükkân silinmiş
                                        elseif (!empty($it['title'])) $o_stores['Kitapların Efendisi'] = 'house';
                                    }
                                    foreach ($shipments_by_order[(int)$o['id']] ?? [] as $sh) {
                                        if (!empty($sh['store_name'])) $o_stores[$sh['store_name']] = 'sahaf';
                                    }
                                    ?>
                                    <?php if ($o_stores): ?>
                                        <div class="mt-1 d-flex flex-wrap gap-1">
                                            <?php foreach ($o_stores as $sn => $kind): ?>
                                                <span class="badge <?= $kind === 'sahaf' ? 'bg-warning text-dark' : 'bg-dark' ?> fs-8"><i class="bi bi-shop me-1"></i><?= e($sn) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark fs-7"><?= e($o['customer_name']) ?></div>
                                    <small class="text-muted fs-8"><?= e($o['customer_phone'] ?? $o['customer_email']) ?></small>
                                </td>
                                <td class="fs-8" style="max-width: 280px;">
                                    <?php $its = $items_by_order[(int)$o['id']] ?? []; foreach (array_slice($its, 0, 3) as $it): ?>
                                        <div class="text-truncate" title="<?= e($it['title'] ?? 'Silinmiş kitap #' . $it['book_id']) ?>">
                                            <b><?= (int)$it['quantity'] ?>×</b> <?= e($it['title'] ?? 'Silinmiş kitap #' . $it['book_id']) ?>
                                            <?php if (!empty($it['store_name'])): ?><span class="badge bg-warning text-dark ms-1"><?= e($it['store_name']) ?></span><?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (count($its) > 3): ?><div class="text-muted">+<?= count($its) - 3 ?> kitap daha</div><?php endif; ?>
                                    <?php if (!$its): ?><span class="text-danger">Kitap kaydı yok</span><?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border fs-8"><i class="bi bi-credit-card me-1"></i> <?= e($o['payment_method']) ?></span>
                                </td>
                                <td>
                                    <div class="fw-extrabold text-danger fs-7"><?= format_price($o['total_amount']) ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $order_statuses[$o['status']] ?? 'bg-secondary' ?> fs-8">
                                        <?= e($o['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($o['tracking_number'])): ?>
                                        <small class="fw-mono text-secondary d-block"><?= e($o['tracking_number']) ?></small>
                                        <small class="text-muted fs-8"><?= e(order_carrier_name($o)) ?><?= !empty($o['mail_shipped_sent_at']) ? ' • <i class="bi bi-envelope-check text-success" title="Kargo e-postası gönderildi"></i>' : '' ?></small>
                                    <?php else: ?>
                                        <small class="text-muted">Girilmedi</small>
                                    <?php endif; ?>
                                    <?php if (!empty($o['mail_confirm_sent_at'])): ?><div class="fs-8 text-success"><i class="bi bi-envelope-check me-1"></i>Sipariş e-postası gitti</div><?php endif; ?>
                                </td>
                                <td class="text-end pe-4">
                                    <button class="btn btn-sm btn-outline-danger me-1" data-bs-toggle="modal" data-bs-target="#orderModal_<?= $o['id'] ?>">
                                        <i class="bi bi-eye-fill me-1"></i> Detay / Kargo
                                    </button>
                                    <a href="fatura.php?id=<?= $o['id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark">
                                        <i class="bi bi-printer-fill me-1"></i> Fatura
                                    </a>
                                    <a href="etiket.php?id=<?= $o['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Kargo adres etiketi (Kitapların Efendisi'nin kitapları)">
                                        <i class="bi bi-tag-fill me-1"></i> Etiket
                                    </a>
                                </td>
                            </tr>

                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php admin_pager_render($pg, 'sipariş'); ?>
</div>

<?php // Pencereler tablonun DIŞINDA: içlerindeki tablo, satır içinde geçersiz HTML olup düzeni bozuyordu ?>
<?php foreach ($orders as $o): ?>
                            <div class="modal fade" id="orderModal_<?= $o['id'] ?>" tabindex="-1">
                                <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
                                    <div class="modal-content rounded-4 border-0">
                                        <div class="modal-header border-bottom px-4">
                                            <h5 class="modal-title fw-bold">Sipariş Yönetimi #<?= e($o['order_number']) ?></h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                        </div>
                                        <?php // Form, kaydırılabilir pencerede gövde ile alt çubuğun arasında: esnek sütun olmazsa gövde kaymaz,
                                              // durum seçimi ve Güncelle düğmesi ekranın altında kesilip ulaşılamaz kalıyordu ?>
                                        <form method="POST" action="" class="d-flex flex-column overflow-hidden" style="min-height: 0;">
                                            <div class="modal-body p-4">
                                                <input type="hidden" name="update_order_status" value="1">
                                                <?php $its = $items_by_order[(int)$o['id']] ?? []; ?>
                                                <div class="fw-semibold text-dark fs-7 mb-2"><i class="bi bi-box-seam me-1"></i> Sipariş İçeriği</div>
                                                <div class="table-responsive mb-3">
                                                    <table class="table table-sm align-middle fs-8 mb-0">
                                                        <thead class="table-light"><tr><th></th><th>Kitap</th><th>Satıcı / Raf</th><th class="text-center">Adet</th><th class="text-end">Fiyat</th><th class="text-end">Tutar</th></tr></thead>
                                                        <tbody>
                                                        <?php foreach ($its as $it): ?>
                                                            <tr>
                                                                <td style="width: 40px;"><img src="../<?= e(cover_url($it['cover_image'] ?? '')) ?>" alt="" width="32" height="46" style="width: 32px; height: 46px; object-fit: cover;" class="rounded border" loading="lazy"></td>
                                                                <td>
                                                                    <div class="fw-semibold"><?= e($it['title'] ?? 'Silinmiş kitap #' . $it['book_id']) ?></div>
                                                                    <div class="text-muted"><?= !empty($it['isbn']) ? 'ISBN ' . e($it['isbn']) : '' ?><?= !empty($it['nadirkitap_code']) ? ' · NK #' . e($it['nadirkitap_code']) : '' ?> · <a href="index.php?p=Products&action=edit&id=<?= (int)$it['book_id'] ?>" target="_blank">kitap #<?= (int)$it['book_id'] ?></a></div>
                                                                </td>
                                                                <td>
                                                                    <?php if (!empty($it['store_name'])): ?>
                                                                        <span class="badge bg-warning text-dark"><?= e($it['store_name']) ?></span><?= !empty($it['store_phone']) ? '<div class="text-muted">' . e($it['store_phone']) . '</div>' : '' ?>
                                                                    <?php else: ?>
                                                                        <span class="badge bg-dark">Kitapların Efendisi</span>
                                                                    <?php endif; ?>
                                                                    <?php if (!empty($it['shelf_code'])): ?><div class="mt-1"><span class="badge bg-light text-dark border"><i class="bi bi-archive me-1"></i><?= e($it['shelf_code']) ?></span></div><?php endif; ?>
                                                                </td>
                                                                <td class="text-center fw-bold"><?= (int)$it['quantity'] ?></td>
                                                                <td class="text-end"><?= format_price($it['price']) ?></td>
                                                                <td class="text-end fw-semibold"><?= format_price($it['total']) ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                        <?php if (!$its): ?><tr><td colspan="6" class="text-danger">Bu siparişte kitap kaydı yok.</td></tr><?php endif; ?>
                                                        </tbody>
                                                        <tfoot class="fs-8">
                                                            <?php if ((float)($o['discount_amount'] ?? 0) > 0): ?><tr><td colspan="5" class="text-end text-success">İndirim<?= !empty($o['coupon_code']) ? ' (kupon ' . e($o['coupon_code']) . ')' : '' ?></td><td class="text-end text-success">-<?= format_price($o['discount_amount']) ?></td></tr><?php endif; ?>
                                                            <?php if ((float)($o['points_discount'] ?? 0) > 0): ?><tr><td colspan="5" class="text-end text-success"><i class="bi bi-stars"></i> Puan indirimi (<?= bp_fmt($o['points_used']) ?> puan; sahaf hakedişini etkilemez)</td><td class="text-end text-success">-<?= format_price($o['points_discount']) ?></td></tr><?php endif; ?>
                                                            <tr><td colspan="5" class="text-end text-muted">Kargo<?= !empty($o['shipping_carrier']) ? ' (' . e(shipping_carriers()[$o['shipping_carrier']]['name'] ?? $o['shipping_carrier']) . ')' : '' ?></td><td class="text-end"><?= (float)$o['shipping_amount'] > 0 ? format_price($o['shipping_amount']) : 'Ücretsiz' ?></td></tr>
                                                            <tr><td colspan="5" class="text-end fw-bold">Toplam</td><td class="text-end fw-bold text-danger"><?= format_price($o['total_amount']) ?></td></tr>
                                                        </tfoot>
                                                    </table>
                                                </div>
                                                <div class="row g-2 mb-3">
                                                    <div class="col-md-6">
                                                        <div class="p-3 bg-light rounded-3 h-100 fs-8">
                                                            <div class="fw-semibold text-dark fs-7 mb-1"><i class="bi bi-person me-1"></i> Müşteri</div>
                                                            <div class="fw-semibold"><?= e($o['customer_name'] ?? '—') ?></div>
                                                            <?php if (!empty($o['customer_phone'])): ?><div><i class="bi bi-telephone me-1"></i><a href="tel:<?= e(preg_replace('/[^\d+]/', '', $o['customer_phone'])) ?>"><?= e($o['customer_phone']) ?></a></div><?php endif; ?>
                                                            <?php if (!empty($o['customer_email'])): ?><div><i class="bi bi-envelope me-1"></i><a href="mailto:<?= e($o['customer_email']) ?>"><?= e($o['customer_email']) ?></a></div><?php endif; ?>
                                                            <div class="text-muted mt-1"><?= e($o['payment_method']) ?> · <?= date('d.m.Y H:i', strtotime($o['created_at'])) ?></div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="p-3 bg-light rounded-3 h-100 fs-8">
                                                            <div class="fw-semibold text-dark fs-7 mb-1"><i class="bi bi-geo-alt me-1"></i> Teslimat Adresi</div>
                                                            <div style="white-space: pre-line;"><?= e($o['shipping_address'] ?: '—') ?></div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <?php $o_ships = $shipments_by_order[(int)$o['id']] ?? []; if ($o_ships): ?>
                                                    <div class="p-3 border rounded-3 mb-3 fs-8">
                                                        <div class="fw-semibold text-dark fs-7 mb-1"><i class="bi bi-truck me-1"></i> Sahaf Gönderileri</div>
                                                        <?php foreach ($o_ships as $sh): $sh_link = order_tracking_link(['shipping_carrier' => $sh['carrier'], 'tracking_number' => $sh['tracking_number'], 'tracking_url' => $sh['tracking_url']]); ?>
                                                            <div class="py-1 border-bottom">
                                                                <b><?= e($sh['store_name'] ?? ('Dükkân #' . $sh['store_id'])) ?></b>:
                                                                <?php if ($sh['shipped_at']): ?>
                                                                    <span class="text-success">kargolandı</span> · <?= e(shipping_carriers()[$sh['carrier']]['name'] ?? $sh['carrier']) ?> ·
                                                                    <?= $sh_link ? '<a href="' . e($sh_link) . '" target="_blank" rel="noopener" class="font-monospace">' . e($sh['tracking_number']) . '</a>' : '<span class="font-monospace">' . e($sh['tracking_number']) . '</span>' ?>
                                                                    · <?= date('d.m.Y H:i', strtotime($sh['shipped_at'])) ?>
                                                                <?php else: ?>
                                                                    <span class="text-warning-emphasis">henüz kargolamadı</span><?= $sh['notified_at'] ? ' · e-postayla bildirildi ' . date('d.m.Y H:i', strtotime($sh['notified_at'])) : '' ?>
                                                                <?php endif; ?>
                                                                · <a href="etiket.php?id=<?= (int)$o['id'] ?>&amp;store=<?= (int)$sh['store_id'] ?>" target="_blank">etiket</a>
                                                                <?php if (!$sh['shipped_at'] && in_array($o['status'], ['Hazırlanıyor', 'Kargolandı'], true)): ?>
                                                                    · <a href="ptt-ortak-barkod.php?order=<?= (int)$o['id'] ?>&amp;store=<?= (int)$sh['store_id'] ?>">PTT gönderi önizlemesi</a>
                                                                <?php endif ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <input type="hidden" name="order_id" value="<?= $o['id'] ?>">

                                                <div class="mb-3">
                                                    <label class="form-label fw-semibold fs-7">Sipariş Durumu</label>
                                                    <select name="status" class="form-select" required>
                                                        <?php foreach (array_keys($order_statuses) as $st): ?>
                                                            <option value="<?= e($st) ?>" <?= $o['status'] === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>

                                                <div class="row g-2 mb-3">
                                                    <div class="col-sm-5">
                                                        <label class="form-label fw-semibold fs-7">Kargo Firması</label>
                                                        <select name="shipping_carrier" class="form-select">
                                                            <option value="">— Seçin —</option>
                                                            <?php foreach (shipping_carriers() as $ck => $cv): ?>
                                                                <option value="<?= $ck ?>" <?= ($o['shipping_carrier'] ?? '') === $ck ? 'selected' : '' ?>><?= e($cv['name']) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </div>
                                                    <div class="col-sm-7">
                                                        <label class="form-label fw-semibold fs-7">Kargo Takip Numarası</label>
                                                        <input type="text" name="tracking_number" class="form-control" value="<?= e($o['tracking_number'] ?? '') ?>" placeholder="Örn: 123456789012">
                                                    </div>
                                                    <div class="col-12">
                                                        <input type="text" inputmode="url" name="tracking_url" class="form-control form-control-sm" value="<?= e($o['tracking_url'] ?? '') ?>" placeholder="İsteğe bağlı: kargo firmasının tam takip bağlantısı (https://...)">
                                                        <div class="form-text fs-8">Boş bırakılırsa firmaya göre otomatik oluşturulur. Müşteri bunu Sipariş Takip sayfasında ve e-postada görür.</div>
                                                    </div>
                                                </div>
                                                <div class="form-check mb-2">
                                                    <input class="form-check-input" type="checkbox" name="resend_confirm_mail" value="1" id="confMail_<?= $o['id'] ?>">
                                                    <label class="form-check-label fs-7" for="confMail_<?= $o['id'] ?>">"Siparişiniz alındı" e-postasını <?= !empty($o['mail_confirm_sent_at']) ? 'tekrar ' : '' ?>gönder<?= empty($o['mail_confirm_sent_at']) ? ' <span class="text-danger">(henüz gönderilmedi)</span>' : '' ?></label>
                                                </div>
                                                <div class="form-check mb-3">
                                                    <input class="form-check-input" type="checkbox" name="send_ship_mail" value="1" id="shipMail_<?= $o['id'] ?>" <?= empty($o['mail_shipped_sent_at']) ? 'checked' : '' ?>>
                                                    <label class="form-check-label fs-7" for="shipMail_<?= $o['id'] ?>">Durum <b>Kargolandı</b> ise müşteriye "kargoya verildi" e-postası gönder<?= !empty($o['mail_shipped_sent_at']) ? ' <span class="text-muted">(daha önce gönderildi: ' . e(date('d.m.Y H:i', strtotime($o['mail_shipped_sent_at']))) . ')</span>' : '' ?></label>
                                                </div>

                                                <?php if ($o['status'] === 'Ödeme Bekliyor' && $o['payment_method'] === 'Kredi Kartı'): ?>
                                                    <div class="alert alert-info fs-8 py-2">Müşteri PayTR ödeme sayfasında. Ödeme sonucu otomatik işlenir; <?= PAYTR_EXPIRE_MINUTES ?> dakika içinde ödenmezse sipariş iptal edilip stok geri eklenir.</div>
                                                <?php elseif ($o['status'] === 'Ödeme Bekliyor'): ?>
                                                    <div class="alert alert-info fs-8 py-2">Havale/EFT ödemesi hesabınıza geçtiyse durumu <strong>Hazırlanıyor</strong> yapın; ödeme onaylandı olarak kaydedilir.</div>
                                                <?php endif; ?>


                                            </div>
                                            <div class="modal-footer border-top px-4">
                                                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Kapat</button>
                                                <button type="submit" class="btn btn-danger font-semibold">Güncelle</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
<?php endforeach; ?>
