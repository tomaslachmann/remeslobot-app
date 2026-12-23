<?php

use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Účet, o jehož smazání uživatel požádal (#323): řádek vznikne žádostí a obnovení ho
 * smaže; po `erase_at` už účet obnovit nejde (CONTEXT: Ochranná lhůta).
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::create('account_deletions', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->timestampTz('requested_at');
            $table->timestampTz('erase_at')->index();
        });
        UserTable::enableRls('account_deletions');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletions');
    }
};
