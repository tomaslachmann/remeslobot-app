<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Odpověď parťáka nese tvrzení, jak prošla kontrolou (`reply_customer`, i schválená z karty, #793): kód z nich
 * pozná, co zákazník doopravdy slyšel, třeba potvrzený termín (`UnheardConfirmations`), bez čtení textu.
 * Ostatní zprávy ho nemají. Starší řádky zůstávají bez něj (žádná data před pilotem).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages add column claims jsonb');
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop column claims');
    }
};
