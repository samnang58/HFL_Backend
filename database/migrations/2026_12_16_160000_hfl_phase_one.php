<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('packages',function(Blueprint $t) {
            $t->uuid('notification_revision')->nullable();
        });
        Schema::table('hfl_china_inbox',function(Blueprint $t) {
            $t->timestamp('media_checked_at')->nullable();
            $t->boolean('media_review')->default(false);
            $t->index(['media_checked_at','id'],'hfl_media_repair_scan');
        });
        Schema::table('customer_sync_logs', function (Blueprint $t) {
            $t->char('delivery_key',64)->nullable();
            $t->char('delivery_hash',64)->nullable();
            $t->index(['status','attempts','id'],'hfl_dispatch_candidates');
            $t->index(['status','last_attempt_at'],'hfl_dispatch_review');
        });
        Schema::create('hfl_waybill_links', function (Blueprint $t) {
            $t->id();
            $t->string('tracking_number',64)->unique();
            $t->foreignId('package_id')->unique()->constrained('packages')->restrictOnDelete();
            $t->uuid('event_id')->unique();
            $t->foreign('event_id')->references('event_id')->on('hfl_china_inbox')->restrictOnDelete();
            $t->string('partner_status',20);
            $t->dateTime('occurred_utc');
            $t->decimal('weight_kg',14,6)->nullable();
            $t->json('dimensions_cm')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Preserve delivery keys and reviewed waybill history. Restore verified backup.');
    }
};
