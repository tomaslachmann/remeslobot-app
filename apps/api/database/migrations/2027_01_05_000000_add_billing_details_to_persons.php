<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fakturační údaje člověka (#48, rozhodnutí zakladatele 23. 11. 2026): adresa po částech jako sídlo firmy,
 * IČO a DIČ. Patří osobě i firmě. Sloupce jsou na `persons`, takže je kryje jeho RLS a nic dalšího
 * neodkazují. Databáze hlídá tvar, kontrolní číslici IČO ověřuje doména. Části adresy jsou text bez
 * délky jako u firmy, aby převzetí z registru (#48, krok 4) neskončilo chybou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->text('billing_street')->nullable();
            $table->text('billing_building_number')->nullable();
            $table->text('billing_city')->nullable();
            $table->text('billing_postal_code')->nullable();
            $table->string('billing_country', 2)->nullable();
            $table->string('ico', 8)->nullable();
            $table->string('dic', 12)->nullable();
        });
        DB::statement("alter table persons add constraint persons_ico_check check (ico ~ '^[0-9]{8}$')");
        DB::statement("alter table persons add constraint persons_dic_check check (dic ~ '^CZ[0-9]{8,10}$')");
        DB::statement("alter table persons add constraint persons_billing_country_check check (billing_country ~ '^[A-Z]{2}$')");
    }

    public function down(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn([
            'billing_street', 'billing_building_number', 'billing_city', 'billing_postal_code', 'billing_country', 'ico', 'dic',
        ]));
    }
};
