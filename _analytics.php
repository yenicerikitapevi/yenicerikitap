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
 * - Tablo/indeks oluşturma artık her istekte değil, yalnızca tablo yokken çalışır (SQLite yazma kilidi).
 */
define('ANALYTICS_ENABLED', getenv('ANALYTICS_ENABLED') === false ? true : (getenv('ANALYTICS_ENABLED') !== '0'));
define('ANALYTICS_MAX_PER_MINUTE', max(50, (int)(getenv('ANALYTICS_MAX_PER_MINUTE') ?: 600)));
define('ANALYTICS_MAX_PER_SESSION_MINUTE', max(5, (int)(getenv('ANALYTICS_MAX_PER_SESSION_MINUTE') ?: 40)));
define('ANALYTICS_MAX_ROWS', max(10000, (int)(getenv('ANALYTICS_MAX_ROWS') ?: 1000000)));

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
 * Tablo tavanı: satır sayısı sınırı aşarsa en eskileri siler (nadiren çağrılır).
 */
function analytics_prune() {
    try {
        db_query("DELETE FROM analytics_events WHERE created_at < ?", [gmdate('Y-m-d H:i:s', strtotime('-400 days'))]);
        $row = db_fetch("SELECT COUNT(*) AS c FROM analytics_events");
        $excess = (int)($row['c'] ?? 0) - ANALYTICS_MAX_ROWS;
        if ($excess > 0) {
            $excess += (int)(ANALYTICS_MAX_ROWS * 0.1); // %10 pay bırak, her seferinde silmesin
            $edge = db_fetch("SELECT id FROM analytics_events ORDER BY id ASC LIMIT 1 OFFSET " . (int)$excess);
            if ($edge && isset($edge['id'])) {
                db_query("DELETE FROM analytics_events WHERE id < ?", [(int)$edge['id']]);
            }
        }
    } catch (Throwable $e) {
    }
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

/**
 * Sayfa görüntülemesini kaydeder. HTML çıktısından ÖNCE çağrılmalı (çerez yazar).
 * $page_type: home, category, detail, store, checkout, blog, contact, legal
 */
function track_view($page_type, $book_id = null, $store_id = null) {
    $GLOBALS['yk_track_id'] = 0;
    if (!analytics_should_track()) {
        return 0;
    }
    try {
        $ids = analytics_ids();
        if (!analytics_write_allowed($ids['session'])) {
            return 0;
        }
        $ref = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST) ?: '';
        $own = parse_url(SITE_URL, PHP_URL_HOST);
        if ($ref !== '' && strcasecmp(preg_replace('/^www\./i', '', $ref), preg_replace('/^www\./i', '', (string)$own)) === 0) {
            $ref = '(site)'; // site içi gezinme: referer hiç yok (doğrudan) durumundan ayırt edilsin
        }
        db_query(
            "INSERT INTO analytics_events (event_type, page_type, book_id, store_id, visitor_hash, session_hash, referrer_host, created_at) VALUES ('view', ?, ?, ?, ?, ?, ?, ?)",
            [$page_type, $book_id ?: null, $store_id ?: null, $ids['visitor'], $ids['session'], $ref !== '' ? substr(strtolower($ref), 0, 120) : null, gmdate('Y-m-d H:i:s')]
        );
        $GLOBALS['yk_track_id'] = (int)db_last_id();
        // Ara sıra eski kayıtları ve tablo tavanını aşan satırları temizle
        if (mt_rand(1, 500) === 1) {
            analytics_prune();
        }
    } catch (Throwable $e) {
        // Raporlama hatası sayfayı asla bozmamalı
    }
    return $GLOBALS['yk_track_id'];
}

/**
 * Sayfa sonuna eklenen küçük betik: sayfada kalma süresini çıkışta gönderir, sepete eklemeleri bildirir
 */
function track_script() {
    $id = (int)($GLOBALS['yk_track_id'] ?? 0);
    if ($id <= 0) {
        return '';
    }
    return <<<HTML
<script>
(function () {
    var id = {$id}, shown = Date.now(), total = 0, sent = 0;
    function send(data) {
        var fd = new FormData();
        for (var k in data) fd.append(k, data[k]);
        if (navigator.sendBeacon) navigator.sendBeacon('track.php', fd);
        else fetch('track.php', { method: 'POST', body: fd, keepalive: true, credentials: 'same-origin' });
    }
    function report() {
        var s = Math.round((total + (shown ? Date.now() - shown : 0)) / 1000);
        if (s > sent) { sent = s; send({ a: 'time', id: id, s: s }); }
    }
    function flush() {
        if (shown) { total += Date.now() - shown; shown = 0; }
        report();
    }
    // Çıkış bildirimi bazı tarayıcılarda kaybolabilir; açık sekmede süre 15 sn'de bir de güncellenir (en fazla 30 dk)
    var timer = setInterval(function () {
        if (shown) report();
        if (sent >= 1800) clearInterval(timer);
    }, 15000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flush(); else shown = Date.now();
    });
    window.addEventListener('pagehide', flush);
    window.ykTrackCart = function (bookId) { send({ a: 'cart', book: bookId }); };
})();
</script>
HTML;
}
