<?php

namespace App\Domain\Assistant\Tools\RecordPayment;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\UserContext;
use Closure;

/**
 * Z volání `record_payment` ověřený vstup platby (#52 část B): doklad k úhradě zakázky, nebo zákazníka i bez zakázky
 * ({@see JobDocumentChoice::owner()}, #1904), částka, okamžik a ID zprávy řemeslníka, ze které platba pochází. Jen pro vlastníka: členovi nic z peněz neukáže („Finance jen majitel“). Co
 * neprojde, vrátí jako radu modelu: přeplatek se zeptá zpět, zakázka bez dokladu nabídne fakturu (zakladatel
 * 23. 11. 2026, #52). Volá se v kontextu firmy tahu.
 *
 * @phpstan-type PaymentInput array{document_id: string, amount: int|null, told_at: string, message_id: string}
 */
final class PaymentTarget
{
    public const string NOT_RECORDED = 'Platba se nezapsala: ';

    /** Pole schématu, která čte {@see self::said()}; sdílí je zápis platby v rozhovoru i z odpovědi na otázku myšlení (#1520). */
    public const string JOB_FIELD = '"job_id":{"type":["string","null"],"description":"ID zakázky, ke které platba patří (z výsledku hledání nebo kontextu); null, když doklad zakázku nemá."}';

    public const string PERSON_FIELD = '"person_id":{"type":["string","null"],"description":"ID nebo adresa zákazníka (people/…) z výsledku hledání, když job_id je null; nástroj projde všechny jeho doklady. Jinak null."}';

    public const string DOCUMENT_NUMBER_FIELD = '"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo dokladu, když je víc dokladů k úhradě; jinak null."}';

    /** Co je pole `amount`; jednotku doplní {@see MoneyInput::schema()}. TODO(#746): změna textu pro model bez evalu. */
    private const string AMOUNT_MEANING = 'Zaplacená částka, jak ji řekl řemeslník; null = zaplatil celý zbytek dokladu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_AMOUNT = self::NOT_RECORDED.MoneyInput::INVALID;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_RECORDED.JobPerson::NOT_FOUND;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OWNER = self::NOT_RECORDED.JobDocumentChoice::NO_OWNER;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_DOCUMENT = self::NOT_RECORDED.'vystavený doklad k úhradě tu není a platba vždy patří k dokladu. Nabídni řemeslníkovi, že připravíš fakturu nebo zálohovou fakturu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PAID = self::NOT_RECORDED.'vystavené doklady jsou uhrazené, nic na nich nezbývá. Zeptej se řemeslníka, ke které práci platba patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_RECORDED.'k úhradě je víc dokladů: %s. Zeptej se řemeslníka, ke kterému platba patří, a pošli jeho document_number.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNKNOWN = self::NOT_RECORDED.'doklad %s mezi doklady k úhradě není, k úhradě je: %s. Zeptej se řemeslníka, ke kterému platba patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string OVERPAID = self::NOT_RECORDED.'částka je vyšší než zbytek dokladu (zbývá %s) a přeplatek se neeviduje. '
        .'Zeptej se řemeslníka, jestli zákazník zaplatil celou částku, nebo jen tenhle doklad, a zapiš jen to, co k dokladu patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string OWNER_ONLY = self::NOT_RECORDED.'platby zapisuje jen vlastník firmy. Řekni, že platbu zapíše vlastník, a nic dalšího nezkoušej.';

    private const string REST = 'Na dokladu zbývá zaplatit %s.';

    private const string SETTLED = 'Doklad je uhrazený.';

    /** Pole schématu `amount`, které čte {@see self::said()}: částka, jak zní ({@see MoneyInput}, #2068), nebo `null`. */
    public static function amountField(): string
    {
        return MoneyInput::field('amount', self::AMOUNT_MEANING, nullable: true);
    }

    /**
     * Platba ze zprávy řemeslníka, na kterou tah odpovídá: okamžik i klíč platby jsou z ní.
     *
     * @return PaymentInput|ToolOutcome
     */
    public static function input(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        return self::said($call, $run, function () use ($run): array {
            $message = self::message($run);

            return ['told_at' => $message->created_at->utc()->toAtomString(), 'message_id' => $message->id];
        });
    }

    /**
     * Platba z místa, kde to řemeslník řekl (`$said`: kdy a ID zprávy nebo jeho odpovědi na kartu, #1520); totéž
     * ověření dokladu a částky pro rozhovor i odpověď na otázku myšlení.
     *
     * @param  Closure(): array{told_at: string, message_id: string}  $said
     * @return PaymentInput|ToolOutcome
     */
    public static function said(ToolCall $call, ToolRun $run, Closure $said): array|ToolOutcome
    {
        // Finance jen majitel (zakladatel 9. 11. 2026): člen nedostane kartu ani radu s částkou nebo čísly dokladů.
        if (! CompanyRoles::ownerActs($run->actor())) {
            return ToolOutcome::error(self::OWNER_ONLY);
        }
        $owner = JobDocumentChoice::owner($call, $run->turn, self::NO_JOB, self::NO_OWNER);
        if ($owner instanceof ToolOutcome) {
            return $owner;
        }
        $document = self::document($owner, JobDocumentChoice::reachable($owner, $call), $call->input['document_number'] ?? null);
        if (! $document instanceof Document) {
            return $document;
        }
        $amount = self::amount($call->input);
        if ($amount instanceof ToolOutcome) {
            return $amount;
        }
        try {
            RecordManualPayment::allocatable($document, $amount);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::refusal($rejection));
        }

        return ['document_id' => $document->id, 'amount' => $amount, ...$said()];
    }

    /** Rada modelu k odmítnutí platby. */
    public static function refusal(Rejection $rejection): string
    {
        $outstanding = $rejection->data['outstanding'] ?? null;

        return match ($rejection->reasonCode) {
            'allocation_exceeds_document' => sprintf(self::OVERPAID, is_int($outstanding) ? SpokenAmount::of($outstanding) : '?'),
            'nothing_to_pay' => self::PAID,
            'money_owner_only' => self::OWNER_ONLY,
            default => self::NOT_RECORDED.$rejection->getMessage(),
        };
    }

    /**
     * Co po zápisu zbývá, z dat výsledku akce.
     *
     * @param  array<string, mixed>  $data
     */
    public static function recorded(array $data): string
    {
        $outstanding = $data['outstanding'] ?? null;

        return is_int($outstanding) && $outstanding > 0 ? sprintf(self::REST, SpokenAmount::of($outstanding)) : self::SETTLED;
    }

    /**
     * Doklad k úhradě z vystavených dokladů `$issued` zakázky nebo zákazníka ({@see JobDocumentChoice::reachable()}):
     * jediný, nebo ten s číslem `$number`; jinak rada modelu.
     *
     * @param  list<Document>  $issued
     */
    private static function document(Job|Person $owner, array $issued, mixed $number): Document|ToolOutcome
    {
        if ($issued === []) {
            return ToolOutcome::error(JobDocumentChoice::withHint(self::NO_DOCUMENT, $owner));
        }
        $states = DocumentBilling::states($issued, Company::current()->today());
        $open = array_values(array_filter($issued, fn (Document $document) => $states[$document->id]->isOpen()));
        if ($open === []) {
            return ToolOutcome::error(self::PAID);
        }
        $listed = implode(', ', array_map(
            fn (Document $document) => sprintf('%s (zbývá %s)', IssuedPayment::of($document)->documentNumber, SpokenAmount::of(DocumentBilling::outstanding($document))),
            $open,
        ));

        return JobDocumentChoice::pick($open, $number) ?? ToolOutcome::error(JobDocumentChoice::named($number)
            ? sprintf(self::UNKNOWN, is_scalar($number) ? (string) $number : '?', $listed)
            : sprintf(self::WHICH, $listed));
    }

    /**
     * Haléře zaplacené částky; `null` jen výslovně poslané (celý zbytek dokladu). Co nejde převést, nebo chybí, je rada
     * modelu, nikdy `null`: to by tiše zapsalo celý zbytek (#2068). Text místo čísla a chybějící pole zastaví už
     * kontrola schématu v bráně ({@see ToolInputStep}); tady je pojistka pro volání mimo ni.
     *
     * @param  array<string, mixed>  $input
     */
    private static function amount(array $input): int|null|ToolOutcome
    {
        if (! array_key_exists('amount', $input)) {
            return ToolOutcome::error(self::INVALID_AMOUNT);
        }
        if ($input['amount'] === null) {
            return null;
        }

        return MoneyInput::minorUnits($input['amount']) ?? ToolOutcome::error(self::INVALID_AMOUNT);
    }

    /** Zpráva řemeslníka, na kterou tah odpovídá: platba je z ní, i její čas. */
    private static function message(ToolRun $run): ConversationEntry
    {
        return UserContext::run(ConversationOwner::of($run->turn), fn (): ConversationEntry => ConversationEntry::query()->findOrFail($run->turn->lastInput()));
    }
}
