<?php
/**
 * STOREFRONT: Shopping Cart & Checkout Page (checkout.php)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_tr_iller.php';

$order_created = false;
$new_order_number = '';
$order_total = 0;
$errors = [];
$form = ['name' => '', 'email' => '', 'phone' => '', 'address' => '', 'district' => '', 'city' => '', 'coupon_code' => '', 'shipping_option' => ''];
// Üye girişi yapmış müşterinin bilgileri forma hazır gelir
if (!empty($_SESSION['customer_user'])) {
    $cu = db_fetch("SELECT name, email, phone, address FROM users WHERE id = ? AND role = 'customer' AND status = 'active'", [(int)$_SESSION['customer_user']['id']]);
    if ($cu) {
        foreach (['name', 'email', 'phone', 'address'] as $k) $form[$k] = (string)$cu[$k];
        [$form['address'], $form['district'], $form['city']] = tr_split_address($form['address']);
    }
}
$paytr_token = '';
$payment_result = $_GET['odeme'] ?? '';
// Puanla ödeme (Yaz Kazan): yalnızca ayardan AÇIKSA ve üye girişliyse devreye girer; kapalıyken sayfa hiç değişmez
$pts_member = bp_pay_on() ? bp_member() : null;
$pts_used = 0;
$pts_discount = 0.0;

// Test ödemesi müşterilere değil, yalnızca yönetim ekranına açılır.
$card_enabled = paytr_live_enabled();
$eft_enabled = eft_enabled();
$payment_method = $card_enabled ? 'Kredi Kartı' : 'EFT / Havale';

paytr_expire_pending_orders();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_checkout'])) {
    foreach ($form as $key => $_) {
        $form[$key] = sanitize($_POST[$key] ?? '');
    }
    // Havale/EFT kapalıyken yalnızca kartla ödeme kabul edilir (formdan ne gelirse gelsin)
    $payment_method = ($card_enabled && (($_POST['payment_method'] ?? '') === 'Kredi Kartı' || !$eft_enabled)) ? 'Kredi Kartı' : 'EFT / Havale';

    if (!$card_enabled && !$eft_enabled) {
        $errors[] = 'Şu anda çevrimiçi sipariş alınamıyor. Lütfen daha sonra tekrar deneyin.';
    } elseif (!$card_enabled && ($_POST['payment_method'] ?? '') === 'Kredi Kartı') {
        $errors[] = 'Kartla ödeme şu anda kapalı. Ödeme yönteminizi yeniden seçin.';
    }

    if ($form['name'] === '' || $form['phone'] === '' || $form['address'] === '') {
        $errors[] = 'Lütfen ad soyad, telefon ve teslimat adresi alanlarını doldurun.';
    }
    // İl listeden seçilir, ilçe yazılır: kargo etiketinde il/ilçe eksik kalmaz
    if (!in_array($form['city'], tr_provinces(), true)) {
        $form['city'] = '';
        $errors[] = 'Lütfen teslimat ilini seçin.';
    }
    $form['district'] = mb_substr(trim(str_replace('/', ' ', $form['district'])), 0, 60, 'UTF-8');
    if (mb_strlen($form['district'], 'UTF-8') < 2) {
        $errors[] = 'Lütfen teslimat ilçesini yazın.';
    }
    $ship_address = tr_compose_address($form['address'], $form['district'], $form['city']);
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Lütfen geçerli bir e-posta adresi girin.';
    }
    if (empty($_POST['accept_terms'])) {
        $errors[] = 'Siparişi tamamlamak için Ön Bilgilendirme Formu ve Mesafeli Satış Sözleşmesi\'ni onaylamanız gerekir.';
    }

    // Sepetteki fiyatlara güvenilmez: yalnızca kitap ID ve adet alınır, fiyat ve stok veritabanından okunur
    $requested = [];
    $cart_items = json_decode($_POST['cart_data'] ?? '[]', true);
    if (is_array($cart_items)) {
        foreach ($cart_items as $item) {
            $b_id = (int)($item['id'] ?? 0);
            $qty  = (int)($item['qty'] ?? 0);
            if ($b_id > 0 && $qty > 0) {
                $requested[$b_id] = ($requested[$b_id] ?? 0) + $qty;
            }
        }
    }
    if (empty($requested)) {
        $errors[] = 'Sepetiniz boş.';
    }

    if (empty($errors)) {
        global $pdo;
        try {
            $pdo->beginTransaction();

            [$lines, $line_errors] = cart_build_lines($requested);
            $errors = array_merge($errors, $line_errors);
            // Kampanyalar (indirim, ücretsiz kargo, kupon) sunucuda, veritabanı fiyatlarıyla hesaplanır
            $quote = campaign_apply($lines, $form['coupon_code'], $form['shipping_option']);
            if ($form['coupon_code'] !== '' && $quote['coupon_status'] !== 'ok') {
                $errors[] = $quote['coupon_status'] === 'not_applicable'
                    ? 'Kupon kodu sepetinizdeki ürünlere uygulanamıyor (kampanya şartlarını kontrol edin) ya da kupon alanını boş bırakın.'
                    : 'Kupon kodu geçersiz veya süresi dolmuş.';
            }

            $user = db_fetch("SELECT id, status FROM users WHERE email = ?", [$form['email']]);
            if ($user && $user['status'] !== 'active') {
                $errors[] = 'Bu e-posta adresiyle şu an sipariş verilemiyor. Lütfen bizimle iletişime geçin.';
            }

            if (!empty($errors)) {
                $pdo->rollBack();
            } else {
                if (!$user) {
                    // Üye olmadan sipariş: rastgele parola atanır, müşteri hesap.php "Şifremi unuttum" ile şifre belirleyebilir
                    $pass_hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
                    db_query("INSERT INTO users (name, email, password_hash, role, status, phone, address) VALUES (?, ?, ?, 'customer', 'active', ?, ?)",
                        [$form['name'], $form['email'], $pass_hash, $form['phone'], $ship_address]);
                    $user_id = db_last_id();
                } else {
                    $user_id = $user['id'];
                }

                $shipping = $quote['shipping'];
                $order_total = $quote['total'];
                if ($pts_member && (int)($_POST['points_use'] ?? 0) > 0) {
                    // Puan yalnızca girişli üye, kendi hesabına verdiği siparişte kullanılabilir; indirim sunucuda hesaplanır
                    if ((int)$pts_member['id'] !== (int)$user_id) {
                        throw new BlogPointsException('Puan kullanmak için siparişi giriş yaptığınız hesabın e-posta adresiyle vermelisiniz.');
                    }
                    $plan = bp_plan((int)$pts_member['id'], (int)$_POST['points_use'], $quote['net']);
                    $pts_used = $plan['points'];
                    $pts_discount = $plan['discount'];
                    $order_total = round($order_total - $pts_discount, 2);
                }
                $applied_campaigns = $quote['applied'];
                if ($quote['free_shipping']) {
                    $applied_campaigns[] = $quote['free_shipping'];
                }

                // Benzersiz sipariş numarası (çakışma ihtimaline karşı kontrol edilir)
                do {
                    $new_order_number = 'YNC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                } while (db_fetch("SELECT id FROM orders WHERE order_number = ?", [$new_order_number]));

                db_query("INSERT INTO orders (order_number, user_id, total_amount, shipping_amount, status, payment_method, shipping_address, discount_amount, coupon_code, campaign_summary, shipping_carrier, shipping_breakdown) VALUES (?, ?, ?, ?, 'Ödeme Bekliyor', ?, ?, ?, ?, ?, ?, ?)",
                    [$new_order_number, $user_id, $order_total, $shipping, $payment_method, $ship_address, $quote['discount'], $form['coupon_code'] !== '' ? mb_strtoupper($form['coupon_code'], 'UTF-8') : null, $applied_campaigns ? json_encode($applied_campaigns, JSON_UNESCAPED_UNICODE) : null, $quote['shipping_option'] !== '' ? $quote['shipping_option'] : null,
                     // Paket başına kargo dökümü: hakedişte her satıcıya kendi paketinin kargo ücreti ödenir
                     json_encode(array_map(fn($g) => ['store_id' => $g['store_id'], 'name' => $g['name'], 'mode' => $g['mode'], 'fee' => $g['fee'], 'waived_by' => $g['waived_by']], $quote['shipping_groups']), JSON_UNESCAPED_UNICODE)]);
                $order_id = db_last_id();
                if ($pts_used > 0) {
                    // Sipariş kaydıyla AYNI işlemde: bakiye kilit altında yeniden kontrol edilir, defterde bu sipariş için tek harcama yazılır
                    db_query("UPDATE orders SET points_used = ?, points_discount = ? WHERE id = ?", [$pts_used, $pts_discount, $order_id]);
                    bp_spend((int)$pts_member['id'], $pts_used, $order_id, $quote['net'], $new_order_number);
                }
                foreach ($applied_campaigns as $ac) {
                    // Ücretsiz kargo kaydı birden çok kampanyayı (ör. iki satıcınınkini) temsil edebilir
                    foreach (!empty($ac['ids']) ? $ac['ids'] : [$ac['id']] as $cid) {
                        db_query("UPDATE campaigns SET used_count = used_count + 1 WHERE id = ?", [(int)$cid]);
                    }
                }

                foreach ($lines as $line) {
                    // Satır tutarı indirim sonrası nettir; sahaf kitaplarında komisyon net tutar üzerinden hesaplanır
                    $commission_rate = !empty($line['store_id']) ? store_commission_rate($line['store_id']) : null;
                    $commission_amount = $commission_rate !== null ? round($line['net'] * $commission_rate / 100, 2) : 0;
                    db_query("INSERT INTO order_items (order_id, book_id, quantity, price, total, discount_amount, commission_rate, commission_amount, store_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [$order_id, $line['id'], $line['qty'], $line['price'], $line['net'], $line['discount'], $commission_rate, $commission_amount, !empty($line['store_id']) ? (int)$line['store_id'] : null]);
                    // Aynı anda gelen siparişlerde stok eksiye düşmesin
                    $updated = db_query("UPDATE books SET stock = stock - ? WHERE id = ? AND stock >= ?", [$line['qty'], $line['id'], $line['qty']]);
                    if ($updated->rowCount() !== 1) {
                        throw new RuntimeException('Stok yetersiz: kitap #' . $line['id']);
                    }
                }

                $gateway_msg = ($payment_method === 'Kredi Kartı') ? 'PayTR ödemesi bekleniyor (merchant_oid: ' . paytr_merchant_oid($new_order_number) . ')' : 'Havale/EFT bekleniyor';
                db_query("INSERT INTO transactions (order_id, transaction_type, amount, status, gateway_response) VALUES (?, ?, ?, 'Bekliyor', ?)",
                    [$order_id, $payment_method, $order_total, $gateway_msg]);

                $pdo->commit();

                if ($payment_method === 'Kredi Kartı') {
                    // Stok sipariş için ayrıldı; ödeme sonucu PayTR bildirimiyle (paytr_callback.php) kesinleşir
                    $basket = [];
                    if ($pts_discount > 0) {
                        // Puan indirimi satırlara dağıtılır; sepet toplamı ödenecek tutara kuruşu kuruşuna eşit olur
                        $basket = bp_paytr_basket($lines, $shipping, $pts_discount);
                    } else {
                    foreach ($lines as $line) {
                        // İndirimli satırlar tek kalem olarak net tutarla gönderilir (sepet toplamı ödeme tutarıyla aynı kalsın)
                        $basket[] = $line['discount'] > 0 ? [$line['title'] . ' (x' . $line['qty'] . ', kampanyalı)', $line['net'], 1] : [$line['title'], $line['price'], $line['qty']];
                    }
                    if ($shipping > 0) {
                        $basket[] = ['Kargo Ücreti', $shipping, 1];
                    }
                    }

                    $res = paytr_get_token([
                        'merchant_oid' => paytr_merchant_oid($new_order_number),
                        'email'        => $form['email'],
                        'total'        => $order_total,
                        'user_name'    => $form['name'],
                        'user_address' => str_replace("\n", ' ', $ship_address),
                        'user_phone'   => $form['phone'],
                        'basket'       => $basket,
                    ]);

                    if ($res['ok']) {
                        $paytr_token = $res['token'];
                    } else {
                        error_log('[PayTR] ' . $res['error']);
                        $pdo->beginTransaction();
                        paytr_cancel_order($order_id, $res['error']);
                        $pdo->commit();
                        $errors[] = 'Kartla ödeme sayfası şu an açılamadı. Lütfen birkaç dakika sonra tekrar deneyin' . ($eft_enabled ? ' veya Havale / EFT ile ödeyin.' : '.');
                    }
                } else {
                    $order_created = true;
                    // Müşteriye "siparişiniz alındı" e-postası (ödeme bilgileriyle); hata siparişi etkilemez
                    try {
                        $mail_sent = send_order_confirmation($order_id);
                    } catch (Throwable $mail_ex) {
                        error_log('[Yeniceri] Sipariş e-postası: ' . $mail_ex->getMessage());
                    }
                }
            }
        } catch (BlogPointsException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $ex->getMessage();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[Yeniceri] Siparis olusturulamadi: ' . $ex->getMessage());
            $errors[] = 'Siparişiniz şu an oluşturulamadı. Lütfen birkaç dakika sonra tekrar deneyin.';
        }
    }
}

// Puan kutusu: yalnızca puanla ödeme açık, üye girişli ve harcanabilir puanı en az sınır kadarsa
$pts_ui = false;
$pts_lim = null;
if ($pts_member) {
    bp_sweep((int)$pts_member['id']);
    $pts_lim = bp_limits((int)$pts_member['id'], 0);
    $pts_ui = $pts_lim['spendable'] >= $pts_lim['min'];
}
// Canlı özet betiğine eklenen parçalar: puanla ödeme kapalıyken boş kalır (sayfa baytı baytına aynı)
$pts_js_row = '';
$pts_js_fd = $pts_js_after = $pts_js_bind = "\n"; // PHP kapanış etiketinden sonraki satır sonunu yuttuğu için kapalıyken satır sonu buradan gelir
$pts_total_expr = 'q.total';
if ($pts_ui) {
    $pts_total_expr = '(q.points ? q.points.total : q.total)';
    $pts_js_fd = " fd.append('points_use', (document.getElementById('pointsInput') || {}).value || '0');\n";
    $pts_js_row = "if (q.points && q.points.discount > 0) { html += `<div class=\"d-flex justify-content-between fs-7 mb-1 text-success\"><span><i class=\"bi bi-stars me-1\"></i>Puan indirimi (\${q.points.used} puan)</span><span>-\${money(q.points.discount)}</span></div>`; } ";
    $pts_js_after = " const pm = document.getElementById('pointsMsg'); if (pm && q.points) { window.__pointsMax = q.points.max; pm.className = 'fs-8 mb-4 ' + (q.points.error ? 'text-danger' : 'text-muted'); pm.textContent = q.points.error || (q.points.max >= q.points.min ? 'Bu siparişte en fazla ' + q.points.max.toLocaleString('tr-TR') + ' puan kullanılabilir.' : 'Bu siparişte puan kullanılamıyor (en az ' + q.points.min.toLocaleString('tr-TR') + ' puan gerekir).'); }\n";
    $pts_js_bind = " const pi = document.getElementById('pointsInput'); if (pi) { let pt; pi.addEventListener('input', () => { clearTimeout(pt); pt = setTimeout(refreshQuote, 400); }); const pb = document.getElementById('btnPointsAll'); if (pb) pb.addEventListener('click', () => { pi.value = window.__pointsMax || 0; refreshQuote(); }); }\n";
}

$bank_name    = setting('bank_name');
$bank_holder  = setting('bank_account_name');
$bank_iban    = setting('bank_iban');
track_view('checkout');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= seo_head(['title' => seo_title('Sipariş ve Ödeme'), 'description' => seo_description('Kitapların Efendisi güvenli ödeme sayfası.'), 'canonical' => 'checkout.php', 'robots' => 'noindex,nofollow']) ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_v('assets/css/style.css') ?>">
</head>
<body class="store">
    <header class="bg-white py-3 border-bottom shadow-sm">
        <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
            <a href="index.php" class="navbar-brand text-dark d-flex align-items-center">
                <img src="assets/images/logo_horizontal_light.png?v=4" onerror="this.onerror=null;this.src='assets/images/logo_horizontal.png?v=4'" alt="Kitapların Efendisi" style="height: clamp(52px, 15vw, 80px); max-width: 240px; object-fit: contain;">
            </a>
            <span class="badge bg-success bg-opacity-10 text-success px-3 py-2 rounded-pill font-bold"><i class="bi bi-shield-lock-fill me-1"></i> 256-Bit SSL Güvenli Ödeme</span>
        </div>
    </header>

    <div class="container py-5">
        <?php if ($payment_result === 'basarili'): ?>
            <div class="max-w-xl mx-auto bg-white p-5 rounded-4 shadow text-center border">
                <div class="d-inline-flex align-items-center justify-content-center bg-danger text-white rounded-circle mb-3" style="width: 70px; height: 70px;">
                    <i class="bi bi-check-lg display-4"></i>
                </div>
                <h2 class="fw-extrabold text-dark mb-2">Ödemeniz Alındı!</h2>
                <p class="fs-7 text-secondary mb-4">Siparişiniz kargoya hazırlanacaktır. Sipariş özetini e-posta adresinize gönderiyoruz; durumunu <a href="siparis-takip.php" class="text-danger">Sipariş Takip</a> sayfasından izleyebilirsiniz. Sorularınız için bize <strong><?= e(setting('site_phone', '0312 245 00 00')) ?></strong> numarasından ulaşabilirsiniz.</p>

                <a href="index.php" class="btn btn-danger font-bold px-4 py-2 rounded-pill">Alışverişe Devam Et</a>
                <script>localStorage.removeItem('yeniceri_cart');</script>
            </div>
        <?php elseif ($paytr_token !== ''): ?>
            <h3 class="fw-extrabold text-dark mb-2"><i class="bi bi-credit-card-2-front text-danger me-2"></i> Kart ile Güvenli Ödeme</h3>
            <p class="text-muted mb-4">Sipariş Numaranız: <strong class="text-danger"><?= e($new_order_number) ?></strong> &middot; Ödenecek Tutar: <strong class="text-danger"><?= format_price($order_total) ?></strong></p>
            <div class="card border-0 shadow-sm rounded-4 p-2 p-md-4">
                <script src="https://www.paytr.com/js/iframeResizer.min.js"></script>
                <iframe src="<?= e(PAYTR_IFRAME_URL . $paytr_token) ?>" id="paytriframe" frameborder="0" scrolling="no" style="width: 100%;"></iframe>
                <script>iFrameResize({}, '#paytriframe');</script>
            </div>
        <?php elseif ($order_created): ?>
            <div class="max-w-xl mx-auto bg-white p-5 rounded-4 shadow text-center border">
                <div class="d-inline-flex align-items-center justify-content-center bg-danger text-white rounded-circle mb-3" style="width: 70px; height: 70px;">
                    <i class="bi bi-check-lg display-4"></i>
                </div>
                <h2 class="fw-extrabold text-dark mb-2">Siparişiniz Alındı!</h2>
                <p class="text-muted">Sipariş Numaranız: <strong class="text-danger"><?= e($new_order_number) ?></strong></p>
                <p class="fs-7 text-secondary mb-0"><?= !empty($mail_sent) ? '<i class="bi bi-envelope-check text-success me-1"></i>Sipariş özetini <b>' . e($form['email']) . '</b> adresine gönderdik.' : 'Siparişinizin durumunu sipariş numaranız ve e-posta adresinizle takip edebilirsiniz.' ?></p>
                <a href="siparis-takip.php?no=<?= e(urlencode($new_order_number)) ?>" class="fs-7 text-danger"><i class="bi bi-truck me-1"></i>Sipariş Takip</a>

                <div class="text-start bg-light border rounded-3 p-4 my-4">
                    <h6 class="fw-bold text-dark mb-3"><i class="bi bi-bank me-1 text-danger"></i> Havale / EFT Bilgileri</h6>
                    <p class="fs-7 mb-2">Ödenecek Tutar: <strong class="text-danger"><?= format_price($order_total) ?></strong></p>
                    <?php if ($bank_iban !== ''): ?>
                        <?php if ($bank_name !== ''): ?><p class="fs-7 mb-1">Banka: <strong><?= e($bank_name) ?></strong></p><?php endif; ?>
                        <?php if ($bank_holder !== ''): ?><p class="fs-7 mb-1">Alıcı: <strong><?= e($bank_holder) ?></strong></p><?php endif; ?>
                        <p class="fs-7 mb-3">IBAN: <strong class="font-monospace"><?= e($bank_iban) ?></strong></p>
                    <?php else: ?>
                        <p class="fs-7 mb-3">IBAN bilgisi için lütfen bizimle iletişime geçin: <strong><?= e(setting('site_phone', '0312 245 00 00')) ?></strong></p>
                    <?php endif; ?>
                    <p class="fs-8 text-secondary mb-0">Lütfen açıklama kısmına sipariş numaranızı (<strong><?= e($new_order_number) ?></strong>) yazın. Ödemeniz onaylandıktan sonra siparişiniz kargoya hazırlanacaktır.</p>
                </div>

                <a href="index.php" class="btn btn-danger font-bold px-4 py-2 rounded-pill">Alışverişe Devam Et</a>
                <script>localStorage.removeItem('yeniceri_cart');</script>
            </div>
        <?php else: ?>
            <h1 class="h3 fw-extrabold text-dark mb-4"><i class="bi bi-bag-check-fill text-danger me-2"></i> Siparişi Tamamla</h1>

            <?php if ($payment_result === 'basarisiz'): ?>
                <div class="alert alert-danger">Kartla ödemeniz tamamlanamadı ve kartınızdan ücret çekilmedi. Bilgilerinizi kontrol edip tekrar deneyebilir<?= $eft_enabled ? ' veya Havale / EFT ile ödeyebilirsiniz' : 'siniz' ?>.</div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <?php foreach ($errors as $err): ?>
                        <div><?= e($err) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
                        <h5 class="fw-bold text-dark mb-3"><i class="bi bi-person-lines-fill text-danger me-2"></i> Teslimat Bilgileri</h5>
                        
                        <form method="POST" id="checkoutForm">
                            <input type="hidden" name="complete_checkout" value="1">
                            <input type="hidden" name="cart_data" id="cartDataInput">

                            <?php if (empty($_SESSION['customer_user'])): ?>
                                <div class="alert alert-light border fs-7 py-2 mb-3"><i class="bi bi-person-circle text-danger me-1"></i> Üye misiniz? <a href="hesap.php?a=giris&back=checkout.php" class="fw-bold text-danger">Giriş yapın</a>, bilgileriniz otomatik dolsun. Üye olmadan da sipariş verebilirsiniz.</div>
                            <?php endif; ?>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold fs-7">Adınız Soyadınız *</label>
                                    <input type="text" name="name" class="form-control" placeholder="Ad Soyad" value="<?= e($form['name']) ?>" required>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-semibold fs-7">E-Posta Adresi *</label>
                                    <input type="email" name="email" class="form-control" placeholder="ornek@eposta.com" value="<?= e($form['email']) ?>" required>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-semibold fs-7">Telefon Numarası *</label>
                                    <input type="tel" name="phone" class="form-control" placeholder="05xx xxx xx xx" value="<?= e($form['phone']) ?>" required>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-semibold fs-7" for="coCity">İl *</label>
                                    <select name="city" id="coCity" class="form-select" required autocomplete="address-level1">
                                        <option value="">İl seçin</option>
                                        <?php foreach (tr_provinces() as $il): ?><option value="<?= e($il) ?>" <?= $form['city'] === $il ? 'selected' : '' ?>><?= e($il) ?></option><?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-semibold fs-7" for="coDistrict">İlçe *</label>
                                    <input type="text" name="district" id="coDistrict" class="form-control" placeholder="Örn: Etimesgut" value="<?= e($form['district']) ?>" maxlength="60" required autocomplete="address-level2">
                                </div>

                                <div class="col-md-12">
                                    <label class="form-label fw-semibold fs-7">Açık Adres *</label>
                                    <textarea name="address" class="form-control" rows="3" placeholder="Mahalle, cadde/sokak, bina no, kat, daire" required autocomplete="street-address"><?= e($form['address']) ?></textarea>
                                </div>
                            </div>

                            <h5 class="fw-bold text-dark mt-4 mb-3"><i class="bi bi-truck text-danger me-2"></i> Kargo</h5>
                            <?php $ship_opts = shipping_options(); $ship_sel = shipping_option($form['shipping_option'])['key']; ?>
                            <?php foreach ($ship_opts as $so): ?>
                                <label class="d-flex align-items-center justify-content-between border rounded-3 p-3 mb-2 bg-light" for="ship_<?= e($so['key'] ?: 'std') ?>" style="cursor: pointer;">
                                    <span class="form-check mb-0">
                                        <input class="form-check-input js-ship" type="radio" name="shipping_option" id="ship_<?= e($so['key'] ?: 'std') ?>" value="<?= e($so['key']) ?>" <?= $so['key'] === $ship_sel ? 'checked' : '' ?>>
                                        <span class="fw-semibold"><?= e($so['name']) ?></span>
                                    </span>
                                    <span class="fs-7 fw-semibold"><?= $so['price'] > 0 ? format_price($so['price']) : 'Ücretsiz' ?></span>
                                </label>
                            <?php endforeach; ?>
                            <div class="fs-8 text-muted mb-1">Seçtiğiniz firmanın ücreti satıcı (paket) başına uygulanır: Kitapların Efendisi kitaplarında <?= format_price((float)setting('shipping_free_limit', '350')) ?> ve üzeri ücretsizdir; sahaf kitaplarında satıcının kargo koşulu geçerlidir (özette paket paket gösterilir). Siparişiniz kargoya verilince takip numarası e-postanıza gönderilir.</div>

                            <h5 class="fw-bold text-dark mt-4 mb-3"><i class="bi bi-wallet2 text-danger me-2"></i> Ödeme Yöntemi</h5>

                            <?php if ($card_enabled && !$eft_enabled): ?>
                                <input type="hidden" name="payment_method" value="Kredi Kartı">
                                <div class="border rounded-3 p-3 mb-4 bg-light">
                                    <div class="fw-semibold"><i class="bi bi-check-circle-fill text-success me-1"></i> <i class="bi bi-credit-card me-1"></i> Kredi / Banka Kartı</div>
                                    <div class="fs-7 text-secondary mt-1">PayTR güvenli ödeme altyapısıyla ödenir; kart bilgileriniz sitemizde saklanmaz.</div>
                                </div>
                            <?php elseif (!$card_enabled && !$eft_enabled): ?>
                                <div class="alert alert-warning fs-7 mb-4">Şu anda çevrimiçi sipariş alınamıyor. Lütfen daha sonra tekrar deneyin.</div>
                            <?php elseif ($card_enabled): ?>
                                <label class="d-block border rounded-3 p-3 mb-2 bg-light" for="pmCard">
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="radio" name="payment_method" id="pmCard" value="Kredi Kartı" <?= $payment_method === 'Kredi Kartı' ? 'checked' : '' ?>>
                                        <span class="fw-semibold"><i class="bi bi-credit-card me-1"></i> Kredi / Banka Kartı</span>
                                        <div class="fs-7 text-secondary mt-1">PayTR güvenli ödeme altyapısıyla ödenir; kart bilgileriniz sitemizde saklanmaz.</div>
                                    </div>
                                </label>
                                <label class="d-block border rounded-3 p-3 mb-4 bg-light" for="pmEft">
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="radio" name="payment_method" id="pmEft" value="EFT / Havale" <?= $payment_method === 'EFT / Havale' ? 'checked' : '' ?>>
                                        <span class="fw-semibold"><i class="bi bi-bank me-1"></i> Banka Havalesi / EFT</span>
                                        <div class="fs-7 text-secondary mt-1">Siparişi onayladıktan sonra IBAN bilgilerimiz gösterilir. Ödemeniz ulaştığında siparişiniz kargoya hazırlanır.</div>
                                    </div>
                                </label>
                            <?php else: ?>
                                <div class="border rounded-3 p-3 mb-4 bg-light">
                                    <div class="fw-semibold"><i class="bi bi-check-circle-fill text-success me-1"></i> Banka Havalesi / EFT</div>
                                    <div class="fs-7 text-secondary mt-1">Siparişi onayladıktan sonra IBAN bilgilerimiz gösterilir. Ödemeniz ulaştığında siparişiniz kargoya hazırlanır.</div>
                                </div>
                            <?php endif; ?>

                            <h5 class="fw-bold text-dark mt-2 mb-3"><i class="bi bi-ticket-perforated text-danger me-2"></i> Kupon Kodu</h5>
                            <div class="input-group mb-1">
                                <input type="text" name="coupon_code" id="couponInput" class="form-control text-uppercase" placeholder="Varsa kupon kodunuz" value="<?= e($form['coupon_code']) ?>" maxlength="50" autocomplete="off">
                                <button type="button" class="btn btn-outline-dark" id="btnApplyCoupon">Uygula</button>
                            </div>
                            <div id="couponMsg" class="fs-8 mb-4"></div>
<?php if ($pts_ui): ?>
                            <h5 class="fw-bold text-dark mt-2 mb-3"><i class="bi bi-stars text-danger me-2"></i> Puanlarınız</h5>
                            <div class="border rounded-3 p-3 mb-1 bg-light">
                                <div class="fs-7 mb-2">Harcanabilir puanınız: <b><?= bp_fmt($pts_lim['spendable']) ?></b> (<?= e(format_price(bp_points_to_tl($pts_lim['spendable']))) ?>). En az <?= bp_fmt($pts_lim['min']) ?> puan, ara toplamın (kargo hariç) en fazla %<?= (int)$pts_lim['pct'] ?>'i kadar kullanabilirsiniz.</div>
                                <div class="input-group input-group-sm" style="max-width: 360px;">
                                    <input type="number" name="points_use" id="pointsInput" class="form-control" min="0" step="1" placeholder="Kullanılacak puan" value="<?= e((string)(int)($_POST['points_use'] ?? '')) !== '0' ? e((string)(int)($_POST['points_use'] ?? '')) : '' ?>">
                                    <button type="button" class="btn btn-outline-dark" id="btnPointsAll">Tümünü kullan</button>
                                </div>
                            </div>
                            <div id="pointsMsg" class="fs-8 mb-4"></div>
<?php endif; ?>

                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="accept_terms" value="1" id="acceptTerms" required>
                                <label class="form-check-label fs-7" for="acceptTerms">
                                    <a href="legal.php?p=on-bilgilendirme" target="_blank">Ön Bilgilendirme Formu</a>'nu ve
                                    <a href="legal.php?p=mesafeli-satis" target="_blank">Mesafeli Satış Sözleşmesi</a>'ni okudum, kabul ediyorum.
                                </label>
                            </div>
                            <p class="fs-8 text-muted mb-3">Kişisel verileriniz <a href="legal.php?p=kvkk" target="_blank">KVKK Aydınlatma Metni</a> kapsamında işlenir.</p>

                            <button type="submit" class="btn btn-danger btn-lg w-100 fw-bold py-3 rounded-3 shadow" id="btnSubmitOrder">
                                <i class="bi bi-lock-fill me-1"></i> Siparişi Onayla
                            </button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm rounded-4 p-4 sticky-top" style="top: 128px;">
                        <h5 class="fw-bold text-dark mb-3">Sipariş Özeti</h5>
                        <div id="checkoutSummaryList" class="mb-3"></div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script src="<?= asset_v('assets/js/app.js') ?>"></script>
    <script>
        // Güncel fiyat ve stoklar: sepette eski fiyat kalmışsa düzeltilir, satıştan kalkan kitaplar çıkarılır
        const CATALOG = <?= json_encode(array_column(db_fetch_all("SELECT id, title, price, stock FROM books WHERE is_active = 1"), null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;

        document.addEventListener('DOMContentLoaded', () => {
            const cart = syncCartWithCatalog(CATALOG);
            const cartInput = document.getElementById('cartDataInput');
            if (cartInput) cartInput.value = JSON.stringify(cart);

            const form = document.getElementById('checkoutForm');
            if (form) {
                // Çift tıklamada iki sipariş oluşmasın
                form.addEventListener('submit', () => {
                    document.getElementById('btnSubmitOrder').disabled = true;
                });
            }

            const container = document.getElementById('checkoutSummaryList');
            if (!container) return;
            if (cart.length === 0) {
                container.innerHTML = '<div class="alert alert-warning">Sepetiniz boş!</div>';
                document.getElementById('btnSubmitOrder').disabled = true;
                return;
            }
            const money = v => '₺' + Number(v).toFixed(2).replace('.', ',');
            const couponInput = document.getElementById('couponInput');
            const couponMsg = document.getElementById('couponMsg');

            // Özet sunucudan gelir: kampanyalar, kargo ve kupon siparişteki hesapla birebir aynı olur
            async function refreshQuote() {
                const fd = new FormData();
                fd.append('cart_data', JSON.stringify(cart));
                fd.append('coupon_code', couponInput ? couponInput.value.trim() : '');
                const shipSel = document.querySelector('.js-ship:checked');
                fd.append('shipping_option', shipSel ? shipSel.value : '');<?= $pts_js_fd ?>
                let q;
                try {
                    const res = await fetch('cart_quote.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                    q = await res.json();
                } catch (e) {
                    container.innerHTML = '<div class="text-muted fs-7">Özet yüklenemedi; tutarlar sipariş onayında hesaplanır.</div>';
                    return;
                }
                let html = '';
                q.lines.forEach(l => {
                    html += `<div class="d-flex justify-content-between fs-7 mb-2">
                                <span>${escapeHtml(l.title)} (x${l.qty})</span>
                                <span class="fw-bold text-end">${l.discount > 0 ? `<s class="text-muted fw-normal me-1">${money(l.total)}</s>` : ''}${money(l.net)}</span>
                            </div>`;
                });
                html += `<hr><div class="d-flex justify-content-between fs-7 mb-1"><span>Ara Toplam:</span><span>${money(q.subtotal)}</span></div>`;
                q.applied.forEach(a => {
                    html += `<div class="d-flex justify-content-between fs-7 mb-1 text-success"><span><i class="bi bi-gift-fill me-1"></i>${escapeHtml(a.name)}</span><span>-${money(a.amount)}</span></div>`;
                });
                // Kargo satıcı (paket) başına: her satıcı kendi paketini gönderir
                const groups = q.shipping_groups || [];
                const freeTxt = '<span class="text-success fw-semibold">Ücretsiz</span>';
                const hint = g => {
                    if (g.fee <= 0) return g.waived_by ? escapeHtml(g.waived_by) : '';
                    if (g.mode === 'site' && q.free_limit > g.net) return `${money(q.free_limit - g.net)} daha ekleyin, ${groups.length > 1 ? 'bu paketin ' : ''}kargosu bedava olsun.`;
                    if (g.mode === 'free' && g.free_min > g.net) return `${money(g.free_min - g.net)} daha ekleyin, ${escapeHtml(g.name)} kargoyu ücretsiz göndersin.`;
                    if (g.mode === 'buyer') return 'Bu satıcının kargo ücretini alıcı öder.';
                    return '';
                };
                if (groups.length > 1) {
                    html += `<div class="fs-7 mb-1">Kargo (${escapeHtml(q.shipping_name || 'Standart')}) — ${groups.length} ayrı paket:</div>`;
                    groups.forEach(g => {
                        const h = hint(g);
                        html += `<div class="d-flex justify-content-between fs-8 mb-1 ps-2"><span><i class="bi bi-box-seam me-1"></i>${escapeHtml(g.name)}</span><span>${g.fee > 0 ? money(g.fee) : freeTxt}</span></div>`
                              + (h ? `<div class="fs-8 ${g.fee > 0 ? 'text-muted' : 'text-success'} mb-1 ps-4">${h}</div>` : '');
                    });
                } else {
                    const g = groups[0] || { fee: q.shipping, mode: 'site', net: q.net, name: '' };
                    html += `<div class="d-flex justify-content-between fs-7 mb-1"><span>Kargo (${escapeHtml(q.shipping_name || 'Standart')}):</span><span>${q.shipping > 0 ? money(q.shipping) : (q.free_shipping ? `<s class="text-muted me-1">${money(q.free_shipping.amount)}</s>` : '') + freeTxt}</span></div>`;
                    const h = hint(g);
                    if (h) html += `<div class="fs-8 ${g.fee > 0 ? 'text-muted' : 'text-success'} mb-1">${g.fee > 0 ? '' : '<i class="bi bi-truck me-1"></i>'}${h}</div>`;
                }
                <?= $pts_js_row ?>html += `<div class="d-flex justify-content-between fs-5 fw-bold text-danger mt-2"><span>Toplam:</span><span>${money(<?= $pts_total_expr ?>)}</span></div>`;
                if (q.discount > 0) {
                    html += `<div class="fs-7 text-success text-end">Toplam kazancınız: ${money(q.discount + (q.free_shipping ? q.free_shipping.amount : 0))}</div>`;
                }
                if (q.offers && q.offers.length) {
                    html += '<div class="mt-3 p-2 bg-warning bg-opacity-10 border border-warning rounded-3 fs-8"><div class="fw-bold mb-1"><i class="bi bi-megaphone-fill me-1"></i>Geçerli kampanyalar</div>' + q.offers.map(o => '• ' + escapeHtml(o)).join('<br>') + '</div>';
                }
                container.innerHTML = html;<?= $pts_js_after ?>
                if (couponMsg) {
                    const msgs = { ok: ['text-success', 'Kupon uygulandı.'], invalid: ['text-danger', 'Kupon kodu geçersiz veya süresi dolmuş.'], not_applicable: ['text-warning', 'Kupon geçerli ama sepetiniz kampanya şartlarını karşılamıyor.'] };
                    const m = msgs[q.coupon_status];
                    couponMsg.className = 'fs-8 mb-4 ' + (m ? m[0] : '');
                    couponMsg.textContent = m ? m[1] : '';
                }
            }
            refreshQuote();
            const applyBtn = document.getElementById('btnApplyCoupon');
            if (applyBtn) applyBtn.addEventListener('click', refreshQuote);
            if (couponInput) couponInput.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); refreshQuote(); } });
            document.querySelectorAll('.js-ship').forEach(r => r.addEventListener('change', refreshQuote));<?= $pts_js_bind ?>
        });
    </script>
    <?= track_script() ?>
</body>
</html>
