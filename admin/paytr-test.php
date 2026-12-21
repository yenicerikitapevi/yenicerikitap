<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../_paytr_admin_test.php';
auth_check('admin');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$csrf = $_SESSION['paytr_admin_csrf'] ?? '';
if (!$csrf) $csrf = $_SESSION['paytr_admin_csrf'] = bin2hex(random_bytes(32));
$oid = $_SESSION['paytr_admin_oid'] ?? '';
$ready = paytr_enabled();
$error = '';
$status = null;
$token = '';
try {
    if ($ready) {
        paytr_admin_test_schema($pdo);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
                http_response_code(403);
                throw new DomainException('Oturum doğrulanmadı. Sayfayı yenileyin.');
            }
            if (paytr_admin_test_status($pdo, $oid) === 'pending') {
                $latest = (int)($_SESSION['paytr_admin_started'] ?? 0);
                if ($latest > time() - (PAYTR_TIMEOUT_MINUTES * 60)) {
                    throw new DomainException('Önceki testin bildirimi bekleniyor. Aynı formu tekrar göndermeyin.');
                }
                paytr_admin_test_stop($pdo, $oid);
            }
            $oid = $_SESSION['paytr_admin_oid'] = paytr_admin_test_create($pdo);
            $_SESSION['paytr_admin_started'] = time();
            $r = paytr_get_token([
                'merchant_oid' => $oid, 'email' => 'odeme-testi@example.com', 'total' => PAYTR_ADMIN_TEST_AMOUNT / 100,
                'user_name' => 'Örnek Test Alıcı', 'user_address' => 'Örnek Mahalle Test Sokak No 1 Ankara',
                'user_phone' => '05555555555', 'basket' => [['PayTR yönetici testi', PAYTR_ADMIN_TEST_AMOUNT / 100, 1]],
            ]);
            if ($r['ok'] && preg_match('/^[A-Za-z0-9_-]{8,200}$/D', $r['token'])) {
                $token = $r['token'];
            } else {
                paytr_admin_test_stop($pdo, $oid);
                throw new DomainException('PayTR test formu açılamadı. Güvenli mağaza ayarlarını ve PayTR yetkilerini kontrol edin.');
            }
        }
        $status = paytr_admin_test_status($pdo, $oid);
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(503);
    $error = 'PayTR test ekranı şu anda kullanılamıyor.';
}
?>
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>PayTR yönetici testi</title>
<style>body{font:16px/1.55 system-ui,sans-serif;max-width:900px;margin:32px auto;padding:0 16px;color:#162740}
.notice{background:#edf5ff;padding:14px 16px;border-radius:8px}button{font:inherit;padding:8px 14px}iframe{width:100%;min-height:740px;border:0}</style></head><body>
<nav><a href="index.php?p=Settings">Site ayarları</a></nav>
<h1>PayTR yönetici testi</h1>
<p class="notice"><strong>Yalnızca test.</strong> Gerçek sipariş, stok hareketi veya alt dükkân ödemesi oluşturmaz. Yalnız PayTR’nin test formunda sunduğu hazır test kartını kullanın; gerçek kart bilgisi girmeyin.</p>
<p>PayTR panelindeki Bildirim URL: <code><?= e(SITE_URL . '/paytr_callback.php') ?></code></p>
<?php if ($error !== ''): ?><p role="alert"><?= e($error) ?></p><?php endif ?>
<?php if (!$ready): ?>
<p>PayTR mağaza bilgileri henüz güvenli şekilde yapılandırılmamış.</p>
<?php endif ?>
<?php if ($status === 'success'): ?><p role="status"><strong>Başarılı.</strong> PayTR test ödeme bildirimini iletti; gerçek sipariş oluşmadı.</p><?php endif ?>
<?php if ($status === 'pending'): ?><p role="status">Test sonucu henüz gelmedi. <a href="paytr-test.php">Durumu yenile</a></p><?php endif ?>
<?php if ($status === 'failed'): ?><p role="status">Son test başarılı olmadı.</p><?php endif ?>
<?php if ($ready && $token === '' && ($status !== 'pending' || (int)($_SESSION['paytr_admin_started'] ?? 0) <= time() - PAYTR_TIMEOUT_MINUTES * 60)): ?>
<form method="post" action="paytr-test.php">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<button type="submit">Test ödeme formunu aç</button>
</form>
<?php endif ?>
<?php if ($token !== ''): ?>
<iframe title="PayTR test ödeme formu" src="<?= e(PAYTR_IFRAME_URL . $token) ?>"></iframe>
<?php endif ?>
</body></html>
