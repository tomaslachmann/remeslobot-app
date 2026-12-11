<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Předávací protokol u zakázky (CONTEXT: Předávací protokol, #279): popis předané práce, výhrady a fotky jako
 * odkazy na soubory firmy. Podpis zákazníka je soubor (`signature_file_id`) a s ním `signed_at`; obojí zapíše
 * až podpis (další díl #279). Podepsaný protokol je neměnný: řádek ani jeho fotky nejde změnit ani smazat
 * (trigger, jako odeslaná verze nabídky). Nepodepsaný jde upravit nebo zahodit (smazat). Na zakázku je nejvýš
 * jeden nepodepsaný protokol, podepsaných může být víc.
 *
 * Fotky drží složený cizí klíč na soubor téže firmy (`restrict`, jako fotka nákladu).
 * TODO(#73): výmaz fotky v protokolu má skončit doménovým odmítnutím, ne chybou cizího klíče.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('handover_protocols', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs');
            $table->integer('version')->default(1);
            $table->text('work');
            $table->text('reservations')->nullable();
            CompanyTable::foreign($table, 'signature_file_id', 'files', index: false)->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            alter table handover_protocols
                add constraint handover_protocols_version_check check (version >= 1),
                add constraint handover_protocols_work_check check (btrim(work) <> '' and char_length(work) <= 5000),
                add constraint handover_protocols_reservations_check check (reservations is null or (btrim(reservations) <> '' and char_length(reservations) <= 5000)),
                add constraint handover_protocols_signature_check check ((signed_at is null) = (signature_file_id is null))
            SQL);
        DB::statement('create unique index handover_protocols_one_unsigned on handover_protocols (company_id, job_id) where signed_at is null');
        CompanyTable::enableRls('handover_protocols');

        Schema::create('handover_protocol_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'protocol_id', 'handover_protocols', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->integer('position');
            $table->unique(['company_id', 'protocol_id', 'position']);
            $table->unique(['company_id', 'protocol_id', 'file_id']);
        });
        DB::statement('alter table handover_protocol_photos add constraint handover_protocol_photos_position_check check (position >= 1)');
        CompanyTable::enableRls('handover_protocol_photos');
        $this->protectSigned();
    }

    /** Podepsaný protokol a jeho fotky se nemění; podpis samotný zapíše jedna změna nepodepsaného řádku. */
    private function protectSigned(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_signed_handover_protocol() returns trigger language plpgsql as $$
            begin
                if TG_OP = 'INSERT' then
                    if NEW.signed_at is not null then
                        raise exception 'handover_protocol_must_start_unsigned' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                if OLD.signed_at is not null then
                    raise exception 'signed_handover_protocol_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                if (NEW.id, NEW.company_id, NEW.job_id) is distinct from (OLD.id, OLD.company_id, OLD.job_id) then
                    raise exception 'handover_protocol_identity_is_immutable' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger handover_protocol_immutable before insert or update or delete on handover_protocols
                for each row execute function protect_signed_handover_protocol();

            create function protect_signed_handover_photo() returns trigger language plpgsql as $$
            declare
                parent_id uuid;
                owner_id uuid;
                signed timestamptz;
            begin
                if TG_OP = 'UPDATE' and (NEW.id, NEW.company_id, NEW.protocol_id)
                    is distinct from (OLD.id, OLD.company_id, OLD.protocol_id) then
                    raise exception 'handover_photo_identity_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    parent_id := OLD.protocol_id;
                    owner_id := OLD.company_id;
                else
                    parent_id := NEW.protocol_id;
                    owner_id := NEW.company_id;
                end if;
                -- Sdílí zámek s podpisem: souběžná změna fotek neprojde po podpisu.
                select signed_at into signed from handover_protocols
                    where company_id = owner_id and id = parent_id for update;
                if found and signed is not null then
                    raise exception 'signed_handover_photos_are_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                return NEW;
            end
            $$;
            create trigger handover_photo_immutable before insert or update or delete on handover_protocol_photos
                for each row execute function protect_signed_handover_photo();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('handover_protocol_photos');
        Schema::dropIfExists('handover_protocols');
        DB::statement('drop function if exists protect_signed_handover_photo()');
        DB::statement('drop function if exists protect_signed_handover_protocol()');
    }
};
