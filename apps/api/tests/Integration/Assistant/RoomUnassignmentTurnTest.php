<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

it('vrácení během běžícího tahu zachová jeho vstup a další zprávu vezme původní místnost', function () {
    Turns::registerTestModules();
    [$company] = Companies::two();
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', 'Původní vstup.', conversationKey: 'test'));
    $model = FakeModel::swap([
        function () use ($company, $source, $owner, $person) {
            $assigned = CompanyActions::run($company, new AssignRoom($source->roomId, $person));
            $undone = CompanyActions::run($company, new UnassignRoom($source->roomId), actor: Actor::tradesman($company->id, $owner->id));
            expect($undone->ok())->toBeTrue();

            // Výběr cíle před vrácením nemůže do starého cíle pod zámkem zapsat odpověď na vrácený vstup.
            $late = CompanyActions::run($company, new QueueMessage($assigned->data['room_id'], 'sms', $source->messageId,
                'Pozdní odpověď.', InitiatedBy::Reply, true, 'stale-target', 'company'));
            expect($late->rejectionCode('none'))->toBe(RefuseOutbound::INPUT_GONE);

            return Reply::withText('Předám.');
        },
        Reply::withText('Předám další.'),
    ]);

    Turns::run($company, $source->roomId);
    $next = Rooms::receive($company, new IncomingMessage('sms', 'test', 'next', 'Nový vstup.', conversationKey: 'test'));
    Turns::run($company, $next->roomId);
    $turns = Turns::all($company);
    expect($next->roomId)->toBe($source->roomId)
        ->and($turns)->toHaveCount(2)
        ->and($turns[0]->last_input_id)->toBe($source->messageId)
        ->and($turns[1]->after_input_id)->toBe($source->messageId)
        ->and($turns[1]->last_input_id)->toBe($next->messageId)
        ->and(Turns::inputsOf($model->prompts()[1]))->toContain('Nový vstup.')->not->toContain('Původní vstup.');
});
