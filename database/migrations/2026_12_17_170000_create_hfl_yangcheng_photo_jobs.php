<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hfl_yangcheng_photo_jobs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inbox_id')->unique()->constrained('hfl_yangcheng_inbox')->restrictOnDelete();
            $t->string('state',24)->default('pending_review');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->char('claim_id',36)->nullable();
            $t->dateTime('lease_until')->nullable();
            $t->dateTime('next_attempt_at')->nullable();
            $t->string('last_error_code',32)->nullable();
            $t->json('manifest')->nullable();
            $t->timestamps();
            $t->index(['state','next_attempt_at','id'],'hfl_yc_photo_due');
            $t->index(['state','lease_until','id'],'hfl_yc_photo_lease');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve photo job history; review a verified backup first.');
    }
};
