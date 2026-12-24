<?php
/**
 * Ana sayfa bölümleri: sahaflardan yeni eklenenler, dergiler, sahaf şeridi (logolu) ve alt kategorili kategori kartları.
 * Veriler 15 dakika önbellekte tutulur (büyük kitap tablosunda her ziyarette sorgu yapılmasın).
 * Kullanım: $hs = home_sections_data();
 */
if (!defined('SITE_URL')) exit;

define('HOME_SECTIONS_TTL', 900);

/** Kapağı olan, satıştaki kitap süzgeci */
function home_book_filter_sql(string $a = 'b'): string {
    return "{$a}.is_active = 1 AND {$a}.stock > 0 AND {$a}.cover_image IS NOT NULL AND {$a}.cover_image != '' AND {$a}.cover_image NOT LIKE '%book_placeholder.svg'";
}

/** Saf fonksiyon (birim testli): aynı sahaftan en fazla $per_store kitap alarak $limit kitaplık çeşitli bir liste seçer. */
function home_diverse_pick(array $rows, int $limit, int $per_store = 2): array {
    $out = [];
    $seen = [];
    $rest = [];
    foreach ($rows as $r) {
        $sid = (int)($r['store_id'] ?? 0);
        if (($seen[$sid] ?? 0) < $per_store) {
            $out[] = $r;
            $seen[$sid] = ($seen[$sid] ?? 0) + 1;
            if (count($out) >= $limit) return $out;
        } else {
            $rest[] = $r;
        }
    }
    // Az sahaf varsa liste kalanlarla tamamlanır
    foreach ($rest as $r) {
        if (count($out) >= $limit) break;
        $out[] = $r;
    }
    return $out;
}

/** Kategori ağacı: [parent_id => [çocuk id'leri]] ve kategori satırları */
function home_category_tree(): array {
    $rows = db_fetch_all("SELECT id, name, slug, parent_id, icon FROM categories");
    $by_id = [];
    $children = [];
    foreach ($rows as $r) {
        $by_id[(int)$r['id']] = $r;
        if ($r['parent_id'] !== null && $r['parent_id'] !== '') $children[(int)$r['parent_id']][] = (int)$r['id'];
    }
    return [$by_id, $children];
}

/** Bir kategorinin kendisi ve tüm alt kategorileri */
function home_category_descendants(int $root, array $children): array {
    $ids = [$root];
    $seen = [$root => true];
    for ($i = 0; $i < count($ids); $i++) {
        foreach ($children[$ids[$i]] ?? [] as $c) {
            if (!isset($seen[$c])) { $seen[$c] = true; $ids[] = $c; }
        }
    }
    return $ids;
}

function home_book_rows(string $where, array $params = [], int $limit = 60): array {
    return db_fetch_all("SELECT b.*, a.name AS author_name, s.name AS store_name, s.slug AS store_slug
                         FROM books b
                         LEFT JOIN authors a ON a.id = b.author_id
                         LEFT JOIN stores s ON s.id = b.store_id
                         WHERE " . home_book_filter_sql('b') . " AND (b.store_id IS NULL OR s.is_active = 1) AND {$where}
                         ORDER BY b.id DESC LIMIT " . max(1, $limit), $params);
}

function home_sections_build(): array {
    $data = ['store_books' => [], 'magazines' => [], 'magazine_url' => '', 'stores' => [], 'cat_cards' => []];
    $home = function_exists('home_store_id') ? (int)home_store_id() : 0;

    // 1) Sahaflardan yeni eklenenler (ana dükkân dışındaki sahaflar)
    try {
        $rows = home_book_rows("b.store_id IS NOT NULL AND b.store_id != ?", [$home], 80);
        $data['store_books'] = home_diverse_pick($rows, 12, 2);
    } catch (Throwable $e) {}

    [$cats, $children] = home_category_tree();

    // 2) Dergiler (ana "Dergiler" kategorisi ve alt kategorileri; tüm satıcılar)
    try {
        $mag_root = db_fetch("SELECT id, slug FROM categories WHERE parent_id IS NULL AND name = 'Dergiler' LIMIT 1");
        if ($mag_root) {
            $ids = home_category_descendants((int)$mag_root['id'], $children);
            $rows = home_book_rows("b.category_id IN (" . implode(',', array_map('intval', $ids)) . ")", [], 80);
            $data['magazines'] = home_diverse_pick($rows, 12, 3);
            $data['magazine_url'] = category_path($mag_root);
        }
    } catch (Throwable $e) {}

    // 3) Sahaf şeridi: kitabı olan etkin sahaflar, logolarıyla
    try {
        $data['stores'] = db_fetch_all("SELECT s.id, s.name, s.slug, s.city, s.logo, COUNT(b.id) AS book_count
                                        FROM stores s JOIN books b ON b.store_id = s.id AND b.is_active = 1
                                        WHERE s.is_active = 1
                                        GROUP BY s.id, s.name, s.slug, s.city, s.logo
                                        ORDER BY book_count DESC");
    } catch (Throwable $e) {}

    // 4) Kategori kartları: en çok kitabı olan ana kategoriler, en dolu 5 alt kategori ve 3 kapak
    try {
        $direct = [];
        foreach (db_fetch_all("SELECT category_id, COUNT(*) AS c FROM books WHERE is_active = 1 AND category_id IS NOT NULL GROUP BY category_id") as $r) {
            $direct[(int)$r['category_id']] = (int)$r['c'];
        }
        $total = function ($id) use (&$total, $children, $direct) {
            static $memo = [];
            if (isset($memo[$id])) return $memo[$id];
            $memo[$id] = 0; // döngüye karşı
            $n = $direct[$id] ?? 0;
            foreach ($children[$id] ?? [] as $c) $n += $total($c);
            return $memo[$id] = $n;
        };
        $roots = [];
        foreach ($cats as $id => $c) {
            if (($c['parent_id'] === null || $c['parent_id'] === '') && !is_numeric_category_name($c['name'])) {
                $n = $total($id);
                if ($n > 0) $roots[] = $c + ['book_count' => $n];
            }
        }
        usort($roots, function ($a, $b) { return $b['book_count'] <=> $a['book_count']; });
        foreach (array_slice($roots, 0, 8) as $root) {
            $rid = (int)$root['id'];
            $subs = [];
            foreach ($children[$rid] ?? [] as $cid) {
                $n = $total($cid);
                if ($n > 0 && isset($cats[$cid]) && !is_numeric_category_name($cats[$cid]['name'])) $subs[] = $cats[$cid] + ['book_count' => $n];
            }
            usort($subs, function ($a, $b) { return $b['book_count'] <=> $a['book_count']; });
            $ids = home_category_descendants($rid, $children);
            $covers = db_fetch_all("SELECT b.id, b.title, b.cover_image FROM books b LEFT JOIN stores s ON s.id = b.store_id
                                    WHERE " . home_book_filter_sql('b') . " AND (b.store_id IS NULL OR s.is_active = 1)
                                      AND b.category_id IN (" . implode(',', array_map('intval', $ids)) . ")
                                    ORDER BY b.id DESC LIMIT 3");
            $data['cat_cards'][] = ['cat' => $root, 'subs' => array_slice($subs, 0, 5), 'covers' => $covers];
        }
    } catch (Throwable $e) {}

    return $data;
}

function home_sections_data(): array {
    $key = 'home_sections_v1';
    if (function_exists('reports_cache_get') && ($hit = reports_cache_get($key, HOME_SECTIONS_TTL))) return $hit['data'];
    $data = home_sections_build();
    if (function_exists('reports_cache_put')) reports_cache_put($key, $data);
    return $data;
}

/** Sahaf adından baş harfler (logosu olmayan sahaflar için) */
function home_store_initials(string $name): string {
    $words = preg_split('/\s+/u', trim($name)) ?: [];
    $s = '';
    foreach ($words as $w) {
        if ($w === '') continue;
        $s .= mb_strtoupper(mb_substr($w, 0, 1, 'UTF-8'), 'UTF-8');
        if (mb_strlen($s, 'UTF-8') >= 2) break;
    }
    return $s !== '' ? $s : '?';
}
