<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hfl_yangcheng_inbox', function (Blueprint $t) {
            // Pre-index events are explicitly incomplete; never silently omit them.
            $t->char('refs_key_tag',64)->nullable()->index('hfl_yc_refs_tag');
        });
        Schema::create('hfl_yangcheng_event_refs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inbox_id')->constrained('hfl_yangcheng_inbox')->restrictOnDelete();
            $t->string('kind',16);
            $t->char('ref_key',64);
            $t->unique(['inbox_id','kind','ref_key'],'hfl_yc_refs_unique');
            $t->index(['kind','ref_key','inbox_id'],'hfl_yc_refs_lookup');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve encrypted inbox references; review a verified backup first.');
    }
};
