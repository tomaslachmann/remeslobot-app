<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výloha dočítá odeslané zprávy z logu podle agregátu (#24, review S2). Bez indexu by každé
 * dotazování procházelo log firmy; částečný index nese jen události potvrzeného odeslání.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create index domain_events_message_sent on domain_events (aggregate_id, tx_id, seq)
            where type = 'room.message_status_changed' and payload->>'status' = 'sent'
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop index domain_events_message_sent');
    }
};
