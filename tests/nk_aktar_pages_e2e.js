/*
 * nk/aktar.js tam eşitleme: sayfa sayısı ve boş sayfa testi (Playwright, sahte NadirKitap + sahte site API'si; ağa çıkmaz).
 * Çalıştırma: node tests/nk_aktar_pages_e2e.js
 * Senaryolar:
 *   wrongpager — NadirKitap'ın sayfa seçicisi yanlış (50 sayfa), menüdeki "Listelediğim Ürünler (12)" doğru; 2. sayfanın
 *                satırları olağan yolla okunamıyor (yedek okuma). Beklenen: 3 sayfa okunur, eşitleme hatasız biter.
 *   emptymid   — "en yeni" sıralamasında 2. sayfa boş geliyor ama ada göre sıralamada dolu. Beklenen: "bitti" sayılmaz
 *                (eskiden "liste sona erdi" deyip eksik bitiyordu); 4 denemeden sonra o sayfa atlanır, 3. sayfa okunur.
 *   bothempty  — 2. sayfa iki sıralamada da boş ama menüye göre daha 8 ürün var. Beklenen: son sayılmaz, atlanır, sürer.
 *   realend    — menüdeki sayı satıştakilerden biraz fazla (14); 4. sayfa iki sıralamada da boş. Beklenen: hatasız biter.
 *   nomenu     — menü sayısı yok, sayfa seçicisi doğru. Beklenen: eskisi gibi biter.
 *   tailempty  — menüdeki sayı listedekilerden bir sayfadan fazla (19); 4. sayfa iki sıralamada da boş, 4 denemede atlanır,
 *                5. sayfa da boş. Beklenen: liste 3. sayfada bitmiş sayılır, eşitleme tamam (Kuş Ene: menü 4858, 194 boş).
 *   tailpager  — aynısı, ama sayfa seçicisi boş sayfayı (4) son sayfa olarak gösteriyor; 5. sayfa da okunup boş görülür.
 *   tailstripped — tailempty gibi, ama 4. sayfa kısıtlanmış/eksik yanıt (liste formu ve menü yok). Beklenen: liste sonu
 *                sayılmaz, kapsam eksik kalır (satılmamış kitaplar aday olmasın).
 *   importq    — sayfa taraması bitmiş, kitap aktarımı yarım kalmış (2 kitap). "Kaldığı yerden devam et": yeni tarama
 *                başlamaz, yalnızca sıradaki kitapların sayfaları okunur.
 *   badrun     — importq gibi; sıradaki 20 kitabın düzenleme sayfası okunamıyor, 21. okunuyor. Beklenen: 15'te durmaz
 *                (liste sayfası okunuyor, sorun kitaplarda), hepsi denenir; okunamayan 20 kitap 3 gün için not edilir.
 *   allbad     — sıradaki 50 kitabın hiçbiri okunamıyor. Beklenen: 45 kitapta durur (düzenleme sayfası genel olarak
 *                değişmiş olabilir), hiçbiri "okunamaz" diye not edilmez.
 *   stale      — 2 gün önce başlamış yarım eşitleme "Kaldığı yerden devam et" ile sürdürülüyor. Beklenen: yeni eşitleme
 *                (run_start) 1. sayfadan başlar; eski oturumla sürdürülseydi sunucu satılanları hiç belirleyemezdi.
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
  if (sc === 'tailstripped' && page === 4) return '<html><head><meta charset="utf-8"><title>Kitaplarım</title></head><body><a href="?cikis=1">Çıkış</a></body></html>';
  let rows = '';
  const empty = page > PAGES || (sc === 'emptymid' && sort === 'newest' && page === 2) || (sc === 'bothempty' && page === 2);
  if (!empty) {
    for (let i = 0; i < PER; i++) {
      const c = codes[(page - 1) * PER + i];
      const box = sc === 'wrongpager' && page === 2 ? `<input type="checkbox" name="delkits[]" value="${c}">` : `<input class="item-checkbox" name="delkits[]" value="${c}">`;
      rows += `<tr><td>${box}</td><td><h6>Kitap ${c}</h6><small>Kitap Ürün Kodu: ${c}</small><strong>Raf Kodu: R1</strong><strong>Stok: 1</strong></td><td>100 TL</td></tr>`;
    }
  }
  const listed = sc === 'realend' ? 14 : sc === 'tailempty' || sc === 'tailpager' || sc === 'tailstripped' ? 19 : codes.length;
  const pager = sc === 'wrongpager' ? 50 : sc === 'tailempty' || sc === 'tailstripped' ? PAGES + 2 : sc === 'tailpager' ? PAGES + 1 : PAGES;
  const menu = sc === 'nomenu' ? '' : `<a href="/banaozel_kitaplarim.php">Listelediğim Ürünler (${listed})</a>`;
  return `<html><head><meta charset="utf-8"><title>Kitaplarım</title></head><body><a href="?cikis=1">Çıkış</a>` +
    `${menu}<input id="sayfaGit" max="${pager}"><div class="oneri">Ürün Kodu: 999999</div>` +
    `<form name="kitaplistem"><table>${rows}</table></form></body></html>`;
}

async function run(sc) {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const server = { pages: {}, totals: [], finished: null, listCalls: [], runStarts: 0 };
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
    if (u.pathname === '/banaozel_kitapekle.php') {
      const kid = u.searchParams.get('kid');
      server.editCalls = (server.editCalls || []).concat([kid]);
      if (kid === '730020') return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8',
        body: '<html><body><a href="?cikis=1">Çıkış</a><form name="ekle"><input name="kid" value="730020"><input name="ad" value="Okunan Kitap"><input name="fiyat" value="10"></form></body></html>' });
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
    if (b.op === 'run_start') { server.runStarts++; return ok({ runId: 'ynb_1_20260101_000000_abcdef' }); }
    if (b.op === 'page') {
      (server.pages[b.page] = server.pages[b.page] || []).push(...b.rows.map(r => r.code));
      server.totals.push(b.totalPages);
      return ok({ updated: 0, unknown: [], missing: [] }); // bütün kitaplar sitede: aktarım yok
    }
    if (b.op === 'books') return ok({ saved: b.items.length, results: b.items.map(it => ({ ok: true, code: it.meta.sourceProductCode, photos: 0 })) });
    if (b.op === 'summary') return ok({ complete: true, candidates: 0, uncoded: 3 });
    if (b.op === 'run_finish') { server.finished = b; return ok({ message: 'Tam eşitleme bitti.', candidates: 0 }); }
    return route.fulfill({ status: 400, headers: CORS, body: '{}' });
  });
  await page.goto('https://www.nadirkitap.com/');
  if (sc === 'badrun' || sc === 'allbad') {
    await page.evaluate((n) => {
      const q = []; for (let i = 0; i < n; i++) q.push({ code: String(n === 21 ? 730000 + i : 740000 + i), miss: 1, row: null });
      localStorage.setItem('ync_full_1', JSON.stringify({ runId: 'ynb_1_20200101_000000_000000', sort: 'newest', page: 4, totalPages: 3, total: 12, saved: 0,
        updated: 0, started: Date.now(), items: 0, listed: 12, perPage: 4, finished: { message: 'Tam eşitleme bitti.', candidates: 0 }, queueTotal: n, queue: q }));
    }, sc === 'badrun' ? 21 : 50);
  }
  if (sc === 'importq') {
    await page.evaluate(() => localStorage.setItem('ync_full_1', JSON.stringify({ runId: 'ynb_1_20200101_000000_000000', sort: 'newest', page: 4,
      totalPages: 3, total: 12, saved: 0, updated: 0, started: Date.now() - 72 * 3600000, items: 0, listed: 12, perPage: 4,
      finished: { message: 'Tam eşitleme bitti.', candidates: 0 }, queueTotal: 2, queue: [{ code: '711111', miss: 1, row: null }, { code: '722222', miss: 1, row: null }] })));
  }
  if (sc === 'stale') {
    await page.evaluate(() => localStorage.setItem('ync_full_1', JSON.stringify({ runId: 'ynb_1_20200101_000000_000000', sort: 'newest', page: 2,
      totalPages: 3, total: 4, saved: 0, updated: 0, started: Date.now() - 48 * 3600000, items: 0, listed: 12, perPage: 4 })));
  }
  await page.evaluate((src) => { window.__YNC = { t: 'ynk_test', b: 'https://site.test' }; (0, eval)(src); }, SRC);
  await page.waitForFunction(() => /Mağaza: Deneme/.test(document.querySelector('#ync-aktar-panel').shadowRoot.textContent));
  await page.evaluate((resume) => {
    const r = document.querySelector('#ync-aktar-panel').shadowRoot;
    [...r.querySelectorAll('button')].find(b => (resume ? /Kaldığı yerden devam et/ : /Tüm mağazayı eşitle/).test(b.textContent)).click();
  }, sc === 'stale' || sc === 'importq' || sc === 'badrun' || sc === 'allbad');
  const txt = () => page.evaluate(() => document.querySelector('#ync-aktar-panel').shadowRoot.textContent);
  let text = '', all = '';
  for (let i = 0; i < 240; i++) {
    await page.waitForTimeout(250);
    text = await txt();
    all += text;
    if (server.finished || /Hata:|Devam bitti\./.test(text)) break;
  }
  const bad = await page.evaluate(() => Object.keys(JSON.parse(localStorage.getItem('ync_bad_1') || '{}')).length);
  await browser.close();
  return { server, text, all, bad };
}

(async () => {
  const last = (a) => a[a.length - 1];
  let r = await run('wrongpager');
  const seen = Object.values(r.server.pages).flat();
  check(!!r.server.finished && !r.server.finished.error, 'wrongpager: eşitleme hatasız bitti');
  check(codes.every(c => seen.includes(c)) && !seen.includes('999999'), 'wrongpager: 12 kodun hepsi gitti (2. sayfa yedek yolla), liste dışı kod yok');
  check(last(r.server.totals) === 3 && last(r.server.listCalls) === 'newest:3', 'wrongpager: gerçek son sayfa (3) sunucuya en son bildirildi');
  check(r.server.listCalls.includes('newest:4') && r.server.listCalls.includes('name_asc:4') && !r.server.listCalls.includes('newest:5'), 'wrongpager: 4. sayfa iki sıralamayla denetlendi, ötesi istenmedi');
  check(/yedek yolla/.test(r.text), 'wrongpager: yedek okuma günlükte');

  r = await run('emptymid');
  check(!r.server.pages[2], 'emptymid: boş gelen 2. sayfa "görüldü" sayılmadı');
  check(r.server.listCalls.filter(c => c === 'newest:2').length === 4, 'emptymid: 4 kez denendi (kendiliğinden sürdürmeyle)');
  check(/atlandı/.test(r.text) && /Tanı:/.test(r.text), 'emptymid: atlama ve tanı günlükte');
  check(!!r.server.pages[3] && !!r.server.finished, 'emptymid: sonraki sayfalar okundu, eşitleme sürdü');

  r = await run('bothempty');
  check(!r.server.pages[2] && !!r.server.pages[3] && /mağazada 12 ürün/.test(r.text), 'bothempty: menü sayısına göre erken boş sayfa son sayılmadı');

  r = await run('realend');
  check(!!r.server.finished && !r.server.finished.error && last(r.server.totals) === 3, 'realend: menü sayısı biraz fazla, son sayfa iki sıralamada boş: hatasız bitti');

  r = await run('nomenu');
  check(!!r.server.finished && codes.every(c => Object.values(r.server.pages).flat().includes(c)), 'nomenu: menü sayısı olmadan eskisi gibi bitti');

  r = await run('tailempty');
  check(!!r.server.finished && !r.server.finished.error && last(r.server.totals) === 3 && [1, 2, 3].every(p => r.server.pages[p]) && !r.server.pages[4],
    'tailempty: menü sayısı bir sayfadan fazla, son sayfalar boş: liste 3. sayfada bitti, kapsam tamam');
  check(/ardından liste bitti: son sayfa 3/.test(r.text), 'tailempty: atlanan boş son sayfa günlükte açıklandı');

  r = await run('tailpager');
  check(!!r.server.finished && !r.server.finished.error && last(r.server.totals) === 3 && !r.server.pages[4] && /son sayfa 3/.test(r.text),
    'tailpager: sayfa seçicisindeki son sayfa (4) boş ve atlandı: liste 3. sayfada bitti, kapsam tamam');
  check(r.server.listCalls.includes('newest:5'), 'tailpager: son sayfa sayılmadan önce ardındaki sayfa (5) da okundu');

  r = await run('tailstripped');
  check(!!r.server.finished && last(r.server.totals) === 4 && !(r.server.pages[4] || []).length && !/ardından liste bitti/.test(r.text),
    'tailstripped: eksik yanıtlı boş sayfa liste sonuna katılmadı, kapsam eksik kaldı');

  r = await run('importq');
  check(r.server.runStarts === 0 && !r.server.finished && !r.server.listCalls.length && (r.server.editCalls || []).join() === '711111,722222' && /Devam bitti\./.test(r.text) && /3 kitap "Satılanları Düşür" bölümünde ayrı listelendi/.test(r.text),
    'importq: tarama bitmiş eşitlemede yalnızca sıradaki 2 kitap okundu (3 gün sonra bile), yeni tarama başlamadı');

  r = await run('badrun');
  check((r.server.editCalls || []).length === 21 && r.server.listCalls.join() === 'newest:1' && !/Hata:/.test(r.all) && /sorun bu kitaplarda/.test(r.all)
    && /düzenleme formu yok/.test(r.all) && /Devam bitti\./.test(r.text) && r.bad === 20,
    'badrun: okunamayan 20 kitapta aktarım durmadı (liste sayfası bir kez denetlendi), nedenleri günlükte, 3 gün için not edildi');

  r = await run('allbad');
  check((r.server.editCalls || []).length === 45 && /düzenleme sayfası değişmiş ya da kısıtlanmış/.test(r.all) && r.bad === 0,
    'allbad: hiçbir kitap okunamayınca 45 kitapta durdu, hiçbiri okunamaz diye not edilmedi');

  r = await run('stale');
  check(r.server.runStarts === 1 && !!r.server.pages[1] && !!r.server.finished && /baştan başlatılıyor/.test(r.text),
    'stale: 2 gün önceki yarım eşitleme yerine yeni eşitleme 1. sayfadan başladı ve bitti');

  console.log(fails ? `\n${fails} denetim kaldı` : '\nTüm denetimler geçti');
  process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
