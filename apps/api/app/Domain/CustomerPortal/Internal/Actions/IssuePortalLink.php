<?php

namespace App\Domain\CustomerPortal\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\CustomerPortal\Events\PortalLinkIssued;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Založí odkaz do portálu zakázky pro jejího zákazníka nebo kontaktní osobu. Nese jen otisk
 * tokenu: token vyrábí a vrací jen {@see PortalLinks::issue()}, proto je akce vnitřní. Odkaz dává
 * přístup k zakázce, takže ho zákazník sám nezaloží (ani přes text zprávy) a parťák ho bez
 * povolené oblasti jen navrhne. Jiný člověk než zákazník nebo kontaktní osoba zakázky je
 * odmítnutí, člověk nebo zakázka jiné firmy 404, sloučený člověk `person_merged`.
 */
final readonly class IssuePortalLink implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public const string NOT_RECIPIENT = 'not_job_recipient';

    public function __construct(
        public string $linkId,
        public string $jobId,
        public string $personId,
        public string $tokenHash,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Člověk před zakázkou, ve stejném pořadí jako sloučení lidí.
        $person = UnmergedPerson::share($this->personId);
        $job = AggregateLookup::shared(Job::class, $this->jobId);
        if (! PortalLink::isRecipient($job, $person->id)) {
            throw new Rejection(self::NOT_RECIPIENT, 'Odkaz do portálu jde poslat jen zákazníkovi zakázky nebo její kontaktní osobě.');
        }

        PortalLink::query()->create(['id' => $this->linkId, 'job_id' => $job->id, 'person_id' => $person->id, 'token_hash' => $this->tokenHash]);
        $context->record(PortalLinkIssued::class, $this->linkId, ['job_id' => $job->id, 'person_id' => $person->id]);

        return ['link_id' => $this->linkId];
    }
}
