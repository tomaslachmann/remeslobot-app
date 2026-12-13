<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stížnost příjemce u poskytovatele (#1594): e-mail od nás označil jako spam. Na takový identifikátor
 * už nic neodejde; okamžik stížnosti zůstane u řádku, dokud identifikátor existuje. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->timestampTz('complained_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('person_identifiers', function (Blueprint $table): void {
            $table->dropColumn('complained_at');
        });
    }
};
