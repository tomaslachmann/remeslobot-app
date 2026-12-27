<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sleva z nabídky je řádek nabídky (zakladatel 27. 12. 2026, #2444): verze si drží, co řemeslník řekl (`discounts`),
 * a řádek slevy má vlastní původ `discount` a zápornou částku. Položka má klíč řádku (`line_key`): číslo stálé v celé
 * nabídce, kterým se drží sleva na položku; další přiděluje `quotes.last_line_key` a číslo se nevrací. Řádek slevy klíč
 * nemá. Data se nepřevádějí: nasazená databáze s nabídkami není (zakladatel 27. 12. 2026) a do prvního nasazení se
 * migrace upravují na místě (README).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table quote_revisions add column discounts jsonb not null default '[]'");
        DB::statement('alter table quotes add column last_line_key integer not null default 0');
        DB::statement('alter table quote_lines add column line_key integer');
        DB::statement('alter table quote_lines add constraint quote_lines_line_key_unique unique (company_id, revision_id, line_key)');
        DB::statement('alter table quote_lines drop constraint quote_lines_origin_check');
        DB::statement("alter table quote_lines add constraint quote_lines_origin_check check (origin in ('price_list', 'measurement', 'said', 'discount'))");
        DB::statement("alter table quote_lines add constraint quote_lines_discount_check check (origin <> 'discount' or (unit_price < 0 and price_list_item_id is null and not vat_estimated))");
        DB::statement("alter table quote_lines add constraint quote_lines_line_key_check check ((origin = 'discount') = (line_key is null))");
    }

    public function down(): void
    {
        if (DB::table('quote_lines')->where('origin', 'discount')->exists()) {
            throw new RuntimeException('Nabídky mají řádky slev; bez nich by součty verzí neseděly, migraci nejde vrátit.');
        }
        DB::statement('alter table quote_lines drop constraint quote_lines_line_key_check');
        DB::statement('alter table quote_lines drop column line_key');
        DB::statement('alter table quotes drop column last_line_key');
        DB::statement('alter table quote_lines drop constraint quote_lines_discount_check');
        DB::statement('alter table quote_lines drop constraint quote_lines_origin_check');
        DB::statement("alter table quote_lines add constraint quote_lines_origin_check check (origin in ('price_list', 'measurement', 'said'))");
        DB::statement('alter table quote_revisions drop column discounts');
    }
};
