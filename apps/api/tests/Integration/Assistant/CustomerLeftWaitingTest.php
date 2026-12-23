<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Foundation\Testing\Wormhole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Users\NamedMembers;

/*
 * Šablona „ozve se vám sám“ po kartě s odpovědí, kterou řemeslník nedal (#1072). O-07 v #746: „Šablona
 * (Recommended)“ („Pan Hájek se vám ozve sám.“, bez modelu). Zakladatel 14. 11. 2026 v #216: „Ano, kromě
 * stažení Bárou (Recommended)“ (i po „neprovedeno“ a stažení řemeslníkem) a „Počkat na ráno (Recommended)“.
 * Přes šev: tah zákazníka s fake modelem založí kartu, řemeslník rozhodne, konzumenti událostí doběhnou.
 * „Teď“ je úterý 3. 11. 2026 10:00, okno firmy je otevřené.
 */

uses(CleanDatabase::class);

const WILL_REPLY = 'Řemeslník se vám ozve sám.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->room = (string) Rooms::sms($this->company, '+420777123456', 'Kolik stojí vinyl na 12 m²?')->roomId;
    $this->item = PriceList::confirmedItem($this->company);
    // Konzumenti začínají od nasazení: kurzor se založí dřív, než vznikne karta.
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Tah zákazníka skončí kartou s cenou; vrátí ID karty. */
function waitingCard(mixed $test): string
{
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $test->item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Turns::drainEvents();

    return CompanyContext::run($test->company->id, fn () => (string) DB::table('proposals')->where('type', 'approval')->value('id'));
}

function waitingInput(mixed $test): string
{
    return CompanyContext::run($test->company->id, fn () => (string) DB::table('room_messages')->where('room_id', $test->room)->where('direction', 'inbound')->value('id'));
}

/**
 * Karta s odpovědí `$reply` z hotového tahu zákazníka (bez šablony k ní); vrátí ID karty.
 *
 * @param  array<string, mixed>  $reply
 */
function waitingCustomerCard(mixed $test, array $reply, AssistantMode $mode = AssistantMode::Customer): string
{
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => $reply, 'reply_to_input_id' => waitingInput($test)]];

    return Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['command' => $command], $test->room, turnId: Turns::finished($test->company, $mode, $test->room))));
}

function waitingDecide(mixed $test, string $card, string $decision): void
{
    Proposals::answer($test->company, Proposals::tradesman($test->company), $card, ['decision' => $decision]);
    Turns::drainEvents();
}

/** @return list<object> šablony „ozve se vám sám“ ve firmě */
function willReplies(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('template', PrincipalWillReplyTemplate::NAME)
        ->get(['room_id', 'body', 'initiated_by', 'held_until', 'idempotency_key', 'status'])->all());
}

/** Konzument dostane poslední `proposal.settled` firmy ještě jednou, jako po pádu. */
function settledAgain(Company $company): void
{
    CompanyContext::run($company->id, function () {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->orderByDesc('seq')->first();
        app(CustomerLeftWaiting::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
}

it('zamítnutá karta: zákazník dostane jednou šablonu jako zahajovanou zprávu, i když se událost zpracuje znovu', function () {
    $card = waitingCard($this);

    waitingDecide($this, $card, 'decline');
    settledAgain($this->company);
    $sent = willReplies($this->company);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($this->room)
        ->and($sent[0]->body)->toBe(WILL_REPLY)
        ->and($sent[0]->initiated_by)->toBe('assistant')
        ->and($sent[0]->held_until)->toBeNull()
        ->and($sent[0]->idempotency_key)->toBe(CustomerLeftWaiting::key($card))
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, WILL_REPLY])
        // Šablona k odpovědi leží pod klíčem karty, podle něj se pozná i šablona předání (#1071).
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('idempotency_key', TurnKey::pending(Proposals::load($this->company, $card)->idempotency_key))->value('template')))->toBe('reply_pending')
        ->and(CardAnswers::notices($this->company))->toBe([]);
});

it('mluví jménem zastupovaného člena (#1061), bez zástupného slova', function (string $name, string $gender, array $forms, string $text) {
    NamedMembers::add($this->company, $name, $gender, $forms);
    $card = waitingCard($this);

    waitingDecide($this, $card, 'decline');

    expect(array_column(willReplies($this->company), 'body'))->toBe([$text]);
})->with([
    'pan Hájek' => ['Petr Hájek', 'male', NamedMembers::HAJEK, 'Pan Hájek se vám ozve sám.'],
    'paní Hájková' => ['Jana Hájková', 'female', NamedMembers::HAJKOVA, 'Paní Hájková se vám ozve sama.'],
]);

it('neprovedená karta (cena se mezitím změnila): šablona přijde i po „neprovedeno“', function () {
    $card = waitingCard($this);
    expect(PriceList::changePrice($this->company, $this->item, 90000)->ok())->toBeTrue();

    waitingDecide($this, $card, 'approve');

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, WILL_REPLY]);
});

it('kartu stáhl řemeslník (potvrdil nabídnuté zrušení): šablona přijde', function () {
    $card = waitingCard($this);
    (new Wormhole(25))->hours();
    Proposals::followUp();
    $cancelled = app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->company->id, Proposals::tradesman($this->company)), $card, (string) Str::uuid7());
    Turns::drainEvents();

    expect($cancelled->ok())->toBeTrue()
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(array_column(willReplies($this->company), 'body'))->toBe([WILL_REPLY]);
});

it('kartu stáhl výmaz zákazníka (#296): šablona nepřijde a řemeslník nedostane výzvu, ať vymazanému napíše', function () {
    $card = waitingCard($this);
    $person = (string) Rooms::room($this->company, $this->room)->person_id;

    $erased = CompanyActions::run($this->company, new ErasePerson($person), actor: Actor::tradesman($this->company->id, Proposals::tradesman($this->company)));
    Turns::drainEvents();

    expect($erased->ok())->toBeTrue($erased->reason ?? '')
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(willReplies($this->company))->toBe([])
        ->and(CardAnswers::notices($this->company))->toBe([]);
});

it('kartu stáhla Bára: šablona nepřijde, zákazník už má šablonu předání', function () {
    $card = waitingCard($this);

    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->company->id), $card, (string) Str::uuid7())->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(willReplies($this->company))->toBe([]);
});

it('schválená karta, která odešla: šablona nepřijde', function () {
    $card = waitingCard($this);

    waitingDecide($this, $card, 'approve');

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(willReplies($this->company))->toBe([]);
});

it('zamítnutí v noci: šablona počká ve frontě na ráno', function () {
    $card = waitingCard($this);
    $night = Outbound::at('2026-11-03 23:00');

    waitingDecide($this, $card, 'decline');
    [$sent] = willReplies($this->company);

    expect($sent->status)->toBe('queued')
        ->and($sent->held_until)->not->toBeNull()
        ->and(new DateTimeImmutable($sent->held_until) > $night)->toBeTrue();
});

it('mluvím jen já: zákazník ke kartě dostal šablonu předání, po zamítnutí nic dalšího a řemeslník nedostane hlášení o neodeslání', function (string $decision, bool $priceChanged, SettlementOutcome $outcome) {
    $card = waitingCustomerCard($this, ['text' => 'Pokládka vinylu vyjde orientačně 4–5 tisíc.', 'claims' => [['kind' => 'price', 'price_item_id' => $this->item, 'quantity' => 12]]]);
    Outbound::silent($this->company, (string) Outbound::roomPerson($this->company, $this->room));
    $key = TurnKey::pending(Proposals::load($this->company, $card)->idempotency_key);
    expect(Outbound::send($this->company, $this->room, new HandoffTemplate, InitiatedBy::Reply, waitingInput($this), $key)->ok())->toBeTrue();
    if ($priceChanged) {
        expect(PriceList::changePrice($this->company, $this->item, 90000)->ok())->toBeTrue();
    }

    waitingDecide($this, $card, $decision);
    settledAgain($this->company);

    expect(Proposals::load($this->company, $card)->outcome)->toBe($outcome)
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CardAnswers::notices($this->company))->toBe([]);
})->with([
    'zamítnutí' => ['decline', false, SettlementOutcome::Declined],
    'neprovedeno' => ['approve', true, SettlementOutcome::Failed],
]);

it('šablona předání v tahu karty se stáhla, nedošla nebo ji řemeslník vrátil: nepočítá se, hranice šablonu nepustí a řemeslník se to dozví', function (OutboundStatus $status) {
    $card = waitingCustomerCard($this, ['text' => 'Vinyl stojí 400 Kč za metr.']);
    Outbound::silent($this->company, (string) Outbound::roomPerson($this->company, $this->room));
    $handoff = Outbound::send($this->company, $this->room, new HandoffTemplate, InitiatedBy::Reply, waitingInput($this), TurnKey::pending(Proposals::load($this->company, $card)->idempotency_key));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $handoff->data['message_id'])->update(['status' => $status->value]);

    waitingDecide($this, $card, 'decline');

    expect(willReplies($this->company))->toBe([])
        ->and(CardAnswers::notices($this->company))->toBe(['Zákazník se ode mě nedozví, že se ozveš ty: zprávu teď poslat nešlo. Napiš nebo zavolej, ať to ví.']);
})->with(OutboundStatus::dropped());

it('šablona předání z jiného tahu téže místnosti šablonu „ozve se“ nepotlačí', function () {
    $card = waitingCustomerCard($this, ['text' => 'Vinyl stojí 400 Kč za metr.']);
    // Včerejší tah k jiné věci skončil předáním; s kartou nemá nic společného.
    expect(Outbound::send($this->company, $this->room, new HandoffTemplate, InitiatedBy::Reply, waitingInput($this), TurnKey::final((string) Str::uuid7()))->ok())->toBeTrue();

    waitingDecide($this, $card, 'decline');

    expect(array_column(willReplies($this->company), 'body'))->toBe([WILL_REPLY])
        ->and(CardAnswers::notices($this->company))->toBe([]);
});

it('řemeslník přepnul na „mluvím jen já“ až po šabloně k odpovědi: rozhoduje, co odešlo, hranice šablonu nepustí a řemeslník se to dozví', function () {
    $card = waitingCard($this);
    Outbound::silent($this->company, (string) Outbound::roomPerson($this->company, $this->room));

    waitingDecide($this, $card, 'decline');

    expect(willReplies($this->company))->toBe([])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe([ReplyTurns::PENDING_TEXT])
        ->and(CardAnswers::notices($this->company))->toBe(['Zákazník se ode mě nedozví, že se ozveš ty: zprávu teď poslat nešlo. Napiš nebo zavolej, ať to ví.']);
});

it('odchozí zprávy šablonu odmítnou (Bára nesmí zahajovat): řemeslník dostane jednu zprávu, i když se událost zpracuje znovu', function () {
    $card = waitingCard($this);
    Outbound::window($this->company, []);

    waitingDecide($this, $card, 'decline');
    settledAgain($this->company);
    $notices = CardAnswers::notices($this->company);

    expect(willReplies($this->company))->toBe([])
        ->and($notices)->toBe(['Zákazník se ode mě nedozví, že se ozveš ty: zprávu teď poslat nešlo. Napiš nebo zavolej, ať to ví.']);
});

it('šablonu pošle jen karta s odpovědí na zprávu zákazníka z tahu zákazníka', function (Closure $raise, int $expected) {
    $card = $raise($this);

    waitingDecide($this, $card, 'decline');

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(willReplies($this->company))->toHaveCount($expected);
})->with([
    'tah zákazníka' => [fn (mixed $test) => waitingCustomerCard($test, ['text' => 'Vinyl stojí 400 Kč za metr.']), 1],
    'tah řemeslníka' => [fn (mixed $test) => waitingCustomerCard($test, ['text' => 'Vinyl stojí 400 Kč za metr.'], AssistantMode::Tradesman), 0],
    'bez tahu' => [fn (mixed $test) => Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Vinyl stojí 400 Kč za metr.'], 'reply_to_input_id' => waitingInput($test)]]], $test->room))), 0],
    'tah zákazníka, příkaz bez odpovědi zákazníkovi' => [fn (mixed $test) => Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['command' => ['type' => 'test_command', 'input' => []]], $test->room, turnId: Turns::finished($test->company, AssistantMode::Customer, $test->room)))), 0],
    'tah zákazníka, odpověď bez zprávy zákazníka' => [fn (mixed $test) => Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Vinyl stojí 400 Kč za metr.'], 'reply_to_input_id' => null]]], $test->room, turnId: Turns::finished($test->company, AssistantMode::Customer, $test->room)))), 0],
]);
