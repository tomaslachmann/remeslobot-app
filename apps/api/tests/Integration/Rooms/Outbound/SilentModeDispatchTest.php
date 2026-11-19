<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\TurnKey;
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
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * „Mluvím jen já“ zapnuté po zařazení zprávy (#1175, rozhodnutí 1 a 2 v #182): režim se kontroluje i při převzetí
 * k odeslání. Zpráva, která v režimu ven nesmí, neodejde: dispečer ji stáhne s důvodem `silent_mode`. Kartu a šablonu
 * předání dostane jen odpověď z tahu zákazníka (šev 3, `SilentQueuedReplyTest`); zpráva odjinud (zahajovaná, připomínka, z tahu Hlídače)
 * se jen stáhne, Bára v režimu sama nezahajuje (rozhodnutí manažera k review #1241). Přeověření a tiché hodiny mají
 * přednost. Text řemeslníka („Píšu sám“) odejde. Šev 1: odchozí zprávy a dispečer. Konzumenti vidí jen commitnuté
 * události, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    // Odchozí zprávy jdou skutečnou frontou, ne záznamníkem testů návrhů.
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

/** @return list<string|null> šablony odchozích zpráv místnosti v pořadí (`null` = text bez šablony) */
function silentTemplates(Company $company, string $room): array
{
    return array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($company, $room));
}

it('zpráva mimo tah zákazníka čekající ve frontě po zapnutí režimu neodejde: jen se stáhne, bez karty a bez předání', function (InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, $initiatedBy, $customer['input']));
    Outbound::silent($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));
    silentSettle();

    expect($message->allowed_when_silent)->toBeFalse()
        ->and($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'silent_mode', 'ask' => 'silent_mode'])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('silent_mode')
        ->and(Outbound::proposals($a))->toBe([])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME])
        ->and(Outbound::sms())->toBe([]);
})->with(['odpověď mimo tah' => InitiatedBy::Reply, 'zahajovaná' => InitiatedBy::Assistant]);

it('zpráva z tahu, který není tah zákazníka (Hlídač, rozhovor s řemeslníkem), se jen stáhne: bez karty a bez předání', function (AssistantMode $mode) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $key = TurnKey::call(Turns::finished($a, $mode, $customer['room']), 1, 0);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input'], $key));
    Outbound::silent($a, $customer['person']);

    Outbound::dispatch('2026-11-03 10:02');
    silentSettle();

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('silent_mode')
        ->and(Outbound::proposals($a))->toBe([])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME])
        ->and(Outbound::sms())->toBe([]);
})->with(['Hlídač' => AssistantMode::Watcher, 'řemeslník' => AssistantMode::Tradesman]);

it('zahajovaná zpráva držená tichými hodinami: ráno se po zapnutí režimu stáhne, bez karty a bez předání', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Outbound::silent($a, $customer['person']);

    Outbound::dispatch('2026-11-03 21:00');
    $night = Outbound::message($a, $message->id)->status;
    Outbound::dispatch('2026-11-04 10:00');
    silentSettle();

    expect($message->held_until)->not->toBeNull()
        ->and($night)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('silent_mode')
        ->and(Outbound::proposals($a))->toBe([])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME])
        ->and(Outbound::sms())->toBe([]);
});

it('přeověření má přednost: zahajovanou zprávu, kterou předběhl zákazník, stáhne jako dřív, ne kvůli režimu', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Outbound::write($a, $customer, 'sms');
    Outbound::silent($a, $customer['person']);

    Outbound::dispatch('2026-11-03 10:02');
    silentSettle();

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('customer_wrote')
        ->and(Outbound::proposals($a))->toBe([])
        ->and(silentTemplates($a, $customer['room']))->toBe([ReminderTemplate::NAME]);
});

it('mimo režim čekající zpráva odejde', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $customer['input']));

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
