<?php

use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Izolace firem u zakázek a kontaktních osob: RLS, složené cizí klíče a akce, které cizí
 * ID nevidí (404), ne tichý zápis.
 */

it('firma B nevidí zakázky ani kontakty firmy A', function () {
    [$a, $b] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $contact = People::create($a, 'Jana Nováková', '602111222', roles: []);
    $jobId = Jobs::create($a, $customer);
    Jobs::run($a, new AddJobContact($jobId, $contact));

    expect(Jobs::count($a))->toBe(1)
        ->and(Jobs::count($b))->toBe(0)
        ->and(Jobs::count($a, 'job_contacts'))->toBe(1)
        ->and(Jobs::count($b, 'job_contacts'))->toBe(0)
        ->and(CompanyContext::run($b->id, fn () => DB::table('jobs')->where('id', $jobId)->count()))->toBe(0)
        ->and(fn () => Jobs::load($b, $jobId))->toThrow(ModelNotFoundException::class);
});

it('firma B nezmění stav zakázky firmy A: její ID u ní neexistuje (404)', function () {
    [$a, $b] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    expect(fn () => Jobs::run($b, new AdvanceJobStatus($jobId, JobStatus::Quoted, 1)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Jobs::run($b, new AddJobContact($jobId, People::create($b, 'Jana', '602111222', roles: []))))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry);
});

it('firma A nepřipojí kontaktní osobu firmy B', function () {
    [$a, $b] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contactB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($a, new AddJobContact($jobId, $contactB)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::count($a, 'job_contacts'))->toBe(0);
});
