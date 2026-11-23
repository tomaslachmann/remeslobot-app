<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fakturační název člověka (#48, krok 4): obchodní firma, na kterou si zákazník nechá fakturovat, když se liší od
 * jeho jména. Text bez délky jako jméno firmy, aby převzetí z registru neskončilo chybou. Prázdný název je `null`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->text('billing_name')->nullable());
        DB::statement("alter table persons add constraint persons_billing_name_check check (btrim(billing_name) <> '')");
    }

    public function down(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('billing_name'));
    }
};
