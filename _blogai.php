<?php
/**
 * BLOG 3. AŞAMA: yapay zekâ ile kitap incelemesi TASLAKLARI
 *
 * - Özellik varsayılan olarak KAPALI; yalnızca TASLAK üretir (otomatik yayın yoktur).
 * - Kuyruk: yalnızca katalogdaki, satışta ve stokta olan kitaplar.
 * - Claude çağrısı blogai_call() arkasındadır; test için $GLOBALS['BLOGAI_TRANSPORT'] (callable) ile değiştirilebilir.
 *   Gerçek çağrı Anthropic PHP SDK'sı ile yapılır, anahtar yalnızca getenv('ANTHROPIC_API_KEY').
 * - Zamanlayıcı: api/blog_cron.php (dışarıdan POST ile tetiklenir). Elle tetikleme: admin/blogai_api.php.
 */
if (!defined('SITE_URL')) exit;

const BLOGAI_DISCLOSURE = 'Bu inceleme yapay zekâ desteğiyle hazırlanmış ve editörümüz tarafından kontrol edilmiştir.';
const BLOGAI_TOOLS = ['web_search_20250305', 'web_search_20260209', 'web_search_20260318', 'none'];
const BLOGAI_EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

/* ------------------------------------------------------------------ */
/* Şema                                                                */
/* ------------------------------------------------------------------ */
function blogai_ensure_schema() {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('blogai_schema_v', '') === '1') return;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_ai_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'bekliyor',
            attempts INTEGER NOT NULL DEFAULT 0, post_id INTEGER, last_error TEXT, created_at TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_ai_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, queue_id INTEGER, book_id INTEGER, post_id INTEGER, trigger_by TEXT,
            status TEXT NOT NULL DEFAULT 'calisiyor', input_tokens INTEGER NOT NULL DEFAULT 0, output_tokens INTEGER NOT NULL DEFAULT 0,
            searches INTEGER NOT NULL DEFAULT 0, cost_usd REAL NOT NULL DEFAULT 0, gate_note TEXT, sources TEXT, error TEXT,
            created_at TEXT NOT NULL, finished_at TEXT)");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_ai_queue (
            id INT AUTO_INCREMENT PRIMARY KEY, book_id INT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'bekliyor',
            attempts INT NOT NULL DEFAULT 0, post_id INT NULL, last_error VARCHAR(500) NULL, created_at DATETIME NOT NULL)
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_ai_runs (
            id INT AUTO_INCREMENT PRIMARY KEY, queue_id INT NULL, book_id INT NULL, post_id INT NULL, trigger_by VARCHAR(12) NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'calisiyor', input_tokens INT NOT NULL DEFAULT 0, output_tokens INT NOT NULL DEFAULT 0,
            searches INT NOT NULL DEFAULT 0, cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0, gate_note VARCHAR(500) NULL, sources TEXT NULL,
            error VARCHAR(500) NULL, created_at DATETIME NOT NULL, finished_at DATETIME NULL, KEY idx_run_created (created_at))
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    blogai_set('blogai_schema_v', '1');
}

/* ------------------------------------------------------------------ */
/* Ayarlar (her seferinde veritabanından okunur: arka plan işleri güncel değer görsün) */
/* ------------------------------------------------------------------ */
function blogai_defaults() {
    return [
        'blogai_enabled' => '0', 'blogai_weekly' => '2', 'blogai_budget' => '15',
        'blogai_model' => 'claude-opus-5-5', 'blogai_tool' => 'web_search_20260209', 'blogai_max_tokens' => '16000',
        'blogai_effort' => 'medium', 'blogai_max_searches' => '5', 'blogai_min_words' => '450',
        'blogai_price_in' => '4', 'blogai_price_out' => '20', 'blogai_price_search' => '10',
        'blogai_sim_max' => '0.15',
    ];
}

function blogai_get($key) {
    $row = db_fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
    $d = blogai_defaults();
    return ($row && $row['setting_value'] !== '') ? $row['setting_value'] : ($d[$key] ?? '');
}

function blogai_set($key, $value) {
    db_query("DELETE FROM settings WHERE setting_key = ?", [$key]);
    db_query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$key, (string)$value]);
}

function blogai_enabled() { return blogai_get('blogai_enabled') === '1'; }

/** Kullanıcıdan gelen ayarları doğrulayıp kaydeder */
function blogai_save_settings(array $in) {
    blogai_set('blogai_enabled', !empty($in['enabled']) ? '1' : '0');
    blogai_set('blogai_weekly', (string)max(1, min(14, (int)($in['weekly'] ?? 2))));
    blogai_set('blogai_budget', (string)max(1, min(1000, (float)str_replace(',', '.', (string)($in['budget'] ?? 15)))));
    $model = trim((string)($in['model'] ?? ''));
    if (preg_match('/^[a-z0-9][a-z0-9.\-]{2,60}$/', $model)) blogai_set('blogai_model', $model);
    $tool = (string)($in['tool'] ?? '');
    if (in_array($tool, BLOGAI_TOOLS, true)) blogai_set('blogai_tool', $tool);
    $eff = (string)($in['effort'] ?? '');
    if (in_array($eff, BLOGAI_EFFORTS, true)) blogai_set('blogai_effort', $eff);
    blogai_set('blogai_max_tokens', (string)max(4000, min(32000, (int)($in['max_tokens'] ?? 16000))));
    blogai_set('blogai_max_searches', (string)max(0, min(10, (int)($in['max_searches'] ?? 5))));
    blogai_set('blogai_min_words', (string)max(200, min(1500, (int)($in['min_words'] ?? 450))));
    foreach (['price_in' => 'blogai_price_in', 'price_out' => 'blogai_price_out', 'price_search' => 'blogai_price_search'] as $k => $sk) {
        if (isset($in[$k]) && $in[$k] !== '') blogai_set($sk, (string)max(0, min(1000, (float)str_replace(',', '.', (string)$in[$k]))));
    }
}

/* ------------------------------------------------------------------ */
/* Kitaplar                                                            */
/* ------------------------------------------------------------------ */
/** Katalogda, satışta (aktif; sahaf dükkânı da aktif) ve stokta olan kitap; değilse null */
function blogai_eligible_book($id) {
    return db_fetch("SELECT b.id, b.title, b.isbn, b.year, b.pages, b.summary, b.stock, a.name AS author_name, p.name AS publisher_name
                     FROM books b LEFT JOIN authors a ON a.id = b.author_id LEFT JOIN publishers p ON p.id = b.publisher_id
                     LEFT JOIN stores s ON s.id = b.store_id
                     WHERE b.id = ? AND b.is_active = 1 AND b.stock > 0 AND (b.store_id IS NULL OR s.is_active = 1)", [(int)$id]) ?: null;
}

function blogai_book_search($q) {
    return array_values(array_filter(blog_book_search($q, 20), function ($b) { return (int)$b['stock'] > 0; }));
}

function blogai_queue_add($bookId) {
    blogai_ensure_schema();
    $book = blogai_eligible_book($bookId);
    if (!$book) return 'Kitap satışta ve stokta değil; yalnızca stokta olan kitaplar eklenebilir.';
    if (db_fetch("SELECT id FROM blog_ai_queue WHERE book_id = ? AND status IN ('bekliyor','uretiliyor','yazildi')", [$book['id']])) {
        return 'Bu kitap için kuyrukta kayıt var ya da inceleme zaten yazılmış.';
    }
    db_query("INSERT INTO blog_ai_queue (book_id, status, created_at) VALUES (?, 'bekliyor', ?)", [$book['id'], blog_now()]);
    return null;
}

/* ------------------------------------------------------------------ */
/* Claude çağrısı                                                      */
/* ------------------------------------------------------------------ */
class BlogaiException extends RuntimeException {
    public $usage = ['in' => 0, 'out' => 0, 'search' => 0];
    public $terminal = false; // true: aynı kitap için tekrar denemenin anlamı yok (ret vb.)
}

function blogai_system_prompt($minWords) {
    $target = $minWords + 150;
    return <<<TXT
Sen Ankara Etimesgut'taki Kitapların Efendisi'nin blog editörüsün. Okurlara kitap seçmede yardım eden, samimi ve bilgili kitap incelemeleri yazıyorsun.

Kurallar:
- Türkçe yaz, yaklaşık {$target} kelime (en az {$minWords}). Cümleler kısa ve anlaşılır olsun.
- Tamamen kendi cümlelerinle yaz. Yayınevi tanıtım metnini, başka incelemeleri ya da kitabın kendisini kopyalama veya yakın biçimde yeniden yazma. En fazla bir kısa alıntı (15 kelimeden az).
- Bilgileri (yazar, yayın yılı, konu, karakterler, ödüller) web aramasıyla doğrula. Emin olmadığın bilgiyi yazma; rakam, ödül, alıntı uydurma.
- Kitabın sonunu ve büyük sürprizlerini verme. Siyaset ve din gibi konularda tarafsız kal.
- Kitabın güçlü yanlarını ve kimlere uygun olmayabileceğini dengeli anlat.

Yapı (content_html): giriş paragrafı (kitap adı ve yazar ilk cümlede), <h2>Kitabın konusu</h2>, <h2>Neden okunmalı?</h2>, <h2>Kimlere uygun?</h2>, <h2>Yazar hakkında</h2>, kısa değerlendirme paragrafı.
Yalnızca şu HTML etiketlerini kullan: p, h2, h3, strong, em, ul, ol, li, blockquote. Bağlantı ve görsel kullanma.

Çıktın SADECE şu biçimde olsun:
<yazi>{"title":"en fazla 70 karakter, kitap adını içersin","seo_title":"en fazla 60 karakter","seo_description":"140-160 karakter","excerpt":"en fazla 200 karakter","tags":["3-5 etiket"],"content_html":"","faq":[{"soru":"","cevap":""}]}</yazi>
TXT;
}

function blogai_user_prompt(array $book) {
    $p = 'Bugünün kitabı: "' . $book['title'] . '"' . (!empty($book['author_name']) ? ' - ' . $book['author_name'] : '') . '.';
    if (!empty($book['publisher_name'])) $p .= "\nYayınevi: " . $book['publisher_name'];
    if (!empty($book['year'])) $p .= "\nBaskı yılı: " . $book['year'];
    if (!empty($book['isbn'])) $p .= "\nISBN: " . $book['isbn'];
    $p .= "\n\nİncelemeyi yaz.";
    return $p;
}

/** İstek (model, max_tokens, effort, tool, max_searches, system, messages) -> normalleştirilmiş yanıt */
function blogai_call(array $req) {
    if (!empty($GLOBALS['BLOGAI_TRANSPORT']) && is_callable($GLOBALS['BLOGAI_TRANSPORT'])) {
        return ($GLOBALS['BLOGAI_TRANSPORT'])($req);
    }
    $key = (string)getenv('ANTHROPIC_API_KEY');
    if ($key === '') throw new BlogaiException('Sunucuda ANTHROPIC_API_KEY tanımlı değil.');
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new BlogaiException('Anthropic SDK kurulu değil (vendor klasörü yok).');
    require_once $autoload;

    $params = [
        'model' => $req['model'],
        'maxTokens' => $req['max_tokens'],
        'system' => $req['system'],
        'messages' => $req['messages'],
        'outputConfig' => ['effort' => $req['effort']],
        'requestOptions' => [
            'maxRetries' => 1,
            'transporter' => $GLOBALS['BLOGAI_HTTP'] ?? new \GuzzleHttp\Client(['timeout' => 280, 'connect_timeout' => 10]),
        ],
    ];
    if ($req['tool'] !== 'none' && (int)$req['max_searches'] > 0) {
        $params['tools'] = [[
            'type' => $req['tool'], 'name' => 'web_search', 'maxUses' => (int)$req['max_searches'],
            'userLocation' => ['type' => 'approximate', 'country' => 'TR', 'timezone' => 'Europe/Istanbul'],
        ]];
    }
    try {
        $client = new \Anthropic\Client(apiKey: $key);
        $msg = $client->messages->create(...$params);
    } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
        $why = (int)$e->status === 401 ? 'API anahtarı geçersiz' : ((int)$e->status === 429 ? 'istek sınırı doldu' : 'Claude hizmeti hata verdi (' . (int)$e->status . ')');
        throw new BlogaiException($why . ': ' . mb_substr($e->getMessage(), 0, 200));
    } catch (Throwable $e) {
        throw new BlogaiException('Claude bağlantı hatası: ' . mb_substr($e->getMessage(), 0, 200));
    }
    $arr = json_decode(json_encode($msg), true) ?: [];
    return [
        'stop_reason' => $msg->stopReason,
        'content' => $arr['content'] ?? [],
        'usage' => [
            'input_tokens' => (int)($msg->usage->inputTokens ?? 0),
            'output_tokens' => (int)($msg->usage->outputTokens ?? 0),
            'web_search_requests' => (int)($msg->usage->serverToolUse->webSearchRequests ?? 0),
        ],
    ];
}

/** Yanıt bloklarından kaynak adreslerini toplar (arama sonuçları + metin atıfları) */
function blogai_collect_sources(array $content) {
    $urls = [];
    $walk = function ($n) use (&$walk, &$urls) {
        if (!is_array($n)) return;
        if (isset($n['type'], $n['url']) && in_array($n['type'], ['web_search_result', 'web_search_result_location'], true) && is_string($n['url'])) {
            if (preg_match('~^https?://~i', $n['url'])) $urls[$n['url']] = true;
        }
        foreach ($n as $v) if (is_array($v)) $walk($v);
    };
    $walk($content);
    return array_keys($urls);
}

/**
 * Bir inceleme için isteği gönderir; pause_turn'de devam eder.
 * @return array{text:string,in:int,out:int,search:int,sources:string[]}
 */
function blogai_run(array $book) {
    $req = [
        'model' => blogai_get('blogai_model'), 'max_tokens' => (int)blogai_get('blogai_max_tokens'),
        'effort' => blogai_get('blogai_effort'), 'tool' => blogai_get('blogai_tool'),
        'max_searches' => (int)blogai_get('blogai_max_searches'),
        'system' => blogai_system_prompt((int)blogai_get('blogai_min_words')),
        'messages' => [['role' => 'user', 'content' => blogai_user_prompt($book)]],
    ];
    $text = ''; $sources = []; $use = ['in' => 0, 'out' => 0, 'search' => 0];
    $fail = function ($msg, $terminal = false) use (&$use) {
        $e = new BlogaiException($msg);
        $e->usage = $use; $e->terminal = $terminal;
        return $e;
    };
    for ($round = 0; $round < 4; $round++) {
        try {
            $r = blogai_call($req);
        } catch (BlogaiException $e) {
            $e->usage = $use;
            throw $e;
        }
        $use['in'] += (int)($r['usage']['input_tokens'] ?? 0);
        $use['out'] += (int)($r['usage']['output_tokens'] ?? 0);
        $use['search'] += (int)($r['usage']['web_search_requests'] ?? 0);
        $content = (array)($r['content'] ?? []);
        $sources = array_values(array_unique(array_merge($sources, blogai_collect_sources($content))));
        foreach ($content as $b) {
            if (($b['type'] ?? '') === 'text') $text .= (string)($b['text'] ?? '');
        }
        $stop = (string)($r['stop_reason'] ?? '');
        if ($stop === 'refusal') throw $fail('Model isteği reddetti (refusal).', true);
        if ($stop === 'max_tokens') throw $fail('Yanıt yarıda kesildi (max_tokens); ayarlardan max_tokens değerini artırın.');
        if ($stop === 'pause_turn') {
            $req['messages'][] = ['role' => 'assistant', 'content' => $content];
            continue;
        }
        return ['text' => $text, 'in' => $use['in'], 'out' => $use['out'], 'search' => $use['search'], 'sources' => $sources];
    }
    throw $fail('Model uzun aramada tamamlanamadı (pause_turn sınırı).');
}

function blogai_extract_json($text) {
    if (!preg_match_all('~<yazi>\s*(.*?)\s*</yazi>~s', $text, $m) || !$m[1]) throw new BlogaiException('Yanıtta <yazi> bölümü bulunamadı.');
    $json = preg_replace('~^```(?:json)?\s*|\s*```$~', '', trim(end($m[1]))) ?? '';
    $d = json_decode($json, true);
    if (!is_array($d)) throw new BlogaiException('Yanıttaki JSON okunamadı.');
    return $d;
}

function blogai_cost($in, $out, $search) {
    return round($in * (float)blogai_get('blogai_price_in') / 1e6 + $out * (float)blogai_get('blogai_price_out') / 1e6
        + $search * (float)blogai_get('blogai_price_search') / 1000, 4);
}

/* ------------------------------------------------------------------ */
/* Kalite kapısı                                                       */
/* ------------------------------------------------------------------ */
function blogai_norm_words($html) {
    $t = preg_replace('~\[kitap[^\]]*\]~i', ' ', (string)$html) ?? '';
    $t = html_entity_decode(strip_tags(preg_replace('~<(br|/p|/h[1-6]|/li|/blockquote)[^>]*>~i', ' ', $t) ?? $t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = tr_lower($t);
    preg_match_all('~[\p{L}\p{N}]+~u', $t, $m);
    return $m[0];
}

/** Metnin yayıncı özetinden ne kadarının (5 kelimelik dizi bazında) kopya olduğu: 0-1 */
function blogai_similarity($html, $summary) {
    $sum = blogai_norm_words($summary);
    if (count($sum) < 25) return 0.0;
    $set = [];
    for ($i = 0; $i + 5 <= count($sum); $i++) $set[implode(' ', array_slice($sum, $i, 5))] = true;
    $w = blogai_norm_words($html);
    $n = max(0, count($w) - 4);
    if ($n === 0) return 0.0;
    $hit = 0;
    for ($i = 0; $i < $n; $i++) if (isset($set[implode(' ', array_slice($w, $i, 5))])) $hit++;
    return $hit / $n;
}

/** @return string[] sorunlar (boşsa kapıdan geçti) */
function blogai_gate($html, $title, array $book) {
    $issues = [];
    $words = count(blogai_norm_words($html));
    $min = (int)blogai_get('blogai_min_words');
    if ($words < $min) $issues[] = 'yazı çok kısa (' . $words . ' kelime, en az ' . $min . ')';
    if (stripos($html, '<h2') === false) $issues[] = 'H2 ara başlığı yok';
    $needle = tr_lower(trim(preg_replace('~\s*\(.*?\)\s*~u', ' ', (string)$book['title'])));
    if ($needle === '' || mb_strpos(tr_lower(strip_tags($html)), $needle) === false) $issues[] = 'kitap adı metinde geçmiyor';
    $sim = blogai_similarity($html, (string)($book['summary'] ?? ''));
    if ($sim > (float)blogai_get('blogai_sim_max')) $issues[] = 'yayıncı tanıtımına yüksek benzerlik (%' . round($sim * 100) . ')';
    $plain = tr_lower(strip_tags($html));
    foreach (['<yazi', 'lorem ipsum', 'bir dil modeli', 'üzgünüm', 'bilgiye erişimim'] as $bad) {
        if (mb_strpos($plain, $bad) !== false) { $issues[] = 'şüpheli ifade: "' . $bad . '"'; break; }
    }
    return $issues;
}

/* ------------------------------------------------------------------ */
/* Kilit, bütçe, hız                                                   */
/* ------------------------------------------------------------------ */
function blogai_lock_path() { return rtrim(UPLOAD_DIR, '/') . '/.blogai.lock'; }

/** Kilidi (çakışmayı önlemek için) almaya çalışır; alınamazsa null */
function blogai_lock() {
    $dir = dirname(blogai_lock_path());
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $fp = @fopen(blogai_lock_path(), 'c');
    if (!$fp) $fp = fopen(sys_get_temp_dir() . '/blogai.lock', 'c');
    if (!$fp) return null;
    if (!flock($fp, LOCK_EX | LOCK_NB)) { fclose($fp); return null; }
    return $fp;
}

function blogai_unlock($fp) { if ($fp) { flock($fp, LOCK_UN); fclose($fp); } }

function blogai_busy() {
    $fp = blogai_lock();
    if (!$fp) return true;
    blogai_unlock($fp);
    return false;
}

function blogai_month_spend() {
    $start = gmdate('Y-m-01 00:00:00');
    return (float)(db_fetch("SELECT COALESCE(SUM(cost_usd), 0) AS s FROM blog_ai_runs WHERE created_at >= ?", [$start])['s'] ?? 0);
}

/** Bu haftanın (Pazartesi 00:00 Istanbul'dan itibaren) üretilen taslak sayısı */
function blogai_week_count() {
    $tz = new DateTimeZone(BLOG_TZ);
    $mon = (new DateTime('monday this week 00:00:00', $tz));
    if ((new DateTime('now', $tz)) < $mon) $mon->modify('-7 days');
    $mon->setTimezone(new DateTimeZone('UTC'));
    return (int)(db_fetch("SELECT COUNT(*) AS c FROM blog_ai_runs WHERE post_id IS NOT NULL AND created_at >= ?", [$mon->format('Y-m-d H:i:s')])['c'] ?? 0);
}

/* ------------------------------------------------------------------ */
/* Üretim                                                              */
/* ------------------------------------------------------------------ */
function blogai_unique_slug($base) {
    $slug = mb_substr(blog_slugify($base), 0, 80);
    if (blog_reserved_slug($slug)) $slug .= '-inceleme';
    $b = $slug;
    for ($n = 2; db_fetch("SELECT id FROM blog_posts WHERE slug = ?", [$slug]); $n++) $slug = $b . '-' . $n;
    return $slug;
}

/** Yazı HTML'ini hazırlar: temizle, dış bağlantıları kaldır, kitap kartı ve yapay zekâ notunu ekle */
function blogai_build_html(array $d, array $book) {
    $html = (string)$d['content_html'];
    if (!empty($d['faq']) && is_array($d['faq'])) {
        $html .= '<h2>Sık sorulan sorular</h2>';
        foreach (array_slice($d['faq'], 0, 5) as $f) {
            if (is_array($f) && !empty($f['soru']) && !empty($f['cevap'])) $html .= '<h3>' . e((string)$f['soru']) . '</h3><p>' . e((string)$f['cevap']) . '</p>';
        }
    }
    $html = blog_sanitize_html($html);
    $html = preg_replace('~<a\b[^>]*>(.*?)</a>~is', '$1', $html) ?? $html;
    $html = preg_replace('~<img\b[^>]*>~i', '', $html) ?? $html;
    $html = preg_replace('~\[kitap:[^\]]*\]~i', '', $html) ?? $html;
    $card = '<p>[kitap:' . (int)$book['id'] . ']</p>';
    $pos = stripos($html, '</p>');
    $html = $pos !== false ? substr($html, 0, $pos + 4) . $card . substr($html, $pos + 4) : $card . $html;
    return $html . '<p><em>' . BLOGAI_DISCLOSURE . '</em></p>';
}

function blogai_finish_run($runId, array $f) {
    $set = []; $args = [];
    foreach ($f as $k => $v) { $set[] = "$k = ?"; $args[] = $v; }
    $set[] = 'finished_at = ?'; $args[] = blog_now();
    $args[] = $runId;
    db_query("UPDATE blog_ai_runs SET " . implode(', ', $set) . " WHERE id = ?", $args);
}

/**
 * Sıradaki (ya da verilen) kuyruk kaydı için TASLAK yazdırır.
 * @param string $by 'cron' | 'elle'
 * @return array{ok:bool,msg:string,run_id?:int,post_id?:int}
 */
function blogai_generate($by, $queueId = 0) {
    blogai_ensure_schema();
    blog_ensure_schema();
    if (!blogai_enabled()) return ['ok' => false, 'msg' => 'Özellik kapalı; hiçbir şey üretilmedi.'];
    $lock = blogai_lock();
    if (!$lock) return ['ok' => false, 'msg' => 'Başka bir üretim sürüyor.'];
    @set_time_limit(600);
    try {
        // Önceki çalışma kilitle birlikte öldüyse takılı kalan kayıtları düzelt
        db_query("UPDATE blog_ai_runs SET status = 'hata', error = 'Çalışma yarıda kesildi', finished_at = ? WHERE status = 'calisiyor'", [blog_now()]);
        db_query("UPDATE blog_ai_queue SET status = 'bekliyor' WHERE status = 'uretiliyor'");

        $budget = (float)blogai_get('blogai_budget');
        if (blogai_month_spend() >= $budget) return ['ok' => false, 'msg' => 'Aylık bütçe doldu (' . number_format(blogai_month_spend(), 2) . ' / ' . $budget . ' USD).'];

        $item = null; $book = null;
        $cands = $queueId > 0
            ? db_fetch_all("SELECT * FROM blog_ai_queue WHERE id = ? AND status IN ('bekliyor','hata')", [(int)$queueId])
            : db_fetch_all("SELECT * FROM blog_ai_queue WHERE status = 'bekliyor' ORDER BY id");
        foreach ($cands as $c) {
            $b = blogai_eligible_book($c['book_id']);
            if ($b) { $item = $c; $book = $b; break; }
            db_query("UPDATE blog_ai_queue SET status = 'iptal', last_error = ? WHERE id = ?", ['Kitap artık satışta/stokta değil', $c['id']]);
        }
        if (!$item) return ['ok' => false, 'msg' => 'Kuyrukta yazılacak uygun kitap yok.'];

        db_query("INSERT INTO blog_ai_runs (queue_id, book_id, trigger_by, status, created_at) VALUES (?,?,?,'calisiyor',?)", [$item['id'], $book['id'], $by, blog_now()]);
        $runId = (int)db_last_id();
        db_query("UPDATE blog_ai_queue SET status = 'uretiliyor', attempts = attempts + 1 WHERE id = ?", [$item['id']]);

        try {
            $res = blogai_run($book);
            $cost = blogai_cost($res['in'], $res['out'], $res['search']);
            $base = ['input_tokens' => $res['in'], 'output_tokens' => $res['out'], 'searches' => $res['search'], 'cost_usd' => $cost];
            $d = blogai_extract_json($res['text']);
            foreach (['title', 'content_html'] as $k) {
                if (empty($d[$k]) || !is_string($d[$k])) throw new BlogaiException('Yanıtta "' . $k . '" eksik.');
            }
            $html = blogai_build_html($d, $book);
            $issues = blogai_gate($html, (string)$d['title'], $book);
            $gateNote = $issues ? 'kalite kontrolünden geçmedi: ' . implode('; ', $issues) : null;

            // Kaynak adresleri source_note'a (500 karakter sınırı içinde), tamamı çalışma kaydında
            $srcNote = '';
            foreach ($res['sources'] as $u) {
                if (mb_strlen($srcNote) + mb_strlen($u) + 1 > 480) break;
                $srcNote .= ($srcNote === '' ? '' : "\n") . $u;
            }
            $tags = is_array($d['tags'] ?? null) ? implode(', ', array_slice(array_map('strval', $d['tags']), 0, 5)) : '';
            $cat = blog_category_by_slug('kitap-tanitimi');
            $now = blog_now();
            db_query("INSERT INTO blog_posts (title, slug, excerpt, content, cover_image, category_id, tags, tag_slugs, author_name, author_type, source_note, status, is_featured, seo_title, seo_description, published_at, word_count, created_at, updated_at)
                      VALUES (?,?,?,?,NULL,?,?,?,?,'ai',?, 'taslak', 0, ?,?,NULL,?,?,?)", [
                mb_substr($d['title'], 0, 200), blogai_unique_slug((string)($d['title'])), mb_substr((string)($d['excerpt'] ?? ''), 0, 400) ?: null, $html,
                $cat ? (int)$cat['id'] : null, mb_substr($tags, 0, 255) ?: null, blog_tag_slugs($tags), 'Kitapların Efendisi (yapay zekâ destekli)',
                $srcNote !== '' ? $srcNote : null, mb_substr((string)($d['seo_title'] ?? ''), 0, 70) ?: null, mb_substr((string)($d['seo_description'] ?? ''), 0, 170) ?: null,
                blog_word_count($html), $now, $now,
            ]);
            $postId = (int)db_last_id();
            blogai_finish_run($runId, $base + ['post_id' => $postId, 'status' => $issues ? 'kalite' : 'basarili', 'gate_note' => $gateNote ? mb_substr($gateNote, 0, 500) : null, 'sources' => json_encode($res['sources'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            db_query("UPDATE blog_ai_queue SET status = 'yazildi', post_id = ?, last_error = NULL WHERE id = ?", [$postId, $item['id']]);
            log_action('Blog Yapay Zekâ Taslağı', 'Blog', $postId, $book['title'] . ($issues ? ' (kalite kontrolünden geçmedi)' : ''));
            return ['ok' => true, 'msg' => 'Taslak oluşturuldu' . ($issues ? ' (kalite kontrolünden geçmedi: ' . implode('; ', $issues) . ')' : '') . '.', 'run_id' => $runId, 'post_id' => $postId];
        } catch (Throwable $ex) {
            $u = ($ex instanceof BlogaiException) ? $ex->usage : ['in' => 0, 'out' => 0, 'search' => 0];
            $terminal = ($ex instanceof BlogaiException) && $ex->terminal;
            blogai_finish_run($runId, [
                'status' => 'hata', 'error' => mb_substr($ex->getMessage(), 0, 500), 'input_tokens' => (int)$u['in'], 'output_tokens' => (int)$u['out'],
                'searches' => (int)$u['search'], 'cost_usd' => blogai_cost($u['in'], $u['out'], $u['search']),
            ]);
            $att = (int)(db_fetch("SELECT attempts FROM blog_ai_queue WHERE id = ?", [$item['id']])['attempts'] ?? 1);
            db_query("UPDATE blog_ai_queue SET status = ?, last_error = ? WHERE id = ?", [($terminal || $att >= 3) ? 'hata' : 'bekliyor', mb_substr($ex->getMessage(), 0, 450), $item['id']]);
            return ['ok' => false, 'msg' => 'Hata: ' . $ex->getMessage(), 'run_id' => $runId];
        }
    } finally {
        blogai_unlock($lock);
    }
}

/** Zamanlayıcı çağrısı: haftalık hedef ve aylık bütçe dolmadıysa tek taslak üretir */
function blogai_cron_tick() {
    blogai_ensure_schema();
    if (!blogai_enabled()) return ['ok' => true, 'ran' => false, 'msg' => 'Özellik kapalı.'];
    $week = blogai_week_count(); $target = (int)blogai_get('blogai_weekly');
    if ($week >= $target) return ['ok' => true, 'ran' => false, 'msg' => "Haftalık hedef dolu ($week/$target)."];
    // Hata sonrası tekrar tekrar para harcamamak için: son hata 30 dakikadan yeniyse bekle
    $last = db_fetch("SELECT status, created_at FROM blog_ai_runs ORDER BY id DESC LIMIT 1");
    if ($last && $last['status'] === 'hata' && strtotime($last['created_at'] . ' UTC') > time() - 1800) {
        return ['ok' => true, 'ran' => false, 'msg' => 'Son deneme hatalıydı; 30 dakika beklenecek.'];
    }
    $r = blogai_generate('cron');
    return ['ok' => $r['ok'], 'ran' => !empty($r['run_id']), 'msg' => $r['msg']];
}

/* ------------------------------------------------------------------ */
/* Editör entegrasyonu (admin/modules/blog.php)                        */
/* ------------------------------------------------------------------ */
/** Yapay zekâ taslağının kalite sorunları (içerik düzenlendikçe güncel hesaplanır); AI olmayan yazıda boş */
function blogai_post_issues(array $post) {
    if (($post['author_type'] ?? '') !== 'ai') return [];
    blogai_ensure_schema();
    $run = !empty($post['id']) ? db_fetch("SELECT book_id FROM blog_ai_runs WHERE post_id = ? ORDER BY id DESC LIMIT 1", [(int)$post['id']]) : null;
    $bookId = $run['book_id'] ?? null;
    if (!$bookId && preg_match('~\[kitap:(\d+)\]~', (string)$post['content'], $m)) $bookId = (int)$m[1];
    $book = $bookId ? db_fetch("SELECT id, title, summary FROM books WHERE id = ?", [(int)$bookId]) : null;
    if (!$book) return ['ilgili kitap bulunamadı'];
    $content = (string)$post['content'];
    $issues = blogai_gate($content, (string)($post['title'] ?? ''), $book);
    if (strpos($content, '[kitap:' . (int)$book['id'] . ']') === false) $issues[] = 'kitap kartı ([kitap:' . (int)$book['id'] . ']) yazıdan çıkarılmış';
    if (mb_strpos($content, BLOGAI_DISCLOSURE) === false) $issues[] = 'yapay zekâ bilgilendirme notu yazıdan çıkarılmış';
    return $issues;
}

/** Editörün yan panelinde: kaynaklar, uyarı ve onay kutusu */
function blogai_editor_panel(array $post) {
    if (($post['author_type'] ?? '') !== 'ai') return '';
    $issues = blogai_post_issues($post);
    $h = '<div class="card border-0 shadow-sm rounded-4 p-3 mb-3 border-start border-4 border-warning"><h6 class="fw-bold mb-2"><i class="bi bi-robot me-1"></i>Yapay zekâ taslağı</h6>';
    $h .= '<div class="alert alert-warning fs-8 py-2 mb-2"><strong>Yayınlamadan önce okuyun.</strong> Metin yapay zekâ ile yazıldı; bilgileri (yazar, yıl, konu, ödüller) kaynaklardan kontrol edin.</div>';
    if ($issues) {
        $h .= '<div class="alert alert-danger fs-8 py-2 mb-2"><strong>Kalite kontrolünden geçmedi:</strong> ' . e(implode('; ', $issues)) . '. Düzeltilene kadar yayınlanamaz.</div>';
    }
    $src = array_filter(preg_split('/\s+/', trim((string)($post['source_note'] ?? ''))));
    $h .= '<div class="fs-8 fw-semibold mb-1">Kaynaklar</div>';
    if ($src) {
        $h .= '<ul class="fs-8 ps-3 mb-2" style="word-break:break-all">';
        foreach ($src as $u) $h .= preg_match('~^https?://~i', $u) ? '<li><a href="' . e($u) . '" target="_blank" rel="noopener nofollow">' . e($u) . '</a></li>' : '<li>' . e($u) . '</li>';
        $h .= '</ul>';
    } else {
        $h .= '<div class="fs-8 text-muted mb-2">Kaynak adresi kaydedilmemiş.</div>';
    }
    if (($post['status'] ?? '') !== 'yayinda') {
        $h .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="ai_ok" value="1" id="blAiOk"' . ($issues ? ' disabled' : '') . '>'
            . '<label class="form-check-label fs-7" for="blAiOk">Okudum, kontrol ettim</label></div>'
            . '<div class="fs-8 text-muted">Yazıyı yayınlamak için bu kutuyu işaretlemek zorunludur.</div>';
    }
    return $h . '</div>';
}

/** Yayına alma denemesinde hata mesajlarını döndürür (boşsa serbest) */
function blogai_publish_errors(array $post, $oldStatus) {
    if (($post['author_type'] ?? '') !== 'ai' || ($post['status'] ?? '') !== 'yayinda' || $oldStatus === 'yayinda') return [];
    $errs = [];
    $issues = blogai_post_issues($post);
    if ($issues) $errs[] = 'Yapay zekâ taslağı kalite kontrolünden geçmediği için yayınlanamaz: ' . implode('; ', $issues) . '.';
    if (empty($_POST['ai_ok'])) $errs[] = 'Yapay zekâ taslağını yayınlamak için "Okudum, kontrol ettim" kutusunu işaretleyin.';
    return $errs;
}
