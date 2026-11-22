<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vystavení dokladu (ADR 0003 a 0039, #48 část B): snapshot dodavatele, odběratele a součtů, pečeť zřetězená
 * s předchozím dokladem firmy a pojistky databáze. Vystavený doklad ani jeho položky už nejde změnit ani smazat
 * a nejde ho vrátit do konceptu; za každým posunem číselné řady je doklad a rok řady je rok dne vystavení
 * v časovém pásmu firmy. Položka s řečenou cenou smí nést položku ceníku, kterou při diktátu spároval model (#1224).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = Named::PATTERN;
        Schema::table('documents', function (Blueprint $table) {
            $table->date('taxable_date')->nullable();
            $table->string('price_basis', 32)->nullable();
            $table->jsonb('supplier_snapshot')->nullable();
            $table->jsonb('buyer_snapshot')->nullable();
            $table->jsonb('totals')->nullable();
            // Pořadí dokladu v řetězu pečetí firmy: chybějící doklad je díra v pořadí.
            $table->bigInteger('seal_no')->nullable();
            $table->char('seal_hash', 64)->nullable();
            $table->char('prev_seal_hash', 64)->nullable();
            $table->unique(['company_id', 'seal_no']);
            $table->unique(['company_id', 'seal_hash']);
            $table->foreign(['company_id', 'prev_seal_hash'])->references(['company_id', 'seal_hash'])->on('documents')->restrictOnDelete();
        });
        // Snapshot a pečeť vznikají spolu s vystavením: koncept nemá nic, vystavený doklad všechno. Jen první
        // doklad řetězu nemá předchozí pečeť.
        DB::statement(<<<SQL
            alter table documents
                add constraint documents_snapshot_check check (
                    num_nulls(taxable_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash)
                        = case when state = 'draft' then 7 else 0 end
                    and (prev_seal_hash is null) = (seal_no is null or seal_no = 1)
                ),
                add constraint documents_seal_check check (seal_no >= 1 and seal_hash ~ '^[0-9a-f]{64}$' and prev_seal_hash ~ '^[0-9a-f]{64}$'),
                add constraint documents_snapshot_shape_check check (
                    price_basis ~ '{$name}' and jsonb_typeof(supplier_snapshot) = 'object'
                    and jsonb_typeof(buyer_snapshot) = 'object' and jsonb_typeof(totals) = 'object'
                )
            SQL);
        DB::statement('alter table document_lines drop constraint document_lines_price_list_item_check');
        DB::statement("alter table document_lines add constraint document_lines_price_list_item_check check (price_list_item_id is null or origin in ('price_list', 'said'))");
        $this->protectDocuments();
        $this->protectLines();
        $this->bindSeriesToDocuments();
    }

    private function protectDocuments(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_document() returns trigger language plpgsql as $$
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
            create trigger document_immutable before insert or update or delete on documents
                for each row execute function protect_document();
            SQL);
    }

    private function protectLines(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_document_line() returns trigger language plpgsql as $$
            declare
                parent_id uuid;
                owner_id uuid;
                parent_state text;
            begin
                if TG_OP = 'UPDATE' and (NEW.id, NEW.company_id, NEW.document_id)
                    is distinct from (OLD.id, OLD.company_id, OLD.document_id) then
                    raise exception 'document_line_identity_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    parent_id := OLD.document_id;
                    owner_id := OLD.company_id;
                else
                    parent_id := NEW.document_id;
                    owner_id := NEW.company_id;
                end if;
                -- Sdílí zámek s vystavením: souběžný zápis položky nemůže projít po zapečetění.
                select state into parent_state from documents
                    where company_id = owner_id and id = parent_id for no key update;
                if not found then
                    raise exception 'document_not_found' using errcode = '23503';
                end if;
                if parent_state = 'issued' then
                    raise exception 'issued_document_lines_are_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                return NEW;
            end
            $$;
            create trigger document_line_immutable before insert or update or delete on document_lines
                for each row execute function protect_document_line();
            SQL);
    }

    /**
     * Za každým posunem řady je při commitu doklad s číslem, které posun vydal. Trigger „+1“ z části A nehlídá
     * akci, která číslo vezme a doklad nezapíše, ani dva posuny v jedné transakci s jedním dokladem.
     *
     * Odložená kontrola běží až při commitu, kdy už kontext firmy neplatí a RLS by doklad schovala. Funkce proto
     * běží s právy vlastníka (obchází RLS); čte jen existenci dokladu ve firmě a řadě řádku, který se právě změnil.
     */
    private function bindSeriesToDocuments(): void
    {
        DB::unprepared(<<<'SQL'
            create function number_series_has_document() returns trigger
            language plpgsql security definer set search_path = pg_catalog, pg_temp as $$
            begin
                if not exists (
                    select 1 from public.documents
                        where company_id = NEW.company_id and series_id = NEW.id and number = NEW.next_no - 1
                ) then
                    raise exception 'number_series_moved_without_document' using errcode = '23514';
                end if;
                return null;
            end
            $$;
            create constraint trigger number_series_documented after update on number_series
                deferrable initially deferred for each row execute function number_series_has_document();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists number_series_documented on number_series;
            drop function if exists number_series_has_document();
            drop trigger if exists document_line_immutable on document_lines;
            drop function if exists protect_document_line();
            drop trigger if exists document_immutable on documents;
            drop function if exists protect_document();
            alter table document_lines drop constraint document_lines_price_list_item_check;
            alter table document_lines add constraint document_lines_price_list_item_check check (price_list_item_id is null or origin = 'price_list');
            alter table documents drop constraint documents_snapshot_check, drop constraint documents_seal_check, drop constraint documents_snapshot_shape_check;
            SQL);
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'prev_seal_hash']);
            $table->dropUnique(['company_id', 'seal_hash']);
            $table->dropUnique(['company_id', 'seal_no']);
            $table->dropColumn(['taxable_date', 'price_basis', 'supplier_snapshot', 'buyer_snapshot', 'totals', 'seal_no', 'seal_hash', 'prev_seal_hash']);
        });
    }
};
