<?php
/**
 * "BENİ HATIRLA": satıcı paneli ve müşteri hesabı için kalıcı giriş (30 gün).
 *  - Çerez "seçici:doğrulayıcı" biçimindedir. Veritabanında yalnızca doğrulayıcının SHA-256 özeti tutulur;
 *    çerez çalınsa bile veritabanından giriş anahtarı üretilemez.
 *  - Doğrulayıcı her girişte yenilenmez: aynı anda açılan iki sekme birbirinin çerezini geçersiz kılıp kullanıcıyı
 *    çıkarmasın. Yanlış doğrulayıcı yalnızca reddedilir.
 *  - Kayıt hesabın şifre özetinin bir parmak iziyle bağlıdır: şifre değişince (ya da sıfırlanınca) bütün
 *    "beni hatırla" girişleri kendiliğinden geçersiz olur.
 *  - Çıkış o cihazın kaydını ve çerezini siler. Satıcı çerezi yalnızca /satici/ yolunda gönderilir.
 *  - Mağaza pasife alınır / onayı kalkarsa ya da müşteri hesabı kapatılırsa otomatik giriş yapılmaz.
 */
if (!defined('SITE_URL')) exit;

define('REMEMBER_DAYS', 30);
define('REMEMBER_KINDS', [
    'store'    => ['cookie' => 'yk_rs', 'path' => '/satici/'],
    'customer' => ['cookie' => 'yk_rc', 'path' => '/'],
]);

function remember_ensure_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    global $pdo;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, subject_id INTEGER NOT NULL,
            selector CHAR(24) NOT NULL UNIQUE, validator_hash CHAR(64) NOT NULL, pw_tag CHAR(16) NOT NULL, created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL, last_used_at DATETIME NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS ix_remember_subject ON remember_tokens (kind, subject_id)");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (id INT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(16) NOT NULL, subject_id INT NOT NULL,
            selector CHAR(24) NOT NULL, validator_hash CHAR(64) NOT NULL, pw_tag CHAR(16) NOT NULL, created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL, last_used_at DATETIME NULL, UNIQUE KEY ux_remember_selector (selector), INDEX ix_remember_subject (kind, subject_id))
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
}

/** Şifre özetinden türetilen parmak izi: şifre değişince eski kayıtlar tutmaz */
function remember_pw_tag(string $password_hash): string {
    return substr(hash('sha256', 'remember|' . $password_hash), 0, 16);
}

function remember_set_cookie(string $kind, string $value, int $expires): void {
    $k = REMEMBER_KINDS[$kind];
    if (headers_sent()) return;
    setcookie($k['cookie'], $value, [
        'expires'  => $expires,
        'path'     => $k['path'],
        'secure'   => !empty($GLOBALS['is_https']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Girişte "Beni hatırla" işaretliyse çağrılır */
function remember_issue(string $kind, int $subject_id, string $password_hash): void {
    if (!isset(REMEMBER_KINDS[$kind]) || $subject_id <= 0) return;
    remember_ensure_table();
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $now = time();
    $expires = $now + REMEMBER_DAYS * 86400;
    // Süresi geçmiş kayıtları temizle; hesap başına en çok 10 cihaz (fazlası en eskiden silinir)
    db_query("DELETE FROM remember_tokens WHERE expires_at < ?", [date('Y-m-d H:i:s', $now)]);
    $old = db_fetch_all("SELECT id FROM remember_tokens WHERE kind = ? AND subject_id = ? ORDER BY id DESC", [$kind, $subject_id]);
    foreach (array_slice($old, 9) as $o) db_query("DELETE FROM remember_tokens WHERE id = ?", [(int)$o['id']]);
    db_query("INSERT INTO remember_tokens (kind, subject_id, selector, validator_hash, pw_tag, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
        [$kind, $subject_id, $selector, hash('sha256', $validator), remember_pw_tag($password_hash), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $expires)]);
    remember_set_cookie($kind, $selector . ':' . $validator, $expires);
}

/** Çıkışta: bu cihazın kaydını ve çerezini siler */
function remember_forget(string $kind): void {
    if (!isset(REMEMBER_KINDS[$kind])) return;
    $raw = (string)($_COOKIE[REMEMBER_KINDS[$kind]['cookie']] ?? '');
    if ($raw !== '') {
        if (preg_match('/^([0-9a-f]{24}):[0-9a-f]{64}$/', $raw, $m)) {
            remember_ensure_table();
            db_query("DELETE FROM remember_tokens WHERE kind = ? AND selector = ?", [$kind, $m[1]]);
        }
        remember_set_cookie($kind, '', time() - 3600);
        unset($_COOKIE[REMEMBER_KINDS[$kind]['cookie']]);
    }
}

/**
 * Çerezi doğrular. Geçerliyse hesabı döndürür; değilse çerezi siler, null döner.
 * $load(subject_id) hesabı döndürür (pasif/onaysız hesap için null); hesabın password_hash alanı olmalı.
 */
function remember_consume(string $kind, callable $load): ?array {
    $raw = (string)($_COOKIE[REMEMBER_KINDS[$kind]['cookie']] ?? '');
    if ($raw === '') return null;
    if (!preg_match('/^([0-9a-f]{24}):([0-9a-f]{64})$/', $raw, $m)) {
        remember_set_cookie($kind, '', time() - 3600);
        return null;
    }
    remember_ensure_table();
    $row = db_fetch("SELECT * FROM remember_tokens WHERE kind = ? AND selector = ?", [$kind, $m[1]]);
    if (!$row) {
        remember_set_cookie($kind, '', time() - 3600);
        return null;
    }
    if (!hash_equals((string)$row['validator_hash'], hash('sha256', $m[2]))) {
        remember_set_cookie($kind, '', time() - 3600);
        return null;
    }
    $acct = strtotime((string)$row['expires_at']) >= time() ? $load((int)$row['subject_id']) : null;
    if (!$acct || !hash_equals((string)$row['pw_tag'], remember_pw_tag((string)($acct['password_hash'] ?? '')))) {
        db_query("DELETE FROM remember_tokens WHERE id = ?", [(int)$row['id']]);
        remember_set_cookie($kind, '', time() - 3600);
        return null;
    }
    // Süre uzamaz: en çok 30 gün, sonra yeniden şifre sorulur
    db_query("UPDATE remember_tokens SET last_used_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$row['id']]);
    return $acct;
}

/**
 * Oturumdaki satıcı / yönetici girişinin şifresi o girişten bu yana değiştiyse (şifremi unuttum, yönetici değiştirdi)
 * giriş düşürülür: başkasının elindeki eski oturum da şifre değişince kapanır. Girişte şifre parmak izi oturuma yazılır;
 * parmak izi olmayan eski oturumlara ilk istekte yazılır.
 */
function session_pw_guard(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    foreach ([['store_user', "SELECT password_hash, is_active FROM stores WHERE id = ?"], ['admin_user', "SELECT password_hash, status AS is_active FROM users WHERE id = ? AND role = 'admin'"]] as [$key, $sql]) {
        if (empty($_SESSION[$key]['id'])) continue;
        $row = db_fetch($sql, [(int)$_SESSION[$key]['id']]);
        $tag = $row ? remember_pw_tag((string)$row['password_hash']) : '';
        if (!$row) { unset($_SESSION[$key]); continue; }
        if (empty($_SESSION[$key]['pw'])) { $_SESSION[$key]['pw'] = $tag; continue; }
        if (!hash_equals((string)$_SESSION[$key]['pw'], $tag)) unset($_SESSION[$key]);
    }
}

/** config.php oturumu açtıktan sonra çağırır: oturumda giriş yoksa ve çerez varsa otomatik giriş */
function remember_autologin(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $in_seller = strpos($script, '/satici/') !== false;

    if ($in_seller && empty($_SESSION['store_user']) && !empty($_COOKIE[REMEMBER_KINDS['store']['cookie']])
        && strpos($script, '/satici/logout.php') === false) {
        $store = remember_consume('store', function ($id) {
            $s = db_fetch("SELECT * FROM stores WHERE id = ?", [$id]);
            if (!$s || !(int)$s['is_active'] || ($s['approval_status'] ?? 'approved') !== 'approved') return null;
            return $s;
        });
        if ($store) {
            session_regenerate_id(true);
            $_SESSION['store_user'] = ['id' => (int)$store['id'], 'name' => $store['name'], 'username' => $store['username'], 'pw' => remember_pw_tag((string)$store['password_hash'])];
            log_action('Satıcı Girişi', 'Stores', $store['id'], 'Satıcı paneline "beni hatırla" ile giriş: ' . $store['username']);
        }
    }

    if (empty($_SESSION['customer_user']) && !empty($_COOKIE[REMEMBER_KINDS['customer']['cookie']])
        && !(basename($script) === 'hesap.php' && ($_GET['a'] ?? '') === 'cikis')) {
        $u = remember_consume('customer', function ($id) {
            $u = db_fetch("SELECT * FROM users WHERE id = ? AND role = 'customer'", [$id]);
            return $u && $u['status'] === 'active' ? $u : null;
        });
        if ($u) {
            session_regenerate_id(true);
            $_SESSION['customer_user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']];
            db_query("UPDATE users SET last_login_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$u['id']]);
        }
    }
}
