<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Balík pro účetní řízený dohodami (#2538): export ví, že ho Bára složila sama od sebe, a návrh, že o něm řemeslníkovi nemá
 * dát vědět na telefon. Balík se skládá první pracovní den, proto funkce plánovače hledá firmy první dva týdny měsíce
 * (firmě s jedním pracovním dnem v týdnu může první padnout na svátek); který den to je, ví příkaz z pracovní doby firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->boolean('self_started')->default(false));
        Schema::table('proposals', fn (Blueprint $table) => $table->boolean('quiet')->default(false));
        $this->monthOpening('extract(day from local.moment) <= 14');
    }

    public function down(): void
    {
        $this->monthOpening('extract(day from local.moment) = 1');
        Schema::table('proposals', fn (Blueprint $table) => $table->dropColumn('quiet'));
        Schema::table('company_exports', fn (Blueprint $table) => $table->dropColumn('self_started'));
    }

    private function monthOpening(string $days): void
    {
        DB::statement(<<<SQL
            create or replace function month_opening_companies(at_time timestamptz, from_hour integer, to_hour integer, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as \$\$
                select c.id
                from public.companies c
                cross join lateral (select at_time at time zone c.timezone as moment) as local
                where {$days}
                    and extract(hour from local.moment) >= from_hour
                    and extract(hour from local.moment) < to_hour
                    and (after_id is null or c.id > after_id)
                order by c.id
                limit max_rows
            \$\$
            SQL);
    }
};
