<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Odkaz v odchozí zprávě (#277, dodatek ADR 0047): druh odkazu (`MessageLink`) a jeho záznam (u odkazu do portálu ID
 * v `portal_links`). Text zprávy nese jen zástupné místo; adresu s tokenem složí až odeslání kanálem a výloha, takže
 * token není v databázi, záznamu příkazu, událostech, kontextu modelu ani v mobilu. Oboje, nebo nic. Data ani backfill
 * nejsou.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages add column link_kind varchar(32), add column link_ref uuid');
        DB::statement('alter table room_messages add constraint room_messages_link_check check ((link_kind is null) = (link_ref is null))');
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop constraint room_messages_link_check');
        DB::statement('alter table room_messages drop column link_kind, drop column link_ref');
    }
};
