<?php
/**
 * ADMIN MODULE: Messages (p=Messages) - İletişim formundan gelen mesajlar
 */
if (!defined('SITE_URL')) exit;

// Ürün sayfasından Kitapların Efendisi'ne gelen soruya yanıt
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bq_reply') {
    [$ok, $msg] = bq_reply((int)($_POST['qid'] ?? 0), null, $_POST['reply'] ?? '');
    if ($ok) log_action('Müşteri Sorusu Yanıtlandı', 'Messages', (int)$_POST['qid'], '');
    set_flash($ok ? 'success' : 'danger', $msg);
    redirect('index.php?p=Messages');
}

// İletişim formu mesajına panelden yanıt (müşteriye e-postayla gider)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cm_reply') {
    $mid = (int)($_POST['message_id'] ?? 0);
    [$ok, $msg] = cm_reply($mid, $_POST['reply'] ?? '');
    if ($ok) {
        log_action('İletişim Mesajı Yanıtlandı', 'Messages', $mid, '');
    } else {
        $_SESSION['cm_reply_draft'] = [$mid => mb_substr((string)($_POST['reply'] ?? ''), 0, 5000)];
    }
    set_flash($ok ? 'success' : 'danger', $msg);
    redirect('index.php?p=Messages#cm-' . $mid);
}

// Toplu işlem: seçilenleri sil / hepsini okundu say (reklam mesajlarını temizlemek için)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cm_bulk') {
    if (($_POST['op'] ?? '') === 'read_all') {
        db_query("UPDATE contact_messages SET is_read = 1 WHERE is_read = 0");
        set_flash('success', 'Bütün mesajlar okundu sayıldı.');
    } else {
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
        if ($ids) {
            db_query("DELETE FROM contact_messages WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")", $ids);
            log_action('Mesajlar Silindi', 'Messages', null, count($ids) . ' iletişim mesajı silindi.');
            set_flash('success', count($ids) . ' mesaj silindi.');
        } else {
            set_flash('warning', 'Önce silinecek mesajları işaretleyin.');
        }
    }
    redirect('index.php?p=Messages');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['message_id'])) {
    $message_id = (int)$_POST['message_id'];
    if (isset($_POST['mark_read'])) {
        db_query("UPDATE contact_messages SET is_read = 1 WHERE id = ?", [$message_id]);
        set_flash('success', 'Mesaj okundu olarak işaretlendi.');
    } elseif (isset($_POST['delete_message'])) {
        db_query("DELETE FROM contact_messages WHERE id = ?", [$message_id]);
        log_action('Mesaj Silindi', 'Messages', $message_id, 'İletişim mesajı silindi.');
        set_flash('success', 'Mesaj silindi.');
    }
    redirect('index.php?p=Messages');
}

$messages = db_fetch_all("SELECT * FROM contact_messages ORDER BY is_read ASC, id DESC LIMIT 200");
$cm_draft = $_SESSION['cm_reply_draft'] ?? [];
unset($_SESSION['cm_reply_draft']);
// Bağlantı içeren / Türkçe olmayan mesajlar reklam olabilir (yalnızca işaret; silmek yöneticinin kararı)
$cm_spam = function ($m) {
    $t = $m['subject'] . ' ' . $m['message'];
    return (bool)preg_match('~https?://|www\.|telegra\.ph|\$\s?\d|[\x{10A0}-\x{10FF}\x{0400}-\x{04FF}]~u', $t);
};
$bq_store_counts = db_fetch_all("SELECT s.name, COUNT(*) AS cnt, SUM(CASE WHEN q.reply IS NULL THEN 1 ELSE 0 END) AS waiting FROM book_questions q JOIN stores s ON s.id = q.store_id GROUP BY s.id, s.name ORDER BY waiting DESC");
?>

<div class="mb-4">
    <h5 class="fw-bold text-dark mb-1">Kitap Soruları <?= ($bq_n = bq_unread_count(null)) ? '<span class="badge bg-warning text-dark">' . $bq_n . ' yanıt bekliyor</span>' : '' ?></h5>
    <p class="text-muted fs-7 mb-2">Müşterilerin Kitapların Efendisi kitaplarında “Satıcıya soru sor” ile gönderdiği sorular. Yanıtınız müşteriye e-postayla gider.</p>
    <div class="card border-0 shadow-sm rounded-4"><?php $bq_rows = bq_list(null); bq_mark_seller_read(null); ?><?= bq_list_html($bq_rows, 'index.php?p=Messages', '', '../') ?></div>
    <?php if ($bq_store_counts): ?>
        <div class="fs-8 text-muted mt-2">Sahaflara gelen sorular (kendi panellerinden yanıtlanır):
            <?php foreach ($bq_store_counts as $sc): ?><span class="me-2"><b><?= e($sc['name']) ?></b> <?= (int)$sc['cnt'] ?> soru<?= $sc['waiting'] ? ', ' . (int)$sc['waiting'] . ' bekliyor' : '' ?></span><?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div>
        <h5 class="fw-bold text-dark mb-1">İletişim Formu Mesajları</h5>
        <p class="text-muted fs-7 mb-0">Sitedeki iletişim sayfasından gönderilen mesajlar. Yanıtınızı aşağıdaki kutuya yazın; müşteriye e-postayla gider.</p>
    </div>
    <?php if (!empty($messages)): ?>
    <div class="d-flex gap-2">
        <form method="POST" action="index.php?p=Messages"><input type="hidden" name="action" value="cm_bulk"><input type="hidden" name="op" value="read_all">
            <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-check2-all me-1"></i>Hepsini okundu say</button></form>
        <button type="submit" form="cmBulk" class="btn btn-sm btn-outline-danger" onclick="return confirm('İşaretlenen mesajlar silinsin mi?');"><i class="bi bi-trash me-1"></i>İşaretlileri sil</button>
        <button type="button" class="btn btn-sm btn-outline-dark" id="cmPickSpam" title="Bağlantı ya da yabancı alfabe içeren mesajları işaretler"><i class="bi bi-funnel me-1"></i>Reklamları işaretle</button>
    </div>
    <form method="POST" action="index.php?p=Messages" id="cmBulk"><input type="hidden" name="action" value="cm_bulk"><input type="hidden" name="op" value="delete"></form>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-0">
        <?php if (empty($messages)): ?>
            <div class="text-center py-5 text-muted">Henüz mesaj yok.</div>
        <?php else: ?>
            <div class="list-group list-group-flush">
                <?php foreach ($messages as $m): ?>
                    <div class="list-group-item p-4 <?= $m['is_read'] ? '' : 'bg-light' ?>" id="cm-<?= (int)$m['id'] ?>">
                        <div class="d-flex justify-content-between align-items-start gap-3">
                            <div class="d-flex gap-2 align-items-start">
                            <input type="checkbox" class="form-check-input mt-1 cm-pick" name="ids[]" value="<?= (int)$m['id'] ?>" form="cmBulk" data-spam="<?= $cm_spam($m) ? 1 : 0 ?>" aria-label="Mesajı işaretle">
                            <div>
                                <div class="fw-bold text-dark">
                                    <?php if (!$m['is_read']): ?><span class="badge bg-danger me-1">Yeni</span><?php endif; ?>
                                    <?= e($m['subject']) ?>
                                </div>
                                <small class="text-muted">
                                    <?= e($m['name']) ?> •
                                    <a href="mailto:<?= e($m['email']) ?>?subject=<?= rawurlencode('Re: ' . $m['subject']) ?>" class="text-danger"><?= e($m['email']) ?></a> •
                                    <?= date('d.m.Y H:i', strtotime($m['created_at'])) ?>
                                    <?php if (!empty($m['replied_at'])): ?> • <span class="badge bg-success">Yanıtlandı</span><?php elseif ($cm_spam($m)): ?> • <span class="badge bg-secondary">Reklam olabilir</span><?php endif; ?>
                                </small>
                            </div>
                            </div>
                            <div class="d-flex gap-1">
                                <?php if (!$m['is_read']): ?>
                                    <form method="POST" action="index.php?p=Messages">
                                        <input type="hidden" name="message_id" value="<?= $m['id'] ?>">
                                        <button type="submit" name="mark_read" value="1" class="btn btn-sm btn-outline-success" title="Okundu"><i class="bi bi-check2"></i></button>
                                    </form>
                                <?php endif; ?>
                                <form method="POST" action="index.php?p=Messages" onsubmit="return confirm('Bu mesajı silmek istediğinize emin misiniz?');">
                                    <input type="hidden" name="message_id" value="<?= $m['id'] ?>">
                                    <button type="submit" name="delete_message" value="1" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        </div>
                        <p class="mt-3 mb-0 text-secondary" style="white-space: pre-wrap;"><?= e($m['message']) ?></p>
                        <?php if (!empty($m['replied_at'])): ?>
                            <div class="mt-2 fs-7 border-start border-3 border-danger ps-2 text-secondary" style="white-space: pre-wrap;"><b>Yanıtınız</b> (<?= e(date('d.m.Y H:i', strtotime($m['replied_at']))) ?>): <?= e($m['reply']) ?></div>
                        <?php else: ?>
                            <form method="POST" action="index.php?p=Messages" class="mt-3 d-flex gap-2 align-items-start">
                                <input type="hidden" name="action" value="cm_reply"><input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
                                <textarea name="reply" class="form-control form-control-sm" rows="2" maxlength="5000" required placeholder="Yanıtınız (<?= e($m['email']) ?> adresine e-postayla gider)" aria-label="Yanıt"><?= e($cm_draft[(int)$m['id']] ?? '') ?></textarea>
                                <button class="btn btn-sm btn-danger text-nowrap"><i class="bi bi-send me-1"></i>Yanıtla</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var b = document.getElementById('cmPickSpam');
    if (b) b.addEventListener('click', function () {
        document.querySelectorAll('.cm-pick').forEach(function (c) { c.checked = c.dataset.spam === '1'; });
    });
})();
</script>
