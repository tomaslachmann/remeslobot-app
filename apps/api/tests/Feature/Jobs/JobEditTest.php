<?php

use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Oprava zakázky po založení: přejmenování a změna zákazníka. Změna zákazníka se odmítne, kdyby měla
 * dát nesmysl: odeslaná nabídka, vystavený doklad, platný odkaz do portálu, termín držící čas.
 */

/** @return array{0: Company, 1: string, 2: string, 3: string} firma, zákazník, jiný člověk a zakázka */
function editScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jan Novák', '777123456');
    $other = People::create($company, 'Jana Nováková', '602111222', roles: []);

    return [$company, $customer, $other, Jobs::create($company, $customer)];
}

/** Kódy blokátorů z odmítnutí, nebo `null`, když změna prošla. */
function editBlockers($result): ?array
{
    return $result->outcome === Outcome::Rejected && $result->data['code'] === 'customer_change_blocked'
        ? $result->data['blockers']
        : null;
}

it('přejmenuje zakázku, posune verzi a zapíše událost bez názvu', function () {
    [$company, , , $job] = editScene();

    $result = Jobs::run($company, new RenameJob($job, '  Koupelna Novákovi  ', 1));

    $events = Jobs::events($company);
    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data['version'])->toBe(2)
        ->and(Jobs::load($company, $job)->title)->toBe('Koupelna Novákovi')
        ->and($events[1]['type'])->toBe('job.renamed')
        ->and($events)->toContainNoPersonalData(['Koupelna Novákovi']);
});

it('stejný název nemění nic a meze názvu jsou jako při založení', function () {
    [$company, , , $job] = editScene();

    $same = Jobs::run($company, new RenameJob($job, 'Koupelna Nováková', 1));
    $empty = Jobs::run($company, new RenameJob($job, '   ', 1));
    $long = Jobs::run($company, new RenameJob($job, str_repeat('x', 256), 1));
    $stale = Jobs::run($company, new RenameJob($job, 'Nový název', 7));

    expect($same->outcome)->toBe(Outcome::Ok)
        ->and($same->data['version'])->toBe(1)
        ->and($empty->data['code'])->toBe('invalid_title')
        ->and($long->data['code'])->toBe('invalid_title')
        ->and($stale->outcome)->toBe(Outcome::Conflict)
        ->and(Jobs::load($company, $job)->title)->toBe('Koupelna Nováková')
        ->and(Jobs::events($company))->toHaveCount(1);
});

it('uzavřenou zakázku nepřejmenuje ani jí nezmění zákazníka', function () {
    [$company, , $other, $job] = editScene();
    Jobs::run($company, new AdvanceJobStatus($job, JobStatus::Lost, CloseReason::Other));
    $version = Jobs::load($company, $job)->version;

    $rename = Jobs::run($company, new RenameJob($job, 'Jiný název', $version));
    $change = Jobs::run($company, new ChangeJobCustomer($job, $other, $version));

    expect($rename->data['code'])->toBe('job_closed')
        ->and($change->data['code'])->toBe('job_closed');
});

it('změní zákazníka na jiného člověka firmy a dá mu roli zákazník', function () {
    [$company, $customer, $other, $job] = editScene();

    $result = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));

    $loaded = Jobs::load($company, $job);
    $events = Jobs::events($company);
    $roles = CompanyContext::run($company->id, fn () => DB::table('person_roles')->where('person_id', $other)->pluck('role')->all());
    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($loaded->customer_person_id)->toBe($other)
        ->and($loaded->version)->toBe(2)
        ->and($roles)->toContain(PersonRole::Customer->value)
        ->and($events[1]['type'])->toBe('job.customer_changed')
        ->and($events[1]['payload'])->toEqual(['previous_customer_person_id' => $customer, 'customer_person_id' => $other]);
});

it('stejného zákazníka nemění; kontaktní osobu zakázky zákazníkem neudělá; sloučeného odmítne', function () {
    [$company, $customer, $other, $job] = editScene();
    $merged = People::create($company, 'Jana H.', '602333444', roles: []);
    People::merge($company, $merged, $other);
    $contact = People::create($company, 'Petr Kontakt', '603111222', roles: []);
    Jobs::run($company, new AddJobContact($job, $contact));

    $same = Jobs::run($company, new ChangeJobCustomer($job, $customer, 2));
    $isContact = Jobs::run($company, new ChangeJobCustomer($job, $contact, 2));
    $gone = Jobs::run($company, new ChangeJobCustomer($job, $merged, 2));
    $stale = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));

    expect($same->outcome)->toBe(Outcome::Ok)
        ->and($same->data['version'])->toBe(2)
        ->and($isContact->data['code'])->toBe('customer_is_contact')
        ->and($gone->data['code'])->toBe('person_merged')
        ->and($stale->outcome)->toBe(Outcome::Conflict)
        ->and(Jobs::load($company, $job)->customer_person_id)->toBe($customer);
});

it('zakázku jiné firmy nepřejmenuje', function () {
    [, , , $job] = editScene();
    [, $foreign] = Companies::two();

    expect(fn () => Jobs::run($foreign, new RenameJob($job, 'Cizí název', 1)))->toThrow(ModelNotFoundException::class);
});

it('člověka z jiné firmy jako zákazníka nepřijme', function () {
    [$company, , , $job] = editScene();
    [, $foreign] = Companies::two();
    $stranger = People::create($foreign, 'Cizí', '608111222');

    expect(fn () => Jobs::run($company, new ChangeJobCustomer($job, $stranger, 1)))->toThrow(ModelNotFoundException::class);
});

it('odmítne změnu zákazníka u odeslané nabídky, koncept nabídky nevadí', function () {
    [$company, , $other] = editScene();
    $quote = Quotes::create($company, '777999888');
    $job = Quotes::load($company, $quote)->job_id;

    $draft = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));
    Quotes::setState($company, $quote, 'sent');
    $sent = Jobs::run($company, new ChangeJobCustomer($job, People::create($company, 'Další', '604111222', roles: []), 2));

    Quotes::setState($company, $quote, 'declined');
    $declined = Jobs::run($company, new ChangeJobCustomer($job, People::create($company, 'Třetí', '605111222', roles: []), 2));

    expect($draft->outcome)->toBe(Outcome::Ok)
        ->and(editBlockers($sent))->toBe(['quote_sent'])
        ->and(editBlockers($declined))->toBe(['quote_sent']);
});

it('odmítne změnu zákazníka u vystaveného dokladu, koncept dokladu nevadí', function () {
    [$company, , $other, $job] = editScene();
    $draft = DocumentDrafts::create($company, job: $job);

    $withDraft = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));
    DocumentDrafts::issue($company, $draft);
    $issued = Jobs::run($company, new ChangeJobCustomer($job, People::create($company, 'Další', '604111222', roles: []), 2));

    expect($withDraft->outcome)->toBe(Outcome::Ok)
        ->and(editBlockers($issued))->toBe(['document_issued']);
});

it('odmítne změnu zákazníka u platného odkazu do portálu, zrušený odkaz nevadí', function () {
    [$company, $customer, $other, $job] = editScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $link = app(PortalLinks::class)->open($token);

    $active = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));
    CompanyActions::run($company, new RevokePortalLink((string) $link?->id), actor: Rules::tradesman($company));
    $revoked = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));

    expect(editBlockers($active))->toBe(['portal_link_active'])
        ->and($revoked->outcome)->toBe(Outcome::Ok);
});

it('odkaz do portálu kontaktní osoby změně zákazníka nevadí', function () {
    [$company, , $other, $job] = editScene();
    $contact = People::create($company, 'Petr Kontakt', '603111222', roles: []);
    Jobs::run($company, new AddJobContact($job, $contact));
    app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $contact);

    $result = Jobs::run($company, new ChangeJobCustomer($job, $other, 2));

    expect($result->outcome)->toBe(Outcome::Ok);
});

it('odmítne změnu zákazníka u termínu, který drží čas, uvolněný termín nevadí', function () {
    $scene = Appointments::scene();
    $other = People::create($scene->company, 'Jana Nováková', '602111222', roles: []);
    $id = $scene->held($scene->tradesman(), Appointments::slot(CarbonImmutable::now('Europe/Prague')->addWeeks(3)->setTime(10, 0)->format('Y-m-d H:i')));

    $held = Jobs::run($scene->company, new ChangeJobCustomer($scene->jobId, $other, 1));
    Appointments::ok($scene->release($scene->tradesman(), $id));
    $released = Jobs::run($scene->company, new ChangeJobCustomer($scene->jobId, $other, 1));

    expect(editBlockers($held))->toBe(['appointment_active'])
        ->and($released->outcome)->toBe(Outcome::Ok);
});

it('vypíše všechny blokující vazby najednou', function () {
    [$company, $customer, $other, $job] = editScene();
    DocumentDrafts::issue($company, DocumentDrafts::create($company, job: $job));
    app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $result = Jobs::run($company, new ChangeJobCustomer($job, $other, 1));

    expect(editBlockers($result))->toBe(['document_issued', 'portal_link_active'])
        ->and(Jobs::load($company, $job)->customer_person_id)->toBe($customer);
});
