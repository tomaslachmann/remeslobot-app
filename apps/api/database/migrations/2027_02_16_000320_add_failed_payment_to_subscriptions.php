<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Neprošlá platba předplatného (#320): kdy neprošla (`payment_failed_at`), od kdy kvůli ní není zaplaceno
 * (`unpaid_since`), kdy firma dostala první upozornění, od kterého běží lhůty (`arrears_notified_at`), a kdy byla
 * poslední přijatá platba (`last_paid_at`), podle které se pozná opožděné hlášení o neprošlé platbě.
 *
 * Plánovač hledá firmy s nezaplaceným předplatným napříč firmami, proto úzká funkce `security definer`, která
 * vrací jen ID firem; zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestampTz('last_paid_at')->nullable();
            $table->timestampTz('payment_failed_at')->nullable();
            $table->timestampTz('unpaid_since')->nullable();
            $table->timestampTz('arrears_notified_at')->nullable();
        });
        DB::statement('alter table subscriptions add constraint subscriptions_unpaid_check check ((payment_failed_at is null) = (unpaid_since is null))');
        DB::statement('alter table subscriptions add constraint subscriptions_arrears_notified_check check (arrears_notified_at is null or (unpaid_since is not null and arrears_notified_at >= unpaid_since))');

        DB::statement(<<<'SQL'
            create function unpaid_companies(since_until timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select s.company_id
                from public.subscriptions s
                where s.unpaid_since <= since_until
                    and (after_id is null or s.company_id > after_id)
                order by s.company_id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function unpaid_companies(timestamptz, uuid, integer) from public');
        DB::statement('grant execute on function unpaid_companies(timestamptz, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function unpaid_companies(timestamptz, uuid, integer)');
        DB::statement('alter table subscriptions drop constraint subscriptions_arrears_notified_check');
        DB::statement('alter table subscriptions drop constraint subscriptions_unpaid_check');
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn(['last_paid_at', 'payment_failed_at', 'unpaid_since', 'arrears_notified_at']));
    }
};
