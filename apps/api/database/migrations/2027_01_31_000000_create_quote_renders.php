<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Render PDF odeslané verze nabídky (#2008, vzor `handover_protocol_renders` z #1952 a `document_renders` z #1452):
 * soubor v modulu Files, jeho otisk a čím vznikl (otisk šablony a verze rendereru). Verze nabídky má nejvýš jeden
 * render a jen odeslaná (trigger při vložení); zapsaný řádek nejde změnit ani smazat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_renders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'revision_id', 'quote_revisions', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->char('sha256', 64);
            $table->char('template_version', 64);
            $table->string('renderer_version', 200);
            $table->timestampTz('rendered_at');
            $table->unique(['company_id', 'revision_id']);
        });
        DB::statement("alter table quote_renders add check (sha256 ~ '^[0-9a-f]{64}$'), add check (template_version ~ '^[0-9a-f]{64}$'), add check (renderer_version <> '')");
        CompanyTable::enableRls('quote_renders');
        // Úklid testů (rollback nebo TRUNCATE) řádkový trigger nespustí a `db:wipe` tabulku dropne.
        DB::unprepared(<<<'SQL'
            create function protect_quote_render() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if not exists (select 1 from quote_revisions
                        where company_id = NEW.company_id and id = NEW.revision_id and sent_at is not null) then
                        raise exception 'quote_render_needs_sent_revision' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                raise exception 'quote_render_is_immutable' using errcode = '23514';
            end
            $$;
            create trigger quote_render_immutable before insert or update or delete on quote_renders
                for each row execute function protect_quote_render();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_renders');
        DB::unprepared('drop function if exists protect_quote_render()');
    }
};
