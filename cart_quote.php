<?php
/**
 * Sepet özeti (ödeme sayfasındaki canlı özet için): kampanyalar, kargo ve kupon siparişteki hesapla aynı fonksiyonla hesaplanır.
 * Yalnızca bilgi verir; sipariş checkout.php'de yeniden hesaplanır.
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$requested = [];
$items = json_decode($_POST['cart_data'] ?? '[]', true);
if (is_array($items)) {
    foreach (array_slice($items, 0, 200) as $item) {
        $b_id = (int)($item['id'] ?? 0);
        $qty  = (int)($item['qty'] ?? 0);
        if ($b_id > 0 && $qty > 0) {
            $requested[$b_id] = min(999, ($requested[$b_id] ?? 0) + $qty);
        }
    }
}

[$lines, $errors] = cart_build_lines($requested);
$quote = campaign_apply($lines, substr(trim($_POST['coupon_code'] ?? ''), 0, 50), (string)($_POST['shipping_option'] ?? ''));

$offers = [];
$cart_stores = array_flip(array_map(fn($l) => (int)($l['store_id'] ?? 0), $lines));
foreach (campaigns_active() as $c) {
    // Satıcı kampanyası yalnızca sepette o satıcının kitabı varsa duyurulur
    if (!empty($c['store_id']) && !isset($cart_stores[(int)$c['store_id']])) continue;
    if ($c['type'] !== 'commission' && $c['show_badge']) {
        $offers[] = $c['name'] . ($c['description'] ? ': ' . $c['description'] : '');
    }
}

// Puanla ödeme (yalnızca ayardan açıksa ve üye girişliyse): sunucu, istenen puanın indirimini ve kuralları hesaplar
$points_part = [];
if (bp_pay_on() && ($pts_user = bp_member())) {
    $lim = bp_limits((int)$pts_user['id'], $quote['net']);
    $used = 0;
    $disc = 0.0;
    $perr = '';
    try {
        $plan = bp_plan((int)$pts_user['id'], (int)($_POST['points_use'] ?? 0), $quote['net']);
        $used = $plan['points'];
        $disc = $plan['discount'];
    } catch (BlogPointsException $ex) {
        $perr = $ex->getMessage();
    }
    $points_part = ['points' => ['spendable' => $lim['spendable'], 'min' => $lim['min'], 'max' => $lim['max'], 'used' => $used, 'discount' => $disc, 'error' => $perr, 'total' => round($quote['total'] - $disc, 2)]];
}

echo json_encode($quote + $points_part + [
    'lines'      => array_map(function ($l) {
        return ['id' => (int)$l['id'], 'title' => $l['title'], 'qty' => $l['qty'], 'price' => $l['price'], 'total' => $l['total'], 'discount' => $l['discount'], 'net' => $l['net']];
    }, $lines),
    'errors'     => $errors,
    'free_limit' => (float)setting('shipping_free_limit', '350'),
    'offers'     => array_slice($offers, 0, 6),
], JSON_UNESCAPED_UNICODE);
