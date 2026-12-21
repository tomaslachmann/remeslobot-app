<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zahajuje odchozí zprávu Bára sama (#2064): její vlastní text nebo šablona, i na pokyn řemeslníka a i schválená na kartě.
 * Zákaz kontaktu a dohoda „nikdy nezahajuj“ ji pak drží až do odeslání, ať má původ jakýkoli (zpráva schválená večer
 * s „Ráno v …“ se ráno neodešle, když zákazník mezitím řekl „nepište mi“). Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->boolean('assistant_initiated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn('assistant_initiated');
        });
    }
};
