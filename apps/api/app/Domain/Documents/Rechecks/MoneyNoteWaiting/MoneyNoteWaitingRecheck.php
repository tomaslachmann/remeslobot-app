<?php

namespace App\Domain\Documents\Rechecks\MoneyNoteWaiting;

use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Proposals\CustomerMoneyNotes;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Připomínka platby faktury čeká na odeslání (tiché hodiny, okno na vrácení) a zákazník mezitím řekl něco o penězích
 * (#1522, příběh 105, {@see CustomerMoneyNotes}). Dokud řemeslník neodpoví, zákazníkovi se platba nepřipomíná, ani když
 * připomínku schválil dřív. Zařazená připomínka neodejde ani po odpovědi (zakladatel 22. 12.: po „ano, zaplatil“ se
 * zahodí, i když platba zapsaná není). Kód odpovědi nerozumí, proto platí pro každou: o nové rozhodne Bára podle jeho
 * slov, která má ve složce (`AnsweredMoneyNotes`); odpověď ji k tomu probudí (`AnswerWakesThinking`). Připomínku
 * pozná podle klíče zprávy ({@see ReminderMessageKey}); ostatních zpráv se to netýká.
 *
 * U potvrzené zprávy (`confirmed_at`) se vyřízená poznámka počítá jen po souhlasu ({@see Recheck}). Výjimka je čekající
 * poznámka: ta drží, i když přišla před souhlasem, takže se připomínka po „Poslat i tak“ stáhne a znovu se neptá.
 */
final readonly class MoneyNoteWaitingRecheck implements ExplainsStop
{
    public function __construct(private CustomerMoneyNotes $moneyNotes) {}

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
        if (ReminderMessageKey::documentId((string) $message->idempotency_key) === null) {
            return true;
        }

        $since = $message->confirmed_at ?? $message->created_at ?? throw new LogicException('Zařazená zpráva nemá čas vzniku.');

        return ! $this->moneyNotes->waitIn($message->room_id) && ! $this->moneyNotes->raisedSince($message->room_id, $since);
    }
}
