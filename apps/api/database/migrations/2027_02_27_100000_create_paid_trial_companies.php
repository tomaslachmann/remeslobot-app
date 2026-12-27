<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Firmy, které se vedou ve zkušebním období, i když jim do `ended_until` skončilo a už zaplatily (#2496). Firmu
 * v úsporném režimu nevrací, tu nejdřív pustí jeho přepínač. Plánovač je hledá napříč firmami, proto úzká funkce
 * `security definer`, která vrací jen ID firem; zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function paid_trial_companies(ended_until timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select s.company_id
                from public.subscriptions s
                join public.companies c on c.id = s.company_id
                where s.trial_ends_at <= ended_until
                    and s.last_paid_at is not null
                    and c.mode = 'trial'
                    and (after_id is null or s.company_id > after_id)
                order by s.company_id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function paid_trial_companies(timestamptz, uuid, integer) from public');
        DB::statement('grant execute on function paid_trial_companies(timestamptz, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function paid_trial_companies(timestamptz, uuid, integer)');
    }
};
