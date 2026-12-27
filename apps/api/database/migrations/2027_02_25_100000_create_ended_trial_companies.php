<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Firmy, kterým do `ended_until` skončilo zkušební období, nikdy nezaplatily a důvod `reason` úsporného režimu ještě
 * nemají (#316). Na stavu firmy nezáleží: konec zkušebního období platí i pro firmu, kterou už v úsporném režimu drží
 * něco jiného. Plánovač je hledá napříč firmami, proto úzká funkce `security definer`, která vrací jen ID firem;
 * zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function ended_trial_companies(ended_until timestamptz, reason text, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select s.company_id
                from public.subscriptions s
                join public.companies c on c.id = s.company_id
                where s.trial_ends_at <= ended_until
                    and s.last_paid_at is null
                    and c.mode_reason is distinct from reason
                    and (c.held_mode_reasons -> reason) is null
                    and (after_id is null or s.company_id > after_id)
                order by s.company_id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function ended_trial_companies(timestamptz, text, uuid, integer) from public');
        DB::statement('grant execute on function ended_trial_companies(timestamptz, text, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function ended_trial_companies(timestamptz, text, uuid, integer)');
    }
};
