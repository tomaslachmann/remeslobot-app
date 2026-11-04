<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Přehled záznamů volání modelu napříč firmami pro `model:calls` (#411). Jako provozní funkce
 * logu událostí (ADR 0038) vrací jen technické údaje, nikdy request, response ani chybu: obsah
 * (osobní údaje) se čte pod RLS v kontextu firmy záznamu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'model_calls', [Roles::APP]);
        DB::statement(<<<'SQL'
            create or replace function model_call_overview(wanted_id uuid, wanted_purpose text, wanted_company uuid, max_rows integer)
            returns table (
                id uuid, company_id uuid, created_at timestamptz, purpose text, provider text, model text, status text,
                input_tokens integer, output_tokens integer, cache_read_tokens integer, cache_write_5m_tokens integer,
                cache_write_1h_tokens integer, cost_microusd bigint, usage_state text
            )
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id, c.company_id, c.created_at, c.purpose::text, c.provider::text, c.model::text, c.status::text,
                    c.input_tokens, c.output_tokens, c.cache_read_tokens, c.cache_write_5m_tokens,
                    c.cache_write_1h_tokens, c.cost_microusd, c.usage_state::text
                from public.model_calls c
                where (wanted_id is null or c.id = wanted_id)
                  and (wanted_purpose is null or c.purpose = wanted_purpose)
                  and (wanted_company is null or c.company_id = wanted_company)
                order by c.created_at desc, c.id desc
                limit least(greatest(max_rows, 1), 500)
            $$
            SQL);
        DB::statement('revoke all on function model_call_overview(uuid, text, uuid, integer) from public');
        DB::statement('grant execute on function model_call_overview(uuid, text, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists model_call_overview(uuid, text, uuid, integer)');
    }
};
