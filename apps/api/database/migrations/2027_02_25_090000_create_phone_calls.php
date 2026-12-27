<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hovor (CONTEXT: Hovor, #255), na který se váže všechno, co o něm služba voice pošle dál. Drží jen odkaz na místnost
 * volajícího (`null` = bez člověka) a uloženou odpověď na začátek hovoru; číslo volajícího je jen u člověka.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('call_id');
            $table->unique(['company_id', 'call_id']);
            CompanyTable::foreign($table, 'room_id', 'rooms')->nullable();
            $table->timestampTz('started_at', 6);
            $table->jsonb('answer');
            $table->timestampsTz();
        });
        CompanyTable::enableRls('phone_calls');
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_calls');
    }
};
