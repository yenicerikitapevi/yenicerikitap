<?php
/**
 * ADMIN MODULE: Settings (p=Settings)
 */
if (!defined('SITE_URL')) exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    $settings_keys = [
        'site_title', 'site_description', 'site_email', 'site_phone', 
        'site_whatsapp', 'site_address', 'social_instagram', 'social_facebook', 'social_x', 'social_youtube', 'shipping_free_limit', 
        'flat_shipping_cost', 'bank_name', 'bank_account_name', 'bank_iban',
        'company_legal_name', 'company_tax_office', 'company_tax_number', 'company_mersis',
        'payment_merchant_id', 'payment_api_key', 'payment_merchant_salt', 'paytr_test_mode',
        'nk_store_code', 'nk_api_key', 'nk_app_download_url', 'nk_hourly_limit', 'nk_request_interval_ms', 'store_import_hourly_limit',
        'home_mix_store_books', 'isbn_autosave', 'domain_redirect', 'isbn_store_photo_daily', 'isbn_store_lookup_hourly', 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass', 'mail_from_email', 'mail_from_name', 'order_notify_email', 'order_autocomplete_days', 'eft_enabled'
    ];
    // Gizli anahtarlar sayfada gösterilmez; alan boş bırakılırsa kayıtlı değer korunur
    $secret_keys = ['payment_api_key', 'payment_merchant_salt', 'smtp_pass'];

    foreach ($settings_keys as $key) {
        if (isset($_POST[$key])) {
            // Şifrelerde < > gibi karakterler olabilir; yalnızca baştaki/sondaki boşluk atılır
            $val = $key === 'smtp_pass' ? trim((string)$_POST[$key]) : sanitize($_POST[$key]);
            if ($key === 'smtp_secure' && !in_array($val, ['tls', 'ssl', 'none'], true)) {
                $val = 'tls';
            }
            if (in_array($key, ['mail_from_email', 'order_notify_email'], true) && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                $val = '';
            }
            if (in_array($key, $secret_keys, true) && $val === '') {
                continue;
            }
            if ((strpos($key, 'social_') === 0 || $key === 'nk_app_download_url') && $val !== '' && !preg_match('#^https://#i', $val)) {
                $val = ''; // yalnızca https:// ile başlayan profil adresleri
            }
            if ($key === 'paytr_test_mode') {
                $val = ($val === '0') ? '0' : '1';
            }
            if ($key === 'eft_enabled') {
                $val = ($val === '1') ? '1' : '0';
            }
            if ($key === 'domain_redirect') {
                $val = ($val === '1') ? '1' : '0';
            }
            if (in_array($key, ['nk_hourly_limit', 'nk_request_interval_ms', 'isbn_store_photo_daily', 'isbn_store_lookup_hourly', 'store_import_hourly_limit'], true) && trim((string)$val) === '') {
                continue; // boş bırakılırsa kayıtlı değer (ya da varsayılan) kalır
            }
            if (in_array($key, ['nk_hourly_limit', 'isbn_store_photo_daily', 'isbn_store_lookup_hourly', 'store_import_hourly_limit'], true)) {
                $val = (string)max(0, (int)$val);
            }
            if ($key === 'nk_request_interval_ms') {
                // Formda saniye girilir, milisaniye saklanır (en az 0,8 sn)
                $val = (string)max(800, (int)round((float)str_replace(',', '.', $val) * 1000));
            }
            if ($key === 'order_autocomplete_days') {
                $val = (string)min(60, max(0, (int)$val)); // 0 = kapalı
            }
            if (in_array($key, ['shipping_free_limit', 'flat_shipping_cost'], true)) {
                $val = number_format(max(0, (float)str_replace(',', '.', $val)), 2, '.', '');
            }
            $exists = db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$key]);
            if ($exists) {
                db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$val, $key]);
            } else {
                db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, $val]);
            }
        }
    }

    // Kargo seçenekleri: işaretli firmalar ve ücretleri (ödeme sayfasında müşteriye sunulur)
    if (isset($_POST['ship_opts_present'])) {
        $ship = [];
        foreach (shipping_carriers() as $ck => $cv) {
            if ($ck !== 'diger' && !empty($_POST['ship_on'][$ck])) {
                $ship[] = ['carrier' => $ck, 'price' => number_format(max(0, (float)str_replace(',', '.', $_POST['ship_price'][$ck] ?? '0')), 2, '.', '')];
            }
        }
        $json = $ship ? json_encode($ship) : '';
        if (db_fetch("SELECT id FROM settings WHERE setting_key = 'shipping_options'")) {
            db_query("UPDATE settings SET setting_value = ? WHERE setting_key = 'shipping_options'", [$json]);
        } else {
            db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('shipping_options', ?)", [$json]);
        }
    }

    log_action('Site Ayarları Güncellendi', 'Settings', 1, 'Site genel ayarları güncellendi.');
    set_flash('success', 'Site ayarları kaydedildi.');
    redirect('index.php?p=Settings');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test_mail'])) {
    $to = trim(sanitize($_POST['test_mail_to'] ?? ''));
    $ok = send_mail($to, 'Test e-postası - ' . APP_NAME, mail_layout('Test e-postası', '<h1 style="font-size:20px">E-posta ayarlarınız çalışıyor</h1><p style="font-size:14px">Bu bir test e-postasıdır. Sipariş e-postaları bu ayarlarla gönderilecek.</p>'), "E-posta ayarlarınız çalışıyor. Bu bir test e-postasıdır.", 'test');
    $last = db_fetch("SELECT error FROM mail_log ORDER BY id DESC LIMIT 1");
    set_flash($ok ? 'success' : 'danger', $ok ? "Test e-postası {$to} adresine gönderildi. Gelen kutusunu (ve spam klasörünü) kontrol edin." : 'Test e-postası gönderilemedi: ' . ($last['error'] ?? 'bilinmeyen hata'));
    redirect('index.php?p=Settings#eposta');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_email'])) {
    $new_email    = trim(sanitize($_POST['new_email'] ?? ''));
    $current_pass = $_POST['current_password'] ?? '';

    $admin_id = $_SESSION['admin_user']['id'];
    $admin = db_fetch("SELECT email, password_hash FROM users WHERE id = ?", [$admin_id]);
    $taken = db_fetch("SELECT id FROM users WHERE LOWER(email) = LOWER(?) AND id != ?", [$new_email, $admin_id]);

    if (!password_verify($current_pass, $admin['password_hash'])) {
        set_flash('danger', 'Mevcut şifreniz hatalı!');
    } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        set_flash('danger', 'Lütfen geçerli bir e-posta adresi girin.');
    } elseif ($taken) {
        set_flash('danger', 'Bu e-posta adresi başka bir hesapta (ör. bir müşteride) kayıtlı.');
    } else {
        db_query("UPDATE users SET email = ? WHERE id = ?", [$new_email, $admin_id]);
        $_SESSION['admin_user']['email'] = $new_email;
        log_action('Giriş E-postası Değiştirildi', 'Settings', $admin_id, "{$admin['email']} → {$new_email}");
        set_flash('success', 'Giriş e-postanız güncellendi. Bir sonraki girişte ' . $new_email . ' adresini kullanın.');
    }
    redirect('index.php?p=Settings');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_pass = $_POST['current_password'] ?? '';
    $new_pass     = $_POST['new_password'] ?? '';
    $confirm_pass = $_POST['confirm_password'] ?? '';

    $admin_id = $_SESSION['admin_user']['id'];
    $admin = db_fetch("SELECT password_hash FROM users WHERE id = ?", [$admin_id]);

    if (!password_verify($current_pass, $admin['password_hash'])) {
        set_flash('danger', 'Mevcut şifreniz hatalı!');
    } elseif ($new_pass !== $confirm_pass) {
        set_flash('danger', 'Yeni şifreler eşleşmiyor!');
    } elseif (strlen($new_pass) < 10) {
        set_flash('danger', 'Yeni şifre en az 10 karakter olmalıdır!');
    } else {
        $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
        db_query("UPDATE users SET password_hash = ? WHERE id = ?", [$new_hash, $admin_id]);
        $_SESSION['admin_user']['pw'] = remember_pw_tag($new_hash); // kendi oturumu açık kalsın, diğerleri düşsün
        log_action('Şifre Değiştirildi', 'Settings', $admin_id, 'Admin hesabının şifresi değiştirildi.');
        set_flash('success', 'Şifreniz güncellendi.');
    }
    redirect('index.php?p=Settings');
}

// İlk kurulumdan kalan örnek sanal POS değerleri gerçek bilgi sanılmasın
db_query("UPDATE settings SET setting_value = '' WHERE (setting_key = 'payment_merchant_id' AND setting_value = 'MERCHANT_YENICERI_889') OR (setting_key = 'payment_api_key' AND setting_value = 'test_api_key_yeniceri_sec_99812')");

$setting_rows = db_fetch_all("SELECT * FROM settings");
$s = [];
foreach ($setting_rows as $row) {
    $s[$row['setting_key']] = $row['setting_value'];
}
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <h5 class="fw-bold text-dark mb-1">Site Genel Ayarları & SEO</h5>
        <p class="text-muted fs-7 mb-0">İletişim bilgileri (Ankara/Etimesgut), kargo ücretleri ve admin şifresi.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom p-4">
                <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-sliders text-danger me-2"></i> Sistem Konfigürasyonu</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="">
                    <input type="hidden" name="save_settings" value="1">

                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label fw-semibold fs-7">Site Başlığı (Title) *</label>
                            <input type="text" name="site_title" class="form-control" value="<?= e($s['site_title'] ?? '') ?>" required>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label fw-semibold fs-7">SEO Açıklaması</label>
                            <textarea name="site_description" class="form-control" rows="2"><?= e($s['site_description'] ?? '') ?></textarea>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">E-Posta Adresi</label>
                            <input type="email" name="site_email" class="form-control" value="<?= e($s['site_email'] ?? '') ?>">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Telefon Numarası</label>
                            <input type="text" name="site_phone" class="form-control" value="<?= e($s['site_phone'] ?? '') ?>">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">WhatsApp Hattı</label>
                            <input type="text" name="site_whatsapp" class="form-control" value="<?= e($s['site_whatsapp'] ?? '') ?>">
                        </div>

                        <div class="col-md-12">
                            <label class="form-label fw-semibold fs-7">Fiziksel Mağaza Adresi</label>
                            <input type="text" name="site_address" class="form-control" value="<?= e($s['site_address'] ?? '') ?>">
                        </div>

                        <?php foreach (['social_instagram' => 'Instagram', 'social_facebook' => 'Facebook', 'social_x' => 'X (Twitter)', 'social_youtube' => 'YouTube'] as $sk => $sl): ?>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold fs-7"><?= $sl ?> Adresi</label>
                                <input type="url" name="<?= $sk ?>" class="form-control" placeholder="https://..." value="<?= e($s[$sk] ?? '') ?>">
                            </div>
                        <?php endforeach; ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold fs-7">Aktarım Uygulaması İndirme Adresi</label>
                            <input type="url" name="nk_app_download_url" class="form-control" placeholder="https://github.com/.../kitapaktar.zip ya da Google Drive bağlantısı" value="<?= e($s['nk_app_download_url'] ?? '') ?>">
                            <div class="text-muted fs-8">Sahafların NadirKitap aktarım uygulamasını (kitapaktar, eski adı kitapekapp) indireceği adres. Normalde gerekmez: sunucu her kurulumda güncel tam paketi kendisi hazırlar ve Satıcı Paneli'ndeki tek indirme düğmesi ona gider. Bu adres yalnızca o paket hazırlanamazsa kullanılır (boşsa GitHub'daki 1.4.2 + ayrı güncelleme).</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Aktarım: saatte en fazla kitap</label>
                            <input type="number" min="0" step="1" name="nk_hourly_limit" class="form-control" value="<?= e($s['nk_hourly_limit'] ?? '1000') ?>">
                            <div class="text-muted fs-8">NadirKitap engellemesin diye: bir sahaf 1 saatte bu kadar kitap aktarınca uygulama saatin dolmasını bekler, sonra kaldığı yerden kendiliğinden devam eder (uygulama 1.4.6 ve sonrası). 0 = sınır yok.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Aktarım: NadirKitap istekleri arası (saniye)</label>
                            <input type="number" min="0.8" step="any" name="nk_request_interval_ms" class="form-control" value="<?= e(rtrim(rtrim(number_format(((int)($s['nk_request_interval_ms'] ?? 2000)) / 1000, 1, '.', ''), '0'), '.')) ?>">
                            <div class="text-muted fs-8">Uygulama NadirKitap'tan iki sayfayı en az bu kadar arayla çeker. Engel sık gelirse artırın (ör. 3-4).</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Excel aktarımı: saatte en fazla ISBN araması (sahaf başına)</label>
                            <input type="number" min="0" step="1" name="store_import_hourly_limit" class="form-control" value="<?= e($s['store_import_hourly_limit'] ?? '300') ?>">
                            <div class="text-muted fs-8">Satıcı Paneli'ndeki "Excel'den Toplu Ekle" sayfasında "ISBN ile kapak ve bilgi tamamla" seçeneği dış sitelere istek attığı için bir sahaf 1 saatte en fazla bu kadar satır için arama yapabilir (varsayılan 300). 0 = seçenek kapalı. Seçenek kapalıyken Excel'deki bilgilerle ekleme her zaman çalışır.</div>
                        </div>
                        <div class="col-12">
                            <input type="hidden" name="home_mix_store_books" value="0">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="home_mix_store_books" value="1" id="homeStore" <?= ($s['home_mix_store_books'] ?? '1') === '1' ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="homeStore">Ana sayfa vitrinleri karışık olsun (sahaf kitapları da)</label>
                                <div class="text-muted fs-8">Açıkken Vitrindekiler, Çok Satanlar, Yeni Ürünler, Seçtiklerimiz gibi bölümlerde Kitapların Efendisi'nin ve açık sahafların kitapları karışık görünür; bir sahafın toplu yüklemesi bölümü doldurmasın diye sahaflar sırayla dağıtılır. Kapalıyken vitrinlerde yalnızca Kitapların Efendisi'nin kendi kitapları görünür. Arama ve kategorilerde her zaman tüm kitaplar listelenir.</div>
                            </div>
                        </div>
                        <div class="col-12">
                            <input type="hidden" name="isbn_autosave" value="0">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="isbn_autosave" value="1" id="isbnAutosave" <?= ($s['isbn_autosave'] ?? '0') === '1' ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="isbnAutosave">ISBN yardımcısı: fotoğraftan sonra otomatik kaydet</label>
                                <div class="text-muted fs-8">Kapalıyken (önerilen) yardımcı yalnızca formu doldurur, Kaydet'e siz basarsınız. Açıkken fotoğrafla eklenen kitapta ad, yazar, yayınevi, fiyat ve kategori (formda zorunlu) bulunduysa 3 sn sonra kaydedilir (iptal edilebilir). Aynı ISBN zaten kayıtlıysa kaydedilmez.</div>
                            </div>
                        </div>
                        <div class="col-12">
                            <input type="hidden" name="domain_redirect" value="0">
                            <div class="form-check form-switch border border-warning rounded-3 bg-warning bg-opacity-10 p-3 ps-5">
                                <input class="form-check-input" type="checkbox" name="domain_redirect" value="1" id="domainRedirect" <?= ($s['domain_redirect'] ?? '0') === '1' ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="domainRedirect">Eski adresi (yenicerikitabevi.com) yeni adrese (kitaplarinefendisi.com) yönlendir</label>
                                <div class="text-muted fs-8">Yalnızca kitaplarinefendisi.com adresi bu siteyi açtıktan sonra açın (tarayıcıda https://kitaplarinefendisi.com yazıp sitenin geldiğini görün). Açıkken eski adrese gelen ziyaretçiler ve arama motorları kalıcı olarak (301) yeni adrese gönderilir; site içindeki kanonik adresler, site haritası ve robots.txt de yeni adresi gösterir. Makine uç noktaları eski adreste de yönlendirilmeden çalışmaya devam eder: aktarım uygulaması (uygulama, /api/), yer imi (/nk/) ve PayTR ödeme bildirimi (/paytr_callback.php); formlardan gönderilen (POST) istekler de yönlendirilmez. Kapatınca yönlendirme hemen durur (tarayıcılar 301'i bir süre hatırlayabilir). İlk açılışta ayarlardaki eski adresli bağlantılar (ör. uygulama indirme adresi) bir kez yeni adrese çevrilir; e-posta adresleri değişmez: yeni adreste posta kutusunu kurduktan sonra Site E-postası ve sipariş bildirim adresini yukarıdan kendiniz değiştirin. Dikkat: sepetler ve oturumlar tarayıcıda adrese bağlı tutulur; eski adreste sepetinde ürün olan ziyaretçilerin sepeti yeni adreste boş görünür ve herkes yeniden giriş yapar. ISBN yerel yardımcısını (D&amp;R/Kitapyurdu) kullanan bilgisayarlarda yardımcı açıldıktan sonra yeniden indirilip kurulmalıdır; eski kopya yalnızca eski adresten gelen istekleri kabul eder.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Sahaf ISBN yardımcısı: günlük fotoğraf sınırı</label>
                            <input type="number" min="0" name="isbn_store_photo_daily" class="form-control" value="<?= e($s['isbn_store_photo_daily'] ?? '40') ?>" placeholder="40">
                            <div class="text-muted fs-8">Her sahaf için günde en fazla bu kadar "fotoğraftan tanı" (Claude, maliyetli). Varsayılan 40; 0 = sınırsız.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Sahaf ISBN yardımcısı: saatlik arama sınırı</label>
                            <input type="number" min="0" name="isbn_store_lookup_hourly" class="form-control" value="<?= e($s['isbn_store_lookup_hourly'] ?? '120') ?>" placeholder="120">
                            <div class="text-muted fs-8">Her sahaf için saatte en fazla bu kadar "ISBN ile doldur" araması. Varsayılan 120; 0 = sınırsız.</div>
                        </div>
                        <div class="col-12"><small class="text-muted">Sosyal medya adresleri Google'daki işletme bilgisine (Organization / sameAs) eklenir. Boş bırakılanlar kullanılmaz.</small></div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Ücretsiz Kargo Limiti (TL)</label>
                            <input type="number" step="0.01" name="shipping_free_limit" class="form-control" value="<?= e($s['shipping_free_limit'] ?? '350.00') ?>">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Sabit Kargo Ücreti (TL)</label>
                            <input type="number" step="0.01" name="flat_shipping_cost" class="form-control" value="<?= e($s['flat_shipping_cost'] ?? '29.90') ?>">
                            <small class="text-muted">Aşağıda kargo firması seçilmezse bu ücret kullanılır.</small>
                        </div>

                        <div class="col-md-12">
                            <input type="hidden" name="ship_opts_present" value="1">
                            <label class="form-label fw-semibold fs-7 mb-1">Kargo Seçenekleri (ödeme sayfasında müşteri seçer)</label>
                            <div class="text-muted fs-8 mb-2">Çalıştığınız firmaları işaretleyip ücretini yazın. Ücretsiz kargo limiti ve kampanyalar tüm firmalar için geçerlidir. Hiçbiri işaretli değilse PTT Kargo sabit kargo ücretiyle kullanılır. Müşterinin seçtiği firma sipariş ekranına otomatik yazılır.</div>
                            <?php $cur_ship = []; foreach ((json_decode((string)($s['shipping_options'] ?? ''), true) ?: []) as $so) { $cur_ship[$so['carrier']] = $so['price']; } ?>
                            <div class="row g-2">
                                <?php foreach (shipping_carriers() as $ck => $cv): if ($ck === 'diger') continue; ?>
                                    <div class="col-md-6 col-lg-4">
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text bg-white" style="min-width: 210px;">
                                                <input class="form-check-input mt-0 me-2" type="checkbox" name="ship_on[<?= $ck ?>]" value="1" id="ship_<?= $ck ?>" <?= isset($cur_ship[$ck]) ? 'checked' : '' ?>>
                                                <label for="ship_<?= $ck ?>" class="mb-0"><?= e($cv['name']) ?></label>
                                            </span>
                                            <input type="number" step="0.01" min="0" name="ship_price[<?= $ck ?>]" class="form-control" placeholder="Ücret" value="<?= e($cur_ship[$ck] ?? ($s['flat_shipping_cost'] ?? '29.90')) ?>">
                                            <span class="input-group-text">TL</span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Kargolanan sipariş kaç gün sonra "Tamamlandı" olsun?</label>
                            <div class="input-group" style="max-width: 200px;">
                                <input type="number" min="0" max="60" name="order_autocomplete_days" class="form-control" value="<?= e($s['order_autocomplete_days'] ?? (string)ORDER_AUTOCOMPLETE_DAYS_DEFAULT) ?>">
                                <span class="input-group-text">gün</span>
                            </div>
                            <small class="text-muted">Siparişin bütün paketleri kargoya verildikten bu kadar gün sonra sipariş kendiliğinden "Tamamlandı" olur (müşteri "Teslim aldım" derse hemen olur). 0 yazarsanız kapanır.</small>
                        </div>

                        <div class="col-md-12 pt-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-building text-danger me-1"></i> Şirket / Satıcı Bilgileri</h6>
                            <small class="text-muted">Mesafeli Satış Sözleşmesi, Ön Bilgilendirme Formu ve KVKK metninde satıcı olarak gösterilir.</small>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label fw-semibold fs-7">Ticari Unvan (veya şahıs şirketi sahibinin adı soyadı)</label>
                            <input type="text" name="company_legal_name" class="form-control" value="<?= e($s['company_legal_name'] ?? '') ?>" placeholder="Örn: Yeniçeri Kitap Kırtasiye Ltd. Şti.">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Vergi Dairesi</label>
                            <input type="text" name="company_tax_office" class="form-control" value="<?= e($s['company_tax_office'] ?? '') ?>">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Vergi No / TC Kimlik No</label>
                            <input type="text" name="company_tax_number" class="form-control" value="<?= e($s['company_tax_number'] ?? '') ?>">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">MERSİS No (varsa)</label>
                            <input type="text" name="company_mersis" class="form-control" value="<?= e($s['company_mersis'] ?? '') ?>">
                        </div>

                        <div class="col-md-12 pt-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-bank text-danger me-1"></i> Havale / EFT Bilgileri</h6>
                            <small class="text-muted">Sipariş veren müşteriye bu bilgiler gösterilir.</small>
                        </div>

                        <div class="col-12">
                            <input type="hidden" name="eft_enabled" value="0">
                            <div class="form-check form-switch border rounded-3 bg-light p-3 ps-5">
                                <input class="form-check-input" type="checkbox" name="eft_enabled" value="1" id="eftEnabled" <?= ($s['eft_enabled'] ?? '0') === '1' ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold fs-7" for="eftEnabled">Müşteriler Havale / EFT ile ödeyebilsin</label>
                                <div class="text-muted fs-8">Kapalıyken ödeme sayfasında yalnızca kartla ödeme (PayTR) görünür; ödenmeden kitabı tutan havale siparişleri oluşmaz. Önceden verilmiş havale siparişleri etkilenmez.</div>
                                <?php if (($s['eft_enabled'] ?? '0') !== '1' && !paytr_live_enabled()): ?>
                                    <div class="alert alert-danger fs-7 mt-2 mb-0"><b>Dikkat:</b> PayTR canlı kartla ödeme kapalı ve Havale / EFT de kapalı: müşteriler şu anda sipariş veremez.</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Banka Adı</label>
                            <input type="text" name="bank_name" class="form-control" value="<?= e($s['bank_name'] ?? '') ?>" placeholder="Örn: Ziraat Bankası">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Hesap Sahibi (Alıcı Adı)</label>
                            <input type="text" name="bank_account_name" class="form-control" value="<?= e($s['bank_account_name'] ?? '') ?>">
                        </div>

                        <div class="col-md-12">
                            <label class="form-label fw-semibold fs-7">IBAN</label>
                            <input type="text" name="bank_iban" class="form-control font-monospace" value="<?= e($s['bank_iban'] ?? '') ?>" placeholder="TR00 0000 0000 0000 0000 0000 00">
                        </div>

                        <div class="col-md-12 pt-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-credit-card text-danger me-1"></i> PayTR Kartla Ödeme</h6>
                            <small class="text-muted">Bilgiler PayTR Mağaza Paneli &gt; Destek &amp; Kurulum &gt; Entegrasyon Bilgileri sayfasındadır. Anahtarları güvenli sunucu ayarlarında saklayın. Test modu müşterilere kartla ödeme açmaz. PayTR panelindeki Bildirim URL: <code><?= e(SITE_URL) ?>/paytr_callback.php</code></small>
                            <div class="mt-2">
                                <?php if (paytr_live_enabled()): ?>
                                    <span class="badge bg-success">Canlı kartla ödeme açık</span>
                                <?php elseif (paytr_enabled()): ?>
                                    <span class="badge bg-warning text-dark">Test modu · Müşterilere kartla ödeme kapalı</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Kartla ödeme kapalı</span>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-outline-primary ms-2" href="paytr-test.php">PayTR yönetici testi</a>
                            </div>
                        </div>
                        <?php
                        // Render ortam değişkeni varsa paneldeki değeri ezer: hangisinin kullanıldığı açıkça gösterilir
                        $pt_env = [];
                        foreach (['PAYTR_MERCHANT_ID' => 'Mağaza No', 'PAYTR_MERCHANT_KEY' => 'Mağaza Parola', 'PAYTR_MERCHANT_SALT' => 'Mağaza Gizli Anahtar', 'PAYTR_TEST_MODE' => 'Ödeme Modu'] as $ev => $el) {
                            $v = getenv($ev);
                            if ($v !== false && $v !== '') $pt_env[$ev] = $el;
                        }
                        $pt_cfg = paytr_config();
                        ?>
                        <div class="col-12">
                            <div class="border rounded-3 p-2 fs-8 <?= $pt_env ? 'border-danger bg-danger bg-opacity-10' : 'bg-light' ?>">
                                <b>Sitenin şu an kullandığı:</b> Mağaza No <code><?= e($pt_cfg['merchant_id'] !== '' ? $pt_cfg['merchant_id'] : '—') ?></code>
                                · Ödeme Modu <b><?= $pt_cfg['test_mode'] === '0' ? 'Canlı' : 'Test' ?></b>
                                <?php if ($pt_env): ?>
                                    <div class="mt-1 text-danger"><i class="bi bi-exclamation-triangle-fill me-1"></i>Şu bilgiler Render'daki ortam değişkenlerinden okunuyor ve bu sayfadaki değerleri ezer:
                                        <?= e(implode(', ', array_map(fn($k, $l) => $l . ' (' . $k . ')', array_keys($pt_env), $pt_env))) ?>.
                                        Değiştirmek için Render → servis → Environment bölümünde düzenleyin ya da silin (silerseniz bu sayfadaki değer kullanılır).</div>
                                <?php else: ?>
                                    <span class="text-muted">— bilgiler bu sayfadan okunuyor.</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Mağaza No (merchant_id)</label>
                            <input type="text" name="payment_merchant_id" class="form-control font-monospace" value="<?= e($s['payment_merchant_id'] ?? '') ?>">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Ödeme Modu</label>
                            <select name="paytr_test_mode" class="form-select">
                                <option value="1" <?= ($s['paytr_test_mode'] ?? '1') !== '0' ? 'selected' : '' ?>>Test Modu (gerçek para çekilmez)</option>
                                <option value="0" <?= ($s['paytr_test_mode'] ?? '1') === '0' ? 'selected' : '' ?>>Canlı Mod</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Mağaza Parola (merchant_key)</label>
                            <input type="password" name="payment_api_key" class="form-control font-monospace" autocomplete="new-password" placeholder="<?= !empty($s['payment_api_key']) ? 'Kayıtlı - değiştirmek için yazın' : '' ?>">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">Mağaza Gizli Anahtar (merchant_salt)</label>
                            <input type="password" name="payment_merchant_salt" class="form-control font-monospace" autocomplete="new-password" placeholder="<?= !empty($s['payment_merchant_salt']) ? 'Kayıtlı - değiştirmek için yazın' : '' ?>">
                        </div>
                    </div>

                    <div class="row g-3 mt-1" id="eposta">
                        <div class="col-md-12 pt-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-envelope-paper text-danger me-1"></i> E-posta (Sipariş Bildirimleri)</h6>
                            <small class="text-muted">Müşteriye "siparişiniz alındı" ve "kargoya verildi" e-postaları bu SMTP hesabıyla gönderilir. Gmail için: smtp.gmail.com, 587, TLS ve Google hesabında oluşturulan <b>uygulama şifresi</b>. Yandex: smtp.yandex.com.tr, 465, SSL. Hosting e-postası için hosting firmanızın SMTP bilgilerini kullanın.</small>
                            <div class="mt-2">
                                <?php if (trim($s['smtp_host'] ?? '') !== ''): ?>
                                    <span class="badge bg-success">SMTP tanımlı: <?= e($s['smtp_host']) ?></span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">SMTP tanımlı değil — e-postalar gönderilemez</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-semibold fs-7">SMTP Sunucusu</label>
                            <input type="text" name="smtp_host" class="form-control font-monospace" value="<?= e($s['smtp_host'] ?? '') ?>" placeholder="smtp.gmail.com">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold fs-7">Port</label>
                            <input type="number" name="smtp_port" class="form-control" value="<?= e($s['smtp_port'] ?? '587') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Güvenlik</label>
                            <select name="smtp_secure" class="form-select">
                                <?php foreach (['tls' => 'TLS / STARTTLS (587)', 'ssl' => 'SSL (465)', 'none' => 'Yok (önerilmez)'] as $k => $l): ?>
                                    <option value="<?= $k ?>" <?= ($s['smtp_secure'] ?? 'tls') === $k ? 'selected' : '' ?>><?= $l ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">SMTP Kullanıcı Adı</label>
                            <input type="text" name="smtp_user" class="form-control" value="<?= e($s['smtp_user'] ?? '') ?>" autocomplete="off" placeholder="siparis@kitaplarinefendisi.com">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold fs-7">SMTP Şifresi</label>
                            <input type="password" name="smtp_pass" class="form-control" autocomplete="new-password" placeholder="<?= !empty($s['smtp_pass']) ? 'Kayıtlı - değiştirmek için yazın' : '' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Gönderen Adresi</label>
                            <input type="email" name="mail_from_email" class="form-control" value="<?= e($s['mail_from_email'] ?? '') ?>" placeholder="Boşsa SMTP kullanıcı adı">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Gönderen Adı</label>
                            <input type="text" name="mail_from_name" class="form-control" value="<?= e($s['mail_from_name'] ?? 'Kitapların Efendisi') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold fs-7">Yeni Sipariş Bildirimi (size)</label>
                            <input type="email" name="order_notify_email" class="form-control" value="<?= e($s['order_notify_email'] ?? '') ?>" placeholder="Boşsa bildirim gönderilmez">
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-top">
                        <button type="submit" class="btn btn-danger font-semibold px-4 py-2 shadow">
                            <i class="bi bi-save me-1"></i> Ayarları Kaydet
                        </button>
                    </div>
                </form>

                <form method="POST" action="" class="border-top mt-4 pt-3">
                    <input type="hidden" name="send_test_mail" value="1">
                    <label class="form-label fw-semibold fs-7">Test e-postası gönder <small class="text-muted fw-normal">(önce ayarları kaydedin)</small></label>
                    <div class="input-group" style="max-width: 460px;">
                        <input type="email" name="test_mail_to" class="form-control" placeholder="alici@ornek.com" value="<?= e($_SESSION['admin_user']['email'] ?? '') ?>" required>
                        <button class="btn btn-outline-dark"><i class="bi bi-send me-1"></i> Gönder</button>
                    </div>
                </form>

                <?php $mail_logs = db_fetch_all("SELECT * FROM mail_log ORDER BY id DESC LIMIT 15"); ?>
                <?php if ($mail_logs): ?>
                    <div class="mt-4">
                        <div class="fw-semibold fs-7 mb-2">Son gönderilen e-postalar</div>
                        <div class="table-responsive"><table class="table table-sm fs-8 mb-0">
                            <thead class="table-light"><tr><th>Tarih</th><th>Alıcı</th><th>Konu</th><th>Durum</th></tr></thead>
                            <tbody>
                                <?php foreach ($mail_logs as $ml): ?>
                                    <tr><td class="text-nowrap"><?= e(date('d.m H:i', strtotime($ml['created_at']))) ?></td><td><?= e($ml['to_email']) ?></td><td><?= e($ml['subject']) ?></td>
                                    <td><?= $ml['status'] === 'gönderildi' ? '<span class="badge bg-success">Gönderildi</span>' : '<span class="badge bg-danger" title="' . e($ml['error']) . '">Hata</span> <span class="text-danger">' . e(mb_strimwidth((string)$ml['error'], 0, 80, '…', 'UTF-8')) . '</span>' ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom p-4">
                <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-shield-lock text-danger me-2"></i> Şifre Güncelleme</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="">
                    <input type="hidden" name="change_password" value="1">

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Mevcut Şifreniz</label>
                        <input type="password" name="current_password" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Yeni Şifre</label>
                        <input type="password" name="new_password" class="form-control" required minlength="10">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Yeni Şifre (Tekrar)</label>
                        <input type="password" name="confirm_password" class="form-control" required minlength="10">
                    </div>

                    <button type="submit" class="btn btn-dark w-100 font-semibold py-2">
                        <i class="bi bi-key-fill me-1"></i> Şifreyi Güncelle
                    </button>
                </form>
            </div>
        </div>

        <?php $admin_email = db_fetch("SELECT email FROM users WHERE id = ?", [$_SESSION['admin_user']['id']])['email'] ?? ''; ?>
        <div class="card border-0 shadow-sm rounded-4 mt-4">
            <div class="card-header bg-white border-bottom p-4">
                <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-envelope-at text-danger me-2"></i> Giriş E-postası</h5>
            </div>
            <div class="card-body p-4">
                <?php if ($admin_email === 'admin@yeniceri.com'): ?>
                    <div class="alert alert-warning fs-8 py-2">Hâlâ kurulumdaki varsayılan adresi kullanıyorsunuz. Bu adres herkese açık kaynak kodunda yazdığı için kendi e-postanızla değiştirmeniz önerilir.</div>
                <?php endif; ?>
                <form method="POST" action="">
                    <input type="hidden" name="change_email" value="1">

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Mevcut Giriş E-postası</label>
                        <input type="text" class="form-control bg-light" value="<?= e($admin_email) ?>" disabled>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Yeni E-posta</label>
                        <input type="email" name="new_email" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold fs-7">Mevcut Şifreniz</label>
                        <input type="password" name="current_password" class="form-control" autocomplete="current-password" required>
                    </div>

                    <button type="submit" class="btn btn-dark w-100 font-semibold py-2">
                        <i class="bi bi-envelope-check me-1"></i> E-postayı Güncelle
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
