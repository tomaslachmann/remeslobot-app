<?php

use App\Domain\Documents\VatModes\VatModes;
use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doklad, jeho položky a číselné řady (ADR 0003 a 0039, #48 část A). Číslo dostane doklad až při vystavení
 * z řady `(firma, typ, rok)` pod `FOR UPDATE`; koncept číslo nemá, takže jeho smazání v řadě díru nenechá.
 * Typ dokladu je modul v registru `DocumentTypes`: CHECK hlídá jen tvar jména, registr ověřuje zápis.
 * Snapshot dodavatele, odběratele a součtů přidá vystavení (část B), pečeť a trigger neměnnosti část C.
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = Named::PATTERN;
        $this->createNumberSeries($name);
        $this->createDocuments($name);
        $this->createLines($name);
    }

    private function createNumberSeries(string $name): void
    {
        Schema::create('number_series', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('doc_type', 32);
            $table->integer('year');
            $table->integer('next_no')->default(1);
            $table->timestampsTz();
            $table->unique(['company_id', 'doc_type', 'year']);
            // Cíl složeného klíče dokladu: číslo z řady jiného typu databáze odmítne.
            $table->unique(['company_id', 'id', 'doc_type']);
        });
        DB::statement("alter table number_series add check (doc_type ~ '{$name}'), add check (year between 2000 and 9999), add check (next_no >= 1)");
        CompanyTable::enableRls('number_series');
        // Řada začíná jedničkou a jde jen dopředu po jedné: přeskočené ani vrácené číslo nevznikne ani mimo
        // cestu vystavení. Jiný začátek (firma přechází z jiného systému) by zavedla vlastní akce
        // s rozhodnutím zakladatele a trigger by se jí přizpůsobil; dnes žádná není.
        DB::unprepared(<<<'SQL'
            create function protect_number_series() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if NEW.next_no <> 1 then
                        raise exception 'number_series_must_start_at_one' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                if TG_OP = 'DELETE' then
                    raise exception 'number_series_cannot_be_deleted' using errcode = '23514';
                end if;
                if (NEW.id, NEW.company_id, NEW.doc_type, NEW.year) is distinct from (OLD.id, OLD.company_id, OLD.doc_type, OLD.year) then
                    raise exception 'number_series_identity_is_immutable' using errcode = '23514';
                end if;
                if NEW.next_no <> OLD.next_no + 1 then
                    raise exception 'number_series_moves_by_one' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger number_series_forward before insert or update or delete on number_series
                for each row execute function protect_number_series();
            SQL);
    }

    private function createDocuments(string $name): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs');
            $table->string('doc_type', 32);
            $table->string('state', 16)->default('draft');
            $table->integer('version')->default(1);
            $table->uuid('series_id')->nullable();
            $table->integer('number')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['company_id', 'series_id', 'doc_type'])->references(['company_id', 'id', 'doc_type'])->on('number_series')->restrictOnDelete();
            // Jedno číslo v řadě nejvýš jednou; index slouží i cizímu klíči na řadu.
            $table->unique(['company_id', 'series_id', 'number']);
        });
        // Odkaz na opravovaný doklad téže firmy (dobropis → faktura) až po unikátu `(company_id, id)`.
        Schema::table('documents', function (Blueprint $table) {
            CompanyTable::foreign($table, 'original_document_id', 'documents')->nullable();
        });
        DB::statement("alter table documents add constraint documents_state_check check (state in ('draft', 'issued')), add check (version >= 1), add check (doc_type ~ '{$name}'), add check (number >= 1), add check (original_document_id <> id)");
        // Číslo, řada a okamžik vystavení vznikají spolu s vystavením: koncept nemá ani jedno.
        DB::statement("alter table documents add constraint documents_issue_check check ((state = 'draft') = (series_id is null) and (series_id is null) = (number is null) and (number is null) = (issued_at is null))");
        CompanyTable::enableRls('documents');
    }

    private function createLines(string $name): void
    {
        Schema::create('document_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'document_id', 'documents', index: false);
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
            CompanyTable::foreign($table, 'price_list_item_id', 'price_list_items')->nullable();
            $table->unique(['company_id', 'document_id', 'position']);
        });
        $vatMode = VatModes::NAME_PATTERN;
        DB::statement("alter table document_lines add check (position >= 1), add constraint document_lines_name_check check (btrim(name) <> '' and char_length(name) <= 500), add check (currency = 'CZK'), add check (vat_rate_bp >= 0 and vat_rate_bp <= 10000), add check (vat_mode ~ '{$vatMode}'), add check (vat_code ~ '{$name}')");
        // Meze ceny jako u položky nabídky: záporná patří dobropisu a slevě, horní projde JSON a klientem.
        DB::statement('alter table document_lines add constraint document_lines_unit_price_check check (unit_price between -9007199254740991 and 9007199254740991)');
        DB::statement("alter table document_lines add constraint document_lines_origin_check check (origin in ('price_list', 'measurement', 'said')), add constraint document_lines_price_list_item_check check (price_list_item_id is null or origin = 'price_list')");
        DB::statement("alter table document_lines add constraint document_lines_unit_check check (unit in ('metre', 'square_metre', 'cubic_metre', 'piece', 'package', 'hour', 'day', 'kilogram', 'tonne', 'litre', 'lump_sum', 'kilometre', 'set', 'roll'))");
        CompanyTable::enableRls('document_lines');
    }

    public function down(): void
    {
        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('number_series');
        DB::statement('drop function if exists protect_number_series()');
    }
};
