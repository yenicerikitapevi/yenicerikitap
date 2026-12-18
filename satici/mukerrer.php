<?php
/**
 * SATICI PANELİ: Mükerrer kitapları birleştir (satici/mukerrer.php)
 * Kitaplar önce Excel ile (NadirKitap kodu olmadan) eklenip sonra yer imi / aktarım uygulamasıyla aktarıldıysa aynı kitap iki kez
 * kaydedilmiş olabilir. Sahaf önizlemeyi görür, onaylarsa birleştirilir (_nk_dedupe.php nk_dedupe_pairs / nk_dedupe_merge).
 * Yalnızca oturumdaki sahafın dükkânı. Yönetim panelinde aynı araç: Alt Dükkanlar → dükkân satırındaki düğme.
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
$token = $_SESSION['store_form_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, sayfayı yenileyip tekrar deneyin.');
        redirect('mukerrer.php');
    }
    @set_time_limit(300);
    try {
        $r = nk_dedupe_merge($report_store_id);
        $msg = "{$r['deleted']} mükerrer kayıt silindi"
            . ($r['deactivated'] ? ", {$r['deactivated']} kayıt siparişte geçtiği için satıştan kaldırıldı" : '')
            . ($r['covers'] ? ", {$r['covers']} kitaba kapak görseli aktarıldı" : '') . '.';
        log_action('Sahaf Mükerrer Kitapları Birleştirdi', 'Stores', $report_store_id, $store['name'] . ': ' . $msg);
        set_flash('success', $msg);
    } catch (Throwable $e) {
        set_flash('danger', 'Birleştirme yapılamadı, hiçbir kayıt değişmedi. Birkaç dakika sonra tekrar deneyin (aktarım sürüyorsa bitmesini bekleyin).');
    }
    redirect('mukerrer.php');
}

$flash = get_flash(); // hazır HTML (config.php)
session_release_for_read(); // bu sayfa oturuma yazmaz; hesaplama sürerken diğer sekmeler beklemesin
$dedupe = nk_dedupe_pairs($report_store_id);
$dedupe_stats = db_fetch("SELECT COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active,
    SUM(CASE WHEN nadirkitap_code IS NULL OR TRIM(nadirkitap_code) = '' THEN 1 ELSE 0 END) AS uncoded FROM books WHERE store_id = ?", [$report_store_id]);
$dd_title = 'Mükerrer kitaplar';
$dd_form_action = 'mukerrer.php';
$dd_hidden = '<input type="hidden" name="token" value="' . e($token) . '">';
$dd_edit_url = function ($id) { return 'kitap.php?id=' . (int)$id; };
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Mükerrer Kitaplar | <?= e($store['name']) ?></title>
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
                <div class="fw-bold"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></div>
            </div>
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Satıcı Paneli</a>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <?= $flash ?>
        <h1 class="h4 fw-bold mb-1"><i class="bi bi-files text-danger me-2"></i>Mükerrer Kitapları Birleştir</h1>
        <p class="text-muted fs-7 mb-3">Aktarım sürüyorsa önce durdurun ya da bitmesini bekleyin; birleştirmeden sonra aktarımı yeniden başlatabilirsiniz.</p>
        <?php include __DIR__ . '/../_nk_dedupe_panel.php'; ?>
    </main>
</body>
</html>
