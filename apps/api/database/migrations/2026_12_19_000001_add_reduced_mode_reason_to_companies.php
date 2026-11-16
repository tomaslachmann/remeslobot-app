<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Důvod úsporného režimu firmy (#1118, CONTEXT: Úsporný režim): `companies.mode = reduced` právě
 * s důvodem, se stavem před ním a s okamžikem, kdy důvod platí. Důvod je modul v registru, proto
 * CHECK jen tvar jména. Mění ho jen akce přepínače `SwitchReducedMode`.
 *
 * Plánovač hledá napříč firmami ty, které se z úsporného režimu vracejí samy (tvrdý strop), proto
 * úzká funkce `security definer`, která vrací jen ID firem; zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('mode_reason', 32)->nullable();
            // Stav před úsporným režimem, do kterého se firma vrátí: zkušební období, nebo předplatné.
            $table->string('previous_mode', 16)->nullable();
            $table->timestampTz('mode_reason_at')->nullable();
        });
        DB::statement("alter table companies add constraint companies_mode_reason_name_check check (mode_reason ~ '".Named::PATTERN."')");
        DB::statement("alter table companies add constraint companies_previous_mode_check check (previous_mode in ('trial', 'active'))");
        DB::statement(<<<'SQL'
            alter table companies add constraint companies_mode_reason_check check (
                (mode = 'reduced') = (mode_reason is not null)
                and (mode_reason is null) = (previous_mode is null)
                and (mode_reason is null) = (mode_reason_at is null)
            )
            SQL);

        DB::statement(<<<'SQL'
            create function reduced_mode_companies(reasons text[], after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                where c.mode = 'reduced'
                    and c.mode_reason = any(reasons)
                    and (after_id is null or c.id > after_id)
                order by c.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function reduced_mode_companies(text[], uuid, integer) from public');
        DB::statement('grant execute on function reduced_mode_companies(text[], uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function reduced_mode_companies(text[], uuid, integer)');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['mode_reason', 'previous_mode', 'mode_reason_at']));
    }
};
