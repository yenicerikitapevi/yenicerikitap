<?php
/**
 * BLOG (1. aşama: yalnızca yöneticinin yazdığı yazılar) - ortak fonksiyonlar
 *
 * Sitenin kendi yardımcılarını kullanır (db_*, e(), setting(), book_path(), cover_url(), format_price(), UPLOAD_DIR).
 * Tarih/saat: veritabanında tüm blog zamanları UTC saklanır (sitenin geri kalanıyla aynı); ekranda ve yönetici
 * girişinde Europe/Istanbul gösterilir. Genel saat dilimi DEĞİŞTİRİLMEZ.
 *
 * Sonraki aşamalar için blog_posts'ta author_type ('admin' | 'member' | 'ai'), author_user_id ve source_note
 * sütunları hazırdır; bu aşamada yalnızca 'admin' kullanılır.
 */
if (!defined('SITE_URL')) exit;

const BLOG_PER_PAGE = 9;
const BLOG_TZ = 'Europe/Istanbul';
const BLOG_IMG_RE = '~^\d{4}/\d{2}/[a-f0-9]{16}\.(jpg|png|webp)$~';
const BLOG_RESERVED_SLUGS = ['yazi-gonder', 'puanlarim', 'yaz-kazan', 'rss', 'kategori', 'etiket', 'ara'];

/* ------------------------------------------------------------------ */
/* Şema                                                                */
/* ------------------------------------------------------------------ */
/** Blog tablolarını (yoksa) oluşturur; başlangıç kategorilerini yalnızca tablo boşsa ekler. Ayar bayrağı sayesinde her istekte çalışmaz. */
function blog_ensure_schema() {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('blog_schema_v', '') === '1') return;

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, description TEXT, sort_order INTEGER NOT NULL DEFAULT 0)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, excerpt TEXT, content TEXT NOT NULL,
            cover_image TEXT, category_id INTEGER, tags TEXT, tag_slugs TEXT, author_name TEXT,
            author_type TEXT NOT NULL DEFAULT 'admin', author_user_id INTEGER, source_note TEXT,
            status TEXT NOT NULL DEFAULT 'taslak', word_count INTEGER NOT NULL DEFAULT 0, is_featured INTEGER NOT NULL DEFAULT 0,
            seo_title TEXT, seo_description TEXT, published_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blog_post_list ON blog_posts(status, published_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blog_post_cat ON blog_posts(category_id)");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, slug VARCHAR(140) NOT NULL UNIQUE, description VARCHAR(300) NULL, sort_order INT NOT NULL DEFAULT 0) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_posts (
            id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(200) NOT NULL, slug VARCHAR(220) NOT NULL UNIQUE, excerpt VARCHAR(400) NULL, content MEDIUMTEXT NOT NULL,
            cover_image VARCHAR(255) NULL, category_id INT NULL, tags VARCHAR(255) NULL, tag_slugs VARCHAR(300) NULL, author_name VARCHAR(120) NULL,
            author_type VARCHAR(10) NOT NULL DEFAULT 'admin', author_user_id INT NULL, source_note VARCHAR(500) NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'taslak', word_count INT NOT NULL DEFAULT 0, is_featured TINYINT NOT NULL DEFAULT 0,
            seo_title VARCHAR(70) NULL, seo_description VARCHAR(170) NULL, published_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            KEY idx_blog_post_list (status, published_at), KEY idx_blog_post_cat (category_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    if ((int)(db_fetch("SELECT COUNT(*) AS c FROM blog_categories")['c'] ?? 0) === 0) {
        $seed = [
            ['Okuma Rehberi', 'okuma-rehberi', 'Yazarlar ve seriler için okuma sırası rehberleri'],
            ['Okuma Listesi', 'okuma-listesi', 'Konuya ve yaşa göre kitap önerileri'],
            ['Sahaf Köşesi', 'sahaf-kosesi', 'İkinci el, nadir ve ilk baskı kitaplar üzerine'],
            ['Kitap Tanıtımı', 'kitap-tanitimi', 'Kısa kitap tanıtımları ve özetler'],
            ['Duyurular', 'duyurular', 'Kampanyalar, etkinlikler ve dükkândan haberler'],
        ];
        foreach ($seed as $i => [$n, $s, $d]) {
            db_query("INSERT INTO blog_categories (name, slug, description, sort_order) VALUES (?, ?, ?, ?)", [$n, $s, $d, $i + 1]);
        }
    }
    db_query("DELETE FROM settings WHERE setting_key = 'blog_schema_v'");
    db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('blog_schema_v', '1')");
}

/* ------------------------------------------------------------------ */
/* Zaman                                                               */
/* ------------------------------------------------------------------ */
function blog_now() { return gmdate('Y-m-d H:i:s'); }

/** UTC saklanan zamanı Istanbul saatine çevirip biçimler */
function blog_local($utc, $fmt = 'Y-m-d H:i') {
    if (!$utc) return '';
    try {
        return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(BLOG_TZ))->format($fmt);
    } catch (Throwable $e) {
        return '';
    }
}

/** Yönetici formundaki (Istanbul saati, datetime-local) değeri UTC'ye çevirir; geçersizse null */
function blog_input_to_utc($local) {
    $local = trim((string)$local);
    if ($local === '') return null;
    try {
        return (new DateTime($local, new DateTimeZone(BLOG_TZ)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

function blog_date_tr($utc) {
    if (!$utc) return '';
    $aylar = ['', 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    $d = blog_local($utc, 'j|n|Y');
    if ($d === '') return '';
    [$g, $a, $y] = explode('|', $d);
    return $g . ' ' . $aylar[(int)$a] . ' ' . $y;
}

/* ------------------------------------------------------------------ */
/* Küçük yardımcılar                                                   */
/* ------------------------------------------------------------------ */
function blog_slugify($text) {
    $map = ['ç' => 'c', 'Ç' => 'c', 'ğ' => 'g', 'Ğ' => 'g', 'ı' => 'i', 'I' => 'i', 'İ' => 'i', 'ö' => 'o', 'Ö' => 'o',
            'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u', 'â' => 'a', 'Â' => 'a', 'î' => 'i', 'Î' => 'i', 'û' => 'u', 'Û' => 'u'];
    $text = mb_strtolower(strtr((string)$text, $map), 'UTF-8');
    $text = trim((string)preg_replace('/[^a-z0-9]+/', '-', $text), '-');
    return $text !== '' ? substr($text, 0, 200) : 'yazi';
}

function blog_url($slug)     { return '/blog/' . rawurlencode($slug); }
function blog_cat_url($slug) { return '/blog/kategori/' . rawurlencode($slug); }
function blog_tag_url($tag)  { return '/blog/etiket/' . rawurlencode(blog_slugify($tag)); }

/** Yazıdaki kelime sayısı ([kitap:...] kodları ve etiketler sayılmaz) */
function blog_word_count($html) {
    $text = preg_replace('~\[kitap[^\]]*\]~i', ' ', (string)$html) ?? (string)$html;
    $text = preg_replace('~<(br|/p|/h[1-6]|/li|/blockquote|/td|/th)[^>]*>~i', ' ', $text) ?? $text;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return (int)preg_match_all("~[\\p{L}\\p{N}]+(?:['’][\\p{L}]+)?~u", $text);
}

function blog_reading_minutes($html) {
    return max(1, (int)ceil(blog_word_count($html) / 200));
}

function blog_tags_array($tags) {
    $out = [];
    foreach (explode(',', (string)$tags) as $t) {
        $t = trim($t);
        if ($t !== '') $out[blog_slugify($t)] = $t;
    }
    return $out;
}

/** Etiket araması için ",etiket-1,etiket-2," biçimi */
function blog_tag_slugs($tags) {
    $t = array_keys(blog_tags_array($tags));
    return $t ? ',' . implode(',', $t) . ',' : null;
}

function blog_reserved_slug($slug) { return in_array($slug, BLOG_RESERVED_SLUGS, true); }

function blog_tr_upper($s) { return mb_strtoupper(strtr((string)$s, ['i' => 'İ', 'ı' => 'I']), 'UTF-8'); }

/* ------------------------------------------------------------------ */
/* Yönetici ve CSRF                                                    */
/* ------------------------------------------------------------------ */
function blog_is_admin() {
    return (($_SESSION['admin_user']['role'] ?? '') === 'admin');
}

function blog_csrf_token() {
    if (empty($_SESSION['blog_csrf'])) {
        $_SESSION['blog_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['blog_csrf'];
}

function blog_csrf_ok() {
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return !empty($_SESSION['blog_csrf']) && is_string($sent) && hash_equals($_SESSION['blog_csrf'], $sent);
}

/* ------------------------------------------------------------------ */
/* HTML temizleme                                                      */
/* ------------------------------------------------------------------ */
function blog_site_host() {
    return strtolower((string)parse_url(CANONICAL_URL, PHP_URL_HOST));
}

/** Editörden gelen HTML'i izin verilen etiket ve özelliklere göre temizler (beyaz liste). $ugc: üye yazısı (dış bağlantılara rel="nofollow ugc noopener") */
function blog_sanitize_html($html, $ugc = false) {
    $allowed = [
        'p' => [], 'br' => [], 'hr' => [], 'h2' => [], 'h3' => [], 'h4' => [],
        'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [], 'code' => [], 'pre' => [],
        'a' => ['href', 'title', 'target'], 'img' => ['src', 'alt', 'width', 'height'],
        'figure' => [], 'figcaption' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];
    $drop = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'svg', 'math', 'base', 'noscript', 'template', 'frameset', 'applet'];
    $host = blog_site_host();

    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="blog-root">' . (string)$html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('blog-root');
    if (!$root) return '';

    $walk = function (DOMNode $node) use (&$walk, $allowed, $drop, $host, $ugc) {
        for ($i = $node->childNodes->length - 1; $i >= 0; $i--) {
            $child = $node->childNodes->item($i);
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction || $child instanceof DOMCdataSection) { $node->removeChild($child); continue; }
            if (!($child instanceof DOMElement)) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, $drop, true)) { $node->removeChild($child); continue; }
            $walk($child);
            if (!isset($allowed[$tag])) {
                // etiketi kaldır, içeriği koru
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->name);
                if (!in_array($name, $allowed[$tag], true)) { $child->removeAttribute($attr->name); continue; }
                $val = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $attr->value));
                if ($name === 'href') {
                    // yalnızca http(s), site içi yol, #, mailto, tel; "//site" ve "/\site" (başka siteye gider) yasak
                    $ok = preg_match('~^(https?://|#|mailto:|tel:)~i', $val) || (preg_match('~^/~', $val) && !preg_match('~^/[/\\\\]~', $val));
                    // kullanıcı bilgisi içeren adres (https://site.com:x@baska.site) başka siteye gider ama site içi görünür: yasak
                    if ($ok && preg_match('~^https?://[^/?#]*@~i', $val)) $ok = false;
                    if (!$ok) { $child->removeAttribute($attr->name); continue; }
                } elseif ($name === 'src') {
                    $ok = preg_match('~^https?://~i', $val) || (preg_match('~^/~', $val) && !preg_match('~^/[/\\\\]~', $val));
                    if (!$ok) { $child->removeAttribute($attr->name); continue; }
                } elseif ($name === 'target' && $val !== '_blank') {
                    $child->removeAttribute($attr->name);
                    continue;
                } elseif (in_array($name, ['width', 'height', 'colspan', 'rowspan'], true) && !ctype_digit($val)) {
                    $child->removeAttribute($attr->name);
                    continue;
                }
                $child->setAttribute($attr->name, $val);
            }
            if ($tag === 'a' && !$child->hasAttribute('href')) {
                // bağlantı adresi geçersiz/zararlıydı: etiketi kaldır, metni koru
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            if ($tag === 'a') {
                $href = $child->getAttribute('href');
                if (preg_match('~^https?://([^/:?#]+)~i', $href, $m) && strcasecmp(preg_replace('/^www\./i', '', $m[1]), preg_replace('/^www\./i', '', $host)) !== 0) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', $ugc ? 'nofollow ugc noopener' : 'noopener noreferrer nofollow');
                } else {
                    $child->removeAttribute('rel');
                    if ($child->getAttribute('target') !== '_blank') $child->removeAttribute('target');
                }
            }
            if ($tag === 'img') {
                if (!$child->hasAttribute('src')) { $node->removeChild($child); continue; }
                $child->setAttribute('loading', 'lazy');
                $child->setAttribute('decoding', 'async');
            }
        }
    };
    $walk($root);

    $out = '';
    foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    return trim($out);
}

/* ------------------------------------------------------------------ */
/* İçerik işleme: içindekiler + kitap kartları                         */
/* ------------------------------------------------------------------ */
/** H2/H3 başlıklarına id ekler; içindekiler listesini döndürür. @return array{0:string,1:array} */
function blog_build_toc($html) {
    if (trim((string)$html) === '') return [(string)$html, []];
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="blog-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('blog-root');
    if (!$root) return [$html, []];
    $toc = [];
    $used = [];
    $xp = new DOMXPath($doc);
    foreach ($xp->query('.//h2|.//h3', $root) as $h) {
        $text = trim($h->textContent);
        if ($text === '') continue;
        $id = blog_slugify($text);
        $base = $id;
        $n = 2;
        while (isset($used[$id])) $id = $base . '-' . $n++;
        $used[$id] = true;
        $h->setAttribute('id', $id);
        $toc[] = ['id' => $id, 'text' => $text, 'level' => strtolower($h->tagName) === 'h2' ? 2 : 3];
    }
    $out = '';
    foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    return [$out, $toc];
}

/** Kitap kartı için kitap: yalnızca vitrinde görünen kitaplar (aktif; sahaf kitabıysa dükkân da aktif) */
function blog_book($id) {
    static $cache = [];
    $id = (int)$id;
    if (array_key_exists($id, $cache)) return $cache[$id];
    $row = db_fetch("SELECT b.id, b.slug, b.title, b.price, b.old_price, b.stock, b.cover_image, a.name AS author_name, s.name AS store_name
                     FROM books b LEFT JOIN authors a ON a.id = b.author_id LEFT JOIN stores s ON s.id = b.store_id
                     WHERE b.id = ? AND b.is_active = 1 AND (b.store_id IS NULL OR s.is_active = 1)", [$id]);
    return $cache[$id] = ($row ?: null);
}

/** Yönetici editöründeki "Kitap kartı ekle" araması (Türkçe büyük/küçük harf farkı gözetilmez) */
function blog_book_search($q, $limit = 12) {
    $q = trim((string)$q);
    if ($q === '') return [];
    $vars = array_values(array_unique([$q, tr_lower($q), blog_tr_upper($q), mb_convert_case(tr_lower($q), MB_CASE_TITLE, 'UTF-8')]));
    $w = [];
    $args = [];
    foreach ($vars as $v) {
        $like = '%' . addcslashes($v, '%_\\') . '%';
        $w[] = "(b.title LIKE ? ESCAPE '\\' OR a.name LIKE ? ESCAPE '\\')";
        array_push($args, $like, $like);
    }
    if (ctype_digit($q)) {
        $w[] = 'b.id = ?';
        $args[] = (int)$q;
    }
    return db_fetch_all("SELECT b.id, b.slug, b.title, b.price, b.stock, b.cover_image, a.name AS author_name
                         FROM books b LEFT JOIN authors a ON a.id = b.author_id LEFT JOIN stores s ON s.id = b.store_id
                         WHERE b.is_active = 1 AND (b.store_id IS NULL OR s.is_active = 1) AND (" . implode(' OR ', $w) . ")
                         ORDER BY b.id DESC LIMIT " . max(1, min(30, (int)$limit)), $args);
}

/** Kitap kartı (tüm alanlar kaçışlı) */
function blog_book_card(array $b) {
    $url = '/' . book_path($b);
    $price = (float)$b['price'];
    $old = !empty($b['old_price']) ? (float)$b['old_price'] : 0.0;
    $disc = ($old > $price && $old > 0) ? (int)round(100 - $price * 100 / $old) : 0;
    $stock = (int)($b['stock'] ?? 0);

    $h = '<div class="bk-card"><a class="bk-cover" href="' . e($url) . '">';
    $h .= cover_picture($b['cover_image'] ?? '', cover_alt($b), '', 200, 300, true);
    if ($disc > 0) $h .= '<span class="bk-badge">%' . $disc . ' indirim</span>';
    $h .= '</a><div class="bk-body">';
    if (!empty($b['author_name'])) $h .= '<div class="bk-author">' . e($b['author_name']) . '</div>';
    $h .= '<a class="bk-title" href="' . e($url) . '">' . e($b['title']) . '</a>';
    if (!empty($b['store_name'])) $h .= '<div class="bk-store">Sahaf: ' . e($b['store_name']) . '</div>';
    $h .= '<div class="bk-price"><strong>' . e(format_price($price)) . '</strong>';
    if ($disc > 0) $h .= ' <del>' . e(format_price($old)) . '</del>';
    $h .= '</div>';
    $h .= $stock > 0
        ? '<div class="bk-stock ok">' . ($stock === 1 ? 'Son 1 adet' : 'Stokta') . '</div>'
        : '<div class="bk-stock no">Tükendi</div>';
    $h .= '<a class="bk-btn" href="' . e($url) . '">' . ($stock > 0 ? 'Kitabı İncele' : 'İncele') . '</a>';
    return $h . '</div></div>';
}

/**
 * [kitap:ID] kısa kodlarını kitap kartına çevirir. Yan yana kartlar tek sıra olur.
 * @return array{0:string,1:array} işlenmiş HTML ve yazıda geçen kitaplar
 */
function blog_render_shortcodes($html) {
    $found = [];
    $re = '~\[kitap:\s*(\d{1,10})\s*\]~i';

    // Paragraf içinde tek başına duran kısa kodlar
    $html = preg_replace_callback('~<p>((?:\s|&nbsp;|<br\s*/?>)*(?:\[kitap:[^\]]*\](?:\s|&nbsp;|<br\s*/?>)*)+)</p>~i',
        function ($m) use ($re, &$found) {
            preg_match_all($re, $m[1], $all);
            $cards = '';
            foreach ($all[1] as $id) {
                $b = blog_book($id);
                if ($b) { $cards .= blog_book_card($b); $found[$b['id']] = $b; }
            }
            return $cards !== '' ? '<div class="bk-row">' . $cards . '</div>' : '';
        }, (string)$html) ?? (string)$html;

    // Metin içinde kalanlar: kitap bağlantısı
    $html = preg_replace_callback($re, function ($m) use (&$found) {
        $b = blog_book($m[1]);
        if (!$b) return '';
        $found[$b['id']] = $b;
        return '<a href="' . e('/' . book_path($b)) . '">' . e($b['title']) . '</a>';
    }, $html) ?? $html;

    $html = preg_replace('~</div>\s*<div class="bk-row">~', '', $html) ?? $html;
    return [$html, array_values($found)];
}

/* ------------------------------------------------------------------ */
/* Sorgular                                                            */
/* ------------------------------------------------------------------ */
function blog_categories() {
    return db_fetch_all("SELECT * FROM blog_categories ORDER BY sort_order, name");
}

function blog_category_by_slug($slug) {
    return db_fetch("SELECT * FROM blog_categories WHERE slug = ?", [$slug]) ?: null;
}

/** Yayında olan: durum 'yayinda' ve yayın zamanı gelmiş (ileri tarihli = zamanlanmış, görünmez) */
function blog_public_where() {
    return "p.status = 'yayinda' AND p.published_at IS NOT NULL AND p.published_at <= ?";
}

/** Yazı listesi. $f: category_id, tag_slug, q, exclude. */
function blog_posts_query(array $f, $page, $perPage, &$total = null) {
    $where = [blog_public_where()];
    $args = [blog_now()];
    if (!empty($f['category_id'])) { $where[] = 'p.category_id = ?'; $args[] = (int)$f['category_id']; }
    if (!empty($f['tag_slug']))    { $where[] = 'p.tag_slugs LIKE ?'; $args[] = '%,' . preg_replace('/[^a-z0-9-]/', '', $f['tag_slug']) . ',%'; }
    if (!empty($f['exclude']))     { $where[] = 'p.id <> ?'; $args[] = (int)$f['exclude']; }
    if (isset($f['q']) && trim($f['q']) !== '') {
        $q = trim($f['q']);
        // SQLite LIKE yalnızca ASCII harflerde büyük/küçük farkı gözetmez: Türkçe için birkaç yazım biçimi denenir
        $vars = array_values(array_unique([$q, tr_lower($q), blog_tr_upper($q), mb_convert_case(tr_lower($q), MB_CASE_TITLE, 'UTF-8')]));
        $or = [];
        foreach ($vars as $v) {
            $like = '%' . addcslashes($v, '%_\\') . '%';
            $or[] = "(p.title LIKE ? ESCAPE '\\' OR p.excerpt LIKE ? ESCAPE '\\' OR p.content LIKE ? ESCAPE '\\')";
            array_push($args, $like, $like, $like);
        }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    $w = implode(' AND ', $where);
    $total = (int)(db_fetch("SELECT COUNT(*) AS c FROM blog_posts p WHERE $w", $args)['c'] ?? 0);
    $offset = max(0, ((int)$page - 1) * (int)$perPage);
    return db_fetch_all("SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.cover_image, p.tags, p.published_at, p.updated_at, p.author_name, c.name AS cat_name, c.slug AS cat_slug
                         FROM blog_posts p LEFT JOIN blog_categories c ON c.id = p.category_id
                         WHERE $w ORDER BY p.published_at DESC, p.id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset, $args);
}

function blog_featured_post() {
    return db_fetch("SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.cover_image, p.tags, p.published_at, p.updated_at, c.name AS cat_name, c.slug AS cat_slug
                     FROM blog_posts p LEFT JOIN blog_categories c ON c.id = p.category_id
                     WHERE " . blog_public_where() . " AND p.is_featured = 1 ORDER BY p.published_at DESC LIMIT 1", [blog_now()]) ?: null;
}

/** Tek yazı (kamuya açık olup olmadığına bakmaz) */
function blog_post_by_slug($slug) {
    return db_fetch("SELECT p.*, c.name AS cat_name, c.slug AS cat_slug FROM blog_posts p LEFT JOIN blog_categories c ON c.id = p.category_id WHERE p.slug = ?", [$slug]) ?: null;
}

function blog_is_live(array $p) {
    return $p['status'] === 'yayinda' && !empty($p['published_at']) && $p['published_at'] <= blog_now();
}

/** Ana sayfa için en son yazılar (yayında yazı yoksa boş dizi; hata sayfayı bozmaz) */
function blog_home_posts($limit = 3) {
    try {
        blog_ensure_schema();
        return db_fetch_all("SELECT p.id, p.title, p.slug, p.excerpt, p.cover_image, p.published_at, c.name AS cat_name
                             FROM blog_posts p LEFT JOIN blog_categories c ON c.id = p.category_id
                             WHERE " . blog_public_where() . " ORDER BY p.published_at DESC, p.id DESC LIMIT " . (int)$limit, [blog_now()]);
    } catch (Throwable $e) {
        return [];
    }
}

/* ------------------------------------------------------------------ */
/* Görseller                                                           */
/* ------------------------------------------------------------------ */
function blog_img_dir() { return rtrim(UPLOAD_DIR, '/') . '/blog'; }

/** Kapak / yazı görselinin site köküne göre adresi ('' = geçersiz ad) */
function blog_img_url($file) {
    return (is_string($file) && preg_match(BLOG_IMG_RE, $file)) ? '/blog_img.php?f=' . $file : '';
}

function blog_cover_html(array $p, $lazy = true) {
    $u = blog_img_url($p['cover_image'] ?? '');
    if ($u !== '') {
        return '<img src="' . e($u) . '" alt="' . e($p['title']) . '"' . ($lazy ? ' loading="lazy" decoding="async"' : ' fetchpriority="high"') . ' width="800" height="500">';
    }
    return '<span class="bp-noimg">' . e(($p['cat_name'] ?? '') ?: 'Blog') . '</span>';
}

/**
 * Yüklenen görseli doğrular ve GD ile HER ZAMAN yeniden kodlar (EXIF/GPS silinir; polyglot dosyalar etkisizleşir).
 * @return string blog klasörüne göre yol: YYYY/MM/<16 hex>.(jpg|png|webp)
 * @throws RuntimeException
 */
function blog_save_image(array $file, $maxWidth = 1600) {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Dosya yüklenemedi.');
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Geçersiz yükleme.');
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) throw new RuntimeException('Görsel en fazla 8 MB olabilir.');
    if (!function_exists('imagecreatetruecolor')) throw new RuntimeException('Sunucuda görsel işleme (GD) kurulu değil.');
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) throw new RuntimeException('Sadece JPG, PNG veya WEBP yükleyebilirsiniz.');
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w < 1 || $h < 1) throw new RuntimeException('Görsel okunamadı.');
    if ($w * $h > 25000000) throw new RuntimeException('Görsel çok büyük (en fazla yaklaşık 25 megapiksel).');
    $ext = $types[$info[2]];

    $src = $ext === 'jpg' ? @imagecreatefromjpeg($file['tmp_name']) : ($ext === 'png' ? @imagecreatefrompng($file['tmp_name']) : (function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false));
    if (!$src) throw new RuntimeException('Görsel okunamadı.');

    // Telefon fotoğraflarındaki yön bilgisi EXIF'te durur; silinmeden önce uygulanır
    if ($ext === 'jpg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file['tmp_name']);
        $rot = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($rot !== 0 && ($r = imagerotate($src, $rot, 0))) {
            $src = $r;
            $w = imagesx($src);
            $h = imagesy($src);
        }
    }

    $nw = $w;
    $nh = $h;
    if ($w > $maxWidth) {
        $nw = $maxWidth;
        $nh = max(1, (int)round($h * $maxWidth / $w));
    }
    $dst = imagecreatetruecolor($nw, $nh);
    if ($ext === 'jpg') {
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    } else {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);

    $sub = gmdate('Y') . '/' . gmdate('m');
    $dir = blog_img_dir() . '/' . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        imagedestroy($dst);
        throw new RuntimeException('Yükleme klasörü oluşturulamadı.');
    }
    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    $ok = $ext === 'jpg' ? imagejpeg($dst, $dest, 84) : ($ext === 'png' ? imagepng($dst, $dest, 7) : (function_exists('imagewebp') && imagewebp($dst, $dest, 82)));
    imagedestroy($dst);
    if (!$ok || !is_file($dest)) {
        @unlink($dest);
        throw new RuntimeException('Görsel kaydedilemedi.');
    }
    return $sub . '/' . $name;
}

/** Blog görselini diskten siler (yalnızca geçerli biçimdeki adlar) */
function blog_delete_image($file) {
    if (is_string($file) && preg_match(BLOG_IMG_RE, $file)) {
        $path = blog_img_dir() . '/' . $file;
        if (is_file($path)) @unlink($path);
    }
}

/** Yazı içeriğinde kullanılan blog görsellerinin adları */
function blog_content_images($html) {
    $out = [];
    if (preg_match_all('~blog_img\.php\?f=(\d{4}/\d{2}/[a-f0-9]{16}\.(?:jpg|png|webp))~', (string)$html, $m)) {
        $out = array_values(array_unique($m[1]));
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* Görünüm yardımcıları                                                */
/* ------------------------------------------------------------------ */
function blog_post_card(array $p) {
    $url = e(blog_url($p['slug']));
    $h = '<article class="bp-card"><a class="bp-img" href="' . $url . '">' . blog_cover_html($p) . '</a><div class="bp-body">';
    if (!empty($p['cat_name']) && !empty($p['cat_slug'])) $h .= '<a class="bp-cat" href="' . e(blog_cat_url($p['cat_slug'])) . '">' . e($p['cat_name']) . '</a>';
    $h .= '<h3 class="bp-title"><a href="' . $url . '">' . e($p['title']) . '</a></h3>';
    if (!empty($p['excerpt'])) $h .= '<p class="bp-excerpt">' . e($p['excerpt']) . '</p>';
    $h .= '<div class="bp-meta"><span>' . e(blog_date_tr($p['published_at'])) . '</span>';
    if (isset($p['content'])) $h .= '<span>·</span><span>' . blog_reading_minutes($p['content']) . ' dk okuma</span>';
    return $h . '</div></div></article>';
}

function blog_pagination($page, $total, $perPage, $baseUrl) {
    $pages = (int)ceil($total / $perPage);
    if ($pages <= 1) return '';
    $sep = strpos($baseUrl, '?') !== false ? '&' : '?';
    $link = function ($n) use ($baseUrl, $sep) { return $n === 1 ? $baseUrl : $baseUrl . $sep . 'sayfa=' . $n; };
    $h = '<nav class="bl-pages" aria-label="Sayfalar">';
    if ($page > 1) $h .= '<a href="' . e($link($page - 1)) . '" rel="prev">&lsaquo; Önceki</a>';
    for ($i = 1; $i <= $pages; $i++) {
        if ($i === 1 || $i === $pages || abs($i - $page) <= 1) {
            $h .= $i === $page ? '<span class="cur" aria-current="page">' . $i . '</span>' : '<a href="' . e($link($i)) . '">' . $i . '</a>';
        } elseif (abs($i - $page) === 2) {
            $h .= '<span class="dots">…</span>';
        }
    }
    if ($page < $pages) $h .= '<a href="' . e($link($page + 1)) . '" rel="next">Sonraki &rsaquo;</a>';
    return $h . '</nav>';
}

/** Ana sayfadaki "Blogdan son yazılar" bölümü (yazı yoksa boş metin) */
function blog_home_section(array $posts) {
    if (!$posts) return '';
    $h = '<section class="py-5 border-top blog-wrap blog-home"><div class="container">'
       . '<div class="d-flex align-items-center justify-content-between mb-4"><div>'
       . '<h2 class="section-title h3 mb-0"><i class="bi bi-journal-text text-danger me-2"></i>Blogdan Son Yazılar</h2>'
       . '<small class="text-muted">Okuma rehberleri, kitap listeleri ve sahaf köşesi</small></div>'
       . '<a href="/blog" class="btn btn-sm btn-outline-dark rounded-pill px-3 font-semibold">Tüm Yazılar</a></div>'
       . '<div class="bl-grid">';
    foreach ($posts as $p) $h .= blog_post_card($p);
    return $h . '</div></div></section>';
}
