<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Od kdy se počítá stáří pokusu po „Poslat i tak“ u stropu (#752): nový pokus má okno na vrácení
 * (`dispatch_after`), kontrola stáří e-mailu ale dál počítá od původního okamžiku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->timestampTz('age_since', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('age_since');
        });
    }
};
