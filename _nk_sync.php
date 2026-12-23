<?php
/**
 * NADİRKİTAP OTOMATİK SENKRONİZASYON VE SATILAN KİTAPLARI DÜŞÜRME MOTORU (_nk_sync.php)
 * 
 * Bu motor:
 * 1. Sahafın NadirKitap mağazasındaki aktif kitapları tarar.
 * 2. NadirKitap'ta artık bulunmayan (satılmış veya silinmiş) kitapları otomatik olarak
 *    Kitapların Efendisi'ndeki sahaf sayfasından düşürür (stok = 0, is_active = 0 yapar ve vitrinden kaldırır).
 * 3. NadirKitap'a yeni eklenen kitapları sahafın dükkânına kaydeder.
 * 4. Fiyatı değişen mevcut kitapları güncel tutar.
 */
if (!defined('SITE_URL')) exit;

// Veritabanı sütun kontrolü (stores tablosuna son senkronizasyon zamanı ve sonucu ekle)
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $existing_store_cols = array_column($pdo->query("PRAGMA table_info(stores)")->fetchAll(), 'name');
    if (!in_array('last_sync_at', $existing_store_cols, true)) {
        $pdo->exec("ALTER TABLE stores ADD COLUMN last_sync_at TEXT DEFAULT NULL;");
    }
    if (!in_array('last_sync_result', $existing_store_cols, true)) {
        $pdo->exec("ALTER TABLE stores ADD COLUMN last_sync_result TEXT DEFAULT NULL;");
    }
} else {
    $existing_store_cols = array_column($pdo->query("SHOW COLUMNS FROM stores")->fetchAll(), 'Field');
    if (!in_array('last_sync_at', $existing_store_cols, true)) {
        $pdo->exec("ALTER TABLE stores ADD COLUMN last_sync_at DATETIME NULL;");
    }
    if (!in_array('last_sync_result', $existing_store_cols, true)) {
        $pdo->exec("ALTER TABLE stores ADD COLUMN last_sync_result TEXT NULL;");
    }
}

/**
 * NadirKitap sayfalarını gerçek tarayıcı başlıklarıyla cURL üzerinden çeker.
 */
function nk_sync_curl_get($url, $cookie_file = null) {
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create([
            'http' => [
                'header'  => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36\r\nAccept: text/html\r\n",
                'timeout' => 20
            ]
        ]);
        $html = @file_get_contents($url, false, $ctx);
        return [
            'ok'    => ($html !== false && strlen($html) > 0),
            'code'  => $html !== false ? 200 : 0,
            'html'  => (string)$html,
            'error' => $html === false ? 'file_get_contents basarisiz' : ''
        ];
    }

    $ch = curl_init();
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
        'Accept-Language: tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
        'Referer: https://www.nadirkitap.com/',
        'Sec-Ch-Ua: "Chromium";v="124", "Google Chrome";v="124", "Not-A.Brand";v="99"',
        'Sec-Ch-Ua-Mobile: ?0',
        'Sec-Ch-Ua-Platform: "Windows"',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: same-origin',
        'Sec-Fetch-User: ?1',
        'Upgrade-Insecure-Requests: 1'
    ];

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_ENCODING       => '' // Otomatik gzip/deflate çözümü
    ]);

    if ($cookie_file) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie_file);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie_file);
    }

    $html = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'ok'    => ($http_code === 200 && $html !== false),
        'code'  => (int)$http_code,
        'html'  => (string)$html,
        'error' => $error
    ];
}

/**
 * NadirKitap mağaza HTML sayfasından aktif kitap kodlarını ve temel ürün bilgilerini ayıklar.
 */
function nk_sync_parse_items_from_html($html) {
    $products = [];

    // Cloudflare doğrulamasına takıldıysa bildir
    if (stripos($html, 'Just a moment...') !== false || stripos($html, 'window._cf_chl_opt') !== false) {
        return [
            'is_cloudflare' => true,
            'items'         => []
        ];
    }

    // 1. Ürün kartlarını veya doğrudan kitap bağlantılarını tespit et
    // NadirKitap link deseni: href="...-kitap12345678.html" veya href="...-urun12345678.html"
    if (preg_match_all('#href=["\'](https?://www\.nadirkitap\.com)?/([^"\']*-(?:kitap|urun)(\d+)\.html)["\']#i', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $code = trim($m[3]);
            $path = trim($m[2]);
            $full_url = 'https://www.nadirkitap.com/' . $path;

            if (!isset($products[$code])) {
                $products[$code] = [
                    'code'   => $code,
                    'url'    => $full_url,
                    'title'  => '',
                    'price'  => 0.0,
                    'image'  => null
                ];
            }
        }
    }

    // 2. Ürün başlıklarını ve fiyatlarını kart bloklarından zenginleştir
    // NadirKitap kartları: <div class="urun-kutu ..."> veya <li class="product ...">
    if (preg_match_all('#<(?:div|li)[^>]*class=["\'][^"\']*(?:urun-kutu|product|urun)[^"\']*["\'][^>]*>(.*?)</(?:div|li)>#is', $html, $card_matches)) {
        foreach ($card_matches[1] as $card_html) {
            if (preg_match('#-(?:kitap|urun)(\d+)\.html#i', $card_html, $cm)) {
                $code = trim($cm[1]);
                if (isset($products[$code])) {
                    // Başlık ayıkla
                    if (preg_match('#<h\d[^>]*>(?:<a[^>]*>)?(.*?)(?:</a>)?</h\d>#is', $card_html, $tm)) {
                        $products[$code]['title'] = trim(html_entity_decode(strip_tags($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    } elseif (preg_match('#title=["\']([^"\']+)["\']#i', $card_html, $tm)) {
                        $products[$code]['title'] = trim(html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    }

                    // Fiyat ayıkla: 25,00 TL / 150.00 TL / 1.250,00 TL
                    if (preg_match('#(\d[\d\.,]*)\s*(?:TL|₺)#iu', $card_html, $pm)) {
                        $products[$code]['price'] = nk_sync_parse_price($pm[1]);
                    }

                    // Görsel ayıkla
                    if (preg_match('#(?:data-src|src)=["\']([^"\']*(?:nk_|kitap)[^"\']*\.(?:jpg|jpeg|png|webp))["\']#i', $card_html, $im)) {
                        $products[$code]['image'] = trim($im[1]);
                    }
                }
            }
        }
    }

    return [
        'is_cloudflare' => false,
        'items'         => $products
    ];
}

/**
 * Bir alt dükkanda (sahaf), verilen aktif NadirKitap kodları DIŞINDA kalan kitapları tespit edip
 * alt dükkandan otomatik olarak düşürür (is_active = 0, stock = 0).
 * 
 * @param int $store_id Alt dükkan ID
 * @param array $active_nk_codes NadirKitap'ta şu anda vitrinde bulunan aktif ürün kodları
 * @return array Düşürülen (satılan) kitapların listesi
 */
function nk_drop_sold_books($store_id, array $active_nk_codes) {
    global $pdo;
    $store_id = (int)$store_id;
    if ($store_id <= 0) return [];

    // Alt dükkanda şu an aktif olan ve NadirKitap koduna sahip tüm kitapları çek
    $my_books = db_fetch_all(
        "SELECT id, title, nadirkitap_code, price FROM books WHERE store_id = ? AND is_active = 1 AND nadirkitap_code IS NOT NULL AND nadirkitap_code != ''",
        [$store_id]
    );

    if (empty($my_books)) {
        return [];
    }

    $active_map = array_fill_keys(array_map('strval', $active_nk_codes), true);
    $dropped = [];

    foreach ($my_books as $b) {
        $code = trim((string)$b['nadirkitap_code']);
        // Eğer kitap NadirKitap'ın aktif vitrininde artık YOKSA -> Satılmıştır!
        if (!isset($active_map[$code])) {
            $bid = (int)$b['id'];
            db_query("UPDATE books SET is_active = 0, stock = 0 WHERE id = ?", [$bid]);
            // Vitrinlerden (showcases) de temizle ki anasayfada görünmesin
            db_query("DELETE FROM book_showcase WHERE book_id = ?", [$bid]);

            $dropped[] = [
                'id'    => $bid,
                'title' => $b['title'],
                'code'  => $code,
                'price' => (float)$b['price']
            ];
        }
    }

    return $dropped;
}

/**
 * Belirli bir sahaf (alt dükkân) için tam senkronizasyon çalıştırır:
 * 1. NadirKitap sayfalarını tarar.
 * 2. Satılan kitapları Yeniçeri'den anında düşürür.
 * 3. Yeni kitapları alt dükkâna ekler.
 * 
 * @param int $store_id Alt dükkan ID
 * @param int $max_pages Taranacak azami sayfa sayısı (varsayılan: 5 sayfa ~ 125-250 kitap)
 * @return array Senkronizasyon sonuç raporu
 */
function nk_sync_store($store_id, $max_pages = 5) {
    global $pdo;
    $store_id = (int)$store_id;
    $store = db_fetch("SELECT * FROM stores WHERE id = ?", [$store_id]);

    if (!$store) {
        return ['success' => false, 'message' => 'Alt dükkân bulunamadı.'];
    }

    $store_name = $store['name'];
    $nk_code    = trim((string)$store['nadirkitap_code']);
    $nk_url     = trim((string)$store['nadirkitap_url']);

    if ($nk_code === '' && $nk_url === '') {
        return [
            'success' => false,
            'message' => "{$store_name} için tanımlı bir NadirKitap mağaza bağlantısı veya kodu bulunamadı."
        ];
    }

    // Başlangıç URL'si oluştur
    $base_target_url = '';
    if ($nk_url !== '' && stripos($nk_url, 'http') === 0) {
        $base_target_url = $nk_url;
    } elseif ($nk_code !== '') {
        $base_target_url = "https://www.nadirkitap.com/kitapara.php?satici={$nk_code}";
    }

    $cookie_file = sys_get_temp_dir() . '/nk_cookie_store_' . $store_id . '.txt';
    $all_active_items = [];
    $pages_scanned = 0;
    $hit_cloudflare = false;
    $complete = false;      // mağazanın son sayfasına kadar okundu mu? (satılan düşürme yalnızca o zaman güvenli)
    $fetch_error = '';
    $started = microtime(true);
    $time_budget = 45; // saniye: web isteği sunucu/Render zaman aşımına (502) takılmasın
    @set_time_limit(120);

    // Sayfaları gez
    for ($page = 1; $page <= $max_pages; $page++) {
        if ($page > 1 && microtime(true) - $started > $time_budget) {
            break; // süre doldu: tarama yarım kalır, satılan düşürme yapılmaz
        }
        $page_url = $base_target_url;
        if ($page > 1) {
            $sep = (strpos($page_url, '?') !== false) ? '&' : '?';
            $page_url .= "{$sep}sayfa={$page}";
        }

        $res = nk_sync_curl_get($page_url, $cookie_file);
        if (!$res['ok']) {
            $fetch_error = 'NadirKitap sayfası açılamadı (HTTP ' . (int)$res['code'] . ($res['error'] ? ', ' . $res['error'] : '') . ')';
            break;
        }

        $parsed = nk_sync_parse_items_from_html($res['html']);
        if ($parsed['is_cloudflare']) {
            $hit_cloudflare = true;
            break;
        }

        if (empty($parsed['items'])) {
            // Boş sayfa: ilk sayfa değilse mağazanın sonuna gelindi demektir
            if ($page > 1) {
                $complete = true;
            } else {
                $fetch_error = 'NadirKitap mağaza sayfasında kitap bulunamadı (sayfa yapısı değişmiş olabilir)';
            }
            break;
        }

        $new_on_page = 0;
        $pages_scanned++;
        foreach ($parsed['items'] as $c => $it) {
            if (!isset($all_active_items[$c])) {
                $all_active_items[$c] = $it;
                $new_on_page++;
            }
        }
        if ($new_on_page === 0) {
            // Aynı liste tekrar döndü: sayfalama çalışmıyor olabilir, sonraki sayfalar hiç okunmamış olabilir.
            // Tamamlandı sayılmaz; aksi hâlde ilk sayfa dışındaki tüm kitaplar "satıldı" diye düşerdi.
            break;
        }

        // İstekler arası nazik bekleme (rate limit)
        usleep(300000); // 0.3 saniye
    }

    // Hiç sayfa okunamadıysa "başarılı" deme: gerçek sebebi kaydet ve göster
    if (!$hit_cloudflare && empty($all_active_items)) {
        $why = $fetch_error ?: 'NadirKitap\'tan kitap listesi alınamadı';
        db_query("UPDATE stores SET last_sync_at = ?, last_sync_result = ? WHERE id = ?", [date('Y-m-d H:i:s'), 'Hata: ' . $why, $store_id]);
        return ['success' => false, 'message' => 'Senkronizasyon yapılamadı: ' . $why . '. Hiçbir kitap değiştirilmedi.', 'store_name' => $store_name];
    }

    // Cloudflare engeli durumunda bilgilendir
    if ($hit_cloudflare && empty($all_active_items)) {
        $msg = "NadirKitap güvenlik duvarı (Cloudflare) web sunucusunun doğrudan taramasını durdurdu. Masaüstü aktarım uygulaması (kitapaktar) üzerinden oturumlu aktarımı tercih edebilirsiniz.";
        db_query("UPDATE stores SET last_sync_at = ?, last_sync_result = ? WHERE id = ?", [
            date('Y-m-d H:i:s'),
            'Hata: Cloudflare bot engeli',
            $store_id
        ]);
        return [
            'success'        => false,
            'is_cloudflare'  => true,
            'message'        => $msg,
            'store_name'     => $store_name
        ];
    }

    // 1. SATILAN KİTAPLARI DÜŞÜR (Eğer NadirKitap'tan en az bir aktif ürün alındıysa güvenle silme yap)
    $active_codes = array_keys($all_active_items);
    $dropped_books = [];
    // Yalnızca mağazanın tamamı okunduysa düşür; aksi hâlde okunmayan sayfalardaki kitaplar "satıldı" sanılırdı
    if (!empty($active_codes) && $complete) {
        $dropped_books = nk_drop_sold_books($store_id, $active_codes);
    }

    // 2. YENİ EKLENEN VEYA TEKRAR AKTİF OLAN KİTAPLARI GÜNCELLE
    $new_added = 0;
    $reactivated = 0;
    $price_updated = 0;

    foreach ($all_active_items as $code => $item) {
        $existing = db_fetch("SELECT id, is_active, price FROM books WHERE nadirkitap_code = ? AND store_id = ?", [$code, $store_id]);
        if ($existing) {
            if ((int)$existing['is_active'] === 0 && !nk_site_sold_qty([(int)$existing['id']])) {
                // Önceden pasif edilmiş ama şimdi Nadir'de tekrar vitrindeyse aktifleştir (sitede yeni satılmadıysa)
                db_query("UPDATE books SET is_active = 1, stock = 1 WHERE id = ?", [$existing['id']]);
                $reactivated++;
            }
            // NadirKitap'ta fiyatı değiştiyse güncelle
            if ($item['price'] > 0 && abs((float)$existing['price'] - $item['price']) >= 0.01) {
                db_query("UPDATE books SET price = ? WHERE id = ?", [$item['price'], $existing['id']]);
                $price_updated++;
            }
        } else {
            // Tamamen yeni bir kitap: liste sayfasında yazar/kategori bilgisi yok. Yanlış bilgiyle satışa
            // açılmasın diye PASİF eklenir; aktarım uygulamasıyla gelince tam bilgileriyle satışa açılır.
            $title = trim($item['title'] ?: "NadirKitap #{$code}");
            $price = $item['price'] > 0 ? $item['price'] : 50.00;
            $cover = $item['image'] ?: 'book_placeholder.svg';

            try {
                $author_id    = nk_sync_placeholder_id('authors', 'Kolektif / Belirtilmemiş');
                $publisher_id = nk_sync_placeholder_id('publishers', 'Belirtilmemiş');
                $category_id  = nk_sync_placeholder_id('categories', 'Genel / Sahaf');

                db_query(
                    "INSERT INTO books (store_id, title, author_id, publisher_id, category_id, price, stock, cover_image, is_active, nadirkitap_code, source_url) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 0, ?, ?)",
                    [$store_id, $title, $author_id, $publisher_id, $category_id, $price, $cover, $code, $item['url']]
                );
                $book_id = (int)db_last_id();
                book_refresh_slug($book_id); // okunabilir adres
                book_touch($book_id); // site haritası lastmod
                $new_added++;
            } catch (Throwable $e) {
                error_log('[Yeniceri nk_sync] Kitap eklenemedi (' . $code . '): ' . $e->getMessage());
            }
        }
    }

    $drop_cnt = count($dropped_books);
    $result_text = "Başarılı. Nadir'de Satılan Düşürülen: {$drop_cnt}, Yeni (pasif) Eklenen: {$new_added}, Yeniden Aktif: {$reactivated}, Fiyatı Güncellenen: {$price_updated}, Taranan Sayfa: {$pages_scanned}" . ($complete ? '' : ' (mağazanın tamamı okunamadı, düşürme yapılmadı)');

    db_query("UPDATE stores SET last_sync_at = ?, last_sync_result = ? WHERE id = ?", [
        date('Y-m-d H:i:s'),
        $result_text,
        $store_id
    ]);

    log_action('NadirKitap Senkronizasyonu', 'Stores', $store_id, "{$store_name}: {$result_text}");

    // Bildirim kutusu HTML göstermez: düz metin
    $msg = "Senkronizasyon tamamlandı ({$pages_scanned} sayfa, NadirKitap'ta " . count($all_active_items) . " kitap). ";
    $msg .= $complete ? "Satılmış {$drop_cnt} kitap dükkândan düşürüldü." : "Mağazanın tamamı okunamadığı için satılan kitap düşürme yapılmadı.";
    if ($new_added > 0) {
        $msg .= " Sitede olmayan {$new_added} kitap pasif olarak eklendi; aktarım uygulamasıyla aktarınca satışa açılır.";
    }
    if ($reactivated > 0) {
        $msg .= " {$reactivated} kitap yeniden satışa açıldı.";
    }
    if ($price_updated > 0) {
        $msg .= " {$price_updated} kitabın fiyatı güncellendi.";
    }

    return [
        'success'            => true,
        'store_name'         => $store_name,
        'scanned_pages'      => $pages_scanned,
        'active_on_nadir'    => count($all_active_items),
        'sold_dropped_count' => $drop_cnt,
        'sold_dropped_items' => $dropped_books,
        'new_added_count'    => $new_added,
        'reactivated_count'  => $reactivated,
        'message'            => $msg
    ];
}

/** Türkçe/İngilizce yazılmış fiyatı sayıya çevirir: "1.250,00" -> 1250.00, "150.00" -> 150.00, "1.250" -> 1250.00 */
function nk_sync_parse_price($raw) {
    $s = trim((string)$raw, " .,");
    if (strpos($s, ',') !== false) {
        // Virgül varsa ondalık ayırıcıdır, noktalar binlik ayırıcıdır
        $s = str_replace(',', '.', str_replace('.', '', $s));
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        // Yalnızca binlik ayırıcı nokta: 1.250
        $s = str_replace('.', '', $s);
    }
    return max(0.0, round((float)$s, 2));
}

/** Yer tutucu yazar / yayınevi / kategori kaydı (yoksa oluşturur) */
function nk_sync_placeholder_id($table, $name) {
    $row = find_by_name($table, $name);
    if ($row) {
        return (int)$row['id'];
    }
    db_query("INSERT INTO {$table} (name, slug) VALUES (?, ?)", [$name, unique_slug($table, $name)]);
    return (int)db_last_id();
}

/* =====================================================================
 * TAM AKTARIMLA SATILANLARI DÜŞÜRME
 * NadirKitap sunucudan gelen taramayı Cloudflare ile engelliyor; aktarım uygulaması (kitapaktar, eski adı kitapekapp) ise sahafın kendi
 * bilgisayarındaki Chrome ile okuyor. "Daha önce aktarılmış kitapları da yeniden güncelle" açık aktarımlarda
 * uygulama mağazadaki her kitabı gönderir: hangi sayfada hangi kodların görüldüğü kaydedilir. Son 48 saatteki
 * bu aktarımlar birlikte mağazanın tamamını kapsıyorsa, hiçbirinde görünmeyen kitaplar NadirKitap'ta satılmıştır.
 * ===================================================================== */
const NK_RUN_WINDOW_HOURS = 48;
const NK_APP_LIMITS = [25, 250, 500, 1000]; // uygulamanın kitap sınırları: toplam bunlardan biriyse aktarım sınırda durmuştur

$is_sqlite_nk = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
$pdo->exec($is_sqlite_nk
    ? "CREATE TABLE IF NOT EXISTS nk_runs (run_id TEXT PRIMARY KEY, store_id INTEGER, forced INTEGER DEFAULT 0, page_spec TEXT, product_type TEXT, started_at TEXT, finished_at TEXT, total INTEGER, error TEXT)"
    : "CREATE TABLE IF NOT EXISTS nk_runs (run_id VARCHAR(80) PRIMARY KEY, store_id INT, forced TINYINT DEFAULT 0, page_spec VARCHAR(60), product_type VARCHAR(40), started_at DATETIME, finished_at DATETIME NULL, total INT NULL, error TEXT NULL) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec($is_sqlite_nk
    ? "CREATE TABLE IF NOT EXISTS nk_run_codes (run_id TEXT, page INTEGER, code TEXT)"
    : "CREATE TABLE IF NOT EXISTS nk_run_codes (run_id VARCHAR(80), page INT, code VARCHAR(40), INDEX (run_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

/** Aktarım başladı (uygulamanın /pbatch/{kod}/start isteği) */
function nk_run_start($run_id, $store_id, $forced, $page_spec, $product_type) {
    if (!$store_id) return;
    $old = date('Y-m-d H:i:s', time() - 14 * 86400);
    foreach (array_column(db_fetch_all("SELECT run_id FROM nk_runs WHERE started_at < ?", [$old]), 'run_id') as $r) {
        db_query("DELETE FROM nk_run_codes WHERE run_id = ?", [$r]);
        db_query("DELETE FROM nk_runs WHERE run_id = ?", [$r]);
    }
    db_query("INSERT INTO nk_runs (run_id, store_id, forced, page_spec, product_type, started_at) VALUES (?, ?, ?, ?, ?, ?)",
        [$run_id, (int)$store_id, $forced ? 1 : 0, mb_substr((string)$page_spec, 0, 60), mb_substr((string)$product_type, 0, 40), date('Y-m-d H:i:s')]);
}

/** Bir sayfada gönderilen ürün kodları */
function nk_run_page($run_id, $store_id, $page, array $codes) {
    if (!$run_id || !db_fetch("SELECT run_id FROM nk_runs WHERE run_id = ? AND store_id = ?", [$run_id, (int)$store_id])) return;
    db_query("DELETE FROM nk_run_codes WHERE run_id = ? AND page = ?", [$run_id, (int)$page]); // aynı sayfa tekrar gönderilirse
    foreach (array_unique(array_filter(array_map('trim', $codes))) as $c) {
        db_query("INSERT INTO nk_run_codes (run_id, page, code) VALUES (?, ?, ?)", [$run_id, (int)$page, mb_substr($c, 0, 40)]);
    }
}

function nk_run_finish($run_id, $store_id, $total, $error) {
    if (!$run_id) return;
    db_query("UPDATE nk_runs SET finished_at = ?, total = ?, error = ? WHERE run_id = ? AND store_id = ?",
        [date('Y-m-d H:i:s'), (int)$total, trim((string)$error) !== '' ? mb_substr((string)$error, 0, 500) : null, $run_id, (int)$store_id]);
}

// --- Uygulamanın (1.4.9+) taradığı her liste sayfasında gördüğü TÜM ürün kodları ---
// Ürün türü (Kitap&Dergi / Sanat&Koleksiyon) ayrı tutulur: iki tür aynı sayfa numaralarını kullanır.
$pdo->exec($is_sqlite_nk
    ? "CREATE TABLE IF NOT EXISTS nk_seen_pages (run_id TEXT, store_id INTEGER, nk_code TEXT, ptype TEXT, page INTEGER, total_pages INTEGER, n INTEGER, seen_at TEXT)"
    : "CREATE TABLE IF NOT EXISTS nk_seen_pages (run_id VARCHAR(80), store_id INT, nk_code VARCHAR(40), ptype VARCHAR(20), page INT, total_pages INT, n INT, seen_at DATETIME, INDEX (store_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec($is_sqlite_nk
    ? "CREATE TABLE IF NOT EXISTS nk_seen_codes (run_id TEXT, ptype TEXT, page INTEGER, code TEXT)"
    : "CREATE TABLE IF NOT EXISTS nk_seen_codes (run_id VARCHAR(80), ptype VARCHAR(20), page INT, code VARCHAR(40), INDEX (run_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
if ($is_sqlite_nk) {
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_nk_seen_pages_store ON nk_seen_pages(store_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_nk_seen_codes_run ON nk_seen_codes(run_id)");
}
const NK_SEEN_TYPES = ['BOOK' => 'Kitap & Dergi', 'EPHEMERA' => 'Sanat & Koleksiyon'];
const NK_SEEN_SPAN_HOURS = 12; // bir türün bütün sayfaları en fazla bu kadar saat içinde taranmış olmalı (araya satış girip sayfalar kaymasın)
const NK_SOLD_APP_VERSION = '1.4.13';                 // düğmenin geldiği uygulama sürümü (kitapaktar 1.5.0 ve sonrası da sayılır: version_compare >=)
const NK_SOLD_APP_BUTTON  = 'Satılanları Kontrol Et'; // uygulamadaki düğmenin adı

/** Uygulama taraması yokken/eksikken sahafa gösterilen adım adım yol (düz metin; bildirim kutusu HTML göstermez) */
function nk_sold_guide_text() {
    return 'Satılanları bulmak için NadirKitap mağazanızın uygulamayla taranması gerekiyor (NadirKitap sunucumuzdan taramaya izin vermiyor). '
        . '1) Aktarım uygulamasını (' . NK_SOLD_APP_VERSION . ' ya da sonrası) açın. '
        . '2) "' . NK_SOLD_APP_BUTTON . '" düğmesine basın; uygulama yalnızca NadirKitap liste sayfalarını tarar, kitap aktarmaz. '
        . '3) Tarama bitince Satıcı Paneli\'nde "Satılanları Düşür" bölümünü yenileyin: satılmış görünen kitaplar orada listelenir, onaylayınca satıştan kalkar. '
        . 'Uygulamayı kullanamıyorsanız NadirKitap\'tan indirdiğiniz güncel ürün listesiyle "Excel ile satılanları düşür" seçeneğini kullanabilirsiniz.';
}

/** Uygulamanın bir liste sayfasında gördüğü kodlar (sayfa NadirKitap'tan açıldığı anda) */
function nk_seen_record($run_id, $store_id, $ptype, $page, $total_pages, array $codes, $nk_code = '') {
    if (!$run_id || !$store_id || !isset(NK_SEEN_TYPES[$ptype]) || $page < 1) return false;
    if (!db_fetch("SELECT run_id FROM nk_runs WHERE run_id = ? AND store_id = ?", [$run_id, (int)$store_id])) return false;
    $old = date('Y-m-d H:i:s', time() - 14 * 86400);
    // Eski taramalar silinir; süren taramanın kendi sayfaları (eskisi de olsa) korunur, yoksa kapsamı her gün sıfırlanırdı
    foreach (array_column(db_fetch_all("SELECT DISTINCT run_id FROM nk_seen_pages WHERE store_id = ? AND seen_at < ? AND run_id != ?", [(int)$store_id, $old, (string)$run_id]), 'run_id') as $r) {
        db_query("DELETE FROM nk_seen_codes WHERE run_id = ?", [$r]);
        db_query("DELETE FROM nk_seen_pages WHERE run_id = ?", [$r]);
    }
    $codes = array_values(array_unique(array_filter(array_map('trim', $codes), function ($c) { return preg_match('/^\d{1,20}$/', $c); })));
    db_query("DELETE FROM nk_seen_codes WHERE run_id = ? AND ptype = ? AND page = ?", [$run_id, $ptype, (int)$page]);
    db_query("DELETE FROM nk_seen_pages WHERE run_id = ? AND ptype = ? AND page = ?", [$run_id, $ptype, (int)$page]);
    db_query("INSERT INTO nk_seen_pages (run_id, store_id, nk_code, ptype, page, total_pages, n, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        [$run_id, (int)$store_id, mb_substr(trim((string)$nk_code), 0, 40), $ptype, (int)$page, max(0, (int)$total_pages), count($codes), date('Y-m-d H:i:s')]);
    foreach ($codes as $c) {
        db_query("INSERT INTO nk_seen_codes (run_id, ptype, page, code) VALUES (?, ?, ?, ?)", [$run_id, $ptype, (int)$page, $c]);
    }
    return true;
}

/**
 * Uygulamanın (1.4.9+) bildirdiği liste sayfalarına göre NadirKitap'ta görünmeyen kitaplar.
 * Kapsam her iki ürün türü için ayrı ayrı aranır: son 48 saatte 1..son sayfa (NadirKitap'ın bildirdiği toplam) hepsi görülmüş
 * olmalı (yarıda kalan aktarıma "Sayfa" ile devam edilebilir). Satış sırasında sayfalar kayabildiği için bu yöntemle
 * bulunan kitaplar ASLA otomatik düşürülmez (safe=false): satıcı listeyi görüp onaylar.
 * Hiç bildirim yoksa null döner (eski yönteme geçilir).
 */
function nk_seen_candidates($store_id) {
    $store_id = (int)$store_id;
    $since = date('Y-m-d H:i:s', time() - NK_RUN_WINDOW_HOURS * 3600);
    $all = db_fetch_all("SELECT run_id, nk_code, ptype, page, total_pages, n, seen_at FROM nk_seen_pages WHERE store_id = ? AND seen_at >= ? ORDER BY seen_at ASC", [$store_id, $since]);
    if (!$all) return null;
    // Yalnızca dükkânın şu anki NadirKitap mağaza kodundan taranan sayfalar (kod değiştiyse eski mağazanınkiler sayılmaz)
    $cur = trim((string)(db_fetch("SELECT nadirkitap_code FROM stores WHERE id = ?", [$store_id])['nadirkitap_code'] ?? ''));
    $rows = array_values(array_filter($all, function ($r) use ($cur) { return $cur === '' || (string)$r['nk_code'] === $cur; }));
    $out = ['runs' => [], 'pages' => [], 'seen' => 0, 'candidates' => [], 'complete' => false, 'safe' => false, 'note' => '', 'method' => 'seen'];
    if (!$rows) {
        $out['runs'] = [['run_id' => '']];
        $out['note'] = 'Son ' . NK_RUN_WINDOW_HOURS . ' saatteki taramalar başka bir NadirKitap mağaza kodundan yapılmış; şu anki mağazanızı (' . $cur . ') uygulamadaki "' . NK_SOLD_APP_BUTTON . '" düğmesiyle tarayın.';
        return $out;
    }
    // Kapsam için yalnızca son taramanın NK_SEEN_SPAN_HOURS saatlik dilimi: farklı günlerde taranan parçalar birleştirilmez
    $latest = strtotime(end($rows)['seen_at']);
    $span_from = date('Y-m-d H:i:s', $latest - NK_SEEN_SPAN_HOURS * 3600);
    $recent = array_values(array_filter($rows, function ($r) use ($span_from) { return $r['seen_at'] >= $span_from; }));
    $run_ids = array_values(array_unique(array_column($recent, 'run_id')));
    $in = implode(',', array_fill(0, count($run_ids), '?'));
    $out['runs'] = db_fetch_all("SELECT * FROM nk_runs WHERE run_id IN ({$in}) ORDER BY started_at ASC", $run_ids) ?: [['run_id' => $run_ids[0]]];

    $parts = [];
    $complete = true;
    foreach (NK_SEEN_TYPES as $pt => $label) {
        $pages = [];
        $total = null;
        $had_items = false;
        foreach ($recent as $r) {
            if ($r['ptype'] !== $pt) continue;
            $pages[(int)$r['page']] = true;
            if ((int)$r['n'] > 0) $had_items = true;
            if ((int)$r['total_pages'] > 0) $total = (int)$r['total_pages']; // en son bildirilen toplam geçerli
        }
        if (!$pages) {
            $complete = false;
            $parts[] = $label . ': taranmadı';
            continue;
        }
        if ($total === null) {
            if (!$had_items) {
                // Boş (tanınan) 1. sayfa: bu türde ürün yok. Ama son 48 saatte bu türde ürün görüldüyse boş sayfaya güvenilmez.
                $ever = false;
                foreach ($rows as $r) { if ($r['ptype'] === $pt && (int)$r['n'] > 0) { $ever = true; break; } }
                if ($ever) {
                    $complete = false;
                    $parts[] = $label . ': son taramada boş göründü ama önceki taramada ürün vardı, yeniden tarayın';
                } else {
                    $parts[] = $label . ': ürün yok';
                }
                continue;
            }
            $complete = false;
            $parts[] = $label . ': toplam sayfa sayısı okunamadı';
            continue;
        }
        $missing = [];
        for ($p = 1; $p <= $total; $p++) {
            if (!isset($pages[$p])) $missing[] = $p;
        }
        $out['pages'][$pt] = array_keys($pages);
        if ($missing) {
            $complete = false;
            $show = count($missing) > 6 ? implode(', ', array_slice($missing, 0, 6)) . '…' : implode(', ', $missing);
            $parts[] = "{$label}: {$total} sayfanın " . count($missing) . " tanesi taranmadı (" . $show . ")";
        } else {
            $parts[] = "{$label}: {$total} sayfanın tamamı tarandı";
        }
    }
    // Görülen kodlar: son 48 saatin tüm taramaları (fazlası yalnızca adayları azaltır, güvenli yön)
    $all_ids = array_values(array_unique(array_column($rows, 'run_id')));
    $in_all = implode(',', array_fill(0, count($all_ids), '?'));
    $codes = array_column(db_fetch_all("SELECT DISTINCT code FROM nk_seen_codes WHERE run_id IN ({$in_all})", $all_ids), 'code');
    $out['seen'] = count($codes);
    $note = 'Son taramalar — ' . implode('; ', $parts) . '; ' . count($codes) . ' kitap görüldü.';
    if (!$complete || !$codes) {
        $out['note'] = $note . ($codes ? '' : ' Hiç kitap görülmedi.') . ' Mağazanın tamamı taranmadan satılanlar belirlenmez: uygulamada (' . NK_SOLD_APP_VERSION . ') "' . NK_SOLD_APP_BUTTON . '" düğmesine basıp taramanın bitmesini bekleyin. (Eski yöntem de çalışır: "Tüm Ürünler" seçili aktarımla eksik sayfaları "Sayfa" seçeneğiyle ' . NK_SEEN_SPAN_HOURS . ' saat içinde tarayın.)';
        return $out;
    }
    $first_start = $out['runs'][0]['started_at'] ?? date('Y-m-d H:i:s', $latest - NK_SEEN_SPAN_HOURS * 3600);
    $active = db_fetch_all("SELECT id, title, nadirkitap_code, price FROM books WHERE store_id = ? AND is_active = 1 AND nadirkitap_code IS NOT NULL AND nadirkitap_code != '' AND created_at < ?", [$store_id, $first_start]);
    $seen = array_fill_keys(array_map('strval', $codes), true);
    $cand = [];
    foreach ($active as $b) {
        if (!isset($seen[trim((string)$b['nadirkitap_code'])])) $cand[] = $b;
    }
    // Akıl sağlığı sınırı: kitapların büyük kısmı görünmüyorsa tarama hatalıdır (yanlış mağaza, boş sonuç sayfası...)
    if ($cand && count($cand) > max(20, (int)floor(count($active) * 0.3))) {
        $out['too_many'] = true; // tarama bitti ama görünmeyen çok fazla: panelde "tamamlanmamış" yerine ayrı uyarı
        $out['note'] = $note . ' Ama sitedeki ' . count($active) . ' kitabın ' . count($cand) . ' tanesi NadirKitap\'ta görünmüyor; bu kadar çok olması taramanın eksik ya da hatalı olduğunu gösteriyor. Satılanlar belirlenmedi; uygulamada "' . NK_SOLD_APP_BUTTON . '" ile mağazayı yeniden tarayın, sorun sürerse yöneticiye bildirin.';
        return $out;
    }
    // NadirKitap kodu olmayan kitaplar (ör. önceden Excel'le yüklenmiş): ayrı listede döner (satılanlar listesine KARIŞMAZ),
    // satıcı tek tek seçip kaldırır; çünkü bir kısmı NadirKitap'a hiç konmamış, yalnızca sitede satılan kitaplar olabilir.
    $out['uncoded'] = [];
    $uncoded_note = nk_uncoded_candidates($store_id, $seen, $first_start, count($active), $out['uncoded']);
    $out['complete'] = true;
    $out['candidates'] = $cand;
    $out['note'] = $note . ' Mağazanın tamamı taranmış.'
        . ($cand ? ' NadirKitap\'ta görünmeyen ' . count($cand) . ' kitap listeleniyor; tarama sırasında satılanlar sayfaları kaydırabildiği için listeyi kontrol edip onaylayın.' : '')
        . $uncoded_note;
    return $out;
}

/**
 * Tam taramadan sonra NadirKitap'ta karşılığı bulunmayan kodsuz kitaplar ($list'e yazılır); dönüş: panel notu.
 * Tam taramada NadirKitap'taki her kitap sitede kodlu bir kayda bağlanır (aktarım kodsuz eşini bulursa ona kodu yazar).
 * Güvenlik koşulları: görülen her kod sitede SATIŞTAKİ kodlu bir kayda karşılık gelmeli (aktarılamamış kitabın Excel eşi
 * listelenmesin); görülen kod sayısı makul olmalı (yanlış/eksik tarama); kodlu bir kitapla eşleşen kodsuz kayıtlar
 * (ad/ISBN/görsel, nk_dedupe_pairs) listelenmez, onlar Mükerrer Kitaplar'da birleştirilir.
 */
function nk_uncoded_candidates($store_id, array $seen, $first_start, $active_coded, array &$list) {
    $list = [];
    $store_id = (int)$store_id;
    $uncoded = db_fetch_all("SELECT id, title, price, shelf_code FROM books WHERE store_id = ? AND is_active = 1 AND (nadirkitap_code IS NULL OR TRIM(nadirkitap_code) = '') AND created_at < ? ORDER BY title", [$store_id, $first_start]);
    if (!$uncoded) return '';
    $n = count($uncoded);
    if (count($seen) < 0.5 * ($active_coded + $n)) {
        return " NadirKitap kodu olmayan {$n} kitap değerlendirilmedi: taramada görülen kitap sayısı (" . count($seen) . ") sitedeki kitaplara göre az.";
    }
    // Kodlu kayıt satışta olmasa da sayılır (satılıp düşürülmüş kitap listeyi 48 saat boyunca engellemesin); onun kodsuz
    // ikizi aşağıda eşleşmeyle zaten dışarıda kalır.
    $coded = [];
    foreach (db_fetch_all("SELECT DISTINCT TRIM(nadirkitap_code) AS c FROM books WHERE store_id = ? AND nadirkitap_code IS NOT NULL AND nadirkitap_code != ''", [$store_id]) as $r) {
        $coded[(string)$r['c']] = true;
    }
    $missing = [];
    foreach ($seen as $c => $_) if (!isset($coded[(string)$c])) $missing[] = (string)$c;
    if ($missing) {
        $show = implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? '…' : '');
        return " NadirKitap kodu olmayan {$n} kitap henüz değerlendirilmedi: NadirKitap'ta görülen " . count($missing) . " kitap sitede yok (ör. NK #{$show}). Bunlar aktarılınca (yeniden \"Tüm mağazayı eşitle\") listelenir.";
    }
    $twins = nk_uncoded_twins($store_id);
    foreach ($uncoded as $b) if (!isset($twins[(int)$b['id']])) $list[] = $b;
    $skipped = $n - count($list);
    if (!$list) return $skipped ? " NadirKitap kodu olmayan {$skipped} kitap kodlu bir kitapla eşleşiyor; Mükerrer Kitaplar'da birleştirin." : '';
    return ' NadirKitap kodu olmayan ' . count($list) . ' kitap NadirKitap\'taki hiçbir kitapla eşleşmedi; aşağıda ayrı listelendi (yalnızca sitede sattığınız kitaplar olabilir, seçerek kaldırın).'
        . ($skipped ? " {$skipped} kodsuz kitap kodlu bir kitapla eşleştiği için listelenmedi (Mükerrer Kitaplar)." : '');
}

/**
 * Son 48 saatin "yeniden güncelle" açık, hatasız biten aktarımlarına göre NadirKitap'ta görünmeyen kitaplar.
 * Dönüş: runs, pages (kapsanan sayfalar), seen (görülen kod sayısı), candidates (kitaplar), complete (1..son sayfa boşluksuz
 * ve mağazanın sonuna gelindi), safe (otomatik düşürmeye uygun), note (açıklama)
 */
function nk_unseen_candidates($store_id) {
    $store_id = (int)$store_id;
    // Önce uygulamanın (1.4.9+) bildirdiği tüm kodlar; hiç yoksa eski yöntem ("yeniden güncelle" işaretli aktarımlar)
    $by_seen = nk_seen_candidates($store_id);
    if ($by_seen !== null) return $by_seen;
    $since = date('Y-m-d H:i:s', time() - NK_RUN_WINDOW_HOURS * 3600);
    $runs = db_fetch_all("SELECT * FROM nk_runs WHERE store_id = ? AND forced = 1 AND finished_at IS NOT NULL AND (error IS NULL OR error = '') AND started_at >= ? ORDER BY started_at ASC", [$store_id, $since]);
    $out = ['runs' => $runs, 'pages' => [], 'seen' => 0, 'candidates' => [], 'complete' => false, 'safe' => false, 'note' => ''];
    if (!$runs) {
        $out['note'] = 'Son ' . NK_RUN_WINDOW_HOURS . ' saatte uygulamayla yapılmış bir mağaza taraması yok. Uygulamada (' . NK_SOLD_APP_VERSION . ') "' . NK_SOLD_APP_BUTTON . '" düğmesine basın.';
        return $out;
    }
    $ids = array_column($runs, 'run_id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $page_rows = db_fetch_all("SELECT page, COUNT(DISTINCT code) as cnt FROM nk_run_codes WHERE run_id IN ({$in}) GROUP BY page ORDER BY page", $ids);
    $codes = array_column(db_fetch_all("SELECT DISTINCT code FROM nk_run_codes WHERE run_id IN ({$in})", $ids), 'code');
    $pages = array_map('intval', array_column($page_rows, 'page'));
    $out['pages'] = $pages;
    $out['seen'] = count($codes);
    if (!$codes) {
        $out['note'] = 'Aktarımlarda hiç ürün kodu görülmedi.';
        return $out;
    }

    // 1. sayfadan son sayfaya boşluksuz mu?
    $max = max($pages);
    $contiguous = $pages === range(1, $max);
    // Mağazanın sonuna gelindi mi: son sayfayı içeren aktarım kitap sınırında durmamış ve son sayfa diğerlerinden kısa
    $counts = array_map('intval', array_column($page_rows, 'cnt', 'page'));
    $last_run = db_fetch("SELECT r.total FROM nk_runs r JOIN nk_run_codes c ON c.run_id = r.run_id WHERE r.run_id IN ({$in}) AND c.page = ? ORDER BY r.started_at DESC LIMIT 1", array_merge($ids, [$max]));
    $hit_limit = $last_run && in_array((int)$last_run['total'], NK_APP_LIMITS, true);
    $last_short = count($counts) === 1 || $counts[$max] < max($counts);
    // Son sayfa dışındaki her sayfa tam okunmuş olmalı: kitap sınırında yarıda kesilen sayfanın okunmayan kitapları "satıldı" sanılmasın
    $short_inner = [];
    foreach ($counts as $p => $cnt) {
        if ($p !== $max && $cnt < max($counts)) $short_inner[] = $p;
    }
    $out['complete'] = $contiguous && !$hit_limit && $last_short && !$short_inner;

    $first_start = $runs[0]['started_at'];
    $active = db_fetch_all("SELECT id, title, nadirkitap_code, price FROM books WHERE store_id = ? AND is_active = 1 AND nadirkitap_code IS NOT NULL AND nadirkitap_code != '' AND created_at < ?", [$store_id, $first_start]);
    $seen = array_fill_keys(array_map('strval', $codes), true);
    foreach ($active as $b) {
        if (!isset($seen[trim((string)$b['nadirkitap_code'])])) $out['candidates'][] = $b;
    }
    $out['safe'] = $out['complete'] && $out['candidates'] && count($out['candidates']) <= max(5, (int)floor(count($active) * 0.5));

    $pg = $contiguous ? ('1–' . $max . '. sayfalar') : ('sayfalar: ' . implode(', ', $pages));
    $out['note'] = count($runs) . ' aktarımda ' . $pg . ' okundu, ' . count($codes) . ' kitap görüldü. '
        . ($out['complete'] ? 'Mağazanın tamamı kapsanmış görünüyor.'
            : (!$contiguous ? 'Sayfalarda boşluk var; eksik sayfaları da aktarın.'
                : ($short_inner ? implode(', ', $short_inner) . '. sayfa yarım okundu (kitap sınırında kesildi); aktarıma o sayfadan devam edin.'
                : ($hit_limit ? 'Son aktarım kitap sınırında durdu; kalan sayfalar için aktarıma devam edin.' : 'Mağazanın son sayfasına gelinip gelinmediği anlaşılamadı.'))));
    if ($out['complete'] && !$out['safe'] && $out['candidates']) {
        $out['note'] .= ' Görünmeyen kitap sayısı beklenenden fazla; otomatik düşürülmedi, listeyi kontrol edip onaylayın.';
    }
    return $out;
}

/**
 * Panel düğmeleri için ortak "satılanları düşür": önce tam aktarımlar; hiç yoksa eski sunucu taraması.
 * $confirmed: kullanıcı görünmeyenler listesini görüp onayladı (kapsam tamsa sayı sınırı aranmaz; kapsam eksikse yine düşürülmez)
 * Dönüş: ['success' => bool, 'message' => string]
 */
function nk_sold_sync($store_id, $confirmed = false, $only_ids = null) {
    $u = nk_unseen_candidates($store_id);
    if ($u['runs']) {
        if ($u['complete'] && !$u['candidates']) {
            return ['success' => true, 'message' => 'Satılmış kitap yok: sitedeki tüm NadirKitap kitapları son aktarımda görüldü. ' . $u['note']];
        }
        if ($u['candidates'] && ($u['safe'] || ($confirmed && $u['complete']))) {
            $ids = array_map('intval', array_column($u['candidates'], 'id'));
            if ($only_ids !== null) {
                // Onayda yalnızca satıcının gördüğü listedeki kitaplar (arada liste değiştiyse yenileri düşürülmez)
                $ids = array_values(array_intersect($ids, array_map('intval', $only_ids)));
                if (!$ids) return ['success' => false, 'message' => 'Liste siz bakarken değişti; sayfayı yenileyip listeyi yeniden kontrol edin.'];
            }
            $n = nk_drop_unseen($store_id, $ids);
            return ['success' => true, 'dropped' => $n, 'message' => "NadirKitap'ta artık görünmeyen {$n} kitap satıştan kaldırıldı. " . $u['note']];
        }
        if ($u['complete'] && $u['candidates'] && !$confirmed) {
            return ['success' => true, 'message' => 'Tarama tamam: satılmış görünen ' . count($u['candidates']) . ' kitap Satıcı Paneli\'nde "Satılanları Düşür" bölümünde listelendi; kontrol edip onaylayınca satıştan kalkar. ' . $u['note']];
        }
        return ['success' => false, 'message' => 'Satılanlar düşürülmedi: ' . $u['note']];
    }
    // Uygulama taraması yok. NadirKitap sunucumuzdan gelen taramayı kalıcı olarak engelliyor (Cloudflare/403): sunucu taraması
    // yalnızca ~45 saniye bekletip aynı hatayla dönüyordu. Engel kalkarsa Site Ayarları'nda nk_server_scan = 1 ile yeniden açılabilir.
    if (setting('nk_server_scan', '0') === '1') {
        $res = nk_sync_store($store_id, 40);
        if (!empty($res['success'])) return ['success' => true, 'message' => (string)$res['message']];
    }
    return ['success' => false, 'message' => nk_sold_guide_text()];
}

/**
 * Herhangi bir kodlu kayıtla (satışta olsun olmasın) aynı görsel adı, ISBN ya da ad + yazarı paylaşan kodsuz kitap
 * ID'leri. nk_dedupe_pairs'ten farklı olarak bire bir değil (her eşleşen kodsuz dışarıda kalır) ve hafif: yalnızca
 * gereken sütunlar, özet yalnızca ISBN boşken.
 */
function nk_uncoded_twins($store_id) {
    require_once __DIR__ . '/_nk_dedupe.php';
    $rows = db_fetch_all("SELECT b.id, b.title, b.isbn, b.nk_image_names, b.nadirkitap_code,
            CASE WHEN b.isbn IS NULL OR b.isbn = '' THEN b.summary END AS summary, a.name AS author_name
        FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.store_id = ?", [(int)$store_id]);
    $img = $isbn = $title = [];
    foreach ($rows as $r) {
        if (nk_dedupe_uncoded($r['nadirkitap_code'])) continue;
        foreach (nk_dedupe_images($r['nk_image_names']) as $x) $img[$x] = true;
        $i = nk_dedupe_isbn($r['isbn'], $r['summary']);
        if ($i !== '') $isbn[$i] = true;
        $k = nk_dedupe_title_key($r['title'], $r['author_name']);
        if ($k !== '') $title[$k] = true;
    }
    $twins = [];
    foreach ($rows as $r) {
        if (!nk_dedupe_uncoded($r['nadirkitap_code'])) continue;
        $hit = isset($title[nk_dedupe_title_key($r['title'], $r['author_name'])]);
        if (!$hit) { $i = nk_dedupe_isbn($r['isbn'], $r['summary']); $hit = $i !== '' && isset($isbn[$i]); }
        if (!$hit) foreach (nk_dedupe_images($r['nk_image_names']) as $x) { if (isset($img[$x])) { $hit = true; break; } }
        if ($hit) $twins[(int)$r['id']] = true;
    }
    return $twins;
}

/** Seçilen kodsuz kitapları kaldırır: yalnızca şu anki kodsuz aday listesindekiler (arada kodlanan ya da değişen atlanır) */
function nk_drop_uncoded($store_id, array $ids) {
    $u = nk_unseen_candidates($store_id);
    $allowed = array_map('intval', array_column($u['uncoded'] ?? [], 'id'));
    $ids = array_values(array_intersect(array_map('intval', $ids), $allowed));
    if (!$ids) return ['success' => false, 'message' => 'Seçilen kitaplar artık listede değil; sayfayı yenileyip yeniden seçin.'];
    $n = nk_drop_unseen($store_id, $ids, 'uncoded');
    return ['success' => true, 'dropped' => $n, 'message' => "NadirKitap kodu olmayan {$n} kitap satıştan kaldırıldı (silinmedi; Kitaplarım'dan yeniden satışa açılabilir)."];
}

/** Görünmeyen (satılmış) kitapları satıştan kaldırır; yalnızca verilen ID'ler ve bu dükkânın kitapları. $source: 'scan' (uygulama taraması) | 'excel' | 'sold' (yer imi, Sattıklarım) */
function nk_drop_unseen($store_id, array $book_ids, $source = 'scan') {
    $store_id = (int)$store_id;
    $ids = array_values(array_filter(array_map('intval', $book_ids)));
    if (!$ids) return 0;
    $mine = array_map('intval', array_column(db_fetch_all("SELECT id FROM books WHERE store_id = ? AND id IN (" . implode(',', $ids) . ")", [$store_id]), 'id'));
    if (!$mine) return 0;
    $in = implode(',', $mine);
    db_query("UPDATE books SET is_active = 0, stock = 0 WHERE id IN ({$in})");
    db_query("DELETE FROM book_showcase WHERE book_id IN ({$in})");
    $n = count($mine);
    $msg = $source === 'uncoded'
        ? "NadirKitap'ta karşılığı olmayan {$n} kodsuz kitap satıştan kaldırıldı."
        : ($source === 'excel'
        ? "NadirKitap Excel listesinde bulunmayan {$n} kitap satıştan kaldırıldı."
        : ($source === 'sold'
            ? "NadirKitap Sattıklarım listesinde satılmış görünen {$n} kitap satıştan kaldırıldı (yer imi)."
            : "Tam aktarımda NadirKitap'ta görünmeyen {$n} kitap satıştan kaldırıldı."));
    db_query("UPDATE stores SET last_sync_at = ?, last_sync_result = ? WHERE id = ?", [date('Y-m-d H:i:s'), $msg, $store_id]);
    log_action($source === 'uncoded' ? 'Kodsuz Kitapları Düşürme' : ($source === 'excel' ? 'Satılanları Düşürme (Excel)' : ($source === 'sold' ? 'Satılanları Düşürme (Yer İmi)' : 'Satılanları Düşürme (Tam Aktarım)')), 'Stores', $store_id, $msg);
    return $n;
}

/* =====================================================================
 * EXCEL İLE SATILANLARI DÜŞÜRME (uygulama kullanılamıyorsa yedek yol)
 * Sahaf NadirKitap'tan indirdiği güncel ürün listesini yükler (satici/satilan_excel.php; dosya tarayıcıda okunur,
 * sunucuya yalnızca Resim-1/2/3 değerleri gelir). Listede ürün kodu olmadığı için eşleştirme görsel dosya adlarıyla
 * yapılır (books.nk_image_names). Sitede aktif olup görsel adlarından hiçbiri listede geçmeyen kitaplar "satılmış
 * görünüyor" sayılır; sahaf listeyi görüp onaylar. Görsel adı olmayan kitaplar kontrol edilemez, asla düşürülmez.
 * ===================================================================== */
const NK_XLS_MAX_ROWS = 60000;     // bir dosyadan alınan en fazla satır
const NK_XLS_BELONG_MIN = 0.5;     // eşleştirilebilir kitapların en az bu oranı Excel'de bulunmalı (yoksa dosya bu dükkânın değil)
const NK_XLS_SAFE_RATIO = 0.3;     // adaylar bu oranı (en az NK_XLS_SAFE_MIN) aşarsa toplu onay kapalı
const NK_XLS_SAFE_MIN = 20;

/** Görsel değerinin karşılaştırma anahtarı: yol/adres kısmı atılır, küçük harf, uzantısız ("Kitap_2023…JPG" → "kitap_2023…"); anlamsız adlar '' */
function nk_xls_image_key($v) {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (preg_match('#^https?://#i', $v)) $v = (string)parse_url($v, PHP_URL_PATH);
    $v = rawurldecode(basename(str_replace('\\', '/', $v)));
    $n = si_image_name($v); // _store_import.php: "image.jpg" gibi adları ve uzantısızları eler
    return $n === '' ? '' : preg_replace('/\.(jpe?g|png|webp)$/', '', $n);
}

/**
 * Excel satırlarına (her satır: Resim-1/2/3 değerleri) göre satılmış görünen kitaplar.
 * Dönüş: rows (Excel satırı), rows_named (görsel adı olan satır), active (aktif kitap), matchable (görsel adı olan aktif kitap),
 *        found (Excel'de bulunan), missing (bulunmayan), unmatchable (görsel adı olmayan aktif kitap), candidates (düşürülebilecek id listesi),
 *        status: 'ok' | 'no_names' (Excel'de görsel adı yok) | 'no_matchable' (dükkânda görsel adlı kitap yok) | 'foreign' (dosya bu dükkânın değil) | 'too_many' (eşik aşıldı, toplu onay kapalı)
 */
function nk_xls_sold_check($store_id, array $rows) {
    $store_id = (int)$store_id;
    $out = ['rows' => 0, 'rows_named' => 0, 'active' => 0, 'matchable' => 0, 'found' => 0, 'missing' => 0, 'unmatchable' => 0, 'candidates' => [], 'status' => 'ok'];
    $keys = [];
    foreach (array_slice($rows, 0, NK_XLS_MAX_ROWS) as $r) {
        $out['rows']++;
        $named = false;
        foreach (array_slice((array)$r, 0, 3) as $v) {
            if (!is_scalar($v)) continue;
            $k = nk_xls_image_key($v);
            if ($k !== '') { $keys[$k] = true; $named = true; }
        }
        if ($named) $out['rows_named']++;
    }
    // Dükkânın aktif kitapları (yalnızca gereken sütunlar; 20.000 kitapta da birkaç MB)
    foreach (db_fetch_all("SELECT id, nk_image_names FROM books WHERE store_id = ? AND is_active = 1", [$store_id]) as $b) {
        $out['active']++;
        $bk = [];
        foreach ((array)(json_decode((string)$b['nk_image_names'], true) ?: []) as $nm) {
            if (!is_scalar($nm)) continue;
            $k = nk_xls_image_key($nm);
            if ($k !== '') $bk[] = $k;
        }
        if (!$bk) { $out['unmatchable']++; continue; }
        $out['matchable']++;
        $hit = false;
        foreach ($bk as $k) { if (isset($keys[$k])) { $hit = true; break; } }
        if ($hit) $out['found']++;
        else $out['candidates'][] = (int)$b['id'];
    }
    if (!$keys) { $out['status'] = 'no_names'; $out['candidates'] = []; return $out; }
    $out['missing'] = count($out['candidates']); // Excel'de bulunmayan eşleştirilebilir kitap (dosya reddedilse de özette gösterilir)
    if (!$out['matchable']) { $out['status'] = 'no_matchable'; return $out; }
    if ($out['found'] < $out['matchable'] * NK_XLS_BELONG_MIN) { $out['status'] = 'foreign'; $out['candidates'] = []; return $out; }
    if (count($out['candidates']) > max(NK_XLS_SAFE_MIN, (int)floor($out['matchable'] * NK_XLS_SAFE_RATIO))) $out['status'] = 'too_many';
    return $out;
}

/* =====================================================================
 * MAĞAZAYI SIFIRLAMA (yönetici): satıştaki bütün kitaplar satıştan kaldırılır (silinmez). Ardından yapılan
 * "Tüm mağazayı eşitle", NadirKitap'ta stokta görünen kitapları koduyla yeniden satışa açar (nk/api.php page);
 * sitede olmayanlar aktarılır. Kodsuz (Excel) ve NadirKitap'ta artık olmayan kitaplar satış dışında kalır.
 * Kayıtlar silinmediği için siparişler, fotoğraflar ve kitap adresleri korunur; son sıfırlama geri alınabilir.
 * ===================================================================== */
$pdo->exec($is_sqlite_nk
    ? "CREATE TABLE IF NOT EXISTS nk_store_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, store_id INTEGER, ids TEXT, n INTEGER, created_at TEXT, undone_at TEXT)"
    : "CREATE TABLE IF NOT EXISTS nk_store_resets (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT, ids MEDIUMTEXT, n INT, created_at DATETIME, undone_at DATETIME NULL, INDEX (store_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

/** Satıştaki bütün kitapları satıştan kaldırır; dönüş: kaldırılan kitap sayısı */
function nk_store_reset($store_id) {
    $store_id = (int)$store_id;
    if ($store_id <= 0) return 0;
    $ids = array_map('intval', array_column(db_fetch_all("SELECT id FROM books WHERE store_id = ? AND is_active = 1", [$store_id]), 'id'));
    if (!$ids) return 0;
    global $pdo;
    $pdo->beginTransaction();
    try {
        db_query("INSERT INTO nk_store_resets (store_id, ids, n, created_at) VALUES (?, ?, ?, ?)", [$store_id, implode(',', $ids), count($ids), date('Y-m-d H:i:s')]);
        foreach (array_chunk($ids, 500) as $part) {
            db_query("UPDATE books SET is_active = 0, updated_at = ? WHERE store_id = ? AND id IN (" . implode(',', $part) . ")", [gmdate('Y-m-d H:i:s'), $store_id]);
        }
        // Yarım kalan tam eşitleme sürdürülemesin: sıfırlamadan önce okunan sayfalar yeniden gönderilmez, o kitaplar
        // kapalı kalırdı. "Kaldığı yerden devam" sunucuda oturumu bulamaz ve "Tüm mağazayı eşitle" ile baştan başlanır.
        db_query("DELETE FROM nk_runs WHERE store_id = ? AND finished_at IS NULL", [$store_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $msg = count($ids) . ' kitap satıştan kaldırıldı (mağaza sıfırlandı); "Tüm mağazayı eşitle" NadirKitap\'taki kitapları yeniden satışa açar.';
    db_query("UPDATE stores SET last_sync_at = ?, last_sync_result = ? WHERE id = ?", [date('Y-m-d H:i:s'), $msg, $store_id]);
    log_action('Mağaza Sıfırlandı', 'Stores', $store_id, $msg);
    return count($ids);
}

/** Geri alınabilecek son sıfırlama (yoksa null) */
function nk_store_reset_last($store_id) {
    return db_fetch("SELECT id, n, created_at FROM nk_store_resets WHERE store_id = ? AND undone_at IS NULL ORDER BY id DESC LIMIT 1", [(int)$store_id]) ?: null;
}

/** Son sıfırlamayı geri alır: o an kaldırılan ve hâlâ satış dışında olan kitaplar satışa açılır; dönüş: açılan sayı */
function nk_store_reset_undo($store_id) {
    $store_id = (int)$store_id;
    $last = db_fetch("SELECT id, ids FROM nk_store_resets WHERE store_id = ? AND undone_at IS NULL ORDER BY id DESC LIMIT 1", [$store_id]);
    if (!$last) return 0;
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)$last['ids']))));
    $n = 0;
    foreach (array_chunk($ids, 500) as $part) {
        $st = db_query("UPDATE books SET is_active = 1, updated_at = ? WHERE store_id = ? AND is_active = 0 AND stock > 0 AND id IN (" . implode(',', $part) . ")", [gmdate('Y-m-d H:i:s'), $store_id]);
        $n += $st ? $st->rowCount() : 0;
    }
    db_query("UPDATE nk_store_resets SET undone_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$last['id']]);
    log_action('Mağaza Sıfırlama Geri Alındı', 'Stores', $store_id, "{$n} kitap yeniden satışa açıldı.");
    return $n;
}

/**
 * Sitede satılmış adetler (book_id => adet): ödeme bekleyen / hazırlanan siparişler süresiz, kargolanan ve
 * tamamlananlar son NK_SITE_SALE_HOLD_DAYS gün; iptaller sayılmaz. Aynı dükkânda aynı NadirKitap kodlu öbür
 * kayıtların (kopyaların) satışları da sayılır. NadirKitap eşitlemesi stoğu bu kadar eksik yazar: sahaf kitabı
 * NadirKitap'tan kaldırana kadar eşitleme, sitede satılan nüshayı yeniden satışa açmaz (çifte satış önlemi).
 * Bilinen ödünleşim: çok nüshalı kitapta sahaf NadirKitap stoğunu da düşürürse bu süre içinde bir nüsha eksik görünür.
 */
if (!defined('NK_SITE_SALE_HOLD_DAYS')) define('NK_SITE_SALE_HOLD_DAYS', 30);
function nk_site_sold_qty(array $book_ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $book_ids))));
    $out = [];
    if (!$ids) return $out;
    $from = gmdate('Y-m-d H:i:s', time() - NK_SITE_SALE_HOLD_DAYS * 86400);
    // Siparişler az: önce sayılacak satışlar (kitap, dükkân, NK kodu) çekilir, sonra istenen kitaplara eşlenir
    $by_id = [];
    $by_code = [];
    foreach (db_fetch_all("SELECT oi.book_id, SUM(oi.quantity) AS q, b.store_id, b.nadirkitap_code FROM order_items oi
                           JOIN orders o ON o.id = oi.order_id LEFT JOIN books b ON b.id = oi.book_id
                           WHERE o.status IN ('Ödeme Bekliyor', 'Hazırlanıyor') OR (o.status != 'İptal' AND o.created_at >= ?)
                           GROUP BY oi.book_id, b.store_id, b.nadirkitap_code", [$from]) as $r) {
        $q = (int)$r['q'];
        $by_id[(int)$r['book_id']] = ($by_id[(int)$r['book_id']] ?? 0) + $q;
        $c = trim((string)$r['nadirkitap_code']);
        if ($c !== '') $by_code[(int)$r['store_id'] . '|' . $c][(int)$r['book_id']] = $q;
    }
    if (!$by_id) return $out;
    foreach (array_chunk($ids, 500) as $part) {
        foreach (db_fetch_all("SELECT id, store_id, nadirkitap_code FROM books WHERE id IN (" . implode(',', $part) . ")") as $b) {
            $bid = (int)$b['id'];
            $c = trim((string)$b['nadirkitap_code']);
            // Aynı dükkânda aynı NK kodlu bütün kayıtların satışları (kopya kayıtlar), yoksa yalnızca kitabın kendi satışları
            $q = $c !== '' && isset($by_code[(int)$b['store_id'] . '|' . $c]) ? array_sum($by_code[(int)$b['store_id'] . '|' . $c]) + ($by_id[$bid] ?? 0) - ($by_code[(int)$b['store_id'] . '|' . $c][$bid] ?? 0) : ($by_id[$bid] ?? 0);
            if ($q > 0) $out[$bid] = $q;
        }
    }
    return $out;
}
