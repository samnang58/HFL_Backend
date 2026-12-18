<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * Builds and validates the draft provider query contract.
 * No HTTP transport, token persistence, scheduler, controller or write operation.
 */
final class YangChengQueryDraft
{
    private const BASE = 'https://ycserver.zq-zn.com/api/hfl/v1/';
    private const ROUTES = [
        'packages/receipt'=>['ExpressNo',false],
        'waybills/detail'=>['WaybillNumber',false],
        'waybills/packages'=>['WaybillNumber',true],
        'packages/photos'=>['ExpressId',false],
        'waybills/containers'=>['WaybillNumber',true],
        'containers/waybills'=>['InsideNo',true],
        'waybills/status'=>['WaybillNumber',false],
        'waybills/tracking-events'=>['WaybillNumber',true],
    ];
    public const MAX_RESPONSE=1048576;

    private static function check(bool $ok): void
    {
        if (!$ok) throw new InvalidArgumentException('Invalid draft YangCheng query data');
    }
    private static function gate(): void
    {
        if (!app()->environment(['local','testing']) || config('hfl_yangcheng.query_review')!==true)
            throw new RuntimeException('Draft query review disabled');
    }
    private static function text(mixed $s,int $max=128): string
    {
        self::check(is_string($s) && trim($s)!=='' && mb_strlen($s,'UTF-8')<=$max
            && preg_match('/[\p{Cc}\p{Cf}]/u',$s)===0);
        return $s;
    }
    private static function obj(mixed $v,array $required,array $optional=[]): array
    {
        self::check($v instanceof stdClass);
        $r=get_object_vars($v);
        self::check(!array_diff($required,array_keys($r)) && !array_diff(array_keys($r),array_merge($required,$optional)));
        return $r;
    }
    private static function items(mixed $v,int $max): array
    {
        self::check(is_array($v) && count($v)<=$max);
        return $v;
    }
    private static function countValue(mixed $v): int
    {
        self::check(is_int($v) && $v>=0 && $v<=9007199254740991);
        return $v;
    }
    private static function number(mixed $v): void
    {
        self::check((is_int($v)||is_float($v)) && is_finite((float)$v) && $v>=0);
    }
    private static function noRepeat(array &$seen,string $id): void
    {
        $k='id:'.$id;
        self::check(!isset($seen[$k]));
        $seen[$k]=true;
    }
    private static function args(string $route,string $id,?int $pageSize,?string $cursor): array
    {
        self::check(isset(self::ROUTES[$route]));
        [$field,$paged]=self::ROUTES[$route];
        self::text($id);
        self::check($paged || ($pageSize===null && $cursor===null));
        if ($paged) {
            self::check($pageSize===null || ($pageSize>=1 && $pageSize<=100));
            if ($cursor!==null) self::text($cursor,2048);
        }
        return [$field,$paged,$pageSize??50];
    }

    /** Returns a prepared private request to the test caller only. Never log this array. */
    public function request(string $route,string $id,#[\SensitiveParameter] string $token,?int $pageSize=null,?string $cursor=null): array
    {
        self::gate();
        [$field,$paged,$size]=self::args($route,$id,$pageSize,$cursor);
        self::check(strlen($token)>=1 && strlen($token)<=4096
            && preg_match('/[\x00-\x20\x7f]/',$token)===0);
        // Credential is opaque; don't concatenate, trim, split or guess its components.
        $json=['Token'=>$token,$field=>$id];
        if ($paged) {
            $json['PageSize']=$size;
            if ($cursor!==null) $json['Cursor']=$cursor;
        }
        return ['method'=>'POST','url'=>self::BASE.$route,
            'headers'=>['Accept'=>'application/json','Content-Type'=>'application/json'],'json'=>$json];
    }

    /** Validate URL syntax and explicitly approved host only. This does not prove network safety. */
    public static function photoUrl(mixed $url): string
    {
        self::gate();
        self::text($url,2048);
        $parts=parse_url($url);
        self::check(is_array($parts) && ($parts['scheme']??null)==='https'
            && isset($parts['host'],$parts['path']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port']) && !isset($parts['fragment']) && !str_contains($url,chr(92))
            && filter_var($url,FILTER_VALIDATE_URL)!==false && strlen($url)<=2048);
        $host=$parts['host'];
        $allowed=explode(',',(string)config('hfl_yangcheng.photo_hosts'));
        self::check(in_array($host,$allowed,true) && str_contains($host,'.')
            && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)!==false
            && filter_var($host,FILTER_VALIDATE_IP)===false && !str_ends_with($host,'.')
            && str_starts_with($url,'https://'.$host.'/'));
        return $url;
    }
    private static function receipt(mixed $item,?string $expected=null): array
    {
        $r=self::obj($item,['expressId','expressNo','statusCode','receivedAt']);
        self::text($r['expressId']); self::text($r['expressNo']);
        self::check($expected===null || $r['expressNo']===$expected);
        self::check(in_array($r['statusCode'],['WAREHOUSE_RECEIVED','WAITING_FOR_RECEIPT'],true));
        if ($r['statusCode']==='WAREHOUSE_RECEIVED') YangChengEvent::utc($r['receivedAt']);
        else self::check($r['receivedAt']===null);
        return $r;
    }
    private static function measurement(mixed $item): ?array
    {
        if ($item===null) return null;
        $m=self::obj($item,['marks','goodsType','goodsName','details']);
        foreach (['marks','goodsType','goodsName'] as $key) self::text($m[$key],512);
        $details=[]; $seen=[];
        foreach (self::items($m['details'],500) as $item) {
            $d=self::obj($item,['volumeId','expressId','lengthCm','widthCm','heightCm','weightKg','volumeM3','quantity']);
            self::noRepeat($seen,self::text($d['volumeId']));
            if ($d['expressId']!==null) self::text($d['expressId']);
            foreach (['lengthCm','widthCm','heightCm','weightKg','volumeM3'] as $key) self::number($d[$key]);
            self::check(self::countValue($d['quantity'])>0);
            $details[]=$d;
        }
        self::check($details!==[]);
        $m['details']=$details;
        return $m;
    }
    private static function tracking(mixed $item,string $id,bool $history): array
    {
        $required=['statusCode','statusName','occurredAt'];
        if ($history) $required=array_merge($required,['trackingEventId','waybillNumber']);
        $r=self::obj($item,$required,$history?['location','remarks']:['waybillNumber','trackingEventId','location','remarks']);
        if (array_key_exists('waybillNumber',$r)) self::check(self::text($r['waybillNumber'])===$id);
        if (array_key_exists('trackingEventId',$r)) self::text($r['trackingEventId']);
        self::text($r['statusCode']); self::text($r['statusName'],512);
        foreach (['location','remarks'] as $field) if (isset($r[$field])) self::text($r[$field],2048);
        YangChengEvent::utc($r['occurredAt']);
        return $r;
    }

    /** Validated response remains private evidence, never a customer authorization or import. */
    public function response(string $route,string $id,int $httpStatus,string $contentType,
        #[\SensitiveParameter] string $raw,?int $pageSize=null,?string $cursor=null): array
    {
        self::gate();
        [, $paged,$size]=self::args($route,$id,$pageSize,$cursor);
        if ($httpStatus!==200) throw new RuntimeException('Provider query did not succeed');
        self::check(strtolower(trim(explode(';',$contentType,2)[0]))==='application/json');
        $top=self::obj(YangChengEvent::strictJson($raw,self::MAX_RESPONSE),$paged?['data','nextCursor']:['data']);
        $next=null;
        if ($paged && $top['nextCursor']!==null) {
            $next=self::text($top['nextCursor'],2048);
            self::check($next!==$cursor);
        }
        $data=$top['data']; $seen=[]; $out=[];
        switch ($route) {
            case 'packages/receipt':
                foreach (self::items($data,100) as $item) {
                    $r=self::receipt($item,$id); self::noRepeat($seen,$r['expressId']); $out[]=$r;
                }
                break;
            case 'waybills/detail':
                $out=self::obj($data,['waybillNumber','parcelCount','receivedCount']);
                self::check(self::text($out['waybillNumber'])===$id
                    && self::countValue($out['receivedCount'])<=self::countValue($out['parcelCount']));
                break;
            case 'waybills/packages':
                $out=self::obj($data,['waybillNumber','ExpressData','measurement']);
                self::check(self::text($out['waybillNumber'])===$id);
                $parcels=[];
                foreach (self::items($out['ExpressData'],$size) as $item) {
                    $r=self::receipt($item); self::noRepeat($seen,$r['expressId']); $parcels[]=$r;
                }
                $out['ExpressData']=$parcels;
                $out['measurement']=self::measurement($out['measurement']);
                break;
            case 'packages/photos':
                foreach (self::items($data,100) as $item) {
                    $url=self::photoUrl($item); self::noRepeat($seen,$url); $out[]=$url;
                }
                break;
            case 'waybills/containers':
                $inside=[];
                foreach (self::items($data,$size) as $item) {
                    $r=self::obj($item,['containerId','insideNo']);
                    self::noRepeat($seen,self::text($r['containerId']));
                    self::noRepeat($inside,self::text($r['insideNo']));
                    $out[]=$r;
                }
                break;
            case 'containers/waybills':
                foreach (self::items($data,$size) as $item) {
                    $r=self::obj($item,['waybillNumber']);
                    self::noRepeat($seen,self::text($r['waybillNumber'])); $out[]=$r;
                }
                break;
            case 'waybills/status':
                // The draft describes fields but omits a full response example.
                $out=self::tracking($data,$id,false);
                break;
            case 'waybills/tracking-events':
                $last=null;
                foreach (self::items($data,$size) as $item) {
                    $r=self::tracking($item,$id,true);
                    self::noRepeat($seen,$r['trackingEventId']);
                    $utc=YangChengEvent::utc($r['occurredAt']);
                    self::check($last===null || $utc>=$last);
                    $last=$utc; $out[]=$r;
                }
                break;
        }
        return ['draftOnly'=>true,'ownershipVerified'=>false,'data'=>$out,'nextCursor'=>$next];
    }
}
