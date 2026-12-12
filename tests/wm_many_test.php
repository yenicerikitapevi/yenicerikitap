<?php
/**
 * wm_clean_many (tek Java çalıştırmasıyla çok görsel) testi: sonuçlar tek tek wm_clean ile aynı olmalı.
 * Gerçek temizleyici gerekir: WATERMARK_CLASSPATH (runner + cleaner.jar + slf4j/commons-lang3) ve NK_WM_FIXTURES
 * (WatermarkCliTest'in ürettiği blank.png, marked.png, logo.png, landscape.png klasörü). Yoksa ATLANDI.
 *   php tests/wm_many_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../admin/watermark_lib.php';
$fails = 0;
function check($ok, string $m): void { global $fails; echo ($ok ? 'GEÇTİ ' : 'KALDI ') . $m . "\n"; if (!$ok) $fails++; }
$fx = getenv('NK_WM_FIXTURES');
if (!$fx || !is_file("$fx/marked.png")) { echo "ATLANDI: NK_WM_FIXTURES yok\n"; exit(0); }
$dir = sys_get_temp_dir() . '/wmmany-test-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents("$dir/garbage.png", str_repeat('x', 200));
$im = imagecreatetruecolor(2000, 1100); imagepng($im, "$dir/big.png"); imagedestroy($im);
$im = imagecreatetruecolor(300, 400); imagefill($im, 0, 0, 0x336699); imagewebp($im, "$dir/w.webp"); imagedestroy($im);
$inputs = ["$fx/blank.png", "$fx/marked.png", "$dir/garbage.png", "$fx/logo.png", "$dir/big.png", "$fx/landscape.png", "$dir/w.webp"];
$pairs = [];
foreach ($inputs as $i => $in) $pairs[] = [$in, "$dir/many$i.jpg"];
$t = microtime(true);
$many = wm_clean_many($pairs, 60);
$t_many = microtime(true) - $t;
check(count($many) === count($inputs), 'her görsel için bir sonuç');
$t = microtime(true);
foreach ($inputs as $i => $in) {
    try { $one = ['report' => wm_clean($in, "$dir/one$i.jpg")]; } catch (Throwable $e) { $one = ['error' => $e->getMessage()]; }
    $same = isset($one['error']) ? isset($many[$i]['error'])
        : (($many[$i]['report']['status'] ?? '') === $one['report']['status']
            && ($one['report']['status'] !== 'ready' || md5_file("$dir/one$i.jpg") === md5_file("$dir/many$i.jpg")));
    check($same, basename($in) . ': toplu sonuç tekli ile aynı (' . (isset($one['error']) ? 'hata' : $one['report']['status']) . ')');
}
$t_one = microtime(true) - $t;
check(($many[1]['report']['status'] ?? '') === 'ready' && ($many[0]['report']['status'] ?? '') === 'skipped', 'filigranlı temizlendi, filigransız atlandı');
check(isset($many[2]['error']) && isset($many[4]['error']), 'bozuk ve sınır aşan görsel yalnızca kendi hatasını aldı');
echo sprintf("süre: toplu %.2f sn, tek tek %.2f sn\n", $t_many, $t_one);
putenv('WATERMARK_JAVA=/olmayan/java');
$r = wm_clean_many([["$fx/blank.png", "$dir/x.jpg"]], 10);
check(isset($r[0]['error']), 'temizleyici başlamazsa hata döner, istisna yok');
array_map('unlink', glob("$dir/*")); rmdir($dir);
echo $fails ? "\n{$fails} KALDI\n" : "\nTüm denetimler geçti\n";
exit($fails ? 1 : 0);
