<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\WriteOutbound;

/*
 * Příjemce zprávy v místnosti, kterou řemeslník přiřadil zákazníkovi (#137, #1182): pravidlo pro jednu zprávu
 * (`recipient`) a jeho SQL dvojče (`addressedTo`) dají téhož člověka, i když zpráva zůstala zapsaná ve zdrojové místnosti.
 */

uses(CleanDatabase::class);

/** @return array{string|null, int} příjemce zprávy do místnosti `$room` a počet odchozích zpráv, které patří `$person` */
function mergedRoomRecipient(Company $company, string $room, string $person): array
{
    return CompanyContext::run($company->id, fn (): array => [
        Addressee::recipient($company->id, $room, null)->personId,
        Addressee::addressedTo(RoomMessage::query()->where('direction', 'outbound'), $person)->count(),
    ]);
}

it('zpráva ve zdrojové místnosti patří člověku, kterému je místnost přiřazená, a po vrácení přiřazení už ne', function () {
    $company = Companies::create('Hájek podlahy');
    $jana = People::create($company, 'Jana', '+420777123456');
    $petr = People::create($company, 'Petr', '+420777123457');
    Rooms::sms($company, '+420777123457');
    $hidden = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'Dáte mi slevu?', conversationKey: 'hidden'))->roomId;
    expect(mergedRoomRecipient($company, $hidden, $jana))->toBe([null, 0]);

    CompanyActions::run($company, new AssignRoom($hidden, $jana));
    app(Actions::class)->run(Actor::assistant($company->id), new WriteOutbound($hidden, 'sms', 'Ozveme se.', InitiatedBy::Handoff->value), 'test:outbound:hidden');

    expect(mergedRoomRecipient($company, $hidden, $jana))->toBe([$jana, 1])
        ->and(mergedRoomRecipient($company, $hidden, $petr))->toBe([$jana, 0]);

    CompanyActions::run($company, new UnassignRoom($hidden), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));

    expect(mergedRoomRecipient($company, $hidden, $jana))->toBe([null, 0]);
});
