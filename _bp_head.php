<?php
/**
 * Üye yazısı / puan sayfalarının ortak üst bölümü (blog-yazi-gonder.php, blog-puanlarim.php, blog-yaz-kazan.php).
 * Beklenen değişkenler: $bp_title, $bp_desc, $bp_canonical (yol), $bp_robots (isteğe bağlı), $bp_jsonld (isteğe bağlı dizi)
 */
if (!defined('SITE_URL')) exit;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= seo_head([
        'title'       => seo_title($bp_title),
        'description' => seo_description($bp_desc),
        'canonical'   => $bp_canonical,
        'robots'      => $bp_robots ?? 'noindex,follow',
        'jsonld'      => $bp_jsonld ?? [],
    ]) ?>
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
    <div class="container" style="max-width: 980px;">
