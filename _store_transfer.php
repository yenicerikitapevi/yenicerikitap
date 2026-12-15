<?php
/**
 * Kitapların Efendisi'nin kendi kitaplarını (store_id NULL) bir alt dükkâna taşıma ve geri alma.
 *
 * - Yalnızca onaylı ve aktif dükkâna taşınır; varsayılan olarak yalnızca satıştaki (is_active = 1) kitaplar.
 * - Kondisyonu boş kitaplar bugüne kadar "yeni" sayılıyordu (ana mağaza): dükkânda ikinci el görünmesinler diye 'Yeni' yazılır.
 * - Bu kitaplara gelmiş, henüz yanıtlanmamış sorular da dükkâna geçer (satıcı panelinde yanıtlayabilsin).
 * - Dükkân "ana dükkân" (home_store_id) yapılır: ana sayfa, vitrinler ve "ana mağaza" kampanyaları bu kitapları kapsamaya devam eder.
 * - Her taşıma book_transfers tablosuna yazılır; son taşıma geri alınabilir.
 * Geçmiş siparişler etkilenmez: sipariş kalemindeki dükkân (order_items.store_id) sipariş anında yazılmıştır.
 */

(function () {
    global $pdo;
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $pdo->exec($sqlite
        ? "CREATE TABLE IF NOT EXISTS book_transfers (id INTEGER PRIMARY KEY AUTOINCREMENT, batch TEXT NOT NULL, book_id INTEGER NOT NULL, to_store_id INTEGER NOT NULL,
            old_condition TEXT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, undone_at DATETIME NULL)"
        : "CREATE TABLE IF NOT EXISTS book_transfers (id INT AUTO_INCREMENT PRIMARY KEY, batch VARCHAR(40) NOT NULL, book_id INT NOT NULL, to_store_id INT NOT NULL,
            old_condition VARCHAR(120) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, undone_at TIMESTAMP NULL, INDEX (batch, book_id), INDEX (book_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    if ($sqlite) {
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_book_transfers_batch ON book_transfers (batch, book_id)");
    }
})();

/** Ana dükkân: Kitapların Efendisi'nin kitaplarının taşındığı dükkân (0 = yok) */
function home_store_id(): int {
    return max(0, (int)setting('home_store_id', '0'));
}

/** Ana dükkân açıksa kimliği, değilse 0 (vitrin, kampanya ve kategori gruplaması house_books_sql ile aynı kuralı kullansın) */
function home_store_active_id(): int {
    static $cache = [];
    $hs = home_store_id();
    if ($hs <= 0) return 0;
    if (!isset($cache[$hs])) $cache[$hs] = (int)(db_fetch("SELECT is_active FROM stores WHERE id = ?", [$hs])['is_active'] ?? 0) === 1 ? $hs : 0;
    return $cache[$hs];
}

/** Bu dükkân kimliğindeki kitap müşteriye ana mağaza kitabı gibi mi gösterilir? (kendi kitabı ya da açık ana dükkân) */
function is_house_book_store($store_id): bool {
    return empty($store_id) || (home_store_active_id() > 0 && (int)$store_id === home_store_active_id());
}

/**
 * Yönetici bu kitabın fiyat/stoğunu kendi kitabı gibi yönetebilir mi? Kendi kitabı ya da buradan taşınıp hâlâ o dükkânda duran kitap.
 * Dükkânın kendi eklediği (sahaf) kitapları kilitli kalır: karar dükkâna göre değil kitaba göre verilir.
 */
function is_admin_managed_book($book_id, $store_id): bool {
    if (empty($store_id)) return true;
    return (bool)db_fetch("SELECT 1 AS x FROM book_transfers WHERE book_id = ? AND to_store_id = ? AND undone_at IS NULL LIMIT 1", [(int)$book_id, (int)$store_id]);
}

/** SQL: kitap ana mağazanın mı (kendi kitabı ya da aktif ana dükkânın kitabı)? $alias: books tablosunun takma adı */
function house_books_sql(string $alias = 'b'): string {
    $hs = home_store_id();
    if ($hs <= 0) return "{$alias}.store_id IS NULL";
    return "({$alias}.store_id IS NULL OR {$alias}.store_id IN (SELECT hs.id FROM stores hs WHERE hs.id = {$hs} AND hs.is_active = 1))";
}

/** Ayar yaz (yoksa ekle) ve önbelleği tazele */
function store_transfer_set_setting(string $key, string $val): void {
    if (db_fetch("SELECT id FROM settings WHERE setting_key = ?", [$key])) {
        db_query("UPDATE settings SET setting_value = ? WHERE setting_key = ?", [$val, $key]);
    } else {
        db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, $val]);
    }
    get_settings(true);
}

/** Taşıma öncesi sayılar (önizleme) */
function store_transfer_preview(bool $include_inactive = false): array {
    $act = $include_inactive ? '' : ' AND b.is_active = 1';
    $r = db_fetch("SELECT COUNT(*) AS n, SUM(CASE WHEN b.condition_text IS NULL OR TRIM(b.condition_text) = '' THEN 1 ELSE 0 END) AS no_cond
                   FROM books b WHERE b.store_id IS NULL{$act}") ?: [];
    $all = db_fetch("SELECT COUNT(*) AS n, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active FROM books WHERE store_id IS NULL") ?: [];
    $q = db_fetch("SELECT COUNT(*) AS n FROM book_questions q JOIN books b ON b.id = q.book_id
                   WHERE q.store_id IS NULL AND q.reply IS NULL AND b.store_id IS NULL{$act}") ?: [];
    // Bu kitapları içeren açık Kitapların Efendisi siparişleri: satıcısı sipariş anında yazıldığı için yönetimde kalır
    $oo = db_fetch("SELECT COUNT(DISTINCT o.id) AS n FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN books b ON b.id = oi.book_id
                    WHERE oi.store_id IS NULL AND b.store_id IS NULL{$act} AND o.status IN ('Ödeme Bekliyor', 'Hazırlanıyor')") ?: [];
    return [
        'open_orders' => (int)($oo['n'] ?? 0),
        'books'      => (int)($r['n'] ?? 0),
        'no_cond'    => (int)($r['no_cond'] ?? 0),
        'all'        => (int)($all['n'] ?? 0),
        'active'     => (int)($all['active'] ?? 0),
        'questions'  => (int)($q['n'] ?? 0),
    ];
}

/**
 * Kitapların Efendisi'nin kitaplarını dükkâna taşır. Hata olursa hiçbir şey değişmez (istisna fırlatır).
 * @return array ['batch' => string, 'books' => int, 'questions' => int, 'cond_set' => int]
 */
function store_transfer_house_books(int $store_id, bool $include_inactive = false): array {
    global $pdo;
    $store = db_fetch("SELECT id, name, is_active, approval_status FROM stores WHERE id = ?", [$store_id]);
    if (!$store) throw new RuntimeException('Dükkân bulunamadı.');
    if ((int)$store['is_active'] !== 1 || ($store['approval_status'] ?? 'approved') !== 'approved') {
        throw new RuntimeException('Önce başvuruyu onaylayın: kitaplar yalnızca onaylı ve aktif dükkâna taşınabilir (aksi hâlde sitede görünmezler).');
    }
    // Ana dükkân tektir: kitapları başka bir dükkânda duruyorken ikinci bir dükkâna taşınırsa ilkinin kitapları ana sayfadan düşerdi
    $hs = home_store_id();
    if ($hs > 0 && $hs !== $store_id && store_transfer_store_has_moved_books($hs)) {
        $hs_name = (string)(db_fetch("SELECT name FROM stores WHERE id = ?", [$hs])['name'] ?? ('#' . $hs));
        throw new RuntimeException("Kitaplar daha önce \"{$hs_name}\" dükkânına taşındı. Başka bir dükkâna taşımak için önce o taşımayı geri alın.");
    }
    $act = $include_inactive ? '' : ' AND is_active = 1';
    $batch = date('YmdHis') . '-' . bin2hex(random_bytes(4));
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // Önce kayıt (eski kondisyonla), sonra aynı kümeyi taşı: kümeyi kayıttan seç ki araya giren yeni kitap karışmasın
        db_query("INSERT INTO book_transfers (batch, book_id, to_store_id, old_condition, created_at)
                  SELECT ?, id, ?, condition_text, ? FROM books WHERE store_id IS NULL{$act}", [$batch, $store_id, $now]);
        $ids_sql = "SELECT book_id FROM book_transfers WHERE batch = " . $pdo->quote($batch);
        $cond_set = (int)db_query("UPDATE books SET condition_text = ? WHERE id IN ({$ids_sql}) AND (condition_text IS NULL OR TRIM(condition_text) = '')",
            [BOOK_NEW_CONDITION])->rowCount();
        $books = (int)db_query("UPDATE books SET store_id = ? WHERE id IN ({$ids_sql}) AND store_id IS NULL", [$store_id])->rowCount();
        $questions = (int)db_query("UPDATE book_questions SET store_id = ? WHERE store_id IS NULL AND reply IS NULL AND book_id IN ({$ids_sql})", [$store_id])->rowCount();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($books > 0) store_transfer_set_setting('home_store_id', (string)$store_id);
    return ['batch' => $batch, 'books' => $books, 'questions' => $questions, 'cond_set' => $cond_set];
}

/** Dükkânda, geri alınmamış bir taşımayla gelmiş ve hâlâ orada duran kitap var mı? */
function store_transfer_store_has_moved_books(int $store_id): bool {
    return (bool)db_fetch("SELECT 1 AS x FROM book_transfers t JOIN books b ON b.id = t.book_id AND b.store_id = t.to_store_id
                           WHERE t.to_store_id = ? AND t.undone_at IS NULL LIMIT 1", [$store_id]);
}

/** En son (geri alınmamış) taşıma: ['batch', 'store_id', 'store_name', 'books', 'created_at'] ya da null. Geri alındıkça bir öncekine iner. */
function store_transfer_last(): ?array {
    $last = db_fetch("SELECT batch FROM book_transfers WHERE undone_at IS NULL ORDER BY id DESC LIMIT 1");
    if (!$last) return null;
    $batch = (string)$last['batch'];
    $r = db_fetch("SELECT t.to_store_id, MIN(t.created_at) AS created_at, COUNT(*) AS n, s.name
                   FROM book_transfers t LEFT JOIN stores s ON s.id = t.to_store_id
                   WHERE t.batch = ? AND t.undone_at IS NULL GROUP BY t.to_store_id, s.name", [$batch]);
    if (!$r) return null;
    return ['batch' => $batch, 'store_id' => (int)$r['to_store_id'], 'store_name' => (string)$r['name'], 'books' => (int)$r['n'], 'created_at' => $r['created_at']];
}

/**
 * Son taşımayı geri alır: hâlâ o dükkânda duran kitaplar Kitapların Efendisi'ne döner, 'Yeni' yazılan kondisyon eski hâline gelir,
 * taşınan yanıtsız sorular geri döner. Bu arada sahafın sildiği/başka yere aldığı kitaplara dokunulmaz.
 */
function store_transfer_undo(string $batch): array {
    global $pdo;
    $rows = db_fetch_all("SELECT book_id, to_store_id, old_condition FROM book_transfers WHERE batch = ? AND undone_at IS NULL", [$batch]);
    if (!$rows) throw new RuntimeException('Geri alınacak taşıma bulunamadı.');
    $store_id = (int)$rows[0]['to_store_id'];
    $qb = $pdo->quote($batch);
    $pdo->beginTransaction();
    try {
        // Kondisyon yalnızca taşırken 'Yeni' yazdıklarımızda ve hâlâ 'Yeni' ise eski hâline (boş) döner
        db_query("UPDATE books SET condition_text = NULL WHERE store_id = ? AND condition_text = ? AND id IN
                  (SELECT book_id FROM book_transfers WHERE batch = {$qb} AND (old_condition IS NULL OR TRIM(old_condition) = ''))",
            [$store_id, BOOK_NEW_CONDITION]);
        $books = (int)db_query("UPDATE books SET store_id = NULL WHERE store_id = ? AND id IN (SELECT book_id FROM book_transfers WHERE batch = {$qb})", [$store_id])->rowCount();
        db_query("UPDATE book_questions SET store_id = NULL WHERE store_id = ? AND reply IS NULL AND book_id IN (SELECT book_id FROM book_transfers WHERE batch = {$qb})", [$store_id]);
        db_query("UPDATE book_transfers SET undone_at = ? WHERE batch = ?", [date('Y-m-d H:i:s'), $batch]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // Ana dükkân, ancak oraya taşınmış başka (geri alınmamış) kitap kalmadıysa kaldırılır
    if (home_store_id() === $store_id && !store_transfer_store_has_moved_books($store_id)) store_transfer_set_setting('home_store_id', '0');
    return ['books' => $books, 'store_id' => $store_id];
}
