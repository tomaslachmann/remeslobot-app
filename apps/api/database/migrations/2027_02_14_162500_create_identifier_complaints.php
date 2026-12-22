<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stížnost příjemce u poskytovatele patří adrese ve firmě (#244, díl 5), ne řádku identifikátoru: přežije odebrání
 * adresy, její nové přidání komukoli ve firmě, sloučení lidí i výmaz člověka. Na člověka proto neodkazuje a místo adresy
 * drží jen její otisk. Nahrazuje sloupec `person_identifiers.complained_at` (#1594); stížnosti z něj nepřevádí, před
 * pilotem žádné nejsou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identifier_complaints', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // `IdentifierFingerprint`: druh i hodnota adresy v jednom HMAC, zpátky se nepřečte.
            $table->char('fingerprint', 64);
            $table->timestampTz('complained_at');
            $table->timestampsTz();
            $table->unique(['company_id', 'fingerprint']);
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
