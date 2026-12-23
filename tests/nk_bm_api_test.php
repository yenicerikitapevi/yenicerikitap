<?php
/**
 * nk/api.php (yer imi aktarım uç noktası) CLI testi. Geçici SQLite veritabanı kurar, php -S ile siteyi açar ve
 * tüm op'ları HTTP üzerinden dener. Yalnızca sentetik veri; dış ağa çıkmaz (fotoğraf indirme yalnızca hata yoluyla denenir).
 *
 *   php tests/nk_bm_api_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/nk-bm-api-test-' . bin2hex(random_bytes(6));
mkdir($root . '/up', 0775, true);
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

// --- Sentetik mağaza ve kitaplar ---
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, nadirkitap_code) VALUES (?, ?, ?, ?, 1, ?)",
    ['Deneme Sahaf', 'deneme-sahaf-' . bin2hex(random_bytes(3)), 'deneme' . bin2hex(random_bytes(3)), password_hash('x', PASSWORD_DEFAULT), '123123']);
$sid = (int)db_last_id();
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$au = (int)db_fetch("SELECT id FROM authors LIMIT 1")['id'];
$pu = (int)db_fetch("SELECT id FROM publishers LIMIT 1")['id'];
$mk = function ($code, $price, $stock, $cover) use ($sid, $cat, $au, $pu) {
    db_query("INSERT INTO books (store_id, title, author_id, publisher_id, category_id, price, stock, cover_image, is_active, nadirkitap_code, shelf_code, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, 'A-1', '2026-01-01 00:00:00')",
        [$sid, 'Sentetik ' . $code, $au, $pu, $cat, $price, $stock, $cover, $code]);
};
$mk('810001', 50, 1, 'nk_a.jpg');
$mk('810002', 75, 3, 'nk_b.jpg');
$mk('810003', 20, 1, 'book_placeholder.svg');
for ($i = 10; $i < 40; $i++) $mk('8100' . $i, 10, 1, 'nk_f' . $i . '.jpg');
$mk('810040', 14.5, 2, 'nk_k.jpg');   // kuruşlu fiyat
$mk('810041', 1000, 5, 'nk_l.jpg');   // 1000 TL üstü, çok stoklu
// Yeniçeri'nin kendi (mağazasız) kitabı: yer imi anahtarıyla devralınmamalı
db_query("INSERT INTO books (store_id, title, author_id, publisher_id, category_id, price, stock, cover_image, is_active, nadirkitap_code) VALUES (NULL, 'Kitabevi Kitabı', ?, ?, ?, 500, 1, 'ev.jpg', 1, '777001')", [$au, $pu, $cat]);
$house_id = (int)db_last_id();
$token = nk_token_create($sid, 'test');
$book = function ($code) use ($sid) { return db_fetch("SELECT * FROM books WHERE store_id = ? AND nadirkitap_code = ?", [$sid, $code]); };

// --- Sunucu ---
$port = 18000 + random_int(0, 2000);
$env = ['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => $root . '/x.db', 'UPLOAD_DIR' => $root . '/up', 'PHP_CLI_SERVER_WORKERS' => '3', 'PATH' => getenv('PATH')];
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/srv.log', 'w'], 2 => ['file', $root . '/srv.log', 'a']], $pipes, null, $env);
usleep(700000);

function api($body, ?string $tok, string $origin = 'https://www.nadirkitap.com', string $method = 'POST'): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/nk/api.php');
    $h = ['Content-Type: application/json'];
    if ($origin !== '') $h[] = 'Origin: ' . $origin;
    if ($tok !== null) $h[] = 'Authorization: Bearer ' . $tok;
    $hdr = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_POSTFIELDS => is_string($body) ? $body : json_encode($body), CURLOPT_TIMEOUT => 120,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdr) { $p = explode(':', $l, 2); if (count($p) === 2) $hdr[strtolower(trim($p[0]))] = trim($p[1]); return strlen($l); }]);
    $out = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $code, 'json' => json_decode($out, true), 'h' => $hdr];
}

try {
    // CORS ve kimlik
    $r = api(['op' => 'hello'], $token);
    check($r['status'] === 200 && $r['json']['ok'] && $r['json']['store']['nkCode'] === '123123' && $r['json']['booksPerRequest'] === 5, 'hello');
    check(($r['h']['access-control-allow-origin'] ?? '') === 'https://www.nadirkitap.com', 'hello: CORS başlığı NK kökenine verildi');
    check(!isset($r['h']['set-cookie']), 'hello: çerez yok');
    $r = api(['op' => 'hello'], $token, 'https://evil.example');
    check(!isset($r['h']['access-control-allow-origin']), 'yanlış kökende CORS başlığı yok');
    $r = api('', null, 'https://nadirkitap.com', 'OPTIONS');
    check($r['status'] === 204 && ($r['h']['access-control-allow-origin'] ?? '') === 'https://nadirkitap.com' && stripos($r['h']['access-control-allow-headers'] ?? '', 'Authorization') !== false, 'OPTIONS 204');
    $r = api(['op' => 'hello'], 'ynk_' . str_repeat('A', 43));
    check($r['status'] === 401 && $r['json']['code'] === 'TOKEN', '401 geçersiz anahtar');
    $r = api(['op' => 'hello'], null);
    check($r['status'] === 401, '401 anahtarsız');
    $r = api('{bozuk', $token);
    check($r['status'] === 400 && $r['json']['code'] === 'INPUT', '400 bozuk JSON');
    $r = api(['op' => 'sold', 'items' => array_fill(0, 1001, ['code' => '1'])], $token);
    check($r['status'] === 400, '400 sold çok uzun');

    // page: bilinen / bilinmeyen / kapaksız
    $r = api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'totalPages' => 1, 'rows' => [
        ['code' => '810001', 'price' => '1.250,50 TL', 'stock' => 1, 'shelf' => ''],
        ['code' => '810002', 'price' => '0 TL', 'stock' => 3, 'shelf' => 'B-7'],
        ['code' => '810003', 'price' => 'fiyat yok', 'stock' => null],
        ['code' => '999999', 'price' => '5 TL'],
        ['code' => '<x>'],
    ]], $token);
    check($r['status'] === 200 && $r['json']['updated'] === 2 && $r['json']['unknown'] === ['810003', '999999'], 'page: güncellenen 2, bilinmeyen + kapaksız listede');
    check(($r['json']['missing'] ?? null) === ['999999'], 'page: missing yalnızca sitede olmayan kod');
    check((float)$book('810001')['price'] === 1250.5 && (float)$book('810002')['price'] === 75.0 && $book('810002')['shelf_code'] === 'B-7' && (float)$book('810003')['price'] === 20.0, 'page: fiyat 0/okunamayan fiyat değişmedi, raf güncellendi');

    // page: Türkçe binlik ayırıcı, kuruş göstermeyen liste, sayı olarak gelen fiyat
    $r = api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [
        ['code' => '810040', 'price' => '14 TL', 'stock' => 2],
        ['code' => '810041', 'price' => '1.250 TL', 'stock' => 5],
    ]], $token);
    check((float)$book('810040')['price'] === 14.5 && (float)$book('810041')['price'] === 1250.0, 'page: "1.250 TL" = 1250, "14 TL" sitedeki 14,50\'yi bozmadı');
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810041', 'price' => 1300, 'stock' => 5], ['code' => '810040', 'price' => 16, 'stock' => 2]]], $token);
    check((float)$book('810041')['price'] === 1300.0 && (float)$book('810040')['price'] === 16.0, 'page: sayı olarak gelen fiyat yazıldı');
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810041', 'price' => '1,30 TL', 'stock' => 5]]], $token);
    check((float)$book('810041')['price'] === 1300.0, 'page: yüzde birin altına düşen fiyat yazılmadı');

    // sold
    $sold = ['op' => 'sold', 'items' => [
        ['code' => '810001', 'order' => 'S-1', 'qty' => 1, 'status' => 'kargobekleyen'],
        ['code' => '810002', 'order' => 'S-2', 'qty' => 1, 'status' => 'tamamlanan'],
        ['code' => '810002', 'order' => '', 'qty' => 1, 'status' => 'tamamlanan'],
        ['code' => '777777', 'order' => 'S-3', 'qty' => 1, 'status' => 'transfer'],
    ]];
    $r = api($sold, $token);
    $j = $r['json'];
    check($j['ok'] && $j['dropped'] === 1 && $j['decremented'] === 0 && $j['unknown'] === 1 && $j['stocked'] === 1 && $j['recheck'] === ['810002'], 'sold: stok 1 düştü, stok 3 denetime (recheck) gönderildi');
    check((int)$book('810001')['is_active'] === 0 && (int)$book('810001')['stock'] === 0 && (int)$book('810002')['stock'] === 3, 'sold: veritabanı (çok stoklu kitap sayılarak azaltılmadı)');
    $r = api($sold, $token);
    check($r['json']['already'] === 2 && $r['json']['dropped'] === 0 && $r['json']['recheck'] === [] && (int)$book('810002')['stock'] === 3, 'sold: aynı sipariş ikinci kez işlenmedi');
    // Geçmiş (tamamlanan) siparişler: NK stoğu 5, sitede 5; 5 eski sipariş stoğu iki kez düşürmemeli
    $hist = ['op' => 'sold', 'items' => array_map(function ($n) { return ['code' => '810041', 'order' => 'H-' . $n, 'qty' => 1, 'status' => 'tamamlanan']; }, range(1001, 1005))];
    $r = api($hist, $token);
    check($r['json']['dropped'] === 0 && $r['json']['recheck'] === ['810041'] && (int)$book('810041')['stock'] === 5 && (int)$book('810041')['is_active'] === 1, 'sold: geçmiş siparişler stoklu kitabı satıştan kaldırmadı');
    // İstemci stoğu Kitaplarım'dan okuyup page ile yazar (önce page, sonra sold sırası da aynı sonucu verir)
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810041', 'price' => '', 'stock' => 4]]], $token);
    api(['op' => 'sold', 'items' => [['code' => '810041', 'order' => 'H-2001', 'qty' => 1, 'status' => 'kargobekleyen']]], $token);
    check((int)$book('810041')['stock'] === 4, 'sold: page sonrası gelen sipariş stoğu ikinci kez düşürmedi');
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810001', 'price' => '50 TL', 'stock' => 1]]], $token);
    check((int)$book('810001')['is_active'] === 0, 'page: Sattıklarım\'dan yeni düşürülen kitap yeniden açılmadı');

    // Tam eşitleme: yarım ve tam
    $rows = function (array $codes) { return array_map(function ($c) { return ['code' => (string)$c, 'price' => '10 TL', 'stock' => 1]; }, $codes); };
    $run = api(['op' => 'run_start', 'mode' => 'full'], $token)['json']['runId'] ?? '';
    check(preg_match('/^ynb_/', $run) === 1, 'run_start');
    $r = api(['op' => 'page', 'mode' => 'full', 'runId' => $run, 'page' => 1, 'totalPages' => 2, 'rows' => $rows(array_merge(['810002', '810003'], range(810012, 810025)))], $token);
    check($r['json']['seen'] === true, 'page full: sayfa kaydedildi');
    $r = api(['op' => 'page', 'mode' => 'full', 'runId' => $run, 'page' => 2, 'totalPages' => 2, 'merge' => true, 'rows' => []], $token);
    check($r['json']['ok'] && $r['json']['seen'] === false, 'page full: kodsuz (okunamayan) sayfa görüldü sayılmadı');
    $r = api(['op' => 'run_finish', 'runId' => $run, 'total' => 16, 'error' => 'Durduruldu'], $token);
    check($r['json']['ok'] && $r['json']['candidates'] === 0 && $r['json']['complete'] === false, 'run_finish yarım: aday yok');
    $u = nk_seen_candidates($sid);
    check(empty($u['complete']) && !$u['candidates'], 'yarım tarama: nk_seen_candidates tamam saymadı');
    api(['op' => 'page', 'mode' => 'full', 'runId' => $run, 'page' => 2, 'totalPages' => 2, 'rows' => $rows(array_merge(range(810026, 810039), [810040, 810041]))], $token);
    $r = api(['op' => 'run_finish', 'runId' => $run, 'total' => 30, 'error' => ''], $token);
    check($r['json']['complete'] === true && $r['json']['candidates'] === 2, 'run_finish tam: 2 aday (810010, 810011)');
    $r = api(['op' => 'summary'], $token);
    check($r['json']['ok'] && $r['json']['complete'] === true && $r['json']['candidates'] === 2 && $r['json']['uncoded'] === 0, 'summary: tam tarama özeti (2 aday, kodsuz yok)');
    $u = nk_seen_candidates($sid);
    check(!empty($u['complete']) && array_column($u['candidates'], 'nadirkitap_code') === ['810010', '810011'], 'tam tarama: adaylar onay bekliyor');
    check((int)$book('810010')['is_active'] === 1, 'tam tarama: adaylar otomatik düşürülmedi');
    // Kodsuz (Excel'den) kitaplar: satılanlara karışmaz, ayrı listede; kodlu ikizi olan listelenmez; aktarılmamış kitap varken beklenir
    $mkx = function ($title, $created, $isbn = null) use ($sid, $au, $pu, $cat) {
        db_query("INSERT INTO books (store_id, title, author_id, publisher_id, category_id, price, stock, cover_image, is_active, nadirkitap_code, isbn, created_at) VALUES (?, ?, ?, ?, ?, 30, 1, 'x.jpg', 1, NULL, ?, ?)", [$sid, $title, $au, $pu, $cat, $isbn, $created]);
        return (int)db_last_id();
    };
    $xl = $mkx('Excel Kitabı', '2026-01-01 00:00:00');
    $xl_new = $mkx('Yeni Excel', date('Y-m-d H:i:s', time() + 60));
    $xl_twin = $mkx('Sentetik 810012', '2026-01-01 00:00:00'); // kodlu 810012 ile aynı ad + yazar
    $u = nk_seen_candidates($sid);
    check(array_column($u['candidates'], 'nadirkitap_code') === ['810010', '810011'], 'kodsuz: satılanlar listesi değişmedi');
    check(array_column($u['uncoded'], 'id') === [$xl] && strpos($u['note'], 'ayrı listelendi') !== false && strpos($u['note'], 'Mükerrer') !== false,
        'kodsuz: yalnızca taramadan önce eklenmiş, ikizi olmayan kitap ayrı listede');
    $r = nk_drop_uncoded($sid, [$xl, $xl_new, $xl_twin, 810010]);
    check(!empty($r['success']) && $r['dropped'] === 1, 'kodsuz: yalnızca listedeki kitap kaldırıldı');
    check((int)db_fetch("SELECT is_active FROM books WHERE id = ?", [$xl])['is_active'] === 0
        && (int)db_fetch("SELECT is_active FROM books WHERE id = ?", [$xl_twin])['is_active'] === 1
        && (int)$book('810010')['is_active'] === 1, 'kodsuz: ikiz ve kodlu aday dokunulmadı');
    db_query("UPDATE books SET is_active = 1, stock = 1 WHERE id = ?", [$xl]);
    db_query("UPDATE books SET is_active = 0 WHERE store_id = ? AND nadirkitap_code = '810039'", [$sid]); // satılıp düşürülmüş kodlu kitap
    $u = nk_seen_candidates($sid);
    check(array_column($u['uncoded'], 'id') === [$xl], 'kodsuz: satıştan kalkmış kodlu kitap listeyi engellemedi');
    db_query("UPDATE books SET is_active = 1, nadirkitap_code = '899999' WHERE store_id = ? AND nadirkitap_code = '810039'", [$sid]); // görülen ama sitede hiç olmayan kod
    $u = nk_seen_candidates($sid);
    check(!$u['uncoded'] && strpos($u['note'], 'henüz değerlendirilmedi') !== false && strpos($u['note'], '810039') !== false,
        'kodsuz: aktarılmamış görülmüş kitap varken listelenmedi (kod notta)');
    check(empty(nk_drop_uncoded($sid, [$xl])['success']), 'kodsuz: liste boşken kaldırma reddedildi');
    db_query("UPDATE books SET nadirkitap_code = '810039' WHERE store_id = ? AND nadirkitap_code = '899999'", [$sid]);
    $bulk = [];
    for ($k = 0; $k < 60; $k++) $bulk[] = $mkx('Toplu Excel ' . $k, '2026-01-01 00:00:00');
    $u = nk_seen_candidates($sid);
    check(!$u['uncoded'] && strpos($u['note'], 'görülen kitap sayısı') !== false, 'kodsuz: görülen kitap sayısı az: listelenmedi');
    db_query("DELETE FROM books WHERE id IN (" . implode(',', array_merge([$xl, $xl_new, $xl_twin], $bulk)) . ")");
    // merge: kayma sonrası yeniden okunan sayfa önceki kodları korur
    api(['op' => 'page', 'mode' => 'full', 'runId' => $run, 'page' => 2, 'totalPages' => 2, 'merge' => true, 'rows' => $rows(['810010'])], $token);
    $pc = array_column(db_fetch_all("SELECT code FROM nk_seen_codes WHERE run_id = ? AND page = 2", [$run]), 'code');
    check(in_array('810010', $pc, true) && in_array('810026', $pc, true), 'page merge: sayfanın eski ve yeni kodları birlikte');
    $r = api(['op' => 'page', 'mode' => 'full', 'runId' => 'ynb_1_20260101_000000_abcdef', 'page' => 1, 'rows' => []], $token);
    check($r['status'] === 400, 'page full: bilinmeyen runId 400');

    // books: fotoğrafsız, fotoğraf hatalı, hatalı öğeler
    $r = api(['op' => 'books', 'items' => [
        ['meta' => ['sourceProductCode' => '820001', 'name' => 'Uydurma Roman', 'author' => 'Deneme Yazar', 'publisher' => 'Deneme Yayın', 'price' => '120 TL', 'stockCount' => '2',
            'category1' => 'Edebiyat', 'category2' => 'Roman', 'sellerShelfCode' => 'C-3', 'sourceUrl' => 'https://www.nadirkitap.com/uydurma-kitap820001.html'], 'photos' => []],
        ['meta' => ['sourceProductCode' => '820002', 'name' => 'Fotoğrafı Gelmeyen', 'price' => '10 TL'], 'photos' => ['http://static.nadirkitap.com/a.jpg', 'https://evil.example/b.jpg']],
        ['meta' => ['sourceProductCode' => 'abc', 'name' => 'Kodsuz']],
        ['meta' => ['sourceProductCode' => '820003', 'name' => '']],
    ]], $token);
    $res = $r['json']['results'] ?? [];
    check($r['json']['saved'] === 2 && $res[0]['ok'] && $res[0]['photos'] === 0 && $res[1]['ok'] && !$res[2]['ok'] && !$res[3]['ok'], 'books: 2 kayıt, 2 hatalı öğe reddedildi');
    $b = $book('820001');
    check($b && (float)$b['price'] === 120.0 && (int)$b['stock'] === 2 && $b['shelf_code'] === 'C-3' && $b['cover_image'] === 'book_placeholder.svg', 'books: kitap kaydedildi');
    check(!isset($res[1]['error']) && strpos($res[1]['photoError'] ?? '', 'geçersiz') !== false, 'books: geçersiz fotoğraf adresi atlandı, kitap kaydedildi');

    // books: Yeniçeri'nin kendi kitabı devralınmaz
    $r = api(['op' => 'books', 'items' => [['meta' => ['sourceProductCode' => '777001', 'name' => 'Ele gecirildi', 'price' => '1 TL']]]], $token);
    $hb = db_fetch("SELECT * FROM books WHERE id = ?", [$house_id]);
    check($hb['store_id'] === null && $hb['title'] === 'Kitabevi Kitabı' && (float)$hb['price'] === 500.0, 'books: mağazasız (kitabevi) kitabı değişmedi');
    $own = $book('777001');
    check($own && (int)$own['id'] !== $house_id, 'books: aynı kod satıcının mağazasına ayrı kayıt olarak eklendi');

    // books: Sattıklarım'dan yeni düşürülen kitap ve NK stoğu 0 olan kitap yeniden satışa açılmaz
    $st1 = (int)$book('810001')['stock'];
    $r = api(['op' => 'books', 'items' => [['meta' => ['sourceProductCode' => '810001', 'name' => 'Sentetik 810001', 'price' => '50', 'stockCount' => '1']]]], $token);
    check(($r['json']['results'][0]['ok'] ?? false) && (int)$book('810001')['is_active'] === 0 && (int)$book('810001')['stock'] === $st1, 'books: yeni düşürülen kitap kapalı kaldı');
    $r = api(['op' => 'books', 'items' => [['meta' => ['sourceProductCode' => '810003', 'name' => 'Sentetik 810003', 'price' => '20', 'stockCount' => '0']]]], $token);
    check((int)$book('810003')['stock'] === 0, 'books: NK stoğu 0 → sitede stok 0');
    $r = api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810001', 'price' => 50, 'stock' => 0]]], $token);
    check(!in_array('810001', $r['json']['unknown'] ?? [], true), 'page: satıştan kalkmış kapaksız kitap aktarım listesine konmadı');
    $r = api(['op' => 'books', 'items' => array_fill(0, 6, ['meta' => []])], $token);
    check($r['status'] === 400, 'books: 6 öğe 400');

    // 409: aynı mağazanın kilidi tutulurken
    $fp = fopen(rtrim(sys_get_temp_dir(), '/') . '/ynk_bm_' . $sid . '.lock', 'c');
    flock($fp, LOCK_EX);
    $r = api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => []], $token);
    check($r['status'] === 409 && $r['json']['code'] === 'BUSY', '409 BUSY (mağaza kilidi)');
    flock($fp, LOCK_UN);
    $r = api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => []], $token);
    check($r['status'] === 200, 'kilit bırakılınca 200');

    // Sitede satılan kitap: NadirKitap'ta hâlâ stok 1 görünse de eşitleme yeniden satışa açmaz
    $mk('810090', 40, 1, 'nk_s.jpg');
    $b90 = (int)$book('810090')['id'];
    db_query("UPDATE books SET stock = 0 WHERE id = ?", [$b90]);
    db_query("INSERT INTO orders (order_number, total_amount, shipping_amount, status, payment_method, shipping_address) VALUES ('YNC-S-1', 40, 0, 'Hazırlanıyor', 'Kredi Kartı', 'A')");
    $o90 = (int)db_last_id();
    db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 40, 40, ?)", [$o90, $b90, $sid]);
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810090', 'price' => '40 TL', 'stock' => 1]]], $token);
    check((int)$book('810090')['stock'] === 0, 'page: sitede satılan kitabın stoğu NadirKitap stoğuyla geri artmadı');
    db_query("UPDATE books SET stock = 0, is_active = 0 WHERE id = ?", [$b90]);
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810090', 'price' => '40 TL', 'stock' => 1]]], $token);
    check((int)$book('810090')['is_active'] === 0, 'page: sitede satılan kitap yeniden satışa açılmadı');
    db_query("UPDATE books SET is_active = 1 WHERE id = ?", [$b90]);
    $m90 = ['sourceProductCode' => '810090', 'name' => 'Sentetik 810090 (güncel)', 'author' => 'Yazar', 'publisher' => 'Yayınevi', 'price' => '40 TL', 'stockCount' => '1', 'category1' => 'Roman'];
    $sv = nk_save_items($sid, [['meta' => $m90]], false);
    $after = db_fetch_all("SELECT id, stock, title FROM books WHERE store_id = ? AND nadirkitap_code = '810090'", [$sid]);
    check(($sv['saved'] ?? 0) === 1 && count($after) === 1 && (int)$after[0]['id'] === $b90 && $after[0]['title'] === 'Sentetik 810090 (güncel)' && (int)$after[0]['stock'] === 0, 'books: tam aktarım kitabı güncelledi ama sitede satılan nüshanın stoğunu artırmadı');
    // Eski ama hâlâ hazırlanan sipariş süre sınırına takılmaz; kopya kaydın satışı da sayılır
    db_query("UPDATE orders SET created_at = '2020-01-01 00:00:00' WHERE id = ?", [$o90]);
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810090', 'price' => '40 TL', 'stock' => 1]]], $token);
    check((int)$book('810090')['stock'] === 0, 'page: 30 günden eski ama hazırlanan sipariş de sayıldı');
    $mk('810091', 40, 0, 'nk_t.jpg');
    $old91 = (int)db_fetch("SELECT id FROM books WHERE nadirkitap_code = '810091'")['id'];
    db_query("INSERT INTO orders (order_number, total_amount, shipping_amount, status, payment_method, shipping_address) VALUES ('YNC-S-2', 40, 0, 'Kargolandı', 'Kredi Kartı', 'A')");
    db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 40, 40, ?)", [(int)db_last_id(), $old91, $sid]);
    db_query("UPDATE books SET is_active = 0 WHERE id = ?", [$old91]);
    $mk('810091', 40, 0, 'nk_u.jpg'); // aynı kodun yeni kaydı (eşitleme en yenisini günceller)
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810091', 'price' => '40 TL', 'stock' => 1]]], $token);
    check((int)db_fetch("SELECT stock FROM books WHERE nadirkitap_code = '810091' ORDER BY id DESC LIMIT 1")['stock'] === 0, 'page: aynı NK kodlu eski kaydın sitedeki satışı da sayıldı');
    db_query("UPDATE orders SET status = 'İptal' WHERE id = ?", [$o90]);
    api(['op' => 'page', 'mode' => 'new', 'page' => 1, 'rows' => [['code' => '810090', 'price' => '40 TL', 'stock' => 1]]], $token);
    check((int)$book('810090')['stock'] === 1, 'page: sipariş iptal edilince NadirKitap stoğu yeniden yazıldı');

    // İptal edilen anahtar
    nk_token_revoke_all($sid);
    $r = api(['op' => 'hello'], $token);
    check($r['status'] === 401, 'iptal edilen anahtar 401');
} catch (Throwable $e) {
    check(false, 'istisna: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    proc_terminate($srv);
    proc_close($srv);
    if ($fails) echo "Sunucu günlüğü: {$root}/srv.log\n";
}

echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nTÜMÜ GEÇTİ\n";
exit($fails ? 1 : 0);
