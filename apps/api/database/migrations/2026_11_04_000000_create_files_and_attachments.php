<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_objects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('storage_key')->unique();
            $table->char('sha256', 64);
            $table->string('mime');
            $table->unsignedBigInteger('size');
            $table->string('status')->default('pending');
            // Verdikt se váže k obsahu; antivirovou kontrolu provede #160.
            $table->string('scan_status', 8)->default('pending');
            $table->uuid('deleted_file_id')->nullable();
            $table->unsignedSmallInteger('recovery_attempts')->default(0);
            $table->timestampTz('recovery_after')->nullable();
            $table->timestampsTz();
            $table->unique(['company_id', 'sha256']);
        });
        DB::statement("alter table file_objects add constraint file_objects_sha256_check check (sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("alter table file_objects add constraint file_objects_status_check check (status in ('pending', 'ready', 'deleting'))");
        DB::statement("alter table file_objects add constraint file_objects_storage_key_check check (storage_key = company_id::text || '/' || substring(sha256, 1, 2) || '/' || substring(sha256, 3, 2) || '/' || sha256)");
        DB::statement("alter table file_objects add constraint file_objects_scan_status_check check (scan_status in ('pending', 'clean', 'infected'))");
        CompanyTable::enableRls('file_objects');

        Schema::create('files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'object_id', 'file_objects');
            $table->string('subject_type');
            $table->uuid('subject_id');
            $table->string('retention_class');
            $table->index(['company_id', 'subject_type', 'subject_id']);
            // Antivirus a oznámení při nálezu doplní #160; před kontrolou nelze obsah číst.
            $table->string('origin', 8);
            $table->boolean('announced')->default(false);
            $table->timestampsTz();
            $table->unique(['company_id', 'object_id', 'subject_type', 'subject_id', 'retention_class', 'origin'], 'files_reference_unique');
        });
        DB::statement("alter table files add constraint files_origin_check check (origin in ('incoming', 'system'))");
        DB::statement(<<<'SQL'
            create or replace function keep_file_identity() returns trigger language plpgsql as $$
            begin
                if (new.retention_class, new.company_id, new.object_id, new.subject_type, new.subject_id, new.origin) is distinct from (old.retention_class, old.company_id, old.object_id, old.subject_type, old.subject_id, old.origin) then
                    raise exception 'Identitu souboru nelze měnit.' using errcode = '23514';
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger keep_file_identity before update on files for each row execute function keep_file_identity()');
        CompanyTable::enableRls('files');

        Schema::create('attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'message_id', 'room_messages', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->unique(['company_id', 'message_id', 'file_id']);
            $table->timestampsTz();
        });
        CompanyTable::enableRls('attachments');

        // Jen identifikátory nedokončených operací; obsah se čte až v kontextu firmy.
        Roles::assertMigratable(DB::connection(), 'file_objects', [Roles::APP]);
        DB::statement(<<<'SQL'
            create or replace function files_recovery_due(due_before timestamptz, max_rows integer)
            returns table (company_id uuid, object_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select o.company_id, o.id from public.file_objects o
                where o.updated_at <= due_before and (o.recovery_after is null or o.recovery_after <= now()) and (
                    o.status in ('pending', 'deleting') or
                    (o.status = 'ready' and exists (select 1 from public.files f where f.company_id = o.company_id and f.object_id = o.id and not f.announced))
                )
                order by o.updated_at, o.id limit least(greatest(max_rows, 1), 500)
            $$
            SQL);
        DB::statement('revoke all on function files_recovery_due(timestamptz, integer) from public');
        DB::statement('grant execute on function files_recovery_due(timestamptz, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists files_recovery_due(timestamptz, integer)');
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('files');
        DB::statement('drop function if exists keep_file_identity()');
        Schema::dropIfExists('file_objects');
    }
};
