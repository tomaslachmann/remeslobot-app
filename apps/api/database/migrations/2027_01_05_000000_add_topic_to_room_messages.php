<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Oblast odchozí zprávy (`room_messages.topic`, #260): téma šablony, nebo oblast, kterou u vlastního textu označila
 * Bára (zakladatel 22. 11. 2026: „Bára oblast označí“). Zařazení ji uloží, převzetí podle ní znovu ověří dohodu
 * „nikdy nezahajuj“. `null` = oblast neznámá, drží ji každý zákaz. Hodnoty jsou jména oblastí z kódu, CHECK nemá:
 * zprávu s neznámou oblastí dohoda stejně zastaví. Data ani backfill nejsou.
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
