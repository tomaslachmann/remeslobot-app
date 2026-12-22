<?php

use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Úkony řemeslníka v místnostech se zákazníkem udělané přímo v aplikaci (#2202, ADR 0049 zásada 10): každý dá jeden
 * záznam `app_action` a Bára o něm v dalším tahu ví. Tentýž typ události od Báry nebo ze schválené karty záznam nedá.
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    Outbound::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->scene = Appointments::scene($this->company, '777999888', $user->id);
    $this->base = "/api/companies/{$companyId}";
});

afterEach(fn () => Outbound::resetClock());

/** Požadavek aplikace tak, jak ho posílá telefon. */
function inApp(mixed $test, string $method, string $path, array $body = []): mixed
{
    return $test->withToken($test->token)->json($method, $test->base.$path, $body, IdempotencyKey::header());
}

/** @return list<array<string, mixed>> fakta úkonů v aplikaci, jak je Bára dostane v dalším tahu (bez autora a času, ty ověří) */
function toldInNextTurn(mixed $test): array
{
    Turns::drainEvents();
    $records = array_filter(TradesmanTurns::entries($test->scene), fn (array $entry) => $entry[0] === AppActionKind::NAME);
    $system = TradesmanTurns::ask($test->scene, 'Co je nového?', [Reply::withText('Nic.')])->prompts()[0]->system;
    $facts = array_values(array_filter(array_column(TradesmanTurns::subject($system)['conversation']['history'], AppActionKind::FACTS)));

    expect($facts)->toHaveCount(count($records));

    return array_map(function (array $fact): array {
        expect($fact['done_by'])->toBe(AppActionKind::DONE_BY_TRADESMAN)
            ->and($fact['done_at'])->toBeString();
        unset($fact['done_by'], $fact['done_at']);

        return $fact;
    }, $facts);
}

/** ID posledního záznamu logu typu `$type`: agregát události. */
function aggregateOf(Company $company, string $type): string
{
    return CompanyContext::run($company->id, fn () => (string) DB::table('domain_events')->where('type', $type)->orderByDesc('seq')->value('aggregate_id'));
}

/** Anonymní místnost s jednou zprávou: skryté číslo. */
function anonymousRoom(Company $company): string
{
    return (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'anonymous', 'Potřebuju podlahu.', conversationKey: 'hidden'))->roomId;
}

it('„Píšu sám“: Bára ví, že zprávu napsal sám, bez jejího textu', function () {
    $customer = Outbound::customer($this->company, 'sms');
    Turns::drainEvents();

    $message = inApp($this, 'POST', "/rooms/{$customer['room']}/messages", ['text' => 'Dorazím v pátek, Jane.'])->assertCreated()->json('id');

    expect(toldInNextTurn($this))->toBe([['action' => 'message_written', 'message_id' => $message, 'room_id' => $customer['room'], 'person_id' => $customer['person'], 'channel' => 'sms']]);
});

it('vrácení zprávy: po zprávě, kterou napsal, se hlásí i její vrácení', function () {
    $customer = Outbound::customer($this->company, 'sms');
    Turns::drainEvents();
    $message = inApp($this, 'POST', "/rooms/{$customer['room']}/messages", ['text' => 'Dorazím v pátek.'])->assertCreated()->json('id');

    inApp($this, 'POST', "/rooms/{$customer['room']}/messages/{$message}/undo")->assertOk();
    // Druhé ťuknutí nic nezmění, takže nic nehlásí.
    inApp($this, 'POST', "/rooms/{$customer['room']}/messages/{$message}/undo")->assertOk();

    expect(toldInNextTurn($this))->toBe([
        ['action' => 'message_written', 'message_id' => $message, 'room_id' => $customer['room'], 'person_id' => $customer['person'], 'channel' => 'sms'],
        ['action' => 'message_undone', 'message_id' => $message, 'room_id' => $customer['room'], 'status' => 'undone'],
    ]);
});

it('vrácení nového pokusu: zpráva, o které se neví, jestli došla, se hlásí jako zrušený pokus, ne jako vrácená', function () {
    $customer = Outbound::customer($this->company, 'email');
    Turns::drainEvents();
    TestTransport::$send = 'timeout';
    $message = inApp($this, 'POST', "/rooms/{$customer['room']}/messages", ['text' => 'Dorazím v pátek.'])->assertCreated()->json('id');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }
    Turns::drainEvents();
    $resend = array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $card) => ($card->payload['command']['input']['message_id'] ?? null) === $message));
    expect($resend)->toHaveCount(1);
    Outbound::at('2026-11-03 10:10');
    Proposals::answer($this->company, $this->scene->workerId, $resend[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    inApp($this, 'POST', "/rooms/{$customer['room']}/messages/{$message}/undo")->assertOk()->assertJsonPath('status', 'unknown');

    expect(toldInNextTurn($this))->toBe([
        ['action' => 'message_written', 'message_id' => $message, 'room_id' => $customer['room'], 'person_id' => $customer['person'], 'channel' => 'email'],
        ['action' => 'resend_undone', 'message_id' => $message, 'room_id' => $customer['room'], 'status' => 'unknown'],
    ]);
});

it('vrácení Bářiny zprávy se nehlásí podruhé: Bára o něm ví ze stavu svého kroku', function () {
    $customer = Outbound::customer($this->company, 'sms');
    $message = Outbound::queued($this->company, Outbound::send($this->company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    Turns::drainEvents();

    inApp($this, 'POST', "/rooms/{$customer['room']}/messages/{$message}/undo")->assertOk();
    Turns::drainEvents();
    $steps = array_filter(Outbound::steps($this->company), fn (AssistantStep $step) => ($step->result['message_id'] ?? null) === $message);

    expect(array_values(array_map(fn (AssistantStep $step) => $step->result['status'], $steps)))->toBe(['undone'])
        ->and(toldInNextTurn($this))->toBe([]);
});

it('odpověď ze schválené karty úkon v aplikaci není, ani když ji řemeslník pustil', function () {
    $customer = Outbound::customer($this->company, 'sms');
    $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dorazím v pátek.'], null);
    $card = Proposals::approval($this->company, $customer['room'], ['type' => $command->name, 'input' => $command->input]);
    Turns::drainEvents();

    Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(Outbound::outgoing($this->company, $customer['room']))->toHaveCount(1)
        ->and(toldInNextTurn($this))->toBe([]);
});

it('„Mluvím jen já“: Bára ví, u koho a jaký režim nastavil', function () {
    $customer = Outbound::customer($this->company, 'sms');
    Turns::drainEvents();

    inApp($this, 'PUT', "/rooms/{$customer['room']}/reply-mode", ['reply_mode' => 'silent'])->assertOk();

    expect(toldInNextTurn($this))->toBe([['action' => 'reply_mode_changed', 'person_id' => $customer['person'], 'reply_mode' => 'silent']]);
});

it('odmítnutý úkon (režim v místnosti bez člověka) nic nehlásí', function () {
    $room = anonymousRoom($this->company);
    Turns::drainEvents();

    inApp($this, 'PUT', "/rooms/{$room}/reply-mode", ['reply_mode' => 'silent'])->assertUnprocessable();

    expect(toldInNextTurn($this))->toBe([]);
});

it('přiřazení místnosti: nový zákazník, přiřazení i jeho vrácení, bez jména a čísla', function () {
    $room = anonymousRoom($this->company);
    Turns::drainEvents();

    $person = inApp($this, 'POST', "/rooms/{$room}/assignment/people", ['name' => 'Petr Nový'])->assertOk()->json('person_id');
    $target = inApp($this, 'POST', "/rooms/{$room}/assignment", ['person_id' => $person])->assertOk()->json('room_id');
    inApp($this, 'DELETE', "/rooms/{$room}/assignment")->assertOk();

    $facts = toldInNextTurn($this);
    expect($facts)->toBe([
        ['action' => 'person_created', 'person_id' => $person, 'kind' => 'individual'],
        ['action' => 'room_assigned', 'room_id' => $room, 'target_room_id' => $target, 'person_id' => $person],
        ['action' => 'room_unassigned', 'room_id' => $room, 'target_room_id' => $target, 'person_id' => $person],
    ])->and(json_encode($facts))->not->toContain('Petr');
});

it('přiřazení schválené kartou úkon v aplikaci není', function () {
    $person = People::create($this->company, 'Jana', '+420731000111');
    $room = anonymousRoom($this->company);
    $card = Proposals::approval($this->company, $room, ['type' => 'assign_room', 'input' => ['person_id' => $person]]);
    Turns::drainEvents();

    Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(aggregateOf($this->company, 'room.assigned'))->toBe($room)
        ->and(toldInNextTurn($this))->toBe([]);
});

it('člověk, kterého zapsala Bára nástrojem, úkon v aplikaci není', function () {
    Turns::drainEvents();

    TradesmanTurns::ask($this->scene, 'Zapiš mi nového zákazníka Petra Nového.', [
        Reply::withToolCall('record_person', ['operation' => 'record', 'name' => 'Petr Nový', 'role' => 'customer'], id: 'call_person'),
        Reply::withText('Zapsáno.'),
    ]);
    $created = aggregateOf($this->company, 'person.created');

    expect($created)->not->toBe($this->scene->customerId)
        ->and(toldInNextTurn($this))->toBe([]);
});

/**
 * Fakta poslední události typu `$type`, jak by je typ řekl o její verzi 1, která pole `$missing` ještě neměla.
 *
 * @param  list<string>  $missing
 * @return list<array<string, mixed>>
 */
function toldOfVersionOne(Company $company, string $type, array $missing): array
{
    $row = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', $type)->orderByDesc('seq')->first());
    $row->payload = json_encode(array_diff_key(json_decode($row->payload, true), array_flip($missing)));
    $row->schema_version = 1;
    $told = app(EventTypes::class)->named($type);

    expect($told)->toBeInstanceOf(TellsConversation::class);

    return array_values($told->toldFacts([StoredEvent::fromRow($row, app(EventTypes::class))]));
}

it('zpráva a její vrácení před verzí 2 autora nenesou, takže o nich typ nic neříká', function () {
    $customer = Outbound::customer($this->company, 'sms');
    $message = inApp($this, 'POST', "/rooms/{$customer['room']}/messages", ['text' => 'Dorazím.'])->assertCreated()->json('id');
    inApp($this, 'POST', "/rooms/{$customer['room']}/messages/{$message}/undo")->assertOk();

    expect(toldOfVersionOne($this->company, 'room.message_queued', ['author', 'person_id']))->toBe([])
        ->and(toldOfVersionOne($this->company, 'room.message_status_changed', ['author']))->toBe([]);
});

it('vrácení přiřazení před verzí 2 člověka nenese: fakta ho vynechají', function () {
    $person = People::create($this->company, 'Jana', '+420731000111');
    $room = anonymousRoom($this->company);
    $target = inApp($this, 'POST', "/rooms/{$room}/assignment", ['person_id' => $person])->assertOk()->json('room_id');
    inApp($this, 'DELETE', "/rooms/{$room}/assignment")->assertOk();

    expect(toldOfVersionOne($this->company, 'room.unassigned', ['person_id']))
        ->toBe([['action' => 'room_unassigned', 'room_id' => $room, 'target_room_id' => $target]]);
});
