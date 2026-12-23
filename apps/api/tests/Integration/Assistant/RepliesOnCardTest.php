<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\RepliesOnCard\ReplyShownFirstQuestion;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\CustomerReplies\CustomerRepliesKind;
use App\Domain\Rules\RuleTarget;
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
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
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
 * | ve frontě šablona, nebo odpověď, kterou řemeslník už potvrdil („Poslat i tak“) | odejde |
 */

uses(CleanDatabase::class);

const SHOWN_REPLY = 'Pošlete mi prosím fotku baterie.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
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

    expect(Rules::inEffect($this->company, CustomerRepliesKind::NAME, new RuleTarget)?->params)->toBe($defaults ? ['show_first' => false] : null)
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

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, pošli mu to.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Jo, pošli mu to', 'answer' => ['decision' => 'approve']], id: 'call_answer'));
    Outbound::dispatch('2026-11-09 10:05');

    expect($results)->toBe([[sprintf(AnswerCardTool::SETTLED, AnswerCardTool::answerLabel(['decision' => 'approve']), 'customer_reply'), false]])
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
