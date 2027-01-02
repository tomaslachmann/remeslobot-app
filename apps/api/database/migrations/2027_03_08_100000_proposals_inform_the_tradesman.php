<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Návrh ví, jak se o něm řemeslník dozví (#2539, `Inform`): `alert` na telefon i v aplikaci, `quiet` jen v aplikaci, `log`
 * jen v deníku. Nahrazuje příznak `quiet`. Mění se typ sloupce, ne řádky, takže na RLS nezáleží.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table proposals alter column quiet drop default');
        DB::statement("alter table proposals alter column quiet type text using case when quiet then 'quiet' else 'alert' end");
        DB::statement('alter table proposals rename column quiet to inform');
        DB::statement("alter table proposals add constraint proposals_inform check (inform in ('alert', 'quiet', 'log'))");
    }

    public function down(): void
    {
        DB::statement('alter table proposals drop constraint proposals_inform');
        DB::statement('alter table proposals rename column inform to quiet');
        DB::statement("alter table proposals alter column quiet type boolean using quiet <> 'alert'");
        DB::statement('alter table proposals alter column quiet set default false');
    }
};
