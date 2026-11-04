<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Věta o změnách připravená tahem `tradesman` (#461): poslední věta pro rozhovor člena firmy
 * a otisk změn, nad kterými vznikla. Platí jen se stejným otiskem; jinak dostane řemeslník větu
 * z kódu. Jeden řádek na člena firmy; patří firmě (RLS, složený cizí klíč na členství) a jen jemu
 * (`CompanyTable::ownedByUser`). Zapisuje se akcí v `Actions::run`.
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
            // Otisk změn (`ChangesSince::fingerprint`), nad kterými věta vznikla.
            $table->string('fingerprint', 64);
            $table->text('sentence');
            // Den firmy poslední přípravy a kolik vět toho dne vzniklo (denní strop volání modelu).
            $table->date('prepared_on');
            $table->unsignedInteger('prepared_count');
            $table->timestampTz('prepared_at', 6);
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement('alter table conversation_change_sentences add constraint conversation_change_sentences_prepared_count_check check (prepared_count >= 1)');
        CompanyTable::enableRls('conversation_change_sentences');
        CompanyTable::ownedByUser('conversation_change_sentences');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_change_sentences');
    }
};
