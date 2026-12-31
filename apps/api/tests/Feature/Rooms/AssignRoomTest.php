<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\PersonalData;
use Tests\Support\Rooms;
use Tests\Support\Rooms\MoveRoomMessages;
use Tests\Support\Rooms\RecordingOutbound;

it('přiřadí anonymní místnost a sloučí zprávy s existující místností v pořadí', function () {
    [$company] = Companies::two();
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
    [$company] = Companies::two();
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
    [$a, $b] = Companies::two();
    $aRoom = Rooms::hiddenCall($a, 'a');
    $bRoom = Rooms::hiddenCall($b, 'b');
    $aPerson = People::create($a, 'A', '+420731000111');
    $bPerson = People::create($b, 'B', '+420731000222');
    expect(fn () => CompanyActions::run($a, new AssignRoom($bRoom->roomId, $aPerson)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($a, new AssignRoom($aRoom->roomId, $bPerson)))->toThrow(ModelNotFoundException::class)
        ->and(Rooms::message($a, $aRoom->messageId)->room_id)->toBe($aRoom->roomId);
});

it('přesunuté zprávy zůstanou historií, ale další tah vezme jen nepřesunuté vstupy', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::sms($company, '+420731000111', 'J1');
    $moved = Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'H', conversationKey: 'conversation'));
    $second = Rooms::sms($company, '+420731000111', 'J2');
    $other = Rooms::hiddenCall($company, 'other', 'jiná místnost');
    CompanyActions::run($company, new AssignRoom($moved->roomId, strtoupper($person)));
    $subject = app(RoomTurnSubject::class);
    $read = fn (?string $after, ?string $until = null, bool $resume = false, ?string $room = null) => CompanyContext::run($company->id,
        fn () => array_map(fn ($input) => $input->id, $subject->inputs($room ?? $first->roomId, ['sms'], $after, $until, $resume)->items));

    // Skrytá zpráva mezi J1 a J2 není zpětný vstup, J2 zůstane pro další tah.
    expect($read($first->messageId))->toBe([$second->messageId])
        // Ani při běžícím tahu s hranicemi J1..J2 se nepřiplete do jeho vstupů.
        ->and($read($first->messageId, $second->messageId, true))->toBe([$second->messageId])
        // Stejně tak se znovu nezpracuje, pokud ji tah ve zdrojové místnosti už vyřídil.
        ->and($read(null))->toBe([$first->messageId, $second->messageId])
        // Obnova již běžícího zdrojového tahu však musí dokončit původní vstup.
        ->and($read(null, $moved->messageId, true, $moved->roomId))->toBe([$moved->messageId])
        ->and(Rooms::message($company, $other->messageId)->room_id)->toBe($other->roomId);

    $new = Rooms::receive($company, new IncomingMessage('sms', 'test', 'later', 'další', conversationKey: 'conversation'));
    $repeat = Rooms::receive($company, new IncomingMessage('sms', 'test', 'later', 'další', conversationKey: 'conversation'));
    expect($new->roomId)->toBe($first->roomId)->and($repeat->duplicate)->toBeTrue()
        ->and($repeat->messageId)->toBe($new->messageId)
        ->and($read($second->messageId))->toBe([$new->messageId]);
    expect(CompanyActions::run($company, new AssignRoom($first->roomId, $person))->outcome)->toBe(Outcome::Rejected);
});

it('starý odkaz z API a odpověď na původní vstup najdou cílovou místnost', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $message = Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'zpráva', conversationKey: 'browser'));
    $result = CompanyActions::run($company, new AssignRoom($message->roomId, $person));
    $url = "/api/companies/{$company->id}/rooms/{$message->roomId}";
    $this->withToken($owner['token'])->getJson($url)->assertOk()->assertJsonPath('id', $result->data['room_id']);
    $this->withToken($owner['token'])->getJson($url.'/messages')->assertOk()->assertJsonPath('messages.0.id', $message->messageId);

    RecordingOutbound::reset();
    $outbox = app(CustomerOutbox::class);
    $reply = $outbox->send(Actor::assistant($company->id), $message->roomId,
        app(MessageTemplates::class)->render(HandoffTemplate::NAME), InitiatedBy::Reply, null, 'old-room-reply', $message->messageId);
    expect($reply->ok())->toBeTrue()
        ->and(RecordingOutbound::$sent[0]['message']->roomId)->toBe($result->data['room_id']);
});

it('opakovaný sdílený přesun zachová původní místnost pro deduplikaci', function () {
    [$company] = Companies::two();
    $first = People::create($company, 'Jana', '+420731000111');
    $second = People::create($company, 'Petr', '+420731000222');
    $incoming = new IncomingMessage('sms', 'test', 'original', 'obsah', conversationKey: 'call');
    $message = Rooms::receive($company, $incoming);
    $target = Rooms::sms($company, '+420731000222');
    $assigned = CompanyActions::run($company, new AssignRoom($message->roomId, $first));
    CompanyActions::run($company, new MoveRoomMessages($assigned->data['room_id'], $target->roomId));
    expect(Rooms::message($company, $message->messageId)->origin_room_id)->toBe($message->roomId)
        ->and(Rooms::message($company, $message->messageId)->room_id)->toBe($target->roomId)
        ->and(Rooms::receive($company, $incoming)->duplicate)->toBeTrue();
});

it('obnovovaný tah ze staré místnosti dostane historii cílové místnosti', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    Rooms::sms($company, '+420731000111', 'dřívější historie Jany');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'context', 'původní vstup', conversationKey: 'context'));
    CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id,
        AssistantMode::Customer, 'room', $hidden->roomId, null, $hidden->messageId, 'test', CarbonImmutable::now());
    $context = CompanyContext::run($company->id, function () use ($turn) {
        $subject = app(RoomTurnSubject::class);
        $inputs = $subject->inputs($turn->subjectId, ['sms'], null, $turn->lastInputId, resume: true);

        return $subject->describe($turn, $inputs);
    });
    expect($context)->toContain('dřívější historie Jany');
});
