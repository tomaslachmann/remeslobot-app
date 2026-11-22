<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bankovní účty firmy (#271, rozhodnutí zakladatele 22. 11. 2026): firma jich může mít víc a nejvýš jeden je
 * výchozí. Řemeslník zadá české číslo účtu, IBAN se dopočítá a databáze hlídá, že k číslu patří. Unikát
 * `(company_id, id)` je cíl složených cizích klíčů; zapisuje se jen akcí v `Actions::run` (RLS).
 *
 * Kontrolní číslice IBAN dopočítává `Iban::compose` a databáze je hlídá CHECKem modulo 97 (`CZ` jako `1235`);
 * počítá se jen při zápisu řádku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_bank_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('prefix', 6)->nullable();
            $table->string('number', 10);
            $table->char('bank_code', 4);
            $table->string('iban', 34);
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();
            // Týž účet ve firmě jen jednou.
            $table->unique(['company_id', 'iban']);
        });
        // Předčíslí a číslo bez nul zleva, jak je vede `CzechAccountNumber`; IBAN je přesně z nich složený.
        DB::statement(<<<'SQL'
            alter table company_bank_accounts
                add constraint company_bank_accounts_number_check check (
                    (prefix is null or prefix ~ '^[1-9][0-9]{0,5}$') and number ~ '^[1-9][0-9]{1,9}$' and bank_code ~ '^[0-9]{4}$'
                ),
                add constraint company_bank_accounts_iban_check check (
                    iban ~ '^CZ[0-9]{2}[0-9]{20}$'
                    and substr(iban, 5) = bank_code || lpad(coalesce(prefix, ''), 6, '0') || lpad(number, 10, '0')
                ),
                add constraint company_bank_accounts_iban_mod97_check check (
                    mod((substr(iban, 5) || '1235' || substr(iban, 3, 2))::numeric, 97) = 1
                )
            SQL);
        DB::statement('create unique index company_bank_accounts_one_default on company_bank_accounts (company_id) where is_default');
        CompanyTable::enableRls('company_bank_accounts');
    }

    public function down(): void
    {
        Schema::dropIfExists('company_bank_accounts');
    }
};
