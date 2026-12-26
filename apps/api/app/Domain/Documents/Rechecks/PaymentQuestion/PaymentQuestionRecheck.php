<?php

namespace App\Domain\Documents\Rechecks\PaymentQuestion;

use App\Domain\Documents\Actions\SettleInvoiceReminder;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\HoldsAgain;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Připomínka platby faktury čeká na odeslání (tiché hodiny, okno na vrácení) a zákazník se mezitím ozval k platbě
 * (#1522, příběh 105): u řemeslníka je otázka na platbu ({@see CustomerPaymentQuestions}). Dokud neodpoví, zákazníkovi
 * se platba nepřipomíná, ani když připomínku schválil dřív. Zařazená připomínka neodejde ani po odpovědi, kterou
 * připomenutí nechtěl („Zaplatil“, „Zatím nepřipomínat“, vlastní slova; zakladatel 23. 12. 2026: „Ano, neodejde ve
 * všech třech případech“): odpověď na kartě ji stáhne hned s důvodem tohoto přeověření ({@see SettleInvoiceReminder}),
 * tady ji zastaví jen otázka, která takový příkaz nemá (otázka vlastním textem). Po „Nezaplatil, připomeň“ ji táž akce
 * pustí: souhlas (`confirmed_at`) je pozdější než otázka, a tak ji tohle přeověření už nedrží. Připomínku pozná podle
 * klíče zprávy ({@see ReminderMessageKey}); ostatních zpráv se to netýká.
 *
 * U potvrzené zprávy (`confirmed_at`) se vyřízená otázka počítá jen po souhlasu ({@see Recheck}). Výjimka je čekající
 * otázka: ta drží, i když vznikla před souhlasem.
 *
 * Po stornu platby (#2448) se Bára na zastavenou připomínku zeptá, i když platbu zapsala odpověď „Zaplatil“ na tuhle
 * otázku: způsob vzniku platby pravidlo vrácené změny nemění ({@see self::whyNotAgain()}).
 */
final readonly class PaymentQuestionRecheck implements ExplainsStop, HoldsAgain
{
    public const string NAME = 'payment_question';

    public function __construct(private CustomerPaymentQuestions $questions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** „Poslat i tak?“ nedává smysl: rozhodnutí je odpověď na otázku na platbu. */
    public function askOnRetry(): bool
    {
        return false;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function whyNotSent(): string
    {
        return 'Neodešla, protože se zákazník mezitím ozval k platbě a rozhodoval o tom řemeslník.';
    }

    /**
     * Připomínku zastavila otázka, na kterou řemeslník odpověděl, že zákazník fakturu zaplatil: rozhodnutí bylo
     * „je zaplaceno“, ne „nepřipomínat“, a storno té úhrady ho vzalo zpět. Platí, když už žádná otázka nečeká a text
     * připomínky z faktury zase vychází ({@see InvoiceStillOpenRecheck}). Po „Zatím nepřipomínat“ a vlastních slovech ne.
     * O otázce karta mluví, jen když připomínku pořád drží ona; jinak řekne důvod z faktury (třeba další platbu).
     */
    public function whyNotAgain(RoomMessage $message): ?string
    {
        $documentId = (string) ReminderMessageKey::documentId((string) $message->idempotency_key);

        return $this->questions->waitIn($message->room_id) || ! $this->questions->lastConfirmedPaid($message->room_id, $documentId)
            ? $this->whyNotSent()
            : app(InvoiceStillOpenRecheck::class)->whyNotAgain($message);
    }

    public function stillValid(RoomMessage $message): bool
    {
        if (ReminderMessageKey::documentId((string) $message->idempotency_key) === null) {
            return true;
        }

        $since = $message->confirmed_at ?? $message->created_at ?? throw new LogicException('Zařazená zpráva nemá čas vzniku.');

        return ! $this->questions->waitIn($message->room_id) && ! $this->questions->raisedSince($message->room_id, $since);
    }
}
