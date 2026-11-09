<?php

namespace App\Domain\Assistant\Tools\SaveJobAddress;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Jobs\JobLookup;
use App\Domain\Rooms\RoomCustomer;

/**
 * Ke které zakázce adresa patří (zakladatel 9. 11. 2026 k #818: „Kód, chybějící založí“): zákazník
 * je zákazník místnosti tahu, nikdy argument modelu. Má-li jednu otevřenou zakázku, je to ona.
 * Má-li jich víc, vybírá Bára (`job_id`) a kód ověří, že je mezi jeho otevřenými. Nemá-li žádnou,
 * `jobId` je `null` a poptávku založí nástroj.
 */
final readonly class AddressJob
{
    public const string NO_CUSTOMER = 'Zákazník v místnosti není známý, adresu k zakázce uložit nejde. Nic se neuložilo; adresu si od něj vezme řemeslník.';

    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Nic se neuložilo; přečti je nástrojem list_open_jobs a pošli job_id odtud.';

    public const string MANY_JOBS = 'Zákazník má víc otevřených zakázek. Nic se neuložilo; přečti je nástrojem list_open_jobs a pošli job_id té, ke které adresa patří.';

    private function __construct(public ?string $jobId) {}

    /**
     * Zakázka, kterou volání určilo už před pádem tahu: obnova ji bere odtud, ne z dnešních zakázek
     * zákazníka, které se mezitím mohly změnit. `null` je poptávka, kterou volání samo založilo;
     * nástroj ji přehraje pod jejím klíčem.
     */
    public static function decided(?string $jobId): self
    {
        return new self($jobId);
    }

    /**
     * Zakázka pro adresu, nebo instruktivní důvod pro model, proč ji určit nejde. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     */
    public static function of(AssistantTurn $turn, ?string $jobId): self|string
    {
        $customerId = RoomCustomer::of($turn->subjectId);
        if ($customerId === null) {
            return self::NO_CUSTOMER;
        }
        if ($jobId !== null) {
            $chosen = app(CustomerJobs::class)->openId($customerId, $jobId);

            return $chosen === null ? self::NOT_OPEN_JOB : new self($chosen);
        }
        $open = app(JobLookup::class)->forPerson($customerId);

        return count($open) > 1 ? self::MANY_JOBS : new self(($open[0] ?? null)?->id);
    }
}
