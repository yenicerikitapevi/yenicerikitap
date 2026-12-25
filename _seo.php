<?php
/**
 * SEO ÇEKİRDEĞİ
 * - Okunabilir adresler: /kitap/{slug}, /kategori/{slug}, /yazar/{slug} (Türkçe karakterler dönüştürülür)
 * - Slug değişince eski slug saklanır (slug_redirects) ve eski adres 301 ile yeni adrese gider
 * - Sayfa başlığı (≤60), açıklama (140–160), canonical, Open Graph / Twitter Card, favicon ve JSON-LD üretimi
 * Kanonik alan adı CANONICAL_URL ortam değişkeninden okunur. Tanımlı değilse Site Ayarları'ndaki "eski adresi yeni adrese
 * yönlendir" (domain_redirect) ayarına göre seçilir: açıksa https://kitaplarinefendisi.com, kapalıysa https://yenicerikitabevi.com
 * (yeni alan adı siteyi açmadan Google'a yeni adres bildirilmesin diye).
 */
if (!defined('SITE_URL')) exit;

function seo_default_canonical($env, $redirect_on) {
    $env = trim((string)$env);
    if ($env !== '') return rtrim($env, '/');
    return $redirect_on ? 'https://kitaplarinefendisi.com' : 'https://yenicerikitabevi.com';
}
define('CANONICAL_URL', seo_default_canonical(getenv('CANONICAL_URL'), (function () {
    try { return setting('domain_redirect', '0') === '1'; } catch (Throwable $e) { return false; }
})()));
define('SEO_BRAND', 'Kitapların Efendisi');

// --- Şema: slug ve SEO alanları (mevcut veritabanlarına eklenir) ---
(function () {
    global $pdo;
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $cols_of = function ($t) use ($pdo, $sqlite) {
        return $sqlite ? array_column($pdo->query("PRAGMA table_info({$t})")->fetchAll(), 'name') : array_column($pdo->query("SHOW COLUMNS FROM {$t}")->fetchAll(), 'Field');
    };
    $add = [
        'books'      => ['slug' => $sqlite ? 'TEXT' : 'VARCHAR(220) NULL', 'meta_description' => $sqlite ? 'TEXT' : 'VARCHAR(300) NULL', 'updated_at' => $sqlite ? 'DATETIME' : 'DATETIME NULL'],
        'categories' => ['description' => $sqlite ? 'TEXT' : 'TEXT NULL', 'meta_description' => $sqlite ? 'TEXT' : 'VARCHAR(300) NULL'],
        'authors'    => ['meta_description' => $sqlite ? 'TEXT' : 'VARCHAR(300) NULL'],
    ];
    foreach ($add as $t => $cols) {
        $have = $cols_of($t);
        foreach ($cols as $c => $type) {
            if (!in_array($c, $have, true)) {
                $pdo->exec("ALTER TABLE {$t} ADD COLUMN {$c} {$type};");
            }
        }
    }
    if ($sqlite) {
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_books_slug ON books(slug);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS slug_redirects (entity TEXT NOT NULL, slug TEXT NOT NULL, target_id INTEGER NOT NULL, PRIMARY KEY (entity, slug));");
    } else {
        try { $pdo->exec("CREATE UNIQUE INDEX idx_books_slug ON books(slug);"); } catch (Throwable $e) {}
        $pdo->exec("CREATE TABLE IF NOT EXISTS slug_redirects (entity VARCHAR(20) NOT NULL, slug VARCHAR(220) NOT NULL, target_id INT NOT NULL, PRIMARY KEY (entity, slug)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
    }
    // Slug'ı olmayan kitaplar (yeni eklenen / aktarılan) için slug üret; her istekte en fazla 300 kayıt
    foreach (db_fetch_all("SELECT b.id, b.title, a.name as author_name FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.slug IS NULL OR b.slug = '' LIMIT 300") as $b) {
        db_query("UPDATE books SET slug = ? WHERE id = ?", [book_unique_slug($b['title'], $b['author_name'], $b['id']), $b['id']]);
    }
})();

/** "Çalıkuşu Reşat Nuri" → "calikusu-resat-nuri" */
function slugify_tr($text) {
    $s = strtr(tr_lower(html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u', 'é' => 'e', 'è' => 'e', 'ä' => 'a', '&' => ' ve ']);
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false) {
            $s = $t;
        }
    }
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
}

function book_unique_slug($title, $author, $exclude_id = 0) {
    $base = slugify_tr(trim($title . ' ' . $author)) ?: 'kitap';
    $base = rtrim(substr($base, 0, 200), '-');
    $slug = $base;
    for ($i = 2; db_fetch("SELECT id FROM books WHERE slug = ? AND id != ?", [$slug, (int)$exclude_id]); $i++) {
        $slug = $base . '-' . $i;
    }
    return $slug;
}

/** Slug değişince eskisini sakla; eski adres yeni adrese 301 ile gider */
function remember_old_slug($entity, $old_slug, $target_id) {
    $old_slug = trim((string)$old_slug);
    if ($old_slug === '') return;
    db_query("DELETE FROM slug_redirects WHERE entity = ? AND slug = ?", [$entity, $old_slug]);
    db_query("INSERT INTO slug_redirects (entity, slug, target_id) VALUES (?, ?, ?)", [$entity, $old_slug, (int)$target_id]);
}

function slug_redirect_target($entity, $slug) {
    $r = db_fetch("SELECT target_id FROM slug_redirects WHERE entity = ? AND slug = ?", [$entity, (string)$slug]);
    return $r ? (int)$r['target_id'] : null;
}

/** Kitap adı / yazar değiştiyse slug'ı yenile (kitap kaydedildikten sonra çağrılır) */
function book_refresh_slug($book_id) {
    $b = db_fetch("SELECT b.id, b.title, b.slug, a.name as author_name FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.id = ?", [(int)$book_id]);
    if (!$b) return;
    $wanted = slugify_tr(trim($b['title'] . ' ' . $b['author_name']));
    if ($b['slug'] && preg_replace('/-\d+$/', '', $b['slug']) === $wanted) {
        return; // değişmemiş
    }
    $new = book_unique_slug($b['title'], $b['author_name'], $b['id']);
    if ($b['slug'] && $b['slug'] !== $new) {
        remember_old_slug('book', $b['slug'], $b['id']);
    }
    db_query("UPDATE books SET slug = ? WHERE id = ?", [$new, $b['id']]);
}

function book_touch($book_id) {
    db_query("UPDATE books SET updated_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s'), (int)$book_id]);
}

// --- Adresler (site köküne göre; sayfalarda <base href="/"> var) ---
function book_path($b) {
    return !empty($b['slug']) ? 'kitap/' . rawurlencode($b['slug']) : 'detail.php?id=' . (int)$b['id'];
}
function category_path($c) {
    return !empty($c['slug']) ? 'kategori/' . rawurlencode($c['slug']) : 'category.php?id=' . (int)$c['id'];
}
function author_path($a) {
    return !empty($a['slug']) ? 'yazar/' . rawurlencode($a['slug']) : 'category.php?type=author&q=' . rawurlencode($a['name'] ?? '');
}
function abs_url($path) {
    if (preg_match('#^https?://#i', (string)$path)) return $path;
    return CANONICAL_URL . '/' . ltrim((string)$path, '/');
}

/** Statik dosya + değişiklik zamanı (?v=) → uzun süre önbelleğe alınabilir */
function asset_v($path) {
    $file = __DIR__ . '/' . ltrim($path, '/');
    return '/' . ltrim($path, '/') . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/** Kapağın WebP sürümü (yalnızca sitede yüklü kapaklar; harici adresler olduğu gibi kalır) */
function cover_webp_url($cover) {
    $u = cover_url($cover);
    return (strpos($u, 'cover.php?f=') === 0 && function_exists('imagewebp') && !preg_match('/\.webp$/i', $u)) ? $u . '&fmt=webp' : null;
}

/** <picture> ile kapak: WebP + yedek, boyut ve lazy-load (ilk ekrandaki görsel için $lazy = false) */
function cover_picture($cover, $alt, $class = '', $w = 400, $h = 600, $lazy = true, $extra = '') {
    $src = cover_url($cover);
    $src_attr = preg_match('#^https?://#i', $src) ? $src : '/' . ltrim($src, '/');
    $img = '<img src="' . e($src_attr) . '" alt="' . e($alt) . '" width="' . (int)$w . '" height="' . (int)$h . '"'
        . ($class !== '' ? ' class="' . e($class) . '"' : '')
        . ($lazy ? ' loading="lazy" decoding="async"' : ' fetchpriority="high"')
        . ($extra !== '' ? ' ' . $extra : '') . '>';
    $webp = cover_webp_url($cover);
    return $webp ? '<picture><source type="image/webp" srcset="/' . e($webp) . '">' . $img . '</picture>' : $img;
}

function cover_alt($b) {
    return trim(($b['title'] ?? '') . (!empty($b['author_name']) ? ' - ' . $b['author_name'] : '')) . ' kitap kapağı';
}

// --- Başlık ve açıklama ---
function seo_title($main, $secondary = '') {
    $suffix = ' | ' . SEO_BRAND;
    $max = 60;
    $main = trim(preg_replace('/\s+/u', ' ', (string)$main));
    if ($secondary !== '' && mb_strlen($main . ' - ' . $secondary . $suffix, 'UTF-8') <= $max) {
        return $main . ' - ' . $secondary . $suffix;
    }
    if (mb_strlen($main . $suffix, 'UTF-8') <= $max) {
        return $main . $suffix;
    }
    $cut = mb_substr($main, 0, $max - mb_strlen($suffix, 'UTF-8') - 1, 'UTF-8');
    // Kelimenin ortasında kesme: son boşluğa kadar geri git (çok kısa kalmayacaksa)
    if (mb_substr($main, mb_strlen($cut, 'UTF-8'), 1, 'UTF-8') !== ' ') {
        $sp = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($sp !== false && $sp >= 20) $cut = mb_substr($cut, 0, $sp, 'UTF-8');
    }
    // Karakter (bayt değil) bazında kırp: rtrim çok baytlı harfleri bozabiliyordu
    $trimmed = preg_replace('/[\s\-–—,:;|]+$/u', '', $cut);
    if ($trimmed === null || $trimmed === '') $trimmed = $cut;
    return $trimmed . '…' . $suffix;
}

/** Açıklamayı 140–160 karaktere getir: uzunsa kelime sınırında kesilir, kısaysa sığan tamamlayıcı cümleler eklenir */
function seo_description($text, $filler = '') {
    $t = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    $len = function ($x) { return mb_strlen($x, 'UTF-8'); };
    if ($len($t) > 160) {
        $cut = mb_substr($t, 0, 157, 'UTF-8');
        $sp = mb_strrpos($cut, ' ', 0, 'UTF-8');
        return rtrim(mb_substr($cut, 0, $sp > 110 ? $sp : 157, 'UTF-8'), " ,.;:-") . '…';
    }
    if ($t !== '' && !preg_match('/[.!?…]$/u', $t)) {
        $t .= '.';
    }
    $extras = array_filter([$filler, 'Kitapların Efendisi\'nde uygun fiyat, hızlı kargo ve güvenli ödeme.', 'Ankara Etimesgut şubemiz ve online mağazamızda.', 'Binlerce kitap sizi bekliyor.', 'Hızlı kargo.']);
    foreach (array_unique($extras) as $x) {
        if ($len($t) >= 140) break;
        if ($len(trim($t . ' ' . $x)) <= 160) $t = trim($t . ' ' . $x);
    }
    return $t;
}

function book_meta_description($b) {
    if (trim((string)($b['meta_description'] ?? '')) !== '') {
        return seo_description($b['meta_description']);
    }
    $parts = trim($b['title']) . (!empty($b['author_name']) ? ', ' . $b['author_name'] : '')
        . (!empty($b['publisher_name']) ? ' - ' . $b['publisher_name'] . (preg_match('/yay[ıi]n|kitap|press|basım/iu', $b['publisher_name']) ? '' : ' yayınları') : '')
        . ' ' . number_format((float)$b['price'], 2, ',', '.') . ' TL';
    $summary = trim((string)($b['summary'] ?? ''));
    if ($summary !== '') {
        $parts .= '. ' . $summary;
    }
    return seo_description($parts, (!empty($b['condition_text']) ? 'Kondisyon: ' . $b['condition_text'] . '. ' : '') . 'Kitapların Efendisi\'nde hızlı kargo ve güvenli ödemeyle.');
}

// --- <head> çıktısı ---
/**
 * $o: title, description, canonical (site köküne göre yol ya da tam adres), image, type (website/product/profile),
 *     robots (ör. 'noindex,follow'), jsonld (dizi listesi), prev/next
 */
function seo_head(array $o) {
    $canonical = isset($o['canonical']) ? abs_url($o['canonical']) : null;
    // Sosyal ağlar SVG göstermez: kapak yoksa (yer tutucu) logo kullanılır
    $image = abs_url(empty($o['image']) || preg_match('/\.svg(\?|$)/i', (string)$o['image']) ? 'assets/images/logo_horizontal.png?v=4' : $o['image']);
    $out = [];
    $out[] = '<base href="/">';
    $out[] = '<link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>';
    $out[] = '<title>' . e($o['title']) . '</title>';
    $out[] = '<meta name="description" content="' . e($o['description']) . '">';
    if (!empty($o['robots'])) {
        $out[] = '<meta name="robots" content="' . e($o['robots']) . '">';
    }
    if ($canonical) {
        $out[] = '<link rel="canonical" href="' . e($canonical) . '">';
    }
    foreach (['prev', 'next'] as $rel) {
        if (!empty($o[$rel])) $out[] = '<link rel="' . $rel . '" href="' . e(abs_url($o[$rel])) . '">';
    }
    $og = [
        'og:locale' => 'tr_TR', 'og:site_name' => SEO_BRAND, 'og:type' => $o['type'] ?? 'website',
        'og:title' => $o['og_title'] ?? $o['title'], 'og:description' => $o['description'], 'og:image' => $image,
    ];
    if ($canonical) $og['og:url'] = $canonical;
    if (!empty($o['image_alt'])) $og['og:image:alt'] = $o['image_alt'];
    foreach ($og as $k => $v) {
        $out[] = '<meta property="' . $k . '" content="' . e($v) . '">';
    }
    $out[] = '<meta name="twitter:card" content="summary_large_image">';
    $out[] = '<meta name="twitter:title" content="' . e($o['og_title'] ?? $o['title']) . '">';
    $out[] = '<meta name="twitter:description" content="' . e($o['description']) . '">';
    $out[] = '<meta name="twitter:image" content="' . e($image) . '">';
    $out[] = '<link rel="icon" href="/favicon.ico?v=4" sizes="any">';
    $out[] = '<link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=4">';
    $out[] = '<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=4">';
    $out[] = '<meta name="theme-color" content="#dc3545">';
    foreach ($o['jsonld'] ?? [] as $data) {
        $out[] = '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }
    return implode("\n    ", $out) . "\n";
}

// --- JSON-LD ---
function jsonld_breadcrumb(array $items) {
    $list = [];
    foreach (array_values($items) as $i => [$name, $path]) {
        $el = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name];
        if ($path !== null) $el['item'] = abs_url($path);
        $list[] = $el;
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list];
}

/** Görünür breadcrumb (Bootstrap) — son öğe bağlantısız */
function breadcrumb_html(array $items) {
    $html = '<nav aria-label="breadcrumb"><ol class="breadcrumb fs-7 mb-0">';
    $n = count($items);
    foreach (array_values($items) as $i => [$name, $path]) {
        $html .= $i === $n - 1 || $path === null
            ? '<li class="breadcrumb-item active" aria-current="page">' . e($name) . '</li>'
            : '<li class="breadcrumb-item"><a href="' . e($path === '' ? '/' : $path) . '" class="text-danger text-decoration-none">' . e($name) . '</a></li>';
    }
    return $html . '</ol></nav>';
}

function jsonld_organization() {
    $same = array_values(array_filter([setting('social_instagram'), setting('social_facebook'), setting('social_x'), setting('social_youtube')]));
    $org = ['@type' => 'Organization', '@id' => CANONICAL_URL . '/#organization', 'name' => SEO_BRAND, 'url' => CANONICAL_URL . '/', 'logo' => abs_url('assets/images/logo_horizontal.png?v=4')];
    if ($same) $org['sameAs'] = $same;
    $phone = setting('site_phone');
    if ($phone) $org['contactPoint'] = ['@type' => 'ContactPoint', 'telephone' => $phone, 'contactType' => 'customer service', 'areaServed' => 'TR', 'availableLanguage' => 'Turkish'];
    return $org;
}

function jsonld_home() {
    $store = [
        '@type' => 'BookStore', '@id' => CANONICAL_URL . '/#store', 'name' => SEO_BRAND, 'url' => CANONICAL_URL . '/',
        'image' => abs_url('assets/images/logo_horizontal.png?v=4'), 'logo' => abs_url('assets/images/logo_horizontal.png?v=4'),
        'telephone' => setting('site_phone'), 'email' => setting('site_email'), 'priceRange' => '₺₺',
        'address' => ['@type' => 'PostalAddress', 'streetAddress' => setting('site_address', 'İstasyon Mah. Hikmet Özer Cad. No:48/A'), 'addressLocality' => 'Etimesgut', 'addressRegion' => 'Ankara', 'addressCountry' => 'TR'],
        'parentOrganization' => ['@id' => CANONICAL_URL . '/#organization'],
    ];
    $site = [
        '@type' => 'WebSite', '@id' => CANONICAL_URL . '/#website', 'name' => SEO_BRAND, 'url' => CANONICAL_URL . '/', 'inLanguage' => 'tr-TR',
        'publisher' => ['@id' => CANONICAL_URL . '/#organization'],
        'potentialAction' => ['@type' => 'SearchAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => CANONICAL_URL . '/category.php?q={search_term_string}'], 'query-input' => 'required name=search_term_string'],
    ];
    return ['@context' => 'https://schema.org', '@graph' => [jsonld_organization(), $store, $site]];
}

/**
 * Kitap yeni (sıfır) olarak mı satılıyor? Ürün sayfasındaki "Yeni / Sıfır" rozetiyle aynı kural: "Yeni" kondisyonu sıfırdır;
 * kondisyonu girilmemiş Kitapların Efendisi kitabı (ya da dükkâna taşınmış kitabı) da sıfır sayılır.
 * Yapısal veri ve Merchant feed kullanır. is_transferred verilmişse ayrı sorgu yapılmaz.
 */
function book_is_sold_as_new($b): bool {
    $cond = trim((string)($b['condition_text'] ?? ''));
    if ($cond !== '') return book_is_new($cond);
    if (empty($b['store_id'])) return true;
    return isset($b['is_transferred']) ? (bool)$b['is_transferred'] : is_admin_managed_book($b['id'], $b['store_id']);
}

function jsonld_book($b) {
    $url = abs_url(book_path($b));
    $data = [
        '@context' => 'https://schema.org',
        '@type' => ['Book', 'Product'],
        '@id' => $url . '#product',
        'name' => $b['title'],
        'url' => $url,
        'image' => [abs_url(cover_url($b['cover_image'] ?? ''))],
        'description' => trim((string)($b['summary'] ?? '')) !== '' ? mb_substr(trim($b['summary']), 0, 5000, 'UTF-8') : book_meta_description($b),
        'sku' => 'YK-' . (int)$b['id'],
        'inLanguage' => 'tr',
    ];
    if (!empty($b['author_name'])) $data['author'] = ['@type' => 'Person', 'name' => $b['author_name'], 'url' => abs_url(author_path(['slug' => $b['author_slug'] ?? '', 'name' => $b['author_name']]))];
    if (!empty($b['isbn'])) { $data['isbn'] = $b['isbn']; $data['gtin13'] = strlen(preg_replace('/\D/', '', $b['isbn'])) === 13 ? preg_replace('/\D/', '', $b['isbn']) : null; }
    if (!empty($b['publisher_name'])) { $data['publisher'] = ['@type' => 'Organization', 'name' => $b['publisher_name']]; $data['brand'] = ['@type' => 'Brand', 'name' => $b['publisher_name']]; }
    if (!empty($b['pages'])) $data['numberOfPages'] = (int)$b['pages'];
    if (!empty($b['year'])) $data['datePublished'] = (string)(int)$b['year'];
    if (!empty($b['category_name'])) $data['genre'] = $b['category_name'];
    $data['offers'] = [
        '@type' => 'Offer',
        'url' => $url,
        'price' => number_format((float)$b['price'], 2, '.', ''),
        'priceCurrency' => 'TRY',
        'availability' => (int)$b['stock'] > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
        'itemCondition' => book_is_sold_as_new($b) ? 'https://schema.org/NewCondition' : 'https://schema.org/UsedCondition',
        'seller' => ['@type' => 'Organization', 'name' => !empty($b['store_name']) ? $b['store_name'] : SEO_BRAND],
    ];
    return array_filter($data, function ($v) { return $v !== null && $v !== ''; });
}

// --- Eski adres eşleştirme (/urun/..., /kategori/..., /sayfa/...) ---
/** Eski adres parçasından anlamlı slug: uzantı, "urun-123" gibi önek/sonek sayılar ve dolgu kelimeler atılır */
function legacy_clean_slug($path) {
    $s = preg_replace('/\.(html?|php|aspx?)$/i', '', rawurldecode((string)$path));
    $s = slugify_tr(str_replace('/', ' ', $s));
    $s = preg_replace('/(^|-)(urun|kitap|kategori|sayfa|detay|p|id)(?=-|$)/', '$1', $s);
    $s = preg_replace('/^\d+-|-\d+$/', '', trim(preg_replace('/-+/', '-', $s), '-'));
    $s = trim($s, '-');
    return ctype_digit($s) ? '' : $s; // yalnızca sayı → ad yok (id olarak ayrıca denenir)
}

/** En benzer kaydı bul (benzerlik oranı ≥ $min); $rows: [id, slug] */
function legacy_best_match(array $rows, $needle, $min = 0.72) {
    $best = null;
    $best_score = 0;
    foreach ($rows as $r) {
        $cand = (string)$r['slug'];
        if ($cand === '') continue;
        if ($cand === $needle) return $r;
        similar_text($needle, $cand, $pct);
        $score = $pct / 100;
        // "calikusu" ↔ "calikusu-resat-nuri-guntekin": baştan eşleşme güçlü işarettir
        if (strpos($cand, $needle . '-') === 0 || strpos($needle, $cand . '-') === 0) {
            $score = max($score, 0.9);
        }
        if ($score > $best_score) {
            $best_score = $score;
            $best = $r;
        }
    }
    return $best_score >= $min ? $best : null;
}

function legacy_find_book($path) {
    $raw = rawurldecode((string)$path);
    if (preg_match('/(?:^|[^0-9])(\d{1,7})(?:[^0-9]|$)/', $raw, $m) && ($b = db_fetch("SELECT id, slug FROM books WHERE id = ? AND is_active = 1", [(int)$m[1]]))) {
        // Sayı + ad birlikte varsa adın da tutması beklenir; yalnızca sayıysa id kabul edilir
        $slug = legacy_clean_slug($raw);
        if ($slug === '' || legacy_best_match([$b], $slug, 0.5)) return $b;
    }
    $slug = legacy_clean_slug($raw);
    if ($slug === '') return null;
    if ($t = slug_redirect_target('book', $slug)) {
        return db_fetch("SELECT id, slug FROM books WHERE id = ? AND is_active = 1", [$t]);
    }
    $first = explode('-', $slug)[0];
    $rows = db_fetch_all("SELECT id, slug FROM books WHERE is_active = 1 AND slug LIKE ?", [$first . '%']);
    return legacy_best_match($rows, $slug) ?: legacy_best_match(db_fetch_all("SELECT id, slug FROM books WHERE is_active = 1"), $slug, 0.8);
}

function legacy_find_category($path) {
    $slug = legacy_clean_slug($path);
    if ($slug === '') return null;
    if ($t = slug_redirect_target('category', $slug)) {
        return db_fetch("SELECT id, name, slug FROM categories WHERE id = ?", [$t]);
    }
    $rows = array_values(array_filter(db_fetch_all("SELECT id, name, slug FROM categories"), function ($c) { return !is_numeric_category_name($c['name']); }));
    // Önce tüm adres, sonra her bölüm ("tarih/osmanli" → "tarih"), en son 4+ harfli kelimeler denenir
    $tries = [$slug];
    foreach (explode('/', rawurldecode((string)$path)) as $seg) {
        $tries[] = legacy_clean_slug($seg);
    }
    foreach (explode('-', $slug) as $w) {
        if (strlen($w) >= 4) $tries[] = $w;
    }
    foreach (array_unique(array_filter($tries)) as $try) {
        foreach ($rows as $c) {
            // "roman" → "edebiyat-roman": kelime olarak geçiyorsa yeterli
            if ($c['slug'] === $try || in_array($try, explode('-', $c['slug']), true)) return $c;
        }
        if ($m = legacy_best_match($rows, $try, 0.75)) return $m;
    }
    return null;
}

/** Kalıcı yönlendirme ve çıkış */
function redirect_301($path) {
    header('Location: ' . abs_url($path), true, 301);
    header('Cache-Control: public, max-age=86400');
    exit;
}
