<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Den vystavení ve snímku (#48, review #1394): místní den okamžiku vystavení v časovém pásmu firmy, zapečetěný
 * s ostatním snímkem. Doklad ho pak nepočítá z živého pásma firmy, takže pozdější změna pásma den vystavení
 * na dokladu, v PDF ani v ISDOC nezmění.
 *
 * CHECK snímku vyžaduje den vystavení u každého vystaveného dokladu a ověří i existující řádky. Trigger
 * `protect_document` porovná den s okamžikem vystavení v pásmu firmy stejně jako rok řady.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->date('issue_date')->nullable();
        });
        self::snapshotCheck('taxable_date, issue_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash', 8);
        DB::unprepared(<<<'SQL'
            create or replace function protect_document() returns trigger language plpgsql as $$
            declare
                series_year integer;
                series_next integer;
                zone text;
                last_no bigint;
                last_hash text;
            begin
                -- Ani návrat do konceptu: uvolnil by číslo a doklad by šel smazat.
                if TG_OP <> 'INSERT' and OLD.state = 'issued' then
                    raise exception 'issued_document_is_immutable' using errcode = '23514';
                end if;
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
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function protect_document() returns trigger language plpgsql as $$
            declare
                series_year integer;
                series_next integer;
                zone text;
                last_no bigint;
                last_hash text;
            begin
                -- Ani návrat do konceptu: uvolnil by číslo a doklad by šel smazat.
                if TG_OP <> 'INSERT' and OLD.state = 'issued' then
                    raise exception 'issued_document_is_immutable' using errcode = '23514';
                end if;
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
            $$;
            SQL);
        self::snapshotCheck('taxable_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash', 7);
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('issue_date');
        });
    }

    /** CHECK snímku: koncept nemá žádný ze sloupců snímku `$columns`, vystavený doklad všechny. */
    private static function snapshotCheck(string $columns, int $count): void
    {
        DB::statement('alter table documents drop constraint documents_snapshot_check');
        DB::statement(<<<SQL
            alter table documents add constraint documents_snapshot_check check (
                num_nulls({$columns}) = case when state = 'draft' then {$count} else 0 end
                and (prev_seal_hash is null) = (seal_no is null or seal_no = 1)
            )
            SQL);
    }
};
