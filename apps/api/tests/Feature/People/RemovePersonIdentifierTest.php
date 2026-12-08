<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Odebrání identifikátoru člověka (#1566, operace pro #1562).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | jedno ze dvou čísel | odebrané, verze +1, událost bez hodnoty; zpráva z něj založí nového zákazníka s tím číslem |
 * | identifikátor odebraný mezi párováním odesílatele a zápisem zprávy | zpráva se zapíše bez něj, ne 404 |
 * | identifikátor, který člověk nemá (i cizí) | `removed: false`, nic se nezmění |
 * | poslední kontakt bez čekající zprávy | odebrané, člověk je bez kontaktu |
 * | z čísla přišla zpráva | zpráva v místnosti zůstane, jen bez odkazu na číslo |
 * | na poslední číslo čeká SMS ve frontě | `identifier_awaited`, nic se nezmění |
 * | na poslední číslo se SMS právě předává (`dispatching`) | `identifier_awaited` |
 * | čekající SMS a člověk má druhé číslo / odebírá se e-mail | odebrané, zpráva čeká dál |
 * | neplatná hodnota | `invalid_identifier` |
 * | zákazník | odmítnuto třídou rizika |
 */

const REMOVE_ID_FIRST = '+420731000111';

const REMOVE_ID_SECOND = '+420602111222';

beforeEach(fn () => Outbound::at('2026-11-03 10:00'));

it('odebere jedno ze dvou čísel: verze se posune, událost nese jen druh a další zpráva z čísla založí nového zákazníka', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);
    People::run($a, new AddPersonIdentifier($id, 'phone', REMOVE_ID_SECOND));

    $result = People::run($a, new RemovePersonIdentifier($id, 'phone', '731 000 111'));

    expect($result->data)->toEqual(['removed' => true, 'version' => 3])
        ->and(People::load($a, $id)['identifiers'])->toBe(['phone:'.REMOVE_ID_SECOND])
        ->and(array_slice(People::events($a), -1)[0])->type->toBe('person.identifier_removed')
        ->and(array_slice(People::events($a), -1)[0]['payload'])->toHaveKeys(['identifier_id', 'type'])->not->toHaveKey('value')
        ->and(People::messageFrom($a, REMOVE_ID_SECOND))->toBe($id);

    $newcomer = People::messageFrom($a, REMOVE_ID_FIRST);

    expect($newcomer)->not->toBe($id)
        ->and(People::load($a, $newcomer))
        ->identifiers->toBe(['phone:'.REMOVE_ID_FIRST])
        ->roles->toBe(['customer']);
});

it('identifikátor, který člověk nemá, nic nezmění, ani když patří jinému', function (string $value) {
    $a = Companies::create('Hájek podlahy');
    $jan = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);
    $petr = People::create($a, 'Petr Novák', REMOVE_ID_SECOND);
    $events = count(People::events($a));

    expect(People::run($a, new RemovePersonIdentifier($jan, 'phone', $value))->data)->toEqual(['removed' => false, 'version' => 1])
        ->and(People::load($a, $jan)['identifiers'])->toBe(['phone:'.REMOVE_ID_FIRST])
        ->and(People::load($a, $petr)['identifiers'])->toBe(['phone:'.REMOVE_ID_SECOND])
        ->and(People::events($a))->toHaveCount($events);
})->with(['cizí' => REMOVE_ID_SECOND, 'nikoho' => '+420777999888']);

it('poslední kontakt bez čekající zprávy odebere: člověk zůstane bez kontaktu', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);

    expect(People::run($a, new RemovePersonIdentifier($id, 'phone', REMOVE_ID_FIRST))->ok())->toBeTrue()
        ->and(People::load($a, $id)['identifiers'])->toBe([]);
});

it('zpráva z odebraného čísla zůstane v místnosti u člověka, jen bez odkazu na číslo', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);
    $received = Rooms::sms($a, REMOVE_ID_FIRST);

    expect(People::run($a, new RemovePersonIdentifier($id, 'phone', REMOVE_ID_FIRST))->ok())->toBeTrue()
        ->and(Rooms::message($a, (string) $received->messageId))
        ->room_id->toBe($received->roomId)
        ->author_person_id->toBe($id)
        ->sender_identifier_id->toBeNull();
});

it('zpráva, jejíž identifikátor se mezi párováním a zápisem odebral, se zapíše bez něj', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);
    People::run($a, new AddPersonIdentifier($id, 'phone', REMOVE_ID_SECOND));
    $removed = CompanyContext::run($a->id, fn () => PersonIdentifier::query()->where('value_normalized', REMOVE_ID_FIRST)->value('id'));
    People::run($a, new RemovePersonIdentifier($id, 'phone', REMOVE_ID_FIRST));

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-removed', 'Dobrý den', authorPersonId: $id, senderIdentifierId: (string) $removed));

    expect($result->ok())->toBeTrue()
        ->and(Rooms::message($a, (string) $result->data['message_id']))
        ->author_person_id->toBe($id)
        ->sender_identifier_id->toBeNull();
});

it('na poslední číslo čeká SMS ve frontě: odebrání se odmítne a nic se nezmění', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'phone', REMOVE_ID_FIRST);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $events = count(People::events($a));

    $result = People::run($a, new RemovePersonIdentifier($customer['person'], 'phone', REMOVE_ID_FIRST));

    expect($message->channel)->toBe('sms')
        ->and($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBe(RemovePersonIdentifier::AWAITED)
        ->and($result->data['type'])->toBe('phone')
        ->and(People::load($a, $customer['person'])['identifiers'])->toBe(['phone:'.REMOVE_ID_FIRST])
        ->and(People::events($a))->toHaveCount($events);
});

it('na poslední číslo se právě předává SMS (převzatá, ještě neodešla): odebrání se odmítne', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'phone', REMOVE_ID_FIRST);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2026-11-03 10:01');
    expect(CompanyActions::run($a, new ClaimMessage($message->id))->ok())->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Dispatching);

    $result = People::run($a, new RemovePersonIdentifier($customer['person'], 'phone', REMOVE_ID_FIRST));

    expect($result->rejectionCode(''))->toBe(RemovePersonIdentifier::AWAITED)
        ->and(People::load($a, $customer['person'])['identifiers'])->toBe(['phone:'.REMOVE_ID_FIRST]);
});

it('čekající SMS odebrání nezastaví, když člověk má druhé číslo nebo se odebírá jiný druh', function (string $type, string $added, string $removed) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'phone', REMOVE_ID_FIRST);
    People::run($a, new AddPersonIdentifier($customer['person'], $type, $added));
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

    expect(People::run($a, new RemovePersonIdentifier($customer['person'], $type, $removed))->data['removed'])->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Queued);
})->with([
    'druhé číslo' => ['phone', REMOVE_ID_SECOND, REMOVE_ID_FIRST],
    'e-mail' => ['email', 'jan@novak.cz', 'jan@novak.cz'],
]);

it('neplatná hodnota se odmítne kódem invalid_identifier', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);

    expect(People::run($a, new RemovePersonIdentifier($id, 'phone', 'není číslo'))->rejectionCode(''))->toBe(InvalidIdentifier::CODE);
});

it('zákazník identifikátor neodebere', function () {
    $a = Companies::create('Hájek podlahy');
    $id = People::create($a, 'Jan Novák', REMOVE_ID_FIRST);

    $result = CompanyActions::run($a, new RemovePersonIdentifier($id, 'phone', REMOVE_ID_FIRST), actor: Actor::customerLink($a->id, $id));

    expect($result->ok())->toBeFalse()
        ->and(People::load($a, $id)['identifiers'])->toBe(['phone:'.REMOVE_ID_FIRST]);
});
