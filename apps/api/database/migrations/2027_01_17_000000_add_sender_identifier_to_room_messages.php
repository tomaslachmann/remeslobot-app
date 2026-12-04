<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Identifikátor, ze kterého příchozí zpráva přišla (číslo SMS nebo volajícího), jako odkaz na řádek
        // `person_identifiers`, ne kopie hodnoty: odpověď SMS jde na číslo, ze kterého zákazník psal (#1037).
        // Složený cizí klíč s firmou (ADR 0038); identifikátor se při sloučení lidí přesouvá, nemaže.
        Schema::table('room_messages', function (Blueprint $table) {
            CompanyTable::foreign($table, 'sender_identifier_id', 'person_identifiers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'sender_identifier_id']);
            $table->dropColumn('sender_identifier_id');
        });
    }
};
