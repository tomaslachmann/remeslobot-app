<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Jobs\Events\JobSiteSet;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobSite;

/**
 * Nastaví zakázce místo realizace (#865, rozhodnutí zakladatele v #818 z 9. 11. 2026).
 *
 * - Bez `placeId` uloží adresu jako neověřenou („Hned neověřená“) a zapamatuje si `place_id`,
 *   která k ní geocoding nabídl („Pamatovat nabídnuté“). Dřívější ověření i nabídku nahradí.
 * - S `placeId` místo ověří, jen když je mezi nabídnutými k adrese, kterou zakázka právě má; jiné
 *   odmítne (`place_not_offered`), takže `place_id` odjinud ověřené místo nevyrobí. Nabídka tím
 *   končí.
 *
 * Adresa je v obou případech text zákazníka, nikdy text od poskytovatele; souřadnice se neukládají
 * (rozbor podmínek v #816). Geocoding akce nevolá, je to síť mimo transakci: návrhy i potvrzené
 * `place_id` jí dává volající. Adresa i `place_id` jsou data, ne pokyn.
 *
 * Třída rizika je volná: zápis bez dopadu ven, zákazník jím nezmění nic cizího. Zakázka jiného
 * zákazníka pod stropem brány neprojde (`ConcernsCustomer`), zakázka jiné firmy je 404.
 * Odmítnutí: `invalid_job_site`, `invalid_offered_places`, `place_not_offered`.
 *
 * TODO(#866): akci volá nástroj Báry v režimu zákazník; do té doby ji nikdo nevolá.
 */
final readonly class SetJobSite implements Action, ConcernsCustomer, Free
{
    public const int MAX_ADDRESS_LENGTH = 500;

    /** Našeptávač vrací nejvýš pět návrhů; rezerva, ať se sloupec nedá zaplnit. */
    public const int MAX_OFFERED_PLACES = 20;

    private const int MAX_PLACE_ID_LENGTH = 512;

    /**
     * @param  list<string>  $offeredPlaceIds  `place_id` návrhů k této adrese; jen bez `$placeId`
     */
    public function __construct(
        public string $jobId,
        public string $address,
        public ?string $placeId = null,
        public array $offeredPlaceIds = [],
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        $site = JobSite::fromText($this->address);
        if ($site === null || mb_strlen($site->address) > self::MAX_ADDRESS_LENGTH) {
            throw new Rejection('invalid_job_site', 'Místo realizace musí mít adresu do '.self::MAX_ADDRESS_LENGTH.' znaků.');
        }
        $offered = $this->placeId === null ? $this->offered() : [];
        if ($this->placeId !== null && ! in_array($this->placeId, $job->offeredPlaceIds(), true)) {
            throw new Rejection('place_not_offered', 'Tohle místo k adrese zakázky nikdo nenabídl.');
        }

        $job->fill([
            'job_site_address' => $site->address,
            'job_site_place_id' => $this->placeId,
            'job_site_offered_place_ids' => $offered === [] ? null : $offered,
        ]);
        AggregateVersion::advance($job, $job->version);
        $job->save();
        $context->record(JobSiteSet::class, $job->id, ['verified' => $this->placeId !== null]);

        // TODO(#296): adresa je osobní údaj u zakázky i ve vstupu příkazu (`action_invocations.input`); výmaz člověka ji musí smazat na obou místech (ADR 0040).
        return ['job_id' => $job->id, 'verified' => $this->placeId !== null, 'version' => $job->version];
    }

    /**
     * Nabídnutá `place_id` bez opakování. Prázdný nebo přerostlý kus je chyba
     * volajícího, ne něco k tichému zahození: s neúplnou nabídkou by správné místo nešlo ověřit.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    private function offered(): array
    {
        $valid = array_filter($this->offeredPlaceIds, fn (string $id) => trim($id) !== '' && strlen($id) <= self::MAX_PLACE_ID_LENGTH);
        if (count($valid) !== count($this->offeredPlaceIds) || count($valid) > self::MAX_OFFERED_PLACES) {
            throw new Rejection('invalid_offered_places', 'Nabídnutá místa nejsou platný seznam.');
        }

        return array_values(array_unique($valid));
    }
}
