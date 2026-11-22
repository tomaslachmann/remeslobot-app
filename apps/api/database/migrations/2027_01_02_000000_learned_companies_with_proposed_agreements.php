<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Týdenní shrnutí toho, co se Bára naučila, ukazuje i dohody z jejího návrhu (#1222): firmy, které
 * má plánovač projít, jsou teď i ty, kde od `created_since` řemeslník potvrdil dohodu s původem
 * `proposal`. Funkce se jmenuje dál podle paměti (stejný podpis, `security definer` nad RLS vrací
 * jen ID firem); co dál, čte příkaz v kontextu každé firmy. Částečný index drží hledání dohod malé.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index rule_versions_proposal_confirmed_idx on rule_versions (confirmed_at) where origin = 'proposal'");
        DB::statement(self::definition(withAgreements: true));
    }

    public function down(): void
    {
        DB::statement(self::definition(withAgreements: false));
        DB::statement('drop index rule_versions_proposal_confirmed_idx');
    }

    private static function definition(bool $withAgreements): string
    {
        $select = $withAgreements ? 'select' : 'select distinct';
        $agreements = $withAgreements ? <<<'SQL'
                union
                select v.company_id
                from public.rule_versions v
                where v.confirmed_at >= created_since and v.origin = 'proposal'
            SQL : '';

        return <<<SQL
            create or replace function memories_learned_companies(created_since timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as \$\$
                select c.company_id from (
                    {$select} m.company_id
                    from public.memories m
                    where m.created_at >= created_since and m.forgotten_at is null
                    {$agreements}
                ) c
                where after_id is null or c.company_id > after_id
                order by c.company_id
                limit max_rows
            \$\$
            SQL;
    }
};
