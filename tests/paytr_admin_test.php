<?php
define('SITE_URL', 'https://fixture.example');
require_once __DIR__ . '/../_paytr.php';
require_once __DIR__ . '/../_paytr_admin_test.php';
function setting($key, $default = '') { return $default; }
function paytr_check(bool $ok, string $msg): void {
    if (!$ok) throw new RuntimeException($msg);
}
putenv('PAYTR_MERCHANT_ID=123456');
putenv('PAYTR_MERCHANT_KEY=unit-test-fixture-key');
putenv('PAYTR_MERCHANT_SALT=unit-test-fixture-salt');
putenv('PAYTR_TEST_MODE=1');
paytr_check(paytr_enabled() && !paytr_live_enabled(), 'Testte mağaza kart ödeme seçeneği kapalı');
putenv('PAYTR_TEST_MODE=0');
paytr_check(paytr_live_enabled(), 'Canlı ayar test formundan ayrı');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
paytr_admin_test_schema($db);
$oid = paytr_admin_test_create($db);
paytr_check(paytr_admin_test_oid($oid) && paytr_admin_test_status($db, $oid) === 'pending', 'Test kimliği ayrıldı');
paytr_check(!paytr_admin_test_result($db, $oid, 'success', '90'), 'Beklenen tutar eksik');
paytr_check(paytr_admin_test_result($db, $oid, 'success', '100'), 'Test bildirimi kayıt edildi');
paytr_check(paytr_admin_test_result($db, $oid, 'success', '100'), 'Aynı başarılı bildirim yine kabul edilebilir');
paytr_check(!paytr_admin_test_result($db, $oid, 'failed', '0'), 'Tamamlanan testin durumu değiştirilemez');
paytr_check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('orders','order_items','transactions','payouts')")->fetchColumn() === 0, 'Test gerçek işlem tablosu oluşturmaz');
echo "PayTR: mod ayrımı, izole test kaydı ve bildirim işleme testleri başarılı.\n";
