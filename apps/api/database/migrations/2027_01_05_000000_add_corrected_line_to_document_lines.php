<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Položka dobropisu odkazuje na položku faktury, kterou opravuje (#54, rozhodnutí orchestrátora 23. 11. 2026):
 * strop opravy se hlídá po položkách napříč všemi dobropisy faktury a dobropis se počítá jako rozdíl faktury před
 * opravou a po ní. Odkaz je v téže firmě (složený cizí klíč) a jde do pečeti s položkou.
 *
 * Trigger hlídá, že odkaz míří na položku dokladu, který doklad položky opravuje (review #1411, L3). Položka
 * dokladu, který nic neopravuje (faktury), odkaz mít nesmí. Položky vystaveného dokladu ani jejich doklad se už
 * nemění (`document_line_immutable`), takže stačí kontrola při zápisu odkazu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_lines', function (Blueprint $table) {
            CompanyTable::foreign($table, 'corrected_line_id', 'document_lines')->nullable();
        });
        DB::unprepared(<<<'SQL'
            create function check_corrected_line() returns trigger language plpgsql as $$
            begin
                if NEW.corrected_line_id is not null and not exists (
                    select 1 from document_lines corrected
                        join documents corrective on corrective.company_id = NEW.company_id and corrective.id = NEW.document_id
                        where corrected.company_id = NEW.company_id and corrected.id = NEW.corrected_line_id
                            and corrected.document_id = corrective.original_document_id
                ) then
                    raise exception 'corrected_line_not_on_original_document' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger document_line_corrects_original before insert or update of corrected_line_id on document_lines
                for each row execute function check_corrected_line();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists document_line_corrects_original on document_lines; drop function if exists check_corrected_line();');
        Schema::table('document_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'corrected_line_id']);
            $table->dropIndex(['company_id', 'corrected_line_id']);
            $table->dropColumn('corrected_line_id');
        });
    }
};
