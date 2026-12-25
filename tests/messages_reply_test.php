<?php
/**
 * Mesajlar: iletişim formu mesajına panelden yanıt (e-postayla), toplu silme, sahafa yeni soru bildirimi.
 *   php tests/messages_reply_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/msg-test-' . bin2hex(random_bytes(6));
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
function set_setting($k, $v) {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$k])) db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$v, $k]);
    else db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$k, $v]);
}

// Sahte SMTP sunucusu: gelen iletileri dosyaya yazar
$smtp_port = 25000 + random_int(0, 2000);
file_put_contents($root . '/smtp.php', '<?php
$s = stream_socket_server("tcp://127.0.0.1:' . $smtp_port . '", $e, $es);
while ($c = @stream_socket_accept($s, 120)) {
    fwrite($c, "220 test\r\n"); $data = false; $buf = "";
    while (($l = fgets($c)) !== false) {
        if ($data) { if (rtrim($l, "\r\n") === ".") { file_put_contents("' . $root . '/mails.txt", $buf . "\n=====\n", FILE_APPEND); $data = false; $buf = ""; fwrite($c, "250 ok\r\n"); } else { $buf .= $l; } continue; }
        $cmd = strtoupper(substr($l, 0, 4));
        if ($cmd === "DATA") { $data = true; fwrite($c, "354 go\r\n"); }
        elseif ($cmd === "QUIT") { fwrite($c, "221 bye\r\n"); break; }
        else fwrite($c, "250 ok\r\n");
    }
    fclose($c);
}');
$smtp = proc_open([PHP_BINARY, $root . '/smtp.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sp);

db_query("UPDATE users SET password_hash = ? WHERE id = 1", [password_hash('yonetici-sifre', PASSWORD_DEFAULT)]);
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status, email) VALUES ('Umay Sahaf', 'umay', 'umay', ?, 1, 'approved', 'umay@example.com')", [password_hash('sahaf-sifre', PASSWORD_DEFAULT)]);
$umay = (int)db_last_id();
db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES ('Epostasız Sahaf', 'eps', 'eps', 'x', 1, 'approved')");
$eps = (int)db_last_id();
$cat = (int)db_fetch("SELECT id FROM categories LIMIT 1")['id'];
$mk = function ($title, $store) use ($cat) {
    db_query("INSERT INTO books (title, slug, category_id, price, stock, cover_image, is_active, store_id) VALUES (?, ?, ?, 100, 3, 'x.jpg', 1, ?)", [$title, 'b-' . bin2hex(random_bytes(4)), $cat, $store]);
    return (int)db_last_id();
};
$bu = $mk('Umay Kitabı', $umay);
$be = $mk('Epostasız Kitap', $eps);
db_query("INSERT INTO contact_messages (name, email, subject, message) VALUES ('Adem', 'adem@example.com', 'umay sahaf mesajlarıma bakmıyor', 'merhaba umay sahaf benimle ilgilenmiyor')");
$m1 = (int)db_last_id();
db_query("INSERT INTO contact_messages (name, email, subject, message) VALUES ('Charles', 'spam@example.com', 'READ THE NEWS', 'Earn \$50,000,000 per month https://telegra.ph/x')");
$m2 = (int)db_last_id();
db_query("INSERT INTO contact_messages (name, email, subject, message) VALUES ('Robert', 'spam2@example.com', 'Hallo', 'Hi, მინდოდა ვიცოდე')");
$m3 = (int)db_last_id();
set_setting('smtp_host', '');
get_settings(true);

$port = 18000 + random_int(12501, 14000);
$env = ['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => $root . '/x.db', 'UPLOAD_DIR' => $root . '/up', 'PHP_CLI_SERVER_WORKERS' => '2', 'PATH' => getenv('PATH')];
$srv = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sess', '-d', 'sendmail_path=/bin/false', '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)],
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
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, array_filter($post, fn($v) => $v instanceof CURLFile) ? $post : http_build_query($post)); }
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

$mails = function () use ($root) { return (string)@file_get_contents($root . '/mails.txt'); };

try {
    $a = [];
    req($a, '/admin/login.php', ['email' => 'admin@yeniceri.com', 'password' => 'yonetici-sifre']);
    $r = req($a, '/admin/index.php?p=Messages');
    check(substr_count($r['body'], 'name="action" value="cm_reply"') === 3, 'Her yanıtlanmamış iletişim mesajında yanıt kutusu var');
    check(substr_count($r['body'], 'data-spam="1"') === 2 && strpos($r['body'], 'value="' . $m1 . '" form="cmBulk" data-spam="0"') !== false, 'Bağlantılı / yabancı alfabeli mesajlar "reklam olabilir" işaretli, gerçek mesaj değil');

    // E-posta ayarı yokken: yanıt kaydedilmez, taslak korunur, hata açıklanır
    $r = req($a, '/admin/index.php?p=Messages', ['action' => 'cm_reply', 'message_id' => $m1, 'reply' => 'Merhaba Adem, Umay Sahaf ile görüştük.']);
    check(db_fetch("SELECT replied_at FROM contact_messages WHERE id = ?", [$m1])['replied_at'] === null, 'E-posta gönderilemeyince yanıt "yanıtlandı" sayılmaz');
    $r = req($a, '/admin/index.php?p=Messages');
    check(strpos($r['body'], 'E-posta gönderilemedi') !== false && strpos($r['body'], 'Merhaba Adem, Umay Sahaf ile görüştük.') !== false, 'Hata mesajı görünür ve yazılan yanıt kutuda kalır');

    // SMTP ayarlı: yanıt e-postayla gider
    set_setting('smtp_host', '127.0.0.1'); set_setting('smtp_port', (string)$smtp_port); set_setting('smtp_secure', 'none'); set_setting('smtp_user', ''); set_setting('site_email', 'iletisim@kitaplarinefendisi.com');
    $r = req($a, '/admin/index.php?p=Messages', ['action' => 'cm_reply', 'message_id' => $m1, 'reply' => 'Merhaba Adem, Umay Sahaf ile görüştük.']);
    $row = db_fetch("SELECT * FROM contact_messages WHERE id = ?", [$m1]);
    check($row['replied_at'] !== null && $row['reply'] === 'Merhaba Adem, Umay Sahaf ile görüştük.' && (int)$row['is_read'] === 1, 'Yanıt kaydedildi, mesaj okundu sayıldı');
    $mm = $mails();
    check(strpos($mm, 'RCPT') === false && strpos($mm, 'To: <adem@example.com>') !== false && strpos($mm, base64_encode('Re: umay sahaf mesajlarıma bakmıyor')) !== false, 'Müşteriye "Re: konu" başlıklı e-posta gitti');
    $r = req($a, '/admin/index.php?p=Messages');
    check(strpos($r['body'], 'Yanıtınız</b>') !== false && substr_count($r['body'], 'name="action" value="cm_reply"') === 2, 'Yanıtlanan mesajda yanıt görünür, kutu kalkar');

    // Toplu silme ve hepsini okundu say
    req($a, '/admin/index.php?p=Messages', ['action' => 'cm_bulk', 'op' => 'read_all']);
    check((int)db_fetch("SELECT COUNT(*) AS c FROM contact_messages WHERE is_read = 0")['c'] === 0, 'Hepsini okundu say');
    req($a, '/admin/index.php?p=Messages', ['action' => 'cm_bulk', 'op' => 'delete', 'ids' => [$m2, $m3]]);
    check(array_map('intval', array_column(db_fetch_all("SELECT id FROM contact_messages"), 'id')) === [$m1], 'İşaretli reklam mesajları silindi, diğeri kaldı');

    // Sahafa yeni soru: dükkânın e-postasına bildirim (müşteri e-postası olmadan)
    $c = [];
    $sl = db_fetch("SELECT slug FROM books WHERE id = ?", [$bu])['slug'];
    $r = req($c, '/detail.php?slug=' . rawurlencode($sl));
    preg_match('/name="token" value="([a-f0-9]{32})"/', $r['body'], $tm);
    $before = strlen($mails());
    $r = req($c, '/soru.php', ['token' => $tm[1] ?? '', 'book_id' => $bu, 'name' => 'Veli', 'email' => 'veli@example.com', 'message' => 'Kitabın sayfaları sağlam mı?']);
    $new = substr($mails(), $before);
    check(strpos($r['body'], '"ok":true') !== false && strpos($new, 'To: <umay@example.com>') !== false, 'Sahafa yeni soru e-postası gitti');
    $dec = $new;
    if (preg_match_all('/\r?\n\r?\n([A-Za-z0-9+\/=\r\n]{40,})/', $new, $bm)) foreach ($bm[1] as $chunk) $dec .= base64_decode(preg_replace('/\s+/', '', $chunk));
    $dec = quoted_printable_decode($dec);
    check(strpos($dec, 'veli@example.com') === false && strpos($dec, 'satici/index.php?tab=mesaj') !== false, 'Bildirimde müşterinin e-postası yok, panel bağlantısı var');
    $before = strlen($mails());
    $sl = db_fetch("SELECT slug FROM books WHERE id = ?", [$be])['slug'];
    req($c, '/detail.php?slug=' . rawurlencode($sl));
    $r = req($c, '/soru.php', ['token' => $tm[1] ?? '', 'book_id' => $be, 'name' => 'Veli', 'email' => 'veli@example.com', 'message' => 'Bu kitap hâlâ satışta mı?']);
    check(strpos($r['body'], '"ok":true') !== false && strlen($mails()) === $before, 'E-postası olmayan sahafta soru kaydedilir, e-posta denenmez');

    // Saatte 10'dan fazla soru: sahafa yeni bildirim gitmez (soru yine kaydedilir)
    for ($i = 0; $i < 10; $i++) db_query("INSERT INTO book_questions (store_id, book_id, name, email, message, created_at) VALUES (?, ?, 'X', 'x@example.com', 'çok soru', ?)", [$umay, $bu, date('Y-m-d H:i:s')]);
    $c2 = [];
    $sl = db_fetch("SELECT slug FROM books WHERE id = ?", [$bu])['slug'];
    $r = req($c2, '/detail.php?slug=' . rawurlencode($sl));
    preg_match('/name="token" value="([a-f0-9]{32})"/', $r['body'], $tm2);
    $before = strlen($mails());
    $r = req($c2, '/soru.php', ['token' => $tm2[1] ?? '', 'book_id' => $bu, 'name' => 'Can', 'email' => 'can@example.com', 'message' => 'Kaçıncı baskı acaba?']);
    check(strpos($r['body'], '"ok":true') !== false && strlen($mails()) === $before, 'Saatlik sınır aşılınca sahafa yeni bildirim gitmez');
    db_query("DELETE FROM book_questions WHERE message = 'çok soru' OR name = 'Can'");

    // Sahaf paneli: bekleyen soru uyarısı ve yanıt
    $s = [];
    $r = req($s, '/satici/login.php');
    preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
    req($s, '/satici/login.php', ['csrf' => $m[1] ?? '', 'username' => 'umay', 'password' => 'sahaf-sifre']);
    $r = req($s, '/satici/index.php');
    check(strpos($r['body'], 'müşteri sorusu</b> yanıtınızı bekliyor') !== false, 'Sahaf panelinde bekleyen soru uyarısı');
    $r = req($s, '/satici/index.php?tab=mesaj');
    check(strpos($r['body'], 'umay@example.com</b> adresine de bildirilir') !== false, 'Mesajlar sekmesi bildirim adresini gösteriyor');
    preg_match('/name="qid" value="(\d+)"><input type="hidden" name="token" value="([^"]+)"/', $r['body'], $qm);
    req($s, '/satici/index.php?tab=mesaj', ['action' => 'bq_reply', 'qid' => $qm[1] ?? 0, 'token' => $qm[2] ?? '', 'reply' => 'Evet, sağlam.']);
    check(db_fetch("SELECT reply FROM book_questions WHERE id = ?", [(int)($qm[1] ?? 0)])['reply'] === 'Evet, sağlam.', 'Sahaf soruyu panelden yanıtladı');
    $r = req($s, '/satici/index.php');
    check(strpos($r['body'], 'yanıtınızı bekliyor') === false, 'Yanıtlanınca uyarı kalkar');

    // Sahaf siparişleri: raf kodu / "Raf kodu yok" + NadirKitap bağlantısı, fotoğraf büyütme
    db_query("UPDATE books SET nadirkitap_code = '5254888', shelf_code = NULL WHERE id = ?", [$bu]);
    $b2 = $mk('Raflı Kitap', $umay);
    db_query("UPDATE books SET shelf_code = 'A-12' WHERE id = ?", [$b2]);
    db_query("INSERT INTO orders (order_number, total_amount, shipping_amount, status, payment_method, shipping_address) VALUES ('YNC-T-1', 200, 0, 'Hazırlanıyor', 'Kredi Kartı', 'Adres')");
    $oid = (int)db_last_id();
    foreach ([$bu, $b2] as $bid) db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 100, 100, ?)", [$oid, $bid, $umay]);
    $r = req($s, '/satici/index.php?tab=siparis');
    check(strpos($r['body'], 'Raf: A-12') !== false && strpos($r['body'], 'Raf kodu yok') !== false, 'Sahaf siparişinde raf kodu (ya da "Raf kodu yok") görünüyor');
    // Siparişteki kayıtta raf yok ama aynı NK kodlu (yeniden aktarılmış) kaydında var: o raf gösterilir
    $b3 = $mk('Kopya Kitap', $umay);
    db_query("UPDATE books SET shelf_code = 'x30üst', nadirkitap_code = '5254888', is_active = 0 WHERE id = ?", [$b3]);
    $r = req($s, '/satici/index.php?tab=siparis');
    check(strpos($r['body'], 'Raf: x30üst') !== false && strpos($r['body'], 'Raf kodu yok') === false, 'Raf kodu aynı NK kodlu diğer kayıttan alındı');
    $et = req($s, '/satici/etiket.php?id=' . $oid);
    check(strpos($et['body'], 'x30üst') !== false, 'Kargo etiketinde de raf kodu');
    check(strpos($r['body'], 'banaozel_kitapekle.php?islem=kitapekleme&amp;kid=5254888') !== false, 'NK kodu NadirKitap kaydına bağlantı');
    check(substr_count($r['body'], 'sp-zoom') >= 2 && strpos($r['body'], "closest('img.sp-zoom')") !== false, 'Sipariş fotoğrafları tıklayınca büyüyor');
    $r = req($s, '/satici/index.php?tab=kitap');
    check(strpos($r['body'], 'sp-zoom') !== false, 'Kitap listesinde fotoğraf büyütme');

    // Raf kodu yoksa sahaf siparişin içinden yazar; aynı NK kodlu kendi kopyalarına da yazılır, başka dükkânın kitabına yazamaz
    $b4 = $mk('Rafsız Kitap', $umay);
    $b5 = $mk('Rafsız Kopya', $umay);
    db_query("UPDATE books SET nadirkitap_code = '7770001', shelf_code = NULL WHERE id IN (?, ?)", [$b4, $b5]);
    db_query("INSERT INTO orders (order_number, total_amount, shipping_amount, status, payment_method, shipping_address) VALUES ('YNC-T-2', 100, 0, 'Hazırlanıyor', 'Kredi Kartı', 'Adres')");
    $oid2 = (int)db_last_id();
    db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, store_id) VALUES (?, ?, 1, 100, 100, ?)", [$oid2, $b4, $umay]);
    $r = req($s, '/satici/index.php?tab=siparis');
    preg_match('/name="action" value="shelf">\s*<input type="hidden" name="token" value="([^"]+)"/', $r['body'], $st);
    check(!empty($st[1]) && strpos($r['body'], 'placeholder="Raf kodu yaz"') !== false && strpos($r['body'], 'id="so' . $oid2 . '"') !== false, 'Siparişte raf kodu yazma kutusu');
    req($s, '/satici/index.php', ['action' => 'shelf', 'token' => 'yanlis', 'book_id' => $b4, 'shelf' => 'Z-1', 'back' => 'tab=siparis', 'anchor' => 'so' . $oid2]);
    check(db_fetch("SELECT shelf_code FROM books WHERE id = ?", [$b4])['shelf_code'] === null, 'Geçersiz anahtarla raf kodu yazılmadı');
    $r = req($s, '/satici/index.php', ['action' => 'shelf', 'token' => $st[1] ?? '', 'book_id' => $b4, 'shelf' => '<b>B-7</b>', 'back' => 'tab=siparis', 'anchor' => 'so' . $oid2]);
    check(db_fetch("SELECT shelf_code FROM books WHERE id = ?", [$b4])['shelf_code'] === 'B-7' && db_fetch("SELECT shelf_code FROM books WHERE id = ?", [$b5])['shelf_code'] === 'B-7', 'Raf kodu kitaba ve aynı NK kodlu kopyasına yazıldı');
    check(strpos((string)$r['loc'], 'index.php?tab=siparis#so' . $oid2) !== false, 'Kayıttan sonra aynı siparişe dönülüyor');
    $et2 = req($s, '/satici/etiket.php?id=' . $oid2);
    check(strpos($et2['body'], 'B-7') !== false, 'Yazılan raf kodu etikette');
    db_query("INSERT INTO stores (name, slug, username, password_hash, is_active, approval_status) VALUES ('Başka', 'baska-raf', 'baska-raf', 'x', 1, 'approved')");
    $other = (int)db_last_id();
    $b6 = $mk('Başkasının Kitabı', $other);
    req($s, '/satici/index.php', ['action' => 'shelf', 'token' => $st[1] ?? '', 'book_id' => $b6, 'shelf' => 'H-1']);
    check(trim((string)db_fetch("SELECT shelf_code FROM books WHERE id = ?", [$b6])['shelf_code']) === '', 'Başka dükkânın kitabına raf kodu yazılamaz');
    $r = req($s, '/satici/index.php?durum=rafsiz');
    check(strpos($r['body'], 'raf kodu sitede kayıtlı değil') !== false && strpos($r['body'], 'Rafsız Kitap') === false && strpos($r['body'], 'Satışta, raf kodu olmayanlar') !== false, 'Kitaplarım: rafsız kitap uyarısı ve süzgeci');

    // Dükkân logosu: sahaf yükler, vitrinde ve sahaflar listesinde görünür, kaldırır
    $r = req($s, '/satici/index.php');
    preg_match('/name="action" value="logo">\s*<input type="hidden" name="token" value="([^"]+)"/', $r['body'], $lt);
    check(!empty($lt[1]) && strpos($r['body'], 'Dükkân Logosu') !== false, 'Panelde logo yükleme bölümü');
    $png = $root . '/logo.png';
    $im = imagecreatetruecolor(120, 120); imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30)); imagepng($im, $png);
    $txt = $root . '/logo.txt'; file_put_contents($txt, 'resim değil');
    req($s, '/satici/index.php', ['action' => 'logo', 'token' => $lt[1] ?? '', 'logo' => new CURLFile($txt, 'image/png', 'x.png')]);
    check(trim((string)db_fetch("SELECT logo FROM stores WHERE id = ?", [$umay])['logo']) === '', 'Resim olmayan dosya logo olarak kaydedilmedi');
    req($s, '/satici/index.php', ['action' => 'logo', 'token' => 'yanlis', 'logo' => new CURLFile($png, 'image/png', 'logo.png')]);
    check(trim((string)db_fetch("SELECT logo FROM stores WHERE id = ?", [$umay])['logo']) === '', 'Geçersiz anahtarla logo yüklenmedi');
    req($s, '/satici/index.php', ['action' => 'logo', 'token' => $lt[1] ?? '', 'logo' => new CURLFile($png, 'image/png', 'logo.png')]);
    $lg1 = (string)db_fetch("SELECT logo FROM stores WHERE id = ?", [$umay])['logo'];
    check(preg_match('/^logo_' . $umay . '_.*\.png$/', $lg1) && is_file($root . '/up/' . $lg1), 'Logo yüklendi');
    $g = [];
    $r = req($g, '/magaza.php?s=umay');
    check(strpos($r['body'], 'cover.php?f=' . rawurlencode($lg1)) !== false && strpos($r['body'], 'Umay Sahaf logosu') !== false, 'Vitrin sayfasında logo');
    $r = req($g, '/magaza.php');
    check(strpos($r['body'], 'cover.php?f=' . rawurlencode($lg1)) !== false, 'Sahaflar listesinde logo');
    req($s, '/satici/index.php', ['action' => 'logo', 'token' => $lt[1] ?? '', 'logo' => new CURLFile($png, 'image/png', 'logo2.png')]);
    $lg2 = (string)db_fetch("SELECT logo FROM stores WHERE id = ?", [$umay])['logo'];
    clearstatcache();
    check($lg2 !== $lg1 && is_file($root . '/up/' . $lg2) && !is_file($root . '/up/' . $lg1), 'Logo değiştirilince eski dosya silindi');
    req($s, '/satici/index.php', ['action' => 'logo_delete', 'token' => $lt[1] ?? '']);
    clearstatcache();
    check(trim((string)db_fetch("SELECT logo FROM stores WHERE id = ?", [$umay])['logo']) === '' && !is_file($root . '/up/' . $lg2), 'Logo kaldırıldı');
    $r = req($g, '/magaza.php?s=umay');
    check(strpos($r['body'], 'logosu') === false && strpos($r['body'], 'bi-shop') !== false, 'Logo yoksa dükkân simgesi');

    // Dükkân bilgileri: sahaf kendisi düzenler; geçersiz e-posta reddedilir; ad/IBAN değişmez
    $r = req($s, '/satici/index.php');
    check(strpos($r['body'], 'Dükkân bilgilerini düzenle') !== false && strpos($r['body'], 'name="action" value="profile"') !== false, 'Panelde dükkân bilgileri formu');
    $pf = ['action' => 'profile', 'token' => $lt[1] ?? '', 'description' => '<b>1985</b>ten beri nadir kitap', 'profile_text' => "📚 Hoş geldiniz!\n\n✅ Neden biz?\n• Özenli paketleme", 'city' => 'Ankara', 'phone' => '0312 000 00 00', 'address' => 'Kızılay', 'contact_name' => 'Umay', 'email' => 'yeni@example.com', 'name' => 'Başka Ad', 'iban' => 'TR00'];
    req($s, '/satici/index.php', ['email' => 'gecersiz'] + $pf);
    check(db_fetch("SELECT email FROM stores WHERE id = ?", [$umay])['email'] === 'umay@example.com', 'Geçersiz e-postada bilgiler kaydedilmedi');
    req($s, '/satici/index.php', ['token' => 'yanlis'] + $pf);
    check(trim((string)db_fetch("SELECT description FROM stores WHERE id = ?", [$umay])['description']) === '', 'Geçersiz anahtarla bilgiler kaydedilmedi');
    req($s, '/satici/index.php', $pf);
    $st = db_fetch("SELECT * FROM stores WHERE id = ?", [$umay]);
    check($st['description'] === '1985ten beri nadir kitap' && $st['city'] === 'Ankara' && $st['phone'] === '0312 000 00 00' && $st['email'] === 'yeni@example.com' && $st['address'] === 'Kızılay' && $st['name'] === 'Umay Sahaf', 'Dükkân bilgileri kaydedildi (etiketler temizlendi, ad değişmedi)');
    $r = req($g, '/magaza.php?s=umay');
    check(strpos($r['body'], '1985ten beri nadir kitap') !== false, 'Açıklama vitrin sayfasında');
    check($st['profile_text'] === "📚 Hoş geldiniz!\n\n✅ Neden biz?\n• Özenli paketleme" && strpos($r['body'], 'Satıcı Profili') !== false && strpos($r['body'], "📚 Hoş geldiniz!\n\n✅ Neden biz?") !== false, 'Satıcı profili (satırlar ve emoji) vitrinde');
} finally {
    proc_terminate($srv);
    proc_terminate($smtp);
    if ($fails) echo @file_get_contents($root . '/srv.log');
    exec('rm -rf ' . escapeshellarg($root));
}
echo $fails ? "\n{$fails} KONTROL KALDI\n" : "\nHEPSİ GEÇTİ\n";
exit($fails ? 1 : 0);
