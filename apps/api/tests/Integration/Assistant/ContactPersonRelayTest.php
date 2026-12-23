<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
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
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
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
 * | podklady kontroly zprávy pro ni | jen její zprávy a co dostala ona |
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

it('řemeslník píše z místnosti zákazníka: s room_id jde zpráva zákazníkovi nebo nikomu, jí jen s person_id', function (array $input, bool $sent) {
    Rules::messagesDefault($this->company);
    $handoff = ($this->handoff)();

    $results = ($this->ask)([($this->close)($handoff), ($this->write)([...$input, ...(array_key_exists('room_id', $input) ? ['room_id' => $this->room] : [])])], room: $this->room);

    expect($results[0][0])->toContain('room_id vynech')
        ->and(array_map(fn (RoomMessage $message) => $message->reply_to_id, WriteCustomerScene::sent($this->scene)))->toBe($sent ? [($this->input)($this->contact)] : [])
        ->and($results[1][1])->toBe(! $sent);
})->with([
    'person_id' => [[], true],
    'person_id i room_id' => [['room_id' => true], false],
    // Zákazník sám představení ještě nedostal, takže první volání vrátí větu o něm.
    'jen room_id' => [['room_id' => true, 'person_id' => null], false],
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

    expect(array_last($results))->toBe([TradesmanWriting::SILENT_CONTACT, true])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(($this->approvals)())->toBe([]);
    if ($wrote) {
        expect($results[0][0])->toContain(CustomerFollowUp::SILENT_CONTACT)->not->toContain('write_customer');
    }
    FollowUpTurns::assertNoJob();
})->with(['psala' => true, 'ještě nepsala' => false]);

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
