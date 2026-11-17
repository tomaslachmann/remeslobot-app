<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Výjimka ze stropu jako obecný kód důvodu místo sloupce pro každý strop (#1128). Před pilotem bez dat, bez převodu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('initiated_limit_override');
            $table->string('limit_waiver', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('limit_waiver');
            $table->boolean('initiated_limit_override')->default(false);
        });
    }
};
