<?php
/**
 * Yönetim listeleri için ortak sayfalama yardımcıları (Catalog, Orders, Members, Transactions).
 * Doğrudan çağrılan bir modül değildir; yalnızca bu modüller tarafından include edilir.
 */
if (!defined('SITE_URL')) exit;

if (!function_exists('admin_pager_state')) {
    /**
     * Toplam kayıt sayısı ve sayfa başına kayıt sayısından geçerli sayfa bilgisini üretir.
     * Dönüş: ['page' => int, 'per_page' => int, 'total' => int, 'total_pages' => int, 'offset' => int]
     */
    function admin_pager_state($total, $per_page) {
        $total = max(0, (int)$total);
        $per_page = max(1, (int)$per_page);
        $total_pages = max(1, (int)ceil($total / $per_page));
        $page = max(1, (int)($_GET['page'] ?? 1));
        if ($page > $total_pages) $page = $total_pages;
        return [
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => $total,
            'total_pages' => $total_pages,
            'offset'      => ($page - 1) * $per_page,
        ];
    }

    /**
     * Mevcut sorgu parametrelerini (filtre, arama vb.) koruyarak sayfa bağlantısı üretir.
     */
    function admin_pager_url($page_num) {
        $params = $_GET;
        unset($params['page']);
        if ((int)$page_num > 1) $params['page'] = (int)$page_num;
        return 'index.php?' . http_build_query($params);
    }

    /**
     * Sayfalama çubuğunu basar: "Sayfa X / Y (Toplam N kayıt)" + sayfa bağlantıları.
     */
    function admin_pager_render(array $pg, $unit = 'kayıt') {
        $page = $pg['page'];
        $total_pages = $pg['total_pages'];
        $from = $pg['total'] > 0 ? $pg['offset'] + 1 : 0;
        $to = min($pg['total'], $pg['offset'] + $pg['per_page']);
        ?>
        <div class="p-3 border-top bg-light d-flex align-items-center justify-content-between flex-wrap gap-2">
            <small class="text-muted">
                Toplam <b><?= number_format($pg['total'], 0, ',', '.') ?></b> <?= e($unit) ?><?php if ($pg['total'] > 0): ?> · <?= $from ?>–<?= $to ?> arası gösteriliyor<?php endif; ?>
                <?php if ($total_pages > 1): ?> · Sayfa <?= $page ?> / <?= $total_pages ?><?php endif; ?>
            </small>
            <?php if ($total_pages > 1): ?>
                <ul class="pagination pagination-sm mb-0 flex-wrap">
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(admin_pager_url(1)) ?>" title="İlk sayfa">&laquo;</a>
                    </li>
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(admin_pager_url($page - 1)) ?>">&lsaquo; Önceki</a>
                    </li>
                    <?php for ($i = max(1, $page - 3), $end = min($total_pages, $page + 3); $i <= $end; $i++): ?>
                        <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(admin_pager_url($i)) ?>"><?= $i ?></a>
                        </li>
                    <?php endfor; ?>
                    <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(admin_pager_url($page + 1)) ?>">Sonraki &rsaquo;</a>
                    </li>
                    <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(admin_pager_url($total_pages)) ?>" title="Son sayfa">&raquo;</a>
                    </li>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }
}
