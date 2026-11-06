<?php

use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobLookup;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Izolace firem u zakázek a kontaktních osob: RLS, složené cizí klíče a akce, které cizí
 * ID nevidí (404), ne tichý zápis.
 */

it('firma B nevidí zakázky ani kontakty firmy A', function () {
    [$a, $b] = Companies::two();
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

it('firma B nezmění zakázku firmy A: každá akce s jejím ID je 404', function (Closure $action) {
    [$a, $b] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $personB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($b, $action($jobId, $personB)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::count($a, 'job_contacts'))->toBe(0);
})->with([
    'automatický přechod' => [fn (string $jobId, string $personId) => new AdvanceJobStatus($jobId, JobStatus::Quoted)],
    'ruční přepis' => [fn (string $jobId, string $personId) => new OverrideJobStatus($jobId, JobStatus::Agreed, 1)],
    'přidání kontaktu' => [fn (string $jobId, string $personId) => new AddJobContact($jobId, $personId)],
    'odebrání kontaktu' => [fn (string $jobId, string $personId) => new RemoveJobContact($jobId, $personId)],
]);

it('firma A nepřipojí kontaktní osobu firmy B', function () {
    [$a, $b] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contactB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($a, new AddJobContact($jobId, $contactB)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::count($a, 'job_contacts'))->toBe(0);
});

it('otevřené zakázky člověka z jiné firmy nevydá', function () {
    [$a, $b] = Companies::two();
    $personA = People::create($a, 'Jan Novák', '777123456');
    Jobs::create($a, $personA);

    expect(CompanyContext::run($b->id, fn () => app(JobLookup::class)->forPerson($personA)))->toBe([]);
});

it('kapitola zprávy drží zakázku jen téže firmy', function () {
    [$a, $b] = Companies::two();
    $jobA = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $sms = Rooms::sms($a, '777123456');
    $jobB = Jobs::create($b, People::create($b, 'Petr Svoboda', '602111222'));

    expect(fn () => Jobs::run($a, new InsertRow('room_messages', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'room_id' => $sms->roomId,
        'job_id' => $jobB,
        'direction' => 'inbound',
        'author_kind' => 'customer',
        'channel' => 'sms',
        'body' => 'Text',
        'provider' => 'telnyx',
        'provider_message_id' => (string) Str::uuid7(),
        'version' => 1,
    ])))->toThrow(QueryException::class, 'foreign key');

    Jobs::run($a, new InsertRow('room_messages', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'room_id' => $sms->roomId,
        'job_id' => $jobA,
        'direction' => 'inbound',
        'author_kind' => 'customer',
        'channel' => 'sms',
        'body' => 'Text',
        'provider' => 'telnyx',
        'provider_message_id' => (string) Str::uuid7(),
        'version' => 1,
    ]));

    expect(CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('job_id', $jobA)->count()))->toBe(1);
});
