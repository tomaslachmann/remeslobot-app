<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výloha čte zprávy zákazníka z logu jedním dotazem spolu s odeslanými zprávami (#1815, review S1). Dotaz s `or`
 * přes dva druhy událostí použije částečné indexy obou větví jen tehdy, když existují oba; k indexu odeslaných
 * zpráv (`domain_events_message_sent`) proto přibývá tento pro přijaté zprávy výlohy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create index domain_events_storefront_received on domain_events (aggregate_id, tx_id, seq)
            where type = 'room.message_received' and payload->>'channel' = 'storefront'
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop index domain_events_storefront_received');
    }
};
