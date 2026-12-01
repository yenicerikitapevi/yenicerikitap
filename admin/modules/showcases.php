<?php
/**
 * ADMIN MODULE: Ana Sayfa Vitrinleri (p=Showcases)
 * Bölümleri ekleme/düzenleme/sıralama/pasifleştirme/silme, otomatik doldurma kuralı, elle eklenen kitaplar ve önizleme.
 */
if (!defined('SITE_URL')) exit;

if (empty($_SESSION['showcase_token'])) $_SESSION['showcase_token'] = bin2hex(random_bytes(16));
$sc_token = $_SESSION['showcase_token'];
$rules = showcase_rules();
$icon_choices = ['bi-stars', 'bi-star-fill', 'bi-fire', 'bi-lightbulb-fill', 'bi-hand-thumbs-up-fill', 'bi-award-fill', 'bi-emoji-smile', 'bi-percent',
                 'bi-journal-text', 'bi-heart-fill', 'bi-lightning-charge-fill', 'bi-gem', 'bi-trophy-fill', 'bi-gift-fill', 'bi-bookmark-star-fill', 'bi-eye-fill'];
$home_scope = showcase_home_scope();
$action = sanitize($_GET['action'] ?? 'list');
$edit_id = (int)($_GET['id'] ?? 0);
$self = 'index.php?p=Showcases';

/** Sıra numaralarını 1..n olarak yeniden yazar (sort_order, id sırasına göre) */
function sc_renumber() {
    $n = 1;
    foreach (db_fetch_all("SELECT id FROM showcases ORDER BY sort_order ASC, id ASC") as $r) {
        db_query("UPDATE showcases SET sort_order = ? WHERE id = ?", [$n++, $r['id']]);
    }
}
function sc_next_order() {
    return (int)(db_fetch("SELECT MAX(sort_order) AS m FROM showcases")['m'] ?? 0) + 1;
}
/** Formdan gelen alanları temizler; hata varsa [hata metni] döner */
function sc_read_post(&$err) {
    global $rules, $icon_choices;
    $err = '';
    $title = trim(sanitize($_POST['title'] ?? ''));
    $rule = (string)($_POST['auto_rule'] ?? '');
    if (!array_key_exists($rule, $rules)) $rule = '';
    $value = '';
    if ($rule === 'category') {
        $value = (int)($_POST['rule_category'] ?? 0);
        if (!db_fetch("SELECT id FROM categories WHERE id = ?", [$value])) { $err = 'Bir kategori seçin.'; $value = ''; }
    } elseif ($rule === 'author' || $rule === 'publisher') {
        $tbl = $rule === 'author' ? 'authors' : 'publishers';
        $name = trim(sanitize($_POST['rule_name'] ?? ''));
        $row = $name === '' ? null : (find_by_name($tbl, $name) ?: db_fetch("SELECT id, name FROM {$tbl} WHERE name LIKE ? ORDER BY name ASC LIMIT 1", ['%' . $name . '%']));
        if (!$row) { $err = ($rule === 'author' ? 'Yazar' : 'Yayınevi') . ' bulunamadı: tam adı yazın.'; $value = ''; } else $value = (int)$row['id'];
    }
    $icon = trim((string)($_POST['icon'] ?? ''));
    if (!preg_match('/^bi-[a-z0-9-]{1,40}$/', $icon)) $icon = 'bi-star-fill';
    $count = (int)($_POST['item_count'] ?? 12);
    if (!in_array($count, [6, 12, 18], true)) $count = 12;
    $url = trim((string)($_POST['view_all_url'] ?? ''));
    if ($url !== '' && !preg_match('#^(https?://|/|[a-z0-9_\-./?=&%]+$)#i', $url)) $url = '';
    if ($title === '') $err = $err ?: 'Başlık gerekli.';
    return [
        'title' => $title, 'icon' => $icon, 'type' => ($_POST['type'] ?? '') === 'scroll' ? 'scroll' : 'grid', 'item_count' => $count,
        'auto_rule' => $rule, 'rule_value' => (string)$value, 'only_cover' => !empty($_POST['only_cover']) ? 1 : 0,
        'view_all_url' => $url, 'is_active' => !empty($_POST['is_active']) ? 1 : 0,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($sc_token, (string)($_POST['token'] ?? ''))) {
        set_flash('danger', 'Oturum doğrulaması başarısız, sayfayı yenileyip tekrar deneyin.');
        redirect($self);
    }
    $op = (string)($_POST['op'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $row = $id ? db_fetch("SELECT * FROM showcases WHERE id = ?", [$id]) : null;

    if ($op === 'save') {
        $d = sc_read_post($err);
        if ($err) {
            set_flash('warning', $err);
            redirect($self . '&action=' . ($id ? 'edit&id=' . $id : 'new'));
        }
        if ($row) {
            db_query("UPDATE showcases SET title = ?, icon = ?, type = ?, item_count = ?, auto_rule = ?, rule_value = ?, only_cover = ?, view_all_url = ?, is_active = ? WHERE id = ?",
                [$d['title'], $d['icon'], $d['type'], $d['item_count'], $d['auto_rule'], $d['rule_value'], $d['only_cover'], $d['view_all_url'], $d['is_active'], $id]);
            log_action('Vitrin Güncellendi', 'Showcases', $id, $d['title']);
            set_flash('success', '"' . $d['title'] . '" bölümü kaydedildi.');
        } else {
            $slug = unique_slug('showcases', $d['title']);
            db_query("INSERT INTO showcases (title, slug, type, description, icon, is_active, sort_order, item_count, auto_rule, rule_value, only_cover, view_all_url) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                [$d['title'], $slug, $d['type'], $rules[$d['auto_rule']] ?? '', $d['icon'], $d['is_active'], sc_next_order(), $d['item_count'], $d['auto_rule'], $d['rule_value'], $d['only_cover'], $d['view_all_url']]);
            $id = (int)db_last_id();
            log_action('Vitrin Eklendi', 'Showcases', $id, $d['title']);
            set_flash('success', '"' . $d['title'] . '" bölümü eklendi.');
        }
        showcase_cache_clear($id);
        redirect($self . '&action=edit&id=' . $id);
    }
    if ($op === 'quick_cat') {
        $cat = db_fetch("SELECT * FROM categories WHERE id = ?", [(int)($_POST['category_id'] ?? 0)]);
        if (!$cat) { set_flash('warning', 'Kategori seçin.'); redirect($self); }
        $title = category_display_name($cat['name']);
        db_query("INSERT INTO showcases (title, slug, type, description, icon, is_active, sort_order, item_count, auto_rule, rule_value, only_cover) VALUES (?,?,?,?,?,1,?,12,'category',?,1)",
            [$title, unique_slug('showcases', $title), 'grid', 'Kategori: ' . $title, 'bi-bookmark-star-fill', sc_next_order(), (string)$cat['id']]);
        $id = (int)db_last_id();
        log_action('Kategoriden Vitrin Eklendi', 'Showcases', $id, $title);
        set_flash('success', '"' . $title . '" bölümü eklendi.');
        redirect($self . '&action=edit&id=' . $id);
    }
    if (!$row) { set_flash('warning', 'Bölüm bulunamadı.'); redirect($self); }
    if ($op === 'toggle') {
        db_query("UPDATE showcases SET is_active = ? WHERE id = ?", [$row['is_active'] ? 0 : 1, $id]);
        log_action($row['is_active'] ? 'Vitrin Pasifleştirildi' : 'Vitrin Etkinleştirildi', 'Showcases', $id, $row['title']);
    } elseif ($op === 'up' || $op === 'down') {
        sc_renumber();
        $row = db_fetch("SELECT * FROM showcases WHERE id = ?", [$id]);
        $o = (int)$row['sort_order'];
        $nb = db_fetch("SELECT id, sort_order FROM showcases WHERE sort_order " . ($op === 'up' ? '<' : '>') . " ? ORDER BY sort_order " . ($op === 'up' ? 'DESC' : 'ASC') . " LIMIT 1", [$o]);
        if ($nb) {
            db_query("UPDATE showcases SET sort_order = ? WHERE id = ?", [$nb['sort_order'], $id]);
            db_query("UPDATE showcases SET sort_order = ? WHERE id = ?", [$o, $nb['id']]);
            log_action('Vitrin Sırası Değişti', 'Showcases', $id, $row['title']);
        }
    } elseif ($op === 'delete') {
        db_query("DELETE FROM book_showcase WHERE showcase_id = ?", [$id]);
        db_query("DELETE FROM showcases WHERE id = ?", [$id]);
        showcase_cache_clear($id);
        log_action('Vitrin Silindi', 'Showcases', $id, $row['title']);
        set_flash('success', '"' . $row['title'] . '" bölümü silindi (kitaplar silinmedi).');
        redirect($self);
    } elseif ($op === 'remove_book') {
        db_query("DELETE FROM book_showcase WHERE showcase_id = ? AND book_id = ?", [$id, (int)($_POST['book_id'] ?? 0)]);
        log_action('Vitrinden Kitap Çıkarıldı', 'Showcases', $id, $row['title'] . ' / kitap #' . (int)($_POST['book_id'] ?? 0));
        set_flash('success', 'Kitap bölümden çıkarıldı.');
        showcase_cache_clear($id);
        redirect($self . '&action=edit&id=' . $id);
    }
    showcase_cache_clear($id);
    redirect($self);
}

/** Küçük kapaklı önizleme şeridi */
function sc_preview_html($sc, $home_scope) {
    $books = showcase_books($sc, $home_scope, ['dedupe' => false, 'cache' => false, 'limit' => min(12, max(1, (int)($sc['item_count'] ?? 12)))]);
    if (!$books) return '<div class="text-muted fs-7">Bu ayarlarla şu an gösterilecek kitap yok.</div>';
    $h = '<div class="d-flex flex-wrap gap-2">';
    foreach ($books as $b) {
        $h .= '<a href="' . e(book_path($b)) . '" target="_blank" title="' . e($b['title']) . '"><img src="' . e('../' . cover_url($b['cover_image'] ?? '')) . '" alt="" style="width:56px;height:80px;object-fit:cover" class="rounded border"></a>';
    }
    return $h . '</div><div class="text-muted fs-8 mt-1">' . count($books) . ' kitap (en fazla ilk 12 gösterilir)</div>';
}
function sc_category_options($selected) {
    $cats = db_fetch_all("SELECT id, name, parent_id FROM categories ORDER BY name ASC");
    $by = [];
    foreach ($cats as $c) $by[(int)$c['parent_id']][] = $c;
    $out = '';
    $walk = function ($pid, $depth) use (&$walk, $by, $selected, &$out) {
        foreach ($by[$pid] ?? [] as $c) {
            $out .= '<option value="' . (int)$c['id'] . '"' . ((int)$selected === (int)$c['id'] ? ' selected' : '') . '>' . str_repeat('— ', $depth) . e(category_display_name($c['name'])) . '</option>';
            if ($depth < 4) $walk((int)$c['id'], $depth + 1);
        }
    };
    $walk(0, 0);
    return $out;
}

if ($action === 'new' || $action === 'edit'):
    $is_preview = $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['preview']);
    $sc = $edit_id ? db_fetch("SELECT * FROM showcases WHERE id = ?", [$edit_id]) : null;
    if ($edit_id && !$sc) { set_flash('warning', 'Bölüm bulunamadı.'); redirect($self); }
    if (!$sc) $sc = ['id' => 0, 'title' => '', 'icon' => 'bi-star-fill', 'type' => 'grid', 'item_count' => 12, 'auto_rule' => 'newest', 'rule_value' => '', 'only_cover' => 1, 'view_all_url' => '', 'is_active' => 1];
    // Önizleme: kaydedilmemiş form değerleri GET ile gelir (JS ile form alanları aktarılır)
    if (isset($_GET['pv'])) {
        $pv = json_decode((string)$_GET['pv'], true) ?: [];
        foreach (['auto_rule', 'rule_value', 'item_count', 'only_cover'] as $k) if (isset($pv[$k])) $sc[$k] = $pv[$k];
        if (!array_key_exists($sc['auto_rule'], $rules)) $sc['auto_rule'] = '';
    }
    $manual = $sc['id'] ? db_fetch_all("SELECT b.id, b.title, b.cover_image, b.stock, b.is_active, b.store_id FROM books b JOIN book_showcase bs ON bs.book_id = b.id WHERE bs.showcase_id = ? ORDER BY b.id DESC", [$sc['id']]) : [];
    $rule_label = showcase_rule_value_label($sc);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="fw-bold mb-0"><?= $sc['id'] ? 'Bölümü Düzenle' : 'Yeni Ana Sayfa Bölümü' ?></h5>
    <a href="<?= $self ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Listeye dön</a>
</div>
<div class="row g-4">
<div class="col-lg-7">
<form method="post" action="<?= $self . ($sc['id'] ? '&action=edit&id=' . (int)$sc['id'] : '&action=new') ?>" class="card card-body shadow-sm border-0" id="scForm">
    <input type="hidden" name="token" value="<?= e($sc_token) ?>">
    <input type="hidden" name="op" value="save">
    <input type="hidden" name="id" value="<?= (int)$sc['id'] ?>">
    <div class="mb-3">
        <label class="form-label fw-bold fs-7">Başlık</label>
        <input type="text" name="title" class="form-control" required maxlength="100" value="<?= e($sc['title']) ?>">
    </div>
    <div class="mb-3">
        <label class="form-label fw-bold fs-7">Simge</label>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($icon_choices as $ic): ?>
                <label class="border rounded px-2 py-1" style="cursor:pointer"><input type="radio" name="icon" value="<?= e($ic) ?>" class="me-1" <?= $sc['icon'] === $ic ? 'checked' : '' ?>><i class="bi <?= e($ic) ?> fs-5 text-danger"></i></label>
            <?php endforeach; ?>
            <?php if (!in_array($sc['icon'], $icon_choices, true)): ?>
                <label class="border rounded px-2 py-1"><input type="radio" name="icon" value="<?= e($sc['icon']) ?>" class="me-1" checked><i class="bi <?= e($sc['icon']) ?> fs-5 text-danger"></i></label>
            <?php endif; ?>
        </div>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-sm-6">
            <label class="form-label fw-bold fs-7">Görünüm</label>
            <select name="type" class="form-select">
                <option value="grid" <?= $sc['type'] !== 'scroll' ? 'selected' : '' ?>>Izgara</option>
                <option value="scroll" <?= $sc['type'] === 'scroll' ? 'selected' : '' ?>>Yatay kaydırma</option>
            </select>
        </div>
        <div class="col-sm-6">
            <label class="form-label fw-bold fs-7">Kitap sayısı</label>
            <select name="item_count" class="form-select">
                <?php foreach ([6, 12, 18] as $n): ?><option value="<?= $n ?>" <?= (int)$sc['item_count'] === $n ? 'selected' : '' ?>><?= $n ?> kitap</option><?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="mb-3">
        <label class="form-label fw-bold fs-7">Otomatik doldurma kuralı</label>
        <select name="auto_rule" id="scRule" class="form-select">
            <?php foreach ($rules as $k => $label): ?><option value="<?= e($k) ?>" <?= (string)$sc['auto_rule'] === (string)$k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
        <div class="form-text">Elle eklenen kitaplar her zaman önce gelir; kalan yerler kurala göre doldurulur.</div>
    </div>
    <div class="mb-3 rule-opt" data-for="category">
        <label class="form-label fw-bold fs-7">Kategori <small class="text-muted fw-normal">(alt kategoriler dahil)</small></label>
        <select name="rule_category" class="form-select"><option value="">Seçin…</option><?= sc_category_options($sc['auto_rule'] === 'category' ? $sc['rule_value'] : 0) ?></select>
    </div>
    <div class="mb-3 rule-opt" data-for="author publisher">
        <label class="form-label fw-bold fs-7"><span class="rule-lbl">Ad</span> <small class="text-muted fw-normal">(tam adı yazın)</small></label>
        <input type="text" name="rule_name" class="form-control" value="<?= in_array($sc['auto_rule'], ['author', 'publisher'], true) ? e($rule_label) : '' ?>" maxlength="150">
    </div>
    <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" name="only_cover" id="scCover" value="1" <?= $sc['only_cover'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="scCover">Yalnızca kapaklı kitapları otomatik ekle</label>
    </div>
    <div class="form-check form-switch mb-3">
        <input class="form-check-input" type="checkbox" name="is_active" id="scActive" value="1" <?= $sc['is_active'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="scActive">Ana sayfada göster</label>
    </div>
    <div class="mb-3">
        <label class="form-label fw-bold fs-7">"Tümünü Gör" adresi <small class="text-muted fw-normal">(isteğe bağlı; boşsa kurala göre otomatik)</small></label>
        <input type="text" name="view_all_url" class="form-control" maxlength="255" placeholder="kategori/roman" value="<?= e($sc['view_all_url']) ?>">
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-danger px-4"><i class="bi bi-check2 me-1"></i> Kaydet</button>
        <button type="button" class="btn btn-outline-dark" id="scPreviewBtn"><i class="bi bi-eye me-1"></i> Önizle</button>
    </div>
</form>
</div>
<div class="col-lg-5">
    <div class="card card-body shadow-sm border-0 mb-3" id="scPreview">
        <h6 class="fw-bold">Önizleme</h6>
        <?= sc_preview_html($sc, $home_scope) ?>
        <?php if (isset($_GET['pv'])): ?><div class="text-warning fs-8 mt-2">Bu önizleme kaydedilmemiş ayarları gösterir.</div><?php endif; ?>
    </div>
    <?php if ($sc['id']): ?>
    <div class="card card-body shadow-sm border-0">
        <h6 class="fw-bold">Elle eklenen kitaplar (<?= count($manual) ?>)</h6>
        <?php if (!$manual): ?><div class="text-muted fs-7">Elle eklenmiş kitap yok. Kitap Yönetimi'nde kitap formundan ya da toplu işlemden eklenir.</div><?php endif; ?>
        <div style="max-height:360px;overflow:auto">
        <?php foreach ($manual as $mb): ?>
            <form method="post" action="<?= $self . '&action=edit&id=' . (int)$sc['id'] ?>" class="d-flex align-items-center gap-2 border-bottom py-1">
                <input type="hidden" name="token" value="<?= e($sc_token) ?>"><input type="hidden" name="op" value="remove_book">
                <input type="hidden" name="id" value="<?= (int)$sc['id'] ?>"><input type="hidden" name="book_id" value="<?= (int)$mb['id'] ?>">
                <img src="<?= e('../' . cover_url($mb['cover_image'] ?? '')) ?>" alt="" style="width:28px;height:40px;object-fit:cover" class="rounded border">
                <div class="flex-grow-1 fs-7 text-truncate"><?= e($mb['title']) ?>
                    <?php if (!$mb['is_active'] || (int)$mb['stock'] <= 0): ?><span class="badge bg-secondary">gösterilmez</span><?php elseif ($mb['store_id'] && $home_scope): ?><span class="badge bg-secondary">sahaf</span><?php endif; ?></div>
                <button class="btn btn-sm btn-outline-danger py-0" title="Çıkar"><i class="bi bi-x-lg"></i></button>
            </form>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
</div>
<script>
(function () {
    var rule = document.getElementById('scRule'), form = document.getElementById('scForm');
    function sync() {
        var v = rule.value;
        document.querySelectorAll('.rule-opt').forEach(function (el) { el.classList.toggle('d-none', el.dataset.for.split(' ').indexOf(v) < 0); });
        var l = document.querySelector('.rule-lbl'); if (l) l.textContent = v === 'publisher' ? 'Yayınevi' : 'Yazar';
    }
    rule.addEventListener('change', sync); sync();
    // Önizleme sayfayı yenilediğinde yazılanlar kaybolmasın
    try {
        var d = JSON.parse(sessionStorage.getItem('scFormDraft') || 'null'); sessionStorage.removeItem('scFormDraft');
        if (d && location.search.indexOf('pv=') >= 0) {
            form.title.value = d.title; form.type.value = d.type; form.view_all_url.value = d.url; form.is_active.checked = !!d.active;
            var r = form.querySelector('[name=icon][value="' + d.icon + '"]'); if (r) r.checked = true;
        }
    } catch (e) {}
    document.getElementById('scPreviewBtn').addEventListener('click', function () {
        var v = rule.value, val = '';
        if (v === 'category') val = form.rule_category.value;
        if (v === 'author' || v === 'publisher') { alert('Yazar/yayınevi önizlemesi için önce kaydedin.'); return; }
        var pv = {auto_rule: v, rule_value: val, item_count: form.item_count.value, only_cover: form.only_cover.checked ? 1 : 0};
        try { sessionStorage.setItem('scFormDraft', JSON.stringify({title: form.title.value, icon: (form.querySelector('[name=icon]:checked') || {}).value, type: form.type.value, url: form.view_all_url.value, active: form.is_active.checked})); } catch (e) {}
        var q = new URLSearchParams(location.search); q.set('pv', JSON.stringify(pv));
        location.search = q.toString();
    });
})();
</script>
<?php
    return;
endif;

// ----- Liste -----
$list = db_fetch_all("SELECT s.*, (SELECT COUNT(*) FROM book_showcase bs WHERE bs.showcase_id = s.id) AS manual_count FROM showcases s ORDER BY s.sort_order ASC, s.id ASC");
$last_i = count($list) - 1;
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="text-muted fs-7">Ana sayfadaki ürün bölümleri; yukarıdan aşağıya bu sırayla görünür. Kitapsız (boş) bölümler ana sayfada gizlenir.</div>
    <div class="d-flex gap-2 flex-wrap">
        <form method="post" action="<?= $self ?>" class="d-flex gap-2">
            <input type="hidden" name="token" value="<?= e($sc_token) ?>"><input type="hidden" name="op" value="quick_cat">
            <select name="category_id" class="form-select form-select-sm" style="width:220px" required><option value="">Kategoriden yeni bölüm…</option><?= sc_category_options(0) ?></select>
            <button class="btn btn-sm btn-outline-dark text-nowrap">Bölüm oluştur</button>
        </form>
        <a href="<?= $self ?>&action=new" class="btn btn-sm btn-danger"><i class="bi bi-plus-lg me-1"></i> Yeni bölüm</a>
    </div>
</div>
<div class="card shadow-sm border-0">
<div class="table-responsive">
<table class="table align-middle mb-0">
    <thead class="table-light"><tr><th style="width:90px">Sıra</th><th>Başlık</th><th>Kural</th><th class="text-center">Elle eklenen</th><th class="text-center">Gösterilecek</th><th class="text-center">Aktif</th><th class="text-end">İşlem</th></tr></thead>
    <tbody>
    <?php foreach ($list as $i => $s):
        $shown_n = count(showcase_books($s, $home_scope, ['dedupe' => false]));
        $post = function ($op, $label, $cls, $extra = '') use ($self, $sc_token, $s) {
            return '<form method="post" action="' . $self . '" class="d-inline"' . $extra . '><input type="hidden" name="token" value="' . e($sc_token) . '"><input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . (int)$s['id'] . '">' . $label . '</form>';
        };
    ?>
        <tr class="<?= $s['is_active'] ? '' : 'table-secondary' ?>">
            <td class="text-nowrap">
                <?= $post('up', '<button class="btn btn-sm btn-light py-0 px-1" title="Yukarı"' . ($i === 0 ? ' disabled' : '') . '><i class="bi bi-arrow-up"></i></button>', '') ?>
                <?= $post('down', '<button class="btn btn-sm btn-light py-0 px-1" title="Aşağı"' . ($i === $last_i ? ' disabled' : '') . '><i class="bi bi-arrow-down"></i></button>', '') ?>
            </td>
            <td class="fw-semibold"><i class="bi <?= e($s['icon']) ?> text-danger me-1"></i><?= e($s['title']) ?> <small class="text-muted fw-normal"><?= $s['type'] === 'scroll' ? 'kaydırma' : 'ızgara' ?> · <?= (int)$s['item_count'] ?></small></td>
            <td class="fs-7"><?= e(showcase_rule_text($s)) ?></td>
            <td class="text-center"><?= (int)$s['manual_count'] ?></td>
            <td class="text-center"><span class="badge <?= $shown_n ? 'bg-success' : 'bg-warning text-dark' ?>"><?= $shown_n ?></span></td>
            <td class="text-center"><?= $post('toggle', '<div class="form-check form-switch d-inline-block m-0"><input class="form-check-input" type="checkbox" role="switch" ' . ($s['is_active'] ? 'checked' : '') . ' onchange="this.form.submit()" aria-label="Aktif"></div>', '') ?></td>
            <td class="text-end text-nowrap">
                <a href="<?= $self ?>&action=edit&id=<?= (int)$s['id'] ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil"></i></a>
                <?= $post('delete', '<button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>', '', ' onsubmit="return confirm(\'Bu bölüm silinsin mi? Kitaplar silinmez, yalnızca vitrin bağları kalkar.\')"') ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted py-4">Henüz bölüm yok.</td></tr><?php endif; ?>
    </tbody>
</table>
</div>
</div>
