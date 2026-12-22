<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stížnost příjemce u poskytovatele patří adrese ve firmě (#244, díl 5), ne řádku identifikátoru: přežije odebrání
 * adresy, její nové přidání komukoli ve firmě i sloučení lidí. Na člověka proto neodkazuje. Nahrazuje sloupec
 * `person_identifiers.complained_at` (#1594) a stížnosti z něj převezme, zpátky je vrátí, ať se po nasazení ani po
 * vrácení nezačne na zablokovanou adresu znovu psát. Zpět se nemá kam vrátit jen stížnost na adresu, kterou nikdo nemá.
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
        DB::statement(<<<'SQL'
            insert into identifier_complaints (id, company_id, type, value_normalized, complained_at, created_at, updated_at)
            select gen_random_uuid(), company_id, type, value_normalized, complained_at, now(), now()
            from person_identifiers where complained_at is not null
            SQL);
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
        DB::statement(<<<'SQL'
            update person_identifiers i set complained_at = c.complained_at
            from identifier_complaints c
            where c.company_id = i.company_id and c.type = i.type and c.value_normalized = i.value_normalized
            SQL);
        Schema::dropIfExists('identifier_complaints');
    }
};
