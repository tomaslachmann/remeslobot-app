<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zpráva z čísla, které má člen jen v kontaktech telefonu a firma u něj nikoho nevede (#238, zakladatel 23. 12. 2026:
 * „Oznámení bez obsahu, rozhodnete Vy (Doporučeno)“). Čeká mimo místnosti, dokud řemeslník neřekne, jestli je to zákazník;
 * po odpovědi se řádek smaže. Na člověka neodkazuje: žádný zatím není.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_held_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('phone', 32);
            $table->string('channel', 32);
            $table->string('provider');
            $table->string('provider_message_id');
            $table->text('body');
            $table->string('conversation_key')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['company_id', 'provider', 'provider_message_id']);
            $table->index(['company_id', 'phone']);
        });
        CompanyTable::enableRls('contact_held_messages');
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_held_messages');
    }
};
