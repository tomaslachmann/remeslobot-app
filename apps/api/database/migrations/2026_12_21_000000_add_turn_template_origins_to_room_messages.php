<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Šablony, které tah posílá místo odpovědi, mají vlastní původ (#529): šablona předání `handoff`
 * a „ověřím to a ozvu se“ `reply_pending`. Odejdou jako odpověď, ale zprávy zákazníka nekryjí.
 * Dosud šly s původem `reply`; staré řádky se nepřevádějí (žádná data před pilotem).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages drop constraint room_messages_initiated_by_check');
        DB::statement("alter table room_messages add constraint room_messages_initiated_by_check check (initiated_by in ('assistant', 'tradesman', 'reply', 'handoff', 'reply_pending'))");
    }

    public function down(): void
    {
        DB::statement("update room_messages set initiated_by = 'reply' where initiated_by in ('handoff', 'reply_pending')");
        DB::statement('alter table room_messages drop constraint room_messages_initiated_by_check');
        DB::statement("alter table room_messages add constraint room_messages_initiated_by_check check (initiated_by in ('assistant', 'tradesman', 'reply'))");
    }
};
