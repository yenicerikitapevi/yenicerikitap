<?php
/**
 * /robots.txt (.htaccess ile buraya yönlenir): robots.txt dosyasının aynısı, yalnızca "Sitemap:" satırı geçerli kanonik
 * adresle (CANONICAL_URL; Site Ayarları'ndaki eski adres yönlendirmesine göre yenicerikitabevi.com ya da kitaplarinefendisi.com).
 */
define('NK_NO_SESSION', true); // tarayıcı botları için oturum açılmaz
require_once __DIR__ . '/config.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$robots = (string)@file_get_contents(__DIR__ . '/robots.txt');
echo preg_replace('/^Sitemap:.*$/mi', 'Sitemap: ' . CANONICAL_URL . '/sitemap.xml', $robots);
