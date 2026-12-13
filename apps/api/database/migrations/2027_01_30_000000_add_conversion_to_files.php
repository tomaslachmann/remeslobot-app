<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Převod nahraného obrázku na JPEG pro PDF (#1961): po úspěšném převodu vede tentýž soubor na obsah JPEG
 * (`converted_at`) a původní obsah se smaže (rozhodnutí zakladatele 13. 12.), po selhání zůstane originál
 * (`conversion_failed_at`). Nejvýš jedno z obojího; bez obojího převod čeká nebo se netýká.
 * Identita souboru zůstává neměnná až na jedinou výjimku: obsah (`object_id`) se vymění právě jednou, a to
 * v témže zápisu, který nastaví `converted_at`. Jedna vazba obsahu na předmět platí jen pro nepřevedené soubory:
 * tentýž obrázek nahraný dvakrát (nebo v jiném formátu) dá po převodu tentýž JPEG u obou souborů.
 * Převedený soubor si drží otisk původního obsahu (`original_sha256`, jen otisk, obsah se maže), aby opakované
 * nahrání téhož originálu po převodu vrátilo týž soubor jako před ním (`ReserveFile`); zapisuje se v témže zápisu.
 * Před pilotem nejsou data, nic se nepřevádí zpětně.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table files add column converted_at timestamptz, add column conversion_failed_at timestamptz, add column original_sha256 text');
        DB::statement('alter table files add constraint files_conversion_check check (converted_at is null or conversion_failed_at is null)');
        DB::statement('alter table files add constraint files_original_check check ((original_sha256 is null) = (converted_at is null))');
        DB::statement('create index files_original_sha256 on files (company_id, original_sha256) where original_sha256 is not null');
        DB::statement('alter table files drop constraint files_reference_unique');
        DB::statement('create unique index files_reference_unique on files (company_id, object_id, subject_type, subject_id, retention_class, origin) where converted_at is null');
        self::identity(<<<'SQL'
            if (new.retention_class, new.company_id, new.subject_type, new.subject_id, new.origin) is distinct from (old.retention_class, old.company_id, old.subject_type, old.subject_id, old.origin)
                or ((new.object_id, new.original_sha256) is distinct from (old.object_id, old.original_sha256) and not (old.converted_at is null and new.converted_at is not null))
                or (old.converted_at is not null and new.converted_at is distinct from old.converted_at) then
            SQL);
    }

    public function down(): void
    {
        self::identity(<<<'SQL'
            if (new.retention_class, new.company_id, new.object_id, new.subject_type, new.subject_id, new.origin) is distinct from (old.retention_class, old.company_id, old.object_id, old.subject_type, old.subject_id, old.origin) then
            SQL);
        DB::statement('drop index files_reference_unique');
        DB::statement('alter table files drop column converted_at, drop column conversion_failed_at, drop column original_sha256');
        DB::statement('alter table files add constraint files_reference_unique unique (company_id, object_id, subject_type, subject_id, retention_class, origin)');
    }

    /** Funkce triggeru `keep_file_identity` s danou podmínkou porušení identity. */
    private static function identity(string $violation): void
    {
        DB::statement(<<<SQL
            create or replace function keep_file_identity() returns trigger language plpgsql as \$\$
            begin
                {$violation}
                    raise exception 'Identitu souboru nelze měnit.' using errcode = '23514';
                end if;
                return new;
            end
            \$\$
            SQL);
    }
};
