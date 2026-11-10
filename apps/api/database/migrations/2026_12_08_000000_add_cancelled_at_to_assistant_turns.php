<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tah, jehož vstup řemeslník zrušil (#924): model se po něm nevolá a odpověď se neuloží.
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->timestampTz('cancelled_at', 6)->nullable();
        });
        // Zapisuje se jen na běžící tah. Skončený tah dál hlídá trigger `assistant_turns_finished`:
        // výjimku má jen `reopened_at`, takže `cancelled_at` na něm změnit nejde.
        DB::statement('grant update (cancelled_at) on assistant_turns to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('revoke update (cancelled_at) on assistant_turns from '.Roles::APP);
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->dropColumn('cancelled_at');
        });
    }
};
