<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zákaz kontaktu na hranici odchozích zpráv (#1038, zakladatel 12. 11. 2026): zákazník řekl „nepište mi“ a Bára mu
 * sama nepíše žádným kanálem. Zpráva s původem, který zákaz drží (zahajovaná i z tahu Hlídače, šablona předání,
 * „ověřím a ozvu se“), se nezařadí (`contact_refused`), a zařazená před zákazem se při převzetí stáhne bez otázky
 * řemeslníkovi; stejně zpráva, kterou zahajuje Bára na pokyn řemeslníka (#2064). Odpověď na to, co zákazník napsal sám,
 * a zpráva řemeslníka odejdou. „Zase pište“ zákaz zruší.
 * Šev 1: odchozí zprávy a dispečer. Konzumenti vidí jen commitnuté události, proto bez obalující transakce.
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

function refuseContact(Company $company, string $personId, bool $refused = true): void
{
    expect(CompanyActions::run($company, new SetContactRefusal($personId, $refused))->ok())->toBeTrue();
}

function refusalSettle(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Obsah zprávy s daným původem: šablona předání a „ověřím a ozvu se“ skutečné, ostatní testovací připomínka. */
function refusalContent(InitiatedBy $origin): HandoffTemplate|ReplyPendingTemplate|ReminderTemplate
{
    return match ($origin) {
        InitiatedBy::Handoff => new HandoffTemplate,
        InitiatedBy::ReplyPending => new ReplyPendingTemplate,
        default => new ReminderTemplate,
    };
}

it('zákazníkovi se zákazem se zpráva od Báry nezařadí v žádném kanálu', function (string $channel, InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, $channel);
    refuseContact($a, $customer['person']);

    $result = Outbound::send($a, $customer['room'], refusalContent($origin), $origin, $customer['input']);
    Outbound::dispatch('2026-11-03 10:02');

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('contact_refused')
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([])
        ->and(Outbound::sms())->toBe([])
        ->and(TestTransport::$sent)->toBe([]);
})->with(['výloha' => 'storefront', 'SMS' => 'sms', 'e-mail' => 'email'])
    ->with(['zahajovaná' => InitiatedBy::Assistant, 'šablona předání' => InitiatedBy::Handoff, 'ověřím a ozvu se' => InitiatedBy::ReplyPending]);

it('karta Hlídače, kterou řemeslník schválí, zákazníkovi se zákazem neodejde; bez zákazu odejde s původem assistant', function (bool $refused, array $expected) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    if ($refused) {
        refuseContact($a, $customer['person']);
    }
    // Karta tvrdí původ řemeslníka; skutečný původ dovolí jen tah, který ji založil (`WatcherMode::proposalOrigin()`).
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Zítra dorazím v osm.'], 'reply_to_input_id' => null]];
    $card = Proposals::id(Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat?', 'command' => $command], $customer['room'], turnId: Turns::finished($a, AssistantMode::Watcher, $customer['room']))));

    Proposals::answer($a, Proposals::tradesman($a), $card, ['decision' => 'approve']);
    refusalSettle();

    expect(array_map(fn (RoomMessage $message) => $message->initiated_by, Outbound::outgoing($a, $customer['room'])))->toBe($expected);
})->with(['se zákazem' => [true, []], 'bez zákazu' => [false, [InitiatedBy::Assistant]]]);

it('zpráva zařazená před zákazem se při převzetí stáhne bez otázky řemeslníkovi, ať má jakýkoli původ, který zákaz drží', function (InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], refusalContent($origin), $origin, $customer['input']));
    refuseContact($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));
    refusalSettle();

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'contact_refused', 'ask' => null])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('contact_refused')
        ->and(Outbound::proposals($a))->toBe([])
        ->and(Outbound::sms())->toBe([]);
})->with(['zahajovaná' => InitiatedBy::Assistant, 'šablona předání' => InitiatedBy::Handoff, 'ověřím a ozvu se' => InitiatedBy::ReplyPending]);

it('šablonu, kterou zahajuje Bára na pokyn řemeslníka (původ `tradesman`), zákaz po zařazení stáhne; tutéž šablonu jako reakci ne (#2064)', function (bool $initiated, OutboundStatus $status) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $template = new MessageTemplates([new ReminderTemplate])->render(new ReminderTemplate()->name());
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $initiated ? $template->initiated() : $template, InitiatedBy::Tradesman, $customer['input']));
    refuseContact($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($message->assistant_initiated)->toBe($initiated)
        ->and(Outbound::message($a, $message->id))->status->toBe($status);
})->with(['zahajuje ji Bára' => [true, OutboundStatus::Withdrawn], 'reakce na pokyn' => [false, OutboundStatus::Dispatching]]);

it('zahajovaná zpráva držená tichými hodinami se ráno po zákazu stáhne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    refuseContact($a, $customer['person']);

    Outbound::dispatch('2026-11-04 10:00');
    refusalSettle();

    expect($message->held_until)->not->toBeNull()
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('contact_refused')
        ->and(Outbound::sms())->toBe([]);
});

it('zákaz se při převzetí kontroluje před tichými hodinami: zpráva zralá po 18:00 se stáhne, nepodrží se do rána', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 17:58');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    refuseContact($a, $customer['person']);

    Outbound::at('2026-11-03 18:30');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($message->held_until)->toBeNull()
        ->and($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'contact_refused', 'ask' => null])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->held_until->toBeNull();
});

it('místnost bez člověka (skryté číslo) zákaz nemá: zpráva každého původu, který zákaz drží, se zařadí a při převzetí odejde', function (InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    $received = Rooms::sms($a, null, 'Kolik stojí podlaha?');
    $room = (string) $received->roomId;
    $message = Outbound::queued($a, Outbound::send($a, $room, refusalContent($origin), $origin, (string) $received->messageId));

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect(Outbound::roomPerson($a, $room))->toBeNull()
        ->and($claim->data)->toMatchArray(['outcome' => 'dispatching']);
})->with(['zahajovaná' => InitiatedBy::Assistant, 'šablona předání' => InitiatedBy::Handoff, 'ověřím a ozvu se' => InitiatedBy::ReplyPending]);

it('zákazník se zákazem napsal sám: odpověď Báry odejde, zařazená před zákazem i po něm', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $before = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $customer['input']));
    refuseContact($a, $customer['person']);
    $again = Outbound::write($a, $customer, 'sms');
    $after = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $again));

    // Druhá odpověď může počkat, než se rozhodne o oznámení AI u první; druhý běh ji vezme.
    Outbound::dispatch('2026-11-03 10:02');
    Outbound::dispatch('2026-11-03 10:03');
    refusalSettle();

    expect(Outbound::message($a, $before->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $after->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(2);
});

it('zákaz platí jen pro Báru: „Píšu sám“ odejde, zařazené před zákazem i napsané po něm', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $write = fn (string $text, string $key) => Outbound::queued($a, app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], $text, null, $key));
    $before = $write('Zítra v osm jsem u vás.', 'own-1');
    refuseContact($a, $customer['person']);
    $during = $write('Vezmu i lišty.', 'own-2');

    Outbound::dispatch('2026-11-03 10:02');
    refusalSettle();

    expect(Outbound::message($a, $before->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $during->id)->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(Outbound::sms(), 'text'))->toBe(['Zítra v osm jsem u vás.', 'Vezmu i lišty.']);
});

it('zákaz má přednost před „mluvím jen já“ při zařazení', function (InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    Outbound::silent($a, $customer['person']);
    refuseContact($a, $customer['person']);

    $result = Outbound::send($a, $customer['room'], refusalContent($origin), $origin, $customer['input']);

    expect($result->data['code'] ?? null)->toBe('contact_refused')
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
})->with(['zahajovaná' => InitiatedBy::Assistant, 'šablona předání' => InitiatedBy::Handoff, 'ověřím a ozvu se' => InitiatedBy::ReplyPending]);

it('zákaz má přednost před „mluvím jen já“ při převzetí: stažení bez otázky a bez karty', function (InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], refusalContent($origin), $origin, $customer['input']));
    Outbound::silent($a, $customer['person']);
    refuseContact($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));
    refusalSettle();

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'contact_refused', 'ask' => null])
        ->and(Outbound::proposals($a))->toBe([])
        ->and(Outbound::outgoing($a, $customer['room']))->toHaveCount(1);
})->with(['zahajovaná' => InitiatedBy::Assistant, 'ověřím a ozvu se' => InitiatedBy::ReplyPending]);

it('zákaz se při převzetí kontroluje před přeověřením: důvod je zákaz, ne „zákazník mezitím napsal“', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Outbound::write($a, $customer, 'sms');
    refuseContact($a, $customer['person']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'contact_refused', 'ask' => null]);
});

it('„zase pište“ zákaz zruší: zahajovaná zpráva se zase zařadí a odejde', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    refuseContact($a, $customer['person']);
    refuseContact($a, $customer['person'], false);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(1);
});

it('zákaz je událost člověka bez osobních údajů a posune verzi člověka; stejný stav znovu nic nezapíše', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $before = People::load($a, $customer['person'])['person']->version;
    $set = fn (bool $refused) => CompanyActions::run($a, new SetContactRefusal($customer['person'], $refused))->data;

    $first = $set(true);
    $again = $set(true);
    $back = $set(false);
    $events = CompanyActions::events($a, 'person.contact_refusal_changed');

    expect([$first['version'], $again['version'], $back['version']])->toBe([$before + 1, $before + 1, $before + 2])
        ->and([$first['contact_refused'], $again['contact_refused'], $back['contact_refused']])->toBe([true, true, false])
        ->and([$first['changed'], $again['changed'], $back['changed']])->toBe([true, false, true])
        ->and(People::load($a, $customer['person'])['person'])->version->toBe($before + 2)->contact_refused->toBeFalse()
        ->and(array_map(fn (array $event) => [$event['aggregate_id'], $event['payload']], $events))->toBe([
            [$customer['person'], ['refused' => true]],
            [$customer['person'], ['refused' => false]],
        ]);
});
