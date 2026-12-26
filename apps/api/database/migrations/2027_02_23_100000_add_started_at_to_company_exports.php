<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kdy úloha začala export skládat (#1622): od toho běží lhůta zaseknutí, ne od založení. `null`, dokud čeká ve frontě. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->timestampTz('started_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->dropColumn('started_at'));
    }
};
