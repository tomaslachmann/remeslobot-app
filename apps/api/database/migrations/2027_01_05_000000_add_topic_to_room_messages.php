<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Téma odchozí zprávy (`room_messages.topic`, #260): jméno oblasti, které se zpráva týká, z tématu šablony, nebo jak ho
 * u vlastního textu označila Bára (zakladatel 22. 11. 2026: „Bára oblast označí“). Zařazení ho uloží, převzetí podle něj
 * znovu ověří dohodu „nikdy nezahajuj“. `null` i oblast mimo seznam je téma neznámé a drží ho každý zákaz
 * (`NeverInitiateRules`), proto CHECK nemá. Data ani backfill nejsou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->string('topic', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('topic');
        });
    }
};
