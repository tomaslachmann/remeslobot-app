<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Původ údaje o zápisu v rejstříku (#1473): text napsaný řemeslníkem (`manual`) potvrzení z registru nepřepíše.
     * Původ bez údaje není; délku údaje hlídá i databáze.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('registry_entry_source')->nullable();
        });
        DB::statement("alter table companies add constraint companies_registry_entry_source_check check (registry_entry_source in ('register', 'manual'))");
        DB::statement('alter table companies add constraint companies_registry_entry_sourced_check check (registry_entry_source is null or registry_entry is not null)');
        DB::statement('alter table companies add constraint companies_registry_entry_length_check check (char_length(registry_entry) <= 200)');
    }

    public function down(): void
    {
        DB::statement('alter table companies drop constraint companies_registry_entry_length_check');
        DB::statement('alter table companies drop constraint companies_registry_entry_sourced_check');
        DB::statement('alter table companies drop constraint companies_registry_entry_source_check');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('registry_entry_source');
        });
    }
};
