<?php
/**
 * STOREFRONT: Üye yazısı gönderme (blog-yazi-gonder.php)
 * Adres: /blog/yazi-gonder  (?id=NN: onay bekleyen ya da reddedilen kendi yazısını düzenleme)
 *
 * - Yalnızca $_SESSION['customer_user'] ile; üye yazı gönderimi ayardan KAPALIYSA "şu an kapalı" der.
 * - Önce tüm alanlar doğrulanır, kapak görseli EN SON ve yalnızca başarıda diske yazılır.
 * - Yazı 'onay_bekliyor' durumunda kaydedilir; yönetici onaylayınca yayınlanır (puan o zaman verilir).
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

$bp_title = 'Yazı Gönder';
$bp_desc = 'Blogumuza yazı gönderin; yazınız editörümüz tarafından incelenip yayınlanır.';
$bp_canonical = '/blog/yazi-gonder';
$bp_robots = 'noindex,follow';

$on = bp_submit_on();
$user = $on ? bp_member() : null;
$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$post = ['title' => '', 'excerpt' => '', 'content' => '', 'category_id' => '', 'tags' => '', 'cover_image' => '', 'status' => '', 'review_note' => '', 'author_name' => ''];
$name_mode = 'takma';
$nick = '';

if ($user && $id) {
    $row = db_fetch("SELECT * FROM blog_posts WHERE id = ? AND author_user_id = ? AND author_type = 'member' AND status IN ('onay_bekliyor', 'reddedildi')", [$id, (int)$user['id']]);
    if (!$row) redirect('/blog/puanlarim');
    $post = array_merge($post, $row);
    if (trim((string)$row['author_name']) !== '') {
        if (trim((string)$row['author_name']) === trim((string)$user['name'])) $name_mode = 'gercek'; else $nick = (string)$row['author_name'];
    }
}
$old_cover = $post['cover_image'];
$cats = $user ? bp_member_categories() : [];
$min_words = bp_int('blogp_min_words');

if ($user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = function ($k, $max) { return mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $max, 'UTF-8'); };
    $post['title']    = $in('title', 200);
    $post['excerpt']  = $in('excerpt', 400);
    $post['tags']     = $in('tags', 255);
    $post['category_id'] = (int)($_POST['category_id'] ?? 0) ?: '';
    // Üyeler metne görsel ya da kitap kartı kodu ekleyemez; dış bağlantılara rel="nofollow ugc noopener" eklenir
    $clean = blog_sanitize_html((string)($_POST['content'] ?? ''), true);
    $clean = preg_replace('~<img\b[^>]*>~i', '', $clean) ?? '';
    $clean = preg_replace('~\[kitap[^\]]*\]~i', '', $clean) ?? '';
    $post['content'] = $clean;
    $words = blog_word_count($clean);
    $name_mode = (($_POST['name_mode'] ?? '') === 'gercek') ? 'gercek' : 'takma';
    $nick = $in('nick', 60);

    if (!blog_csrf_ok()) $errors[] = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
    if (mb_strlen($post['title'], 'UTF-8') < 5) $errors[] = 'Başlık en az 5 karakter olmalı.';
    if ($post['category_id'] === '' || !in_array((int)$post['category_id'], array_map(function ($c) { return (int)$c['id']; }, $cats), true)) {
        $errors[] = 'Listeden bir kategori seçin.'; // kategori sunucuda doğrulanır; "Duyurular" seçilemez
        $post['category_id'] = '';
    }
    if ($words < $min_words) $errors[] = 'Yazı en az ' . $min_words . ' kelime olmalı (şu an ' . $words . ').';
    if ($name_mode === 'takma' && !preg_match('~^[\p{L}\p{N} ._-]{2,30}$~u', $nick)) $errors[] = 'Takma ad 2-30 karakter olmalı; harf, rakam, boşluk, nokta, tire ve alt çizgi kullanılabilir.';
    if (empty($_POST['kural'])) $errors[] = 'Yazının size ait olduğunu ve yayınlanmasına izin verdiğinizi onaylayın.';

    // Tekrar gönderimde bekleyen yazı / aylık yazı sınırı yalnızca yeni (ya da reddedilmiş) yazıda sayılır
    $limit_err = bp_submit_limit_error((int)$user['id'], bp_client_ip(), !$id || $post['status'] === 'reddedildi');
    if ($limit_err) $errors[] = $limit_err;

    $remove_cover = !empty($_POST['remove_cover']);
    $has_upload = !empty($_FILES['cover']['name']);
    $new_cover = null;
    if (!$errors && $has_upload) {
        // Görsel en son yüklenir: önce her alan doğrulanır, hatalı formdan artık dosya kalmaz
        try {
            $new_cover = blog_save_image($_FILES['cover'], 1400);
        } catch (RuntimeException $ex) {
            $errors[] = 'Kapak görseli: ' . $ex->getMessage();
        }
    }
    if (!$errors) {
        // Kapak yalnızca BU yazının kendi kaydındaki dosya olabilir (formdan dosya adı alınmaz)
        $cover = $new_cover ?: ($remove_cover ? null : ($old_cover ?: null));
        $display = $name_mode === 'gercek' ? mb_substr(trim((string)$user['name']), 0, 120, 'UTF-8') : $nick;
        $q = bp_quality($clean, $id);
        $flag = $q['flag'] ? mb_substr(implode('; ', $q['reasons']), 0, 290, 'UTF-8') : null;
        $now = blog_now();
        try {
            global $pdo;
            $pdo->beginTransaction();
            if ($id) {
                db_query("UPDATE blog_posts SET title=?, excerpt=?, content=?, cover_image=?, category_id=?, tags=?, tag_slugs=?, author_name=?, status='onay_bekliyor', word_count=?, quality_flag=?, review_note=NULL, updated_at=? WHERE id=? AND author_user_id=?",
                    [$post['title'], $post['excerpt'] !== '' ? $post['excerpt'] : null, $clean, $cover, (int)$post['category_id'], $post['tags'] !== '' ? $post['tags'] : null, blog_tag_slugs($post['tags']), $display, $words, $flag, $now, $id, (int)$user['id']]);
                $saved = $id;
            } else {
                $slug = blog_slugify($post['title']);
                if (blog_reserved_slug($slug)) $slug .= '-yazi';
                $base = $slug;
                for ($n = 2; db_fetch("SELECT id FROM blog_posts WHERE slug = ?", [$slug]); $n++) $slug = $base . '-' . $n;
                db_query("INSERT INTO blog_posts (title, slug, excerpt, content, cover_image, category_id, tags, tag_slugs, author_name, author_type, author_user_id, status, word_count, quality_flag, is_featured, created_at, updated_at)
                          VALUES (?,?,?,?,?,?,?,?,?,'member',?,'onay_bekliyor',?,?,0,?,?)",
                    [$post['title'], $slug, $post['excerpt'] !== '' ? $post['excerpt'] : null, $clean, $cover, (int)$post['category_id'], $post['tags'] !== '' ? $post['tags'] : null, blog_tag_slugs($post['tags']), $display, (int)$user['id'], $words, $flag, $now, $now]);
                $saved = (int)db_last_id();
            }
            db_query("INSERT INTO blog_submit_log (user_id, ip, created_at) VALUES (?, ?, ?)", [(int)$user['id'], bp_client_ip(), $now]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($new_cover) blog_delete_image($new_cover);
            error_log('[Yeniceri] Üye yazısı kaydedilemedi: ' . $ex->getMessage());
            $errors[] = 'Yazınız şu an kaydedilemedi. Lütfen biraz sonra tekrar deneyin.';
        }
    }
    if (!$errors) {
        if ($old_cover && $old_cover !== $cover) blog_delete_image($old_cover);
        try { bp_notify_admin_new_post($saved); } catch (Throwable $ex) { error_log('[Yeniceri] Yönetici bildirimi: ' . $ex->getMessage()); }
        $_SESSION['blog_user_flash'] = 'Yazınız alındı; editörümüz inceledikten sonra yayınlanacak.' . (bp_points_on() ? ' Yayınlanınca ' . bp_fmt(bp_points_for_words($words)) . ' puan kazanırsınız (kurallar uygunsa).' : '');
        redirect('/blog/puanlarim');
    }
    $post['cover_image'] = $old_cover;
}

require __DIR__ . '/_bp_head.php';
$csrf = blog_csrf_token();
?>
        <div class="bl-hero">
            <div class="bl-crumb"><a href="/">Ana Sayfa</a><span>/</span><a href="/blog">Blog</a></div>
            <h1><?= $id ? 'Yazıyı düzenle' : 'Yazı gönder' ?></h1>
            <p>Kitaplar, okuma ve sahaflık üzerine yazınızı gönderin; editörümüz inceleyip yayınlar.<?php if (bp_points_on()): ?> <a href="/blog/yaz-kazan" class="text-danger fw-semibold">Yaz Kazan nasıl çalışır?</a><?php endif; ?></p>
        </div>

<?php if (!$on): ?>
        <div class="alert alert-secondary mt-4"><i class="bi bi-lock me-1"></i> Üye yazısı gönderimi şu an kapalı. Daha sonra tekrar deneyin.</div>
<?php elseif (!$user): ?>
        <div class="card border-0 shadow-sm rounded-4 p-4 mt-4">
            <p class="mb-3"><strong>Yazı göndermek için üye girişi yapın.</strong></p>
            <div><a class="btn btn-danger rounded-pill px-4" href="hesap.php?a=giris&amp;back=blog-yazi-gonder.php">Giriş yap</a> <a class="btn btn-outline-dark rounded-pill px-4" href="hesap.php?a=kayit">Üye ol</a></div>
        </div>
<?php else: ?>
        <?php if ($post['status'] === 'reddedildi' && $post['review_note']): ?>
            <div class="alert alert-warning mt-3"><strong>Editör notu:</strong> <?= e($post['review_note']) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?><div class="alert alert-danger mt-3"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>

        <div class="card border-0 shadow-sm rounded-4 p-4 my-4">
            <h2 class="h6 fw-bold mb-2">Kurallar</h2>
            <ul class="fs-7 text-secondary mb-0">
                <li>Yazı size ait ve özgün olmalı; kopya yazılar reddedilir. En az <?= (int)$min_words ?> kelime.</li>
                <li>Konu kitap, okuma, yazarlar veya sahaflık olmalı. Reklam, hakaret ve siyasi propaganda içeren yazılar yayınlanmaz.</li>
                <li>Metne görsel eklenemez; dış bağlantılar "nofollow" olarak yayınlanır. Editör yazım ve düzen düzeltmesi yapabilir.</li>
                <?php if (bp_points_on()): ?><li>Puan: her <?= (int)bp_int('blogp_words_per_unit') ?> kelime <?= (int)bp_int('blogp_points_per_unit') ?> puan, yazı başına en fazla <?= bp_fmt(bp_int('blogp_max_per_post')) ?> puan. Ayrıntılar: <a href="/blog/yaz-kazan" class="text-danger">Yaz Kazan</a>.</li><?php endif; ?>
            </ul>
        </div>

        <form method="POST" enctype="multipart/form-data" id="sendForm" class="card border-0 shadow-sm rounded-4 p-4">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <textarea name="content" id="contentField" hidden><?= e($post['content']) ?></textarea>

            <label class="form-label fw-semibold fs-7" for="title">Başlık</label>
            <input type="text" id="title" name="title" class="form-control mb-3" maxlength="200" required value="<?= e($post['title']) ?>" placeholder="Örn. Sahaftan aldığım ilk kitap">

            <label class="form-label fw-semibold fs-7" for="excerpt">Kısa özet <span class="text-muted fw-normal">(1-2 cümle)</span></label>
            <textarea id="excerpt" name="excerpt" class="form-control mb-3" rows="2" maxlength="400"><?= e($post['excerpt']) ?></textarea>

            <label class="form-label fw-semibold fs-7">Yazınız</label>
            <div class="bp-tb" role="toolbar" aria-label="Biçimlendirme">
                <button type="button" data-cmd="h2">H2</button><button type="button" data-cmd="h3">H3</button><button type="button" data-cmd="p">¶</button>
                <button type="button" data-cmd="bold"><b>B</b></button><button type="button" data-cmd="italic"><i>I</i></button>
                <button type="button" data-cmd="ul"><i class="bi bi-list-ul"></i></button><button type="button" data-cmd="ol"><i class="bi bi-list-ol"></i></button>
                <button type="button" data-cmd="quote"><i class="bi bi-quote"></i></button><button type="button" data-cmd="link"><i class="bi bi-link-45deg"></i></button>
            </div>
            <div id="editor" class="bp-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Yazı metni"></div>
            <div class="fs-8 text-muted mt-1 mb-3"><b id="wc">0</b> kelime<?php if (bp_points_on()): ?> · tahmini <b id="pt">0</b> puan<?php endif; ?> <span id="hintW"></span></div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold fs-7" for="category_id">Kategori</label>
                    <select id="category_id" name="category_id" class="form-select" required>
                        <option value="">Seçin</option>
                        <?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$post['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold fs-7" for="tags">Etiketler <span class="text-muted fw-normal">(virgülle)</span></label>
                    <input type="text" id="tags" name="tags" class="form-control" maxlength="255" value="<?= e($post['tags']) ?>">
                </div>
            </div>

            <label class="form-label fw-semibold fs-7" for="cover">Kapak fotoğrafı <span class="text-muted fw-normal">(isteğe bağlı, kendi çektiğiniz; JPG, PNG, WEBP)</span></label>
            <input type="file" id="cover" name="cover" class="form-control mb-2" accept="image/jpeg,image/png,image/webp">
            <?php if (blog_img_url($old_cover) !== ''): ?>
                <div class="d-flex align-items-center gap-3 mb-3"><img src="<?= e(blog_img_url($old_cover)) ?>" alt="" style="width:96px;height:60px;object-fit:cover;border-radius:8px"><label class="form-check-label fs-7"><input class="form-check-input me-1" type="checkbox" name="remove_cover" value="1">Kapağı kaldır</label></div>
            <?php endif; ?>

            <div class="border rounded-3 p-3 mb-3 mt-2">
                <div class="fw-semibold fs-7 mb-2">Yazıda görünecek ad</div>
                <div class="form-check"><input class="form-check-input" type="radio" name="name_mode" id="nmT" value="takma" <?= $name_mode === 'takma' ? 'checked' : '' ?>><label class="form-check-label fs-7" for="nmT">Takma ad kullan <span class="text-muted">(önerilir; gerçek adınız yayınlanmaz)</span></label></div>
                <input type="text" name="nick" class="form-control form-control-sm my-2" maxlength="30" value="<?= e($nick) ?>" placeholder="Örn. Kitap Kurdu" style="max-width:320px">
                <div class="form-check"><input class="form-check-input" type="radio" name="name_mode" id="nmG" value="gercek" <?= $name_mode === 'gercek' ? 'checked' : '' ?>><label class="form-check-label fs-7" for="nmG">Adım soyadım: <b><?= e($user['name']) ?></b></label></div>
                <div class="fs-8 text-muted mt-2">Seçtiğiniz ad, yazıyla birlikte herkese açık yayınlanır (<a href="legal.php?p=kvkk" target="_blank" class="text-danger">KVKK</a>).</div>
            </div>

            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="kural" value="1" id="kural" required><label class="form-check-label fs-7" for="kural">Bu yazı bana ait ve özgündür; blogda yayınlanmasına izin veriyorum<?php if (bp_points_on()): ?> ve <a href="legal.php?p=puan-programi" target="_blank" class="text-danger">Puan Programı Koşulları</a>'nı okudum<?php endif; ?>.</label></div>

            <div class="d-flex gap-2"><button class="btn btn-danger rounded-pill px-4 fw-bold" type="submit"><?= $id ? 'Tekrar gönder' : 'Onaya gönder' ?></button><a href="/blog/puanlarim" class="btn btn-outline-secondary rounded-pill px-4">Vazgeç</a></div>
        </form>

        <style>
            .bp-tb { display: flex; flex-wrap: wrap; gap: 4px; padding: 8px; background: #f4f5f7; border: 1px solid #d6dae1; border-bottom: 0; border-radius: 10px 10px 0 0; }
            .bp-tb button { border: 1px solid transparent; background: #fff; border-radius: 6px; min-width: 34px; height: 34px; font-weight: 700; cursor: pointer; }
            .bp-tb button:hover { border-color: #ff6a13; color: #ff6a13; }
            .bp-area { min-height: 320px; border: 1px solid #d6dae1; border-radius: 0 0 10px 10px; padding: 14px 16px; background: #fff; font: 1.05rem/1.7 Georgia, serif; outline: 0; overflow-wrap: break-word; }
            .bp-area:focus { border-color: #ff6a13; }
            .bp-area h2 { font: 800 1.45rem/1.25 'Inter', sans-serif; margin: 1em 0 .4em; } .bp-area h3 { font: 700 1.2rem/1.3 'Inter', sans-serif; margin: 1em 0 .4em; }
            .bp-area blockquote { border-left: 4px solid #ff6a13; background: #fff1e7; margin: 1em 0; padding: .4em 1em; font-style: italic; }
        </style>
        <script>
        (function () {
            var area = document.getElementById('editor'), field = document.getElementById('contentField'), form = document.getElementById('sendForm');
            var MIN = <?= (int)$min_words ?>, UNIT = <?= max(1, bp_int('blogp_words_per_unit')) ?>, PER = <?= (int)bp_int('blogp_points_per_unit') ?>, MAX = <?= (int)bp_int('blogp_max_per_post') ?>;
            try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) {}
            area.innerHTML = field.value.trim() !== '' ? field.value : '<p><br></p>';
            function exec(c, v) { area.focus(); document.execCommand(c, false, v || null); count(); }
            document.querySelectorAll('.bp-tb button').forEach(function (b) {
                b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
                b.addEventListener('click', function () {
                    var c = b.getAttribute('data-cmd');
                    if (c === 'h2' || c === 'h3') exec('formatBlock', c);
                    else if (c === 'p') exec('formatBlock', 'p');
                    else if (c === 'quote') exec('formatBlock', 'blockquote');
                    else if (c === 'ul') exec('insertUnorderedList');
                    else if (c === 'ol') exec('insertOrderedList');
                    else if (c === 'link') { var u = prompt('Bağlantı adresi (https://...)'); if (u && /^https?:\/\//i.test(u)) exec('createLink', u); }
                    else exec(c);
                });
            });
            area.addEventListener('paste', function (ev) { // düz metin yapıştır
                ev.preventDefault();
                var t = (ev.clipboardData || window.clipboardData).getData('text/plain');
                document.execCommand('insertText', false, t);
            });
            function count() {
                var m = (area.innerText || '').match(/[\p{L}\p{N}]+/gu), w = m ? m.length : 0;
                document.getElementById('wc').textContent = w.toLocaleString('tr-TR');
                var pt = document.getElementById('pt');
                if (pt) pt.textContent = Math.min(Math.floor(w / UNIT) * PER, MAX).toLocaleString('tr-TR');
                document.getElementById('hintW').textContent = w < MIN ? '· göndermek için en az ' + MIN + ' kelime' : '';
            }
            area.addEventListener('input', count); count();
            form.addEventListener('submit', function () { field.value = area.textContent.trim() === '' ? '' : area.innerHTML; });
        })();
        </script>
<?php endif; ?>
<?php require __DIR__ . '/_bp_foot.php'; ?>
