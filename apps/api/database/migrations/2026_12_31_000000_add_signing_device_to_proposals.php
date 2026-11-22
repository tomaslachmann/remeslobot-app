<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Které zařízení souhlas podepsalo (#516): ID zařízení a otisk jeho klíče (SHA-256 veřejného klíče,
 * malá hex). Bez cizího klíče na `devices`: odhlášené zařízení se maže i s klíčem a souhlas musí
 * jít doložit i potom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->uuid('answered_by_device_id')->nullable();
            $table->char('answered_by_key_fingerprint', 64)->nullable();
        });
        DB::statement(<<<'SQL'
            alter table proposals add constraint proposals_signing_device_check check (
                (answered_by_device_id is null) = (answered_by_key_fingerprint is null)
                and (answered_by_device_id is null or signature is not null)
                and (answered_by_key_fingerprint is null or answered_by_key_fingerprint ~ '^[0-9a-f]{64}$')
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table proposals drop constraint proposals_signing_device_check');
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn(['answered_by_device_id', 'answered_by_key_fingerprint']);
        });
    }
};
