<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Zatím bez cizího klíče a RLS: firmy přidává ticket #9, pak sem přibude vazba a politika.
            $table->uuid('company_id')->nullable()->index();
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
    }

    public function down(): void
    {
        Schema::dropIfExists('model_calls');
    }
};
