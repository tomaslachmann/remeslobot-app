<?php

use App\Domain\Documents\VatModes\VatModes;
use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agregát nabídky: koncept je měnitelný, odeslaná verze a její položky nikdy (ADR 0006). Výčty v CHECKech jsou
 * literály jako u ceníku; jejich soulad s kódem (`Quote::STATES`, `QuoteLine::ORIGINS`, `Unit`) hlídá test.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs');
            $table->string('state', 16)->default('draft');
            $table->integer('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("alter table quotes add constraint quotes_state_check check (state in ('draft', 'sent', 'accepted', 'declined', 'expired')), add check (version >= 1)");
        CompanyTable::enableRls('quotes');

        Schema::create('quote_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'quote_id', 'quotes', index: false);
            $table->integer('revision_no');
            $table->string('price_basis', 32);
            $table->char('currency', 3);
            $table->date('taxable_date');
            $table->date('valid_until')->nullable();
            $table->string('payment_method', 16);
            $table->jsonb('totals');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->unique(['company_id', 'quote_id', 'revision_no']);
        });
        $name = Named::PATTERN;
        DB::statement("alter table quote_revisions add check (revision_no >= 1), add check (currency = 'CZK'), add check (price_basis ~ '{$name}'), add check (payment_method in ('cash', 'cashless')), add check (jsonb_typeof(totals) = 'object')");
        // Registry základů ceny a režimů DPH ověřuje DocumentTotals; CHECK neopisuje varianty, jen tvar jména.
        // Nejvýš jeden koncept na nabídku: úprava odeslané verze založí další, dokud se neodešle.
        DB::statement('create unique index quote_revisions_one_draft on quote_revisions (company_id, quote_id) where sent_at is null');
        CompanyTable::enableRls('quote_revisions');

        Schema::create('quote_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'revision_id', 'quote_revisions', index: false);
            $table->integer('position');
            $table->string('name', 500);
            $table->decimal('quantity', 12, 3);
            $table->string('unit', 16);
            $table->bigInteger('unit_price');
            $table->char('currency', 3);
            $table->string('vat_code', 32)->nullable();
            $table->string('vat_mode', 32);
            $table->integer('vat_rate_bp');
            $table->string('origin', 16);
            $table->unique(['company_id', 'revision_id', 'position']);
        });
        $vatMode = VatModes::NAME_PATTERN;
        DB::statement("alter table quote_lines add check (position >= 1), add constraint quote_lines_name_check check (btrim(name) <> '' and char_length(name) <= 500), add check (currency = 'CZK'), add check (vat_rate_bp >= 0 and vat_rate_bp <= 10000), add check (vat_mode ~ '{$vatMode}'), add check (vat_code ~ '{$name}')");
        // Záporná cena patří dobropisu a slevě; horní mez je jako u ceníku, aby částka prošla JSON a klientem.
        DB::statement('alter table quote_lines add constraint quote_lines_unit_price_check check (unit_price between -9007199254740991 and 9007199254740991)');
        DB::statement("alter table quote_lines add constraint quote_lines_origin_check check (origin in ('price_list', 'measurement', 'said'))");
        DB::statement("alter table quote_lines add constraint quote_lines_unit_check check (unit in ('metre', 'square_metre', 'cubic_metre', 'piece', 'package', 'hour', 'day', 'kilogram', 'tonne', 'litre', 'lump_sum', 'kilometre', 'set', 'roll'))");
        CompanyTable::enableRls('quote_lines');
        $this->protectRevisions();
        $this->protectLines();
    }

    private function protectRevisions(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_quote_revision() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if NEW.sent_at is not null then
                        raise exception 'quote_revision_must_start_as_draft' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                if OLD.sent_at is not null then
                    raise exception 'sent_quote_revision_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                if (NEW.id, NEW.company_id, NEW.quote_id, NEW.revision_no)
                    is distinct from (OLD.id, OLD.company_id, OLD.quote_id, OLD.revision_no) then
                    raise exception 'quote_revision_identity_is_immutable' using errcode = '23514';
                end if;
                if NEW.sent_at is not null and not exists (
                    select 1 from quote_lines where company_id = NEW.company_id and revision_id = NEW.id
                ) then
                    raise exception 'quote_lines_required' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger quote_revision_immutable before insert or update or delete on quote_revisions
                for each row execute function protect_quote_revision();
            SQL);
    }

    private function protectLines(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_quote_line() returns trigger language plpgsql as $$
            declare
                parent_id uuid;
                owner_id uuid;
                sent timestamptz;
            begin
                if TG_OP = 'UPDATE' and (NEW.id, NEW.company_id, NEW.revision_id)
                    is distinct from (OLD.id, OLD.company_id, OLD.revision_id) then
                    raise exception 'quote_line_identity_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    parent_id := OLD.revision_id;
                    owner_id := OLD.company_id;
                else
                    parent_id := NEW.revision_id;
                    owner_id := NEW.company_id;
                end if;
                -- Sdílí zámek s odesláním: souběžný zápis položky nemůže projít po zafixování.
                select sent_at into sent from quote_revisions
                    where company_id = owner_id and id = parent_id for update;
                if not found then
                    raise exception 'quote_revision_not_found' using errcode = '23503';
                end if;
                if sent is not null then
                    raise exception 'sent_quote_lines_are_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                return NEW;
            end
            $$;
            create trigger quote_line_immutable before insert or update or delete on quote_lines
                for each row execute function protect_quote_line();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_lines');
        Schema::dropIfExists('quote_revisions');
        Schema::dropIfExists('quotes');
        DB::statement('drop function if exists protect_quote_line()');
        DB::statement('drop function if exists protect_quote_revision()');
    }
};
