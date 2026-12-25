<?php
/**
 * SATICI PANELİ: Sahaf yalnızca kendi dükkânını görür
 *  - Dükkânım: dükkân bilgileri, özet, kendi kitapları (arama + sayfalama)
 *  - Raporlar: kendi kitaplarının ve vitrin sayfasının ziyaret / satış raporu
 * Kitap ekleme/düzenleme: kitap.php (ya da aktarım uygulaması); listede toplu satışa alma / kaldırma / silme
 */
require_once __DIR__ . '/../config.php';

if (!isset($_SESSION['store_user'])) {
    redirect('login.php');
}
$store = db_fetch("SELECT * FROM stores WHERE id = ?", [(int)$_SESSION['store_user']['id']]);
if (!$store || !$store['is_active']) {
    unset($_SESSION['store_user']);
    redirect('login.php');
}

$report_store_id = (int)$store['id'];
if (empty($_SESSION['store_form_token'])) {
    $_SESSION['store_form_token'] = bin2hex(random_bytes(16));
}
$store_token = $_SESSION['store_form_token'];

// Listeden hızlı stok değişikliği (AJAX): yalnızca bu dükkânın kitabı
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'stock') {
    header('Content-Type: application/json; charset=utf-8');
    $sid = (int)($_POST['id'] ?? 0);
    $sval = (int)($_POST['stock'] ?? -1);
    if (!hash_equals($store_token, (string)($_POST['token'] ?? '')) || $sval < 0 || $sval > 100000
        || !db_fetch("SELECT id FROM books WHERE id = ? AND store_id = ?", [$sid, $report_store_id])) {
        echo json_encode(['ok' => false, 'error' => 'Stok kaydedilemedi, sayfayı yenileyin.']);
        exit;
    }
    db_query("UPDATE books SET stock = ? WHERE id = ? AND store_id = ?", [$sval, $sid, $report_store_id]);
    echo json_encode(['ok' => true, 'stock' => $sval]);
    exit;
}

// Toplu işlem: yalnızca bu dükkânın kitapları etkilenir
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk' && hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    $op = $_POST['op'] ?? '';
    $mine = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $mine = array_map('intval', array_column(db_fetch_all("SELECT id FROM books WHERE store_id = ? AND id IN ({$in})", array_merge([$report_store_id], $ids)), 'id'));
    }
    if (!$mine) {
        set_flash('warning', 'Önce listeden kitap seçin.');
    } else {
        $min = implode(',', $mine);
        if ($op === 'activate') {
            db_query("UPDATE books SET is_active = 1 WHERE id IN ({$min}) AND price > 0");
            set_flash('success', count($mine) . ' kitap satışa alındı.');
        } elseif ($op === 'deactivate') {
            db_query("UPDATE books SET is_active = 0 WHERE id IN ({$min})");
            set_flash('success', count($mine) . ' kitap satıştan kaldırıldı.');
        } elseif ($op === 'delete') {
            // Siparişi olan kitap silinmez (sipariş geçmişi bozulmasın), satıştan kaldırılır
            $ordered = array_map('intval', array_column(db_fetch_all("SELECT DISTINCT book_id FROM order_items WHERE book_id IN ({$min})"), 'book_id'));
            $deletable = array_values(array_diff($mine, $ordered));
            if ($ordered) db_query("UPDATE books SET is_active = 0 WHERE id IN (" . implode(',', $ordered) . ")");
            if ($deletable) {
                $din = implode(',', $deletable);
                foreach (db_fetch_all("SELECT cover_image FROM books WHERE id IN ({$din})") as $cv) {
                    if (!empty($cv['cover_image']) && strpos($cv['cover_image'], 'cover_') === 0) @unlink(UPLOAD_DIR . '/' . basename($cv['cover_image']));
                }
                db_query("DELETE FROM book_showcase WHERE book_id IN ({$din})");
                db_query("DELETE FROM book_collection WHERE book_id IN ({$din})");
                db_query("DELETE FROM books WHERE id IN ({$din}) AND store_id = ?", [$report_store_id]);
            }
            log_action('Sahaf Kitap Sildi', 'Products', null, $store['name'] . ': ' . count($deletable) . ' silindi, ' . count($ordered) . ' satıştan kaldırıldı');
            set_flash('success', count($deletable) . ' kitap silindi.' . ($ordered ? ' Siparişi olan ' . count($ordered) . ' kitap silinmedi, satıştan kaldırıldı.' : ''));
        }
    }
    redirect('index.php?' . http_build_query(array_filter(['q' => $_POST['q'] ?? '', 'durum' => $_POST['durum'] ?? '', 'page' => $_POST['page'] ?? ''])));
}
// Oturum kilidini erken bırak (yalnızca GET/HEAD): yavaş bir rapor sekmesi aynı tarayıcıdaki diğer tıklamaları (yönetim
// paneli dahil, aynı oturum çerezi) bekletmesin. POST işlemleri yukarıda bitti (hepsi redirect ile çıkar); bu noktadan sonra
// sayfa oturuma yazmaz. Görsel sekmesinin (bulkimages.php) belirteci ve uyarı mesajı kapatmadan önce hazırlanır.
$flash_html = get_flash();
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    if (empty($_SESSION['bulk_images_token'])) $_SESSION['bulk_images_token'] = bin2hex(random_bytes(16));
    session_release_for_read();
}

$report_base     = 'index.php?tab=rapor&';
$tab             = in_array($_GET['tab'] ?? '', ['rapor', 'mesaj', 'siparis', 'hakedis', 'gorsel'], true) ? $_GET['tab'] : 'dukkan';

// Dükkân bilgileri: sahaf açıklama, şehir, telefon, adres, yetkili ve bildirim e-postasını kendisi düzenler
// (dükkân adı, kullanıcı adı, IBAN, vergi bilgileri ve komisyon yalnızca yönetimden değişir)
// Raf kodu: sahaf, raf kodu kayıtlı olmayan kitaba siparişin içinden ya da Kitaplarım'dan raf kodu yazar.
// Aynı NadirKitap kodlu kendi kopyalarından raf kodu boş olanlara da yazılır; sonraki NadirKitap eşitlemesi boş raf koduyla bunu silmez.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'shelf') {
    $back = preg_replace('/[^A-Za-z0-9_=&%.\-]/', '', (string)($_POST['back'] ?? ''));
    $anchor = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_POST['anchor'] ?? ''));
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
    } else {
        $bid = (int)($_POST['book_id'] ?? 0);
        $shelf = mb_substr(trim((string)sanitize(is_string($_POST['shelf'] ?? null) ? $_POST['shelf'] : '')), 0, 50, 'UTF-8');
        $bk = $bid > 0 ? db_fetch("SELECT id, title, nadirkitap_code FROM books WHERE id = ? AND store_id = ?", [$bid, $report_store_id]) : null;
        if (!$bk) {
            set_flash('danger', 'Kitap bulunamadı.');
        } elseif ($shelf === '') {
            set_flash('warning', 'Raf kodu boş olamaz.');
        } else {
            db_query("UPDATE books SET shelf_code = ? WHERE id = ?", [$shelf, $bid]);
            $nk = trim((string)$bk['nadirkitap_code']);
            if ($nk !== '') {
                db_query("UPDATE books SET shelf_code = ? WHERE store_id = ? AND nadirkitap_code = ? AND id != ? AND (shelf_code IS NULL OR TRIM(shelf_code) = '')", [$shelf, $report_store_id, $nk, $bid]);
            }
            set_flash('success', '"' . $bk['title'] . '" için raf kodu kaydedildi: ' . $shelf);
        }
    }
    redirect('index.php' . ($back !== '' ? '?' . $back : '') . ($anchor !== '' ? '#' . $anchor : ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'profile') {
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
    } else {
        $cut = fn($k, $n) => mb_substr(trim((string)sanitize(is_string($_POST[$k] ?? null) ? $_POST[$k] : '')), 0, $n, 'UTF-8');
        $pf = [
            'description'  => $cut('description', 300),
            'profile_text' => $cut('profile_text', 5000),
            'city'         => $cut('city', 60),
            'phone'        => $cut('phone', 30),
            'address'      => $cut('address', 300),
            'contact_name' => $cut('contact_name', 100),
        ];
        $em = trim((string)($_POST['email'] ?? ''));
        if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) {
            set_flash('danger', 'E-posta adresi geçerli değil; bilgiler kaydedilmedi.');
        } elseif ($pf['phone'] !== '' && !preg_match('/^[0-9+() \-]{7,30}$/', $pf['phone'])) {
            set_flash('danger', 'Telefon numarası yalnızca rakam, boşluk, +, - ve parantez içerebilir; bilgiler kaydedilmedi.');
        } else {
            $pf['email'] = $em !== '' ? mb_substr($em, 0, 190) : '';
            $pf = array_map(fn($v) => $v === '' ? null : $v, $pf);
            db_query("UPDATE stores SET description = ?, profile_text = ?, city = ?, phone = ?, address = ?, contact_name = ?, email = ? WHERE id = ?",
                [$pf['description'], $pf['profile_text'], $pf['city'], $pf['phone'], $pf['address'], $pf['contact_name'], $pf['email'], $report_store_id]);
            log_action('Dükkân Bilgileri Güncellendi', 'Stores', $report_store_id, 'Sahaf kendi panelinden güncelledi.');
            set_flash('success', 'Dükkân bilgileriniz kaydedildi; vitrin sayfanızda görünüyor.');
        }
    }
    redirect('index.php#profil');
}

// Dükkân logosu: sahaf kendi logosunu yükler / kaldırır (vitrin sayfasında ve sahaflar listesinde görünür)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['logo', 'logo_delete'], true)) {
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
    } else {
        $old_logo = basename((string)(db_fetch("SELECT logo FROM stores WHERE id = ?", [$report_store_id])['logo'] ?? ''));
        $new_logo = null;
        if ($_POST['action'] === 'logo') {
            $f = $_FILES['logo'] ?? null;
            $info = ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) ? @getimagesize($f['tmp_name']) : false;
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                set_flash('warning', 'Önce bir logo dosyası seçin.');
            } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)$f['size'] > 2 * 1024 * 1024) {
                set_flash('danger', 'Logo en fazla 2 MB olabilir.');
            } elseif ($f['error'] !== UPLOAD_ERR_OK) {
                set_flash('danger', 'Logo yüklenemedi, lütfen tekrar deneyin.');
            } elseif (!$info || !isset($types[$info[2]])) {
                set_flash('danger', 'Logo JPG, PNG veya WEBP biçiminde bir resim olmalı.');
            } elseif ($info[0] < 64 || $info[1] < 64 || $info[0] > 5000 || $info[1] > 5000) {
                set_flash('danger', 'Logo en az 64×64, en çok 5000×5000 piksel olmalı.');
            } else {
                $name = 'logo_' . (int)$report_store_id . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $types[$info[2]];
                if ((is_dir(UPLOAD_DIR) || @mkdir(UPLOAD_DIR, 0775, true)) && move_uploaded_file($f['tmp_name'], UPLOAD_DIR . '/' . $name)) {
                    $new_logo = $name;
                    db_query("UPDATE stores SET logo = ? WHERE id = ?", [$new_logo, $report_store_id]);
                    set_flash('success', 'Logonuz kaydedildi; vitrin sayfanızda görünüyor.');
                } else {
                    set_flash('danger', 'Logo kaydedilemedi, lütfen tekrar deneyin.');
                }
            }
        } else {
            db_query("UPDATE stores SET logo = NULL WHERE id = ?", [$report_store_id]);
            $new_logo = '';
            set_flash('success', 'Logo kaldırıldı.');
        }
        // Yerine geçen eski logo dosyası (yalnızca bu paneldeki yüklemeler) silinir
        if ($new_logo !== null && $old_logo !== '' && $old_logo !== $new_logo && preg_match('/^logo_' . (int)$report_store_id . '_/', $old_logo)) {
            @unlink(UPLOAD_DIR . '/' . $old_logo);
        }
    }
    redirect('index.php#logo');
}

// Sipariş kargolandı: kargo firması + takip numarası (yalnızca bu dükkânın kitabı olan sipariş)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ship') {
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
    } else {
        [$ok, $msg] = so_ship((int)($_POST['order_id'] ?? 0), $report_store_id, $_POST['carrier'] ?? '', $_POST['tracking_number'] ?? '');
        set_flash($ok ? 'success' : 'danger', $msg);
    }
    redirect('index.php?' . http_build_query(array_filter(['tab' => 'siparis', 'f' => $_POST['f'] ?? ''])));
}
$to_ship = so_to_ship_count($report_store_id);

// Müşteri sorusuna yanıt (yalnızca bu dükkânın soruları)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bq_reply') {
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
    } else {
        [$ok, $msg] = bq_reply((int)($_POST['qid'] ?? 0), $report_store_id, $_POST['reply'] ?? '');
        set_flash($ok ? 'success' : 'danger', $msg);
    }
    redirect('index.php?tab=mesaj');
}
$bq_unread = bq_unread_count($report_store_id);

// NadirKitap Senkronizasyon İsteği (Tek tıkla satılanları düşür & yeni kitapları çek)
// Önce son tam aktarımlara bakılır (NadirKitap sunucudan taramayı engelliyor); drop_unseen: görünmeyenler listesini onaylayarak düşür
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'drop_uncoded') {
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
        redirect('index.php#satilanlar');
    }
    $res = nk_drop_uncoded($report_store_id, array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))));
    set_flash(!empty($res['success']) ? 'success' : 'warning', $res['message']);
    redirect('index.php#satilanlar');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['sync_nk', 'drop_unseen'], true)) {
    if ($_POST['action'] === 'drop_unseen' && !hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
        redirect('index.php#satilanlar');
    }
    $shown_ids = $_POST['action'] === 'drop_unseen' ? array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))) : null;
    $res = nk_sold_sync($report_store_id, $_POST['action'] === 'drop_unseen', $shown_ids);
    if (!empty($res['success'])) {
        set_flash('success', $res['message']);
    } else {
        set_flash('warning', $res['message']);
    }
    redirect('index.php#satilanlar');
}

// NadirKitap Mağaza Kodu / Link Güncelleme
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_nk_url') {
    $new_input = trim(sanitize($_POST['nadirkitap_input'] ?? ''));
    $extracted_code = extract_nadirkitap_code($new_input);
    $new_url = (stripos($new_input, 'http') === 0) ? $new_input : ($extracted_code ? "https://www.nadirkitap.com/kitapara.php?satici={$extracted_code}" : '');
    db_query("UPDATE stores SET nadirkitap_code = ?, nadirkitap_url = ? WHERE id = ?", [
        $extracted_code ?: null,
        $new_url ?: null,
        $report_store_id
    ]);
    set_flash('success', 'NadirKitap mağaza bağlantınız güncellendi.');
    redirect('index.php');
}

$book_count      = (int)(db_fetch("SELECT COUNT(*) as cnt FROM books WHERE store_id = ? AND is_active = 1", [$report_store_id])['cnt'] ?? 0);

if ($tab === 'dukkan') {
    $unseen = nk_unseen_candidates($report_store_id);
    // Excel ile kodsuz eklenmiş kitap + NadirKitap kodlu kitap birlikte varsa mükerrer olabilir: kontrol bağlantısı gösterilir (ucuz sorgu)
    $dup_hint = db_fetch("SELECT id FROM books WHERE store_id = ? AND (nadirkitap_code IS NULL OR TRIM(nadirkitap_code) = '') LIMIT 1", [$report_store_id])
        && db_fetch("SELECT id FROM books WHERE store_id = ? AND nadirkitap_code IS NOT NULL AND TRIM(nadirkitap_code) <> '' LIMIT 1", [$report_store_id]);
    $stats = db_fetch("SELECT COUNT(*) as total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active, SUM(CASE WHEN is_active = 1 AND stock > 0 THEN stock ELSE 0 END) as units,
                              SUM(CASE WHEN is_active = 1 AND stock > 0 THEN price * stock ELSE 0 END) as stock_value
                       FROM books WHERE store_id = ?", [$report_store_id]);
    // Son 30 gün: ödemesi alınmış siparişlerdeki kendi kitapları
    $sales30 = db_fetch("SELECT COALESCE(SUM(oi.quantity), 0) as qty, COALESCE(SUM(oi.total), 0) as revenue, COALESCE(SUM(oi.commission_amount), 0) as commission
                         FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN books b ON b.id = oi.book_id
                         WHERE oi.store_id = ? AND o.status NOT IN ('İptal', 'Ödeme Bekliyor') AND o.created_at >= ?", [$report_store_id, gmdate('Y-m-d H:i:s', strtotime('-30 days'))]);

    $q = trim(sanitize($_GET['q'] ?? ''));
    $status = in_array($_GET['durum'] ?? '', ['aktif', 'pasif', 'tukendi', 'rafsiz'], true) ? $_GET['durum'] : '';
    $where = ["b.store_id = ?"];
    $params = [$report_store_id];
    if ($q !== '') {
        $where[] = "(b.title LIKE ? OR a.name LIKE ? OR b.isbn LIKE ? OR b.shelf_code LIKE ?)";
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    if ($status === 'aktif') $where[] = "b.is_active = 1 AND b.stock > 0";
    if ($status === 'pasif') $where[] = "b.is_active = 0";
    if ($status === 'tukendi') $where[] = "b.is_active = 1 AND b.stock <= 0";
    if ($status === 'rafsiz') $where[] = "b.is_active = 1 AND b.stock > 0 AND (b.shelf_code IS NULL OR TRIM(b.shelf_code) = '')";
    $no_shelf_count = (int)(db_fetch("SELECT COUNT(*) AS c FROM books WHERE store_id = ? AND is_active = 1 AND stock > 0 AND (shelf_code IS NULL OR TRIM(shelf_code) = '')", [$report_store_id])['c'] ?? 0);
    $wsql = implode(' AND ', $where);
    $per = 30;
    $total = (int)(db_fetch("SELECT COUNT(*) as cnt FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE {$wsql}", $params)['cnt'] ?? 0);
    $pages = max(1, (int)ceil($total / $per));
    $pg = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $my_books = db_fetch_all("SELECT b.*, a.name as author_name, c.name as category_name,
                                     (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.book_id = b.id AND o.status NOT IN ('İptal', 'Ödeme Bekliyor')) as sold
                              FROM books b LEFT JOIN authors a ON a.id = b.author_id LEFT JOIN categories c ON c.id = b.category_id
                              WHERE {$wsql} ORDER BY b.id DESC LIMIT {$per} OFFSET " . (($pg - 1) * $per), $params);
    $qs = function ($extra) use ($q, $status) {
        return 'index.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'durum' => $status], $extra), function ($v) { return $v !== '' && $v !== null && $v !== 1; }));
    };
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Satıcı Paneli | <?= e($store['name']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="icon" href="/favicon.ico?v=4" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=4"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=4">
</head>
<body class="bg-light">
    <nav class="bg-dark text-white py-2 mb-4 shadow">
        <div class="container-xl d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="bg-white rounded-3 p-1"><img src="../assets/images/logo_horizontal.png?v=4" alt="Kitapların Efendisi" style="height: 40px;"></span>
                <div>
                    <div class="fw-bold"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></div>
                    <small class="text-secondary">Satıcı Paneli • <?= $book_count ?> aktif kitap</small>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="../magaza.php?s=<?= urlencode($store['slug']) ?>" target="_blank" class="btn btn-outline-light btn-sm"><i class="bi bi-box-arrow-up-right me-1"></i>Vitrinim</a>
                <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-power me-1"></i>Çıkış</a>
            </div>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <?= $flash_html ?>
        <?php
        $my_campaigns = array_filter(campaigns_active(), function ($c) use ($report_store_id) {
            if ((int)($c['store_id'] ?? 0) === $report_store_id) return true; // kendi kampanyası (kuponlular campaigns_active'de görünmez)
            return in_array($c['scope_type'], ['all', 'store'], true) && campaign_matches($c, ['id' => 0, 'store_id' => $report_store_id, 'category_id' => 0, 'author_id' => 0, 'publisher_id' => 0]);
        });
        ?>
        <?php if ($bq_unread && $tab !== 'mesaj'): ?>
            <div class="alert alert-danger border rounded-4 fs-7 mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-chat-dots-fill me-1"></i> <b><?= (int)$bq_unread ?> müşteri sorusu</b> yanıtınızı bekliyor.</span>
                <a href="index.php?tab=mesaj" class="btn btn-sm btn-danger">Soruları yanıtla</a>
            </div>
        <?php endif; ?>
        <?php if ($my_campaigns): ?>
            <div class="alert alert-warning border rounded-4 fs-7 mb-4">
                <div class="fw-bold mb-1"><i class="bi bi-gift-fill me-1"></i> Dükkânınızda geçerli kampanyalar <a href="kampanya.php" class="ms-2 fw-normal">Kampanyalarımı yönet</a></div>
                <?php foreach ($my_campaigns as $c): ?>
                    <div>• <b><?= e($c['name']) ?></b><?= $c['description'] ? ' — ' . e($c['description']) : '' ?><?= $c['ends_at'] ? ' <span class="text-muted">(' . date('d.m.Y H:i', strtotime($c['ends_at'])) . ' tarihine kadar)</span>' : '' ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <ul class="nav nav-pills mb-4 bg-white p-2 rounded-4 shadow-sm border">
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'dukkan' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php"><i class="bi bi-shop me-1"></i> Dükkânım</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'siparis' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?tab=siparis"><i class="bi bi-box-seam me-1"></i> Siparişler<?= $to_ship ? ' <span class="badge bg-warning text-dark">' . $to_ship . '</span>' : '' ?></a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="kampanya.php"><i class="bi bi-gift me-1"></i> Kampanya & Kargo</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'gorsel' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?tab=gorsel"><i class="bi bi-images me-1"></i> Toplu Görsel</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'hakedis' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?tab=hakedis"><i class="bi bi-wallet2 me-1"></i> Hakedişlerim</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'rapor' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?tab=rapor"><i class="bi bi-graph-up-arrow me-1"></i> Ziyaret & Satış Raporu</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold <?= $tab === 'mesaj' ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?tab=mesaj"><i class="bi bi-chat-dots me-1"></i> Mesajlar<?= $bq_unread ? ' <span class="badge bg-warning text-dark">' . $bq_unread . '</span>' : '' ?></a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="yer-imi.php"><i class="bi bi-bookmark-star me-1"></i> Yer İmi Düğmesi</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="mukerrer.php"><i class="bi bi-files me-1"></i> Mükerrer Kitaplar</a></li>
        </ul>

        <?php if ($tab === 'rapor'): ?>
            <?php include __DIR__ . '/../admin/modules/reports.php'; ?>
        <?php elseif ($tab === 'siparis'):
            $sf = in_array($_GET['f'] ?? '', ['gonderilecek', 'gonderildi', 'bekleyen', 'iptal'], true) ? $_GET['f'] : '';
            $sorders = so_store_orders($report_store_id, $sf);
            $carriers = shipping_carriers(); ?>
            <div class="alert alert-light border rounded-4 fs-7">
                <i class="bi bi-info-circle me-1 text-danger"></i> Kitaplarınız satıldığında kargoyu siz gönderirsiniz. Ödemesi alınan siparişte alıcının adı, telefonu ve adresi burada görünür.
                Paketi kargoya verince firmayı ve takip numarasını girin; müşteriye otomatik e-posta gider.
                <?= trim((string)($store['email'] ?? '')) !== '' ? 'Yeni siparişler <b>' . e($store['email']) . '</b> adresine de bildirilir.' : '<span class="text-danger">Dükkânınızın e-posta adresi kayıtlı değil; yeni sipariş e-postası için Kitapların Efendisi\'ne bildirin.</span>' ?>
            </div>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php foreach (['' => 'Tümü', 'gonderilecek' => 'Gönderilecek' . ($to_ship ? " ({$to_ship})" : ''), 'gonderildi' => 'Gönderildi', 'bekleyen' => 'Ödeme Bekleniyor', 'iptal' => 'İptal'] as $fk => $fl): ?>
                    <a href="index.php?<?= http_build_query(array_filter(['tab' => 'siparis', 'f' => $fk])) ?>" class="btn btn-sm <?= $sf === $fk ? 'btn-danger' : 'btn-outline-secondary' ?>"><?= e($fl) ?></a>
                <?php endforeach; ?>
                <?php if ($to_ship):
                    $ship_ids = array_column(so_store_orders($report_store_id, 'gonderilecek'), 'id'); ?>
                    <a href="etiket.php?ids=<?= e(implode(',', array_map('intval', $ship_ids))) ?>" target="_blank" class="btn btn-sm btn-dark ms-auto"><i class="bi bi-tags-fill me-1"></i> Gönderileceklerin etiketlerini yazdır (<?= count($ship_ids) ?>)</a>
                <?php endif; ?>
            </div>
            <?php if (!$sorders): ?>
                <div class="card border-0 shadow-sm rounded-4 p-5 text-center text-muted">Bu listede sipariş yok.</div>
            <?php endif; ?>
            <?php foreach ($sorders as $so):
                $sitems = so_store_items($so['id'], $report_store_id);
                $paid = in_array($so['status'], so_paid_statuses(), true);
                $shipped = !empty($so['sh_shipped_at']);
                $single = so_order_is_single_store($so['id'], $report_store_id);
                $ssum = array_sum(array_map(function ($it) { return (float)$it['total']; }, $sitems));
                $scom = array_sum(array_map(function ($it) { return (float)$it['commission_amount']; }, $sitems)); ?>
                <div id="so<?= (int)$so['id'] ?>" class="card border-0 shadow-sm rounded-4 mb-3 <?= $so['status'] === 'Hazırlanıyor' && !$shipped ? 'border-start border-4 border-warning' : '' ?>">
                    <div class="card-header bg-white p-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <b><?= e($so['order_number']) ?></b>
                            <span class="text-muted fs-8 ms-2"><?= date('d.m.Y H:i', strtotime($so['created_at'])) ?></span>
                            <?php if (!$single): ?><span class="badge bg-light text-dark border ms-1 fs-8" title="Siparişte başka satıcıların kitapları da var; yalnızca sizinkileri gönderin">karma sipariş</span><?php endif; ?>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <?php if ($paid): ?><a href="etiket.php?id=<?= (int)$so['id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark py-0" title="Kargo adres etiketi"><i class="bi bi-tag-fill me-1"></i>Etiket</a><?php endif; ?>
                            <?php if ($so['status'] === 'İptal'): ?>
                                <span class="badge bg-danger">İptal edildi — göndermeyin</span>
                            <?php elseif ($so['status'] === 'Ödeme Bekliyor'): ?>
                                <span class="badge bg-info text-dark">Ödeme bekleniyor — henüz göndermeyin</span>
                            <?php elseif ($shipped): ?>
                                <span class="badge bg-success">Kargolandı</span>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark">Kargolanacak</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body p-3">
                        <div class="row g-3">
                            <div class="col-lg-7">
                                <?php foreach ($sitems as $it): ?>
                                    <div class="d-flex gap-2 align-items-center py-1 border-bottom fs-7">
                                        <?php if (!empty($it['cover_image'])): $cu = cover_url($it['cover_image']); $cu = preg_match('#^https?://#i', $cu) ? $cu : '../' . $cu; ?><img src="<?= e($cu) ?>" alt="<?= e($it['title'] ?? '') ?>" style="width:36px;height:50px;object-fit:cover;cursor:zoom-in" class="rounded border sp-zoom" loading="lazy" title="Büyütmek için tıklayın"><?php endif; ?>
                                        <div class="flex-grow-1">
                                            <div class="fw-semibold"><?= e($it['title'] ?: 'Kitap #' . $it['book_id']) ?> <span class="text-muted">× <?= (int)$it['quantity'] ?></span></div>
                                            <div class="fs-8 text-muted">
                                                <?php if (trim((string)$it['shelf_code']) !== ''): ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis border">Raf: <?= e($it['shelf_code']) ?></span>
                                                <?php else: ?>
                                                    <form method="POST" class="d-inline-flex align-items-center gap-1 my-1" title="Bu kitabın raf kodu sitede kayıtlı değil; yazın, etikette ve sonraki siparişlerde görünsün">
                                                        <input type="hidden" name="action" value="shelf">
                                                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                                        <input type="hidden" name="book_id" value="<?= (int)$it['book_id'] ?>">
                                                        <input type="hidden" name="back" value="<?= e((string)($_SERVER['QUERY_STRING'] ?? '')) ?>">
                                                        <input type="hidden" name="anchor" value="so<?= (int)$so['id'] ?>">
                                                        <span class="badge bg-light text-secondary border">Raf kodu yok</span>
                                                        <input type="text" name="shelf" maxlength="50" required class="form-control form-control-sm py-0" style="width: 110px; height: 24px; font-size: .75rem;" placeholder="Raf kodu yaz" aria-label="Raf kodu">
                                                        <button class="btn btn-sm btn-dark py-0 px-2" style="height: 24px; font-size: .72rem;">Kaydet</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?= !empty($it['isbn']) ? 'ISBN ' . e($it['isbn']) . ' ' : '' ?><?= preg_match('/^\d+$/', (string)($it['nadirkitap_code'] ?? '')) ? '· <a href="https://www.nadirkitap.com/banaozel_kitapekle.php?islem=kitapekleme&amp;kid=' . e($it['nadirkitap_code']) . '" target="_blank" rel="noopener" class="text-muted" title="NadirKitap\'taki kaydını aç (raf kodu orada)">NK ' . e($it['nadirkitap_code']) . ' <i class="bi bi-box-arrow-up-right"></i></a>' : (!empty($it['nadirkitap_code']) ? '· NK ' . e($it['nadirkitap_code']) : '') ?>
                                            </div>
                                        </div>
                                        <div class="fw-semibold text-nowrap"><?= format_price($it['total']) ?></div>
                                    </div>
                                <?php endforeach; ?>
                                <div class="d-flex justify-content-between fs-8 text-muted pt-2">
                                    <span>Kitaplarınızın tutarı</span><span><b class="text-dark"><?= format_price($ssum) ?></b><?= $scom > 0 ? ' · komisyon ' . format_price($scom) . ' · size kalan <b class="text-success">' . format_price($ssum - $scom) . '</b>' : '' ?></span>
                                </div>
                                <?php $ship_amt = (float)$so['shipping_amount']; $cust_carrier = shipping_carriers()[$so['shipping_carrier'] ?? '']['name'] ?? ''; ?>
                                <div class="d-flex justify-content-between fs-8 text-muted pt-1">
                                    <span>Müşterinin ödediği kargo ücreti<?= $cust_carrier !== '' ? ' (' . e($cust_carrier) . ')' : '' ?><?= !$single ? ' <span class="text-secondary">— siparişin tamamı için</span>' : '' ?></span>
                                    <b class="text-dark"><?= $ship_amt > 0 ? format_price($ship_amt) : 'Ücretsiz kargo' ?></b>
                                </div>
                                <?php if ((float)($so['points_discount'] ?? 0) > 0): ?>
                                    <div class="d-flex justify-content-between fs-8 text-muted pt-1"><span>Müşteri puan indirimi kullandı (Kitapların Efendisi karşılar, hakedişinizi etkilemez)</span><b class="text-dark">-<?= format_price($so['points_discount']) ?></b></div>
                                <?php endif; ?>
                                <?php if ($single): ?>
                                    <div class="d-flex justify-content-between fs-8 text-muted pt-1"><span>Müşterinin ödediği toplam</span><b class="text-dark"><?= format_price($so['total_amount']) ?></b></div>
                                <?php endif; ?>
                            </div>
                            <div class="col-lg-5">
                                <?php if ($paid): ?>
                                    <div class="p-3 bg-light rounded-3 fs-7 mb-2">
                                        <div class="fw-semibold mb-1"><i class="bi bi-geo-alt me-1"></i> Alıcı</div>
                                        <div class="fw-semibold"><?= e($so['customer_name'] ?? '—') ?></div>
                                        <?php if (!empty($so['customer_phone'])): ?><div><a href="tel:<?= e(preg_replace('/[^\d+]/', '', $so['customer_phone'])) ?>"><?= e($so['customer_phone']) ?></a></div><?php endif; ?>
                                        <div style="white-space: pre-line;"><?= e($so['shipping_address'] ?: '—') ?></div>
                                    </div>
                                    <form method="POST" class="row g-2 align-items-end">
                                        <input type="hidden" name="action" value="ship">
                                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                        <input type="hidden" name="order_id" value="<?= (int)$so['id'] ?>">
                                        <input type="hidden" name="f" value="<?= e($sf) ?>">
                                        <div class="col-sm-5">
                                            <label class="form-label fs-8 mb-1">Kargo firması</label>
                                            <select name="carrier" class="form-select form-select-sm" required>
                                                <option value="">Seçin</option>
                                                <?php foreach ($carriers as $ck => $cv): ?>
                                                    <option value="<?= e($ck) ?>" <?= (($so['sh_carrier'] ?? '') !== '' ? $so['sh_carrier'] : ($so['shipping_carrier'] ?? '')) === $ck ? 'selected' : '' ?>><?= e($cv['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-sm-7">
                                            <label class="form-label fs-8 mb-1">Takip numarası</label>
                                            <div class="input-group input-group-sm">
                                                <input type="text" name="tracking_number" class="form-control font-monospace" maxlength="100" required value="<?= e($so['sh_tracking'] ?? '') ?>">
                                                <button class="btn btn-danger fw-semibold"><?= $shipped ? 'Güncelle' : 'Kargolandı' ?></button>
                                            </div>
                                        </div>
                                        <?php if ($shipped): ?><div class="col-12 fs-8 text-success"><i class="bi bi-check-circle me-1"></i><?= date('d.m.Y H:i', strtotime($so['sh_shipped_at'])) ?> tarihinde kargolandı olarak girildi.</div><?php endif; ?>
                                    </form>
                                <?php elseif ($so['status'] === 'Ödeme Bekliyor'): ?>
                                    <div class="text-muted fs-7">Müşteri havale/EFT ödemesini yapınca alıcı bilgileri burada görünür ve size e-posta gelir.</div>
                                <?php else: ?>
                                    <div class="text-muted fs-7">Bu sipariş iptal edildi; kitap stoğunuza geri eklendi.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php elseif ($tab === 'gorsel'):
            $bimg_seller_store = $report_store_id; ?>
            <div class="bg-white rounded-4 shadow-sm p-4">
                <?php include __DIR__ . '/../admin/modules/bulkimages.php'; ?>
            </div>
        <?php elseif ($tab === 'hakedis'):
            $psum = po_summary($report_store_id);
            $phist = po_history($report_store_id, 50); ?>
            <div class="alert alert-light border rounded-4 fs-7">
                <i class="bi bi-info-circle me-1 text-danger"></i> Müşteri ödemeyi Kitapların Efendisi'ne yapar; payınız <b>her <?= e(po_weekday_name()) ?></b> hesabınıza havale edilir.
                Hakediş = kitap satış tutarı − komisyon + kargo payı (kargoyu siz gönderdiğiniz için müşterinin sizin paketiniz için ödediği kargo ücreti size geçer; ücretsiz kargo verdiğiniz pakette kargo payı 0'dır).
                Sipariş kargolandıktan <?= PAYOUT_HOLD_DAYS ?> gün sonra (cayma/iade süresi) ödemeye açılır.
                <div class="mt-1">Ödeme hesabı: <?= trim((string)($store['iban'] ?? '')) !== '' ? '<b class="font-monospace">' . e(po_format_iban($store['iban'])) . '</b>' : '<span class="text-danger">IBAN kayıtlı değil — Kitapların Efendisi\'ne bildirin.</span>' ?></div>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-md-4"><div class="bg-white rounded-4 shadow-sm p-3 h-100"><div class="text-muted fs-8 fw-semibold">SONRAKİ ÖDEMEDE (<?= date('d.m.Y', strtotime(po_next_payday())) ?>)</div><div class="fs-4 fw-bold text-success"><?= format_price(max(0, $psum['ready'])) ?></div><div class="fs-8 text-muted">vadesi dolmuş hakediş<?= $psum['ready'] < 0 ? ' — iade nedeniyle ' . format_price(-$psum['ready']) . ' sonraki satışlardan düşülecek' : '' ?></div></div></div>
                <div class="col-md-4"><div class="bg-white rounded-4 shadow-sm p-3 h-100"><div class="text-muted fs-8 fw-semibold">VADESİ BEKLENEN</div><div class="fs-4 fw-bold"><?= format_price($psum['pending']) ?></div><div class="fs-8 text-muted">kargolanınca + <?= PAYOUT_HOLD_DAYS ?> gün</div></div></div>
                <div class="col-md-4"><div class="bg-white rounded-4 shadow-sm p-3 h-100"><div class="text-muted fs-8 fw-semibold">TOPLAM ÖDENEN</div><div class="fs-4 fw-bold"><?= format_price($psum['paid']) ?></div><div class="fs-8 text-muted"><?= count($phist) ?> ödeme</div></div></div>
            </div>
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white p-3 fw-bold">Siparişlere göre hakediş</div>
                <?php if (!$psum['rows']): ?>
                    <div class="p-5 text-center text-muted">Henüz ödemesi alınmış satışınız yok.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0 fs-7">
                            <thead class="table-light"><tr><th class="ps-3">Sipariş</th><th class="text-end">Kitap</th><th class="text-end">Komisyon</th><th class="text-end">Kargo payı</th><th class="text-end">Hakediş</th><th class="pe-3">Durum</th></tr></thead>
                            <tbody>
                            <?php foreach ($psum['rows'] as $r): ?>
                                <tr>
                                    <td class="ps-3"><span class="font-monospace"><?= e($r['order_number']) ?></span><div class="text-muted fs-8"><?= date('d.m.Y', strtotime($r['created_at'])) ?> · <?= e($r['status']) ?></div></td>
                                    <td class="text-end"><?= format_price($r['items_total']) ?></td>
                                    <td class="text-end"><?= po_money(-$r['commission']) ?></td>
                                    <td class="text-end"><?= format_price($r['shipping']) ?></td>
                                    <td class="text-end fw-bold"><?= format_price($r['due']) ?></td>
                                    <td class="pe-3"><span class="badge <?= $r['state'] === 'Ödendi' ? 'bg-success' : ($r['ready'] ? ($r['delta'] < 0 ? 'bg-warning text-dark' : 'bg-primary') : 'bg-light text-dark border') ?>"><?= e($r['state'] === 'Ödemeye hazır' ? 'Sonraki ödemede' : $r['state']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white p-3 fw-bold">Ödeme geçmişi</div>
                <?php if (!$phist): ?>
                    <div class="p-4 text-center text-muted fs-7">Henüz ödeme yapılmadı.</div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($phist as $h): ?>
                            <details class="list-group-item p-3">
                                <summary class="d-flex justify-content-between flex-wrap gap-2" style="cursor: pointer;">
                                    <span><b><?= date('d.m.Y', strtotime($h['paid_at'])) ?></b> <span class="text-muted fs-8"><?= e(po_format_iban($h['iban'])) ?><?= $h['reference'] ? ' · ' . e($h['reference']) : '' ?></span></span>
                                    <b class="text-success"><?= format_price($h['amount']) ?></b>
                                </summary>
                                <table class="table table-sm fs-8 mt-2 mb-0">
                                    <thead><tr><th>Sipariş</th><th class="text-end">Kitap</th><th class="text-end">Komisyon</th><th class="text-end">Kargo</th><th class="text-end">Net</th></tr></thead>
                                    <tbody>
                                    <?php foreach (po_lines($h['id']) as $l): ?>
                                        <tr><td class="font-monospace"><?= e($l['order_number'] ?: '#' . $l['order_id']) ?></td><td class="text-end"><?= po_money($l['items_total']) ?></td><td class="text-end"><?= po_money(-$l['commission']) ?></td><td class="text-end"><?= po_money($l['shipping']) ?></td><td class="text-end fw-bold"><?= po_money($l['net']) ?></td></tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </details>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php elseif ($tab === 'mesaj'): ?>
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white p-3"><b>Müşteri Soruları</b> <span class="text-muted fs-8">— kitap sayfalarındaki “Satıcıya soru sor” ile gelir. Yanıtınız müşteriye e-postayla gider; müşterinin e-posta adresi gizlidir.</span>
                    <div class="fs-8 mt-1"><?= trim((string)($store['email'] ?? '')) !== '' ? '<i class="bi bi-envelope-check text-success me-1"></i>Yeni sorular <b>' . e($store['email']) . '</b> adresine de bildirilir.' : '<span class="text-danger"><i class="bi bi-envelope-exclamation me-1"></i>Dükkânınızın e-posta adresi kayıtlı değil; yeni sorular e-postayla bildirilemez. Kitapların Efendisi\'ne bildirin.</span>' ?></div></div>
                <?php $bq_rows = bq_list($report_store_id); bq_mark_seller_read($report_store_id); // listede "Yeni" görünür, sonra okundu sayılır ?>
                <?= bq_list_html($bq_rows, 'index.php?tab=mesaj', $store_token) ?>
            </div>
        <?php else: ?>
            <?php if (!empty($dup_hint)): ?>
                <div class="alert alert-warning rounded-4 fs-7 d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div><i class="bi bi-files me-1"></i><b>Mükerrer kitap olabilir.</b> Excel ile eklediğiniz kitaplar yer imi / aktarım uygulamasıyla ikinci kez eklenmiş olabilir. Kontrol edip tek tıkla birleştirebilirsiniz.</div>
                    <a href="mukerrer.php" class="btn btn-sm btn-dark"><i class="bi bi-intersect me-1"></i>Mükerrerleri kontrol et</a>
                </div>
            <?php endif; ?>
            <!-- KURULUMSUZ AKTARIM: yer imi düğmesi (önerilen); masaüstü uygulaması aşağıda kalır -->
            <div class="bg-white rounded-4 shadow-sm border border-danger-subtle p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="fs-7">
                    <b><i class="bi bi-bookmark-star text-danger me-1"></i>Kurulumsuz aktarım: kitapaktar yer imi düğmesi <span class="badge bg-success fs-8">Önerilen</span></b>
                    <div class="text-muted fs-8">Program kurmadan, NadirKitap sayfasında tek tıkla: satılanları düşür, yeni kitapları aktar, tüm mağazayı eşitle.</div>
                </div>
                <a href="yer-imi.php" class="btn btn-danger btn-sm fw-semibold"><i class="bi bi-bookmark-plus me-1"></i> Yer imi düğmesini kur</a>
            </div>

            <!-- NADİRKİTAP ARAÇLARI: sekmeler kapalı başlar; sahaf gerektiğinde açar (adres #aktarim / #satilanlar ile açık gelir) -->
            <div class="bg-white rounded-4 shadow-sm border p-2 mb-4 d-flex flex-wrap align-items-center gap-2" id="nkTools">
                <span class="text-muted fs-8 fw-semibold px-2"><i class="bi bi-tools me-1"></i>NadirKitap araçları:</span>
                <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold nk-tab" data-target="aktarim" aria-expanded="false" aria-controls="nk-aktarim"><i class="bi bi-pc-display me-1"></i> Aktarım Uygulaması</button>
                <a href="yer-imi.php" class="btn btn-sm btn-outline-danger fw-semibold"><i class="bi bi-bookmark-star me-1"></i> Yer İmi Düğmesi</a>
                <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold nk-tab" data-target="satilanlar" aria-expanded="false" aria-controls="nk-satilanlar"><i class="bi bi-lightning-charge me-1"></i> Satılanları Düşür<?= $unseen['candidates'] ? ' <span class="badge bg-danger ms-1" title="NadirKitap\'ta görünmeyen kitaplar">' . count($unseen['candidates']) . '</span>' : '' ?></button>
            </div>

            <!-- AKTARIM UYGULAMASI: indirme ve giriş bilgileri -->
            <?php
            // Tek indirme: sunucu kurulurken hazırlanan güncel tam paket (Dockerfile app-bundle → tools/kitapaktar-yama/paketle.sh).
            // Yoksa eski düzen: GitHub'daki 1.4.2 paketi + güncelleme dosyası.
            $app_bundle = is_file(__DIR__ . '/../downloads/kitapaktar-guncel.zip');
            $app_ver = $app_bundle ? trim((string)@file_get_contents(__DIR__ . '/../downloads/kitapaktar-guncel.txt')) : '';
            $app_url = $app_bundle ? '/downloads/kitapaktar-guncel.zip?v=' . rawurlencode($app_ver)
                : (trim(setting('nk_app_download_url', '')) ?: 'https://github.com/yenicerikitapevi/kitapaktar-dagitim/releases/download/kitapekapp-v1.4.2/kitapekapp-1.4.2-dagitim.zip'); // kod deposu gizli olsa da açık dağıtım deposu
            $app_size = $app_bundle ? round(filesize(__DIR__ . '/../downloads/kitapaktar-guncel.zip') / 1048576) . ' MB' : '370 MB';
            // Tam paket yoksa en yeni güncelleme dosyası (downloads/kitapaktar-<sürüm>-guncelleme.zip)
            $app_upd_ver = '';
            foreach (glob(__DIR__ . '/../downloads/kitapaktar-*-guncelleme.zip') ?: [] as $f) {
                if (preg_match('/^kitapaktar-(.+)-guncelleme\.zip$/', basename($f), $vm) && ($app_upd_ver === '' || version_compare($vm[1], $app_upd_ver, '>'))) $app_upd_ver = $vm[1];
            }
            $app_upd_url = $app_upd_ver !== '' ? '/downloads/kitapaktar-' . rawurlencode($app_upd_ver) . '-guncelleme.zip' : '';
            // "Satılanları Kontrol Et" düğmeli sürüm indirilebiliyor mu (yoksa yönlendirme Excel yolunu öne çıkarır)
            $sold_app_ready = version_compare($app_bundle ? $app_ver : $app_upd_ver, NK_SOLD_APP_VERSION, '>=');
            ?>
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white nk-panel" id="nk-aktarim" hidden>
                <div class="card-body p-4 d-flex justify-content-between align-items-center flex-wrap gap-3">
                    <div style="max-width: 760px;">
                        <h6 class="fw-bold text-dark mb-1"><i class="bi bi-pc-display text-danger me-1"></i> Aktarım Uygulaması (kitapaktar)</h6>
                        <p class="text-muted fs-7 mb-2">NadirKitap'taki kitaplarınızı bilgisayarınızdan dükkânınıza aktarır ve günceller. Windows bilgisayarda çalışır; Google Chrome kurulu olmalıdır.</p>
                        <ol class="fs-7 mb-0 ps-3">
                            <?php if ($app_bundle): ?>
                            <li>Uygulamayı indirin. Zip dosyasına <b>sağ tıklayıp "Tümünü ayıkla"</b> deyin ve bir klasöre (ör. Masaüstü) çıkarın; çıkan klasörün içindeki <b>kitapaktar<?= $app_ver !== '' ? '-' . e($app_ver) : '' ?></b> klasöründe <b>kitapaktar.exe</b> dosyasına çift tıklayın. Kolay açmak için kitapaktar.exe'ye sağ tıklayıp <b>Gönder → Masaüstü (kısayol oluştur)</b> deyin.
                                <div class="text-danger fs-8 mt-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Uygulamayı zip'in içinden çift tıklayarak açmayın ve <b>kitapaktar.exe</b> dosyasının adını değiştirmeyin; ikisi de "Error opening … kitapaktar.cfg" hatası verir.</div></li>
                            <?php elseif ($app_upd_url === ''): ?>
                            <li>Uygulamayı (1.4.2 paketi) indirin. Zip dosyasına <b>sağ tıklayıp "Tümünü ayıkla"</b> deyin ve bir klasöre (ör. Masaüstü) çıkarın; çıkan <b>kitapekapp-1.4.2</b> klasöründe <b>kitapekapp.exe</b> dosyasına çift tıklayın.
                                <div class="text-danger fs-8 mt-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Uygulamayı zip'in içinden çift tıklayarak açmayın; açarsanız "Error opening … .cfg" hatası verir.</div></li>
                            <?php else: ?>
                            <li>Uygulamayı (1.4.2 paketi) indirin. Zip dosyasına <b>sağ tıklayıp "Tümünü ayıkla"</b> deyin ve bir klasöre (ör. Masaüstü) çıkarın. Sonra <a href="<?= e($app_upd_url) ?>">güncelleme dosyasını</a> da indirip ayıklayın; içindeki her şeyi (<b>app</b> klasörü dahil) uygulama klasörüne kopyalayıp "dosyaları değiştir" deyin. Son olarak uygulama klasöründeki <b>kitapekapp.exe</b> dosyasının adını <b>kitapaktar.exe</b> yapın ve onunla açın.
                                <div class="text-danger fs-8 mt-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Uygulamayı zip'in içinden çift tıklayarak açmayın; açarsanız "Error opening … .cfg" hatası verir.</div></li>
                            <?php endif; ?>
                            <li>Giriş bilgileri: <b>Kullanıcı adı</b> <code><?= e($store['username']) ?></code> • <b>Şifre</b> bu panelin şifresi • <b>Kitapların çekileceği adres</b> (NadirKitap mağaza adresiniz ya da kodunuz) <code><?= e($store['nadirkitap_code'] ?: '—') ?></code></li>
                            <li>Açılan Chrome penceresinde NadirKitap güvenlik doğrulaması çıkarsa siz tamamlayın, aktarım kendiliğinden devam eder. Bilgisayarınızda Google Chrome yoksa uygulamayı klasördeki <b>kitapaktar-chromium.bat</b> ile açın (ilk kullanımda kendi tarayıcısını, yaklaşık 150 MB, indirir).</li>
                            <li><b>Eski sürüm (kitapekapp) kuruluysa:</b> uygulamayı kapatın, eski kitapekapp klasöründeki <b>yedek</b> klasörünü (aktarım yedekleriniz) yeni <b>kitapaktar.exe</b> dosyasının bulunduğu klasöre taşıyın, sonra eski klasörü silin (güncelleme dosyasını eski klasörün içine kopyaladıysanız o klasörü silmeyin; yedek zaten yerindedir). Kaydettiğiniz giriş bilgileri yeni sürümde kendiliğinden gelir. Masaüstündeki ya da görev çubuğundaki eski kısayol artık açılmaz; silip kitapaktar.exe için yenisini oluşturun.</li>
                            <li><?= $app_bundle ? '<b>Sürüm ' . e($app_ver) . ':</b>' : ($app_upd_ver !== '' ? '<b>' . e($app_upd_ver) . ' güncellemesi:</b>' : '') ?> uygulamanın adı <b>kitapaktar</b> oldu (eski adı kitapekapp)<?= $app_bundle ? ' ve indirme 370 MB\'tan yaklaşık ' . e($app_size) . '\'a indi' : '' ?>. Kitap sayısında <b>500</b> ve <b>Sınırsız</b> (mağazadaki tüm kitaplar) seçenekleri var; görsellerdeki filigran temizlenir (eski ilanlardaki büyük NADIRKITAP logosu dahil). NadirKitap engellemesin diye saatte en fazla 1000 kitap aktarılır: sınır dolunca uygulama bekler, saat dolunca kaldığı yerden kendiliğinden devam eder (bu sırada uygulamayı kapatmayın). Taranan her sayfa ekrana yazılır; NadirKitap geçici olarak yanıt vermezse uygulama bekleyip yeniden dener, aktarım durmaz.
                                <?php if ($app_bundle): ?>Ayrı güncelleme dosyası gerekmez.<?php endif; ?></li>
                        </ol>
                    </div>
                    <div class="text-center">
                        <?php if ($app_url !== ''): ?>
                            <a href="<?= e($app_url) ?>" class="btn btn-dark fw-semibold px-4 py-2 rounded-3"<?= $app_bundle ? ' download' : ' target="_blank" rel="noopener"' ?>><i class="bi bi-download me-1"></i> Aktarım uygulamasını indir</a>
                            <div class="text-muted fs-8 mt-1">Windows • <?= $app_bundle ? 'kitapaktar ' . e($app_ver) . ' • ' : '' ?>yaklaşık <?= e($app_size) ?></div>
                            <?php if (!$app_bundle && $app_upd_url !== ''): ?>
                                <a href="<?= e($app_upd_url) ?>" class="btn btn-outline-dark btn-sm fw-semibold mt-2 rounded-3"><i class="bi bi-arrow-up-circle me-1"></i> <?= e($app_upd_ver) ?> güncellemesi</a>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="text-muted fs-7">İndirme bağlantısı henüz eklenmedi;<br>site yöneticisinden isteyin.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- NADİRKİTAP SENKRONİZASYON VE SATILANLARI DÜŞÜRME KARTI -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white overflow-hidden border-start border-danger border-4 nk-panel" id="nk-satilanlar" hidden>
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div style="max-width: 720px;">
                            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                                <span class="badge bg-danger text-white rounded-pill px-3 py-1 fs-8"><i class="bi bi-arrow-repeat me-1"></i>NadirKitap Senkronizasyonu</span>
                                <?php if (!empty($store['nadirkitap_code'])): ?>
                                    <span class="badge bg-light text-dark border rounded-pill px-2 py-1 fs-8">NK Mağaza No: <?= e($store['nadirkitap_code']) ?></span>
                                <?php endif; ?>
                            </div>
                            <h6 class="fw-bold text-dark mb-1">Satılan Kitapları Düşürme</h6>
                            <p class="text-muted fs-7 mb-2">
                                NadirKitap sunucumuzdan gelen taramayı engellediği için satılanlar <b>aktarım uygulamasıyla</b> tespit edilir.
                                Uygulamadaki <b>"<?= e(NK_SOLD_APP_BUTTON) ?>"</b> düğmesi yalnızca NadirKitap liste sayfalarınızı (Kitap & Dergi, Sanat & Koleksiyon) tarar; kitap aktarmaz, fotoğraf indirmez.
                                Tarama bitince NadirKitap'ta görünmeyen kitaplar aşağıda listelenir. Tarama sırasında yapılan satışlar sayfaları kaydırabildiği için liste <b>sizin onayınızla</b> kaldırılır.
                                <span class="fs-8">(Eski yöntem de çalışır: "Tüm Ürünler" ve "Sınırsız" seçili bir aktarım; son <?= NK_RUN_WINDOW_HOURS ?> saatteki taramalar birlikte sayılır.)</span>
                            </p>
                            <?php if (!empty($unseen['too_many'])): ?>
                                <!-- Tarama bitti ama kitapların çok büyük kısmı görünmüyor (yanlış mağaza kodu vb.): yeniden tarama yetmeyebilir -->
                                <div class="alert alert-warning fs-7 py-2 px-3 mb-2" id="nkSoldTooMany">
                                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Tarama bitti ama NadirKitap'ta görünmeyen kitap sayısı çok fazla; güvenlik için satılanlar belirlenmedi.</div>
                                    <div>Uygulamadaki <b>Kitapların Çekileceği Adres</b> alanına girilen NadirKitap mağazasının bu dükkânınkiyle (<b><?= e($store['nadirkitap_code'] ?: '—') ?></b>) aynı olduğunu kontrol edin. Doğruysa ve sorun sürerse yöneticiye bildirin ya da <a href="satilan_excel.php" class="fw-semibold">Excel ile satılanları düşür</a> yolunu deneyin.</div>
                                </div>
                            <?php elseif (!$unseen['complete']): ?>
                                <!-- Uygulama taraması yok ya da eksik: adım adım yol -->
                                <div class="alert alert-info fs-7 py-2 px-3 mb-2" id="nkSoldGuide">
                                    <div class="fw-semibold mb-1"><i class="bi bi-signpost-2 me-1"></i><?= $unseen['runs'] ? 'Tarama tamamlanmamış. Satılanları bulmak için:' : 'Satılanları bulmak için:' ?></div>
                                    <?php if (!$sold_app_ready): ?>
                                        <div class="mb-1">"<?= e(NK_SOLD_APP_BUTTON) ?>" düğmeli uygulama sürümü (<?= e(NK_SOLD_APP_VERSION) ?>) henüz indirilebilir değil. Şimdilik <a href="satilan_excel.php" class="fw-semibold">Excel ile satılanları düşür</a> yolunu kullanın; yeni sürüm gelince aşağıdaki adımlar geçerli olur.</div>
                                    <?php endif; ?>
                                    <ol class="mb-1 ps-3">
                                        <li>Aktarım uygulamasını (<b><?= e(NK_SOLD_APP_VERSION) ?></b> ya da sonrası) açın.<?php if ($sold_app_ready): ?> Eski sürümünüz varsa <a href="#aktarim" class="fw-semibold">yeni sürümü indirin</a>.<?php endif; ?></li>
                                        <li><b>"<?= e(NK_SOLD_APP_BUTTON) ?>"</b> düğmesine basın ve tarama bitene kadar uygulamayı kapatmayın.</li>
                                        <li>Bitince bu sayfayı yenileyin: satılmış görünen kitaplar burada listelenir, kontrol edip onaylayınca satıştan kalkar.</li>
                                    </ol>
                                    <div class="fs-8 text-muted">Uygulamayı kullanamıyorsanız: <a href="satilan_excel.php" class="fw-semibold">Excel ile satılanları düşür</a> (NadirKitap'tan indirdiğiniz güncel ürün listesiyle).</div>
                                </div>
                            <?php endif; ?>
                            <?php if ($unseen['runs']): // tarama hiç yoksa not yukarıdaki adımlarla aynı şeyi söyler ?>
                                <div class="fs-7 <?= $unseen['complete'] ? 'text-success' : 'text-secondary' ?>"><i class="bi bi-info-circle me-1"></i><?= e($unseen['note']) ?></div>
                            <?php endif; ?>
                            <?php if ($unseen['candidates']): ?>
                                <details class="fs-7 mt-2">
                                    <summary class="fw-semibold text-danger">NadirKitap'ta görünmeyen <?= count($unseen['candidates']) ?> kitap (satılmış olabilir)</summary>
                                    <ul class="mb-0 mt-1" style="max-height: 220px; overflow: auto;">
                                        <?php foreach ($unseen['candidates'] as $cb): ?>
                                            <li><?= e($cb['title']) ?> <span class="text-muted">— NK #<?= e($cb['nadirkitap_code']) ?>, <?= format_price($cb['price']) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details>
                            <?php endif; ?>
                            <?php if (!empty($unseen['uncoded'])): ?>
                                <!-- Kodsuz (ör. Excel'le eklenmiş) ve NadirKitap'ta karşılığı bulunmayan kitaplar: satıcı seçerek kaldırır -->
                                <details class="fs-7 mt-2" id="nkUncoded">
                                    <summary class="fw-semibold text-warning-emphasis">NadirKitap kodu olmayan, NadirKitap'ta karşılığı bulunmayan <?= count($unseen['uncoded']) ?> kitap</summary>
                                    <div class="text-muted fs-8 mt-1">Bunlar NadirKitap'ta satılmış ya da kaldırılmış olabilir; ama yalnızca sitede sattığınız kitaplar da olabilir. Kaldırılacakları seçin (silinmez, satıştan kalkar).</div>
                                    <form method="POST" action="" class="mt-1" onsubmit="var ids=[].map.call(this.querySelectorAll('input.nk-uc:checked'),function(c){return c.value;}); if(!ids.length){alert('Kitap seçmediniz.');return false;} this.ids.value=ids.join(','); return confirm(ids.length+' kitap satıştan kaldırılsın mı?');">
                                        <input type="hidden" name="action" value="drop_uncoded">
                                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                        <input type="hidden" name="ids" value="">
                                        <label class="d-block fw-semibold mb-1"><input type="checkbox" class="form-check-input me-1" onchange="var f=this.form;[].forEach.call(f.querySelectorAll('input.nk-uc'),function(c){c.checked=this.checked;},this);"> Tümünü seç</label>
                                        <div style="max-height: 260px; overflow: auto;">
                                            <?php foreach ($unseen['uncoded'] as $ub): ?>
                                                <label class="d-block"><input type="checkbox" class="form-check-input me-1 nk-uc" value="<?= (int)$ub['id'] ?>"> <?= e($ub['title']) ?> <span class="text-muted">— <?= format_price($ub['price']) ?><?= !empty($ub['shelf_code']) ? ', raf ' . e($ub['shelf_code']) : '' ?></span></label>
                                            <?php endforeach; ?>
                                        </div>
                                        <button type="submit" class="btn btn-outline-warning btn-sm mt-2"><i class="bi bi-check2-square me-1"></i> Seçilenleri satıştan kaldır</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <?php if (!empty($store['last_sync_at'])): ?>
                                <small class="text-secondary d-block mt-2 fs-8">
                                    <i class="bi bi-clock-history text-danger me-1"></i>Son Eşitleme: <b><?= date('d.m.Y H:i', strtotime($store['last_sync_at'])) ?></b>
                                    <?= !empty($store['last_sync_result']) ? ' — ' . e($store['last_sync_result']) : '' ?>
                                </small>
                            <?php endif; ?>
                        </div>
                        <div>
                            <form method="POST" action="" onsubmit="var btn=this.querySelector('button'); btn.disabled=true; btn.innerHTML='<span class=\'spinner-border spinner-border-sm me-1\'></span> Kontrol ediliyor...';">
                                <input type="hidden" name="action" value="sync_nk">
                                <button type="submit" class="btn btn-danger font-semibold px-4 py-2 rounded-3 shadow">
                                    <i class="bi bi-lightning-charge-fill me-1"></i> Satılanları Düşür
                                </button>
                            </form>
                            <div class="text-muted fs-8 mt-1" style="max-width: 240px;">Uygulamanın son taramasına göre satılanları kontrol eder.</div>
                            <a href="satilan_excel.php" class="btn btn-outline-success btn-sm w-100 mt-2"><i class="bi bi-file-earmark-spreadsheet me-1"></i> Excel ile satılanları düşür</a>
                            <?php if ($unseen['candidates'] && $unseen['complete'] && !$unseen['safe']): ?>
                                <form method="POST" action="" class="mt-2" onsubmit="return confirm('NadirKitap\'ta görünmeyen <?= count($unseen['candidates']) ?> kitap satıştan kaldırılsın mı? Listeyi kontrol ettiğinizden emin olun.');">
                                    <input type="hidden" name="action" value="drop_unseen">
                                    <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                    <input type="hidden" name="ids" value="<?= e(implode(',', array_map('intval', array_column($unseen['candidates'], 'id')))) ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm w-100"><i class="bi bi-check2-square me-1"></i> Listeyi kontrol ettim, <?= count($unseen['candidates']) ?> kitabı kaldır</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <script>
            (function () {
                var tabs = document.querySelectorAll('#nkTools .nk-tab');
                function show(name) {
                    tabs.forEach(function (t) {
                        var on = t.dataset.target === name, panel = document.getElementById('nk-' + t.dataset.target);
                        panel.hidden = !on;
                        t.setAttribute('aria-expanded', on ? 'true' : 'false');
                        t.classList.toggle('btn-danger', on);
                        t.classList.toggle('text-white', on);
                        t.classList.toggle('btn-outline-secondary', !on);
                    });
                }
                tabs.forEach(function (t) {
                    t.addEventListener('click', function () {
                        var open = t.getAttribute('aria-expanded') === 'true';
                        show(open ? '' : t.dataset.target);
                        history.replaceState(null, '', open ? location.pathname + location.search : '#' + t.dataset.target);
                    });
                });
                function fromHash() { var h = location.hash.replace('#', ''); if (h === 'aktarim' || h === 'satilanlar') show(h); }
                window.addEventListener('hashchange', fromHash);
                fromHash();
            })();
            </script>

            <div class="row g-4 mb-4">
                <div class="col-lg-5">
                    <div class="bg-white rounded-4 shadow-sm p-4 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h1 class="h5 fw-bold mb-0"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></h1>
                            <span class="badge bg-success">Aktif</span>
                        </div>
                        <?php if (!empty($store['description'])): ?><p class="text-muted fs-7"><?= nl2br(e($store['description'])) ?></p><?php endif; ?>
                        <div class="fs-7">
                            <?php if (!empty($store['city'])): ?><div><i class="bi bi-geo-alt text-danger me-1"></i><?= e($store['city']) ?></div><?php endif; ?>
                            <?php if (!empty($store['phone'])): ?><div><i class="bi bi-telephone text-danger me-1"></i><?= e($store['phone']) ?></div><?php endif; ?>
                            <?php if (!empty($store['nadirkitap_code'])): ?><div><i class="bi bi-link-45deg text-danger me-1"></i>NadirKitap kodu: <b><?= e($store['nadirkitap_code']) ?></b></div><?php endif; ?>
                            <div><i class="bi bi-percent text-danger me-1"></i>Komisyon oranı: <b>%<?= rtrim(rtrim(number_format(store_commission_rate($report_store_id), 2, ',', ''), '0'), ',') ?></b></div>
                            <div><i class="bi bi-person-badge text-danger me-1"></i>Kullanıcı adı: <code><?= e($store['username']) ?></code></div>
                        </div>
                        <a href="../magaza.php?s=<?= urlencode($store['slug']) ?>" target="_blank" class="btn btn-danger btn-sm mt-3"><i class="bi bi-box-arrow-up-right me-1"></i> Vitrin sayfamı aç</a>
                        <div id="logo" class="border-top mt-3 pt-3">
                            <div class="fw-semibold fs-7 mb-2"><i class="bi bi-image text-danger me-1"></i> Dükkân Logosu</div>
                            <div class="d-flex align-items-center gap-3">
                                <?php $lg = store_logo_url($store['logo'] ?? ''); ?>
                                <div class="border rounded-3 bg-white d-flex align-items-center justify-content-center flex-shrink-0" style="width: 72px; height: 72px; overflow: hidden;">
                                    <?php if ($lg !== ''): ?>
                                        <img src="<?= e(preg_match('#^https?://#i', $lg) ? $lg : '../' . $lg) ?>" alt="<?= e($store['name']) ?> logosu" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                                    <?php else: ?>
                                        <i class="bi bi-shop text-secondary fs-3"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="flex-grow-1">
                                    <form method="POST" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-center">
                                        <input type="hidden" name="action" value="logo">
                                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                        <input type="file" name="logo" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm" style="max-width: 240px;" required>
                                        <button class="btn btn-sm btn-dark"><?= $lg !== '' ? 'Değiştir' : 'Yükle' ?></button>
                                    </form>
                                    <?php if ($lg !== ''): ?>
                                        <form method="POST" class="mt-1" onsubmit="return confirm('Logo kaldırılsın mı?');">
                                            <input type="hidden" name="action" value="logo_delete">
                                            <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                            <button class="btn btn-link btn-sm text-danger p-0">Logoyu kaldır</button>
                                        </form>
                                    <?php endif; ?>
                                    <div class="text-muted fs-8 mt-1">JPG, PNG veya WEBP; en fazla 2 MB. Kare (ör. 400×400) logo en iyi görünür.</div>
                                </div>
                            </div>
                        </div>
                        <div id="profil" class="border-top mt-3 pt-3">
                            <details <?= trim((string)($store['description'] ?? '')) === '' && trim((string)($store['profile_text'] ?? '')) === '' ? 'open' : '' ?>>
                                <summary class="fw-semibold fs-7 mb-2" style="cursor: pointer;"><i class="bi bi-pencil-square text-danger me-1"></i> Dükkân bilgilerini düzenle</summary>
                                <form method="POST" class="fs-7">
                                    <input type="hidden" name="action" value="profile">
                                    <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                    <label class="form-label fw-semibold fs-8 mb-1" for="pfDesc">Kısa açıklama (vitrin başlığında ve sahaflar listesinde, tek cümle)</label>
                                    <input type="text" name="description" id="pfDesc" class="form-control form-control-sm mb-2" maxlength="300" placeholder="Örn: Nadir ve ikinci el kitap koleksiyonu" value="<?= e($store['description'] ?? '') ?>">
                                    <label class="form-label fw-semibold fs-8 mb-1" for="pfProfile">Satıcı profili (vitrin sayfanızda "Satıcı Profili" kartında; satır boşlukları ve emoji korunur)</label>
                                    <textarea name="profile_text" id="pfProfile" class="form-control form-control-sm mb-2" rows="8" maxlength="5000" placeholder="Hoş geldiniz! Kargo ve paketleme, kondisyon rehberi, iade koşulları..."><?= e($store['profile_text'] ?? '') ?></textarea>
                                    <div class="row g-2">
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold fs-8 mb-1" for="pfCity">Şehir</label>
                                            <input type="text" name="city" id="pfCity" class="form-control form-control-sm" maxlength="60" value="<?= e($store['city'] ?? '') ?>">
                                        </div>
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold fs-8 mb-1" for="pfPhone">Telefon</label>
                                            <input type="tel" name="phone" id="pfPhone" class="form-control form-control-sm" maxlength="30" value="<?= e($store['phone'] ?? '') ?>">
                                        </div>
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold fs-8 mb-1" for="pfContact">Yetkili adı</label>
                                            <input type="text" name="contact_name" id="pfContact" class="form-control form-control-sm" maxlength="100" value="<?= e($store['contact_name'] ?? '') ?>">
                                        </div>
                                        <div class="col-sm-6">
                                            <label class="form-label fw-semibold fs-8 mb-1" for="pfEmail">Sipariş bildirim e-postası</label>
                                            <input type="email" name="email" id="pfEmail" class="form-control form-control-sm" maxlength="190" value="<?= e($store['email'] ?? '') ?>">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-semibold fs-8 mb-1" for="pfAddr">Adres (kargo etiketinde gönderici adresi)</label>
                                            <textarea name="address" id="pfAddr" class="form-control form-control-sm" rows="2" maxlength="300"><?= e($store['address'] ?? '') ?></textarea>
                                        </div>
                                    </div>
                                    <button class="btn btn-sm btn-dark mt-2">Kaydet</button>
                                </form>
                            </details>
                            <div class="text-muted fs-8 mt-2">Dükkân adı, IBAN ve vergi bilgilerinin değişmesi için site yöneticisiyle iletişime geçin.</div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="row g-3">
                        <?php foreach ([
                            ['Satıştaki kitap', number_format((int)$stats['active'], 0, ',', '.'), 'bi-book', number_format((int)$stats['total'], 0, ',', '.') . ' kayıt toplam'],
                            ['Stoktaki adet', number_format((int)$stats['units'], 0, ',', '.'), 'bi-box-seam', 'Değeri ' . format_price($stats['stock_value'])],
                            ['Son 30 gün satış', number_format((int)$sales30['qty'], 0, ',', '.') . ' kitap', 'bi-bag-check', format_price($sales30['revenue']) . ' ciro'],
                            ['Son 30 gün hakediş', format_price($sales30['revenue'] - $sales30['commission']), 'bi-wallet2', 'Komisyon: ' . format_price($sales30['commission'])],
                        ] as $card): ?>
                            <div class="col-6">
                                <div class="bg-white rounded-4 shadow-sm p-3 h-100">
                                    <div class="text-muted fs-8 fw-semibold text-uppercase"><i class="bi <?= $card[2] ?> text-danger me-1"></i><?= $card[0] ?></div>
                                    <div class="fs-4 fw-extrabold mt-1"><?= $card[1] ?></div>
                                    <div class="text-muted fs-8"><?= $card[3] ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <h2 class="h5 fw-bold mb-0"><i class="bi bi-book text-danger me-1"></i> Kitaplarım</h2>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="excel.php" class="btn btn-outline-success fw-bold rounded-3"><i class="bi bi-file-earmark-spreadsheet me-1"></i> Excel'den Toplu Ekle</a>
                    <a href="kitap.php" class="btn btn-danger fw-bold rounded-3 shadow-sm"><i class="bi bi-plus-lg me-1"></i> Yeni Kitap Ekle</a>
                </div>
            </div>
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white border-0 p-3">
                    <form method="GET" action="index.php" class="row g-2 align-items-center">
                        <div class="col-md-6"><input type="search" name="q" class="form-control" placeholder="Kitap adı, yazar, ISBN veya raf kodu..." value="<?= e($q) ?>"></div>
                        <div class="col-md-3">
                            <select name="durum" class="form-select">
                                <option value="">Tüm kitaplarım</option>
                                <option value="aktif" <?= $status === 'aktif' ? 'selected' : '' ?>>Satışta</option>
                                <option value="tukendi" <?= $status === 'tukendi' ? 'selected' : '' ?>>Stokta yok</option>
                                <option value="pasif" <?= $status === 'pasif' ? 'selected' : '' ?>>Satıştan kaldırılmış</option>
                                <option value="rafsiz" <?= $status === 'rafsiz' ? 'selected' : '' ?>>Satışta, raf kodu olmayanlar</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex gap-2"><button class="btn btn-dark w-100">Filtrele</button><?php if ($q !== '' || $status !== ''): ?><a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-x-lg"></i></a><?php endif; ?></div>
                    </form>
                </div>
                <?php if ($no_shelf_count > 0): ?>
                    <div class="alert alert-warning border-0 rounded-0 fs-7 mb-0 px-3 py-2">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        Satıştaki <b><?= number_format($no_shelf_count, 0, ',', '.') ?></b> kitabınızın raf kodu sitede kayıtlı değil; bu kitaplar siparişte ve kargo etiketinde rafsız görünür.
                        <a href="index.php?durum=rafsiz" class="alert-link">Listele</a>.
                        Toplu düzeltmek için: NadirKitap'ta <b>Kitaplarım</b> sayfasını açıp yer imiyle <b>Tüm mağazayı eşitle</b>'yi çalıştırın (raf kodları NadirKitap listesinden otomatik gelir). Masaüstü uygulamasını kullanıyorsanız <b>Raf Kodu</b> seçeneğini işaretleyip aktarın. Tek tek yazmak için siparişteki <b>Raf kodu yaz</b> kutusunu kullanabilirsiniz.
                    </div>
                <?php endif; ?>
                <div class="card-body p-0">
                    <form method="POST" action="index.php" id="bulkForm">
                    <input type="hidden" name="action" value="bulk">
                    <input type="hidden" name="token" value="<?= e($store_token) ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="durum" value="<?= e($status) ?>"><input type="hidden" name="page" value="<?= (int)$pg ?>">
                    <div class="d-flex align-items-center gap-2 px-3 py-2 border-bottom bg-light flex-wrap">
                        <span class="fs-8 text-muted">Seçilenleri:</span>
                        <select name="op" class="form-select form-select-sm" style="max-width: 200px;">
                            <option value="">-- İşlem seçin --</option>
                            <option value="activate">Satışa al</option>
                            <option value="deactivate">Satıştan kaldır</option>
                            <option value="delete">Sil</option>
                        </select>
                        <button class="btn btn-sm btn-dark">Uygula</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 fs-7">
                            <thead class="table-light fs-8"><tr><th class="ps-3" style="width: 30px;"><input type="checkbox" class="form-check-input" id="bkAll"></th><th>Kitap</th><th>Kategori / Raf</th><th class="text-end">Fiyat</th><th class="text-end">Stok</th><th class="text-end">Satılan</th><th>Durum</th><th class="pe-3"></th></tr></thead>
                            <tbody>
                                <?php if (!$my_books): ?>
                                    <tr><td colspan="8" class="text-center text-muted py-5"><?= $total === 0 && $q === '' && $status === '' ? 'Henüz kitabınız yok. "Yeni Kitap Ekle" ile ya da aktarım uygulamasıyla ekleyebilirsiniz.' : 'Aramaya uygun kitap bulunamadı.' ?></td></tr>
                                <?php endif; ?>
                                <?php foreach ($my_books as $b): ?>
                                    <tr>
                                        <td class="ps-3"><input type="checkbox" class="form-check-input bk-row" name="ids[]" value="<?= (int)$b['id'] ?>"></td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <?php $bcu = cover_url($b['cover_image'] ?? ''); $bcu = preg_match('#^https?://#i', $bcu) ? $bcu : '../' . $bcu; ?><img src="<?= e($bcu) ?>" alt="<?= e($b['title']) ?>" width="34" height="50" style="width: 34px; height: 50px; object-fit: cover; cursor: zoom-in;" class="rounded border bg-white sp-zoom" loading="lazy" title="Büyütmek için tıklayın">
                                                <div>
                                                    <div class="fw-semibold"><?= e($b['title']) ?></div>
                                                    <div class="text-muted fs-8"><?= e($b['author_name']) ?><?= $b['isbn'] ? ' • ISBN ' . e($b['isbn']) : '' ?><?= $b['nadirkitap_code'] ? ' • NK #' . e($b['nadirkitap_code']) : '' ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="fs-8"><?= e(is_numeric_category_name($b['category_name']) ? '—' : $b['category_name']) ?><?= $b['shelf_code'] ? '<div><span class="badge bg-warning text-dark">Raf: ' . e($b['shelf_code']) . '</span></div>' : '' ?></td>
                                        <td class="text-end fw-bold text-danger"><?= format_price($b['price']) ?></td>
                                        <td class="text-end"><input type="number" min="0" max="100000" class="form-control form-control-sm js-stock text-end ms-auto" style="width: 76px;" value="<?= (int)$b['stock'] ?>" data-id="<?= (int)$b['id'] ?>" data-url="index.php" data-token="<?= e($store_token) ?>" title="Stoğu yazıp Enter'a basın; hemen kaydedilir"></td>
                                        <td class="text-end"><?= (int)$b['sold'] ?></td>
                                        <td><?= !$b['is_active'] ? '<span class="badge bg-secondary">Kaldırıldı</span>' : ((int)$b['stock'] > 0 ? '<span class="badge bg-success">Satışta</span>' : '<span class="badge bg-warning text-dark">Stok yok</span>') ?></td>
                                        <td class="pe-3 text-end text-nowrap"><a href="kitap.php?id=<?= (int)$b['id'] ?>" class="btn btn-sm btn-outline-danger" title="Düzenle"><i class="bi bi-pencil"></i></a><?php if ($b['is_active']): ?> <a href="../<?= e(book_path($b)) ?>" target="_blank" class="btn btn-sm btn-outline-dark" title="Sitede gör"><i class="bi bi-eye"></i></a><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    </form>
                    <?php if ($pages > 1): ?>
                        <div class="p-3 border-top d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <small class="text-muted">Sayfa <?= $pg ?> / <?= $pages ?> (<?= $total ?> kitap)</small>
                            <ul class="pagination pagination-sm mb-0">
                                <li class="page-item <?= $pg <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($qs(['page' => $pg - 1])) ?>">&laquo;</a></li>
                                <?php for ($i = max(1, $pg - 3); $i <= min($pages, $pg + 3); $i++): ?>
                                    <li class="page-item <?= $i === $pg ? 'active' : '' ?>"><a class="page-link" href="<?= e($qs(['page' => $i])) ?>"><?= $i ?></a></li>
                                <?php endfor; ?>
                                <li class="page-item <?= $pg >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($qs(['page' => $pg + 1])) ?>">&raquo;</a></li>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="text-muted fs-8 mt-3"><i class="bi bi-info-circle me-1"></i>Kitaplarınızı buradan ekleyip düzenleyebilir ya da aktarım uygulamasıyla NadirKitap'tan aktarabilirsiniz. NadirKitap'tan gelen kitaplarda eşitleme fiyat ve stoğu yeniden güncelleyebilir. Fiyatlarınızı yalnızca siz belirlersiniz.</div>
            <script>
                document.getElementById('bkAll').addEventListener('change', function () {
                    document.querySelectorAll('.bk-row').forEach(c => c.checked = this.checked);
                });
                document.getElementById('bulkForm').addEventListener('submit', function (e) {
                    if (!this.querySelector('.bk-row:checked')) { alert('Önce kitap seçin.'); e.preventDefault(); return; }
                    if (!this.op.value) { alert('Bir işlem seçin.'); e.preventDefault(); return; }
                    if (this.op.value === 'delete' && !confirm('Seçilen kitaplar silinsin mi? Siparişi olan kitaplar silinmez, satıştan kaldırılır.')) e.preventDefault();
                });
            </script>
        <?php endif; ?>
    </main>
<script src="../assets/js/stock-edit.js?v=1" defer></script>
<script>
// Kitap fotoğrafına tıklayınca büyük gösterilir; arka plana, X'e ya da Esc'e basınca kapanır
(function () {
    var ov = null;
    function close() { if (ov) { ov.remove(); ov = null; } }
    document.addEventListener('click', function (e) {
        var img = e.target.closest ? e.target.closest('img.sp-zoom') : null;
        if (!img) return;
        e.preventDefault();
        close();
        ov = document.createElement('div');
        ov.className = 'sp-zoom-ov';
        ov.setAttribute('role', 'dialog');
        ov.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:3000;display:flex;align-items:center;justify-content:center;padding:16px;cursor:zoom-out';
        var big = document.createElement('img');
        big.src = img.currentSrc || img.src;
        big.alt = img.alt || '';
        big.style.cssText = 'max-width:100%;max-height:100%;object-fit:contain;border-radius:6px;background:#fff';
        var x = document.createElement('button');
        x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', 'Kapat');
        x.style.cssText = 'position:absolute;top:8px;right:14px;font-size:36px;line-height:1;color:#fff;background:none;border:0';
        ov.appendChild(big); ov.appendChild(x);
        ov.addEventListener('click', close);
        document.body.appendChild(ov);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
</body>
</html>
