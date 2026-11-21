<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Důvod zálohy v deníku tahu (#1273): tah, který skončil zálohou (`TurnLoop::fallBack`), si nese její důvod
 * (`FallbackReason`), i když skončil jako hotový a předání nevzniklo (myšlení, šuplík). Bez něj nejde po zkoušce
 * fáze 2 spočítat, kolik tahů narazilo na strop útraty tahu. Prázdný = tah zálohou ve smyčce neskončil; poslední
 * pojistky mimo smyčku (`AssistantTurns::lastResort`, tah ukončený po selhané záloze) ho nepíšou, důvod je jen v `error`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->string('fallback_reason', 32)->nullable();
        });
        DB::statement("alter table assistant_turns add constraint assistant_turns_fallback_reason_check check (fallback_reason is null or fallback_reason ~ '".Named::PATTERN."')");
        // Zapisuje se s koncem tahu; skončený tah dál hlídá trigger `assistant_turns_finished`.
        DB::statement('grant update (fallback_reason) on assistant_turns to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('revoke update (fallback_reason) on assistant_turns from '.Roles::APP);
        DB::statement('alter table assistant_turns drop constraint assistant_turns_fallback_reason_check');
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->dropColumn('fallback_reason');
        });
    }
};
