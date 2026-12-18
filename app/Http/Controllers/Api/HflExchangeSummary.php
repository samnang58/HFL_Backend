<?php
namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

final class HflExchangeSummary
{
    public function __invoke(Request $request)
    {
        $reply=fn(array $data,int $status=200)=>response()->json($data,$status)
            ->header('Cache-Control','private, no-store');
        $user=$request->user();
        if (!\App\Support\HflExchange::allowed()) return $reply([],404);
        if (!$user instanceof User || !$user->is_active || !$user->hasPermission('china_sync.view')) {
            return $reply([],403);
        }
        foreach (['customer_sync_logs','hfl_china_inbox','hfl_china_media'] as $table) {
            if (!Schema::hasTable($table)) return $reply(['message'=>'Exchange tables unavailable'],503);
        }
        if (\App\Support\HflExchange::storage() && config('hfl_exchange.summary_cache')===true) {
            $key='hfl:exchange:'.hash('sha256',config('app.url').'|'.DB::connection()->getDatabaseName());
            return $reply(\Illuminate\Support\Facades\Cache::remember($key,10,fn()=>$this->totals()));
        }
        return $reply($this->totals());
    }

    private function totals(): array
    {
        $out=DB::table('customer_sync_logs')->selectRaw(
            "COUNT(*) as total,
            COUNT(CASE WHEN status='pending' THEN 1 END) as pending,
            COUNT(CASE WHEN status IN ('synced','success') THEN 1 END) as synced,
            COUNT(CASE WHEN status='failed' THEN 1 END) as failed,
            COUNT(CASE WHEN status='pending' AND last_error IS NOT NULL THEN 1 END) as attention"
        )->first();
        $in=DB::table('hfl_china_inbox')->selectRaw(
            "COUNT(*) as total, COUNT(CASE WHEN state IN ('pending_review','needs_review') THEN 1 END) as pending"
        )->first();
        $media=DB::table('hfl_china_media')->selectRaw(
            "COUNT(*) as total,
            COUNT(CASE WHEN state='ready' THEN 1 END) as ready,
            COUNT(CASE WHEN state='pending' THEN 1 END) as pending,
            COUNT(CASE WHEN state='working' THEN 1 END) as working,
            COUNT(CASE WHEN state='failed' THEN 1 END) as failed"
        )->first();
        $counts=fn($row)=>array_map('intval',(array)$row);
        return ['customers'=>$counts($out),'events'=>$counts($in),'media'=>$counts($media),
            'as_of'=>now()->utc()->toIso8601String()];
    }
}
