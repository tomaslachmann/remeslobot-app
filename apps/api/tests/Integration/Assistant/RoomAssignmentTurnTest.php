<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);
beforeEach(fn () => Turns::registerTestModules());

it('přesun během běžícího cílového tahu nevrátí starou zprávu ani nepřeskočí další', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::sms($company, '+420731000111', 'J1');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'H', conversationKey: 'h'));
    $second = Rooms::sms($company, '+420731000111', 'J2');
    $model = FakeModel::swap([
        function () use ($company, $hidden, $person) {
            CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));

            return Reply::withText('Dobře.');
        },
        ReplyTurns::forcedFails(),
        Reply::withText('Dobře znovu.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($company, $first->roomId);
    $third = Rooms::sms($company, '+420731000111', 'J3');
    Turns::run($company, $first->roomId);
    $turns = Turns::all($company);
    expect($turns)->toHaveCount(2)->and($turns[0]->last_input_id)->toBe($second->messageId)
        ->and($turns[1]->after_input_id)->toBe($second->messageId)->and($turns[1]->last_input_id)->toBe($third->messageId)
        ->and(Turns::inputsOf($model->prompts()[2]))->not->toContain('H')->toContain('J3');
});

it('již vyřízená zpráva ze zdrojové místnosti se po přiřazení nezpracuje znovu', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'tajná zpráva', conversationKey: 'h'));
    // Místnost bez člověka vynucenou odpověď nedostane, přiřazená ano (#1070).
    $model = FakeModel::swap([Reply::withText('Předám.'), Reply::withText('Předám další.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $hidden->roomId);
    $assigned = CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    $next = Rooms::sms($company, '+420731000111', 'nová zpráva');
    Turns::run($company, $assigned->data['room_id']);
    expect(Turns::inputsOf($model->prompts()[1]))->not->toContain('tajná zpráva')->toContain('nová zpráva')
        ->and(Turns::all($company)[1]->last_input_id)->toBe($next->messageId);
});

it('starý job nepřevezme vstupy cílové místnosti po přiřazení', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $old = Rooms::receive($company, new IncomingMessage('sms', 'test', 'old-job', 'H', conversationKey: 'old'));
    $jana = Rooms::sms($company, '+420731000111', 'J1');
    $model = FakeModel::swap([Reply::withText('Vyřízeno.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $jana->roomId);
    CompanyActions::run($company, new AssignRoom($old->roomId, $person));
    expect(Turns::run($company, $old->roomId))->toBeFalse()
        ->and($model->prompts())->toHaveCount(2)->and(Turns::all($company))->toHaveCount(1);
});

it('běžící zdrojový tah dokončí svůj vstup a další zprávu obslouží jen cílový tah', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $old = Rooms::receive($company, new IncomingMessage('sms', 'test', 'old-running', 'H', conversationKey: 'old'));
    $target = null;
    $new = null;
    $model = FakeModel::swap([
        function () use ($company, $old, $person, &$target, &$new) {
            $target = CompanyActions::run($company, new AssignRoom($old->roomId, $person))->data['room_id'];
            $new = Rooms::receive($company, new IncomingMessage('sms', 'test', 'new-after', 'N', conversationKey: 'old'));

            return Reply::withText('Předám.');
        },
        ReplyTurns::forcedFails(),
        Reply::withText('Předám další.'),
        ReplyTurns::forcedFails(),
    ]);
    expect(Turns::run($company, $old->roomId))->toBeFalse();
    expect(Turns::run($company, $target))->toBeFalse();
    // Každý tah skončí textem a vynucenou odpovědí mimo schéma (#1070): čtyři volání.
    expect($model->prompts())->toHaveCount(4)->and(Turns::all($company))->toHaveCount(2)
        ->and(Turns::all($company)[1]->last_input_id)->toBe($new->messageId)
        // Druhá šablona předání neodejde, dokud zákazníkovi nepřišla odpověď (#1182).
        ->and(Turns::outbound($company, $target))->toHaveCount(1);
});

it('pád po přesunu obnoví běžící zdrojový tah s jeho původním vstupem', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'resume', 'původní H', conversationKey: 'resume'));
    $model = FakeModel::swap([
        function () use ($company, $hidden, $person) {
            CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));

            return Reply::withToolCall('lookup', [], id: 'call_lookup');
        },
        Reply::withText('Vyřízeno.'),
        ReplyTurns::forcedFails(),
    ]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($company, $hidden->roomId))->toThrow(RuntimeException::class);
    expect(Turns::run($company, $hidden->roomId))->toBeFalse()
        ->and(Turns::all($company))->toHaveCount(1)
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('původní H');
});

it('odpověď již běžícího tahu se po přiřazení odešle Janě', function () {
    [$company] = Companies::two();
    Outbound::registerTestModules();
    Outbound::at('2026-11-03 10:00');
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing-sms', 'H', conversationKey: 'ongoing'));
    $model = FakeModel::swap([function () use ($company, $hidden, $person) {
        CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));

        return Reply::withText('Předám.');
    }, ReplyTurns::forcedFails()]);
    try {
        Turns::run($company, $hidden->roomId);
        Outbound::dispatch('2026-11-03 10:02');
        // Přiřazená místnost už má člověka, tak tah dostane i vynucenou odpověď (#1070).
        expect($model->prompts())->toHaveCount(2)
            ->and(Outbound::sms()[0]['phone'])->toBe('+420731000111');
    } finally {
        Outbound::resetClock();
    }
});
