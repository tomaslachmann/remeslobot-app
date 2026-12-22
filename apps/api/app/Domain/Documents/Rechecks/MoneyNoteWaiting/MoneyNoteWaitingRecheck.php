<?php

namespace App\Domain\Documents\Rechecks\MoneyNoteWaiting;

use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\OpenMoneyNotes;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka platby faktury čeká na odeslání (tiché hodiny, okno na vrácení) a zákazník mezitím řekl něco o penězích,
 * co řemeslník ještě nevyřídil (#1522, příběh 105): dokud neodpoví, zákazníkovi se platba nepřipomíná, ani když
 * připomínku schválil dřív. Pravidlo je totéž jako u nabídky připomínky ({@see OpenMoneyNotes}). Připomínku pozná podle
 * klíče zprávy ({@see ReminderMessageKey}); ostatních zpráv se to netýká.
 *
 * Výjimka z pravidla {@see Recheck} pro potvrzenou zprávu (`confirmed_at`): počítá se i poznámka, která přišla před
 * souhlasem. Drží, dokud na ni řemeslník neodpoví, takže i po „Poslat i tak“ se připomínka stáhne a znovu se neptá.
 */
final readonly class MoneyNoteWaitingRecheck implements ExplainsStop
{
    public function name(): string
    {
        return 'money_note_waiting';
    }

    /** „Poslat i tak?“ nedává smysl: rozhodnutí je odpověď na poznámku, pak Bára může připomenout znovu. */
    public function askOnRetry(): bool
    {
        return false;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function whyNotSent(): string
    {
        return 'Neodešla, protože poznámka od zákazníka o penězích čekala na vyřízení.';
    }

    public function stillValid(RoomMessage $message): bool
    {
        return ReminderMessageKey::documentId((string) $message->idempotency_key) === null || ! OpenMoneyNotes::waitIn($message->room_id);
    }
}
