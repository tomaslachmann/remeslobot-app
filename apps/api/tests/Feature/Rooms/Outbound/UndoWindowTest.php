<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\AskTradesman;
use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;

/*
 * Okno na vrácení (ADR 0038, 0041; #36 bod 1: 1 minuta): mají ho jen mail a SMS, i u odpovědi
 * a u nového pokusu po „Poslat znovu“ a „Poslat i tak“ po stropu (#752); výloha a hovor ne.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('zpráva mailem nebo SMS má dispatch_after teď + 1 minuta, ať je původ jakýkoli', function (string $channel, InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a, $channel);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy));

    expect($message->dispatch_after?->equalTo($now->addMinute()))->toBeTrue()
        ->and($message->status)->toBe(OutboundStatus::Queued);
})->with(['sms', 'email'])->with(InitiatedBy::cases());

it('zpráva do výlohy nemá okno na vrácení: odejde hned', function () {
    $a = Companies::create('Hájek podlahy');
    $now = Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect($message->dispatch_after?->equalTo($now))->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::undo($a, $message->id)->data['code'] ?? null)->toBe('already_dispatched');
});

it('řemeslník ťukne Vrátit před dispatch_after: zpráva se neodešle, stav vráceno', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00:00');
    $customer = Outbound::customer($a, 'email');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    Outbound::at('2026-11-03 10:00:59');
    $undone = Outbound::undo($a, $message->id);
    Outbound::dispatch('2026-11-03 10:02');

    expect($undone->ok())->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Undone)
        ->and(TestTransport::$sent)->toBe([]);
});

it('po odeslání už vrátit nejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:01');

    $result = Outbound::undo($a, $message->id);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'already_dispatched', 'status' => 'sent'])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('vrátit zprávu smí řemeslník nebo parťák za něj; parťák v rozhovoru se zákazníkem ani systém ne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);

    expect(Outbound::undo($a, $message->id, Actor::assistant($a->id))->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(Outbound::undo($a, $message->id, Actor::system($a->id))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::undo($a, $message->id, Actor::assistantFor($a->id, (string) Outbound::tradesman($a)->id))->ok())->toBeTrue()
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Undone);
});

it('vrácenou zprávu jde vrátit znovu (dvojí ťuknutí) beze změny; staženou vrátit nejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $undone = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $withdrawn = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::undo($a, $undone->id);
    PaidRecheck::$paid = [$withdrawn->id];
    Outbound::dispatch('2026-11-03 10:01');
    $version = Outbound::message($a, $undone->id)->version;

    $again = Outbound::undo($a, $undone->id);
    $late = Outbound::undo($a, $withdrawn->id);

    expect($again->ok())->toBeTrue()
        ->and(Outbound::message($a, $undone->id))->status->toBe(OutboundStatus::Undone)->version->toBe($version)
        ->and($late->outcome)->toBe(Outcome::Rejected)
        ->and($late->data)->toMatchArray(['code' => 'not_queued', 'status' => 'withdrawn']);
});

it('oznámení AI rozhoduje dispečer při převzetí: zpráva zařazená před vrácením první zprávy ho ponese (ADR 0033)', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $send = fn (string $input) => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input));
    $first = $send($customer['input']);
    $second = $send(Outbound::write($a, $customer, 'sms'));
    Outbound::undo($a, $first->id);

    Outbound::dispatch('2026-11-03 10:02');
    $third = $send(Outbound::write($a, $customer, 'sms'));
    Outbound::dispatch('2026-11-03 10:04');

    expect($second->body)->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and(Outbound::message($a, $second->id))->body->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka.')->ai_disclosure->toBeTrue()
        ->and(Outbound::message($a, $third->id))->body->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')->ai_disclosure->toBeFalse()
        ->and(array_column(Outbound::sms(), 'text'))->toBe([
            'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.',
            'Tohle vám řekne řemeslník sám, napíšu mu to.',
        ]);
});

it('opakované předání téhož konce tahu po vrácení dřívější zprávy je jen replay, ne konflikt klíče', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $earlier = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $send = fn () => Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input'], 'turn:t-1:final');
    $first = $send();
    Outbound::undo($a, $earlier->id);

    $again = $send();

    expect($first->ok())->toBeTrue()
        ->and($again)->outcome->toBe(Outcome::Ok)->replayed->toBeTrue()
        ->and($again->data['message_id'])->toBe($first->data['message_id']);
});

/*
 * Nový pokus (#752). `Outbound::at` zastaví hodiny PHP i databáze (#756 A5): zpráva zákazníka má čas
 * scény, a protože přišla před souhlasem „Poslat znovu“ (`RequeueMessage::confirmedAt()`), přeověření
 * nový pokus nezastaví.
 */

/**
 * „Poslat znovu“: zprávu, kterou parťák zahajuje kanálem `$channel` večer (tiché hodiny ji podrží,
 * ani do výlohy neodejde hned), stáhne ráno v 10:01 přeověření a řemeslník v `$at` schválí návrh
 * „Poslat znovu?“ k ní. Vrátí staženou zprávu a akci nového pokusu.
 *
 * @return array{RoomMessage, Action}
 */
function undoWindowResend(Company $a, string $channel, string $at): array
{
    Outbound::at('2026-11-02 20:00');
    $message = Outbound::initiated($a, $channel);
    PaidRecheck::$paid = [$message->id];
    Outbound::dispatch('2026-11-03 10:01');
    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('test_paid');
    Outbound::at($at);
    $proposal = Proposals::approval($a, $message->room_id, ['type' => 'resend_message', 'input' => [
        'message_id' => $message->id, 'person_id' => Outbound::roomPerson($a, $message->room_id), 'reason' => 'test_paid',
    ]]);
    expect(Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve'])->ok())->toBeTrue();

    return [$message, new RequeueMessage($message->id, $proposal)];
}

/**
 * „Poslat i tak“ po stropu: čtvrtou zprávu, kterou parťák zahajuje témuž zákazníkovi za den, stáhne
 * v 10:01 strop a řemeslník v `$at` odpoví na otázku stropu „Poslat i tak“. Vrátí staženou zprávu
 * a akci nového pokusu.
 *
 * @return array{RoomMessage, Action}
 */
function undoWindowOverLimit(Company $a, string $channel, string $at): array
{
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, $channel);
    $messages = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 4));
    Outbound::dispatch('2026-11-03 10:01');
    $message = Outbound::message($a, $messages[3]->id);
    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit');
    Outbound::at($at);
    $question = Proposals::id(Proposals::raise($a, 'question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-03', 'limit' => 3, 'withdrawal' => [
        'message_id' => $message->id, 'attempt' => 1, 'text' => $message->body, 'channel' => $message->channel,
    ]], $customer['room']));
    expect(Proposals::answer($a, Proposals::tradesman($a), $question, ['option' => 'send_anyway'])->ok())->toBeTrue();

    return [$message, new RequeueOverInitiatedLimit($message->id, 1, $question)];
}

/** Řemeslník v `$at` schválí nový pokus cestou `$path`; vrátí zprávu po zařazení. */
function undoWindowRequeued(Company $a, string $path, string $channel, string $at = '2026-11-03 10:05'): RoomMessage
{
    [$message, $requeue] = $path($a, $channel, $at);
    expect(CompanyActions::run($a, $requeue)->ok())->toBeTrue();

    return Outbound::message($a, $message->id);
}

dataset('requeue paths', ['„Poslat znovu“' => 'undoWindowResend', '„Poslat i tak“ po stropu' => 'undoWindowOverLimit']);

it('nový pokus mailem a SMS má minutu na vrácení a dispečer ho dřív nevezme', function (string $path, string $channel) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, $channel);
    $end = Outbound::at('2026-11-03 10:06');

    Outbound::dispatch('2026-11-03 10:05:59');
    $early = Outbound::message($a, $queued->id);
    Outbound::dispatch('2026-11-03 10:06');

    expect($queued)->status->toBe(OutboundStatus::Queued)->attempt->toBe(2)
        ->and($queued->dispatch_after?->equalTo($end))->toBeTrue()
        ->and(app(UndoDeadline::class)->of($queued)?->equalTo($end))->toBeTrue()
        ->and($early->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with('requeue paths')->with(['sms', 'email']);

it('nový pokus jde v okně vrátit: historie ukáže undo_until, po Vrátit neodejde', function (string $path, string $channel) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, $channel);

    Outbound::at('2026-11-03 10:05:59');
    $undone = Outbound::undo($a, $queued->id);
    Outbound::dispatch('2026-11-03 10:07');

    expect(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2026-11-03 09:06')
        ->and($undone->ok())->toBeTrue()
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Undone)->attempt->toBe(2);
})->with('requeue paths')->with(['sms', 'email']);

it('výloha nemá okno ani u nového pokusu: odejde hned', function (string $path) {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, $path, 'storefront');

    Outbound::dispatch('2026-11-03 10:05');

    expect($queued->dispatch_after?->equalTo(Outbound::at('2026-11-03 10:05')))->toBeTrue()
        ->and(app(UndoDeadline::class)->of($queued))->toBeNull()
        ->and(Outbound::message($a, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with('requeue paths');

it('okno nového pokusu běží od hodin databáze, i když hodiny PHP jdou napřed (#756 A5)', function (string $path) {
    $a = Companies::create('Hájek podlahy');
    [$message, $requeue] = $path($a, 'sms', '2026-11-03 10:05');
    Outbound::skewed('2026-11-03 10:05', '2026-11-03 10:15');

    expect(CompanyActions::run($a, $requeue)->ok())->toBeTrue()
        ->and(Outbound::zulu(Outbound::message($a, $message->id)->dispatch_after))->toBe('2026-11-03 09:06');
})->with('requeue paths');

it('e-mail starší 24 h po „Poslat i tak“ po stropu: okno stáří nevynuluje, kontrola stáří ho stáhne s otázkou', function () {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, 'undoWindowOverLimit', 'email', '2026-11-04 10:05');

    Outbound::dispatch('2026-11-04 10:05:59');
    $early = Outbound::message($a, $queued->id)->status;
    Outbound::dispatch('2026-11-04 10:06');
    undoWindowAskTradesman($a, $queued->id);
    $asked = array_values(array_filter(Outbound::proposals($a), fn ($proposal) => $proposal->type === 'approval'));

    expect(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2026-11-04 09:06')
        ->and($early)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('expired')
        ->and(array_map(fn ($sent) => $sent->reference, TestTransport::$sent))->not->toContain("{$queued->id}:2")
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]->payload['command'])->toMatchArray(['type' => 'resend_message'])
        ->and($asked[0]->payload['command']['input'])->toMatchArray(['message_id' => $queued->id, 'reason' => 'expired']);
});

it('e-mail po „Poslat i tak“ večer podrží tiché hodiny: stáří se počítá od jejich konce a ráno odejde', function () {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowRequeued($a, 'undoWindowOverLimit', 'email', '2026-11-03 20:00');

    Outbound::dispatch('2026-11-03 20:01');
    $held = Outbound::message($a, $queued->id);
    Outbound::dispatch('2026-11-04 10:30');

    expect($held)->status->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($held->held_until))->toBe('2026-11-04 07:00')
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2);
});

/**
 * Otázku řemeslníkovi po stažení zakládá konzument poslední události změny stavu zprávy; transakce
 * testu ho nepustí, proto ho zavolá test.
 */
function undoWindowAskTradesman(Company $a, string $messageId): void
{
    CompanyContext::run($a->id, fn () => app(AskTradesman::class)->handle(StoredEvent::fromRow(
        DB::table('domain_events')->where('aggregate_id', $messageId)->where('type', 'room.message_status_changed')->orderByDesc('seq')->first(),
        app(EventTypes::class),
    )));
}

/**
 * „Poslat znovu“ u e-mailu, o kterém se neví, jestli došel: poskytovatel v 10:01 neodpoví, ani dohledání
 * neukáže výsledek a řemeslník v 10:10 na otázku „Poslat znovu?“ odpoví ano. Vrátí zprávu po zařazení.
 */
function undoWindowUnknownResent(Company $a): RoomMessage
{
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }
    $asked = Outbound::proposals($a)[0];
    Outbound::at('2026-11-03 10:10');
    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown)
        ->and(Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve'])->ok())->toBeTrue()
        ->and(CompanyActions::run($a, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    TestTransport::$send = 'sent';

    return Outbound::message($a, $message->id);
}

it('„Poslat znovu“ u neznámého doručení: nový pokus má minutu na vrácení a dispečer ho dřív nevezme', function () {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowUnknownResent($a);

    Outbound::dispatch('2026-11-03 10:10:59');
    $early = Outbound::message($a, $queued->id)->status;
    Outbound::dispatch('2026-11-03 10:11');

    expect($queued)->status->toBe(OutboundStatus::Queued)->attempt->toBe(2)
        ->and(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2026-11-03 09:11')
        ->and($early)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $queued->id)->status)->toBe(OutboundStatus::Sent)
        ->and(TestTransport::$sent)->toHaveCount(2);
});

it('Vrátit u nového pokusu po neznámém doručení zruší jen pokus: zpráva je zase neznámá, v historii i ve stropu', function () {
    $a = Companies::create('Hájek podlahy');
    $queued = undoWindowUnknownResent($a);
    $proposals = count(Outbound::proposals($a));
    $lookedUp = count(TestTransport::$lookedUp);

    Outbound::at('2026-11-03 10:10:30');
    $undone = Outbound::undo($a, $queued->id);
    Outbound::dispatch('2026-11-03 10:12');
    $ids = fn (array $messages) => array_map(fn (RoomMessage $message) => $message->id, $messages);
    $history = CompanyContext::run($a->id, fn () => [
        $ids(app(RoomTimeline::class)->history($queued->room_id, null, null, 50)),
        $ids(app(RoomTimeline::class)->before($queued->room_id, null, 50)),
    ]);
    $later = array_map(fn () => Outbound::queued($a, Outbound::send($a, $queued->room_id, new ReminderTemplate, InitiatedBy::Assistant)), range(1, 3));
    Outbound::dispatch('2026-11-03 10:16');

    expect($undone->ok())->toBeTrue()
        ->and($undone->data['status'] ?? null)->toBe('unknown')
        ->and(Outbound::message($a, $queued->id))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount(3)
        ->and(count(TestTransport::$lookedUp))->toBe($lookedUp)
        ->and(count(Outbound::proposals($a)))->toBe($proposals)
        ->and($history[0])->toContain($queued->id)
        ->and($history[1])->toContain($queued->id)
        ->and(array_map(fn (RoomMessage $message) => Outbound::message($a, $message->id)->status_reason ?? Outbound::message($a, $message->id)->status?->value, $later))
        ->toBe(['sent', 'sent', 'initiated_limit']);
});

it('„Vrátit“ po řetězu unknown, „Poslat znovu“, stažení stropem a „Poslat i tak“: zpráva je zase neznámá a v historii', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }
    $resend = Outbound::proposals($a)[0];
    TestTransport::$send = 'sent';
    Outbound::at('2026-11-04 10:00');
    array_map(fn () => Outbound::queued($a, Outbound::send($a, $message->room_id, new ReminderTemplate, InitiatedBy::Assistant)), range(1, 3));
    Outbound::dispatch('2026-11-04 10:01');
    Outbound::at('2026-11-04 10:05');
    Proposals::answer($a, Proposals::tradesman($a), $resend->id, ['decision' => 'approve']);
    expect(CompanyActions::run($a, new RequeueMessage($message->id, $resend->id))->ok())->toBeTrue();
    Outbound::dispatch('2026-11-04 10:06');
    $limited = Outbound::message($a, $message->id);
    Outbound::at('2026-11-04 10:10');
    $question = Proposals::id(Proposals::raise($a, 'question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-04', 'limit' => 3, 'withdrawal' => [
        'message_id' => $message->id, 'attempt' => 2, 'text' => $limited->body, 'channel' => $limited->channel,
    ]], $message->room_id));
    Proposals::answer($a, Proposals::tradesman($a), $question, ['option' => 'send_anyway']);
    expect(CompanyActions::run($a, new RequeueOverInitiatedLimit($message->id, 2, $question))->ok())->toBeTrue();
    $queued = Outbound::message($a, $message->id);

    Outbound::at('2026-11-04 10:10:30');
    $undone = Outbound::undo($a, $message->id);
    Outbound::dispatch('2026-11-04 10:12');
    $ids = fn (array $messages) => array_map(fn (RoomMessage $found) => $found->id, $messages);
    [$history, $context] = CompanyContext::run($a->id, fn () => [
        $ids(app(RoomTimeline::class)->history($message->room_id, null, null, 50)),
        $ids(app(RoomTimeline::class)->before($message->room_id, null, 50)),
    ]);

    expect($limited)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')->attempt->toBe(2)
        ->and($queued)->status->toBe(OutboundStatus::Queued)->attempt->toBe(3)
        ->and(Outbound::zulu(app(UndoDeadline::class)->of($queued)))->toBe('2026-11-04 09:11')
        ->and($undone->data['status'] ?? null)->toBe('unknown')
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(3)
        ->and(TestTransport::$sent)->toHaveCount(4)
        ->and($history)->toContain($message->id)
        ->and($context)->toContain($message->id);
});
