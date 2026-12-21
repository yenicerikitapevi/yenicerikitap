<?php
/** Kitapların Efendisi / PTT ortak barkod. Yalnızca yönetici. */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../_ptt_common.php';
auth_check('admin');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$cfg=ptt_settings();
$token=$_SESSION['ptt_common_csrf']??'';
if (!$token) $token=$_SESSION['ptt_common_csrf']=bin2hex(random_bytes(32));
$error=''; $notice=''; $label=null; $barcode='';
try {
    if ($cfg) ptt_schema($pdo);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!is_string($_POST['_csrf']??null) || !hash_equals($token,$_POST['_csrf'])) {
            http_response_code(403); throw new DomainException('Oturum doğrulanamadı. Sayfayı yenileyin.');
        }
        if (!$cfg) throw new DomainException('PTT entegrasyonu henüz etkin değil.');
        $action=$_POST['_action']??'';
        $ref=$_POST['reference']??'';
        $market=$_POST['market']??'';
        if (!is_string($market) || !isset(ptt_marketplaces()[$market]) || !is_string($ref) || strlen($ref)>100
            || !preg_match('/^[A-Za-z0-9-]+$/D',trim($ref))) throw new DomainException('Pazaryeri ve kargo kodunu kontrol edin.');
        $ref=strtoupper(trim($ref));
        if ($action==='dispatch') {
            $input=['market'=>$market,'reference'=>$ref];
            if ($cfg['mode']==='test') {
                $input+=['recipient'=>'Örnek Alıcı','address'=>'Örnek Mahalle, Deneme Sokak No 1',
                         'city'=>'Ankara','district'=>'Çankaya','contents'=>'Test kitabı'];
            } else {
                foreach (['recipient','address','city','district','contents'] as $k) $input[$k]=$_POST[$k]??'';
            }
            $p=ptt_validate($input);
            session_write_close();
            ptt_dispatch($pdo,$cfg,$p);
        } elseif ($action!=='lookup') {
            http_response_code(400); throw new DomainException('İşlem tanınmadı.');
        }
        $row=ptt_existing($pdo,$cfg['mode'],$market,$ref);
        if (!$row) throw new DomainException('Bu ortamda bu kargo kodu bulunamadı.');
        $barcode=$row['barcode'];
        $messages=['accepted'=>'PTT kaydı onaylandı. Bu onay fiziksel kargo kabulü değildir.',
                   'rejected'=>'PTT paketi reddetti. Bu barkodu tekrar kullanmayın.',
                   'unknown'=>'PTT sonucu doğrulanamadı. Yeniden göndermeden önce PTT’de kontrol edin.',
                   'pending'=>'İşlem sürüyor veya sonucu belirsiz. Yeniden göndermeden önce PTT’de kontrol edin.'];
        $notice=$messages[$row['status']]??$messages['unknown'];
        if ($row['status']==='accepted' && is_string($row['label_json'])) {
            $label=json_decode($row['label_json'],true,512,JSON_THROW_ON_ERROR);
        } elseif ($row['status']==='accepted') {
            $notice='PTT onayı mevcut. Bu kaydın etiket bilgileri saklanmıyor.';
        }
    }
} catch (DomainException|InvalidArgumentException $e) { $error=$e->getMessage(); }
catch (Throwable $e) { $error='İşlem doğrulanamadı. Tekrar göndermeden önce kargo koduyla durum sorgulayın.'; }
?><!doctype html>
<html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>PTT Ortak Barkod | Yönetim</title>
<style>
*{box-sizing:border-box}body{font:16px system-ui,sans-serif;color:#1b2430;margin:24px auto;padding:0 16px;max-width:860px}
a{color:#17468a} form{display:grid;gap:12px;padding:16px;border:1px solid #ccd4df;border-radius:8px;margin:16px 0}
label{display:grid;gap:4px}input,select,button{padding:8px;font:inherit} button{width:max-content}
.panel{padding:12px;background:#eef3fc;border-radius:6px}.error{color:#9d1d27}
.label{width:100mm;min-height:100mm;padding:5mm;border:1px solid #222;font:12pt system-ui;overflow-wrap:anywhere}
.label p{margin:0 0 2mm}.label svg{display:block;width:100%;height:24mm;margin:3mm 0 1mm}.barcode{text-align:center;letter-spacing:.12em}
@media(max-width:440px){.label{max-width:100%}} @media print{@page{size:A4;margin:10mm}body{max-width:none;margin:0;padding:0}body>main>*:not(.label){display:none!important}.label{width:100mm;max-width:none;break-inside:avoid}}
</style></head><body><main><p><a href="index.php?p=Orders">Sipariş operasyonlarına dön</a></p>
<h1>PTT Ortak Barkod</h1><p>Bu bölüm doğrudan site satışlarına değil, desteklenen pazaryerleri üzerinden gelen paketlere ayrılmıştır.</p>
<?php if ($error): ?><p role="alert" class="error"><?=e($error)?></p><?php endif ?>
<?php if ($notice): ?><p role="status" class="panel"><?=e($notice)?> <?=e($barcode)?></p><?php endif ?>
<?php if (!$cfg): ?><p class="panel">Entegrasyon kapalı. Sunucuda PTT ortamı ve hesap bilgileri yapılandırılmadan veri gönderilmez.</p>
<?php else: ?>
<p class="panel"><strong><?= $cfg['mode']==='test'?'TEST ORTAMI':'CANLI ORTAM' ?></strong>
<?= $cfg['mode']==='test'?'Yalnızca örnek alıcı ve örnek teslimat adresi gönderilir.':'Gönder düğmesi kargo verisini PTT’ye iletir.' ?></p>
<form method="post" autocomplete="off">
<input type="hidden" name="_csrf" value="<?=e($token)?>"><input type="hidden" name="_action" value="dispatch">
<label>Pazaryeri<select name="market"><?php foreach(ptt_marketplaces() as $k=>$v): ?><option value="<?=e($k)?>"><?=e($v[0])?></option><?php endforeach ?></select></label>
<label>Pazaryeri kargo kodu<input name="reference" required maxlength="100"></label>
<?php if ($cfg['mode']==='live'): ?>
<label>Alıcı adı<input name="recipient" required maxlength="100"></label>
<label>Teslimat adresi (fatura adresi değil)<input name="address" required maxlength="255"></label>
<label>İl<input name="city" required maxlength="100"></label><label>İlçe<input name="district" required maxlength="100"></label>
<label>Paket içeriği (etiket için)<input name="contents" maxlength="120"></label>
<?php endif ?>
<button type="submit"><?= $cfg['mode']==='test'?'Örnek veriyi PTT test servisine gönder':'Paketi PTT’ye gönder' ?></button>
</form>
<form method="post" autocomplete="off">
<input type="hidden" name="_csrf" value="<?=e($token)?>"><input type="hidden" name="_action" value="lookup">
<label>Pazaryeri<select name="market"><?php foreach(ptt_marketplaces() as $k=>$v): ?><option value="<?=e($k)?>"><?=e($v[0])?></option><?php endforeach ?></select></label>
<label>Pazaryeri kargo kodu<input name="reference" required maxlength="100"></label><button type="submit">Durumu ve etiketi getir</button>
</form>
<?php endif ?>
<?php if ($label): ?>
<p>Yazdırırken gerçek boyut (%100) seçin.</p>
<section class="label" aria-label="PTT ortak kargo etiketi">
<?php if ($cfg['mode']==='test'): ?><p><strong>TEST • KARGO KABULÜNDE KULLANILMAZ</strong></p><?php endif ?>
<p><strong>Gönderici:</strong> <?=e($label['sender'])?></p>
<p><strong><?=e(ptt_marketplaces()[$label['market']][0])?> kargo kodu:</strong> <?=e($label['reference'])?></p>
<p><strong>Alıcı:</strong> <?=e($label['recipient'])?></p><p><strong>Teslimat adresi:</strong> <?=e($label['address'])?></p>
<p><?=e($label['district'])?> / <?=e($label['city'])?></p>
<p><strong>PTT BARKODU</strong></p><?=label_barcode_svg($barcode)?><p class="barcode"><?=e($barcode)?></p>
<?php if ($label['contents']!==''): ?><p><strong>İçerik:</strong> <?=e($label['contents'])?></p><?php endif ?>
</section><?php endif ?></main></body></html>
