<?php

use App\Domain\Documents\Issuance\DocumentContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Důvod opravy dobropisu (§ 45 odst. 1 písm. e ZDPH; #54, review #1411): text řemeslníka, jak ho zadal, bez bílých
 * znaků na okrajích. Jde do snímku vystavení a do pečeti; doklad, který nic neopravuje, ho nemá (`null`). Délku
 * hlídá i databáze, stejnou mez jako {@see DocumentContent::REASON_LIMIT}.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table documents add column correction_reason text');
        DB::statement('alter table documents add constraint documents_correction_reason_check check (correction_reason is null or char_length(correction_reason) between 1 and 1000)');
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_correction_reason_check');
        DB::statement('alter table documents drop column correction_reason');
    }
};
