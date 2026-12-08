<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Odebraný identifikátor člověka (`RemovePersonIdentifier`, #1566) nechá příchozí zprávy, které z něj přišly,
 * v místnosti; zpráva jen ztratí odkaz na číslo, na které se už neodpovídá. Nuluje se jen
 * `sender_identifier_id`, firma zprávy zůstává (složený klíč, ADR 0038).
 */
return new class extends Migration
{
    private const string CONSTRAINT = 'room_messages_company_id_sender_identifier_id_foreign';

    public function up(): void
    {
        DB::statement('alter table room_messages drop constraint '.self::CONSTRAINT);
        DB::statement('alter table room_messages add constraint '.self::CONSTRAINT.' foreign key (company_id, sender_identifier_id)'
            .' references person_identifiers (company_id, id) on delete set null (sender_identifier_id)');
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop constraint '.self::CONSTRAINT);
        DB::statement('alter table room_messages add constraint '.self::CONSTRAINT.' foreign key (company_id, sender_identifier_id)'
            .' references person_identifiers (company_id, id) on delete restrict');
    }
};
