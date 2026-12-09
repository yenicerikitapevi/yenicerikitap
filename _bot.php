<?php
/**
 * TARAYICI BOT (CRAWLER) TANIMA — hafif, veritabanı gerektirmez (config.php en başta yükler; testi: tests/bot_block_test.php)
 *
 * Amaç: bilinen arama motoru / önizleme / tarama botlarının vitrin sayfalarında PHP oturumu (session dosyası + Set-Cookie)
 * açmasını ve ziyaret istatistiği (analytics_events) yazmasını önlemek. Botlar ENGELLENMEZ, sayfa aynen gösterilir.
 * İstenmeyen botların 403 ile engellenmesi ayrı yerdedir: .htaccess ("İstenmeyen tarayıcı botları") — PHP hiç çalışmaz.
 *
 * Dikkat: liste bilerek "bot" / "spider" gibi tek başına genel kelimeler içermez (ör. CUBOT marka Android telefonlar,
 * Telegram uygulama içi tarayıcısı "Telegram-Android" yazar). Gerçek bir insanın tarayıcısı burada eşleşirse oturumu
 * açılmaz ve formları (CSRF jetonu) çalışmaz; bu yüzden aşağıdaki ek koşullar da aranır (nk_skip_session_for_bot).
 */

// Bilinen bot imzaları (büyük/küçük harf duyarsız): yalnızca botların ÖZEL adları.
const NK_CRAWLER_NAMES_RE = '~googlebot|google-inspectiontool|googleother|storebot-google|adsbot-google|mediapartners-google'
    . '|apis-google|feedfetcher-google|google-read-aloud|google-site-verification|bingbot|msnbot|bingpreview|adidxbot'
    . '|yandex(?:bot|images|mobilebot|metrika|direct|accessibilitybot|renderresourcesbot)|duckduckbot|duckassistbot'
    . '|applebot|baiduspider|petalbot|aspiegelbot|bytespider|sogou.{0,12}spider|yisouspider|seznambot|qwantify|qwantbot'
    . '|ia_archiver|archive\.org_bot|facebookexternalhit|facebookcatalog|meta-externalagent|meta-externalfetcher'
    . '|meta-webindexer|twitterbot|whatsapp/|telegrambot|slackbot|slack-imgproxy|linkedinbot|pinterestbot|pinterest/0\.'
    . '|discordbot|skypeuripreview|redditbot|embedly|vkshare|ahrefsbot|semrushbot|mj12bot|dotbot|blexbot|dataforseobot'
    . '|serpstatbot|barkrowler|amazonbot|ccbot|gptbot|chatgpt-user|oai-searchbot|claudebot|claude-user|anthropic-ai'
    . '|perplexitybot|diffbot|imagesiftbot|omgili|timpibot|geedobot|geedoshopproductfinder|uptimerobot|statuscake'
    . '|pingdom|site24x7|betteruptime|cron-job\.org|lighthouse|headlesschrome~i';

/**
 * UA bilinen bir botun özel adını içeriyor mu? (oturum atlama kararı YALNIZCA buna bakar)
 */
function nk_is_named_crawler($ua) {
    return preg_match(NK_CRAWLER_NAMES_RE, (string)$ua) === 1;
}

/**
 * Bu User-Agent bir bot mu? (istatistik için) Özel adlara ek olarak boş UA ve UA içinde http(s):// adresi de bot sayılır
 * (botların neredeyse hepsi "(compatible; XBot/1.0; +http://...)" yazar). Bu iki geniş koşul oturum kararında
 * KULLANILMAZ: UA'sı gizlilik eklentisi / vekil sunucu tarafından silinmiş gerçek bir müşterinin oturumu (ve soru
 * formunun jetonu) bozulmasın.
 */
function nk_is_crawler($ua) {
    $ua = (string)$ua;
    return trim($ua) === '' || nk_is_named_crawler($ua) || preg_match('~https?://~i', $ua) === 1;
}

/**
 * Bu istekte PHP oturumu açılmasın mı? Yalnızca şu koşulların HEPSİ doğruysa true:
 *  - GET/HEAD isteği (POST hiçbir zaman: giriş, sepet, sipariş, form gönderimi oturumla çalışır),
 *  - istekte oturum çerezi yok (giriş yapmış ya da sepeti olan bir ziyaretçi asla etkilenmez),
 *  - çalışan dosya sitenin kökündeki herkese açık vitrin sayfalarından biri (admin/, satici/, hesap, ödeme, sepet,
 *    giriş, api/, nk/ vb. listede yok; .htaccess yeniden yazmasından sonraki gerçek dosya adına bakılır),
 *  - User-Agent bilinen bir botun özel adını içeriyor (nk_is_named_crawler; boş UA ya da yalnızca http:// adresi yetmez).
 */
const NK_BOT_NO_SESSION_SCRIPTS = [
    '/index.php', '/detail.php', '/category.php', '/yazar.php', '/magaza.php', '/legal.php', '/legacy.php', '/404.php',
    '/blog.php', '/blog-yazi.php', '/blog-rss.php', '/sitemap.php',
];
function nk_skip_session_for_bot($method, $script_name, array $cookies, $session_cookie_name, $ua) {
    if (!in_array(strtoupper((string)$method), ['GET', 'HEAD'], true)) return false;
    if (isset($cookies[$session_cookie_name]) && $cookies[$session_cookie_name] !== '') return false;
    if (!in_array((string)$script_name, NK_BOT_NO_SESSION_SCRIPTS, true)) return false;
    return nk_is_named_crawler($ua);
}
