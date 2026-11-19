<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smí odchozí zpráva ven i v režimu „mluvím jen já“ (#1175): uloží se při zařazení podle obsahu (šablona
 * předání, schválená odpověď, text řemeslníka ano) a dispečer podle něj zprávu, která v režimu zapnutém
 * po zařazení ven nesmí, stáhne. Výchozí `false` je přísnější strana; příchozí zpráva ho nečte. Tabulka už
 * má RLS, sloupec ji nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->boolean('allowed_when_silent')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropColumn('allowed_when_silent');
        });
    }
};
