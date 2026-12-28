<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Úkon odchozí zprávy, o kterém rozhodují dohody (ADR 0051, #2537): komu jde a čeho se týká, téma, oblast a kdo ji
 * zahájil, jak to při zařazení řekl ten, kdo zprávu vytvořil. Převzetí k odeslání rozhoduje nad týmž úkonem a jen znovu
 * čte, kam jeho entity patří a které dohody platí. Zpráva, o které dohody nerozhodují (píše ji řemeslník), ho nemá;
 * zprávě zařazené před tímhle sloupcem ho převzetí složí z jejích údajů. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->jsonb('act')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn('act');
        });
    }
};
