<?php

namespace App\Domain\Assistant\Tools\RecordPayment;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\UserContext;

/**
 * Z volání `record_payment` ověřený vstup platby (#52 část B): doklad k úhradě zakázky, částka, okamžik a ID zprávy
 * řemeslníka, ze které platba pochází. Co neprojde, vrátí jako radu modelu: přeplatek se zeptá zpět, zakázka bez
 * dokladu nabídne fakturu (zakladatel 23. 11. 2026, #52). Volá se v kontextu firmy tahu.
 *
 * @phpstan-type PaymentInput array{document_id: string, amount: int|null, told_at: string, message_id: string}
 */
final class PaymentTarget
{
    public const string NOT_RECORDED = 'Platba se nezapsala: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_RECORDED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, ke které platba patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_DOCUMENT = self::NOT_RECORDED.'zakázka nemá vystavený doklad k úhradě a platba vždy patří k dokladu. Nabídni řemeslníkovi, že připravíš fakturu nebo zálohovou fakturu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PAID = self::NOT_RECORDED.'doklady zakázky jsou uhrazené, nic na nich nezbývá. Zeptej se řemeslníka, ke které práci platba patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_RECORDED.'zakázka má víc dokladů k úhradě: %s. Zeptej se řemeslníka, ke kterému platba patří, a pošli jeho document_number.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string OVERPAID = self::NOT_RECORDED.'částka je vyšší než zbytek dokladu (zbývá %s) a přeplatek se neeviduje. '
        .'Zeptej se řemeslníka, jestli zákazník zaplatil celou částku, nebo jen tenhle doklad, a zapiš jen to, co k dokladu patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string OWNER_ONLY = self::NOT_RECORDED.'platby zapisuje jen vlastník firmy. Řekni to a nic dalšího nezkoušej.';

    private const string REST = 'Na dokladu zbývá zaplatit %s.';

    private const string SETTLED = 'Doklad je uhrazený.';

    /** @return PaymentInput|ToolOutcome */
    public static function input(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $jobId = JobPerson::jobId($call);
        if ($jobId === null || ! Job::query()->whereKey($jobId)->exists()) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $document = self::document($jobId, $call->input['document_number'] ?? null);
        if (! $document instanceof Document) {
            return $document;
        }
        $amount = $call->input['amount'] ?? null;
        try {
            RecordManualPayment::allocatable($document, is_int($amount) ? $amount : null);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::refusal($rejection));
        }
        $message = self::message($run);

        return [
            'document_id' => $document->id,
            'amount' => is_int($amount) ? $amount : null,
            'told_at' => $message->created_at->utc()->toAtomString(),
            'message_id' => $message->id,
        ];
    }

    /**
     * Čeká už na subjektu karta téže platby z téže zprávy? Druhá by nic nepřidala: platbu zapíše jednou klíč ze zprávy.
     *
     * @param  PaymentInput  $input
     */
    public static function proposed(array $input, SubjectRef $subject): bool
    {
        return Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', RecordPaymentCommand::NAME)
            ->where('payload->command->input->message_id', $input['message_id'])
            ->where('payload->command->input->document_id', $input['document_id'])->get()
            ->contains(fn (Proposal $proposal) => data_get($proposal->payload, 'command.input.amount') === $input['amount']);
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

    /** Doklad k úhradě zakázky: jediný, nebo ten s číslem `$number`; jinak rada modelu. */
    private static function document(string $jobId, mixed $number): Document|ToolOutcome
    {
        $issued = array_values(Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED)->orderBy('issued_at')->orderBy('number')->get()->all());
        if ($issued === []) {
            return ToolOutcome::error(self::NO_DOCUMENT);
        }
        $states = DocumentBilling::states($issued, Company::current()->today());
        $open = array_values(array_filter($issued, fn (Document $document) => $states[$document->id]->isOpen()));
        $numbered = array_values(array_filter($open, fn (Document $document) => IssuedPayment::of($document)->documentNumber === $number));

        return match (true) {
            $open === [] => ToolOutcome::error(self::PAID),
            $numbered !== [] => $numbered[0],
            count($open) === 1 && ($number === null || $number === '') => $open[0],
            default => ToolOutcome::error(sprintf(self::WHICH, implode(', ', array_map(
                fn (Document $document) => sprintf('%s (zbývá %s)', IssuedPayment::of($document)->documentNumber, SpokenAmount::of(DocumentBilling::outstanding($document))),
                $open,
            )))),
        };
    }

    /** Zpráva řemeslníka, na kterou tah odpovídá: platba je z ní, i její čas. */
    private static function message(ToolRun $run): ConversationEntry
    {
        return UserContext::run(ConversationOwner::of($run->turn), fn (): ConversationEntry => ConversationEntry::query()->findOrFail($run->turn->lastInput()));
    }
}
