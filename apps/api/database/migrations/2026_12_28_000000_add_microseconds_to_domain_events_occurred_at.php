<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Čas události s mikrosekundami (#1294): `domain_events.occurred_at` měl výchozí přesnost 0 a Postgres čas
 * zaokrouhloval na celé sekundy, i nahoru o půl sekundy. Ostatní časy (`assistant_turns.created_at`, zprávy místnosti,
 * splatnost podnětu) mají mikrosekundy, takže „co bylo dřív“ vycházelo náhodně. Trigger `domain_events_stamp` se
 * nemění: dál píše `now()`, jen už se nezaokrouhlí. Před pilotem nejsou data, staré časy se nedopočítávají.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table domain_events alter column occurred_at type timestamp(6) with time zone');
    }

    public function down(): void
    {
        DB::statement('alter table domain_events alter column occurred_at type timestamp(0) with time zone');
    }
};
