<?php

namespace App\Domain\Assistant\Tools\FreeSlots;

use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;

/**
 * Kam by řemeslník k zákazníkovi jel, pro dojezdy u volných oken ({@see WindowTravel}): ověřené místo
 * realizace zakázky, ke které se zákazník na termín ptá. Zakázku určuje sdílené místo ({@see EnquiryOfTurn}):
 * jediná otevřená je ona, mezi víc vybírá model přes `job_id`. Kód mezi zakázkami nevybírá a adresu
 * nehádá; proč cíl není, řekne `reason`, aby Bára věděla, co s tím (doptat adresu, poslat `job_id`).
 *
 * Nic nezakládá ani nezapisuje, jen čte.
 */
final readonly class TravelDestination
{
    public const string NO_JOB = 'no_job';

    public const string MANY_JOBS = 'many_jobs';

    public const string NO_ADDRESS = 'no_address';

    public const string UNVERIFIED_ADDRESS = 'unverified_address';

    /** `job_id` od modelu, které mezi otevřenými zakázkami zákazníka není. */
    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Pošli job_id z open_jobs v kontextu nebo z list_open_jobs, nebo ho vynech.';

    /**
     * @param  string|null  $placeId  ověřené místo realizace
     * @param  self::NO_JOB|self::MANY_JOBS|self::NO_ADDRESS|self::UNVERIFIED_ADDRESS|null  $reason  proč místo není
     */
    private function __construct(public ?string $placeId, public ?string $reason) {}

    /** Cíl, nebo instruktivní důvod pro model, proč volání nejde (neznámý zákazník, cizí `job_id`). */
    public static function of(ToolRun $run, ?string $jobId): self|string
    {
        $job = EnquiryOfTurn::of($run, TurnKey::enquiry($run->idempotencyKey), $jobId);
        if ($job === EnquiryOfTurn::MANY_JOBS) {
            return new self(null, self::MANY_JOBS);
        }
        if (is_string($job)) {
            // Místnost bez člověka nic nepodrží, proto ani kalendář nedostane.
            return $job === EnquiryOfTurn::NOT_OPEN_JOB ? self::NOT_OPEN_JOB : FreeSlotsTool::NO_CUSTOMER;
        }
        $openJobId = $job->jobId;
        if ($openJobId === null) {
            return new self(null, self::NO_JOB);
        }
        $site = CompanyContext::run($run->turn->companyId, fn () => app(CustomerJobs::class)->ofPerson($job->customerId, $openJobId)?->site());

        return match (true) {
            $site === null => new self(null, self::NO_ADDRESS),
            $site->placeId === null => new self(null, self::UNVERIFIED_ADDRESS),
            default => new self($site->placeId, null),
        };
    }
}
