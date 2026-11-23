<?php

namespace App\Domain\Assistant\Tools\ReversePayment;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Kterou platbu zakázky z volání `reverse_payment` stornovat (#52 část C): platné (nestornované) platby na
 * vystavených dokladech zakázky, případně jen dokladu s číslem. Jediná, nebo ta s `payment_id`; jinak se Bára
 * zeptá s výpisem plateb. Kterou platbu řemeslník myslí, pozná model; kód jen ověří, že na zakázce je.
 * Volá se v kontextu firmy tahu.
 */
final class ReversalTarget
{
    public const string NOT_REVERSED = 'Storno se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_REVERSED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, ke které platba patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NONE = self::NOT_REVERSED.'na zakázce není žádná platná platba, kterou by šlo stornovat. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_REVERSED.'na zakázce je víc plateb: %s. Zeptej se řemeslníka, kterou myslí, a pošli její payment_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string OWNER_ONLY = self::NOT_REVERSED.'platby spravuje jen vlastník firmy. Řekni, že storno udělá vlastník, a nic dalšího nezkoušej.';

    private const string LINE = '%s: %s zaplaceno %s k dokladu %s';

    /** ID platby ke stornu, nebo rada modelu. */
    public static function payment(ToolCall $call, ToolRun $run): string|ToolOutcome
    {
        // Finance jen majitel (zakladatel 9. 11. 2026): člen nedostane výpis plateb ani kartu.
        if (! CompanyRoles::ownerActs($run->actor())) {
            return ToolOutcome::error(self::OWNER_ONLY);
        }
        $jobId = JobPerson::jobId($call);
        if ($jobId === null || ! Job::query()->whereKey($jobId)->exists()) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $payments = self::active($jobId, $call->input['document_number'] ?? null);
        $wanted = $call->input['payment_id'] ?? null;
        $chosen = array_values(array_filter($payments, fn (object $payment) => is_string($wanted) && strtolower($wanted) === $payment->id));

        return match (true) {
            $payments === [] => ToolOutcome::error(self::NONE),
            $chosen !== [] => $chosen[0]->id,
            count($payments) === 1 && ($wanted === null || $wanted === '') => $payments[0]->id,
            default => ToolOutcome::error(sprintf(self::WHICH, implode('; ', array_map(
                fn (object $payment) => sprintf(self::LINE, $payment->id, SpokenAmount::of((int) $payment->amount), $payment->paid_on, $payment->number),
                $payments,
            )))),
        };
    }

    /** Čeká už na subjektu karta storna téže platby? */
    public static function proposed(string $paymentId, SubjectRef $subject): bool
    {
        return Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', ReversePaymentCommand::NAME)
            ->where('payload->command->input->payment_id', $paymentId)->exists();
    }

    /**
     * Platné platby na vystavených dokladech zakázky (s číslem `$number` jen toho dokladu), od nejstarší.
     *
     * @return list<object{id: string, amount: int|string, paid_on: string, number: string}>
     */
    private static function active(string $jobId, mixed $number): array
    {
        $documents = Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED)->get()
            ->mapWithKeys(fn (Document $document) => [$document->id => IssuedPayment::of($document)->documentNumber])
            ->filter(fn (string $documentNumber) => $number === null || $number === '' || $documentNumber === $number);
        $rows = ActiveAllocations::query()->whereIn('a.document_id', $documents->keys()->all())
            ->orderBy('p.told_at')->orderBy('p.id')->get(['p.id', 'p.amount', 'p.paid_on', 'a.document_id']);

        return array_values($rows->map(fn (object $row) => (object) ['id' => $row->id, 'amount' => $row->amount, 'paid_on' => $row->paid_on, 'number' => $documents[$row->document_id]])->all());
    }
}
