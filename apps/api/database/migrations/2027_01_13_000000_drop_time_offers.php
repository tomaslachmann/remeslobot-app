<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Tabulka nabídnutých časů (#714) po #1749 neměla čtenáře ani zapisovatele: lhůtu na potvrzení termínu
 * dává jedna definice (`HoldDeadline`) a nerozlišuje, jestli Bára čas zákazníkovi dřív nabídla. Odstraněna
 * i s krokem sloučení lidí, který její řádky převáděl. Před pilotem v ní nejsou žádná data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('time_offers');
    }

    /** Tabulku zpět nezakládá: její vznik je v `2026_11_28_000000_create_time_offers`, kód ji nepoužívá. */
    public function down(): void {}
};
