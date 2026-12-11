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
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Založí odkaz do portálu zakázky pro jejího zákazníka nebo kontaktní osobu, nebo bez zakázky (`$jobId` `null`) odkaz
 * přímo na člověka (#1907, dodatek ADR 0047: faktura bez zakázky). Komu odkaz patří, rozhoduje jen {@see PortalLink}
 * ({@see PortalLink::withJob()}). Nese jen otisk tokenu: token vyrábí a vrací jen {@see PortalLinks::issue()}, proto
 * je akce vnitřní. Odkaz dává přístup k zakázce nebo dokladům člověka, takže ho zákazník sám nezaloží (ani přes text
 * zprávy) a parťák ho bez povolené oblasti jen navrhne. Jiný člověk než zákazník nebo kontaktní osoba zakázky je
 * odmítnutí, člověk nebo zakázka jiné firmy 404, sloučený člověk `person_merged`. Odkaz na člověka je na firmu jeden:
 * má-li člověk platný odkaz bez zakázky, akce nový nezaloží a vrátí v `link_id` ten ({@see PortalLink::liveTwin()}).
 */
final readonly class IssuePortalLink implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public const string NOT_RECIPIENT = 'not_job_recipient';

    public function __construct(
        public string $linkId,
        public ?string $jobId,
        public string $personId,
        public string $tokenHash,
    ) {}

    public function customerId(): string
    {
        return $this->link($this->personId)->customerId();
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Člověk před zakázkou, ve stejném pořadí jako sloučení lidí.
        $person = UnmergedPerson::share($this->personId);
        $link = $this->link($person->id);
        // Příjemce odkazu zakázky je její zákazník nebo kontaktní osoba; odkaz na člověka patří jemu samému.
        $job = $link->withJob(fn (string $jobId): Job => AggregateLookup::shared(Job::class, $jobId), fn (): ?Job => null);
        if ($job !== null && ! PortalLink::isRecipient($job, $person->id)) {
            throw new Rejection(self::NOT_RECIPIENT, 'Odkaz do portálu jde poslat jen zákazníkovi zakázky nebo její kontaktní osobě.');
        }
        $link->job_id = $job?->id;
        // Platný odkaz téhož vlastníka (jen odkaz na člověka) se použije znovu: nic nového nevznikne, token zná volající.
        $twin = $link->liveTwin();
        if ($twin !== null) {
            return ['link_id' => $twin->id];
        }

        $link->save();
        $context->record(PortalLinkIssued::class, $this->linkId, ['job_id' => $link->job_id, 'person_id' => $person->id]);

        return ['link_id' => $this->linkId];
    }

    /** Odkaz, který akce zakládá (zatím neuložený), pro příjemce `$personId`. */
    private function link(string $personId): PortalLink
    {
        return new PortalLink(['id' => $this->linkId, 'job_id' => $this->jobId, 'person_id' => $personId, 'token_hash' => $this->tokenHash]);
    }
}
