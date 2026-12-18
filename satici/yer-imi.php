<?php
/**
 * SATICI PANELİ: YER İMİ DÜĞMESİ (kurulumsuz NadirKitap aktarımı)
 *  - Sahaf kendi aktarım anahtarını içeren yer imi düğmesini oluşturur (_nk_token.php); düğme yalnızca oluşturulduğu
 *    sayfada BİR KEZ gösterilir (anahtarın kendisi saklanmaz).
 *  - Anahtar listesi: oluşturma, son kullanım, bitiş; "İptal et".
 *  - Düğme NadirKitap sayfasında nk/aktar.js'i yükler; o da nk/api.php ile konuşur.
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

$store_id = (int)$store['id'];
if (empty($_SESSION['store_form_token'])) {
    $_SESSION['store_form_token'] = bin2hex(random_bytes(16));
}
$store_token = $_SESSION['store_form_token'];
header('Cache-Control: no-store');

$new_token = null; // yalnızca bu yanıtta gösterilir
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($store_token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, tekrar deneyin.');
        redirect('yer-imi.php');
    }
    if ($action === 'create') {
        // Tek kullanımlık form değeri: sayfa yenilenince (formun yeniden gönderilmesi) ikinci anahtar oluşmaz
        $nonce = (string)($_POST['nonce'] ?? '');
        $expected = (string)($_SESSION['bm_create_nonce'] ?? '');
        unset($_SESSION['bm_create_nonce']);
        if ($expected === '' || !hash_equals($expected, $nonce)) {
            set_flash('warning', 'Sayfa yenilendiği için yeni düğme oluşturulmadı. Gerekirse "Yer imi düğmesi oluştur"a yeniden basın.');
            redirect('yer-imi.php');
        }
        $label = trim((string)($_POST['label'] ?? ''));
        $new_token = nk_token_create($store_id, $label !== '' ? $label : 'Yer imi');
        log_action('Yer İmi Anahtarı Oluşturuldu', 'Stores', $store_id, $store['name'] . ($label !== '' ? ' (' . mb_substr($label, 0, 60) . ')' : ''));
    } elseif ($action === 'revoke') {
        $ok = nk_token_revoke($store_id, (int)($_POST['id'] ?? 0));
        if ($ok) log_action('Yer İmi Anahtarı İptal Edildi', 'Stores', $store_id, $store['name']);
        set_flash($ok ? 'success' : 'warning', $ok ? 'Düğme iptal edildi; o düğme artık çalışmaz. Yer imi çubuğunuzdan silebilirsiniz.' : 'Düğme bulunamadı ya da zaten iptal edilmiş.');
        redirect('yer-imi.php#anahtarlar');
    } else {
        redirect('yer-imi.php');
    }
}
$_SESSION['bm_create_nonce'] = bin2hex(random_bytes(16));

$base = rtrim(SITE_URL, '/');
$bookmarklet = '';
if ($new_token !== null) {
    // Sözleşmedeki kısa yer imi: anahtar ve adres JS dizgesi olarak güvenle gömülür, bağlantı için tamamı kodlanır
    $jf = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
    $src = '(function(){window.__YNC={t:' . json_encode($new_token, $jf) . ',b:' . json_encode($base, $jf) . '};'
        . 'var s=document.createElement(\'script\');s.src=' . json_encode($base . '/nk/aktar.js?v=', $jf) . '+Date.now();'
        . '(document.head||document.documentElement).appendChild(s);})();';
    $bookmarklet = 'javascript:' . rawurlencode($src);
}

$tokens = nk_token_list($store_id);
$active_count = count(array_filter($tokens, function ($t) { return $t['active']; }));
$book_count = (int)(db_fetch("SELECT COUNT(*) as cnt FROM books WHERE store_id = ? AND is_active = 1", [$store_id])['cnt'] ?? 0);
$to_ship = so_to_ship_count($store_id);
$bq_unread = bq_unread_count($store_id);
$fmt = function ($d) { return $d ? date('d.m.Y H:i', strtotime((string)$d)) : '—'; };
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Yer İmi Düğmesi | <?= e($store['name']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .bm-btn { display: inline-block; padding: 10px 20px; border-radius: 8px; background: #c8102e; color: #fff; font-weight: 700; text-decoration: none; cursor: grab; border: 2px dashed rgba(255,255,255,.65); box-shadow: 0 2px 6px rgba(200,16,46,.35); }
        .bm-btn:hover { color: #fff; background: #a50d26; }
        .bm-code { width: 100%; height: 90px; font: 12px/1.4 ui-monospace, Consolas, monospace; resize: vertical; }
        .step-num { width: 28px; height: 28px; border-radius: 50%; background: #c8102e; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: 0 0 28px; }
    </style>
    <link rel="icon" href="/favicon.ico?v=4" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=4"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=4">
</head>
<body class="bg-light">
    <nav class="bg-dark text-white py-2 mb-4 shadow">
        <div class="container-xl d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="bg-white rounded-3 p-1"><img src="../assets/images/logo_horizontal.png?v=4" alt="Kitapların Efendisi" style="height: 40px;"></span>
                <div>
                    <div class="fw-bold"><i class="bi bi-shop text-danger me-1"></i><?= e($store['name']) ?></div>
                    <small class="text-secondary">Satıcı Paneli • <?= $book_count ?> aktif kitap</small>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="../magaza.php?s=<?= urlencode($store['slug']) ?>" target="_blank" class="btn btn-outline-light btn-sm"><i class="bi bi-box-arrow-up-right me-1"></i>Vitrinim</a>
                <a href="logout.php" class="btn btn-danger btn-sm"><i class="bi bi-power me-1"></i>Çıkış</a>
            </div>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <?= get_flash() ?>
        <ul class="nav nav-pills mb-4 bg-white p-2 rounded-4 shadow-sm border">
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php"><i class="bi bi-shop me-1"></i> Dükkânım</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php?tab=siparis"><i class="bi bi-box-seam me-1"></i> Siparişler<?= $to_ship ? ' <span class="badge bg-warning text-dark">' . $to_ship . '</span>' : '' ?></a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php?tab=gorsel"><i class="bi bi-images me-1"></i> Toplu Görsel</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php?tab=hakedis"><i class="bi bi-wallet2 me-1"></i> Hakedişlerim</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php?tab=rapor"><i class="bi bi-graph-up-arrow me-1"></i> Ziyaret & Satış Raporu</a></li>
            <li class="nav-item"><a class="nav-link fw-semibold text-secondary" href="index.php?tab=mesaj"><i class="bi bi-chat-dots me-1"></i> Mesajlar<?= $bq_unread ? ' <span class="badge bg-warning text-dark">' . $bq_unread . '</span>' : '' ?></a></li>
            <li class="nav-item"><a class="nav-link fw-semibold active bg-danger text-white" href="yer-imi.php"><i class="bi bi-bookmark-star me-1"></i> Yer İmi Düğmesi</a></li>
        </ul>

        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-body p-4">
                <h1 class="h4 fw-bold mb-2"><i class="bi bi-bookmark-star text-danger me-1"></i> Kurulumsuz aktarım: Yer imi düğmesi <span class="badge bg-success fs-8 align-middle">Önerilen</span></h1>
                <p class="text-muted mb-2">Hiçbir program kurmadan, tarayıcınızın yer imi çubuğuna eklediğiniz tek bir düğmeyle NadirKitap mağazanızı buraya aktarırsınız:
                    <b>satılanları düşürür</b>, <b>yeni kitapları fotoğraflarıyla aktarır</b> ve <b>tüm mağazayı eşitler</b> (fiyat, stok, raf kodu).</p>
                <ul class="text-muted fs-7 mb-0">
                    <li><b>Google Chrome</b> ya da <b>Microsoft Edge</b> ile kullanın (bilgisayarda).</li>
                    <li>Yer imi çubuğu görünmüyorsa <kbd>Ctrl</kbd> + <kbd>Shift</kbd> + <kbd>B</kbd> ile açın.</li>
                    <li>Düğme NadirKitap'ı yalnızca <b>okur</b>: orada hiçbir şeyi değiştirmez, silmez ya da göndermez. NadirKitap şifreniz bize gelmez.</li>
                </ul>
            </div>
        </div>

        <?php if ($new_token !== null): ?>
            <div class="card border-0 shadow-sm rounded-4 mb-4 border-start border-success border-4" id="yeni-dugme">
                <div class="card-body p-4">
                    <h2 class="h5 fw-bold mb-2"><i class="bi bi-check-circle-fill text-success me-1"></i> Düğmeniz hazır — şimdi yer imi çubuğuna ekleyin</h2>
                    <div class="alert alert-warning fs-7 py-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>Bu düğme <b>yalnızca şimdi, bu sayfada bir kez</b> gösterilir. Sayfadan çıkmadan ekleyin. Düğmeyi (ya da kodunu) kimseyle paylaşmayın: düğmeye sahip olan mağazanıza kitap aktarabilir.</div>
                    <p class="mb-2"><b>Kolay yol:</b> aşağıdaki kırmızı düğmeyi farenizle tutup yer imi çubuğuna <b>sürükleyip bırakın</b>.</p>
                    <div class="my-3"><a class="bm-btn" href="<?= e($bookmarklet) ?>" onclick="alert('Bu düğmeye burada tıklamayın: tutup yer imi çubuğuna sürükleyin, sonra NadirKitap sayfasındayken oradan tıklayın.');return false;">📚 kitapaktar</a></div>
                    <p class="mb-1"><b>Sürükleme olmazsa elle ekleyin:</b></p>
                    <ol class="fs-7">
                        <li>Aşağıdaki <b>Kodu kopyala</b> düğmesine basın.</li>
                        <li>Yer imi çubuğuna sağ tıklayın → <b>Sayfa ekle…</b> (Edge'de <b>Sık kullanılanı ekle</b>) seçin.</li>
                        <li>Ad kutusuna <code>📚 kitapaktar</code>, Adres (URL) kutusuna kopyaladığınız kodu yapıştırıp kaydedin.</li>
                    </ol>
                    <textarea id="bmCode" class="form-control bm-code" readonly><?= e($bookmarklet) ?></textarea>
                    <div class="d-flex align-items-center gap-2 mt-2">
                        <button type="button" class="btn btn-dark btn-sm fw-semibold" id="bmCopy"><i class="bi bi-clipboard me-1"></i> Kodu kopyala</button>
                        <span id="bmCopied" class="text-success fw-semibold fs-7"></span>
                    </div>
                    <p class="text-muted fs-8 mt-3 mb-0">Eski bir düğmeniz varsa onu yer imi çubuğundan silin; gerekirse aşağıdaki listeden iptal edin.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h2 class="h5 fw-bold mb-2">1. Düğmenizi oluşturun</h2>
                    <p class="text-muted fs-7 mb-3">Düğmeye size özel bir aktarım anahtarı konur; 180 gün geçerlidir. Düğme yalnızca oluşturulduğu anda bir kez gösterilir; kaybederseniz yenisini oluşturursunuz.</p>
                    <form method="POST" action="yer-imi.php" class="row g-2 align-items-end">
                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                        <input type="hidden" name="nonce" value="<?= e($_SESSION['bm_create_nonce']) ?>">
                        <input type="hidden" name="action" value="create">
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label fs-7 fw-semibold" for="bmLabel">Hangi bilgisayar için? <span class="text-muted fw-normal">(isteğe bağlı)</span></label>
                            <input type="text" id="bmLabel" name="label" class="form-control" maxlength="60" placeholder="ör. Dükkân bilgisayarı">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-danger fw-semibold"><i class="bi bi-bookmark-plus me-1"></i> Yer imi düğmesi oluştur</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-body p-4">
                <h2 class="h5 fw-bold mb-3">2. Nasıl kullanılır?</h2>
                <div class="d-flex gap-3 mb-3"><span class="step-num">1</span><div>NadirKitap'a (<b>www.nadirkitap.com</b>) kendi sahaf hesabınızla <b>giriş yapın</b>.</div></div>
                <div class="d-flex gap-3 mb-3"><span class="step-num">2</span><div>Herhangi bir NadirKitap sayfasındayken yer imi çubuğundaki <b>📚 kitapaktar</b> düğmesine tıklayın. Sağ üstte kitapaktar paneli açılır.</div></div>
                <div class="d-flex gap-3 mb-3"><span class="step-num">3</span><div>Panelden işlemi seçin:
                    <ul class="mb-0 fs-7">
                        <li><b>Satılanları düşür</b> — NadirKitap'taki "Sattıklarım" listesine bakar; satılan kitaplar burada satıştan kalkar (çok stoklu kitapların stoğu NadirKitap'taki güncel stokla eşitlenir).</li>
                        <li><b>Yeni kitapları aktar</b> — sitede henüz olmayan kitaplarınızı fotoğraflarıyla aktarır (fotoğraflardaki filigran temizlenir).</li>
                        <li><b>Tüm mağazayı eşitle</b> — mağazanızın bütün sayfalarını okur; fiyat, stok ve raf kodlarını günceller. NadirKitap'ta artık görünmeyen kitaplar hemen silinmez: <a href="index.php#satilanlar">Satılanları Düşür</a> bölümünde onayınızı bekler.</li>
                    </ul>
                </div></div>
                <div class="alert alert-info fs-7 mb-0"><i class="bi bi-hourglass-split me-1"></i><b>Tüm mağazayı eşitle uzun sürer</b> (NadirKitap'ı yormamak için sayfalar arasında birkaç saniye beklenir; binlerce kitapta saatler sürebilir). Bu sırada <b>NadirKitap sekmesini kapatmayın</b> ve bilgisayarı uyku moduna almayın. Yarıda kalırsa düğmeye yeniden tıklayıp kaldığı yerden devam edebilirsiniz; tüm sayfalar okunmadan hiçbir kitap satılmış sayılmaz.</div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 mb-4" id="anahtarlar">
            <div class="card-header bg-white p-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <b>Düğmelerim</b>
                <span class="text-muted fs-8"><?= $active_count ?> etkin düğme • en çok <?= (int)NK_TOKEN_MAX_ACTIVE ?> (fazlası oluşturulunca en eskisi iptal olur)</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 fs-7">
                    <thead class="table-light fs-8"><tr><th class="ps-3">Ad</th><th>Oluşturma</th><th>Son kullanım</th><th>Bitiş</th><th>Durum</th><th class="pe-3"></th></tr></thead>
                    <tbody>
                    <?php if (!$tokens): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">Henüz düğme oluşturmadınız.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($tokens as $t): ?>
                        <tr>
                            <td class="ps-3"><?= e($t['label'] ?: 'Yer imi') ?></td>
                            <td><?= e($fmt($t['created_at'])) ?></td>
                            <td><?= e($fmt($t['last_used_at'])) ?></td>
                            <td><?= e($fmt($t['expires_at'])) ?></td>
                            <td>
                                <?php if ($t['active']): ?><span class="badge bg-success">Etkin</span>
                                <?php elseif ($t['revoked_at']): ?><span class="badge bg-secondary">İptal edildi</span>
                                <?php else: ?><span class="badge bg-warning text-dark">Süresi doldu</span><?php endif; ?>
                            </td>
                            <td class="pe-3 text-end">
                                <?php if ($t['active']): ?>
                                    <form method="POST" action="yer-imi.php" class="d-inline" onsubmit="return confirm('Bu düğme iptal edilsin mi? İptal edilen düğme bir daha çalışmaz.');">
                                        <input type="hidden" name="token" value="<?= e($store_token) ?>">
                                        <input type="hidden" name="action" value="revoke">
                                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-x-circle me-1"></i>İptal et</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="alert alert-light border rounded-4 fs-7">
            <i class="bi bi-pc-display me-1"></i>Yer imini kullanamayanlar için kitapaktar'ın <b>masaüstü uygulaması</b> da kullanılabilir.
            <a href="index.php#aktarim" class="fw-semibold">Uygulamayı indirme bölümüne git</a>.
        </div>
    </main>
    <?php if ($new_token !== null): ?>
    <script>
    document.getElementById('bmCopy').addEventListener('click', function () {
        var t = document.getElementById('bmCode'), m = document.getElementById('bmCopied');
        function ok() { m.textContent = 'Kopyalandı'; setTimeout(function () { m.textContent = ''; }, 2500); }
        function old() { t.select(); try { document.execCommand('copy'); ok(); } catch (e) { m.textContent = 'Kopyalanamadı: kutudaki kodu seçip Ctrl+C yapın.'; } }
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t.value).then(ok, old); } else { old(); }
    });
    </script>
    <?php endif; ?>
</body>
</html>
