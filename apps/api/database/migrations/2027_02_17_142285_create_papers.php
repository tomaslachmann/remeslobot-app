<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dokument a jeho verze (CONTEXT: Dokument, #2285). Dokument patří právě jednomu: zakázce, nebo člověku (jako doklad).
 * Verze je neměnný snímek; smazat jde jen u nezamčeného dokumentu (výmaz člověka, #2297). Zamčený dokument (`locked_at`)
 * se nemění ani nemaže, jen dostane `signed_at` (#2289) a při sloučení lidí se převede na výsledného člověka (řádek
 * `person_merges`, stejná výjimka jako u vystaveného dokladu, #1882).
 *
 * Fotky jsou ID souborů v blocích (`content`), cizí klíč na ně není.
 * TODO(#73): výmaz fotky v dokumentu má skončit doménovým odmítnutím.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('papers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs')->nullable();
            CompanyTable::foreign($table, 'person_id', 'persons')->nullable();
            $table->string('title', 200);
            $table->integer('version')->default(1);
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->timestampTz('discarded_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            alter table papers
                add constraint papers_owner_check check (num_nonnulls(job_id, person_id) = 1),
                add constraint papers_title_check check (btrim(title) <> ''),
                add constraint papers_version_check check (version >= 1),
                add constraint papers_signed_check check (signed_at is null or locked_at is not null),
                add constraint papers_discarded_check check (discarded_at is null or locked_at is null)
            SQL);
        CompanyTable::enableRls('papers');

        Schema::create('paper_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'paper_id', 'papers', index: false);
            $table->integer('number');
            $table->string('title', 200);
            $table->jsonb('content');
            $table->jsonb('parties');
            $table->jsonb('signers');
            $table->char('content_sha256', 64);
            CompanyTable::foreign($table, 'invocation_id', 'action_invocations');
            $table->timestampTz('created_at');
            $table->unique(['company_id', 'paper_id', 'number']);
        });
        DB::statement(<<<'SQL'
            alter table paper_versions
                add constraint paper_versions_number_check check (number >= 1),
                add constraint paper_versions_title_check check (btrim(title) <> ''),
                add constraint paper_versions_content_check check (jsonb_typeof(content) = 'array' and content <> '[]'::jsonb),
                add constraint paper_versions_parties_check check (jsonb_typeof(parties) = 'object'),
                add constraint paper_versions_signers_check check (jsonb_typeof(signers) = 'array' and signers <@ '["company", "customer"]'::jsonb),
                add constraint paper_versions_sha256_check check (content_sha256 ~ '^[0-9a-f]{64}$')
            SQL);
        CompanyTable::enableRls('paper_versions');
        $this->protectPapers();
        $this->protectVersions();
    }

    private function protectPapers(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_paper() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if num_nonnulls(NEW.locked_at, NEW.signed_at, NEW.discarded_at) > 0 then
                        raise exception 'paper_must_start_open' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                if TG_OP = 'DELETE' then
                    if OLD.locked_at is not null then
                        raise exception 'locked_paper_is_immutable' using errcode = '23514';
                    end if;
                    return OLD;
                end if;
                if (NEW.id, NEW.company_id, NEW.job_id) is distinct from (OLD.id, OLD.company_id, OLD.job_id) then
                    raise exception 'paper_identity_is_immutable' using errcode = '23514';
                end if;
                if OLD.locked_at is not null and ((NEW.title, NEW.locked_at) is distinct from (OLD.title, OLD.locked_at)
                    or (OLD.signed_at is not null and NEW.signed_at is distinct from OLD.signed_at)
                    -- Řádek sloučení vzniká před kroky (`MergePersons`).
                    or (NEW.person_id is distinct from OLD.person_id and not exists (
                        select 1 from person_merges where company_id = NEW.company_id
                            and from_person_id = OLD.person_id and into_person_id = NEW.person_id))) then
                    raise exception 'locked_paper_is_immutable' using errcode = '23514';
                end if;
                if OLD.discarded_at is not null and (NEW.title, NEW.discarded_at) is distinct from (OLD.title, OLD.discarded_at) then
                    raise exception 'discarded_paper_is_immutable' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger paper_immutable before insert or update or delete on papers
                for each row execute function protect_paper();
            SQL);
    }

    private function protectVersions(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_paper_version() returns trigger language plpgsql as $$
            declare
                parent papers%rowtype;
            begin
                if TG_OP = 'UPDATE' then
                    raise exception 'paper_version_is_immutable' using errcode = '23514';
                end if;
                -- Sdílí zámek s podpisem a zahozením: souběžná verze po nich neprojde.
                if TG_OP = 'DELETE' then
                    select * into parent from papers where company_id = OLD.company_id and id = OLD.paper_id for no key update;
                else
                    select * into parent from papers where company_id = NEW.company_id and id = NEW.paper_id for no key update;
                end if;
                if parent.locked_at is not null then
                    raise exception 'locked_paper_version_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                if parent.discarded_at is not null then
                    raise exception 'discarded_paper_takes_no_version' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger paper_version_immutable before insert or update or delete on paper_versions
                for each row execute function protect_paper_version();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_versions');
        Schema::dropIfExists('papers');
        DB::statement('drop function if exists protect_paper_version()');
        DB::statement('drop function if exists protect_paper()');
    }
};
