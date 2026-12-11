<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceTerms;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\CustomerPaymentTerms;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Platební podmínky z volání `propose_invoice` (#1513, nástroj na entitu: zakladatel 9. 12. 2026 „Nástroj na entitu
 * (Doporučeno)“). Co model pošle (věta řemeslníka nebo paměť), platí. Pole `null` doplní kód: napřed podmínky čekající
 * karty téhož konceptu (úprava položek splatnost nevrátí), pak poslední vystavená faktura zákazníka
 * ({@see CustomerPaymentTerms}), jinak 14 dní převodem a výchozí účet firmy. Účet z poslední faktury se nebere. Co
 * kód doplnil bez karty, nese `$filled`: u zákazníka s dohodami se podle toho Bára napřed zeptá dohod
 * ({@see AgreedPaymentTerms}, #1876).
 *
 * Podmínky se ověří dřív, než nástroj cokoli zapíše, touž funkcí jako karta ({@see InvoiceCardInput::terms()}): lhůta
 * 0–365 dní, účet firmy, který neodebrala. Převod bez účtu chybou není: karta pak nevznikne a Bára dostane důvod
 * ({@see InvoiceCards}).
 */
final readonly class SaidPaymentTerms
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FROM_LAST_INVOICE = ' Co řemeslník neřekl, jsem vzala z poslední faktury zákazníka: %s; řekni mu to.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNKNOWN_ACCOUNT = 'bank_account_id není účet firmy; vezmi ID z list_bank_accounts, nebo pošli null.';

    /**
     * @param  list<string>  $filled  pole, která model nepošle a čekající karta nenese, s hodnotou od kódu („due_days 7“)
     * @param  bool  $fromLastInvoice  hodnoty `$filled` jsou z poslední faktury zákazníka, ne výchozí
     */
    public function __construct(public InvoiceTerms $terms, public array $filled, public bool $fromLastInvoice) {}

    /**
     * Podmínky volání `$call` nad čekajícím konceptem `$draft` (`null` = koncept teprve vznikne) zákazníka
     * `$customerId`. Čte ve firmě z kontextu volajícího.
     *
     * @throws Rejection `invalid_due_term`, `bank_account_removed`, `invalid_payload` (cizí, neznámý nebo neplatný účet;
     *                   {@see InvoiceCardInput::terms()})
     */
    public static function of(ToolCall $call, SubjectRef $subject, ?Document $draft, string $customerId): self
    {
        $days = $call->input['due_days'] ?? null;
        $days = is_int($days) ? $days : null;
        $method = $call->input['payment_method'] ?? null;
        $method = is_string($method) ? PaymentMethod::tryFrom($method) : null;
        $account = $call->input['bank_account_id'] ?? null;
        $account = is_string($account) ? $account : null;
        $card = $draft === null ? null : InvoiceTerms::ofCard(data_get(CommandCards::pending($subject, IssueInvoiceCommand::NAME, ['document_id' => [$draft->id]])->last()?->payload, 'command.input'));
        $last = $card === null && ($days === null || $method === null) ? CustomerPaymentTerms::lastInvoice($customerId) : null;
        $defaults = new InvoiceTerms;
        $terms = new InvoiceTerms(
            $method ?? $card->method ?? $last['method'] ?? $defaults->method,
            $days ?? $card->dueDays ?? $last['due_days'] ?? $defaults->dueDays,
            $account ?? $card?->bankAccountId,
        );
        InvoiceCardInput::terms($terms->method, $terms->dueDays, $terms->bankAccountId, self::UNKNOWN_ACCOUNT);
        $filled = $card !== null ? [] : array_values(array_filter([
            $days === null ? 'due_days '.$terms->dueDays : null,
            $method === null ? 'payment_method '.$terms->method->value : null,
        ]));

        return new self($terms, $filled, $last !== null);
    }

    /** Věta pro model, která jmenuje jen pole z poslední faktury zákazníka; bez nich prázdná. */
    public function sentence(): string
    {
        return $this->fromLastInvoice && $this->filled !== [] ? sprintf(self::FROM_LAST_INVOICE, implode(', ', $this->filled)) : '';
    }
}
