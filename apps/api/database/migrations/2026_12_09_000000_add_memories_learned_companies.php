<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Týdenní shrnutí toho, co se Bára naučila (#286): plánovač hledá napříč firmami ty, které mají
 * od `created_since` nějakou paměť, kterou Bára drží. Paměť je pod RLS, proto úzká funkce
 * `security definer`, která vrací jen ID firem; co dál, čte příkaz v kontextu každé firmy.
 * Index nad `created_at` drží hledání malé, i když tabulka poroste.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index memories_created_at_idx on memories (created_at) where forgotten_at is null');
        DB::statement(<<<'SQL'
            create function memories_learned_companies(created_since timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select distinct m.company_id
                from public.memories m
                where m.created_at >= created_since
                    and m.forgotten_at is null
                    and (after_id is null or m.company_id > after_id)
                order by m.company_id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function memories_learned_companies(timestamptz, uuid, integer) from public');
        DB::statement('grant execute on function memories_learned_companies(timestamptz, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function memories_learned_companies(timestamptz, uuid, integer)');
        DB::statement('drop index memories_created_at_idx');
    }
};
