<?php

use App\Support\Database\RangeColumn;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Základ pro zdroje obsazených časů a nepřítomností (#311–314), oba patří členství téže firmy.
     * TODO(#73): při výmazu účtu zachovat členství a jeho firemní data; memberships.user_id má
     * dnes RESTRICT a termíny stále odkazují na (company_id, user_id). Vyřešit obě vazby společně.
     */
    public function up(): void
    {
        Schema::create('busy_times', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'membership_id', 'memberships');
            $table->string('source');
            $table->text('external_ref')->nullable();
            $table->timestampsTz();
        });
        RangeColumn::bounded('busy_times', 'during', 'tstzrange');
        DB::statement("alter table busy_times add constraint busy_times_source_check check (source in ('external_calendar', 'said'))");
        CompanyTable::enableRls('busy_times');

        Schema::create('absences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'membership_id', 'memberships');
            $table->string('state');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        RangeColumn::bounded('absences', 'during', 'daterange');
        DB::statement('alter table absences add column return_date date generated always as (upper(during)) stored');
        DB::statement('alter table absences add constraint absences_version_check check (version > 0)');
        DB::statement("alter table absences add constraint absences_state_check check (state in ('active', 'ended'))");
        CompanyTable::enableRls('absences');
    }

    public function down(): void
    {
        Schema::dropIfExists('absences');
        Schema::dropIfExists('busy_times');
    }
};
