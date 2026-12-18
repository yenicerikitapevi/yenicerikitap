<?php
/**
 * ŞİFREMİ UNUTTUM: satıcı (stores) ve yönetici (users, role=admin) için e-postayla şifre yenileme.
 *  - Bağlantı 1 saat geçerli; veritabanında yalnızca bağlantı anahtarının SHA-256 özeti tutulur, tek kullanımlık.
 *  - Hesabın var olup olmadığı ekranda belli edilmez (her durumda aynı mesaj).
 *  - Aynı hesaba en çok 10 dakikada bir e-posta; aynı oturumdan 15 dakikada en çok 5 istek.
 *  - Şifre değişince o hesabın açık oturumları da düşer (_remember.php → session_pw_guard).
 *  - Şifre değişince "beni hatırla" girişleri kendiliğinden geçersiz olur (_remember.php, şifre parmak izi).
 */
if (!defined('SITE_URL')) exit;

define('PW_RESET_KINDS', [
    'store' => ['table' => 'stores', 'where' => "approval_status = 'approved' AND is_active = 1", 'page' => 'satici/sifre.php', 'login' => 'login.php', 'label' => 'Satıcı Paneli'],
    'admin' => ['table' => 'users',  'where' => "role = 'admin' AND status = 'active'",            'page' => 'admin/sifre.php',  'login' => 'login.php', 'label' => 'Yönetim Paneli'],
]);

function pw_reset_csrf(): string {
    if (empty($_SESSION['pw_reset_csrf'])) $_SESSION['pw_reset_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['pw_reset_csrf'];
}
function pw_reset_csrf_ok(): bool {
    return !empty($_SESSION['pw_reset_csrf']) && hash_equals($_SESSION['pw_reset_csrf'], (string)($_POST['csrf'] ?? ''));
}
/** Aynı oturumdan 15 dakikada en çok $max istek */
function pw_reset_rate_ok(int $max = 5): bool {
    $_SESSION['pw_reset_times'] = array_values(array_filter($_SESSION['pw_reset_times'] ?? [], fn($t) => $t > time() - 900));
    if (count($_SESSION['pw_reset_times']) >= $max) return false;
    $_SESSION['pw_reset_times'][] = time();
    return true;
}

/**
 * Kullanıcı adı ya da e-postayla hesabı bulur, uygunsa bağlantı gönderir. Sonuç dışarıya söylenmez.
 * Bir firma aynı e-postayla birden çok dükkân açabilir: e-posta birden çok dükkânla eşleşirse her dükkâna ayrı
 * bağlantı gider (e-postada dükkân adı ve kullanıcı adı yazar). Kullanıcı adı yazılırsa yalnızca o dükkân.
 */
function pw_reset_request(string $kind, string $ident): void {
    $k = PW_RESET_KINDS[$kind];
    $ident = mb_strtolower(trim($ident), 'UTF-8');
    if ($ident === '') return;
    if ($kind === 'store') {
        $by_user = db_fetch("SELECT * FROM stores WHERE LOWER(username) = ? AND {$k['where']} LIMIT 1", [$ident]);
        $accts = $by_user ? [$by_user] : db_fetch_all("SELECT * FROM stores WHERE LOWER(email) = ? AND {$k['where']} ORDER BY id LIMIT 5", [$ident]);
    } else {
        $accts = db_fetch_all("SELECT * FROM users WHERE LOWER(email) = ? AND {$k['where']} LIMIT 1", [$ident]);
    }
    foreach ($accts as $acct) pw_reset_send($kind, $acct);
}

/** Tek hesaba şifre yenileme bağlantısı gönderir (10 dakikada en çok bir kez) */
function pw_reset_send(string $kind, array $acct): void {
    $k = PW_RESET_KINDS[$kind];
    if (!filter_var((string)($acct['email'] ?? ''), FILTER_VALIDATE_EMAIL)) return;
    // Aynı hesaba 10 dakikada bir: önceki bağlantı 50 dakikadan fazla geçerliyse yeni e-posta gönderilmez
    if (!empty($acct['reset_expires']) && strtotime((string)$acct['reset_expires']) > time() + 3600 - 600) return;
    $raw = bin2hex(random_bytes(24));
    db_query("UPDATE {$k['table']} SET reset_token_hash = ?, reset_expires = ? WHERE id = ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() + 3600), (int)$acct['id']]);
    $url = abs_url($k['page'] . '?t=' . $raw);
    $name = (string)($acct['contact_name'] ?? '') ?: (string)$acct['name'];
    $who = $kind === 'store' ? ' (dükkân: <b>' . e($acct['name']) . '</b>, kullanıcı adınız: <b>' . e($acct['username']) . '</b>)' : '';
    $html = mail_layout('Şifre yenileme', '<p>Merhaba ' . e($name) . ',</p><p>Kitapların Efendisi ' . e($k['label']) . ' şifrenizi yenilemek için aşağıdaki düğmeye tıklayın' . $who . '. Bağlantı 1 saat geçerlidir ve bir kez kullanılabilir.</p>'
        . mail_button($url, 'Yeni Şifre Belirle') . '<p style="color:#888;font-size:13px">Bu isteği siz yapmadıysanız bu e-postayı dikkate almayın; şifreniz değişmez.</p>');
    $text = "Merhaba {$name},\n\n{$k['label']} şifrenizi yenilemek için (1 saat geçerli): {$url}\n"
        . ($kind === 'store' ? "Dükkân: {$acct['name']}\nKullanıcı adınız: {$acct['username']}\n" : '') . "\nBu isteği siz yapmadıysanız dikkate almayın.";
    send_mail($acct['email'], 'Kitapların Efendisi - Şifre yenileme' . ($kind === 'store' ? ' (' . $acct['name'] . ')' : ''), $html, $text, 'hesap');
    log_action('Şifre Yenileme İstendi', $kind === 'store' ? 'Stores' : 'Auth', $acct['id'], $k['label'] . ' şifre yenileme bağlantısı e-postayla gönderildi.');
}

/** Bağlantı anahtarına ait geçerli hesap (yoksa null) */
function pw_reset_find(string $kind, string $raw): ?array {
    if (!preg_match('/^[0-9a-f]{48}$/', $raw)) return null;
    $k = PW_RESET_KINDS[$kind];
    $acct = db_fetch("SELECT * FROM {$k['table']} WHERE reset_token_hash = ? AND {$k['where']}", [hash('sha256', $raw)]);
    if (!$acct || strtotime((string)$acct['reset_expires']) < time()) return null;
    return $acct;
}

/** Yeni şifreyi kaydeder; hata metni ya da '' döner */
function pw_reset_apply(string $kind, string $raw, string $pass, string $pass2): string {
    $acct = pw_reset_find($kind, $raw);
    if (!$acct) return 'Bağlantının süresi dolmuş ya da geçersiz. Lütfen yeni bağlantı isteyin.';
    if (strlen($pass) < 8) return 'Şifre en az 8 karakter olmalı.';
    if ($pass !== $pass2) return 'Şifreler birbiriyle aynı değil.';
    $k = PW_RESET_KINDS[$kind];
    $st = db_query("UPDATE {$k['table']} SET password_hash = ?, reset_token_hash = NULL, reset_expires = NULL WHERE id = ? AND reset_token_hash = ?",
        [password_hash($pass, PASSWORD_DEFAULT), (int)$acct['id'], hash('sha256', $raw)]);
    if ($st->rowCount() !== 1) return 'Bağlantı az önce kullanıldı. Lütfen yeni bağlantı isteyin.';
    if ($kind === 'store') db_query("UPDATE stores SET plain_hint = NULL WHERE id = ?", [(int)$acct['id']]);
    log_action('Şifre Yenilendi', $kind === 'store' ? 'Stores' : 'Auth', $acct['id'], $k['label'] . ' şifresi e-posta bağlantısıyla yenilendi.');
    return '';
}

/** İki sayfanın (satıcı / yönetici) ortak ekranı */
function pw_reset_page(string $kind): void {
    $k = PW_RESET_KINDS[$kind];
    $raw = (string)($_GET['t'] ?? $_POST['t'] ?? '');
    $error = '';
    $notice = '';
    $done = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!pw_reset_csrf_ok()) {
            $error = 'Oturum süresi doldu. Lütfen formu yeniden gönderin.';
        } elseif ($raw !== '') {
            $error = pw_reset_apply($kind, $raw, (string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
            if ($error === '') $done = true;
        } elseif (!pw_reset_rate_ok()) {
            $error = 'Çok fazla deneme yapıldı. Lütfen 15 dakika sonra yeniden deneyin.';
        } else {
            pw_reset_request($kind, (string)($_POST['ident'] ?? ''));
            $notice = 'Bilgiler bir hesapla eşleşiyorsa, hesaba kayıtlı e-posta adresine şifre yenileme bağlantısı gönderildi. Gelen kutunuzu (ve istenmeyen/spam klasörünü) kontrol edin.';
        }
    }
    $valid = $raw !== '' && !$done ? (bool)pw_reset_find($kind, $raw) : false;
    $csrf = pw_reset_csrf();
    $help_mail = setting('site_email', '');
    $help_phone = setting('site_phone', '');
    ?><!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Şifremi Unuttum | <?= e($k['label']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body { background: linear-gradient(135deg, #000000 0%, #16161e 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
        .login-card { width: 100%; max-width: 420px; border-radius: 20px; background: #fff; box-shadow: 0 20px 40px rgba(0,0,0,.6); border: 2px solid #e61919; }
        .fs-7 { font-size: .9rem; }
    </style>
    <link rel="icon" href="/favicon.ico?v=3" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=3"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=3">
</head>
<body>
    <div class="login-card p-4 p-md-5">
        <div class="text-center mb-4">
            <img src="../assets/images/logo_horizontal.png?v=3" alt="Kitapların Efendisi" style="height: 72px; max-width: 100%; object-fit: contain;" class="mb-3">
            <h5 class="fw-bold text-dark mb-1"><?= e($k['label']) ?> · Şifre</h5>
        </div>
        <?php if ($error): ?><div class="alert alert-danger fs-7 py-2"><?= e($error) ?></div><?php endif; ?>
        <?php if ($notice): ?><div class="alert alert-success fs-7 py-2"><?= e($notice) ?></div><?php endif; ?>

        <?php if ($done): ?>
            <div class="alert alert-success fs-7">Yeni şifreniz kaydedildi. Artık yeni şifrenizle giriş yapabilirsiniz.</div>
            <a href="<?= e($k['login']) ?>" class="btn btn-danger w-100 fw-bold">Giriş Yap</a>
        <?php elseif ($raw !== '' && $valid): ?>
            <form method="POST" action="?t=<?= e($raw) ?>">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="t" value="<?= e($raw) ?>">
                <label class="form-label fw-semibold fs-7 text-secondary" for="p1">Yeni şifre (en az 8 karakter)</label>
                <input type="password" name="password" id="p1" class="form-control mb-3" minlength="8" required autocomplete="new-password" autofocus>
                <label class="form-label fw-semibold fs-7 text-secondary" for="p2">Yeni şifre (tekrar)</label>
                <input type="password" name="password2" id="p2" class="form-control mb-4" minlength="8" required autocomplete="new-password">
                <button class="btn btn-danger w-100 fw-bold">Şifremi Kaydet</button>
            </form>
        <?php elseif ($raw !== ''): ?>
            <div class="alert alert-warning fs-7">Bu bağlantının süresi dolmuş ya da daha önce kullanılmış.</div>
            <a href="sifre.php" class="btn btn-outline-danger w-100 fw-bold">Yeni bağlantı iste</a>
        <?php else: ?>
            <p class="fs-7 text-muted">Hesabınıza kayıtlı <?= $kind === 'store' ? 'kullanıcı adınızı ya da e-posta adresinizi' : 'e-posta adresinizi' ?> yazın; kayıtlı e-postanıza şifre yenileme bağlantısı gönderelim.</p>
            <form method="POST" action="sifre.php">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <label class="form-label fw-semibold fs-7 text-secondary" for="id1"><?= $kind === 'store' ? 'Kullanıcı adı veya e-posta' : 'E-posta' ?></label>
                <input type="<?= $kind === 'store' ? 'text' : 'email' ?>" name="ident" id="id1" class="form-control mb-4" required autofocus autocomplete="username">
                <button class="btn btn-danger w-100 fw-bold"><i class="bi bi-envelope me-1"></i> Bağlantı Gönder</button>
            </form>
            <?php if ($kind === 'store'): ?>
                <div class="fs-7 text-muted mt-3">Hesabınızda e-posta kayıtlı değilse ya da e-posta gelmezse site yöneticisine yazın<?= $help_mail || $help_phone ? ': ' : '.' ?>
                    <?php if ($help_mail): ?><a href="mailto:<?= e($help_mail) ?>"><?= e($help_mail) ?></a><?php endif; ?><?= $help_mail && $help_phone ? ' · ' : '' ?><?= e($help_phone) ?></div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="text-center mt-4"><a href="<?= e($k['login']) ?>" class="fs-7 text-secondary"><i class="bi bi-arrow-left me-1"></i>Girişe dön</a></div>
    </div>
</body>
</html>
<?php
}
