<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Roles\PersonRole;

/**
 * Odebere člověku roli (prodejna zapsaná jako zákazník); ostatní role platí dál. Odebrání je množinové
 * jako přidání ({@see AddPersonRole}), příkaz nenese očekávanou verzi (ADR 0038). Roli, kterou člověk
 * nemá, nic nezmění (`removed: false`). Člověk smí zůstat bez role.
 *
 * Odmítnutí `customer_of_job`: roli zákazník nejde odebrat zákazníkovi otevřené zakázky
 * ({@see JobStatusPolicy::openStatuses()}); zakázka mu ji dává ({@see CreateJob}). Po uzavřené zakázce roli
 * odebrat jde (prodejna, která poslala poptávku z neznámého čísla): člověk pak vypadne z výpisu zákazníků
 * a ze skupin, dokud nebude zákazníkem znovu. Až role dostanou vlastní chování, přejde pravidlo do modulu
 * role (#132).
 */
final readonly class RemovePersonRole implements Action, CustomerNever, FreeForUser
{
    public const string CUSTOMER_OF_JOB = 'customer_of_job';

    public function __construct(
        public string $personId,
        public PersonRole $role,
    ) {}

    /**
     * @throws Rejection sloučený člověk (`person_merged`), zákazník zakázky (`customer_of_job`)
     */
    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);
        $openJob = fn (): bool => Job::query()->where('customer_person_id', $person->id)
            ->whereIn('status', app(JobStatusPolicy::class)->openStatuses())->exists();
        if ($this->role === PersonRole::Customer && $openJob()) {
            throw new Rejection(self::CUSTOMER_OF_JOB, 'Člověk je zákazníkem otevřené zakázky, roli zákazník mu nejde odebrat.');
        }
        $removed = PersonRecords::removeRole($context, $person, $this->role);

        if ($removed) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['removed' => $removed, 'version' => $person->version];
    }
}
