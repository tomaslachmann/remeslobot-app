<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paměť poloh z Google Places (#816) po firmách: jen `place_id` a souřadnice s lhůtou, žádný text
 * adresy ani dotaz (podmínky Google, rozbor v #816). Nejde o data domluvy, kdykoli se dají znovu
 * získat, proto technický log mimo `Actions::run`; prošlé řádky maže retenční role a řádky
 * zanikají s firmou.
 *
 * TODO(#296): výmaz kohokoli ve firmě smaže paměť poloh celé firmy, vazbu na člověka nemá (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geocoded_locations', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // Google neuvádí nejvyšší délku place_id.
            $table->text('place_id');
            $table->double('latitude');
            $table->double('longitude');
            $table->timestampTz('expires_at');
            $table->primary(['company_id', 'place_id']);
            $table->index('expires_at');
        });
        CompanyTable::enableUpdatableLogRls('geocoded_locations', ['expires_at', 'latitude', 'longitude']);
    }

    public function down(): void
    {
        Schema::dropIfExists('geocoded_locations');
    }
};
