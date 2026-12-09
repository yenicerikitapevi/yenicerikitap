<?php
/** Kargo adres etiketi (yönetim): gönderici Kitapların Efendisi; ?store=ID ile o sahaf adına */
require_once __DIR__ . '/../config.php';
auth_check('admin');

$store_id = (int)($_GET['store'] ?? 0) ?: null;
$labels = [];
$skipped = [];
foreach (label_requested_ids() as $oid) {
    $d = label_data($oid, $store_id);
    if ($d) {
        $labels[] = $d;
        continue;
    }
    // Siparişte Kitapların Efendisi'nin kitabı yoksa: her sahafın paketi için ayrı etiket (gönderen o sahaf)
    $added = false;
    if (!$store_id) {
        foreach (so_order_store_ids($oid) as $sid) {
            $ds = label_data($oid, $sid);
            if ($ds) {
                $labels[] = $ds;
                $added = true;
            }
        }
    }
    if (!$added) $skipped[] = '#' . $oid;
}
label_render_page($labels, $_GET['boyut'] ?? '10x15', $skipped, 'index.php?p=Orders');
