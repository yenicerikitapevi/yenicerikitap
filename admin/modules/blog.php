<?php
/**
 * ADMIN MODULE: Blog (p=Blog) — yazı listesi, ekle / düzenle, yayınla (taslak / yayında / ileri tarih), sil
 * Adresler: index.php?p=Blog (liste), &new=1 (yeni yazı), &edit=ID (düzenle)
 */
if (!defined('SITE_URL')) exit;
blog_ensure_schema();

$base_url = 'index.php?p=Blog';
$now = blog_now();

/* ------------------------------------------------------------------ */
/* İşlemler                                                            */
/* ------------------------------------------------------------------ */
// Üye yazısını onayla / reddet (red nedeni zorunlu)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['approve', 'reject'], true)) {
    if (!blog_csrf_ok()) {
        set_flash('danger', 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        redirect($base_url);
    }
    $pid = (int)($_POST['id'] ?? 0);
    if ($_POST['action'] === 'approve') {
        $r = bp_review_approve($pid);
        if ($r['ok']) log_action('Üye Yazısı Onaylandı', 'Blog', $pid, $r['msg']);
        set_flash($r['ok'] ? ($r['warn'] ? 'warning' : 'success') : 'danger', $r['msg'] . ($r['warn'] ? ' ' . implode(' | ', $r['warn']) : ''));
    } else {
        $r = bp_review_reject($pid, (string)($_POST['reason'] ?? ''));
        if ($r['ok']) log_action('Üye Yazısı Reddedildi', 'Blog', $pid, mb_substr((string)($_POST['reason'] ?? ''), 0, 200, 'UTF-8'));
        set_flash($r['ok'] ? 'success' : 'danger', $r['msg']);
    }
    redirect($base_url . '&durum=bekleyen');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!blog_csrf_ok()) {
        set_flash('danger', 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        redirect($base_url);
    }
    $del = db_fetch("SELECT id, title, cover_image, content FROM blog_posts WHERE id = ?", [(int)($_POST['id'] ?? 0)]);
    if ($del) {
        bp_post_revoke((int)$del['id']); // üye yazısıysa verilen puan geri alınır (kayıt defterde kalır)
        db_query("DELETE FROM blog_posts WHERE id = ?", [$del['id']]);
        blog_delete_image($del['cover_image']);
        foreach (blog_content_images($del['content']) as $img) blog_delete_image($img);
        log_action('Blog Yazısı Silindi', 'Blog', (int)$del['id'], $del['title']);
        set_flash('success', 'Yazı silindi.');
    }
    redirect($base_url);
}

$edit_id = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$is_form = isset($_GET['new']) || $edit_id > 0 || (($_POST['action'] ?? '') === 'save');

$post = [
    'id' => 0, 'title' => '', 'slug' => '', 'excerpt' => '', 'content' => '', 'cover_image' => '', 'category_id' => '',
    'tags' => '', 'author_name' => '', 'status' => 'taslak', 'is_featured' => 0, 'seo_title' => '', 'seo_description' => '', 'published_at' => '',
];
$errors = [];

if ($is_form) {
    if ($edit_id > 0) {
        $row = db_fetch("SELECT * FROM blog_posts WHERE id = ?", [$edit_id]);
        if (!$row) {
            set_flash('danger', 'Yazı bulunamadı.');
            redirect($base_url);
        }
        $post = array_merge($post, $row);
    }
    $is_member_post = $edit_id > 0 && ($post['author_type'] ?? '') === 'member';
    $old_status = (string)$post['status'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
        if (!blog_csrf_ok()) {
            $errors[] = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        }
        $in = function ($k, $max) { return mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max, 'UTF-8'); };
        $old_cover = $post['cover_image'];
        $old_status = $post['status'];
        $old_content = $post['content'];

        $post['title']       = $in('title', 200);
        $post['excerpt']     = $in('excerpt', 400);
        $post['tags']        = $in('tags', 255);
        $post['author_name'] = $in('author_name', 120);
        $post['seo_title']   = $in('seo_title', 70);
        $post['seo_description'] = $in('seo_description', 170);
        $post['is_featured'] = !empty($_POST['is_featured']) ? 1 : 0;
        // 'onay_bekliyor' / 'reddedildi' yalnızca yazı zaten o durumdaysa korunabilir
        $st_in = (string)($_POST['status'] ?? '');
        $post['status']      = $st_in === 'yayinda' ? 'yayinda' : (in_array($old_status, ['onay_bekliyor', 'reddedildi'], true) && $st_in === $old_status ? $old_status : 'taslak');
        $post['content']     = blog_sanitize_html((string)($_POST['content'] ?? ''), $is_member_post);
        $cat = (int)($_POST['category_id'] ?? 0);
        $post['category_id'] = ($cat > 0 && db_fetch("SELECT id FROM blog_categories WHERE id = ?", [$cat])) ? $cat : null;

        $slug = blog_slugify($in('slug', 200) !== '' ? $in('slug', 200) : $post['title']);
        if (blog_reserved_slug($slug)) $slug .= '-yazi';
        $base = $slug;
        for ($n = 2; db_fetch("SELECT id FROM blog_posts WHERE slug = ? AND id <> ?", [$slug, $edit_id]); $n++) {
            $slug = $base . '-' . $n;
        }
        $post['slug'] = $slug;

        $pub_in = trim((string)($_POST['published_at'] ?? ''));
        $pub = blog_input_to_utc($pub_in);
        if ($pub_in !== '' && $pub === null) $errors[] = 'Yayın tarihi anlaşılamadı.';
        // Yayında + tarih boş = şimdi; yayında + ileri tarih = zamanlanmış (o anda kendiliğinden görünür)
        $post['published_at'] = $post['status'] === 'yayinda' ? ($pub ?: ($post['published_at'] ?: $now)) : $pub;

        if ($post['title'] === '') $errors[] = 'Başlık boş olamaz.';
        if (trim(strip_tags($post['content'])) === '' && stripos($post['content'], '<img') === false && stripos($post['content'], '[kitap:') === false) $errors[] = 'Yazı metni boş olamaz.';

        // Yapay zekâ taslağı: onay kutusu ve kalite kapısı olmadan yayına alınamaz
        foreach (blogai_publish_errors($post, $old_status) as $ai_err) $errors[] = $ai_err;

        $remove_cover = !empty($_POST['remove_cover']);
        $has_upload = !empty($_FILES['cover']['name']);
        $new_cover = null;
        if (!$errors) {
            // Görsel en son yüklenir: önce her alan doğrulanır, böylece hatalı formdan artık dosya kalmaz
            if ($has_upload) {
                try {
                    $new_cover = blog_save_image($_FILES['cover']);
                } catch (RuntimeException $ex) {
                    $errors[] = 'Kapak görseli: ' . $ex->getMessage();
                }
            }
        }
        if (!$errors) {
            $cover = $new_cover ?: ($remove_cover ? null : ($old_cover ?: null));
            $vals = [
                $post['title'], $post['slug'], $post['excerpt'] !== '' ? $post['excerpt'] : null, $post['content'], $cover,
                $post['category_id'], $post['tags'] !== '' ? $post['tags'] : null, blog_tag_slugs($post['tags']),
                $post['author_name'] !== '' ? $post['author_name'] : null, $post['status'], $post['is_featured'],
                $post['seo_title'] !== '' ? $post['seo_title'] : null, $post['seo_description'] !== '' ? $post['seo_description'] : null,
                $post['published_at'], blog_word_count($post['content']),
            ];
            try {
                global $pdo;
                $pdo->beginTransaction();
                // Diğerlerinin öne çıkarma işareti yalnızca bu yazı şu an yayındaysa kalkar (taslak/zamanlanmış yazı canlıdaki öne çıkanı boşa düşürmesin;
                // birden çok işaretliyse blog_featured_post en yeni yayındakini gösterir)
                if ($post['is_featured'] && $post['status'] === 'yayinda' && !empty($post['published_at']) && $post['published_at'] <= blog_now()) {
                    db_query("UPDATE blog_posts SET is_featured = 0 WHERE id <> ?", [$edit_id]);
                }
                if ($edit_id > 0) {
                    db_query("UPDATE blog_posts SET title=?, slug=?, excerpt=?, content=?, cover_image=?, category_id=?, tags=?, tag_slugs=?, author_name=?, status=?, is_featured=?, seo_title=?, seo_description=?, published_at=?, word_count=?, updated_at=? WHERE id=?", array_merge($vals, [$now, $edit_id]));
                    $saved_id = $edit_id;
                } else {
                    db_query("INSERT INTO blog_posts (title, slug, excerpt, content, cover_image, category_id, tags, tag_slugs, author_name, status, is_featured, seo_title, seo_description, published_at, word_count, author_type, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'admin',?,?)", array_merge($vals, [$now, $now]));
                    $saved_id = (int)db_last_id();
                }
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($new_cover) blog_delete_image($new_cover);
                $errors[] = 'Kaydedilemedi: ' . $ex->getMessage();
            }
        }
        if (!$errors) {
            // Artık kullanılmayan dosyaları sil: değiştirilen / kaldırılan kapak ve metinden çıkarılan görseller
            if ($old_cover && $old_cover !== $cover) blog_delete_image($old_cover);
            $kept = array_merge(blog_content_images($post['content']), $cover ? [$cover] : []);
            foreach (blog_content_images($old_content) as $img) {
                if (!in_array($img, $kept, true)) blog_delete_image($img);
            }
            log_action($edit_id ? 'Blog Yazısı Güncellendi' : 'Blog Yazısı Eklendi', 'Blog', $saved_id, $post['title'] . ' (' . $post['status'] . ')');
            $pt_warn = '';
            if ($is_member_post) {
                // Üye yazısı: yayındaysa puan ver, yayından kalktıysa geri al; onay bekleyen yazı buradan yayınlandıysa üyeye haber ver
                $aw = bp_sync_post($saved_id);
                if ($aw && $aw['status'] === 'verildi' && !empty($aw['new'])) $pt_warn = ' ' . bp_fmt($aw['points']) . ' puan tanımlandı.';
                elseif ($aw && in_array($aw['status'], ['verilmedi', 'bekliyor'], true)) $pt_warn = ' Puan verilmedi: ' . $aw['note'] . '.';
                if ($post['status'] === 'yayinda' && in_array($old_status, ['onay_bekliyor', 'reddedildi'], true)) {
                    try { bp_notify_member_review($saved_id, true, '', $aw); } catch (Throwable $ex) { error_log('[Yeniceri] ' . $ex->getMessage()); }
                }
            }
            if ($post['status'] === 'taslak') $msg = 'Taslak kaydedildi.';
            elseif ($post['status'] === 'onay_bekliyor') $msg = 'Yazı onay bekliyor durumunda kaydedildi.';
            elseif ($post['status'] === 'reddedildi') $msg = 'Yazı reddedilmiş olarak kaydedildi.';
            elseif ($post['published_at'] > $now) $msg = 'Yazı ' . blog_local($post['published_at'], 'd.m.Y H:i') . ' tarihinde yayınlanacak.';
            else $msg = 'Yazı yayında.';
            set_flash('success', $msg . $pt_warn);
            redirect($base_url . '&edit=' . $saved_id);
        }
        $post['cover_image'] = $old_cover; // hata varsa eski kapak bilgisi korunur
    }
}

$csrf = blog_csrf_token();

/* ------------------------------------------------------------------ */
/* Yazı formu                                                          */
/* ------------------------------------------------------------------ */
if ($is_form):
    $cats = blog_categories();
    $is_live = $edit_id && blog_is_live($post);
    $pub_local = $post['published_at'] ? blog_local($post['published_at'], 'Y-m-d\TH:i') : '';
    $cover_u = blog_img_url($post['cover_image']);
?>
<style>
.bl-ed .ed-title { font-size: 1.6rem; font-weight: 800; border: 0; border-bottom: 2px solid #e5e7eb; border-radius: 0; padding: 4px 0; box-shadow: none !important; }
.bl-ed .ed-slug { display: flex; align-items: center; gap: 4px; color: #6b7280; font-size: .85rem; margin: 6px 0 16px; }
.bl-ed .ed-slug input { border: 0; border-bottom: 1px dashed #c4c9d2; flex: 1; padding: 2px 0; background: transparent; font-size: .85rem; color: #1f2937; outline: 0; }
.bl-tb { display: flex; flex-wrap: wrap; gap: 4px; padding: 8px; background: #f4f5f7; border: 1px solid #d6dae1; border-bottom: 0; border-radius: 10px 10px 0 0; position: sticky; top: 0; z-index: 5; }
.bl-tb button { border: 1px solid transparent; background: #fff; border-radius: 6px; min-width: 34px; height: 34px; padding: 0 8px; font-weight: 700; cursor: pointer; color: #1f2937; }
.bl-tb button:hover { border-color: #ff6a13; color: #ff6a13; }
.bl-tb .sep { width: 1px; background: #d6dae1; margin: 0 4px; }
.bl-area { min-height: 440px; border: 1px solid #d6dae1; border-radius: 0 0 10px 10px; padding: 16px 18px; background: #fff; font: 1.1rem/1.7 Georgia, serif; outline: 0; overflow-wrap: break-word; }
.bl-area:focus { border-color: #ff6a13; }
.bl-area h2 { font: 800 1.6rem/1.25 'Inter', sans-serif; margin: 1.2em 0 .4em; }
.bl-area h3 { font: 750 1.3rem/1.3 'Inter', sans-serif; margin: 1.1em 0 .4em; }
.bl-area blockquote { border-left: 4px solid #ff6a13; background: #fff1e7; margin: 1em 0; padding: .4em 1em; font-style: italic; }
.bl-area img { max-width: 100%; height: auto; border-radius: 8px; }
.bl-area a { color: #e85a05; }
.bl-cnt { float: right; font-size: .75rem; font-weight: 600; color: #6b7280; }
.bl-cnt.over { color: #b42318; }
.bl-gprev { border: 1px solid #eceef2; border-radius: 10px; padding: 12px; font-family: Arial, sans-serif; background: #fff; }
.bl-gprev .u { color: #202124; font-size: .78rem; }
.bl-gprev .t { color: #1a0dab; font-size: 1.1rem; line-height: 1.3; margin: 2px 0; }
.bl-gprev .d { color: #4d5156; font-size: .85rem; line-height: 1.45; }
.bl-books-res { max-height: 260px; overflow: auto; margin-top: 8px; }
.bl-books-res button { display: flex; gap: 10px; align-items: center; width: 100%; text-align: left; background: #fff; border: 1px solid #eceef2; border-radius: 9px; padding: 6px; margin-bottom: 6px; cursor: pointer; font-size: .85rem; }
.bl-books-res button:hover { border-color: #ff6a13; }
.bl-books-res img { width: 32px; height: 46px; object-fit: cover; border-radius: 4px; background: #eee; flex: none; }
.bl-books-res small { display: block; color: #6b7280; }
.bl-cover-box { border: 2px dashed #d6dae1; border-radius: 10px; padding: 10px; text-align: center; cursor: pointer; color: #6b7280; display: block; font-size: .85rem; }
.bl-cover-box img { width: 100%; aspect-ratio: 16/10; object-fit: cover; border-radius: 8px; margin-bottom: 8px; }
</style>

<form method="POST" enctype="multipart/form-data" id="blForm" class="bl-ed">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)$edit_id ?>">
    <textarea name="content" id="blContent" hidden><?= e($post['content']) ?></textarea>

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h5 class="fw-bold text-dark mb-0"><i class="bi bi-journal-text text-danger me-2"></i><?= $edit_id ? 'Yazıyı düzenle' : 'Yeni yazı' ?></h5>
        <div class="d-flex gap-2">
            <a href="<?= e($base_url) ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-3">Listeye dön</a>
            <?php if ($edit_id): ?><a href="<?= e(blog_url($post['slug'])) ?>" target="_blank" rel="noopener" class="btn btn-outline-dark btn-sm rounded-pill px-3"><?= $is_live ? 'Yazıyı gör' : 'Önizle' ?> <i class="bi bi-box-arrow-up-right"></i></a><?php endif; ?>
            <button class="btn btn-danger btn-sm rounded-pill px-4" type="submit">Kaydet</button>
        </div>
    </div>

    <?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <input type="text" class="form-control ed-title" name="title" id="blTitle" value="<?= e($post['title']) ?>" placeholder="Yazının başlığı" required maxlength="200">
                <div class="ed-slug">kitaplarinefendisi.com/blog/<input type="text" name="slug" id="blSlug" value="<?= e($post['slug']) ?>" placeholder="otomatik-olusur" maxlength="200"></div>

                <label class="form-label fs-7 fw-semibold" for="blExcerpt">Kısa özet <span class="text-muted fw-normal">(başlığın altında ve kartlarda görünür)</span> <span class="bl-cnt" data-for="blExcerpt" data-max="300"></span></label>
                <textarea name="excerpt" id="blExcerpt" class="form-control mb-3" rows="2" maxlength="400"><?= e($post['excerpt']) ?></textarea>

                <label class="form-label fs-7 fw-semibold">Yazı <span class="text-muted fw-normal">(H2 / H3 ara başlıkları "İçindekiler"e eklenir)</span></label>
                <div class="bl-tb" id="blTb" role="toolbar" aria-label="Biçimlendirme">
                    <button type="button" data-cmd="h2" title="Başlık (H2)">H2</button>
                    <button type="button" data-cmd="h3" title="Alt başlık (H3)">H3</button>
                    <button type="button" data-cmd="p" title="Normal paragraf">¶</button>
                    <span class="sep"></span>
                    <button type="button" data-cmd="bold" title="Kalın"><b>B</b></button>
                    <button type="button" data-cmd="italic" title="İtalik"><i>I</i></button>
                    <button type="button" data-cmd="underline" title="Altı çizili"><u>U</u></button>
                    <span class="sep"></span>
                    <button type="button" data-cmd="ul" title="Madde listesi"><i class="bi bi-list-ul"></i></button>
                    <button type="button" data-cmd="ol" title="Numaralı liste"><i class="bi bi-list-ol"></i></button>
                    <button type="button" data-cmd="quote" title="Alıntı"><i class="bi bi-quote"></i></button>
                    <span class="sep"></span>
                    <button type="button" data-cmd="link" title="Bağlantı ekle"><i class="bi bi-link-45deg"></i></button>
                    <button type="button" data-cmd="unlink" title="Bağlantıyı kaldır"><i class="bi bi-link-break"></i></button>
                    <button type="button" data-cmd="image" title="Görsel ekle"><i class="bi bi-image"></i></button>
                    <button type="button" data-cmd="clear" title="Biçimi temizle"><i class="bi bi-eraser"></i></button>
                    <input type="file" id="blImgFile" accept="image/jpeg,image/png,image/webp" hidden>
                </div>
                <div class="bl-area" id="blArea" contenteditable="true" spellcheck="true" role="textbox" aria-multiline="true" aria-label="Yazı metni"></div>
            </div>
        </div>

        <div class="col-lg-4">
            <?= blogai_editor_panel($post) ?>
            <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
                <h6 class="fw-bold mb-3">Yayın</h6>
                <div class="btn-group w-100 mb-3" role="group">
                    <?php if (in_array($post['status'], ['onay_bekliyor', 'reddedildi'], true)): ?>
                        <input type="radio" class="btn-check" name="status" id="stO" value="<?= e($post['status']) ?>" checked><label class="btn btn-outline-warning" for="stO"><?= $post['status'] === 'onay_bekliyor' ? 'Onay bekliyor' : 'Reddedildi' ?></label>
                    <?php endif; ?>
                    <input type="radio" class="btn-check" name="status" id="stT" value="taslak" <?= !in_array($post['status'], ['yayinda', 'onay_bekliyor', 'reddedildi'], true) ? 'checked' : '' ?>><label class="btn btn-outline-secondary" for="stT">Taslak</label>
                    <input type="radio" class="btn-check" name="status" id="stY" value="yayinda" <?= $post['status'] === 'yayinda' ? 'checked' : '' ?>><label class="btn btn-outline-danger" for="stY">Yayınla</label>
                </div>
                <label class="form-label fs-7 fw-semibold" for="blPub">Yayın tarihi <span class="text-muted fw-normal">(Türkiye saati)</span></label>
                <input type="datetime-local" name="published_at" id="blPub" class="form-control mb-1" value="<?= e($pub_local) ?>">
                <div class="fs-8 text-muted mb-3">Boş bırakılırsa hemen yayınlanır. İleri bir tarih seçerseniz yazı o tarihte kendiliğinden görünür (zamanlanmış).</div>
                <?php if ($edit_id): ?>
                    <div class="fs-8 mb-3">
                        Durum:
                        <?php if ($post['status'] === 'onay_bekliyor'): ?><span class="badge bg-warning text-dark">Onay bekliyor</span>
                        <?php elseif ($post['status'] === 'reddedildi'): ?><span class="badge bg-danger">Reddedildi</span>
                        <?php elseif ($post['status'] !== 'yayinda'): ?><span class="badge bg-secondary">Taslak</span>
                        <?php elseif ($post['published_at'] > $now): ?><span class="badge bg-warning text-dark">Zamanlanmış</span>
                        <?php else: ?><span class="badge bg-success">Yayında</span><?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="is_featured" value="1" id="blFeat" <?= $post['is_featured'] ? 'checked' : '' ?>><label class="form-check-label fs-7" for="blFeat">Blog ana sayfasında öne çıkar <span class="text-muted">(tek yazı)</span></label></div>
                <button class="btn btn-danger rounded-pill w-100" type="submit">Kaydet</button>
            </div>

            <?php if ($is_member_post): ?>
                <div class="card border-0 shadow-sm rounded-4 p-3 mb-3 fs-8">
                    <h6 class="fw-bold mb-2">Üye yazısı</h6>
                    <div>Üye no: <b>#<?= (int)$post['author_user_id'] ?></b> · yazıda görünen ad: <b><?= e($post['author_name']) ?></b></div>
                    <?php if (!empty($post['quality_flag'])): ?><div class="text-danger mt-1"><b>Kalite uyarısı:</b> <?= e($post['quality_flag']) ?> (puan verilmez; yayınlayabilirsiniz)</div><?php endif; ?>
                    <?php if (!empty($post['review_note'])): ?><div class="mt-1">Red nedeni: <?= e($post['review_note']) ?></div><?php endif; ?>
                    <?php if (($post['points_status'] ?? '') === 'verildi'): ?><div class="mt-1 text-success">Verilen puan: <?= bp_fmt($post['points_awarded']) ?></div><?php elseif (!empty($post['points_note'])): ?><div class="mt-1 text-muted">Puan: <?= e($post['points_note']) ?></div><?php endif; ?>
                    <div class="text-muted mt-1">Dış bağlantılar rel="nofollow ugc noopener" ile yayınlanır.</div>
                </div>
            <?php endif; ?>

            <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
                <h6 class="fw-bold mb-3">Kapak görseli</h6>
                <label class="bl-cover-box" for="blCover">
                    <img alt="" id="blCoverPrev" <?= $cover_u !== '' ? 'src="' . e($cover_u) . '"' : 'style="display:none"' ?>>
                    <span>Görsel seç (JPG, PNG, WEBP; en çok 1600 px'e küçültülür)</span>
                </label>
                <input type="file" name="cover" id="blCover" accept="image/jpeg,image/png,image/webp" hidden>
                <?php if ($cover_u !== ''): ?><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="remove_cover" value="1" id="blRmCover"><label class="form-check-label fs-7" for="blRmCover">Kapak görselini kaldır</label></div><?php endif; ?>
            </div>

            <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
                <h6 class="fw-bold mb-3">Kitap kartı ekle</h6>
                <input type="search" id="blBookQ" class="form-control form-control-sm" placeholder="Kitap adı, yazar ya da kitap no yazın" autocomplete="off">
                <div class="bl-books-res" id="blBookRes"></div>
                <div class="fs-8 text-muted mt-1">Kitaba tıklayın: imlecin olduğu yere <code>[kitap:no]</code> kartı eklenir. Yazının sonunda "Bu yazıda geçen kitaplar" kutusu otomatik oluşur.</div>
            </div>

            <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
                <h6 class="fw-bold mb-3">Kategori ve etiketler</h6>
                <label class="form-label fs-7 fw-semibold" for="blCat">Kategori</label>
                <select name="category_id" id="blCat" class="form-select form-select-sm mb-3">
                    <option value="">Seçin</option>
                    <?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$post['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
                </select>
                <label class="form-label fs-7 fw-semibold" for="blTags">Etiketler <span class="text-muted fw-normal">(virgülle)</span></label>
                <input type="text" name="tags" id="blTags" class="form-control form-control-sm mb-3" value="<?= e($post['tags']) ?>" maxlength="255" placeholder="Nihal Atsız, Tarihi Roman">
                <label class="form-label fs-7 fw-semibold" for="blAuthor">Yazar adı <span class="text-muted fw-normal">(boşsa "Kitapların Efendisi")</span></label>
                <input type="text" name="author_name" id="blAuthor" class="form-control form-control-sm" value="<?= e($post['author_name']) ?>" maxlength="120">
            </div>

            <div class="card border-0 shadow-sm rounded-4 p-3">
                <h6 class="fw-bold mb-3">Google'da görünüm (SEO)</h6>
                <label class="form-label fs-7 fw-semibold" for="blSeoT">Başlık <span class="bl-cnt" data-for="blSeoT" data-max="60"></span></label>
                <input type="text" name="seo_title" id="blSeoT" class="form-control form-control-sm mb-3" value="<?= e($post['seo_title']) ?>" maxlength="70" placeholder="Boşsa yazı başlığı kullanılır">
                <label class="form-label fs-7 fw-semibold" for="blSeoD">Açıklama <span class="bl-cnt" data-for="blSeoD" data-max="160"></span></label>
                <textarea name="seo_description" id="blSeoD" class="form-control form-control-sm mb-3" rows="3" maxlength="170" placeholder="Boşsa kısa özet kullanılır"><?= e($post['seo_description']) ?></textarea>
                <div class="bl-gprev"><div class="u">kitaplarinefendisi.com › blog › <span id="gU"></span></div><div class="t" id="gT"></div><div class="d" id="gD"></div></div>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    var CSRF = <?= json_encode($csrf) ?>;
    var area = document.getElementById('blArea'), field = document.getElementById('blContent'), form = document.getElementById('blForm');
    var savedRange = null;

    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) {}
    area.innerHTML = field.value.trim() !== '' ? field.value : '<p><br></p>';

    function saveRange() {
        var s = window.getSelection();
        if (s.rangeCount && area.contains(s.anchorNode)) savedRange = s.getRangeAt(0).cloneRange();
    }
    ['keyup', 'mouseup', 'focus', 'input'].forEach(function (ev) { area.addEventListener(ev, saveRange); });
    function restoreRange() {
        area.focus();
        if (savedRange) { var s = window.getSelection(); s.removeAllRanges(); s.addRange(savedRange); }
    }
    function exec(cmd, val) { restoreRange(); document.execCommand(cmd, false, val || null); saveRange(); }
    // Görsel ve kitap kartı gibi blokları imlecin bulunduğu paragrafın hemen altına ekler (imleç yoksa sona)
    function insertBlock(html) {
        var tmp = document.createElement('div'); tmp.innerHTML = html;
        var el = tmp.firstChild, ref = null;
        if (savedRange && area.contains(savedRange.endContainer)) {
            ref = savedRange.endContainer;
            if (ref === area) ref = area.childNodes[Math.max(0, savedRange.endOffset - 1)] || null;
            while (ref && ref.parentNode !== area) ref = ref.parentNode;
        }
        if (ref && ref.nodeType === 1 && ref.textContent.trim() === '' && !ref.querySelector('img') && ref.tagName === 'P') {
            area.replaceChild(el, ref);
        } else if (ref) {
            area.insertBefore(el, ref.nextSibling);
        } else {
            area.appendChild(el);
        }
        if (!el.nextSibling) { var tail = document.createElement('p'); tail.innerHTML = '<br>'; area.appendChild(tail); }
        var r = document.createRange(); r.setStartAfter(el); r.collapse(true); savedRange = r;
        area.dispatchEvent(new Event('input'));
    }
    function esc(s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

    // Yapıştırma: biçimsiz metin olarak (paragraflara bölünür); site HTML'i zaten sunucuda da temizlenir
    area.addEventListener('paste', function (ev) {
        ev.preventDefault();
        var t = (ev.clipboardData || window.clipboardData).getData('text/plain').replace(/\r/g, '');
        var html = t.split(/\n{2,}/).map(function (p) { return p.trim() === '' ? '' : '<p>' + esc(p).replace(/\n/g, '<br>') + '</p>'; }).join('');
        document.execCommand('insertHTML', false, html);
    });

    document.getElementById('blTb').addEventListener('mousedown', function (ev) { ev.preventDefault(); }); // seçimi kaybettirme
    document.getElementById('blTb').addEventListener('click', function (ev) {
        var b = ev.target.closest('button[data-cmd]');
        if (!b) return;
        var c = b.getAttribute('data-cmd');
        if (c === 'h2' || c === 'h3' || c === 'p') exec('formatBlock', c);
        else if (c === 'quote') exec('formatBlock', 'blockquote');
        else if (c === 'ul') exec('insertUnorderedList');
        else if (c === 'ol') exec('insertOrderedList');
        else if (c === 'clear') { exec('removeFormat'); exec('formatBlock', 'p'); }
        else if (c === 'link') {
            var url = window.prompt('Bağlantı adresi (https://...):', 'https://');
            if (url && /^(https?:\/\/|\/|mailto:|tel:)/i.test(url)) exec('createLink', url);
        } else if (c === 'image') { saveRange(); document.getElementById('blImgFile').click(); }
        else exec(c);
    });

    // Yazı içine görsel yükleme
    document.getElementById('blImgFile').addEventListener('change', function () {
        var f = this.files[0], inp = this;
        if (!f) return;
        var fd = new FormData(); fd.append('image', f);
        fetch('blog_api.php?a=upload', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.url) { alert(j.error || 'Görsel yüklenemedi.'); return; }
                insertBlock('<p><img src="' + esc(j.url) + '" alt=""></p>');
            })
            .catch(function () { alert('Görsel yüklenemedi.'); })
            .then(function () { inp.value = ''; });
    });

    // Kitap kartı arama
    var q = document.getElementById('blBookQ'), res = document.getElementById('blBookRes'), timer;
    q.addEventListener('input', function () {
        clearTimeout(timer);
        var v = q.value.trim();
        if (v.length < 2 && !/^\d+$/.test(v)) { res.innerHTML = ''; return; }
        timer = setTimeout(function () {
            fetch('blog_api.php?a=books&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (list) {
                    res.innerHTML = '';
                    if (!Array.isArray(list) || !list.length) { res.innerHTML = '<div class="fs-8 text-muted">Sonuç yok.</div>'; return; }
                    list.forEach(function (b) {
                        var btn = document.createElement('button'); btn.type = 'button';
                        var img = document.createElement('img'); img.src = b.image; img.alt = '';
                        var d = document.createElement('div'); d.textContent = b.title;
                        var s = document.createElement('small'); s.textContent = (b.author || '') + ' · ' + b.price + (b.stock > 0 ? '' : ' · Tükendi') + ' · no ' + b.id;
                        d.appendChild(s); btn.appendChild(img); btn.appendChild(d);
                        btn.addEventListener('click', function () { insertBlock('<p>[kitap:' + b.id + ']</p>'); });
                        res.appendChild(btn);
                    });
                });
        }, 250);
    });

    // Başlıktan adres, sayaçlar, Google önizlemesi
    var title = document.getElementById('blTitle'), slug = document.getElementById('blSlug');
    var touched = slug.value !== '';
    function slugify(s) {
        var map = { 'ç':'c','Ç':'c','ğ':'g','Ğ':'g','ı':'i','I':'i','İ':'i','ö':'o','Ö':'o','ş':'s','Ş':'s','ü':'u','Ü':'u','â':'a','î':'i','û':'u' };
        return s.replace(/[çÇğĞıIİöÖşŞüÜâîû]/g, function (c) { return map[c]; }).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 200);
    }
    slug.addEventListener('input', function () { touched = slug.value !== ''; preview(); });
    title.addEventListener('input', function () { if (!touched) slug.value = slugify(title.value); preview(); });
    function preview() {
        var st = document.getElementById('blSeoT').value || title.value || 'Yazı başlığı';
        var sd = document.getElementById('blSeoD').value || document.getElementById('blExcerpt').value || 'Yazının kısa özeti burada görünür.';
        document.getElementById('gT').textContent = (st + ' | Kitapların Efendisi').slice(0, 70);
        document.getElementById('gD').textContent = sd.slice(0, 160);
        document.getElementById('gU').textContent = slug.value || 'yazi-adresi';
        document.querySelectorAll('.bl-cnt').forEach(function (c) {
            var n = document.getElementById(c.dataset.for).value.length, max = +c.dataset.max;
            c.textContent = n + ' / ' + max; c.classList.toggle('over', n > max);
        });
    }
    ['blSeoT', 'blSeoD', 'blExcerpt'].forEach(function (id) { document.getElementById(id).addEventListener('input', preview); });
    preview();

    // Kapak önizleme
    document.getElementById('blCover').addEventListener('change', function () {
        var f = this.files[0], img = document.getElementById('blCoverPrev');
        if (f) { img.src = URL.createObjectURL(f); img.style.display = 'block'; }
    });

    // Gönderirken editör içeriğini forma yaz; kaydedilmemiş değişiklik uyarısı
    var dirty = false;
    area.addEventListener('input', function () { dirty = true; });
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () {
        dirty = false;
        var text = area.textContent.trim();
        field.value = (text === '' && !area.querySelector('img')) ? '' : area.innerHTML;
    });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
<?php
    return;
endif;

/* ------------------------------------------------------------------ */
/* Yazı listesi                                                        */
/* ------------------------------------------------------------------ */
$durum = (string)($_GET['durum'] ?? '');
$ara = trim(sanitize($_GET['q'] ?? ''));
$where = ['1=1'];
$args = [];
if ($durum === 'taslak')     { $where[] = "p.status = 'taslak'"; }
elseif ($durum === 'bekleyen') { $where[] = "p.status = 'onay_bekliyor'"; }
elseif ($durum === 'yayinda') { $where[] = "p.status = 'yayinda' AND p.published_at <= ?"; $args[] = $now; }
elseif ($durum === 'planli')  { $where[] = "p.status = 'yayinda' AND p.published_at > ?"; $args[] = $now; }
else { $durum = ''; }
if ($ara !== '') {
    $vars = array_values(array_unique([$ara, tr_lower($ara), blog_tr_upper($ara), mb_convert_case(tr_lower($ara), MB_CASE_TITLE, 'UTF-8')]));
    $or = [];
    foreach ($vars as $v) { $or[] = "p.title LIKE ? ESCAPE '\\'"; $args[] = '%' . addcslashes($v, '%_\\') . '%'; }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
bp_sweep();
$posts = db_fetch_all("SELECT p.id, p.title, p.slug, p.status, p.published_at, p.updated_at, p.is_featured, p.cover_image, p.word_count, p.author_type, p.author_name, p.author_user_id, p.quality_flag, p.points_status, p.points_awarded, c.name AS cat_name
                       FROM blog_posts p LEFT JOIN blog_categories c ON c.id = p.category_id
                       WHERE " . implode(' AND ', $where) . " ORDER BY COALESCE(p.published_at, p.updated_at) DESC, p.id DESC", $args);
$counts = [
    '' => (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts")['c'],
    'yayinda' => (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE status = 'yayinda' AND published_at <= ?", [$now])['c'],
    'planli' => (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE status = 'yayinda' AND published_at > ?", [$now])['c'],
    'taslak' => (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE status = 'taslak'")['c'],
    'bekleyen' => (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE status = 'onay_bekliyor'")['c'],
];
$tabs = ['' => 'Tümü', 'yayinda' => 'Yayında', 'planli' => 'Zamanlanmış', 'taslak' => 'Taslak', 'bekleyen' => 'Onay bekleyen'];
?>
<div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h5 class="fw-bold text-dark mb-1"><i class="bi bi-journal-text text-danger me-2"></i>Blog Yazıları</h5>
        <p class="text-muted fs-7 mb-0">Yazılar <a href="/blog" target="_blank" rel="noopener">/blog</a> adresinde yayınlanır. Zamanlanmış yazılar tarihi gelince kendiliğinden görünür.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php?p=BlogPoints" class="btn btn-outline-dark btn-sm rounded-pill px-3"><i class="bi bi-stars me-1"></i>Üye yazıları ve puanlar</a>
        <a href="index.php?p=BlogCategories" class="btn btn-outline-dark btn-sm rounded-pill px-3"><i class="bi bi-tags me-1"></i>Kategoriler</a>
        <a href="<?= e($base_url) ?>&new=1" class="btn btn-danger btn-sm rounded-pill px-3"><i class="bi bi-plus-lg me-1"></i>Yeni yazı</a>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-4">
    <div class="p-3 d-flex flex-wrap gap-2 justify-content-between align-items-center border-bottom">
        <ul class="nav nav-pills fs-7">
            <?php foreach ($tabs as $k => $label): ?>
                <li class="nav-item"><a class="nav-link py-1 <?= $durum === $k ? 'active bg-dark' : 'text-dark' ?>" href="<?= e($base_url . ($k !== '' ? '&durum=' . $k : '')) ?>"><?= e($label) ?> <span class="opacity-75"><?= $counts[$k] ?></span></a></li>
            <?php endforeach; ?>
        </ul>
        <form method="GET" class="d-flex gap-2">
            <input type="hidden" name="p" value="Blog"><?php if ($durum !== ''): ?><input type="hidden" name="durum" value="<?= e($durum) ?>"><?php endif; ?>
            <input type="search" name="q" class="form-control form-control-sm" value="<?= e($ara) ?>" placeholder="Başlıkta ara" style="min-width: 200px;">
            <button class="btn btn-sm btn-outline-dark">Ara</button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 fs-7">
            <thead class="table-light fs-8"><tr><th class="ps-3" style="width:70px"></th><th>Başlık</th><th>Durum</th><th>Kategori</th><th>Tarih</th><th class="pe-3 text-end"></th></tr></thead>
            <tbody>
            <?php foreach ($posts as $p):
                $live = $p['status'] === 'yayinda' && $p['published_at'] <= $now;
                $cu = blog_img_url($p['cover_image']);
            ?>
                <tr>
                    <td class="ps-3"><?php if ($cu !== ''): ?><img src="<?= e($cu) ?>" alt="" style="width:56px;height:38px;object-fit:cover;border-radius:6px"><?php endif; ?></td>
                    <td>
                        <a href="<?= e($base_url . '&edit=' . (int)$p['id']) ?>" class="fw-bold text-dark text-decoration-none"><?= e($p['title']) ?></a>
                        <?php if ($p['is_featured']): ?> <span class="badge bg-danger bg-opacity-10 text-danger">Öne çıkan</span><?php endif; ?>
                        <div class="fs-8 text-muted"><?= (int)$p['word_count'] ?> kelime<?= $p['author_type'] === 'member' ? ' · <i class="bi bi-person"></i> üye #' . (int)$p['author_user_id'] . ' (' . e($p['author_name']) . ')' : '' ?></div>
                        <?php if (!empty($p['quality_flag']) && $p['status'] === 'onay_bekliyor'): ?><div class="fs-8 text-danger"><i class="bi bi-exclamation-triangle"></i> <?= e($p['quality_flag']) ?></div><?php endif; ?>
                    </td>
                    <td><?= $p['status'] === 'onay_bekliyor' ? '<span class="badge bg-warning text-dark">Onay bekliyor</span>' : ($p['status'] === 'reddedildi' ? '<span class="badge bg-danger">Reddedildi</span>' : ($p['status'] === 'taslak' ? '<span class="badge bg-secondary">Taslak</span>' : ($live ? '<span class="badge bg-success">Yayında</span>' : '<span class="badge bg-warning text-dark">Zamanlanmış</span>'))) ?></td>
                    <td><?= e($p['cat_name'] ?: '-') ?></td>
                    <td class="text-nowrap"><?= e($p['published_at'] ? blog_local($p['published_at'], 'd.m.Y H:i') : blog_local($p['updated_at'], 'd.m.Y H:i')) ?></td>
                    <td class="pe-3 text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-dark" href="<?= e($base_url . '&edit=' . (int)$p['id']) ?>">Düzenle</a>
                        <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="<?= e(blog_url($p['slug'])) ?>"><?= $live ? 'Gör' : 'Önizle' ?></a>
                        <?php if ($p['status'] === 'onay_bekliyor'): ?>
                            <form method="POST" class="d-inline"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-sm btn-success">Onayla</button></form>
                            <form method="POST" class="d-inline" onsubmit="var r = prompt('Red nedeni (üyeye e-postayla iletilir):'); if (!r || !r.trim()) return false; this.reason.value = r; return true;"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-warning">Reddet</button></form>
                        <?php endif; ?>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu yazı ve görselleri kalıcı olarak silinsin mi?');">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger">Sil</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$posts): ?><tr><td colspan="6" class="text-center text-muted py-5">Yazı yok. <a href="<?= e($base_url) ?>&new=1">İlk yazıyı ekleyin.</a></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
