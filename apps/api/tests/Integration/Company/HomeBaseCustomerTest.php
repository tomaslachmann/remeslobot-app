<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Location\GeoPoint;
use App\Domain\Rooms\Room;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * Výchozí místo člena zákazník nikdy nevidí (#819): v tahu Báry se zákazníkem není v kontextu,
 * v popisech nástrojů ani ve výsledku volných oken, kde se z něj počítá cesta k zákazníkovi a zpět (#143).
 * „Teď“ je pondělí 9. 11. 2026 10:00. Model je fake, test čte jen to, co by model dostal.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

it('tah se zákazníkem nedostane adresu ani polohu výchozího místa řemeslníka', function () {
    $scene = Appointments::scene();
    $homeBase = new HomeBase('Zahradní 77, Horní Lhota', point: new GeoPoint(49.5938, 17.2509));
    $set = app(Actions::class)->run(Actor::tradesman($scene->company->id, $scene->workerId), new SetHomeBase($homeBase, 1));
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    // Zákazník má ověřené místo a cesta je známá: výsledek nese minuty z výchozího místa, místo samo ne.
    $site = new GeoPoint(49.1951, 16.6068);
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, 'Dlouhá 12, Brno', offeredPlaceIds: ['place-site'])));
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, null, 'place-site')));
    app(FakeGeocoding::class)->add(new GeocodedPlace('place-site', 'Dlouhá 12, Brno', null, null, null, null, 'CZ', $site));
    app(FakeRouting::class)->answer($homeBase->point, $site, DrivingRoute::found(1800, 30000));
    app(FakeRouting::class)->answer($site, $homeBase->point, DrivingRoute::found(1800, 30000));
    RecordingDecision::forget();
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-09', 'to' => '2026-11-15'], id: 'call_slots'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($scene->company, $room);

    $output = RecordingDecision::output('call_slots');
    // Všechno, co model v tahu dostal: systém, prefix, nástroje, zprávy i výsledek nástroje.
    $seen = print_r($model->prompts(), true).$output->text;
    expect($set->ok())->toBeTrue()
        ->and($output->isError)->toBeFalse()
        // Třetí je vynucená odpověď (#1070): i ta nese, co model v tahu viděl.
        ->and($model->prompts())->toHaveCount(3)
        ->and($output->text)->toContain('"drive_from_home_minutes":30')
        ->and($seen)->toContain(FreeSlotsTool::NAME)
        ->not->toContain('Zahradní')
        ->not->toContain('Horní Lhota')
        ->not->toContain('home_base')
        ->not->toContain('49.5938')
        ->not->toContain('17.2509');
});
