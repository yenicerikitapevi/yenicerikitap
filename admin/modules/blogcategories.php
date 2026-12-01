<?php
/**
 * ADMIN MODULE: Blog Kategorileri (p=BlogCategories)
 */
if (!defined('SITE_URL')) exit;
blog_ensure_schema();

$base_url = 'index.php?p=BlogCategories';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!blog_csrf_ok()) {
        set_flash('danger', 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        redirect($base_url);
    }
    $act = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($act === 'save') {
        $name = mb_substr(trim(sanitize($_POST['name'] ?? '')), 0, 120, 'UTF-8');
        $desc = mb_substr(trim(sanitize($_POST['description'] ?? '')), 0, 300, 'UTF-8');
        $ord = (int)($_POST['sort_order'] ?? 0);
        $slug = blog_slugify(trim((string)($_POST['slug'] ?? '')) !== '' ? $_POST['slug'] : $name);
        if ($name === '') {
            set_flash('danger', 'Kategori adı boş olamaz.');
        } elseif (db_fetch("SELECT id FROM blog_categories WHERE slug = ? AND id <> ?", [$slug, $id])) {
            set_flash('danger', 'Bu adreste (' . $slug . ') başka bir kategori var.');
        } elseif ($id > 0 && db_fetch("SELECT id FROM blog_categories WHERE id = ?", [$id])) {
            db_query("UPDATE blog_categories SET name = ?, slug = ?, description = ?, sort_order = ? WHERE id = ?", [$name, $slug, $desc !== '' ? $desc : null, $ord, $id]);
            log_action('Blog Kategorisi Güncellendi', 'BlogCategories', $id, $name);
            set_flash('success', 'Kategori güncellendi.');
        } else {
            db_query("INSERT INTO blog_categories (name, slug, description, sort_order) VALUES (?, ?, ?, ?)", [$name, $slug, $desc !== '' ? $desc : null, $ord]);
            log_action('Blog Kategorisi Eklendi', 'BlogCategories', (int)db_last_id(), $name);
            set_flash('success', 'Kategori eklendi.');
        }
    } elseif ($act === 'delete' && $id > 0) {
        // SQLite yabancı anahtarları uygulamaz: bu kategorideki yazıları koddan kategorisiz bırak
        $cat = db_fetch("SELECT name FROM blog_categories WHERE id = ?", [$id]);
        if ($cat) {
            db_query("UPDATE blog_posts SET category_id = NULL WHERE category_id = ?", [$id]);
            db_query("DELETE FROM blog_categories WHERE id = ?", [$id]);
            log_action('Blog Kategorisi Silindi', 'BlogCategories', $id, $cat['name']);
            set_flash('success', 'Kategori silindi. Bu kategorideki yazılar silinmedi, kategorisiz kaldı.');
        }
    }
    redirect($base_url);
}

$cats = db_fetch_all("SELECT c.*, (SELECT COUNT(*) FROM blog_posts p WHERE p.category_id = c.id) AS n FROM blog_categories c ORDER BY c.sort_order, c.name");
$edit = null;
if (isset($_GET['edit'])) {
    foreach ($cats as $c) if ((int)$c['id'] === (int)$_GET['edit']) $edit = $c;
}
$csrf = blog_csrf_token();
?>
<div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h5 class="fw-bold text-dark mb-1"><i class="bi bi-tags text-danger me-2"></i>Blog Kategorileri</h5>
        <p class="text-muted fs-7 mb-0">Kategoriler blog sayfasındaki filtre düğmelerini ve <code>/blog/kategori/...</code> adreslerini oluşturur.</p>
    </div>
    <a href="index.php?p=Blog" class="btn btn-outline-dark btn-sm rounded-pill px-3"><i class="bi bi-journal-text me-1"></i>Yazılara dön</a>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="table-responsive">
                <table class="table align-middle mb-0 fs-7">
                    <thead class="table-light fs-8"><tr><th class="ps-3">Sıra</th><th>Ad</th><th>Adres</th><th class="text-center">Yazı</th><th class="pe-3 text-end"></th></tr></thead>
                    <tbody>
                    <?php foreach ($cats as $c): ?>
                        <tr>
                            <td class="ps-3"><?= (int)$c['sort_order'] ?></td>
                            <td><b><?= e($c['name']) ?></b><?php if ($c['description']): ?><div class="fs-8 text-muted"><?= e($c['description']) ?></div><?php endif; ?></td>
                            <td><code class="fs-8">/blog/kategori/<?= e($c['slug']) ?></code></td>
                            <td class="text-center"><?= (int)$c['n'] ?></td>
                            <td class="pe-3 text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-dark" href="<?= e($base_url . '&edit=' . (int)$c['id']) ?>">Düzenle</a>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Kategori silinsin mi? Yazılar silinmez, kategorisiz kalır.');">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger">Sil</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$cats): ?><tr><td colspan="5" class="text-center text-muted py-4">Henüz kategori yok.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <form method="POST" class="card border-0 shadow-sm rounded-4 p-4">
            <h6 class="fw-bold mb-3"><?= $edit ? 'Kategoriyi düzenle' : 'Yeni kategori' ?></h6>
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
            <div class="mb-3"><label class="form-label fs-7 fw-semibold">Ad</label><input type="text" name="name" class="form-control" value="<?= e($edit['name'] ?? '') ?>" required maxlength="120"></div>
            <div class="mb-3"><label class="form-label fs-7 fw-semibold">Adres <span class="text-muted fw-normal">(boşsa addan oluşur)</span></label><input type="text" name="slug" class="form-control" value="<?= e($edit['slug'] ?? '') ?>" maxlength="140"></div>
            <div class="mb-3"><label class="form-label fs-7 fw-semibold">Açıklama <span class="text-muted fw-normal">(kategori sayfasının üstünde)</span></label><textarea name="description" class="form-control" rows="2" maxlength="300"><?= e($edit['description'] ?? '') ?></textarea></div>
            <div class="mb-3"><label class="form-label fs-7 fw-semibold">Sıra</label><input type="number" name="sort_order" class="form-control" value="<?= (int)($edit['sort_order'] ?? 0) ?>"></div>
            <div class="d-flex gap-2"><button class="btn btn-danger rounded-pill px-4">Kaydet</button><?php if ($edit): ?><a class="btn btn-outline-secondary rounded-pill" href="<?= e($base_url) ?>">Vazgeç</a><?php endif; ?></div>
        </form>
    </div>
</div>
