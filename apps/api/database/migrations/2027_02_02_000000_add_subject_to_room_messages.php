<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Předmět, se kterým odchozí zpráva odešla e-mailem (#2006): vznikne při prvním odeslání a další pokus ho použije znovu;
 * odpověď v téže místnosti z něj vezme „Re: …“. Jiné kanály a příchozí zprávy ho nemají. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->string('subject', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn('subject');
        });
    }
};
