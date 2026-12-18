<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('hfl_china_inbox', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id')->unique();
            $t->char('body_hash',64);
            $t->unsignedBigInteger('customer_pk')->index();
            $t->string('tracking_number',64)->index();
            $t->longText('encrypted_event');
            $t->string('state',20)->default('pending_review')->index();
            $t->timestamps();
        });
    }
    public function down(): void {
        throw new RuntimeException('Archive and review inbound events before removing the inbox.');
    }
};
