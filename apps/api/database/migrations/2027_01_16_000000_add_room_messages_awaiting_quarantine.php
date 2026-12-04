<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dočištění karantény (#1758): plánovač hledá napříč firmami příchozí zprávy, které čekají na karanténu
 * (`quarantine = {status: pending}`) déle než lhůta jobu. Zprávy jsou pod RLS, proto úzká funkce `security definer`,
 * která vrací jen ID firmy a zprávy; zápis jde akcí v kontextu firmy. Částečný index drží hledání malé: čekající
 * zpráva je jen chvíli.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index room_messages_awaiting_quarantine_idx on room_messages (created_at) where quarantine->>'status' = 'pending'");
        DB::statement(<<<'SQL'
            create function room_messages_awaiting_quarantine(created_before timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select m.company_id, m.id
                from public.room_messages m
                where m.quarantine->>'status' = 'pending'
                    and m.created_at < created_before
                order by m.created_at, m.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function room_messages_awaiting_quarantine(timestamptz, integer) from public');
        DB::statement('grant execute on function room_messages_awaiting_quarantine(timestamptz, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function room_messages_awaiting_quarantine(timestamptz, integer)');
        DB::statement('drop index room_messages_awaiting_quarantine_idx');
    }
};
