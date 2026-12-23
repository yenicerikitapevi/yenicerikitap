<?php
/** Türkiye'nin 81 ili (ödeme sayfasındaki il seçimi; kargo etiketinde il/ilçe eksik kalmasın) */
function tr_provinces(): array {
    return ['Adana', 'Adıyaman', 'Afyonkarahisar', 'Ağrı', 'Aksaray', 'Amasya', 'Ankara', 'Antalya', 'Ardahan', 'Artvin', 'Aydın',
        'Balıkesir', 'Bartın', 'Batman', 'Bayburt', 'Bilecik', 'Bingöl', 'Bitlis', 'Bolu', 'Burdur', 'Bursa', 'Çanakkale', 'Çankırı',
        'Çorum', 'Denizli', 'Diyarbakır', 'Düzce', 'Edirne', 'Elazığ', 'Erzincan', 'Erzurum', 'Eskişehir', 'Gaziantep', 'Giresun',
        'Gümüşhane', 'Hakkari', 'Hatay', 'Iğdır', 'Isparta', 'İstanbul', 'İzmir', 'Kahramanmaraş', 'Karabük', 'Karaman', 'Kars',
        'Kastamonu', 'Kayseri', 'Kırıkkale', 'Kırklareli', 'Kırşehir', 'Kilis', 'Kocaeli', 'Konya', 'Kütahya', 'Malatya', 'Manisa',
        'Mardin', 'Mersin', 'Muğla', 'Muş', 'Nevşehir', 'Niğde', 'Ordu', 'Osmaniye', 'Rize', 'Sakarya', 'Samsun', 'Şanlıurfa', 'Siirt',
        'Sinop', 'Şırnak', 'Sivas', 'Tekirdağ', 'Tokat', 'Trabzon', 'Tunceli', 'Uşak', 'Van', 'Yalova', 'Yozgat', 'Zonguldak'];
}

/** Açık adres + ilçe + il → siparişe yazılan teslimat adresi (son satır "İlçe / İl") */
function tr_compose_address(string $address, string $district, string $city): string {
    return trim($address) . "\n" . trim($district) . ' / ' . trim($city);
}

/** tr_compose_address ile yazılmış adresi geri ayırır: [açık adres, ilçe, il]; ayrılamazsa [adres, '', ''] */
function tr_split_address(string $full): array {
    $full = trim($full);
    if (preg_match('~^(.*)\n([^\n/]+) / ([^\n/]+)$~su', $full, $m) && in_array(trim($m[3]), tr_provinces(), true)) {
        return [trim($m[1]), trim($m[2]), trim($m[3])];
    }
    return [$full, '', ''];
}
