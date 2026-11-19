<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * „Mluvím jen já“ zapnuté po zařazení zprávy (#1175, rozhodnutí 1 a 2 v #182): režim se kontroluje i při převzetí
 * k odeslání. Bářina zpráva, která čeká ve frontě (minuta na vrácení u SMS), neodejde: dispečer ji stáhne
 * s důvodem `silent_mode`, řemeslník dostane kartu `customer_reply` s jejím textem a zákazník šablonu předání
 * (rozhodnutí orchestrátora: jako krok brány `silent_customer`). Text řemeslníka („Píšu sám“) a karta schválená
 * po vypnutí režimu odejdou. Šev 1: odchozí zprávy a dispečer. Konzumenti vidí jen commitnuté události,
 * proto bez obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    // Schválená karta jde skutečnou frontou odchozích zpráv, ne záznamníkem testů návrhů.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-03 10:00');
});
afterEach(fn () => Outbound::resetClock());

function silentSettle(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Zákazník napsal SMS a Bářina odpověď čeká minutu na vrácení; vrátí zákazníka a zprávu. */
function silentWaitingReply(Company $company): array
{
    $customer = Outbound::customer($company, 'sms');
    $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $customer['input']));

    return [$customer, $message];
}

/** @return list<string> šablony odchozích zpráv místnosti v pořadí (`null` = text bez šablony) */
function silentTemplates(Company $company, string $room): array
{
    return array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($company, $room));
}

it('Bářina odpověď čekající ve frontě po zapnutí režimu neodejde: řemeslník má kartu a zákazník šablonu předání', function () {
    $a = Companies::create('Hájek podlahy');
    [$customer, $message] = silentWaitingReply($a);
    Outbound::silent($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));
    silentSettle();
    silentSettle();
    [$card] = Outbound::proposals($a);
    [, $handoff] = Outbound::outgoing($a, $customer['room']);
    Outbound::dispatch('2026-11-03 10:04');

    expect($message->allowed_when_silent)->toBeFalse()
        ->and($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'silent_mode', 'ask' => 'silent_mode'])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('silent_mode')
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and($card->type)->toBe('approval')
        ->and($card->payload['text'])->toBe('Zákazníkovi bych odpověděla takhle. Můžu to poslat?')
        ->and($card->payload['command'])->toEqual(['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => $message->body], 'reply_to_input_id' => $customer['input']]])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME, HandoffTemplate::NAME])
        ->and($handoff->initiated_by)->toBe(InitiatedBy::Handoff)
        ->and($handoff->allowed_when_silent)->toBeTrue()
        ->and(Outbound::message($a, $handoff->id)->status)->toBe(OutboundStatus::Sent)
        // Stažená odpověď neodešla, takže oznámení AI nese až šablona předání (ADR 0033).
        ->and(array_column(Outbound::sms(), 'text'))->toBe([Outbound::message($a, $handoff->id)->body])
        ->and(Outbound::message($a, $handoff->id)->body)->toEndWith($handoff->body);
});

it('mimo režim čekající odpověď odejde, karta ani šablona předání nevzniknou', function () {
    $a = Companies::create('Hájek podlahy');
    [$customer, $message] = silentWaitingReply($a);

    Outbound::dispatch('2026-11-03 10:02');
    silentSettle();

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toBe([])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME]);
});

it('„Píšu sám“ odejde i v režimu: zařazená před zapnutím i napsaná v něm', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $write = fn (string $text, string $key) => Outbound::queued($a, app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], $text, null, $key));
    $before = $write('Zítra v osm jsem u vás.', 'own-1');
    Outbound::silent($a, $customer['person']);
    $during = $write('Vezmu i lišty.', 'own-2');

    Outbound::dispatch('2026-11-03 10:02');
    silentSettle();

    expect([$before->allowed_when_silent, $during->allowed_when_silent])->toBe([true, true])
        ->and(Outbound::message($a, $before->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $during->id)->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(Outbound::sms(), 'text'))->toBe(['Zítra v osm jsem u vás.', 'Vezmu i lišty.'])
        ->and(Outbound::proposals($a))->toBe([]);
});

it('karta ze stažené zprávy schválená po vypnutí režimu odejde zákazníkovi', function () {
    $a = Companies::create('Hájek podlahy');
    [$customer, $message] = silentWaitingReply($a);
    Outbound::silent($a, $customer['person']);
    Outbound::dispatch('2026-11-03 10:02');
    silentSettle();
    [$card] = Outbound::proposals($a);

    CompanyActions::run($a, new SetReplyMode($customer['person'], ReplyMode::Normal));
    Proposals::answer($a, Proposals::tradesman($a), $card->id, ['decision' => 'approve']);
    silentSettle();
    Outbound::dispatch('2026-11-03 10:05');
    [, , $approved] = Outbound::outgoing($a, $customer['room']);

    // Karta bez tahu: původ nejpřísnější (`assistant`), takže zpráva zákazníka pozdraví jako každá zahajovaná.
    expect($approved->body)->toBe("Dobrý den. {$message->body}")
        ->and($approved->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($approved->proposal_id)->toBe($card->id)
        ->and($approved->allowed_when_silent)->toBeTrue()
        ->and($approved->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(Outbound::sms(), 'text'))->toContain($approved->body);
});
