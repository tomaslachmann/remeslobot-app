<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zákaz kontaktu (#1038): zákazník Báře řekl „nepište mi“ a Bára mu sama nepíše žádným kanálem, dokud
 * neřekne „zase pište“. Je u člověka jako režim „mluvím jen já“, protože platí pro všechny jeho kanály
 * i místnost, kam se mu píše po přiřazení. Výchozí `false`: zákaz vzniká jen akcí na žádost zákazníka.
 * Tabulka už má RLS, sloupec ji nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->boolean('contact_refused')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->dropColumn('contact_refused');
        });
    }
};
