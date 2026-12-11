<?php
/**
 * YÖNETİCİ ŞİFREMİ UNUTTUM: kayıtlı e-postaya 1 saat geçerli şifre yenileme bağlantısı (bkz. _pw_reset.php)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../_pw_reset.php';

pw_reset_page('admin');
