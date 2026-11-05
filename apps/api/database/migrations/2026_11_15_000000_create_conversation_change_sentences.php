<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Věta o změnách připravená tahem `tradesman` (#461): poslední věta pro rozhovor člena firmy,
 * otisk změn, nad kterými vznikla, a pokusy o ni v den firmy (denní strop volání modelu). Platí
 * jen se stejným otiskem; jinak dostane řemeslník větu z kódu. Jeden řádek na člena firmy; patří
 * firmě (RLS, složený cizí klíč na členství) a jen jemu (`CompanyTable::ownedByUser`). Je to
 * cache: smaže se s člověkem, uživatelem i firmou (ADR 0040). Zapisuje se akcemi v `Actions::run`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_change_sentences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            // Otisk změn (`ChangesSince::fingerprint`), nad kterými věta vznikla; obojí chybí, dokud
            // žádný pokus neuspěl.
            $table->string('fingerprint', 64)->nullable();
            $table->text('sentence')->nullable();
            $table->timestampTz('prepared_at', 6)->nullable();
            // Den firmy posledního pokusu o větu a kolik pokusů toho dne bylo, i neúspěšných.
            $table->date('attempted_on');
            $table->unsignedInteger('attempts');
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement('alter table conversation_change_sentences add constraint conversation_change_sentences_attempts_check check (attempts >= 1)');
        CompanyTable::enableRls('conversation_change_sentences');
        CompanyTable::ownedByUser('conversation_change_sentences');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_change_sentences');
    }
};
