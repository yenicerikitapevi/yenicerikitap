<?php
/**
 * BLOG 2. AŞAMA: üye yazıları + "Yaz Kazan" puan sistemi - ortak fonksiyonlar
 *
 * HER ŞEY AYARLA KAPALI BAŞLAR (Yönetim → Blog → "Üye Yazıları ve Puanlar"):
 *   blogp_submit_enabled  üye yazı gönderimi          (varsayılan 0)
 *   blogp_points_enabled  puan kazanma                (varsayılan 0)
 *   blogp_pay_enabled     puanla ödeme (checkout)     (varsayılan 0)
 * Kural değerleri de aynı ayar tablosundadır (bp_defaults()).
 *
 * PUAN DEFTERİ (blog_points): yalnızca eklenir, hiçbir satır silinmez / güncellenmez.
 *   kind: earn (+) | clawback (-) | spend (-) | refund (+) | respend (-) | adjust (±, yönetici)
 *   ref_key BENZERSİZDİR (earn:P, clawback:P:n, spend:O, refund:O:n, respend:O:n): aynı olay ikinci kez yazılamaz.
 *     Çift kayıt SQLSTATE 23000 ile anlaşılır (hata metnine bakılmaz). n = o olayın kaçıncı turu olduğu
 *     (sipariş iptal → yeniden açılma → iptal döngüsünde her tur için bir iade / bir yeniden düşme).
 *   available_at: puanın harcanabilir olduğu an (kazanma = yayın + bekleme süresi). Geri alma satırı, geri aldığı
 *     kazanma satırının available_at değerini taşır; böylece bekleyen puan düşülünce harcanabilir bakiye bozulmaz.
 *
 * EŞZAMANLILIK: harcama / iade, sitenin AYNI $pdo bağlantısında ve çağıranın işlemi içinde çalışır.
 *   SQLite: tek yazıcı kilidi; harcama işlemi yazma (kullanıcı kilidi) ile başlar, bakiye kontrolü kilit altındadır.
 *   MySQL: önce users satırı FOR UPDATE, bakiye de FOR UPDATE (güncel okuma) ile okunur.
 *   Ayrıca benzersiz ref_key, bir sipariş için en fazla bir harcama ve (tur başına) bir iade garantisi verir.
 */
if (!defined('SITE_URL')) exit;

class BlogPointsException extends RuntimeException {}

/* ------------------------------------------------------------------ */
/* Ayarlar                                                             */
/* ------------------------------------------------------------------ */
function bp_defaults() {
    return [
        'blogp_submit_enabled'   => '0',
        'blogp_points_enabled'   => '0',
        'blogp_pay_enabled'      => '0',
        'blogp_words_per_unit'   => '100',   // her 100 kelime
        'blogp_points_per_unit'  => '50',    // = 50 puan
        'blogp_max_per_post'     => '1000',  // yazı başına en fazla puan
        'blogp_points_per_tl'    => '100',   // 100 puan = 1 TL
        'blogp_min_words'        => '300',   // gönderim için en az kelime
        'blogp_min_spend'        => '500',   // ödemede en az puan
        'blogp_max_order_pct'    => '50',    // ara toplamın en çok %50'si
        'blogp_hold_days'        => '14',    // kazanılan puan kaç gün sonra harcanır
        'blogp_max_posts_month'  => '4',     // üye başına aylık yazı
        'blogp_max_points_month' => '2000',  // üye başına aylık puan
        'blogp_need_paid_order'  => '1',     // puan için ödenmiş sipariş şartı
        'blogp_max_pending'      => '2',     // aynı anda bekleyen yazı
        'blogp_user_hour'        => '3',     // kullanıcı başına saatlik gönderim
        'blogp_ip_hour'          => '6',     // IP başına saatlik gönderim
    ];
}

function bp_cfg($key) {
    $d = bp_defaults();
    return (string)setting($key, $d[$key] ?? '');
}
function bp_int($key) { return (int)bp_cfg($key); }
function bp_submit_on() { return bp_cfg('blogp_submit_enabled') === '1'; }
function bp_points_on() { return bp_cfg('blogp_points_enabled') === '1'; }
function bp_pay_on()    { return bp_cfg('blogp_pay_enabled') === '1'; }
function bp_per_tl()    { return max(1, bp_int('blogp_points_per_tl')); }

function bp_points_for_words($words) {
    $unit = max(1, bp_int('blogp_words_per_unit'));
    return max(0, min(bp_int('blogp_max_per_post'), intdiv((int)$words, $unit) * bp_int('blogp_points_per_unit')));
}
function bp_points_to_tl($points) { return round((int)$points / bp_per_tl(), 2); }
function bp_fmt($n) { return number_format((int)$n, 0, ',', '.'); }

function bp_driver() {
    global $pdo;
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
}

/* ------------------------------------------------------------------ */
/* Şema                                                                */
/* ------------------------------------------------------------------ */
function bp_ensure_schema() {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('blogp_schema_v', '') === '2') return;
    blog_ensure_schema();
    $sqlite = bp_driver() === 'sqlite';

    if ($sqlite) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_points (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, points INTEGER NOT NULL, kind TEXT NOT NULL,
            ref_key TEXT, post_id INTEGER, order_id INTEGER, reason TEXT, created_by TEXT, available_at TEXT NOT NULL, created_at TEXT NOT NULL)");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_blog_points_ref ON blog_points(ref_key)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blog_points_user ON blog_points(user_id, available_at)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_submit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, ip TEXT, created_at TEXT NOT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_blog_submit_log ON blog_submit_log(created_at)");
        $have_p = array_column($pdo->query("PRAGMA table_info(blog_posts)")->fetchAll(), 'name');
        $have_o = array_column($pdo->query("PRAGMA table_info(orders)")->fetchAll(), 'name');
        $add_p = ['review_note' => 'TEXT', 'reviewed_at' => 'TEXT', 'quality_flag' => 'TEXT', 'points_status' => 'TEXT', 'points_awarded' => 'INTEGER DEFAULT 0', 'points_note' => 'TEXT'];
        $add_o = ['points_used' => 'INTEGER DEFAULT 0', 'points_discount' => 'REAL DEFAULT 0'];
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_points (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, points INT NOT NULL, kind VARCHAR(12) NOT NULL,
            ref_key VARCHAR(80) NULL, post_id INT NULL, order_id INT NULL, reason VARCHAR(250) NULL, created_by VARCHAR(30) NULL, available_at DATETIME NOT NULL, created_at DATETIME NOT NULL,
            UNIQUE KEY uq_blog_points_ref (ref_key), KEY idx_blog_points_user (user_id, available_at)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_submit_log (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, ip VARCHAR(64) NULL, created_at DATETIME NOT NULL, KEY idx_blog_submit_log (created_at)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        // 'onay_bekliyor' (13 karakter) eski VARCHAR(12) sütuna sığmaz
        $pdo->exec("ALTER TABLE blog_posts MODIFY status VARCHAR(20) NOT NULL DEFAULT 'taslak'");
        $have_p = array_column($pdo->query("SHOW COLUMNS FROM blog_posts")->fetchAll(), 'Field');
        $have_o = array_column($pdo->query("SHOW COLUMNS FROM orders")->fetchAll(), 'Field');
        $add_p = ['review_note' => 'VARCHAR(500) NULL', 'reviewed_at' => 'DATETIME NULL', 'quality_flag' => 'VARCHAR(300) NULL', 'points_status' => 'VARCHAR(12) NULL', 'points_awarded' => 'INT NOT NULL DEFAULT 0', 'points_note' => 'VARCHAR(300) NULL'];
        $add_o = ['points_used' => 'INT NOT NULL DEFAULT 0', 'points_discount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0'];
    }
    foreach ($add_p as $c => $t) if (!in_array($c, $have_p, true)) $pdo->exec("ALTER TABLE blog_posts ADD COLUMN {$c} {$t}");
    foreach ($add_o as $c => $t) if (!in_array($c, $have_o, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN {$c} {$t}");

    db_query("DELETE FROM settings WHERE setting_key = 'blogp_schema_v'");
    db_query("INSERT INTO settings (setting_key, setting_value) VALUES ('blogp_schema_v', '2')");
}
try {
    bp_ensure_schema();
} catch (Throwable $e) {
    error_log('[Yeniceri] Blog puan şeması: ' . $e->getMessage());
}

/* ------------------------------------------------------------------ */
/* Üye, istemci                                                        */
/* ------------------------------------------------------------------ */
/** Oturumdaki etkin müşteri (users satırı) ya da null. Yalnızca $_SESSION['customer_user'] kullanılır. */
function bp_member() {
    $id = (int)($_SESSION['customer_user']['id'] ?? 0);
    if ($id <= 0) return null;
    $u = db_fetch("SELECT id, name, email FROM users WHERE id = ? AND role = 'customer' AND status = 'active'", [$id]);
    return $u ?: null;
}

function bp_client_ip() {
    return substr((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

function bp_has_paid_order($uid) {
    return (bool)db_fetch("SELECT id FROM orders WHERE user_id = ? AND status IN ('Hazırlanıyor', 'Kargolandı', 'Tamamlandı') LIMIT 1", [(int)$uid]);
}

/** Bu ayın başlangıcı (Istanbul saatine göre), UTC */
function bp_month_start_utc() {
    $d = new DateTime('now', new DateTimeZone(BLOG_TZ));
    $d->modify('first day of this month')->setTime(0, 0, 0);
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/* ------------------------------------------------------------------ */
/* İşlem (transaction) ve kilit                                        */
/* ------------------------------------------------------------------ */
/** Çağıranın işlemi varsa onun içinde, yoksa kendi işleminde çalıştırır (SQLite'ta BEGIN IMMEDIATE: yazma kilidi baştan alınır) */
function bp_tx(callable $fn) {
    global $pdo;
    static $depth = 0; // PDO::inTransaction() ham "BEGIN IMMEDIATE"i görmez; iç içe çağrıları kendimiz sayarız
    $own = $depth === 0 && !$pdo->inTransaction();
    if ($own) {
        if (bp_driver() === 'sqlite') $pdo->exec('BEGIN IMMEDIATE'); else $pdo->beginTransaction();
    }
    $depth++;
    try {
        $r = $fn();
        $depth--;
        if ($own) {
            if (bp_driver() === 'sqlite') $pdo->exec('COMMIT'); else $pdo->commit();
        }
        return $r;
    } catch (Throwable $e) {
        $depth--;
        if ($own) {
            try {
                if (bp_driver() === 'sqlite') { $pdo->exec('ROLLBACK'); } elseif ($pdo->inTransaction()) { $pdo->rollBack(); }
            } catch (Throwable $e2) { /* işlem zaten kapanmış */ }
        }
        throw $e;
    }
}

/** Üyenin puan satırlarını yazmak için kilit: SQLite'ta yazma ile başlar, MySQL'de satır kilidi */
function bp_lock_user($uid) {
    if (bp_driver() === 'sqlite') {
        db_query("UPDATE users SET id = id WHERE id = ?", [(int)$uid]);
    } else {
        db_fetch("SELECT id FROM users WHERE id = ? FOR UPDATE", [(int)$uid]);
    }
}

/* ------------------------------------------------------------------ */
/* Defter                                                              */
/* ------------------------------------------------------------------ */
/**
 * Defter satırı ekler. Aynı ref_key ikinci kez yazılamaz: false döner (SQLSTATE 23000), başka hata fırlatılır.
 */
function bp_insert($uid, $points, $kind, $ref_key, $reason, $post_id = null, $order_id = null, $by = 'sistem', $available_at = null) {
    $now = blog_now();
    try {
        db_query("INSERT INTO blog_points (user_id, points, kind, ref_key, post_id, order_id, reason, created_by, available_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)",
            [(int)$uid, (int)$points, $kind, $ref_key, $post_id, $order_id, mb_substr((string)$reason, 0, 240, 'UTF-8'), mb_substr((string)$by, 0, 30, 'UTF-8'), $available_at ?: $now, $now]);
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();
        if ((string)$state === '23000') return false;
        throw $e;
    }
    return true;
}

/** Bakiye: tümü ve harcanabilir (bekleme süresi dolmuş) */
function bp_balance($uid, $lock = false) {
    $fu = ($lock && bp_driver() !== 'sqlite') ? ' FOR UPDATE' : '';
    $r = db_fetch("SELECT COALESCE(SUM(points), 0) AS total, COALESCE(SUM(CASE WHEN available_at <= ? THEN points ELSE 0 END), 0) AS spendable FROM blog_points WHERE user_id = ?" . $fu, [blog_now(), (int)$uid]);
    return ['total' => (int)$r['total'], 'spendable' => (int)$r['spendable'], 'pending' => (int)$r['total'] - (int)$r['spendable']];
}

function bp_history($uid, $limit = 50) {
    return db_fetch_all("SELECT * FROM blog_points WHERE user_id = ? ORDER BY id DESC LIMIT " . (int)$limit, [(int)$uid]);
}

/** Ne zaman harcanabilir: bekleyen en geç satırın tarihi (yoksa null) */
function bp_next_available($uid) {
    $r = db_fetch("SELECT MIN(available_at) AS a FROM blog_points WHERE user_id = ? AND points > 0 AND available_at > ?", [(int)$uid, blog_now()]);
    return $r['a'] ?? null;
}

/* ------------------------------------------------------------------ */
/* Dolgu / kopya metin kontrolü                                        */
/* ------------------------------------------------------------------ */
function bp_tokens($html) {
    $text = preg_replace('~\[kitap[^\]]*\]~i', ' ', (string)$html) ?? (string)$html;
    $text = preg_replace('~<(br|/p|/h[1-6]|/li|/blockquote)[^>]*>~i', ' ', $text) ?? $text;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    preg_match_all("~[\\p{L}\\p{N}]+~u", tr_lower($text), $m);
    return $m[0];
}

function bp_shingles(array $tok, $n = 5) {
    $set = [];
    for ($i = 0, $c = count($tok) - $n + 1; $i < $c; $i++) {
        $set[crc32(implode(' ', array_slice($tok, $i, $n)))] = true;
    }
    return $set;
}

/**
 * Dolgu metin denetimi. @return array{flag:bool, reasons:string[], metrics:array}
 *  - benzersiz kelime oranı (ilk 400 kelime) çok düşükse
 *  - tekrarlanan 4'lü kelime dizileri çok fazlaysa
 *  - önceki yazılardan birine çok benziyorsa (5'li kelime dizilerinin kesişimi)
 */
function bp_quality($html, $exclude_post_id = 0, $published_before = null) {
    $tok = bp_tokens($html);
    $n = count($tok);
    $reasons = [];
    $metrics = ['words' => $n];
    if ($n >= 50) {
        $win = array_slice($tok, 0, 400);
        $metrics['unique_ratio'] = round(count(array_unique($win)) / count($win), 3);
        if ($metrics['unique_ratio'] < 0.35) $reasons[] = 'Benzersiz kelime oranı çok düşük (%' . round($metrics['unique_ratio'] * 100) . ')';

        $seen = [];
        $rep = 0;
        $grams = 0;
        for ($i = 0; $i + 4 <= $n; $i++) {
            $g = implode(' ', array_slice($tok, $i, 4));
            $grams++;
            if (isset($seen[$g])) $rep++; else $seen[$g] = true;
        }
        $metrics['repeat_ratio'] = $grams ? round($rep / $grams, 3) : 0;
        if ($metrics['repeat_ratio'] > 0.25) $reasons[] = 'Aynı kelime dizileri çok tekrar ediyor (%' . round($metrics['repeat_ratio'] * 100) . ')';

        $mine = bp_shingles($tok);
        if ($mine) {
            $best = 0.0;
            $best_title = '';
            $others = $published_before !== null
                ? db_fetch_all("SELECT id, title, content FROM blog_posts WHERE id <> ? AND status = 'yayinda' AND published_at IS NOT NULL AND published_at < ? ORDER BY id DESC LIMIT 400", [(int)$exclude_post_id, $published_before])
                : db_fetch_all("SELECT id, title, content FROM blog_posts WHERE id <> ? AND status <> 'reddedildi' ORDER BY id DESC LIMIT 400", [(int)$exclude_post_id]);
            foreach ($others as $o) {
                $theirs = bp_shingles(bp_tokens($o['content']));
                if (!$theirs) continue;
                $sim = count(array_intersect_key($mine, $theirs)) / count($mine);
                if ($sim > $best) { $best = $sim; $best_title = $o['title']; }
            }
            $metrics['similarity'] = round($best, 3);
            if ($best >= 0.5) $reasons[] = 'Önceki bir yazıya çok benziyor (%' . round($best * 100) . ': "' . mb_substr($best_title, 0, 60, 'UTF-8') . '")';
        }
    }
    return ['flag' => (bool)$reasons, 'reasons' => $reasons, 'metrics' => $metrics];
}

/* ------------------------------------------------------------------ */
/* Yazı puanı: kazanma / geri alma                                     */
/* ------------------------------------------------------------------ */
function bp_post_live(array $p) {
    return $p['status'] === 'yayinda' && !empty($p['published_at']) && $p['published_at'] <= blog_now();
}

/**
 * Yayında olan üye yazısına puan verir (yalnızca puan sistemi açıksa, published_at <= şimdi, yazı başına bir kez).
 * @return array{status:string, points:int, note:string}  status: verildi | verilmedi (kesin) | bekliyor | kapali | yok
 */
function bp_post_award($post_id) {
    if (!bp_points_on()) return ['status' => 'kapali', 'points' => 0, 'note' => 'Puan sistemi kapalı'];
    return bp_tx(function () use ($post_id) {
        $p = db_fetch("SELECT * FROM blog_posts WHERE id = ?", [(int)$post_id]);
        if (!$p || $p['author_type'] !== 'member' || !(int)$p['author_user_id']) return ['status' => 'yok', 'points' => 0, 'note' => ''];
        $uid = (int)$p['author_user_id'];
        if (!bp_post_live($p)) return ['status' => 'bekliyor', 'points' => 0, 'note' => 'Yazı henüz yayında değil'];
        if (($p['points_status'] ?? '') === 'verildi') return ['status' => 'verildi', 'points' => (int)$p['points_awarded'], 'note' => ''];
        if (($p['points_status'] ?? '') === 'verilmedi') return ['status' => 'verilmedi', 'points' => 0, 'note' => (string)$p['points_note']];
        bp_lock_user($uid);

        // Puan sistemi açılmadan önce yayınlanan yazılar puan almaz
        $start = setting('blogp_points_start', '');
        if ($start !== '' && $p['published_at'] < $start) return bp_award_deny($p, 'Puan sistemi açılmadan önce yayınlandı');

        if (bp_cfg('blogp_need_paid_order') === '1' && !bp_has_paid_order($uid)) {
            return ['status' => 'bekliyor', 'points' => 0, 'note' => 'Puan kazanmak için ödenmiş en az bir siparişiniz olmalı'];
        }
        $words = (int)$p['word_count'];
        if ($words < bp_int('blogp_min_words')) return bp_award_deny($p, 'Yazı en az ' . bp_int('blogp_min_words') . ' kelime olmalı');
        // Puan verirken yalnızca bu yazıdan ÖNCE yayınlanmış yazılarla karşılaştırılır (sonradan gelen kopya özgün yazarı puansız bırakmasın)
        $q = bp_quality($p['content'], (int)$p['id'], $p['published_at']);
        if ($q['flag']) return bp_award_deny($p, 'Dolgu / kopya şüphesi: ' . implode('; ', $q['reasons']));

        $points = bp_points_for_words($words);
        $month = (int)(db_fetch("SELECT COALESCE(SUM(points), 0) AS s FROM blog_points WHERE user_id = ? AND kind IN ('earn','clawback') AND created_at >= ?", [$uid, bp_month_start_utc()])['s'] ?? 0);
        $room = bp_int('blogp_max_points_month') - $month;
        if ($room <= 0) return bp_award_deny($p, 'Aylık puan sınırına ulaşıldı');
        $points = min($points, $room);
        if ($points <= 0) return bp_award_deny($p, 'Puan hesaplanamadı');

        // Daha önce geri alınmış ise yeni tur: tüm kazanmalar geri alınmış olmalı
        $e = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE post_id = ? AND kind = 'earn'", [(int)$p['id']])['c'];
        $c = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE post_id = ? AND kind = 'clawback'", [(int)$p['id']])['c'];
        if ($e > $c) return ['status' => 'verildi', 'points' => 0, 'note' => ''];
        $avail = gmdate('Y-m-d H:i:s', time() + bp_int('blogp_hold_days') * 86400);
        $key = $e === 0 ? 'earn:' . (int)$p['id'] : 'earn:' . (int)$p['id'] . ':' . ($e + 1);
        $ok = bp_insert($uid, $points, 'earn', $key, 'Blog yazısı: ' . $p['title'], (int)$p['id'], null, 'sistem', $avail);
        if (!$ok) return ['status' => 'verildi', 'points' => 0, 'note' => '']; // başka istek önce verdi
        db_query("UPDATE blog_posts SET points_status = 'verildi', points_awarded = ?, points_note = NULL WHERE id = ?", [$points, (int)$p['id']]);
        return ['status' => 'verildi', 'points' => $points, 'note' => '', 'new' => true];
    });
}

function bp_award_deny(array $p, $note) {
    db_query("UPDATE blog_posts SET points_status = 'verilmedi', points_awarded = 0, points_note = ? WHERE id = ?", [mb_substr($note, 0, 290, 'UTF-8'), (int)$p['id']]);
    return ['status' => 'verilmedi', 'points' => 0, 'note' => $note];
}

/** Yazı yayından kalktı / silindi: verilen puan geri alınır (bakiye eksiye düşebilir) */
function bp_post_revoke($post_id) {
    return bp_tx(function () use ($post_id) {
        $p = db_fetch("SELECT id, author_user_id, title, points_status FROM blog_posts WHERE id = ?", [(int)$post_id]);
        if (!$p || !(int)$p['author_user_id']) return 0;
        $uid = (int)$p['author_user_id'];
        bp_lock_user($uid);
        $e = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE post_id = ? AND kind = 'earn'", [(int)$p['id']])['c'];
        $c = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE post_id = ? AND kind = 'clawback'", [(int)$p['id']])['c'];
        $back = 0;
        if ($e > $c) {
            $last = db_fetch("SELECT points, available_at FROM blog_points WHERE post_id = ? AND kind = 'earn' ORDER BY id DESC LIMIT 1", [(int)$p['id']]);
            if (bp_insert($uid, -(int)$last['points'], 'clawback', 'clawback:' . (int)$p['id'] . ':' . $e, 'Yazı yayından kalktı: ' . $p['title'], (int)$p['id'], null, 'sistem', $last['available_at'])) {
                $back = (int)$last['points'];
            }
        }
        // Yeniden yayınlanırsa yeni değerlendirme yapılabilsin (yeni kazanma turu ancak tüm kazanmalar geri alındıysa açılır)
        db_query("UPDATE blog_posts SET points_status = NULL, points_awarded = 0, points_note = NULL WHERE id = ?", [(int)$p['id']]);
        return $back;
    });
}

/** Yazı durumu değişti: yayındaysa puan ver, değilse geri al (yalnızca üye yazıları) */
function bp_sync_post($post_id) {
    $p = db_fetch("SELECT id, author_type, status, published_at FROM blog_posts WHERE id = ?", [(int)$post_id]);
    if (!$p || $p['author_type'] !== 'member') return null;
    if (bp_post_live($p)) return bp_post_award($p['id']);
    if ($p['status'] !== 'yayinda' || $p['published_at'] > blog_now()) bp_post_revoke($p['id']);
    return null;
}

/** Zamanı gelen / yayından kalkan üye yazılarını toparlar (isteğe bağlı üye; ucuz sorgular) */
function bp_sweep($uid = null) {
    try {
        $now = blog_now();
        $w = $uid ? ' AND author_user_id = ' . (int)$uid : '';
        if (bp_points_on()) {
            foreach (db_fetch_all("SELECT id FROM blog_posts WHERE author_type = 'member' AND status = 'yayinda' AND published_at <= ? AND (points_status IS NULL OR points_status = ''){$w} LIMIT 50", [$now]) as $r) {
                bp_post_award($r['id']);
            }
        }
        foreach (db_fetch_all("SELECT id FROM blog_posts WHERE author_type = 'member' AND points_status = 'verildi' AND (status <> 'yayinda' OR published_at > ?){$w} LIMIT 50", [$now]) as $r) {
            bp_post_revoke($r['id']);
        }
    } catch (Throwable $e) {
        error_log('[Yeniceri] Blog puan taraması: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------ */
/* Sipariş: harcama / iade / yeniden düşme                             */
/* ------------------------------------------------------------------ */
/** Bu siparişte kullanılabilecek sınırlar (ara toplam = kampanya/kupon sonrası, kargo hariç) */
function bp_limits($uid, $net) {
    $bal = bp_balance($uid);
    $per = bp_per_tl();
    // En fazla %90: PayTR sepetinde her satıra en az 1 kuruş kalmalı (tam ücretsiz sipariş sepeti bozar)
    $cap_tl = $net * min(90, bp_int('blogp_max_order_pct')) / 100;
    $cap_pts = (int)floor($cap_tl * $per + 1e-9);
    $max = max(0, min($bal['spendable'], $cap_pts));
    $min = bp_int('blogp_min_spend');
    return ['spendable' => $bal['spendable'], 'total' => $bal['total'], 'pending' => $bal['pending'], 'min' => $min, 'max' => $max,
            'usable' => $max >= $min, 'pct' => bp_int('blogp_max_order_pct'), 'per_tl' => $per];
}

/**
 * İstenen puanı doğrular. @return array{points:int, discount:float}
 * @throws BlogPointsException kural dışıysa (mesaj müşteriye gösterilir)
 */
function bp_plan($uid, $requested, $net) {
    $requested = (int)$requested;
    if ($requested <= 0) return ['points' => 0, 'discount' => 0.0];
    $lim = bp_limits($uid, $net);
    if ($requested < $lim['min']) throw new BlogPointsException('Puanla ödemede en az ' . bp_fmt($lim['min']) . ' puan kullanılabilir.');
    if ($requested > $lim['spendable']) throw new BlogPointsException('Harcanabilir puan bakiyeniz (' . bp_fmt($lim['spendable']) . ') yetersiz.');
    if ($requested > $lim['max']) throw new BlogPointsException('Bu siparişte en fazla ' . bp_fmt($lim['max']) . ' puan (ara toplamın %' . $lim['pct'] . '\'i) kullanılabilir.');
    return ['points' => $requested, 'discount' => bp_points_to_tl($requested)];
}

/**
 * Puanı harcar: siparişi kaydeden işlemin İÇİNDE çağrılır. Bakiye kilit altında yeniden kontrol edilir.
 * @throws BlogPointsException
 */
function bp_spend($uid, $points, $order_id, $net, $order_number = '') {
    $points = (int)$points;
    if ($points <= 0) return 0.0;
    return bp_tx(function () use ($uid, $points, $order_id, $net, $order_number) {
        bp_lock_user($uid);
        $bal = bp_balance($uid, true);
        if ($points < bp_int('blogp_min_spend')) throw new BlogPointsException('Puanla ödemede en az ' . bp_fmt(bp_int('blogp_min_spend')) . ' puan kullanılabilir.');
        if ($points > $bal['spendable']) throw new BlogPointsException('Puan bakiyeniz bu arada değişti; harcanabilir bakiye yetersiz. Sayfayı yenileyip tekrar deneyin.');
        if ($points > (int)floor($net * bp_int('blogp_max_order_pct') / 100 * bp_per_tl() + 1e-9)) throw new BlogPointsException('Bu siparişte bu kadar puan kullanılamaz.');
        if (!bp_insert($uid, -$points, 'spend', 'spend:' . (int)$order_id, 'Sipariş ' . $order_number . ' ödemesinde kullanıldı', null, (int)$order_id, 'siparis')) {
            throw new BlogPointsException('Bu sipariş için puan zaten kullanılmış.');
        }
        return bp_points_to_tl($points);
    });
}

/** Siparişte harcanan puanı (net olarak) iade eder. Aynı sipariş turu için ikinci kez iade etmez. @return int iade edilen puan */
function bp_refund_order($order_id) {
    $o = db_fetch("SELECT id, user_id, order_number, points_used FROM orders WHERE id = ?", [(int)$order_id]);
    if (!$o || (int)$o['points_used'] <= 0 || !(int)$o['user_id']) return 0;
    return bp_tx(function () use ($o) {
        bp_lock_user((int)$o['user_id']);
        $s = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE order_id = ? AND kind IN ('spend','respend')", [(int)$o['id']])['c'];
        $r = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE order_id = ? AND kind = 'refund'", [(int)$o['id']])['c'];
        if ($s <= $r) return 0; // ödenmemiş harcama yok
        $ok = bp_insert((int)$o['user_id'], (int)$o['points_used'], 'refund', 'refund:' . (int)$o['id'] . ':' . ($r + 1),
            'Sipariş ' . $o['order_number'] . ' iptal/iade: puan geri yüklendi', null, (int)$o['id'], 'siparis');
        return $ok ? (int)$o['points_used'] : 0;
    });
}

/**
 * İptal edilmiş siparişin yeniden açılması: iade edilen puan yeniden düşülür. Bakiye yetmezse yine de düşülür
 * (bakiye eksiye geçer; üye yeni puan kazanana kadar harcayamaz) ve sonuç 'shortfall' ile bildirilir.
 * @return array{done:bool, points:int, shortfall:int}
 */
function bp_redebit_order($order_id) {
    $o = db_fetch("SELECT id, user_id, order_number, points_used FROM orders WHERE id = ?", [(int)$order_id]);
    if (!$o || (int)$o['points_used'] <= 0 || !(int)$o['user_id']) return ['done' => false, 'points' => 0, 'shortfall' => 0];
    return bp_tx(function () use ($o) {
        bp_lock_user((int)$o['user_id']);
        $s = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE order_id = ? AND kind IN ('spend','respend')", [(int)$o['id']])['c'];
        $r = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_points WHERE order_id = ? AND kind = 'refund'", [(int)$o['id']])['c'];
        if ($r < $s || $r === 0) return ['done' => false, 'points' => 0, 'shortfall' => 0]; // iade edilmemiş: düşülecek bir şey yok
        $pts = (int)$o['points_used'];
        $bal = bp_balance((int)$o['user_id'], true);
        $short = max(0, $pts - max(0, $bal['spendable']));
        $ok = bp_insert((int)$o['user_id'], -$pts, 'respend', 'respend:' . (int)$o['id'] . ':' . $s,
            'Sipariş ' . $o['order_number'] . ' yeniden açıldı: puan tekrar düşüldü', null, (int)$o['id'], 'siparis');
        return ['done' => $ok, 'points' => $ok ? $pts : 0, 'shortfall' => $ok ? $short : 0];
    });
}

/** Yönetici düzeltmesi (±). Eksi düzeltme bakiyeyi aşabilir; yönetici sorumludur. */
function bp_adjust($uid, $points, $reason, $by = 'yonetici') {
    if ((int)$points === 0) return false;
    return bp_tx(function () use ($uid, $points, $reason, $by) {
        bp_lock_user($uid);
        return bp_insert($uid, (int)$points, 'adjust', null, 'Yönetici: ' . $reason, null, null, $by);
    });
}

/**
 * PayTR sepet satırları (puan indirimi varken): indirim satırlara net tutarları oranında dağıtılır;
 * satır toplamları + kargo = ödenecek tutar (kuruşu kuruşuna). Puan indirimi alan satır tek kalem olur.
 * @param array $lines campaign_apply sonrası satırlar (title, qty, price, net, discount)
 * @return array [[ad, birim fiyat TL, adet], ...]
 */
function bp_paytr_basket(array $lines, $shipping, $points_discount) {
    $pd = (int)round($points_discount * 100);
    $nets = [];
    foreach ($lines as $i => $l) $nets[$i] = (int)round($l['net'] * 100);
    $sum = array_sum($nets);
    $share = array_fill_keys(array_keys($nets), 0);
    if ($pd > 0 && $sum > 0) {
        $rem = [];
        $given = 0;
        foreach ($nets as $i => $n) {
            $x = $pd * $n;
            $share[$i] = intdiv($x, $sum);
            $rem[$i] = $x % $sum;
            $given += $share[$i];
        }
        arsort($rem);
        $left = $pd - $given;
        // kalanı en büyük artıklardan başlayarak dağıt (satır negatif/sıfır olmasın)
        while ($left > 0) {
            $moved = false;
            foreach (array_keys($rem) as $i) {
                if ($left <= 0) break;
                if ($share[$i] < $nets[$i] - 1) { $share[$i]++; $left--; $moved = true; }
            }
            if (!$moved) break;
        }
        if ($left > 0) throw new BlogPointsException('Puan indirimi sepet satırlarına dağıtılamadı.');
    }
    $basket = [];
    foreach ($lines as $i => $l) {
        if ($share[$i] > 0) {
            $basket[] = [$l['title'] . ' (x' . $l['qty'] . ', puan indirimli)', ($nets[$i] - $share[$i]) / 100, 1];
        } elseif ($l['discount'] > 0) {
            $basket[] = [$l['title'] . ' (x' . $l['qty'] . ', kampanyalı)', $l['net'], 1];
        } else {
            $basket[] = [$l['title'], $l['price'], $l['qty']];
        }
    }
    if ($shipping > 0) $basket[] = ['Kargo Ücreti', $shipping, 1];
    return $basket;
}

/* ------------------------------------------------------------------ */
/* Üye yazısı gönderim sınırları                                       */
/* ------------------------------------------------------------------ */
/** @return string|null hata metni (sınır aşıldıysa) */
function bp_submit_limit_error($uid, $ip, $counts_new = true) {
    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    $u = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_submit_log WHERE user_id = ? AND created_at > ?", [(int)$uid, $since])['c'];
    $i = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_submit_log WHERE ip = ? AND created_at > ?", [$ip, $since])['c'];
    if ($u >= bp_int('blogp_user_hour') || $i >= bp_int('blogp_ip_hour')) return 'Kısa sürede çok fazla yazı gönderdiniz. Lütfen bir saat sonra tekrar deneyin.';
    if (!$counts_new) return null; // bekleyen yazıyı düzenleme: yeni gönderim sayılmaz
    $pending = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE author_user_id = ? AND author_type = 'member' AND status = 'onay_bekliyor'", [(int)$uid])['c'];
    if ($pending >= bp_int('blogp_max_pending')) return 'Onay bekleyen ' . bp_int('blogp_max_pending') . ' yazınız var. Onlar değerlendirilince yenisini gönderebilirsiniz.';
    $month = (int)db_fetch("SELECT COUNT(*) AS c FROM blog_posts WHERE author_user_id = ? AND author_type = 'member' AND status IN ('onay_bekliyor','yayinda') AND created_at >= ?", [(int)$uid, bp_month_start_utc()])['c'];
    if ($month >= bp_int('blogp_max_posts_month')) return 'Bu ay en fazla ' . bp_int('blogp_max_posts_month') . ' yazı gönderebilirsiniz.';
    return null;
}

/** Üyenin gönderebileceği kategoriler ('duyurular' hariç) */
function bp_member_categories() {
    return array_values(array_filter(blog_categories(), function ($c) { return $c['slug'] !== 'duyurular'; }));
}

/* ------------------------------------------------------------------ */
/* Değerlendirme (yönetici) ve e-postalar                              */
/* ------------------------------------------------------------------ */
function bp_admin_email() {
    $to = trim(setting('order_notify_email'));
    return $to !== '' ? $to : trim(setting('site_email'));
}

function bp_notify_admin_new_post($post_id) {
    $p = db_fetch("SELECT p.*, u.name AS user_name, u.email AS user_email FROM blog_posts p LEFT JOIN users u ON u.id = p.author_user_id WHERE p.id = ?", [(int)$post_id]);
    $to = bp_admin_email();
    if (!$p || $to === '') return false;
    $subject = 'Blog: onay bekleyen üye yazısı - ' . mb_substr($p['title'], 0, 80, 'UTF-8');
    $flag = trim((string)($p['quality_flag'] ?? ''));
    $html = mail_layout($subject,
        '<h1 style="font-size:18px;margin:0 0 8px">Yeni üye yazısı onay bekliyor</h1>'
        . '<p style="font-size:14px"><b>' . e($p['title']) . '</b><br>Gönderen: ' . e($p['user_name']) . ' (' . e($p['user_email']) . ') · görünen ad: ' . e($p['author_name']) . '<br>' . (int)$p['word_count'] . ' kelime</p>'
        . ($flag !== '' ? '<p style="font-size:14px;color:#b42318"><b>Kalite uyarısı:</b> ' . e($flag) . '</p>' : '')
        . mail_button(abs_url('admin/index.php?p=Blog&durum=bekleyen'), 'Yazıyı İncele'));
    $text = "Yeni üye yazısı onay bekliyor: {$p['title']}\nGönderen: {$p['user_name']} <{$p['user_email']}>\n{$p['word_count']} kelime\n" . ($flag !== '' ? "Kalite uyarısı: {$flag}\n" : '') . abs_url('admin/index.php?p=Blog&durum=bekleyen');
    return send_mail($to, $subject, $html, $text, 'blog_member_post');
}

function bp_notify_member_review($post_id, $approved, $note = '', ?array $award = null) {
    $p = db_fetch("SELECT p.*, u.name AS user_name, u.email AS user_email FROM blog_posts p LEFT JOIN users u ON u.id = p.author_user_id WHERE p.id = ?", [(int)$post_id]);
    if (!$p || empty($p['user_email'])) return false;
    $name = trim((string)$p['user_name']) ?: 'Değerli okurumuz';
    if ($approved) {
        $subject = 'Yazınız yayınlandı: ' . mb_substr($p['title'], 0, 80, 'UTF-8');
        $extra = '';
        if ($award && ($award['status'] ?? '') === 'verildi' && $award['points'] > 0) {
            $extra = '<p style="font-size:14px"><b>' . e(bp_fmt($award['points'])) . ' puan</b> hesabınıza tanımlandı; ' . (bp_int('blogp_hold_days') > 0 ? bp_int('blogp_hold_days') . ' gün sonra harcanabilir olur.' : 'hemen harcanabilir.') . '</p>';
        } elseif ($award && ($award['status'] ?? '') === 'bekliyor' && bp_points_on()) {
            $extra = '<p style="font-size:14px">' . e($award['note']) . '.</p>';
        }
        $html = mail_layout($subject, '<h1 style="font-size:20px;margin:0 0 8px">Yazınız yayınlandı</h1><p style="font-size:14px">Merhaba ' . e($name) . ', "<b>' . e($p['title']) . '</b>" başlıklı yazınız onaylandı ve blogumuzda yayınlandı. Teşekkür ederiz.</p>' . $extra
            . mail_button(abs_url(ltrim(blog_url($p['slug']), '/')), 'Yazıyı Gör'));
        $text = "Merhaba {$name},\n\n\"{$p['title']}\" başlıklı yazınız yayınlandı: " . abs_url(ltrim(blog_url($p['slug']), '/'));
    } else {
        $subject = 'Yazınız için düzeltme istendi: ' . mb_substr($p['title'], 0, 80, 'UTF-8');
        $html = mail_layout($subject, '<h1 style="font-size:20px;margin:0 0 8px">Yazınız yayınlanamadı</h1><p style="font-size:14px">Merhaba ' . e($name) . ', "<b>' . e($p['title']) . '</b>" başlıklı yazınız şu nedenle yayınlanmadı:</p><p style="font-size:14px;background:#fff8eb;border:1px solid #f5c26b;border-radius:8px;padding:10px">' . nl2br(e($note)) . '</p><p style="font-size:14px">Yazınızı düzenleyip tekrar gönderebilirsiniz.</p>'
            . mail_button(abs_url('blog-puanlarim.php'), 'Yazılarım ve Puanlarım'));
        $text = "Merhaba {$name},\n\n\"{$p['title']}\" başlıklı yazınız yayınlanmadı.\nNeden: {$note}\n\nDüzenleyip tekrar gönderebilirsiniz: " . abs_url('blog-puanlarim.php');
    }
    return send_mail($p['user_email'], $subject, $html, $text, 'blog_member_review');
}

/**
 * Onayla ve yayınla. @return array{ok:bool, msg:string, warn:string[]}
 */
function bp_review_approve($post_id) {
    $p = db_fetch("SELECT * FROM blog_posts WHERE id = ? AND author_type = 'member'", [(int)$post_id]);
    if (!$p || !in_array($p['status'], ['onay_bekliyor', 'reddedildi'], true)) return ['ok' => false, 'msg' => 'Yazı bulunamadı ya da onay beklemiyor.', 'warn' => []];
    $now = blog_now();
    db_query("UPDATE blog_posts SET status = 'yayinda', published_at = ?, reviewed_at = ?, review_note = NULL, updated_at = ? WHERE id = ?", [$now, $now, $now, (int)$p['id']]);
    $warn = [];
    $q = bp_quality($p['content'], (int)$p['id']);
    if ($q['flag']) $warn[] = 'Kalite uyarısı (yazı yayınlandı, puan verilmez): ' . implode('; ', $q['reasons']);
    $award = bp_points_on() ? bp_post_award((int)$p['id']) : null;
    if ($award && $award['status'] === 'verilmedi' && !$q['flag']) $warn[] = 'Puan verilmedi: ' . $award['note'];
    if ($award && $award['status'] === 'bekliyor') $warn[] = 'Puan henüz verilmedi: ' . $award['note'];
    $mailed = false;
    try { $mailed = bp_notify_member_review($p['id'], true, '', $award); } catch (Throwable $e) { error_log('[Yeniceri] ' . $e->getMessage()); }
    return ['ok' => true, 'msg' => 'Yazı yayınlandı' . ($award && $award['status'] === 'verildi' ? ' (' . bp_fmt($award['points']) . ' puan tanımlandı)' : '') . ($mailed ? '; üyeye e-posta gönderildi.' : '.'), 'warn' => $warn];
}

function bp_review_reject($post_id, $reason) {
    $reason = trim((string)$reason);
    if ($reason === '') return ['ok' => false, 'msg' => 'Red nedeni yazılmalıdır.'];
    $p = db_fetch("SELECT * FROM blog_posts WHERE id = ? AND author_type = 'member'", [(int)$post_id]);
    if (!$p || !in_array($p['status'], ['onay_bekliyor', 'yayinda'], true)) return ['ok' => false, 'msg' => 'Yazı bulunamadı ya da reddedilemez.'];
    $now = blog_now();
    db_query("UPDATE blog_posts SET status = 'reddedildi', review_note = ?, reviewed_at = ?, updated_at = ? WHERE id = ?", [mb_substr($reason, 0, 480, 'UTF-8'), $now, $now, (int)$p['id']]);
    bp_post_revoke((int)$p['id']);
    $mailed = false;
    try { $mailed = bp_notify_member_review($p['id'], false, $reason); } catch (Throwable $e) { error_log('[Yeniceri] ' . $e->getMessage()); }
    return ['ok' => true, 'msg' => 'Yazı reddedildi' . ($mailed ? '; üyeye e-posta gönderildi.' : '.')];
}
