<?php

use App\Support\Database\RangeColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Stávající části termínů musí mít konečné meze stejně jako ostatní data kalendáře. */
    public function up(): void
    {
        DB::statement('alter table appointment_days drop constraint appointment_days_during_check');
        RangeColumn::addBoundedCheck('appointment_days', 'during');
    }

    public function down(): void
    {
        DB::statement('alter table appointment_days drop constraint appointment_days_during_check');
        DB::statement('alter table appointment_days add constraint appointment_days_during_check check (not isempty(during) and lower_inc(during) and not upper_inc(during) and not lower_inf(during) and not upper_inf(during))');
    }
};
