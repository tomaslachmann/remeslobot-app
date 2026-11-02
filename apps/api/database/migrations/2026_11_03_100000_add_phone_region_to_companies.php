<?php

use App\Domain\Company\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->string('phone_region', 2)->default(Company::DEFAULT_PHONE_REGION));
        // Databáze hlídá tvar; podporované regiony ověřuje akce.
        DB::statement("alter table companies add constraint companies_phone_region_check check (phone_region ~ '^[A-Z]{2}$')");
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('phone_region'));
    }
};
