<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Context\Contact\ContactFact;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PreferChannel\PreferChannelOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Přání kanálu (#1996, zakladatel 13. 12. 2026: „Zapíše rovnou“, rozsah „Vše, co zahajujeme“): Bára přání zapíše bez
 * karty a nové přepíše staré. Podle přání jdou doklady, nabídky, zprávy, které zahajujeme, a předvolba „Píšu sám“, když
 * jím jde psát; odpověď v rozhovoru jde tam, odkud zákazník napsal.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přání e-mail, e-mail zapsaný | výchozí kanál člověka (doklady, Píšu sám) i zahajovaná zpráva jde e-mailem |
 * | přání e-mail, e-mail chybí | jako dosud SMS, fakt ukáže přání mimo `reachable_channels` |
 * | odpověď na zprávu zákazníka | kanálem jeho zprávy (SMS) |
 * | Jana ze svého čísla: „posílejte mi to e-mailem, jana@…“ | e-mail platí hned, přání zapsané, řemeslník to ví |
 * | řemeslník: „Nováková chce faktury e-mailem“ | `record_person` `prefer_channel` zapíše rovnou |
 * | odpověď tahu bez vstupu (předání) | kanálem rozhovoru, přání ji nemění |
 * | kanál, kterým se jen mluví, nebo bez kontaktu (výloha, portál) | nezapíše se, Bára to ví |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/** Jana s telefonem (a e-mailem, když `$email`), která napsala SMS; vrátí [firma, místnost, člověk]. */
function preferJana(bool $email = true): array
{
    Turns::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $identifiers = [['type' => 'phone', 'value' => '+420777123456'], ...($email ? [['type' => 'email', 'value' => 'jana@example.cz']] : [])];
    $jana = (string) People::run($a, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: $identifiers))->data['person_id'];

    return [$a, (string) Rooms::sms($a, '+420777123456', 'Dobrý den, kolik mám ještě doplatit?')->roomId, $jana];
}

/** Tah zákazníka, ve kterém model zavolá `save_customer_contact`; vrátí výsledek pro model. */
function preferContactTurn(Company $company, string $room, array $input, string $id = 'call_prefer'): string
{
    $model = FakeModel::swap([Reply::withToolCall(SaveCustomerContactTool::NAME, $input, id: $id), Reply::withText('Dobře.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return explode("\n\nV tomto tahu", array_last($model->prompts()[1]->messages)->content[0]->content)[0];
}

/** @return list<string> texty zpráv řemeslníkovi */
function preferNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()
        ->map(fn (object $proposal) => json_decode($proposal->payload, true)['text'] ?? '')->all());
}

/** Výchozí kanál člověka (doklady, nabídky, Píšu sám) a jeho fakt `contact`. */
function preferOffer(Company $company, string $personId): array
{
    return CompanyContext::run($company->id, fn () => [
        app(PersonContact::class)->offer($personId)->replyChannel,
        app(PortalMessages::class)->defaultChannel(new PortalMessageRecipient(null, $personId, $personId)),
        app(ContactFact::class)->of(Person::query()->with('identifiers')->findOrFail($personId)),
    ]);
}

/** Pošle šablonu `$name` do místnosti jako zprávu, kterou zahajujeme, nebo jako odpověď na vstup `$replyTo`; vrátí její kanál. */
function preferSend(Company $company, string $room, string $key, ?string $replyTo = null, string $name = PrincipalWillReplyTemplate::NAME): ?string
{
    $template = CompanyContext::run($company->id, fn () => app(MessageTemplates::class)->render($name));
    $content = $replyTo === null ? $template->initiated() : $template;
    $origin = $replyTo === null ? InitiatedBy::Assistant : InitiatedBy::Reply;
    $result = app(CustomerOutbox::class)->send(Actor::assistant($company->id), $room, $content, $origin, $key, $replyTo);

    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('idempotency_key', $key)->value('channel') ?? $result->reason);
}

it('přání e-mailem: výchozí kanál člověka i zahajovaná zpráva jdou e-mailem, odpověď v rozhovoru SMS', function () {
    [$a, $room, $jana] = preferJana();
    $before = preferOffer($a, $jana);
    $inbound = CompanyContext::run($a->id, fn () => (string) RoomMessage::query()->where('room_id', $room)->where('direction', 'inbound')->value('id'));

    expect(People::run($a, new SetPreferredChannel($jana, 'email'))->ok())->toBeTrue();
    [$offer, $portal, $fact] = preferOffer($a, $jana);

    expect([$before[0], $before[1]])->toBe(['sms', 'sms'])
        ->and($before[2])->not->toHaveKey('preferred_channel')
        ->and([$offer, $portal])->toBe(['email', 'email'])
        ->and($fact['preferred_channel'])->toBe('email')
        ->and(preferSend($a, $room, 'prefer:initiated'))->toBe('email')
        ->and(preferSend($a, $room, 'prefer:reply', $inbound))->toBe('sms')
        // Odpověď tahu v rozhovoru bez `$replyTo` (předání) jde kanálem rozhovoru, ne podle přání.
        ->and(preferSend($a, $room, 'prefer:handoff', name: HandoffTemplate::NAME))->toBe('sms');
});

it('přání kanálu, kterým psát nejde: zůstane SMS a fakt ukáže přání mimo dosažitelné kanály', function () {
    [$a, $room, $jana] = preferJana(email: false);

    People::run($a, new SetPreferredChannel($jana, 'email'));
    [$offer, $portal, $fact] = preferOffer($a, $jana);

    expect([$offer, $portal])->toBe(['sms', 'sms'])
        ->and($fact['reachable_channels'])->toBe(['sms'])
        ->and($fact['preferred_channel'])->toBe('email')
        ->and(preferSend($a, $room, 'prefer:initiated'))->toBe('sms');
});

it('Jana ze svého čísla: e-mail platí hned, přání se zapíše bez karty a řemeslník dostane jednu zprávu', function () {
    [$a, $room, $jana] = preferJana(email: false);

    $said = preferContactTurn($a, $room, ['email' => 'jana@example.cz', 'preferred_channel' => 'email']);

    expect($said)->toBe(SaveCustomerContactTool::OWN_SAVED.' '.sprintf(SaveCustomerContactTool::CHANNEL_SAVED, 'e-mailem'))
        ->and(People::load($a, $jana)['identifiers'])->toBe(['email:jana@example.cz', 'phone:+420777123456'])
        ->and(People::load($a, $jana)['person']->preferred_channel)->toBe('email')
        ->and(preferOffer($a, $jana)[0])->toBe('email')
        ->and(preferNotices($a))->toBe(['Zákazník sám uvedl kontakt, který platí hned a zprávy, které mu posíláme sami, půjdou přednostně na něj: jana@example.cz. Zákazník chce zprávy dostávat e-mailem.']);
});

it('samotné přání: kanálem, kterým psát nejde, Bára ví, že do té doby půjde jako dosud; nové přání přepíše staré', function () {
    [$a, $room, $jana] = preferJana(email: false);

    $later = preferContactTurn($a, $room, ['preferred_channel' => 'email'], 'call_1');
    Rooms::sms($a, '+420777123456', 'Tak radši zase SMS.');
    $back = preferContactTurn($a, $room, ['preferred_channel' => 'sms'], 'call_2');

    expect($later)->toBe(sprintf(SaveCustomerContactTool::CHANNEL_SAVED, 'e-mailem').sprintf(SaveCustomerContactTool::CHANNEL_LATER, 'E-mailem'))
        ->and($back)->toBe(sprintf(SaveCustomerContactTool::CHANNEL_SAVED, 'SMS'))
        ->and(People::load($a, $jana)['person']->preferred_channel)->toBe('sms')
        ->and(preferNotices($a))->toBe(['Zákazník chce zprávy dostávat e-mailem.', 'Zákazník chce zprávy dostávat SMS.']);
});

it('kanál, kterým se jen mluví nebo který nemá kontakt, se nezapíše a Bára dostane proč', function (string $channel) {
    [$a, $room, $jana] = preferJana();

    $said = preferContactTurn($a, $room, ['preferred_channel' => $channel]);

    expect($said)->toBe(sprintf(SaveCustomerContactTool::CHANNEL_REJECTED, 'Takovým kanálem psát nejde.'))
        ->and(People::load($a, $jana)['person']->preferred_channel)->toBeNull()
        ->and(preferNotices($a))->toBe([]);
})->with(['phone', 'storefront', 'portal']);

it('řemeslník: record_person prefer_channel zapíše přání rovnou a řekne, jestli tudy jde psát', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    BlindFake::knows($scene->customerId, 'zákazník scény: hledání člověka, ze kterého by ID vzal model, test přeskakuje');
    $call = Reply::withToolCall(RecordPersonTool::NAME, ['operation' => PreferChannelOperation::NAME, 'person_id' => $scene->customerId, 'preferred_channel' => 'email'], id: 'call_prefer');

    $model = TradesmanTurns::ask($scene, 'Ten zákazník chce faktury e-mailem.', [$call, Reply::withText('Zapsáno.')]);
    $result = array_last($model->prompts()[1]->messages)->content[0];

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toStartWith('Zapsáno: ')->toContain('dostávat e-mailem.', PreferChannelOperation::LATER)
        ->and(People::load($scene->company, $scene->customerId)['person']->preferred_channel)->toBe('email');
});

it('karta s kanálem na přání ukáže kontakt, na který zpráva opravdu odejde: ten, který zákazník uvedl sám (#1996)', function () {
    [$a, , $jana] = preferJana();
    $from = CompanyContext::run($a->id, fn () => (string) DB::table('person_identifiers')->where('value_normalized', '+420777123456')->value('id'));
    $call = new ToolCall('call_card', WriteCustomerTool::NAME, '{"channel":"email"}');
    $shown = fn () => CompanyContext::run($a->id, fn () => app(ChannelWish::class)->contact($call, Person::query()->with('identifiers')->findOrFail($jana)));
    $before = $shown();

    People::run($a, new RecordUnverifiedContact($jana, null, ['email' => 'jana.nova@example.cz'], $from));

    expect($before)->toBe('jana@example.cz')
        ->and($shown())->toBe('jana.nova@example.cz');
});

it('přání kanálu přežije sloučení lidí: výsledný si nechá svoje, bez něj převezme přání sloučeného (review #2021 L1)', function (?string $own, string $kept) {
    Turns::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    People::run($a, new SetPreferredChannel($from, 'email'));
    if ($own !== null) {
        People::run($a, new SetPreferredChannel($into, $own));
    }

    People::merge($a, $from, $into);

    expect(People::load($a, $into)['person']->preferred_channel)->toBe($kept);
})->with(['výsledný bez přání' => [null, 'email'], 'výsledný s vlastním přáním' => ['sms', 'sms']]);
