<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stažení nabídky řemeslníkem (#1541) je nový stav `withdrawn`; odmítnutí zákazníkem (#1542) nese nepovinný důvod.
 * Důvod je text zákazníka, proto je ve sloupci nabídky, ne v události. Platí jen pro odmítnutou nabídku: nové
 * odeslání ho smaže (`SendQuote`). Mez délky drží i akce (`DeclineQuote::REASON_LIMIT`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table quotes drop constraint quotes_state_check');
        DB::statement("alter table quotes add constraint quotes_state_check check (state in ('draft', 'sent', 'accepted', 'declined', 'expired', 'withdrawn'))");
        DB::statement('alter table quotes add column decline_reason text');
        DB::statement("alter table quotes add constraint quotes_decline_reason_check check (decline_reason is null or (state = 'declined' and btrim(decline_reason) <> '' and char_length(decline_reason) <= 1000))");
    }

    public function down(): void
    {
        DB::statement('alter table quotes drop constraint quotes_decline_reason_check');
        DB::statement('alter table quotes drop column decline_reason');
        DB::statement('alter table quotes drop constraint quotes_state_check');
        DB::statement("alter table quotes add constraint quotes_state_check check (state in ('draft', 'sent', 'accepted', 'declined', 'expired'))");
    }
};
