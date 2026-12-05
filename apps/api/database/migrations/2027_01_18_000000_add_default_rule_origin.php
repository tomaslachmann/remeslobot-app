<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Původ verze dohody `default` (#1791, review #1807 L1): výchozí dohoda, kterou nové firmě dodal produkt
 * (`DefaultAgreements`; zakladatel 5. 12. 2026 „vse je dohoda my jen dodame defaulty“), odlišená od dohody ze
 * seznámení (`onboarding`). Verze zůstávají neměnné, trigger se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_origin_check');
        DB::statement("alter table rule_versions add constraint rule_versions_origin_check check (origin in ('sentence', 'onboarding', 'template', 'proposal', 'person_merge', 'default'))");
    }

    public function down(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_origin_check');
        DB::statement("alter table rule_versions add constraint rule_versions_origin_check check (origin in ('sentence', 'onboarding', 'template', 'proposal', 'person_merge'))");
    }
};
