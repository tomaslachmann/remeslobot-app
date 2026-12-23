<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolik převzetí tahu skončilo výpadkem modelu (#83): takový pokus se nepočítá do stropů převzetí (`attempts`),
 * které hlídají pády workeru. Jinak by pár zpráv zákazníka během výpadku tah ukončilo zálohou `resume_limit`
 * se šablonou zákazníkovi. `attempts` zůstává celkový počet převzetí, podle něj úklid pozná svůj pokus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->unsignedSmallInteger('outage_attempts')->default(0);
        });
        DB::statement('grant update (outage_attempts) on assistant_turns to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('revoke update (outage_attempts) on assistant_turns from '.Roles::APP);
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->dropColumn('outage_attempts');
        });
    }
};
