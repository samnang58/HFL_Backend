<?php
namespace App\Http\Middleware;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
class AuditMutations {
 public function handle(Request $request, Closure $next){
  $response=$next($request);
  if(in_array(strtoupper($request->method()),['POST','PUT','PATCH','DELETE'],true) && $request->route()){
   try {
    $user=$request->user();

    // audit_logs.user_id references users, not customers.
    $staffUser = $user instanceof User ? $user : null;
    $customer = $user instanceof Customer ? $user : null;

    $actorType = match (true) {
        $customer !== null => 'customer',
        $staffUser !== null =>
            $staffUser->role === 'china_customer_api'
                ? 'partner'
                : 'staff',
        default => 'anonymous',
    };

    $actorId = $staffUser?->id ?? $customer?->id;

    $actorName = $staffUser?->name
        ?? ($customer !== null ? 'Customer' : 'System');
    $routeName=$request->route()->getName();
    $path=$request->path();
    $segments=explode('/',$path);
    $entityType=$segments[2] ?? null;
    if($entityType==='v1') $entityType=$segments[3] ?? null;
    $entityId=null;
    foreach($request->route()->parameters() as $v){ if(is_scalar($v) && preg_match('/^\d+$/',(string)$v)){ $entityId=(string)$v; break; } }
    $action=strtoupper($request->method()).' '.($routeName ?: $path);
    AuditLog::create([
      'user_id'=>$staffUser?->id,'user_name'=>$actorName,'action'=>substr($action,0,50),
      'method'=>strtoupper($request->method()),'route'=>$path,'entity_type'=>$entityType,'entity_id'=>$entityId,
      'status'=>$response->getStatusCode()<400?'success':'failed','response_code'=>$response->getStatusCode(),
      'ip_address'=>$request->ip(),'user_agent'=>substr((string)$request->userAgent(),0,1000),
      // Never persist arbitrary query parameters in audit logs.
      // They may contain credentials, tokens or personal information.
      'metadata'=>[
          'route_name'=>$routeName,
          'query'=>[],
          'actor_type'=>$actorType,
          'actor_id'=>$actorId,
      ],
    ]);
   } catch(\Throwable $e) { /* audit must never break business requests */ }
  }
  return $response;
 }
}
