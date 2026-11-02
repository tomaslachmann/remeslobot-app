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
            // Bez člověka je místnost zprávy ze skrytého nebo neplatného čísla: každá má vlastní,
            // aby se zprávy různých neznámých lidí nemíchaly.
            CompanyTable::foreign($table, 'person_id', 'persons')->nullable();
            $table->timestampsTz();
            // Člověk má nejvýš jednu místnost; místností bez člověka může být víc (NULL se neopakuje).
            $table->unique(['company_id', 'person_id']);
        });
        CompanyTable::enableRls('rooms');

        Schema::create('room_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'room_id', 'rooms');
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
            $table->timestampsTz();
            // Tatáž zpráva od poskytovatele se uloží jednou (datový model §10, bod 8), v rámci firmy.
            $table->unique(['company_id', 'provider', 'provider_message_id']);
            $table->index(['company_id', 'room_id', 'created_at']);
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
