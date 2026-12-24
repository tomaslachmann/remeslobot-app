<?php

namespace App\Domain\Assistant\Tools\ReversePayment;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Kterou platbu z volání `reverse_payment` stornovat (#52 část C): platné (nestornované) platby na vystavených
 * dokladech zakázky, nebo zákazníka i bez zakázky ({@see JobDocumentChoice::owner()}, #1904), případně jen dokladu
 * s číslem. Jediná, nebo ta s `payment_id`; jinak se Bára zeptá s výpisem plateb. Kterou platbu řemeslník myslí,
 * pozná model; kód jen ověří, že na dokladech je. Výpis `WHICH` je chyba, která nese data: paměť nástrojů (#1660) ji
 * uloží i se vstupem (`job_id`, `person_id`), takže v další zprávě („ta pětistovka“) Bára pošle `payment_id` i vlastníka z ní. Id z paměti je jen adresa; neplatné vrátí `GONE`.
 * Volá se v kontextu firmy tahu.
 */
final class ReversalTarget
{
    public const string NOT_REVERSED = 'Storno se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_REVERSED.JobPerson::NOT_FOUND;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OWNER = self::NOT_REVERSED.JobDocumentChoice::NO_OWNER;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NONE = self::NOT_REVERSED.'na vystavených dokladech není žádná platná platba, kterou by šlo stornovat. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_REVERSED.'platné platby: %s. Zeptej se řemeslníka, kterou myslí, a pošli její payment_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string GONE = self::NOT_REVERSED.'platba %s mezi platnými platbami není (mohla být mezitím stornovaná, nebo patří k jinému dokladu). Platné platby: %s. Zeptej se řemeslníka, kterou myslí, a pošli její payment_id.';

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
        $owner = JobDocumentChoice::owner($call, $run->turn, self::NO_JOB, self::NO_OWNER);
        if ($owner instanceof ToolOutcome) {
            return $owner;
        }
        $all = self::active(JobDocumentChoice::reachable($owner, $call));
        $wanted = $call->input['payment_id'] ?? null;
        $named = is_string($wanted) && $wanted !== '';
        // `payment_id` je přesná adresa a má přednost před číslem dokladu (review #1680 L1).
        $chosen = array_values(array_filter($all, fn (object $payment) => $named && strtolower($wanted) === $payment->id));
        $number = $call->input['document_number'] ?? null;
        $payments = array_values(array_filter($all, fn (object $payment) => $number === null || $number === '' || $payment->number === $number));
        // Číslo dokladu bez platby u vlastníka: výpis všech jejích plateb, ne „žádná platba není“ (review #1438 L1).
        $unmatched = $payments === [] && is_string($number) && $number !== '';
        $payments = $unmatched ? $all : $payments;

        return match (true) {
            $chosen !== [] => $chosen[0]->id,
            $payments === [] => ToolOutcome::error(JobDocumentChoice::withHint(self::NONE, $owner)),
            // `payment_id` z paměti nebo z výpisu, která mezi platnými platbami vlastníka není (#1665): výpis všech jeho plateb.
            $named => ToolOutcome::error(sprintf(self::GONE, $wanted, self::listed($all))),
            ! $unmatched && count($payments) === 1 && ($wanted === null || $wanted === '') => $payments[0]->id,
            default => ToolOutcome::error(sprintf(self::WHICH, self::listed($payments))),
        };
    }

    /**
     * Platby jako výpis pro model: id, částka, den platby a doklad.
     *
     * @param  list<object{id: string, amount: int|string, paid_on: string, number: string}>  $payments
     */
    private static function listed(array $payments): string
    {
        return implode('; ', array_map(
            fn (object $payment) => sprintf(self::LINE, $payment->id, SpokenAmount::of((int) $payment->amount), $payment->paid_on, $payment->number),
            $payments,
        ));
    }

    /**
     * Platné platby na vystavených dokladech `$issued` zakázky nebo zákazníka ({@see JobDocumentChoice::reachable()}),
     * od nejstarší.
     *
     * @param  list<Document>  $issued
     * @return list<object{id: string, amount: int|string, paid_on: string, number: string}>
     */
    private static function active(array $issued): array
    {
        $documents = collect($issued)->mapWithKeys(fn (Document $document) => [$document->id => IssuedPayment::of($document)->documentNumber]);
        $rows = ActiveAllocations::query()->whereIn('a.document_id', $documents->keys()->all())
            ->orderBy('p.told_at')->orderBy('p.id')->get(['p.id', 'p.amount', 'p.paid_on', 'a.document_id']);

        /** @var list<object{id: string, amount: int|string, paid_on: string, number: string}> */
        return array_values($rows->map(fn (object $row) => (object) ['id' => $row->id, 'amount' => $row->amount, 'paid_on' => $row->paid_on, 'number' => $documents[$row->document_id]])->all());
    }
}
