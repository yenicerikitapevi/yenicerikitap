<?php
/**
 * YER İMİ AKTARIM ANAHTARLARI (nk_tokens)
 *  - Sahafın NadirKitap sayfasında çalışan yer imi, sunucumuza bu anahtarla (Authorization: Bearer ynk_...) bağlanır.
 *  - Anahtarın kendisi saklanmaz; yalnızca SHA-256 özeti (hex) tutulur. Anahtar yalnızca oluşturulduğu anda bir kez görülür.
 *  - Geçerlilik NK_TOKEN_TTL_DAYS gün; mağaza başına en çok NK_TOKEN_MAX_ACTIVE etkin anahtar (fazlası en eskiyi iptal eder).
 */
if (!defined('SITE_URL')) exit;

define('NK_TOKEN_TTL_DAYS', 180);
define('NK_TOKEN_MAX_ACTIVE', 5);

if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS nk_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, store_id INTEGER NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
        label TEXT, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, last_used_at DATETIME NULL, revoked_at DATETIME NULL);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS ix_nk_tokens_store ON nk_tokens (store_id)");
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS nk_tokens (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, token_hash CHAR(64) NOT NULL,
        label VARCHAR(120) NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, last_used_at DATETIME NULL, revoked_at DATETIME NULL,
        UNIQUE KEY ux_nk_tokens_hash (token_hash), INDEX (store_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
}

/** Tüm zamanlar PHP tarafında aynı biçimde üretilir (karşılaştırmalar metin olarak doğru çalışır) */
function nk_token_now(int $offset = 0): string {
    return date('Y-m-d H:i:s', time() + $offset);
}

function nk_token_hash(string $token): string {
    return hash('sha256', $token);
}

/**
 * Yeni anahtar oluşturur ve AÇIK hâlini döndürür (yalnızca bu anda görülebilir).
 * Mağazanın etkin anahtarı sınırı aşarsa en eski etkin anahtarlar iptal edilir.
 */
function nk_token_create(int $store_id, string $label = ''): string {
    $token = 'ynk_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = nk_token_now();
    $label = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label) ?? ''), 0, 120, 'UTF-8');
    db_query(
        "INSERT INTO nk_tokens (store_id, token_hash, label, created_at, expires_at) VALUES (?, ?, ?, ?, ?)",
        [$store_id, nk_token_hash($token), $label !== '' ? $label : null, $now, nk_token_now(NK_TOKEN_TTL_DAYS * 86400)]
    );
    $active = db_fetch_all(
        "SELECT id FROM nk_tokens WHERE store_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY created_at DESC, id DESC",
        [$store_id, $now]
    );
    foreach (array_slice($active, NK_TOKEN_MAX_ACTIVE) as $old) {
        db_query("UPDATE nk_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL", [$now, $old['id']]);
    }
    return $token;
}

/**
 * Anahtarı doğrular; geçerliyse mağaza satırını (stores) döndürür, değilse null.
 * İptal edilmiş / süresi dolmuş anahtar, pasif ya da onaylanmamış mağaza reddedilir.
 */
function nk_token_verify(string $token): ?array {
    $token = trim($token);
    if (!preg_match('/^ynk_[A-Za-z0-9_-]{43}$/', $token)) {
        return null;
    }
    $hash = nk_token_hash($token);
    $row = db_fetch("SELECT * FROM nk_tokens WHERE token_hash = ?", [$hash]);
    if (!$row || !hash_equals((string)$row['token_hash'], $hash)) {
        return null;
    }
    $now = nk_token_now();
    if ($row['revoked_at'] !== null || (string)$row['expires_at'] <= $now) {
        return null;
    }
    $store = db_fetch("SELECT * FROM stores WHERE id = ?", [(int)$row['store_id']]);
    if (!$store || (int)$store['is_active'] !== 1 || ($store['approval_status'] ?? 'approved') !== 'approved') {
        return null;
    }
    // Son kullanım zamanı en çok dakikada bir yazılır
    if ($row['last_used_at'] === null || (string)$row['last_used_at'] <= nk_token_now(-60)) {
        db_query("UPDATE nk_tokens SET last_used_at = ? WHERE id = ?", [$now, $row['id']]);
    }
    return $store;
}

/** Mağazanın anahtarları (özet olmadan), en yeni önce; 'active' alanı etkin olup olmadığını söyler */
function nk_token_list(int $store_id): array {
    $now = nk_token_now();
    $rows = db_fetch_all(
        "SELECT id, label, created_at, expires_at, last_used_at, revoked_at FROM nk_tokens WHERE store_id = ? ORDER BY created_at DESC, id DESC",
        [$store_id]
    );
    foreach ($rows as &$r) {
        $r['active'] = $r['revoked_at'] === null && (string)$r['expires_at'] > $now;
    }
    unset($r);
    return $rows;
}

/** Tek anahtarı iptal eder (yalnızca o mağazanınsa); iptal edildiyse true */
function nk_token_revoke(int $store_id, int $id): bool {
    return db_query(
        "UPDATE nk_tokens SET revoked_at = ? WHERE id = ? AND store_id = ? AND revoked_at IS NULL",
        [nk_token_now(), $id, $store_id]
    )->rowCount() > 0;
}

/** Mağazanın tüm etkin anahtarlarını iptal eder; iptal edilen sayısını döndürür */
function nk_token_revoke_all(int $store_id): int {
    return db_query(
        "UPDATE nk_tokens SET revoked_at = ? WHERE store_id = ? AND revoked_at IS NULL",
        [nk_token_now(), $store_id]
    )->rowCount();
}
