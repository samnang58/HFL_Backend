<?php
namespace App\Console\Commands;

use App\Support\PaymentDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class HflCashReview extends Command
{
    protected $signature='hfl:cash-review {payment?} {cash?} {--currency=} {--link}';
    protected $description='Reconcile existing payments and cash receipts. Never create a cash movement.';

    public function handle(): int
    {
        if (!extension_loaded('bcmath') || bcsub('2.5000','1.2500',4)!=='1.2500') {
            $this->error('BCMath required'); return 1;
        }
        $pid=$this->argument('payment');
        $cid=$this->argument('cash');
        if (!$pid && !$cid && !$this->option('link')) {
            $base=DB::table('payments as p')->where('p.is_test',false)
                ->leftJoin('cash_transactions as t',fn($j)=>$j->on('p.id','=','t.reference_id')->where('t.reference_type','Payment'))
                ->leftJoin('cash_accounts as a','t.cash_account_id','=','a.id');
            $duplicates=DB::table('cash_transactions')->where('reference_type','Payment')
                ->select('reference_id')->groupBy('reference_id')->havingRaw('COUNT(*) > 1');
            $duplicateCount=DB::query()->fromSub($duplicates,'duplicates')->count();
            $missing=(clone $base)->where('p.status','Confirmed')->whereNull('t.id')->count();
            $issues=(clone $base)->whereNotNull('t.id')->where(function($q) {
                $q->whereNull('a.id')->orWhereNull('p.status')->orWhere('p.status','<>','Confirmed')
                    ->orWhereNull('p.paid_at')->orWhereNull('p.amount')
                    ->orWhereRaw('DATE(p.paid_at) <> DATE(t.transaction_at)')->orWhere('t.transaction_type','<>','Income')
                    ->orWhereColumn('p.amount','<>','t.amount')->orWhereColumn('a.currency','<>','t.currency');
            })->count();
            $orphans=DB::table('cash_transactions as t')->leftJoin('payments as p','t.reference_id','=','p.id')
                ->where('t.reference_type','Payment')->where(fn($q)=>$q->whereNull('p.id')->orWhere('p.is_test',true))->count();
            $this->line("Unlinked payments=$missing mismatched receipts=$issues orphan references=$orphans duplicate references=$duplicateCount");
            return ($missing+$issues+$orphans+$duplicateCount)>0 ? 1 : 0;
        }
        $currency=$this->option('currency');
        if (!ctype_digit((string)$pid) || !ctype_digit((string)$cid) || !in_array($currency,['USD','KHR'],true)) return 1;
        return DB::transaction(function()use($pid,$cid,$currency) {
            $p=DB::table('payments')->where('id',$pid)->where('is_test',false)->lockForUpdate()->first();
            $t=DB::table('cash_transactions')->where('id',$cid)->lockForUpdate()->first();
            if (!$p || !$t || $t->transaction_type!=='Income' || $t->currency!==$currency || $p->status!=='Confirmed' || !$p->paid_at
                || substr($p->paid_at,0,10)!==substr($t->transaction_at,0,10)
                || !($units=PaymentDecimal::units($p->amount)) || $units!==PaymentDecimal::units($t->amount)
                || !$p->invoice_id || !DB::table('invoices')->where('id',$p->invoice_id)->where('customer_id',$p->customer_id)
                    ->where('is_test',false)->exists()) return 1;
            $account=DB::table('cash_accounts')->where('id',$t->cash_account_id)->lockForUpdate()->first();
            if (!$account || $account->currency!==$currency) return 1;
            if ($t->reference_type==='Payment' && (string)$t->reference_id===(string)$p->id) {
                if (DB::table('cash_transactions')->where('reference_type','Payment')->where('reference_id',$p->id)->count()!==1) return 1;
                $this->info('Already linked'); return 0;
            }
            if ($t->reference_type!==null || $t->reference_id!==null || $t->transfer_group!==null || !$account->is_active
                || DB::table('cash_transactions')->where('reference_type','Payment')->where('reference_id',$p->id)->exists()
                || DB::table('financial_closings')->where('status','Closed')->where('currency',$currency)
                    ->whereDate('period_start','<=',substr($t->transaction_at,0,10))
                    ->whereDate('period_end','>=',substr($t->transaction_at,0,10))->lockForUpdate()->exists()) return 1;
            $this->line("Payment $pid and cash entry $cid match by amount and day. Verify currency and receipt independently.");
            if (!$this->option('link')) return 0;
            if (!app()->environment(['testing','staging'])) return 1;
            return DB::table('cash_transactions')->where('id',$cid)->whereNull('reference_type')->whereNull('reference_id')
                ->update(['reference_type'=>'Payment','reference_id'=>$p->id,'updated_at'=>now()])===1 ? 0 : 1;
        });
    }
}
