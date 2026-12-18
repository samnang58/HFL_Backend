<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class HflPendingCustomers extends Command
{
    protected $signature = 'hfl:pending-customers';
    protected $description = 'Send up to five new staging records. Unconfirmed attempts require review.';

    public function handle(): int
    {
        if (!\App\Support\HflExchange::allowed() || config('hfl_exchange.schedule') !== true
            || config('hfl_exchange.push') !== true || config('china_customer_sync.enabled') !== true) {
            return self::FAILURE;
        }

        // A crash after dispatch is ambiguous. Surface it without automatic redelivery.
        DB::table('customer_sync_logs')->where('status','pending')->where('attempts','>',0)
            ->whereNull('last_error')->where(function ($q) {
                $q->whereNull('last_attempt_at')->orWhere('last_attempt_at','<=',now()->subMinutes(10));
            })->update(['last_error'=>'Delivery uncertain. Verify partner acknowledgement before retry.']);

        $failed = false;
        $rows = DB::table('customer_sync_logs')->where('status', 'pending')
            ->where('attempts', 0)->whereNull('last_error')->orderBy('id')->limit(5)->get();
        foreach ($rows as $row) {
            if ($this->call('hfl:push-customer', ['code' => $row->customer_id,
                '--send' => true, '--initial' => true]) !== self::SUCCESS) {
                $failed = true;
                DB::table('customer_sync_logs')->where('id', $row->id)
                    ->where('updated_at', $row->updated_at)->where('status', 'pending')
                    ->where('attempts', 0)->whereNull('last_error')
                    ->update(['last_error' => 'Check customer eligibility and staging configuration.']);
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
