<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hledání v názvu dokumentu (#2286, druh záznamu `papers`): trigramový index ve výrazu `f_unaccent(lower(title))`,
 * přesně jak ho čte `TextMatch` (vzor `add_sentence_search_to_rule_versions`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index papers_title_trgm_idx on papers using gin (f_unaccent(lower(title)) gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists papers_title_trgm_idx');
    }
};
