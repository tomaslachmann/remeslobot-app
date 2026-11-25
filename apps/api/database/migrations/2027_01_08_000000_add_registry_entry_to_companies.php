<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Údaj o zápisu v rejstříku (§ 435 OZ, #1454) jako hotová věta k tisku u dodavatele; existující firmy ho nemají
     * a doklad se pak tiskne bez něj.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->text('registry_entry')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('registry_entry');
        });
    }
};
