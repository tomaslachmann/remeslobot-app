<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;

/*
 * Odchozí zprávy po odpovědi řemeslníka na návrh (#31): exekutor je konzument logu, proto bez
 * obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function settleOutbound(): void
{
    app(EventConsumers::class)->run();
}

/**
 * Kroky deníku k odchozí zprávě: druh a stav.
 *
 * @return list<array{string, string|null}>
 */
function replySteps(Company $company, string $messageId): array
{
    return array_values(array_map(
        fn ($step) => [$step->kind->value, $step->result['status'] ?? null],
        array_filter(Outbound::steps($company), fn ($step) => ($step->result['message_id'] ?? null) === $messageId),
    ));
}

/**
 * Zpráva mailem, o které se ani po dohledání neví, jestli došla; vrátí ID zprávy a návrhu.
 *
 * @return array{string, string}
 */
function unknownDelivery(Company $company): array
{
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($company, 'email');
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 1) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }

    return [$message->id, Outbound::proposals($company)[0]->id];
}

it('stav neznámé: znovu se pošle jen po odpovědi řemeslníka, jako nový pokus', function () {
    $a = Companies::create('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve']);
    TestTransport::$send = 'sent';

    settleOutbound();
    Outbound::dispatch('2026-11-03 10:10');

    expect(Proposals::load($a, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount(2)
        ->and(TestTransport::$sent[1]->reference)->toBe("{$message}:2");
});

it('stav neznámé a řemeslník odpoví ne: zpráva zůstane neznámá a znovu se nepošle', function () {
    $a = Companies::create('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'decline']);

    settleOutbound();
    Outbound::dispatch('2026-11-03 10:10');

    expect(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Unknown)
        ->and(TestTransport::$sent)->toHaveCount(1);
});

it('řemeslník počtvrté za den řekne „napiš Novákovi“: po schválení zpráva odejde a v deníku je krok', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    FixedTurnOrigins::allow(InitiatedBy::Tradesman);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'tradesman', 'reply' => ['text' => 'Zítra v 9 jsem u vás.'], 'reply_to_input_id' => null,
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    settleOutbound();
    Outbound::dispatch('2026-11-03 10:01');
    settleOutbound();
    $sent = array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->proposal_id === $approval));

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->status->toBe(OutboundStatus::Sent)->initiated_by->toBe(InitiatedBy::Tradesman)->body->toBe('Zítra v 9 jsem u vás.')
        ->and(Outbound::sms())->toHaveCount(4)
        ->and(replySteps($a, $sent[0]->id))->toBe([['did', 'sent']]);
});

it('zákazník v režimu „mluvím jen já“: odpověď, kterou řemeslník schválil jako návrh, odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);
    Outbound::silent($a, $customer['person']);
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Podlaha vyjde na 30 tisíc.'], 'reply_to_input_id' => $customer['input'],
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    settleOutbound();
    $sent = Outbound::outgoing($a, $customer['room']);

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->status->toBe(OutboundStatus::Sent)->proposal_id->toBe($approval)
        ->and($sent[0]->body)->toEndWith('Podlaha vyjde na 30 tisíc.');
});

// Rozhodnutí zakladatele 3. 11. 2026 (review #186): původ určí kód podle vzniku návrhu, ne payload.
it('návrh parťáka s původem reply bez vstupu, na který odpovídá, nejde obejít zeď 22–06', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-01 10:00');
    $customer = Outbound::customer($a, 'sms');
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-03 23:00');
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ještě jedna věc.'], 'reply_to_input_id' => null,
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, SendAt::later($a, $approval));

    settleOutbound();
    Outbound::dispatch('2026-11-03 23:06');
    $sent = array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->proposal_id === $approval));

    expect($sent[0])->initiated_by->toBe(InitiatedBy::Assistant)->status->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($sent[0]->held_until))->toBe('2026-11-04 07:00')
        ->and(Outbound::sms())->toBe([]);
});

it('původ z návrhu platí jen ten, který dovolí tah návrhu; jiný tvrzený původ je assistant', function (?InitiatedBy $allowed, string $claimed, InitiatedBy $expected) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    FixedTurnOrigins::allow($allowed);
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => $claimed, 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $customer['input'],
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    settleOutbound();
    $sent = array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->proposal_id === $approval));

    expect($sent[0]->initiated_by)->toBe($expected);
})->with([
    'rozhovor se zákazníkem, reply' => [InitiatedBy::Reply, 'reply', InitiatedBy::Reply],
    'rozhovor se zákazníkem tvrdí tradesman' => [InitiatedBy::Reply, 'tradesman', InitiatedBy::Assistant],
    'diktát, tradesman' => [InitiatedBy::Tradesman, 'tradesman', InitiatedBy::Tradesman],
    'návrh bez známého tahu tvrdí reply' => [null, 'reply', InitiatedBy::Assistant],
]);

it('schválená odpověď má v deníku jediný krok, jehož stav se mění: řemeslník ji vrátí, krok je „vráceno“', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $customer['input'],
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);
    settleOutbound();
    $message = Outbound::outgoing($a, $customer['room'])[0];

    Outbound::undo($a, $message->id);
    settleOutbound();
    Outbound::dispatch('2026-11-03 10:02');
    settleOutbound();

    expect(replySteps($a, $message->id))->toBe([['did', 'undone']])
        ->and(Outbound::sms())->toBe([]);
});

it('e-mail starší 24 hodin sám neodejde: řemeslník dostane „Poslat i tak?“ a po souhlasu odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');

    Outbound::dispatch('2026-11-04 10:05');
    settleOutbound();
    $proposal = Outbound::proposals($a)[0];
    Outbound::backdateCustomerMessages($message->room_id, '2026-11-03 09:59:00+01');
    Proposals::answer($a, Proposals::tradesman($a), $proposal->id, ['decision' => 'approve']);
    settleOutbound();
    Outbound::dispatch('2026-11-04 10:06');

    expect($proposal->payload['command'])->toEqual(['type' => 'resend_message', 'input' => [
        'message_id' => $message->id, 'person_id' => Outbound::roomPerson($a, $message->room_id), 'reason' => 'expired',
    ]])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)->confirmed_at->not->toBeNull()
        ->and(TestTransport::$sent)->toHaveCount(1);
});

it('„Pošli znovu“, ale zákazník mezitím napsal: kód zprávu tiše nezahodí, rozhodne znovu řemeslník', function () {
    $a = Companies::create('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve']);
    settleOutbound();
    Outbound::write($a, ['room' => Outbound::message($a, $message)->room_id, 'input' => '', 'person' => (string) Outbound::roomPerson($a, Outbound::message($a, $message)->room_id)], 'email');
    TestTransport::$send = 'sent';

    Outbound::dispatch('2026-11-03 10:10');
    settleOutbound();
    $asked = Outbound::proposals($a)[1] ?? null;
    Outbound::backdateCustomerMessages(Outbound::message($a, $message)->room_id, '2026-11-03 10:09:00+01');
    Proposals::answer($a, Proposals::tradesman($a), (string) $asked?->id, ['decision' => 'approve']);
    settleOutbound();
    Outbound::dispatch('2026-11-03 10:11');

    expect($asked?->payload['command']['input']['reason'] ?? null)->toBe('customer_wrote')
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Sent)->attempt->toBe(3)
        // Příznak „předchozí pokus mohl dojít“ drží i přes stažení a další „Poslat znovu“ (#752).
        ->retries_unknown->toBeTrue()
        ->and(TestTransport::$sent)->toHaveCount(2);
});

/** Job odeslání zprávy `$messageId` naplánovaný za `$seconds` sekund podle hodin databáze (#756 A5), jako po prvním zařazení. */
function dispatchPlannedIn(string $messageId, int $seconds): bool
{
    return Queue::pushed(DispatchMessage::class, fn (DispatchMessage $job) => $job->messageId === $messageId && $job->delay === $seconds)->isNotEmpty();
}

it('nový pokus po „Poslat znovu“ i „Poslat i tak“ po stropu se naplánuje na konec okna na vrácení', function () {
    Queue::fake([DispatchMessage::class]);
    $a = Companies::create('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    Outbound::at('2026-11-03 10:10');
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve']);
    settleOutbound();

    $customer = Outbound::customer($a, 'sms', '+420731000222');
    $sends = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 4));
    Outbound::dispatch('2026-11-03 10:20');
    settleOutbound();
    settleOutbound();
    $limit = array_values(array_filter(Outbound::proposals($a), fn ($question) => ($question->payload['kind'] ?? null) === 'initiated_limit'))[0];
    Outbound::at('2026-11-03 10:30');
    Proposals::answer($a, Proposals::tradesman($a), $limit->id, ['option' => 'send_anyway']);
    settleOutbound();

    expect(dispatchPlannedIn($message, UndoWindow::SECONDS))->toBeTrue()
        ->and($limit->payload['withdrawal']['message_id'])->toBe($sends[3]->id)
        ->and(dispatchPlannedIn($sends[3]->id, UndoWindow::SECONDS))->toBeTrue();
});

it('job nového pokusu čeká na konec okna podle hodin databáze, i když hodiny PHP jdou napřed (#756 A5)', function () {
    Queue::fake([DispatchMessage::class]);
    $a = Companies::create('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    // Počítá se jen job nového pokusu, ne job prvního zařazení téže zprávy.
    Queue::fake([DispatchMessage::class]);
    Outbound::skewed('2026-11-03 10:10', '2026-11-03 10:10:45');
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve']);
    settleOutbound();

    expect(dispatchPlannedIn($message, UndoWindow::SECONDS))->toBeTrue();
});

it('„Poslat znovu“ po stažení nový pokus nenese starý `held_until` ani `age_since`', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    Outbound::dispatch('2026-11-04 10:05');
    settleOutbound();
    $proposal = Outbound::proposals($a)[0];
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update([
        'held_until' => '2026-11-03 09:30:00+01', 'age_since' => '2026-11-03 09:30:00+01',
    ]);
    Outbound::backdateCustomerMessages($message->room_id, '2026-11-03 09:59:00+01');
    Proposals::answer($a, Proposals::tradesman($a), $proposal->id, ['decision' => 'approve']);
    settleOutbound();

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Queued)->held_until->toBeNull()->age_since->toBeNull();
});
