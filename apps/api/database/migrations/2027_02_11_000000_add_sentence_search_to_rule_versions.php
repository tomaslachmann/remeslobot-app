<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hledání ve větě dohody (#1618, druh záznamu `agreements`): trigramový index ve výrazu `f_unaccent(lower(canonical_sentence))`,
 * přesně jak ho čte `TextMatch` (migrace `add_text_search`). Věty verzí se nemění, takže stačí funkční index a verze
 * (neměnný řádek, trigger `rule_versions_immutable`) nepřibude o sloupec.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index rule_versions_sentence_trgm_idx on rule_versions using gin (f_unaccent(lower(canonical_sentence)) gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists rule_versions_sentence_trgm_idx');
    }
};
