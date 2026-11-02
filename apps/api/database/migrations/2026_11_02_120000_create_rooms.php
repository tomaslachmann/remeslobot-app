<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Místnosti a zprávy v nich (CONTEXT: Místnost, Zpráva, Kanál; datový model §5).
 * Zpráva je kořen agregátu; místnost je jen schránka zpráv jednoho člověka.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Bez člověka je místnost zprávy ze skrytého nebo neplatného čísla.
            CompanyTable::foreign($table, 'person_id', 'persons', index: false)->nullable();
            // Jen místnost bez člověka: rozhovor u poskytovatele (`phone:{call_id}`, vlákno mailu),
            // jehož další zprávy jdou do téže místnosti. Bez klíče má každá zpráva vlastní.
            $table->string('conversation_key')->nullable();
            $table->timestampsTz();
            // Člověk má nejvýš jednu místnost (bez ohledu na roli); NULL se neopakuje.
            $table->unique(['company_id', 'person_id']);
            $table->unique(['company_id', 'conversation_key']);
        });
        DB::statement('alter table rooms add constraint rooms_conversation_key_check check (person_id is null or conversation_key is null)');
        CompanyTable::enableRls('rooms');

        Schema::create('room_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'room_id', 'rooms', index: false);
            $table->string('direction', 8);
            $table->string('author_kind', 16);
            // Kdo zprávu skutečně napsal: kontaktní osoba místo zákazníka, NULL u skrytého čísla.
            CompanyTable::foreign($table, 'author_person_id', 'persons')->nullable();
            $table->string('channel', 16);
            $table->text('body');
            // Odchozí zpráva (#36) dostane ID od poskytovatele až po odeslání.
            $table->string('provider', 32)->nullable();
            $table->string('provider_message_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            // Mikrosekundy: pořadí zpráv v místnosti je (created_at, id).
            $table->timestampsTz(6);
            // Tatáž zpráva od poskytovatele se uloží jednou (datový model §10, bod 8), v rámci firmy.
            $table->unique(['company_id', 'provider', 'provider_message_id']);
            $table->index(['company_id', 'room_id', 'created_at', 'id']);
        });
        DB::statement("alter table room_messages add constraint room_messages_direction_check check (direction in ('inbound', 'outbound'))");
        DB::statement("alter table room_messages add constraint room_messages_author_kind_check check (author_kind in ('customer', 'assistant', 'tradesman'))");
        DB::statement("alter table room_messages add constraint room_messages_channel_check check (channel in ('storefront', 'sms', 'email', 'phone', 'share'))");
        DB::statement("alter table room_messages add constraint room_messages_inbound_provider_check check (direction <> 'inbound' or (provider is not null and provider_message_id is not null))");
        CompanyTable::enableRls('room_messages');
    }

    public function down(): void
    {
        Schema::dropIfExists('room_messages');
        Schema::dropIfExists('rooms');
    }
};
