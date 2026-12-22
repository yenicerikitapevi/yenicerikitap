<?php
function ptt_market_fixture(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT, status TEXT, shipping_address TEXT, user_id INTEGER);
        CREATE TABLE order_items (order_id INTEGER, store_id INTEGER, quantity INTEGER);
        CREATE TABLE stores (id INTEGER PRIMARY KEY, name TEXT, address TEXT, city TEXT);
        CREATE TABLE order_shipments (order_id INTEGER, store_id INTEGER, shipped_at TEXT);
        CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);
        INSERT INTO users VALUES (1,'Örnek Alıcı <x>');
        INSERT INTO stores VALUES (11,'Dükkân A','Örnek A adresi','Ankara'),(12,'Dükkân B','Örnek B adresi','İzmir'),(13,'Dükkân C','Örnek C adresi','İstanbul');
        INSERT INTO orders VALUES (1,'KE-1','Hazırlanıyor','Örnek Teslimat 1',1),
          (2,'KE-2','Ödeme Bekliyor','Örnek Teslimat 2',1),(3,'KE-3','İptal','Örnek Teslimat 3',1),
          (4,'KE-4','Kargolandı','Örnek Teslimat 4',1),(5,'KE-5','Tamamlandı','Örnek Teslimat 5',1);
        INSERT INTO order_items VALUES (1,11,2),(1,11,1),(1,12,5),(1,NULL,8),(2,11,1),(3,12,1),(4,11,1),(4,12,4),(5,11,1);
        INSERT INTO order_shipments VALUES (1,11,NULL),(1,12,NULL),(4,11,'2026-12-21 10:00:00');");
    return $db;
}

require_once __DIR__ . '/../_ptt_market_prepare.php';
function ptt_check($value, string $message): void {
    if (!$value) throw new RuntimeException($message);
}
$db = ptt_market_fixture();
$rows = ptt_market_pending_packages($db);
ptt_check(count($rows) === 3, 'Ödemesiz, iptal, tamamlanmış, kargolanmış ve merkez satırları dışarıda');
ptt_check(!array_key_exists('shipping_address', $rows[0]) && !array_key_exists('recipient', $rows[0]), 'Listede alıcı bilgisi yok');
$a = ptt_market_pending_packages($db, 1, 11)[0];
$b = ptt_market_pending_packages($db, 1, 12)[0];
ptt_check((int)$a['item_count'] === 3 && (int)$b['item_count'] === 5, 'Karma sipariş dükkân bazında bölünüyor');
ptt_check($a['sender_address'] === 'Örnek A adresi' && $b['sender_address'] === 'Örnek B adresi', 'Göndericiler karışmıyor');
ptt_check($a['shipping_address'] === 'Örnek Teslimat 1', 'Teslimat adresi geliyor');
ptt_check(ptt_market_pending_packages($db, 1, 13) === [] && ptt_market_pending_packages($db, 4, 11) === [], 'Başka dükkân veya kargolanmış paket yok');
ptt_check(ptt_market_pending_packages($db, 2, 11) === [] && ptt_market_pending_packages($db, 3, 12) === [] && ptt_market_pending_packages($db, 5, 11) === [], 'Uygun olmayan sipariş seçilemiyor');
ptt_check(ptt_market_pending_packages($db, 1, null) === [] && ptt_market_pending_packages($db, 1, 0) === [], 'Eksik dükkân ile veri dönmüyor');
echo "PTT hazırlığı: dükkân ayrımı, erişim filtresi ve veri minimizasyonu testleri geçti.\n";
