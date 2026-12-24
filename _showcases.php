<?php
/**
 * ANA SAYFA VİTRİNLERİ: otomatik doldurma kuralları, sıralama ve önbellek.
 * Her bölüm (showcases) önce elle eklenen kitapları (book_showcase), sonra "item_count"a kadar kurala göre seçilen kitapları gösterir.
 * Ağır kuralların (çok satanlar, çok görüntülenenler, indirimli, günlük rastgele, kategori...) sonucu showcase_cache tablosunda
 * 1 saat tutulur; süresi dolunca eski liste hemen sunulur, yenisi sayfa gönderildikten sonra hesaplanır.
 */
if (!defined('SITE_URL')) exit;

$sc_sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
if ($sc_sqlite) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS showcase_cache (showcase_id INTEGER PRIMARY KEY, cache_key TEXT, book_ids TEXT, built_at INTEGER DEFAULT 0, lock_at INTEGER DEFAULT 0);");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS showcase_cache (showcase_id INT PRIMARY KEY, cache_key VARCHAR(64) NULL, book_ids MEDIUMTEXT NULL, built_at INT DEFAULT 0, lock_at INT DEFAULT 0) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
}

// Yeni sütunlar (ALTER). Sütunlar ilk kez eklendiğinde mevcut vitrinlere bir kerelik varsayılan kurallar atanır.
(function () {
    global $pdo, $sc_sqlite;
    $have = $sc_sqlite ? array_column($pdo->query("PRAGMA table_info(showcases)")->fetchAll(), 'name')
                       : array_column($pdo->query("SHOW COLUMNS FROM showcases")->fetchAll(), 'Field');
    $cols = [
        'is_active'    => $sc_sqlite ? 'INTEGER DEFAULT 1' : 'TINYINT DEFAULT 1',
        'sort_order'   => $sc_sqlite ? 'INTEGER DEFAULT 0' : 'INT DEFAULT 0',
        'item_count'   => $sc_sqlite ? 'INTEGER DEFAULT 12' : 'INT DEFAULT 12',
        'auto_rule'    => $sc_sqlite ? 'TEXT' : 'VARCHAR(30) NULL',
        'rule_value'   => $sc_sqlite ? 'TEXT' : 'VARCHAR(60) NULL',
        'only_cover'   => $sc_sqlite ? 'INTEGER DEFAULT 1' : 'TINYINT DEFAULT 1',
        'view_all_url' => $sc_sqlite ? 'TEXT' : 'VARCHAR(255) NULL',
    ];
    $first_time = !in_array('auto_rule', $have, true);
    foreach ($cols as $c => $t) {
        // Yayından hemen sonra aynı anda gelen istekler aynı sütunu eklemeye çalışırsa ikincisi hata vermesin
        if (!in_array($c, $have, true)) { try { $pdo->exec("ALTER TABLE showcases ADD COLUMN {$c} {$t}"); } catch (Throwable $e) {} }
    }
    if (!$first_time) return;
    // Eski aktarım her yeni kitabı Vitrindekiler ve Yeni Ürünler'e elle ekliyordu (binlerce satır): elle seçilen sayılıp otomatik
    // doldurmanın önüne geçmesinler. Sahaf kitaplarının bu iki vitrindeki bağları silinir; Yeniçeri kitaplarından 24'ten fazla
    // bağ varsa (elle seçilmiş olamayacak kadar çok) onlar da silinir.
    try {
        foreach ($pdo->query("SELECT id FROM showcases WHERE slug IN ('vitrindekiler', 'yeni-urunler')")->fetchAll() as $lr) {
            $sid = (int)$lr['id'];
            $pdo->exec("DELETE FROM book_showcase WHERE showcase_id = {$sid} AND book_id IN (SELECT id FROM books WHERE store_id IS NOT NULL)");
            $left = (int)$pdo->query("SELECT COUNT(*) FROM book_showcase WHERE showcase_id = {$sid}")->fetchColumn();
            if ($left > 24) $pdo->exec("DELETE FROM book_showcase WHERE showcase_id = {$sid}");
        }
    } catch (Throwable $e) {}
    $pdo->exec("UPDATE showcases SET sort_order = id");
    // bi-sparkles kullanılan ikon sürümünde (1.11.1) yok, boş görünüyordu
    $pdo->exec("UPDATE showcases SET icon = 'bi-lightbulb-fill' WHERE icon = 'bi-sparkles'");
    // Varsayılan kurallar id'ye değil slug/başlığa göre verilir: canlıdaki vitrin numaraları örnek verideki gibi olmayabilir.
    $by_slug = ['vitrindekiler' => 'most_viewed', 'cok-satanlar' => 'bestsellers', 'yeni-urunler' => 'newest', 'tavsiye-kitaplar' => 'random_daily',
                'sectiklerimiz' => 'random_daily', 'haftanin-urunleri' => 'discounted'];
    $by_title = ['vitrindekiler' => 'most_viewed', 'çok satanlar' => 'bestsellers', 'yeni ürünler' => 'newest', 'tavsiye kitaplar' => 'random_daily',
                 'seçtiklerimiz' => 'random_daily', 'haftanın ürünleri' => 'discounted'];
    $cat_rules = ['cocuk-kitaplari' => 'cocuk', 'çocuk kitapları' => 'cocuk', 'tarih-kitaplari' => 'tarih', 'tarih kitapları' => 'tarih'];
    foreach ($pdo->query("SELECT id, title, slug FROM showcases")->fetchAll() as $r) {
        $slug = (string)$r['slug'];
        $title = function_exists('tr_lower') ? tr_lower((string)$r['title']) : mb_strtolower((string)$r['title']);
        $rule = $by_slug[$slug] ?? $by_title[$title] ?? '';
        $val = '';
        $kw = $cat_rules[$slug] ?? $cat_rules[$title] ?? '';
        if ($rule === '' && $kw !== '') {
            // Anahtar sözcüğü içeren ilk kategori (tam eşleşen slug öncelikli); bulunamazsa kural boş kalır
            $cat = db_fetch("SELECT id FROM categories WHERE slug = ?", [$kw])
                ?: db_fetch("SELECT id FROM categories WHERE slug LIKE ? OR LOWER(name) LIKE ? OR LOWER(name) LIKE ? ORDER BY id ASC LIMIT 1", ['%' . $kw . '%', '%' . $kw . '%', '%' . str_replace(['cocuk'], ['çocuk'], $kw) . '%']);
            if ($cat) { $rule = 'category'; $val = (string)$cat['id']; }
        }
        $pdo->prepare("UPDATE showcases SET auto_rule = ?, rule_value = ? WHERE id = ?")->execute([$rule, $val, $r['id']]);
    }
})();

/** Kural kodu => yönetimde görünen ad */
function showcase_rules() {
    return [
        ''             => 'Yalnızca elle eklenenler',
        'newest'       => 'En yeni eklenenler',
        'bestsellers'  => 'Çok satanlar (son 90 gün)',
        'most_viewed'  => 'En çok görüntülenenler (son 30 gün)',
        'discounted'   => 'İndirimli ürünler (en yüksek indirim)',
        'random_daily' => 'Günlük rastgele seçki',
        'category'     => 'Bir kategoriden',
        'author'       => 'Bir yazardan',
        'publisher'    => 'Bir yayınevinden',
    ];
}

/**
 * Ana sayfa vitrinlerinin kapsamı. Varsayılan: karışık (Kitapların Efendisi + açık sahafların kitapları; sahaflar sırayla dağıtılır).
 * Site Ayarları'nda kapatılırsa yalnızca ana mağazanın (ve ana dükkânın) kitapları.
 */
function showcase_home_scope() {
    return showcase_home_mixed()
        ? ' AND (b.store_id IS NULL OR b.store_id IN (SELECT ms.id FROM stores ms WHERE ms.is_active = 1))'
        : ' AND ' . house_books_sql('b');
}
function showcase_home_mixed(): bool {
    return setting('home_mix_store_books', '1') === '1';
}

/**
 * Saf fonksiyon (birim testli): sıralı listeyi satıcılara göre karıştırır. Önce her satıcıdan en fazla $per_round kitap
 * (sıra korunur), sonra tur tur kalanlar; tek bir sahafın toplu aktarımı vitrini doldurmasın.
 * $owner: [kitap_id => satıcı anahtarı] (ana mağaza için 0)
 */
function showcase_mix_ids(array $ids, array $owner, int $per_round = 2): array {
    $queues = [];
    $order = [];
    foreach ($ids as $id) {
        $k = (string)($owner[$id] ?? 0);
        if (!isset($queues[$k])) { $queues[$k] = []; $order[] = $k; }
        $queues[$k][] = $id;
    }
    $out = [];
    while ($queues) {
        foreach ($order as $k) {
            if (empty($queues[$k])) { unset($queues[$k]); continue; }
            foreach (array_splice($queues[$k], 0, $per_round) as $id) $out[] = $id;
        }
        $order = array_values(array_filter($order, function ($k) use ($queues) { return !empty($queues[$k]); }));
        if (!$order) break;
    }
    return $out;
}

/** Kural değeri için okunur ad (kategori/yazar/yayınevi adı) */
function showcase_rule_value_label($sc) {
    $v = (int)($sc['rule_value'] ?? 0);
    if (!$v) return '';
    $rule = $sc['auto_rule'] ?? '';
    $tbl = ['category' => 'categories', 'author' => 'authors', 'publisher' => 'publishers'][$rule] ?? '';
    if ($tbl === '') return '';
    $r = db_fetch("SELECT name FROM {$tbl} WHERE id = ?", [$v]);
    if (!$r) return '';
    return $rule === 'category' ? category_display_name($r['name']) : $r['name'];
}

/** Kuralın kısa açıklaması (liste ekranı) */
function showcase_rule_text($sc) {
    $rules = showcase_rules();
    $rule = (string)($sc['auto_rule'] ?? '');
    $t = $rules[$rule] ?? $rules[''];
    if (in_array($rule, ['category', 'author', 'publisher'], true)) {
        $l = showcase_rule_value_label($sc);
        $t .= $l !== '' ? ': ' . $l : ' (seçilmemiş)';
    }
    return $t;
}

/** Önbelleği temizle (tümü ya da tek vitrin) */
function showcase_cache_clear($showcase_id = null) {
    if ($showcase_id) db_query("DELETE FROM showcase_cache WHERE showcase_id = ?", [(int)$showcase_id]);
    else db_query("DELETE FROM showcase_cache");
}

/** Kitap listesi sorgularındaki ortak süzgeç: yayında, stokta, ana sayfa kapsamı, isteğe bağlı kapaklı */
function showcase_filter_sql($home_scope, $only_cover) {
    $f = "b.is_active = 1 AND b.stock > 0" . $home_scope;
    if ($only_cover) $f .= " AND b.cover_image IS NOT NULL AND b.cover_image != '' AND b.cover_image NOT LIKE '%book_placeholder.svg'";
    return $f;
}

/** Tek bir kuralın aday kitap numaraları (sıralı; yalnızca kurala göre, süzgeçli) */
function showcase_rule_ids($rule, $value, $sc_id, $home_scope, $only_cover, $limit) {
    $f = showcase_filter_sql($home_scope, $only_cover);
    $limit = (int)$limit;
    $ids = function ($rows, $col = 'id') { return array_map('intval', array_column($rows, $col)); };
    switch ($rule) {
        case 'newest':
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} ORDER BY b.id DESC LIMIT {$limit}"));
        case 'bestsellers':
            $from = date('Y-m-d H:i:s', time() - 90 * 86400);
            return $ids(db_fetch_all("SELECT oi.book_id, SUM(oi.quantity) AS q FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN books b ON b.id = oi.book_id
                WHERE o.status NOT IN ('İptal', 'Ödeme Bekliyor') AND o.created_at >= ? AND {$f} GROUP BY oi.book_id ORDER BY q DESC, oi.book_id DESC LIMIT {$limit}", [$from]), 'book_id');
        case 'most_viewed':
            $from = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
            try {
                return $ids(db_fetch_all("SELECT ae.book_id, COUNT(*) AS c FROM analytics_events ae JOIN books b ON b.id = ae.book_id
                    WHERE ae.event_type = 'view' AND ae.book_id IS NOT NULL AND ae.created_at >= ? AND {$f} GROUP BY ae.book_id ORDER BY c DESC, ae.book_id DESC LIMIT {$limit}", [$from]), 'book_id');
            } catch (Throwable $e) {
                return [];
            }
        case 'discounted':
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} AND b.old_price > b.price AND b.price > 0 ORDER BY (b.old_price - b.price) / b.old_price DESC, b.id DESC LIMIT {$limit}"));
        case 'random_daily':
            // Güne göre sabit sıralama: her gün (ve her bölüm için) farklı bir çarpanla (id % asal) * m % asal; SQLite ve MySQL'de aynı sonuç
            $P = 100003;
            $m = 1009 + ((intdiv(time(), 86400) * 7919 + (int)$sc_id * 104729) % 90000);
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} ORDER BY ((b.id % {$P}) * {$m}) % {$P} ASC, b.id ASC LIMIT {$limit}"));
        case 'category':
            $cid = (int)$value;
            if ($cid <= 0) return [];
            $in = implode(',', array_map('intval', category_with_children_ids($cid)));
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} AND b.category_id IN ({$in}) ORDER BY b.id DESC LIMIT {$limit}"));
        case 'author':
            if ((int)$value <= 0) return [];
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} AND b.author_id = ? ORDER BY b.id DESC LIMIT {$limit}", [(int)$value]));
        case 'publisher':
            if ((int)$value <= 0) return [];
            return $ids(db_fetch_all("SELECT b.id FROM books b WHERE {$f} AND b.publisher_id = ? ORDER BY b.id DESC LIMIT {$limit}", [(int)$value]));
    }
    return [];
}

/** Kuralın aday listesi; yetmezse yedek kurallar eklenir (çok satanlar → çok görüntülenen → en yeni; çok görüntülenen → en yeni) */
function showcase_compute_candidates($sc, $home_scope, $limit = 80) {
    $rule = (string)$sc['auto_rule'];
    $chain = ['bestsellers' => ['bestsellers', 'most_viewed', 'newest'], 'most_viewed' => ['most_viewed', 'newest']][$rule] ?? [$rule];
    // Karışık kapsamda (sahaflar dahil) daha geniş aday havuzu alınır ve satıcılara göre dağıtılır
    $mix = $home_scope === showcase_home_scope() && showcase_home_mixed();
    $pool = $mix ? $limit * 6 : $limit;
    $out = [];
    foreach ($chain as $r) {
        foreach (showcase_rule_ids($r, $sc['rule_value'] ?? '', $sc['id'] ?? 0, $home_scope, !empty($sc['only_cover']), $pool) as $id) $out[$id] = true;
        if (count($out) >= $pool) break;
    }
    $ids = array_keys($out);
    if ($mix && $ids) {
        $owner = [];
        foreach (db_fetch_all("SELECT id, store_id FROM books WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")") as $r) {
            $owner[(int)$r['id']] = (int)($r['store_id'] ?? 0);
        }
        $ids = showcase_mix_ids($ids, $owner, 2);
    }
    return array_slice($ids, 0, $limit);
}

/** Aday listesi: en yeni dışındaki kurallarda 1 saatlik önbellekten (süresi dolmuşsa eskisi sunulur, yenisi yanıttan sonra hazırlanır) */
function showcase_candidates($sc, $home_scope, $use_cache = true) {
    $rule = (string)$sc['auto_rule'];
    if ($rule === '') return [];
    if (!$use_cache || $rule === 'newest' || empty($sc['id'])) return showcase_compute_candidates($sc, $home_scope);
    $key = md5(implode('|', [$rule, $sc['rule_value'] ?? '', (int)!empty($sc['only_cover']), $home_scope, $rule === 'random_daily' ? date('Ymd') : '']));
    $row = db_fetch("SELECT * FROM showcase_cache WHERE showcase_id = ?", [(int)$sc['id']]);
    $now = time();
    if ($row && $row['cache_key'] === $key) {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$row['book_ids']))));
        $age = $now - (int)$row['built_at'];
        if ($age < 3600) return $ids;
        // Süresi dolmuş: eski liste hemen sunulur; yenilemeyi tek bir istek, yanıt gittikten sonra yapar
        if ($age < 86400 * 2) {
            // mod_php'de yanıt erken kapatılamaz: kapanış işi ziyaretçiyi bekletir. Bu yüzden bir istek en fazla BİR bölümü yeniler.
            if (!empty($GLOBALS['showcase_rebuild_queued'])) return $ids;
            $lock = db_query("UPDATE showcase_cache SET lock_at = ? WHERE showcase_id = ? AND lock_at < ?", [$now, (int)$sc['id'], $now - 120]);
            if ($lock->rowCount() > 0) {
                $GLOBALS['showcase_rebuild_queued'] = true;
                register_shutdown_function(function () use ($sc, $home_scope) {
                    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
                    showcase_cache_rebuild($sc, $home_scope);
                });
            }
            return $ids;
        }
    }
    return showcase_cache_rebuild($sc, $home_scope);
}

function showcase_cache_rebuild($sc, $home_scope) {
    try {
        $ids = showcase_compute_candidates($sc, $home_scope);
        $key = md5(implode('|', [(string)$sc['auto_rule'], $sc['rule_value'] ?? '', (int)!empty($sc['only_cover']), $home_scope, $sc['auto_rule'] === 'random_daily' ? date('Ymd') : '']));
    } catch (Throwable $e) {
        return [];
    }
    // Yazma başarısız olsa da hesaplanan liste döner (bölüm boş görünmesin). Süreler 0-10 dk kaydırılır: bölümler aynı anda bayatlamasın.
    try {
        global $pdo;
        $verb = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR REPLACE' : 'REPLACE';
        db_query("{$verb} INTO showcase_cache (showcase_id, cache_key, book_ids, built_at, lock_at) VALUES (?, ?, ?, ?, 0)", [(int)$sc['id'], $key, implode(',', $ids), time() - mt_rand(0, 600)]);
    } catch (Throwable $e) {}
    return $ids;
}

/**
 * Bir vitrinde gösterilecek kitaplar (tam satırlar): önce elle eklenenler, sonra item_count'a kadar kurala göre otomatik olanlar.
 * Seçenekler: dedupe (varsayılan true: sayfada önceki bölümlerde gösterilenler mümkünse tekrarlanmaz), cache (varsayılan true), limit.
 */
function showcase_books($sc, $home_scope, $opts = []) {
    $dedupe = $opts['dedupe'] ?? true;
    $limit = max(1, (int)($opts['limit'] ?? ($sc['item_count'] ?? 12)));
    $f = showcase_filter_sql($home_scope, false);
    $ids = [];
    if (!empty($sc['id'])) {
        $ids = array_map('intval', array_column(db_fetch_all("SELECT b.id FROM books b JOIN book_showcase bs ON bs.book_id = b.id
            WHERE bs.showcase_id = ? AND {$f} ORDER BY b.id DESC LIMIT {$limit}", [(int)$sc['id']]), 'id'));
    }
    $shown = $dedupe ? ($GLOBALS['showcase_shown'] ?? []) : [];
    if (count($ids) < $limit && (string)($sc['auto_rule'] ?? '') !== '') {
        $have = array_flip($ids);
        $cand = showcase_candidates($sc, $home_scope, $opts['cache'] ?? true);
        // Önbellekteki adaylardan satılmış/kaldırılmış olanlar ŞİMDİ elenir (sonra kesilirse bölüm eksik kalırdı)
        if ($cand) {
            $live = array_flip(array_map('intval', array_column(db_fetch_all("SELECT b.id FROM books b WHERE b.id IN (" . implode(',', array_map('intval', $cand)) . ") AND {$f}"), 'id')));
            $cand = array_values(array_filter($cand, function ($id) use ($live) { return isset($live[(int)$id]); }));
        }
        foreach ([false, true] as $allow_shown) { // önce henüz gösterilmemişler, yetmezse tekrar edilenler
            foreach ($cand as $id) {
                if (count($ids) >= $limit) break 2;
                if (isset($have[$id]) || (!$allow_shown && isset($shown[$id]))) continue;
                $ids[] = $id;
                $have[$id] = true;
            }
            if (!$dedupe) break;
        }
    }
    if (!$ids) return [];
    $in = implode(',', $ids);
    $rows = [];
    foreach (db_fetch_all("SELECT b.*, a.name AS author_name, p.name AS publisher_name, s.name AS store_name, s.slug AS store_slug
                           FROM books b LEFT JOIN authors a ON b.author_id = a.id LEFT JOIN publishers p ON b.publisher_id = p.id LEFT JOIN stores s ON b.store_id = s.id
                           WHERE b.id IN ({$in}) AND {$f}") as $r) {
        $rows[(int)$r['id']] = $r;
    }
    $out = [];
    foreach ($ids as $id) {
        if (isset($rows[$id])) $out[] = $rows[$id];
    }
    if ($dedupe) {
        foreach ($out as $r) $GLOBALS['showcase_shown'][(int)$r['id']] = true;
    }
    return $out;
}

/** "Tümünü Gör" bağlantısı (site köküne göre) */
function showcase_view_all_url($sc) {
    $u = trim((string)($sc['view_all_url'] ?? ''));
    if ($u !== '') return $u;
    $rule = (string)($sc['auto_rule'] ?? '');
    $v = (int)($sc['rule_value'] ?? 0);
    if ($rule === 'category' && $v > 0 && ($c = db_fetch("SELECT id, slug FROM categories WHERE id = ?", [$v]))) return category_path($c);
    if ($rule === 'author' && $v > 0 && ($a = db_fetch("SELECT id, name, slug FROM authors WHERE id = ?", [$v]))) return author_path($a);
    if ($rule === 'publisher' && $v > 0 && ($p = db_fetch("SELECT name FROM publishers WHERE id = ?", [$v]))) return 'category.php?type=publisher&q=' . rawurlencode($p['name']);
    return 'category.php';
}
