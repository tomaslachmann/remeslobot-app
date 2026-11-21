<?php

use App\Domain\Contacts\ContactKeys;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_privacy', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->char('hmac', 64);
            $table->unique(['company_id', 'user_id', 'hmac']);
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('contact_syncs')->restrictOnDelete();
        });
        DB::statement("alter table contact_privacy add check (hmac ~ '".ContactKeys::HASH."')");
        CompanyTable::enableRls('contact_privacy');
        CompanyTable::ownedByUser('contact_privacy');
        Schema::create('contact_questions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->boolean('use_for_work')->nullable();
            $table->unique(['company_id', 'user_id', 'person_id']);
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('contact_syncs')->restrictOnDelete();
        });
        CompanyTable::enableRls('contact_questions');
        CompanyTable::ownedByUser('contact_questions');
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_questions');
        Schema::dropIfExists('contact_privacy');
    }
};
