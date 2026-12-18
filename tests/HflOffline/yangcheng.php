<?php

// Execute only inside the fresh, synthetic Docker rehearsal; fixtures are passed on stdin via rehearsal.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB, Http, Schema};

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

function verifyYC(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo 'PASS ' . $label . PHP_EOL;
}
verifyYC(app()->environment('testing') && getenv('HFL_YC_SYNTHETIC_TEST')==='yes', 'synthetic testing environment');
$driver = DB::connection()->getDriverName();
verifyYC(($driver==='sqlite' && DB::connection()->getDatabaseName()===':memory:')
    || ($driver==='mysql' && DB::connection()->getDatabaseName()==='hfl_rehearsal'
        && config('database.connections.mysql.host')==='mysql'), 'isolated database only');
Http::preventStrayRequests();
if ($driver==='sqlite') {
    (require 'database/migrations/2026_12_17_150000_create_hfl_yangcheng_inbox.php')->up();
    (require 'database/migrations/2026_12_17_160000_create_hfl_yangcheng_event_refs.php')->up();
    (require 'database/migrations/2026_12_17_170000_create_hfl_yangcheng_photo_jobs.php')->up();
}
verifyYC(DB::table('hfl_yangcheng_inbox')->count()===0, 'empty inbox');
$business = ['customers','packages','containers','shipments','invoices','payments','incomes','hfl_china_inbox','hfl_china_media','customer_sync_logs'];
$counts = [];
foreach ($business as $table) if (Schema::hasTable($table)) {
    $counts[$table] = DB::table($table)->count();
}
if ($driver==='mysql') verifyYC(count($counts)===count($business) && array_sum($counts)===0, 'fresh full business schema');

$token = bin2hex(random_bytes(32));
$events = json_decode(base64_decode(getenv('HFL_YC_FIXTURES') ?: '', true), true, 16, JSON_THROW_ON_ERROR);
verifyYC(is_array($events) && count($events)===6, 'six draft fixtures');
$encode = static fn(array $event) => json_encode($event, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$counter = 0;
$send = function(mixed $body, ?string $auth, ?string $ip=null, string $suffix='', string $content='application/json') use ($kernel, $encode, &$counter) {
    $counter++;
    $server = ['CONTENT_TYPE'=>$content,'HTTP_ACCEPT'=>'application/json',
        'REMOTE_ADDR'=>$ip ?? '192.0.2.'.(($counter % 250)+1)];
    if ($auth!==null) $server['HTTP_AUTHORIZATION']='Bearer '.$auth;
    $raw = is_string($body) ? $body : $encode($body);
    $r = Request::create('/api/v1/yangcheng/events'.$suffix,'POST',[],[],[],$server,$raw);
    $res = $kernel->handle($r);
    $kernel->terminate($r,$res);
    return [$res->getStatusCode(), json_decode($res->getContent(),true), $res->headers->get('Cache-Control')];
};
$status = static fn(array $result, int $code) => $result[0]===$code;
$first=$events[0];

verifyYC($status($send($first,$token),404), 'disabled by default');
config(['hfl_yangcheng.receive'=>true,'hfl_yangcheng.inbound_token'=>$token]);
$app->instance('env','production');
verifyYC($status($send($first,$token),404), 'production cannot enable receiver');
$app->instance('env','testing');
config(['hfl_exchange.secret'=>$token]);
verifyYC($status($send($first,$token),404), 'existing exchange credential cannot be reused');
config(['hfl_exchange.secret'=>'']);
verifyYC($status($send($first,null),401), 'missing bearer');
verifyYC($status($send($first,str_repeat('0',64)),401), 'wrong bearer');
verifyYC($status($send($first,$token,null,'?token=not-a-secret'),400), 'query parameters refused');
verifyYC($status($send($first,$token,null,'','text/plain'),400), 'wrong content type');
verifyYC($status($send('{',$token),400), 'malformed JSON');
verifyYC($status($send('{"schemaVersion":1,'.substr($encode($first),1),$token),400), 'duplicate envelope member refused');
$dup=str_replace('"weightKg":18.5','"weightKg":0,"w\\u0065ightKg":18.5',$encode($first));
verifyYC($dup!==$encode($first) && $status($send($dup,$token),400), 'escaped duplicate nested member refused');

verifyYC($status($send(str_repeat('x',262145),$token),413), 'bounded body');
$mutate = static fn(array $e, array $changes) => array_replace($e,$changes);
verifyYC($status($send($mutate($first,['schemaVersion'=>2]),$token),400), 'unknown schema version');
verifyYC($status($send($mutate($first,['schemaVersion'=>'1']),$token),400), 'string schema version refused');
verifyYC($status($send($mutate($first,['eventType'=>'Unknown']),$token),400), 'unknown event type');
verifyYC($status($send($mutate($first,['eventId'=>'not-uuid']),$token),400), 'invalid event id');
verifyYC($status($send($mutate($first,['occurredAt'=>'2026-02-30T00:00:00Z']),$token),400), 'invalid calendar date');
verifyYC($status($send($mutate($first,['occurredAt'=>'2026-12-05T00:00:00']),$token),400), 'timezone required');
verifyYC($status($send($mutate($first,['payload'=>[]]),$token),400), 'array payload refused');
$by = array_column($events,null,'eventType');
$receipt=$by['WarehouseReceived']; $link=$by['WaybillParcelsLinked']; $measured=$by['PackageMeasured'];
$bad=$receipt; $bad['payload']['expressNo']=123; verifyYC($status($send($bad,$token),400),'numeric tracking number refused');
$bad=$receipt; $bad['waybillNumber']='fake'; verifyYC($status($send($bad,$token),400),'parcel event cannot carry waybill');
$bad=$link; unset($bad['waybillNumber']); verifyYC($status($send($bad,$token),400),'waybill envelope required');
$bad=$link; $bad['payload']['parcels'][]=$bad['payload']['parcels'][0]; verifyYC($status($send($bad,$token),400),'duplicate expressId refused');
$bad=$measured; $bad['payload']['weightKg']='18.5'; verifyYC($status($send($bad,$token),400),'numeric string not coerced');
$bad=$measured; $bad['payload']['lengthCm']=-1; verifyYC($status($send($bad,$token),400),'negative measurement refused');
$bad=$measured; $bad['payload']['unexpected']='x'; verifyYC($status($send($bad,$token),400),'unknown payload field refused');
verifyYC(DB::table('hfl_yangcheng_inbox')->count()===0, 'rejected events not inserted');
// Deliberately send fixtures out of chronological order; no business import is performed.
foreach (array_reverse($events) as $e) {
    $r=$send($e,$token);
    verifyYC($r[0]===200 && $r[1]===['success'=>true,'eventId'=>$e['eventId']]
        && str_contains((string)$r[2],'no-store'), 'durable ACK '.$e['eventType']);
    $row=DB::table('hfl_yangcheng_inbox')->where('event_id',$e['eventId'])->first();
    verifyYC($row!==null && $row->encrypted_event!==$encode($e)
        && Crypt::decryptString($row->encrypted_event)===$encode($e)
        && $row->body_sha256===hash('sha256',$encode($e))
        && $row->state==='pending_review', 'encrypted exact body '.$e['eventType']);
    verifyYC(array_slice($send($e,$token),0,2)===array_slice($r,0,2), 'identical ACK for replay '.$e['eventType']);
}
$received=DB::table('hfl_yangcheng_inbox')->where('event_id',$receipt['eventId'])->first();
verifyYC(json_decode(Crypt::decryptString($received->encrypted_event),true)['payload']['expressNo']==='001234567890','leading zeros preserved');
$container=$by['WaybillContainerLinked'];
verifyYC(json_decode(Crypt::decryptString(DB::table('hfl_yangcheng_inbox')->where('event_id',$container['eventId'])->value('encrypted_event')),true)['payload']['insideNo']==='YC-CN-003柜','Unicode insideNo preserved');
$utc=DB::table('hfl_yangcheng_inbox')->where('event_id',$by['LogisticsStatusChanged']['eventId'])->value('occurred_utc');
verifyYC((string)$utc==='2026-12-05 06:30:00.123456','UTC with microseconds');
$bad=$measured; $bad['payload']['weightKg']=99;
verifyYC($status($send($bad,$token),409),'same eventId different body conflict');
verifyYC(DB::table('hfl_yangcheng_inbox')->count()===6, 'exact six events after retries and conflict');
verifyYC(DB::table('hfl_yangcheng_photo_jobs')->count()===1 && DB::table('hfl_yangcheng_photo_jobs')->value('state')==='pending_review','one durable photo draft even with worker off and replay');
verifyYC(DB::table('hfl_yangcheng_event_refs')->count()===10,'atomic unique references for six events');
verifyYC(DB::table('hfl_yangcheng_event_refs')->where('ref_key',$container['payload']['insideNo'])->count()===0,'index contains no raw container number');
foreach ($counts as $table=>$before) verifyYC(DB::table($table)->count()===$before,'unchanged '.$table);
// Keep a separate IP for limiter test, repeated valid replay must not duplicate work.
for ($i=0;$i<30;$i++) {
    if (!$status($send($receipt,$token,'198.51.100.21'),200)) throw new RuntimeException('unexpected rate limit before 30');
}
verifyYC($status($send($receipt,$token,'198.51.100.21'),429),'rate limit');
verifyYC(DB::table('hfl_yangcheng_inbox')->count()===6,'rate-limited replay no write');
// Phase 2A: exercise the exact-ID review with deliberately synthetic customer rows.
// All added test rows are rolled back; review itself is read-only.
if ($driver==='sqlite') {
    (require 'database/migrations/0001_01_01_000010_create_core_tables.php')->up();
    (require 'database/migrations/2026_11_14_020258_add_customer_code_to_customers_table.php')->up();
    (require 'database/migrations/2026_11_17_150000_create_customer_id_prefixes_table.php')->up();
}
$review=new \App\Support\YangChengCustomerReview();
$callReview=static function(string $event) use ($review): ?array {
    try { return $review->preview($event); } catch (RuntimeException) { return null; }
};
verifyYC($callReview($measured['eventId'])===null,'customer review disabled by default');
config(['hfl_yangcheng.customer_review'=>true]);
$app->instance('env','production');
verifyYC($callReview($measured['eventId'])===null,'customer preview disabled in production');
$app->instance('env','testing');
verifyYC($callReview($measured['eventId'])['result']==='invalid_hfl_id_format','provider example HFL-A001 not normalized');
verifyYC($callReview($receipt['eventId'])['result']==='awaiting_measurement','receipt does not imply customer ownership');
verifyYC($callReview($container['eventId'])['result']==='waybill_review_required','waybill/container does not imply one owner');
DB::beginTransaction();
try {
    $makeCustomer=static function(string $id, ?string $code, string $username, string $status): int {
        return DB::table('customers')->insertGetId(['customer_id'=>$id,'customer_code'=>$code,
            'username'=>$username,'status'=>$status,'full_name'=>'Synthetic only','created_at'=>now(),'updated_at'=>now()]);
    };
    $active=$makeCustomer('HFL0001','HFL0001','fixtureactive','Active');
    $inactive=$makeCustomer('HFL0002','HFL0002','fixtureinactive','Inactive');
    $other=$makeCustomer('HFL0003','HFL0004','fixturemismatch','Active');
    $username=$makeCustomer('HFL0005','HFL0005','HFL0099','Active');
    $collision=$makeCustomer('HFL0006','HFL0006','HFL0001','Active');
    // Remove the synthetic cross-identity collision before checking positive case.
    $insertEvent=static function(string $marks) use ($measured,$encode): string {
        $e=$measured;
        $e['eventId']=(string)\Illuminate\Support\Str::uuid();
        $e['payload']['marks']=$marks;
        $e['payload']['goodsName']='Fixture: {braces}, [array], "quote"';
        $raw=$encode($e);
        $parsed=\App\Support\YangChengEvent::parse($raw);
        DB::table('hfl_yangcheng_inbox')->insert($parsed+['body_sha256'=>hash('sha256',$raw),
            'encrypted_event'=>Crypt::encryptString($raw),'state'=>'pending_review','created_at'=>now(),'updated_at'=>now()]);
        return $e['eventId'];
    };
    $valid=$insertEvent('HFL0001');
    verifyYC($callReview($valid)['result']==='ambiguous_customer','cross-column collision blocked');
    DB::table('customers')->where('id',$collision)->delete();
    $cases=[
        'HFL0001'=>'candidate_exact','HFL0002'=>'inactive_customer','HFL0003'=>'identity_mismatch',
        'HFL0004'=>'identity_mismatch','HFL0099'=>'identity_mismatch','HFL9999'=>'unmatched',
        'HFL-0001'=>'invalid_hfl_id_format','hfl0001'=>'invalid_hfl_id_format',
        ' HFL0001'=>'invalid_hfl_id_format','ZZZ0001'=>'unregistered_prefix',
    ];
    $ids=[];
    foreach ($cases as $mark=>$expected) $ids[$expected.':'.$mark]=$insertEvent($mark);
    $snap=static fn()=>json_encode(DB::table('customers')->orderBy('id')->get(),JSON_THROW_ON_ERROR);
    $beforeReview=$snap();
    $inboxBefore=json_encode(DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),JSON_THROW_ON_ERROR);
    foreach ($cases as $mark=>$expected) {
        $candidate=$callReview($ids[$expected.':'.$mark]);
        verifyYC($candidate!==null && $candidate['result']===$expected && $candidate['approved']===false,
            'read-only candidate '.$expected);
        if ($expected==='candidate_exact') {
            verifyYC($candidate['customerPk']===$active && $candidate['customerId']==='HFL0001','exact PK and leading zeros retained');
        } else verifyYC(!isset($candidate['customerPk']) && !isset($candidate['customerId']),'no customer details for non-match');
    }
    $cli=\Illuminate\Support\Facades\Artisan::call('hfl:yangcheng-customer-review',['event'=>$valid]);
    $out=\Illuminate\Support\Facades\Artisan::output();
    verifyYC($cli===0 && str_contains($out,'candidate_exact') && str_contains($out,'"approved":false')
        && !str_contains($out,'fixtureactive') && !str_contains($out,'Synthetic only'),'CLI preview only, no personal fields');
    verifyYC($beforeReview===$snap() && $inboxBefore===json_encode(DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),JSON_THROW_ON_ERROR),
        'customer and inbox rows byte-identical after review');
    DB::table('hfl_yangcheng_inbox')->where('event_id',$valid)->update(['body_sha256'=>str_repeat('0',64)]);
    verifyYC($callReview($valid)===null,'modified stored event not trusted');
} finally {
    DB::rollBack();
}
verifyYC(DB::table('customers')->count()===0 && DB::table('hfl_yangcheng_inbox')->count()===6,'synthetic customer review rolled back');
echo "HFL YANGCHENG ".strtoupper($driver)." CUSTOMER REVIEW PASS\n";
// Phase 3A: local-only evidence graph, using the indexed six accepted fixture events.
$logistics=new \App\Support\YangChengLogisticsReview();
$waybill=$link['waybillNumber'];
$preview=static function(string $id) use ($logistics): ?array {
    try { return $logistics->preview($id); } catch (RuntimeException) { return null; }
};
verifyYC($preview($waybill)===null,'logistics review disabled by default');
config(['hfl_yangcheng.logistics_review'=>true]);
$app->instance('env','production');
verifyYC($preview($waybill)===null,'no logistics review in production');
$app->instance('env','testing');
$baseView=$preview($waybill);
verifyYC($baseView!==null && $baseView['draftOnly'] && $baseView['approved']===false && $baseView['customerBinding']==='unconfirmed'
    && $baseView['eta']===null && $baseView['eventCount']===6,'out-of-order six-event projection, no ownership or ETA inferred');
verifyYC(count($baseView['parcels'])===2 && $baseView['parcels'][0]['expressNo']==='001234567890'
    && $baseView['parcels'][0]['chinaReceiptObserved']===true && $baseView['parcels'][1]['chinaReceiptObserved']===false,
    'two parcels, exact tracking and China receipt evidence');
verifyYC($baseView['parcels'][0]['measurementObservation']['weightKg']===18.5
    && $baseView['parcels'][0]['measurementObservation']['volumeM3']===0.084
    && $baseView['parcels'][1]['measurementObservation']===null,'weight and volume observations, absent measurement unknown');
verifyYC($baseView['parcels'][0]['photoChangeEvents']===1 && $baseView['containers'][0]['insideNo']==='YC-CN-003柜'
    && !isset($baseView['parcels'][0]['containerId']),'photo notice and complete container suffix, no parcel assignment');
verifyYC($baseView['trackingObservations'][0]['statusCode']==='YDRK'
    && $baseView['trackingObservations'][0]['occurredUtc']==='2026-12-05 06:30:00.123456','raw tracking code and UTC, no inferred status');
verifyYC($preview(strtolower($waybill))['eventCount']===0,'waybill key is exact and case sensitive');
$code=\Illuminate\Support\Facades\Artisan::call('hfl:yangcheng-logistics-review',['waybill'=>$waybill]);
$cliOut=\Illuminate\Support\Facades\Artisan::output();
verifyYC($code===0 && str_contains($cliOut,'"approved":false') && !str_contains($cliOut,'HFL-A001') && !str_contains($cliOut,'棉质T恤'),
    'CLI draft evidence excludes raw marks and goods name');
$refsBefore=json_encode(DB::table('hfl_yangcheng_event_refs')->orderBy('id')->get(),JSON_THROW_ON_ERROR);
$rowsBefore=json_encode(DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),JSON_THROW_ON_ERROR);
$preview($waybill);
verifyYC($refsBefore===json_encode(DB::table('hfl_yangcheng_event_refs')->orderBy('id')->get(),JSON_THROW_ON_ERROR)
    && $rowsBefore===json_encode(DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),JSON_THROW_ON_ERROR),'logistics review does not update inbox or references');

DB::beginTransaction();
try {
    $accept=static function(array $e) use ($send,$token,$status): string {
        $e['eventId']=(string)\Illuminate\Support\Str::uuid();
        verifyYC($status($send($e,$token),200),'synthetic indexed event accepted');
        return $e['eventId'];
    };
    $second=$container; $second['payload']=['containerId'=>'030169','insideNo'=>'YC-CN-004柜'];
    $accept($second);
    $other=$second; $other['waybillNumber']='YC-DEMO-OTHER'; $accept($other);
    $reordered=$link; $reordered['payload']['parcels']=array_reverse($reordered['payload']['parcels']);
    $accept($reordered);
    $older=$measured; $older['occurredAt']='2026-12-05T05:00:00Z'; $older['payload']['weightKg']=5; $accept($older);
    $view=$preview($waybill);
    verifyYC(count($view['containers'])===2 && !in_array('container_id_conflict',$view['issues'],true)
        && !in_array('parcel_snapshot_conflict',$view['issues'],true),'multiple containers, shared container and reordered snapshot accepted');
    verifyYC($view['parcels'][0]['measurementObservation']['weightKg']===18.5,'older measurement does not replace later observation');
    $otherLink=$link; $otherLink['waybillNumber']='YC-DEMO-OTHER'; $otherLink['payload']['parcels']=[$link['payload']['parcels'][0]]; $accept($otherLink);
    verifyYC(in_array('express_linked_to_other_waybill',$preview($waybill)['issues'],true),'cross-waybill parcel conflict surfaced');
    $conflict=$second; $conflict['payload']['insideNo']='YC-CN-CHANGED'; $accept($conflict);
    verifyYC(in_array('container_id_conflict',$preview($waybill)['issues'],true),'changed container identity surfaced');
    $tie=$measured; $tie['payload']['weightKg']=19.5; $accept($tie);
    $view=$preview($waybill);
    verifyYC(in_array('measurement_time_conflict',$view['issues'],true) && $view['parcels'][0]['measurementObservation']===null,'conflicting measurement suppressed');
    $changedMarks=$measured; $changedMarks['occurredAt']='2026-12-05T10:00:00Z'; $changedMarks['payload']['marks']='HFL0001'; $accept($changedMarks);
    verifyYC(in_array('marks_changed',$preview($waybill)['issues'],true),'changed marks require review, no customer transfer');
    $changedStatus=$by['LogisticsStatusChanged']; $changedStatus['payload']['statusCode']='CHANGED'; $accept($changedStatus);
    $view=$preview($waybill);
    verifyYC($view['trackingObservations']===[] && in_array('tracking_event_conflict',$view['issues'],true),'conflicting tracking event not chosen');
    $changed=$link; array_pop($changed['payload']['parcels']); $accept($changed);
    $view=$preview($waybill);
    verifyYC($view['parcels']===[] && in_array('parcel_snapshot_conflict',$view['issues'],true),'conflicting full snapshot cannot pick membership');
    $id=DB::table('hfl_yangcheng_inbox')->where('event_id',$container['eventId'])->value('id');
    DB::table('hfl_yangcheng_inbox')->where('id',$id)->update(['refs_key_tag'=>null]);
    verifyYC($preview($waybill)===null,'pre-index history blocks partial review');
    DB::table('hfl_yangcheng_inbox')->where('id',$id)->update(['refs_key_tag'=>\App\Support\YangChengReferences::tag()]);
    DB::table('hfl_yangcheng_event_refs')->where('inbox_id',$id)->where('kind','inside')->delete();
    verifyYC($preview($waybill)===null,'missing reference on retrieved event blocks review');
} finally {
    DB::rollBack();
}
verifyYC($refsBefore===json_encode(DB::table('hfl_yangcheng_event_refs')->orderBy('id')->get(),JSON_THROW_ON_ERROR)
    && $rowsBefore===json_encode(DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),JSON_THROW_ON_ERROR),'synthetic logistics changes rolled back');
foreach ($counts as $table=>$before) verifyYC(DB::table($table)->count()===$before,'unchanged operational '.$table);
echo "HFL YANGCHENG ".strtoupper($driver)." LOGISTICS REVIEW PASS\n";
// Phase 5A: fixture transports and local private object sink; no actual HTTP or cloud.
$jobs=\App\Support\YangChengPhotoJobs::TABLE;
$jobRow=static fn(int $id)=>DB::table($jobs)->where('id',$id)->first();
$photoEvent=$by['PackagePhotoChanged'];
$photoInbox=(int)DB::table('hfl_yangcheng_inbox')->where('event_id',$photoEvent['eventId'])->value('id');
$job=(int)DB::table($jobs)->where('inbox_id',$photoInbox)->value('id');
$clock=new DateTimeImmutable('2026-12-17T10:00:00Z');
$worker=new \App\Support\YangChengPhotoWorker(function() use (&$clock) { return $clock; });
$advance=static function(int $seconds) use (&$clock) { $clock=$clock->modify('+'.$seconds.' seconds'); };
$blocked=static function(callable $f): bool { try { $f(); return false; } catch (RuntimeException) { return true; } };
verifyYC($blocked(fn()=>\App\Support\YangChengPhotoJobs::queueFixture($job)),'photo worker disabled by default');
config(['hfl_yangcheng.photo_worker'=>true,'hfl_yangcheng.query_review'=>true,
    'hfl_yangcheng.photo_review'=>true,'hfl_yangcheng.photo_hosts'=>'media.example.com']);
$app->instance('env','production');
verifyYC($blocked(fn()=>\App\Support\YangChengPhotoJobs::recoverMissing()),'photo worker blocked in production');
$app->instance('env','testing');
$root=sys_get_temp_dir().'/hfl-yc-worker-'.bin2hex(random_bytes(8));
$disk=\Illuminate\Support\Facades\Storage::build(['driver'=>'local','root'=>$root,
    'visibility'=>'private','directory_visibility'=>'private','throw'=>true]);
$im=imagecreatetruecolor(640,480);
imagefill($im,0,0,imagecolorallocate($im,40,90,140));
ob_start(); imagepng($im); $png=ob_get_clean(); unset($im);
$url='https://media.example.com/fixture.jpg';
$reply=static fn(array $urls)=>['status'=>200,'contentType'=>'application/json','body'=>$encode(['data'=>$urls])];
$queryCount=0; $downloadCount=0; $writes=0;
$query=static function(string $id) use (&$queryCount,$photoEvent,$reply,$url) {
    if ($id!==$photoEvent['payload']['expressId']) throw new RuntimeException('Wrong fixture identity');
    $queryCount++; return $reply([$url]);
};
$download=static function(string $source) use ($url,$png,&$downloadCount) {
    if ($source!==$url) throw new RuntimeException('Wrong fixture URL');
    $downloadCount++; return $png;
};
$store=static function(array $object) use ($disk) { return \App\Support\YangChengPhotoWorker::putFixture($disk,$object); };
$never=static function() { throw new RuntimeException('Unexpected fixture callback'); };
DB::beginTransaction();
try {
    verifyYC($worker->runOne($job,$never,$never,$never)==='not_claimed','unreviewed job cannot run');
    DB::table($jobs)->where('id',$job)->delete();
    verifyYC(\App\Support\YangChengPhotoJobs::recoverMissing()===1 && \App\Support\YangChengPhotoJobs::recoverMissing()===0,
        'backfills missing old job once without activating it');
    $job=(int)DB::table($jobs)->where('inbox_id',$photoInbox)->value('id');
    verifyYC($jobRow($job)->state==='pending_review' && \App\Support\YangChengPhotoJobs::queueFixture($job)
        && !\App\Support\YangChengPhotoJobs::queueFixture($job),'explicit fixture activation only once');
    $partial=static function(array $object) use (&$writes,$store) {
        if (++$writes===2) throw new RuntimeException('simulated failure with private source detail');
        return $store($object);
    };
    verifyYC($worker->runOne($job,$query,$download,$partial)==='retry' && $jobRow($job)->manifest===null
        && $jobRow($job)->last_error_code==='storage_failed' && (int)$jobRow($job)->attempts===1
        && count($disk->allFiles('draft'))===1,'partial object failure does not publish manifest');
    verifyYC($worker->runOne($job,$never,$never,$never)==='not_claimed','retry waits for backoff');
    $advance(60);
    verifyYC($worker->runOne($job,$query,$download,$store)==='ready' && $queryCount===2 && $downloadCount===2
        && (int)$jobRow($job)->attempts===2 && count($disk->allFiles('draft'))===2,'retry refreshes query and reuses verified private object');
    $manifest=json_decode($jobRow($job)->manifest,true,16,JSON_THROW_ON_ERROR);
    verifyYC(count($manifest)===2 && !str_contains($jobRow($job)->manifest,$url)
        && $manifest[0]['kind']==='full' && $manifest[1]['kind']==='thumb','manifest contains only opaque private variant metadata');
    foreach ($manifest as $m) verifyYC($disk->getVisibility($m['key'])==='private'
        && hash('sha256',$disk->get($m['key']))===$m['sha256'] && $disk->size($m['key'])===$m['bytes'],'verified stored variant');
    verifyYC($worker->runOne($job,$never,$never,$never)==='not_claimed','completed job cannot rerun');
    $fresh=static function() use ($photoEvent,$send,$token,$jobs) {
        $e=$photoEvent; $e['eventId']=(string)\Illuminate\Support\Str::uuid();
        verifyYC($send($e,$token)[0]===200,'new fixture photo ACK');
        $id=(int)DB::table($jobs)->where('inbox_id',DB::table('hfl_yangcheng_inbox')->where('event_id',$e['eventId'])->value('id'))->value('id');
        verifyYC($id>0 && \App\Support\YangChengPhotoJobs::queueFixture($id),'new fixture job activated');
        return $id;
    };
    $broken=$fresh();
    $key=$manifest[0]['key']; $saved=$disk->get($key);
    $disk->put($key,'different bytes','private');
    verifyYC($worker->runOne($broken,$query,$download,$store)==='retry'
        && $jobRow($broken)->manifest===null && $disk->get($key)==='different bytes',
        'existing mismatched object not overwritten or published');
    $disk->put($key,$saved,'private');
    $empty=$fresh();
    verifyYC($worker->runOne($empty,fn()=>$reply([]),$never,$never)==='ready'
        && json_decode($jobRow($empty)->manifest,true)===[] && count($disk->allFiles('draft'))===2,'empty photo observation never deletes prior objects');
    $invalid=$fresh();
    verifyYC($worker->runOne($invalid,$query,fn()=>'not an image',$never)==='failed'
        && $jobRow($invalid)->last_error_code==='image_invalid','invalid image fails without publication');
    $limit=$fresh(); $many=[];
    for ($i=0;$i<11;$i++) $many[]='https://media.example.com/fixture-'.$i.'.jpg';
    verifyYC($worker->runOne($limit,fn()=>$reply($many),$never,$never)==='failed'
        && $jobRow($limit)->last_error_code==='limit_exceeded','photo count bounded before download');
    $retry=$fresh();
    verifyYC($worker->runOne($retry,$query,$never,$never)==='retry','download failure gets bounded retry');
    $advance(60);
    verifyYC($worker->runOne($retry,$query,$never,$never)==='retry','second download failure backs off');
    $advance(120);
    verifyYC($worker->runOne($retry,$query,$never,$never)==='failed' && (int)$jobRow($retry)->attempts===3
        && $jobRow($retry)->manifest===null,'third failed attempt terminates safely');
    $stale=$fresh();
    $expired=static function() use ($advance,$reply,$url) { $advance(301); return $reply([$url]); };
    verifyYC($worker->runOne($stale,$expired,$never,$never)==='lease_lost'
        && $jobRow($stale)->state==='processing' && $jobRow($stale)->manifest===null,'expired worker cannot publish');
    verifyYC($worker->runOne($stale,fn()=>$reply([]),$never,$never)==='ready'
        && (int)$jobRow($stale)->attempts===2,'expired lease recovered once');
    $replaced=$fresh();
    $replaceClaim=static function() use ($jobs,$replaced,$reply,$url) {
        DB::table($jobs)->where('id',$replaced)->update(['claim_id'=>(string)\Illuminate\Support\Str::uuid()]);
        return $reply([$url]);
    };
    verifyYC($worker->runOne($replaced,$replaceClaim,$never,$never)==='lease_lost'
        && $jobRow($replaced)->manifest===null,'replaced claim cannot publish');
    $busy=$fresh();
    DB::table($jobs)->where('id',$busy)->update(['state'=>'processing','attempts'=>1,
        'claim_id'=>(string)\Illuminate\Support\Str::uuid(),'lease_until'=>$clock->modify('+300 seconds')->format('Y-m-d H:i:s')]);
    verifyYC($worker->runOne($busy,$never,$never,$never)==='not_claimed','unexpired claim is not stolen');
    DB::table($jobs)->where('id',$busy)->update(['attempts'=>3]);
    $advance(301);
    verifyYC($worker->runOne($busy,$never,$never,$never)==='not_claimed' && $jobRow($busy)->state==='failed'
        && $jobRow($busy)->last_error_code==='attempts_exhausted','last abandoned attempt terminal');
} finally {
    DB::rollBack();
    $disk->deleteDirectory('draft');
    if (is_dir($root)) rmdir($root);
}
verifyYC(DB::table($jobs)->count()===1 && DB::table($jobs)->value('state')==='pending_review'
    && DB::table('hfl_yangcheng_inbox')->count()===6,'fixture job changes rolled back');
foreach ($counts as $table=>$before) verifyYC(DB::table($table)->count()===$before,'unchanged after worker '.$table);
echo "HFL YANGCHENG ".strtoupper($driver)." PHOTO WORKER PASS\n";
// Phase 6A: real staff middleware and Sanctum tokens against the synthetic DB.
// Auth token last_used_at may change; operational and inbox/job rows must not.
if ($driver==='sqlite') {
    (require 'database/migrations/0001_01_01_000000_create_users_table.php')->up();
    (require 'database/migrations/0001_01_01_000001_create_sanctum_tables.php')->up();
    (require 'database/migrations/2026_09_19_120000_add_permissions_to_users_table.php')->up();
    (require 'database/migrations/2026_10_27_163154_add_is_active_and_make_email_nullable_on_users_table.php')->up();
}
$monitor=static function(?string $token=null,string $suffix='') use ($kernel,$app) {
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse('web');
    $headers=['HTTP_ACCEPT'=>'application/json','REMOTE_ADDR'=>'198.51.100.99'];
    if ($token!==null) $headers['HTTP_AUTHORIZATION']='Bearer '.$token;
    $r=Request::create('/api/v1/china-sync/yangcheng-monitor'.$suffix,'GET',[],[],[],$headers);
    $res=$kernel->handle($r);
    $kernel->terminate($r,$res);
    return [$res->getStatusCode(),json_decode($res->getContent(),true),$res->headers->get('Cache-Control')];
};
DB::beginTransaction();
try {
    $makeStaff=static fn(string $role,array $permissions,bool $active=true)=>\App\Models\User::create([
        'name'=>'Synthetic monitor staff','email'=>bin2hex(random_bytes(8)).'@example.invalid',
        'password'=>'not-a-real-password','role'=>$role,'permissions'=>$permissions,'is_active'=>$active,
    ]);
    $admin=$makeStaff('Super Admin',[])->createToken('monitor fixture')->plainTextToken;
    $viewer=$makeStaff('Sales',['china_sync.view'])->createToken('monitor fixture')->plainTextToken;
    $denied=$makeStaff('Sales',['packages.view','*'])->createToken('monitor fixture')->plainTextToken;
    $inactive=$makeStaff('Sales',['china_sync.view'],false)->createToken('monitor fixture')->plainTextToken;
    $partner=$makeStaff('china_customer_api',['china_sync.view'])->createToken('partner fixture',['china:customers:read'])->plainTextToken;
    $scoped=$makeStaff('Sales',['china_sync.view'])->createToken('wrong scope',['china:customers:validate'])->plainTextToken;
    $customer=\App\Models\Customer::create(['customer_id'=>'HFL9001','username'=>'fixturemonitorcustomer',
        'full_name'=>'Synthetic customer','status'=>'Active']);
    $customerToken=$customer->createToken('customer fixture')->plainTextToken;
    verifyYC($monitor($admin)[0]===404,'staff monitor default off');
    config(['hfl_yangcheng.monitor'=>true]);
    $app->instance('env','production');
    verifyYC($monitor($admin)[0]===404,'monitor application production guard');
    $app->instance('env','testing');
    verifyYC($monitor()[0]===401,'monitor guest denied');
    verifyYC($monitor($denied)[0]===403,'packages permission and wildcard cannot view monitor');
    verifyYC($monitor($inactive)[0]===403,'inactive staff denied');
    $customerResult=$monitor($customerToken);
    verifyYC($customerResult[0]===403 && str_contains((string)$customerResult[2],'no-store'),
        'customer token denied before staff auth/throttle (HTTP '.$customerResult[0].')');
    $partnerResult=$monitor($partner); $scopedResult=$monitor($scoped);
    verifyYC($partnerResult[0]===403 && $scopedResult[0]===403,
        'partner or misplaced partner scope denied (HTTP '.$partnerResult[0].'/'.$scopedResult[0].')');
    verifyYC($monitor($admin,'?limit=10000')[0]===400,'arbitrary expansion refused');
    $firstMonitor=$monitor($viewer);
    verifyYC($firstMonitor[0]===200 && str_contains((string)$firstMonitor[2],'no-store')
        && $firstMonitor[1]['events']['total']===6 && $firstMonitor[1]['jobs']['total']===1
        && $firstMonitor[1]['jobs']['states']['pending_review']===1,'explicit staff permission, exact initial counters and no-store (HTTP '.$firstMonitor[0].')');

    // Add synthetic records inside the rollback boundary, including older events
    // without jobs, expired leases, retry delays, and unknown data.
    $states=['pending_review','pending','processing','retry','ready','failed'];
    for ($i=0;$i<25;$i++) {
        $event=$photoEvent; $event['eventId']=(string)\Illuminate\Support\Str::uuid();
        $raw=$encode($event);
        $inbox=DB::table('hfl_yangcheng_inbox')->insertGetId(\App\Support\YangChengEvent::parse($raw)+[
            'body_sha256'=>hash('sha256',$raw),'encrypted_event'=>Crypt::encryptString($raw),
            'state'=>'pending_review','refs_key_tag'=>\App\Support\YangChengReferences::tag(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        \App\Support\YangChengReferences::insertFor($inbox,json_decode($raw,true,16,JSON_THROW_ON_ERROR));
        if ($i===24) continue;
        $jobId=\App\Support\YangChengPhotoJobs::stage($inbox);
        $state=$i===23?'private-state-marker':$states[$i%6];
        DB::table($jobs)->where('id',$jobId)->update([
            'state'=>$state,'attempts'=>$state==='pending_review'?0:1,
            'claim_id'=>$state==='processing'?(string)\Illuminate\Support\Str::uuid():null,
            'lease_until'=>$state==='processing'?'2000-01-01 00:00:00':null,
            'next_attempt_at'=>$state==='retry'?($i%12===3?'2000-01-01 00:00:00':'2099-01-01 00:00:00'):null,
            'last_error_code'=>$state==='failed'?'storage_failed':($i===23?'private-error-marker':null),
            'manifest'=>$state==='ready'?json_encode([['key'=>'private-object-marker']],JSON_THROW_ON_ERROR):null,
        ]);
    }
    $snapshot=static fn()=>json_encode([
        DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),
        DB::table('hfl_yangcheng_event_refs')->orderBy('id')->get(),
        DB::table($jobs)->orderBy('id')->get(),
    ],JSON_THROW_ON_ERROR);
    $beforeMonitor=$snapshot();
    $r=$monitor($admin);
    $m=$r[1];
    verifyYC($r[0]===200 && $m['mode']==='draft_review' && $m['events']['total']===31
        && $m['events']['awaiting_review']===31 && $m['events']['types']['PackagePhotoChanged']===26,
        'six event categories and full receipt totals (HTTP '.$r[0].')');
    verifyYC($m['jobs']['total']===25 && $m['jobs']['states']===['pending_review'=>5,'pending'=>4,'processing'=>4,
        'retry'=>4,'ready'=>4,'failed'=>3,'other'=>1] && $m['jobs']['missing']===1
        && $m['jobs']['stale_claims']===4 && $m['jobs']['retry_due']===2,'all job states, missing event, due retries and stale claims');
    verifyYC(count($m['jobs']['recent'])===20 && $m['jobs']['recent'][0]['state']==='other'
        && $m['jobs']['recent'][0]['error']==='other'
        && (int)$m['jobs']['recent'][0]['job_id']>(int)$m['jobs']['recent'][19]['job_id'],
        'bounded newest job list and unknown data redacted');
    $encoded=json_encode($m,JSON_THROW_ON_ERROR);
    foreach (['private-state-marker','private-error-marker','private-object-marker','encrypted_event',
        'expressId','manifest','claim_id','eventId','sourceUrl',$photoEvent['eventId'],$viewer] as $secret) {
        verifyYC(!str_contains($encoded,$secret),'no private detail in summary');
    }
    verifyYC($snapshot()===$beforeMonitor,'monitor leaves receipt, references, and job rows unchanged');
    $viewerRow=\Laravel\Sanctum\PersonalAccessToken::findToken($viewer);
    $viewerRow->tokenable->update(['permissions'=>[]]);
    verifyYC($monitor($viewer)[0]===403,'permission revoked on subsequent request');
    $viewerRow->delete();
    verifyYC($monitor($viewer)[0]===401,'revoked token rejected');
} finally {
    DB::rollBack();
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse('web');
}
verifyYC(DB::table('hfl_yangcheng_inbox')->count()===6 && DB::table($jobs)->count()===1
    && DB::table('users')->count()===0 && DB::table('personal_access_tokens')->count()===0,'synthetic monitor fixtures rolled back');
foreach ($counts as $table=>$before) verifyYC(DB::table($table)->count()===$before,'unchanged after monitor '.$table);
echo "HFL YANGCHENG ".strtoupper($driver)." MONITOR PASS\n";
// Phase 7A: scan encrypted drafts independently of the lookup index.
// This detects a missing sole reference, which a keyed lookup alone cannot see.
$audit=new \App\Support\YangChengIntegrityAudit();
verifyYC($blocked(fn()=>$audit->inspect()),'integrity audit disabled by default');
config(['hfl_yangcheng.integrity_audit'=>true]);
$app->instance('env','production');
verifyYC($blocked(fn()=>$audit->inspect()),'integrity audit production guard');
$app->instance('env','testing');
$auditSnapshot=static fn()=>json_encode([
    DB::table('hfl_yangcheng_inbox')->orderBy('id')->get(),
    DB::table('hfl_yangcheng_event_refs')->orderBy('id')->get(),
    DB::table($jobs)->orderBy('id')->get(),
],JSON_THROW_ON_ERROR);
$beforeAudit=$auditSnapshot();
$healthy=$audit->inspect();
verifyYC($healthy['result']==='consistent_draft' && $healthy['scan_complete']
    && $healthy['events_checked']===6 && $healthy['activation_allowed']===false,
    'complete consistent draft scan never approves activation');
verifyYC(\Illuminate\Support\Facades\Artisan::call('hfl:yangcheng-integrity-audit')===0
    && str_contains(\Illuminate\Support\Facades\Artisan::output(),'"activation_allowed":false'),
    'CLI outputs counts and remains blocked for activation');
verifyYC($beforeAudit===$auditSnapshot(),'baseline audit read-only');
DB::beginTransaction();
try {
    $receiptId=(int)DB::table('hfl_yangcheng_inbox')->where('event_id',$receipt['eventId'])->value('id');
    $measureId=(int)DB::table('hfl_yangcheng_inbox')->where('event_id',$measured['eventId'])->value('id');
    $containerId=(int)DB::table('hfl_yangcheng_inbox')->where('event_id',$container['eventId'])->value('id');
    $linkId=(int)DB::table('hfl_yangcheng_inbox')->where('event_id',$link['eventId'])->value('id');
    DB::table('hfl_yangcheng_event_refs')->where('inbox_id',$receiptId)->delete();
    DB::table('hfl_yangcheng_event_refs')->insert(['inbox_id'=>$linkId,'kind'=>'express','ref_key'=>str_repeat('0',64)]);
    DB::table('hfl_yangcheng_inbox')->where('id',$measureId)->update(['body_sha256'=>str_repeat('0',64)]);
    DB::table('hfl_yangcheng_inbox')->where('id',$containerId)->update(['refs_key_tag'=>null]);
    DB::table($jobs)->where('inbox_id',$photoInbox)->delete();
    \App\Support\YangChengPhotoJobs::stage($receiptId);
    $badBefore=$auditSnapshot();
    $badAudit=$audit->inspect();
    verifyYC($badAudit['result']==='review_required' && $badAudit['scan_complete']
        && $badAudit['invalid_events']===1 && $badAudit['key_tag_mismatch']===1
        && $badAudit['reference_mismatch']===2 && $badAudit['missing_photo_jobs']===1
        && $badAudit['unexpected_photo_jobs']===1 && !$badAudit['activation_allowed'],
        'detects missing sole lookup, extra reference, tampering, old tag and misplaced/missing jobs');
    verifyYC(\Illuminate\Support\Facades\Artisan::call('hfl:yangcheng-integrity-audit')===1,
        'CLI refuses inconsistent data');
    $out=\Illuminate\Support\Facades\Artisan::output();
    verifyYC(!str_contains($out,$receipt['eventId']) && !str_contains($out,$receipt['payload']['expressNo'])
        && !str_contains($out,'encrypted_event') && !str_contains($out,'ref_key'),'audit emits counts only');
    verifyYC($auditSnapshot()===$badBefore,'audit never repairs or alters inconsistent evidence');

    // A deliberately oversized synthetic fixture must stop, not claim a partial pass.
    $seed=(array)DB::table('hfl_yangcheng_inbox')->first();
    unset($seed['id']);
    $many=[];
    for ($i=0;$i<245;$i++) $many[]=array_replace($seed,['event_id'=>(string)\Illuminate\Support\Str::uuid()]);
    foreach(array_chunk($many,50) as $chunk) DB::table('hfl_yangcheng_inbox')->insert($chunk);
    $over=$audit->inspect();
    verifyYC($over['result']==='scan_limit' && $over['events_checked']===0
        && !$over['scan_complete'] && !$over['activation_allowed'],'above 250 drafts refuses partial approval');
} finally { DB::rollBack(); }
DB::beginTransaction();
try {
    DB::table($jobs)->delete(); DB::table('hfl_yangcheng_event_refs')->delete(); DB::table('hfl_yangcheng_inbox')->delete();
    $emptyAudit=$audit->inspect();
    verifyYC($emptyAudit['result']==='no_evidence' && $emptyAudit['scan_complete']
        && !$emptyAudit['activation_allowed'],'empty inbox is not evidence of readiness');
} finally { DB::rollBack(); }
verifyYC($beforeAudit===$auditSnapshot(),'synthetic audit changes rolled back');
foreach ($counts as $table=>$before) verifyYC(DB::table($table)->count()===$before,'unchanged after audit '.$table);
echo "HFL YANGCHENG ".strtoupper($driver)." INTEGRITY AUDIT PASS\n";



if ($driver==='sqlite') {
    Schema::drop('hfl_yangcheng_photo_jobs');
    $probe=Request::create('/api/v1/china-sync/yangcheng-monitor','GET');
    $probe->setUserResolver(fn()=>new \App\Models\User(['role'=>'Super Admin','is_active'=>true]));
    verifyYC((new \App\Http\Controllers\Api\YangChengMonitor())($probe)->getStatusCode()===503,
        'missing photo table fails monitor closed');
    $newPhoto=$photoEvent; $newPhoto['eventId']=(string)\Illuminate\Support\Str::uuid();
    verifyYC($status($send($newPhoto,$token),503) && DB::table('hfl_yangcheng_inbox')->count()===6
        && DB::table('hfl_yangcheng_event_refs')->count()===10,'job failure rolls back inbox and references');
    Schema::drop('hfl_yangcheng_event_refs');
    $newReceipt=$receipt; $newReceipt['eventId']=(string)\Illuminate\Support\Str::uuid();
    verifyYC($status($send($newReceipt,$token),503) && DB::table('hfl_yangcheng_inbox')->count()===6,
        'index failure rolls back inbox and never ACKs');
    Schema::drop('hfl_yangcheng_inbox');
    verifyYC($status($send($receipt,$token),503),'unavailable storage never acknowledged');
}
echo "HFL YANGCHENG ".strtoupper($driver)." INBOX PASS\n";
