<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Co karanténa vzala z příchozí zprávy mailu, SMS a sdílení (#105): `{status, intent, dates, amounts,
 * addresses, request_summary, injection_suspected}`, u nepřečtené jen `{status: failed}`. Zpráva
 * kanálu bez karantény (výloha, telefon) a zpráva odchozí ho nemají. Osobní údaj jako `body`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->jsonb('quarantine')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('quarantine');
        });
    }
};
