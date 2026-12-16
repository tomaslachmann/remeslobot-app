<?php

use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proč byla karta stažená, když to Bára má mít v rozhovoru (#2055, ADR 0049 zásada 10): druh důvodu z registru
 * ({@see WithdrawalReasons}), za koho se stáhla a fakta druhu. Bez důvodu `null`. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->jsonb('withdrawal')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('withdrawal');
        });
    }
};
