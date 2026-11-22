<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\WithdrawHeldTime;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\PortalSteps;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Aktér z odkazu do portálu a termíny (#35, ADR 0047): strop hlídá i zakázku odkazu, takže na termín
 * jiné zakázky téhož zákazníka nedosáhne, a kontaktní osoba zakázky smí s termínem totéž co zákazník
 * (zakladatel 22. 11. 2026: „Totéž co zákazník“). „Teď“ je pondělí 9. 11. 2026 10:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** Příjemce odkazu: zákazník zakázky scény, nebo její kontaktní osoba. */
function portalRecipient(Appointments $scene, bool $viaContact): string
{
    if (! $viaContact) {
        return $scene->customerId;
    }
    $contact = People::create($scene->company, 'Petr Výbor', '+420777000222');
    Jobs::run($scene->company, new AddJobContact($scene->jobId, $contact));

    return $contact;
}

/** Aktér z odkazu na zakázku scény pro příjemce `$personId`, jak ho dá portál. */
function portalAppointmentActor(Appointments $scene, string $personId): Actor
{
    $links = app(PortalLinks::class);
    $link = $links->open($links->issue($scene->tradesman(), $scene->jobId, $personId)) ?? throw new LogicException('Odkaz se neotevřel.');

    return CompanyContext::run($scene->company->id, fn () => $links->actor($link));
}

it('příjemce odkazu potvrdí nabídnutý čas, navrhne jiný, zruší domluvený a po uvolnění podrží nový čas', function (bool $viaContact) {
    $scene = Appointments::scene();
    $actor = portalAppointmentActor($scene, portalRecipient($scene, $viaContact));
    $offered = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->confirm($actor, $offered));
    $moved = Appointments::id(Appointments::ok($scene->propose($actor, $offered, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($scene->cancel($actor, $offered));
    $held = $scene->held($actor, Appointments::slot('2026-11-13 09:00'));

    expect($actor->ceiling?->jobId)->toBe($scene->jobId)
        ->and($scene->load($offered)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->load($moved)->replaces_appointment_id)->toBe($offered)
        ->and($scene->load($held)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('na termín jiné zakázky téhož zákazníka aktér z odkazu nedosáhne a nic se nezmění', function (bool $viaContact) {
    $scene = Appointments::scene();
    $actor = portalAppointmentActor($scene, portalRecipient($scene, $viaContact));
    $other = new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková'));
    $offered = $other->held($other->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $agreed = $other->agreed(Appointments::slot('2026-11-12 09:00'));

    expect($other->confirm($actor, $offered)->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($other->decline($actor, $offered)->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($other->propose($actor, $agreed, Appointments::slot('2026-11-13 09:00'))->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($other->cancel($actor, $agreed)->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($other->hold($actor, Appointments::slot('2026-11-16 09:00'))->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($other->load($offered)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($other->load($agreed)->state)->toBe(AppointmentState::Agreed)
        ->and(Jobs::count($scene->company, 'appointments'))->toBe(2);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('akci, která zakázku nedeklaruje, strop odkazu nepustí ani nad zakázkou odkazu (fail-closed)', function () {
    $scene = Appointments::scene();
    $actor = portalAppointmentActor($scene, $scene->customerId);
    $held = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = app(Actions::class)->run($actor, new WithdrawHeldTime($held, $scene->load($held)->version), 'test:portal:withdraw');

    expect($result->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($scene->load($held)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('člověk, který k zakázce nepatří, s jejími termíny přes odkaz nejedná', function () {
    $scene = Appointments::scene();
    $stranger = People::create($scene->company, 'Karel Cizí', '+420777000333');
    $offered = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    expect(fn () => $scene->confirm(Actor::customerLink($scene->company->id, $stranger), $offered))->toThrow(ModelNotFoundException::class)
        ->and($scene->load($offered)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('strop odkazu zúží na zakázku jen rozsah: verdikt, zákazník i povolení oblasti zůstanou', function () {
    $scene = Appointments::scene();
    $ceiling = portalAppointmentActor($scene, $scene->customerId)->ceiling;

    expect([$ceiling?->limit, $ceiling?->personId, $ceiling?->scoped, $ceiling?->grantsArea(), $ceiling?->jobId])
        ->toBe([Verdict::Execute, $scene->customerId, true, false, $scene->jobId]);
});

it('zakázku stropu a akce porovná bez ohledu na velikost písmen v ID', function () {
    $job = strtolower((string) Str::uuid7());
    $ceiling = VerdictCeiling::gate(Verdict::Execute, null, false);

    expect($ceiling->onJob(strtoupper($job))->jobRefusal(fn () => $job))->toBeNull()
        ->and($ceiling->onJob($job)->jobRefusal(fn () => strtoupper($job)))->toBeNull()
        ->and($ceiling->onJob($job)->jobRefusal(fn () => (string) Str::uuid7())?->reasonCode)->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($ceiling->jobRefusal(fn () => throw new LogicException('Strop bez zakázky se na zakázku akce neptá.')))->toBeNull();
});

it('krok z registru dostane aktéra odkazu se stropem zakázky a zákazníka odkazu', function (bool $viaContact) {
    $scene = Appointments::scene();
    $recipient = portalRecipient($scene, $viaContact);
    $token = app(PortalLinks::class)->issue($scene->tradesman(), $scene->jobId, $recipient);
    // Testovací krok jen v registru tohoto testu: zapamatuje si aktéra, kterého mu jádro portálu předalo.
    $step = new class implements PortalStep
    {
        public ?Actor $actor = null;

        public function name(): string
        {
            return 'test_record_actor';
        }

        public function run(Actor $actor, PortalLink $link, PortalStepInput $input): Result
        {
            $this->actor = $actor;

            return new Result(Outcome::Ok, null);
        }
    };
    app()->instance('test.portal_step', $step);
    app()->tag(['test.portal_step'], CustomerPortalServiceProvider::STEPS);
    app()->forgetInstance(PortalSteps::class);

    test()->post("/p/{$token}", ['step' => 'test_record_actor', 'subject' => (string) Str::uuid7(), 'key' => (string) Str::uuid7(), 'version' => 1])->assertRedirect();

    expect([$step->actor?->kind, $step->actor?->id, $step->actor?->companyId])->toBe([ActorKind::CustomerLink, $recipient, $scene->company->id])
        ->and([$step->actor?->ceiling?->limit, $step->actor?->ceiling?->personId, $step->actor?->ceiling?->jobId])
        ->toBe([Verdict::Execute, $scene->customerId, $scene->jobId]);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);
