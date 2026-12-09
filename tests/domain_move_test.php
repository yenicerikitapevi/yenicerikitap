<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/domain_move_test.php  (geçici bir SQLite veritabanında config.php kurulur; gerçek veriye dokunmaz)
// Alan adı / marka değişikliği: eski adres yönlendirme kararı, kanonik adres seçimi ve ayarlar göçü.
$root = sys_get_temp_dir() . '/domain-move-test-' . bin2hex(random_bytes(8));
mkdir($root); mkdir($root . '/uploads');
putenv('DB_DRIVER=sqlite'); putenv('SQLITE_PATH=' . $root . '/t.db'); putenv('UPLOAD_DIR=' . $root . '/uploads');
require __DIR__ . '/../config.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

try {
    $new = 'https://kitaplarinefendisi.com';

    // --- Yönlendirme kararı (saf fonksiyon) ---
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', '/kitap/nutuk?x=1&y=2') === $new . '/kitap/nutuk?x=1&y=2', 'Old host GET redirects, URI and query preserved');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', '/') === $new . '/', 'Old host root redirects');
    check(domain_redirect_target(true, 'www.yenicerikitabevi.com', 'GET', '/blog') === $new . '/blog', 'www old host redirects');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'HEAD', '/category.php') === $new . '/category.php', 'HEAD redirects');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'head', '/a') === $new . '/a', 'Method is case-insensitive');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'POST', '/contact.php') === null, 'POST is never redirected');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'PUT', '/x') === null && domain_redirect_target(true, 'yenicerikitabevi.com', 'OPTIONS', '/x') === null, 'Other methods not redirected');
    foreach (['/api/nkapp/login', '/api/nkapp', '/api/', '/api', '/api/blog_cron.php?k=1', '/nk/aktar.js', '/nk/api.php', '/nk', '/paytr_callback.php', '/paytr_callback.php?a=b', '//api/nkapp', '/%61pi/nkapp'] as $p) {
        check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', $p) === null, "Machine endpoint exempt: $p");
        check(domain_redirect_target(true, 'www.yenicerikitabevi.com', 'HEAD', $p) === null, "Machine endpoint exempt on www (HEAD): $p");
    }
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', '/apiler') === $new . '/apiler', 'Only the /api/ folder is exempt, not /apiler');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', '/nkx.php') === $new . '/nkx.php', 'Only the /nk/ folder is exempt, not /nkx.php');
    check(domain_redirect_target(true, 'kitaplarinefendisi.com', 'GET', '/') === null, 'New host never redirected');
    check(domain_redirect_target(true, 'www.kitaplarinefendisi.com', 'GET', '/') === null, 'New www host left to .htaccess');
    check(domain_redirect_target(true, 'yenicerikitap.onrender.com', 'GET', '/') === null && domain_redirect_target(true, 'localhost:8000', 'GET', '/') === null, 'Other hosts (Render, localhost) not redirected');
    check(domain_redirect_target(true, 'evil-yenicerikitabevi.com', 'GET', '/') === null && domain_redirect_target(true, 'yenicerikitabevi.com.evil.net', 'GET', '/') === null, 'Look-alike hosts not redirected');
    check(domain_redirect_target(false, 'yenicerikitabevi.com', 'GET', '/kitap/nutuk') === null, 'Toggle off: no redirect');
    check(domain_redirect_target(true, 'yenicerikitabevi.com:443', 'GET', '/a') === $new . '/a' && domain_redirect_target(true, 'www.yenicerikitabevi.com:8080', 'GET', '/b') === $new . '/b', 'Port stripped from host');
    check(domain_redirect_target(true, 'YeniceriKitabevi.COM', 'GET', '/a') === $new . '/a' && domain_redirect_target(true, 'WWW.YENICERIKITABEVI.COM', 'GET', '/b') === $new . '/b', 'Host is case-insensitive');
    check(domain_redirect_target(true, 'yenicerikitabevi.com.', 'GET', '/a') === $new . '/a', 'Trailing dot in host tolerated');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', 'http://evil.example/x') === $new . '/', 'Absolute-form URI cannot change the target host');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', '//evil.example/x') === $new . '//evil.example/x' && parse_url($new . '//evil.example/x', PHP_URL_HOST) === 'kitaplarinefendisi.com', 'Protocol-relative path stays on the new host');
    check(domain_redirect_target(true, 'yenicerikitabevi.com', 'GET', "/a\r\nSet-Cookie: x=1") === $new . '/', 'CR/LF in URI not echoed into Location');

    // --- Kanonik adres seçimi ---
    check(seo_default_canonical('', false) === 'https://yenicerikitabevi.com', 'Canonical: old domain while redirect is off');
    check(seo_default_canonical(false, true) === 'https://kitaplarinefendisi.com', 'Canonical: new domain when redirect is on');
    check(seo_default_canonical('https://ornek.test/', true) === 'https://ornek.test', 'Canonical: CANONICAL_URL env wins (trailing slash trimmed)');
    check(CANONICAL_URL === (getenv('CANONICAL_URL') ? rtrim(getenv('CANONICAL_URL'), '/') : 'https://yenicerikitabevi.com'), 'CANONICAL_URL defined from default setting (redirect off)');

    // --- Yeni kurulum tohum verisi ---
    check(APP_NAME === 'Kitapların Efendisi' && SEO_BRAND === 'Kitapların Efendisi', 'APP_NAME and SEO_BRAND renamed');
    check(strpos(setting('site_title'), 'Kitapların Efendisi') === 0 && setting('site_email') === 'iletisim@kitaplarinefendisi.com', 'Seed settings use the new brand and e-mail');
    check(setting('domain_redirect') === '0' && setting('brand_migrated_v1') === '1', 'Seed: redirect off, migration flag set');

    // --- Ayarlar göçü (mevcut veritabanı) ---
    check(brand_migrate_value('smtp_user', 'iletisim@yenicerikitabevi.com') === null && brand_migrate_value('smtp_host', 'mail.yenicerikitabevi.com') === null, 'brand_migrate_value skips smtp_*');
    check(brand_migrate_value('payment_api_key', 'Yeniçeri Kitabevi') === null && brand_migrate_value('payment_merchant_salt', 'https://yenicerikitabevi.com') === null && brand_migrate_value('nk_api_key', 'yenicerikitabevi.com') === null, 'brand_migrate_value skips secrets');
    check(brand_migrate_value('site_title', 'Kitap') === null, 'brand_migrate_value returns null when nothing changes');
    check(brand_migrate_value('order_notify_email', 'iletisim@yenicerikitabevi.com', true) === null && brand_migrate_value('site_email', 'iletisim@yenicerikitabevi.com', true) === null, 'E-mail keys never migrated, even with domains');
    check(brand_migrate_value('nk_app_download_url', 'https://yenicerikitabevi.com/a.zip') === null, 'URLs not migrated without the domain step');

    $old = [
        'site_title'          => 'Yeniçeri Kitabevi | Kitabın Güvenli ve Hızlı Adresi',
        'site_description'    => "Binlerce kitap Yeniçeri Kitabevi'nde. YENİÇERİ KİTABEVİ güvencesiyle.",
        'site_email'          => 'iletisim@yenicerikitabevi.com',
        'mail_from_name'      => 'Yeniçeri Kitabevi',
        'mail_from_email'     => 'iletisim@yenicerikitabevi.com',
        'order_notify_email'  => 'iletisim@yenicerikitabevi.com',
        'contact_note'        => 'Yazın: siparis@yenicerikitabevi.com',
        'nk_app_download_url' => 'https://www.yenicerikitabevi.com/downloads/kitapaktar-guncel.zip',
        'social_x'            => 'https://x.com/yenicerikitabevi',
        'legal_note'          => 'Adres: yenicerikitabevi.com/legal.php ve http://yenicerikitabevi.com/kvkk',
        'smtp_user'           => 'iletisim@yenicerikitabevi.com',
        'smtp_host'           => 'mail.yenicerikitabevi.com',
        'smtp_pass'           => 'Yeniçeri Kitabevi https://yenicerikitabevi.com',
        'payment_merchant_id' => 'yenicerikitabevi.com',
        'payment_api_key'     => 'Yeniçeri Kitabevi',
        'brand_migrated_v1'   => '0',
        'domain_redirect'     => '0',
    ];
    foreach ($old as $k => $v) {
        if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$k])) {
            db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$v, $k]);
        } else {
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$k, $v]);
        }
    }
    get_settings(true);
    check(setting('site_title') === $old['site_title'], 'Old values loaded (simulated live database)');

    require_once __DIR__ . '/../_blog.php';
    blog_ensure_schema();
    db_query("INSERT INTO blog_posts (title, slug, content, author_name, author_type, status, created_at, updated_at) VALUES ('T', 't-brand', 'x', 'Yeniçeri Kitabevi (yapay zekâ destekli)', 'ai', 'taslak', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    db_query("INSERT INTO blog_posts (title, slug, content, author_name, author_type, status, created_at, updated_at) VALUES ('U', 'u-brand', 'x', 'Okur', 'user', 'taslak', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $n = brand_migrate_settings();
    $get = function ($k) { return db_fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$k])['setting_value'] ?? null; };
    check($n === 3, "Migration changed 3 keys (got $n)");
    check($get('site_title') === 'Kitapların Efendisi | Kitabın Güvenli ve Hızlı Adresi', 'site_title migrated');
    check($get('site_description') === "Binlerce kitap Kitapların Efendisi'nde. KİTAPLARIN EFENDİSİ güvencesiyle.", 'Brand with suffix and all-caps brand migrated');
    check($get('mail_from_name') === 'Kitapların Efendisi', 'mail_from_name migrated');
    check($get('site_email') === 'iletisim@yenicerikitabevi.com', 'site_email (mailbox) untouched');
    check($get('mail_from_email') === 'iletisim@yenicerikitabevi.com', 'mail_from_email (SMTP sender) untouched');
    check($get('order_notify_email') === 'iletisim@yenicerikitabevi.com', 'order_notify_email (delivery address) untouched');
    check($get('nk_app_download_url') === $old['nk_app_download_url'] && $get('legal_note') === $old['legal_note'], 'URLs untouched while redirect is off');
    foreach (['smtp_user', 'smtp_host', 'smtp_pass', 'payment_merchant_id', 'payment_api_key'] as $k) {
        check($get($k) === $old[$k], "Credential/SMTP key untouched: $k");
    }
    check($get('brand_migrated_v1') === '1', 'Migration flag set');
    check(db_fetch("SELECT author_name FROM blog_posts WHERE slug = 't-brand'")['author_name'] === 'Kitapların Efendisi (yapay zekâ destekli)', 'AI blog post author name migrated');
    check(db_fetch("SELECT author_name FROM blog_posts WHERE slug = 'u-brand'")['author_name'] === 'Okur', 'Other blog authors untouched');

    // Alan adı adımı: yönlendirme kapalıyken çalışmaz, açılınca bir kez çalışır
    check(brand_migrate_domains() === 0 && $get('brand_migrated_domain_v1') === null, 'Domain step does nothing while redirect is off');
    db_query("UPDATE settings SET setting_value = '1' WHERE setting_key = 'domain_redirect'");
    get_settings(true);
    $n = brand_migrate_domains();
    check($n === 2, "Domain step changed 2 keys (got $n)");
    check($get('nk_app_download_url') === 'https://kitaplarinefendisi.com/downloads/kitapaktar-guncel.zip', 'Old domain in URLs (www) migrated');
    check($get('legal_note') === 'Adres: kitaplarinefendisi.com/legal.php ve http://kitaplarinefendisi.com/kvkk', 'Bare domain and http URL migrated');
    check($get('social_x') === 'https://x.com/yenicerikitabevi', 'Unrelated URLs untouched');
    check($get('site_email') === 'iletisim@yenicerikitabevi.com' && $get('order_notify_email') === 'iletisim@yenicerikitabevi.com' && $get('contact_note') === $old['contact_note'], 'E-mail addresses untouched by the domain step');
    check($get('brand_migrated_domain_v1') === '1' && brand_migrate_domains() === 0, 'Domain step flag set, second run is a no-op');
    db_query("UPDATE settings SET setting_value = '0' WHERE setting_key = 'domain_redirect'");
    get_settings(true);
    check(setting('site_title') === 'Kitapların Efendisi | Kitabın Güvenli ve Hızlı Adresi' && setting('brand_migrated_v1') === '1', 'setting() cache refreshed after migration');

    // İkinci çalıştırma: bayrak var, hiçbir şey değişmez
    db_query("UPDATE settings SET setting_value = 'Yeniçeri Kitabevi elle yazıldı' WHERE setting_key = 'mail_from_name'");
    get_settings(true);
    check(brand_migrate_settings() === 0 && $get('mail_from_name') === 'Yeniçeri Kitabevi elle yazıldı', 'Second run is a no-op (idempotent, flag respected)');
    $count = (int)db_fetch("SELECT COUNT(*) AS c FROM settings WHERE setting_key = 'brand_migrated_v1'")['c'];
    check($count === 1, 'Flag row not duplicated');

    // Bayrak satırı hiç yokken de çalışır (MySQL'de schema.sql ile kurulmuş eski veritabanı)
    db_query("DELETE FROM settings WHERE setting_key = 'brand_migrated_v1'");
    get_settings(true);
    check(brand_migrate_settings() === 1 && $get('mail_from_name') === 'Kitapların Efendisi elle yazıldı' && $get('brand_migrated_v1') === '1', 'Runs when flag row is missing and inserts it');
    $after = db_fetch_all("SELECT setting_key, setting_value FROM settings ORDER BY setting_key");
    get_settings(true);
    brand_migrate_settings();
    check(db_fetch_all("SELECT setting_key, setting_value FROM settings ORDER BY setting_key") === $after, 'Repeated runs leave the table unchanged');

    // settings tablosu yoksa: istisna atar (config.php bunu yakalar), PHP hatasıyla durmaz
    global $pdo;
    $real = $pdo;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $threw = false;
    try { get_settings(true); brand_migrate_settings(); } catch (Throwable $e) { $threw = true; }
    $pdo = $real;
    get_settings(true);
    check($threw, 'Missing settings table raises a catchable exception (config.php wraps it in try/catch)');

    echo "ALL PASS\n";
} finally {
    $pdo = null;
    foreach (glob($root . '/uploads/*') ?: [] as $f) @unlink($f);
    @rmdir($root . '/uploads');
    foreach (glob($root . '/*') ?: [] as $f) @unlink($f);
    @rmdir($root);
}
