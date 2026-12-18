<?php
/**
 * STOREFRONT: Category Listing Page (category.php)
 */
require_once __DIR__ . '/config.php';

$cat_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$slug   = trim((string)($_GET['slug'] ?? ''));
$query  = (is_string($_GET['q'] ?? null) ? sanitize($_GET['q']) : '');
$type   = sanitize($_GET['type'] ?? 'all');
$category = null;

if ($slug !== '') {
    $category = db_fetch("SELECT * FROM categories WHERE slug = ?", [$slug]);
    if (!$category) {
        // Eski / değişmiş kategori adresi: kategoriye, olmazsa kitaba, o da olmazsa ana sayfaya kalıcı yönlendirme
        $moved = slug_redirect_target('category', $slug);
        $target = $moved ? db_fetch("SELECT id, slug FROM categories WHERE id = ?", [$moved]) : legacy_find_category($slug);
        if ($target) redirect_301(category_path($target));
        $book_target = legacy_find_book($slug);
        if ($book_target) redirect_301(book_path($book_target));
        redirect_301('');
    }
    $cat_id = (int)$category['id'];
} elseif ($cat_id > 0) {
    $category = db_fetch("SELECT * FROM categories WHERE id = ?", [$cat_id]);
    if (!$category) {
        require __DIR__ . '/404.php';
        exit;
    }
    if ($query === '') {
        // category.php?id=5 → /kategori/roman (sayfa numarası korunur)
        $page_q = (int)($_GET['page'] ?? 1) > 1 ? '?page=' . (int)$_GET['page'] : '';
        redirect_301(category_path($category) . $page_q);
    }
}

// Numarayla kalmış (NadirKitap) kategoride ziyaretçiye tablodaki ad gösterilir
if ($category) $category['name'] = category_display_name($category['name']);

$where = ["b.is_active = 1"];
$params = [];

// Satıcı filtresi: yalnızca Kitapların Efendisi'nin kendi kitapları ya da yalnızca sahaf (ikinci el) kitapları
$seller = in_array($_GET['satici'] ?? '', ['yeniceri', 'sahaf'], true) ? $_GET['satici'] : '';
// Ana dükkân (Kitapların Efendisi kitaplarının taşındığı dükkân) ana mağazadan sayılır
$house_sql = house_books_sql('b');
if ($seller === 'yeniceri') $where[] = $house_sql;
if ($seller === 'sahaf') $where[] = "NOT {$house_sql}";

// Sıralama: boş = önerilen (önce Kitapların Efendisi, sonra sahaflar; en yeni önce)
/** Türkçe alfabeye göre sıralama anahtarı (ç c'den, ğ g'den, ı h'den, ö o'dan, ş s'den, ü u'dan sonra; büyük/küçük harf ayrımsız) */
function tr_sort_sql($col) {
    $map = ['İ' => 'i', 'I' => 'h~', 'ı' => 'h~', 'Ç' => 'c~', 'ç' => 'c~', 'Ğ' => 'g~', 'ğ' => 'g~', 'Ö' => 'o~', 'ö' => 'o~', 'Ş' => 's~', 'ş' => 's~', 'Ü' => 'u~', 'ü' => 'u~'];
    $sql = $col;
    foreach ($map as $from => $to) $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
    return "LOWER({$sql})";
}
$sort_options = [
    ''             => 'Önerilen',
    'yeni'         => 'En yeni eklenen',
    'fiyat-artan'  => 'Fiyat (artan)',
    'fiyat-azalan' => 'Fiyat (azalan)',
    'indirim'      => 'İndirim oranı',
    'ad'           => 'Kitap adı (A-Z)',
];
$sort = is_string($_GET['sirala'] ?? null) && isset($sort_options[$_GET['sirala']]) ? $_GET['sirala'] : '';
$order_sql = [
    ''             => ($seller === '' ? "(CASE WHEN {$house_sql} THEN 1 ELSE 0 END) DESC, " : '') . "b.id DESC",
    'yeni'         => "b.id DESC",
    'fiyat-artan'  => "b.price ASC, b.id DESC",
    'fiyat-azalan' => "b.price DESC, b.id DESC",
    'indirim'      => "CASE WHEN b.old_price > b.price AND b.old_price > 0 THEN (b.old_price - b.price) * 1.0 / b.old_price ELSE 0 END DESC, b.id DESC",
    'ad'           => tr_sort_sql('b.title') . " ASC, b.id DESC",
][$sort];

if ($cat_id > 0) {
    // Alt kategorilerin kitapları da listelenir (ör. Edebiyat sayfasında Roman, Şiir...)
    $cat_ids = category_with_children_ids($cat_id);
    $where[] = "b.category_id IN (" . implode(',', array_fill(0, count($cat_ids), '?')) . ")";
    $params = array_merge($params, $cat_ids);
}

if ($query !== '') {
    // Türkçe harf/aksan duyarsız, kelime kelime arama (_search.php): "ismet özel" → "İsmet Özel"
    require_once __DIR__ . '/_search.php';
    $sw = search_where($query, $type, $params);
    if ($sw !== '') $where[] = $sw;
}

$where_sql = implode(' AND ', $where);

$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 36;
// Toplam ve Kitapların Efendisi kitapları tek taramada sayılır (arama her satırda metin sadeleştirdiği için)
$cnt_row = db_fetch("SELECT COUNT(*) as cnt, SUM(CASE WHEN {$house_sql} THEN 1 ELSE 0 END) as yc
                               FROM books b 
                               LEFT JOIN authors a ON b.author_id = a.id 
                               LEFT JOIN publishers p ON b.publisher_id = p.id 
                               WHERE {$where_sql}", $params);
$total_books = (int)($cnt_row['cnt'] ?? 0);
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
// Satıcı düğmelerinde sonuç sayıları; 'Tümü'nde önce Kitapların Efendisi kitapları, sonra sahaflar (ayrı başlıkla)
$seller_counts = ['' => $total_books];
if ($seller === '') {
    $yc = (int)($cnt_row['yc'] ?? 0);
    $seller_counts['yeniceri'] = $yc;
    $seller_counts['sahaf'] = $total_books - $yc;
}

$all_categories = nav_categories();
track_view('category');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    $page_suffix = $page > 1 ? '?page=' . $page : '';
    if ($query !== '') {
        $head = ['title' => seo_title('"' . $query . '" Arama Sonuçları'), 'description' => seo_description('"' . $query . '" araması için ' . $total_books . ' kitap bulundu.'), 'canonical' => 'category.php?q=' . rawurlencode($query), 'robots' => 'noindex,follow'];
        $crumbs = [['Ana Sayfa', ''], ['Arama: ' . $query, null]];
    } elseif ($category) {
        $cat_desc = trim((string)$category['meta_description']) !== '' ? $category['meta_description']
            : (trim((string)$category['description']) !== '' ? $category['description'] : $category['name'] . ' kitapları: ' . $total_books . ' eser, en uygun fiyatlarla.');
        $head = ['title' => seo_title($category['name'] . ' Kitapları'), 'description' => seo_description($cat_desc), 'canonical' => category_path($category) . $page_suffix];
        if (is_numeric_category_name($category['name'])) $head['robots'] = 'noindex,follow';
        $crumbs = [['Ana Sayfa', ''], [$category['name'], null]];
    } else {
        $head = ['title' => seo_title('Tüm Kitaplar' . ($page > 1 ? ' - Sayfa ' . $page : '')), 'description' => seo_description('Kitapların Efendisi kitap kataloğu: roman, tarih, felsefe, dünya klasikleri ve çocuk kitapları dahil ' . $total_books . ' eser.'), 'canonical' => 'category.php' . $page_suffix];
        $crumbs = [['Ana Sayfa', ''], ['Tüm Kitaplar', null]];
    }
    if ($category && $page > 1) $head['title'] = seo_title($category['name'] . ' Kitapları - Sayfa ' . $page);
    if ($sort !== '') $head['robots'] = 'noindex,follow'; // sıralanmış kopyalar dizine girmez (kanonik sırasız sayfa)
    $page_base = $query !== '' ? null : ($category ? category_path($category) : 'category.php');
    if ($page_base !== null) {
        if ($page > 1) $head['prev'] = $page_base . ($page > 2 ? '?page=' . ($page - 1) : '');
        if ($page < $total_pages) $head['next'] = $page_base . '?page=' . ($page + 1);
    }
    $head['jsonld'] = [jsonld_breadcrumb($crumbs)];
    echo seo_head($head);
    ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_v('assets/css/style.css') ?>">
</head>
<body class="store">
    <?php $header_active = $cat_id; include __DIR__ . '/_site_header.php'; ?>

    <div class="container py-3 py-lg-5">
        <div class="row g-3 g-lg-4">
            <div class="col-lg-3 col-xl-2">
                <?php // Telefonda filtre ve 200+ kategori listesi kapalı başlar; sonuçlar ekranın üstünde görünür ?>
                <button class="btn btn-outline-danger w-100 d-lg-none fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#filtreKutu" aria-expanded="false" aria-controls="filtreKutu">
                    <i class="bi bi-funnel-fill me-1"></i> Filtrele ve Kategoriler
                </button>
                <style>@media (min-width: 992px) { .filtre-kart { top: 100px; } }</style>
                <div class="collapse d-lg-block mt-2 mt-lg-0" id="filtreKutu">
                <div class="card border-0 shadow-sm rounded-4 p-4 sticky-lg-top filtre-kart">
                    <h5 class="fw-bold mb-3 text-dark d-none d-lg-block"><i class="bi bi-funnel-fill text-danger me-1"></i> Filtrele</h5>

                    <form method="GET" action="category.php" class="mb-4">
                        <div class="mb-3">
                            <label class="form-label fs-7 fw-semibold">Kelime Ara</label>
                            <input type="text" name="q" class="form-control" value="<?= e($query) ?>" placeholder="Kitap veya yazar...">
                        </div>
                        <button type="submit" class="btn btn-danger w-100 btn-sm font-semibold">Sonuçları Getir</button>
                    </form>

                    <div class="mb-4">
                        <h6 class="fw-bold fs-7 text-uppercase text-secondary mb-2">Kategoriler</h6>
                        <div class="list-group list-group-flush fs-7">
                            <a href="category.php" class="list-group-item px-0 py-1 border-0 text-decoration-none <?= $cat_id === 0 ? 'fw-bold text-danger' : 'text-dark' ?>">Tüm Kategoriler</a>
                            <?php foreach ($all_categories as $c): ?>
                                <a href="<?= e(category_path($c)) ?>" class="list-group-item px-0 py-1 border-0 text-decoration-none <?= $cat_id === $c['id'] ? 'fw-bold text-danger' : 'text-secondary' ?>">
                                    <?= e($c['name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                </div>
            </div>

            <div class="col-lg-9 col-xl-10">
                <div class="mb-2"><?= breadcrumb_html($crumbs) ?></div>
                <div class="d-flex align-items-center justify-content-between mb-3 gap-2 flex-wrap">
                    <h1 class="h4 fw-extrabold text-dark mb-0">
                        <?php if (!empty($query)): ?>
                            "<?= e($query) ?>" Arama Sonuçları
                        <?php elseif ($category): ?>
                            <?= e($category['name']) ?> Kitapları
                        <?php else: ?>
                            Tüm Kitaplar
                        <?php endif; ?>
                    </h1>
                    <span class="badge bg-light text-dark border px-3 py-2 fs-7"><?= $total_books ?> Eser Bulundu</span>
                </div>
                <?php
                $seller_params = $_GET;
                unset($seller_params['page'], $seller_params['slug'], $seller_params['id'], $seller_params['satici']);
                $seller_path = $category && $query === '' ? category_path($category) : 'category.php';
                // Kategori içinde arama: category.php?id=..&q=.. — kategori kimliği korunmalı
                if ($category && $query !== '') $seller_params = ['id' => (string)(int)$category['id']] + $seller_params;
                $seller_url = function ($v) use ($seller_params, $seller_path) {
                    if ($v !== '') $seller_params['satici'] = $v;
                    return $seller_path . ($seller_params ? '?' . http_build_query($seller_params) : '');
                };
                ?>
                <?php $sub_cats = $category ? array_values(array_filter(db_fetch_all("SELECT id, name, slug FROM categories WHERE parent_id = ? ORDER BY name", [$cat_id]), function ($c) { return !is_numeric_category_name($c['name']); })) : []; ?>
                <?php if ($sub_cats): ?>
                    <div class="d-flex flex-wrap gap-2 mb-3 fs-7" aria-label="Alt kategoriler">
                        <?php foreach ($sub_cats as $sc): ?>
                            <a href="<?= e(category_path($sc)) ?>" class="btn btn-sm btn-light border rounded-pill px-3"><?= e($sc['name']) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
                <div class="d-flex flex-wrap gap-2 fs-7" role="group" aria-label="Satıcı">
                    <?php foreach (['' => ['Tümü', 'bi-grid'], 'yeniceri' => ['Kitapların Efendisi', 'bi-book'], 'sahaf' => ['Sahaflar (İkinci El)', 'bi-shop']] as $sv => [$sl, $si]): ?>
                        <a href="<?= e($seller_url($sv)) ?>" rel="nofollow" class="btn btn-sm rounded-pill px-3 <?= $seller === $sv ? 'btn-danger' : 'btn-outline-secondary' ?>"><i class="bi <?= $si ?> me-1"></i><?= $sl ?><?= isset($seller_counts[$sv]) ? ' <span class="opacity-75">(' . $seller_counts[$sv] . ')</span>' : '' ?></a>
                    <?php endforeach; ?>
                </div>
                <?php // Sıralama: seçilince form gönderilir; arama, satıcı ve tür korunur, sayfa başa döner ?>
                <form method="GET" action="<?= e($seller_path) ?>" class="d-flex align-items-center gap-2">
                    <?php foreach ($seller_params as $sk => $sv) { if ($sk === 'sirala' || !is_string($sv)) continue; echo '<input type="hidden" name="' . e($sk) . '" value="' . e($sv) . '">'; } ?>
                    <?php if ($seller !== ''): ?><input type="hidden" name="satici" value="<?= e($seller) ?>"><?php endif; ?>
                    <label for="catSort" class="fs-7 text-secondary text-nowrap mb-0"><i class="bi bi-sort-down me-1"></i>Sırala:</label>
                    <select id="catSort" name="sirala" class="form-select form-select-sm" style="min-width: 170px;" onchange="this.form.submit()">
                        <?php foreach ($sort_options as $sk => $sl): ?>
                            <option value="<?= e($sk) ?>" <?= $sort === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button class="btn btn-sm btn-outline-secondary">Uygula</button></noscript>
                </form>
                </div>
                <?php if ($category && trim((string)$category['description']) !== '' && $page === 1 && $query === ''): ?>
                    <div class="bg-white border rounded-4 p-4 mb-4 fs-7 text-secondary category-intro">
                        <?php foreach (preg_split('/\n\s*\n/', trim($category['description'])) as $para): ?>
                            <p class="mb-2"><?= nl2br(e(trim($para))) ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (empty($books)): ?>
                    <div class="text-center py-5 bg-white rounded-4 border shadow-sm">
                        <i class="bi bi-search display-1 text-muted opacity-25 d-block mb-3"></i>
                        <h5>Aramanıza uygun kitap bulunamadı.</h5>
                        <p class="text-muted fs-7">Farklı anahtar kelimeler ile tekrar arama yapabilirsiniz.</p>
                        <a href="category.php" class="btn btn-danger font-semibold">Tüm Kataloğu Gör</a>
                    </div>
                <?php else: ?>
                    <div class="row g-3 row-cols-2 row-cols-sm-3 row-cols-lg-4 row-cols-xl-6">
                        <?php $grp_prev = null; foreach ($books as $b): ?>
                            <?php $grp = is_house_book_store($b['store_id'] ?? null) ? 'y' : 's';
                            if ($seller === '' && $sort === '' && $grp !== $grp_prev && ($grp_prev !== null || ($seller_counts['yeniceri'] ?? 0) > 0) && ($seller_counts['sahaf'] ?? 0) > 0): ?>
                                <div class="w-100 pt-2"><div class="fw-bold fs-7 text-secondary border-bottom pb-1"><i class="bi <?= $grp === 'y' ? 'bi-book' : 'bi-shop' ?> text-danger me-1"></i><?= $grp === 'y' ? 'Kitapların Efendisi' : 'Sahaflar (İkinci El)' ?></div></div>
                            <?php endif; $grp_prev = $grp; ?>
                            <div class="col">
                                <?php include __DIR__ . '/_book_card.php'; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($total_pages > 1): ?>
                        <?php
                        $base_params = $_GET;
                        unset($base_params['page'], $base_params['slug'], $base_params['id']);
                        $page_path = $category && $query === '' ? category_path($category) : 'category.php';
                        if ($category && $query !== '') $base_params = ['id' => (string)(int)$category['id']] + $base_params;
                        $build_page_url = function($p_num) use ($base_params, $page_path) {
                            if ($p_num > 1) $base_params['page'] = $p_num;
                            return $page_path . ($base_params ? '?' . http_build_query($base_params) : '');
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
