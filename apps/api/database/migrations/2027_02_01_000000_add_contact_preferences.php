<?php

use App\Domain\People\Identifiers\PreferredIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kudy a kam člověku psát (#1996). `persons.preferred_channel`: přání kanálu (zakladatel 13. 12. 2026: „Zapíše rovnou“),
 * jméno kanálu z registru, kterým chce člověk dostávat všechno, co mu zahajujeme; `null` = žádné přání, platí výchozí
 * pravidlo kanálu. `person_identifiers.stated_at`: kdy kontakt o sobě uvedl sám člověk, který píše ze svého ověřeného
 * identifikátoru (známý zákazník); takový kontakt má přednost ({@see PreferredIdentifier}).
 * Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table): void {
            $table->string('preferred_channel', 32)->nullable();
        });
        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->timestamp('stated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->dropColumn('stated_at');
        });
        Schema::table('persons', function (Blueprint $table): void {
            $table->dropColumn('preferred_channel');
        });
    }
};
