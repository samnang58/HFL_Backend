<?php

// Synthetic-only direct test; never include in a deployed image.
use App\Support\{YangChengQueryDraft,YangChengPhotoDraft};
use Illuminate\Support\Facades\{Http,Storage,DB};

require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function checkQuery(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function rejectedQuery(callable $f,string $label): void {
    try { $f(); } catch (Throwable) { checkQuery(true,$label); return; }
    throw new RuntimeException('FAIL '.$label);
}
checkQuery(app()->environment('testing') && getenv('HFL_YC_SYNTHETIC_TEST')==='yes'
    && DB::connection()->getDatabaseName()===':memory:','isolated query fixture only');
Http::preventStrayRequests();
$q=new YangChengQueryDraft();
$p=new YangChengPhotoDraft();
$token='fixture-only-customer&fixture-only-password';
$waybill='YC-DEMO-0001'; $express='001234567890'; $eid='000123456';
$inside='YC-CN-003柜'; $photo='https://media.example.com/path/photo.png?sig=fixture-only';
$receipt=['expressId'=>$eid,'expressNo'=>$express,'statusCode'=>'WAREHOUSE_RECEIVED','receivedAt'=>'2026-12-05T06:00:00Z'];
$waiting=['expressId'=>'000123457','expressNo'=>'009999999999','statusCode'=>'WAITING_FOR_RECEIPT','receivedAt'=>null];
$measure=['marks'=>'HFL-A001','goodsType'=>'普货','goodsName'=>'Synthetic only','details'=>[
    ['volumeId'=>'000660077','expressId'=>$eid,'lengthCm'=>60,'widthCm'=>40,'heightCm'=>35,
        'weightKg'=>18.5,'volumeM3'=>0.084,'quantity'=>1],
    ['volumeId'=>'000660078','expressId'=>null,'lengthCm'=>1,'widthCm'=>2,'heightCm'=>3,
        'weightKg'=>0.5,'volumeM3'=>0.001,'quantity'=>2],
]];
$status=['trackingEventId'=>'W-10001','waybillNumber'=>$waybill,'statusCode'=>'YDRK','statusName'=>'Fixture status','occurredAt'=>'2026-12-05T06:00:00Z'];
$fixtures=[
    'packages/receipt'=>[$express,['data'=>[$receipt]],null,null,'ExpressNo'],
    'waybills/detail'=>[$waybill,['data'=>['waybillNumber'=>$waybill,'parcelCount'=>2,'receivedCount'=>1]],null,null,'WaybillNumber'],
    'waybills/packages'=>[$waybill,['data'=>['waybillNumber'=>$waybill,'ExpressData'=>[$receipt,$waiting],'measurement'=>$measure],'nextCursor'=>'c-0002'],10,null,'WaybillNumber'],
    'packages/photos'=>[$eid,['data'=>[$photo]],null,null,'ExpressId'],
    'waybills/containers'=>[$waybill,['data'=>[['containerId'=>'030168','insideNo'=>$inside],['containerId'=>'030169','insideNo'=>'YC-CN-004柜']],'nextCursor'=>null],10,null,'WaybillNumber'],
    'containers/waybills'=>[$inside,['data'=>[['waybillNumber'=>$waybill],['waybillNumber'=>'YC-DEMO-0002']],'nextCursor'=>null],10,'c-0002','InsideNo'],
    'waybills/status'=>[$waybill,['data'=>$status],null,null,'WaybillNumber'],
    'waybills/tracking-events'=>[$waybill,['data'=>[$status],'nextCursor'=>null],10,null,'WaybillNumber'],
];
rejectedQuery(fn()=>$q->request('waybills/detail',$waybill,$token),'query review disabled by default');
rejectedQuery(fn()=>$p->prepare($eid,$photo,'fake'),'photo review disabled by default');
config(['hfl_yangcheng.query_review'=>true,'hfl_yangcheng.photo_review'=>true,'hfl_yangcheng.photo_hosts'=>'media.example.com']);
$app->instance('env','production');
rejectedQuery(fn()=>$q->request('waybills/detail',$waybill,$token),'query blocked in production');
rejectedQuery(fn()=>$p->prepare($eid,$photo,'fake'),'photo review blocked in production');
$app->instance('env','testing');

$base='https://ycserver.zq-zn.com/api/hfl/v1/';
$fake=[];
foreach ($fixtures as $route=>$f) $fake[$base.$route]=Http::response($f[1],200,['Content-Type'=>'application/json']);
Http::fake($fake);
$results=[];
foreach ($fixtures as $route=>[$id,$body,$size,$cursor,$field]) {
    $built=$q->request($route,$id,$token,$size,$cursor);
    $expected=['Token'=>$token,$field=>$id];
    if ($size!==null) $expected['PageSize']=$size;
    if ($cursor!==null) $expected['Cursor']=$cursor;
    checkQuery($built['method']==='POST' && $built['url']===$base.$route && $built['json']===$expected,
        'exact prepared request '.$route);
    // This HTTP call exists only in the test, intercepted by the fake above.
    $r=Http::withHeaders($built['headers'])->post($built['url'],$built['json']);
    $results[$route]=$q->response($route,$id,$r->status(),$r->header('Content-Type'),$r->body(),$size,$cursor);
    checkQuery($results[$route]['draftOnly'] && !$results[$route]['ownershipVerified'],'validated mock '.$route);
}
checkQuery(Http::recorded()->count()===8,'only eight intercepted requests');
checkQuery($results['packages/receipt']['data'][0]['expressId']===$eid
    && $results['packages/receipt']['data'][0]['expressNo']===$express,'leading zeros preserved');
$pkg=$results['waybills/packages'];
checkQuery($pkg['nextCursor']==='c-0002' && $pkg['data']['measurement']['details'][1]['expressId']===null
    && $pkg['data']['measurement']['details'][1]['quantity']===2
    && $pkg['data']['ExpressData'][1]['receivedAt']===null,'cursor, nullable link, quantity and waiting evidence preserved');
checkQuery($results['waybills/containers']['data'][0]['insideNo']===$inside,'complete insideNo preserved');
checkQuery($results['packages/photos']['data']===[$photo],'photo URL retained privately');

$json=static fn(array $a)=>json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$parse=static fn(string $route,string $id,array $a,?int $size=null,?string $cursor=null)=>
    $q->response($route,$id,200,'application/json',$json($a),$size,$cursor);
rejectedQuery(fn()=>$q->request('https://other.example/',$eid,$token),'arbitrary route refused');
rejectedQuery(fn()=>$q->request('packages/photos',$eid,$token,10),'non-paginated route rejects paging');
rejectedQuery(fn()=>$q->request('waybills/packages',$waybill,$token,101),'oversize page rejected');
rejectedQuery(fn()=>$q->request('waybills/detail',$waybill,"bad\n"),'credential control characters rejected');
foreach ([400,401,404,429,500,302] as $code) rejectedQuery(
    fn()=>$q->response('waybills/detail',$waybill,$code,'application/json','{"data":{}}'),'failed or redirected HTTP status rejected '.$code);
rejectedQuery(fn()=>$q->response('waybills/detail',$waybill,200,'text/html','<html>'),'non-JSON response rejected');
rejectedQuery(fn()=>$q->response('waybills/detail',$waybill,200,'application/json',str_repeat(' ',1048577)),'oversize response rejected');
rejectedQuery(fn()=>$q->response('waybills/detail',$waybill,200,'application/json','{"data":{},"d\u0061ta":{}}'),'duplicate response members rejected');
rejectedQuery(fn()=>$parse('waybills/detail',$waybill,['data'=>['waybillNumber'=>'OTHER','parcelCount'=>2,'receivedCount'=>1]]),'mismatched waybill rejected');
rejectedQuery(fn()=>$parse('waybills/detail',$waybill,['data'=>['waybillNumber'=>$waybill,'parcelCount'=>1,'receivedCount'=>2]]),'inconsistent counts rejected');
rejectedQuery(fn()=>$parse('waybills/detail',$waybill,['data'=>['waybillNumber'=>$waybill,'parcelCount'=>'1','receivedCount'=>1]]),'numeric string count rejected');
$bad=$receipt; $bad['expressNo']='123';
rejectedQuery(fn()=>$parse('packages/receipt',$express,['data'=>[$bad]]),'wrong tracking rejected');
rejectedQuery(fn()=>$parse('packages/receipt',$express,['data'=>[$receipt,$receipt]]),'duplicate parcel ID rejected');
$invalidWaiting=$receipt; $invalidWaiting['statusCode']='WAITING_FOR_RECEIPT';
rejectedQuery(fn()=>$parse('packages/receipt',$express,['data'=>[$invalidWaiting]]),'waiting cannot claim receipt time');
$bad=$fixtures['waybills/packages'][1]; $bad['data']['measurement']['details'][0]['volumeM3']=-0.1;
rejectedQuery(fn()=>$parse('waybills/packages',$waybill,$bad,10),'negative measurement rejected');
$bad=$fixtures['waybills/packages'][1]; $bad['data']['measurement']['details'][]=$bad['data']['measurement']['details'][0];
rejectedQuery(fn()=>$parse('waybills/packages',$waybill,$bad,10),'duplicate measurement row rejected');
$bad=$fixtures['waybills/packages'][1]; $bad['data']['ExpressData']=[$receipt,$waiting];
rejectedQuery(fn()=>$parse('waybills/packages',$waybill,$bad,1),'page length bounded');
rejectedQuery(fn()=>$parse('waybills/packages',$waybill,$fixtures['waybills/packages'][1],10,'c-0002'),'cursor loop rejected');
$empty=$parse('waybills/packages',$waybill,['data'=>['waybillNumber'=>$waybill,'ExpressData'=>[],'measurement'=>null],'nextCursor'=>null],10);
checkQuery($empty['data']['measurement']===null && $empty['data']['ExpressData']===[],'empty page and unknown measurement remain unknown');
checkQuery($parse('packages/photos',$eid,['data'=>[]])['data']===[],'empty photo array valid');
foreach (['http://media.example.com/x','https://media.example.com.evil.test/x','https://evil.test/x',
    'https://media.example.com@evil.test/x','https://media.example.com:443/x','https://media.example.com/x#frag',
    'https://127.0.0.1/x'] as $url) rejectedQuery(fn()=>$parse('packages/photos',$eid,['data'=>[$url]]),'unapproved photo URL rejected');
config(['hfl_yangcheng.photo_hosts'=>'']);
rejectedQuery(fn()=>$parse('packages/photos',$eid,['data'=>[$photo]]),'nonempty photo list needs explicit host approval');
config(['hfl_yangcheng.photo_hosts'=>'media.example.com']);
$bad=$status; $bad['occurredAt']='2026-12-04T06:00:00Z'; $bad['trackingEventId']='W-10002';
rejectedQuery(fn()=>$parse('waybills/tracking-events',$waybill,['data'=>[$status,$bad],'nextCursor'=>null],10),'tracking order rejected');

// Synthetic image preparation and write/read to an isolated tmpfs disk, never S3.
$im=imagecreatetruecolor(640,480);
imagefill($im,0,0,imagecolorallocate($im,40,90,140));
ob_start(); imagepng($im); $png=ob_get_clean(); unset($im);
$objects=$p->prepare($eid,$photo,$png);
$second=$p->prepare($eid,$photo,$png);
checkQuery(array_keys($objects)===['full','thumb'] && $objects['full']['key']===$second['full']['key'],'deterministic private object keys');
checkQuery($p->prepare('123456',$photo,$png)['full']['key']!==$objects['full']['key'],'distinct exact express identity creates distinct path');
$disk=Storage::build(['driver'=>'local','root'=>sys_get_temp_dir().'/hfl-yc-draft-'.bin2hex(random_bytes(8)),
    'visibility'=>'private','directory_visibility'=>'private','throw'=>true]);
foreach ($objects as $kind=>$object) {
    checkQuery(preg_match('~^draft/yangcheng/v1/[0-9a-f]{64}/[0-9a-f]{64}/(full|thumb)\.jpg$~D',$object['key'])===1
        && !str_contains($object['key'],'fixture-only') && $object['visibility']==='private','opaque object name '.$kind);
    $meta=getimagesizefromstring($object['bytes']);
    checkQuery($meta!==false && $meta[2]===IMAGETYPE_JPEG && $meta[0]===($kind==='thumb'?320:640) && $meta[1]===($kind==='thumb'?240:480),
        'JPEG resize '.$kind);
    checkQuery($disk->put($object['key'],$object['bytes'],'private') && $disk->exists($object['key'])
        && hash('sha256',$disk->get($object['key']))===$object['sha256'] && $disk->getVisibility($object['key'])==='private',
        'private simulated storage readback '.$kind);
}
rejectedQuery(fn()=>$p->prepare($eid,$photo,'not image bytes'),'invalid media bytes blocked');
checkQuery(Http::recorded()->count()===8,'media preparation made no HTTP download');
$disk->deleteDirectory('draft');
echo "HFL YANGCHENG QUERY AND PHOTO DRAFT PASS\n";
