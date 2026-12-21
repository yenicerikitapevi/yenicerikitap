<?php
require_once __DIR__.'/../_ptt_common.php';
function check($b,$message): void { if (!$b) throw new RuntimeException($message); }
function expect(callable $call,string $class): void {
    try { $call(); } catch (Throwable $e) { if ($e instanceof $class) return; throw $e; }
    throw new RuntimeException('Beklenen hata: '.$class);
}
function sample(string $market='trendyol',string $ref='73400000000001'): array {
    return ptt_validate(['market'=>$market,'reference'=>$ref,'recipient'=>'Örnek & Alıcı',
        'address'=>'Örnek <Sokak> No 1','city'=>'Ankara','district'=>'Çankaya','contents'=>'Kitap']);
}
function response(string $barcode,string $row='1',string $son='true',string $global='1'): string {
    return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
       .'<p:kabulEkle2Response xmlns:p="http://kabul.ptt.gov.tr" xmlns:d="http://kabul.ptt.gov.tr/xsd"><p:return>'
       .'<d:dongu><d:barkod>'.$barcode.'</d:barkod><d:donguHataKodu>'.$row.'</d:donguHataKodu><d:donguSonuc>'.$son
       .'</d:donguSonuc></d:dongu><d:hataKodu>'.$global.'</d:hataKodu></p:return></p:kabulEkle2Response></s:Body></s:Envelope>';
}
check(ptt_barcode('275036569845')==='2750365698456','PTT hesaplama örneği');
expect(fn()=>ptt_barcode('123'),InvalidArgumentException::class);
expect(fn()=>sample('n11','73400000000001'),InvalidArgumentException::class);
expect(fn()=>ptt_validate(array_merge(sample(),['address'=>str_repeat('a',256)])),InvalidArgumentException::class);
expect(fn()=>ptt_validate(array_merge(sample(),['reference'=>['7340']])),InvalidArgumentException::class);
expect(fn()=>ptt_endpoint('off'),InvalidArgumentException::class);
check(str_contains(ptt_endpoint('test'),'/PttVeriYuklemeTest/'),'test endpoint');
check(!str_contains(ptt_endpoint('live'),'/PttVeriYuklemeTest/'),'live endpoint');
$cfg=['mode'=>'test','id'=>'100000000','password'=>'synthetic & demo','start'=>'270000000001','end'=>'270000000002','sender'=>'Örnek Gönderici'];
$code=ptt_barcode($cfg['start']);
foreach (['trendyol'=>['734101','12'],'hepsiburada'=>['624101','13'],'n11'=>['110101','14'],'pazarama'=>['PZ101','16']] as $key=>[$ref,$id]) {
    $xml=ptt_xml($cfg,sample($key,$ref),$code,'TEST-1');
    $doc=new DOMDocument();
    check($doc->loadXML($xml),'JSON değil geçerli XML');
    check(str_contains($xml,'<xsd:mp_id>'.$id.'</xsd:mp_id>'),'pazaryeri eşlemesi');
    check(str_contains($xml,'<xsd:musteriReferansNo>'.$ref.'</xsd:musteriReferansNo>'),'referans');
    check(str_contains($xml,'Örnek &amp; Alıcı') && str_contains($xml,'&lt;Sokak&gt;') && str_contains($xml,'synthetic &amp; demo'),'XML kaçışları');
}
check(ptt_result(response($code),$code)==='accepted','PTT onayı');
check(ptt_result(response($code,'5','false'),$code)==='rejected','PTT reddi');
check(ptt_result(response($code,'1','false'),$code)==='unknown','çelişkili yanıt');
check(ptt_result(response($code),ptt_barcode($cfg['end']))==='unknown','başka barkoda ait yanıt');
check(ptt_result('<not-soap/>',$code)==='unknown','SOAP dışı yanıt');
check(ptt_result('<!DOCTYPE a [<!ENTITY b "x">]><a>&b;</a>',$code)==='unknown','DTD reddi');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
ptt_schema($db);
$calls=0;
$mock=static function($cfg,$p,$barcode,$file) use (&$calls) {
    $calls++;check((bool)preg_match('/^KE-[0-9a-f]{32}$/D',$file),'dosya referansı');return 'accepted';
};
check(ptt_dispatch($db,$cfg,sample(),$mock)===$code,'ilk barkod');
check($calls===1 && ptt_existing($db,'test','trendyol','73400000000001')['status']==='accepted','onay kayıtlı');
expect(fn()=>ptt_dispatch($db,$cfg,sample(),$mock),DomainException::class);
check($calls===1,'tekrar PTT çağrısı yok');
check(ptt_dispatch($db,$cfg,sample('trendyol','73400000000002'),fn()=>throw new RuntimeException('network'))===ptt_barcode($cfg['end']),'ikinci barkod');
check(ptt_existing($db,'test','trendyol','73400000000002')['status']==='unknown','ağ hatası belirsiz');
check(ptt_existing($db,'test','trendyol','73400000000002')['label_json']===null,'belirsiz paketin etiketi yok');
expect(fn()=>ptt_dispatch($db,$cfg,sample('trendyol','73400000000003'),$mock),DomainException::class);
check(ptt_existing($db,'live','trendyol','73400000000001')===null,'ortamlar ayrık');
echo "PTT ortak barkod: doğrulama, SOAP, rezervasyon ve tekrar engeli testleri başarılı.\n";
