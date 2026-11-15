<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Location\GeoPoint;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Výchozí místo člena zákazník nikdy nevidí (#819): v tahu Báry se zákazníkem není v kontextu,
 * v popisech nástrojů ani ve výsledku volných oken, odkud se jednou budou počítat dojezdy (#143).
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
        ->and($seen)->toContain(FreeSlotsTool::NAME)
        ->not->toContain('Zahradní')
        ->not->toContain('Horní Lhota')
        ->not->toContain('home_base')
        ->not->toContain('49.5938')
        ->not->toContain('17.2509');
});
