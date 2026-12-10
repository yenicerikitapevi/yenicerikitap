<?php
/**
 * _nk_dedupe.php CLI testi: Excel ile kodsuz eklenmiş kitapların aktarımda devralınması ve var olan mükerrerlerin birleştirilmesi.
 * Geçici SQLite veritabanı; canlı veriye dokunmaz. Yalnızca sentetik veri.
 *
 *   php tests/nk_dedupe_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/nk-dedupe-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $root . '/x.db');
putenv('UPLOAD_DIR=' . $root . '/up');
require __DIR__ . '/../config.php';

$fails = 0;
function check($ok, string $msg): void {
    global $fails;
    echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $msg . "\n";
    if (!$ok) $fails++;
}
function cnt($sql, $p = []) { return (int)db_fetch($sql, $p)['c']; }

$h = password_hash('Deneme123', PASSWORD_DEFAULT);
db_query("INSERT INTO stores (name, slug, username, password_hash, nadirkitap_code, is_active) VALUES ('Test Sahaf A', 'test-sahaf-a', 'testa', ?, '900001', 1)", [$h]);
$sa = (int)db_last_id();
db_query("INSERT INTO stores (name, slug, username, password_hash, nadirkitap_code, is_active) VALUES ('Test Sahaf B', 'test-sahaf-b', 'testb', ?, '900002', 1)", [$h]);
$sb = (int)db_last_id();
$cache = ['authors' => [], 'publishers' => [], 'categories' => []];
$auth = nk_resolve_entity('authors', 'Sabahattin Ali', $cache);
$auth2 = nk_resolve_entity('authors', 'Orhan Kemal', $cache);

// "Excel ile eklenmiş" kodsuz kayıt
$excel = function ($store, $title, $author_id, array $x = []) {
    db_query("INSERT INTO books (store_id, title, isbn, author_id, price, stock, cover_image, is_active, shelf_code, nk_image_names, summary) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)", [
        $store, $title, $x['isbn'] ?? null, $author_id, $x['price'] ?? 100, $x['cover'] ?? 'book_placeholder.svg', $x['active'] ?? 1,
        $x['shelf'] ?? null, isset($x['imgs']) ? json_encode($x['imgs']) : null, $x['summary'] ?? null,
    ]);
    $id = (int)db_last_id();
    book_refresh_slug($id);
    return $id;
};
$meta = function ($code, $name, $author, array $extra = []) {
    return array_merge(['sourceProductCode' => $code, 'name' => $name, 'author' => $author, 'publisher' => 'Yayınevi',
        'price' => '100 TL', 'stockCount' => '1', 'category1' => 'Edebiyat'], $extra);
};

// --- Saf yardımcılar ---
check(nk_dedupe_norm('KUYUCAKLI YUSUF') === nk_dedupe_norm('Kuyucaklı Yusuf.'), 'norm: Türkçe büyük/küçük harf ve noktalama farkı yok sayılır');
check(nk_dedupe_isbn('978-975-08-0013-2') === '9789750800132' && nk_dedupe_isbn('', "x\nISBN: 9789750800132") === '9789750800132' && nk_dedupe_isbn('12') === '', 'isbn: tireler, açıklamadaki ISBN, geçersiz');
check(nk_dedupe_images('["A/B/Foto_1.JPG","foto_1.jpg",""]') === ['foto_1.jpg'], 'images: dosya adı, küçük harf, tekil');
$p = nk_dedupe_pick([['id' => 5, 'shelf_code' => 'A1', 'price' => 50], ['id' => 3, 'shelf_code' => 'B2', 'price' => 70]], 'b2', 50);
check((int)$p['id'] === 3, 'pick: raf kodu fiyattan önce gelir');
check((int)nk_dedupe_pick([['id' => 5, 'shelf_code' => '', 'price' => 50], ['id' => 3, 'shelf_code' => '', 'price' => 70]], '', 50)['id'] === 5, 'pick: raf yoksa aynı fiyat');
check((int)nk_dedupe_pick([['id' => 5, 'shelf_code' => '', 'price' => 50], ['id' => 3, 'shelf_code' => '', 'price' => 70]], '', 10)['id'] === 3, 'pick: ayırt edilemezse en eski');

// --- 1) Aktarımda devralma ---
$e_img = $excel($sa, 'Kürk Mantolu Madonna', $auth, ['imgs' => ['kurk_1.jpg']]);
$e_isbn = $excel($sa, 'Başka Ad Yazılmış', $auth, ['isbn' => '978-975-08-0013-2', 'active' => 0]);
$e_title = $excel($sa, 'KUYUCAKLI YUSUF', $auth);
$e_other_store = $excel($sb, 'İçimizdeki Şeytan', $auth);
$before = cnt("SELECT COUNT(*) AS c FROM books WHERE store_id = ?", [$sa]);
nk_dedupe_index($sa, true);
$r = nk_save_items($sa, [
    ['meta' => $meta('K1', 'Kürk Mantolu Madonna (1. baskı)', 'Sabahattin Ali', ['image1' => 'https://img.nadirkitap.com/x/kurk_1.jpg'])],
    ['meta' => $meta('K2', 'Ayrı Bir Ad', 'Sabahattin Ali', ['isbn' => '9789750800132'])],
    ['meta' => $meta('K3', 'Kuyucaklı Yusuf', 'Sabahattin Ali')],
    ['meta' => $meta('K4', 'İçimizdeki Şeytan', 'Sabahattin Ali')], // eşi başka dükkânda: devralınmaz
    ['meta' => $meta('K5', 'Kuyucaklı Yusuf', 'Sabahattin Ali')], // ikinci nüsha: eş zaten kullanıldı, yeni kayıt
], false);
$after = cnt("SELECT COUNT(*) AS c FROM books WHERE store_id = ?", [$sa]);
check($r['saved'] === 5 && $after === $before + 2, 'devralma: 5 kitaptan 3ü kodsuz eşini kullandı, yalnızca 2 yeni kayıt (' . ($after - $before) . ')');
$row = function ($id) { return db_fetch("SELECT * FROM books WHERE id = ?", [$id]); };
check($row($e_img)['nadirkitap_code'] === 'K1', 'devralma: görsel dosya adıyla eşleşti');
check($row($e_isbn)['nadirkitap_code'] === 'K2' && (int)$row($e_isbn)['is_active'] === 1, 'devralma: ISBN ile eşleşti, satışa açıldı');
check($row($e_title)['nadirkitap_code'] === 'K3' && $row($e_title)['title'] === 'Kuyucaklı Yusuf', 'devralma: ad + yazar ile eşleşti, NadirKitap bilgisi yazıldı');
check($row($e_other_store)['nadirkitap_code'] === null && (int)$row($e_other_store)['store_id'] === $sb, 'devralma: başka dükkânın kaydına dokunulmadı');
check(cnt("SELECT COUNT(*) AS c FROM books WHERE nadirkitap_code = 'K5' AND store_id = ?", [$sa]) === 1, 'devralma: aynı adın ikinci nüshası yeni kayıt oldu');
$r = nk_save_items($sa, [['meta' => $meta('K3', 'Kuyucaklı Yusuf', 'Sabahattin Ali', ['price' => '150 TL'])]], false);
check((int)$r['book_ids'][0] === $e_title && cnt("SELECT COUNT(*) AS c FROM books WHERE store_id = ?", [$sa]) === $after, 'yeniden aktarım: artık kodla bulunuyor');

// Sıkı ad + yazar kuralları
$sd = (function () use ($h) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active) VALUES ('Test Sahaf D', 'test-sahaf-d', 'testd', ?, 1)", [$h]);
    return (int)db_last_id();
})();
$d_shelf = $excel($sd, 'Sefiller', $auth, ['shelf' => 'B7', 'price' => 250]);
$d_noauth = $excel($sd, 'Kartpostal', 0);
$d_cover = $excel($sd, 'Çalıkuşu', $auth, ['isbn' => '9789750800156', 'cover' => 'cover_isbn_generic.jpg']);
nk_dedupe_index($sd, true);
$png = (function () { $im = imagecreatetruecolor(40, 60); imagefill($im, 0, 0, 0x884422); ob_start(); imagepng($im); $b = ob_get_clean(); imagedestroy($im); return $b; })();
nk_save_items($sd, [
    ['meta' => $meta('D1', 'Sefiller', 'Sabahattin Ali', ['sellerShelfCode' => 'A3'])], // raf kodu farklı: başka nüsha
    ['meta' => $meta('D2', 'Kartpostal', '')],                                          // yazarsız: eşleşmez
    ['meta' => $meta('D3', 'Çalıkuşu', 'Sabahattin Ali', ['isbn' => '9789750800156']), 'images' => [['base64' => base64_encode($png), 'extension' => 'png']]],
], false);
check($row($d_shelf)['nadirkitap_code'] === null && (int)$row($d_shelf)['price'] === 250, 'sıkı: raf kodu farklı nüsha devralınmadı');
check($row($d_noauth)['nadirkitap_code'] === null, 'sıkı: yazarsız ad eşleşmedi');
check($row($d_cover)['nadirkitap_code'] === 'D3' && strpos((string)$row($d_cover)['cover_image'], 'nk_') === 0, 'devralma: Excel kapağı yerine NadirKitap fotoğrafı yazıldı');

// --- 2) Var olan mükerrerlerin birleştirilmesi ---
$sc = (function () use ($h) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active) VALUES ('Test Sahaf C', 'test-sahaf-c', 'testc', ?, 1)", [$h]);
    return (int)db_last_id();
})();
// Eski kayıtlar (Excel, kodsuz)
$u1 = $excel($sc, 'Bereketli Topraklar Üzerinde', $auth2, ['cover' => 'cover_u1.jpg', 'imgs' => ['bt_1.jpg'], 'shelf' => 'R-9']);
$u2 = $excel($sc, 'Murtaza', $auth2, ['isbn' => '9789750800149']);
$u3 = $excel($sc, 'Cemile', $auth2);
$u4 = $excel($sc, 'Gurbet Kuşları', $auth2); // siparişte geçiyor
$u5 = $excel($sc, 'Eşi Olmayan Kitap', $auth2);
db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total) VALUES (1, ?, 1, 10, 10)", [$u4]);
db_query("INSERT INTO book_showcase (book_id, showcase_id) VALUES (?, 7)", [$u3]);
// Aktarımın açtığı kodlu kopyalar (devralma öncesi sürümün yaptığı gibi)
$add_coded = function ($title, $code, array $x = []) use ($sc, $auth2) {
    db_query("INSERT INTO books (store_id, title, isbn, author_id, price, stock, cover_image, is_active, nadirkitap_code, nk_image_names, summary) VALUES (?, ?, NULL, ?, 100, 1, ?, 1, ?, ?, ?)",
        [$sc, $title, $auth2, $x['cover'] ?? 'book_placeholder.svg', $code, isset($x['imgs']) ? json_encode($x['imgs']) : null, $x['summary'] ?? null]);
    $id = (int)db_last_id();
    book_refresh_slug($id);
    return $id;
};
$c1 = $add_coded('Bereketli Topraklar Üzerinde (NK)', 'C1', ['imgs' => ['BT_1.JPG']]);
$c2 = $add_coded('Murtaza', 'C2', ['summary' => 'ISBN: 978-975-08-0014-9']);
$c3 = $add_coded('Cemile', 'C3', ['cover' => 'nk_c3.jpg']);
$c4 = $add_coded('Gurbet Kuşları', 'C4');
$c5a = $add_coded('Aynı Kod Eski', 'C5');
$c5b = $add_coded('Aynı Kod Yeni', 'C5');
db_query("UPDATE books SET is_active = 0 WHERE id = ?", [$c5b]); // en yenisi satıştan kalkmış: satıştaki eski kalmalı
db_query("INSERT INTO book_questions (store_id, book_id, name, message) VALUES (?, ?, 'Deneme', 'var mı?')", [$sc, $u2]);
$u3_slug = $row($u3)['slug'];

$found = nk_dedupe_pairs($sc);
$drops = array_map(fn($p) => (int)$p[1]['id'], $found['pairs']);
sort($drops);
$want = [$u1, $u2, $u3, $u4, $c5b];
sort($want);
check($drops === $want, 'bul: 4 kodsuz eş + 1 aynı kod bulundu, eşi olmayana dokunulmadı');
check(($found['counts']['görsel'] ?? 0) === 1 && ($found['counts']['ISBN'] ?? 0) === 1 && ($found['counts']['ad + yazar'] ?? 0) === 2 && ($found['counts']['aynı NadirKitap kodu'] ?? 0) === 1, 'bul: eşleşme türleri sayıldı');

$res = nk_dedupe_merge($sc);
check($res['deleted'] === 4 && $res['deactivated'] === 1, 'birleştir: 4 silindi, siparişteki 1 pasife alındı');
check(!$row($u1) && !$row($u2) && !$row($u3) && !$row($c5b), 'birleştir: kodsuz eşler ve satışta olmayan aynı-kod kaydı silindi');
check(cnt("SELECT COUNT(*) AS c FROM book_questions WHERE book_id = ?", [$c2]) === 1, 'birleştir: müşteri sorusu kalan kitaba taşındı');
check($row($u4) && (int)$row($u4)['is_active'] === 0 && $row($u4)['nadirkitap_code'] === null, 'birleştir: siparişteki kayıt silinmedi, pasif');
check($row($c1)['cover_image'] === 'cover_u1.jpg' && $row($c1)['shelf_code'] === 'R-9', 'birleştir: eksik kapak ve raf kodu kalan kayda aktarıldı');
check($row($c3)['cover_image'] === 'nk_c3.jpg', 'birleştir: kalan kaydın kendi kapağı korunur');
check(cnt("SELECT COUNT(*) AS c FROM book_showcase WHERE book_id = ? AND showcase_id = 7", [$c3]) === 1 && cnt("SELECT COUNT(*) AS c FROM book_showcase WHERE book_id = ?", [$u3]) === 0, 'birleştir: vitrin bağlantısı taşındı');
check(slug_redirect_target('book', $u3_slug) === $c3, 'birleştir: silinen kaydın adresi kalan kayda yönlenir');
check($row($u5) && $row($c5a), 'birleştir: eşi olmayan kitap ve satıştaki aynı-kod kaydı kaldı');
check(nk_dedupe_pairs($sc)['pairs'] === [], 'birleştir: ikinci taramada mükerrer kalmadı');

echo $fails ? "\n{$fails} KALDI\n" : "\nhepsi geçti\n";
exit($fails ? 1 : 0);
