<?php
/**
 * ZİYARET / TRAFİK KAYDI (raporlama için)
 * - Her vitrin sayfası açılışı 'view', sepete ekleme 'cart_add' olarak analytics_events tablosuna yazılır.
 * - Zamanlar UTC olarak yazılır (siparişlerdeki CURRENT_TIMESTAMP ile aynı); raporlar Türkiye saatine (UTC+3) çevirir.
 * - Kişisel veri (IP, isim) tutulmaz: ziyaretçi ve oturum, rastgele çerezlerin özetiyle (hash) tanınır.
 * - Oturum (ziyaret) 30 dakika hareketsizlikten sonra biter; sayfada kalma süresi çıkışta track.php'ye gönderilir.
 * - Yönetici ve satıcı oturumları ile arama motoru botları sayılmaz.
 */
if (!defined('SITE_URL')) exit;

/*
 * GÜVENLİK / MALİYET SİGORTALARI
 * - ANALYTICS_ENABLED=0 ortam değişkeni ile kayıt tamamen kapatılabilir (acil durum anahtarı).
 * - Dakikada site genelinde ANALYTICS_MAX_PER_MINUTE'den fazla görüntüleme varsa (bot/saldırı) kayıt durur.
 * - Aynı oturum dakikada ANALYTICS_MAX_PER_SESSION_MINUTE'den fazla kayıt yazamaz.
 * - Tablo ANALYTICS_MAX_ROWS satırı aşarsa en eski kayıtlar silinir; disk dolmaz.
 * - ANALYTICS_RETENTION_DAYS günden (varsayılan 400; raporlardaki 'Son 1 yıl' için) eski kayıtlar silinir. Temizlik saatte en fazla bir kez, istek bittikten
 *   sonra ve küçük parçalar hâlinde (her parça ayrı kısa işlem, toplam ~0,5 sn) çalışır; hiçbir isteği uzun süre kilitlemez.
 * - Tablo/indeks oluşturma artık her istekte değil, yalnızca tablo yokken çalışır (SQLite yazma kilidi).
 */
define('ANALYTICS_ENABLED', getenv('ANALYTICS_ENABLED') === false ? true : (getenv('ANALYTICS_ENABLED') !== '0'));
define('ANALYTICS_MAX_PER_MINUTE', max(50, (int)(getenv('ANALYTICS_MAX_PER_MINUTE') ?: 600)));
define('ANALYTICS_MAX_PER_SESSION_MINUTE', max(5, (int)(getenv('ANALYTICS_MAX_PER_SESSION_MINUTE') ?: 40)));
define('ANALYTICS_MAX_ROWS', max(10000, (int)(getenv('ANALYTICS_MAX_ROWS') ?: 1000000)));
define('ANALYTICS_RETENTION_DAYS', max(7, (int)(getenv('ANALYTICS_RETENTION_DAYS') ?: 400)));
define('ANALYTICS_PRUNE_INTERVAL', 3600);   // temizlik en fazla saatte bir
define('ANALYTICS_PRUNE_RETRY', 120);       // iş bitmediyse 2 dk sonra devam
define('ANALYTICS_PRUNE_BATCH', 2000);      // tek DELETE'te en fazla satır

function analytics_ensure_schema() {
    global $pdo;
    try {
        $pdo->query("SELECT 1 FROM analytics_events LIMIT 1");
        return; // tablo var, dokunma
    } catch (Throwable $e) {
        // tablo yok, oluştur
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS analytics_events (id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT NOT NULL, page_type TEXT, book_id INTEGER, store_id INTEGER, visitor_hash TEXT, session_hash TEXT, referrer_host TEXT, duration_sec INTEGER DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ae_created ON analytics_events(created_at);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ae_book ON analytics_events(book_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ae_store ON analytics_events(store_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ae_session ON analytics_events(session_hash);");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS analytics_events (id INT AUTO_INCREMENT PRIMARY KEY, event_type VARCHAR(20) NOT NULL, page_type VARCHAR(20) NULL, book_id INT NULL, store_id INT NULL, visitor_hash CHAR(40) NULL, session_hash CHAR(40) NULL, referrer_host VARCHAR(120) NULL, duration_sec INT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_ae_created (created_at), INDEX idx_ae_book (book_id), INDEX idx_ae_store (store_id), INDEX idx_ae_session (session_hash)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
    }
}
if (ANALYTICS_ENABLED) {
    try { analytics_ensure_schema(); } catch (Throwable $e) { /* raporlama sayfayı bozmasın */ }
    // Raporlar sayfası için kapsayan indeks (tarih aralığı sorguları tabloya hiç gitmeden indeksten okunur; ~2,5 kat hızlı).
    // Bir kez kurulur; ayar bayrağıyla her istekte tekrar denenmez.
    try {
        if (setting('ae_cover_idx', '') !== '1') {
            global $pdo;
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ae_cover ON analytics_events(created_at, event_type, visitor_hash, session_hash, store_id, referrer_host, duration_sec, page_type, book_id)");
            } elseif (!$pdo->query("SHOW INDEX FROM analytics_events WHERE Key_name = 'idx_ae_cover'")->fetch()) {
                $pdo->exec("CREATE INDEX idx_ae_cover ON analytics_events(created_at, event_type, visitor_hash, session_hash, store_id, referrer_host)");
            }
            db_query("DELETE FROM settings WHERE setting_key = 'ae_cover_idx'");
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('ae_cover_idx', '1')");
        }
    } catch (Throwable $e) { /* indeks kurulamazsa raporlar yine çalışır */ }
    // idx_ae_created (created_at) gereksiz: idx_ae_cover aynı sütunla başlıyor, created_at aralığı/sıralaması kullanan her sorgu
    // onu kullanabilir. Yalnızca kapsayan indeksin var olduğu doğrulanınca ve bir kez silinir (her ziyarette yazma maliyeti, ~30 MB).
    try {
        if (setting('ae_cover_idx', '') === '1' && setting('ae_created_idx_dropped', '') !== '1') {
            global $pdo;
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'idx_ae_cover'")->fetchColumn()) {
                    $pdo->exec("DROP INDEX IF EXISTS idx_ae_created");
                    analytics_set_setting('ae_created_idx_dropped', '1');
                }
            } elseif ($pdo->query("SHOW INDEX FROM analytics_events WHERE Key_name = 'idx_ae_cover'")->fetch()) {
                if ($pdo->query("SHOW INDEX FROM analytics_events WHERE Key_name = 'idx_ae_created'")->fetch()) {
                    $pdo->exec("DROP INDEX idx_ae_created ON analytics_events");
                }
                analytics_set_setting('ae_created_idx_dropped', '1');
            }
        }
    } catch (Throwable $e) { /* silinemezse yalnızca biraz yer kaplar */ }
}

/** Ayar satırını yazar (var olan kalıp: sil + ekle). */
function analytics_set_setting($key, $value) {
    db_query("DELETE FROM settings WHERE setting_key = ?", [$key]);
    db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, (string)$value]);
}

/**
 * Yazma sigortası: bu istek için kayıt açılabilir mi?
 * $session_hash verilirse oturum başına sınır da denetlenir.
 */
function analytics_write_allowed($session_hash = null) {
    if (!ANALYTICS_ENABLED) {
        return false;
    }
    try {
        $since = gmdate('Y-m-d H:i:s', time() - 60);
        $row = db_fetch("SELECT COUNT(*) AS c FROM analytics_events WHERE created_at >= ?", [$since]);
        if ((int)($row['c'] ?? 0) >= ANALYTICS_MAX_PER_MINUTE) {
            return false; // site geneli dakikalık tavan: bot dalgası / saldırı
        }
        if ($session_hash !== null) {
            $row = db_fetch("SELECT COUNT(*) AS c FROM analytics_events WHERE session_hash = ? AND created_at >= ?", [$session_hash, $since]);
            if ((int)($row['c'] ?? 0) >= ANALYTICS_MAX_PER_SESSION_MINUTE) {
                return false; // tek oturumdan aşırı istek
            }
        }
    } catch (Throwable $e) {
        return false; // şüphede kayıt yazma
    }
    return true;
}

/**
 * Saf fonksiyon (birim testli): sayı tavanı aşıldıysa silinecek en eski satır sayısı (%10 pay: her seferinde silmesin).
 */
function analytics_prune_excess($count, $max_rows) {
    $count = (int)$count;
    $max_rows = (int)$max_rows;
    if ($count <= $max_rows) return 0;
    return $count - $max_rows + (int)($max_rows * 0.1);
}

/**
 * Saf fonksiyon (birim testli): temizlik zamanı geldi mi? $next_at: ayarda saklanan "en erken sonraki çalışma" (unix zamanı, boş olabilir).
 */
function analytics_prune_due($next_at, $now) {
    $next_at = (string)$next_at;
    if ($next_at === '' || !ctype_digit($next_at)) return true;
    return (int)$now >= (int)$next_at;
}

/**
 * Tek parça silme: koşula uyan en eski en fazla $batch satır ($order: indeksli sütun, sıralama indeksten okunur).
 * SQLite'ta DELETE ... LIMIT olmadığı için rowid alt sorgusu; MySQL alt sorguda LIMIT desteklemediği için DELETE ... LIMIT.
 */
function analytics_delete_batch($where, array $params, $order, $batch) {
    global $pdo;
    $batch = max(1, (int)$batch);
    $order = $order === 'created_at' ? 'created_at' : 'id';
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return db_query("DELETE FROM analytics_events WHERE id IN (SELECT id FROM analytics_events WHERE {$where} ORDER BY {$order} LIMIT {$batch})", $params)->rowCount();
    }
    return db_query("DELETE FROM analytics_events WHERE {$where} ORDER BY {$order} LIMIT {$batch}", $params)->rowCount();
}

/**
 * Eski kayıtları siler: önce ANALYTICS_RETENTION_DAYS günden eskiler, sonra satır tavanını aşan en eskiler.
 * Küçük parçalar hâlinde; $max_seconds dolunca durur. Dönüş: iş bitmediyse true (kısa süre sonra devam edilir).
 */
function analytics_prune($max_seconds = 0.5, $batch = ANALYTICS_PRUNE_BATCH) {
    $t0 = microtime(true);
    try {
        $cutoff = gmdate('Y-m-d H:i:s', time() - ANALYTICS_RETENTION_DAYS * 86400);
        while (analytics_delete_batch("created_at < ?", [$cutoff], 'created_at', $batch) >= $batch) {
            if (microtime(true) - $t0 > $max_seconds) return true;
        }
        // Sayı tavanı: kimlikler artan olduğundan MAX-MIN+1 satır sayısının üst sınırıdır; altındaysa pahalı COUNT(*) gerekmez
        $b = db_fetch("SELECT MIN(id) AS mn, MAX(id) AS mx FROM analytics_events");
        if (!$b || $b['mx'] === null || (int)$b['mx'] - (int)$b['mn'] + 1 <= ANALYTICS_MAX_ROWS) {
            return false;
        }
        $excess = analytics_prune_excess((int)(db_fetch("SELECT COUNT(*) AS c FROM analytics_events")['c'] ?? 0), ANALYTICS_MAX_ROWS);
        if ($excess <= 0) return false;
        $edge = db_fetch("SELECT id FROM analytics_events ORDER BY id ASC LIMIT 1 OFFSET " . (int)$excess);
        if (!$edge || !isset($edge['id'])) return false;
        while (analytics_delete_batch("id < ?", [(int)$edge['id']], 'id', $batch) >= $batch) {
            if (microtime(true) - $t0 > $max_seconds) return true;
        }
    } catch (Throwable $e) {
    }
    return false;
}

/**
 * Temizliği gerekiyorsa istek bittikten sonra çalıştırmak üzere sıraya koyar. Karar önbellekteki ayardan okunur (ek sorgu yok);
 * zamanı gelince önce bir sonraki zaman yazılır (aynı anda gelen istekler tekrar başlatmasın).
 */
function analytics_maybe_schedule_prune() {
    static $scheduled = false;
    if ($scheduled || !analytics_prune_due(setting('ae_prune_next', ''), time())) {
        return;
    }
    $scheduled = true;
    try {
        analytics_set_setting('ae_prune_next', (string)(time() + ANALYTICS_PRUNE_INTERVAL));
    } catch (Throwable $e) {
        return;
    }
    register_shutdown_function(function () {
        $more = analytics_prune();
        if ($more) {
            try { analytics_set_setting('ae_prune_next', (string)(time() + ANALYTICS_PRUNE_RETRY)); } catch (Throwable $e) {}
        }
    });
}

/*
 * RAPOR ÖNBELLEĞİ: Raporlar sayfasının hesapladığı sonuçlar (dönem + dükkân + görünüm) 10 dakika dosyada saklanır.
 * Klasör: veritabanının yanındaki kalıcı disk (/var/data/cache/reports), site kökünün dışında. Veritabanı site kökündeyse
 * (yerel kurulum) sistemin geçici klasörü kullanılır. "Yenile" bağlantısı (yenile=1) önbelleği atlayıp yeniden hesaplar.
 */
define('REPORTS_CACHE_TTL', 600);

/** Saf fonksiyon (birim testli): rapor önbellek anahtarı; aynı filtreler her zaman aynı anahtarı, farklı filtreler farklı anahtarı verir. */
function reports_cache_key(array $parts) {
    ksort($parts);
    return 'r1_' . sha1(json_encode($parts));
}

function reports_cache_dir() {
    $data = dirname(SQLITE_PATH);
    $root = realpath(__DIR__);
    $data_real = realpath($data) ?: $data;
    if ($root !== false && strpos(rtrim($data_real, '/') . '/', rtrim($root, '/') . '/') === 0) {
        return rtrim(sys_get_temp_dir(), '/') . '/nk_reports_cache';
    }
    return $data . '/cache/reports';
}

/** Saf fonksiyon (birim testli): önbellek kaydı hâlâ geçerli mi? */
function reports_cache_fresh($saved_at, $now, $ttl = REPORTS_CACHE_TTL) {
    return is_int($saved_at) && $saved_at <= $now && ($now - $saved_at) < $ttl;
}

/** Geçerli önbellek kaydını döndürür: ['at' => unix zamanı, 'data' => dizi] ya da null */
function reports_cache_get($key, $ttl = REPORTS_CACHE_TTL) {
    $file = reports_cache_dir() . '/' . preg_replace('/[^a-z0-9_]/', '', $key) . '.cache';
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return null;
    $entry = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($entry) || !isset($entry['at'], $entry['data']) || !is_array($entry['data'])) return null;
    return reports_cache_fresh($entry['at'], time(), $ttl) ? $entry : null;
}

/** Sonucu atomik olarak yazar (önce geçici dosya, sonra rename); arada bir 1 günden eski önbellek dosyalarını siler. */
function reports_cache_put($key, array $data) {
    $dir = reports_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;
    $file = $dir . '/' . preg_replace('/[^a-z0-9_]/', '', $key) . '.cache';
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, serialize(['at' => time(), 'data' => $data]), LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    if (mt_rand(1, 20) === 1) {
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && @filemtime($f) < time() - 86400) @unlink($f);
        }
    }
    return true;
}

/**
 * Bu istek sayılmalı mı? (bot, yönetici, satıcı değilse)
 */
function analytics_should_track() {
    if (!ANALYTICS_ENABLED) {
        return false;
    }
    if (isset($_SESSION['admin_user']) || isset($_SESSION['store_user'])) {
        return false;
    }
    if (defined('NK_BOT_REQUEST')) {
        return false; // config.php bu isteği bot olarak tanıdı (oturum da açılmadı)
    }
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (function_exists('nk_is_crawler') && nk_is_crawler($ua)) {
        return false; // bilinen botlar (_bot.php): ör. GeedoShopProductFinder, Bytespider, PetalBot
    }
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|telegram|preview|curl|wget|python|java\/|headless|lighthouse|monitor|uptime/i', $ua)) {
        return false;
    }
    return true;
}

/**
 * Ziyaretçi (1 yıl) ve oturum (30 dk hareketsizlik) çerezlerini hazırlar; özetlerini döndürür
 */
function analytics_ids() {
    static $ids = null;
    if ($ids !== null) {
        return $ids;
    }
    $secure = (strpos(SITE_URL, 'https://') === 0);
    $vid = $_COOKIE['yk_vid'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $vid)) {
        $vid = bin2hex(random_bytes(16));
    }
    $sid = $_COOKIE['yk_sid'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
        $sid = bin2hex(random_bytes(16));
    }
    if (!headers_sent()) {
        setcookie('yk_vid', $vid, ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        setcookie('yk_sid', $sid, ['expires' => time() + 1800, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    }
    $ids = ['visitor' => sha1('v' . $vid), 'session' => sha1('s' . $sid)];
    return $ids;
}

/**
 * Kaynak alan adını okunur ada çevirir. NULL/boş = referer yok, '(site)' = site içi gezinme.
 */
function analytics_ref_label($host) {
    $h = strtolower(trim((string)$host));
    if ($h === '') {
        return 'Doğrudan (adres yazıldı / uygulama içi bağlantı)';
    }
    if ($h === '(site)') {
        return 'Site içi gezinme';
    }
    $h = preg_replace('/^(www|m|l|lm|mobile)\./', '', $h);
    if (preg_match('/(^|\.)google\./', $h) || $h === 'googleadservices.com') return 'Google';
    if (preg_match('/(^|\.)instagram\.com$/', $h)) return 'Instagram';
    if (preg_match('/(^|\.)(facebook\.com|fb\.com|fb\.me|fb\.watch)$/', $h)) return 'Facebook';
    if (preg_match('/(^|\.)(t\.co|x\.com|twitter\.com)$/', $h)) return 'X (Twitter)';
    if (preg_match('/(^|\.)bing\.com$/', $h)) return 'Bing';
    if (preg_match('/(^|\.)yandex\./', $h)) return 'Yandex';
    if (preg_match('/(^|\.)duckduckgo\.com$/', $h)) return 'DuckDuckGo';
    if (preg_match('/(^|\.)nadirkitap\.com$/', $h)) return 'NadirKitap';
    if (preg_match('/(^|\.)(whatsapp\.com|wa\.me)$/', $h)) return 'WhatsApp';
    if (preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', $h)) return 'YouTube';
    if (preg_match('/(^|\.)(tiktok\.com)$/', $h)) return 'TikTok';
    if (preg_match('/(^|\.)(t\.me|telegram\.org)$/', $h)) return 'Telegram';
    if (preg_match('/(^|\.)pinterest\./', $h)) return 'Pinterest';
    return $h;
}

/** Kaydedilebilecek sayfa türleri (track.php gelen değeri buna göre doğrular). */
const ANALYTICS_PAGE_TYPES = ['home', 'category', 'detail', 'store', 'checkout', 'blog', 'contact', 'legal', 'author'];

/**
 * Saf fonksiyon (birim testli): kaynak (referer) adresinden kaydedilecek alan adı. '' = doğrudan, '(site)' = site içi gezinme.
 * $own_hosts: sitenin kendi alan adları (eski ve yeni adres; www'siz karşılaştırılır).
 */
function analytics_referrer_host($referrer, array $own_hosts) {
    $ref = parse_url((string)$referrer, PHP_URL_HOST);
    if (!is_string($ref) || $ref === '') return '';
    $bare = preg_replace('/^www\./i', '', $ref);
    foreach ($own_hosts as $h) {
        if ($h !== '' && strcasecmp($bare, preg_replace('/^www\./i', '', (string)$h)) === 0) return '(site)';
    }
    return substr(strtolower($ref), 0, 120);
}

/**
 * Sayfa görüntülemesini KAYDA HAZIRLAR (veritabanına yazmaz; ziyaretçi/oturum çerezlerini koyar, HTML'den ÖNCE çağrılmalı).
 * Kayıt, sayfa tarayıcıda açılıp JavaScript çalışınca track_script()'in gönderdiği istekle (track.php, a=view) yazılır.
 * Böylece kendini tarayıcı gibi gösteren ama JavaScript çalıştırmayan tarayıcı botları (her istekte yeni "ziyaretçi")
 * istatistiğe girmez ve veritabanına yazmaz.
 * $page_type: ANALYTICS_PAGE_TYPES içinden
 */
function track_view($page_type, $book_id = null, $store_id = null) {
    $GLOBALS['yk_track_view'] = null;
    if (!analytics_should_track() || !in_array($page_type, ANALYTICS_PAGE_TYPES, true)) {
        return 0;
    }
    // Çerezler sayfayla birlikte gelsin (görüntüleme isteği yarıda kalsa da aynı ziyaretçi/oturum sayılır, sepet bildirimi kaybolmaz).
    // JavaScript çalıştırmayan botlar çerezi alır ama a=view göndermediği için veritabanına hiçbir şey yazılmaz.
    try { analytics_ids(); } catch (Throwable $e) {}
    $GLOBALS['yk_track_view'] = ['p' => $page_type, 'b' => (int)$book_id, 's' => (int)$store_id];
    return 0;
}

/**
 * Görüntüleme kaydını yazar (track.php çağırır). Dönüş: yeni kaydın kimliği ya da 0.
 */
function analytics_record_view($page_type, $book_id, $store_id, $referrer) {
    if (!analytics_should_track() || !in_array($page_type, ANALYTICS_PAGE_TYPES, true)) {
        return 0;
    }
    try {
        $ids = analytics_ids();
        if (!analytics_write_allowed($ids['session'])) {
            return 0;
        }
        $own = [(string)parse_url(SITE_URL, PHP_URL_HOST), (string)($_SERVER['HTTP_HOST'] ?? ''), 'yenicerikitabevi.com', 'kitaplarinefendisi.com'];
        $ref = analytics_referrer_host($referrer, $own);
        $book_id = (int)$book_id;
        $store_id = (int)$store_id;
        if ($book_id > 0) {
            // Kitap kimliği istemciden geliyor: gerçek bir kitap mı, dükkânı ne? (sahte kimliklerle rapor şişirilmesin)
            $b = db_fetch("SELECT id, store_id FROM books WHERE id = ?", [$book_id]);
            if (!$b) return 0;
            $store_id = (int)($b['store_id'] ?? 0);
        } elseif ($store_id > 0 && !db_fetch("SELECT id FROM stores WHERE id = ?", [$store_id])) {
            $store_id = 0;
        }
        db_query(
            "INSERT INTO analytics_events (event_type, page_type, book_id, store_id, visitor_hash, session_hash, referrer_host, created_at) VALUES ('view', ?, ?, ?, ?, ?, ?, ?)",
            [$page_type, $book_id ?: null, $store_id ?: null, $ids['visitor'], $ids['session'], $ref !== '' ? $ref : null, gmdate('Y-m-d H:i:s')]
        );
        $id = (int)db_last_id();
        // Eski kayıtları ve tablo tavanını aşan satırları saatte en fazla bir kez, istek bittikten sonra temizle
        analytics_maybe_schedule_prune();
        return $id;
    } catch (Throwable $e) {
        return 0; // Raporlama hatası hiçbir şeyi bozmamalı
    }
}

/**
 * Sayfa sonuna eklenen küçük betik: sayfa görünür olunca görüntülemeyi kaydettirir (track.php, a=view),
 * sayfada kalma süresini düzenli ve çıkışta gönderir, sepete eklemeleri bildirir.
 * Sepet bildirimi her vitrin sayfasında çalışsın diye betik, görüntüleme sayılmayan sayfalarda da (ör. yönetici) çıkar;
 * track.php yönetici/satıcı/botları zaten saymaz.
 */
function track_script() {
    static $done = false;
    if ($done || !analytics_should_track()) {
        return '';
    }
    $done = true;
    $v = $GLOBALS['yk_track_view'] ?? null;
    $view = is_array($v) ? json_encode($v) : 'null';
    return <<<HTML
<script>
(function () {
    var view = {$view}, id = 0, shown = 0, total = 0, sent = 0, asked = false, timer = 0;
    function form(data) {
        var fd = new FormData();
        for (var k in data) fd.append(k, data[k]);
        return fd;
    }
    function send(data) {
        if (navigator.sendBeacon && navigator.sendBeacon('track.php', form(data))) return;
        try { fetch('track.php', { method: 'POST', body: form(data), keepalive: true, credentials: 'same-origin' }); } catch (e) {}
    }
    function report() {
        if (!id) return;
        var s = Math.round((total + (shown ? Date.now() - shown : 0)) / 1000);
        if (s > sent) { sent = s; send({ a: 'time', id: id, s: s }); }
    }
    function flush() {
        if (shown) { total += Date.now() - shown; shown = 0; }
        report();
    }
    function start() {
        if (asked || !view || document.visibilityState !== 'visible' || !window.fetch) return;
        asked = true;
        shown = Date.now();
        fetch('track.php', { method: 'POST', credentials: 'same-origin', keepalive: true,
            body: form({ a: 'view', p: view.p, b: view.b, s: view.s, r: document.referrer || '' }) })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                id = j && j.id ? (j.id | 0) : 0;
                if (!id) return;
                // Çıkış bildirimi bazı tarayıcılarda kaybolabilir; açık sekmede süre 15 sn'de bir de güncellenir (en fazla 30 dk)
                timer = setInterval(function () {
                    if (shown) report();
                    if (sent >= 1800) clearInterval(timer);
                }, 15000);
            })
            .catch(function () {});
    }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flush();
        else if (!asked) start();
        else if (!shown) shown = Date.now();
    });
    window.addEventListener('pagehide', flush);
    window.ykTrackCart = function (bookId) { send({ a: 'cart', book: bookId }); };
    start();
})();
</script>
HTML;
}
