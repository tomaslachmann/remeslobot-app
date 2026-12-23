<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vlákno příchozího e-mailu (#242): hlavička `Message-ID` e-mailu zákazníka a jeho `References`. Odpověď na tu zprávu
 * je ponese v `In-Reply-To` a `References`, ať ji poštovní klient zařadí do téhož vlákna. Předmět e-mailu zákazníka jde
 * do stávajícího sloupce `subject`. `email_attachments` je počet příloh, které e-mail nesl: proti přílohám u zprávy
 * z něj jde poznat, že některá přijatá nebyla. `email_attachment_outcome` je výsledek jejich uložení (kolik mělo stejný
 * obsah a kódy důvodů odmítnutých); prázdný, dokud ukládání neskončilo. Jiné kanály a odchozí zprávy je nemají. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->string('email_message_id', 255)->nullable();
            $table->text('email_references')->nullable();
            $table->unsignedSmallInteger('email_attachments')->nullable();
            $table->jsonb('email_attachment_outcome')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table): void {
            $table->dropColumn(['email_message_id', 'email_references', 'email_attachments', 'email_attachment_outcome']);
        });
    }
};
