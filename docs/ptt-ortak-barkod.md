# PTT Ortak Barkod — Kitapların Efendisi

## Kapsam
- Yönetim → Sipariş Operasyonları → **PTT Ortak Barkod**.
- Tek paket için Trendyol 12, Hepsiburada 13, N11 14 veya Pazarama 16. Pazaryeri kargo kodu PTT'nin beklediği müşteri referansıdır. Doğrudan site siparişi, PayTR, stok ve mevcut sahaf etiketleri değişmez.
- Yönetici elle girer. Pazaryerinden siparişlerin API ile çekilmesi ve çok parçalı paketler bu değişiklikte yoktur. Kargo kabulünden önce iptal bu panelden yapılmaz.
- PTT veri kaydını onayladıktan sonra en az 100 × 100 mm etiket yazdırılır. Veri kaydı fiziksel kabul değildir. Belirsiz yanıtta otomatik tekrar yapılmaz ve yeni barkod verilmez; önce PTT tarafı sorgulanır.
- Bu araç, aynı tahsisli aralığı başka yazılım kullanmıyorsa açılmalıdır. Kullanıyorsa ayrı, çakışmasız alt aralık belirlenmeden açmayın.

## Güvenli yapılandırma
Varsayılan kapalıdır. PHP ortam değişkenlerini sunucunun gizli ayarlarında tanımlayın; değerleri Git'e veya sohbetlere koymayın.
- PTT_COMMON_MODE: önce test, onay sonrasında live.
- Ortama göre PTT_COMMON_TEST_ veya PTT_COMMON_LIVE_ ön ekiyle: CUSTOMER_ID, PASSWORD, BARCODE_START, BARCODE_END, SENDER. Başlangıç/bitiş 12 hane ve yalnızca o ortamın tahsisli aralığı olmalı. Gönderici adı sözleşmedeki hesapla eşleşmeli.
- PHP gereksinimleri: curl, DOM, mbstring, PDO. Yönetim sayfası ptt_common_packages tablosunu ilk açılışta kurar. Kısıtlı üretim hesabında tabloyu yetkili yönetici önceden kurmalıdır.
- Test girişinde uygulama yalnızca sentetik alıcı ve adres üretir. Gerçek müşteri kayıtlarını test ortamına göndermeyin. PTT test müşteri bilgileri, gizlilik/yetki durumu ve anlaşmaya özel alanlar doğrulanmadan üretimi açmayın.
- DB kaydı yalnızca yönetim içindir. Kabul edilmiş kaydın etiket bilgileri yeniden yazdırma amacıyla tutulur. Üretim açılmadan önce veri saklama süresi ve yedek erişimi belirlenmeli; süre sonu label_json silinmeli, barkod/referans/sonuç kaydıysa mükerrer gönderimi önlemek için korunmalıdır.
- Dokümandaki PTT web servisinin test WSDL adresi: https://pttws.ptt.gov.tr/PttVeriYuklemeTest/services/Sorgu?wsdl
- Birim testi: php tests/ptt_common_test.php. Kayıt ve olumsuz yanıtlar sentetik kargo örnekleriyle test edilir; dış çağrı yapmaz.
