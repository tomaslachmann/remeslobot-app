<?php

use App\Domain\Costs\Actions\CorrectCost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verze nákladu (#1545): oprava jistých údajů ({@see CorrectCost}) se podává s verzí, kterou
 * Bára viděla, a nepřebije změnu, která mezitím proběhla (ADR 0038). Verzi posouvá výslovně každá akce, která řádek mění.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
        });
        DB::statement('alter table costs add constraint costs_version_check check (version >= 1)');
    }

    public function down(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
