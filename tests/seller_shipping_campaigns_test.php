<?php
/**
 * Satıcı bazında kargo (site / ücretsiz / alıcı öder) ve satıcı kampanyaları (satici/kampanya.php).
 *   php tests/seller_shipping_campaigns_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/shipc-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
mkdir($root . '/sess', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';
require_once __DIR__ . '/../_tr_iller.php';

$fails = 0;
function check($ok, string $msg): void {
    global $fails;
    echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n";
    if (!$ok) $fails++;
}
function set_setting($k, $v) {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$k])) db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$v, $k]);
    else db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$k, $v]);
}

db_query("DELETE FROM book_showcase");
db_query("DELETE FROM books");
db_query("DELETE FROM campaigns");
set_setting('shipping_options', json_encode([['carrier' => 'ptt', 'price' => 40], ['carrier' => 'aras', 'price' => 60]]));
set_setting('shipping_free_limit', '350');
set_setting('default_commission_rate', '10');
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$mkstore = function ($name, $user, $mode, $min) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status, ship_mode, ship_free_min) VALUES (?, ?, ?, ?, 1, 'approved', ?, ?)",
        [$name, $user, $user, password_hash('sahaf-sifre', PASSWORD_DEFAULT), $mode, $min]);
    return (int)db_last_id();
};
$site = $mkstore('Site Sahaf', 'sitesahaf', 'site', 0);
$free = $mkstore('Bedava Sahaf', 'bedava', 'free', 0);
$free300 = $mkstore('Üçyüz Sahaf', 'ucyuz', 'free', 300);
$buyer = $mkstore('Alıcı Öder Sahaf', 'aliciode', 'buyer', 0);
$mk = function ($title, $store, $price) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id) VALUES (?, ?, ?, ?, 20, 'x.jpg', 1, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $price, $store]);
    return (int)db_last_id();
};
$bh = $mk('Ev Kitabı', null, 100);
$bs = $mk('Site Kitabı', $site, 100);
$bf = $mk('Bedava Kitabı', $free, 100);
$b3 = $mk('Üçyüz Kitabı', $free300, 100);
$bb = $mk('Alıcı Kitabı', $buyer, 400);
$bb2 = $mk('Alıcı Kitabı İki', $buyer, 50);
get_settings(true);

$port = 18000 + random_int(11001, 12500);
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

function quote(array $cart, string $opt = 'ptt', string $coupon = ''): array {
    $j = [];
    $r = req($j, '/cart_quote.php', ['cart_data' => json_encode(array_map(fn($id, $q) => ['id' => $id, 'qty' => $q], array_keys($cart), $cart)), 'shipping_option' => $opt, 'coupon_code' => $coupon]);
    return json_decode($r['body'], true) ?: ['_raw' => $r['body']];
}
function grp(array $q, int $sid): ?array {
    foreach ($q['shipping_groups'] ?? [] as $g) if ((int)$g['store_id'] === $sid) return $g;
    return null;
}
function slogin(array &$jar, string $user): void {
    $r = req($jar, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    req($jar, '/satici/login.php', ['csrf' => $m[1] ?? '', 'username' => $user, 'password' => 'sahaf-sifre']);
}
function token_of(string $html): string {
    preg_match('/name="token" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}

try {
    // --- Paket başına kargo ---
    $q = quote([$bh => 1]);
    check(abs($q['shipping'] - 40) < 0.01 && count($q['shipping_groups']) === 1, 'Yalnız ana mağaza kitabı: tek paket, 40 TL');
    $q = quote([$bh => 4]);
    check(abs($q['shipping']) < 0.01, 'Ana mağaza 400 TL: site limiti ile ücretsiz');
    $q = quote([$bh => 1, $bs => 1]);
    check(abs($q['shipping'] - 80) < 0.01 && count($q['shipping_groups']) === 2, 'Ana mağaza + site kurallı sahaf: iki paket, 40 + 40');
    $q = quote([$bh => 1, $bf => 1]);
    check(abs(grp($q, $free)['fee']) < 0.01 && abs($q['shipping'] - 40) < 0.01, 'Ücretsiz kargolu sahafın paketi 0, ana mağazanınki 40');
    $q = quote([$b3 => 2]);
    check(abs($q['shipping'] - 40) < 0.01, '300 TL üzeri ücretsiz sahaf, 200 TL paket: 40');
    $q = quote([$b3 => 3]);
    check(abs($q['shipping']) < 0.01, '300 TL üzeri ücretsiz sahaf, 300 TL paket: ücretsiz');
    $q = quote([$bb => 1]);
    check(abs($q['shipping'] - 40) < 0.01, 'Alıcı öder sahaf: 400 TL pakette de site limiti uygulanmaz (40)');
    $q = quote([$bb => 1], 'aras');
    check(abs($q['shipping'] - 60) < 0.01 && $q['shipping_option'] === 'aras', 'Alıcı öder: seçilen firmanın ücreti (Aras 60)');
    $q = quote([$bh => 1, $bs => 1, $bf => 1, $bb => 1]);
    check(abs($q['shipping'] - 120) < 0.01 && abs($q['total'] - ($q['net'] + 120)) < 0.01, 'Dört paket: 40 + 40 + 0 + 40, toplam = net + kargo');

    // --- Satıcı paneli: kargo ayarı ve kampanyalar ---
    $s = [];
    slogin($s, 'sitesahaf');
    $r = req($s, '/satici/kampanya.php');
    check($r['code'] === 200 && strpos($r['body'], 'Kargo ayarım') !== false, 'Satıcı kampanya & kargo sayfası açılıyor');
    $tok = token_of($r['body']);
    $r2 = req($s, '/satici/index.php');
    check(strpos($r2['body'], 'href="kampanya.php"') !== false, 'Satıcı panelinde Kampanya & Kargo bağlantısı var');
    req($s, '/satici/kampanya.php', ['token' => 'yanlis', 'op' => 'shipping', 'ship_mode' => 'free', 'ship_free_min' => '0']);
    check(db_fetch("SELECT ship_mode FROM stores WHERE id = ?", [$site])['ship_mode'] === 'site', 'Yanlış belirteçle kargo ayarı değişmez');
    req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'shipping', 'ship_mode' => 'free', 'ship_free_min' => '150']);
    $st = db_fetch("SELECT ship_mode, ship_free_min FROM stores WHERE id = ?", [$site]);
    check($st['ship_mode'] === 'free' && abs($st['ship_free_min'] - 150) < 0.01, 'Satıcı kargo ayarını kaydetti (150 TL üzeri ücretsiz)');
    $q = quote([$bs => 2]);
    check(abs($q['shipping']) < 0.01, 'Yeni ayar sepete yansıdı: 200 TL paket ücretsiz');
    req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'shipping', 'ship_mode' => 'gecersiz']);
    check(db_fetch("SELECT ship_mode FROM stores WHERE id = ?", [$site])['ship_mode'] === 'site', 'Geçersiz kargo türü "site" olarak kaydedilir');

    // Kampanya: %20 indirim, kendi dükkânı
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Site Sahaf %20', 'type' => 'percent', 'value' => '20', 'scope_type' => 'store', 'is_active' => '1', 'show_badge' => '1']);
    $c1 = db_fetch("SELECT * FROM campaigns WHERE name = 'Site Sahaf %20'");
    check($c1 && (int)$c1['store_id'] === $site && $c1['scope_type'] === 'store' && $c1['scope_ids'] === (string)$site && (int)$c1['priority'] === 0, 'Satıcı kampanyası kendi dükkânına bağlı kaydedildi');
    $q = quote([$bh => 1, $bs => 1, $bf => 1]);
    $disc = []; foreach ($q['lines'] as $l) $disc[$l['id']] = $l['discount'];
    check(abs($disc[$bs] - 20) < 0.01 && abs($disc[$bh]) < 0.01 && abs($disc[$bf]) < 0.01, 'Satıcı indirimi yalnızca kendi kitabına uygulanır');
    check(in_array('Site Sahaf %20', array_map(fn($o) => explode(':', $o)[0], $q['offers']), true), 'Sepette satıcının kitabı varken kampanya duyurulur');
    $q = quote([$bh => 1]);
    check(!in_array('Site Sahaf %20', array_map(fn($o) => explode(':', $o)[0], $q['offers']), true), 'Satıcının kitabı yokken kampanya duyurulmaz');

    // Kapsam "tüm kitaplar"/komisyon denemesi: sunucu izin vermez
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Hile', 'type' => 'commission', 'value' => '5', 'scope_type' => 'all', 'is_active' => '1']);
    $h = db_fetch("SELECT * FROM campaigns WHERE name = 'Hile'");
    check($h && $h['type'] === 'percent' && $h['scope_type'] === 'store' && (int)$h['store_id'] === $site, 'Komisyon türü / tüm kitaplar kapsamı satıcıya kapalı');
    check(!$h || store_commission_rate($site) >= 10 - 0.001, 'Satıcı kendi komisyonunu düşüremez');
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Hile2', 'type' => 'percent', 'value' => '50', 'scope_type' => 'books', 'scope_books' => '#' . $bh . ', #' . $bf . ', #' . $bs, 'is_active' => '1']);
    $h2 = db_fetch("SELECT * FROM campaigns WHERE name = 'Hile2'");
    check($h2 && $h2['scope_ids'] === (string)$bs, 'Seçili kitaplar kapsamına yalnızca kendi kitapları alınır');
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Hile3', 'type' => 'percent', 'value' => '50', 'scope_type' => 'books', 'scope_books' => '#' . $bh, 'is_active' => '1']);
    check(!db_fetch("SELECT id FROM campaigns WHERE name = 'Hile3'"), 'Başka dükkânın kitabıyla kampanya kaydedilmez');
    // Aynı NadirKitap kodlu iki nüsha: ikisi de kapsama girer; başka dükkânın aynı ISBN'li kitabı girmez
    $bs2 = $mk('Site Kitabı Nüsha', $site, 100);
    db_query("UPDATE books SET nadirkitap_code = 'NK777' WHERE id IN (?, ?, ?)", [$bs, $bs2, $bf]);
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'ISBN', 'type' => 'percent', 'value' => '5', 'scope_type' => 'books', 'scope_books' => "NK777\nyok-kod", 'is_active' => '0']);
    $ic = db_fetch("SELECT scope_ids FROM campaigns WHERE name = 'ISBN'");
    $got = $ic ? array_map('intval', explode(',', $ic['scope_ids'])) : [];
    sort($got);
    check($got === [$bs, $bs2], 'Aynı koddaki bütün nüshalar eklenir, başka dükkânınki eklenmez');
    $r = req($s, '/satici/kampanya.php');
    check(strpos($r['body'], 'eşleşmedi') !== false, 'Eşleşmeyen kod uyarısı kaydetme mesajında görünür');
    db_query("DELETE FROM campaigns WHERE name = 'ISBN'");
    db_query("DELETE FROM books WHERE id = ?", [$bs2]);
    db_query("UPDATE books SET nadirkitap_code = NULL WHERE id IN (?, ?)", [$bs, $bf]);
    // Yalnız ana mağaza ve diğer sahaflarla sepet: Hile/Hile2 etkisiz
    db_query("UPDATE campaigns SET is_active = 0 WHERE name IN ('Hile', 'Hile2')");

    // Başkasının kampanyası: düzenle / durdur / sil denemeleri
    db_query("INSERT INTO campaigns (name, type, scope_type, scope_ids, value, is_active, store_id) VALUES ('Bedava Sahaf %30', 'percent', 'store', ?, 30, 1, ?)", [(string)$free, $free]);
    $other = (int)db_last_id();
    db_query("INSERT INTO campaigns (name, type, scope_type, value, is_active) VALUES ('Site Geneli %5', 'percent', 'all', 5, 1)");
    $admin_c = (int)db_last_id();
    foreach ([$other, $admin_c] as $cid) {
        req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'toggle', 'id' => $cid]);
        req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'delete', 'id' => $cid]);
        req($s, '/satici/kampanya.php?action=edit&id=' . $cid, ['token' => $tok, 'op' => 'save', 'name' => 'Ele Geçirildi', 'type' => 'percent', 'value' => '90', 'scope_type' => 'store', 'is_active' => '1']);
        $row = db_fetch("SELECT * FROM campaigns WHERE id = ?", [$cid]);
        check($row && (int)$row['is_active'] === 1 && $row['name'] !== 'Ele Geçirildi', 'Satıcı başkasının kampanyasını (#' . $cid . ') değiştiremez / silemez');
    }
    check(!db_fetch("SELECT id FROM campaigns WHERE name = 'Ele Geçirildi'"), 'Başkasının kampanyası için yeni kayıt da açılmadı');
    $r = req($s, '/satici/kampanya.php?action=edit&id=' . $other);
    check(strpos($r['body'], 'Bedava Sahaf %30') === false, 'Başkasının kampanyası düzenleme formunda açılmaz');
    $r = req($s, '/satici/kampanya.php');
    check(strpos($r['body'], 'Site Sahaf %20') !== false && strpos($r['body'], 'Bedava Sahaf %30') === false && strpos($r['body'], 'Site Geneli %5') === false, 'Satıcı yalnızca kendi kampanyalarını listeler');
    // Eşit öncelikte site kampanyası satıcınınkinden önce uygulanır (birleşmeyen satıcı kampanyası site indirimini engellemez)
    db_query("UPDATE campaigns SET value = 50 WHERE id = ?", [$admin_c]);
    $q = quote([$bs => 1]);
    check(abs($q['lines'][0]['discount'] - 50) < 0.01, 'Eşit öncelikte site kampanyası önce uygulanır');
    db_query("DELETE FROM campaigns WHERE id = ?", [$admin_c]);
    // Yönetimin verdiği öncelik / kapsam satıcı düzenlemesinde korunur
    db_query("UPDATE campaigns SET priority = 7, scope_type = 'author', scope_ids = '99' WHERE id = ?", [$c1['id']]);
    $r = req($s, '/satici/kampanya.php?action=edit&id=' . $c1['id']);
    check(strpos($r['body'], 'value="__keep" selected') !== false, 'Yönetimin kapsamı formda "değiştirme" olarak görünür');
    req($s, '/satici/kampanya.php?action=edit&id=' . $c1['id'], ['token' => $tok, 'op' => 'save', 'name' => 'Site Sahaf %20', 'type' => 'percent', 'value' => '20', 'scope_type' => '__keep', 'is_active' => '1', 'show_badge' => '1']);
    $cc = db_fetch("SELECT priority, scope_type, scope_ids, store_id FROM campaigns WHERE id = ?", [$c1['id']]);
    check((int)$cc['priority'] === 7 && $cc['scope_type'] === 'author' && $cc['scope_ids'] === '99' && (int)$cc['store_id'] === $site, 'Satıcı düzenlemesi yönetimin öncelik ve kapsamını korur');
    db_query("UPDATE campaigns SET priority = 0, scope_type = 'store', scope_ids = ? WHERE id = ?", [(string)$site, $c1['id']]);

    // Kupon: başka kampanyanın kodu kullanılamaz, mesaj sahibini ele vermez
    db_query("UPDATE campaigns SET coupon_code = 'BEDAVA30' WHERE id = ?", [$other]);
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Kuponlu', 'type' => 'percent', 'value' => '10', 'scope_type' => 'store', 'coupon_code' => 'bedava30', 'is_active' => '1']);
    check(!db_fetch("SELECT id FROM campaigns WHERE name = 'Kuponlu'"), 'Başka kampanyanın kupon kodu satıcıya verilmez');
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Kuponlu', 'type' => 'percent', 'value' => '10', 'scope_type' => 'store', 'coupon_code' => 'SITE10', 'stackable' => '1', 'is_active' => '1']);
    $q = quote([$bf => 1], 'ptt', 'SITE10');
    check($q['coupon_status'] === 'not_applicable', 'Satıcı kuponu başka dükkânın kitabına uygulanmaz');
    $q = quote([$bs => 1], 'ptt', 'SITE10');
    check($q['coupon_status'] === 'ok', 'Satıcı kuponu kendi kitabına uygulanır');
    db_query("DELETE FROM campaigns WHERE name = 'Kuponlu'");

    // Durdur / sil (kendi)
    req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'toggle', 'id' => $c1['id']]);
    check((int)db_fetch("SELECT is_active FROM campaigns WHERE id = ?", [$c1['id']])['is_active'] === 0, 'Satıcı kendi kampanyasını durdurabilir');
    req($s, '/satici/kampanya.php', ['token' => $tok, 'op' => 'toggle', 'id' => $c1['id']]);
    db_query("DELETE FROM campaigns WHERE id = ?", [$other]);

    // Satıcının ücretsiz kargo kampanyası: yalnızca kendi paketi, şart kendi kitaplarında
    req($s, '/satici/kampanya.php?action=add', ['token' => $tok, 'op' => 'save', 'name' => 'Site 2 Kitaba Kargo', 'type' => 'free_shipping', 'scope_type' => 'store', 'min_qty' => '2', 'is_active' => '1']);
    $fs = db_fetch("SELECT * FROM campaigns WHERE name = 'Site 2 Kitaba Kargo'");
    check($fs && (int)$fs['store_id'] === $site, 'Satıcı ücretsiz kargo kampanyası kaydedildi');
    $q = quote([$bs => 1, $bh => 1]);
    check(abs(grp($q, $site)['fee'] - 40) < 0.01, 'Şart sağlanmadı (1 kitap): satıcı paketi 40');
    $q = quote([$bs => 2, $bh => 1]);
    check(abs(grp($q, $site)['fee']) < 0.01 && abs(grp($q, 0)['fee'] - 40) < 0.01 && grp($q, $site)['waived_by'] === 'Site 2 Kitaba Kargo', 'Şart sağlandı: yalnızca satıcının paketi ücretsiz, ana mağaza paketi 40');

    // --- Sipariş: döküm kaydedilir, hakediş satıcının kendi paket ücreti ---
    $c = [];
    $cart = [['id' => $bs, 'qty' => 2], ['id' => $bh, 'qty' => 1], ['id' => $bb, 'qty' => 1]];
    // Havale/EFT varsayılan kapalı (kart da kapalı): sipariş oluşmaz, formdan EFT gelse de
    $before = (int)db_fetch("SELECT COUNT(*) c FROM orders")['c'];
    $stock_before = (int)db_fetch("SELECT stock FROM books WHERE id = ?", [$bs])['stock'];
    $r = req($c, '/checkout.php', ['complete_checkout' => '1', 'name' => 'Test Alıcı', 'email' => 'alici@example.com', 'phone' => '05550000000', 'address' => 'Test adres', 'district' => 'Etimesgut', 'city' => 'Ankara', 'accept_terms' => '1',
        'payment_method' => 'EFT / Havale', 'shipping_option' => 'ptt', 'cart_data' => json_encode($cart)]);
    check((int)db_fetch("SELECT COUNT(*) c FROM orders")['c'] === $before && (int)db_fetch("SELECT stock FROM books WHERE id = ?", [$bs])['stock'] === $stock_before
        && str_contains($r['body'], 'çevrimiçi sipariş alınamıyor') && !str_contains($r['body'], 'id="pmEft"'), 'Havale/EFT kapalıyken havale siparişi oluşmadı, stok düşmedi');
    set_setting('eft_enabled', '1');
    $c = [];
    $r = req($c, '/checkout.php', ['complete_checkout' => '1', 'name' => 'Test Alıcı', 'email' => 'alici@example.com', 'phone' => '05550000000', 'address' => 'Test adres', 'district' => 'Etimesgut', 'city' => 'Ankara', 'accept_terms' => '1',
        'payment_method' => 'EFT / Havale', 'shipping_option' => 'ptt', 'cart_data' => json_encode($cart)]);
    $o = db_fetch("SELECT * FROM orders ORDER BY id DESC LIMIT 1");
    check($o && abs($o['shipping_amount'] - 80) < 0.01, 'Sipariş kargo toplamı: 0 (kampanya) + 40 (ana) + 40 (alıcı öder) = 80');
    check($o && $o['shipping_address'] === "Test adres\nEtimesgut / Ankara", 'Teslimat adresine ilçe / il eklendi');
    $lbl = label_data((int)$o['id']);
    check($lbl && str_contains((string)$lbl['order']['shipping_address'], 'Etimesgut / Ankara'), 'Kargo etiketinde il/ilçe');
    // İl seçilmeden sipariş verilemez
    $cnt = (int)db_fetch("SELECT COUNT(*) c FROM orders")['c'];
    $c2 = [];
    $r2 = req($c2, '/checkout.php', ['complete_checkout' => '1', 'name' => 'Test Alıcı', 'email' => 'alici@example.com', 'phone' => '05550000000', 'address' => 'Test adres', 'district' => '', 'city' => 'Narnia', 'accept_terms' => '1',
        'payment_method' => 'EFT / Havale', 'shipping_option' => 'ptt', 'cart_data' => json_encode([['id' => $bb, 'qty' => 1]])]);
    check((int)db_fetch("SELECT COUNT(*) c FROM orders")['c'] === $cnt && str_contains($r2['body'], 'teslimat ilini seçin') && str_contains($r2['body'], 'teslimat ilçesini yazın'), 'İl/ilçe olmadan sipariş oluşmadı');
    // Üyenin kayıtlı adresi il/ilçeye geri ayrılır
    check(tr_split_address("Test adres\nEtimesgut / Ankara") === ['Test adres', 'Etimesgut', 'Ankara'] && tr_split_address('Eski tek satır adres') === ['Eski tek satır adres', '', ''], 'Kayıtlı adres il/ilçeye ayrılıyor');
    $bd = order_shipping_breakdown($o ?: []);
    $fee = []; foreach ((array)$bd as $g) $fee[(int)$g['store_id']] = (float)$g['fee'];
    check($bd && count($bd) === 3 && abs($fee[$site]) < 0.01 && abs($fee[0] - 40) < 0.01 && abs($fee[$buyer] - 40) < 0.01, 'Paket dökümü siparişe yazıldı');
    check((int)db_fetch("SELECT used_count FROM campaigns WHERE id = ?", [$fs['id']])['used_count'] === 1, 'Satıcının kargo kampanyası kullanım sayısı arttı');
    db_query("UPDATE orders SET status = 'Hazırlanıyor' WHERE id = ?", [$o['id']]);
    $rows = [];
    foreach (po_rows() as $pr) if ((int)$pr['order_id'] === (int)$o['id']) $rows[(int)$pr['store_id']] = $pr;
    $sh = function ($sid) use (&$rows) { return isset($rows[$sid]) ? (float)($rows[$sid]['shipping'] ?? -1) : -1; };
    check(abs($sh($site)) < 0.01, 'Hakediş: ücretsiz kargo veren satıcıya kargo payı 0');
    check(abs($sh($buyer) - 40) < 0.01, 'Hakediş: alıcı öder satıcıya kendi paketinin 40 TL kargosu');
    // Eski sipariş (döküm yok): eşit bölme sürer
    db_query("UPDATE orders SET shipping_breakdown = NULL WHERE id = ?", [$o['id']]);
    $rows = [];
    foreach (po_rows() as $pr) if ((int)$pr['order_id'] === (int)$o['id']) $rows[(int)$pr['store_id']] = $pr;
    check(abs($sh($buyer) - round(80 / 3, 2)) < 0.01, 'Dökümsüz eski siparişte kargo paket sayısına bölünür');

    // --- Ürün ve dükkân sayfası, kitap kartı etiketi ---
    db_query("UPDATE stores SET ship_mode = 'free', ship_free_min = 0 WHERE id = ?", [$site]);
    $g = [];
    $slug = db_fetch("SELECT slug FROM books WHERE id = ?", [$bf])['slug'];
    $r = req($g, '/detail.php?slug=' . rawurlencode($slug));
    if ($r['code'] !== 200 || strpos($r['body'], 'Bedava Kitabı') === false) $r = req($g, '/detail.php?id=' . $bf);
    check(strpos($r['body'], 'Kargo bedava') !== false, 'Ücretsiz kargolu sahafın kitap sayfasında "Kargo bedava"');
    $r = req($g, '/detail.php?id=' . $bb);
    if (strpos($r['body'], 'Alıcı Kitabı') === false) { $sl = db_fetch("SELECT slug FROM books WHERE id = ?", [$bb])['slug']; $r = req($g, '/detail.php?slug=' . rawurlencode($sl)); }
    check(strpos($r['body'], '(alıcı öder)') !== false, 'Alıcı öder sahafın kitap sayfasında kargo ücreti yazıyor');
    $r = req($g, '/magaza.php?s=bedava');
    check($r['code'] === 200 && strpos($r['body'], 'Kargo bedava') !== false, 'Dükkân sayfasında kargo bilgisi');
    $labels = array_column(campaign_badges(db_fetch("SELECT * FROM books WHERE id = ?", [$bf])), 'label');
    check(in_array('Kargo Bedava', $labels, true), 'Her zaman ücretsiz kargolu sahafın kitap kartında "Kargo Bedava" etiketi');

    // --- Yönetim paneli: kampanya listesinde sahip, dükkân formunda kargo ---
    db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);
    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);
    $r = req($a, '/admin/index.php?p=Campaigns');
    check(strpos($r['body'], 'Sahaf: Site Sahaf') !== false, 'Yönetim kampanya listesinde satıcı kampanyasının sahibi görünüyor');
    $r = req($a, '/admin/index.php?p=Stores&action=edit&id=' . $buyer);
    check(strpos($r['body'], 'name="ship_mode"') !== false && preg_match('/value="buyer" selected/', $r['body']), 'Yönetim dükkân formunda kargo ayarı');
    $r = req($a, '/admin/index.php?p=Settings');
    check(str_contains($r['body'], 'name="eft_enabled"') && str_contains($r['body'], 'id="eftEnabled" checked'), 'Ayarlarda Havale/EFT anahtarı (açık)');

    // --- Kart canlıyken Havale/EFT kapalı: yalnızca kart; formdan EFT gelse de sipariş kartla açılır ---
    set_setting('eft_enabled', '0');
    foreach (['payment_merchant_id' => '1', 'payment_api_key' => 'k', 'payment_merchant_salt' => 's', 'paytr_test_mode' => '0'] as $k => $v) set_setting($k, $v);
    $c = [];
    $r = req($c, '/checkout.php');
    check(str_contains($r['body'], 'name="payment_method" value="Kredi Kartı"') && !str_contains($r['body'], 'id="pmEft"') && !str_contains($r['body'], 'Havale / EFT</span>'), 'Ödeme sayfasında yalnızca kartla ödeme; Havale/EFT seçeneği ve rozeti yok');
    db_query("UPDATE books SET stock = 5 WHERE id IN (?, ?, ?)", [$bs, $bh, $bb]);
    $r = req($c, '/checkout.php', ['complete_checkout' => '1', 'name' => 'Test Alıcı', 'email' => 'alici@example.com', 'phone' => '05550000000', 'address' => 'Test adres', 'district' => 'Etimesgut', 'city' => 'Ankara', 'accept_terms' => '1',
        'payment_method' => 'EFT / Havale', 'shipping_option' => 'ptt', 'cart_data' => json_encode([['id' => $bh, 'qty' => 1]])]);
    $o = db_fetch("SELECT payment_method FROM orders ORDER BY id DESC LIMIT 1");
    check($o && $o['payment_method'] === 'Kredi Kartı', 'Formdan EFT gönderilse de sipariş kartla ödemeye yönlendi');
    $r = req($c, '/legal.php?p=mesafeli-satis');
    check(!str_contains($r['body'], 'Havale/EFT yoluyla'), 'Sözleşmede Havale/EFT ödeme yolu yazmıyor');
    $r = req($a, '/admin/index.php?p=Settings');
    check(str_contains($r['body'], 'id="eftEnabled" ') && !str_contains($r['body'], 'id="eftEnabled" checked'), 'Ayarlarda Havale/EFT anahtarı kapalı');
    check(str_contains($r['body'], 'Sitenin şu an kullandığı:</b> Mağaza No <code>1</code>') && str_contains($r['body'], 'bilgiler bu sayfadan okunuyor'), 'PayTR: kullanılan mağaza no ve kaynağı (panel) gösteriliyor');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
    exec('rm -rf ' . escapeshellarg($root));
}
echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nHEPSİ GEÇTİ\n";
exit($fails ? 1 : 0);
