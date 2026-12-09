<?php
/**
 * STOREFRONT: Blog ana sayfası (blog.php)
 * Adresler: /blog, /blog/kategori/{slug}, /blog/etiket/{etiket}, /blog?q=arama, /blog?sayfa=2
 * (Apache yönlendirmesi olmayan ortamlarda: blog.php?kategori=slug, blog.php?etiket=slug)
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

$page    = max(1, (int)($_GET['sayfa'] ?? 1));
$catSlug = isset($_GET['kategori']) ? blog_slugify((string)$_GET['kategori']) : '';
$tagSlug = isset($_GET['etiket']) ? blog_slugify((string)$_GET['etiket']) : '';
$q       = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80, 'UTF-8'));

$cat = $catSlug !== '' ? blog_category_by_slug($catSlug) : null;
if ($catSlug !== '' && !$cat) {
    http_response_code(404);
}

$filters = [];
if ($cat)            $filters['category_id'] = $cat['id'];
if ($tagSlug !== '') $filters['tag_slug'] = $tagSlug;
if ($q !== '')       $filters['q'] = $q;
$isHome = !$filters && $catSlug === '';

// Öne çıkan yazı her sayfada listeden çıkarılır (sayfalar arasında tekrar/atlama olmasın), büyük kart yalnızca 1. sayfada
$featuredPost = $isHome ? blog_featured_post() : null;
if ($featuredPost) $filters['exclude'] = $featuredPost['id'];
$featured = ($page === 1) ? $featuredPost : null;

$total = 0;
$posts = ($catSlug !== '' && !$cat) ? [] : blog_posts_query($filters, $page, BLOG_PER_PAGE, $total);
$categories = blog_categories();

// Etiketin görünen adı
$tagName = '';
if ($tagSlug !== '') {
    foreach (db_fetch_all("SELECT tags FROM blog_posts p WHERE p.tag_slugs LIKE ? AND " . blog_public_where() . " LIMIT 5", ['%,' . $tagSlug . ',%', blog_now()]) as $r) {
        $t = blog_tags_array($r['tags']);
        if (isset($t[$tagSlug])) { $tagName = $t[$tagSlug]; break; }
    }
    if ($tagName === '') $tagName = str_replace('-', ' ', $tagSlug);
}

$tagline = 'Okuma rehberleri, kitap listeleri ve sahaf köşesi: Kitapların Efendisi blogu.';
if ($cat) {
    $h1 = $cat['name'];
    $lead = $cat['description'] ?: $tagline;
    $base = blog_cat_url($cat['slug']);
} elseif ($tagSlug !== '') {
    $h1 = '#' . $tagName;
    $lead = '"' . $tagName . '" etiketli yazılar';
    $base = blog_tag_url($tagSlug);
} else {
    $h1 = 'Blog';
    $lead = $tagline;
    $base = '/blog';
}
$pageUrl = $base . ($q !== '' ? '?q=' . rawurlencode($q) : '');
$canonical = $base . ($page > 1 ? '?sayfa=' . $page : '');
$title_main = $isHome ? 'Blog - Okuma Rehberleri ve Kitap Önerileri' : $h1 . ' - Blog';
$pages_n = (int)ceil($total / BLOG_PER_PAGE);
// Bilinmeyen kategori/etiket ya da son sayfadan sonrası: 404 + noindex (boş sayfa dizine girmesin)
$notFound = ($catSlug !== '' && !$cat)
    || ($tagSlug !== '' && $q === '' && $total === 0)
    || ($page > 1 && $page > $pages_n);
if ($notFound) http_response_code(404);

$crumbs = [['Ana Sayfa', ''], ['Blog', $isHome ? null : '/blog']];
if ($cat) $crumbs[] = [$cat['name'], null];
elseif ($tagSlug !== '') $crumbs[] = ['#' . $tagName, null];

track_view('blog');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= seo_head([
        'title'       => seo_title($title_main . ($page > 1 ? ' - Sayfa ' . $page : '')),
        'description' => seo_description($lead),
        'canonical'   => $canonical,
        'robots'      => ($q !== '' || $notFound) ? 'noindex,follow' : null,
        'prev'        => $page > 1 ? ($page === 2 ? $base : $base . '?sayfa=' . ($page - 1)) : null,
        'next'        => $page < $pages_n ? $base . '?sayfa=' . ($page + 1) : null,
        'jsonld'      => [jsonld_breadcrumb($crumbs)],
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
    <div class="container">
        <div class="bl-hero">
            <?php if (!$isHome): ?><div class="bl-crumb"><a href="/">Ana Sayfa</a><span>/</span><a href="/blog">Blog</a></div><?php endif; ?>
            <div class="bl-hero-row">
                <div>
                    <h1><?= e($h1) ?></h1>
                    <p><?= e($lead) ?></p>
                </div>
                <?php if (function_exists('bp_submit_on') && bp_submit_on()): // Üye yazı gönderimi açıkken ?>
                    <div class="bl-write-cta">
                        <a href="/blog/yazi-gonder" class="bl-write-btn"><i class="bi bi-pencil-square"></i> Sen de yaz</a>
                        <?php if (bp_points_on()): ?><a href="/blog/yaz-kazan" class="bl-write-more">Yaz, puan kazan</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="bl-tools">
            <nav class="bl-cats" aria-label="Blog kategorileri">
                <a href="/blog" class="<?= $catSlug === '' && $tagSlug === '' ? 'on' : '' ?>">Tümü</a>
                <?php foreach ($categories as $c): ?>
                    <a href="<?= e(blog_cat_url($c['slug'])) ?>" class="<?= $cat && (int)$cat['id'] === (int)$c['id'] ? 'on' : '' ?>"><?= e($c['name']) ?></a>
                <?php endforeach; ?>
            </nav>
            <form class="bl-search" action="<?= e($base) ?>" method="get" role="search">
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="Blogda ara..." aria-label="Blogda ara" maxlength="80">
                <button type="submit">Ara</button>
            </form>
        </div>

        <?php if ($q !== ''): ?>
            <p class="bl-filter-note">"<?= e($q) ?>" için <?= (int)$total ?> yazı bulundu. <a href="<?= e($base) ?>">Aramayı temizle</a></p>
        <?php endif; ?>

        <?php if ($featured): ?>
            <article class="bl-featured">
                <a class="bp-img" href="<?= e(blog_url($featured['slug'])) ?>"><?= blog_cover_html($featured, false) ?></a>
                <div class="bp-body">
                    <span class="bl-flag">Öne Çıkan</span>
                    <?php if ($featured['cat_name']): ?><a class="bp-cat" href="<?= e(blog_cat_url($featured['cat_slug'])) ?>"><?= e($featured['cat_name']) ?></a><?php endif; ?>
                    <h2 class="bp-title"><a href="<?= e(blog_url($featured['slug'])) ?>"><?= e($featured['title']) ?></a></h2>
                    <?php if ($featured['excerpt']): ?><p class="bp-excerpt"><?= e($featured['excerpt']) ?></p><?php endif; ?>
                    <div class="bp-meta"><span><?= e(blog_date_tr($featured['published_at'])) ?></span><span>·</span><span><?= blog_reading_minutes($featured['content']) ?> dk okuma</span></div>
                </div>
            </article>
        <?php endif; ?>

        <?php if ($posts): ?>
            <div class="bl-grid">
                <?php foreach ($posts as $p) echo blog_post_card($p); ?>
            </div>
            <?= blog_pagination($page, $total, BLOG_PER_PAGE, $pageUrl) ?>
        <?php elseif (!$featured): ?>
            <div class="bl-empty">
                <?php if ($catSlug !== '' && !$cat): ?>
                    Bu kategori bulunamadı. <a href="/blog">Tüm yazılara dönün</a>.
                <?php elseif ($q !== ''): ?>
                    Aramanızla eşleşen yazı bulunamadı.
                <?php else: ?>
                    Bu bölümde henüz yazı yok. Çok yakında burada olacağız.
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <section class="bl-cta">
            <div>
                <h3>Aradığınız kitabı bulamadınız mı?</h3>
                <p>WhatsApp'tan yazın, dükkânımızda ve sahaflarımızda sizin için arayalım.</p>
            </div>
            <a class="bl-btn" href="<?= e(whatsapp_link(setting('site_whatsapp', '05550000000'))) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp'tan Yazın</a>
        </section>
    </div>
    </main>

<?php include __DIR__ . '/_site_footer.php'; ?>
