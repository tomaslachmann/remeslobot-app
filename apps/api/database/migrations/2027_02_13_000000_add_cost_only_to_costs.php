<?php

use App\Domain\Costs\Actions\CorrectCost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Volba řemeslníka „jen náklad“ (#1466): nákup se zákazníkovi nepřeúčtuje. `false` znamená, že o přeúčtování zatím
 * nerozhodl. Nastavuje i ruší ji {@see CorrectCost}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->boolean('cost_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->dropColumn('cost_only');
        });
    }
};
