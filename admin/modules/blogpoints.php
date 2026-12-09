<?php
/**
 * ADMIN MODULE: Blog → Üye Yazıları ve Puanlar (p=BlogPoints)
 * Ayarlar (settings tablosu): üye yazı gönderimi / puan sistemi / puanla ödeme açık-kapalı (HEPSİ varsayılan KAPALI)
 * ve puan kuralları. Altında üye bakiyeleri, hareket geçmişi ve yönetici düzeltmesi.
 */
if (!defined('SITE_URL')) exit;
blog_ensure_schema();
bp_ensure_schema();

$base_url = 'index.php?p=BlogPoints';
$csrf = blog_csrf_token();

/** Ayar yaz (yoksa ekle) */
$set = function ($k, $v) {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$k])) db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [(string)$v, $k]);
    else db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$k, (string)$v]);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!blog_csrf_ok()) {
        set_flash('danger', 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        redirect($base_url);
    }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'save') {
        $was_pts = bp_points_on();
        foreach (['blogp_submit_enabled', 'blogp_points_enabled', 'blogp_pay_enabled', 'blogp_need_paid_order'] as $k) $set($k, !empty($_POST[$k]) ? '1' : '0');
        // [anahtar => [en az, en çok]]
        $ranges = ['blogp_words_per_unit' => [10, 5000], 'blogp_points_per_unit' => [1, 100000], 'blogp_max_per_post' => [1, 1000000], 'blogp_points_per_tl' => [1, 100000],
                   'blogp_min_words' => [50, 10000], 'blogp_min_spend' => [1, 1000000], 'blogp_max_order_pct' => [1, 100], 'blogp_hold_days' => [0, 365],
                   'blogp_max_posts_month' => [1, 1000], 'blogp_max_points_month' => [1, 10000000], 'blogp_max_pending' => [1, 100], 'blogp_user_hour' => [1, 100], 'blogp_ip_hour' => [1, 1000]];
        $d = bp_defaults();
        foreach ($ranges as $k => [$lo, $hi]) {
            $v = isset($_POST[$k]) && $_POST[$k] !== '' ? (int)$_POST[$k] : (int)$d[$k];
            $set($k, max($lo, min($hi, $v)));
        }
        // Puan sistemi ilk açıldığında bir başlangıç tarihi yazılır: o tarihten önce yayınlanan yazılar puan almaz
        if (!$was_pts && !empty($_POST['blogp_points_enabled']) && setting('blogp_points_start', '') === '') $set('blogp_points_start', blog_now());
        log_action('Blog Puan Ayarları', 'Blog', null, 'üye yazısı=' . (!empty($_POST['blogp_submit_enabled']) ? 'açık' : 'kapalı') . ', puan=' . (!empty($_POST['blogp_points_enabled']) ? 'açık' : 'kapalı') . ', puanla ödeme=' . (!empty($_POST['blogp_pay_enabled']) ? 'açık' : 'kapalı'));
        set_flash('success', 'Ayarlar kaydedildi.');
        redirect($base_url);
    }
    if ($act === 'adjust') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pts = (int)($_POST['points'] ?? 0);
        $why = trim(mb_substr((string)($_POST['reason'] ?? ''), 0, 180, 'UTF-8'));
        if ($uid <= 0 || $pts === 0 || $why === '' || !db_fetch("SELECT id FROM users WHERE id = ? AND role = 'customer'", [$uid])) {
            set_flash('danger', 'Geçerli bir üye no, sıfırdan farklı puan ve açıklama gerekli.');
        } else {
            bp_adjust($uid, $pts, $why, 'yonetici');
            log_action('Blog Puan Düzeltmesi', 'Blog', $uid, ($pts > 0 ? '+' : '') . $pts . ' puan: ' . $why);
            set_flash('success', 'Üye #' . $uid . ' için ' . ($pts > 0 ? '+' : '') . $pts . ' puan işlendi.');
        }
        redirect($base_url . '&uye=' . $uid);
    }
    redirect($base_url);
}

bp_sweep();
$cfg = function ($k) { return bp_cfg($k); };
$uye = (int)($_GET['uye'] ?? 0);
$pending = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE status = 'onay_bekliyor'")['c'];
$members = db_fetch_all("SELECT b.user_id, u.name, u.email, SUM(b.points) AS total,
        SUM(CASE WHEN b.available_at <= ? THEN b.points ELSE 0 END) AS spendable,
        SUM(CASE WHEN b.kind = 'earn' THEN b.points ELSE 0 END) AS earned,
        SUM(CASE WHEN b.kind IN ('spend','respend') THEN -b.points ELSE 0 END) AS spent, MAX(b.created_at) AS last_at
    FROM blog_points b LEFT JOIN users u ON u.id = b.user_id GROUP BY b.user_id, u.name, u.email ORDER BY total DESC LIMIT 200", [blog_now()]);
$liability = 0;
foreach ($members as $m) $liability += max(0, (int)$m['total']);

$chk = function ($k, $label, $help) use ($cfg) {
    return '<div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" name="' . $k . '" value="1" id="' . $k . '" ' . ($cfg($k) === '1' ? 'checked' : '') . '>'
        . '<label class="form-check-label fw-semibold" for="' . $k . '">' . e($label) . '</label><div class="fs-8 text-muted">' . e($help) . '</div></div>';
};
$num = function ($k, $label, $unit = '') use ($cfg) {
    return '<div class="col-md-4 col-6"><label class="form-label fs-7 fw-semibold" for="' . $k . '">' . e($label) . '</label><div class="input-group input-group-sm"><input type="number" class="form-control" name="' . $k . '" id="' . $k . '" value="' . e($cfg($k)) . '" min="0">' . ($unit !== '' ? '<span class="input-group-text">' . e($unit) . '</span>' : '') . '</div></div>';
};
?>
<div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h5 class="fw-bold text-dark mb-1"><i class="bi bi-stars text-danger me-2"></i>Üye Yazıları ve Puanlar</h5>
        <p class="text-muted fs-7 mb-0">Üyelerin blog yazısı göndermesi, "Yaz Kazan" puanları ve puanla ödeme. <b>Varsayılan olarak hepsi kapalıdır.</b></p>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php?p=Blog&amp;durum=bekleyen" class="btn btn-outline-dark btn-sm rounded-pill px-3">Onay bekleyen yazılar <span class="badge bg-warning text-dark"><?= $pending ?></span></a>
        <a href="index.php?p=Blog" class="btn btn-outline-secondary btn-sm rounded-pill px-3">Blog yazıları</a>
    </div>
</div>

<form method="POST" class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="save">
    <h6 class="fw-bold mb-3">Açma / kapama</h6>
    <?= $chk('blogp_submit_enabled', 'Üye yazı gönderimi', 'Açıkken giriş yapmış üyeler /blog/yazi-gonder adresinden yazı gönderebilir (yönetici onayından sonra yayınlanır). Kapalıyken sayfalar "şu an kapalı" der.') ?>
    <?= $chk('blogp_points_enabled', 'Puan sistemi (Yaz Kazan)', 'Açıkken yayınlanan üye yazıları puan kazandırır. Açıldığı andan önce yayınlanmış yazılar puan almaz.') ?>
    <?= $chk('blogp_pay_enabled', 'Puanla ödeme', 'Açıkken giriş yapmış üyeler ödeme sayfasında puanlarını indirim olarak kullanabilir. Kapalıyken ödeme sayfası hiç değişmez.') ?>
    <hr>
    <h6 class="fw-bold mb-3">Puan kuralları</h6>
    <div class="row g-3 mb-3">
        <?= $num('blogp_words_per_unit', 'Her … kelime', 'kelime') ?>
        <?= $num('blogp_points_per_unit', '… puan verilir', 'puan') ?>
        <?= $num('blogp_max_per_post', 'Yazı başına en fazla puan', 'puan') ?>
        <?= $num('blogp_points_per_tl', '… puan = 1 TL', 'puan') ?>
        <?= $num('blogp_min_words', 'Gönderim için en az kelime', 'kelime') ?>
        <?= $num('blogp_min_spend', 'Ödemede en az puan', 'puan') ?>
        <?= $num('blogp_max_order_pct', 'Ara toplamın en çok %', '%') ?>
        <?= $num('blogp_hold_days', 'Harcamadan önce bekleme', 'gün') ?>
        <?= $num('blogp_max_posts_month', 'Üye başına aylık yazı', 'yazı') ?>
        <?= $num('blogp_max_points_month', 'Üye başına aylık puan', 'puan') ?>
        <?= $num('blogp_max_pending', 'Aynı anda bekleyen yazı', 'yazı') ?>
        <?= $num('blogp_user_hour', 'Kullanıcı başına saatlik gönderim', 'yazı') ?>
        <?= $num('blogp_ip_hour', 'IP başına saatlik gönderim', 'yazı') ?>
    </div>
    <?= $chk('blogp_need_paid_order', 'Puan kazanmak için ödenmiş sipariş şartı', 'Üyenin en az bir ödemesi alınmış (İptal / Ödeme Bekliyor olmayan) siparişi olmalı.') ?>
    <div class="fs-8 text-muted mb-3">Ara toplam = kampanya/kupon sonrası tutar, kargo hariç. Sahaf kitaplarında puan indirimi Kitapların Efendisi tarafından karşılanır, sahaf hakedişi değişmez.</div>
    <div><button class="btn btn-danger rounded-pill px-4">Kaydet</button></div>
</form>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="p-3 border-bottom d-flex justify-content-between"><b class="fs-7">Üye bakiyeleri</b><span class="fs-8 text-muted">Toplam borç: <?= bp_fmt($liability) ?> puan = <?= e(format_price(bp_points_to_tl($liability))) ?></span></div>
            <div class="table-responsive"><table class="table table-sm align-middle fs-7 mb-0">
                <thead class="table-light fs-8"><tr><th class="ps-3">Üye</th><th class="text-end">Kazanılan</th><th class="text-end">Harcanan</th><th class="text-end">Bakiye</th><th class="text-end">Harcanabilir</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($members as $m): ?>
                    <tr><td class="ps-3"><b><?= e($m['name'] ?: 'Üye') ?></b> <span class="text-muted fs-8">#<?= (int)$m['user_id'] ?> · <?= e($m['email']) ?></span></td>
                        <td class="text-end"><?= bp_fmt($m['earned']) ?></td><td class="text-end"><?= bp_fmt($m['spent']) ?></td>
                        <td class="text-end fw-bold"><?= bp_fmt($m['total']) ?></td><td class="text-end"><?= bp_fmt($m['spendable']) ?></td>
                        <td class="text-end pe-3"><a class="btn btn-sm btn-outline-dark" href="<?= e($base_url . '&uye=' . (int)$m['user_id']) ?>">Hareketler</a></td></tr>
                <?php endforeach; ?>
                <?php if (!$members): ?><tr><td colspan="6" class="text-center text-muted py-4">Henüz puan hareketi yok.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>

        <?php if ($uye): $hist = bp_history($uye, 200); $b = bp_balance($uye); ?>
            <div class="card border-0 shadow-sm rounded-4 mt-4">
                <div class="p-3 border-bottom"><b class="fs-7">Üye #<?= $uye ?> hareketleri</b> <span class="text-muted fs-8">bakiye <?= bp_fmt($b['total']) ?> · harcanabilir <?= bp_fmt($b['spendable']) ?></span></div>
                <div class="table-responsive"><table class="table table-sm align-middle fs-8 mb-0">
                    <thead class="table-light"><tr><th class="ps-3">Tarih</th><th>Tür</th><th>Açıklama</th><th>Harcanabilir</th><th class="text-end pe-3">Puan</th></tr></thead>
                    <tbody>
                    <?php foreach ($hist as $h): ?>
                        <tr><td class="ps-3 text-nowrap"><?= e(blog_local($h['created_at'], 'd.m.Y H:i')) ?></td><td><?= e($h['kind']) ?></td><td><?= e($h['reason']) ?></td>
                            <td class="text-nowrap"><?= e(blog_local($h['available_at'], 'd.m.Y')) ?></td>
                            <td class="text-end pe-3 fw-bold <?= $h['points'] > 0 ? 'text-success' : 'text-danger' ?>"><?= $h['points'] > 0 ? '+' : '' ?><?= bp_fmt($h['points']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-4">
        <form method="POST" class="card border-0 shadow-sm rounded-4 p-3">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="adjust">
            <b class="fs-7 mb-2">Elle puan düzeltmesi</b>
            <input type="number" name="user_id" class="form-control form-control-sm mb-2" placeholder="Üye no" value="<?= $uye ?: '' ?>" required>
            <input type="number" name="points" class="form-control form-control-sm mb-2" placeholder="Puan (+ ya da -)" required>
            <input type="text" name="reason" class="form-control form-control-sm mb-2" placeholder="Açıklama (zorunlu)" maxlength="180" required>
            <button class="btn btn-outline-danger btn-sm">Uygula</button>
            <div class="fs-8 text-muted mt-2">Kısmi iade gibi durumlarda kullanılır; hareket kaydı tutulur.</div>
        </form>
    </div>
</div>
