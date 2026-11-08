<?php

use App\Domain\Events\EventConsumers;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * #708: oznámení o potvrzeném termínu říká kdo a na kdy. Konzumenti vidí jen commitnuté události,
 * proto bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

function sceneWithNamedCustomer(string $name): Appointments
{
    $scene = Appointments::scene();
    $customer = People::create($scene->company, $name, '777999888');

    return new Appointments($scene->company, $scene->workerId, $customer, Jobs::create($scene->company, $customer));
}

/** @return array<string, string> text oznámení podle termínu */
function agreedNotices(Appointments $scene): array
{
    app(EventConsumers::class)->run();

    return collect($scene->proposals('notice'))->mapWithKeys(fn ($notice) => [$notice->subject_id => $notice->payload['text']])->all();
}

it('tři potvrzené termíny dají tři různé věty, které řeknou kdo a na kdy', function () {
    $scene = sceneWithNamedCustomer('Jana Nováková');
    $wednesday = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $thursday = $scene->agreed(Appointments::slot('2026-11-12 14:00'));
    $friday = $scene->agreed(Appointments::slot('2026-11-13 08:00'));

    expect(agreedNotices($scene))->toEqual([
        $wednesday => 'Termín potvrzen: Jana Nováková, ve středu 11. listopadu v 9:00.',
        $thursday => 'Termín potvrzen: Jana Nováková, ve čtvrtek 12. listopadu ve 14:00.',
        $friday => 'Termín potvrzen: Jana Nováková, v pátek 13. listopadu v 8:00.',
    ]);
});

it('čas je v pásmu firmy i v letním čase', function () {
    $this->travelTo(Appointments::at('2027-07-12 10:00'));
    $scene = sceneWithNamedCustomer('Jana Nováková');
    $id = $scene->agreed(Appointments::slot('2027-07-14 09:00'));

    expect(agreedNotices($scene))->toBe([$id => 'Termín potvrzen: Jana Nováková, ve středu 14. července v 9:00.']);
});

it('zákazník bez jména: věta řekne na kdy a o člověku netvrdí nic navíc', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    expect(agreedNotices($scene))->toBe([$id => 'Zákazník potvrdil termín: ve středu 11. listopadu v 9:00.']);
});

it('termín, který nejde přečíst, oznámení nezastaví a firmu neodloží', function () {
    $scene = sceneWithNamedCustomer('Jana Nováková');
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    CompanyActions::run($scene->company, new RunStatement('delete from appointment_days where appointment_id = ?', [$id]));

    expect(agreedNotices($scene))->toBe([$id => 'Zákazník potvrdil termín.'])
        ->and(array_column(app(EventConsumers::class)->blocked(), 'consumer'))->not->toContain('appointments.tradesman_notices');
});
