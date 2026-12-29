<?php

use App\Domain\Actions\Actor;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * V místnosti zákazníka píše i jeho kontaktní osoba (#137). Reakce na zprávu jednoho z nich není reakcí na zprávu druhého
 * ({@see RoomResponses::respondedTo()}): jinak by ten, komu nikdo neodpověděl, nedostal ani šablonu předání (#2064, mutace č. 10 z #2247).
 *
 * | Situace | Na zprávu zákazníka | Na zprávu kontaktní osoby |
 * |---|---|---|
 * | psal on, pak ona, a zpráva odešla jí | bez reakce | má reakci |
 * | psala ona, pak on, a zpráva odešla jemu | má reakci | bez reakce |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
});

afterEach(fn () => Outbound::resetClock());

it('zpráva jednomu z nich není reakce na dřívější zprávu druhého', function (bool $toContact) {
    $scene = Appointments::scene();
    $contact = People::create($scene->company, 'Jana Nováková', '+420602111222', roles: []);
    expect(Jobs::run($scene->company, new AddJobContact($scene->jobId, $contact))->ok())->toBeTrue();
    $his = fn () => Rooms::sms($scene->company, '777123456', 'Kolik mám zaplatit?');
    $hers = fn () => Rooms::sms($scene->company, '+420602111222', 'Kdy přijedete?');

    // Dřív psal ten, kdo odpověď nedostane: pozdější zpráva druhého a odpověď na ni ho nesmí odbavit.
    [$waiting, $answered] = $toContact ? [$his(), $hers()] : [$hers(), $his()];
    expect($waiting->roomId)->toBe($answered->roomId);
    $sent = app(CustomerOutbox::class)->send(Actor::assistant($scene->company->id), (string) $answered->roomId, new CheckedReply('Ve čtvrtek dopoledne.'), InitiatedBy::Tradesman, null, 'test:answer', (string) $answered->messageId);
    $responded = fn (?string $input): bool => CompanyContext::run($scene->company->id, fn () => app(RoomResponses::class)->respondedTo((string) $answered->roomId, (string) $input));

    expect($sent->ok())->toBeTrue()
        ->and($responded($answered->messageId))->toBeTrue()
        ->and($responded($waiting->messageId))->toBeFalse();
})->with(['odpověď jí' => [true], 'odpověď jemu' => [false]]);
