<?php
/**
 * _nk_save.php CLI testi: kayıt yolu (nk_save_items) ve sunucuda fotoğraf indirme/temizleme yardımcıları.
 * Geçici SQLite veritabanı ve yükleme klasörü kullanır; canlı veriye dokunmaz. Yalnızca sentetik veri.
 *
 *   php tests/nk_save_test.php
 * Gerçek temizleyiciyle (Dockerfile'ın ilk aşamasındaki cleaner.jar + runner.jar, SLF4J, Commons Lang):
 *   WATERMARK_CLASSPATH='/opt/watermark/*:/usr/share/java/*' php tests/nk_save_test.php
 * Filigranlı sentetik örnekle 'ready' yolu (tests/WatermarkCliTest.java'nın ürettiği marked.png / logo.png):
 *   NK_WM_MARKED=/tmp/wm-fixtures/marked.png WATERMARK_CLASSPATH=... php tests/nk_save_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/nk-save-test-' . bin2hex(random_bytes(6));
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
function synth_png(int $w, int $h, int $color): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, $color);
    ob_start(); imagepng($im); $b = ob_get_clean();
    imagedestroy($im);
    return $b;
}
function tmp_count(): int {
    return count(glob(rtrim(sys_get_temp_dir(), '/') . '/nkclean-*') ?: []);
}

try {
    // --- Mağazalar (sentetik) ---
    $h = password_hash('Deneme123', PASSWORD_DEFAULT);
    db_query("INSERT INTO stores (name, slug, username, password_hash, nadirkitap_code, is_active) VALUES ('Test Sahaf A', 'test-sahaf-a', 'testa', ?, '900001', 1)", [$h]);
    $sa = (int)db_last_id();
    db_query("INSERT INTO stores (name, slug, username, password_hash, nadirkitap_code, is_active) VALUES ('Test Sahaf B', 'test-sahaf-b', 'testb', ?, '900002', 1)", [$h]);
    $sb = (int)db_last_id();

    $meta = function (string $code, string $name, array $extra = []) {
        return array_merge([
            'sourceProductCode' => $code, 'name' => $name, 'author' => 'Deneme Yazar', 'publisher' => 'Deneme Yayınevi',
            'price' => '1.250,50 TL', 'stockCount' => '3', 'pageCount' => '120', 'year' => '1980', 'isbn' => '',
            'sellerShelfCode' => 'T-1', 'condition' => 'İyi', 'cover' => 'Karton', 'language' => 'Türkçe',
            'description' => '<p>Deneme &amp; açıklama</p>', 'category1' => 'Edebiyat', 'category2' => 'Deneme Roman',
            'sourceUrl' => 'https://www.nadirkitap.com/deneme-kitap' . $code . '.html',
        ], $extra);
    };
    $png = synth_png(60, 80, 0x336699);

    // --- nk_save_items ---
    $r = nk_save_items($sa, [
        ['meta' => $meta('T100', 'Deneme Kitap Bir', ['isbn' => '978-0-00-000000-2']), 'images' => [['base64' => base64_encode($png), 'extension' => 'png']]],
        ['meta' => $meta('T101', 'Deneme Kitap İki', ['isbn' => '9780000000002'])], // ISBN çakışması
        ['meta' => $meta('T102', '')], // adsız: atlanır
        ['meta' => 'bozuk'],
    ]);
    check($r['saved'] === 2 && $r['codes'] === ['T100', 'T101'] && count($r['book_ids']) === 2, 'nk_save_items: 2 kitap kaydedildi, kodlar döndü');
    $b1 = db_fetch("SELECT * FROM books WHERE nadirkitap_code = 'T100'");
    $b2 = db_fetch("SELECT * FROM books WHERE nadirkitap_code = 'T101'");
    check((int)$b1['store_id'] === $sa && abs((float)$b1['price'] - 1250.5) < 0.001 && (int)$b1['stock'] === 3, 'fiyat/stok/mağaza doğru');
    check(strpos((string)$b1['cover_image'], 'nk_' . $sa . '_T100_1_') === 0 && is_file(UPLOAD_DIR . '/' . $b1['cover_image']), 'base64 görsel diske yazıldı');
    check($b1['isbn'] === '9780000000002' && $b2['isbn'] === null && strpos((string)$b2['summary'], 'ISBN: 9780000000002') !== false, 'ISBN çakışmasında ISBN açıklamaya taşındı');
    check(trim((string)$b1['summary']) === 'Deneme & açıklama', 'açıklama HTML temizlendi');

    // Aynı kitabı güncelleme (aynı id)
    $r = nk_save_items($sa, [['meta' => $meta('T100', 'Deneme Kitap Bir (güncel)', ['price' => '99 TL', 'stockCount' => '0'])]]);
    $b1u = db_fetch("SELECT * FROM books WHERE nadirkitap_code = 'T100' AND store_id = ?", [$sa]);
    check($r['saved'] === 1 && (int)$b1u['id'] === (int)$b1['id'] && $b1u['title'] === 'Deneme Kitap Bir (güncel)' && (float)$b1u['price'] === 99.0 && (int)$b1u['stock'] === 1, 'mevcut kitap güncellendi (stok en az 1)');
    check($b1u['cover_image'] === $b1['cover_image'], 'görsel gelmeyince mevcut görsel korunur');

    // Başka mağaza aynı kodla: kitap devralınmaz, yeni kayıt açılır
    nk_save_items($sb, [['meta' => $meta('T100', 'B mağazasının kitabı')]]);
    $cnt = db_fetch("SELECT COUNT(*) AS c FROM books WHERE nadirkitap_code = 'T100'")['c'];
    $a_title = db_fetch("SELECT title FROM books WHERE id = ?", [$b1['id']])['title'];
    check((int)$cnt === 2 && $a_title === 'Deneme Kitap Bir (güncel)', 'başka mağazanın kitabı devralınmaz');

    // DB hatası: istisna fırlatılır, işlem geri alınır
    $pdo->exec("CREATE TRIGGER nk_test_patla BEFORE INSERT ON books WHEN NEW.title = 'PATLA' BEGIN SELECT RAISE(ABORT, 'deneme'); END");
    $threw = false;
    try {
        nk_save_items($sa, [['meta' => $meta('T200', 'Geri alınacak')], ['meta' => $meta('T201', 'PATLA')]]);
    } catch (Throwable $e) {
        $threw = true;
    }
    $pdo->exec("DROP TRIGGER nk_test_patla");
    check($threw && !db_fetch("SELECT id FROM books WHERE nadirkitap_code = 'T200'") && !$pdo->inTransaction(), 'DB hatasında istisna + geri alma');

    // --- nk_photo_fetch: adres denetimi (ağa çıkmadan reddedilmeli) ---
    $bad = [
        'http://static.nadirkitap.com/a.jpg', 'https://evil.example/a.jpg', 'https://nadirkitap.com.evil.example/a.jpg',
        'https://xnadirkitap.com/a.jpg', 'https://user@static.nadirkitap.com/a.jpg', 'https://user:pw@static.nadirkitap.com/a.jpg',
        'https://static.nadirkitap.com:8443/a.jpg', 'ftp://static.nadirkitap.com/a.jpg', 'file:///etc/passwd', '', 'javascript:alert(1)',
        'https://static.nadirkitap.com.:443/a.jpg', 'https://127.0.0.1/a.jpg', 'https://sub_x.nadirkitap.com/a.jpg',
    ];
    $all = true;
    foreach ($bad as $u) {
        $err = null;
        $t0 = microtime(true);
        if (nk_photo_fetch($u, $err) !== null || $err !== 'geçersiz fotoğraf adresi' || microtime(true) - $t0 > 0.5) { $all = false; echo "  reddedilmedi: $u ($err)\n"; }
    }
    check($all, 'nk_photo_fetch: izinsiz adresler ağa çıkmadan reddedilir');
    $err = null;
    $res = nk_photo_fetch('https://static.nadirkitap.com/fotograf/deneme-yok.jpg', $err);
    check($res === null ? is_string($err) && $err !== '' : getimagesizefromstring($res) !== false, 'nk_photo_fetch: izinli adres istisnasız döner (' . ($res === null ? $err : strlen($res) . ' bayt') . ')');

    // --- nk_photo_clean ---
    $before = tmp_count();
    $err = null;
    check(nk_photo_clean('görsel değil', $err) === null && $err !== null, 'nk_photo_clean: görsel olmayan veri reddedilir');
    $big = synth_png(2000, 1100, 0x808080); // 2,2 milyon piksel: wm_clean sınırı
    $err = null;
    check(nk_photo_clean($big, $err) === null && strpos((string)$err, 'filigran temizlenemedi') === 0, 'nk_photo_clean: sınır aşan görsel hata verir (' . $err . ')');
    $oldJava = getenv('WATERMARK_JAVA');
    putenv('WATERMARK_JAVA=/olmayan/java');
    $err = null;
    check(nk_photo_clean($png, $err) === null && $err !== null, 'nk_photo_clean: temizleyici çalışmazsa null (' . $err . ')');
    $oldJava === false ? putenv('WATERMARK_JAVA') : putenv('WATERMARK_JAVA=' . $oldJava);

    // Gerçek temizleyici: filigransız görsel 'skipped' → orijinal bayt
    $blank = synth_png(500, 667, 0x808080);
    $err = null; $report = null;
    $out = nk_photo_clean($blank, $err, $report);
    $java_ok = $out !== null;
    if ($java_ok) {
        check(($report['status'] ?? '') === 'skipped' && $out === $blank, "nk_photo_clean: filigransız görselde 'skipped' ve orijinal baytlar");
    } else {
        echo "ATLANDI gerçek temizleyici yok ({$err}); WATERMARK_CLASSPATH verin\n";
    }
    $marked = getenv('NK_WM_MARKED');
    if ($java_ok && $marked && is_file($marked)) {
        $src = file_get_contents($marked);
        $err = null; $report = null;
        $out = nk_photo_clean($src, $err, $report);
        $si = getimagesizefromstring($src);
        $oi = $out !== null ? getimagesizefromstring($out) : false;
        check(($report['status'] ?? '') === 'ready' && $oi && $oi[2] === IMAGETYPE_JPEG && $oi[0] === $si[0] && $oi[1] === $si[1] && $out !== $src, "nk_photo_clean: filigranlı görselde 'ready' ve aynı boyutta temiz JPEG");
    }
    check(tmp_count() === $before, 'nk_photo_clean: geçici klasörler silindi');

    // --- nk_photos_to_images ---
    $stats = [];
    $imgs = nk_photos_to_images(array_fill(0, 3, 'https://evil.example/a.jpg') + [3 => 'http://a', 4 => 'ftp://b', 5 => 'x', 6 => 'y', 7 => 'z'], microtime(true) + 30, $stats);
    check($imgs === [] && $stats['failed'] === 5 && $stats['fetched'] === 0 && count($stats['errors']) === 5, 'nk_photos_to_images: en çok 5 adres (tekrarlar tek sayılır), hatalılar atlanır');
    $stats = [];
    $imgs = nk_photos_to_images(['https://static.nadirkitap.com/a.jpg', 'https://static.nadirkitap.com/b.jpg'], microtime(true) - 1, $stats);
    check($imgs === [] && $stats['failed'] === 2 && strpos($stats['errors'][0], 'Süre doldu') === 0, 'nk_photos_to_images: süre dolunca denenmez');
    check(isset($stats['cleaned'], $stats['skipped'], $stats['fetched']), 'nk_photos_to_images: istatistik anahtarları');

    // Temizlenmiş fotoğraf images biçimiyle kaydedilir
    if ($java_ok) {
        $clean = nk_photo_clean($blank);
        $r = nk_save_items($sa, [['meta' => $meta('T300', 'Fotoğraflı yer imi kitabı'), 'images' => [['base64' => base64_encode($clean), 'extension' => 'png']]]]);
        $b = db_fetch("SELECT cover_image FROM books WHERE nadirkitap_code = 'T300'");
        check($r['saved'] === 1 && is_file(UPLOAD_DIR . '/' . $b['cover_image']), 'temizlenen fotoğraf nk_save_items ile kaydedildi');
    }
} catch (Throwable $e) {
    $fails++;
    echo 'KALDI beklenmeyen istisna: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
} finally {
    $pdo = null;
    foreach (glob($root . '/up/*') ?: [] as $f) @unlink($f);
    @rmdir($root . '/up');
    foreach (glob($root . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
    foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) { foreach (glob($d . '/*') ?: [] as $f) @unlink($f); @rmdir($d); }
    @rmdir($root);
}
echo $fails ? "\n{$fails} test KALDI\n" : "\nTüm testler geçti\n";
exit($fails ? 1 : 0);
