<?php
/**
 * Yer imi (bookmarklet) DENEMESİ sayfası: sahaf deneme düğmesini yer imi çubuğuna ekler,
 * NadirKitap'ta kendi mağaza sayfasındayken tıklar; düğme dört şeyi dener ve sonucu ekranda gösterir:
 *  A) NadirKitap sayfasını sahafın oturumuyla okuma, B) bu siteye doğrudan gönderim (nk/ping.php, CORS),
 *  C) bu siteden betik yükleme (nk/test.js), D) yedek yol: yeni pencere + postMessage (nk/pencere.php),
 *  E) bir NadirKitap fotoğrafını yer imiyle indirme, F) aynı fotoğrafı sunucumuzla indirme (nk/ping.php).
 * Hiçbir kitap bilgisi gönderilmez, hiçbir şey kaydedilmez (yalnızca fotoğrafın adresi denemeye gider).
 */
require_once __DIR__ . '/../config.php';

$base = rtrim(SITE_URL, '/');
$src = (string)file_get_contents(__DIR__ . '/deneme-yerimi.js');
$src = preg_replace('#/\*.*?\*/#s', '', $src);
$src = preg_replace('/\s*\n\s*/', ' ', trim($src));
$src = str_replace('__BASE__', $base, $src);
$bookmarklet = 'javascript:' . rawurlencode($src);
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Aktarım Denemesi · Kitapların Efendisi</title>
<style>
  :root{--bg:#f5f6f8;--card:#fff;--ink:#1d2433;--muted:#5a6270;--line:#e3e6eb;--red:#c8102e;--navy:#1f2a44}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif}
  main{max-width:760px;margin:0 auto;padding:28px 16px 48px}
  h1{font-size:24px;margin:0 0 6px;color:var(--navy)}
  .lead{color:var(--muted);margin:0 0 22px}
  .card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:20px;margin-bottom:16px}
  h2{font-size:18px;margin:0 0 10px}
  ol{margin:0;padding-left:22px} li{margin:6px 0}
  .bm{display:inline-block;padding:10px 18px;border-radius:8px;background:var(--red);color:#fff;font-weight:700;text-decoration:none;cursor:grab;border:2px dashed rgba(255,255,255,.6)}
  .row{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0}
  textarea{width:100%;height:90px;font:12px/1.4 ui-monospace,Consolas,monospace;border:1px solid var(--line);border-radius:8px;padding:8px;resize:vertical}
  button{font:inherit;padding:8px 16px;border-radius:8px;border:1px solid var(--navy);background:var(--navy);color:#fff;cursor:pointer}
  .ok{color:#137333;font-weight:600}
  .note{font-size:14px;color:var(--muted)}
  code{background:#eef0f3;padding:1px 5px;border-radius:4px}
</style>
    <link rel="icon" href="/favicon.ico?v=3" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=3"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=3">
</head>
<body>
<main>
  <h1>NadirKitap yer imi denemesi</h1>
  <p class="lead">Kurulumsuz aktarım (yer imi düğmesi) NadirKitap'ta çalışır mı, bunu bir kerelik deniyoruz. Deneme hiçbir kitap bilgisi göndermez ya da değiştirmez, hiçbir şey kaydetmez; şifrenizi görmez. Yalnızca fotoğraf indirme denemesi için kitaplarınızdan birinin fotoğraf adresi kullanılır.</p>
  <p class="lead"><b>Düğmeyi daha önce eklediyseniz:</b> eskisini silip aşağıdaki yeni düğmeyi yeniden ekleyin (yeni sürümde fotoğraf denemesi de var).</p>

  <div class="card">
    <h2>1. Deneme düğmesini yer imi çubuğuna ekleyin</h2>
    <p>Yer imi çubuğu görünmüyorsa <code>Ctrl + Shift + B</code> ile açın.</p>
    <p><b>Kolay yol:</b> aşağıdaki kırmızı düğmeyi farenizle tutup yer imi çubuğuna sürükleyin.</p>
    <div class="row"><a class="bm" href="<?= e($bookmarklet) ?>" onclick="alert('Bu düğmeye burada tıklamayın: tutup yer imi çubuğuna sürükleyin, sonra NadirKitap sayfasındayken oradan tıklayın.');return false;">📚 NK Deneme</a></div>
    <p><b>Sürükleme olmazsa:</b></p>
    <ol>
      <li>Aşağıdaki <b>Kodu kopyala</b> düğmesine basın.</li>
      <li>Yer imi çubuğuna sağ tıklayın → <b>Sayfa ekle…</b> (Edge'de <b>Sık kullanılanı ekle</b>) seçin.</li>
      <li>Ad: <code>NK Deneme</code>, Adres (URL) kutusuna kopyaladığınız kodu yapıştırıp kaydedin.</li>
    </ol>
    <textarea id="kod" readonly><?= e($bookmarklet) ?></textarea>
    <div class="row"><button type="button" id="kopyala">Kodu kopyala</button><span id="kopyalandi" class="ok"></span></div>
  </div>

  <div class="card">
    <h2>2. NadirKitap'ta deneyin</h2>
    <ol>
      <li>NadirKitap'a giriş yapın ve <b>kendi mağaza sayfanızı</b> açın.</li>
      <li>Yer imi çubuğundaki <b>📚 NK Deneme</b>'ye tıklayın.</li>
      <li>Küçük bir pencere açılıp kendiliğinden kapanabilir; tarayıcı "açılır pencere engellendi" derse <b>izin verin</b> ve düğmeye bir kez daha tıklayın.</li>
      <li>Sağ üstte çıkan kutuda altı satır ve bir <b>Sonuç kodu</b> (ör. <code>A1 B1 C1 D1 E0 F1</code>) görünecek. <b>Bu kutunun ekran görüntüsünü gönderin.</b></li>
    </ol>
    <p class="note">Denemeyi Chrome'da yapın; mümkünse Edge'de de bir kez deneyin. Deneme bitince yer imini silebilirsiniz.</p>
  </div>
</main>
<script>
document.getElementById('kopyala').addEventListener('click', function () {
  var t = document.getElementById('kod'), m = document.getElementById('kopyalandi');
  function ok() { m.textContent = 'Kopyalandı'; setTimeout(function () { m.textContent = ''; }, 2500); }
  if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t.value).then(ok, function () { t.select(); document.execCommand('copy'); ok(); }); }
  else { t.select(); document.execCommand('copy'); ok(); }
});
</script>
</body>
</html>
