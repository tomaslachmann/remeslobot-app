<?php

use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\JobSource;
use App\Domain\Jobs\JobStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Založení zakázky: stav poptávka, zdroj, místo realizace, vazba na místnost zákazníka
 * a idempotenční klíč (Actions::run).
 */

it('založí zakázku ve stavu poptávka a zapíše událost bez osobních údajů', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna Nováková', 'Dlouhá 12, Praha', JobSource::Storefront));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::count($a))->toBe(1);

    $job = Jobs::load($a, (string) $result->data['job_id']);
    expect($job->status)->toBe(JobStatus::Enquiry)
        ->and($job->customer_person_id)->toBe($customer)
        ->and($job->title)->toBe('Koupelna Nováková')
        ->and($job->job_site_address)->toBe('Dlouhá 12, Praha')
        ->and($job->site()?->address)->toBe('Dlouhá 12, Praha')
        ->and($job->source_channel)->toBe(JobSource::Storefront)
        ->and($job->status_overridden)->toBeFalse()
        ->and($job->close_reason)->toBeNull()
        ->and($job->room_id)->toBeNull()
        ->and($job->version)->toBe(1);

    $events = Jobs::events($a);
    expect($events)->toHaveCount(1)
        ->and($events[0]['type'])->toBe('job.created')
        ->and($events[0]['aggregate_id'])->toBe($job->id)
        ->and($events[0]['payload'])->toMatchArray([
            'customer_person_id' => $customer,
            'room_id' => null,
            'status' => 'enquiry',
            'source_channel' => 'storefront',
        ])
        ->and($events[0]['payload'])->not->toHaveKeys(['title', 'job_site_address', 'name']);
});

it('připojí místnost zákazníka, když už existuje', function () {
    [$a] = Firmy::dve();
    $sms = Rooms::sms($a, '777123456');
    $customer = (string) $sms->senderPersonId;

    $jobId = Jobs::create($a, $customer);

    expect(Jobs::load($a, $jobId)->room_id)->toBe($sms->roomId);
});

it('druhé volání se stejným klíčem nic nezaloží a vrátí uložený výsledek', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $first = Jobs::run($a, new CreateJob($customer, 'Koupelna'), 'klic-zakazka-1');
    $second = Jobs::run($a, new CreateJob($customer, 'Koupelna'), 'klic-zakazka-1');

    expect($first->outcome)->toBe(Outcome::Ok)
        ->and($second->outcome)->toBe(Outcome::Ok)
        ->and($second->replayed)->toBeTrue()
        ->and($second->data)->toBe($first->data)
        ->and(Jobs::count($a))->toBe(1)
        ->and(Jobs::events($a))->toHaveCount(1);
});

it('odmítne zakázku bez názvu a nic nezaloží', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, "  \n  "));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_title')
        ->and(Jobs::count($a))->toBe(0)
        ->and(Jobs::events($a))->toBe([]);
});

it('zákazníka z jiné firmy nezaloží: jeho ID u této firmy neexistuje (404)', function () {
    [$a, $b] = Firmy::dve();
    $customerB = People::create($b, 'Jan Novák', '777123456');

    expect(fn () => Jobs::run($a, new CreateJob($customerB, 'Koupelna')))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::count($a))->toBe(0);
});

it('zdroj poptávky je ve výchozím stavu ruční založení', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $job = Jobs::load($a, Jobs::create($a, $customer));

    expect($job->source_channel)->toBe(JobSource::Manual)
        ->and($job->site())->toBeNull();
});
