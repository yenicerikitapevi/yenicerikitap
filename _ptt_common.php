<?php
/** PTT ortak barkod: yalnızca bu sözleşmeye bağlı pazaryeri paketleri. */
function ptt_marketplaces(): array {
    return ['trendyol'=>['Trendyol','12','734'], 'hepsiburada'=>['Hepsiburada','13','624'],
            'n11'=>['N11','14','11'], 'pazarama'=>['Pazarama','16','PZ']];
}
function ptt_endpoint(string $mode): string {
    $paths = ['test'=>'PttVeriYuklemeTest', 'live'=>'PttVeriYukleme'];
    if (!isset($paths[$mode])) throw new InvalidArgumentException('PTT ortamı kapalı.');
    return 'https://pttws.ptt.gov.tr/'.$paths[$mode].'/services/Sorgu';
}
function ptt_barcode(string $base): string {
    if (!preg_match('/^27[0-9]{10}$/D', $base)) throw new InvalidArgumentException('12 haneli PTT barkodu geçersiz.');
    $sum=0;
    for($i=0;$i<12;$i++) $sum+=(int)$base[$i]*($i%2===0?1:3);
    return $base.((10-$sum%10)%10);
}
function ptt_validate(array $input): array {
    $out=[];
    $lengths=['market'=>[2,20], 'reference'=>[3,100], 'recipient'=>[5,100], 'address'=>[5,255],
              'city'=>[3,100], 'district'=>[3,100], 'contents'=>[0,120]];
    foreach ($lengths as $key=>[$min,$max]) {
        $v=$input[$key]??'';
        if (!is_string($v) || strlen($v)>$max*4 || !preg_match('//u',$v)) throw new InvalidArgumentException('Geçersiz giriş.');
        $v=trim($v);
        if (preg_match('/[\x00-\x1f\x7f]/u',$v) || mb_strlen($v,'UTF-8')<$min || mb_strlen($v,'UTF-8')>$max) {
            throw new InvalidArgumentException('Zorunlu alanları ve alan uzunluklarını kontrol edin.');
        }
        $out[$key]=$v;
    }
    $out['reference']=strtoupper($out['reference']);
    $market=ptt_marketplaces()[$out['market']]??null;
    if (!$market || !preg_match('/^[A-Z0-9-]+$/D',$out['reference']) || !str_starts_with($out['reference'],$market[2])) {
        throw new InvalidArgumentException('Pazaryeri kargo kodu beklenen biçimde değil.');
    }
    return $out;
}
function ptt_settings(): ?array {
    $mode=getenv('PTT_COMMON_MODE')?:'';
    if (!in_array($mode,['test','live'],true)) return null;
    $scope='PTT_COMMON_'.strtoupper($mode).'_';
    $get=static fn(string $key)=>(string)getenv($scope.$key);
    $c=['mode'=>$mode,'id'=>$get('CUSTOMER_ID'),'password'=>$get('PASSWORD'),'start'=>$get('BARCODE_START'),
        'end'=>$get('BARCODE_END'),'sender'=>$get('SENDER')];
    if (!preg_match('/^[0-9]{9,10}$/D',$c['id']) || $c['password']==='' || trim($c['sender'])==='') return null;
    try { ptt_barcode($c['start']); ptt_barcode($c['end']); } catch (InvalidArgumentException $e) { return null; }
    if (strcmp($c['start'],$c['end'])>0 || !function_exists('curl_init') || !class_exists('DOMDocument') || !function_exists('mb_strlen')) return null;
    return $c;
}
function ptt_xml(array $c,array $p,string $barcode,string $file): string {
    $market=ptt_marketplaces()[$p['market']];
    $xml=static fn(string $v)=>htmlspecialchars($v,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $tags=static function(array $fields) use ($xml): string {
        $s='';
        foreach ($fields as $k=>$v) $s.='<xsd:'.$k.'>'.$xml($v).'</xsd:'.$k.'>';
        return $s;
    };
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:kab="http://kabul.ptt.gov.tr" xmlns:xsd="http://kabul.ptt.gov.tr/xsd">'
        .'<soapenv:Header/><soapenv:Body><kab:kabulEkle2><kab:input><xsd:dongu>'
        .$tags(['aAdres'=>$p['address'],'aliciAdi'=>$p['recipient'],'aliciIlAdi'=>$p['city'],'aliciIlceAdi'=>$p['district'],
                'barkodNo'=>$barcode,'mp_id'=>$market[1],'musteriReferansNo'=>$p['reference']])
        .'</xsd:dongu>'.$tags(['dosyaAdi'=>$file,'gonderiTip'=>'NORMAL','gonderiTur'=>'KARGO','kullanici'=>'PttWs',
                              'musteriId'=>$c['id'],'sifre'=>$c['password']])
        .'</kab:input></kab:kabulEkle2></soapenv:Body></soapenv:Envelope>';
}
function ptt_result(string $body,string $barcode): string {
    if (strlen($body)>65536 || stripos($body,'<!DOCTYPE')!==false) return 'unknown';
    $doc=new DOMDocument();
    if (!$doc->loadXML($body,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return 'unknown';
    $x=new DOMXPath($doc);
    $x->registerNamespace('soap','http://schemas.xmlsoap.org/soap/envelope/');
    $x->registerNamespace('ptt','http://kabul.ptt.gov.tr');
    $x->registerNamespace('data','http://kabul.ptt.gov.tr/xsd');
    $q='/soap:Envelope/soap:Body/ptt:kabulEkle2Response/ptt:return';
    if ($x->query($q)->length!==1) return 'unknown';
    $get=static fn(string $p)=>trim((string)$x->evaluate('string('.$q.'/'.$p.')'));
    $outer=$get('data:hataKodu');
    if ($x->query($q.'/data:dongu')->length!==1) return 'unknown';
    $code=$get('data:dongu/data:donguHataKodu');
    $ok=strtolower($get('data:dongu/data:donguSonuc'));
    if ($get('data:dongu/data:barkod')!==$barcode || !preg_match('/^-?\d+$/D',$outer) || !preg_match('/^-?\d+$/D',$code)) return 'unknown';
    if ($outer==='1' && $code==='1' && in_array($ok,['true','1'],true)) return 'accepted';
    if ($code!=='1' && in_array($ok,['false','0'],true)) return 'rejected';
    return 'unknown';
}
function ptt_send(array $c,array $p,string $barcode,string $file): string {
    $h=curl_init(ptt_endpoint($c['mode']));
    $body='';
    curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>ptt_xml($c,$p,$barcode,$file),
        CURLOPT_HTTPHEADER=>['Content-Type: text/xml; charset=utf-8','SOAPAction: "urn:kabulEkle2"'],
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($curl,string $part) use (&$body): int {
            if (strlen($body)+strlen($part)>65536) return 0;
            $body.=$part; return strlen($part);
        }]);
    $ok=curl_exec($h);
    $http=curl_getinfo($h,CURLINFO_RESPONSE_CODE);
    curl_close($h);
    return $ok && $http===200 ? ptt_result($body,$barcode) : 'unknown';
}
function ptt_schema(PDO $db): void {
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $db->exec("CREATE TABLE IF NOT EXISTS ptt_common_packages (
        scope VARCHAR(4) NOT NULL, market VARCHAR(20) NOT NULL, reference VARCHAR(100) NOT NULL,
        barcode CHAR(13) NOT NULL, file_name VARCHAR(50) NOT NULL, status VARCHAR(12) NOT NULL,
        label_json TEXT, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(scope,market,reference), UNIQUE(scope,barcode)
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
}
function ptt_existing(PDO $db,string $mode,string $market,string $reference): ?array {
    $s=$db->prepare('SELECT barcode,status,label_json FROM ptt_common_packages WHERE scope=? AND market=? AND reference=?');
    $s->execute([$mode,$market,$reference]);
    return $s->fetch(PDO::FETCH_ASSOC)?:null;
}
/** Rezervasyon, dış çağrıdan önce kalıcıdır. Bilinmeyen sonuçta barkod yeniden kullanılmaz. */
function ptt_reserve(PDO $db,array $cfg,array $p): array {
    for($i=0;$i<8;$i++) {
        if (ptt_existing($db,$cfg['mode'],$p['market'],$p['reference'])) {
            throw new DomainException('Bu kargo kodu daha önce işlendi. Yeniden gönderilmedi.');
        }
        $q=$db->prepare('SELECT MAX(barcode) FROM ptt_common_packages WHERE scope=? AND barcode>=? AND barcode<=?');
        $q->execute([$cfg['mode'],$cfg['start'].'0',$cfg['end'].'9']);
        $last=$q->fetchColumn();
        $q->closeCursor();
        $base=$cfg['start'];
        if ($last) {
            $digits=str_split(substr((string)$last,0,12));
            for($j=11;$j>=0;$j--) {
                if ($digits[$j]!=='9') { $digits[$j]=(string)((int)$digits[$j]+1); break; }
                $digits[$j]='0';
            }
            $base=implode('',$digits);
        }
        if (strcmp($base,$cfg['start'])<0 || strcmp($base,$cfg['end'])>0) throw new DomainException('Tanımlı barkod aralığı tükendi.');
        $barcode=ptt_barcode($base);
        $file='KE-'.bin2hex(random_bytes(16));
        try {
            $s=$db->prepare('INSERT INTO ptt_common_packages(scope,market,reference,barcode,file_name,status) VALUES (?,?,?,?,?,?)');
            $s->execute([$cfg['mode'],$p['market'],$p['reference'],$barcode,$file,'pending']);
            return [$barcode,$file];
        } catch (PDOException $e) {
            if ((string)$e->getCode()!=='23000') throw $e;
        }
    }
    throw new DomainException('Barkod ayrılmadı. Sipariş durumunu kontrol edin.');
}
function ptt_dispatch(PDO $db,array $cfg,array $p,?callable $transport=null): string {
    [$barcode,$file]=ptt_reserve($db,$cfg,$p);
    try { $status=($transport??'ptt_send')($cfg,$p,$barcode,$file); }
    catch (Throwable $e) { $status='unknown'; }
    if (!in_array($status,['accepted','rejected','unknown'],true)) $status='unknown';
    $label=null;
    if ($status==='accepted') {
        $p['sender']=$cfg['sender']; $label=json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }
    $s=$db->prepare('UPDATE ptt_common_packages SET status=?,label_json=? WHERE scope=? AND barcode=? AND status=?');
    $s->execute([$status,$label,$cfg['mode'],$barcode,'pending']);
    return $barcode;
}
