<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Export dat firmy „Odnes si všechno“ (CONTEXT: Export, #71): kdo o něj požádal, jak je na tom a do kdy jde stáhnout.
 * Archiv sám je dočasný soubor na soukromém disku, v databázi z něj není nic. Připravovaný export má firma nejvýš
 * jeden (částečný unikát), hotový má vždy konec platnosti. Zapisuje se jen akcemi v `Actions::run` (RLS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('requested_by');
            $table->foreign(['company_id', 'requested_by'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->string('state', 16)->default('preparing');
            // Kolik věcí se do archivu nedostalo; které to jsou, říká soubor v archivu.
            $table->unsignedInteger('missing')->default(0);
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz(6);
            $table->index(['company_id', 'created_at']);
        });
        DB::statement(<<<'SQL'
            alter table company_exports
                add constraint company_exports_state_check check (state in ('preparing', 'ready', 'failed')),
                add constraint company_exports_ready_check check ((state = 'ready') = (ready_at is not null) and (state = 'ready') = (expires_at is not null))
            SQL);
        DB::statement("create unique index company_exports_one_preparing on company_exports (company_id) where state = 'preparing'");
        CompanyTable::enableRls('company_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('company_exports');
    }
};
