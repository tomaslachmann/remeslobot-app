<?php

use App\Domain\Actions\Actor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/*
 * Části termínů: databáze drží konečné meze stejně jako u ostatních dat kalendáře.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('databáze odmítne část termínu s nekonečnou mezí', function (string $during) {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $record = [
        'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id,
        'appointment_id' => $id, 'worker_user_id' => $scene->workerId,
        'local_date' => '2026-11-11', 'state' => 'awaiting_customer', 'during' => $during,
    ];
    expect(fn () => CompanyActions::run($scene->company, new InsertRow('appointment_days', $record), actor: Actor::system($scene->company->id)))
        ->toThrow(QueryException::class, 'appointment_days_during_check');
})->with([
    'do nekonečna' => ['[2026-11-11 08:00:00+00,infinity)'],
    'od minus nekonečna' => ['[-infinity,2026-11-11 08:00:00+00)'],
]);
