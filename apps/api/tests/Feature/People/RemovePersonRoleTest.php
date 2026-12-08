<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\RemovePersonRole;
use App\Domain\People\Roles\PersonRole;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Odebrání role člověka (operace pro #1562).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | jedna ze dvou rolí | odebraná, ostatní platí, verze +1, událost `person.role_removed` |
 * | role, kterou člověk nemá | `removed: false`, nic se nezmění |
 * | jediná role | odebraná, člověk je bez role |
 * | zákazník otevřené zakázky | `customer_of_job`, nic se nezmění |
 * | zákazník jen uzavřené (ztracené, dokončené) zakázky | odebraná |
 * | jiná role zákazníka zakázky | odebraná |
 * | zákazník | odmítnuto třídou rizika |
 */

it('odebere jednu ze dvou rolí: druhá platí dál a verze se posune', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Stavebniny Kolář', '+420 777 123 456', [PersonRole::Customer, PersonRole::Shop]);

    $result = People::run($a, new RemovePersonRole($id, PersonRole::Customer));

    expect($result->data)->toEqual(['removed' => true, 'version' => 2])
        ->and(People::load($a, $id)['roles'])->toBe(['shop'])
        ->and(array_slice(People::events($a), -1))->toBe([
            ['type' => 'person.role_removed', 'aggregate_id' => $id, 'payload' => ['role' => 'customer']],
        ]);
});

it('roli, kterou člověk nemá, neodebere a verzi neposune', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    $events = count(People::events($a));

    expect(People::run($a, new RemovePersonRole($id, PersonRole::Helper))->data)->toEqual(['removed' => false, 'version' => 1])
        ->and(People::load($a, $id)['roles'])->toBe(['customer'])
        ->and(People::events($a))->toHaveCount($events);
});

it('jedinou roli odebere: člověk zůstane bez role', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456', [PersonRole::Colleague]);

    expect(People::run($a, new RemovePersonRole($id, PersonRole::Colleague))->ok())->toBeTrue()
        ->and(People::load($a, $id)['roles'])->toBe([]);
});

it('zákazníkovi otevřené zakázky roli zákazník neodebere', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    People::run($a, new CreateJob($id, 'Koupelna'));
    $events = count(People::events($a));

    $result = People::run($a, new RemovePersonRole($id, PersonRole::Customer));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBe(RemovePersonRole::CUSTOMER_OF_JOB)
        ->and(People::load($a, $id)['roles'])->toBe(['customer'])
        ->and(People::events($a))->toHaveCount($events);
});

it('zákazníkovi jen uzavřené zakázky roli zákazník odebere', function (JobStatus $status, ?CloseReason $reason) {
    [$a] = Companies::two();
    $id = People::create($a, 'Stavebniny Kolář', '+420 777 123 456', [PersonRole::Customer, PersonRole::Shop]);
    $job = People::run($a, new CreateJob($id, 'Poptávka'));
    expect(People::run($a, new OverrideJobStatus((string) $job->data['job_id'], $status, 1, $reason))->ok())->toBeTrue();

    expect(People::run($a, new RemovePersonRole($id, PersonRole::Customer))->data['removed'])->toBeTrue()
        ->and(People::load($a, $id)['roles'])->toBe(['shop']);
})->with([
    'ztracená' => [JobStatus::Lost, CloseReason::CustomerRejected],
    // Zrušit jde až dohodnutou zakázku (`JobStatusPolicy::CLOSING`), poptávku jen ztratit nebo dokončit.
    'dokončená' => [JobStatus::Completed, null],
]);

it('zákazníkovi zakázky jinou roli odebere', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456', [PersonRole::Customer, PersonRole::Colleague]);
    People::run($a, new CreateJob($id, 'Koupelna'));

    expect(People::run($a, new RemovePersonRole($id, PersonRole::Colleague))->ok())->toBeTrue()
        ->and(People::load($a, $id)['roles'])->toBe(['customer']);
});

it('zákazník roli neodebere', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456', [PersonRole::Customer, PersonRole::Colleague]);

    $result = CompanyActions::run($a, new RemovePersonRole($id, PersonRole::Colleague), actor: Actor::customerLink($a->id, $id));

    expect($result->ok())->toBeFalse()
        ->and(People::load($a, $id)['roles'])->toBe(['colleague', 'customer']);
});
