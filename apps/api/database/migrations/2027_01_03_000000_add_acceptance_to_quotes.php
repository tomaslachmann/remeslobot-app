<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Přijetí nabídky se váže na verzi, kterou zákazník viděl (ADR 0006, #274). Odeslaná verze je neměnná,
 * proto vazba nese kořen: `accepted_revision_id` a `accepted_at`. Složený klíč dovolí jen verzi téže
 * nabídky a téže firmy; CHECK drží vazbu právě u stavu `accepted`. Že je to odeslaná verze, hlídá akce
 * `AcceptQuote` (koncept se dá smazat, odeslaná verze ne).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create unique index quote_revisions_quote_revision on quote_revisions (company_id, quote_id, id)');
        DB::statement('alter table quotes add column accepted_revision_id uuid, add column accepted_at timestamptz');
        DB::statement('alter table quotes add constraint quotes_accepted_revision_fk foreign key (company_id, id, accepted_revision_id) references quote_revisions (company_id, quote_id, id) on delete restrict');
        DB::statement("alter table quotes add constraint quotes_acceptance_check check ((state = 'accepted') = (accepted_revision_id is not null) and (accepted_revision_id is null) = (accepted_at is null))");
    }

    public function down(): void
    {
        DB::statement('alter table quotes drop constraint quotes_acceptance_check, drop constraint quotes_accepted_revision_fk');
        DB::statement('alter table quotes drop column accepted_at, drop column accepted_revision_id');
        DB::statement('drop index quote_revisions_quote_revision');
    }
};
