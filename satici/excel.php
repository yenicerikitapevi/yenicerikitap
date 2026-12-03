<?php
/**
 * SATICI PANELİ: Excel'den Toplu Kitap Ekle (satici/excel.php)
 * Excel/CSV dosyası tarayıcıda okunur, sütunlar eşlenir, satırlar tek tek satici/bulk_import.php'ye gönderilir.
 * Kitaplar yalnızca oturumdaki sahafın dükkânına eklenir. ?sablon=1 örnek CSV şablonunu indirir.
 */
require_once __DIR__ . '/../config.php';

if (!isset($_SESSION['store_user'])) {
    redirect('login.php');
}
$store = db_fetch("SELECT * FROM stores WHERE id = ?", [(int)$_SESSION['store_user']['id']]);
if (!$store || !$store['is_active']) {
    unset($_SESSION['store_user']);
    redirect('login.php');
}
if (empty($_SESSION['store_form_token'])) {
    $_SESSION['store_form_token'] = bin2hex(random_bytes(16));
}
$token = $_SESSION['store_form_token'];

// Örnek şablon: UTF-8 BOM'lu, noktalı virgülle ayrılmış CSV (Türkçe Excel'de sütunlara doğru açılır)
if (isset($_GET['sablon'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="kitap-sablon.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    $put = function ($row) use ($out) { fwrite($out, implode(';', array_map(function ($v) { return '"' . str_replace('"', '""', $v) . '"'; }, $row)) . "\r\n"); };
    $put(['ISBN/Barkod', 'Kitap Adı', 'Yazar', 'Yayınevi', 'Fiyat', 'Eski Fiyat', 'Stok', 'Kategori', 'Raf Kodu', 'Durum', 'Basım Yılı', 'Sayfa Sayısı', 'Açıklama', 'Görsel Adresi']);
    $put(['9789750719387', 'Suç ve Ceza', 'Fyodor Dostoyevski', 'İş Bankası Kültür Yayınları', '85,50', '120', '2', 'Roman', 'A-12', 'Çok İyi', '2019', '687', 'İlk sayfada küçük bir isim yazısı var.', '']);
    $put(['', 'Türk Edebiyatı Tarihi (1960 baskı)', 'Agah Sırrı Levend', 'Ahmet Halit Kitabevi', '350', '', '1', 'Edebiyat', 'B-03', 'İyi', '1960', '412', 'İkinci el, ISBN yok.', '']);
    $put(['9789750738609', 'Sefiller', 'Victor Hugo', 'Can Yayınları', '1.250,00', '', '1', 'Roman', '', 'Yeni Gibi', '', '', '', '']);
    fclose($out);
    exit;
}

$categories = array_values(array_filter(db_fetch_all("SELECT id, name FROM categories ORDER BY name ASC"), function ($c) { return !is_numeric_category_name($c['name']); }));
$conditions = array_keys(condition_guide());
$limit = si_hourly_limit();
define('IMG_HINT', 'Fotoğrafları eşlemek için NadirKitap\'ın gönderdiği fotoğraf klasörünü Toplu Görsel sekmesinden yükleyin.');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Excel'den Toplu Ekle | <?= e($store['name']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="bg-light">
    <nav class="bg-dark text-white py-2 mb-4 shadow">
        <div class="container-xl d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="bg-white rounded-3 p-1"><img src="../assets/images/logo_horizontal.png" alt="Yeniçeri Kitabevi" style="height: 30px;"></span>
                <div class="fw-bold"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></div>
            </div>
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Kitaplarım</a>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
            <div>
                <h1 class="h4 fw-bold mb-1"><i class="bi bi-file-earmark-spreadsheet text-success me-2"></i>Excel'den Toplu Kitap Ekle</h1>
                <p class="text-muted fs-7 mb-0">Kitap listenizi Excel (.xlsx, .xls) ya da CSV dosyası olarak yükleyin; kitaplar dükkânınıza eklenir.</p>
            </div>
            <a href="excel.php?sablon=1" class="btn btn-outline-success btn-sm"><i class="bi bi-download me-1"></i>Örnek Şablonu İndir (CSV)</a>
        </div>

        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4 fs-7">
            <div class="fw-bold mb-2"><i class="bi bi-info-circle text-danger me-1"></i>Nasıl çalışır?</div>
            <ol class="mb-2 ps-3">
                <li>Örnek şablonu indirip kendi kitaplarınızla doldurun (ya da kendi Excel dosyanızı kullanın; ilk satır sütun başlıkları olmalı).</li>
                <li>Dosyayı seçin, sütunları kontrol edin: başlıkları tanınan sütunlar otomatik eşlenir, gerekirse elle düzeltebilirsiniz.</li>
                <li>Varsayılan kategoriyi seçin ve <b>Seçilenleri Ekle</b>'ye basın. Sonunda eklenen, atlanan ve hatalı satırlar listelenir.</li>
            </ol>
            <ul class="text-muted fs-8 mb-0 ps-3">
                <li><b>Zorunlu:</b> kitap adı ve fiyat. ISBN eski/ikinci el kitaplarda boş olabilir. Yazar, yayınevi ve diğer sütunlar isteğe bağlıdır.</li>
                <li><b>Kategori</b> sütununda sitedeki kategori adı yazılıysa o kategoriye eklenir; yazılmamış ya da bulunamazsa seçtiğiniz varsayılan kategori kullanılır.</li>
                <li><b>Durum</b> sütunu kondisyondur: <?= e(implode(', ', $conditions)) ?>.</li>
                <li>Aynı ISBN başka bir sahafta ya da Yeniçeri Kitabevi'nde varsa kitap yine eklenir, ISBN açıklamaya yazılır. Aynı dükkânda aynı ISBN (ISBN yoksa aynı ad + yazar) varsa seçeneğinize göre atlanır ya da stoğu artırılır.</li>
                <li><b>Görsel 1/2/3</b> (NadirKitap'ta <b>Resim-1/2/3</b>) sütunu: Görsel 1'deki adres (http/https) kapak olarak indirilir (en çok 5 MB, yalnızca genel internet adresleri). Sütunda adres değil <b>görsel dosya adı</b> varsa (ör. Kitap_2026….jpg) ad kitaba kaydedilir. <b><?= e(IMG_HINT) ?></b> <a href="index.php?tab=gorsel">Toplu Görsel sekmesi</a>. "CİHAZDAKİ RESİM ADI" sütunları kullanılmaz.</li>
                <li><b>NadirKitap listesi:</b> Çevirmen/Hazırlayan, Yayın Yeri, Ebat, Dil, Cilt, Özellik ve Açıklama 1-4 sütunları da aktarılır. Yayın yılı 0 ve sayfa 0/1 boş sayılır.</li>
                <li>Aynı dosyayı ikinci kez yüklerseniz kitaplar tekrar eklenmez; "stoğu artır" seçiliyse stoklar bir kez daha artar, dikkat.</li>
            </ul>
        </div>

        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
            <div class="row g-3 align-items-end">
                <div class="col-lg-4">
                    <label class="form-label fw-semibold fs-7" for="xFile">Dosya</label>
                    <input type="file" id="xFile" class="form-control" accept=".xlsx,.xls,.csv,.ods">
                </div>
                <div class="col-lg-3" id="xSheetWrap" style="display:none">
                    <label class="form-label fw-semibold fs-7" for="xSheet">Sayfa</label>
                    <select id="xSheet" class="form-select"></select>
                </div>
                <div class="col-lg-3">
                    <label class="form-label fw-semibold fs-7" for="xCat">Kategori</label>
                    <select id="xCat" class="form-select">
                        <option value="">Otomatik (Excel'deki kategoriden)</option>
                        <?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-3">
                    <label class="form-label fw-semibold fs-7" for="xCond">Varsayılan kondisyon</label>
                    <select id="xCond" class="form-select">
                        <option value="">-- Boş --</option>
                        <?php foreach ($conditions as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-lg-2">
                    <label class="form-label fw-semibold fs-7" for="xStock">Varsayılan stok</label>
                    <input type="number" id="xStock" class="form-control" value="1" min="0">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-semibold fs-7" for="xDup">Aynı kitap dükkânınızda varsa</label>
                    <select id="xDup" class="form-select">
                        <option value="skip" selected>Atla (tekrar ekleme)</option>
                        <option value="stock">Stoğunu Excel'deki adet kadar artır</option>
                    </select>
                </div>
                <div class="col-lg-6 d-flex flex-wrap gap-4 fs-7">
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="xUpd" checked><label class="form-check-label" for="xUpd">Dükkânımda zaten olan kitapların raf kodunu ve görsel adlarını Excel'deki bilgilerle doldur <span class="text-muted">(fiyat, stok ve açıklamaya dokunulmaz)</span></label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="xActive" checked><label class="form-check-label" for="xActive">Satışta (vitrinde görünsün)</label></div>
                    <?php if ($limit > 0): ?>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="xLookup"><label class="form-check-label" for="xLookup">ISBN ile kapak ve bilgi tamamla <span class="text-muted">(yavaş; saatte en fazla <?= (int)$limit ?> satır)</span></label></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div id="xMap" class="card border-0 shadow-sm rounded-4 p-4 mb-4 d-none">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <div class="fw-bold fs-6"><i class="bi bi-columns-gap text-danger me-1"></i>Sütun Eşleme</div>
                <div class="form-check fs-7"><input class="form-check-input" type="checkbox" id="xHeader" checked><label class="form-check-label" for="xHeader">İlk satır sütun başlıklarıdır</label></div>
            </div>
            <div class="row g-2" id="xMapGrid"></div>
        </div>

        <div id="xPrev" class="card border-0 shadow-sm rounded-4 p-4 mb-4 d-none">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div class="fs-7" id="xSummary"></div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-success fw-bold" id="xStart"><i class="bi bi-cloud-upload me-1"></i> Seçilenleri Ekle</button>
                    <button type="button" class="btn btn-outline-danger d-none" id="xStop">Durdur</button>
                </div>
            </div>
            <div class="progress mb-3 d-none" id="xProgWrap" style="height: 8px;"><div class="progress-bar bg-success" id="xProg" style="width: 0%"></div></div>
            <div id="xNotice" class="alert alert-warning fs-7 d-none"></div>
            <div class="table-responsive" style="max-height: 55vh;">
                <table class="table table-sm align-middle fs-7 mb-0">
                    <thead class="table-light" style="position: sticky; top: 0;"><tr>
                        <th><input type="checkbox" class="form-check-input" id="xAll" checked></th>
                        <th>#</th><th>ISBN</th><th>Kitap Adı</th><th>Yazar</th><th class="text-end">Fiyat</th><th class="text-end">Stok</th><th>Kategori</th><th>Durum</th>
                    </tr></thead>
                    <tbody id="xBody"></tbody>
                </table>
            </div>
        </div>

        <div id="xResult" class="card border-0 shadow-sm rounded-4 p-4 d-none">
            <div class="fw-bold fs-6 mb-2"><i class="bi bi-clipboard-check text-success me-1"></i>Sonuç</div>
            <div id="xResultCounts" class="mb-3"></div>
            <div id="xImgHint" class="alert alert-info fs-7 d-none"><i class="bi bi-images me-1"></i><?= e(IMG_HINT) ?> <a href="index.php?tab=gorsel" class="fw-semibold">Toplu Görsel sekmesine git</a></div>
            <div id="xErrWrap" class="d-none">
                <div class="fw-semibold fs-7 mb-1 text-danger">Hatalı satırlar</div>
                <div class="table-responsive" style="max-height: 40vh;"><table class="table table-sm fs-7 mb-0"><thead class="table-light"><tr><th style="width:80px">Satır</th><th>Kitap</th><th>Hata</th></tr></thead><tbody id="xErrBody"></tbody></table></div>
                <div class="text-muted fs-8 mt-2">Satır numarası dosyadaki satır numarasıdır. Düzeltip yalnızca hatalı satırları içeren bir dosyayı yeniden yükleyebilirsiniz.</div>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script>
    (function () {
        const TOKEN = <?= json_encode($token) ?>;
        const LOOKUP_ON = <?= $limit > 0 ? 'true' : 'false' ?>;
        const MAX_ROWS = 5000;
        const dec = s => { const t = document.createElement('textarea'); t.innerHTML = String(s ?? ''); return t.value; }; // HTML varlıklarını güvenle çöz (&quot; gibi)
        const IMG_KEYS = ['image_url', 'image_2', 'image_3'];
        // Dosya adı mı (adres değil, jpg/jpeg/png/webp, yol ayıracı yok, "image.jpg" gibi anlamsız ad değil)
        const isImgName = v => { v = String(v || '').trim().toLowerCase(); return v !== '' && !/^https?:\/\//.test(v) && !/[\/\\]/.test(v) && /\.(jpe?g|png|webp)$/.test(v) && !/^(image|img|photo|foto)[\s_\-()\d]*\.[a-z]+$/.test(v); };
        const $ = id => document.getElementById(id);
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
        // Eşlenecek alanlar: anahtar, etiket, başlık eşleşme deseni (Türkçe karakterler sadeleştirilmiş başlıkta aranır)
        const FIELDS = [
            ['isbn', 'ISBN / Barkod', /^(isbn|barkod|barcode|ean)/],
            ['title', 'Kitap Adı *', /^(kitap ?adi|kitap|adi\b|ad\b|baslik|urun ?adi|urun|eser)/],
            ['author', 'Yazar', /^(yazar|author)/],
            ['publisher', 'Yayınevi', /^(yayin ?evi|yayinevi|yayinci|yayinlari|publisher)/],
            ['price', 'Fiyat *', /^(satis ?fiyat|fiyat|price|tutar|ucret)/],
            ['old_price', 'Eski Fiyat', /^(eski ?fiyat|liste ?fiyat|indirimsiz|old)/],
            ['stock', 'Stok', /^(stok|adet|miktar|stock|qty)/],
            ['category', 'Kategori', /^(kategori|tur|category)/],
            ['shelf_code', 'Raf Kodu', /^(raf|shelf)/],
            ['condition', 'Durum / Kondisyon', /^(durum|kondisyon|condition)/],
            ['year', 'Basım Yılı', /^(basim ?yili|yayin ?yili|yil|baski ?yili|year)/],
            ['pages', 'Sayfa Sayısı', /^(sayfa|pages)/],
            ['summary', 'Açıklama', /^(aciklama|ozet|not|description|summary)(?! ?[234]( |$))/],
            ['summary2', 'Açıklama 2', /^aciklama ?2/],
            ['summary3', 'Açıklama 3', /^aciklama ?3/],
            ['summary4', 'Açıklama 4', /^aciklama ?4/],
            ['feature', 'Özellik', /^(ozellik|feature)/],
            ['translator', 'Çevirmen', /^(ceviren|cevirmen|translator)/],
            ['preparer', 'Hazırlayan', /^(hazirlayan|preparer)/],
            ['publish_place', 'Yayın Yeri', /^(yayin ?yeri|basim ?yeri|publish)/],
            ['dimensions', 'Ebat', /^(ebat|boyut|dimension)/],
            ['language', 'Dil', /^(dil\b|language)/],
            ['cover_type', 'Cilt', /^(cilt|cover)/],
            // Resim-1/2/3 (NadirKitap) ve "Görsel Adresi": adres ya da görsel dosya adı; "CİHAZDAKİ RESİM ADI" sütunları eşlenmez
            ['image_url', 'Görsel 1 (kapak)', /^(gorsel ?(adresi|1)?$|resim ?1$|kapak|image ?1?$|foto|url)/],
            ['image_2', 'Görsel 2', /^(gorsel ?2|resim ?2$|image ?2$)/],
            ['image_3', 'Görsel 3', /^(gorsel ?3|resim ?3$|image ?3$)/],
        ];
        const simplify = s => String(s ?? '').toLocaleLowerCase('tr').replace(/ı/g, 'i').replace(/ş/g, 's').replace(/ğ/g, 'g').replace(/ü/g, 'u').replace(/ö/g, 'o').replace(/ç/g, 'c').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
        let wb = null, grid = [], map = {}, rows = [], stop = false;

        const cellStr = v => v === null || v === undefined ? '' : (typeof v === 'number' ? (Number.isInteger(v) ? v.toFixed(0) : String(v).replace('.', ',')) : (v instanceof Date ? '' : String(v).trim()));

        function loadSheet(name) {
            const ws = wb.Sheets[name];
            const data = XLSX.utils.sheet_to_json(ws, {header: 1, raw: true, defval: ''});
            const r0 = ws['!ref'] ? XLSX.utils.decode_range(ws['!ref']).s.r : 0;
            grid = data.map((r, i) => { const a = r.map(cellStr); a.rowNo = r0 + i + 1; return a; }).filter(r => r.some(c => c !== '')); // dosyadaki gerçek satır no
            buildMap();
        }
        function headerNames() {
            const w = Math.max(0, ...grid.slice(0, 20).map(r => r.length));
            const out = [];
            for (let i = 0; i < w; i++) out.push($('xHeader').checked ? (grid[0] && grid[0][i]) || '' : '');
            return out;
        }
        function buildMap() {
            const heads = headerNames();
            map = {};
            if ($('xHeader').checked) {
                FIELDS.forEach(([k, , re]) => {
                    const i = heads.findIndex((h, idx) => h && re.test(simplify(h)) && !Object.values(map).includes(idx));
                    if (i >= 0) map[k] = i;
                });
            }
            $('xMapGrid').innerHTML = FIELDS.map(([k, label]) => `<div class="col-md-4 col-lg-3"><label class="form-label fw-semibold fs-8 mb-1">${label}</label>
                <select class="form-select form-select-sm x-map" data-k="${k}"><option value="">— yok —</option>${heads.map((h, i) => `<option value="${i}" ${map[k] === i ? 'selected' : ''}>${esc(h || ('Sütun ' + (i + 1)))}</option>`).join('')}</select></div>`).join('');
            document.querySelectorAll('.x-map').forEach(s => s.addEventListener('change', () => { readMap(); build(); }));
            $('xMap').classList.remove('d-none');
            build();
        }
        function readMap() { map = {}; document.querySelectorAll('.x-map').forEach(s => { if (s.value !== '') map[s.dataset.k] = +s.value; }); }

        function build() {
            const start = $('xHeader').checked ? 1 : 0;
            const dataRows = grid.slice(start);
            rows = dataRows.map((r, i) => {
                const o = {n: r.rowNo || (i + start + 1)};
                FIELDS.forEach(([k]) => { o[k] = map[k] !== undefined ? (r[map[k]] || '') : ''; });
                return o;
            });
            const truncated = rows.length > MAX_ROWS;
            if (truncated) rows = rows.slice(0, MAX_ROWS);
            // Dosyada aynı ad + yazar birden fazla geçiyorsa hangi kopyanın hangisi olduğu belirsizdir: mevcut kitap güncellemesi yapılmaz
            const kc = {}, kf = r => simplify(dec(r.title)) + '|' + simplify(dec(r.author));
            rows.forEach(r => { const k = kf(r); kc[k] = (kc[k] || 0) + 1; });
            const ic = {}, isf = r => String(r.isbn || '').replace(/[^0-9Xx]/g, '').toUpperCase();
            rows.forEach(r => { const k = isf(r); if (k.length >= 9) ic[k] = (ic[k] || 0) + 1; });
            const ks = {}, is = {};
            rows.forEach(r => {
                r.dupf = (kc[kf(r)] > 1 || ic[isf(r)] > 1) ? '1' : '';
                // Dosyadaki kaçıncı nüsha (2+ ise dükkânda zaten varsa atlanır; yoksa ayrı nüsha olarak eklenir)
                const a = kf(r), b = isf(r);
                ks[a] = (ks[a] || 0) + 1; if (b.length >= 9) is[b] = (is[b] || 0) + 1;
                r.dupn = Math.max(ks[a], b.length >= 9 ? is[b] : 1) > 1 ? String(Math.max(ks[a], b.length >= 9 ? is[b] : 1)) : '';
            });
            $('xBody').innerHTML = rows.map((r, i) => {
                const warn = (!r.title && !r.isbn) || !r.price ? ' class="table-warning"' : '';
                return `<tr data-i="${i}"${warn}><td><input type="checkbox" class="form-check-input x-row" checked></td><td class="text-muted">${r.n}</td>
                <td class="font-monospace">${esc(dec(r.isbn))}</td><td>${esc(dec(r.title))}</td><td>${esc(dec(r.author))}</td><td class="text-end">${esc(r.price)}</td><td class="text-end">${esc(r.stock)}</td><td>${esc(r.category)}</td><td class="x-st text-muted">bekliyor</td></tr>`;
            }).join('');
            const miss = !('title' in map) || !('price' in map);
            $('xSummary').innerHTML = `<b>${rows.length}</b> satır bulundu` + (truncated ? ` (ilk ${MAX_ROWS} satır; dosyayı bölün)` : '') + '. '
                + (miss ? '<span class="text-danger fw-semibold">Kitap Adı ve Fiyat sütunlarını eşleyin.</span> ' : '') + 'Eklemek istemediklerinizin işaretini kaldırın.';
            $('xPrev').classList.remove('d-none');
            $('xResult').classList.add('d-none');
        }

        $('xFile').addEventListener('change', async e => {
            const f = e.target.files[0];
            if (!f) return;
            try {
                let buf = await f.arrayBuffer();
                // CSV: UTF-8 (BOM'lu/BOM'suz) okunur; UTF-8 değilse Windows-1254 (Türkçe Excel) denenir
                if (/\.(csv|txt)$/i.test(f.name)) {
                    let txt;
                    try { txt = new TextDecoder('utf-8', {fatal: true}).decode(buf); } catch (_) { txt = new TextDecoder('windows-1254').decode(buf); }
                    wb = XLSX.read(txt.replace(/^﻿/, ''), {type: 'string', raw: true});
                } else {
                    wb = XLSX.read(buf, {type: 'array'});
                }
                $('xSheet').innerHTML = wb.SheetNames.map(n => `<option>${esc(n)}</option>`).join('');
                $('xSheetWrap').style.display = wb.SheetNames.length > 1 ? '' : 'none';
                loadSheet(wb.SheetNames[0]);
            } catch (err) { alert('Dosya okunamadı: ' + err.message); }
        });
        $('xSheet').addEventListener('change', e => loadSheet(e.target.value));
        $('xHeader').addEventListener('change', buildMap);
        $('xAll').addEventListener('change', e => document.querySelectorAll('.x-row').forEach(c => c.checked = e.target.checked));
        $('xStop').addEventListener('click', () => { stop = true; $('xStop').disabled = true; });

        $('xStart').addEventListener('click', async () => {
            readMap();
            if (!('title' in map) || !('price' in map)) return alert('Kitap Adı ve Fiyat sütunlarını eşlemelisiniz.');
            const todo = [...document.querySelectorAll('#xBody tr')].filter(tr => tr.querySelector('.x-row').checked).map(tr => +tr.dataset.i);
            if (!todo.length) return alert('Seçili satır yok.');
            const lookup = LOOKUP_ON && $('xLookup') && $('xLookup').checked;
            if (!confirm(todo.length + ' satır gönderilecek' + ($('xDup').value === 'stock' ? ' (dükkânınızda kayıtlı kitapların stoğu ARTIRILACAK)' : ' (kayıtlı kitaplar atlanacak)') + '. Devam edilsin mi?')) return;
            stop = false;
            $('xStart').disabled = true; $('xStop').classList.remove('d-none'); $('xStop').disabled = false; $('xProgWrap').classList.remove('d-none');
            $('xNotice').classList.add('d-none'); $('xResult').classList.add('d-none');
            const counts = {added: 0, stock: 0, skipped: 0, error: 0, updated: 0, copies: 0}, errors = [];
            const hasNames = todo.some(i => IMG_KEYS.some(k => isImgName(rows[i][k])));
            const RUN = Array.from(crypto.getRandomValues(new Uint8Array(8)), b => b.toString(16).padStart(2, '0')).join('');
            let useLookup = lookup, done = 0, pos = 0;
            while (!stop && pos < todo.length) {
                // Arama açıkken satır satır (yavaş işlem), kapalıyken 60'ar satırlık gruplar (dükkân kitap dizini her istekte bir kez kurulur) gönderilir
                const size = useLookup ? 1 : 60;
                const idxs = todo.slice(pos, pos + size); pos += idxs.length;
                idxs.forEach(i => { document.querySelector(`tr[data-i="${i}"] .x-st`).innerHTML = '<span class="spinner-border spinner-border-sm text-secondary"></span>'; });
                const fd = new FormData();
                fd.append('token', TOKEN);
                fd.append('run', RUN);
                fd.append('options', JSON.stringify({default_category_id: $('xCat').value, dup_mode: $('xDup').value, lookup: useLookup, is_active: $('xActive').checked,
                    default_stock: $('xStock').value, default_condition: $('xCond').value, update_existing: $('xUpd').checked}));
                fd.append('rows', JSON.stringify(idxs.map(i => rows[i])));
                let j = null;
                try {
                    const res = await fetch('bulk_import.php', {method: 'POST', body: fd, credentials: 'same-origin'});
                    j = await res.json();
                } catch (err) { j = {ok: false, message: 'Bağlantı hatası'}; }
                if (!j || !j.ok) {
                    idxs.forEach(i => { counts.error++; errors.push({n: rows[i].n, title: rows[i].title || rows[i].isbn, msg: (j && j.message) || 'Sunucu hatası'}); document.querySelector(`tr[data-i="${i}"] .x-st`).innerHTML = `<span class="text-danger">${esc((j && j.message) || 'hata')}</span>`; });
                    if (j && /Oturum|Geçersiz istek/.test(j.message || '')) { alert(j.message); break; }
                } else {
                    j.results.forEach((r, k) => {
                        const i = idxs[k], tr = document.querySelector(`tr[data-i="${i}"]`);
                        counts[r.status] = (counts[r.status] || 0) + 1;
                        if (r.upd && r.status !== 'updated') counts.updated++;
                        if (r.copy) counts.copies++;
                        const cls = r.status === 'added' ? 'text-success' : r.status === 'stock' ? 'text-primary' : r.status === 'updated' ? 'text-info' : r.status === 'skipped' ? 'text-secondary' : 'text-danger';
                        tr.querySelector('.x-st').innerHTML = `<span class="${cls}">${esc(r.message)}</span>`;
                        if (r.status !== 'error') tr.querySelector('.x-row').checked = false;
                        else errors.push({n: rows[i].n, title: rows[i].title || rows[i].isbn, msg: r.message});
                    });
                    if (j.limit_hit && useLookup) {
                        useLookup = false;
                        $('xNotice').textContent = 'ISBN ile bilgi tamamlama saatlik sınıra ulaştı (ya da kapalı); kalan satırlar yalnızca Excel bilgileriyle eklendi. Daha sonra yeniden deneyebilirsiniz.';
                        $('xNotice').classList.remove('d-none');
                    }
                }
                done += idxs.length;
                $('xProg').style.width = (done / todo.length * 100) + '%';
            }
            $('xStart').disabled = false; $('xStop').classList.add('d-none');
            $('xResult').classList.remove('d-none');
            $('xResultCounts').innerHTML = `<span class="badge bg-success fs-7 me-1">${counts.added} eklendi</span><span class="badge bg-primary fs-7 me-1">${counts.stock} stok artırıldı</span><span class="badge bg-info text-dark fs-7 me-1">${counts.updated} güncellendi (raf/görsel)</span><span class="badge bg-secondary fs-7 me-1">${counts.skipped} atlandı</span>${counts.copies ? `<span class="badge bg-warning text-dark fs-7 me-1">${counts.copies} satır: dosyada birden fazla nüsha, dükkânda zaten var (atlananların içinde)</span>` : ''}<span class="badge bg-danger fs-7 me-1">${counts.error} hatalı</span>` + (stop ? ' <b class="fs-7">Durduruldu.</b>' : '');
            $('xImgHint').classList.toggle('d-none', !hasNames);
            $('xErrWrap').classList.toggle('d-none', !errors.length);
            $('xErrBody').innerHTML = errors.map(r => `<tr><td>${r.n}</td><td>${esc(r.title)}</td><td class="text-danger">${esc(r.msg)}</td></tr>`).join('');
            $('xResult').scrollIntoView({behavior: 'smooth'});
        });
    })();
    </script>
</body>
</html>
