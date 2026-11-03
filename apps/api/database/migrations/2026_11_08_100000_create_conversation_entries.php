<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Záznamy rozhovoru řemeslníka s parťákem (CONTEXT: Rozhovor, Záznam rozhovoru; datový model §5).
 * Rozhovor má každý uživatel firmy svůj: řádky patří firmě (RLS, složené cizí klíče) a navíc
 * jednomu uživateli (`CompanyTable::ownedByUser`). Druh záznamu je modul v registru, proto CHECK
 * hlídá jen tvar jména; obsah a odkazy ověří modul druhu v jediné cestě zápisu (`Actions::run`).
 * Se zprávami místnosti (`room_messages`) se nikdy nemíchá.
 */
return new class extends Migration
{
    private const string MODULE_NAME = Named::PATTERN;

    public function up(): void
    {
        Schema::create('conversation_entries', function (Blueprint $table) {
            // ID smí vygenerovat telefon (ADR 0043): opakovaný požadavek najde tentýž záznam.
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Čí rozhovor to je: člen téže firmy.
            $table->uuid('user_id');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            // Den firmy při zápisu (ADR 0038): rozhovor se čte po dnech, den se později nemění.
            $table->date('local_date');
            // Pořadí v rozhovoru uživatele, rostoucí napříč dny: kurzor pro dočtení po výpadku.
            $table->unsignedBigInteger('seq');
            $table->string('kind', 32);
            $table->jsonb('body');
            // Odkazy na návrh a krok deníku jsou v rámci firmy; tah je technický log s vlastní
            // retencí (ADR 0040), proto jen ID bez cizího klíče jako u `assistant_steps`.
            CompanyTable::foreign($table, 'proposal_id', 'proposals')->nullable();
            CompanyTable::foreign($table, 'step_id', 'assistant_steps')->nullable();
            $table->uuid('turn_id')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->unique(['company_id', 'user_id', 'seq']);
            $table->index(['company_id', 'user_id', 'local_date', 'seq']);
        });
        DB::statement("alter table conversation_entries add constraint conversation_entries_kind_name_check check (kind ~ '".self::MODULE_NAME."')");
        DB::statement("alter table conversation_entries add constraint conversation_entries_body_check check (jsonb_typeof(body) = 'object')");
        CompanyTable::enableRls('conversation_entries');
        CompanyTable::ownedByUser('conversation_entries');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_entries');
    }
};
