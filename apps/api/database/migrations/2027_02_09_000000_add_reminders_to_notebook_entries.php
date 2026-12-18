<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Připomínka jako vlastnost záznamu Zápisníku (#300, zakladatel 18. 12. 2026: volné seznamy, žádné pevné druhy):
 * `remind_at` je okamžik příštího upozornění (`null` = záznam nic nepřipomíná), `recurrence` volitelné opakování
 * (JSON: jednotka, krok, den v měsíci, čas dne v pásmu firmy). Odeslané upozornění `remind_at` posune na další výskyt,
 * nebo ho vymaže. Plánovač (`notebook:reminders`) hledá splatné záznamy napříč firmami úzkou funkcí
 * `notebook_reminders_due`, každý pak mění akce své firmy pod RLS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notebook_entries', function (Blueprint $table) {
            $table->timestampTz('remind_at')->nullable();
            $table->jsonb('recurrence')->nullable();
        });
        DB::statement(<<<'SQL'
            alter table notebook_entries
                add constraint notebook_entries_recurrence_check check (recurrence is null or remind_at is not null),
                add constraint notebook_entries_remind_state_check check (remind_at is null or state = 'open')
            SQL);
        DB::statement("create index notebook_entries_remind_at_index on notebook_entries (remind_at) where remind_at is not null and state = 'open'");
        DB::statement(<<<'SQL'
            create or replace function notebook_reminders_due(due_before timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid, remind_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select e.company_id, e.id, e.remind_at
                from public.notebook_entries e
                where e.remind_at <= due_before and e.state = 'open'
                order by e.remind_at, e.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function notebook_reminders_due(timestamptz, integer) from public');
        DB::statement('grant execute on function notebook_reminders_due(timestamptz, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists notebook_reminders_due(timestamptz, integer)');
        DB::statement('drop index if exists notebook_entries_remind_at_index');
        DB::statement('alter table notebook_entries drop constraint if exists notebook_entries_recurrence_check, drop constraint if exists notebook_entries_remind_state_check');
        Schema::table('notebook_entries', fn (Blueprint $table) => $table->dropColumn(['remind_at', 'recurrence']));
    }
};
