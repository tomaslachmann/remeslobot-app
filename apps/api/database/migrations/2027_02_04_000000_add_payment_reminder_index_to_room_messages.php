<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Připomínky platby k dokladům složky (#53, review #2074 L4): ID faktury je na konci klíče zprávy za značkou
 * připomínky (`ReminderMessageKey`). Hledání přes `like '%…'` index nepoužije, proto index nad výrazem, kterým se ID
 * z klíče čte (`ReminderMessageKey::DOCUMENT_SQL`, výraz musí být doslova stejný). Jen zprávy se šablonou.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index room_messages_payment_reminder_idx on room_messages ((split_part(idempotency_key, ':payment-reminder:', 2))) where template is not null");
    }

    public function down(): void
    {
        DB::statement('drop index room_messages_payment_reminder_idx');
    }
};
