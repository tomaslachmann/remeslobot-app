<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lidé (CONTEXT: Člověk, Role; datový model §3): člověk je kořen agregátu, role
 * a identifikátory k němu patří.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('persons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('kind', 16);
            // Neznámé číslo založí člověka bez jména; dva lidé se stejným jménem jsou dva záznamy.
            $table->string('display_name')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("alter table persons add constraint persons_kind_check check (kind in ('individual', 'organization'))");
        CompanyTable::enableRls('persons');

        Schema::create('person_roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->string('role', 16);
            $table->timestampsTz();
            $table->unique(['company_id', 'person_id', 'role']);
        });
        DB::statement("alter table person_roles add constraint person_roles_role_check check (role in ('customer', 'shop', 'colleague', 'accountant', 'helper'))");
        CompanyTable::enableRls('person_roles');

        Schema::create('person_identifiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->string('type', 16);
            // Telefon v E.164, e-mail malými písmeny: párování jen přesnou shodou.
            $table->string('value_normalized');
            $table->boolean('verified')->default(false);
            $table->timestampsTz();
            $table->unique(['company_id', 'type', 'value_normalized']);
        });
        DB::statement("alter table person_identifiers add constraint person_identifiers_type_check check (type in ('phone', 'email'))");
        CompanyTable::enableRls('person_identifiers');
    }

    public function down(): void
    {
        Schema::dropIfExists('person_identifiers');
        Schema::dropIfExists('person_roles');
        Schema::dropIfExists('persons');
    }
};
