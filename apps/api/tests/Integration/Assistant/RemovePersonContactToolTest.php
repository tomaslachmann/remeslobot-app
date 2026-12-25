<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\RecordPerson\Operations\RemoveContact\RemoveContactOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Room;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;

/*
 * Operace `remove_contact` nástroje `record_person` (#1566): řemeslník větou odebere nebo opraví kontakt člověka.
 * Tabulka chování z ticketu:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „to číslo je špatně, má 777 000 111“ | nové přidané (`record`), staré odebrané, kroky `person_contact_added` a `person_contact_removed` |
 * | odebrání posledního kontaktu | odebráno, výsledek řekne, že mu teď nejde psát |
 * | kontakt člověk nemá | nic, výsledek řekne proč a jaké kontakty má |
 * | sloučený člověk | staré ID vede na výsledného (`PersonTargets::byId`), odebere se jemu; souběh odmítne akce (`person_merged`) |
 * | na poslední číslo čeká zpráva | nic, výsledek řekne napřed přidat nové |
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

/** Tah, ve kterém model zavolá `record_person` postupně s `$inputs`; vrátí výsledky pro model. */
function removeContactCalls(Appointments $scene, array $inputs, string $said): array
{
    $replies = array_map(fn (array $input, int $i): Reply => Reply::withToolCall(RecordPersonTool::NAME, $input, id: "call_contact_{$i}"), $inputs, array_keys($inputs));
    $model = TradesmanTurns::ask($scene, $said, [...$replies, Reply::withText('Hotovo.')]);

    return array_map(function (int $i) use ($model): array {
        $result = ReplyTurns::toolResult($model, "call_contact_{$i}");

        return ['text' => $result->content, 'error' => $result->isError];
    }, array_keys($inputs));
}

/** Změny kroků „udělal“ v deníku firmy. */
function removeContactSteps(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->whereNotNull('result->change')->orderBy('created_at')->pluck('result')->map(fn (array $result) => $result['change'])->all());
}

it('oprava čísla: nové přidané, staré odebrané a dva kroky v deníku', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    [$added, $removed] = removeContactCalls($scene, [
        ['operation' => 'record', 'person_id' => $jan, 'phone' => '777 000 111'],
        ['operation' => 'remove_contact', 'person_id' => $jan, 'phone' => '602 333 444'],
    ], 'To číslo Nováka je špatně, má 777 000 111.');

    expect($added['error'])->toBeFalse()
        ->and($removed)->toBe(['text' => sprintf(RemoveContactOperation::REMOVED, "Jan Novák (+420 777 000 111) (person_id {$jan})"), 'error' => false])
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420777000111'])
        ->and(removeContactSteps($scene))->toBe(['person_contact_added', 'person_contact_removed']);
});

it('odebrání posledního kontaktu odebere a výsledek řekne, že mu teď nejde psát', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    [$result] = removeContactCalls($scene, [['operation' => 'remove_contact', 'person_id' => $jan, 'phone' => '+420 602 333 444']], 'Novákovo číslo smaž, už neplatí.');

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toBe(sprintf(RemoveContactOperation::REMOVED, "Jan Novák (person_id {$jan})").RemoveContactOperation::NONE_LEFT)
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe([])
        ->and(removeContactSteps($scene))->toBe(['person_contact_removed']);
});

it('kontakt, který člověk nemá, nic nezmění a výsledek jmenuje jeho kontakty', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    People::create($scene->company, 'Karel Dvořák', '+420606111222');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    [$result] = removeContactCalls($scene, [['operation' => 'remove_contact', 'person_id' => $jan, 'phone' => '606 111 222']], 'Novákovi smaž číslo 606 111 222.');

    expect($result)->toBe(['text' => sprintf(RemoveContactOperation::NOT_HIS, "Jan Novák (+420 602 333 444) (person_id {$jan})"), 'error' => false])
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420602333444'])
        ->and(removeContactSteps($scene))->toBe([]);
});

it('staré ID sloučeného člověka vede na výsledného a kontakt se odebere jemu', function () {
    $scene = Appointments::scene();
    $old = People::create($scene->company, 'Jan Novák', '+420602333444');
    $kept = People::create($scene->company, 'Jan Novák', '+420602555666');
    People::merge($scene->company, $old, $kept);
    BlindFake::knows($old, 'ID z dřívějšího tahu, před sloučením');

    [$result] = removeContactCalls($scene, [['operation' => 'remove_contact', 'person_id' => $old, 'phone' => '602 333 444']], 'Novákovi smaž číslo 602 333 444.');

    expect($result['error'])->toBeFalse()
        ->and(People::load($scene->company, $kept)['identifiers'])->toBe(['phone:+420602555666']);
});

it('na poslední číslo čeká zpráva: nic se neodebere a výsledek řekne napřed přidat nové', function () {
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
    BlindFake::knows($scene->customerId, 'ID z hledání, které tah nespouští');

    [$result] = removeContactCalls($scene, [['operation' => 'remove_contact', 'person_id' => $scene->customerId, 'phone' => '777 123 456']], 'Tomu zákazníkovi smaž číslo.');

    expect($result)->toBe(['text' => RemoveContactOperation::AWAITED, 'error' => true])
        ->and(People::load($scene->company, $scene->customerId)['identifiers'])->toBe(['phone:+420777123456'])
        ->and(removeContactSteps($scene))->toBe([]);
});

it('bez člověka, se dvěma kontakty, bez operace nebo s neznámou nic neodebere', function (array $input, string $text) {
    $scene = Appointments::scene();
    BlindFake::knows($scene->customerId, 'ID z hledání, které tah nespouští');
    $input = array_map(fn (mixed $value) => $value === 'CUSTOMER' ? $scene->customerId : $value, $input);

    [$result] = removeContactCalls($scene, [$input], 'Smaž to číslo.');

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith($text)
        ->and(People::load($scene->company, $scene->customerId)['identifiers'])->toBe(['phone:+420777123456']);
})->with([
    'bez person_id' => [['operation' => 'remove_contact', 'phone' => '777 123 456'], RemoveContactOperation::ONE_CONTACT],
    'dva kontakty' => [['operation' => 'remove_contact', 'person_id' => 'CUSTOMER', 'phone' => '777 123 456', 'email' => 'a@b.cz'], RemoveContactOperation::ONE_CONTACT],
    'bez operace' => [['person_id' => 'CUSTOMER', 'phone' => '777 123 456'], 'Vstup nástroje neodpovídá schématu'],
    'neznámá operace' => [['operation' => 'delete', 'person_id' => 'CUSTOMER', 'phone' => '777 123 456'], 'Vstup nástroje neodpovídá schématu'],
]);

it('person_id jiné firmy nic neodebere', function () {
    $scene = Appointments::scene();
    $other = Appointments::scene();
    $foreign = People::create($other->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($foreign, 'ID z hledání, které tah nespouští');

    [$result] = removeContactCalls($scene, [['operation' => 'remove_contact', 'person_id' => $foreign, 'phone' => '602 333 444']], 'Novákovi smaž číslo 602 333 444.');

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->not->toStartWith('Odebráno')
        ->and(People::load($other->company, $foreign)['identifiers'])->toBe(['phone:+420602333444'])
        ->and(removeContactSteps($scene))->toBe([]);
});

it('tah, který spadl po odebrání, obnovený druhým tahem téže věty: stejný výsledek a jeden krok v deníku', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');
    $call = fn (): Reply => Reply::withToolCall(RecordPersonTool::NAME, ['operation' => 'remove_contact', 'person_id' => $jan, 'phone' => '602 333 444'], id: 'call_contact_0');
    FakeModel::swap([$call(), Reply::withText('Hotovo.')]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Novákovo číslo smaž, už neplatí.']);
    // Výsledek volání se nezapíše, takže obnova volání nástroje pustí znovu (ne jen přehraje z paměti).
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    $model = FakeModel::swap([$call(), Reply::withText('Hotovo.')]);
    TradesmanTurns::run($scene);
    // Obnovený tah nese výsledek přehraného i zopakovaného volání se stejným id; hlídá se ten poslední.
    $result = array_last(ReplyTurns::toolResults($model));

    expect($result->toolCallId)->toBe('call_contact_0')
        ->and($result->isError)->toBeFalse()
        ->and($result->content)->toBe(sprintf(RemoveContactOperation::REMOVED, "Jan Novák (person_id {$jan})").RemoveContactOperation::NONE_LEFT)
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe([])
        ->and(removeContactSteps($scene))->toBe(['person_contact_removed']);
});

it('record a remove_contact téhož kontaktu v jedné zprávě nesdílí klíč: přidaný kontakt se odebere', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    [$added, $removed] = removeContactCalls($scene, [
        ['operation' => 'record', 'person_id' => $jan, 'phone' => '777 000 111'],
        ['operation' => 'remove_contact', 'person_id' => $jan, 'phone' => '777 000 111'],
    ], 'Přidej Novákovi 777 000 111, ne počkej, smaž ho.');

    expect($added['error'])->toBeFalse()
        ->and($removed['error'])->toBeFalse()
        ->and($removed['text'])->toStartWith('Odebráno:')
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420602333444'])
        ->and(removeContactSteps($scene))->toBe(['person_contact_added', 'person_contact_removed']);
});
