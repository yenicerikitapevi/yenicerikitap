<?php
/**
 * ADMIN MODULE: Catalog (p=Catalog) - Yazar, Yayınevi ve Kategori yönetimi
 */
if (!defined('SITE_URL')) exit;

$catalog_types = [
    'authors'    => ['label' => 'Yazarlar',    'single' => 'Yazar',    'column' => 'author_id',    'icon' => 'bi-person-lines-fill'],
    'publishers' => ['label' => 'Yayınevleri', 'single' => 'Yayınevi', 'column' => 'publisher_id', 'icon' => 'bi-building'],
    'categories' => ['label' => 'Kategoriler', 'single' => 'Kategori', 'column' => 'category_id',  'icon' => 'bi-tags'],
];

// Sitedeki kategori menüsünde gösterilen simgeler
$category_icons = [
    'bi-book' => 'Kitap', 'bi-book-half' => 'Açık Kitap', 'bi-journal-bookmark' => 'Ayraçlı Defter', 'bi-hourglass-split' => 'Kum Saati',
    'bi-lightbulb' => 'Ampul', 'bi-balloon' => 'Balon', 'bi-heart' => 'Kalp', 'bi-globe' => 'Dünya', 'bi-palette' => 'Palet',
    'bi-music-note-beamed' => 'Nota', 'bi-mortarboard' => 'Kep', 'bi-briefcase' => 'Çanta', 'bi-cup-hot' => 'Fincan',
    'bi-flower1' => 'Çiçek', 'bi-moon-stars' => 'Ay ve Yıldız', 'bi-translate' => 'Dil', 'bi-pencil' => 'Kalem', 'bi-star' => 'Yıldız',
];

$tab = $_GET['tab'] ?? 'authors';
if (!isset($catalog_types[$tab])) {
    $tab = 'authors';
}
$type = $catalog_types[$tab];
$column = $type['column'];
$base_url = 'index.php?p=Catalog&tab=' . $tab;

// Liste araması ve sayfası; işlemlerden sonra kullanıcı aynı listeye döner
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$list_page = max(1, (int)($_GET['page'] ?? 1));
$list_url = $base_url . ($search !== '' ? '&q=' . urlencode($search) : '') . ($list_page > 1 ? '&page=' . $list_page : '');

// Birleştirme hedefi araması (Birleştir kutusundaki öneri listesi için JSON; tüm kayıtları sayfaya basmamak için)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['merge_lookup'])) {
    $term = trim((string)$_GET['merge_lookup']);
    $rows = $term === '' ? [] : db_fetch_all("SELECT id, name FROM {$tab} WHERE name LIKE ? ORDER BY name ASC LIMIT 20", ['%' . $term . '%']);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $rows), JSON_UNESCAPED_UNICODE);
    exit;
}

$book_count = function ($id) use ($column) {
    return (int)(db_fetch("SELECT COUNT(*) as cnt FROM books WHERE {$column} = ?", [(int)$id])['cnt'] ?? 0);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    $item = $id > 0 ? db_fetch("SELECT * FROM {$tab} WHERE id = ?", [$id]) : null;

    if (isset($_POST['save_item'])) {
        $name = trim(preg_replace('/\s+/u', ' ', sanitize($_POST['name'] ?? '')));
        $dup = $name !== '' ? find_by_name($tab, $name, $id) : null;

        if ($name === '') {
            set_flash('danger', $type['single'] . ' adı boş bırakılamaz.');
            redirect($list_url . ($id > 0 ? '&edit=' . $id : ''));
        } elseif ($dup) {
            set_flash('danger', '"' . $dup['name'] . '" adıyla zaten bir kayıt var. Aynı kayıtları tek kayıtta toplamak için listeden "Birleştir"i kullanın.');
            redirect($list_url . ($id > 0 ? '&edit=' . $id : ''));
        }

        $fields = ['name' => $name, 'slug' => unique_slug($tab, $name, $id)];
        if ($tab === 'authors') {
            $fields['bio'] = sanitize($_POST['bio'] ?? '');
            $fields['meta_description'] = mb_substr(sanitize($_POST['meta_description'] ?? ''), 0, 300, 'UTF-8');
        } elseif ($tab === 'categories') {
            $icon = $_POST['icon'] ?? 'bi-book';
            $fields['icon'] = isset($category_icons[$icon]) ? $icon : 'bi-book';
            // Kategori sayfasının üstündeki tanıtım metni (SEO) ve arama sonucu açıklaması
            $fields['description'] = sanitize($_POST['description'] ?? '');
            $fields['meta_description'] = mb_substr(sanitize($_POST['meta_description'] ?? ''), 0, 300, 'UTF-8');
            // Yalnızca ana kategoriler üst kategori olabilir; böylece döngü oluşmaz
            $parent_id = (int)($_POST['parent_id'] ?? 0);
            $parent_ok = $parent_id > 0 && $parent_id !== $id && db_fetch("SELECT id FROM categories WHERE id = ? AND parent_id IS NULL", [$parent_id]);
            $has_children = $id > 0 && db_fetch("SELECT id FROM categories WHERE parent_id = ?", [$id]);
            $fields['parent_id'] = ($parent_ok && !$has_children) ? $parent_id : null;
        }

        if ($item) {
            // Ad değişince adres (slug) değişir; eski adres yeni adrese 301 ile yönlenir
            if ($tab !== 'publishers' && !empty($item['slug']) && $item['slug'] !== $fields['slug']) {
                remember_old_slug($tab === 'authors' ? 'author' : 'category', $item['slug'], $id);
            }
            $set = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($fields)));
            db_query("UPDATE {$tab} SET {$set} WHERE id = ?", array_merge(array_values($fields), [$id]));
            log_action($type['single'] . ' Güncellendi', 'Catalog', $id, ($item['name'] !== $name ? "{$item['name']} → " : '') . $name);
            set_flash('success', '"' . $name . '" güncellendi.');
        } else {
            $cols = implode(', ', array_keys($fields));
            $marks = implode(', ', array_fill(0, count($fields), '?'));
            db_query("INSERT INTO {$tab} ({$cols}) VALUES ({$marks})", array_values($fields));
            log_action('Yeni ' . $type['single'] . ' Eklendi', 'Catalog', db_last_id(), $name);
            set_flash('success', '"' . $name . '" eklendi.');
        }
        redirect($list_url);
    }

    if (isset($_POST['delete_item']) && $item) {
        $count = $book_count($id);
        $children = $tab === 'categories' ? (int)(db_fetch("SELECT COUNT(*) as cnt FROM categories WHERE parent_id = ?", [$id])['cnt'] ?? 0) : 0;
        // Kitabı olan kayıt silinmez: veritabanı ilişkisi kitapları da silebilir ya da kitaplar yazarsız kalır
        if ($count > 0) {
            set_flash('danger', '"' . $item['name'] . '" ' . $count . ' kitapta kullanıldığı için silinemez. Önce kitapları başka bir kayda taşıyın ya da "Birleştir"i kullanın.');
        } elseif ($children > 0) {
            set_flash('danger', '"' . $item['name'] . '" kategorisinin alt kategorileri olduğu için silinemez.');
        } else {
            db_query("DELETE FROM {$tab} WHERE id = ?", [$id]);
            log_action($type['single'] . ' Silindi', 'Catalog', $id, $item['name']);
            set_flash('success', '"' . $item['name'] . '" silindi.');
        }
        redirect($list_url);
    }

    if (isset($_POST['merge_item']) && $item) {
        $target_id = (int)($_POST['target_id'] ?? 0);
        $target_ref = trim(preg_replace('/\s+/u', ' ', (string)($_POST['target_ref'] ?? '')));
        if ($target_id <= 0 && $target_ref !== '') {
            // Öneri listesinden seçilen değer "Ad (#12)" biçimindedir; elle yazılan tam ad da kabul edilir
            if (preg_match('/\(#(\d+)\)$/', $target_ref, $m)) {
                $target_id = (int)$m[1];
            } elseif ($by_name = find_by_name($tab, $target_ref, $id)) {
                $target_id = (int)$by_name['id'];
            }
        }
        $target = ($target_id > 0 && $target_id !== $id) ? db_fetch("SELECT * FROM {$tab} WHERE id = ?", [$target_id]) : null;
        if (!$target) {
            set_flash('danger', 'Birleştirmek için listeden başka bir kayıt seçin.');
            redirect($list_url);
        }

        global $pdo;
        $pdo->beginTransaction();
        $moved = $book_count($id);
        db_query("UPDATE books SET {$column} = ? WHERE {$column} = ?", [$target_id, $id]);
        if ($tab === 'categories') {
            // NadirKitap numaraları da hedefe taşınır; sonraki aktarımlar birleştirilen kategoriye gider
            db_query("UPDATE nk_category_map SET category_id = ? WHERE category_id = ?", [$target_id, $id]);
            db_query("UPDATE categories SET parent_id = ? WHERE parent_id = ? AND id != ?", [$target_id, $id, $target_id]);
            db_query("UPDATE categories SET parent_id = NULL WHERE id = ? AND parent_id = ?", [$target_id, $id]);
        }
        if ($tab === 'authors' && trim((string)$target['bio']) === '' && trim((string)$item['bio']) !== '') {
            db_query("UPDATE authors SET bio = ? WHERE id = ?", [$item['bio'], $target_id]); // biyografi kaybolmasın
        }
        db_query("DELETE FROM {$tab} WHERE id = ?", [$id]);
        if ($tab !== 'publishers' && !empty($item['slug'])) {
            // Birleştirilen kaydın adresi hedefin adresine 301 ile yönlenir
            remember_old_slug($tab === 'authors' ? 'author' : 'category', $item['slug'], $target_id);
            db_query("UPDATE slug_redirects SET target_id = ? WHERE entity = ? AND target_id = ?", [$target_id, $tab === 'authors' ? 'author' : 'category', $id]);
        }
        $pdo->commit();

        log_action($type['single'] . ' Birleştirildi', 'Catalog', $target_id, "{$item['name']} → {$target['name']} ({$moved} kitap taşındı)");
        set_flash('success', '"' . $item['name'] . '" kaydı "' . $target['name'] . '" ile birleştirildi; ' . $moved . ' kitap taşındı.');
        redirect($list_url);
    }

    redirect($base_url);
}

$extra_select = $tab === 'categories'
    ? ", (SELECT COUNT(*) FROM categories ch WHERE ch.parent_id = t.id) AS child_count, (SELECT pc.name FROM categories pc WHERE pc.id = t.parent_id) AS parent_name"
    : '';
$tab_counts = [];
foreach (array_keys($catalog_types) as $tname) {
    $tab_counts[$tname] = (int)(db_fetch("SELECT COUNT(*) as cnt FROM {$tname}")['cnt'] ?? 0);
}

// Liste sayfalı (100 kayıt) ve ada göre aranabilir; kitap sayıları yalnızca görünen kayıtlar için tek GROUP BY sorgusuyla bulunur
require_once __DIR__ . '/_pager.php';
$list_where = '1=1';
$list_params = [];
if ($search !== '') {
    $list_where = 't.name LIKE ?';
    $list_params[] = '%' . $search . '%';
}
$pg = $search === ''
    ? admin_pager_state($tab_counts[$tab], 100)
    : admin_pager_state(db_fetch("SELECT COUNT(*) as cnt FROM {$tab} t WHERE {$list_where}", $list_params)['cnt'] ?? 0, 100);
$items = db_fetch_all("SELECT t.* {$extra_select} FROM {$tab} t WHERE {$list_where} ORDER BY t.name ASC, t.id ASC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}", $list_params);
if ($items) {
    $ids = array_map('intval', array_column($items, 'id'));
    $counts = array_column(db_fetch_all("SELECT {$column} AS ref_id, COUNT(*) AS cnt FROM books WHERE {$column} IN (" . implode(',', $ids) . ") GROUP BY {$column}"), 'cnt', 'ref_id');
    foreach ($items as &$it) {
        $it['book_count'] = (int)($counts[$it['id']] ?? 0);
    }
    unset($it);
}

$edit_id = (int)($_GET['edit'] ?? 0);
$edit = $edit_id > 0 ? db_fetch("SELECT * FROM {$tab} WHERE id = ?", [$edit_id]) : null;
$parent_options = $tab === 'categories'
    ? db_fetch_all("SELECT id, name FROM categories WHERE parent_id IS NULL AND id != ? ORDER BY name ASC", [$edit['id'] ?? 0])
    : [];
$edit_has_children = $edit && $tab === 'categories' && db_fetch("SELECT id FROM categories WHERE parent_id = ?", [$edit['id']]);
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h5 class="fw-bold text-dark mb-1">Yazar, Yayınevi & Kategori Yönetimi</h5>
        <p class="text-muted fs-7 mb-0">Kayıt ekleyebilir, isim düzeltebilir, aynı kaydın kopyalarını birleştirebilir ve kullanılmayan kayıtları silebilirsiniz.</p>
    </div>
</div>

<ul class="nav nav-pills mb-4 bg-white p-2 rounded-4 shadow-sm border">
    <?php foreach ($catalog_types as $tname => $t): ?>
        <li class="nav-item">
            <a class="nav-link fw-semibold <?= $tab === $tname ? 'active bg-danger text-white' : 'text-secondary' ?>" href="index.php?p=Catalog&tab=<?= $tname ?>">
                <i class="bi <?= $t['icon'] ?> me-1"></i> <?= $t['label'] ?> <span class="badge <?= $tab === $tname ? 'bg-white text-danger' : 'bg-light text-secondary' ?> ms-1"><?= $tab_counts[$tname] ?></span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'categories'):
    $numeric_cats = array_filter(db_fetch_all("SELECT id, name FROM categories"), function ($c) { return is_numeric_category_name($c['name']); });
    if ($numeric_cats): ?>
    <div class="alert alert-warning rounded-4 fs-7">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <b><?= count($numeric_cats) ?> kategori numarayla görünüyor</b> (<?= e(implode(', ', array_slice(array_column($numeric_cats, 'name'), 0, 12))) ?><?= count($numeric_cats) > 12 ? '…' : '' ?>).
        Bunlar sahaf aktarımında NadirKitap'ın kategori numarasıyla oluştu ve sitenin menüsünde gösterilmiyor.
        Kitaplarına bakıp ya <b>Düzenle</b> ile doğru adı verin ya da <b>Birleştir</b> ile mevcut bir kategoriye (ör. Tarih & Araştırma) taşıyın.
        Numara hatırlanır: sonraki aktarımlarda aynı numaralı kitaplar doğrudan seçtiğiniz kategoriye gider.
        <div class="mt-2"><a href="index.php?p=NkCategories" class="btn btn-sm btn-danger"><i class="bi bi-search me-1"></i> Adları NadirKitap'tan otomatik bul</a></div>
    </div>
<?php endif; endif; ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom p-4">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi <?= $edit ? 'bi-pencil-square' : 'bi-plus-circle' ?> text-danger me-2"></i>
                    <?= $edit ? $type['single'] . ' Düzenle' : 'Yeni ' . $type['single'] . ' Ekle' ?>
                </h6>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="<?= e($list_url) ?>">
                    <input type="hidden" name="save_item" value="1">
                    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7"><?= $type['single'] ?> Adı *</label>
                        <input type="text" name="name" class="form-control" value="<?= e($edit['name'] ?? '') ?>" maxlength="120" required>
                    </div>

                    <?php if ($tab === 'authors'): ?>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Biyografi</label>
                            <textarea name="bio" class="form-control" rows="5" placeholder="Kitap sayfasında &quot;Yazar Hakkında&quot; bölümünde ve yazar sayfasında gösterilir."><?= e($edit['bio'] ?? '') ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Google Açıklaması (meta description) <small class="text-muted fw-normal js-count" data-for="metaDesc"></small></label>
                            <textarea name="meta_description" id="metaDesc" class="form-control" rows="2" maxlength="300" placeholder="Boş bırakılırsa biyografiden otomatik üretilir (140–160 karakter önerilir)."><?= e($edit['meta_description'] ?? '') ?></textarea>
                        </div>
                    <?php elseif ($tab === 'categories'): ?>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Tanıtım Metni <small class="text-muted fw-normal js-count" data-for="catDesc" data-words="1"></small></label>
                            <textarea name="description" id="catDesc" class="form-control" rows="7" placeholder="Kategori sayfasının üstünde gösterilir. 150–300 kelime önerilir; paragrafları boş satırla ayırın."><?= e($edit['description'] ?? '') ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Google Açıklaması (meta description) <small class="text-muted fw-normal js-count" data-for="metaDesc"></small></label>
                            <textarea name="meta_description" id="metaDesc" class="form-control" rows="2" maxlength="300" placeholder="Boş bırakılırsa tanıtım metninden otomatik üretilir (140–160 karakter önerilir)."><?= e($edit['meta_description'] ?? '') ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Menü Simgesi</label>
                            <select name="icon" class="form-select" id="categoryIcon">
                                <?php foreach ($category_icons as $icon => $icon_label): ?>
                                    <option value="<?= $icon ?>" <?= ($edit['icon'] ?? 'bi-book') === $icon ? 'selected' : '' ?>><?= e($icon_label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="mt-2 fs-7 text-secondary">Önizleme: <i class="bi <?= e($edit['icon'] ?? 'bi-book') ?> text-danger fs-5 align-middle" id="categoryIconPreview"></i></div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold fs-7">Üst Kategori</label>
                            <select name="parent_id" class="form-select" <?= $edit_has_children ? 'disabled' : '' ?>>
                                <option value="0">— Yok (ana kategori) —</option>
                                <?php foreach ($parent_options as $po): ?>
                                    <option value="<?= $po['id'] ?>" <?= (int)($edit['parent_id'] ?? 0) === (int)$po['id'] ? 'selected' : '' ?>><?= e($po['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($edit_has_children): ?><div class="form-text">Alt kategorileri olduğu için bu kategori ana kategori olarak kalır.</div><?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-danger font-semibold px-4">
                            <i class="bi bi-check-circle me-1"></i> <?= $edit ? 'Kaydet' : 'Ekle' ?>
                        </button>
                        <?php if ($edit): ?>
                            <a href="<?= e($list_url) ?>" class="btn btn-light border">Vazgeç</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-0 p-3">
                <form method="GET" action="" class="row g-2">
                    <input type="hidden" name="p" value="Catalog">
                    <input type="hidden" name="tab" value="<?= e($tab) ?>">
                    <div class="col">
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-search"></i></span>
                            <input type="text" name="q" class="form-control bg-light border-start-0" placeholder="<?= e($type['single']) ?> adında ara..." value="<?= e($search) ?>">
                        </div>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-dark fw-semibold">Ara</button>
                    </div>
                    <?php if ($search !== ''): ?>
                        <div class="col-auto">
                            <a href="<?= e($base_url) ?>" class="btn btn-outline-secondary" title="Aramayı temizle"><i class="bi bi-x-lg"></i></a>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light fs-7">
                            <tr>
                                <th class="ps-4"><?= $type['single'] ?></th>
                                <th>Kitap</th>
                                <th class="pe-4 text-end">İşlemler</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($items)): ?>
                                <tr><td colspan="3" class="text-center py-5 text-muted"><?= $search !== '' ? 'Aramaya uyan kayıt bulunamadı.' : 'Henüz kayıt yok.' ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($items as $it): ?>
                                <?php
                                $books_link = $tab === 'categories'
                                    ? 'index.php?p=Products&category_id=' . $it['id']
                                    : 'index.php?p=Products&q=' . urlencode($it['name']);
                                $can_delete = (int)$it['book_count'] === 0 && (int)($it['child_count'] ?? 0) === 0;
                                ?>
                                <tr class="<?= $edit && (int)$edit['id'] === (int)$it['id'] ? 'table-warning' : '' ?>">
                                    <td class="ps-4">
                                        <div class="fw-semibold text-dark">
                                            <?php if ($tab === 'categories'): ?><i class="bi <?= e($it['icon']) ?> text-danger me-1"></i><?php endif; ?>
                                            <?= e($it['name']) ?>
                                        </div>
                                        <?php if ($tab === 'authors'): ?>
                                            <small class="text-muted fs-8"><?= $it['bio'] !== null && trim($it['bio']) !== '' ? e(mb_strimwidth($it['bio'], 0, 90, '…', 'UTF-8')) : '<em>Biyografi yok</em>' ?></small>
                                        <?php elseif ($tab === 'categories' && !empty($it['parent_name'])): ?>
                                            <small class="text-muted fs-8">Üst kategori: <?= e($it['parent_name']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int)$it['book_count'] > 0): ?>
                                            <a href="<?= e($books_link) ?>" class="badge bg-light text-dark border text-decoration-none fs-8"><?= (int)$it['book_count'] ?> kitap</a>
                                        <?php else: ?>
                                            <span class="text-muted fs-8">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pe-4 text-end">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= e($list_url . '&edit=' . $it['id']) ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>

                                            <?php if ($tab_counts[$tab] > 1): ?>
                                                <details class="position-relative d-inline-block">
                                                    <summary class="btn btn-sm btn-outline-primary" style="list-style: none;" title="Başka bir kayıtla birleştir"><i class="bi bi-intersect"></i></summary>
                                                    <form method="POST" action="<?= e($list_url) ?>" class="position-absolute end-0 mt-1 p-3 bg-white border rounded-3 shadow text-start" style="z-index: 10; width: 280px;"
                                                          onsubmit="return confirm('&quot;<?= e(addslashes($it['name'])) ?>&quot; kaydının kitapları seçtiğiniz kayda taşınacak ve bu kayıt silinecek. Emin misiniz?');">
                                                        <input type="hidden" name="merge_item" value="1">
                                                        <input type="hidden" name="id" value="<?= $it['id'] ?>">
                                                        <label class="form-label fs-8 fw-semibold mb-1">"<?= e($it['name']) ?>" şununla birleştirilsin:</label>
                                                        <input type="text" name="target_ref" class="form-control form-control-sm mb-1 js-merge-target" list="catalogMergeTargets" data-self="<?= (int)$it['id'] ?>" placeholder="Hedef kaydın adını yazın…" autocomplete="off" required>
                                                        <div class="form-text fs-8 mt-0 mb-2">Yazdıkça öneriler çıkar; listeden seçin ya da tam adı yazın.</div>
                                                        <button type="submit" class="btn btn-sm btn-primary w-100">Birleştir</button>
                                                    </form>
                                                </details>
                                            <?php endif; ?>

                                            <?php if ($can_delete): ?>
                                                <form method="POST" action="<?= e($list_url) ?>" class="d-inline-block" onsubmit="return confirm('&quot;<?= e(addslashes($it['name'])) ?>&quot; silinsin mi?');">
                                                    <input type="hidden" name="delete_item" value="1">
                                                    <input type="hidden" name="id" value="<?= $it['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-outline-danger" disabled title="Kitapları veya alt kategorileri olduğu için silinemez"><i class="bi bi-trash"></i></button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php admin_pager_render($pg, 'kayıt'); ?>
        </div>
    </div>
</div>

<?php // Birleştir kutularının ortak öneri listesi: başlangıçta bu sayfadaki kayıtlar, yazdıkça sunucudan aranır ?>
<datalist id="catalogMergeTargets">
    <?php foreach ($items as $other): ?>
        <option value="<?= e($other['name'] . ' (#' . (int)$other['id'] . ')') ?>"></option>
    <?php endforeach; ?>
</datalist>
<script>
(function () {
    var list = document.getElementById('catalogMergeTargets');
    if (!list) return;
    var lookupUrl = <?= json_encode($base_url . '&merge_lookup=', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    // Tek ortak liste: son öneriler saklanır, hangi kutu odaktaysa o kaydın kendisi çıkarılarak yeniden basılır
    var timer = null, seq = 0, rows = [];
    Array.prototype.forEach.call(list.options, function (o) {
        var m = /^(.*) \(#(\d+)\)$/.exec(o.value);
        if (m) rows.push({ id: +m[2], name: m[1] });
    });
    function render(self) {
        list.innerHTML = '';
        rows.forEach(function (row) {
            if (String(row.id) === self) return;
            var opt = document.createElement('option');
            opt.value = row.name + ' (#' + row.id + ')';
            list.appendChild(opt);
        });
    }
    document.querySelectorAll('.js-merge-target').forEach(function (input) {
        input.addEventListener('focus', function () {
            input.dataset.lastTerm = '';   // başka kutuda aranan sonuçlar bu kutu için yeniden aranır
            render(input.dataset.self);
        });
        input.addEventListener('input', function () {
            var term = input.value.trim();
            if (term.length < 2 || /\(#\d+\)$/.test(term) || term === input.dataset.lastTerm) return;
            clearTimeout(timer);
            timer = setTimeout(function () {
                input.dataset.lastTerm = term;
                var my = ++seq;
                fetch(lookupUrl + encodeURIComponent(term), { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : []; })
                    .then(function (data) {
                        if (my !== seq) return;   // geç gelen eski yanıt yeni önerileri ezmesin
                        rows = Array.isArray(data) ? data : [];
                        render(input.dataset.self);
                    })
                    .catch(function () {});
            }, 250);
        });
    });
})();
</script>

<?php if ($tab === 'categories'): ?>
<script>
    document.getElementById('categoryIcon').addEventListener('change', e => {
        document.getElementById('categoryIconPreview').className = 'bi ' + e.target.value + ' text-danger fs-5 align-middle';
    });
</script>
<?php endif; ?>

<script>
// Karakter / kelime sayacı (SEO alanları)
document.querySelectorAll('.js-count').forEach(function (el) {
    var t = document.getElementById(el.dataset.for);
    if (!t) return;
    var upd = function () {
        var v = t.value.trim();
        el.textContent = el.dataset.words ? '(' + (v ? v.split(/\s+/).length : 0) + ' kelime)' : '(' + v.length + ' karakter)';
    };
    t.addEventListener('input', upd);
    upd();
});
</script>
