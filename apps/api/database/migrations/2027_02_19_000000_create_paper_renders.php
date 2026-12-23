<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vykreslení verze dokumentu do souboru (#2286, vzor `quote_renders` z #2008): soubor v modulu Files, jeho otisk a čím
 * vznikl. Verze má v každém formátu nejvýš jedno vykreslení; `format` je dnes jen `pdf`, Word a Excel přidá #2287.
 *
 * Zapsaný řádek nejde změnit. Smazat jde jen u nezamčeného dokumentu, stejně jako jeho verze: s verzí zmizí sám
 * (`on delete cascade`), takže výmaz člověka maže verze bez ohledu na vykreslení a soubor pak nic nedrží.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_renders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('version_id');
            $table->foreign(['company_id', 'version_id'])->references(['company_id', 'id'])->on('paper_versions')->cascadeOnDelete();
            $table->string('format', 20);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->char('sha256', 64);
            $table->char('template_version', 64);
            $table->string('renderer_version', 200);
            $table->timestampTz('rendered_at');
            $table->unique(['company_id', 'version_id', 'format']);
        });
        DB::statement(<<<'SQL'
            alter table paper_renders
                add constraint paper_renders_format_check check (format in ('pdf')),
                add constraint paper_renders_sha256_check check (sha256 ~ '^[0-9a-f]{64}$'),
                add constraint paper_renders_template_check check (template_version ~ '^[0-9a-f]{64}$'),
                add constraint paper_renders_renderer_check check (renderer_version <> '')
            SQL);
        CompanyTable::enableRls('paper_renders');
        DB::unprepared(<<<'SQL'
            create function protect_paper_render() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'UPDATE' then
                    raise exception 'paper_render_is_immutable' using errcode = '23514';
                end if;
                -- Při smazání s verzí už verze není; zamčenou verzi smazat nedovolí její vlastní trigger.
                if exists (select 1 from paper_versions v join papers p on p.company_id = v.company_id and p.id = v.paper_id
                    where v.company_id = OLD.company_id and v.id = OLD.version_id and p.locked_at is not null) then
                    raise exception 'locked_paper_render_is_immutable' using errcode = '23514';
                end if;
                return OLD;
            end
            $$;
            SQL);
        // Výmaz účtu (`erase_account`, #1627) smaže i podepsané dokumenty, retenční roli proto trigger pustí.
        DB::unprepared("create trigger paper_render_immutable before update or delete on paper_renders
            for each row when (session_user <> '".Roles::RETENTION."') execute function protect_paper_render()");
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_renders');
        DB::unprepared('drop function if exists protect_paper_render()');
    }
};
