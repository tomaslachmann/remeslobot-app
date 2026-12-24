<?php

namespace App\Domain\Assistant\Tools\JobDocuments;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Vystavený doklad z volání nástroje řemeslníka: čí doklady ({@see owner()}: zakázka z `job_id`, jinak zákazník
 * z `person_id` se všemi svými doklady, i bez zakázky, #1904), z kandidátů ten s číslem `document_number`, nebo jediný,
 * když číslo chybí. Sdílí ho zápis platby, storno platby a dobropis (review #1441 S1). Které doklady jsou kandidáti
 * (k úhradě, faktury) a co z toho říct modelu, rozhoduje nástroj. Volá se ve firmě tahu.
 */
final class JobDocumentChoice
{
    /**
     * Konec věty pro model, když volání neurčí zakázku ani zákazníka; nástroj před ni dá svůj začátek věty.
     *
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_OWNER = 'nevím, čí doklad. Pošli job_id zakázky, a když doklad zakázku nemá, person_id zákazníka; obojí najdeš přes search_records.';

    /**
     * Věta za radou „doklad tu není“, když vlastníkem je zakázka: otevřená faktura může být na zákazníka bez zakázky
     * a bez věty by model nabídl novou fakturu (dvojí fakturace). Za jednou radou nástroje ji lepí {@see withHint()}.
     *
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string PERSON_HINT = ' Má-li zákazník doklad bez zakázky, zavolej znovu s job_id null a jeho person_id.';

    /**
     * Doklady vymazaného zákazníka (#297): Bára je sama nehledá, pracuje jen s tím, který řemeslník jmenoval číslem.
     *
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string ERASED = 'Nic se nezapsalo ani nenavrhlo: zákazník má vymazané osobní údaje a jeho doklady sama nehledáš. Zeptej se řemeslníka na číslo dokladu a pošli ho v document_number; na jméno ani kontakt se neptej.';

    /**
     * Čí doklady volání myslí ({@see identified()}). U vymazaného zákazníka jen s číslem jeho vystaveného dokladu, jinak
     * rada {@see ERASED}: žádný výpis čísel ani výběr jediného dokladu.
     */
    public static function owner(ToolCall $call, AssistantTurn $turn, string $noJob, string $noOwner): Job|Person|ToolOutcome
    {
        $owner = self::identified($call, $turn, $noJob, $noOwner);
        if ($owner instanceof ToolOutcome || ! ErasedCustomerDocuments::ownedBy($owner)) {
            return $owner;
        }
        $number = $call->input['document_number'] ?? null;

        return self::named($number) && self::pick(self::issuedOf($owner), $number) !== null ? $owner : ToolOutcome::error(self::ERASED);
    }

    /**
     * Čí doklady volání myslí: zakázka z `job_id` (vyplněné `job_id`, které zakázku neurčí, je `$noJob`, ne přechod na
     * zákazníka, jako u {@see JobOrCustomer}), jinak zákazník z `person_id`, jinak `$noOwner`. Staré ID sloučeného
     * člověka vede na výsledného ({@see PersonTargets::byId()}) a ten má po sloučení i jeho doklady (#1882).
     */
    private static function identified(ToolCall $call, AssistantTurn $turn, string $noJob, string $noOwner): Job|Person|ToolOutcome
    {
        $given = $call->input['job_id'] ?? null;
        if (is_string($given) && trim($given) !== '') {
            $jobId = JobPerson::knownJobId($call, $turn);

            return $jobId === null ? ToolOutcome::error($noJob) : Job::query()->findOrFail($jobId);
        }

        return PersonTargets::byId($call) ?? ToolOutcome::error($noOwner);
    }

    /**
     * Zákazník dokladů z volání pro bránu ({@see TurnTool::person()}): zákazník zakázky,
     * nebo člověk z `person_id`; nikdy jiný argument modelu. Strop dohod tak platí pro zákazníka dokladu.
     */
    public static function customer(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($call, $turn): ?string {
            $owner = self::identified($call, $turn, '', '');

            if ($owner instanceof ToolOutcome) {
                return null;
            }

            return $owner instanceof Job ? $owner->customer_person_id : $owner->id;
        });
    }

    /** Rada nástroje „doklad tu není“; u zakázky s větou {@see PERSON_HINT}, u zákazníka bez ní (ten už prošel všechny doklady). */
    public static function withHint(string $advice, Job|Person $owner): string
    {
        return $owner instanceof Job ? $advice.self::PERSON_HINT : $advice;
    }

    /**
     * Doklady vlastníka: zakázky, nebo zákazníka ({@see CustomerDocuments}, jeho zakázky i doklady na něj bez zakázky).
     *
     * @return Builder<Document>
     */
    public static function of(Job|Person $owner): Builder
    {
        return $owner instanceof Job ? Document::query()->where('job_id', $owner->id) : CustomerDocuments::of(Document::query(), $owner->id);
    }

    /**
     * Vystavené doklady zakázky v pořadí vystavení, jen typu `$type`, když je dán.
     *
     * @return list<Document>
     */
    public static function issued(string $jobId, ?string $type = null): array
    {
        return self::ordered(Document::query()->where('job_id', $jobId), $type);
    }

    /**
     * Vystavené doklady vlastníka ({@see of()}) v pořadí vystavení, jen typu `$type`, když je dán.
     *
     * @return list<Document>
     */
    public static function issuedOf(Job|Person $owner, ?string $type = null): array
    {
        return self::ordered(self::of($owner), $type);
    }

    /**
     * Vystavené doklady, se kterými volání smí pracovat ({@see issuedOf()}): u vymazaného zákazníka jen doklad, který
     * řemeslník jmenoval číslem (#297, {@see owner()}), takže rada nástroje nevypíše čísla, zbytky ani platby jeho
     * dalších dokladů.
     *
     * @return list<Document>
     */
    public static function reachable(Job|Person $owner, ToolCall $call, ?string $type = null): array
    {
        $issued = self::issuedOf($owner, $type);
        if (! ErasedCustomerDocuments::ownedBy($owner)) {
            return $issued;
        }
        $number = $call->input['document_number'] ?? null;

        return array_values(array_filter($issued, fn (Document $document) => IssuedPayment::of($document)->documentNumber === $number));
    }

    /**
     * @param  Builder<Document>  $documents
     * @return list<Document>
     */
    private static function ordered(Builder $documents, ?string $type): array
    {
        $documents->where('state', Document::ISSUED);
        if ($type !== null) {
            $documents->where('doc_type', $type);
        }

        return array_values($documents->orderBy('issued_at')->orderBy('number')->get()->all());
    }

    /**
     * Z kandidátů doklad s číslem `$number`, nebo jediný kandidát, když číslo chybí; jinak `null`. Bez čísla se pak
     * nástroj zeptá, který doklad; s číslem, které mezi kandidáty není ({@see named()}), řekne, že takový není.
     *
     * @param  list<Document>  $candidates
     */
    public static function pick(array $candidates, mixed $number): ?Document
    {
        if (! self::named($number)) {
            return count($candidates) === 1 ? $candidates[0] : null;
        }
        foreach ($candidates as $document) {
            if (IssuedPayment::of($document)->documentNumber === $number) {
                return $document;
            }
        }

        return null;
    }

    /** Poslal model číslo dokladu? */
    public static function named(mixed $number): bool
    {
        return $number !== null && $number !== '';
    }
}
