<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->string('description', 200)->nullable();
        });
        DB::statement("alter table costs drop constraint costs_origin_check, add constraint costs_origin_check check (origin in ('receipt_photo', 'spoken'))");
    }

    public function down(): void
    {
        DB::statement("alter table costs drop constraint costs_origin_check, add constraint costs_origin_check check (origin in ('receipt_photo'))");
        Schema::table('costs', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
