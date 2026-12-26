<?php
/**
 * Kitapların Efendisi'nin kitaplarını bir dükkâna taşıma ve geri alma (yönetim paneli → Alt Dükkanlar).
 *   php tests/store_transfer_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/xfer-test-' . bin2hex(random_bytes(6));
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
// Örnek verideki kitaplar temizlenir; senaryo kendi kitaplarıyla kurulur
db_query("DELETE FROM book_showcase");
db_query("DELETE FROM books");
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$mkstore = function ($name, $user, $active, $status) {
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES (?, ?, ?, 'x', ?, ?)", [$name, $user, $user, $active, $status]);
    return (int)db_last_id();
};
$yen = $mkstore('Yeniçeri Kitabevi', 'yenicerikitabevi', 0, 'pending');
$umay = $mkstore('Umay Sahaf', 'umay', 1, 'approved');
$mk = function ($title, $store, $active, $cond) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id, condition_text) VALUES (?, ?, ?, 100, 3, 'x.jpg', ?, ?, ?)",
        [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $active, $store, $cond]);
    return (int)db_last_id();
};
$h1 = $mk('Ev Kitabı Bir', null, 1, null);
$h2 = $mk('Ev Kitabı İki', null, 1, 'İyi');
$h3 = $mk('Ev Kitabı Pasif', null, 0, null);
$u1 = $mk('Umay Kitabı', $umay, 1, 'İyi');
db_query("INSERT INTO book_questions (store_id, book_id, name, email, message) VALUES (NULL, ?, 'A', 'a@x.com', 'Var mı?')", [$h1]);
$qid = (int)db_last_id();
db_query("INSERT INTO book_questions (store_id, book_id, name, email, message, reply) VALUES (NULL, ?, 'B', 'b@x.com', 'Eski soru', 'Var')", [$h1]);
$qold = (int)db_last_id();
// Taşımadan önce verilmiş, henüz kargolanmamış bir Kitapların Efendisi siparişi (satıcı sipariş anında yazılır: NULL)
db_query("INSERT INTO orders (order_number, user_id, total_amount, status, payment_method) VALUES ('KE-ESKI-1', 2, 100, 'Hazırlanıyor', 'Kredi Kartı')");
$old_order = (int)db_last_id();
db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 100, 100, NULL)", [$old_order, $h1]);
db_query("INSERT INTO campaigns (name, type, scope_type, value, is_active) VALUES ('Ana mağaza %10', 'percent', 'main_store', 10, 1)");
// Bu senaryo vitrinlerin yalnızca ana mağaza kipini sınar (varsayılan karışık kip home_sections_test'te)
db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('home_mix_store_books', '0')");
get_settings(true);

// Kitap kartındaki başlık (Sahaflarımız bölümündeki kapak alt yazısı sayılmaz)
$card = function ($html, $title) { return (bool)preg_match('/>\s*' . preg_quote($title, '/') . '\s*</u', $html); };
// Ana sayfa, sahaf bölümleri (sahaflardan yeni eklenenler, sahaf şeridi, dergiler, kategori kartları) çıkarılarak: vitrinler, öne çıkan kitap ve koleksiyonlar
$house_part = function ($html) {
    $n = 0;
    $out = preg_replace('#<!-- SAHAF-BLOK -->.*?<!-- /SAHAF-BLOK -->#s', '', $html, -1, $n);
    return $n === 2 && str_contains($out, '<!-- KE-VITRIN-BASLA -->') ? $out : '';
};
$book = function ($id) { return db_fetch("SELECT store_id, condition_text, is_active FROM books WHERE id = ?", [$id]); };

$port = 18000 + random_int(9501, 11000);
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


$field = function ($html, $name) { return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m) ? html_entity_decode($m[1]) : ''; };

try {
    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);

    // Onaysız dükkâna taşınmaz
    $r = req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen);
    check($r['code'] === 200 && str_contains($r['body'], 'onaylı ve aktif değil'), 'onaysız dükkân için uyarı gösterildi');
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'TAŞI']);
    check($book($h1)['store_id'] === null, 'onaysız dükkâna kitap taşınmadı');

    // Ana sayfa taşımadan önce ev kitabını gösteriyor
    $v = [];
    $home = $house_part(req($v, '/index.php')['body']);
    check($card($home, 'Ev Kitabı Bir') && !$card($home, 'Umay Kitabı'), 'taşımadan önce ana sayfa: yalnızca ana mağaza kitapları');

    db_query("UPDATE stores SET is_active = 1, approval_status = 'approved' WHERE id = ?", [$yen]);
    $r = req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen);
    check(str_contains($r['body'], '<b>2</b> satıştaki kitap taşınacak') && str_contains($r['body'], '<b>1</b> kitap şimdiye kadar yeni'), 'önizleme: 2 satıştaki kitap, 1 kondisyonsuz');
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'yanlış']);
    check($book($h1)['store_id'] === null, 'onay yazısı yanlışsa taşınmadı');

    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'taşı']);
    get_settings(true);
    check((int)$book($h1)['store_id'] === $yen && (int)$book($h2)['store_id'] === $yen, 'satıştaki iki kitap Yeniçeri Kitabevi\'ne taşındı');
    check($book($h3)['store_id'] === null, 'satışta olmayan kitap yerinde kaldı');
    check((int)$book($u1)['store_id'] === $umay, 'başka dükkânın kitabına dokunulmadı');
    check($book($h1)['condition_text'] === 'Yeni' && $book($h2)['condition_text'] === 'İyi', 'kondisyonsuz kitaba "Yeni" yazıldı, kondisyonlu korundu');
    check((int)db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qid])['store_id'] === $yen
        && db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qold])['store_id'] === null, 'yanıt bekleyen soru dükkâna geçti, yanıtlanmış soru yerinde');
    check(home_store_id() === $yen, 'dükkân ana dükkân oldu');

    // Eski sipariş Kitapların Efendisi'nde kalır; dükkânın paneline düşmez
    check(so_to_ship_count($yen) === 0 && !so_store_orders($yen) && !so_store_items($old_order, $yen), 'taşımadan önceki sipariş dükkânın paneline düşmedi');
    [$ok] = so_ship($old_order, $yen, 'ptt', 'SAHTE1');
    check(!$ok && db_fetch("SELECT tracking_number FROM orders WHERE id = ?", [$old_order])['tracking_number'] === null, 'dükkân eski siparişe kargo bilgisi giremez');
    check(label_data($old_order, null) !== null && label_data($old_order, $yen) === null, 'eski siparişin etiketi Kitapların Efendisi adına');
    $r = req($a, '/admin/index.php?p=Orders&status=all&store=house');
    check(str_contains($r['body'], 'KE-ESKI-1'), 'yönetimde "Kitapların Efendisi" sipariş filtresinde duruyor');
    $r = req($a, '/admin/index.php?p=Orders&status=all&store=' . $yen);
    check(!str_contains($r['body'], 'KE-ESKI-1'), 'dükkân filtresinde görünmüyor');

    // Yönetici taşınan kitabın fiyatını değiştirebilir (sahaf kilidi ana dükkâna uygulanmaz)
    $r = req($a, '/admin/index.php?p=Products&action=edit&id=' . $h1);
    check($r['code'] === 200 && str_contains($r['body'], 'name="price"') && !str_contains($r['body'], 'fiyatı satıcı belirler'), 'ürün düzenlemede fiyat kilitli değil');
    $r = req($a, '/admin/index.php?p=Products&action=edit&id=' . $u1);
    check(str_contains($r['body'], 'fiyatı satıcı belirler'), 'başka sahafın kitabında fiyat kilidi sürüyor');
    $own = $mk('Dükkânın Kendi Kitabı', $yen, 1, 'İyi');
    $r = req($a, '/admin/index.php?p=Products&action=edit&id=' . $own);
    check(str_contains($r['body'], 'fiyatı satıcı belirler'), 'ana dükkânın kendi eklediği kitapta fiyat kilidi sürüyor (yalnızca taşınanlar açık)');

    // Ana dükkân tek: kitaplar oradayken başka dükkâna taşınamaz
    $h4 = $mk('Ev Kitabı Dört', null, 1, null);
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $umay, ['confirm' => 'TAŞI']);
    check($book($h4)['store_id'] === null && home_store_id() === $yen, 'kitaplar başka dükkândayken ikinci bir dükkâna taşıma reddedildi');
    // Aynı dükkâna ikinci taşıma, sonra yalnızca onu geri al: ilk taşımanın kitapları ana sayfada kalır
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'TAŞI']);
    get_settings(true);
    check((int)$book($h4)['store_id'] === $yen, 'ikinci taşıma yapıldı');
    $r = req($a, '/admin/index.php?p=Stores');
    req($a, '/admin/index.php?p=Stores&action=transfer_undo', ['batch' => $field($r['body'], 'batch')]);
    get_settings(true);
    check($book($h4)['store_id'] === null && (int)$book($h1)['store_id'] === $yen && home_store_id() === $yen, 'son taşıma geri alındı, ilk taşıma ve ana dükkân yerinde');
    // Ana dükkândaki (taşınmış) kitap: "Kendi stoğumuzdan"; sahaf kitabı: "Sahaf tarafından"; ikisinde de teslim süresi
    $slug = fn($id) => db_fetch("SELECT slug FROM books WHERE id = ?", [$id])['slug'];
    $dh = req($v, '/detail.php?slug=' . rawurlencode($slug($h1)))['body'];
    check(str_contains($dh, 'Kendi stoğumuzdan gönderilir') && !str_contains($dh, 'Sahaf tarafından hazırlanıp') && str_contains($dh, '1-3 iş günü içinde kargoda'), 'ana dükkân kitabı: kendi stoğumuzdan, teslim süresi');
    $du = req($v, '/detail.php?slug=' . rawurlencode($slug($u1)))['body'];
    check(str_contains($du, 'Sahaf tarafından hazırlanıp kargolanır') && str_contains($du, '1-3 iş günü içinde kargoda'), 'sahaf kitabı: sahaf tarafından, teslim süresi');
    $mh = req($v, '/magaza.php?s=yenicerikitabevi')['body'];
    check(!preg_match('/<title>[^<]*- Sahaf/u', $mh) && !str_contains($mh, 'İkinci el ve nadir kitaplar') && str_contains($mh, 'Kitapların Efendisi Dükkânı'), 'ana dükkân sayfası sahaf / ikinci el diye tanıtılmıyor');
    $mu = req($v, '/magaza.php?s=umay')['body'];
    check(preg_match('/<title>[^<]*- Sahaf/u', $mu) && str_contains($mu, 'Onaylı Sahaf'), 'sahaf sayfası yine sahaf');

    $home = $house_part(req($v, '/index.php')['body']);
    check($card($home, 'Ev Kitabı Bir') && !$card($home, 'Umay Kitabı'), 'taşımadan sonra ana sayfa aynı kitapları gösteriyor, diğer sahaflar yok');
    $bk = db_fetch("SELECT id, title, price, stock, store_id, category_id, author_id, publisher_id FROM books WHERE id = ?", [$h1]);
    $camp = db_fetch("SELECT * FROM campaigns WHERE scope_type = 'main_store'");
    check(campaign_matches($camp, $bk) && !campaign_matches($camp, db_fetch("SELECT * FROM books WHERE id = ?", [$u1])), '"ana mağaza" kampanyası taşınan kitaplara uygulanmaya devam ediyor');
    $r = req($v, '/category.php?satici=yeniceri');
    check(str_contains($r['body'], 'Ev Kitabı Bir') && !str_contains($r['body'], 'Umay Kitabı'), 'kategori filtresi: "Kitapların Efendisi" taşınan kitapları içeriyor');
    $r = req($v, '/category.php?satici=sahaf');
    check(!str_contains($r['body'], 'Ev Kitabı Bir') && str_contains($r['body'], 'Umay Kitabı'), 'kategori filtresi: "Sahaflar" yalnızca diğer dükkânlar');

    // Dükkân kapatılırsa ana sayfadan da düşer
    db_query("UPDATE stores SET is_active = 0 WHERE id = ?", [$yen]);
    $home = req($v, '/index.php')['body'];
    check(!$card($home, 'Ev Kitabı Bir'), 'pasif ana dükkânın kitapları ana sayfada görünmez');
    db_query("UPDATE stores SET is_active = 1 WHERE id = ?", [$yen]);

    // Geri al
    $r = req($a, '/admin/index.php?p=Stores');
    check(str_contains($r['body'], 'Taşımayı geri al'), 'listede geri alma seçeneği var');
    db_query("UPDATE books SET condition_text = 'Çok İyi' WHERE id = ?", [$h2]); // sahaf bu arada değiştirmiş olsun
    req($a, '/admin/index.php?p=Stores&action=transfer_undo', ['batch' => 'uydurma']);
    check((int)$book($h1)['store_id'] === $yen, 'yanlış toplu işlem kimliğiyle geri alınmadı');
    req($a, '/admin/index.php?p=Stores&action=transfer_undo', ['batch' => $field($r['body'], 'batch')]);
    get_settings(true);
    check($book($h1)['store_id'] === null && $book($h2)['store_id'] === null, 'geri alındı: kitaplar Kitapların Efendisi\'ne döndü');
    check($book($h1)['condition_text'] === null && $book($h2)['condition_text'] === 'Çok İyi', 'yazdığımız "Yeni" silindi, sonradan değişen kondisyon korundu');
    check(db_fetch("SELECT store_id FROM book_questions WHERE id = ?", [$qid])['store_id'] === null, 'soru geri döndü');
    check(home_store_id() === 0, 'ana dükkân kaldırıldı');
    $r = req($a, '/admin/index.php?p=Stores');
    check(!str_contains($r['body'], 'Taşımayı geri al'), 'geri alındıktan sonra seçenek kayboldu');

    // Pasifleri de taşı
    req($a, '/admin/index.php?p=Stores&action=transfer&id=' . $yen, ['confirm' => 'TAŞI', 'include_inactive' => '1']);
    check((int)$book($h3)['store_id'] === $yen && (int)$book($h3)['is_active'] === 0, 'isteğe bağlı: satışta olmayan kitap da taşındı (pasif kaldı)');
} finally {
    proc_terminate($srv);
    if ($fails) echo @file_get_contents($root . '/srv.log');
}
echo $fails ? "\n{$fails} denetim kaldı\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
