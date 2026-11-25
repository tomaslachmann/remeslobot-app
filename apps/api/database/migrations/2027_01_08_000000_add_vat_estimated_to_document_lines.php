<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Položka konceptu faktury nese příznak, že její sazba DPH je jen odhad (výchozí sazba firmy u volné položky
 * plátce, CONTEXT: Výchozí sazba DPH; #1487). Koncept s takovou položkou se nevystaví (`DocumentContent::fromDraft()`),
 * odhadnout jde jen sazbu, která na položce je. Dosavadní položky odhad nemají.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table document_lines add column vat_estimated boolean not null default false');
        DB::statement('alter table document_lines add constraint document_lines_vat_estimated_check check (not vat_estimated or vat_code is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table document_lines drop constraint document_lines_vat_estimated_check');
        DB::statement('alter table document_lines drop column vat_estimated');
    }
};
