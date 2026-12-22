<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff\Payment;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReleaseInvoiceReminder\ReleaseInvoiceReminderCommand;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;

/**
 * Volby karty „zákazník se ozval k platbě“ (#1522; zakladatel 22. 12. 2026: „Ano, jedna karta o platbě“): pole
 * `payment` v obsahu předání, které k tématu platby přidá modul tématu. Karta se podle tématu nevětví
 * ({@see HandoffContent}): když pole nese, nabídne tyhle tři volby, stejně jako u slevy volby s částkou.
 *
 * - `said_at`: kdy to zákazník řekl (ISO 8601); tím dnem se zapíše úhrada.
 * - `invoice`: jediná nezaplacená faktura zákazníka ve chvíli otázky (doklad, číslo, kolik zbývá, měna). Chybí, když
 *   má nezaplacených víc nebo žádnou: kód nehádá, které se platba týká.
 *
 * Co volba udělá (zakladatel 22. 12. 2026: „Ano, zapsat úhradu“, „Odejde schválená“):
 * - „Zaplatil“ s fakturou zapíše úhradu částky, kterou karta ukázala ({@see RecordPaymentCommand}; karta je souhlas).
 *   Když se zbytek mezitím změnil, zápis odmítne akce a řemeslník se to dozví. Bez faktury se nezapíše nic.
 * - „Nezaplatil, připomeň“ pustí připomínku, kterou už dřív schválil a která neodešla ({@see ReleaseInvoiceReminderCommand}).
 * - „Zatím nepřipomínat“ nedělá nic; čekající připomínku zastaví přeověření před odesláním jako po každé odpovědi.
 * Volby se poznají podle textu, který jim dal kód, ne podle jazyka; vlastní slova řemeslníka kód nečte.
 *
 * TODO(#1522): volbu jde dát jen ťuknutím. Věta řemeslníka („jo zaplatil“) předání zavře přes `close_handoff` jako jeho
 * vlastní slova (zakladatel 8. 11. 2026 k #616), takže úhradu nezapíše ani připomínku nepustí; živě 22. 12. 2026 se Bára
 * po větě ptala znovu (0/2). Jestli má věta u otázky na platbu vybrat volbu, je rozhodnutí zakladatele.
 */
final class PaymentChoices
{
    /** Pole obsahu předání s volbami platby. */
    public const string FIELD = CustomerPaymentQuestions::FIELD;

    public const string PAID = 'Zaplatil';

    public const string REMIND = 'Nezaplatil, připomeň';

    public const string HOLD = 'Zatím nepřipomínat';

    private const array ALL = [self::PAID, self::REMIND, self::HOLD];

    /** Fakta pro Báru, co řemeslník volbou rozhodl a co se tím stalo. TODO(#746): texty pro model bez evalu. */
    private const string PAID_RECORDED = 'Řemeslník potvrdil, že zákazník fakturu zaplatil. Úhrada se zapisuje podle jeho odpovědi sama, ty ji nezapisuj. Připomínka platby, která čekala na odeslání, neodejde a další neposílej.';

    private const string PAID_UNRECORDED = 'Řemeslník potvrdil, že zákazník zaplatil. Úhrada se nezapsala, protože u otázky nebyla jedna určitá faktura: zeptej se řemeslníka, ke které platba patří. Připomínka platby, která čekala na odeslání, neodejde a další neposílej.';

    private const string REMIND_MEANING = 'Řemeslník řekl, že zákazník nezaplatil a máš mu platbu připomenout. Připomínka, kterou už dřív schválil a která neodešla, se tím znovu zařadila a odejde sama. Další k ní nepřipravuj a řemeslníka se na ni znovu neptej.';

    private const string HOLD_MEANING = 'Řemeslník nechce zákazníkovi platbu zatím připomínat. Připomínka, která čekala na odeslání, neodejde. Novou nepřipravuj, dokud se nestane něco nového: uplyne termín, který zákazník slíbil, nebo si o ni řemeslník řekne.';

    /**
     * Tvar pole `payment`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    public static function shape(): array
    {
        return PayloadSchema::object(['said_at' => PayloadSchema::DATE_TIME], ['invoice' => self::invoice()]);
    }

    /** @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false} */
    private static function invoice(): array
    {
        return PayloadSchema::object([
            'document_id' => PayloadSchema::ID,
            'number' => PayloadSchema::TEXT,
            'outstanding' => ['type' => 'integer', 'minimum' => 1],
            'currency' => PayloadSchema::TEXT,
        ]);
    }

    /**
     * Ověří pole `payment`, když ho obsah nese.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public static function validate(array $payload, string $code): void
    {
        if (! array_key_exists(self::FIELD, $payload)) {
            return;
        }
        $payment = PayloadFields::object($payload, self::FIELD, $code);
        PayloadSchema::only($payment, self::shape(), $code);
        PayloadFields::text($payment, 'said_at', $code);
        if (! array_key_exists('invoice', $payment)) {
            return;
        }
        $invoice = PayloadFields::object($payment, 'invoice', $code);
        PayloadSchema::only($invoice, self::invoice(), $code);
        PayloadFields::id($invoice, 'document_id', $code);
        PayloadFields::text($invoice, 'number', $code);
        PayloadFields::text($invoice, 'currency', $code);
        if (! is_int($invoice['outstanding']) || $invoice['outstanding'] < 1) {
            throw new Rejection($code, 'Zbytek faktury k úhradě je kladné celé číslo v haléřích.');
        }
    }

    /**
     * Volby, které karta nabídne: všechny tři, když obsah pole `payment` nese; jinak žádné.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public static function options(array $payload): array
    {
        return array_key_exists(self::FIELD, $payload) ? self::ALL : [];
    }

    /**
     * Je odpověď `$answer` jedna z voleb platby? Zákazníkovi se nepředává: je to rozhodnutí řemeslníka pro Báru.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function chosen(array $answer): bool
    {
        return in_array($answer['option'] ?? null, self::ALL, true);
    }

    /**
     * Příkaz volby, nebo `null`, když volba nic neprovádí.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah předání
     * @param  array<string, mixed>  $answer
     */
    public static function command(array $payload, array $answer): ?CommandCall
    {
        if (self::options($payload) === []) {
            return null;
        }
        $option = $answer['option'] ?? null;
        $invoice = self::invoiceOf($payload);
        if ($option === self::PAID && $invoice !== null) {
            return new CommandCall(RecordPaymentCommand::NAME, [
                'document_id' => $invoice['document_id'],
                'amount' => $invoice['outstanding'],
                'told_at' => self::fieldOf($payload)['said_at'],
                // Zpráva zákazníka, na kterou otázka vznikla: tatáž zpráva a doklad zapíšou úhradu jednou.
                'message_id' => $payload['last_input_id'],
            ]);
        }

        return $option === self::REMIND ? new CommandCall(ReleaseInvoiceReminderCommand::NAME, ['document_id' => $invoice['document_id'] ?? null]) : null;
    }

    /**
     * Potřebuje Bára po odpovědi `$answer` nad zákazníkem přemýšlet? Ne, když volba všechno vyřídila sama: úhrada se
     * zapsala, schválená připomínka se pustila, nebo se nemá dít nic. Živá zkouška 22. 12. 2026: myšlení po puštěné
     * připomínce se řemeslníka ptalo znovu. Ano po „Zaplatil“ bez faktury (zeptá se, ke které platba patří) a po
     * vlastních slovech. Volba, která se neprovedla, jde řemeslníkovi do rozhovoru jako každá neprovedená karta.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $answer
     */
    public static function wakesThinking(array $payload, array $answer): bool
    {
        if (self::options($payload) === []) {
            return false;
        }
        $option = $answer['option'] ?? null;

        return $option === null || ($option === self::PAID && self::invoiceOf($payload) === null);
    }

    /**
     * Co volba rozhodla a co se tím stalo, jako fakt pro Báru; `null` u vlastních slov a u karty bez voleb platby.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $answer
     */
    public static function meaning(array $payload, array $answer): ?string
    {
        if (self::options($payload) === []) {
            return null;
        }

        return match ($answer['option'] ?? null) {
            self::PAID => self::invoiceOf($payload) === null ? self::PAID_UNRECORDED : self::PAID_RECORDED,
            self::REMIND => self::REMIND_MEANING,
            self::HOLD => self::HOLD_MEANING,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload  ověřený obsah předání
     * @return array{document_id: string, number: string, outstanding: int, currency: string}|null
     */
    private static function invoiceOf(array $payload): ?array
    {
        return self::fieldOf($payload)['invoice'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $payload  ověřený obsah předání s polem `payment`
     * @return array{said_at: string, invoice?: array{document_id: string, number: string, outstanding: int, currency: string}}
     */
    private static function fieldOf(array $payload): array
    {
        /** @var array{said_at: string, invoice?: array{document_id: string, number: string, outstanding: int, currency: string}} validate() hlídá tvar */
        return $payload[self::FIELD];
    }
}
