<?php

use App\Domain\Costs\Actions\CorrectCost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verze nákladu (#1545): oprava jistých údajů ({@see CorrectCost}) se podává s verzí, kterou
 * Bára viděla, a nepřebije změnu, která mezitím proběhla. Verzi zvyšuje trigger při každé změně řádku, takže ji nemusí
 * hlídat každá akce nad nákladem zvlášť (upřesnění, doložení, zrušení, oprava).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table costs add column version integer not null default 1 check (version >= 1);
            create function bump_cost_version() returns trigger language plpgsql as $$
            begin
                new.version := old.version + 1;
                return new;
            end
            $$;
            create trigger costs_bump_version before update on costs
                for each row execute function bump_cost_version();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger costs_bump_version on costs;
            drop function bump_cost_version();
            alter table costs drop column version;
            SQL);
    }
};
