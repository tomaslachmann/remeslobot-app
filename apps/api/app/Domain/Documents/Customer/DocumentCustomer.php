<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník dokladu (CONTEXT: Doklad, Odběratel): jediné místo, které ho z dokladu odvozuje (#1878). Načítá se ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final class DocumentCustomer
{
    /**
     * ID člověka, který je zákazníkem dokladu `$document`: zákazník zakázky dokladu, a doklad bez zakázky přímo svůj
     * člověk (ADR 0002, #1884). Vyplněné je právě jedno z obou, hlídá to CHECK `documents_customer_check`.
     *
     * @throws ModelNotFoundException zakázka nebo člověk ve firmě není
     */
    public static function of(Document $document): string
    {
        return self::ofMany([$document])[$document->id];
    }

    /**
     * Čeho se doklad týká pro dohody: jeho zakázky, a doklad bez zakázky přímo jeho člověka.
     *
     * @throws ModelNotFoundException člověk ve firmě není
     */
    public static function subject(Document $document): EntityRef
    {
        return $document->job_id !== null ? Job::ref($document->job_id) : Person::ref(self::of($document));
    }

    /**
     * Zamkne zákazníka dokladu `$document` a jeho zakázku sdíleně pro zápis volného textu do dokladu; vymazaného odmítne
     * `person_erased` (#1570). Volá se před zámkem dokladu, jako u výmazu (člověk, zakázka, doklad).
     *
     * @throws Rejection
     */
    public static function shareForText(Document $document): void
    {
        if ($document->job_id !== null) {
            JobCustomer::shareForText($document->job_id);
        } else {
            UnmergedPerson::refuseErased(UnmergedPerson::shareCurrent((string) $document->person_id));
        }
    }

    /**
     * Zákazníci víc dokladů naráz (výpis stránky): dva dotazy místo jednoho až dvou na doklad. Jediná logika, nad
     * kterou stojí i {@see self::of()}.
     *
     * @param  iterable<Document>  $documents
     * @return array<string, string> ID člověka podle ID dokladu
     *
     * @throws ModelNotFoundException zakázka nebo člověk ve firmě není
     */
    public static function ofMany(iterable $documents): array
    {
        $jobIds = [];
        $personIds = [];
        foreach ($documents as $document) {
            if ($document->job_id === null) {
                $personIds[(string) $document->person_id] = true;
            } else {
                $jobIds[$document->job_id] = true;
            }
        }
        /** @var array<string, string> $jobCustomers */
        $jobCustomers = $jobIds === [] ? [] : Job::query()->whereIn('id', array_keys($jobIds))->pluck('customer_person_id', 'id')->all();
        /** @var array<string, string> $people */
        $people = $personIds === [] ? [] : Person::query()->whereIn('id', array_keys($personIds))->pluck('id', 'id')->all();

        $customers = [];
        foreach ($documents as $document) {
            $customers[$document->id] = $document->job_id === null
                ? $people[(string) $document->person_id] ?? throw (new ModelNotFoundException)->setModel(Person::class, [(string) $document->person_id])
                : $jobCustomers[$document->job_id] ?? throw (new ModelNotFoundException)->setModel(Job::class, [$document->job_id]);
        }

        return $customers;
    }
}
