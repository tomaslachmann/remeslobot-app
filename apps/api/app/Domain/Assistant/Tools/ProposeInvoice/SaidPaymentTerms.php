<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceTerms;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\CustomerPaymentTerms;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Platební podmínky z volání `propose_invoice` (#1513, nástroj na entitu: zakladatel 9. 12. 2026 „Nástroj na entitu
 * (Doporučeno)“). Co model pošle (věta řemeslníka nebo paměť), platí. Pole `null` doplní kód: napřed podmínky čekající
 * karty téhož konceptu (úprava položek splatnost nevrátí), pak poslední vystavená faktura zákazníka
 * ({@see CustomerPaymentTerms}), jinak 14 dní převodem a výchozí účet firmy. Účet z poslední faktury se nebere.
 *
 * Podmínky se ověří dřív, než nástroj cokoli zapíše ({@see PaymentTerms::resolve()}): lhůta 0–365 dní, účet firmy,
 * který neodebrala. Převod bez účtu chybou není: karta pak nevznikne a Bára dostane důvod ({@see InvoiceCards}).
 */
final readonly class SaidPaymentTerms
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FROM_LAST_INVOICE = ' Lhůtu a způsob platby, které řemeslník neřekl, jsem vzala z poslední faktury zákazníka (due_days %d, payment_method %s); řekni mu to.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNKNOWN_ACCOUNT = 'bank_account_id není účet firmy; vezmi ID z list_bank_accounts, nebo pošli null.';

    private const string CODE = 'invalid_payload';

    public function __construct(public InvoiceTerms $terms, public bool $fromLastInvoice) {}

    /**
     * Podmínky volání `$call` nad čekajícím konceptem `$draft` (`null` = koncept teprve vznikne) zákazníka
     * `$customerId`. Čte ve firmě z kontextu volajícího.
     *
     * @throws Rejection `invalid_due_term`, `bank_account_removed`, `invalid_payload` (cizí, neznámý nebo neplatný účet)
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
        self::check($terms);

        return new self($terms, $last !== null);
    }

    /** Věta pro model, když část podmínek přišla z poslední faktury zákazníka; jinak prázdná. */
    public function sentence(): string
    {
        return $this->fromLastInvoice ? sprintf(self::FROM_LAST_INVOICE, $this->terms->dueDays, $this->terms->method->value) : '';
    }

    /** @throws Rejection */
    private static function check(InvoiceTerms $terms): void
    {
        if ($terms->bankAccountId !== null && ! Str::isUuid($terms->bankAccountId)) {
            throw new Rejection(self::CODE, self::UNKNOWN_ACCOUNT);
        }
        try {
            PaymentTerms::resolve($terms->method, $terms->dueDays, $terms->bankAccountId);
        } catch (ModelNotFoundException) {
            throw new Rejection(self::CODE, self::UNKNOWN_ACCOUNT);
        } catch (Rejection $rejection) {
            // Převod bez účtu firmy je důvod karty, ne chyba volání ({@see InvoiceCards}).
            if ($rejection->reasonCode !== PaymentTerms::BANK_ACCOUNT_REQUIRED) {
                throw $rejection;
            }
        }
    }
}
