<?php
/**
 * SATICI PANELİ: Kampanyalarım & Kargo (satici/kampanya.php)
 *  - Kargo ayarı: sitenin kuralı / ücretsiz kargo (her zaman ya da ₺X üzeri, kargoyu satıcı öder) / kargo ücretini müşteri öder
 *  - Kampanyalar: ana sitedeki kampanya türleri (komisyon hariç), yalnızca bu dükkânın kitaplarına uygulanır (campaigns.store_id).
 * Bütün yazmalar oturumdaki dükkânla sınırlıdır (WHERE id = ? AND store_id = ?).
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
$sid = (int)$store['id'];
if (empty($_SESSION['store_form_token'])) {
    $_SESSION['store_form_token'] = bin2hex(random_bytes(16));
}
$token = $_SESSION['store_form_token'];

// Satıcının kullanabileceği türler ve kapsamlar (komisyon, tüm site, ana mağaza yok)
$types = campaign_types();
unset($types['commission']);
$scopes = ['store' => 'Dükkânımdaki bütün kitaplar', 'category' => 'Dükkânımda seçili kategoriler', 'books' => 'Dükkânımdan seçili kitaplar'];

$action = $_GET['action'] ?? 'list';
$edit_id = (int)($_GET['id'] ?? 0);
$own = function ($id) use ($sid) {
    return $id > 0 ? db_fetch("SELECT * FROM campaigns WHERE id = ? AND store_id = ?", [(int)$id, $sid]) : null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        set_flash('warning', 'Oturum süresi doldu, sayfayı yenileyip tekrar deneyin.');
        redirect('kampanya.php');
    }
    $op = $_POST['op'] ?? '';

    if ($op === 'shipping') {
        $mode = isset(ship_modes()[$_POST['ship_mode'] ?? '']) ? $_POST['ship_mode'] : 'site';
        $min = $mode === 'free' ? min(100000, max(0, round((float)str_replace(',', '.', (string)($_POST['ship_free_min'] ?? '0')), 2))) : 0;
        db_query("UPDATE stores SET ship_mode = ?, ship_free_min = ? WHERE id = ?", [$mode, $min, $sid]);
        log_action('Sahaf Kargo Ayarı', 'Stores', $sid, $store['name'] . ': ' . ship_modes()[$mode] . ($min > 0 ? ' (' . $min . ' TL üzeri)' : ''));
        set_flash('success', 'Kargo ayarınız kaydedildi.');
        redirect('kampanya.php');
    }

    if (in_array($op, ['toggle', 'delete'], true)) {
        $c = $own((int)($_POST['id'] ?? 0));
        if ($c && $c['type'] !== 'commission') {
            if ($op === 'toggle') {
                db_query("UPDATE campaigns SET is_active = ? WHERE id = ? AND store_id = ?", [$c['is_active'] ? 0 : 1, (int)$c['id'], $sid]);
                log_action($c['is_active'] ? 'Sahaf Kampanyası Durduruldu' : 'Sahaf Kampanyası Başlatıldı', 'Campaigns', (int)$c['id'], $store['name'] . ': ' . $c['name']);
            } else {
                db_query("DELETE FROM campaigns WHERE id = ? AND store_id = ?", [(int)$c['id'], $sid]);
                log_action('Sahaf Kampanyası Silindi', 'Campaigns', (int)$c['id'], $store['name'] . ': ' . $c['name']);
                set_flash('success', '"' . $c['name'] . '" kampanyası silindi.');
            }
        }
        redirect('kampanya.php');
    }

    if ($op === 'save') {
        $existing = $edit_id > 0 ? $own($edit_id) : null;
        if ($edit_id > 0 && (!$existing || $existing['type'] === 'commission')) {
            redirect('kampanya.php');
        }
        $type = array_key_exists($_POST['type'] ?? '', $types) ? $_POST['type'] : 'percent';
        $scope_type = array_key_exists($_POST['scope_type'] ?? '', $scopes) ? $_POST['scope_type'] : 'store';
        // Yönetimin verdiği (satıcı formunda olmayan) kapsam, satıcı değiştirmedikçe korunur
        $keep_scope = $existing && !isset($scopes[$existing['scope_type']]) && ($_POST['scope_type'] ?? '') === '__keep';
        if ($keep_scope) $scope_type = $existing['scope_type'];
        $scope_ids = $keep_scope ? (string)$existing['scope_ids'] : (string)$sid;
        $warn = '';
        $back = 'kampanya.php?action=' . ($edit_id > 0 ? 'edit&id=' . $edit_id : 'add');
        if ($keep_scope) {
            // değişmedi
        } elseif ($scope_type === 'category') {
            $scope_ids = implode(',', array_unique(array_filter(array_map('intval', (array)($_POST['scope_cats'] ?? [])))));
        } elseif ($scope_type === 'books') {
            // Yalnızca bu dükkânın kitapları: ISBN ya da NadirKitap kodu (aynı koddaki bütün nüshalar), "#12" = kitap no
            $ids = [];
            $bad = 0;
            foreach (array_slice(preg_split('/[\s,;]+/', (string)($_POST['scope_books'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), 0, 1000) as $tok) {
                if ($tok[0] === '#') {
                    $tok = ltrim($tok, '#');
                    $rows = ctype_digit($tok) ? db_fetch_all("SELECT id FROM books WHERE store_id = ? AND id = ?", [$sid, (int)$tok]) : [];
                    if (!$rows && $tok !== '') $rows = db_fetch_all("SELECT id FROM books WHERE store_id = ? AND nadirkitap_code = ?", [$sid, $tok]);
                } else {
                    $rows = db_fetch_all("SELECT id FROM books WHERE store_id = ? AND (isbn = ? OR nadirkitap_code = ?)", [$sid, $tok, $tok]);
                }
                if ($rows) foreach ($rows as $r) $ids[] = (int)$r['id']; else $bad++;
            }
            $scope_ids = implode(',', array_unique($ids));
            if ($bad) $warn = ' ' . $bad . ' kod dükkânınızdaki bir kitapla eşleşmedi, listeye alınmadı.';
        }
        $to_dt = function ($v) {
            $v = trim((string)$v);
            $d = $v !== '' ? DateTime::createFromFormat('Y-m-d\TH:i', $v) : false;
            return $d ? $d->format('Y-m-d H:i') : null;
        };
        $data = [
            'name'        => mb_substr(sanitize($_POST['name'] ?? ''), 0, 150),
            'type'        => $type,
            'scope_type'  => $scope_type,
            'scope_ids'   => $scope_ids,
            'value'       => max(0, (float)str_replace(',', '.', $_POST['value'] ?? '0')),
            'buy_qty'     => max(0, min(1000, (int)($_POST['buy_qty'] ?? 0))),
            'pay_qty'     => max(0, min(1000, (int)($_POST['pay_qty'] ?? 0))),
            'min_amount'  => max(0, (float)str_replace(',', '.', $_POST['min_amount'] ?? '0')),
            'min_qty'     => max(0, min(1000, (int)($_POST['min_qty'] ?? 0))),
            'coupon_code' => mb_strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9ÇĞİÖŞÜçğıöşü_-]/u', '', $_POST['coupon_code'] ?? ''), 0, 50), 'UTF-8') ?: null,
            'max_uses'    => max(0, (int)($_POST['max_uses'] ?? 0)),
            'stackable'   => isset($_POST['stackable']) ? 1 : 0,
            'priority'    => $existing ? (int)$existing['priority'] : 0, // yönetimin verdiği öncelik korunur
            'show_badge'  => isset($_POST['show_badge']) ? 1 : 0,
            'is_active'   => isset($_POST['is_active']) ? 1 : 0,
            'starts_at'   => $to_dt($_POST['starts_at'] ?? ''),
            'ends_at'     => $to_dt($_POST['ends_at'] ?? ''),
            'description' => mb_substr(sanitize($_POST['description'] ?? ''), 0, 250),
        ];
        $err = '';
        if ($data['name'] === '') {
            $err = 'Kampanya adı zorunludur.';
        } elseif ($type === 'buy_x_pay_y' && ($data['buy_qty'] < 2 || $data['pay_qty'] < 1 || $data['pay_qty'] >= $data['buy_qty'])) {
            $err = 'X Al Y Öde için "Al" en az 2, "Öde" en az 1 ve "Al"dan küçük olmalı (ör. 2 al 1 öde, 3 al 2 öde).';
        } elseif ($type === 'nth_percent' && ($data['buy_qty'] < 2 || $data['value'] <= 0 || $data['value'] > 100)) {
            $err = 'N. kitaba indirim için N en az 2, indirim %1–100 olmalı.';
        } elseif ($type === 'percent' && ($data['value'] <= 0 || $data['value'] > 100)) {
            $err = 'İndirim oranı %1–100 arasında olmalı.';
        } elseif ($type === 'amount' && $data['value'] <= 0) {
            $err = 'İndirim tutarı 0\'dan büyük olmalı.';
        } elseif ($scope_ids === '') {
            $err = $scope_type === 'books' ? 'Dükkânınızdan en az bir kitap girin (kitap no, ISBN ya da NadirKitap kodu).' : 'En az bir kategori seçin.';
        } elseif ($data['starts_at'] && $data['ends_at'] && $data['starts_at'] > $data['ends_at']) {
            $err = 'Bitiş tarihi başlangıçtan önce olamaz.';
        } elseif ($data['coupon_code'] && db_fetch("SELECT id FROM campaigns WHERE UPPER(coupon_code) = ? AND id != ?", [$data['coupon_code'], $edit_id])) {
            $err = 'Bu kupon kodu kullanılamıyor, başka bir kod seçin.';
        }
        if ($err !== '') {
            set_flash('danger', $err . $warn);
            $_SESSION['seller_campaign_draft'] = $data + ['scope_books_raw' => mb_substr((string)($_POST['scope_books'] ?? ''), 0, 5000)];
            redirect($back);
        }
        $cols = array_keys($data);
        if ($existing) {
            db_query("UPDATE campaigns SET " . implode(' = ?, ', $cols) . " = ? WHERE id = ? AND store_id = ?", array_merge(array_values($data), [(int)$existing['id'], $sid]));
            log_action('Sahaf Kampanyası Güncellendi', 'Campaigns', (int)$existing['id'], $store['name'] . ': ' . $data['name']);
            set_flash($warn ? 'warning' : 'success', '"' . $data['name'] . '" kampanyası güncellendi.' . $warn);
        } else {
            $data['store_id'] = $sid;
            $cols[] = 'store_id';
            db_query("INSERT INTO campaigns (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")", array_values($data));
            log_action('Sahaf Kampanyası Eklendi', 'Campaigns', db_last_id(), $store['name'] . ': ' . $data['name']);
            set_flash($warn ? 'warning' : 'success', '"' . $data['name'] . '" kampanyası oluşturuldu.' . $warn);
        }
        redirect('kampanya.php');
    }
    redirect('kampanya.php');
}

$flash = get_flash();
$draft = $_SESSION['seller_campaign_draft'] ?? null;
unset($_SESSION['seller_campaign_draft']);
session_release_for_read();

$templates = [
    '2al1'      => ['name' => '2 Al 1 Öde', 'type' => 'buy_x_pay_y', 'buy_qty' => 2, 'pay_qty' => 1, 'description' => 'Dükkânımızdan 2 kitap alana en ucuzu bedava'],
    'ikinci50'  => ['name' => 'İkinci Kitaba %50', 'type' => 'nth_percent', 'buy_qty' => 2, 'value' => 50, 'description' => 'Dükkânımızdan her ikinci kitap yarı fiyatına'],
    'yuzde10'   => ['name' => 'Dükkânda %10 İndirim', 'type' => 'percent', 'value' => 10, 'description' => ''],
    'tlindirim' => ['name' => '500 TL\'ye 50 TL İndirim', 'type' => 'amount', 'value' => 50, 'min_amount' => 500, 'description' => 'Dükkânımızdan 500 TL ve üzeri alışverişte'],
    'kargo3'    => ['name' => '3 Kitaba Kargo Bedava', 'type' => 'free_shipping', 'min_qty' => 3, 'description' => 'Dükkânımızdan 3 veya daha fazla kitap alana ücretsiz kargo'],
];
$c_data = null;
if ($action === 'edit' && $edit_id > 0) {
    $c_data = $own($edit_id);
    if (!$c_data || $c_data['type'] === 'commission') $c_data = null;
} elseif ($action === 'add') {
    $c_data = array_merge(['name' => '', 'type' => 'percent', 'scope_type' => 'store', 'scope_ids' => (string)$sid, 'value' => 0, 'buy_qty' => 2, 'pay_qty' => 1, 'min_amount' => 0, 'min_qty' => 0, 'coupon_code' => '', 'max_uses' => 0, 'stackable' => 0, 'show_badge' => 1, 'is_active' => 1, 'starts_at' => '', 'ends_at' => '', 'description' => '', 'used_count' => 0], $templates[$_GET['tpl'] ?? ''] ?? []);
}
if ($c_data !== null && $draft) $c_data = array_merge($c_data, $draft);
if ($c_data === null) $action = 'list';

$list = db_fetch_all("SELECT * FROM campaigns WHERE store_id = ? AND type != 'commission' ORDER BY is_active DESC, id DESC", [$sid]);
$cats = db_fetch_all("SELECT DISTINCT c.id, c.name FROM categories c JOIN books b ON b.category_id = c.id WHERE b.store_id = ? ORDER BY c.name", [$sid]);
$now = campaign_now();
$status_of = function ($c) use ($now) {
    if (!$c['is_active']) return ['Durduruldu', 'secondary'];
    if ($c['starts_at'] && $c['starts_at'] > $now) return ['Başlamadı', 'info'];
    if ($c['ends_at'] && $c['ends_at'] < $now) return ['Süresi Doldu', 'dark'];
    if ($c['max_uses'] > 0 && $c['used_count'] >= $c['max_uses']) return ['Limit Doldu', 'dark'];
    return ['Yayında', 'success'];
};
$describe = function ($c) {
    $v = rtrim(rtrim(number_format((float)$c['value'], 2, ',', '.'), '0'), ',');
    switch ($c['type']) {
        case 'buy_x_pay_y':   $t = (int)$c['buy_qty'] . ' al ' . (int)$c['pay_qty'] . ' öde'; break;
        case 'nth_percent':   $t = (int)$c['buy_qty'] . '. kitaba %' . $v; break;
        case 'percent':       $t = '%' . $v . ' indirim'; break;
        case 'amount':        $t = $v . ' TL indirim'; break;
        case 'free_shipping': $t = 'Ücretsiz kargo'; break;
        default:              $t = $c['type'];
    }
    $cond = [];
    if ((float)$c['min_amount'] > 0) $cond[] = 'en az ' . format_price($c['min_amount']);
    if ((int)$c['min_qty'] > 0) $cond[] = 'en az ' . (int)$c['min_qty'] . ' kitap';
    return $t . ($cond ? ' (' . implode(', ', $cond) . ')' : '');
};
$dt_local = function ($v) { return $v ? str_replace(' ', 'T', substr($v, 0, 16)) : ''; };
$rule = store_ship_rule($sid);
$carrier_min = min(array_map('floatval', array_column(shipping_options(), 'price')) ?: [0.0]);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Kampanyalarım ve Kargo | <?= e($store['name']) ?></title>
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
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Satıcı Paneli</a>
        </div>
    </nav>
    <main class="container-xl pb-5">
        <?= $flash ?>
        <h1 class="h4 fw-bold mb-1"><i class="bi bi-gift text-danger me-2"></i>Kampanyalarım ve Kargo</h1>
        <p class="text-muted fs-7 mb-4">Kampanyalarınız yalnızca dükkânınızın kitaplarına uygulanır; indirim tutarı sizin satışınızdan düşer (komisyon indirimli tutar üzerinden hesaplanır).</p>

        <?php if ($action === 'list'): ?>
        <div class="card border-0 shadow-sm rounded-4 mb-4" id="kargo">
            <div class="card-body p-4">
                <h2 class="h6 fw-bold mb-1"><i class="bi bi-truck text-danger me-1"></i> Kargo ayarım</h2>
                <p class="text-muted fs-8 mb-3">Her satıcı kendi paketini gönderir; müşteri sepetindeki her dükkân için ayrı kargo ücreti görür. Şu an: <b><?= e(ship_rule_text($rule, $carrier_min)) ?></b></p>
                <form method="POST" action="kampanya.php" class="row g-3 align-items-end">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <input type="hidden" name="op" value="shipping">
                    <div class="col-lg-8">
                        <?php foreach (ship_modes() as $k => $label): ?>
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="radio" name="ship_mode" id="sm_<?= $k ?>" value="<?= $k ?>" <?= $rule['mode'] === $k ? 'checked' : '' ?>>
                                <label class="form-check-label fs-7" for="sm_<?= $k ?>"><b><?= e($label) ?></b>
                                    <span class="text-muted fs-8">— <?php if ($k === 'site'): ?>paketiniz <?= e(format_price((float)setting('shipping_free_limit', '350'))) ?> ve üzeriyse ücretsiz, altındaysa müşteri öder<?php elseif ($k === 'free'): ?>müşteriden kargo alınmaz, kargoyu siz ödersiniz (isterseniz yalnızca belirli tutarın üzerinde)<?php else: ?>müşteri sipariş verirken seçtiği kargo firmasının ücretini öder; sitenin ücretsiz kargo limiti uygulanmaz<?php endif; ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="col-lg-4" id="freeMinBox">
                        <label class="form-label fw-semibold fs-7" for="ship_free_min">Ücretsiz kargo alt sınırı (TL)</label>
                        <input type="number" step="0.01" min="0" name="ship_free_min" id="ship_free_min" class="form-control" value="<?= e($rule['free_min'] > 0 ? $rule['free_min'] : '') ?>" placeholder="0 = her siparişte ücretsiz">
                        <small class="text-muted fs-8">Ör: 300 → dükkânınızdan 300 TL ve üzeri pakete kargo bedava</small>
                    </div>
                    <div class="col-12"><button class="btn btn-dark"><i class="bi bi-check2 me-1"></i>Kargo ayarını kaydet</button></div>
                </form>
                <script>
                (function () {
                    var box = document.getElementById('freeMinBox');
                    function sync() { box.classList.toggle('d-none', !document.getElementById('sm_free').checked); }
                    document.querySelectorAll('input[name=ship_mode]').forEach(function (r) { r.addEventListener('change', sync); });
                    sync();
                })();
                </script>
            </div>
        </div>

        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <h2 class="h6 fw-bold mb-0"><i class="bi bi-tags text-danger me-1"></i> Kampanyalarım</h2>
            <a href="kampanya.php?action=add" class="btn btn-danger btn-sm"><i class="bi bi-plus-lg me-1"></i> Yeni Kampanya</a>
        </div>
        <div class="card border-0 shadow-sm rounded-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 fs-7">
                    <thead class="table-light fs-8"><tr><th class="ps-3">Kampanya</th><th>Kural</th><th>Tarih</th><th class="text-end">Kullanım</th><th>Durum</th><th class="text-end pe-3">İşlemler</th></tr></thead>
                    <tbody>
                    <?php if (!$list): ?>
                        <tr><td colspan="6" class="text-center text-muted py-5">Henüz kampanyanız yok. "Yeni Kampanya" ile hazır şablonlardan başlayabilirsiniz.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($list as $c): [$st, $stc] = $status_of($c); ?>
                        <tr>
                            <td class="ps-3"><div class="fw-bold"><?= e($c['name']) ?></div>
                                <div class="text-muted fs-8"><?= e($scopes[$c['scope_type']] ?? 'Dükkânım') ?><?php if ($c['coupon_code']): ?> • <span class="badge bg-dark">Kupon: <?= e($c['coupon_code']) ?></span><?php endif; ?></div></td>
                            <td><?= e($describe($c)) ?></td>
                            <td class="fs-8 text-muted"><?= $c['starts_at'] ? date('d.m.Y H:i', strtotime($c['starts_at'])) : 'Hemen' ?><br><?= $c['ends_at'] ? '→ ' . date('d.m.Y H:i', strtotime($c['ends_at'])) : '→ Süresiz' ?></td>
                            <td class="text-end"><?= (int)$c['used_count'] ?><?= $c['max_uses'] > 0 ? ' / ' . (int)$c['max_uses'] : '' ?></td>
                            <td><span class="badge bg-<?= $stc ?>"><?= $st ?></span></td>
                            <td class="text-end pe-3 text-nowrap">
                                <form method="POST" action="kampanya.php" class="d-inline">
                                    <input type="hidden" name="token" value="<?= e($token) ?>"><input type="hidden" name="op" value="toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-sm <?= $c['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>" title="<?= $c['is_active'] ? 'Durdur' : 'Başlat' ?>" aria-label="<?= $c['is_active'] ? 'Durdur' : 'Başlat' ?>"><i class="bi <?= $c['is_active'] ? 'bi-pause-fill' : 'bi-play-fill' ?>"></i></button>
                                </form>
                                <a href="kampanya.php?action=edit&id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-primary" title="Düzenle" aria-label="Düzenle"><i class="bi bi-pencil-fill"></i></a>
                                <form method="POST" action="kampanya.php" class="d-inline" onsubmit="return confirm('Bu kampanyayı silmek istediğinize emin misiniz?');">
                                    <input type="hidden" name="token" value="<?= e($token) ?>"><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" title="Sil" aria-label="Sil"><i class="bi bi-trash-fill"></i></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php else: ?>
        <?php if ($action === 'add'): ?>
            <div class="mb-3">
                <div class="fs-7 fw-semibold mb-2 text-muted">Hazır şablonla başla:</div>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($templates as $k => $t): ?>
                        <a href="kampanya.php?action=add&tpl=<?= $k ?>" class="btn btn-sm <?= ($_GET['tpl'] ?? '') === $k ? 'btn-dark' : 'btn-outline-dark' ?>"><?= e($t['name']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <form method="POST" action="kampanya.php?action=<?= $action === 'edit' ? 'edit&id=' . (int)$edit_id : 'add' ?>">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <input type="hidden" name="op" value="save">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7" for="cName">Kampanya Adı * <small class="text-muted fw-normal">(müşteri sepette bunu görür)</small></label>
                            <input type="text" name="name" id="cName" class="form-control" value="<?= e($c_data['name']) ?>" required maxlength="150">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7" for="cType">Kampanya Türü *</label>
                            <select name="type" id="cType" class="form-select">
                                <?php foreach ($types as $k => $label): ?>
                                    <option value="<?= $k ?>" <?= $c_data['type'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12"><div class="p-3 bg-light border rounded-3 fs-7" id="cHelp"></div></div>
                        <div class="col-md-3 f-buy">
                            <label class="form-label fw-semibold fs-7" id="lblBuy" for="cBuy">Al (adet)</label>
                            <input type="number" name="buy_qty" id="cBuy" class="form-control" min="0" value="<?= (int)$c_data['buy_qty'] ?>">
                        </div>
                        <div class="col-md-3 f-pay">
                            <label class="form-label fw-semibold fs-7" for="cPay">Öde (adet)</label>
                            <input type="number" name="pay_qty" id="cPay" class="form-control" min="0" value="<?= (int)$c_data['pay_qty'] ?>">
                        </div>
                        <div class="col-md-3 f-value">
                            <label class="form-label fw-semibold fs-7" id="lblValue" for="cValue">Değer</label>
                            <input type="number" step="0.01" name="value" id="cValue" class="form-control" min="0" value="<?= e((float)$c_data['value']) ?>">
                        </div>
                        <div class="col-md-3 f-min">
                            <label class="form-label fw-semibold fs-7" for="cMinA">En Az Tutar (TL)</label>
                            <input type="number" step="0.01" name="min_amount" id="cMinA" class="form-control" min="0" value="<?= e((float)$c_data['min_amount']) ?>">
                            <small class="text-muted fs-8">Kapsamdaki kitaplarınızın toplamı. 0 = şart yok</small>
                        </div>
                        <div class="col-md-3 f-min">
                            <label class="form-label fw-semibold fs-7" for="cMinQ">En Az Kitap Adedi</label>
                            <input type="number" name="min_qty" id="cMinQ" class="form-control" min="0" value="<?= (int)$c_data['min_qty'] ?>">
                            <small class="text-muted fs-8">0 = şart yok</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7" for="cScope">Kapsam (hangi kitaplarım?)</label>
                            <select name="scope_type" id="cScope" class="form-select">
                                <?php if (!isset($scopes[$c_data['scope_type']])): ?>
                                    <option value="__keep" selected>Yönetimin belirlediği kapsam (değiştirme)</option>
                                <?php endif; ?>
                                <?php foreach ($scopes as $k => $label): ?>
                                    <option value="<?= $k ?>" <?= $c_data['scope_type'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <?php $sel_ids = array_filter(array_map('intval', explode(',', (string)$c_data['scope_ids']))); ?>
                            <div class="scope-box d-none" data-scope="category">
                                <label class="form-label fw-semibold fs-7" for="cCats">Kategoriler <small class="text-muted fw-normal">(Ctrl/Cmd ile birden fazla)</small></label>
                                <select name="scope_cats[]" id="cCats" class="form-select" multiple size="6">
                                    <?php foreach ($cats as $r): ?>
                                        <option value="<?= (int)$r['id'] ?>" <?= $c_data['scope_type'] === 'category' && in_array((int)$r['id'], $sel_ids, true) ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="scope-box d-none" data-scope="books">
                                <label class="form-label fw-semibold fs-7" for="cBooks">ISBN ya da NadirKitap kodu listesi</label>
                                <textarea name="scope_books" id="cBooks" class="form-control" rows="3" placeholder="Ör: 9789750719387, 123456789"><?= isset($c_data['scope_books_raw']) ? e($c_data['scope_books_raw']) : ($c_data['scope_type'] === 'books' ? e(implode(', ', array_map(fn($i) => '#' . $i, $sel_ids))) : '') ?></textarea>
                                <small class="text-muted fs-8">Yalnızca dükkânınızdaki kitaplar kabul edilir; aynı ISBN/koddaki bütün nüshalarınız eklenir. Virgül, boşluk ya da satırla ayırın. "#" ile başlayanlar kayıtlı kitap numarasıdır.</small>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold fs-7" for="cStart">Başlangıç</label>
                            <input type="datetime-local" name="starts_at" id="cStart" class="form-control" value="<?= e($dt_local($c_data['starts_at'])) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold fs-7" for="cEnd">Bitiş</label>
                            <input type="datetime-local" name="ends_at" id="cEnd" class="form-control" value="<?= e($dt_local($c_data['ends_at'])) ?>">
                            <small class="text-muted fs-8">Boş = süresiz (Türkiye saati)</small>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold fs-7" for="cCoupon">Kupon Kodu</label>
                            <input type="text" name="coupon_code" id="cCoupon" class="form-control text-uppercase" value="<?= e($c_data['coupon_code']) ?>" maxlength="50" placeholder="Boş = herkese otomatik">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold fs-7" for="cMax">Kullanım Limiti</label>
                            <input type="number" name="max_uses" id="cMax" class="form-control" min="0" value="<?= (int)$c_data['max_uses'] ?>">
                            <small class="text-muted fs-8">0 = sınırsız<?= $action === 'edit' ? ' • Kullanılan: ' . (int)$c_data['used_count'] : '' ?></small>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold fs-7" for="cDesc">Açıklama <small class="text-muted fw-normal">(sepette ve etiket üzerinde gösterilir)</small></label>
                            <input type="text" name="description" id="cDesc" class="form-control" value="<?= e($c_data['description']) ?>" maxlength="250">
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-4">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="cActive" value="1" <?= $c_data['is_active'] ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="cActive">Kampanya aktif</label>
                            </div>
                            <div class="form-check form-switch f-cart">
                                <input class="form-check-input" type="checkbox" name="stackable" id="cStack" value="1" <?= $c_data['stackable'] ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="cStack">Diğer indirimlerle birleşebilir</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="show_badge" id="cBadge" value="1" <?= $c_data['show_badge'] ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="cBadge">Kitap kartlarında etiket göster</label>
                            </div>
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-top d-flex gap-2">
                        <button type="submit" class="btn btn-danger px-4"><i class="bi bi-check-circle me-1"></i> Kampanyayı Kaydet</button>
                        <a href="kampanya.php" class="btn btn-light border px-4">İptal</a>
                    </div>
                </form>
            </div>
        </div>
        <script>
        (function () {
            var help = {
                buy_x_pay_y: ['<b>X Al Y Öde:</b> Kapsamdaki kitaplarınız pahalıdan ucuza dizilir, her X kitaplık grupta en ucuz (X−Y) kitap bedava olur. Ör: 2 al 1 öde.', ['buy', 'pay', 'min', 'cart'], 'Al (adet)', ''],
                nth_percent: ['<b>N. kitaba indirim:</b> Kapsamdaki kitaplarınız pahalıdan ucuza dizilir, her N kitaplık grubun en ucuzuna % indirim uygulanır. Ör: ikinci kitaba %50 (N=2).', ['buy', 'value', 'min', 'cart'], 'N (kaçıncı kitap)', 'İndirim (%)'],
                percent: ['<b>% indirim:</b> Kapsamdaki kitaplarınızın tutarından yüzde düşülür.', ['value', 'min', 'cart'], '', 'İndirim (%)'],
                amount: ['<b>TL indirim:</b> Kapsamdaki kitaplarınızın toplamı "En Az Tutar"ı geçerse bu tutar düşülür. Ör: 500 TL\'ye 50 TL.', ['value', 'min', 'cart'], '', 'İndirim (TL)'],
                free_shipping: ['<b>Ücretsiz kargo:</b> Sepette kapsamdaki kitaplarınız şartı sağlarsa dükkânınızın paketi ücretsiz gönderilir (kargoyu siz ödersiniz). Ör: en az adet = 3 → "3 kitaba kargo bedava". Her siparişte ücretsiz kargo için yukarıdaki kargo ayarını kullanın.', ['min'], '', '']
            };
            var type = document.getElementById('cType'), scope = document.getElementById('cScope');
            function sync() {
                var h = help[type.value];
                document.getElementById('cHelp').innerHTML = h[0];
                ['buy', 'pay', 'value', 'min', 'cart'].forEach(function (k) {
                    document.querySelectorAll('.f-' + k).forEach(function (el) { el.classList.toggle('d-none', h[1].indexOf(k) < 0); });
                });
                if (h[2]) document.getElementById('lblBuy').textContent = h[2];
                if (h[3]) document.getElementById('lblValue').textContent = h[3];
                document.querySelectorAll('.scope-box').forEach(function (b) { b.classList.toggle('d-none', b.dataset.scope !== scope.value); });
            }
            type.addEventListener('change', sync);
            scope.addEventListener('change', sync);
            sync();
        })();
        </script>
        <?php endif; ?>
    </main>
</body>
</html>
