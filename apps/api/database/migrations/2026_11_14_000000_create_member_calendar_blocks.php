<?php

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
            $table->timestamps();
        });
        DB::statement('alter table busy_times add column during tstzrange not null');
        DB::statement('alter table busy_times add constraint busy_times_during_check check (not isempty(during) and not lower_inf(during) and not upper_inf(during) and lower_inc(during) and not upper_inc(during))');
        DB::statement("alter table busy_times add constraint busy_times_source_check check (source in ('external_calendar', 'said'))");
        CompanyTable::enableRls('busy_times');

        Schema::create('absences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'membership_id', 'memberships');
            $table->date('return_date');
            $table->string('state');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        DB::statement('alter table absences add column during daterange not null');
        DB::statement('alter table absences add constraint absences_during_check check (not isempty(during) and not lower_inf(during) and not upper_inf(during) and lower_inc(during) and not upper_inc(during) and upper(during) = return_date)');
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
