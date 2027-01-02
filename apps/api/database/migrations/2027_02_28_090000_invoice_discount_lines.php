<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sleva na faktuře je řádek dokladu jako na nabídce (#2563, zakladatel 27. 12. 2026 k #2444): doklad si drží, co
 * řemeslník řekl (`discounts`), a řádek slevy má původ `discount` a zápornou cenu. Položka faktury z nabídky nese klíč
 * řádku nabídky (`line_key`), kterým se drží sleva na položku; nadiktovaná položka ani řádek slevy klíč nemají.
 * Řádek slevy na položku nese v `discounted_line_key` klíč té položky (sleva z celé nabídky ho nemá): dobropis podle něj
 * vrací slevu poměrně. Klíč položky má na dokladu víc řádků, když je na ně položka rozdělená. Faktura z přijaté nabídky si
 * drží, ze které je (`documents.quote_id`), a řádek slevy, která z jejích slev to je (`discount_no`, pořadí od 1) a kolik z ní
 * dal (`discount_given`): na další fakturu je k dispozici jen zbytek (zakladatel 31. 12. 2026).
 * Totéž nese řádek slevy nabídky (`quote_lines`): sleva řečená bez DPH se fakturám rozděluje po sazbách tak, jak ji mezi ně
 * rozdělila přijatá nabídka (zakladatel 31. 12. 2026: „Rozdělit podle sazeb“).
 * Do kterého dílu takové slevy řádek faktury patří, nese `discount_share` (kód sazby v přijaté nabídce): položka tu, kterou měla
 * v nabídce, i když se jí sazba na faktuře opravila, a řádek slevy tu, jejíž díl to je.
 * Položka dobropisu, která opravuje řádek slevy, má jeho původ i cenu. Data se nepřevádějí: faktura se slevou dosud
 * vzniknout nemohla.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table documents add column discounts jsonb not null default '[]'");
        Schema::table('documents', fn (Blueprint $table) => CompanyTable::foreign($table, 'quote_id', 'quotes')->nullable());
        DB::statement('alter table document_lines add column line_key integer');
        DB::statement('alter table document_lines add column discounted_line_key integer');
        DB::statement('alter table document_lines drop constraint document_lines_origin_check');
        DB::statement("alter table document_lines add constraint document_lines_origin_check check (origin in ('price_list', 'measurement', 'said', 'discount'))");
        DB::statement("alter table document_lines add constraint document_lines_discount_check check (origin <> 'discount' or (unit_price < 0 and line_key is null and price_list_item_id is null and not vat_estimated and source_cost_id is null))");
        DB::statement('alter table document_lines add column discount_share text');
        foreach (['document_lines', 'quote_lines'] as $lines) {
            DB::statement("alter table {$lines} add column discount_no smallint");
            DB::statement("alter table {$lines} add column discount_given bigint");
            DB::statement("alter table {$lines} add constraint {$lines}_discount_given_check check (num_nonnulls(discount_no, discount_given) = 0 or (num_nonnulls(discount_no, discount_given) = 2 and origin = 'discount' and discount_no > 0 and discount_given > 0))");
        }
        DB::statement("alter table document_lines add constraint document_lines_discounted_line_key_check check (discounted_line_key is null or origin = 'discount')");
    }

    public function down(): void
    {
        if (DB::table('document_lines')->where('origin', 'discount')->exists()) {
            throw new RuntimeException('Doklady mají řádky slev; bez nich by součty dokladů neseděly, migraci nejde vrátit.');
        }
        DB::statement('alter table document_lines drop constraint document_lines_discount_check');
        DB::statement('alter table document_lines drop constraint document_lines_origin_check');
        DB::statement("alter table document_lines add constraint document_lines_origin_check check (origin in ('price_list', 'measurement', 'said'))");
        DB::statement('alter table document_lines drop column discount_share');
        foreach (['document_lines', 'quote_lines'] as $lines) {
            DB::statement("alter table {$lines} drop column discount_given");
            DB::statement("alter table {$lines} drop column discount_no");
        }
        DB::statement('alter table document_lines drop column discounted_line_key');
        DB::statement('alter table document_lines drop column line_key');
        DB::statement('alter table documents drop column quote_id');
        DB::statement('alter table documents drop column discounts');
    }
};
