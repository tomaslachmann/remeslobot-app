<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Předplacené období předplatného (#319): od kdy do kdy má firma zaplaceno. Otevírá a prodlužuje ho
 * jen přijatá platba; firma bez platby (pilot, zkušební období) ho nemá. Je nezávislé na měsíci
 * minut (`minutes_month_start`): minuty jsou měsíční i při roční platbě.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestampTz('paid_period_start')->nullable();
            $table->timestampTz('paid_period_end')->nullable();
        });
        DB::statement(<<<'SQL'
            alter table subscriptions add constraint subscriptions_paid_period_check check (
                (paid_period_start is null and paid_period_end is null)
                or (paid_period_start is not null and paid_period_end is not null and paid_period_end > paid_period_start)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table subscriptions drop constraint subscriptions_paid_period_check');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['paid_period_start', 'paid_period_end']);
        });
    }
};
