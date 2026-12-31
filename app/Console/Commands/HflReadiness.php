<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Schema};

final class HflReadiness extends Command
{
    protected $signature='hfl:readiness {--china} {--database-only : Check only the MySQL session}';
    protected $description='Check deployed runtime without writing business records or calling the partner';

    private function databaseReady(): bool
    {
        return DB::connection()->getDriverName()==='mysql'
            && (int)DB::scalar('SELECT @@FOREIGN_KEY_CHECKS')===1
            && !empty((DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'"))->Value);
    }

    public function handle(): int
    {
        if ($this->option('database-only')) {
            try {
                $ready = $this->databaseReady();
            } catch (\Throwable) {
                $ready = false;
            }
            $this->line($ready ? 'PASS database' : 'CHECK database');
            return $ready ? self::SUCCESS : self::FAILURE;
        }

        $checks=[
            'YangCheng draft off'=>config('hfl_yangcheng.integrity_audit')===false && config('hfl_yangcheng.monitor')===false && config('hfl_yangcheng.receive')===false && config('hfl_yangcheng.customer_review')===false && config('hfl_yangcheng.logistics_review')===false && config('hfl_yangcheng.query_review')===false
                && config('hfl_yangcheng.photo_worker')===false && config('hfl_yangcheng.photo_review')===false && config('hfl_yangcheng.photo_hosts')==='' && config('hfl_yangcheng.inbound_token')==='',
            'PHP'=>PHP_VERSION_ID>=80401 && PHP_INT_SIZE===8,
            'production'=>app()->environment('production') && config('app.debug')===false,
            'origin'=>str_starts_with((string)config('app.url'),'https://'),
            'app key'=>strlen((string)config('app.key'))>=32,
            'queue'=>in_array(config('queue.default'),['database','redis'],true),
            'persistent locks'=>in_array(config('cache.default'),['database','redis'],true),
        ];
        foreach (['pdo_mysql','openssl','intl','bcmath','gd','curl'] as $ext) $checks[$ext]=extension_loaded($ext);
        $checks['GD JPEG']=function_exists('imagejpeg') && (gd_info()['JPEG Support']??false);
        try {
            $checks['database']=$this->databaseReady();
            $checks['schema']=Schema::hasTable('hfl_waybill_links') && Schema::hasColumn('packages','notification_revision')
                && Schema::hasColumn('customer_sync_logs','delivery_key') && Schema::hasColumn('hfl_china_inbox','media_checked_at');
            $checks['YangCheng inbox']=Schema::hasTable('hfl_yangcheng_inbox') && Schema::hasTable('hfl_yangcheng_event_refs')
                && Schema::hasColumn('hfl_yangcheng_inbox','refs_key_tag') && Schema::hasTable('hfl_yangcheng_photo_jobs');
            $checks['finance foreign keys']=true;
            foreach ([
                ['incomes','payment_id','payments','id'],
                ['incomes','invoice_id','invoices','id'],
                ['incomes','customer_id','customers','customer_id'],
                ['quotations','customer_id','customers','customer_id'],
                ['telegram_customer_links','customer_id','customers','customer_id'],
            ] as [$table,$column,$parent,$key]) {
                $found=false;
                foreach (Schema::getForeignKeys($table) as $fk) {
                    if ($fk['columns']===[$column] && $fk['foreign_table']===$parent && $fk['foreign_columns']===[$key]
                        && in_array(strtolower($fk['on_delete']),['restrict','no action'],true)
                        && in_array(strtolower($fk['on_update']),['restrict','no action'],true)) $found=true;
                }
                $checks['finance foreign keys']=$checks['finance foreign keys'] && $found;
            }
            $checks['unique payment income']=false;
            foreach (Schema::getIndexes('incomes') as $index) {
                if ($index['name']==='hfl17_income_payment_unique' && $index['unique'] && $index['columns']===['payment_id']) {
                    $checks['unique payment income']=true;
                }
            }
            $ran=DB::table('migrations')->pluck('migration')->all();
            $checks['ledger']=!array_diff(array_map(fn($path)=>basename($path,'.php'),glob(database_path('migrations/*.php'))),$ran);
        } catch (\Throwable) { $checks['database']=false; }
        if (config('hfl_exchange.production')===true && !$this->option('china')) $checks['require --china']=false;
        if ($this->option('china')) {
            $secret=(string)config('hfl_exchange.secret');
            $token=(string)config('china_customer_sync.token');
            $checks['independent secrets']=strlen($secret)>=32 && strlen($token)>=32 && $token!==$secret;
            $checks['image host']=(bool)filter_var(config('hfl_exchange.image_host'),FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME);
            $checks['partner endpoint']=str_starts_with((string)config('china_customer_sync.base_url'),'https://')
                && str_starts_with((string)config('china_customer_sync.endpoint'),'/');
            $checks['separate importer']=!config('hfl_erpnext_auto.china_sync_enabled');
            $checks['bucket configured']=config('filesystems.disks.s3.driver')==='s3'
                && !empty(config('filesystems.disks.s3.bucket')) && !empty(config('filesystems.disks.s3.region'))
                && (!config('filesystems.disks.s3.endpoint') || str_starts_with(config('filesystems.disks.s3.endpoint'),'https://'));
        }
        foreach ($checks as $name=>$ok) $this->line(($ok?'PASS ':'CHECK ').$name);
        return in_array(false,$checks,true)?1:0;
    }
}
