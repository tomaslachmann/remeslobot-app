<?php

use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Další zastávka na zamčené obrazovce (#495): tokeny živé aktivity iPhonu (běžící a pro spuštění ze serveru), od kdy
 * aktivita běží, kdy ji uživatel zavřel, a otisk zastávky, kterou zařízení dostalo naposledy. Členy se zařízením, kterému jde zastávku poslat,
 * najde plánovač napříč firmami úzkou funkcí `next_stop_members` (jen ID); zařízení čte a mění pod RLS uživatele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->text('live_activity_token')->nullable();
            $table->text('live_activity_start_token')->nullable();
            $table->timestampTz('live_activity_started_at')->nullable();
            $table->timestampTz('live_activity_closed_at')->nullable();
            $table->string('next_stop_sent', 64)->nullable();
        });
        UserTable::retentionFunction('next_stop_members', '', 'table (company_id uuid, user_id uuid)', <<<'SQL'
            select m.company_id, m.user_id from public.memberships m
            where m.state = 'active' and exists (
                select 1 from public.devices d where d.user_id = m.user_id
                    and (d.push_token is not null or d.live_activity_token is not null or d.live_activity_start_token is not null)
            )
            order by m.user_id, m.company_id
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.next_stop_members()');
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn(['live_activity_token', 'live_activity_start_token', 'live_activity_started_at', 'live_activity_closed_at', 'next_stop_sent']));
    }
};
