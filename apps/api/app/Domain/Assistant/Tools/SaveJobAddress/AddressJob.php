<?php

namespace App\Domain\Assistant\Tools\SaveJobAddress;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Jobs\Job;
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

    public const string NOT_OPEN_JOB = 'Zakázka není mezi otevřenými zakázkami zákazníka z místnosti. Nic se neuložilo; přečti je nástrojem list_open_jobs a pošli job_id odtud.';

    public const string MANY_JOBS = 'Zákazník má víc otevřených zakázek. Nic se neuložilo; přečti je nástrojem list_open_jobs a pošli job_id té, ke které adresa patří.';

    private function __construct(public ?string $jobId) {}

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
        $open = array_map(fn (Job $job) => $job->id, app(JobLookup::class)->forPerson($customerId));
        if ($jobId !== null) {
            return in_array(strtolower($jobId), $open, true) ? new self(strtolower($jobId)) : self::NOT_OPEN_JOB;
        }

        return count($open) > 1 ? self::MANY_JOBS : new self($open[0] ?? null);
    }
}
