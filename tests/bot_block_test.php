<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/bot_block_test.php  (veritabanı gerekmez; yalnızca .htaccess, robots.txt, _bot.php ve _img_serve.php okunur)
// İstenmeyen bot engeli (.htaccess 403), robots.txt grupları, bot tanıma (oturum/istatistik atlama) ve görsel önbellek kararları.
require __DIR__ . '/../_bot.php';
require __DIR__ . '/../_img_serve.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

try {
    // --- .htaccess: desenler dosyadan okunur (Apache PCRE kullanır; [NC] = büyük/küçük harf duyarsız) ---
    $ht = file_get_contents(__DIR__ . '/../.htaccess');
    check(preg_match('~^\s*RewriteCond %\{REQUEST_URI\} !(\S+)\s*$~m', $ht, $m1) === 1, '.htaccess has the path exemption condition');
    check(preg_match('~^\s*RewriteCond %\{HTTP_USER_AGENT\} (\S+) \[NC\]\s*$~m', $ht, $m2) === 1, '.htaccess has the User-Agent condition with [NC]');
    $path_re = '~' . str_replace('~', '\~', $m1[1]) . '~';
    $ua_re = '~' . str_replace('~', '\~', $m2[1]) . '~i';
    check(@preg_match($path_re, '') !== false && @preg_match($ua_re, '') !== false, '.htaccess patterns compile as PCRE');
    // Kural sırası: engel, RewriteEngine On'dan hemen sonra, vendor ve https/www 301'lerinden ÖNCE; ardından [F,L]
    $p_engine = strpos($ht, 'RewriteEngine On');
    $p_ua = strpos($ht, 'RewriteCond %{HTTP_USER_AGENT}');
    $p_vendor = strpos($ht, 'RewriteRule ^vendor');
    $p_301 = strpos($ht, '[R=301,L,NE]');
    check($p_engine < $p_ua && $p_ua < $p_vendor && $p_ua < $p_301, 'UA block comes before vendor rule and canonical 301s');
    check(preg_match('~RewriteCond %\{HTTP_USER_AGENT\}[^\n]*\n\s*RewriteRule \^ - \[F,L\]~', $ht) === 1, 'UA condition is followed by RewriteRule ^ - [F,L]');

    $blocked = function ($uri, $ua) use ($path_re, $ua_re) { return preg_match($path_re, $uri) ? false : (bool)preg_match($ua_re, $ua); }; // RewriteCond !desen: muaf yol eşleşirse engel yok

    $must_block = [
        'Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; Bytespider; spider-feedback@bytedance.com)',
        'Mozilla/5.0 (compatible;PetalBot;+https://webmaster.petalsearch.com/site/petalbot)',
        'Mozilla/5.0 (Linux; Android 7.0;) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; PetalBot;+https://webmaster.petalsearch.com/site/petalbot)',
        'Mozilla/5.0 (compatible; AspiegelBot)',
        'Mozilla/5.0 (compatible; GeedoShopProductFinder; +http://geedo.com/product-finder.html)',
        'Mozilla/5.0 (compatible; GeedoBot; +http://www.geedo.com/bot.html)',
        'meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)',
        'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)',
        'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)',
        'Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)',
        'Mozilla/5.0 (compatible; MJ12bot/v1.4.8; http://mj12bot.com/)',
        'Mozilla/5.0 (compatible; DotBot/1.2; +https://opensiteexplorer.org/dotbot; help@moz.com)',
        'Mozilla/5.0 (compatible; BLEXBot/1.0; +http://webmeup-crawler.com/)',
        'Mozilla/5.0 (compatible; DataForSeoBot/1.0; +https://dataforseo.com/dataforseo-bot)',
        'serpstatbot/2.1 (advanced backlink tracking bot; https://serpstatbot.com/; abuse@serpstatbot.com)',
        'Mozilla/5.0 (compatible; Barkrowler/0.9; +https://babbar.tech/crawler)',
        'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Amazonbot/0.1; +https://developer.amazon.com/support/amazonbot) Chrome/119.0.6045.214 Safari/537.36',
        'CCBot/2.0 (https://commoncrawl.org/faq/)',
        'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)',
        'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
        'anthropic-ai',
        'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
        'Mozilla/5.0 (compatible; Diffbot/3.0; +http://www.diffbot.com)',
        'Mozilla/5.0 (compatible; ImagesiftBot; +imagesift.com)',
        'omgili/0.5 +http://omgili.com',
        'Timpibot/0.8 (+http://www.timpi.io)',
        'Mozilla/5.0 (Windows NT 6.1; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/69.0.3497.81 YisouSpider/5.0 Safari/537.36',
        'Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)',
        'Sogou Pic Spider/3.0(+http://www.sogou.com/docs/help/webmasters.htm#07)',
        'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)',
        'Mozilla/5.0 (compatible; Baiduspider-render/2.0; +http://www.baidu.com/search/spider.html)',
        'BYTESPIDER', 'petalbot',
    ];
    foreach ($must_block as $ua) {
        foreach (['/', '/kitap/nutuk', '/kategori/roman?page=40', '/kisi/ahmet', '/urun/eski-kitap', '/cover.php?f=a.jpg', '/detail.php', '/robots.php.bak', '/apiler', '/nkx.php'] as $uri) {
            check($blocked($uri, $ua), 'Blocked: ' . substr($ua, 0, 60) . " on $uri");
        }
    }

    $must_allow = [
        // Gerçek tarayıcılar
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
        'Mozilla/5.0 (Linux; Android 13; SAMSUNG SM-A546B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36',
        'Mozilla/5.0 (Linux; Android 12; CUBOT X30 Build/SP1A.210812.016) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36',
        'Mozilla/5.0 (Linux; Android 13; M2101K6G) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 OPR/85.0.0.0',
        'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 Telegram-Android/11.5.3',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/470.0.0.37.104]',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 345.0.0.32.97',
        'Mozilla/5.0 (Linux; Android 10; HUAWEI P30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0.4844.88 Mobile Safari/537.36 HuaweiBrowser/14.0',
        'Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.81 Safari/537.36 SE 2.X MetaSr 1.0 SogouMobileBrowser/5.0',
        // Arama motorları ve önizleme botları (asla engellenmemeli)
        'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.69 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        'Googlebot-Image/1.0',
        'Mozilla/5.0 (compatible; Google-InspectionTool/1.0;)',
        'AdsBot-Google (+http://www.google.com/adsbot.html)',
        'Mozilla/5.0 (X11; Linux x86_64; Storebot-Google/1.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/79.0.3945.88 Safari/537.36',
        'GoogleOther',
        'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
        'msnbot/2.0b (+http://search.msn.com/msnbot.htm)',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/112.0.0.0 Safari/537.36 BingPreview/1.0b',
        'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)',
        'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
        'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
        'facebookcatalog/1.0',
        'Twitterbot/1.0',
        'WhatsApp/2.23.20.0 A',
        'TelegramBot (like TwitterBot)',
        'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
        'LinkedInBot/1.0 (compatible; Mozilla/5.0; Apache-HttpClient +http://www.linkedin.com)',
        'Pinterest/0.2 (+http://www.pinterest.com/bot.html)',
        'Mozilla/5.0 (compatible; SeznamBot/4.0; +https://o-seznam.cz/napoveda/vyhledavani/en/seznambot-crawler/)',
        // Makineler: aktarım uygulaması (OkHttp), Java, curl, izleme
        'okhttp/5.3.2', 'Java-http-client/17.0.12', 'Java/17.0.12', 'curl/8.5.0', 'PHP/8.2', 'Wget/1.21',
        'Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)', 'Mozilla/5.0 (compatible; cron-job.org/1.2; +https://cron-job.org/en/faq/)',
        '',
    ];
    foreach ($must_allow as $ua) {
        foreach (['/', '/kitap/nutuk', '/cover.php?f=a.jpg'] as $uri) {
            check(!$blocked($uri, $ua), 'Allowed: ' . ($ua === '' ? '(empty UA)' : substr($ua, 0, 60)) . " on $uri");
        }
    }
    // Muaf yollar: engelli bot bile buralarda 403 almaz (aktarım uygulaması, yer imi, PayTR, robots.txt)
    foreach (['/robots.txt', '/robots.php', '/api/nkapp/login', '/api/blog_cron.php', '/nk/api.php', '/nk/aktar.js', '/paytr_callback.php'] as $uri) {
        check(!$blocked($uri, 'Mozilla/5.0 (compatible; Bytespider)'), "Exempt path not blocked: $uri");
    }

    // --- robots.txt: aynı botlar için Disallow: / grubu; genel kurallar ve Sitemap satırı duruyor ---
    $robots = file_get_contents(__DIR__ . '/../robots.txt');
    preg_match_all('~^User-agent:\s*(\S+)\s*$~mi', $robots, $agents);
    foreach (['Bytespider', 'PetalBot', 'GeedoShopProductFinder', 'meta-webindexer', 'meta-externalagent', 'AhrefsBot', 'GPTBot', 'ClaudeBot', 'Baiduspider'] as $b) {
        check(in_array($b, $agents[1], true), "robots.txt has a group for $b");
    }
    foreach ($agents[1] as $a) {
        if ($a === '*') continue;
        $sample = $a === 'Sogou' ? 'Sogou web spider/4.0' : $a; // robots.txt'de ürün adı, .htaccess'te "Sogou ... spider" (Sogou tarayıcısı engellenmesin)
        check(preg_match($ua_re, $sample) === 1, "robots.txt group $a is also blocked by .htaccess (lists in sync)");
        check(preg_match('~google|bing|yandex|duckduck|applebot|facebookexternalhit|twitter|whatsapp|telegram|slack|linkedin|pinterest~i', $a) === 0, "robots.txt does not disallow a protected bot: $a");
    }
    check(preg_match('~User-agent: Baiduspider\s*\nDisallow: /\s*\n~', $robots) === 1, 'Blocklist group ends with Disallow: /');
    check(preg_match('~^Sitemap: https?://\S+/sitemap\.xml$~m', $robots) === 1, 'Sitemap line kept (robots.php rewrites it)');
    check(strpos($robots, "Disallow: /*?page=") === false && strpos($robots, "Disallow: /kategori") === false && strpos($robots, "Disallow: /kitap") === false, 'Canonical pages (/kitap, /kategori, ?page=) are not disallowed');
    check(strpos($robots, "Disallow: /api/") !== false && strpos($robots, "Disallow: /*?q=") !== false, 'Existing rules for everyone else are kept');

    // --- _bot.php: bilinen bot tanıma ---
    $n_browsers = 14; // $must_allow listesinin ilk 14 öğesi gerçek tarayıcı
    foreach ($must_block as $ua) check(nk_is_crawler($ua), 'nk_is_crawler: ' . substr($ua, 0, 50));
    foreach (array_slice($must_allow, $n_browsers) as $ua) check(nk_is_crawler($ua) || in_array($ua, ['okhttp/5.3.2', 'Java-http-client/17.0.12', 'Java/17.0.12', 'curl/8.5.0', 'PHP/8.2', 'Wget/1.21'], true), 'nk_is_crawler (search/preview/monitor bots): ' . ($ua === '' ? '(empty UA)' : substr($ua, 0, 50)));
    foreach (array_slice($must_allow, 0, $n_browsers) as $ua) check(!nk_is_crawler($ua), 'Real browser is not a crawler: ' . substr($ua, 0, 70));

    // --- Oturum atlama kararı: yalnızca GET/HEAD + çerezsiz + herkese açık sayfa + bot ---
    $gb = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    $chrome = $must_allow[0];
    check(nk_skip_session_for_bot('GET', '/detail.php', [], 'PHPSESSID', $gb), 'Googlebot GET /detail.php: no session');
    check(nk_skip_session_for_bot('HEAD', '/category.php', [], 'PHPSESSID', $gb), 'Googlebot HEAD /category.php: no session');
    check(nk_skip_session_for_bot('get', '/404.php', [], 'PHPSESSID', 'Mozilla/5.0 (compatible; GeedoShopProductFinder)'), 'Bot on 404 page: no session');
    check(!nk_skip_session_for_bot('GET', '/index.php', [], 'PHPSESSID', ''), 'Empty UA (stripped by proxy/extension) still gets a session');
    check(!nk_skip_session_for_bot('GET', '/detail.php', [], 'PHPSESSID', 'Mozilla/5.0 (X11) Foo/1.0 +https://example.com'), 'Generic http:// UA still gets a session (only named bots skip)');
    check(nk_is_crawler('') && nk_is_crawler('Foo/1.0 (+https://example.com)'), 'Empty / http:// UA still counted as bot for analytics');
    check(!nk_skip_session_for_bot('POST', '/detail.php', [], 'PHPSESSID', $gb), 'POST always gets a session');
    check(!nk_skip_session_for_bot('GET', '/detail.php', ['PHPSESSID' => 'abc'], 'PHPSESSID', $gb), 'Request with a session cookie always gets a session');
    check(!nk_skip_session_for_bot('GET', '/detail.php', [], 'PHPSESSID', $chrome), 'Real browser always gets a session');
    foreach (['/admin/index.php', '/satici/index.php', '/hesap.php', '/checkout.php', '/cart_quote.php', '/contact.php', '/soru.php', '/track.php', '/siparis-takip.php', '/blog-yazi-gonder.php', '/blog-puanlarim.php', '/blog-yaz-kazan.php', '/recommend.php', '/api/nkapp/index.php', '/nk/api.php', '/paytr_callback.php', '/x/detail.php', ''] as $s) {
        check(!nk_skip_session_for_bot('GET', $s, [], 'PHPSESSID', $gb), "Session never skipped on $s");
    }

    // --- _img_serve.php: önbellek kararları ---
    $root = sys_get_temp_dir() . '/bot-block-test-' . bin2hex(random_bytes(6));
    putenv('UPLOAD_DIR'); putenv('SQLITE_PATH=' . $root . '/db/t.db');
    check(nk_upload_dir() === $root . '/db/uploads', 'nk_upload_dir: next to SQLITE_PATH when UPLOAD_DIR unset');
    putenv('UPLOAD_DIR=' . $root . '/up');
    check(nk_upload_dir() === $root . '/up', 'nk_upload_dir: UPLOAD_DIR env wins');
    putenv('UPLOAD_DIR'); putenv('SQLITE_PATH');
    check(nk_upload_dir() === realpath(__DIR__ . '/..') . '/uploads', 'nk_upload_dir: project uploads/ fallback');

    $et = nk_img_etag(1234, 1700000000);
    check($et === '"4d2-6553f100"', 'ETag from size + mtime');
    check(nk_img_not_modified($et, 1700000000, $et, ''), '304 on matching If-None-Match');
    check(nk_img_not_modified($et, 1700000000, 'W/' . $et, ''), '304 on weak If-None-Match');
    check(nk_img_not_modified($et, 1700000000, '"x", ' . $et, ''), '304 when one of several ETags matches');
    check(nk_img_not_modified($et, 1700000000, '*', ''), '304 on If-None-Match: *');
    check(!nk_img_not_modified($et, 1700000000, '"other"', gmdate('D, d M Y H:i:s', 1800000000) . ' GMT'), 'If-None-Match mismatch wins over If-Modified-Since');
    check(nk_img_not_modified($et, 1700000000, '', gmdate('D, d M Y H:i:s', 1700000000) . ' GMT'), '304 when If-Modified-Since equals mtime');
    check(!nk_img_not_modified($et, 1700000001, '', gmdate('D, d M Y H:i:s', 1700000000) . ' GMT'), '200 when file is newer than If-Modified-Since');
    check(!nk_img_not_modified($et, 1700000000, '', 'garbage'), '200 on unparsable If-Modified-Since');
    check(!nk_img_not_modified($et, 1700000000, '', ''), '200 without conditional headers');

    // cover.php config.php'yi (veritabanı + oturum) yüklememeli
    $cover = file_get_contents(__DIR__ . '/../cover.php');
    check(strpos($cover, "config.php';") === false && strpos($cover, 'session_start') === false, 'cover.php does not load config.php or start a session');
    check(strpos($cover, 'nk_send_image(') !== false && strpos(file_get_contents(__DIR__ . '/../blog_img.php'), 'nk_send_image(') !== false, 'cover.php and blog_img.php use nk_send_image');
    check(strpos(file_get_contents(__DIR__ . '/../blog_img.php'), "define('NK_NO_SESSION', true)") !== false, 'blog_img.php starts no session');

    echo "ALL PASS\n";
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    exit(1);
}
