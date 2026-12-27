<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hotový balík pro účetní Bára místo oznámení nabídne k poslání kartou (#2442): jen ten, který vznikl sám, ne na přání. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->boolean('offers_sending')->default(false));
    }

    public function down(): void
    {
        Schema::table('company_exports', fn (Blueprint $table) => $table->dropColumn('offers_sending'));
    }
};
