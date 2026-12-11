<?php

namespace App\Domain\Proposals\Commands\RemoveJobContact;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Odebrat kontaktní osobu?“ (#1922, díl B z #1567, story #1562 UC-8): {@see RemoveJobContact} je „na potvrzení,
 * dokud řemeslník oblast nepovolí“ a bez oblasti (`WithoutArea`), takže z Báry vždy jde kartou. Návrh zakládá
 * nástroj `update_job_contact` operací `remove`; po souhlasu stejná akce odpojí osobu od zakázky za řemeslníka, který
 * souhlasil. Vstup je zakázka a člověk. Karta bez účinku (člověk u zakázky kontaktní osobou není) vzniknout nesmí:
 * řemeslníka by jen zdržela. Text karty skládá příkaz ze vstupu, takže říká přesně to, co se provede. Zákazníkovi
 * nic neodchází a podpis zařízení se nežádá.
 *
 * TODO(#296): text karty (obsah návrhu) je kopie osobních údajů; výmaz člověka ho musí smazat.
 */
final readonly class RemoveJobContactCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'remove_job_contact';

    private const string CARD = 'Odebrat kontaktní osobu %s od zakázky „%s“ (zákazník %s)?';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'odebrání kontaktní osoby zakázky';
    }

    /** „Odebrat kontaktní osobu Jana Nováková, +420 603 111 222 od zakázky „Koupelna“ (zákazník Jan Novák, +420 777 123 456)?“ */
    public function text(array $input): ?string
    {
        try {
            [$job, $contact] = self::read($input);
        } catch (Rejection) {
            return null;
        }
        $customer = Person::query()->with('identifiers')->find($job->customer_person_id);

        return sprintf(self::CARD, $contact->cardLabel(), $job->title, $customer?->cardLabel() ?? 'bez zákazníka');
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        self::read($input);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            [$jobId, $personId] = self::ids($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new RemoveJobContact($jobId, $personId), $command->idempotencyKey);
    }

    /** Je člověk kontaktní osobou zakázky? Jediné místo pro příkaz i operaci nástroje; volá se ve firmě z kontextu. */
    public static function isContact(string $jobId, string $personId): bool
    {
        return JobContact::query()->where('job_id', $jobId)->where('person_id', $personId)->exists();
    }

    /**
     * Zakázka a kontaktní osoba ze vstupu, ve firmě z kontextu (cizí firma pod RLS neexistuje).
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Job, 1: Person}
     *
     * @throws Rejection `invalid_payload`, `unchanged`
     */
    private static function read(array $input): array
    {
        [$jobId, $personId] = self::ids($input);
        $job = Job::query()->find($jobId);
        $contact = Person::query()->with('identifiers')->find($personId);
        if ($job === null || $contact === null) {
            throw new Rejection('invalid_payload', 'Zakázka nebo člověk ve firmě není.');
        }
        if (! self::isContact($jobId, $personId)) {
            throw new Rejection('unchanged', 'Tento člověk kontaktní osobou zakázky není, není co odebírat.');
        }

        return [$job, $contact];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: string}
     *
     * @throws Rejection `invalid_payload`
     */
    private static function ids(array $input): array
    {
        PayloadFields::only($input, ['job_id', 'person_id'], [], 'invalid_payload');

        return [(string) PayloadFields::id($input, 'job_id', 'invalid_payload'), (string) PayloadFields::id($input, 'person_id', 'invalid_payload')];
    }
}
