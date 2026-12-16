<?php
/**
 * SATICI BAZINDA KARGO
 * Her satıcı kendi paketini gönderir; kargo ücreti satıcı (paket) başına hesaplanır.
 *  - Kitapların Efendisi'nin kendi kitapları ve kargo ayarı "site" olan dükkânlar: sitenin kuralı (paket tutarı ücretsiz kargo
 *    limitini geçerse ücretsiz, değilse seçilen kargo firmasının ücreti).
 *  - "free"  : satıcı ücretsiz kargo verir; ship_free_min > 0 ise yalnızca o paket tutarının üzerinde (kargoyu satıcı öder).
 *  - "buyer" : kargo ücretini müşteri öder (siparişte, seçilen kargo firmasının ücreti); sitenin ücretsiz kargo limiti uygulanmaz.
 * Siparişte paketlerin dökümü orders.shipping_breakdown (JSON) sütununa yazılır; hakediş her satıcıya kendi paketinin ücretini öder.
 */
if (!defined('SITE_URL')) exit;

(function () {
    global $pdo;
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $cols = [
        'stores'    => $sqlite ? ['ship_mode' => "TEXT DEFAULT 'site'", 'ship_free_min' => 'REAL DEFAULT 0']
                               : ['ship_mode' => "VARCHAR(10) DEFAULT 'site'", 'ship_free_min' => 'DECIMAL(10,2) DEFAULT 0'],
        'orders'    => $sqlite ? ['shipping_breakdown' => 'TEXT'] : ['shipping_breakdown' => 'TEXT NULL'],
        'campaigns' => $sqlite ? ['store_id' => 'INTEGER NULL'] : ['store_id' => 'INT NULL'],
    ];
    foreach ($cols as $tbl => $list) {
        $have = $sqlite ? array_column($pdo->query("PRAGMA table_info({$tbl})")->fetchAll(), 'name')
                        : array_column($pdo->query("SHOW COLUMNS FROM {$tbl}")->fetchAll(), 'Field');
        foreach ($list as $c => $t) {
            if (!in_array($c, $have, true)) {
                try { $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN {$c} {$t}"); } catch (Throwable $e) {} // eşzamanlı ilk istek
            }
        }
    }
})();

/** Satıcının seçebileceği kargo ayarları */
function ship_modes(): array {
    return [
        'site'  => 'Sitenin kargo kuralı',
        'free'  => 'Ücretsiz kargo (kargoyu ben öderim)',
        'buyer' => 'Kargo ücretini müşteri öder',
    ];
}

/** Dükkânın kargo ayarı: ['mode' => site|free|buyer, 'free_min' => float, 'name' => string] (store_id 0/NULL = Kitapların Efendisi) */
function store_ship_rule($store_id): array {
    static $cache = [];
    $sid = (int)$store_id;
    if ($sid <= 0) return ['mode' => 'site', 'free_min' => 0.0, 'name' => APP_NAME];
    if (!isset($cache[$sid])) {
        $s = db_fetch("SELECT name, ship_mode, ship_free_min FROM stores WHERE id = ?", [$sid]) ?: [];
        $mode = isset(ship_modes()[$s['ship_mode'] ?? '']) ? $s['ship_mode'] : 'site';
        $cache[$sid] = ['mode' => $mode, 'free_min' => max(0, (float)($s['ship_free_min'] ?? 0)), 'name' => (string)($s['name'] ?? ('Dükkân #' . $sid))];
    }
    return $cache[$sid];
}

/** Bir paketin (kampanyasız) kargo ücreti: $net paket tutarı (indirim sonrası), $carrier_price seçilen firmanın ücreti */
function ship_group_fee(array $rule, float $net, float $carrier_price): float {
    switch ($rule['mode']) {
        case 'free':  return ($rule['free_min'] <= 0 || $net >= $rule['free_min']) ? 0.0 : $carrier_price;
        case 'buyer': return $carrier_price;
        default:      return $net >= (float)setting('shipping_free_limit', '350') ? 0.0 : $carrier_price;
    }
}

/** Müşteriye kısa açıklama (ürün ve dükkân sayfası, ödeme özeti) */
function ship_rule_text(array $rule, float $carrier_price, string $carriers = ''): string {
    $fee = format_price($carrier_price) . ($carriers !== '' ? ' (' . $carriers . ')' : '');
    switch ($rule['mode']) {
        case 'free':
            return $rule['free_min'] > 0 ? 'Kargo ' . $fee . ' · ' . format_price($rule['free_min']) . ' ve üzeri ücretsiz' : 'Kargo bedava';
        case 'buyer':
            return 'Kargo ' . $fee . ' (alıcı öder)';
        default:
            $limit = (float)setting('shipping_free_limit', '350');
            return $carrier_price <= 0 ? 'Kargo bedava' : 'Kargo ' . $fee . ' · ' . format_price($limit) . ' ve üzeri ücretsiz';
    }
}

/** Siparişin paket dökümü (eski siparişlerde null) */
function order_shipping_breakdown(array $order): ?array {
    $b = json_decode((string)($order['shipping_breakdown'] ?? ''), true);
    return is_array($b) ? $b : null;
}
