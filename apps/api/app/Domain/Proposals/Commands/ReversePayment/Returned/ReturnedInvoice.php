<?php

namespace App\Domain\Proposals\Commands\ReversePayment\Returned;

use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedInvoiceQuestions;
use App\Domain\Rooms\Outbound\Returned\ReturnedChange;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Faktura, na které řemeslník stornoval platbu ({@see PaymentReversed}, #2448; ADR 0050): zbývá na ní zase tolik co předtím, ale zpráva o tom kvůli platbě
 * neodešla. Bára se zeptá, jestli ji poslat (zakladatel 25. 12. 2026: „Stejně jako u nabídky (Doporučeno)“). Doklad je
 * neměnný, vrací se jen zůstatek. Že zpráva dnes sedí, ví přeověření, které ji zastavilo; tady se částka neporovnává.
 *
 * Dokud otázka čeká, další připomínka téže faktury nevznikne ({@see ReturnedInvoiceQuestions}, #2479).
 */
final readonly class ReturnedInvoice implements ReturnedInvoiceQuestions, ReturnedMatter
{
    public const string NAME = 'invoice';

    /** Připomínka platby; doplní číslo faktury, zbytek a zákazníka ({@see self::CUSTOMER}). */
    public const string REMINDER = 'Na faktuře %s zase zbývá zaplatit %s, ale připomínku zákazník%s nedostal. Mám mu ji poslat?';

    /** Odpověď, která říká, kolik zbývá; doplní totéž a znění zprávy. */
    public const string REPLY = 'Na faktuře %s zase zbývá zaplatit %s, ale zákazník%s nedostal zprávu, která to říká: „%s“ Mám mu ji poslat?';

    /** Fakt pro Báru, dokud otázka čeká. TODO(#746): text pro model bez evalu. */
    public const string NOTE = 'Zpráva o ní, která zákazníkovi kvůli té platbě neodešla, je připravená a čeká na slovo řemeslníka: má mu odejít?';

    /** Zákazník, jak ho říkají karty plateb. */
    private const string CUSTOMER = ' (%s)';

    /** Druh tvrzení odpovědi, které říká částky faktury. */
    private const string CLAIM = 'invoice';

    public function __construct(private ReturnedMessageQuestion $question, private CustomerPaymentQuestions $paymentQuestions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function returnedBy(StoredEvent $event): ?string
    {
        if (! $event->is(PaymentReversed::class)) {
            return null;
        }
        /** @var array{document_id: string} $payload schéma typu události */
        $payload = $event->payload;

        return $payload['document_id'];
    }

    /**
     * Připomínky faktury a odpovědi, které říkají její částky; přednost nemá žádná, platí nejnovější. Jen zprávy, které
     * řemeslník schválil kartou, nebo je pustil svou odpovědí na kartě (`confirmed_at`: „Nezaplatil, připomeň“).
     * Připomínka, kterou Bára zahájila sama, sem nepatří, ani ta, po které řemeslník řekl „Zatím nepřipomínat“.
     */
    public function messages(Builder $stopped, string $matterId): Builder
    {
        $heldAt = $this->paymentQuestions->heldRemindersAt($matterId);

        return $stopped->where(fn (Builder $approved) => $approved->whereNotNull('proposal_id')->orWhereNotNull('confirmed_at'))
            ->where(fn (Builder $about) => $about
                ->where(fn (Builder $reminder) => self::reminding($reminder, $matterId)
                    ->when($heldAt, fn (Builder $approvedLater, CarbonImmutable $at) => $approvedLater->whereRaw('coalesce(confirmed_at, created_at) > ?', [$at->format('Y-m-d H:i:s.uP')])))
                ->orWhere(fn (Builder $reply) => self::stating($reply, $matterId)));
    }

    /** Odpověď s částkami na dotaz odpovídá; připomínka ne. */
    public function answers(RoomMessage $message): bool
    {
        return ! self::reminds($message);
    }

    public function settle(RoomMessage $message, ReturnedChange $change): void
    {
        $document = Document::query()->findOrFail($change->matterId);
        $payment = IssuedPayment::of($document);
        $text = self::reminds($message) ? self::REMINDER : self::REPLY;
        $about = [$payment->documentNumber, SpokenAmount::of(DocumentBilling::outstanding($document), $payment->currency), RecordPaymentCommand::customer($document, self::CUSTOMER)];

        $this->question->ask($message, sprintf($text, ...[...$about, $message->body]), $change);
    }

    public function note(RoomMessage $message): string
    {
        return $this->question->waits($message) ? self::NOTE : '';
    }

    public function waitingOn(string $documentId): ?Proposal
    {
        return $this->question->waitingAmong(RoomMessage::query()->where(fn (Builder $about) => $about
            ->where(fn (Builder $reminder) => self::reminding($reminder, $documentId))
            ->orWhere(fn (Builder $reply) => self::stating($reply, $documentId))));
    }

    public function waitingReminder(string $documentId): ?Proposal
    {
        return $this->question->waitingAmong(self::reminding(RoomMessage::query(), $documentId));
    }

    /**
     * Připomínky faktury `$documentId` ze zpráv `$messages`.
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    private static function reminding(Builder $messages, string $documentId): Builder
    {
        return $messages->whereRaw(ReminderMessageKey::DOCUMENT_SQL.' = ?', [ReminderMessageKey::keyed($documentId)]);
    }

    /**
     * Odpovědi ze zpráv `$messages`, které říkají částky faktury `$documentId`.
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    private static function stating(Builder $messages, string $documentId): Builder
    {
        return $messages->whereJsonContains('claims', [['kind' => self::CLAIM, 'invoice_id' => $documentId]]);
    }

    private static function reminds(RoomMessage $message): bool
    {
        return ReminderMessageKey::documentId((string) $message->idempotency_key) !== null;
    }
}
