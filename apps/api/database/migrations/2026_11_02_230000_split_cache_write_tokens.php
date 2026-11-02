<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Zápis do cache se od #135 účtuje zvlášť pro krátkou a hodinovou cache. Stávající sloupec byl
 * jen krátká cache (jinou #103 neposílal), proto se přejmenuje a hodinová se přidá vedle.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table model_calls rename column cache_write_tokens to cache_write_5m_tokens');
        DB::statement('alter table model_calls add column cache_write_1h_tokens integer not null default 0');
    }

    public function down(): void
    {
        DB::statement('alter table model_calls drop column cache_write_1h_tokens');
        DB::statement('alter table model_calls rename column cache_write_5m_tokens to cache_write_tokens');
    }
};
