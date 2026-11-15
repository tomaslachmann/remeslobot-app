<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Quarantine\QuarantineReplies;

/*
 * Karanténa ve světě eval běhu (#105): zprávy seedu mají pevný výsledek bez modelu, hraná zpráva
 * zákazníka jde karanténou z kontejneru jako v aplikaci.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Svět běhu vzniká jen nad databází evalu: testovací databáze ji tu zastoupí (jako BackgroundWorkTest).
    config(['ai.evals.database' => DB::scalar('select current_database()')]);
    app()->bind(Quarantine::class, ModelQuarantine::class);
});

it('seed jde bez modelu, hraná zpráva zákazníka karanténou z aplikace', function () {
    $fake = FakeModel::swap([QuarantineReplies::read()]);
    $world = app(TurnWorlds::class)->create('Hájek instalatérství');

    $world->receive('sms', '+420731000111', 'Dobrý den, kape mi baterie.');
    $seed = $world->read(fn () => RoomMessage::query()->sole());
    expect($fake->prompts())->toBe([]);

    $world->receiveFromCustomer('Šlo by to ve čtvrtek?');
    $played = $world->read(fn () => RoomMessage::query()->where('body', 'Šlo by to ve čtvrtek?')->sole());

    expect($fake->prompts())->toHaveCount(1)
        ->and($fake->prompts()[0]->purpose)->toBe(ModelQuarantine::PURPOSE)
        ->and($seed->extraction()?->toArray())->toMatchArray(['status' => 'read', 'intent' => '', 'injection_suspected' => false])
        ->and($played->extraction()?->toArray())->toEqual(QuarantineReplies::fields() + ['status' => 'read']);
});
