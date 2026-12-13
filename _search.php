<?php
/**
 * Vitrin araması (category.php?q=...): Türkçe harf ve aksan duyarsız, kelime kelime.
 *
 * SQLite'ın LIKE'ı yalnızca ASCII harflerde büyük/küçük harf duyarsızdır: "ismet özel" araması "İsmet Özel"i bulmuyordu.
 * Burada hem aranan metin hem kayıt aynı kurala sokulur (İ/I/ı → i, Ö/ö → o, Ş → s ...; küçük harf; harf/rakam dışı
 * karakterler boşluk) ve aranan her kelime kitap adı + yazar + yayınevi + ISBN'in birinde geçmelidir.
 * MySQL'de (utf8mb4 Türkçe/genel harmanlama zaten duyarsız) aynı kelime kuralı LIKE ile uygulanır.
 */
if (!defined('SITE_URL')) exit;

/** Saf: arama karşılaştırma metni (nk_dedupe_norm ile aynı harf kuralı) */
function search_norm($s) {
    $s = strtr((string)$s, [
        'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g', 'Ü' => 'u', 'ü' => 'u',
        'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c', 'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'Á' => 'a',
        'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ß' => 'ss',
    ]);
    $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/** Saf: aranan metnin kelimeleri (en çok 8; tekrarlar atılır) */
function search_tokens($query) {
    $n = search_norm($query);
    if ($n === '') return [];
    return array_slice(array_values(array_unique(explode(' ', $n))), 0, 8);
}

/**
 * WHERE parçası (b = books, a = authors, p = publishers takma adlarıyla). $type: all | book | author | publisher.
 * Kelime yoksa '' döner. Parametreler $params'a eklenir.
 */
function search_where($query, $type, array &$params) {
    global $pdo;
    $tokens = search_tokens($query);
    if (!$tokens) return '';
    $cols = [
        'book' => ["b.title"],
        'author' => ["a.name"],
        'publisher' => ["p.name"],
    ][$type] ?? ["b.title", "a.name", "p.name", "REPLACE(b.isbn, '-', '')"];
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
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
