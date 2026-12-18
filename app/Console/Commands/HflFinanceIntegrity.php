<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class HflFinanceIntegrity extends Command
{
    protected $signature = 'hfl:finance-integrity';
    protected $description = 'Read-only aggregate finance/link and timestamp review; no repair, writes or partner requests';

    public function handle(): int
    {
        $driver=DB::connection()->getDriverName();
        if (!in_array($driver,['mysql','sqlite'],true) || DB::connection()->getTablePrefix()!=='') return 1;
        $cast=$driver==='mysql'?'BINARY':'BLOB';
        $difference=static fn ($a,$b) => "(($a IS NULL) <> ($b IS NULL) OR CAST($a AS $cast) <> CAST($b AS $cast))";
        $checks=[];
        $links=[
            ['incomes','payment_id','payments','id'],
            ['incomes','invoice_id','invoices','id'],
            ['incomes','customer_id','customers','customer_id'],
            ['quotations','customer_id','customers','customer_id'],
            ['telegram_customer_links','customer_id','customers','customer_id'],
        ];
        try {
            foreach ($links as [$table,$column,$parent,$key]) {
                $checks["orphan/noncanonical $table.$column"]=(int) DB::scalar("SELECT COUNT(*) FROM $table c LEFT JOIN $parent p ON c.$column=p.$key
                    WHERE c.$column IS NOT NULL AND (p.id IS NULL OR length(c.$column)=0 OR CAST(c.$column AS $cast)<>CAST(p.$key AS $cast))");
            }
            $checks['duplicate income payment groups']=(int) DB::scalar('SELECT COUNT(*) FROM (SELECT payment_id FROM incomes WHERE payment_id IS NOT NULL GROUP BY payment_id HAVING COUNT(*)>1) d');
            $checks['payment-linked income mismatches']=(int) DB::scalar('SELECT COUNT(*) FROM incomes i JOIN payments p ON i.payment_id=p.id WHERE '
                .$difference('i.customer_id','p.customer_id').' OR '.$difference('i.invoice_id','p.invoice_id').' OR i.invoice_id IS NULL'
                .' OR i.amount<>p.amount OR i.amount IS NULL OR p.amount IS NULL OR i.is_test<>p.is_test');
            $checks['invoice-linked income mismatches']=(int) DB::scalar('SELECT COUNT(*) FROM incomes i JOIN invoices p ON i.invoice_id=p.id WHERE '
                .$difference('i.customer_id','p.customer_id').' OR i.is_test<>p.is_test');
            $checks['confirmed payments missing income']=(int) DB::scalar("SELECT COUNT(*) FROM payments p WHERE p.is_test=0 AND p.status='Confirmed'
                AND NOT EXISTS (SELECT 1 FROM incomes i WHERE i.payment_id=p.id AND i.is_test=0)");
            $checks['live invoice balance arithmetic']=(int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE is_test=0 AND (grand_total IS NULL OR paid_amount IS NULL OR outstanding IS NULL
                OR grand_total<0 OR paid_amount<0 OR outstanding<0 OR ABS(grand_total-paid_amount-outstanding)>0.00005)');
            $checks['live invoice confirmed payment total mismatch']=(int) DB::scalar("SELECT COUNT(*) FROM invoices i LEFT JOIN
                (SELECT invoice_id, SUM(amount) amount FROM payments WHERE is_test=0 AND status='Confirmed' GROUP BY invoice_id) p ON p.invoice_id=i.id
                WHERE i.is_test=0 AND ABS(i.paid_amount-COALESCE(p.amount,0))>0.00005");
            $checks['nonpositive live payment / income amounts']=(int) DB::scalar('SELECT
                (SELECT COUNT(*) FROM payments WHERE is_test=0 AND (amount IS NULL OR amount<=0))+
                (SELECT COUNT(*) FROM incomes WHERE is_test=0 AND (amount IS NULL OR amount<=0))');
            // No assumptions about timezones in historical or China partner data.
            foreach (['payments'=>'paid_at','incomes'=>'received_at','packages'=>'received_at','tracking_events'=>'event_at'] as $table=>$column) {
                $invalid=$dateOnly=0;
                foreach (DB::table($table)->select(['id',$column])->whereNotNull($column)->lazyById(1000) as $row) {
                    $v=(string)$row->$column;
                    if (!preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})(?: ([0-9]{2}):([0-9]{2}):([0-9]{2}))?$/D',$v,$m)
                        || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])
                        || (isset($m[4]) && ((int)$m[4]>23 || (int)$m[5]>59 || (int)$m[6]>59))) {
                        $invalid++;
                    } elseif (strlen($v)===10) {
                        $dateOnly++;
                    }
                }
                $checks["timestamp needs format/timezone review $table.$column"]=$invalid;
                $this->line("DATE ONLY $table.$column = $dateOnly");
            }
        } catch (\Throwable) {
            $this->error('STOP: required schema or query unavailable. No repairs performed.');
            return 1;
        }
        foreach ($checks as $label=>$count) $this->line(($count?'REVIEW ':'PASS ').$label.' = '.$count);
        $this->line('READ ONLY. Run under quiesced writes for a consistent review. SQLite sums are screening checks, not a financial certification.');
        return array_sum($checks)===0 ? 0 : 1;
    }
}
