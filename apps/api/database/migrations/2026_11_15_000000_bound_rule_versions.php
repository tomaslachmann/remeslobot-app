<?php

use App\Support\Database\RangeColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Platnost verze dohody má konečný začátek stejně jako data kalendáře (#468). Konec smí
     * chybět (verze platí dál, #259), hodnota `infinity` ne: verzi by nešlo nahradit.
     */
    public function up(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_valid_during_check');
        RangeColumn::addBoundedCheck('rule_versions', 'valid_during', openEnd: true);
    }

    public function down(): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_valid_during_check');
        DB::statement('alter table rule_versions add constraint rule_versions_valid_during_check check (not isempty(valid_during) and lower_inc(valid_during) and not upper_inc(valid_during) and not lower_inf(valid_during))');
    }
};
