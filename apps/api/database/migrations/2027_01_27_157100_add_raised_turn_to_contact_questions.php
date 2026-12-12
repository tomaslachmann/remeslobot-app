<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tah řemeslníka, ve kterém Bára otázku „soukromý i zákazník“ položila (#1571, příběh 45): položí ji jednou a další tahy
 * ji už nedostanou. Bez cizího klíče na tah: otázka patří členovi a tah ji jen označí. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_questions', function (Blueprint $table): void {
            $table->uuid('raised_turn_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contact_questions', function (Blueprint $table): void {
            $table->dropColumn('raised_turn_id');
        });
    }
};
