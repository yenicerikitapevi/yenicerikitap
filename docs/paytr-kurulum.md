# PayTR ödeme kurulumu

- Canlı kart akışı mevcut iFrame entegrasyonudur. Mağaza kimliği ve yenilenmiş sırlar tercihen Render gizli ayarlarında: PAYTR_MERCHANT_ID, PAYTR_MERCHANT_KEY, PAYTR_MERCHANT_SALT. PAYTR_TEST_MODE=1 iken halka açık ödeme ekranında kart sunulmaz.
- PayTR Mağaza Paneli → Destek & Kurulum → Ayarlar → Bildirim URL: https://kitaplarinefendisi.com/paytr_callback.php, HTTPS.
- Yönetim → Site Ayarları → PayTR yönetici testi. Test gerçek sipariş, müşteri kaydı, stok hareketi, bildirim veya hakediş oluşturmaz. Sağlayıcının hazır test kartıyla deneyin. Yönetim ekranında test bildirimini, PayTR panelinde de işlemin başarılı durumunu doğrulayın.
- PayTR mağazayı canlı moda aldıktan ve test iki tarafta doğrulandıktan sonra, işletme onayıyla PAYTR_TEST_MODE=0 yapılabilir. Alt dükkânlara otomatik PayTR transferi kurulmamıştır; mevcut hakediş hesabına dokunulmaz.
- Resmî doküman: https://dev.paytr.com/home/iframe-api-entegrasyon-sureci ve https://dev.paytr.com/iframe-api/iframe-api-2-adim.
