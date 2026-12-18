<?php
/**
 * Yer imi DENEMESİ, yedek yol: NadirKitap sayfası bu pencereyi window.open ile açar; veri postMessage ile gelir.
 * Yalnızca nadirkitap.com kökeninden gelen "nk-deneme" mesajını kabul eder, yanıt verir ve birkaç saniye sonra kapanır.
 * Hiçbir şey kaydetmez.
 */
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Kitapların Efendisi · Aktarım denemesi</title>
<style>
  body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;margin:0;padding:24px;background:#f5f6f8;color:#1d2433}
  .k{max-width:420px;margin:0 auto;background:#fff;border-radius:10px;padding:20px;box-shadow:0 2px 10px rgba(0,0,0,.08)}
  h1{font-size:17px;margin:0 0 10px}
  #d{font-size:15px}
</style>
    <link rel="icon" href="/favicon.ico?v=3" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=3"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=3">
</head>
<body>
<div class="k">
  <h1>Kitapların Efendisi · aktarım denemesi</h1>
  <div id="d">NadirKitap sayfasından mesaj bekleniyor…</div>
</div>
<script>
(function () {
  var ALLOWED = ['https://www.nadirkitap.com', 'https://nadirkitap.com'];
  var d = document.getElementById('d');
  var got = false;
  window.addEventListener('message', function (ev) {
    if (ALLOWED.indexOf(ev.origin) === -1) return;
    var m = ev.data;
    if (!m || m.type !== 'nk-deneme') return;
    got = true;
    d.textContent = '✅ Mesaj alındı. Bu pencere birazdan kendiliğinden kapanacak.';
    try { ev.source.postMessage({ type: 'nk-deneme-yanit', ok: true }, ev.origin); } catch (e) {}
    setTimeout(function () { window.close(); }, 2500);
  });
  // Açan sayfaya hazır olduğumuzu bildir (yalnızca NadirKitap kökenlerine)
  if (window.opener) {
    ALLOWED.forEach(function (o) {
      try { window.opener.postMessage({ type: 'nk-deneme-hazir' }, o); } catch (e) {}
    });
  } else {
    d.textContent = 'Bu sayfa yalnızca NadirKitap üzerindeki deneme düğmesiyle açıldığında çalışır.';
  }
  setTimeout(function () { if (!got && window.opener) d.textContent = '⚠️ 15 saniyede mesaj gelmedi.'; }, 15000);
})();
</script>
</body>
</html>
