<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff\Payment;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\SettleInvoiceReminderCommand;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;

/**
 * Volby karty „zákazník se ozval k platbě“ (#1522; zakladatel 22. 12. 2026: „Ano, jedna karta o platbě“): pole
 * `payment` v obsahu předání, které k tématu platby přidá modul tématu. Karta se podle tématu nevětví
 * ({@see HandoffContent}): když pole nese, nabídne tyhle tři volby, stejně jako u slevy volby s částkou. Volbu dá
 * řemeslník ťuknutím, nebo větou v rozhovoru, kterou Bára zapíše jako ťuknutí (`answer_card`; schválené znění
 * „(nebo věta)“).
 *
 * - `invoice`: jediná nezaplacená faktura zákazníka ve chvíli otázky (doklad, číslo, kolik zbývá, měna). `null`, když
 *   má nezaplacených víc nebo žádnou: kód nehádá, které se platba týká.
 *
 * Co odpověď udělá (zakladatel 22. 12. 2026: „Ano, zapsat úhradu“, „Odejde schválená“; 23. 12. 2026: „Ano, neodejde ve
 * všech třech případech“, „Den, kdy ťuknete“, „Připravit další připomínku na kartu“):
 * - „Zaplatil“ s fakturou zapíše úhradu částky, kterou karta ukázala, dnem odpovědi ({@see RecordPaymentCommand}; karta
 *   je souhlas). Když zbytek mezitím klesl, zápis odmítne akce a řemeslník se to dozví; když vzrostl (storno platby),
 *   zapíše se částka z karty jako částečná úhrada.
 * - „Nezaplatil, připomeň“ s fakturou pustí připomínku, kterou už dřív schválil a která neodešla; když žádná taková
 *   není (první už odešla, nebo v ní přestala platit částka), kód hned založí kartu s připomínkou ke schválení
 *   ({@see SettleInvoiceReminderCommand}).
 * - Každá jiná odpověď („Zatím nepřipomínat“, vlastní slova, volba na kartě bez faktury) čekající připomínku stáhne
 *   hned, ať o ní Bára netvrdí, že odejde (týž příkaz bez faktury). Po „Zaplatil“ s fakturou ji zastaví zapsaná úhrada.
 * Volby se poznají podle textu, který jim dal kód, ne podle jazyka; vlastní slova řemeslníka kód nečte.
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

    private const string REMIND_SAID = 'Řemeslník ví, co zákazník k platbě napsal, a rozhodl: zákazník nezaplatil a platba se mu má připomenout.';

    private const string REMIND_RELEASED = self::REMIND_SAID.' Připomínka, kterou už dřív schválil a která neodešla, se tím pustila a odejde sama. Další k ní nepřipravuj a řemeslníka se na ni znovu neptej.';

    /** Co se odpovědí stalo, ne pokyn: platí, i když kartu mezitím vyřídil (review #2218 k4 S1). */
    private const string REMIND_CARD = self::REMIND_SAID.' Připomínku k faktuře dostal na kartu ke schválení.';

    private const string REMIND_STALE = ' Dřívější připomínka ve frontě k odeslání se stáhla, protože v ní přestala platit částka; na kartě je jiná zpráva.';

    private const string REMIND_UNKNOWN = self::REMIND_SAID.' Připomínka, která čekala na odeslání, neodejde, protože u otázky nebyla jedna určitá faktura. Připrav připomínku k faktuře, které se to týká; když to nepoznáš, zeptej se řemeslníka, ke které.';

    private const string HOLD_MEANING = 'Řemeslník nechce zákazníkovi platbu zatím připomínat. Připomínka, která čekala na odeslání, neodejde. Novou nepřipravuj, dokud se nestane něco nového: uplyne termín, který zákazník slíbil, nebo si o ni řemeslník řekne.';

    /** Na co se karta ptá a co znamenají volby, jak to model dostane u odpovědi větou. TODO(#746): text bez evalu. */
    private const string QUESTION = 'Zákazník se ozval k platbě%s. Zaplatil: řemeslník potvrzuje, že zákazník zaplatil%s. Nezaplatil, připomeň: nezaplatil a má se mu platba připomenout. Zatím nepřipomínat: nezaplatil, ale připomínat se mu to zatím nemá. Když řemeslník řekne něco jiného (třeba že zaplatil jen část, nebo že mu zavolá sám), jsou to jeho vlastní slova; připomínka, která čekala na odeslání, pak neodejde.';

    /**
     * Tvar pole `payment`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    public static function shape(): array
    {
        return PayloadSchema::object(['invoice' => [...self::invoice(), 'type' => ['object', 'null']]]);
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
        if ($payment['invoice'] === null) {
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
     * Znění otázky pro model u odpovědi větou, nebo `null` u karty bez voleb platby.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah předání
     */
    public static function question(array $payload): ?string
    {
        if (self::options($payload) === []) {
            return null;
        }
        $invoice = self::invoiceOf($payload);

        return $invoice === null
            ? sprintf(self::QUESTION, '', '; úhrada se tím nezapíše, protože u otázky není jedna určitá faktura')
            : sprintf(self::QUESTION, " faktury {$invoice['number']}, zbývá ".SpokenAmount::of($invoice['outstanding'], $invoice['currency']), ' a úhrada celého zbytku se tím zapíše');
    }

    /**
     * Obsah předání pro model: kolik na faktuře zbývá, v korunách ({@see SpokenAmount}, měna je v něm); jinak beze změny.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah předání
     * @return array<string, mixed>
     */
    public static function forModel(array $payload): array
    {
        $invoice = self::options($payload) === [] ? null : self::invoiceOf($payload);

        return $invoice === null ? $payload : [...$payload, self::FIELD => ['invoice' => [
            'document_id' => $invoice['document_id'],
            'number' => $invoice['number'],
            'outstanding' => SpokenAmount::of($invoice['outstanding'], $invoice['currency']),
        ]]];
    }

    /**
     * Příkaz odpovědi, nebo `null` u karty bez voleb platby. Úhradu zapíše dnem odpovědi (`told_at` bez hodnoty).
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
                'told_at' => null,
                // Zpráva zákazníka, na kterou otázka vznikla: tatáž zpráva a doklad zapíšou úhradu jednou.
                'message_id' => $payload['last_input_id'],
            ]);
        }

        return new CommandCall(SettleInvoiceReminderCommand::NAME, ['document_id' => $option === self::REMIND ? $invoice['document_id'] ?? null : null]);
    }

    /**
     * Potřebuje Bára po odpovědi `$answer` nad zákazníkem přemýšlet? Ne, když volba všechno vyřídila sama: úhrada se
     * zapsala, schválená připomínka se pustila nebo má kartu ke schválení, nebo se nemá dít nic. Ano po
     * volbě na kartě bez faktury (zeptá se, ke které faktuře to patří) a po vlastních slovech.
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

        return $option === null || ($option !== self::HOLD && self::invoiceOf($payload) === null);
    }

    /**
     * Co volba rozhodla a co se tím stalo, jako fakt pro Báru; `null` u vlastních slov a u karty bez voleb platby.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>|null  $done  výsledek příkazu odpovědi; `null`, dokud není znám
     */
    public static function meaning(array $payload, array $answer, ?array $done): ?string
    {
        if (self::options($payload) === []) {
            return null;
        }
        $invoice = self::invoiceOf($payload);

        return match ($answer['option'] ?? null) {
            self::PAID => $invoice === null ? self::PAID_UNRECORDED : self::PAID_RECORDED,
            self::REMIND => match (true) {
                $invoice === null => self::REMIND_UNKNOWN,
                $done === null => self::REMIND_SAID,
                ($done[SettleInvoiceReminderCommand::RELEASED] ?? false) === true => self::REMIND_RELEASED,
                default => self::REMIND_CARD.(($done[SettleInvoiceReminderCommand::STOPPED] ?? 0) > 0 ? self::REMIND_STALE : ''),
            },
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
        return self::fieldOf($payload)['invoice'];
    }

    /**
     * @param  array<string, mixed>  $payload  ověřený obsah předání s polem `payment`
     * @return array{invoice: array{document_id: string, number: string, outstanding: int, currency: string}|null}
     */
    private static function fieldOf(array $payload): array
    {
        /** @var array{invoice: array{document_id: string, number: string, outstanding: int, currency: string}|null} validate() hlídá tvar */
        return $payload[self::FIELD];
    }
}
