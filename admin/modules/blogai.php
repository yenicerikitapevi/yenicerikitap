<?php
/**
 * ADMIN MODULE: Yapay Zekâ İncelemeleri (p=BlogAi)
 * Kuyruğa kitap ekler, ayarları tutar, taslak yazdırır. Yalnızca TASLAK üretir; yayın her zaman editörün elindedir.
 */
if (!defined('SITE_URL')) exit;
blog_ensure_schema();
blogai_ensure_schema();
$base_url = 'index.php?p=BlogAi';
$csrf = blog_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!blog_csrf_ok()) {
        set_flash('danger', 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        redirect($base_url);
    }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'settings') {
        $was = blogai_enabled();
        blogai_save_settings($_POST);
        log_action('Blog YZ Ayarları', 'Blog', 0, 'Özellik ' . (blogai_enabled() ? 'AÇIK' : 'kapalı') . ($was !== blogai_enabled() ? ' (değişti)' : ''));
        set_flash('success', 'Ayarlar kaydedildi.');
    } elseif ($act === 'add') {
        $err = blogai_queue_add((int)($_POST['book_id'] ?? 0));
        set_flash($err ? 'warning' : 'success', $err ?: 'Kitap kuyruğa eklendi.');
    } elseif ($act === 'remove') {
        db_query("UPDATE blog_ai_queue SET status = 'iptal' WHERE id = ? AND status IN ('bekliyor','hata')", [(int)($_POST['id'] ?? 0)]);
        set_flash('success', 'Kuyruktan çıkarıldı.');
    } elseif ($act === 'retry') {
        db_query("UPDATE blog_ai_queue SET status = 'bekliyor', attempts = 0, last_error = NULL WHERE id = ? AND status = 'hata'", [(int)($_POST['id'] ?? 0)]);
        set_flash('success', 'Yeniden denenmek üzere sıraya alındı.');
    }
    redirect($base_url . (($_POST['q'] ?? '') !== '' ? '&q=' . rawurlencode((string)$_POST['q']) : ''));
}

$on = blogai_enabled();
$q = trim((string)($_GET['q'] ?? ''));
$found = $q !== '' ? blogai_book_search($q) : [];
$queue = db_fetch_all("SELECT q.*, b.title, a.name AS author_name FROM blog_ai_queue q LEFT JOIN books b ON b.id = q.book_id LEFT JOIN authors a ON a.id = b.author_id
                       WHERE q.status <> 'iptal' ORDER BY q.id DESC LIMIT 100");
$runs = db_fetch_all("SELECT r.*, b.title FROM blog_ai_runs r LEFT JOIN books b ON b.id = r.book_id ORDER BY r.id DESC LIMIT 30");
$spend = blogai_month_spend();
$budget = (float)blogai_get('blogai_budget');
$week = blogai_week_count();
$st = ['bekliyor' => ['Sırada', 'secondary'], 'uretiliyor' => ['Yazılıyor', 'info'], 'yazildi' => ['Yazıldı', 'success'], 'hata' => ['Hata', 'danger'],
       'calisiyor' => ['Çalışıyor', 'info'], 'basarili' => ['Taslak hazır', 'success'], 'kalite' => ['Kalite kontrolünden geçmedi', 'warning']];
$badge = function ($s) use ($st) { $x = $st[$s] ?? [$s, 'secondary']; return '<span class="badge bg-' . $x[1] . ($x[1] === 'warning' ? ' text-dark' : '') . '">' . e($x[0]) . '</span>'; };
$sel = function ($v, $cur) { return $v === $cur ? ' selected' : ''; };
$cron_url = abs_url('api/blog_cron.php');
$secret_ok = strlen((string)getenv('BLOG_CRON_SECRET')) >= 16;
$key_ok = (string)getenv('ANTHROPIC_API_KEY') !== '';
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h5 class="fw-bold text-dark mb-0"><i class="bi bi-robot text-danger me-2"></i>Yapay Zekâ Kitap İncelemeleri</h5>
    <a href="index.php?p=Blog&durum=taslak" class="btn btn-outline-secondary btn-sm rounded-pill px-3">Taslakları gör</a>
</div>

<?php if (!$on): ?>
    <div class="alert alert-secondary"><strong>Özellik kapalı.</strong> Açılana kadar hiçbir inceleme yazılmaz. Üretilen yazılar her zaman <strong>taslak</strong> olarak kaydedilir; otomatik yayın yoktur.</div>
<?php endif; ?>
<?php if (!$key_ok): ?>
    <div class="alert alert-warning">Sunucuda <code>ANTHROPIC_API_KEY</code> ortam değişkeni tanımlı değil; anahtar olmadan inceleme yazılamaz.</div>
<?php endif; ?>

<div class="row g-3">
<div class="col-lg-5">
    <form method="POST" class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="settings">
        <h6 class="fw-bold mb-3">Ayarlar</h6>
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="aiOn" <?= $on ? 'checked' : '' ?>><label class="form-check-label fw-semibold" for="aiOn">Yapay zekâ incelemeleri açık</label></div>
        <div class="row g-2 mb-2">
            <div class="col-6"><label class="form-label fs-8 mb-0">Haftada kaç taslak</label><input type="number" min="1" max="14" name="weekly" class="form-control form-control-sm" value="<?= (int)blogai_get('blogai_weekly') ?>"></div>
            <div class="col-6"><label class="form-label fs-8 mb-0">Aylık bütçe sınırı (USD)</label><input type="text" name="budget" class="form-control form-control-sm" value="<?= e(blogai_get('blogai_budget')) ?>"></div>
            <div class="col-6"><label class="form-label fs-8 mb-0">En az kelime</label><input type="number" name="min_words" class="form-control form-control-sm" value="<?= (int)blogai_get('blogai_min_words') ?>"></div>
            <div class="col-6"><label class="form-label fs-8 mb-0">Web araması sayısı (en çok)</label><input type="number" min="0" max="10" name="max_searches" class="form-control form-control-sm" value="<?= (int)blogai_get('blogai_max_searches') ?>"></div>
        </div>
        <details class="mb-3"><summary class="fs-8 text-muted" style="cursor:pointer">Gelişmiş (model, araç, maliyet)</summary>
            <div class="row g-2 mt-1">
                <div class="col-12"><label class="form-label fs-8 mb-0">Model</label><input type="text" name="model" class="form-control form-control-sm" value="<?= e(blogai_get('blogai_model')) ?>"></div>
                <div class="col-8"><label class="form-label fs-8 mb-0">Web arama aracı sürümü</label><select name="tool" class="form-select form-select-sm"><?php foreach (BLOGAI_TOOLS as $t): ?><option value="<?= e($t) ?>"<?= $sel($t, blogai_get('blogai_tool')) ?>><?= $t === 'none' ? 'Web araması yok' : e($t) ?></option><?php endforeach; ?></select></div>
                <div class="col-4"><label class="form-label fs-8 mb-0">Efor</label><select name="effort" class="form-select form-select-sm"><?php foreach (BLOGAI_EFFORTS as $t): ?><option<?= $sel($t, blogai_get('blogai_effort')) ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                <div class="col-6"><label class="form-label fs-8 mb-0">max_tokens</label><input type="number" name="max_tokens" class="form-control form-control-sm" value="<?= (int)blogai_get('blogai_max_tokens') ?>"></div>
                <div class="col-6"></div>
                <div class="col-4"><label class="form-label fs-8 mb-0">Girdi $/1M</label><input type="text" name="price_in" class="form-control form-control-sm" value="<?= e(blogai_get('blogai_price_in')) ?>"></div>
                <div class="col-4"><label class="form-label fs-8 mb-0">Çıktı $/1M</label><input type="text" name="price_out" class="form-control form-control-sm" value="<?= e(blogai_get('blogai_price_out')) ?>"></div>
                <div class="col-4"><label class="form-label fs-8 mb-0">Arama $/1000</label><input type="text" name="price_search" class="form-control form-control-sm" value="<?= e(blogai_get('blogai_price_search')) ?>"></div>
            </div>
            <div class="fs-8 text-muted mt-1">Maliyet kaydı bu birim fiyatlardan hesaplanan bir TAHMİNDİR; gerçek tutar için Anthropic konsoluna bakın.</div>
        </details>
        <button class="btn btn-danger rounded-pill w-100" type="submit">Ayarları kaydet</button>
    </form>

    <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <h6 class="fw-bold mb-2">Bu ay / bu hafta</h6>
        <div class="fs-7">Tahmini harcama: <strong>$<?= number_format($spend, 2) ?></strong> / $<?= e(number_format($budget, 2)) ?></div>
        <div class="progress mb-2" style="height:6px"><div class="progress-bar bg-<?= $spend >= $budget ? 'danger' : 'success' ?>" style="width:<?= $budget > 0 ? min(100, round($spend / $budget * 100)) : 0 ?>%"></div></div>
        <div class="fs-7">Bu hafta üretilen taslak: <strong><?= (int)$week ?></strong> / <?= (int)blogai_get('blogai_weekly') ?></div>
    </div>

    <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <h6 class="fw-bold mb-2">Kendiliğinden çalıştırma</h6>
        <p class="fs-8 text-muted mb-2">Sunucuda zamanlanmış görev (cron) yok. cron-job.org gibi ücretsiz bir servisle <strong>saatte bir</strong> aşağıdaki adrese <strong>POST</strong> isteği attırın; her çağrıda haftalık hedef ve aylık bütçe dolmadıysa kuyruktan bir taslak yazılır.</p>
        <div class="fs-8"><code><?= e($cron_url) ?></code></div>
        <div class="fs-8 mt-1">Başlık: <code>X-Cron-Secret: &lt;BLOG_CRON_SECRET değeri&gt;</code></div>
        <div class="fs-8 mt-2">Durum: <?= $secret_ok ? '<span class="badge bg-success">BLOG_CRON_SECRET tanımlı</span>' : '<span class="badge bg-secondary">BLOG_CRON_SECRET tanımlı değil (uç nokta kapalı)</span>' ?></div>
        <div class="fs-8 text-muted mt-1">Gizli anahtar en az 16 karakter, rastgele ve uzun olmalı; Render ortam değişkenlerine yazılır.</div>
    </div>
</div>

<div class="col-lg-7">
    <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <h6 class="fw-bold mb-2">Kuyruğa kitap ekle <span class="fw-normal text-muted fs-8">(yalnızca satışta ve stokta olanlar)</span></h6>
        <form method="GET" class="d-flex gap-2 mb-2"><input type="hidden" name="p" value="BlogAi"><input type="search" name="q" class="form-control form-control-sm" placeholder="Kitap adı, yazar ya da kitap no" value="<?= e($q) ?>"><button class="btn btn-outline-dark btn-sm">Ara</button></form>
        <?php if ($q !== '' && !$found): ?><div class="fs-8 text-muted">Stokta eşleşen kitap yok.</div><?php endif; ?>
        <?php foreach ($found as $b): ?>
            <form method="POST" class="d-flex justify-content-between align-items-center border rounded-3 px-2 py-1 mb-1">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="add"><input type="hidden" name="book_id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                <span class="fs-8"><strong><?= e($b['title']) ?></strong> <span class="text-muted"><?= e($b['author_name'] ?? '') ?> · stok <?= (int)$b['stock'] ?></span></span>
                <button class="btn btn-sm btn-outline-danger rounded-pill">Ekle</button>
            </form>
        <?php endforeach; ?>
    </div>

    <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0">Kuyruk</h6>
            <button type="button" class="btn btn-danger btn-sm rounded-pill px-3" id="aiRun" data-q="0" <?= $on ? '' : 'disabled title="Özellik kapalı"' ?>><i class="bi bi-magic me-1"></i>Şimdi taslak yaz</button>
        </div>
        <div id="aiMsg" class="fs-8 mb-2"></div>
        <div class="table-responsive"><table class="table table-sm align-middle fs-8 mb-0">
            <thead><tr><th>Kitap</th><th>Durum</th><th></th></tr></thead><tbody>
            <?php foreach ($queue as $r): ?>
                <tr><td><?= e($r['title'] ?? ('#' . $r['book_id'])) ?><div class="text-muted"><?= e($r['author_name'] ?? '') ?></div><?php if ($r['last_error']): ?><div class="text-danger"><?= e($r['last_error']) ?></div><?php endif; ?></td>
                    <td><?= $badge($r['status']) ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($r['post_id']): ?><a class="btn btn-sm btn-outline-secondary rounded-pill" href="index.php?p=Blog&edit=<?= (int)$r['post_id'] ?>">Taslak</a><?php endif; ?>
                        <?php if (in_array($r['status'], ['bekliyor', 'hata'], true)): ?>
                            <?php if ($on): ?><button type="button" class="btn btn-sm btn-outline-dark rounded-pill ai-one" data-q="<?= (int)$r['id'] ?>">Bunu yaz</button><?php endif; ?>
                            <form method="POST" class="d-inline"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <?php if ($r['status'] === 'hata'): ?><button name="action" value="retry" class="btn btn-sm btn-outline-secondary rounded-pill">Yeniden dene</button><?php endif; ?>
                                <button name="action" value="remove" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Kuyruktan çıkarılsın mı?')">Çıkar</button></form>
                        <?php endif; ?>
                    </td></tr>
            <?php endforeach; ?>
            <?php if (!$queue): ?><tr><td colspan="3" class="text-muted">Kuyruk boş.</td></tr><?php endif; ?>
            </tbody></table></div>
    </div>

    <div class="card border-0 shadow-sm rounded-4 p-3 mb-3">
        <h6 class="fw-bold mb-2">Üretim kayıtları</h6>
        <div class="table-responsive"><table class="table table-sm align-middle fs-8 mb-0">
            <thead><tr><th>Zaman</th><th>Kitap</th><th>Durum</th><th class="text-end">Tahmini maliyet</th><th>Not / hata</th></tr></thead><tbody>
            <?php foreach ($runs as $r): ?>
                <tr><td class="text-nowrap"><?= e(blog_local($r['created_at'], 'd.m H:i')) ?><div class="text-muted"><?= e($r['trigger_by'] ?? '') ?></div></td>
                    <td><?= e($r['title'] ?? '') ?></td><td><?= $badge($r['status']) ?></td>
                    <td class="text-end">$<?= number_format((float)$r['cost_usd'], 3) ?><div class="text-muted"><?= (int)$r['input_tokens'] ?>/<?= (int)$r['output_tokens'] ?> jeton, <?= (int)$r['searches'] ?> arama</div></td>
                    <td><?= e($r['gate_note'] ?: $r['error'] ?: '') ?><?php if ($r['post_id']): ?> <a href="index.php?p=Blog&edit=<?= (int)$r['post_id'] ?>">yazı</a><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$runs): ?><tr><td colspan="5" class="text-muted">Henüz üretim yok.</td></tr><?php endif; ?>
            </tbody></table></div>
    </div>
</div>
</div>

<script>
(function () {
    var CSRF = <?= json_encode($csrf) ?>, msg = document.getElementById('aiMsg'), timer = null;
    function post(action, extra) {
        var fd = new FormData(); fd.append('csrf', CSRF); fd.append('action', action);
        for (var k in (extra || {})) fd.append(k, extra[k]);
        return fetch('blogai_api.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); });
    }
    function poll() {
        post('status').then(function (j) {
            if (j.busy) { msg.className = 'fs-8 mb-2 text-primary'; msg.textContent = 'Taslak arka planda yazılıyor... (birkaç dakika sürebilir, sayfadan ayrılabilirsiniz)'; return; }
            clearInterval(timer);
            var r = j.run;
            msg.className = 'fs-8 mb-2 ' + (r && r.status === 'hata' ? 'text-danger' : 'text-success');
            msg.textContent = r ? (r.status === 'hata' ? 'Hata: ' + (r.error || '') : 'Tamamlandı.') : 'Tamamlandı.';
            setTimeout(function () { location.reload(); }, 1200);
        }).catch(function () {});
    }
    function start(q) {
        msg.className = 'fs-8 mb-2'; msg.textContent = 'Başlatılıyor...';
        post('run', {queue_id: q}).then(function (j) {
            if (!j.ok) { msg.className = 'fs-8 mb-2 text-danger'; msg.textContent = j.msg; return; }
            timer = setInterval(poll, 4000); poll();
        }).catch(function () { msg.className = 'fs-8 mb-2 text-danger'; msg.textContent = 'İstek gönderilemedi.'; });
    }
    var main = document.getElementById('aiRun');
    if (main) main.addEventListener('click', function () { start(0); });
    document.querySelectorAll('.ai-one').forEach(function (b) { b.addEventListener('click', function () { start(b.dataset.q); }); });
    post('status').then(function (j) { if (j.busy) timer = setInterval(poll, 4000), poll(); }).catch(function () {});
})();
</script>
