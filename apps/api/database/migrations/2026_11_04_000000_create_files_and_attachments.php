<?php

use App\Support\Tenancy\CompanyTable;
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
            $table->string('status')->default('pending');
            $table->uuid('deleted_file_id')->nullable();
            $table->timestampsTz();
            $table->unique(['company_id', 'sha256']);
        });
        DB::statement("alter table file_objects add constraint file_objects_sha256_check check (sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("alter table file_objects add constraint file_objects_status_check check (status in ('pending', 'ready', 'deleting'))");
        CompanyTable::enableRls('file_objects');

        Schema::create('files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'object_id', 'file_objects');
            $table->string('subject_type');
            $table->uuid('subject_id');
            $table->string('retention_class');
            // TODO #146: schvalování příchozích souborů vyžaduje samostatný ticket ke karanténě.
            $table->boolean('quarantined')->default(true);
            $table->timestampsTz();
            $table->unique(['company_id', 'object_id', 'subject_type', 'subject_id', 'retention_class', 'quarantined'], 'files_reference_unique');
        });
        DB::statement(<<<'SQL'
            create or replace function keep_file_retention_class() returns trigger language plpgsql as $$
            begin
                if new.retention_class is distinct from old.retention_class then
                    raise exception 'Retenční třídu souboru nelze měnit.' using errcode = '23514';
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger keep_file_retention_class before update on files for each row execute function keep_file_retention_class()');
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
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('files');
        DB::statement('drop function if exists keep_file_retention_class()');
        Schema::dropIfExists('file_objects');
    }
};
