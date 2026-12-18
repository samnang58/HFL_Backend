<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hfl_china_media', function(Blueprint $t) {
            $t->id();
            $t->uuid('event_id');
            $t->unsignedTinyInteger('slot');
            $t->unique(['event_id','slot']);
            $t->foreign('event_id')->references('event_id')->on('hfl_china_inbox')->restrictOnDelete();
            $t->string('state',16)->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('available_at');
            $t->index(['state','available_at']);
            $t->uuid('lease')->nullable();
            $t->string('full_key')->nullable();
            $t->string('thumb_key')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Review stored objects and queue before removal.');
    }
};
