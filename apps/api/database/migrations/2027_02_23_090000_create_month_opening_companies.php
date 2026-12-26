<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Firmy, kterým právě začíná měsíc (#1625): v jejich pásmu je první den měsíce mezi hodinami `from_hour` (včetně)
 * a `to_hour` (bez ní). Plánovač je hledá napříč firmami, proto úzká funkce `security definer`, která vrací jen ID
 * firem; zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function month_opening_companies(at_time timestamptz, from_hour integer, to_hour integer, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                cross join lateral (select at_time at time zone c.timezone as moment) as local
                where extract(day from local.moment) = 1
                    and extract(hour from local.moment) >= from_hour
                    and extract(hour from local.moment) < to_hour
                    and (after_id is null or c.id > after_id)
                order by c.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function month_opening_companies(timestamptz, integer, integer, uuid, integer) from public');
        DB::statement('grant execute on function month_opening_companies(timestamptz, integer, integer, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function month_opening_companies(timestamptz, integer, integer, uuid, integer)');
    }
};
