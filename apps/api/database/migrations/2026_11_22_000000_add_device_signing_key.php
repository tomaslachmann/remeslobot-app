<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Veřejný klíč zařízení pro podpis peněžních akcí (#275, research 04 §2b). Soukromý klíč zůstává
 * v Secure Enclave nebo Keystore telefonu. Odhlášené zařízení se smaže i s klíčem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->text('signing_public_key')->nullable();
            $table->timestampTz('key_created_at')->nullable();
        });
        DB::statement('alter table devices add constraint devices_signing_key_together_check check ((signing_public_key is null) = (key_created_at is null))');
    }

    public function down(): void
    {
        DB::statement('alter table devices drop constraint devices_signing_key_together_check');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['signing_public_key', 'key_created_at']);
        });
    }
};
