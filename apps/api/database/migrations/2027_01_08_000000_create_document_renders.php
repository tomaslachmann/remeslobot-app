<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Render PDF vystaveného dokladu (#1452, dodatek ADR 0039): soubor v modulu Files, jeho otisk a čím vznikl
 * (otisk šablony a verze Typstu). Verze patří sem, ne na doklad. Doklad má nejvýš jeden render; zapsaný řádek
 * nejde změnit ani smazat (trigger `document_render_immutable`), stejně jako vystavený doklad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_renders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'document_id', 'documents', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->char('sha256', 64);
            $table->char('template_version', 64);
            $table->string('renderer_version', 200);
            $table->timestampTz('rendered_at');
            $table->unique(['company_id', 'document_id']);
        });
        DB::statement("alter table document_renders add check (sha256 ~ '^[0-9a-f]{64}$'), add check (template_version ~ '^[0-9a-f]{64}$'), add check (renderer_version <> '')");
        CompanyTable::enableRls('document_renders');
        // Úklid testů (rollback nebo TRUNCATE) řádkový trigger nespustí a `db:wipe` tabulku dropne.
        DB::unprepared(<<<'SQL'
            create function protect_document_render() returns trigger language plpgsql as $$
            begin
                raise exception 'document_render_is_immutable' using errcode = '23514';
            end
            $$;
            create trigger document_render_immutable before update or delete on document_renders
                for each row execute function protect_document_render();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_renders');
        DB::unprepared('drop function if exists protect_document_render()');
    }
};
