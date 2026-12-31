<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Gate\RepliesOnCard\ReplyShownFirstQuestion;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\CustomerReplies\CustomerRepliesKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Dohoda o Bářiných odpovědích zákazníkům (#1446). Zakladatel 23. 12. 2026 k otázce, co má platit, když řemeslník u odpovědí
 * řekne „napřed mi to ukaž“: „Nová dohoda: odpovědi napřed na kartu (Doporučeno)“. Šev: tah zákazníka a řemeslníka s fake
 * modelem, dispečer odchozích zpráv.
 *
 * | situace | výsledek |
 * |---|---|
 * | nová firma s výchozími dohodami / firma bez dohody | odpověď odejde sama, bez karty |
 * | „odpovědi mi napřed ukaž“ | karta s odpovědí, zákazník „ověřím to a ozvu se“ |
 * | jeho „jo, pošli to“ | zákazník dostane text z karty, dohoda ho podruhé nedrží |
 * | firma a zákazník mají dohodu jinak | platí ta pro zákazníka |
 * | dohoda uzavřená, když odpověď čeká ve frontě | neodejde, z odpovědi je karta; schválení ji pošle |
 * | dohoda jen pro kontaktní osobu, odpověď patří jí | na kartu, v bráně i ve frontě; odpověď zákazníkovi odejde |
 * | „napiš jí, že…“, dohoda před i po zařazení | zpráva na jeho pokyn odejde, bez karty |
 * | zákazník vybere volný čas | termín se domluví jako dřív, na kartě je jen text odpovědi |
 * | samotné předání | karta nevznikne |
 * | ve frontě šablona, nebo odpověď, kterou řemeslník už potvrdil („Poslat i tak“) | odejde |
 */

uses(CleanDatabase::class);

const SHOWN_REPLY = 'Pošlete mi prosím fotku baterie.';

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::bindOutbound();
    Queue::fake();
    GrantedAreas::install(false);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
    // Konzumenti začínají od nasazení: kurzor se založí dřív, než vznikne karta.
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

function repliesShownFirst(mixed $test, bool $showFirst, ?string $person = null): string
{
    return Rules::id(Rules::agree($test->company, CustomerRepliesKind::NAME, $person === null ? 'company' : 'person', $person, Rules::COMPOSED, ['show_first' => $showFirst]));
}

/** Tah zákazníka, ve kterém Bára odpoví {@see SHOWN_REPLY}. */
function shownReplyTurn(mixed $test): void
{
    FakeModel::swap([ReplyTurns::call(SHOWN_REPLY), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
}

/** @return list<object> karty schválení firmy od nejstarší */
function shownCards(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @return list<array{0: string, 1: string|null}> odchozí zprávy místnosti: text a důvod stažení */
function shownOutbound(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('room_messages')->where('room_id', $test->room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['body', 'status_reason'])->map(fn (object $message) => [$message->body, $message->status_reason])->all());
}

it('výchozí dohoda nové firmy i firma bez dohody: odpověď odejde sama, bez karty', function (bool $defaults) {
    foreach ($defaults ? app(DefaultAgreements::class)->forNewCompany() : [] as $agreement) {
        Rules::id(CompanyActions::run($this->company, $agreement, actor: $this->scene->tradesman()));
    }

    shownReplyTurn($this);
    Outbound::dispatch('2026-11-09 10:02');

    expect(Rules::inEffect($this->company, CustomerRepliesKind::NAME)?->params)->toBe($defaults ? ['show_first' => false] : null)
        ->and(Turns::steps($this->company))->toContain('gate_decision:execute')
        ->and(shownCards($this))->toBe([])
        ->and(shownOutbound($this))->toHaveCount(1)
        ->and(shownOutbound($this)[0][0])->toEndWith(SHOWN_REPLY)
        ->and(shownOutbound($this)[0][1])->toBeNull();
})->with(['výchozí dohody' => [true], 'bez dohody' => [false]]);

it('„odpovědi mi napřed ukaž“: odpověď je na kartě a zákazník ví, že se Bára ozve', function () {
    repliesShownFirst($this, true);

    shownReplyTurn($this);
    $cards = shownCards($this);
    $payload = json_decode($cards[0]->payload, true);

    expect(Turns::steps($this->company))->toContain('gate_decision:propose')
        ->and($cards)->toHaveCount(1)
        ->and($payload['text'])->toBe('Zákazníkovi bych odpověděla takhle. Můžu to poslat?')
        ->and($payload['command']['type'])->toBe('customer_reply')
        ->and($payload['command']['input']['reply']['text'])->toBe(SHOWN_REPLY)
        ->and(shownOutbound($this))->toBe([[ReplyTurns::PENDING_TEXT, null]])
        ->and(Turns::handoffs($this->company))->toBe([]);
});

it('kartu schválí věta řemeslníka: zákazník dostane text z karty a dohoda ho ve frontě podruhé nezastaví', function () {
    repliesShownFirst($this, true);
    shownReplyTurn($this);
    Turns::drainEvents();
    $card = shownCards($this)[0]->id;

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, pošli mu to.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Jo, pošli mu to', 'answer' => SendAt::now($this->company, $card)], id: 'call_answer'));
    Outbound::dispatch('2026-11-09 10:05');

    expect($results)->toBe([[sprintf(AnswerCardTool::SETTLED, AnswerCardTool::answerLabel(['decision' => 'approve', 'send_at' => 'now']), 'customer_reply'), false]])
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column(shownOutbound($this), 1))->toBe([null, null])
        ->and(shownOutbound($this)[1][0])->toEndWith(SHOWN_REPLY)
        ->and(shownCards($this))->toHaveCount(1);
});

it('dohoda pro zákazníka má přednost před dohodou firmy', function (bool $company, bool $person, int $cards) {
    repliesShownFirst($this, $company);
    repliesShownFirst($this, $person, $this->scene->customerId);

    shownReplyTurn($this);
    Outbound::dispatch('2026-11-09 10:02');

    expect(shownCards($this))->toHaveCount($cards)
        ->and(array_column(shownOutbound($this), 1))->toBe([null]);
})->with([
    'firma napřed ukázat, tomuhle odpovídej' => [true, false, 0],
    'firma odpovídej, u tohohle napřed ukázat' => [false, true, 1],
]);

it('dohoda uzavřená, když odpověď čeká ve frontě: neodejde, je na kartě a schválená odejde', function () {
    shownReplyTurn($this);
    repliesShownFirst($this, true);
    $note = CompanyContext::run($this->company->id, fn () => app(AgreeRuleCommand::class)->outcomeNote(new Result(Outcome::Ok, null, [])));

    Outbound::dispatch('2026-11-09 10:02');
    Turns::drainEvents();
    // Totéž ještě jednou, jako po pádu konzumenta: druhá karta ani šablona nevznikne.
    CompanyContext::run($this->company->id, fn () => app(ReplyShownFirstQuestion::class)->ask(RoomMessage::query()->where('body', SHOWN_REPLY)->firstOrFail(), 1, ClaimMessage::REPLY_SHOWN_FIRST, null));
    $cards = shownCards($this);
    $held = shownOutbound($this);
    Proposals::answer($this->company, $this->scene->workerId, $cards[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();
    Outbound::dispatch('2026-11-09 10:05');

    expect($note)->toContain(SHOWN_REPLY)->toContain((string) StopFacts::why(ClaimMessage::REPLY_SHOWN_FIRST))
        ->and($held)->toBe([[SHOWN_REPLY, ClaimMessage::REPLY_SHOWN_FIRST], [ReplyTurns::PENDING_TEXT, null]])
        ->and($cards)->toHaveCount(1)
        ->and(json_decode($cards[0]->payload, true)['command']['input']['reply'])->toEqual(['text' => SHOWN_REPLY, 'draft' => SHOWN_REPLY, 'claims' => []])
        ->and(array_column(shownOutbound($this), 1))->toBe([ClaimMessage::REPLY_SHOWN_FIRST, null, null])
        ->and(shownOutbound($this)[2][0])->toEndWith(SHOWN_REPLY);
});

it('odpověď ve frontě, ke které už nejde dohledat, z čeho vznikla: karta není a Bára zákazníkovi neslíbí, že se ozve', function () {
    shownReplyTurn($this);
    DB::connection(Connections::RETENTION)->table('model_calls')->delete();
    repliesShownFirst($this, true);

    Outbound::dispatch('2026-11-09 10:02');
    Turns::drainEvents();

    expect(shownOutbound($this))->toBe([[SHOWN_REPLY, ClaimMessage::REPLY_SHOWN_FIRST]])
        ->and(shownCards($this))->toBe([]);
});

it('šablonu ve frontě dohoda nezastaví', function () {
    $item = PriceList::confirmedItem($this->company);
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    repliesShownFirst($this, true);

    Outbound::dispatch('2026-11-09 10:02');

    expect(CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('room_id', $this->room)->where('direction', 'outbound')->get(['template', 'status_reason'])->map(fn (object $m) => (array) $m)->all()))
        ->toBe([['template' => ReplyPendingTemplate::NAME, 'status_reason' => null]]);
});

it('odpověď, kterou řemeslník už potvrdil („Poslat i tak“), dohoda nezastaví', function () {
    shownReplyTurn($this);
    DB::connection(Connections::OWNER)->table('room_messages')->where('company_id', $this->company->id)->where('body', SHOWN_REPLY)->update(['confirmed_at' => now()]);
    repliesShownFirst($this, true);

    Outbound::dispatch('2026-11-09 10:02');

    expect(array_column(shownOutbound($this), 1))->toBe([null])
        ->and(shownCards($this))->toBe([]);
});

it('konec dohody „napřed ukaž“ řekne, že odpovědi zase odcházejí rovnou', function () {
    $rule = repliesShownFirst($this, true);

    $after = CompanyContext::run($this->company->id, function () use ($rule) {
        $entry = array_find(app(RuleBook::class)->entries(), fn ($entry) => $entry->rule->versionId === $rule);

        return app(RuleBook::class)->after($entry->rule);
    });

    expect($after)->toBe(['sentences' => ['Zákazníkům odpovídej rovnou, jen co potřebuje můj souhlas, mi napřed ukaž.'], 'asks' => false, 'members' => false]);
});

it('„odpovídej rovnou“ nic nemění jen tam, kde „napřed ukaž“ neplatí', function (array $agreements, bool $changes) {
    $reason = app(CustomerRepliesKind::class)->unchanged(['show_first' => false], 30, $agreements);

    expect($reason === null)->toBe($changes);
})->with([
    'žádná dohoda' => [[], false],
    'firma napřed ukázat' => [[['params' => ['show_first' => true], 'specificity' => 0]], true],
    'firma odpovídej' => [[['params' => ['show_first' => false], 'specificity' => 0]], false],
    'napřed ukázat jen na konkrétnějším rozsahu' => [[['params' => ['show_first' => true], 'specificity' => 40]], false],
]);

it('zpráva na pokyn řemeslníka odejde bez karty, ať dohoda vznikla před ní, nebo až když čeká ve frontě', function (bool $before) {
    Rules::messagesDefault($this->company);
    $jana = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    if ($before) {
        repliesShownFirst($this, true);
    }
    $write = WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => 'Dobrý den, pošlete nám prosím fotky koupelny.']);
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [$write, ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí.')]);
    if (! $before) {
        repliesShownFirst($this, true);
    }
    [$queued] = WriteCustomerScene::sent($this->scene);

    Outbound::dispatch('2026-11-09 10:20');

    expect($queued)->room_id->toBe($jana['room'])->held_as_assistant->toBeTrue()
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Sent)->status_reason->toBeNull()
        ->and(shownCards($this))->toBe([]);
})->with(['dohoda předtím' => [true], 'dohoda, když čeká ve frontě' => [false]]);

/** Kontaktní osoba zakázky scény, se kterou jediná dohoda „odpovědi napřed ukaž“ je; vrátí její ID. */
function shownContact(mixed $test): string
{
    $contact = People::create($test->company, 'Jana Nováková', '+420602111222', roles: []);
    expect(Jobs::run($test->company, new AddJobContact($test->scene->jobId, $contact))->ok())->toBeTrue();
    repliesShownFirst($test, true, $contact);

    return $contact;
}

it('dohoda jen pro kontaktní osobu v bráně: odpověď na její zprávu jde na kartu, odpověď zákazníkovi ne', function (string $phone, string $decision) {
    shownContact($this);
    expect(Rooms::sms($this->company, $phone, 'Kdy přijedete?')->roomId)->toBe($this->room);
    // Tah s její zprávou dnes model nevolá (`ContactPersonSkip`, #137), brána proto rozhoduje o volání přímo.
    FakeModel::swap([ReplyTurns::call('Podívám se na to.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);

    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->turn());

    expect(app(ToolGate::class)->decide(ReplyTurns::call(SHOWN_REPLY)->toolCalls()[0], $turn)->decision)->toBe($decision);
})->with(['píše ona' => ['+420602111222', 'propose'], 'píše zákazník' => ['+420777123456', 'execute']]);

it('dohoda jen pro kontaktní osobu ve frontě: zastaví odpověď na její zprávu, odpověď zákazníkovi ne', function (bool $hers, ?string $reason) {
    shownReplyTurn($this);
    $contact = shownContact($this);
    if ($hers) {
        DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $this->room)->where('direction', 'inbound')->update(['author_person_id' => $contact]);
    }

    Outbound::dispatch('2026-11-09 10:02');

    expect(shownOutbound($this)[0][0])->toEndWith(SHOWN_REPLY)
        ->and(shownOutbound($this)[0][1])->toBe($reason);
})->with(['odpověď jí' => [true, ClaimMessage::REPLY_SHOWN_FIRST], 'odpověď zákazníkovi' => [false, null]]);

it('termín z volných časů dohoda nemění: domluví se hned, řemeslník dostane oznámení a na kartě je jen text odpovědi', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: HoldAppointment::class);
    repliesShownFirst($this, true);
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId)), ReplyTurns::call(SHOWN_REPLY), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->room);

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(array_column(HoldTurns::otherProposals($this->scene), 0))->toEqualCanonicalizing(['notice', 'approval'])
        ->and(HoldTurns::questions($this->scene))->not->toContain('appointment_request')
        ->and(json_decode(shownCards($this)[0]->payload, true)['command']['input']['reply']['text'])->toBe(SHOWN_REPLY)
        ->and(shownOutbound($this))->toBe([[ReplyTurns::PENDING_TEXT, null]]);
});

it('samotné předání řemeslníkovi dohoda nemění: karta s odpovědí nevznikne', function () {
    repliesShownFirst($this, true);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]])]);

    Turns::run($this->company, $this->room);

    expect(shownCards($this))->toBe([])
        ->and(Turns::handoffs($this->company))->toHaveCount(1)
        ->and(shownOutbound($this))->toBe([[ReplyTurns::HANDOFF_TEXT, null]]);
});
