<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Předplatné firmy (#317, datový model §2): tarif, cenový bod, období platby a minuty měsíce.
 * Firma má právě jedno. Tarif a období jsou jména modulů z registrů, databáze hlídá jen jejich
 * tvar. Částky jsou v haléřích bez DPH (ADR 0039). Minuty a strop doplatku jsou měsíční,
 * měsíc minut je nezávislý na období platby. Existujícím firmám se předplatné nedoplňuje:
 * před nasazením jsou jen vývojová data (rozhodnutí v #317).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->unique('company_id');
            $table->string('plan');
            $table->bigInteger('price_point');
            $table->char('currency', 3);
            $table->string('billing_period');
            $table->integer('minutes_included');
            $table->integer('minutes_used_month')->default(0);
            $table->bigInteger('overage_cap');
            $table->timestampTz('minutes_month_start');
            $table->timestampTz('trial_ends_at');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        $name = Named::PATTERN;
        DB::statement("alter table subscriptions add constraint subscriptions_plan_check check (plan ~ '{$name}')");
        DB::statement("alter table subscriptions add constraint subscriptions_billing_period_check check (billing_period ~ '{$name}')");
        DB::statement('alter table subscriptions add constraint subscriptions_price_point_check check (price_point > 0)');
        DB::statement("alter table subscriptions add constraint subscriptions_currency_check check (currency = 'CZK')");
        DB::statement('alter table subscriptions add constraint subscriptions_minutes_check check (minutes_included >= 0 and minutes_used_month >= 0)');
        DB::statement('alter table subscriptions add constraint subscriptions_overage_cap_check check (overage_cap >= 0)');
        CompanyTable::enableRls('subscriptions');

        // Vyvážený los cenového bodu potřebuje počty přes všechny firmy; úzká funkce vrací jen
        // počet předplatných tarifu na cenový bod, nic o konkrétní firmě.
        DB::statement(<<<'SQL'
            create or replace function subscription_price_point_counts(plan_name text)
            returns table (price_point bigint, subscriptions bigint)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select s.price_point, count(*)
                from public.subscriptions s
                where s.plan = plan_name
                group by s.price_point
            $$
            SQL);
        DB::statement('revoke all on function subscription_price_point_counts(text) from public');
        DB::statement('grant execute on function subscription_price_point_counts(text) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists subscription_price_point_counts(text)');
        Schema::dropIfExists('subscriptions');
    }
};
