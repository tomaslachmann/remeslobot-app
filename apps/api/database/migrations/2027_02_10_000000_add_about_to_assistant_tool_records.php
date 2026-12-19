<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Čeho se snímek v paměti nástrojů týká a v jaké verzi (#1717, varianta B, `SnapshotVersions`): `about` je objekt
 * `{id agregátu: seq poslední události}` v době zápisu. Při přehrání se porovná s logem událostí a snímek, jehož agregát
 * se od té doby změnil, se přehraje jako dřívější stav. Bez `about` (starší řádky, výsledek bez agregátu) se přehraje jako dřív,
 * proto žádné doplňování starých řádků. Obnovený tah řádek přepíše i s `about`. Index logu podle agregátu čte poslední událost
 * agregátů jedním dotazem pod RLS firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_tool_records', function (Blueprint $table) {
            $table->jsonb('about')->nullable();
        });
        DB::statement("alter table assistant_tool_records add constraint assistant_tool_records_about_check check (about is null or jsonb_typeof(about) = 'object')");
        DB::statement('grant update (about) on assistant_tool_records to '.Roles::APP);
        DB::statement('create index domain_events_company_aggregate on domain_events (company_id, aggregate_id, seq)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists domain_events_company_aggregate');
        DB::statement('revoke update (about) on assistant_tool_records from '.Roles::APP);
        Schema::table('assistant_tool_records', function (Blueprint $table) {
            $table->dropColumn('about');
        });
    }
};
