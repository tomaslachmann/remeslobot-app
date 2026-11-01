<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_invocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('actor_kind');
            $table->uuid('actor_id')->nullable();
            $table->string('command_type');
            $table->jsonb('input');
            $table->string('idempotency_key')->nullable();
            $table->string('outcome');
            $table->text('reason')->nullable();
            $table->jsonb('result')->nullable();
            $table->timestamps();
        });
        // Záznam příkazu vzniká dřív než jeho výsledek; u CreateCompany dřív než firma.
        // Cizí klíč na firmu se proto ověří až při commitu.
        DB::statement('alter table action_invocations alter constraint action_invocations_company_id_foreign deferrable initially deferred');
        DB::statement("alter table action_invocations add constraint action_invocations_outcome_check check (outcome in ('pending', 'ok', 'rejected_hard_limit', 'rejected_signature', 'conflict'))");
        // Každý pokus je vlastní řádek. Klíč patří jen jednomu rozpracovanému nebo
        // konečnému výsledku (ok, konflikt); odmítnuté pokusy zůstávají v historii.
        DB::statement("create unique index action_invocations_idempotency on action_invocations (company_id, idempotency_key) where outcome in ('pending', 'ok', 'conflict')");
        CompanyTable::enableRls('action_invocations');
    }

    public function down(): void
    {
        Schema::dropIfExists('action_invocations');
    }
};
