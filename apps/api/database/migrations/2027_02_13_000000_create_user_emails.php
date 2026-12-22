<?php

use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E-mail účtu z registrace (#210, zakladatel 3. 11. 2026: „Povinný e-mail“), nejvýš jeden na uživatele.
 * Nikdo ho neověřil, proto není v `user_identities` (tam aplikace vkládá jen ověřenou identitu), není
 * unikátní a přihlásit se jím nejde. Není ani v `users`, protože ten řádek vidí kolegové z firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::create('user_emails', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->string('email', 254);
            $table->timestampsTz();
        });
        UserTable::enableRls('user_emails');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_emails');
    }
};
