/**
 * SATICI PANELİ: Excel/CSV okuma ortak kodu (satici/excel.php ve satici/satilan_excel.php kullanır).
 * Dosya tarayıcıda SheetJS (XLSX) ile okunur; sunucuya yüklenmez.
 */
window.XlsOku = (function () {
    const dec = s => { const t = document.createElement('textarea'); t.innerHTML = String(s ?? ''); return t.value; }; // HTML varlıklarını güvenle çöz (&quot; gibi)
    // Dosya adı mı (adres değil, jpg/jpeg/png/webp, yol ayıracı yok, "image.jpg" gibi anlamsız ad değil)
    const isImgName = v => { v = String(v || '').trim().toLowerCase(); return v !== '' && !/^https?:\/\//.test(v) && !/[\/\\]/.test(v) && /\.(jpe?g|png|webp)$/.test(v) && !/^(image|img|photo|foto)[\s_\-()\d]*\.[a-z]+$/.test(v); };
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
    const IMG_KEYS = ['image_url', 'image_2', 'image_3'];
    const simplify = s => String(s ?? '').toLocaleLowerCase('tr').replace(/ı/g, 'i').replace(/ş/g, 's').replace(/ğ/g, 'g').replace(/ü/g, 'u').replace(/ö/g, 'o').replace(/ç/g, 'c').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
    const cellStr = v => v === null || v === undefined ? '' : (typeof v === 'number' ? (Number.isInteger(v) ? v.toFixed(0) : String(v).replace('.', ',')) : (v instanceof Date ? '' : String(v).trim()));

    /** Dosyayı çalışma kitabı olarak okur. CSV: UTF-8 (BOM'lu/BOM'suz) okunur; UTF-8 değilse Windows-1254 (Türkçe Excel) denenir */
    async function readFile(f) {
        const buf = await f.arrayBuffer();
        if (/\.(csv|txt)$/i.test(f.name)) {
            let txt;
            try { txt = new TextDecoder('utf-8', {fatal: true}).decode(buf); } catch (_) { txt = new TextDecoder('windows-1254').decode(buf); }
            return XLSX.read(txt.replace(/^﻿/, ''), {type: 'string', raw: true});
        }
        return XLSX.read(buf, {type: 'array'});
    }
    /** Sayfanın boş olmayan satırları (hücreler metin; her satırda rowNo = dosyadaki gerçek satır no) */
    function sheetGrid(wb, name) {
        const ws = wb.Sheets[name];
        const data = XLSX.utils.sheet_to_json(ws, {header: 1, raw: true, defval: ''});
        const r0 = ws['!ref'] ? XLSX.utils.decode_range(ws['!ref']).s.r : 0;
        return data.map((r, i) => { const a = r.map(cellStr); a.rowNo = r0 + i + 1; return a; }).filter(r => r.some(c => c !== ''));
    }
    /** Başlıklardan otomatik sütun eşlemesi: {alan: sütun no}; bir sütun yalnızca bir alana eşlenir */
    function autoMap(heads) {
        const map = {};
        FIELDS.forEach(([k, , re]) => {
            const i = heads.findIndex((h, idx) => h && re.test(simplify(h)) && !Object.values(map).includes(idx));
            if (i >= 0) map[k] = i;
        });
        return map;
    }
    return {dec, isImgName, esc, FIELDS, IMG_KEYS, simplify, cellStr, readFile, sheetGrid, autoMap};
})();
