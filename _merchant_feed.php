<?php
/**
 * GOOGLE MERCHANT CENTER ÜRÜN FEED'İ — /google-merchant.xml (merchant-feed.php sunar; testi: tests/merchant_feed_test.php)
 *
 * Feed'e girenler: satışta, stoğu ve fiyatı olan, gerçek kapağı bulunan kitaplar (kapalı dükkânların kitapları girmez).
 * Fiyat, stok, kondisyon, adres ve ürün kodu (YK-<id>) ürün sayfasındaki yapısal veriyle (jsonld_book) aynı kaynaktan gelir.
 *
 * Satıcı kimliği (g:external_seller_id) yalnızca Merchant Center hesabı Google tarafından "çok satıcılı" (multi-seller)
 * hesaba çevrildikten sonra gerekir; o zaman Merchant Center'daki adres /google-merchant.xml?satici=1 yapılır.
 */
if (!defined('SITE_URL')) exit;

/** Metin: HTML ve XML'de geçersiz denetim karakterleri atılır, boşluklar sadeleşir, kelime sınırında kısaltılır */
function gmc_text($text, int $max): string {
    $t = html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'UTF-8');
    $t = strip_tags(preg_replace('~<(?:br|/p|/li|/div)[^>]*>~i', ' ', $t));
    $t = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $t);
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    if (mb_strlen($t, 'UTF-8') <= $max) return $t;
    $cut = mb_substr($t, 0, $max - 1, 'UTF-8');
    $sp = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($sp !== false && $sp > $max * 0.6) $cut = mb_substr($cut, 0, $sp, 'UTF-8');
    return $cut . '…';
}

/** "Belirtilmemiş", "Kolektif / Belirtilmemiş", "-" gibi yer tutucu yazar / yayınevi adları boş sayılır */
function gmc_name($name): string {
    $n = gmc_text($name, 70);
    return (preg_match('/belirtilmemi[sş]|bilinmiyor/iu', $n) || !preg_match('/[\p{L}\p{N}]/u', $n)) ? '' : $n;
}

/** ISBN → 13 haneli GTIN (ISBN-10 çevrilir); denetim hanesi tutmuyorsa '' (uydurma/hatalı barkod gönderilmez) */
function gmc_gtin($isbn): string {
    $s = strtoupper(preg_replace('/[^0-9Xx]/', '', (string)$isbn));
    $check13 = function (string $d12): string {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) $sum += (int)$d12[$i] * ($i % 2 ? 3 : 1);
        return (string)((10 - $sum % 10) % 10);
    };
    if (preg_match('/^97[89]\d{10}$/', $s)) return $check13(substr($s, 0, 12)) === $s[12] ? $s : '';
    if (preg_match('/^\d{9}[\dX]$/', $s) && !preg_match('/^(\d)\1{8}/', $s)) {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) $sum += (10 - $i) * ($s[$i] === 'X' ? 10 : (int)$s[$i]);
        if ($sum % 11 === 0) return ($d = '978' . substr($s, 0, 9)) . $check13($d);
    }
    return '';
}

/** Tek kitabın <item> XML'i; kitap feed'e uygun değilse null */
function gmc_item(array $b, float $carrier_price, bool $with_seller = false): ?string {
    $title = gmc_text($b['title'] ?? '', 150);
    $cover = cover_url($b['cover_image'] ?? '');
    if ($title === '' || (float)$b['price'] <= 0 || (int)$b['stock'] <= 0 || preg_match('/placeholder|\.svg(\?|$)/i', $cover)) return null;

    $author = gmc_name($b['author_name'] ?? '');
    $brand = gmc_name($b['publisher_name'] ?? '');
    if ($author !== '' && mb_strlen($title . ' - ' . $author, 'UTF-8') <= 150) $title .= ' - ' . $author;

    $facts = array_filter([
        $author !== '' ? 'Yazar: ' . $author : '',
        $brand !== '' ? 'Yayınevi: ' . $brand : '',
        !empty($b['year']) ? 'Basım yılı: ' . (int)$b['year'] : '',
        !empty($b['pages']) ? (int)$b['pages'] . ' sayfa' : '',
        trim((string)($b['condition_text'] ?? '')) !== '' ? 'Kondisyon: ' . $b['condition_text'] : '',
    ]);
    $summary = gmc_text($b['summary'] ?? '', 1500);
    $desc = trim($summary . ($facts ? ($summary !== '' ? ' ' : '') . implode('. ', $facts) . '.' : ''));

    $gtin = gmc_gtin($b['isbn'] ?? '');
    $price = round((float)$b['price'], 2);
    $ship = ship_group_fee(store_ship_rule($b['store_id'] ?? 0), $price, $carrier_price);
    $category = trim((string)($b['category_name'] ?? '')) !== '' ? category_display_name($b['category_name']) : '';
    $money = fn(float $v): string => number_format($v, 2, '.', '') . ' TRY';

    $f = [
        'id' => 'YK-' . (int)$b['id'],
        'title' => $title,
        'description' => $desc !== '' ? $desc : $title,
        'link' => abs_url(book_path($b)),
        'image_link' => abs_url($cover),
        'availability' => 'in_stock',
        'price' => $money($price),
        'condition' => book_is_sold_as_new($b) ? 'new' : 'used',
        'brand' => $brand,
        'gtin' => $gtin,
        'identifier_exists' => $gtin === '' ? 'no' : '',
        'google_product_category' => '784', // Media > Books
        'product_type' => $category !== '' ? gmc_text('Kitap > ' . $category, 750) : 'Kitap',
        'external_seller_id' => $with_seller ? 'magaza-' . (int)($b['store_id'] ?? 0) : '',
    ];
    $x = "<item>\n";
    foreach ($f as $k => $v) {
        if ($v !== '') $x .= "<g:{$k}>" . htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</g:{$k}>\n";
    }
    // Kargo kuralı satıcıya göre değiştiği için ücret kitap başına yazılır (tek kitaplık sipariş)
    return $x . '<g:shipping><g:country>TR</g:country><g:price>' . $money($ship) . "</g:price></g:shipping>\n</item>\n";
}

/** Tüm feed'i dosyaya yazar, yazılan kitap sayısını döndürür. Satır satır okur: 512 MB'lık sunucuda belleği doldurmaz. */
function gmc_write_feed(string $file, bool $with_seller = false): int {
    global $pdo;
    $fh = fopen($file, 'wb');
    if (!$fh) throw new RuntimeException('Feed dosyası açılamadı');
    $put = function (string $s) use ($fh) {
        if (fwrite($fh, $s) !== strlen($s)) throw new RuntimeException('Feed dosyası yazılamadı (disk dolu olabilir)');
    };
    try {
        $put('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n<channel>\n"
            . '<title>' . htmlspecialchars(SEO_BRAND, ENT_XML1) . "</title>\n<link>" . htmlspecialchars(CANONICAL_URL . '/', ENT_XML1) . "</link>\n<description>Kitap listesi</description>\n");
        $carrier_price = (float)shipping_option('')['price'];
        $n = 0;
        $last = 0;
        do { // 1000'er kitap
            $st = $pdo->prepare("SELECT b.id, b.slug, b.title, b.isbn, b.price, b.stock, b.pages, b.year, b.summary, b.cover_image, b.condition_text, b.store_id,
                    a.name AS author_name, p.name AS publisher_name, c.name AS category_name,
                    CASE WHEN EXISTS (SELECT 1 FROM book_transfers t WHERE t.book_id = b.id AND t.to_store_id = b.store_id AND t.undone_at IS NULL) THEN 1 ELSE 0 END AS is_transferred
                FROM books b
                LEFT JOIN authors a ON a.id = b.author_id
                LEFT JOIN publishers p ON p.id = b.publisher_id
                LEFT JOIN categories c ON c.id = b.category_id
                LEFT JOIN stores s ON s.id = b.store_id
                WHERE b.id > ? AND b.is_active = 1 AND b.stock > 0 AND b.price > 0 AND (b.store_id IS NULL OR b.store_id = 0 OR s.is_active = 1)
                ORDER BY b.id LIMIT 1000");
            $st->execute([$last]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $b) {
                $last = (int)$b['id'];
                $item = gmc_item($b, $carrier_price, $with_seller);
                if ($item !== null) { $put($item); $n++; }
            }
        } while (count($rows) === 1000);
        $put("</channel>\n</rss>\n");
        if (!fflush($fh)) throw new RuntimeException('Feed dosyası yazılamadı');
        return $n;
    } finally {
        fclose($fh);
    }
}
