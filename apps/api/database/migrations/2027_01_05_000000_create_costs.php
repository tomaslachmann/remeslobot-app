<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Náklady firmy (CONTEXT: Náklad, Účtenka; #504). Jeden řádek je jeden náklad: účtenka z fotky
 * (`origin = receipt_photo`, odkaz na soubor povinný) a později i náklad z věty bez dokladu (#505
 * přidá původ a soubor zůstane prázdný). Náklad bez zakázky je režie. Částky jsou v nejmenší jednotce
 * měny (haléře), jak je přečetl model; kód je nepočítá. Co model nepřečetl nebo čemu kód nevěřil,
 * je v `unclear_fields` a sloupec je pak prázdný; `needs_clarification` z toho databáze odvodí.
 *
 * Účtenka není doklad řemeslníka: nemá číslo z řady ani vazbu na `documents`. Zapisuje se jen akcí
 * v `Actions::run` (RLS); zakázka i soubor jsou složené cizí klíče na tutéž firmu.
 *
 * Fotku s nákladem nejde smazat (`restrict`): účtenka je podklad pro účetní, délku uchování rozhodne #487.
 * TODO(#73): výmaz fotky s nákladem má skončit doménovým odmítnutím (vzor `FILE_ATTACHED`), ne chybou
 * cizího klíče; Files nesmí znát Costs, takže potřebuje registr „kdo drží soubor“.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs')->nullable();
            CompanyTable::foreign($table, 'file_id', 'files', index: false)->nullable();
            $table->string('origin', 32);
            $table->string('supplier', 200)->nullable();
            $table->date('purchased_on')->nullable();
            $table->bigInteger('total')->nullable();
            $table->char('currency', 3)->nullable();
            $table->bigInteger('vat_amount')->nullable();
            $table->jsonb('unclear_fields')->default('[]');
            $table->timestampsTz();
            // Jedna fotka je jeden náklad: opakované přečtení téže fotky nový náklad nezaloží.
            $table->unique(['company_id', 'file_id']);
        });
        DB::statement('alter table costs add column needs_clarification boolean generated always as (jsonb_array_length(unclear_fields) > 0) stored');
        DB::statement(<<<'SQL'
            alter table costs
                add constraint costs_origin_check check (origin in ('receipt_photo')),
                add constraint costs_receipt_has_file_check check (origin <> 'receipt_photo' or file_id is not null),
                add constraint costs_amounts_check check (total between 1 and 9007199254740991 and vat_amount >= 0 and vat_amount <= total),
                add constraint costs_currency_check check (currency ~ '^[A-Z]{3}$'),
                add constraint costs_unclear_fields_check check (jsonb_typeof(unclear_fields) = 'array')
            SQL);
        DB::statement('create index costs_by_company_and_date on costs (company_id, purchased_on)');
        CompanyTable::enableRls('costs');
    }

    public function down(): void
    {
        Schema::dropIfExists('costs');
    }
};
