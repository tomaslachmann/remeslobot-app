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
        Schema::create('contact_syncs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('access', 8);
            $table->integer('version');
            $table->timestampTz('synced_at');
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement("alter table contact_syncs add check (access in ('all', 'limited', 'none')), add check (version > 0)");
        CompanyTable::enableRls('contact_syncs');
        CompanyTable::ownedByUser('contact_syncs');
        Schema::create('contact_hashes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->char('hmac', 64);
            $table->timestampTz('synced_at');
            $table->unique(['company_id', 'user_id', 'hmac']);
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('contact_syncs')->restrictOnDelete();
        });
        DB::statement("alter table contact_hashes add check (hmac ~ '^[a-f0-9]{64}$')");
        CompanyTable::enableRls('contact_hashes');
        CompanyTable::ownedByUser('contact_hashes');
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_hashes');
        Schema::dropIfExists('contact_syncs');
    }
};
