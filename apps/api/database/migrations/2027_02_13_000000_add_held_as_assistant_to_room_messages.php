<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odchozí zpráva se drží podle pravidel Báry (#2064): vlastnost obsahu (její vlastní text nebo šablona, i na pokyn
 * řemeslníka a i schválená na kartě), ne původ; `initiated_by` zůstává. Zákaz kontaktu a dohoda „nikdy nezahajuj“
 * ji pak drží až do odeslání (zpráva schválená večer s „Ráno v …“ se ráno neodešle, když zákazník mezitím řekl
 * „nepište mi“). Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->boolean('held_as_assistant')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn('held_as_assistant');
        });
    }
};
