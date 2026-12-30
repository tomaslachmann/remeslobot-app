<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Balík pro účetní řízený dohodami (#2538): export ví, že ho Bára složila sama od sebe, a návrh, že o něm řemeslníkovi nemá
 * dát vědět na telefon.
 *
 * Firmy pro plánovač hledá `monthly_pack_companies`: ty, kterým měsíc ještě nevyhodnotil; od kdy do kdy
 * v měsíci se vyhodnocuje, ví příkaz. Pozná je podle povedeného příkazu pod klíčem `key_prefix` + první den uplynulého měsíce (unikát
 * `action_invocations_idempotency`). Ne podle exportu: žádný nemusí být (není co balit) a mohl vzniknout i na přání,
 * třeba ještě před koncem měsíce.
 */
return new class extends Migration
{
    private const string OPENING = 'month_opening_companies(timestamptz, integer, integer, uuid, integer)';

    private const string PACKS = 'monthly_pack_companies(timestamptz, text, uuid, integer)';

    public function up(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->boolean('self_started')->default(false));
        Schema::table('proposals', fn (Blueprint $table) => $table->boolean('quiet')->default(false));
        DB::statement('drop function '.self::OPENING);
        DB::statement(<<<'SQL'
            create function monthly_pack_companies(at_time timestamptz, key_prefix text, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                cross join lateral (select at_time at time zone c.timezone as moment) as local
                where (after_id is null or c.id > after_id)
                    and not exists (
                        select 1 from public.action_invocations a
                        where a.company_id = c.id and a.outcome = 'ok'
                            and a.idempotency_key = key_prefix || to_char(date_trunc('month', local.moment) - interval '1 month', 'YYYY-MM-DD')
                    )
                order by c.id
                limit max_rows
            $$
            SQL);
        $this->grant(self::PACKS);
    }

    public function down(): void
    {
        DB::statement('drop function '.self::PACKS);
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
        $this->grant(self::OPENING);
        Schema::table('proposals', fn (Blueprint $table) => $table->dropColumn('quiet'));
        Schema::table('company_exports', fn (Blueprint $table) => $table->dropColumn('self_started'));
    }

    private function grant(string $function): void
    {
        DB::statement("revoke all on function {$function} from public");
        DB::statement("grant execute on function {$function} to ".Roles::APP);
    }
};
