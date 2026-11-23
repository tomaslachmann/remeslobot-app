<?php

use App\Domain\Documents\Issuance\DocumentContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Důvod opravy dobropisu (§ 45 odst. 1 písm. e ZDPH; #54, review #1411): text řemeslníka, jak ho zadal, bez bílých
 * znaků na okrajích. Jde do snímku vystavení a do pečeti. Délku hlídá i databáze, stejnou mez jako
 * {@see DocumentContent::REASON_LIMIT}.
 *
 * Povinnost hlídá databáze i mimo `CreditNoteContent` (review #1423, S2): vystavený doklad má důvod právě tehdy, když
 * opravuje jiný doklad (`original_document_id`), bez větvení podle typu. Koncept ho nemá ještě nikdy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table documents add column correction_reason text');
        DB::statement("alter table documents add constraint documents_correction_reason_check check (correction_reason is null or (btrim(correction_reason) <> '' and char_length(correction_reason) <= 1000))");
        DB::statement("alter table documents add constraint documents_correction_reason_required_check check (state = 'draft' or ((original_document_id is null) = (correction_reason is null)))");
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_correction_reason_required_check');
        DB::statement('alter table documents drop constraint documents_correction_reason_check');
        DB::statement('alter table documents drop column correction_reason');
    }
};
