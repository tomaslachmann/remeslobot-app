<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Výmaz osobních údajů člověka (#296, ADR 0040): `erased_at` říká, kdy se údaje vymazaly. Zůstane jen kostra, na
 * kterou odkazují zakázky, doklady a log událostí. CHECK drží, že vymazanému člověku osobní údaje nevrátí žádný
 * pozdní zápis (schválená karta, odpověď modelu), ani kdyby obešel stráž zápisu.
 */
return new class extends Migration
{
    /** Sloupce s osobními údaji, které výmaz vyprázdní. */
    private const array PERSONAL = [
        'display_name', 'short_name', 'initial', 'name_forms', 'unverified_contacts', 'billing_name', 'billing_street',
        'billing_building_number', 'billing_city', 'billing_postal_code', 'billing_country', 'ico', 'dic',
    ];

    public function up(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->timestampTz('erased_at')->nullable());
        DB::statement('alter table persons add constraint persons_erased_empty_check check (erased_at is null or num_nonnulls('.implode(', ', self::PERSONAL).') = 0)');
    }

    public function down(): void
    {
        DB::statement('alter table persons drop constraint persons_erased_empty_check');
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('erased_at'));
    }
};
