<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\About;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobLookup;
use App\Domain\Rooms\InboundRouting\InboundRoutes;

/**
 * Zakázka, o které vlastní text Báry je (ADR 0051, scénáře 14 a 15, #2537). Zpráva bez záznamu se může týkat kterékoli
 * otevřené zakázky příjemce, takže ji drží i dohoda jen na jedné z nich; když se na to Bára řemeslníka zeptá, pošle zprávu
 * znovu s `job_id`. Je to jen návrh modelu: kód ověří, že zakázka patří někomu z lidí zprávy, a dohody se podle ní
 * uvolní, až ji řemeslník potvrdí na kartě. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): pole a texty pro model bez evalu.
 */
final readonly class MessageJob
{
    public const string FIELD = 'job_id';

    public const string DESCRIPTION = 'ID nebo adresa jobs/… zakázky, o které zpráva je, když to víš od řemeslníka (třeba když ses ho na to ptala). Jinak vynech.';

    public const string OTHER = 'Nic neodešlo: job_id není zakázka tohohle zákazníka. Pošli job_id jeho zakázky z search_records nebo get_record, nebo ho vynech.';

    public function __construct(private JobLookup $jobs, private InboundRoutes $routes) {}

    /** Zakázka z volání `$call` pro zprávu příjemci `$personId`, `null` bez ní, nebo proč to jeho zakázka není. */
    public function of(ToolCall $call, ?string $personId): string|ToolOutcome|null
    {
        if (! isset($call->input[self::FIELD])) {
            return null;
        }
        $job = JobPerson::jobId($call);

        return $job !== null && array_any($this->people($personId), fn (string $person): bool => JobCustomer::is($job, $person))
            ? $job : ToolOutcome::error(self::OTHER);
    }

    /** Otevřené zakázky, kterých se zpráva příjemci `$personId` týkat může, s jejich ID pro další volání. */
    public function choices(?string $personId): string
    {
        $jobs = array_merge(...array_map($this->jobs->forPerson(...), $this->people($personId)));

        return implode(', ', array_map(fn (Job $job): string => "„{$job->title}“ (".self::FIELD.": {$job->id})", $jobs));
    }

    /** @return list<string> příjemce a zákazníci, za které píše (#137) */
    private function people(?string $personId): array
    {
        return $personId === null ? [] : [$personId, ...$this->routes->customersOf($personId)];
    }
}
