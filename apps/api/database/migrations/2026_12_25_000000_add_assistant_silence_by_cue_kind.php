<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Metrika mlčení Hlídače (#1138): kolik myslících tahů skončilo rozhodnutím `silent` (`stay_silent`),
 * po druhu podnětu, který tah vzal. Počty napříč firmami bez osobních údajů, proto úzká funkce
 * (ADR 0038). Tah s víc druhy podnětů se počítá u každého z nich. `silent` je mlčení z úsudku
 * (`stay_silent`); technické `no_decision` (tah skončil bez rozhodnutí) je zvlášť.
 */
return new class extends Migration
{
    private const string SIGNATURE = 'assistant_silence_by_cue_kind(date)';

    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'assistant_decisions', [Roles::APP]);
        DB::statement('create index if not exists assistant_cues_turn_idx on assistant_cues (company_id, turn_id)');
        DB::statement(<<<'SQL'
            create function assistant_silence_by_cue_kind(since date)
            returns table (cue_kind text, turns bigint, silent bigint, no_decision bigint)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.kind::text, count(distinct d.id), count(distinct d.id) filter (where d.kind = 'silent' and d.reason <> 'no_decision'),
                    count(distinct d.id) filter (where d.reason = 'no_decision')
                from public.assistant_decisions d
                join public.assistant_cues c on c.company_id = d.company_id and c.turn_id = d.turn_id
                where d.local_date >= since
                group by c.kind
                order by c.kind
            $$
            SQL);
        DB::statement('revoke all on function '.self::SIGNATURE.' from public');
        DB::statement('grant execute on function '.self::SIGNATURE.' to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function '.self::SIGNATURE);
        DB::statement('drop index assistant_cues_turn_idx');
    }
};
