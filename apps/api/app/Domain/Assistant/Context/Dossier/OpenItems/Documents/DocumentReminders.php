<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;

/**
 * Připomínky k dokladům složky, které zákazníkovi odešly nebo mohly odejít ({@see OutboundStatus::left()}): kdy
 * (den odeslání firmy) a kterou šablonou. Podle nich Bára pozná, kolikátá připomínka by byla další (UC-4). Připomínku
 * k dokladu pozná kód jen podle klíče zprávy ({@see ReminderMessageKey}), text nečte: jiná zpráva o dokladu se za
 * připomínku nepočítá (review #1774).
 */
final readonly class DocumentReminders
{
    /**
     * Připomínky dokladů `$documentIds` od nejstarší, nejvýš `$limit` posledních na doklad. Výchozí jsou ty, které
     * odešly nebo mohly odejít; nabídka připomínky počítá i čekající ve frontě (`Queued`, review #2074 S1-r2).
     *
     * @param  list<string>  $documentIds
     * @param  list<OutboundStatus>|null  $statuses  stavy zpráv; `null` = {@see OutboundStatus::left()}
     * @return array<string, list<array<string, mixed>>> ID dokladu => připomínky; doklad bez připomínky chybí
     */
    public function of(array $documentIds, int $limit, ?array $statuses = null): array
    {
        if ($documentIds === []) {
            return [];
        }
        // Klíč nese ID malými písmeny; klíčem se vrátí ID dokladu, jak ho dal volající.
        $byDocument = array_combine(array_map(ReminderMessageKey::keyed(...), $documentIds), $documentIds);
        $messages = RoomMessage::query()
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotNull('template')
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, $statuses ?? OutboundStatus::left()))
            // Přes index nad ID faktury z klíče (#53, review #2074 L4).
            ->whereIn(DB::raw(ReminderMessageKey::DOCUMENT_SQL), array_keys($byDocument))
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $reminders = [];
        foreach ($messages as $message) {
            $id = ReminderMessageKey::documentId((string) $message->idempotency_key);
            if ($id !== null && isset($byDocument[$id])) {
                $reminders[$byDocument[$id]][] = [
                    'message_id' => $message->id,
                    'template' => $message->template,
                    'channel' => $message->channel,
                    'status' => $message->status?->value,
                    'sent_on' => $message->local_date,
                ];
            }
        }

        return array_map(fn (array $list) => array_slice($list, -$limit), $reminders);
    }
}
