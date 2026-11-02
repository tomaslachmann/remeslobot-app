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
        Schema::create('calendar_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->unique('company_id');
            $table->jsonb('working_hours');
            $table->integer('survey_minutes');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        DB::statement('alter table calendar_settings add constraint calendar_settings_survey_minutes_check check (survey_minutes > 0)');
        CompanyTable::enableRls('calendar_settings');
        Schema::create('calendar_member_working_hours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'membership_id', 'memberships');
            $table->unique(['company_id', 'membership_id']);
            $table->jsonb('working_hours')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        CompanyTable::enableRls('calendar_member_working_hours');
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_member_working_hours');
        Schema::dropIfExists('calendar_settings');
    }
};
