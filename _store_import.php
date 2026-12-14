<?php
/**
 * SATICI PANELİ: Excel'den Toplu Kitap Ekle – sunucu tarafı yardımcılar (satici/bulk_import.php kullanır).
 *  - ISBN arama sayacı (sahaf başına saatlik sınır)
 *  - Güvenli görsel indirme (SSRF korumalı)
 *  - Tek satırı işleme: doğrulama, mükerrer kontrolü, ekleme / stok artırma
 */
if (!defined('SITE_URL')) exit;

if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_import_lookups (id INTEGER PRIMARY KEY AUTOINCREMENT, store_id INTEGER NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_store_import_lookups ON store_import_lookups (store_id, created_at)");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_import_lookups (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_store_import_lookups (store_id, created_at)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
}

// Yükleme çalıştırması: o yüklemede eklenen kitaplar mükerrer sayılmaz (dosyadaki ayrı nüshalar hepsi eklensin)
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_import_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, run_id TEXT NOT NULL, store_id INTEGER NOT NULL, book_id INTEGER NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_store_import_runs ON store_import_runs (run_id, store_id)");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_import_runs (id INT AUTO_INCREMENT PRIMARY KEY, run_id VARCHAR(40) NOT NULL, store_id INT NOT NULL, book_id INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_store_import_runs (run_id, store_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
}

/** Bu isteğin yükleme kimliği (istemci gönderir; yoksa yalnızca bu isteğe özel üretilir) */
function si_run_id($set = null) {
    static $id = null;
    if ($set !== null) $id = substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)$set)), 0, 40);
    if ($id === null || $id === '') $id = bin2hex(random_bytes(8));
    return $id;
}
/** SQL: bu yüklemede eklenen kitaplar hariç tutulur */
function si_not_in_run_sql() {
    return " AND id NOT IN (SELECT book_id FROM store_import_runs WHERE run_id = ? AND store_id = ?)";
}

/** Bir istekte işlenebilecek en fazla satır */
define('SI_MAX_ROWS_PER_REQUEST', 60);
/** İndirilecek görselin en büyük boyutu */
define('SI_MAX_IMAGE_BYTES', 5 * 1024 * 1024);

/** Sahaf başına saatte en fazla ISBN ile bilgi/kapak arama sayısı (Site Ayarları; 0 = özellik kapalı) */
function si_hourly_limit() {
    $v = setting('store_import_hourly_limit', '300');
    return max(0, (int)$v);
}

function si_lookups_last_hour($store_id) {
    $r = db_fetch("SELECT COUNT(*) AS c FROM store_import_lookups WHERE store_id = ? AND created_at >= ?", [(int)$store_id, gmdate('Y-m-d H:i:s', time() - 3600)]);
    return (int)($r['c'] ?? 0);
}

function si_lookup_record($store_id) {
    db_query("INSERT INTO store_import_lookups (store_id, created_at) VALUES (?, ?)", [(int)$store_id, gmdate('Y-m-d H:i:s')]);
    if (mt_rand(1, 50) === 1) db_query("DELETE FROM store_import_lookups WHERE created_at < ?", [gmdate('Y-m-d H:i:s', time() - 86400)]);
}

/* ===================== GÜVENLİ GÖRSEL İNDİRME ===================== */

/** IP adresi genel (public) mi? İç ağ, loopback, link-local, özel ve ayrılmış aralıklar reddedilir (IPv4 ve IPv6) */
function si_ip_is_public($ip) {
    $ip = trim((string)$ip, '[]');
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
    if (strpos($ip, ':') !== false) {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) return false;
        // IPv4 eşlemeli (::ffff:a.b.c.d) ve IPv4 uyumlu adresler: gömülü IPv4 denetlenir
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return si_ip_is_public(inet_ntop(substr($bin, 12)));
        if (substr($bin, 0, 12) === str_repeat("\0", 12)) return false; // :: ve ::1 dahil
        $b0 = ord($bin[0]); $b1 = ord($bin[1]);
        if (($b0 & 0xfe) === 0xfc) return false;               // fc00::/7 (özel)
        if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) return false; // fe80::/10 (link-local)
        if ($b0 === 0xfe && ($b1 & 0xc0) === 0xc0) return false; // fec0::/10
        if ($b0 === 0xff) return false;                         // çoklu yayın
        if ($b0 === 0x00 || ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8)) return false; // ayrılmış, dokümantasyon
        return true;
    }
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    $p = array_map('intval', explode('.', $ip));
    if ($p[0] === 100 && $p[1] >= 64 && $p[1] <= 127) return false; // CGNAT 100.64.0.0/10
    if ($p[0] === 0 || $p[0] >= 224) return false;
    return true;
}

/**
 * Adresin ana makinesini çözer; yalnızca genel IP'lere gidiyorsa [host, port, ip, scheme] döner (yoksa null).
 * Dönen IP, bağlantıda sabitlenir (DNS yeniden bağlama saldırısına karşı).
 */
function si_resolve_public($url) {
    $p = @parse_url($url);
    if (!$p || empty($p['host'])) return null;
    $scheme = strtolower($p['scheme'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true)) return null;
    if (isset($p['user']) || isset($p['pass'])) return null;
    $port = isset($p['port']) ? (int)$p['port'] : ($scheme === 'https' ? 443 : 80);
    if (!in_array($port, [80, 443], true)) return null;
    $host = trim($p['host'], '[]');
    if ($host === '' || strcasecmp($host, 'localhost') === 0 || substr(strtolower($host), -6) === '.local' || substr(strtolower($host), -9) === '.internal') return null;
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = (array)@gethostbynamel($host);
        foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) {
            if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        // 2130706433, 0x7f000001 gibi sayısal yazımlar da gethostbynamel ile çözülüp aşağıda elenir
    }
    $ips = array_values(array_unique(array_filter($ips)));
    if (!$ips) return null;
    foreach ($ips as $ip) {
        if (!si_ip_is_public($ip)) return null; // bir tanesi bile iç ağdaysa reddedilir
    }
    return [$host, $port, $ips[0], $scheme];
}

/**
 * Görseli güvenle indirir: yalnızca http(s), 80/443 portu, yalnızca genel IP'ler (yönlendirmeler dahil her adımda yeniden denetlenir),
 * en çok 5 MB, içerik türü image/*. Başarısızsa null döner ve $err'e kısa neden yazar.
 */
function si_fetch_image($url, &$err = '') {
    $err = '';
    $url = trim((string)$url);
    if ($url === '' || strlen($url) > 1000) { $err = 'Görsel adresi geçersiz'; return null; }
    for ($hop = 0; $hop <= 3; $hop++) {
        $r = si_resolve_public($url);
        if (!$r) { $err = 'Görsel adresi kabul edilmedi (yalnızca genel http/https adresleri)'; return null; }
        [$host, $port, $ip, $scheme] = $r;
        $body = '';
        $ctype = '';
        $location = '';
        $too_big = false;
        $ch = curl_init($url);
        $resolve_ip = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; YenicerikitapBot/1.0)',
            CURLOPT_HTTPHEADER     => ['Accept: image/*,*/*;q=0.5'],
            CURLOPT_ENCODING       => '',
            CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . $resolve_ip],
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$ctype, &$location, &$too_big) {
                if (stripos($h, 'content-type:') === 0) $ctype = strtolower(trim(substr($h, 13)));
                elseif (stripos($h, 'location:') === 0) $location = trim(substr($h, 9));
                elseif (stripos($h, 'content-length:') === 0 && (int)trim(substr($h, 15)) > SI_MAX_IMAGE_BYTES) $too_big = true;
                return strlen($h);
            },
            CURLOPT_WRITEFUNCTION  => function ($c, $d) use (&$body, &$too_big) {
                if ($too_big) return 0;
                $body .= $d;
                if (strlen($body) > SI_MAX_IMAGE_BYTES) { $too_big = true; return 0; }
                return strlen($d);
            },
        ]);
        $cfg = function_exists('ih_config') ? ih_config() : [];
        if (!empty($cfg['ca_bundle'])) curl_setopt($ch, CURLOPT_CAINFO, $cfg['ca_bundle']);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($too_big) { $err = 'Görsel çok büyük (en fazla 5 MB)'; return null; }
        if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '') {
            // Göreli yönlendirmeyi mutlak adrese çevir; her adım yeniden denetlenir
            if (!preg_match('#^https?://#i', $location)) {
                $pu = parse_url($url);
                $base = $pu['scheme'] . '://' . $pu['host'] . (isset($pu['port']) ? ':' . $pu['port'] : '');
                $location = $location[0] === '/' ? $base . $location : $base . '/' . ltrim($location, '/');
            }
            $url = $location;
            continue;
        }
        if ($code !== 200) { $err = 'Görsel indirilemedi (HTTP ' . $code . ')'; return null; }
        if (strpos($ctype, 'image/') !== 0) { $err = 'Adres bir görsel değil'; return null; }
        if (strlen($body) < 3000) { $err = 'Görsel çok küçük'; return null; }
        return $body;
    }
    $err = 'Çok fazla yönlendirme';
    return null;
}

/** İndirilen görseli 600x900 JPEG kapak olarak kaydeder; dosya adını döndürür (başarısızsa null) */
function si_save_cover($bytes, &$err = '') {
    if (!function_exists('imagecreatefromstring')) { $err = 'Sunucuda görsel işleme (GD) yok'; return null; }
    $info = @getimagesizefromstring($bytes);
    if (!$info || empty($info[0]) || empty($info[1])) { $err = 'Görsel okunamadı'; return null; }
    if ($info[0] * $info[1] > 25000000) { $err = 'Görsel boyutları çok büyük'; return null; }
    if ($info[0] < 100 || $info[1] < 100) { $err = 'Görsel çok küçük'; return null; }
    $im = ih_load_image($bytes);
    if (!$im) { $err = 'Görsel okunamadı'; return null; }
    $out = ih_to_600x900($im);
    if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0775, true);
    $name = 'cover_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $ok = imagejpeg($out, UPLOAD_DIR . '/' . $name, 85);
    imagedestroy($im);
    imagedestroy($out);
    if (!$ok) { $err = 'Kapak kaydedilemedi'; return null; }
    return $name;
}

/* ===================== DEĞER DÖNÜŞTÜRME ===================== */

/** "1.250,50", "1250.5", "₺ 45", "45 TL" gibi yazımlardan sayı üretir (okunamazsa null) */
function si_parse_number($raw) {
    $s = preg_replace('/[^\d,.\-]/u', '', (string)$raw);
    if ($s === '' || $s === '-' || $s === '.' || $s === ',') return null;
    $dot = strrpos($s, '.');
    $com = strrpos($s, ',');
    if ($dot !== false && $com !== false) {
        // Son görülen ayraç ondalık, diğeri binlik
        if ($com > $dot) $s = str_replace(',', '.', str_replace('.', '', $s));
        else $s = str_replace(',', '', $s);
    } elseif ($com !== false) {
        $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
    } elseif ($dot !== false) {
        // 1.250 ya da 1.250.000 binlik; 12.5 ondalık
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    }
    return is_numeric($s) ? (float)$s : null;
}

/** Excel'in bozduğu ISBN'leri toparlar: 9 haneli (baştaki 0 düşmüş ISBN-10), tireli, boşluklu yazımlar */
function si_normalize_isbn($raw) {
    $s = preg_replace('/[\s\-]/', '', trim((string)$raw));
    if ($s === '') return '';
    if (preg_match('/^\d{9}$/', $s)) $s = '0' . $s;
    return (string)ih_normalize_isbn($s);
}

/** ISBN-13'ün aranacak yazımları: ISBN-13 ve (978 önekliyse) ISBN-10 */
function si_isbn_variants($isbn13) {
    $c = [$isbn13];
    if (strpos($isbn13, '978') === 0) {
        $core = substr($isbn13, 3, 9);
        $sum = 0;
        for ($i = 0; $i < 9; $i++) $sum += (10 - $i) * (int)$core[$i];
        $d = (11 - $sum % 11) % 11;
        $c[] = $core . ($d === 10 ? 'X' : (string)$d);
    }
    return $c;
}

/** Kategori adı → id (büyük/küçük harf ve Türkçe karakter farkı gözetilmez) */
function si_category_id($name) {
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (db_fetch_all("SELECT id, name FROM categories") as $c) {
            if (!is_numeric_category_name($c['name'])) $map[ih_norm($c['name'])] = (int)$c['id'];
        }
    }
    $k = ih_norm($name);
    return $k !== '' && isset($map[$k]) ? $map[$k] : 0;
}

/** Eşleşmeyen kitaplar için "Diğer" kategorisi (yoksa oluşturulur) */
function si_other_category_id() {
    static $id = null;
    if ($id !== null) return $id;
    foreach (db_fetch_all("SELECT id, name FROM categories") as $c) {
        if (ih_norm($c['name']) === ih_norm('Diğer')) return $id = (int)$c['id'];
    }
    try {
        db_query("INSERT INTO categories (name, slug) VALUES (?, ?)", ['Diğer', 'diger']);
        return $id = (int)db_last_id();
    } catch (Throwable $e) {
        $r = db_fetch("SELECT id FROM categories WHERE slug = 'diger'");
        return $id = (int)($r['id'] ?? 0);
    }
}

/** Kondisyon metnini standart kondisyonlardan birine eşler ("cok iyi" → "Çok İyi", "sıfır" → "Yeni"); tanınmazsa '' */
function si_condition($text) {
    $k = ih_norm($text);
    if ($k === '') return '';
    if (book_is_new($text)) return BOOK_NEW_CONDITION; // yeni (sıfır) kitap; "Yeni Gibi" ikinci eldir, aşağıda eşlenir
    $guide = array_keys(condition_guide());
    foreach ($guide as $g) {
        if (ih_norm($g) === $k) return $g;
    }
    // Uzun adlar önce ("Çok İyi" içinde "İyi" de geçer)
    usort($guide, function ($a, $b) { return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'); });
    foreach ($guide as $g) {
        if (strpos(' ' . $k . ' ', ' ' . ih_norm($g) . ' ') !== false) return $g;
    }
    // Yaygın kısaltmalar
    $alias = ['orta' => 'İyi', 'kotu' => 'Zayıf', 'yipranmis' => 'Zayıf'];
    if (isset($alias[$k]) && in_array($alias[$k], $guide, true)) return $alias[$k];
    return '';
}

/** Yazar / yayınevi adını bulur, yoksa oluşturur (istek boyunca önbelleğe alır) */
function si_entity($table, $name) {
    static $cache = [];
    $name = trim(preg_replace('/\s+/u', ' ', (string)$name));
    if ($name === '') return null;
    if (!isset($cache[$table])) {
        $cache[$table] = [];
        foreach (db_fetch_all("SELECT id, name FROM {$table}") as $r) $cache[$table][tr_lower($r['name'])] = (int)$r['id'];
    }
    $k = tr_lower($name);
    if (isset($cache[$table][$k])) return $cache[$table][$k];
    db_query("INSERT INTO {$table} (name, slug) VALUES (?, ?)", [$name, unique_slug($table, $name)]);
    return $cache[$table][$k] = (int)db_last_id();
}


/** Başlık/alan metnindeki HTML varlıklarını çözer ("&quot;" gibi) */
function si_decode($v) {
    return html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** Görsel alanındaki değer NadirKitap görsel dosya adı mı? Küçük harfli adı döndürür; "image.jpg" gibi anlamsız adlar ve yol içerenler '' */
function si_image_name($v) {
    $v = strtolower(trim((string)$v));
    if ($v === '' || preg_match('#[/\\\\:?*"<>|]#', $v) || strlen($v) > 200) return '';
    if (!preg_match('/\.(jpe?g|png|webp)$/', $v)) return '';
    if (preg_match('/^(image|img|photo|foto)[\s_\-()\d]*\.[a-z]+$/', $v)) return '';
    return $v;
}

/** Görsel 1-3 değerlerinden [kapak adresi (http/https, yalnız Görsel 1), dosya adları dizisi] */
function si_image_inputs(array $r) {
    $url = '';
    $names = [];
    foreach (['image_url', 'image_2', 'image_3'] as $i => $k) {
        $v = trim((string)($r[$k] ?? ''));
        if ($v === '') continue;
        if (preg_match('#^https?://#i', $v)) { if ($i === 0) $url = $v; continue; }
        $n = si_image_name($v);
        if ($n !== '' && !in_array($n, $names, true)) $names[] = $n;
    }
    return [$url, $names];
}

/** "21x21", "19.5x27" gibi ebadı "21 x 21 cm" biçimine getirir; tanınmazsa olduğu gibi */
function si_dimensions($v) {
    $v = trim((string)$v);
    if (preg_match('/^(\d+(?:[.,]\d+)?)\s*[xX×]\s*(\d+(?:[.,]\d+)?)(\s*cm)?$/u', $v, $m)) return $m[1] . ' x ' . $m[2] . ' cm';
    return $v;
}

/**
 * Mükerrer bulunan kitabın raf kodunu ve NadirKitap görsel adlarını Excel'dekiyle doldurur (fiyat, stok, açıklamaya dokunmaz).
 * Dönüş: [güncellendi mi, not]
 */
function si_update_existing($store_id, array $ex, $shelf, array $names) {
    if (!empty($ex['_amb'])) return [false, 'aynı ad + yazar birden fazla (dükkânda ya da dosyada), raf/görsel güncellenmedi (belirsiz)'];
    $sets = [];
    $params = [];
    $what = [];
    if ($shelf !== '' && (string)($ex['shelf_code'] ?? '') !== $shelf) { $sets[] = 'shelf_code = ?'; $params[] = $shelf; $what[] = 'raf kodu'; }
    if ($names) {
        $json = json_encode($names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cur = (array)(json_decode((string)($ex['nk_image_names'] ?? ''), true) ?: []);
        if ($cur !== $names) { $sets[] = 'nk_image_names = ?'; $params[] = $json; $what[] = 'görsel adları'; }
    }
    if (!$sets) return [false, ''];
    $params[] = (int)$ex['id'];
    $params[] = (int)$store_id;
    db_query("UPDATE books SET " . implode(', ', $sets) . " WHERE id = ? AND store_id = ?", $params);
    book_touch((int)$ex['id']);
    return [true, implode(' + ', $what) . ' güncellendi'];
}

/** Aynı dükkânda kayıtlı kitabı arar: ISBN varsa ISBN (ya da açıklamaya yazılmış ISBN) ile, yoksa aynı ad + yazar ile */
function si_find_existing($store_id, $isbn, $title, $author, $title_fallback = false) {
    $store_id = (int)$store_id;
    if ($isbn !== '') {
        $vars = si_isbn_variants($isbn);
        $ph = implode(',', array_fill(0, count($vars), '?'));
        $row = db_fetch("SELECT id, title, stock, price, is_active, shelf_code, nk_image_names FROM books WHERE store_id = ? AND REPLACE(REPLACE(UPPER(isbn), '-', ''), ' ', '') IN ($ph)" . si_not_in_run_sql() . " LIMIT 1", array_merge([$store_id], $vars, [si_run_id(), $store_id]));
        if ($row) return $row;
        // ISBN başka kitapta olduğu için açıklamaya yazılmış kayıtlar ("ISBN: 978...")
        $row = db_fetch("SELECT id, title, stock, price, is_active, shelf_code, nk_image_names FROM books WHERE store_id = ? AND isbn IS NULL AND summary LIKE ?" . si_not_in_run_sql() . " LIMIT 1", [$store_id, '%ISBN: ' . $isbn . '%', si_run_id(), $store_id]);
        if ($row) return $row;
        // Raf/görsel güncelleme modunda: ISBN'siz kayıtlı aynı ad + yazar da aynı kitap sayılır (eski aktarımlarda ISBN eksik olabilir)
        if ($title_fallback && $title !== '') {
            $titles = &si_title_index($store_id);
            $c = $titles[ih_norm($title) . '|' . ih_norm($author)] ?? null;
            if ($c && trim((string)($c['isbn'] ?? '')) === '') return $c;
        }
        return null;
    }
    $titles = &si_title_index($store_id);
    return $titles[ih_norm($title) . '|' . ih_norm($author)] ?? null;
}

/** Dükkânın "ad|yazar" dizini (istek boyunca bellekte; yeni eklenenler de yazılır) */
function &si_title_index($store_id) {
    static $idx = [];
    $store_id = (int)$store_id;
    if (!isset($idx[$store_id])) {
        $idx[$store_id] = [];
        foreach (db_fetch_all("SELECT b.id, b.title, b.isbn, b.stock, b.price, b.is_active, b.shelf_code, b.nk_image_names, a.name AS author_name FROM books b LEFT JOIN authors a ON a.id = b.author_id WHERE b.store_id = ? AND b.id NOT IN (SELECT book_id FROM store_import_runs WHERE run_id = ? AND store_id = ?)", [$store_id, si_run_id(), $store_id]) as $r) {
            $k = ih_norm($r['title']) . '|' . ih_norm($r['author_name']);
            // Aynı ad + yazar dükkânda birden fazlaysa belirsizdir (raf/görsel güncellemesi yapılmaz)
            if (isset($idx[$store_id][$k])) $idx[$store_id][$k]['_amb'] = true;
            else $idx[$store_id][$k] = $r;
        }
    }
    return $idx[$store_id];
}

/**
 * Tek satırı işler. $o: seçenekler (default_category_id, dup_mode 'skip'|'stock', lookup, is_active, default_stock, default_condition)
 * Dönüş: ['status' => 'added'|'stock'|'skipped'|'error', 'message' => ..., 'id' => ?, 'lookup_used' => bool, 'limit_hit' => bool]
 * Kitap HER ZAMAN $store_id dükkânına eklenir.
 */
function si_process_row($store_id, array $r, array $o) {
    $store_id = (int)$store_id;
    $res = ['status' => 'error', 'message' => '', 'id' => null, 'lookup_used' => false, 'limit_hit' => false];
    $cl = function ($v, $max) { return mb_substr(trim(preg_replace('/\s+/u', ' ', si_decode($v))), 0, $max, 'UTF-8'); };

    $isbn_raw = trim((string)($r['isbn'] ?? ''));
    $isbn = si_normalize_isbn($isbn_raw);
    $notes = [];
    if ($isbn_raw !== '' && $isbn === '') {
        // Kitap adı varsa kitap ISBN'siz eklenir (NadirKitap listelerinde "-", "987-6543" gibi bozuk ISBN'ler çok); ad da yoksa hata
        if (trim((string)($r['title'] ?? '')) === '') { $res['message'] = 'Geçersiz ISBN/barkod: ' . mb_substr($isbn_raw, 0, 30, 'UTF-8'); return $res; }
        $notes[] = 'geçersiz ISBN yok sayıldı: ' . mb_substr($isbn_raw, 0, 30, 'UTF-8');
    }

    $title  = $cl($r['title'] ?? '', 250);
    $author = $cl($r['author'] ?? '', 120);
    $publisher = $cl($r['publisher'] ?? '', 120);
    $price_raw = trim((string)($r['price'] ?? ''));
    $price = si_parse_number($price_raw);
    if ($price === null || $price <= 0) { $res['message'] = $price_raw === '' ? 'Fiyat yok' : 'Hatalı fiyat: ' . mb_substr($price_raw, 0, 30, 'UTF-8'); return $res; }
    if ($price > 1000000) { $res['message'] = 'Fiyat çok büyük: ' . mb_substr($price_raw, 0, 30, 'UTF-8'); return $res; }
    $price = round($price, 2);
    $old_price = si_parse_number($r['old_price'] ?? '');
    $old_price = ($old_price !== null && $old_price > $price && $old_price <= 1000000) ? round($old_price, 2) : null;
    $stock_raw = trim((string)($r['stock'] ?? ''));
    $stock_n = si_parse_number($stock_raw);
    if ($stock_raw !== '' && $stock_n === null) { $res['message'] = 'Hatalı stok: ' . mb_substr($stock_raw, 0, 30, 'UTF-8'); return $res; }
    $stock = $stock_n === null ? max(0, (int)($o['default_stock'] ?? 1)) : (int)max(0, min(100000, round($stock_n)));

    // Ad olmadan yalnızca ISBN'li satır, ISBN aramasıyla tamamlanabilir; ISBN'siz satırda ad şart
    $will_lookup = !empty($o['lookup']) && $isbn !== '';
    if ($title === '' && !$will_lookup) { $res['message'] = $isbn === '' ? 'Kitap adı yok' : 'Kitap adı yok (ISBN ile arama kapalı)'; return $res; }
    if ($title !== '' && mb_strlen($title, 'UTF-8') < 2) { $res['message'] = 'Kitap adı çok kısa'; return $res; }

    // Görsel alanları: adres ise kapak indirilir, dosya adıysa nk_image_names'e yazılır (Toplu Görsel ile eşleşir)
    [$image_url, $nk_names] = si_image_inputs($r);
    $shelf = $cl($r['shelf_code'] ?? '', 60);

    // Mükerrer: aynı dükkânda aynı ISBN (ya da ISBN yoksa aynı ad + yazar)
    $ex = ($isbn !== '' || $title !== '') ? si_find_existing($store_id, $isbn, $title, $author, !empty($o['update_existing'])) : null;
    if ($ex) {
        // Dosyada aynı kitap birden fazla nüsha olarak geçiyor ve dükkânda zaten var: ilk satır mevcut kitapla eşleşir, sonrakiler belirsiz olduğu için atlanır
        if ((int)($r['dupn'] ?? 0) >= 2) {
            return ['status' => 'skipped', 'id' => (int)$ex['id'], 'lookup_used' => false, 'limit_hit' => false, 'upd' => false, 'copy' => true,
                'message' => 'Dosyada birden fazla nüsha, dükkânda zaten var (atlandı): "' . $ex['title'] . '"'];
        }
        // İsteğe bağlı: raf kodu ve görsel adlarını Excel'deki bilgilerle doldur (atla/stok seçiminden bağımsız)
        $upd = false;
        $upd_note = '';
        if (!empty($o['update_existing']) && ($shelf !== '' || $nk_names)) {
            if (!empty($r['dupf'])) $ex['_amb'] = true; // dosyada aynı ad + yazar birden fazla geçiyor
            [$upd, $upd_note] = si_update_existing($store_id, $ex, $shelf, $nk_names);
            if ($upd && $isbn === '') {
                $idx = &si_title_index($store_id);
                $k = ih_norm($title) . '|' . ih_norm($author);
                if (isset($idx[$k])) {
                    if ($shelf !== '') $idx[$k]['shelf_code'] = $shelf;
                    if ($nk_names) $idx[$k]['nk_image_names'] = json_encode($nk_names, JSON_UNESCAPED_UNICODE);
                }
                unset($idx);
            }
        }
        $upd_msg = $upd_note !== '' ? ' • ' . $upd_note : '';
        if (($o['dup_mode'] ?? 'skip') === 'stock' && $stock > 0) {
            $react = !(int)$ex['is_active'] && (float)$ex['price'] > 0 && !empty($o['is_active']);
            // Artış veritabanında yapılır (aynı dosyada tekrar eden satırların artışları kaybolmasın)
            db_query("UPDATE books SET stock = CASE WHEN stock + ? > 100000 THEN 100000 ELSE stock + ? END" . ($react ? ', is_active = 1' : '') . " WHERE id = ? AND store_id = ?", [$stock, $stock, (int)$ex['id'], $store_id]);
            $old_stock = (int)$ex['stock'];
            $new_stock = (int)(db_fetch("SELECT stock FROM books WHERE id = ?", [(int)$ex['id']])['stock'] ?? 0);
            $old_stock = $new_stock - $stock;
            if ($isbn === '') {
                $idx = &si_title_index($store_id);
                $k = ih_norm($title) . '|' . ih_norm($author);
                if (isset($idx[$k])) { $idx[$k]['stock'] = $new_stock; if ($react) $idx[$k]['is_active'] = 1; }
            }
            book_touch((int)$ex['id']);
            return ['status' => 'stock', 'id' => (int)$ex['id'], 'lookup_used' => false, 'limit_hit' => false, 'upd' => $upd,
                'message' => 'Zaten kayıtlı: "' . $ex['title'] . '" — stok ' . $old_stock . ' + ' . $stock . ' = ' . $new_stock . $upd_msg];
        }
        if ($upd) {
            return ['status' => 'updated', 'id' => (int)$ex['id'], 'lookup_used' => false, 'limit_hit' => false, 'upd' => true,
                'message' => 'Zaten kayıtlı: "' . $ex['title'] . '"' . $upd_msg];
        }
        return ['status' => 'skipped', 'id' => (int)$ex['id'], 'lookup_used' => false, 'limit_hit' => false, 'upd' => false,
            'message' => 'Zaten kayıtlı (atlandı): "' . $ex['title'] . '"' . $upd_msg];
    }

    // Kategori: Excel'deki ad birebir → Excel'deki ada/kitap adına en yakın kategori (NadirKitap'taki "Edebiyat > Roman" gibi yollar dahil)
    // → seçilen varsayılan → "Diğer"
    $xcat = trim((string)($r['category'] ?? ''));
    $category_id = si_category_id($xcat);
    $cat_note = '';
    if (!$category_id && function_exists('guess_category') && ($g = guess_category($xcat, (string)($r['summary'] ?? ''), $title))) {
        $category_id = (int)$g[0];
        $cat_note = ' • kategori: ' . $g[1];
    }
    if (!$category_id) {
        $category_id = (int)($o['default_category_id'] ?? 0);
        if (!$category_id || !db_fetch("SELECT id FROM categories WHERE id = ?", [$category_id])) $category_id = si_other_category_id();
        if ($xcat !== '') $cat_note = ' • kategori "' . mb_substr($xcat, 0, 40, 'UTF-8') . '" eşleşmedi';
    }
    if (!$category_id) { $res['message'] = 'Kategori bulunamadı'; return $res; }

    $cond = si_condition($r['condition'] ?? '');
    $cond_note = '';
    if ($cond === '' && trim((string)($r['condition'] ?? '')) !== '') $cond_note = ' • kondisyon tanınmadı';
    if ($cond === '') $cond = in_array($o['default_condition'] ?? '', book_condition_choices(), true) ? $o['default_condition'] : '';

    $pages = (int)si_parse_number($r['pages'] ?? '');
    $year = (int)si_parse_number($r['year'] ?? '');
    if ($year < 1000 || $year > (int)date('Y') + 1) $year = 0;
    if ($pages <= 1 || $pages > 20000) $pages = 0; // "01" gibi anlamsız küçük değerler boş sayılır
    // Açıklama 1-4 birleştirilir; Özellik ("[İmzalı]" gibi) sona eklenir
    $sum_parts = [];
    foreach (['summary', 'summary2', 'summary3', 'summary4'] as $sk) {
        $sv = trim(si_decode($r[$sk] ?? ''));
        if ($sv !== '' && !in_array($sv, $sum_parts, true)) $sum_parts[] = $sv;
    }
    $feature = $cl($r['feature'] ?? '', 200);
    if ($feature !== '') $sum_parts[] = 'Özellik: ' . $feature;
    $summary = mb_substr(implode("\n", $sum_parts), 0, 5000, 'UTF-8');
    // NadirKitap sütunları (api/nkapp ile aynı birleştirme: çevirmen / hazırlayan " / " ile)
    $tp = array_values(array_unique(array_filter([$cl($r['translator'] ?? '', 150), $cl($r['preparer'] ?? '', 150)], 'strlen')));
    $translator = $tp ? mb_substr(implode(' / ', $tp), 0, 150, 'UTF-8') : '';
    $publish_place = $cl($r['publish_place'] ?? '', 100);
    $dimensions = mb_substr(si_dimensions($cl($r['dimensions'] ?? '', 60)), 0, 60, 'UTF-8');
    $language = $cl($r['language'] ?? '', 60);
    $cover_type = $cl($r['cover_type'] ?? '', 100);

    // ISBN ile bilgi/kapak tamamlama (saatlik sınırlı)
    $d = null;
    if ($will_lookup) {
        $limit = si_hourly_limit();
        $used = si_lookups_last_hour($store_id);
        if ($limit <= 0) {
            $res['limit_hit'] = true;
            $notes[] = 'ISBN ile arama bu sitede kapalı';
        } elseif ($used >= $limit) {
            $res['limit_hit'] = true;
            $notes[] = 'saatlik ISBN arama sınırı (' . $limit . ') doldu, bilgi tamamlanmadı';
        } else {
            si_lookup_record($store_id);
            $res['lookup_used'] = true;
            ih_set_deadline(30);
            try { $d = ih_lookup($isbn); } catch (Throwable $e) { $d = null; }
            if (!$d || empty($d['ok'])) { $d = null; $notes[] = 'ISBN ile bilgi bulunamadı'; }
        }
    }
    if ($d) {
        if ($title === '') $title = $cl($d['title'] ?? '', 250);
        if ($author === '') $author = $cl($d['author'] ?? '', 120);
        if ($publisher === '') $publisher = $cl($d['publisher'] ?? '', 120);
        if (!$pages && !empty($d['pages'])) $pages = (int)$d['pages'];
        if (!$year && !empty($d['year'])) { $y = (int)$d['year']; if ($y >= 1000 && $y <= (int)date('Y') + 1) $year = $y; }
        if ($summary === '' && !empty($d['summary'])) $summary = mb_substr(trim((string)$d['summary']), 0, 5000, 'UTF-8');
    }
    if ($title === '' || mb_strlen($title, 'UTF-8') < 2) { $res['message'] = 'Kitap adı yok ve ISBN ile bulunamadı'; return $res; }
    // Ad ISBN aramasıyla tamamlandıysa mükerrer kontrol ISBN ile zaten yapıldı

    // ISBN tekliği: aynı ISBN başka dükkânda ya da Yeniçeri'de kayıtlıysa ISBN açıklamaya yazılır (satici/kitap.php ile aynı kural)
    $isbn_col = $isbn;
    if ($isbn !== '') {
        $vars = si_isbn_variants($isbn);
        $ph = implode(',', array_fill(0, count($vars), '?'));
        $dup = db_fetch("SELECT id FROM books WHERE REPLACE(REPLACE(UPPER(isbn), '-', ''), ' ', '') IN ($ph) LIMIT 1", $vars);
        if ($dup) {
            if (stripos($summary, $isbn) === false) $summary = trim($summary . "\nISBN: " . $isbn);
            $isbn_col = '';
            $notes[] = 'ISBN başka kayıtta olduğu için açıklamaya yazıldı';
        }
    }

    // Kapak: önce Excel'deki görsel, olmazsa ISBN aramasının bulduğu adresler
    $cover = 'book_placeholder.svg';
    $urls = [];
    if ($image_url !== '') $urls[] = $image_url;
    if ($d && !empty($d['covers'])) {
        foreach ($d['covers'] as $cv) {
            $u = is_array($cv) ? ($cv['url'] ?? '') : (string)$cv;
            if ($u !== '') $urls[] = $u;
        }
    }
    $img_err = '';
    foreach (array_slice(array_values(array_unique($urls)), 0, 3) as $u) {
        $e1 = '';
        $bytes = si_fetch_image($u, $e1);
        if ($bytes === null) { $img_err = $img_err ?: $e1; continue; }
        $e2 = '';
        $f = si_save_cover($bytes, $e2);
        if ($f) { $cover = $f; $img_err = ''; break; }
        $img_err = $img_err ?: $e2;
    }
    if ($cover === 'book_placeholder.svg' && $image_url !== '' && $img_err !== '') $notes[] = 'görsel alınamadı: ' . $img_err;
    if ($nk_names) $notes[] = count($nk_names) . ' görsel adı kaydedildi (Toplu Görsel ile eşleşir)';

    db_query("INSERT INTO books (title, isbn, author_id, publisher_id, category_id, price, old_price, stock, pages, year, summary, cover_image, is_active,
              shelf_code, condition_text, store_id, translator, publish_place, dimensions, language, cover_type, nk_image_names) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
        $title, $isbn_col ?: null, si_entity('authors', $author), si_entity('publishers', $publisher), $category_id,
        $price, $old_price, $stock, $pages ?: null, $year ?: null, $summary ?: null, $cover, !empty($o['is_active']) ? 1 : 0,
        $shelf ?: null, $cond ?: null, $store_id,
        $translator ?: null, $publish_place ?: null, $dimensions ?: null, $language ?: null, $cover_type ?: null,
        $nk_names ? json_encode($nk_names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
    ]);
    $book_id = (int)db_last_id();
    book_refresh_slug($book_id);
    book_touch($book_id);
    // Bu yüklemede eklenen kitap kaydedilir: aynı yüklemedeki sonraki satırlar (ayrı nüshalar) mükerrer sayılmaz
    db_query("INSERT INTO store_import_runs (run_id, store_id, book_id, created_at) VALUES (?, ?, ?, ?)", [si_run_id(), $store_id, $book_id, gmdate('Y-m-d H:i:s')]);
    if (mt_rand(1, 50) === 1) db_query("DELETE FROM store_import_runs WHERE created_at < ?", [gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);

    return ['status' => 'added', 'upd' => false, 'id' => $book_id, 'lookup_used' => $res['lookup_used'], 'limit_hit' => $res['limit_hit'],
        'message' => 'Eklendi: "' . $title . '"' . ($cover !== 'book_placeholder.svg' ? ' (kapaklı)' : '') . $cat_note . $cond_note . ($notes ? ' • ' . implode(' • ', $notes) : '')];
}
