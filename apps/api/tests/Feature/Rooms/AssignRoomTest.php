<?php

use App\Domain\Actions\Outcome;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\PersonalData;
use Tests\Support\Rooms;

it('přiřadí anonymní místnost a sloučí zprávy s existující místností v pořadí', function () {
    [$company] = Firmy::dve();
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::sms($company, '+420731000111', 'první');
    $anonymous = new IncomingMessage('phone', 'telnyx', 'skryta-1', 'druhá', conversationKey: 'call-1');
    $second = Rooms::receive($company, $anonymous);
    $third = Rooms::sms($company, '+420731000111', 'třetí');

    $result = CompanyActions::run($company, new AssignRoom($second->roomId, $person));

    expect($result->ok())->toBeTrue()
        ->and($result->data['room_id'])->toBe($first->roomId)
        ->and(Rooms::message($company, $second->messageId)->room_id)->toBe($first->roomId)
        ->and(CompanyContext::run($company->id, fn () => array_map(fn ($m) => $m->id, app(RoomTimeline::class)->history($first->roomId, null, null, 20))))
        ->toBe([$first->messageId, $second->messageId, $third->messageId]);

    $duplicate = Rooms::receive($company, $anonymous);
    $next = Rooms::hiddenCall($company, 'call-1', 'čtvrtá');
    expect($duplicate->duplicate)->toBeTrue()->and($duplicate->roomId)->toBe($first->roomId)
        ->and($next->roomId)->toBe($first->roomId);
    $events = CompanyActions::events($company, 'room.assigned');
    expect($events)->toHaveCount(1)->and($events[0]['payload'])->toEqual(['target_room_id' => $first->roomId, 'person_id' => $person])
        ->and(PersonalData::found($events, ['Jana', '+420731000111', 'druhá']))->toBe([]);
});

it('přiřadí místnost nově založenému člověku i bez klíče rozhovoru', function () {
    [$company] = Firmy::dve();
    $incoming = new IncomingMessage('phone', 'telnyx', 'bez-klice', 'vzkaz');
    $message = Rooms::receive($company, $incoming);
    $person = CompanyActions::run($company, new CreatePerson('Nová Jana'))->data['person_id'];
    $result = CompanyActions::run($company, new AssignRoom($message->roomId, $person));
    expect($result->ok())->toBeTrue()
        ->and(Rooms::message($company, $message->messageId)->room_id)->toBe($result->data['room_id'])
        ->and(Rooms::receive($company, $incoming)->duplicate)->toBeTrue()
        ->and(CompanyActions::run($company, new AssignRoom($message->roomId, $person))->outcome)->toBe(Outcome::Rejected);
});

it('nepřiřadí cizí místnost ani cizího člověka', function () {
    [$a, $b] = Firmy::dve();
    $aRoom = Rooms::hiddenCall($a, 'a');
    $bRoom = Rooms::hiddenCall($b, 'b');
    $aPerson = People::create($a, 'A', '+420731000111');
    $bPerson = People::create($b, 'B', '+420731000222');
    expect(fn () => CompanyActions::run($a, new AssignRoom($bRoom->roomId, $aPerson)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($a, new AssignRoom($aRoom->roomId, $bPerson)))->toThrow(ModelNotFoundException::class)
        ->and(Rooms::message($a, $aRoom->messageId)->room_id)->toBe($aRoom->roomId);
});
