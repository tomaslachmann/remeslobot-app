<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);
beforeEach(fn () => Turns::registerTestModules());

it('přesun během běžícího cílového tahu nevrátí starou zprávu ani nepřeskočí další', function () {
    [$company] = Firmy::dve();
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::sms($company, '+420731000111', 'J1');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'H', conversationKey: 'h'));
    $second = Rooms::sms($company, '+420731000111', 'J2');
    $model = FakeModel::swap([
        function () use ($company, $hidden, $person) {
            CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));

            return Reply::withText('Dobře.');
        },
        Reply::withText('Dobře znovu.'),
    ]);
    Turns::run($company, $first->roomId);
    $third = Rooms::sms($company, '+420731000111', 'J3');
    Turns::run($company, $first->roomId);
    $turns = Turns::all($company);
    expect($turns)->toHaveCount(2)->and($turns[0]->last_input_id)->toBe($second->messageId)
        ->and($turns[1]->after_input_id)->toBe($second->messageId)->and($turns[1]->last_input_id)->toBe($third->messageId)
        ->and(Turns::inputsOf($model->prompts()[1]))->not->toContain('H')->toContain('J3');
});

it('již vyřízená zpráva ze zdrojové místnosti se po přiřazení nezpracuje znovu', function () {
    [$company] = Firmy::dve();
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'tajná zpráva', conversationKey: 'h'));
    $model = FakeModel::swap([Reply::withText('Předám.'), Reply::withText('Předám další.')]);
    Turns::run($company, $hidden->roomId);
    $assigned = CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    $next = Rooms::sms($company, '+420731000111', 'nová zpráva');
    Turns::run($company, $assigned->data['room_id']);
    expect(Turns::inputsOf($model->prompts()[1]))->not->toContain('tajná zpráva')->toContain('nová zpráva')
        ->and(Turns::all($company)[1]->last_input_id)->toBe($next->messageId);
});
