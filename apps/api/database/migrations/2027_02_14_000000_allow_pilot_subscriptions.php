<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Pouze dopředná migrace. Obnova NOT NULL by vyžadovala vymyslet chybějící ceny a konce zkoušek
// nebo smazat platná předplatná.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table subscriptions alter column trial_ends_at drop not null, alter column price_point drop not null');

        // Jen přidělené pilotní body. CREATE OR REPLACE zachová omezená práva funkce.
        DB::statement(<<<'SQL'
            create or replace function subscription_price_point_counts(plan_name text)
            returns table (price_point bigint, subscriptions bigint)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select s.price_point, count(*)
                from public.subscriptions s
                where s.plan = plan_name and s.price_point is not null
                group by s.price_point
            $$
            SQL);
    }
};
