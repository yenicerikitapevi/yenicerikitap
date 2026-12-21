<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../_ptt_market_prepare.php';

auth_check('admin');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('PTT gönderimi bu ekrandan yapılamaz.');
}
$selected = array_key_exists('order', $_GET) || array_key_exists('store', $_GET);
$orderId = isset($_GET['order']) && is_string($_GET['order']) ? filter_var($_GET['order'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
$storeId = isset($_GET['store']) && is_string($_GET['store']) ? filter_var($_GET['store'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
$rows = [];
$error = '';
try {
    if ($selected && (!$orderId || !$storeId)) {
        http_response_code(400);
        $error = 'Geçerli bir sipariş ve alt dükkân seçin.';
    } else {
        $rows = $selected ? ptt_market_pending_packages($pdo, $orderId, $storeId) : ptt_market_pending_packages($pdo);
        if ($selected && !$rows) {
            http_response_code(404);
            $error = 'Bu alt dükkâna ait gönderilmeyi bekleyen paket bulunamadı.';
        }
    }
} catch (Throwable $ex) {
    http_response_code(503);
    $error = 'Paketler şu anda görüntülenemiyor.';
}
?>
<!doctype html>
<html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kitapların Efendisi | PTT Gönderi Hazırlığı</title>
<style>
*{box-sizing:border-box}body{background:#f8fafc;color:#182434;font:16px/1.55 system-ui,sans-serif;margin:0}
main{max-width:920px;margin:32px auto;padding:0 18px 24px}a{color:#1b4a86}h1{line-height:1.15}
.notice,.card{border:1px solid #d4dde8;border-radius:10px;background:white;padding:15px 18px;margin:16px 0}
.notice{background:#fff8e8;border-color:#eeddb3}ul{padding-left:20px}li{padding:6px 0}
dt{font-weight:700;margin-top:12px}dd{margin:0;white-space:pre-line;overflow-wrap:anywhere}
</style></head><body><main>
<nav><a href="index.php?p=Orders">Sipariş operasyonları</a><?php if ($selected): ?> · <a href="ptt-ortak-barkod.php">Paket listesi</a><?php endif ?></nav>
<h1>Kitapların Efendisi · PTT Gönderi Hazırlığı</h1>
<p>Kitapların Efendisi siparişleri, alt dükkân başına ayrı paket olarak gösterilir.</p>
<p class="notice"><strong>PTT gönderimi kapalı.</strong> Platformumuz ve alt dükkânlarımız için PTT tanımı doğrulanana kadar burada yalnızca paket bilgileri görüntülenir. Barkod üretilmez, PTT’ye veri gönderilmez.</p>
<?php if ($error !== ''): ?>
<p role="alert" class="card"><?= e($error) ?></p>
<?php elseif ($selected): $p = $rows[0]; ?>
<section class="card" aria-label="Paket önizlemesi">
<h2><?= e($p['order_number']) ?> · <?= e($p['store_name']) ?></h2>
<dl>
<dt>Alt dükkân adresi</dt><dd><?= e(trim((string)$p['sender_address'] . ' ' . (string)$p['sender_city']) ?: 'Kayıtlı değil') ?></dd>
<dt>Alıcı</dt><dd><?= e(trim((string)$p['recipient']) ?: 'Kayıtlı değil') ?></dd>
<dt>Teslimat adresi</dt><dd><?= e(trim((string)$p['shipping_address']) ?: 'Kayıtlı değil') ?></dd>
<dt>Bu paketteki kitap adedi</dt><dd><?= (int)$p['item_count'] ?></dd>
</dl>
</section>
<?php elseif ($rows): ?>
<section class="card"><h2>Bekleyen alt dükkân paketleri</h2>
<ul><?php foreach ($rows as $p): ?>
<li><a href="?order=<?= (int)$p['order_id'] ?>&amp;store=<?= (int)$p['store_id'] ?>"><?= e($p['order_number']) ?> · <?= e($p['store_name']) ?></a> (<?= (int)$p['item_count'] ?> kitap)</li>
<?php endforeach ?></ul></section>
<?php else: ?>
<p class="card">Gönderilmeyi bekleyen alt dükkân paketi bulunamadı.</p>
<?php endif ?>
</main></body></html>
