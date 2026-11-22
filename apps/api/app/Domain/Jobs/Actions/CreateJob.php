<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonCustomer;

/**
 * Založí zakázku. Zdroj je jméno z {@see JobSources} (kanál první zprávy, nebo ručně);
 * jiný zdroj příkaz odmítne. Bez počátečního stavu vznikne poptávka; jiný stav smí jen
 * uživatel firmy podle aktéra příkazu ({@see JobStatusPolicy::allowsInitial()}), zdroj o tom
 * nerozhoduje. Uzavřená zakázka chce důvod.
 * Zákazník z jiné firmy je 404, ne tichý záznam bez vazby (složený cizí klíč to drží
 * i v databázi). Místo realizace bez adresy je odmítnutí `invalid_job_site`. Sloučený zákazník je
 * odmítnutí `person_merged` ({@see UnmergedPerson}); souběžné sloučení zakázka počká.
 *
 * Idempotenční klíč řeší `Actions::run`: druhé volání se stejným klíčem vrátí uložený
 * výsledek a nic nezaloží.
 */
final readonly class CreateJob implements Action, ConcernsCustomer, FreeForUser
{
    public function __construct(
        public string $customerPersonId,
        public string $title,
        public ?JobSite $jobSite = null,
        public string $sourceChannel = JobSources::MANUAL,
        public ?JobStatus $status = null,
        public ?CloseReason $closeReason = null,
        public ?string $closeNote = null,
    ) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->customerPersonId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $title = trim($this->title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new Rejection('invalid_title', 'Zakázka musí mít název do 255 znaků.');
        }
        if (! in_array($this->sourceChannel, app(JobSources::class)->names(), true)) {
            throw new Rejection('invalid_source_channel', 'Neznámý zdroj poptávky.');
        }
        $policy = app(JobStatusPolicy::class);
        $status = $this->status ?? $policy->initialStatus();
        if (! $policy->allowsInitial($status, $context->actor)) {
            throw new Rejection('initial_status_not_allowed', 'Jiný počáteční stav než poptávku smí jen uživatel firmy.', ['status' => $status->value]);
        }

        $site = $this->jobSite?->forNewJob();
        $customer = UnmergedPerson::share($this->customerPersonId);
        $job = JobRecords::create($context, $customer, $title, $site, $this->sourceChannel, $status, $this->closeReason, $this->closeNote);

        return ['job_id' => $job->id, 'version' => $job->version];
    }
}
