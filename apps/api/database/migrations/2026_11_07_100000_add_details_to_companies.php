<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Údaje firmy z ARES nebo řečené ručně (#74): DIČ, sídlo po částech a kdy a odkud je řemeslník
 * potvrdil. Sloupce `ico` a `vat_payer` už firma má. Databáze hlídá tvar, kontrolní číslici IČO
 * ověřuje doména.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('dic', 14)->nullable();
            $table->string('address_street')->nullable();
            $table->string('address_building_number', 32)->nullable();
            $table->string('address_city')->nullable();
            $table->string('address_postal_code', 16)->nullable();
            $table->string('address_country', 2)->nullable();
            $table->string('details_source')->nullable();
            $table->timestampTz('details_confirmed_at')->nullable();
        });
        DB::statement("alter table companies add constraint companies_ico_check check (ico ~ '^[0-9]{8}$')");
        DB::statement("alter table companies add constraint companies_address_country_check check (address_country ~ '^[A-Z]{2}$')");
        DB::statement("alter table companies add constraint companies_details_source_check check (details_source in ('register', 'manual'))");
        // Potvrzené údaje mají vždy zdroj a naopak.
        DB::statement('alter table companies add constraint companies_details_confirmed_check check ((details_source is null) = (details_confirmed_at is null))');
    }

    public function down(): void
    {
        DB::statement('alter table companies drop constraint companies_ico_check');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn([
            'dic', 'address_street', 'address_building_number', 'address_city', 'address_postal_code',
            'address_country', 'details_source', 'details_confirmed_at',
        ]));
    }
};
