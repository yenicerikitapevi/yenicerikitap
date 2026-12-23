<?php
/**
 * KİTAPLARIN EFENDİSİ - ÇEKİRDEK KONFİGÜRASYON VE GÜVENLİK KÜTÜPHANESİ
 * Platform: Native PHP (OOP / Modular PDO Connection)
 */

$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

// Oturum (session_start) veritabanı açıldıktan ve eski alan adı yönlendirmesi denetlendikten SONRA başlatılır (aşağıda,
// "ESKİ ALAN ADI YÖNLENDİRMESİ" bölümünün hemen ardından): yönlendirilen ziyaretçi için boş oturum açılmaz.

// 1. VERİTABANI AYARLARI (MySQL & Fallback SQLite)
// Değerler ortam değişkenlerinden okunur (Render panelinden ayarlanır), yoksa yerel varsayılanlar kullanılır.
define('DB_DRIVER', getenv('DB_DRIVER') ?: 'mysql'); // 'sqlite' ise MySQL denemesi atlanır
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'yeniceri_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('SQLITE_PATH', getenv('SQLITE_PATH') ?: __DIR__ . '/yeniceri.db'); // Render'da kalıcı disk: /var/data/yeniceri.db
// Yüklenen kapak resimleri: Render'da veritabanının yanındaki kalıcı diskte (/var/data/uploads) tutulur, deploy'da silinmez
require_once __DIR__ . '/_img_serve.php'; // nk_upload_dir(): cover.php ile aynı klasör (tek kaynak)
if (!defined('UPLOAD_DIR')) define('UPLOAD_DIR', nk_upload_dir());

// Site Temel Sabitleri - Dinamik Domain Tespiti (Render, Vercel ve Localhost Uyumlu)
$protocol = $is_https ? 'https://' : 'http://';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
define('SITE_URL', $protocol . $host);
define('APP_NAME', 'Kitapların Efendisi');

global $pdo;

if (DB_DRIVER === 'sqlite') {
    init_sqlite_fallback();
} else {
    try {
        // 1. Deneme: MySQL / MariaDB PDO Bağlantısı
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        // 2. Deneme: MySQL sunucusu çalışıyor ancak 'yeniceri_db' veritabanı henüz oluşturulmadıysa otomatik oluştur
        if (strpos($e->getMessage(), 'Unknown database') !== false || $e->getCode() == 1049) {
            try {
                $root_pdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";charset=utf8mb4", DB_USER, DB_PASS);
                $root_pdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
            
                $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                ]);

                // MySQL şemasını schema.sql dosyasından import et
                $schema_file = __DIR__ . '/schema.sql';
                if (file_exists($schema_file)) {
                    $sql_content = file_get_contents($schema_file);
                    $pdo->exec($sql_content);
                }
            } catch (PDOException $ex_create) {
                init_sqlite_fallback();
            }
        } else {
            init_sqlite_fallback();
        }
    }
}

// Mevcut veritabanlarına sonradan eklenen tablolar ve sahaf/NadirKitap + Alt Dükkan sütunları
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, subject TEXT, message TEXT, is_read INTEGER DEFAULT 0, ip_address TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stores (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT UNIQUE, username TEXT UNIQUE NOT NULL, password_hash TEXT NOT NULL, plain_hint TEXT, nadirkitap_code TEXT, nadirkitap_url TEXT, city TEXT, phone TEXT, description TEXT, logo TEXT, is_active INTEGER DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);");
    $existing_cols = array_column($pdo->query("PRAGMA table_info(books)")->fetchAll(), 'name');
    $nk_cols = [
        'store_id'        => 'INTEGER DEFAULT NULL',
        'nadirkitap_code' => 'TEXT',
        'shelf_code'      => 'TEXT',
        'condition_text'  => 'TEXT',
        'cover_type'      => 'TEXT',
        'dimensions'      => 'TEXT',
        'language'        => 'TEXT',
        'translator'      => 'TEXT',
        'publish_place'   => 'TEXT',
        'extra_images'    => 'TEXT',
        'source_url'      => 'TEXT',
        'nk_image_names'  => 'TEXT'
    ];
    foreach ($nk_cols as $col_name => $col_type) {
        if (!in_array($col_name, $existing_cols, true)) {
            $pdo->exec("ALTER TABLE books ADD COLUMN {$col_name} {$col_type};");
        }
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_books_nk_code ON books(nadirkitap_code);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_books_store_id ON books(store_id);");
    // Yönetim paneli sorguları (Yazar & Yayınevi kitap sayıları, Müşteriler, Siparişler, menü rozeti) için eksik indeksler.
    // IF NOT EXISTS: yalnızca ilk istekte kurulur, sonra hiçbir şey yapmaz. MySQL'de bu sütunlar schema.sql'deki
    // FOREIGN KEY tanımları sayesinde zaten indeksli (InnoDB yabancı anahtar sütununa indeksi kendisi açar).
    try {
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_books_author ON books(author_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_books_publisher ON books(publisher_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_books_category ON books(category_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_user ON orders(user_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_order_items_book ON order_items(book_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cm_is_read ON contact_messages(is_read);");
        // nk_run_codes _nk_sync.php'de oluşturulur (MySQL'de INDEX(run_id) var, SQLite'ta yoktu); tablo henüz yoksa atlanır
        if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'nk_run_codes'")->fetchColumn()) {
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_nk_run_codes_run ON nk_run_codes(run_id, page);");
        }
    } catch (Throwable $e) {
        error_log('[Yeniceri] Indeks olusturulamadi (sonraki istekte yeniden denenir): ' . $e->getMessage());
    }
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_messages (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255), subject VARCHAR(255), message TEXT, is_read TINYINT DEFAULT 0, ip_address VARCHAR(64), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stores (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(180) NOT NULL, slug VARCHAR(180) UNIQUE, username VARCHAR(100) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL, plain_hint VARCHAR(120) NULL, nadirkitap_code VARCHAR(64) NULL, nadirkitap_url VARCHAR(255) NULL, city VARCHAR(100) NULL, phone VARCHAR(60) NULL, description TEXT NULL, logo VARCHAR(255) NULL, is_active TINYINT DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
    $existing_cols = array_column($pdo->query("SHOW COLUMNS FROM books")->fetchAll(), 'Field');
    $nk_cols = [
        'store_id'        => 'INT NULL',
        'nadirkitap_code' => 'VARCHAR(64) NULL',
        'shelf_code'      => 'VARCHAR(100) NULL',
        'condition_text'  => 'VARCHAR(100) NULL',
        'cover_type'      => 'VARCHAR(100) NULL',
        'dimensions'      => 'VARCHAR(60) NULL',
        'language'        => 'VARCHAR(60) NULL',
        'translator'      => 'VARCHAR(150) NULL',
        'publish_place'   => 'VARCHAR(100) NULL',
        'extra_images'    => 'TEXT NULL',
        'source_url'      => 'TEXT NULL',
        'nk_image_names'  => 'TEXT NULL'
    ];
    foreach ($nk_cols as $col_name => $col_type) {
        if (!in_array($col_name, $existing_cols, true)) {
            $pdo->exec("ALTER TABLE books ADD COLUMN {$col_name} {$col_type};");
        }
    }
}

// Sahaf üyelik başvurusu: firma bilgileri ve onay durumu (mevcut dükkânlar 'approved' sayılır)
$is_sqlite_db = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
$store_apply_cols = [
    'approval_status'  => $is_sqlite_db ? "TEXT DEFAULT 'approved'" : "VARCHAR(20) DEFAULT 'approved'",
    'company_type'     => $is_sqlite_db ? 'TEXT' : 'VARCHAR(20) NULL',
    'company_title'    => $is_sqlite_db ? 'TEXT' : 'VARCHAR(255) NULL',
    'contact_name'     => $is_sqlite_db ? 'TEXT' : 'VARCHAR(150) NULL',
    'email'            => $is_sqlite_db ? 'TEXT' : 'VARCHAR(190) NULL',
    'tax_office'       => $is_sqlite_db ? 'TEXT' : 'VARCHAR(120) NULL',
    'tax_number'       => $is_sqlite_db ? 'TEXT' : 'VARCHAR(20) NULL',
    'address'          => $is_sqlite_db ? 'TEXT' : 'TEXT NULL',
    'profile_text'     => $is_sqlite_db ? 'TEXT' : 'TEXT NULL', // sahafın kendi yazdığı uzun satıcı profili (vitrin sayfası)
    'iban'             => $is_sqlite_db ? 'TEXT' : 'VARCHAR(40) NULL',
    'applied_at'       => $is_sqlite_db ? 'TEXT' : 'DATETIME NULL',
    'reviewed_at'      => $is_sqlite_db ? 'TEXT' : 'DATETIME NULL',
    'rejection_reason' => $is_sqlite_db ? 'TEXT' : 'TEXT NULL',
    'reset_token_hash' => $is_sqlite_db ? 'TEXT' : 'VARCHAR(64) NULL', // şifremi unuttum (_pw_reset.php)
    'reset_expires'    => $is_sqlite_db ? 'TEXT' : 'DATETIME NULL',
];
$have_store_cols = $is_sqlite_db
    ? array_column($pdo->query("PRAGMA table_info(stores)")->fetchAll(), 'name')
    : array_column($pdo->query("SHOW COLUMNS FROM stores")->fetchAll(), 'Field');
foreach ($store_apply_cols as $col_name => $col_type) {
    if (!in_array($col_name, $have_store_cols, true)) {
        $pdo->exec("ALTER TABLE stores ADD COLUMN {$col_name} {$col_type};");
    }
}

// Müşteri hesabı: şifre belirleme/sıfırlama bağlantısı ve son giriş
$user_account_cols = [
    'reset_token_hash' => $is_sqlite_db ? 'TEXT' : 'VARCHAR(64) NULL',
    'reset_expires'    => $is_sqlite_db ? 'TEXT' : 'DATETIME NULL',
    'last_login_at'    => $is_sqlite_db ? 'TEXT' : 'DATETIME NULL',
];
$have_user_cols = $is_sqlite_db
    ? array_column($pdo->query("PRAGMA table_info(users)")->fetchAll(), 'name')
    : array_column($pdo->query("SHOW COLUMNS FROM users")->fetchAll(), 'Field');
foreach ($user_account_cols as $col_name => $col_type) {
    if (!in_array($col_name, $have_user_cols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN {$col_name} {$col_type};");
    }
}

// Varsayılan ilk Alt Dükkan (Umay Sahaf) kaydı: yalnızca hiç mağaza yoksa oluşturulur.
// Şifre koda yazılmaz: rastgele bir değerin özeti saklanır; yönetici gerçek şifreyi panelden (Alt Dükkanlar) belirler.
try {
    $store_cnt = (int)($pdo->query("SELECT COUNT(*) FROM stores")->fetchColumn() ?: 0);
    if ($store_cnt === 0) {
        $stmt_seed = $pdo->prepare("INSERT INTO stores (name, slug, username, password_hash, plain_hint, nadirkitap_code, nadirkitap_url, city, description, is_active) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, 1)");
        $stmt_seed->execute([
            'Umay Sahaf',
            'umay-sahaf',
            'umaysahaf',
            password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            '348635',
            'https://www.nadirkitap.com/umay-sahaf-sahaf348635.html',
            'Ankara',
            'Umay Sahaf - Nadir ve İkinci El Kitap Koleksiyonu'
        ]);
    }
} catch (Throwable $ignore_seed) {}

/**
 * NadirKitap mağaza bağlantısından (URL) veya metinden sayısal mağaza kodunu (ör. 348635) ayıklar
 */
function extract_nadirkitap_code($input) {
    $raw = trim((string)$input);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/^\d{3,12}$/', $raw)) {
        return $raw;
    }
    if (preg_match('/(?:sahaf|satici=|store[_-]?code=)(\d{3,12})/i', $raw, $m)) {
        return $m[1];
    }
    if (preg_match('/-(\d{4,12})\.html/i', $raw, $m)) {
        return $m[1];
    }
    if (preg_match('/(\d{4,12})/', $raw, $m)) {
        return $m[1];
    }
    return '';
}

/** Aktarım uygulamasının gönderdiği günlüklerin klasörü (kalıcı diskte, veritabanının yanında) */
function nk_client_log_dir() {
    return dirname(SQLITE_PATH) . '/nk_logs';
}

/**
 * Site ayarlarını (settings tablosu) bir kez okuyup döndürür ($refresh = true: önbellek veritabanından yeniden okunur)
 */
function get_settings($refresh = false) {
    static $settings = null;
    if ($settings === null || $refresh) {
        $settings = [];
        foreach (db_fetch_all("SELECT setting_key, setting_value FROM settings") as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    }
    return $settings;
}

function setting($key, $default = '') {
    $s = get_settings();
    return (isset($s[$key]) && $s[$key] !== '') ? $s[$key] : $default;
}

/**
 * Kitap kapağının site köküne göre adresi: önce harici URL, sonra yüklenen dosyalar, sonra assets/images, yoksa varsayılan görsel
 */
function cover_url($cover) {
    $raw = trim((string)$cover);
    if (preg_match('#^https?://#i', $raw)) {
        return $raw;
    }
    $cover = basename($raw);
    if ($cover !== '' && is_file(UPLOAD_DIR . '/' . $cover)) {
        return 'cover.php?f=' . rawurlencode($cover);
    }
    // Yer tutucu değişince tarayıcı önbelleğindeki eskisi görünmesin diye sürüm eki
    if ($cover !== '' && is_file(__DIR__ . '/assets/images/' . $cover)) {
        return 'assets/images/' . $cover . ($cover === 'book_placeholder.svg' ? '?v=4' : '');
    }
    return 'assets/images/book_placeholder.svg?v=4';
}

/** Dükkân logosunun adresi (kök dizine göre); logo yoksa ya da dosya bulunamazsa '' (dükkân simgesi gösterilir) */
function store_logo_url($logo) {
    $raw = trim((string)$logo);
    if ($raw === '') return '';
    if (preg_match('#^https://#i', $raw)) return $raw;
    $f = basename($raw);
    return ($f !== '' && is_file(UPLOAD_DIR . '/' . $f)) ? 'cover.php?f=' . rawurlencode($f) : '';
}

/**
 * Admin panelinden yüklenen kapak resmini doğrulayıp kaydeder; yeni dosya adını döndürür
 */
function save_cover_upload($file, &$error) {
    $error = '';
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        $error = 'Kapak resmi en fazla 5 MB olabilir.';
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        $error = 'Kapak resmi yüklenemedi, lütfen tekrar deneyin.';
        return null;
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        $error = 'Kapak resmi en fazla 5 MB olabilir.';
        return null;
    }
    // Dosya uzantısına değil gerçek içeriğine bakılır
    $info = @getimagesize($file['tmp_name']);
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($allowed[$info[2]])) {
        $error = 'Kapak resmi JPG, PNG veya WEBP formatında olmalıdır.';
        return null;
    }
    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0775, true)) {
        $error = 'Yükleme klasörü oluşturulamadı.';
        return null;
    }
    $name = 'cover_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$info[2]];
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . '/' . $name)) {
        $error = 'Kapak resmi kaydedilemedi.';
        return null;
    }
    return $name;
}

/** Kitabın kapak dışındaki görselleri (extra_images: kapak dahil tüm görsellerin JSON listesi) */
function book_extra_images($book) {
    $all = json_decode((string)($book['extra_images'] ?? ''), true);
    if (!is_array($all)) return [];
    $cover = (string)($book['cover_image'] ?? '');
    return array_values(array_filter(array_unique(array_map('strval', $all)), function ($x) use ($cover) {
        // yerel dosyası silinmiş görsel (ör. değiştirilen eski kapak) gösterilmez
        return $x !== '' && $x !== $cover && $x !== 'book_placeholder.svg' && (strpos($x, 'cover_') !== 0 || is_file(UPLOAD_DIR . '/' . basename($x)));
    }));
}

/**
 * Ek görselleri kaydeder: $remove listesindekiler çıkarılır, yüklenen dosyalar ($_FILES[...] çoklu) eklenir.
 * Kapak + ek görseller en fazla 8. Dönüş: hata mesajları.
 */
function book_save_gallery($book_id, $files, array $remove = []) {
    $errors = [];
    $book = db_fetch("SELECT cover_image, extra_images FROM books WHERE id = ?", [(int)$book_id]);
    if (!$book) return $errors;
    $extras = book_extra_images($book);
    foreach ($extras as $i => $x) {
        if (in_array($x, $remove, true)) {
            if (strpos($x, 'cover_') === 0) @unlink(UPLOAD_DIR . '/' . basename($x));
            unset($extras[$i]);
        }
    }
    $extras = array_values($extras);
    if (is_array($files) && isset($files['name']) && is_array($files['name'])) {
        foreach (array_keys($files['name']) as $k) {
            if (count($extras) >= 7) { $errors[] = 'En fazla 8 görsel (kapak + 7) yüklenebilir; fazlası eklenmedi.'; break; }
            $one = ['name' => $files['name'][$k], 'type' => $files['type'][$k], 'tmp_name' => $files['tmp_name'][$k], 'error' => $files['error'][$k], 'size' => $files['size'][$k]];
            $err = '';
            $saved = save_cover_upload($one, $err);
            if ($saved) $extras[] = $saved;
            elseif ($err !== '') $errors[] = $files['name'][$k] . ': ' . str_replace('Kapak resmi', 'Görsel', $err);
        }
    }
    $cover = (string)$book['cover_image'];
    $all = ($cover !== '' && $cover !== 'book_placeholder.svg') ? array_merge([$cover], $extras) : $extras;
    db_query("UPDATE books SET extra_images = ? WHERE id = ?", [count($all) > 1 ? json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, (int)$book_id]);
    return $errors;
}

/** Formdaki ek görsel alanı (yönetici ve satıcı paneli) */
function gallery_form_html($book, $prefix = '../') {
    $extras = $book ? book_extra_images($book) : [];
    $h = '<label class="form-label fw-semibold fs-7">Ek Görseller <span class="text-muted fw-normal">(arka kapak, iç sayfa, kondisyon fotoğrafları — en fazla 7)</span></label>';
    if ($extras) {
        $h .= '<div class="d-flex flex-wrap gap-2 mb-2">';
        foreach ($extras as $x) {
            $h .= '<label class="text-center border rounded p-1 bg-white" style="width: 84px; cursor: pointer;"><img src="' . e(strpos(cover_url($x), 'http') === 0 ? cover_url($x) : $prefix . cover_url($x)) . '" alt="" style="width: 72px; height: 100px; object-fit: cover;" class="rounded" loading="lazy">'
                . '<span class="d-block fs-8"><input type="checkbox" class="form-check-input me-1" name="remove_extra[]" value="' . e($x) . '">Kaldır</span></label>';
        }
        $h .= '</div>';
    }
    $h .= '<input type="file" name="extra_files[]" class="form-control" accept="image/jpeg,image/png,image/webp" multiple>'
        . '<small class="text-muted d-block mt-1">Birden fazla dosya seçebilirsiniz (her biri en fazla 5 MB). Ürün sayfasında kapakla birlikte galeri olarak görünür.</small>';
    return $h;
}

/**
 * WhatsApp bağlantısı: "0555 000 00 00" gibi numaraları wa.me'nin istediği 905550000000 biçimine çevirir
 */
function whatsapp_link($phone) {
    $digits = preg_replace('/[^0-9]/', '', (string)$phone);
    if (strpos($digits, '0') === 0) {
        $digits = '9' . $digits;
    } elseif (strlen($digits) === 10) {
        $digits = '90' . $digits;
    }
    return 'https://wa.me/' . $digits;
}

/**
 * Kargo ücreti: ara toplam ücretsiz kargo limitinin altındaysa sabit ücret uygulanır
 */
function shipping_cost($subtotal, $option_key = '') {
    $free_limit = (float)setting('shipping_free_limit', '350');
    // Müşterinin seçtiği kargo firmasının ücreti (Site Ayarları → Kargo Seçenekleri); yoksa sabit ücret
    $flat_cost  = function_exists('shipping_option') ? (float)shipping_option($option_key)['price'] : (float)setting('flat_shipping_cost', '29.90');
    return ($subtotal >= $free_limit) ? 0.0 : $flat_cost;
}

/**
 * SQLite Otomatik Geçiş ve Başlatma Fonksiyonu
 */
function init_sqlite_fallback() {
    global $pdo;
    try {
        $sqlite_file = SQLITE_PATH;
        if (!is_dir(dirname($sqlite_file))) {
            mkdir(dirname($sqlite_file), 0775, true);
        }
        $is_new = !file_exists($sqlite_file);
        
        $pdo = new PDO("sqlite:" . $sqlite_file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        // Aynı anda gelen siparişlerde "database is locked" hatası yerine kısa süre bekle
        $pdo->exec('PRAGMA busy_timeout = 10000');
        sqlite_tune_connection($pdo);

        if ($is_new) {
            init_sqlite_db($pdo);
        }
    } catch (PDOException $sqlite_ex) {
        die('<div style="font-family: sans-serif; padding: 40px; text-align: center; background: #fff3f3; color: #721c24; border: 1px solid #f5c6cb; border-radius: 12px; margin: 50px auto; max-width: 600px;">
                <h2>⚠️ Veritabanı Bağlantı Uyarısı</h2>
                <p>Veritabanı sürücüsü başlatılamadı: <strong>' . htmlspecialchars($sqlite_ex->getMessage()) . '</strong></p>
                <p>Lütfen MySQL servisinizin (XAMPP/Laragon) açık olduğunu ya da PHP konfigürasyonunuzda <code>pdo_mysql</code> / <code>pdo_sqlite</code> sürücülerinin aktif olduğunu kontrol edin.</p>
             </div>');
    }
}

/**
 * İstenen SQLite günlük kipi: varsayılan WAL (okuyanlar yazanı, yazan okuyanları beklemez).
 * Acil geri dönüş: SQLITE_WAL=0 ortam değişkeni eski kipe (delete) döndürür.
 */
function sqlite_desired_journal_mode($env_value) {
    return ((string)$env_value === '0') ? 'delete' : 'wal';
}

/**
 * Her SQLite bağlantısında hız ayarları (yalnızca SQLite sürücüsü):
 * - journal_mode=WAL dosyada kalıcıdır; yalnızca kip farklıysa değiştirilir (değiştirmek kısa bir yazma kilidi ister,
 *   o an meşgulse bir sonraki istekte yeniden denenir). -wal / -shm dosyaları veritabanının yanında (/var/data) durur.
 * - synchronous varsayılan (FULL) kalır: sunucu/elektrik kesintisinde onaylanmış sipariş/ödeme kaybolmaz
 *   (WAL'de FULL, her işlemde yalnızca -wal dosyasını eşitler; yine eski kipten çok hızlıdır).
 * - temp_store varsayılan (dosya) kalır: VACUUM ve büyük GROUP BY geçici verisi RAM'e değil diske yazılır (512 MB sunucu).
 * - ~8 MB sayfa önbelleği (512 MB'lık sunucuda birkaç Apache işlemi aynı anda çalışır).
 */
function sqlite_tune_connection($db) {
    try {
        $want = sqlite_desired_journal_mode(getenv('SQLITE_WAL'));
        $mode = strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn());
        if ($mode !== $want) {
            $mode = strtolower((string)$db->query('PRAGMA journal_mode = ' . $want)->fetchColumn());
        }
        if ($mode === 'wal') {
            // -wal dosyası denetim noktasından sonra 64 MB'a kırpılır (VACUUM gibi büyük işlemlerden sonra diskte şişip kalmasın)
            $db->exec('PRAGMA journal_size_limit = 67108864');
        }
    } catch (Throwable $e) {
        error_log('[Yeniceri] SQLite journal_mode ayarlanamadi (sonraki istekte yeniden denenir): ' . $e->getMessage());
    }
    try {
        $db->exec('PRAGMA cache_size = -8000');
    } catch (Throwable $e) {}
}

/**
 * OTURUM KİLİDİ: PHP dosya oturumu, oturum açık kaldığı sürece aynı tarayıcının diğer isteklerini bekletir.
 * Yönetim/satıcı paneli GET isteklerinde sayfa düzeninin ihtiyaç duyduğu her şey okunduktan sonra oturum kapatılır
 * (session_release_for_read). Kapatıldıktan sonra $_SESSION'a yapılan değişiklikler (ör. GET'te set_flash, belirteç üretimi)
 * kaybolmasın diye istek sonunda oturum kısa süreliğine yeniden açılıp YALNIZCA değişen anahtarlar yazılır
 * (aradaki başka sekmelerin yazdıkları ezilmez).
 */
function session_release_for_read() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    $GLOBALS['nk_session_snapshot'] = $_SESSION;
    session_write_close();
    register_shutdown_function('session_flush_late_writes');
    return true;
}

/**
 * Saf fonksiyon (birim testli: tests/perf_session_test.php): oturum kapatıldıktan sonra üst düzey anahtarlarda ne değişti?
 * Dönüş: ['set' => [anahtar => yeni değer], 'unset' => [silinen anahtarlar]]
 */
function session_late_changes(array $before, array $after) {
    $set = [];
    foreach ($after as $k => $v) {
        if (!array_key_exists($k, $before) || $before[$k] !== $v) {
            $set[$k] = $v;
        }
    }
    $unset = [];
    foreach ($before as $k => $v) {
        if (!array_key_exists($k, $after)) {
            $unset[] = $k;
        }
    }
    return ['set' => $set, 'unset' => $unset];
}

/** İstek sonunda: oturum kapandıktan sonra yapılan değişiklikleri kalıcı oturuma uygular (değişiklik yoksa hiçbir şey yapmaz). */
function session_flush_late_writes() {
    if (!isset($GLOBALS['nk_session_snapshot']) || !is_array($GLOBALS['nk_session_snapshot'])) {
        return;
    }
    $snapshot = $GLOBALS['nk_session_snapshot'];
    unset($GLOBALS['nk_session_snapshot']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        return; // bir modül oturumu kendisi yeniden açtı; PHP istek sonunda zaten yazar
    }
    $diff = session_late_changes($snapshot, is_array($_SESSION ?? null) ? $_SESSION : []);
    if (!$diff['set'] && !$diff['unset']) {
        return;
    }
    if (headers_sent()) {
        error_log('[Yeniceri] Oturum kapatildiktan sonraki degisiklik yazilamadi (basliklar gonderilmis): ' . implode(',', array_merge(array_keys($diff['set']), $diff['unset'])));
        return;
    }
    if (!@session_start()) {
        error_log('[Yeniceri] Oturum yeniden acilamadi; gec yazma kayboldu.');
        return;
    }
    // Anahtar kapanıştan önce de vardıysa yalnızca başka bir istek onu bu arada değiştirmediyse yazılır/silinir
    // (ör. GET'in geç unset'i, araya giren bir POST'un yeni yazdığı değeri silmesin; en yeni yazan kazanır).
    $untouched = function ($k) use ($snapshot) {
        return !array_key_exists($k, $snapshot)
            || (array_key_exists($k, $_SESSION) && $_SESSION[$k] === $snapshot[$k]);
    };
    foreach ($diff['set'] as $k => $v) {
        if ($untouched($k)) $_SESSION[$k] = $v;
    }
    foreach ($diff['unset'] as $k) {
        if (array_key_exists($k, $_SESSION) && $_SESSION[$k] === $snapshot[$k]) unset($_SESSION[$k]);
    }
    session_write_close();
}

/**
 * XSS Koruması
 */
function e($string) {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Girdi Temizleme
 */
function sanitize($input) {
    if (is_array($input)) {
        foreach ($input as $key => $val) {
            $input[$key] = sanitize($val);
        }
        return $input;
    }
    return trim(strip_tags($input ?? ''));
}

/**
 * Güvenli PDO Sorgu Çalıştırıcı
 */
function db_query($sql, $params = []) {
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function db_fetch_all($sql, $params = []) {
    return db_query($sql, $params)->fetchAll();
}

function db_fetch($sql, $params = []) {
    return db_query($sql, $params)->fetch();
}

function db_last_id() {
    global $pdo;
    return $pdo->lastInsertId();
}

/**
 * Admin İşlem Loglama
 */
function log_action($action, $target_module, $target_id = null, $details = '') {
    $user_id = $_SESSION['admin_user']['id'] ?? $_SESSION['user']['id'] ?? 1;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    
    $sql = "INSERT INTO action_logs (user_id, action, target_module, target_id, ip_address, details) 
            VALUES (?, ?, ?, ?, ?, ?)";
    db_query($sql, [$user_id, $action, $target_module, $target_id, $ip, $details]);
}

/**
 * Oturum ve Yetki Kontrolü
 */
function auth_check($role = 'admin') {
    if ($role === 'admin') {
        if (!isset($_SESSION['admin_user']) || $_SESSION['admin_user']['role'] !== 'admin') {
            header("Location: " . SITE_URL . "/admin/login.php");
            exit;
        }
    } elseif ($role === 'customer') {
        if (!isset($_SESSION['user'])) {
            header("Location: " . SITE_URL . "/login.php");
            exit;
        }
    }
}

function redirect($url) {
    while (ob_get_level() > 0) {
        ob_end_clean(); // tamponlanmış sayfa çıktısını at
    }
    header("Location: " . $url);
    exit;
}

function set_flash($type, $message) {
    $_SESSION['flash_msg'] = ['type' => $type, 'text' => $message];
}

function get_flash() {
    if (isset($_SESSION['flash_msg'])) {
        $msg = $_SESSION['flash_msg'];
        unset($_SESSION['flash_msg']);
        return '<div class="alert alert-' . $msg['type'] . ' alert-dismissible fade show" role="alert">
                    ' . e($msg['text']) . '
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>';
    }
    return '';
}

function format_price($price) {
    return '₺' . number_format((float)$price, 2, ',', '.');
}

/**
 * Türkçe kurallara göre küçük harf (İ→i, I→ı); mb_strtolower ve SQLite LOWER() bunu doğru yapmaz
 */
function tr_lower($text) {
    return mb_strtolower(strtr((string)$text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
}

/**
 * Yazar / yayınevi / kategori tablolarında aynı isimli kaydı bulur (büyük/küçük harf farkı gözetilmez)
 */
function find_by_name($table, $name, $exclude_id = 0) {
    foreach (db_fetch_all("SELECT id, name FROM {$table} WHERE id != ?", [(int)$exclude_id]) as $row) {
        if (tr_lower($row['name']) === tr_lower($name)) {
            return $row;
        }
    }
    return null;
}

/**
 * İsimden tabloda benzersiz bir slug üretir: "Yapı Kredi Yayınları" -> "yapi-kredi-yayinlari"
 */
function unique_slug($table, $name, $exclude_id = 0) {
    $base = strtr(tr_lower($name), ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', $base), '-') ?: 'kayit';
    $slug = $base;
    for ($i = 2; db_fetch("SELECT id FROM {$table} WHERE slug = ? AND id != ?", [$slug, (int)$exclude_id]); $i++) {
        $slug = $base . '-' . $i;
    }
    return $slug;
}

/**
 * SQLite Veritabanı Otomatik Kurulum Yardımcısı
 */
function init_sqlite_db($db) {
    $sqls = [
        "CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT UNIQUE, password_hash TEXT, role TEXT DEFAULT 'customer', status TEXT DEFAULT 'active', phone TEXT, address TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, bio TEXT, photo TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE publishers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, logo TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, parent_id INTEGER, icon TEXT DEFAULT 'bi-book', created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, original_title TEXT, isbn TEXT UNIQUE, author_id INTEGER, publisher_id INTEGER, category_id INTEGER, price REAL, old_price REAL, stock INTEGER DEFAULT 0, pages INTEGER, year INTEGER, summary TEXT, cover_image TEXT, is_active INTEGER DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE showcases (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, slug TEXT UNIQUE, type TEXT DEFAULT 'grid', description TEXT, icon TEXT DEFAULT 'bi-star-fill');",
        "CREATE TABLE collections (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, slug TEXT UNIQUE, banner_image TEXT, description TEXT, badge_text TEXT DEFAULT 'Özel Koleksiyon');",
        "CREATE TABLE book_showcase (book_id INTEGER, showcase_id INTEGER, PRIMARY KEY (book_id, showcase_id));",
        "CREATE TABLE book_collection (book_id INTEGER, collection_id INTEGER, PRIMARY KEY (book_id, collection_id));",
        "CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_number TEXT UNIQUE, user_id INTEGER, total_amount REAL, shipping_amount REAL DEFAULT 0, status TEXT DEFAULT 'Hazırlanıyor', payment_method TEXT DEFAULT 'Kredi Kartı', shipping_address TEXT, tracking_number TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, book_id INTEGER, quantity INTEGER, price REAL, total REAL);",
        "CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, transaction_type TEXT, amount REAL, status TEXT DEFAULT 'Onaylandı', gateway_response TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE action_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, target_module TEXT, target_id INTEGER, ip_address TEXT, details TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);",
        "CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT UNIQUE, setting_value TEXT);"
    ];

    foreach ($sqls as $s) {
        $db->exec($s);
    }

    // Yönetici parolası koda yazılmaz: ADMIN_PASSWORD ortam değişkeninden alınır.
    // Tanımlı değilse rastgele üretilir ve sunucu loglarına yazılır (Render > Logs).
    $admin_plain = getenv('ADMIN_PASSWORD');
    if (!$admin_plain) {
        $admin_plain = bin2hex(random_bytes(8));
        error_log('[Yeniceri] ADMIN_PASSWORD tanimli degil. Olusturulan yonetici parolasi: ' . $admin_plain);
    }
    $pass = password_hash($admin_plain, PASSWORD_DEFAULT);
    $cpass = password_hash('123456', PASSWORD_DEFAULT);

    $db->exec("INSERT INTO users (id, name, email, password_hash, role, status, phone, address) VALUES
        (1, 'Sistem Yöneticisi', 'admin@yeniceri.com', '$pass', 'admin', 'active', '0312 245 00 00', 'Etimesgut / Ankara'),
        (2, 'Ahmet Yılmaz', 'ahmet@example.com', '$cpass', 'customer', 'active', '0555 111 22 33', 'İstasyon Mah. Akasya Cad. No:12 Etimesgut / Ankara'),
        (3, 'Ayşe Kaya', 'ayse@example.com', '$cpass', 'customer', 'active', '0544 222 33 44', 'Eryaman Mah. 1. Etap No:45 Etimesgut / Ankara');");

    $db->exec("INSERT INTO authors (id, name, slug, bio) VALUES
        (1, 'Mustafa Kemal Atatürk', 'mustafa-kemal-ataturk', 'Türkiye Cumhuriyeti kurucusu, büyük önder.'),
        (2, 'J.R.R. Tolkien', 'j-r-r-tolkien', 'İngiliz filolog ve fantezi edebiyatının babası.'),
        (3, 'Stefan Zweig', 'stefan-zweig', 'Avusturyalı unutulmaz roman ve biyografi yazarı.'),
        (4, 'Fyodor Dostoyevski', 'fyodor-dostoyevski', 'Rus edebiyatının dev ismi.'),
        (5, 'Franz Kafka', 'franz-kafka', 'Varoluşçu edebiyatın öncüsü.'),
        (6, 'Halil İnalcık', 'halil-inalcik', 'Dünyaca ünlü Türk tarihçi.');");

    $db->exec("INSERT INTO publishers (id, name, slug) VALUES
        (1, 'Türkiye İş Bankası Kültür Yayınları', 'is-bankasi-yayinlari'),
        (2, 'Metis Yayınları', 'metis-yayinlari'),
        (3, 'Can Yayınları', 'can-yayinlari'),
        (4, 'Kronik Kitap', 'kronik-kitap');");

    $db->exec("INSERT INTO categories (id, name, slug, parent_id, icon) VALUES
        (1, 'Edebiyat & Roman', 'edebiyat-roman', NULL, 'bi-book-half'),
        (2, 'Tarih & Araştırma', 'tarih-arastirma', NULL, 'bi-hourglass-split'),
        (3, 'Felsefe & Düşünce', 'felsefe-dusunce', NULL, 'bi-lightbulb'),
        (4, 'Çocuk & Gençlik', 'cocuk-genclik', NULL, 'bi-balloon'),
        (5, 'Dünya Klasikleri', 'dunya-klasikleri', 1, 'bi-journal-bookmark');");

    $db->exec("INSERT INTO showcases (id, title, slug, type, description, icon) VALUES
        (1, 'Vitrindekiler', 'vitrindekiler', 'grid', 'Öne çıkan en popüler eserler', 'bi-stars'),
        (2, 'Çok Satanlar', 'cok-satanlar', 'grid', 'En çok tercih edilen kitaplar', 'bi-fire'),
        (3, 'Yeni Ürünler', 'yeni-urunler', 'grid', 'Rafımıza yeni eklenen taze eserler', 'bi-lightbulb-fill'),
        (4, 'Tavsiye Kitaplar', 'tavsiye-kitaplar', 'scroll', 'Editörlerimizin özel önerileri', 'bi-hand-thumbs-up-fill'),
        (5, 'Seçtiklerimiz', 'sectiklerimiz', 'grid', 'Bu haftanın özel seçkileri', 'bi-award-fill'),
        (6, 'Çocuk Kitapları', 'cocuk-kitaplari', 'grid', 'Minik okurlar için eğitici kitaplar', 'bi-emoji-smile'),
        (7, 'Haftanın Ürünleri', 'haftanin-urunleri', 'grid', 'Bu haftaya özel indirimli eserler', 'bi-percent'),
        (8, 'Tarih Kitapları', 'tarih-kitaplari', 'grid', 'Geçmişten günümüze tarih eserleri', 'bi-journal-text');");

    $db->exec("INSERT INTO collections (id, title, slug, description, badge_text) VALUES
        (1, 'Hasan Âli Yücel Klasikler Serisi', 'hasan-ali-yucel-serisi', 'Dünya edebiyatının en seçkin yapıtları İş Bankası Kültür Yayınları kalitesiyle.', 'Hasan Âli Yücel'),
        (2, 'Atatürk’ün Tavsiye Ettiği Kitaplar', 'ataturkun-tavsiyeleri', 'Gazi Mustafa Kemal Atatürk’ün okuduğu ve çevresine tavsiye ettiği başyapıtlar.', 'Tarihi Miras'),
        (3, 'Yüzüklerin Efendisi Evreni', 'yuzuklerin-efendisi', 'Orta Dünya efsanesinin tüm serileri ve özel ciltli edisyonları.', 'Orta Dünya'),
        (4, 'Stefan Zweig Bütün Eserleri', 'stefan-zweig-serisi', 'İnsan ruhunun derinliklerine yolculuk yaptıran unutulmaz novellalar.', 'Zweig Seçkisi');");

    $db->exec("INSERT INTO books (id, title, original_title, isbn, author_id, publisher_id, category_id, price, old_price, stock, pages, year, summary, cover_image, is_active) VALUES
        (1, 'Nutuk (Özel Ciltli)', 'Nutuk', '9789754580001', 1, 1, 2, 145.00, 220.00, 45, 640, 1927, 'Mustafa Kemal Atatürk’ün Milli Mücadele sürecini kendi kaleminden anlattığı muazzam tarihi eser.', 'nutuk.jpg', 1),
        (2, 'Yüzüklerin Efendisi: Yüzük Kardeşliği', 'The Fellowship of the Ring', '9789753420012', 2, 2, 1, 280.00, 350.00, 18, 488, 1954, 'Tek Yüzük’ü yok etmek için yola çıkan dokuz kişilik kardeşliğin serüveni.', 'lotr_1.jpg', 1),
        (3, 'Satranç', 'Schachnovelle', '9786053600023', 3, 1, 1, 45.00, 65.00, 120, 84, 1942, 'Bir otel odasında hapsedilen bir adamın zihnini koruma mücadelesi ve satranç tutkusu.', 'satranc.jpg', 1),
        (4, 'Suç ve Ceza', 'Prestupleniye i nakazaniye', '9789754580034', 4, 1, 5, 120.00, 180.00, 8, 688, 1866, 'Raskolnikov’un vicdanı, ahlakı ve yoksulluğu üzerine insanlık tarihinin en büyük romanı.', 'suc_ve_ceza.jpg', 1),
        (5, 'Dönüşüm', 'Die Verwandlung', '9786053600045', 5, 3, 1, 50.00, 75.00, 30, 96, 1915, 'Gregor Samsa’nın dev bir böceğe dönüşmesiyle başlayan absürt anlatı.', 'donusum.jpg', 1),
        (6, 'Devlet-i ‘Aliyye (1. Cilt)', 'Devlet-i Aliyye', '9786051140056', 6, 4, 2, 210.00, 290.00, 25, 420, 2009, 'Halil İnalcık’ın altmış yılı bulan araştırmalarına dayanan Osmanlı ana eseri.', 'devlet_i_aliyye.jpg', 1),
        (7, 'Amok Koşucusu', 'Amok', '9786053600067', 3, 1, 1, 42.00, 60.00, 5, 64, 1922, 'Malezya’da bir doktorun bir kadına karşı hissettiği takıntılı tutku.', 'amok.jpg', 1),
        (8, 'Yüzüklerin Efendisi: İki Kule', 'The Two Towers', '9789753420029', 2, 2, 1, 280.00, 350.00, 12, 448, 1954, 'Kardeşliğin bozulmasının ardından Frodo ve Sam’in Hüküm Dağı’na yürüyüşü.', 'lotr_2.jpg', 1),
        (9, 'Yüzüklerin Efendisi: Kralın Dönüşü', 'The Return of the King', '9789753420036', 2, 2, 1, 295.00, 370.00, 15, 512, 1955, 'Gondor’daki büyük savaş ve Yüzük Çağı’nın muazzam sonu.', 'lotr_3.jpg', 1),
        (10, 'Çalıkuşu', 'Çalıkuşu', '9789754580100', 1, 3, 1, 110.00, 150.00, 60, 412, 1922, 'Feride’nin gurur ve aşk dolu yaşam öyküsü.', 'calikusu.jpg', 1);");

    $db->exec("INSERT INTO book_showcase (book_id, showcase_id) VALUES
        (1, 1), (1, 2), (1, 8),
        (2, 1), (2, 2),
        (3, 1), (3, 2), (3, 3), (3, 7),
        (4, 1), (4, 4), (4, 5),
        (5, 3), (5, 6),
        (6, 1), (6, 8),
        (7, 3), (7, 7),
        (8, 2), (8, 4),
        (9, 2), (9, 5),
        (10, 5), (10, 6);");

    $db->exec("INSERT INTO book_collection (book_id, collection_id) VALUES
        (3, 1), (3, 4),
        (4, 1),
        (7, 1), (7, 4),
        (1, 2), (6, 2),
        (2, 3), (8, 3), (9, 3);");

    $db->exec("INSERT INTO orders (id, order_number, user_id, total_amount, shipping_amount, status, payment_method, shipping_address, tracking_number, created_at) VALUES
        (1, 'YNC-20260810-001', 2, 470.00, 0.00, 'Tamamlandı', 'Kredi Kartı', 'İstasyon Mah. Akasya Cad. No:12 Etimesgut / Ankara', 'TR9988776655', '2026-08-09 14:30:00'),
        (2, 'YNC-20260810-002', 3, 165.00, 20.00, 'Hazırlanıyor', 'EFT / Havale', 'Eryaman Mah. 1. Etap No:45 Etimesgut / Ankara', NULL, '2026-08-10 10:15:00');");

    $db->exec("INSERT INTO order_items (id, order_id, book_id, quantity, price, total) VALUES
        (1, 1, 1, 1, 145.00, 145.00),
        (2, 1, 2, 1, 280.00, 280.00),
        (3, 1, 7, 1, 45.00, 45.00),
        (4, 2, 4, 1, 120.00, 120.00),
        (5, 2, 3, 1, 45.00, 45.00);");

    $db->exec("INSERT INTO transactions (id, order_id, transaction_type, amount, status, gateway_response) VALUES
        (1, 1, 'Kredi Kartı', 470.00, 'Onaylandı', 'SUCCESS - POS Ref: 88716253'),
        (2, 2, 'EFT / Havale', 165.00, 'Bekliyor', 'Ziraat Bankası Havale Bekleniyor');");

    $db->exec("INSERT INTO action_logs (id, user_id, action, target_module, target_id, ip_address, details) VALUES
        (1, 1, 'Sistem Başlatıldı', 'System', 1, '127.0.0.1', 'Kitapların Efendisi veritabanı başarıyla başlatıldı ve örneklendi.');");

    $db->exec("INSERT INTO settings (setting_key, setting_value) VALUES
        ('site_title', 'Kitapların Efendisi | Kitabın Güvenli ve Hızlı Adresi'),
        ('site_description', 'Binlerce roman, tarih, klasikler ve çocuk kitapları avantajlı fiyatlarla Kitapların Efendisi Etimesgut Ankara şubesinde.'),
        ('site_email', 'iletisim@kitaplarinefendisi.com'),
        ('site_phone', '0312 245 00 00'),
        ('site_whatsapp', '0555 000 00 00'),
        ('site_address', 'İstasyon Mah. Hikmet Özer Cad. No:48/A Etimesgut / Ankara'),
        ('shipping_free_limit', '350.00'),
        ('flat_shipping_cost', '29.90'),
        ('payment_merchant_id', ''),
        ('payment_api_key', ''),
        ('payment_merchant_salt', ''),
        ('paytr_test_mode', '1'),
        ('domain_redirect', '0'),
        ('brand_migrated_v1', '1');");
}

// Tek seferlik göç: stores.plain_hint içindeki açık şifreler temizlenir (sütun silinmez).
// Özet açık şifreyle uyuşmuyorsa önce özet açık şifreden yeniden üretilir ki giriş bozulmasın.
// Bayrak (settings: sec_plain_hint_cleared) konduktan sonra her istekte yalnızca önbellekli setting() okunur.
// Eski sürümün koda yazılı varsayılan ilk dükkân şifresi (git geçmişinde açık) hâlâ kullanılıyorsa çalışmaz hâle getirilir:
// özet rastgele bir değerle değiştirilir, yer imi anahtarları iptal edilir, yöneticiye Alt Dükkanlar'da uyarı gösterilir.
// Şifrenin kendisi kodda tutulmaz; yalnızca SHA-256 özeti karşılaştırılır.
const SEC_OLD_DEFAULT_STORE_PW_SHA256 = 'c2674079046627af42523255ceb8becd9cadfa012b9322df4a497e63ffa8287a';
try {
    if (setting('sec_plain_hint_cleared', '') !== '1') {
        $ph_disabled = [];
        foreach (db_fetch_all("SELECT id, name, password_hash, plain_hint FROM stores WHERE plain_hint IS NOT NULL AND plain_hint <> ''") as $ph_row) {
            if (hash_equals(SEC_OLD_DEFAULT_STORE_PW_SHA256, hash('sha256', (string)$ph_row['plain_hint']))) {
                db_query("UPDATE stores SET password_hash = ?, plain_hint = NULL WHERE id = ?", [password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $ph_row['id']]);
                try {
                    db_query("UPDATE nk_tokens SET revoked_at = ? WHERE store_id = ? AND revoked_at IS NULL", [date('Y-m-d H:i:s'), $ph_row['id']]);
                } catch (Throwable $ignore_tok) {} // anahtar tablosu henüz yoksa iptal edilecek anahtar da yoktur
                $ph_disabled[] = (int)$ph_row['id'];
                log_action('Varsayılan Şifre Kapatıldı', 'Stores', $ph_row['id'], 'Varsayılan şifre devre dışı bırakıldı; Alt Dükkanlar\'dan yeni şifre belirleyin: ' . $ph_row['name']);
                continue;
            }
            if (!password_verify((string)$ph_row['plain_hint'], (string)$ph_row['password_hash'])) {
                db_query("UPDATE stores SET password_hash = ? WHERE id = ?", [password_hash((string)$ph_row['plain_hint'], PASSWORD_DEFAULT), $ph_row['id']]);
            }
            db_query("UPDATE stores SET plain_hint = NULL WHERE id = ?", [$ph_row['id']]);
        }
        if (db_fetch("SELECT id FROM settings WHERE setting_key = 'sec_plain_hint_cleared'")) {
            db_query("UPDATE settings SET setting_value = '1' WHERE setting_key = 'sec_plain_hint_cleared'");
        } else {
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('sec_plain_hint_cleared', '1')");
        }
        if ($ph_disabled) {
            // Alt Dükkanlar sayfası bu dükkânlar için uyarı gösterir; şifre yenilenince listeden çıkar (admin/modules/stores.php)
            if (db_fetch("SELECT id FROM settings WHERE setting_key = 'sec_default_pw_notice'")) {
                db_query("UPDATE settings SET setting_value = ? WHERE setting_key = 'sec_default_pw_notice'", [implode(',', $ph_disabled)]);
            } else {
                db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('sec_default_pw_notice', ?)", [implode(',', $ph_disabled)]);
            }
        }
    }
} catch (Throwable $ignore_ph) {}

// ---------------------------------------------------------------------------
// MARKA DEĞİŞİKLİĞİ (Yeniçeri Kitabevi → Kitapların Efendisi, yenicerikitabevi.com → kitaplarinefendisi.com)
// ---------------------------------------------------------------------------
const BRAND_OLD_HOSTS = ['yenicerikitabevi.com', 'www.yenicerikitabevi.com'];
const BRAND_NEW_ORIGIN = 'https://kitaplarinefendisi.com';

/**
 * Bir ayar değerindeki eski marka adını yenisiyle değiştirir; değişiklik yoksa ya da anahtar
 * dokunulmaması gereken bir anahtarsa (SMTP, parola, gizli anahtar, PayTR mağaza bilgileri, gönderen adresi) null döner.
 * $domains true ise eski alan adındaki adresler de (http(s):// ile ya da düz "yenicerikitabevi.com/...") yeni alan adına çevrilir;
 * bu yalnızca "eski adresi yönlendir" açıldığında yapılır (yeni alan adı siteyi açmadan bağlantılar kırılmasın).
 * E-posta adresleri (site_email, order_notify_email, siparis@... vb.) hiçbir zaman değiştirilmez: yeni alan adında posta kutusu
 * kurulmadan değişirse sipariş bildirimleri ve müşteri yanıtları kaybolur; yönetici Site Ayarları'ndan kendisi değiştirir.
 */
function brand_migrate_value($key, $value, $domains = false) {
    $key = (string)$key;
    $value = (string)$value;
    if ($value === '' || preg_match('/^smtp_|^mail_from_email$|email|pass|secret|merchant|api_?key|key$|salt|token|^sec_/i', $key)) {
        return null;
    }
    $new = strtr($value, [
        'Yeniçeri Kitabevi' => 'Kitapların Efendisi',
        'YENİÇERİ KİTABEVİ' => 'KİTAPLARIN EFENDİSİ',
    ]);
    if ($domains) {
        // Adreslerde alan adı; "@" ile başlayan e-posta alan adları değişmez
        $new = preg_replace('#(https?://)(?:www\.)?yenicerikitabevi\.com\b#i', '$1kitaplarinefendisi.com', $new);
        $new = preg_replace('#(?<![@\w.\-/])(?:www\.)?yenicerikitabevi\.com\b#i', 'kitaplarinefendisi.com', $new);
    }
    return $new === $value ? null : $new;
}

/** Ayar bayrağını '1' yapar (satır yoksa ekler). */
function brand_set_flag($flag) {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$flag])) {
        db_query("UPDATE settings SET setting_value = '1' WHERE setting_key = ?", [$flag]);
    } else {
        db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, '1')", [$flag]);
    }
}

/** Ayarlar tablosunu brand_migrate_value ile bir kez günceller. Değişen anahtar sayısını döndürür. */
function brand_migrate_rows($flag, $domains) {
    $changed = 0;
    foreach (db_fetch_all("SELECT setting_key, setting_value FROM settings") as $row) {
        $new = brand_migrate_value($row['setting_key'], $row['setting_value'], $domains);
        if ($new !== null) {
            db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$new, $row['setting_key']]);
            $changed++;
        }
    }
    brand_set_flag($flag);
    get_settings(true); // bu istekte de yeni değerler okunsun
    return $changed;
}

/**
 * Ayarlar tablosundaki eski marka adını bir kez günceller (bayrak: brand_migrated_v1); kayıtlı yapay zekâ blog yazılarının
 * yazar adı da güncellenir. Alan adları ve e-posta adresleri bu adımda değişmez. Değişen ayar sayısını döndürür.
 */
function brand_migrate_settings() {
    if (setting('brand_migrated_v1', '') === '1') {
        return 0;
    }
    try {
        db_query("UPDATE blog_posts SET author_name = REPLACE(author_name, 'Yeniçeri Kitabevi', 'Kitapların Efendisi') WHERE author_name LIKE '%Yeniçeri Kitabevi%'");
    } catch (Throwable $ignore_blog) {} // blog tablosu henüz yoksa güncellenecek yazı da yoktur
    return brand_migrate_rows('brand_migrated_v1', false);
}

/**
 * "Eski adresi yönlendir" (domain_redirect) açıkken ayarlardaki eski alan adı adreslerini bir kez yeni alan adına çevirir
 * (bayrak: brand_migrated_domain_v1). Yönlendirme kapalıyken hiçbir şey yapmaz. Değişen ayar sayısını döndürür.
 */
function brand_migrate_domains() {
    if (setting('domain_redirect', '0') !== '1' || setting('brand_migrated_domain_v1', '') === '1') {
        return 0;
    }
    return brand_migrate_rows('brand_migrated_domain_v1', true);
}

try {
    brand_migrate_settings();
    brand_migrate_domains();
} catch (Throwable $ignore_brand) {} // settings tablosu yoksa ya da yazılamıyorsa site yine açılır, bir sonraki istekte yeniden denenir

/**
 * ESKİ ALAN ADI YÖNLENDİRMESİ — saf karar fonksiyonu (birim testli: tests/domain_move_test.php).
 * Ayar açıksa ($enabled), istek eski alan adına (www'lu ya da www'suz) GET/HEAD ile geliyorsa ve makine uç noktalarından
 * biri değilse (aktarım uygulaması /api/, yer imi /nk/, PayTR bildirimi /paytr_callback.php) 301 hedefini, değilse null döndürür.
 */
function domain_redirect_target($enabled, $host, $method, $uri) {
    if (!$enabled) return null;
    $host = strtolower(trim((string)$host));
    $host = preg_replace('/:\d+$/', '', $host);
    $host = rtrim($host, '.');
    if (!in_array($host, BRAND_OLD_HOSTS, true)) return null;
    if (!in_array(strtoupper((string)$method), ['GET', 'HEAD'], true)) return null;
    $uri = (string)$uri;
    if ($uri === '' || $uri[0] !== '/' || preg_match('/[\r\n]/', $uri)) $uri = '/'; // ör. mutlak biçimli istek satırı: yalnızca köke gider
    $path = rawurldecode((string)strtok($uri, '?'));
    $path = preg_replace('#/+#', '/', $path);
    foreach (['/api/', '/nk/'] as $prefix) {
        if (strncmp($path . '/', $prefix, strlen($prefix)) === 0) return null; // /api ve /api/... (aynısı /nk)
    }
    if (strncmp($path, '/paytr_callback.php', 19) === 0) return null;
    return BRAND_NEW_ORIGIN . $uri;
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    $dr_target = null;
    try {
        $dr_target = domain_redirect_target(setting('domain_redirect', '0') === '1', $_SERVER['HTTP_HOST'] ?? '', $_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
    } catch (Throwable $ignore_dr) {}
    if ($dr_target !== null) {
        header('Location: ' . $dr_target, true, 301);
        header('Cache-Control: public, max-age=3600');
        exit;
    }
}

// Oturum: NK_NO_SESSION tanımlayan uç noktalar (ör. nk/api.php) oturum açtırmaz.
// Bilinen botlar (Googlebot, Bingbot, önizleme botları...) vitrin sayfalarında oturum açtırmaz: her bot isteği için
// yeni session dosyası ve Set-Cookie üretilmez. Yalnızca GET/HEAD, oturum çerezi olmayan istek ve kökteki herkese açık
// sayfalar için geçerlidir (koşullar: _bot.php → nk_skip_session_for_bot). $_SESSION boş dizi olur, sayfa aynen çalışır.
require_once __DIR__ . '/_bot.php';
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE && !defined('NK_NO_SESSION')
    && nk_skip_session_for_bot($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['SCRIPT_NAME'] ?? '', $_COOKIE, session_name(), $_SERVER['HTTP_USER_AGENT'] ?? '')) {
    define('NK_NO_SESSION', true);
    define('NK_BOT_REQUEST', true); // analytics_should_track() bunu görür
    $_SESSION = [];
    // session_start() çağrılmadığı için PHP'nin "nocache" başlıkları gitmez; önceki gibi paylaşılan önbelleklerde
    // (Cloudflare) saklanmasın: oturumsuz sayfa giriş yapmış kullanıcılara sunulmamalı
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
    }
}
if (session_status() === PHP_SESSION_NONE && !defined('NK_NO_SESSION')) {
    // Oturum çerezi JavaScript'ten okunamaz ve başka sitelerden gelen POST isteklerinde gönderilmez (CSRF koruması)
    session_set_cookie_params([
        'httponly' => true,
        'secure'   => $is_https,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// "Beni hatırla": oturum düşmüşse kalıcı çerezle satıcı / müşteri girişi (çerez yoksa veritabanına dokunmaz)
require_once __DIR__ . '/_remember.php';
try {
    session_pw_guard();
    remember_autologin();
} catch (Throwable $e) {
    // Otomatik giriş hiçbir zaman sayfayı düşürmemeli (ör. veritabanı kilidi): kullanıcı yalnızca girişsiz görür
    error_log('[remember] ' . $e->getMessage());
}

require_once __DIR__ . '/_paytr.php';

// Ziyaret / trafik kaydı (Raporlar ve Satıcı Paneli)
require_once __DIR__ . '/_analytics.php';

// Sepet kampanyaları ve sahaf komisyonları
require_once __DIR__ . '/_campaigns.php';

// NadirKitap kategori numarası eşleşmesi ve menü kategorileri
require_once __DIR__ . '/_category_map.php';

// SEO: okunabilir adresler, başlık/açıklama/canonical, Open Graph ve yapısal veri
require_once __DIR__ . '/_seo.php';

// E-posta (SMTP) ve kargo takibi
require_once __DIR__ . '/_mail.php';

// NadirKitap otomatik senkronizasyon ve satılan kitapları düşürme motoru
require_once __DIR__ . '/_nk_sync.php';
require_once __DIR__ . '/_nk_save.php'; // kitap kaydetme yolu (uygulama + yer imi) ve sunucuda fotoğraf indirme/temizleme
require_once __DIR__ . '/_messages.php';
require_once __DIR__ . '/_store_orders.php';
require_once __DIR__ . '/_shipping_label.php';
require_once __DIR__ . '/_payouts.php';
require_once __DIR__ . '/_bulk_images.php';
require_once __DIR__ . '/_store_import.php';
require_once __DIR__ . '/_showcases.php';
require_once __DIR__ . '/_store_transfer.php';
require_once __DIR__ . '/_seller_shipping.php'; // satıcı bazında kargo (ücretsiz / alıcı öder), satıcı kampanyaları // Kitapların Efendisi kitaplarını dükkâna taşıma, ana dükkân
require_once __DIR__ . '/_blog.php';
require_once __DIR__ . '/_blogai.php';
require_once __DIR__ . '/_blog_points.php';

// Yer imi (bookmarklet) aktarım anahtarları
require_once __DIR__ . '/_nk_token.php';

/**
 * Sahaf kitapları için kondisyon (durum) tanımları; vitrinde "Kondisyon durumuna dikkat ediniz" kutusunda gösterilir.
 * Site Ayarları'nda condition_guide (JSON: {"Yeni Gibi": "...", ...}) ile değiştirilebilir.
 */
function condition_guide() {
    $custom = json_decode((string)setting('condition_guide', ''), true);
    if (is_array($custom) && $custom) {
        return $custom;
    }
    return [
        'Yeni Gibi' => 'Kitap neredeyse yeni durumdadır. Kullanım izi yok denecek kadar azdır. Sayfalar temiz, kapakta belirgin bir hasar veya yıpranma bulunmaz.',
        'Çok İyi'   => 'Yeni gibi kitaplara kıyasla daha kapsamlı kullanılmış ancak hâlâ oldukça iyi durumdadır. Kapakta hafif izler, sayfalarda sararma veya ufak tefek kusurlar olabilir ancak genel olarak temiz ve iyi korunmuştur. Bölüm bölüm altı çizili yerler olabilir.',
        'İyi'       => 'Kitap okunmuş ve hafif kullanım izleri taşımaktadır. Kapakta veya sayfalarda küçük kıvrılmalar, hafif lekeler ya da sayfa kenarlarında sararma olabilir.',
        'Zayıf'     => 'Kitap yoğun kullanım görmüştür. Sayfalarda eksiklik, yazılar, notlar veya kopmalar olabilir. Bu kitaplar genellikle koleksiyon amaçlı değil, içeriğini okumak isteyenler için uygundur.',
    ];
}

/* Yeni (sıfır) kitap: kondisyon alanında "Yeni" olarak tutulur; ikinci el kondisyonlarından (condition_guide) ayrıdır.
 * "Yeni Gibi" ikinci el kondisyonudur, yeni sayılmaz. */
const BOOK_NEW_CONDITION = 'Yeni';

/** Kondisyon metni yeni (sıfır) kitabı mı gösteriyor: "Yeni", "SIFIR", "sıfır kitap"… (ama "Yeni Gibi" değil) */
function book_is_new($condition_text) {
    $c = trim(preg_replace('/\s+/u', ' ', mb_strtolower(strtr((string)$condition_text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8')));
    return in_array($c, ['yeni', 'sıfır', 'sifir', 'yeni kitap', 'sıfır kitap', 'sifir kitap', 'new'], true);
}

/** Yeni kitap koşulu (SQL). Kayıtlar "Yeni" olarak yazılır; NadirKitap'tan gelmiş olası yazımlar da sayılır. */
function book_new_sql($alias = 'b') {
    return "{$alias}.condition_text IN ('Yeni', 'yeni', 'YENİ', 'YENI', 'Sıfır', 'sıfır', 'SIFIR', 'Sifir', 'sifir')";
}

/** Sahaf formlarında seçilebilen kondisyonlar: "Yeni" + ikinci el kondisyonları */
function book_condition_choices() {
    return array_values(array_unique(array_merge([BOOK_NEW_CONDITION], array_keys(condition_guide()))));
}

// Bir kerelik: yeni (sıfır) kitap kondisyon yazımları ("SIFIR", "Sıfır Kitap", "New"…) tek biçime ("Yeni") çevrilir;
// böylece dükkân sayfasındaki Yeni Kitaplar süzgeci (book_new_sql) kart etiketiyle (book_is_new) aynı kitapları bulur.
// Yeni kayıtlar zaten "Yeni" yazılır (sahaf formu, Excel, NadirKitap aktarımı, yönetici formu).
try {
    if (setting('cond_new_normalized', '') !== '1') {
        foreach (db_fetch_all("SELECT DISTINCT condition_text FROM books WHERE condition_text IS NOT NULL AND condition_text <> ?", [BOOK_NEW_CONDITION]) as $cn_row) {
            if (book_is_new($cn_row['condition_text'])) {
                db_query("UPDATE books SET condition_text = ? WHERE condition_text = ?", [BOOK_NEW_CONDITION, $cn_row['condition_text']]);
            }
        }
        if (db_fetch("SELECT id FROM settings WHERE setting_key = 'cond_new_normalized'")) {
            db_query("UPDATE settings SET setting_value = '1' WHERE setting_key = 'cond_new_normalized'");
        } else {
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('cond_new_normalized', '1')");
        }
        get_settings(true);
    }
} catch (Throwable $ignore_cn) {
    error_log('[Yeniceri] Kondisyon düzeltme: ' . $ignore_cn->getMessage());
}

/** Kitabın kondisyon metnine uyan tanım (ör. "Çok İyi" / "cok iyi durumda") */
function condition_description($condition_text) {
    $norm = function ($s) { return trim(preg_replace('/\s+/u', ' ', mb_strtolower(strtr((string)$s, ['İ' => 'i', 'I' => 'ı']), 'UTF-8'))); };
    $c = $norm($condition_text);
    if ($c === '') return null;
    // Uzun adlar önce: "Çok İyi" içinde "İyi" de geçtiği için
    $guide = condition_guide();
    uksort($guide, function ($a, $b) { return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'); });
    foreach ($guide as $name => $desc) {
        if (mb_strpos($c, $norm($name), 0, 'UTF-8') !== false) {
            return ['name' => $name, 'text' => $desc];
        }
    }
    return null;
}

/** "Kondisyon durumuna dikkat ediniz" kutusu (sahaf vitrini ve sahaf kitap sayfası) */
function condition_guide_html($highlight = '') {
    $hl = $highlight !== '' ? (condition_description($highlight)['name'] ?? '') : '';
    $out = '<div class="condition-guide border border-warning rounded-4 bg-warning bg-opacity-10 p-3 fs-7">';
    $out .= '<div class="fw-bold text-dark mb-2"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>KONDİSYON DURUMUNA DİKKAT EDİNİZ</div>';
    $out .= '<ul class="list-unstyled mb-0">';
    foreach (condition_guide() as $name => $desc) {
        $on = $name === $hl;
        $out .= '<li class="mb-1' . ($on ? ' bg-white rounded-3 px-2 py-1 border border-warning' : '') . '"><b class="text-danger">' . e($name) . ':</b> <span class="text-secondary">' . e($desc) . '</span></li>';
    }
    return $out . '</ul></div>';
}

/** Üst çubuktaki müşteri bağlantısı: girişliyse "Hesabım", değilse "Giriş Yap / Üye Ol" */
function customer_nav_link($class = '') {
    if (!empty($_SESSION['customer_user'])) {
        $n = function_exists('bq_customer_unread_count') ? bq_customer_unread_count($_SESSION['customer_user']['id']) : 0;
        return '<a href="hesap.php' . ($n ? '#sorularim' : '') . '" class="' . e($class) . '"><i class="bi bi-person-circle me-1"></i>Hesabım'
            . ($n ? ' <span class="badge bg-danger" title="Sorularınıza gelen okunmamış yanıt">' . $n . '</span>' : '') . '</a>';
    }
    return '<a href="hesap.php?a=giris" class="' . e($class) . '"><i class="bi bi-person me-1"></i>Giriş Yap</a>'
        . '<a href="hesap.php?a=kayit" class="' . e($class) . ' fw-semibold"><i class="bi bi-person-plus me-1"></i>Üye Ol</a>';
}
