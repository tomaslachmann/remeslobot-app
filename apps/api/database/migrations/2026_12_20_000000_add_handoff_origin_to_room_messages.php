<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Šablona předání má vlastní původ `handoff` (#529): odejde jako odpověď, ale zprávy zákazníka
 * nekryje. Dosud šla s původem `reply`; staré řádky se nepřevádějí (žádná data před pilotem).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages drop constraint room_messages_initiated_by_check');
        DB::statement("alter table room_messages add constraint room_messages_initiated_by_check check (initiated_by in ('assistant', 'tradesman', 'reply', 'handoff'))");
    }

    public function down(): void
    {
        DB::statement("update room_messages set initiated_by = 'reply' where initiated_by = 'handoff'");
        DB::statement('alter table room_messages drop constraint room_messages_initiated_by_check');
        DB::statement("alter table room_messages add constraint room_messages_initiated_by_check check (initiated_by in ('assistant', 'tradesman', 'reply'))");
    }
};
