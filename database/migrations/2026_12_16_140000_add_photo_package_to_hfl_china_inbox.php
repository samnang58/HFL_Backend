<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('hfl_china_inbox',function (Blueprint $t) {
            $t->unsignedBigInteger('photo_package_id')->nullable()->index();
        });
    }
    public function down(): void {
        Schema::table('hfl_china_inbox',function (Blueprint $t) {
            $t->dropIndex(['photo_package_id']);
            $t->dropColumn('photo_package_id');
        });
    }
};
