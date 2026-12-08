<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odebraný bankovní účet (#82) je explicitní stav, ne smazaný řádek (ADR 0038: maže se jen koncept a výmaz osobních
 * údajů). Účet má jediný přechod, živý → odebraný, proto čas odebrání `removed_at` místo sloupce stavu, stejně jako
 * `persons.erased_at`. Týž účet (IBAN) je ve firmě jen jednou mezi neodebranými, takže jde přidat znovu; odebraný
 * účet nesmí být výchozí. Před pilotem nejsou data, takže nic se nedoplňuje; návrat odebrané řádky smaže, jinak by
 * úplný unikát IBAN nešel obnovit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_bank_accounts', function (Blueprint $table) {
            $table->timestampTz('removed_at')->nullable();
            $table->dropUnique(['company_id', 'iban']);
        });
        DB::statement('create unique index company_bank_accounts_live_iban on company_bank_accounts (company_id, iban) where removed_at is null');
        DB::statement('alter table company_bank_accounts add constraint company_bank_accounts_removed_not_default_check check (removed_at is null or not is_default)');
    }

    public function down(): void
    {
        DB::statement('alter table company_bank_accounts drop constraint company_bank_accounts_removed_not_default_check');
        DB::statement('drop index company_bank_accounts_live_iban');
        DB::table('company_bank_accounts')->whereNotNull('removed_at')->delete();
        Schema::table('company_bank_accounts', function (Blueprint $table) {
            $table->unique(['company_id', 'iban']);
            $table->dropColumn('removed_at');
        });
    }
};
