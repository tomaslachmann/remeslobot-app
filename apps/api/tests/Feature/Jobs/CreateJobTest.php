<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Založení zakázky: počáteční stav, zdroj, místo realizace a idempotenční klíč
 * (Actions::run). Místnost se k zakázce neváže sloupcem; kapitola je u zprávy.
 */

it('založí zakázku ve stavu poptávka a zapíše událost bez osobních údajů', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna Nováková', new JobSite('Dlouhá 12, Praha'), 'storefront'));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::count($a))->toBe(1);

    $job = Jobs::load($a, (string) $result->data['job_id']);
    expect($job->status)->toBe(JobStatus::Enquiry)
        ->and($job->customer_person_id)->toBe($customer)
        ->and($job->title)->toBe('Koupelna Nováková')
        ->and($job->job_site_address)->toBe('Dlouhá 12, Praha')
        ->and($job->site()?->address)->toBe('Dlouhá 12, Praha')
        ->and($job->source_channel)->toBe('storefront')
        ->and($job->status_overridden)->toBeFalse()
        ->and($job->close_reason)->toBeNull()
        ->and($job->version)->toBe(1);

    $events = Jobs::events($a);
    expect($events)->toHaveCount(1)
        ->and($events[0]['type'])->toBe('job.created')
        ->and($events[0]['aggregate_id'])->toBe($job->id)
        ->and($events[0]['payload'])->toMatchArray([
            'customer_person_id' => $customer,
            'status' => 'enquiry',
            'source_channel' => 'storefront',
        ])
        ->and($events[0]['payload'])->not->toHaveKeys(['title', 'job_site_address', 'room_id'])
        ->and($events)->toContainNoPersonalData(['Koupelna Nováková', 'Dlouhá 12, Praha', 'Jan Novák', '777123456']);
});

it('zákazník zakázky dostane roli zákazník, když ji nemá; ostatní role mu zůstanou (#260)', function (array $roles, array $expected, int $added) {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456', $roles);
    $roleEvents = fn () => count(array_filter(People::events($a), fn (array $event) => $event['type'] === 'person.role_added'));
    $before = $roleEvents();

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna'));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(People::load($a, $customer)['roles'])->toBe($expected)
        ->and($roleEvents() - $before)->toBe($added);
})->with([
    'bez role' => [[], ['customer'], 1],
    'jen prodejna' => [[PersonRole::Shop], ['customer', 'shop'], 1],
    'už zákazník' => [[PersonRole::Customer], ['customer'], 0],
]);

it('druhé volání se stejným klíčem nic nezaloží a vrátí uložený výsledek', function () {
    [$a] = Companies::two();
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
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, "  \n  "));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_title')
        ->and(Jobs::count($a))->toBe(0)
        ->and(Jobs::events($a))->toBe([]);
});

it('odmítne neznámý zdroj poptávky a nic nezaloží', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna', sourceChannel: 'pigeon'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_source_channel')
        ->and(Jobs::count($a))->toBe(0);
});

it('zákazníka z jiné firmy nezaloží: jeho ID u této firmy neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    $customerB = People::create($b, 'Jan Novák', '777123456');

    expect(fn () => Jobs::run($a, new CreateJob($customerB, 'Koupelna')))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::count($a))->toBe(0);
});

it('bez zadání vznikne poptávka založená uživatelem a místo realizace nemusí být', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $job = Jobs::load($a, Jobs::create($a, $customer));

    expect($job->status)->toBe(JobStatus::Enquiry)
        ->and($job->source_channel)->toBe(JobSources::MANUAL)
        ->and($job->site())->toBeNull();
});

it('místo realizace bez adresy je odmítnutí přes Actions::run, ne výjimka u volajícího', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna', new JobSite("  \n ")));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_job_site')
        ->and(Jobs::count($a))->toBe(0);
});

it('uživatel založí zakázku rovnou jako domluvenou i dokončenou (import) jedinou událostí', function (JobStatus $status) {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::asTradesman($a, new CreateJob($customer, 'Stará koupelna', status: $status));

    $job = Jobs::load($a, (string) $result->data['job_id']);
    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($job->status)->toBe($status)
        ->and($job->status_overridden)->toBeFalse()
        ->and($job->version)->toBe(1)
        ->and(array_column(Jobs::events($a), 'type'))->toBe(['job.created'])
        ->and(Jobs::events($a)[0]['payload'])->toMatchArray(['status' => $status->value, 'close_reason' => null]);
})->with([
    'domluveno' => [JobStatus::Agreed],
    'dokončeno' => [JobStatus::Completed],
]);

it('import ztracené zakázky chce důvod stejně jako přechod', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $withoutReason = Jobs::asTradesman($a, new CreateJob($customer, 'Stará koupelna', status: JobStatus::Lost));
    $wrongReason = Jobs::asTradesman($a, new CreateJob($customer, 'Stará koupelna', status: JobStatus::Lost, closeReason: CloseReason::CompanyCancelled));

    expect($withoutReason->outcome)->toBe(Outcome::Rejected)
        ->and($withoutReason->data['code'])->toBe('close_reason_required')
        ->and($wrongReason->data['code'])->toBe('close_reason_not_allowed')
        ->and(Jobs::count($a))->toBe(0);

    $withReason = Jobs::asTradesman($a, new CreateJob($customer, 'Stará koupelna', status: JobStatus::Lost, closeReason: CloseReason::Price, closeNote: 'Drahé'));
    $job = Jobs::load($a, (string) $withReason->data['job_id']);

    expect($job->status)->toBe(JobStatus::Lost)
        ->and($job->close_reason)->toBe(CloseReason::Price)
        ->and($job->close_note)->toBe('Drahé')
        ->and(Jobs::events($a)[0]['payload']['close_reason'])->toBe('price');
});

it('jiný počáteční stav než poptávku smí jen uživatel firmy, zdroj o tom nerozhoduje', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $byCustomer = Jobs::run($a, new CreateJob($customer, 'Koupelna', status: JobStatus::Completed), actor: Actor::customerLink($a->id, $customer));
    $byAssistant = Jobs::run($a, new CreateJob($customer, 'Koupelna', status: JobStatus::Agreed), actor: Actor::assistant($a->id));

    expect($byCustomer->outcome)->toBe(Outcome::Rejected)
        ->and($byCustomer->data['code'])->toBe('initial_status_not_allowed')
        ->and($byAssistant->outcome)->toBe(Outcome::Rejected)
        ->and($byAssistant->data['code'])->toBe('initial_status_not_allowed')
        ->and(Jobs::count($a))->toBe(0);

    $fromSmsThread = Jobs::asTradesman($a, new CreateJob($customer, 'Koupelna', sourceChannel: 'sms', status: JobStatus::Agreed));
    $enquiryByAssistant = Jobs::run($a, new CreateJob($customer, 'Koupelna', sourceChannel: 'sms'), actor: Actor::assistant($a->id));

    expect($fromSmsThread->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, (string) $fromSmsThread->data['job_id'])->status)->toBe(JobStatus::Agreed)
        ->and(Jobs::load($a, (string) $fromSmsThread->data['job_id'])->source_channel)->toBe('sms')
        ->and($enquiryByAssistant->outcome)->toBe(Outcome::Ok);
});

it('parťák, který jedná za uživatele, importuje starou zakázku přes chat i s jiným stavem než poptávka', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $imported = Jobs::run($a, new CreateJob($customer, 'Koupelna 2024', status: JobStatus::Completed), actor: Actor::assistantFor($a->id, Proposals::tradesman($a)));

    expect($imported->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, (string) $imported->data['job_id'])->status)->toBe(JobStatus::Completed);
});

it('události zakázky nesou typovanou vazbu job_id, jiné agregáty ne', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $jobId = Jobs::create($a, $customer);

    $jobEvents = CompanyContext::run($a->id, fn () => DB::table('domain_events')->where('type', 'like', 'job.%')->pluck('job_id')->all());
    $personEvents = CompanyContext::run($a->id, fn () => DB::table('domain_events')->where('type', 'like', 'person.%')->pluck('job_id')->all());

    expect($jobEvents)->toBe([$jobId])
        ->and($personEvents)->not->toBe([])
        ->and(array_unique($personEvents))->toBe([null]);
});
