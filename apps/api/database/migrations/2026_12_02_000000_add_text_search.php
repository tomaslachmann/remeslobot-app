<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Základ hledání v textu (#841, ADR 0041): `unaccent` zahodí diakritiku, `pg_trgm` najde shodu
 * s překlepem a se zkráceným jménem. Obě jsou `contrib` rozšíření výchozího obrazu Postgresu.
 *
 * Samotný `unaccent()` je `STABLE` a do indexu nejde, proto `f_unaccent(text)` označená
 * `IMMUTABLE` (slovník `unaccent` se po instalaci rozšíření nemění, takže stejný vstup dá vždy
 * stejný výstup a index zůstane platný; jen výměna slovníku by vyžadovala `reindex`; schéma je v názvu napevno, aby funkce nezávisela
 * na `search_path`). GIN indexy leží nad `f_unaccent(lower(sloupec))`, přesně ve výrazu, který
 * skládá `App\Support\Search\TextMatch`. `lower()` převádí podle locale databáze; obraz `postgres:18` (compose i `ci.yml`) má
 * `en_US.utf8`, ve kterém `lower('Č')` je `č` (hlídá `TextMatchTest`). Migrace jde pustit na prázdné i naplněné databázi:
 * rozšíření ani funkce se nepřepisují a indexy se staví nad existujícími řádky.
 */
return new class extends Migration
{
    /** Sloupce s trigramovým indexem podle tabulky. */
    private const array INDEXED = [
        'persons' => ['display_name', 'short_name'],
        'jobs' => ['title', 'job_site_address'],
    ];

    public function up(): void
    {
        DB::statement('create extension if not exists pg_trgm');
        DB::statement('create extension if not exists unaccent');
        DB::statement("create or replace function f_unaccent(text) returns text language sql immutable parallel safe strict as \$\$ select public.unaccent('public.unaccent', \$1) \$\$");

        foreach (self::INDEXED as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("create index if not exists {$table}_{$column}_trgm_idx on {$table} using gin (f_unaccent(lower({$column})) gin_trgm_ops)");
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXED as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("drop index if exists {$table}_{$column}_trgm_idx");
            }
        }
        DB::statement('drop function if exists f_unaccent(text)');
    }
};
