<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zpráva kontaktní osoby, která by mohla patřit k zakázkám víc zákazníků (#137): čeká v její místnosti, až řemeslník řekne,
 * které zakázky se týká. Dřívější zprávy na nic nečekají.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->boolean('awaits_job_choice')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn('awaits_job_choice');
        });
    }
};
