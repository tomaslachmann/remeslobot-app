<?php

use App\Domain\People\PersonLookup;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Users\SignIns;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 08:15', 'UTC'));
    $this->phone = SignIns::freshPhone();
    $token = SignIns::newUser($this, $this->phone);
    $this->company = $this->withToken($token)->getJson('/api/me')->assertOk()->json('companies.0.id');
});

/** @return array{room: string|null, channel: string|null} místnost zákazníka a kanál, kterým mu jde psát */
function demoReach(string $company, string $phone): array
{
    return CompanyContext::run($company, function () use ($phone): array {
        $person = app(PersonLookup::class)->byIdentifier('phone', $phone);
        $room = $person === null ? null : RoomCustomer::roomIdOfPerson($person->id);

        return ['room' => $room, 'channel' => $room === null ? null : app(CustomerOutbox::class)->offer($room)->replyChannel];
    });
}

it('po seedu mají ukázkoví zákazníci místnost a kanál, kterým jim jde psát (#1187)', function (string $phone) {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    $reach = demoReach($this->company, $phone);
    expect($reach['room'])->toBeString()->and($reach['channel'])->toBe('sms');
})->with(['Jana Nováková' => '+420777000111', 'Petr Dvořák' => '+420777000222']);

it('opakovaný seed místnost ani zprávu nezdvojí', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    $first = demoReach($this->company, '+420777000111');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    expect(demoReach($this->company, '+420777000111'))->toBe($first)
        ->and(CompanyContext::run($this->company, fn () => DB::table('room_messages')->count()))->toBe(2);
});

it('seed místnosti nespustí tah zákazníka ani podnět', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    expect(CompanyContext::run($this->company, fn () => [
        DB::table('domain_events')->where('type', 'room.message_received')->count(),
        DB::table('assistant_cues')->count(),
        DB::table('assistant_turns')->count(),
    ]))->toBe([0, 0, 0]);
});
