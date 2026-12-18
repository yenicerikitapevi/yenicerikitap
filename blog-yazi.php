<?php
/**
 * STOREFRONT: Blog yazısı (blog-yazi.php)
 * Adres: /blog/{slug}  (Apache yönlendirmesi olmayan ortamlarda: blog-yazi.php?slug=...)
 * Yayında olmayan ya da ileri tarihli yazı 404 verir; yönetici girişliyse "Önizleme" şeridiyle görünür.
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

$slug = blog_slugify((string)($_GET['slug'] ?? ''));
$post = ($_GET['slug'] ?? '') !== '' ? blog_post_by_slug($slug) : null;
$live = $post && blog_is_live($post);
$preview = $post && !$live && blog_is_admin();

if (!$post || (!$live && !$preview)) {
    require __DIR__ . '/404.php';
    exit;
}
if ($live) track_view('blog');

// İçerik: kitap kartları + içindekiler
// Üye yazılarında kitap kartı kısa kodu çalışmaz (iç içe yazılarak temizlemeden kaçırılmış olsa bile)
[$html, $books] = (($post['author_type'] ?? '') === 'member')
    ? [preg_replace('~\[kitap[^\]]*\]~i', '', $post['content']), []]
    : blog_render_shortcodes($post['content']);
[$html, $toc]   = blog_build_toc($html);
$minutes = blog_reading_minutes($post['content']);
$tags    = blog_tags_array($post['tags']);
$path    = blog_url($post['slug']);
$url     = abs_url($path);
$coverU  = blog_img_url($post['cover_image']);
$author  = $post['author_name'] ?: SEO_BRAND;
$desc    = seo_description($post['seo_description'] ?: ($post['excerpt'] ?: strip_tags($html)));
$ptitle  = $post['seo_title'] ?: $post['title'];

// İlgili yazılar: aynı kategori, yetmezse en yeniler
$tot = 0;
$related = $post['category_id'] ? blog_posts_query(['category_id' => $post['category_id'], 'exclude' => $post['id']], 1, 3, $tot) : [];
if (count($related) < 3) {
    $have = array_column($related, 'id');
    foreach (blog_posts_query(['exclude' => $post['id']], 1, 6, $tot) as $m) {
        if (count($related) >= 3) break;
        if (!in_array($m['id'], $have)) $related[] = $m;
    }
}

// Önceki / sonraki yazı
$prev = $next = null;
if ($live) {
    $now = blog_now();
    $prev = db_fetch("SELECT p.title, p.slug FROM blog_posts p WHERE " . blog_public_where() . " AND (p.published_at < ? OR (p.published_at = ? AND p.id < ?)) ORDER BY p.published_at DESC, p.id DESC LIMIT 1", [$now, $post['published_at'], $post['published_at'], $post['id']]);
    $next = db_fetch("SELECT p.title, p.slug FROM blog_posts p WHERE " . blog_public_where() . " AND (p.published_at > ? OR (p.published_at = ? AND p.id > ?)) ORDER BY p.published_at ASC, p.id ASC LIMIT 1", [$now, $post['published_at'], $post['published_at'], $post['id']]);
}

$crumbs = [['Ana Sayfa', ''], ['Blog', '/blog']];
if ($post['cat_name']) $crumbs[] = [$post['cat_name'], blog_cat_url($post['cat_slug'])];
$crumbs[] = [$post['title'], null];

$posting = [
    '@context' => 'https://schema.org', '@type' => 'BlogPosting',
    'headline' => mb_substr($post['title'], 0, 110, 'UTF-8'), 'description' => $desc,
    'url' => $url, 'mainEntityOfPage' => $url, 'inLanguage' => 'tr-TR',
    'datePublished' => $post['published_at'] ? gmdate('c', strtotime($post['published_at'] . ' UTC')) : null,
    'dateModified'  => gmdate('c', strtotime(($post['updated_at'] ?: $post['published_at']) . ' UTC')),
    'author'    => ['@type' => ($post['author_type'] ?? '') === 'member' ? 'Person' : 'Organization', 'name' => $author],
    'publisher' => ['@type' => 'Organization', 'name' => SEO_BRAND, 'logo' => ['@type' => 'ImageObject', 'url' => abs_url('assets/images/logo_horizontal.png?v=2')]],
    'timeRequired' => 'PT' . $minutes . 'M',
];
if ($coverU !== '') $posting['image'] = [abs_url(ltrim($coverU, '/'))];
if ($tags) $posting['keywords'] = implode(', ', $tags);
$posting = array_filter($posting, function ($v) { return $v !== null; });

$enc = rawurlencode($url);
$encT = rawurlencode($post['title']);
$shares = [
    ['WhatsApp', 'https://wa.me/?text=' . $encT . '%20' . $enc, 'bi-whatsapp'],
    ['X', 'https://x.com/intent/post?url=' . $enc . '&text=' . $encT, 'bi-twitter-x'],
    ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' . $enc, 'bi-facebook'],
    ['Telegram', 'https://t.me/share/url?url=' . $enc . '&text=' . $encT, 'bi-telegram'],
];
$tocHtml = function (array $toc) {
    $h = '<nav class="bl-toc" aria-label="İçindekiler"><div class="bl-toc-title">İçindekiler</div><ol>';
    foreach ($toc as $t) $h .= '<li class="l' . (int)$t['level'] . '"><a href="#' . e($t['id']) . '">' . e($t['text']) . '</a></li>';
    return $h . '</ol></nav>';
};
$pubDate = $post['published_at'] ?: $post['created_at'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= seo_head([
        'title'       => seo_title($ptitle),
        'description' => $desc,
        'canonical'   => $path,
        'image'       => $coverU !== '' ? ltrim($coverU, '/') : null,
        'image_alt'   => $post['title'],
        'type'        => 'article',
        'robots'      => $preview ? 'noindex,nofollow' : null,
        'jsonld'      => [$posting, jsonld_breadcrumb($crumbs)],
    ]) ?>
    <link rel="alternate" type="application/rss+xml" title="Kitapların Efendisi Blog" href="/blog/rss">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_v('assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset_v('assets/css/blog.css') ?>">
</head>
<body class="store">
    <?php $header_active = 'blog'; include __DIR__ . '/_site_header.php'; ?>

    <main class="blog-wrap">
    <div class="bl-progress" aria-hidden="true"></div>
    <div class="container">

        <?php if ($preview): ?>
            <div class="bl-preview">
                <strong>Önizleme:</strong> bu yazı henüz yayında değil
                (<?= $post['status'] === 'yayinda' ? e(blog_local($post['published_at'], 'd.m.Y H:i')) . ' tarihinde yayınlanacak' : ($post['status'] === 'onay_bekliyor' ? 'üye yazısı, onay bekliyor' : ($post['status'] === 'reddedildi' ? 'reddedildi' : 'taslak')) ?>); ziyaretçiler göremez.
                <a href="/admin/index.php?p=Blog&amp;edit=<?= (int)$post['id'] ?>">Düzenle</a>
            </div>
        <?php endif; ?>

        <nav class="bl-crumb" aria-label="Konum">
            <a href="/">Ana Sayfa</a><span>/</span><a href="/blog">Blog</a>
            <?php if ($post['cat_name']): ?><span>/</span><a href="<?= e(blog_cat_url($post['cat_slug'])) ?>"><?= e($post['cat_name']) ?></a><?php endif; ?>
        </nav>

        <div class="bl-article-head">
            <?php if ($post['cat_name']): ?><a class="bp-cat" href="<?= e(blog_cat_url($post['cat_slug'])) ?>"><?= e($post['cat_name']) ?></a><?php endif; ?>
            <h1><?= e($post['title']) ?></h1>
            <?php if ($post['excerpt']): ?><p class="bl-lead"><?= e($post['excerpt']) ?></p><?php endif; ?>
            <div class="bl-byline">
                <strong><?= e($author) ?></strong><?php if (($post['author_type'] ?? '') === 'member'): ?><span>·</span><span>Okur yazısı</span><?php endif; ?><span>·</span>
                <time datetime="<?= e(gmdate('c', strtotime($pubDate . ' UTC'))) ?>"><?= e(blog_date_tr($pubDate)) ?></time><span>·</span>
                <span><?= (int)$minutes ?> dk okuma</span>
            </div>
        </div>

        <?php if ($coverU !== ''): ?>
            <figure class="bl-cover"><img src="<?= e($coverU) ?>" alt="<?= e($post['title']) ?>" fetchpriority="high" width="1040" height="560"></figure>
        <?php endif; ?>

        <div class="bl-layout">
            <aside class="bl-side">
                <div class="bl-sticky">
                    <?php if (count($toc) >= 2) echo $tocHtml($toc); ?>
                    <div class="bl-share-box">
                        <div class="bl-share-title">Paylaş</div>
                        <div class="bl-share">
                            <?php foreach ($shares as [$name, $href, $ico]): ?>
                                <a href="<?= e($href) ?>" target="_blank" rel="noopener noreferrer"><i class="bi <?= e($ico) ?>"></i><?= e($name) ?></a>
                            <?php endforeach; ?>
                            <button type="button" data-bl-copy="<?= e($url) ?>"><i class="bi bi-link-45deg"></i><span>Linki kopyala</span></button>
                        </div>
                    </div>
                </div>
            </aside>

            <article>
                <?php if (count($toc) >= 2): ?>
                    <details class="bl-toc-mobile"><summary>İçindekiler</summary><?= $tocHtml($toc) ?></details>
                <?php endif; ?>

                <div class="bl-content"><?= $html ?></div>

                <?php if ($books): ?>
                    <section class="bl-books">
                        <h2>Bu yazıda geçen kitaplar</h2>
                        <div class="bk-row"><?php foreach ($books as $b) echo blog_book_card($b); ?></div>
                    </section>
                <?php endif; ?>

                <?php if ($tags): ?>
                    <div class="bl-tags"><?php foreach ($tags as $ts => $tn): ?><a href="<?= e(blog_tag_url($ts)) ?>">#<?= e($tn) ?></a><?php endforeach; ?></div>
                <?php endif; ?>

                <div class="bl-share-row">
                    <strong>Paylaş:</strong>
                    <?php foreach ($shares as [$name, $href, $ico]): ?>
                        <a href="<?= e($href) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e($name) ?> ile paylaş"><i class="bi <?= e($ico) ?>"></i><?= e($name) ?></a>
                    <?php endforeach; ?>
                </div>

                <?php if (function_exists('bp_submit_on') && bp_submit_on()): // Üye yazı gönderimi açıkken ?>
                    <div class="bl-write-box">
                        <div>
                            <strong>Siz de yazın</strong>
                            <span>Okuduğunuz bir kitabı, sevdiğiniz bir yazarı ya da sahaf anılarınızı paylaşın; editörümüz okuyup yayınlar.<?= bp_points_on() ? ' Yayınlanan yazılara alışverişte kullanabileceğiniz puan verilir.' : '' ?></span>
                        </div>
                        <a href="/blog/yazi-gonder" class="bl-write-btn"><i class="bi bi-pencil-square"></i> Yazı gönder</a>
                    </div>
                <?php endif; ?>

                <?php if ($prev || $next): ?>
                    <nav class="bl-prevnext" aria-label="Diğer yazılar">
                        <?php if ($prev): ?><a href="<?= e(blog_url($prev['slug'])) ?>"><small>&lsaquo; Önceki yazı</small><strong><?= e($prev['title']) ?></strong></a><?php else: ?><span></span><?php endif; ?>
                        <?php if ($next): ?><a class="next" href="<?= e(blog_url($next['slug'])) ?>"><small>Sonraki yazı &rsaquo;</small><strong><?= e($next['title']) ?></strong></a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </article>
        </div>

        <?php if ($related): ?>
            <section class="bl-related">
                <h2 class="bl-section-title">Bunları da okuyun</h2>
                <div class="bl-grid"><?php foreach ($related as $r) echo blog_post_card($r); ?></div>
            </section>
        <?php endif; ?>
    </div>
    </main>

<?php $footer_scripts = '<script src="' . e(asset_v('assets/js/blog.js')) . '" defer></script>'; include __DIR__ . '/_site_footer.php'; ?>
