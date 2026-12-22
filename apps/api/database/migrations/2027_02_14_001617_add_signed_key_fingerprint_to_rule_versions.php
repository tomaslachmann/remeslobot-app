<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Čím je dohoda podepsaná (#1617): otisk klíče zařízení, jehož podpis zápis ověřil (SHA-256 veřejného klíče, malá hex,
 * jako `proposals.answered_by_key_fingerprint`); `null` u dohody bez podpisu. Verze je neměnná, takže podpis nejde
 * doplnit dodatečně. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rule_versions', function (Blueprint $table) {
            $table->char('signed_key_fingerprint', 64)->nullable();
        });
        DB::statement("alter table rule_versions add constraint rule_versions_signed_key_check check (signed_key_fingerprint ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_signed_key_check');
        Schema::table('rule_versions', function (Blueprint $table) {
            $table->dropColumn('signed_key_fingerprint');
        });
    }
};
