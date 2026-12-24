<?php
/**
 * KİTAPLARIN EFENDİSİ - MÜŞTERİ VİTRİNI (STOREFRONT) HOMEPAGE
 */
require_once __DIR__ . '/config.php';

$settings_rows = db_fetch_all("SELECT * FROM settings");
$site = [];
foreach ($settings_rows as $row) {
    $site[$row['setting_key']] = $row['setting_value'];
}


$home_scope = showcase_home_scope(); // varsayılan karışık: ana mağaza + açık sahaflar; Site Ayarları'ndan yalnızca ana mağazaya alınabilir
// Bölümler sıra numarasına göre; her biri elle eklenenler + kurala göre otomatik kitaplarla dolar (boş bölüm gösterilmez)
$showcases = db_fetch_all("SELECT * FROM showcases WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
$showcase_books = [];
$GLOBALS['showcase_shown'] = [];
// Sahaflardan yeni eklenenler, dergiler, sahaf şeridi ve kategori kartları (15 dk önbellekli)
require_once __DIR__ . '/_home_sections.php';
$home_sec = home_sections_data();
// Üstteki "Sahaflardan Yeni Eklenenler" şeridindeki kitaplar vitrinlerde mümkünse tekrarlanmaz
foreach ($home_sec['store_books'] as $hb) $GLOBALS['showcase_shown'][(int)$hb['id']] = true;
foreach ($showcases as $sc) {
    $showcase_books[$sc['id']] = showcase_books($sc, $home_scope);
}
$showcases = array_values(array_filter($showcases, function ($sc) use ($showcase_books) { return !empty($showcase_books[$sc['id']]); }));
$first_showcase_id = $showcases ? (int)$showcases[0]['id'] : 0;

$collections = db_fetch_all("SELECT * FROM collections ORDER BY id ASC");
$collection_books = [];
foreach ($collections as $col) {
    $c_books = db_fetch_all("SELECT b.*, a.name as author_name 
                             FROM books b 
                             JOIN book_collection bc ON b.id = bc.book_id 
                             LEFT JOIN authors a ON b.author_id = a.id 
                             WHERE bc.collection_id = ? AND b.is_active = 1{$home_scope} 
                             LIMIT 4", [$col['id']]);
    $collection_books[$col['id']] = $c_books;
}
// Sağdaki öne çıkan kitap: "Seçtiklerimiz" vitrininden, yoksa en yeni indirimli, yoksa en yeni kitap (sabit örnek metin yerine gerçek ürün)
$featured_sql = "SELECT b.*, a.name as author_name FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.is_active = 1 AND b.stock > 0{$home_scope}";
// "Seçtiklerimiz" bölümünün (yoksa ilk bölümün) ilk kitabı
$featured = null;
foreach ($showcases as $sc) {
    if ($sc['slug'] === 'sectiklerimiz' && $showcase_books[$sc['id']]) { $featured = $showcase_books[$sc['id']][0]; break; }
}
if (!$featured && $showcases) $featured = $showcase_books[$showcases[0]['id']][0];
$featured = $featured
    ?: db_fetch($featured_sql . " AND b.old_price > b.price ORDER BY b.id DESC LIMIT 1")
    ?: db_fetch($featured_sql . " ORDER BY b.id DESC LIMIT 1");
// Kitabı olmayan koleksiyonlar gösterilmez
$collections = array_values(array_filter($collections, function ($col) use ($collection_books) { return !empty($collection_books[$col['id']]); }));
$blog_home_posts = blog_home_posts(3);
track_view('home');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= seo_head([
        'title'       => mb_strlen($site['site_title'] ?? '', 'UTF-8') > 0 && mb_strlen($site['site_title'], 'UTF-8') <= 60 ? $site['site_title'] : seo_title('Kitabın Güvenli ve Hızlı Adresi'),
        'description' => seo_description($site['site_description'] ?? 'Roman, tarih, dünya klasikleri, felsefe ve çocuk kitapları uygun fiyatlarla Kitapların Efendisi\'nde.'),
        'canonical'   => '',
        'jsonld'      => [jsonld_home()],
    ]) ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_v('assets/css/style.css') ?>">
    <?php if ($blog_home_posts): ?><link rel="stylesheet" href="<?= asset_v('assets/css/blog.css') ?>"><?php endif; ?>
</head>
<body class="store">

    <!-- 1. ÜST BİLGİ ÇUBUĞU -->
    <div class="top-bar py-2 border-bottom border-dark">
        <div class="container d-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-3">
                <span class="d-none d-sm-inline text-nowrap"><i class="bi bi-geo-alt-fill text-danger me-1"></i> Etimesgut / Ankara</span>
                <span class="d-none d-md-inline"><i class="bi bi-telephone-fill text-danger me-1"></i> Müşteri Destek: <?= e($site['site_phone'] ?? '0312 245 00 00') ?></span>
                <span class="d-none d-lg-inline text-warning"><i class="bi bi-truck me-1"></i> <?= format_price($site['shipping_free_limit'] ?? 350) ?> ve Üzeri Ücretsiz Kargo!</span>
            </div>
            <div class="d-flex align-items-center justify-content-end flex-wrap column-gap-3 row-gap-1 fs-7 text-nowrap">
                <a href="siparis-takip.php"><i class="bi bi-truck me-1"></i>Sipariş Takip</a>
                <a href="legal.php?p=teslimat-iade" class="d-none d-md-inline">Teslimat Şartları</a>
                <a href="legal.php?p=gizlilik" class="d-none d-md-inline">Gizlilik Politikası</a>
                <a href="contact.php" class="d-none d-md-inline">İletişim</a>
                <?= customer_nav_link() ?>
                <?php if (isset($_SESSION['store_user'])): ?>
                    <a href="satici/" class="text-warning font-semibold"><i class="bi bi-shop"></i> Sahaf Paneli (<?= e($_SESSION['store_user']['name']) ?>)</a>
                <?php else: ?>
                    <a href="satici/login.php" class="text-warning font-semibold"><i class="bi bi-shop"></i> Sahaf Girişi</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- 2. ANA HEADER & ARAMA ÇUBUĞU & SEPET WIDGET -->
    <header class="bg-white py-3 border-bottom sticky-top shadow-sm">
        <div class="container">
            <div class="row align-items-center g-3">
                <div class="col-6 col-lg-3">
                    <a href="index.php" class="navbar-brand text-dark d-flex align-items-center">
                        <img src="assets/images/logo_horizontal_light.png?v=4" onerror="this.onerror=null;this.src='assets/images/logo_horizontal.png?v=4'" alt="Kitapların Efendisi" style="height: clamp(52px, 15vw, 80px); max-width: 240px; object-fit: contain;">
                    </a>
                </div>

                <div class="col-12 col-lg-6 order-3 order-lg-2">
                    <form action="category.php" method="GET">
                        <div class="input-group search-bar-group">
                            <input type="text" name="q" class="form-control" placeholder="Kitap adı, Yazar veya Yayınevi ara..." required>
                            <select name="type" class="form-select" style="max-width: 150px;">
                                <option value="all">Tümünde</option>
                                <option value="book">Kitap Adı</option>
                                <option value="author">Yazar</option>
                                <option value="publisher">Yayınevi</option>
                            </select>
                            <button type="submit" class="btn btn-search">
                                <i class="bi bi-search"></i>
                            </button>
                        </div>
                    </form>
                </div>

                <div class="col-6 col-lg-3 text-end order-2 order-lg-3">
                    <div class="d-inline-flex align-items-center gap-2">
                        <button class="btn btn-outline-dark position-relative rounded-pill px-3 py-2 fw-bold d-flex align-items-center gap-2 border-secondary" data-bs-toggle="offcanvas" data-bs-target="#cartDrawer">
                            <i class="bi bi-bag-handle-fill text-danger fs-5"></i>
                            <span class="d-none d-sm-inline">Sepetim</span>
                            <span class="badge bg-danger rounded-pill cart-count-badge">0</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <?php $nav_active = 'home'; include __DIR__ . '/_cat_nav.php'; ?>

    <!-- 4. HERO BANNER -->
    <section class="py-4">
        <div class="container">
            <div class="row g-4 align-items-stretch">
                <div class="col-lg-8">
                    <div class="card border-0 rounded-4 overflow-hidden shadow-lg text-white h-100 position-relative" style="background: linear-gradient(135deg, #13233d 0%, #1e3a64 100%); min-height: 280px;">
                        <div class="card-body p-4 p-md-5 d-flex flex-column justify-content-center" style="max-width: 550px;">
                            <span class="badge bg-danger rounded-pill px-3 py-2 w-auto me-auto mb-3 fw-bold"><i class="bi bi-fire me-1"></i> Etimesgut Şubesi Özel</span>
                            <h1 class="display-6 fw-extrabold text-white mb-2">Okuma Tutkunlarına Özel Fırsatlar!</h1>
                            <p class="text-light opacity-75 mb-4 fs-6">Klasik romanlar, tarih serileri ve dünya edebiyatının başyapıtlarında cazip fiyat avantajları.</p>
                            <div>
                                <a href="#showcase_<?= $first_showcase_id ?: 1 ?>" class="btn btn-danger btn-lg rounded-pill px-4 fw-bold shadow-lg">
                                    <i class="bi bi-bag-fill me-1"></i> Vitrindekileri Keşfet
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card border-0 rounded-4 bg-dark text-white p-4 shadow-lg h-100 d-flex flex-column justify-content-between">
                        <div>
                            <div class="d-flex align-items-center justify-content-between">
                                <span class="badge bg-danger text-white font-bold rounded-pill px-3 py-1">Günün Fırsatı</span>
                                <i class="bi bi-clock-history fs-4 text-danger"></i>
                            </div>
                            <?php if ($featured): ?>
                                <h2 class="h4 fw-bold mt-3 mb-1">Haftanın Seçilmiş Eseri</h2>
                                <a href="<?= e(book_path($featured)) ?>" class="text-white text-decoration-none d-block fw-semibold mb-1"><?= e($featured['title']) ?></a>
                                <p class="fs-7 text-secondary mb-0"><?= e($featured['author_name'] ?? '') ?></p>
                            <?php else: ?>
                                <h2 class="h4 fw-bold mt-3 mb-2">Sahaflarımızı Keşfedin</h2>
                                <p class="fs-7 text-secondary">İkinci el, nadir ve eski basım kitaplar sahaf vitrinlerinde.</p>
                            <?php endif; ?>
                        </div>
                        <div class="pt-3 border-top border-secondary">
                            <?php if ($featured): ?>
                                <span class="fs-4 fw-extrabold text-danger"><?= format_price($featured['price']) ?></span>
                                <?php if (!empty($featured['old_price']) && $featured['old_price'] > $featured['price']): ?>
                                    <span class="fs-7 text-muted text-decoration-line-through ms-2"><?= format_price($featured['old_price']) ?></span>
                                <?php endif; ?>
                                <a href="<?= e(book_path($featured)) ?>" class="btn btn-sm btn-danger rounded-pill px-3 ms-2">İncele</a>
                            <?php else: ?>
                                <a href="magaza.php" class="btn btn-sm btn-danger rounded-pill px-3">Sahaflar</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- SAHAF-BLOK -->
    <?php
    // Yatay kitap şeridi (sahaflardan yeni eklenenler, dergiler)
    $home_strip = function (string $id, string $icon, string $title, string $sub, array $books, string $url) {
        if (!$books) return;
        ?>
        <section class="py-4 home-strip" id="<?= e($id) ?>">
            <div class="container">
                <div class="d-flex align-items-end justify-content-between mb-3 gap-2">
                    <div>
                        <h2 class="section-title h3 mb-0"><i class="bi <?= e($icon) ?> text-danger me-2"></i><?= e($title) ?></h2>
                        <?php if ($sub !== ''): ?><small class="text-muted"><?= e($sub) ?></small><?php endif; ?>
                    </div>
                    <a href="<?= e($url) ?>" class="btn btn-sm btn-outline-dark rounded-pill px-3 font-semibold flex-shrink-0">Tümünü Gör</a>
                </div>
                <div class="d-flex gap-3 overflow-x-auto pb-3 scrollbar-custom">
                    <?php foreach ($books as $b): ?>
                        <div style="min-width: 170px; max-width: 185px;">
                            <?php include __DIR__ . '/_book_card.php'; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php
    };
    $home_strip('sahaflardan', 'bi-stars', 'Sahaflardan Yeni Eklenenler', 'İkinci el ve nadir kitaplar, sahaflarımızın raflarından', $home_sec['store_books'], 'category.php?satici=sahaf&sirala=yeni');
    ?>

    <!-- SAHAFLAR: logolu yuvarlak şerit -->
    <?php if ($home_sec['stores']): ?>
    <section class="py-4 bg-white border-top border-bottom">
        <div class="container">
            <div class="d-flex align-items-end justify-content-between mb-3 gap-2">
                <div>
                    <h2 class="section-title h3 mb-0"><i class="bi bi-shop text-danger me-2"></i>Sahaflar</h2>
                    <small class="text-muted"><?= count($home_sec['stores']) ?> sahaf, her biri kendi vitrininde</small>
                </div>
                <a href="magaza.php" class="btn btn-sm btn-outline-dark rounded-pill px-3 font-semibold flex-shrink-0">Tüm Sahaflar</a>
            </div>
            <div class="store-rail position-relative">
                <button type="button" class="store-rail-btn store-rail-prev d-none d-md-flex" aria-label="Önceki sahaflar"><i class="bi bi-chevron-left"></i></button>
                <div class="store-rail-track scrollbar-custom">
                    <?php foreach ($home_sec['stores'] as $st): $st_logo = store_logo_url($st['logo'] ?? ''); ?>
                        <a href="magaza.php?s=<?= urlencode($st['slug']) ?>" class="store-rail-item text-decoration-none" title="<?= e($st['name']) ?> · <?= number_format((int)$st['book_count'], 0, ',', '.') ?> kitap">
                            <span class="store-rail-ring">
                                <?php if ($st_logo !== ''): ?>
                                    <img src="<?= e($st_logo) ?>" alt="<?= e($st['name']) ?> logosu" loading="lazy" width="96" height="96">
                                <?php else: ?>
                                    <span class="store-rail-initials"><?= e(home_store_initials((string)$st['name'])) ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="store-rail-name"><?= e($st['name']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="store-rail-btn store-rail-next d-none d-md-flex" aria-label="Sonraki sahaflar"><i class="bi bi-chevron-right"></i></button>
            </div>
        </div>
    </section>
    <script>
    (function () {
        var rail = document.currentScript.previousElementSibling.querySelector('.store-rail');
        if (!rail) return;
        var t = rail.querySelector('.store-rail-track');
        rail.querySelector('.store-rail-prev').addEventListener('click', function () { t.scrollBy({ left: -t.clientWidth * 0.8, behavior: 'smooth' }); });
        rail.querySelector('.store-rail-next').addEventListener('click', function () { t.scrollBy({ left: t.clientWidth * 0.8, behavior: 'smooth' }); });
    })();
    </script>
    <?php endif; ?>
    <!-- /SAHAF-BLOK -->

    <!-- KE-VITRIN-BASLA -->
    <!-- 5. DİNAMİK ÜRÜN VİTRİNLERİ -->
    <?php foreach ($showcases as $sc): ?>
        <?php 
        $books = $showcase_books[$sc['id']] ?? []; 
        if (empty($books)) continue;
        ?>
        <section class="py-4" id="showcase_<?= $sc['id'] ?>">
            <div class="container">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h3 class="section-title">
                        <i class="bi <?= e($sc['icon']) ?> text-danger me-2"></i> <?= e($sc['title']) ?>
                    </h3>
                    <a href="<?= e(showcase_view_all_url($sc)) ?>" class="btn btn-sm btn-outline-dark rounded-pill px-3 font-semibold">Tümünü Gör</a>
                </div>

                <?php if ($sc['type'] === 'scroll'): ?>
                    <div class="d-flex gap-3 overflow-x-auto pb-3 scrollbar-custom">
                        <?php foreach ($books as $b): ?>
                            <div style="min-width: 170px; max-width: 185px;">
                                <?php include __DIR__ . '/_book_card.php'; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="row g-3 row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-5 row-cols-xl-6">
                        <?php foreach ($books as $b): ?>
                            <div class="col">
                                <?php include __DIR__ . '/_book_card.php'; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <!-- KE-VITRIN-BITIS -->

    <!-- SAHAF-BLOK -->
    <?php $home_strip('dergiler', 'bi-newspaper', 'Dergiler', 'Eski sayılar, koleksiyonluk dergiler', $home_sec['magazines'], $home_sec['magazine_url'] ?: 'category.php'); ?>

    <!-- KATEGORİ KARTLARI: alt kategorilerle -->
    <?php if ($home_sec['cat_cards']): ?>
    <section class="py-5">
        <div class="container">
            <h2 class="section-title h3 mb-4"><i class="bi bi-grid-3x3-gap-fill text-danger me-2"></i>Kategorileri Keşfedin</h2>
            <div class="row g-3 row-cols-1 row-cols-sm-2 row-cols-lg-4">
                <?php foreach ($home_sec['cat_cards'] as $cc): $ccat = $cc['cat']; ?>
                    <div class="col">
                        <div class="cat-card h-100">
                            <a href="<?= e(category_path($ccat)) ?>" class="cat-card-head text-decoration-none">
                                <span class="cat-card-covers">
                                    <?php $cc_pos = [1 => [1], 2 => [0, 2], 3 => [0, 1, 2]][count($cc['covers'])] ?? []; ?>
                                    <?php foreach (array_values($cc['covers']) as $ci => $cv): ?>
                                        <?= cover_picture($cv['cover_image'], $cv['title'] . ' kitap kapağı', 'cat-card-cover cat-card-cover-' . ($cc_pos[$ci] ?? 1), 70, 100, true) ?>
                                    <?php endforeach; ?>
                                    <?php if (!$cc['covers']): ?><i class="bi <?= e(($ccat['icon'] ?? '') ?: 'bi-book') ?> text-danger fs-1"></i><?php endif; ?>
                                </span>
                                <span class="cat-card-title"><?= e($ccat['name']) ?></span>
                                <span class="cat-card-count"><?= number_format((int)$ccat['book_count'], 0, ',', '.') ?> kitap</span>
                            </a>
                            <?php if ($cc['subs']): ?>
                                <ul class="cat-card-subs list-unstyled mb-0">
                                    <?php foreach ($cc['subs'] as $sub): ?>
                                        <li><a href="<?= e(category_path($sub)) ?>"><span><?= e($sub['name']) ?></span><i class="bi bi-arrow-right"></i></a></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <a href="<?= e(category_path($ccat)) ?>" class="cat-card-more">Daha Fazla</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- /SAHAF-BLOK -->

    <!-- BLOGDAN SON YAZILAR (yayında yazı yoksa hiç görünmez) -->
    <?= blog_home_section($blog_home_posts) ?>

    <!-- 6. TEMATİK KOLEKSİYONLAR -->
    <?php if ($collections): ?>
    <section class="py-5 bg-white border-top border-bottom">
        <div class="container">
            <div class="text-center max-w-xl mx-auto mb-5">
                <span class="badge bg-danger bg-opacity-10 text-danger rounded-pill px-3 py-2 font-bold mb-2">Özel Raf Seçkileri</span>
                <h2 class="fw-extrabold text-dark">Tematik Koleksiyonlar</h2>
                <p class="text-muted">Özel temalara, yazarlara ve serilere göre özenle kürate edilmiş kitap rafları.</p>
            </div>

            <div class="row g-4">
                <?php foreach ($collections as $col): ?>
                    <div class="col-md-6">
                        <div class="collection-card">
                            <span class="badge bg-danger text-white font-bold mb-2"><?= e($col['badge_text']) ?></span>
                            <h3 class="fw-bold text-white mb-2"><?= e($col['title']) ?></h3>
                            <p class="text-light opacity-75 fs-7 mb-4"><?= e($col['description']) ?></p>
                            
                            <div class="row g-2">
                                <?php 
                                $c_books = $collection_books[$col['id']] ?? []; 
                                foreach ($c_books as $cb):
                                ?>
                                    <div class="col-6 col-sm-3">
                                        <div class="bg-white p-2 rounded-3 text-dark text-center h-100 shadow-sm border border-danger">
                                            <div class="fw-bold fs-8 text-truncate mb-1"><?= e($cb['title']) ?></div>
                                            <div class="text-danger fw-extrabold fs-7"><?= format_price($cb['price']) ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <?php endif; ?>

    <?php include __DIR__ . '/_site_footer.php'; ?>
