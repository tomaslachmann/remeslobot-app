<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Events\EventLog;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Nabídnuté časy (#714) zapisuje akce s firmou akce (#756 A9). Test ověřuje jen vlastnosti, které jde
 * pozorovat: časy mají firmu akce a mimo `CompanyContext::run()` akce selže nahlas a nic nezapíše
 * (selže už na čtení nastavení kalendáře, před zápisem). Rozdíl mezi `CompanyContext::current()`
 * a `$context->companyId()` pozorovat nejde, v `Actions::run` jsou vždy stejné: A9 je sjednocení
 * švu bez zabíjející mutace.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

it('časy nabídky mají firmu akce; mimo CompanyContext::run() akce selže nahlas a nic nezapíše', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot('2026-11-11 08:00');
    $message = TimeOfferFixtures::offer($scene, $during);
    $offer = new RecordTimeOffers($scene->customerId, $message, CarbonImmutable::now()->toIso8601String(), TimeOfferFixtures::rows($scene, $during));
    $context = new ActionContext(Actor::system($scene->company->id), (string) Str::uuid7(), app(EventLog::class));

    expect(fn () => CompanyContext::actingFor($scene->company->id, fn () => $offer->handle($context)))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('time_offers')->pluck('company_id')->all()))->toBe([$scene->company->id]);
});
