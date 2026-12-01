<?php
/**
 * Blog RSS 2.0 beslemesi: /blog/rss
 */
require_once __DIR__ . '/config.php';
blog_ensure_schema();

header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=1800'); // Cloudflare / okuyucular yarım saat saklayabilir

$posts = blog_posts_query([], 1, 20);
$x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$stamp = fn($utc) => gmdate(DATE_RSS, strtotime($utc . ' UTC'));

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
<channel>
  <title><?= $x(SEO_BRAND . ' Blog') ?></title>
  <link><?= $x(abs_url('/blog')) ?></link>
  <description>Okuma rehberleri, kitap listeleri ve sahaf köşesi</description>
  <language>tr-TR</language>
<?php if ($posts): ?>  <lastBuildDate><?= $stamp($posts[0]['published_at']) ?></lastBuildDate>
<?php endif; ?>
  <atom:link href="<?= $x(abs_url('/blog/rss')) ?>" rel="self" type="application/rss+xml"/>
<?php foreach ($posts as $p): $link = abs_url(blog_url($p['slug'])); ?>
  <item>
    <title><?= $x($p['title']) ?></title>
    <link><?= $x($link) ?></link>
    <guid isPermaLink="true"><?= $x($link) ?></guid>
    <pubDate><?= $stamp($p['published_at']) ?></pubDate>
<?php if ($p['cat_name']): ?>    <category><?= $x($p['cat_name']) ?></category>
<?php endif; ?>
    <description><?= $x($p['excerpt'] ?: mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', html_entity_decode((string)$p['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))))), 0, 300, 'UTF-8')) ?></description>
  </item>
<?php endforeach; ?>
</channel>
</rss>
