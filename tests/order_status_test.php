<?php
/**
 * Sipariş durumu: yönetici güncellemesi, teslimden sonra otomatik "Tamamlandı" ve müşterinin "Teslim aldım" bildirimi.
 *   php tests/order_status_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/ordst-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
mkdir($root . '/sess', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';

$fails = 0;
function check($ok, string $msg): void {
    global $fails;
    echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n";
    if (!$ok) $fails++;
}

db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);
$cust_email = db_fetch("SELECT email FROM users WHERE id = 2")['email'];
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$u = 'st' . bin2hex(random_bytes(3));
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES ('Deneme Sahaf', ?, ?, 'x', 1, 'approved')", [$u, $u]);
$sid = (int)db_last_id();
$mkbook = function ($store) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id) VALUES ('Kitap', ?, ?, 100, 5, 'x.jpg', 1, ?)", ['b-' . bin2hex(random_bytes(4)), $cat, $store]);
    return (int)db_last_id();
};
$house = $mkbook(null);
$sahaf = $mkbook($sid);
$mkorder = function ($no, $status, array $books, $shipped_days_ago = null) {
    db_query("INSERT INTO orders (order_number, user_id, total_amount, status, payment_method, shipped_at) VALUES (?, 2, 100, ?, 'Kredi Kartı', ?)",
        [$no, $status, $shipped_days_ago === null ? null : date('Y-m-d H:i:s', time() - $shipped_days_ago * 86400)]);
    $oid = (int)db_last_id();
    foreach ($books as $b) db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 100, 100, (SELECT store_id FROM books WHERE id = ?))", [$oid, $b, $b]); // satıcı sipariş anında yazılır (checkout.php)
    return $oid;
};
$st = function ($oid) { return db_fetch("SELECT status FROM orders WHERE id = ?", [$oid])['status']; };

$o_admin = $mkorder('T-ADMIN', 'Hazırlanıyor', [$house]);
$o_old = $mkorder('T-OLD', 'Kargolandı', [$house], 12);
$o_new = $mkorder('T-NEW', 'Kargolandı', [$house], 3);
$o_mixed = $mkorder('T-MIXED', 'Kargolandı', [$house, $sahaf], 12);        // sahaf henüz göndermedi
$o_mixed_ok = $mkorder('T-MIXED-OK', 'Kargolandı', [$house, $sahaf], 12);  // sahaf 11 gün önce gönderdi
db_query("INSERT INTO order_shipments (order_id, store_id, carrier, tracking_number, shipped_at) VALUES (?, ?, 'ptt', 'KP1', ?)", [$o_mixed_ok, $sid, date('Y-m-d H:i:s', time() - 11 * 86400)]);
$o_mixed_late = $mkorder('T-MIXED-LATE', 'Kargolandı', [$house, $sahaf], 12); // sahaf 2 gün önce gönderdi
db_query("INSERT INTO order_shipments (order_id, store_id, carrier, tracking_number, shipped_at) VALUES (?, ?, 'ptt', 'KP2', ?)", [$o_mixed_late, $sid, date('Y-m-d H:i:s', time() - 2 * 86400)]);
$o_cust = $mkorder('T-CUST', 'Kargolandı', [$house], 1);
// Eski sipariş: kargo tarihi yok → otomatik tamamlanmaz (hakediş vadesi sipariş tarihinden başlamasın)
$o_legacy = $mkorder('T-LEGACY', 'Kargolandı', [$sahaf]);
db_query("UPDATE orders SET created_at = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 40 * 86400), $o_legacy]);
// Kitabı silinen sahaf kalemi: order_items.store_id hâlâ sahafı gösterir; sahaf göndermediyse tamamlanmaz
$gone = $mkbook($sid);
$o_gone = $mkorder('T-GONE', 'Kargolandı', [$house, $gone], 12);
db_query("UPDATE order_items SET store_id = ? WHERE order_id = ? AND book_id = ?", [$sid, $o_gone, $gone]);
db_query("DELETE FROM books WHERE id = ?", [$gone]);
// Siparişte kitabı kalmamış dükkânın boş gönderi kaydı tamamlamayı engellemez
$o_orphan = $mkorder('T-ORPHAN', 'Kargolandı', [$house], 12);
db_query("INSERT INTO order_shipments (order_id, store_id) VALUES (?, ?)", [$o_orphan, $sid]);
$o_legacy_c = $mkorder('T-LEGACY-C', 'Kargolandı', [$house]);
$o_prep = $mkorder('T-PREP', 'Hazırlanıyor', [$house]);

$port = 18000 + random_int(4001, 6000);
$env = ['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => $root . '/x.db', 'UPLOAD_DIR' => $root . '/up', 'PHP_CLI_SERVER_WORKERS' => '2', 'PATH' => getenv('PATH')];
$srv = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sess', '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/srv.log', 'w'], 2 => ['file', $root . '/srv.log', 'a']], $pipes, null, $env);
usleep(700000);

/** Basit tarayıcı: çerezleri (ad → değer) tutar; yol kısıtını test için önemsemez, yalnızca Set-Cookie'yi uygular */
function req(array &$jar, string $path, ?array $post = null): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $cookie = implode('; ', array_map(fn($k, $v) => $k . '=' . $v, array_keys($jar), $jar));
    $set = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $cookie !== '' ? ['Cookie: ' . $cookie] : [],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$set) {
            if (stripos($l, 'set-cookie:') === 0) $set[] = trim(substr($l, 11));
            return strlen($l);
        }]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    foreach ($set as $sc) {
        [$kv] = explode(';', $sc, 2);
        [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
        if ($v === '' || $v === 'deleted' || preg_match('/expires=[^;]*1970|max-age=0\b/i', $sc)) unset($jar[$k]); else $jar[$k] = urldecode($v);
    }
    return ['code' => $code, 'body' => $body, 'loc' => $loc, 'set' => $set];
}

try {
    // Ayar kapalıyken (0) hiçbir şey tamamlanmaz
    db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('order_autocomplete_days', '0')");
    get_settings(true);
    check(orders_autocomplete_delivered() === 0 && $st($o_old) === 'Kargolandı', 'otomatik tamamlama 0 günle kapalı');
    db_query("DELETE FROM settings WHERE setting_key = 'order_autocomplete_days'");
    get_settings(true);

    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);
    $r = req($a, '/admin/index.php?p=Orders&status=all');
    check($r['code'] === 200, 'siparişler sayfası açıldı');
    check(strpos($r['body'], '3 kargolanmış sipariş') !== false, 'sayfada otomatik tamamlanan sipariş sayısı gösterildi');
    check($st($o_old) === 'Tamamlandı', 'tek paketli, 12 gün önce kargolanan sipariş Tamamlandı (varsayılan 10 gün)');
    check($st($o_new) === 'Kargolandı', '3 gün önce kargolanan sipariş bekliyor');
    check($st($o_mixed) === 'Kargolandı', 'sahaf paketi gönderilmemiş karma sipariş tamamlanmadı');
    check($st($o_mixed_ok) === 'Tamamlandı', 'bütün paketleri süreyi dolduran karma sipariş Tamamlandı');
    check($st($o_mixed_late) === 'Kargolandı', 'sahaf paketi yeni gönderilen karma sipariş bekliyor');
    check($st($o_legacy) === 'Kargolandı', 'kargo tarihi olmayan eski sipariş otomatik tamamlanmadı');
    check($st($o_gone) === 'Kargolandı', 'kitabı silinmiş, gönderilmemiş sahaf kalemi tamamlamayı engelledi (order_items.store_id)');
    check($st($o_orphan) === 'Tamamlandı', 'kitabı kalmamış dükkânın boş gönderi kaydı engel olmadı');
    check((int)db_fetch("SELECT COUNT(*) c FROM action_logs WHERE action = 'Sipariş Tamamlandı'")['c'] === 3, 'otomatik tamamlamalar işlem kaydına yazıldı');
    check(preg_match('/<form method="POST" action="" class="d-flex flex-column overflow-hidden"/', $r['body']) === 1, 'sipariş penceresinin formu esnek sütun (gövde kayar, Güncelle görünür)');
    check(strpos($r['body'], 'type="url" name="tracking_url"') === false, 'takip bağlantısı alanı gönderimi tarayıcıda engellemiyor');

    // Yönetici durum değiştirir
    $r = req($a, '/admin/index.php?p=Orders&status=' . rawurlencode('Hazırlanıyor'), ['update_order_status' => 1, 'order_id' => $o_admin, 'status' => 'Kargolandı', 'shipping_carrier' => 'ptt', 'tracking_number' => 'KP777', 'tracking_url' => 'KP777']);
    check($r['code'] === 302 && strpos($r['loc'], 'status=') !== false, 'yönetici güncellemesi listeye geri yönlendirdi');
    check($st($o_admin) === 'Kargolandı' && db_fetch("SELECT tracking_number FROM orders WHERE id = ?", [$o_admin])['tracking_number'] === 'KP777', 'yönetici durumu ve takip numarasını değiştirdi');
    $r = req($a, '/admin/index.php?p=Orders&status=all');
    check(strpos($r['body'], 'https:// ile başlamadığı') !== false, 'geçersiz takip bağlantısı uyarısı gösterildi');
    req($a, '/admin/index.php?p=Orders', ['update_order_status' => 1, 'order_id' => $o_admin, 'status' => 'Teslim', 'tracking_number' => 'KP777']);
    $r = req($a, '/admin/index.php?p=Orders&status=all');
    check($st($o_admin) === 'Kargolandı' && strpos($r['body'], 'Geçersiz sipariş durumu') !== false, 'geçersiz durum: değişmedi, hata gösterildi');
    req($a, '/admin/index.php?p=Orders', ['update_order_status' => 1, 'order_id' => 999999, 'status' => 'Tamamlandı']);
    $r = req($a, '/admin/index.php?p=Orders&status=all');
    check(strpos($r['body'], 'Sipariş bulunamadı') !== false, 'olmayan sipariş: hata gösterildi');
    req($a, '/admin/index.php?p=Orders', ['update_order_status' => 1, 'order_id' => $o_admin, 'status' => 'Tamamlandı', 'tracking_number' => 'KP777']);
    check($st($o_admin) === 'Tamamlandı', 'yönetici Tamamlandı yaptı');

    // Müşteri "Teslim aldım"
    $c = [];
    $r = req($c, '/siparis-takip.php', ['no' => 'T-CUST', 'email' => $cust_email]);
    check(strpos($r['body'], 'Teslim aldım') !== false, 'kargolanan siparişte "Teslim aldım" düğmesi var');
    req($c, '/siparis-takip.php', ['no' => 'T-CUST', 'email' => 'baskasi@example.com', 'delivered' => '1']);
    check($st($o_cust) === 'Kargolandı', 'yanlış e-postayla teslim bildirimi işlenmedi');
    $r = req($c, '/siparis-takip.php', ['no' => 'T-CUST', 'email' => $cust_email, 'delivered' => '1']);
    check($st($o_cust) === 'Tamamlandı' && strpos($r['body'], 'teslim edildi olarak işaretlendi') !== false && strpos($r['body'], 'Teslim aldım</button>') === false, 'müşteri teslim aldı: Tamamlandı');
    req($c, '/siparis-takip.php', ['no' => 'T-LEGACY-C', 'email' => $cust_email, 'delivered' => '1']);
    $lc = db_fetch("SELECT status, shipped_at FROM orders WHERE id = ?", [$o_legacy_c]);
    check($lc['status'] === 'Tamamlandı' && $lc['shipped_at'] !== null && strtotime($lc['shipped_at']) > time() - 600, 'kargo tarihi olmayan sipariş teslim alınınca kargo tarihi bugün yazıldı (hakediş vadesi bugünden)');
    $r = req($c, '/siparis-takip.php', ['no' => 'T-PREP', 'email' => $cust_email, 'delivered' => '1']);
    check($st($o_prep) === 'Hazırlanıyor' && strpos($r['body'], 'Teslim aldım</button>') === false, 'hazırlanan sipariş teslim edildi yapılamaz, düğme yok');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
