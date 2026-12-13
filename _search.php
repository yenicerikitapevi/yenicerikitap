<?php
/**
 * Vitrin araması (category.php?q=...): Türkçe harf ve aksan duyarsız, kelime kelime.
 *
 * SQLite'ın LIKE'ı yalnızca ASCII harflerde büyük/küçük harf duyarsızdır: "ismet özel" araması "İsmet Özel"i bulmuyordu.
 * Burada hem aranan metin hem kayıt aynı kurala sokulur (İ/I/ı → i, Ö/ö → o, Ş → s ...; küçük harf; harf/rakam dışı
 * karakterler boşluk) ve aranan her kelime kitap adı + yazar + yayınevi + ISBN'in birinde geçmelidir.
 * MySQL'de kelimeler sadeleştirilmeden (küçük harfle) LIKE ile aranır; büyük/küçük harf duyarsızlığı harmanlamadan gelir.
 */
if (!defined('SITE_URL')) exit;

/** Saf: arama karşılaştırma metni (nk_dedupe_norm ile aynı harf kuralı) */
function search_norm($s) {
    // Önce HTML varlıkları çözülür (&Ouml; → Ö), sonra Türkçe/aksanlı harfler sadeleşir
    $s = html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = strtr($s, [
        'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g', 'Ü' => 'u', 'ü' => 'u',
        'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c', 'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'Á' => 'a',
        'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ß' => 'ss',
    ]);
    $s = mb_strtolower($s, 'UTF-8');
    // Harf ve rakamlar (her alfabe: Kiril, Arap harfli Osmanlıca...) kalır; geri kalan boşluk olur
    return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
}

/** Saf: aranan metnin kelimeleri (en çok 8; tekrarlar atılır; başka kelime varken tek harfliler atılır: "Cuma Mektupları I") */
function search_tokens($query, $fold = true) {
    $n = $fold ? search_norm($query) : trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(html_entity_decode((string)$query, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8')));
    if ($n === '') return [];
    $t = array_values(array_unique(explode(' ', $n)));
    $long = array_values(array_filter($t, function ($w) { return mb_strlen($w, 'UTF-8') >= 2; }));
    return array_slice($long ?: $t, 0, 8);
}

/**
 * WHERE parçası (b = books, a = authors, p = publishers takma adlarıyla). $type: all | book | author | publisher.
 * Kelime yoksa '' döner. Parametreler $params'a eklenir.
 */
function search_where($query, $type, array &$params) {
    global $pdo;
    if (trim((string)$query) === '') return '';
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    // MySQL'de harmanlama ı/i, ö/o farkını gözetebilir: kelimeler sadeleştirilmeden (yalnızca küçük harf) aranır
    $tokens = search_tokens($query, $sqlite);
    if (!$tokens) return '0'; // yalnızca noktalama vb.: hiçbir kitap (bütün katalog değil)
    $cols = [
        'book' => ["b.title"],
        'author' => ["a.name"],
        'publisher' => ["p.name"],
    ][$type] ?? ["b.title", "a.name", "p.name", "REPLACE(b.isbn, '-', '')"];
    if ($sqlite) {
        static $registered = null;
        if ($registered !== $pdo) {
            $pdo->sqliteCreateFunction('search_norm', 'search_norm', 1, PDO::SQLITE_DETERMINISTIC);
            $registered = $pdo;
        }
        // Tek çağrı: alanlar birleştirilip bir kez sadeleştirilir; her kelime içinde geçmeli
        $hay = "search_norm(" . implode(" || ' ' || ", array_map(function ($c) { return "IFNULL({$c}, '')"; }, $cols)) . ")";
        $parts = [];
        foreach ($tokens as $t) {
            $parts[] = "{$hay} LIKE ?";
            $params[] = '%' . $t . '%';
        }
        return '(' . implode(' AND ', $parts) . ')';
    }
    $parts = [];
    foreach ($tokens as $t) {
        $or = [];
        foreach ($cols as $c) { $or[] = "{$c} LIKE ?"; $params[] = '%' . $t . '%'; }
        $parts[] = '(' . implode(' OR ', $or) . ')';
    }
    return '(' . implode(' AND ', $parts) . ')';
}
