<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ResendUndelivered\ResendUndeliveredTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Nedoručená zpráva: Bára navrhne jiný kanál (#1592, story #37 UC-6). Fakt ve složce Hlídače (`undelivered_message`)
 * a karta nového pokusu `resend_undelivered` se skutečnou frontou odchozích zpráv a exekutorem karet; co s nedoručením
 * udělat a kdy, rozhodne model (podnět `room.message_status_changed` už je, `CueingEventsTest`). Zákazník Jan Novák
 * napsal e-mailem a má mobil; připomínka Báry e-mailem nedošla (poskytovatel ji odmítl). Úterý 3. 11. 2026.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | e-mail nedošel | složka: `person_id`, kanál, čas, důvod, původ, text, `reachable_channels` (sms, email) |
 * | po nedoručené odešla další zpráva / nedoručená starší 14 dní | ve složce nic |
 * | `resend_undelivered` SMS | karta „Komu: … Zpráva poslaná e-mailem nedošla, poslala bych ji znovu SMS.“ se zněním bez oznámení AI; nic neodejde |
 * | řemeslník souhlasí | nová zpráva SMS s týmž textem, nedoručená zůstane `failed`; ve složce už nic |
 * | nic nedoručeného / zpráva s odkazem do portálu / zákaz kontaktu / kanál, kudy nedojde | karta nevznikne, Bára ví proč a co dál |
 * | úvod „Dobrý den.“ od převzetí | v kartě není; text, který napsal řemeslník, se nemění |
 * | zpráva „Píšu sám“, řemeslník: „pošli mu to SMS“ | karta v jeho rozhovoru s původem `tradesman`; po souhlasu zpráva řemeslníka |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'email');
    $this->message = Outbound::queued($this->company, Outbound::send($this->company, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    TestTransport::$send = 'failed';
    Outbound::dispatch('2026-11-03 10:30');
    TestTransport::$send = 'sent';
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @return list<array<string, mixed>> */
function undeliveredFolder(Company $company, string $room): array
{
    return Dossiers::of($company, CueSubject::ROOM, $room)['open_items'][UndeliveredItems::NAME] ?? [];
}

/**
 * Volání `resend_undelivered` v doběhlém tahu režimu `$mode` (Hlídač nad místností, řemeslník ve svém rozhovoru).
 *
 * @param  array<string, mixed>  $input
 */
function undeliveredCall(Company $company, string $room, array $input, AssistantMode $mode = AssistantMode::Watcher): ToolOutcome
{
    $member = $mode === AssistantMode::Watcher ? null : Proposals::tradesman($company);
    $turnId = $member === null ? Turns::finished($company, $mode, $room) : Turns::finished($company, $mode, $member, ConversationTurnSubject::NAME);
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->findOrFail($turnId))->turn();
    $call = new ToolCall('call_undelivered', ResendUndeliveredTool::NAME, json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $actor = $member === null ? Actor::assistant($company->id) : Actor::assistantFor($company->id, $member);

    return app(TurnTools::class)->get(ResendUndeliveredTool::NAME)->run($call, new ToolRun($turn, TurnKey::call($turnId, 1, 0), $actor));
}

function undeliveredCard(Company $company, ?string $id): Proposal
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($id));
}

it('složka ukáže nedoručenou zprávu s důvodem, původem a kanály, kterými jde člověku teď napsat', function () {
    $message = Outbound::message($this->company, $this->message);

    expect([$message->status, $message->status_reason])->toBe([OutboundStatus::Failed, 'rejected_by_provider'])
        ->and(undeliveredFolder($this->company, $this->customer['room']))->toBe([[
            'person_id' => $this->customer['person'],
            'channel' => 'email',
            'sent_at' => '2026-11-03T10:00:00+01:00',
            'reason' => 'rejected_by_provider',
            'initiated_by' => 'assistant',
            'body' => $message->body,
            'reachable_channels' => ['sms', 'email'],
        ]]);
});

it('po nedoručené odešla další zpráva, nebo je nedoručená starší 14 dní: ve složce nic', function (Closure $arrange) {
    $arrange($this->company, $this->customer['room'], $this->message);

    expect(undeliveredFolder($this->company, $this->customer['room']))->toBe([]);
})->with([
    'další zpráva' => [fn (Company $company, string $room) => Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant, key: 'test:next')],
    'starší 14 dní' => [fn (Company $company, string $room, string $message) => Dossiers::patchMessage($message, ['created_at' => '2026-10-19 08:00:00+00'])],
]);

it('další zpráva, kterou řemeslník vrátil, nedoručenou nepřekryje', function () {
    $next = Outbound::queued($this->company, Outbound::send($this->company, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant, key: 'test:next'));
    Dossiers::patchMessage($next->id, ['status' => OutboundStatus::Undone->value]);

    expect(array_column(undeliveredFolder($this->company, $this->customer['room']), 'channel'))->toBe(['email']);
});

it('resend_undelivered založí kartu SMS se zněním bez oznámení AI a nic neodejde', function () {
    $outcome = undeliveredCall($this->company, $this->customer['room'], ['person_id' => $this->customer['person'], 'channel' => 'sms']);
    $card = undeliveredCard($this->company, $outcome->proposalId);

    expect($outcome->isError)->toBeFalse()
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->payload['text'])->toBe('Komu: Jan Novák, +420 731 000 111. Zpráva poslaná e-mailem nedošla, poslala bych ji znovu SMS. Můžu ji poslat?')
        ->and(data_get($card->payload, 'command.input'))->toEqual(['initiated_by' => 'assistant', 'reply' => ['text' => 'Připomínám nabídku na podlahu.'], 'reply_to_input_id' => null, 'channel' => 'sms'])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toHaveCount(1);
});

it('souhlas pošle zprávu znovu SMS jako novou; nedoručená zůstane a složka už nic nehlásí', function () {
    $outcome = undeliveredCall($this->company, $this->customer['room'], ['person_id' => $this->customer['person'], 'channel' => 'sms']);

    expect(Proposals::answer($this->company, Proposals::tradesman($this->company), (string) $outcome->proposalId, ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();
    [$failed, $resent] = Outbound::outgoing($this->company, $this->customer['room']);

    expect([$failed->id, $failed->status])->toBe([$this->message, OutboundStatus::Failed])
        ->and([$resent->channel, $resent->body, $resent->initiated_by, $resent->author_kind])->toBe(['sms', 'Připomínám nabídku na podlahu.', InitiatedBy::Assistant, AuthorKind::Assistant])
        ->and(undeliveredFolder($this->company, $this->customer['room']))->toBe([]);
});

it('karta nevznikne, když není co poslat znovu, zpráva nese odkaz, zákazník nechce zprávy nebo kanálem nedojde', function (Closure $arrange, string $channel, string $expected) {
    $arrange($this->company, $this->customer, $this->message);

    $outcome = undeliveredCall($this->company, $this->customer['room'], ['person_id' => $this->customer['person'], 'channel' => $channel]);

    expect($outcome->text)->toBe($expected)
        ->and($outcome->proposalId)->toBeNull();
})->with([
    'nic nedoručeného' => [fn (Company $c, array $customer, string $message) => Dossiers::patchMessage($message, ['status' => 'delivered']), 'sms', ResendUndeliveredTool::NOTHING],
    'odkaz do portálu' => [fn (Company $c, array $customer, string $message) => Dossiers::patchMessage($message, ['link_kind' => 'portal', 'link_ref' => (string) Str::uuid7()]), 'sms', ResendUndeliveredTool::LINKED],
    'zákaz kontaktu' => [fn (Company $c, array $customer) => People::run($c, new SetContactRefusal($customer['person'], true)), 'sms', ResendUndeliveredTool::REFUSED],
    'e-mailem nedojde' => [fn () => TestTransport::$reaches = false, 'email', 'E-mailem teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.ResendUndeliveredTool::OTHER_CHANNEL],
]);

it('úvod „Dobrý den.“ od převzetí v kartě není; text, který napsal řemeslník, se nemění', function (string $author, string $text) {
    Dossiers::patchMessage($this->message, ['ai_disclosure' => false, 'author_kind' => $author, 'body' => AiDisclosure::GREETING.'. Připomínám nabídku na podlahu.']);

    $outcome = undeliveredCall($this->company, $this->customer['room'], ['person_id' => $this->customer['person'], 'channel' => 'sms']);

    expect(data_get(undeliveredCard($this->company, $outcome->proposalId)->payload, 'command.input.reply.text'))->toBe($text);
})->with([
    'parťák' => ['assistant', 'Připomínám nabídku na podlahu.'],
    'řemeslník' => ['tradesman', 'Dobrý den. Připomínám nabídku na podlahu.'],
]);

it('zpráva „Píšu sám“ nedošla: na pokyn řemeslníka karta v jeho rozhovoru a po souhlasu odejde jako jeho zpráva', function () {
    Dossiers::patchMessage($this->message, ['ai_disclosure' => false, 'author_kind' => 'tradesman', 'initiated_by' => 'tradesman', 'body' => 'Přijedu ve čtvrtek v 8.']);

    $outcome = undeliveredCall($this->company, $this->customer['room'], ['name' => 'Jan Novák', 'channel' => 'sms'], AssistantMode::Tradesman);
    expect(data_get(undeliveredCard($this->company, $outcome->proposalId)->payload, 'command.input.initiated_by'))->toBe('tradesman')
        ->and(Proposals::answer($this->company, Proposals::tradesman($this->company), (string) $outcome->proposalId, ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();
    $resent = Outbound::outgoing($this->company, $this->customer['room'])[1] ?? null;

    expect($resent)->toBeInstanceOf(RoomMessage::class)
        ->and([$resent?->channel, $resent?->body, $resent?->initiated_by, $resent?->author_kind])->toBe(['sms', 'Přijedu ve čtvrtek v 8.', InitiatedBy::Tradesman, AuthorKind::Tradesman]);
});
