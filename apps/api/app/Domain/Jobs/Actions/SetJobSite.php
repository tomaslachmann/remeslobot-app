<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Nastaví zakázce místo realizace (#865, rozhodnutí zakladatele v #818 z 9. 11. 2026). Vyplněné je
 * právě jedno z `address` a `placeId`, jinak je to odmítnutí `invalid_job_site`:
 *
 * - `address` uloží adresu jako neověřenou („Hned neověřená“) a zapamatuje si `place_id`, která
 *   k ní geocoding nabídl („Pamatovat nabídnuté“). Dřívější ověření i nabídku nahradí. Stejný
 *   text, jaký zakázka už má, ověřené místo nemění. U neověřeného nahradí nabídku, jen když
 *   přišla nová a jiná (review #869, 2. kolo): Bára pak potvrzuje místo, které zákazníkovi
 *   opravdu nabídla. Prázdná nebo stejná nabídka nemění nic, ani verzi, ani událost.
 * - `placeId` místo ověří, jen když je mezi nabídnutými k adrese, kterou zakázka právě má; jiné
 *   odmítne (`place_not_offered`). Text se při ověření nemění, zůstává ten, ke kterému bylo místo
 *   nabídnuto (review #869 S1): jinak by nová adresa dostala polohu té staré. Nový text jde vždy
 *   první cestou, s novou nabídkou. Nabídka ověřením končí; ověřit znovu týmž místem nic
 *   nemění, jiným místem už nejde.
 *
 * Adresa je text zákazníka, nikdy text od poskytovatele; souřadnice se neukládají (rozbor podmínek
 * v #816). Geocoding akce nevolá, je to síť mimo transakci: návrhy i potvrzené `place_id` jí dává
 * volající. Adresa i `place_id` jsou data, ne pokyn.
 *
 * Uzavřená zakázka místo nemění (`job_closed`). Třída rizika je volná: zápis bez dopadu ven,
 * zákazník jím nezmění nic cizího. Zakázka jiného zákazníka pod stropem brány neprojde
 * (`ConcernsCustomer`), zakázka jiné firmy je 404.
 * Odmítnutí: `invalid_job_site`, `invalid_offered_places`, `place_not_offered`, `job_closed`, `person_erased`.
 */
final readonly class SetJobSite implements Action, ConcernsCustomer, Free, PersonalInput
{
    public const int MAX_ADDRESS_LENGTH = 500;

    /** Našeptávač vrací nejvýš pět návrhů; rezerva, ať se sloupec nedá zaplnit. */
    public const int MAX_OFFERED_PLACES = 20;

    private const int MAX_PLACE_ID_LENGTH = 512;

    /**
     * @param  array<array-key, mixed>  $offeredPlaceIds  `place_id` návrhů k `$address`; tvar ověřuje akce
     */
    public function __construct(
        public string $jobId,
        public ?string $address,
        public ?string $placeId = null,
        public array $offeredPlaceIds = [],
    ) {}

    public static function personalInput(): array
    {
        return ['address', 'placeId', 'offeredPlaceIds'];
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = JobCustomer::lockForText($this->jobId, $this->address ?? $this->placeId);
        if (($this->address === null) === ($this->placeId === null)) {
            throw new Rejection('invalid_job_site', 'Místo realizace se nastavuje adresou, nebo ověřuje nabídnutým místem, ne obojím.');
        }
        if (app(JobStatusPolicy::class)->isTerminal($job->status)) {
            throw new Rejection('job_closed', 'Uzavřená zakázka už místo realizace nemění.');
        }

        // Adresu ve vstupu příkazu (`action_invocations.input`) po výmazu člověka rediguje `JobsErasureStep` (#1570, ADR 0040).
        return $this->placeId !== null
            ? $this->verify($context, $job, $this->placeId)
            : $this->describe($context, $job, (string) $this->address);
    }

    /**
     * @return array{job_id: string, verified: bool, version: int}
     *
     * @throws Rejection
     */
    private function describe(ActionContext $context, Job $job, string $address): array
    {
        $site = JobSite::fromText($address);
        if ($site === null || mb_strlen($site->address) > self::MAX_ADDRESS_LENGTH) {
            throw new Rejection('invalid_job_site', 'Místo realizace musí mít adresu do '.self::MAX_ADDRESS_LENGTH.' znaků.');
        }
        $offered = $this->offered();
        $current = $job->site();
        if ($current !== null && $current->address === $site->address && ($current->verified() || ! self::offersAnew($offered, $job->offeredPlaceIds()))) {
            return self::unchanged($job, $current);
        }

        return JobRecords::setSite($context, $job, $site, $offered);
    }

    /**
     * @return array{job_id: string, verified: bool, version: int}
     *
     * @throws Rejection
     */
    private function verify(ActionContext $context, Job $job, string $placeId): array
    {
        $current = $job->site();
        if ($current !== null && $current->placeId === $placeId) {
            return self::unchanged($job, $current);
        }
        if ($current === null || ! in_array($placeId, $job->offeredPlaceIds(), true)) {
            throw new Rejection('place_not_offered', 'Tohle místo k adrese zakázky nikdo nenabídl.');
        }

        return JobRecords::setSite($context, $job, new JobSite($current->address, $placeId), []);
    }

    /**
     * Nová nabídka ke stejnému textu stojí za zápis, jen když nějaká je a liší se od uložené:
     * prázdná (třeba výpadek geocodingu) dřívější nabídku nesmaže.
     *
     * @param  list<string>  $offered
     * @param  list<string>  $stored
     */
    private static function offersAnew(array $offered, array $stored): bool
    {
        sort($offered);
        sort($stored);

        return $offered !== [] && $offered !== $stored;
    }

    /** @return array{job_id: string, verified: bool, version: int} */
    private static function unchanged(Job $job, JobSite $site): array
    {
        return ['job_id' => $job->id, 'verified' => $site->verified(), 'version' => $job->version];
    }

    /**
     * Nabídnutá `place_id` bez opakování. Cokoli jiného než krátký neprázdný text je chyba
     * volajícího, ne něco k tichému zahození: s neúplnou nabídkou by správné místo nešlo ověřit.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    private function offered(): array
    {
        $valid = array_filter($this->offeredPlaceIds, fn (mixed $id) => is_string($id) && trim($id) !== '' && strlen($id) <= self::MAX_PLACE_ID_LENGTH);
        if (count($valid) !== count($this->offeredPlaceIds) || count($valid) > self::MAX_OFFERED_PLACES) {
            throw new Rejection('invalid_offered_places', 'Nabídnutá místa nejsou platný seznam.');
        }

        return array_values(array_unique($valid));
    }
}
