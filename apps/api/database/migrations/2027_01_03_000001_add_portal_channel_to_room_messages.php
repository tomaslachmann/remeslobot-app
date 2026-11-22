<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kanál `portal` (#274): dotaz zákazníka z formuláře „Mám dotaz“ v portálu. Soulad CHECKu s registrem
 * kanálů hlídá `RoomRegistriesTest`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages drop constraint room_messages_channel_check');
        DB::statement("alter table room_messages add constraint room_messages_channel_check check (channel in ('storefront', 'sms', 'email', 'phone', 'share', 'portal'))");
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop constraint room_messages_channel_check');
        DB::statement("alter table room_messages add constraint room_messages_channel_check check (channel in ('storefront', 'sms', 'email', 'phone', 'share'))");
    }
};
