<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kapitola zakázky u zprávy v místnosti (datový model §5): `room_messages.job_id` říká,
 * o které zakázce zpráva mluví, a je to složený cizí klíč na `jobs`. Místnost samotná
 * zůstává unikátní na člověka; víc zakázek téhož člověka ji sdílí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            CompanyTable::foreign($table, 'job_id', 'jobs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'job_id']);
            $table->dropIndex(['company_id', 'job_id']);
            $table->dropColumn('job_id');
        });
    }
};
