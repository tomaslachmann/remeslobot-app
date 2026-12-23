<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Záznam o výmazu člověka (#297, ADR 0040), podle kterého se výmaz zopakuje po obnově ze zálohy. Drží jen ID a čas,
 * žádný osobní údaj ani otisk. Cizí klíče nemá schválně: záznam má přežít i smazání firmy (#1627) a po obnově starší
 * zálohy může ukazovat na člověka, který v ní ještě není. Jen se připisuje, v téže transakci jako výmaz; napříč firmami
 * ho čte retenční role, která ho kopíruje mimo databázi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erasure_ledger', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('person_id');
            $table->timestampTz('erased_at');
            $table->primary(['company_id', 'person_id']);
        });
        CompanyTable::appendOnly('erasure_ledger');
        Roles::assertMigratable(DB::connection(), 'erasure_ledger', [Roles::RETENTION]);
        DB::statement('grant select on erasure_ledger to '.Roles::RETENTION);
    }

    public function down(): void
    {
        Schema::dropIfExists('erasure_ledger');
    }
};
