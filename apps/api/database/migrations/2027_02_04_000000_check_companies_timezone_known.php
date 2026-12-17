<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Pásmo firmy smí do databáze, jen když s ním databáze umí počítat (#791). Den firmy
 * počítá SQL přes `at time zone companies.timezone` na více místech (útrata, razítko
 * událostí, ranní briefingy, SMS, doklady); název, který Postgres nezná (starší
 * `Europe/Kiev` v obrazu bez zpětně kompatibilních názvů), by každé z nich shodil
 * chybou 22023, a briefingy všem firmám. Pravidlo je proto jednou, u sloupce: zápis
 * takového názvu skončí porušením `companies_timezone_known` hned, i mimo model.
 * Kanonický IANA název dál hlídá `TimezoneCast` (ADR 0038); tady jde jen o to, co
 * databáze zná. Dat před pilotem není, kontrola nic nepřevádí.
 *
 * Kontrola se znovu vyhodnotí při obnově ze zálohy (pg_dump ji zapíše do tabulky,
 * vyhodnotí se při COPY): když Postgres s jinou tzdata uložený název nezná, obnova
 * `companies` a všeho s FK na firmu spadne. Před obnovou na jiném obrazu proto ověřit
 * `select timezone from companies where not timezone_is_known(timezone)` (#119).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function timezone_is_known(zone text) returns boolean language plpgsql stable as $$
            begin
                perform now() at time zone zone;
                return true;
            exception when invalid_parameter_value then
                return false;
            end
            $$
            SQL);
        DB::statement('alter table companies add constraint companies_timezone_known check (timezone_is_known(timezone))');
    }

    public function down(): void
    {
        DB::statement('alter table companies drop constraint companies_timezone_known');
        DB::statement('drop function timezone_is_known(text)');
    }
};
