<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jediná výjimka v neměnnosti vystaveného dokladu (#1882, story #1659, zakladatel 9. 12. 2026: „Ano, jen zařazení
 * (Doporučeno)“): doklad bez zakázky jde jednou přiřadit k zakázce téhož zákazníka a při sloučení lidí převést na
 * výsledného člověka. Mění se jen zařazení (`job_id`, `person_id`) a `updated_at`; číslo, snímek, pečeť, verze ani nic
 * dalšího ne (porovnává se celý řádek bez těch tří sloupců, takže i sloupec přidaný později je chráněný). Pečeť zařazení
 * nezahrnuje a PDF se znovu nevykresluje. Doklad, který už zakázku má, zůstane u ní navždy.
 *
 * Zakázka musí patřit člověku dokladu; nový člověk musí být výsledek sloučení dosavadního (řádek `person_merges`).
 */
return new class extends Migration
{
    /** Dosavadní začátek `protect_document()`: vystavený doklad se nemění vůbec. */
    private const string IMMUTABLE = <<<'SQL'
        if TG_OP <> 'INSERT' and OLD.state = 'issued' then
            raise exception 'issued_document_is_immutable' using errcode = '23514';
        end if;
        SQL;

    /** Nový začátek: výjimka jen pro zařazení dokladu bez zakázky. */
    private const string REASSIGNABLE = <<<'SQL'
        if TG_OP = 'UPDATE' and OLD.state = 'issued' and OLD.job_id is null
            and (to_jsonb(NEW) - array['job_id', 'person_id', 'updated_at']) = (to_jsonb(OLD) - array['job_id', 'person_id', 'updated_at'])
            and (
                -- Přiřazení k zakázce téhož zákazníka.
                (NEW.job_id is not null and NEW.person_id is null and exists (
                    select 1 from jobs where company_id = NEW.company_id and id = NEW.job_id and customer_person_id = OLD.person_id))
                -- Převod na výsledného člověka při sloučení lidí: řádek sloučení vzniká před kroky (`MergePersons`).
                or (NEW.job_id is null and NEW.person_id is distinct from OLD.person_id and exists (
                    select 1 from person_merges where company_id = NEW.company_id
                        and from_person_id = OLD.person_id and into_person_id = NEW.person_id))
            ) then
            return NEW;
        end if;
        SQL;

    public function up(): void
    {
        self::define(self::REASSIGNABLE."\n".self::IMMUTABLE);
    }

    public function down(): void
    {
        self::define(self::IMMUTABLE);
    }

    /**
     * `protect_document()` ze 2027_01_03 se začátkem `$guard`; zbytek beze změny.
     *
     * @param  literal-string  $guard
     */
    private static function define(string $guard): void
    {
        DB::unprepared(<<<SQL
            create or replace function protect_document() returns trigger language plpgsql as \$\$
            declare
                series_year integer;
                series_next integer;
                zone text;
                last_no bigint;
                last_hash text;
            begin
                -- Ani návrat do konceptu: uvolnil by číslo a doklad by šel smazat.
                {$guard}
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                if TG_OP = 'INSERT' and NEW.state <> 'draft' then
                    raise exception 'document_must_start_as_draft' using errcode = '23514';
                end if;
                -- Neúplné vystavení odmítnou CHECKy `documents_issue_check` a `documents_snapshot_check`.
                if NEW.state = 'issued' and num_nulls(NEW.series_id, NEW.number, NEW.issued_at, NEW.seal_no) = 0 then
                    select year, next_no into series_year, series_next from number_series
                        where company_id = NEW.company_id and id = NEW.series_id;
                    select timezone into zone from companies where id = NEW.company_id;
                    -- Bez řady nebo pásma nejde rok ani číslo ověřit: odmítnout, ne přeskočit.
                    if series_year is null or series_next is null or zone is null then
                        raise exception 'document_series_not_found' using errcode = '23503';
                    end if;
                    if series_year <> extract(year from NEW.issued_at at time zone zone)::integer then
                        raise exception 'document_series_year_mismatch' using errcode = '23514';
                    end if;
                    -- Den vystavení je místní den okamžiku vystavení v pásmu firmy, jako rok řady. Chybějící den
                    -- odmítne CHECK `documents_snapshot_check`.
                    if NEW.issue_date <> (NEW.issued_at at time zone zone)::date then
                        raise exception 'document_issue_date_mismatch' using errcode = '23514';
                    end if;
                    if NEW.number >= series_next then
                        raise exception 'document_number_not_taken' using errcode = '23514';
                    end if;
                    if not exists (select 1 from document_lines where company_id = NEW.company_id and document_id = NEW.id) then
                        raise exception 'document_lines_required' using errcode = '23514';
                    end if;
                    select seal_no, seal_hash into last_no, last_hash from documents
                        where company_id = NEW.company_id and seal_no is not null order by seal_no desc limit 1;
                    if NEW.seal_no <> coalesce(last_no, 0) + 1 or NEW.prev_seal_hash is distinct from last_hash then
                        raise exception 'document_seal_out_of_chain' using errcode = '23514';
                    end if;
                end if;
                return NEW;
            end
            \$\$;
            SQL);
    }
};
