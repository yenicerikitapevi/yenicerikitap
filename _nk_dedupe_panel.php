<?php
/**
 * Mükerrer kitap önizleme + birleştirme paneli (yönetim: admin/modules/stores.php, satıcı: satici/mukerrer.php).
 * Beklenen değişkenler: $dedupe (nk_dedupe_pairs sonucu), $dedupe_stats (total/active/uncoded), $dd_title,
 * $dd_form_action (POST adresi), $dd_hidden (forma eklenecek gizli alanlar, hazır HTML), $dd_edit_url (kitap id → düzenleme adresi).
 */
if (!defined('SITE_URL')) exit;
$dd_pairs = $dedupe['pairs'];
$dd_del = count(array_filter($dd_pairs, fn($p) => empty($p[1]['has_order'])));
$dd_deact = count($dd_pairs) - $dd_del;
?>
    <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-2"><i class="bi bi-files me-2 text-danger"></i><?= e($dd_title) ?></h6>
            <p class="fs-7 text-muted mb-3">Kitaplar önce Excel ile (NadirKitap kodu olmadan) eklenip sonra yer imi / aktarım uygulamasıyla aktarıldıysa aynı kitap iki kez kaydedilmiş olabilir.
                Eşleştirme: aynı NadirKitap görsel dosyası, aynı ISBN ya da aynı ad + yazar. Birleştirmede <b>NadirKitap kodlu kayıt kalır</b> (eşitleme onu günceller); kodsuz eşi silinir,
                eski adresi kalan kayda yönlendirilir, eksikse raf kodu ve kapak görseli kalan kayda aktarılır. Siparişte geçen kayıt silinmez, pasife alınır.
                Bundan sonraki aktarımlar kodsuz eşi bulup yeni kayıt açmadan onu kullanır.</p>
            <div class="d-flex flex-wrap gap-2 mb-3 fs-7">
                <span class="badge bg-light text-dark border">Toplam kayıt: <?= (int)$dedupe_stats['total'] ?></span>
                <span class="badge bg-light text-dark border">Satışta (aktif): <?= (int)$dedupe_stats['active'] ?></span>
                <span class="badge bg-light text-dark border">NadirKitap kodu olmayan: <?= (int)$dedupe_stats['uncoded'] ?></span>
                <?php foreach ($dedupe['counts'] as $how => $n): ?>
                    <span class="badge bg-warning bg-opacity-25 text-dark border">Eşleşme (<?= e($how) ?>): <?= (int)$n ?></span>
                <?php endforeach; ?>
            </div>
            <?php if (!$dd_pairs): ?>
                <div class="alert alert-success mb-0">Mükerrer kayıt bulunmadı.</div>
            <?php else: ?>
                <form method="POST" action="<?= e($dd_form_action) ?>" onsubmit="if (!confirm(<?= e(json_encode(count($dd_pairs) . ' mükerrer kayıt birleştirilecek (' . $dd_del . ' silinecek' . ($dd_deact ? ', ' . $dd_deact . ' pasife alınacak' : '') . '). Emin misiniz?')) ?>)) return false; var b=this.querySelector('button'); b.disabled=true; b.innerHTML='<span class=\'spinner-border spinner-border-sm me-1\'></span>Birleştiriliyor…';">
                    <?= $dd_hidden ?>
                    <button type="submit" class="btn btn-danger rounded-3 mb-3"><i class="bi bi-intersect me-1"></i><?= count($dd_pairs) ?> mükerrer kaydı birleştir</button>
                    <span class="fs-8 text-muted ms-2"><?= $dd_del ?> kayıt silinecek<?= $dd_deact ? ', ' . $dd_deact . ' kayıt siparişte geçtiği için pasife alınacak' : '' ?>.</span>
                </form>
                <div class="table-responsive">
                    <table class="table table-sm align-middle fs-7 mb-0">
                        <thead><tr><th>Kalan kayıt (NadirKitap kodlu)</th><th>Kaldırılacak eşi</th><th>Eşleşme</th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($dd_pairs, 0, 200) as [$k, $d, $how]): ?>
                            <tr>
                                <td><a href="<?= e($dd_edit_url($k['id'])) ?>" target="_blank">#<?= (int)$k['id'] ?></a> <?= e($k['title']) ?> <span class="badge bg-dark">NK <?= e($k['nadirkitap_code']) ?></span><?= $k['is_active'] ? '' : ' <span class="badge bg-secondary">pasif</span>' ?></td>
                                <td><a href="<?= e($dd_edit_url($d['id'])) ?>" target="_blank">#<?= (int)$d['id'] ?></a> <?= e($d['title']) ?><?= $d['is_active'] ? '' : ' <span class="badge bg-secondary">pasif</span>' ?><?= !empty($d['has_order']) ? ' <span class="badge bg-info text-dark">siparişte</span>' : '' ?></td>
                                <td><?= e($how) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (count($dd_pairs) > 200): ?><div class="fs-8 text-muted mt-2">İlk 200 eşleşme gösteriliyor (toplam <?= count($dd_pairs) ?>).</div><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
