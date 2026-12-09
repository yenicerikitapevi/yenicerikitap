# kitapaktar yaması (1.5.0)

Sahafların NadirKitap → kitaplarinefendisi.com (eski adı Yeniçeri Kitabevi, yenicerikitabevi.com) aktarımında kullandığı Windows uygulaması (Java 17 + JavaFX, jpackage). Kaynak kodu yok;
1.4.2 dağıtımındaki jar'ın derlenmiş sınıflarına ASM yamaları uygulanır. Uygulamanın eski adı **kitapekapp** (1.4.13'e kadar).

- **1.5.0:** Uygulamanın adı **kitapaktar** oldu ve indirme paketi küçüldü (370 MB → yaklaşık 100 MB; aşağıda "Paket düzeni").
  - Pencere başlığı, üst şerit ve alt bilgi: "kitapaktar — Kitap Aktarım Uygulaması", "KİTAPAKTAR — KİTAP AKTARIM ARACI", "kitapaktar Kitap Aktarım Uygulaması v1.5.0" (`NkUploaderApp`, `ldc` sabitleri ve `makeConcatWithConstants` tarifi; `Patch.OLD_NAME/NEW_NAME` ve `Patch.TEXTS`). Jar'da ekranda görünen başka ad metni yok (bütün sınıfların sabit havuzu tarandı).
  - **Uygulama NadirKitap'a bağlı görünmez** (ileride başka kaynaklardan aktarım için de kullanılabilsin diye; işlev aynı, adres alanı NadirKitap mağaza adresini ya da kodunu kabul eder). `Patch.TEXTS` (`NkUploaderApp`, `NkUploaderApp$1`; ikisinin de sabit havuzu sıfırdan kurulur, eski metinler sınıf dosyasında kalmaz) ve `LimitText`/`SoldCheck` kaynakları:
    - üst alt yazı: "…, NadirKitap mağaza kodunuzu veya bağlantınızı girerek …" → "Kullanıcı adı ve şifrenizle giriş yapın, kitapların çekileceği adresi girerek kitaplarınızı alt dükkanınıza aktarın."
    - "1. Satıcı Girişi ve NadirKitap Mağaza Bilgisi" → "1. Satıcı Girişi ve Kitapların Çekileceği Adres"; alan etiketi "NadirKitap Kodu veya Bağlantısı:" → "Kitapların Çekileceği Adres:"; yer tutucu (gerçek bir dükkânın adı ve kodu yerine) "Örn: https://www.nadirkitap.com/magazaniz-sahaf123.html" (1366 genişlikte alana sığar)
    - boş alan uyarısı "NadirKitap Bilgisi Gerekli / Lütfen NadirKitap mağaza kodunuzu (örn: 348635) veya mağaza bağlantınızı (URL) girin." → "Adres Gerekli / Lütfen kitapların çekileceği adresi girin."
    - bağlantı durumu "NK Mağaza Kodu: X" ve giriş günlüğü "(NadirKitap Mağaza Kodu: X)" → "Kaynak: X" (`NkUploaderApp$1`); aktarım başlangıç günlüğü "NK Mağaza: X" → "Kaynak: X" (`LimitText.startLog`); Satılanları Kontrol Et günlüğü "NadirKitap mağaza X liste sayfaları" → "kaynak (X) liste sayfaları" (`SoldCheck`)
    - Sunucu hata yanıtları: sunucu `success=false` döndürünce uygulama hata penceresinde, durum satırında ve günlükte yalnızca ham hata kodunu (ör. `INVALID_CREDENTIALS`, `MISSING_NK_CODE`) gösteriyordu, sunucunun Türkçe mesajını değil. Artık sunucunun ilk mesajı gösterilir, mesaj yoksa eskisi gibi kod (`UploadHelper`'daki `ApiResponse.error()` çağrısı → `LimitText.apiError`). Ör. adres alanına NadirKitap mağazası olmayan bir şey girilip dükkânın kayıtlı kodu da yoksa: "Kitapların çekileceği adres tanınamadı. Lütfen NadirKitap mağaza adresinizi girin." (`api/nkapp/index.php`); şifre yanlışsa "Şifre hatalı. Lütfen şifrenizi kontrol edin."
    - Kalan NadirKitap ifadeleri gerçekten NadirKitap'a özgü işlevi anlatır ve bilerek değişmedi: raf kodu ("NadirKitap satıcı girişi gerektirir", "NadirKitap Oturumu Aç", oturum durum/hata yazıları), NadirKitap HTTP/erişim/engel mesajları, Satılanları Kontrol Et açıklaması ve onay penceresi, "NadirKitap senkronizasyonu" (Satılanları Düşür) günlükleri, CSV başlığı `NadirKitap_Kodu`, filigran günlüğü, URL ve CSS seçicileri. Kullanıcı adı alanının yer tutucusu "Örn: umaysahaf" değişmedi.
  - `application.properties`: `app.name=kitapaktar`, `app.version=1.5.0`. Günlükler `%LOCALAPPDATA%\kitapaktar\logs\kitapaktar.log` (logback.xml).
  - `NkUploaderApp.loadSavedCredentials` içindeki koda gömülü varsayılan kullanıcı adı, şifre ve NadirKitap mağaza adresi (gerçek bir mağazanın bilgileri) boş dizeye çevrildi; `NkUploaderApp` sabit havuzu sıfırdan kurulduğu için eski şifre ve varsayılan değerler sınıf dosyasında kalmadı. Kayıtlı giriş bilgileri etkilenmez. Kullanıcı adı alanının yer tutucu örneğinde ("Örn: umaysahaf") aynı mağazanın kullanıcı adı durur (şifre değil); adres alanınınki genel bir örnek.
  - **Dikkat:** aynı kullanıcı adı ve şifre herkese açık GitHub `kitapekapp-v1.4.2` release'indeki 1.4.2 jar'ında ve git geçmişindeki eski güncelleme zip'lerinde hâlâ okunabilir (release silinemiyor, panelin yedek indirme bağlantısı oraya gider). Asıl önlem: o satıcı hesabının şifresi sunucuda değiştirilmelidir.
  - **Yan panel düzeni** (`SidePanels`, `NkUploaderApp.start` sonunda `SoldCheck.install`'dan sonra): yatay ekranda **sol panel** 1. Satıcı Girişi ve Kitapların Çekileceği Adres (etiketler alanların üstünde; bağlantı durumu, Alt Dükkânı aç / Yedek klasörü) ve 2. Çekilecek Kitap Sayısı, Raf Kodu ve Yedekleme Ayarları (kitap sayısı, raf kodu + NadirKitap oturumu, yedekle, yeniden güncelle, sayfa seçimi, ürün türü); **sağ panel** "3. Aktarım ve İşlem Günlüğü": Aktar / Durdur, Satılanları Düşür / Eşitle / Satılanları Kontrol Et (+ açıklaması), durum yazısı, ilerleme çubuğu ve pencere boyunca uzayan günlük. Üst başlık bandı inceltildi, alt bilgi aynı. Denetimler yeniden oluşturulmaz, aynı nesneler yeni kaplara taşınır (olay bağları, `updateControlStates`/`SoldCheck.update`, aktarım sırasındaki kilitler aynen). Uzun yazılar satıra sarılır, kısa yazılar ve düğmeler "..." ile kesilmez; dar pencerede düğmeler alt alta dizilir; sayfa seçimi ve ürün türü yalnızca sol panelin iç genişliğine sığıyorsa yan yana durur, sığmıyorsa alt alta iner (sol panel hiçbir genişlikte sağ kenardan kırpılmaz). Pencere ekranın kullanılabilir alanına sığdırılır (1500x860'tan küçük ekranda alanın tamamı, büyük ekranda ~%84 genişlik, ortalı; en küçük 900x540). Sol panel gerekirse kendi içinde, çok küçük ekranda (%150 ölçekli 1366x768) pencerenin tamamı görünür bir dikey kaydırma çubuğuyla kaydırılır. Beklenen düğüm yapısı bulunamazsa düzen hiç değiştirilmez, yarıda hata olursa eski düzen, taşınan düğümlerin yerleşim kısıtları ve boyutlarıyla birlikte geri kurulur (günlüğe uyarı yazılır).
  - **Değişmeyenler:** Java paket ve sınıf adları (`com.netarti.nkapp`). Kayıtlı giriş bilgileri `Preferences.userNodeForPackage(NkUploaderApp.class)` ile paket adına bağlı (Windows'ta `HKCU\Software\JavaSoft\Prefs\com\netarti\nkapp\ui`), bu yüzden exe/klasör/cfg adı değişse de korunur. Sunucu yolu `/api/nkapp`, ayar anahtarı `nk_app_download_url`, düğme adı "Satılanları Kontrol Et", GitHub'daki `kitapekapp-v1.4.2` release'i.
  - Klasör değişince eski klasörde kalanlar: `yedek\` (göreli yol, uygulama klasörü) ve eski günlükler. OKU-KURULUM.txt yedek klasörünün taşınmasını anlatır.
  - Bilinen kalıntı: exe'nin sürüm kaynağında (dosya özellikleri, Görev Yöneticisi) hâlâ `kit-app` / 1.4.2 yazar; değiştirmek için kaynak düzenleyici (rcedit) gerekir.

Önceki sürümler (kitapekapp):

- **500** seçeneği açık.
- **1000** seçeneğinin yerine **Sınırsız** geldi. Sınırsız'ın değeri 100000'dir, yani pratikte mağazadaki tüm kitaplar aktarılır.
- Ekrandaki yazılar Sınırsız seçildiğinde sayı yerine "tüm kitaplar" diyor (`LimitText`).
- İlerleme çubuğu Sınırsız'da da ilerliyor (`LimitText.ratio`).
- **1.4.5:** Filigran temizliği iyileşti (`WmAlign`). Uygulamanın kendi temizleyicisi NadirKitap filigran şablonunu her görselde sabit konumlara koyuyordu; fotoğraf 1-2 piksel kaymışsa harflerin yerinde açık/koyu "kabartma" izi kalıyordu. `WmAlign`, her damgayı ±6 piksel içinde fotoğraftaki filigranla en iyi örtüştüğü yere hizalar, sonra uygulamanın temizleyicisini bu konumlarla çalıştırır. `ImageUtil.removeWatermarkBytes` artık `cleanWatermark` yerine `WmAlign.clean` çağırır. Bir hata olursa eski temizleyiciye düşer.
- **1.4.6:** Saatlik aktarım sınırı. Uygulamanın kendi kodunda, her sayfa gönderiminden sonra "bekle (dakika)" değeri gelirse bekleyip kaldığı sayfadan devam eden bir bölüm vardı, ama `UploadClient` sunucunun yanıtını atıp hep 0 döndürüyordu. Yama sunucunun sayfa yanıtını (`payload`, dakika) saklar (`LimitText.rememberPause`) ve dönüş değeri yapar (`LimitText.withPause`). `UploadProcessor` bekleme sırasında gösterdiği "Sunucu bağlantısı tekrar kuruluyor" yazısı yerine saatlik sınır açıklamasını ve devam saatini yazar (`LimitText.pauseStart/pauseEnd`). Bekleme bir bölümün (ör. Kitap&Dergi) son sayfasında gelirse uygulama sayfa arasında beklemiyordu; yama bu beklemeyi sonraki bölümün başında uygular (`pendingWaitStart/End`). Seçilen 25/250/500 sınırı aynı sayfada dolarsa beklenmez. Sayıyı sunucu belirler: `api/nkapp` mağaza başına 1 saatte gelen kitapları sayar, panelde **Site Ayarları → Aktarım: saatte en fazla kitap** (varsayılan 1000) dolunca pencerenin kalan dakikasını döndürür. Eski sürümler bu sayıyı yok sayar.
- **1.4.7:** Her taranan sayfa günlüğe yazılır (`LimitText.pageLog`; ilk sayfa, her 5 sayfa, son sayfa ve yeni kitap gönderilen sayfalar): "Sayfa 12 / 180 tarandı — henüz yeni kitap yok (sitede olanlar atlanıyor)". Önceden sitede olan kitaplar atlanırken ekranda hiçbir şey değişmiyor, uygulama donmuş görünüyordu.
- **1.4.8:** NadirKitap liste sayfası açılamazsa (ör. HTTP 504, NadirKitap'ın kendi sunucusunda zaman aşımı) aktarım bitmiyordu: hata "Bilgi" penceresinde HTML olarak görünüp aktarım duruyordu. Artık `UploadProcessor`'ın liste sayfası çekimi `LimitText.fetchPage` üzerinden yapılır; G/Ç ve HTTP hatalarında 3, 10 ve 20 dakika bekleyip yeniden dener (Durdur düğmesi bekleme sırasında da çalışır). Yine de durursa pencere kısa bir Türkçe açıklama ve kaldığı sayfayı gösterir (`LimitText.shortError`).
- **1.4.9:** NadirKitap'tan açılan her liste sayfasındaki tüm ürün kodları (sitede olup atlananlar dahil), ürün türü (adreste `tip=efemera` varsa Sanat & Koleksiyon) ve toplam sayfa sayısıyla sunucuya bildirilir: `POST /pbatch/{mağaza}/seen/{BOOK|EPHEMERA}/{sayfa}` (`LimitText.fetchPage` → `reportSeen`). Boş 1. sayfa yalnızca NadirKitap arama sayfası olarak tanındıysa "bu türde ürün yok" diye bildirilir. Sunucu (`_nk_sync.php` → `nk_seen_candidates`) iki türün de 1..son sayfası son 48 saatte görüldüyse görünmeyen kitapları satıcıya listeler; bu yöntemle bulunanlar hiçbir zaman otomatik düşürülmez (satıcı onaylar). Bildirim başarısız olursa aktarım etkilenmez.
- **1.4.10:** İkinci filigran türü (`WmLogo`): eski ilanların 250 px genişlikteki görsellerinde altta ortada tek, büyük, yarı saydam beyaz "NADIRKITAP" logosu var; çapraz desen temizleyicisi bunu silemiyordu. Logonun piksel piksel saydamlığı (en çok ~0,42) beş örnek görselden çıkarılıp sınıfa gömüldü. `WmLogo.clean` logoyu alt kenara göre beklenen yerde ±3 px arar (yüksek geçiren benzerlik ≥ 0,30; örneklerde 0,44–0,89, logosuz 199 görselde en çok 0,14), bulursa beyaz katmanı geri alır (`(görsel − 255·a)/(1 − a)`), yakındaki logo dışı piksellerin aralığına sıkıştırır ve 3x3 ortanca uygular. `WmAlign.clean` önce bunu dener; logo bulunduysa çapraz desen temizleyicisi çalışmaz.
- **1.4.11:** NadirKitap engeli kendiliğinden atlatılır (asıl yazılımın tasarımındaki zincir tamamlandı). Uygulama 429 alınca zaten Retry-After kadar bekleyip yeniden dener ve sunucuya `error-report` gönderir; artık (a) ekrana açık bir mesaj yazar (`LimitText.rateLimited`, `UploadProcessor`'ın engel dinleyicisinin başında, en çok dakikada bir), (b) sunucu raporu alınca mağaza için `nk_block_until_{id}` kaydeder (Retry-After, yoksa 15 dk; 5–120 dk) ve engel bitene kadar sayfa yanıtlarında bekleme dakikası döndürür (`nk_block_pause_minutes`). Bekleme yazısı nedeni (engel / saatlik sınır) belirtir.
- **1.4.12:** Çapraz desen, sabit boyutlu yerleşim (`WmTile`). Uygulamanın temizleyicisi damga konumlarını ve şablonu görsel boyutuyla ölçekliyordu (w/412, h/550); NadirKitap'ın 500x667 görsellerinde desen ölçeklenmiyor: şablon 1:1, konumlar üstten sabit ve sağ kenara dayalı (`x = STAMP_POS.x + (w − 412)`), yatay görsellerde aynı desen 90° saat yönünün tersine dönük. Bu yüzden o boyutlarda filigran hiç silinmiyordu. `WmTile` yerleşimi arar (8 damganın en iyi 4'ünün ortalama benzerliği ≥ 0,25; örneklerde 0,40–0,67, desensiz 156 görselde en çok 0,11), bulursa her damgayı 412x550'lik 1:1 tuvalde uygulamanın kendi temizleyicisiyle temizleyip geri yapıştırır; yatay görsel önce döndürülür. Bulamazsa eski ölçekli yol (`WmAlign`) çalışır.
- **1.4.13:** **Satılanları Kontrol Et** düğmesi (`SoldCheck`). NadirKitap sunucudan taramayı engellediği için satılanlar, uygulamanın liste sayfalarında gördüğü kodlara dayanıyor (1.4.9); bunun için önce "Tüm Ürünler" + "Sınırsız" ile tam aktarım gerekiyordu, büyük mağazalarda saatler sürüyordu. Düğme aktarım düğmelerinin altındaki satırdadır; onay penceresinden sonra normal aktarımın kodunu (`UploadProcessor`, Tüm Ürünler, 1..son sayfa, sınırsız) yalnızca tarama için çalıştırır: `/pbatch/{mağaza}/start` ile aktarım kaydı açılır, her liste sayfasının kodları `fetchPage → reportSeen` ile `/seen`e bildirilir, sonda `/finish` gider. Sayfadaki ürünleri açıp gönderilecek kitapları hazırlayan özel metot `LimitText.pageItems` üzerinden çağrılır; tarama iş parçacığında boş liste döner, yani ürün detay sayfası açılmaz, fotoğraf indirilmez, siteye kitap gönderilmez (normal aktarımda asıl metot aynen çağrılır). NadirKitap 429 beklemesi, sayfa yeniden denemesi ve Durdur düğmesi normal aktarımdaki gibi çalışır; tarama sürerken aktarım düğmeleri kapalıdır. Ekranda "Kitap & Dergi: sayfa X / Y tarandı" yazar. Kontrolde `/seen` bildirimi başarısızsa iki kez daha denenir ve sayılır. Tarama bitince `/sync-sold` çağrılır ve yanıtı gösterilir; bu yöntemle bulunan kitaplar sunucuda hiçbir zaman kendiliğinden düşürülmez (`nk_seen_candidates` → `safe=false`), satıcı Satıcı Paneli'nde onaylar. Hiçbir sayfa bildirilemediyse `/sync-sold` çağrılmaz.
- `updateControlStates` içinde 500 ve Sınırsız düğmeleri her durum güncellemesinde yeniden kapatılıyordu. Artık 25/250 gibi yalnızca aktarım sürerken kapalı (`!idle`). 1.4.3'teki "düğmeler gri kalıyor" sorunu bu.

Yama, 1.4.2 dağıtımındaki `app/kit-app-1.4.2-small.jar` dosyasının derlenmiş sınıflarına uygulanır. Sınıflar byte-buddy içindeki ASM ile değiştirilir; uygulamanın kaynak kodu gerekmez. Değişen sınıflar:

- `NkUploaderApp`
- `NkUploaderApp$2`
- `NkUploaderApp$2$1`
- `UploadClient`
- `ImageUtil` (yalnızca `removeWatermarkBytes` içindeki çağrı)
- `UploadProcessor` (bekleme yazıları, sayfa günlüğü, liste sayfası yeniden denemesi, görülen kodların bildirimi, ürünlerin `LimitText.pageItems` üzerinden hazırlanması)
- `NkUploaderApp$2` (aktarım hatası penceresi)
- `NkUploaderApp.start` sonunda `SoldCheck.install`, `updateControlStates` sonunda `SoldCheck.update` (1.4.13)
- `NkUploaderApp` ad/ekran metinleri (`start`, `handleConnectAction`) ve `loadSavedCredentials` varsayılan değerleri; `NkUploaderApp` sabit havuzu sıfırdan kurulur (1.5.0)
- `NkUploaderApp$1` bağlantı durumu ve giriş günlüğü metinleri ("Kaynak"); sabit havuzu sıfırdan kurulur (1.5.0)
- `NkUploaderApp.start` sonunda (`SoldCheck.install`'dan sonra) `SidePanels.install(this, stage)` (1.5.0, yan panel düzeni)
- `UploadHelper` (sunucu `success=false` yanıtında ham hata kodu yerine sunucu mesajı: `LimitText.apiError`, 1.5.0)

Eklenen sınıflar: `LimitText`, `SoldCheck` (ve iç sınıfları), `SidePanels` (ve `SidePanels$FlexRow`), `WmAlign`, `WmLogo`, `WmTile`.

## Sunucu adresi (alan adı değişikliği)

Site adı **Kitapların Efendisi**, alan adı **kitaplarinefendisi.com** oldu. `paket/kitapaktar.cfg` artık `-Dbase.url=https://kitaplarinefendisi.com/api/nkapp` içerir; bu yalnızca güncelleme zip'i `guncelleme-uret.sh` ile **yeniden üretildiğinde** (ve ardından Docker yapısı tam paketi bu zip'ten kurduğunda) etkili olur. `downloads/` içindeki mevcut 1.5.0 güncelleme zip'i hâlâ eski adresi (`https://yenicerikitabevi.com/api/nkapp`) taşır; `paketle.sh` iki adresi de kabul eder, eskisinde yalnızca uyarı yazar. Zip'i yeniden üretmeden önce kitaplarinefendisi.com'un bu siteyi açtığından emin olun.

Eski uygulamalar (kurulu olanlar ve eski zip'ler) çalışmaya devam eder: eski alan adında `/api/`, `/nk/` ve `/paytr_callback.php` hiçbir zaman yeni adrese yönlendirilmez (Site Ayarları'ndaki "Eski adresi yeni adrese yönlendir" açık olsa bile; bkz. `config.php` → `domain_redirect_target`).

## Yeniden üretme

Jar ve güncelleme zip'i 1.4.2 dağıtımından (GitHub `kitapekapp-v1.4.2/kitapekapp-1.4.2-dagitim.zip`, içindeki `kitapekapp-1.4.2/app` klasörü) üretilir. JDK 17 ya da sonrası gerekir.

```bash
bash tools/kitapaktar-yama/guncelleme-uret.sh kitapekapp-1.4.2/app downloads/kitapaktar-1.5.0-guncelleme.zip
```

`guncelleme-uret.sh`, `jar-uret.sh`'ı çağırır. `jar-uret.sh`'ın yaptıkları (elle de yapılabilir: komutlar bu klasörde çalıştırılır; `cls/` 1.4.2 jar'ının açıldığı klasör, `deps/` 1.4.2'nin `app/deps` klasörü):

```bash
javac -encoding UTF-8 -cp deps/byte-buddy-1.14.12.jar -d out Patch.java
java -cp deps/byte-buddy-1.14.12.jar:out Patch cls
javac -encoding UTF-8 --release 17 -cp "cls:deps/*" -d cls com/netarti/nkapp/ui/LimitText.java com/netarti/nkapp/ui/SoldCheck.java com/netarti/nkapp/ui/SidePanels.java com/netarti/nkapp/utility/WmAlign.java com/netarti/nkapp/utility/WmLogo.java com/netarti/nkapp/utility/WmTile.java
```

- `cls/application.properties`: `app.version=1.5.0`, `app.name=kitapaktar`.
- `cls/logback.xml`: `kitApp/logs` → `kitapaktar/logs`, `kitapp.log` / `kitapp-%d…` → `kitapaktar.log` / `kitapaktar-%d…`.
- Jar, 1.4.2'nin kendi `META-INF/MANIFEST.MF` dosyasıyla paketlenir: `jar cfm kitapaktar.jar MANIFEST.MF -C <cls, MANIFEST.MF çıkarılmış> .`

Doğrulama: `NkUploaderApp`, `NkUploaderApp$1`, `UploadHelper`, `LimitText` ve `SoldCheck` dışındaki bütün sınıflar 1.4.13 jar'ıyla bayt bayt aynıdır (eklenen `SidePanels` hariç); `NkUploaderApp`'te yalnızca ad/ekran metinleri (`Patch.TEXTS`), üç varsayılan değer ve `start` sonundaki `SidePanels.install` çağrısı, `NkUploaderApp$1`'de yalnızca iki birleştirme tarifi (BootstrapMethods) değişir, `javap -c` kodu aynı (sabit havuzu yeniden kurulduğu için `ldc`/`ldc_w` biçimleri de değişir); `UploadHelper`'da yalnızca bir çağrı (`ApiResponse.error()` → `LimitText.apiError`); `LimitText`/`SoldCheck`'te yalnızca "Kaynak" günlük metinleri ve `LimitText.apiError`. `Patch`, `UploadHelper` çağrısını bulamazsa da durur. `Patch`, `TEXTS`'teki metinlerden biri taban jar'da bulunamazsa durur. Jar'lar `PATH`'teki JDK ile derlenir (1.5.0 güncelleme zip'i JDK 21 `javac --release 17`; başka JDK sürümü eklenen sınıflarda bayt farkı yapabilir, davranış aynı).

Güncelleme zip'i (`downloads/kitapaktar-<sürüm>-guncelleme.zip`): `app/kitapaktar.jar`, `app/kitapaktar.cfg`, `OKU-KURULUM.txt`, `kitapaktar-chromium.bat` (son üçü `paket/` klasöründen). Bu zip hem sunucudaki filigran temizleyicisinin (Dockerfile ilk aşama, `app/kitapaktar.jar` → `cleaner.jar`) hem de tam paketin kaynağıdır. Sürüm değişince `jar-uret.sh` içindeki `SURUM`, `paket/kitapaktar.cfg` ve `paket/OKU-KURULUM.txt` birlikte güncellenir; eski güncelleme zip'i silinir (Dockerfile ve Satıcı Paneli en yeni sürümü `sort -V` / `version_compare` ile kendisi bulur).

## Paket düzeni ve küçültme

`paketle.sh <1.4.2 dağıtım zip'i> <güncelleme zip'i> <çıktı klasörü>` → `kitapaktar-guncel.zip` + `kitapaktar-guncel.txt`. Dockerfile'ın `app-bundle` aşaması bunu GitHub'dan indirilen 1.4.2 zip'iyle çalıştırır; yerelde de aynı komut çalışır (bash, unzip, zip). Başarısız olursa yapı durmaz, paket üretilmez ve Satıcı Paneli eski "1.4.2 + güncelleme dosyası" düzenine döner.

```
kitapaktar-1.5.0/
  kitapaktar.exe            1.4.2'deki kitapekapp.exe (jpackage başlatıcısı; app\<exe adı>.cfg dosyasını okur)
  kitapaktar-chromium.bat   Chrome'u olmayanlar için: APP_BROWSER=playwright (Chromium'u ilk kullanımda indirir)
  OKU-KURULUM.txt
  app/kitapaktar.cfg        19 classpath girdisi (jar + 18 deps), -Dapp.name=kitapaktar, -Dapp.version=1.5.0
  app/kitapaktar.jar
  app/deps/                 18 jar; driver-bundle yalnızca driver/win32_x64, jna yalnızca win32-x86-64
  runtime/                  1.4.2'nin Java 17 + JavaFX çalışma ortamı (lib/modules aynen), aşağıdakiler çıkarılmış
```

Ölçülen boyut (1.5.0): zip 105 676 568 bayt (Windows'ta ~101 MB), açılmış ~125 MB, 403 dosya. 1.4.2: 369 MB zip, 440 MB açılmış.

Yöntem "güvenli küçültme": Java çalışma ortamı jlink ile yeniden kurulmaz; yalnızca `paketle.sh`'taki açık listelerde adı geçen dosyalar silinir. Listedeki bir dosya tabanda yoksa betik durur. Silmeden sonra kök/`app` içeriği, `runtime/bin`'deki exe'ler (yalnızca java.exe, javaw.exe), beklenen dosyalar (jvm.dll, jli.dll, JavaFX glass/prism DLL'leri, lib/modules, tzmappings, conf, …) ve cfg tutarlılığı (her classpath girdisi pakette, her deps jar'ı classpath'te, jar ile cfg sürümü aynı) denetlenir.

Silinenler ve kanıtı:

| Grup | Kanıt |
|---|---|
| `kit-app.exe`, 4 `.bat`, `app/kit-app.cfg`, `app/kitapekapp.cfg`, `app/.jpackage.xml`, 1.4.2 jar'ı | kit-app.exe kitapekapp.exe'nin bayt bayt aynısı; jar'daki `app.browser=chrome` varsayılan ve Chrome yolu kendiliğinden aranıyor; exe'de `.jpackage.xml` dizesi yok (cfg exe adıyla bulunur) |
| deps: junit*, mockito*, assertj, mockwebserver*, hamcrest, opentest4j, apiguardian, objenesis, byte-buddy* | Kalan 18 jar + uygulama jar'ının sabit havuzlarında bu jar'lardaki sınıflara tek başvuru playwright'ın JUnit eklentisi (`com.microsoft.playwright.junit`, `impl.junit`) ve doğrulama sınıfları (`assertions`, `AssertionsBase`); uygulama bunları kullanmıyor (yalnızca Playwright, Browser, BrowserContext, BrowserType, Page, Locator, Response, Cookie) |
| deps: annotations-13.0, error_prone_annotations | Yalnızca derleme zamanı açıklamaları; hiçbir sınıf başvurmuyor |
| deps: okhttp-5.3.2.jar, okio-3.16.4.jar | Sınıf içermiyor (yalnızca Kotlin metadata); sınıflar `-jvm` jar'larında |
| deps: javafx-*-17.0.9(-win).jar (12) | Son eksizler sınıfsız; -win jar'ları runtime'daki JavaFX modülleri (17.0.17) tarafından gölgeleniyor, DLL'ler `runtime/bin/javafx`'ten yükleniyor |
| runtime/bin/javafx: jfxwebkit, jfxmedia, fxplugins, gstreamer-lite, glib-lite | Uygulama `javafx.scene.web` / `javafx.scene.media` kullanmıyor |
| runtime/bin: 34 JDK aracı (javac, jar, jlink, jpackage, keytool, …) | Uygulama çalıştırmıyor; java.exe (playwright modunda Chromium kurulumu alt süreci) ve javaw.exe kalıyor |
| runtime/lib: ct.sym, jvm.lib, jawt.lib | ct.sym yalnızca `javac --release` için; .lib dosyaları C bağlama kitaplıkları |
| driver-bundle: linux, linux-arm64, mac, mac-arm64 | `DriverJar.platformDir()` Windows'ta her zaman `win32_x64`; `DriverJar.class` ve sınıf sayısı korunur |
| jna: Windows 64 bit dışındaki 25 `jnidispatch` | jna KESİN gerekli (`SystemSleepGuard`); yalnızca `com/sun/jna/win32-x86-64/jnidispatch.dll` kalır |

Kalanlar (şüpheli olan kalır): bütün diğer DLL'ler (api-ms-win-*, javaaccessbridge, windowsaccessbridge-64, jdwp vb.), `lib/modules` (78 modül), conf/, lib/security, tzmappings, jvm.cfg, javafx.properties, jrt-fs.jar, javafx-swt.jar, legal/.

Sitede zaten olan kitapların fotoğrafları aktarımda yeniden çekilmez. Yeni temizliğin onlara da uygulanması için panelde **Disk Kullanımı → Görselleri yenile** düğmesine basılır; sonraki aktarımda fotoğraflar bir kez yeniden çekilir.
