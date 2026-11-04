<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Předplatné firmy (#317, datový model §2): tarif, cenový bod, období platby a minuty období.
 * Firma má právě jedno. Tarif a období jsou jména modulů z registrů, databáze hlídá jen jejich
 * tvar. Částky jsou v haléřích bez DPH (ADR 0039).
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
            $table->integer('minutes_used_period')->default(0);
            $table->bigInteger('overage_cap');
            $table->timestampTz('period_start');
            $table->timestampTz('trial_ends_at');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        $name = Named::PATTERN;
        DB::statement("alter table subscriptions add constraint subscriptions_plan_check check (plan ~ '{$name}')");
        DB::statement("alter table subscriptions add constraint subscriptions_billing_period_check check (billing_period ~ '{$name}')");
        DB::statement('alter table subscriptions add constraint subscriptions_price_point_check check (price_point > 0)');
        DB::statement("alter table subscriptions add constraint subscriptions_currency_check check (currency = 'CZK')");
        DB::statement('alter table subscriptions add constraint subscriptions_minutes_check check (minutes_included >= 0 and minutes_used_period >= 0)');
        DB::statement('alter table subscriptions add constraint subscriptions_overage_cap_check check (overage_cap >= 0)');
        CompanyTable::enableRls('subscriptions');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
