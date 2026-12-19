/*
 * Kitapların Efendisi — NadirKitap yer imi aktarımı (nk/aktar.js)
 *
 * Yer imi bu betiği NadirKitap sayfasına (www.nadirkitap.com) yükler: window.__YNC = {t: anahtar, b: site adresi}.
 * Betik sağ üstte bir panel açar; sahafın kendi NadirKitap oturumuyla NadirKitap sayfalarını YALNIZCA GET ile okur
 * (asla form göndermez, silme/düzenleme bağlantısı açmaz), ayrıştırdığı veriyi {b}/nk/api.php'ye gönderir.
 * Sözleşme: op hello / sold / run_start / page / books / run_finish (ayrıntı için sunucu tarafındaki nk/api.php).
 */
(function () {
  'use strict';

  var W = window;
  var cfg = W.__YNC;
  try { delete W.__YNC; } catch (e) { W.__YNC = undefined; }

  /* Çift yükleme koruması: panel zaten yüklüyse yeniden göster (yeni anahtar geldiyse onu kullan) */
  if (W.__YNC_APP && typeof W.__YNC_APP.show === 'function') {
    W.__YNC_APP.show(cfg);
    return;
  }

  if (!/(^|\.)nadirkitap\.com$/i.test(location.hostname)) {
    alert('Bu düğme yalnızca NadirKitap sayfasındayken çalışır. Önce NadirKitap\'a girin, sonra düğmeye tıklayın.');
    return;
  }
  if (!cfg || !cfg.t || !cfg.b) {
    alert('Aktarım düğmesi eksik ya da bozuk. Kitapların Efendisi Satıcı Paneli > Yer imi sayfasından düğmeyi yeniden oluşturun.');
    return;
  }

  var TOKEN = String(cfg.t);
  var BASE = String(cfg.b).replace(/\/+$/, '');
  var NK_ROOT = location.protocol + '//' + location.host + '/';
  var PHOTO_ROOT = 'https://static.nadirkitap.com/fotograf/';
  var SOLD_FILTERS = ['odemebekleyen', 'kargobekleyen', 'onaybekleyen', 'transfer', 'tamamlanan'];
  var SOLD_MAX_PAGES = 3;
  var LIST_BASE = '/banaozel_kitaplarim.php?status=active&q_adi=&q_yazar=&q_yayinevi=&q_kod=&q_raf=&kategori=all';

  /* Sunucunun hello ile verdiği ayarlar (varsayılanlar sözleşmedeki değerler) */
  var conf = { delayMs: [2000, 5000], maxPagesNew: 40, booksPerRequest: 5 };
  var store = null;          // {name, nkCode, bookCount}
  var running = false;
  var stopFlag = false;
  var aborters = [];
  var sleepers = [];         // bekleyen sleep()'ler: Durdur hepsini hemen bitirir
  var nkCount = 0;           // bu çalışmadaki NadirKitap istek sayısı (ilk istekten önce bekleme yok)

  /* ---------- Hata türleri ---------- */
  function Fail(msg, kind) { this.message = msg; this.kind = kind || 'error'; }
  function StopSignal() { this.kind = 'stop'; this.message = 'Durduruldu.'; }

  /* ---------- Yardımcılar ---------- */
  function clean(s) { return String(s == null ? '' : s).replace(/ /g, ' ').replace(/\s+/g, ' ').trim(); }
  function checkStop() { if (stopFlag) throw new StopSignal(); }
  /* Tek bir setTimeout: zincirleme kısa zamanlayıcılar (eski 200 ms'lik döngü) sekme arka plana geçince Chrome'da
     dakikada bire kısılıyordu; aktarım "takılmış" gibi saatlerce sürüyordu. Durdur bekleyenleri hemen bitirir. */
  function sleep(ms) {
    return new Promise(function (resolve, reject) {
      if (stopFlag) { reject(new StopSignal()); return; }
      var s = { reject: reject };
      s.t = setTimeout(function () {
        var i = sleepers.indexOf(s);
        if (i >= 0) sleepers.splice(i, 1);
        if (stopFlag) reject(new StopSignal()); else resolve();
      }, Math.max(0, ms));
      sleepers.push(s);
    });
  }
  /* Geçici hatalarda artan bekleme (sn): toplam ~4 dakika denenir */
  var RETRY_WAITS = [5, 10, 20, 40, 60, 60, 60];
  function randDelay() {
    var a = +conf.delayMs[0] || 2000, b = +conf.delayMs[1] || a;
    if (b < a) { var t = a; a = b; b = t; }
    return Math.round(a + Math.random() * (b - a));
  }
  function avgDelay() { return ((+conf.delayMs[0] || 2000) + (+conf.delayMs[1] || 5000)) / 2; }
  function withAbort(opts) {
    if (typeof AbortController === 'function') {
      var ac = new AbortController();
      aborters.push(ac);
      opts.signal = ac.signal;
      opts.__ac = ac;
    }
    return opts;
  }
  function dropAbort(opts) {
    if (opts.__ac) { var i = aborters.indexOf(opts.__ac); if (i >= 0) aborters.splice(i, 1); delete opts.__ac; }
  }
  function fmtMin(ms) {
    var m = Math.max(1, Math.round(ms / 60000));
    if (m < 60) return m + ' dakika';
    var h = Math.floor(m / 60), r = m % 60;
    return h + ' saat' + (r ? ' ' + r + ' dakika' : '');
  }
  function lsGet(k) { try { var v = localStorage.getItem(k); return v ? JSON.parse(v) : null; } catch (e) { return null; } }
  var lsWarned = false;
  function lsSet(k, v) {
    try { localStorage.setItem(k, JSON.stringify(v)); return true; } catch (e) {
      // Yer yoksa devam edilir; ama durdurulursa son kaydedilen yerden sürdürüleceği söylenir
      if (!lsWarned) { lsWarned = true; try { log('Uyarı: ilerleme tarayıcıya kaydedilemedi (yer yok). Sekmeyi kapatmayın; durdurulursa daha önceki bir noktadan sürdürülür.'); } catch (e2) { /* yok say */ } }
      return false;
    }
  }
  function lsDel(k) { try { localStorage.removeItem(k); } catch (e) { /* yok say */ } }
  /* Düzenleme sayfası okunamayan kodlar (mağaza başına, 3 gün): sonraki eşitlemelerde yeniden sıraya alınmaz */
  function badKey() { return 'ync_bad_' + (store && store.nkCode ? store.nkCode : 'x'); }
  function badMap() {
    var m = lsGet(badKey()) || {}, now = Date.now(), out = {};
    Object.keys(m).forEach(function (c) { if (now - (+m[c] || 0) < 3 * 86400000) out[c] = m[c]; });
    return out;
  }
  function markBad(codes) { if (!codes.length) return; var m = badMap(), now = Date.now(); codes.forEach(function (c) { m[String(c)] = now; }); lsSet(badKey(), m); }
  /* Okunamayan kodlar ancak bu çalışmada en az bir kitap okunabildiyse not edilir (genel bir sorunda hepsi işaretlenmesin) */
  function flushBad(stats) { if (+stats.readOk > 0 && stats.badPend && stats.badPend.length) { markBad(stats.badPend); stats.badPend = []; } }
  function progKey() { return 'ync_full_' + (store && store.nkCode ? store.nkCode : 'x'); }

  /* ---------- Panel (Shadow DOM + satır içi stiller; tüm metinler textContent) ---------- */
  var host = document.createElement('div');
  host.id = 'ync-aktar-panel';
  host.setAttribute('style', 'all:initial;position:fixed;top:16px;right:16px;z-index:2147483647;display:block');
  var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

  function el(tag, style, text) {
    var n = document.createElement(tag);
    if (style) n.setAttribute('style', style);
    if (text != null) n.textContent = text;
    return n;
  }
  var FONT = 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:14px;line-height:1.5;';
  var BTN = FONT + 'display:block;width:100%;box-sizing:border-box;margin:0 0 6px;padding:8px 10px;border-radius:7px;border:1px solid #1f2a44;background:#1f2a44;color:#fff;cursor:pointer;text-align:left;font-weight:600;';
  var BTN2 = FONT + 'padding:5px 12px;border-radius:7px;border:1px solid #c9ced8;background:#f3f4f6;color:#1d2433;cursor:pointer;font-size:13px;';

  var box = el('div', FONT + 'box-sizing:border-box;width:340px;max-width:calc(100vw - 32px);max-height:calc(100vh - 32px);overflow:auto;background:#fff;color:#1d2433;border:2px solid #e8590c;border-radius:12px;padding:12px 14px;box-shadow:0 8px 28px rgba(0,0,0,.28);text-align:left;');
  var head = el('div', 'display:flex;justify-content:space-between;align-items:center;gap:8px;margin:0 0 4px;');
  head.appendChild(el('div', FONT + 'font-weight:700;font-size:15px;color:#1f2a44;', 'kitapaktar · Kitapların Efendisi'));
  var xBtn = el('button', FONT + 'border:0;background:transparent;color:#5a6270;font-size:20px;line-height:1;cursor:pointer;padding:0 2px;', '×');
  xBtn.type = 'button'; xBtn.title = 'Kapat';
  head.appendChild(xBtn);
  box.appendChild(head);
  var storeLine = el('div', FONT + 'font-size:13px;color:#5a6270;margin:0 0 10px;', 'Kitapların Efendisi\'ne bağlanılıyor…');
  box.appendChild(storeLine);

  function mkBtn(label, hint) {
    var b = el('button', BTN);
    b.type = 'button';
    b.appendChild(el('span', 'display:block;', label));
    if (hint) b.appendChild(el('span', 'display:block;font-weight:400;font-size:12px;opacity:.85;', hint));
    box.appendChild(b);
    return b;
  }
  var bSold = mkBtn('Satılanları düşür', 'NadirKitap\'ta satılan kitapları sitede satıştan kaldırır');
  var bNew = mkBtn('Yeni kitapları aktar', 'NadirKitap\'a son eklediğiniz kitapları siteye ekler');
  var bFull = mkBtn('Tüm mağazayı eşitle', 'Bütün kitaplarınızın fiyat ve stoklarını denetler (uzun sürer)');
  var bResume = mkBtn('Kaldığı yerden devam et', ' ');
  bResume.style.background = '#e8590c'; bResume.style.borderColor = '#e8590c';
  bResume.style.display = 'none';

  var progWrap = el('div', 'margin:6px 0 2px;display:none;');
  var barOut = el('div', 'height:8px;background:#e3e6eb;border-radius:4px;overflow:hidden;');
  var barIn = el('div', 'height:8px;width:0%;background:#e8590c;transition:width .3s;');
  barOut.appendChild(barIn);
  progWrap.appendChild(barOut);
  var progText = el('div', FONT + 'font-size:13px;color:#1d2433;margin-top:4px;', '');
  progWrap.appendChild(progText);
  box.appendChild(progWrap);

  var msg = el('div', FONT + 'font-size:13px;margin:6px 0 0;padding:7px 9px;border-radius:7px;display:none;', '');
  box.appendChild(msg);

  var logBox = el('div', 'margin:8px 0 0;padding:6px 8px;background:#f5f6f8;border-radius:7px;font-family:ui-monospace,Consolas,monospace;font-size:11.5px;line-height:1.45;color:#3b4250;max-height:150px;overflow:auto;display:none;white-space:pre-wrap;word-break:break-word;');
  box.appendChild(logBox);

  var foot = el('div', 'display:flex;gap:8px;justify-content:flex-end;margin-top:10px;');
  var bStop = el('button', BTN2 + 'border-color:#c8102e;color:#c8102e;background:#fff;font-weight:600;', 'Durdur');
  bStop.type = 'button'; bStop.disabled = true; bStop.style.opacity = '.45';
  var bClose = el('button', BTN2, 'Kapat');
  bClose.type = 'button';
  foot.appendChild(bStop); foot.appendChild(bClose);
  box.appendChild(foot);
  root.appendChild(box);
  (document.body || document.documentElement).appendChild(host);

  var logLines = [];
  function log(t) {
    var d = new Date();
    var hh = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2) + ':' + ('0' + d.getSeconds()).slice(-2);
    logLines.push(hh + ' ' + t);
    if (logLines.length > 8) logLines = logLines.slice(-8);
    logBox.textContent = logLines.join('\n');
    logBox.style.display = 'block';
    logBox.scrollTop = logBox.scrollHeight;
  }
  function say(t, kind) {
    if (!t) { msg.style.display = 'none'; msg.textContent = ''; return; }
    var c = kind === 'error' ? 'background:#fdecee;color:#8a1020;border:1px solid #f3c2c9;'
      : kind === 'ok' ? 'background:#e7f5ec;color:#135c2e;border:1px solid #bfe3cb;'
      : 'background:#fff4e6;color:#7a3b00;border:1px solid #ffd8a8;';
    msg.setAttribute('style', FONT + 'font-size:13px;margin:6px 0 0;padding:7px 9px;border-radius:7px;display:block;' + c);
    msg.textContent = t;
  }
  function progress(frac, text) {
    progWrap.style.display = 'block';
    if (frac == null) { barIn.style.width = '100%'; barIn.style.opacity = '.35'; }
    else { barIn.style.opacity = '1'; barIn.style.width = Math.max(0, Math.min(100, Math.round(frac * 100))) + '%'; }
    progText.textContent = text || '';
  }
  function setBusy(b) {
    running = b;
    [bSold, bNew, bFull, bResume].forEach(function (x) {
      x.disabled = b || !store;
      x.style.opacity = x.disabled ? '.5' : '1';
      x.style.cursor = x.disabled ? 'default' : 'pointer';
    });
    bStop.disabled = !b;
    bStop.style.opacity = b ? '1' : '.45';
    bStop.style.cursor = b ? 'pointer' : 'default';
  }
  function refreshResume() {
    var p = store ? lsGet(progKey()) : null;
    if (p && p.runId && p.page >= 1 && p.totalPages) {
      bResume.firstChild.textContent = 'Kaldığı yerden devam et';
      bResume.lastChild.textContent = p.finished ? 'Yarım kalan aktarım: ' + ((p.queue || []).length) + ' kitap kaldı'
        : 'Yarım kalan eşitleme: sayfa ' + p.page + ' / ' + p.totalPages;
      bResume.style.display = 'block';
    } else {
      bResume.style.display = 'none';
    }
  }

  function doStop() {
    if (!running) return;
    stopFlag = true;
    aborters.slice().forEach(function (ac) { try { ac.abort(); } catch (e) { /* yok say */ } });
    sleepers.splice(0).forEach(function (s) { clearTimeout(s.t); s.reject(new StopSignal()); });
    log('Durduruluyor…');
  }
  bStop.addEventListener('click', doStop);
  // Aktarım sürerken sekme kapatılır ya da başka sayfaya geçilirse tarayıcı önce sorar (betik sayfayla birlikte biter)
  W.addEventListener('beforeunload', function (e) { if (running) { e.preventDefault(); e.returnValue = ''; return ''; } });
  function hide() { doStop(); host.style.display = 'none'; }
  bClose.addEventListener('click', hide);
  xBtn.addEventListener('click', hide);

  /* ---------- Kitapların Efendisi sunucusu ---------- */
  /* Hata türleri: 'net' = siteye ulaşılamadı, yanıt gelmedi ya da site yeniden başlıyor (JSON olmayan 5xx; ~4 dakika
     denenir), 'server' = uygulama hatası bildirdi (JSON 5xx / SERVER; büyük olasılıkla o isteğe özgü, 2 kez denenir),
     'error' = istek reddedildi, 'token' = anahtar geçersiz. */
  async function api(body) {
    var busy = 0, netFails = 0, srvFails = 0, tmoFails = 0;
    var op = body && body.op;
    var tmo = op === 'books' ? 150000 : op === 'sold' ? 180000 : 60000;
    for (;;) {
      checkStop();
      var opts = withAbort({
        method: 'POST',
        mode: 'cors',
        credentials: 'omit',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + TOKEN },
        body: JSON.stringify(body)
      });
      var tm = { fired: false };
      var timer = opts.__ac ? setTimeout(function (ac, t) { t.fired = true; try { ac.abort(); } catch (e) { /* yok say */ } }, tmo, opts.__ac, tm) : null;
      var r = null, j = null, netErr = false;
      try {
        r = await fetch(BASE + '/nk/api.php', opts);
        // Gövde okunurken bağlantı koparsa/zaman aşımı olursa bağlantı hatası; yalnızca JSON olmayan gövde (SyntaxError) değil
        try { j = await r.json(); } catch (e) { j = null; if (tm.fired || !(e instanceof SyntaxError)) netErr = true; }
      } catch (e) {
        netErr = true;
      }
      if (timer) clearTimeout(timer);
      dropAbort(opts);
      if (stopFlag) throw new StopSignal();
      // Kitap gönderimi zaman aşımına uğradıysa (yavaş fotoğraflar) aynı grup bir kez yeniden denenir, sonra 'timeout'
      // ile bildirilir: sendBooks grubu tek tek gönderir, tek kitapta da sürerse o kitap atlanır.
      var kind = tm.fired && op === 'books' ? 'timeout'
        : netErr || (!j && r.status >= 500) ? 'net' : (j && !j.ok && (j.code === 'SERVER' || r.status >= 500)) ? 'server' : '';
      if (kind === 'timeout') {
        if (tmoFails++ < 1) { log('Site geç yanıt verdi, yeniden deneniyor…'); await sleep(5000); continue; }
        throw new Fail('Site zamanında yanıt vermedi (fotoğraflar çok yavaş inmiş olabilir).', 'timeout');
      }
      if (kind) {
        var fails = kind === 'net' ? netFails++ : srvFails++;
        if (fails < (kind === 'net' ? RETRY_WAITS.length : 2)) {
          var w = RETRY_WAITS[fails];
          log((kind === 'net' ? 'Site yanıt vermedi' : 'Sitede bir hata oldu') + ', ' + w + ' sn sonra yeniden deneniyor…');
          await sleep(w * 1000);
          continue;
        }
        throw new Fail(kind === 'net'
          ? 'Kitapların Efendisi sitesine birkaç dakikadır ulaşılamıyor. İnternet bağlantınızı denetleyip yeniden deneyin.'
          : ((j && j.error) || 'Sitede sunucu hatası oluştu (HTTP ' + r.status + '). Biraz sonra yeniden deneyin.'), kind);
      }
      if (r.status === 409 || (j && j.code === 'BUSY')) {
        // Zaman aşımından sonra sunucu önceki isteği hâlâ işliyor olabilir: en çok ~3 dakika beklenir
        if (busy++ < 60) { if (busy === 1 || busy % 10 === 0) log('Site meşgul, birkaç saniye sonra yeniden deneniyor…'); await sleep(3000); continue; }
        throw new Fail('Site şu an başka bir aktarımla meşgul. Birkaç dakika sonra yeniden deneyin.', 'server');
      }
      if (r.status === 401 || (j && j.code === 'TOKEN')) {
        throw new Fail((j && j.error) || 'Aktarım anahtarınız geçersiz ya da süresi dolmuş. Satıcı Paneli > Yer imi sayfasından düğmeyi yeniden oluşturun.', 'token');
      }
      if (!j) throw new Fail('Siteden beklenmeyen yanıt geldi (HTTP ' + r.status + '). Biraz sonra yeniden deneyin.');
      if (!j.ok) throw new Fail(j.error || ('Site isteği reddetti (' + (j.code || r.status) + ').'));
      return j;
    }
  }

  /* ---------- NadirKitap okuma (yalnızca GET) ---------- */
  function decodeBody(buf, ctype) {
    var cs = (/charset\s*=\s*["']?([\w:-]+)/i.exec(ctype || '') || [])[1];
    if (!cs) {
      var headTxt = '';
      try { headTxt = new TextDecoder('utf-8').decode(new Uint8Array(buf, 0, Math.min(buf.byteLength, 4096))); } catch (e) { headTxt = ''; }
      cs = (/<meta[^>]+charset\s*=\s*["']?([\w:-]+)/i.exec(headTxt) || [])[1];
    }
    cs = (cs || 'utf-8').toLowerCase();
    try { return new TextDecoder(cs).decode(buf); } catch (e) { return new TextDecoder('utf-8').decode(buf); }
  }
  function isChallenge(text) {
    if (/<title>\s*Just a moment/i.test(text)) return true;
    if (/_cf_chl_opt|cf-chl-|cf_chl_/i.test(text)) return true;
    // Normal sayfalarda da Cloudflare'in pasif betiği (challenge-platform/scripts/jsd) bulunur; o engel sayılmaz.
    var m = text.match(/challenge-platform\/[^"'\s]*/gi) || [];
    for (var i = 0; i < m.length; i++) { if (!/challenge-platform\/scripts\/jsd\//i.test(m[i])) return true; }
    return false;
  }
  function isLoginPage(doc, finalUrl) {
    var path = '';
    try { path = new URL(finalUrl, NK_ROOT).pathname; } catch (e) { path = ''; }
    if (/giris|login|uyelik_?giris|uye_?giris/i.test(path) && !/banaozel/i.test(path)) return true;
    if (doc.querySelector('input[type="password"]') && !doc.querySelector('a[href*="cikis="]')) return true;
    return false;
  }
  var BLOCK_MSG = 'NadirKitap şu an istekleri geçici olarak engelledi (çok hızlı okuma ya da güvenlik denetimi). İşlem durduruldu; yaklaşık yarım saat bekleyip yeniden deneyin. NadirKitap sayfasında bir doğrulama kutusu çıkarsa önce onu geçin.';
  var LOGIN_MSG = 'NadirKitap oturumunuz kapalı görünüyor. NadirKitap\'ta giriş yapın, sonra düğmeye yeniden tıklayın.';

  /* soft: kitap düzenleme sayfası gibi tek kitaplık okumalarda HTTP hatası (404/500…) bütün aktarımı durdurmaz, null döner */
  var softFail = { status: 0 };
  async function nkGet(path, soft) {
    if (nkCount > 0) await sleep(randDelay());
    nkCount++;
    var net = 0, srv = 0;
    var NET_WAITS = [5, 15, 30, 60];
    for (;;) {
      checkStop();
      var opts = withAbort({ method: 'GET', credentials: 'include', cache: 'no-store', redirect: 'follow' });
      // Yanıtı hiç gelmeyen (askıda kalan) bağlantı 60 sn sonra kesilir ve bağlantı hatası gibi yeniden denenir
      var timer = opts.__ac ? setTimeout(function (ac) { try { ac.abort(); } catch (e) { /* yok say */ } }, 60000, opts.__ac) : null;
      var r, buf;
      try {
        r = await fetch(path, opts);
        if (r.status === 403 || r.status === 429 || r.status === 503) { dropAbort(opts); throw new Fail(BLOCK_MSG + ' (HTTP ' + r.status + ')', 'block'); }
        buf = await r.arrayBuffer();
      } catch (e) {
        if (timer) clearTimeout(timer);
        dropAbort(opts);
        if (e instanceof Fail) throw e;
        if (stopFlag) throw new StopSignal();
        if (net < NET_WAITS.length) { var w = NET_WAITS[net++]; log('NadirKitap\'a bağlanılamadı, ' + w + ' sn sonra yeniden deneniyor…'); await sleep(w * 1000); continue; }
        throw new Fail('NadirKitap sayfası okunamadı (bağlantı hatası). İnternet bağlantınızı denetleyip yeniden deneyin.', 'net');
      }
      if (timer) clearTimeout(timer);
      dropAbort(opts);
      var text = decodeBody(buf, r.headers.get('content-type'));
      if (isChallenge(text)) throw new Fail(BLOCK_MSG, 'block');
      if (!r.ok) {
        if (r.status >= 500 && srv < 2) { srv++; log('NadirKitap geçici hata verdi (HTTP ' + r.status + '), 30 sn sonra yeniden deneniyor…'); await sleep(30000); continue; }
        if (soft) { softFail.status = r.status; return null; }
        throw new Fail('NadirKitap sayfası açılamadı (HTTP ' + r.status + ').', r.status >= 500 ? 'net' : 'error');
      }
      var doc = new DOMParser().parseFromString(text, 'text/html');
      var finalUrl = r.url || (NK_ROOT + path.replace(/^\//, ''));
      if (isLoginPage(doc, finalUrl)) throw new Fail(LOGIN_MSG, 'login');
      return { doc: doc, url: finalUrl, text: text };
    }
  }

  function absUrl(u, baseUrl) {
    if (!u) return '';
    try { return new URL(u, baseUrl || NK_ROOT).href; } catch (e) { return ''; }
  }
  function isNkHttps(u) {
    try { var x = new URL(u); return x.protocol === 'https:' && /(^|\.)nadirkitap\.com$/i.test(x.hostname); } catch (e) { return false; }
  }

  /* ---------- Kitaplarım sayfası ---------- */
  /* Ekrandaki fiyat ("14 TL", "1.250 TL", "1.250,50 TL") sayıya çevrilir: nokta binlik, virgül ondalık ayıracıdır.
     Okunamazsa '' (sunucu fiyata dokunmaz). */
  function parsePrice(t) {
    t = clean(t).replace(/TL|₺/gi, '').replace(/\s+/g, '');
    if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) t = t.replace(/\./g, '').replace(',', '.');
    else if (/^\d+(,\d+)?$/.test(t)) t = t.replace(',', '.');
    else if (!/^\d+(\.\d{1,2})?$/.test(t)) return '';
    var n = parseFloat(t);
    return isFinite(n) && n > 0 ? Math.round(n * 100) / 100 : '';
  }
  function parseList(doc, url) {
    var rows = [];
    var boxes = doc.querySelectorAll('input.item-checkbox[name="delkits[]"]');
    for (var i = 0; i < boxes.length; i++) {
      var code = clean(boxes[i].getAttribute('value'));
      if (!/^\d+$/.test(code)) continue;
      var tr = boxes[i].closest('tr');
      if (!tr) continue;
      var h6 = tr.querySelector('h6');
      var title = clean(h6 ? h6.textContent : '');
      var shelf = '', stock = null;
      var strongs = tr.querySelectorAll('strong, small');
      for (var k = 0; k < strongs.length; k++) {
        var t = clean(strongs[k].textContent);
        var m = /^-?\s*Raf Kodu:\s*(.*)$/i.exec(t);
        if (m && !shelf) shelf = m[1].trim();
        m = /^-?\s*Stok:\s*(\d+)/i.exec(t);
        if (m && stock === null) stock = parseInt(m[1], 10);
      }
      var price = '';
      var tds = tr.querySelectorAll('td');
      for (var d = tds.length - 1; d >= 0; d--) {
        var pt = clean(tds[d].textContent);
        if (/\d.*(TL|₺)\s*$/i.test(pt) && pt.length < 40) { price = parsePrice(pt); break; }
      }
      var image = '';
      var img = tr.querySelector('img');
      if (img) {
        var src = absUrl(img.getAttribute('data-src') || img.getAttribute('src'), url);
        if (isNkHttps(src) && /\/fotograf\/|Kitap[-_A-Za-z]*_?\d{8,}/i.test(src)) image = src;
      }
      var link = '';
      var as = tr.querySelectorAll('a[href]');
      for (var a = 0; a < as.length; a++) {
        var href = absUrl(as[a].getAttribute('href'), url);
        if (/-kitap\d+\.html/i.test(href) && isNkHttps(href)) { link = href; break; }
      }
      rows.push({ code: code, title: title, price: price, stock: stock, shelf: shelf, image: image, url: link });
    }
    return rows;
  }
  function listTotalPages(doc, rowsOnPage) {
    var go = doc.getElementById('sayfaGit');
    var n = go ? parseInt(go.getAttribute('max'), 10) : 0;
    if (n > 0) return n;
    var ti = doc.getElementById('totalItems');
    var total = ti ? parseInt(clean(ti.textContent).replace(/\D/g, ''), 10) : 0;
    if (total > 0 && rowsOnPage > 0) return Math.max(1, Math.ceil(total / rowsOnPage));
    var max = 1;
    var links = doc.querySelectorAll('a.page-link, .pagination a');
    for (var i = 0; i < links.length; i++) {
      var p = parseInt(clean(links[i].textContent), 10);
      if (p > max) max = p;
    }
    return max;
  }
  /* Yedek okuma: DOM'da satır bulunamazsa ham HTML'den ürün kodları (silme kutusu değeri ya da "Ürün Kodu: 123").
     Yalnızca kod döner; fiyat/stok boş kalır (sunucu boş fiyat ve stoğa dokunmaz). */
  function parseListLoose(text, cap) {
    // Yalnızca kitap listesi formunun içi (öneri/son bakılan kutularındaki kodlar karışmasın)
    var f = /<form\b[^>]*name\s*=\s*["']?kitaplistem[\s\S]*?<\/form>/i.exec(text);
    if (f) text = f[0];
    var seen = {}, rows = [], m;
    var re1 = /<input\b[^>]*delkits\[\][^>]*>/gi;
    while ((m = re1.exec(text))) {
      var v = /\bvalue\s*=\s*["']?(\d{4,12})/i.exec(m[0]);
      if (v && !seen[v[1]]) { seen[v[1]] = 1; rows.push({ code: v[1], title: '', price: '', stock: null, shelf: '', image: '', url: '' }); }
    }
    if (!rows.length) {
      var re2 = /[ÜU]r[üu]n\s+Kodu\s*:\s*(\d{4,12})/gi;
      while ((m = re2.exec(text))) {
        if (!seen[m[1]]) { seen[m[1]] = 1; rows.push({ code: m[1], title: '', price: '', stock: null, shelf: '', image: '', url: '' }); }
      }
    }
    if (cap > 0 && rows.length > cap) rows = rows.slice(0, cap);
    if (rows.length) rows.loose = true;
    return rows;
  }
  /* Satıcı menüsündeki ürün sayısı ("Listelediğim Ürünler (4929)"); okunamazsa 0 */
  function listedCount(doc) {
    var m = /Listeledi[ğg]im\s+[ÜU]r[üu]nler\s*\((\d[\d.]*)\)/i.exec(clean(doc.body ? doc.body.textContent : ''));
    return m ? (parseInt(m[1].replace(/\D/g, ''), 10) || 0) : 0;
  }
  /* Boş gelen sayfa için kısa tanı (günlüğe): başlık, boyut, içerdiği işaretler */
  function pageDiag(res) {
    var t = res && res.text ? res.text : '';
    var title = res && res.doc && res.doc.title ? clean(res.doc.title).slice(0, 60) : '-';
    return 'başlık "' + title + '", ' + Math.round(t.length / 1024) + ' KB, delkits ' + (t.match(/delkits/g) || []).length +
      ', "Ürün Kodu" ' + (t.match(/[ÜU]r[üu]n\s+Kodu/gi) || []).length + ', satır ' + (t.match(/<tr\b/gi) || []).length;
  }
  /* Listenin toplam ürün sayısı ("Toplam 19543 ürün bulundu"); okunamazsa 0 */
  function listTotalItems(doc) {
    var ti = doc.getElementById('totalItems');
    return ti ? (parseInt(clean(ti.textContent).replace(/\D/g, ''), 10) || 0) : 0;
  }
  function listPath(sort, page) { return LIST_BASE + '&sort=' + encodeURIComponent(sort) + '&page=' + page; }
  /* Tek kitap: Kitaplarım'da Ürün Kodu araması (yalnızca GET) */
  function codePath(code) {
    return '/banaozel_kitaplarim.php?status=active&q_adi=&q_yazar=&q_yayinevi=&q_kod=' + encodeURIComponent(code) + '&q_raf=&kategori=all&sort=newest&page=1';
  }

  /* ---------- Kitap düzenleme sayfası (yalnızca okunur, form gönderilmez) ---------- */
  function fieldVal(form, name) {
    var f = form.querySelector('[name="' + name + '"]');
    if (!f) return '';
    var tag = f.tagName.toLowerCase();
    if (tag === 'select') {
      var o = f.querySelector('option[selected]');
      return o ? clean(o.textContent) : '';
    }
    if (tag === 'textarea') return String(f.textContent || '').replace(/\r\n/g, '\n').trim();
    return clean(f.getAttribute('value'));
  }
  function categoryPath(doc, form, catId) {
    // Kategori seçme kutusunda alt kategoriler &nbsp; ile girintilidir: girintiden üst kategoriler bulunur.
    var sel = doc.getElementById('exampleInputKategori') || form.querySelector('select[onchange*="Kat_Sec"]');
    if (!sel) return [];
    var opts = sel.querySelectorAll('option');
    var stack = [], target = -1, names = {};
    var list = [];
    for (var i = 0; i < opts.length; i++) {
      var raw = String(opts[i].textContent || '');
      var depth = (raw.match(/^[  ]*/) || [''])[0].length;
      var name = clean(raw);
      list.push({ v: opts[i].getAttribute('value') || '', depth: depth, name: name, sel: opts[i].hasAttribute('selected') });
      names[name] = (names[name] || 0) + 1;
    }
    for (var j = 0; j < list.length; j++) {
      if (catId && list[j].v === String(catId)) { target = j; break; }
    }
    if (target < 0) for (var s = 0; s < list.length; s++) { if (list[s].sel && list[s].v) { target = s; break; } }
    if (target < 0 || !list[target].v) return [];
    for (var k = 0; k <= target; k++) {
      while (stack.length && stack[stack.length - 1].depth >= list[k].depth) stack.pop();
      stack.push(list[k]);
    }
    return stack.filter(function (x) { return x.name && x.v !== ''; }).map(function (x) { return { name: x.name, dup: names[x.name] > 1 }; });
  }
  function photoUrl(v, folder) {
    v = clean(v);
    if (!v) return '';
    if (/^https?:\/\//i.test(v)) return isNkHttps(v) ? v : '';
    v = v.replace(/^\/+/, '').replace(/^fotograf\//i, '');
    if (v.indexOf('/') >= 0) return PHOTO_ROOT + v;
    if (folder) return folder + v;
    return '';
  }
  function folderOf(u) {
    if (!u || !/\/fotograf\//i.test(u) || !isNkHttps(u)) return '';
    return u.replace(/[?#].*$/, '').replace(/[^\/]+$/, '');
  }
  function parseEdit(doc, code, row) {
    var form = doc.querySelector('form[name="ekle"]') || doc;
    var kidEl = form.querySelector('[name="kid"]');
    parseEdit.why = '';
    if (!form.querySelector('[name="ad"]')) {
      // Tanı: sayfadaki form alanlarının adları (dergi gibi farklı ürün sayfalarının yapısını görmek için)
      var names = [].map.call(doc.querySelectorAll('form [name]'), function (el) { return el.getAttribute('name'); })
        .filter(function (n, i, a) { return n && a.indexOf(n) === i; }).slice(0, 25);
      parseEdit.why = 'düzenleme formu yok; formlar: ' + [].map.call(doc.querySelectorAll('form'), function (f) { return f.getAttribute('name') || f.id || '?'; }).slice(0, 5).join('/') +
        '; alanlar: ' + names.join(',');
      return null;
    }
    if (kidEl && clean(kidEl.getAttribute('value')) && clean(kidEl.getAttribute('value')) !== String(code)) { parseEdit.why = 'başka ürünün sayfası açıldı (kod ' + clean(kidEl.getAttribute('value')).slice(0, 20) + ')'; return null; }
    var name = fieldVal(form, 'ad');
    if (!name) { parseEdit.why = 'kitap adı boş'; return null; }

    // Kategori: T_kat (ana ya da alt numara) ve alt_kat; adları seçme kutusundaki metinlerden
    var catId = fieldVal(form, 'alt_kat') || fieldVal(form, 'T_kat');
    var path = categoryPath(doc, form, catId);
    var cat1 = '', cat2 = '';
    if (path.length) {
      var leaf = path[path.length - 1];
      var parent = path.length > 1 ? path[path.length - 2] : null;
      cat1 = parent ? parent.name : leaf.name;
      // Aynı ad başka dalda da varsa (ör. "Yabancı") sitedeki gibi "Üst - Ad" biçiminde gönderilir
      cat2 = parent ? (leaf.dup ? parent.name + ' - ' + leaf.name : leaf.name) : '';
    }

    var og = doc.querySelector('meta[property="og:url"]');
    var ogUrl = og ? absUrl(og.getAttribute('content')) : '';
    var sourceUrl = (ogUrl && /-kitap\d+\.html/i.test(ogUrl) && isNkHttps(ogUrl)) ? ogUrl : ((row && row.url) || '');

    // Fotoğraflar: kucuk_Resim / resim2 / resim3 (ör. "348635/50/Kitap_....jpg") + sayfadaki önizlemeler
    var ogImg = doc.querySelector('meta[property="og:image"]');
    var ogImgUrl = ogImg ? absUrl(ogImg.getAttribute('content')) : '';
    var folder = folderOf(row && row.image) || folderOf(ogImgUrl);
    var photos = [];
    function add(u) { if (u && isNkHttps(u) && photos.indexOf(u) < 0 && photos.length < 5) photos.push(u); }
    ['kucuk_Resim', 'resim2', 'resim3'].forEach(function (n) { add(photoUrl(fieldVal(form, n), folder)); });
    var imgs = doc.querySelectorAll('img');
    for (var i = 0; i < imgs.length; i++) {
      var s = absUrl(imgs[i].getAttribute('data-src') || imgs[i].getAttribute('src'));
      if (/static\.nadirkitap\.com\/fotograf\//i.test(s)) add(s);
    }
    if (!photos.length) { if (/\/fotograf\//i.test(ogImgUrl)) add(ogImgUrl); else if (row && row.image) add(row.image); }

    var meta = {
      sourceProductCode: String(code),
      name: name,
      author: fieldVal(form, 'yazar'),
      publisher: fieldVal(form, 'yayineviadi'),
      price: fieldVal(form, 'fiyat'),
      stockCount: fieldVal(form, 'miktar'),
      pageCount: fieldVal(form, 'sayfa'),
      year: fieldVal(form, 'yayinyili'),
      isbn: fieldVal(form, 'isbn'),
      sellerShelfCode: fieldVal(form, 'rafkodu'),
      condition: fieldVal(form, 'kondisyon'),
      cover: fieldVal(form, 'ciltdurumu'),
      language: fieldVal(form, 'dili'),
      publishPlace: fieldVal(form, 'yayinyeri'),
      width: fieldVal(form, 'ebat1'),
      height: fieldVal(form, 'ebat2'),
      translator: fieldVal(form, 'ceviren'),
      preparer: fieldVal(form, 'hazirlayan'),
      description: fieldVal(form, 'aciklama'),
      category1: cat1,
      category2: cat2,
      categoryCode: /^\d+$/.test(String(catId || '')) ? String(catId) : '',
      sourceUrl: sourceUrl
    };
    return { meta: meta, photos: photos };
  }

  /* Bir grup kitabı gönderir. Toplu gönderim sunucu hatası/zaman aşımıyla olmazsa kitaplar tek tek denenir. Hiçbir kitap
     kaydedilemezse sitenin ayakta olup olmadığı (hello) denetlenir: site ayaktaysa sorun o kitaplardadır, onlar
     "aktarılamadı" sayılır ve aktarım sürer; site yanıt vermiyorsa hata yukarı iletilir, sayfa "tamam" sayılmaz
     (Tüm mağazayı eşitle 2 dakika sonra aynı sayfadan kendiliğinden sürdürür). */
  function failedResult(items, e) {
    return { saved: 0, results: items.map(function (it) { return { code: it.meta.sourceProductCode, ok: false, error: e.message }; }) };
  }
  async function siteAlive() {
    await api({ op: 'hello' }); // site yanıt vermiyorsa kendi hatasını fırlatır ('net' / 'server')
  }
  async function sendBooks(items, runId, isSplit) {
    try {
      return await api({ op: 'books', runId: runId || '', items: items });
    } catch (e) {
      if (!(e instanceof Fail) || (e.kind !== 'server' && e.kind !== 'error' && e.kind !== 'timeout')) throw e;
      if (items.length === 1) {
        if (!isSplit && e.kind !== 'error') await siteAlive();
        return failedResult(items, e);
      }
      log('Toplu gönderim olmadı, kitaplar tek tek gönderiliyor…');
      var out = { saved: 0, results: [] };
      for (var i = 0; i < items.length; i++) {
        var j = await sendBooks([items[i]], runId, true);
        out.saved += +j.saved || 0;
        out.results = out.results.concat(j.results || []);
      }
      if (!out.saved && e.kind !== 'error') await siteAlive();
      return out;
    }
  }

  /* Dönen bilinmeyen kodlar için düzenleme sayfaları okunur, booksPerRequest'lik gruplarla gönderilir.
     onTick(i, n): ilerleme yazısı için (kitap başına). */
  async function importBooks(codes, rowMap, runId, stats, missing, onTick) {
    var per = Math.max(1, Math.min(5, parseInt(conf.booksPerRequest, 10) || 5));
    var batch = [];
    // Tek tük sorunlu kitap atlanır; ama art arda çok kitap aktarılamıyorsa genel bir sorun vardır: kitapları sessizce
    // atlayıp eşitlemeyi "bitti" saymak yerine durulur (sayfa ilerlemez, "Kaldığı yerden devam et" ile sürer).
    function checkStreak() {
      if ((stats.failStreak || 0) >= 15) {
        stats.failStreak = 0;
        throw new Fail('Art arda 15 kitap aktarılamadı (günlüğe bakın); aktarım durduruldu. Biraz sonra "Kaldığı yerden devam et" ile sürdürün; sorun sürerse yöneticiye bildirin.');
      }
    }
    var pending = null, pendErr = null;
    // Arka plandaki gönderim hiç reddedilmez; hatası pendErr'e yazılır ve döngünün bir sonraki adımında fırlatılır
    function startFlush() {
      pending = flush().catch(function (e) { pendErr = pendErr || e; });
    }
    async function settle() {
      if (pending) { var p = pending; pending = null; await p; }
      if (pendErr) { var e = pendErr; pendErr = null; throw e; }
    }
    async function flush() {
      if (!batch.length) return;
      var items = batch; batch = [];
      var j = await sendBooks(items, runId);
      stats.saved += +j.saved || 0;
      var noPhoto = 0;
      (j.results || []).forEach(function (r) {
        if (r && r.code) { stats.done = stats.done || {}; stats.done[String(r.code)] = 1; }
        if (r && !r.ok) { stats.failed++; stats.failStreak = (stats.failStreak || 0) + 1; log('Kod ' + r.code + ' aktarılamadı: ' + (r.error || 'bilinmeyen hata')); return; }
        stats.failStreak = 0;
        if (r && r.photoError && !(+r.photos > 0)) {
          noPhoto++; stats.noPhoto = (stats.noPhoto || 0) + 1;
          stats.photoError = String(r.photoError);
          stats.photoFails = (stats.photoFails || 0) + 1;
        } else if (r && +r.photos > 0) {
          stats.photoFails = 0;
        }
      });
      // Fotoğraflar art arda indirilemiyorsa (NadirKitap fotoğraf sunucusu geçici olarak vermiyor) sitede zaten olan
      // kapaksız kitapların düzenleme sayfaları bu çalışmada yeniden okunmaz: aktarım boşuna yavaşlamaz.
      if ((stats.photoFails || 0) >= 10 && !stats.skipCoverless) {
        stats.skipCoverless = true;
        log('Fotoğraflar art arda indirilemedi; sitede zaten olan kapaksız kitaplar bu çalışmada atlanacak (yalnızca yeni kitaplar aktarılır).');
      }
      checkStreak();
      log((+j.saved || 0) + ' kitap siteye eklendi/güncellendi' + (noPhoto ? ' (' + noPhoto + ' tanesi fotoğrafsız: fotoğraf alınamadı)' : '') + '.');
    }
    try {
    for (var i = 0; i < codes.length; i++) {
      if (pendErr) await settle();
      checkStop();
      if (onTick) onTick(i, codes.length);
      var code = String(codes[i]);
      var row = rowMap[code] || null;
      // Sitede olan ama kapaksız kitap: NadirKitap listesinde de fotoğrafı yoksa düzenleme sayfası yeniden okunmaz
      if (missing && !missing[code] && ((row && !row.image) || stats.skipCoverless)) { stats.skipped = (stats.skipped || 0) + 1; continue; }
      softFail.status = 0;
      var res = await nkGet('/banaozel_kitapekle.php?islem=kitapekleme&kid=' + encodeURIComponent(code), true);
      // Kitap sayfası sunucu hatası verdiyse NadirKitap'ın ayakta olduğu liste sayfasıyla denetlenir: ayaktaysa sorun o
      // kitaptadır (atlanır); değilse nkGet'in hatası yukarı iletilir ve sayfa "tamam" sayılmaz.
      if (!res && softFail.status >= 500) await nkGet(listPath('newest', 1));
      var item = res ? parseEdit(res.doc, code, row) : null;
      if (!item) {
        stats.failed++;
        stats.readStreak = (stats.readStreak || 0) + 1;
        // Geçici sunucu hatası (5xx) kitabı 3 gün dışarıda bırakmaz
        if (res || softFail.status < 500) (stats.badPend = stats.badPend || []).push(code);
        var why = res ? (parseEdit.why || '?') + '; başlık "' + (res.doc && res.doc.title ? clean(res.doc.title).slice(0, 50) : '-') + '", adres ' + String(res.url || '').replace(/^https?:\/\/[^/]+/, '').slice(0, 70)
          : 'sayfa açılmadı (HTTP ' + (softFail.status || '?') + ')';
        log('Kod ' + code + ': kitap bilgileri okunamadı (' + why + '), atlandı.');
        // Art arda çok kitap okunamıyorsa NadirKitap'ın genel durumu liste sayfasıyla denetlenir: liste okunuyorsa sorun
        // bu kitaplardadır (ör. kitap düzenleme sayfası açılmayan ürünler); aktarım durmadan sürer. Okunmuyorsa durulur.
        if (stats.readStreak >= 15) {
          stats.readStreak = 0;
          var hc = await nkGet(listPath('newest', 1));
          var hcRows = parseList(hc.doc, hc.url);
          if (!hcRows.length) hcRows = parseListLoose(hc.text || '', 0);
          stats.hcNoOk = (stats.hcNoOk || 0) + 1;
          if (!hcRows.length) {
            stats.badPend = [];
            throw new Fail('Art arda 15 kitap okunamadı ve NadirKitap Kitaplarım sayfası da okunamıyor; aktarım durduruldu. Biraz sonra "Kaldığı yerden devam et" ile sürdürün; sorun sürerse günlüğün ekran görüntüsünü yöneticiye gönderin.');
          }
          // Liste okunuyor ama 45 kitaptır hiçbiri okunamadıysa düzenleme sayfası genel olarak değişmiş/kısıtlanmış olabilir
          if (stats.hcNoOk >= 3) {
            stats.badPend = [];
            throw new Fail('Art arda ' + (15 * stats.hcNoOk) + ' kitabın bilgileri okunamadı ama Kitaplarım listesi okunuyor: NadirKitap kitap düzenleme sayfası değişmiş ya da kısıtlanmış olabilir. Aktarım durduruldu; günlüğün ekran görüntüsünü yöneticiye gönderin.');
          }
          log('NadirKitap çalışıyor; sorun bu kitaplarda. Okunamayanlar atlanıp aktarım sürdürülüyor.');
        }
        continue;
      }
      stats.readStreak = 0; stats.hcNoOk = 0;
      stats.readOk = (stats.readOk || 0) + 1;
      flushBad(stats);
      batch.push(item);
      if (batch.length >= per) {
        // Sunucu bir grubu (fotoğrafları) işlerken sonraki kitaplar NadirKitap'tan okunur: aynı anda en çok bir gönderim
        await settle();
        startFlush();
      }
    }
    } catch (e) {
      // Döngü hata verirse (durdurma, NadirKitap hatası) yoldaki gönderim bitmeden çıkılmaz: sunucu kilidi açık kalmasın
      if (pending) await pending;
      throw e;
    }
    await settle();
    await flush();
    flushBad(stats);
  }

  /* page yanıtındaki "missing" (sitede hiç olmayan kodlar); eski sunucu göndermezse unknown kullanılır */
  function missingSet(j, unknown) {
    var list = Array.isArray(j.missing) ? j.missing.map(String) : unknown;
    var m = {};
    list.forEach(function (c) { m[c] = 1; });
    return { map: m, count: list.length };
  }
  function photoNote(stats) {
    if (!stats.noPhoto) return '';
    return ' ' + stats.noPhoto + ' kitap fotoğrafsız (kapaksız) kaydedildi; fotoğrafları sitemize indirilemedi, sonraki aktarımda yeniden denenir.' +
      (stats.photoError ? ' Son hata: ' + stats.photoError : '');
  }

  /* ---------- 1) Satılanları düşür ---------- */
  function parseSold(doc, status) {
    var items = [];
    var divs = doc.querySelectorAll('div');
    for (var i = 0; i < divs.length; i++) {
      var d = divs[i];
      var sp = null;
      for (var ch = 0; ch < d.children.length; ch++) { if (d.children[ch].tagName === 'SPAN') { sp = d.children[ch]; break; } }
      if (!sp) continue;
      var own = '';
      for (var c = d.firstChild; c; c = c.nextSibling) if (c.nodeType === 3) own += c.nodeValue;
      if (!/Ürün Kodu\s*:/i.test(own)) continue;
      var code = clean(sp.textContent).replace(/\D/g, '');
      if (!code) continue;
      var itemBox = d.closest('.small') || d.closest('.col-12') || d.parentElement || d;
      var qm = /Miktar:\s*(\d+)/i.exec(clean(itemBox.textContent));
      var qty = qm ? Math.max(1, parseInt(qm[1], 10)) : 1;
      var order = '';
      var card = d.closest('.order-card');
      if (card) {
        var a = card.querySelector('a[href*="sipno="]');
        if (a) {
          var om = /[?&]sipno=([^&#]+)/.exec(a.getAttribute('href') || '');
          if (om) order = decodeURIComponent(om[1]).replace(/[^\w-]/g, '');
        }
      }
      items.push({ code: code, order: order, qty: qty, status: status });
    }
    return items;
  }
  function nextSoldPath(doc, curNum, filter, seen) {
    var as = doc.querySelectorAll('a[href]');
    var cand = null;
    for (var i = 0; i < as.length; i++) {
      var href = as[i].getAttribute('href') || '';
      if (!/banaozel_sattiklarim\.php/i.test(href)) continue;
      var u;
      try { u = new URL(href, NK_ROOT); } catch (e) { continue; }
      if (u.host !== location.host) continue;
      if (u.searchParams.get('filtre') && u.searchParams.get('filtre') !== filter) continue;
      var p = u.pathname + u.search;
      if (seen[p]) continue;
      var t = clean(as[i].textContent);
      if (t === String(curNum + 1)) return p;
      if (!cand && /^(Sonraki|İleri|»|›|>)$/i.test(t)) cand = p;
    }
    return cand;
  }
  async function runSold() {
    var all = {};
    var total = 0;
    for (var f = 0; f < SOLD_FILTERS.length; f++) {
      var filter = SOLD_FILTERS[f];
      var path = '/banaozel_sattiklarim.php?filtre=' + filter;
      var seen = {};
      for (var pg = 1; pg <= SOLD_MAX_PAGES && path; pg++) {
        checkStop();
        progress((f + (pg - 1) / SOLD_MAX_PAGES) / SOLD_FILTERS.length, 'Sattıklarım okunuyor: ' + filter + (pg > 1 ? ' (sayfa ' + pg + ')' : ''));
        seen[path] = 1;
        var res = await nkGet(path);
        var items = parseSold(res.doc, filter);
        items.forEach(function (it) {
          var k = it.order + '|' + it.code + '|' + it.status;
          // Aynı satır ikinci kez görülürse (sayfalar arası kayma) adet toplanmaz: NadirKitap'ta bir ürün siparişe
          // tek satır olarak girer, adet "Miktar" ile gelir.
          if (all[k]) all[k].qty = Math.max(all[k].qty, it.qty); else { all[k] = it; total++; }
        });
        log(filter + (pg > 1 ? ' s.' + pg : '') + ': ' + items.length + ' ürün');
        path = nextSoldPath(res.doc, pg, filter, seen);
      }
    }
    var list = Object.keys(all).map(function (k) { return all[k]; });
    if (!list.length) {
      progress(1, 'Bitti');
      say('Sattıklarım sayfalarında (iptaller hariç) satılan ürün bulunamadı.', 'ok');
      return;
    }
    progress(0.95, 'Siteye gönderiliyor (' + list.length + ' ürün)…');
    var sum = { dropped: 0, decremented: 0, already: 0, unknown: 0 }, lastMsg = '', recheck = [];
    for (var i = 0; i < list.length; i += 1000) {
      var j = await api({ op: 'sold', items: list.slice(i, i + 1000) });
      ['dropped', 'decremented', 'already', 'unknown'].forEach(function (k) { sum[k] += +j[k] || 0; });
      (j.recheck || []).forEach(function (c) { c = String(c); if (recheck.indexOf(c) < 0) recheck.push(c); });
      lastMsg = j.message || '';
    }
    log('Satıştan kaldırılan: ' + sum.dropped + (recheck.length ? ', stoğu denetlenecek: ' + recheck.length : ''));
    var chk = recheck.length ? await recheckStock(recheck) : null;
    progress(1, 'Bitti');
    var msg = lastMsg && list.length <= 1000 ? lastMsg
      : ('Tamam. ' + sum.dropped + ' kitap satıştan kaldırıldı, ' + sum.already + ' zaten işlenmişti, ' + sum.unknown + ' sitede yok.');
    if (chk) {
      msg += ' Çok stoklu kitaplar: ' + chk.updated + ' kitabın stoğu NadirKitap\'taki güncel stokla eşitlendi' +
        (chk.gone ? ', ' + chk.gone + ' kitap NadirKitap\'ta satışta görünmediği için sitede stoğu 0 yapıldı' : '') +
        (chk.unsure ? ', ' + chk.unsure + ' kitabın stoğu okunamadı ("Tüm mağazayı eşitle" ile düzelir)' : '') + '.';
    }
    say(msg, 'ok');
  }

  /* Çok stoklu satılan kitaplar: stok, sipariş sayılarak düşülmez (geçmiş siparişler NadirKitap stoğunda zaten düşülmüş
     olur); kitabın NadirKitap'taki güncel stoğu Kitaplarım'dan Ürün Kodu aramasıyla okunur ve page ile siteye yazılır. */
  async function recheckStock(codes) {
    var out = { updated: 0, gone: 0, unsure: 0 }, rows = [];
    async function send() {
      if (!rows.length) return;
      var j = await api({ op: 'page', mode: 'new', runId: '', page: 1, totalPages: 1, rows: rows });
      out.updated += +j.updated || 0;
      rows = [];
    }
    for (var i = 0; i < codes.length; i++) {
      checkStop();
      progress(0.95 + 0.05 * i / codes.length, 'Stok denetleniyor: ' + (i + 1) + ' / ' + codes.length);
      var res = await nkGet(codePath(codes[i]));
      var found = parseList(res.doc, res.url);
      var row = null;
      for (var k = 0; k < found.length; k++) if (found[k].code === codes[i]) { row = found[k]; break; }
      if (row) {
        rows.push({ code: row.code, price: row.price, stock: row.stock, shelf: row.shelf });
      } else if (!found.length && res.doc.querySelector('form[name="kitaplistem"]') && res.doc.getElementById('totalItems') && listTotalItems(res.doc) === 0) {
        // Arama sonuç vermedi: kitap NadirKitap'ta satışta değil (tüm adetler satıldı). Sitede satın alınamasın.
        rows.push({ code: codes[i], price: '', stock: 0, shelf: '' });
        out.gone++;
      } else {
        out.unsure++;
        log('Kod ' + codes[i] + ': NadirKitap stoğu okunamadı.');
      }
      if (rows.length >= 100) await send();
    }
    await send();
    return out;
  }

  /* ---------- 2) Yeni kitapları aktar ---------- */
  async function runNew() {
    var maxPages = Math.max(1, parseInt(conf.maxPagesNew, 10) || 40);
    var stats = { saved: 0, failed: 0, updated: 0 };
    var totalPages = 1;
    for (var page = 1; page <= maxPages && page <= totalPages; page++) {
      checkStop();
      progress((page - 1) / Math.min(maxPages, totalPages), 'Kitaplarım sayfa ' + page + ' okunuyor…');
      var res = await nkGet(listPath('newest', page));
      var rows = parseList(res.doc, res.url);
      if (page === 1) totalPages = listTotalPages(res.doc, rows.length);
      if (!rows.length) { log('Sayfa ' + page + ': kitap yok.'); break; }
      var j = await api({ op: 'page', mode: 'new', runId: '', page: page, totalPages: totalPages, rows: rows.slice(0, 100) });
      stats.updated += +j.updated || 0;
      var unknown = (j.unknown || []).map(String);
      var ms = missingSet(j, unknown);
      log('Sayfa ' + page + ': ' + rows.length + ' kitap, ' + ms.count + ' yeni, ' + (unknown.length - ms.count) + ' kapaksız, ' + (+j.updated || 0) + ' güncellendi.');
      if (!unknown.length) break;
      var rowMap = {};
      rows.forEach(function (r) { rowMap[r.code] = r; });
      progress((page - 0.5) / Math.min(maxPages, totalPages), 'Sayfa ' + page + ': ' + unknown.length + ' kitabın bilgileri okunuyor…');
      await importBooks(unknown, rowMap, '', stats, ms.map, function (i, n) {
        progress((page - 1 + (i + 1) / n) / Math.min(maxPages, totalPages), 'Sayfa ' + page + ': kitap ' + (i + 1) + ' / ' + n + ' okunuyor…');
      });
      // Sayfada sitede olmayan kitap kalmadıysa daha eski sayfalara inilmez (yalnızca kapaksızlar varsa da)
      if (!ms.count) break;
      if (page === maxPages && page < totalPages) log('En çok ' + maxPages + ' sayfa okunur; daha eskiler için "Tüm mağazayı eşitle"yi kullanın.');
    }
    progress(1, 'Bitti');
    say('Tamam. ' + stats.saved + ' kitap siteye aktarıldı, ' + stats.updated + ' kitabın fiyat/stoğu güncellendi.' + (stats.failed ? ' ' + stats.failed + ' kitap aktarılamadı (günlüğe bakın).' : '') + photoNote(stats), stats.noPhoto || stats.failed ? 'info' : 'ok');
  }

  /* ---------- 3) Tüm mağazayı eşitle ---------- */
  async function runFull(resume) {
    var key = progKey();
    var st = resume ? lsGet(key) : null;
    var first = null;
    // Uzun süre önce başlamış yarım eşitleme de sürdürülür (aktarılan kitaplar kaybolmaz). Satılanların belirlenmesi
    // için sunucu bütün sayfaların 12 saat içinde görülmesini ister; o koşul tutmazsa sunucu hiçbir kitabı düşürmez.
    // Sunucu satılanları ancak bütün sayfalar 12 saat içinde görüldüyse belirler: daha eski yarım eşitleme sürdürülürse
    // hiçbir zaman "tamam" olamaz (Kuş Ene: 90/194). Böylesi baştan başlatılır; aktarılmış kitaplar sitede kalır,
    // yeniden okunan sayfalarda yalnızca fiyat/stok denetlenir.
    // Tarama bitmiş, yalnızca kitap aktarımı yarım kaldıysa (st.finished) ne zaman olursa olsun sürdürülür.
    if (st && !st.finished && (!st.started || Date.now() - st.started > 11 * 3600000)) {
      log('Yarım kalan eşitleme ' + (st.started ? fmtMin(Date.now() - st.started) + ' önce' : 'uzun süre önce') + ' başlamış; satılanların belirlenebilmesi için baştan başlatılıyor (aktarılmış kitaplar sitede kalır).');
      lsDel(key);
      st = null;
    }
    if (!st) {
      // NadirKitap Kitaplarım yalnızca newest / name_asc / price_asc / rating_desc sıralamalarını sunar ("en eski" yok):
      // "en yeni" kullanılır. Tarama sırasında satılan/silinen kitaplar sonraki sayfaları öne kaydırır; bu, toplam ürün
      // sayısının azalmasından anlaşılır ve bir önceki sayfa yeniden okunur (aşağıda).
      var sort = 'newest';
      progress(null, 'Kitaplarım okunuyor…');
      var res = await nkGet(listPath(sort, 1));
      var rows = parseList(res.doc, res.url);
      var totalPages = listTotalPages(res.doc, rows.length);
      if (!rows.length) { say('Kitaplarım sayfasında kitap bulunamadı.', 'info'); progress(1, 'Bitti'); return; }
      var est = totalPages * (avgDelay() + 2000); // bekleme + NadirKitap ve site yanıtı
      if (!confirm('Tüm mağaza eşitlenecek: ' + totalPages + ' sayfa. Sayfaların taranması yaklaşık ' + fmtMin(est) +
        ' sürer; siteye yeni eklenecek kitaplar tarama bittikten sonra aktarılır (kitap başına birkaç saniye).\n\nBu sırada bu sekmeyi kapatmayın, başka sayfaya geçmeyin; bilgisayar uyku moduna girmesin. İstediğiniz zaman "Durdur" deyip sonra kaldığınız yerden devam edebilirsiniz.\n\nBaşlansın mı?')) {
        say('Eşitleme başlatılmadı.', 'info');
        progWrap.style.display = 'none';
        return;
      }
      var rs = await api({ op: 'run_start', mode: 'full' });
      st = { runId: String(rs.runId || ''), sort: sort, page: 1, totalPages: totalPages, total: 0, saved: 0, updated: 0, started: Date.now(), items: listTotalItems(res.doc),
        listed: listedCount(res.doc), perPage: rows.length };
      lsSet(key, st);
      first = { doc: res.doc, url: res.url, rows: rows };
      log('Eşitleme başladı: ' + totalPages + ' sayfa.');
    } else if (st.finished) {
      log('Kaldığı yerden devam: ' + (st.queue || []).length + ' kitap aktarılacak');
    } else {
      log('Kaldığı yerden devam: sayfa ' + st.page + ' / ' + st.totalPages);
    }
    var stats = { saved: 0, failed: 0, updated: 0 };
    /* Bir liste sayfasını sunucuya gönderir; sitede olmayan/kapaksız kitaplar aktarım kuyruğuna alınır. Kitaplar tarama
       bittikten sonra aktarılır: sayfa taraması kısa sürer (sunucu satılanları ancak bütün sayfalar 12 saat içinde
       görüldüyse belirler) ve binlerce kitabın aktarımı taramayı günlerce uzatmaz (Kuş Ene: 3 gün). */
    async function sendPage(page, rows, merge) {
      var j = await api({ op: 'page', mode: 'full', runId: st.runId, page: page, totalPages: st.totalPages, rows: rows.slice(0, 100), merge: !!merge });
      stats.updated += +j.updated || 0;
      var unknown = (j.unknown || []).map(String);
      if (unknown.length) {
        var miss = missingSet(j, unknown).map, rowMap = {};
        rows.forEach(function (r) { rowMap[r.code] = r; });
        st.queue = st.queue || [];
        var inQ = {};
        st.queue.forEach(function (q) { inQ[q.code] = 1; });
        var added = 0, bad = badMap();
        unknown.forEach(function (c) {
          if (inQ[c]) return;
          if (bad[c]) { st.badSeen = st.badSeen || {}; if (!st.badSeen[c]) { st.badSeen[c] = 1; st.badSkipped = (+st.badSkipped || 0) + 1; } return; }
          inQ[c] = 1; added++;
          var r0 = rowMap[c];
          // Yalnızca aktarımın kullandığı alanlar saklanır (tarayıcı belleği sınırlı; binlerce kitap sığsın)
          st.queue.push({ code: c, miss: miss[c] ? 1 : 0, row: r0 ? { code: c, image: r0.image || '', url: r0.url || '' } : null });
        });
        if (added) log('Sayfa ' + page + ': ' + added + ' yeni/eksik kitap aktarım sırasına alındı (tarama bitince aktarılacak).');
      } else if (j.updated) {
        log('Sayfa ' + page + ': ' + j.updated + ' kitap güncellendi.');
      }
    }
    var recoveries = 0;
    while (st.page <= st.totalPages) {
      checkStop();
      var page = st.page;
      try {
        await fullPage(page);
        recoveries = 0;
      } catch (e) {
        // Bağlantı/sunucu sorunu: sayfa ilerlemediği için 2 dakika sonra aynı sayfadan kendiliğinden sürdürülür
        // (aktarılmış kitaplar yeniden okunmaz). NadirKitap engeli, oturum ya da anahtar sorunu beklenmeden bildirilir.
        if (!(e instanceof Fail) || (e.kind !== 'net' && e.kind !== 'server') || recoveries >= 3) throw e;
        recoveries++;
        first = null;
        var waitTxt = e.empty ? '30 saniye' : '2 dakika';
        log('Sayfa ' + page + ' yarım kaldı (' + e.message.slice(0, 80) + '). ' + waitTxt + ' sonra kaldığı yerden sürdürülecek (' + recoveries + '/3).');
        progress((page - 1) / st.totalPages, (e.empty ? 'Boş sayfa' : 'Bağlantı sorunu') + '; ' + waitTxt + ' sonra sayfa ' + page + '\'den sürdürülecek…');
        await sleep(e.empty ? 30000 : 120000);
      }
    }
    async function fullPage(page) {
      progress((page - 1) / st.totalPages, 'Tarama (1/2): sayfa ' + page + ' / ' + st.totalPages + ' · aktarılacak ' + ((st.queue || []).length) + ' kitap');
      var pr, r2 = null;
      if (first) { pr = first; first = null; }
      else {
        r2 = await nkGet(listPath(st.sort, page));
        pr = { doc: r2.doc, url: r2.url, rows: parseList(r2.doc, r2.url) };
        if (!pr.rows.length) {
          var loose = parseListLoose(r2.text || '', +st.perPage || 0);
          if (loose.length) { log('Sayfa ' + page + ' olağan yolla okunamadı; yedek yolla ' + loose.length + ' ürün kodu okundu.'); pr.rows = loose; pr.loose = true; }
        }
        // Toplam sayfa yalnızca büyütülür (NadirKitap'ın sayfa seçicisi fazla gösterebilir; liste sonu aşağıda boş
        // sayfayla anlaşılır). Küçültmek, okunmamış sayfaları "kapsandı" saydırıp satılmamış kitapları aday yapabilirdi.
        var tp = listTotalPages(r2.doc, pr.rows.length);
        if (tp > st.totalPages && pr.rows.length && !pr.loose) st.totalPages = tp;
      }
      if (!pr.rows.length) {
        // Boş sayfa: başka sıralamayla aynı sayfa okunur. O da boşsa liste bitti; doluysa NadirKitap bu sayfayı boş
        // gönderdi (Kuş Ene: 178. sayfa) — "bitti" sayılmaz.
        var altSort = st.sort === 'name_asc' ? 'newest' : 'name_asc';
        var alt = await nkGet(listPath(altSort, page));
        var altRows = parseList(alt.doc, alt.url);
        if (!altRows.length) altRows = parseListLoose(alt.text || '', +st.perPage || 0);
        // Menüdeki "Listelediğim Ürünler (N)" sayısına göre buraya kadar okunan ürün belirgin biçimde azsa liste bitmiş
        // sayılmaz (iki sıralama birden boş gelse de): okunmamış sayfalar "kapsandı" sayılıp satılmamış kitaplar aday olmasın
        var known = listedCount(r2 ? r2.doc : alt.doc) || +st.listed || 0;
        var per = +st.perPage || (page > 1 && +st.total > 0 ? Math.round(+st.total / (page - 1)) : 0); // eski sürümün kaydında sayfa boyu yok
        var shortOfCount = known > 0 && per > 0 && (page - 1) * per < known - per;
        // Liste p. sayfadan önce bitmiş sayılabilir mi: okunan ürün menüdeki sayıdan en çok iki sayfa eksik
        // (menü sayısı listede görünmeyen birkaç ürünü de sayabiliyor; ortadaki geçici boş sayfa bu sınırı geçmez)
        // Menü sayısı ya da sayfa boyu bilinmiyorsa hiçbir boş sayfa liste sonuna katılmaz (kapalı kalır).
        var nearCount = function (p) { return known > 0 && per > 0 && (p - 1) * per >= known - 2 * per && +st.total >= known - 2 * per; };
        // Boşluk gerçek bir boş liste sayfası mı: oturum açık, liste formu ve menü sayısı var (kısıtlanmış/eksik yanıt değil)
        var realEmpty = function (res) { return !!(res && res.doc && res.doc.querySelector('form[name="kitaplistem"]') && listedCount(res.doc) > 0); };
        if (altRows.length || shortOfCount) {
          st.emptyFails = st.emptyFails || {};
          st.emptyFails[page] = (+st.emptyFails[page] || 0) + 1;
          lsSet(key, st);
          log('Sayfa ' + page + ' boş geldi ama ' + (altRows.length ? (altSort === 'name_asc' ? 'ada göre' : 'en yeni') + ' sıralamada ' + altRows.length + ' ürün var'
            : 'mağazada ' + known + ' ürün görünüyor, şimdiye kadar yaklaşık ' + ((page - 1) * per) + ' okundu') + ' (deneme ' + st.emptyFails[page] + '). Tanı: ' + (r2 ? pageDiag(r2) : '-'));
          if (st.emptyFails[page] >= 4) {
            // Sürekli boş gelen sayfa atlanır: kapsam eksik kalır (sunucu hiçbir kitabı satılmış saymaz), aktarım sürer.
            // İki sıralamada da boşsa not edilir: ardından gelen sayfa da boşsa liste aslında burada bitmiştir (aşağıda).
            log('Sayfa ' + page + ' okunamadığı için atlandı; ' + (altRows.length ? 'bu eşitlemede satılan kitaplar belirlenmeyecek. Günlüğün ekran görüntüsünü yöneticiye gönderin.' : 'sonraki sayfa da boşsa liste burada bitmiş sayılır.'));
            st.skipped = (st.skipped || []).concat([page]);
            if (!altRows.length && realEmpty(alt) && (!r2 || realEmpty(r2))) st.bothEmpty = (st.bothEmpty || []).concat([page]);
            st.page = page + 1;
            lsSet(key, st);
            // Sayfa seçicisinin gösterdiği son sayfaydı: sonraki sayfa da okunur; o da boşsa liste burada bitmiş sayılır (aşağıda)
            if (page >= st.totalPages && (st.bothEmpty || []).indexOf(page) >= 0 && nearCount(page)) st.totalPages = page + 1;
            lsSet(key, st);
            return;
          } else {
            var ef = new Fail('NadirKitap ' + page + '. sayfayı boş gönderdi. Yeniden denenecek.', 'server');
            ef.empty = true; // bağlantı kesintisi değil: kısa bekleyip yeniden denenir
            throw ef;
          }
        } else {
          log('Sayfa ' + page + ' boş; liste sona erdi.');
        }
        // Hemen önceki sayfalar da iki sıralamada boş geldiği için atlandıysa liste onlardan önce bitmiştir: menüdeki
        // "Listelediğim Ürünler" sayısı listede görünmeyen ürünleri de sayabiliyor (Kuş Ene: menü 4858, son sayfa 193).
        var endAt = page;
        var both = (st.bothEmpty || []).map(Number);
        while (endAt > 2 && both.indexOf(endAt - 1) >= 0 && nearCount(endAt - 1)) endAt--;
        if (endAt < page) {
          log('Sayfa ' + endAt + (endAt < page - 1 ? '–' + (page - 1) : '') + ' iki sıralamada da boştu ve ardından liste bitti: son sayfa ' + (endAt - 1) + '.');
          st.skipped = (st.skipped || []).filter(function (x) { return +x < endAt; });
          page = endAt;
        }
        if (page > 1) {
          // Gerçek son sayfa sunucuya bildirilir (kapsam hesabı NadirKitap'ın fazla gösterdiği toplamla eksik kalmasın).
          // merge: sunucu o sayfanın önceden görülen kodlarını korur; yeniden okuma boş gelse de toplam güncellenir.
          st.totalPages = page - 1;
          var rl = await nkGet(listPath(st.sort, page - 1));
          var lastRows = parseList(rl.doc, rl.url);
          if (!lastRows.length) lastRows = parseListLoose(rl.text || '', +st.perPage || 0);
          await sendPage(page - 1, lastRows, true);
        }
        st.page = st.totalPages + 1;
        return;
      }
      if (!pr.loose && pr.rows.length > (+st.perPage || 0)) st.perPage = pr.rows.length;
      st.lastRows = pr.rows.length;
      // Kayma denetimi: toplam ürün sayısı önceki okumadan bu yana azaldıysa önceki sayfalarda kitap satılmış/silinmiş
      // olabilir; bu sayfanın ilk kitapları önceki sayfaya kaymış ve hiç okunmamış olur. Önceki sayfa yeniden okunur ve
      // sunucuda o sayfanın daha önce görülen kodlarıyla birleştirilir (merge).
      var items = listTotalItems(pr.doc);
      if (page > 1 && items > 0 && +st.items > 0 && items < +st.items) {
        checkStop();
        log('Toplam ürün ' + st.items + ' → ' + items + ': sayfa ' + (page - 1) + ' kayma için yeniden okunuyor.');
        var rb = await nkGet(listPath(st.sort, page - 1));
        var prevRows = parseList(rb.doc, rb.url);
        if (!prevRows.length) prevRows = parseListLoose(rb.text || '', +st.perPage || 0);
        if (prevRows.length) await sendPage(page - 1, prevRows, true);
      }
      if (items > 0) st.items = items;
      await sendPage(page, pr.rows, false);
      st.total += pr.rows.length;
      st.page = page + 1;
      st.saved = (st.saved || 0) + stats.saved; stats.saved = 0;
      st.noPhoto = (st.noPhoto || 0) + (stats.noPhoto || 0); stats.noPhoto = 0;
      if (stats.photoError) st.photoError = stats.photoError;
      st.updated = (st.updated || 0) + stats.updated; stats.updated = 0;
      lsSet(key, st);
    }
    if (!st.finished) {
      progress(1, 'Eşitleme tamamlanıyor…');
      var fin = await api({ op: 'run_finish', runId: st.runId, total: st.total, error: '' });
      st.finished = { message: String(fin.message || ''), candidates: +fin.candidates || 0 };
      st.queueTotal = (st.queue || []).length;
      lsSet(key, st);
      log('Sayfa taraması bitti' + (st.queueTotal ? '; ' + st.queueTotal + ' kitap aktarılacak.' : '.') +
        (+st.badSkipped ? ' Son 3 günde bilgileri okunamayan ' + st.badSkipped + ' kitap bu kez denenmeyecek.' : ''));
      // Taramanın sonucu (satılanlar belirlendi mi) aktarım beklenmeden gösterilir
      if (st.queueTotal && fin.message) say(String(fin.message) + ' Şimdi sıradaki kitaplar aktarılıyor; satılanları bu sırada onaylayabilirsiniz.', fin.complete ? 'ok' : 'info');
    }
    // Aktarım: kuyruk küçük gruplarla işlenir, her gruptan sonra kaydedilir ("Kaldığı yerden devam et" ile sürer)
    var qTotal = +st.queueTotal || (st.queue || []).length, recov = 0;
    while (st.queue && st.queue.length) {
      checkStop();
      var chunk = st.queue.slice(0, 10), rowMap = {}, missMap = {};
      chunk.forEach(function (q) { if (q.row) rowMap[q.code] = q.row; if (q.miss) missMap[q.code] = 1; });
      var done0 = qTotal - st.queue.length;
      try {
        await importBooks(chunk.map(function (q) { return q.code; }), rowMap, st.runId, stats, missMap, function (i) {
          progress((done0 + i) / Math.max(1, qTotal), 'Aktarım (2/2): kitap ' + (done0 + i + 1) + ' / ' + qTotal + ' · aktarılan ' + ((st.saved || 0) + stats.saved) + ' kitap');
        });
        recov = 0;
      } catch (e) {
        // Gruptan sunucuya ulaşmış kitaplar sıradan çıkarılır: yeniden okunmaz, iki kez sayılmaz
        var dn = stats.done || {};
        st.queue = st.queue.filter(function (q) { return !dn[q.code]; });
        stats.done = {};
        st.saved = (st.saved || 0) + stats.saved; stats.saved = 0;
        lsSet(key, st);
        if (!(e instanceof Fail) || (e.kind !== 'net' && e.kind !== 'server') || recov >= 3) throw e;
        recov++;
        log('Kitap aktarımı yarım kaldı (' + e.message.slice(0, 80) + '). 2 dakika sonra sürdürülecek (' + recov + '/3).');
        await sleep(120000);
        continue;
      }
      st.queue = st.queue.slice(chunk.length);
      stats.done = {};
      st.saved = (st.saved || 0) + stats.saved; stats.saved = 0;
      st.noPhoto = (st.noPhoto || 0) + (stats.noPhoto || 0); stats.noPhoto = 0;
      if (stats.photoError) st.photoError = stats.photoError;
      lsSet(key, st);
    }
    var fin2 = st.finished, after = '';
    if (+st.queueTotal > 0) {
      // Aktarımdan sonra kodsuz kitaplar artık değerlendirilebilir (tarama sırasında sitede olmayan kitaplar bekletiyordu)
      try {
        var sm = await api({ op: 'summary' });
        if (sm && sm.complete && +sm.uncoded > 0) after = ' NadirKitap kodu olmayan ve NadirKitap\'ta karşılığı bulunmayan ' + sm.uncoded + ' kitap "Satılanları Düşür" bölümünde ayrı listelendi; kaldırılacakları seçebilirsiniz.';
      } catch (e) { /* özet alınamazsa ana mesaj yeter */ }
    }
    lsDel(key);
    progress(1, 'Bitti');
    // Sunucu mesajı adayları zaten anlatıyorsa aday sayısı yinelenmez
    var extra = fin2.candidates > 0 && fin2.message.indexOf(fin2.candidates + ' kitap') < 0 ? ' NadirKitap\'ta artık görünmeyen ' + fin2.candidates + ' kitap Satıcı Paneli\'nde onayınızı bekliyor.' : '';
    say((fin2.message || ('Eşitleme bitti: ' + st.total + ' kitap denetlendi, ' + (st.saved || 0) + ' kitap aktarıldı.')) + extra +
      ' (' + st.total + ' kitap denetlendi, ' + (st.saved || 0) + ' kitap aktarıldı, ' + (st.updated || 0) + ' güncellendi.)' + photoNote({ noPhoto: st.noPhoto, photoError: st.photoError }) + after, 'ok');
  }

  /* ---------- Çalıştırıcı ---------- */
  async function start(name, fn) {
    if (running || !store) return;
    stopFlag = false;
    nkCount = 0;
    setBusy(true);
    say('');
    log(name + ' başladı.');
    try {
      await fn();
      log(name + ' bitti.');
      refreshStoreLine();
    } catch (e) {
      if (e && e.kind === 'stop') {
        say('Durduruldu.' + (name === 'Tüm mağazayı eşitle' || name === 'Devam' ? ' "Kaldığı yerden devam et" ile sürdürebilirsiniz.' : ''), 'info');
        log('Durduruldu.');
      } else if (e instanceof Fail) {
        say(e.message, 'error');
        log('Hata: ' + e.message.slice(0, 120));
        if (e.kind === 'token') { store = null; }
      } else {
        say('Beklenmeyen bir hata oluştu: ' + String(e && e.message || e), 'error');
        log('Hata: ' + String(e && e.message || e).slice(0, 120));
      }
    } finally {
      aborters = [];
      setBusy(false);
      refreshResume();
    }
  }
  bSold.addEventListener('click', function () { start('Satılanları düşür', runSold); });
  bNew.addEventListener('click', function () { start('Yeni kitapları aktar', runNew); });
  bFull.addEventListener('click', function () {
    if (running) return;
    var p = lsGet(progKey());
    if (p && p.runId && p.page >= 1) {
      if (!confirm('Yarım kalmış bir eşitleme var (' + (p.finished ? 'tarama bitti, ' + (p.queue || []).length + ' kitap aktarılmayı bekliyor' : 'sayfa ' + p.page + ' / ' + p.totalPages) + '). Baştan başlamak için yarım kalan silinsin mi?\n\n"İptal" derseniz hiçbir şey değişmez; "Kaldığı yerden devam et" düğmesini kullanabilirsiniz.')) return;
      lsDel(progKey());
    }
    start('Tüm mağazayı eşitle', function () { return runFull(false); });
  });
  bResume.addEventListener('click', function () { start('Devam', function () { return runFull(true); }); });

  /* İşten sonra mağaza satırındaki kitap sayısını tazeler (hata olursa sessizce geçilir) */
  function refreshStoreLine() {
    api({ op: 'hello' }).then(function (j) {
      if (j && j.store && store) {
        store.bookCount = j.store.bookCount;
        storeLine.textContent = 'Mağaza: ' + (store.name || '—') + (store.bookCount != null ? ' · sitede ' + store.bookCount + ' kitap' : '');
      }
    }).catch(function () { /* yok say */ });
  }

  async function hello() {
    setBusy(false);
    storeLine.textContent = 'Kitapların Efendisi\'ne bağlanılıyor…';
    stopFlag = false;
    try {
      var j = await api({ op: 'hello' });
      store = j.store || {};
      if (Array.isArray(j.delayMs) && j.delayMs.length === 2) conf.delayMs = j.delayMs;
      if (j.maxPagesNew) conf.maxPagesNew = j.maxPagesNew;
      if (j.booksPerRequest) conf.booksPerRequest = j.booksPerRequest;
      storeLine.textContent = 'Mağaza: ' + (store.name || '—') + (store.bookCount != null ? ' · sitede ' + store.bookCount + ' kitap' : '');
      say('');
    } catch (e) {
      store = null;
      storeLine.textContent = 'Bağlantı kurulamadı.';
      say(e && e.message ? e.message : 'Kitapların Efendisi sitesine bağlanılamadı.', 'error');
    }
    setBusy(false);
    refreshResume();
  }

  W.__YNC_APP = {
    show: function (newCfg) {
      host.style.display = 'block';
      if (!host.isConnected) (document.body || document.documentElement).appendChild(host);
      var changed = false;
      if (newCfg && newCfg.t && String(newCfg.t) !== TOKEN) { TOKEN = String(newCfg.t); changed = true; }
      if (newCfg && newCfg.b) BASE = String(newCfg.b).replace(/\/+$/, '');
      if (!running && (changed || !store)) hello(); else refreshResume();
    }
  };

  hello();
})();
