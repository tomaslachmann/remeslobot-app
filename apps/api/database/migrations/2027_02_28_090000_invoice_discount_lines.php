<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sleva na faktuře je řádek dokladu jako na nabídce (#2563, zakladatel 27. 12. 2026 k #2444): doklad si drží, co
 * řemeslník řekl (`discounts`), a řádek slevy má původ `discount` a zápornou cenu. Položka faktury z nabídky nese klíč
 * řádku nabídky (`line_key`), kterým se drží sleva na položku; nadiktovaná položka ani řádek slevy klíč nemají.
 * Položka dobropisu, která opravuje řádek slevy, má jeho původ i cenu. Data se nepřevádějí: faktura se slevou dosud
 * vzniknout nemohla.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table documents add column discounts jsonb not null default '[]'");
        DB::statement('alter table document_lines add column line_key integer');
        DB::statement('alter table document_lines add constraint document_lines_line_key_unique unique (company_id, document_id, line_key)');
        DB::statement('alter table document_lines drop constraint document_lines_origin_check');
        DB::statement("alter table document_lines add constraint document_lines_origin_check check (origin in ('price_list', 'measurement', 'said', 'discount'))");
        DB::statement("alter table document_lines add constraint document_lines_discount_check check (origin <> 'discount' or (unit_price < 0 and line_key is null and price_list_item_id is null and not vat_estimated and source_cost_id is null))");
    }

    public function down(): void
    {
        if (DB::table('document_lines')->where('origin', 'discount')->exists()) {
            throw new RuntimeException('Doklady mají řádky slev; bez nich by součty dokladů neseděly, migraci nejde vrátit.');
        }
        DB::statement('alter table document_lines drop constraint document_lines_discount_check');
        DB::statement('alter table document_lines drop constraint document_lines_origin_check');
        DB::statement("alter table document_lines add constraint document_lines_origin_check check (origin in ('price_list', 'measurement', 'said'))");
        DB::statement('alter table document_lines drop column line_key');
        DB::statement('alter table documents drop column discounts');
    }
};
