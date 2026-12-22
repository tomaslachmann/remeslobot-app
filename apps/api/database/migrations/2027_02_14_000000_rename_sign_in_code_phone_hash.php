<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ověřovací kód nechodí jen v SMS (#210): otisk adresy je otisk telefonu nebo e-mailu podle kanálu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sign_in_codes', function (Blueprint $table) {
            $table->renameColumn('phone_hash', 'address_hash');
            $table->renameIndex('sign_in_codes_phone_hash_unique', 'sign_in_codes_address_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('sign_in_codes', function (Blueprint $table) {
            $table->renameIndex('sign_in_codes_address_hash_unique', 'sign_in_codes_phone_hash_unique');
            $table->renameColumn('address_hash', 'phone_hash');
        });
    }
};
