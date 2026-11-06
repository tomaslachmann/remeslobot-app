<?php

use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobSources;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Kontaktní osoby zakázky (CONTEXT: Kontaktní osoba): přidání, odebrání, množinové přidání,
 * zákaz zákazníka jako vlastního kontaktu a složený cizí klíč, který nedovolí osobu z jiné firmy.
 */

it('připojí kontaktní osobu s poznámkou a zapíše událost bez osobních údajů', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contact = People::create($a, 'Jana Nováková', '602111222', roles: []);

    $result = Jobs::run($a, new AddJobContact($jobId, $contact, 'Manželka, domlouvá termíny'));

    $job = Jobs::load($a, $jobId);
    $events = Jobs::events($a);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data['added'])->toBeTrue()
        ->and($job->version)->toBe(2)
        ->and($job->contacts)->toHaveCount(1)
        ->and($job->contacts->first()->person_id)->toBe($contact)
        ->and($job->contacts->first()->note)->toBe('Manželka, domlouvá termíny')
        ->and($events[1]['type'])->toBe('job.contact_added')
        ->and($events[1]['payload'])->toBe(['person_id' => $contact])
        ->and($events)->toContainNoPersonalData(['Manželka, domlouvá termíny', 'Jana Nováková', '602111222']);
});

it('zákazníka nepřipojí jako kontaktní osobu vlastní zakázky', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $jobId = Jobs::create($a, $customer);

    $result = Jobs::run($a, new AddJobContact($jobId, $customer, 'Sám sobě'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('contact_is_customer')
        ->and(Jobs::load($a, $jobId)->contacts)->toHaveCount(0)
        ->and(Jobs::events($a))->toHaveCount(1);
});

it('tutéž osobu nepřipojí dvakrát a verzi neposune', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contact = People::create($a, 'Jana Nováková', '602111222', roles: []);

    $first = Jobs::run($a, new AddJobContact($jobId, $contact));
    $second = Jobs::run($a, new AddJobContact($jobId, $contact, 'Jiná poznámka'));

    expect($first->data['added'])->toBeTrue()
        ->and($second->data['added'])->toBeFalse()
        ->and($second->data['contact_id'])->toBe($first->data['contact_id'])
        ->and($second->data['version'])->toBe(2)
        ->and(Jobs::load($a, $jobId)->contacts)->toHaveCount(1)
        ->and(Jobs::events($a))->toHaveCount(2);
});

it('odebere kontaktní osobu a událost zapíše; podruhé už nic nezmění', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contact = People::create($a, 'Jana Nováková', '602111222', roles: []);
    Jobs::run($a, new AddJobContact($jobId, $contact));

    $removed = Jobs::run($a, new RemoveJobContact($jobId, $contact));
    $again = Jobs::run($a, new RemoveJobContact($jobId, $contact));

    expect($removed->data['removed'])->toBeTrue()
        ->and($removed->data['version'])->toBe(3)
        ->and($again->data['removed'])->toBeFalse()
        ->and($again->data['version'])->toBe(3)
        ->and(Jobs::load($a, $jobId)->contacts)->toHaveCount(0)
        ->and(array_column(Jobs::events($a), 'type'))->toBe(['job.created', 'job.contact_added', 'job.contact_removed']);
});

it('odebrání s ID, které není UUID, je 404, ne chyba databáze', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    expect(fn () => Jobs::run($a, new RemoveJobContact($jobId, 'neni-uuid')))->toThrow(ModelNotFoundException::class);
});

it('osobu z jiné firmy nepřipojí: její ID u této firmy neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contactB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($a, new AddJobContact($jobId, $contactB)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::load($a, $jobId)->contacts)->toHaveCount(0);
});

it('složený cizí klíč odmítne kontakt s odkazem na osobu jiné firmy', function () {
    [$a, $b] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $personB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($a, new InsertRow('job_contacts', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'job_id' => $jobId,
        'person_id' => $personB,
    ])))->toThrow(QueryException::class, 'foreign key');
});

it('složený cizí klíč odmítne zakázku s odkazem na zákazníka jiné firmy', function () {
    [$a, $b] = Companies::two();
    $personB = People::create($b, 'Jana Nováková', '602111222', roles: []);

    expect(fn () => Jobs::run($a, new InsertRow('jobs', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'customer_person_id' => $personB,
        'title' => 'Koupelna',
        'status' => 'enquiry',
        'source_channel' => JobSources::MANUAL,
        'version' => 1,
    ])))->toThrow(QueryException::class, 'foreign key');
});
