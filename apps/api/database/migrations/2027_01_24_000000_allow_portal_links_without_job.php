<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Odkaz do portálu na člověka (#1881, ADR 0002): odkaz bez zakázky patří přímo svému příjemci a ukáže jeho doklady
 * bez zakázky. Příjemce (`person_id`) má každý odkaz, takže pravidlo „právě jedno z `job_id`/`person_id`“ jako
 * u dokladů tu neplatí; zakázka je jen nepovinná. Cizí klíč `(company_id, job_id)` platí dál pro odkaz se zakázkou.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table portal_links alter column job_id drop not null');
    }

    public function down(): void
    {
        DB::statement('delete from portal_links where job_id is null');
        DB::statement('alter table portal_links alter column job_id set not null');
    }
};
