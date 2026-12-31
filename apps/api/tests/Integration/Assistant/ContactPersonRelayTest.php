<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Slova řemeslníka pro kontaktní osobu (#137; zakladatel 22. 12. 2026: odpověď patří „Do místnosti zákazníka (Doporučeno)“,
 * „mluvím jen já“ u zákazníka „Platí i pro kontaktní osobu, vynutit kódem (Doporučeno)“): Bára jí je napíše z rozhovoru
 * s ním nástrojem `write_customer` pod dohodou o zprávách. Zákazník je Novák, jeho kontaktní osoba Jana.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „řekni jí…“, dohoda „sama“ | zpráva je u Nováka jako odpověď na její SMS, odejde jí, bez druhého představení |
 * | totéž, dohoda „zeptej se“ | karta u Nováka, po schválení odejde jí; není to karta odpovědi zákazníkovi |
 * | „řekni jí…“ a Bára dá `tell_customer: false` | výsledek řekne, kdo psal a že nic nedostal |
 * | psal zákazník i ona, v obou pořadích | navazující tah nevznikne, výsledek nese obě zprávy a oba lidi; oběma jde napsat v jednom tahu |
 * | řemeslník píše z Novákovy místnosti | jen `room_id` = Novák, s oběma rozpor, jen `person_id` = Jana |
 * | zápis po zavření neprojde | nic neodejde, výsledek řekne proč |
 * | Novák je „mluvím jen já“ | `write_customer` jí neprojde, i když ještě nepsala |
 * | zákaz zákazníka, psala i nepsala | neprojde a výsledek řekne, čí zákaz to je |
 * | zákaz její nebo jeho až po zprávě nebo kartě | neodejde |
 * | je kontaktem tichého zákazníka a sama zákazník | vlastní text ne, zpráva o její věci ano |
 * | historie, slib a „už mu to odešlo“ | zpráva jí se zákazníkovi nepočítá |
 * | řemeslník odpoví přímo na kartě s otázkou | dozví se, kdo to nedostal a co dál |
 * | podklady kontroly zprávy pro ni | jen její zprávy a co dostala ona |
 * | pokyn z Novákovy místnosti, zpráva jí | kontrola ví, že je i pro ni (`is_recipient`); dřívější slova tam (doplatek) a slova u jiného zákazníka ne |
 * | čekající zpráva jednoho | druhého nezastaví, téhož ano |
 * | nedoručená zpráva jednoho | druhému nejde, jemu jinudy ano |
 * | psala, ale je kontaktem i jiného zákazníka | její vlastní místnost |
 */

uses(CleanDatabase::class);

const RELAY_CONTACT = '+420602111222';

const RELAY_CUSTOMER = '+420777123456';

const RELAY_SAID = 'Řekni jí, že přijedu ve čtvrtek v osm.';

const RELAY_TEXT = 'Pan Hájek přijede ve čtvrtek v osm.';

const RELAY_OTHER = 'Pan Hájek se na fakturu podívá.';

/** „Nepište mi“ u ní, nebo u zákazníka. */
function relayRefuses(object $test, string $who): void
{
    expect(CompanyActions::run($test->company, new SetContactRefusal($who === 'ona' ? $test->contact : $test->scene->customerId, true))->ok())->toBeTrue();
}

/** Dohoda „nikdy nezahajuj“ s ní, nebo se zákazníkem. */
function relayNever(object $test, string $who): void
{
    Rules::id(Rules::agree($test->company, 'never_initiate', 'person', $who === 'ona' ? $test->contact : $test->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
}

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::bindOutbound();
    // Kontrola zprávy projde vždy; co dostala, čte `$this->checked`.
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    // Bez nevyřízené zprávy zákazníka ze scény: kdo psal, řekne až test.
    DB::connection(Connections::OWNER)->table('room_messages')->delete();
    $this->company = $this->scene->company;
    $this->contact = People::create($this->company, 'Jana Nováková', RELAY_CONTACT, roles: []);
    expect(Jobs::run($this->company, new AddJobContact($this->scene->jobId, $this->contact))->ok())->toBeTrue();
    BlindFake::knows($this->contact, 'person_id kontaktní osoby, skutečný model ho má z written_by nebo z contacts zakázky');
    BlindFake::knows($this->scene->customerId, 'person_id zákazníka, skutečný model ho má z výsledku close_handoff nebo ze zakázky');
    app(EventConsumers::class)->run();
    $this->in = fn (Closure $read): mixed => CompanyContext::run($this->company->id, $read);
    $this->room = ($this->in)(fn () => RoomCustomer::roomIdOfPerson($this->scene->customerId));

    // Lidé z `$messages` (telefon => text) napíšou v jedné dávce a řemeslník dostane předání; vrátí jeho ID.
    $this->handoff = function (array $messages = [RELAY_CONTACT => 'Kdy přijedete?']): string {
        foreach ($messages as $phone => $body) {
            expect(Rooms::sms($this->company, (string) $phone, $body)->roomId)->toBe($this->room);
        }
        FakeModel::swap([]);
        Turns::run($this->company, $this->room);
        Outbound::dispatch('2026-11-09 10:05');

        return ($this->in)(fn () => Proposal::query()->where('subject_id', $this->room)->where('type', 'question')->sole()->id);
    };
    $this->write = fn (array $input = [], string $id = 'call_write'): Closure => WriteCustomerScene::write($this->scene, ['person_id' => $this->contact, 'text' => RELAY_TEXT, ...$input], $id);
    // Řemeslník napíše `$said` a Bára udělá `$calls`; vrátí výsledky nástrojů.
    $this->ask = function (array $calls, string $said = RELAY_SAID, ?string $room = null): array {
        $this->model = TradesmanTurns::ask($this->scene, $said, [...$calls, Reply::withText('Hotovo.')], $room);
        app(EventConsumers::class)->run();

        return ReplyTurns::results($this->model);
    };
    $this->close = fn (string $handoff, bool $tell = true): Reply => Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => RELAY_SAID, 'tell_customer' => $tell], id: 'call_close');
    // Zpráva Báry, která v místnosti nedošla: zákazníkovi, nebo jako odpověď na `$replyTo`.
    $this->undelivered = function (?string $replyTo): string {
        $message = Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant, $replyTo));
        Dossiers::patchMessage($message->id, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'undeliverable', 'channel' => 'sms']);
        BlindFake::knows($message->id, 'nedoručená zpráva z přípravy testu');

        return $message->id;
    };
    // Komu zpráva jde, jedním pravidlem s odesláním: zpráva zákazníkovi odpovídá na jeho poslední zprávu, jí na její.
    $this->recipient = fn (RoomMessage $message): ?string => Addressee::recipient($this->company->id, $message->room_id, $message->reply_to_id)->personId;
    $this->input = fn (string $personId): string => ($this->in)(fn () => RoomMessage::query()->where('author_person_id', $personId)->where('direction', 'inbound')->orderByDesc('id')->firstOrFail()->id);
    $this->person = fn (string $id): Person => ($this->in)(fn () => Person::query()->with('identifiers')->findOrFail($id));
    $this->owner = fn (): string => sprintf(CustomerBans::OWNER, ($this->person)($this->scene->customerId)->shownName(), $this->scene->customerId);
    $this->phones = fn (): array => array_column(Outbound::sms(), 'phone');
    $this->approvals = fn (): array => array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    $this->checked = fn (): array => array_map(ReplyTurns::checkInput(...), array_values(array_filter($this->model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME)));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('slova řemeslníka jdou jí do místnosti zákazníka: odpověď na její SMS, na její číslo, bez druhého představení', function () {
    Rules::messagesDefault($this->company);
    $handoff = ($this->handoff)();

    $results = ($this->ask)([($this->close)($handoff), ($this->write)()]);
    $open = TradesmanTurns::subject(FollowUpTurns::turnPrompt($this->model)->system)['conversation']['open_proposals'][0]['customer_message'];
    Outbound::dispatch('2026-11-09 10:10');
    [$message] = WriteCustomerScene::sent($this->scene);

    expect($open['written_by'])->toBe(['name' => 'Jana Nováková', 'person_id' => $this->contact])
        ->and(explode("\n\n", $results[0][0])[0])->toBe(CloseHandoffTool::blockedFor(($this->person)($this->scene->customerId)->display_name, CustomerFollowUp::CONTACT_PERSON).CloseHandoffTool::contactIs(($this->person)($this->contact)))
        ->and($results[1][0])->toStartWith(TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'))
        ->and($message)->room_id->toBe($this->room)->reply_to_id->toBe(($this->input)($this->contact))->initiated_by->toBe(InitiatedBy::Tradesman)
        // Šablona předání (s představením) a potom slova řemeslníka, obojí na její číslo.
        ->and(($this->phones)())->toBe([RELAY_CONTACT, RELAY_CONTACT])
        ->and(Outbound::sms()[1]['text'])->toBe(RELAY_TEXT)
        ->and(Turns::handoffs($this->company))->toHaveCount(1);
    FollowUpTurns::assertNoJob();
});

it('zákazník představení ještě nedostal, i když ona ano: každý má svoje', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)();

    $results = ($this->ask)([($this->write)(), ($this->write)(['person_id' => $this->scene->customerId, 'text' => RELAY_OTHER], 'call_customer')]);

    expect($results[0][0])->toStartWith(TradesmanWriting::SENT)
        ->and($results[1])->toMatchArray([1 => true])
        ->and($results[1][0])->toStartWith(sprintf(strtok(OpeningCheck::TEXT, '.'), $this->room));
});

it('s dohodou „zeptej se“ karta čeká u zákazníka a po schválení odejde jí', function () {
    WriteCustomerScene::asks($this->scene);
    $handoff = ($this->handoff)();

    $results = ($this->ask)([($this->close)($handoff), ($this->write)()]);
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-09 10:10');
    [$card] = ($this->approvals)();
    $input = json_decode((string) $card['payload'], true, flags: JSON_THROW_ON_ERROR)['command']['input'];

    expect($results[1][0])->toStartWith(CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'))
        ->and($card['subject_id'])->toBe($this->room)
        ->and(WriteCustomerScene::cardText($card))->toContain('Jana Nováková')
        ->and($input['reply_to_input_id'])->toBe(($this->input)($this->contact))
        // Zahajovaná zpráva není odpověď zákazníkovi: novější odpověď jemu ji nesmí nahradit (#1990).
        ->and(app(CustomerReplyCommand::class)->customerInputId($input))->toBeNull()
        ->and(($this->phones)())->toBe([RELAY_CONTACT]);

    Proposals::answer($this->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'approve']);
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-09 10:15');

    expect(($this->phones)())->toBe([RELAY_CONTACT, RELAY_CONTACT])
        ->and(Outbound::sms()[1]['text'])->toContain(RELAY_TEXT);
});

it('dohoda „zeptej se“ jen u zákazníka platí i pro zprávu jí v jeho místnosti', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)();
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    ($this->ask)([($this->write)()]);

    expect(($this->approvals)())->toHaveCount(1)->and(WriteCustomerScene::sent($this->scene))->toBe([]);
});

it('„řekni jí…“ s tell_customer false: nic neodejde a výsledek řekne, kdo psal a s jakým person_id', function () {
    $handoff = ($this->handoff)();

    [[$result]] = ($this->ask)([($this->close)($handoff, tell: false)]);
    Outbound::dispatch('2026-11-09 10:10');

    expect(explode("\n\n", $result)[0])->toBe(CloseHandoffTool::keptFor(($this->person)($this->scene->customerId)->display_name).CloseHandoffTool::KEPT_CONTACT.CloseHandoffTool::contactIs(($this->person)($this->contact)))
        ->and(($this->phones)())->toBe([RELAY_CONTACT]);
    FollowUpTurns::assertNoJob();
});

it('psal zákazník i ona: samo nejde nic, výsledek nese obě zprávy a Bára napíše oběma', function (array $messages) {
    Rules::messagesDefault($this->company);
    $handoff = ($this->handoff)($messages);
    $customer = ['person_id' => $this->scene->customerId, 'text' => RELAY_OTHER];

    // Kdo z nich ještě nedostal představení, u toho první volání vrátí větu o něm.
    $results = ($this->ask)([($this->close)($handoff), ($this->write)(), ($this->write)(id: 'call_again'), ($this->write)($customer, 'call_customer'), ($this->write)($customer, 'call_customer_again')]);
    Outbound::dispatch('2026-11-09 10:10');
    $sent = [];
    foreach (WriteCustomerScene::sent($this->scene) as $message) {
        $sent[] = [$message->room_id, ($this->recipient)($message)];
    }

    expect($results[0][0])->toContain(CustomerFollowUp::BOTH_WROTE)
        ->toContain('Kdy přijedete?')->toContain('Kolik mám zaplatit?')
        ->toContain("Zákazník: person_id: {$this->scene->customerId}")
        ->toContain("Kontaktní osoba: Jana Nováková, person_id: {$this->contact}")
        ->and($sent)->toBe([[$this->room, $this->contact], [$this->room, $this->scene->customerId]])
        ->and(array_slice(($this->phones)(), 1))->toEqualCanonicalizing([RELAY_CONTACT, RELAY_CUSTOMER])
        ->and(collect(Outbound::sms())->slice(1)->firstWhere('phone', RELAY_CONTACT)['text'])->toContain(RELAY_TEXT)
        ->and(collect(Outbound::sms())->slice(1)->firstWhere('phone', RELAY_CUSTOMER)['text'])->toContain(RELAY_OTHER);
    FollowUpTurns::assertNoJob();
})->with([
    'poslední ona' => [[RELAY_CUSTOMER => 'Kolik mám zaplatit?', RELAY_CONTACT => 'Kdy přijedete?']],
    'poslední zákazník' => [[RELAY_CONTACT => 'Kdy přijedete?', RELAY_CUSTOMER => 'Kolik mám zaplatit?']],
]);

it('řemeslník píše z místnosti zákazníka: jen room_id je zákazník, jen person_id ona, obojí rozpor', function (array $input, ?string $to) {
    Rules::messagesDefault($this->company);
    $handoff = ($this->handoff)();
    $input = [...$input, ...(array_key_exists('room_id', $input) ? ['room_id' => $this->room] : [])];

    // Zákazník představení ještě nedostal: jemu zpráva odejde až druhým voláním.
    $results = ($this->ask)([($this->close)($handoff), ($this->write)($input), ($this->write)($input, 'call_again')], room: $this->room);
    $people = ['ona' => $this->contact, 'zákazník' => $this->scene->customerId];

    expect($results[0][0])->toContain('room_id vynech')
        ->and(array_map($this->recipient, WriteCustomerScene::sent($this->scene)))->toBe($to === null ? [] : [$people[$to]]);
})->with([
    'person_id' => [[], 'ona'],
    'person_id i room_id' => [['room_id' => true], null],
    'jen room_id' => [['room_id' => true, 'person_id' => null], 'zákazník'],
]);

it('zápis po zavření neprojde: věc je zavřená, nic neodejde a Bára ví proč', function () {
    Rules::messagesDefault($this->company);
    $handoff = ($this->handoff)();
    expect(CompanyActions::run($this->company, new SetContactRefusal($this->contact, true))->ok())->toBeTrue();

    $results = ($this->ask)([($this->close)($handoff), ($this->write)()]);
    Outbound::dispatch('2026-11-09 10:10');

    expect($results[0][1])->toBeFalse()
        ->and($results[1])->toBe([TradesmanWriting::REFUSED, true])
        ->and(($this->in)(fn () => Proposal::query()->findOrFail($handoff)->answered_at))->not->toBeNull()
        ->and(($this->phones)())->toBe([RELAY_CONTACT]);
});

it('zákazník „mluvím jen já“: ani jí Bára nenapíše, ať už psala nebo ne', function (bool $wrote) {
    Rules::messagesDefault($this->company);
    $handoff = $wrote ? ($this->handoff)() : null;
    Outbound::silent($this->company, $this->scene->customerId);

    $results = ($this->ask)([...($handoff === null ? [] : [($this->close)($handoff)]), ($this->write)()]);

    expect(array_last($results))->toBe([TradesmanWriting::SILENT_CONTACT.($this->owner)(), true])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(($this->approvals)())->toBe([]);
    if ($wrote) {
        expect($results[0][0])->toContain(CustomerFollowUp::SILENT_CONTACT)->not->toContain('write_customer');
    }
    FollowUpTurns::assertNoJob();
})->with(['psala' => true, 'ještě nepsala' => false]);

it('„nepište mi“ od zákazníka zastaví i zprávu jí a výsledek řekne, čí je', function (bool $wrote) {
    Rules::messagesDefault($this->company);
    $wrote ? ($this->handoff)() : null;
    relayRefuses($this, 'zákazník');

    [$result] = ($this->ask)([($this->write)()]);

    expect($result)->toBe([TradesmanWriting::REFUSED.CustomerBans::CONTACT_TOO.($this->owner)(), true])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with(['psala' => true, 'ještě nepsala' => false]);

it('dohoda „nikdy nezahajuj“ se zákazníkem drží i zprávu jí: z vlastní iniciativy Báry ji zastaví, na pokyn se zeptá karta a pošle ji jí', function (bool $instructed) {
    Rules::messagesDefault($this->company);
    ($this->handoff)();
    relayNever($this, 'zákazník');
    $instructed ? null : app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => false], JSON_THROW_ON_ERROR)));

    [$result] = ($this->ask)([($this->write)()]);
    $cards = ($this->approvals)();
    if (! $instructed) {
        expect($result)->toBe([TradesmanWriting::NEVER.CustomerBans::CONTACT_TOO.($this->owner)(), true])
            ->and($cards)->toBe([])
            ->and(WriteCustomerScene::sent($this->scene))->toBe([]);

        return;
    }
    Proposals::answer($this->company, $this->scene->workerId, (string) $cards[0]['id'], ['decision' => 'approve']);
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-09 10:15');

    expect($result[1])->toBeFalse()
        ->and(WriteCustomerScene::cardText($cards[0]))->toStartWith('Komu: Jana Nováková')->toEndWith('sama nepíšu. Mám poslat jen tuhle jednu zprávu?')
        ->and(array_map($this->recipient, WriteCustomerScene::sent($this->scene)))->toBe([$this->contact]);
})->with(['na pokyn' => true, 'z vlastní iniciativy' => false]);

it('zákaz, který přijde až po zprávě nebo kartě, ji zastaví, ať patří jí nebo zákazníkovi', function (Closure $ban, bool $wrote, bool $card) {
    $card ? WriteCustomerScene::asks($this->scene) : Rules::messagesDefault($this->company);
    $wrote ? ($this->handoff)() : null;
    // Kdo ještě nepsal, nemá představení: první volání vrátí větu o něm.
    ($this->ask)($wrote ? [($this->write)()] : [($this->write)(), ($this->write)(id: 'call_again')]);
    WriteCustomerScene::drain();
    $before = ($this->phones)();
    expect($card ? ($this->approvals)() : WriteCustomerScene::sent($this->scene))->toHaveCount(1);

    $ban($this);
    if ($card) {
        Proposals::answer($this->company, $this->scene->workerId, (string) ($this->approvals)()[0]['id'], ['decision' => 'approve']);
        WriteCustomerScene::drain();
    }
    Outbound::dispatch('2026-11-09 10:15');

    expect(($this->phones)())->toBe($before);
})->with([
    'ona: nepište mi' => [fn (object $test) => relayRefuses($test, 'ona'), true],
    'ona: nikdy nezahajuj' => [fn (object $test) => relayNever($test, 'ona'), true],
    'ona: mluvím jen já' => [fn (object $test) => Outbound::silent($test->company, $test->contact), true],
    'zákazník: mluvím jen já' => [fn (object $test) => Outbound::silent($test->company, $test->scene->customerId), true],
    'zákazník: mluvím jen já, ještě nepsala' => [fn (object $test) => Outbound::silent($test->company, $test->scene->customerId), false],
    'zákazník: nepište mi, ještě nepsala' => [fn (object $test) => relayRefuses($test, 'zákazník'), false],
    'zákazník: nikdy nezahajuj, ještě nepsala' => [fn (object $test) => relayNever($test, 'zákazník'), false],
])->with(['ve frontě' => false, 'na kartě' => true]);

it('kontaktní osoba tichého zákazníka, která je sama zákazník: vlastní text neprojde, zpráva o její věci odejde', function () {
    Rules::messagesDefault($this->company);
    $both = $this->scene->otherCustomer('608555444');
    expect(Jobs::run($this->company, new AddJobContact($this->scene->jobId, $both->customerId))->ok())->toBeTrue();
    BlindFake::knows($both->customerId, 'person_id člověka ze zakázky');
    Outbound::silent($this->company, $this->scene->customerId);

    [$result] = ($this->ask)([($this->write)(['person_id' => $both->customerId])]);
    $own = app(CustomerOutbox::class)->send(Actor::assistant($this->company->id), (string) ($this->in)(fn () => RoomCustomer::roomIdOfPerson($both->customerId)), (new CheckedReply('Váš termín platí.'))->initiated(), InitiatedBy::Assistant, null, 'test:own');

    expect($result)->toBe([TradesmanWriting::SILENT_CONTACT.($this->owner)(), true])->and($own->ok())->toBeTrue();
});

it('zpráva jí není odpověď zákazníkovi: mlčet kvůli ní nejde, slib se počítá každému zvlášť a historie řekne, komu šla', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)();
    $since = CarbonImmutable::parse('2000-01-01');
    $sent = fn (): bool => ($this->in)(fn () => app(CustomerOutbox::class)->sentSince($this->room, $since));
    $awaits = fn (?string $input): bool => ($this->in)(fn () => app(RoomResponses::class)->awaitsAnswerAfter($this->room, HandoffTemplate::NAME, $input));
    $hers = ($this->input)($this->contact);
    expect($awaits($hers))->toBeTrue()->and($awaits(null))->toBeFalse();

    ($this->ask)([($this->write)()]);
    Outbound::dispatch('2026-11-09 10:10');
    expect($sent())->toBeFalse()->and($awaits($hers))->toBeFalse();

    $his = (string) Rooms::sms($this->company, RELAY_CUSTOMER, 'Kolik mám zaplatit?')->messageId;
    expect(($this->in)(fn () => app(RoomResponses::class)->respondedTo($this->room, $his)))->toBeFalse();
    $model = FakeModel::swap([Reply::withText('Tohle nevím.'), ReplyTurns::forcedFails()]);
    Turns::run($this->company, $this->room);
    $history = Turns::roomHistoryOf($model->prompts()[0]);

    expect(array_column($history, 'to', 'body')[RELAY_TEXT] ?? null)->toBe(['name' => 'Jana Nováková', 'person_id' => $this->contact])
        ->and($sent())->toBeTrue();
});

it('odpověď přímo na kartě s otázkou: řemeslník se dozví, kdo ji nedostal a co dál', function (array $messages, bool $silent, string $why) {
    // Otázku z dávky s kontaktní osobou dnes Bára nepoloží (tah převezme pojistka), karta je proto z přípravy testu.
    $turn = Proposals::load($this->company, ($this->handoff)($messages))->turn_id;
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => CardAnswers::QUESTION, 'options' => [CardAnswers::OPTION]], $this->room, turnId: $turn)));
    $silent ? Outbound::silent($this->company, $this->scene->customerId) : null;

    CardAnswers::answer($this->scene, $card, ['text' => 'Ve čtvrtek v osm.']);

    FollowUpTurns::assertNoJob();
    expect(CardAnswers::notices($this->company))->toBe(["Tvoji odpověď „Ve čtvrtek v osm.“ se mi nepodařilo předat. {$why}"]);
})->with([
    'psala ona' => [[RELAY_CONTACT => 'Kdy přijedete?'], false, 'Jana Nováková se to ode mě nedozví: když za zákazníka píše někdo jiný, sama od sebe mu tvoji odpověď nepošlu. Řekni mi v rozhovoru, ať mu to napíšu, nebo zavolej.'],
    'psali oba' => [[RELAY_CUSTOMER => 'Kolik mám zaplatit?', RELAY_CONTACT => 'Kdy přijedete?'], false, 'Zákazník ani Jana Nováková se to ode mě nedozví: psali mi k tomu každý zvlášť a nevím, komu z nich odpověď patří. Řekni mi v rozhovoru, co mám komu napsat, nebo zavolej.'],
    'mluvím jen já' => [[RELAY_CONTACT => 'Kdy přijedete?'], true, 'Jana Nováková se to ode mě nedozví: máš nastavené, že s tímhle zákazníkem mluvíš jen ty, a platí to i pro lidi, kteří píšou za něj. Napiš nebo zavolej, ať to ví.'],
]);

it('podklady kontroly zprávy pro ni jsou jen její: ani zpráva zákazníka, ani co dostal on', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)([RELAY_CUSTOMER => 'Kolik mám zaplatit?', RELAY_CONTACT => 'Kdy přijedete?']);
    Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:08');

    ($this->ask)([($this->write)()]);
    [$checked] = ($this->checked)();

    expect(array_column($checked['customer_said'], 'body'))->toBe(['Kdy přijedete?'])
        ->and($checked['assistant_said'])->toHaveCount(1)
        ->and($checked['assistant_said'][0]['body'])->toEndWith(ReplyTurns::HANDOFF_TEXT);
});

it('pokyn z místnosti zákazníka je i pro jeho kontaktní osobu; dřívější slova tam a slova u jiného zákazníka ne', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)();
    People::create($this->company, 'Karel Dvořák', '+420777555111');
    ($this->ask)([], 'Řekni mu, že to bude 5 000.', (string) Rooms::sms($this->company, '+420777555111', 'Kolik to bude?')->roomId);
    ($this->ask)([], 'Doplatek je 2 000.', $this->room);
    ($this->ask)([($this->write)()], room: $this->room);
    $said = array_values(array_filter(($this->checked)()[0]['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_SAID));

    expect(array_map(fn (array $fact): array => [$fact['content']['said'], $fact['content'][TradesmanSaid::CUSTOMER]['is_recipient']], $said))
        ->toBe([['Řekni mu, že to bude 5 000.', false], ['Doplatek je 2 000.', false], [RELAY_SAID, true]]);
});

it('čekající zpráva zastaví další jen témuž příjemci', function (string $first, string $second) {
    Rules::messagesDefault($this->company);
    ($this->handoff)([RELAY_CUSTOMER => 'Kolik mám zaplatit?', RELAY_CONTACT => 'Kdy přijedete?']);
    // Oba už představení dostali.
    Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:08');
    $people = ['ona' => $this->contact, 'zákazník' => $this->scene->customerId];
    ($this->ask)([($this->write)(['person_id' => $people[$first], TradesmanWriting::SHOW_FIRST => true])]);
    expect(($this->approvals)())->toHaveCount(1)->and(WriteCustomerScene::sent($this->scene))->toBe([]);

    $same = ($this->ask)([($this->write)(['person_id' => $people[$first], 'text' => RELAY_OTHER])]);
    $other = ($this->ask)([($this->write)(['person_id' => $people[$second], 'text' => RELAY_OTHER])]);
    $sent = WriteCustomerScene::sent($this->scene);

    expect($same[0][0])->toContain(RELAY_TEXT)->and($same[0][1])->toBeTrue()
        ->and($other[0][1])->toBeFalse()
        ->and($sent)->toHaveCount(1)
        ->and(($this->recipient)($sent[0]))->toBe($people[$second]);
})->with(['čeká zpráva jí' => ['ona', 'zákazník'], 'čeká zpráva zákazníkovi' => ['zákazník', 'ona']]);

it('nedoručená zpráva jde jinudy jen tomu, komu šla', function (string $for, string $to, bool $goes) {
    Rules::messagesDefault($this->company);
    ($this->handoff)([RELAY_CUSTOMER => 'Kolik mám zaplatit?', RELAY_CONTACT => 'Kdy přijedete?']);
    $people = ['ona' => $this->contact, 'zákazník' => $this->scene->customerId];
    foreach ($people as $name => $person) {
        People::run($this->company, new AddPersonIdentifier($person, 'email', $name === 'ona' ? 'jana@example.cz' : 'novak@example.cz'));
    }
    $failed = ($this->undelivered)($for === 'ona' ? ($this->input)($this->contact) : null);
    // U zprávy, která jde znovu, kontrola odpovídá jen na otázku po pokynu (#2064).
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode([InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX => 'Řekl to.', InstructedMessageChannel::INSTRUCTED => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));

    [$result] = ($this->ask)([($this->write)(['person_id' => $people[$to], 'resend' => $failed, 'channel' => 'email'])]);
    $emails = array_values(array_filter(Outbound::outgoing($this->company, $this->room), fn (RoomMessage $message) => $message->channel === 'email'));

    expect($result[1])->toBe(! $goes)
        ->and(array_map($this->recipient, $emails))->toBe($goes ? [$people[$to]] : []);
    if (! $goes) {
        $addressee = ($this->person)($people[$for]);
        expect($result[0])->toBe(sprintf(UndeliveredResend::OTHER_RECIPIENT, "{$addressee->shownName()}, person_id: {$addressee->id}"));
    }
})->with([
    'její jí' => ['ona', 'ona', true],
    'jeho jemu' => ['zákazník', 'zákazník', true],
    'jeho jí' => ['zákazník', 'ona', false],
    'její jemu' => ['ona', 'zákazník', false],
]);

it('když je mezitím kontaktem i jiného zákazníka, zpráva jde do její vlastní místnosti', function () {
    Rules::messagesDefault($this->company);
    ($this->handoff)();
    $other = $this->scene->otherCustomer('608555444');
    expect(Jobs::run($this->company, new AddJobContact($other->jobId, $this->contact))->ok())->toBeTrue();

    ($this->ask)([($this->write)(), ($this->write)(id: 'call_again')]);
    [$message] = WriteCustomerScene::sent($this->scene);

    expect($message->room_id)->toBe(($this->in)(fn () => RoomCustomer::roomIdOfPerson($this->contact)))->not->toBe($this->room)
        ->and($message->reply_to_id)->toBeNull();
});
