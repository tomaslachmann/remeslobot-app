<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ověřovací kód nechodí jen v SMS (#210): otisk adresy je otisk telefonu nebo e-mailu podle kanálu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sign_in_codes', fn (Blueprint $table) => $table->renameColumn('phone_hash', 'address_hash'));
    }

    public function down(): void
    {
        Schema::table('sign_in_codes', fn (Blueprint $table) => $table->renameColumn('address_hash', 'phone_hash'));
    }
};
