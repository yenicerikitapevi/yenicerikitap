/*
 * nk/aktar.js uçtan uca dayanıklılık testi (Playwright, sahte NadirKitap + sahte site API'si; ağa çıkmaz).
 * Çalıştırma: node tests/nk_aktar_e2e.js
 * Zamanlayıcılar 100 kat hızlandırılır. Denenen arızalar: API isteğinin asılı kalması (zaman aşımı), JSON olmayan 502,
 * belirli bir kitapta sürekli sunucu hatası (toplu → tek tek), NadirKitap düzenleme sayfası 404 (o kitap atlanır),
 * NadirKitap liste sayfası 502 (yeniden denenir), sayfa isteğinde bağlantı kopması (2 dk sonra kendiliğinden sürdürme).
 */
'use strict';
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'nk', 'aktar.js'), 'utf8');
const PAGES = 3, PER = 4;
const codes = [];
for (let p = 1; p <= PAGES; p++) for (let i = 0; i < PER; i++) codes.push(String(700000 + p * 10 + i));
const BAD = codes[5];       // sunucu bu kitapta hep SERVER döner
const GONE = codes[9];      // düzenleme sayfası 404
const SLOW = codes[1];      // bu kitabı içeren kitap gönderimine sunucu hiç yanıt vermez (zaman aşımı → tek tek → atlanır)
const HANG = codes[10];     // düzenleme sayfası bir kez askıda kalır (60 sn zaman aşımı → yeniden denenir)

let fails = 0;
function check(c, m) { console.log((c ? 'OK   ' : 'FAIL ') + m); if (!c) fails++; }

function listHtml(page) {
  let rows = '';
  for (let i = 0; i < PER; i++) {
    const c = codes[(page - 1) * PER + i];
    rows += `<tr><td><input class="item-checkbox" name="delkits[]" value="${c}"></td><td><img src="https://static.nadirkitap.com/fotograf/1/2/Kitap_2023010112345${c}.jpg"><h6>Kitap ${c}</h6><strong>Raf Kodu: R${c}</strong><strong>Stok: 1</strong></td><td>100 TL</td></tr>`;
  }
  return `<html><head><meta charset="utf-8"></head><body><a href="?cikis=1">Çıkış</a><span id="totalItems">Toplam ${codes.length} ürün</span><input id="sayfaGit" max="${PAGES}"><form name="kitaplistem"><table>${rows}</table></form></body></html>`;
}
function editHtml(c) {
  return `<html><head><meta charset="utf-8"></head><body><a href="?cikis=1">Çıkış</a><form name="ekle"><input name="kid" value="${c}"><input name="ad" value="Kitap ${c}"><input name="yazar" value="Yazar"><input name="fiyat" value="100"><input name="miktar" value="1"><input name="kucuk_Resim" value="1/2/Kitap_${c}.jpg"></form></body></html>`;
}

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const server = { saved: {}, pageCalls: {}, booksCalls: 0, finished: null, hangOnce: true, html502Once: true, dropPage3: 9 };
  const nk = { list3fail: 1, hangOnce: true };

  await page.addInitScript(() => {
    const o = window.setTimeout.bind(window);
    window.setTimeout = (f, ms, ...a) => o(f, ms >= 1000 ? ms / 100 : ms, ...a);
    window.confirm = () => true;
  });
  await page.route('https://www.nadirkitap.com/**', async (route) => {
    const u = new URL(route.request().url());
    if (u.pathname === '/banaozel_kitaplarim.php') {
      const p = +u.searchParams.get('page') || 1;
      if (p === 3 && nk.list3fail-- > 0) return route.fulfill({ status: 502, contentType: 'text/html', body: 'bad gateway' });
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: listHtml(p) });
    }
    if (u.pathname === '/banaozel_kitapekle.php') {
      const c = u.searchParams.get('kid');
      if (c === HANG && nk.hangOnce) { nk.hangOnce = false; return; }
      if (c === GONE) return route.fulfill({ status: 404, contentType: 'text/html', body: 'yok' });
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: editHtml(c) });
    }
    return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: '<html><body>NK</body></html>' });
  });
  const CORS = { 'access-control-allow-origin': 'https://www.nadirkitap.com', 'access-control-allow-headers': 'Content-Type, Authorization', 'access-control-allow-methods': 'POST, OPTIONS' };
  await page.route('https://site.test/**', async (route) => {
    const req = route.request();
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: CORS });
    const b = JSON.parse(req.postData() || '{}');
    const ok = (o) => route.fulfill({ status: 200, headers: { ...CORS, 'content-type': 'application/json' }, body: JSON.stringify({ ok: true, ...o }) });
    if (b.op === 'hello') return ok({ store: { name: 'Deneme', nkCode: '1', bookCount: Object.keys(server.saved).length }, delayMs: [2000, 3000], booksPerRequest: 5 });
    if (b.op === 'run_start') return ok({ runId: 'ynb_1_20260101_000000_abcdef' });
    if (b.op === 'page') {
      server.pageCalls[b.page] = (server.pageCalls[b.page] || 0) + 1;
      if (b.page === 2 && server.hangOnce) { server.hangOnce = false; return; } // yanıt hiç gelmez → zaman aşımı
      if (b.page === 3 && server.dropPage3-- > 0) return route.abort('connectionreset'); // 8 deneme biter → 2 dk sonra kendiliğinden sürdürme
      const unk = b.rows.map(r => r.code).filter(c => !server.saved[c]);
      return ok({ updated: 0, unknown: unk, missing: unk });
    }
    if (b.op === 'books') {
      server.booksCalls++;
      if (server.html502Once) { server.html502Once = false; return route.fulfill({ status: 502, headers: CORS, contentType: 'text/html', body: '<h1>502</h1>' }); }
      if (b.items.some(it => it.meta.sourceProductCode === SLOW)) return; // yanıt yok
      if (b.items.some(it => it.meta.sourceProductCode === BAD)) {
        return route.fulfill({ status: 500, headers: { ...CORS, 'content-type': 'application/json' }, body: JSON.stringify({ ok: false, code: 'SERVER', error: 'Sunucuda bir hata oluştu.' }) });
      }
      b.items.forEach(it => { server.saved[it.meta.sourceProductCode] = 1; });
      return ok({ saved: b.items.length, results: b.items.map(it => ({ code: it.meta.sourceProductCode, ok: true, photos: 1 })) });
    }
    if (b.op === 'run_finish') { server.finishedBeforeBooks = server.booksCalls === 0; server.finished = b; return ok({ message: 'Tam eşitleme bitti.', candidates: 0 }); }
    return route.fulfill({ status: 400, headers: CORS, body: '{}' });
  });

  await page.goto('https://www.nadirkitap.com/');
  await page.evaluate((src) => { window.__YNC = { t: 'ynk_test', b: 'https://site.test' }; (0, eval)(src); }, SRC);
  await page.waitForFunction(() => /Mağaza: Deneme/.test(document.querySelector('#ync-aktar-panel').shadowRoot.textContent));
  await page.evaluate(() => {
    const r = document.querySelector('#ync-aktar-panel').shadowRoot;
    [...r.querySelectorAll('button')].find(b => /Tüm mağazayı eşitle/.test(b.textContent)).click();
  });
  const t0 = Date.now();
  // Tarama run_finish ile biter; kitaplar ardından aktarılır ("Tüm mağazayı eşitle bitti." günlüğe düşene dek beklenir)
  const panelText = () => page.evaluate(() => document.querySelector('#ync-aktar-panel').shadowRoot.textContent);
  let seenText = '';
  for (let i = 0; i < 480; i++) { await page.waitForTimeout(500); const t = await panelText(); seenText += t; if (/eşitle bitti\.|Hata:/.test(t)) break; }
  check(server.finishedBeforeBooks === true, 'sayfa taraması kitap aktarımından önce bitti');
  const text = await page.evaluate(() => document.querySelector('#ync-aktar-panel').shadowRoot.textContent);
  console.log('--- panel ---\n' + text.replace(/\s+\n/g, '\n').slice(0, 1500) + '\n-------------');
  check(!!server.finished, 'eşitleme run_finish ile bitti (' + Math.round((Date.now() - t0) / 1000) + ' sn)');
  check(server.finished && server.finished.total === codes.length, 'bütün liste satırları denetlendi (' + (server.finished && server.finished.total) + ')');
  const expected = codes.filter(c => c !== BAD && c !== GONE && c !== SLOW);
  check(expected.every(c => server.saved[c]), 'sorunsuz bütün kitaplar kaydedildi (' + Object.keys(server.saved).length + '/' + expected.length + ')');
  check(!server.saved[BAD] && !server.saved[GONE] && !server.saved[SLOW], 'sorunlu üç kitap atlandı, aktarım durmadı');
  check(!!server.saved[HANG], 'askıda kalan NadirKitap sayfası yeniden okundu, kitap kaydedildi');
  check(server.pageCalls[2] >= 2, 'asılı kalan sayfa isteği zaman aşımıyla yeniden gönderildi');
  check(server.pageCalls[3] >= 10, 'bağlantısı kopan sayfa isteği denendi, sonra kendiliğinden sürdürüldü (' + server.pageCalls[3] + ' istek)');
  check(/kaldığı yerden sürdürülecek/.test(seenText), 'kendiliğinden sürdürme günlükte');
  check(/aktarılamadı/.test(seenText) || /okunamadı/.test(seenText), 'atlanan kitaplar günlükte');
  check(!/Hata:/.test(text), 'panelde durduran hata yok');

  await browser.close();
  console.log(fails ? fails + ' denetim BAŞARISIZ' : 'Tüm denetimler geçti');
  process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
