<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stížnost příjemce u poskytovatele patří adrese ve firmě (#244, díl 5), ne řádku identifikátoru: přežije odebrání
 * adresy, její nové přidání komukoli ve firmě i sloučení lidí. Na člověka proto neodkazuje. Nahrazuje sloupec
 * `person_identifiers.complained_at` (#1594); před pilotem nejsou data, nic se nepřevádí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identifier_complaints', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('type', 16);
            // Stejný zápis jako `person_identifiers.value_normalized`: páruje se jen přesnou shodou.
            $table->string('value_normalized');
            $table->timestampTz('complained_at');
            $table->timestampsTz();
            // Hodnota před druhem: stížnosti se k identifikátorům načítají podle hodnoty.
            $table->unique(['company_id', 'value_normalized', 'type']);
        });
        CompanyTable::enableRls('identifier_complaints');

        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->dropColumn('complained_at');
        });
    }

    public function down(): void
    {
        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->timestampTz('complained_at')->nullable();
        });
        Schema::dropIfExists('identifier_complaints');
    }
};
