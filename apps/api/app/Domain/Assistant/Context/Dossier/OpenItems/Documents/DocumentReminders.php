<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;

/**
 * Připomínky k dokladům složky, které zákazníkovi odešly nebo mohly odejít ({@see OutboundStatus::left()}): kdy
 * (den odeslání firmy) a kterou šablonou. Podle nich Bára pozná, kolikátá připomínka by byla další (UC-4). Připomínku
 * k dokladu pozná kód jen podle klíče zprávy ({@see ReminderMessageKey}), text nečte: jiná zpráva o dokladu se za
 * připomínku nepočítá (review #1774).
 */
final readonly class DocumentReminders
{
    /**
     * Připomínky dokladů `$documentIds` od nejstarší, nejvýš `$limit` posledních na doklad.
     *
     * @param  list<string>  $documentIds
     * @return array<string, list<array<string, mixed>>> ID dokladu => připomínky; doklad bez připomínky chybí
     */
    public function of(array $documentIds, int $limit): array
    {
        if ($documentIds === []) {
            return [];
        }
        // Klíč nese ID malými písmeny; klíčem se vrátí ID dokladu, jak ho dal volající.
        $byDocument = array_combine(array_map(Str::lower(...), $documentIds), $documentIds);
        $messages = RoomMessage::query()
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotNull('template')
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::left()))
            ->where(function (Builder $keys) use ($byDocument): void {
                foreach (array_keys($byDocument) as $id) {
                    $keys->orWhere('room_messages.idempotency_key', 'like', '%'.ReminderMessageKey::suffix($id));
                }
            })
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
