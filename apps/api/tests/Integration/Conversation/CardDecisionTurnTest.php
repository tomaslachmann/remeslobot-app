<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed\UnconfirmedContent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Po rozhodnutí o kartě Bára sama pokračuje (#761, zakladatel 8. 11. 2026: „Ano, pokračovat
 * (Recommended)“): řemeslník ťukne a ona se dozví, jak to dopadlo. Vstupem je výsledek karty od systému, ne věta
 * zapsaná za něj (zakladatel 6. 12. 2026: „Stav na kartě, žádná bublina (Doporučeno)“, #1828, ADR 0049 zásada 5).
 *
 * Testy zakládají kartu přímo nad skutečným řádkem tahu, ať jde měnit, čím karta je; cestu přes skutečný
 * nástroj má poslední test (#631). Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    cardDrain();
});

const CARD_TEXT = 'Přesunout Nováka na středu 9:00?';

function cardDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Tah, ve kterém Bára mluvila s řemeslníkem scény. */
function cardTurn(Appointments $scene): string
{
    return Turns::finished($scene->company, AssistantMode::Tradesman, $scene->workerId, 'conversation');
}

/** Skutečný doběhlý tah nad jeho pokynem: další tah pak vezme jen to, co přišlo po něm. */
function spokenTurn(Appointments $scene): string
{
    TradesmanTurns::ask($scene, 'Přesuň Nováka na středu a napiš mu to.', [Reply::withText('Nejdřív přesun.')]);
    cardDrain();

    return collect(Turns::all($scene->company))->last()->id;
}

/**
 * Karta z tahu `$turnId`; vrátí ID návrhu.
 *
 * @param  array<string, mixed>  $payload
 */
function raiseCard(Company $company, string $turnId, string $subjectType, string $subjectId, array $payload = ['text' => CARD_TEXT, 'command' => ['type' => 'test_command', 'input' => []]]): string
{
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', $payload, $subjectId, subjectType: $subjectType, turnId: $turnId)));
    cardDrain();

    return $card;
}

function roomCard(Appointments $scene, array $input = []): string
{
    return raiseCard($scene->company, cardTurn($scene), 'room', Proposals::room($scene->company), ['text' => CARD_TEXT, 'command' => ['type' => 'test_command', 'input' => $input]]);
}

function decide(Appointments $scene, string $card, string $decision): void
{
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => $decision]);
    cardDrain();
}

/** Joby tahu nad rozhovorem; tahy nad místností zákazníka, která kartu nese, se nepočítají. */
function expectConversationTurns(int $count): void
{
    expect(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation'))->toHaveCount($count);
}

/** Výsledek karty od systému, který spouští tah (#1828). */
const CARD_OUTCOME = ['proposal_outcome', ['starts_turn' => true]];

/** @return list<string> druhy záznamů rozhovoru řemeslníka */
function cardEntryKinds(Appointments $scene): array
{
    return array_column(TradesmanTurns::entries($scene), 0);
}

it('karta z tahu řemeslníka se subjektem místnost má místo v rozhovoru, kde vznikla', function () {
    $card = roomCard($this->scene);

    $entry = TradesmanTurns::api($this->scene)[0];

    expect(cardEntryKinds($this->scene))->toBe(['proposal_ref'])
        ->and($entry['proposal_id'])->toBe($card)
        ->and($entry['author'])->toBe('assistant');
    expectConversationTurns(0);
});

it('karta z tahu řemeslníka se subjektem termín má místo v rozhovoru a po schválení Bára pokračuje', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $card = raiseCard($this->scene->company, cardTurn($this->scene), 'appointment', $held);

    decide($this->scene, $card, 'approve');

    expect(cardEntryKinds($this->scene))->toBe(['proposal_ref', 'proposal_outcome']);
    expectConversationTurns(1);
});

it('vlastník schválil a provedlo se: žádná jeho bublina, jeden výsledek od systému a nový tah', function () {
    $card = roomCard($this->scene);

    decide($this->scene, $card, 'approve');

    expect(TestCommand::$executed)->toHaveCount(1)
        ->and(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], CARD_OUTCOME]);
    expectConversationTurns(1);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation' && $job->subjectId === $this->scene->workerId);
});

it('Bára ve vstupu nového tahu vidí, co schválil a jak to dopadlo, a ne svůj starý pokyn', function () {
    $card = raiseCard($this->scene->company, spokenTurn($this->scene), 'room', Proposals::room($this->scene->company));
    decide($this->scene, $card, 'approve');

    $model = FakeModel::swap([Reply::withText('Přesunuto. Napíšu Novákovi.')]);
    TradesmanTurns::run($this->scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($inputs)->toHaveCount(1)
        ->and($inputs[0])->toMatchArray(['body' => '', 'in_reply_to' => ['question' => CARD_TEXT, 'asked_at' => '2026-11-09T10:00:00+01:00']])
        ->and($inputs[0]['outcome'])->toMatchArray(['type' => 'approval', 'answer' => 'Schváleno, je to hotové.', 'answered_via' => 'card', 'result' => 'approved'])->not->toHaveKey('text')
        ->and($inputs[0])->not->toHaveKey('id');
});

it('zamítnuto: výsledek od systému a tah, příkaz se neprovede', function () {
    $card = roomCard($this->scene);

    decide($this->scene, $card, 'decline');

    expect(TestCommand::$executed)->toBe([])
        ->and(TradesmanTurns::entries($this->scene)[1])->toEqual(CARD_OUTCOME);
    expectConversationTurns(1);
});

it('schváleno a odmítnuté akcí: výsledek nese důvod z příkazu a tah vznikne', function () {
    $card = roomCard($this->scene, ['fail' => true]);

    decide($this->scene, $card, 'approve');

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::entries($this->scene)[1])->toEqual(CARD_OUTCOME);
    expectConversationTurns(1);
    expect(TradesmanTurns::outcomeAnswer($this->scene))->toBe('Schváleno, ale nešlo to: Testovací příkaz odmítnut.');
});

it('schváleno a odmítnuté bez důvodu: výsledek řekne jen, že to nešlo, a tah vznikne', function () {
    $card = roomCard($this->scene, ['no_reason' => true]);

    decide($this->scene, $card, 'approve');

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::entries($this->scene)[1])->toEqual(CARD_OUTCOME);
    expectConversationTurns(1);
    expect(TradesmanTurns::outcomeAnswer($this->scene))->toBe('Schváleno, ale nešlo to.');
});

it('schváleno, ale termín se mezitím změnil: výsledek řekne proč, bez technické zprávy o verzi', function () {
    $scene = $this->scene;
    $held = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $version = $scene->load($held)->version;
    $card = raiseCard($scene->company, cardTurn($scene), 'appointment', $held, ['text' => CARD_TEXT, 'command' => ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $held, 'version' => $version]]]);
    Appointments::ok($scene->propose($scene->tradesman(), $held, Appointments::slot('2026-11-11 11:00')));

    decide($scene, $card, 'approve');

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::entries($scene)[1])->toEqual(CARD_OUTCOME);
    expectConversationTurns(1);
    expect(TradesmanTurns::outcomeAnswer($scene))->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('schválené prodloužení lhůty, které akce odmítne: výsledek nese věcný důvod bez pokynu Báře (#780)', function (Closure $spoil, string $reason) {
    $scene = $this->scene;
    $held = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $spoil($scene, $held);
    $card = raiseCard($scene->company, cardTurn($scene), 'appointment', $held, ['text' => 'Počkat na Nováka ještě den?', 'command' => ['type' => 'extend_appointment_hold', 'input' => ['appointment_id' => $held, 'version' => $scene->load($held)->version]]]);

    decide($scene, $card, 'approve');

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::outcomeAnswer($scene))->toBe("Schváleno, ale nešlo to: {$reason}");
})->with([
    'před otázkou po lhůtě' => [fn () => null, 'Lhůtu termínu jde prodloužit až po otázce, jestli termín uvolnit, nebo ještě počkat.'],
    'podruhé' => [function (Appointments $scene, string $held) {
        test()->travelTo(Appointments::at('2026-11-10 12:00'));
        Appointments::timers();
        Appointments::timers();
        Appointments::ok($scene->extend($scene->tradesman(), $held));
    }, 'Lhůta termínu už jednou prodloužená byla, podruhé to nejde.'],
    'po začátku termínu' => [function (Appointments $scene, string $held) {
        test()->travelTo(Appointments::at('2026-11-10 12:00'));
        Appointments::timers();
        Appointments::timers();
        test()->travelTo(Appointments::at('2026-11-11 09:30'));
    }, 'Termín už začal, lhůtu prodloužit nejde.'],
]);

it('neprovedená karta bez odpovědi řečí (nepotvrzený termín, „Uvolnit“): vstup nese znění karty, jeho odpověď a důvod, výtah znění ne', function () {
    $scene = $this->scene;
    $held = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $payload = ['kind' => 'appointment_unconfirmed', 'appointment_id' => $held, 'version' => $scene->load($held)->version];
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('question', $payload, $held, subjectType: 'appointment', turnId: spokenTurn($scene))));
    cardDrain();
    Appointments::ok($scene->propose($scene->tradesman(), $held, Appointments::slot('2026-11-11 11:00')));

    Proposals::answer($scene->company, $scene->workerId, $card, ['option' => 'release']);
    cardDrain();
    $model = FakeModel::swap([Reply::withText('Uvolnění se nepovedlo.')]);
    TradesmanTurns::run($scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0]['from'])->toBe('failed_decision')
        ->and($inputs[0]['in_reply_to'])->toMatchArray(['question' => UnconfirmedContent::QUESTION, 'answer' => 'release', 'failure_reason' => 'mezitím se to změnilo.'])
        ->and($inputs[0]['outcome'])->not->toHaveKey('text')
        ->and($inputs[0]['outcome'])->toMatchArray(['result' => 'failed']);
});

it('stažená karta odpověď do rozhovoru nepíše a tah nespustí, Bára má jen výsledek od systému (#1717 A3)', function (string $subjectType) {
    $company = $this->scene->company;
    $card = raiseCard($company, cardTurn($this->scene), $subjectType, $subjectType === 'room' ? Proposals::room($company) : $this->scene->workerId);

    $withdrawn = app(DomainProposals::class)->withdraw(Actor::assistant($company->id), $card, (string) Str::uuid7());
    cardDrain();

    expect($withdrawn->ok())->toBeTrue()
        ->and(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(cardEntryKinds($this->scene))->toBe(['proposal_ref', 'proposal_outcome']);
    expectConversationTurns(0);
})->with(['místnost' => 'room', 'rozhovor' => 'conversation']);

it('kartu stáhla Bára z tahu řemeslníka: i s jeho ID to jeho rozhodnutí není, tah nevznikne, Bára má výsledek od systému (#1717 A3)', function () {
    $card = roomCard($this->scene);

    // Tah řemeslníka jedná jako parťák za vlastníka rozhovoru, aktér události tedy ID má (#762).
    $withdrawn = app(DomainProposals::class)->withdraw(Actor::assistantFor($this->scene->company->id, $this->scene->workerId), $card, (string) Str::uuid7());
    cardDrain();

    expect($withdrawn->ok())->toBeTrue()
        ->and(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(cardEntryKinds($this->scene))->toBe(['proposal_ref', 'proposal_outcome']);
    expectConversationTurns(0);
});

/** Řemeslník po 24 hodinách ťukne na nabídnuté zrušení. */
function cancelCard(Appointments $scene, string $card, string $userId): void
{
    test()->travel(25)->hours();
    Proposals::followUp();
    expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($scene->company->id, $userId), $card, (string) Str::uuid7())->ok())->toBeTrue();
    cardDrain();
}

it('ťuknutí řemeslníka na zrušení zapíše výsledek od systému a Bára pokračuje, příkaz se neprovede', function () {
    $card = roomCard($this->scene);

    cancelCard($this->scene, $card, $this->scene->workerId);

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(TestCommand::$executed)->toBe([])
        ->and(TradesmanTurns::entries($this->scene)[1])->toEqual(CARD_OUTCOME);
    expectConversationTurns(1);
});

it('o zrušení kolegou řekne vlastníkovi Bára jeho jménem', function () {
    $card = roomCard($this->scene);

    cancelCard($this->scene, $card, Proposals::namedTradesman($this->scene->company, 'Petr'));

    expect(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], ['text_assistant', ['text' => 'To má Petr zrušené.']]]);
    expectConversationTurns(0);
});

it('selhání po schválení kolegou má větu i u příkazu bez vlastních slov a bez jména člena', function (?string $name, string $text) {
    $card = roomCard($this->scene, ['fail' => true]);

    Proposals::answer($this->scene->company, Proposals::namedTradesman($this->scene->company, $name), $card, ['decision' => 'approve']);
    cardDrain();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], ['text_assistant', ['text' => $text]]]);
    expectConversationTurns(0);
})->with([
    'se jménem' => ['Jana', 'To má Jana schválené, ale nepovedlo se to.'],
    'bez jména' => [null, 'To má někdo z firmy schválené, ale nepovedlo se to.'],
]);

it('karta s nabídkou zrušení, kterou zavřel návrat přiřazení, tah nespustí, Bára má výsledek od systému (#1717 A3)', function () {
    $card = roomCard($this->scene);
    $this->travel(25)->hours();
    Proposals::followUp();

    $closed = app(Actions::class)->run(Actor::assistant($this->scene->company->id), new WithdrawProposal($card, anyOpen: true), (string) Str::uuid7());
    cardDrain();

    expect($closed->ok())->toBeTrue()
        ->and(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(cardEntryKinds($this->scene))->toBe(['proposal_ref', 'proposal_outcome']);
    expectConversationTurns(0);
});

it('otázka v rozhovoru zavřená jinak než odpovědí vlastníka se do rozhovoru zapíše (#703)', function () {
    $worker = $this->scene->workerId;
    $company = $this->scene->company;
    $question = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Čí číslo?', 'options' => ['Jany', 'Petra']], $worker, subjectType: 'conversation'));
    cardDrain();
    Proposals::answer($company, $worker, $question, ['option' => 'Jany']);
    // Odpověď bez ID vlastníka, jak ji nese zavření jinou cestou.
    CompanyContext::run($company->id, fn () => DB::connection(Connections::OWNER)->table('proposals')->where('id', $question)->update(['answered_by' => null]));

    cardDrain();

    expect(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], CARD_OUTCOME]);
    expectConversationTurns(1);
});

it('o rozhovor řemeslníka se opírá jen tah v jeho režimu', function () {
    $company = $this->scene->company;
    $turn = Turns::finished($company, AssistantMode::Customer, $this->scene->workerId, 'conversation');

    decide($this->scene, raiseCard($company, $turn, 'room', Proposals::room($company)), 'approve');

    expect(cardEntryKinds($this->scene))->toBe(['proposal_outcome']);
    expectConversationTurns(0);
});

it('karta bez tahu: výsledek dostane ten, kdo ji vyřídil, tah jen při selhání (#1819)', function (array $input, array $outcome, int $turns) {
    $card = roomCard($this->scene, $input);
    CompanyContext::run($this->scene->company->id, fn () => DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['turn_id' => null]));

    decide($this->scene, $card, 'approve');

    expect(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], $outcome]);
    expectConversationTurns($turns);
})->with([
    'provedeno: jen stav, žádná bublina' => [[], ['proposal_outcome', []], 0],
    'neprovedeno: Bára to řekne' => [['fail' => true], CARD_OUTCOME, 1],
]);

it('karta se subjektem rozhovor: rozhodnutí je taky výsledek od systému, ne jeho zpráva', function () {
    $card = raiseCard($this->scene->company, cardTurn($this->scene), 'conversation', $this->scene->workerId);

    decide($this->scene, $card, 'decline');

    expect(TradesmanTurns::entries($this->scene))->toEqual([['proposal_ref', []], CARD_OUTCOME]);
    expectConversationTurns(1);
});

it('karta bez textu: Bára dostane rozhodnutí bez odkazu na znění', function () {
    $card = raiseCard($this->scene->company, spokenTurn($this->scene), 'room', Proposals::room($this->scene->company), ['command' => ['type' => 'test_command', 'input' => []]]);
    decide($this->scene, $card, 'approve');

    $model = FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($inputs[0]['body'])->toBe('')
        ->and($inputs[0]['outcome'])->toMatchArray(['answer' => 'Schváleno, je to hotové.', 'result' => 'approved'])
        ->and($inputs[0])->not->toHaveKey('in_reply_to');
});

it('opakované zpracování události druhou zprávu ani druhý tah nezaloží', function () {
    $card = roomCard($this->scene);
    decide($this->scene, $card, 'approve');

    CompanyContext::run($this->scene->company->id, function () use ($card) {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->first();
        app(ProposalEntries::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
    cardDrain();

    expect(cardEntryKinds($this->scene))->toBe(['proposal_ref', 'proposal_outcome']);
    expectConversationTurns(1);
});

it('vlastník rozhovoru přestal být členem: události neshodí, jen se zaloguje', function () {
    $card = roomCard($this->scene);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'decline']);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->scene->workerId)->update(['state' => 'pending']);
    Log::spy();

    cardDrain();

    expect(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(cardEntryKinds($this->scene))->toBe(['proposal_ref']);
    expectConversationTurns(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context['proposal_id'] === $card);
});

it('izolace firem: karta firmy A nezapíše do rozhovoru firmy B ani s tahem firmy B', function () {
    $other = Companies::create('Novák instalace');
    $stranger = Proposals::tradesman($other);
    $foreignTurn = Turns::finished($other, AssistantMode::Tradesman, $stranger, 'conversation');
    $company = $this->scene->company;

    decide($this->scene, raiseCard($company, $foreignTurn, 'room', Proposals::room($company)), 'approve');

    expect(Conversations::visible($other, $stranger))->toBe(0)
        ->and(UserContext::run($stranger, fn () => CompanyContext::run($other->id, fn () => DB::table('conversation_entries')->count())))->toBe(0)
        ->and(cardEntryKinds($this->scene))->toBe([]);
    expectConversationTurns(0);
});

it('karta ze skutečného nástroje: po schválení je v rozhovoru výsledek od systému a další tah ví, ke které kartě patří (#631)', function () {
    $scene = $this->scene;
    WriteCustomerScene::bindOutbound();
    Outbound::at('2026-11-09 10:00');
    WriteCustomerScene::asks($scene);
    WriteCustomerScene::introduced($scene, 'Jana Nováková', '+420777555444', 'Kdy dorazíte?');
    cardDrain();
    TradesmanTurns::ask($scene, 'Napiš Novákové, že přijdu později.', [
        WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => 'Dobrý den, pan Hájek přijde později.']),
        ReplyTurns::checkPasses(),
        Reply::withText('Máš to na kartě.'),
    ]);
    cardDrain();
    $card = array_values(array_filter(TradesmanTurns::api($scene), fn (array $entry) => $entry['kind'] === 'proposal_ref'))[0];

    decide($scene, $card['proposal_id'], 'approve');
    // Pokyn řemeslníka a jeho rozhodnutí o kartě.
    expectConversationTurns(2);

    $model = FakeModel::swap([Reply::withText('Hotovo, odešlo to.')]);
    TradesmanTurns::run($scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    // Řádek kroku (`step_ref`) je představení zákazníka z přípravy scény, ne součást tahu.
    expect(array_values(array_diff(array_column(TradesmanTurns::entries($scene), 0), ['step_ref'])))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'proposal_outcome', 'text_assistant'])
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0]['body'])->toBe('')
        ->and($inputs[0]['outcome'])->toMatchArray(['answer' => 'Schváleno, je to hotové.', 'answered_via' => 'card', 'result' => 'approved'])
        ->and($inputs[0]['in_reply_to']['question'])->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED);
});
