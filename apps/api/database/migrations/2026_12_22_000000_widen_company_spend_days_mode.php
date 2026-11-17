<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Režim útraty (`company_spend_days.mode`, #1135) je režim tahu, nebo účel volání, které samo není tahem.
 * Účel smí mít v záznamu volání (`model_calls.purpose`) 64 znaků, proto stejná šířka: delší hodnota by zápis
 * útraty shodila. Rozšíření varchar tabulku nepřepisuje.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table company_spend_days alter column mode type varchar(64)');
    }

    public function down(): void
    {
        DB::statement('alter table company_spend_days alter column mode type varchar(32)');
    }
};
