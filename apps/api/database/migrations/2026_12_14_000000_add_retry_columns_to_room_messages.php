<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nový pokus má okno na vrácení (#752). `age_since`: od kdy se počítá stáří pokusu po „Poslat i tak“
 * u stropu, kontrola stáří e-mailu dál počítá od původního okamžiku. `retries_unknown`: čekající pokus
 * opakuje zprávu, o které se neví, jestli došla; „Vrátit“ ji vrátí do `unknown`, ne do `undone`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->timestampTz('age_since', 6)->nullable();
            $table->boolean('retries_unknown')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn(['age_since', 'retries_unknown']);
        });
    }
};
