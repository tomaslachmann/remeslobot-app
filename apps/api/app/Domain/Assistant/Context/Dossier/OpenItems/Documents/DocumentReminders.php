<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Připomínky k dokladům složky, které zákazníkovi odešly nebo mohly odejít ({@see OutboundStatus::left()}): kdy
 * (den odeslání firmy) a kterou šablonou. Podle nich Bára pozná, kolikátá připomínka by byla další (UC-4). Zprávu
 * k dokladu pozná kód jen podle tvrzení v řádku zprávy, text nečte: šablona, která o dokladu mluví, nese
 * v `room_messages.claims` tvrzení `{kind: invoice, document_id}` (`MessageTemplate::recorded()`, ID malými písmeny).
 *
 * TODO(#53): šablona připomínky faktury tvrzení {@see self::CLAIM_KIND} s `document_id` do řádku zapíše; do té doby
 * žádná zpráva k dokladu ve složce není. Druh tvrzení má být vlastní druh připomínky (nebo filtr podle její šablony)
 * s konstantou u šablony, ne tady: obecné tvrzení dokladu by zapsala i jiná šablona (review #1774, podmínky v #53).
 */
final readonly class DocumentReminders
{
    /** Druh tvrzení v řádku zprávy, které ji váže k dokladu. */
    public const string CLAIM_KIND = 'invoice';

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
        // Tvrzení nesou ID malými písmeny; klíčem se vrátí ID dokladu, jak ho dal volající.
        $byDocument = array_combine(array_map(Str::lower(...), $documentIds), $documentIds);
        $messages = RoomMessage::query()
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotNull('template')
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::left()))
            // Sloupec s tabulkou: holé jméno je zároveň jméno kroku brány a jádro tahu jména modulů nezná (tests/Arch).
            ->where(function (Builder $claims) use ($byDocument): void {
                foreach (array_keys($byDocument) as $id) {
                    $claims->orWhereJsonContains('room_messages.claims', [['kind' => self::CLAIM_KIND, 'document_id' => $id]]);
                }
            })
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $reminders = [];
        foreach ($messages as $message) {
            foreach (self::documents($message) as $id) {
                if (isset($byDocument[$id])) {
                    $reminders[$byDocument[$id]][] = [
                        'message_id' => $message->id,
                        'template' => $message->template,
                        'channel' => $message->channel,
                        'status' => $message->status?->value,
                        'sent_on' => $message->local_date,
                    ];
                }
            }
        }

        return array_map(fn (array $list) => array_slice($list, -$limit), $reminders);
    }

    /**
     * Doklady, o kterých zpráva podle svých tvrzení mluví.
     *
     * @return list<string>
     */
    private static function documents(RoomMessage $message): array
    {
        $ids = [];
        foreach ($message->claims ?? [] as $claim) {
            if (($claim['kind'] ?? null) === self::CLAIM_KIND && is_string($claim['document_id'] ?? null)) {
                $ids[] = $claim['document_id'];
            }
        }

        return array_values(array_unique($ids));
    }
}
