<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Položka nabídky snížená slevou drží cenu za jednotku před slevou (#47): z ní se počítá jiná sleva, která tuhle nahradí,
 * takže se slevy nesčítají. `null` = cena položky slevou snížená není. Dosavadní položky údaj nemají.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table quote_lines add column price_before_discount bigint');
        DB::statement('alter table quote_lines add constraint quote_lines_price_before_discount_check check (price_before_discount between -9007199254740991 and 9007199254740991)');
    }

    public function down(): void
    {
        DB::statement('alter table quote_lines drop constraint quote_lines_price_before_discount_check');
        DB::statement('alter table quote_lines drop column price_before_discount');
    }
};
