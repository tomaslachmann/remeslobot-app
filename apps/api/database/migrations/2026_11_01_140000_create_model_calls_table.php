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
            $table->timestampTz('created_at');
            $table->timestampTz('retain_until')->index();
        });
        // Záznam s osobními údaji drží nejvýš 30 dní (ADR 0035, 0040). Pevně 720 hodin:
        // `interval '30 days'` by v pásmu s letním časem měřil podle sezení 719 nebo 721 hodin.
        DB::statement(<<<'SQL'
            alter table model_calls
                add constraint model_calls_company_or_eval check (company_id is not null or purpose = 'eval'),
                add constraint model_calls_retention check (retain_until > created_at and retain_until <= created_at + interval '720 hours')
            SQL);
        // Technický log mimo Actions::run (ADR 0035): vlastní politiky, mění ho jen retence.
        CompanyTable::enableLogRls('model_calls');
    }

    public function down(): void
    {
        Schema::dropIfExists('model_calls');
    }
};
