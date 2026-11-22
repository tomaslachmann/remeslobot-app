<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Původ verze dohody `person_merge` (#1111): dohodu přesunulo na výsledného člověka sloučení lidí,
 * `origin_ref` je řádek `person_merges`. Verze zůstávají neměnné, trigger se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_origin_check');
        DB::statement("alter table rule_versions add constraint rule_versions_origin_check check (origin in ('sentence', 'onboarding', 'template', 'proposal', 'person_merge'))");
    }

    public function down(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_origin_check');
        DB::statement("alter table rule_versions add constraint rule_versions_origin_check check (origin in ('sentence', 'onboarding', 'template', 'proposal'))");
    }
};
