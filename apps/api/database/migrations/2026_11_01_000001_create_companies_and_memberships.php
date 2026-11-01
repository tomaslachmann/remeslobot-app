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
        Schema::create('companies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('ico', 8)->nullable();
            $table->boolean('vat_payer')->default(false);
            $table->string('timezone')->default('Europe/Prague');
            $table->string('trade')->nullable();
            $table->string('assistant_name')->default('Bára');
            $table->string('assistant_voice')->nullable();
            $table->string('mode')->default('trial');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        DB::statement("alter table companies add constraint companies_mode_check check (mode in ('trial', 'active', 'reduced'))");
        CompanyTable::enableRls('companies', 'id');

        Schema::create('memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role');
            $table->timestamps();
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement("alter table memberships add constraint memberships_role_check check (role in ('owner', 'member'))");
        CompanyTable::enableRls('memberships');
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('companies');
    }
};
