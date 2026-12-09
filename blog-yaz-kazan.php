<?php
/**
 * STOREFRONT: "Yaz Kazan" tanıtım sayfası (blog-yaz-kazan.php)
 * Adres: /blog/yaz-kazan — kurallar AYARLARDAN okunarak yazılır. Üye yazısı ve puan sistemi kapalıysa "şu an kapalı" der.
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

$bp_title = 'Yaz Kazan: Blog Yazısı Gönder, Puan Kazan';
$bp_desc = 'Kitaplar ve okuma üzerine yazınızı gönderin, yayınlanınca puan kazanın; puanlarınızla Kitapların Efendisi\'nden alışveriş yapın.';
$bp_canonical = '/blog/yaz-kazan';
$bp_robots = '';

$sub = bp_submit_on();
$pts = bp_points_on();
$pay = bp_pay_on();
$open = $sub || $pts;
if (!$open) $bp_robots = 'noindex,follow';

$unit = max(1, bp_int('blogp_words_per_unit'));
$per = bp_int('blogp_points_per_unit');
$cap = bp_int('blogp_max_per_post');
$ptl = bp_per_tl();
$minW = bp_int('blogp_min_words');
$minS = bp_int('blogp_min_spend');
$pct = bp_int('blogp_max_order_pct');
$hold = bp_int('blogp_hold_days');
$mPosts = bp_int('blogp_max_posts_month');
$mPts = bp_int('blogp_max_points_month');
$needPaid = bp_cfg('blogp_need_paid_order') === '1';
$capWords = (int)ceil($cap / max(1, $per)) * $unit;

require __DIR__ . '/_bp_head.php';
?>
        <div class="bl-hero">
            <div class="bl-crumb"><a href="/">Ana Sayfa</a><span>/</span><a href="/blog">Blog</a></div>
            <h1>Yaz Kazan</h1>
            <p>Okuduğunuzu anlatın, yazınız blogumuzda yayınlansın<?= $pts ? '; puan kazanın' : '' ?>.</p>
        </div>

<?php if (!$open): ?>
        <div class="alert alert-secondary mt-4"><i class="bi bi-lock me-1"></i> Yaz Kazan programı şu an kapalı. Daha sonra tekrar bakın.</div>
<?php else: ?>
        <div class="card border-0 rounded-4 text-white p-4 p-md-5 my-4" style="background:#13233d">
            <h2 class="h3 fw-extrabold mb-2">Okuduğunu anlat<?= $pts ? ', kitap al' : '' ?></h2>
            <p class="mb-3 opacity-75">Kitaplar, yazarlar ve sahaflık üzerine yazdığınız yazılar editörümüz tarafından incelenir ve Kitapların Efendisi blogunda yayınlanır.</p>
            <?php if ($pts): ?><p class="mb-3"><span class="fs-3 fw-bold text-warning"><?= $per ?> puan</span> <span class="opacity-75">her <?= $unit ?> kelime için &middot; <?= bp_fmt($ptl) ?> puan = 1 TL</span></p><?php endif; ?>
            <div>
                <?php if ($sub): ?><a href="/blog/yazi-gonder" class="btn btn-warning fw-bold rounded-pill px-4">Yazını gönder</a><?php endif; ?>
                <?php if (bp_member()): ?><a href="/blog/puanlarim" class="btn btn-outline-light rounded-pill px-4 ms-1">Yazılarım ve Puanlarım</a><?php endif; ?>
            </div>
        </div>

        <h2 class="h5 fw-bold mb-3">Nasıl çalışır?</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-3"><div class="card border-0 shadow-sm rounded-4 p-3 h-100"><b>1. Üye olun</b><div class="fs-7 text-secondary">Siteye üye girişi yapın; üye değilseniz bir dakikada üye olabilirsiniz.</div></div></div>
            <div class="col-md-3"><div class="card border-0 shadow-sm rounded-4 p-3 h-100"><b>2. Yazınızı gönderin</b><div class="fs-7 text-secondary">En az <?= (int)$minW ?> kelimelik özgün bir yazı yazın.<?= $pts ? ' Kaç puan kazanacağınızı yazarken görürsünüz.' : '' ?></div></div></div>
            <div class="col-md-3"><div class="card border-0 shadow-sm rounded-4 p-3 h-100"><b>3. Onay bekleyin</b><div class="fs-7 text-secondary">Editörümüz yazınızı okur, gerekirse küçük düzeltmeler yapar ve yayınlar. Uygun bulunmayan yazı için nedeni size bildirilir.</div></div></div>
            <div class="col-md-3"><div class="card border-0 shadow-sm rounded-4 p-3 h-100"><b>4. <?= $pts ? 'Puanınızı kullanın' : 'Yayında' ?></b><div class="fs-7 text-secondary"><?= $pts ? ($hold > 0 ? 'Puanınız yayından ' . $hold . ' gün sonra harcanabilir olur.' : 'Puanınız hesabınıza hemen geçer.') . ($pay ? ' Ödeme sayfasında indirim olarak kullanın.' : '') : 'Yazınız adınızla (ya da takma adınızla) blogda yayınlanır.' ?></div></div></div>
        </div>

        <?php if ($pts): ?>
        <h2 class="h5 fw-bold mb-3">Ne kadar kazanırım?</h2>
        <div class="card border-0 shadow-sm rounded-4 mb-2">
            <div class="table-responsive"><table class="table mb-0 fs-7">
                <thead class="text-muted"><tr><th>Yazı uzunluğu</th><th>Kazanılan puan</th><th>Değeri</th></tr></thead>
                <tbody>
                <?php foreach (array_unique([$minW, max($minW, 500), max($minW, 1000), max($minW, $capWords)]) as $w): $p = bp_points_for_words($w); ?>
                    <tr><td><?= bp_fmt($w) ?><?= $w === max($minW, $capWords) && $capWords >= $minW ? ' ve üzeri' : '' ?> kelime</td><td class="fw-bold text-success"><?= bp_fmt($p) ?> puan</td><td><?= e(format_price(bp_points_to_tl($p))) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <p class="fs-7 text-muted mb-4">Yazı başına en fazla <?= bp_fmt($cap) ?> puan; üye başına ayda en fazla <?= (int)$mPosts ?> yazı ve <?= bp_fmt($mPts) ?> puan.</p>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-md-6"><div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                <h3 class="h6 fw-bold">Kurallar</h3>
                <ul class="fs-7 text-secondary mb-0">
                    <li>Yazı size ait ve özgün olmalıdır. Kopya, dolgu ya da tekrar metinler yayınlanmaz ve puan verilmez.</li>
                    <li>Konu kitap, okuma, yazarlar veya sahaflık olmalıdır; reklam, hakaret ve siyasi propaganda içeren yazılar yayınlanmaz.</li>
                    <li>Yazınızda görünecek adı (gerçek adınız ya da takma ad) siz seçersiniz.</li>
                    <li>Metindeki dış bağlantılar "nofollow" olarak yayınlanır.</li>
                    <li>Editör yazım ve düzen düzeltmeleri yapabilir.</li>
                </ul>
            </div></div>
            <?php if ($pts): ?>
            <div class="col-md-6"><div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                <h3 class="h6 fw-bold">Puan koşulları</h3>
                <ul class="fs-7 text-secondary mb-0">
                    <li>Puan, yazınız yayınlandığında tanımlanır; yazı yayından kaldırılırsa geri alınır.</li>
                    <?php if ($hold > 0): ?><li>Kazanılan puan <?= $hold ?> gün sonra harcanabilir.</li><?php endif; ?>
                    <?php if ($needPaid): ?><li>Puan kazanabilmek için ödemesi alınmış en az bir siparişiniz olmalıdır.</li><?php endif; ?>
                    <li>Puanlar nakde çevrilemez, devredilemez; yalnızca Kitapların Efendisi alışverişinde kullanılır.</li>
                    <?php if ($pay): ?><li>Ödemede en az <?= bp_fmt($minS) ?> puan, sipariş ara toplamının (kampanya/kupon sonrası, kargo hariç) en fazla %<?= $pct ?>'i kadar kullanılabilir.</li><?php endif; ?>
                </ul>
                <div class="fs-8 mt-2"><a href="legal.php?p=puan-programi" class="text-danger">Puan Programı Koşulları'nın tamamı</a></div>
            </div></div>
            <?php endif; ?>
        </div>

        <?php if ($pts && !$pay): ?><div class="alert alert-info fs-7">Puanlarla ödeme henüz açık değil; puanlarınız hesabınızda birikir.</div><?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/_bp_foot.php'; ?>
