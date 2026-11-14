<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Zápis do cache v `model_calls` se jmenuje podle `CacheLifetime` (krátká a dlouhá), ne podle
 * životností jednoho providera (#754). Sloupce se jen přejmenují, hodnoty zůstanou. Funkce
 * `model_call_overview` mění vrácené sloupce, proto se zahodí a založí znovu se stejnými
 * právy; tělo v jazyce SQL drží jména sloupců jako text a přejmenování by ho rozbilo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'model_calls', [Roles::APP]);
        DB::statement('alter table model_calls rename column cache_write_5m_tokens to cache_write_short_tokens');
        DB::statement('alter table model_calls rename column cache_write_1h_tokens to cache_write_long_tokens');
        $this->overview('cache_write_short_tokens', 'cache_write_long_tokens');
    }

    public function down(): void
    {
        DB::statement('alter table model_calls rename column cache_write_short_tokens to cache_write_5m_tokens');
        DB::statement('alter table model_calls rename column cache_write_long_tokens to cache_write_1h_tokens');
        $this->overview('cache_write_5m_tokens', 'cache_write_1h_tokens');
    }

    /** Přehled záznamů pro `model:calls` (#411) nad sloupci zápisu do cache se jmény `$short` a `$long`. */
    private function overview(string $short, string $long): void
    {
        DB::statement('drop function if exists model_call_overview(uuid, text, uuid, integer)');
        DB::statement(<<<SQL
            create function model_call_overview(wanted_id uuid, wanted_purpose text, wanted_company uuid, max_rows integer)
            returns table (
                id uuid, company_id uuid, created_at timestamptz, purpose text, provider text, model text, status text,
                input_tokens integer, output_tokens integer, cache_read_tokens integer, {$short} integer,
                {$long} integer, cost_microusd bigint, usage_state text
            )
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as \$\$
                select c.id, c.company_id, c.created_at, c.purpose::text, c.provider::text, c.model::text, c.status::text,
                    c.input_tokens, c.output_tokens, c.cache_read_tokens, c.{$short},
                    c.{$long}, c.cost_microusd, c.usage_state::text
                from public.model_calls c
                where (wanted_id is null or c.id = wanted_id)
                  and (wanted_purpose is null or c.purpose = wanted_purpose)
                  and (wanted_company is null or c.company_id = wanted_company)
                order by c.created_at desc, c.id desc
                limit least(greatest(max_rows, 1), 500)
            \$\$
            SQL);
        DB::statement('revoke all on function model_call_overview(uuid, text, uuid, integer) from public');
        DB::statement('grant execute on function model_call_overview(uuid, text, uuid, integer) to '.Roles::APP);
    }
};
