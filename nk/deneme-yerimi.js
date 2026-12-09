(function () {
  var B = '__BASE__';
  if (!/(^|\.)nadirkitap\.com$/.test(location.hostname)) { alert('Bu deneme düğmesi yalnızca NadirKitap sayfasındayken çalışır.'); return; }
  var w = null;
  try { w = window.open(B + '/nk/pencere.php', 'nkdeneme', 'width=480,height=280'); } catch (e) { w = null; }
  var old = document.getElementById('nkd-kutu'); if (old) old.remove();
  var box = document.createElement('div');
  box.id = 'nkd-kutu';
  box.style.cssText = 'position:fixed;z-index:2147483647;top:16px;right:16px;width:360px;background:#fff;color:#1d2433;border:2px solid #c8102e;border-radius:10px;padding:14px 16px;font:14px/1.55 system-ui,-apple-system,Segoe UI,sans-serif;box-shadow:0 6px 24px rgba(0,0,0,.25);text-align:left';
  var h = document.createElement('div'); h.style.cssText = 'font-weight:700;font-size:15px;margin-bottom:6px'; h.textContent = 'Kitapların Efendisi aktarım denemesi'; box.appendChild(h);
  var list = document.createElement('div'); box.appendChild(list);
  var sum = document.createElement('div'); sum.style.cssText = 'margin-top:8px;font-weight:700'; box.appendChild(sum);
  var note = document.createElement('div'); note.style.cssText = 'margin-top:6px;font-size:12px;color:#5a6270'; note.textContent = 'Bu ekranın görüntüsünü alıp gönderin. Hiçbir kitap bilgisi okunmadı, hiçbir şey değiştirilmedi.'; box.appendChild(note);
  var x = document.createElement('button'); x.type = 'button'; x.textContent = 'Kapat'; x.style.cssText = 'margin-top:8px;padding:4px 12px;border:1px solid #ccc;border-radius:6px;background:#f3f4f6;cursor:pointer;font:inherit'; x.onclick = function () { box.remove(); }; box.appendChild(x);
  (document.body || document.documentElement).appendChild(box);
  var codes = {};
  function row(key, label) {
    var r = document.createElement('div'); r.textContent = '⏳ ' + label; list.appendChild(r);
    return function (ok, msg) { codes[key] = ok ? 1 : 0; r.textContent = (ok ? '✅ ' : '❌ ') + label + (msg ? ' — ' + msg : ''); done(); };
  }
  var total = 6;
  function done() {
    var n = Object.keys(codes).length; if (n < total) return;
    sum.textContent = 'Sonuç kodu: A' + codes.a + ' B' + codes.b + ' C' + codes.c + ' D' + codes.d + ' E' + codes.e + ' F' + codes.f;
  }
  function timeout(ms, f) { var t = setTimeout(function () { f(false, 'zaman aşımı'); }, ms); return function () { clearTimeout(t); }; }

  /* A: NadirKitap sayfasını sahafın kendi oturumuyla okuyabiliyor muyuz? */
  var a = row('a', 'NadirKitap sayfasını okuma');
  try {
    fetch(location.href, { credentials: 'include' }).then(function (r) {
      return r.text().then(function (t) { a(r.ok && t.length > 500, 'HTTP ' + r.status + ', ' + Math.round(t.length / 1024) + ' KB'); });
    }).catch(function (e) { a(false, String(e && e.message || e)); });
  } catch (e) { a(false, String(e && e.message || e)); }

  /* B: Kitapların Efendisi'ne doğrudan gönderim (CORS + CSP connect-src) */
  var b = row('b', 'Kitapların Efendisi\'ne doğrudan gönderim');
  try {
    fetch(B + '/nk/ping.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ test: 'nk-deneme' }) })
      .then(function (r) { return r.json(); })
      .then(function (j) { b(!!(j && j.ok), j && j.ok ? 'çalışıyor' : 'beklenmeyen yanıt'); })
      .catch(function (e) { b(false, 'engellendi (' + String(e && e.message || e) + ')'); });
  } catch (e) { b(false, String(e && e.message || e)); }

  /* C: Kitapların Efendisi'nden betik yükleme (CSP script-src) */
  var c = row('c', 'Kitapların Efendisi\'nden betik yükleme');
  try {
    window.__nkDenemeBetik = 0;
    var cStop = timeout(8000, c);
    var s = document.createElement('script');
    s.src = B + '/nk/test.js?t=' + Date.now();
    s.onload = function () { cStop(); c(window.__nkDenemeBetik === 1, window.__nkDenemeBetik === 1 ? 'çalışıyor' : 'yüklendi ama çalışmadı'); };
    s.onerror = function () { cStop(); c(false, 'engellendi'); };
    (document.head || document.documentElement).appendChild(s);
  } catch (e) { c(false, String(e && e.message || e)); }

  /* D: Yedek yol — yeni pencere + postMessage */
  var d = row('d', 'Yedek yol (yeni pencere)');
  if (!w) { d(false, 'açılır pencere engellendi'); }
  else {
    var dStop = timeout(15000, d);
    var onMsg = function (ev) {
      if (ev.origin !== B || !ev.data) return;
      if (ev.data.type === 'nk-deneme-hazir') { try { w.postMessage({ type: 'nk-deneme' }, B); } catch (e) {} }
      if (ev.data.type === 'nk-deneme-yanit') { dStop(); window.removeEventListener('message', onMsg); d(true, 'çalışıyor'); }
    };
    window.addEventListener('message', onMsg);
  }

  /* E ve F: NadirKitap fotoğrafı. Önce bu sayfada, yoksa Kitaplarım sayfasında bir kitap fotoğrafı adresi bulunur. */
  var e = row('e', 'Fotoğrafı yer imiyle indirme');
  var f = row('f', 'Fotoğrafı sunucumuzla indirme');
  function isPhoto(u) { return /\/fotograf\/|Kitap[-_A-Za-z]*_?\d{8,}[^\/]*\.(jpe?g|png|webp)/i.test(u || ''); }
  function findPhoto() {
    var imgs = document.images;
    for (var i = 0; i < imgs.length; i++) { var u = imgs[i].currentSrc || imgs[i].src; if (isPhoto(u) && /^https:/.test(u)) return Promise.resolve(u); }
    return fetch('/banaozel_kitaplarim.php', { credentials: 'include' }).then(function (r) { return r.text(); }).then(function (t) {
      var m = t.match(/<img[^>]+src="([^"]+)"/g) || [];
      for (var j = 0; j < m.length; j++) { var src = m[j].replace(/^.*src="/, '').replace(/"$/, '').replace(/&amp;/g, '&'); var abs = new URL(src, location.href).href; if (isPhoto(abs)) return abs; }
      return null;
    });
  }
  findPhoto().then(function (u) {
    if (!u) { e(false, 'fotoğraf bulunamadı'); f(false, 'fotoğraf bulunamadı'); return; }
    var host = new URL(u).hostname;
    fetch(u, { mode: 'cors', credentials: 'omit' }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.blob();
    }).then(function (bl) { e(bl.size > 1000, host + ', ' + Math.round(bl.size / 1024) + ' KB'); })
      .catch(function (er) { e(false, host + ': engellendi (' + String(er && er.message || er) + ')'); });
    fetch(B + '/nk/ping.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ test: 'nk-foto', url: u }) })
      .then(function (r) { return r.json(); })
      .then(function (j) { f(!!(j && j.foto_ok), j ? (j.foto || 'yanıt yok') : 'yanıt yok'); })
      .catch(function (er) { f(false, 'sunucuya ulaşılamadı (' + String(er && er.message || er) + ')'); });
  }).catch(function (er) { e(false, String(er && er.message || er)); f(false, 'fotoğraf adresi alınamadı'); });
})();
