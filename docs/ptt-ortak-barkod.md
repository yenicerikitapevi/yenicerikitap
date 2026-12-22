# Kitapların Efendisi PTT pazaryeri hazırlığı

Kitapların Efendisi pazaryerinin kendi alt dükkânları, dış pazaryerlerinin satıcıları değildir. Yönetimdeki eski dış pazaryeri formu yerine bekleyen yerel sipariş paketleri gösterilir. Bir siparişin iki alt dükkânı iki ayrı pakettir; veri order_id ve store_id ile eşleştirilir. Ödeme bekleyen, iptal veya tamamlanmış siparişler ve kargolanmış alt dükkân paketleri listelenmez. Merkez stok (alt dükkân kaydı olmayan ürün) mevcut operasyon akışında kalır. Bu sayfa yöneticiler içindir ve salt okunurdur.

PTT'nin 21 Aralık iletisi yalnızca dış pazaryerlerinin tanımlarını gönderdi. Önceki test, dış pazaryeri örnek çağrısını doğruladı; bu sitenin alt dükkânlarının yetkisini doğrulamadı. Doğru müşterilik ve gönderici modeli, kullanılacak servis/alanlar, barkod tahsisi ve durum dönüşü teyit edilmeden üretim ağına çağrı yapılmaz. Önceki yardımcı kod bu ekrana bağlı değildir. Canlı gönderim devre dışı kalmalıdır.
