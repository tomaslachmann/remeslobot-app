<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Render PDF podepsaného předávacího protokolu (#1952, vzor `document_renders` z #1452): soubor v modulu Files,
 * jeho otisk a čím vznikl (otisk šablony a verze rendereru). Verze patří sem, ne na protokol (podepsaný je neměnný).
 * Protokol má nejvýš jeden render a jen podepsaný (trigger při vložení); zapsaný řádek nejde změnit ani smazat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('handover_protocol_renders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'protocol_id', 'handover_protocols', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->char('sha256', 64);
            $table->char('template_version', 64);
            $table->string('renderer_version', 200);
            $table->timestampTz('rendered_at');
            $table->unique(['company_id', 'protocol_id']);
        });
        DB::statement("alter table handover_protocol_renders add check (sha256 ~ '^[0-9a-f]{64}$'), add check (template_version ~ '^[0-9a-f]{64}$'), add check (renderer_version <> '')");
        CompanyTable::enableRls('handover_protocol_renders');
        // Úklid testů (rollback nebo TRUNCATE) řádkový trigger nespustí a `db:wipe` tabulku dropne.
        DB::unprepared(<<<'SQL'
            create function protect_handover_protocol_render() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if not exists (select 1 from handover_protocols
                        where company_id = NEW.company_id and id = NEW.protocol_id and signed_at is not null) then
                        raise exception 'handover_protocol_render_needs_signature' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                raise exception 'handover_protocol_render_is_immutable' using errcode = '23514';
            end
            $$;
            create trigger handover_protocol_render_immutable before insert or update or delete on handover_protocol_renders
                for each row execute function protect_handover_protocol_render();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('handover_protocol_renders');
        DB::unprepared('drop function if exists protect_handover_protocol_render()');
    }
};
