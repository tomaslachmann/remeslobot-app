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
        Schema::create('model_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Bez firmy smí být jen evaly (check níž). Log zaniká s firmou (ADR 0040).
            $table->foreignUuid('company_id')->nullable()->index()->constrained('companies')->cascadeOnDelete();
            $table->string('purpose', 64);
            $table->string('provider', 32);
            $table->string('model', 128);
            $table->string('status', 16);
            $table->string('stop_reason', 32)->nullable();
            $table->jsonb('request');
            $table->jsonb('response')->nullable();
            $table->text('error')->nullable();
            $table->integer('input_tokens')->default(0);
            $table->integer('output_tokens')->default(0);
            $table->integer('cache_read_tokens')->default(0);
            $table->integer('cache_write_tokens')->default(0);
            $table->bigInteger('cost_microusd')->nullable();
            $table->integer('latency_ms');
            $table->integer('first_text_ms')->nullable();
            // Kolik dní se záznam drží (z konfigurace); `created_at` a `retain_until` doplní trigger.
            $table->smallInteger('retention_days');
            $table->timestampTz('created_at');
            $table->timestampTz('retain_until')->index();
        });
        // Bez firmy smí jen eval (`Prompt::PURPOSE_EVAL`). Záznam s osobními údaji drží
        // nejvýš 30 dní (ADR 0035, 0040).
        DB::statement(<<<'SQL'
            alter table model_calls
                add constraint model_calls_company_or_eval check (company_id is not null or purpose = 'eval'),
                add constraint model_calls_retention check (retention_days between 1 and 30)
            SQL);
        // Čas záznamu i konec retence určuje databáze, ne hodiny aplikace. Den je pevně
        // 24 hodin: `interval '1 day'` by v pásmu s letním časem měřil podle sezení 23 nebo 25.
        DB::statement(<<<'SQL'
            create or replace function model_calls_retain_until(created timestamptz, days smallint) returns timestamptz
                language sql immutable
                return created + days * interval '24 hours'
            SQL);
        DB::statement(<<<'SQL'
            create or replace function model_calls_timestamps() returns trigger language plpgsql as $$
            begin
                new.created_at := now();
                new.retain_until := model_calls_retain_until(new.created_at, new.retention_days);
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger model_calls_timestamps before insert on model_calls for each row execute function model_calls_timestamps()');
        // Technický log mimo Actions::run (ADR 0035): vlastní politiky, mění ho jen retence.
        CompanyTable::enableLogRls('model_calls');
    }

    public function down(): void
    {
        Schema::dropIfExists('model_calls');
        DB::statement('drop function if exists model_calls_timestamps()');
        DB::statement('drop function if exists model_calls_retain_until(timestamptz, smallint)');
    }
};
