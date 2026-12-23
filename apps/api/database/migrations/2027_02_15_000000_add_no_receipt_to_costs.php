<?php

use App\Domain\Costs\Actions\CorrectCost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Řemeslník řekl, že k nákladu doklad nemá (#1550, story #65 UC-10): složka zakázky ho jako nedoložený nepřipomíná.
 * `false` znamená, že o dokladu nic takového neřekl. Nastavuje i ruší ji {@see CorrectCost}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->boolean('no_receipt')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->dropColumn('no_receipt');
        });
    }
};
