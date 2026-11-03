<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepKind;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;

/*
 * Odchozí zprávy po odpovědi řemeslníka na návrh (#31): exekutor je konzument logu, proto bez
 * obalující transakce.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function settleOutbound(): void
{
    app(EventConsumers::class)->run();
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
    $a = Firmy::vytvor('Hájek podlahy');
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
    $a = Firmy::vytvor('Hájek podlahy');
    [$message, $proposal] = unknownDelivery($a);
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'decline']);

    settleOutbound();
    Outbound::dispatch('2026-11-03 10:10');

    expect(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Unknown)
        ->and(TestTransport::$sent)->toHaveCount(1);
});

it('řemeslník počtvrté za den řekne „napiš Novákovi“: po schválení zpráva odejde a v deníku je krok', function () {
    $a = Firmy::vytvor('Hájek podlahy');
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
        ->and(array_map(fn ($step) => $step->kind, array_values(array_filter(Outbound::steps($a), fn ($step) => ($step->result['message_id'] ?? null) === $sent[0]->id))))
        ->toBe([StepKind::Did]);
});

it('zákazník v režimu „mluvím jen já“: odpověď, kterou řemeslník schválil jako návrh, odejde', function () {
    $a = Firmy::vytvor('Hájek podlahy');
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

// Moje rozhodnutí (manažer): hranice nesmí jít obejít daty od parťáka (review #186, S3 a otázka 3).
it('návrh parťáka s původem reply bez vstupu, na který odpovídá, nejde obejít zeď 22–06', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-01 10:00');
    $customer = Outbound::customer($a, 'sms');
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-03 23:00');
    $approval = Proposals::approval($a, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ještě jedna věc.'], 'reply_to_input_id' => null,
    ]]);
    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);

    settleOutbound();
    Outbound::dispatch('2026-11-03 23:06');
    $sent = array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->proposal_id === $approval));

    expect($sent[0])->initiated_by->toBe(InitiatedBy::Assistant)->status->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($sent[0]->held_until))->toBe('2026-11-04 07:00')
        ->and(Outbound::sms())->toBe([]);
});

it('původ z návrhu platí jen ten, který dovolí tah návrhu; jiný tvrzený původ je assistant', function (?InitiatedBy $allowed, string $claimed, InitiatedBy $expected) {
    $a = Firmy::vytvor('Hájek podlahy');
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
