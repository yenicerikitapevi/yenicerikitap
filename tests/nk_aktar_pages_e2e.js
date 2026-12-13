/*
 * nk/aktar.js tam eşitleme: sayfa sayısı ve boş sayfa testi (Playwright, sahte NadirKitap + sahte site API'si; ağa çıkmaz).
 * Çalıştırma: node tests/nk_aktar_pages_e2e.js
 * Senaryolar:
 *   wrongpager — NadirKitap'ın sayfa seçicisi yanlış (50 sayfa), menüdeki "Listelediğim Ürünler (12)" doğru; 2. sayfanın
 *                satırları olağan yolla okunamıyor (yedek okuma). Beklenen: 3 sayfa okunur, eşitleme hatasız biter.
 *   emptymid   — "en yeni" sıralamasında 2. sayfa boş geliyor ama ada göre sıralamada dolu. Beklenen: "bitti" sayılmaz,
 *                hata bildirilir (eskiden "liste sona erdi" deyip eksik bitiyordu).
 *   realend    — menüdeki sayı satıştakilerden fazla (14); 4. sayfa iki sıralamada da boş. Beklenen: hatasız biter.
 */
'use strict';
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'nk', 'aktar.js'), 'utf8');
const PER = 4, PAGES = 3;
const codes = [];
for (let p = 1; p <= PAGES; p++) for (let i = 0; i < PER; i++) codes.push(String(700000 + p * 10 + i));

let fails = 0;
function check(c, m) { console.log((c ? 'OK   ' : 'FAIL ') + m); if (!c) fails++; }

function listHtml(sc, sort, page) {
  let rows = '';
  const empty = page > PAGES || (sc === 'emptymid' && sort === 'newest' && page === 2);
  if (!empty) {
    for (let i = 0; i < PER; i++) {
      const c = codes[(page - 1) * PER + i];
      const box = sc === 'wrongpager' && page === 2 ? `<input type="checkbox" name="delkits[]" value="${c}">` : `<input class="item-checkbox" name="delkits[]" value="${c}">`;
      rows += `<tr><td>${box}</td><td><h6>Kitap ${c}</h6><small>Kitap Ürün Kodu: ${c}</small><strong>Raf Kodu: R1</strong><strong>Stok: 1</strong></td><td>100 TL</td></tr>`;
    }
  }
  const listed = sc === 'realend' ? 14 : codes.length;
  const pager = sc === 'wrongpager' ? 50 : Math.ceil(listed / PER);
  return `<html><head><meta charset="utf-8"><title>Kitaplarım</title></head><body><a href="?cikis=1">Çıkış</a>` +
    `<a href="/banaozel_kitaplarim.php">Listelediğim Ürünler (${listed})</a><input id="sayfaGit" max="${pager}">` +
    `<form name="kitaplistem"><table>${rows}</table></form></body></html>`;
}

async function run(sc) {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const server = { pages: {}, totals: [], finished: null, listCalls: [] };
  await page.addInitScript(() => {
    const o = window.setTimeout.bind(window);
    window.setTimeout = (f, ms, ...a) => o(f, ms >= 1000 ? ms / 1000 : ms, ...a);
    window.confirm = () => true;
  });
  await page.route('https://www.nadirkitap.com/**', async (route) => {
    const u = new URL(route.request().url());
    if (u.pathname === '/banaozel_kitaplarim.php') {
      const p = +u.searchParams.get('page') || 1, sort = u.searchParams.get('sort') || 'newest';
      server.listCalls.push(sort + ':' + p);
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: listHtml(sc, sort, p) });
    }
    return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: '<html><body>NK</body></html>' });
  });
  const CORS = { 'access-control-allow-origin': 'https://www.nadirkitap.com', 'access-control-allow-headers': 'Content-Type, Authorization', 'access-control-allow-methods': 'POST, OPTIONS' };
  await page.route('https://site.test/**', async (route) => {
    const req = route.request();
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: CORS });
    const b = JSON.parse(req.postData() || '{}');
    const ok = (o) => route.fulfill({ status: 200, headers: { ...CORS, 'content-type': 'application/json' }, body: JSON.stringify({ ok: true, ...o }) });
    if (b.op === 'hello') return ok({ store: { name: 'Deneme', nkCode: '1', bookCount: codes.length }, delayMs: [2000, 3000], booksPerRequest: 5 });
    if (b.op === 'run_start') return ok({ runId: 'ynb_1_20260101_000000_abcdef' });
    if (b.op === 'page') {
      (server.pages[b.page] = server.pages[b.page] || []).push(...b.rows.map(r => r.code));
      server.totals.push(b.totalPages);
      return ok({ updated: 0, unknown: [], missing: [] }); // bütün kitaplar sitede: aktarım yok
    }
    if (b.op === 'run_finish') { server.finished = b; return ok({ message: 'Tam eşitleme bitti.', candidates: 0 }); }
    return route.fulfill({ status: 400, headers: CORS, body: '{}' });
  });
  await page.goto('https://www.nadirkitap.com/');
  await page.evaluate((src) => { window.__YNC = { t: 'ynk_test', b: 'https://site.test' }; (0, eval)(src); }, SRC);
  await page.waitForFunction(() => /Mağaza: Deneme/.test(document.querySelector('#ync-aktar-panel').shadowRoot.textContent));
  await page.evaluate(() => {
    const r = document.querySelector('#ync-aktar-panel').shadowRoot;
    [...r.querySelectorAll('button')].find(b => /Tüm mağazayı eşitle/.test(b.textContent)).click();
  });
  const txt = () => page.evaluate(() => document.querySelector('#ync-aktar-panel').shadowRoot.textContent);
  let text = '';
  for (let i = 0; i < 240; i++) {
    await page.waitForTimeout(250);
    text = await txt();
    if (server.finished || /Hata:/.test(text)) break;
  }
  await browser.close();
  return { server, text };
}

(async () => {
  let r = await run('wrongpager');
  const seen = Object.values(r.server.pages).flat();
  check(!!r.server.finished && !r.server.finished.error, 'wrongpager: eşitleme hatasız bitti');
  check(codes.every(c => seen.includes(c)), 'wrongpager: 12 kodun hepsi sunucuya gitti (2. sayfa yedek yolla)');
  check(r.server.totals.every(t => t === 3), 'wrongpager: sunucuya gerçek toplam sayfa (3) bildirildi (' + [...new Set(r.server.totals)].join(',') + ')');
  check(!r.server.listCalls.some(c => /:([4-9]|\d\d)$/.test(c)), 'wrongpager: 3. sayfadan sonrası istenmedi');
  check(/yedek yolla/.test(r.text), 'wrongpager: yedek okuma günlükte');

  r = await run('emptymid');
  check(!r.server.finished || !!r.server.finished.error, 'emptymid: boş orta sayfa eşitlemeyi "tamam" bitirmedi');
  check(/boş gönderdi/.test(r.text) && /Tanı:/.test(r.text), 'emptymid: hata ve tanı günlükte');
  check(!r.server.pages[3], 'emptymid: boş sayfanın ötesine "bitti" diye atlanmadı');

  r = await run('realend');
  check(!!r.server.finished && !r.server.finished.error, 'realend: menü sayısı fazla, son sayfa iki sıralamada boş: hatasız bitti');
  check(r.server.listCalls.includes('name_asc:4'), 'realend: ikinci sıralamayla doğrulandı');

  console.log(fails ? `\n${fails} denetim kaldı` : '\nTüm denetimler geçti');
  process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
