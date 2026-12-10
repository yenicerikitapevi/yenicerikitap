<?php
/**
 * NADİRKİTAP MÜKERRER KAYIT ÖNLEME VE BİRLEŞTİRME (testi: tests/nk_dedupe_test.php)
 *
 * Sorun: Sahafın kitapları önce Excel ile (NadirKitap kodu OLMADAN) eklenip sonra yer imi / aktarım uygulamasıyla
 * aktarılınca, aktarım kitabı yalnızca NadirKitap koduyla aradığı için aynı kitabı ikinci kez ekliyordu.
 *
 * 1) nk_dedupe_adopt(): aktarım kodu tanımadığı bir kitapta önce aynı dükkândaki KODSUZ bir eşini arar ve bulursa yeni
 *    kayıt açmak yerine o kayda kodu yazar (nk_save_items çağırır). Eşleştirme sırası:
 *      a) NadirKitap görsel dosya adı (Excel'in görsel sütunu ile aktarımın görsel adları aynı dosyalar) — en güvenilir,
 *      b) ISBN (tire/boşluk farkı yok sayılır; ISBN başka kitapta olduğu için açıklamaya "ISBN: …" yazılmış olabilir),
 *      c) aynı ad + yazar (Türkçe harf / noktalama farkı yok sayılır). Aynı ad + yazardan birden çok nüsha varsa
 *         önce aynı raf kodu, sonra aynı fiyat tercih edilir; yine ayırt edilemezse en eski kayıt alınır.
 * 2) nk_dedupe_pairs() / nk_dedupe_merge(): var olan mükerrerleri bulur ve (yönetici onayıyla) birleştirir.
 *    Kodlu (NadirKitap'la eşitlenen) kayıt kalır; kodsuz eşi siparişte geçmiyorsa silinir (adresi kalan kayda
 *    yönlendirilir, vitrin/koleksiyon bağlantıları taşınır), siparişte geçiyorsa pasife alınır (faturalar bozulmasın).
 *    Aynı NadirKitap kodu dükkânda birden çok kez varsa en yeni kayıt kalır, eskiler aynı şekilde kaldırılır.
 */
if (!defined('SITE_URL')) exit;

/** Saf: karşılaştırma metni — Türkçe harfler ve aksanlar sadeleşir, küçük harf, yalnızca harf/rakam ve tek boşluk
 *  (admin/isbn_helper/lib.php ih_norm ile aynı kural; o dosya burada yüklenmez, bazı sayfalar onu require ile yükler) */
function nk_dedupe_norm($s) {
    $s = strtr((string)$s, [
        'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g', 'Ü' => 'u', 'ü' => 'u',
        'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c', 'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'Á' => 'a',
        'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ß' => 'ss',
    ]);
    $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/** Saf: kodsuz mu? */
function nk_dedupe_uncoded($code) {
    return trim((string)$code) === '';
}

/** Saf: karşılaştırma için ISBN (yalnızca rakam ve X); geçersizse '' */
function nk_dedupe_isbn($isbn, $summary = '') {
    $s = strtoupper(preg_replace('/[^0-9Xx]/', '', (string)$isbn));
    if (strlen($s) >= 10 && strlen($s) <= 13) return $s;
    if (preg_match('/ISBN:\s*([0-9Xx][0-9Xx \-]{8,20})/u', (string)$summary, $m)) {
        $s = strtoupper(preg_replace('/[^0-9Xx]/', '', $m[1]));
        if (strlen($s) >= 10 && strlen($s) <= 13) return $s;
    }
    return '';
}

/** Saf: "ad|yazar" anahtarı (ad boşsa '') */
function nk_dedupe_title_key($title, $author) {
    $t = nk_dedupe_norm($title);
    if ($t === '') return '';
    return $t . '|' . nk_dedupe_norm($author);
}

/** Saf: görsel dosya adları (küçük harf, yalnızca dosya adı) */
function nk_dedupe_images($json_or_array) {
    $list = is_array($json_or_array) ? $json_or_array : (json_decode((string)$json_or_array, true) ?: []);
    $out = [];
    foreach ((array)$list as $n) {
        $n = strtolower(trim(basename((string)$n)));
        if ($n !== '' && strlen($n) >= 5) $out[$n] = true;
    }
    return array_keys($out);
}

/** Saf: kapak gerçek bir görsel mi? */
function nk_dedupe_has_cover($cover) {
    $c = basename((string)$cover);
    return $c !== '' && $c !== 'book_placeholder.svg';
}

/**
 * Saf: aynı anahtarı taşıyan adaylar arasından seçim (birden çok nüsha): aynı raf kodu, yoksa aynı fiyat, yoksa en eski.
 * $cands: ['id','shelf_code','price'] satırları; $shelf/$price: aranan kitabınki.
 */
function nk_dedupe_pick(array $cands, $shelf = '', $price = null) {
    if (!$cands) return null;
    usort($cands, function ($a, $b) { return (int)$a['id'] <=> (int)$b['id']; });
    if (count($cands) === 1) return $cands[0];
    // Satıştaki kayıt pasif (sahafın daha önce kaldırdığı) nüshadan önce gelir
    $act = array_values(array_filter($cands, function ($c) { return (int)($c['is_active'] ?? 1) === 1; }));
    if ($act) $cands = $act;
    $shelf = trim((string)$shelf);
    if ($shelf !== '') {
        foreach ($cands as $c) if (strcasecmp(trim((string)($c['shelf_code'] ?? '')), $shelf) === 0) return $c;
    }
    if ($price !== null && (float)$price > 0) {
        foreach ($cands as $c) if (abs((float)($c['price'] ?? 0) - (float)$price) < 0.01) return $c;
    }
    return $cands[0];
}

/**
 * Saf: yalnızca ad + yazar tuttuğunda daha sıkı seçim (aynı adın farklı nüshası / baskısı yanlışlıkla eşleşmesin):
 *  - iki tarafta da raf kodu varsa ve farklıysa o aday elenir (başka nüsha),
 *  - aynı raf kodu, sonra aynı fiyat kabul edilir,
 *  - yazarsız adlarda ("Kartpostal", "Divan") yalnızca aynı raf kodu kabul edilir,
 *  - bunlar yoksa tek aday kaldıysa kabul edilir; birden çok nüsha arasında ayırt edilemiyorsa eşleşme yapılmaz.
 */
function nk_dedupe_pick_title(array $cands, $shelf, $price, $has_author) {
    $shelf = trim((string)$shelf);
    $cands = array_values(array_filter($cands, function ($c) use ($shelf) {
        $cs = trim((string)($c['shelf_code'] ?? ''));
        return $shelf === '' || $cs === '' || strcasecmp($cs, $shelf) === 0;
    }));
    if (!$cands) return null;
    usort($cands, function ($a, $b) { return (int)$a['id'] <=> (int)$b['id']; });
    $act = array_values(array_filter($cands, function ($c) { return (int)($c['is_active'] ?? 1) === 1; }));
    $pool = $act ?: $cands;
    if ($shelf !== '') {
        foreach ($pool as $c) if (strcasecmp(trim((string)($c['shelf_code'] ?? '')), $shelf) === 0) return $c;
    }
    if (!$has_author) return null; // yazarsız adlarda ("Kartpostal") yalnızca aynı raf kodu yeterli kanıt
    if ($price !== null && (float)$price > 0) {
        foreach ($pool as $c) if (abs((float)($c['price'] ?? 0) - (float)$price) < 0.01) return $c;
    }
    return count($cands) === 1 ? $cands[0] : null;
}

/**
 * Dükkânın kodsuz kayıtlarının dizini (istek boyunca bellekte; eşleşen kayıt dizinden çıkarılır, iki kez kullanılmaz).
 * Dönüş: ['rows' => [id => satır], 'img' => [ad => [id]], 'isbn' => [isbn => [id]], 'title' => [anahtar => [id]]]
 */
function &nk_dedupe_index($store_id, $reset = false) {
    static $cache = [];
    $store_id = (int)$store_id;
    if ($reset) unset($cache[$store_id]);
    if (!isset($cache[$store_id])) {
        $ix = ['rows' => [], 'img' => [], 'isbn' => [], 'title' => []];
        $rows = db_fetch_all("SELECT b.id, b.title, b.isbn, b.summary, b.shelf_code, b.price, b.is_active, b.nk_image_names, a.name AS author_name
            FROM books b LEFT JOIN authors a ON a.id = b.author_id
            WHERE b.store_id = ? AND (b.nadirkitap_code IS NULL OR TRIM(b.nadirkitap_code) = '')
              AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.book_id = b.id)", [$store_id]); // satılmış (siparişte geçen) kayıt devralınmaz
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $ix['rows'][$id] = ['id' => $id, 'shelf_code' => $r['shelf_code'], 'price' => $r['price'], 'is_active' => (int)$r['is_active']];
            foreach (nk_dedupe_images($r['nk_image_names']) as $n) $ix['img'][$n][] = $id;
            $i = nk_dedupe_isbn($r['isbn'], $r['summary']);
            if ($i !== '') $ix['isbn'][$i][] = $id;
            $k = nk_dedupe_title_key($r['title'], $r['author_name']);
            if ($k !== '') $ix['title'][$k][] = $id;
        }
        $cache[$store_id] = $ix;
    }
    return $cache[$store_id];
}

/** Dizindeki eşleşmeyi bulur (kullanılmış kayıtlar atlanır). Dönüş: [id, nasıl] ya da null */
function nk_dedupe_match(array &$ix, array $images, $isbn, $title_key, $shelf = '', $price = null) {
    $alive = function ($ids) use (&$ix) {
        $out = [];
        foreach (array_unique((array)$ids) as $id) if (isset($ix['rows'][$id])) $out[] = $ix['rows'][$id];
        return $out;
    };
    $cands = [];
    foreach ($images as $n) foreach ($alive($ix['img'][$n] ?? []) as $c) $cands[$c['id']] = $c;
    if ($cands) return [(int)nk_dedupe_pick(array_values($cands), $shelf, $price)['id'], 'görsel'];
    if ($isbn !== '' && ($c = $alive($ix['isbn'][$isbn] ?? []))) return [(int)nk_dedupe_pick($c, $shelf, $price)['id'], 'ISBN'];
    if ($title_key !== '' && ($c = $alive($ix['title'][$title_key] ?? []))) {
        $p = nk_dedupe_pick_title($c, $shelf, $price, substr($title_key, -1) !== '|');
        if ($p) return [(int)$p['id'], 'ad + yazar'];
    }
    return null;
}

/**
 * Aktarım sırasında: kodu sitede olmayan kitabın dükkândaki kodsuz eşini bulur ve ona NadirKitap kodunu yazar.
 * Dönüş: devralınan kaydın id'si ya da 0.
 */
function nk_dedupe_adopt($store_id, $nk_code, array $nk_image_names, $isbn, $title, $author, $shelf = '', $price = null, &$how = null) {
    $how = null;
    $store_id = (int)$store_id;
    $nk_code = trim((string)$nk_code);
    if ($store_id <= 0 || $nk_code === '') return 0;
    $ix = &nk_dedupe_index($store_id);
    if (!$ix['rows']) return 0;
    $m = nk_dedupe_match($ix, nk_dedupe_images($nk_image_names), nk_dedupe_isbn($isbn), nk_dedupe_title_key($title, $author), $shelf, $price);
    if (!$m) return 0;
    [$id, $found_how] = $m;
    unset($ix['rows'][$id]); // bu istekte ikinci kez kullanılmasın
    $ok = db_query("UPDATE books SET nadirkitap_code = ? WHERE id = ? AND store_id = ? AND (nadirkitap_code IS NULL OR TRIM(nadirkitap_code) = '')", [$nk_code, $id, $store_id])->rowCount();
    if (!$ok) return 0;
    $how = $found_how;
    return $id;
}

/**
 * Var olan mükerrerleri bulur. Dönüş: ['pairs' => [[keep, drop, how], ...], 'counts' => [nasıl => sayı]]
 * keep/drop: kitap satırları (id, title, nadirkitap_code, is_active, cover_image, shelf_code, has_order).
 */
function nk_dedupe_pairs($store_id) {
    $store_id = (int)$store_id;
    $rows = db_fetch_all("SELECT b.id, b.title, b.isbn, b.summary, b.shelf_code, b.price, b.nk_image_names, b.nadirkitap_code, b.is_active,
            b.cover_image, b.extra_images, b.slug, a.name AS author_name,
            (SELECT 1 FROM order_items oi WHERE oi.book_id = b.id LIMIT 1) AS has_order
        FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.store_id = ? ORDER BY b.id", [$store_id]);
    $byid = [];
    foreach ($rows as $r) $byid[(int)$r['id']] = $r;
    $pairs = [];
    $counts = [];
    $used = [];

    // 1) Aynı NadirKitap kodu birden çok kez: satıştaki en yeni kayıt kalır (eşitleme en yeniyi günceller)
    $by_code = [];
    foreach ($rows as $r) if (!nk_dedupe_uncoded($r['nadirkitap_code'])) $by_code[trim((string)$r['nadirkitap_code'])][] = (int)$r['id'];
    foreach ($by_code as $ids) {
        if (count($ids) < 2) continue;
        usort($ids, function ($a, $b) use ($byid) {
            return [(int)$byid[$b]['is_active'], $b] <=> [(int)$byid[$a]['is_active'], $a];
        });
        $keep = array_shift($ids);
        foreach ($ids as $d) {
            $pairs[] = [$byid[$keep], $byid[$d], 'aynı NadirKitap kodu'];
            $counts['aynı NadirKitap kodu'] = ($counts['aynı NadirKitap kodu'] ?? 0) + 1;
            $used[$d] = true;
        }
    }

    // 2) Kodsuz kayıt (Excel) + kodlu kayıt (aktarım): kodlu kalır
    $ix = ['rows' => [], 'img' => [], 'isbn' => [], 'title' => []];
    foreach ($rows as $r) {
        if (!nk_dedupe_uncoded($r['nadirkitap_code'])) continue;
        if (!empty($r['has_order']) && (int)$r['is_active'] !== 1) continue; // satılıp arşivlenmiş kayıt: ayrı nüsha sayılır
        $id = (int)$r['id'];
        $ix['rows'][$id] = ['id' => $id, 'shelf_code' => $r['shelf_code'], 'price' => $r['price'], 'is_active' => (int)$r['is_active']];
        foreach (nk_dedupe_images($r['nk_image_names']) as $n) $ix['img'][$n][] = $id;
        $i = nk_dedupe_isbn($r['isbn'], $r['summary']);
        if ($i !== '') $ix['isbn'][$i][] = $id;
        $k = nk_dedupe_title_key($r['title'], $r['author_name']);
        if ($k !== '') $ix['title'][$k][] = $id;
    }
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if (nk_dedupe_uncoded($r['nadirkitap_code']) || isset($used[$id])) continue;
        $m = nk_dedupe_match($ix, nk_dedupe_images($r['nk_image_names']), nk_dedupe_isbn($r['isbn'], $r['summary']),
            nk_dedupe_title_key($r['title'], $r['author_name']), (string)$r['shelf_code'], $r['price']);
        if (!$m) continue;
        [$did, $how] = $m;
        unset($ix['rows'][$did]);
        $pairs[] = [$r, $byid[$did], $how];
        $counts[$how] = ($counts[$how] ?? 0) + 1;
    }
    return ['pairs' => $pairs, 'counts' => $counts];
}

/**
 * Bulunan mükerrerleri birleştirir (tek işlemde). Dönüş: ['deleted' => n, 'deactivated' => n, 'covers' => n]
 * Kalan kayda kodsuz eşinden yalnızca eksik olanlar aktarılır: raf kodu ve (güvenilir eşleşmede) kapak görseli.
 */
function nk_dedupe_merge($store_id) {
    global $pdo;
    $store_id = (int)$store_id;
    $res = ['deleted' => 0, 'deactivated' => 0, 'covers' => 0];
    $pdo->beginTransaction();
    try {
        // Önce yazma kilidi alınır (SQLite BEGIN ertelemelidir): eşleşmeler kilit altında hesaplanır, arada çalışan bir
        // aktarım ya da sipariş listeyi bayatlatamaz
        db_query("UPDATE stores SET id = id WHERE id = ?", [$store_id]);
        $found = nk_dedupe_pairs($store_id);
        foreach ($found['pairs'] as [$keep, $drop, $how]) {
            $kid = (int)$keep['id'];
            $did = (int)$drop['id'];
            // Silinecek kayıt hâlâ okunduğu gibi mi? (kodsuz eş kodsuz, aynı-kod eşi aynı kodlu)
            $guard = nk_dedupe_uncoded($drop['nadirkitap_code'])
                ? ["(nadirkitap_code IS NULL OR TRIM(nadirkitap_code) = '')", []]
                : ["nadirkitap_code = ?", [$drop['nadirkitap_code']]];
            if (!empty($drop['has_order'])) {
                // Faturada geçiyor: silinmez, satıştan kalkar ve kodu bırakır (eşitleme yalnızca kalan kaydı görür)
                $n = db_query("UPDATE books SET is_active = 0, stock = 0, nadirkitap_code = NULL WHERE id = ? AND store_id = ? AND {$guard[0]}",
                    array_merge([$did, $store_id], $guard[1]))->rowCount();
                if ($n) $res['deactivated']++;
                continue;
            }
            $n = db_query("DELETE FROM books WHERE id = ? AND store_id = ? AND {$guard[0]} AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.book_id = books.id)",
                array_merge([$did, $store_id], $guard[1]))->rowCount();
            if (!$n) continue;
            $res['deleted']++;
            // Kalan kayda eşinden yalnızca eksik olanlar: raf kodu; kapak yalnızca eşleşme kitabın kendisini gösteriyorsa (görsel/ISBN/kod)
            $set = [];
            $args = [];
            if (trim((string)$keep['shelf_code']) === '' && trim((string)$drop['shelf_code']) !== '') {
                $set[] = 'shelf_code = ?';
                $args[] = $drop['shelf_code'];
            }
            if ($how !== 'ad + yazar' && !nk_dedupe_has_cover($keep['cover_image']) && nk_dedupe_has_cover($drop['cover_image'])) {
                $set[] = 'cover_image = ?';
                $args[] = $drop['cover_image'];
                $set[] = 'extra_images = ?';
                $args[] = $drop['extra_images'];
                $res['covers']++;
            }
            if ($set) {
                $args[] = $kid;
                db_query("UPDATE books SET " . implode(', ', $set) . " WHERE id = ?", $args);
            }
            // Eski adres kalan kayda yönlenir
            if (!empty($drop['slug'])) remember_old_slug('book', $drop['slug'], $kid);
            db_query("UPDATE slug_redirects SET target_id = ? WHERE entity = 'book' AND target_id = ?", [$kid, $did]);
            // Vitrin / koleksiyon bağlantıları kalan kayda taşınır (ikisi de bağlıysa tekrar eklenmez)
            foreach (['book_showcase' => 'showcase_id', 'book_collection' => 'collection_id'] as $t => $col) {
                foreach (db_fetch_all("SELECT {$col} AS x FROM {$t} WHERE book_id = ?", [$did]) as $link) {
                    if (!db_fetch("SELECT 1 FROM {$t} WHERE book_id = ? AND {$col} = ? LIMIT 1", [$kid, $link['x']])) {
                        db_query("INSERT INTO {$t} (book_id, {$col}) VALUES (?, ?)", [$kid, $link['x']]);
                    }
                }
                db_query("DELETE FROM {$t} WHERE book_id = ?", [$did]);
            }
            // Müşteri soruları ve ziyaret istatistiği kalan kitaba geçer (tablo henüz kurulmamışsa atlanır)
            foreach (['book_questions', 'analytics_events'] as $t) {
                try { db_query("UPDATE {$t} SET book_id = ? WHERE book_id = ?", [$kid, $did]); } catch (Throwable $e) {}
            }
            // Silinen kaydın kapak dosyası (taşınmadıysa) diskte kalır; Depolama temizliği kullanılmayan dosyaları siler
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    nk_dedupe_index($store_id, true); // önbellekteki dizin artık geçersiz
    return $res;
}
