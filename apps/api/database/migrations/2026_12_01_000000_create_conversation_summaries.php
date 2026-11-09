<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shrnutí dlouhého rozhovoru (#807): co si parťák pamatuje ze záznamů `from_seq` až `to_seq`.
 * Jeden řádek na člena firmy, přepisuje se a záznamy rozhovoru zůstávají beze změny. Patří firmě
 * (RLS, složený cizí klíč na členství) a jen jemu (`CompanyTable::ownedByUser`). Dá se kdykoli
 * znovu složit, a proto ho výmaz člověka maže plošně za firmu (ADR 0040). `model_call_id` je jen
 * stopa bez cizího klíče: záznamy volání modelu po retenci mizí. Zapisuje se akcí v `Actions::run`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_summaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->unsignedBigInteger('from_seq');
            $table->unsignedBigInteger('to_seq');
            $table->text('text');
            $table->uuid('model_call_id')->nullable();
            $table->timestampTz('composed_at', 6);
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement('alter table conversation_summaries add constraint conversation_summaries_seq_check check (from_seq >= 1 and to_seq >= from_seq)');
        CompanyTable::enableRls('conversation_summaries');
        CompanyTable::ownedByUser('conversation_summaries');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_summaries');
    }
};
