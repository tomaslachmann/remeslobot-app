<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agregát útraty firmy po dnech (#233, návrh §1.6): stropy z něj čtou útratu, protože `model_calls`
 * mají retenci a výmaz. Jen čísla a id volání z fronty; retenci ani výmazu člověka nepodléhá a zaniká s firmou (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_spend_days', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // Den firmy: v jejím časovém pásmu, určí se při zápisu.
            $table->date('local_date');
            // Režim tahu: rozpad pro #196, bez CHECK, ať nový režim nepotřebuje migraci.
            $table->string('mode', 32);
            $table->bigInteger('cost_microusd');
            // Kolik volání je v útratě jen odhadem (model mimo ceník).
            $table->integer('estimated_calls');
            // Kolik volání skončilo bez usage: jejich útrata není známá, v součtu je jako nula.
            $table->integer('unknown_usage_calls');
            // Volání dopsaná z fronty: opakovaný job je nepřičte podruhé.
            $table->rawColumn('recovered_call_ids', "uuid[] not null default '{}'");
            $table->primary(['company_id', 'local_date', 'mode']);
        });
        // Technický log mimo Actions::run (ADR 0035): aplikace jen přičítá do sloupců útraty.
        CompanyTable::enableUpdatableLogRls('company_spend_days', ['cost_microusd', 'estimated_calls', 'recovered_call_ids', 'unknown_usage_calls']);
        // Retenční role maže osobní údaje; agregát žádné nemá a mazat ho nesmí (ADR 0040).
        DB::statement('revoke delete on company_spend_days from '.Roles::RETENTION);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_spend_days');
    }
};
