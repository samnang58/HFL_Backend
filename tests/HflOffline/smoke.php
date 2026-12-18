<?php
use Illuminate\Support\Facades\{Artisan,Crypt,DB,Http};
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$kernel=$app->make(Kernel::class);
$kernel->bootstrap();
function checkHfl($pass,$name) {
    if (!$pass) throw new RuntimeException('FAIL '.$name);
    echo 'PASS '.$name.PHP_EOL;
}
checkHfl($app->environment('testing') && config('database.default')==='sqlite'
    && DB::connection()->getDatabaseName()===':memory:', 'temporary SQLite only');
Http::preventStrayRequests();
DB::statement('create table customers (id integer primary key, customer_id text, customer_code text, full_name text, status text, updated_at datetime)');
DB::statement('create table customer_id_prefixes (prefix text)');
DB::table('customer_id_prefixes')->insert(['prefix'=>'KH']);
DB::table('customers')->insert(['id'=>1,'customer_id'=>'KH0007','customer_code'=>'KH0007','full_name'=>'Fixture','status'=>'Active']);
foreach (['2026_12_03_160009_create_customer_sync_logs_table','2026_12_16_120000_create_hfl_china_inbox'] as $m)
    (require "database/migrations/$m.php")->up();
DB::table('customer_sync_logs')->insert(['customer_id'=>'KH0007','updated_at'=>now()]);
$secret=bin2hex(random_bytes(32));
$event=json_decode(file_get_contents('waybill.json'),true);
$send=function($data,$offset=0,$bad=false) use($kernel,$secret) {
    $raw=json_encode($data);
    $ts=(string)(time()+$offset);
    $r=Request::create('/api/partner/china/waybills','POST',[],[],[],[
        'CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json',
        'HTTP_X_HFL_TIMESTAMP'=>$ts,'HTTP_X_HFL_SIGNATURE'=>$bad?'bad':hash_hmac('sha256',$ts.'.'.$raw,$secret),
    ],$raw);
    return $kernel->handle($r)->getStatusCode();
};
checkHfl($send($event)===404,'off by default');
config(['hfl_exchange.receive'=>true,'hfl_exchange.secret'=>$secret,'hfl_exchange.image_host'=>'images.example.invalid']);
checkHfl($send($event,0,true)===401,'bad signature');
checkHfl($send($event,-600)===401,'expired signature');
checkHfl($send(['shipping_mark'=>'KH1111']+$event)===422,'wrong mark');
checkHfl($send(['customer_id'=>'KH1111','shipping_mark'=>'KH1111']+$event)===422,'unknown customer');
checkHfl($send(['image_urls'=>['https://other.invalid/x']]+$event)===422,'unapproved image host');
checkHfl($send($event)===202,'inbox received');
checkHfl($send($event)===200,'duplicate safe');
checkHfl($send(['weight_kg'=>8]+$event)===409,'conflicting replay');
checkHfl(DB::table('hfl_china_inbox')->count()===1 && Crypt::decryptString(DB::table('hfl_china_inbox')->value('encrypted_event'))===json_encode($event),'one encrypted event');
DB::statement('alter table customer_sync_logs add column delivery_key text');
DB::statement('alter table customer_sync_logs add column delivery_hash text');
$push=fn($send)=>Artisan::call('hfl:push-customer',['code'=>'KH0007','--send'=>$send]);
checkHfl($push(false)===0 && $push(true)===1,'preview only by default');
Http::assertNothingSent();
config(['hfl_exchange.push'=>true,'china_customer_sync.enabled'=>true,
    'china_customer_sync.base_url'=>'https://partner.example.invalid',
    'china_customer_sync.endpoint'=>'/customers','china_customer_sync.token'=>bin2hex(random_bytes(32))]);
$calls=[];
Http::fake(['https://partner.example.invalid/*'=>function($r) use (&$calls) {
    $key=$r->header('Idempotency-Key')[0];
    $calls[]=$key;
    checkHfl($r->data()===['customer_id'=>'KH0007','shipping_mark'=>'KH0007','status'=>'active'],'outbound fields');
    return Http::response(['accepted'=>true,'customer_id'=>'KH0007','idempotency_key'=>count($calls)===1?'wrong':$key],200);
}]);
checkHfl(Artisan::call('hfl:pending-customers')===1 && !$calls,'scheduler disabled');
config(['hfl_exchange.schedule'=>true]);
checkHfl(Artisan::call('hfl:pending-customers')===1 && count($calls)===1 && DB::table('customer_sync_logs')->value('status')==='pending','wrong acknowledgement');
checkHfl(Artisan::call('hfl:pending-customers')===0 && count($calls)===1,'scheduler skips uncertain delivery');
checkHfl($push(true)===1 && count($calls)===1,'no unreviewed replay');
DB::table('customer_sync_logs')->update(['last_error'=>null,'last_attempt_at'=>now()->subMinutes(15)]);
checkHfl(Artisan::call('hfl:pending-customers')===0 && count($calls)===1 &&
    DB::table('customer_sync_logs')->value('last_error')!==null,'stale dispatch surfaced');
DB::table('customers')->update(['updated_at'=>now()->addDay()]);
checkHfl(Artisan::call('hfl:push-customer',['code'=>'KH0007','--send'=>true,'--retry-reviewed'=>true])===0 && DB::table('customer_sync_logs')->value('status')==='synced','verified acknowledgement');
checkHfl($push(true)===1 && count($calls)===2 && $calls[0]===$calls[1],'stable retry and no resend');
echo "HFL EXCHANGE OFFLINE PASS\n";

(require 'database/migrations/2026_12_16_130000_create_hfl_china_media.php')->up();
$run=fn()=>Artisan::call('hfl:china-media',['--limit'=>5]);
checkHfl($run()===1,'media disabled by default');
config(['hfl_media.enabled'=>true]);
$media=new class extends \App\Services\HflChinaMedia {
    public array $objects=[];
    public bool $simulateFailure=false;
    public function fetch(string $url):string {
        if ($this->simulateFailure) throw new RuntimeException('fake unavailable');
        if (!function_exists('imagejpeg')) return 'test-stub';
        $img=imagecreatetruecolor(640,480);
        ob_start();
        imagejpeg($img);
        return ob_get_clean();
    }
    public function variants(string $bytes):array {
        return $bytes==='test-stub' ? ['full'=>'fake-large','thumb'=>'fake-small'] : parent::variants($bytes);
    }
    public function upload(string $key,string $bytes):void { $this->objects[$key]=$bytes; }
};
$app->instance(\App\Services\HflChinaMedia::class,$media);
$event['event_id']='15c856cf-4202-4168-8436-b32b34289abb';
checkHfl($send($event)===202 && $send($event)===200,'new media event and retry');
$jobs=fn()=>DB::table('hfl_china_media');
checkHfl($jobs()->count()===2 && !$media->objects,'no image transfer in API request');
checkHfl($run()===0 && $jobs()->where('state','ready')->count()===2 && count($media->objects)===4,'two images, four simulated objects');
if (function_exists('imagejpeg')) {
    foreach ($media->objects as $key=>$body) {
        $size=getimagesizefromstring($body);
        checkHfl($size[2]===IMAGETYPE_JPEG && $size[0]===(str_ends_with($key,'thumb.jpg')?320:640),'GD sizes');
    }
} else echo "SKIP GD missing. Simulated variants only. Install GD JPEG before staging.\n";
checkHfl($run()===0 && $jobs()->max('attempts')==1,'no repeated work');
$event['event_id']='15c856cf-4202-4168-8436-b32b34289abc';
$event['image_urls']=array_slice($event['image_urls'],0,1);
$media->simulateFailure=true;
checkHfl($send($event)===202 && $run()===1 && $jobs()->where('state','pending')->count()===1,'failed download deferred');
checkHfl($run()===0,'delay respected');
$media->simulateFailure=false;
$jobs()->where('state','pending')->update(['available_at'=>now()->subMinute()]);
checkHfl($run()===0 && $jobs()->where('state','ready')->count()===3,'retry successful');
foreach (['http://images.example.invalid/x','https://images.example.invalid.evil.invalid/x'] as $url) {
    try { $media->host($url); $blocked=false; } catch (RuntimeException) { $blocked=true; }
    checkHfl($blocked,'source restriction');
}
try { $media->variants('bad content'); $blocked=false; } catch (RuntimeException) { $blocked=true; }
checkHfl($blocked,'invalid bytes blocked');
echo "HFL MEDIA OFFLINE PASS\n";

(require 'database/migrations/2026_12_16_140000_add_photo_package_to_hfl_china_inbox.php')->up();
DB::statement('alter table customers add column sales_owner_id integer');
DB::table('customers')->update(['sales_owner_id'=>12]);
DB::statement('create table packages (id integer primary key, customer_id text, tracking_number text, china_waybill_number text)');
DB::table('packages')->insert(['id'=>10,'customer_id'=>'KH0007','tracking_number'=>'CN-DEMO-001']);
$access=new class extends \App\Services\HflPhotoAccess {
    public function sign(string $key): string { return 'https://private.example.invalid/'.$key; }
};
$app->instance(\App\Services\HflPhotoAccess::class,$access);
$controller=new \App\Http\Controllers\Api\HflChinaPhotos;
$user=new \App\Models\User;
$user->forceFill(['id'=>12,'role'=>'Sales','permissions'=>['packages.view'],'is_active'=>true]);
$get=function($photo=null) use($controller,$user,$access) {
    $r=Request::create('/api/v1/packages/10/china-photos','GET',$photo===null?[]:['photo'=>$photo]);
    $r->setUserResolver(fn()=>$user);
    return $controller($r,$access,'10');
};
$route=app('router')->getRoutes()->match(Request::create('/api/v1/packages/10/china-photos','GET'));
checkHfl(!array_diff(['auth:sanctum','active-staff','permission:packages.view'],$route->gatherMiddleware()),'staff route guards');
checkHfl($get()->status()===404,'gallery disabled');
config(['hfl_media.gallery'=>true]);
checkHfl($get()->getData(true)['photos']===[],'unreviewed hidden');
$review=fn($flag)=>Artisan::call('hfl:photo-review',['event'=>$event['event_id'],'package'=>'10',$flag=>true]);
checkHfl($review('--approve')===0,'specific photo binding');
$list=$get()->getData(true)['photos'];
checkHfl(count($list)===1 && str_ends_with($list[0]['url'],'/thumb.jpg'),'owner thumbnail');
$id=$list[0]['id'];
checkHfl(str_ends_with($get($id)->getData(true)['photos'][0]['url'],'/full.jpg'),'owner large image');
checkHfl($get('99999')->status()===404,'unknown photo');
$user->id=13;
checkHfl($get($id)->status()===404,'other sales denied');
$user->permissions=['packages.view','packages.photos.all'];
checkHfl($get($id)->status()===200,'explicit shared photo permission');
$user->permissions=['packages.view'];
$user->role='Super Admin';
checkHfl($get()->status()===200,'super admin');
$user->is_active=false;
checkHfl($get()->status()===404,'inactive denied');
$user->is_active=true;
$user->role='Sales';
$user->id=12;
$user->permissions=[];
checkHfl($get()->status()===404,'permission required');
$user->permissions=['packages.view'];
DB::table('packages')->update(['china_waybill_number'=>'OTHER']);
checkHfl($get($id)->status()===404,'wrong waybill hidden');
DB::table('packages')->update(['china_waybill_number'=>null]);
checkHfl($review('--revoke')===0 && $get($id)->status()===404,'revoked binding');
echo "HFL GALLERY OFFLINE PASS\n";

$summaryRoute=app('router')->getRoutes()->match(Request::create('/api/v1/china-sync/exchange-summary','GET'));
checkHfl(!array_diff(['auth:sanctum','active-staff','permission:china_sync.view'],$summaryRoute->gatherMiddleware()),'summary guards');
$summary=new \App\Http\Controllers\Api\HflExchangeSummary;
$r=Request::create('/api/v1/china-sync/exchange-summary','GET');
$r->setUserResolver(fn()=>$user);
checkHfl($summary($r)->status()===403,'packages permission alone denied');
$user->permissions=['china_sync.view'];
$user->is_active=false;
checkHfl($summary($r)->status()===403,'inactive staff denied');
$user->is_active=true;
$stats=$summary($r)->getData(true);
checkHfl($stats['customers']['synced']===1 && $stats['events']['pending']===3 && $stats['media']['ready']===3,'summary reconciles fixtures');
DB::table('customer_sync_logs')->insert(['customer_id'=>'KH0101','status'=>'pending','last_error'=>'private-fixture']);
DB::table('hfl_china_media')->where('id',1)->update(['state'=>'failed']);
$res=$summary($r);
$stats=$res->getData(true);
checkHfl($stats['customers']['attention']===1 && $stats['media']['failed']===1,'summary failure counts');
checkHfl(!str_contains($res->getContent(),'KH0101') && !str_contains($res->getContent(),'private-fixture') && !str_contains($res->getContent(),'CN-DEMO'),'no personal fields');
echo "HFL MONITOR OFFLINE PASS\n";

$user->permissions=['packages.view'];
DB::transaction(function () use ($event,$user,$controller,$access) {
    $template=(array)DB::table('hfl_china_media')->where('event_id',$event['event_id'])->first();
    DB::table('hfl_china_inbox')->where('event_id',$event['event_id'])->update(['photo_package_id'=>10]);
    DB::table('hfl_china_media')->where('event_id',$event['event_id'])->delete();
    unset($template['id']);
    for ($slot=0;$slot<25;$slot++) {
        $template['slot']=$slot;
        $template['state']='ready';
        $template['thumb_key']='hfl/china/'.$event['event_id'].'/'.$slot.'/'.str_repeat('a',64).'/thumb.jpg';
        DB::table('hfl_china_media')->insert($template);
    }
    $page=function($args) use ($controller,$access,$user) {
        $r=Request::create('/photos','GET',$args);
        $r->setUserResolver(fn()=>$user);
        return $controller($r,$access,'10');
    };
    $one=$page([])->getData(true);
    $two=$page(['before'=>$one['next_before']])->getData(true);
    checkHfl(count($one['photos'])===24 && count($two['photos'])===1 && $two['next_before']===null
        && count(array_unique(array_column([...$one['photos'],...$two['photos']],'id')))===25,'24 + 1 distinct photos');
    checkHfl($page(['before'=>'-1'])->status()===422,'reject invalid cursor');
    $user->id=13;
    checkHfl($page(['before'=>$one['next_before']])->status()===404,'recheck owner on page two');
});
echo "HFL EXTENDED OFFLINE PASS\n";
