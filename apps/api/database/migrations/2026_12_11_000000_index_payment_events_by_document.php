<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Příběh dokladu (#1511) čte platby a storna podle dokladu v payloadu (`payload->>'document_id'`). Částečný index
 * nad výrazem nese jen události plateb, takže čtení neprochází log firmy. Bez backfillu: index se při vytvoření postaví sám.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create index domain_events_payment_document on domain_events ((payload->>'document_id'), seq)
            where type in ('payment.recorded', 'payment.reversed')
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop index domain_events_payment_document');
    }
};
