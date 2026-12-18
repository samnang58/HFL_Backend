<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hfl_yangcheng_inbox', function (Blueprint $t) {
            $t->id();
            $t->char('event_id', 36)->unique();
            $t->unsignedSmallInteger('schema_version');
            $t->string('event_type', 32);
            $t->dateTime('occurred_utc', 6);
            $t->char('body_sha256', 64);
            $t->longText('encrypted_event');
            $t->string('state', 24)->default('pending_review');
            $t->timestamps();
            $t->index(['state', 'id'], 'hfl_yc_inbox_state_id');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve YangCheng events; review verified backup before removing inbox.');
    }
};
