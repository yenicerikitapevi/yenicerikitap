<?php
/**
 * NadirKitap kitap kaydetme yolu (ortak): masaüstü aktarım uygulaması (api/nkapp/index.php, POST /pbatch/...)
 * ve yer imi aktarımı (nk/api.php, op "books") aynı işlevle kaydeder.
 * Ayrıca yer imi aktarımı için sunucuda fotoğraf indirme (yalnızca *.nadirkitap.com) ve filigran temizleme
 * (admin/watermark_lib.php wm_clean) yardımcıları.
 */
require_once __DIR__ . '/_nk_dedupe.php';

// Yardımcı fonksiyonlar: Yazar / Yayınevi / Kategori çözümleme ve oluşturma
function nk_resolve_entity($table, $name, &$cache) {
    $clean = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string)$name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($clean === '' || $clean === '-') {
        if ($table === 'authors') $clean = 'Kolektif / Belirtilmemiş';
        elseif ($table === 'publishers') $clean = 'Belirtilmemiş';
        else $clean = 'Genel / Sahaf';
    }
    if (mb_strlen($clean, 'UTF-8') > 115) {
        $clean = mb_substr($clean, 0, 115, 'UTF-8');
    }
    $key = tr_lower($clean);
    if (isset($cache[$table][$key])) {
        return (int)$cache[$table][$key];
    }
    $existing = find_by_name($table, $clean);
    if ($existing) {
        $id = (int)$existing['id'];
        $cache[$table][$key] = $id;
        return $id;
    }
    $slug = unique_slug($table, $clean);
    db_query("INSERT INTO {$table} (name, slug) VALUES (?, ?)", [$clean, $slug]);
    $id = (int)db_last_id();
    $cache[$table][$key] = $id;
    return $id;
}

function nk_parse_price($val) {
    $s = trim((string)$val);
    $s = str_ireplace(['TL', '₺', ' '], '', $s);
    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false) {
        $s = str_replace(',', '.', $s);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        // Yalnızca nokta var ve her noktadan sonra tam üç rakam: Türkçe binlik ayırıcı ("1.250 TL" = 1250; "14.00" ondalıktır)
        $s = str_replace('.', '', $s);
    }
    $num = (float)preg_replace('/[^0-9.]/', '', $s);
    return max(0.0, round($num, 2));
}

/**
 * Gelen üründeki görsel adreslerinin dosya adları (küçük harf, sorgu dizesiz), NadirKitap sırasıyla (ilki kapak).
 * Hem meta.image1..image10 hem meta.photoUrls (liste ya da ayraçlı metin) desteklenir.
 */
function nk_image_basenames($meta, $images = []) {
    $urls = [];
    for ($i = 1; $i <= 10; $i++) {
        if (!empty($meta['image' . $i]) && is_string($meta['image' . $i])) $urls[] = $meta['image' . $i];
    }
    foreach (['photoUrls', 'photoUrl', 'photos'] as $k) {
        if (empty($meta[$k])) continue;
        $v = $meta[$k];
        if (is_string($v)) {
            $j = json_decode($v, true);
            $v = is_array($j) ? $j : preg_split('/[\s|;]+/', $v, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (is_array($v)) {
            foreach ($v as $u) {
                if (is_string($u)) $urls[] = $u;
                elseif (is_array($u)) $urls[] = (string)($u['url'] ?? $u['src'] ?? '');
            }
        }
    }
    // Uygulama görseli gövdede base64 gönderirken özgün dosya adını da verebilir
    if (is_array($images)) {
        foreach ($images as $img) {
            if (is_array($img)) {
                foreach (['fileName', 'filename', 'name', 'url'] as $k) {
                    if (!empty($img[$k]) && is_string($img[$k])) { $urls[] = $img[$k]; break; }
                }
            }
        }
    }
    $out = [];
    foreach ($urls as $u) {
        $path = (string)parse_url(trim($u), PHP_URL_PATH);
        $b = strtolower(rawurldecode(basename(str_replace('\\', '/', $path))));
        if ($b !== '' && preg_match('/\.(jpe?g|png|webp|gif)$/', $b) && !in_array($b, $out, true)) $out[] = $b;
    }
    return $out;
}

/** Teşhis: uygulamanın gönderdiği meta anahtarlarını yalnızca bir kez kaydeder (günlüğü şişirmez) */
function nk_log_meta_keys_once($meta) {
    static $done = false;
    if ($done || !is_array($meta)) return;
    $done = true;
    try {
        if (setting('nk_meta_keys_seen', '') !== '') return;
        $keys = implode(',', array_keys($meta));
        $img = [];
        foreach (['image1', 'photoUrls'] as $k) {
            if (isset($meta[$k])) $img[] = $k . '=' . substr(json_encode($meta[$k], JSON_UNESCAPED_SLASHES), 0, 160);
        }
        db_query("DELETE FROM settings WHERE setting_key = 'nk_meta_keys_seen'");
        db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('nk_meta_keys_seen', ?)", [substr($keys . ' | ' . implode(' ', $img), 0, 1500)]);
    } catch (Throwable $e) {
    }
}

function nk_clean_description($html) {
    $text = (string)$html;
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = preg_replace('/<\/p>/i', "\n\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/\r\n|\r/", "\n", $text);
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text);
}

/**
 * Uygulamanın gönderdiği ürünleri ($items: [['meta' => [...], 'images' => [['base64' => ..., 'extension' => 'jpg'], ...]], ...])
 * mağazaya kaydeder: yeni kitap ekler ya da aynı nadirkitap_code ile bu mağazadaki (veya mağazasız) kitabı günceller.
 * Tek veritabanı işlemiyle yazılır; hata olursa geri alınır, günlüğe yazılır ve istisna yeniden fırlatılır
 * (çağıran kendi yanıtını üretir). Dönüş: ['saved' => kaydedilen kitap sayısı, 'codes' => kaydedilen NadirKitap kodları,
 * 'book_ids' => kaydedilen kitapların id'leri].
 * $claim_unowned=false: mağazasız (store_id NULL, Yeniçeri'nin kendi) kitaplara asla dokunulmaz; aynı kodla bu mağazaya
 * yeni kayıt açılır. Yer imi yolu (nk/api.php) bunu kullanır: anahtarı ele geçiren ya da başka bir sahaf, kitabevinin
 * NadirKitap kodunu bilerek onun kitabını kendi mağazasına taşıyamaz.
 */
function nk_save_items(?int $store_id, array $items, bool $claim_unowned = true): array {
    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0775, true);
    }

    $entity_cache = ['authors' => [], 'publishers' => [], 'categories' => []];
    $saved_count = 0;
    $stale_images = [];
    $codes = [];
    $book_ids = [];

    global $pdo;
    $in_tx = false;
    try {
        $pdo->beginTransaction();
        $in_tx = true;

        foreach ($items as $item) {
            $meta = $item['meta'] ?? [];
            $images = $item['images'] ?? [];
            if (!is_array($meta)) continue;

            $nk_code = trim((string)($meta['sourceProductCode'] ?? ''));
            nk_log_meta_keys_once($meta);
            $nk_image_names = nk_image_basenames($meta, $images);
            $title = trim(html_entity_decode((string)($meta['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($title === '') continue;
            if (mb_strlen($title, 'UTF-8') > 195) {
                $title = mb_substr($title, 0, 195, 'UTF-8');
            }

            $author_id    = nk_resolve_entity('authors', $meta['author'] ?? '', $entity_cache);
            $publisher_id = nk_resolve_entity('publishers', $meta['publisher'] ?? '', $entity_cache);

            // Uygulama kategori adı yerine NadirKitap kategori numarası gönderebilir: önce ad aranır,
            // yalnızca numara varsa numaranın eşleştiği kategori kullanılır (yönetici yeniden adlandırsa/birleştirse de)
            $cat_candidates = [trim((string)($meta['category2'] ?? '')), trim((string)($meta['category1'] ?? ''))];
            if (!empty($meta['categoryFullPath'])) {
                $parts = explode('>', (string)$meta['categoryFullPath']);
                $cat_candidates[] = trim((string)end($parts));
            }
            $cat_label = '';
            $cat_code = '';
            foreach ($cat_candidates as $cand) {
                $cand = trim(html_entity_decode($cand, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($cand === '') continue;
                if (is_numeric_category_name($cand)) {
                    $cat_code = $cat_code ?: $cand;
                } elseif ($cat_label === '') {
                    $cat_label = $cand;
                }
            }
            $category_id = null;
            if ($cat_label !== '') {
                // Ad geldiyse ad kullanılır. Numara-kategori eşleşmesi burada kaydedilmez: numara (category1) ile ad
                // (category2) farklı seviyelerden gelebiliyor; eşleştirmek o numaralı tüm kitapları yanlış kategoriye taşıyordu.
                $category_id = nk_resolve_entity('categories', $cat_label, $entity_cache);
            } elseif ($cat_code !== '') {
                // Önce NadirKitap kategori tablosu (_nk_categories.php): adı ve üst kategorisiyle oluşturulur
                $category_id = nk_category_ensure($cat_code);
                if (!$category_id) {
                    // Uygulama yalnızca numara gönderdi: adı kitabın NadirKitap sayfasından bul (numara başına bir kez)
                    $resolved = nk_resolve_category_name($cat_code, $meta['sourceUrl'] ?? '');
                    $category_id = nk_resolve_entity('categories', $resolved !== '' ? $resolved : $cat_code, $entity_cache);
                    nk_category_map_set($cat_code, $category_id);
                }
            } else {
                $category_id = nk_resolve_entity('categories', '', $entity_cache);
            }

            $price = nk_parse_price($meta['price'] ?? '0');
            $stock = max(1, (int)($meta['stockCount'] ?? 1));
            $pages = !empty($meta['pageCount']) && (int)$meta['pageCount'] > 0 ? (int)$meta['pageCount'] : null;
            $year  = !empty($meta['year']) && (int)$meta['year'] >= 1500 && (int)$meta['year'] <= ((int)date('Y') + 1) ? (int)$meta['year'] : null;

            $raw_isbn = preg_replace('/[^0-9Xx]/', '', (string)($meta['isbn'] ?? ''));
            $isbn = (strlen($raw_isbn) >= 10 && strlen($raw_isbn) <= 17) ? strtoupper($raw_isbn) : null;

            $shelf_code     = trim(html_entity_decode((string)($meta['sellerShelfCode'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
            $condition_text = trim(html_entity_decode((string)($meta['condition'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
            if ($condition_text !== null && book_is_new($condition_text)) $condition_text = BOOK_NEW_CONDITION; // "Sıfır" vb. → dükkânın Yeni Kitaplar bölümü
            $cover_type     = trim(html_entity_decode((string)($meta['cover'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
            $language       = trim(html_entity_decode((string)($meta['language'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
            if (!empty($meta['languageSecond'])) {
                $language = $language ? ($language . ' / ' . trim($meta['languageSecond'])) : trim($meta['languageSecond']);
            }
            $publish_place  = trim(html_entity_decode((string)($meta['publishPlace'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
            $source_url     = trim((string)($meta['sourceUrl'] ?? '')) ?: null;

            $w = trim((string)($meta['width'] ?? ''));
            $h = trim((string)($meta['height'] ?? ''));
            $dimensions = ($w !== '' && $h !== '') ? "{$w} x {$h} cm" : (($w !== '' || $h !== '') ? trim("{$w} {$h}") : null);

            $trans_parts = array_filter([
                trim(html_entity_decode((string)($meta['translator'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                trim(html_entity_decode((string)($meta['preparer'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            ]);
            $translator = !empty($trans_parts) ? implode(' / ', array_unique($trans_parts)) : null;

            $summary = nk_clean_description($meta['description'] ?? '');

            // Mevcut kaydı kontrol et (nadirkitap_code ile). Başka bir alt dükkanın kitabı devralınmaz;
            // yalnızca bu dükkanın veya henüz dükkana bağlanmamış eski kayıtlar güncellenir.
            $existing_book = null;
            if ($nk_code !== '') {
                if ($store_id && !$claim_unowned) {
                    $existing_book = db_fetch("SELECT id, cover_image, extra_images, shelf_code, isbn FROM books WHERE nadirkitap_code = ? AND store_id = ? ORDER BY id DESC", [$nk_code, $store_id]);
                } elseif ($store_id) {
                    $existing_book = db_fetch("SELECT id, cover_image, extra_images, shelf_code, isbn FROM books WHERE nadirkitap_code = ? AND (store_id = ? OR store_id IS NULL) ORDER BY store_id DESC, id DESC", [$nk_code, $store_id]);
                } else {
                    $existing_book = db_fetch("SELECT id, cover_image, extra_images, shelf_code, isbn FROM books WHERE nadirkitap_code = ? AND store_id IS NULL", [$nk_code]);
                }
            }

            $adopted = 0;
            $adopt_how = null;
            // Kod sitede yoksa: aynı dükkânda kodsuz (ör. Excel ile eklenmiş) eşi varsa yeni kayıt açılmaz, o kayıt devralınır
            if (!$existing_book && $store_id && $nk_code !== '') {
                $author_name = trim(html_entity_decode((string)($meta['author'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $adopted = nk_dedupe_adopt($store_id, $nk_code, (array)$nk_image_names, (string)$raw_isbn, $title, $author_name, (string)$shelf_code, $price, $adopt_how);
                if ($adopted) {
                    $existing_book = db_fetch("SELECT id, cover_image, extra_images, shelf_code, isbn FROM books WHERE id = ?", [$adopted]);
                }
            }

            // Görselleri kaydet. Sitede zaten görseli olan kitabın fotoğrafları yeniden yazılmaz
            // (yeniden aktarımda disk dolmasın; yalnızca fiyat/stok/bilgiler güncellenir).
            $keep_images = false;
            if ($existing_book) {
                $old_cover = basename((string)$existing_book['cover_image']);
                // Panelde "Görselleri yenile" denildiyse ondan önce yazılmış fotoğraflar bir kez yeniden çekilir
                $refresh_at = (int)setting('nk_image_refresh_at', '0');
                $keep_images = $old_cover !== '' && $old_cover !== 'book_placeholder.svg'
                    && (preg_match('#^https?://#i', (string)$existing_book['cover_image'])
                        || strncmp($old_cover, 'bulk_', 5) === 0
                        || (is_file(UPLOAD_DIR . '/' . $old_cover) && @filemtime(UPLOAD_DIR . '/' . $old_cover) >= $refresh_at));
            }
            // Devralınan (Excel'den gelen) kaydın kapağı ISBN aramasının genel kapağı ya da başka baskının fotoğrafı olabilir:
            // aktarımın getirdiği gerçek NadirKitap fotoğrafları yazılır (eski dosya silinmez; Depolama temizliği halleder)
            if ($adopted && strncmp(basename((string)$existing_book['cover_image']), 'nk_', 3) !== 0) {
                $keep_images = false;
            }
            $saved_images = [];
            if ($keep_images) {
                $images = []; // gelen fotoğraflar çözülmez/yazılmaz
                $saved_images = array_values(array_filter(array_merge([(string)$existing_book['cover_image']], (array)(json_decode((string)($existing_book['extra_images'] ?? ''), true) ?: []))));
                $saved_images = array_values(array_unique($saved_images));
            }
            $allowed_exts = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif'];
            if (is_array($images)) {
                foreach ($images as $idx => $img) {
                    $b64 = $img['base64'] ?? '';
                    if ($b64 === '') continue;
                    $bin = base64_decode($b64, true);
                    if ($bin === false || strlen($bin) < 64) continue;
                    $ext_raw = strtolower(trim((string)($img['extension'] ?? 'jpg')));
                    $ext = $allowed_exts[$ext_raw] ?? 'jpg';
                    $safe_code = preg_replace('/[^a-zA-Z0-9_-]/', '', $nk_code ?: uniqid('book_'));
                    // İçerik özeti dosya adında: kapak değişince adres de değişir (kapaklar 1 yıl önbelleğe alınıyor, aynı adla eski kapak görünürdü)
                    $fname = 'nk_' . ($store_id ?: 0) . '_' . $safe_code . '_' . ($idx + 1) . '_' . substr(md5($bin), 0, 8) . '.' . $ext;
                    if (@file_put_contents(UPLOAD_DIR . '/' . $fname, $bin) !== false) {
                        $saved_images[] = $fname;
                    }
                }
            }

            if (empty($saved_images)) {
                for ($i = 1; $i <= 5; $i++) {
                    if (!empty($meta['image' . $i]) && preg_match('#^https?://#i', $meta['image' . $i])) {
                        $saved_images[] = trim($meta['image' . $i]);
                    }
                }
            }

            $cover_image = !empty($saved_images) ? $saved_images[0] : null;
            $extra_images_json = count($saved_images) > 1 ? json_encode($saved_images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

            // ISBN çakışma kontrolü
            $db_isbn = $isbn;
            if ($db_isbn !== null) {
                $exclude_book_id = $existing_book ? (int)$existing_book['id'] : 0;
                $dup_isbn = db_fetch("SELECT id FROM books WHERE isbn = ? AND id != ?", [$db_isbn, $exclude_book_id]);
                if ($dup_isbn) {
                    if ($summary === '' || stripos($summary, $db_isbn) === false) {
                        $summary = trim($summary . ($summary !== '' ? "\n" : '') . "ISBN: " . $db_isbn);
                    }
                    $db_isbn = null;
                }
            }

            if ($existing_book) {
                $book_id = (int)$existing_book['id'];
                $final_cover = $cover_image ?: ($existing_book['cover_image'] ?: 'book_placeholder.svg');
                // Yeniden aktarımda yeni fotoğraflar geldiyse eskileri (aktarımın yazdığı nk_ dosyaları) commit sonrası silinir
                if ($saved_images) {
                    $old_files = array_merge([(string)$existing_book['cover_image']], (array)(json_decode((string)($existing_book['extra_images'] ?? ''), true) ?: []));
                    foreach ($old_files as $of) {
                        $of = basename((string)$of);
                        if (strpos($of, 'nk_') === 0 && !in_array($of, $saved_images, true)) $stale_images[] = $of;
                    }
                }
                $final_shelf = $shelf_code ?: ($existing_book['shelf_code'] ?? null);
                // Sitede satılan nüsha NadirKitap stoğundan düşülür (sahaf NadirKitap'tan kaldırana kadar yeniden satılmasın)
                $stock = max(0, $stock - (nk_site_sold_qty([(int)$book_id])[(int)$book_id] ?? 0));
                db_query(
                    "UPDATE books SET store_id = ?, title = ?, isbn = ?, author_id = ?, publisher_id = ?, category_id = ?, price = ?, stock = ?, pages = ?, year = ?, summary = ?, cover_image = ?, is_active = 1, shelf_code = ?, condition_text = ?, cover_type = ?, dimensions = ?, language = ?, translator = ?, publish_place = ?, extra_images = ?, source_url = ? WHERE id = ?",
                    [$store_id, $title, $db_isbn, $author_id, $publisher_id, $category_id, $price, $stock, $pages, $year, $summary, $final_cover, $final_shelf, $condition_text, $cover_type, $dimensions, $language, $translator, $publish_place, $extra_images_json, $source_url, $book_id]
                );
            } else {
                $final_cover = $cover_image ?: 'book_placeholder.svg';
                db_query(
                    "INSERT INTO books (store_id, title, original_title, isbn, author_id, publisher_id, category_id, price, old_price, stock, pages, year, summary, cover_image, is_active, nadirkitap_code, shelf_code, condition_text, cover_type, dimensions, language, translator, publish_place, extra_images, source_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$store_id, $title, '', $db_isbn, $author_id, $publisher_id, $category_id, $price, $stock, $pages, $year, $summary, $final_cover, $nk_code ?: null, $shelf_code, $condition_text, $cover_type, $dimensions, $language, $translator, $publish_place, $extra_images_json, $source_url]
                );
                $book_id = (int)db_last_id();

                // Yeni kitaplar vitrinlere elle eklenmez: ana sayfa vitrinleri kurallarla kendiliğinden dolar (_showcases.php)
            }

            // NadirKitap'taki görsel dosya adları (Toplu Görsel Yükleme eşleştirmesi için); görseller atlansa da kaydedilir
            if ($book_id > 0 && $nk_image_names) {
                db_query("UPDATE books SET nk_image_names = ? WHERE id = ?", [json_encode($nk_image_names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $book_id]);
            }

            book_refresh_slug($book_id); // okunabilir adres (ad değiştiyse eskisi 301 ile yönlenir)
            book_touch($book_id); // site haritası lastmod
            $saved_count++;
            if ($nk_code !== '') $codes[] = $nk_code;
            $book_ids[] = $book_id;
        }

        $pdo->commit();
        $in_tx = false;
        // Artık hiçbir kitapta kullanılmayan eski fotoğraflar diskten silinir (disk dolmasın)
        foreach (array_unique($stale_images) as $of) {
            $still = db_fetch("SELECT id FROM books WHERE cover_image = ? OR extra_images LIKE ? LIMIT 1", [$of, '%"' . $of . '"%']);
            if (!$still) @unlink(UPLOAD_DIR . '/' . $of);
        }
    } catch (Throwable $e) {
        if ($in_tx) {
            @$pdo->rollBack();
        }
        error_log('[Yeniceri nkapp] Batch kaydetme hatasi: ' . $e->getMessage());
        throw $e;
    }

    return ['saved' => $saved_count, 'codes' => $codes, 'book_ids' => $book_ids];
}

/**
 * NadirKitap fotoğrafını sunucudan indirir. Yalnızca https ve *.nadirkitap.com; kullanıcı/port içeren adres reddedilir,
 * yönlendirme izlenmez, en çok 8 MB ve 15 sn. Yalnızca JPEG/PNG/WebP kabul edilir.
 * Dönüş: görsel baytları; olmazsa null ve $err içinde Türkçe sebep.
 */
function nk_photo_fetch(string $url, ?string &$err = null): ?string {
    $r = nk_photo_fetch_many([$url]);
    $err = $r[0][1];
    return $r[0][0];
}

/** Adres denetimi: yalnızca https ve *.nadirkitap.com, kullanıcı/port yok. Uygunsa '' döner, değilse Türkçe sebep. */
function nk_photo_url_error(string $url): string {
    $p = parse_url($url);
    $host = strtolower((string)($p['host'] ?? ''));
    if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https' || !preg_match('/^([a-z0-9-]+\.)*nadirkitap\.com$/', $host)
        || isset($p['user']) || isset($p['pass']) || isset($p['port'])) {
        return 'geçersiz fotoğraf adresi';
    }
    return function_exists('curl_init') ? '' : 'sunucuda curl yok';
}

/**
 * Birden çok fotoğrafı AYNI ANDA indirir (en çok $parallel bağlantı). Kurallar nk_photo_fetch ile aynı: yönlendirme
 * izlenmez, en çok 8 MB ve 15 sn, yalnızca JPEG/PNG/WebP. Dönüş: aynı sırayla [baytlar|null, hata|null].
 */
function nk_photo_fetch_many(array $urls, int $parallel = 6, ?float $deadline = null): array {
    $max = 8 * 1024 * 1024;
    $res = [];
    $queue = [];
    foreach (array_values($urls) as $i => $url) {
        $url = trim((string)$url);
        $e = nk_photo_url_error($url);
        if ($e !== '') { $res[$i] = [null, $e]; continue; }
        $res[$i] = null;
        $queue[] = [$i, $url];
    }
    if ($queue) {
        $mh = curl_multi_init();
        $live = [];
        $bufs = [];
        $big = [];
        $add = function () use (&$queue, &$live, &$bufs, &$big, &$res, $mh, $max, $deadline) {
            [$i, $url] = array_shift($queue);
            $left = $deadline === null ? 15 : (int)ceil($deadline - microtime(true));
            if ($left < 1) { $res[$i] = [null, 'Süre doldu: fotoğraf alınamadı.']; return; }
            $bufs[$i] = '';
            $big[$i] = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => min(8, $left),
                CURLOPT_TIMEOUT => min(15, $left),
                CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/*,*/*;q=0.8'],
                CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$bufs, &$big, $i, $max) {
                    if (strlen($bufs[$i]) + strlen($d) > $max) { $big[$i] = true; return 0; }
                    $bufs[$i] .= $d;
                    return strlen($d);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $live[(int)$ch] = [$i, $ch];
        };
        do {
            while ($queue && count($live) < $parallel) $add(); // süre dolduysa kuyruk boşalır, döngü takılmaz
            curl_multi_exec($mh, $running);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [$i] = $live[(int)$ch];
                unset($live[(int)$ch]);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $cerr = $info['result'] !== CURLE_OK ? curl_error($ch) : '';
                if ($cerr === '' && $info['result'] !== CURLE_OK) $cerr = curl_strerror($info['result']);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                $buf = $bufs[$i];
                unset($bufs[$i]);
                if ($big[$i]) $res[$i] = [null, 'fotoğraf 8 MB sınırını aşıyor'];
                elseif ($code === 0) $res[$i] = [null, 'fotoğraf sunucusuna bağlanılamadı' . ($cerr !== '' ? ' (' . substr($cerr, 0, 80) . ')' : '')];
                elseif ($code !== 200) $res[$i] = [null, 'fotoğraf indirilemedi (HTTP ' . $code . ')'];
                elseif ($cerr !== '') $res[$i] = [null, 'fotoğraf eksik indirildi (' . substr($cerr, 0, 80) . ')'];
                else {
                    $inf = strlen($buf) >= 64 ? @getimagesizefromstring($buf) : false;
                    $res[$i] = (!$inf || !in_array($inf[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true))
                        ? [null, 'indirilen dosya JPEG/PNG/WebP görsel değil'] : [$buf, null];
                }
            }
            if ($running || $live) curl_multi_select($mh, 0.5);
        } while ($running || $live || $queue);
        curl_multi_close($mh);
    }
    ksort($res);
    return $res;
}

/** Geçici klasörü içindekilerle siler (yalnızca nk_photo_clean'in açtığı düz klasör) */
function nk_photo_rmdir(string $dir): void {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (is_file($f) || is_link($f)) @unlink($f);
    }
    @rmdir($dir);
}

/**
 * Fotoğraftaki NadirKitap filigranını sunucu temizleyicisiyle (admin/watermark_lib.php wm_clean) temizler.
 * Geçici klasörde (sys_get_temp_dir altında, işten sonra silinir) çalışır; veritabanına ve yükleme klasörüne dokunmaz.
 * Dönüş: 'ready' ise temiz JPEG baytları, 'skipped' (filigran bulunamadı) ise ORİJİNAL baytlar; hata → null ($err Türkçe).
 * $report: temizleyicinin raporu (status, kind ...).
 */
function nk_photo_clean(string $bytes, ?string &$err = null, ?array &$report = null): ?string {
    $err = null;
    $report = null;
    $info = strlen($bytes) >= 64 ? @getimagesizefromstring($bytes) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        $err = 'JPEG/PNG/WebP görsel değil';
        return null;
    }
    // Yalnızca işlevler ve bir sabit tanımlar (yan etkisi yok); wm_clean veritabanı kullanmaz
    require_once __DIR__ . '/admin/watermark_lib.php';
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/nkclean-' . bin2hex(random_bytes(8));
    if (!@mkdir($dir, 0700)) {
        $err = 'geçici klasör oluşturulamadı';
        return null;
    }
    try {
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2]];
        $in = $dir . '/source.' . $ext;
        $out = $dir . '/clean.jpg';
        if (@file_put_contents($in, $bytes) !== strlen($bytes)) {
            $err = 'geçici dosya yazılamadı';
            return null;
        }
        $report = wm_clean($in, $out);
        if (($report['status'] ?? '') === 'ready') {
            $clean = @file_get_contents($out);
            if (!is_string($clean) || $clean === '') {
                $err = 'temizlenmiş fotoğraf okunamadı';
                return null;
            }
            return $clean;
        }
        return $bytes; // 'skipped': filigran bulunamadı, fotoğraf olduğu gibi kullanılır
    } catch (Throwable $e) {
        $err = 'filigran temizlenemedi: ' . $e->getMessage();
        return null;
    } finally {
        nk_photo_rmdir($dir);
    }
}

/**
 * Yer imi aktarımı: fotoğraf adreslerini (en çok 5) indirip temizler ve nk_save_items'ın beklediği images biçimine çevirir:
 * [['base64' => ..., 'extension' => 'jpg'|'png'|'webp'], ...]. İndirilemeyen ya da temizlenemeyen fotoğraf ATLANIR
 * (filigranlı fotoğraf sitede gösterilmez). $deadline (microtime(true) cinsinden) geçince kalan fotoğraflar denenmez.
 * $stats: fetched (indirilen), cleaned (filigranı temizlenen), skipped (filigran bulunmayan, olduğu gibi kullanılan),
 * failed (indirme/temizleme hatası ya da süre), errors (Türkçe sebepler).
 */
function nk_photos_to_images(array $urls, float $deadline, array &$stats): array {
    $all = nk_photos_to_images_many([$urls], $deadline);
    foreach (['fetched', 'cleaned', 'skipped', 'failed'] as $k) {
        $stats[$k] = (int)($stats[$k] ?? 0) + $all[0]['stats'][$k];
    }
    $stats['errors'] = array_merge(is_array($stats['errors'] ?? null) ? $stats['errors'] : [], $all[0]['stats']['errors']);
    return $all[0]['images'];
}

/**
 * Birden çok kitabın fotoğrafları birlikte: hepsi aynı anda indirilir, filigranları TEK temizleyici çalıştırmasıyla
 * temizlenir (yer imi aktarımında 5 kitap × 5 fotoğraf eskiden 25 ayrı Java başlatıyordu). $lists: kitap başına adres
 * listesi (kitap başına en çok 5, tekrarlar tek sayılır). Dönüş: aynı sırayla ['images' => [...], 'stats' => [...]].
 */
function nk_photos_to_images_many(array $lists, float $deadline): array {
    $out = [];
    $flat = [];   // [kitap sırası, fotoğraf sırası, adres]
    foreach (array_values($lists) as $b => $urls) {
        $out[$b] = ['images' => [], 'stats' => ['fetched' => 0, 'cleaned' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []]];
        $list = [];
        foreach ((array)$urls as $u) {
            if (!is_string($u)) continue;
            $u = trim($u);
            if ($u === '' || in_array($u, $list, true)) continue;
            $list[] = $u;
            if (count($list) >= 5) break;
        }
        if ($list && microtime(true) >= $deadline) {
            $out[$b]['stats']['failed'] = count($list);
            $out[$b]['stats']['errors'][] = 'Süre doldu: ' . count($list) . ' fotoğraf alınamadı.';
            continue;
        }
        foreach ($list as $n => $u) $flat[] = [$b, $n + 1, $u];
    }
    if (!$flat) return $out;
    $fetched = nk_photo_fetch_many(array_column($flat, 2), 6, $deadline);
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/nkclean-' . bin2hex(random_bytes(8));
    $pairs = [];
    $pmap = [];   // temizlenecek: $pairs sırası → $flat sırası
    if (!@mkdir($dir, 0700)) $dir = null;
    foreach ($flat as $k => [$b, $n]) {
        [$buf, $err] = $fetched[$k];
        if ($buf === null) { $out[$b]['stats']['failed']++; $out[$b]['stats']['errors'][] = "Fotoğraf {$n}: {$err}"; continue; }
        $out[$b]['stats']['fetched']++;
        $info = @getimagesizefromstring($buf);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? 'jpg';
        if ($dir === null || @file_put_contents($dir . "/s{$k}.{$ext}", $buf) !== strlen($buf)) {
            $out[$b]['stats']['failed']++;
            $out[$b]['stats']['errors'][] = "Fotoğraf {$n}: " . ($dir === null ? 'geçici klasör oluşturulamadı' : 'geçici dosya yazılamadı');
            continue;
        }
        unset($fetched[$k], $buf); // bellek: ham bayt yalnızca geçici dosyada tutulur
        $pmap[count($pairs)] = $k;
        $pairs[] = [$dir . "/s{$k}.{$ext}", $dir . "/c{$k}.jpg"];
    }
    $reports = [];
    if ($pairs) {
        require_once __DIR__ . '/admin/watermark_lib.php';
        // Süre: kalan süre içinde (en az 20 sn), görsel başına cömert pay
        $budget = max(5, min($deadline - microtime(true) + 10, 15 + 2.0 * count($pairs)));
        try {
            $reports = wm_clean_many($pairs, $budget);
        } catch (Throwable $e) {
            $reports = array_fill(0, count($pairs), ['error' => $e->getMessage()]);
        }
    }
    $done = [];
    foreach ($pmap as $pi => $k) {
        [$b, $n] = $flat[$k];
        $r = $reports[$pi] ?? ['error' => 'Temizleyiciden yanıt alınamadı.'];
        if (isset($r['error'])) {
            $out[$b]['stats']['failed']++;
            $out[$b]['stats']['errors'][] = "Fotoğraf {$n}: filigran temizlenemedi: {$r['error']}";
            continue;
        }
        if (($r['report']['status'] ?? '') === 'ready') {
            $clean = @file_get_contents($pairs[$pi][1]);
            if (!is_string($clean) || $clean === '') {
                $out[$b]['stats']['failed']++;
                $out[$b]['stats']['errors'][] = "Fotoğraf {$n}: temizlenmiş fotoğraf okunamadı";
                continue;
            }
            $out[$b]['stats']['cleaned']++;
            $done[$k] = ['base64' => base64_encode($clean), 'extension' => 'jpg'];
        } else {
            $orig = @file_get_contents($pairs[$pi][0]);
            if (!is_string($orig) || $orig === '') {
                $out[$b]['stats']['failed']++;
                $out[$b]['stats']['errors'][] = "Fotoğraf {$n}: geçici dosya okunamadı";
                continue;
            }
            $out[$b]['stats']['skipped']++;
            $t = @getimagesizefromstring($orig);
            $done[$k] = ['base64' => base64_encode($orig), 'extension' => [IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$t[2] ?? 0] ?? 'jpg'];
            unset($orig);
        }
    }
    if ($dir !== null) nk_photo_rmdir($dir);
    // Kitap içinde fotoğraf sırası korunur
    foreach ($flat as $k => [$b]) {
        if (isset($done[$k])) $out[$b]['images'][] = $done[$k];
    }
    return $out;
}
