<?php
/**
 * STOREFRONT: Alt Dükkan (Satıcı / Sahaf Mağazası) Vitrin Sayfası (magaza.php)
 */
require_once __DIR__ . '/config.php';

$slug     = sanitize($_GET['s'] ?? '');
$store_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$store = null;
if ($slug !== '') {
    $store = db_fetch("SELECT * FROM stores WHERE slug = ? AND is_active = 1", [$slug]);
} elseif ($store_id > 0) {
    $store = db_fetch("SELECT * FROM stores WHERE id = ? AND is_active = 1", [$store_id]);
}

$categories = db_fetch_all("SELECT * FROM categories ORDER BY name ASC");

// Eğer belirli bir alt dükkan seçilmişse o dükkanın kitaplarını filtrele ve listele
if ($store) {
    $sid    = (int)$store['id'];
    $cat_id = isset($_GET['cat']) ? (int)$_GET['cat'] : 0;
    $query  = (is_string($_GET['q'] ?? null) ? sanitize($_GET['q']) : '');
    $sort   = sanitize($_GET['sort'] ?? 'newest');
    // Kitap türü bölümü: 'yeni' = yeni (sıfır) kitaplar, 'ikinci' = ikinci el; boş = hepsi
    $kind   = in_array($_GET['tur'] ?? '', ['yeni', 'ikinci'], true) ? $_GET['tur'] : '';

    $where  = ["b.is_active = 1", "b.store_id = ?"];
    $params = [$sid];

    if ($cat_id > 0) {
        $where[]  = "b.category_id = ?";
        $params[] = $cat_id;
    }

    if ($kind === 'yeni') {
        $where[] = book_new_sql('b');
    } elseif ($kind === 'ikinci') {
        $where[] = "(b.condition_text IS NULL OR NOT " . book_new_sql('b') . ")";
    }

    if ($query !== '') {
        require_once __DIR__ . '/_search.php'; // Türkçe harf/aksan duyarsız, kelime kelime
        $sw = search_where($query, 'all', $params);
        if ($sw !== '') $where[] = $sw;
    }

    $where_sql = implode(' AND ', $where);

    $order_sql = "b.id DESC";
    if ($sort === 'price_asc') {
        $order_sql = "b.price ASC, b.id DESC";
    } elseif ($sort === 'price_desc') {
        $order_sql = "b.price DESC, b.id DESC";
    } elseif ($sort === 'title_asc') {
        $order_sql = "b.title ASC";
    }

    $page        = max(1, (int)($_GET['page'] ?? 1));
    $per_page    = 36;
    $total_books = (int)(db_fetch("SELECT COUNT(*) as cnt 
                                   FROM books b 
                                   LEFT JOIN authors a ON b.author_id = a.id 
                                   LEFT JOIN publishers p ON b.publisher_id = p.id 
                                   WHERE {$where_sql}", $params)['cnt'] ?? 0);
    $total_pages = max(1, (int)ceil($total_books / $per_page));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_page;

    $books = db_fetch_all("SELECT b.*, a.name as author_name, p.name as publisher_name, c.name as category_name, s.name as store_name, s.slug as store_slug 
                           FROM books b 
                           LEFT JOIN authors a ON b.author_id = a.id 
                           LEFT JOIN publishers p ON b.publisher_id = p.id 
                           LEFT JOIN categories c ON b.category_id = c.id 
                           LEFT JOIN stores s ON b.store_id = s.id 
                           WHERE {$where_sql} 
                           ORDER BY {$order_sql} 
                           LIMIT {$per_page} OFFSET {$offset}", $params);

    // Bu alt dükkanda kitabı bulunan kategorileri ve adetlerini çek
    $store_categories = db_fetch_all("SELECT c.id, c.name, COUNT(b.id) as book_cnt 
                                      FROM categories c 
                                      JOIN books b ON b.category_id = c.id 
                                      WHERE b.store_id = ? AND b.is_active = 1 
                                      GROUP BY c.id, c.name 
                                      ORDER BY book_cnt DESC, c.name ASC", [$sid]);
    // Yeni / ikinci el kitap sayıları (yeni kitabı olan dükkânda kenar çubuğunda bölüm olarak gösterilir)
    // Seçili kategori varsa sayılar o kategoriye göredir (bölüm bağlantısı kategoriyi korur)
    $kind_counts = db_fetch("SELECT COUNT(*) AS total, SUM(CASE WHEN " . book_new_sql('b') . " THEN 1 ELSE 0 END) AS yeni
                             FROM books b WHERE b.store_id = ? AND b.is_active = 1" . ($cat_id > 0 ? " AND b.category_id = ?" : ''),
                            $cat_id > 0 ? [$sid, $cat_id] : [$sid]);
    // Kategoride yeni kitap yoksa bölüm yine dükkân geneline göre gösterilir (kategorisiz bağlantıyla)
    $kind_cat = $cat_id;
    if ($cat_id > 0 && (int)($kind_counts['yeni'] ?? 0) === 0) {
        $kind_counts = db_fetch("SELECT COUNT(*) AS total, SUM(CASE WHEN " . book_new_sql('b') . " THEN 1 ELSE 0 END) AS yeni
                                 FROM books b WHERE b.store_id = ? AND b.is_active = 1", [$sid]);
        $kind_cat = 0;
    }
    $new_count  = (int)($kind_counts['yeni'] ?? 0);
    $used_count = (int)($kind_counts['total'] ?? 0) - $new_count;
} else {
    $all_stores = db_fetch_all("SELECT s.*, (SELECT COUNT(*) FROM books b WHERE b.store_id = s.id AND b.is_active = 1) as book_count 
                                FROM stores s 
                                WHERE s.is_active = 1 
                                ORDER BY s.id ASC");
    // Satışta kitabı olmayan (yeni açılmış / boş) dükkân listede görünmez; kendi sayfası açık kalır
    $all_stores = array_values(array_filter($all_stores, function ($st) { return (int)$st['book_count'] > 0; }));
}
track_view('store', null, $store['id'] ?? null);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    if ($store) {
        // Ana dükkân (Kitapların Efendisi'nin kendi dükkânı, ör. Yeniçeri Kitabevi) sahaf / ikinci el diye tanıtılmaz
        $m_is_home = (int)$store['id'] === home_store_id();
        $m_head = ['title' => seo_title($store['name'] . ($m_is_home ? '' : ' - Sahaf')), 'description' => seo_description(trim(($store['description'] ?: $store['name'] . ($m_is_home ? ' kitapları' : ' sahaf kitapları')) . ($store['city'] ? ', ' . $store['city'] : '') . ($m_is_home ? '. Sıfır kitaplar kendi stoğumuzdan, Kitapların Efendisi\'nde.' : '. İkinci el ve nadir kitaplar Kitapların Efendisi\'nde.'))), 'canonical' => 'magaza.php?s=' . rawurlencode($store['slug']) . ((int)($_GET['page'] ?? 1) > 1 ? '&page=' . (int)$_GET['page'] : '')];
        if (($_GET['q'] ?? '') !== '' || !empty($_GET['cat']) || !empty($_GET['sort']) || !empty($_GET['tur'])) $m_head['robots'] = 'noindex,follow';
        $m_head['jsonld'] = [jsonld_breadcrumb([['Ana Sayfa', ''], ['Sahaflar', 'magaza.php'], [$store['name'], null]])];
    } else {
        $m_head = ['title' => seo_title('Sahaflar'), 'description' => seo_description('Kitapların Efendisi\'ndeki sahaflar: ikinci el, nadir ve eski basım kitaplar tek adreste. Sahaf vitrinlerini keşfedin.'), 'canonical' => 'magaza.php', 'jsonld' => [jsonld_breadcrumb([['Ana Sayfa', ''], ['Sahaflar', null]])]];
    }
    echo seo_head($m_head);
    ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_v('assets/css/style.css') ?>">
</head>
<body class="store">
    <div class="top-bar py-2 border-bottom border-dark">
        <div class="container d-flex align-items-center justify-content-between">
            <div><i class="bi bi-shop text-danger me-1"></i> Kitapların Efendisi — Sahaf Platformu</div>
            <div class="d-flex gap-3">
                <a href="magaza.php" class="text-white text-decoration-none"><i class="bi bi-grid me-1"></i> Tüm Sahaflar</a>
                <a href="index.php" class="text-white text-decoration-none"><i class="bi bi-house-door me-1"></i> Anasayfa</a>
                <?= customer_nav_link('text-white text-decoration-none') ?>
                <?php if (isset($_SESSION['store_user'])): ?>
                    <a href="satici/" class="text-warning text-decoration-none fw-semibold"><i class="bi bi-shop me-1"></i> Sahaf Paneli</a>
                <?php else: ?>
                    <a href="satici/login.php" class="text-warning text-decoration-none fw-semibold"><i class="bi bi-person-badge me-1"></i> Sahaf Girişi</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <header class="bg-white py-3 border-bottom shadow-sm sticky-top">
        <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
            <a href="index.php" class="navbar-brand text-dark d-flex align-items-center">
                <img src="assets/images/logo_horizontal_light.png?v=4" onerror="this.onerror=null;this.src='assets/images/logo_horizontal.png?v=4'" alt="Kitapların Efendisi" style="height: clamp(52px, 15vw, 80px); max-width: 240px; object-fit: contain;">
            </a>
            <?php if ($store): ?>
                <form action="magaza.php" method="GET" class="flex-grow-1 d-none d-md-block" style="max-width: 520px;">
                    <input type="hidden" name="s" value="<?= e($store['slug']) ?>">
                    <div class="input-group search-bar-group">
                        <input type="text" name="q" class="form-control" value="<?= e($query) ?>" placeholder="<?= e($store['name']) ?> dükkanında kitap veya yazar ara...">
                        <button type="submit" class="btn btn-search"><i class="bi bi-search"></i></button>
                    </div>
                </form>
            <?php endif; ?>
            <button class="btn btn-outline-dark rounded-pill px-3 py-2 fw-bold" data-bs-toggle="offcanvas" data-bs-target="#cartDrawer">
                <i class="bi bi-bag-handle-fill text-danger me-1"></i> Sepetim <span class="badge bg-danger rounded-pill cart-count-badge">0</span>
            </button>
        </div>
    </header>

    <?php if ($store && isset($_SESSION['store_user']) && (int)$_SESSION['store_user']['id'] === (int)$store['id']): ?>
        <div class="bg-warning bg-opacity-10 border-bottom border-warning py-2 text-dark fs-7">
            <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <i class="bi bi-person-check-fill text-warning me-1"></i> Dükkân sahibisiniz: <b><?= e($store['name']) ?></b>
                    <?php if (!empty($store['last_sync_at'])): ?>
                        <span class="text-muted ms-2">(Son Eşitleme: <?= date('d.m.Y H:i', strtotime($store['last_sync_at'])) ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="d-flex gap-2">
                    <form method="POST" action="satici/index.php" class="d-inline" onsubmit="var btn=this.querySelector('button'); btn.disabled=true; btn.innerHTML='<span class=\'spinner-border spinner-border-sm me-1\'></span> Kontrol ediliyor...';">
                        <input type="hidden" name="action" value="sync_nk">
                        <button type="submit" class="btn btn-warning btn-sm fw-bold shadow-sm" title="Aktarım uygulamasındaki &quot;<?= e(NK_SOLD_APP_BUTTON) ?>&quot; taramasına göre satılanları bulur; sonuç Satıcı Paneli'nde gösterilir">
                            <i class="bi bi-lightning-charge-fill me-1"></i> Satılanları Düşür
                        </button>
                    </form>
                    <a href="satici/" class="btn btn-dark btn-sm fw-bold">Sahaf Paneli</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($store): ?>
        <!-- ALT DÜKKAN VİTRİN BAŞLIĞI -->
        <section class="py-4 bg-dark text-white border-bottom border-danger border-3">
            <div class="container">
                <div class="row align-items-center g-3">
                    <div class="col-md-8">
                        <div class="d-flex align-items-center gap-3">
                            <?php if (($m_logo = store_logo_url($store['logo'] ?? '')) !== ''): ?>
                                <div class="bg-white rounded-4 d-flex align-items-center justify-content-center shadow flex-shrink-0" style="width: 84px; height: 84px; overflow: hidden;">
                                    <img src="<?= e($m_logo) ?>" alt="<?= e($store['name']) ?> logosu" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                                </div>
                            <?php else: ?>
                            <div class="bg-danger text-white rounded-4 d-flex align-items-center justify-content-center shadow" style="width: 68px; height: 68px; font-size: 2rem;">
                                <i class="bi bi-shop"></i>
                            </div>
                            <?php endif; ?>
                            <div>
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <span class="badge bg-danger text-white rounded-pill px-3 py-1"><?= $m_is_home ? 'Kitapların Efendisi Dükkânı' : 'Onaylı Sahaf' ?></span>
                                    <?php if (!empty($store['city'])): ?>
                                        <span class="badge bg-secondary bg-opacity-50 text-light rounded-pill px-3 py-1"><i class="bi bi-geo-alt-fill text-danger me-1"></i><?= e($store['city']) ?></span>
                                    <?php endif; ?>
                                    <?php $m_rule = store_ship_rule($store['id']); $m_ship = shipping_options(); $m_ship_min = $m_ship ? min(array_map('floatval', array_column($m_ship, 'price'))) : (float)shipping_cost(0); ?>
                                    <span class="badge <?= $m_rule['mode'] === 'free' ? 'bg-success' : 'bg-secondary bg-opacity-50' ?> text-light rounded-pill px-3 py-1"><i class="bi bi-truck me-1"></i><?= e(ship_rule_text($m_rule, $m_ship_min)) ?></span>
                                </div>
                                <h1 class="h2 fw-extrabold text-white mt-2 mb-1"><?= e($store['name']) ?></h1>
                                <?php if (!empty($store['description'])): ?>
                                    <p class="text-light opacity-75 fs-7 mb-0"><?= e($store['description']) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 text-md-end">
                        <div class="d-inline-block bg-black bg-opacity-50 border border-secondary rounded-4 px-4 py-3 text-center">
                            <div class="display-6 fw-extrabold text-danger lh-1"><?= number_format($total_books, 0, ',', '.') ?></div>
                            <small class="text-light opacity-75 fw-semibold">Satıştaki Eser</small>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php if (trim((string)($store['profile_text'] ?? '')) !== ''): ?>
        <div class="container pt-4">
            <div class="card border-0 shadow-sm rounded-4 p-4" id="saticiProfili">
                <h2 class="h6 fw-bold text-dark mb-3"><i class="bi bi-person-vcard text-danger me-1"></i> Satıcı Profili</h2>
                <div id="spText" class="text-secondary fs-7" style="white-space: pre-line; max-height: 14em; overflow: hidden; position: relative;"><?= e($store['profile_text']) ?></div>
                <button type="button" id="spMore" class="btn btn-link btn-sm text-danger p-0 mt-2 d-none">Devamını göster</button>
            </div>
        </div>
        <script>
        (function () {
            var t = document.getElementById('spText'), b = document.getElementById('spMore');
            if (!t || !b) return;
            if (t.scrollHeight > t.clientHeight + 4) b.classList.remove('d-none');
            b.addEventListener('click', function () {
                var open = t.style.maxHeight === 'none';
                t.style.maxHeight = open ? '14em' : 'none';
                b.textContent = open ? 'Devamını göster' : 'Daha az göster';
            });
        })();
        </script>
        <?php endif; ?>

        <div class="container pt-4">
            <?= condition_guide_html() ?>
        </div>

        <div class="container py-5">
            <div class="row g-4">
                <div class="col-lg-3 col-xl-2">
                    <div class="card border-0 shadow-sm rounded-4 p-4 sticky-top" style="top: 128px;">
                        <h5 class="fw-bold mb-3 text-dark"><i class="bi bi-funnel-fill text-danger me-1"></i> Dükkan İçi Filtre</h5>

                        <form method="GET" action="magaza.php" class="mb-4">
                            <input type="hidden" name="s" value="<?= e($store['slug']) ?>">
                            <?php if ($cat_id > 0): ?>
                                <input type="hidden" name="cat" value="<?= $cat_id ?>">
                            <?php endif; ?>
                            <?php if ($kind !== ''): ?>
                                <input type="hidden" name="tur" value="<?= e($kind) ?>">
                            <?php endif; ?>
                            <div class="mb-2">
                                <label class="form-label fs-7 fw-semibold">Bu Dükkanda Ara</label>
                                <input type="text" name="q" class="form-control" value="<?= e($query) ?>" placeholder="Kitap, yazar, yayınevi...">
                            </div>
                            <div class="mb-3">
                                <label class="form-label fs-7 fw-semibold">Sıralama</label>
                                <select name="sort" class="form-select form-select-sm">
                                    <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>En Yeni Eklenenler</option>
                                    <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Fiyat (Artan)</option>
                                    <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Fiyat (Azalan)</option>
                                    <option value="title_asc" <?= $sort === 'title_asc' ? 'selected' : '' ?>>Kitap Adı (A-Z)</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-danger w-100 btn-sm font-semibold">Uygula</button>
                            <?php if ($query !== '' || $cat_id > 0 || $sort !== 'newest' || $kind !== ''): ?>
                                <a href="magaza.php?s=<?= urlencode($store['slug']) ?>" class="btn btn-outline-secondary w-100 btn-sm mt-2">Filtreyi Temizle</a>
                            <?php endif; ?>
                        </form>

                        <?php if ($new_count > 0): $kind_url = function ($k) use ($store, $kind_cat, $query, $sort) { return 'magaza.php?' . http_build_query(array_filter(['s' => $store['slug'], 'tur' => $k, 'cat' => $kind_cat ?: null, 'q' => $query !== '' ? $query : null, 'sort' => $sort !== 'newest' ? $sort : null])); }; ?>
                            <div class="mb-4">
                                <h6 class="fw-bold fs-7 text-uppercase text-secondary mb-2">Kitap Türü</h6>
                                <div class="list-group list-group-flush fs-7">
                                    <a href="<?= e($kind_url('yeni')) ?>" class="list-group-item px-0 py-1.5 border-0 d-flex justify-content-between align-items-center text-decoration-none <?= $kind === 'yeni' ? 'fw-bold text-success' : 'text-dark' ?>">
                                        <span><i class="bi bi-stars text-success me-1"></i>Yeni Kitaplar</span>
                                        <span class="badge bg-success"><?= $new_count ?></span>
                                    </a>
                                    <?php if ($used_count > 0): ?>
                                        <a href="<?= e($kind_url('ikinci')) ?>" class="list-group-item px-0 py-1.5 border-0 d-flex justify-content-between align-items-center text-decoration-none <?= $kind === 'ikinci' ? 'fw-bold text-danger' : 'text-secondary' ?>">
                                            <span><i class="bi bi-book-half me-1"></i>İkinci El Kitaplar</span>
                                            <span class="badge bg-light text-dark border"><?= $used_count ?></span>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($store_categories)): ?>
                            <div>
                                <h6 class="fw-bold fs-7 text-uppercase text-secondary mb-2">Dükkan Kategorileri</h6>
                                <div class="list-group list-group-flush fs-7" style="max-height: 360px; overflow-y: auto;">
                                    <a href="magaza.php?s=<?= urlencode($store['slug']) ?>" class="list-group-item px-0 py-1.5 border-0 d-flex justify-content-between align-items-center text-decoration-none <?= $cat_id === 0 && $kind === '' ? 'fw-bold text-danger' : 'text-dark' ?>">
                                        <span>Tüm Eserler</span>
                                    </a>
                                    <?php foreach ($store_categories as $sc_cat): ?>
                                        <a href="magaza.php?s=<?= urlencode($store['slug']) ?>&cat=<?= $sc_cat['id'] ?>" class="list-group-item px-0 py-1.5 border-0 d-flex justify-content-between align-items-center text-decoration-none <?= $cat_id === (int)$sc_cat['id'] ? 'fw-bold text-danger' : 'text-secondary' ?>">
                                            <span class="text-truncate me-2"><?= e(category_display_name($sc_cat['name'])) ?></span>
                                            <span class="badge bg-light text-dark border"><?= (int)$sc_cat['book_cnt'] ?></span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-9 col-xl-10">
                    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
                        <h4 class="fw-extrabold text-dark mb-0">
                            <?= e($store['name']) ?> <?= $kind === 'yeni' ? 'Yeni Kitaplar' : ($kind === 'ikinci' ? 'İkinci El Kitaplar' : 'Vitrin Ürünleri') ?>
                            <?php if ($query !== ''): ?>
                                <small class="text-muted fs-6">("<?= e($query) ?>" araması)</small>
                            <?php endif; ?>
                        </h4>
                        <span class="badge bg-light text-dark border px-3 py-2 fs-7"><?= $total_books ?> Eser Listeleniyor</span>
                    </div>

                    <?php if (empty($books)): ?>
                        <div class="text-center py-5 bg-white rounded-4 border shadow-sm">
                            <i class="bi bi-book display-1 text-muted opacity-25 d-block mb-3"></i>
                            <h5>Bu sahafta aramanıza uygun kitap bulunamadı.</h5>
                            <p class="text-muted fs-7">Henüz kitap aktarımı tamamlanmamış olabilir veya filtreyi temizleyerek tüm kitaplara göz atabilirsiniz.</p>
                            <a href="magaza.php?s=<?= urlencode($store['slug']) ?>" class="btn btn-danger font-semibold">Tüm Dükkan Kitaplarını Gör</a>
                        </div>
                    <?php else: ?>
                        <div class="row g-3 row-cols-2 row-cols-sm-3 row-cols-lg-4 row-cols-xl-6">
                            <?php foreach ($books as $b): ?>
                                <div class="col">
                                    <?php include __DIR__ . '/_book_card.php'; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($total_pages > 1): ?>
                            <?php
                            $base_params = $_GET;
                            unset($base_params['page']);
                            $build_page_url = function($p_num) use ($base_params) {
                                $base_params['page'] = $p_num;
                                return 'magaza.php?' . http_build_query($base_params);
                            };
                            ?>
                            <nav aria-label="Sayfalama" class="mt-4 pt-3">
                                <ul class="pagination justify-content-center flex-wrap gap-1">
                                    <?php // İlk sayfada "Önceki", son sayfada "Sonraki" bağlantı değil (aynı sayfaya giden bağlantı olmasın) ?>
                                    <?php if ($page > 1): ?>
                                        <li class="page-item"><a class="page-link rounded-3 text-dark" href="<?= e($build_page_url($page - 1)) ?>" rel="prev">&laquo; Önceki</a></li>
                                    <?php else: ?>
                                        <li class="page-item disabled"><span class="page-link rounded-3">&laquo; Önceki</span></li>
                                    <?php endif; ?>
                                    <?php
                                    $start_p = max(1, $page - 3);
                                    $end_p = min($total_pages, $page + 3);
                                    if ($start_p > 1) {
                                        echo '<li class="page-item"><a class="page-link rounded-3 text-dark" href="' . e($build_page_url(1)) . '">1</a></li>';
                                        if ($start_p > 2) echo '<li class="page-item disabled"><span class="page-link border-0">...</span></li>';
                                    }
                                    for ($i = $start_p; $i <= $end_p; $i++):
                                    ?>
                                        <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                            <a class="page-link rounded-3 <?= $i === $page ? 'bg-danger border-danger text-white' : 'text-dark' ?>" href="<?= e($build_page_url($i)) ?>"><?= $i ?></a>
                                        </li>
                                    <?php endfor;
                                    if ($end_p < $total_pages) {
                                        if ($end_p < $total_pages - 1) echo '<li class="page-item disabled"><span class="page-link border-0">...</span></li>';
                                        echo '<li class="page-item"><a class="page-link rounded-3 text-dark" href="' . e($build_page_url($total_pages)) . '">' . $total_pages . '</a></li>';
                                    }
                                    ?>
                                    <?php if ($page < $total_pages): ?>
                                        <li class="page-item"><a class="page-link rounded-3 text-dark" href="<?= e($build_page_url($page + 1)) ?>" rel="next">Sonraki &raquo;</a></li>
                                    <?php else: ?>
                                        <li class="page-item disabled"><span class="page-link rounded-3">Sonraki &raquo;</span></li>
                                    <?php endif; ?>
                                </ul>
                            </nav>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php else: ?>
        <!-- TÜM ALT DÜKKANLAR LİSTESİ -->
        <div class="container py-5">
            <div class="text-center max-w-xl mx-auto mb-5">
                <span class="badge bg-danger bg-opacity-10 text-danger rounded-pill px-3 py-2 font-bold mb-2"><i class="bi bi-shop me-1"></i> Sahaf & Satıcı Mağazaları</span>
                <h1 class="fw-extrabold text-dark">Sahaflar</h1>
                <p class="text-muted">Kitapların Efendisi bünyesinde satış yapan anlaşmalı sahaflar ve özel koleksiyon dükkanları.</p>
                <a href="satici/kayit.php" class="btn btn-outline-danger rounded-pill px-4 fw-bold"><i class="bi bi-shop-window me-1"></i> Siz de sahaf olun — Dükkân açın</a>
            </div>

            <div class="row g-4">
                <?php foreach ($all_stores as $st): ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="card border-0 shadow-sm rounded-4 h-100 p-4 d-flex flex-column justify-content-between">
                            <div>
                                <div class="d-flex align-items-center gap-3 mb-3">
                                    <?php if (($st_logo = store_logo_url($st['logo'] ?? '')) !== ''): ?>
                                    <div class="bg-white border rounded-3 d-flex align-items-center justify-content-center flex-shrink-0" style="width: 52px; height: 52px; overflow: hidden;">
                                        <img src="<?= e($st_logo) ?>" alt="<?= e($st['name']) ?> logosu" style="max-width: 100%; max-height: 100%; object-fit: contain;" loading="lazy">
                                    </div>
                                    <?php else: ?>
                                    <div class="bg-danger bg-opacity-10 text-danger rounded-3 d-flex align-items-center justify-content-center" style="width: 52px; height: 52px; font-size: 1.5rem;">
                                        <i class="bi bi-shop"></i>
                                    </div>
                                    <?php endif; ?>
                                    <div>
                                        <h5 class="fw-bold text-dark mb-0"><?= e($st['name']) ?></h5>
                                        <?php if (!empty($st['city'])): ?>
                                            <small class="text-muted"><i class="bi bi-geo-alt-fill text-danger me-1"></i><?= e($st['city']) ?></small>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <p class="text-secondary fs-7 mb-3"><?= e($st['description'] ?: 'Nadir ve ikinci el kitap koleksiyonu.') ?></p>
                            </div>
                            <div class="d-flex align-items-center justify-content-between pt-3 border-top">
                                <span class="badge bg-light text-dark border px-3 py-2"><i class="bi bi-book text-danger me-1"></i> <?= (int)$st['book_count'] ?> Eser</span>
                                <a href="magaza.php?s=<?= urlencode($st['slug']) ?>" class="btn btn-danger btn-sm rounded-pill px-3 fw-bold">
                                    Dükkanı Ziyaret Et <i class="bi bi-arrow-right ms-1"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="card border-0 bg-danger bg-opacity-10 rounded-4 p-4 mt-5 text-center">
                <h2 class="h5 fw-bold text-dark mb-2">Sahafınızı Kitapların Efendisi'ne taşıyın</h2>
                <p class="text-secondary fs-7 mb-3">Başvurunuzu yapın; onaylandığında kendi dükkân sayfanız açılır, kitaplarınızı tek tek, Excel ile veya NadirKitap'tan aktararak ekleyebilirsiniz.</p>
                <div><a href="satici/kayit.php" class="btn btn-danger rounded-pill px-4 fw-bold">Sahaf Başvurusu Yap <i class="bi bi-arrow-right ms-1"></i></a></div>
            </div>
        </div>
    <?php endif; ?>

    <div class="offcanvas offcanvas-end rounded-start-4" tabindex="-1" id="cartDrawer">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title fw-bold"><i class="bi bi-bag-fill text-danger me-2"></i> Alışveriş Sepetim</h5>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-4 d-flex flex-column">
            <div id="cartDrawerList" class="flex-grow-1"></div>
            <div class="border-top pt-3 mt-auto">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <span class="fw-bold text-dark">Toplam Tutar:</span>
                    <span class="fs-4 fw-extrabold text-danger" id="cartDrawerTotal">₺0,00</span>
                </div>
                <a href="checkout.php" class="btn btn-danger w-100 py-2.5 fw-bold rounded-3 shadow">Sepeti Onayla ve Öde <i class="bi bi-arrow-right ms-1"></i></a>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= asset_v('assets/js/app.js') ?>"></script>
    <?= track_script() ?>
</body>
</html>
