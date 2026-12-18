<?php
/**
 * SATICI PANELİ: Excel ile Satılanları Düşür (satici/satilan_excel.php)
 * Aktarım uygulaması kullanılamıyorsa yedek yol: sahaf NadirKitap'tan indirdiği güncel ürün listesini seçer.
 * Dosya tarayıcıda okunur (satici/excel-oku.js); sunucuya yalnızca Resim-1/2/3 değerleri gelir, dosya saklanmaz.
 * Eşleştirme NadirKitap görsel dosya adlarıyla (books.nk_image_names) yapılır: _nk_sync.php nk_xls_sold_check().
 * Akış: dosya seç → "Kontrol Et" (POST check) → sonuç (GET ?sonuc=1, adaylar oturumda) → "Seçilenleri satıştan kaldır" (POST drop).
 * Yalnızca oturumdaki sahafın dükkânı; kaldırılabilecekler yalnızca son kontrolde gösterilen kitaplar.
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
$report_store_id = (int)$store['id'];
if (empty($_SESSION['store_form_token'])) {
    $_SESSION['store_form_token'] = bin2hex(random_bytes(16));
}
$token = $_SESSION['store_form_token'];
const SXL_TTL = 7200; // kontrol sonucu bu kadar saniye geçerli

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
if ($action !== '' && !hash_equals($token, (string)($_POST['token'] ?? ''))) {
    set_flash('warning', 'Oturum süresi doldu, sayfayı yenileyip tekrar deneyin.');
    redirect('satilan_excel.php');
}

// 1) Kontrol: tarayıcının okuduğu satırlar (her satır [Resim-1, Resim-2, Resim-3]) → adaylar oturuma yazılır
if ($action === 'check') {
    @set_time_limit(120);
    $rows = json_decode((string)($_POST['rows'] ?? ''), true);
    if (!is_array($rows) || !$rows) {
        set_flash('warning', 'Dosyadan satır okunamadı. Dosyayı yeniden seçin.');
        redirect('satilan_excel.php');
    }
    $res = nk_xls_sold_check($report_store_id, $rows);
    unset($rows, $_POST['rows']);
    $res['file'] = mb_substr(basename((string)($_POST['file'] ?? '')), 0, 120, 'UTF-8');
    $res['store_id'] = $report_store_id;
    $res['at'] = time();
    $_SESSION['nk_xls_sold'] = $res;
    log_action('Excel ile Satılan Kontrolü', 'Stores', $report_store_id,
        $store['name'] . ': ' . $res['rows'] . ' satır, ' . $res['matchable'] . ' eşleştirilebilir kitabın ' . $res['found'] . ' tanesi Excel\'de, ' . count($res['candidates']) . ' aday, durum: ' . $res['status']);
    redirect('satilan_excel.php?sonuc=1');
}

// 2) Onay: yalnızca son kontrolde gösterilen ve işaretlenen kitaplar; eşik aşıldıysa ya da dosya bu dükkânın değilse hiçbiri
if ($action === 'drop') {
    $last = $_SESSION['nk_xls_sold'] ?? null;
    if (!$last || (int)$last['store_id'] !== $report_store_id || time() - (int)$last['at'] > SXL_TTL) {
        set_flash('warning', 'Kontrol sonucu bulunamadı ya da süresi doldu; dosyayı yeniden kontrol edin.');
        redirect('satilan_excel.php');
    }
    if ($last['status'] !== 'ok') {
        set_flash('warning', 'Bu kontrolün sonucu toplu kaldırmaya uygun değil; hiçbir kitap değiştirilmedi.');
        redirect('satilan_excel.php?sonuc=1');
    }
    $sel = array_map('intval', (array)($_POST['ids'] ?? []));
    $ids = array_values(array_intersect(array_map('intval', $last['candidates']), $sel));
    if (!$ids) {
        set_flash('warning', 'Hiç kitap seçilmedi.');
        redirect('satilan_excel.php?sonuc=1');
    }
    // Arada yeniden satışa açılmış ya da zaten kapalı olanlar da nk_drop_unseen'de dükkân kısıtıyla güvenle işlenir
    $n = nk_drop_unseen($report_store_id, $ids, 'excel');
    unset($_SESSION['nk_xls_sold']);
    set_flash('success', "NadirKitap listesinde bulunmayan {$n} kitap satıştan kaldırıldı. Yanlışlıkla kaldırılan olursa Kitaplarım listesinden yeniden satışa alabilirsiniz.");
    redirect('index.php#satilanlar');
}

$result = null;
$cand_books = [];
if (isset($_GET['sonuc'])) {
    $result = $_SESSION['nk_xls_sold'] ?? null;
    if ($result && ((int)$result['store_id'] !== $report_store_id || time() - (int)$result['at'] > SXL_TTL)) $result = null;
    if ($result && $result['candidates']) {
        // Adaylar parça parça okunur (SQLite değişken sınırı); yalnızca bu dükkânın kitapları
        foreach (array_chunk(array_map('intval', $result['candidates']), 500) as $chunk) {
            $in = implode(',', $chunk);
            foreach (db_fetch_all("SELECT id, title, shelf_code, price, cover_image, is_active FROM books WHERE store_id = ? AND id IN ({$in})", [$report_store_id]) as $b) $cand_books[] = $b;
        }
        usort($cand_books, function ($a, $b) { return strcmp((string)$a['shelf_code'], (string)$b['shelf_code']) ?: strcmp((string)$a['title'], (string)$b['title']); });
    }
}
$flash = get_flash(); // hazır HTML (config.php)
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Excel ile Satılanları Düşür | <?= e($store['name']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="icon" href="/favicon.ico?v=4" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=4"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=4">
</head>
<body class="bg-light">
    <nav class="bg-dark text-white py-2 mb-4 shadow">
        <div class="container-xl d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="bg-white rounded-3 p-1"><img src="../assets/images/logo_horizontal.png?v=4" alt="Kitapların Efendisi" style="height: 40px;"></span>
                <div class="fw-bold"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></div>
            </div>
            <a href="index.php#satilanlar" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Satıcı Paneli</a>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <?= $flash ?>
        <h1 class="h4 fw-bold mb-1"><i class="bi bi-file-earmark-spreadsheet text-success me-2"></i>Excel ile Satılanları Düşür</h1>
        <p class="text-muted fs-7 mb-3">NadirKitap'ta satılan kitapları, NadirKitap'tan indirdiğiniz güncel ürün listesiyle bulup sitede satıştan kaldırır.</p>

        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4 fs-7">
            <div class="fw-bold mb-2"><i class="bi bi-info-circle text-danger me-1"></i>Nasıl çalışır?</div>
            <ol class="mb-2 ps-3">
                <li>NadirKitap satıcı panelinden <b>güncel ürün listenizi</b> Excel (ya da CSV) olarak <b>yeni</b> indirin.</li>
                <li>Dosyayı aşağıda seçip <b>Kontrol Et</b>'e basın. Dosya bilgisayarınızda okunur, sitede saklanmaz.</li>
                <li>Listede ürün kodu olmadığı için kitaplar <b>NadirKitap görsel dosya adlarıyla</b> (Resim-1/2/3 sütunları) eşleştirilir. Sitede satışta olup görsel adlarından hiçbiri listede geçmeyen kitaplar "satılmış görünüyor" diye listelenir.</li>
                <li>Listeyi kontrol edin, satılmamış olanların işaretini kaldırın ve <b>Seçilenleri satıştan kaldır</b>'a basın. Yalnızca işaretli kitaplar kaldırılır.</li>
            </ol>
            <ul class="text-muted fs-8 mb-0 ps-3">
                <li>Görsel adı kayıtlı olmayan kitaplar (ör. elle eklenenler) kontrol edilemez ve <b>asla kaldırılmaz</b>. Görsel adları aktarım uygulamasıyla ya da <a href="excel.php">Excel'den Toplu Ekle</a> ("raf kodunu ve görsel adlarını doldur" işaretliyken) kaydedilir.</li>
                <li>Listeyi indirdikten sonra siteye eklediğiniz kitaplar listede olmadığı için satılmış görünebilir; her zaman güncel listeyi kullanın ve aday listesini kontrol edin.</li>
                <li>NadirKitap'ta <b>fotoğrafını değiştirdiğiniz</b> kitaplar yeni görsel adı aldığı için (site kaydı sonradan güncellenmediyse) satılmamış olsa da listede çıkabilir; bu kitapların işaretini kaldırın.</li>
                <li>Daha kolay yol: aktarım uygulamasında (<?= e(NK_SOLD_APP_VERSION) ?>) <b>"<?= e(NK_SOLD_APP_BUTTON) ?>"</b> düğmesi; satılanlar <a href="index.php#satilanlar">Satılanları Düşür</a> bölümünde listelenir.</li>
            </ul>
        </div>

        <?php if ($result): ?>
            <?php
            $cnt = count($result['candidates']);
            $st = $result['status'];
            ?>
            <div class="card border-0 shadow-sm rounded-4 p-4 mb-4" id="sxResult">
                <div class="fw-bold fs-6 mb-2"><i class="bi bi-clipboard-check text-success me-1"></i>Kontrol sonucu<?= $result['file'] !== '' ? ' <span class="text-muted fw-normal fs-7">— ' . e($result['file']) . '</span>' : '' ?></div>
                <div class="d-flex flex-wrap gap-2 mb-3 fs-7">
                    <span class="badge bg-secondary fs-7">Excel'de <?= (int)$result['rows'] ?> satır<?= $result['rows_named'] < $result['rows'] ? ' (' . (int)$result['rows_named'] . ' tanesinde görsel adı var)' : '' ?></span>
                    <span class="badge bg-primary fs-7">Sitede eşleştirilebilir <?= (int)$result['matchable'] ?> kitap</span>
                    <span class="badge bg-success fs-7"><?= (int)$result['found'] ?> tanesi Excel'de var</span>
                    <span class="badge bg-danger fs-7"><?= (int)($result['missing'] ?? $cnt) ?> tanesi yok (satılmış görünüyor)</span>
                    <span class="badge bg-light text-dark border fs-7"><?= (int)$result['unmatchable'] ?> kitapta görsel adı yok (kontrol edilemedi, dokunulmaz)</span>
                </div>
                <?php if ($st === 'no_names'): ?>
                    <div class="alert alert-warning fs-7 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Dosyanın Resim-1/2/3 sütunlarında NadirKitap görsel dosya adı (ör. Kitap_2026….jpg) bulunamadı. NadirKitap'tan indirdiğiniz ürün listesini seçtiğinizden ve sütunların doğru eşlendiğinden emin olun. Hiçbir kitap değiştirilmedi.</div>
                <?php elseif ($st === 'no_matchable'): ?>
                    <div class="alert alert-warning fs-7 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Dükkânınızda görsel adı kayıtlı satıştaki kitap yok, bu yüzden Excel ile kontrol yapılamıyor. Görsel adlarını kaydetmek için listeyi <a href="excel.php">Excel'den Toplu Ekle</a> sayfasında "raf kodunu ve görsel adlarını doldur" işaretli olarak bir kez yükleyin ya da aktarım uygulamasındaki <b>"<?= e(NK_SOLD_APP_BUTTON) ?>"</b> düğmesini kullanın. Hiçbir kitap değiştirilmedi.</div>
                <?php elseif ($st === 'foreign'): ?>
                    <div class="alert alert-danger fs-7 mb-0"><i class="bi bi-shield-exclamation me-1"></i><b>Bu Excel bu dükkâna ait görünmüyor.</b> Sitedeki eşleştirilebilir <?= (int)$result['matchable'] ?> kitabın yalnızca <?= (int)$result['found'] ?> tanesi dosyada bulundu (en az %<?= (int)round(NK_XLS_BELONG_MIN * 100) ?> beklenir). Başka bir dükkânın ya da eski/eksik bir listenin yüklenmiş olması muhtemel. Hiçbir kitap değiştirilmedi; NadirKitap'tan güncel ve tam listeyi indirip yeniden deneyin.</div>
                <?php elseif (!$cnt): ?>
                    <div class="alert alert-success fs-7 mb-0"><i class="bi bi-check-circle me-1"></i>Satılmış görünen kitap yok: sitedeki eşleştirilebilir kitapların hepsi Excel listesinde var.</div>
                <?php else: ?>
                    <?php if ($st === 'too_many'): ?>
                        <div class="alert alert-danger fs-7"><i class="bi bi-shield-exclamation me-1"></i><b>Satılmış görünen kitap sayısı beklenenden çok fazla</b> (eşleştirilebilir <?= (int)$result['matchable'] ?> kitabın <?= $cnt ?> tanesi). Liste eksik ya da başka bir dükkânın olabilir; güvenlik için toplu kaldırma kapalı. Güncel ve tam listeyi indirip yeniden deneyin, sorun sürerse yöneticiye bildirin.</div>
                    <?php else: ?>
                        <div class="alert alert-warning fs-7"><i class="bi bi-exclamation-triangle me-1"></i>Aşağıdaki <?= $cnt ?> kitap Excel listesinde bulunamadı. Listeyi indirdikten sonra eklediğiniz ya da NadirKitap'ta fotoğrafını değiştirdiğiniz kitaplar satılmamış olsa da burada çıkabilir. Satılmamış olanların işaretini kaldırıp <b>Seçilenleri satıştan kaldır</b>'a basın.</div>
                    <?php endif; ?>
                    <form method="POST" action="satilan_excel.php" id="sxDropForm" onsubmit="var n=this.querySelectorAll('.sx-row:checked').length; if(!n){alert('Hiç kitap seçilmedi.');return false;} return confirm(n + ' kitap satıştan kaldırılsın mı? Listeyi kontrol ettiğinizden emin olun.');">
                        <input type="hidden" name="action" value="drop">
                        <input type="hidden" name="token" value="<?= e($token) ?>">
                        <div class="table-responsive" style="max-height: 60vh;">
                            <table class="table table-sm align-middle fs-7 mb-0">
                                <thead class="table-light" style="position: sticky; top: 0; z-index: 1;"><tr>
                                    <th style="width: 30px;"><?php if ($st === 'ok'): ?><input type="checkbox" class="form-check-input" id="sxAll" checked title="Tümünü seç / kaldır"><?php endif; ?></th>
                                    <th style="width: 48px;"></th><th>Kitap</th><th>Raf Kodu</th><th class="text-end">Fiyat</th>
                                </tr></thead>
                                <tbody>
                                    <?php foreach ($cand_books as $b): ?>
                                        <tr>
                                            <td><input type="checkbox" class="form-check-input sx-row" name="ids[]" value="<?= (int)$b['id'] ?>" <?= $st === 'ok' ? 'checked' : 'disabled' ?>></td>
                                            <td><img src="../<?= e(cover_url($b['cover_image'])) ?>" alt="" loading="lazy" style="width: 36px; height: 50px; object-fit: cover;" class="rounded border"></td>
                                            <td><?= e($b['title']) ?><?= (int)$b['is_active'] ? '' : ' <span class="badge bg-secondary">zaten satışta değil</span>' ?></td>
                                            <td class="font-monospace"><?= e($b['shelf_code'] ?: '—') ?></td>
                                            <td class="text-end"><?= format_price($b['price']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($st === 'ok'): ?>
                            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3">
                                <div class="text-muted fs-8">Kaldırılan kitaplar silinmez; Kitaplarım listesinden yeniden satışa alınabilir.</div>
                                <button type="submit" class="btn btn-danger fw-bold"><i class="bi bi-x-octagon me-1"></i> Seçilenleri satıştan kaldır (<span id="sxCount"><?= $cnt ?></span>)</button>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </div>
        <?php elseif (isset($_GET['sonuc'])): ?>
            <div class="alert alert-warning fs-7">Kontrol sonucu bulunamadı ya da süresi doldu; dosyayı yeniden seçin.</div>
        <?php endif; ?>

        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
            <div class="fw-bold fs-6 mb-2"><i class="bi bi-upload text-danger me-1"></i><?= $result ? 'Başka bir dosya kontrol et' : 'NadirKitap ürün listesini seçin' ?></div>
            <div class="row g-3 align-items-end">
                <div class="col-lg-5">
                    <label class="form-label fw-semibold fs-7" for="sxFile">Dosya (.xlsx, .xls, .csv)</label>
                    <input type="file" id="sxFile" class="form-control" accept=".xlsx,.xls,.csv,.ods">
                </div>
                <div class="col-lg-3" id="sxSheetWrap" style="display:none">
                    <label class="form-label fw-semibold fs-7" for="sxSheet">Sayfa</label>
                    <select id="sxSheet" class="form-select"></select>
                </div>
            </div>
            <div id="sxMap" class="d-none mt-3">
                <div class="row g-2" id="sxMapGrid"></div>
                <div class="fs-7 mt-3" id="sxSummary"></div>
                <form method="POST" action="satilan_excel.php" id="sxCheckForm" class="mt-3">
                    <input type="hidden" name="action" value="check">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <input type="hidden" name="file" id="sxFileName">
                    <input type="hidden" name="rows" id="sxRows">
                    <button type="submit" class="btn btn-success fw-bold" id="sxCheck"><i class="bi bi-search me-1"></i> Kontrol Et</button>
                    <span class="text-muted fs-8 ms-2">Bu adımda hiçbir kitap değiştirilmez.</span>
                </form>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script src="excel-oku.js?v=<?= (int)@filemtime(__DIR__ . '/excel-oku.js') ?>"></script>
    <script>
    (function () {
        const $ = id => document.getElementById(id);
        const {esc, isImgName, IMG_KEYS} = XlsOku; // satici/excel-oku.js
        const LABELS = {image_url: 'Resim-1', image_2: 'Resim-2', image_3: 'Resim-3'};
        let wb = null, grid = [], map = {};

        // Aday listesi: tümünü seç ve seçili sayısı
        if ($('sxAll')) {
            const upd = () => { $('sxCount').textContent = document.querySelectorAll('.sx-row:checked').length; };
            $('sxAll').addEventListener('change', e => { document.querySelectorAll('.sx-row').forEach(c => c.checked = e.target.checked); upd(); });
            document.querySelectorAll('.sx-row').forEach(c => c.addEventListener('change', upd));
        }

        function loadSheet(name) {
            grid = XlsOku.sheetGrid(wb, name);
            const heads = grid[0] || [];
            const auto = XlsOku.autoMap(heads); // excel.php ile aynı başlık tanıma; yalnızca görsel sütunları kullanılır
            map = {};
            IMG_KEYS.forEach(k => { if (auto[k] !== undefined) map[k] = auto[k]; });
            $('sxMapGrid').innerHTML = IMG_KEYS.map(k => `<div class="col-md-4"><label class="form-label fw-semibold fs-8 mb-1">${LABELS[k]} sütunu</label>
                <select class="form-select form-select-sm sx-map" data-k="${k}"><option value="">— yok —</option>${heads.map((h, i) => `<option value="${i}" ${map[k] === i ? 'selected' : ''}>${esc(h || ('Sütun ' + (i + 1)))}</option>`).join('')}</select></div>`).join('');
            document.querySelectorAll('.sx-map').forEach(s => s.addEventListener('change', () => { map = {}; document.querySelectorAll('.sx-map').forEach(x => { if (x.value !== '') map[x.dataset.k] = +x.value; }); summary(); }));
            $('sxMap').classList.remove('d-none');
            summary();
        }
        function dataRows() { return grid.slice(1).map(r => IMG_KEYS.map(k => map[k] !== undefined ? String(r[map[k]] || '') : '')); }
        function summary() {
            const rows = dataRows();
            const named = rows.filter(r => r.some(isImgName)).length;
            const noCol = !Object.keys(map).length;
            $('sxSummary').innerHTML = `Dosyada <b>${rows.length}</b> satır; <b>${named}</b> tanesinde görsel dosya adı var.`
                + (noCol ? ' <span class="text-danger fw-semibold">Resim-1/2/3 sütunları bulunamadı; elle seçin.</span>'
                    : (!named ? ' <span class="text-danger fw-semibold">Seçilen sütunlarda görsel dosya adı (ör. Kitap_2026….jpg) yok; NadirKitap ürün listesini seçtiğinizden emin olun.</span>' : ''));
            $('sxCheck').disabled = noCol || !named;
        }

        $('sxFile').addEventListener('change', async e => {
            const f = e.target.files[0];
            if (!f) return;
            try {
                wb = await XlsOku.readFile(f);
                $('sxFileName').value = f.name;
                $('sxSheet').innerHTML = wb.SheetNames.map(n => `<option>${esc(n)}</option>`).join('');
                $('sxSheetWrap').style.display = wb.SheetNames.length > 1 ? '' : 'none';
                loadSheet(wb.SheetNames[0]);
            } catch (err) { alert('Dosya okunamadı: ' + err.message); }
        });
        $('sxSheet').addEventListener('change', e => loadSheet(e.target.value));
        $('sxCheckForm').addEventListener('submit', e => {
            // Sunucuya yalnızca görsel değerleri gider (boş satırlar atlanmaz: satır sayısı özette gösterilir)
            $('sxRows').value = JSON.stringify(dataRows());
            $('sxCheck').disabled = true;
            $('sxCheck').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Kontrol ediliyor...';
        });
    })();
    </script>
</body>
</html>
