<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Přístupy (#77): jeden řádek na druh a toho, komu přístup patří. Člen (`user_id`) u přístupů telefonu,
     * firma (`user_id` prázdné) u přesměrování hovorů a banky; kdo to je, určí modul druhu.
     */
    public function up(): void
    {
        Schema::create('access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('kind', 32);
            $table->uuid('user_id')->nullable();
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->string('state', 16);
            $table->timestampTz('snoozed_until')->nullable();
            $table->timestampsTz();
        });
        $kind = Named::PATTERN;
        DB::statement("alter table access_grants add check (kind ~ '{$kind}'), add check (state in ('offered', 'granted', 'declined', 'revoked')), add check ((state in ('declined', 'revoked')) = (snoozed_until is not null))");
        DB::statement('create unique index access_grants_holder_unique on access_grants (company_id, kind, user_id) nulls not distinct');
        CompanyTable::enableRls('access_grants');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_grants');
    }
};
