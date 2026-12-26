<?php

namespace App\Domain\Proposals\Commands\ReversePayment\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Faktura, na které řemeslník stornoval platbu (#2448): zbývá na ní zase tolik co předtím, ale zpráva o tom kvůli platbě
 * neodešla. Bára se zeptá, jestli ji poslat (zakladatel 25. 12. 2026: „Stejně jako u nabídky (Doporučeno)“). Doklad je
 * neměnný, vrací se jen zůstatek. Že zpráva dnes sedí, ví přeověření, které ji zastavilo; tady se částka neporovnává.
 */
final readonly class ReturnedInvoice implements ReturnedMatter
{
    public const string NAME = 'invoice';

    /** Připomínka platby; doplní číslo faktury, zbytek a zákazníka ({@see self::CUSTOMER}). */
    public const string REMINDER = 'Na faktuře %s zase zbývá zaplatit %s, ale připomínku zákazník%s nedostal. Mám mu ji poslat?';

    /** Odpověď, která říká, kolik zbývá; doplní totéž a znění zprávy. */
    public const string REPLY = 'Na faktuře %s zase zbývá zaplatit %s, ale zákazník%s nedostal zprávu, která to říká: „%s“ Mám mu ji poslat?';

    /** Fakt pro Báru, dokud otázka čeká. TODO(#746): text pro model bez evalu. */
    public const string NOTE = ' Zpráva o ní, která zákazníkovi kvůli té platbě neodešla, je připravená a čeká na slovo řemeslníka: má mu odejít?';

    /** Zákazník, jak ho říkají karty plateb. */
    private const string CUSTOMER = ' (%s)';

    /** Druh tvrzení odpovědi, které říká částky faktury. */
    private const string CLAIM = 'invoice';

    public function __construct(private ReturnedMessageQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** Připomínky faktury a odpovědi, které říkají její částky; přednost nemá žádná, platí nejnovější. */
    public function messages(Builder $stopped, string $matterId): Builder
    {
        return $stopped->where(fn (Builder $about) => $about
            ->whereRaw(ReminderMessageKey::DOCUMENT_SQL.' = ?', [ReminderMessageKey::keyed($matterId)])
            ->orWhereJsonContains('claims', [['kind' => self::CLAIM, 'invoice_id' => $matterId]]));
    }

    public function settle(RoomMessage $message, string $matterId, Actor $actor, string $key, ?string $followsId): void
    {
        $document = Document::query()->findOrFail($matterId);
        $payment = IssuedPayment::of($document);
        $text = ReminderMessageKey::documentId((string) $message->idempotency_key) === null ? self::REPLY : self::REMINDER;
        $about = [$payment->documentNumber, SpokenAmount::of(DocumentBilling::outstanding($document), $payment->currency), RecordPaymentCommand::customer($document, self::CUSTOMER)];

        $this->question->ask($message, sprintf($text, ...[...$about, $message->body]), $actor, $key, $followsId);
    }

    public function note(RoomMessage $message): string
    {
        return $this->question->waits($message) ? self::NOTE : '';
    }
}
