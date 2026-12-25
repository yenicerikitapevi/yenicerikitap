<?php
/**
 * Google Merchant feed'i (_merchant_feed.php, merchant-feed.php). Geçici SQLite veritabanı kullanır, gerçek veriye dokunmaz.
 *   php tests/merchant_feed_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/gmc-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
mkdir($root . '/tmp', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
putenv('CANONICAL_URL=https://kitaplarinefendisi.com');
$_SERVER['HTTP_HOST'] = '127.0.0.1';
define('NK_NO_SESSION', true);
require __DIR__ . '/../config.php';
require __DIR__ . '/../_merchant_feed.php';

$fails = 0;
function check($ok, string $msg): void {
    global $fails;
    echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n";
    if (!$ok) $fails++;
}

// Birim
check(gmc_gtin('978-0-306-40615-7') === '9780306406157', 'tireli ISBN okunur');
check(gmc_gtin('9780306406157') === '9780306406157', 'geçerli ISBN-13');
check(gmc_gtin('9780306406158') === '', 'denetim hanesi yanlış ISBN gönderilmez');
check(gmc_gtin('0-306-40615-2') === '9780306406157', 'ISBN-10 → ISBN-13');
check(gmc_gtin('080442957X') === '9780804429573', 'X ile biten ISBN-10');
check(gmc_gtin('') === '' && gmc_gtin('0000000000') === '', 'boş / uydurma ISBN');
check(gmc_name('Belirtilmemiş') === '' && gmc_name('Kolektif / Belirtilmemiş') === '' && gmc_name('-') === '' && gmc_name('Can Yayınları') === 'Can Yayınları', 'yer tutucu adlar boş');
check(mb_strlen(gmc_text(str_repeat('şiir ', 100), 150)) <= 150, 'uzun metin kısaltılır');
check(gmc_text("a\x07b <b>c</b>&amp;d", 50) === 'ab c&d', 'denetim karakteri ve HTML temizlenir');

// Veri
db_query("DELETE FROM books");
file_put_contents($root . '/up/k.jpg', 'x');
db_query("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('shipping_options', ?)", [json_encode([['carrier' => 'ptt', 'price' => 100]])]);
db_query("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('shipping_free_limit', '5000')");
get_settings(true);
$store = function ($name, $active, $mode) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, ship_mode) VALUES (?, ?, ?, 'x', ?, ?)", [$name, slugify_tr($name), slugify_tr($name), $active, $mode]);
    return (int)db_last_id();
};
$acik = $store('Açık Sahaf', 1, 'site');
$bedava = $store('Bedava Sahaf', 1, 'free');
$kapali = $store('Kapalı Sahaf', 0, 'site');
db_query("INSERT INTO authors (name, slug) VALUES ('Kolektif / Belirtilmemiş', 'kb')");
$yok = (int)db_last_id();
db_query("INSERT INTO categories (name, slug) VALUES ('Tarih & Anı', 'tarih-ani')");
$cat = (int)db_last_id();
$mk = function ($title, array $o = []) use ($cat, $yok) {
    $o += ['price' => 50, 'stock' => 1, 'cover_image' => 'k.jpg', 'is_active' => 1, 'store_id' => null, 'condition_text' => null, 'isbn' => null, 'summary' => null];
    db_query("INSERT INTO books (title, slug, author_id, category_id, price, stock, cover_image, is_active, store_id, condition_text, isbn, summary) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
        [$title, 'b-' . bin2hex(random_bytes(5)), $yok, $cat, $o['price'], $o['stock'], $o['cover_image'], $o['is_active'], $o['store_id'], $o['condition_text'], $o['isbn'], $o['summary']]);
    return (int)db_last_id();
};
$yeni = $mk('Yeni Kitap', ['isbn' => '9780306406157', 'price' => 6000]);
$eski = $mk('Eski <Kitap> & "Dergi"', ['store_id' => $acik, 'condition_text' => 'Çok İyi', 'price' => 20.5, 'summary' => "Satır\x0B 1\n]]> son"]);
$anaIkinci = $mk('Ana Mağaza İkinci El', ['condition_text' => 'İyi']);
$kargosuz = $mk('Bedava Kargo', ['store_id' => $bedava]);
$tasinan = $mk('Taşınan', ['store_id' => $acik]);
db_query("INSERT INTO book_transfers (batch, book_id, to_store_id) VALUES ('t', ?, ?)", [$tasinan, $acik]);
$girmeyen = [$mk('Tükendi', ['stock' => 0]), $mk('Pasif', ['is_active' => 0]), $mk('Fiyatsız', ['price' => 0]), $mk('Kapaksız', ['cover_image' => '']),
    $mk('Dosyası yok', ['cover_image' => 'yok.jpg']), $mk('Kapalı', ['store_id' => $kapali])];
for ($i = 0; $i < 1005; $i++) $mk('Dolgu ' . $i); // 1000'lik okuma sınırı aşılır

$read = function (string $xml): array {
    $d = new DOMDocument();
    if (!@$d->loadXML($xml)) return [];
    $out = [];
    foreach ($d->getElementsByTagName('item') as $it) {
        $r = [];
        foreach ($it->childNodes as $c) if ($c->nodeType === XML_ELEMENT_NODE) $r[$c->localName] = $c->localName === 'shipping' ? $c->lastChild->textContent : $c->textContent;
        $out[$r['id']] = $r;
    }
    return $out;
};
try {
    $n = gmc_write_feed($root . '/f.xml');
    $f = $read((string)file_get_contents($root . '/f.xml'));
    check($n === 1010 && count($f) === 1010, "geçerli XML, tüm uygun kitaplar bir kez ({$n})");
    check(!array_filter($girmeyen, fn($id) => isset($f['YK-' . $id])), 'tükenen, pasif, fiyatsız, kapaksız, kapalı dükkân kitabı girmez');
    $y = $f['YK-' . $yeni]; $e = $f['YK-' . $eski];
    check($y['condition'] === 'new' && $y['gtin'] === '9780306406157' && !isset($y['identifier_exists']), 'yeni kitap: new + gtin');
    check($e['condition'] === 'used' && !isset($e['gtin']) && $e['identifier_exists'] === 'no', 'ikinci el, ISBN yok: used + identifier_exists no');
    check($e['price'] === '20.50 TRY' && $e['shipping'] === '100.00 TRY', 'fiyat ve kargo ücreti');
    check($y['shipping'] === '0.00 TRY' && $f['YK-' . $kargosuz]['shipping'] === '0.00 TRY', 'limit üstü ve ücretsiz kargolu dükkân: kargo 0');
    check(str_starts_with($e['link'], 'https://kitaplarinefendisi.com/kitap/') && $e['image_link'] === 'https://kitaplarinefendisi.com/cover.php?f=k.jpg', 'adresler yeni alan adında');
    check(!str_contains($e['title'], 'Belirtilmemiş') && $e['product_type'] === 'Kitap > Tarih & Anı', 'yer tutucu yazar başlığa girmez; kategori');
    check(!array_filter($f, fn($r) => isset($r['external_seller_id'])), 'satıcı kimliği varsayılan olarak yok');
    gmc_write_feed($root . '/s.xml', true);
    check($read((string)file_get_contents($root . '/s.xml'))['YK-' . $eski]['external_seller_id'] === 'magaza-' . $acik, '?satici=1: satıcı kimliği var');

    // Feed ile ürün sayfasındaki yapısal veri aynı
    $same = true;
    foreach ([$yeni, $eski, $anaIkinci, $kargosuz, $tasinan] as $id) {
        $o = jsonld_book(db_fetch("SELECT * FROM books WHERE id = ?", [$id]));
        $r = $f['YK-' . $id];
        $same = $same && $o['sku'] === $r['id'] && $o['url'] === $r['link'] && $o['offers']['price'] . ' TRY' === $r['price']
            && ($o['offers']['itemCondition'] === 'https://schema.org/NewCondition') === ($r['condition'] === 'new');
    }
    check($same, 'ürün kodu, adres, fiyat ve kondisyon yapısal veriyle aynı');
    check($f['YK-' . $anaIkinci]['condition'] === 'used' && $f['YK-' . $tasinan]['condition'] === 'new', 'kondisyon sayfadaki rozetle aynı');

    // Uç nokta: önbellek ve hata durumu
    $run = fn(): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d sys_temp_dir=' . escapeshellarg($root . '/tmp') . ' ' . escapeshellarg(__DIR__ . '/../merchant-feed.php'));
    $first = $run();
    check(count($read($first)) === 1010, 'merchant-feed.php feed verir');
    db_query("UPDATE books SET is_active = 0");
    check($run() === $first, 'bir saat içinde önbellekten sunulur');
    foreach (glob($root . '/tmp/gmc-*.xml') as $c) touch($c, time() - 7200);
    check($run() === $first, 'yeni feed boşsa son sağlam feed korunur');
    array_map('unlink', glob($root . '/tmp/gmc-*.xml'));
    check($run() === '', 'hiç feed yoksa boş feed sunulmaz (503)');
} finally {
    $st = null; $pdo = null;
    foreach (['/tmp', '/up', ''] as $d) { array_map(fn($p) => @unlink($p), array_filter(glob($root . $d . '/*') ?: [], 'is_file')); @rmdir($root . $d); }
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
