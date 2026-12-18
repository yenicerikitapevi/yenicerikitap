<?php
require_once __DIR__ . '/../config.php';

auth_check('admin');

// Modüller sayfa düzeni basıldıktan sonra redirect() çağırıyor; çıktıyı tamponla ki yönlendirme başlığı gönderilebilsin.
// (Bu yüzden tampon kaldırılamaz: tarayıcı vazgeçse de PHP bunu fark etmez; oturum kilidi aşağıda erken bırakıldığı için
// yarım kalan yavaş bir sayfa artık sonraki tıklamaları bekletmez.)
ob_start();

$allowed_pages = [
    'FrontPage'    => 'frontpage.php',
    'Reports'      => 'reports.php',
    'Products'     => 'products.php',
    'Showcases'    => 'showcases.php',
    'BulkImport'   => 'bulkimport.php',
    'BulkImages'   => 'bulkimages.php',
    'Stores'       => 'stores.php',
    'Campaigns'    => 'campaigns.php',
    'Blog'         => 'blog.php',
    'BlogCategories' => 'blogcategories.php',
    'BlogAi'       => 'blogai.php',
    'BlogPoints'   => 'blogpoints.php',
    'Catalog'      => 'catalog.php',
    'Members'      => 'members.php',
    'Orders'       => 'orders.php',
    'Transactions' => 'transactions.php',
    'Payouts'      => 'payouts.php',
    'Messages'     => 'messages.php',
    'ActionLogs'   => 'actionlogs.php',
    'DataQuality'  => 'dataquality.php',
    'Cleanup'      => 'cleanup.php',
    'Storage'      => 'storage.php',
    'Watermarks'   => 'watermarks.php',
    'NkCategories' => 'nkcategories.php',
    'Settings'     => 'settings.php'
];

$requested_p = sanitize($_GET['p'] ?? 'FrontPage');

if (array_key_exists($requested_p, $allowed_pages)) {
    $current_p = $requested_p;
    $module_file = __DIR__ . '/modules/' . $allowed_pages[$requested_p];
} else {
    $current_p = 'FrontPage';
    $module_file = __DIR__ . '/modules/frontpage.php';
}

$admin_name = $_SESSION['admin_user']['name'] ?? 'Yönetici';
$unread_messages = db_fetch("SELECT COUNT(*) as cnt FROM contact_messages WHERE is_read = 0")['cnt'] ?? 0;
$pending_sellers = db_fetch("SELECT COUNT(*) as cnt FROM stores WHERE approval_status = 'pending'")['cnt'] ?? 0;
$flash_html = get_flash();

// Oturum kilidini erken bırak (yalnızca GET/HEAD): PHP oturum dosyası açık kaldıkça aynı tarayıcıdaki diğer tıklamalar
// bu sayfa bitene kadar bekler. Düzenin ve modüllerin GET'te okuduğu her şey yukarıda okundu; modüllerin GET'te kendileri
// ürettiği form belirteçleri burada önceden üretilir (aynı anda açılan iki sekme farklı belirteç yazıp birbirini bozmasın).
// Kapatıldıktan sonra yapılan oturum değişiklikleri (ör. GET'te set_flash + redirect) istek sonunda yazılır
// (config.php: session_release_for_read / session_flush_late_writes). POST istekleri eskisi gibi oturumu açık tutar.
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    foreach (['bulk_images_token', 'bulk_import_token', 'payout_token', 'showcase_token'] as $tok_key) {
        if (empty($_SESSION[$tok_key])) $_SESSION[$tok_key] = bin2hex(random_bytes(16));
    }
    if (empty($_SESSION['watermark_csrf'])) $_SESSION['watermark_csrf'] = bin2hex(random_bytes(32));
    if (function_exists('blog_csrf_token')) blog_csrf_token();
    session_release_for_read();
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Yönetim Paneli | Kitapların Efendisi</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="icon" href="/favicon.ico?v=3" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/assets/images/favicon-32.png?v=3"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=3">
</head>
<body>
    <div class="admin-wrapper">
        <aside class="admin-sidebar shadow-lg">
            <div class="p-3 border-bottom border-secondary border-opacity-25 text-center">
                <a href="index.php?p=FrontPage" class="text-white text-decoration-none d-inline-block">
                    <div class="bg-white p-2 rounded-3 mb-1 shadow-sm d-inline-block">
                        <img src="../assets/images/logo_horizontal.png?v=3" alt="Kitapların Efendisi" style="height: 50px; object-fit: contain;">
                    </div>
                    <small class="fw-bold text-secondary fs-8 d-block text-uppercase tracking-wider">Admin Panel</small>
                </a>
            </div>

            <nav class="mt-3">
                <div class="px-3 mb-2 text-uppercase text-secondary fs-8 fw-bold">Ana Menü</div>
                
                <a href="index.php?p=FrontPage" class="nav-link <?= $current_p === 'FrontPage' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
                
                <a href="index.php?p=Reports" class="nav-link <?= $current_p === 'Reports' ? 'active' : '' ?>">
                    <i class="bi bi-graph-up-arrow"></i> Raporlar & Trafik
                </a>

                <a href="index.php?p=Products" class="nav-link <?= $current_p === 'Products' ? 'active' : '' ?>">
                    <i class="bi bi-book"></i> Kitap Yönetimi
                </a>

                <a href="index.php?p=Showcases" class="nav-link <?= $current_p === 'Showcases' ? 'active' : '' ?>">
                    <i class="bi bi-stars"></i> Ana Sayfa Vitrinleri
                </a>

                <a href="index.php?p=BulkImport" class="nav-link <?= $current_p === 'BulkImport' ? 'active' : '' ?>">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Excel'den Toplu Ekle
                </a>

                <a href="index.php?p=BulkImages" class="nav-link <?= $current_p === 'BulkImages' ? 'active' : '' ?>">
                    <i class="bi bi-images"></i> Toplu Görsel Yükleme
                </a>

                <a href="index.php?p=Stores" class="nav-link <?= $current_p === 'Stores' ? 'active' : '' ?>">
                    <i class="bi bi-shop"></i> Alt Dükkanlar (Sahaflar)
                    <?php if ($pending_sellers > 0): ?><span class="badge bg-warning text-dark rounded-pill ms-1" title="Onay bekleyen başvuru"><?= (int)$pending_sellers ?></span><?php endif; ?>
                </a>

                <a href="index.php?p=Campaigns" class="nav-link <?= $current_p === 'Campaigns' ? 'active' : '' ?>">
                    <i class="bi bi-gift"></i> Kampanyalar
                </a>

                <a href="index.php?p=Blog" class="nav-link <?= in_array($current_p, ['Blog', 'BlogCategories', 'BlogPoints'], true) ? 'active' : '' ?>">
                    <i class="bi bi-journal-text"></i> Blog
                </a>

                <a href="index.php?p=BlogAi" class="nav-link <?= $current_p === 'BlogAi' ? 'active' : '' ?>">
                    <i class="bi bi-robot"></i> Yapay Zekâ İncelemeleri
                </a>

                <a href="index.php?p=Catalog" class="nav-link <?= $current_p === 'Catalog' ? 'active' : '' ?>">
                    <i class="bi bi-tags"></i> Yazar & Yayınevi
                </a>

                <a href="index.php?p=Orders" class="nav-link <?= $current_p === 'Orders' ? 'active' : '' ?>">
                    <i class="bi bi-bag-check"></i> Sipariş Operasyonları
                </a>

                <a href="index.php?p=Members" class="nav-link <?= $current_p === 'Members' ? 'active' : '' ?>">
                    <i class="bi bi-people"></i> Müşteri Yönetimi
                </a>

                <a href="index.php?p=Transactions" class="nav-link <?= $current_p === 'Transactions' ? 'active' : '' ?>">
                    <i class="bi bi-credit-card-2-front"></i> Ödeme Kayıtları
                </a>

                <a href="index.php?p=Payouts" class="nav-link <?= $current_p === 'Payouts' ? 'active' : '' ?>">
                    <i class="bi bi-wallet2"></i> Hakediş Ödemeleri
                </a>

                <a href="index.php?p=Messages" class="nav-link <?= $current_p === 'Messages' ? 'active' : '' ?>">
                    <i class="bi bi-envelope"></i> Mesajlar
                    <?php if ($unread_messages > 0): ?><span class="badge bg-danger rounded-pill ms-1"><?= (int)$unread_messages ?></span><?php endif; ?>
                </a>

                <div class="px-3 mt-4 mb-2 text-uppercase text-secondary fs-8 fw-bold">Sistem & Denetim</div>

                <a href="index.php?p=DataQuality" class="nav-link <?= $current_p === 'DataQuality' ? 'active' : '' ?>">
                    <i class="bi bi-clipboard2-check"></i> Veri Kontrolü
                </a>

                <a href="index.php?p=Cleanup" class="nav-link <?= $current_p === 'Cleanup' ? 'active' : '' ?>">
                    <i class="bi bi-trash3"></i> Örnek Veri Temizliği
                </a>
                <a href="index.php?p=Storage" class="nav-link <?= $current_p === 'Storage' ? 'active' : '' ?>">
                    <i class="bi bi-hdd"></i> Disk Kullanımı
                </a>

                <a href="index.php?p=ActionLogs" class="nav-link <?= $current_p === 'ActionLogs' ? 'active' : '' ?>">
                    <i class="bi bi-journal-text"></i> İşlem Logları
                </a>

                <a href="index.php?p=Watermarks" class="nav-link <?= $current_p === 'Watermarks' ? 'active' : '' ?>">
                    <i class="bi bi-images"></i> Görsel Temizliği
                </a>

                <a href="index.php?p=Settings" class="nav-link <?= $current_p === 'Settings' ? 'active' : '' ?>">
                    <i class="bi bi-sliders"></i> Site Ayarları
                </a>

                <div class="px-3 mt-5">
                    <a href="../index.php" target="_blank" class="btn btn-outline-light btn-sm w-100 mb-2">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Siteye Git
                    </a>
                    <a href="logout.php" class="btn btn-danger btn-sm w-100 font-bold">
                        <i class="bi bi-power me-1"></i> Oturumu Kapat
                    </a>
                </div>
            </nav>
        </aside>

        <main class="admin-content">
            <header class="d-flex align-items-center justify-content-between pb-3 mb-4 border-bottom">
                <div>
                    <h4 class="fw-bold mb-0 text-dark">
                        <?php
                        $titles = [
                            'FrontPage' => 'Genel Bakış & İstatistikler',
                            'Reports' => 'Raporlar & Trafik Analizi',
                            'Products' => 'Kitap & Katalog Yönetimi',
                            'Showcases' => 'Ana Sayfa Vitrinleri',
                            'BulkImport' => "Excel'den Toplu Kitap Ekle",
                            'BulkImages' => 'Toplu Görsel Yükleme',
                            'Stores' => 'Alt Dükkanlar & Satıcı Yönetimi',
                            'Campaigns' => 'Kampanyalar & Kuponlar',
                            'Blog' => 'Blog Yönetimi',
                            'BlogCategories' => 'Blog Kategorileri',
                            'BlogAi' => 'Yapay Zekâ Kitap İncelemeleri',
                            'BlogPoints' => 'Blog: Üye Yazıları ve Puanlar',
                            'Members' => 'Müşteri & Üye Yönetimi',
                            'Orders' => 'Sipariş Operasyonları',
                            'Transactions' => 'Ödeme & Finans Takibi',
                            'Payouts' => 'Sahaf Hakediş Ödemeleri',
                            'Messages' => 'Gelen Mesajlar',
                            'ActionLogs' => 'Sistem ve Denetim Logları',
                            'DataQuality' => 'Veri Kontrolü (SEO)',
                            'Cleanup' => 'Örnek Veri Temizliği',
                            'Storage' => 'Disk Kullanımı',
                            'Watermarks' => 'Görsel Temizliği',
                            'NkCategories' => 'NadirKitap Kategori Adları',
                            'Settings' => 'Genel Site Ayarları'
                        ];
                        echo $titles[$current_p] ?? 'Yönetim Paneli';
                        ?>
                    </h4>
                    <span class="text-muted fs-7">Parametre: <code>p=<?= e($current_p) ?></code></span>
                </div>

                <div class="d-flex align-items-center gap-3">
                    <div class="d-flex align-items-center gap-2 bg-white px-3 py-2 rounded-4 shadow-sm border">
                        <i class="bi bi-person-circle fs-4 text-danger"></i>
                        <div>
                            <div class="fw-bold fs-7 lh-1"><?= e($admin_name) ?></div>
                            <small class="text-muted fs-8">Sistem Yöneticisi</small>
                        </div>
                    </div>
                </div>
            </header>

            <?= $flash_html ?>

            <?php
            if (file_exists($module_file)) {
                include $module_file;
            } else {
                echo '<div class="alert alert-danger">Hata: Modül dosyası bulunamadı!</div>';
            }
            ?>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/stock-edit.js?v=1" defer></script>
</body>
</html>
