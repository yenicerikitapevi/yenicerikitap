<?php
/** Order/store-scoped preparation only. No sending, tracking updates or persistence. */
function ptt_market_pending_packages(PDO $db, ?int $orderId = null, ?int $storeId = null): array
{
    if (($orderId === null) !== ($storeId === null)) return [];
    if ($orderId !== null && ($orderId < 1 || $storeId < 1)) return [];
    $specific = $orderId !== null;
    $details = $specific ? ", o.shipping_address, u.name AS recipient, s.address AS sender_address, s.city AS sender_city" : "";
    $join = $specific ? " LEFT JOIN users u ON u.id = o.user_id " : "";
    $where = $specific ? " AND o.id = ? AND s.id = ? " : "";
    $groupDetails = $specific ? ", o.shipping_address, u.name, s.address, s.city" : "";
    $sql = "SELECT o.id AS order_id, o.order_number, s.id AS store_id, s.name AS store_name,
                   SUM(oi.quantity) AS item_count" . $details . "
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN stores s ON s.id = oi.store_id
            LEFT JOIN order_shipments sh ON sh.order_id = o.id AND sh.store_id = s.id
            " . $join . "
            WHERE o.status IN ('Hazırlanıyor', 'Kargolandı') AND sh.shipped_at IS NULL
            " . $where . "
            GROUP BY o.id, o.order_number, s.id, s.name" . $groupDetails . "
            ORDER BY o.id DESC, s.id ASC
            LIMIT " . ($specific ? '1' : '60');
    $stmt = $db->prepare($sql);
    $stmt->execute($specific ? [$orderId, $storeId] : []);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
