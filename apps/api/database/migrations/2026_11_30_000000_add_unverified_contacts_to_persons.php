<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Neověřený kontakt člověka (#804): telefon a e-mail, které o sobě napsal zákazník ve výloze, po
 * jednom od druhu (`{"phone": "+420…", "email": "…"}`). Je to sloupec a ne řádky v `person_identifiers`
 * záměrně: identifikátor je ve firmě jedinečný, páruje příchozí zprávy a posílá se na něj, kdežto
 * tohle nikdo neověřil a nesmí to udělat nic z toho. Osobní údaj stejně jako `display_name` (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->jsonb('unverified_contacts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->dropColumn('unverified_contacts');
        });
    }
};
