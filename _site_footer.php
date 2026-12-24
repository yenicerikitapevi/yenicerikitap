<?php
/**
 * Vitrin sayfalarının ortak alt kısmı: alt bilgi, sepet çekmecesi, betikler ve </body></html>.
 * Kullanım: include __DIR__ . '/_site_footer.php'; (isteğe bağlı: $footer_scripts = '<script ...></script>')
 */
if (!defined('SITE_URL')) exit;
?>
    <footer>
        <div class="container">
            <div class="row g-4 pb-5 border-bottom border-secondary border-opacity-25">
                <div class="col-lg-3">
                    <div class="d-inline-block mb-3">
                        <img src="assets/images/logo_horizontal_light.png?v=4" onerror="this.onerror=null;this.src='assets/images/logo_horizontal.png?v=4'" alt="Kitapların Efendisi" style="height: 64px; object-fit: contain;">
                    </div>
                    <p class="fs-7 opacity-75 mb-3">Kitapların Efendisi, binlerce edebi eser, tarih araştırması ve çocuk kitabı ile Ankara Etimesgut merkezli okurlarına hızlı ve güvenli hizmet vermektedir.</p>
                    <div class="d-flex gap-2">
                        <a href="<?= e(whatsapp_link(setting('site_whatsapp', '05550000000'))) ?>" target="_blank" rel="noopener" class="btn btn-danger btn-sm rounded-pill font-bold px-3">
                            <i class="bi bi-whatsapp me-1"></i> WhatsApp Sipariş
                        </a>
                    </div>
                </div>

                <div class="col-lg-2 col-6">
                    <h5>Kurumsal</h5>
                    <ul class="list-unstyled fs-7">
                        <li class="mb-2"><a href="index.php">Anasayfa</a></li>
                        <li class="mb-2"><a href="contact.php">İletişim & Konum</a></li>
                        <li class="mb-2"><a href="/blog">Blog</a></li>
                        <li class="mb-2"><a href="legal.php?p=gizlilik">Gizlilik & Çerez Politikası</a></li>
                        <li class="mb-2"><a href="legal.php?p=kvkk">KVKK Aydınlatma Metni</a></li>
                    </ul>
                </div>

                <div class="col-lg-2 col-6">
                    <h5>Alıcı Rehberi</h5>
                    <ul class="list-unstyled fs-7">
                        <li class="mb-2"><a href="category.php">Tüm Kitaplar</a></li>
                        <li class="mb-2"><a href="siparis-takip.php">Sipariş Takibi</a></li>
                        <li class="mb-2"><a href="hesap.php">Hesabım</a></li>
                        <li class="mb-2"><a href="legal.php?p=teslimat-iade">Teslimat & İade Şartları</a></li>
                        <li class="mb-2"><a href="legal.php?p=mesafeli-satis">Mesafeli Satış Sözleşmesi</a></li>
                        <li class="mb-2"><a href="legal.php?p=on-bilgilendirme">Ön Bilgilendirme Formu</a></li>
                    </ul>
                </div>

                <div class="col-lg-2 col-6">
                    <h5>Satıcı Rehberi</h5>
                    <ul class="list-unstyled fs-7">
                        <li class="mb-2"><a href="magaza.php">Sahaflar</a></li>
                        <li class="mb-2"><a href="satici/kayit.php">Sahaf Olarak Satış Yap</a></li>
                        <li class="mb-2"><a href="satici/login.php">Sahaf Paneli Girişi</a></li>
                        <li class="mb-2"><a href="blog-yaz-kazan.php">Blog Yaz, Puan Kazan</a></li>
                    </ul>
                </div>

                <div class="col-lg-3">
                    <h5>Mağaza Lokasyon Bilgisi</h5>
                    <div class="fs-7 opacity-75">
                        <p class="mb-2"><i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= e(setting('site_address', 'İstasyon Mah. Hikmet Özer Cad. No:48/A Etimesgut / Ankara')) ?></p>
                        <p class="mb-2"><i class="bi bi-telephone-fill text-danger me-1"></i> <?= e(setting('site_phone', '0312 245 00 00')) ?></p>
                        <p class="mb-0"><i class="bi bi-envelope-fill text-danger me-1"></i> <?= e(setting('site_email', 'iletisim@kitaplarinefendisi.com')) ?></p>
                    </div>
                </div>
            </div>

            <?php include __DIR__ . '/_pay_badges.php'; ?>
            <div class="pt-3 text-center fs-7 opacity-50">
                &copy; <?= date('Y') ?> Kitapların Efendisi. Tüm hakları saklıdır.
            </div>
        </div>
    </footer>

    <div class="offcanvas offcanvas-end rounded-start-4" tabindex="-1" id="cartDrawer">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title fw-bold"><i class="bi bi-bag-fill text-danger me-2"></i> Alışveriş Sepetim</h5>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body p-4 d-flex flex-column">
            <div id="cartDrawerList" class="flex-grow-1"></div>
            <div class="border-top pt-3 mt-auto">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <span class="fw-bold text-dark">Toplam Tutar:</span>
                    <span class="fs-4 fw-extrabold text-danger" id="cartDrawerTotal">₺0,00</span>
                </div>
                <a href="checkout.php" class="btn btn-danger w-100 py-2.5 fw-bold rounded-3 shadow">
                    Sepeti Onayla ve Öde <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= asset_v('assets/js/app.js') ?>"></script>
    <?= $footer_scripts ?? '' ?>
    <?= track_script() ?>
</body>
</html>
