<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Místnost, ze které odchozí zpráva naposledy odešla (převzetí do `dispatching`). Vrácení
        // přiřazení podle ní pozná, co odešlo přiřazenému člověku a co původnímu (#479).
        Schema::table('room_messages', function (Blueprint $table) {
            CompanyTable::foreign($table, 'dispatched_room_id', 'rooms', index: false)->nullable();
        });
        // Dřívější převzetí: místnost nese událost změny stavu na `dispatching`, platí poslední pokus.
        DB::statement(<<<'SQL'
            update room_messages m set dispatched_room_id = (e.payload->>'room_id')::uuid
            from (
                select distinct on (aggregate_id) aggregate_id, payload from domain_events
                where type = 'room.message_status_changed' and payload->>'status' = 'dispatching'
                order by aggregate_id, seq desc
            ) e
            where e.aggregate_id = m.id
            SQL);
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'dispatched_room_id']);
            $table->dropColumn('dispatched_room_id');
        });
    }
};
