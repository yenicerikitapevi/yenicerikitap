<?php
/**
 * STOREFRONT: Üyenin yazıları ve puanları (blog-puanlarim.php)
 * Adres: /blog/puanlarim — yazıların durumu, puan bakiyesi, hareket geçmişi, ne zaman harcanabilir olacağı.
 * Üye yazısı ve puan sistemi ikisi de KAPALIYSA "şu an kapalı" der.
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

$bp_title = 'Yazılarım ve Puanlarım';
$bp_desc = 'Blog yazılarınızın durumu ve puan bakiyeniz.';
$bp_canonical = '/blog/puanlarim';
$bp_robots = 'noindex,nofollow';

$on = bp_submit_on() || bp_points_on() || bp_pay_on();
$user = $on ? bp_member() : null;
$flash = $_SESSION['blog_user_flash'] ?? '';
unset($_SESSION['blog_user_flash']);

if ($user) {
    bp_sweep((int)$user['id']); // zamanı gelen yayınlara puan, yayından kalkanlardan geri alma
    $bal = bp_balance((int)$user['id']);
    $next = bp_next_available((int)$user['id']);
    $mine = db_fetch_all("SELECT id, title, slug, status, word_count, review_note, published_at, updated_at, points_status, points_awarded, points_note FROM blog_posts WHERE author_user_id = ? AND author_type = 'member' ORDER BY id DESC", [(int)$user['id']]);
    $history = bp_history((int)$user['id'], 40);
    $paid = bp_has_paid_order((int)$user['id']);
    $now = blog_now();
}

require __DIR__ . '/_bp_head.php';
?>
        <div class="bl-hero">
            <div class="bl-crumb"><a href="/">Ana Sayfa</a><span>/</span><a href="/blog">Blog</a></div>
            <h1>Yazılarım ve Puanlarım</h1>
            <p>Gönderdiğiniz yazıların durumu<?= bp_points_on() || bp_pay_on() ? ' ve puan bakiyeniz' : '' ?>.</p>
        </div>

<?php if (!$on): ?>
        <div class="alert alert-secondary mt-4"><i class="bi bi-lock me-1"></i> Bu bölüm şu an kapalı.</div>
<?php elseif (!$user): ?>
        <div class="card border-0 shadow-sm rounded-4 p-4 mt-4">
            <p class="mb-3"><strong>Yazılarınızı ve puanlarınızı görmek için üye girişi yapın.</strong></p>
            <div><a class="btn btn-danger rounded-pill px-4" href="hesap.php?a=giris&amp;back=blog-puanlarim.php">Giriş yap</a></div>
        </div>
<?php else: ?>
        <?php if ($flash): ?><div class="alert alert-success mt-3"><?= e($flash) ?></div><?php endif; ?>

        <?php if (bp_points_on() || bp_pay_on() || $bal['total'] !== 0): ?>
        <div class="card border-0 shadow-sm rounded-4 p-4 my-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="text-muted fs-7">Harcanabilir puan</div>
                    <div class="display-6 fw-extrabold text-danger"><?= bp_fmt($bal['spendable']) ?> <span class="fs-6 text-secondary">puan = <?= e(format_price(bp_points_to_tl($bal['spendable']))) ?></span></div>
                    <?php if ($bal['pending'] > 0): ?>
                        <div class="fs-7 text-secondary mt-1"><i class="bi bi-hourglass-split me-1"></i><?= bp_fmt($bal['pending']) ?> puan bekleme süresinde<?= $next ? ': ' . e(blog_date_tr($next)) . ' tarihinden itibaren harcanabilir' : '' ?>.</div>
                    <?php endif; ?>
                    <?php if ($bal['total'] < 0): ?><div class="fs-7 text-danger mt-1">Bakiyeniz eksi (<?= bp_fmt($bal['total']) ?>): yeni puan kazanana kadar harcanamaz.</div><?php endif; ?>
                </div>
                <?php if (bp_submit_on()): ?><a href="/blog/yazi-gonder" class="btn btn-danger rounded-pill px-4"><i class="bi bi-plus-lg me-1"></i>Yeni yazı gönder</a><?php endif; ?>
            </div>
            <?php if (bp_pay_on()): ?>
                <div class="fs-8 text-muted mt-3">Ödeme sayfasında en az <?= bp_fmt(bp_int('blogp_min_spend')) ?> puan, ara toplamın en fazla %<?= (int)bp_int('blogp_max_order_pct') ?>'i kadar kullanılabilir; kargo puanla ödenmez. <a href="legal.php?p=puan-programi" class="text-danger">Puan Programı Koşulları</a></div>
            <?php endif; ?>
            <?php if (bp_points_on() && bp_cfg('blogp_need_paid_order') === '1' && !$paid): ?>
                <div class="alert alert-warning fs-7 mt-3 mb-0">Yazılarınızdan puan kazanabilmeniz için ödemesi alınmış en az bir siparişiniz olmalıdır.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <h2 class="h5 fw-bold mt-4 mb-3">Yazılarım</h2>
        <?php if (!$mine): ?>
            <div class="bl-empty">Henüz yazı göndermediniz.<?php if (bp_submit_on()): ?> <a href="/blog/yazi-gonder" class="text-danger fw-semibold">İlk yazınızı gönderin</a>.<?php endif; ?></div>
        <?php else: ?>
            <div class="card border-0 shadow-sm rounded-4">
                <div class="list-group list-group-flush">
                <?php foreach ($mine as $m):
                    $live = $m['status'] === 'yayinda' && $m['published_at'] && $m['published_at'] <= $now;
                    if ($m['status'] === 'onay_bekliyor') [$label, $cls] = ['Onay bekliyor', 'warning text-dark'];
                    elseif ($m['status'] === 'reddedildi') [$label, $cls] = ['Düzeltme istendi', 'danger'];
                    elseif ($m['status'] === 'yayinda') [$label, $cls] = $live ? ['Yayında', 'success'] : ['Onaylandı, yakında yayında', 'info text-dark'];
                    else [$label, $cls] = ['Editörde', 'secondary'];
                ?>
                    <div class="list-group-item p-3">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <div>
                                <strong><?= e($m['title']) ?></strong>
                                <span class="badge bg-<?= $cls ?> ms-1"><?= e($label) ?></span>
                                <div class="fs-8 text-muted"><?= bp_fmt($m['word_count']) ?> kelime</div>
                                <?php if ($m['status'] === 'reddedildi' && $m['review_note']): ?><div class="fs-7 mt-1"><b>Editör notu:</b> <?= e($m['review_note']) ?></div><?php endif; ?>
                                <?php if ($m['status'] === 'yayinda' && $m['points_status'] === 'verilmedi' && $m['points_note']): ?><div class="fs-8 text-secondary mt-1">Puan verilmedi: <?= e($m['points_note']) ?></div><?php endif; ?>
                                <?php if ($m['status'] === 'yayinda' && $m['points_status'] !== 'verilmedi' && $m['points_status'] !== 'verildi' && bp_points_on()): ?><div class="fs-8 text-secondary mt-1">Puan bekliyor<?= $live && bp_cfg('blogp_need_paid_order') === '1' && !$paid ? ' (ödenmiş sipariş gerekli)' : '' ?>.</div><?php endif; ?>
                            </div>
                            <div class="text-end">
                                <?php if ((int)$m['points_awarded'] > 0 && $m['points_status'] === 'verildi'): ?><strong class="text-success">+<?= bp_fmt($m['points_awarded']) ?> puan</strong><?php endif; ?>
                                <div class="mt-1">
                                    <?php if ($live): ?><a href="<?= e(blog_url($m['slug'])) ?>" class="fs-7 text-danger me-2">Yazıyı gör</a><?php endif; ?>
                                    <?php if (bp_submit_on() && in_array($m['status'], ['onay_bekliyor', 'reddedildi'], true)): ?><a href="/blog/yazi-gonder?id=<?= (int)$m['id'] ?>" class="fs-7 text-danger">Düzenle</a><?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="h5 fw-bold mt-5 mb-3">Puan hareketleri</h2>
            <div class="card border-0 shadow-sm rounded-4">
                <div class="table-responsive">
                    <table class="table align-middle fs-7 mb-0">
                        <thead class="text-muted"><tr><th>Tarih</th><th>Açıklama</th><th>Harcanabilir</th><th class="text-end">Puan</th></tr></thead>
                        <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td class="text-nowrap text-muted"><?= e(blog_date_tr($h['created_at'])) ?></td>
                                <td><?= e($h['reason']) ?></td>
                                <td class="text-nowrap text-muted fs-8"><?= $h['points'] > 0 && $h['available_at'] > $now ? e(blog_date_tr($h['available_at'])) . ' tarihinde' : '—' ?></td>
                                <td class="text-end fw-bold text-nowrap <?= (int)$h['points'] > 0 ? 'text-success' : 'text-danger' ?>"><?= (int)$h['points'] > 0 ? '+' : '' ?><?= bp_fmt($h['points']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/_bp_foot.php'; ?>
